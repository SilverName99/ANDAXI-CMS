<?php

declare(strict_types=1);

/**
 * Testele pluginului `cadouri_checkout` (cerut de proprietar pe 2 dec 2026; docs/PLUGINURI.md, „Cadouri în Checkout”; poarta
 * G-cadouri), cu serverul de dezvoltare, pe baza de test cu datele demo și cadouri inventate:
 *
 *   tools/dev/php.sh tools/dev/test-cadouri.php                 # A–G (și M)
 *   tools/dev/php.sh tools/dev/test-cadouri.php --fara-browser  # fără partea F (Chromium)
 *
 * A. Fără server: baza pragului (cu cupon, puncte, TVA adăugat, fără transport), pragul la bani întregi, textele curățate,
 *    formularul adminului (refuzurile), stocul (produsul de pe site: bifa „epuizat”, stocul din ERP știut; codul din ERP: doar
 *    stocul din ERP, necunoscut = nu se arată), perioada, ordinea.
 * B. Adminul: lista goală, salvarea fără jeton refuzată, refuzurile formularului (fără nume, fără conținut, cod ERP greșit, poza
 *    din afara galeriei), cadourile salvate (și cu un produs inactiv), numele cu HTML scăpat, „stoc necunoscut — nu se afișează”
 *    la codul din ERP, previzualizarea cardurilor, ștergerea, jurnalul adminilor.
 * C. Coșul și checkout-ul: cuponul mutat în „Sumar comandă”, cardurile (deblocat, blocate cu lacăt și „Mai adaugă X lei”, pragul
 *    socotit după cupon), alegerea (formularul și JSON), schimbarea, renunțarea, refuzurile (blocat, oprit, din afara perioadei,
 *    șters, două cadouri, jetonul lipsă), scoaterea singură sub prag și la stoc epuizat (cu nota), cadoul fără stoc ascuns,
 *    codul din ERP cu stoc știut (arătat) și necunoscut (ascuns), alegerea compactă din checkout.
 * D. Comanda: liniile cadoului la 0 („(Cadou)”, codul din ERP), totalurile, TVA-ul și suma de plată identice cu aceeași comandă
 *    fără cadou, la ramburs, OP, EuPlătesc (suma din formularul semnat), Stripe și BT (totalul comenzii); verificarea din nou
 *    la plasare (sub prag, oprit între timp: întors în coș, nicio comandă); emailul „Comandă nouă”, contul clientului, Admin →
 *    Comenzi (cadoul arătat, produsele needitabile, refuzul serverului), payload-ul ERP (`cadou: true`, prețul 0, codul).
 * D2. Cu pachetele cu „Stoc din produsele componente” (pluginul pachete_produse): un pachet bifat dat cadou are stocul după
 *    produsele lui (nu după fișa lui), din care se scade și ce ia coșul (și prin pachetele bifate din coș); pragul socotește
 *    prețul pachetului din coș; comanda cu pachetul cumpărat și cadoul-pachet: conținutul fixat pe amândouă liniile, iar
 *    payload-ul ERP are pachetul cu `faraMiscareStoc` și produsele lui sub el (`parinteLinie`), cadoul cu `cadou` pe linia
 *    pachetului și pe produsele lui.
 * M. Mărimile dintr-un cadou: coloana „Variantă (mărime)” (refuzul unei mărimi greșite), stocul pe mărime (doar mărimile cu stoc pe
 *    toate rândurile lor, cu rândul fără mărime; nicio mărime cu stoc = cadoul ascuns; stocul din ERP și ce ia coșul), fereastra
 *    mărimilor, alegerea (fără mărime, mărime fără stoc, inventată, două odată: refuzate; fără JavaScript ?cadou_marimi=), scoaterea
 *    singură, comanda (doar liniile mărimii, „mărimea X (Cadou)”, cadou_nume, cadou_varianta), payload-ul ERP de aceeași formă,
 *    verificarea la plasare; checkout-ul compact (ales cu „Modifică”, „Alege cadoul”, „Mai adaugă X ca să primești un cadou”,
 *    fereastra în doi pași, ?cadouri=alege; ?cadou_marimi[]= ca listă: nicio fereastră, niciun avertisment PHP); textele din Marketing → Cadouri (jetonul, HTML scăpat, {cadou}, {suma}, golite = de azi).
 * E. Pluginul oprit și „se oprește”: coșul, checkout-ul și comanda octet cu octet ca fără plugin (cu cadouri în bază și o alegere
 *    rămasă în sesiune), POST /cos/cadou 404, adminul 403; pornit fără niciun cadou: coșul identic cu cel cu pluginul oprit.
 * F. În Chromium (tools/dev/cadouri-browser.cjs), desktop 1366 px și telefon 390 px: cuponul în sumar, cardurile blocate cu
 *    lacăt, clicul care alege (fără reîncărcare), pe telefon cadourile înaintea sumarului, ținte de atingere mari, fără
 *    derulare laterală; checkout-ul; editorul din admin (și salvarea unui cadou existent, cu previzualizarea în formular); comanda
 *    din admin. Capturile în $CMS_DEV_DIR/cadouri/
 *    (sau CMS_DEV_CAPTURI_CADOURI).
 * G. Curățenia: toată baza (fiecare tabel) e pusă la loc, verificat cu CHECKSUM TABLE; licența „toate”, cache-ul paginilor și
 *    sesiunile; jurnalul PHP fără avertismente noi.
 *
 * Raportul: $CMS_DEV_DIR/test-cadouri-raport.txt. Cod de ieșire 0 doar dacă totul a trecut.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
require_once $radacina . '/bootstrap.php';
require_once __DIR__ . '/lib/salvari-admin.php';

use App\Support\CadouriCheckout;
use App\Support\Database;
use App\Support\Paths;
use App\Support\ResponseCache;

$faraBrowser = in_array('--fara-browser', $argv, true);
$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$fisierRaport = $dosarDev . '/test-cadouri-raport.txt';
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
$scrie('Test pluginul cadouri_checkout ANDAXI-CMS — ' . date('Y-m-d H:i:s') . ', PHP ' . PHP_VERSION);

// ── A. Fără server ───────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== A. Regulile, fără server');
$verifica('baza pragului: produsele cu TVA, minus cupon și puncte, plus TVA-ul adăugat, fără transport',
    CadouriCheckout::bazaPrag(['subtotal' => 200.0, 'discount' => 20.0, 'points_discount' => 5.0, 'vat_additional' => 0.0, 'shipping' => 19.0]) === 175.0
    && CadouriCheckout::bazaPrag(['subtotal' => 100.0, 'discount' => 0.0, 'vat_additional' => 21.0, 'shipping' => 19.0]) === 121.0
    && CadouriCheckout::bazaPrag(['subtotal' => 10.0, 'discount' => 30.0]) === 0.0);
$verifica('pragul la bani întregi: 99,995 nu atinge 100; 100,00 da; 0 e deblocat de orice coș',
    !CadouriCheckout::deblocat(99.994, 100.0) && CadouriCheckout::deblocat(100.0, 100.0) && CadouriCheckout::deblocat(0.0, 0.0));
$verifica('sumele în lei, cu virgulă („Mai adaugă 45,00 lei”)', CadouriCheckout::lei(45.0) === '45,00 lei' && CadouriCheckout::lei(1234.5) === '1.234,50 lei');
$verifica('textele: fără caractere de control și separatori de rând, tăiate', CadouriCheckout::text("a\x00b\u{2028}c\n d", 160) === 'a b c d'
    && mb_strlen(CadouriCheckout::text(str_repeat('ă', 400), 160)) === 160);
$verifica('câmpul de dată: datetime-local sau nimic', CadouriCheckout::dinCamp('2026-12-24T18:30') === '2026-12-24 18:30:00'
    && CadouriCheckout::dinCamp('ieri') === null && CadouriCheckout::dinCamp('') === null);
$verifica('starea în listă: activ, programat, încheiat, oprit', CadouriCheckout::stareAdmin(['activ' => 1], '2026-12-02 10:00:00') === 'activ'
    && CadouriCheckout::stareAdmin(['activ' => 1, 'valabil_de' => '2026-12-05 00:00:00'], '2026-12-02 10:00:00') === 'programat'
    && CadouriCheckout::stareAdmin(['activ' => 1, 'valabil_pana' => '2026-12-01 00:00:00'], '2026-12-02 10:00:00') === 'incheiat'
    && CadouriCheckout::stareAdmin(['activ' => 0], '2026-12-02 10:00:00') === 'oprit');
$verifica('numele liniei de cadou: „(Cadou)” la capăt, în 190 de caractere', CadouriCheckout::numeLinie('Ceai Demo') === 'Ceai Demo (Cadou)'
    && mb_strlen(CadouriCheckout::numeLinie(str_repeat('x', 300))) <= 190);

// ── Serverul și baza ─────────────────────────────────────────────────────────────────────────────────────────────────
$port = (int) (getenv('CMS_DEV_PORT') ?: '8701');
$baza = 'http://127.0.0.1:' . $port;
$browser = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
$cerere = static function (string $metoda, string $cale, ?string $jar = null, array|string $date = [], array $antete = []) use ($baza, $browser): array {
    $primite = [];
    $c = curl_init($baza . $cale);
    $date0 = ['user-agent' => 'User-Agent: ' . $browser, 'accept' => 'Accept: text/html,application/xhtml+xml,*/*;q=0.8'];
    foreach ($antete as $antet) {
        unset($date0[strtolower(trim(explode(':', $antet, 2)[0]))]);
    }
    curl_setopt_array($c, [
        CURLOPT_CUSTOMREQUEST => $metoda, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOPROXY => '*',
        CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => array_merge(array_values($date0), $antete),
        CURLOPT_HEADERFUNCTION => static function ($c, string $linie) use (&$primite): int {
            if (str_contains($linie, ':')) {
                [$nume, $valoare] = explode(':', $linie, 2);
                $primite[strtolower(trim($nume))] = trim($valoare);
            }
            return strlen($linie);
        },
    ]);
    if ($metoda === 'POST') {
        curl_setopt($c, CURLOPT_POSTFIELDS, is_string($date) ? $date : http_build_query($date));
    }
    if ($jar !== null) {
        curl_setopt($c, CURLOPT_COOKIEFILE, $jar);
        curl_setopt($c, CURLOPT_COOKIEJAR, $jar);
    }
    $corp = (string) curl_exec($c);
    $cod = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    return ['cod' => $cod, 'antete' => $primite, 'corp' => $corp];
};
$amPornitServerul = false;
if ($cerere('GET', '/health')['cod'] !== 200) {
    exec(escapeshellarg($radacina . '/tools/dev/server.sh') . ' 2>&1', $iesire, $codServer);
    if ($codServer !== 0) {
        $scrie('EROARE: serverul nu pornește: ' . implode(' ', $iesire));
        exit(1);
    }
    $amPornitServerul = true;
}
$app = require $radacina . '/config/app.php';
$db = Database::connection((array) $app['db']);
if (!$db instanceof PDO || (int) $db->query('SELECT COUNT(*) FROM products WHERE deleted_at IS NULL AND is_active = 1')->fetchColumn() < 10) {
    $scrie('EROARE: baza de test nu are datele demo; rulează întâi tools/dev/instaleaza.sh');
    exit(1);
}
if (!CadouriCheckout::disponibil($db)) {
    $scrie('EROARE: baza nu are tabelele migrării cadouri_checkout/0087 (tools/dev/php.sh scripts/migreaza.php --aplica)');
    exit(1);
}
$unu = static function (string $sql, array $param = []) use ($db): string {
    $stmt = $db->prepare($sql);
    $stmt->execute($param);
    $valoare = $stmt->fetchColumn();
    return $valoare === false || $valoare === null ? '' : (string) $valoare;
};

// Instantaneul întregii baze: fiecare tabel, pus la loc la final și verificat cu CHECKSUM TABLE.
$tabeleBaza = [];
foreach ($db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
    ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN) as $tabel) {
    $chei = $db->prepare("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND CONSTRAINT_NAME = 'PRIMARY'");
    $chei->execute(['t' => $tabel]);
    $coloaneCheie = $chei->fetchAll(PDO::FETCH_COLUMN);
    $tabeleBaza[] = ['tabel' => (string) $tabel, 'unde' => '1 = 1', 'cheie' => count($coloaneCheie) === 1 ? (string) $coloaneCheie[0] : null];
}
$sumeBaza = static function () use ($db, $tabeleBaza): array {
    $sume = [];
    $lista = implode(', ', array_map(static fn (array $t): string => '`' . $t['tabel'] . '`', $tabeleBaza));
    foreach ($db->query('CHECKSUM TABLE ' . $lista)->fetchAll(PDO::FETCH_NUM) as $rand) {
        $sume[(string) $rand[0]] = (string) $rand[1];
    }
    return $sume;
};
$instantaneu = salvari_instantaneu($db, $tabeleBaza);
$sumeInainte = $sumeBaza();
$sesiuniInainte = glob(Paths::stocare('sessions') . '/sess_*') ?: [];
$mailuriInainte = glob($dosarDev . '/mail/*') ?: [];
$cacheErp = Paths::stocare('cache/erp-stock.json');
$cacheErpInainte = is_file($cacheErp) ? (string) file_get_contents($cacheErp) : null;
$fisierErori = $dosarDev . '/php-erori.log';
$pozitieErori = is_file($fisierErori) ? (int) filesize($fisierErori) : 0;
$parolaAdmin = trim((string) @file_get_contents($dosarDev . '/admin-parola.txt'));
$adminEmail = (string) (getenv('CMS_DEV_ADMIN_EMAIL') ?: 'admin@exemplu.ro');
$jarAdmin = $dosarDev . '/test-cadouri-admin-' . getmypid() . '.txt';
$jar = $dosarDev . '/test-cadouri-cos-' . getmypid() . '.txt';
$licentaSchimbata = false;

