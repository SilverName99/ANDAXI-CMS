<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\AdminActivityLog;
use App\Support\AdminCsrf;
use App\Support\CustomerAuth;
use App\Support\Descarcari\Descarcari;
use App\Support\Descarcari\Fisiere;
use App\Support\Descarcari\Livrare;
use App\Support\Descarcari\Permisiuni;
use App\Support\EmailAutomation;
use App\Support\Flash;
use App\Support\GardaOrigine;
use App\Support\MagazinWc\Mod;
use App\Support\Settings;
use App\Support\View;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Pluginul „Descărcări” (docs/PLUGINURI.md, „Descărcări”; pista I, docs/MAGAZIN-WC.md, „I. Descărcările și emailurile”).
 *
 * Pe site:
 *  - `GET /descarcare/{id}/{semnătura}` (mereu deschisă: clienții au plătit fișierele): linkul semnat al CMS-ului, din emailuri, din
 *    contul clientului și din pagina comenzii;
 *  - `/?download_file=<produs>&order=<cheia comenzii>&uid=…|email=…&key=<fișier>` (CompatWp\Interogari, doar pe un site mutat de pe
 *    WooCommerce; mereu deschisă): linkurile emailurilor trimise de WooCommerce.
 * Un link greșit răspunde 404 (fără oracol); unul bun, dar fără acces (comanda neplătită, limita atinsă, expirat, contul cerut), o
 * pagină scurtă cu motivul. Fiecare descărcare se notează (`jurnal_descarcari`) și scade din cele rămase; cererile din ora de după o
 * descărcare socotită (reluarea ei, bucățile cu `Range`, o sondă) fac parte din ea și nu se socotesc, ca nici o cerere HEAD.
 *
 * În panou (Produse → Descărcări): setarea, produsele cu fișiere și ultimele descărcări; la un produs, fișierele lui (încarcă,
 * adresă, înlocuiește, redenumește, scoate), limita și expirarea; la o comandă, accesul ei (dă din nou, oprește, retrimite emailul).
 */
final class DescarcariController
{
    use Comun;

    // ── Descărcarea ─────────────────────────────────────────────────────────────────────────────────────────────────

    /** `/?download_file=…` (linkurile WooCommerce vechi). */
    public function descarca(): void
    {
        $db = $this->db();
        if (!$db instanceof PDO || !Descarcari::schema($db)) {
            $this->negasit();
            return;
        }
        $this->livreaza($db, Permisiuni::dinLinkWc($db, $_GET));
    }

    /** `GET /descarcare/{id}/{semnatura}`. */
    public function descarcaNativ(array $params): void
    {
        $db = $this->db();
        if (!$db instanceof PDO || !Descarcari::schema($db)) {
            $this->negasit();
            return;
        }
        $this->livreaza($db, Permisiuni::dinLinkNativ($db, (int) ($params['id'] ?? 0), (string) ($params['semnatura'] ?? '')));
    }

    /** @param array<string, mixed>|null $p rândul de acces */
    private function livreaza(PDO $db, ?array $p): void
    {
        if ($p === null) {
            $this->negasit();
            return;
        }
        $q = $db->prepare('SELECT id, user_id, status, payment_status FROM orders WHERE id = ? AND deleted_at IS NULL');
        $q->execute([(int) $p['order_id']]);
        $comanda = $q->fetch(PDO::FETCH_ASSOC);
        // O descărcare se socotește o dată: prima cerere (oricare bucată) după cel puțin `FEREASTRA_MINUTE` de la cea socotită dinainte;
        // cererile din acest timp (reluarea, bucățile cu `Range`, o sondă) fac parte din ea, chiar cu limita atinsă de ea. HEAD: niciodată.
        $inDescarcare = Permisiuni::inDescarcare($db, (int) $p['id']);
        $refuz = Permisiuni::refuz($p, is_array($comanda) ? $comanda : null, CustomerAuth::id(), Descarcari::cereCont(Settings::all($db)), $inDescarcare);
        if ($refuz !== null) {
            $this->paginaRefuz($refuz);
            return;
        }
        $metoda = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $seSocoteste = $metoda !== 'HEAD' && !$inDescarcare;
        $cale = Fisiere::cale($p);
        if ($cale === null) {
            $adresa = Fisiere::adresa($p);
            if ($adresa === null) {
                error_log('ANDAXI-CMS: descărcări: fișierul ' . (int) $p['fisier_id'] . ' (accesul ' . (int) $p['id'] . ') lipsește de pe disc');
                $this->paginaRefuz(['cod' => 404, 'mesaj' => 'Fișierul nu mai există. Scrie-ne și te ajutăm.']);
                return;
            }
            if ($seSocoteste && !Permisiuni::consuma($db, (int) $p['id'], CustomerAuth::id())) {
                $this->paginaRefuz(['cod' => 403, 'mesaj' => 'Ai descărcat fișierul de câte ori se putea.']);
                return;
            }
            Livrare::redirectioneaza($adresa);
            return;
        }
        $marime = (int) filesize($cale);
        $bucata = Livrare::bucata((string) ($_SERVER['HTTP_RANGE'] ?? ''), $marime);
        if ($bucata === false) {
            Livrare::bucataGresita($marime);
            return;
        }
        if ($seSocoteste && !Permisiuni::consuma($db, (int) $p['id'], CustomerAuth::id())) {
            $this->paginaRefuz(['cod' => 403, 'mesaj' => 'Ai descărcat fișierul de câte ori se putea.']);
            return;
        }
        Livrare::trimite($cale, basename($cale), $bucata, $metoda === 'HEAD');
    }

