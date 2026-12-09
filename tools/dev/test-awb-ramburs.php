<?php

declare(strict_types=1);

/**
 * Testele restului pe ramburs (9 dec 2026, pluginul `livrare_fan`; docs/PLUGINURI.md, „Restul unei comenzi plătite doar în
 * parte”): o comandă plătită online doar în parte (un produs adăugat după plată) își poate încasa restul ramburs pe AWB.
 * Pe baza de test cu datele demo, cu un al doilea server al codului curent cu FAN-ul fals ca FAN_API_BASE
 * (tools/dev/lib/fan-fals.php) și ERP-ul fals (tools/dev/lib/erp-fals.php), porturile CMS_DEV_PORT + 65, + 66 și + 67:
 *
 *   tools/dev/php.sh tools/dev/test-awb-ramburs.php
 *
 * A. Previzualizarea (GET /admin/orders/{id}/fan-awb-preview): comanda cu ramburs, întreagă și plătită în parte (neschimbată,
 *    fără rest_ramburs); comanda cu cardul plătită integral (0); plătită în parte, cu și fără bifă (restul, serviciul cu
 *    ramburs, „Standard”); la FANbox („FANbox Cont Colector”); cu un link de plată pentru diferență deschis (nebifată);
 *    neplătită (niciodată).
 * B. Emiterea (POST /admin/orders/{id}/fan-awb, la FAN-ul fals): bifată, cu o sumă trimisă de mână (ignorată): rambursul =
 *    restul, serviciul cu ramburs, contul (IBAN-ul), linkul pentru diferență anulat, jurnalul, „Rest pe ramburs, AWB …” în
 *    fereastra comenzii; un link nou pentru diferență refuzat, pagina linkului anulat („se plătește curierului”), linkul
 *    anulat plătit totuși („Plătită de două ori”, cu AWB-ul), și cât se cerea AWB-ul (verificarea de după emitere); reemisă fără bifă: fără ramburs, raportată în ERP; comanda cu ramburs: aceeași cerere, cu sau fără bifă.
 * C. După „Înregistrează încasarea”: nimic.
 * D. Căderea pe „Standard” a FAN: oprită cu ramburs, făcută ca înainte fără.
 * E. Aprobarea din ERP: aceeași bifă implicită (cu link deschis: fără ramburs); pe colete separate, doar primul; comanda pe
 *    colete emisă din nou: lista veche de AWB-uri ștearsă, în istoric.
 * F. Comanda cu cardul neplătită: niciodată, nici bifată. Fără „IBAN ramburs”: restul se refuză înainte de FAN (comanda cu
 *    ramburs, ca înainte).
 * G. Restul dintr-o rambursare (o plată BT rambursată parțial, care scade suma încasată): bifa nepusă implicit (fereastra spune
 *    de ce), aprobarea din ERP fără ramburs, bifată de mână = restul; și cu un produs adăugat după (orice rambursare BT).
 * H. Curățenia: toată baza pusă la loc (CHECKSUM TABLE), jurnalul PHP fără avertismente noi.
 *
 * Raportul: $CMS_DEV_DIR/test-awb-ramburs-raport.txt. Cod de ieșire 0 doar dacă totul a trecut. Doar date inventate.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
require_once $radacina . '/bootstrap.php';
require_once __DIR__ . '/lib/salvari-admin.php';

use App\Http\Controllers\AdminController;
use App\Support\Database;
use App\Support\PaymentLink;
use App\Support\Paths;
use App\Support\ResponseCache;

$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$fisierRaport = $dosarDev . '/test-awb-ramburs-raport.txt';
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
$scrie('Test restul pe ramburs ANDAXI-CMS — ' . date('Y-m-d H:i:s') . ', PHP ' . PHP_VERSION);

// ── Serverele și baza ────────────────────────────────────────────────────────────────────────────────────────────────
$port = (int) (getenv('CMS_DEV_PORT') ?: '8701');
$portFan = $port + 65;
$portErp = $port + 66;
$port2 = $port + 67;
$baza2 = 'http://127.0.0.1:' . $port2;
$cerere = static function (string $metoda, string $cale, ?string $jar = null, array $date = [], array $antete = []) use ($baza2): array {
    $primite = [];
    $url = str_starts_with($cale, 'http') ? $cale : $baza2 . $cale;
    $c = curl_init($url);
    curl_setopt_array($c, [
        CURLOPT_CUSTOMREQUEST => $metoda, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOPROXY => '*',
        CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => array_merge(['User-Agent: Mozilla/5.0 (X11; Linux x86_64) test-awb-ramburs'], $antete),
        CURLOPT_HEADERFUNCTION => static function ($c, string $linie) use (&$primite): int {
            if (str_contains($linie, ':')) {
                [$nume, $valoare] = explode(':', $linie, 2);
                $primite[strtolower(trim($nume))] = trim($valoare);
            }
            return strlen($linie);
        },
    ]);
    if ($metoda === 'POST') {
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($date));
    }
    if ($jar !== null) {
        curl_setopt($c, CURLOPT_COOKIEFILE, $jar);
        curl_setopt($c, CURLOPT_COOKIEJAR, $jar);
    }
    $corp = (string) curl_exec($c);
    $cod = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    return ['cod' => $cod, 'antete' => $primite, 'corp' => $corp, 'json' => json_decode($corp, true)];
};
$app = require $radacina . '/config/app.php';
$db = Database::connection((array) $app['db']);
if (!$db instanceof PDO || (int) $db->query("SELECT COUNT(*) FROM orders WHERE order_number IN ('1026', '1028', '1033', '1035', '1040')")->fetchColumn() !== 5) {
    $scrie('EROARE: baza de test nu are comenzile demo; rulează întâi tools/dev/instaleaza.sh');
    exit(1);
}
PaymentLink::ensureSchema($db);
$unu = static function (string $sql, array $param = []) use ($db): string {
    $stmt = $db->prepare($sql);
    $stmt->execute($param);
    $valoare = $stmt->fetchColumn();
    return $valoare === false || $valoare === null ? '' : (string) $valoare;
};
$comanda = static function (string $numar) use ($db): array {
    $stmt = $db->prepare('SELECT * FROM orders WHERE order_number = :n AND deleted_at IS NULL');
    $stmt->execute(['n' => $numar]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : [];
};
$setare = static function (string $cheie, ?string $valoare) use ($db): void {
    if ($valoare === null) {
        $db->prepare('DELETE FROM settings WHERE `key` = :k')->execute(['k' => $cheie]);
        return;
    }
    $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
        ->execute(['k' => $cheie, 'v' => $valoare]);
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
    foreach ($db->query('CHECKSUM TABLE ' . $lista)->fetchAll(PDO::FETCH_NUM) as $r) {
        $sume[(string) $r[0]] = (string) $r[1];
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
$jarAdmin = $dosarDev . '/test-awb-ramburs-admin-' . getmypid() . '.txt';
$dosarFan = $dosarDev . '/test-awb-ramburs-fan-' . getmypid();
$dosarErp = $dosarDev . '/test-awb-ramburs-erp-' . getmypid();
$procese = [];
$pusLaLoc = false;

$puneLaLoc = static function () use ($db, $tabeleBaza, $instantaneu, $jarAdmin, $sesiuniInainte, $mailuriInainte, $dosarDev, &$procese,
    $dosarFan, $dosarErp, &$pusLaLoc): void {
    if ($pusLaLoc) {
        return;
    }
    $pusLaLoc = true;
    foreach ($procese as $pid) {
        if ($pid > 0 && posix_kill($pid, 0)) {
            // Întâi procesele de lucru ale lui `php -S` (copiii lui), apoi serverul.
            exec('pkill -TERM -P ' . (int) $pid . ' 2>/dev/null');
            posix_kill($pid, SIGTERM);
        }
    }
    $procese = [];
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
    @unlink($jarAdmin);
    foreach ([$dosarFan, $dosarErp] as $dosar) {
        foreach (glob($dosar . '/*') ?: [] as $fisier) {
            @unlink($fisier);
        }
        @rmdir($dosar);
    }
};
register_shutdown_function(static function () use ($puneLaLoc): void {
    $puneLaLoc();
});

/** Un server `php -S` al testului: pid-ul lui, oprit la final. */
$porneste = static function (string $router, int $portServer, array $mediu, string $radacinaDoc = '') use ($radacina, $dosarDev, &$procese): int {
    $env = '';
    foreach ($mediu as $cheie => $valoare) {
        $env .= ' ' . $cheie . '=' . escapeshellarg($valoare);
    }
    $ini = '';
    foreach (['pdo_mysql.default_socket', 'sendmail_path', 'memory_limit'] as $cheieIni) {
        $valoareIni = (string) ini_get($cheieIni);
        if ($valoareIni !== '') {
            $ini .= ' -d ' . escapeshellarg($cheieIni . '=' . $valoareIni);
        }
    }
    $pid = (int) trim((string) shell_exec('cd ' . escapeshellarg($radacina) . ' && env PHP_CLI_SERVER_WORKERS=4' . $env . ' nohup '
        . escapeshellarg(PHP_BINARY) . $ini . ' -d error_reporting=E_ALL -d display_errors=0 -d log_errors=1 -d allow_url_fopen=0 -d '
        . escapeshellarg('error_log=' . $dosarDev . '/php-erori.log') . ' -S 127.0.0.1:' . $portServer
        . ($radacinaDoc !== '' ? ' -t ' . escapeshellarg($radacinaDoc) : '') . ' ' . escapeshellarg($router) . ' > /dev/null 2>&1 & echo $!'));
    $procese[] = $pid;
    return $pid;
};
$asteapta = static function (string $url) use ($cerere): bool {
    for ($i = 0; $i < 80; $i++) {
        if ($cerere('GET', $url)['cod'] === 200) {
            return true;
        }
        usleep(100000);
    }
    return false;
};
foreach ([$dosarFan, $dosarErp] as $dosar) {
    @mkdir($dosar, 0770, true);
    file_put_contents($dosar . '/cereri.jsonl', '');
}
file_put_contents($dosarFan . '/mod', 'normal');
file_put_contents($dosarErp . '/mod', 'normal');
file_put_contents($dosarErp . '/cunoscute.json', '{}');
$adresaFan = 'http://127.0.0.1:' . $portFan;
$porneste($radacina . '/tools/dev/lib/fan-fals.php', $portFan, ['FAN_FALS_DOSAR' => $dosarFan]);
$porneste($radacina . '/tools/dev/lib/erp-fals.php', $portErp, ['ERP_FALS_DOSAR' => $dosarErp]);
// Al doilea server al codului curent: același mediu ca testul (baza, licența, emailurile capturate), FAN-ul fals ca FAN_API_BASE.
$porneste($radacina . '/tools/dev/router.php', $port2, ['CMS_DEV_PORT' => (string) $port2, 'APP_URL' => $baza2, 'FAN_API_BASE' => $adresaFan],
    $radacina . '/public');
