<?php

declare(strict_types=1);

/**
 * Poarta G-wc-cos: magazinul în forma WooCommerce, partea 1 (pista G; docs/MAGAZIN-WC.md, „G. Magazinul, partea 1”), pe date
 * INVENTATE („Pensiunea Probă”: produse, categorii și cupoane scrise aici; captura de probă din tools/dev/lib/captura-divi-proba.php,
 * cu modulele magazinului puse de test), fără nicio dată a unui client:
 *
 *  1. în proces, pe o bază nouă: setările `magazin_wc` (curățate), prețul în forma `wc_price`, titlul texturizat, coșul (adăugarea cu
 *     regulile și mesajele WooCommerce, stocul gestionat, cantitatea, eliminarea și „Anulezi?”, produsele scoase), cupoanele (tipurile,
 *     limitele, perioada, minimul, „doar singur”, excluderile), notificările, nonce-urile și jetonul, randatorii coșului (gol, plin,
 *     clasa `et_pb_wc_cart_empty`, dovada cu starea capturii și câmpurile volatile declarate), ai produsului (formularul, stocul
 *     epuizat, JSON-LD-ul cu oferta de acum) și ai listei (numărul, sortarea, clasele buclei, categoria), miniaturile, coșul plutitor;
 *  2. un server cu `magazin_wc` și o captură de probă importată (pagina coșului, o pagină de produs, lista magazinului): adăugarea
 *     fără JavaScript (302 la coș, notificarea o dată), coșul plin, cuponul, cantitățile, nonce-ul greșit, eliminarea cu „Anulezi?”,
 *     `?add-to-cart=` pe orice adresă, API-ul scripturilor (jetonul `X-WC-Jeton`, originea, acțiunile), coșul plutitor, sortarea
 *     listei, cererile de pe altă origine.
 *
 *   tools/dev/php.sh tools/dev/test-magazin-wc.php
 *
 * Baza (cms_magazin_wc), serverul (CMS_DEV_PORT+64) și dosarul $CMS_DEV_DIR/test-magazin-wc/ se șterg la final. Raport:
 * $CMS_DEV_DIR/test-magazin-wc-raport.txt; cod 0 doar dacă totul a trecut.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$lucru = $dosarDev . '/test-magazin-wc';
if (!str_ends_with($lucru, '/test-magazin-wc') || strlen($lucru) < 24) {
    fwrite(STDERR, "dosarul de lucru nu e cel așteptat\n");
    exit(2);
}
exec('rm -rf ' . escapeshellarg($lucru));
foreach (['site/storage', 'pachet/tema', 'licenta', 'public/wp-content/uploads/2026/01', 'sesiuni'] as $d) {
    @mkdir($lucru . '/' . $d, 0770, true);
}
// Docroot-ul procesului (miniaturile produselor): un dosar al testului, nu public/ al codului; runtime-ul compat (assets/) e al codului.
define('PLATFORMA_PUBLIC_DIR', $lucru . '/public');
symlink($radacina . '/public/assets', $lucru . '/public/assets');
// Cheia site-ului (nonce-urile, jetonul), ca a serverului de probă.
putenv('APP_KEY=cheie-de-proba-a-magazinului');
$_ENV['APP_KEY'] = 'cheie-de-proba-a-magazinului';
require_once $radacina . '/bootstrap.php';
require_once $radacina . '/tools/dev/lib/captura-divi-proba.php';

use App\Support\CadruCapturat;
use App\Support\CadruCapturat\ContextRegiune;
use App\Support\CadruCapturat\Regiuni;
use App\Support\ImportWordPress\Captura\DosarCapturi;
use App\Support\ImportWordPress\Captura\Normalizare;
use App\Support\ImportWordPress\Continut\Divi4;
use App\Support\ImportWordPress\Continut\Divi4Taiere;
use App\Support\ImportWordPress\PlanCapturat;
use App\Support\ImportWordPress\ScriereCapturata;
use App\Support\MagazinWc\Cos;
use App\Support\MagazinWc\Cupon;
use App\Support\MagazinWc\Jeton;
use App\Support\MagazinWc\Notificari;
use App\Support\MagazinWc\Plutitor;
use App\Support\MagazinWc\Pret;
use App\Support\MagazinWc\Produse;
use App\Support\MagazinWc\RandareCos;
use App\Support\MagazinWc\RandareProdus;
use App\Support\MagazinWc\Setari;

$fisierRaport = $dosarDev . '/test-magazin-wc-raport.txt';
@file_put_contents($fisierRaport, '');
$trecute = 0;
$esuate = 0;
// Direct în STDOUT, nu prin stratul de ieșire al PHP: sesiunea pornită mai jos, în proces, nu găsește antetele „trimise”.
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
$scrie('Test magazinul WooCommerce, partea 1: produsul, coșul, coșul plutitor, lista (G-wc-cos) — ' . date('Y-m-d H:i:s'));

// ---------------------------------------------------------------------------------------------------------------------
// Baza, serverul, cererile
// ---------------------------------------------------------------------------------------------------------------------
$socket = (string) (getenv('CMS_DEV_SOCK') ?: ini_get('pdo_mysql.default_socket'));
$utilizator = (string) (getenv('CMS_DEV_DB_USER') ?: 'root');
$parolaDb = (string) (getenv('CMS_DEV_DB_PAROLA') ?: '');
$root = new PDO('mysql:unix_socket=' . $socket . ';charset=utf8mb4', $utilizator, $parolaDb, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$baza = 'cms_magazin_wc';
$serverPornit = 0;
register_shutdown_function(static function () use (&$serverPornit, $root, $baza, $lucru): void {
    if ($serverPornit > 0) {
        // Doar procesele pornite aici (serverul și procesele lui de lucru), după PID.
        exec('pkill -TERM -P ' . (int) $serverPornit . ' 2>/dev/null; kill ' . (int) $serverPornit . ' 2>/dev/null');
        for ($i = 0; $i < 50 && trim((string) shell_exec('pgrep -P ' . (int) $serverPornit . ' 2>/dev/null')) !== ''; $i++) {
            usleep(100000);
        }
    }
    $GLOBALS['db'] = null;
    gc_collect_cycles();
    try {
        $root->exec('DROP DATABASE IF EXISTS `' . $baza . '`');
    } catch (Throwable) {
    }
    if (str_ends_with($lucru, '/test-magazin-wc')) {
        exec('rm -rf ' . escapeshellarg($lucru));
    }
});

/**
 * O cerere la serverul de probă, cu borcanul de cookie-uri al unui vizitator (`$borcan`, un nume; gol = fără cookie-uri).
 *
 * @param array<string, string>|string|null $corp
 * @return array{cod: int, antete: array<string, string>, corp: string}
 */
