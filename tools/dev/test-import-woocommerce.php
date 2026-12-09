<?php

declare(strict_types=1);

/**
 * Poarta G-wc-import: importul magazinului unui site WooCommerce (pista D a mutării unui site WooCommerce; docs/MAGAZIN-WC.md,
 * „D. Datele magazinului”; App\Support\ImportWordPress\WooCommerce), pe WordPress-ul de probă (tools/dev/lib/wordpress-proba.php) cu
 * fixtura inventată tools/dev/fixturi-wp/woocommerce.sql:
 *
 *  1. planul din tabelele HPOS: produsele (prețul, reducerea programată în forma coșului, prețul dat de coș în și în afara ei, o
 *     reducere cu un singur capăt, stocul, TVA-ul fără și cu taxe, greutatea, poza, galeria, categoriile, vizibilitatea, fișierele),
 *     conturile (cine devine client, adresele, clientul Stripe, cardul salvat), comenzile (stările, plata, sumele, liniile înaintea
 *     cuponului cu datele lor, adresele, notele, rambursarea, ciorna sărită, o dată de iarnă), cupoanele (regulile, folosirile),
 *     descărcările; ieșirea planului fără nicio adresă sau nume;
 *  2. aceleași comenzi din postările `shop_order` (WooCommerce fără HPOS): același plan;
 *  3. scrierea pe baza site-ului nou (install.php): rândurile, legăturile, parola WordPress care se verifică la login, momentul
 *     corect în coloanele TIMESTAMP (vara și iarna), contorul numerelor de comandă;
 *  4. a doua aplicare: nimic dublat, o schimbare din WooCommerce ajunge, parola trecută pe bcrypt pe site și adresele rămân; a treia,
 *     după ce în WooCommerce un cupon a ajuns la gunoi și un card nu mai e Stripe: cuponul inactiv, cardul șters, folosirea unei
 *     comenzi a site-ului păstrată, o categorie a site-ului cu același nume refolosită;
 *  5. NU-urile și avertismentele: un produs variabil, o stare, o linie, un tip de cupon necunoscute, două conturi cu aceeași adresă,
 *     două comenzi cu același număr, două produse publicate cu același slug (o ciornă primește alt slug), un card al altui procesator
 *     (sărit), un cupon legat doar de produse neimportate (inactiv), o adresă din altă țară, coliziunile cu site-ul (verificaSite);
 *     importul fără wp-compat.json → magazin_wc (NU); --fara-magazin;
 *  5b. finalizarea comenzii pe drumul capturat (pista L): pe o captură inventată în care WooCommerce trimite finalizarea fără coș la coș
 *     (302), cu wp-compat.json → magazin_wc pagina nu se importă (o face pista L), fără NU-ul „statusul 302” și fără răspunsul
 *     înghețat; fără magazin_wc, sau cu un 302 în altă parte decât la coș, NU-ul de dinainte;
 *  6. baza WordPress neatinsă (CHECKSUM TABLE după copia postărilor și la final);
 *  7. scriptul scripts/importa-wordpress.php cap-coadă: --plan (rândul magazinului, nicio adresă în ieșire), --aplica (a doua oară, nimic
 *     nou), --fara-magazin (partea sărită).
 *
 * Bazele de probă (cms_wci_*) și dosarul de lucru se șterg la final (CMS_DEV_PASTREAZA=1 le lasă). Raport: $CMS_DEV_DIR/test-import-woocommerce-raport.txt.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$lucru = $dosarDev . '/test-import-woocommerce';
if (!str_ends_with($lucru, '/test-import-woocommerce')) {
    exit(2);
}
exec('rm -rf ' . escapeshellarg($lucru));
foreach (['site/storage', 'licenta', 'wp', 'pachet'] as $d) {
    @mkdir($lucru . '/' . $d, 0770, true);
}
define('PLATFORMA_SITE_DIR', $lucru . '/site');
require_once $radacina . '/bootstrap.php';
require_once __DIR__ . '/lib/wordpress-proba.php';
require_once __DIR__ . '/lib/captura-divi-proba.php';

use App\Support\CheckoutCalculator;
use App\Support\DateSite;
use App\Support\ImportWordPress\Captura\DosarCapturi;
use App\Support\ImportWordPress\Captura\ListaAdrese;
use App\Support\ImportWordPress\ConfigWordPress;
use App\Support\ImportWordPress\Continut\Divi4;
use App\Support\ImportWordPress\ImportWordPress;
use App\Support\ImportWordPress\Inventar;
use App\Support\ImportWordPress\Plan;
use App\Support\ImportWordPress\SursaWordPress;
use App\Support\ImportWordPress\WooCommerce\PlanWooCommerce;
use App\Support\ImportWordPress\WooCommerce\ScriereWooCommerce;
use App\Support\ImportWordPress\WooCommerce\SursaWooCommerce;
use App\Support\WordPressPassword;
use App\Support\WpCompat;

$fisierRaport = $dosarDev . '/test-import-woocommerce-raport.txt';
@file_put_contents($fisierRaport, '');
$trecute = 0;
$esuate = 0;
$scrie = static function (string $linie) use ($fisierRaport): void {
    echo $linie, "\n";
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
$scrie('Test importul WooCommerce (G-wc-import) — ' . date('Y-m-d H:i:s'));

$socket = (string) (getenv('CMS_DEV_SOCK') ?: ini_get('pdo_mysql.default_socket'));
$utilizator = (string) (getenv('CMS_DEV_DB_USER') ?: 'root');
$parolaDb = (string) (getenv('CMS_DEV_DB_PAROLA') ?: '');
$root = new PDO('mysql:unix_socket=' . $socket . ';charset=utf8mb4', $utilizator, $parolaDb, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$bazaWp = 'cms_wci_wp';
$bazaSite = 'cms_wci_site';
$bazaWpCap = 'cms_wci_wpcap';
register_shutdown_function(static function () use ($root, $bazaWp, $bazaSite, $bazaWpCap, $lucru): void {
    if (getenv('CMS_DEV_PASTREAZA') === '1') {
        return;
    }
    foreach (['s', 'w', 'db', 'wp', 'planCap'] as $v) {
        $GLOBALS[$v] = null;
    }
    gc_collect_cycles();
    foreach ([$bazaWp, $bazaSite, $bazaWpCap] as $b) {
        try {
            $root->exec('DROP DATABASE IF EXISTS `' . $b . '`');
        } catch (Throwable) {
        }
    }
    if (str_ends_with($lucru, '/test-import-woocommerce')) {
        exec('rm -rf ' . escapeshellarg($lucru));
    }
});
$conectare = static fn (string $baza): PDO => new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $baza . ';charset=utf8mb4', $utilizator, $parolaDb,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== Pregătirea: WordPress-ul de probă cu WooCommerce (fixtura), baza site-ului nou');
$dosarWp = $lucru . '/wp';
wordpressProba($root, $bazaWp, $dosarWp, ['prefix' => 'wp_', 'divi4' => true]);
$wp = $conectare($bazaWp);
foreach (preg_split('/;\n/', (string) file_get_contents(__DIR__ . '/fixturi-wp/woocommerce.sql')) as $instr) {
    $instr = trim((string) preg_replace('/^--.*$/m', '', $instr));
    if ($instr !== '') {
        $wp->exec($instr);
    }
}
$verifica('fixtura WooCommerce se încarcă (3 produse, 4 conturi noi, 5 rânduri în wc_orders, 2 cupoane)',
    (int) $wp->query("SELECT COUNT(*) FROM wp_posts WHERE post_type = 'product'")->fetchColumn() === 3
    && (int) $wp->query('SELECT COUNT(*) FROM wp_users WHERE ID >= 10')->fetchColumn() === 4 && (int) $wp->query('SELECT COUNT(*) FROM wp_wc_orders')->fetchColumn() === 5
    && (int) $wp->query("SELECT COUNT(*) FROM wp_posts WHERE post_type = 'shop_coupon'")->fetchColumn() === 2);
$root->exec('DROP DATABASE IF EXISTS `' . $bazaSite . '`');
$root->exec('CREATE DATABASE `' . $bazaSite . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$p = proc_open([$radacina . '/tools/dev/php.sh', 'scripts/install.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina,
    array_merge(getenv(), ['CMS_DEV_DB' => $bazaSite, 'CMS_DEV_LICENTA_DOSAR' => $lucru . '/licenta']));
$outI = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
fclose($pipe[1]);
fclose($pipe[2]);
$db = $conectare($bazaSite);
$db->exec("SET time_zone = '" . date('P') . "'");
$verifica('scripts/install.php: baza site-ului cu migrările pistei D (0073, 0074, 0075, 0076, 0080)', proc_close($p) === 0
    && (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('order_item_meta', 'order_notes', "
        . "'produse_fisiere', 'permisiuni_descarcare', 'jurnal_descarcari', 'metode_plata_salvate', 'parole_setare', 'cupoane_folosiri')")->fetchColumn() === 8
    && (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'products' AND COLUMN_NAME = 'wc_id') "
        . "OR (TABLE_NAME = 'orders' AND COLUMN_NAME = 'wc_order_key') OR (TABLE_NAME = 'users' AND COLUMN_NAME = 'wp_user_id') "
        . "OR (TABLE_NAME = 'coupons' AND COLUMN_NAME = 'wc_emailuri_json'))")->fetchColumn() === 4, $outI);
$sumeWp = static function () use ($wp): array {
    $r = [];
    foreach ($wp->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $r[$t] = (string) $wp->query('CHECKSUM TABLE `' . $t . '`')->fetch()['Checksum'];
    }
    return $r;
};
$deschide = static fn (): SursaWooCommerce => new SursaWooCommerce(SursaWordPress::deschide(ConfigWordPress::citeste($dosarWp)));
$dupaWc = static fn (array $lista, int $id): ?array => array_values(array_filter($lista, static fn (array $x): bool => (int) ($x['wc_id'] ?? $x['wp_user_id'] ?? 0) === $id))[0] ?? null;

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 1. Planul, din tabelele HPOS');
$w = $deschide();
$verifica('SursaWooCommerce: WooCommerce există, comenzile în HPOS', SursaWooCommerce::exista($w->s) && $w->hpos());
$pl = PlanWooCommerce::fa($w);
$verifica('planul: niciun NU', $pl->probleme === [], implode(' | ', $pl->probleme));
$verifica('planul: 3 produse, 3 categorii, 1 fișier; 3 conturi (administratorul fără comenzi și autorul fără rol nu), 1 card; 3 comenzi (ciorna nu), 3 linii, '
    . '2 note; 2 cupoane; 1 permisiune, 1 descărcare', $pl->raport() === ['produse' => 3, 'categorii' => 3, 'fisiere' => 1, 'conturi' => 3, 'carduri' => 1,
    'comenzi' => 3, 'cupoane' => 2, 'permisiuni' => 1, 'descarcari' => 1], json_encode($pl->raport()));
$pr1 = $dupaWc($pl->produse, 5001);
$pr2 = $dupaWc($pl->produse, 5002);
$pr3 = $dupaWc($pl->produse, 5003);
$verifica('produsul online: prețul 300, reducerea programată 250 doar în perioada ei (forma coșului, ora site-ului, fără preț redus permanent), SKU, '
    . 'virtual și descărcabil, poza din uploads, TVA 0 cu prețul „cu TVA” (WooCommerce fără taxe), categoria lui', $pr1 !== null && $pr1['price'] === 300.0
    && $pr1['sale_price'] === null && json_decode((string) $pr1['sale_price_periods_json'], true) === [['start_date' => '2024-06-01 03:00:00',
    'end_date' => '2030-01-01 02:00:00', 'sale_price' => 250]]
    && $pr1['sku'] === 'AT-ONLINE-1' && $pr1['wc_virtual'] === 1 && $pr1['wc_descarcabil'] === 1 && $pr1['image_url'] === '/wp-content/uploads/2024/06/atelier-online.jpg'
    && $pr1['vat_percent'] === 0.0 && $pr1['vat_included'] === 1 && $pr1['categorii'] === [9002] && $pr1['is_active'] === 1, json_encode($pr1, JSON_UNESCAPED_UNICODE));
$verifica('produsul cu prezență: numele cu „&” decodat, stocul gestionat 12, greutatea 250 g, galeria cu două poze', $pr2 !== null && $pr2['name'] === 'Atelier cu prezență & practică'
    && $pr2['stock'] === 12 && $pr2['weight_grams'] === 250 && json_decode((string) $pr2['gallery_images_json'], true) === ['/wp-content/uploads/2024/06/atelier-online.jpg',
    '/wp-content/uploads/2024/06/sala.jpg'], json_encode($pr2, JSON_UNESCAPED_UNICODE));
$verifica('produsul în ciornă: inactiv, ascuns din catalog, epuizat, prețul „50,5” citit 50.50', $pr3 !== null && $pr3['is_active'] === 0 && $pr3['hidden_in_catalog'] === 1
    && $pr3['out_of_stock'] === 1 && $pr3['price'] === 50.5, json_encode($pr3, JSON_UNESCAPED_UNICODE));
// Prețul pe care îl dă coșul (CheckoutCalculator::effectiveProductPrice, metoda lui privată) rândului produsului: în perioadă, înainte, după.
$pretCos = static fn (array $produs, string $la): float => (float) (new ReflectionMethod(CheckoutCalculator::class, 'effectiveProductPrice'))
    ->invoke(null, $produs, strtotime($la . ' Europe/Bucharest'));
$verifica('coșul citește perioada: 250 în ea (1 ianuarie 2025), 300 înainte (1 mai 2024) și după (2031)', $pr1 !== null
    && $pretCos($pr1, '2025-01-01 12:00:00') === 250.0 && $pretCos($pr1, '2024-05-01 12:00:00') === 300.0 && $pretCos($pr1, '2031-01-01 12:00:00') === 300.0,
    json_encode([$pretCos($pr1, '2025-01-01 12:00:00'), $pretCos($pr1, '2024-05-01 12:00:00'), $pretCos($pr1, '2031-01-01 12:00:00')]));
// O reducere cu un singur capăt (doar „până la”) și TVA-ul unui magazin cu taxe (prețurile fără TVA, cota standard 21%, clasa „redusă”
// 11% și una fără cotă pentru România, 0% ca în WooCommerce); fixtura pusă la loc.
$wp->exec("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (5002, '_sale_price', '800'), (5002, '_sale_price_dates_to', '1767218399'),
    (5003, '_tax_class', 'zero-rate')");
$wp->exec("UPDATE wp_options SET option_value = 'yes' WHERE option_name = 'woocommerce_calc_taxes'");
$cuTvaInainte = (string) $wp->query("SELECT option_value FROM wp_options WHERE option_name = 'woocommerce_prices_include_tax'")->fetchColumn();
$wp->exec("UPDATE wp_options SET option_value = 'no' WHERE option_name = 'woocommerce_prices_include_tax'");
try {
    $plTaxe = PlanWooCommerce::fa($deschide());
} finally {
    $wp->exec("DELETE FROM wp_postmeta WHERE (post_id = 5002 AND meta_key IN ('_sale_price', '_sale_price_dates_to')) OR (post_id = 5003 AND meta_key = '_tax_class')");
    $wp->exec("UPDATE wp_options SET option_value = 'no' WHERE option_name = 'woocommerce_calc_taxes'");
    $wp->prepare("UPDATE wp_options SET option_value = ? WHERE option_name = 'woocommerce_prices_include_tax'")->execute([$cuTvaInainte]);
}
// Afișarea magazinului (setarea `magazin_wc`, pista G): fără opțiunile ei în fixtură, cele implicite ale WooCommerce; cu ele (prețul,
// miniaturile, paginile, redirecționarea, cupoanele), ale site-ului; ordinea din meniu a produselor (menu_order → sort_position).
$idCamere = (int) $wp->query("SELECT ID FROM wp_posts WHERE post_type = 'page' AND post_name = 'camere'")->fetchColumn();
$optiuniAfisare = ['woocommerce_price_num_decimals' => '0', 'woocommerce_price_thousand_sep' => '.', 'woocommerce_price_decimal_sep' => ',',
    'woocommerce_currency_pos' => 'right_space', 'woocommerce_thumbnail_image_width' => '400', 'woocommerce_thumbnail_cropping' => 'custom',
    'woocommerce_thumbnail_cropping_custom_width' => '4', 'woocommerce_thumbnail_cropping_custom_height' => '3', 'woocommerce_shop_page_id' => (string) $idCamere,
    'woocommerce_cart_page_id' => '999999', 'woocommerce_cart_redirect_after_add' => 'yes', 'woocommerce_enable_coupons' => 'no',
    'woocommerce_terms_page_id' => (string) $idCamere];
$insOptiune = $wp->prepare('INSERT INTO wp_options (option_name, option_value) VALUES (?, ?)');
foreach ($optiuniAfisare as $n => $v) {
    $insOptiune->execute([$n, $v]);
}
$wp->exec('UPDATE wp_posts SET menu_order = 3 WHERE ID = 5001');
try {
    $plAfisare = PlanWooCommerce::fa($deschide());
} finally {
    $wp->exec("DELETE FROM wp_options WHERE option_name IN ('" . implode("', '", array_keys($optiuniAfisare)) . "')");
    $wp->exec('UPDATE wp_posts SET menu_order = 0 WHERE ID = 5001');
}
$verifica('afișarea magazinului (magazin_wc): fără opțiuni, cele implicite ale WooCommerce; cu ele, prețul (0 zecimale, „.” la mii, simbolul la dreapta cu spațiu), '
    . 'miniaturile (400, 4:3), pagina magazinului din id-ul ei (/camere/), coșul unei pagini inexistente la adresa implicită, redirecționarea, cupoanele oprite; '
    . 'pagina termenilor din id-ul ei și a politicii de confidențialitate (opțiunea WordPress; pista L); menu_order → sort_position',
    $idCamere > 0 && $pl->afisare === array_merge(\App\Support\MagazinWc\Setari::IMPLICITE, ['pagina_confidentialitate' => '/politica-de-confidentialitate/'])
    && ($dupaWc($pl->produse, 5001)['sort_position'] ?? null) === 0
    && $plAfisare->afisare === ['zecimale' => 0, 'sep_zecimale' => ',', 'sep_mii' => '.', 'pozitie' => 'right_space', 'simbol' => 'lei', 'miniatura_latime' => 400,
        'miniatura_decupare' => 'custom', 'miniatura_raport' => [4, 3], 'pagina_magazin' => '/camere/', 'pagina_cos' => '/cos/', 'pagina_checkout' => '/checkout/',
        'pagina_cont' => '/my-account/', 'pagina_termeni' => '/camere/', 'pagina_confidentialitate' => '/politica-de-confidentialitate/',
        'redirect_dupa_adaugare' => true, 'cupoane' => false]
    && ($dupaWc($plAfisare->produse, 5001)['sort_position'] ?? null) === 3,
    json_encode([$idCamere, $pl->afisare, $plAfisare->afisare, $dupaWc($plAfisare->produse, 5001)['sort_position'] ?? null]));
$insOptiune->execute(['woocommerce_cart_page_id', (string) $idCamere]);
try {
    $plCosAltundeva = PlanWooCommerce::fa($deschide());
} finally {
    $wp->exec("DELETE FROM wp_options WHERE option_name = 'woocommerce_cart_page_id'");
}
$verifica('pagina coșului WooCommerce la altă adresă decât /cos/ (rutele magazinului sunt fixe): NU la plan',
    array_filter($plCosAltundeva->probleme, static fn (string $x): bool => str_contains($x, 'pagina coșului WooCommerce e la /camere/')) !== [],
    implode(' | ', $plCosAltundeva->probleme));
$t1 = $dupaWc($plTaxe->produse, 5001);
$t2 = $dupaWc($plTaxe->produse, 5002);
$t3 = $dupaWc($plTaxe->produse, 5003);
$verifica('reducerea doar cu „până la”: perioada de oricând până la capătul ei (31 decembrie 2025, ora site-ului); cu taxe: 21% fără TVA în preț, '
    . 'clasa fără cotă pentru România 0%', $t2 !== null && $t2['sale_price'] === null && json_decode((string) $t2['sale_price_periods_json'], true)
    === [['start_date' => '2000-01-01 00:00:00', 'end_date' => '2025-12-31 23:59:59', 'sale_price' => 800]] && $t1 !== null && $t1['vat_percent'] === 21.0
    && $t1['vat_included'] === 0 && $t3 !== null && $t3['vat_percent'] === 0.0, json_encode([$t1, $t2, $t3], JSON_UNESCAPED_UNICODE));
$verifica('fișierul descărcabil: id-ul WooCommerce, numele, adresa', $pl->fisiere === [['wc_produs' => 5001, 'wc_download_id' => '0f1e2d3c-4b5a-4968-8777-a6b5c4d3e2f1',
    'nume' => 'Materialul probă', 'cale' => 'https://ateliere-proba.example.invalid/fisiere/material.pdf', 'ordine' => 0, 'created_at' => '2024-06-02 10:00:00']],
    json_encode($pl->fisiere, JSON_UNESCAPED_UNICODE));
// Pista I: limita și expirarea descărcărilor din meta produsului; setările scrise doar dacă lipsesc; fișierele din dosarul protejat al WooCommerce.
$pr5001 = $dupaWc($pl->produse, 5001);
$verifica('pista I: limita și expirarea descărcărilor (produsul fără ele: oricât, nu expiră = NULL); setările noi: descărcarea cere contul (0/1, din opțiunea '
    . 'WooCommerce) și, cu destinatari, emailul „Comandă nouă” și la administrator',
    $pr5001 !== null && array_key_exists('descarcari_limita', $pr5001) && $pr5001['descarcari_limita'] === null && $pr5001['descarcari_zile'] === null
    && in_array($pl->setariNoi['descarcari_cere_cont'] ?? null, ['0', '1'], true)
    && (!isset($pl->setariNoi['email_template_new_order_admin_recipients']) || $pl->setariNoi['email_template_new_order_recipient_mode'] === 'client_admin'),
    json_encode([$pr5001['descarcari_limita'] ?? 'lipsa', $pl->setariNoi], JSON_UNESCAPED_UNICODE));
$upProba = $lucru . '/uploads-proba';
@mkdir($upProba . '/woocommerce_uploads/2024/06', 0770, true);
file_put_contents($upProba . '/woocommerce_uploads/2024/06/material.pdf', "%PDF-1.4\n% materialul de proba\n");
symlink($upProba . '/woocommerce_uploads/2024/06/material.pdf', $upProba . '/woocommerce_uploads/2024/06/legatura.pdf');
file_put_contents($upProba . '/woocommerce_uploads/2024/06/rau.phtml', 'x');
$plPrivat = clone $pl;
$fisierProba = static fn (string $cheie, string $cale): array => ['wc_produs' => 5001, 'wc_download_id' => $cheie, 'nume' => 'Fișier ' . $cheie, 'cale' => $cale,
    'ordine' => 0, 'created_at' => '2024-06-02 10:00:00'];
$plPrivat->fisiere = [
    $fisierProba('a1', 'https://www.ateliere-proba.example.invalid/wp-content/uploads/woocommerce_uploads/2024/06/material.pdf'),
    $fisierProba('a2', 'https://ateliere-proba.example.invalid/wp-content/uploads/woocommerce_uploads/2024/06/legatura.pdf'),
    $fisierProba('a3', '/wp-content/uploads/woocommerce_uploads/2024/06/rau.phtml'),
    $fisierProba('a4', 'https://alt.example.invalid/wp-content/uploads/woocommerce_uploads/2024/06/material.pdf'),
    $fisierProba('a5', 'https://ateliere-proba.example.invalid/wp-content/uploads/woocommerce_uploads/2024/06/lipsa.pdf'),
    $fisierProba('a6', 'https://ateliere-proba.example.invalid/wp-content/uploads/woocommerce_uploads/../../material.pdf'),
];
$plPrivat->avertismente = [];
$plPrivat->info = [];
$plPrivat->planificaFisierePrivate($upProba, 'https://ateliere-proba.example.invalid');
$verifica('pista I: fișierele din dosarul protejat al WooCommerce: cel al site-ului (și cu www) are sursa de copiat; o legătură simbolică, un tip neprimit (.phtml), '
    . 'unul lipsă și o cale cu „..”: avertismente (rămân adrese); al altui site: neatins',
    ($plPrivat->fisiere[0]['sursa'] ?? '') === realpath($upProba . '/woocommerce_uploads/2024/06/material.pdf')
    && array_filter(array_slice($plPrivat->fisiere, 1), static fn (array $f): bool => isset($f['sursa'])) === [] && count($plPrivat->avertismente) === 4
    && count(array_filter($plPrivat->avertismente, static fn (string $a): bool => str_contains($a, 'Fișier a4'))) === 0,
    json_encode([$plPrivat->fisiere, $plPrivat->avertismente], JSON_UNESCAPED_UNICODE));
$c10 = $dupaWc($pl->conturi, 10);
$c11 = $dupaWc($pl->conturi, 11);
$verifica('clienta: numele, telefonul, hash-ul phpass, clientul Stripe, data înregistrării în ora site-ului, două adrese (facturarea implicită, județul scris)',
    $c10 !== null && $c10['first_name'] === 'Ana' && $c10['last_name'] === 'Probă' && $c10['phone'] === '0700000001' && str_starts_with((string) $c10['password_hash'], '$P$')
    && $c10['stripe_customer_id'] === 'cus_PROBA0000000001' && $c10['created_at'] === '2024-06-05 11:00:00' && count($c10['adrese']) === 2
    && $c10['adrese'][0]['label'] === 'Facturare' && $c10['adrese'][0]['county'] === 'Cluj' && $c10['adrese'][0]['is_default'] === 1
    && $c10['adrese'][1]['city'] === 'Florești' && $c10['adrese'][1]['is_default'] === 0, json_encode($c10, JSON_UNESCAPED_UNICODE));
$verifica('abonata: adresa cu majusculele ei, numele din facturare, hash-ul bcrypt WordPress 6.8, o adresă; managerul (cu o comandă) devine client',
    $c11 !== null && $c11['email'] === 'Ion@Example.invalid' && $c11['first_name'] === 'Ion' && str_starts_with((string) $c11['password_hash'], '$wp$2y$')
    && count($c11['adrese']) === 1 && $c11['adrese'][0]['county'] === 'București' && $dupaWc($pl->conturi, 13) !== null && $dupaWc($pl->conturi, 12) === null,
    json_encode($c11, JSON_UNESCAPED_UNICODE));
$verifica('cardul salvat: Stripe, id-ul metodei, visa 4242, 12/2030, implicit', $pl->carduri === [['wc_token_id' => 31, 'wp_user_id' => 10, 'procesator' => 'stripe',
    'token' => 'pm_PROBA0000000001', 'tip' => 'card', 'marca' => 'visa', 'ultimele4' => '4242', 'expira_luna' => 12, 'expira_an' => 2030, 'implicita' => 1]],
    json_encode($pl->carduri));
$o1 = $dupaWc($pl->comenzi, 7001);
$o2 = $dupaWc($pl->comenzi, 7002);
$o3 = $dupaWc($pl->comenzi, 7003);
$verifica('comanda Stripe: „processing” plătită (225), data plății în ora site-ului, subtotalul 250, reducerea 25, totalul 225, cuponul, intenția Stripe, '
    . 'cheia comenzii, rambursarea de 50, firma, nota clientului, livrarea = facturarea; linia înaintea cuponului (250, ca liniile coșului)', $o1 !== null && $o1['status'] === 'processing' && $o1['payment_status'] === 'paid'
    && $o1['payment_method'] === 'stripe' && $o1['paid_at'] === '2024-07-01 12:05:00' && $o1['subtotal'] === 250.0 && $o1['discount_total'] === 25.0 && $o1['total'] === 225.0
    && $o1['coupon_code'] === 'reducere10' && $o1['stripe_payment_intent_id'] === 'pi_PROBA0000000001' && $o1['wc_order_key'] === 'wc_order_PROBAaaaaaaa1'
    && $o1['wc_rambursat'] === 50.0 && $o1['billing_is_company'] === 1 && $o1['notes'] === 'Vă rog factura pe firmă.' && $o1['shipping_same_as_billing'] === 1
    && $o1['billing_county'] === 'Cluj' && $o1['order_number'] === '7001' && $o1['created_at'] === '2024-07-01 12:00:00' && $o1['paid_amount'] === 225.0
    && $o1['linii'][0]['line_total'] === 250.0 && $o1['linii'][0]['unit_price'] === 250.0, json_encode($o1, JSON_UNESCAPED_UNICODE));
$verifica('comanda prin transfer: „completed”, oaspete, transportul flat_rate 15, adresa de livrare alta, linia cu 2 bucăți (900/buc.) și datele ei '
    . '(data atelierului, participanții ca JSON), nota trimisă clientului', $o2 !== null && $o2['status'] === 'completed' && $o2['payment_method'] === 'bank_transfer'
    && $o2['wp_client'] === 0 && $o2['shipping_method'] === 'flat_rate' && $o2['shipping_cost'] === 15.0 && $o2['shipping_same_as_billing'] === 0
    && $o2['shipping_address_line1'] === 'Strada Coletului 6' && $o2['billing_address_line2'] === 'Ap. 5' && count($o2['linii']) === 1
    && $o2['linii'][0]['quantity'] === 2 && $o2['linii'][0]['unit_price'] === 900.0 && $o2['linii'][0]['line_total'] === 1800.0
    && $o2['linii'][0]['meta'] === [['cheie' => 'Data atelierului', 'valoare' => '12 martie 2027'], ['cheie' => 'Participanți', 'valoare' => '["Ana","Ion"]']]
    && $o2['note'][0]['pentru_client'] === 1 && $o2['note'][0]['autor'] === 'Admin Probă', json_encode($o2, JSON_UNESCAPED_UNICODE));
$verifica('comanda anulată: „cancelled”, plata „unpaid” (ca pe site), fără data și suma plății, data de iarnă în ora site-ului (UTC+2); nota WooCommerce are '
    . 'autorul „sistem”; ciorna checkout-ului sărită (cu informația ei)',
    $o3 !== null && $o3['status'] === 'cancelled' && $o3['payment_status'] === 'unpaid' && $o3['paid_at'] === null && $o3['paid_amount'] === null
    && $o3['payment_method'] === 'cod' && $o3['created_at'] === '2024-01-15 12:00:00'
    && $o1['note'][0]['autor'] === 'sistem' && $dupaWc($pl->comenzi, 7005) === null
    && count(array_filter($pl->info, static fn (string $i): bool => str_contains($i, 'comenzi în ciornă sau la gunoi, nu se importă: 1'))) === 1, json_encode([$o3, $pl->info], JSON_UNESCAPED_UNICODE));
$k1 = $dupaWc($pl->cupoane, 5201);
$k2 = $dupaWc($pl->cupoane, 5202);
$verifica('cuponul procentual: 10%, limita 100, folosit de 2 ori, „doar singur”, produsele și categoria lui, folosirile (contul și amprenta adresei oaspetelui)',
    $k1 !== null && $k1['type'] === 'percent' && $k1['value'] === 10.0 && $k1['max_uses_total'] === 100 && $k1['wc_utilizari'] === 2 && $k1['wc_individual'] === 1
    && $k1['wc_produse'] === [5001, 5002] && $k1['wc_categorii'] === [9002] && $k1['folosiri'] === [['wp_user_id' => 10, 'email_hash' => null],
    ['wp_user_id' => 0, 'email_hash' => hash('sha256', 'oaspete@example.invalid')]], json_encode($k1));
$verifica('cuponul fix: „fixed” (fixed_cart), expirarea, coșul minim 100, adresa permisă, o folosire pe client, transportul gratuit',
    $k2 !== null && $k2['type'] === 'fixed' && $k2['wc_tip'] === 'fixed_cart' && $k2['code'] === 'FIX20' && $k2['ends_at'] === '2030-01-01 02:00:00' && $k2['wc_minim'] === 100.0
    && $k2['wc_emailuri_json'] === '["vip@example.invalid"]' && $k2['wc_limita_per_client'] === 1 && $k2['wc_transport_gratuit'] === 1, json_encode($k2));
$verifica('permisiunea de descărcare și descărcarea ei (fără IP)', count($pl->permisiuni) === 1 && $pl->permisiuni[0]['descarcari_ramase'] === 4
    && $pl->permisiuni[0]['wc_comanda'] === 7001 && $pl->jurnal === [['wc_log_id' => 51, 'wc_permisiune' => 41, 'wp_user_id' => 10, 'created_at' => '2024-07-02 13:00:00']],
    json_encode([$pl->permisiuni, $pl->jurnal]));
$secrete = ['@example.invalid', 'ana.proba', 'ion.proba', 'Ana', 'Probă', 'Strada', '0700', 'cus_PROBA', 'pm_PROBA', 'wc_order_PROBA', '$P$', '$wp$'];
$iesire = json_encode($pl->raport(), JSON_UNESCAPED_UNICODE) . implode("\n", array_merge($pl->info, $pl->avertismente, $pl->probleme));
// Fără deosebire de majuscule: fixtura are și „Ion@Example.invalid”.
$scapate = static fn (array $ace, string $text): array => array_values(array_filter($ace, static fn (string $x): bool => stripos($text, $x) !== false));
$verifica('ieșirea planului (raportul, informațiile, avertismentele, problemele): nicio adresă, niciun nume, telefon, jeton sau hash al fixturii',
    $scapate($secrete, $iesire) === [], $iesire);

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 2. Aceleași comenzi din postări (WooCommerce fără HPOS)');
// Copia postărilor, ca sincronizarea WooCommerce: fiecare rând din wc_orders devine o postare cu meta ei.
$post = $wp->prepare("INSERT INTO wp_posts (ID, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, post_name, to_ping, pinged, post_modified,
    post_modified_gmt, post_content_filtered, post_parent, post_type) VALUES (?, ?, ?, '', '', ?, ?, '', '', '', ?, ?, '', ?, ?)");
$meta = $wp->prepare('INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, ?, ?)');
$adreseHpos = [];
foreach ($wp->query('SELECT * FROM wp_wc_order_addresses')->fetchAll() as $a) {
    $adreseHpos[(int) $a['order_id']][(string) $a['address_type']] = $a;
}
$opHpos = [];
foreach ($wp->query('SELECT * FROM wp_wc_order_operational_data')->fetchAll() as $o) {
    $opHpos[(int) $o['order_id']] = $o;
}
$metaHpos = [];
foreach ($wp->query('SELECT * FROM wp_wc_orders_meta')->fetchAll() as $m) {
    $metaHpos[(int) $m['order_id']][] = $m;
}
$local = static fn (?string $gmt): ?string => $gmt === null ? null : (new DateTimeImmutable($gmt, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Bucharest'))
    ->format('Y-m-d H:i:s');
foreach ($wp->query('SELECT * FROM wp_wc_orders ORDER BY id')->fetchAll() as $o) {
    $id = (int) $o['id'];
    $post->execute([$id, $local($o['date_created_gmt']), $o['date_created_gmt'], (string) $o['customer_note'], $o['status'], $local($o['date_updated_gmt']),
        $o['date_updated_gmt'], (int) $o['parent_order_id'], $o['type']]);
    $op = $opHpos[$id] ?? [];
    $m = ['_order_currency' => $o['currency'], '_order_total' => $o['total_amount'], '_customer_user' => (int) $o['customer_id'], '_billing_email' => $o['billing_email'],
        '_payment_method' => $o['payment_method'], '_transaction_id' => $o['transaction_id'], '_order_key' => $op['order_key'] ?? '',
        '_order_shipping' => $op['shipping_total_amount'] ?? 0, '_order_shipping_tax' => $op['shipping_tax_amount'] ?? 0,
        '_cart_discount' => $op['discount_total_amount'] ?? 0, '_cart_discount_tax' => $op['discount_tax_amount'] ?? 0];
    if (!empty($op['date_paid_gmt'])) {
        $m['_date_paid'] = (string) strtotime($op['date_paid_gmt'] . ' UTC');
    }
    if (!empty($op['date_completed_gmt'])) {
        $m['_date_completed'] = (string) strtotime($op['date_completed_gmt'] . ' UTC');
    }
    foreach (['billing', 'shipping'] as $tip) {
        foreach (['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone'] as $c) {
            if (isset($adreseHpos[$id][$tip])) {
                $m['_' . $tip . '_' . $c] = (string) $adreseHpos[$id][$tip][$c];
            }
        }
    }
    foreach ($metaHpos[$id] ?? [] as $x) {
        $m[(string) $x['meta_key']] = $x['meta_value'];
    }
    foreach ($m as $k => $v) {
        $meta->execute([$id, $k, (string) $v]);
    }
}
$wp->exec("UPDATE wp_options SET option_value = 'no' WHERE option_name = 'woocommerce_custom_orders_table_enabled'");
$wLegacy = $deschide();
$plLegacy = PlanWooCommerce::fa($wLegacy);
$verifica('fără HPOS (opțiunea „no”), comenzile din postări: același plan al comenzilor, niciun NU', !$wLegacy->hpos() && $plLegacy->probleme === []
    && $plLegacy->comenzi === $pl->comenzi, json_encode(['probleme' => $plLegacy->probleme, 'diferenta' => array_map(static fn (array $a, ?array $b): array
        => array_diff_assoc(array_map('json_encode', $a), array_map('json_encode', $b ?? [])), $pl->comenzi, $plLegacy->comenzi)], JSON_UNESCAPED_UNICODE));
$wp->exec("UPDATE wp_options SET option_value = 'yes' WHERE option_name = 'woocommerce_custom_orders_table_enabled'");
// De aici, fiecare schimbare a testului în baza WordPress e pusă la loc: la final sumele trebuie să fie acestea (cap. 6).
$inainteWp = $sumeWp();

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 3. Scrierea pe baza site-ului nou');
$planFull = new Plan();
$planFull->magazin = $pl;
PlanWooCommerce::verificaSite($planFull, $db);
$verifica('verificaSite pe un site nou: nicio coliziune', $planFull->probleme === [], implode(' | ', $planFull->probleme));
$db->beginTransaction();
$facut = ScriereWooCommerce::aplica($db, $pl);
$db->commit();
$verifica('aplicarea: 3 produse noi, 3 categorii noi, 1 fișier, 3 conturi noi (3 adrese), 1 card, 3 comenzi noi (3 linii, 2 note), 2 cupoane, 1 permisiune, 1 descărcare',
    $facut['produse_noi'] === 3 && $facut['categorii'] === 3 && $facut['fisiere'] === 1 && $facut['conturi_noi'] === 3 && $facut['adrese'] === 3 && $facut['carduri'] === 1
    && $facut['comenzi_noi'] === 3 && $facut['linii'] === 3 && $facut['note'] === 2 && $facut['cupoane'] === 2 && $facut['permisiuni'] === 1 && $facut['descarcari'] === 1
    && $facut['permisiuni_sarite'] === 0 && $facut['carduri_sarite'] === 0, json_encode($facut));
// Pista I: un fișier din dosarul protejat, copiat în dosarul privat al site-ului (o dată; un reimport cu același fișier nu-l copiază din nou). Într-o
// tranzacție anulată apoi, ca restul testului să vadă baza de mai sus.
$plDoarFisier = clone $plPrivat;
$plDoarFisier->fisiere = [$plPrivat->fisiere[0]];
$db->beginTransaction();
$fp1 = ScriereWooCommerce::aplica($db, $plDoarFisier);
$randPrivat = $db->query("SELECT f.fisier, f.marime FROM produse_fisiere f JOIN products p ON p.id = f.product_id WHERE p.wc_id = 5001 AND f.wc_download_id = 'a1'")->fetch();
$fp2 = ScriereWooCommerce::aplica($db, $plDoarFisier);
$randPrivat2 = $db->query("SELECT f.fisier FROM produse_fisiere f JOIN products p ON p.id = f.product_id WHERE p.wc_id = 5001 AND f.wc_download_id = 'a1'")->fetchColumn();
$db->rollBack();
$copiat = $lucru . '/site/storage/descarcari/' . (string) ($randPrivat['fisier'] ?? 'x');
$verifica('pista I: fișierul protejat copiat în storage/descarcari/<32 hex>/material.pdf (aceiași octeți, mărimea notată); la al doilea import, același fișier '
    . 'nu se copiază din nou; sursa din WordPress rămâne',
    ($fp1['fisiere_private'] ?? 0) === 1 && is_array($randPrivat) && preg_match('#^[a-f0-9]{32}/material\.pdf$#', (string) $randPrivat['fisier']) === 1
    && is_file($copiat) && sha1_file($copiat) === sha1_file($upProba . '/woocommerce_uploads/2024/06/material.pdf')
    && (int) $randPrivat['marime'] === filesize($copiat) && $randPrivat2 === $randPrivat['fisier'] && ($fp2['fisiere_private'] ?? 0) === 1
    && is_file($upProba . '/woocommerce_uploads/2024/06/material.pdf'), json_encode([$fp1['fisiere_private'] ?? null, $randPrivat, $randPrivat2]));
$unu = static fn (string $sql, array $p = []): mixed => (static function () use ($db, $sql, $p): mixed {
    $q = $db->prepare($sql);
    $q->execute($p);
    $v = $q->fetchColumn();
    return $v === false ? null : $v;
})();
$idProdus = static fn (int $wc): int => (int) $unu('SELECT id FROM products WHERE wc_id = ?', [$wc]);
$idCont = static fn (int $wp): int => (int) $unu('SELECT id FROM users WHERE wp_user_id = ?', [$wp]);
$idComanda = static fn (int $wc): int => (int) $unu('SELECT id FROM orders WHERE wc_id = ?', [$wc]);
$verifica('produsele: categoria principală (id și nume), legăturile categoriilor, slug-ul, prețurile', $idProdus(5001) > 0
    && (string) $unu('SELECT category FROM products WHERE wc_id = 5001') === 'Ateliere online'
    && (int) $unu('SELECT COUNT(*) FROM product_category_links WHERE product_id = ?', [$idProdus(5002)]) === 1
    && (string) $unu('SELECT slug FROM products WHERE wc_id = 5002') === 'atelier-cu-prezenta'
    && (string) $unu('SELECT price FROM products WHERE wc_id = 5001') === '300.00' && $unu('SELECT sale_price FROM products WHERE wc_id = 5001') === null);
$verifica('afișarea magazinului scrisă în setări (magazin_wc, JSON-ul planului), citită de MagazinWc\\Setari',
    json_decode((string) $unu("SELECT `value` FROM settings WHERE `key` = 'magazin_wc'"), true) === $pl->afisare);
$hash = (string) $unu('SELECT password_hash FROM users WHERE wp_user_id = 10');
$verifica('conturile: parola WordPress se verifică la login (phpass și bcrypt WordPress 6.8), numele de utilizator, clientul Stripe, adresele',
    WordPressPassword::verify('parola-proba', $hash) && WordPressPassword::verify('parola-proba', (string) $unu('SELECT password_hash FROM users WHERE wp_user_id = 11'))
    && !WordPressPassword::verify('alta-parola', $hash) && (string) $unu('SELECT wp_login FROM users WHERE wp_user_id = 10') === 'ana.proba'
    && (string) $unu('SELECT stripe_customer_id FROM users WHERE wp_user_id = 10') === 'cus_PROBA0000000001'
    && (int) $unu('SELECT COUNT(*) FROM user_addresses WHERE user_id = ?', [$idCont(10)]) === 2
    && (int) $unu('SELECT COUNT(*) FROM metode_plata_salvate WHERE user_id = ? AND ultimele4 = ?', [$idCont(10), '4242']) === 1);
$verifica('comenzile: contul clientei, oaspetele fără cont, linia legată de produs, datele liniei, notele, rambursatul, cheia comenzii',
    (int) $unu('SELECT user_id FROM orders WHERE wc_id = 7001') === $idCont(10) && $unu('SELECT user_id FROM orders WHERE wc_id = 7002') === null
    && (int) $unu('SELECT product_id FROM order_items WHERE wc_item_id = 8003') === $idProdus(5002)
    && (int) $unu('SELECT COUNT(*) FROM order_item_meta m JOIN order_items i ON i.id = m.order_item_id WHERE i.wc_item_id = 8003') === 2
    && (int) $unu('SELECT COUNT(*) FROM order_notes WHERE order_id = ?', [$idComanda(7001)]) === 1
    && (string) $unu('SELECT wc_rambursat FROM orders WHERE wc_id = 7001') === '50.00'
    && (string) $unu('SELECT wc_order_key FROM orders WHERE wc_id = 7002') === 'wc_order_PROBAbbbbbbb2');
$verifica('cupoanele: produsele și categoria lui cu id-urile site-ului, folosirile (contul și amprenta)',
    json_decode((string) $unu("SELECT product_ids_json FROM coupons WHERE code = 'reducere10'"), true) === [$idProdus(5001), $idProdus(5002)]
    && (int) $unu("SELECT apply_only_selected_products FROM coupons WHERE code = 'reducere10'") === 1
    && (int) $unu('SELECT COUNT(*) FROM cupoane_folosiri WHERE user_id = ?', [$idCont(10)]) === 1
    && (int) $unu('SELECT COUNT(*) FROM cupoane_folosiri WHERE email_hash = ?', [hash('sha256', 'oaspete@example.invalid')]) === 1);
$verifica('coloanele TIMESTAMP au momentul WooCommerce, vara (UTC+3) și iarna (UTC+2), oricare ar fi fusul sesiunii de import',
    (int) $unu('SELECT UNIX_TIMESTAMP(created_at) FROM orders WHERE wc_id = 7001') === strtotime('2024-07-01 09:00:00 UTC')
    && (int) $unu('SELECT UNIX_TIMESTAMP(created_at) FROM orders WHERE wc_id = 7003') === strtotime('2024-01-15 10:00:00 UTC')
    && (int) $unu('SELECT UNIX_TIMESTAMP(created_at) FROM order_items WHERE wc_item_id = 8005') === strtotime('2024-01-15 10:00:00 UTC')
    && (int) $unu('SELECT UNIX_TIMESTAMP(created_at) FROM users WHERE wp_user_id = 10') === strtotime('2024-06-05 08:00:00 UTC'),
    json_encode([$unu('SELECT UNIX_TIMESTAMP(created_at) FROM orders WHERE wc_id = 7003'), strtotime('2024-01-15 10:00:00 UTC')]));
$verifica('numerotarea comenzilor noi continuă după cel mai mare număr importat (7004), rândul ei în raport',
    (string) $unu("SELECT `value` FROM settings WHERE `key` = 'order_number_next'") === '7004' && ($facut['numar_urmator'] ?? null) === 7004, json_encode($facut));
$verifica('descărcările: fișierul produsului, permisiunea legată de produs, comandă și cont, jurnalul legat de permisiune',
    (int) $unu('SELECT COUNT(*) FROM produse_fisiere WHERE product_id = ?', [$idProdus(5001)]) === 1
    && (int) $unu('SELECT order_id FROM permisiuni_descarcare WHERE wc_permission_id = 41') === $idComanda(7001)
    && (int) $unu('SELECT user_id FROM permisiuni_descarcare WHERE wc_permission_id = 41') === $idCont(10)
    && (int) $unu('SELECT COUNT(*) FROM jurnal_descarcari WHERE wc_log_id = 51') === 1);

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 4. A doua aplicare');
$numere = static fn (): string => json_encode(array_map(static fn (string $t): int => (int) $db->query('SELECT COUNT(*) FROM ' . $t)->fetchColumn(),
    ['products' => 'products', 'product_categories' => 'product_categories', 'users' => 'users', 'user_addresses' => 'user_addresses', 'orders' => 'orders',
        'order_items' => 'order_items', 'order_item_meta' => 'order_item_meta', 'order_notes' => 'order_notes', 'coupons' => 'coupons',
        'cupoane_folosiri' => 'cupoane_folosiri', 'metode_plata_salvate' => 'metode_plata_salvate', 'permisiuni_descarcare' => 'permisiuni_descarcare',
        'jurnal_descarcari' => 'jurnal_descarcari', 'produse_fisiere' => 'produse_fisiere']));
$inainte = $numere();
$wp->exec("UPDATE wp_postmeta SET meta_value = '320' WHERE post_id = 5001 AND meta_key = '_regular_price'");
$bcrypt = password_hash('parola-noua', PASSWORD_BCRYPT);
$db->prepare('UPDATE users SET password_hash = ? WHERE wp_user_id = 10')->execute([$bcrypt]);
$db->prepare("UPDATE user_addresses SET city = 'Oraș schimbat pe site' WHERE user_id = ? AND is_default = 1")->execute([$idCont(10)]);
$db->beginTransaction();
$facut2 = ScriereWooCommerce::aplica($db, PlanWooCommerce::fa($deschide()));
$db->commit();
$verifica('a doua aplicare: niciun rând nou (aceleași numere în fiecare tabel), nimic „nou” în raport', $numere() === $inainte && $facut2['produse_noi'] === 0
    && $facut2['conturi_noi'] === 0 && $facut2['comenzi_noi'] === 0 && $facut2['categorii'] === 0 && $facut2['adrese'] === 0, $inainte . ' → ' . $numere());
$verifica('a doua aplicare: prețul schimbat în WooCommerce ajunge; parola trecută pe bcrypt pe site și adresa schimbată pe site rămân',
    (string) $unu('SELECT price FROM products WHERE wc_id = 5001') === '320.00' && (string) $unu('SELECT password_hash FROM users WHERE wp_user_id = 10') === $bcrypt
    && (int) $unu("SELECT COUNT(*) FROM user_addresses WHERE user_id = ? AND city = 'Oraș schimbat pe site'", [$idCont(10)]) === 1);
// A treia aplicare: în WooCommerce un cupon a ajuns la gunoi și cardul nu mai e al Stripe (deci nu se mai importă); pe site, o folosire a
// cuponului de către o comandă a site-ului nou și o categorie redenumită la altă adresă (același nume). Fixtura pusă la loc după.
$db->prepare('INSERT INTO cupoane_folosiri (coupon_id, user_id, email_hash, order_id, created_at) VALUES (?, NULL, NULL, ?, NOW())')
    ->execute([(int) $unu("SELECT id FROM coupons WHERE code = 'reducere10'"), $idComanda(7002)]);
$db->exec("UPDATE product_categories SET slug = 'alta-adresa-proba' WHERE name = 'Ateliere online'");
$categoriiInainte = (int) $unu('SELECT COUNT(*) FROM product_categories');
$wp->exec("UPDATE wp_posts SET post_status = 'trash' WHERE ID = 5202");
$wp->exec("UPDATE wp_woocommerce_payment_tokens SET gateway_id = 'paypal' WHERE token_id = 31");
try {
    $db->beginTransaction();
    $facut3 = ScriereWooCommerce::aplica($db, PlanWooCommerce::fa($deschide()));
    $db->commit();
} finally {
    $wp->exec("UPDATE wp_posts SET post_status = 'publish' WHERE ID = 5202");
    $wp->exec("UPDATE wp_woocommerce_payment_tokens SET gateway_id = 'stripe' WHERE token_id = 31");
}
$verifica('a treia aplicare: cuponul dus la gunoi devine inactiv, cardul care nu mai e Stripe se șterge, folosirea unei comenzi a site-ului rămâne, '
    . 'categoria cu același nume (altă adresă) e refolosită', (int) $unu("SELECT is_active FROM coupons WHERE code = 'FIX20'") === 0
    && ($facut3['cupoane_inactive'] ?? 0) === 1 && ($facut3['carduri_sterse'] ?? 0) === 1 && (int) $unu('SELECT COUNT(*) FROM metode_plata_salvate') === 0
    && (int) $unu('SELECT COUNT(*) FROM cupoane_folosiri WHERE order_id IS NOT NULL') === 1
    && (int) $unu('SELECT COUNT(*) FROM cupoane_folosiri WHERE order_id IS NULL') === 2
    && (int) $unu('SELECT COUNT(*) FROM product_categories') === $categoriiInainte && $facut3['categorii'] === 0, json_encode($facut3));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 5. NU-urile');
// Fiecare caz: schimbarea, planul, apoi fixtura pusă la loc (și dacă planul aruncă).
$cuSchimbare = static function (array $instr, array $inapoi, callable $verificare) use ($wp, $deschide): mixed {
    try {
        foreach ($instr as $sql) {
            $wp->exec($sql);
        }
        return $verificare(PlanWooCommerce::fa($deschide()));
    } finally {
        foreach ($inapoi as $sql) {
            $wp->exec($sql);
        }
    }
};
$avert = static fn (PlanWooCommerce $x, string $text): bool => count(array_filter($x->avertismente, static fn (string $p): bool => str_contains($p, $text))) >= 1;
$nu = static fn (PlanWooCommerce $x, string $text): bool => count(array_filter($x->probleme, static fn (string $p): bool => str_contains($p, $text))) >= 1;
$pV = $cuSchimbare(["UPDATE wp_term_relationships SET term_taxonomy_id = 9106 WHERE object_id = 5003 AND term_taxonomy_id = 9101"],
    ['UPDATE wp_term_relationships SET term_taxonomy_id = 9101 WHERE object_id = 5003 AND term_taxonomy_id = 9106'], static fn (PlanWooCommerce $x): array
    => [$nu($x, 'produsul 5003 e de tipul „variable”'), $x->probleme]);
$verifica('un produs variabil: NU, cu id-ul lui', $pV[0], json_encode($pV[1], JSON_UNESCAPED_UNICODE));
$pS = $cuSchimbare(["UPDATE wp_wc_orders SET status = 'wc-in-livrare' WHERE id = 7003"], ["UPDATE wp_wc_orders SET status = 'wc-cancelled' WHERE id = 7003"],
    static fn (PlanWooCommerce $x): array => [$nu($x, 'comanda 7003 are starea „wc-in-livrare”'), $x->probleme]);
$verifica('o stare de comandă necunoscută: NU', $pS[0], json_encode($pS[1], JSON_UNESCAPED_UNICODE));
$pL = $cuSchimbare(["INSERT INTO wp_woocommerce_order_items (order_item_id, order_item_name, order_item_type, order_id) VALUES (8099, 'Abonament', 'subscription_line', 7002)"],
    ['DELETE FROM wp_woocommerce_order_items WHERE order_item_id = 8099'],
    static fn (PlanWooCommerce $x): array => [$nu($x, 'o linie de tipul „subscription_line”'), $x->probleme]);
$verifica('o linie de alt tip: NU', $pL[0], json_encode($pL[1], JSON_UNESCAPED_UNICODE));
$pC = $cuSchimbare(["UPDATE wp_postmeta SET meta_value = 'sign_up_fee' WHERE post_id = 5202 AND meta_key = 'discount_type'"],
    ["UPDATE wp_postmeta SET meta_value = 'fixed_cart' WHERE post_id = 5202 AND meta_key = 'discount_type'"], static fn (PlanWooCommerce $x): array
    => [$nu($x, 'cuponul 5202 are tipul „sign_up_fee”'), $x->probleme]);
$verifica('un tip de cupon necunoscut: NU', $pC[0], json_encode($pC[1], JSON_UNESCAPED_UNICODE));
$pE = $cuSchimbare(["UPDATE wp_users SET user_email = 'ANA@example.invalid' WHERE ID = 11"], ["UPDATE wp_users SET user_email = 'Ion@Example.invalid' WHERE ID = 11"],
    static fn (PlanWooCommerce $x): array => [$nu($x, 'conturile WordPress 10 și 11 au aceeași adresă'), $x->probleme]);
$verifica('două conturi cu aceeași adresă (fără majuscule): NU, cu id-urile, fără adresă', $pE[0] && !str_contains(implode(' ', $pE[1]), '@'), json_encode($pE[1], JSON_UNESCAPED_UNICODE));
$pP = $cuSchimbare(["UPDATE wp_woocommerce_payment_tokens SET gateway_id = 'paypal' WHERE token_id = 31"],
    ["UPDATE wp_woocommerce_payment_tokens SET gateway_id = 'stripe' WHERE token_id = 31"], static fn (PlanWooCommerce $x): array
    => [$avert($x, 'cardul salvat 31 e al procesatorului „paypal”') && $x->probleme === [] && $x->carduri === [], $x->avertismente]);
$verifica('un card salvat al altui procesator: sărit, cu un avertisment (nu oprește importul)', $pP[0], json_encode($pP[1], JSON_UNESCAPED_UNICODE));
$pM = $cuSchimbare(["UPDATE wp_options SET option_value = 'EUR' WHERE option_name = 'woocommerce_currency'"],
    ["UPDATE wp_options SET option_value = 'RON' WHERE option_name = 'woocommerce_currency'"], static fn (PlanWooCommerce $x): array
    => [$nu($x, 'moneda magazinului e EUR'), $x->probleme]);
$verifica('o monedă a magazinului alta decât leul: NU', $pM[0], json_encode($pM[1], JSON_UNESCAPED_UNICODE));
$pN = $cuSchimbare(["INSERT INTO wp_wc_orders_meta (order_id, meta_key, meta_value) VALUES (7002, '_order_number', '7001')"],
    ["DELETE FROM wp_wc_orders_meta WHERE order_id = 7002 AND meta_key = '_order_number'"], static fn (PlanWooCommerce $x): array
    => [$nu($x, 'comenzile 7001 și 7002 au același număr'), $x->probleme]);
$verifica('două comenzi cu același număr (un plugin de numerotare): NU, cu id-urile', $pN[0], json_encode($pN[1], JSON_UNESCAPED_UNICODE));
$pD = $cuSchimbare(["UPDATE wp_posts SET post_name = 'atelier-cu-prezenta' WHERE ID = 5003"], ["UPDATE wp_posts SET post_name = 'produs-in-ciorna' WHERE ID = 5003"],
    static fn (PlanWooCommerce $x): array => [$x->probleme === [] && $avert($x, 'produsul nepublicat 5003 avea slug-ul altui produs')
        && ($dupa = array_values(array_filter($x->produse, static fn (array $p): bool => $p['wc_id'] === 5003))[0] ?? null) !== null
        && $dupa['slug'] === 'atelier-cu-prezenta-5003', $x->avertismente]);
$verifica('o ciornă cu slug-ul unui produs publicat: primește slug-ul cu id-ul ei (avertisment), fără NU', $pD[0], json_encode($pD[1], JSON_UNESCAPED_UNICODE));
$pDp = $cuSchimbare(["UPDATE wp_posts SET post_name = 'atelier-cu-prezenta', post_status = 'publish' WHERE ID = 5003"],
    ["UPDATE wp_posts SET post_name = 'produs-in-ciorna', post_status = 'draft' WHERE ID = 5003"], static fn (PlanWooCommerce $x): array
    => [$nu($x, 'produsele 5002 și 5003 au același slug'), $x->probleme]);
$verifica('două produse publicate cu același slug: NU', $pDp[0], json_encode($pDp[1], JSON_UNESCAPED_UNICODE));
$pK = $cuSchimbare(["UPDATE wp_postmeta SET meta_value = '9999' WHERE post_id = 5201 AND meta_key = 'product_ids'",
    "UPDATE wp_postmeta SET meta_value = 'a:1:{i:0;i:9998;}' WHERE post_id = 5201 AND meta_key = 'product_categories'"],
    ["UPDATE wp_postmeta SET meta_value = '5001,5002' WHERE post_id = 5201 AND meta_key = 'product_ids'",
        "UPDATE wp_postmeta SET meta_value = 'a:1:{i:0;i:9002;}' WHERE post_id = 5201 AND meta_key = 'product_categories'"],
    static fn (PlanWooCommerce $x): array => [$avert($x, 'cuponul 5201 e legat doar de produse sau categorii care nu se importă')
        && (array_values(array_filter($x->cupoane, static fn (array $c): bool => $c['wc_id'] === 5201))[0]['is_active'] ?? null) === 0, $x->avertismente]);
$verifica('un cupon legat doar de produse și categorii care nu se importă: intră inactiv (altfel s-ar aplica întregului catalog), cu un avertisment',
    $pK[0], json_encode($pK[1], JSON_UNESCAPED_UNICODE));
$pT = $cuSchimbare(["UPDATE wp_wc_order_addresses SET state = 'BY', country = 'DE' WHERE order_id = 7002 AND address_type = 'shipping'",
    "UPDATE wp_wc_order_addresses SET state = 'B', country = 'FR' WHERE order_id = 7002 AND address_type = 'billing'"],
    ["UPDATE wp_wc_order_addresses SET state = 'IS', country = 'RO' WHERE order_id = 7002"], static fn (PlanWooCommerce $x): array
    => [($o = array_values(array_filter($x->comenzi, static fn (array $c): bool => $c['wc_id'] === 7002))[0] ?? null) !== null
        && $o['shipping_county'] === 'BY, DE' && $o['billing_county'] === 'B, FR', $o]);
$verifica('o adresă din altă țară: regiunea și țara („BY, DE”), nu un județ („B” al Franței nu e București)', $pT[0], json_encode($pT[1], JSON_UNESCAPED_UNICODE));
// Coliziunile cu site-ul: un produs, un cont, o comandă și un cupon ale site-ului (fără cheile WooCommerce) cu slug-ul, adresa, numărul și codul din WooCommerce.
$db->beginTransaction();
$db->exec("UPDATE products SET wc_id = NULL WHERE wc_id = 5002");
$db->exec("UPDATE users SET wp_user_id = NULL WHERE wp_user_id = 11");
$db->exec("UPDATE orders SET wc_id = NULL WHERE wc_id = 7003");
$db->exec("UPDATE coupons SET wc_id = NULL WHERE wc_id = 5202");
$planCol = new Plan();
$planCol->magazin = PlanWooCommerce::fa($deschide());
PlanWooCommerce::verificaSite($planCol, $db);
$db->rollBack();
$verifica('verificaSite: slug-ul de produs, adresa contului, numărul comenzii și codul cuponului deja ale altor rânduri ale site-ului: NU, cu id-urile',
    count($planCol->probleme) === 4 && !str_contains(implode(' ', $planCol->probleme), '@')
    && str_contains(implode(' ', $planCol->probleme), 'produsului WooCommerce 5002') && str_contains(implode(' ', $planCol->probleme), 'contului WordPress 11')
    && str_contains(implode(' ', $planCol->probleme), 'comenzii WooCommerce 7003') && str_contains(implode(' ', $planCol->probleme), 'cuponului WooCommerce 5202'),
    json_encode($planCol->probleme, JSON_UNESCAPED_UNICODE));
// wp-compat.json al pachetului: fără magazin_wc importul magazinului e NU; cu el, planul; --fara-magazin îl sare oricum.
$pachet = static function (string $json) use ($lucru): void {
    file_put_contents($lucru . '/pachet/wp-compat.json', $json);
    DateSite::reseteaza($lucru . '/pachet');
    WpCompat::reseteaza();
};
$pachet('{"slash_final": true}');
$planFaraWc = new Plan();
PlanWooCommerce::adauga($planFaraWc, $deschide(), []);
$pachet('{"slash_final": true, "magazin_wc": true}');
$planCuWc = new Plan();
PlanWooCommerce::adauga($planCuWc, $deschide(), []);
$planFara = new Plan();
PlanWooCommerce::adauga($planFara, $deschide(), ['magazin']);
$verifica('fără wp-compat.json → magazin_wc: NU (adoptarea doar cu --fara-magazin), nimic planificat; cu el, planul fără NU',
    $planFaraWc->magazin === null && count($planFaraWc->probleme) === 1 && str_contains($planFaraWc->probleme[0], 'cere wp-compat.json → magazin_wc')
    && $planCuWc->magazin instanceof PlanWooCommerce && $planCuWc->probleme === [], json_encode([$planFaraWc->probleme, $planCuWc->probleme], JSON_UNESCAPED_UNICODE));
$verifica('--fara-magazin: nimic planificat, un avertisment', $planFara->magazin === null && count($planFara->avertismente) === 1 && $planFara->probleme === []);

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 5b. Finalizarea comenzii pe drumul capturat (pista L): fără coș, 302 la coș, așteptat');
// Alt WordPress de probă (aceeași fixtură, plus paginile coșului, finalizării și contului), ca baza capitolului 6 să rămână neatinsă.
$dosarWpCap = $lucru . '/wp-cap';
$idsCap = wordpressProba($root, $bazaWpCap, $dosarWpCap, ['prefix' => 'wp_', 'divi4' => true]);
$wpCap = $conectare($bazaWpCap);
foreach (preg_split('/;\n/', (string) file_get_contents(__DIR__ . '/fixturi-wp/woocommerce.sql')) as $instr) {
    $instr = trim((string) preg_replace('/^--.*$/m', '', $instr));
    if ($instr !== '') {
        $wpCap->exec($instr);
    }
}
$root->exec('USE mysql');
$paginaWc = $wpCap->prepare("INSERT INTO wp_posts (post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, post_name, to_ping, pinged,"
    . " post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, post_type) VALUES ('2024-05-10 10:00:00', '2024-05-10 10:00:00', '', ?, '',"
    . " 'publish', ?, '', '', '2024-05-10 10:00:00', '2024-05-10 10:00:00', '', 0, '', 'page')");
$idPaginaWc = [];
foreach (['cos' => 'Coș', 'checkout' => 'Finalizare comandă', 'my-account' => 'Contul meu'] as $slug => $titlu) {
    $paginaWc->execute([$titlu, $slug]);
    $idPaginaWc[$slug] = (int) $wpCap->lastInsertId();
}
foreach (['woocommerce_cart_page_id' => $idPaginaWc['cos'], 'woocommerce_checkout_page_id' => $idPaginaWc['checkout'],
    'woocommerce_myaccount_page_id' => $idPaginaWc['my-account']] as $k => $v) {
    $wpCap->prepare('INSERT INTO wp_options (option_name, option_value) VALUES (?, ?)')->execute([$k, (string) $v]);
}
$wpCap->prepare("UPDATE wp_options SET option_value = ? WHERE option_name = 'active_plugins'")
    ->execute([serialize(['all-in-one-seo-pack/all_in_one_seo_pack.php', 'woocommerce/woocommerce.php'])]);
$wpCap = null;
$invCap = Inventar::citeste(SursaWordPress::deschide(ConfigWordPress::citeste($dosarWpCap)));
$dosarCap = $lucru . '/captura-checkout';
$paginiCap = [];
foreach (ListaAdrese::filtreaza(ListaAdrese::dinInventar($invCap, [], WP_PROBA_URL, 'x5'), ['pagina']) as $a) {
    if ($a['cale'] !== '/checkout/') {
        $paginiCap[] = ['cale' => $a['cale'], 'titlu' => (string) $invCap->pagini[$a['wp_id']]['titlu'], 'id' => (int) $a['wp_id']];
    }
}
capturaDiviProba($dosarCap, $paginiCap, ['url' => WP_PROBA_URL, 'nonce' => 'dddd555555', 'ua' => 'windows', 'an' => date('Y'), 'antet' => $idsCap['tb_antet'],
    'subsol' => $idsCap['tb_subsol'], 'corp404' => $idsCap['tb_corp404'], 'meniu' => [['/', 'Acasă']], 'cale404' => '/x5-inexistent/']);
// Finalizarea comenzii ca în captura unui WooCommerce fără coș: 302 la coș (sau, a doua oară, în altă parte), corpul gol.
$checkoutCapturat = static function (string $spre) use ($dosarCap): void {
    $url = WP_PROBA_URL . '/checkout/';
    $sha = hash('sha256', $url);
    @mkdir($dosarCap . '/brut/' . $sha, 0770, true);
    file_put_contents($dosarCap . '/brut/' . $sha . '/chrome-win-1.corp', '');
    file_put_contents($dosarCap . '/brut/' . $sha . '/chrome-win-1.antete', "content-type: text/html; charset=UTF-8\r\nlocation: " . WP_PROBA_URL . $spre
        . "\r\nx-redirect-by: WordPress\r\n");
    $index = (array) json_decode((string) file_get_contents($dosarCap . '/index.json'), true);
    $index['adrese'] = array_values(array_filter((array) $index['adrese'], static fn (array $a): bool => $a['cale'] !== '/checkout/'));
    $index['adrese'][] = ['fel' => 'pagina', 'cale' => '/checkout/', 'url' => $url, 'referinta' => 'brut/' . $sha . '/chrome-win-1.corp', 'status' => 302,
        'location' => WP_PROBA_URL . $spre, 'redirectionare_asteptata' => ['spre' => '/cos/', 'potrivita' => $spre === '/cos/']];
    file_put_contents($dosarCap . '/index.json', (string) json_encode($index, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    sigileazaCapturaProba($dosarCap, WP_PROBA_URL);
};
$planCapturat = static function () use ($dosarWpCap, $dosarCap): Plan {
    return ImportWordPress::planifica($dosarWpCap, WP_PROBA_URL, [new Divi4(DosarCapturi::deschide($dosarCap))], ['fara' => ['articole']],
        ['continut' => 'capturat', 'dialect' => 'divi4'])['plan'];
};
$despreCheckout = static fn (array $texte): array => array_values(array_filter($texte, static fn (string $t): bool => str_contains($t, '/checkout/')));
$checkoutCapturat('/cos/');
$pachet('{"slash_final": true, "magazin_wc": true}');
$planCap = $planCapturat();
$neimpCheckout = array_values(array_filter($planCap->neimportate, static fn (array $n): bool => $n['wp_id'] === $idPaginaWc['checkout']));
$verifica('cu magazin_wc: finalizarea comenzii (302 la coș în captură) nu se importă (o face pista L): sărită cu motivul, fără NU-ul „statusul 302”, fără '
    . 'răspunsul înghețat; coșul și contul se importă',
    ListaAdrese::checkout($invCap) === ['id' => $idPaginaWc['checkout'], 'cale' => '/checkout/', 'spre' => '/cos/']
    && !in_array($idPaginaWc['checkout'], array_column($planCap->pagini, 'wp_id'), true) && in_array($idPaginaWc['cos'], array_column($planCap->pagini, 'wp_id'), true)
    && in_array($idPaginaWc['my-account'], array_column($planCap->pagini, 'wp_id'), true)
    && count($neimpCheckout) === 1 && str_contains($neimpCheckout[0]['motiv'], 'pista L') && $neimpCheckout[0]['spre'] === null
    && $despreCheckout($planCap->probleme) === [] && array_filter($planCap->probleme, static fn (string $t): bool => str_contains($t, 'statusul 302')) === []
    && array_filter($planCap->info, static fn (string $t): bool => str_contains($t, '(/checkout/) e finalizarea comenzii WooCommerce') && str_contains($t, '302 la /cos/')) !== []
    && array_filter((array) $planCap->capturata?->raspunsuri, static fn (array $r): bool => str_starts_with((string) $r['cale'], '/checkout')) === [],
    json_encode([$neimpCheckout, $despreCheckout($planCap->probleme), array_slice($planCap->probleme, 0, 5)], JSON_UNESCAPED_UNICODE));
$pachet('{"slash_final": true}');
$planCap = $planCapturat();
$verifica('fără magazin_wc (pista L oprită): finalizarea comenzii rămâne o pagină de importat, deci NU-ul „statusul 302” de dinainte',
    in_array($idPaginaWc['checkout'], array_column($planCap->pagini, 'wp_id'), true)
    && array_filter($planCap->probleme, static fn (string $t): bool => str_contains($t, '(/checkout/) are statusul 302')) !== [],
    json_encode($despreCheckout($planCap->probleme), JSON_UNESCAPED_UNICODE));
$checkoutCapturat('/my-account/');
$pachet('{"slash_final": true, "magazin_wc": true}');
$planCap = $planCapturat();
$verifica('cu magazin_wc, dar un 302 în altă parte decât la coș: nu e redirecționarea așteptată, deci NU-ul de dinainte',
    in_array($idPaginaWc['checkout'], array_column($planCap->pagini, 'wp_id'), true)
    && array_filter($planCap->probleme, static fn (string $t): bool => str_contains($t, '(/checkout/) are statusul 302')) !== [],
    json_encode($despreCheckout($planCap->probleme), JSON_UNESCAPED_UNICODE));
$planCap = null;
$invCap = null;

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 6. Baza WordPress neatinsă');
$w = null;
$wLegacy = null;
gc_collect_cycles();
// Prețul schimbat de test la cap. 4, pus la loc; toate celelalte schimbări ale testului s-au pus la loc singure. Sumele de după copia
// postărilor (cap. 2), în fiecare tabel: importul n-a scris nimic în baza WordPress, nici în postările și meta pe care le citește.
$wp->exec("UPDATE wp_postmeta SET meta_value = '300' WHERE post_id = 5001 AND meta_key = '_regular_price'");
$schimbate = array_keys(array_diff_assoc($sumeWp(), $inainteWp));
$verifica('CHECKSUM TABLE: fiecare tabel WordPress (și wp_posts, wp_postmeta, wp_wc_orders…) ca după copia postărilor; importul n-a scris nimic',
    $schimbate === [], json_encode($schimbate));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 7. Scriptul importului, cap-coadă');
file_put_contents($lucru . '/pachet/wp-compat.json', '{"slash_final": true, "magazin_wc": true}');
$preludiu = $lucru . '/preludiu.php';
file_put_contents($preludiu, "<?php\ndefine('PLATFORMA_SITE_DIR', " . var_export($lucru . '/site', true) . ");\n");
$script = static function (array $arg) use ($radacina, $preludiu, $dosarWp, $bazaSite, $lucru): array {
    $pr = proc_open(array_merge([$radacina . '/tools/dev/php.sh', '-d', 'auto_prepend_file=' . $preludiu, 'scripts/importa-wordpress.php', '--wp=' . $dosarWp,
        '--fara-articole'], $arg), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina,
        array_merge(getenv(), ['CMS_DEV_DB' => $bazaSite, 'SITE_DATE_DOSAR' => $lucru . '/pachet', 'CMS_DEV_LICENTA_DOSAR' => $lucru . '/licenta']));
    $out = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
    fclose($pipe[1]);
    fclose($pipe[2]);
    return [proc_close($pr), $out];
};
// Restul ieșirii scriptului (WordPress-ul de probă „Pensiunea Probă”, „Google Analytics”) are cuvintele „Probă” și „Ana”: aici numele întregi.
$secreteScript = array_merge(array_values(array_diff($secrete, ['Ana', 'Probă'])), ['Ana Probă', 'Ion Probă', 'Firma Probă', 'Admin Probă']);
[$codP, $outP] = $script(['--plan']);
$verifica('--plan: codul 0, rândul magazinului cu numerele lui (comenzile din HPOS), informațiile conturilor și ciornei, nicio adresă, niciun nume, jeton sau hash',
    $codP === 0 && str_contains($outP, 'magazin (WooCommerce): produse 3 (categorii 3, fișiere 1); conturi 3 (carduri salvate 1); comenzi 3 (linii 3, note 2); cupoane 2')
    && str_contains($outP, 'comenzile din tabelele HPOS') && str_contains($outP, 'magazin (WooCommerce): comenzi în ciornă sau la gunoi, nu se importă: 1')
    && $scapate($secreteScript, $outP) === [], $outP);
[$codA, $outA] = $script(['--aplica', '--fara-media']);
$verifica('--aplica după scrierea de mai sus: codul 0, nimic nou (produse, conturi, comenzi), nicio adresă în ieșire', $codA === 0
    && str_contains($outA, 'magazin (WooCommerce): 3 produse (0 noi, 0 categorii noi') && str_contains($outA, '3 conturi (0 noi, 0 adrese')
    && str_contains($outA, '3 comenzi (0 noi') && str_contains($outA, 'numerotarea comenzilor noi continuă de la 7004') && $scapate($secreteScript, $outA) === [], $outA);
[$codF, $outF] = $script(['--plan', '--fara-magazin']);
$verifica('--fara-magazin: partea sărită (avertismentul ei), niciun rând al magazinului', $codF === 0 && !str_contains($outF, 'magazin (WooCommerce): produse')
    && str_contains($outF, 'NU se importă (ai ales --fara-magazin)'), $outF);
file_put_contents($lucru . '/pachet/wp-compat.json', '{"slash_final": true}');
[$codW, $outW] = $script(['--plan']);
$verifica('--plan pe un pachet fără magazin_wc: NU-ul magazinului, cu --fara-magazin ca ieșire', $codW !== 0
    && str_contains($outW, 'importul magazinului cere wp-compat.json → magazin_wc'), $outW);

$scrie('');
$scrie('Rezultat: ' . $trecute . ' trecute, ' . $esuate . ' eșuate');
exit($esuate === 0 ? 0 : 1);