$pornite = $asteapta($adresaFan . '/api/site/ping') && $asteapta('http://127.0.0.1:' . $portErp . '/api/site/ping') && $asteapta('/health');
$verifica('FAN-ul fals, ERP-ul fals și al doilea server (FAN_API_BASE spre FAN-ul fals) pornesc', $pornite);
if (!$pornite) {
    $puneLaLoc();
    exit(1);
}
// Și în procesul testului (aprobarea din ERP, căderea pe „Standard”), FAN-ul fals.
putenv('FAN_API_BASE=' . $adresaFan);
$_ENV['FAN_API_BASE'] = $adresaFan;

/** Cererile /intern-awb primite de FAN-ul fals de la ultima citire (payload-ul fiecăreia). */
$awburiFan = static function () use ($dosarFan): array {
    $lista = [];
    foreach (file($dosarFan . '/cereri.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linie) {
        $r = json_decode($linie, true);
        if (is_array($r) && ($r['cale'] ?? '') === '/intern-awb') {
            $lista[] = (array) ($r['payload']['shipments'][0]['info'] ?? []);
        }
    }
    file_put_contents($dosarFan . '/cereri.jsonl', '');
    return $lista;
};
$awbRaportate = static function () use ($dosarErp): array {
    $lista = [];
    foreach (file($dosarErp . '/cereri.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linie) {
        $r = json_decode($linie, true);
        if (is_array($r) && ($r['cale'] ?? '') === '/api/site/comenzi/awb') {
            $lista[] = ['numar' => (string) ($r['numar'] ?? ''), 'awb' => (string) ($r['awb'] ?? '')];
        }
    }
    return $lista;
};

// Setările inventate: contul rambursului, ERP-ul fals; serviciile FAN rămân cele implicite („Standard”, „Cont Colector”,
// „FANbox”, „FANbox Cont Colector”).
$ibanTest = 'RO49AAAA1B31007593840000';
foreach (['fan_cod_iban' => $ibanTest, 'fan_cod_bank' => 'Banca Exemplu', 'fan_awb_single' => '1', 'fan_awb_auto' => '0',
    'erp_enabled' => '1', 'erp_url' => 'http://127.0.0.1:' . $portErp, 'erp_api_key' => 'cheie-erp-fals', 'erp_timeout' => '20',
] as $cheie => $valoare) {
    $setare($cheie, $valoare);
}
foreach (['fan_service_type', 'fan_service_type_ramburs', 'fan_service_type_fanbox', 'fan_service_type_fanbox_ramburs'] as $cheie) {
    $setare($cheie, null);
}
$id = static fn (string $numar): int => (int) ($comanda($numar)['id'] ?? 0);
$id1026 = $id('1026'); // ramburs, neplătită, 402,00
$id1034 = $id('1034'); // ramburs, neplătită, 375,30 (aici plătită în parte)
$id1028 = $id('1028'); // EuPlătesc, plătită, 122,80, fără AWB
$id1035 = $id('1035'); // Stripe, plătită, 104,00, la FANbox
$id1040 = $id('1040'); // EuPlătesc, neplătită, la FANbox
$id1016 = $id('1016'); // EuPlătesc, plătită, 96,00
$id1033 = $id('1033'); // EuPlătesc, plătită, 495,00
// Comenzile din test sunt încă la noi (AWB-ul se poate emite din nou) și fără nimic trimis încă în ERP.
$db->exec("UPDATE orders SET fan_tracking_status = 'AWB generat', erp_status = 'sent', erp_next_retry_at = NULL
    WHERE id IN ($id1028, $id1035, $id1016, $id1033)");
$db->exec("UPDATE orders SET payment_status = 'paid', paid_amount = 100.00 WHERE id = $id1034");

$r = $cerere('POST', '/admin/login', $jarAdmin, ['email' => (string) (getenv('CMS_DEV_ADMIN_EMAIL') ?: 'admin@exemplu.ro'), 'password' => $parolaAdmin]);
$lista = $cerere('GET', '/admin/orders', $jarAdmin)['corp'];
$csrf = preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $lista, $m) === 1 ? $m[1] : '';
$verifica('logarea administratorului general pe al doilea server', $r['cod'] === 302 && $csrf !== '', (string) $r['cod']);
$preview = static fn (int $orderId, string $bifa = ''): array => (array) ($cerere('GET', '/admin/orders/' . $orderId . '/fan-awb-preview'
    . ($bifa !== '' ? '?ramburs_rest=' . $bifa : ''), $jarAdmin)['json'] ?? []);
$rez = static fn (array $p): string => json_encode(['trimis' => array_intersect_key((array) ($p['trimis'] ?? []), array_flip(['serviciu', 'ramburs'])),
    'rest' => $p['rest_ramburs'] ?? null, 'mesaj' => $p['message'] ?? null], JSON_UNESCAPED_UNICODE);

// ── A. Previzualizarea ─────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== A. Previzualizarea');
$p = $preview($id1026);
$verifica('comanda cu ramburs, neplătită: rambursul = totalul (402,00), „Cont Colector”, fără bifă (rest_ramburs lipsă)',
    ($p['ok'] ?? false) === true && (float) ($p['trimis']['ramburs'] ?? 0) === 402.0 && ($p['trimis']['serviciu'] ?? '') === 'Cont Colector'
    && !array_key_exists('rest_ramburs', $p), $rez($p));
$p = $preview($id1034);
$pBifat = $preview($id1034, '1');
$pDebifat = $preview($id1034, '0');
$verifica('comanda cu ramburs, plătită în parte (100,00 din 375,30): rambursul = restul (275,30), bifa n-o schimbă (nici 1, nici 0)',
    (float) ($p['trimis']['ramburs'] ?? 0) === 275.3 && !array_key_exists('rest_ramburs', $p)
    && ($pBifat['trimis'] ?? null) === ($p['trimis'] ?? []) && ($pDebifat['trimis'] ?? null) === ($p['trimis'] ?? []), $rez($p) . ' ' . $rez($pDebifat));
$p = $preview($id1028, '1');
$verifica('comanda cu cardul plătită integral: fără ramburs („Standard”), fără bifă, și cu ramburs_rest=1',
    (float) ($p['trimis']['ramburs'] ?? -1) === 0.0 && ($p['trimis']['serviciu'] ?? '') === 'Standard' && !array_key_exists('rest_ramburs', $p), $rez($p));
// Comanda 1028 crește cu un produs de 65,00 lei după plată (ca în cazul real): plătită 122,80 din 187,80.
$db->exec("UPDATE orders SET total = 187.80 WHERE id = $id1028");
$p = $preview($id1028);
$verifica('plătită în parte (122,80 din 187,80): bifa pusă implicit, rambursul = restul (65,00), „Cont Colector”',
    ($p['rest_ramburs']['suma'] ?? 0) == 65.0 && ($p['rest_ramburs']['bifat'] ?? false) === true && ($p['rest_ramburs']['implicit'] ?? false) === true
    && ($p['rest_ramburs']['link_deschis'] ?? true) === false && ($p['rest_ramburs']['fanbox'] ?? true) === false
    && ($p['rest_ramburs']['fara_cont'] ?? true) === false
    && (float) ($p['trimis']['ramburs'] ?? 0) === 65.0 && ($p['trimis']['serviciu'] ?? '') === 'Cont Colector', $rez($p));
$p = $preview($id1028, '0');
$verifica('… debifată: fără ramburs, „Standard”, bifa arătată nebifată (restul tot 65,00)',
    (float) ($p['trimis']['ramburs'] ?? -1) === 0.0 && ($p['trimis']['serviciu'] ?? '') === 'Standard'
    && ($p['rest_ramburs']['bifat'] ?? true) === false && ($p['rest_ramburs']['suma'] ?? 0) == 65.0, $rez($p));
$db->exec("UPDATE orders SET total = 169.00 WHERE id = $id1035");
$p = $preview($id1035);
$verifica('la FANbox, plătită în parte: „FANbox Cont Colector”, rambursul 65,00, bifa cu „la FANbox” (fanbox)',
    ($p['trimis']['serviciu'] ?? '') === 'FANbox Cont Colector' && (float) ($p['trimis']['ramburs'] ?? 0) === 65.0
    && ($p['rest_ramburs']['fanbox'] ?? false) === true && ($p['trimis']['fanbox'] ?? '') === '900000', $rez($p));
$p = $preview($id1035, '0');
$verifica('… debifată: „FANbox”, fără ramburs', ($p['trimis']['serviciu'] ?? '') === 'FANbox' && (float) ($p['trimis']['ramburs'] ?? -1) === 0.0, $rez($p));
// Un link de plată pentru diferență trimis clientului, încă neplătit.
$db->prepare("INSERT INTO order_payment_links (order_id, referinta, token, amount, status, procesator, expires_at)
    VALUES (:o, '1028-P1', :t, 65.00, 'pending', 'euplatesc', :e)")->execute(['o' => $id1028, 't' => bin2hex(random_bytes(16)),
    'e' => date('Y-m-d H:i:s', time() + 30 * 86400)]);
$idLink = (int) $db->lastInsertId();
$p = $preview($id1028);
$verifica('cu un link de plată pentru diferență deschis: bifa nepusă implicit (link_deschis), fără ramburs, „Standard”',
    ($p['rest_ramburs']['bifat'] ?? true) === false && ($p['rest_ramburs']['implicit'] ?? true) === false
    && ($p['rest_ramburs']['link_deschis'] ?? false) === true && (float) ($p['trimis']['ramburs'] ?? -1) === 0.0
    && ($p['trimis']['serviciu'] ?? '') === 'Standard', $rez($p));
$db->exec("UPDATE order_payment_links SET expires_at = '2020-01-01 00:00:00' WHERE id = $idLink");
$p = $preview($id1028);
$verifica('… linkul expirat nu mai contează: bifa pusă implicit', ($p['rest_ramburs']['bifat'] ?? false) === true, $rez($p));
$db->prepare('UPDATE order_payment_links SET expires_at = :e WHERE id = :id')->execute(['e' => date('Y-m-d H:i:s', time() + 30 * 86400), 'id' => $idLink]);
$p = $preview($id1040, '1');
$verifica('comanda cu cardul neplătită: niciodată ramburs, nici cu ramburs_rest=1 (fără bifă)',
    (float) ($p['trimis']['ramburs'] ?? -1) === 0.0 && !array_key_exists('rest_ramburs', $p) && ($p['trimis']['serviciu'] ?? '') === 'FANbox', $rez($p));
$listaPagina = $cerere('GET', '/admin/orders?search=1028', $jarAdmin)['corp'];
$verifica('fereastra „Emitere AWB FAN”: bifa (ascunsă până la previzualizare) și scriptul ei (coletele schimbate de om rămân la bifare)',
    str_contains($listaPagina, 'id="awb-modal-rest-bifa"') && str_contains($listaPagina, 'Încasează restul de ${Number(r.suma).toFixed(2)} lei ramburs')
    && str_contains($listaPagina, '(la FANbox: plata cu cardul la ridicare)') && str_contains($listaPagina, '/fan-awb-preview${awbRestCerere()}`')
    && str_contains($listaPagina, "bifa.name = 'ramburs_rest';")
    && str_contains($listaPagina, "await incarcaPreview(awbRestComanda);\n            const camp = document.getElementById('awb-modal-colete');"));

// ── B. Emiterea ─────────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== B. Emiterea (FAN-ul fals)');
$awburiFan();
$emite = static fn (int $orderId, array $date = []): array => $cerere('POST', '/admin/orders/' . $orderId . '/fan-awb', $jarAdmin,
    $date + ['_csrf' => $csrf, 'back_url' => '/admin/orders', 'trimite_email_tracking' => '0', 'colete' => '']);
// Bifată, cu o sumă trimisă de mână (falsificată): serverul o ignoră și pune restul calculat de el.
$r = $emite($id1028, ['ramburs_rest' => '1', 'ramburs_suma' => '1.00', 'cod' => '1.00', 'rest_ramburs' => '1.00', 'suma' => '1.00']);
$cereri = $awburiFan();
$c = $comanda('1028');
$awb1028 = (string) ($c['fan_awb'] ?? '');
$info = $cereri[0] ?? [];
$verifica('bifată (cu linkul deschis), cu o sumă falsificată în cerere: AWB-ul pleacă cu restul calculat de server (65,00), nu cu suma trimisă',
    $r['cod'] === 302 && count($cereri) === 1 && (float) ($info['cod'] ?? 0) === 65.0 && $awb1028 !== '' && str_starts_with($awb1028, '7000'),
    $r['cod'] . ' ' . json_encode($cereri, JSON_UNESCAPED_UNICODE));
$verifica('… pe serviciul cu ramburs („Cont Colector”), cu contul și banca din Setări livrare, ca la comenzile cu ramburs',
    ($info['service'] ?? '') === 'Cont Colector' && ($info['bankAccount'] ?? '') === $ibanTest && ($info['bank'] ?? '') === 'Banca Exemplu'
    && ($info['returnPayment'] ?? '') === 'sender', json_encode($info, JSON_UNESCAPED_UNICODE));
$verifica('… linkul de plată pentru diferență anulat (clientul nu mai poate plăti de două ori)',
    $unu('SELECT status FROM order_payment_links WHERE id = :id', ['id' => $idLink]) === PaymentLink::STATUS_ANULAT);
$jurnal = json_decode($unu("SELECT context_json FROM admin_activity_log WHERE action = 'awb_ramburs_rest' ORDER BY id DESC LIMIT 1"), true);
$verifica('… în jurnal: awb_ramburs_rest cu AWB-ul, suma și linkul anulat', is_array($jurnal) && (int) ($jurnal['comanda_id'] ?? 0) === $id1028
    && ($jurnal['awb'] ?? '') === $awb1028 && ($jurnal['suma'] ?? '') === '65.00' && (int) ($jurnal['linkuri_anulate'] ?? 0) === 1,
    json_encode($jurnal, JSON_UNESCAPED_UNICODE));
$listaPagina = $cerere('GET', '/admin/orders?search=1028', $jarAdmin)['corp'];
$verifica('fereastra comenzii: „Rest pe ramburs, AWB …”, cu „Înregistrează încasarea” doar după ce FAN a virat banii',
    str_contains($listaPagina, '&quot;rest_ramburs_awb&quot;:&quot;' . $awb1028 . '&quot;') && str_contains($listaPagina, '&quot;rest_ramburs_suma&quot;:&quot;65.00&quot;')
    && str_contains($listaPagina, 'Rest pe ramburs, AWB <strong>${esc(order.rest_ramburs_awb)}</strong>')
    && str_contains($listaPagina, 'doar după ce FAN a virat banii'));
// Un link nou pentru diferență, cât AWB-ul de acum încasează restul: refuzat (clientul ar plăti de două ori).
$r = $cerere('POST', '/admin/orders/' . $id1028 . '/payment-link', $jarAdmin, ['_csrf' => $csrf], ['X-CSRF-Token: ' . $csrf]);
$verifica('… „Trimite link de plată pentru diferență” refuzat cât AWB-ul încasează restul ramburs (niciun link nou)',
    ($r['json']['ok'] ?? true) === false && str_contains((string) ($r['json']['error'] ?? ''), $awb1028)
    && $unu("SELECT COUNT(*) FROM order_payment_links WHERE order_id = $id1028") === '1', $r['corp']);
$r = $cerere('GET', '/plata/' . rawurlencode($unu('SELECT token FROM order_payment_links WHERE id = :id', ['id' => $idLink])));
$verifica('… pagina linkului anulat îi spune clientului că diferența se plătește curierului, la livrare',
    str_contains($r['corp'], 'Diferența se plătește curierului, la livrare (ramburs)'), $r['cod'] . ' ' . mb_substr(strip_tags($r['corp']), 0, 300));
// Linkul anulat, plătit totuși (clientul era deja pe pagina procesatorului; confirmarea vine după emitere): suma se socotește,
// dar comanda primește nota „Plătită de două ori”, cu AWB-ul care încasează și el restul.
$confirmare = PaymentLink::confirmaPlataDetaliat($db, (array) PaymentLink::dupaId($db, $idLink), 'EPTEST-AR-1', 'A1');
$c = $comanda('1028');
$verifica('… linkul anulat plătit după emitere: suma socotită, nota „Plătită de două ori” cu AWB-ul care încasează și el restul',
    $confirmare['nou'] === true && $confirmare['eroare'] === false && $c['paid_amount'] === '187.80' && PaymentLink::platitaDeDouaOri($c)
    && str_contains((string) $c['payment_error'], 'AWB-ul ' . $awb1028) && str_contains((string) $c['payment_error'], 'EPTEST-AR-1'),
    json_encode([$confirmare, $c['paid_amount'], $c['payment_error']], JSON_UNESCAPED_UNICODE));
// Plata confirmată cât se cerea AWB-ul la FAN (înaintea jurnalului): verificarea de după emitere o prinde.
$db->exec("UPDATE orders SET payment_error = NULL WHERE id = $id1028");
$dupaAwb = new ReflectionMethod(AdminController::class, 'dupaAwbCuRestRamburs');
$dupaAwb->setAccessible(true);
$mesaj = (string) $dupaAwb->invoke(new AdminController(), $db, $comanda('1028'), $awb1028, 65.0);
$c = $comanda('1028');
$verifica('… plata încrucișată cu emiterea (confirmată înaintea jurnalului): mesajul „ATENȚIE” și nota „Plătită de două ori”',
    str_contains($mesaj, 'ATENȚIE') && str_contains($mesaj, $awb1028) && PaymentLink::platitaDeDouaOri($c)
    && str_contains((string) $c['payment_error'], 'EPTEST-AR-1'), $mesaj . ' | ' . $c['payment_error']);
// Înapoi la comanda plătită în parte, cu linkul anulat, pentru restul testului.
$db->prepare("UPDATE orders SET paid_amount = 122.80, payment_error = NULL WHERE id = :id")->execute(['id' => $id1028]);
$db->prepare("UPDATE order_payment_links SET status = 'cancelled', paid_at = NULL, ep_id = NULL, approval = NULL WHERE id = :id")
    ->execute(['id' => $idLink]);
// Reemisă fără bifă: fără ramburs, iar ERP-ul află AWB-ul nou (ca la aprobare).
$inainteErp = count($awbRaportate());
$r = $emite($id1028, ['ramburs_rest' => '0']);
$cereri = $awburiFan();
$c = $comanda('1028');
$awbNou = (string) ($c['fan_awb'] ?? '');
$raportate = array_slice($awbRaportate(), $inainteErp);
$verifica('reemisă, debifată: fără ramburs, „Standard”, fără cont', count($cereri) === 1 && (float) ($cereri[0]['cod'] ?? -1) === 0.0
    && ($cereri[0]['service'] ?? '') === 'Standard' && ($cereri[0]['bankAccount'] ?? 'x') === '', json_encode($cereri, JSON_UNESCAPED_UNICODE));
$verifica('… AWB-ul reemis e raportat în ERP (numărul comenzii, AWB-ul nou)', $awbNou !== $awb1028
    && $raportate === [['numar' => '1028', 'awb' => $awbNou]], json_encode($raportate));
$listaPagina = $cerere('GET', '/admin/orders?search=1028', $jarAdmin)['corp'];
$verifica('… și fereastra comenzii nu mai arată „Rest pe ramburs” (AWB-ul de acum nu-l are)', !str_contains($listaPagina, '&quot;rest_ramburs_awb&quot;'));
// Comanda cu ramburs: aceeași cerere la FAN, cu sau fără bifă (comportamentul de până acum).
$r1 = $emite($id1026);
$cerereFaraBifa = $awburiFan();
$db->exec("UPDATE orders SET fan_tracking_status = 'AWB generat' WHERE id = $id1026");
$r2 = $emite($id1026, ['ramburs_rest' => '1']);
$cerereCuBifa = $awburiFan();
$r3 = $emite($id1026, ['ramburs_rest' => '0']);
$cerereDebifata = $awburiFan();
$verifica('comanda cu ramburs: rambursul 402,00 pe „Cont Colector”, aceeași cerere la FAN fără bifă, bifată și debifată',
    count($cerereFaraBifa) === 1 && (float) ($cerereFaraBifa[0]['cod'] ?? 0) === 402.0 && ($cerereFaraBifa[0]['service'] ?? '') === 'Cont Colector'
    && $cerereCuBifa === $cerereFaraBifa && $cerereDebifata === $cerereFaraBifa, json_encode([$cerereFaraBifa, $cerereCuBifa, $cerereDebifata], JSON_UNESCAPED_UNICODE));

// ── C. După „Înregistrează încasarea” ─────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== C. După „Înregistrează încasarea”');
$r = $cerere('POST', '/admin/orders/' . $id1035 . '/incasare', $jarAdmin, ['suma' => '65.00', 'metoda' => 'ramburs', '_csrf' => $csrf]);
$p = $preview($id1035, '1');
$verifica('„Înregistrează încasarea” (Ramburs la curier, 65,00): comanda plătită integral, previzualizarea fără ramburs și fără bifă',
    ($r['json']['ok'] ?? false) === true && $comanda('1035')['paid_amount'] === '169.00' && (float) ($p['trimis']['ramburs'] ?? -1) === 0.0
    && !array_key_exists('rest_ramburs', $p) && ($p['trimis']['serviciu'] ?? '') === 'FANbox', $r['corp'] . ' ' . $rez($p));

// ── D. Căderea pe „Standard” ───────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== D. Căderea pe „Standard”');
$controller = new AdminController();
$creeaza = new ReflectionMethod($controller, 'createFanAwbInternal');
$creeaza->setAccessible(true);
file_put_contents($dosarFan . '/mod', 'cere-cod');
$db->exec("UPDATE orders SET fan_tracking_status = 'AWB generat' WHERE id = $id1028");
$awbInainte = $comanda('1028')['fan_awb'];
$rez1 = $creeaza->invoke($controller, $db, $id1028, false, null, true);
$cereri = $awburiFan();
$verifica('FAN cere ramburs pe serviciul ales: cu restul pe ramburs NU se cade pe „Standard” (o singură cerere, eroarea arătată, AWB-ul vechi rămâne)',
    ($rez1['ok'] ?? true) === false && count($cereri) === 1 && ($cereri[0]['service'] ?? '') === 'Cont Colector' && (float) ($cereri[0]['cod'] ?? 0) === 65.0
    && $comanda('1028')['fan_awb'] === $awbInainte, json_encode([$rez1, $cereri], JSON_UNESCAPED_UNICODE));
$setare('fan_service_type', 'Express');
$rez2 = $creeaza->invoke($controller, $db, $id1028, false, null, false);
$cereri = $awburiFan();
$verifica('… fără ramburs (debifată), ca înainte: a doua cerere pe „Standard”, cu nota',
    ($rez2['ok'] ?? false) === true && count($cereri) === 2 && ($cereri[0]['service'] ?? '') === 'Express' && ($cereri[1]['service'] ?? '') === 'Standard'
    && str_contains((string) ($rez2['message'] ?? ''), 'a cerut COD'), json_encode([$rez2, $cereri], JSON_UNESCAPED_UNICODE));
$setare('fan_service_type', null);
file_put_contents($dosarFan . '/mod', 'normal');

// ── E. Aprobarea din ERP ───────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== E. Aprobarea din ERP');
$aproba = new ReflectionMethod($controller, 'applyErpApproval');
$aproba->setAccessible(true);
// 1016 (96,00, plătită) crește la 161,00, cu un link pentru diferență deschis: bifa implicită nepusă.
$db->exec("UPDATE orders SET total = 161.00, fan_awb = NULL, fan_tracking_status = NULL WHERE id = $id1016");
$db->prepare("INSERT INTO order_payment_links (order_id, referinta, token, amount, status, procesator, expires_at)
    VALUES (:o, '1016-P1', :t, 65.00, 'pending', 'euplatesc', :e)")->execute(['o' => $id1016, 't' => bin2hex(random_bytes(16)),
    'e' => date('Y-m-d H:i:s', time() + 30 * 86400)]);
