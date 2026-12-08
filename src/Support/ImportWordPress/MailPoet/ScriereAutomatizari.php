<?php

declare(strict_types=1);

namespace App\Support\ImportWordPress\MailPoet;

use App\Support\Automatizari\Flux;
use App\Support\Automatizari\Rulari;
use App\Support\ImportWordPress\Amprente;
use App\Support\ImportWordPress\EroareImport;
use App\Support\NewsletterService;
use PDO;

/**
 * Scrierea planului automatizărilor MailPoet (PlanAutomatizari) în pluginul `automatizari` (pista J; migrarea automatizari/0091), în
 * tranzacția importului, după abonații, listele și cozile scrise de ScriereMailPoet. Fiecare rând se scrie după cheia lui MailPoet
 * (`mailpoet_id`), deci o a doua aplicare nu face nimic de două ori:
 *
 *  - fluxurile (cu pașii lor, cheile pașilor din id-urile MailPoet) și emailurile lor (blocurile builderului; randarea MailPoet doar
 *    pentru „vezi în browser”); un flux activ în MailPoet pornește aici (Flux::schimbaStarea: verificarea fluxului, altfel nimic scris);
 *    la o nouă aplicare starea de pe site rămâne (oprirea unui flux e o decizie a site-ului nou);
 *  - un flux sau un email editat pe site după import (amprenta lui, `import_amprente`, felurile `automatizare` și `email_automatizare`)
 *    e un conflict (conflicte()): refuzat fără `--suprascrie`, ca paginile;
 *  - rulările, cu jurnalul și trimiterile lor; o rulare mișcată între timp pe site (de cronul site-ului nou: altă stare, alt pas) rămâne
 *    cum e pe site; cheia unei rulări e a motorului (adresa, cu reintrarea și evenimentul), deci „o singură dată pe persoană” rămâne
 *    adevărat după mutare;
 *  - legătura cozilor vechi: emailul automatizării și trimiterea lor (`newsletter_mailpoet_cozi`).
 *
 * Starea abonaților nu se schimbă niciodată aici (o scrie doar ScriereMailPoet, cu regulile ei). Nimic personal în ce întoarce.
 */
final class ScriereAutomatizari
{
    public const FEL_FLUX = 'automatizare';
    public const FEL_EMAIL = 'email_automatizare';
    public const FEL_RULARE = 'rulare_automatizare';

    /**
     * @param array<int, int> $liste mailpoet_id → id-ul listei CMS
     * @param array<int, int> $abonati mailpoet_id → id-ul abonatului CMS
     * @return array<string, int> numerele
     */
    public static function aplica(PDO $db, PlanAutomatizari $pa, array $liste, array $abonati, bool $suprascrie = false): array
    {
        $rez = ['automatizari' => 0, 'automatizari_noi' => 0, 'active' => 0, 'emailuri' => 0, 'pasi' => 0, 'rulari' => 0, 'rulari_pastrate' => 0, 'trimiteri' => 0,
            'cozi' => 0];
        if (!Flux::disponibil($db) || !self::areColoane($db)) {
            throw new EroareImport('baza site-ului n-are tabelele automatizărilor cu coloanele MailPoet (migrările automatizari/0078 și 0091): '
                . 'php scripts/migreaza.php --aplica');
        }
        $conflicte = self::conflicte($db, $pa, true);
        if ($conflicte !== [] && !$suprascrie) {
            throw new EroareImport(count($conflicte) . ' automatizări sau emailuri au fost editate după importul de dinainte ('
                . implode('; ', array_column(array_slice($conflicte, 0, 5), 'motiv')) . '); nu le scriu peste: --suprascrie, dacă vrei totuși cele din MailPoet');
        }
        $produse = self::produse($db, $pa);
        $fluxuri = [];
        $emailuri = [];
        foreach ($pa->fluxuri as $mp => $f) {
            [$id, $nou] = self::flux($db, $f, $pa, $liste, $produse, $emailuri, $rez);
            $fluxuri[(int) $mp] = $id;
            $rez['automatizari']++;
            $rez['automatizari_noi'] += $nou ? 1 : 0;
            if ($nou && $f['stare'] !== 'ciorna') {
                $probleme = Flux::schimbaStarea($db, $id, $f['stare']);
                if ($probleme !== []) {
                    throw new EroareImport('automatizarea MailPoet ' . (int) $mp . ' nu poate porni pe site-ul nou (' . implode(' ', $probleme) . '); nimic scris');
                }
            }
            $rez['active'] += (string) $db->query('SELECT stare FROM automatizari WHERE id = ' . $id)->fetchColumn() === 'activa' ? 1 : 0;
        }
        $rulari = self::rulari($db, $pa, $fluxuri, $abonati, $liste, $rez);
        self::trimiteri($db, $pa, $rulari, $emailuri, $abonati, $rez);
        return $rez;
    }