    private function negasit(): void
    {
        $this->paginaRefuz(['cod' => 404, 'mesaj' => 'Linkul de descărcare nu e bun. Folosește linkul din emailul comenzii sau din contul tău.']);
    }

    /** @param array{cod: int, mesaj: string, intra?: bool} $r */
    private function paginaRefuz(array $r): void
    {
        while (ob_get_level() > 1) {
            ob_end_clean();
        }
        http_response_code($r['cod']);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('X-Robots-Tag: noindex, nofollow');
        $cont = Mod::activ() ? '/my-account/' : '/contul-meu';
        echo View::fragment('descarcari/refuz', ['mesaj' => $r['mesaj'], 'intra' => !empty($r['intra']) ? $cont : '']);
    }

    // ── Panoul ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** `GET /admin/descarcari`: setarea, produsele cu fișiere și ultimele descărcări. */
    public function lista(): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        $disponibil = $db instanceof PDO && Descarcari::schema($db);
        $produse = [];
        $ultime = [];
        if ($disponibil) {
            $produse = $db->query('SELECT p.id, p.name, p.descarcari_limita, p.descarcari_zile, COUNT(f.id) AS fisiere
                FROM products p JOIN produse_fisiere f ON f.product_id = p.id GROUP BY p.id ORDER BY p.name')->fetchAll(PDO::FETCH_ASSOC);
            $ultime = $db->query('SELECT j.created_at, o.id AS comanda_id, o.order_number, f.nume AS fisier, pr.name AS produs
                FROM jurnal_descarcari j JOIN permisiuni_descarcare p ON p.id = j.permisiune_id
                LEFT JOIN orders o ON o.id = p.order_id
                LEFT JOIN produse_fisiere f ON f.product_id = p.product_id AND f.wc_download_id = p.wc_download_id
                LEFT JOIN products pr ON pr.id = p.product_id
                ORDER BY j.id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
        }
        View::render('admin/descarcari', [
            'title' => 'Descărcări',
            'disponibil' => $disponibil,
            'produse' => $produse,
            'ultime' => $ultime,
            'cereCont' => $disponibil && Descarcari::cereCont(Settings::all($db)),
        ], 'admin/layout');
    }

    /** `POST /admin/descarcari`: setarea. */
    public function setari(): void
    {
        if (!$this->guard() || !$this->formularBun('/admin/descarcari')) {
            return;
        }
        $db = $this->db();
        if ($db instanceof PDO) {
            Settings::save($db, [Descarcari::SETARE_CERE_CONT => !empty($_POST['cere_cont']) ? '1' : '0']);
            Flash::set('success', 'Setarea descărcărilor a fost salvată.');
        }
        $this->inapoi('/admin/descarcari');
    }

    /** `GET /admin/products/{id}/fisiere`: fișierele unui produs. */
    public function produs(array $params): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        $produs = $db instanceof PDO ? $this->produsul($db, (int) ($params['id'] ?? 0)) : null;
        if ($produs === null || !Descarcari::schema($db)) {
            Flash::set('error', $produs === null ? 'Produsul nu a fost găsit.' : 'Tabelele descărcărilor lipsesc. Rulează migrările.');
            $this->inapoi('/admin/products');
            return;
        }
        $fisiere = Fisiere::aleProdusului($db, (int) $produs['id']);
        foreach ($fisiere as &$f) {
            $f['exista'] = Fisiere::cale($f) !== null || Fisiere::adresa($f) !== null;
        }
        unset($f);
        $q = $db->prepare('SELECT COUNT(*) FROM permisiuni_descarcare WHERE product_id = ?');
        $q->execute([(int) $produs['id']]);
        View::render('admin/descarcari-produs', [
            'title' => 'Fișiere: ' . (string) $produs['name'],
            'produs' => $produs,
            'fisiere' => $fisiere,
            'accese' => (int) $q->fetchColumn(),
            'limitaServer' => Fisiere::limitaServer(),
        ], 'admin/layout');
    }