$cerere = static function (int $port, string $cale, string $metoda = 'GET', array|string|null $corp = null, array $antete = [], string $borcan = '') use ($lucru): array {
    $c = curl_init('http://127.0.0.1:' . $port . $cale);
    $primite = [];
    $optiuni = [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOPROXY => '*', CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60,
        CURLOPT_PATH_AS_IS => true, CURLOPT_HTTPHEADER => $antete, CURLOPT_CUSTOMREQUEST => $metoda,
        CURLOPT_HEADERFUNCTION => static function ($c, string $linie) use (&$primite): int {
            if (str_contains($linie, ':')) {
                [$n, $v] = explode(':', $linie, 2);
                $n = strtolower(trim($n));
                $primite[$n] = isset($primite[$n]) && $n === 'set-cookie' ? $primite[$n] . "\n" . trim($v) : trim($v);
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
$pornesteServer = static function (int $port, string $pachet, string $dosarSite) use ($radacina, $lucru, $dosarDev, $baza, $cerere, &$serverPornit): bool {
    $ini = [];
    foreach (['pdo_mysql.default_socket', 'error_reporting', 'display_errors', 'log_errors', 'error_log', 'memory_limit'] as $cheie) {
        $v = ini_get($cheie);
        if ($v !== false && $v !== '') {
            $ini[] = '-d ' . escapeshellarg($cheie . '=' . $v);
        }
    }
    $mediu = ['PHP_CLI_SERVER_WORKERS' => '2', 'DB_DATABASE' => $baza, 'SITE_DATE_DOSAR' => $pachet, 'LICENTA_DOSAR' => $lucru . '/licenta',
        'APP_URL' => 'http://127.0.0.1:' . $port, 'APP_KEY' => 'cheie-de-proba-a-magazinului', 'CMS_DEV_SITE_DIR' => $dosarSite,
        'CMS_DEV_PUBLIC_DIR' => $radacina . '/public'];
    $env = '';
    foreach ($mediu as $n => $v) {
        $env .= ' ' . $n . '=' . escapeshellarg($v);
    }
    $serverPornit = (int) trim((string) shell_exec('cd ' . escapeshellarg($radacina) . ' && env' . $env . ' nohup ' . escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $ini)
        . ' -S 127.0.0.1:' . $port . ' -t public tools/dev/lib/router-regiuni.php >> ' . escapeshellarg($dosarDev . '/server-magazin-wc-' . $port . '.log') . ' 2>&1 & echo $!'));
    for ($i = 0; $i < 60; $i++) {
        if ($cerere($port, '/health')['cod'] === 200) {
            return true;
        }
        usleep(200000);
    }
    return false;
};
/** Un câmp ascuns sau un atribut dintr-o pagină (primul). */
$extrage = static fn (string $html, string $re): string => preg_match($re, $html, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 1. În proces, pe o bază nouă: setările, prețul, coșul, cupoanele, randatorii');
$root->exec('DROP DATABASE IF EXISTS `' . $baza . '`');
$root->exec('CREATE DATABASE `' . $baza . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$p = proc_open([$radacina . '/tools/dev/php.sh', 'scripts/install.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina,
    array_merge(getenv(), ['CMS_DEV_DB' => $baza, 'CMS_DEV_LICENTA_DOSAR' => $lucru . '/licenta']));
$outI = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
fclose($pipe[1]);
fclose($pipe[2]);
$db = new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $baza . ';charset=utf8mb4', $utilizator, $parolaDb, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$verifica('scripts/install.php: baza cu produsele WooCommerce (wc_id) și cupoanele WooCommerce (wc_tip)', proc_close($p) === 0
    && (int) $db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND ((table_name = 'products' AND column_name = 'wc_id') "
        . "OR (table_name = 'coupons' AND column_name = 'wc_tip'))")->fetchColumn() === 2, $outI);

// Setările: cele implicite ale WooCommerce fără setare; cele ale site-ului din `magazin_wc`; un JSON scris greșit, curățat.
Setari::reseteaza();
$implicite = Setari::toate($db);
$pretImplicit = Pret::html($db, 1234.5);
$curatate = Setari::curata(['zecimale' => 9, 'sep_mii' => '<b>', 'sep_zecimale' => ',', 'pozitie' => 'sus', 'simbol' => '<script>', 'miniatura_latime' => 5,
    'miniatura_decupare' => 'oval', 'miniatura_raport' => ['x', -3], 'pagina_cos' => 'https://alt.example/cos/', 'pagina_magazin' => '/magazin-proba/',
    'pagina_checkout' => '/a/../b/', 'redirect_dupa_adaugare' => 1]);
$verifica('setările: implicitele WooCommerce fără `magazin_wc` (2 zecimale, simbolul la stânga); un JSON greșit e adus în forma lui (zecimale ≤ 4, separatori fără '
    . 'HTML, poziția din listă, adrese locale, miniatura ≥ 16 px, raportul ≥ 1)',
    $implicite === Setari::IMPLICITE && $pretImplicit === '<span class="woocommerce-Price-amount amount"><bdi><span class="woocommerce-Price-currencySymbol" translate="no" '
        . 'dir="auto">lei</span>1,234.50</bdi></span>'
    && $curatate['zecimale'] === 4 && $curatate['sep_mii'] === ',' && $curatate['sep_zecimale'] === ',' && $curatate['pozitie'] === 'left' && $curatate['simbol'] === 'lei'
    && $curatate['miniatura_latime'] === 16 && $curatate['miniatura_decupare'] === '1:1' && $curatate['miniatura_raport'] === [1, 1]
    && $curatate['pagina_cos'] === '/cos/' && $curatate['pagina_magazin'] === '/magazin-proba/' && $curatate['pagina_checkout'] === '/checkout/'
    && $curatate['redirect_dupa_adaugare'] === true, $pretImplicit . ' ' . json_encode($curatate));
$setariSite = ['zecimale' => 0, 'sep_zecimale' => ',', 'sep_mii' => '.', 'pozitie' => 'right_space', 'simbol' => 'lei', 'miniatura_latime' => 300,
    'miniatura_decupare' => '1:1', 'pagina_magazin' => '/magazin-proba/', 'pagina_cos' => '/cos/', 'pagina_checkout' => '/checkout/', 'redirect_dupa_adaugare' => true,
    'cupoane' => true];
$db->prepare("INSERT INTO settings (`key`, `value`) VALUES ('magazin_wc', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")
    ->execute([json_encode($setariSite)]);
Setari::reseteaza();
$pret1250 = Pret::html($db, 1250);
$verifica('prețul în forma wc_price a site-ului (0 zecimale, „.” la mii, simbolul la dreapta cu spațiu): 1.250&nbsp;lei; negativ cu „-” în bdi; simplu fără separatori',
    $pret1250 === '<span class="woocommerce-Price-amount amount"><bdi>1.250&nbsp;<span class="woocommerce-Price-currencySymbol" translate="no" dir="auto">lei</span></bdi></span>'
    && str_contains(Pret::html($db, -5), '<bdi>-5&nbsp;') && Pret::simplu($db, 1250.4) === '1250', $pret1250);
$verifica('titlul ca get_the_title (wptexturize): „ - ” → &#8211;, „&” → &#038;, apostroful dintre litere → &#8217;, „...” → &#8230;, HTML-ul scăpat',
    Pret::titlu("Ceai - verde & miere's ... <b>") === 'Ceai &#8211; verde &#038; miere&#8217;s &#8230; &lt;b&gt;', Pret::titlu("Ceai - verde & miere's ... <b>"));

// Produsele și categoriile inventate.
$db->exec("INSERT INTO product_categories (name, slug) VALUES ('Ceaiuri de probă', 'ceaiuri'), ('Căni de probă', 'cani')");
$cat = array_column($db->query('SELECT id, slug FROM product_categories')->fetchAll(), 'id', 'slug');
$adaugaProdus = static function (array $c) use ($db): int {
    $c += ['sku' => null, 'sale_price' => null, 'stock' => 0, 'out_of_stock' => 0, 'is_active' => 1, 'hidden_in_catalog' => 0, 'sort_position' => 0, 'image_url' => null,
        'wc_virtual' => 0, 'wc_descarcabil' => 0, 'created_at' => '2026-01-01 10:00:00'];
    $db->prepare('INSERT INTO products (name, slug, sku, price, sale_price, stock, out_of_stock, is_active, hidden_in_catalog, wc_id, sort_position, image_url, wc_virtual, '
        . 'wc_descarcabil, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$c['name'], $c['slug'], $c['sku'], $c['price'], $c['sale_price'], $c['stock'], $c['out_of_stock'], $c['is_active'], $c['hidden_in_catalog'], $c['wc_id'],
            $c['sort_position'], $c['image_url'], $c['wc_virtual'], $c['wc_descarcabil'], $c['created_at']]);
    return (int) $db->lastInsertId();
};
$idCeai = $adaugaProdus(['name' => 'Ceai de probă - verde', 'slug' => 'ceai-proba', 'sku' => 'CEAI-1', 'price' => 120, 'stock' => 3, 'wc_id' => 501, 'sort_position' => 2,
    'created_at' => '2026-01-03 10:00:00']);
$idCana = $adaugaProdus(['name' => 'Cană de probă', 'slug' => 'cana-proba', 'price' => 1250, 'sale_price' => 999, 'wc_id' => 502, 'sort_position' => 1,
    'created_at' => '2026-01-02 10:00:00']);
$idMiere = $adaugaProdus(['name' => 'Miere de probă', 'slug' => 'miere-proba', 'price' => 40, 'out_of_stock' => 1, 'wc_id' => 503, 'sort_position' => 3,
    'created_at' => '2026-01-04 10:00:00']);
$idInactiv = $adaugaProdus(['name' => 'Produs inactiv de probă', 'slug' => 'inactiv-proba', 'price' => 10, 'is_active' => 0, 'wc_id' => 504]);
$idAscuns = $adaugaProdus(['name' => 'Produs ascuns de probă', 'slug' => 'ascuns-proba', 'price' => 15, 'hidden_in_catalog' => 1, 'wc_id' => 505]);
$idFaraWc = $adaugaProdus(['name' => 'Produs al CMS-ului', 'slug' => 'produs-cms', 'price' => 20, 'wc_id' => null]);
$db->prepare('INSERT INTO product_category_links (product_id, category_id) VALUES (?, ?), (?, ?), (?, ?)')
    ->execute([$idCeai, $cat['ceaiuri'], $idCana, $cat['cani'], $idMiere, $cat['ceaiuri']]);
Produse::reseteaza();

// Coșul: regulile adăugării, ale cantității și ale eliminării.
$cos = Cos::din([]);
[$ok1, $cheieCeai] = Cos::adauga($db, $cos, 501, 2);
[$ok2, $cheieCeai2] = Cos::adauga($db, $cos, 501, 1);
[$okPeste, $mesajPeste] = Cos::adauga($db, $cos, 501, 1);
[$okEpuizat, $mesajEpuizat] = Cos::adauga($db, $cos, 503, 1);
[$okInactiv, $mesajInactiv] = Cos::adauga($db, $cos, 504, 1);
[$okLipsa, $mesajLipsa] = Cos::adauga($db, $cos, 999, 1);
[$okFaraWc, ] = Cos::adauga($db, $cos, 0, 1);
[$okZero, $mesajZero] = Cos::adauga($db, $cos, 502, 0);
[$okCana, $cheieCana] = Cos::adauga($db, $cos, 502, 1);
$verifica('coșul: aceeași cheie adună cantitatea (md5 al id-ului, ca WC_Cart::generate_cart_id); peste stocul gestionat, epuizat, inactiv, inexistent, cantitatea 0: '
    . 'refuzate cu mesajele WooCommerce; numărul bucăților',
    $ok1 && $ok2 && $cheieCeai === $cheieCeai2 && $cheieCeai === md5('501') && $cos['randuri'][$cheieCeai]['cant'] === 3
    && !$okPeste && $mesajPeste === 'Nu poți adăuga această cantitate în coș &mdash; avem 3 în stoc și ai deja 3 în coș.'
    && !$okEpuizat && $mesajEpuizat === 'Nu poți adăuga &bdquo;Miere de probă&rdquo; în coș pentru că produsul nu mai este în stoc.'
    && !$okInactiv && $mesajInactiv === 'Ne pare rău, acest produs nu poate fi cumpărat.' && !$okLipsa && !$okFaraWc
    && !$okZero && $mesajZero === 'Te rog alege o cantitate validă.' && $okCana && Cos::numar($cos) === 4,
    json_encode([$ok1, $ok2, $cheieCeai, $mesajPeste, $mesajEpuizat, $mesajInactiv, $mesajZero, Cos::numar($cos)], JSON_UNESCAPED_UNICODE));
[$okDate, $cheieDate] = Cos::adauga($db, $cos, 502, 1, [['Data aleasă', '12 martie 2026']]);
[$okCantPeste, $mesajCantPeste] = Cos::cantitate($db, $cos, $cheieCeai, 4);
[$okCant, ] = Cos::cantitate($db, $cos, $cheieCeai, 2);
[$okCantZero, ] = Cos::cantitate($db, $cos, $cheieDate, 0);
$dupaZero = isset($cos['randuri'][$cheieDate]) ? 'încă în coș' : (isset($cos['eliminate'][$cheieDate]) ? 'eliminat' : 'pierdut');
$restaurat = Cos::restaureaza($cos, $cheieDate);
$eliminat = Cos::elimina($cos, $cheieDate);
$verifica('coșul: datele rândului dau altă cheie (md5 cu amprenta datelor); cantitatea peste stoc refuzată, alta schimbată; 0 elimină rândul și îl ține pentru '
    . '„Anulezi?”; restaurarea îl pune la loc cu datele lui',
    $okDate && $cheieDate !== $cheieCana && $cheieDate === md5('502_' . md5((string) json_encode([['Data aleasă', '12 martie 2026']])))
    && !$okCantPeste && str_contains($mesajCantPeste, '(3 în stoc)') && $okCant && $cos['randuri'][$cheieCeai]['cant'] === 2
    && $okCantZero && $dupaZero === 'eliminat' && ($restaurat['date'] ?? null) === [['Data aleasă', '12 martie 2026']] && $eliminat !== null
    && !isset($cos['randuri'][$cheieDate]) && isset($cos['eliminate'][$cheieDate]),
    json_encode([$okDate, $mesajCantPeste, $dupaZero, $restaurat], JSON_UNESCAPED_UNICODE));
$cosSesiune = Cos::din(['wc_cos' => ['randuri' => [str_repeat('z', 32) => ['id' => 501, 'cant' => 1], md5('501') => ['id' => 501, 'cant' => 99999],
    md5('7') => ['id' => -1, 'cant' => 1], 'x' => 'y'], 'cupoane' => ['A', 3, ''], 'notificari' => [['tip' => 'success', 'html' => 'ok'], ['tip' => 'rau', 'html' => 'x']]]]);
$verifica('coșul citit din sesiune: doar cheile de 32 hexa cu id și cantitate pozitive, cantitatea plafonată, cupoanele șiruri, notificările de tipurile știute',
    array_keys($cosSesiune['randuri']) === [md5('501')] && $cosSesiune['randuri'][md5('501')]['cant'] === Cos::MAX_CANTITATE && $cosSesiune['cupoane'] === ['A']
    && $cosSesiune['notificari'] === [['tip' => 'success', 'html' => 'ok']], json_encode($cosSesiune));
$l = Cos::linii($db, $cos);
$liniiCos = $l['linii'];
$verifica('liniile: prețul plătit acum (reducerea cănii: 999 din 1250, „redus”), subtotalul rândului; în ordinea coșului',
    count($liniiCos) === 2 && $liniiCos[0]['cheie'] === $cheieCeai && $liniiCos[0]['subtotal'] === 240.0 && $liniiCos[1]['pret'] === 999.0 && $liniiCos[1]['redus'] === true
    && $liniiCos[0]['redus'] === false && $l['scoase'] === [], json_encode($l['linii']));
$cosScos = $cos;
$db->prepare('UPDATE products SET is_active = 0 WHERE id = ?')->execute([$idCana]);
Produse::reseteaza();
$lScos = Cos::linii($db, $cosScos);
$db->prepare('UPDATE products SET is_active = 1 WHERE id = ?')->execute([$idCana]);
Produse::reseteaza();
$verifica('un produs care nu se mai poate cumpăra iese din coș la citire, cu mesajul WooCommerce',
    count($lScos['linii']) === 1 && !isset($cosScos['randuri'][$cheieCana]) && $lScos['scoase'] === ['&bdquo;Cană de probă&rdquo; a fost scos din coș pentru că nu mai poate fi cumpărat.'],
    json_encode($lScos['scoase'], JSON_UNESCAPED_UNICODE));

$cosStoc = Cos::din([]);
Cos::adauga($db, $cosStoc, 501, 3);
$db->prepare('UPDATE products SET stock = 2 WHERE id = ?')->execute([$idCeai]);
Produse::reseteaza();
$lStoc = Cos::linii($db, $cosStoc);
$db->prepare('UPDATE products SET stock = 3 WHERE id = ?')->execute([$idCeai]);
Produse::reseteaza();
$verifica('stocul scăzut după adăugare: rândul rămâne, cu mesajul stocului la fiecare citire (ca check_cart_items)',
    count($lStoc['linii']) === 1 && $lStoc['scoase'] === [Cos::mesajStoc('Ceai de probă - verde', 2)], json_encode($lStoc['scoase'], JSON_UNESCAPED_UNICODE));

// Cupoanele: tipurile, limitele, mesajele.
$adaugaCupon = static function (array $c) use ($db): void {
    $c += ['type' => 'fixed', 'value' => 0, 'is_active' => 1, 'starts_at' => null, 'ends_at' => null, 'wc_tip' => null, 'wc_minim' => null, 'wc_maxim' => null,
        'max_uses_total' => null, 'wc_utilizari' => 0, 'wc_individual' => 0, 'wc_exclude_reduse' => 0, 'wc_limita_articole' => null, 'product_ids_json' => null,
        'wc_exclude_produse_json' => null, 'allowed_user_ids_json' => null, 'min_items_count' => 0];
    $db->prepare('INSERT INTO coupons (name, code, type, value, is_active, starts_at, ends_at, wc_tip, wc_minim, wc_maxim, max_uses_total, wc_utilizari, wc_individual, '
        . 'wc_exclude_reduse, wc_limita_articole, product_ids_json, wc_exclude_produse_json, allowed_user_ids_json, min_items_count) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$c['code'], $c['code'], $c['type'], $c['value'], $c['is_active'], $c['starts_at'], $c['ends_at'], $c['wc_tip'], $c['wc_minim'], $c['wc_maxim'],
            $c['max_uses_total'], $c['wc_utilizari'], $c['wc_individual'], $c['wc_exclude_reduse'], $c['wc_limita_articole'], $c['product_ids_json'],
            $c['wc_exclude_produse_json'], $c['allowed_user_ids_json'], $c['min_items_count']]);
};
$adaugaCupon(['code' => 'zece', 'type' => 'percent', 'value' => 10, 'wc_tip' => 'percent']);
$adaugaCupon(['code' => 'cosfix', 'value' => 50, 'wc_tip' => 'fixed_cart']);
$adaugaCupon(['code' => 'bucata', 'value' => 30, 'wc_tip' => 'fixed_product', 'wc_limita_articole' => 2]);
$adaugaCupon(['code' => 'expirat', 'type' => 'percent', 'value' => 5, 'wc_tip' => 'percent', 'ends_at' => '2020-01-01 00:00:00']);
$adaugaCupon(['code' => 'viitor', 'type' => 'percent', 'value' => 5, 'wc_tip' => 'percent', 'starts_at' => '2099-01-01 00:00:00']);
$adaugaCupon(['code' => 'minim', 'value' => 5, 'wc_tip' => 'fixed_cart', 'wc_minim' => 5000]);
$adaugaCupon(['code' => 'epuizat', 'value' => 5, 'wc_tip' => 'fixed_cart', 'max_uses_total' => 3, 'wc_utilizari' => 3]);
$adaugaCupon(['code' => 'singur', 'type' => 'percent', 'value' => 20, 'wc_tip' => 'percent', 'wc_individual' => 1]);
$adaugaCupon(['code' => 'farareduse', 'value' => 5, 'wc_tip' => 'fixed_cart', 'wc_exclude_reduse' => 1]);
$adaugaCupon(['code' => 'altcuiva', 'value' => 5, 'wc_tip' => 'fixed_cart', 'allowed_user_ids_json' => '[77]']);
$adaugaCupon(['code' => 'doarceai', 'type' => 'percent', 'value' => 50, 'wc_tip' => 'percent', 'product_ids_json' => json_encode([$idCeai])]);
$adaugaCupon(['code' => 'oprit', 'type' => 'percent', 'value' => 50, 'wc_tip' => 'percent', 'is_active' => 0]);
$cupon = static fn (string $cod): array => (array) Cupon::dupaCod($db, $cod);
$subtotal = round(array_sum(array_column($liniiCos, 'subtotal')), 2);
$reduceri = [];
foreach (['zece', 'cosfix', 'bucata', 'doarceai'] as $cod) {
    $reduceri[$cod] = Cupon::reducere($db, $cupon($cod), $liniiCos, $subtotal);
}
$mesaje = [];
foreach (['expirat', 'viitor', 'minim', 'epuizat', 'farareduse', 'altcuiva', 'oprit'] as $cod) {
    $mesaje[$cod] = Cupon::valideaza($db, $cupon($cod), $liniiCos, $subtotal, null);
}
$verifica('cupoanele: procentul din rânduri rotunjit în jos la zecimalele site-ului, ca WooCommerce (10% din 240 + 999 = 123,9 → 123), suma pe coș (50), suma pe '
    . 'bucată pentru cel mult 2 bucăți, cele mai scumpe întâi (30 + 30), doar produsele cuponului (50% din 240 = 120); dupaCod fără majuscule și accente',
    $subtotal === 1239.0 && $reduceri === ['zece' => 123.0, 'cosfix' => 50.0, 'bucata' => 60.0, 'doarceai' => 120.0] && ($cupon('ZECE')['code'] ?? '') === 'zece'
    && ($cupon('zécé')['code'] ?? '') === 'zece',
    json_encode([$subtotal, $reduceri]));
$verifica('cupoanele: mesajele WooCommerce: expirat, încă nevalabil, minimul cu prețul site-ului, limita atinsă, fără produsele reduse (coșul are cana redusă), '
    . 'inactiv = „nu există”; clienții permiși fără cont știut: la checkout (pista L)',
    $mesaje['expirat'] === 'Acest cupon a expirat.' && $mesaje['viitor'] === 'Acest cupon nu este încă valabil.'
    && $mesaje['minim'] === 'Cheltuiala minimă pentru acest cupon este ' . Pret::html($db, 5000) . '.'
    && $mesaje['epuizat'] === 'Limita de utilizare a cuponului a fost atinsă.' && $mesaje['farareduse'] === 'Ne pare rău, acest cupon nu este valabil pentru produsele reduse.'
    && $mesaje['altcuiva'] === null && Cupon::valideaza($db, $cupon('altcuiva'), $liniiCos, $subtotal, 5) === 'Ne pare rău, se pare că acest cupon nu este al tău.'
    && $mesaje['oprit'] === 'Cuponul &bdquo;oprit&rdquo; nu există!'
    && Cupon::mesajInexistent('<x>') === 'Cuponul &bdquo;&lt;x&gt;&rdquo; nu există!', json_encode($mesaje, JSON_UNESCAPED_UNICODE));
$cosCupoane = $cos;
$cosCupoane['cupoane'] = ['singur', 'zece'];
$tSingur = Cos::totaluri($db, $cosCupoane, $liniiCos);
$cosCupoane2 = $cos;
$cosCupoane2['cupoane'] = ['zece', 'cosfix', 'expirat', 'ZÉCE', 'zecé'];
$t2 = Cos::totaluri($db, $cosCupoane2, $liniiCos);
$cosCupoane3 = $cos;
$cosCupoane3['cupoane'] = ['expirat', 'singur'];
$t3 = Cos::totaluri($db, $cosCupoane3, $liniiCos);
$verifica('totalurile: un cupon „doar singur” aplicat întâi oprește celelalte (scos cu mesajul lui), iar după unul scos nu se oprește pe sine; două cupoane se adună; '
    . 'același cupon scris altfel (majuscule, accente) se aplică o dată; unul expirat iese din coș cu mesajul lui',
    count($tSingur['cupoane']) === 1 && $tSingur['cupoane'][0]['cod'] === 'singur' && $cosCupoane['cupoane'] === ['singur']
    && str_contains((string) ($tSingur['scoase'][0] ?? ''), 'a fost deja aplicat și nu poate fi folosit împreună cu alte cupoane')
    && $t2['subtotal'] === 1239.0 && $t2['reducere'] === 173.0 && $t2['total'] === 1066.0 && $cosCupoane2['cupoane'] === ['zece', 'cosfix']
    && $t2['scoase'] === ['Acest cupon a expirat.'] && $cosCupoane3['cupoane'] === ['singur'] && $t3['reducere'] === 247.0,
    json_encode([$tSingur, $t2, $t3], JSON_UNESCAPED_UNICODE));

// Notificările și nonce-urile.
$nGol = Notificari::html([]);
$nToate = Notificari::html([['tip' => 'success', 'html' => 'Gata.'], ['tip' => 'error', 'html' => 'Eroare.'], ['tip' => 'notice', 'html' => 'Info.']]);
$verifica('notificările ca wc_print_notices: wrapperul gol; erorile întâi (ul.woocommerce-error), apoi succesele (div.woocommerce-message), apoi informările',
    $nGol === '<div class="woocommerce-notices-wrapper"></div>'
    && $nToate === '<div class="woocommerce-notices-wrapper">' . "\n\t<ul class=\"woocommerce-error\" role=\"alert\">\n\t\t\t<li>\n\t\t\tEroare.\t\t</li>\n\t</ul>\n"
        . "\n\t<div class=\"woocommerce-message\" role=\"alert\">\n\t\tGata.\t</div>\n\n\t<div class=\"woocommerce-info\" role=\"status\">\n\t\tInfo.\t</div>\n</div>", $nToate);
$faraSesiune = [Jeton::wp('woocommerce-cart'), Jeton::api(), Jeton::verificaWp('woocommerce-cart', Jeton::wp('woocommerce-cart'))];
ini_set('session.save_path', $lucru . '/sesiuni');
ini_set('session.use_cookies', '0');
session_id('probamagazinwc0000000000000001');
session_start();
$nonce = Jeton::wp('woocommerce-cart');
$api = Jeton::api();
$cuSesiune = [preg_match('/^[a-f0-9]{10}$/', $nonce) === 1, Jeton::verificaWp('woocommerce-cart', $nonce), Jeton::verificaWp('alta-actiune', $nonce),
    Jeton::verificaWp('woocommerce-cart', $faraSesiune[0]), preg_match('/^[a-f0-9]{64}$/', $api) === 1, Jeton::verificaApi($api), Jeton::verificaApi(strrev($api)),
    Jeton::verificaApi(['x'])];
$_SESSION = [];
session_write_close();
$verifica('nonce-urile și jetonul: fără sesiune, un nonce fix și niciun jeton, nimic verificat; cu sesiune, nonce-ul acțiunii (10 hexa) trece doar pentru ea și pe '
    . 'sesiunea lui, jetonul API (64 hexa) doar întocmai',
    preg_match('/^[a-f0-9]{10}$/', $faraSesiune[0]) === 1 && $faraSesiune[1] === '' && $faraSesiune[2] === false
    && $cuSesiune === [true, true, false, false, true, true, false, false], json_encode([$faraSesiune, $cuSesiune]));

// Randatorii coșului, cu vederea pregătită (ca la o cerere) și cu starea capturii (ca la dovadă).
$norm = new Normalizare('https://pensiune-proba.example.test');
$ctxCos = static fn (string $id, string $capturat, ?array $stare = null, string $mod = 'interior'): ContextRegiune =>
    (new ContextRegiune($db, 'pagina:1', '/cos/', [], 'GET', $stare))->pentru($id, 0, Regiuni::cache($id), $mod, $mod === 'atribut' ? 'class' : null, $capturat);
$margini = "\n\t\t\t\t\t\n\t\t\t\t";
$t = Cos::totaluri($db, $cos, $liniiCos);
RandareCos::pregateste(['linii' => $liniiCos, 'totaluri' => $t, 'notificari' => [['tip' => 'success', 'html' => 'Coș actualizat.']], 'jeton' => 'abcdef0123']);
$rProduse = Regiuni::randeaza('wc:cos_produse', $ctxCos('wc:cos_produse', $margini));
$rTotaluri = Regiuni::randeaza('wc:cos_totaluri', $ctxCos('wc:cos_totaluri', $margini));
$rNotificari = Regiuni::randeaza('wc:cos_notificari', $ctxCos('wc:cos_notificari', $margini));
$claseProduse = 'et_pb_module et_pb_wc_cart_products woocommerce-cart woocommerce et_pb_wc_cart_empty et_pb_row_layout_default';
$claseTotaluri = 'et_pb_module et_pb_wc_cart_totals woocommerce-cart et_pb_wc_cart_empty et_pb_woo_custom_button_icon';
$rClasaPlin = Regiuni::randeaza('wc:cos_produse', $ctxCos('wc:cos_produse', $claseProduse, null, 'atribut'));
RandareCos::pregateste(['linii' => [], 'totaluri' => [], 'notificari' => [], 'jeton' => 'abcdef0123']);
$rGolNotificari = Regiuni::randeaza('wc:cos_notificari', $ctxCos('wc:cos_notificari', $margini));
$rGolProduse = Regiuni::randeaza('wc:cos_produse', $ctxCos('wc:cos_produse', $margini));
$rClasaGol = Regiuni::randeaza('wc:cos_produse', $ctxCos('wc:cos_produse', str_replace(' et_pb_wc_cart_empty', '', $claseProduse), null, 'atribut'));
$rClasaGolT = Regiuni::randeaza('wc:cos_totaluri', $ctxCos('wc:cos_totaluri', str_replace(' et_pb_wc_cart_empty', '', $claseTotaluri), null, 'atribut'));
RandareCos::pregateste(null);
$verifica('coșul plin: formularul cart.php (rândul cu „×” spre ?remove_item=<cheie>&_wpnonce=, poza substituentului, numele, prețul, cantitatea cu max = stocul, '
    . 'subtotalul, cuponul, nonce-ul formularului), datele rândului; totalurile; notificările; clasa fără et_pb_wc_cart_empty',
    str_starts_with($rProduse, "\n\t\t\t\t\t\n<form class=\"woocommerce-cart-form\" action=\"/cos/\" method=\"post\">") && str_ends_with($rProduse, "</div>\n\n\n\t\t\t\t")
    && str_contains($rProduse, 'href="/cos/?remove_item=' . $cheieCeai . '&#038;_wpnonce=abcdef0123" class="remove" aria-label="Înlătură Ceai de probă - verde din coș" '
        . 'data-product_id="501" data-product_sku="CEAI-1">&times;</a>')
    && str_contains($rProduse, 'src="/wp-content/uploads/woocommerce-placeholder-300x300.png" class="woocommerce-placeholder wp-post-image" alt="Substituent" />')
    && str_contains($rProduse, "max=\"3\"\n\t\t\tname=\"cart[" . $cheieCeai . "][qty]\"\n\t\t\tvalue=\"2\"") && str_contains($rProduse, "max=\"\"\n\t\t\tname=\"cart[" . $cheieCana . '][qty]"')
    && str_contains($rProduse, 'name="woocommerce-cart-nonce" value="abcdef0123"') && str_contains($rProduse, 'name="apply_coupon" value="Aplică cuponul"')
    && substr_count($rProduse, 'fetchpriority="high"') === 1 && substr_count($rProduse, 'loading="lazy"') === 1
    && str_contains($rTotaluri, '<td data-title="Sub-total">' . Pret::html($db, 1239) . '</td>') && str_contains($rTotaluri, '<strong>' . Pret::html($db, 1239) . '</strong>')
    && str_contains($rTotaluri, 'href="/checkout/" class="checkout-button button alt wc-forward"')
    && str_contains($rNotificari, "<div class=\"woocommerce-message\" role=\"alert\">\n\t\tCoș actualizat.\t</div>") && !str_contains($rNotificari, 'cart-empty')
    && $rClasaPlin === str_replace(' et_pb_wc_cart_empty', '', $claseProduse), $rProduse);
$verifica('coșul gol: mesajul cart-empty și „Înapoi la magazin” spre pagina magazinului, modulul produselor doar cu spațiile capturate; clasa et_pb_wc_cart_empty pusă '
    . 'unde o pune Divi (produse: înaintea lui et_pb_row_layout_*, totaluri: după woocommerce-cart)',
    $rGolNotificari === "\n\t\t\t\t\t" . '<div class="woocommerce-notices-wrapper"></div><div class="woocommerce-notices-wrapper wc-empty-cart-message">' . "\n\t"
        . '<div class="cart-empty woocommerce-info" role="status">' . "\n\t\tCoșul tău este în prezent gol.\t</div>\n</div>\t<p class=\"return-to-shop\">\n\t\t"
        . '<a class="button wc-backward" href="/magazin-proba/">' . "\n\t\t\tÎnapoi la magazin\t\t</a>\n\t</p>\n\n\t\t\t\t"
    && $rGolProduse === $margini && $rClasaGol === $claseProduse && $rClasaGolT === $claseTotaluri, json_encode([$rGolNotificari, $rGolProduse, $rClasaGol, $rClasaGolT]));
// Dovada: ieșirea cu starea capturii (rândurile din `cos`) e aceeași de la o randare la alta, după normalizările declarate (id-ul
// cantității, nonce-urile, cheia rândului); un preț schimbat nu mai trece.
$stareCos = ['cos' => [['id' => 501, 'cant' => 2], ['id' => 502, 'cant' => 1]], 'cupoane' => ['zece']];
$capturatCos = Regiuni::randeaza('wc:cos_produse', $ctxCos('wc:cos_produse', $margini, $stareCos));
$capturatTot = Regiuni::randeaza('wc:cos_totaluri', $ctxCos('wc:cos_totaluri', $margini, $stareCos));
$dovadaCos = Regiuni::dovada('wc:cos_produse', $capturatCos, $ctxCos('wc:cos_produse', $capturatCos, $stareCos), $norm);
$dovadaTot = Regiuni::dovada('wc:cos_totaluri', $capturatTot, $ctxCos('wc:cos_totaluri', $capturatTot, $stareCos), $norm);
$capturatAltNonce = str_replace('_wpnonce=' . Jeton::wp('woocommerce-cart'), '_wpnonce=0000000000', $capturatCos);
$dovadaAltNonce = Regiuni::dovada('wc:cos_produse', $capturatAltNonce, $ctxCos('wc:cos_produse', $capturatAltNonce, $stareCos), $norm);
$capturatAltPret = str_replace(Pret::html($db, 999), Pret::html($db, 998), $capturatCos);
$dovadaAltPret = Regiuni::dovada('wc:cos_produse', $capturatAltPret, $ctxCos('wc:cos_produse', $capturatAltPret, $stareCos), $norm);
$verifica('dovada coșului cu starea capturii (rândurile și cupoanele ei): aceiași octeți după normalizările declarate (id-ul cantității, nonce-urile); cuponul în totaluri '
    . '(„Cupon: zece”, -123 și [Înlătură]); un preț schimbat în captură = NU',
    $dovadaCos === null && $dovadaTot === null && $dovadaAltNonce === null && $capturatAltNonce !== $capturatCos && $dovadaAltPret !== null
    && str_contains($capturatTot, '<th>Cupon: zece</th>') && str_contains($capturatTot, '-' . Pret::html($db, 123) . ' <a href="/cos/?remove_coupon=zece" '
        . 'class="woocommerce-remove-coupon" data-coupon="zece">[Înlătură]</a>') && str_contains($capturatTot, '<tr class="cart-discount coupon-zece">'),
    json_encode([$dovadaCos, $dovadaTot, $dovadaAltNonce, $dovadaAltPret], JSON_UNESCAPED_UNICODE));

// Randatorii produsului și ai listei.
$ctxProdus = static fn (string $id, string $cale, string $capturat, ?array $stare = null, array $get = []): ContextRegiune =>
    (new ContextRegiune($db, 'produs:x', $cale, $get, 'GET', $stare))->pentru($id, 0, Regiuni::cache($id), 'interior', null, $capturat);
$formular = Regiuni::randeaza('wc:adauga_in_cos', $ctxProdus('wc:adauga_in_cos', '/product/ceai-proba/', $margini));
$formularText = Regiuni::randeaza('wc:adauga_in_cos', $ctxProdus('wc:adauga_in_cos', '/product/ceai-proba/', str_replace('Adaugă în coș</button>', 'Rezervă locul</button>', $formular)));
$formularCana = Regiuni::randeaza('wc:adauga_in_cos', $ctxProdus('wc:adauga_in_cos', '/product/cana-proba/', $margini));
$formularEpuizat = Regiuni::randeaza('wc:adauga_in_cos', $ctxProdus('wc:adauga_in_cos', '/product/miere-proba/', $margini));
$formularInactiv = Regiuni::randeaza('wc:adauga_in_cos', $ctxProdus('wc:adauga_in_cos', '/product/inactiv-proba/', $margini));
$dovadaFormular = Regiuni::dovada('wc:adauga_in_cos', $formularText, $ctxProdus('wc:adauga_in_cos', '/product/ceai-proba/', $formularText, []), $norm);
$verifica('formularul de adăugare în coș (simple.php): acțiunea = adresa produsului, cantitatea cu max = stocul gestionat (fără max la un stoc negestionat), butonul '
    . 'cu id-ul WooCommerce și textul capturat al site-ului; epuizat: „Stoc epuizat”; inactiv: nimic; dovada cu alt id al cantității trece',
    str_contains($formular, '<form class="cart" action="/product/ceai-proba/" method="post" enctype=\'multipart/form-data\'>')
    && str_contains($formular, "min=\"1\"\n\t\t\t\t\t\t\tmax=\"3\"\n") && !str_contains($formularCana, 'max=')
    && str_contains($formular, '<button type="submit" name="add-to-cart" value="501" class="single_add_to_cart_button button alt">Adaugă în coș</button>')
    && str_contains($formularText, '>Rezervă locul</button>') && str_contains($formularCana, 'value="502"')
    && $formularEpuizat === "\n\t\t\t\t\t\n<p class=\"stock out-of-stock\">Stoc epuizat</p>\n\n\t\t\t\t" && $formularInactiv === $margini && $dovadaFormular === null,
    $formular . ' | ' . $formularEpuizat . ' | ' . (string) $dovadaFormular);
$ldCapturat = Regiuni::jsonScript(['@context' => 'https://schema.org/', '@type' => 'Product', 'name' => 'Cană de probă <b>', 'url' => 'https://pensiune-proba.example.test/product/cana-proba/',
    'offers' => [['@type' => 'Offer', 'price' => '1250', 'priceValidUntil' => '2027-12-31', 'availability' => 'https://schema.org/OutOfStock',
        'priceSpecification' => [['@type' => 'UnitPriceSpecification', 'price' => '1250', 'priceCurrency' => 'RON', 'validThrough' => '2027-12-31']]]]]);
$ld = json_decode(Regiuni::randeaza('wc:jsonld_produs', $ctxProdus('wc:jsonld_produs', '/product/cana-proba/', $ldCapturat)), true);
$ldDovada = json_decode(Regiuni::randeaza('wc:jsonld_produs', $ctxProdus('wc:jsonld_produs', '/product/cana-proba/', $ldCapturat, [])), true);
$ldIesire = Regiuni::randeaza('wc:jsonld_produs', $ctxProdus('wc:jsonld_produs', '/product/cana-proba/', $ldCapturat));
$ldStrain = Regiuni::randeaza('wc:jsonld_produs', $ctxProdus('wc:jsonld_produs', '/product/cana-proba/', '{"@type":"Organization"}'));
$verifica('JSON-LD-ul produsului: oferta de acum (prețul redus 999, „InStock”), valabilitatea anul următor (la dovadă, cea capturată); restul capturat; fără „<” crud; '
    . 'altceva decât un Product rămâne cel capturat',
    ($ld['offers'][0]['price'] ?? '') === '999' && ($ld['offers'][0]['availability'] ?? '') === 'https://schema.org/InStock'
    && ($ld['offers'][0]['priceValidUntil'] ?? '') === (date('Y') + 1) . '-12-31' && ($ld['offers'][0]['priceSpecification'][0]['validThrough'] ?? '') === (date('Y') + 1) . '-12-31'
    && ($ld['offers'][0]['priceSpecification'][0]['price'] ?? '') === '999' && ($ldDovada['offers'][0]['priceValidUntil'] ?? '') === '2027-12-31'
    && ($ld['name'] ?? '') === 'Cană de probă <b>' && !str_contains($ldIesire, '<') && str_contains($ldIesire, '"url":"https://pensiune-proba.example.test/product/cana-proba/"')
    && $ldStrain === '{"@type":"Organization"}', $ldIesire);
// Miniaturile: fișierul decupat al WordPress dacă există, altfel poza întreagă; cu dimensiunile din fișier.
$png = static function (int $l, int $i): string {
    $ihdr = pack('NNCCCCC', $l, $i, 8, 2, 0, 0, 0);
    return "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . $ihdr . pack('N', crc32('IHDR' . $ihdr));
};
file_put_contents($lucru . '/public/wp-content/uploads/2026/01/ceai.png', $png(800, 600));
file_put_contents($lucru . '/public/wp-content/uploads/2026/01/ceai-300x300.png', $png(300, 300));
file_put_contents($lucru . '/public/wp-content/uploads/2026/01/cana.png', $png(500, 400));
$miniCeai = Produse::miniatura($db, ['image_url' => '/wp-content/uploads/2026/01/ceai.png']);
$miniCana = Produse::miniatura($db, ['image_url' => '/wp-content/uploads/2026/01/cana.png']);
$miniLipsa = [Produse::miniatura($db, ['image_url' => '/wp-content/uploads/2026/01/nimic.png']), Produse::miniatura($db, ['image_url' => '/../etc/passwd']),
    Produse::miniatura($db, ['image_url' => 'https://alt.example/x.png'])];
$verifica('miniaturile (woocommerce_thumbnail): <nume>-300x300 decupat dacă există, altfel poza întreagă, cu dimensiunile citite; o poză lipsă, o cale cu „..” sau '
    . 'străină: fără miniatură',
    $miniCeai === ['url' => '/wp-content/uploads/2026/01/ceai-300x300.png', 'latime' => 300, 'inaltime' => 300]
    && $miniCana === ['url' => '/wp-content/uploads/2026/01/cana.png', 'latime' => 500, 'inaltime' => 400] && $miniLipsa === [null, null, null],
    json_encode([$miniCeai, $miniCana, $miniLipsa]));
$listaCapturata = "\n\t\t\t\t<div class=\"woocommerce columns-3 \"><div class=\"woocommerce-notices-wrapper\"></div><p class=\"woocommerce-result-count\">vechi</p>\n"
    . "<ul class=\"products columns-3\">\n<li>vechi</li>\n</ul>\n</div>\t\t\t";
$lista = Regiuni::randeaza('wc:magazin_lista', $ctxProdus('wc:magazin_lista', '/magazin-proba/', $listaCapturata));
$listaPret = Regiuni::randeaza('wc:magazin_lista', $ctxProdus('wc:magazin_lista', '/magazin-proba/', $listaCapturata, null, ['orderby' => 'price-desc']));
$listaCategorie = Regiuni::randeaza('wc:magazin_lista', $ctxProdus('wc:magazin_lista', '/product-category/ceaiuri/', $listaCapturata));
$listaRea = Regiuni::randeaza('wc:magazin_lista', $ctxProdus('wc:magazin_lista', '/magazin-proba/', $listaCapturata, null, ['orderby' => '<x>']));
$ordine = static fn (string $html): array => preg_match_all('/<h2 class="woocommerce-loop-product__title">([^<]*)<\/h2>/', $html, $m) ? $m[1] : [];
$verifica('lista magazinului: doar produsele WooCommerce active și vizibile, în ordinea din meniu (sort_position), cu numărul rezultatelor și sortarea; ce e în jurul '
    . 'listei rămâne capturat; clasele buclei (first/last, instock/outofstock, product_cat-*, sale, purchasable), reducerea cu del/ins și textul ascuns',
    $ordine($lista) === ['Cană de probă', 'Ceai de probă &#8211; verde', 'Miere de probă'] && str_starts_with($lista, "\n\t\t\t\t<div class=\"woocommerce columns-3 \">")
    && str_ends_with($lista, "</ul>\n</div>\t\t\t") && str_contains($lista, "Afișez toate cele 3 rezultate</p>")
    && str_contains($lista, '<option value="menu_order"  selected=\'selected\'>Sortare implicită</option>')
    && str_contains($lista, '<li class="product type-product post-502 status-publish first instock product_cat-cani sale shipping-taxable purchasable product-type-simple">')
    && str_contains($lista, '<li class="product type-product post-503 status-publish last outofstock product_cat-ceaiuri shipping-taxable purchasable product-type-simple">')
    && str_contains($lista, '<span class="onsale">Reducere!</span>')
    && str_contains($lista, '<del aria-hidden="true">' . Pret::html($db, 1250) . '</del> <span class="screen-reader-text">Prețul inițial a fost: 1.250&nbsp;lei.</span>'
        . '<ins aria-hidden="true">' . Pret::html($db, 999) . '</ins><span class="screen-reader-text">Prețul curent este: 999&nbsp;lei.</span>')
    && !str_contains($lista, 'ascuns-proba') && !str_contains($lista, 'produs-cms') && !str_contains($lista, 'vechi'), $lista);
$verifica('lista: ?orderby=price-desc (prețul plătit acum: 999, 120, 40, opțiunea aleasă); arhiva unei categorii doar cu produsele ei; un orderby necunoscut = implicit',
    $ordine($listaPret) === ['Cană de probă', 'Ceai de probă &#8211; verde', 'Miere de probă'] && str_contains($listaPret, '<option value="price-desc"  selected=\'selected\'>')
    && $ordine($listaCategorie) === ['Ceai de probă &#8211; verde', 'Miere de probă'] && str_contains($listaCategorie, 'Afișez toate cele 2 rezultate')
    && str_contains($listaRea, '<option value="menu_order"  selected=\'selected\'>') && !str_contains($listaRea, '&lt;x&gt;'), $listaPret);
$db->prepare('UPDATE products SET image_url = ? WHERE id = ?')->execute(['/wp-content/uploads/2026/01/ceai.png', $idCeai]);
Produse::reseteaza();
$elementCeai = RandareProdus::elementLista($db, (array) Produse::dupaWc($db, 501), 1, 3);
$cosPlutitor = $cos;
$plutitor = Plutitor::date($db, $cosPlutitor);
$cosGol = Cos::din([]);
$plutitorGol = Plutitor::date($db, $cosGol);
$db->prepare('UPDATE products SET image_url = NULL WHERE id = ?')->execute([$idCeai]);
Produse::reseteaza();
$nbsp = "\u{00A0}";
$verifica('cu poză: has-post-thumbnail și miniatura decupată în listă (leneșă după primul produs); coșul plutitor ca date (scriptul construiește panoul): numărul, '
    . 'prețurile în părți (numărul cu spațiul fix, simbolul), un rând pe produs cu cheia, numele, adresa, miniatura, prețul și subtotalul, adresele coșului și ale '
    . 'checkout-ului, textele pluginului; gol: niciun rând',
    str_contains($elementCeai, 'has-post-thumbnail') && str_contains($elementCeai, '<img loading="lazy" decoding="async" width="300" height="300" '
        . 'src="/wp-content/uploads/2026/01/ceai-300x300.png" class="attachment-woocommerce_thumbnail size-woocommerce_thumbnail" alt="Ceai de probă - verde" />')
    && $plutitor['count'] === 3 && $plutitor['subtotal'] === ['inainte' => '1.239' . $nbsp, 'simbol' => 'lei', 'dupa' => ''] && $plutitor['total'] === $plutitor['subtotal']
    && count($plutitor['panou']['randuri']) === 2
    && $plutitor['panou']['randuri'][0] === ['cheie' => $cheieCeai, 'nume' => 'Ceai de probă - verde', 'adresa' => '/product/ceai-proba/',
        'imagine' => ['src' => '/wp-content/uploads/2026/01/ceai-300x300.png', 'latime' => 300, 'inaltime' => 300],
        'pret' => ['inainte' => '120' . $nbsp, 'simbol' => 'lei', 'dupa' => ''], 'subtotal' => ['inainte' => '240' . $nbsp, 'simbol' => 'lei', 'dupa' => '']]
    && $plutitor['panou']['randuri'][1]['imagine'] === null && $plutitor['panou']['cos'] === '/cos/' && $plutitor['panou']['checkout'] === '/checkout/'
    && $plutitor['panou']['texte'] === Plutitor::TEXTE && $plutitorGol['count'] === 0 && $plutitorGol['panou']['randuri'] === []
    && Plutitor::pret($db, -5) === ['inainte' => '-5' . $nbsp, 'simbol' => 'lei', 'dupa' => ''],
    $elementCeai . ' | ' . json_encode($plutitor, JSON_UNESCAPED_UNICODE));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 2. Serverul cu magazin_wc, pe o captură de probă importată');
$url = 'https://pensiune-proba.example.test';
$an = date('Y');
// Modulele Divi ale magazinului, cu interioarele date de randatori (ca pe un site capturat cu coșul gol): coșul, formularul produsului
// (cu textul butonului al site-ului), lista. Clasele și structura sunt ale Divi 4 și ale WooCommerce, textele scrise aici.
$cuPozaInterior = static fn (string $id, string $cale, string $capturat, ?array $stare): string => Regiuni::randeaza($id,
    (new ContextRegiune($db, 'x', $cale, [], 'GET', $stare))->pentru($id, 0, Regiuni::cache($id), 'interior', null, $capturat));
$stareGol = ['cos' => []];
$modulCos = static fn (string $clase, string $interior): string => '<div class="' . $clase . '">' . "\n\t\t\t\t" . '<div class="et_pb_module_inner">' . $interior . "</div>\n\t\t\t</div>\n";
$corpCos = $modulCos('et_pb_module et_pb_wc_cart_notice et_pb_wc_cart_notice_0 woocommerce et_pb_fields_layout_default et_pb_bg_layout_  et_pb_text_align_left',
        $cuPozaInterior('wc:cos_notificari', '/cos/', $margini, $stareGol))
    . $modulCos('et_pb_with_border et_pb_module et_pb_wc_cart_products et_pb_wc_cart_products_0 woocommerce-cart woocommerce et_pb_woo_custom_button_icon '
        . 'et_pb_wc_cart_empty et_pb_row_layout_default', $cuPozaInterior('wc:cos_produse', '/cos/', $margini, $stareGol))
    . $modulCos('et_pb_with_border et_pb_module et_pb_wc_cart_totals et_pb_wc_cart_totals_0 woocommerce-cart et_pb_wc_cart_empty et_pb_woo_custom_button_icon',
        $cuPozaInterior('wc:cos_totaluri', '/cos/', $margini, $stareGol));
$interiorFormular = str_replace('Adaugă în coș</button>', 'Rezervă locul</button>', $cuPozaInterior('wc:adauga_in_cos', '/product/ceai-proba/', $margini, []));
$corpProdus = '<h1 class="product_title entry-title">Ceai de probă &#8211; verde</h1>' . "\n"
    . $modulCos('et_pb_module et_pb_wc_add_to_cart et_pb_wc_add_to_cart_0 et_pb_bg_layout_light  et_pb_text_align_left', $interiorFormular);
$corpLista = '<div class="et_pb_module et_pb_shop et_pb_shop_0 ">' . $cuPozaInterior('wc:magazin_lista', '/magazin-proba/', $listaCapturata, []) . "</div>\n";
$pagini = [
    ['cale' => '/', 'titlu' => 'Acasă', 'id' => 301],
    ['cale' => '/cos/', 'titlu' => 'Coș', 'id' => 302, 'inCorp' => $corpCos],
    ['cale' => '/magazin-proba/', 'titlu' => 'Magazin', 'id' => 303, 'inCorp' => $corpLista],
];
$doarCaptura = [['cale' => '/product/ceai-proba/', 'titlu' => 'Ceai de probă - verde', 'id' => 304, 'inCorp' => $corpProdus]];
$reguli = [
    ['document' => '/cos/', 'selector' => 'div.et_pb_wc_cart_notice > div.et_pb_module_inner', 'regiune' => 'wc:cos_notificari'],
    ['document' => '/cos/', 'selector' => 'div.et_pb_wc_cart_products > div.et_pb_module_inner', 'regiune' => 'wc:cos_produse'],
    ['document' => '/cos/', 'selector' => 'div.et_pb_wc_cart_products', 'regiune' => 'wc:cos_produse', 'mod' => 'atribut', 'atribut' => 'class'],
    ['document' => '/cos/', 'selector' => 'div.et_pb_wc_cart_totals > div.et_pb_module_inner', 'regiune' => 'wc:cos_totaluri'],
    ['document' => '/cos/', 'selector' => 'div.et_pb_wc_cart_totals', 'regiune' => 'wc:cos_totaluri', 'mod' => 'atribut', 'atribut' => 'class'],
    ['document' => 'produs:*', 'selector' => 'div.et_pb_wc_add_to_cart > div.et_pb_module_inner', 'regiune' => 'wc:adauga_in_cos'],
    ['document' => '/magazin-proba/', 'selector' => 'div.et_pb_shop', 'regiune' => 'wc:magazin_lista'],
];
$optiuni = ['url' => $url, 'nonce' => 'eeee333333', 'ua' => 'windows', 'an' => $an, 'antet' => 31, 'subsol' => 32, 'corp404' => 33,
    'meniu' => [['/', 'Acasă'], ['/magazin-proba/', 'Magazin'], ['/cos/', 'Coș']], 'cale404' => '/x3-inexistent/'];
$dosarCaptura = $lucru . '/captura';
capturaDiviProba($dosarCaptura, array_merge($pagini, $doarCaptura), $optiuni);
$ix = json_decode((string) file_get_contents($dosarCaptura . '/index.json'), true);
foreach ($ix['adrese'] as $i => $a) {
    if ($a['cale'] === '/cos/' && $a['fel'] === 'pagina') {
        $ix['adrese'][$i]['stare'] = $stareGol;
    }
}
file_put_contents($dosarCaptura . '/index.json', json_encode($ix, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
sigileazaCapturaProba($dosarCaptura, $url);
$dosar = DosarCapturi::deschide($dosarCaptura);
$aruncate = [];
foreach ($dosar->toate() as $x) {
    $r = $dosar->raspuns($x['url']);
    foreach ($r !== null && str_contains($r->corp, '<!DOCTYPE html>') ? (new Divi4())->transforma($r->corp, $url, [])->necunoscute : [] as $n) {
        if ($n['fel'] !== 'noscript' || str_contains($n['inceput'], 'googletagmanager')) {
            $aruncate[$n['sha256']] = ['sha256' => $n['sha256'], 'motiv' => 'proba: ' . ($n['id'] ?? $n['inceput'])];
        }
    }
}
$reguliImport = ['continut' => 'capturat', 'dialect' => 'divi4', 'scripturi_aruncate' => array_values($aruncate), 'regiuni' => $reguli];
$pc = new PlanCapturat();
$taieri = [];
$paginiDoc = [];
foreach ($pagini as $pg) {
    $r = $dosar->dupaCale($pg['cale']);
    $rd = (new Divi4($dosar))->transforma((string) $r?->corp, $url, $reguliImport, $pg['cale']);
    $tt = Divi4Taiere::taie($rd, ['tip' => 'pagina', 'cale' => $pg['cale'], 'seo' => null, 'an' => ['modul' => 'et_pb_text_0_tb_footer', 'an' => $an],
        'regiuni' => PlanCapturat::regiuniDocument($reguliImport, 'pagina', $pg['cale']), 'stare' => $pc->stareCaptura($dosar, $pg['cale'])]);
    $pc->adaugaDocument('pagina:' . $pg['id'], 'pagina', $tt, ['titlu' => $pg['titlu'], 'wp_id' => $pg['id'], 'status' => 200, 'sha_captura' => (string) $r?->sha256(),
        'antete' => PlanCapturat::antete((array) $r?->antete, $url), 'valori_import' => ['cale' => $pg['cale']]]);
    $taieri[$pg['cale']] = $tt;
    $paginiDoc[$pg['cale']] = 'pagina:' . $pg['id'];
}
$pc->dinCaptura($dosar, $reguliImport, $paginiDoc, [], ['modul' => 'et_pb_text_0_tb_footer', 'an' => $an]);
$pc->grupeaza();
$db->beginTransaction();
$scris = [];
try {
    $paginiId = [];
    foreach ($pagini as $pg) {
        $db->prepare('INSERT INTO pages (title, slug, html_content, is_published) VALUES (?, ?, ?, 1)')->execute([$pg['titlu'], trim($pg['cale'], '/'), $taieri[$pg['cale']]->continut]);
        $paginiId['pagina:' . $pg['id']] = (int) $db->lastInsertId();
    }
    $scris = $pc->probleme === [] ? ScriereCapturata::scrie($db, $pc, $paginiId, CadruCapturat::scripturiRuntime('divi4@1')) : ['probleme' => $pc->probleme];
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    $scris = ['eroare' => $e->getMessage()];
}
$regiuniScrise = $db->query('SELECT document, regiune, n FROM regiuni_capturate ORDER BY document, regiune, n')->fetchAll();
$verifica('importul capturii de probă: niciun NU; dovada fiecărui randator al pistei G (coșul gol cu starea capturii, formularul produsului, lista) pe octeții capturați; '
    . '7 regiuni scrise (coșul: 5, produsul: 1, lista: 1)',
    $pc->probleme === [] && !isset($scris['eroare']) && count($regiuniScrise) === 7, json_encode([$pc->probleme, $scris, $regiuniScrise], JSON_UNESCAPED_UNICODE));

// Pachetul site-ului: cadrul capturat cu runtime-ul magazinului, `magazin_wc`, licența „ateliere”.
file_put_contents($lucru . '/pachet/tema/tema.json', json_encode(['cadru' => 'capturat', 'runtime' => 'divi4@1', 'runtime_seturi' => ['comportament', 'magazin_wc']]));
file_put_contents($lucru . '/pachet/redirecturi.json', '{"exacte": [], "prefixe": []}');
file_put_contents($lucru . '/pachet/seo.json', '{}');
file_put_contents($lucru . '/pachet/wp-compat.json', '{"slash_final": true, "majuscule": "200", "antete_404": "wordpress", "magazin_wc": true}');
exec('env CMS_DEV_LICENTA_DOSAR=' . escapeshellarg($lucru . '/licenta') . ' ' . escapeshellarg($radacina . '/tools/dev/php.sh') . ' '
    . escapeshellarg($radacina . '/tools/dev/licenta.php') . ' ateliere statistici=oprit 2>&1', $outL, $codL);
$port = (int) (getenv('CMS_DEV_PORT') ?: 8701) + 64;
$verifica('licența „ateliere” și serverul cu magazin_wc pornesc', $codL === 0 && $pornesteServer($port, $lucru . '/pachet', $lucru . '/site'), implode(' ', $outL));
$origine = 'http://127.0.0.1:' . $port;

$rProdus = $cerere($port, '/product/ceai-proba/');
$rProdusInexistent = $cerere($port, '/product/nu-exista/');
$rCosGol = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$verifica('GET /product/ceai-proba/: pagina capturată cu formularul de acum (max 3, butonul cu textul capturat); un produs fără document: 404; GET /cos/ fără coș: '
    . 'mesajul coșului gol, clasa et_pb_wc_cart_empty, no-store',
    $rProdus['cod'] === 200 && str_contains($rProdus['corp'], '<form class="cart" action="/product/ceai-proba/"') && str_contains($rProdus['corp'], '>Rezervă locul</button>')
    && preg_match('/max="3"/', $rProdus['corp']) === 1 && $rProdusInexistent['cod'] === 404
    && $rCosGol['cod'] === 200 && str_contains($rCosGol['corp'], 'Coșul tău este în prezent gol.') && str_contains($rCosGol['corp'], 'et_pb_wc_cart_empty et_pb_row_layout_default')
    && str_contains($rCosGol['antete']['cache-control'] ?? '', 'no-store'),
    json_encode([$rProdus['cod'], $rProdusInexistent['cod'], $rCosGol['cod'], $rCosGol['antete']['cache-control'] ?? null, substr($rCosGol['corp'], 0, 200)]));

// Adăugarea fără JavaScript (formularul form.cart), apoi coșul.
$rAdauga = $cerere($port, '/product/ceai-proba/', 'POST', ['add-to-cart' => '501', 'quantity' => '2'], [], 'ana');
$rCosPlin = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$rCosDinNou = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$cheieAna = md5('501');
$verifica('POST /product/ceai-proba/ (add-to-cart, quantity): 302 la /cos/ (redirect_dupa_adaugare), sesiunea pornită; coșul: rândul, cantitatea 2, notificarea '
    . '„2 × „Ceai…” au fost adăugate în coș.” cu „Continuă cumpărăturile” spre magazin, o singură dată; clasa fără et_pb_wc_cart_empty',
    $rAdauga['cod'] === 302 && ($rAdauga['antete']['location'] ?? '') === '/cos/' && str_contains((string) @file_get_contents($lucru . '/borcan-ana.txt'), "127.0.0.1\tFALSE\t/\t")
    && $rCosPlin['cod'] === 200 && str_contains($rCosPlin['corp'], 'name="cart[' . $cheieAna . '][qty]"') && preg_match('/name="cart\[' . $cheieAna . '\]\[qty\]"\s*value="2"/', $rCosPlin['corp']) === 1
    && str_contains($rCosPlin['corp'], '2 &times; &bdquo;Ceai de probă &#8211; verde&rdquo; au fost adăugate în coș. <a href="/magazin-proba/" class="button wc-forward">Continuă cumpărăturile</a>')
    && !str_contains($rCosPlin['corp'], 'Coșul tău este în prezent gol.') && str_contains($rCosPlin['corp'], 'woocommerce-cart woocommerce et_pb_woo_custom_button_icon et_pb_row_layout_default')
    && !str_contains($rCosDinNou['corp'], 'au fost adăugate în coș') && str_contains($rCosDinNou['corp'], 'name="cart[' . $cheieAna . '][qty]"'),
    substr($rCosPlin['corp'], (int) strpos($rCosPlin['corp'], 'woocommerce-notices-wrapper'), 500) . ' ' . json_encode([$rAdauga['cod'], $rAdauga['antete']['location'] ?? null, $rCosPlin['cod']]));
$cerere($port, '/product/ceai-proba/', 'POST', ['add-to-cart' => '501', 'quantity' => '1'], ['Referer: ' . $origine . '/product/ceai-proba/?x=1'], 'gina');
$rCosGina = $cerere($port, '/cos/', 'GET', null, [], 'gina');
$cerere($port, '/product/ceai-proba/', 'POST', ['add-to-cart' => '501', 'quantity' => '1'], ['Referer: https://alt.example/product/ceai-proba/'], 'gina');
$rCosGina2 = $cerere($port, '/cos/', 'GET', null, [], 'gina');
$verifica('„Continuă cumpărăturile” duce înapoi de unde a venit adăugarea (Referer-ul de pe site, fără gazdă); de pe altă gazdă, la pagina magazinului',
    str_contains($rCosGina['corp'], 'a fost adăugat în coș. <a href="/product/ceai-proba/?x=1" class="button wc-forward">Continuă cumpărăturile</a>')
    && str_contains($rCosGina2['corp'], 'a fost adăugat în coș. <a href="/magazin-proba/" class="button wc-forward">Continuă cumpărăturile</a>'),
    substr($rCosGina['corp'], (int) strpos($rCosGina['corp'], 'woocommerce-message'), 300));
$nonceAna = $extrage($rCosDinNou['corp'], '/name="woocommerce-cart-nonce" value="([a-f0-9]{10})"/');
$rCupon = $cerere($port, '/cos/', 'POST', ['coupon_code' => 'ZECE', 'apply_coupon' => 'Aplică cuponul', 'woocommerce-cart-nonce' => $nonceAna], [], 'ana');
$rCosCupon = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$rCuponRau = $cerere($port, '/cos/', 'POST', ['coupon_code' => 'nimic', 'apply_coupon' => 'Aplică cuponul', 'woocommerce-cart-nonce' => $nonceAna], [], 'ana');
$rCosCuponRau = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$cerere($port, '/cos/', 'POST', ['coupon_code' => 'zécé', 'apply_coupon' => 'Aplică cuponul', 'woocommerce-cart-nonce' => $nonceAna], [], 'ana');
$rCosCuponAccent = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$verifica('POST /cos/ „Aplică cuponul” (fără majuscule): 302 la coș, „Codul cuponului a fost aplicat cu succes.”, rândul cuponului (-24) în totaluri; un cod inexistent: '
    . 'eroarea WooCommerce; același cod cu accente: „deja aplicat”, o singură reducere',
    $rCupon['cod'] === 302 && ($rCupon['antete']['location'] ?? '') === '/cos/' && str_contains($rCosCupon['corp'], 'Codul cuponului a fost aplicat cu succes.')
    && str_contains($rCosCupon['corp'], '<th>Cupon: zece</th>') && str_contains($rCosCupon['corp'], '-' . Pret::html($db, 24))
    && str_contains($rCosCupon['corp'], '<strong>' . Pret::html($db, 216) . '</strong>')
    && str_contains($rCosCuponRau['corp'], "<ul class=\"woocommerce-error\" role=\"alert\">\n\t\t\t<li>\n\t\t\tCuponul &bdquo;nimic&rdquo; nu există!")
    && str_contains($rCosCuponAccent['corp'], 'Codul cuponului a fost deja aplicat!') && substr_count($rCosCuponAccent['corp'], '<th>Cupon: zece</th>') === 1
    && str_contains($rCosCuponAccent['corp'], '<strong>' . Pret::html($db, 216) . '</strong>'),
    $nonceAna . ' ' . json_encode([$rCupon['cod'], $rCupon['antete']['location'] ?? null]) . ' ' . substr($rCosCupon['corp'], (int) strpos($rCosCupon['corp'], 'cart_totals'), 600));
$rNonceRau = $cerere($port, '/cos/', 'POST', ['cart' => [$cheieAna => ['qty' => '1']], 'update_cart' => 'Actualizează coșul', 'woocommerce-cart-nonce' => '0000000000'], [], 'ana');
$rCosNonceRau = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$rPeste = $cerere($port, '/cos/', 'POST', ['cart' => [$cheieAna => ['qty' => '5']], 'update_cart' => 'Actualizează coșul', 'woocommerce-cart-nonce' => $nonceAna], [], 'ana');
$rCosPeste = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$rActualizat = $cerere($port, '/cos/', 'POST', ['cart' => [$cheieAna => ['qty' => '3']], 'update_cart' => 'Actualizează coșul', 'woocommerce-cart-nonce' => $nonceAna], [], 'ana');
$rCosActualizat = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$verifica('POST /cos/ „Actualizează coșul”: un nonce greșit nu schimbă nimic („Sesiunea ta a expirat”); peste stoc: eroarea stocului, cantitatea rămâne; 3: „Coș actualizat.”',
    $rNonceRau['cod'] === 302 && str_contains($rCosNonceRau['corp'], 'Sesiunea ta a expirat.') && preg_match('/\]\[qty\]"\s*value="2"/', $rCosNonceRau['corp']) === 1
    && $rPeste['cod'] === 302 && str_contains($rCosPeste['corp'], '(3 în stoc)') && preg_match('/\]\[qty\]"\s*value="2"/', $rCosPeste['corp']) === 1
    && $rActualizat['cod'] === 302 && str_contains($rCosActualizat['corp'], 'Coș actualizat.') && preg_match('/\]\[qty\]"\s*value="3"/', $rCosActualizat['corp']) === 1,
    json_encode([$rNonceRau['cod'], $rPeste['cod'], $rActualizat['cod']]));
$linkElimina = $extrage($rCosActualizat['corp'], '/href="(\/cos\/\?remove_item=[^"]+)"/');
$rElimina = $cerere($port, $linkElimina, 'GET', null, [], 'ana');
$rCosEliminat = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$linkAnulezi = $extrage($rCosEliminat['corp'], '/href="(\/cos\/\?undo_item=[^"]+)" class="restore-item"/');
$rAnulezi = $cerere($port, $linkAnulezi, 'GET', null, [], 'ana');
$rCosRestaurat = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$rEliminaFaraNonce = $cerere($port, '/cos/?remove_item=' . $cheieAna . '&_wpnonce=0000000000', 'GET', null, [], 'ana');
$rCosNeschimbat = $cerere($port, '/cos/', 'GET', null, [], 'ana');
$verifica('„×” (?remove_item=<cheie>&_wpnonce=): 302 la coș, „„Ceai…” a fost eliminat.” (numele produsului) cu „Anulezi?” (?undo_item=, adresa ca esc_url), coșul '
    . 'gol; „Anulezi?” îl pune la loc (cantitatea 3); fără nonce-ul bun nimic eliminat',
    str_starts_with($linkElimina, '/cos/?remove_item=' . $cheieAna . '&_wpnonce=') && $rElimina['cod'] === 302
    && str_contains($rCosEliminat['corp'], '&bdquo;Ceai de probă - verde&rdquo; a fost eliminat. <a href="/cos/?undo_item=' . $cheieAna . '&#038;_wpnonce=')
    && str_contains($rCosEliminat['corp'], 'Coșul tău este în prezent gol.')
    && $linkAnulezi !== '' && $rAnulezi['cod'] === 302 && preg_match('/\]\[qty\]"\s*value="3"/', $rCosRestaurat['corp']) === 1
    && $rEliminaFaraNonce['cod'] === 302 && preg_match('/\]\[qty\]"\s*value="3"/', $rCosNeschimbat['corp']) === 1,
    json_encode([$linkElimina, $rElimina['cod'], $linkAnulezi, $rAnulezi['cod']]));

// Adăugarea refuzată fără JavaScript: la coș, cu eroarea; un produs care nu mai e publicat: 404.
$rRefuz = $cerere($port, '/product/ceai-proba/', 'POST', ['add-to-cart' => '501', 'quantity' => '5'], [], 'ion');
$rCosIon = $cerere($port, '/cos/', 'GET', null, [], 'ion');
$db->prepare('UPDATE products SET is_active = 0 WHERE id = ?')->execute([$idCeai]);
$rInactiv = $cerere($port, '/product/ceai-proba/');
$rInactivPost = $cerere($port, '/product/ceai-proba/', 'POST', ['add-to-cart' => '501', 'quantity' => '1'], [], 'ion');
$db->prepare('UPDATE products SET is_active = 1 WHERE id = ?')->execute([$idCeai]);
$verifica('adăugarea refuzată fără JavaScript (peste stoc): 302 la coș, unde se arată eroarea; un produs inactiv: pagina lui 404 (și formularul)',
    $rRefuz['cod'] === 302 && ($rRefuz['antete']['location'] ?? '') === '/cos/' && str_contains($rCosIon['corp'], 'avem 3 în stoc și ai deja 0 în coș')
    && $rInactiv['cod'] === 404 && $rInactivPost['cod'] === 404, json_encode([$rRefuz['cod'], $rRefuz['antete']['location'] ?? null, $rInactiv['cod'], $rInactivPost['cod']]));

// ?add-to-cart= pe orice adresă.
$rDinAdresa = $cerere($port, '/magazin-proba/?add-to-cart=502', 'GET', null, [], 'bogdan');
$rDinAdresaEpuizat = $cerere($port, '/magazin-proba/?add-to-cart=503', 'GET', null, [], 'bogdan');
$rCosBogdan = $cerere($port, '/cos/', 'GET', null, [], 'bogdan');
$verifica('?add-to-cart=<id> pe orice adresă: 302 la coș cu antetele nocache; un produs epuizat: pagina cerută (200), eroarea arătată apoi în coș',
    $rDinAdresa['cod'] === 302 && ($rDinAdresa['antete']['location'] ?? '') === '/cos/' && str_contains($rDinAdresa['antete']['cache-control'] ?? '', 'no-store')
    && $rDinAdresaEpuizat['cod'] === 200 && str_contains($rDinAdresaEpuizat['corp'], 'woocommerce-loop-product__title')
    && str_contains($rCosBogdan['corp'], 'name="cart[' . md5('502') . '][qty]"') && str_contains($rCosBogdan['corp'], 'produsul nu mai este în stoc'),
    json_encode([$rDinAdresa['cod'], $rDinAdresa['antete']['location'] ?? null, $rDinAdresa['antete']['cache-control'] ?? null, $rDinAdresaEpuizat['cod']]));

// API-ul scripturilor (coșul plutitor).
$rJeton = $cerere($port, '/api/wc/jeton', 'GET', null, [], 'carmen');
$jeton = (string) (json_decode($rJeton['corp'], true)['data']['jeton'] ?? '');
$antete = ['X-WC-Jeton: ' . $jeton, 'Origin: ' . $origine];
$rApiAdauga = $cerere($port, '/api/wc/cos/adauga', 'POST', ['product_id' => '501', 'quantity' => '1'], $antete, 'carmen');
$jAdauga = json_decode($rApiAdauga['corp'], true);
$cheieCarmen = md5('501');
$rApiPeste = $cerere($port, '/api/wc/cos/adauga', 'POST', ['product_id' => '501', 'quantity' => '9'], $antete, 'carmen');
$rApiFaraJeton = $cerere($port, '/api/wc/cos/adauga', 'POST', ['product_id' => '501', 'quantity' => '1'], ['Origin: ' . $origine], 'carmen');
$rApiAltaOrigine = $cerere($port, '/api/wc/cos/adauga', 'POST', ['product_id' => '501', 'quantity' => '1'], ['X-WC-Jeton: ' . $jeton, 'Origin: https://alt.example'], 'carmen');
$cerere($port, '/api/wc/jeton', 'GET', null, [], 'dan');
$rApiAltaSesiune = $cerere($port, '/api/wc/cos/adauga', 'POST', ['product_id' => '501', 'quantity' => '1'], $antete, 'dan');
$rApiNecunoscut = $cerere($port, '/api/wc/cos/nimic', 'POST', [], $antete, 'carmen');
$verifica('POST /api/wc/cos/adauga cu X-WC-Jeton și originea site-ului: coșul plutitor (count, subtotal, panou); peste stoc: success false cu mesajul ca text; '
    . 'fără jeton, de pe altă origine sau cu jetonul altei sesiuni: 403; o acțiune necunoscută: 404',
    $rJeton['cod'] === 200 && preg_match('/^[a-f0-9]{64}$/', $jeton) === 1 && $rApiAdauga['cod'] === 200 && ($jAdauga['success'] ?? null) === true
    && ($jAdauga['data']['count'] ?? null) === 1 && ($jAdauga['data']['subtotal']['inainte'] ?? '') === '120' . $nbsp
    && ($jAdauga['data']['panou']['randuri'][0]['cheie'] ?? '') === $cheieCarmen
    && (json_decode($rApiPeste['corp'], true)['success'] ?? null) === false
    && (json_decode($rApiPeste['corp'], true)['data']['message'] ?? '') === 'Nu poți adăuga această cantitate în coș — avem 3 în stoc și ai deja 1 în coș.'
    && $rApiFaraJeton['cod'] === 403 && $rApiAltaOrigine['cod'] === 403 && $rApiAltaSesiune['cod'] === 403 && $rApiNecunoscut['cod'] === 404
    && str_contains($rApiAdauga['antete']['cache-control'] ?? '', 'no-store'),
    json_encode([$rJeton['cod'], $rApiAdauga['cod'], substr($rApiAdauga['corp'], 0, 200), $rApiPeste['corp'], $rApiFaraJeton['cod'], $rApiAltaOrigine['cod'],
        $rApiAltaSesiune['cod'], $rApiNecunoscut['cod']], JSON_UNESCAPED_UNICODE));
$rApiCant = $cerere($port, '/api/wc/cos/cantitate', 'POST', ['cart_item_key' => $cheieCarmen, 'quantity' => '2'], $antete, 'carmen');
$rApiSterge = $cerere($port, '/api/wc/cos/sterge', 'POST', ['cart_item_key' => $cheieCarmen], $antete, 'carmen');
$jSterge = json_decode($rApiSterge['corp'], true);
$rApiRestaureaza = $cerere($port, '/api/wc/cos/restaureaza', 'POST', ['cart_item_key' => $cheieCarmen], $antete, 'carmen');
$rApiCupon = $cerere($port, '/api/wc/cos/cupon', 'POST', ['coupon_code' => 'cosfix'], $antete, 'carmen');
$rApiCuponRau = $cerere($port, '/api/wc/cos/cupon', 'POST', ['coupon_code' => 'expirat'], $antete, 'carmen');
$rApiCuponSterge = $cerere($port, '/api/wc/cos/cupon-sterge', 'POST', ['coupon_code' => 'COSFIX'], $antete, 'carmen');
$rPlutitor = $cerere($port, '/api/wc/cos-plutitor', 'GET', null, [], 'carmen');
$rPlutitorStrain = $cerere($port, '/api/wc/cos-plutitor', 'GET', null, [], 'ema');
$jPlutitor = json_decode($rPlutitor['corp'], true);
$verifica('API: cantitatea (2), ștergerea (removed_item cu cheia și numele, pentru „revii?”), restaurarea, cuponul (totalul scade cu 50; unul expirat: mesajul), scoaterea '
    . 'cuponului; GET /api/wc/cos-plutitor: coșul sesiunii; fără sesiune: gol, fără cookie',
    (json_decode($rApiCant['corp'], true)['data']['count'] ?? null) === 2 && ($jSterge['data']['count'] ?? null) === 0
    && ($jSterge['data']['removed_item'] ?? null) === ['cart_item_key' => $cheieCarmen, 'product_name' => 'Ceai de probă - verde']
    && (json_decode($rApiRestaureaza['corp'], true)['data']['count'] ?? null) === 2
    && (json_decode($rApiCupon['corp'], true)['data']['total']['inainte'] ?? '') === '190' . $nbsp
    && (json_decode($rApiCupon['corp'], true)['data']['panou']['cupoane'][0]['cod'] ?? '') === 'cosfix'
    && (json_decode($rApiCuponRau['corp'], true)['data']['message'] ?? '') === 'Acest cupon a expirat.'
    && (json_decode($rApiCuponSterge['corp'], true)['data']['total']['inainte'] ?? '') === '240' . $nbsp
    && ($jPlutitor['data']['count'] ?? null) === 2 && $rPlutitorStrain['cod'] === 200 && (json_decode($rPlutitorStrain['corp'], true)['data']['count'] ?? null) === 0
    && !isset($rPlutitorStrain['antete']['set-cookie']),
    json_encode([$rApiCant['corp'], $jSterge, substr($rApiCupon['corp'], 0, 160), $rApiCuponRau['corp'], $rPlutitorStrain['antete']['set-cookie'] ?? null], JSON_UNESCAPED_UNICODE));

// Lista, sortarea; cererile de pe altă origine.
$rLista = $cerere($port, '/magazin-proba/?orderby=price');
$rAltaOrigineProdus = $cerere($port, '/product/ceai-proba/', 'POST', ['add-to-cart' => '501', 'quantity' => '1'], ['Origin: https://alt.example'], 'fane');
$rAltaOrigineCos = $cerere($port, '/cos/', 'POST', ['coupon_code' => 'zece', 'apply_coupon' => '1'], ['Origin: https://alt.example'], 'fane');
$rCosFane = $cerere($port, '/cos/', 'GET', null, [], 'fane');
$verifica('lista: ?orderby=price (40, 120, 999) cu opțiunea aleasă; un POST de pe altă origine (adăugarea, coșul): 404, nimic în coș',
    $rLista['cod'] === 200 && $ordine($rLista['corp']) === ['Miere de probă', 'Ceai de probă &#8211; verde', 'Cană de probă']
    && str_contains($rLista['corp'], '<option value="price"  selected=\'selected\'>') && $rAltaOrigineProdus['cod'] === 404 && $rAltaOrigineCos['cod'] === 404
    && str_contains($rCosFane['corp'], 'Coșul tău este în prezent gol.'),
    json_encode([$rLista['cod'], $ordine($rLista['corp']), $rAltaOrigineProdus['cod'], $rAltaOrigineCos['cod']], JSON_UNESCAPED_UNICODE));

$scrie('');
$scrie('Rezultat: ' . $trecute . ' verificări trecute, ' . $esuate . ' eșuate.');
exit($esuate === 0 ? 0 : 1);