$idLink16 = (int) $db->lastInsertId();
$inainteErp = count($awbRaportate());
$a1 = $aproba->invoke($controller, $db, $id1016, $comanda('1016'), ['facturaNumar' => 'TST-AR-1']);
$cereri = $awburiFan();
$verifica('aprobarea din ERP, comanda plătită în parte cu un link deschis: AWB fără ramburs (bifa implicită nepusă), linkul rămâne',
    ($a1['ok'] ?? false) === true && count($cereri) === 1 && (float) ($cereri[0]['cod'] ?? -1) === 0.0 && ($cereri[0]['service'] ?? '') === 'Standard'
    && $unu('SELECT status FROM order_payment_links WHERE id = :id', ['id' => $idLink16]) === 'pending', json_encode([$a1, $cereri], JSON_UNESCAPED_UNICODE));
// 1033 (495,00, plătită) crește la 560,00, fără link; ERP-ul trimite două colete și AWB-urile pe depozite (fan_awb_single = 0).
$setare('fan_awb_single', '0');
$db->exec("UPDATE orders SET total = 560.00, fan_awb = NULL, fan_awb_list = NULL, fan_tracking_status = NULL WHERE id = $id1033");
$a2 = $aproba->invoke($controller, $db, $id1033, $comanda('1033'), ['facturaNumar' => 'TST-AR-2', 'colete' => [
    ['gestiuneId' => 'G1', 'gestiuneName' => 'Depozit Demo 1', 'produse' => [['sku' => 'DEMO-036', 'denumire' => 'Produs demo', 'cantitate' => '3']]],
    ['gestiuneId' => 'G2', 'gestiuneName' => 'Depozit Demo 2', 'produse' => [['sku' => 'DEMO-037', 'denumire' => 'Produs demo', 'cantitate' => '2']]],
]]);
$cereri = $awburiFan();
$c = $comanda('1033');
$verifica('aprobarea din ERP pe colete separate, fără link: restul (65,00) doar pe primul AWB („Cont Colector”, cu contul), al doilea fără',
    ($a2['ok'] ?? false) === true && count($cereri) === 2 && (float) ($cereri[0]['cod'] ?? 0) === 65.0 && ($cereri[0]['service'] ?? '') === 'Cont Colector'
    && ($cereri[0]['bankAccount'] ?? '') === $ibanTest && (float) ($cereri[1]['cod'] ?? -1) === 0.0 && ($cereri[1]['service'] ?? '') === 'Standard'
    && count((array) json_decode((string) ($c['fan_awb_list'] ?? ''), true)) === 2, json_encode([$a2, $cereri], JSON_UNESCAPED_UNICODE));
