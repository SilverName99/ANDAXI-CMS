<?php

declare(strict_types=1);

/**
 * „FANbox doar cu plata online cu cardul” (15 dec 2026, cerută de Bioscem; pluginul `livrare_fan`; docs/PLUGINURI.md, „Livrare
 * FAN Courier”; ShippingPricing::fanboxDoarCard): bifa din Setări livrare, oprită implicit. Cu serverul de dezvoltare (îl pornește
 * dacă nu merge), pe baza de test cu datele demo, cu EuPlătesc (cheile inventate) și ordinul de plată pornite:
 *
 *   tools/dev/php.sh tools/dev/test-fanbox-card.php                 # A–G
 *   tools/dev/php.sh tools/dev/test-fanbox-card.php --fara-browser  # fără partea F (Chromium)
 *
 * A. Fără server: valoarea implicită (oprită), citirea bifei.
 * B. Setarea oprită (implicit): checkout-ul fără nimic din ea (nici nota, nici atributele, nici stilurile, nici scriptul);
 *    FANbox + ramburs se plasează, ca înainte.
 * C. Setarea pornită: nota din eticheta FANbox, rambursul și OP-ul libere cât FANbox nu e ales; FANbox + ramburs și FANbox + OP
 *    refuzate (mesajul, nicio comandă); după refuz, checkout-ul cu FANbox ales din sesiune: rambursul și OP-ul blocate de la prima
 *    afișare, cu motivul, plata pe card; FANbox + card și fără FANbox + ramburs se plasează; prețul transportului la FANbox (cotarea
 *    și comanda) e același ca cu setarea oprită.
 * D. Setarea pornită, fără nicio plată cu cardul: FANbox nu apare; FANbox + ramburs trimis de mână e refuzat, iar alegerea FANbox
 *    rămasă în sesiune nu schimbă transportul din checkout (cel la adresă).
 * E. Adminul (Setări livrare): bifa în formular, salvată pusă, din tab-ul „Curier FAN” (rămâne pusă) și scoasă (formularul întreg,
 *    ca din browser, cu câmpurile form= ale contului FAN).
 * F. În Chromium (tools/dev/fanbox-card-browser.cjs), desktop 1366 px și telefon 390 px: bifa FANbox blochează rambursul și OP-ul
 *    (gri, cu motivul), mută plata pe card, debifată le eliberează; ridicarea de la sediu debifează FANbox și le eliberează; cu
 *    setarea oprită nu blochează nimic. Capturile în $CMS_DEV_DIR/fanbox-card/.
 * G. Curățenia: toată baza (fiecare tabel) e pusă la loc, verificat cu CHECKSUM TABLE; licența „toate”, sesiunile, emailurile
 *    capturate; jurnalul PHP fără avertismente noi.
 *
 * Raportul: $CMS_DEV_DIR/test-fanbox-card-raport.txt. Cod de ieșire 0 doar dacă totul a trecut. Doar date inventate.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
require_once $radacina . '/bootstrap.php';
require_once __DIR__ . '/lib/salvari-admin.php';

use App\Support\Database;
use App\Support\Paths;
use App\Support\ResponseCache;
use App\Support\Settings;
use App\Support\ShippingPricing;

$faraBrowser = in_array('--fara-browser', $argv, true);
$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$fisierRaport = $dosarDev . '/test-fanbox-card-raport.txt';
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
$scrie('Test „FANbox doar cu plata online cu cardul” ANDAXI-CMS — ' . date('Y-m-d H:i:s') . ', PHP ' . PHP_VERSION);

// ── A. Fără server ───────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== A. Setarea, fără server');
$verifica('implicit oprită (Settings::DEFAULTS: fanbox_doar_card = 0)', (Settings::all(null)['fanbox_doar_card'] ?? null) === '0'
    && !ShippingPricing::fanboxDoarCard(Settings::all(null)) && !ShippingPricing::fanboxDoarCard([]));
$verifica('pornită doar cu „1”', ShippingPricing::fanboxDoarCard(['fanbox_doar_card' => '1'])
    && !ShippingPricing::fanboxDoarCard(['fanbox_doar_card' => '0']) && !ShippingPricing::fanboxDoarCard(['fanbox_doar_card' => 'da']));

// ── Serverul și baza ─────────────────────────────────────────────────────────────────────────────────────────────────
$port = (int) (getenv('CMS_DEV_PORT') ?: '8701');
$baza = 'http://127.0.0.1:' . $port;
$browser = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
$cerere = static function (string $metoda, string $cale, ?string $jar = null, array|string $date = []) use ($baza, $browser): array {
    $primite = [];
    $c = curl_init($baza . $cale);
    curl_setopt_array($c, [
        CURLOPT_CUSTOMREQUEST => $metoda, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOPROXY => '*',
        CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['User-Agent: ' . $browser, 'Accept: text/html,application/xhtml+xml,*/*;q=0.8'],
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
$unu = static function (string $sql, array $param = []) use ($db): string {
    $stmt = $db->prepare($sql);
    $stmt->execute($param);
    $valoare = $stmt->fetchColumn();
    return $valoare === false || $valoare === null ? '' : (string) $valoare;
};
$idProdus = (int) $unu("SELECT id FROM products WHERE slug = 'ceai-de-menta' AND deleted_at IS NULL AND is_active = 1");
$idLocker = (int) $unu('SELECT MIN(id) FROM fan_lockers');
if ($idProdus <= 0 || $idLocker <= 0) {
    $scrie('EROARE: datele demo nu au produsul ceai-de-menta sau puncte FANbox (fan_lockers)');
    exit(1);
}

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
$fisierErori = $dosarDev . '/php-erori.log';
$pozitieErori = is_file($fisierErori) ? (int) filesize($fisierErori) : 0;
$parolaAdmin = trim((string) @file_get_contents($dosarDev . '/admin-parola.txt'));
$adminEmail = (string) (getenv('CMS_DEV_ADMIN_EMAIL') ?: 'admin@exemplu.ro');
$jaruri = [];
$jar = static function (string $nume) use ($dosarDev, &$jaruri): string {
    $cale = $dosarDev . '/test-fanbox-card-' . $nume . '-' . getmypid() . '.txt';
    @unlink($cale);
    $jaruri[] = $cale;
    return $cale;
};

