<?php

declare(strict_types=1);

/**
 * Poarta G-evenimente: pluginul „Date pentru evenimente” (`date_evenimente`; pista K a mutării unui site WooCommerce; docs/MAGAZIN-WC.md,
 * „K. Datele evenimentelor”; docs/PLUGINURI.md), pe date INVENTATE („Atelierele Probă”: produse, date, categorii și o captură de probă
 * scrise aici; fixtura WordPress tools/dev/fixturi-wp/woocommerce.sql cu meta inventate), fără nicio dată a unui client:
 *
 *  1. în proces, pe o bază nouă: setarea (curățată), modelul datelor (etichetele în forma pluginului WooCommerce și în română,
 *     validarea formularului, ordinea, ascunderea, ștergerea), randatorii calendarului (`data-events` în forma pluginului: ordinea
 *     cheilor, o zi / mai multe zile, titlul texturizat fără dublă codare, categoriile WordPress; filtrul), alegerea datei (fără dată,
 *     trecută, ascunsă, a altui produs, după zi și după id, fără nicio dată viitoare), lista de pe pagina produsului, coșul (rândul cu
 *     data, aceeași dată adună, alta face un rând nou, verificarea din nou la citire: ascunsă, trecută, ștearsă; datele arătate de
 *     acum; la dovada coșului nu se verifică);
 *  2. un server cu `magazin_wc` și o captură de probă importată (calendarul, două pagini de produs cu coșul plutitor, coșul, contul):
 *     dovada regiunilor calendarului pe o captură scrisă independent de randator (cu adresele absolute ale site-ului vechi), un octet
 *     schimbat = NU, „azi” la dovadă = ziua capturii (o dată viitoare atunci, trecută acum, rămâne în listă); calendarul și lista pe
 *     site; alegerea datei pe drumurile adăugării (formularul fără JavaScript, `?add-to-cart=&selected_date=`, API-ul, în browser
 *     `cos-plutitor.js`), coșul cu datele arătate, o dată ascunsă între timp; calendar.js în browser (și capturile pentru proprietar);
 *  3. comanda: finalizarea cu datele, cheile liniei (arătate și ascunse), comanda primită, emailul, contul; o comandă de plătit, una
 *     fără date; o dată ascunsă înainte de plasare (nimic plasat, mesajul în coș) și sub lacătul plasării; o comandă importată;
 *  4. panoul (rolul de administrator al magazinului): evenimentele cu participanții plătiți, participanții unei date și CSV-ul,
 *     comenzile (datele sub produs, produsele blocate), datele unui produs (adăugare, greșeli, jetonul, ștergere refuzată, ascundere,
 *     ordine), setările etichetelor;
 *  5. pluginul oprit din licență: produsele se vând fără dată, calendarul gol, panoul închis, comenzile vechi neschimbate;
 *  6. importul WooCommerce pe fixtura extinsă cu meta inventate: datele, textele, categoriile, NU-urile formelor necunoscute,
 *     reimportul fără dubluri, o dată dispărută ascunsă, baza WordPress doar citită.
 *
 *   tools/dev/php.sh tools/dev/test-date-evenimente.php
 *   CMS_DEV_CAPTURI_EVENIMENTE=<dosar> tools/dev/php.sh tools/dev/test-date-evenimente.php   # și capturile pentru proprietar
 *
 * Bazele (cms_date_ev, cms_date_ev_wp, cms_date_ev_imp), serverul (CMS_DEV_PORT+67) și dosarul $CMS_DEV_DIR/test-date-evenimente/ se șterg la final.
 * Raport: $CMS_DEV_DIR/test-date-evenimente-raport.txt; cod 0 doar dacă totul a trecut.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$lucru = $dosarDev . '/test-date-evenimente';
if (!str_ends_with($lucru, '/test-date-evenimente') || strlen($lucru) < 24) {
    fwrite(STDERR, "dosarul de lucru nu e cel așteptat\n");
    exit(2);
}
exec('rm -rf ' . escapeshellarg($lucru));
foreach (['site/storage', 'pachet/tema', 'licenta', 'public/wp-content/uploads/2026/01', 'sesiuni', 'mail', 'wp'] as $d) {
    @mkdir($lucru . '/' . $d, 0770, true);
}
define('PLATFORMA_PUBLIC_DIR', $lucru . '/public');
// Docroot-ul serverului de probă: index.php (legătură), o copie a assets/ (routerul servește doar fișiere aflate chiar sub docroot) și pozele
// inventate ale produselor (wp-content/uploads, ca după import).
exec('cp -R ' . escapeshellarg($radacina . '/public/assets') . ' ' . escapeshellarg($lucru . '/public/assets'));
symlink($radacina . '/public/index.php', $lucru . '/public/index.php');
putenv('APP_KEY=cheie-de-proba-a-evenimentelor');
$_ENV['APP_KEY'] = 'cheie-de-proba-a-evenimentelor';
// Pachetul site-ului de probă (și pentru partea din proces: magazin_wc pornit, ca pe un site mutat de pe WooCommerce).
file_put_contents($lucru . '/pachet/tema/tema.json', json_encode(['cadru' => 'capturat', 'runtime' => 'divi4@1', 'runtime_seturi' => ['comportament', 'magazin_wc', 'calendar']]));
file_put_contents($lucru . '/pachet/redirecturi.json', '{"exacte": [], "prefixe": []}');
file_put_contents($lucru . '/pachet/seo.json', '{}');
file_put_contents($lucru . '/pachet/wp-compat.json', '{"slash_final": true, "majuscule": "200", "antete_404": "wordpress", "magazin_wc": true}');
putenv('SITE_DATE_DOSAR=' . $lucru . '/pachet');
$_ENV['SITE_DATE_DOSAR'] = $lucru . '/pachet';
require_once $radacina . '/bootstrap.php';
require_once $radacina . '/tools/dev/lib/captura-divi-proba.php';
require_once $radacina . '/tools/dev/lib/wordpress-proba.php';

use App\Http\Controllers\AdminController;
use App\Support\CadruCapturat;
use App\Support\CadruCapturat\ContextRegiune;
use App\Support\CadruCapturat\Regiuni;
use App\Support\DateEvenimente\Alegere;
use App\Support\DateEvenimente\Date;
use App\Support\DateEvenimente\DateEvenimente;
use App\Support\DateEvenimente\Participanti;
use App\Support\DateEvenimente\RandareCalendar;
use App\Support\DateEvenimente\Setari;
use App\Support\ImportWordPress\Captura\DosarCapturi;
use App\Support\ImportWordPress\ConfigWordPress;
use App\Support\ImportWordPress\Continut\Divi4;
use App\Support\ImportWordPress\Continut\Divi4Taiere;
use App\Support\ImportWordPress\EroareImport;
use App\Support\ImportWordPress\PlanCapturat;
use App\Support\ImportWordPress\ScriereCapturata;
use App\Support\ImportWordPress\SursaWordPress;
use App\Support\ImportWordPress\WooCommerce\PlanWooCommerce;
use App\Support\ImportWordPress\WooCommerce\ScriereWooCommerce;
use App\Support\ImportWordPress\WooCommerce\SursaWooCommerce;
use App\Support\MagazinWc\Checkout;
use App\Support\MagazinWc\Cos;
use App\Support\MagazinWc\Mod;
use App\Support\MagazinWc\Produse;
use App\Support\MagazinWc\RandareCos;
use App\Support\MagazinWc\RandareProdus;
use App\Support\MagazinWc\Setari as SetariWc;
use App\Support\Plugins;

$fisierRaport = $dosarDev . '/test-date-evenimente-raport.txt';
@file_put_contents($fisierRaport, '');
$trecute = 0;
$esuate = 0;
$scrie = static function (string $linie) use ($fisierRaport): void {
    fwrite(STDOUT, $linie . "\n");
    file_put_contents($fisierRaport, $linie . "\n", FILE_APPEND);
};
$verifica = static function (string $eticheta, bool $ok, string $detalii = '') use (&$trecute, &$esuate, $scrie): void {
    if ($ok) {
        $trecute++;
        $scrie('  OK    ' . $eticheta);
    } else {
        $esuate++;
        $scrie('  EȘEC  ' . $eticheta . ($detalii !== '' ? ': ' . mb_substr($detalii, 0, 1500) : ''));
    }
};
$scrie('Test pluginul „Date pentru evenimente” (G-evenimente) — ' . date('Y-m-d H:i:s'));

// ---------------------------------------------------------------------------------------------------------------------
// Baza, serverul, cererile
// ---------------------------------------------------------------------------------------------------------------------
$socket = (string) (getenv('CMS_DEV_SOCK') ?: ini_get('pdo_mysql.default_socket'));
$utilizator = (string) (getenv('CMS_DEV_DB_USER') ?: 'root');
$parolaDb = (string) (getenv('CMS_DEV_DB_PAROLA') ?: '');
$root = new PDO('mysql:unix_socket=' . $socket . ';charset=utf8mb4', $utilizator, $parolaDb, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$baza = 'cms_date_ev';
$bazaWp = 'cms_date_ev_wp';
$bazaImport = 'cms_date_ev_imp';
$servere = [];
register_shutdown_function(static function () use (&$servere, $root, $baza, $bazaWp, $bazaImport, $lucru): void {
    foreach ($servere as $pid) {
        // Doar procesele pornite aici (serverul și procesele lui de lucru), după PID.
        exec('pkill -TERM -P ' . (int) $pid . ' 2>/dev/null; kill ' . (int) $pid . ' 2>/dev/null');
        for ($i = 0; $i < 50 && trim((string) shell_exec('pgrep -P ' . (int) $pid . ' 2>/dev/null')) !== ''; $i++) {
            usleep(100000);
        }
    }
    if (getenv('CMS_DEV_PASTREAZA') === '1') {
        return;
    }
    foreach (['db', 'wp'] as $v) {
        $GLOBALS[$v] = null;
    }
    gc_collect_cycles();
    foreach ([$baza, $bazaWp, $bazaImport] as $b) {
        try {
            $root->exec('DROP DATABASE IF EXISTS `' . $b . '`');
        } catch (Throwable) {
        }
    }
    if (str_ends_with($lucru, '/test-date-evenimente')) {
        exec('rm -rf ' . escapeshellarg($lucru));
    }
});

/** @return array{cod: int, antete: array<string, string>, corp: string} */
$cerere = static function (int $port, string $cale, string $metoda = 'GET', array|string|null $corp = null, array $antete = [], string $borcan = '') use ($lucru): array {
    $c = curl_init('http://127.0.0.1:' . $port . $cale);
    $primite = [];
    $optiuni = [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOPROXY => '*', CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60,
        CURLOPT_PATH_AS_IS => true, CURLOPT_HTTPHEADER => $antete, CURLOPT_CUSTOMREQUEST => $metoda,
        CURLOPT_HEADERFUNCTION => static function ($c, string $linie) use (&$primite): int {
            if (str_contains($linie, ':')) {
                [$n, $v] = explode(':', $linie, 2);
                $primite[strtolower(trim($n))] = trim($v);
            }
            return strlen($linie);
        }];
    if ($borcan !== '') {
        $optiuni[CURLOPT_COOKIEFILE] = $lucru . '/borcan-' . $borcan . '.txt';
        $optiuni[CURLOPT_COOKIEJAR] = $lucru . '/borcan-' . $borcan . '.txt';
    }
    if ($metoda === 'POST') {
        $optiuni[CURLOPT_POSTFIELDS] = is_array($corp) ? http_build_query($corp) : (string) $corp;
    }
    curl_setopt_array($c, $optiuni);
    $raspuns = (string) curl_exec($c);
    $cod = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    return ['cod' => $cod, 'antete' => $primite, 'corp' => $raspuns];
};
$pornesteServer = static function (int $port) use ($radacina, $lucru, $dosarDev, $baza, $cerere, &$servere): bool {
    $ini = [];
    foreach (['pdo_mysql.default_socket', 'error_reporting', 'display_errors', 'log_errors', 'error_log', 'memory_limit'] as $cheie) {
        $v = ini_get($cheie);
        if ($v !== false && $v !== '') {
            $ini[] = '-d ' . escapeshellarg($cheie . '=' . $v);
        }
    }
    $mediu = ['PHP_CLI_SERVER_WORKERS' => '2', 'DB_DATABASE' => $baza, 'SITE_DATE_DOSAR' => $lucru . '/pachet', 'LICENTA_DOSAR' => $lucru . '/licenta',
        'APP_URL' => 'http://127.0.0.1:' . $port, 'APP_KEY' => 'cheie-de-proba-a-evenimentelor', 'CMS_DEV_SITE_DIR' => $lucru . '/site',
        'CMS_DEV_PUBLIC_DIR' => $lucru . '/public', 'CMS_DEV_MAIL_DIR' => $lucru . '/mail', 'APP_ENV' => 'local', 'NO_PROXY' => '*', 'no_proxy' => '*'];
    $ini[] = '-d ' . escapeshellarg('sendmail_path=' . $radacina . '/tools/dev/mail-capturat.sh');
    $env = '';
    foreach ($mediu as $n => $v) {
        $env .= ' ' . $n . '=' . escapeshellarg($v);
    }
    $pid = (int) trim((string) shell_exec('cd ' . escapeshellarg($radacina) . ' && env' . $env . ' nohup ' . escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $ini)
        . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($lucru . '/public') . ' tools/dev/lib/router-regiuni.php >> '
        . escapeshellarg($dosarDev . '/server-date-evenimente-' . $port . '.log') . ' 2>&1 & echo $!'));
    $servere[] = $pid;
    for ($i = 0; $i < 60; $i++) {
        if ($cerere($port, '/health')['cod'] === 200) {
            return true;
        }
        usleep(200000);
    }
    return false;
};
$opresteServerele = static function () use (&$servere): void {
    foreach ($servere as $pid) {
        exec('pkill -TERM -P ' . (int) $pid . ' 2>/dev/null; kill ' . (int) $pid . ' 2>/dev/null');
        for ($i = 0; $i < 50 && trim((string) shell_exec('ps -p ' . (int) $pid . ' -o pid= 2>/dev/null')) !== ''; $i++) {
            usleep(100000);
        }
    }
    $servere = [];
};
$licenta = static function (string ...$argumente) use ($radacina, $lucru): bool {
    exec('env CMS_DEV_LICENTA_DOSAR=' . escapeshellarg($lucru . '/licenta') . ' ' . escapeshellarg($radacina . '/tools/dev/php.sh') . ' '
        . escapeshellarg($radacina . '/tools/dev/licenta.php') . ' ' . implode(' ', array_map('escapeshellarg', $argumente)) . ' 2>&1', $out, $cod);
    return $cod === 0;
};
$extrage = static fn (string $html, string $re): string => preg_match($re, $html, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
/** Ziua de azi plus n zile, „Y-m-d” (fusul site-ului). */
$zi = static fn (int $n): string => date('Y-m-d', strtotime(($n >= 0 ? '+' : '') . $n . ' days', strtotime(date('Y-m-d') . ' 12:00:00')));
$dmy = static fn (string $ymd): string => substr($ymd, 8, 2) . '-' . substr($ymd, 5, 2) . '-' . substr($ymd, 0, 4);
$azi = date('Y-m-d');

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 1. În proces, pe o bază nouă: setarea, modelul, randatorii, alegerea datei, coșul');
$root->exec('DROP DATABASE IF EXISTS `' . $baza . '`');
$root->exec('CREATE DATABASE `' . $baza . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$p = proc_open([$radacina . '/tools/dev/php.sh', 'scripts/install.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina,
    array_merge(getenv(), ['CMS_DEV_DB' => $baza, 'CMS_DEV_LICENTA_DOSAR' => $lucru . '/licenta']));
$outI = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
fclose($pipe[1]);
fclose($pipe[2]);
$db = new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $baza . ';charset=utf8mb4', $utilizator, $parolaDb, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("SET time_zone = '" . date('P') . "'");
$coloane = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produse_date' ORDER BY ORDINAL_POSITION")
    ->fetchAll(PDO::FETCH_COLUMN);
$indecsi = $db->query("SELECT INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS c FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produse_date' GROUP BY INDEX_NAME, NON_UNIQUE ORDER BY INDEX_NAME")->fetchAll();
$verifica('scripts/install.php: migrarea date_evenimente/0079 face `produse_date` cu coloanele și indecșii ei (produs + zi, zi, unic produs + wc_cheie)',
    proc_close($p) === 0 && $coloane === ['id', 'product_id', 'data_inceput', 'data_sfarsit', 'ora_inceput', 'ora_sfarsit', 'toata_ziua', 'nota', 'ordine', 'activ',
        'wc_cheie', 'created_at', 'updated_at']
    && (static function (array $x): array { sort($x); return $x; })(array_map(static fn (array $i): string => $i['INDEX_NAME'] . ':' . $i['NON_UNIQUE'] . ':' . $i['c'], $indecsi))
        === ['PRIMARY:0:id', 'idx_produse_date_produs:1:product_id,data_inceput', 'idx_produse_date_zi:1:data_inceput', 'uniq_produse_date_wc:0:product_id,wc_cheie'],
    json_encode([$coloane, $indecsi, substr($outI, -300)]));

// Pluginul pornit în proces (licența „ateliere”), magazinul în forma WooCommerce (pachetul de probă).
$stariAteliere = [];
foreach (['catalog', 'magazin', 'plata_stripe', 'cupoane', 'conturi_clienti', 'blog', 'newsletter', 'descarcari', 'automatizari', 'date_evenimente'] as $k) {
    $stariAteliere[$k] = 'pornit';
}
Plugins::folosesteStari($stariAteliere);
$db->exec("INSERT INTO settings (`key`, `value`) VALUES ('store_name', 'Atelierele Probă'), ('order_email_from_address', 'site@exemplu.ro'),
    ('email_delivery_method', 'smtp'), ('smtp_host', '') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
$db->prepare("INSERT INTO settings (`key`, `value`) VALUES ('magazin_wc', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")
    ->execute([json_encode(['zecimale' => 0, 'sep_zecimale' => ',', 'sep_mii' => '.', 'pozitie' => 'right_space', 'pagina_magazin' => '/', 'redirect_dupa_adaugare' => true])]);
SetariWc::reseteaza();
$verifica('în proces: magazinul în forma WooCommerce (wp-compat.json → magazin_wc) și pluginul vizibil, cu tabelul lui',
    Mod::activ() && DateEvenimente::disponibil($db) && Alegere::activ($db));

// Setarea: implicitele, un JSON greșit adus în formă (o etichetă cu „_” ar fi ascunsă clientului, HTML-ul, prea lung), harta.
Setari::reseteaza();
$curata = Setari::curata(['etichete' => ['data' => '_ascunsa', 'ora' => 'Ora <b>', 'nota' => str_repeat('x', 200)], 'texte' => ['lista_eticheta' => '  Alege   ziua ',
    'buton' => 7], 'categorii_wp' => ['5' => 42, 'x' => 3, '6' => '-1', '7' => '9002']]);
$verifica('setarea: implicitele („Selected Date”, „Selected Time”, „Date Note”, „Program”); un JSON greșit adus în formă (eticheta cu „_”, cu HTML sau prea '
    . 'lungă înlocuită cu cea implicită, spațiile strânse, harta doar cu id-uri pozitive); id-ul unei categorii fără termen WordPress: 1000000 + id',
    Setari::toate($db) === Setari::IMPLICITE && Setari::eticheta($db, 'data') === 'Selected Date' && Setari::text($db, 'eticheta_ora') === 'Program'
    && $curata['etichete'] === Setari::IMPLICITE['etichete'] && $curata['texte']['lista_eticheta'] === 'Alege ziua' && $curata['texte']['buton'] === 'Vezi evenimentul'
    && $curata['categorii_wp'] === [5 => 42, 7 => 9002] && Setari::idCategorie($db, 12) === 1000012, json_encode($curata, JSON_UNESCAPED_UNICODE));

// Produsele de probă.
$adaugaProdus = static function (array $o) use ($db): int {
    $v = array_merge(['sku' => null, 'price' => 100, 'sale_price' => null, 'stock' => 0, 'out_of_stock' => 0, 'is_active' => 1, 'hidden_in_catalog' => 0,
        'wc_id' => null, 'sort_position' => 0, 'image_url' => null, 'wc_virtual' => 1, 'wc_descarcabil' => 0, 'vat_percent' => 0, 'vat_included' => 1,
        'created_at' => date('Y-m-d H:i:s')], $o);
    $db->prepare('INSERT INTO products (name, slug, sku, price, sale_price, stock, out_of_stock, is_active, hidden_in_catalog, wc_id, sort_position, image_url, wc_virtual,
        wc_descarcabil, vat_percent, vat_included, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$v['name'], $v['slug'], $v['sku'], $v['price'], $v['sale_price'], $v['stock'], $v['out_of_stock'], $v['is_active'], $v['hidden_in_catalog'], $v['wc_id'],
            $v['sort_position'], $v['image_url'], $v['wc_virtual'], $v['wc_descarcabil'], $v['vat_percent'], $v['vat_included'], $v['created_at']]);
    return (int) $db->lastInsertId();
};
// O miniatură WooCommerce a pozei atelierului (fișierul decupat, 300×300) în docroot-ul procesului.
// O poză inventată (un gradient cald cu un cerc, ca un vas), nu a unui client: se vede în fereastra calendarului din capturi.
$im = imagecreatetruecolor(300, 300);
for ($y = 0; $y < 300; $y++) {
    imageline($im, 0, $y, 299, $y, (int) imagecolorallocate($im, 236 - intdiv($y, 6), 214 - intdiv($y, 5), 190 - intdiv($y, 4)));
}
imagefilledellipse($im, 150, 170, 150, 120, (int) imagecolorallocate($im, 178, 104, 72));
imagefilledellipse($im, 150, 125, 110, 30, (int) imagecolorallocate($im, 140, 78, 52));
imagepng($im, $lucru . '/public/wp-content/uploads/2026/01/ceramica-300x300.png');
imagepng($im, $lucru . '/public/wp-content/uploads/2026/01/ceramica.png');
$pCeramica = $adaugaProdus(['name' => 'Atelier de ceramică & lut - începători', 'slug' => 'atelier-ceramica-proba', 'price' => 250, 'wc_id' => 701,
    'image_url' => '/wp-content/uploads/2026/01/ceramica.png', 'created_at' => '2026-01-10 10:00:00']);
$pPictura = $adaugaProdus(['name' => 'Weekend de pictură', 'slug' => 'weekend-pictura-proba', 'price' => 700, 'wc_id' => 702, 'created_at' => '2026-01-12 10:00:00']);
$pCeai = $adaugaProdus(['name' => 'Ceai fără date', 'slug' => 'ceai-fara-date', 'price' => 40, 'wc_id' => 703, 'created_at' => '2026-01-05 10:00:00']);
$pAscuns = $adaugaProdus(['name' => 'Atelier cu data ascunsă', 'slug' => 'atelier-ascuns-proba', 'price' => 90, 'wc_id' => 704, 'created_at' => '2026-01-04 10:00:00']);
$pTrecut = $adaugaProdus(['name' => 'Atelier care a trecut', 'slug' => 'atelier-trecut-proba', 'price' => 80, 'wc_id' => 705, 'created_at' => '2026-01-03 10:00:00']);
$pInactiv = $adaugaProdus(['name' => 'Atelier nepublicat', 'slug' => 'atelier-nepublicat-proba', 'price' => 80, 'wc_id' => 706, 'is_active' => 0]);
$db->exec("INSERT INTO product_categories (name, slug, created_at) VALUES ('Ateliere creative', 'ateliere-creative', NOW()), ('Pictură', 'pictura', NOW())");
$catAteliere = (int) $db->query("SELECT id FROM product_categories WHERE slug = 'ateliere-creative'")->fetchColumn();
$catPictura = (int) $db->query("SELECT id FROM product_categories WHERE slug = 'pictura'")->fetchColumn();
$db->prepare('INSERT INTO product_category_links (product_id, category_id) VALUES (?, ?), (?, ?), (?, ?)')
    ->execute([$pCeramica, $catAteliere, $pPictura, $catPictura, $pPictura, $catAteliere]);
Setari::salveaza($db, ['categorii_wp' => [$catAteliere => 9002]]);

// Datele (prin modelul panoului): validarea formularului, apoi datele de probă.
$eroareValori = static function (array $in): string {
    try {
        Date::valori($in);
        return '';
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
};
$valoriBune = Date::valori(['zi' => $zi(7), 'ora_inceput' => '10:00', 'ora_sfarsit' => '13:00', 'nota' => " Adu un șorț.\r\n"]);
$verifica('formularul unei date: ziua obligatorie și validă, sfârșitul nu înaintea începutului, orele „HH:MM”, ora de sfârșit fără început, ora de sfârșit înaintea '
    . 'celei de început într-o singură zi; „toată ziua” scoate orele; o singură zi = fără zi de sfârșit; nota curățată',
    $eroareValori([]) === 'Alege ziua evenimentului.' && $eroareValori(['zi' => '2026-02-30']) === 'Alege ziua evenimentului.'
    && $eroareValori(['zi' => $zi(7), 'zi_sfarsit' => $zi(6)]) === 'Ziua de sfârșit e înaintea zilei de început.'
    && $eroareValori(['zi' => $zi(7), 'ora_inceput' => '9:5']) === 'O oră se scrie ca 09:30.'
    && $eroareValori(['zi' => $zi(7), 'ora_sfarsit' => '10:00']) === 'Pune și ora de început.'
    && $eroareValori(['zi' => $zi(7), 'ora_inceput' => '12:00', 'ora_sfarsit' => '10:00']) === 'Ora de sfârșit e înaintea orei de început.'
    && Date::valori(['zi' => $zi(7), 'ora_inceput' => '10:00', 'toata_ziua' => '1'])['ora_inceput'] === null
    && Date::valori(['zi' => $zi(7), 'zi_sfarsit' => $zi(7)])['data_sfarsit'] === null
    && $valoriBune === ['data_inceput' => $zi(7), 'data_sfarsit' => null, 'ora_inceput' => '10:00:00', 'ora_sfarsit' => '13:00:00', 'toata_ziua' => 0, 'nota' => 'Adu un șorț.'],
    json_encode($valoriBune, JSON_UNESCAPED_UNICODE));
$dC1 = Date::adauga($db, $pCeramica, $valoriBune);
$dC2 = Date::adauga($db, $pCeramica, Date::valori(['zi' => $zi(14), 'toata_ziua' => '1']));
$dC0 = Date::adauga($db, $pCeramica, Date::valori(['zi' => $zi(-3), 'ora_inceput' => '10:00', 'ora_sfarsit' => '12:00']));
$dP1 = Date::adauga($db, $pPictura, Date::valori(['zi' => $zi(20), 'zi_sfarsit' => $zi(21), 'ora_inceput' => '09:00', 'ora_sfarsit' => '17:00',
    'nota' => 'Două zile în atelier.']));
$dA1 = Date::adauga($db, $pAscuns, Date::valori(['zi' => $zi(5), 'ora_inceput' => '18:00']));
Date::seteazaActiv($db, $dA1, false);
$dT1 = Date::adauga($db, $pTrecut, Date::valori(['zi' => $zi(-10), 'ora_inceput' => '18:00', 'ora_sfarsit' => '20:00']));
$dI1 = Date::adauga($db, $pInactiv, Date::valori(['zi' => $zi(9)]));
$c1 = (array) Date::dupaId($db, $dC1);
$c2 = (array) Date::dupaId($db, $dC2);
$p1 = (array) Date::dupaId($db, $dP1);
$verifica('etichetele în forma pluginului WooCommerce: o zi („d-m-Y”, „HH:MM to HH:MM”, „d-m-Y (HH:MM to HH:MM)”), toată ziua (fără ore), mai multe zile '
    . '(„d-m-Y to d-m-Y”, „De la data: … (Ora: …) pana la data: … (Ora: …)”)',
    Date::etichetaZile($c1) === $dmy($zi(7)) && Date::etichetaOre($c1) === '10:00 to 13:00' && Date::etichetaProgram($c1) === $dmy($zi(7)) . ' (10:00 to 13:00)'
    && Date::etichetaOre($c2) === '' && Date::etichetaProgram($c2) === $dmy($zi(14))
    && Date::etichetaZile($p1) === $dmy($zi(20)) . ' to ' . $dmy($zi(21)) && Date::etichetaOre($p1) === '09:00 to 17:00'
    && Date::etichetaProgram($p1) === 'De la data: ' . $dmy($zi(20)) . ' (Ora: 09:00) pana la data: ' . $dmy($zi(21)) . ' (Ora: 17:00)',
    json_encode([Date::etichetaProgram($c1), Date::etichetaProgram($c2), Date::etichetaProgram($p1)]));
$verifica('etichetele în română: ziua săptămânii, luna, orele cu „–”; mai multe zile în aceeași lună („12–13 decembrie 2026”) și în luni diferite',
    Date::etichetaRo(['data_inceput' => '2026-12-12', 'data_sfarsit' => null, 'ora_inceput' => '10:00:00', 'ora_sfarsit' => '13:00:00', 'toata_ziua' => 0])
        === 'sâmbătă, 12 decembrie 2026, 10:00–13:00'
    && Date::etichetaRo(['data_inceput' => '2026-12-12', 'data_sfarsit' => '2026-12-13', 'ora_inceput' => null, 'ora_sfarsit' => null, 'toata_ziua' => 1])
        === '12–13 decembrie 2026'
    && Date::etichetaRo(['data_inceput' => '2026-12-30', 'data_sfarsit' => '2027-01-02', 'ora_inceput' => '09:00:00', 'ora_sfarsit' => null, 'toata_ziua' => 0])
        === '30 decembrie 2026 – 2 ianuarie 2027, 09:00');

// Calendarul: data-events în forma pluginului.
$ev = RandareCalendar::evenimente($db, '/calendar/');
$chei = static fn (array $e): array => array_keys($e);
$verifica('data-events: produsele active cu pagină WooCommerce și cu date active, de la cel mai nou (pictura, apoi ceramica); toate datele lor active, și cea '
    . 'trecută, în ordinea lor; nu și data ascunsă, produsul nepublicat sau cel fără date',
    array_map(static fn (array $e): string => $e['extendedProps']['product_id'] . ':' . $e['extendedProps']['date'], $ev)
    === ['702:' . $zi(20), '701:' . $zi(7), '701:' . $zi(14), '701:' . $zi(-3), '705:' . $zi(-10)],
    json_encode(array_map(static fn (array $e): string => $e['extendedProps']['product_id'] . ':' . $e['extendedProps']['date'], $ev)));
$e0 = $ev[0];
$e1 = $ev[1];
$verifica('data-events, forma: cheile în ordinea pluginului (end doar la mai multe zile, după extendedProps); o zi: start = ziua, allDay true; mai multe zile: '
    . 'start/end cu orele, allDay false; titlul ca get_the_title (&#038;, &#8211;); adresa cu ?selected_date=, miniatura 300×300, prețul fără taguri cu spațiul fix, '
    . 'categoriile ca id-uri WordPress (harta) sau 1000000 + id; add_to_cart_url pe calea paginii',
    $chei($e1) === ['title', 'start', 'allDay', 'url', 'extendedProps'] && $chei($e0) === ['title', 'start', 'allDay', 'url', 'extendedProps', 'end']
    && array_keys($e1['extendedProps']) === ['product_id', 'product_url', 'image_url', 'date', 'date_label', 'time_label', 'schedule_label', 'price_label', 'all_day',
        'is_multi_day', 'end_date', 'start_time', 'end_time', 'note', 'excerpt', 'category_ids', 'add_to_cart_url']
    && $e1['title'] === 'Atelier de ceramică &#038; lut &#8211; începători' && $e1['start'] === $zi(7) && $e1['allDay'] === true
    && $e1['url'] === '/product/atelier-ceramica-proba/?selected_date=' . $zi(7) && $e1['extendedProps']['image_url'] === '/wp-content/uploads/2026/01/ceramica-300x300.png'
    && $e1['extendedProps']['price_label'] === "250\u{00a0}lei" && $e1['extendedProps']['category_ids'] === [9002] && $e1['extendedProps']['note'] === 'Adu un șorț.'
    && $e1['extendedProps']['add_to_cart_url'] === '/calendar/?add-to-cart=701&selected_date=' . $zi(7) && $e1['extendedProps']['all_day'] === false
    && $e1['extendedProps']['is_multi_day'] === false && $e1['extendedProps']['end_date'] === $zi(7) && $e1['extendedProps']['excerpt'] === ''
    && $e0['start'] === $zi(20) . 'T09:00:00' && $e0['allDay'] === false && $e0['end'] === $zi(21) . 'T17:00:00' && $e0['extendedProps']['is_multi_day'] === true
    && $e0['extendedProps']['category_ids'] === [9002, 1000000 + $catPictura] && $e0['extendedProps']['image_url'] === ''
    && $ev[2]['extendedProps']['all_day'] === true && $ev[2]['extendedProps']['time_label'] === '' && $ev[2]['extendedProps']['start_time'] === '',
    json_encode([$e0, $e1], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$attr = Regiuni::jsonAttrWp($ev);
$ctxCal = static fn (string $id, string $capturat, string $mod = 'interior', ?array $stare = null): ContextRegiune => (new ContextRegiune($db, 'pagina:9', '/calendar/', [],
    'GET', $stare))->pentru($id, 0, Regiuni::cache($id), $mod, $mod === 'atribut' ? 'data-events' : null, $capturat);
$verifica('wcpc:evenimente: valoarea atributului ca esc_attr(wp_json_encode(…)): „&#038;” rămâne o singură dată (nu „&amp;#038;”), ghilimelele &quot;, „&” liber '
    . '&amp;, „\\/”, „\\u0103”; se poate pune între ghilimele; randatorul dă exact asta',
    str_contains($attr, '&quot;title&quot;:&quot;Atelier de ceramic\u0103 &#038; lut &#8211; \u00eencep\u0103tori&quot;') && !str_contains($attr, '&amp;#038;')
    && str_contains($attr, '?add-to-cart=701&amp;selected_date=') && str_contains($attr, '\/product\/') && Regiuni::valoareAtributSigura($attr)
    && Regiuni::randeaza('wcpc:evenimente', $ctxCal('wcpc:evenimente', '[]', 'atribut')) === $attr,
    substr($attr, 0, 600));
$capturatCategorii = "\n\t\t\t\t\t<option value=\"\">Toate categoriile</option>\n\t\t\t\t\t\t\t\t\t";
$verifica('wcpc:categorii: „toate” cu textul capturat, apoi categoriile produselor din calendar după nume, cu id-urile din calendar, în spațiile șablonului pluginului',
    Regiuni::randeaza('wcpc:categorii', $ctxCal('wcpc:categorii', $capturatCategorii)) === "\n\t\t\t\t\t<option value=\"\">Toate categoriile</option>\n\t\t\t\t\t"
        . "\t\t\t\t\t\t<option value=\"9002\">\n\t\t\t\t\t\t\tAteliere creative\t\t\t\t\t\t</option>\n\t\t\t\t\t"
        . "\t\t\t\t\t\t<option value=\"" . (1000000 + $catPictura) . "\">\n\t\t\t\t\t\t\tPictură\t\t\t\t\t\t</option>\n\t\t\t\t\t\t\t\t\t",
    json_encode(Regiuni::randeaza('wcpc:categorii', $ctxCal('wcpc:categorii', $capturatCategorii))));

// Alegerea datei.
$produs = static fn (int $id): array => (array) $db->query('SELECT * FROM products WHERE id = ' . $id)->fetch();
$al = static fn (int $pid, ?string $v): array => Alegere::valideaza($db, $produs($pid), $v);
$aCeai = $al($pCeai, null);
$aFara = $al($pCeramica, null);
$aTrecuta = $al($pCeramica, (string) $dC0);
$aAscunsa = $al($pAscuns, (string) $dA1);
$aAlta = $al($pCeramica, (string) $dP1);
$aZi = $al($pCeramica, $zi(7));
$aId = $al($pCeramica, (string) $dC2);
$aTrecut = $al($pTrecut, (string) $dT1);
$aGunoi = $al($pCeramica, '<script>');
$verifica('alegerea datei: un produs fără date nu cere una; unul cu date cere o dată viitoare a lui (lipsă: „Te rog alege o dată…”; trecută, a altui produs, '
    . 'inexistentă: „…nu mai este disponibilă…”); după zi (?selected_date=) sau după id; un produs doar cu date ascunse (o dată anulată) sau doar cu date '
    . 'trecute nu se mai poate cumpăra (mesajul lui), nu devine unul fără date',
    $aCeai === ['ok' => true, 'data' => null, 'mesaj' => null] && !$aFara['ok'] && $aFara['mesaj'] === 'Te rog alege o dată pentru &bdquo;Atelier de ceramică &#038; lut &#8211; începători&rdquo;.'
    && !$aTrecuta['ok'] && str_contains((string) $aTrecuta['mesaj'], 'nu mai este disponibilă') && !$aAscunsa['ok'] && str_contains((string) $aAscunsa['mesaj'], 'nu are acum nicio dată')
    && !$aAlta['ok'] && $aZi['ok'] && $aZi['data']['id'] === $dC1 && $aId['ok'] && $aId['data']['id'] === $dC2 && !$aGunoi['ok']
    && !$aTrecut['ok'] && str_contains((string) $aTrecut['mesaj'], 'nu are acum nicio dată'),
    json_encode([$aFara, $aTrecuta, $aAscunsa, $aAlta, $aZi['ok'], $aId['ok'], $aTrecut], JSON_UNESCAPED_UNICODE));
$lista = Alegere::lista($db, $produs($pCeramica), [], $azi);
$listaZi = Alegere::lista($db, $produs($pCeramica), ['selected_date' => $zi(14)], $azi);
$listaId = Alegere::lista($db, $produs($pCeramica), ['selected_date' => (string) $dC1], $azi);
$verifica('lista de pe pagina produsului: eticheta și primul rând din setare, obligatorie, doar datele viitoare și active (fără cea trecută), în română; '
    . '?selected_date= (zi sau id) o preselectează; un produs fără date viitoare n-are listă',
    str_contains($lista, '<label for="wcpc_selected_date_701"') && str_contains($lista, '>Selectează data</label>') && str_contains($lista, 'name="wcpc_selected_date"')
    && str_contains($lista, ' required ') && str_contains($lista, '<option value="">Alege o dată…</option>')
    && str_contains($lista, '<option value="' . $dC1 . '">' . Date::etichetaRo($c1) . '</option>') && str_contains($lista, '<option value="' . $dC2 . '">')
    && !str_contains($lista, 'value="' . $dC0 . '"') && !str_contains($lista, ' selected')
    && str_contains($listaZi, '<option value="' . $dC2 . '" selected>') && str_contains($listaId, '<option value="' . $dC1 . '" selected>')
    && Alegere::lista($db, $produs($pTrecut), [], $azi) === '' && Alegere::lista($db, $produs($pCeai), [], $azi) === '', $lista);
$margini = "\n\t\t\t\t\t\n\t\t\t\t";
$ctxProdus = static fn (string $cale, array $get = [], ?array $stare = null, ?string $ziua = null): ContextRegiune => (new ContextRegiune($db, 'produs:x', $cale, $get, 'GET',
    $stare, $ziua))->pentru('wc:adauga_in_cos', 0, 'pagina', 'interior', null, $margini);
$formCeramica = Regiuni::randeaza('wc:adauga_in_cos', $ctxProdus('/product/atelier-ceramica-proba/', ['selected_date' => $zi(7)]));
$formCeai = Regiuni::randeaza('wc:adauga_in_cos', $ctxProdus('/product/ceai-fara-date/'));
$formTrecut = Regiuni::randeaza('wc:adauga_in_cos', $ctxProdus('/product/atelier-trecut-proba/'));
$formLaCaptura = Regiuni::randeaza('wc:adauga_in_cos', $ctxProdus('/product/atelier-ceramica-proba/', [], [], $zi(-5)));
$verifica('wc:adauga_in_cos: lista deasupra cantității și a butonului, în formular, cu data din adresă aleasă; fără date sau fără date viitoare, formularul de '
    . 'dinainte; la dovadă, „azi” e ziua capturii (o dată trecută acum, viitoare atunci, e în listă)',
    preg_match('#<form class="cart"[^>]*>\s*<div class="wcpc-product-date-field".*</select>\s*</div>\s*<div class="quantity">#s', $formCeramica) === 1
    && str_contains($formCeramica, '<option value="' . $dC1 . '" selected>') && !str_contains($formCeai, 'wcpc') && !str_contains($formTrecut, 'wcpc')
    && str_contains($formLaCaptura, 'value="' . $dC0 . '"') && !str_contains($formCeramica, 'value="' . $dC0 . '"'), $formCeramica);

// Coșul.
$_SESSION = [];
$cos = Cos::din([]);
[$okFara, $mFara] = Cos::adauga($db, $cos, 701, 1);
[$okCu, $cheie1] = Cos::adauga($db, $cos, 701, 1, [], (string) $dC1);
[$okIar, $cheie1b] = Cos::adauga($db, $cos, 701, 2, [], $zi(7));
[$okAlta, $cheie2] = Cos::adauga($db, $cos, 701, 1, [], (string) $dC2);
[$okCeai, $cheieCeai] = Cos::adauga($db, $cos, 703, 1, [], 'orice');
[$okPict, $cheieP] = Cos::adauga($db, $cos, 702, 1, [], (string) $dP1);
$verifica('coșul: produsul cu date fără dată e refuzat cu mesajul lui; cu o dată, rândul ține datele arătate (ziua „Y-m-d”, orele, nota, cu etichetele din setare) '
    . 'și id-ul datei; aceeași dată (după id sau după zi) adună cantitatea, alta face un rând nou; un produs fără date ignoră o dată trimisă',
    !$okFara && str_contains($mFara, 'Te rog alege o dată') && $okCu && $okIar && $cheie1b === $cheie1 && $okAlta && $cheie2 !== $cheie1 && $okCeai && $okPict
    && $cos['randuri'][$cheie1] === ['id' => 701, 'cant' => 3, 'date' => [['Selected Date', $zi(7)], ['Selected Time', '10:00 to 13:00'], ['Date Note', 'Adu un șorț.']],
        'data_id' => $dC1]
    && $cos['randuri'][$cheie2]['date'] === [['Selected Date', $zi(14)]] && $cos['randuri'][$cheieCeai]['data_id'] === null && $cos['randuri'][$cheieCeai]['date'] === [],
    json_encode($cos['randuri'], JSON_UNESCAPED_UNICODE));
$db->prepare('UPDATE produse_date SET nota = ? WHERE id = ?')->execute(['Adu un șorț și apă.', $dC1]);
Date::seteazaActiv($db, $dC2, false);
$db->prepare('UPDATE produse_date SET data_inceput = ?, data_sfarsit = ? WHERE id = ?')->execute([$zi(-1), $zi(1), $dP1]);
$l = Cos::linii($db, $cos);
$verifica('coșul citit din nou: datele arătate sunt cele de acum (nota schimbată); rândul cu o dată ascunsă și cel al unei date trecute între timp ies din coș, cu '
    . 'mesajul lor; linia are data (pentru comandă)',
    count($l['linii']) === 2 && $l['linii'][0]['date'][2] === ['Date Note', 'Adu un șorț și apă.'] && ($l['linii'][0]['data']['id'] ?? null) === $dC1
    && $l['linii'][1]['data'] === null && count($l['scoase']) === 2 && str_contains($l['scoase'][0], 'a fost scos din coș pentru că data aleasă nu mai este disponibilă')
    && !isset($cos['randuri'][$cheie2]) && !isset($cos['randuri'][$cheieP]) && $cos['randuri'][$cheie1]['date'][2][1] === 'Adu un șorț și apă.',
    json_encode([$l['scoase'], array_map(static fn (array $x): array => $x['date'], $l['linii'])], JSON_UNESCAPED_UNICODE));
Date::seteazaActiv($db, $dC2, true);
$db->prepare('UPDATE produse_date SET data_inceput = ?, data_sfarsit = ?, nota = ? WHERE id = ?')->execute([$zi(20), $zi(21), 'Două zile în atelier.', $dP1]);
$db->prepare('UPDATE produse_date SET nota = ? WHERE id = ?')->execute(['Adu un șorț.', $dC1]);
$cosSters = $cos;
Date::sterge($db, $dI1);
[, $cheieSt] = Cos::adauga($db, $cosSters, 702, 1, [], (string) $dP1);
$idTemp = Date::adauga($db, $pPictura, Date::valori(['zi' => $zi(30)]));
[, $cheieTemp] = Cos::adauga($db, $cosSters, 702, 1, [], (string) $idTemp);
Date::sterge($db, $idTemp);
$lSt = Cos::linii($db, $cosSters);
// La dovada coșului (starea capturii: doar datele arătate, fără id) nu se verifică data.
$cosDovada = ['randuri' => [Cos::cheie(701, [['Selected Date', $zi(-40)]]) => ['id' => 701, 'cant' => 1, 'date' => [['Selected Date', $zi(-40)]], 'data_id' => null]],
    'eliminate' => [], 'cupoane' => [], 'notificari' => []];
$lDovada = Cos::linii($db, $cosDovada, null, false);
$verifica('o dată ștearsă scoate rândul ei din coș; ștergerea unei date fără comenzi merge; la dovada regiunilor coșului (fără id-ul datei) rândul rămâne',
    isset($lSt['linii']) && !isset($cosSters['randuri'][$cheieTemp]) && isset($cosSters['randuri'][$cheieSt]) && Date::dupaId($db, $dI1) === null
    && count($lDovada['linii']) === 1 && $lDovada['linii'][0]['date'] === [['Selected Date', $zi(-40)]],
    json_encode([$lSt['scoase'], array_keys($cosSters['randuri'])], JSON_UNESCAPED_UNICODE));
// Ordinea datelor (sus/jos) și ascunderea.
Date::muta($db, $dC2, -1);
$ordine1 = array_map(static fn (array $d): int => $d['id'], Date::aleProdusului($db, $pCeramica));
Date::muta($db, $dC2, 1);
$ordine2 = array_map(static fn (array $d): int => $d['id'], Date::aleProdusului($db, $pCeramica));
Date::muta($db, $dC1, -1);
$verifica('ordinea datelor unui produs: sus / jos (renumerotate 0…n-1); prima nu urcă mai sus',
    $ordine1 === [$dC2, $dC1, $dC0] && $ordine2 === [$dC1, $dC2, $dC0]
    && array_map(static fn (array $d): int => $d['id'], Date::aleProdusului($db, $pCeramica)) === [$dC1, $dC2, $dC0], json_encode([$ordine1, $ordine2]));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 2. Serverul cu magazin_wc, pe o captură de probă importată (calendarul, produsele, coșul, contul)');
$url = 'https://atelierele-proba.example.test';
$an = date('Y');
$ziCaptura = $zi(-10);
// Captura e făcută acum 10 zile: atunci data „acum 3 zile” a atelierului de ceramică era viitoare, deci în lista paginii lui.
$randeazaLa = static fn (string $id, string $cale, string $capturat, ?array $stare, ?string $ziua = null): string => Regiuni::randeaza($id,
    (new ContextRegiune($db, 'x', $cale, [], 'GET', $stare, $ziua))->pentru($id, 0, Regiuni::cache($id), 'interior', null, $capturat));
$stareGol = ['cos' => []];
$modul = static fn (string $clase, string $interior): string => '<div class="' . $clase . '">' . "\n\t\t\t\t" . '<div class="et_pb_module_inner">' . $interior . "</div>\n\t\t\t</div>\n";
$corpCos = $modul('et_pb_module et_pb_wc_cart_notice et_pb_wc_cart_notice_0 woocommerce et_pb_fields_layout_default et_pb_bg_layout_  et_pb_text_align_left',
        $randeazaLa('wc:cos_notificari', '/cos/', $margini, $stareGol))
    . $modul('et_pb_with_border et_pb_module et_pb_wc_cart_products et_pb_wc_cart_products_0 woocommerce-cart woocommerce et_pb_woo_custom_button_icon '
        . 'et_pb_wc_cart_empty et_pb_row_layout_default', $randeazaLa('wc:cos_produse', '/cos/', $margini, $stareGol))
    . $modul('et_pb_with_border et_pb_module et_pb_wc_cart_totals et_pb_wc_cart_totals_0 woocommerce-cart et_pb_wc_cart_empty et_pb_woo_custom_button_icon',
        $randeazaLa('wc:cos_totaluri', '/cos/', $margini, $stareGol));
// Coșul plutitor al temei (cos-plutitor.js trimite formularul produsului prin API doar cu el în pagină).
$plutitor = '<div class="fcwc-floating-cart"><div class="fcwc-panel" hidden aria-hidden="true"><div class="fcwc-panel-header">Coșul</div>'
    . '<div class="fcwc-panel-content"></div></div><div class="fcwc-overlay" hidden></div><button type="button" class="fcwc-toggle" aria-expanded="false">'
    . '<span class="fcwc-button-count">0</span></button></div>' . "\n";
$corpProdus = static fn (string $titlu, string $cale) => '<h1 class="product_title entry-title">' . $titlu . '</h1>' . "\n"
    . $modul('et_pb_module et_pb_wc_add_to_cart et_pb_wc_add_to_cart_0 et_pb_bg_layout_light  et_pb_text_align_left',
        $randeazaLa('wc:adauga_in_cos', $cale, $margini, [], $ziCaptura)) . $plutitor;
$corpCeramica = $corpProdus('Atelier de ceramică &#038; lut &#8211; începători', '/product/atelier-ceramica-proba/');
$corpPictura = $corpProdus('Weekend de pictură', '/product/weekend-pictura-proba/');
// Calendarul, ca pagina pluginului WooCommerce al calendarului: JSON-ul scris aici, independent de randator (forma pluginului, cu adresele
// absolute ale site-ului vechi; importul le face relative), în <p> ca după wpautop; filtrul cu categoriile după nume.
$evWp = static function (string $titlu, int $wcId, string $slug, string $imagine, string $pret, array $cat, string $z0, ?string $z1, string $oi, string $os,
    bool $toata, string $nota) use ($url, $dmy): array {
    $ore = !$toata && $oi !== '';
    $u = $url . '/product/' . $slug . '/?selected_date=' . $z0;
    $e = ['title' => $titlu, 'start' => $z1 !== null && $ore ? $z0 . 'T' . $oi . ':00' : $z0, 'allDay' => !($z1 !== null && $ore), 'url' => $u,
        'extendedProps' => ['product_id' => $wcId, 'product_url' => $u, 'image_url' => $imagine, 'date' => $z0,
            'date_label' => $z1 !== null ? $dmy($z0) . ' to ' . $dmy($z1) : $dmy($z0), 'time_label' => $ore ? $oi . ' to ' . $os : '',
            'schedule_label' => $z1 !== null ? 'De la data: ' . $dmy($z0) . ' (Ora: ' . $oi . ') pana la data: ' . $dmy($z1) . ' (Ora: ' . $os . ')'
                : $dmy($z0) . ($ore ? ' (' . $oi . ' to ' . $os . ')' : ''),
            'price_label' => $pret, 'all_day' => $toata, 'is_multi_day' => $z1 !== null, 'end_date' => $z1 ?? $z0, 'start_time' => $ore ? $oi : '',
            'end_time' => $ore ? $os : '', 'note' => $nota, 'excerpt' => '', 'category_ids' => $cat,
            'add_to_cart_url' => '/calendar/?add-to-cart=' . $wcId . '&selected_date=' . $z0]];
    if ($z1 !== null) {
        $e['end'] = $z1 . 'T' . $os . ':00';
    }
    return $e;
};
$nb = "\u{00a0}";
$imgCeramica = $url . '/wp-content/uploads/2026/01/ceramica-300x300.png';
$titluCeramica = 'Atelier de ceramică &#038; lut &#8211; începători';
$evenimenteCapturate = [
    $evWp('Weekend de pictură', 702, 'weekend-pictura-proba', '', '700' . $nb . 'lei', [9002, 1000000 + $catPictura], $zi(20), $zi(21), '09:00', '17:00', false,
        'Două zile în atelier.'),
    $evWp($titluCeramica, 701, 'atelier-ceramica-proba', $imgCeramica, '250' . $nb . 'lei', [9002], $zi(7), null, '10:00', '13:00', false, 'Adu un șorț.'),
    $evWp($titluCeramica, 701, 'atelier-ceramica-proba', $imgCeramica, '250' . $nb . 'lei', [9002], $zi(14), null, '', '', true, ''),
    $evWp($titluCeramica, 701, 'atelier-ceramica-proba', $imgCeramica, '250' . $nb . 'lei', [9002], $zi(-3), null, '10:00', '12:00', false, ''),
    $evWp('Atelier care a trecut', 705, 'atelier-trecut-proba', '', '80' . $nb . 'lei', [], $zi(-10), null, '18:00', '20:00', false, ''),
];
$atributCapturat = htmlspecialchars((string) json_encode($evenimenteCapturate), ENT_QUOTES, 'UTF-8', false);
$selectCapturat = "\n\t\t\t\t\t<option value=\"\">All categories</option>\n\t\t\t\t\t"
    . "\t\t\t\t\t\t<option value=\"9002\">\n\t\t\t\t\t\t\tAteliere creative\t\t\t\t\t\t</option>\n\t\t\t\t\t"
    . "\t\t\t\t\t\t<option value=\"" . (1000000 + $catPictura) . "\">\n\t\t\t\t\t\t\tPictură\t\t\t\t\t\t</option>\n\t\t\t\t\t\t\t\t\t";
$corpCalendar = static fn (string $atribut) => '<div class="et_pb_module et_pb_text et_pb_text_0  et_pb_text_align_left et_pb_bg_layout_light">' . "\n"
    . '<div class="et_pb_text_inner"><p><div class="wcpc-calendar-wrap">' . "\t\t\t" . '<div class="wcpc-calendar-controls">' . "\n\t\t\t\t"
    . '<label for="wcpc-category-filter-1">' . "\n\t\t\t\t\tCategory\t\t\t\t</label>\n\t\t\t\t"
    . '<select id="wcpc-category-filter-1" class="wcpc-category-filter">' . $selectCapturat . "</select>\n\t\t\t</div>\n\t\t\t"
    . '<div id="wcpc-calendar-1" class="wc-products-calendar" data-events="' . $atribut . '"></div></div></p></div>' . "\n</div>\n";
// Scripturile pluginului vechi: configurația inline (trece în ax-date) și biblioteca de pe CDN (scoasă la import, ca în pachetul real).
$configCalendar = ['defaultView' => 'dayGridMonth', 'firstDay' => '2', 'locale' => 'ro', 'showImage' => '1', 'showNote' => '1', 'productButtonText' => 'Vezi atelierul',
    'touchDayBg' => '#dbfffd', 'i18n' => ['dateLabel' => 'Data', 'timeLabel' => 'Pregram', 'priceLabel' => 'Preț', 'chooseProduct' => 'Ateliere', 'chooseHint' => 'Alege atelierul:']];
// Ca în head-ul Divi: lățimea telefonului (altfel pagina se desenează la 980px pe telefon, fără forma de telefon a calendarului).
$capCalendar = '<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=0" />' . "\n"
    . '<script id="wcpc-calendar-js-extra">' . "\nvar wcpcCalendarConfig = " . json_encode($configCalendar, JSON_UNESCAPED_SLASHES) . ";\n</script>\n"
    . '<script id="wcpc-fullcalendar-js" src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.19/index.global.min.js?ver=6.1.19"></script>' . "\n";
$pagini = [
    ['cale' => '/', 'titlu' => 'Acasă', 'id' => 401],
    ['cale' => '/cos/', 'titlu' => 'Coș', 'id' => 402, 'inCorp' => $corpCos],
    ['cale' => '/calendar/', 'titlu' => 'Calendar', 'id' => 403, 'inCorp' => $corpCalendar($atributCapturat), 'capExtra' => $capCalendar],
    ['cale' => '/my-account/', 'titlu' => 'Contul meu', 'id' => 405, 'inCorp' => '<div class="woocommerce"><form class="woocommerce-form-login"><p>Logarea capturată</p></form></div>',
        'claseBody' => 'page-template-default page page-id-405 et-tb-has-template et-tb-has-header et-tb-has-footer woocommerce-account woocommerce-page '
            . 'woocommerce-no-js et_pb_gutter windows et_divi_theme'],
];
$doarCaptura = [['cale' => '/product/atelier-ceramica-proba/', 'titlu' => 'Atelier de ceramică', 'id' => 406, 'inCorp' => $corpCeramica],
    ['cale' => '/product/weekend-pictura-proba/', 'titlu' => 'Weekend de pictură', 'id' => 407, 'inCorp' => $corpPictura]];
$reguli = [
    ['document' => '/cos/', 'selector' => 'div.et_pb_wc_cart_notice > div.et_pb_module_inner', 'regiune' => 'wc:cos_notificari'],
    ['document' => '/cos/', 'selector' => 'div.et_pb_wc_cart_products > div.et_pb_module_inner', 'regiune' => 'wc:cos_produse'],
    ['document' => '/cos/', 'selector' => 'div.et_pb_wc_cart_products', 'regiune' => 'wc:cos_produse', 'mod' => 'atribut', 'atribut' => 'class'],
    ['document' => '/cos/', 'selector' => 'div.et_pb_wc_cart_totals > div.et_pb_module_inner', 'regiune' => 'wc:cos_totaluri'],
    ['document' => '/cos/', 'selector' => 'div.et_pb_wc_cart_totals', 'regiune' => 'wc:cos_totaluri', 'mod' => 'atribut', 'atribut' => 'class'],
    ['document' => 'produs:*', 'selector' => 'div.et_pb_wc_add_to_cart > div.et_pb_module_inner', 'regiune' => 'wc:adauga_in_cos'],
    ['document' => '/calendar/', 'selector' => 'div.wc-products-calendar', 'regiune' => 'wcpc:evenimente', 'mod' => 'atribut', 'atribut' => 'data-events'],
    ['document' => '/calendar/', 'selector' => 'select.wcpc-category-filter', 'regiune' => 'wcpc:categorii'],
    ['document' => '/my-account/', 'selector' => 'div.et-l--post > div.et_builder_inner_content', 'regiune' => 'wc:cont'],
    ['document' => '/my-account/', 'jeton' => 'clase_body'],
    ['document' => '/my-account/', 'selector' => 'head > title', 'jeton' => 'titlu'],
];
$optiuni = ['url' => $url, 'nonce' => 'eeee444444', 'ua' => 'windows', 'an' => $an, 'antet' => 41, 'subsol' => 42, 'corp404' => 43,
    'meniu' => [['/', 'Acasă'], ['/calendar/', 'Calendar'], ['/cos/', 'Coș']], 'cale404' => '/x4-inexistent/', 'facuta' => $ziCaptura . 'T10:00:00+02:00'];
/**
 * Planul și scrierea capturii (ca importul capturat): întoarce [planul, ce s-a scris sau eroarea].
 *
 * @return array{0: PlanCapturat, 1: array<string, mixed>}
 */
$importa = static function (string $dosarCaptura, array $paginiCaptura, bool $pastreaza) use ($pagini, $doarCaptura, $reguli, $optiuni, $url, $an, $db): array {
    capturaDiviProba($dosarCaptura, array_merge($paginiCaptura, $doarCaptura), $optiuni);
    $dosar = DosarCapturi::deschide($dosarCaptura);
    $aruncate = [];
    foreach ($dosar->toate() as $x) {
        $r = $dosar->raspuns($x['url']);
        foreach ($r !== null && str_contains($r->corp, '<!DOCTYPE html>') ? (new Divi4())->transforma($r->corp, $url, [])->necunoscute : [] as $n) {
            $aruncate[$n['sha256']] = ['sha256' => $n['sha256'], 'motiv' => 'proba: ' . ($n['id'] ?? $n['inceput'])];
        }
    }
    $reguliImport = ['continut' => 'capturat', 'dialect' => 'divi4', 'scripturi_aruncate' => array_values($aruncate), 'regiuni' => $reguli];
    $pc = new PlanCapturat();
    $taieri = [];
    $paginiDoc = [];
    foreach ($paginiCaptura as $pg) {
        $r = $dosar->dupaCale($pg['cale']);
        $rd = (new Divi4($dosar))->transforma((string) $r?->corp, $url, $reguliImport, $pg['cale']);
        $tt = Divi4Taiere::taie($rd, ['tip' => 'pagina', 'cale' => $pg['cale'], 'seo' => null, 'an' => ['modul' => 'et_pb_text_0_tb_footer', 'an' => $an],
            'regiuni' => PlanCapturat::regiuniDocument($reguliImport, 'pagina', $pg['cale']), 'stare' => $pc->stareCaptura($dosar, $pg['cale'])]);
        foreach (array_merge($rd->probleme, $tt->probleme) as $pb) {
            $pc->probleme[] = $pg['cale'] . ': ' . $pb;
        }
        $pc->adaugaDocument('pagina:' . $pg['id'], 'pagina', $tt, ['titlu' => $pg['titlu'], 'wp_id' => $pg['id'], 'status' => 200, 'sha_captura' => (string) $r?->sha256(),
            'antete' => PlanCapturat::antete((array) $r?->antete, $url), 'valori_import' => ['cale' => $pg['cale']]]);
        $taieri[$pg['cale']] = $tt;
        $paginiDoc[$pg['cale']] = 'pagina:' . $pg['id'];
    }
    $pc->dinCaptura($dosar, $reguliImport, $paginiDoc, [], ['modul' => 'et_pb_text_0_tb_footer', 'an' => $an]);
    $pc->grupeaza();
    $db->beginTransaction();
    try {
        $paginiId = [];
        foreach ($paginiCaptura as $pg) {
            $db->prepare('INSERT INTO pages (title, slug, html_content, is_published) VALUES (?, ?, ?, 1)')->execute([$pg['titlu'], trim($pg['cale'], '/') . ($pastreaza ? '' : '-x'),
                $taieri[$pg['cale']]->continut]);
            $paginiId['pagina:' . $pg['id']] = (int) $db->lastInsertId();
        }
        $scris = $pc->probleme === [] ? ScriereCapturata::scrie($db, $pc, $paginiId, CadruCapturat::scripturiRuntime('divi4@1')) : ['probleme' => $pc->probleme];
        if ($pastreaza && !isset($scris['probleme'])) {
            $db->commit();
        } else {
            $db->rollBack();
        }
    } catch (Throwable $e) {
        $db->rollBack();
        $scris = ['eroare' => $e->getMessage()];
    }
    return [$pc, $scris];
};
// Întâi un octet schimbat în calendarul capturat (o etichetă a pluginului): dovada regiunii wcpc:evenimente e NU, nimic scris.
$paginiMut = $pagini;
$paginiMut[2]['inCorp'] = $corpCalendar(str_replace('De la data:', 'De la Data:', $atributCapturat));
[, $scrisMut] = $importa($lucru . '/captura-mut', $paginiMut, false);
$verifica('dovada pe o captură scrisă independent: un octet schimbat în data-events capturat (o etichetă) = NU la import, cu regiunea wcpc:evenimente și primul octet '
    . 'diferit; nimic scris', str_contains((string) ($scrisMut['eroare'] ?? ''), 'dovada regiunilor') && str_contains((string) ($scrisMut['eroare'] ?? ''), 'wcpc:evenimente')
    && str_contains((string) ($scrisMut['eroare'] ?? ''), 'prima diferență la octetul')
    && (int) $db->query('SELECT COUNT(*) FROM regiuni_capturate')->fetchColumn() === 0, json_encode($scrisMut, JSON_UNESCAPED_UNICODE));
[$pc, $scris] = $importa($lucru . '/captura', $pagini, true);
$regiuniScrise = $db->query("SELECT CONCAT(regiune, ':', n) FROM regiuni_capturate ORDER BY regiune, document, n")->fetchAll(PDO::FETCH_COLUMN);
$octetiCalendar = (string) $db->query("SELECT octeti FROM regiuni_capturate WHERE regiune = 'wcpc:evenimente'")->fetchColumn();
$verifica('importul capturii de probă: niciun NU; dovada randatorilor calendarului (data-events octet cu octet, după ce importul face relative adresele proprii '
    . 'ale site-ului vechi; filtrul), a formularului produsului cu lista datelor (azi = ziua capturii: data trecută între timp e în listă) și a coșului; 10 regiuni',
    $pc->probleme === [] && !isset($scris['eroare']) && !isset($scris['probleme']) && count($regiuniScrise) === 10
    && in_array('wcpc:evenimente:0', $regiuniScrise, true) && in_array('wcpc:categorii:0', $regiuniScrise, true)
    && !str_contains($octetiCalendar, 'atelierele-proba.example.test') && str_contains($octetiCalendar, '&quot;url&quot;:&quot;\/product\/weekend-pictura-proba\/')
    && $pc->ziCaptura === $ziCaptura, json_encode([$pc->probleme, $scris, $regiuniScrise, $pc->ziCaptura], JSON_UNESCAPED_UNICODE));

// Licența „ateliere” (cu date_evenimente) și serverul.
$port = (int) (getenv('CMS_DEV_PORT') ?: 8701) + 67;
$origine = 'http://127.0.0.1:' . $port;
$verifica('licența „ateliere” și serverul cu magazin_wc pornesc', $licenta('ateliere', 'statistici=oprit') && $pornesteServer($port));
$adaugaCupon = static function (string $cod, float $valoare) use ($db): void {
    $db->prepare("INSERT INTO coupons (name, code, type, value, is_active, wc_tip, created_at) VALUES (?, ?, 'percent', ?, 1, 'percent', NOW())")
        ->execute([$cod, $cod, $valoare]);
};
$adaugaCupon('gratis', 100);

$rCal = $cerere($port, '/calendar/');
$asteptatAtribut = Regiuni::jsonAttrWp(RandareCalendar::evenimente($db, '/calendar/'));
$verifica('GET /calendar/: data-events randat din datele de acum (aceleași evenimente, adresele relative), filtrul cu categoriile, modulul wcpc/v1/calendar.js în '
    . 'pagină, configurația calendarului în ax-date (fără scriptul inline), fără biblioteca de pe CDN',
    $rCal['cod'] === 200 && str_contains($rCal['corp'], 'class="wc-products-calendar" data-events="' . $asteptatAtribut . '"')
    && str_contains($rCal['corp'], "<option value=\"9002\">\n\t\t\t\t\t\t\tAteliere creative") && str_contains($rCal['corp'], 'wcpc/v1/calendar.js?v=')
    && str_contains($rCal['corp'], '"wcpcCalendarConfig"') && !str_contains($rCal['corp'], 'var wcpcCalendarConfig') && !str_contains($rCal['corp'], 'cdn.jsdelivr.net'),
    substr($rCal['corp'], (int) strpos($rCal['corp'], 'wcpc-calendar-wrap'), 400));
$rProdus = $cerere($port, '/product/atelier-ceramica-proba/?selected_date=' . $zi(7));
$rProdusPict = $cerere($port, '/product/weekend-pictura-proba/');
$verifica('GET pagina produsului: lista „Selectează data” cu datele viitoare de azi (fără cea trecută între timp), cea din ?selected_date= aleasă; obligatorie',
    $rProdus['cod'] === 200 && str_contains($rProdus['corp'], '<option value="' . $dC1 . '" selected>') && str_contains($rProdus['corp'], '<option value="' . $dC2 . '">')
    && !str_contains($rProdus['corp'], 'value="' . $dC0 . '"') && str_contains($rProdus['corp'], 'name="wcpc_selected_date" id="wcpc_selected_date_701" required')
    && str_contains($rProdusPict['corp'], '<option value="' . $dP1 . '">'), substr($rProdus['corp'], (int) strpos($rProdus['corp'], '<form class="cart"'), 900));

// Adăugarea fără JavaScript (formularul): fără dată, cu o dată trecută, cu o dată bună.
$notificari = static fn (string $html): string => substr($html, (int) strpos($html, 'woocommerce-notices-wrapper'), 700);
$rFara = $cerere($port, '/product/atelier-ceramica-proba/', 'POST', ['add-to-cart' => '701', 'quantity' => '1'], [], 'ana');
$cosFara = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$cerere($port, '/product/atelier-ceramica-proba/', 'POST', ['add-to-cart' => '701', 'quantity' => '1', 'wcpc_selected_date' => (string) $dC0], [], 'ana');
$cosTrecuta = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$rBun = $cerere($port, '/product/atelier-ceramica-proba/', 'POST', ['add-to-cart' => '701', 'quantity' => '1', 'wcpc_selected_date' => (string) $dC1], [], 'ana');
$cosBun = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$verifica('formularul (POST /product/…): fără dată, refuzat (302 la coș, „Te rog alege o dată pentru …”, coșul gol); o dată trecută, „…nu mai este disponibilă…”; '
    . 'o dată bună: adăugat, iar coșul arată datele sub nume („Selected Date”, „Selected Time”, „Date Note”, ca pe site-ul vechi)',
    $rFara['cod'] === 302 && ($rFara['antete']['location'] ?? '') === '/cos/' && str_contains($cosFara['corp'], 'Te rog alege o dată pentru &bdquo;Atelier de ceramică')
    && str_contains($cosFara['corp'], 'Coșul tău este în prezent gol.') && str_contains($cosTrecuta['corp'], 'nu mai este disponibilă. Te rog alege altă dată.')
    && $rBun['cod'] === 302 && str_contains($cosBun['corp'], '<dt class="variation-SelectedDate">Selected Date:</dt>')
    && str_contains($cosBun['corp'], '<dd class="variation-SelectedDate"><p>' . $zi(7) . '</p>') && str_contains($cosBun['corp'], '<p>10:00 to 13:00</p>')
    && str_contains($cosBun['corp'], '<dd class="variation-DateNote"><p>Adu un șorț.</p>'),
    $notificari($cosFara['corp']) . ' | ' . $notificari($cosTrecuta['corp']) . ' | ' . substr($cosBun['corp'], (int) strpos($cosBun['corp'], 'product-name'), 600));
// ?add-to-cart=&selected_date= pe orice adresă.
$rAdr = $cerere($port, '/?add-to-cart=701&selected_date=' . $zi(14), 'GET', null, [], 'ana');
$cosAdr = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$rAdrFara = $cerere($port, '/calendar/?add-to-cart=701', 'GET', null, [], 'bogdan');
$cosAdrFara = $cerere($port, '/cos/', 'GET', null, [], 'bogdan');
$verifica('?add-to-cart=701&selected_date=<zi>: 302 la coș, un rând nou cu ziua lui; fără selected_date: pagina cerută (200), nimic adăugat, eroarea la coș',
    $rAdr['cod'] === 302 && ($rAdr['antete']['location'] ?? '') === '/cos/' && str_contains($cosAdr['corp'], '<p>' . $zi(14) . '</p>')
    && substr_count($cosAdr['corp'], '<dt class="variation-SelectedDate">') === 2 && $rAdrFara['cod'] === 200
    && str_contains($cosAdrFara['corp'], 'Te rog alege o dată pentru') && str_contains($cosAdrFara['corp'], 'Coșul tău este în prezent gol.'),
    json_encode([$rAdr['cod'], $rAdr['antete']['location'] ?? null, $rAdrFara['cod']]) . ' ' . $notificari($cosAdrFara['corp']));
// API-ul coșului (scripturile).
$jeton = (string) (json_decode($cerere($port, '/api/wc/jeton', 'GET', null, [], 'cris')['corp'], true)['data']['jeton'] ?? '');
$api = static fn (array $date) => json_decode($cerere($port, '/api/wc/cos/adauga', 'POST', $date, ['Origin: ' . $origine, 'X-WC-Jeton: ' . $jeton], 'cris')['corp'], true);
$aFaraApi = $api(['product_id' => '702', 'quantity' => '1']);
$aCuApi = $api(['product_id' => '702', 'quantity' => '1', 'wcpc_selected_date' => (string) $dP1]);
$aZiApi = $api(['product_id' => '701', 'quantity' => '1', 'selected_date' => $zi(7)]);
$verifica('API-ul (POST /api/wc/cos/adauga): fără dată, success false cu mesajul (text, fără HTML); cu wcpc_selected_date sau selected_date, adăugat',
    ($aFaraApi['success'] ?? null) === false && str_contains((string) ($aFaraApi['data']['message'] ?? ''), 'Te rog alege o dată pentru „Weekend de pictură”')
    && ($aCuApi['success'] ?? null) === true && ($aCuApi['data']['count'] ?? null) === 1 && ($aZiApi['data']['count'] ?? null) === 2,
    json_encode([$aFaraApi, $aCuApi['success'] ?? null, $aZiApi['data']['count'] ?? null], JSON_UNESCAPED_UNICODE));
// O dată ascunsă între timp scoate rândul din coș, la citire.
Date::seteazaActiv($db, $dC2, false);
$cosAscuns = $cerere($port, '/cos/', 'GET', null, [], 'ana');
Date::seteazaActiv($db, $dC2, true);
$cosDupa = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$verifica('coșul: o dată ascunsă între timp scoate rândul ei (mesajul „…a fost scos din coș pentru că data aleasă nu mai este disponibilă…”), celălalt rămâne',
    str_contains($cosAscuns['corp'], 'a fost scos din coș pentru că data aleasă nu mai este disponibilă') && substr_count($cosAscuns['corp'], '<dt class="variation-SelectedDate">') === 1
    && substr_count($cosDupa['corp'], '<dt class="variation-SelectedDate">') === 1, $notificari($cosAscuns['corp']));

// Partea din browser: cos-plutitor.js trimite data, calendar.js desenează luna (și capturile pentru proprietar, cu CMS_DEV_CAPTURI_EVENIMENTE).
$areBrowser = trim((string) shell_exec('node -e "require(\'playwright\')" 2>/dev/null && echo da')) === 'da';
if ($areBrowser) {
    $fisierBrowser = $lucru . '/browser.json';
    $capturi = (string) (getenv('CMS_DEV_CAPTURI_EVENIMENTE') ?: '');
    if ($capturi !== '') {
        @mkdir($capturi, 0770, true);
    }
    exec('CMS_DEV_URL=' . escapeshellarg($origine) . ' CMS_DEV_PRODUS=/product/atelier-ceramica-proba/ CMS_DEV_CALENDAR=/calendar/ CMS_DEV_ZI=' . escapeshellarg($zi(7))
        . ' CMS_DEV_REZULTAT=' . escapeshellarg($fisierBrowser) . ($capturi !== '' ? ' CMS_DEV_CAPTURI=' . escapeshellarg($capturi) : '')
        . ' node ' . escapeshellarg($radacina . '/tools/dev/date-evenimente-browser.cjs') . ' 2>&1', $iesireBrowser, $codBrowser);
    $rb = json_decode((string) @file_get_contents($fisierBrowser), true);
    $pb = is_array($rb) ? $rb['produs'] : [];
    $verifica('în browser, pagina produsului: lista obligatorie (fără dată, browserul nu trimite nimic); cu o dată, cos-plutitor.js trimite prin API și '
        . 'wcpc_selected_date, numărul coșului crește; o dată pusă în pagină care nu există e refuzată de server, cu mesajul în panoul coșului; stilul listei pus de '
        . 'calendar.js', $codBrowser === 0 && is_array($rb) && ($pb['lista']['obligatorie'] ?? false) === true && ($pb['lista']['stil'] ?? false) === true
        && ($pb['faraDataCereri'] ?? -1) === 0 && ($pb['faraDataValid'] ?? true) === false && ($pb['raspuns']['success'] ?? null) === true
        && count($pb['trimis'] ?? []) >= 1 && str_contains((string) ($pb['trimis'][0] ?? ''), 'wcpc_selected_date') && str_contains((string) ($pb['trimis'][0] ?? ''), (string) $pb['valoare'])
        && ($pb['numar'] ?? null) === '1' && ($pb['raspunsRau']['success'] ?? null) === false && str_contains((string) ($pb['mesajRau'] ?? ''), 'nu mai este disponibilă')
        && ($pb['numarDupaRau'] ?? null) === '1', json_encode([$codBrowser, $rb, array_slice($iesireBrowser, -5)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cb = is_array($rb) ? $rb['calendar']['stare'] : [];
    $verifica('în browser, calendarul: o lună de 42 de zile, luna de azi, zilele cu evenimente din data-events (ziua de peste 7 zile, dacă e în luna aceasta); nicio '
        . 'eroare JavaScript, nicio cerere spre altă gazdă (nici CDN-ul)', is_array($rb) && ($cb['calendare'] ?? 0) === 1 && ($cb['zile'] ?? 0) === 42
        && ($cb['titlu'] ?? '') === Date::LUNI[(int) date('n') - 1] . ' ' . date('Y')
        && (substr($zi(7), 0, 7) !== date('Y-m') || in_array($zi(7), $cb['cuEvenimente'] ?? [], true)) && $rb['erori'] === [] && $rb['straine'] === [],
        json_encode([$cb, $rb['erori'] ?? null, $rb['straine'] ?? null], JSON_UNESCAPED_UNICODE));
    if ($capturi !== '') {
        $scrie('  (capturile pentru proprietar: ' . implode(', ', (array) ($rb['capturi'] ?? [])) . ' în ' . $capturi . ')');
    }
} else {
    $scrie('  SĂRIT partea din browser: Playwright nu e instalat');
}

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 3. Comanda: finalizarea, cheile liniei, comanda primită, emailul, contul; datele ascunse între timp');
$db->exec("INSERT INTO settings (`key`, `value`) VALUES ('store_name', 'Atelierele Probă'), ('order_email_from_address', 'site@exemplu.ro'),
    ('email_delivery_method', 'smtp'), ('smtp_host', '') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
$mailuri = static function () use ($lucru): array {
    $r = [];
    foreach (glob($lucru . '/mail/*.eml') ?: [] as $f) {
        $parti = preg_split('/\r?\n\r?\n/', (string) file_get_contents($f), 2) ?: [''];
        $corp = (string) ($parti[1] ?? '');
        $r[] = $parti[0] . "\n\n" . (preg_match('/^Content-Transfer-Encoding:\s*base64/mi', $parti[0]) === 1 ? (string) base64_decode($corp)
            : (preg_match('/^Content-Transfer-Encoding:\s*quoted-printable/mi', $parti[0]) === 1 ? quoted_printable_decode($corp) : $corp));
    }
    return $r;
};
$jetonDin = static fn (string $html): string => preg_match('/name="_jeton" value="([a-f0-9]{10})"/', $html, $m) === 1 ? $m[1] : '';
$postare = static fn (string $cale, array $date, string $borcan) => $cerere($port, $cale, 'POST', $date, ['Origin: ' . $origine], $borcan);
$facturare = static fn (string $prenume, string $email) => ['billing_first_name' => $prenume, 'billing_last_name' => 'Probescu', 'billing_company' => '',
    'billing_country' => 'RO', 'billing_address_1' => 'Strada Probei 1', 'billing_address_2' => '', 'billing_city' => 'Cluj-Napoca', 'billing_state' => 'CJ',
    'billing_postcode' => '400001', 'billing_phone' => '0700 000 101', 'billing_email' => $email, 'order_comments' => '', 'terms' => '1'];
$comandaLui = static function (string $email) use ($db): ?array {
    $q = $db->prepare('SELECT * FROM orders WHERE billing_email = ? ORDER BY id DESC LIMIT 1');
    $q->execute([$email]);
    $r = $q->fetch();
    return is_array($r) ? $r : null;
};
$metaLiniilor = static function (int $comanda) use ($db): array {
    $q = $db->prepare('SELECT i.product_id, m.cheie, m.valoare FROM order_items i JOIN order_item_meta m ON m.order_item_id = i.id WHERE i.order_id = ? ORDER BY i.id, m.id');
    $q->execute([$comanda]);
    $r = [];
    foreach ($q->fetchAll() as $x) {
        $r[(int) $x['product_id']][] = [(string) $x['cheie'], (string) $x['valoare']];
    }
    return $r;
};

// Dana: două locuri la ceramică (prima dată) și weekendul de pictură, cu cuponul de 100% (plătită pe loc), cu cont nou.
$cerere($port, '/product/atelier-ceramica-proba/', 'POST', ['add-to-cart' => '701', 'quantity' => '2', 'wcpc_selected_date' => (string) $dC1], [], 'dana');
$cerere($port, '/product/weekend-pictura-proba/', 'POST', ['add-to-cart' => '702', 'quantity' => '1', 'wcpc_selected_date' => (string) $dP1], [], 'dana');
$ckDana = $cerere($port, '/checkout/', 'GET', null, [], 'dana');
$postare('/api/wc/checkout', ['actiune' => 'cupon', '_jeton' => $jetonDin($ckDana['corp']), 'coupon_code' => 'gratis'], 'dana');
$ckDana2 = $cerere($port, '/checkout/', 'GET', null, [], 'dana');
$mailuriInainte = count($mailuri());
$rDana = $postare('/api/wc/checkout', ['actiune' => 'comanda', '_jeton' => $jetonDin($ckDana2['corp']), 'createaccount' => '1'] + $facturare('Dana', 'dana@exemplu.ro'), 'dana');
$cDana = $comandaLui('dana@exemplu.ro');
$metaDana = $cDana !== null ? $metaLiniilor((int) $cDana['id']) : [];
$verifica('finalizarea arată datele sub fiecare produs; comanda gratuită plasată (plătită); fiecare linie are perechile arătate (ca WooCommerce: „Selected Date”, '
    . '„Selected Time”, „Date Note”) și cheile ascunse _wcpc_data_id (id-ul datei) și _wcpc_data (ziua)',
    str_contains($ckDana['corp'], '<p class="ax-wc__produs-date">Selected Date: ' . $zi(7) . '</p>') && str_contains($ckDana['corp'], '<p class="ax-wc__produs-date">Selected Time: 10:00 to 13:00</p>')
    && str_contains($ckDana['corp'], '<p class="ax-wc__produs-date">Selected Date: ' . $zi(20) . '</p>') && $rDana['cod'] === 302 && $cDana !== null
    && str_starts_with($rDana['antete']['location'] ?? '', '/checkout/order-received/' . $cDana['order_number'] . '/?key=') && $cDana['payment_status'] === 'paid'
    && ($metaDana[$pCeramica] ?? null) === [['Selected Date', $zi(7)], ['Selected Time', '10:00 to 13:00'], ['Date Note', 'Adu un șorț.'], ['_wcpc_data_id', (string) $dC1],
        ['_wcpc_data', $zi(7)]]
    && ($metaDana[$pPictura][0] ?? null) === ['Selected Date', $zi(20)] && in_array(['_wcpc_data_id', (string) $dP1], $metaDana[$pPictura] ?? [], true),
    json_encode([$rDana['cod'], $rDana['antete']['location'] ?? null, $cDana['status'] ?? null, $metaDana], JSON_UNESCAPED_UNICODE));
$rPrimita = $cerere($port, (string) ($rDana['antete']['location'] ?? '/'), 'GET', null, [], 'dana');
$rContComanda = $cerere($port, '/my-account/view-order/' . ($cDana['order_number'] ?? '0') . '/', 'GET', null, [], 'dana');
$emailDana = array_values(array_filter(array_slice($mailuri(), $mailuriInainte), static fn (string $m): bool => str_contains($m, 'dana@exemplu.ro')
    && str_contains($m, 'Selected Date: ' . $zi(7))));
$verifica('comanda primită și comanda din cont arată datele sub produs (fără cheile ascunse); emailul comenzii le are după numele produsului, cu nota',
    $rPrimita['cod'] === 200 && str_contains($rPrimita['corp'], '<span class="ax-wc__produs-date">Selected Date: ' . $zi(7) . '</span>')
    && str_contains($rPrimita['corp'], '<span class="ax-wc__produs-date">Date Note: Adu un șorț.</span>') && !str_contains($rPrimita['corp'], '_wcpc_data')
    && $rContComanda['cod'] === 200 && str_contains($rContComanda['corp'], '<span class="ax-wc__produs-date">Selected Time: 10:00 to 13:00</span>')
    && !str_contains($rContComanda['corp'], '_wcpc_data') && count($emailDana) >= 1 && str_contains($emailDana[0], 'Date Note: Adu un ')
    && !str_contains($emailDana[0], '_wcpc_data'),
    json_encode([$rPrimita['cod'], $rContComanda['cod'], count($emailDana), count($mailuri())]));
// Emil: un loc la aceeași dată, de plătit (nu se numără la participanți).
$cerere($port, '/?add-to-cart=701&selected_date=' . $zi(7), 'GET', null, [], 'emil');
$ckEmil = $cerere($port, '/checkout/', 'GET', null, [], 'emil');
$rEmil = $postare('/api/wc/checkout', ['actiune' => 'comanda', '_jeton' => $jetonDin($ckEmil['corp'])] + $facturare('Emil', 'emil@exemplu.ro'), 'emil');
$cEmil = $comandaLui('emil@exemplu.ro');
// Gabi: un produs fără date (comanda lui rămâne una obișnuită în panou).
$cerere($port, '/?add-to-cart=703', 'GET', null, [], 'gabi');
$ckGabi = $cerere($port, '/checkout/', 'GET', null, [], 'gabi');
$postare('/api/wc/checkout', ['actiune' => 'cupon', '_jeton' => $jetonDin($ckGabi['corp']), 'coupon_code' => 'gratis'], 'gabi');
$ckGabi2 = $cerere($port, '/checkout/', 'GET', null, [], 'gabi');
$postare('/api/wc/checkout', ['actiune' => 'comanda', '_jeton' => $jetonDin($ckGabi2['corp'])] + $facturare('Gabi', 'gabi@exemplu.ro'), 'gabi');
$cGabi = $comandaLui('gabi@exemplu.ro');
// Flavia: data e ascunsă între deschiderea finalizării și plasare: comanda nu se plasează, rândul iese din coș cu mesajul lui.
$cerere($port, '/product/atelier-ceramica-proba/', 'POST', ['add-to-cart' => '701', 'quantity' => '1', 'wcpc_selected_date' => (string) $dC2], [], 'flavia');
$ckFlavia = $cerere($port, '/checkout/', 'GET', null, [], 'flavia');
Date::seteazaActiv($db, $dC2, false);
$rFlavia = $postare('/api/wc/checkout', ['actiune' => 'comanda', '_jeton' => $jetonDin($ckFlavia['corp'])] + $facturare('Flavia', 'flavia@exemplu.ro'), 'flavia');
$dupaFlavia = $cerere($port, (string) ($rFlavia['antete']['location'] ?? '/checkout/'), 'GET', null, [], 'flavia');
if ($dupaFlavia['cod'] === 302) {
    $dupaFlavia = $cerere($port, (string) ($dupaFlavia['antete']['location'] ?? '/cos/'), 'GET', null, [], 'flavia');
}
Date::seteazaActiv($db, $dC2, true);
// Sub lacătul plasării (Checkout::verificaSubLacat): o dată trecută sau ascunsă oprește plasarea, chiar dacă rândul a trecut de citirea coșului.
$subLacat = static function (int $dataId, int $produsId) use ($db): string {
    $m = new ReflectionMethod(Checkout::class, 'verificaSubLacat');
    $db->beginTransaction();
    try {
        $m->invoke(null, $db, [['data' => ['id' => $dataId], 'produs' => ['id' => $produsId, 'name' => 'Atelier de probă'], 'cant' => 1]], ['cupoane' => [], 'subtotal' => 0.0],
            'x@exemplu.ro', null);
        return 'trece';
    } catch (DomainException $e) {
        return $e->getMessage();
    } finally {
        $db->rollBack();
    }
};
Date::seteazaActiv($db, $dC2, false);
$lacatAscunsa = $subLacat($dC2, $pCeramica);
Date::seteazaActiv($db, $dC2, true);
$verifica('o comandă de plătit (Emil) plasată cu data; una fără date (Gabi) fără chei; data ascunsă după deschiderea finalizării: nimic plasat, mesajul „…a fost scos '
    . 'din coș…”; sub lacătul plasării, o dată trecută, ascunsă sau a altui produs oprește plasarea, una bună trece',
    $rEmil['cod'] === 302 && $cEmil !== null && $cEmil['payment_status'] === 'unpaid' && in_array(['_wcpc_data_id', (string) $dC1], $metaLiniilor((int) $cEmil['id'])[$pCeramica] ?? [], true)
    && $cGabi !== null && $cGabi['payment_status'] === 'paid' && $metaLiniilor((int) $cGabi['id']) === [] && $comandaLui('flavia@exemplu.ro') === null
    && str_contains($dupaFlavia['corp'], 'a fost scos din coș pentru că data aleasă nu mai este disponibilă')
    && str_contains($subLacat($dC0, $pCeramica), 'nu mai este disponibilă') && str_contains($lacatAscunsa, 'nu mai este disponibilă')
    && str_contains($subLacat($dP1, $pCeramica), 'nu mai este disponibilă') && $subLacat($dC1, $pCeramica) === 'trece',
    json_encode([$rEmil['cod'], $cEmil['payment_status'] ?? null, $cGabi['payment_status'] ?? null, $rFlavia['cod'], $rFlavia['antete']['location'] ?? null,
        $lacatAscunsa], JSON_UNESCAPED_UNICODE));
// O comandă importată din WooCommerce (plătită): doar perechile arătate, fără cheile ascunse; un nume care arată ca o formulă (exportul CSV).
$db->prepare("INSERT INTO orders (order_number, user_id, status, payment_status, payment_method, shipping_method, subtotal, total, billing_first_name, billing_last_name,
    billing_phone, billing_email, billing_address_line1, billing_city, billing_county, billing_postcode, created_at) VALUES ('8801', NULL, 'completed', 'paid', 'stripe', 'fara',
    250, 250, ?, 'Importat', '+40 700 000 999', 'importat@exemplu.ro', 'Str', 'Oraș', 'Cluj', '400001', ?)")->execute(['=HYPERLINK("http://x")', $zi(-30) . ' 09:00:00']);
$cImport = (int) $db->lastInsertId();
$db->prepare('INSERT INTO order_items (order_id, product_id, product_name, quantity, unit_price, line_total) VALUES (?, ?, ?, 1, 250, 250)')
    ->execute([$cImport, $pCeramica, 'Atelier de ceramică & lut - începători']);
$linieImport = (int) $db->lastInsertId();
$db->prepare('INSERT INTO order_item_meta (order_item_id, cheie, valoare) VALUES (?, ?, ?), (?, ?, ?)')
    ->execute([$linieImport, 'Selected Date', $zi(7), $linieImport, 'Selected Time', '10:00 to 13:00']);

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 4. Panoul: datele produsului, evenimentele, participanții, CSV-ul, comenzile, setările');
$db->prepare('INSERT INTO admins (email, password_hash, role) VALUES (?, ?, ?)')
    ->execute(['magazin@exemplu.ro', password_hash('Parola-de-proba-1', PASSWORD_BCRYPT), 'administrator_magazin']);
$cerere($port, '/admin/login', 'GET', null, [], 'admin');
$cerere($port, '/admin/login', 'POST', ['email' => 'magazin@exemplu.ro', 'password' => 'Parola-de-proba-1'], ['Origin: ' . $origine], 'admin');
$adm = static fn (string $cale) => $cerere($port, $cale, 'GET', null, [], 'admin');
$rEv = $adm('/admin/products/evenimente');
$csrf = $extrage($rEv['corp'], '/name="_csrf" value="([0-9a-f]{64})"/');
$admPost = static fn (string $cale, array $date) => $cerere($port, $cale, 'POST', $date + ['_csrf' => $csrf], ['Origin: ' . $origine], 'admin');
$participantiRand = static fn (string $html, int $id): ?int => preg_match('#<tr data-data="' . $id . '">.*?</td><td>.*?</td><td>(\d+)</td>#s', $html, $m) === 1 ? (int) $m[1] : null;
$urmeazaHtml = substr($rEv['corp'], (int) strpos($rEv['corp'], 'evenimente-urmeaza'), (int) strpos($rEv['corp'], 'evenimente-trecute') - (int) strpos($rEv['corp'], 'evenimente-urmeaza'));
$trecuteHtml = substr($rEv['corp'], (int) strpos($rEv['corp'], 'evenimente-trecute'));
$verifica('„Evenimente” (rolul de administrator al magazinului): datele care urmează (cu cea ascunsă, marcată) și cele trecute; participanții plătiți ai fiecăreia '
    . '(ceramica, prima dată: 2 locuri ale Danei + 1 din comanda importată; comanda neplătită nu se numără); intrarea din meniu',
    $rEv['cod'] === 200 && $csrf !== '' && $participantiRand($urmeazaHtml, $dC1) === 3 && $participantiRand($urmeazaHtml, $dP1) === 1
    && $participantiRand($urmeazaHtml, $dC2) === 0 && str_contains($urmeazaHtml, '<tr data-data="' . $dA1 . '">') && str_contains($urmeazaHtml, 'ascunsă')
    && $participantiRand($trecuteHtml, $dC0) === 0 && $participantiRand($trecuteHtml, $dT1) === 0 && !str_contains($urmeazaHtml, '<tr data-data="' . $dC0 . '">')
    && str_contains($rEv['corp'], 'href="/admin/products/evenimente"'),
    json_encode([$rEv['cod'], $participantiRand($urmeazaHtml, $dC1), $participantiRand($urmeazaHtml, $dP1), strlen($urmeazaHtml), strlen($trecuteHtml)]));
$rPart = $adm('/admin/products/evenimente/' . $dC1);
$rPartToate = $adm('/admin/products/evenimente/' . $dC1 . '?toate=1');
$rCsv = $adm('/admin/products/evenimente/' . $dC1 . '/export');
$liniiCsv = explode("\n", trim(substr($rCsv['corp'], 3)));
$verifica('participanții unei date: comenzile plătite (Dana, cea importată), cu numele, emailul, telefonul; „toate” adaugă comanda neplătită (marcată); CSV-ul: UTF-8 cu '
    . 'BOM, „;”, antetul, o linie pe comandă, o valoare care arată ca o formulă începe cu apostrof',
    $rPart['cod'] === 200 && str_contains($rPart['corp'], 'dana@exemplu.ro') && str_contains($rPart['corp'], 'importat@exemplu.ro') && !str_contains($rPart['corp'], 'emil@exemplu.ro')
    && str_contains($rPart['corp'], '<strong>3</strong> participanți plătiți') && str_contains($rPartToate['corp'], 'emil@exemplu.ro')
    && str_contains($rPartToate['corp'], '(nu se numără)') && $rCsv['cod'] === 200 && str_starts_with($rCsv['antete']['content-type'] ?? '', 'text/csv')
    && str_starts_with($rCsv['corp'], "\xEF\xBB\xBF") && ($liniiCsv[0] ?? '') === 'Comanda;"Data comenzii";Prenume;Nume;Email;Telefon;Starea;Plata;Locuri'
    && count($liniiCsv) === 3 && str_contains($rCsv['corp'], '"\'=HYPERLINK(""http://x"")"') && str_contains($rCsv['corp'], "'+40 700 000 999")
    && str_contains($rCsv['corp'], ';dana@exemplu.ro;') && !str_contains($rCsv['corp'], 'emil@exemplu.ro'),
    json_encode([$rPart['cod'], $rCsv['cod'], $rCsv['antete']['content-type'] ?? null, $liniiCsv], JSON_UNESCAPED_UNICODE));

// Comenzile din panou: cea cu date are datele sub produse și nu se editează; cea fără date rămâne cum era.
$rComenzi = $adm('/admin/orders');
$comenziPanou = [];
preg_match_all('/data-order="([^"]*)"/', $rComenzi['corp'], $mm);
foreach ($mm[1] as $x) {
    $o = json_decode(html_entity_decode($x, ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
    if (is_array($o) && isset($o['id'])) {
        $comenziPanou[(int) $o['id']] = $o;
    }
}
$oDana = $comenziPanou[(int) ($cDana['id'] ?? 0)] ?? [];
$oGabi = $comenziPanou[(int) ($cGabi['id'] ?? 0)] ?? [];
$liniiDana = array_column((array) ($oDana['items'] ?? []), 'date', 'product_id');
$rEditare = $admPost('/admin/orders/' . (int) ($cEmil['id'] ?? 0) . '/items', ['product_id' => [(string) $pCeai], 'quantity' => ['1']]);
$verifica('panoul comenzilor: comanda cu date are semnul date_eveniment și datele arătate pe fiecare linie (fără cheile ascunse); cea fără date, fără ele; editarea '
    . 'produselor unei comenzi cu date (de plătit): refuzată, cu mesajul, nimic schimbat',
    $rComenzi['cod'] === 200 && ($oDana['date_eveniment'] ?? null) === true && ($liniiDana[$pCeramica][0] ?? null) === ['Selected Date', $zi(7)]
    && !str_contains(json_encode($oDana), '_wcpc_data') && $oGabi !== [] && !array_key_exists('date_eveniment', $oGabi)
    && !array_key_exists('date', (array) ($oGabi['items'][0] ?? [])) && str_contains($rComenzi['corp'], 'data-date-comanda')
    && (json_decode($rEditare['corp'], true)['error'] ?? '') === AdminController::MESAJ_DATE_PRODUSE
    && (int) $db->query('SELECT COUNT(*) FROM order_items WHERE order_id = ' . (int) ($cEmil['id'] ?? 0) . ' AND product_id = ' . $pCeramica)->fetchColumn() === 1,
    json_encode([$rComenzi['cod'], array_keys($comenziPanou), $oDana['date_eveniment'] ?? null, $liniiDana, $rEditare['corp']], JSON_UNESCAPED_UNICODE));

// Datele unui produs: adăugare (cu o greșeală întâi), fără jeton, ștergerea refuzată a unei date cu comenzi, ascunderea, ordinea.
$caleDate = '/admin/products/' . $pPictura . '/date';
$rDate = $adm($caleDate);
$rProduse = $adm('/admin/products');
$admPost($caleDate, ['actiune' => 'adauga', 'zi' => $zi(30), 'ora_inceput' => '10:00', 'ora_sfarsit' => '09:00']);
$dupaGreseala = $adm($caleDate);
$nInainte = count(Date::aleProdusului($db, $pPictura));
$admPost($caleDate, ['actiune' => 'adauga', 'zi' => $zi(30), 'ora_inceput' => '10:00', 'ora_sfarsit' => '12:30', 'nota' => 'Adu <b>pensule</b>.']);
Date::reseteaza();
$noua = array_values(array_filter(Date::aleProdusului($db, $pPictura), static fn (array $d): bool => $d['data_inceput'] === $zi(30)))[0] ?? null;
$cerere($port, $caleDate, 'POST', ['actiune' => 'adauga', 'zi' => $zi(31)], ['Origin: ' . $origine], 'admin');
$admPost($caleDate, ['actiune' => 'sterge', 'data' => (string) $dP1]);
$dupaStergereRefuzata = $adm($caleDate);
Date::reseteaza();
$calNou = json_decode(html_entity_decode((string) $extrage($cerere($port, '/calendar/')['corp'], '/data-events="([^"]*)"/'), ENT_QUOTES, 'UTF-8'), true);
$zileNoi = array_map(static fn (array $e): string => (string) $e['extendedProps']['date'], is_array($calNou) ? $calNou : []);
$produsNou = $cerere($port, '/product/weekend-pictura-proba/');
$verifica('datele produsului (panoul): pagina, legătura din lista produselor; o oră de sfârșit greșită: mesajul, nimic adăugat; o dată nouă (cu notă) apare în calendar '
    . 'și în lista paginii produsului; fără jetonul formularului nimic; ștergerea unei date cu comenzi: refuzată, cu mesajul',
    $rDate['cod'] === 200 && str_contains($rDate['corp'], 'Datele evenimentului') && str_contains($rProduse['corp'], 'href="/admin/products/' . $pPictura . '/date"')
    && str_contains($dupaGreseala['corp'], 'Ora de sfârșit e înaintea orei de început.') && $nInainte === 1 && $noua !== null && $noua['nota'] === 'Adu <b>pensule</b>.'
    && in_array($zi(30), $zileNoi, true) && str_contains($produsNou['corp'], '<option value="' . (int) ($noua['id'] ?? 0) . '">')
    && count(Date::aleProdusului($db, $pPictura)) === 2 && Date::dupaId($db, $dP1) !== null && str_contains($dupaStergereRefuzata['corp'], 'comenzi'),
    json_encode([$rDate['cod'], $nInainte, $noua, $zileNoi], JSON_UNESCAPED_UNICODE));
$admPost($caleDate, ['actiune' => 'ascunde', 'data' => (string) $dP1]);
Date::reseteaza();
$ascunsaPanou = Date::dupaId($db, $dP1)['activ'] ?? null;
$admPost($caleDate, ['actiune' => 'arata', 'data' => (string) $dP1]);
$admPost($caleDate, ['actiune' => 'sterge', 'data' => (string) ($noua['id'] ?? 0)]);
$admPost('/admin/products/' . $pCeramica . '/date', ['actiune' => 'jos', 'data' => (string) $dC1]);
Date::reseteaza();
$ordineJos = array_map(static fn (array $d): int => (int) $d['id'], Date::aleProdusului($db, $pCeramica));
$admPost('/admin/products/' . $pCeramica . '/date', ['actiune' => 'sus', 'data' => (string) $dC1]);
$admPost('/admin/products/' . $pCeramica . '/date', ['actiune' => 'sterge', 'data' => (string) $dP1]);
Date::reseteaza();
$verifica('ascunde / arată; ștergerea unei date fără comenzi; ordinea (jos, apoi sus); o dată a altui produs nu se atinge din pagina acestuia',
    $ascunsaPanou === 0 && (Date::dupaId($db, $dP1)['activ'] ?? null) === 1 && Date::dupaId($db, (int) ($noua['id'] ?? 0)) === null && $ordineJos === [$dC2, $dC1, $dC0]
    && array_map(static fn (array $d): int => (int) $d['id'], Date::aleProdusului($db, $pCeramica)) === [$dC1, $dC2, $dC0] && Date::dupaId($db, $dP1) !== null,
    json_encode([$ascunsaPanou, $ordineJos]));

// Setările: etichetele perechilor (o etichetă care ar fi o cheie ascunsă rămâne cea de dinainte).
$admPost('/admin/products/evenimente', ['etichete' => ['data' => 'Ziua atelierului', 'ora' => '_ascunsa', 'nota' => 'Notă'],
    'texte' => ['lista_eticheta' => 'Alege ziua', 'lista_gol' => 'Zilele libere…']]);
Setari::reseteaza();
$cerere($port, '/product/atelier-ceramica-proba/', 'POST', ['add-to-cart' => '701', 'quantity' => '1', 'wcpc_selected_date' => (string) $dC2], [], 'hana');
$cosHana = $cerere($port, '/cos/', 'GET', null, [], 'hana');
$produsEtichete = $cerere($port, '/product/atelier-ceramica-proba/');
$partDupa = $adm('/admin/products/evenimente/' . $dC1);
$verifica('setările din panou: eticheta nouă a zilei în coș (în locul celei vechi), lista paginii produsului cu textele noi; „_ascunsa” refuzată (rămâne „Selected '
    . 'Time”); comanda importată '
    . '(„Selected Date”) se numără în continuare la data ei',
    str_contains($cosHana['corp'], '<dt class="variation-Ziuaatelierului">Ziua atelierului:</dt>') && !str_contains($cosHana['corp'], 'Selected Date:')
    && str_contains($produsEtichete['corp'], '>Alege ziua</label>') && str_contains($produsEtichete['corp'], '<option value="">Zilele libere…</option>')
    && str_contains($partDupa['corp'], '<strong>3</strong> participanți plătiți') && Setari::eticheta($db, 'ora') === 'Selected Time',
    substr($cosHana['corp'], (int) strpos($cosHana['corp'], '<dl class="variation">'), 300));
$admPost('/admin/products/evenimente', ['etichete' => Setari::IMPLICITE['etichete'], 'texte' => ['lista_eticheta' => Setari::IMPLICITE['texte']['lista_eticheta'],
    'lista_gol' => Setari::IMPLICITE['texte']['lista_gol']]]);
Setari::reseteaza();

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 5. Pluginul oprit din licență: fără listă și fără calendar; comenzile vechi își păstrează datele');
$verifica('licența fără date_evenimente', $licenta('ateliere', 'statistici=oprit', 'date_evenimente=oprit'));
$rOpritProdus = $cerere($port, '/product/atelier-ceramica-proba/');
$cerere($port, '/product/atelier-ceramica-proba/', 'POST', ['add-to-cart' => '701', 'quantity' => '1'], [], 'ion');
$cosIon = $cerere($port, '/cos/', 'GET', null, [], 'ion');
$rOpritCal = $cerere($port, '/calendar/');
$rOpritAdmin = $adm('/admin/products/evenimente');
$rOpritDate = $adm('/admin/products/' . $pCeramica . '/date');
$rOpritEditare = $admPost('/admin/orders/' . (int) ($cEmil['id'] ?? 0) . '/items', ['product_id' => [(string) $pCeai], 'quantity' => ['1']]);
$rOpritCont = $cerere($port, '/my-account/view-order/' . ($cDana['order_number'] ?? '0') . '/', 'GET', null, [], 'dana');
$verifica('pluginul oprit: pagina produsului fără listă (formularul capturat), produsul se adaugă fără dată; calendarul gol (data-events="[]"); paginile din panou '
    . 'refuzate (403); produsele unei comenzi cu date tot nu se editează; comanda din cont își arată datele',
    $rOpritProdus['cod'] === 200 && !str_contains($rOpritProdus['corp'], 'wcpc_selected_date') && str_contains($cosIon['corp'], 'Atelier de ceramică')
    && !str_contains($cosIon['corp'], 'Coșul tău este în prezent gol.') && !str_contains($cosIon['corp'], 'variation-SelectedDate')
    && str_contains($rOpritCal['corp'], 'data-events="[]"') && $rOpritAdmin['cod'] === 403 && $rOpritDate['cod'] === 403
    && (json_decode($rOpritEditare['corp'], true)['error'] ?? '') === AdminController::MESAJ_DATE_PRODUSE
    && str_contains($rOpritCont['corp'], '<span class="ax-wc__produs-date">Selected Date: ' . $zi(7) . '</span>'),
    json_encode([$rOpritProdus['cod'], $rOpritCal['cod'], $rOpritAdmin['cod'], $rOpritDate['cod'], $rOpritEditare['corp']], JSON_UNESCAPED_UNICODE));
$licenta('ateliere', 'statistici=oprit');

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 6. Importul WooCommerce: fixtura inventată cu datele pluginului calendarului (meta inventate)');
$opresteServerele();
$dosarWp = $lucru . '/wp';
wordpressProba($root, $bazaWp, $dosarWp, ['prefix' => 'wp_', 'divi4' => true]);
$conectare = static fn (string $b): PDO => new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $b . ';charset=utf8mb4', $utilizator, $parolaDb,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$wp = $conectare($bazaWp);
foreach (preg_split('/;\n/', (string) file_get_contents(__DIR__ . '/fixturi-wp/woocommerce.sql')) as $instr) {
    $instr = trim((string) preg_replace('/^--.*$/m', '', $instr));
    if ($instr !== '') {
        $wp->exec($instr);
    }
}
// Forma pluginului calendarului (meta-urile produsului și opțiunea lui), cu valori inventate: o zi cu ore și notă, două zile „toată ziua”,
// una trecută; detaliile unei zile care nu e în listă (pluginul nu o arată); textele, cu „Pregram”.
$detaliu = static fn (string $toata, string $tip, string $sf, string $oi, string $os, string $nota): array => ['all_day' => $toata, 'duration_type' => $tip,
    'end_date' => $sf, 'start_time' => $oi, 'end_time' => $os, 'note' => $nota];
$zileWp = [$zi(10), $zi(12), $zi(-20)];
$detaliiWp = [$zi(10) => $detaliu('0', 'single', '', '10:00', '12:00', 'Adu un caiet.'), $zi(12) => $detaliu('1', 'multi', $zi(13), '', '', ''),
    $zi(-20) => $detaliu('0', 'single', $zi(-20), '18:00', '20:00', ''), $zi(40) => $detaliu('0', 'single', '', '09:00', '', '')];
$puneMeta = static function (int $post, string $cheie, ?string $valoare) use ($wp): void {
    $wp->prepare('DELETE FROM wp_postmeta WHERE post_id = ? AND meta_key = ?')->execute([$post, $cheie]);
    if ($valoare !== null) {
        $wp->prepare('INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, ?, ?)')->execute([$post, $cheie, $valoare]);
    }
};
$puneMeta(5001, '_available_dates', serialize($zileWp));
$puneMeta(5001, '_available_date_details', serialize($detaliiWp));
$wp->prepare("INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('wcpc_settings', ?, 'yes')")->execute([serialize(['dropdown_label' => 'Alege data atelierului',
    'dropdown_placeholder' => 'Datele libere…', 'popup_time_label_text' => 'Pregram', 'popup_add_to_cart_text' => 'Vezi atelierul', 'default_view' => 'dayGridMonth'])]);
$deschide = static fn (): SursaWooCommerce => new SursaWooCommerce(SursaWordPress::deschide(ConfigWordPress::citeste($dosarWp)));
$pl = PlanWooCommerce::fa($deschide());
$planZile = array_map(static fn (array $d): string => $d['wc_produs'] . ':' . $d['wc_cheie'] . ':' . ($d['data_sfarsit'] ?? '-') . ':' . ($d['ora_inceput'] ?? '-') . ':'
    . ($d['ora_sfarsit'] ?? '-') . ':' . $d['toata_ziua'] . ':' . ($d['nota'] ?? '-') . ':' . $d['ordine'], $pl->date);
$verifica('planul: niciun NU; datele produsului 5001 în ordinea pluginului (o zi cu ore și notă; două zile toată ziua; una trecută, importată și ea); detaliile unei zile '
    . 'în plus: un avertisment, nu se importă; textele calendarului („Pregram” → „Program”)',
    $pl->probleme === [] && $planZile === ['5001:' . $zi(10) . ':-:10:00:00:12:00:00:0:Adu un caiet.:0', '5001:' . $zi(12) . ':' . $zi(13) . ':-:-:1:-:1',
        '5001:' . $zi(-20) . ':-:18:00:00:20:00:00:0:-:2']
    && count(array_filter($pl->avertismente, static fn (string $a): bool => str_contains($a, 'produsul 5001: 1 detalii'))) === 1
    && $pl->texteEvenimente === ['lista_eticheta' => 'Alege data atelierului', 'lista_gol' => 'Datele libere…', 'buton' => 'Vezi atelierul', 'eticheta_ora' => 'Program'],
    json_encode([$pl->probleme, $planZile, $pl->texteEvenimente], JSON_UNESCAPED_UNICODE));
// Formele necunoscute: NU (nimic ghicit).
$nuPentru = static function (string $dates, string $detalii) use ($puneMeta, $deschide): string {
    $puneMeta(5001, '_available_dates', $dates);
    $puneMeta(5001, '_available_date_details', $detalii);
    return implode(' | ', PlanWooCommerce::fa($deschide())->probleme);
};
$nuHarta = $nuPentru(serialize(['a' => $zi(10)]), serialize($detaliiWp));
$nuCheie = $nuPentru(serialize([$zi(10)]), serialize([$zi(10) => $detaliu('0', 'single', '', '10:00', '', '') + ['seats' => '5']]));
$nuSfarsit = $nuPentru(serialize([$zi(12)]), serialize([$zi(12) => $detaliu('1', 'multi', $zi(11), '', '', '')]));
$nuZi = $nuPentru(serialize(['2026-13-01']), serialize([]));
$nuDublu = $nuPentru(serialize([$zi(10), $zi(10)]), serialize($detaliiWp));
$nuText = $nuPentru('o listă scrisă de mână', '');
$puneMeta(5001, '_available_dates', serialize($zileWp));
$puneMeta(5001, '_available_date_details', serialize($detaliiWp));
$prefixNu = 'produsul 5001: datele evenimentului au o formă necunoscută (';
$verifica('formele necunoscute ale datelor: NU, cu motivul (o hartă în loc de listă, o cheie în plus în detalii, sfârșitul înaintea începutului, o zi care nu e dată, '
    . 'o zi de două ori, un text neserializat)',
    str_contains($nuHarta, $prefixNu . '_available_dates trebuie să fie o listă') && str_contains($nuCheie, $prefixNu . 'detaliile zilei ' . $zi(10) . ' au alte chei')
    && str_contains($nuSfarsit, 'ziua de sfârșit nu e după ea') && str_contains($nuZi, 'nu e „Y-m-d”') && str_contains($nuDublu, 'apare de două ori')
    && str_contains($nuText, $prefixNu), json_encode([$nuHarta, $nuCheie, $nuSfarsit, $nuZi, $nuDublu, $nuText], JSON_UNESCAPED_UNICODE));

// Aplicarea, pe o bază nouă a site-ului (instalarea are migrarea 0079).
$root->exec('DROP DATABASE IF EXISTS `' . $bazaImport . '`');
$root->exec('CREATE DATABASE `' . $bazaImport . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$p = proc_open([$radacina . '/tools/dev/php.sh', 'scripts/install.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina,
    array_merge(getenv(), ['CMS_DEV_DB' => $bazaImport, 'CMS_DEV_LICENTA_DOSAR' => $lucru . '/licenta']));
$outI2 = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
fclose($pipe[1]);
fclose($pipe[2]);
$codI2 = proc_close($p);
$dbi = $conectare($bazaImport);
$dbi->exec("SET time_zone = '" . date('P') . "'");
$facut = ScriereWooCommerce::aplica($dbi, PlanWooCommerce::fa($deschide()));
Setari::reseteaza();
Date::reseteaza();
$idSite = (int) $dbi->query('SELECT id FROM products WHERE wc_id = 5001')->fetchColumn();
$importate = $dbi->query('SELECT data_inceput, data_sfarsit, ora_inceput, ora_sfarsit, toata_ziua, nota, ordine, activ, wc_cheie FROM produse_date WHERE product_id = '
    . $idSite . ' ORDER BY ordine')->fetchAll();
$catSite = (int) $dbi->query("SELECT c.id FROM product_categories c JOIN product_category_links l ON l.category_id = c.id WHERE l.product_id = " . $idSite . ' LIMIT 1')->fetchColumn();
$setareImport = Setari::toate($dbi);
$verifica('aplicarea: cele 3 date ale produsului (cheia WooCommerce = ziua, ordinea, orele, nota, toată ziua, mai multe zile), arătate; setarea: textele calendarului '
    . '(„Program”), categoria produsului cu id-ul ei WordPress (calendarul o scrie la fel)',
    $codI2 === 0 && $idSite > 0 && count($importate) === 3 && ($facut['date'] ?? null) === 3 && ($facut['date_noi'] ?? null) === 3
    && $importate[0] === ['data_inceput' => $zi(10), 'data_sfarsit' => null, 'ora_inceput' => '10:00:00', 'ora_sfarsit' => '12:00:00', 'toata_ziua' => 0,
        'nota' => 'Adu un caiet.', 'ordine' => 0, 'activ' => 1, 'wc_cheie' => $zi(10)]
    && $importate[1]['data_sfarsit'] === $zi(13) && $importate[1]['toata_ziua'] === 1 && $importate[1]['ora_inceput'] === null && $importate[2]['wc_cheie'] === $zi(-20)
    && $setareImport['texte']['eticheta_ora'] === 'Program' && $setareImport['texte']['lista_eticheta'] === 'Alege data atelierului'
    && $setareImport['etichete'] === Setari::IMPLICITE['etichete'] && $catSite > 0 && Setari::idCategorie($dbi, $catSite) === 9002,
    json_encode([$codI2, $facut, $importate, $setareImport], JSON_UNESCAPED_UNICODE) . ' ' . substr($outI2, -300));
// Reimportul: nicio dublură. Pe site: o dată ascunsă din panou și una adăugată în panou; în WooCommerce dispare o zi.
$facut2 = ScriereWooCommerce::aplica($dbi, PlanWooCommerce::fa($deschide()));
$dupaReimport = (int) $dbi->query('SELECT COUNT(*) FROM produse_date WHERE product_id = ' . $idSite)->fetchColumn();
$dbi->prepare('UPDATE produse_date SET activ = 0 WHERE product_id = ? AND wc_cheie = ?')->execute([$idSite, $zi(10)]);
Date::adauga($dbi, $idSite, Date::valori(['zi' => $zi(50), 'ora_inceput' => '11:00']));
$puneMeta(5001, '_available_dates', serialize([$zi(10), $zi(-20)]));
$puneMeta(5001, '_available_date_details', serialize([$zi(10) => $detaliiWp[$zi(10)], $zi(-20) => $detaliiWp[$zi(-20)]]));
$sumeWp = static function () use ($wp): array {
    $r = [];
    foreach ($wp->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $r[$t] = (string) $wp->query('CHECKSUM TABLE `' . $t . '`')->fetch()['Checksum'];
    }
    return $r;
};
$sumeInainte = $sumeWp();
$facut3 = ScriereWooCommerce::aplica($dbi, PlanWooCommerce::fa($deschide()));
$stari = [];
foreach ($dbi->query('SELECT wc_cheie, data_inceput, activ FROM produse_date WHERE product_id = ' . $idSite)->fetchAll() as $r) {
    $stari[(string) ($r['wc_cheie'] ?? 'panou:' . $r['data_inceput'])] = (int) $r['activ'];
}
ksort($stari);
$asteptatStari = [$zi(-20) => 1, $zi(10) => 0, $zi(12) => 0, 'panou:' . $zi(50) => 1];
ksort($asteptatStari);
$verifica('reimportul: aceleași 3 rânduri (nicio dublură, nimic nou); după ce în WooCommerce dispare o zi: ea e ascunsă (nu ștearsă), cea ascunsă din panou rămâne '
    . 'ascunsă, cea adăugată în panou rămâne; baza WordPress doar citită',
    ($facut2['date_noi'] ?? null) === 0 && ($facut2['date_ascunse'] ?? null) === 0 && $dupaReimport === 3 && ($facut3['date_ascunse'] ?? null) === 1
    && $stari === $asteptatStari && $sumeWp() === $sumeInainte, json_encode([$facut2, $facut3, $stari], JSON_UNESCAPED_UNICODE));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('Rezultat: ' . $trecute . ' verificări trecute, ' . $esuate . ' eșuate.');
exit($esuate === 0 ? 0 : 1);
