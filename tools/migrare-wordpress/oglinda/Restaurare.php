<?php

declare(strict_types=1);

namespace App\Support\ImportWordPress\Oglinda;

use App\Support\ImportWordPress\EroareImport;
use App\Support\ImportWordPress\Media;
use PDO;

/**
 * Restaurarea exportului de pe găzduirea veche (deploy/gazda-veche/exporta.php) într-o OGLINDĂ WordPress pe găzduirea noastră
 * (tools/migrare-wordpress/restaureaza-export-wp.php; docs/MAGAZIN-WC.md, „M”): o bază a oglinzii cu tabelele exportate și un dosar cu fișierele
 * WordPress (aduse cu rsync din `fisiere.lista`) și un `wp-config.php` sintetic, deci `SursaWordPress`, captura și importul merg pe
 * oglindă neschimbate (`--wp=<oglinda>`).
 *
 * Lanțul: sha256-ul lui manifest.json (tipărit de exportator, dat cu `--sha-manifest=`) → sha256-ul fiecărei bucăți SQL și al
 * fiecărei părți (adrese.json, mailpoet-export.json, fisiere.tsv) → sha256-ul fiecărui fișier. SQL-ul îl citește doar CititorSql
 * (gramatica închisă), doar pentru tabelele din TABELE, cu numele `<prefix><tabel>` al manifestului. După încărcare, fiecare tabel se
 * recitește din oglindă în ordinea cheii și se compară cu hash-urile conținutului din manifest (bucată cu bucată) și cu numărul de
 * rânduri; CHECKSUM TABLE se compară și el (același la un server de aceeași versiune; o diferență pe un alt server e spusă, nu NU).
 */
final class Restaurare
{
    public const FORMAT = 'andaxi-export-wp/1';

    /** Lista albă a tabelelor (fără prefix): aceeași ca TABELE din exportator (poarta G-export-wp o compară). */
    public const TABELE = [
        'options', 'posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'users', 'usermeta', 'comments', 'commentmeta',
        'aioseo_posts',
        'wc_orders', 'wc_order_addresses', 'wc_order_operational_data', 'wc_orders_meta', 'woocommerce_order_items', 'woocommerce_order_itemmeta',
        'woocommerce_payment_tokens', 'woocommerce_payment_tokenmeta', 'woocommerce_tax_rates', 'woocommerce_downloadable_product_permissions',
        'wc_download_log',
        'mailpoet_subscribers', 'mailpoet_segments', 'mailpoet_subscriber_segment', 'mailpoet_custom_fields', 'mailpoet_subscriber_custom_field',
        'mailpoet_settings', 'mailpoet_newsletters', 'mailpoet_newsletter_segment', 'mailpoet_newsletter_option', 'mailpoet_newsletter_option_fields',
        'mailpoet_newsletter_links', 'mailpoet_sending_queues', 'mailpoet_scheduled_tasks', 'mailpoet_scheduled_task_subscribers',
        'mailpoet_statistics_newsletters', 'mailpoet_statistics_opens', 'mailpoet_statistics_clicks', 'mailpoet_statistics_unsubscribes',
        'mailpoet_automations', 'mailpoet_automation_versions', 'mailpoet_automation_runs', 'mailpoet_automation_run_subjects',
        'mailpoet_automation_run_logs',
        'actionscheduler_actions',
    ];

    /** Bucata cea mai mare primită (necomprimată): exportatorul dă cel mult piesa_kb=65536. */
    public const PIESA_MAXIMA = 64 * 1048576;

    /** Cât se trimite serverului într-un INSERT (mai multe rânduri verificate). */
    private const LOT = 1048576;

    /** Rădăcina codului WordPress cu `uploads/` sub ea: fișierele de acolo trec prin verificările lui Media. */
    private const UPLOADS = 'wp-content/uploads/';

