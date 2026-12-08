<?php

declare(strict_types=1);

namespace App\Support\Automatizari;

use PDO;
use Throwable;

/**
 * Pagina „Statistici” a unei automatizări (`GET /admin/automatizari/{id}/statistici`, cerută de proprietar pe 3 dec 2026: „cine a
 * deschis și alte chestii”): doar citiri, pe tabelele fluxului (`automatizari_rulari`, `automatizari_trimiteri`,
 * `automatizari_emailuri`) și, pentru codurile de reducere, pe `coupons` (lotul `automatizare-<id>` al lui CoduriReducere).
 *
 * Aceleași definiții ca lista (Flux::lista): „În procesare” = rulările `activa` / `in_lucru`, „Ieșite” = restul (au terminat sau
 * au ieșit); un email „trimis” = o trimitere `sent` a unui pas „Trimite email” (`email_id` nenul; anunțurile către administrator
 * nu se numără), „deschis” / „clic” = trimiterea trimisă are `deschis_la` / `clic_la` (deci unice: o dată pe email). Un cod e
 * „folosit” când cuponul lui are `used_at` (pus în tranzacția comenzii care l-a folosit; Cupoane → Coduri unice, „Folosite”).
 *
 * Deschiderile sunt un minim: cine a refuzat urmărirea (`newsletter_subscribers.fara_urmarire`), cine nu e abonat (emailurile de
 * serviciu) și programele care nu încarcă pozele nu lasă nicio urmă, iar Apple Mail le încarcă pe toate singur.
 */
final class Statistici
{
    public const PE_PAGINA = 50;

    /** Filtrele listei de oameni (`?filtru=`), cu etichetele tab-urilor. */
    public const FILTRE = [
        'toti' => 'Toți',
        'deschis' => 'Au deschis',
        'nedeschis' => 'N-au deschis',
        'clic' => 'Au dat clic',
        'in_procesare' => 'În procesare',
        'iesiti' => 'Ieșiți',
    ];

    /** Motivele ieșirii din flux (`automatizari_rulari.motiv_iesire`: Motor, Rulari, Servicii, Flux), pe românește. */
    public const MOTIVE = [
        'terminat' => 'a ajuns la capătul fluxului',
        'neabonat' => 'nu mai e abonat (dezabonat, respins sau șters)',
        'a_cumparat' => 'a cumpărat între timp',
        'automatizare_stearsa' => 'automatizarea a fost ștearsă',
        'pas_sters' => 'pasul la care aștepta a fost șters',
        'comanda_anulata' => 'comanda a fost anulată',
        'comanda_stearsa' => 'comanda a fost ștearsă',
        'plata_neconfirmata' => 'plata comenzii nu s-a confirmat',
        'eroare_trimitere' => 'emailul nu a putut fi trimis (3 încercări)',
        'declansator_schimbat' => 'declanșatorul fluxului s-a schimbat',
        'adresa_invalida' => 'adresa de email nu e validă',
        'oprit_de_destinatar' => 'a cerut să nu mai primească aceste emailuri',
        'lista_oprire_lipsa' => 'lipsește tabelul opririlor (migrările)',
        'cont_sters' => 'contul a fost șters',
        'cont_schimbat' => 'contul are acum altă adresă',
        'a_platit' => 'a plătit cotizația',
        'rambursata' => 'plata a fost rambursată',
        'a_donat' => 'a donat din nou',
        'reactivata' => 'donația lunară a pornit iar',
        'donatie_oprita' => 'donația lunară s-a oprit',
        'confirmat' => 'și-a confirmat adresa',
        's_a_logat' => 's-a logat între timp',
        'plugin_oprit' => 'modulul de care ține fluxul e oprit',
    ];

    private const IN_PROCESARE = "('activa', 'in_lucru')";