    /**
     * Fluxurile și emailurile scrise de importul de dinainte, editate de atunci pe site (amprentele lor), pe care planul le-ar scrie
     * peste. Doar citire; cu `$blocheaza` (în tranzacție) rândurile se citesc cu `FOR UPDATE`, ca la Amprente::conflicte.
     *
     * @return list<array{fel: string, cheie: string, motiv: string}>
     */
    public static function conflicte(PDO $db, PlanAutomatizari $pa, bool $blocheaza = false): array
    {
        if (!Amprente::disponibil($db) || !self::areColoane($db)) {
            return [];
        }
        $amprente = Amprente::toate($db);
        $rez = [];
        $blocare = $blocheaza ? ' FOR UPDATE' : '';
        $flux = $db->prepare('SELECT id, nume FROM automatizari WHERE mailpoet_id = ?' . $blocare);
        $dupaWp = $db->prepare('SELECT cheie FROM ' . Amprente::TABEL . ' WHERE fel = ? AND wp_id = ? LIMIT 1');
        foreach ($pa->fluxuri as $mp => $f) {
            $flux->execute([(int) $mp]);
            $r = $flux->fetch(PDO::FETCH_ASSOC);
            if (!is_array($r)) {
                $dupaWp->execute([self::FEL_FLUX, (int) $mp]);
                if ($dupaWp->fetchColumn() !== false) {
                    $rez[] = ['fel' => self::FEL_FLUX, 'cheie' => 'mp' . (int) $mp, 'motiv' => 'automatizarea MailPoet ' . (int) $mp . ' (din importul de dinainte) a fost '
                        . 'ștearsă pe site după import (--suprascrie o face din nou)'];
                }
                continue;
            }
            $stiut = $amprente[self::FEL_FLUX . ':' . (int) $r['id']] ?? null;
            if ($stiut === null || $stiut !== self::hashFlux($db, (int) $r['id'])) {
                $rez[] = ['fel' => self::FEL_FLUX, 'cheie' => (string) $r['id'], 'motiv' => 'automatizarea ' . (int) $r['id'] . ' („' . $r['nume'] . '”) '
                    . ($stiut === null ? 'nu are amprenta importului' : 'a fost editată după import')];
            }
        }
        $email = $db->prepare('SELECT id, nume, subiect, blocks_json FROM automatizari_emailuri WHERE mailpoet_id = ?' . $blocare);
        foreach ($pa->emailuri as $mp => $e) {
            $email->execute([(int) $mp]);
            $r = $email->fetch(PDO::FETCH_ASSOC);
            if (!is_array($r)) {
                continue; // un email șters pe site cu tot fluxul e conflictul fluxului
            }
            $stiut = $amprente[self::FEL_EMAIL . ':' . (int) $r['id']] ?? null;
            if ($stiut === null || $stiut !== self::hashEmail($r)) {
                $rez[] = ['fel' => self::FEL_EMAIL, 'cheie' => (string) $r['id'], 'motiv' => 'emailul automatizării ' . (int) $r['id'] . ' („' . $r['nume'] . '”) '
                    . ($stiut === null ? 'nu are amprenta importului' : 'a fost editat după import')];
            }
        }
        return $rez;
    }

