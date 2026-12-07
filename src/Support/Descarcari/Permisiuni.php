<?php

declare(strict_types=1);

namespace App\Support\Descarcari;

use App\Support\AppUrl;
use App\Support\EmailAutomation;
use App\Support\Settings;
use PDO;
use Throwable;

/**
 * Accesul la fișiere (`permisiuni_descarcare`; pluginul `descarcari`): un rând pe fișier și comandă, ca permisiunile WooCommerce.
 *
 * Se dă (`acordaComenzii`) o singură dată pe fișier și comandă, sub un lacăt pe comandă: după plată (punctul `comanda.platita`, din
 * fiecare drum al plății: checkout-ul cu cardul, linkul de plată, „Marchează plătită”, plata Stripe a magazinului WooCommerce, o
 * comandă fără nimic de plătit) și la comanda finalizată (`comanda.status`, de pildă o comandă cu plata la livrare). Limita e a
 * produsului înmulțită cu cantitatea (NULL = oricât), expirarea e de la acordare plus zilele produsului (NULL = nu expiră), ca
 * `wc_downloadable_file_permission`. Un fișier nou al unui produs ajunge și la comenzile deja plătite (`acordaFisierul`).
 *
 * Descărcarea e permisă cât comanda e plătită sau finalizată și nu e anulată, rambursată întreg, eșuată sau returnată
 * (`comandaPermite`, ca `is_download_permitted` al WooCommerce, care cere „processing” plătită sau „completed”), linkul nu a expirat
 * și mai are descărcări. Linkul e semnat (`link`: `/descarcare/<id>/<32 hex>`, HMAC cu secretul site-ului), deci nu se ghicește; pe
 * un site mutat de pe WooCommerce merg și linkurile vechi (`dinLinkWc`).
 */
final class Permisiuni
{
    /** Stările în care o comandă nu mai dă acces, oricare ar fi plata. */
    public const STARI_OPRITE = ['cancelled', 'refunded', 'failed', 'returned'];

    /**
     * Cât ține o descărcare, în minute: cererile aceluiași acces din acest timp după o descărcare socotită (o bucată cu `Range`, o
     * reluare, o sondă a managerului de descărcări, încă o cerere întreagă) fac parte din ea și nu se mai socotesc. Altfel, cererile cu
     * `Range` care nu încep de la 0 ar fi trecut de limită oricât, iar o sondă de 2 octeți ar fi consumat o descărcare.
     */
    public const FEREASTRA_MINUTE = 60;

    private const LACAT = 'descarcari_comanda_';

    /** @param array<string, mixed> $c rândul comenzii (măcar `status`, `payment_status`) */
    public static function comandaPermite(array $c): bool
    {
        $st = (string) ($c['status'] ?? '');
        $ps = (string) ($c['payment_status'] ?? '');
        if (in_array($st, self::STARI_OPRITE, true) || in_array($ps, ['refunded', 'failed'], true)) {
            return false;
        }
        return $ps === 'paid' || $st === 'completed';
    }

