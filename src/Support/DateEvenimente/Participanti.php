<?php

declare(strict_types=1);

namespace App\Support\DateEvenimente;

use PDO;
use Throwable;

/**
 * Cine vine la o dată a unui eveniment (pluginul „Date pentru evenimente”, panoul: Produse → Evenimente), pe orice magazin al CMS-ului:
 * liniile de comandă ale produsului datei cu id-ul ei (cheia ascunsă `_wcpc_data_id`, scrisă la plasare) sau, la comenzile vechi
 * importate din WooCommerce (doar cheile arătate), cu ziua ei în eticheta datei („Selected Date” sau eticheta din setare).
 *
 * „Plătiți” = comanda e plătită și nu e anulată, rambursată sau eșuată; numărul participanților e suma cantităților lor. Lista (și
 * exportul CSV) are comanda, numele, emailul, telefonul, starea și cantitatea; cu „toate”, și comenzile neplătite sau anulate.
 * Comenzile din coș (șterse) nu intră. Pagina nu trimite nimic nicăieri.
 */
final class Participanti
{
    /** Stările unei comenzi care nu numără participanții, chiar plătite. */
    public const STARI_SCOASE = ['cancelled', 'refunded', 'failed'];

    /**
     * Comenzile unei date (o linie pe linia de comandă), de la cea mai veche.
     *
     * @param array<string, mixed> $d data (Date::dupaId)
     * @return list<array<string, mixed>> cu `platita` (bool)
     */
    public static function aleDatei(PDO $db, array $d, bool $toate = false): array
    {
        $etichete = array_values(array_unique([Setari::IMPLICITE['etichete']['data'], Setari::eticheta($db, 'data')]));
        $semne = implode(', ', array_fill(0, count($etichete), '?'));
        $sql = 'SELECT o.id AS comanda_id, o.order_number, o.billing_first_name, o.billing_last_name, o.billing_email, o.billing_phone, o.status,
                o.payment_status, o.created_at, i.id AS linie_id, i.quantity
            FROM order_items i JOIN orders o ON o.id = i.order_id
            WHERE i.product_id = ? AND o.deleted_at IS NULL AND (
                EXISTS (SELECT 1 FROM order_item_meta m WHERE m.order_item_id = i.id AND m.cheie = ? AND m.valoare = ?)
                OR (NOT EXISTS (SELECT 1 FROM order_item_meta m2 WHERE m2.order_item_id = i.id AND m2.cheie = ?)
                    AND EXISTS (SELECT 1 FROM order_item_meta m3 WHERE m3.order_item_id = i.id AND m3.cheie IN (' . $semne . ') AND m3.valoare = ?)))
            ORDER BY o.created_at, o.id, i.id';
        try {
            $q = $db->prepare($sql);
            $q->execute(array_merge([(int) $d['product_id'], Date::META_ID, (string) $d['id'], Date::META_ID], $etichete, [(string) $d['data_inceput']]));
            $randuri = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return [];
        }
        $rez = [];
        foreach ($randuri as $r) {
            $r['platita'] = self::platita($r);
            if ($toate || $r['platita']) {
                $rez[] = $r;
            }
        }
        return $rez;
    }

    /** Câți participanți plătiți are o dată (suma cantităților). @param array<string, mixed> $d */
    public static function numar(PDO $db, array $d): int
    {
        return array_sum(array_map(static fn (array $r): int => (int) $r['quantity'], self::aleDatei($db, $d)));
    }

    /** O linie a unei comenzi plătite și neanulate? @param array<string, mixed> $r */
    public static function platita(array $r): bool
    {
        return (string) ($r['payment_status'] ?? '') === 'paid' && !in_array((string) ($r['status'] ?? ''), self::STARI_SCOASE, true);
    }

