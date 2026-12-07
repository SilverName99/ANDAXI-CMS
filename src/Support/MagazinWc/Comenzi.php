<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use PDO;

/**
 * Comenzile magazinului WooCommerce mutat, citite pentru paginile clientului (pista L; docs/MAGAZIN-WC.md, „L. Checkout-ul și
 * contul”): cele importate din WooCommerce (pista D) și cele plasate aici, în același tabel `orders`, cu aceeași formă (cheia
 * comenzii `wc_order_key`, starea WooCommerce `wc_status`, rândurile cu datele lor în `order_item_meta`).
 *
 * Adresele vechi ale WooCommerce rămân bune: comanda primită și plata unei comenzi după cheie (`?key=wc_order_…`), comanda din
 * cont după numărul ei (`/my-account/view-order/<n>/`: numărul comenzii, care la cele importate e id-ul WooCommerce, sau acest id).
 */
final class Comenzi
{
    /** Etichetele stărilor (coloana `status`, ca la importul comenzilor WooCommerce, pista D) și clasa culorii lor. */
    public const STARI = [
        'pending_payment' => ['În așteptarea plății', 'asteapta'],
        'processing' => ['În procesare', 'proces'],
        'pending' => ['În așteptare', 'asteapta'],
        'completed' => ['Finalizată', 'gata'],
        'cancelled' => ['Anulată', 'anulata'],
        'refunded' => ['Rambursată', 'anulata'],
        'failed' => ['Eșuată', 'anulata'],
    ];

    /** Etichetele metodelor de plată (coloana `payment_method`). */
    public const METODE = [
        'stripe' => 'Card bancar',
        'bank_transfer' => 'Transfer bancar',
        'cod' => 'Ramburs',
        'fara_plata' => 'Fără plată',
    ];