$jurnal = json_decode($unu("SELECT context_json FROM admin_activity_log WHERE action = 'awb_ramburs_rest' ORDER BY id DESC LIMIT 1"), true);
$raportate = array_slice($awbRaportate(), $inainteErp);
$verifica('… în jurnal primul AWB cu suma; ambele aprobări raportează AWB-urile în ERP', is_array($jurnal) && (int) ($jurnal['comanda_id'] ?? 0) === $id1033
    && ($jurnal['awb'] ?? '') === (string) $c['fan_awb'] && ($jurnal['suma'] ?? '') === '65.00' && count($raportate) === 2
    && ($raportate[1]['numar'] ?? '') === '1033', json_encode([$jurnal, $raportate], JSON_UNESCAPED_UNICODE));
$setare('fan_awb_single', '1');
// Comanda plecată pe colete, emisă din nou din Comenzi: un singur AWB nou; lista veche (emailul de tracking, fereastra
// comenzii, o aprobare reluată) nu mai rămâne, iar AWB-urile ei trec în istoric.
$awburiVechi = array_column((array) json_decode((string) ($c['fan_awb_list'] ?? ''), true), 'awb');
$inainteErp = count($awbRaportate());
$rez6 = $creeaza->invoke($controller, $db, $id1033, false, null, false);
$cereri = $awburiFan();
$c = $comanda('1033');
$istoric = array_column((array) json_decode((string) ($c['fan_awb_inlocuite'] ?? ''), true), 'awb');
$raportate = array_slice($awbRaportate(), $inainteErp);
$verifica('comanda pe colete, emisă din nou: un AWB, lista veche ștearsă, ambele AWB-uri vechi în istoric și în mesaj, raportat în ERP',
    ($rez6['ok'] ?? false) === true && count($cereri) === 1 && count($awburiVechi) === 2 && array_key_exists('fan_awb_list', $c) && $c['fan_awb_list'] === null
    && $istoric === $awburiVechi && str_contains((string) $rez6['message'], implode(', ', $awburiVechi))
    && !str_contains((string) $rez6['message'], 'Clientul a primit pe email')
    && $raportate === [['numar' => '1033', 'awb' => (string) $c['fan_awb']]], json_encode([$rez6, $c['fan_awb_list'], $istoric, $raportate], JSON_UNESCAPED_UNICODE));