$puneLaLoc = static function () use (&$licentaSchimbata, $db, $tabeleBaza, $instantaneu, $radacina, $jarAdmin, $jar, $sesiuniInainte,
    $amPornitServerul, $mailuriInainte, $dosarDev, $cacheErp, $cacheErpInainte): void {
    if ($licentaSchimbata) {
        exec(escapeshellarg($radacina . '/tools/dev/php.sh') . ' ' . escapeshellarg($radacina . '/tools/dev/licenta.php') . ' toate >/dev/null 2>&1');
        $licentaSchimbata = false;
    }
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
    salvari_pune_la_loc($db, $tabeleBaza, $instantaneu);
    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    ResponseCache::purgePageCache();
    \App\Support\ErpStock::flush();
    if ($cacheErpInainte !== null) {
        @file_put_contents($cacheErp, $cacheErpInainte);
    }
    foreach (array_diff(glob(Paths::stocare('sessions') . '/sess_*') ?: [], $sesiuniInainte) as $sesiune) {
        @unlink($sesiune);
    }
    foreach (array_diff(glob($dosarDev . '/mail/*') ?: [], $mailuriInainte) as $mail) {
        @unlink($mail);
    }
    @unlink($jarAdmin);
    @unlink($jar);
    if ($amPornitServerul) {
        exec(escapeshellarg($radacina . '/tools/dev/server.sh') . ' --opreste >/dev/null 2>&1');
    }
};
register_shutdown_function(static function () use ($puneLaLoc): void {
    $puneLaLoc();
});
$licenta = static function (string ...$argumente) use ($radacina, &$licentaSchimbata): bool {
    exec(escapeshellarg($radacina . '/tools/dev/php.sh') . ' ' . escapeshellarg($radacina . '/tools/dev/licenta.php') . ' '
        . implode(' ', array_map('escapeshellarg', $argumente)) . ' 2>&1', $iesire, $cod);
    $licentaSchimbata = $argumente !== ['toate'];
    ResponseCache::purgePageCache();
    return $cod === 0;
};
$flash = static function (string $html): string {
    return preg_match('#<div class="adm-mesaj [^"]*" id="ax-mesaj-(?:succes|eroare)"[^>]*>(.*?)</div>\s*</div>#s', $html, $m) === 1
        ? trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8')) : '';
};
$csrf = static fn (string $html): string => preg_match('/name="_csrf" value="([^"]+)"/', $html, $m) === 1 ? $m[1] : '';
$jetonCadou = static fn (string $html): string => preg_match('/name="jeton" value="([a-f0-9]{32})"/', $html, $m) === 1 ? $m[1] : '';
$setare = static function (string $cheie, string $valoare) use ($db): void {
    $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
        ->execute(['k' => $cheie, 'v' => $valoare]);
};
// Cardurile din pagina coșului: id => ['blocat' => bool, 'lipsa' => text, 'ales' => bool].
$carduri = static function (string $html): array {
    $out = [];
    if (preg_match_all('#<(button|div) [^>]*class="cadouri__card([^"]*)"[^>]*data-cadou="(-?\d+)"[^>]*>(.*?)</\1>#s', $html, $m, PREG_SET_ORDER) > 0) {
        foreach ($m as $card) {
            preg_match('#data-cadou-lipsa>([^<]*)<#', $card[4], $lipsa);
            $out[(int) $card[3]] = ['blocat' => str_contains($card[2], 'is-blocat'), 'ales' => str_contains($card[2], 'is-ales'),
                'lipsa' => trim(html_entity_decode($lipsa[1] ?? '', ENT_QUOTES, 'UTF-8')), 'lacat' => str_contains($card[4], 'cadouri__lacat')];
        }
    }
    return $out;
};

if (!$licenta('toate')) {
    $scrie('EROARE: licența „toate” nu s-a pus');
    exit(1);
}
$licentaSchimbata = false;
// Livrarea fără curier live și fără prag atins (transportul se vede, dar nu intră în baza pragului), fără ERP și fără plăți cu cardul.
foreach (['shipping_fixed_enabled' => '0', 'fan_live_tariff_enabled' => '0', 'shipping_free_province' => '500', 'shipping_cost_province' => '19',
    'shipping_free_bucharest' => '500', 'shipping_cost_bucharest' => '12', 'shipping_include_coupons' => '1', 'erp_enabled' => '0',
    'erp_stock_enabled' => '0', 'stripe_enabled' => '0', 'bt_ipay_enabled' => '0', 'euplatesc_enabled' => '0'] as $cheie => $valoare) {
    $setare($cheie, $valoare);
}
foreach (['new_order'] as $tipMail) {
    $setare(\App\Support\OrderMailer::templateRecipientModeKey($tipMail), 'customer');
}

// Produsele testului: trei produse active fără reducere, unul inactiv (dat doar cadou) și unul cu cod ERP.
$faraReducere = ' AND (sale_price IS NULL OR sale_price <= 0 OR sale_price >= price) AND COALESCE(bbd_enabled, 0) = 0'
    . " AND (sale_price_periods_json IS NULL OR sale_price_periods_json IN ('', '[]')) AND COALESCE(preorder_enabled, 0) = 0";
$active = array_map('intval', $db->query('SELECT id FROM products WHERE deleted_at IS NULL AND is_active = 1 AND out_of_stock = 0 AND slug <> ""'
    . $faraReducere . ' ORDER BY id LIMIT 3')->fetchAll(PDO::FETCH_COLUMN));