    /** Comanda (neștearsă) cu cheia WooCommerce dată, sau null. @return array<string, mixed>|null */
    public static function dupaCheie(PDO $db, string $cheie): ?array
    {
        if (preg_match('/^wc_order_[A-Za-z0-9]{6,40}$/', $cheie) !== 1) {
            return null;
        }
        $q = $db->prepare('SELECT * FROM orders WHERE wc_order_key = ? AND deleted_at IS NULL LIMIT 1');
        $q->execute([$cheie]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    /** Comanda după id-ul ei din bază (neștearsă), sau null. @return array<string, mixed>|null */
    public static function dupaId(PDO $db, int $id): ?array
    {
        $q = $db->prepare('SELECT * FROM orders WHERE id = ? AND deleted_at IS NULL LIMIT 1');
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    /**
     * Numărul din adresă (`/checkout/order-received/<n>/`, `/my-account/view-order/<n>/`) e al comenzii? Numărul ei, sau id-ul
     * WooCommerce al unei comenzi importate (adresele trimise de WooCommerce în emailuri).
     */
    public static function areNumarul(array $c, string $n): bool
    {
        return $n !== '' && ($n === (string) $c['order_number'] || ((int) ($c['wc_id'] ?? 0) > 0 && $n === (string) (int) $c['wc_id']));
    }

    /** O comandă a contului, după numărul din adresă (vezi areNumarul), sau null. @return array<string, mixed>|null */
    public static function aContului(PDO $db, int $contId, string $n): ?array
    {
        if ($contId <= 0 || $n === '' || strlen($n) > 50) {
            return null;
        }
        $q = $db->prepare('SELECT * FROM orders WHERE user_id = ? AND deleted_at IS NULL AND (order_number = ? OR wc_id = ?) ORDER BY id LIMIT 2');
        $q->execute([$contId, $n, ctype_digit($n) ? (int) $n : -1]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (self::areNumarul($r, $n)) {
                return $r;
            }
        }
        return null;
    }

    /**
     * Comenzile contului, cele mai noi întâi, câte `$pe` pe pagină.
     *
     * @return array{comenzi: list<array<string, mixed>>, total: int, pagini: int}
     */
    public static function aleContului(PDO $db, int $contId, int $pagina = 1, int $pe = 10): array
    {
        $q = $db->prepare('SELECT COUNT(*) FROM orders WHERE user_id = ? AND deleted_at IS NULL');
        $q->execute([$contId]);
        $total = (int) $q->fetchColumn();
        $pagini = max(1, (int) ceil($total / $pe));
        $pagina = max(1, min($pagina, $pagini));
        $q = $db->prepare('SELECT * FROM orders WHERE user_id = ? AND deleted_at IS NULL ORDER BY created_at DESC, id DESC LIMIT ' . (int) $pe
            . ' OFFSET ' . (int) (($pagina - 1) * $pe));
        $q->execute([$contId]);
        return ['comenzi' => $q->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'pagini' => $pagini];
    }

    /** Câte produse are fiecare comandă (suma cantităților), pentru lista din cont. @param list<int> $iduri @return array<int, int> */
    public static function bucati(PDO $db, array $iduri): array
    {
        $iduri = array_values(array_filter(array_map('intval', $iduri), static fn (int $x): bool => $x > 0));
        if ($iduri === []) {
            return [];
        }
        $q = $db->prepare('SELECT order_id, SUM(quantity) FROM order_items WHERE order_id IN (' . implode(',', array_fill(0, count($iduri), '?')) . ') GROUP BY order_id');
        $q->execute($iduri);
        $r = [];
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$id, $n]) {
            $r[(int) $id] = (int) $n;
        }
        return $r;
    }

    /**
     * Rândurile comenzii: numele, cantitatea, prețul rândului și datele arătate sub nume (data aleasă a unui atelier; fără cheile
     * interne, cele care încep cu `_`).
     *
     * @return list<array{nume: string, cant: int, total: float, date: list<array{0: string, 1: string}>, produs: ?int}>
     */
    public static function linii(PDO $db, int $comanda): array
    {
        $q = $db->prepare('SELECT id, product_id, product_name, quantity, line_total FROM order_items WHERE order_id = ? ORDER BY id');
        $q->execute([$comanda]);
        $linii = $q->fetchAll(PDO::FETCH_ASSOC);
        $date = [];
        if ($linii !== []) {
            $ids = array_map(static fn (array $l): int => (int) $l['id'], $linii);
            $m = $db->prepare('SELECT order_item_id, cheie, valoare FROM order_item_meta WHERE order_item_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id');
            $m->execute($ids);
            foreach ($m->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $cheie = (string) $x['cheie'];
                if ($cheie === '' || $cheie[0] === '_' || mb_strlen((string) $x['valoare']) > 500) {
                    continue;
                }
                $date[(int) $x['order_item_id']][] = [$cheie, (string) $x['valoare']];
            }
        }
        $r = [];
        foreach ($linii as $l) {
            $r[] = ['nume' => (string) $l['product_name'], 'cant' => (int) $l['quantity'], 'total' => (float) $l['line_total'],
                'date' => $date[(int) $l['id']] ?? [], 'produs' => $l['product_id'] !== null ? (int) $l['product_id'] : null];
        }
        return $r;
    }

    /** @return array{0: string, 1: string} eticheta stării și clasa culorii ei */
    public static function stare(array $c): array
    {
        return self::STARI[(string) ($c['status'] ?? '')] ?? [ucfirst(str_replace('_', ' ', (string) ($c['status'] ?? ''))), 'asteapta'];
    }

    public static function metoda(array $c): string
    {
        $m = (string) ($c['payment_method'] ?? '');
        return self::METODE[$m] ?? ($m !== '' ? $m : '—');
    }

    /** Se mai poate plăti (în așteptarea plății sau eșuată, cu un total de plătit)? */
    public static function dePlata(array $c): bool
    {
        return in_array((string) $c['status'], ['pending_payment', 'failed'], true) && (string) ($c['payment_status'] ?? '') !== 'paid' && (float) $c['total'] > 0;
    }

    /** Adresa de facturare, pe rânduri (fără cele goale). @return list<string> */
    public static function adresa(array $c): array
    {
        [$tara, $judet] = Tari::dinJudet((string) ($c['billing_county'] ?? ''));
        $judetScris = $tara === 'RO' ? (Tari::judete()[$judet] ?? (string) ($c['billing_county'] ?? '')) : $judet;
        $r = [
            trim((string) ($c['billing_first_name'] ?? '') . ' ' . (string) ($c['billing_last_name'] ?? '')),
            (string) ($c['billing_company_name'] ?? ''),
            (string) ($c['billing_address_line1'] ?? ''),
            (string) ($c['billing_address_line2'] ?? ''),
            trim(implode(', ', array_filter([(string) ($c['billing_city'] ?? ''), $judetScris, (string) ($c['billing_postcode'] ?? '')], static fn (string $x): bool => trim($x) !== ''))),
            $tara !== 'RO' ? Tari::nume($tara) : '',
        ];
        return array_values(array_filter(array_map('trim', $r), static fn (string $x): bool => $x !== ''));
    }

    /** Adresa comenzii primite (`/checkout/order-received/<n>/?key=…`), cu numărul ei. */
    public static function adresaPrimita(?PDO $db, array $c): string
    {
        return rtrim((string) Setari::get($db, 'pagina_checkout'), '/') . '/order-received/' . rawurlencode((string) $c['order_number']) . '/?key='
            . rawurlencode((string) $c['wc_order_key']);
    }

    /** Adresa plății comenzii (`/checkout/order-pay/<n>/?pay_for_order=true&key=…`, ca WooCommerce). */
    public static function adresaPlata(?PDO $db, array $c): string
    {
        return rtrim((string) Setari::get($db, 'pagina_checkout'), '/') . '/order-pay/' . rawurlencode((string) $c['order_number']) . '/?pay_for_order=true&key='
            . rawurlencode((string) $c['wc_order_key']);
    }

    /** Adresa comenzii în cont. */
    public static function adresaCont(?PDO $db, array $c): string
    {
        return rtrim((string) Setari::get($db, 'pagina_cont'), '/') . '/view-order/' . rawurlencode((string) $c['order_number']) . '/';
    }

    /** Data comenzii, ca „6 decembrie 2026”. */
    public static function data(string $sql): string
    {
        $t = strtotime($sql);
        if ($t === false) {
            return '';
        }
        $luni = [1 => 'ianuarie', 'februarie', 'martie', 'aprilie', 'mai', 'iunie', 'iulie', 'august', 'septembrie', 'octombrie', 'noiembrie', 'decembrie'];
        return (int) date('j', $t) . ' ' . $luni[(int) date('n', $t)] . ' ' . date('Y', $t);
    }

    // ── Comenzile acestei sesiuni (comanda primită fără cont) ──

    private const SESIUNE = 'wc_comenzi';

    /** Ține minte în sesiune o comandă plasată acum (comanda primită o arată întreagă doar sesiunii care a plasat-o, sau contului ei). */
    public static function tineMinte(int $id): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $l = is_array($_SESSION[self::SESIUNE] ?? null) ? array_values(array_filter($_SESSION[self::SESIUNE], 'is_int')) : [];
        $l[] = $id;
        $_SESSION[self::SESIUNE] = array_slice(array_values(array_unique($l)), -20);
    }

    /** A plasat sesiunea aceasta comanda? (datele sesiunii, fără s-o pornească) */
    public static function aSesiunii(array $sesiune, int $id): bool
    {
        return is_array($sesiune[self::SESIUNE] ?? null) && in_array($id, $sesiune[self::SESIUNE], true);
    }
}