$puneLaLoc = static function () use ($db, $tabeleBaza, $instantaneu, $radacina, &$jaruri, $sesiuniInainte, $amPornitServerul,
    $mailuriInainte, $dosarDev): void {
    exec(escapeshellarg($radacina . '/tools/dev/php.sh') . ' ' . escapeshellarg($radacina . '/tools/dev/licenta.php') . ' toate >/dev/null 2>&1');
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
    salvari_pune_la_loc($db, $tabeleBaza, $instantaneu);
    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    ResponseCache::purgePageCache();
    foreach (array_diff(glob(Paths::stocare('sessions') . '/sess_*') ?: [], $sesiuniInainte) as $sesiune) {
        @unlink($sesiune);
    }
    foreach (array_diff(glob($dosarDev . '/mail/*') ?: [], $mailuriInainte) as $mail) {
        @unlink($mail);
    }
    foreach ($jaruri as $cale) {
        @unlink($cale);
    }
    $jaruri = [];
    if ($amPornitServerul) {
        exec(escapeshellarg($radacina . '/tools/dev/server.sh') . ' --opreste >/dev/null 2>&1');
    }
};
register_shutdown_function(static function () use ($puneLaLoc): void {
    $puneLaLoc();
});
exec(escapeshellarg($radacina . '/tools/dev/php.sh') . ' ' . escapeshellarg($radacina . '/tools/dev/licenta.php') . ' toate 2>&1', $iesireLicenta, $codLicenta);
if ($codLicenta !== 0) {
    $scrie('EROARE: licența „toate” nu s-a pus');
    exit(1);
}