// ── F. Comanda cu cardul neplătită ──────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== F. Comanda cu cardul neplătită');
$rez3 = $creeaza->invoke($controller, $db, $id1040, false, null, true);
$cereri = $awburiFan();
$verifica('comanda cu cardul neplătită, bifată de mână: AWB fără ramburs („FANbox”), nimic în jurnal',
    ($rez3['ok'] ?? false) === true && count($cereri) === 1 && (float) ($cereri[0]['cod'] ?? -1) === 0.0 && ($cereri[0]['service'] ?? '') === 'FANbox'
    && $unu("SELECT COUNT(*) FROM admin_activity_log WHERE action = 'awb_ramburs_rest' AND context_json LIKE :c", ['c' => '%"comanda_id":' . $id1040 . ',%']) === '0',
    json_encode([$rez3, $cereri], JSON_UNESCAPED_UNICODE));

// Fără „IBAN ramburs” în Setări livrare: restul nu pleacă ramburs (FAN ar întoarce banii cum vrea), AWB-ul se refuză înainte de FAN.
$setare('fan_cod_iban', null);
$p = $preview($id1028);
$awbInainte = $comanda('1028')['fan_awb'];
$rez4 = $creeaza->invoke($controller, $db, $id1028, false, null, true);
$cereri = $awburiFan();
$verifica('fără „IBAN ramburs”: previzualizarea o spune (fara_cont), emiterea bifată se refuză înainte de FAN, AWB-ul rămâne',
    ($p['rest_ramburs']['fara_cont'] ?? false) === true && ($rez4['ok'] ?? true) === false && str_contains((string) ($rez4['message'] ?? ''), 'IBAN ramburs')
    && $cereri === [] && $comanda('1028')['fan_awb'] === $awbInainte, json_encode([$rez($p), $rez4, $cereri], JSON_UNESCAPED_UNICODE));
