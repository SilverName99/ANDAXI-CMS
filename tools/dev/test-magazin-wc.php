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
 *     listei, cererile de pe altă origine;
 *  3. pista L, pe același server (pagina capturată a contului, cu regiunea wc:cont pe tot conținutul): finalizarea comenzii (coșul gol
 *     duce la coș; pagina nouă cu antetul și subsolul capturate, titlul și clasele corpului ei; erorile câmpurilor; jetonul; cuponul;
 *     plasarea cu cont nou: comanda în forma celor importate, rândurile, folosirea cuponului, contul, emailul cu linkul parolei, coșul
 *     golit; comanda gratuită plătită pe loc, cu stocul scăzut o singură dată), comanda primită (întreagă doar pentru sesiunea ei),
 *     plata unei comenzi (locul pistei H), contul: logarea cu parola WordPress (trecută pe bcrypt), cu numele de utilizator, contul
 *     nou, „Ai uitat parola?” cu linkul folosit o dată, panoul, comenzile, o comandă (a altui cont: 404), adresa, detaliile, parola,
 *     ieșirea (cu jeton; fără: confirmată), endpointurile necunoscute (404);
 *  4. pista H, pe același server, cu un Stripe fals (tools/dev/lib/stripe-fals.php, CMS_DEV_PORT+65, prin STRIPE_API_BASE): pagina
 *     plății cu formularul încorporat și CSP-ul lui, sesiunea (forma nouă `embedded_page`, cea veche la refuz; refolosită; gărzile),
 *     formularul montat într-un browser adevărat cu Stripe.js-ul fals (tools/dev/stripe-oc-browser.cjs, dacă există Playwright) și
 *     rezerva lui cu Stripe căzut, plata pe pagina Stripe fără JavaScript, întoarcerea plătită (o dată), sesiunea plătită fără
 *     întoarcere, webhook-ul semnat (și la adresa veche /?wc-api=wc_stripe): plata, suma greșită, un PaymentIntent vechi al
 *     WooCommerce cu id-ul WooCommerce în metadata, rambursările și disputa unei comenzi importate; rambursarea din panou (parțială,
 *     repetată cu aceeași cheie, peste rest, restul), ruta ei fără admin, cardurile salvate nefolosite (404).
 *
 *   tools/dev/php.sh tools/dev/test-magazin-wc.php
 *
 * Baza (cms_magazin_wc), serverele (CMS_DEV_PORT+64 și +65) și dosarul $CMS_DEV_DIR/test-magazin-wc/ se șterg la final. Raport:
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
use App\Support\MagazinWc\DupaPlata;
use App\Support\MagazinWc\RandareCont;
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
$scrie('Test magazinul WooCommerce: produsul, coșul, coșul plutitor, lista, finalizarea, contul, plata cu cardul (G-wc-cos) — ' . date('Y-m-d H:i:s'));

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
        'CMS_DEV_PUBLIC_DIR' => $radacina . '/public', 'CMS_DEV_MAIL_DIR' => $lucru . '/mail',
        // Pista H: Stripe-ul fals (CMS_DEV_PORT+65) și Stripe.js-ul fals al testelor (doar cu APP_ENV=local).
        'STRIPE_API_BASE' => 'http://127.0.0.1:' . ($port + 1), 'APP_ENV' => 'local', 'CMS_DEV_STRIPE_JS_FALS' => '1', 'NO_PROXY' => '*', 'no_proxy' => '*'];
    $ini[] = '-d ' . escapeshellarg('sendmail_path=' . $radacina . '/tools/dev/mail-capturat.sh');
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
    // Pagina contului (pista L): logarea WooCommerce capturată; tot conținutul devine pagina cerută, între antetul și subsolul capturate.
    ['cale' => '/my-account/', 'titlu' => 'Contul meu', 'id' => 305, 'inCorp' => '<div class="woocommerce"><form class="woocommerce-form-login"><p>Logarea capturată</p></form></div>',
        'claseBody' => 'page-template-default page page-id-305 et-tb-has-template et-tb-has-header et-tb-has-footer woocommerce-account woocommerce-page '
            . 'woocommerce-no-js et_pb_gutter windows et_divi_theme'],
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
    ['document' => '/my-account/', 'selector' => 'div.et-l--post > div.et_builder_inner_content', 'regiune' => 'wc:cont'],
    ['document' => '/my-account/', 'jeton' => 'clase_body'],
    ['document' => '/my-account/', 'selector' => 'head > title', 'jeton' => 'titlu'],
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
$verifica('importul capturii de probă: niciun NU; dovada fiecărui randator al pistei G (coșul gol cu starea capturii, formularul produsului, lista) și a cadrului '
    . 'contului (pista L) pe octeții capturați; 8 regiuni scrise (coșul: 5, produsul: 1, lista: 1, contul: 1)',
    $pc->probleme === [] && !isset($scris['eroare']) && count($regiuniScrise) === 8, json_encode([$pc->probleme, $scris, $regiuniScrise], JSON_UNESCAPED_UNICODE));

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
$portStripe = $port + 1;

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

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 3. Pista L: finalizarea comenzii, comanda primită, plata, contul (pagini noi în cadrul paginii capturate a contului)');
// Fusul orar al conexiunii ca al aplicației (Database::connection), ca momentele scrise de server să se compare la fel aici.
$db->exec("SET time_zone = '" . date('P') . "'");
$db->exec("INSERT INTO settings (`key`, `value`) VALUES ('store_name', 'Pensiunea Probă'), ('order_email_from_address', 'site@exemplu.ro'),
    ('email_delivery_method', 'smtp'), ('smtp_host', '') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
$adaugaCupon(['code' => 'gratis', 'type' => 'percent', 'value' => 100, 'wc_tip' => 'percent']);
$adaugaCupon(['code' => 'doarana', 'value' => 5, 'wc_tip' => 'fixed_cart']);
$db->exec("UPDATE coupons SET wc_emailuri_json = '[\"ana@exemplu.ro\"]' WHERE code = 'doarana'");
$mailuri = static function () use ($lucru): array {
    $r = [];
    foreach (glob($lucru . '/mail/*.eml') ?: [] as $f) {
        // Antetele, apoi corpul (base64 sau quoted-printable, după antet).
        $parti = preg_split('/\r?\n\r?\n/', (string) file_get_contents($f), 2) ?: [''];
        $corp = (string) ($parti[1] ?? '');
        $r[] = $parti[0] . "\n\n" . (preg_match('/^Content-Transfer-Encoding:\s*base64/mi', $parti[0]) === 1 ? (string) base64_decode($corp)
            : (preg_match('/^Content-Transfer-Encoding:\s*quoted-printable/mi', $parti[0]) === 1 ? quoted_printable_decode($corp) : $corp));
    }
    return $r;
};
$jetonDin = static fn (string $html): string => preg_match('/name="_jeton" value="([a-f0-9]{10})"/', $html, $m) === 1 ? $m[1] : '';
$postare = static fn (string $cale, array $date, string $borcan) => $cerere($port, $cale, 'POST', $date, ['Origin: ' . $origine], $borcan);
$facturare = ['billing_first_name' => 'Ioana', 'billing_last_name' => 'Probescu', 'billing_company' => '', 'billing_country' => 'RO', 'billing_address_1' => 'Strada Probei 1',
    'billing_address_2' => '', 'billing_city' => 'Cluj-Napoca', 'billing_state' => 'CJ', 'billing_postcode' => '400001', 'billing_phone' => '0700 000 001',
    'billing_email' => 'ioana@exemplu.ro', 'order_comments' => 'Notă de probă', 'terms' => '1'];

// Coșul gol: la coș. Cu un produs: pagina nouă, în cadrul contului.
$rGol = $cerere($port, '/checkout/', 'GET', null, [], 'ioana');
$cerere($port, '/product/ceai-proba/', 'POST', ['add-to-cart' => '501', 'quantity' => '1'], [], 'ioana');
$rCk = $cerere($port, '/checkout/', 'GET', null, [], 'ioana');
$jetonCk = $jetonDin($rCk['corp']);
$verifica('GET /checkout/: coșul gol duce la coș; cu un produs, pagina nouă (forma CMS-ului) în cadrul paginii capturate a contului: antetul și subsolul capturate, '
    . 'conținutul capturat înlocuit, titlul „Finalizare comandă – <site>”, clasele corpului (woocommerce-checkout în locul lui woocommerce-account), câmpurile, '
    . 'produsul, totalul, no-store',
    $rGol['cod'] === 302 && ($rGol['antete']['location'] ?? '') === '/cos/' && $rCk['cod'] === 200 && str_contains($rCk['corp'], '<footer class="et-l et-l--footer">')
    && str_contains($rCk['corp'], 'et-l--header') && !str_contains($rCk['corp'], 'Logarea capturată') && str_contains($rCk['corp'], '<div class="ax-wc">')
    && str_contains($rCk['corp'], '<title>Finalizare comandă – ' . WP_PROBA_SITE . '</title>')
    && preg_match('/<body class="[^"]*woocommerce-checkout woocommerce-page[^"]*"/', $rCk['corp']) === 1 && !str_contains($rCk['corp'], ' woocommerce-account ')
    && str_contains($rCk['corp'], 'name="billing_first_name"') && str_contains($rCk['corp'], '<option value="CJ">Cluj</option>')
    && str_contains($rCk['corp'], '<option value="RO" selected>') && str_contains($rCk['corp'], 'data-ax-judet-lista>')
    && str_contains($rCk['corp'], 'Ceai de probă - verde') && str_contains($rCk['corp'], 'Plasează comanda și plătește') && $jetonCk !== ''
    && str_contains($rCk['antete']['cache-control'] ?? '', 'no-store'),
    json_encode([$rGol['cod'], $rGol['antete']['location'] ?? null, $rCk['cod'], substr($rCk['corp'], 0, 300), $rCk['antete']['cache-control'] ?? null], JSON_UNESCAPED_UNICODE));

// Erorile: câmpurile lipsă și acordul nebifat; valorile rămân. Jetonul greșit: nimic plasat.
$rLipsa = $postare('/api/wc/checkout', ['actiune' => 'comanda', '_jeton' => $jetonCk, 'billing_first_name' => 'Ioana', 'billing_email' => 'nu-e-adresa'], 'ioana');
$rCkErori = $cerere($port, '/checkout/', 'GET', null, [], 'ioana');
$rJetonRau = $postare('/api/wc/checkout', ['actiune' => 'comanda', '_jeton' => 'abcdef0123'] + $facturare, 'ioana');
$rCkJeton = $cerere($port, '/checkout/', 'GET', null, [], 'ioana');
$comenziInainte = (int) $db->query('SELECT COUNT(*) FROM orders')->fetchColumn();
$verifica('POST /api/wc/checkout cu câmpuri lipsă: înapoi la finalizare, cu mesajul, erorile câmpurilor și valorile trimise (prenumele rămâne); jetonul greșit: '
    . '„Sesiunea ta a expirat”, nicio comandă',
    $rLipsa['cod'] === 302 && ($rLipsa['antete']['location'] ?? '') === '/checkout/' && str_contains($rCkErori['corp'], 'Verifică datele marcate mai jos.')
    && str_contains($rCkErori['corp'], 'Numele este obligatoriu.') && str_contains($rCkErori['corp'], 'Adresa de email nu este validă.')
    && str_contains($rCkErori['corp'], 'name="billing_first_name" value="Ioana"') && str_contains($rCkErori['corp'], 'ax-wc__camp--eroare')
    && $rJetonRau['cod'] === 302 && str_contains($rCkJeton['corp'], 'Sesiunea ta a expirat') && $comenziInainte === 0,
    json_encode([$rLipsa['cod'], $rLipsa['antete']['location'] ?? null, $rJetonRau['cod'], $comenziInainte]));

// Cuponul din finalizare; unul doar pentru o altă adresă: refuzat la plasare.
$jetonCk = $jetonDin($rCkJeton['corp']);
$postare('/api/wc/checkout', ['actiune' => 'cupon', '_jeton' => $jetonCk, 'coupon_code' => 'DOARANA'], 'ioana');
$rCkCupon = $cerere($port, '/checkout/', 'GET', null, [], 'ioana');
$rRefuzCupon = $postare('/api/wc/checkout', ['actiune' => 'comanda', '_jeton' => $jetonDin($rCkCupon['corp'])] + $facturare, 'ioana');
$rCkRefuz = $cerere($port, '/checkout/', 'GET', null, [], 'ioana');
$verifica('cuponul aplicat din finalizare (rândul lui în total); la plasare, un cupon doar pentru altă adresă: refuzat cu mesajul, scos, nicio comandă',
    str_contains($rCkCupon['corp'], 'Cuponul a fost aplicat.') && str_contains($rCkCupon['corp'], 'Cupon DOARANA')
    && str_contains($rCkRefuz['corp'], 'nu este valabil pentru adresa ta de email') && !str_contains($rCkRefuz['corp'], 'Cupon DOARANA')
    && (int) $db->query('SELECT COUNT(*) FROM orders')->fetchColumn() === 0 && $rRefuzCupon['cod'] === 302,
    json_encode([substr(strip_tags($rCkRefuz['corp']), 0, 0)]));

// Plasarea cu cont nou (de plătit: la plata comenzii).
$mailuriInainte = count($mailuri());
$rPlaseaza = $postare('/api/wc/checkout', ['actiune' => 'comanda', '_jeton' => $jetonDin($rCkRefuz['corp']), 'createaccount' => '1'] + $facturare, 'ioana');
$c1 = $db->query("SELECT * FROM orders ORDER BY id DESC LIMIT 1")->fetch();
$linii1 = $c1 ? $db->query('SELECT * FROM order_items WHERE order_id = ' . (int) $c1['id'])->fetchAll() : [];
$cont1 = $db->query("SELECT * FROM users WHERE email = 'ioana@exemplu.ro'")->fetch();
$emailNou = array_slice($mailuri(), $mailuriInainte);
$linkParola = '';
foreach ($emailNou as $m) {
    if (preg_match('#(/my-account/lost-password/\?key=[a-f0-9]{48}&(?:amp;)?id=\d+)#', $m, $mm) === 1) {
        $linkParola = str_replace('&amp;', '&', $mm[1]);
    }
}
$rCosDupa = $cerere($port, '/api/wc/cos-plutitor', 'GET', null, [], 'ioana');
$verifica('plasarea cu cont nou: 302 la plata comenzii (/checkout/order-pay/<n>/?pay_for_order=true&key=wc_order_…); comanda în forma celor importate (în așteptarea '
    . 'plății, stripe, wc-pending, facturarea, județul ca nume, notele, termenii), rândul, contul nou legat de comandă, adresa lui de facturare, emailul cu linkul '
    . 'de setare a parolei, coșul golit',
    $rPlaseaza['cod'] === 302 && $c1 && str_starts_with($rPlaseaza['antete']['location'] ?? '', '/checkout/order-pay/' . $c1['order_number'] . '/?pay_for_order=true&key=wc_order_')
    && $c1['status'] === 'pending_payment' && $c1['payment_status'] === 'unpaid' && $c1['payment_method'] === 'stripe' && $c1['wc_status'] === 'wc-pending'
    && (float) $c1['total'] === 120.0 && $c1['billing_county'] === 'Cluj' && $c1['billing_city'] === 'Cluj-Napoca' && $c1['notes'] === 'Notă de probă'
    && $c1['terms_accepted_at'] !== null && preg_match('/^wc_order_[A-Za-z0-9]{13}$/', (string) $c1['wc_order_key']) === 1
    && count($linii1) === 1 && (int) $linii1[0]['quantity'] === 1 && (float) $linii1[0]['line_total'] === 120.0
    && $cont1 && (int) $c1['user_id'] === (int) $cont1['id'] && $cont1['first_name'] === 'Ioana'
    && (int) $db->query('SELECT COUNT(*) FROM user_addresses WHERE user_id = ' . (int) $cont1['id'] . " AND label = 'Facturare' AND county = 'Cluj'")->fetchColumn() === 1
    && $linkParola !== '' && (json_decode($rCosDupa['corp'], true)['data']['count'] ?? null) === 0,
    json_encode([$rPlaseaza['cod'], $rPlaseaza['antete']['location'] ?? null, $c1 ? array_intersect_key($c1, array_flip(['status', 'payment_method', 'wc_status', 'total',
        'billing_county', 'user_id'])) : null, count($linii1), count($emailNou), $linkParola], JSON_UNESCAPED_UNICODE));

// Plata comenzii și comanda primită: întregi pentru sesiunea ei, fără date personale pentru alta; cheia greșită: 404.
$plataCale = (string) ($rPlaseaza['antete']['location'] ?? '');
$rPlata = $cerere($port, $plataCale, 'GET', null, [], 'ioana');
$cheie1 = (string) ($c1['wc_order_key'] ?? '');
$primitaCale = '/checkout/order-received/' . ($c1['order_number'] ?? '') . '/?key=' . $cheie1;
$rPrimita = $cerere($port, $primitaCale, 'GET', null, [], 'ioana');
$rPrimitaStrain = $cerere($port, $primitaCale, 'GET', null, [], 'strain');
$rPrimitaRea = $cerere($port, '/checkout/order-received/' . ($c1['order_number'] ?? '') . '/?key=wc_order_GRESITgresit1', 'GET', null, [], 'ioana');
$verifica('plata comenzii: rezumatul și locul plății (pista H: „Plata online nu este disponibilă momentan”); comanda primită: întreagă pentru sesiunea ei (emailul, '
    . 'produsul, adresa), fără emailul ei în alt browser; o cheie greșită: 404',
    $rPlata['cod'] === 200 && str_contains($rPlata['corp'], 'Plata comenzii ' . $c1['order_number']) && str_contains($rPlata['corp'], 'Plata online nu este disponibilă momentan')
    && preg_match('/<body class="[^"]*woocommerce-order-pay[^"]*"/', $rPlata['corp']) === 1
    && $rPrimita['cod'] === 200 && str_contains($rPrimita['corp'], 'ioana@exemplu.ro') && str_contains($rPrimita['corp'], 'Strada Probei 1')
    && str_contains($rPrimita['corp'], 'Plătește comanda') && preg_match('/<body class="[^"]*woocommerce-order-received[^"]*"/', $rPrimita['corp']) === 1
    && $rPrimitaStrain['cod'] === 200 && !str_contains($rPrimitaStrain['corp'], 'ioana@exemplu.ro') && str_contains($rPrimitaStrain['corp'], 'În așteptarea plății')
    && $rPrimitaRea['cod'] === 404,
    json_encode([$rPlata['cod'], $rPrimita['cod'], $rPrimitaStrain['cod'], $rPrimitaRea['cod']]));

// Comanda gratuită (cupon de 100%): plătită pe loc, stocul scăzut o singură dată (și la o a doua chemare a lui DupaPlata).
$stocInainte = (int) $db->query('SELECT stock FROM products WHERE wc_id = 501')->fetchColumn();
$cerere($port, '/product/ceai-proba/', 'POST', ['add-to-cart' => '501', 'quantity' => '1'], [], 'ioana');
$rCk2 = $cerere($port, '/checkout/', 'GET', null, [], 'ioana');
$postare('/api/wc/checkout', ['actiune' => 'cupon', '_jeton' => $jetonDin($rCk2['corp']), 'coupon_code' => 'gratis'], 'ioana');
$rCk3 = $cerere($port, '/checkout/', 'GET', null, [], 'ioana');
$rGratuita = $postare('/api/wc/checkout', ['actiune' => 'comanda', '_jeton' => $jetonDin($rCk3['corp'])] + $facturare, 'ioana');
$c2 = $db->query("SELECT * FROM orders ORDER BY id DESC LIMIT 1")->fetch();
DupaPlata::ruleaza($db, (int) $c2['id'], 'proba');
$stocDupa = (int) $db->query('SELECT stock FROM products WHERE wc_id = 501')->fetchColumn();
$noteStoc = (int) $db->query('SELECT COUNT(*) FROM order_notes WHERE order_id = ' . (int) $c2['id'] . " AND autor = 'sistem:stoc'")->fetchColumn();
$folosiri = (int) $db->query('SELECT COUNT(*) FROM cupoane_folosiri WHERE order_id = ' . (int) $c2['id'])->fetchColumn();
$verifica('comanda gratuită (cupon de 100%): direct la comanda primită, plătită (processing, fără plată, wc-processing), cu contul logat după cel nou (legată de el); '
    . 'stocul scăzut o singură dată (nota sistem:stoc o dată, și după o a doua chemare); folosirea cuponului scrisă',
    $rGratuita['cod'] === 302 && str_starts_with($rGratuita['antete']['location'] ?? '', '/checkout/order-received/' . $c2['order_number'] . '/?key=')
    && $c2['status'] === 'processing' && $c2['payment_status'] === 'paid' && $c2['payment_method'] === 'fara_plata' && (float) $c2['total'] === 0.0
    && (int) $c2['user_id'] === (int) $cont1['id'] && $stocDupa === $stocInainte - 1 && $noteStoc === 1 && $folosiri === 1,
    json_encode([$rGratuita['cod'], $rGratuita['antete']['location'] ?? null, $c2['status'] ?? null, $c2['payment_method'] ?? null, $stocInainte, $stocDupa, $noteStoc,
        $folosiri]));

// Contul: logat după comanda cu cont nou; panoul, comenzile, o comandă; a altui cont: 404.
$rPanou = $cerere($port, '/my-account/', 'GET', null, [], 'ioana');
$rComenzi = $cerere($port, '/my-account/orders/', 'GET', null, [], 'ioana');
$rComanda = $cerere($port, '/my-account/view-order/' . $c1['order_number'] . '/', 'GET', null, [], 'ioana');
$db->prepare('INSERT INTO orders (order_number, user_id, status, payment_status, payment_method, shipping_method, subtotal, total, billing_first_name, billing_last_name,
    billing_phone, billing_email, billing_address_line1, billing_city, billing_county, billing_postcode, created_at) VALUES (?, NULL, ?, ?, ?, ?, 1, 1, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
    ->execute(['9001', 'completed', 'paid', 'stripe', 'fara', 'Alt', 'Client', '0700', 'alt@exemplu.ro', 'Str', 'Oraș', 'Cluj', '400001']);
$rComandaAlta = $cerere($port, '/my-account/view-order/9001/', 'GET', null, [], 'ioana');
$rNecunoscut = $cerere($port, '/my-account/payment-methods/', 'GET', null, [], 'ioana');
$verifica('contul (logat după comanda cu cont nou): panoul (numele, comenzile recente, logged-in), comenzile, o comandă a lui (produsul, adresa); comanda altui cont: 404; '
    . 'un endpoint fără pagină (metodele de plată, nefolosite): 404',
    $rPanou['cod'] === 200 && str_contains($rPanou['corp'], 'Bună, Ioana!') && str_contains($rPanou['corp'], 'Comanda ' . $c1['order_number'])
    && preg_match('/<body class="[^"]*logged-in[^"]*"/', $rPanou['corp']) === 1 && str_contains($rPanou['corp'], '<title>Contul meu – ' . WP_PROBA_SITE . '</title>')
    && $rComenzi['cod'] === 200 && str_contains($rComenzi['corp'], 'Comenzile mele') && str_contains($rComenzi['corp'], 'Comanda ' . $c2['order_number'])
    && $rComanda['cod'] === 200 && str_contains($rComanda['corp'], 'Ceai de probă - verde') && str_contains($rComanda['corp'], 'Strada Probei 1')
    && $rComandaAlta['cod'] === 404 && $rNecunoscut['cod'] === 404,
    json_encode([$rPanou['cod'], $rComenzi['cod'], $rComanda['cod'], $rComandaAlta['cod'], $rNecunoscut['cod']]));

// Adresa și detaliile; ieșirea fără jeton confirmată, cu jeton (POST) făcută.
$jetonCont = $jetonDin($rPanou['corp']);
$postare('/my-account/edit-address/billing/', ['actiune' => 'adresa', '_jeton' => $jetonCont] + $facturare + ['billing_country' => 'DE'], 'ioana');
$postare('/my-account/edit-address/billing/', ['actiune' => 'adresa', '_jeton' => $jetonCont, 'billing_first_name' => 'Ioana', 'billing_last_name' => 'Probescu',
    'billing_country' => 'DE', 'billing_address_1' => 'Probestraße 2', 'billing_city' => 'Berlin', 'billing_state' => 'Berlin', 'billing_postcode' => '10115',
    'billing_phone' => '+49 30 000'], 'ioana');
$adresa = $db->query('SELECT county, city FROM user_addresses WHERE user_id = ' . (int) $cont1['id'] . " AND label = 'Facturare'")->fetch();
$rDetalii = $postare('/my-account/edit-account/', ['actiune' => 'detalii', '_jeton' => $jetonCont, 'account_first_name' => 'Ioana-Maria', 'account_last_name' => 'Probescu',
    'account_phone' => '', 'password_current' => 'gresita', 'password_1' => 'ParolaNoua123', 'password_2' => 'ParolaNoua123'], 'ioana');
$rDetaliiPagina = $cerere($port, '/my-account/edit-account/', 'GET', null, [], 'ioana');
$rIesireLink = $cerere($port, '/my-account/customer-logout/', 'GET', null, [], 'ioana');
$verifica('adresa de facturare din cont: altă țară („Berlin, DE”), salvată; detaliile cu parola de acum greșită: eroarea ei, nimic schimbat; ieșirea dintr-un link fără '
    . 'jeton: pagina de confirmare (nu iese)',
    is_array($adresa) && $adresa['county'] === 'Berlin, DE' && $adresa['city'] === 'Berlin' && $rDetalii['cod'] === 302
    && str_contains($rDetaliiPagina['corp'], 'Parola de acum nu este corectă.')
    && $db->query('SELECT first_name FROM users WHERE id = ' . (int) $cont1['id'])->fetchColumn() === 'Ioana'
    && $rIesireLink['cod'] === 200 && str_contains($rIesireLink['corp'], 'Sigur vrei să ieși din cont?'),
    json_encode([$adresa, $rDetalii['cod'], $rIesireLink['cod']], JSON_UNESCAPED_UNICODE));
$rIesire = $postare('/my-account/', ['actiune' => 'iesire', '_jeton' => $jetonDin($rIesireLink['corp'])], 'ioana');
$rDupaIesire = $cerere($port, '/my-account/orders/', 'GET', null, [], 'ioana');

// Linkul de setare a parolei din emailul contului nou: parola nouă, intrarea; a doua oară: linkul nu mai e bun.
$rLink = $cerere($port, $linkParola, 'GET', null, [], 'ioana');
$cheieLink = preg_match('/key=([a-f0-9]{48})/', $linkParola, $mk) === 1 ? $mk[1] : '';
$rSeteaza = $postare('/my-account/lost-password/', ['actiune' => 'parola_noua', '_jeton' => $jetonDin($rLink['corp']), 'key' => $cheieLink, 'id' => (string) $cont1['id'],
    'password_1' => 'ParolaIoanei1', 'password_2' => 'ParolaIoanei1'], 'ioana');
$rLinkDinNou = $cerere($port, $linkParola, 'GET', null, [], 'altcineva');
$verifica('ieșirea (POST cu jeton): în afara contului (comenzile duc la intrare); linkul din email: formularul parolei noi, apoi în cont; a doua oară: „Linkul nu mai e valabil”',
    $rIesire['cod'] === 302 && $rDupaIesire['cod'] === 302 && ($rDupaIesire['antete']['location'] ?? '') === '/my-account/'
    && $rLink['cod'] === 200 && str_contains($rLink['corp'], 'name="password_1"') && $rSeteaza['cod'] === 302 && ($rSeteaza['antete']['location'] ?? '') === '/my-account/'
    && password_verify('ParolaIoanei1', (string) $db->query('SELECT password_hash FROM users WHERE id = ' . (int) $cont1['id'])->fetchColumn())
    && str_contains($rLinkDinNou['corp'], 'Linkul a expirat sau a fost deja folosit.'),
    json_encode([$rIesire['cod'], $rDupaIesire['cod'], $rDupaIesire['antete']['location'] ?? null, $rLink['cod'], $rSeteaza['cod'], $rSeteaza['antete']['location'] ?? null]));

// Logarea cu parola WordPress (6.8, `$wp$2y$`) și numele de utilizator: trecută pe bcrypt; o parolă greșită: mesajul, fără logare.
$hashWp = '$wp' . password_hash(base64_encode(hash_hmac('sha384', 'Parola-Wp-1', 'wp-sha384', true)), PASSWORD_BCRYPT);
$db->prepare('INSERT INTO users (first_name, last_name, email, password_hash, wp_user_id, wp_login, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())')
    ->execute(['Radu', 'Vechi', 'radu@exemplu.ro', $hashWp, 4242, 'raduvechi']);
$rIntrare = $cerere($port, '/my-account/', 'GET', null, [], 'radu');
$jetonIntrare = $jetonDin($rIntrare['corp']);
$rGresit = $postare('/my-account/', ['actiune' => 'logare', '_jeton' => $jetonIntrare, 'username' => 'raduvechi', 'password' => 'alta'], 'radu');
$rPaginaGresit = $cerere($port, '/my-account/', 'GET', null, [], 'radu');
$rBun = $postare('/my-account/', ['actiune' => 'logare', '_jeton' => $jetonIntrare, 'username' => 'raduvechi', 'password' => 'Parola-Wp-1'], 'radu');
$hashDupa = (string) $db->query("SELECT password_hash FROM users WHERE email = 'radu@exemplu.ro'")->fetchColumn();
$rPanouRadu = $cerere($port, '/my-account/', 'GET', null, [], 'radu');
$verifica('intrarea în cont (pagina nouă, taburile, fără logarea capturată); parola greșită: mesajul, numele rămas în câmp; cu numele de utilizator WordPress și parola '
    . 'WordPress 6.8: în cont, parola trecută pe bcrypt',
    $rIntrare['cod'] === 200 && str_contains($rIntrare['corp'], 'Intră în cont') && str_contains($rIntrare['corp'], 'Cont nou') && !str_contains($rIntrare['corp'], 'Logarea capturată')
    && str_contains($rPaginaGresit['corp'], 'Datele de intrare nu sunt corecte.') && str_contains($rPaginaGresit['corp'], 'value="raduvechi"')
    && $rBun['cod'] === 302 && str_starts_with($hashDupa, '$2y$') && password_verify('Parola-Wp-1', $hashDupa) && str_contains($rPanouRadu['corp'], 'Bună, Radu!'),
    json_encode([$rIntrare['cod'], $rBun['cod'], substr($hashDupa, 0, 4)]));

// Contul nou din cont; adresa deja folosită: mesajul. „Ai uitat parola?”: același răspuns cu sau fără cont, emailul doar pentru cont.
$rInreg = $cerere($port, '/my-account/?inregistrare', 'GET', null, [], 'sorin');
$jetonInreg = $jetonDin($rInreg['corp']);
$rCreeaza = $postare('/my-account/', ['actiune' => 'inregistrare', '_jeton' => $jetonInreg, 'first_name' => 'Sorin', 'last_name' => 'Nou', 'email' => 'sorin@exemplu.ro',
    'phone' => '', 'password' => 'ParolaSorin1', 'password_confirm' => 'ParolaSorin1', 'site_web' => ''], 'sorin');
$rPanouSorin = $cerere($port, '/my-account/', 'GET', null, [], 'sorin');
$rDublu = $postare('/my-account/', ['actiune' => 'inregistrare', '_jeton' => $jetonDin($cerere($port, '/my-account/?inregistrare', 'GET', null, [], 'tudor')['corp']),
    'first_name' => 'Tudor', 'last_name' => 'Dublu', 'email' => 'SORIN@exemplu.ro', 'phone' => '', 'password' => 'ParolaTudor1', 'password_confirm' => 'ParolaTudor1',
    'site_web' => ''], 'tudor');
$rPaginaDublu = $cerere($port, '/my-account/?inregistrare', 'GET', null, [], 'tudor');
$mailuriInainte = count($mailuri());
$rUitata = $cerere($port, '/my-account/lost-password/', 'GET', null, [], 'victor');
$rCereFara = $postare('/my-account/lost-password/', ['actiune' => 'parola_uitata', '_jeton' => $jetonDin($rUitata['corp']), 'user_login' => 'nimeni@exemplu.ro'], 'victor');
$mailuriFara = count($mailuri());
$rCereCu = $postare('/my-account/lost-password/', ['actiune' => 'parola_uitata', '_jeton' => $jetonDin($rUitata['corp']), 'user_login' => 'sorin@exemplu.ro'], 'victor');
$mailuriCu = count($mailuri());
$verifica('contul nou din cont: creat și logat; o adresă deja folosită (altfel scrisă): mesajul, niciun cont; „Ai uitat parola?”: aceeași redirecționare cu sau fără '
    . 'cont, emailul doar pentru cont',
    $rCreeaza['cod'] === 302 && str_contains($rPanouSorin['corp'], 'Bună, Sorin!') && str_contains($rPaginaDublu['corp'], 'Există deja un cont cu această adresă.')
    && (int) $db->query("SELECT COUNT(*) FROM users WHERE email = 'sorin@exemplu.ro'")->fetchColumn() === 1
    && $rCereFara['cod'] === 302 && ($rCereFara['antete']['location'] ?? '') === '/my-account/lost-password/?trimis'
    && ($rCereCu['antete']['location'] ?? '') === '/my-account/lost-password/?trimis' && $mailuriFara === $mailuriInainte && $mailuriCu === $mailuriInainte + 1,
    json_encode([$rCreeaza['cod'], $rCereFara['cod'], $mailuriInainte, $mailuriFara, $mailuriCu]));

// Review: cuponul unic se folosește o dată; stocul ținut de comenzile neplătite; plata unei comenzi fără cont din alt browser (fără
// datele ei), a altui cont (404); linkurile parolei anulate la schimbarea ei; un cod de țară care e și al unui județ.
$adaugaCupon(['code' => 'unic', 'type' => 'percent', 'value' => 10, 'wc_tip' => 'percent']);
$db->exec("UPDATE coupons SET is_unique = 1 WHERE code = 'unic'");
$facturareGigel = ['billing_email' => 'gigel@exemplu.ro', 'billing_first_name' => 'Gigel'] + $facturare;
$cerere($port, '/product/ceai-proba/', 'POST', ['add-to-cart' => '501', 'quantity' => '1'], [], 'gigel');
$rCkG = $cerere($port, '/checkout/', 'GET', null, [], 'gigel');
$postare('/api/wc/checkout', ['actiune' => 'cupon', '_jeton' => $jetonDin($rCkG['corp']), 'coupon_code' => 'unic'], 'gigel');
$rCkG2 = $cerere($port, '/checkout/', 'GET', null, [], 'gigel');
$rGigel = $postare('/api/wc/checkout', ['actiune' => 'comanda', '_jeton' => $jetonDin($rCkG2['corp'])] + $facturareGigel, 'gigel');
$cG = $db->query("SELECT * FROM orders WHERE billing_email = 'gigel@exemplu.ro' ORDER BY id DESC LIMIT 1")->fetch();
$unicFolosit = $db->query("SELECT used_at FROM coupons WHERE code = 'unic'")->fetchColumn();
$cerere($port, '/product/ceai-proba/', 'POST', ['add-to-cart' => '501', 'quantity' => '1'], [], 'hanna');
$rCkH = $cerere($port, '/checkout/', 'GET', null, [], 'hanna');
$postare('/api/wc/checkout', ['actiune' => 'cupon', '_jeton' => $jetonDin($rCkH['corp']), 'coupon_code' => 'unic'], 'hanna');
$rCkH2 = $cerere($port, '/checkout/', 'GET', null, [], 'hanna');
$plataGigel = (string) ($rGigel['antete']['location'] ?? '');
$rPlataStrain = $cerere($port, $plataGigel, 'GET', null, [], 'strain2');
$rPlataAltCont = $cerere($port, $plataCale, 'GET', null, [], 'radu');
$stocCeai = (int) $db->query('SELECT stock FROM products WHERE wc_id = 501')->fetchColumn();
$rezervat = \App\Support\MagazinWc\Checkout::rezervat($db, [$idCeai]);
$liber = $stocCeai - ($rezervat[$idCeai] ?? 0);
$cerere($port, '/product/ceai-proba/', 'POST', ['add-to-cart' => '501', 'quantity' => (string) $stocCeai], [], 'ilie');
$rCkI = $cerere($port, '/checkout/', 'GET', null, [], 'ilie');
$rIlie = $postare('/api/wc/checkout', ['actiune' => 'comanda', '_jeton' => $jetonDin($rCkI['corp'])] + ['billing_email' => 'ilie@exemplu.ro'] + $facturare, 'ilie');
$rCkI2 = $cerere($port, '/checkout/', 'GET', null, [], 'ilie');
$jetonIoana = \App\Support\MagazinWc\Conturi::jetonNou($db, (int) $cont1['id'], 24);
$schimbata = \App\Support\MagazinWc\Conturi::schimbaParola($db, (int) $cont1['id'], 'ParolaIoanei1', 'ParolaIoanei2');
$verifica('cuponul unic: folosit o dată (used_at), refuzat apoi altcuiva; plata unei comenzi fără cont din alt browser: suma, fără emailul și adresa ei; a altui cont: '
    . '404; stocul ținut de comenzile neplătite (o cantitate peste ce a rămas liber: refuzată, nicio comandă); linkurile parolei anulate la schimbarea ei; „GR” e Grecia',
    $rGigel['cod'] === 302 && is_array($cG) && $unicFolosit !== null && $unicFolosit !== false && str_contains((string) $cG['coupon_code'], 'unic')
    && str_contains($rCkH2['corp'], 'Limita de utilizare a cuponului a fost atinsă.') && !str_contains($rCkH2['corp'], 'Cupon UNIC')
    && $rPlataStrain['cod'] === 200 && str_contains($rPlataStrain['corp'], 'De plată') && !str_contains($rPlataStrain['corp'], 'gigel@exemplu.ro')
    && !str_contains($rPlataStrain['corp'], 'Strada Probei 1') && $rPlataAltCont['cod'] === 404
    && ($rezervat[$idCeai] ?? 0) >= 2 && $liber < $stocCeai && $rIlie['cod'] === 302 && str_contains($rCkI2['corp'], 'nu avem suficient stoc')
    && (int) $db->query("SELECT COUNT(*) FROM orders WHERE billing_email = 'ilie@exemplu.ro'")->fetchColumn() === 0
    && $schimbata && \App\Support\MagazinWc\Conturi::jetonValid($db, (int) $cont1['id'], $jetonIoana) === null
    && \App\Support\MagazinWc\Tari::dinJudet('GR') === ['GR', ''] && \App\Support\MagazinWc\Tari::dinJudet('Giurgiu') === ['RO', 'GR'],
    json_encode([$rGigel['cod'], $unicFolosit, $rPlataStrain['cod'], $rPlataAltCont['cod'], $stocCeai, $rezervat, $rIlie['cod'], $schimbata]));

// Randatorul la dovadă și fără vedere: octeții capturați; nuanțele culorii temei.
$ctxCont = (new ContextRegiune($db, 'x', '/my-account/', [], 'GET', ['cos' => []]))->pentru('wc:cont', 0, 'sesiune', 'interior', null, '<p>capturat</p>');
$ctxFara = (new ContextRegiune($db, 'x', '/my-account/', [], 'GET', null))->pentru('wc:cont', 0, 'sesiune', 'interior', null, '<p>capturat</p>');
$culori = RandareCont::culori('#fe8a35');
$verifica('wc:cont la dovadă și fără vedere pregătită: octeții capturați; culorile paginilor din culoarea temei (cea mai închisă, cea deschisă, umbra), una greșită: implicita',
    (new RandareCont())->randeaza($ctxCont) === '<p>capturat</p>' && (new RandareCont())->randeaza($ctxFara) === '<p>capturat</p>'
    && $culori['accent'] === '#fe8a35' && $culori['inchis'] === '#d0712b' && $culori['deschis'] === '#fff3eb' && $culori['umbra'] === 'rgba(254,138,53,.16)'
    && RandareCont::culori('rosu')['accent'] === '#2f8d5b' && RandareCont::culori('#abc')['accent'] === '#aabbcc',
    json_encode($culori));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 4. Pista H: plata cu cardul (un Stripe fals), întoarcerea, webhook-ul (și la adresa veche), comenzile importate, rambursarea');
// Stripe-ul fals (tools/dev/lib/stripe-fals.php) pe CMS_DEV_PORT+65: serverul de probă îl folosește prin STRIPE_API_BASE (pus la
// pornire), testul (în proces) la fel. Nimic nu pleacă spre Stripe; cheile sunt de probă.
$dosarStripe = $lucru . '/stripe';
@mkdir($dosarStripe, 0770, true);
$stripePornit = (int) trim((string) shell_exec('cd ' . escapeshellarg($radacina) . ' && env STRIPE_FALS_DOSAR=' . escapeshellarg($dosarStripe) . ' nohup '
    . escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $portStripe . ' tools/dev/lib/stripe-fals.php >> ' . escapeshellarg($dosarDev . '/stripe-fals-magazin-wc.log')
    . ' 2>&1 & echo $!'));
register_shutdown_function(static function () use ($stripePornit): void {
    if ($stripePornit > 0) {
        exec('kill ' . (int) $stripePornit . ' 2>/dev/null');
    }
});
$stripeGata = false;
for ($i = 0; $i < 50 && !$stripeGata; $i++) {
    $stripeGata = $cerere($portStripe, '/v1/proba')['cod'] === 200;
    if (!$stripeGata) {
        usleep(100000);
    }
}
@unlink($dosarStripe . '/cereri.jsonl');
putenv('STRIPE_API_BASE=http://127.0.0.1:' . $portStripe);
// Gazda site-ului (marcajul `site` al plăților) ca a serverului: 127.0.0.1.
putenv('APP_URL=' . $origine);
$_ENV['APP_URL'] = $origine;
$_ENV['STRIPE_API_BASE'] = 'http://127.0.0.1:' . $portStripe;
$raspunsuriStripe = static fn (array $r): bool => file_put_contents($dosarStripe . '/raspunsuri.json', json_encode($r, JSON_UNESCAPED_SLASHES)) !== false;
$cititeStripe = 0;
/** Cererile primite de Stripe-ul fals de la ultima citire: metoda, calea, antetele, corpul (decodat). @return list<array<string, mixed>> */
$cereriStripe = static function () use ($dosarStripe, &$cititeStripe): array {
    $linii = @file($dosarStripe . '/cereri.jsonl', FILE_IGNORE_NEW_LINES) ?: [];
    $noi = array_slice($linii, $cititeStripe);
    $cititeStripe = count($linii);
    $r = [];
    foreach ($noi as $linie) {
        $c = json_decode($linie, true);
        if (is_array($c)) {
            parse_str((string) $c['corp'], $campuri);
            $r[] = ['cerere' => $c['metoda'] . ' ' . $c['cale'], 'antete' => $c['antete'], 'campuri' => $campuri];
        }
    }
    return $r;
};
$db->exec("INSERT INTO settings (`key`, `value`) VALUES ('stripe_secret_key', 'sk_test_proba'), ('stripe_publishable_key', 'pk_test_proba'),
    ('stripe_webhook_secret', 'whsec_proba'), ('stripe_currency', 'ron') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
$db->exec('UPDATE products SET stock = 50 WHERE wc_id = 501');
/** O comandă nouă a unui vizitator fără cont (ceaiul, 120 lei), de plătit: rândul ei și adresa plății. */
$comandaNoua = static function (string $borcan, string $email) use ($cerere, $port, $postare, $jetonDin, $facturare, $db): array {
    $cerere($port, '/product/ceai-proba/', 'POST', ['add-to-cart' => '501', 'quantity' => '1'], [], $borcan);
    $ck = $cerere($port, '/checkout/', 'GET', null, [], $borcan);
    $r = $postare('/api/wc/checkout', ['actiune' => 'comanda', '_jeton' => $jetonDin($ck['corp'])] + ['billing_email' => $email] + $facturare, $borcan);
    $q = $db->prepare('SELECT * FROM orders WHERE billing_email = ? ORDER BY id DESC LIMIT 1');
    $q->execute([$email]);
    return [$q->fetch() ?: [], (string) ($r['antete']['location'] ?? '')];
};
$comandaAcum = static function (int $id) use ($db): array {
    return $db->query('SELECT * FROM orders WHERE id = ' . $id)->fetch() ?: [];
};
$note = static fn (int $id, string $autor): int => (int) $db->query('SELECT COUNT(*) FROM order_notes WHERE order_id = ' . $id . ' AND autor = ' . $db->quote($autor))->fetchColumn();
/** O sesiune Stripe Checkout de probă a unei comenzi (cu marcajul nostru), deschisă și neplătită dacă nu se spune altfel. */
$sesiuneFalsa = static fn (string $id, string $ui, array $c, array $alte = []): array => array_merge(['id' => $id, 'object' => 'checkout.session', 'ui_mode' => $ui,
    'client_secret' => $ui === 'hosted' ? null : $id . '_secret_proba', 'url' => $ui === 'hosted' ? 'https://checkout.stripe.com/c/pay/' . $id : null, 'status' => 'open',
    'payment_status' => 'unpaid', 'amount_total' => 12000, 'currency' => 'ron', 'client_reference_id' => (string) $c['order_number'], 'payment_intent' => null,
    'metadata' => ['sursa' => 'magazin_wc', 'site' => '127.0.0.1', 'order_id' => (string) $c['id'], 'order_number' => (string) $c['order_number']]], $alte);

// Comanda A: pagina plății cu formularul încorporat; sesiunea (forma nouă refuzată de un cont pe o versiune veche: forma veche).
[$cA, $plataA] = $comandaNoua('h-ana', 'h-ana@exemplu.ro');
$rPagA = $cerere($port, $plataA, 'GET', null, [], 'h-ana');
$jetonPlataA = $extrage($rPagA['corp'], '/data-jeton="([^"]+)"/');
$cspA = (string) ($rPagA['antete']['content-security-policy'] ?? '');
$verifica('pagina plății cu Stripe configurat: formularul încorporat ([data-ax-wc-stripe], cheia publică, nonce-ul), formularul de rezervă (pagina Stripe), '
    . 'scriptul stripe-oc.js, fără „Plata online nu este disponibilă”; CSP-ul cu sursele Stripe (script, frame, connect)',
    $stripeGata && is_array($cA) && $cA !== [] && $rPagA['cod'] === 200 && str_contains($rPagA['corp'], 'data-ax-wc-stripe data-adresa="/api/wc/stripe/sesiune" data-cheie="pk_test_proba"')
    && $jetonPlataA !== '' && str_contains($rPagA['corp'], '<form method="post" action="/api/wc/stripe/sesiune" class="ax-wc-stripe__pagina" data-ax-wc-stripe-pagina>')
    && str_contains($rPagA['corp'], '/assets/compat/wc/v1/stripe-oc.js?v=') && !str_contains($rPagA['corp'], 'Plata online nu este disponibilă')
    && preg_match('/script-src [^;]*https:\/\/js\.stripe\.com/', $cspA) === 1 && preg_match('/frame-src [^;]*https:\/\/checkout\.stripe\.com/', $cspA) === 1
    && preg_match('/connect-src [^;]*https:\/\/api\.stripe\.com/', $cspA) === 1,
    json_encode([$stripeGata, $rPagA['cod'], $jetonPlataA, $cspA]));

$raspunsuriA = [
    'POST /v1/checkout/sessions ~ui_mode=embedded_page' => ['cod' => 400, 'corp' => ['error' => ['type' => 'invalid_request_error', 'param' => 'ui_mode',
        'message' => 'Invalid ui_mode: must be one of embedded, hosted or custom']]],
    'POST /v1/checkout/sessions ~ui_mode=embedded&' => ['cod' => 200, 'corp' => $sesiuneFalsa('cs_test_proba_a1', 'embedded', $cA)],
    'POST /v1/checkout/sessions ~success_url=' => ['cod' => 200, 'corp' => $sesiuneFalsa('cs_test_proba_a2', 'hosted', $cA)],
    'GET /v1/checkout/sessions/cs_test_proba_a1' => ['cod' => 200, 'corp' => $sesiuneFalsa('cs_test_proba_a1', 'embedded', $cA)],
    'POST /v1/checkout/sessions/cs_test_proba_a1/expire' => ['cod' => 200, 'corp' => $sesiuneFalsa('cs_test_proba_a1', 'embedded', $cA, ['status' => 'expired'])],
    'GET /v1/checkout/sessions/cs_test_proba_a2' => ['cod' => 200, 'corp' => $sesiuneFalsa('cs_test_proba_a2', 'hosted', $cA)],
];
$raspunsuriStripe($raspunsuriA);
$dateSesiuneA = ['comanda' => (string) $cA['order_number'], 'key' => (string) $cA['wc_order_key'], 'jeton' => $jetonPlataA];
$rSesA = $postare('/api/wc/stripe/sesiune', $dateSesiuneA, 'h-ana');
$jSesA = json_decode($rSesA['corp'], true);
$cereriA = $cereriStripe();
$campuriA = $cereriA[1]['campuri'] ?? [];
$intoarcereA = $origine . '/checkout/order-received/' . $cA['order_number'] . '/?key=' . $cA['wc_order_key'] . '&session_id={CHECKOUT_SESSION_ID}';
$verifica('POST /api/wc/stripe/sesiune: forma nouă (ui_mode=embedded_page) refuzată, apoi cea veche (embedded): JSON cu clientSecret și Stripe.js-ul (cel fals al '
    . 'testelor); cererea spre Stripe: cheia secretă, doar cardul, suma în bani (12000), moneda, emailul, return_url spre comanda primită cu {CHECKOUT_SESSION_ID}, '
    . 'comanda în metadata sesiunii și a PaymentIntent-ului, expirarea; sesiunea ținută pe comandă',
    $rSesA['cod'] === 200 && ($jSesA['success'] ?? null) === true && ($jSesA['clientSecret'] ?? '') === 'cs_test_proba_a1_secret_proba'
    && ($jSesA['stripeJs'] ?? '') === '/_dev/stripe-js-fals.js' && count($cereriA) === 2 && ($cereriA[0]['campuri']['ui_mode'] ?? '') === 'embedded_page'
    && ($cereriA[1]['cerere'] ?? '') === 'POST /v1/checkout/sessions' && ($campuriA['ui_mode'] ?? '') === 'embedded'
    && ($cereriA[1]['antete']['authorization'] ?? '') === 'Bearer sk_test_proba' && ($campuriA['mode'] ?? '') === 'payment'
    && ($campuriA['payment_method_types'] ?? null) === ['card'] && ($campuriA['line_items'][0]['price_data']['unit_amount'] ?? '') === '12000'
    && ($campuriA['line_items'][0]['price_data']['currency'] ?? '') === 'ron' && ($campuriA['customer_email'] ?? '') === 'h-ana@exemplu.ro'
    && ($campuriA['return_url'] ?? '') === $intoarcereA && !isset($campuriA['success_url'])
    && ($campuriA['metadata'] ?? null) === ['sursa' => 'magazin_wc', 'site' => '127.0.0.1', 'order_id' => (string) $cA['id'], 'order_number' => (string) $cA['order_number']]
    && ($campuriA['payment_intent_data']['metadata'] ?? null) === $campuriA['metadata'] && ($campuriA['client_reference_id'] ?? '') === (string) $cA['order_number']
    && (int) ($campuriA['expires_at'] ?? 0) > time() + 80000 && ($comandaAcum((int) $cA['id'])['stripe_session_id'] ?? '') === 'cs_test_proba_a1',
    json_encode([$rSesA['cod'], $jSesA, array_column($cereriA, 'cerere'), $campuriA], JSON_UNESCAPED_SLASHES));

$rSesA2 = $postare('/api/wc/stripe/sesiune', $dateSesiuneA, 'h-ana');
$cereriA2 = $cereriStripe();
$rJetonRauS = $postare('/api/wc/stripe/sesiune', ['jeton' => 'abcdef0123'] + $dateSesiuneA, 'h-ana');
$rAltaOrigineS = $cerere($port, '/api/wc/stripe/sesiune', 'POST', $dateSesiuneA, ['Origin: https://alt.example'], 'h-ana');
$rNumarRauS = $postare('/api/wc/stripe/sesiune', ['comanda' => '999999'] + $dateSesiuneA, 'h-ana');
$rCheieReaS = $postare('/api/wc/stripe/sesiune', ['key' => 'wc_order_GRESITgresit1'] + $dateSesiuneA, 'h-ana');
$rMetodeS = $postare('/api/wc/stripe/verifica-plata', $dateSesiuneA, 'h-ana');
$cereriGarzi = $cereriStripe();
$verifica('a doua cerere: aceeași sesiune deschisă, citită de la Stripe (nicio sesiune nouă); nonce-ul greșit și altă origine: 403; numărul sau cheia greșite: 404; '
    . 'verifica-plata: 404; niciuna nu ajunge la Stripe',
    $rSesA2['cod'] === 200 && (json_decode($rSesA2['corp'], true)['clientSecret'] ?? '') === 'cs_test_proba_a1_secret_proba'
    && array_column($cereriA2, 'cerere') === ['GET /v1/checkout/sessions/cs_test_proba_a1'] && $rJetonRauS['cod'] === 403 && $rAltaOrigineS['cod'] === 403
    && $rNumarRauS['cod'] === 404 && $rCheieReaS['cod'] === 404 && $rMetodeS['cod'] === 404 && $cereriGarzi === [],
    json_encode([$rSesA2['cod'], array_column($cereriA2, 'cerere'), $rJetonRauS['cod'], $rAltaOrigineS['cod'], $rNumarRauS['cod'], $rCheieReaS['cod'], $rMetodeS['cod'],
        array_column($cereriGarzi, 'cerere')]));

// Formularul încorporat într-un browser adevărat (stripe-oc.js + Stripe.js-ul fals); opțional, dacă există Playwright.
$areBrowser = trim((string) shell_exec('node -e "require(\'playwright\')" 2>/dev/null && echo da')) === 'da';
if ($areBrowser) {
    $fisierBrowser = $lucru . '/stripe-oc-browser.json';
    exec('CMS_DEV_URL=' . escapeshellarg($origine) . ' CMS_DEV_PAGINA=' . escapeshellarg($plataA) . ' CMS_DEV_REZULTAT=' . escapeshellarg($fisierBrowser)
        . ' node ' . escapeshellarg($radacina . '/tools/dev/stripe-oc-browser.cjs') . ' 2>&1', $iesireBrowser, $codBrowser);
    $rb = json_decode((string) @file_get_contents($fisierBrowser), true);
    // Foile de stil ale capturii de probă nu există pe serverul testului (404 cu HTML): nu sunt ale plății.
    $eroriPlata = is_array($rb) ? array_values(array_filter((array) $rb['erori'], static fn (string $e): bool => !str_starts_with($e, 'console: Refused to apply style from')
        && !str_starts_with($e, 'console: Failed to load resource'))) : ['fără rezultat'];
    $cereriBrowser = $cereriStripe();
    $verifica('în browser (pagina plății, alt vizitator, aceeași comandă fără cont): stripe-oc.js cere sesiunea, încarcă Stripe.js (cel fals) și montează formularul '
        . 'cu secretul sesiunii și cheia publică; formularul de rezervă ascuns; nicio eroare JavaScript sau CSP; nicio cerere în afara site-ului',
        $codBrowser === 0 && is_array($rb) && $rb['montat'] === true && $rb['secret'] === 'cs_test_proba_a1_secret_proba' && $rb['cheie'] === 'pk_test_proba'
        && $rb['rezervaAscunsa'] === true && $rb['mesaj'] === '' && $eroriPlata === [] && $rb['straine'] === []
        && $rb['cereri'] === ['POST /api/wc/stripe/sesiune'] && array_column($cereriBrowser, 'cerere') === ['GET /v1/checkout/sessions/cs_test_proba_a1'],
        json_encode([$codBrowser, $eroriPlata, $rb, array_column($cereriBrowser, 'cerere'), array_slice($iesireBrowser, -5)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    // Stripe nu răspunde (o comandă nouă, D): mesajul și formularul de rezervă (pagina Stripe) rămân la vedere.
    [$cD, $plataD] = $comandaNoua('h-dan', 'h-dan@exemplu.ro');
    $raspunsuriStripe(['POST /v1/checkout/sessions' => ['cod' => 500, 'corp' => ['error' => ['type' => 'api_error', 'message' => 'Eroare de probă']]]]);
    exec('CMS_DEV_URL=' . escapeshellarg($origine) . ' CMS_DEV_PAGINA=' . escapeshellarg($plataD) . ' CMS_DEV_REZULTAT=' . escapeshellarg($fisierBrowser)
        . ' node ' . escapeshellarg($radacina . '/tools/dev/stripe-oc-browser.cjs') . ' 2>&1', $iesireBrowserD, $codBrowserD);
    $rbD = json_decode((string) @file_get_contents($fisierBrowser), true);
    $eroriPlataD = is_array($rbD) ? array_values(array_filter((array) $rbD['erori'], static fn (string $e): bool => !str_starts_with($e, 'console: Refused to apply style from')
        && !str_starts_with($e, 'console: Failed to load resource'))) : ['fără rezultat'];
    $raspunsuriStripe($raspunsuriA);
    $cereriStripe();
    $verifica('în browser, cu Stripe căzut (500 la sesiune): fără formular, mesajul „Plata nu a putut fi pornită…” cu trimiterea la butonul de dedesubt, formularul de '
        . 'rezervă la vedere, nicio eroare JavaScript; comanda rămâne de plătit, fără sesiune',
        $codBrowserD === 0 && is_array($rbD) && $rbD['montat'] === false && str_contains((string) $rbD['mesaj'], 'Plata nu a putut fi pornită')
        && str_contains((string) $rbD['mesaj'], 'Poți plăti și pe pagina Stripe') && $rbD['rezervaAscunsa'] === false && $eroriPlataD === []
        && ($comandaAcum((int) $cD['id'])['stripe_session_id'] ?? null) === null && ($comandaAcum((int) $cD['id'])['payment_status'] ?? '') === 'unpaid',
        json_encode([$codBrowserD, $eroriPlataD, $rbD, array_slice($iesireBrowserD, -5)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
} else {
    $scrie('  (fără Playwright: pașii din browser ai formularului încorporat nu au rulat)');
}

// Fără JavaScript: pagina Stripe (sesiunea încorporată deschisă se închide întâi), apoi întoarcerea plătită.
$rPaginaA = $postare('/api/wc/stripe/sesiune', ['mod' => 'pagina'] + $dateSesiuneA, 'h-ana');
$cereriPagina = $cereriStripe();
$campuriPagina = $cereriPagina[2]['campuri'] ?? [];
$verifica('fără JavaScript (mod=pagina): 303 la pagina Stripe; sesiunea încorporată deschisă închisă întâi (expire), apoi una găzduită cu success_url (fără '
    . 'ui_mode), ținută pe comandă',
    $rPaginaA['cod'] === 303 && ($rPaginaA['antete']['location'] ?? '') === 'https://checkout.stripe.com/c/pay/cs_test_proba_a2'
    && array_column($cereriPagina, 'cerere') === ['GET /v1/checkout/sessions/cs_test_proba_a1', 'POST /v1/checkout/sessions/cs_test_proba_a1/expire', 'POST /v1/checkout/sessions']
    && ($campuriPagina['success_url'] ?? '') === $intoarcereA && !isset($campuriPagina['ui_mode']) && !isset($campuriPagina['return_url'])
    && ($comandaAcum((int) $cA['id'])['stripe_session_id'] ?? '') === 'cs_test_proba_a2',
    json_encode([$rPaginaA['cod'], $rPaginaA['antete']['location'] ?? null, array_column($cereriPagina, 'cerere'), $campuriPagina], JSON_UNESCAPED_SLASHES));

// Același lucru într-un browser fără JavaScript: butonul de rezervă duce la pagina Stripe (CSP-ul plății permite form-action spre ea).
if ($areBrowser) {
    exec('CMS_DEV_FARA_JS=1 CMS_DEV_URL=' . escapeshellarg($origine) . ' CMS_DEV_PAGINA=' . escapeshellarg($plataA) . ' CMS_DEV_REZULTAT=' . escapeshellarg($fisierBrowser)
        . ' node ' . escapeshellarg($radacina . '/tools/dev/stripe-oc-browser.cjs') . ' 2>&1', $iesireFaraJs, $codFaraJs);
    $rf = json_decode((string) @file_get_contents($fisierBrowser), true);
    $eroriFaraJs = is_array($rf) ? array_values(array_filter((array) $rf['erori'], static fn (string $e): bool => !str_starts_with($e, 'console: Refused to apply style from')
        && !str_starts_with($e, 'console: Failed to load resource'))) : ['fără rezultat'];
    $cereriFaraJs = $cereriStripe();
    $verifica('în browser fără JavaScript: „Plătește cu cardul” duce la pagina Stripe a sesiunii găzduite (refolosită), fără nicio încălcare CSP (form-action)',
        $codFaraJs === 0 && is_array($rf) && ($rf['navigat'] ?? '') === 'https://checkout.stripe.com/c/pay/cs_test_proba_a2' && $eroriFaraJs === []
        && array_column($cereriFaraJs, 'cerere') === ['GET /v1/checkout/sessions/cs_test_proba_a2'],
        json_encode([$codFaraJs, $rf, $eroriFaraJs, array_column($cereriFaraJs, 'cerere'), array_slice($iesireFaraJs, -5)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

$stocInainteA = (int) $db->query('SELECT stock FROM products WHERE wc_id = 501')->fetchColumn();
$raspunsuriStripe([
    'GET /v1/checkout/sessions/cs_test_proba_a2' => ['cod' => 200, 'corp' => $sesiuneFalsa('cs_test_proba_a2', 'hosted', $cA, ['status' => 'complete', 'payment_status' => 'paid',
        'payment_intent' => 'pi_test_a'])],
    'GET /v1/checkout/sessions/cs_test_proba_strain' => ['cod' => 200, 'corp' => $sesiuneFalsa('cs_test_proba_strain', 'hosted', ['id' => 999999, 'order_number' => '999999'],
        ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_test_strain'])],
]);
$primitaA = '/checkout/order-received/' . $cA['order_number'] . '/?key=' . $cA['wc_order_key'];
$rStrainA = $cerere($port, $primitaA . '&session_id=cs_test_proba_strain', 'GET', null, [], 'h-ana');
$dupaStrain = $comandaAcum((int) $cA['id']);
$rIntoarcereA = $cerere($port, $primitaA . '&session_id=cs_test_proba_a2', 'GET', null, [], 'h-ana');
$rIntoarcereA2 = $cerere($port, $primitaA . '&session_id=cs_test_proba_a2', 'GET', null, [], 'h-ana');
$platitaA = $comandaAcum((int) $cA['id']);
$rSesPlatita = $postare('/api/wc/stripe/sesiune', $dateSesiuneA, 'h-ana');
$jSesPlatita = json_decode($rSesPlatita['corp'], true);
$verifica('întoarcerea din Stripe: o sesiune plătită a altei comenzi nu schimbă nimic; sesiunea plătită a comenzii o face plătită (processing, paid, stripe, '
    . 'wc-processing, suma și data plății, PaymentIntent-ul), cu nota plății și efectele de după plată (stocul scăzut, nota sistem:stoc) o singură dată, și la a '
    . 'doua întoarcere; apoi sesiunea cerută iar: 409 cu adresa comenzii primite',
    $rStrainA['cod'] === 200 && ($dupaStrain['payment_status'] ?? '') === 'unpaid'
    && $rIntoarcereA['cod'] === 200 && $rIntoarcereA2['cod'] === 200 && $platitaA['status'] === 'processing' && $platitaA['payment_status'] === 'paid'
    && $platitaA['payment_method'] === 'stripe' && $platitaA['wc_status'] === 'wc-processing' && (float) $platitaA['paid_amount'] === 120.0
    && $platitaA['paid_at'] !== null && $platitaA['stripe_payment_intent_id'] === 'pi_test_a' && $platitaA['stripe_session_id'] === 'cs_test_proba_a2'
    && $note((int) $cA['id'], 'sistem:stripe') === 1 && $note((int) $cA['id'], 'sistem:stoc') === 1
    && (int) $db->query('SELECT stock FROM products WHERE wc_id = 501')->fetchColumn() === $stocInainteA - 1
    && !str_contains($rIntoarcereA2['corp'], 'Plătește comanda')
    && $rSesPlatita['cod'] === 409 && ($jSesPlatita['platita'] ?? null) === true && ($jSesPlatita['adresa'] ?? '') === $primitaA,
    json_encode([$rStrainA['cod'], $dupaStrain['payment_status'] ?? null, $rIntoarcereA['cod'], array_intersect_key($platitaA, array_flip(['status', 'payment_status',
        'wc_status', 'paid_amount', 'stripe_payment_intent_id', 'stripe_session_id'])), $note((int) $cA['id'], 'sistem:stripe'), $note((int) $cA['id'], 'sistem:stoc'),
        $rSesPlatita['cod'], $jSesPlatita], JSON_UNESCAPED_SLASHES));
$cereriStripe();

// Comanda B: forma nouă (embedded_page) acceptată; sesiunea plătită fără întoarcere: sesiunea cerută iar o confirmă (409).
[$cB, $plataB] = $comandaNoua('h-bogdan', 'h-bogdan@exemplu.ro');
$rPagB = $cerere($port, $plataB, 'GET', null, [], 'h-bogdan');
$dateSesiuneB = ['comanda' => (string) $cB['order_number'], 'key' => (string) $cB['wc_order_key'], 'jeton' => $extrage($rPagB['corp'], '/data-jeton="([^"]+)"/')];
$sesB = $sesiuneFalsa('cs_test_proba_b1', 'embedded_page', $cB);
$raspunsuriStripe(['POST /v1/checkout/sessions ~ui_mode=embedded_page' => ['cod' => 200, 'corp' => $sesB],
    'GET /v1/checkout/sessions/cs_test_proba_b1' => ['cod' => 200, 'corp' => array_merge($sesB, ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_test_b'])]]);
$rSesB = $postare('/api/wc/stripe/sesiune', $dateSesiuneB, 'h-bogdan');
$rSesB2 = $postare('/api/wc/stripe/sesiune', $dateSesiuneB, 'h-bogdan');
$platitaB = $comandaAcum((int) $cB['id']);
$cereriB = $cereriStripe();
$verifica('forma nouă acceptată (o singură cerere, ui_mode=embedded_page); sesiunea plătită fără întoarcere (fereastra închisă): cererea următoare o citește, '
    . 'confirmă comanda (409, plătită, PaymentIntent-ul) și nu face alta',
    $rSesB['cod'] === 200 && (json_decode($rSesB['corp'], true)['clientSecret'] ?? '') === 'cs_test_proba_b1_secret_proba'
    && array_column($cereriB, 'cerere') === ['POST /v1/checkout/sessions', 'GET /v1/checkout/sessions/cs_test_proba_b1']
    && ($cereriB[0]['campuri']['ui_mode'] ?? '') === 'embedded_page' && $rSesB2['cod'] === 409 && $platitaB['payment_status'] === 'paid'
    && $platitaB['stripe_payment_intent_id'] === 'pi_test_b' && $note((int) $cB['id'], 'sistem:stripe') === 1,
    json_encode([$rSesB['cod'], $rSesB2['cod'], $platitaB['payment_status'] ?? null, array_column($cereriB, 'cerere')]));

// Stripe.js-ul ales după felul sesiunii: cel versionat pentru embedded_page, v3 pentru embedded.
$raspunsStripe = new ReflectionMethod(\App\Support\MagazinWc\PlataStripe::class, 'raspuns');
$verifica('Stripe.js-ul potrivit sesiunii: ' . \App\Support\MagazinWc\PlataStripe::STRIPE_JS_NOU . ' pentru embedded_page, ' . \App\Support\MagazinWc\PlataStripe::STRIPE_JS_VECHI
    . ' pentru embedded',
    $raspunsStripe->invoke(null, ['id' => 'cs_x', 'ui_mode' => 'embedded_page'])['stripe_js'] === 'https://js.stripe.com/dahlia/stripe.js'
    && $raspunsStripe->invoke(null, ['id' => 'cs_x', 'ui_mode' => 'embedded'])['stripe_js'] === 'https://js.stripe.com/v3/');

// Webhook-ul: semnat, la /webhook/stripe și la adresa veche a WooCommerce (/?wc-api=wc_stripe), cu aceeași cheie.
$nrEv = 0;
$eveniment = static function (string $tip, array $obiect) use (&$nrEv): array {
    $nrEv++;
    $id = 'evt_wc_proba_' . $nrEv;
    return [$id, (string) json_encode(['id' => $id, 'object' => 'event', 'type' => $tip, 'api_version' => '2026-03-25.dahlia', 'livemode' => false,
        'data' => ['object' => $obiect]], JSON_UNESCAPED_SLASHES)];
};
$trimite = static function (string $cale, string $corp, ?string $semnatura = null) use ($cerere, $port): array {
    $t = time();
    return $cerere($port, $cale, 'POST', $corp, ['Content-Type: application/json',
        'Stripe-Signature: ' . ($semnatura ?? 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $corp, 'whsec_proba'))]);
};
$rezultatEv = static fn (string $id): string => (string) $db->query('SELECT rezultat FROM stripe_events WHERE event_id = ' . $db->quote($id))->fetchColumn();

[$cC] = $comandaNoua('h-cezar', 'h-cezar@exemplu.ro');
// Un PaymentIntent vechi al WooCommerce, cu metadata.order_id = id-ul ei WooCommerce, care se întâmplă să fie id-ul comenzii C la noi.
[$evVechi, $corpVechi] = $eveniment('payment_intent.succeeded', ['id' => 'pi_wc_vechi_9', 'object' => 'payment_intent', 'amount' => 12000, 'amount_received' => 12000,
    'metadata' => ['order_id' => (string) $cC['id'], 'customer_name' => 'Client Vechi']]);
$rVechi = $trimite('/webhook/stripe', $corpVechi);
// O sesiune a noastră pe altă sumă: refuzată.
[$evSuma, $corpSuma] = $eveniment('checkout.session.completed', $sesiuneFalsa('cs_test_proba_c0', 'embedded_page', $cC, ['status' => 'complete', 'payment_status' => 'paid',
    'amount_total' => 100, 'payment_intent' => 'pi_test_c0']));
$rSuma = $trimite('/webhook/stripe', $corpSuma);
$dupaVechi = $comandaAcum((int) $cC['id']);
[$evRau, $corpRau] = $eveniment('checkout.session.completed', $sesiuneFalsa('cs_test_proba_c1', 'embedded_page', $cC, ['status' => 'complete', 'payment_status' => 'paid',
    'payment_intent' => 'pi_test_c']));
$rSemnRea = $trimite('/webhook/stripe', $corpRau, 't=' . time() . ',v1=' . str_repeat('0', 64));
[$evC, $corpC] = $eveniment('checkout.session.completed', $sesiuneFalsa('cs_test_proba_c1', 'embedded_page', $cC, ['status' => 'complete', 'payment_status' => 'paid',
    'payment_intent' => 'pi_test_c']));
$rC = $trimite('/webhook/stripe', $corpC);
$rCDublu = $trimite('/webhook/stripe', $corpC);
$platitaC = $comandaAcum((int) $cC['id']);
$verifica('webhook-ul: un PaymentIntent vechi al WooCommerce (metadata.order_id = id-ul WooCommerce, egal din întâmplare cu id-ul unei comenzi de aici) nu atinge '
    . 'comanda (fara_comanda); o sesiune a noastră pe altă sumă: nimic; semnătura greșită: 400; sesiunea plătită: comanda plătită (platita), cu nota și stocul o '
    . 'dată; același eveniment retrimis: „duplicate”',
    $rVechi['cod'] === 200 && $rezultatEv($evVechi) === 'fara_comanda' && $rSuma['cod'] === 200 && $rezultatEv($evSuma) === 'fara_comanda'
    && ($dupaVechi['payment_status'] ?? '') === 'unpaid' && $rSemnRea['cod'] === 400 && $rezultatEv($evRau) === ''
    && $rC['cod'] === 200 && $rezultatEv($evC) === 'platita' && $platitaC['payment_status'] === 'paid' && $platitaC['stripe_payment_intent_id'] === 'pi_test_c'
    && $platitaC['stripe_session_id'] === 'cs_test_proba_c1' && $note((int) $cC['id'], 'sistem:stripe') === 1 && $note((int) $cC['id'], 'sistem:stoc') === 1
    && $rCDublu['cod'] === 200 && trim($rCDublu['corp']) === 'duplicate',
    json_encode([$rVechi['cod'], $rezultatEv($evVechi), $rSuma['cod'], $rezultatEv($evSuma), $dupaVechi['payment_status'] ?? null, $rSemnRea['cod'], $rC['cod'],
        $rezultatEv($evC), $platitaC['payment_status'] ?? null, $rCDublu['corp']]));

// Adresa veche (/?wc-api=wc_stripe): o rambursare parțială din contul Stripe, pe încasare (fără metadata), a comenzii C; o comandă
// importată (PaymentIntent-ul și id-ul WooCommerce scrise de import): rambursată toată, disputată.
[$evRamb, $corpRamb] = $eveniment('charge.refunded', ['id' => 'ch_test_c', 'object' => 'charge', 'payment_intent' => 'pi_test_c', 'amount' => 12000,
    'amount_refunded' => 5000, 'metadata' => []]);
$rRamb = $trimite('/?wc-api=wc_stripe', $corpRamb);
$rambC = $comandaAcum((int) $cC['id']);
$db->prepare('INSERT INTO orders (order_number, user_id, status, payment_status, payment_method, shipping_method, subtotal, total, paid_amount, billing_first_name,
    billing_last_name, billing_phone, billing_email, billing_address_line1, billing_city, billing_county, billing_postcode, wc_id, wc_status, stripe_payment_intent_id,
    created_at) VALUES (?, NULL, ?, ?, ?, ?, 80, 80, 80, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
    ->execute(['7001', 'completed', 'paid', 'stripe', 'fara', 'Vechi', 'Importat', '0700', 'vechi@exemplu.ro', 'Str', 'Oraș', 'Cluj', '400001', 7001, 'wc-completed',
        'pi_wc_import_1']);
$idImportata = (int) $db->lastInsertId();
[$evImp, $corpImp] = $eveniment('charge.refunded', ['id' => 'ch_wc_import_1', 'object' => 'charge', 'payment_intent' => 'pi_wc_import_1', 'amount' => 8000,
    'amount_refunded' => 8000, 'metadata' => []]);
$rImp = $trimite('/?wc-api=wc_stripe', $corpImp);
[$evDisp, $corpDisp] = $eveniment('charge.dispute.created', ['id' => 'dp_test_1', 'object' => 'dispute', 'payment_intent' => 'pi_wc_import_1', 'amount' => 8000,
    'metadata' => []]);
$rDisp = $trimite('/?wc-api=wc_stripe', $corpDisp);
$importata = $comandaAcum($idImportata);
$rWcApiGet = $cerere($port, '/?wc-api=wc_stripe');
$rWcApiAlt = $trimite('/?wc-api=wc_gateway_paypal', $corpDisp);
$verifica('adresa veche /?wc-api=wc_stripe (cu semnătura aceleiași chei): rambursarea parțială din contul Stripe, pe încasare fără metadata, găsește comanda după '
    . 'PaymentIntent (wc_rambursat 50, rămâne plătită, o notă); o comandă importată rambursată toată: refunded, wc-refunded; disputa ei: o notă; GET și alt wc-api: 404',
    $rRamb['cod'] === 200 && $rezultatEv($evRamb) === 'rambursata' && (float) $rambC['wc_rambursat'] === 50.0 && $rambC['payment_status'] === 'paid'
    && $note((int) $cC['id'], 'sistem:stripe') === 2 && $rImp['cod'] === 200 && $rezultatEv($evImp) === 'rambursata' && $importata['status'] === 'refunded'
    && $importata['payment_status'] === 'refunded' && $importata['wc_status'] === 'wc-refunded' && (float) $importata['wc_rambursat'] === 80.0
    && $rDisp['cod'] === 200 && $rezultatEv($evDisp) === 'disputa' && $note($idImportata, 'sistem:stripe') === 2
    && $rWcApiGet['cod'] === 404 && $rWcApiAlt['cod'] === 404,
    json_encode([$rRamb['cod'], $rezultatEv($evRamb), $rambC['wc_rambursat'] ?? null, $rImp['cod'], $rezultatEv($evImp), $importata['status'] ?? null,
        $importata['wc_rambursat'] ?? null, $rDisp['cod'], $rezultatEv($evDisp), $rWcApiGet['cod'], $rWcApiAlt['cod']]));

// Rambursarea din panou (în proces): plata și rambursările de până acum citite întâi de la Stripe (PaymentIntent-ul cu încasarea lui);
// parțială, aceeași cerere a doua oară (o singură rambursare), peste ce a rămas, restul, apoi nimic.
$intentiaFalsa = static fn (string $id, int $suma, int $rambursat): array => ['cod' => 200, 'corp' => ['id' => $id, 'object' => 'payment_intent',
    'status' => 'succeeded', 'amount' => $suma, 'amount_received' => $suma, 'currency' => 'ron',
    'latest_charge' => ['id' => 'ch_' . $id, 'object' => 'charge', 'amount' => $suma, 'amount_refunded' => $rambursat]]];
$cereriStripe();
$raspunsuriStripe(['GET /v1/payment_intents/pi_test_a' => $intentiaFalsa('pi_test_a', 12000, 0),
    'POST /v1/refunds' => ['cod' => 200, 'corp' => ['id' => 're_test_1', 'object' => 'refund', 'status' => 'succeeded', 'amount' => 3000]]]);
$erori = [];
$incearca = static function (callable $f) use (&$erori): ?array {
    try {
        return $f();
    } catch (RuntimeException $e) {
        $erori[] = $e->getMessage();
        return null;
    }
};
$r1 = $incearca(static fn () => \App\Support\MagazinWc\PlataStripe::rambursare($db, $comandaAcum((int) $cA['id']), 30.0, 'Probă', 'wc-rambursare-proba-1'));
$raspunsuriStripe(['GET /v1/payment_intents/pi_test_a' => $intentiaFalsa('pi_test_a', 12000, 3000),
    'POST /v1/refunds' => ['cod' => 200, 'corp' => ['id' => 're_test_1', 'object' => 'refund', 'status' => 'succeeded', 'amount' => 3000]]]);
$r1Dublu = $incearca(static fn () => \App\Support\MagazinWc\PlataStripe::rambursare($db, $comandaAcum((int) $cA['id']), 30.0, 'Probă', 'wc-rambursare-proba-1'));
$dupaR1 = $comandaAcum((int) $cA['id']);
$cereriR1 = array_values(array_filter($cereriStripe(), static fn (array $c): bool => $c['cerere'] === 'POST /v1/refunds'));
$rPeste = $incearca(static fn () => \App\Support\MagazinWc\PlataStripe::rambursare($db, $comandaAcum((int) $cA['id']), 100.0, '', 'wc-rambursare-proba-2'));
$raspunsuriStripe(['GET /v1/payment_intents/pi_test_a' => $intentiaFalsa('pi_test_a', 12000, 3000),
    'POST /v1/refunds' => ['cod' => 200, 'corp' => ['id' => 're_test_2', 'object' => 'refund', 'status' => 'succeeded', 'amount' => 9000]]]);
$rRest = $incearca(static fn () => \App\Support\MagazinWc\PlataStripe::rambursare($db, $comandaAcum((int) $cA['id']), null, '', 'wc-rambursare-proba-3'));
$dupaRest = $comandaAcum((int) $cA['id']);
$raspunsuriStripe(['GET /v1/payment_intents/pi_test_a' => $intentiaFalsa('pi_test_a', 12000, 12000)]);
$rNimic = $incearca(static fn () => \App\Support\MagazinWc\PlataStripe::rambursare($db, $comandaAcum((int) $cA['id']), null, '', 'wc-rambursare-proba-4'));
$rNeplatita = $incearca(static fn () => \App\Support\MagazinWc\PlataStripe::rambursare($db, $comandaAcum((int) $c1['id']), null, '', 'wc-rambursare-proba-5'));
$cereriRest = array_values(array_filter($cereriStripe(), static fn (array $c): bool => $c['cerere'] === 'POST /v1/refunds'));
$verifica('rambursarea din panou: plata citită întâi de la Stripe; 30 lei (cererea spre Stripe: PaymentIntent-ul, 3000, metadata cu site-ul, cheia de '
    . 'idempotență), wc_rambursat 30 și o notă; aceeași cerere a doua oară (aceeași cheie, aceeași rambursare întoarsă): nimic în plus; peste ce a rămas: '
    . 'refuzată fără cerere; restul (90): refunded, wc-refunded; apoi „deja rambursată în întregime”; o comandă neplătită: refuzată',
    $r1 === ['rambursat' => 30.0, 'ramas' => 90.0] && $r1Dublu !== null && (float) $dupaR1['wc_rambursat'] === 30.0 && $dupaR1['payment_status'] === 'paid'
    && count($cereriR1) === 2 && ($cereriR1[0]['antete']['idempotency-key'] ?? '') === 'wc-rambursare-proba-1'
    && ($cereriR1[1]['antete']['idempotency-key'] ?? '') === 'wc-rambursare-proba-1'
    && ($cereriR1[0]['campuri']['payment_intent'] ?? '') === 'pi_test_a' && ($cereriR1[0]['campuri']['amount'] ?? '') === '3000'
    && ($cereriR1[0]['campuri']['metadata'] ?? null) === ['sursa' => 'magazin_wc', 'site' => '127.0.0.1', 'order_id' => (string) $cA['id'],
        'order_number' => (string) $cA['order_number'], 'motiv' => 'Probă']
    && $rPeste === null && str_contains($erori[0] ?? '', 'între 0,01 și 90,00 lei') && $rRest === ['rambursat' => 90.0, 'ramas' => 0.0]
    && (float) $dupaRest['wc_rambursat'] === 120.0 && $dupaRest['status'] === 'refunded' && $dupaRest['payment_status'] === 'refunded'
    && $dupaRest['wc_status'] === 'wc-refunded' && count($cereriRest) === 1 && ($cereriRest[0]['campuri']['amount'] ?? '') === '9000'
    && $rNimic === null && str_contains($erori[1] ?? '', 'deja rambursată în întregime') && $rNeplatita === null
    && str_contains($erori[2] ?? '', 'nu are o plată cu cardul')
    // Nota plății, două cereri din panou și două rambursări notate (30, apoi toată plata).
    && $note((int) $cA['id'], 'sistem:stripe') === 5,
    json_encode([$r1, $r1Dublu, $dupaR1['wc_rambursat'] ?? null, count($cereriR1), $rRest, $dupaRest['status'] ?? null, $erori,
        $note((int) $cA['id'], 'sistem:stripe')], JSON_UNESCAPED_UNICODE));

// Rambursarea cu Stripe care nu răspunde (500 de două ori): încă o încercare cu aceeași cheie, apoi mesajul „nu știm”; înainte,
// wc_rambursat aliniat la Stripe (o sumă socotită aici, dar nerambursată acolo, se corectează, cu o notă).
$db->exec('UPDATE orders SET wc_rambursat = 20 WHERE id = ' . (int) $cB['id']);
$noteB = $note((int) $cB['id'], 'sistem:stripe');
$raspunsuriStripe(['GET /v1/payment_intents/pi_test_b' => $intentiaFalsa('pi_test_b', 12000, 0),
    'POST /v1/refunds' => ['cod' => 500, 'corp' => ['error' => ['type' => 'api_error', 'message' => 'Eroare de probă']]]]);
$erori = [];
$rCazut = $incearca(static fn () => \App\Support\MagazinWc\PlataStripe::rambursare($db, $comandaAcum((int) $cB['id']), 10.0, '', 'wc-rambursare-proba-6'));
$cereriCazut = array_values(array_filter($cereriStripe(), static fn (array $c): bool => $c['cerere'] === 'POST /v1/refunds'));
$dupaCazut = $comandaAcum((int) $cB['id']);
$verifica('rambursarea cu Stripe căzut: două încercări cu aceeași cheie de idempotență, apoi „nu știm dacă s-a rambursat”; wc_rambursat aliniat la Stripe '
    . '(20 → 0, cu o notă); comanda rămâne plătită',
    $rCazut === null && str_contains($erori[0] ?? '', 'nu știm dacă s-a rambursat') && count($cereriCazut) === 2
    && ($cereriCazut[0]['antete']['idempotency-key'] ?? '') === 'wc-rambursare-proba-6' && ($cereriCazut[1]['antete']['idempotency-key'] ?? '') === 'wc-rambursare-proba-6'
    && (float) $dupaCazut['wc_rambursat'] === 0.0 && $dupaCazut['payment_status'] === 'paid' && $note((int) $cB['id'], 'sistem:stripe') === $noteB + 1,
    json_encode([$rCazut, $erori, count($cereriCazut), $dupaCazut['wc_rambursat'] ?? null, $note((int) $cB['id'], 'sistem:stripe') - $noteB], JSON_UNESCAPED_UNICODE));

// Revizia pistei H: un eveniment cu marcajul altui site (același cont Stripe) ori cu alt număr de comandă nu atinge comanda; plata
// unei comenzi importate încă neplătite (PaymentIntent-ul WooCommerce terminat după mutare) o face plătită; un eveniment întârziat nu
// readuce pe „plătită” o comandă rambursată; a doua plată a unei comenzi plătite: semnalată (payment_error).
[$evAltSite, $corpAltSite] = $eveniment('charge.refunded', ['id' => 'ch_test_b', 'object' => 'charge', 'payment_intent' => 'pi_test_b', 'amount' => 12000,
    'amount_refunded' => 12000, 'metadata' => ['sursa' => 'magazin_wc', 'site' => 'alt-site.example', 'order_id' => (string) $cB['id'],
    'order_number' => (string) $cB['order_number']]]);
$rAltSite = $trimite('/webhook/stripe', $corpAltSite);
[$evAltNr, $corpAltNr] = $eveniment('payment_intent.succeeded', ['id' => 'pi_test_d', 'object' => 'payment_intent', 'amount' => 12000, 'amount_received' => 12000,
    'currency' => 'ron', 'metadata' => ['sursa' => 'magazin_wc', 'site' => '127.0.0.1', 'order_id' => (string) $c1['id'], 'order_number' => '99999']]);
$rAltNr = $trimite('/webhook/stripe', $corpAltNr);
$db->prepare('INSERT INTO orders (order_number, user_id, status, payment_status, payment_method, shipping_method, subtotal, total, billing_first_name,
    billing_last_name, billing_phone, billing_email, billing_address_line1, billing_city, billing_county, billing_postcode, wc_id, wc_status, stripe_payment_intent_id,
    created_at) VALUES (?, NULL, ?, ?, ?, ?, 80, 80, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
    ->execute(['7002', 'pending_payment', 'unpaid', 'stripe', 'fara', 'Vechi', 'Neplatit', '0700', 'vechi2@exemplu.ro', 'Str', 'Oraș', 'Cluj', '400001', 7002, 'wc-pending',
        'pi_wc_import_2']);
$idImportata2 = (int) $db->lastInsertId();
[$evImp2, $corpImp2] = $eveniment('payment_intent.succeeded', ['id' => 'pi_wc_import_2', 'object' => 'payment_intent', 'amount' => 8000, 'amount_received' => 8000,
    'currency' => 'ron', 'metadata' => ['order_id' => '7002', 'site_url' => 'http://127.0.0.1']]);
$rImp2 = $trimite('/?wc-api=wc_stripe', $corpImp2);
[$evTarziu, $corpTarziu] = $eveniment('checkout.session.completed', $sesiuneFalsa('cs_test_proba_a2', 'hosted', $cA, ['status' => 'complete', 'payment_status' => 'paid',
    'payment_intent' => 'pi_test_a']));
$rTarziu = $trimite('/webhook/stripe', $corpTarziu);
[$evDubla, $corpDubla] = $eveniment('checkout.session.completed', $sesiuneFalsa('cs_test_proba_c9', 'embedded_page', $cC, ['status' => 'complete', 'payment_status' => 'paid',
    'payment_intent' => 'pi_test_c9']));
$rDubla = $trimite('/webhook/stripe', $corpDubla);
$dupaAltSite = $comandaAcum((int) $cB['id']);
$importata2 = $comandaAcum($idImportata2);
$dupaTarziu = $comandaAcum((int) $cA['id']);
$dupaDubla = $comandaAcum((int) $cC['id']);
$verifica('marcajul altui site (același cont Stripe): fara_comanda, rambursarea nu atinge comanda de aici; alt număr de comandă: fara_comanda; plata WooCommerce '
    . 'a unei comenzi importate neplătite, terminată după mutare: plătită; un eveniment întârziat pe o comandă rambursată: rămâne rambursată; a doua plată a unei '
    . 'comenzi plătite: semnalată în comandă, PaymentIntent-ul socotit neschimbat',
    $rAltSite['cod'] === 200 && $rezultatEv($evAltSite) === 'fara_comanda' && (float) $dupaAltSite['wc_rambursat'] === 0.0 && $dupaAltSite['payment_status'] === 'paid'
    && $rezultatEv($evAltNr) === 'fara_comanda' && ($comandaAcum((int) $c1['id'])['payment_status'] ?? '') === 'unpaid'
    && $rImp2['cod'] === 200 && $rezultatEv($evImp2) === 'platita' && $importata2['payment_status'] === 'paid' && $importata2['wc_status'] === 'wc-processing'
    && $rezultatEv($evTarziu) === 'deja' && $dupaTarziu['payment_status'] === 'refunded' && $dupaTarziu['wc_status'] === 'wc-refunded'
    && $rezultatEv($evDubla) === 'deja' && $dupaDubla['stripe_payment_intent_id'] === 'pi_test_c' && trim((string) ($dupaDubla['payment_error'] ?? '')) !== '',
    json_encode([$rezultatEv($evAltSite), $dupaAltSite['wc_rambursat'] ?? null, $rezultatEv($evAltNr), $rezultatEv($evImp2), $importata2['payment_status'] ?? null,
        $rezultatEv($evTarziu), $dupaTarziu['payment_status'] ?? null, $rezultatEv($evDubla), $dupaDubla['payment_error'] ?? null], JSON_UNESCAPED_UNICODE));

// Rambursarea din panou prin HTTP fără admin logat: la intrare, nimic la Stripe. Cardurile salvate nu se folosesc: pagina lor, 404.
$rRambAnonim = $cerere($port, '/admin/orders/' . (int) $cC['id'] . '/rambursare-stripe', 'POST', ['suma' => '10', 'cerere' => str_repeat('a', 24)],
    ['Origin: ' . $origine]);
$rMetodePlata = $cerere($port, '/my-account/payment-methods/', 'GET', null, [], 'h-ana');
$rAdaugaMetoda = $cerere($port, '/my-account/add-payment-method/', 'GET', null, [], 'h-ana');
$verifica('POST /admin/orders/<id>/rambursare-stripe fără admin logat: la /admin/login, nicio cerere spre Stripe; /my-account/payment-methods/ și '
    . 'add-payment-method/: 404 (cardurile salvate nu se folosesc)',
    in_array($rRambAnonim['cod'], [302, 303], true) && ($rRambAnonim['antete']['location'] ?? '') === '/admin/login' && $cereriStripe() === []
    && (float) $comandaAcum((int) $cC['id'])['wc_rambursat'] === 50.0 && $rMetodePlata['cod'] === 404 && $rAdaugaMetoda['cod'] === 404,
    json_encode([$rRambAnonim['cod'], $rRambAnonim['antete']['location'] ?? null, $rMetodePlata['cod'], $rAdaugaMetoda['cod']]));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 5. Pista I: descărcările (pluginul descarcari) și emailurile comenzilor; pista F: evenimentele magazinului pentru Google');

$emailuri = static fn (int $comanda, string $tip): array => $db->query('SELECT status FROM email_logs WHERE order_id = ' . $comanda . ' AND email_type = '
    . $db->quote($tip))->fetchAll(PDO::FETCH_COLUMN);
$dinMail = static function (string $caut) use ($lucru): string {
    $ultim = '';
    foreach (glob($lucru . '/mail/*') ?: [] as $f) {
        $t = (string) @file_get_contents($f);
        if (str_contains($t, $caut)) {
            $ultim = $t;
        }
    }
    return quoted_printable_decode($ultim);
};
$mailuri = static function (string ...$caut) use ($lucru): int {
    $n = 0;
    foreach (glob($lucru . '/mail/*') ?: [] as $f) {
        $t = quoted_printable_decode((string) @file_get_contents($f));
        $n += array_filter($caut, static fn (string $c): bool => !str_contains($t, $c)) === [] ? 1 : 0;
    }
    return $n;
};
// Rambursările pistei H (comanda A: 30, apoi tot; comanda C: 50): emailul „Comandă rambursată” la fiecare, cu suma de acum.
// (Rambursările comenzii A s-au făcut în procesul testului, deci emailurile ei nu ajung în dosarul serverului: doar jurnalul.)
$verifica('emailul „Comandă rambursată” (pista I): la fiecare rambursare din partea 4, trimis (jurnalul emailurilor); cel al webhook-ului (comanda C) cu suma '
    . 'rambursată acum (50 lei) și totalul',
    $emailuri((int) $cA['id'], 'refunded') === ['sent'] && $emailuri((int) $cC['id'], 'refunded') === ['sent']
    && $mailuri('Ți-am rambursat 50,00 lei pentru comanda #' . $cC['order_number'], '50,00 lei din') === 1,
    json_encode([$emailuri((int) $cA['id'], 'refunded'), $mailuri('rambursat', (string) $cA['order_number']), $mailuri('rambursat', (string) $cC['order_number'])]));

// Adminul: fișierele produsului „Ceai de probă” (încărcare, un tip refuzat, limita și expirarea).
$db->prepare('INSERT INTO admins (email, password_hash, role) VALUES (?, ?, ?)')
    ->execute(['admin-i@exemplu.ro', password_hash('Parola-de-proba-1', PASSWORD_BCRYPT), 'administrator_general']);
$cerere($port, '/admin/login', 'GET', null, [], 'i-admin');
$cerere($port, '/admin/login', 'POST', ['email' => 'admin-i@exemplu.ro', 'password' => 'Parola-de-proba-1'], ['Origin: ' . $origine], 'i-admin');
$idCeai = (int) $db->query('SELECT id FROM products WHERE wc_id = 501')->fetchColumn();
$pagFisiere = '/admin/products/' . $idCeai . '/fisiere';
$rFis = $cerere($port, $pagFisiere, 'GET', null, [], 'i-admin');
$csrf = $extrage($rFis['corp'], '/name="_csrf" value="([0-9a-f]{64})"/');
$incarca = static function (string $cale, array $campuri, string $fisier, string $nume) use ($port, $lucru, $origine): array {
    $c = curl_init('http://127.0.0.1:' . $port . $cale);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_NOPROXY => '*', CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60,
        CURLOPT_COOKIEFILE => $lucru . '/borcan-i-admin.txt', CURLOPT_COOKIEJAR => $lucru . '/borcan-i-admin.txt', CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $campuri + ['fisier_nou' => new CURLFile($fisier, 'application/octet-stream', $nume)], CURLOPT_HTTPHEADER => ['Origin: ' . $origine]]);
    $r = (string) curl_exec($c);
    $cod = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    return ['cod' => $cod, 'corp' => $r];
};
$pdf = $lucru . '/materiale-proba.pdf';
file_put_contents($pdf, "%PDF-1.4\n% fisier de proba al descarcarilor\n" . str_repeat("0123456789abcdef\n", 200));
$rUp = $incarca($pagFisiere, ['_csrf' => $csrf, 'actiune' => 'incarca', 'nume' => 'Materialele atelierului', 'pentru_cumparatori' => '1'], $pdf, 'materiale atelier.pdf');
$rUpRau = $incarca($pagFisiere, ['_csrf' => $csrf, 'actiune' => 'incarca', 'nume' => 'rău'], $pdf, 'scurt.php.pdf');
$rUpFaraCsrf = $incarca($pagFisiere, ['actiune' => 'incarca', 'nume' => 'fără jeton'], $pdf, 'altul.pdf');
$cerere($port, $pagFisiere, 'POST', ['_csrf' => $csrf, 'actiune' => 'limite', 'limita' => '2', 'zile' => '30'], ['Origin: ' . $origine], 'i-admin');
$fisRand = $db->query('SELECT * FROM produse_fisiere WHERE product_id = ' . $idCeai)->fetchAll();
$caleDisc = $lucru . '/site/storage/descarcari/' . (string) ($fisRand[0]['fisier'] ?? 'x');
$limiteCeai = $db->query('SELECT descarcari_limita, descarcari_zile FROM products WHERE id = ' . $idCeai)->fetch();
// Comenzile deja plătite cu ceaiul primesc fișierul nou („Îl primesc și clienții care au cumpărat deja”): B și C da, A (rambursată) nu.
$acces = static fn (int $comanda): array => $db->query('SELECT * FROM permisiuni_descarcare WHERE order_id = ' . $comanda . ' ORDER BY id')->fetchAll();
$verifica('panoul: fișierul încărcat în dosarul privat (storage/descarcari/<32 hex>/<nume sigur>, aceiași octeți), cu cheia lui; un nume cu .php refuzat, fără jetonul '
    . 'formularului nimic; limita (2) și expirarea (30 de zile) salvate; comenzile plătite cu produsul primesc fișierul nou, cea rambursată nu',
    $rUp['cod'] === 303 && count($fisRand) === 1 && preg_match('#^[a-f0-9]{32}/materiale-atelier\.pdf$#', (string) $fisRand[0]['fisier']) === 1
    && is_file($caleDisc) && sha1_file($caleDisc) === sha1_file($pdf) && (int) $fisRand[0]['marime'] === filesize($pdf)
    && $fisRand[0]['nume'] === 'Materialele atelierului' && preg_match('/^[0-9a-f-]{36}$/', (string) $fisRand[0]['wc_download_id']) === 1
    && $rUpRau['cod'] === 303 && in_array($rUpFaraCsrf['cod'], [302, 303], true) && (int) $limiteCeai['descarcari_limita'] === 2 && (int) $limiteCeai['descarcari_zile'] === 30
    && count($acces((int) $cB['id'])) === 1 && count($acces((int) $cC['id'])) === 1 && $acces((int) $cA['id']) === [],
    json_encode([$rUp['cod'], $rUpRau['cod'], $rUpFaraCsrf['cod'], $fisRand, $limiteCeai, count($acces((int) $cB['id'])), count($acces((int) $cA['id']))]));

// O comandă nouă cu ceaiul, plătită (webhook-ul Stripe): accesul (limita × cantitatea, expirarea), emailul de confirmare cu fișierul, pagina de mulțumire.
[$cI] = $comandaNoua('i-ion', 'i-ion@exemplu.ro');
[$evI, $corpI] = $eveniment('checkout.session.completed', $sesiuneFalsa('cs_test_proba_i1', 'embedded_page', $cI, ['status' => 'complete', 'payment_status' => 'paid',
    'payment_intent' => 'pi_test_i1', 'amount_total' => (int) round((float) $cI['total'] * 100)]));
$rI = $trimite('/webhook/stripe', $corpI);
$accesI = $acces((int) $cI['id']);
$mailI = $dinMail((string) $cI['order_number']);
$rPrimitaI = $cerere($port, '/checkout/order-received/' . $cI['order_number'] . '/?key=' . $cI['wc_order_key'], 'GET', null, [], 'i-ion');
$linkI = $extrage($rPrimitaI['corp'], '#href="(http://127\.0\.0\.1:\d+/descarcare/\d+/[a-f0-9]{32})"#');
$verifica('plata unei comenzi cu fișier: accesul dat (2 descărcări, expiră peste 30 de zile), emailul de confirmare trimis cu caseta „Fișierele tale” și linkul semnat; '
    . 'pagina de mulțumire (sesiunea care a plasat-o): cardul „Descărcări” cu același link',
    $rI['cod'] === 200 && $rezultatEv($evI) === 'platita' && count($accesI) === 1 && (int) $accesI[0]['descarcari_ramase'] === 2
    && abs(strtotime((string) $accesI[0]['acces_pana']) - (time() + 30 * 86400)) < 600 && $emailuri((int) $cI['id'], 'new_order') === ['sent']
    && str_contains($mailI, 'Fișierele tale') && $linkI !== '' && str_contains($mailI, $linkI) && str_contains($rPrimitaI['corp'], 'data-wc-descarcari'),
    json_encode([$rI['cod'], $rezultatEv($evI), $accesI, $emailuri((int) $cI['id'], 'new_order'), $linkI, substr($mailI, 0, 300)], JSON_UNESCAPED_UNICODE));

// Descărcarea: linkul WooCommerce vechi (socotit), apoi, în ora ei, o bucată și o cerere de la octetul 1 (nesocotite); după o oră, linkul semnat
// (socotit, limita atinsă) și, în ora lui, încă o bucată; după încă o oră: 403, și pentru o bucată. O semnătură greșită: 404.
$idAccesI = (int) ($accesI[0]['id'] ?? 0);
$imbatraneste = static function () use ($db, $idAccesI): void {
    $db->exec('UPDATE jurnal_descarcari SET created_at = created_at - INTERVAL 2 HOUR WHERE permisiune_id = ' . $idAccesI);
};
$legacy = '/?download_file=501&order=' . rawurlencode((string) $cI['wc_order_key']) . '&uid=' . hash('sha256', 'i-ion@exemplu.ro') . '&key='
    . rawurlencode((string) $fisRand[0]['wc_download_id']);
$caleI = (string) parse_url($linkI, PHP_URL_PATH);
$rD1 = $cerere($port, $legacy);
$rBucata = $cerere($port, $caleI, 'GET', null, ['Range: bytes=100-199']);
$rFaraPrimul = $cerere($port, $caleI, 'GET', null, ['Range: bytes=1-']);
$dupaOra1 = $acces((int) $cI['id'])[0] ?? [];
$imbatraneste();
$rD2 = $cerere($port, $caleI);
$rD2Bucata = $cerere($port, $caleI, 'GET', null, ['Range: bytes=1-']);
$imbatraneste();
$rD3 = $cerere($port, $caleI);
$rD3Bucata = $cerere($port, $caleI, 'GET', null, ['Range: bytes=1-']);
$rRau = $cerere($port, (string) preg_replace('#/[a-f0-9]{32}$#', '/' . str_repeat('0', 32), $caleI));
$rEmailGresit = $cerere($port, str_replace('uid=' . hash('sha256', 'i-ion@exemplu.ro'), 'uid=' . hash('sha256', 'altcineva@exemplu.ro'), $legacy));
$dupaD = $acces((int) $cI['id'])[0] ?? [];
$jurnalI = (int) $db->query('SELECT COUNT(*) FROM jurnal_descarcari WHERE permisiune_id = ' . $idAccesI)->fetchColumn();
$continutPdf = (string) file_get_contents($pdf);
$verifica('descărcarea: linkul WooCommerce vechi (uid = sha256 adresei) dă fișierul întreg, ca atașament, nosniff, fără cache, și se socotește; în ora '
    . 'ei, o bucată (Range 100-199: 206 cu 100 de octeți) și o cerere de la octetul 1 nu se socotesc; după o oră, linkul semnat: socotit (limita atinsă), '
    . 'iar o bucată în ora lui încă merge; după încă o oră: 403 „de câte ori se putea”, și pentru o bucată; semnătura sau adresa greșită: 404; jurnalul: 2',
    $rD1['cod'] === 200 && $rD1['corp'] === $continutPdf && str_contains($rD1['antete']['content-disposition'] ?? '', 'attachment; filename="materiale-atelier.pdf"')
    && ($rD1['antete']['x-content-type-options'] ?? '') === 'nosniff' && str_contains($rD1['antete']['cache-control'] ?? '', 'no-store')
    && ($rD1['antete']['content-type'] ?? '') === 'application/pdf'
    && $rBucata['cod'] === 206 && strlen($rBucata['corp']) === 100 && $rBucata['corp'] === substr($continutPdf, 100, 100)
    && $rFaraPrimul['cod'] === 206 && $rFaraPrimul['corp'] === substr($continutPdf, 1) && (int) $dupaOra1['descarcari_ramase'] === 1
    && $rD2['cod'] === 200 && $rD2['corp'] === $continutPdf && $rD2Bucata['cod'] === 206
    && $rD3['cod'] === 403 && str_contains($rD3['corp'], 'de câte ori se putea') && $rD3Bucata['cod'] === 403
    && $rRau['cod'] === 404 && $rEmailGresit['cod'] === 404 && (int) $dupaD['descarcari_ramase'] === 0 && (int) $dupaD['descarcari_facute'] === 2 && $jurnalI === 2,
    json_encode([$rD1['cod'], $rD1['antete'], $rBucata['cod'], strlen($rBucata['corp']), $rFaraPrimul['cod'], $dupaOra1['descarcari_ramase'] ?? null, $rD2['cod'],
        $rD2Bucata['cod'], $rD3['cod'], $rD3Bucata['cod'], $rRau['cod'], $rEmailGresit['cod'], $dupaD, $jurnalI]));

// Istoricul emailurilor: confirmarea păstrată are linkul cu semnătura ascunsă (cheia fișierului nu stă în Rapoarte → Emailuri trimise).
$corpIstoric = $db->query("SELECT b.html_gz FROM email_send_bodies b JOIN email_send_history h ON h.id = b.history_id
    WHERE h.order_id = " . (int) $cI['id'] . " AND h.email_type = 'new_order' AND h.recipient = 'i-ion@exemplu.ro' ORDER BY h.id DESC LIMIT 1")->fetchColumn();
$corpIstoric = is_string($corpIstoric) ? (string) @gzuncompress($corpIstoric) : '';
$verifica('istoricul emailurilor: confirmarea păstrată are linkul de descărcare cu semnătura înlocuită (JETON-ASCUNS), nu linkul bun',
    $corpIstoric !== '' && !str_contains($corpIstoric, $caleI) && str_contains($corpIstoric, '/descarcare/' . $idAccesI . '/JETON-ASCUNS'),
    substr($corpIstoric, 0, 200));

// Panoul comenzii: accesul, „Dă din nou”, retrimiterea emailului; o comandă fără plată nu dă acces.
$pagComanda = '/admin/orders/' . (int) $cI['id'] . '/descarcari';
$rAdmC = $cerere($port, $pagComanda, 'GET', null, [], 'i-admin');
$csrfC = $extrage($rAdmC['corp'], '/name="_csrf" value="([0-9a-f]{64})"/');
$cerere($port, $pagComanda, 'POST', ['_csrf' => $csrfC, 'actiune' => 'reacorda', 'acces' => (string) $accesI[0]['id']], ['Origin: ' . $origine], 'i-admin');
$dupaReacorda = $acces((int) $cI['id'])[0] ?? [];
$cerere($port, $pagComanda, 'POST', ['_csrf' => $csrfC, 'actiune' => 'email'], ['Origin: ' . $origine], 'i-admin');
$rD4 = $cerere($port, $caleI);
$rAdmAnonim = $cerere($port, $pagComanda);
// „Oprește”, apoi comanda finalizată din panou (acordarea automată): accesul rămâne oprit și nu pleacă alt email cu fișierele.
$trimiseFisiere = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM email_send_history WHERE order_id = " . (int) $cI['id']
    . " AND email_type = 'downloads'")->fetchColumn();
$fisiereInainte = $trimiseFisiere();
$cerere($port, $pagComanda, 'POST', ['_csrf' => $csrfC, 'actiune' => 'opreste', 'acces' => (string) $idAccesI], ['Origin: ' . $origine], 'i-admin');
$acordateDupaOprire = \App\Support\Descarcari\Permisiuni::acordaComenzii($db, (int) $cI['id']);
\App\Support\Descarcari\Permisiuni::laSchimbareStatus($db, (int) $cI['id'], 'processing', 'completed');
$dupaOprire = $acces((int) $cI['id']);
$rD5 = $cerere($port, $caleI);
$verifica('panoul comenzii: lista accesului (fișierul, descărcările); „Dă din nou”: 2 descărcări iar; „Trimite clientului emailul”: „Fișierele comenzii” trimis; '
    . 'linkul merge din nou; fără admin logat: la /admin/login',
    $rAdmC['cod'] === 200 && str_contains($rAdmC['corp'], 'Materialele atelierului') && (int) $dupaReacorda['descarcari_ramase'] === 2
    && $emailuri((int) $cI['id'], 'downloads') === ['sent'] && $rD4['cod'] === 200 && in_array($rAdmAnonim['cod'], [302, 303], true),
    json_encode([$rAdmC['cod'], $dupaReacorda, $emailuri((int) $cI['id'], 'downloads'), $rD4['cod'], $rAdmAnonim['cod']]));
$verifica('„Oprește” din panou ține: rândul rămâne (fără descărcări, expirat), acordarea automată de după (comanda finalizată) nu-l reface și nu '
    . 'trimite alt email cu fișierele; linkul, chiar în ora descărcării de dinainte: 403 „a expirat”',
    count($dupaOprire) === 1 && (int) $dupaOprire[0]['descarcari_ramase'] === 0 && \App\Support\Descarcari\Permisiuni::expirat($dupaOprire[0])
    && $acordateDupaOprire === 0 && $fisiereInainte >= 1 && $trimiseFisiere() === $fisiereInainte && $rD5['cod'] === 403 && str_contains($rD5['corp'], 'a expirat'),
    json_encode([$dupaOprire, $acordateDupaOprire, $fisiereInainte, $trimiseFisiere(), $rD5['cod']]));

// Doar produse virtuale și descărcabile: comanda se finalizează pe loc (ca WooCommerce). Contul: „Descărcări” în meniu.
$db->exec('UPDATE products SET wc_virtual = 1 WHERE id = ' . $idCeai);
[$cJ] = $comandaNoua('i-jo', 'i-jo@exemplu.ro');
[$evJ, $corpJ] = $eveniment('checkout.session.completed', $sesiuneFalsa('cs_test_proba_j1', 'embedded_page', $cJ, ['status' => 'complete', 'payment_status' => 'paid',
    'payment_intent' => 'pi_test_j1', 'amount_total' => (int) round((float) $cJ['total'] * 100)]));
$trimite('/webhook/stripe', $corpJ);
$dupaJ = $comandaAcum((int) $cJ['id']);
$db->exec('UPDATE products SET wc_virtual = 0 WHERE id = ' . $idCeai);
$rDescCont = $cerere($port, '/my-account/downloads/', 'GET', null, [], 'sorin');
$verifica('o comandă doar cu produse virtuale și descărcabile, plătită: finalizată pe loc (completed, wc-completed, nota sistem:finalizare), cu acces la fișier; '
    . '/my-account/downloads/ al unui client logat: pagina „Descărcări” din cont, cu linkul în meniu',
    $dupaJ['status'] === 'completed' && $dupaJ['wc_status'] === 'wc-completed' && $note((int) $cJ['id'], 'sistem:finalizare') === 1 && count($acces((int) $cJ['id'])) === 1
    && $rDescCont['cod'] === 200 && str_contains($rDescCont['corp'], 'downloads/"') && str_contains($rDescCont['corp'], '<h2>Descărcări</h2>'),
    json_encode([$dupaJ['status'] ?? null, $dupaJ['wc_status'] ?? null, $note((int) $cJ['id'], 'sistem:finalizare'), $rDescCont['cod']]));

// Pista F: cu un gtag activ (declarat în pachet, id-ul în privat), evenimentele magazinului: add_to_cart în răspunsul coșului plutitor și pe pagina coșului
// (după o adăugare fără JavaScript, o dată), purchase pe pagina de mulțumire (o dată); CSP-ul cu gazda Google. Fără id: nimic.
$temaProba = json_decode((string) file_get_contents($lucru . '/pachet/tema/tema.json'), true);
file_put_contents($lucru . '/pachet/tema/tema.json', json_encode($temaProba + ['urmarire' => [['fel' => 'gtag', 'cheie' => 'gtag', 'categorie' => 'statistics',
    'src' => 'https://www.googletagmanager.com/gtag/js?id={id}', 'csp' => ['script-src' => ['https://www.googletagmanager.com']]]]], JSON_UNESCAPED_SLASHES));
@mkdir($lucru . '/pachet/privat', 0770, true);
file_put_contents($lucru . '/pachet/privat/urmarire.json', '{"gtag": "GT-PROBA77"}');
$rJ5 = $cerere($port, '/api/wc/jeton', 'GET', null, [], 'i-ev');
$jeton5 = (string) (json_decode($rJ5['corp'], true)['data']['jeton'] ?? '');
$rAdaugaEv = json_decode($cerere($port, '/api/wc/cos/adauga', 'POST', ['product_id' => '501', 'quantity' => '2'], ['X-WC-Jeton: ' . $jeton5, 'Origin: ' . $origine], 'i-ev')['corp'], true);
$evAd = $rAdaugaEv['data']['ax_eveniment'] ?? null;
$cerere($port, '/?add-to-cart=501', 'GET', null, [], 'i-ev2');
$rCosEv = $cerere($port, '/cos/', 'GET', null, [], 'i-ev2');
$rCosEv2 = $cerere($port, '/cos/', 'GET', null, [], 'i-ev2');
[$cK] = $comandaNoua('i-ev3', 'i-ev3@exemplu.ro');
[$evK, $corpK] = $eveniment('checkout.session.completed', $sesiuneFalsa('cs_test_proba_k1', 'embedded_page', $cK, ['status' => 'complete', 'payment_status' => 'paid',
    'payment_intent' => 'pi_test_k1', 'amount_total' => (int) round((float) $cK['total'] * 100)]));
$trimite('/webhook/stripe', $corpK);
$adresaK = '/checkout/order-received/' . $cK['order_number'] . '/?key=' . $cK['wc_order_key'];
$rPrimitaK = $cerere($port, $adresaK, 'GET', null, [], 'i-ev3');
$rPrimitaK2 = $cerere($port, $adresaK, 'GET', null, [], 'i-ev3');
unlink($lucru . '/pachet/privat/urmarire.json');
$rFaraId = json_decode($cerere($port, '/api/wc/cos/adauga', 'POST', ['product_id' => '501', 'quantity' => '1'], ['X-WC-Jeton: ' . $jeton5, 'Origin: ' . $origine], 'i-ev')['corp'], true);
file_put_contents($lucru . '/pachet/tema/tema.json', json_encode($temaProba));
$verifica('evenimentele (pista F): add_to_cart în răspunsul coșului plutitor (RON, valoarea = prețul × 2, articolul cu id-ul WooCommerce 501); după o adăugare '
    . 'fără JavaScript, pe pagina coșului (ax_urmarire_ev, o singură dată), cu CSP-ul gazdei Google; purchase pe pagina de mulțumire (transaction_id = numărul comenzii, '
    . 'o singură dată); fără id-ul trackerului în privat: niciun eveniment',
    is_array($evAd) && $evAd['name'] === 'add_to_cart' && $evAd['params']['currency'] === 'RON' && $evAd['params']['items'][0]['item_id'] === '501'
    && (int) $evAd['params']['items'][0]['quantity'] === 2 && abs((float) $evAd['params']['value'] - 2 * (float) $evAd['params']['items'][0]['price']) < 0.01
    && str_contains($rCosEv['corp'], '"ax_urmarire_ev":[{"name":"add_to_cart"') && !str_contains($rCosEv2['corp'], 'ax_urmarire_ev')
    && str_contains($rCosEv['antete']['content-security-policy'] ?? '', 'https://www.googletagmanager.com')
    && str_contains($rPrimitaK['corp'], '"ax_urmarire_ev":[{"name":"purchase","params":{"transaction_id":"' . $cK['order_number'] . '"')
    && !str_contains($rPrimitaK2['corp'], 'ax_urmarire_ev') && is_array($rFaraId) && !isset($rFaraId['data']['ax_eveniment']),
    json_encode([$evAd, substr($rCosEv['corp'], 0, 0), str_contains($rCosEv['corp'], 'ax_urmarire_ev'), str_contains($rPrimitaK['corp'], 'ax_urmarire_ev'),
        $rFaraId['data']['ax_eveniment'] ?? null], JSON_UNESCAPED_UNICODE));

$scrie('');
$scrie('Rezultat: ' . $trecute . ' verificări trecute, ' . $esuate . ' eșuate.');
exit($esuate === 0 ? 0 : 1);
