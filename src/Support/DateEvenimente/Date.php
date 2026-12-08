<?php

declare(strict_types=1);

namespace App\Support\DateEvenimente;

use PDO;
use RuntimeException;

/**
 * Datele unui produs-eveniment (`produse_date`, migrarea `date_evenimente/0079`; docs/PLUGINURI.md, „Date pentru evenimente”):
 * citirea, etichetele (în forma pluginului WooCommerce, pentru `data-events` și liniile comenzilor, și în română, pentru listă și
 * panou) și scrierea din panou (adaugă, schimbă, ordinea, ascunde, șterge doar o dată fără comenzi).
 *
 * O dată e „viitoare” (se poate cumpăra) cât ziua ei de început nu a trecut, după ziua site-ului (Europe/Bucharest): o dată de azi
 * se mai poate alege până la miezul nopții. O dată ascunsă (`activ` = 0) nu se mai poate alege și nu apare în calendar; comenzile ei
 * o păstrează.
 */
final class Date
{
    public const LUNI = ['ianuarie', 'februarie', 'martie', 'aprilie', 'mai', 'iunie', 'iulie', 'august', 'septembrie', 'octombrie', 'noiembrie',
        'decembrie'];
    public const ZILE = ['duminică', 'luni', 'marți', 'miercuri', 'joi', 'vineri', 'sâmbătă'];
    /** Cel mult atâtea date pe produs (panoul și importul). */
    public const MAX_PE_PRODUS = 200;
    /** Lungimea maximă a notei. */
    public const MAX_NOTA = 2000;
    /**
     * Cheile ascunse ale unei linii de comandă cu dată (`order_item_meta`, cu „_”: clientul nu le vede): id-ul datei și ziua ei
     * („Y-m-d”), lângă cele arătate (etichetele din Setari). Lista participanților și panoul comenzii le citesc.
     */
    public const META_ID = '_wcpc_data_id';
    public const META_ZI = '_wcpc_data';

    private const COLOANE = 'id, product_id, data_inceput, data_sfarsit, ora_inceput, ora_sfarsit, toata_ziua, nota, ordine, activ, wc_cheie, created_at, updated_at';

    /** @var array<string, bool> are produsul date? (pe cerere) */
    private static array $areDate = [];

    /** Uită ce s-a citit (testele, după o schimbare în bază). */
    public static function reseteaza(): void
    {
        self::$areDate = [];
    }

    // ── Citirea ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Datele unui produs, în ordinea lor. @return list<array<string, mixed>> */
    public static function aleProdusului(PDO $db, int $produs, bool $doarActive = false): array
    {
        $q = $db->prepare('SELECT ' . self::COLOANE . ' FROM produse_date WHERE product_id = ?' . ($doarActive ? ' AND activ = 1' : '')
            . ' ORDER BY ordine, data_inceput, ora_inceput, id');
        $q->execute([$produs]);
        return array_map([self::class, 'forma'], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** O dată după id, sau null. @return array<string, mixed>|null */
    public static function dupaId(PDO $db, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $q = $db->prepare('SELECT ' . self::COLOANE . ' FROM produse_date WHERE id = ?');
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? self::forma($r) : null;
    }

    /** Datele active și viitoare ale unui produs (cele care se pot alege), în ordinea lor. @return list<array<string, mixed>> */
    public static function viitoare(PDO $db, int $produs, string $azi): array
    {
        return array_values(array_filter(self::aleProdusului($db, $produs, true), static fn (array $d): bool => self::inViitor($d, $azi)));
    }

    /**
     * Are produsul măcar o dată (trecută sau viitoare, arătată sau ascunsă)? Atunci nu se cumpără fără o dată viitoare și arătată: un
     * atelier cu singura dată ascunsă (anulată) nu devine un produs obișnuit. Ca să se vândă fără dată, datele lui se șterg.
     */
    public static function areDate(PDO $db, int $produs): bool
    {
        $k = spl_object_hash($db) . ':' . $produs;
        if (!isset(self::$areDate[$k])) {
            $q = $db->prepare('SELECT 1 FROM produse_date WHERE product_id = ? LIMIT 1');
            $q->execute([$produs]);
            self::$areDate[$k] = $q->fetchColumn() !== false;
        }
        return self::$areDate[$k];
    }

    /** Ziua de început nu a trecut (ziua de azi a site-ului, „Y-m-d”)? */
    public static function inViitor(array $d, string $azi): bool
    {
        return (string) $d['data_inceput'] >= $azi;
    }

    /** Mai multe zile (sfârșitul după început)? */
    public static function maiMulteZile(array $d): bool
    {
        return $d['data_sfarsit'] !== null && (string) $d['data_sfarsit'] > (string) $d['data_inceput'];
    }

    /** Ziua de sfârșit („Y-m-d”; a unei date de o zi, ziua ei). */
    public static function sfarsit(array $d): string
    {
        return self::maiMulteZile($d) ? (string) $d['data_sfarsit'] : (string) $d['data_inceput'];
    }

    /** Are ore (nu e „toată ziua” și are ora de început)? */
    public static function areOre(array $d): bool
    {
        return (int) $d['toata_ziua'] !== 1 && $d['ora_inceput'] !== null;
    }

    // ── Etichetele în forma pluginului WooCommerce (data-events, liniile comenzilor) ─────────────────────────────────

    /** „d-m-Y” dintr-o zi „Y-m-d”. */
    public static function zi(string $ymd): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m) === 1 ? $m[3] . '-' . $m[2] . '-' . $m[1] : $ymd;
    }