$setare = static function (string $cheie, ?string $valoare) use ($db): void {
    if ($valoare === null) {
        $db->prepare('DELETE FROM settings WHERE `key` = :k')->execute(['k' => $cheie]);
    } else {
        $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
            ->execute(['k' => $cheie, 'v' => $valoare]);
    }
    ResponseCache::purgePageCache();
};
// FANbox oferit, cu prețurile fixe (12,50 lei la FANbox, 19 lei la adresă, pragul de gratuitate peste coș); un singur card,
// EuPlătesc (cheile inventate; nicio cerere nu pleacă spre el, formularul doar se afișează), OP-ul pornit; fără BT, Stripe,
// ERP, AWB automat și ridicare. Setarea testată: fără rând (implicit), apoi pusă pe caz.
foreach ([
    'shipping_fixed_enabled' => '1', 'shipping_fixed_base' => '19', 'shipping_fixed_extra_km' => '0', 'shipping_fixed_fanbox' => '12.50',
    'shipping_fixed_fanbox_enabled' => '1', 'fan_live_tariff_enabled' => '0', 'shipping_free_bucharest' => '5000', 'shipping_free_province' => '5000',
    'shipping_pickup_enabled' => '0',
    'euplatesc_enabled' => '1', 'euplatesc_merchant_id' => 'comerciant-test', 'euplatesc_secret_key' => '00112233445566778899AABBCCDDEEFF',
    'stripe_enabled' => '0', 'bt_ipay_enabled' => '0', 'bank_transfer_enabled' => '1',
    'erp_enabled' => '0', 'fan_awb_auto' => '0', 'cache_pages_enabled' => '0',
] as $cheie => $valoare) {
    $setare($cheie, $valoare);
}
$setare('fanbox_doar_card', null);

$campuriFacturare = [
    'billing_first_name' => 'Test', 'billing_last_name' => 'Fanbox', 'billing_phone' => '0700000783',
    'billing_email' => 'test-fanbox-card@exemplu.ro', 'billing_street' => 'Strada Exemplului', 'billing_street_no' => '12',
    'billing_city' => 'Cluj-Napoca', 'billing_county' => 'Cluj', 'billing_postcode' => '400001',
    'shipping_same_as_billing' => '1', 'has_shipping_toggle' => '1', 'accept_terms' => '1',
];
$mesajRefuz = 'Livrarea la FANbox se poate doar cu plata online cu cardul. Alege plata cu cardul sau livrarea la adresă.';
/**
 * O comandă prin site: produsul pus în coș (dacă se cere), pagina checkout-ului (jetonul), apoi trimiterea, cu FANbox (punctul
 * demo) sau fără, și metoda de plată dată. Încercările anti-robot de dinainte se scot (limita e pe adresa IP, aceeași la toate testele).
 */