    /**
     * Cifrele de sus: intrate / în procesare / ieșite, emailurile (trimise, eșuate, deschise, clicuri) și codurile de reducere
     * (`coduri_generate` / `coduri_folosite`, null dacă tabelul cupoanelor nu se poate citi).
     *
     * @param array<string, array<string, mixed>> $pasi
     * @return array<string, mixed>
     */
    public static function rezumat(PDO $db, int $id, array $pasi): array
    {
        $rezumat = Flux::numere($db, $id);
        $stmt = $db->prepare(
            "SELECT COALESCE(SUM(stare = 'sent'), 0) AS trimise, COALESCE(SUM(stare = 'failed'), 0) AS esuate,
                    COALESCE(SUM(stare = 'sent' AND deschis_la IS NOT NULL), 0) AS deschise,
                    COALESCE(SUM(stare = 'sent' AND clic_la IS NOT NULL), 0) AS clicuri
             FROM automatizari_trimiteri WHERE automatizare_id = :a AND email_id IS NOT NULL"
        );
        $stmt->execute(['a' => $id]);
        $e = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        foreach (['trimise', 'esuate', 'deschise', 'clicuri'] as $cheie) {
            $rezumat[$cheie] = (int) ($e[$cheie] ?? 0);
        }
        $rezumat['are_pas_cod'] = false;
        foreach ($pasi as $pas) {
            if (($pas['tip'] ?? '') === 'cod_reducere') {
                $rezumat['are_pas_cod'] = true;
            }
        }
        $rezumat['coduri_generate'] = null;
        $rezumat['coduri_folosite'] = null;
        try {
            $stmt = $db->prepare('SELECT COUNT(*) AS generate, COALESCE(SUM(used_at IS NOT NULL), 0) AS folosite FROM coupons
                WHERE import_batch = :lot AND is_unique = 1');
            $stmt->execute(['lot' => 'automatizare-' . $id]);
            $c = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $rezumat['coduri_generate'] = (int) ($c['generate'] ?? 0);
            $rezumat['coduri_folosite'] = (int) ($c['folosite'] ?? 0);
        } catch (Throwable) {
        }
        return $rezumat;
    }

    /**
     * Un rând pe fiecare pas „Trimite email” (în ordinea fluxului, apoi pașii șterși care au trimis ceva): emailul, subiectul,
     * trimise, eșuate, deschise, clicuri.
     *
     * @param array<string, array<string, mixed>> $pasi
     * @param array<int, array<string, mixed>> $emailuri Flux::emailuri
     * @return list<array<string, mixed>>
     */
    public static function pePasi(PDO $db, int $id, array $pasi, array $emailuri): array
    {
        $numere = [];
        $stmt = $db->prepare(
            "SELECT pas_cheie, MAX(email_id) AS email_id, SUM(stare = 'sent') AS trimise, SUM(stare = 'failed') AS esuate,
                    SUM(stare = 'sent' AND deschis_la IS NOT NULL) AS deschise, SUM(stare = 'sent' AND clic_la IS NOT NULL) AS clicuri
             FROM automatizari_trimiteri WHERE automatizare_id = :a AND email_id IS NOT NULL GROUP BY pas_cheie"
        );
        $stmt->execute(['a' => $id]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $numere[(string) $r['pas_cheie']] = $r;
        }
        $randuri = [];
        $rand = static function (string $cheie, int $emailId, bool $sters) use ($numere, $emailuri): array {
            $n = $numere[$cheie] ?? [];
            $email = $emailuri[$emailId] ?? null;
            return [
                'pas' => $cheie,
                'nume' => $email !== null ? (string) $email['nume'] : 'Email șters',
                'subiect' => $email !== null ? (string) $email['subiect'] : '',
                'sters' => $sters,
                'trimise' => (int) ($n['trimise'] ?? 0),
                'esuate' => (int) ($n['esuate'] ?? 0),
                'deschise' => (int) ($n['deschise'] ?? 0),
                'clicuri' => (int) ($n['clicuri'] ?? 0),
            ];
        };
        $ordonati = $pasi;
        uasort($ordonati, static fn (array $a, array $b): int => $a['ordine'] <=> $b['ordine']);
        foreach ($ordonati as $cheie => $pas) {
            if ($pas['tip'] === 'email') {
                $randuri[] = $rand((string) $cheie, (int) ($pas['setari']['email_id'] ?? 0), false);
            }
        }
        foreach ($numere as $cheie => $n) {
            if (!isset($pasi[$cheie]) || $pasi[$cheie]['tip'] !== 'email') {
                $randuri[] = $rand((string) $cheie, (int) $n['email_id'], true);
            }
        }
        return $randuri;
    }

    /** @return array{0: string, 1: array<string, string|int>} condiția WHERE a listei de oameni (fără filtru) și parametrii */
    private static function unde(int $id, string $q): array
    {
        $unde = 'r.automatizare_id = :a';
        $parametri = ['a' => $id];
        if ($q !== '') {
            $unde .= ' AND r.email LIKE :q';
            $parametri['q'] = '%' . addcslashes($q, '%_\\') . '%';
        }
        return [$unde, $parametri];
    }

    /** Rularea are un email trimis deschis / cu un clic (unicul rulare + pas e indexul căutării). */
    private static function exista(string $coloana): string
    {
        return "EXISTS (SELECT 1 FROM automatizari_trimiteri t WHERE t.rulare_id = r.id AND t.email_id IS NOT NULL AND t.stare = 'sent'
            AND t." . $coloana . ' IS NOT NULL)';
    }

    /** Câți oameni are fiecare filtru (cu căutarea aplicată). @return array<string, int> */
    public static function numereFiltre(PDO $db, int $id, string $q): array
    {
        [$unde, $parametri] = self::unde($id, $q);
        $stmt = $db->prepare('SELECT COUNT(*) AS toti, COALESCE(SUM(r.stare IN ' . self::IN_PROCESARE . '), 0) AS in_procesare,
                COALESCE(SUM(' . self::exista('deschis_la') . '), 0) AS deschis, COALESCE(SUM(' . self::exista('clic_la') . '), 0) AS clic
            FROM automatizari_rulari r WHERE ' . $unde);
        $stmt->execute($parametri);
        $n = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $toti = (int) ($n['toti'] ?? 0);
        return ['toti' => $toti, 'deschis' => (int) ($n['deschis'] ?? 0), 'nedeschis' => $toti - (int) ($n['deschis'] ?? 0),
            'clic' => (int) ($n['clic'] ?? 0), 'in_procesare' => (int) ($n['in_procesare'] ?? 0),
            'iesiti' => $toti - (int) ($n['in_procesare'] ?? 0)];
    }

    /**
     * O pagină din lista oamenilor (cei mai noi primii): adresa, intrarea, starea (cu pasul sau motivul), câte emailuri a
     * primit, prima deschidere, primul clic, codul de reducere și dacă a fost folosit.
     *
     * @param array<string, mixed> $automatizare Flux::citeste
     * @param array<string, array<string, mixed>> $pasi
     * @param array<int, array<string, mixed>> $emailuri
     * @return array{total: int, pagina: int, pagini: int, randuri: list<array<string, mixed>>}
     */
    public static function oameni(PDO $db, array $automatizare, array $pasi, array $emailuri, string $filtru, string $q, int $pagina): array
    {
        $id = (int) $automatizare['id'];
        [$unde, $parametri] = self::unde($id, $q);
        $unde .= match ($filtru) {
            'deschis' => ' AND ' . self::exista('deschis_la'),
            'nedeschis' => ' AND NOT ' . self::exista('deschis_la'),
            'clic' => ' AND ' . self::exista('clic_la'),
            'in_procesare' => ' AND r.stare IN ' . self::IN_PROCESARE,
            'iesiti' => ' AND r.stare NOT IN ' . self::IN_PROCESARE,
            default => '',
        };
        $stmt = $db->prepare('SELECT COUNT(*) FROM automatizari_rulari r WHERE ' . $unde);
        $stmt->execute($parametri);
        $total = (int) $stmt->fetchColumn();
        $pagini = max(1, (int) ceil($total / self::PE_PAGINA));
        $pagina = min(max(1, $pagina), $pagini);
        $stmt = $db->prepare('SELECT r.id, r.email, r.abonat_id, r.stare, r.pas_curent, r.motiv_iesire, r.intrata_la, r.terminata_la,
                r.urmatoarea_la, r.context_json
            FROM automatizari_rulari r WHERE ' . $unde . ' ORDER BY r.id DESC LIMIT ' . self::PE_PAGINA . ' OFFSET ' . (($pagina - 1) * self::PE_PAGINA));
        $stmt->execute($parametri);
        $rulari = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rulari === []) {
            return ['total' => $total, 'pagina' => $pagina, 'pagini' => $pagini, 'randuri' => []];
        }

        // Emailurile fiecărei rulări din pagină (o citire pentru toată pagina).
        $iduri = array_map(static fn (array $r): int => (int) $r['id'], $rulari);
        $semne = implode(',', array_fill(0, count($iduri), '?'));
        $trimiteri = [];
        $stmt = $db->prepare("SELECT rulare_id, SUM(stare = 'sent') AS primite, SUM(stare = 'sent' AND abonat_id IS NOT NULL) AS catre_abonat,
                MIN(CASE WHEN stare = 'sent' THEN deschis_la END) AS deschis_la, MIN(CASE WHEN stare = 'sent' THEN clic_la END) AS clic_la
            FROM automatizari_trimiteri WHERE rulare_id IN (" . $semne . ') AND email_id IS NOT NULL GROUP BY rulare_id');
        $stmt->execute($iduri);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $t) {
            $trimiteri[(int) $t['rulare_id']] = $t;
        }

        // Cine a refuzat urmărirea: la el „deschis” nu se poate ști.
        $faraUrmarire = [];
        $abonati = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) ($r['abonat_id'] ?? 0), $rulari))));
        if ($abonati !== []) {
            try {
                $stmt = $db->prepare('SELECT id FROM newsletter_subscribers WHERE fara_urmarire = 1 AND id IN ('
                    . implode(',', array_fill(0, count($abonati), '?')) . ')');
                $stmt->execute($abonati);
                $faraUrmarire = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []), true);
            } catch (Throwable) {
                $faraUrmarire = [];
            }
        }

        // Codurile de reducere din context și cupoanele lor.
        $coduri = [];
        foreach ($rulari as $r) {
            $context = json_decode((string) ($r['context_json'] ?? ''), true);
            $cod = is_array($context) && is_array($context['cod_reducere'] ?? null) ? trim((string) ($context['cod_reducere']['cod'] ?? '')) : '';
            if ($cod !== '') {
                $coduri[(int) $r['id']] = $cod;
            }
        }
        $cupoane = [];
        if ($coduri !== []) {
            $lista = array_values(array_unique($coduri));
            try {
                $stmt = $db->prepare('SELECT code, used_at, ends_at FROM coupons WHERE code IN (' . implode(',', array_fill(0, count($lista), '?')) . ')');
                $stmt->execute($lista);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
                    $cupoane[strtoupper((string) $c['code'])] = $c;
                }
            } catch (Throwable) {
                $cupoane = null;
            }
        }

        // Și un flux al comenzilor cu un email de serviciu după cumpărare (pista J): cine nu e abonat l-a primit fără urmărire.
        $serviciu = Catalog::eServiciu((string) $automatizare['declansator'])
            || Flux::areEmailServiciu((string) $automatizare['declansator'], Flux::pasi($db, (int) $automatizare['id']));
        $acum = Ceas::acum()->format('Y-m-d H:i:s');
        $randuri = [];
        foreach ($rulari as $r) {
            $rid = (int) $r['id'];
            $t = $trimiteri[$rid] ?? [];
            $primite = (int) ($t['primite'] ?? 0);
            $stare = (string) $r['stare'];
            $cod = $coduri[$rid] ?? '';
            $stareCod = '';
            if ($cod !== '') {
                $cupon = is_array($cupoane) ? ($cupoane[strtoupper($cod)] ?? null) : null;
                $stareCod = match (true) {
                    $cupoane === null => 'necunoscut',
                    $cupon === null => 'sters',
                    trim((string) ($cupon['used_at'] ?? '')) !== '' => 'folosit',
                    trim((string) ($cupon['ends_at'] ?? '')) !== '' && (string) $cupon['ends_at'] < $acum => 'expirat',
                    default => 'nefolosit',
                };
            }
            $randuri[] = [
                'id' => $rid,
                'email' => (string) $r['email'],
                'intrata_la' => (string) $r['intrata_la'],
                'terminata_la' => (string) ($r['terminata_la'] ?? ''),
                'stare' => in_array($stare, ['activa', 'in_lucru'], true) ? 'in_procesare' : ($stare === 'terminata' ? 'terminat' : 'iesit'),
                'pas' => in_array($stare, ['activa', 'in_lucru'], true) ? self::etichetaPas($pasi[(string) ($r['pas_curent'] ?? '')] ?? null, $emailuri) : '',
                'urmatoarea_la' => (string) ($r['urmatoarea_la'] ?? ''),
                'motiv' => $stare === 'iesita' ? self::motiv((string) ($r['motiv_iesire'] ?? '')) : '',
                'primite' => $primite,
                'deschis_la' => (string) ($t['deschis_la'] ?? ''),
                'clic_la' => (string) ($t['clic_la'] ?? ''),
                // „Nu se știe”: a refuzat urmărirea, sau un email de serviciu către cine nu era abonat (plecat fără pixel).
                'urmarit' => !isset($faraUrmarire[(int) ($r['abonat_id'] ?? 0)]) && !($serviciu && $primite > 0 && (int) ($t['catre_abonat'] ?? 0) === 0),
                'cod' => $cod,
                'stare_cod' => $stareCod,
                'cupon_folosit_la' => $stareCod === 'folosit' ? (string) $cupoane[strtoupper($cod)]['used_at'] : '',
            ];
        }
        return ['total' => $total, 'pagina' => $pagina, 'pagini' => $pagini, 'randuri' => $randuri];
    }

    /** Motivul ieșirii pe românește (un cod necunoscut rămâne cum e). */
    public static function motiv(string $cod): string
    {
        return self::MOTIVE[$cod] ?? ($cod !== '' ? $cod : 'motiv necunoscut');
    }

    /**
     * Pasul la care stă cineva, cum îl arată editorul: „Așteaptă 3 zile”, „Trimite email „Bun venit””, „Dacă / altfel: A deschis
     * emailul anterior”, altfel numele pasului din catalog.
     *
     * @param array<string, mixed>|null $pas
     * @param array<int, array<string, mixed>> $emailuri
     */
    public static function etichetaPas(?array $pas, array $emailuri): string
    {
        if ($pas === null) {
            return '';
        }
        $tip = (string) $pas['tip'];
        $s = (array) ($pas['setari'] ?? []);
        $eticheta = (string) (Catalog::PASI[$tip]['eticheta'] ?? $tip);
        switch ($tip) {
            case 'asteapta':
                $n = (int) ($s['cat'] ?? 1);
                $unitati = ['minute' => ['minut', 'minute'], 'ore' => ['oră', 'ore'], 'zile' => ['zi', 'zile'], 'saptamani' => ['săptămână', 'săptămâni']];
                $forme = $unitati[(string) ($s['unitate'] ?? 'zile')] ?? $unitati['zile'];
                $cuDe = $n >= 20 && ($n % 100 === 0 || $n % 100 >= 20);
                return $eticheta . ' ' . $n . ' ' . ($n === 1 ? $forme[0] : ($cuDe ? 'de ' : '') . $forme[1]);
            case 'email':
                $email = $emailuri[(int) ($s['email_id'] ?? 0)] ?? null;
                return $email !== null ? $eticheta . ' „' . (string) $email['nume'] . '”' : $eticheta;
            case 'daca':
                return $eticheta . ': ' . (string) (Catalog::CONDITII[(string) ($s['conditie'] ?? '')] ?? '');
        }
        return $eticheta;
    }
}