    /**
     * Manifestul verificat: sha256-ul lui e cel dat, forma e a exportatorului, tabelele sunt din listă, fiecare parte are sha256-ul
     * din manifest. Nimic nu se schimbă.
     *
     * @return array<string, mixed>
     */
    public static function manifest(string $export, string $sha): array
    {
        $export = rtrim($export, '/');
        $f = $export . '/manifest.json';
        if (preg_match('/^[0-9a-f]{64}$/', $sha) !== 1) {
            throw new EroareImport('--sha-manifest= trebuie să fie sha256-ul tipărit de exportator (64 de cifre hexa)');
        }
        if (!is_file($f) || is_link($f)) {
            throw new EroareImport('lipsește ' . $f);
        }
        $text = (string) file_get_contents($f);
        if (!hash_equals($sha, hash('sha256', $text))) {
            throw new EroareImport('manifest.json nu are sha256-ul dat (alt export, sau schimbat pe drum)');
        }
        $m = json_decode($text, true);
        if (!is_array($m) || ($m['format'] ?? null) !== self::FORMAT || !is_array($m['tabele'] ?? null)) {
            throw new EroareImport('manifest.json nu e în formatul ' . self::FORMAT);
        }
        if (preg_match('/^[A-Za-z0-9_]{1,40}$/', (string) ($m['prefix'] ?? '')) !== 1) {
            throw new EroareImport('manifest.json: prefixul tabelelor');
        }
        // Mărimea unei bucăți necomprimate dă limita decomprimării (textBucata): un manifest al unei găzduiri compromise n-o poate ridica.
        if (!is_int($m['piesa_octeti'] ?? null) || $m['piesa_octeti'] < 1024 || $m['piesa_octeti'] > self::PIESA_MAXIMA) {
            throw new EroareImport('manifest.json: mărimea bucăților (piesa_octeti) e în afara 1 KB … ' . (self::PIESA_MAXIMA / 1048576) . ' MB');
        }
        foreach ($m['tabele'] as $t => $d) {
            if (!in_array($t, self::TABELE, true) || !is_array($d) || ($d['nume'] ?? null) !== $m['prefix'] . $t) {
                throw new EroareImport('manifest.json: tabelul „' . mb_substr((string) $t, 0, 60) . '” nu e în lista albă');
            }
            foreach ((array) ($d['coloane'] ?? []) as $c) {
                if (!is_string($c) || preg_match('/^[A-Za-z0-9_]{1,64}$/', $c) !== 1) {
                    throw new EroareImport('manifest.json: o coloană a lui ' . $t);
                }
            }
            if (!is_array($d['coloane'] ?? null) || !array_is_list($d['coloane']) || !is_array($d['cheie'] ?? null) || !array_is_list($d['cheie'])
                || array_diff($d['cheie'], $d['coloane']) !== [] || !is_array($d['piese'] ?? null) || !array_is_list($d['piese'])) {
                throw new EroareImport('manifest.json: coloanele, cheia sau bucățile lui ' . $t);
            }
            foreach ((array) ($d['piese'] ?? []) as $i => $p) {
                $rel = (string) ($p['fisier'] ?? '');
                if ($rel !== 'sql/' . $t . '.' . sprintf('%04d', $i) . '.sql.gz') {
                    throw new EroareImport('manifest.json: bucata ' . $i . ' a lui ' . $t . ' are alt nume');
                }
                self::verificaParte($export, $rel, (string) ($p['sha256'] ?? ''));
            }
            if (count((array) ($d['piese'] ?? [])) < 1) {
                throw new EroareImport('manifest.json: ' . $t . ' fără CREATE TABLE');
            }
        }
        foreach ((array) ($m['parti'] ?? []) as $rel => $p) {
            if (!in_array($rel, ['mailpoet-export.json', 'adrese.json', 'fisiere.tsv', 'fisiere.lista'], true)) {
                throw new EroareImport('manifest.json: parte necunoscută');
            }
            self::verificaParte($export, $rel, (string) ($p['sha256'] ?? ''));
        }
        return $m;
    }