    /** `POST /admin/products/{id}/fisiere`: o acțiune pe fișierele produsului (`actiune`). */
    public function produsTrimis(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $inapoi = '/admin/products/' . $id . '/fisiere';
        if (!$this->guard() || !$this->formularBun($inapoi)) {
            return;
        }
        $db = $this->db();
        $produs = $db instanceof PDO ? $this->produsul($db, $id) : null;
        if ($produs === null || !Descarcari::schema($db)) {
            Flash::set('error', 'Produsul nu a fost găsit.');
            $this->inapoi('/admin/products');
            return;
        }
        $fisierId = (int) ($_POST['fisier'] ?? 0);
        $alFisierului = static function () use ($db, $fisierId, $id): array {
            $f = Fisiere::dupaId($db, $fisierId);
            if ($f === null || (int) $f['product_id'] !== $id) {
                throw new RuntimeException('Fișierul nu mai există.');
            }
            return $f;
        };
        $pentruCumparatori = !empty($_POST['pentru_cumparatori']);
        try {
            switch ((string) ($_POST['actiune'] ?? '')) {
                case 'incarca':
                    $f = Fisiere::incarca($db, $id, (array) ($_FILES['fisier_nou'] ?? []), (string) ($_POST['nume'] ?? ''), $pentruCumparatori);
                    $mesaj = 'Fișierul „' . $f['nume'] . '” a fost adăugat.';
                    break;
                case 'adresa':
                    $f = Fisiere::adaugaAdresa($db, $id, (string) ($_POST['adresa'] ?? ''), (string) ($_POST['nume'] ?? ''), $pentruCumparatori);
                    $mesaj = 'Fișierul „' . $f['nume'] . '” a fost adăugat.';
                    break;
                case 'inlocuieste':
                    $f = $alFisierului();
                    Fisiere::inlocuieste($db, (int) $f['id'], (array) ($_FILES['fisier_nou'] ?? []));
                    $mesaj = 'Fișierul „' . $f['nume'] . '” a fost înlocuit. Clienții cu acces îl primesc pe cel nou.';
                    break;
                case 'redenumeste':
                    $f = $alFisierului();
                    Fisiere::redenumeste($db, (int) $f['id'], (string) ($_POST['nume'] ?? ''));
                    $mesaj = 'Numele fișierului a fost schimbat.';
                    break;
                case 'sterge':
                    $f = $alFisierului();
                    Fisiere::sterge($db, (int) $f['id']);
                    $mesaj = 'Fișierul „' . $f['nume'] . '” a fost scos de la produs.';
                    break;
                case 'limite':
                    [$limita, $zile] = $this->limite();
                    $db->prepare('UPDATE products SET descarcari_limita = ?, descarcari_zile = ? WHERE id = ?')->execute([$limita, $zile, $id]);
                    $mesaj = 'Limita și expirarea au fost salvate (pentru comenzile de acum înainte).';
                    break;
                default:
                    throw new RuntimeException('Acțiune necunoscută.');
            }
            AdminActivityLog::log($db, 'descarcari_produs', ['product_id' => $id, 'actiune' => (string) $_POST['actiune'], 'fisier' => $fisierId]);
            Flash::set('success', $mesaj);
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        } catch (Throwable $e) {
            error_log('ANDAXI-CMS: descărcări: produsul ' . $id . ': ' . get_class($e) . ': ' . $e->getMessage());
            Flash::set('error', 'Nu s-a putut salva. Încearcă din nou.');
        }
        $this->inapoi($inapoi);
    }