    /** „HH:MM” dintr-o oră „HH:MM:SS” (sau gol). */
    public static function ora(?string $t): string
    {
        return $t !== null && preg_match('/^(\d{2}):(\d{2})/', $t, $m) === 1 ? $m[1] . ':' . $m[2] : '';
    }

    /** `date_label`: „d-m-Y”, la mai multe zile „d-m-Y to d-m-Y”. */
    public static function etichetaZile(array $d): string
    {
        return self::maiMulteZile($d) ? self::zi((string) $d['data_inceput']) . ' to ' . self::zi((string) $d['data_sfarsit']) : self::zi((string) $d['data_inceput']);
    }

    /** `time_label` (și „Selected Time”): „HH:MM to HH:MM” (doar începutul, fără sfârșit); gol toată ziua sau fără oră. */
    public static function etichetaOre(array $d): string
    {
        if (!self::areOre($d)) {
            return '';
        }
        $sf = self::ora($d['ora_sfarsit']);
        return self::ora($d['ora_inceput']) . ($sf !== '' ? ' to ' . $sf : '');
    }

    /**
     * `schedule_label`: o zi „d-m-Y (HH:MM to HH:MM)”; mai multe zile „De la data: d-m-Y (Ora: HH:MM) pana la data: d-m-Y (Ora: HH:MM)”;
     * fără ore, doar zilele.
     */
    public static function etichetaProgram(array $d): string
    {
        $ore = self::areOre($d);
        if (!self::maiMulteZile($d)) {
            return self::zi((string) $d['data_inceput']) . ($ore ? ' (' . self::etichetaOre($d) . ')' : '');
        }
        $sf = self::ora($d['ora_sfarsit']);
        return 'De la data: ' . self::zi((string) $d['data_inceput']) . ($ore ? ' (Ora: ' . self::ora($d['ora_inceput']) . ')' : '')
            . ' pana la data: ' . self::zi((string) $d['data_sfarsit']) . ($ore && $sf !== '' ? ' (Ora: ' . $sf . ')' : '');
    }

    // ── Etichetele în română (lista de pe pagina produsului, panoul) ─────────────────────────────────────────────────

    /** „sâmbătă, 12 decembrie 2026”. */
    public static function ziRo(string $ymd, bool $cuZiuaSaptamanii = true): string
    {
        $t = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
        if ($t === false) {
            return $ymd;
        }
        $z = (int) $t->format('j') . ' ' . self::LUNI[(int) $t->format('n') - 1] . ' ' . $t->format('Y');
        return $cuZiuaSaptamanii ? self::ZILE[(int) $t->format('w')] . ', ' . $z : $z;
    }