$rez5 = $creeaza->invoke($controller, $db, $id1026, false, null, null);
$cereri = $awburiFan();
$verifica('… comanda cu ramburs, fără IBAN: ca înainte (AWB-ul pleacă, rambursul 402,00, contul gol)',
    ($rez5['ok'] ?? false) === true && count($cereri) === 1 && (float) ($cereri[0]['cod'] ?? 0) === 402.0 && ($cereri[0]['bankAccount'] ?? 'x') === '',
    json_encode([$rez5, $cereri], JSON_UNESCAPED_UNICODE));
$setare('fan_cod_iban', $ibanTest);

// ── G. Restul dintr-o rambursare ────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== G. Restul dintr-o rambursare');
// 1028 înapoi la 122,80, plătită cu BT; 20,00 lei rambursați din fereastra comenzii (plata BT socotită pe comandă, rambursată
// parțial): suma încasată scade la 102,80, deci „Rest de încasat” 20,00, dar sunt banii dați înapoi clientului.
$db->exec("UPDATE orders SET total = 122.80, paid_amount = 102.80, fan_awb = NULL, fan_awb_list = NULL, fan_tracking_status = NULL,
    erp_status = 'sent' WHERE id = $id1028");
$db->prepare("INSERT INTO bt_ipay_transactions (order_id, kind, mode, bt_order_number, amount_minor, approved_minor, deposited_minor,
    refunded_minor, state, in_comanda, refunded_at, created_at, updated_at)
    VALUES (:o, 'order', 'live', 'TEST-AR-1028', 12280, 12280, 12280, 2000, 'partially_refunded', 1, NOW(), NOW(), NOW())")
    ->execute(['o' => $id1028]);
$p = $preview($id1028);
$verifica('rambursare BT parțială (restul 20,00 din ea): bifa NEpusă implicit (din_rambursare), fără ramburs, „Standard”',
    ($p['rest_ramburs']['suma'] ?? 0) == 20.0 && ($p['rest_ramburs']['bifat'] ?? true) === false && ($p['rest_ramburs']['implicit'] ?? true) === false
    && ($p['rest_ramburs']['din_rambursare'] ?? false) === true && (float) ($p['trimis']['ramburs'] ?? -1) === 0.0
    && ($p['trimis']['serviciu'] ?? '') === 'Standard', $rez($p));
$p = $preview($id1028, '1');
$verifica('… bifată de mână: rambursul = restul (20,00), „Cont Colector”', (float) ($p['trimis']['ramburs'] ?? 0) === 20.0
    && ($p['trimis']['serviciu'] ?? '') === 'Cont Colector' && ($p['rest_ramburs']['bifat'] ?? false) === true, $rez($p));
$listaPagina = $cerere('GET', '/admin/orders?search=1028', $jarAdmin)['corp'];
$verifica('… fereastra „Emitere AWB FAN” spune de ce sub bifă',
    str_contains($listaPagina, 'Restul vine dintr-o rambursare: bifează doar dacă clientul chiar trebuie să plătească la livrare.'));
$inainteJurnal = $unu("SELECT COUNT(*) FROM admin_activity_log WHERE action = 'awb_ramburs_rest'");
$a3 = $aproba->invoke($controller, $db, $id1028, $comanda('1028'), ['facturaNumar' => 'TST-AR-3']);
$cereri = $awburiFan();
$verifica('… aprobarea din ERP (AWB-ul emis singur): niciun ramburs, „Standard”, nimic în jurnal',
    ($a3['ok'] ?? false) === true && count($cereri) === 1 && (float) ($cereri[0]['cod'] ?? -1) === 0.0 && ($cereri[0]['service'] ?? '') === 'Standard'
    && $unu("SELECT COUNT(*) FROM admin_activity_log WHERE action = 'awb_ramburs_rest'") === $inainteJurnal, json_encode([$a3, $cereri], JSON_UNESCAPED_UNICODE));
$rez7 = $creeaza->invoke($controller, $db, $id1028, false, null, true);
$cereri = $awburiFan();
$verifica('… emisă din nou, bifată de mână: rambursul = restul (20,00), „Cont Colector”, cu contul',
    ($rez7['ok'] ?? false) === true && count($cereri) === 1 && (float) ($cereri[0]['cod'] ?? 0) === 20.0 && ($cereri[0]['service'] ?? '') === 'Cont Colector'
    && ($cereri[0]['bankAccount'] ?? '') === $ibanTest, json_encode([$rez7, $cereri], JSON_UNESCAPED_UNICODE));
// Regula: orice rambursare BT pe comandă lasă bifa nepusă, și când restul vine apoi și dintr-un produs adăugat (85,00 = 20,00 + 65,00).
$db->exec("UPDATE orders SET total = 187.80 WHERE id = $id1028");
$p = $preview($id1028);
$verifica('… și cu un produs adăugat după rambursare (restul 85,00): tot nebifată implicit (orice rambursare BT pe comandă)',
    ($p['rest_ramburs']['suma'] ?? 0) == 85.0 && ($p['rest_ramburs']['bifat'] ?? true) === false && ($p['rest_ramburs']['din_rambursare'] ?? false) === true
    && (float) ($p['trimis']['ramburs'] ?? -1) === 0.0, $rez($p));
$p = $preview($id1035);
$verifica('… o comandă fără nicio rambursare rămâne neatinsă (fără rest, fără bifă)', !array_key_exists('rest_ramburs', $p), $rez($p));

// ── H. Curățenia ──────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== H. Curățenia');
$puneLaLoc();
$verifica('baza pusă la loc: CHECKSUM TABLE identic pe fiecare tabel', $sumeBaza() === $sumeInainte,
    implode(', ', array_keys(array_diff_assoc($sumeBaza(), $sumeInainte))));
$erori = is_file($fisierErori) ? (string) file_get_contents($fisierErori, false, null, $pozitieErori) : '';
$verifica('jurnalul PHP: niciun Warning, Notice sau Fatal nou', preg_match('/PHP (Warning|Notice|Fatal|Parse)/', $erori) !== 1, mb_substr($erori, 0, 1200));

$scrie('');
$scrie('Rezultat: ' . $trecute . ' trecute, ' . $esuate . ' eșuate. Raport: ' . $fisierRaport);
exit($esuate === 0 ? 0 : 1);
