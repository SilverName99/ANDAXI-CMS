<?php

declare(strict_types=1);

/**
 * Plata cu cardul refuzată, apoi comanda trecută pe ramburs (decembrie 2026; docs/PLUGINURI.md, „Plata cu cardul refuzată,
 * comanda trecută pe altă metodă”).
 *
 * Un magazin a avut o comandă plătită cu cardul prin Banca Transilvania, refuzată de bancă (comanda „eșuată”). Omul i-a pus
 * plata pe ramburs din ✎ de lângă „Plată”, iar comanda a mers mai departe (finalizată, în ERP, facturată, cu AWB). Adminul arăta
 * totuși refuzul ca pe o problemă de acum: „BT: refuzată de bancă” și „Motiv: Plata cu cardul (Banca Transilvania) a fost
 * refuzată…” în listă, panoul „Plată Banca Transilvania — Refuzată de bancă”, cu „Verifică la bancă”, în fereastra comenzii.
 *
 *   tools/dev/php.sh tools/dev/test-plata-schimbata.php [--fara-browser]
 *
 * Pe baza de test cu datele demo (comenzile 1026, 1028, 1034, 1036–1045, 1048, 1057, 1058, rescrise de test cu plăți BT
 * inventate), adminul și contul clientului chemate în proces, banca falsă (tools/dev/lib/bt-fals.php) pe un port liber.
 *
 * A. Regulile (BtIpayPayments::faraBani, incercareRamasaInUrma, esteMotivEsec; PaymentMethods::stareAfisata): o plată fără bani
 *    (refuzată, expirată, eroare, neterminată, eliberată fără încasare) pe o comandă trecută pe altă metodă e istoric; una cu bani
 *    (autorizată, încasată, rambursată, cu punctele STAR încă blocate) nu; plata BT din linkul de plată întreagă al unei comenzi
 *    cu cardul prin alt procesator nici ea.
 * B. Lista și fereastra comenzii: comanda ca cea raportată (ramburs, finalizată, în ERP, cu AWB, motivul refuzului încă scris)
 *    fără eticheta BT și fără „Motiv: …” pe rând, cu `istoric` și rândul estompat în datele ferestrei; una trecută pe OP, cu plata
 *    expirată: „Neplătit”, nu „Eșuat”; plata BT cu bani (încasată) pe o comandă ramburs: la vedere, ca înainte; suma BT încă
 *    blocată pe o comandă trecută pe ramburs înainte de reparație: marcajul roșu „nu se încasează automat”, fără termen. În
 *    Chromium (tools/dev/plata-schimbata-browser.cjs, fără --fara-browser), fereastra: rândul estompat fără butoane, panoul cu
 *    butoanele, respectiv banda roșie cu ce e de făcut și „btipay” printre metodele din ✎.
 * C. Schimbarea metodei (✎, POST /admin/orders/{id}/address): plata BT refuzată → ramburs: motivul șters, „eșuată” → „neplătită”,
 *    plata BT rămâne, jurnalul adminilor are motivul; aceeași metodă trimisă din nou: nimic; nota „Plătită de două ori”: rămâne
 *    (PaymentLink::platitaDeDouaOri); EuPlătesc eșuat → OP: șters; BT → EuPlătesc: motivul șters, „eșuată” rămâne (tot card).
 *    Refuzată (BtIpayPayments::motivFaraSchimbareMetoda), cu ce e de făcut întâi și fără nimic salvat din formular, cât o plată
 *    BT ține bani (autorizată, încasată, încasată parțial, rambursată parțial, doar punctele STAR blocate, diferența prin link,
 *    plata din linkul de plată întreagă al unei comenzi EuPlătesc, o comandă trecută deja pe ramburs) sau e începută acum la
 *    bancă; lăsată după o rambursare integrală, o eliberare, o plată de pe platforma de test, una începută demult, și înapoi pe
 *    `btipay`.
 * D. Banca după schimbare (banca falsă): plata neterminată a unei comenzi trecute pe ramburs, refuzată, nu o mai face „eșuată”
 *    și nu-i scrie motivul; pe o comandă tot BT, da (ca înainte). Autorizată totuși (pagina băncii încă deschisă): nu se
 *    socotește pe comandă (rămâne neplătită, ramburs), nu se eliberează singură, alerta `metoda_schimbata`; metoda pusă la loc
 *    pe `btipay` și „Verifică la bancă”: comanda plătită din ea.
 * E. Încasarea automată (banca falsă): cronul (reîncercarea și ziua 4) și aprobarea din ERP nu încasează suma blocată a unei
 *    comenzi trecute pe ramburs (fără apel la bancă, alerta `metoda_schimbata`); a unei comenzi BT și a plății din linkul de
 *    plată întreagă al unei comenzi EuPlătesc, da (ca înainte).
 * F. ERP-ul (ErpSync::buildPayload): comanda raportată pleacă „ramburs”, neplătită, fără motivul refuzului și fără plata BT.
 * G. Exportul (/admin/orders/export) și contul clientului: „Neplătit” / „unpaid”, nu „Eșuat” / „failed”; filtrul „plată eșuată”
 *    n-o mai prinde.
 * H. Curățenia: toată baza pusă la loc (CHECKSUM TABLE), banca falsă oprită, jurnalul PHP fără avertismente noi.
 *
 * Doar date inventate. Cod de ieșire 0 doar dacă totul a trecut.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
require_once $radacina . '/bootstrap.php';
require_once __DIR__ . '/lib/salvari-admin.php';

use App\Http\Controllers\AdminController;
use App\Http\Controllers\SiteController;
use App\Support\BtIpayPayments;
use App\Support\Database;
use App\Support\ErpSync;
use App\Support\PaymentLink;
use App\Support\PaymentMethods;
use App\Support\Settings;

$faraBrowser = in_array('--fara-browser', $argv, true);

// Ieșirea merge pe STDOUT cu fwrite, nu cu echo: controllerele chemate în proces trimit antete (header()).
$scrie = static function (string $text): void {
    fwrite(STDOUT, $text);
};
$trecute = 0;
$picate = 0;
$verifica = static function (string $nume, bool $ok, string $detaliu = '') use (&$trecute, &$picate, $scrie): void {
    if ($ok) {
        $trecute++;
        $scrie('  ✓ ' . $nume . "\n");
        return;
    }
    $picate++;
    $scrie('  ✗ ' . $nume . ($detaliu !== '' ? ' — ' . mb_substr($detaliu, 0, 1500) : '') . "\n");
};

$app = require $radacina . '/config/app.php';
$db = Database::connection((array) $app['db']);
$demo = ['1026', '1028', '1034', '1036', '1037', '1038', '1039', '1040', '1041', '1043', '1044', '1045', '1048', '1057', '1058'];
if (!$db instanceof PDO || (int) $db->query("SELECT COUNT(*) FROM orders WHERE order_number IN ('" . implode("','", $demo) . "')")->fetchColumn()
    !== count($demo)) {
    $scrie("EROARE: baza de test nu are comenzile demo " . implode(', ', $demo) . "; rulează întâi tools/dev/instaleaza.sh\n");
    exit(1);
}
ErpSync::ensureSchema($db);
if (!BtIpayPayments::areTabele($db)) {
    BtIpayPayments::ensureSchema($db);
}
$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$fisierErori = $dosarDev . '/php-erori.log';
$pozitieErori = is_file($fisierErori) ? (int) filesize($fisierErori) : 0;

// ── Instantaneul bazei, pus la loc la final ──────────────────────────────────────────────────────────────────────────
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
    foreach ($db->query('CHECKSUM TABLE ' . $lista)->fetchAll(PDO::FETCH_NUM) as $r) {
        $sume[(string) $r[0]] = (string) $r[1];
    }
    return $sume;
};
$instantaneu = salvari_instantaneu($db, $tabeleBaza);
$sumeInainte = $sumeBaza();

// ── Banca falsă ──────────────────────────────────────────────────────────────────────────────────────────────────────
$liber = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($liber === false) {
    $scrie("Nu găsesc un port liber: $errstr\n");
    exit(1);
}
$portBt = (int) substr((string) strrchr((string) stream_socket_get_name($liber, false), ':'), 1);
fclose($liber);
$dosarBt = sys_get_temp_dir() . '/bt-fals-plata-schimbata-' . getmypid();
if (!is_dir($dosarBt) && !mkdir($dosarBt, 0700, true) && !is_dir($dosarBt)) {
    $scrie("Nu pot face dosarul băncii false.\n");
    exit(1);
}
file_put_contents($dosarBt . '/cereri.jsonl', '');
$serverBt = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $portBt, $radacina . '/tools/dev/lib/bt-fals.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dosarBt . '/server.log', 'a'], 2 => ['file', $dosarBt . '/server.log', 'a']],
    $tevi,
    $radacina,
    ['BT_FALS_DOSAR' => $dosarBt, 'PATH' => (string) getenv('PATH')],
);
$paginaSalvata = sys_get_temp_dir() . '/plata-schimbata-lista-' . getmypid() . '.html';
$mediuBt = ['BT_IPAY_MODE', 'BT_IPAY_LIVE_USER', 'BT_IPAY_LIVE_PASS', 'BT_IPAY_LIVE_CALLBACK_KEY', 'BT_IPAY_BASE_URL_OVERRIDE'];
$mediuBtInainte = [];
foreach ($mediuBt as $cheie) {
    $mediuBtInainte[$cheie] = getenv($cheie);
}
$pusLaLoc = false;
$puneLaLoc = static function () use (&$pusLaLoc, &$serverBt, $dosarBt, $paginaSalvata, $db, $tabeleBaza, $instantaneu, $mediuBtInainte): void {
    if ($pusLaLoc) {
        return;
    }
    $pusLaLoc = true;
    if (is_resource($serverBt)) {
        proc_terminate($serverBt);
        proc_close($serverBt);
    }
    foreach (glob($dosarBt . '/*') ?: [] as $fisier) {
        if (str_starts_with($fisier, $dosarBt . '/')) {
            unlink($fisier);
        }
    }
    if (is_dir($dosarBt)) {
        rmdir($dosarBt);
    }
    if (is_file($paginaSalvata)) {
        unlink($paginaSalvata);
    }
    foreach ($mediuBtInainte as $cheie => $valoare) {
        if ($valoare === false) {
            putenv($cheie);
            unset($_ENV[$cheie]);
        } else {
            putenv($cheie . '=' . $valoare);
            $_ENV[$cheie] = $valoare;
        }
    }
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
    salvari_pune_la_loc($db, $tabeleBaza, $instantaneu);
    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
};
register_shutdown_function(static function () use ($puneLaLoc): void {
    $puneLaLoc();
});
$pornit = false;
for ($i = 0; $i < 50; $i++) {
    $c = @fsockopen('127.0.0.1', $portBt, $errno, $errstr, 0.1);
    if ($c !== false) {
        fclose($c);
        $pornit = true;
        break;
    }
    usleep(100000);
}
$verifica('banca falsă pornește', $pornit);
if (!$pornit) {
    exit(1);
}

// ── Ajutoarele ───────────────────────────────────────────────────────────────────────────────────────────────────────
$setare = static function (string $cheie, string $valoare) use ($db): void {
    $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
        ->execute(['k' => $cheie, 'v' => $valoare]);
};
$setare('erp_enabled', '0');
$comanda = static function (string $numar) use ($db): array {
    $stmt = $db->prepare('SELECT * FROM orders WHERE order_number = :n AND deleted_at IS NULL');
    $stmt->execute(['n' => $numar]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : [];
};
$id = static fn (string $numar): int => (int) ($comanda($numar)['id'] ?? 0);
$pune = static function (string $numar, array $coloane) use ($db): void {
    $seturi = [];
    foreach (array_keys($coloane) as $coloana) {
        $seturi[] = '`' . $coloana . '` = :' . $coloana;
    }
    $db->prepare('UPDATE orders SET ' . implode(', ', $seturi) . ' WHERE order_number = :numar_comanda')
        ->execute($coloane + ['numar_comanda' => $numar]);
};
// O plată BT inventată a comenzii (rândul din bt_ipay_transactions); $peste: coloanele în plus.
$plataBt = static function (string $numar, string $stare, string $creata, array $peste = []) use ($db, $comanda): int {
    $c = $comanda($numar);
    $rand = array_merge([
        'order_id' => (int) $c['id'], 'link_id' => null, 'kind' => 'order', 'mode' => 'live',
        'bt_order_number' => 'PS-' . $numar . '-' . bin2hex(random_bytes(3)), 'bt_order_id' => 'fals-ps-' . bin2hex(random_bytes(6)),
        'amount_minor' => (int) round((float) $c['total'] * 100), 'currency' => 946, 'state' => $stare,
        'created_at' => $creata, 'updated_at' => $creata,
    ], $peste);
    $coloane = array_keys($rand);
    $db->prepare('INSERT INTO bt_ipay_transactions (' . implode(', ', $coloane) . ') VALUES (:' . implode(', :', $coloane) . ')')
        ->execute($rand);
    return (int) $db->lastInsertId();
};
$refuzBt = BtIpayPayments::PREFIX_ESEC . ' a fost refuzată: Timpul pentru plată a expirat. [cod -2007]';
$expirareBt = BtIpayPayments::PREFIX_ESEC . ' nu a fost finalizată la timp; comanda a expirat.';

// Adminul, în proces.
$idAdmin = (int) $db->query('SELECT id FROM admins ORDER BY id LIMIT 1')->fetchColumn();
$_SESSION['admin_id'] = $idAdmin;
$_SESSION['admin_last_seen'] = time();
$_SESSION['admin_roles'] = ['general'];
$_SESSION['admin_role'] = 'general';
$admin = new AdminController();
$cheama = static function (string $metoda, string $cale, array $post, int $idComanda) use ($admin): array {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = $cale;
    $_POST = $post;
    ob_start();
    $admin->{$metoda}(['id' => (string) $idComanda]);
    $corp = (string) ob_get_clean();
    $_POST = [];
    $json = json_decode($corp, true);
    return is_array($json) ? $json : ['ok' => false, 'error' => 'răspuns care nu e JSON: ' . mb_substr($corp, 0, 300)];
};
$pagina = static function (string $metoda, string $cale, array $get = []) use ($admin): string {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = $cale . ($get !== [] ? '?' . http_build_query($get) : '');
    $_GET = $get;
    ob_start();
    $admin->{$metoda}();
    $corp = (string) ob_get_clean();
    $_GET = [];
    return $corp;
};
// Rândul unei comenzi din listă: HTML-ul lui și datele ferestrei (data-order de pe ochi).
$randLista = static function (string $html, int $idComanda): array {
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    foreach ((new DOMXPath($dom))->query('//button[contains(concat(" ", normalize-space(@class), " "), " view-order-btn ")]') ?: [] as $buton) {
        if (!$buton instanceof DOMElement) {
            continue;
        }
        $date = json_decode($buton->getAttribute('data-order'), true);
        if (!is_array($date) || (int) ($date['id'] ?? 0) !== $idComanda) {
            continue;
        }
        $rand = $buton;
        while ($rand !== null && !($rand instanceof DOMElement && strtolower($rand->tagName) === 'tr')) {
            $rand = $rand->parentNode;
        }
        return ['html' => $rand instanceof DOMElement ? (string) $dom->saveHTML($rand) : '', 'date' => $date];
    }
    return ['html' => '', 'date' => []];
};
$text = static fn (string $html): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));

try {
    // ── A. Regulile ──────────────────────────────────────────────────────────────────────────────────────────────────
    $scrie("\nA. Regulile: ce plată BT e doar istoric\n");
    $tx = static fn (string $stare, array $peste = []): array => array_merge([
        'id' => 1, 'kind' => 'order', 'state' => $stare, 'link_id' => null, 'bt_status' => null, 'loy_status' => null, 'loy_order_id' => null,
        'approved_minor' => 0, 'loy_minor' => 0, 'deposited_minor' => 0, 'loy_deposited_minor' => 0, 'refunded_minor' => 0, 'loy_refunded_minor' => 0,
    ], $peste);
    $ramburs = ['payment_method' => 'cod'];
    foreach (['declined' => 'refuzată', 'expired' => 'expirată', 'error' => 'eroare', 'registered' => 'înregistrată', 'pending_3ds' => '3-D Secure'] as $stare => $nume) {
        $verifica('plata ' . $nume . ', comanda acum ramburs: istoric', BtIpayPayments::incercareRamasaInUrma($tx($stare, ['bt_status' => 6]), $ramburs));
    }
    $verifica('plata eliberată fără nimic încasat, comanda acum ramburs: istoric',
        BtIpayPayments::incercareRamasaInUrma($tx('reversed', ['bt_status' => 3, 'approved_minor' => 5000]), $ramburs));
    $verifica('aceeași plată refuzată, comanda tot BT: la vedere', !BtIpayPayments::incercareRamasaInUrma($tx('declined', ['bt_status' => 6]),
        ['payment_method' => 'btipay']));
    $verifica('plata încasată / autorizată / rambursată (integral, parțial), comanda acum ramburs: la vedere (bani de lămurit)',
        !BtIpayPayments::incercareRamasaInUrma($tx('deposited', ['bt_status' => 2, 'approved_minor' => 5000, 'deposited_minor' => 5000]), $ramburs)
        && !BtIpayPayments::incercareRamasaInUrma($tx('authorized', ['bt_status' => 1, 'approved_minor' => 5000]), $ramburs)
        && !BtIpayPayments::incercareRamasaInUrma($tx('refunded', ['bt_status' => 4, 'approved_minor' => 5000, 'deposited_minor' => 5000,
            'refunded_minor' => 5000]), $ramburs)
        && !BtIpayPayments::incercareRamasaInUrma($tx('partially_refunded', ['bt_status' => 7, 'approved_minor' => 5000, 'deposited_minor' => 5000,
            'refunded_minor' => 1000]), $ramburs));
    $verifica('cardul refuzat, dar punctele STAR încă blocate: la vedere', !BtIpayPayments::incercareRamasaInUrma($tx('declined', ['bt_status' => 6,
        'loy_order_id' => 'loy-1', 'loy_status' => 1, 'loy_minor' => 1200]), $ramburs));
    $verifica('comanda acum OP / EuPlătesc (plata BT a comenzii însăși): istoric',
        BtIpayPayments::incercareRamasaInUrma($tx('declined', ['bt_status' => 6]), ['payment_method' => 'bank_transfer'])
        && BtIpayPayments::incercareRamasaInUrma($tx('declined', ['bt_status' => 6]), ['payment_method' => 'euplatesc']));
    $verifica('plata BT din linkul de plată întreagă al unei comenzi EuPlătesc: la vedere (e plata ei de acum); pe ramburs: istoric',
        !BtIpayPayments::incercareRamasaInUrma($tx('declined', ['bt_status' => 6, 'link_id' => 7]), ['payment_method' => 'euplatesc'])
        && BtIpayPayments::incercareRamasaInUrma($tx('declined', ['bt_status' => 6, 'link_id' => 7]), $ramburs));
    $verifica('plata unei diferențe (link) nu e niciodată „încercarea comenzii”',
        !BtIpayPayments::incercareRamasaInUrma($tx('declined', ['kind' => 'link', 'bt_status' => 6]), $ramburs));
    $verifica('motivul de refuz / expirare / pornire BT se recunoaște; nota „Plătită de două ori” și motivul EuPlătesc nu',
        BtIpayPayments::esteMotivEsec($refuzBt) && BtIpayPayments::esteMotivEsec($expirareBt)
        && BtIpayPayments::esteMotivEsec(BtIpayPayments::PREFIX_ESEC_PORNIRE . 'banca nu răspunde')
        && !BtIpayPayments::esteMotivEsec(PaymentLink::NOTA_DUBLA . '. De rambursat …')
        && !BtIpayPayments::esteMotivEsec('Tranzacție refuzată de banca emitentă.'));
    $verifica('starea arătată: „failed” pe ramburs / OP e „unpaid”; pe card, rămâne; restul, neschimbat',
        PaymentMethods::stareAfisata('cod', 'failed') === 'unpaid' && PaymentMethods::stareAfisata('bank_transfer', 'failed') === 'unpaid'
        && PaymentMethods::stareAfisata('btipay', 'failed') === 'failed' && PaymentMethods::stareAfisata('euplatesc', 'failed') === 'failed'
        && PaymentMethods::stareAfisata('cod', 'paid') === 'paid' && PaymentMethods::stareAfisata('cod', '') === '');

    // ── Comenzile testului ───────────────────────────────────────────────────────────────────────────────────────────
    // 1058, ca cea raportată: plata BT refuzată de bancă, apoi ramburs, finalizată, în ERP, facturată, cu AWB; motivul încă scris.
    $pune('1058', ['payment_method' => 'cod', 'status' => 'completed', 'payment_status' => 'failed', 'payment_error' => $refuzBt,
        'erp_status' => 'sent', 'erp_order_id' => 'FALS-1058', 'erp_factura_numar' => 'TDF-2026-000777', 'fan_awb' => '7000000000058']);
    $txRaportata = $plataBt('1058', 'declined', '2026-12-03 10:15:00', ['bt_status' => 6, 'action_code' => -2007,
        'action_desc' => 'Timpul pentru plată a expirat']);
    // 1043: plata BT expirată, apoi OP; tot cu „eșuată” și motivul.
    $pune('1043', ['payment_method' => 'bank_transfer', 'status' => 'pending', 'payment_status' => 'failed', 'payment_error' => $expirareBt]);
    $plataBt('1043', 'expired', '2026-12-04 09:00:00', ['bt_status' => 0]);
    // 1041: plata BT încasată, apoi ramburs (bani reali de lămurit).
    $pune('1041', ['payment_method' => 'cod', 'status' => 'processing', 'payment_status' => 'paid', 'paid_amount' => '203.00', 'payment_error' => null]);
    $plataBt('1041', 'deposited', '2026-12-05 11:00:00', ['bt_status' => 2, 'in_comanda' => 1, 'approved_minor' => 20300,
        'deposited_minor' => 20300, 'authorized_at' => '2026-12-05 11:01:00', 'deposited_at' => '2026-12-06 09:00:00']);
    // 1045: comanda EuPlătesc, plătită din linkul de plată întreagă prin BT, refuzată: plata ei de acum.
    $pune('1045', ['status' => 'failed', 'payment_status' => 'failed', 'payment_error' => $refuzBt]);
    $plataBt('1045', 'declined', '2026-12-07 12:00:00', ['bt_status' => 6, 'link_id' => 999001, 'action_code' => 116]);
    // 1038: trecută pe ramburs înainte de reparație, cu suma BT încă blocată pe card (autorizată de 5 zile, socotită pe comandă).
    $pune('1038', ['payment_method' => 'cod', 'status' => 'processing', 'payment_status' => 'paid', 'paid_amount' => '240.00', 'payment_error' => null]);
    $autorizatDemult = date('Y-m-d H:i:s', time() - 5 * 86400);
    $txLegacy = $plataBt('1038', 'authorized', $autorizatDemult, ['bt_order_id' => 'fals-ps-leg', 'bt_status' => 1, 'in_comanda' => 1,
        'approved_minor' => 24000, 'authorized_at' => $autorizatDemult, 'deposit_requested_at' => $autorizatDemult, 'deposit_requested_minor' => 24000]);

    // ── B. Lista și fereastra ────────────────────────────────────────────────────────────────────────────────────────
    $scrie("\nB. Lista de comenzi și fereastra comenzii\n");
    $html = $pagina('orders', '/admin/orders');
    $verifica('lista se deschide', str_contains($html, 'view-order-btn'), mb_substr($text($html), 0, 300));
    $r = $randLista($html, $id('1058'));
    $verifica('comanda raportată, pe rând: „Finalizată”, „Ramburs”, factura din ERP și AWB-ul', str_contains($text($r['html']), 'Ramburs')
        && str_contains($text($r['html']), 'Finalizată') && str_contains($text($r['html']), 'TDF-2026-000777')
        && str_contains($text($r['html']), '7000000000058'), $text($r['html']));
    $verifica('… fără eticheta BT („BT: refuzată de bancă”) și fără „Motiv: …”', $r['html'] !== '' && !str_contains($r['html'], 'BT:')
        && !str_contains($r['html'], 'orders-payment-error') && !str_contains($text($r['html']), 'Motiv:'), $text($r['html']));
    $bt = (array) ($r['date']['bt'] ?? []);
    $textAsteptat = 'Încercare de plată cu cardul (Banca Transilvania) refuzată de bancă pe 03.12.2026 — comanda e acum ramburs.';
    $verifica('… datele ferestrei: plata BT `istoric`, estompată, cu rândul „' . $textAsteptat . '”', ($bt['istoric'] ?? null) === true
        && ($bt['clasa'] ?? '') === 'muted' && ($bt['istoric_text'] ?? '') === $textAsteptat
        && str_contains((string) ($bt['istoric_detaliu'] ?? ''), 'Timpul pentru plată a expirat'), (string) json_encode($bt, JSON_UNESCAPED_UNICODE));
    $verifica('… fără motivul refuzului în datele ferestrei („Motiv eșec plată”), plata BT rămâne în bază',
        ($r['date']['payment_error'] ?? null) === null && $comanda('1058')['payment_error'] === $refuzBt
        && (int) $db->query('SELECT COUNT(*) FROM bt_ipay_transactions WHERE id = ' . $txRaportata)->fetchColumn() === 1,
        (string) json_encode($r['date']['payment_error'] ?? null, JSON_UNESCAPED_UNICODE));
    $r = $randLista($html, $id('1043'));
    $verifica('comanda trecută pe OP, cu plata BT expirată: pe rând „OP” și „Neplătit”, nu „Eșuat”; fără BT, fără „Motiv”',
        str_contains($text($r['html']), 'OP') && str_contains($text($r['html']), 'Neplătit') && !str_contains($text($r['html']), 'Eșuat')
        && !str_contains($r['html'], 'BT:') && !str_contains($text($r['html']), 'Motiv:'), $text($r['html']));
    $verifica('… datele ferestrei: „unpaid”, fără motiv, rândul estompat „… neterminată (a expirat) pe 04.12.2026 — comanda e acum cu plata prin OP.”',
        ($r['date']['payment_status'] ?? '') === 'unpaid' && ($r['date']['payment_error'] ?? null) === null
        && (($r['date']['bt'] ?? [])['istoric_text'] ?? '') === 'Încercare de plată cu cardul (Banca Transilvania) neterminată (a expirat) pe 04.12.2026 — comanda e acum cu plata prin OP.',
        (string) json_encode($r['date']['bt'] ?? null, JSON_UNESCAPED_UNICODE));
    $r = $randLista($html, $id('1041'));
    $verifica('plata BT încasată pe o comandă ramburs: eticheta „BT: încasată” rămâne pe rând, plata nu e istoric',
        str_contains($text($r['html']), 'BT: încasată') && (($r['date']['bt'] ?? [])['istoric'] ?? null) === false, $text($r['html']));
    $r = $randLista($html, $id('1045'));
    $verifica('comanda EuPlătesc cu plata din linkul întreg refuzată la BT: eticheta și motivul rămân (plata ei de acum)',
        str_contains($text($r['html']), 'BT: refuzată de bancă') && str_contains($text($r['html']), 'Motiv:')
        && (($r['date']['bt'] ?? [])['istoric'] ?? null) === false, $text($r['html']));
    $r = $randLista($html, $id('1038'));
    $verifica('suma BT încă blocată pe o comandă trecută pe ramburs: eticheta roșie „BT: suma blocată pe card — comanda e acum ramburs, nu se încasează automat”',
        str_contains($text($r['html']), 'BT: suma blocată pe card — comanda e acum ramburs, nu se încasează automat')
        && str_contains($r['html'], 'status-pill--off'), $text($r['html']));
    $verifica('… datele ferestrei: `metoda_schimbata`, fără termenul încasării automate, nu istoric', (($r['date']['bt'] ?? [])['metoda_schimbata'] ?? null) === true
        && (($r['date']['bt'] ?? [])['termen'] ?? 'x') === '' && (($r['date']['bt'] ?? [])['istoric'] ?? null) === false
        && (($r['date']['bt'] ?? [])['metoda_acum'] ?? '') === 'ramburs', (string) json_encode($r['date']['bt'] ?? null, JSON_UNESCAPED_UNICODE));

    if ($faraBrowser) {
        $scrie("  · fereastra în Chromium: sărită (--fara-browser)\n");
    } else {
        file_put_contents($paginaSalvata, $html);
        $mediu = ['CMS_DEV_PAGINA=' . $paginaSalvata, 'CMS_DEV_COMENZI=' . json_encode([$id('1058'), $id('1043'), $id('1041'), $id('1038')])];
        $iesire = [];
        exec('env -u http_proxy -u https_proxy -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u all_proxy ' . implode(' ', array_map('escapeshellarg', $mediu))
            . ' node ' . escapeshellarg(__DIR__ . '/plata-schimbata-browser.cjs') . ' 2>&1', $iesire, $codNode);
        $rezultat = json_decode((string) end($iesire), true);
        $ferestre = is_array($rezultat) ? (array) ($rezultat['ferestre'] ?? []) : [];
        $verifica('Chromium deschide lista și fereastra, fără erori de script', $codNode === 0 && $ferestre !== []
            && ($rezultat['erori'] ?? []) === [], 'cod ' . $codNode . ': ' . implode("\n", array_slice($iesire, -10)));
        $f = (string) ($ferestre[(string) $id('1058')] ?? '');
        $verifica('fereastra comenzii raportate: rândul estompat, fără panoul BT, fără „Verifică la bancă”, fără „Motiv eșec plată”; ✎ fără „btipay”',
            str_contains($f, 'data-bt-istoric') && str_contains($text($f), $textAsteptat) && !str_contains($f, 'data-bt-panou')
            && !str_contains($f, 'Verifică la bancă') && !str_contains($text($f), 'Sumă plătită') && !str_contains($f, 'Motiv eșec plată')
            && str_contains($f, '<option value="cod" selected') && !str_contains($f, '<option value="btipay"'),
            mb_substr($text($f), 0, 600));
        $f = (string) ($ferestre[(string) $id('1043')] ?? '');
        $verifica('fereastra comenzii pe OP: „Status plată: unpaid”, rândul estompat, fără motiv și fără butoane BT',
            preg_match('/Status plată\s*unpaid/u', $text($f)) === 1 && str_contains($f, 'data-bt-istoric') && !str_contains($f, 'Motiv eșec plată')
            && !str_contains($f, 'Verifică la bancă'), mb_substr($text($f), 0, 600));
        $f = (string) ($ferestre[(string) $id('1041')] ?? '');
        $verifica('fereastra comenzii cu plata BT încasată: panoul „Plată Banca Transilvania”, „Verifică la bancă” și „Rambursează”',
            str_contains($f, 'data-bt-panou') && str_contains($text($f), 'Plată Banca Transilvania') && str_contains($f, 'Verifică la bancă')
            && str_contains($f, 'Rambursează') && !str_contains($f, 'data-bt-istoric'), mb_substr($text($f), 0, 600));
        $f = (string) ($ferestre[(string) $id('1038')] ?? '');
        $verifica('fereastra comenzii cu suma BT blocată, trecută pe ramburs: banda roșie (nu se încasează automat, „Anulează autorizarea” → „Doar eliberează suma”, '
            . '„btipay” din ✎), fără „Încasare automată”; ✎ oferă și „btipay”',
            str_contains($text($f), 'Suma de 240.00 RON e blocată pe cardul clientului, dar comanda e acum ramburs: site-ul NU o încasează automat')
            && str_contains($text($f), '„Anulează autorizarea” → „Doar eliberează suma”') && str_contains($text($f), 'pune la loc metoda „btipay”')
            && !str_contains($text($f), 'Încasare automată') && str_contains($f, '<option value="btipay"'), mb_substr($text($f), 0, 900));
    }

    // ── C. Schimbarea metodei din ✎ ──────────────────────────────────────────────────────────────────────────────────
    $scrie("\nC. Schimbarea metodei de plată (✎ de lângă „Plată”)\n");
    $jurnal = static function (int $idComanda) use ($db): array {
        $out = [];
        foreach ($db->query("SELECT context_json FROM admin_activity_log WHERE action = 'order_metoda_plata_schimbata' ORDER BY id")
            ->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $c = json_decode((string) $json, true);
            if (is_array($c) && (int) ($c['order_id'] ?? 0) === $idComanda) {
                $out[] = $c;
            }
        }
        return $out;
    };
    // 1044: comanda BT eșuată, plata refuzată de bancă.
    $pune('1044', ['payment_method' => 'btipay', 'status' => 'failed', 'payment_status' => 'failed', 'payment_error' => $refuzBt]);
    $txS = $plataBt('1044', 'declined', '2026-12-08 08:30:00', ['bt_status' => 6, 'action_code' => -2007]);
    $id1044 = $id('1044');
    $r = $cheama('updateOrderAddress', '/admin/orders/' . $id1044 . '/address', ['payment_method' => 'cod'], $id1044);
    $dupa = $comanda('1044');
    $verifica('BT refuzată → ramburs: salvat; motivul șters, „eșuată” → „neplătită”, statusul comenzii neatins',
        ($r['ok'] ?? false) === true && $dupa['payment_method'] === 'cod' && $dupa['payment_error'] === null
        && $dupa['payment_status'] === 'unpaid' && $dupa['status'] === 'failed', (string) json_encode([$r, $dupa['payment_status']], JSON_UNESCAPED_UNICODE));
    $verifica('… plata BT rămâne în istoric (refuzată)', (string) $db->query('SELECT state FROM bt_ipay_transactions WHERE id = ' . $txS)->fetchColumn() === 'declined');
    $verifica('… răspunsul reface fereastra: `metoda_schimbata`, „unpaid”, fără motiv, plata BT `istoric`',
        ($r['metoda_schimbata'] ?? false) === true && (($r['plata'] ?? [])['payment_status'] ?? '') === 'unpaid'
        && array_key_exists('payment_error', (array) ($r['plata'] ?? [])) && $r['plata']['payment_error'] === null
        && (($r['bt'] ?? [])['istoric'] ?? null) === true, (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    $j = $jurnal($id1044);
    $verifica('… jurnalul adminilor: de la btipay la cod, cu motivul șters și starea plății',
        count($j) === 1 && ($j[0]['de_la'] ?? '') === 'btipay' && ($j[0]['la'] ?? '') === 'cod' && ($j[0]['motiv_sters'] ?? '') === $refuzBt
        && ($j[0]['stare_plata'] ?? '') === 'failed → unpaid', (string) json_encode($j, JSON_UNESCAPED_UNICODE));
    $r = $cheama('updateOrderAddress', '/admin/orders/' . $id1044 . '/address', ['payment_method' => 'cod', 'billing_city' => 'Localitate Demo'], $id1044);
    $verifica('aceeași metodă trimisă din nou (formularul o trimite mereu): nimic în plus, fără `metoda_schimbata`, fără rând nou în jurnal',
        ($r['ok'] ?? false) === true && !isset($r['metoda_schimbata']) && count($jurnal($id1044)) === 1, (string) json_encode($r, JSON_UNESCAPED_UNICODE));

    // 1036: comanda BT, cu câte o plată BT pe rând (câte un caz): ✎ o trece pe ramburs, cu o adresă schimbată în același formular.
    $id1036 = $id('1036');
    $txComanda = static fn (int $idComanda): array => $db->query('SELECT id, state FROM bt_ipay_transactions WHERE order_id = ' . $idComanda)
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $acumMinus = static fn (int $secunde): string => date('Y-m-d H:i:s', time() - $secunde);
    $autorizata = ['bt_status' => 1, 'approved_minor' => 19500, 'authorized_at' => '2026-12-09 10:21:00'];
    $incasata = ['bt_status' => 2, 'in_comanda' => 1, 'approved_minor' => 19500, 'deposited_minor' => 19500];
    // nume => [stare, coloane, vechime (secunde, pentru created_at), lăsată?, text în refuz]
    $cazuri = [
        'autorizată (suma blocată pe card)' => ['authorized', $autorizata, 3600, false, '195,00 lei sunt blocați pe cardul clientului'],
        'autorizată, socotită pe comandă (comanda activă)' => ['authorized', ['in_comanda' => 1] + $autorizata, 3600, false,
            '„Anulează autorizarea” → „Doar eliberează suma (comanda rămâne neplătită)” în panoul „Plată Banca Transilvania”'],
        'încasată' => ['deposited', $incasata, 3600, false, '„Rambursează” în panoul „Plată Banca Transilvania”'],
        'încasată parțial (restul eliberat)' => ['deposited', ['deposited_minor' => 12000] + $incasata, 3600, false, '120,00 lei luați'],
        'rambursată parțial' => ['partially_refunded', ['bt_status' => 7, 'refunded_minor' => 5000] + $incasata, 3600, false, '145,00 lei luați'],
        'cardul refuzat, doar punctele STAR încă blocate' => ['declined', ['bt_status' => 6, 'loy_order_id' => 'loy-ps-1', 'loy_status' => 1,
            'loy_minor' => 3000], 3600, false, '30,00 lei sunt blocați'],
        'diferența plătită prin link (încasată)' => ['deposited', ['kind' => 'link', 'link_id' => 999002, 'in_comanda' => 1, 'bt_status' => 2,
            'amount_minor' => 2500, 'approved_minor' => 2500, 'deposited_minor' => 2500], 3600, false,
            '„Rambursează” în panoul „Plată diferență (link) — Banca Transilvania”'],
        'începută acum două minute (clientul poate fi pe pagina băncii)' => ['registered', ['bt_status' => 0], 120, false, 'e încă în curs la bancă'],
        'rambursată integral' => ['refunded', ['bt_status' => 4, 'refunded_minor' => 19500] + $incasata, 3600, true, ''],
        'eliberată' => ['reversed', ['bt_status' => 3, 'in_comanda' => 1, 'approved_minor' => 19500], 3600, true, ''],
        'autorizată pe platforma de test (nu se socotește)' => ['authorized', ['mode' => 'test'] + $autorizata, 3600, true, ''],
        'începută acum două ore, neterminată' => ['registered', ['bt_status' => 0], 7200, true, ''],
    ];
    foreach ($cazuri as $nume => [$stare, $coloane, $vechime, $lasata, $textRefuz]) {
        $db->exec('DELETE FROM bt_ipay_transactions WHERE order_id = ' . $id1036);
        $pune('1036', ['payment_method' => 'btipay', 'status' => 'pending', 'payment_status' => 'unpaid', 'payment_error' => null,
            'billing_city' => 'Localitate Demo']);
        $plataBt('1036', $stare, $acumMinus($vechime), $coloane);
        $inainteTx = $txComanda($id1036);
        $jurnalInainte = count($jurnal($id1036));
        $r = $cheama('updateOrderAddress', '/admin/orders/' . $id1036 . '/address', ['payment_method' => 'cod', 'billing_city' => 'Localitate Nouă'], $id1036);
        $dupa = $comanda('1036');
        if ($lasata) {
            $verifica('plata BT ' . $nume . ': metoda se schimbă (ramburs), adresa se salvează', ($r['ok'] ?? false) === true
                && $dupa['payment_method'] === 'cod' && $dupa['billing_city'] === 'Localitate Nouă', (string) json_encode($r, JSON_UNESCAPED_UNICODE));
        } else {
            $verifica('plata BT ' . $nume . ': refuzată, cu ce e de făcut întâi („' . $textRefuz . '”); nimic salvat (metoda, adresa, plata BT, jurnalul)',
                ($r['ok'] ?? true) === false && ($r['metoda_refuzata'] ?? false) === true
                && str_contains((string) ($r['error'] ?? ''), $textRefuz) && str_contains((string) ($r['error'] ?? ''), 'Celelalte modificări din formular nu s-au salvat')
                && $dupa['payment_method'] === 'btipay' && $dupa['billing_city'] === 'Localitate Demo' && $txComanda($id1036) === $inainteTx
                && count($jurnal($id1036)) === $jurnalInainte, (string) json_encode([$r, $dupa['payment_method'], $dupa['billing_city']], JSON_UNESCAPED_UNICODE));
        }
    }
    // Cu suma blocată: adresa singură (metoda trimisă neschimbată, ca de obicei) se salvează; înapoi pe BT se poate oricând.
    $db->exec('DELETE FROM bt_ipay_transactions WHERE order_id = ' . $id1036);
    $pune('1036', ['payment_method' => 'btipay', 'status' => 'pending', 'payment_status' => 'paid', 'paid_amount' => '195.00', 'payment_error' => null,
        'billing_city' => 'Localitate Demo']);
    $plataBt('1036', 'authorized', $acumMinus(3600), ['in_comanda' => 1] + $autorizata);
    $r = $cheama('updateOrderAddress', '/admin/orders/' . $id1036 . '/address', ['payment_method' => 'btipay', 'billing_city' => 'Localitate Nouă'], $id1036);
    $verifica('cu suma BT blocată, doar adresa (metoda trimisă tot „btipay”): se salvează, ca înainte', ($r['ok'] ?? false) === true
        && $comanda('1036')['billing_city'] === 'Localitate Nouă' && !isset($r['metoda_refuzata']), (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    $pune('1036', ['payment_method' => 'cod']);
    $r = $cheama('updateOrderAddress', '/admin/orders/' . $id1036 . '/address', ['payment_method' => 'bank_transfer'], $id1036);
    $verifica('comanda trecută deja pe ramburs (înainte de reparație), cu suma BT blocată: nici pe OP (refuzat)', ($r['ok'] ?? true) === false
        && $comanda('1036')['payment_method'] === 'cod', (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    $r = $cheama('updateOrderAddress', '/admin/orders/' . $id1036 . '/address', ['payment_method' => 'btipay'], $id1036);
    $verifica('… înapoi pe „btipay”: se poate (plata BT redevine plata comenzii)', ($r['ok'] ?? false) === true
        && $comanda('1036')['payment_method'] === 'btipay', (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    // Plata din linkul de plată întreagă al unei comenzi EuPlătesc (plata ei de acum), autorizată: nici ea pe ramburs.
    $pune('1045', ['payment_method' => 'euplatesc', 'status' => 'pending', 'payment_status' => 'paid', 'paid_amount' => '74.80', 'payment_error' => null]);
    $txPi = $plataBt('1045', 'authorized', $acumMinus(3600), ['link_id' => 999003, 'in_comanda' => 1, 'bt_status' => 1, 'approved_minor' => 7480,
        'authorized_at' => $acumMinus(3500)]);
    $r = $cheama('updateOrderAddress', '/admin/orders/' . $id('1045') . '/address', ['payment_method' => 'cod'], $id('1045'));
    $verifica('comanda EuPlătesc plătită din linkul de plată întreagă prin BT (autorizată): pe ramburs, refuzat', ($r['ok'] ?? true) === false
        && $comanda('1045')['payment_method'] === 'euplatesc' && str_contains((string) ($r['error'] ?? ''), '74,80 lei sunt blocați'),
        (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    $db->exec('DELETE FROM bt_ipay_transactions WHERE id = ' . $txPi);

    // 1040: EuPlătesc, plătită de două ori (nota).
    $nota = PaymentLink::NOTA_DUBLA . '. De rambursat (nesocotită pe comandă): EuPlătesc, ep_id EPTEST-PS-1, 128,00 lei.';
    $pune('1040', ['payment_method' => 'euplatesc', 'payment_status' => 'paid', 'paid_amount' => '128.00', 'payment_error' => $nota]);
    $id1040 = $id('1040');
    $r = $cheama('updateOrderAddress', '/admin/orders/' . $id1040 . '/address', ['payment_method' => 'cod'], $id1040);
    $dupa = $comanda('1040');
    $verifica('nota „Plătită de două ori”: rămâne, iar PaymentLink::platitaDeDouaOri o vede la fel', ($r['ok'] ?? false) === true
        && $dupa['payment_error'] === $nota && $dupa['payment_status'] === 'paid' && PaymentLink::platitaDeDouaOri($dupa), (string) $dupa['payment_error']);

    // 1057: EuPlătesc eșuat → OP.
    $pune('1057', ['payment_method' => 'euplatesc', 'status' => 'failed', 'payment_status' => 'failed', 'payment_error' => 'Tranzacție refuzată de banca emitentă.']);
    $id1057 = $id('1057');
    $r = $cheama('updateOrderAddress', '/admin/orders/' . $id1057 . '/address', ['payment_method' => 'bank_transfer'], $id1057);
    $dupa = $comanda('1057');
    $verifica('EuPlătesc eșuat → OP: motivul șters, „neplătită”', ($r['ok'] ?? false) === true && $dupa['payment_error'] === null
        && $dupa['payment_status'] === 'unpaid', (string) json_encode([$dupa['payment_error'], $dupa['payment_status']], JSON_UNESCAPED_UNICODE));

    // 1048: BT refuzată → EuPlătesc (tot card): motivul BT șters, „eșuată” rămâne; plata BT e istoric.
    $pune('1048', ['payment_method' => 'btipay', 'status' => 'failed', 'payment_status' => 'failed', 'payment_error' => $refuzBt]);
    $plataBt('1048', 'declined', '2026-12-10 15:00:00', ['bt_status' => 6]);
    $id1048 = $id('1048');
    $r = $cheama('updateOrderAddress', '/admin/orders/' . $id1048 . '/address', ['payment_method' => 'euplatesc'], $id1048);
    $dupa = $comanda('1048');
    $verifica('BT refuzată → EuPlătesc: motivul BT șters, „eșuată” rămâne (tot plată cu cardul), plata BT istoric',
        ($r['ok'] ?? false) === true && $dupa['payment_error'] === null && $dupa['payment_status'] === 'failed'
        && (($r['bt'] ?? [])['istoric_text'] ?? '') === 'Încercare de plată cu cardul (Banca Transilvania) refuzată de bancă pe 10.12.2026 — comanda e acum cu plata cu cardul prin EuPlătesc.',
        (string) json_encode($r, JSON_UNESCAPED_UNICODE));

    $html = $pagina('orders', '/admin/orders');
    $r = $randLista($html, $id1036);
    $verifica('în listă, comanda BT cu suma blocată (metoda neschimbată): „BT: autorizată — de încasat”, ca înainte',
        str_contains($text($r['html']), 'BT: autorizată — de încasat'), $text($r['html']));
    $db->exec('DELETE FROM bt_ipay_transactions WHERE order_id = ' . $id1036);
    $r = $randLista($html, $id1044);
    $verifica('în listă, comanda schimbată din ✎: fără BT și fără motiv', $r['html'] !== '' && !str_contains($r['html'], 'BT:')
        && !str_contains($text($r['html']), 'Motiv:'), $text($r['html']));

    // ── D. Banca după schimbare ──────────────────────────────────────────────────────────────────────────────────────
    $scrie("\nD. Banca refuză sau autorizează plata neterminată după ce comanda a trecut pe ramburs (banca falsă)\n");
    foreach (['BT_IPAY_MODE' => 'live', 'BT_IPAY_LIVE_USER' => 'fals', 'BT_IPAY_LIVE_PASS' => 'fals', 'BT_IPAY_LIVE_CALLBACK_KEY' => 'cheie-falsa',
        'BT_IPAY_BASE_URL_OVERRIDE' => 'http://127.0.0.1:' . $portBt] as $cheie => $valoare) {
        putenv($cheie . '=' . $valoare);
        $_ENV[$cheie] = $valoare;
    }
    $acum = date('Y-m-d H:i:s', time() - 120);
    $pune('1037', ['payment_method' => 'cod', 'status' => 'pending_payment', 'payment_status' => 'pending', 'payment_error' => null]);
    $txD1 = $plataBt('1037', 'registered', $acum, ['bt_order_id' => 'fals-ps-d1', 'bt_status' => 0]);
    $pune('1039', ['payment_method' => 'btipay', 'status' => 'pending_payment', 'payment_status' => 'pending', 'payment_error' => null]);
    $txD2 = $plataBt('1039', 'registered', $acum, ['bt_order_id' => 'fals-ps-d2', 'bt_status' => 0]);
    // Ce răspunde banca: refuzată (-2007), pentru suma plății.
    $refuzLaBanca = static fn (int $txId): array => ['orderStatus' => 6, 'currency' => '946', 'actionCode' => -2007,
        'amount' => (int) $db->query('SELECT amount_minor FROM bt_ipay_transactions WHERE id = ' . $txId)->fetchColumn(),
        'paymentAmountInfo' => ['approvedAmount' => 0, 'depositedAmount' => 0, 'refundedAmount' => 0]];
    $stariBt = static function (array $schimbari) use ($dosarBt): void {
        $stari = is_file($dosarBt . '/stari.json') ? (json_decode((string) file_get_contents($dosarBt . '/stari.json'), true) ?: []) : [];
        file_put_contents($dosarBt . '/stari.json', (string) json_encode(array_replace($stari, $schimbari)));
    };
    // Cererile primite de banca falsă pentru o plată (după orderId): operațiile, de exemplu „deposit.do”.
    $cereriBanca = static function (string $idBt) use ($dosarBt): array {
        $out = [];
        foreach (file($dosarBt . '/cereri.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linie) {
            $c = json_decode($linie, true);
            if (is_array($c) && (string) ($c['parametri']['orderId'] ?? '') === $idBt) {
                $out[] = basename((string) ($c['cale'] ?? ''));
            }
        }
        return $out;
    };
    $autorizataLaBanca = static fn (int $suma): array => ['orderStatus' => 1, 'amount' => $suma, 'currency' => '946', 'actionCode' => 0,
        'cardAuthInfo' => ['approvalCode' => 'PS' . random_int(1000, 9999)],
        'paymentAmountInfo' => ['approvedAmount' => $suma, 'depositedAmount' => 0, 'refundedAmount' => 0]];
    $alerte = static fn (int $txId): array => array_keys((array) (json_decode((string) $db->query('SELECT alerts_json FROM bt_ipay_transactions WHERE id = '
        . $txId)->fetchColumn(), true) ?: []));
    $stariBt(['fals-ps-d1' => $refuzLaBanca($txD1), 'fals-ps-d2' => $refuzLaBanca($txD2)]);
    $rD1 = BtIpayPayments::sincronizeaza($db, $txD1, 'admin');
    $rD2 = BtIpayPayments::sincronizeaza($db, $txD2, 'admin');
    $d1 = $comanda('1037');
    $d2 = $comanda('1039');
    $verifica('banca refuză plata: ambele plăți „refuzate” în bază', (string) $db->query('SELECT state FROM bt_ipay_transactions WHERE id = ' . $txD1)->fetchColumn() === 'declined'
        && (string) $db->query('SELECT state FROM bt_ipay_transactions WHERE id = ' . $txD2)->fetchColumn() === 'declined',
        (string) json_encode([$rD1, $rD2], JSON_UNESCAPED_UNICODE));
    $verifica('comanda trecută pe ramburs: nu devine „eșuată”, fără motiv scris', $d1['status'] === 'pending_payment' && $d1['payment_status'] === 'pending'
        && $d1['payment_error'] === null, (string) json_encode([$d1['status'], $d1['payment_status'], $d1['payment_error']], JSON_UNESCAPED_UNICODE));
    $verifica('comanda tot BT: „eșuată”, cu motivul refuzului (ca înainte)', $d2['status'] === 'failed' && $d2['payment_status'] === 'failed'
        && str_starts_with((string) $d2['payment_error'], BtIpayPayments::PREFIX_ESEC . ' a fost refuzată: Timpul pentru plată a expirat.'),
        (string) json_encode([$d2['status'], $d2['payment_status'], $d2['payment_error']], JSON_UNESCAPED_UNICODE));

    // 1026: trecută pe ramburs, iar clientul plătește totuși cu cardul (pagina băncii încă deschisă): banca autorizează.
    $pune('1026', ['payment_method' => 'cod', 'status' => 'processing', 'payment_status' => 'unpaid', 'paid_amount' => null, 'payment_error' => null]);
    $txD3 = $plataBt('1026', 'registered', $acum, ['bt_order_id' => 'fals-ps-d3', 'bt_status' => 0]);
    $stariBt(['fals-ps-d3' => $autorizataLaBanca(40200)]);
    $rD3 = BtIpayPayments::sincronizeaza($db, $txD3, 'admin');
    $tx3 = BtIpayPayments::tx($db, $txD3) ?? [];
    $d3 = $comanda('1026');
    $verifica('autorizată după ce comanda a trecut pe ramburs: plata nu se socotește (comanda tot ramburs, neplătită), suma nu se încasează și nu se eliberează singură',
        ($tx3['state'] ?? '') === 'authorized' && (int) ($tx3['in_comanda'] ?? 1) === 0 && $d3['payment_method'] === 'cod'
        && $d3['payment_status'] === 'unpaid' && $d3['paid_amount'] === null && array_intersect($cereriBanca('fals-ps-d3'), ['deposit.do', 'reverse.do']) === [],
        (string) json_encode([$rD3, $tx3['state'] ?? '', $tx3['in_comanda'] ?? '', $d3['payment_status'], $d3['paid_amount'], $cereriBanca('fals-ps-d3')], JSON_UNESCAPED_UNICODE));
    $verifica('… alerta `metoda_schimbata` (emailul către magazin), nu „plată în plus”', in_array('metoda_schimbata', $alerte($txD3), true)
        && !in_array('plata_in_plus', $alerte($txD3), true), (string) json_encode($alerte($txD3)));
    $r = $randLista($pagina('orders', '/admin/orders'), $id('1026'));
    $verifica('… în listă: „BT: suma blocată pe card — comanda e acum ramburs, nu se încasează automat”, fără „Încasează” în fereastră',
        str_contains($text($r['html']), 'BT: suma blocată pe card — comanda e acum ramburs, nu se încasează automat')
        && (($r['date']['bt'] ?? [])['metoda_schimbata'] ?? null) === true && (($r['date']['bt'] ?? [])['poate_incasa'] ?? null) === false
        && (($r['date']['bt'] ?? [])['poate_anula'] ?? null) === true, $text($r['html']));
    $r = $cheama('updateOrderAddress', '/admin/orders/' . $id('1026') . '/address', ['payment_method' => 'btipay'], $id('1026'));
    $rD3 = BtIpayPayments::sincronizeaza($db, $txD3, 'admin');
    $tx3 = BtIpayPayments::tx($db, $txD3) ?? [];
    $d3 = $comanda('1026');
    $verifica('… metoda pusă la loc pe „btipay” și „Verifică la bancă”: comanda plătită din plata BT (402,00), socotită pe comandă',
        ($r['ok'] ?? false) === true && $d3['payment_method'] === 'btipay' && $d3['payment_status'] === 'paid' && $d3['paid_amount'] === '402.00'
        && (int) ($tx3['in_comanda'] ?? 0) === 1 && ($tx3['state'] ?? '') === 'authorized',
        (string) json_encode([$r, $rD3, $d3['payment_status'], $d3['paid_amount'], $tx3['in_comanda'] ?? ''], JSON_UNESCAPED_UNICODE));

    // ── E. Încasarea automată ────────────────────────────────────────────────────────────────────────────────────────
    $scrie("\nE. Încasarea automată: cronul și aprobarea din ERP (banca falsă)\n");
    // 1038 (de la început): trecută pe ramburs înainte de reparație, suma blocată de 5 zile, cu încasarea cerută (reîncercarea din
    // cron). 1034: comanda BT, la fel de veche. 1028: comanda EuPlătesc plătită din linkul de plată întreagă prin BT.
    $pune('1034', ['payment_method' => 'btipay', 'status' => 'processing', 'payment_status' => 'paid', 'paid_amount' => '375.30', 'payment_error' => null]);
    $txCtl = $plataBt('1034', 'authorized', $autorizatDemult, ['bt_order_id' => 'fals-ps-ctl', 'bt_status' => 1, 'in_comanda' => 1,
        'approved_minor' => 37530, 'authorized_at' => $autorizatDemult]);
    $pune('1028', ['payment_method' => 'euplatesc', 'status' => 'processing', 'payment_status' => 'paid', 'paid_amount' => '122.80', 'payment_error' => null]);
    $txPiCron = $plataBt('1028', 'authorized', $autorizatDemult, ['bt_order_id' => 'fals-ps-pi', 'link_id' => 999004, 'bt_status' => 1, 'in_comanda' => 1,
        'approved_minor' => 12280, 'authorized_at' => $autorizatDemult]);
    $stariBt(['fals-ps-leg' => $autorizataLaBanca(24000), 'fals-ps-ctl' => $autorizataLaBanca(37530), 'fals-ps-pi' => $autorizataLaBanca(12280)]);
    $laErp = BtIpayPayments::incaseazaLaAprobare($db, $id('1038'), null, Settings::all($db));
    $verifica('aprobarea din ERP: suma blocată a comenzii trecute pe ramburs nu se încasează (niciun apel la bancă), alerta `metoda_schimbata`',
        ($laErp['facut'] ?? true) === false && $cereriBanca('fals-ps-leg') === [] && in_array('metoda_schimbata', $alerte($txLegacy), true),
        (string) json_encode([$laErp, $cereriBanca('fals-ps-leg'), $alerte($txLegacy)], JSON_UNESCAPED_UNICODE));
    $cron = BtIpayPayments::cron($db, Settings::all($db));
    $leg = BtIpayPayments::tx($db, $txLegacy) ?? [];
    $verifica('cronul (reîncercarea și ziua 4): comanda trecută pe ramburs — suma rămâne blocată, neîncasată, fără niciun apel la bancă',
        ($leg['state'] ?? '') === 'authorized' && (int) ($leg['deposited_minor'] ?? 1) === 0 && $cereriBanca('fals-ps-leg') === []
        && $comanda('1038')['payment_status'] === 'paid', (string) json_encode([$cron, $leg['state'] ?? '', $cereriBanca('fals-ps-leg')], JSON_UNESCAPED_UNICODE));
    $ctl = BtIpayPayments::tx($db, $txCtl) ?? [];
    $pi = BtIpayPayments::tx($db, $txPiCron) ?? [];
    $verifica('… comanda BT de aceeași vechime: încasată automat (375,30), ca înainte', ($ctl['state'] ?? '') === 'deposited'
        && (int) ($ctl['deposited_minor'] ?? 0) === 37530 && in_array('deposit.do', $cereriBanca('fals-ps-ctl'), true),
        (string) json_encode([$cron, $ctl['state'] ?? '', $ctl['last_error'] ?? '', $cereriBanca('fals-ps-ctl')], JSON_UNESCAPED_UNICODE));
    $verifica('… plata BT din linkul de plată întreagă al comenzii EuPlătesc (plata ei de acum): încasată automat (122,80)', ($pi['state'] ?? '') === 'deposited'
        && (int) ($pi['deposited_minor'] ?? 0) === 12280 && in_array('deposit.do', $cereriBanca('fals-ps-pi'), true),
        (string) json_encode([$pi['state'] ?? '', $pi['last_error'] ?? '', $cereriBanca('fals-ps-pi')], JSON_UNESCAPED_UNICODE));
    foreach (array_keys($mediuBtInainte) as $cheie) {
        $valoare = $mediuBtInainte[$cheie];
        if ($valoare === false) {
            putenv($cheie);
            unset($_ENV[$cheie]);
        } else {
            putenv($cheie . '=' . $valoare);
            $_ENV[$cheie] = $valoare;
        }
    }

    // ── F. ERP-ul ────────────────────────────────────────────────────────────────────────────────────────────────────
    $scrie("\nF. Ce pleacă în ERP\n");
    $payload = ErpSync::buildPayload($db, $comanda('1058'));
    $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
    $verifica('comanda raportată pleacă „ramburs”, neplătită, fără motivul refuzului și fără plata BT', ($payload['metodaPlata'] ?? '') === 'ramburs'
        && ($payload['platit'] ?? null) === false && !str_contains($json, 'Banca Transilvania') && !str_contains($json, 'refuzat')
        && !str_contains($json, 'PS-1058'), mb_substr($json, 0, 600));

    // ── G. Exportul și contul clientului ─────────────────────────────────────────────────────────────────────────────
    $scrie("\nG. Exportul și contul clientului\n");
    $randExport = static function (string $csv, string $numar): array {
        foreach (preg_split('/\r?\n/', $csv) ?: [] as $linie) {
            $campuri = str_getcsv($linie, ',', '"', '\\');
            if (($campuri[0] ?? '') === $numar || ($campuri[0] ?? '') === "\xEF\xBB\xBF" . $numar) {
                return $campuri;
            }
        }
        return [];
    };
    $csv = $pagina('ordersExport', '/admin/orders/export');
    $antet = str_getcsv((string) (preg_split('/\r?\n/', $csv)[0] ?? ''), ',', '"', '\\');
    $coloanaPlata = array_search('Status plată', $antet, true);
    $rand = $randExport($csv, '1058');
    $verifica('exportul: comanda raportată are „Neplătit” la „Status plată”, nu „Eșuat”', $coloanaPlata !== false && ($rand[$coloanaPlata] ?? '') === 'Neplătit',
        (string) json_encode([$coloanaPlata, $rand], JSON_UNESCAPED_UNICODE));
    $verifica('… filtrul „plată eșuată” n-o mai prinde, „neplătită” da', $randExport($pagina('ordersExport', '/admin/orders/export', ['payment_status' => 'failed']), '1058') === []
        && $randExport($pagina('ordersExport', '/admin/orders/export', ['payment_status' => 'unpaid']), '1058') !== []);
    $html = $pagina('orders', '/admin/orders', ['payment_status' => 'failed']);
    $verifica('lista filtrată pe plata eșuată: fără comanda raportată (ramburs), cu cea tot BT (1039)', $randLista($html, $id('1058'))['html'] === ''
        && $randLista($html, $id('1039'))['html'] !== '');

    $idClient = (int) ($comanda('1058')['user_id'] ?? 0);
    if ($idClient <= 0) {
        $verifica('comanda demo 1058 are un cont de client', false);
    } else {
        $versiune = $db->query('SELECT session_version FROM users WHERE id = ' . $idClient);
        $versiune = $versiune !== false ? (int) $versiune->fetchColumn() : 0;
        $contul = static function () use ($idClient, $versiune): string {
            $_SESSION['customer_user_id'] = $idClient;
            $_SESSION['customer_session_version'] = $versiune;
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/contul-meu?section=orders';
            $_GET = ['section' => 'orders'];
            ob_start();
            (new SiteController())->account();
            $cont = (string) ob_get_clean();
            $_GET = [];
            unset($_SESSION['customer_user_id'], $_SESSION['customer_session_version']);
            return $cont;
        };
        // Comanda 1058 în contul clientului: rândul tabelului (paginile de rezervă ale contului) sau cardul comenzii (pagina
        // „contul-meu” din Admin → Pagini, care arată doar statusul comenzii).
        $comandaInCont = static function (string $cont): string {
            if (preg_match('~<(tr|article class="account-section-v2__order-item")>(?:(?!</(?:tr|article)>).)*?\b1058\b(?:(?!</(?:tr|article)>).)*</(?:tr|article)>~su',
                $cont, $m) === 1) {
                return $m[0];
            }
            return '';
        };
        $bucata = $comandaInCont($contul());
        $verifica('contul clientului (pagina „contul-meu”): comanda raportată, fără „failed”', $bucata !== '' && !str_contains($text($bucata), 'failed'),
            $text($bucata));
        $db->exec("UPDATE pages SET is_published = 0 WHERE slug = 'contul-meu'");
        $bucata = $comandaInCont($contul());
        $verifica('contul clientului (pagina de rezervă, cu coloana „Plată”): „unpaid”, nu „failed”', $bucata !== ''
            && str_contains($text($bucata), 'unpaid') && !str_contains($text($bucata), 'failed'), $text($bucata));
    }
} finally {
    // ── H. Curățenia ─────────────────────────────────────────────────────────────────────────────────────────────────
    $scrie("\nH. Curățenia\n");
    $puneLaLoc();
}
$verifica('baza pusă la loc: CHECKSUM TABLE identic pe fiecare tabel', $sumeBaza() === $sumeInainte,
    implode(', ', array_keys(array_diff_assoc($sumeBaza(), $sumeInainte))));
$verifica('banca falsă oprită, dosarul ei și pagina salvată șterse', !is_dir($dosarBt) && !is_file($paginaSalvata));
clearstatcache();
$eroriNoi = is_file($fisierErori) ? (string) file_get_contents($fisierErori, false, null, $pozitieErori) : '';
$verifica('jurnalul PHP fără avertismente sau erori noi', !preg_match('/PHP (Warning|Fatal|Parse|Notice|Deprecated)/', $eroriNoi), mb_substr($eroriNoi, 0, 800));

$scrie("\n" . ($picate === 0
    ? "TOTUL E ÎN REGULĂ — $trecute verificări: plata cu cardul refuzată nu mai apare ca problemă după ce comanda trece pe altă metodă."
    : "$picate din " . ($trecute + $picate) . " verificări au picat (vezi ✗ mai sus).") . "\n");
exit($picate === 0 ? 0 : 1);