$plaseaza = static function (string $j, string $plata, bool $laFanbox, bool $adaugaInCos = true) use ($cerere, $db, $idProdus, $idLocker,
    $campuriFacturare): array {
    if ($adaugaInCos) {
        $cerere('POST', '/cos/adauga/' . $idProdus, $j, ['quantity' => '1']);
    }
    $pagina = $cerere('GET', '/checkout', $j)['corp'];
    preg_match('/name="checkout_form_token" value="([^"]*)"/', $pagina, $token);
    preg_match('/name="checkout_form_rendered_at" value="([^"]*)"/', $pagina, $randat);
    sleep(3); // garda anti-bot cere câteva secunde între afișare și trimitere
    $db->exec('DELETE FROM checkout_submit_logs');
    $ultima = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM orders')->fetchColumn();
    $trimis = $cerere('POST', '/checkout', $j, ['checkout_form_token' => $token[1] ?? '', 'checkout_form_rendered_at' => $randat[1] ?? '',
        'payment_method' => $plata] + $campuriFacturare + ($laFanbox ? ['livrare_fanbox' => '1', 'fan_locker_id' => (string) $idLocker] : []));
    $comanda = $db->query('SELECT id, order_number, payment_method, fan_locker_id, shipping_method, shipping_cost, total FROM orders WHERE id > '
        . $ultima . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    return ['pagina' => $pagina, 'trimis' => $trimis, 'comanda' => is_array($comanda) ? $comanda : null];
};
// Plasată: comanda e în bază, iar răspunsul e pagina de mulțumire (302) sau formularul procesatorului de card (200), nu checkout-ul.
$plasata = static fn (array $r): bool => is_array($r['comanda']) && in_array($r['trimis']['cod'], [200, 302], true)
    && ($r['trimis']['antete']['location'] ?? '') !== '/checkout';
$refuzata = static fn (array $r): bool => $r['comanda'] === null && $r['trimis']['cod'] === 302 && ($r['trimis']['antete']['location'] ?? '') === '/checkout';
$descrie = static fn (array $r): string => 'cod ' . $r['trimis']['cod'] . ' → ' . ($r['trimis']['antete']['location'] ?? '-') . '; '
    . json_encode($r['comanda'], JSON_UNESCAPED_UNICODE);
/** Radio-ul unei metode de plată din checkout (eticheta <input …> întreagă), sau '' dacă lipsește. */
$radio = static fn (string $html, string $metoda): string => preg_match('#<input type="radio" name="payment_method" value="' . preg_quote($metoda, '#')
    . '"[^>]*>#', $html, $m) === 1 ? $m[0] : '';
$motive = static fn (string $html): array => preg_match_all('#<span class="bv-checkout-v3__method-motiv" data-fanbox-motiv( hidden)?>Nu se poate cu livrarea la FANbox</span>#',
    $html, $m) > 0 ? $m[1] : [];
$cotare = static fn (string $j): array => (array) json_decode($cerere('POST', '/api/checkout/shipping-quote', $j, ['livrare_fanbox' => '1',
    'fan_locker_id' => (string) $idLocker, 'billing_county' => 'Cluj', 'billing_city' => 'Cluj-Napoca', 'billing_street' => 'Strada Exemplului',
    'billing_street_no' => '12', 'billing_postcode' => '400001'])['corp'], true);

// ── B. Setarea oprită (implicit) ─────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== B. Setarea oprită (implicit): checkout-ul și comanda ca înainte');
$jOprit = $jar('oprit');
$cerere('POST', '/cos/adauga/' . $idProdus, $jOprit, ['quantity' => '1']);
$cotareOprita = $cotare($jOprit);
$paginaOprita = $cerere('GET', '/checkout', $jOprit)['corp'];
$urmeNoi = array_values(array_filter(['data-fanbox-doar-card', 'doar cu plata online cu cardul', 'data-fanbox-fara-card', 'data-fanbox-motiv',
    'bv-checkout-v3__method-motiv', 'bv-checkout-v3__fanbox-card', 'sincronizeazaPlataFanbox', 'Nu se poate cu livrarea la FANbox'],
    static fn (string $urma): bool => str_contains($paginaOprita, $urma)));
$verifica('checkout-ul cu FANbox oferit, fără nimic din setare (nota, atributele, stilurile, scriptul)',
    str_contains($paginaOprita, 'name="livrare_fanbox"') && $urmeNoi === [] && $radio($paginaOprita, 'cod') !== ''
    && !str_contains($radio($paginaOprita, 'cod'), 'disabled') && $radio($paginaOprita, 'bank_transfer') !== '', implode(', ', $urmeNoi));
$opritFanboxRamburs = $plaseaza($jOprit, 'cod', true, false);
$c = $opritFanboxRamburs['comanda'];
$verifica('FANbox + ramburs se plasează (comanda la FANbox, cu ramburs)', $plasata($opritFanboxRamburs) && is_array($c)
    && $c['payment_method'] === 'cod' && (int) $c['fan_locker_id'] === $idLocker && $c['shipping_method'] === 'fan_box',
    $descrie($opritFanboxRamburs));
$verifica('cotarea transportului la FANbox: 12,50 lei', ($cotareOprita['ok'] ?? false) === true && abs((float) ($cotareOprita['shipping'] ?? -1) - 12.5) < 0.005,
    json_encode($cotareOprita, JSON_UNESCAPED_UNICODE));

// ── C. Setarea pornită, cu EuPlătesc și OP ───────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== C. Setarea pornită (EuPlătesc și OP pornite)');
$setare('fanbox_doar_card', '1');
$jPornit = $jar('pornit');
$cerere('POST', '/cos/adauga/' . $idProdus, $jPornit, ['quantity' => '1']);
$cotarePornita = $cotare($jPornit);
$verifica('cotarea transportului la FANbox: aceeași ca cu setarea oprită', $cotarePornita === $cotareOprita,
    json_encode([$cotareOprita, $cotarePornita], JSON_UNESCAPED_UNICODE));
// Cotarea a ales FANbox în sesiune; se scoate, ca pagina să arate checkout-ul cu FANbox neales.
$cerere('POST', '/api/checkout/shipping-quote', $jPornit, ['livrare_fanbox' => '0', 'billing_county' => 'Cluj']);
$paginaPornita = $cerere('GET', '/checkout', $jPornit)['corp'];
$verifica('eticheta FANbox are nota „(doar cu plata online cu cardul)”',
    preg_match('#data-fanbox-eticheta[^>]*>Livrare la FANbox — 12\.50 lei</span>\s*<span class="bv-checkout-v3__fanbox-card" data-fanbox-doar-card>'
        . '\(doar cu plata online cu cardul\)</span></span>#u', $paginaPornita) === 1);
$verifica('FANbox neales: rambursul și OP-ul libere (marcate pentru script), motivul ascuns, plata pe card',
    str_contains($radio($paginaPornita, 'cod'), 'data-fanbox-fara-card') && !str_contains($radio($paginaPornita, 'cod'), 'disabled')
    && str_contains($radio($paginaPornita, 'bank_transfer'), 'data-fanbox-fara-card') && !str_contains($radio($paginaPornita, 'bank_transfer'), 'disabled')
    && !str_contains($radio($paginaPornita, 'euplatesc'), 'data-fanbox-fara-card') && $motive($paginaPornita) === [' hidden', ' hidden']
    && str_contains($radio($paginaPornita, 'euplatesc'), 'checked') && str_contains($paginaPornita, 'sincronizeazaPlataFanbox(activ);'),
    $radio($paginaPornita, 'cod') . ' | ' . $radio($paginaPornita, 'bank_transfer') . ' | ' . json_encode($motive($paginaPornita)));

$pornitFanboxRamburs = $plaseaza($jPornit, 'cod', true, false);
$dupaRefuz = $cerere('GET', '/checkout', $jPornit)['corp'];
$verifica('FANbox + ramburs refuzat: înapoi în checkout, cu mesajul, nicio comandă', $refuzata($pornitFanboxRamburs)
    && str_contains($dupaRefuz, htmlspecialchars($mesajRefuz, ENT_QUOTES)), $descrie($pornitFanboxRamburs));
// FANbox rămâne ales în sesiune după refuz: rambursul și OP-ul blocate de la prima afișare, plata trecută pe card.
$verifica('după refuz, FANbox ales (din sesiune): rambursul și OP-ul blocate cu motivul vizibil, plata pe card, „Plata la ridicarea din FANbox”',
    str_contains($dupaRefuz, 'data-fanbox-toggle checked') && str_contains($radio($dupaRefuz, 'cod'), ' disabled')
    && str_contains($radio($dupaRefuz, 'bank_transfer'), ' disabled') && !str_contains($radio($dupaRefuz, 'cod'), 'checked')
    && str_contains($radio($dupaRefuz, 'euplatesc'), 'checked') && $motive($dupaRefuz) === ['', '']
    && str_contains($dupaRefuz, '<span data-ramburs-sub>Plata la ridicarea din FANbox</span>'),
    $radio($dupaRefuz, 'cod') . ' | ' . $radio($dupaRefuz, 'bank_transfer') . ' | ' . $radio($dupaRefuz, 'euplatesc') . ' | ' . json_encode($motive($dupaRefuz)));
$pornitFanboxOp = $plaseaza($jPornit, 'bank_transfer', true, false);
$verifica('FANbox + ordin de plată refuzat, nicio comandă', $refuzata($pornitFanboxOp)
    && str_contains($cerere('GET', '/checkout', $jPornit)['corp'], htmlspecialchars($mesajRefuz, ENT_QUOTES)), $descrie($pornitFanboxOp));
$pornitFanboxCard = $plaseaza($jPornit, 'euplatesc', true, false);
$c = $pornitFanboxCard['comanda'];
$verifica('FANbox + card (EuPlătesc) se plasează: comanda la FANbox, cu cardul, formularul EuPlătesc',
    $plasata($pornitFanboxCard) && is_array($c) && $c['payment_method'] === 'euplatesc' && (int) $c['fan_locker_id'] === $idLocker
    && $c['shipping_method'] === 'fan_box' && str_contains($pornitFanboxCard['trimis']['corp'], 'name="amount"'), $descrie($pornitFanboxCard));
$verifica('aceleași prețuri: transportul și totalul comenzii cu cardul = cele ale comenzii FANbox + ramburs cu setarea oprită',
    is_array($c) && is_array($opritFanboxRamburs['comanda']) && (float) $c['shipping_cost'] === (float) $opritFanboxRamburs['comanda']['shipping_cost']
    && (float) $c['total'] === (float) $opritFanboxRamburs['comanda']['total'] && abs((float) $c['shipping_cost'] - 12.5) < 0.005,
    json_encode([$c, $opritFanboxRamburs['comanda']], JSON_UNESCAPED_UNICODE));
$jPornitAdresa = $jar('pornit-adresa');
$pornitAdresaRamburs = $plaseaza($jPornitAdresa, 'cod', false);
$c = $pornitAdresaRamburs['comanda'];
$verifica('fără FANbox, ramburs: se plasează (la adresă, cu ramburs)', $plasata($pornitAdresaRamburs) && is_array($c) && $c['payment_method'] === 'cod'
    && (int) ($c['fan_locker_id'] ?? 0) === 0 && $c['shipping_method'] !== 'fan_box', $descrie($pornitAdresaRamburs));

// ── D. Setarea pornită, fără nicio plată cu cardul ───────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== D. Setarea pornită, fără nicio plată cu cardul');
$setare('euplatesc_enabled', '0');
$jFaraCard = $jar('fara-card');
$cerere('POST', '/cos/adauga/' . $idProdus, $jFaraCard, ['quantity' => '1']);
$paginaFaraCard = $cerere('GET', '/checkout', $jFaraCard)['corp'];
$verifica('FANbox nu apare în checkout (nici nota, nici blocarea plăților); rambursul și OP-ul ca înainte',
    !str_contains($paginaFaraCard, 'name="livrare_fanbox"') && !str_contains($paginaFaraCard, 'data-fanbox-block')
    && !str_contains($paginaFaraCard, 'data-fanbox-doar-card') && !str_contains($paginaFaraCard, 'data-fanbox-fara-card')
    && !str_contains($paginaFaraCard, 'data-fanbox-motiv') && $radio($paginaFaraCard, 'euplatesc') === ''
    && $radio($paginaFaraCard, 'cod') !== '' && !str_contains($radio($paginaFaraCard, 'cod'), 'disabled') && $radio($paginaFaraCard, 'bank_transfer') !== ''
    && !str_contains($paginaFaraCard, 'bv-checkout-v3__method-motiv'));
$faraCardFanbox = $plaseaza($jFaraCard, 'cod', true, false);
$dupaRefuzFaraCard = $cerere('GET', '/checkout', $jFaraCard)['corp'];
$verifica('FANbox + ramburs trimis de mână: refuzat, nicio comandă', $refuzata($faraCardFanbox)
    && str_contains($dupaRefuzFaraCard, htmlspecialchars($mesajRefuz, ENT_QUOTES)), $descrie($faraCardFanbox));
// FANbox nu se oferă, deci alegerea lui rămasă în sesiune (din cererea refuzată) nu mai schimbă transportul: 19 lei, nu 12,50.
$verifica('după refuz, transportul din checkout e cel la adresă (19,00 lei), nu cel al FANbox-ului rămas în sesiune',
    preg_match('#data-checkout-shipping>([0-9.]+) lei<#', $dupaRefuzFaraCard, $transportFaraCard) === 1 && $transportFaraCard[1] === '19.00',
    $transportFaraCard[1] ?? 'lipsă');
$setare('euplatesc_enabled', '1');

// ── E. Adminul: Setări livrare ───────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== E. Adminul: bifa din Setări livrare');
/**
 * Câmpurile trimise de formularul cu id-ul dat, ca dintr-un browser: input-urile (bifele și radio-urile doar puse), listele
 * (opțiunile alese, altfel prima) și textarea-urile, din formular și din afara lui cu form="<id>" (contul FAN, în tab-ul
 * „Curier FAN”); cele dezactivate nu. @return list<array{0: string, 1: string}>
 */
$campuriFormular = static function (string $html, string $idFormular): array {
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xp = new DOMXPath($dom);
    $campuri = [];
    foreach ($xp->query('//*[self::input or self::select or self::textarea][@name][(ancestor::form[@id="' . $idFormular . '"] and not(@form))'
        . ' or @form="' . $idFormular . '"]') ?: [] as $el) {
        if (!$el instanceof DOMElement || $el->hasAttribute('disabled')) {
            continue;
        }
        $nume = $el->getAttribute('name');
        if ($el->tagName === 'textarea') {
            $campuri[] = [$nume, (string) preg_replace('/^\n/', '', $el->textContent)];
        } elseif ($el->tagName === 'select') {
            $alese = $xp->query('.//option[@selected]', $el);
            $optiuni = $alese !== false && $alese->length > 0 ? $alese : $xp->query('.//option[1]', $el);
            foreach ($optiuni ?: [] as $optiune) {
                if ($optiune instanceof DOMElement) {
                    $campuri[] = [$nume, $optiune->hasAttribute('value') ? $optiune->getAttribute('value') : trim($optiune->textContent)];
                }
                if (!$el->hasAttribute('multiple')) {
                    break;
                }
            }
        } else {
            $tip = strtolower($el->getAttribute('type') ?: 'text');
            if (in_array($tip, ['submit', 'button', 'reset', 'file', 'image'], true)) {
                continue;
            }
            if (in_array($tip, ['checkbox', 'radio'], true) && !$el->hasAttribute('checked')) {
                continue;
            }
            $campuri[] = [$nume, $el->hasAttribute('value') ? $el->getAttribute('value') : (in_array($tip, ['checkbox', 'radio'], true) ? 'on' : '')];
        }
    }
    return $campuri;
};
$corpFormular = static fn (array $campuri): string => implode('&', array_map(static fn (array $c): string => rawurlencode($c[0]) . '=' . rawurlencode($c[1]), $campuri));
$bifaAdmin = static fn (string $html): string => preg_match('#<input type="checkbox" name="fanbox_doar_card" value="1"\s*(checked)?\s*>#', $html, $m) === 1
    ? (($m[1] ?? '') === 'checked' ? 'pusă' : 'scoasă') : 'lipsă';
$jAdmin = $jar('admin');
$logare = $cerere('POST', '/admin/login', $jAdmin, ['email' => $adminEmail, 'password' => $parolaAdmin]);
$setare('fanbox_doar_card', null);
$paginaAdmin = $cerere('GET', '/admin/settings/shipping', $jAdmin);
$campuri = $campuriFormular($paginaAdmin['corp'], 'setari-livrare-form');
$verifica('Setări livrare: bifa „FANbox doar cu plata online cu cardul” în formular, lângă „Oferă livrare la FANbox”, scoasă implicit',
    $logare['cod'] === 302 && $paginaAdmin['cod'] === 200 && $bifaAdmin($paginaAdmin['corp']) === 'scoasă'
    && preg_match('#name="shipping_fixed_fanbox_enabled".*?</p>\s*<label[^>]*>\s*<input type="checkbox" name="fanbox_doar_card"#s', $paginaAdmin['corp']) === 1
    && str_contains($paginaAdmin['corp'], 'FANbox doar cu plata online cu cardul') && in_array(['shipping_fixed_fanbox_enabled', '1'], $campuri, true)
    && in_array('fan_client_id', array_column($campuri, 0), true),
    'logare ' . $logare['cod'] . ', pagina ' . $paginaAdmin['cod'] . ', bifa ' . $bifaAdmin($paginaAdmin['corp']) . ', ' . count($campuri) . ' câmpuri');
$salvare = $cerere('POST', '/admin/settings/shipping', $jAdmin, $corpFormular(array_merge($campuri, [['fanbox_doar_card', '1']])));
$dupaPunere = $cerere('GET', '/admin/settings/shipping', $jAdmin)['corp'];
$verifica('salvată pusă: fanbox_doar_card = 1, bifa pusă în pagină', $salvare['cod'] === 302
    && $unu("SELECT `value` FROM settings WHERE `key` = 'fanbox_doar_card'") === '1' && $bifaAdmin($dupaPunere) === 'pusă',
    'cod ' . $salvare['cod'] . ', valoarea ' . $unu("SELECT `value` FROM settings WHERE `key` = 'fanbox_doar_card'") . ', bifa ' . $bifaAdmin($dupaPunere));
$campuriPuse = $campuriFormular($dupaPunere, 'setari-livrare-form');
// Butonul din tab-ul „Curier FAN” trimite același formular, doar cu tab=fan-api: bifa (din tab-ul „Livrare”) rămâne pusă.
$salvare = $cerere('POST', '/admin/settings/shipping', $jAdmin, $corpFormular(array_map(static fn (array $c): array => $c[0] === 'tab'
    ? ['tab', 'fan-api'] : $c, $campuriPuse)));
$verifica('salvată din tab-ul „Curier FAN” (același formular, tab=fan-api): fanbox_doar_card rămâne 1', $salvare['cod'] === 302
    && ($salvare['antete']['location'] ?? '') === '/admin/settings/shipping?tab=fan-api'
    && $unu("SELECT `value` FROM settings WHERE `key` = 'fanbox_doar_card'") === '1',
    'cod ' . $salvare['cod'] . ' → ' . ($salvare['antete']['location'] ?? '-') . ', valoarea ' . $unu("SELECT `value` FROM settings WHERE `key` = 'fanbox_doar_card'"));
$salvare = $cerere('POST', '/admin/settings/shipping', $jAdmin, $corpFormular(array_values(array_filter($campuriPuse,
    static fn (array $c): bool => $c[0] !== 'fanbox_doar_card'))));
$verifica('salvată scoasă (bifa nu se trimite): fanbox_doar_card = 0, bifa scoasă în pagină', in_array(['fanbox_doar_card', '1'], $campuriPuse, true)
    && $salvare['cod'] === 302 && $unu("SELECT `value` FROM settings WHERE `key` = 'fanbox_doar_card'") === '0'
    && $bifaAdmin($cerere('GET', '/admin/settings/shipping', $jAdmin)['corp']) === 'scoasă');

// ── F. Chromium ──────────────────────────────────────────────────────────────────────────────────────────────────────
if (!$faraBrowser) {
    $scrie('');
    $scrie('== F. În Chromium (desktop 1366 px, telefon 390 px)');
    // Salvarea din admin a refăcut setările livrării din formular; cele ale testului din nou, cu ridicarea de la sediu oferită.
    foreach (['shipping_fixed_enabled' => '1', 'shipping_fixed_fanbox_enabled' => '1', 'fan_live_tariff_enabled' => '0', 'euplatesc_enabled' => '1',
        'bank_transfer_enabled' => '1', 'shipping_pickup_enabled' => '1', 'shipping_pickup_address' => 'Strada Exemplului 1, Localitate Demo'] as $cheie => $valoare) {
        $setare($cheie, $valoare);
    }
    $dosarCapturi = (string) (getenv('CMS_DEV_CAPTURI_FANBOX_CARD') ?: $dosarDev . '/fanbox-card');
    @mkdir($dosarCapturi, 0775, true);
    foreach (['pornit' => '1', 'oprit' => null] as $mod => $valoare) {
        $setare('fanbox_doar_card', $valoare);
        $env = ['CMS_DEV_URL=' . $baza, 'CMS_DEV_PRODUS_COS=' . $idProdus, 'CMS_DEV_MOD=' . $mod, 'CMS_DEV_CAPTURI=' . $dosarCapturi, 'NO_PROXY=*', 'no_proxy=*'];
        $iesire = [];
        exec('env -u http_proxy -u https_proxy -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u all_proxy ' . implode(' ', array_map('escapeshellarg', $env))
            . ' node ' . escapeshellarg(__DIR__ . '/fanbox-card-browser.cjs') . ' 2>&1', $iesire, $codNode);
        $rezultate = json_decode((string) end($iesire), true);
        if (!is_array($rezultate) || $rezultate === []) {
            $verifica('Chromium a rulat (setarea ' . $mod . ')', false, 'cod ' . $codNode . ': ' . implode("\n", array_slice($iesire, -15)));
            continue;
        }
        foreach ($rezultate as $rezultat) {
            $verifica('setarea ' . $mod . ', ' . (string) $rezultat['eticheta'], (bool) $rezultat['ok'], (string) $rezultat['detalii']);
        }
    }
    $scrie('  INFO  capturile: ' . $dosarCapturi);
}

// ── G. Curățenia ─────────────────────────────────────────────────────────────────────────────────────────────────────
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