    private static function verificaParte(string $export, string $rel, string $sha): void
    {
        $f = $export . '/' . $rel;
        if (!is_file($f) || is_link($f)) {
            throw new EroareImport('lipsește ' . $rel . ' din export');
        }
        if (preg_match('/^[0-9a-f]{64}$/', $sha) !== 1 || !hash_equals($sha, (string) hash_file('sha256', $f))) {
            throw new EroareImport($rel . ' nu are sha256-ul din manifest');
        }
    }

    /** Textul unei bucăți (gz), cu o limită: o bucată nu poate fi mai mare decât de 4 ori piesa exportului, plus 64 MB. */
    private static function textBucata(string $export, string $rel, int $piesa): string
    {
        $t = @gzdecode((string) file_get_contents($export . '/' . $rel), 4 * max($piesa, 1048576) + 64 * 1048576);
        if (!is_string($t)) {
            throw new EroareImport($rel . ': nu se poate decomprima (sau e prea mare)');
        }
        return $t;
    }

    /**
     * Desface și verifică tot SQL-ul exportului, fără bază (planul): forma fiecărui CREATE TABLE și a fiecărui rând.
     *
     * @param array<string, mixed> $m
     * @return array<string, array{create: array<string, mixed>, randuri: int}>
     */
    public static function verificaSql(string $export, array $m): array
    {
        $rez = [];
        foreach ($m['tabele'] as $t => $d) {
            $create = self::create($export, $m, $t);
            $antet = CititorSql::antet($m['prefix'] . $t, $d['coloane']);
            $n = 0;
            foreach (array_slice($d['piese'], 1) as $p) {
                foreach (self::linii(self::textBucata($export, $p['fisier'], (int) $m['piesa_octeti'])) as $linie) {
                    CititorSql::rand($linie, $antet, count($d['coloane']));
                    $n++;
                }
            }
            if ($n !== (int) $d['randuri']) {
                throw new EroareImport($t . ': ' . $n . ' rânduri în bucăți, ' . (int) $d['randuri'] . ' în manifest');
            }
            $rez[$t] = ['create' => $create, 'randuri' => $n];
        }
        return $rez;
    }

    /** @param array<string, mixed> $m @return array<string, mixed> */
    private static function create(string $export, array $m, string $t): array
    {
        $d = $m['tabele'][$t];
        $text = self::textBucata($export, $d['piese'][0]['fisier'], (int) $m['piesa_octeti']);
        $primul = "-- " . self::FORMAT . "\n";
        if (!str_starts_with($text, $primul)) {
            throw new EroareImport($t . ': bucata 0000 nu începe cu antetul exportului');
        }
        $create = CititorSql::creare(substr($text, strlen($primul)));
        if ($create['tabel'] !== $m['prefix'] . $t) {
            throw new EroareImport($t . ': CREATE TABLE are alt nume de tabel');
        }
        if (array_column($create['coloane'], 'nume') !== $d['coloane']) {
            throw new EroareImport($t . ': coloanele din CREATE TABLE nu sunt cele din manifest');
        }
        return $create;
    }

    /** @return \Generator<int, string> rândurile unei bucăți (fiecare un INSERT) */
    private static function linii(string $text): \Generator
    {
        $p = 0;
        $n = strlen($text);
        while ($p < $n) {
            $q = strpos($text, "\n", $p);
            if ($q === false) {
                throw new EroareImport('o bucată fără „\\n” la sfârșit');
            }
            yield substr($text, $p, $q - $p);
            $p = $q + 1;
        }
    }