    /**
     * Exportul CSV (separatorul „;”, UTF-8 cu BOM, ca Excel în română): comanda, data comenzii, prenumele, numele, emailul, telefonul,
     * starea, plata, cantitatea. O valoare care începe cu =, +, -, @ primește un apostrof în față (nu e luată drept formulă).
     *
     * @param list<array<string, mixed>> $randuri
     */
    public static function csv(array $randuri): string
    {
        $f = fopen('php://temp', 'w+');
        if ($f === false) {
            return '';
        }
        $sigur = static function (mixed $v): string {
            $t = str_replace(["\r", "\n"], ' ', (string) $v);
            return preg_match('/^[=+\-@\t]/', $t) === 1 ? "'" . $t : $t;
        };
        fputcsv($f, ['Comanda', 'Data comenzii', 'Prenume', 'Nume', 'Email', 'Telefon', 'Starea', 'Plata', 'Locuri'], ';', '"', '');
        foreach ($randuri as $r) {
            fputcsv($f, array_map($sigur, [$r['order_number'], $r['created_at'], $r['billing_first_name'], $r['billing_last_name'], $r['billing_email'],
                $r['billing_phone'], $r['status'], $r['payment_status'], (int) $r['quantity']]), ';', '"', '');
        }
        rewind($f);
        $csv = (string) stream_get_contents($f);
        fclose($f);
        return "\xEF\xBB\xBF" . $csv;
    }

    /**
     * Comenzile cu o dată aleasă, dintre cele date (panoul comenzii: datele arătate sub produs; produsele lor nu se modifică din
     * panou): id-ul comenzii → true. O linie cu cheia ascunsă `_wcpc_data_id` sau cu eticheta datei.
     *
     * @param list<int> $comenzi
     * @return array<int, true>
     */
    public static function comenziCuDate(PDO $db, array $comenzi): array
    {
        if ($comenzi === []) {
            return [];
        }
        $etichete = array_values(array_unique([Date::META_ID, Setari::IMPLICITE['etichete']['data'], Setari::eticheta($db, 'data')]));
        try {
            $q = $db->prepare('SELECT DISTINCT i.order_id FROM order_items i JOIN order_item_meta m ON m.order_item_id = i.id
                WHERE i.order_id IN (' . implode(',', array_fill(0, count($comenzi), '?')) . ') AND m.cheie IN (' . implode(',', array_fill(0, count($etichete), '?')) . ')');
            $q->execute(array_merge(array_map('intval', $comenzi), $etichete));
            $rez = [];
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $rez[(int) $id] = true;
            }
            return $rez;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Datele arătate ale liniilor unor comenzi (fără cheile cu „_”), pe comandă, în ordinea liniilor: id-ul comenzii → lista
     * liniilor ei (în ordinea id-urilor) → perechile.
     *
     * @param list<int> $comenzi
     * @return array<int, list<list<array{0: string, 1: string}>>>
     */
    public static function datePeLinii(PDO $db, array $comenzi): array
    {
        if ($comenzi === []) {
            return [];
        }
        try {
            $semne = implode(',', array_fill(0, count($comenzi), '?'));
            $linii = $db->prepare('SELECT id, order_id FROM order_items WHERE order_id IN (' . $semne . ') ORDER BY id');
            $linii->execute(array_map('intval', $comenzi));
            $meta = $db->prepare('SELECT m.order_item_id, m.cheie, m.valoare FROM order_item_meta m JOIN order_items i ON i.id = m.order_item_id
                WHERE i.order_id IN (' . $semne . ') ORDER BY m.id');
            $meta->execute(array_map('intval', $comenzi));
            $peLinie = [];
            foreach ($meta->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $cheie = (string) $m['cheie'];
                if ($cheie !== '' && $cheie[0] !== '_' && mb_strlen((string) $m['valoare']) <= 500) {
                    $peLinie[(int) $m['order_item_id']][] = [$cheie, (string) $m['valoare']];
                }
            }
            $rez = [];
            foreach ($linii->fetchAll(PDO::FETCH_ASSOC) as $l) {
                $rez[(int) $l['order_id']][] = $peLinie[(int) $l['id']] ?? [];
            }
            return $rez;
        } catch (Throwable) {
            return [];
        }
    }
}