[$pCos, $pCadou1, $pCadou2] = $active;
$db->prepare('UPDATE products SET price = 50.00, sale_price = NULL, vat_percent = 21, vat_included = 1, free_shipping = 0 WHERE id = :id')->execute(['id' => $pCos]);
$db->prepare("INSERT INTO products (name, slug, sku, price, is_active, out_of_stock, stock, short_description) VALUES
    ('Mostră demo inactivă', 'mostra-demo-inactiva-cadou', 'DEMO-MOSTRA-CADOU', 9.00, 0, 0, 0, 'Dată doar cadou')")->execute();
$pInactiv = (int) $db->lastInsertId();
$numeCos = $unu('SELECT name FROM products WHERE id = :id', ['id' => $pCos]);

// ── B. Adminul ─────────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== B. Adminul');
$r = $cerere('POST', '/admin/login', $jarAdmin, ['email' => $adminEmail, 'password' => $parolaAdmin]);
$verifica('logarea administratorului general', $r['cod'] === 302, (string) $r['cod']);
$lista = $cerere('GET', '/admin/cadouri', $jarAdmin);
$verifica('Marketing → Cadouri: lista goală, cu „Cadou nou” și intrarea din meniu', $lista['cod'] === 200 && str_contains($lista['corp'], 'Niciun cadou încă')
    && str_contains($lista['corp'], 'href="/admin/cadouri/nou"') && str_contains($lista['corp'], 'href="/admin/cadouri"'), (string) $lista['cod']);
$formular = $cerere('GET', '/admin/cadouri/nou', $jarAdmin);
$jeton = $csrf($formular['corp']);
$verifica('formularul unui cadou nou: jetonul, produsele (și cel inactiv, marcat), galeria, rândurile conținutului', $formular['cod'] === 200 && $jeton !== ''
    && str_contains($formular['corp'], 'value="' . $pInactiv . '"') && str_contains($formular['corp'], '(inactiv)')
    && str_contains($formular['corp'], 'name="continut_tip[]"') && str_contains($formular['corp'], 'data-cadou-poze'), (string) $formular['cod']);
$pozaGalerie = $unu("SELECT image_url FROM gallery_images WHERE image_url <> '' ORDER BY id LIMIT 1");
$camp = static fn (array $extra, array $continut) => http_build_query(array_merge(['_csrf' => $jeton, 'id' => '0', 'nume' => 'Ceai Demo cadou',
    'descriere' => 'Un ceai din partea noastră', 'prag' => '50', 'ordine' => '1', 'activ' => '1', 'valabil_de' => '', 'valabil_pana' => '',
    'imagine' => ''], $extra)) . '&' . implode('&', array_map(static fn (array $a): string => implode('&', array_map(
    static fn (string $camp, mixed $valoare): string => rawurlencode($camp . '[]') . '=' . rawurlencode((string) $valoare),
    ['continut_tip', 'continut_produs', 'continut_cod', 'continut_nume', 'continut_cantitate'], $a)), $continut));
$numar = static fn (): int => (int) $db->query('SELECT COUNT(*) FROM cadouri')->fetchColumn();
$r = $cerere('POST', '/admin/cadouri/salveaza', $jarAdmin, $camp(['_csrf' => ''], [['produs', $pCadou1, '', '', '1']]));
$verifica('salvarea fără jetonul formularului: refuzată, nimic scris', $r['cod'] === 302 && $numar() === 0, (string) $r['cod']);
$refuzuri = [
    'fără nume' => [['nume' => ''], [['produs', $pCadou1, '', '', '1']], 'Scrie numele cadoului'],
    'fără conținut' => [[], [], 'Adaugă cel puțin un produs'],
    'cod ERP cu caractere nepermise' => [[], [['erp', '', 'X<script>', 'Mostră', '1']], 'Codul din ERP'],
    'cod ERP fără nume' => [[], [['erp', '', 'DEMO-ERP-1', '', '1']], 'Scrie numele produsului'],
    'pragul negativ' => [['prag' => '-5'], [['produs', $pCadou1, '', '', '1']], 'Pragul trebuie'],
    'perioada întoarsă' => [['valabil_de' => '2026-12-20T10:00', 'valabil_pana' => '2026-12-10T10:00'], [['produs', $pCadou1, '', '', '1']], 'se termină înainte'],
    'poza din afara galeriei' => [['imagine' => 'javascript:alert(1)'], [['produs', $pCadou1, '', '', '1']], 'nu e în galerie'],
    'cantitatea 0' => [[], [['produs', $pCadou1, '', '', '0']], 'Cantitatea fiecărui produs'],
];
foreach ($refuzuri as $nume => [$extra, $continut, $text]) {
    $r = $cerere('POST', '/admin/cadouri/salveaza', $jarAdmin, $camp($extra, $continut));
    $verifica('refuzat (422, mesajul, nimic scris): ' . $nume, $r['cod'] === 422 && str_contains($r['corp'], $text) && $numar() === 0,
        $r['cod'] . ' ' . mb_substr(strip_tags((string) preg_replace('#<(script|style)[^>]*>.*?</\1>#s', '', $r['corp'])), 0, 200));
}
// Cele patru cadouri: deblocat la 50 lei, „Set mostre demo” la 150 (două produse, unul inactiv), unul la 300 cu numele în HTML
// (scăpat), unul doar cu un cod din ERP (stoc necunoscut fără ERP: ascuns).
$salveaza = static function (array $extra, array $continut) use ($cerere, $jarAdmin, $camp, $db): int {
    $r = $cerere('POST', '/admin/cadouri/salveaza', $jarAdmin, $camp($extra, $continut));
    return $r['cod'] === 302 && preg_match('#/admin/cadouri/(\d+)$#', (string) ($r['antete']['location'] ?? ''), $m) === 1 ? (int) $m[1] : 0;
};
$c1 = $salveaza(['imagine' => $pozaGalerie], [['produs', $pCadou1, '', '', '1']]);
$c2 = $salveaza(['nume' => 'Set mostre demo', 'prag' => '150', 'ordine' => '2', 'descriere' => 'Două mostre'],
    [['produs', $pCadou2, '', '', '1'], ['produs', $pInactiv, '', '', '2']]);
$c3 = $salveaza(['nume' => 'Cutie <b>demo</b> & "cadou"', 'prag' => '300', 'ordine' => '3', 'descriere' => '<script>alert("x")</script>'],
    [['produs', $pCadou1, '', '', '2']]);
$c4 = $salveaza(['nume' => 'Mostră din ERP', 'prag' => '10', 'ordine' => '4'], [['erp', '', 'DEMO-ERP-CADOU', 'Mostră ERP demo', '1']]);
$verifica('cele patru cadouri salvate (unul cu poza din galerie, unul cu un produs inactiv, unul doar cu un cod din ERP)',
    $c1 > 0 && $c2 > 0 && $c3 > 0 && $c4 > 0 && $unu('SELECT imagine FROM cadouri WHERE id = :id', ['id' => $c1]) === $pozaGalerie
    && $unu('SELECT COUNT(*) FROM cadouri_continut WHERE cadou_id = :id', ['id' => $c2]) === '2'
    && $unu('SELECT cod_erp FROM cadouri_continut WHERE cadou_id = :id', ['id' => $c4]) === 'DEMO-ERP-CADOU', "$c1 $c2 $c3 $c4 "
    . json_encode([$unu('SELECT imagine FROM cadouri WHERE id = :id', ['id' => $c1]), $pozaGalerie,
        $unu('SELECT COUNT(*) FROM cadouri_continut WHERE cadou_id = :id', ['id' => $c2]), $pInactiv]));
$editor = $cerere('GET', '/admin/cadouri/' . $c4, $jarAdmin);
$verifica('editorul codului din ERP: „stoc necunoscut — nu se afișează” (fără stocul din ERP)', $flash($editor['corp']) === 'Cadoul a fost salvat.'
    && str_contains($editor['corp'], 'data-cadou-stoc="necunoscut"') && str_contains($editor['corp'], 'stoc necunoscut — nu se afișează'), $flash($editor['corp']));
$editor = $cerere('GET', '/admin/cadouri/' . $c3, $jarAdmin);
$verifica('numele și descrierea cu HTML: scăpate în editor, în previzualizare și în listă (niciun <script> scris de admin)',
    str_contains($editor['corp'], 'Cutie &lt;b&gt;demo&lt;/b&gt; &amp; &quot;cadou&quot;') && !str_contains($editor['corp'], '<script>alert("x")')
    && str_contains($editor['corp'], 'data-cadou-previzualizare'), '');
// Regresia din 2 dec: previzualizarea din editor nu are formularul ei (un <form> în <form> închidea formularul editorului înaintea
// butonului „Salvează cadoul”); fără jetonul site-ului în admin. Partea F salvează și din browser.
$formularEditor = preg_match('#<form method="post" action="/admin/cadouri/salveaza"[^>]*id="cadou-formular"[^>]*>(.*?)</form>#s', $editor['corp'], $m) === 1
    ? $m[1] : '';
$verifica('editorul cu previzualizare: un singur formular până la „Salvează cadoul” (previzualizarea fără <form> și fără jetonul coșului)',
    str_contains($formularEditor, 'data-cadou-previzualizare') && str_contains($formularEditor, '>Salvează cadoul</button>')
    && !str_contains($formularEditor, '<form') && !str_contains($formularEditor, 'name="jeton"'), mb_substr($formularEditor, -300));
$lista = $cerere('GET', '/admin/cadouri', $jarAdmin);
$verifica('lista: patru rânduri, starea, pragul în lei, „stoc necunoscut” la codul din ERP, previzualizarea cardurilor (codul ERP lipsește din ea)',
    substr_count($lista['corp'], '<tr data-cadou=') === 4 && str_contains($lista['corp'], 'Activ acum') && str_contains($lista['corp'], '150,00 lei')
    && str_contains($lista['corp'], 'stoc necunoscut — nu se afișează') && str_contains($lista['corp'], 'data-cadouri-previzualizare')
    && !str_contains($lista['corp'], '<script>alert("x")') && !isset($carduri($lista['corp'])[$c4]) && count($carduri($lista['corp'])) === 3,
    json_encode($carduri($lista['corp'])));
$verifica('previzualizarea la pragul cel mai mic de pe site: primul deblocat, celelalte blocate',
    ($carduri($lista['corp'])[$c1]['blocat'] ?? true) === false && ($carduri($lista['corp'])[$c2]['blocat'] ?? false) === true);
$verifica('jurnalul activității adminilor: „cadou_salvat”', (int) $unu("SELECT COUNT(*) FROM admin_activity_log WHERE action = 'cadou_salvat'") >= 4);
$cTemp = $salveaza(['nume' => 'De șters', 'prag' => '1'], [['produs', $pCadou1, '', '', '1']]);
$editorTemp = $cerere('GET', '/admin/cadouri/' . $cTemp, $jarAdmin);
$r = $cerere('POST', '/admin/cadouri/' . $cTemp . '/sterge', $jarAdmin, ['_csrf' => $csrf($editorTemp['corp'])]);
$verifica('ștergerea (cu jetonul): cadoul și conținutul lui', $r['cod'] === 302 && $unu('SELECT COUNT(*) FROM cadouri WHERE id = :id', ['id' => $cTemp]) === '0'
    && $unu('SELECT COUNT(*) FROM cadouri_continut WHERE cadou_id = :id', ['id' => $cTemp]) === '0', (string) $r['cod']);
$r = $cerere('POST', '/admin/cadouri/' . $c1 . '/sterge', $jarAdmin, ['_csrf' => '']);
$verifica('ștergerea fără jeton: refuzată', $unu('SELECT COUNT(*) FROM cadouri WHERE id = :id', ['id' => $c1]) === '1');

// ── C. Coșul și checkout-ul ────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== C. Coșul și checkout-ul');
$umple = static function (int $cantitate) use ($cerere, $jar, $pCos): void {
    @unlink($jar);
    $cerere('POST', '/cos/adauga/' . $pCos, $jar, ['quantity' => (string) $cantitate]);
};
$sumar = static fn (): array => (array) json_decode($cerere('GET', '/api/cart/summary', $jar, [], ['Accept: application/json'])['corp'], true);
$alege = static function (string|array $cadou, ?string $jeton = null, bool $json = true) use ($cerere, $jar, $jetonCadou): array {
    $jeton ??= $jetonCadou($cerere('GET', '/cos', $jar)['corp']);
    $corp = is_array($cadou) ? http_build_query(['jeton' => $jeton, 'cadou' => $cadou, 'redirect_to' => '/cos'])
        : http_build_query(['jeton' => $jeton, 'cadou' => $cadou, 'redirect_to' => '/cos']);
    $r = $cerere('POST', '/cos/cadou', $jar, $corp, $json ? ['Accept: application/json'] : []);
    return $r + ['json' => (array) json_decode($r['corp'], true)];
};
$ales = static fn (): int => (int) ((array) json_decode($cerere('POST', '/cos/cadou', $jar, ['jeton' => 'x'], ['Accept: application/json'])['corp'], true))['ales'];

$umple(2); // 2 × 50 = 100 lei
$cos = $cerere('GET', '/cos', $jar)['corp'];
$c = $carduri($cos);
$verifica('coșul de 100 lei: trei carduri (codul din ERP fără stoc știut lipsește), în ordinea lor', array_keys($c) === [$c1, $c2, $c3], json_encode($c));
$verifica('„Ceai Demo cadou” (50 lei) deblocat; „Set mostre demo” (150) blocat, cu lacăt și „Mai adaugă 50,00 lei”; 300: „Mai adaugă 200,00 lei”',
    !$c[$c1]['blocat'] && $c[$c2]['blocat'] && $c[$c2]['lacat'] && $c[$c2]['lipsa'] === 'Mai adaugă 50,00 lei'
    && $c[$c3]['lipsa'] === 'Mai adaugă 200,00 lei', json_encode($c, JSON_UNESCAPED_UNICODE));
$verifica('cuponul e în „Sumar comandă” (dreapta), nu sub produse', preg_match('#<aside class="bv-cart-v2__aside">.*id="cupon-sumar".*</aside>#s', $cos) === 1
    && preg_match('#bv-cart-v2__coupon-area[^"]*">\s*<form method="post" action="/cos/cupon"#s', $cos) === 0
    && str_contains($cos, 'bv-cart-v2__coupon-area--fara-cupon'), '');
$verifica('cadourile stau sub produse, înaintea sumarului (în coloana din stânga)', preg_match('#<article class="bv-cart-v2__main">.*id="cadouri".*</article>\s*<aside#s', $cos) === 1);
$verifica('numele și descrierea cu HTML: scăpate pe site', str_contains($cos, 'Cutie &lt;b&gt;demo&lt;/b&gt; &amp; &quot;cadou&quot;')
    && !str_contains($cos, '<script>alert("x")') && !str_contains($cos, '<b>demo</b>'));
// Pragul cu cuponul: 150 lei cu DEMO10 (−10%) = 135 < 150.
$umple(3);
$c = $carduri($cerere('GET', '/cos', $jar)['corp']);
$verifica('150 lei fără cupon: „Set mostre demo” (150) deblocat', !$c[$c2]['blocat'], json_encode($c));
$cerere('POST', '/cos/cupon', $jar, ['coupon_code' => 'DEMO10']);
$s = $sumar();
$c = $carduri($cerere('GET', '/cos', $jar)['corp']);
$verifica('150 lei cu DEMO10 (−15 lei): baza 135, „Set mostre demo” blocat cu „Mai adaugă 15,00 lei” (transportul nu intră)',
    abs((float) ($s['discount'] ?? 0) - 15.0) < 0.001 && $c[$c2]['blocat'] && $c[$c2]['lipsa'] === 'Mai adaugă 15,00 lei' && (float) ($s['shipping'] ?? 0) > 0,
    json_encode(['discount' => $s['discount'] ?? null, 'shipping' => $s['shipping'] ?? null, 'c' => $c], JSON_UNESCAPED_UNICODE));
$cerere('POST', '/cos/cupon/sterge', $jar);

$umple(2);
$r = $alege((string) $c1);
$verifica('alegerea (JSON): ok, cadoul ales, blocul refăcut cu cardul ales', $r['cod'] === 200 && ($r['json']['ok'] ?? false) === true
    && (int) ($r['json']['ales'] ?? 0) === $c1 && ($carduri((string) ($r['json']['html'] ?? ''))[$c1]['ales'] ?? false), $r['corp']);
$cos = $cerere('GET', '/cos', $jar)['corp'];
$verifica('în coș: cardul ales („✓ Ales”) și „Renunț la cadou”', ($carduri($cos)[$c1]['ales'] ?? false) && str_contains($cos, 'data-cadouri-renunta'));
$r = $alege((string) $c2);
$verifica('tamper: un cadou blocat (sub prag) e refuzat (422), alegerea rămâne', $r['cod'] === 422 && $ales() === $c1, $r['corp']);
$r = $alege([(string) $c1, (string) $c3]);
$verifica('tamper: două cadouri odată (cadou[]=…&cadou[]=…) refuzate: „un singur cadou”', $r['cod'] === 422
    && str_contains((string) ($r['json']['mesaj'] ?? ''), 'un singur cadou') && $ales() === $c1, $r['corp']);
$r = $alege((string) $c4);
$verifica('tamper: codul din ERP fără stoc știut (ascuns) e refuzat', $r['cod'] === 422 && $ales() === $c1);
$r = $alege('999999');
$verifica('tamper: un id care nu există e refuzat', $r['cod'] === 422 && $ales() === $c1);
$r = $alege((string) $c3, 'f' . str_repeat('0', 31));
$verifica('tamper: jetonul greșit: 403, nimic schimbat', $r['cod'] === 403 && $ales() === $c1, (string) $r['cod']);
$r = $cerere('POST', '/cos/cadou', $jar, ['cadou' => (string) $c3], ['Accept: application/json']);
$verifica('tamper: fără jeton (alt site): 403', $r['cod'] === 403 && $ales() === $c1);
$db->prepare('UPDATE cadouri SET activ = 0 WHERE id = :id')->execute(['id' => $c3]);
$db->prepare('UPDATE cadouri SET prag = 0 WHERE id = :id')->execute(['id' => $c3]);
$r = $alege((string) $c3);
$verifica('tamper: un cadou oprit (deblocat de prag) e refuzat', $r['cod'] === 422 && $ales() === $c1);
$db->prepare('UPDATE cadouri SET activ = 1, valabil_de = :d WHERE id = :id')->execute(['id' => $c3, 'd' => date('Y-m-d H:i:s', time() + 86400)]);
$r = $alege((string) $c3);
$c = $carduri($cerere('GET', '/cos', $jar)['corp']);
$verifica('perioada: un cadou care începe mâine nu apare și e refuzat', $r['cod'] === 422 && !isset($c[$c3]), json_encode($c));
$db->prepare('UPDATE cadouri SET valabil_de = NULL, valabil_pana = :p WHERE id = :id')->execute(['id' => $c3, 'p' => date('Y-m-d H:i:s', time() - 60)]);
$c = $carduri($cerere('GET', '/cos', $jar)['corp']);
$verifica('perioada: un cadou încheiat acum un minut nu apare', !isset($c[$c3]));
$db->prepare('UPDATE cadouri SET valabil_de = :d, valabil_pana = :p WHERE id = :id')->execute(['id' => $c3, 'd' => date('Y-m-d H:i:s', time() - 60),
    'p' => date('Y-m-d H:i:s', time() + 3600)]);
$r = $alege((string) $c3);
$verifica('perioada în curs, prag 0: se poate alege; și se schimbă (un singur cadou ales)', $r['cod'] === 200 && $ales() === $c3);
$r = $alege('0');
$verifica('„Renunț la cadou” (0): nimic ales', $r['cod'] === 200 && $ales() === 0);
$db->prepare('UPDATE cadouri SET prag = 300, valabil_de = NULL, valabil_pana = NULL WHERE id = :id')->execute(['id' => $c3]);
// Formularul fără JavaScript: 303 la /cos#cadouri.
$r = $alege((string) $c1, null, false);
$verifica('formularul fără JavaScript: 303 la /cos#cadouri, alegerea făcută', $r['cod'] === 303 && ($r['antete']['location'] ?? '') === '/cos#cadouri'
    && $ales() === $c1, $r['cod'] . ' ' . ($r['antete']['location'] ?? ''));
// Scoaterea singură sub prag: 1 × 50 = 50 (încă ok), apoi coșul scade la 1 bucată dintr-un produs de 50 → 50; prag 50 → scădem prețul.
$cerere('POST', '/cos/actualizeaza', $jar, ['quantities' => [(string) $pCos => '1']]);
$c = $carduri($cerere('GET', '/cos', $jar)['corp']);
$verifica('50 lei: tot deblocat, alegerea rămâne', ($c[$c1]['ales'] ?? false) && $ales() === $c1, json_encode($c));
$db->prepare('UPDATE cadouri SET prag = 60 WHERE id = :id')->execute(['id' => $c1]);
$cos = $cerere('GET', '/cos', $jar)['corp'];
$verifica('sub prag: alegerea se scoate singură, cu nota „a fost scos … sub 60,00 lei”', $ales() === 0
    && str_contains(html_entity_decode($cos, ENT_QUOTES, 'UTF-8'), 'Cadoul „Ceai Demo cadou” a fost scos: valoarea produselor din coș a scăzut sub 60,00 lei.'), '');
$db->prepare('UPDATE cadouri SET prag = 50 WHERE id = :id')->execute(['id' => $c1]);
// Stocul: produsul cadoului epuizat → cadoul nu mai apare deloc, alegerea se scoate cu notă.
$alege((string) $c1);
$db->prepare('UPDATE products SET out_of_stock = 1 WHERE id = :id')->execute(['id' => $pCadou1]);
$cos = $cerere('GET', '/cos', $jar)['corp'];
$c = $carduri($cos);
$verifica('produsul cadoului epuizat: cadoul nu apare deloc (nici gri), alegerea scoasă cu nota', !isset($c[$c1]) && $ales() === 0
    && str_contains($cos, 'Cadoul ales nu mai este disponibil'), json_encode($c));
$verifica('cadoul cu un produs epuizat e refuzat și dacă e trimis direct', $alege((string) $c1)['cod'] === 422);
$db->prepare('UPDATE products SET out_of_stock = 0 WHERE id = :id')->execute(['id' => $pCadou1]);
// Stocul din ERP (cache-ul ErpStock, fără cerere spre ERP): codul cu stoc știut apare, cu 0 nu; produsul de pe site după ERP.
$setare('erp_enabled', '1');
$setare('erp_stock_enabled', '1');
$setare('erp_url', 'http://127.0.0.1:9');
$skuCadou1 = strtoupper($unu('SELECT sku FROM products WHERE id = :id', ['id' => $pCadou1]));
$scrieErp = static function (array $stocuri) use ($cacheErp): void {
    @mkdir(dirname($cacheErp), 0775, true);
    file_put_contents($cacheErp, (string) json_encode($stocuri));
    touch($cacheErp);
};
$scrieErp(['DEMO-ERP-CADOU' => 5, $skuCadou1 => 4]);
$c = $carduri($cerere('GET', '/cos', $jar)['corp']);
$verifica('stocul din ERP: codul din ERP cu 5 bucăți apare', isset($c[$c4]) && !$c[$c4]['blocat'], json_encode($c));
$scrieErp(['DEMO-ERP-CADOU' => 0, $skuCadou1 => 0]);
$c = $carduri($cerere('GET', '/cos', $jar)['corp']);
$verifica('stocul din ERP 0: codul din ERP și produsul de pe site (după ERP, deși pe site are stoc) nu apar', !isset($c[$c4]) && !isset($c[$c1]), json_encode($c));
$scrieErp([$skuCadou1 => 4]);
$c = $carduri($cerere('GET', '/cos', $jar)['corp']);
$verifica('codul din ERP pe care ERP-ul nu-l știe (ERP-ul nu răspunde): stoc necunoscut, nu apare; produsul de pe site da', !isset($c[$c4]) && isset($c[$c1]));
$editor = $cerere('GET', '/admin/cadouri/' . $c4, $jarAdmin);
$verifica('editorul: tot „stoc necunoscut — nu se afișează” la codul pe care ERP-ul nu-l știe', str_contains($editor['corp'], 'data-cadou-stoc="necunoscut"'));
$setare('erp_enabled', '0');
$setare('erp_stock_enabled', '0');
\App\Support\ErpStock::flush();
// Checkout: alegerea compactă, și pentru un client venit direct.
$alege((string) $c1);
$checkout = $cerere('GET', '/checkout', $jar)['corp'];
$verifica('checkout: blocul compact „Cadoul tău” în rezumat, cu cardul ales și „Renunț la cadou”',
    str_contains($checkout, 'cadouri--checkout') && ($carduri($checkout)[$c1]['ales'] ?? false) && str_contains($checkout, 'name="redirect_to" value="/checkout"'));
$jetonCh = $jetonCadou($checkout);
$r = $cerere('POST', '/cos/cadou', $jar, ['jeton' => $jetonCh, 'cadou' => '0', 'redirect_to' => '/checkout']);
$verifica('din checkout (fără JavaScript): 303 înapoi la /checkout#cadouri', $r['cod'] === 303 && ($r['antete']['location'] ?? '') === '/checkout#cadouri');
$r = $cerere('POST', '/cos/cadou', $jar, ['jeton' => $jetonCh, 'cadou' => '0', 'redirect_to' => 'https://altsite.exemplu/']);
$verifica('întoarcerea doar spre /cos sau /checkout (nicio redirecționare deschisă)', ($r['antete']['location'] ?? '') === '/cos#cadouri');

// ── D. Comanda ─────────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== D. Comanda');
$setare('euplatesc_enabled', '1');
$setare('euplatesc_merchant_id', 'comerciant-test');
$setare('euplatesc_secret_key', '00112233445566778899AABBCCDDEEFF');
$setare('bank_transfer_enabled', '1');
$plaseaza = static function (string $metoda, ?callable $intreTimp = null) use ($cerere, $jar, $db): array {
    // Limita încercărilor de comandă de pe aceeași adresă (anti-robot): testul plasează multe comenzi la rând.
    $db->exec('DELETE FROM checkout_submit_logs');
    $pagina = $cerere('GET', '/checkout', $jar)['corp'];
    preg_match('/name="checkout_form_token" value="([^"]*)"/', $pagina, $jeton);
    preg_match('/name="checkout_form_rendered_at" value="([^"]*)"/', $pagina, $randat);
    sleep(3);
    if ($intreTimp !== null) {
        $intreTimp(); // ce se schimbă între pagina checkout-ului și trimiterea comenzii
    }
    $ultima = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM orders')->fetchColumn();
    $trimis = $cerere('POST', '/checkout', $jar, [
        'checkout_form_token' => $jeton[1] ?? '', 'checkout_form_rendered_at' => $randat[1] ?? '',
        'billing_first_name' => 'Client', 'billing_last_name' => 'Cadou', 'billing_phone' => '0700000787',
        'billing_email' => 'client.cadou@exemplu.ro', 'billing_street' => 'Strada Exemplului', 'billing_street_no' => '7',
        'billing_city' => 'Cluj-Napoca', 'billing_county' => 'Cluj', 'billing_postcode' => '400001',
        'shipping_same_as_billing' => '1', 'payment_method' => $metoda, 'accept_terms' => '1',
    ]);
    $comanda = $db->query('SELECT * FROM orders WHERE id > ' . $ultima . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $linii = is_array($comanda) ? $db->query('SELECT * FROM order_items WHERE order_id = ' . (int) $comanda['id'] . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) : [];
    return [$trimis, is_array($comanda) ? $comanda : null, $linii];
};
$sume = static fn (?array $o): array => $o === null ? [] : array_map(static fn ($v): string => number_format((float) $v, 2, '.', ''),
    array_intersect_key($o, array_flip(['subtotal', 'total', 'discount_total', 'shipping_cost', 'loyalty_points_discount'])));
$sumaEuPlatesc = static fn (string $html): string => preg_match('/name="amount" value="([^"]*)"/', $html, $m) === 1 ? $m[1] : '';
$metode = ['cod' => 'ramburs', 'bank_transfer' => 'OP', 'euplatesc' => 'EuPlătesc'];
$comandaCuCadou = null;
$comandaFaraCadou = null;
foreach ($metode as $metoda => $eticheta) {
    $umple(2);
    $cerere('POST', '/cos/cupon', $jar, ['coupon_code' => 'DEMO10']); // 100 − 10 = 90 ≥ 50
    [$fara, $oFara, $lFara] = $plaseaza($metoda);
    $umple(2);
    $cerere('POST', '/cos/cupon', $jar, ['coupon_code' => 'DEMO10']);
    $alege((string) $c1);
    [$cu, $oCu, $lCu] = $plaseaza($metoda);
    $cadouLinii = array_values(array_filter($lCu, static fn (array $l): bool => (int) ($l['cadou_id'] ?? 0) > 0));
    $verifica($eticheta . ': comanda cu cadou are linia „(Cadou)” la 0 lei, cantitatea, produsul și cadoul pe comandă', $oCu !== null && count($cadouLinii) === 1
        && (float) $cadouLinii[0]['unit_price'] === 0.0 && (float) $cadouLinii[0]['line_total'] === 0.0 && str_ends_with((string) $cadouLinii[0]['product_name'], '(Cadou)')
        && (int) $cadouLinii[0]['product_id'] === $pCadou1 && (int) ($oCu['cadou_id'] ?? 0) === $c1 && (string) ($oCu['cadou_nume'] ?? '') === 'Ceai Demo cadou',
        json_encode([$oCu['id'] ?? null, $cadouLinii, $cu['cod'], $cu['antete']['location'] ?? ''], JSON_UNESCAPED_UNICODE));
    $verifica($eticheta . ': subtotalul, cuponul, transportul și totalul identice cu aceeași comandă fără cadou', $oFara !== null && $sume($oFara) === $sume($oCu)
        && count($lFara) === count($lCu) - 1 && (int) ($oFara['cadou_id'] ?? 0) === 0, json_encode([$sume($oFara), $sume($oCu)]));
    if ($metoda === 'euplatesc') {
        $verifica('EuPlătesc: suma din formularul semnat e aceeași, cu și fără cadou', $sumaEuPlatesc($fara['corp']) !== ''
            && $sumaEuPlatesc($fara['corp']) === $sumaEuPlatesc($cu['corp']) && $sumaEuPlatesc($cu['corp']) === number_format((float) $oCu['total'], 2, '.', ''),
            $sumaEuPlatesc($fara['corp']) . ' / ' . $sumaEuPlatesc($cu['corp']));
    }
    if ($metoda === 'cod') {
        $comandaCuCadou = $oCu;
        $comandaFaraCadou = $oFara;
        $verifica('ramburs: după plasare coșul (și alegerea cadoului) e gol', $ales() === 0 && ($sumar()['lines'] ?? []) === []);
    }
}
// Stripe și BT: suma trimisă la procesator e totalul comenzii (din sumar); procesatorii nu răspund aici (gaura neagră), deci
// comanda se marchează eșuată, dar rămâne cu totalul ei.
$setare('stripe_enabled', '1');
$setare('stripe_secret_key', 'sk_test_inventata');
$setare('bt_ipay_enabled', '1');
$setare('bt_ipay_admin_only', '0');
foreach (['stripe' => 'Stripe'] as $metoda => $eticheta) {
    $umple(2);
    [, $oFara] = $plaseaza($metoda);
    $umple(2);
    $alege((string) $c1);
    [, $oCu, $lCu] = $plaseaza($metoda);
    $verifica($eticheta . ': totalul (suma de plată) și liniile: identic cu și fără cadou, cadoul pe linia lui la 0', $oFara !== null && $oCu !== null
        && $sume($oFara) === $sume($oCu) && count(array_filter($lCu, static fn (array $l): bool => (int) ($l['cadou_id'] ?? 0) > 0 && (float) $l['line_total'] === 0.0)) === 1
        && (string) $oCu['payment_method'] === $metoda, json_encode([$sume($oFara), $sume($oCu), $oCu['payment_method'] ?? null]));
}
// BT nu se oferă în checkout pe serverul de dezvoltare (doar în modul live configurat; BT_IPAY_MODE=test aici). Suma cerută băncii e
// totalul comenzii (BtIpayPayments::pornestePlata: round(orders.total × 100)), deci aceeași cu și fără cadou dacă totalul e același.
$verifica('BT: suma cerută băncii (totalul comenzii, în bani) e aceeași cu și fără cadou (comenzile ramburs de mai sus)',
    $comandaCuCadou !== null && $comandaFaraCadou !== null
    && (int) round((float) $comandaCuCadou['total'] * 100) === (int) round((float) $comandaFaraCadou['total'] * 100)
    && str_contains((string) file_get_contents($radacina . '/src/Support/BtIpayPayments.php'), "\$suma = (int) round((float) (\$comanda['total'] ?? 0) * 100);"));
foreach (['stripe_enabled', 'bt_ipay_enabled', 'euplatesc_enabled'] as $cheie) {
    $setare($cheie, '0');
}
// Verificarea din nou la plasare: alegerea făcută, apoi pragul urcă / cadoul se oprește fără ca omul să vadă coșul.
$umple(2);
$alege((string) $c1);
[$r, $o] = $plaseaza('cod', static function () use ($db, $c1): void {
    $db->prepare('UPDATE cadouri SET prag = 500 WHERE id = :id')->execute(['id' => $c1]);
});
$verifica('la plasare, sub prag (pragul a urcat între timp): nicio comandă, întors în coș, alegerea scoasă', $o === null && $r['cod'] === 302
    && ($r['antete']['location'] ?? '') === '/cos' && $ales() === 0, $r['cod'] . ' ' . ($r['antete']['location'] ?? ''));
$db->prepare('UPDATE cadouri SET prag = 50 WHERE id = :id')->execute(['id' => $c1]);
$alege((string) $c1);
[$r, $o] = $plaseaza('cod', static function () use ($db, $c1): void {
    $db->prepare('UPDATE cadouri SET activ = 0 WHERE id = :id')->execute(['id' => $c1]);
});
$verifica('la plasare, cadoul oprit între timp: nicio comandă, întors în coș', $o === null && ($r['antete']['location'] ?? '') === '/cos');
$db->prepare('UPDATE cadouri SET activ = 1 WHERE id = :id')->execute(['id' => $c1]);
// Comanda cu un cod din ERP (stoc știut în ERP): linia fără produs, cu codul.
$setare('erp_enabled', '1');
$setare('erp_stock_enabled', '1');
$scrieErp(['DEMO-ERP-CADOU' => 5]);
$umple(2);
$alege((string) $c4);
[, $oErp, $lErp] = $plaseaza('cod');
$liniaErp = array_values(array_filter($lErp, static fn (array $l): bool => (int) ($l['cadou_id'] ?? 0) > 0))[0] ?? [];
$verifica('codul din ERP pe comandă: linia „Mostră ERP demo (Cadou)” fără produs, cu codul DEMO-ERP-CADOU', $oErp !== null
    && array_key_exists('product_id', $liniaErp) && $liniaErp['product_id'] === null && ($liniaErp['cadou_cod_erp'] ?? '') === 'DEMO-ERP-CADOU'
    && ($liniaErp['product_name'] ?? '') === 'Mostră ERP demo (Cadou)', json_encode($liniaErp, JSON_UNESCAPED_UNICODE));
$payload = $oErp !== null ? \App\Support\ErpSync::buildPayload($db, $oErp) : [];
$liniiErp = (array) ($payload['linii'] ?? []);
$cadouriErp = array_values(array_filter($liniiErp, static fn (array $l): bool => ($l['cadou'] ?? false) === true));
$verifica('payload-ul ERP: linia cumpărată fără cheia `cadou`, cadoul cu `cadou: true`, prețul 0, codul din ERP, „(Cadou)”; totalul comenzii',
    count($liniiErp) === 2 && !array_key_exists('cadou', $liniiErp[0]) && count($cadouriErp) === 1 && $cadouriErp[0]['sku'] === 'DEMO-ERP-CADOU'
    && (float) $cadouriErp[0]['pretUnitar'] === 0.0 && $cadouriErp[0]['cantitate'] === 1 && str_ends_with((string) $cadouriErp[0]['denumire'], '(Cadou)')
    && abs((float) ($payload['total'] ?? 0) - (float) $oErp['total']) < 0.001, json_encode($liniiErp, JSON_UNESCAPED_UNICODE));
$payload2 = $comandaCuCadou !== null ? \App\Support\ErpSync::buildPayload($db, $comandaCuCadou) : [];
$cadouSite = array_values(array_filter((array) ($payload2['linii'] ?? []), static fn (array $l): bool => ($l['cadou'] ?? false) === true))[0] ?? [];
$verifica('payload-ul ERP, cadoul din produsele site-ului: SKU-ul produsului, prețul 0, `cadou: true`',
    ($cadouSite['sku'] ?? '') === $skuCadou1 && (float) ($cadouSite['pretUnitar'] ?? 1) === 0.0, json_encode($cadouSite, JSON_UNESCAPED_UNICODE));
// Produsul dat cadou nu schimbă comanda plătită: transportul gratuit al produsului, precomanda, bonusul categoriei la puncte.
$idCuCadou = (int) ($comandaCuCadou['id'] ?? 0);
$inainteCadou1 = $db->query('SELECT free_shipping, preorder_enabled, category_id FROM products WHERE id = ' . $pCadou1)->fetch(PDO::FETCH_ASSOC);
$db->prepare('UPDATE products SET free_shipping = 1, preorder_enabled = 1 WHERE id = :id')->execute(['id' => $pCadou1]);
$categorieCadou = (int) ($inainteCadou1['category_id'] ?? 0);
$categorieCumparata = (int) $unu('SELECT COALESCE(category_id, 0) FROM products WHERE id = :id', ['id' => $pCos]);
$areCategoria = new ReflectionMethod(\App\Support\LoyaltyService::class, 'orderHasCategory');
$verifica('linia de cadou nu dă transport gratuit, nu face comanda precomandă și nu aduce bonusul categoriei (produsul cadoului le are)',
    $idCuCadou > 0 && !\App\Support\CheckoutCalculator::comandaAreTransportGratuit($db, $idCuCadou)
    && !\App\Support\Precomanda::comandaArePrecomanda($db, $idCuCadou)
    && \App\Support\Precomanda::cantitatePrecomandata($db, $pCadou1) === 0
    && ($categorieCadou <= 0 || $categorieCadou === $categorieCumparata || $areCategoria->invoke(null, $db, $idCuCadou, $categorieCadou) === false),
    json_encode([$idCuCadou, $categorieCadou, $categorieCumparata]));
$db->prepare('UPDATE products SET free_shipping = :f, preorder_enabled = :p WHERE id = :id')
    ->execute(['f' => (int) ($inainteCadou1['free_shipping'] ?? 0), 'p' => (int) ($inainteCadou1['preorder_enabled'] ?? 0), 'id' => $pCadou1]);
$setare('erp_enabled', '0');
$setare('erp_stock_enabled', '0');
\App\Support\ErpStock::flush();
// Emailul „Comandă nouă” (ramburs, cu cadou): linia cadoului, totalul neschimbat, TVA-ul arătat.
$mailuri = array_diff(glob($dosarDev . '/mail/*') ?: [], $mailuriInainte);
$mailCadou = '';
foreach ($mailuri as $fisierMail) {
    $text = quoted_printable_decode((string) file_get_contents($fisierMail));
    if ($comandaCuCadou !== null && str_contains($text, (string) $comandaCuCadou['order_number']) && str_contains($text, '(Cadou)')) {
        $mailCadou = $text;
    }
}
$verifica('emailul „Comandă nouă”: linia cadoului „(Cadou)” la 0,00 lei, totalul comenzii (neschimbat)',
    $mailCadou !== '' && str_contains($mailCadou, $unu('SELECT name FROM products WHERE id = :id', ['id' => $pCadou1]) . ' (Cadou)')
    && str_contains($mailCadou, '0,00 lei')
    && str_contains($mailCadou, number_format((float) ($comandaCuCadou['total'] ?? 0), 2, ',', '.') . ' lei'),
    mb_substr(strip_tags($mailCadou), 0, 400));
// Admin → Comenzi: cadoul arătat, editarea produselor refuzată.
$comenzi = $cerere('GET', '/admin/orders?q=' . rawurlencode((string) ($comandaCuCadou['order_number'] ?? '')), $jarAdmin)['corp'];
$verifica('Admin → Comenzi: linia „(Cadou)”, numele cadoului și caseta lui, produsele doar de citit', str_contains($comenzi, '(Cadou)')
    && str_contains($comenzi, 'Ceai Demo cadou') && str_contains($comenzi, 'data-cadou-comanda') && str_contains($comenzi, 'cuCadou'), '');
$pagComenzi = $cerere('GET', '/admin/orders', $jarAdmin)['corp'];
$r = $cerere('POST', '/admin/orders/' . (int) ($comandaCuCadou['id'] ?? 0) . '/items', $jarAdmin,
    ['_csrf' => $csrf($pagComenzi), 'product_id' => [(string) $pCos], 'quantity' => ['1']], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
$verifica('Admin → Comenzi: salvarea produselor unei comenzi cu cadou e refuzată de server, liniile rămân',
    str_contains(html_entity_decode($r['corp'], ENT_QUOTES, 'UTF-8'), 'Comanda are un cadou')
    && $unu('SELECT COUNT(*) FROM order_items WHERE order_id = :id AND cadou_id IS NOT NULL', ['id' => (int) ($comandaCuCadou['id'] ?? 0)]) === '1',
    mb_substr($r['corp'], 0, 300));
// Contul clientului: comanda cu linia cadoului.
$clientEmail = 'andrei.exemplu@exemplu.ro';
$idClient = (int) $unu('SELECT id FROM users WHERE email = :e', ['e' => $clientEmail]);
$db->prepare('UPDATE orders SET user_id = :u WHERE id = :id')->execute(['u' => $idClient, 'id' => (int) ($comandaCuCadou['id'] ?? 0)]);
$jarClient = $dosarDev . '/test-cadouri-client-' . getmypid() . '.txt';
$cerere('POST', '/login', $jarClient, ['email' => $clientEmail, 'password' => $parolaAdmin]);
$cont = '';
foreach (['/contul-meu?section=orders'] as $caleCont) {
    $pag = $cerere('GET', $caleCont, $jarClient)['corp'];
    if (str_contains($pag, (string) ($comandaCuCadou['order_number'] ?? '--'))) {
        $cont = $pag;
        break;
    }
}
$verifica('contul clientului: comanda arată linia cadoului', $idClient > 0 && $cont !== '' && str_contains($cont, '(Cadou)'), $idClient . ' ' . strlen($cont));
@unlink($jarClient);

// ── D2. Cadoul lângă pachetele cu „Stoc din produsele componente” (pluginul pachete_produse) ─────────────────────────────
$scrie('');
$scrie('== D2. Cadoul și pachetele cu stoc din produsele componente');
// Trei produse (stocul de pe site, fără ERP), pachetul cumpărat B (60 lei: 2 × X + 1 × Y) și pachetul dat cadou G (1 × Z + 1 × X),
// amândouă cu bifa și cu fișa lor „Fără stoc” (bifa trebuie să treacă peste ea), plus cadoul cu G la pragul de 100 lei.
$insProdus = $db->prepare('INSERT INTO products (name, slug, sku, price, is_active, out_of_stock, stock, vat_percent, vat_included, free_shipping,
    bundle_items_json, bundle_stock_from_components) VALUES (:n, :s, :k, :p, 1, :e, :st, 21, 1, 0, :b, :bifa)');
$produsNou = static function (string $nume, string $slug, string $sku, float $pret, int $stoc, ?array $continut = null) use ($insProdus, $db): int {
    $insProdus->execute(['n' => $nume, 's' => $slug, 'k' => $sku, 'p' => $pret, 'e' => $continut === null ? 0 : 1, 'st' => $stoc,
        'b' => $continut === null ? null : json_encode($continut), 'bifa' => $continut === null ? 0 : 1]);
    return (int) $db->lastInsertId();
};
$pX = $produsNou('Componentă demo X', 'componenta-demo-x-cadou', 'DEMO-COMP-X', 10.0, 10);
$pY = $produsNou('Componentă demo Y', 'componenta-demo-y-cadou', 'DEMO-COMP-Y', 10.0, 10);
$pZ = $produsNou('Componentă demo Z', 'componenta-demo-z-cadou', 'DEMO-COMP-Z', 5.0, 3);
$pB = $produsNou('Pachet demo cumpărat', 'pachet-demo-cumparat-cadou', 'DEMO-PACHET-B', 60.0, 0,
    [['id' => $pX, 'qty' => '2', 'desc' => ''], ['id' => $pY, 'qty' => '1', 'desc' => '']]);
$pG = $produsNou('Pachet demo cadou', 'pachet-demo-cadou', 'DEMO-PACHET-G', 30.0, 0,
    [['id' => $pZ, 'qty' => '1', 'desc' => ''], ['id' => $pX, 'qty' => '1', 'desc' => '']]);
\App\Support\PacheteProduse::uita();
$cP = $salveaza(['nume' => 'Pachet demo dat cadou', 'prag' => '100', 'ordine' => '9'], [['produs', $pG, '', '', '1']]);
$verifica('cadoul cu un pachet bifat ca produs: salvat din editor', $cP > 0, (string) $cP);
// Regula stocului (fără server): pachetul din cadou după produsele lui, nu după fișa lui; coșul ia și el din produsele pachetelor.
$cadouP = CadouriCheckout::citeste($db, $cP) ?? ['continut' => []];
$idRand = (int) ($cadouP['continut'][0]['id'] ?? 0);
$stocP = static function (array $liniiCos) use ($db, $cadouP, $idRand): ?bool {
    \App\Support\PacheteProduse::uita();
    return CadouriCheckout::stocuri($db, [$cadouP], $liniiCos)[$idRand] ?? null;
};
$verifica('pachetul bifat dat cadou are stoc din produsele lui (Z: 3, X: 10), deși fișa lui spune „Fără stoc”', $stocP([]) === true);
$verifica('cu B × 4 în coș (8 × X) cadoul mai are X (8 + 1 ≤ 10); cu B × 5 (10 × X) nu mai are (10 + 1 > 10)',
    $stocP([['id' => $pB, 'quantity' => 4]]) === true && $stocP([['id' => $pB, 'quantity' => 5]]) === false);
$verifica('cu X × 10 cumpărat direct, la fel: fără stoc pentru cadou', $stocP([['id' => $pX, 'quantity' => 10]]) === false);
$db->prepare('UPDATE products SET stock = 0 WHERE id = :id')->execute(['id' => $pZ]);
$verifica('Z fără stoc: pachetul din cadou n-are stoc (cadoul nu se arată)', $stocP([]) === false
    && CadouriCheckout::cuStoc($db, [$cadouP]) === []);
$db->prepare('UPDATE products SET stock = 3 WHERE id = :id')->execute(['id' => $pZ]);
$db->prepare("UPDATE products SET bundle_stock_from_components = 0 WHERE id = :id")->execute(['id' => $pG]);
$verifica('fără bifă, pachetul din cadou e un produs ca oricare: fișa lui „Fără stoc” îl ascunde (regula de dinainte)', $stocP([]) === false);
$db->prepare("UPDATE products SET bundle_stock_from_components = 1 WHERE id = :id")->execute(['id' => $pG]);
\App\Support\PacheteProduse::uita();
// Pragul socotește prețul pachetului din coș: B × 1 = 60 lei (blocat), B × 2 = 120 lei (deblocat).
$umplePachet = static function (int $cantitate) use ($cerere, $jar, $pB): void {
    @unlink($jar);
    $cerere('POST', '/cos/adauga/' . $pB, $jar, ['quantity' => (string) $cantitate]);
};
$umplePachet(1);
$c = $carduri($cerere('GET', '/cos', $jar)['corp']);
$verifica('coșul cu pachetul B × 1 (60 lei): cadoul cu pachet apare, blocat, „Mai adaugă 40,00 lei”', isset($c[$cP]) && $c[$cP]['blocat']
    && $c[$cP]['lipsa'] === 'Mai adaugă 40,00 lei', json_encode($c, JSON_UNESCAPED_UNICODE));
$umplePachet(2);
$sumarP = $sumar();
$c = $carduri($cerere('GET', '/cos', $jar)['corp']);
$verifica('coșul cu pachetul B × 2 (120 lei): baza pragului 120, cadoul cu pachet deblocat', abs(CadouriCheckout::bazaPrag($sumarP) - 120.0) < 0.001
    && isset($c[$cP]) && !$c[$cP]['blocat'], json_encode([CadouriCheckout::bazaPrag($sumarP), $c[$cP] ?? null], JSON_UNESCAPED_UNICODE));
$r = $alege((string) $cP);
$verifica('alegerea cadoului cu pachet', ($r['json']['ok'] ?? false) === true && $ales() === $cP, $r['corp']);
[, $oP, $lP] = $plaseaza('cod');
$liniaB = array_values(array_filter($lP, static fn (array $l): bool => (int) $l['product_id'] === $pB))[0] ?? [];
$liniaG = array_values(array_filter($lP, static fn (array $l): bool => (int) $l['product_id'] === $pG))[0] ?? [];
$continutB = json_decode((string) ($liniaB['bundle_components_json'] ?? ''), true);
$continutG = json_decode((string) ($liniaG['bundle_components_json'] ?? ''), true);
$verifica('comanda: pachetul B × 2 la 60 lei și cadoul G la 0 („(Cadou)”), fiecare cu conținutul fixat; totalul = 120 lei + transport',
    $oP !== null && count($lP) === 2 && (float) ($liniaB['unit_price'] ?? 0) === 60.0 && (int) ($liniaB['quantity'] ?? 0) === 2
    && (int) ($liniaG['cadou_id'] ?? 0) === $cP && (float) ($liniaG['unit_price'] ?? 1) === 0.0
    && str_ends_with((string) ($liniaG['product_name'] ?? ''), '(Cadou)')
    && array_column((array) $continutB, 'id') === [$pX, $pY] && array_column((array) $continutG, 'id') === [$pZ, $pX]
    && abs((float) $oP['subtotal'] - 120.0) < 0.001 && abs((float) $oP['total'] - 120.0 - (float) $oP['shipping_cost']) < 0.001,
    json_encode([$oP['subtotal'] ?? null, $oP['total'] ?? null, $lP], JSON_UNESCAPED_UNICODE));
$payloadP = $oP !== null ? \App\Support\ErpSync::buildPayload($db, $oP) : [];
$liniiP = array_map(static fn (array $l): array => array_intersect_key($l, array_flip(['sku', 'cantitate', 'pretUnitar', 'cadou',
    'faraMiscareStoc', 'parinteLinie'])), (array) ($payloadP['linii'] ?? []));
$asteptat = [
    ['sku' => 'DEMO-PACHET-B', 'cantitate' => 2, 'pretUnitar' => 60.0, 'faraMiscareStoc' => true],
    ['sku' => 'DEMO-COMP-X', 'cantitate' => 4.0, 'pretUnitar' => 0.0, 'parinteLinie' => 1],
    ['sku' => 'DEMO-COMP-Y', 'cantitate' => 2.0, 'pretUnitar' => 0.0, 'parinteLinie' => 1],
    ['sku' => 'DEMO-PACHET-G', 'cantitate' => 1, 'pretUnitar' => 0.0, 'cadou' => true, 'faraMiscareStoc' => true],
    ['sku' => 'DEMO-COMP-Z', 'cantitate' => 1.0, 'pretUnitar' => 0.0, 'parinteLinie' => 4, 'cadou' => true],
    ['sku' => 'DEMO-COMP-X', 'cantitate' => 1.0, 'pretUnitar' => 0.0, 'parinteLinie' => 4, 'cadou' => true],
];
$normalizat = static fn (array $linii): array => array_map(static function (array $l): array {
    ksort($l);
    return $l;
}, $linii);
$verifica('payload-ul ERP: B cu `faraMiscareStoc`, X × 4 și Y × 2 sub el; G cadou cu `faraMiscareStoc`, Z și X sub el, cu `cadou`; totalul comenzii',
    $normalizat($liniiP) == $normalizat($asteptat) && abs((float) ($payloadP['total'] ?? 0) - (float) ($oP['total'] ?? -1)) < 0.001,
    json_encode($liniiP, JSON_UNESCAPED_UNICODE));
// Stocul pachetului B după comandă: nimic nu se scade pe site (ERP-ul scade produsele), deci tot 5 pachete din X 10 / Y 10.
\App\Support\PacheteProduse::uita();
$verifica('stocul pachetului B rămâne socotit din produsele lui (5)', (\App\Support\PacheteProduse::stocPachete($db, [$pB])[$pB] ?? -1) === 5);

// ── M. Mărimile dintr-un cadou, checkout-ul compact, textele ────────────────────────────────────────────────────────────
$scrie('');
$scrie('== M. Mărimile (variantele) unui cadou, checkout-ul compact și textele editabile');
$db->exec('DELETE FROM checkout_submit_logs');
// Șosetele demo: două mărimi din produse ale site-ului (inactive, date doar cadou), una dintr-un cod din ERP (stoc necunoscut fără
// ERP: nu se oferă) și o felicitare fără mărime, care intră mereu.
$insSoseta = $db->prepare("INSERT INTO products (name, slug, sku, price, is_active, out_of_stock, stock, short_description)
    VALUES (:n, :s, :k, 9.00, 0, 0, 5, 'Dată doar cadou')");
$produsCadou = static function (string $nume, string $slug, string $sku) use ($insSoseta, $db): int {
    $insSoseta->execute(['n' => $nume, 's' => $slug, 'k' => $sku]);
    return (int) $db->lastInsertId();
};
$pS1 = $produsCadou('Șosete demo 23-26', 'sosete-demo-23-26-cadou', 'DEMO-SOSETE-2326');
$pS2 = $produsCadou('Șosete demo 27-30', 'sosete-demo-27-30-cadou', 'DEMO-SOSETE-2730');
$pFel = $produsCadou('Felicitare demo', 'felicitare-demo-cadou', 'DEMO-FELICITARE');
$campMarimi = static fn (array $extra, array $randuri): string => $camp($extra, array_map(static fn (array $r): array => array_slice($r, 0, 5), $randuri))
    . '&' . implode('&', array_map(static fn (array $r): string => rawurlencode('continut_varianta[]') . '=' . rawurlencode((string) ($r[5] ?? '')), $randuri));
$randuriMarimi = [['produs', $pS1, '', '', '1', '23-26'], ['produs', $pS2, '', '', '1', '27-30'], ['erp', '', 'DEMO-SOSETE-3134', 'Șosete demo 31-34', '1', '31-34'],
    ['produs', $pFel, '', '', '1', '']];
$r = $cerere('POST', '/admin/cadouri/salveaza', $jarAdmin, $campMarimi(['nume' => 'Șosete demo cu pinguini', 'prag' => '50', 'ordine' => '0'],
    [['produs', $pS1, '', '', '1', '<b>23</b>']]));
$verifica('editorul: o mărime cu caractere nepermise e refuzată (422, nimic scris)', $r['cod'] === 422 && str_contains($r['corp'], 'Mărimea')
    && $unu("SELECT COUNT(*) FROM cadouri WHERE nume = 'Șosete demo cu pinguini'") === '0', (string) $r['cod']);
$r = $cerere('POST', '/admin/cadouri/salveaza', $jarAdmin, $campMarimi(['nume' => 'Șosete demo cu pinguini', 'prag' => '50', 'ordine' => '0',
    'descriere' => 'Alegi mărimea'], $randuriMarimi));
$cM = $r['cod'] === 302 && preg_match('#/admin/cadouri/(\d+)$#', (string) ($r['antete']['location'] ?? ''), $m) === 1 ? (int) $m[1] : 0;
$verifica('cadoul cu mărimi salvat: varianta pe fiecare rând (NULL pe felicitare, care intră mereu)', $cM > 0
    && $unu('SELECT GROUP_CONCAT(COALESCE(varianta, \'-\') ORDER BY ordine) FROM cadouri_continut WHERE cadou_id = :id', ['id' => $cM]) === '23-26,27-30,31-34,-',
    $r['cod'] . ' ' . $unu('SELECT GROUP_CONCAT(COALESCE(varianta, \'-\') ORDER BY ordine) FROM cadouri_continut WHERE cadou_id = :id', ['id' => $cM]));
$editor = $cerere('GET', '/admin/cadouri/' . $cM, $jarAdmin)['corp'];
$verifica('editorul: coloana „Variantă (mărime)”, valorile rândurilor, mărimile cu stoc (31-34: codul din ERP fără stoc știut)',
    str_contains($editor, 'Variantă (mărime)') && str_contains($editor, 'name="continut_varianta[]"') && str_contains($editor, 'value="27-30"')
    && preg_match('#data-cadou-marimi-stoc>.*?<strong>23-26, 27-30</strong>.*?fără stoc: 31-34#s', $editor) === 1, '');
$lista = $cerere('GET', '/admin/cadouri', $jarAdmin)['corp'];
$verifica('lista: „Mărimi cu stoc: 23-26, 27-30”, conținutul cu mărimile în paranteză, fără „fără stoc — nu se afișează”',
    str_contains($lista, 'Mărimi cu stoc: 23-26, 27-30') && str_contains($lista, '1 × Șosete demo 23-26 (23-26)')
    && preg_match('#<tr data-cadou="' . $cM . '">.*?fără stoc — nu se afișează.*?</tr>#s', $lista) === 0, '');
$cadouM = CadouriCheckout::citeste($db, $cM) ?? [];
$stocM = CadouriCheckout::cuStoc($db, [$cadouM]);
$verifica('regula: mărimile cu stoc sunt cele cu stoc pe toate rândurile lor (felicitarea + rândul mărimii)', ($stocM[0]['variante_stoc'] ?? null) === ['23-26', '27-30']
    && CadouriCheckout::continutVarianta($cadouM, '27-30') !== [] && array_column(CadouriCheckout::continutVarianta($cadouM, '27-30'), 'product_id') === [$pS2, $pFel],
    json_encode($stocM[0]['variante_stoc'] ?? null));
$verifica('regula: numele liniei de cadou cu mărimea („… mărimea 23-26 (Cadou)”), mărimea păstrată la scurtare',
    CadouriCheckout::numeLinie('Șosete demo', '23-26') === 'Șosete demo mărimea 23-26 (Cadou)'
    && str_ends_with(CadouriCheckout::numeLinie(str_repeat('x', 300), '23-26'), 'x mărimea 23-26 (Cadou)')
    && mb_strlen(CadouriCheckout::numeLinie(str_repeat('x', 300), '23-26')) <= 190);

$umple(2); // 100 lei
$cos = $cerere('GET', '/cos', $jar)['corp'];
$c = $carduri($cos);
$dialogMarimi = static fn (string $html, int $id, string $mod): string => preg_match('#<dialog [^>]*id="cadou-marimi-' . $id . '-' . $mod . '"[^>]*>.*?</dialog>#s', $html, $m) === 1 ? $m[0] : '';
$radiouri = static fn (string $html): array => preg_match_all('#<input type="radio" name="varianta" value="([^"]*)"#', $html, $m) > 0 ? $m[1] : [];
$dM = $dialogMarimi($cos, $cM, 'cos');
$verifica('coș: cardul cu mărimi arată doar numele și poza (nicio mărime pe card), deschide fereastra mărimilor', isset($c[$cM]) && !$c[$cM]['blocat']
    && preg_match('#<button [^>]*data-cadou="' . $cM . '" data-cadou-marimi="cadou-marimi-' . $cM . '-cos" aria-haspopup="dialog"[^>]*>(.*?)</button>#s', $cos, $mc) === 1
    && !str_contains($mc[1], '23-26') && str_contains($mc[1], 'Șosete demo cu pinguini'), json_encode($c[$cM] ?? null));
$verifica('coș: fereastra mărimilor (<dialog>, închisă): doar mărimile cu stoc (23-26, 27-30), obligatorii, „Confirmă”, jetonul și cadoul',
    $dM !== '' && !preg_match('#<dialog [^>]*\bopen\b#', $dM) && $radiouri($dM) === ['23-26', '27-30'] && str_contains($dM, ' required')
    && str_contains($dM, 'name="cadou" value="' . $cM . '"') && str_contains($dM, 'name="jeton"') && str_contains($dM, 'Confirmă')
    && str_contains($dM, 'aria-labelledby="cadou-marimi-' . $cM . '-cos-titlu"'), $dM);
$r = $alege((string) $cM);
$verifica('alegerea fără mărime (JSON): 422 „Alege mărimea cadoului.”, nimic ales', $r['cod'] === 422 && ($r['json']['mesaj'] ?? '') === 'Alege mărimea cadoului.'
    && $ales() === 0, $r['corp']);
$r = $cerere('POST', '/cos/cadou', $jar, ['jeton' => $jetonCadou($cos), 'cadou' => (string) $cM, 'redirect_to' => '/cos']);
$verifica('fără JavaScript, fără mărime: 303 la /cos?cadou_marimi=<id>#cadouri, iar acolo fereastra mărimilor e deschisă',
    $r['cod'] === 303 && ($r['antete']['location'] ?? '') === '/cos?cadou_marimi=' . $cM . '#cadouri'
    && preg_match('#<dialog [^>]*id="cadou-marimi-' . $cM . '-cos"[^>]*\bopen\b#', $cerere('GET', '/cos?cadou_marimi=' . $cM, $jar)['corp']) === 1,
    $r['cod'] . ' ' . ($r['antete']['location'] ?? ''));
$alegeMarime = static function (string $cadou, mixed $varianta, string $inapoi = '/cos') use ($cerere, $jar, $jetonCadou): array {
    $date = ['jeton' => $jetonCadou($cerere('GET', '/cos', $jar)['corp']), 'cadou' => $cadou, 'redirect_to' => $inapoi, 'varianta' => $varianta];
    $r = $cerere('POST', '/cos/cadou', $jar, http_build_query($date), ['Accept: application/json']);
    return $r + ['json' => (array) json_decode($r['corp'], true)];
};
$r = $alegeMarime((string) $cM, '31-34');
$verifica('tamper: mărimea fără stoc (codul din ERP necunoscut) e refuzată', $r['cod'] === 422 && $ales() === 0, $r['corp']);
$r = $alegeMarime((string) $cM, '<script>alert(1)</script>');
$verifica('tamper: o mărime inventată (cu HTML) e refuzată', $r['cod'] === 422 && $ales() === 0);
$r = $alegeMarime((string) $cM, ['23-26', '27-30']);
$verifica('tamper: două mărimi odată (varianta[]) refuzate', $r['cod'] === 422 && $ales() === 0);
$r = $alegeMarime((string) $c1, '23-26');
$cos = $cerere('GET', '/cos', $jar)['corp'];
$verifica('o mărime trimisă la un cadou fără mărimi e ignorată (cadoul ales, fără „mărimea”)', $r['cod'] === 200 && $ales() === $c1
    && !str_contains($cos, 'mărimea 23-26'), $r['corp']);
$r = $alegeMarime((string) $cM, '23-26');
$cos = $cerere('GET', '/cos', $jar)['corp'];
$verifica('alegerea cu mărimea 23-26: ok, cardul ales („Cadoul tău · mărimea 23-26”), mesajul cu numele și mărimea, blocul refăcut în JSON',
    $r['cod'] === 200 && $ales() === $cM && ($carduri($cos)[$cM]['ales'] ?? false) && str_contains($cos, 'Cadoul tău · mărimea 23-26')
    && str_contains($cos, 'Ai ales: <strong>Șosete demo cu pinguini, mărimea 23-26</strong>. Primești cadoul în colet, la preț 0.')
    && str_contains((string) ($r['json']['html'] ?? ''), 'mărimea 23-26') && $radiouri($dialogMarimi($cos, $cM, 'cos')) === ['23-26', '27-30']
    && str_contains($dialogMarimi($cos, $cM, 'cos'), 'value="23-26" required checked'), $r['corp']);
// Stocul pe mărime: 23-26 epuizat → doar 27-30 se oferă, alegerea 23-26 se scoate cu nota; amândouă epuizate → cadoul dispare.
$db->prepare('UPDATE products SET out_of_stock = 1 WHERE id = :id')->execute(['id' => $pS1]);
$cos = $cerere('GET', '/cos', $jar)['corp'];
$verifica('mărimea 23-26 fără stoc: cadoul rămâne, doar cu 27-30; alegerea 23-26 scoasă, cu nota', isset($carduri($cos)[$cM]) && $ales() === 0
    && $radiouri($dialogMarimi($cos, $cM, 'cos')) === ['27-30']
    && str_contains(html_entity_decode($cos, ENT_QUOTES, 'UTF-8'), 'Cadoul „Șosete demo cu pinguini” a fost scos: mărimea 23-26 nu mai este pe stoc.'),
    json_encode($radiouri($dialogMarimi($cos, $cM, 'cos'))));
$verifica('mărimea 23-26 fără stoc: refuzată și trimisă direct', $alegeMarime((string) $cM, '23-26')['cod'] === 422);
$db->prepare('UPDATE products SET out_of_stock = 1 WHERE id = :id')->execute(['id' => $pS2]);
$verifica('nicio mărime cu stoc: cadoul nu apare deloc (nici gri)', !isset($carduri($cerere('GET', '/cos', $jar)['corp'])[$cM]));
$db->prepare('UPDATE products SET out_of_stock = 0 WHERE id IN (' . $pS1 . ', ' . $pS2 . ')')->execute();
$db->prepare('UPDATE products SET out_of_stock = 1 WHERE id = :id')->execute(['id' => $pFel]);
$verifica('felicitarea (rândul fără mărime) fără stoc: cadoul nu apare, oricare ar fi mărimea', !isset($carduri($cerere('GET', '/cos', $jar)['corp'])[$cM]));
$db->prepare('UPDATE products SET out_of_stock = 0 WHERE id = :id')->execute(['id' => $pFel]);
// Stocul din ERP pe mărime: codul 31-34 cu stoc știut devine a treia mărime; cu ce ia coșul din același produs, 27-30 dispare.
$setare('erp_enabled', '1');
$setare('erp_stock_enabled', '1');
$scrieErp(['DEMO-SOSETE-3134' => 2, 'DEMO-SOSETE-2730' => 1]);
$verifica('stocul din ERP: 31-34 (codul cu 2 bucăți) se oferă; 27-30 (1 bucată în ERP) da',
    $radiouri($dialogMarimi($cerere('GET', '/cos', $jar)['corp'], $cM, 'cos')) === ['23-26', '27-30', '31-34']);
$liniiCu2730 = [['id' => $pS2, 'quantity' => 1]];
$verifica('regula: cu un 27-30 deja „în coș” (1 în ERP), mărimea 27-30 nu mai are stoc pentru cadou',
    (CadouriCheckout::cuStoc($db, [$cadouM], $liniiCu2730)[0]['variante_stoc'] ?? null) === ['23-26', '31-34']);
$setare('erp_enabled', '0');
$setare('erp_stock_enabled', '0');
\App\Support\ErpStock::flush();

// Comanda cu mărimea 27-30: liniile mărimii și felicitarea, numele cu mărimea, ERP-ul cu aceeași formă.
$umple(2);
$alegeMarime((string) $cM, '27-30');
[, $oM, $lM] = $plaseaza('cod');
$liniiCadouM = array_values(array_filter($lM, static fn (array $l): bool => (int) ($l['cadou_id'] ?? 0) === $cM));
$verifica('comanda cu mărimea 27-30: doar liniile ei (șosetele 27-30 și felicitarea) la 0, „mărimea 27-30” în nume, cadou_nume și cadou_varianta',
    $oM !== null && array_column($liniiCadouM, 'product_name') === ['Șosete demo 27-30 mărimea 27-30 (Cadou)', 'Felicitare demo (Cadou)']
    && array_map('intval', array_column($liniiCadouM, 'product_id')) === [$pS2, $pFel]
    && array_sum(array_map('floatval', array_column($liniiCadouM, 'line_total'))) === 0.0
    && (string) ($oM['cadou_nume'] ?? '') === 'Șosete demo cu pinguini, mărimea 27-30' && (string) ($oM['cadou_varianta'] ?? '') === '27-30'
    && abs((float) $oM['total'] - (float) $oM['subtotal'] - (float) $oM['shipping_cost']) < 0.001,
    json_encode([$oM['cadou_nume'] ?? null, $oM['cadou_varianta'] ?? null, $liniiCadouM], JSON_UNESCAPED_UNICODE));
$payloadM = $oM !== null ? \App\Support\ErpSync::buildPayload($db, $oM) : [];
$cadouriErpM = array_values(array_filter((array) ($payloadM['linii'] ?? []), static fn (array $l): bool => ($l['cadou'] ?? false) === true));
$cheiCadouSite = array_keys($cadouSite);
sort($cheiCadouSite);
$verifica('payload-ul ERP al mărimii: aceeași formă ca un cadou fără mărimi (aceleași chei), codul fiecărui rând, prețul 0, „mărimea 27-30 (Cadou)”',
    array_column($cadouriErpM, 'sku') === ['DEMO-SOSETE-2730', 'DEMO-FELICITARE'] && array_sum(array_column($cadouriErpM, 'pretUnitar')) == 0
    && str_ends_with((string) ($cadouriErpM[0]['denumire'] ?? ''), 'mărimea 27-30 (Cadou)')
    && array_reduce($cadouriErpM, static function (bool $ok, array $l) use ($cheiCadouSite): bool {
        $chei = array_keys($l);
        sort($chei);
        return $ok && $chei === $cheiCadouSite;
    }, true), json_encode($cadouriErpM, JSON_UNESCAPED_UNICODE));
$contM = CadouriCheckout::cuNumeCadou($db, [['id' => (int) ($oM['id'] ?? 0)]]);
$verifica('contul clientului: cadoul cu mărimea și liniile lui', ($contM[0]['cadou_nume'] ?? '') === 'Șosete demo cu pinguini, mărimea 27-30'
    && ($contM[0]['cadou_linii'][0] ?? '') === '1 × Șosete demo 27-30 mărimea 27-30 (Cadou)', json_encode($contM, JSON_UNESCAPED_UNICODE));
// La plasare, mărimea aleasă se verifică din nou: epuizată între pagina checkout-ului și trimitere → nicio comandă, înapoi în coș.
$umple(2);
$alegeMarime((string) $cM, '23-26');
[$r, $o] = $plaseaza('cod', static function () use ($db, $pS1): void {
    $db->prepare('UPDATE products SET out_of_stock = 1 WHERE id = :id')->execute(['id' => $pS1]);
});
$verifica('la plasare, mărimea aleasă fără stoc între timp: nicio comandă, întors în coș, alegerea scoasă', $o === null
    && ($r['antete']['location'] ?? '') === '/cos' && $ales() === 0, $r['cod'] . ' ' . ($r['antete']['location'] ?? ''));
$db->prepare('UPDATE products SET out_of_stock = 0 WHERE id = :id')->execute(['id' => $pS1]);

// Checkout-ul compact: ales (poza, numele, mărimea, „Modifică”), de ales („Alege cadoul”), nimic deblocat („Mai adaugă …”).
$umple(2);
$alegeMarime((string) $cM, '27-30');
$checkout = $cerere('GET', '/checkout', $jar)['corp'];
$dialogAlege = preg_match('#<dialog [^>]*id="cadouri-alege"[^>]*>.*?</dialog>#s', $checkout, $m) === 1 ? $m[0] : '';
$verifica('checkout, cadou ales: numele, „Mărimea 27-30”, „Modifică” (deschide fereastra), mesajul alegerii; fără grila cardurilor în bloc',
    str_contains($checkout, 'data-cadouri-ales-card="' . $cM . '"') && str_contains($checkout, 'data-cadouri-ales-marime>Mărimea 27-30<')
    && preg_match('#<a class="cadouri__buton cadouri__buton--secundar" href="/checkout\?cadouri=alege\#cadouri" data-cadouri-deschide="cadouri-alege" aria-haspopup="dialog">Modifică</a>#', $checkout) === 1
    && str_contains($checkout, 'Ai ales: <strong>Șosete demo cu pinguini, mărimea 27-30</strong>')
    && preg_match('#<section class="cadouri cadouri--checkout".*?<dialog#s', $checkout, $inainte) === 1 && !str_contains($inainte[0], 'class="cadouri__grila"'),
    mb_substr((string) preg_replace('#<style>.*?</style>|<script>.*?</script>#s', '', preg_match('#<section class="cadouri.*?</section>#s', $checkout, $mm) === 1 ? $mm[0] : ''), 0, 1500));
$verifica('checkout: fereastra închisă, pasul 1 (cardurile, cel ales marcat, „Renunț la cadou”) și pasul 2 al cadoului cu mărimi (ascuns)',
    $dialogAlege !== '' && !preg_match('#<dialog [^>]*\bopen\b#', $dialogAlege) && ($carduri($dialogAlege)[$cM]['ales'] ?? false)
    && str_contains($dialogAlege, 'data-cadouri-renunta') && preg_match('#id="cadou-marimi-' . $cM . '-checkout" data-cadouri-pas="marime" hidden#', $dialogAlege) === 1
    && $radiouri($dialogAlege) === ['23-26', '27-30'] && str_contains($dialogAlege, 'name="redirect_to" value="/checkout"'), mb_substr($dialogAlege, 0, 300));
$verifica('checkout fără JavaScript: ?cadouri=alege deschide fereastra (pasul 1), ?cadou_marimi=<id> deschide pasul 2',
    preg_match('#<dialog [^>]*id="cadouri-alege"[^>]*\bopen\b#', $cerere('GET', '/checkout?cadouri=alege', $jar)['corp']) === 1
    && preg_match('#<dialog [^>]*id="cadouri-alege"[^>]*\bopen\b.*?data-cadouri-pas="cadou" hidden.*?id="cadou-marimi-' . $cM . '-checkout" data-cadouri-pas="marime">#s',
        $cerere('GET', '/checkout?cadou_marimi=' . $cM, $jar)['corp']) === 1);
$r = $cerere('POST', '/cos/cadou', $jar, ['jeton' => $jetonCadou($checkout), 'cadou' => (string) $cM, 'redirect_to' => '/checkout']);
$verifica('checkout fără JavaScript, cadoul cu mărimi fără mărime: înapoi la /checkout?cadou_marimi=<id>', ($r['antete']['location'] ?? '') === '/checkout?cadou_marimi=' . $cM . '#cadouri');
// O adresă scrisă de mână cu parametrii ca listă (?cadou_marimi[]=…, ?cadouri[]=…): pagina normală, nicio fereastră deschisă și
// niciun avertisment PHP („Array to string conversion”; jurnalul se verifică la G).
$pozitieJurnalM = is_file($fisierErori) ? (int) filesize($fisierErori) : 0;
$rL = $cerere('GET', '/cos?cadou_marimi%5B%5D=' . $cM . '&cadouri%5B%5D=alege', $jar);
$rL2 = $cerere('GET', '/checkout?cadou_marimi%5B%5D=' . $cM . '&cadouri%5B%5D=alege', $jar);
clearstatcache();
$jurnalM = is_file($fisierErori) ? (string) file_get_contents($fisierErori, false, null, $pozitieJurnalM) : '';
$verifica('?cadou_marimi[]= / ?cadouri[]= (liste): coșul și checkout-ul 200, nicio fereastră deschisă, niciun avertisment PHP',
    $rL['cod'] === 200 && $rL2['cod'] === 200 && !preg_match('#<dialog [^>]*\bopen\b#', $rL['corp'] . $rL2['corp'])
    && !preg_match('/PHP (Warning|Notice|Deprecated)/', $jurnalM), $rL['cod'] . ' ' . $rL2['cod'] . ' ' . mb_substr($jurnalM, 0, 600));
$alege('0');
$checkout = $cerere('GET', '/checkout', $jar)['corp'];
$verifica('checkout, nimic ales, cu cadouri deblocate: butonul „Alege cadoul”, fără cadou ales și fără „Mai adaugă”',
    preg_match('#<a class="cadouri__buton" href="/checkout\?cadouri=alege\#cadouri" data-cadouri-deschide="cadouri-alege" aria-haspopup="dialog">Alege cadoul</a>#', $checkout) === 1
    && !str_contains($checkout, 'data-cadouri-ales-card') && !str_contains($checkout, 'data-cadouri-mai-adauga'), '');
$db->exec('UPDATE cadouri SET prag = prag + 1000');
$checkout = $cerere('GET', '/checkout', $jar)['corp'];
$verifica('checkout, niciun cadou deblocat: „Mai adaugă 950,00 lei ca să primești un cadou” (cel mai apropiat prag), fără buton și fără fereastră',
    str_contains($checkout, 'data-cadouri-mai-adauga>Mai adaugă <strong>950,00 lei</strong> ca să primești un cadou</p>')
    && !str_contains($checkout, 'data-cadouri-deschide="') && !str_contains($checkout, 'id="cadouri-alege"'), mb_substr((string) preg_replace('#<style>.*?</style>|<script>.*?</script>#s', '', preg_match('#<section class="cadouri.*?</section>#s', $checkout, $mm) === 1 ? $mm[0] : ''), 0, 1500));
$db->exec('UPDATE cadouri SET prag = prag - 1000');

// Textele editabile: fără jeton refuzate; scrise cu HTML (scăpat peste tot), {cadou} și {suma}; golite = textele de azi.
$listaAdmin = $cerere('GET', '/admin/cadouri', $jarAdmin)['corp'];
$verifica('Marketing → Cadouri: secțiunea „Texte”, cu textele de azi în câmpuri', str_contains($listaAdmin, 'action="/admin/cadouri/texte"')
    && str_contains($listaAdmin, 'value="Alege un cadou"') && str_contains($listaAdmin, 'Mai adaugă {suma} ca să primești un cadou'), '');
$texteNoi = ['cadouri_text_titlu' => 'Alege-ți <b>surpriza</b>', 'cadouri_text_subtitlu' => 'Un cadou & atât',
    'cadouri_text_ales' => 'Bravo: {cadou} <script>alert(1)</script>', 'cadouri_text_alege' => 'Vreau cadoul',
    'cadouri_text_modifica' => 'Schimbă', 'cadouri_text_mai_adauga' => 'Încă {suma} până la "cadou"'];
$r = $cerere('POST', '/admin/cadouri/texte', $jarAdmin, ['_csrf' => ''] + $texteNoi);
$verifica('textele fără jetonul formularului: refuzate, nimic scris', $r['cod'] === 302
    && $unu("SELECT COUNT(*) FROM settings WHERE `key` LIKE 'cadouri\\_text\\_%' AND `value` <> ''") === '0');
$r = $cerere('POST', '/admin/cadouri/texte', $jarAdmin, ['_csrf' => $csrf($listaAdmin)] + $texteNoi);
$verifica('textele salvate (cu jetonul), cu un rând în jurnalul adminilor', $r['cod'] === 302 && $unu("SELECT `value` FROM settings WHERE `key` = 'cadouri_text_titlu'") === 'Alege-ți <b>surpriza</b>'
    && (int) $unu("SELECT COUNT(*) FROM admin_activity_log WHERE action = 'cadouri_texte_salvate'") >= 1, (string) $r['cod']);
$umple(2);
$alegeMarime((string) $cM, '23-26');
$cos = $cerere('GET', '/cos', $jar)['corp'];
$verifica('coș: titlul și subtitlul scrise în admin, scăpate; mesajul alegerii cu {cadou} (numele cu mărimea), scriptul scăpat; „Vreau cadoul” pe carduri',
    str_contains($cos, '>Alege-ți &lt;b&gt;surpriza&lt;/b&gt;</h3>') && str_contains($cos, 'Un cadou &amp; atât')
    && str_contains($cos, 'Bravo: <strong>Șosete demo cu pinguini, mărimea 23-26</strong> &lt;script&gt;alert(1)&lt;/script&gt;')
    && !str_contains($cos, '<script>alert(1)') && !str_contains($cos, '<b>surpriza</b>') && str_contains($cos, '>Vreau cadoul<'), '');
$checkout = $cerere('GET', '/checkout', $jar)['corp'];
$verifica('checkout: „Schimbă” în locul lui „Modifică”, titlul ferestrei scăpat', str_contains($checkout, 'aria-haspopup="dialog">Schimbă</a>')
    && str_contains($checkout, '>Alege-ți &lt;b&gt;surpriza&lt;/b&gt;</h4>'));
$db->exec('UPDATE cadouri SET prag = prag + 1000');
$verifica('checkout: rândul „Mai adaugă” scris în admin, cu {suma} și ghilimelele scăpate',
    str_contains($cerere('GET', '/checkout', $jar)['corp'], 'Încă <strong>950,00 lei</strong> până la &quot;cadou&quot;'));
$db->exec('UPDATE cadouri SET prag = prag - 1000');
$verifica('previzualizarea din admin folosește textele site-ului', str_contains($cerere('GET', '/admin/cadouri', $jarAdmin)['corp'], 'Alege-ți &lt;b&gt;surpriza&lt;/b&gt;'));
$listaAdmin = $cerere('GET', '/admin/cadouri', $jarAdmin)['corp'];
$cerere('POST', '/admin/cadouri/texte', $jarAdmin, ['_csrf' => $csrf($listaAdmin), 'cadouri_text_titlu' => '', 'cadouri_text_subtitlu' => '',
    'cadouri_text_ales' => 'Ai ales: {cadou}. Primești cadoul în colet, la preț 0.', 'cadouri_text_alege' => '', 'cadouri_text_modifica' => '',
    'cadouri_text_mai_adauga' => '']);
$alegeMarime((string) $cM, '23-26'); // „Mai adaugă” de mai sus (pragurile urcate) a scos alegerea
$cos = $cerere('GET', '/cos', $jar)['corp'];
$verifica('textele golite (sau scrise exact ca azi) se țin goale: site-ul arată din nou textele de azi',
    $unu("SELECT COUNT(*) FROM settings WHERE `key` LIKE 'cadouri\\_text\\_%' AND `value` <> ''") === '0' && str_contains($cos, '>Alege un cadou</h3>')
    && str_contains($cos, 'Ai ales: <strong>Șosete demo cu pinguini, mărimea 23-26</strong>. Primești cadoul în colet, la preț 0.'),
    $unu("SELECT GROUP_CONCAT(CONCAT(`key`, '=', `value`)) FROM settings WHERE `key` LIKE 'cadouri\\_text\\_%'") . ' ' . mb_substr((string) preg_replace('#<style>.*?</style>|<script>.*?</script>#s', '', preg_match('#<section class="cadouri.*?</section>#s', $cos, $mm) === 1 ? $mm[0] : ''), 0, 1500));
$alege('0');

// ── E. Pluginul oprit și „se oprește” ────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== E. Pluginul oprit și „se oprește”: totul ca fără plugin');
$normal = static fn (string $html): string => (string) preg_replace(['/name="checkout_form_token" value="[^"]*"/',
    '/name="checkout_form_rendered_at" value="[^"]*"/', '/checkout-[0-9a-f]{10}/', '/"_csrf" value="[^"]*"/', '/data-checkout-instance="[^"]*"/'], '', $html);
$umple(2);
$alege((string) $c1); // o alegere rămasă în sesiune
$cuPlugin = [$cerere('GET', '/cos', $jar)['corp'], $cerere('GET', '/checkout', $jar)['corp']];
$licenta('toate', 'cadouri_checkout=oprit');
$opritCos = $normal($cerere('GET', '/cos', $jar)['corp']);
$opritCheckout = $normal($cerere('GET', '/checkout', $jar)['corp']);
$verifica('oprit: coșul și checkout-ul fără niciun semn al cadourilor, cuponul la locul lui (sub produse)', !str_contains($opritCos, 'cadouri')
    && !str_contains($opritCheckout, 'data-cadouri') && !str_contains($opritCos, 'cupon-sumar')
    && preg_match('#bv-cart-v2__coupon-area">\s*<form method="post" action="/cos/cupon"#s', $opritCos) === 1, '');
$r = $cerere('POST', '/cos/cadou', $jar, ['jeton' => $jetonCadou($cuPlugin[0]), 'cadou' => (string) $c1]);
$verifica('oprit: POST /cos/cadou → 404', $r['cod'] === 404, (string) $r['cod']);
$verifica('oprit: /admin/cadouri → 403 „Modulul nu este inclus în abonament”', $cerere('GET', '/admin/cadouri', $jarAdmin)['cod'] === 403);
[, $oOprit, $lOprit] = $plaseaza('cod');
$verifica('oprit: comanda plasată cu o alegere rămasă în sesiune nu primește nicio linie de cadou', $oOprit !== null
    && array_filter($lOprit, static fn (array $l): bool => (int) ($l['cadou_id'] ?? 0) > 0) === [] && ($oOprit['cadou_id'] ?? null) === null);
// Pornit, fără niciun cadou de arătat: același coș și checkout ca oprit (octet cu octet, după jetoanele formularului).
$umple(2);
$cerere('GET', '/cos', $jar); // mesajul „Produs adăugat în coș” se arată o dată
$opritCos = $normal($cerere('GET', '/cos', $jar)['corp']);
$opritCheckout = $normal($cerere('GET', '/checkout', $jar)['corp']);
$licenta('toate');
$db->exec('UPDATE cadouri SET activ = 0');
$pornitCos = $normal($cerere('GET', '/cos', $jar)['corp']);
$pornitCheckout = $normal($cerere('GET', '/checkout', $jar)['corp']);
if ($pornitCos !== $opritCos) {
    file_put_contents($dosarDev . '/test-cadouri-cos-oprit.html', $opritCos);
    file_put_contents($dosarDev . '/test-cadouri-cos-pornit.html', $pornitCos);
}
$verifica('pornit fără niciun cadou activ: coșul octet cu octet ca oprit', $pornitCos === $opritCos, strlen($pornitCos) . ' / ' . strlen($opritCos));
$verifica('pornit fără niciun cadou activ: checkout-ul octet cu octet ca oprit', $pornitCheckout === $opritCheckout,
    strlen($pornitCheckout) . ' / ' . strlen($opritCheckout));
$db->exec('UPDATE cadouri SET activ = 1');
$licenta('toate', 'cadouri_checkout=se_opreste');
$cos = $normal($cerere('GET', '/cos', $jar)['corp']);
$verifica('„se oprește”: coșul fără cadouri (nimic nou), adminul încă deschis', !str_contains($cos, 'data-cadouri') && $cos === $opritCos
    && $cerere('GET', '/admin/cadouri', $jarAdmin)['cod'] === 200);
$licenta('toate');

// ── F. Chromium ───────────────────────────────────────────────────────────────────────────────────────────────────────
if (!$faraBrowser) {
    $scrie('');
    $scrie('== F. În Chromium (desktop 1366 px, telefon 390 px)');
    $dosarCapturi = (string) (getenv('CMS_DEV_CAPTURI_CADOURI') ?: $dosarDev . '/cadouri');
    @mkdir($dosarCapturi, 0775, true);
    // Capturile cu nume obișnuite (numele cu HTML al cadoului al treilea și-a făcut treaba în C); comanda cu cadou din admin e cea
    // de la ramburs.
    $db->prepare("UPDATE cadouri SET nume = 'Cutie cadou demo', descriere = 'Trei ceaiuri demo, într-o cutie' WHERE id = :id")->execute(['id' => $c3]);
    $db->prepare("UPDATE cadouri SET descriere = 'Un ceai demo din partea noastră' WHERE id = :id")->execute(['id' => $c1]);
    $env = ['CMS_DEV_URL=' . $baza, 'CMS_DEV_PRODUS_COS=' . $pCos, 'CMS_DEV_CADOU=' . $c1, 'CMS_DEV_CADOU_BLOCAT=' . $c2, 'CMS_DEV_CADOU_EDITOR=' . $c2,
        'CMS_DEV_CADOU_MARIMI=' . $cM,
        'CMS_DEV_COMANDA=' . (string) ($comandaCuCadou['order_number'] ?? ''), 'CMS_DEV_ADMIN_EMAIL=' . $adminEmail, 'CMS_DEV_PAROLA=' . $parolaAdmin,
        'CMS_DEV_CAPTURI=' . $dosarCapturi, 'NO_PROXY=*', 'no_proxy=*'];
    $iesire = [];
    exec('env -u http_proxy -u https_proxy -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u all_proxy ' . implode(' ', array_map('escapeshellarg', $env))
        . ' node ' . escapeshellarg(__DIR__ . '/cadouri-browser.cjs') . ' 2>&1', $iesire, $codNode);
    $rezultate = json_decode((string) end($iesire), true);
    if (!is_array($rezultate) || $rezultate === []) {
        $verifica('Chromium a rulat', false, 'cod ' . $codNode . ': ' . implode("\n", array_slice($iesire, -15)));
    } else {
        foreach ($rezultate as $rezultat) {
            $verifica((string) $rezultat['eticheta'], (bool) $rezultat['ok'], (string) $rezultat['detalii']);
        }
        $scrie('  INFO  capturile: ' . $dosarCapturi);
    }
}

// ── G. Curățenia ───────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== G. Curățenia');
$puneLaLoc();
$verifica('baza pusă la loc: CHECKSUM TABLE identic pe fiecare tabel', $sumeBaza() === $sumeInainte,
    implode(', ', array_keys(array_diff_assoc($sumeBaza(), $sumeInainte))));
clearstatcache();
$eroriNoi = is_file($fisierErori) ? (string) file_get_contents($fisierErori, false, null, $pozitieErori) : '';
$verifica('jurnalul PHP fără avertismente sau erori noi', !preg_match('/PHP (Warning|Fatal|Parse|Notice|Deprecated)/', $eroriNoi), mb_substr($eroriNoi, 0, 800));

$scrie('');
$scrie('Rezultat: ' . $trecute . ' trecute, ' . $esuate . ' eșuate. Raport: ' . $fisierRaport);
exit($esuate === 0 ? 0 : 1);