    /**
     * Baza oglinzii poate primi exportul? Are doar tabele `<prefix><tabel din listă>` (o reluare) sau niciunul; altfel e baza altui
     * site (de exemplu a CMS-ului) și se refuză.
     */
    public static function verificaBaza(PDO $pdo, string $prefix): void
    {
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $t = (string) $t;
            if (!str_starts_with($t, $prefix) || !in_array(substr($t, strlen($prefix)), self::TABELE, true)) {
                throw new EroareImport('baza oglinzii are tabelul ' . $t . ', care nu e al exportului: oglinda cere o bază doar a ei (goală)');
            }
        }
    }

    /** Conexiunea oglinzii: o singură instrucțiune pe cerere, valorile ca text. */
    public static function conectare(string $dsn, string $utilizator, string $parola): PDO
    {
        return new PDO($dsn, $utilizator, $parola, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => false, PDO::ATTR_STRINGIFY_FETCHES => true, PDO::ATTR_EMULATE_PREPARES => true]);
    }

    /**
     * Încarcă tabelele în baza oglinzii (fiecare tabel din listă șters și făcut din nou) și le verifică.
     *
     * @param array<string, mixed> $m
     * @return array<string, array{randuri: int, checksum: string, checksum_la_fel: ?bool}>
     */
    public static function incarca(PDO $pdo, string $export, array $m, callable $jurnal): array
    {
        self::verificaBaza($pdo, (string) $m['prefix']);
        $pdo->exec("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
        $pdo->exec('SET SESSION foreign_key_checks = 0, unique_checks = 0');
        $colatii = array_flip(array_map('strtolower', $pdo->query('SHOW COLLATION')->fetchAll(PDO::FETCH_COLUMN)));
        $colatie = static function (string $c) use ($colatii): string {
            if (isset($colatii[$c])) {
                return $c;
            }
            // MySQL 8 (utf8mb4_0900_*) sau MariaDB 11 (utf8mb4_uca1400_*) pe un server care nu le are: echivalentul vechi.
            if (str_starts_with($c, 'utf8mb4_')) {
                return 'utf8mb4_unicode_520_ci';
            }
            throw new EroareImport('colația ' . $c . ' nu există pe serverul oglinzii');
        };
        $rez = [];
        foreach ($m['tabele'] as $t => $d) {
            $nume = $m['prefix'] . $t;
            $create = self::create($export, $m, $t);
            $q = '`' . str_replace('`', '``', $nume) . '`';
            $pdo->exec('DROP TABLE IF EXISTS ' . $q);
            $pdo->exec(CititorSql::ddl($create, $nume, static fn (string $s): string => (string) $pdo->quote($s), $colatie));
            $antet = CititorSql::antet($nume, $d['coloane']);
            $numar = count($d['coloane']);
            $pdo->beginTransaction();
            $lot = [];
            $octeti = 0;
            $trimite = static function () use (&$lot, &$octeti, $pdo, $antet): void {
                if ($lot !== []) {
                    $pdo->exec($antet . implode(',', $lot));
                }
                $lot = [];
                $octeti = 0;
            };
            foreach (array_slice($d['piese'], 1) as $p) {
                foreach (self::linii(self::textBucata($export, $p['fisier'], (int) $m['piesa_octeti'])) as $linie) {
                    $tuplu = CititorSql::rand($linie, $antet, $numar);
                    $lot[] = $tuplu;
                    $octeti += strlen($tuplu);
                    if ($octeti >= self::LOT) {
                        $trimite();
                    }
                }
            }
            $trimite();
            $pdo->commit();
            $rez[$t] = self::verificaTabel($pdo, $t, $d, $create);
            $jurnal($t, $rez[$t]);
        }
        return $rez;
    }

    /**
     * Recitește tabelul din oglindă în ordinea cheii exportului și compară numărul de rânduri și hash-ul conținutului fiecărei bucăți
     * cu manifestul (NU la o diferență); CHECKSUM TABLE doar se compară.
     *
     * @param array<string, mixed> $d
     * @param array<string, mixed> $create
     * @return array{randuri: int, checksum: string, checksum_la_fel: ?bool}
     */
    public static function verificaTabel(PDO $pdo, string $t, array $d, array $create): array
    {
        $q = static fn (string $n): string => '`' . str_replace('`', '``', $n) . '`';
        $numeric = array_map(static fn (array $c): bool => in_array($c['tip'], CititorSql::NUMERICE, true), $create['coloane']);
        $ordine = $d['cheie'] !== [] ? implode(', ', array_map($q, $d['cheie'])) : implode(', ', array_map($q, $d['coloane']));
        $st = $pdo->query('SELECT ' . implode(', ', array_map($q, $d['coloane'])) . ' FROM ' . $q($d['nume']) . ' ORDER BY ' . $ordine);
        $piese = array_slice($d['piese'], 1);
        $i = 0;
        $inPiesa = 0;
        $h = hash_init('sha256');
        $total = 0;
        $inchide = static function () use (&$i, &$inPiesa, &$h, $piese, $t): void {
            if (!isset($piese[$i]) || !hash_equals((string) $piese[$i]['continut'], hash_final($h))) {
                throw new EroareImport($t . ': conținutul din oglindă nu e cel exportat (bucata ' . ($i + 1) . ')');
            }
            $i++;
            $inPiesa = 0;
            $h = hash_init('sha256');
        };
        while (($r = $st->fetch(PDO::FETCH_NUM)) !== false) {
            $vals = [];
            foreach ($r as $k => $v) {
                $vals[] = CititorSql::valoare($v, $numeric[$k]);
            }
            hash_update($h, '(' . implode(',', $vals) . ")\n");
            $inPiesa++;
            $total++;
            if (isset($piese[$i]) && $inPiesa === (int) $piese[$i]['randuri']) {
                $inchide();
            }
        }
        $st->closeCursor();
        if ($inPiesa > 0 || $i !== count($piese) || $total !== (int) $d['randuri']) {
            throw new EroareImport($t . ': oglinda are ' . $total . ' rânduri, exportul ' . (int) $d['randuri']);
        }
        $c = (string) ($pdo->query('CHECKSUM TABLE ' . $q($d['nume']))->fetch(PDO::FETCH_NUM)[1] ?? '');
        $laFel = empty($d['filtrat']) ? $c === (string) ($d['checksum_inceput'] ?? '') : null;
        return ['randuri' => $total, 'checksum' => $c, 'checksum_la_fel' => $laFel];
    }

    /**
     * Fișierele oglinzii față de `fisiere.tsv`: fiecare fișier din listă există, e obișnuit (nicio legătură simbolică pe drum), are
     * mărimea și sha256-ul din listă; în `wp-content/uploads/` trece și verificările lui Media (fără cod PHP înăuntru, cel mult
     * 200 MB). Un fișier în plus față de listă (în afara lui wp-config.php și a semnului oglinzii) e NU; cu `$inPlus` = 'sterge' (după
     * un export nou, `--curata-oglinda --aplica`) se șterge, cu 'numara' (aceeași opțiune, la plan) doar se numără.
     *
     * @return array{numar: int, octeti: int, probleme: list<string>, in_plus: int}
     */
    public static function verificaFisiere(string $export, string $oglinda, string $inPlus = 'nu'): array
    {
        $oglinda = rtrim($oglinda, '/');
        $rad = realpath($oglinda);
        if ($rad === false) {
            throw new EroareImport('oglinda ' . $oglinda . ' nu există');
        }
        $h = fopen(rtrim($export, '/') . '/fisiere.tsv', 'rb');
        if ($h === false) {
            throw new EroareImport('exportul n-are fisiere.tsv');
        }
        $probleme = [];
        $lista = [];
        $numar = 0;
        $octeti = 0;
        while (($linie = fgets($h)) !== false) {
            $c = explode("\t", rtrim($linie, "\n"));
            if (count($c) !== 3 || preg_match('/^[0-9]+$/', $c[1]) !== 1 || preg_match('/^[0-9a-f]{64}$/', $c[2]) !== 1) {
                throw new EroareImport('fisiere.tsv: un rând greșit');
            }
            [$rel, $marime, $sha] = $c;
            if ($rel === '' || str_starts_with($rel, '/') || str_contains($rel, "\0") || preg_match('#(^|/)\.\.?(/|$)#', $rel) === 1) {
                throw new EroareImport('fisiere.tsv: o cale nepermisă');
            }
            if (preg_match('#(^|/)wp-config\.php$#i', $rel) === 1) {
                throw new EroareImport('fisiere.tsv are un wp-config.php: exportul nu-l trimite niciodată');
            }
            $lista[$rel] = true;
            $f = $rad . '/' . $rel;
            if (Media::legaturaPeDrum($rad, $rel)) {
                $probleme[] = $rel . ': legătură simbolică';
                continue;
            }
            clearstatcache();
            $real = realpath($f);
            if ($real === false || !is_file($real) || !str_starts_with($real, $rad . '/')) {
                $probleme[] = $rel . ': lipsește din oglindă';
                continue;
            }
            if ((int) filesize($real) !== (int) $marime || !hash_equals($sha, (string) hash_file('sha256', $real))) {
                $probleme[] = $rel . ': alt conținut decât în export';
                continue;
            }
            if (str_starts_with($rel, self::UPLOADS)) {
                if ((int) $marime > Media::MARIME_MAXIMA) {
                    $probleme[] = $rel . ': peste 200 MB';
                    continue;
                }
                if (($motiv = Media::motivPhp($real, $rel)) !== null) {
                    $probleme[] = $rel . ': ' . $motiv;
                    continue;
                }
            }
            $numar++;
            $octeti += (int) $marime;
        }
        fclose($h);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($rad, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        $deSters = [];
        foreach ($it as $x) {
            $rel = substr((string) $x->getPathname(), strlen($rad) + 1);
            if ($x->isLink()) {
                $probleme[] = $rel . ': legătură simbolică în oglindă';
            } elseif ($x->isFile() && !isset($lista[$rel]) && !in_array($rel, ['wp-config.php', '.andaxi-oglinda.json'], true)) {
                if ($inPlus === 'nu') {
                    $probleme[] = $rel . ': în oglindă, dar nu în export (după un export nou: --curata-oglinda)';
                } else {
                    $deSters[] = (string) $x->getPathname();
                }
            }
        }
        if ($inPlus === 'sterge' && $probleme === []) {
            foreach ($deSters as $f) {
                unlink($f);
            }
        }
        return ['numar' => $numar, 'octeti' => $octeti, 'probleme' => $probleme, 'in_plus' => count($deSters)];
    }

    /**
     * `wp-config.php`-ul sintetic al oglinzii (0600): doar datele bazei oglinzii, prefixul și constantele de căi ale site-ului vechi
     * (WP_HOME, WP_SITEURL, UPLOADS); fără sări, fără cod. Îl citește ConfigWordPress (fără să-l ruleze); nimic nu-l execută.
     *
     * @param array<string, mixed> $m
     * @param array{nume: string, utilizator: string, parola: string, gazda: string} $baza
     */
    public static function scrieConfig(string $oglinda, array $m, array $baza): void
    {
        $e = static fn (string $v): string => "'" . strtr($v, ['\\' => '\\\\', "'" => "\\'"]) . "'";
        $text = "<?php\n// Oglinda exportului WordPress (tools/migrare-wordpress/restaureaza-export-wp.php): doar datele bazei oglinzii. Nu se rulează.\n"
            . "define('DB_NAME', " . $e($baza['nume']) . ");\ndefine('DB_USER', " . $e($baza['utilizator']) . ");\n"
            . "define('DB_PASSWORD', " . $e($baza['parola']) . ");\ndefine('DB_HOST', " . $e($baza['gazda']) . ");\ndefine('DB_CHARSET', 'utf8mb4');\n";
        foreach (['WP_HOME', 'WP_SITEURL', 'UPLOADS'] as $c) {
            $v = $m['constante'][$c] ?? null;
            if (is_string($v) && $v !== '' && preg_match('/^[\x20-\x7E]{1,300}$/', $v) === 1) {
                $text .= "define('" . $c . "', " . $e($v) . ");\n";
            }
        }
        $text .= '$table_prefix = ' . $e((string) $m['prefix']) . ";\n";
        $f = rtrim($oglinda, '/') . '/wp-config.php';
        $tmp = $f . '.tmp';
        file_put_contents($tmp, $text);
        chmod($tmp, 0600);
        rename($tmp, $f);
    }
}
