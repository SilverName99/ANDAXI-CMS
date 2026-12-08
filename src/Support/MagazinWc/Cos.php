<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use App\Support\DateEvenimente\Alegere;
use PDO;

/**
 * Coșul magazinului în forma WooCommerce (pista G; docs/MAGAZIN-WC.md, „G. Magazinul, partea 1”), în sesiunea vizitatorului
 * (`$_SESSION['wc_cos']`), separat de coșul CMS-ului (închis pe un site `magazin_wc`, decizia D5):
 *
 *  - rândurile, după cheia rândului (32 hexa, ca WooCommerce: md5 din id-ul produsului și datele rândului), cu id-ul WooCommerce
 *    al produsului, cantitatea și datele afișate sub nume (data aleasă a unui atelier, pista K: `date`, perechi etichetă–valoare,
 *    și `data_id`, id-ul datei din `produse_date`; DateEvenimente\Alegere);
 *  - rândurile eliminate (pentru „Anulezi?” / „revii?”), cel mult 10;
 *  - cupoanele aplicate (codurile, în ordinea aplicării; Cupon);
 *  - notificările WooCommerce de arătat la următoarea pagină a coșului (Notificari).
 *
 * Regulile adăugării sunt ale WooCommerce: un produs care nu se poate cumpăra, epuizat, sau o cantitate peste stocul gestionat e
 * refuzată cu mesajul ei; aceeași cheie adună cantitatea. Prețurile se iau la fiecare citire din produse (nu se îngheață în sesiune).
 */
final class Cos
{
    public const SESIUNE = 'wc_cos';
    private const MAX_ELIMINATE = 10;
    private const MAX_RANDURI = 100;
    public const MAX_CANTITATE = 9999;

    /** Coșul din datele sesiunii date (o regiune: ContextRegiune::sesiune) sau din `$_SESSION`. @return array<string, mixed> */
    public static function din(?array $sesiune = null): array
    {
        $s = $sesiune ?? (session_status() === PHP_SESSION_ACTIVE && is_array($_SESSION ?? null) ? $_SESSION : []);
        $c = is_array($s[self::SESIUNE] ?? null) ? $s[self::SESIUNE] : [];
        $randuri = [];
        foreach (is_array($c['randuri'] ?? null) ? $c['randuri'] : [] as $k => $r) {
            if (is_string($k) && preg_match('/^[a-f0-9]{32}$/', $k) === 1 && is_array($r) && (int) ($r['id'] ?? 0) > 0 && (int) ($r['cant'] ?? 0) > 0) {
                $randuri[$k] = ['id' => (int) $r['id'], 'cant' => min(self::MAX_CANTITATE, (int) $r['cant']), 'date' => self::date($r['date'] ?? []),
                    'data_id' => self::dataId($r['data_id'] ?? null)];
            }
        }
        $eliminate = [];
        foreach (is_array($c['eliminate'] ?? null) ? $c['eliminate'] : [] as $k => $r) {
            if (is_string($k) && preg_match('/^[a-f0-9]{32}$/', $k) === 1 && is_array($r) && (int) ($r['id'] ?? 0) > 0) {
                $eliminate[$k] = ['id' => (int) $r['id'], 'cant' => max(1, min(self::MAX_CANTITATE, (int) ($r['cant'] ?? 1))), 'date' => self::date($r['date'] ?? []),
                    'data_id' => self::dataId($r['data_id'] ?? null)];
            }
        }
        $cupoane = array_values(array_filter(is_array($c['cupoane'] ?? null) ? $c['cupoane'] : [], static fn (mixed $x): bool => is_string($x) && $x !== ''));
        return ['randuri' => $randuri, 'eliminate' => $eliminate, 'cupoane' => $cupoane, 'notificari' => Notificari::curata($c['notificari'] ?? [])];
    }