    /** Amprenta unui flux, așa cum stă în bază: numele, declanșatorul și setările lui, reintrarea, pașii (fără stare). */
    public static function hashFlux(PDO $db, int $id): string
    {
        $q = $db->prepare('SELECT nume, declansator, setari_json, permite_reintrarea FROM automatizari WHERE id = ?');
        $q->execute([$id]);
        $a = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        $p = $db->prepare('SELECT cheie, tip, setari_json, urmator, da, nu, ordine FROM automatizari_pasi WHERE automatizare_id = ? ORDER BY ordine, cheie');
        $p->execute([$id]);
        return hash('sha256', (string) json_encode([$a['nume'] ?? '', $a['declansator'] ?? '', json_decode((string) ($a['setari_json'] ?? ''), true),
            (int) ($a['permite_reintrarea'] ?? 0), $p->fetchAll(PDO::FETCH_NUM)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Amprenta unui email: numele, subiectul, blocurile. @param array<string, mixed> $r */
    public static function hashEmail(array $r): string
    {
        return hash('sha256', (string) json_encode([(string) ($r['nume'] ?? ''), (string) ($r['subiect'] ?? ''), json_decode((string) ($r['blocks_json'] ?? ''), true)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Amprenta unei rulări (ce mișcă cronul site-ului nou). @param array<string, mixed> $r */
    private static function hashRulare(array $r): string
    {
        return hash('sha256', implode('|', [(string) ($r['stare'] ?? ''), (string) ($r['pas_curent'] ?? ''), (string) ($r['urmatoarea_la'] ?? ''),
            (string) ($r['motiv_iesire'] ?? ''), (string) ($r['terminata_la'] ?? '')]));
    }

    private static function areColoane(PDO $db): bool
    {
        try {
            $db->query('SELECT mailpoet_id FROM automatizari LIMIT 0');
            $db->query('SELECT mailpoet_pas FROM automatizari_pasi LIMIT 0');
            $db->query('SELECT mailpoet_id, mailpoet_hash, mailpoet_html FROM automatizari_emailuri LIMIT 0');
            $db->query('SELECT mailpoet_id FROM automatizari_rulari LIMIT 0');
            $db->query('SELECT trimitere_automatizare_id FROM newsletter_mailpoet_cozi LIMIT 0');
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Produsele cerute de declanșatori: wc_id → id-ul produsului CMS (scris de importul magazinului). @return array<int, int> */
    private static function produse(PDO $db, PlanAutomatizari $pa): array
    {
        $rez = [];
        if ($pa->produseCerute === []) {
            return $rez;
        }
        $q = $db->prepare('SELECT id FROM products WHERE wc_id = ? AND deleted_at IS NULL ORDER BY id LIMIT 1');
        $lipsa = [];
        foreach ($pa->produseCerute as $wc) {
            $q->execute([$wc]);
            $id = (int) ($q->fetchColumn() ?: 0);
            if ($id > 0) {
                $rez[$wc] = $id;
            } else {
                $lipsa[] = $wc;
            }
        }
        if ($lipsa !== []) {
            throw new EroareImport('produsele WooCommerce ' . implode(', ', $lipsa) . ' ale automatizărilor MailPoet nu sunt pe site (products.wc_id); nimic scris');
        }
        return $rez;
    }

    /**
     * Un flux, cu emailurile și pașii lui. Întoarce [id, nou].
     *
     * @param array<string, mixed> $f
     * @param array<int, int> $liste
     * @param array<int, int> $produse
     * @param array<int, int> $emailuri mailpoet_id → id-ul emailului CMS (completat aici)
     * @param array<string, int> $rez
     * @return array{0: int, 1: bool}
     */
    private static function flux(PDO $db, array $f, PlanAutomatizari $pa, array $liste, array $produse, array &$emailuri, array &$rez): array
    {
        $setari = match ($f['declansator']) {
            'abonat_confirmat' => ['liste' => array_values(array_map(static function (int $l) use ($liste): int {
                if (!isset($liste[$l])) {
                    throw new EroareImport('lista MailPoet ' . $l . ' a unei automatizări nu s-a importat; nimic scris');
                }
                return $liste[$l];
            }, (array) $f['setari']['liste_mp'])), 'doar_noi' => false],
            'comanda_finalizata' => ['produse' => array_values(array_map(static fn (int $p): int => $produse[$p], (array) $f['setari']['produse_wc'])),
                'categorii' => [], 'doar_prima' => false],
            default => [],
        };
        $q = $db->prepare('SELECT id FROM automatizari WHERE mailpoet_id = ?');
        $q->execute([(int) $f['mailpoet_id']]);
        $id = (int) ($q->fetchColumn() ?: 0);
        $nou = $id === 0;
        if ($nou) {
            $db->prepare("INSERT INTO automatizari (nume, stare, declansator, setari_json, permite_reintrarea, sablon, mailpoet_id) VALUES (?, 'ciorna', ?, ?, ?, NULL, ?)")
                ->execute([$f['nume'], $f['declansator'], (string) json_encode($setari, JSON_UNESCAPED_UNICODE), $f['permite_reintrarea'] ? 1 : 0, (int) $f['mailpoet_id']]);
            $id = (int) $db->lastInsertId();
        } else {
            $db->prepare('UPDATE automatizari SET nume = ?, declansator = ?, setari_json = ?, permite_reintrarea = ? WHERE id = ?')
                ->execute([$f['nume'], $f['declansator'], (string) json_encode($setari, JSON_UNESCAPED_UNICODE), $f['permite_reintrarea'] ? 1 : 0, $id]);
        }
        // Emailurile fluxului (și cele nefolosite, cu trimiteri).
        $cauta = $db->prepare('SELECT id FROM automatizari_emailuri WHERE mailpoet_id = ?');
        foreach ($pa->emailuri as $mp => $e) {
            if ((int) $e['automatizare_mp'] !== (int) $f['mailpoet_id']) {
                continue;
            }
            $blocuri = NewsletterService::normalizeBlocks($e['blocuri']);
            $valori = [$id, $e['nume'], $e['subiect'], (string) json_encode($blocuri, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                NewsletterService::renderHtmlFromBlocks($blocuri, $e['subiect']), $e['hash'] !== '' ? mb_substr($e['hash'], 0, 150) : null, $e['html'], $e['text']];
            $cauta->execute([(int) $mp]);
            $idEmail = (int) ($cauta->fetchColumn() ?: 0);
            if ($idEmail > 0) {
                $db->prepare('UPDATE automatizari_emailuri SET automatizare_id = ?, nume = ?, subiect = ?, blocks_json = ?, html_content = ?, mailpoet_hash = ?,
                    mailpoet_html = ?, mailpoet_text = ? WHERE id = ?')->execute(array_merge($valori, [$idEmail]));
            } else {
                $db->prepare('INSERT INTO automatizari_emailuri (automatizare_id, nume, subiect, blocks_json, html_content, mailpoet_hash, mailpoet_html, mailpoet_text,
                    mailpoet_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute(array_merge($valori, [(int) $mp]));
                $idEmail = (int) $db->lastInsertId();
            }
            $r = $db->prepare('SELECT nume, subiect, blocks_json FROM automatizari_emailuri WHERE id = ?');
            $r->execute([$idEmail]);
            Amprente::scrie($db, self::FEL_EMAIL, (string) $idEmail, self::hashEmail((array) $r->fetch(PDO::FETCH_ASSOC)), (int) $mp);
            $emailuri[(int) $mp] = $idEmail;
            $rez['emailuri']++;
        }
        // Pașii, unul după altul (graful motorului: următorul), cu id-ul MailPoet al fiecăruia.
        $db->prepare('DELETE FROM automatizari_pasi WHERE automatizare_id = ?')->execute([$id]);
        $insert = $db->prepare('INSERT INTO automatizari_pasi (automatizare_id, cheie, tip, setari_json, urmator, da, nu, ordine, mailpoet_pas)
            VALUES (?, ?, ?, ?, ?, NULL, NULL, ?, ?)');
        $pasi = array_values($f['pasi']);
        foreach ($pasi as $i => $pas) {
            $s = $pas['setari'];
            if ($pas['tip'] === 'email') {
                $s = ['email_id' => $emailuri[(int) $s['email_mp']] ?? 0] + (!empty($s['serviciu']) ? ['serviciu' => true] : []);
            }
            $insert->execute([$id, $pas['cheie'], $pas['tip'], (string) json_encode(\App\Support\Automatizari\Catalog::setariPas($pas['tip'], $s), JSON_UNESCAPED_UNICODE),
                $pasi[$i + 1]['cheie'] ?? null, $i + 1, $pas['mailpoet_pas']]);
            $rez['pasi']++;
        }
        Amprente::scrie($db, self::FEL_FLUX, (string) $id, self::hashFlux($db, $id), (int) $f['mailpoet_id']);
        return [$id, $nou];
    }

    /**
     * Rulările, cu jurnalul lor. O rulare scrisă de importul de dinainte și mișcată de atunci pe site rămâne cum e.
     *
     * @param array<int, int> $fluxuri
     * @param array<int, int> $abonati
     * @param array<int, int> $liste
     * @param array<string, int> $rez
     * @return array<int, int> mailpoet_id → id-ul rulării CMS
     */
    private static function rulari(PDO $db, PlanAutomatizari $pa, array $fluxuri, array $abonati, array $liste, array &$rez): array
    {
        $harta = [];
        $amprente = Amprente::toate($db);
        $existenta = $db->prepare('SELECT * FROM automatizari_rulari WHERE mailpoet_id = ?');
        $email = $db->prepare('SELECT email, first_name FROM newsletter_subscribers WHERE id = ?');
        $comanda = $db->prepare('SELECT id, order_number, total FROM orders WHERE wc_id = ? AND deleted_at IS NULL ORDER BY id LIMIT 1');
        $jurnal = $db->prepare('INSERT INTO automatizari_jurnal (automatizare_id, rulare_id, pas_cheie, eveniment, detalii, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($pa->rulari as $mp => $r) {
            $a = $fluxuri[(int) $r['automatizare_mp']] ?? 0;
            $ab = $abonati[(int) $r['abonat_mp']] ?? 0;
            if ($a <= 0 || $ab <= 0) {
                continue; // abonatul a rămas al site-ului nou (șters la cererea lui): rularea lui nu se aduce
            }
            $email->execute([$ab]);
            $s = $email->fetch(PDO::FETCH_ASSOC);
            if (!is_array($s)) {
                continue;
            }
            $adresa = strtolower(trim((string) $s['email']));
            $context = ['prenume' => trim((string) $s['first_name'])];
            $lista = $r['lista_mp'] !== null ? ($liste[(int) $r['lista_mp']] ?? 0) : 0;
            if ($lista > 0) {
                $context['lista_id'] = $lista;
            }
            $idComanda = null;
            $eveniment = 'mailpoet:' . (int) $mp;
            if ($r['comanda_wc'] !== null && (int) $r['comanda_wc'] > 0) {
                $comanda->execute([(int) $r['comanda_wc']]);
                $c = $comanda->fetch(PDO::FETCH_ASSOC);
                if (is_array($c)) {
                    $idComanda = (int) $c['id'];
                    $eveniment = 'finalizata:' . $idComanda;
                    $context += ['numar_comanda' => (string) $c['order_number'], 'total_comanda' => (float) $c['total']];
                }
            }
            $reintrare = (bool) $pa->fluxuri[(int) $r['automatizare_mp']]['permite_reintrarea'];
            $randuri = ['automatizare_id' => $a, 'email' => $adresa, 'abonat_id' => $r['cu_abonat'] ? $ab : null, 'comanda_id' => $idComanda,
                'context_json' => (string) json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'stare' => $r['stare'], 'pas_curent' => $r['pas_curent'],
                'pas_inceput_la' => $r['pas_inceput_la'], 'urmatoarea_la' => $r['urmatoarea_la'], 'motiv_iesire' => $r['motiv'], 'intrata_la' => $r['intrata_la'],
                'terminata_la' => $r['terminata_la']];
            $existenta->execute([(int) $mp]);
            $e = $existenta->fetch(PDO::FETCH_ASSOC);
            if (is_array($e)) {
                $id = (int) $e['id'];
                $harta[(int) $mp] = $id;
                $stiut = $amprente[self::FEL_RULARE . ':' . $id] ?? null;
                if ($stiut !== null && $stiut !== self::hashRulare($e)) {
                    $rez['rulari_pastrate']++;
                    continue; // mișcată de cronul site-ului nou: rămâne
                }
                $db->prepare('UPDATE automatizari_rulari SET ' . implode(', ', array_map(static fn (string $k): string => $k . ' = ?', array_keys($randuri)))
                    . ', revendicata_de = NULL WHERE id = ?')->execute(array_merge(array_values($randuri), [$id]));
                $db->prepare('DELETE FROM automatizari_jurnal WHERE rulare_id = ?')->execute([$id]);
            } else {
                $id = 0;
                // Cheia motorului: adresa (o singură dată pe persoană) sau adresa și evenimentul (cu reintrarea). Două rulări MailPoet cu
                // aceeași cheie (reintrarea schimbată între timp în MailPoet): a doua primește cheia rulării MailPoet.
                foreach ([Rulari::amprenta($adresa, $reintrare ? $eveniment : null), Rulari::amprenta($adresa, 'mailpoet:' . (int) $mp)] as $cheie) {
                    $ins = $db->prepare('INSERT IGNORE INTO automatizari_rulari (cheie_unica, mailpoet_id, ' . implode(', ', array_keys($randuri)) . ') VALUES (?, ?, '
                        . implode(', ', array_fill(0, count($randuri), '?')) . ')');
                    $ins->execute(array_merge([$cheie, (int) $mp], array_values($randuri)));
                    if ($ins->rowCount() === 1) {
                        $id = (int) $db->lastInsertId();
                        break;
                    }
                }
                if ($id === 0) {
                    throw new EroareImport('rularea MailPoet ' . (int) $mp . ' nu se poate scrie (cheia ei e deja a altei rulări); nimic scris');
                }
                $harta[(int) $mp] = $id;
            }
            foreach ($r['jurnal'] as $j) {
                $jurnal->execute([$a, $id, $j['pas'], $j['eveniment'], $j['detalii'] !== '' ? mb_substr($j['detalii'], 0, 255) : null, $j['la']]);
            }
            $q = $db->prepare('SELECT * FROM automatizari_rulari WHERE id = ?');
            $q->execute([$id]);
            Amprente::scrie($db, self::FEL_RULARE, (string) $id, self::hashRulare((array) $q->fetch(PDO::FETCH_ASSOC)), (int) $mp);
            $rez['rulari']++;
        }
        return $harta;
    }

    /**
     * Trimiterile din cozile vechi (deschiderile și clicurile lor) și legătura fiecărei cozi cu emailul și trimiterea ei.
     *
     * @param array<int, int> $rulari
     * @param array<int, int> $emailuri
     * @param array<int, int> $abonati
     * @param array<string, int> $rez
     */
    private static function trimiteri(PDO $db, PlanAutomatizari $pa, array $rulari, array $emailuri, array $abonati, array &$rez): void
    {
        $scrie = $db->prepare("INSERT INTO automatizari_trimiteri (rulare_id, automatizare_id, pas_cheie, email_id, abonat_id, stare, incercari, eroare, trimis_la,
            deschis_la, deschideri, clic_la, clicuri, created_at) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE email_id = VALUES(email_id), abonat_id = VALUES(abonat_id), stare = VALUES(stare), eroare = VALUES(eroare), trimis_la = VALUES(trimis_la),
            deschis_la = LEAST(COALESCE(deschis_la, VALUES(deschis_la)), COALESCE(VALUES(deschis_la), deschis_la)), deschideri = GREATEST(deschideri, VALUES(deschideri)),
            clic_la = LEAST(COALESCE(clic_la, VALUES(clic_la)), COALESCE(VALUES(clic_la), clic_la)), clicuri = GREATEST(clicuri, VALUES(clicuri))");
        $id = $db->prepare('SELECT id FROM automatizari_trimiteri WHERE rulare_id = ? AND pas_cheie = ?');
        $automatizare = $db->prepare('SELECT automatizare_id FROM automatizari_rulari WHERE id = ?');
        $coada = $db->prepare('UPDATE newsletter_mailpoet_cozi SET email_automatizare_id = ?, trimitere_automatizare_id = ? WHERE coada_id = ?');
        $legate = [];
        foreach ($pa->trimiteri as $t) {
            $rulare = $rulari[(int) $t['rulare_mp']] ?? 0;
            $email = $emailuri[(int) $t['email_mp']] ?? 0;
            if ($rulare <= 0 || $email <= 0) {
                continue;
            }
            $automatizare->execute([$rulare]);
            $a = (int) $automatizare->fetchColumn();
            $ab = $t['abonat_mp'] !== null ? ($abonati[(int) $t['abonat_mp']] ?? null) : null;
            $scrie->execute([$rulare, $a, $t['pas_cheie'], $email, $ab, $t['stare'], $t['eroare'], $t['trimis_la'], $t['deschis_la'],
                $t['deschideri'], $t['clic_la'], $t['clicuri'], $t['creat']]);
            $id->execute([$rulare, $t['pas_cheie']]);
            $idTrimitere = (int) $id->fetchColumn();
            $coada->execute([$email, $idTrimitere > 0 ? $idTrimitere : null, (int) $t['coada']]);
            $legate[(int) $t['coada']] = true;
            $rez['trimiteri']++;
        }
        $doarEmail = $db->prepare('UPDATE newsletter_mailpoet_cozi SET email_automatizare_id = ? WHERE coada_id = ?');
        foreach ($pa->coziEmail as $q => $mp) {
            if (isset($emailuri[$mp])) {
                if (!isset($legate[$q])) {
                    $doarEmail->execute([$emailuri[$mp], $q]);
                }
                $rez['cozi']++;
            }
        }
    }
}