    /** @return array<string, mixed>|null */
    private static function comanda(PDO $db, int $id): ?array
    {
        $q = $db->prepare('SELECT id, order_number, user_id, billing_email, status, payment_status, created_at FROM orders WHERE id = ? AND deleted_at IS NULL');
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    /**
     * Dă accesul la fișierele produselor unei comenzi plătite (sau finalizate). Întoarce câte rânduri noi s-au scris (0: nimic nou,
     * comanda nu dă acces sau e ocupată de alt apel, care face el treaba).
     */
    public static function acordaComenzii(PDO $db, int $comandaId): int
    {
        $c = self::comanda($db, $comandaId);
        if ($c === null || !self::comandaPermite($c)) {
            return 0;
        }
        $lacat = self::LACAT . $comandaId;
        $q = $db->prepare('SELECT GET_LOCK(?, 10)');
        $q->execute([$lacat]);
        if ((int) $q->fetchColumn() !== 1) {
            return 0;
        }
        try {
            $q = $db->prepare('SELECT i.product_id, SUM(i.quantity) AS cant, MAX(p.descarcari_limita) AS limita, MAX(p.descarcari_zile) AS zile
                FROM order_items i JOIN products p ON p.id = i.product_id WHERE i.order_id = ? GROUP BY i.product_id');
            $q->execute([$comandaId]);
            $noi = 0;
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $l) {
                foreach (Fisiere::aleProdusului($db, (int) $l['product_id']) as $f) {
                    $noi += self::scrie($db, $c, $f, max(1, (int) $l['cant']), $l['limita'], $l['zile']) ? 1 : 0;
                }
            }
            return $noi;
        } finally {
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lacat]);
        }
    }

    /**
     * Dă un fișier nou al unui produs comenzilor care l-au cumpărat deja și încă dau acces (ca WooCommerce). Întoarce câte rânduri noi.
     *
     * @param array<string, mixed> $f rândul fișierului
     */
    public static function acordaFisierul(PDO $db, array $f): int
    {
        $q = $db->prepare('SELECT o.id, o.order_number, o.user_id, o.billing_email, o.status, o.payment_status, o.created_at, SUM(i.quantity) AS cant,
                MAX(p.descarcari_limita) AS limita, MAX(p.descarcari_zile) AS zile
            FROM order_items i JOIN orders o ON o.id = i.order_id AND o.deleted_at IS NULL JOIN products p ON p.id = i.product_id
            WHERE i.product_id = ? GROUP BY o.id');
        $q->execute([(int) $f['product_id']]);
        $noi = 0;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (!self::comandaPermite($c)) {
                continue;
            }
            // Același lacăt ca `acordaComenzii`: două acordări deodată pe aceeași comandă nu scriu același rând de două ori.
            $lacat = self::LACAT . (int) $c['id'];
            $l = $db->prepare('SELECT GET_LOCK(?, 10)');
            $l->execute([$lacat]);
            if ((int) $l->fetchColumn() !== 1) {
                continue;
            }
            try {
                $noi += self::scrie($db, $c, $f, max(1, (int) $c['cant']), $c['limita'], $c['zile']) ? 1 : 0;
            } finally {
                $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lacat]);
            }
        }
        return $noi;
    }

    /**
     * Un rând de acces, dacă lipsește (aceeași comandă, același produs, același fișier).
     *
     * @param array<string, mixed> $c
     * @param array<string, mixed> $f
     */
    private static function scrie(PDO $db, array $c, array $f, int $cant, mixed $limita, mixed $zile): bool
    {
        $email = trim((string) ($c['billing_email'] ?? ''));
        if ($email === '') {
            return false;
        }
        $ramase = $limita === null ? null : max(0, (int) $limita) * $cant;
        $pana = $zile === null || (int) $zile <= 0 ? null : date('Y-m-d H:i:s', time() + (int) $zile * 86400);
        $i = $db->prepare('INSERT INTO permisiuni_descarcare (product_id, wc_download_id, order_id, user_id, email, descarcari_ramase, acces_de_la, acces_pana)
            SELECT ?, ?, ?, ?, ?, ?, NOW(), ? FROM DUAL WHERE NOT EXISTS (
                SELECT 1 FROM permisiuni_descarcare WHERE order_id = ? AND product_id = ? AND wc_download_id = ?)');
        $i->execute([(int) $f['product_id'], (string) $f['wc_download_id'], (int) $c['id'], ($c['user_id'] ?? null) !== null ? (int) $c['user_id'] : null,
            mb_substr($email, 0, 190), $ramase, $pana, (int) $c['id'], (int) $f['product_id'], (string) $f['wc_download_id']]);
        return $i->rowCount() === 1;
    }

    /**
     * Rândurile de acces ale unei comenzi, cu fișierul (dacă mai există) și numele produsului.
     *
     * @return list<array<string, mixed>>
     */
    public static function aleComenzii(PDO $db, int $comandaId): array
    {
        $q = $db->prepare(self::SELECT . ' WHERE p.order_id = ? ORDER BY p.product_id, f.ordine, p.id');
        $q->execute([$comandaId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private const COLOANE = 'SELECT p.*, f.id AS fisier_id, f.nume AS fisier_nume, f.fisier, f.cale, f.marime, pr.name AS produs_nume,
            (SELECT MAX(j.created_at) FROM jurnal_descarcari j WHERE j.permisiune_id = p.id) AS ultima_descarcare';
    private const DIN = ' FROM permisiuni_descarcare p
        LEFT JOIN produse_fisiere f ON f.product_id = p.product_id AND f.wc_download_id = p.wc_download_id
        LEFT JOIN products pr ON pr.id = p.product_id';
    private const SELECT = self::COLOANE . self::DIN;

    /** @param array<string, mixed> $p un rând din `aleComenzii` */
    public static function epuizat(array $p): bool
    {
        return $p['descarcari_ramase'] !== null && (int) $p['descarcari_ramase'] <= 0;
    }

    /** @param array<string, mixed> $p */
    public static function expirat(array $p): bool
    {
        $pana = (string) ($p['acces_pana'] ?? '');
        return $pana !== '' && strtotime($pana) !== false && strtotime($pana) <= time();
    }

    /**
     * Ce vede clientul: fișierele pe care le poate descărca acum (comanda dă acces, linkul nu a expirat, mai are descărcări, fișierul
     * există), cu linkul semnat.
     *
     * @param array<string, mixed> $comanda
     * @return list<array{nume: string, produs: string, link: string, ramase: ?int, expira: ?string}>
     */
    public static function pentruClient(PDO $db, array $comanda): array
    {
        if (!self::comandaPermite($comanda)) {
            return [];
        }
        return self::utilizabile($db, self::aleComenzii($db, (int) $comanda['id']));
    }

    /**
     * Fișierele unui cont, din toate comenzile lui care dau acces (ca pagina „Descărcări” a contului WooCommerce).
     *
     * @return list<array{nume: string, produs: string, link: string, ramase: ?int, expira: ?string, comanda: string, comanda_id: int}>
     */
    public static function aleContului(PDO $db, int $contId): array
    {
        if ($contId <= 0) {
            return [];
        }
        $q = $db->prepare(self::COLOANE . ', o.order_number AS comanda_numar, o.status AS comanda_status, o.payment_status AS comanda_plata'
            . self::DIN . ' JOIN orders o ON o.id = p.order_id AND o.deleted_at IS NULL
            WHERE o.user_id = ? OR (p.user_id = ? AND o.user_id IS NULL) ORDER BY o.id DESC, p.product_id, f.ordine, p.id');
        $q->execute([$contId, $contId]);
        $rez = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
            if (!self::comandaPermite(['status' => $p['comanda_status'], 'payment_status' => $p['comanda_plata']])) {
                continue;
            }
            foreach (self::utilizabile($db, [$p]) as $u) {
                $rez[] = $u + ['comanda' => (string) $p['comanda_numar'], 'comanda_id' => (int) $p['order_id']];
            }
        }
        return $rez;
    }

    /**
     * @param list<array<string, mixed>> $randuri
     * @return list<array{nume: string, produs: string, link: string, ramase: ?int, expira: ?string}>
     */
    private static function utilizabile(PDO $db, array $randuri): array
    {
        $rez = [];
        foreach ($randuri as $p) {
            if ($p['fisier_id'] === null || self::epuizat($p) || self::expirat($p)) {
                continue;
            }
            $rez[] = [
                'nume' => (string) $p['fisier_nume'],
                'produs' => (string) ($p['produs_nume'] ?? ''),
                'link' => self::link($db, $p),
                'ramase' => $p['descarcari_ramase'] === null ? null : (int) $p['descarcari_ramase'],
                'expira' => ($p['acces_pana'] ?? null) !== null ? (string) $p['acces_pana'] : null,
            ];
        }
        return $rez;
    }

    /** @param array<string, mixed> $p rândul de acces */
    public static function semnatura(PDO $db, array $p): string
    {
        return substr(hash_hmac('sha256', 'descarcare|' . (int) $p['id'] . '|' . (int) $p['order_id'] . '|' . strtolower(trim((string) $p['email']))
            . '|' . (string) $p['wc_download_id'], Descarcari::cheieSemnare($db)), 0, 32);
    }

    /** Linkul semnat al CMS-ului, absolut. @param array<string, mixed> $p */
    public static function link(PDO $db, array $p): string
    {
        return rtrim(AppUrl::base(), '/') . '/descarcare/' . (int) $p['id'] . '/' . self::semnatura($db, $p);
    }

    /** Rândul de acces al unui link semnat, sau null (id-ul sau semnătura greșite: fără oracol). */
    public static function dinLinkNativ(PDO $db, int $id, string $semnatura): ?array
    {
        if ($id <= 0 || preg_match('/^[a-f0-9]{32}$/D', $semnatura) !== 1) {
            return null;
        }
        $q = $db->prepare(self::SELECT . ' WHERE p.id = ?');
        $q->execute([$id]);
        $p = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($p) && hash_equals(self::semnatura($db, $p), $semnatura) ? $p : null;
    }

    /**
     * Rândul de acces al unui link WooCommerce vechi (`/?download_file=<produs>&order=<cheia comenzii>&uid=<sha256 adresei>|email=…&key=<fișier>`),
     * ca `WC_Download_Handler::download_product`: produsul după id-ul lui WooCommerce, comanda după cheie, fișierul după cheie, apoi
     * adresa (`uid`: sha256 adresei din rândul de acces; `email`: aceeași adresă). Null la orice nepotrivire.
     *
     * @param array<string, mixed> $get
     */
    public static function dinLinkWc(PDO $db, array $get): ?array
    {
        $produs = (string) ($get['download_file'] ?? '');
        $cheieComanda = (string) ($get['order'] ?? '');
        $cheie = trim((string) preg_replace('/\s+/', ' ', (string) ($get['key'] ?? '')));
        if (preg_match('/^\d{1,19}$/D', $produs) !== 1 || preg_match('/^wc_order_[A-Za-z0-9]{1,40}$/D', $cheieComanda) !== 1
            || $cheie === '' || strlen($cheie) > 64) {
            return null;
        }
        $q = $db->prepare(self::SELECT . ' JOIN orders o ON o.id = p.order_id AND o.deleted_at IS NULL
            JOIN products pw ON pw.id = p.product_id
            WHERE pw.wc_id = ? AND o.wc_order_key = ? AND p.wc_download_id = ?
            ORDER BY (p.descarcari_ramase IS NULL) DESC, p.descarcari_ramase DESC, p.id LIMIT 5');
        $q->execute([$produs, $cheieComanda, $cheie]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $email = strtolower(trim((string) $p['email']));
            if (isset($get['uid']) && is_string($get['uid'])) {
                if (hash_equals(hash('sha256', (string) $p['email']), strtolower($get['uid']))
                    || hash_equals(hash('sha256', $email), strtolower($get['uid']))) {
                    return $p;
                }
            } elseif (isset($get['email']) && is_string($get['email'])
                && hash_equals($email, strtolower(trim(str_replace(' ', '+', $get['email']))))) {
                return $p;
            }
        }
        return null;
    }

    /**
     * De ce nu se poate descărca acum (mesajul pentru client și codul HTTP), sau null.
     *
     * @param array<string, mixed> $p rândul de acces
     * @param array<string, mixed>|null $comanda
     * @return array{cod: int, mesaj: string, intra?: bool}|null
     */
    public static function refuz(array $p, ?array $comanda, ?int $contLogat, bool $cereCont, bool $inDescarcare = false): ?array
    {
        if ($comanda === null || !self::comandaPermite($comanda)) {
            return ['cod' => 403, 'mesaj' => 'Comanda acestui fișier nu e plătită sau a fost anulată, deci fișierul nu se poate descărca.'];
        }
        if ($cereCont && ($p['user_id'] ?? null) !== null) {
            if ($contLogat === null) {
                return ['cod' => 403, 'mesaj' => 'Intră în contul tău ca să descarci fișierul.', 'intra' => true];
            }
            if ($contLogat !== (int) $p['user_id']) {
                return ['cod' => 403, 'mesaj' => 'Fișierul e al altui cont. Intră în contul cu care ai cumpărat.'];
            }
        }
        if (self::expirat($p)) {
            return ['cod' => 403, 'mesaj' => 'Linkul de descărcare a expirat.'];
        }
        if (self::epuizat($p) && !$inDescarcare) {
            return ['cod' => 403, 'mesaj' => 'Ai descărcat fișierul de câte ori se putea.'];
        }
        if ($p['fisier_id'] === null) {
            return ['cod' => 404, 'mesaj' => 'Fișierul nu mai există. Scrie-ne și te ajutăm.'];
        }
        return null;
    }

    /** Dacă accesul are o descărcare socotită în ultimele `FEREASTRA_MINUTE` (după ceasul bazei, ca jurnalul). */
    public static function inDescarcare(PDO $db, int $id): bool
    {
        $q = $db->prepare('SELECT 1 FROM jurnal_descarcari WHERE permisiune_id = ? AND created_at > NOW() - INTERVAL ' . self::FEREASTRA_MINUTE
            . ' MINUTE LIMIT 1');
        $q->execute([$id]);
        return $q->fetchColumn() !== false;
    }

    /** O descărcare: scade din cele rămase (dacă au limită) și o notează în jurnal. False dacă nu mai era niciuna. */
    public static function consuma(PDO $db, int $id, ?int $cont): bool
    {
        $u = $db->prepare('UPDATE permisiuni_descarcare SET descarcari_facute = descarcari_facute + 1,
            descarcari_ramase = IF(descarcari_ramase IS NULL, NULL, descarcari_ramase - 1)
            WHERE id = ? AND (descarcari_ramase IS NULL OR descarcari_ramase > 0)');
        $u->execute([$id]);
        if ($u->rowCount() !== 1) {
            return false;
        }
        $db->prepare('INSERT INTO jurnal_descarcari (permisiune_id, user_id, created_at) VALUES (?, ?, NOW())')->execute([$id, $cont]);
        return true;
    }

    /** Din panou: accesul de la capăt (descărcările produsului înmulțite cu cantitatea, expirarea de acum). */
    public static function reacorda(PDO $db, int $id): bool
    {
        $q = $db->prepare('SELECT p.id, p.order_id, p.product_id, pr.descarcari_limita, pr.descarcari_zile,
                (SELECT COALESCE(SUM(i.quantity), 1) FROM order_items i WHERE i.order_id = p.order_id AND i.product_id = p.product_id) AS cant
            FROM permisiuni_descarcare p LEFT JOIN products pr ON pr.id = p.product_id WHERE p.id = ?');
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($r)) {
            return false;
        }
        $ramase = $r['descarcari_limita'] === null ? null : max(0, (int) $r['descarcari_limita']) * max(1, (int) $r['cant']);
        $pana = $r['descarcari_zile'] === null || (int) $r['descarcari_zile'] <= 0 ? null : date('Y-m-d H:i:s', time() + (int) $r['descarcari_zile'] * 86400);
        $db->prepare('UPDATE permisiuni_descarcare SET descarcari_ramase = ?, acces_pana = ? WHERE id = ?')->execute([$ramase, $pana, $id]);
        return true;
    }

    /**
     * Din panou: oprește accesul. Rândul rămâne (fără descărcări, expirat acum), ca o acordare automată de mai târziu (comanda
     * finalizată, plata confirmată din nou) să nu-l refacă: `scrie` nu adaugă peste un rând existent. Doar „Dă din nou” îl repornește.
     */
    public static function opreste(PDO $db, int $id, int $comandaId): bool
    {
        $u = $db->prepare('UPDATE permisiuni_descarcare SET descarcari_ramase = 0, acces_pana = NOW() - INTERVAL 1 SECOND WHERE id = ? AND order_id = ?');
        $u->execute([$id, $comandaId]);
        return $u->rowCount() === 1;
    }

    /**
     * Agățarea `comanda.platita($db, $comanda, $sursa)`: accesul la fișiere, apoi, dacă emailul de confirmare a plecat deja (o
     * comandă cu plata la livrare, marcată plătită mai târziu), emailul „Fișierele comenzii”. Nu aruncă niciodată (plata nu se ține).
     */
    public static function laComandaPlatita(PDO $db, int $comandaId, string $sursa = ''): void
    {
        self::dupaAcordare($db, $comandaId, 'plata (' . $sursa . ')');
    }

    /** Agățarea `comanda.status($db, $comanda, $din, $in)`: comanda finalizată dă acces (de pildă plata la livrare). */
    public static function laSchimbareStatus(PDO $db, int $comandaId, string $din, string $in): void
    {
        if ($in === 'completed' && $din !== 'completed') {
            self::dupaAcordare($db, $comandaId, 'comanda finalizată');
        }
    }

    private static function dupaAcordare(PDO $db, int $comandaId, string $motiv): void
    {
        try {
            if (!Descarcari::disponibil($db) || $comandaId <= 0) {
                return;
            }
            $noi = self::acordaComenzii($db, $comandaId);
            if ($noi > 0 && EmailAutomation::trimisDeja($db, $comandaId, ['new_order', 'new_order_op'])) {
                EmailAutomation::sendOrderTemplateById($db, Settings::all($db), $comandaId, 'downloads');
            }
        } catch (Throwable $e) {
            error_log('ANDAXI-CMS: descărcări: accesul comenzii ' . $comandaId . ' (' . $motiv . ') a eșuat (' . get_class($e) . ': ' . $e->getMessage() . ')');
        }
    }

    /**
     * Agățarea `cont.taburi($db, $utilizator)`: tab-ul „Descărcări” din contul clientului (magazinul CMS-ului), doar pentru un cont
     * cu fișiere de descărcat acum.
     *
     * @param array<string, mixed> $user
     * @return list<array<string, mixed>>
     */
    public static function tabCont(PDO $db, array $user): array
    {
        try {
            if (!Descarcari::disponibil($db)) {
                return [];
            }
            $lista = self::aleContului($db, (int) ($user['id'] ?? 0));
        } catch (Throwable) {
            return [];
        }
        if ($lista === []) {
            return [];
        }
        return [[
            'cheie' => 'downloads',
            'eticheta' => 'Descărcări',
            'icon' => 'downloads',
            'insigna' => (string) count($lista),
            'render' => static fn (PDO $db, array $user): string => \App\Support\View::fragment('site/descarcari/tab-cont', ['fisiere' => $lista]),
        ]];
    }

    /**
     * Caseta fișierelor din emailurile comenzii (`{{descarcari}}`, pusă singură sub produse de OrderMailer): fiecare fișier cu
     * butonul lui, limita și expirarea. Gol fără fișiere de descărcat acum.
     *
     * @param list<array{nume: string, produs: string, link: string, ramase: ?int, expira: ?string}> $fisiere
     */
    public static function htmlEmail(array $fisiere): string
    {
        if ($fisiere === []) {
            return '';
        }
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $randuri = '';
        foreach ($fisiere as $f) {
            $detalii = [];
            if ($f['produs'] !== '' && $f['produs'] !== $f['nume']) {
                $detalii[] = $f['produs'];
            }
            if ($f['ramase'] !== null) {
                $detalii[] = $f['ramase'] === 1 ? 'o descărcare' : $f['ramase'] . ' descărcări';
            }
            if ($f['expira'] !== null) {
                $detalii[] = 'până la ' . date('d.m.Y', (int) strtotime($f['expira']));
            }
            $randuri .= '<tr><td style="padding:10px 0;border-top:1px solid #e5e7eb;font-size:14px;color:#1f2937;">'
                . '<strong>' . $e($f['nume']) . '</strong>'
                . ($detalii !== [] ? '<br><span style="font-size:12px;color:#6b7280;">' . $e(implode(' · ', $detalii)) . '</span>' : '')
                . '</td><td style="padding:10px 0 10px 12px;border-top:1px solid #e5e7eb;text-align:right;white-space:nowrap;">'
                . '<a href="' . $e($f['link']) . '" style="display:inline-block;padding:8px 14px;border-radius:6px;background:#1f2937;color:#ffffff;'
                . 'font-size:13px;font-weight:600;text-decoration:none;">Descarcă</a></td></tr>';
        }
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px;border-collapse:collapse;">'
            . '<tr><td colspan="2" style="padding:0 0 6px;font-size:15px;font-weight:700;color:#1f2937;">Fișierele tale</td></tr>'
            . $randuri . '</table>';
    }
}