    /** Scrie coșul în sesiune (care trebuie să fie pornită). */
    public static function salveaza(array $cos): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw new \LogicException('coșul WooCommerce se scrie doar cu sesiunea pornită');
        }
        if (count($cos['eliminate']) > self::MAX_ELIMINATE) {
            $cos['eliminate'] = array_slice($cos['eliminate'], -self::MAX_ELIMINATE, null, true);
        }
        $_SESSION[self::SESIUNE] = $cos;
    }

    /**
     * Cheia rândului (ca `WC_Cart::generate_cart_id`: md5 din id și, cu date, din amprenta lor). Cu o dată aleasă a unui eveniment
     * (pista K) doar din id-ul produsului și al datei: aceeași dată adună cantitatea, alta face un rând nou, chiar dacă între timp
     * s-au schimbat datele ei arătate (nota, ora, etichetele din setare; coșul le ia la fiecare citire din data de acum).
     */
    public static function cheie(int $wcId, array $date = [], ?int $dataId = null): string
    {
        if ($dataId !== null) {
            return md5($wcId . '_' . md5((string) json_encode(['data_id' => $dataId])));
        }
        return md5($date === [] ? (string) $wcId : $wcId . '_' . md5((string) json_encode($date)));
    }

    /** Câte bucăți sunt în coș (ca `get_cart_contents_count`). */
    public static function numar(array $cos): int
    {
        return array_sum(array_map(static fn (array $r): int => (int) $r['cant'], $cos['randuri']));
    }

    /**
     * Adaugă un produs (după id-ul lui WooCommerce). Întoarce [true, cheia] sau [false, mesajul de eroare WooCommerce, HTML]. Un
     * produs-eveniment (pista K) cere data aleasă (`$dataAleasa`: id-ul datei sau ziua ei, din formular, din adresă sau din API),
     * o dată viitoare a lui (DateEvenimente\Alegere::valideaza); rândul primește atunci datele ei arătate și id-ul ei.
     *
     * @param list<array{0: string, 1: string}> $date
     * @return array{0: bool, 1: string}
     */
    public static function adauga(PDO $db, array &$cos, int $wcId, int $cant, array $date = [], ?string $dataAleasa = null): array
    {
        $p = Produse::dupaWc($db, $wcId);
        if ($p === null || !Produse::cumparabil($p)) {
            return [false, 'Ne pare rău, acest produs nu poate fi cumpărat.'];
        }
        if ($cant < 1) {
            return [false, 'Te rog alege o cantitate validă.'];
        }
        if (!Produse::peStoc($p)) {
            return [false, 'Nu poți adăuga &bdquo;' . Pret::titlu((string) $p['name']) . '&rdquo; în coș pentru că produsul nu mai este în stoc.'];
        }
        $alegere = Alegere::valideaza($db, $p, $dataAleasa);
        if (!$alegere['ok']) {
            return [false, (string) $alegere['mesaj']];
        }
        $dataId = $alegere['data'] !== null ? (int) $alegere['data']['id'] : null;
        $date = self::date($alegere['data'] !== null ? Alegere::perechi($db, $alegere['data']) : $date);
        $cheie = self::cheie($wcId, $date, $dataId);
        $inCos = 0;
        foreach ($cos['randuri'] as $r) {
            $inCos += $r['id'] === $wcId ? (int) $r['cant'] : 0;
        }
        $max = Produse::maxim($p);
        if ($max !== null && $inCos + $cant > $max) {
            return [false, 'Nu poți adăuga această cantitate în coș &mdash; avem ' . $max . ' în stoc și ai deja ' . $inCos . ' în coș.'];
        }
        if (!isset($cos['randuri'][$cheie]) && count($cos['randuri']) >= self::MAX_RANDURI) {
            return [false, 'Coșul are prea multe produse.'];
        }
        $cos['randuri'][$cheie] = ['id' => $wcId, 'cant' => min(self::MAX_CANTITATE, (int) ($cos['randuri'][$cheie]['cant'] ?? 0) + $cant), 'date' => $date,
            'data_id' => $dataId];
        unset($cos['eliminate'][$cheie]);
        return [true, $cheie];
    }

    /**
     * Cantitatea unui rând; 0 îl elimină (ținut pentru „Anulezi?”). [true, ''] sau [false, mesajul].
     *
     * @return array{0: bool, 1: string}
     */
    public static function cantitate(PDO $db, array &$cos, string $cheie, int $cant): array
    {
        if (!isset($cos['randuri'][$cheie])) {
            return [false, 'Produsul nu mai e în coș.'];
        }
        if ($cant <= 0) {
            self::elimina($cos, $cheie);
            return [true, ''];
        }
        $r = $cos['randuri'][$cheie];
        $p = Produse::dupaWc($db, $r['id']);
        $max = $p !== null ? Produse::maxim($p) : null;
        $alte = 0;
        foreach ($cos['randuri'] as $k => $x) {
            $alte += $k !== $cheie && $x['id'] === $r['id'] ? (int) $x['cant'] : 0;
        }
        if ($max !== null && $alte + $cant > $max) {
            return [false, self::mesajStoc((string) ($p['name'] ?? ''), $max)];
        }
        $cos['randuri'][$cheie]['cant'] = min(self::MAX_CANTITATE, $cant);
        return [true, ''];
    }

    /** Elimină un rând (ținut pentru restaurare); întoarce rândul sau null. @return array<string, mixed>|null */
    public static function elimina(array &$cos, string $cheie): ?array
    {
        if (!isset($cos['randuri'][$cheie])) {
            return null;
        }
        $r = $cos['randuri'][$cheie];
        unset($cos['randuri'][$cheie], $cos['eliminate'][$cheie]);
        $cos['eliminate'][$cheie] = $r;
        return $r;
    }

    /** Pune la loc un rând eliminat („Anulezi?”); întoarce rândul sau null. @return array<string, mixed>|null */
    public static function restaureaza(array &$cos, string $cheie): ?array
    {
        if (!isset($cos['eliminate'][$cheie])) {
            return null;
        }
        $r = $cos['eliminate'][$cheie];
        if (!isset($cos['randuri'][$cheie]) && count($cos['randuri']) >= self::MAX_RANDURI) {
            return null;
        }
        unset($cos['eliminate'][$cheie]);
        $cos['randuri'][$cheie] = ['id' => $r['id'], 'cant' => min(self::MAX_CANTITATE, (int) ($cos['randuri'][$cheie]['cant'] ?? 0) + (int) $r['cant']), 'date' => $r['date'],
            'data_id' => $r['data_id'] ?? null];
        return $r;
    }

    /** Golește coșul (după comandă, pista L). */
    public static function goleste(array &$cos): void
    {
        $cos['randuri'] = [];
        $cos['cupoane'] = [];
    }

    /**
     * Rândurile cu produsele lor, prețul plătit acum, subtotalul rândului; rândurile ale căror produse nu mai există sau nu se mai
     * pot cumpăra sunt scoase din coș (cu mesajul WooCommerce, întors în `scoase`). Pista K: data aleasă a unui produs-eveniment se
     * verifică din nou (`$cuDate`; ștearsă, ascunsă, trecută: rândul iese din coș), iar datele arătate se iau din data de acum
     * (`data` în linie); la dovada regiunilor coșului (starea capturii, fără id-ul datei) nu se verifică.
     *
     * @return array{linii: list<array<string, mixed>>, scoase: list<string>}
     */
    public static function linii(PDO $db, array &$cos, ?int $acum = null, bool $cuDate = true): array
    {
        $linii = [];
        $scoase = [];
        foreach ($cos['randuri'] as $cheie => $r) {
            $p = Produse::dupaWc($db, $r['id']);
            if ($p === null || !Produse::cumparabil($p) || !Produse::peStoc($p)) {
                unset($cos['randuri'][$cheie]);
                $scoase[] = $p === null ? 'Un produs a fost scos din coș pentru că nu mai există.'
                    : '&bdquo;' . Pret::titlu((string) $p['name']) . '&rdquo; a fost scos din coș pentru că nu mai poate fi cumpărat.';
                continue;
            }
            $data = null;
            if ($cuDate) {
                $v = Alegere::verificaRand($db, $p, $r['data_id'] ?? null);
                if (!$v['ok']) {
                    unset($cos['randuri'][$cheie]);
                    $scoase[] = (string) $v['mesaj'];
                    continue;
                }
                if ($v['data'] !== null) {
                    $data = $v['data'];
                    $r['date'] = self::date(Alegere::perechi($db, $data));
                    $cos['randuri'][$cheie]['date'] = $r['date'];
                }
            }
            $pret = Produse::pret($p, $acum);
            $linii[] = ['cheie' => $cheie, 'produs' => $p, 'cant' => (int) $r['cant'], 'date' => $r['date'], 'data' => $data, 'pret' => $pret,
                'subtotal' => round($pret * (int) $r['cant'], 2), 'redus' => $pret < (float) $p['price']];
        }
        // Stocul gestionat față de toate rândurile produsului (ca WC_Cart::check_cart_items: mesajul la fiecare citire, rândurile
        // rămân; checkout-ul, pista L, nu trece cu el). Stocul poate scădea după adăugare, iar „Anulezi?” pune la loc fără să-l
        // mai verifice.
        $peProdus = [];
        foreach ($linii as $l) {
            $peProdus[(int) $l['produs']['wc_id']] = ['produs' => $l['produs'], 'cant' => ($peProdus[(int) $l['produs']['wc_id']]['cant'] ?? 0) + (int) $l['cant']];
        }
        foreach ($peProdus as $x) {
            $max = Produse::maxim($x['produs']);
            if ($max !== null && $x['cant'] > $max) {
                $scoase[] = self::mesajStoc((string) $x['produs']['name'], $max);
            }
        }
        return ['linii' => $linii, 'scoase' => $scoase];
    }

    /**
     * Totalurile coșului: subtotalul, reducerile cupoanelor (pe cod, cu cuponul), totalul. Cupoanele care nu mai sunt valabile se
     * scot (mesajele lor în `scoase`).
     *
     * @param list<array<string, mixed>> $linii
     * @return array{subtotal: float, cupoane: list<array{cod: string, suma: float, cupon: array<string, mixed>}>, reducere: float, total: float, scoase: list<string>}
     */
    public static function totaluri(PDO $db, array &$cos, array $linii, ?int $contId = null): array
    {
        $subtotal = round(array_sum(array_column($linii, 'subtotal')), 2);
        $aplicate = [];
        $scoase = [];
        $ramas = $subtotal;
        $pastrate = [];
        $iduri = [];
        foreach ($cos['cupoane'] as $cod) {
            $c = Cupon::dupaCod($db, $cod);
            // Același cupon de două ori (scris altfel: colația bazei nu deosebește literele mari și accentele) se aplică o dată.
            if ($c !== null && isset($iduri[(int) $c['id']])) {
                continue;
            }
            // Cupoanele de dinaintea lui sunt doar cele rămase (unul scos nu mai contează pentru „doar singur”).
            $eroare = $c === null ? Cupon::mesajInexistent($cod) : Cupon::valideaza($db, $c, $linii, $subtotal, $contId, $pastrate);
            if ($eroare !== null) {
                $scoase[] = $eroare;
                continue;
            }
            $iduri[(int) $c['id']] = true;
            $pastrate[] = (string) $c['code'];
            $suma = min($ramas, Cupon::reducere($db, $c, $linii, $subtotal));
            $ramas = round($ramas - $suma, 2);
            $aplicate[] = ['cod' => (string) $c['code'], 'suma' => round($suma, 2), 'cupon' => $c];
        }
        $cos['cupoane'] = $pastrate;
        $reducere = round(array_sum(array_column($aplicate, 'suma')), 2);
        return ['subtotal' => $subtotal, 'cupoane' => $aplicate, 'reducere' => $reducere, 'total' => max(0.0, round($subtotal - $reducere, 2)), 'scoase' => $scoase];
    }

    /** Mesajul stocului insuficient al WooCommerce (cantitatea cerută peste stocul gestionat). */
    public static function mesajStoc(string $nume, int $max): string
    {
        return 'Ne pare rău, nu avem suficient stoc pentru „' . Pret::e($nume) . '” ca să-ți putem onora comanda (' . $max . ' în stoc). '
            . 'Te rog modifică coșul și încearcă din nou. Ne cerem scuze pentru orice inconveniență cauzată.';
    }

    /** Id-ul datei unui rând (pista K), sau null. */
    private static function dataId(mixed $v): ?int
    {
        return (is_int($v) || (is_string($v) && preg_match('/^\d{1,10}$/D', $v) === 1)) && (int) $v > 0 ? (int) $v : null;
    }

    /** @return list<array{0: string, 1: string}> */
    private static function date(mixed $date): array
    {
        $r = [];
        foreach (is_array($date) ? $date : [] as $d) {
            if (is_array($d) && isset($d[0], $d[1]) && is_string($d[0]) && is_string($d[1]) && $d[0] !== '' && count($r) < 10) {
                $r[] = [mb_substr($d[0], 0, 100), mb_substr($d[1], 0, 500)];
            }
        }
        return $r;
    }
}