    /**
     * Data întreagă, pentru oameni: „sâmbătă, 12 decembrie 2026, 10:00–13:00”; mai multe zile „12–13 decembrie 2026, 09:00–18:00”
     * (sau „30 decembrie 2026 – 2 ianuarie 2027”).
     */
    public static function etichetaRo(array $d): string
    {
        $ore = '';
        if (self::areOre($d)) {
            $sf = self::ora($d['ora_sfarsit']);
            $ore = ', ' . self::ora($d['ora_inceput']) . ($sf !== '' ? '–' . $sf : '');
        }
        if (!self::maiMulteZile($d)) {
            return self::ziRo((string) $d['data_inceput']) . $ore;
        }
        [$a, $b] = [(string) $d['data_inceput'], (string) $d['data_sfarsit']];
        if (substr($a, 0, 7) === substr($b, 0, 7)) {
            return (int) substr($a, 8, 2) . '–' . self::ziRo($b, false) . $ore;
        }
        return self::ziRo($a, false) . ' – ' . self::ziRo($b, false) . $ore;
    }

    // ── Scrierea (panoul) ────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Valorile unui formular al panoului (`zi`, `zi_sfarsit`, `ora_inceput`, `ora_sfarsit`, `toata_ziua`, `nota`), verificate.
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed> coloanele
     * @throws RuntimeException cu mesajul pentru admin
     */
    public static function valori(array $in): array
    {
        $zi = trim((string) ($in['zi'] ?? ''));
        if (!self::ziValida($zi)) {
            throw new RuntimeException('Alege ziua evenimentului.');
        }
        $sf = trim((string) ($in['zi_sfarsit'] ?? ''));
        if ($sf !== '' && !self::ziValida($sf)) {
            throw new RuntimeException('Ziua de sfârșit nu e o dată.');
        }
        if ($sf !== '' && $sf < $zi) {
            throw new RuntimeException('Ziua de sfârșit e înaintea zilei de început.');
        }
        $toataZiua = !empty($in['toata_ziua']);
        $oi = trim((string) ($in['ora_inceput'] ?? ''));
        $os = trim((string) ($in['ora_sfarsit'] ?? ''));
        foreach ([$oi, $os] as $o) {
            if ($o !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $o) !== 1) {
                throw new RuntimeException('O oră se scrie ca 09:30.');
            }
        }
        if ($toataZiua) {
            $oi = $os = '';
        }
        if ($oi === '' && $os !== '') {
            throw new RuntimeException('Pune și ora de început.');
        }
        if (($sf === '' || $sf === $zi) && $oi !== '' && $os !== '' && $os < $oi) {
            throw new RuntimeException('Ora de sfârșit e înaintea orei de început.');
        }
        $nota = trim(str_replace("\r\n", "\n", (string) ($in['nota'] ?? '')));
        if (mb_strlen($nota) > self::MAX_NOTA) {
            throw new RuntimeException('Nota are cel mult ' . self::MAX_NOTA . ' de caractere.');
        }
        return ['data_inceput' => $zi, 'data_sfarsit' => $sf !== '' && $sf !== $zi ? $sf : null, 'ora_inceput' => $oi !== '' ? $oi . ':00' : null,
            'ora_sfarsit' => $os !== '' ? $os . ':00' : null, 'toata_ziua' => $toataZiua ? 1 : 0, 'nota' => $nota !== '' ? $nota : null];
    }

    /** O dată nouă a produsului, la sfârșitul listei. @param array<string, mixed> $valori din valori() */
    public static function adauga(PDO $db, int $produs, array $valori, ?string $wcCheie = null): int
    {
        $q = $db->prepare('SELECT COUNT(*), COALESCE(MAX(ordine) + 1, 0) FROM produse_date WHERE product_id = ?');
        $q->execute([$produs]);
        [$n, $ordine] = array_map('intval', (array) $q->fetch(PDO::FETCH_NUM));
        if ($n >= self::MAX_PE_PRODUS) {
            throw new RuntimeException('Produsul are deja ' . self::MAX_PE_PRODUS . ' de date.');
        }
        $acum = date('Y-m-d H:i:s');
        $db->prepare('INSERT INTO produse_date (product_id, data_inceput, data_sfarsit, ora_inceput, ora_sfarsit, toata_ziua, nota, ordine, activ, wc_cheie, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)')->execute([$produs, $valori['data_inceput'], $valori['data_sfarsit'], $valori['ora_inceput'],
            $valori['ora_sfarsit'], $valori['toata_ziua'], $valori['nota'], min(65535, $ordine), $wcCheie, $acum, $acum]);
        self::$areDate = [];
        return (int) $db->lastInsertId();
    }

    /** Schimbă o dată (ziua, orele, nota). @param array<string, mixed> $valori din valori() */
    public static function actualizeaza(PDO $db, int $id, array $valori): void
    {
        $db->prepare('UPDATE produse_date SET data_inceput = ?, data_sfarsit = ?, ora_inceput = ?, ora_sfarsit = ?, toata_ziua = ?, nota = ?, updated_at = ? WHERE id = ?')
            ->execute([$valori['data_inceput'], $valori['data_sfarsit'], $valori['ora_inceput'], $valori['ora_sfarsit'], $valori['toata_ziua'], $valori['nota'],
                date('Y-m-d H:i:s'), $id]);
    }

    /** Ascunde (0) sau arată (1) o dată. */
    public static function seteazaActiv(PDO $db, int $id, bool $activ): void
    {
        $db->prepare('UPDATE produse_date SET activ = ?, updated_at = ? WHERE id = ?')->execute([$activ ? 1 : 0, date('Y-m-d H:i:s'), $id]);
        self::$areDate = [];
    }

    /** Mută o dată cu un loc mai sus (-1) sau mai jos (+1) în lista produsului; ordinea se renumerotează 0…n-1. */
    public static function muta(PDO $db, int $id, int $directie): void
    {
        $d = self::dupaId($db, $id);
        if ($d === null) {
            return;
        }
        $lista = array_map(static fn (array $x): int => (int) $x['id'], self::aleProdusului($db, (int) $d['product_id']));
        $i = array_search($id, $lista, true);
        $j = $i === false ? false : $i + ($directie < 0 ? -1 : 1);
        if ($i === false || $j < 0 || $j >= count($lista)) {
            return;
        }
        [$lista[$i], $lista[$j]] = [$lista[$j], $lista[$i]];
        $u = $db->prepare('UPDATE produse_date SET ordine = ? WHERE id = ?');
        foreach ($lista as $k => $x) {
            $u->execute([$k, $x]);
        }
    }

    /** De câte linii de comandă e folosită o dată (cheia ascunsă `_wcpc_data_id`). */
    public static function folosiri(PDO $db, int $id): int
    {
        $q = $db->prepare('SELECT COUNT(*) FROM order_item_meta WHERE cheie = ? AND valoare = ?');
        $q->execute([self::META_ID, (string) $id]);
        return (int) $q->fetchColumn();
    }

    /** Șterge o dată fără comenzi; una cu comenzi doar se ascunde (comenzile o păstrează). */
    public static function sterge(PDO $db, int $id): void
    {
        if (self::folosiri($db, $id) > 0) {
            throw new RuntimeException('Data are comenzi: ascunde-o în loc s-o ștergi (comenzile o păstrează).');
        }
        $db->prepare('DELETE FROM produse_date WHERE id = ?')->execute([$id]);
        self::$areDate = [];
    }

    private static function ziValida(string $z): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $z, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) $m[1] >= 2000 && (int) $m[1] <= 2099;
    }

    /** Rândul în forma lui: zilele „Y-m-d”, orele „HH:MM:SS” sau null, întregii ca întregi. @param array<string, mixed> $r */
    private static function forma(array $r): array
    {
        foreach (['id', 'product_id', 'toata_ziua', 'ordine', 'activ'] as $k) {
            $r[$k] = (int) $r[$k];
        }
        $r['data_inceput'] = substr((string) $r['data_inceput'], 0, 10);
        $r['data_sfarsit'] = $r['data_sfarsit'] !== null ? substr((string) $r['data_sfarsit'], 0, 10) : null;
        $r['nota'] = $r['nota'] !== null ? (string) $r['nota'] : null;
        return $r;
    }
}