    /** `GET /admin/orders/{id}/descarcari`: accesul unei comenzi. */
    public function comanda(array $params): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        $c = $db instanceof PDO ? $this->comandaRand($db, (int) ($params['id'] ?? 0)) : null;
        if ($c === null || !Descarcari::schema($db)) {
            Flash::set('error', 'Comanda nu a fost găsită.');
            $this->inapoi('/admin/orders');
            return;
        }
        $accese = Permisiuni::aleComenzii($db, (int) $c['id']);
        foreach ($accese as &$a) {
            $a['link'] = Permisiuni::link($db, $a);
        }
        unset($a);
        $q = $db->prepare('SELECT COUNT(*) FROM order_items i JOIN produse_fisiere f ON f.product_id = i.product_id WHERE i.order_id = ?');
        $q->execute([(int) $c['id']]);
        View::render('admin/descarcari-comanda', [
            'title' => 'Descărcări: comanda ' . (string) $c['order_number'],
            'comanda' => $c,
            'accese' => $accese,
            'permite' => Permisiuni::comandaPermite($c),
            'areFisiere' => (int) $q->fetchColumn() > 0,
        ], 'admin/layout');
    }

    /** `POST /admin/orders/{id}/descarcari`: dă accesul, dă-l din nou, oprește-l, retrimite emailul. */
    public function comandaTrimisa(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $inapoi = '/admin/orders/' . $id . '/descarcari';
        if (!$this->guard() || !$this->formularBun($inapoi)) {
            return;
        }
        $db = $this->db();
        $c = $db instanceof PDO ? $this->comandaRand($db, $id) : null;
        if ($c === null || !Descarcari::schema($db)) {
            Flash::set('error', 'Comanda nu a fost găsită.');
            $this->inapoi('/admin/orders');
            return;
        }
        $acces = (int) ($_POST['acces'] ?? 0);
        $actiune = (string) ($_POST['actiune'] ?? '');
        try {
            switch ($actiune) {
                case 'acorda':
                    if (!Permisiuni::comandaPermite($c)) {
                        throw new RuntimeException('Comanda nu e plătită sau finalizată (ori e anulată), deci nu dă acces la fișiere.');
                    }
                    $n = Permisiuni::acordaComenzii($db, $id);
                    $mesaj = $n > 0 ? 'Am dat accesul la ' . $n . ($n === 1 ? ' fișier.' : ' fișiere.') : 'Comanda avea deja acces la toate fișierele.';
                    break;
                case 'reacorda':
                    $a = $this->accesul($db, $acces, $id);
                    Permisiuni::reacorda($db, (int) $a['id']);
                    $mesaj = 'Accesul la „' . (string) ($a['fisier_nume'] ?? 'fișier') . '” a fost dat din nou (descărcările și expirarea de la capăt).';
                    break;
                case 'opreste':
                    $a = $this->accesul($db, $acces, $id);
                    Permisiuni::opreste($db, (int) $a['id'], $id);
                    $mesaj = 'Accesul la „' . (string) ($a['fisier_nume'] ?? 'fișier') . '” a fost oprit.';
                    break;
                case 'email':
                    if (Permisiuni::pentruClient($db, $c) === []) {
                        throw new RuntimeException('Comanda nu are acum niciun fișier de descărcat, deci emailul nu pleacă.');
                    }
                    EmailAutomation::sendOrderTemplateById($db, Settings::all($db), $id, 'downloads', true);
                    $mesaj = 'Emailul cu fișierele a fost trimis clientului (vezi Rapoarte → Emailuri trimise).';
                    break;
                default:
                    throw new RuntimeException('Acțiune necunoscută.');
            }
            AdminActivityLog::log($db, 'descarcari_comanda', ['order_id' => $id, 'actiune' => $actiune, 'acces' => $acces]);
            Flash::set('success', $mesaj);
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        } catch (Throwable $e) {
            error_log('ANDAXI-CMS: descărcări: comanda ' . $id . ': ' . get_class($e) . ': ' . $e->getMessage());
            Flash::set('error', 'Nu s-a putut salva. Încearcă din nou.');
        }
        $this->inapoi($inapoi);
    }

    // ── Ajutoare ────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{0: ?int, 1: ?int} limita și zilele din formular (gol = fără limită / nu expiră) */
    private function limite(): array
    {
        $citeste = static function (string $cheie, string $ce): ?int {
            $v = trim((string) ($_POST[$cheie] ?? ''));
            if ($v === '') {
                return null;
            }
            if (preg_match('/^\d{1,6}$/D', $v) !== 1) {
                throw new RuntimeException($ce . ' trebuie să fie un număr întreg (sau gol).');
            }
            return (int) $v;
        };
        $limita = $citeste('limita', 'Limita de descărcări');
        $zile = $citeste('zile', 'Zilele până la expirare');
        return [$limita, $zile === 0 ? null : $zile];
    }

    /** @return array<string, mixed> */
    private function accesul(PDO $db, int $acces, int $comanda): array
    {
        foreach (Permisiuni::aleComenzii($db, $comanda) as $a) {
            if ((int) $a['id'] === $acces) {
                return $a;
            }
        }
        throw new RuntimeException('Accesul nu mai există.');
    }

    private function produsul(PDO $db, int $id): ?array
    {
        $q = $db->prepare('SELECT * FROM products WHERE id = ?');
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    private function comandaRand(PDO $db, int $id): ?array
    {
        $q = $db->prepare('SELECT id, order_number, user_id, billing_email, billing_first_name, billing_last_name, status, payment_status, created_at
            FROM orders WHERE id = ? AND deleted_at IS NULL');
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    /** Jetonul formularului și aceeași origine; altfel un mesaj și înapoi. */
    private function formularBun(string $inapoi): bool
    {
        if (GardaOrigine::aceeasiOrigine($_SERVER, $this->appUrl()) !== null || !AdminCsrf::valid()) {
            Flash::set('error', 'Sesiunea a expirat. Reîncarcă pagina și încearcă din nou.');
            $this->inapoi($inapoi);
            return false;
        }
        return true;
    }

    private function inapoi(string $catre): void
    {
        header('Location: ' . $catre, true, 303);
    }
}
