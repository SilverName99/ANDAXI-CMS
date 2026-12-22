<?php

declare(strict_types=1);

/**
 * Testele linkului de plată pentru o factură din ERP (pluginul `link_plata`, App\Support\LinkPlataFactura; docs/PLUGINURI.md,
 * „Link de plată pentru o factură din ERP”), cu serverul de dezvoltare, ERP-ul fals (tools/dev/lib/erp-fals.php) și banca
 * falsă (tools/dev/lib/bt-fals.php). Pe o copie a bazei de test, cu migrările la zi:
 *
 *   CMS_DEV_DB=cms_dev_copie CMS_DEV_PORT=8761 tools/dev/php.sh tools/dev/test-link-plata-factura.php
 *
 * A. Adresele ERP-ului (semnate cu cheia de integrare): fără cheie / cu altă cheie refuzate; „disponibil”; crearea (aceeași
 *    cerere din nou = același link; suma peste rest refuzată; un link nou anulează linkul neplătit al aceleiași facturi).
 * B. Pagina publică: suma și factura, fără datele clientului; cheie necunoscută = 404; „Trimite pe email” (emailul site-ului);
 *    pornirea plății întreabă ERP-ul, apoi formularul EuPlătesc pe referința `F-…-n`; notificarea EuPlătesc semnată face
 *    linkul plătit și anunță ERP-ul (o singură dată).
 * C. Refuzurile: ERP-ul spune că nu mai e nimic de plătit (linkul se anulează), ERP-ul căzut cu ultimul rest prea mic,
 *    linkul expirat, linkul anulat de ERP (vestea „link_plata_factura”).
 * D. Banca Transilvania, în procesul testului, în producție pe banca falsă: pornirea (tranzacția `factura`, fără comandă),
 *    callback-ul autorizării → încasarea imediată → linkul plătit → ERP-ul anunțat; un link anulat între pornire și
 *    autorizare nu se încasează (suma se eliberează); bani încasați totuși pe un link anulat = „plătit în plus”.
 * E. ERP-ul căzut la anunțul plății: cronul (reiaAnunturile) îl reia.
 * F. Limita de cereri pe pagina linkului (429).
 * G. Curățenia: rândurile testului șterse, setările puse la loc.
 *
 * Raportul: $CMS_DEV_DIR/test-link-plata-factura-raport.txt. Cod de ieșire 0 doar dacă totul a trecut. Doar date inventate.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
require_once $radacina . '/bootstrap.php';

use App\Support\BtIpayGateway;
use App\Support\BtIpayPayments;
use App\Support\Database;
use App\Support\EuPlatescGateway;
use App\Support\LinkPlataFactura;
use App\Support\PaymentLink;
use App\Support\Settings;

$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$fisierRaport = $dosarDev . '/test-link-plata-factura-raport.txt';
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
$scrie('Test linkul de plată pentru o factură din ERP ANDAXI-CMS — ' . date('Y-m-d H:i:s') . ', PHP ' . PHP_VERSION);

// ── Serverul, baza, serverele false ──────────────────────────────────────────────────────────────────────────────────
$port = (int) (getenv('CMS_DEV_PORT') ?: '8701');
$baza = 'http://127.0.0.1:' . $port;
$cerere = static function (string $metoda, string $cale, array $date = [], array $antete = [], bool $json = false) use ($baza): array {
    $primite = [];
    $url = str_starts_with($cale, 'http') ? $cale : $baza . $cale;
    $c = curl_init($url);
    curl_setopt_array($c, [
        CURLOPT_CUSTOMREQUEST => $metoda, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOPROXY => '*',
        CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => array_merge(['User-Agent: Mozilla/5.0 (X11; Linux x86_64) test-link-plata-factura'],
            $json ? ['Content-Type: application/json'] : [], $antete),
        CURLOPT_HEADERFUNCTION => static function ($c, string $linie) use (&$primite): int {
            if (str_contains($linie, ':')) {
                [$nume, $valoare] = explode(':', $linie, 2);
                $primite[strtolower(trim($nume))] = trim($valoare);
            }
            return strlen($linie);
        },
    ]);
    if ($metoda === 'POST') {
        curl_setopt($c, CURLOPT_POSTFIELDS, $json ? (string) json_encode($date, JSON_UNESCAPED_UNICODE) : http_build_query($date));
    }
    $corp = (string) curl_exec($c);
    $cod = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    return ['cod' => $cod, 'antete' => $primite, 'corp' => $corp, 'json' => json_decode($corp, true)];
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
if (!$db instanceof PDO || !LinkPlataFactura::areTabel($db)) {
    $scrie('EROARE: baza de test nu are tabelul link_plata_facturi; rulează întâi tools/dev/php.sh scripts/migreaza.php --aplica');
    exit(1);
}
BtIpayPayments::ensureSchema($db);
$unu = static function (string $sql, array $param = []) use ($db): string {
    $stmt = $db->prepare($sql);
    $stmt->execute($param);
    $valoare = $stmt->fetchColumn();
    return $valoare === false || $valoare === null ? '' : (string) $valoare;
};
$setare = static function (string $cheie, ?string $valoare) use ($db): void {
    if ($valoare === null) {
        $db->prepare('DELETE FROM settings WHERE `key` = :k')->execute(['k' => $cheie]);
        return;
    }
    $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
        ->execute(['k' => $cheie, 'v' => $valoare]);
};
$link = static fn (int $erpLinkId): array => LinkPlataFactura::dupaErpLinkId($db, $erpLinkId) ?? [];

$CHEI = ['euplatesc_enabled', 'euplatesc_merchant_id', 'euplatesc_secret_key', 'bt_ipay_enabled', 'bt_ipay_admin_only', 'stripe_enabled',
    'erp_enabled', 'erp_url', 'erp_api_key', 'erp_timeout'];
$setariInainte = [];
foreach ($CHEI as $cheie) {
    $v = $db->prepare('SELECT `value` FROM settings WHERE `key` = :k');
    $v->execute(['k' => $cheie]);
    $r = $v->fetchColumn();
    $setariInainte[$cheie] = $r === false ? null : (string) $r;
}
$maxEmail = (int) $unu('SELECT COALESCE(MAX(id), 0) FROM email_send_history');
$maxLimita = (int) $unu('SELECT COALESCE(MAX(id), 0) FROM register_submit_logs');
$maxBt = (int) $unu('SELECT COALESCE(MAX(id), 0) FROM bt_ipay_transactions');
$maxBtLog = (int) $unu('SELECT COALESCE(MAX(id), 0) FROM bt_ipay_log');
$fisierErori = $dosarDev . '/php-erori.log';
$pozitieErori = is_file($fisierErori) ? (int) filesize($fisierErori) : 0;
$dosarBt = $dosarDev . '/test-link-plata-factura-bt-' . getmypid();
$dosarErp = $dosarDev . '/test-link-plata-factura-erp-' . getmypid();
$portBt = $port + 71;
$portErp = $port + 72;
$procese = [];
$ID_TEST = 990000; // id-urile din ERP-ul fals ale testului: 990001 …

$puneLaLoc = static function () use ($db, &$procese, $dosarBt, $dosarErp, $amPornitServerul, $radacina, $setariInainte, $setare,
    $maxEmail, $maxLimita, $maxBt, $maxBtLog, $ID_TEST): void {
    foreach ($procese as $pid) {
        if ($pid > 0 && posix_kill($pid, 0)) {
            exec('pkill -TERM -P ' . (int) $pid . ' 2>/dev/null');
            posix_kill($pid, SIGTERM);
        }
    }
    $procese = [];
    $db->prepare('DELETE FROM link_plata_facturi WHERE erp_link_id > :id')->execute(['id' => $ID_TEST]);
    $db->prepare('DELETE FROM bt_ipay_transactions WHERE id > :id')->execute(['id' => $maxBt]);
    $db->prepare('DELETE FROM bt_ipay_log WHERE id > :id')->execute(['id' => $maxBtLog]);
    $db->prepare('DELETE FROM email_send_history WHERE id > :id')->execute(['id' => $maxEmail]);
    $db->prepare('DELETE FROM register_submit_logs WHERE id > :id')->execute(['id' => $maxLimita]);
    foreach ($setariInainte as $cheie => $valoare) {
        $setare($cheie, $valoare);
    }
    foreach ([$dosarBt, $dosarErp] as $dosar) {
        foreach (glob($dosar . '/*') ?: [] as $fisier) {
            @unlink($fisier);
        }
        @rmdir($dosar);
    }
    if ($amPornitServerul) {
        exec(escapeshellarg($radacina . '/tools/dev/server.sh') . ' --opreste >/dev/null 2>&1');
    }
};
register_shutdown_function(static function () use ($puneLaLoc): void {
    $puneLaLoc();
});

$porneste = static function (string $router, int $portServer, array $mediu) use ($radacina, $dosarDev, &$procese, $cerere): bool {
    $env = '';
    foreach ($mediu as $cheie => $valoare) {
        $env .= ' ' . $cheie . '=' . escapeshellarg($valoare);
    }
    $pid = (int) trim((string) shell_exec('cd ' . escapeshellarg($radacina) . ' && env PHP_CLI_SERVER_WORKERS=4' . $env . ' nohup '
        . escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d log_errors=1 -d ' . escapeshellarg('error_log=' . $dosarDev . '/php-erori.log')
        . ' -S 127.0.0.1:' . $portServer . ' ' . escapeshellarg($router) . ' > /dev/null 2>&1 & echo $!'));
    $procese[] = $pid;
    for ($i = 0; $i < 50; $i++) {
        if ($cerere('GET', 'http://127.0.0.1:' . $portServer . '/api/site/ping')['cod'] > 0) {
            return true;
        }
        usleep(100000);
    }
    return false;
};
@mkdir($dosarErp, 0770, true);
file_put_contents($dosarErp . '/mod', 'normal');
file_put_contents($dosarErp . '/cereri.jsonl', '');
@mkdir($dosarBt, 0770, true);
file_put_contents($dosarBt . '/cereri.jsonl', '');
if (!$porneste($radacina . '/tools/dev/lib/erp-fals.php', $portErp, ['ERP_FALS_DOSAR' => $dosarErp])
    || !$porneste($radacina . '/tools/dev/lib/bt-fals.php', $portBt, ['BT_FALS_DOSAR' => $dosarBt])) {
    $scrie('EROARE: ERP-ul fals sau banca falsă nu pornesc (porturile ' . $portErp . ', ' . $portBt . ')');
    exit(1);
}
/** Cererile primite de ERP-ul fals pe o cale (ale linkurilor de factură, cu corpul). */
$laErp = static function (string $cale) use ($dosarErp): array {
    $out = [];
    foreach (file($dosarErp . '/cereri.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linie) {
        $r = json_decode($linie, true);
        if (is_array($r) && ($r['cale'] ?? '') === $cale) {
            $out[] = $r;
        }
    }
    return $out;
};

$secretEu = '00112233445566778899AABBCCDDEEFF';
$CHEIE = 'cheie-erp-fals-' . bin2hex(random_bytes(4));
foreach (['euplatesc_enabled' => '1', 'euplatesc_merchant_id' => 'comerciant-test', 'euplatesc_secret_key' => $secretEu,
    'bt_ipay_enabled' => '1', 'bt_ipay_admin_only' => '0', 'stripe_enabled' => '0',
    'erp_enabled' => '1', 'erp_url' => 'http://127.0.0.1:' . $portErp, 'erp_api_key' => $CHEIE, 'erp_timeout' => '20',
] as $cheie => $valoare) {
    $setare($cheie, $valoare);
}
$semnat = ['X-Andaxi-Site-Key: ' . $CHEIE];
$api = static fn (string $cale, array $corp, array $antete = []) => $cerere('POST', '/api/erp/link-plata-factura' . $cale, $corp,
    $antete === [] ? $semnat : $antete, true);
$cerereLink = static fn (int $n, int $factura, string $numar, float $suma, array $extra = []): array => $extra + [
    'erpLinkId' => $ID_TEST + $n, 'facturaId' => $factura, 'facturaNumar' => $numar, 'clientNume' => 'Client Exemplu SRL',
    'email' => 'client.exemplu@exemplu.test', 'telefon' => '0700000000', 'suma' => $suma, 'rest' => $suma,
    'descriere' => 'Factura ' . $numar, 'zile' => 7,
];
$ipn = static function (string $referinta, string $suma, string $actiune = '0', string $epId = '') use ($cerere, $secretEu): array {
    $date = ['amount' => $suma, 'curr' => 'RON', 'invoice_id' => $referinta, 'ep_id' => $epId !== '' ? $epId : 'EP' . strtoupper(bin2hex(random_bytes(6))),
        'merch_id' => 'comerciant-test', 'action' => $actiune, 'message' => $actiune === '0' ? 'Approved' : 'Insufficient funds',
        'approval' => $actiune === '0' ? 'A' . random_int(10000, 99999) : '', 'timestamp' => gmdate('YmdHis'), 'nonce' => bin2hex(random_bytes(8))];
    $date['fp_hash'] = EuPlatescGateway::hash(array_map(static fn (string $k): string => (string) $date[$k],
        ['amount', 'curr', 'invoice_id', 'ep_id', 'merch_id', 'action', 'message', 'approval', 'timestamp', 'nonce']), $secretEu);
    return $cerere('POST', '/webhook/euplatesc', $date);
};

// ── A. Adresele ERP-ului ─────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== A. Adresele cerute de ERP (cheia de integrare)');
$verifica('referința unui link de factură („F-…-n”) nu se confundă cu o comandă sau cu un link de diferență',
    LinkPlataFactura::pareReferinta('F-TST100-1') && !LinkPlataFactura::pareReferinta('1057-P1') && !LinkPlataFactura::pareReferinta('1057')
    && !PaymentLink::pareReferintaDeLink('F-TST100-1'));
$r = $api('/disponibil', [], ['X-Andaxi-Site-Key: ']);
$verifica('fără cheie: 401', $r['cod'] === 401, $r['corp']);
$r = $api('/disponibil', [], ['X-Andaxi-Site-Key: alta-cheie']);
$verifica('cu altă cheie: 401', $r['cod'] === 401, $r['corp']);
$r = $api('/disponibil', []);
$verifica('„disponibil”: da, cu EuPlătesc (serverul de dezvoltare are BT în modul test)', $r['cod'] === 200 && ($r['json']['disponibil'] ?? null) === true
    && ($r['json']['procesator'] ?? '') === 'euplatesc', $r['corp']);
$r = $api('', $cerereLink(1, 501, 'TST100', 121.0));
$url1 = (string) ($r['json']['url'] ?? '');
$verifica('crearea: linkul /plata/factura/{cheie de 48 de caractere}, referința F-TST100-1, EuPlătesc, valabil 7 zile', $r['cod'] === 200
    && preg_match('#/plata/factura/[a-f0-9]{48}$#', $url1) === 1 && ($r['json']['referinta'] ?? '') === 'F-TST100-1'
    && ($r['json']['procesator'] ?? '') === 'euplatesc' && ($r['json']['status'] ?? '') === 'pending'
    && abs((strtotime((string) ($r['json']['expiraLa'] ?? '')) ?: 0) - (time() + 7 * 86400)) < 120, $r['corp']);
$din2 = $api('', $cerereLink(1, 501, 'TST100', 121.0));
$verifica('aceeași cerere din nou (ERP-ul a reîncercat): același link', $din2['cod'] === 200 && ($din2['json']['url'] ?? '') === $url1
    && (int) $unu('SELECT COUNT(*) FROM link_plata_facturi WHERE factura_id = 501') === 1, $din2['corp']);
$peste = $api('', $cerereLink(2, 502, 'TST101', 60.0, ['rest' => 50.0]));
$verifica('suma peste restul facturii: refuzată (422)', $peste['cod'] === 422 && str_contains((string) ($peste['json']['message'] ?? ''), 'mai mare'), $peste['corp']);
$api('', $cerereLink(3, 503, 'TST102', 30.0));
$nou = $api('', $cerereLink(4, 503, 'TST102', 30.0));
$verifica('un link nou pentru aceeași factură îl anulează pe cel neplătit (un singur link activ); referința următoare F-TST102-2',
    $nou['cod'] === 200 && ($link($ID_TEST + 3)['status'] ?? '') === 'cancelled' && ($nou['json']['referinta'] ?? '') === 'F-TST102-2', $nou['corp']);

// ── B. Pagina publică, emailul, EuPlătesc ────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== B. Pagina linkului, emailul, plata prin EuPlătesc');
$cale1 = (string) parse_url($url1, PHP_URL_PATH);
$pagina = $cerere('GET', $cale1);
$verifica('pagina: „Plata facturii TST100”, 121,00 lei, „Plătește cu cardul”, EuPlătesc', $pagina['cod'] === 200
    && str_contains($pagina['corp'], 'Plata facturii TST100') && str_contains($pagina['corp'], '121,00 lei')
    && str_contains($pagina['corp'], 'Plătește cu cardul') && str_contains($pagina['corp'], 'procesatorului EuPlătesc'), mb_substr(strip_tags($pagina['corp']), 0, 600));
$verifica('… fără datele clientului (nume, email, telefon) și fără indexare', !str_contains($pagina['corp'], 'Client Exemplu')
    && !str_contains($pagina['corp'], 'client.exemplu@') && !str_contains($pagina['corp'], '0700000000')
    && str_contains(strtolower($pagina['antete']['x-robots-tag'] ?? ''), 'noindex'));
$necunoscut = $cerere('GET', '/plata/factura/' . str_repeat('ab', 24));
$verifica('o cheie necunoscută: 404', $necunoscut['cod'] === 404 && str_contains($necunoscut['corp'], 'nu există'));
$email = $api('/email', ['erpLinkId' => $ID_TEST + 1]);
$emailRand = $db->query("SELECT * FROM email_send_history WHERE id > $maxEmail AND email_type = 'payment_link_factura' ORDER BY id DESC LIMIT 1")
    ->fetch(PDO::FETCH_ASSOC) ?: [];
$verifica('„Trimite pe email”: emailul site-ului „Plata facturii TST100”, trimis clientului', $email['cod'] === 200
    && ($emailRand['recipient'] ?? '') === 'client.exemplu@exemplu.test' && ($emailRand['subject'] ?? '') === 'Plata facturii TST100'
    && ($emailRand['status'] ?? '') === 'sent' && ($link($ID_TEST + 1)['email_trimis_la'] ?? null) !== null
    && (int) ($link($ID_TEST + 1)['emailuri'] ?? 0) === 1, $email['corp'] . ' ' . json_encode($emailRand, JSON_UNESCAPED_UNICODE));
$faraEmail = $api('', $cerereLink(9, 509, 'TST109', 5.0, ['email' => '']));
$e9 = $api('/email', ['erpLinkId' => $ID_TEST + 9]);
$verifica('„Trimite pe email” fără adresa clientului: refuzat (422), nimic trimis', $faraEmail['cod'] === 200 && $e9['cod'] === 422
    && str_contains((string) ($e9['json']['message'] ?? ''), 'email'), $e9['corp']);
$start = $cerere('POST', $cale1);
$stare = $laErp('/api/site/facturi/link-plata/stare');
$verifica('„Plătește cu cardul”: site-ul întreabă întâi ERP-ul (cu cheia), pentru acest link', count($stare) === 1
    && (int) ($stare[0]['corp']['erpLinkId'] ?? 0) === $ID_TEST + 1 && ($stare[0]['cheie'] ?? '') === $CHEIE, json_encode($stare));
$verifica('… apoi formularul EuPlătesc pe referința linkului (F-TST100-1), „Factura TST100”, 121.00', $start['cod'] === 200
    && str_contains($start['corp'], 'name="invoice_id" value="F-TST100-1"') && str_contains($start['corp'], 'name="amount" value="121.00"')
    && str_contains($start['corp'], 'Factura TST100'), mb_substr(strip_tags($start['corp']), 0, 400));
$refuzat = $ipn('F-TST100-1', '121.00', '1');
$verifica('notificarea unui refuz de card: linkul rămâne de plătit', $refuzat['cod'] === 200 && ($link($ID_TEST + 1)['status'] ?? '') === 'pending', $refuzat['corp']);
$altaSuma = $ipn('F-TST100-1', '100.00');
$verifica('notificarea cu altă sumă: refuzată, linkul neatins', ($link($ID_TEST + 1)['status'] ?? '') === 'pending', $altaSuma['corp']);
$ep = 'EP' . strtoupper(bin2hex(random_bytes(6)));
$buna = $ipn('F-TST100-1', '121.00', '0', $ep);
$l1 = $link($ID_TEST + 1);
$platit = $laErp('/api/site/facturi/link-plata/platit');
$verifica('notificarea bună: linkul plătit (121,00, ep_id-ul), nu e „în plus”', $buna['cod'] === 200 && ($l1['status'] ?? '') === 'paid'
    && ($l1['suma_platita'] ?? '') === '121.00' && ($l1['ep_id'] ?? '') === $ep && (int) ($l1['platit_in_plus'] ?? 1) === 0, json_encode($l1));
$verifica('… ERP-ul primește plata (semnată): linkul, suma, procesatorul, referința procesatorului', count($platit) === 1
    && (int) ($platit[0]['corp']['erpLinkId'] ?? 0) === $ID_TEST + 1 && (float) ($platit[0]['corp']['suma'] ?? 0) === 121.0
    && ($platit[0]['corp']['procesator'] ?? '') === 'euplatesc' && ($platit[0]['corp']['referintaProcesator'] ?? '') === $ep
    && ($platit[0]['corp']['referinta'] ?? '') === 'F-TST100-1' && ($platit[0]['corp']['platitInPlus'] ?? null) === false
    && ($platit[0]['cheie'] ?? '') === $CHEIE && ($l1['erp_anuntat_la'] ?? null) !== null, json_encode($platit));
$ipn('F-TST100-1', '121.00', '0', $ep);
$verifica('aceeași notificare din nou: nimic nou spre ERP', count($laErp('/api/site/facturi/link-plata/platit')) === 1);
$paginaPlatita = $cerere('GET', $cale1);
$verifica('pagina linkului plătit: „Plata a fost efectuată” (200), fără buton', $paginaPlatita['cod'] === 200
    && str_contains($paginaPlatita['corp'], 'Plata a fost efectuată')
    && !str_contains($paginaPlatita['corp'], 'Plătește cu cardul'));
$dinNou = $cerere('POST', $cale1);
$verifica('pornirea pe linkul plătit: înapoi pe pagină, fără formular', in_array($dinNou['cod'], [302, 303], true)
    && !str_contains($dinNou['corp'], 'invoice_id'), (string) $dinNou['cod']);

// ── C. Refuzurile ────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== C. Nimic de plătit, ERP-ul căzut, expirat, anulat din ERP');
$r5 = $api('', $cerereLink(5, 505, 'TST105', 50.0));
$cale5 = (string) parse_url((string) ($r5['json']['url'] ?? ''), PHP_URL_PATH);
file_put_contents($dosarErp . '/link-plata-stare.json', '{"activ": false, "deIncasat": 0, "motiv": "Factura nu mai are nimic de încasat."}');
$s5 = $cerere('POST', $cale5);
$l5 = $link($ID_TEST + 5);
$verifica('ERP-ul spune că factura nu mai are nimic de încasat: plata nu pornește, linkul se anulează', in_array($s5['cod'], [302, 303], true)
    && ($l5['status'] ?? '') === 'cancelled' && (string) ($l5['rest_cunoscut'] ?? '') === '0.00' && !str_contains($s5['corp'], 'invoice_id'), json_encode($l5));
$verifica('… pagina lui: nu mai e valabil (410), fără buton', ($p5 = $cerere('GET', $cale5))['cod'] === 410 && !str_contains($p5['corp'], 'Plătește cu cardul'));
@unlink($dosarErp . '/link-plata-stare.json');

$r6 = $api('', $cerereLink(6, 506, 'TST106', 50.0));
$cale6 = (string) parse_url((string) ($r6['json']['url'] ?? ''), PHP_URL_PATH);
file_put_contents($dosarErp . '/mod', '500');
$s6 = $cerere('POST', $cale6);
$verifica('ERP-ul nu răspunde, ultimul rest trimis (50,00) acoperă linkul: plata pornește', $s6['cod'] === 200
    && str_contains($s6['corp'], 'name="invoice_id" value="F-TST106-1"'), mb_substr(strip_tags($s6['corp']), 0, 300));
$vest = $cerere('POST', '/api/erp/notificare', ['eveniment' => 'link_plata_factura', 'erpLinkId' => $ID_TEST + 6, 'actiune' => 'rest', 'rest' => 10],
    $semnat, true);
$s6b = $cerere('POST', $cale6);
$verifica('ERP-ul trimite restul nou (10,00, vestea „link_plata_factura”); căzut din nou: plata nu mai pornește',
    $vest['cod'] === 200 && (string) ($link($ID_TEST + 6)['rest_cunoscut'] ?? '') === '10.00' && in_array($s6b['cod'], [302, 303], true)
    && ($link($ID_TEST + 6)['status'] ?? '') === 'pending', $vest['corp']);
file_put_contents($dosarErp . '/mod', 'normal');

$r7 = $api('', $cerereLink(7, 507, 'TST107', 20.0));
$cale7 = (string) parse_url((string) ($r7['json']['url'] ?? ''), PHP_URL_PATH);
$db->prepare('UPDATE link_plata_facturi SET expires_at = :t WHERE erp_link_id = :id')->execute(['t' => date('Y-m-d H:i:s', time() - 60), 'id' => $ID_TEST + 7]);
$p7 = $cerere('GET', $cale7);
$verifica('linkul trecut de termen: „a expirat” (410), starea „expired”', $p7['cod'] === 410 && str_contains($p7['corp'], 'a expirat')
    && ($link($ID_TEST + 7)['status'] ?? '') === 'expired');
$s7 = $cerere('POST', $cale7);
$verifica('… și pornirea plății e refuzată', in_array($s7['cod'], [302, 303], true) && !str_contains($s7['corp'], 'invoice_id'));
$stareErp = $api('/stare', ['erpLinkId' => $ID_TEST + 7]);
$verifica('„stare” cerută de ERP: „expired”', ($stareErp['json']['status'] ?? '') === 'expired', $stareErp['corp']);

$r8 = $api('', $cerereLink(8, 508, 'TST108', 20.0));
$cale8 = (string) parse_url((string) ($r8['json']['url'] ?? ''), PHP_URL_PATH);
$an = $cerere('POST', '/api/erp/notificare', ['eveniment' => 'link_plata_factura', 'erpLinkId' => $ID_TEST + 8, 'actiune' => 'anuleaza',
    'motiv' => 'Factura a fost plătită prin OP.'], $semnat, true);
$verifica('ERP-ul anulează linkul (vestea „link_plata_factura”, pe /api/erp/notificare): linkul anulat, pagina refuză', $an['cod'] === 200
    && ($link($ID_TEST + 8)['status'] ?? '') === 'cancelled' && ($link($ID_TEST + 8)['motiv_anulare'] ?? '') === 'Factura a fost plătită prin OP.'
    && $cerere('GET', $cale8)['cod'] === 410, $an['corp']);
$an2 = $api('/anuleaza', ['erpLinkId' => $ID_TEST + 999, 'motiv' => 'x']);
$verifica('anularea unui link pe care site-ul nu-l are: „ok”, ignorată (ERP-ul închide vestea)', $an2['cod'] === 200, $an2['corp']);

// ── D. Banca Transilvania ────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== D. Banca Transilvania (în procesul testului, banca falsă)');
foreach (['BT_IPAY_MODE' => 'live', 'BT_IPAY_LIVE_USER' => 'fals', 'BT_IPAY_LIVE_PASS' => 'fals', 'BT_IPAY_LIVE_CALLBACK_KEY' => 'cheie-falsa',
    'BT_IPAY_BASE_URL_OVERRIDE' => 'http://127.0.0.1:' . $portBt] as $cheie => $valoare) {
    putenv($cheie . '=' . $valoare);
    $_ENV[$cheie] = $valoare;
}
$stariBt = static function (array $schimbari) use ($dosarBt): void {
    $stari = is_file($dosarBt . '/stari.json') ? (json_decode((string) file_get_contents($dosarBt . '/stari.json'), true) ?: []) : [];
    foreach ($schimbari as $id => $s) {
        $stari[$id] = array_replace_recursive($stari[$id] ?? [], $s);
    }
    file_put_contents($dosarBt . '/stari.json', json_encode($stari));
};
$autorizata = static fn (int $suma): array => ['orderStatus' => 1, 'amount' => $suma, 'currency' => '946', 'actionCode' => 0,
    'cardAuthInfo' => ['approvalCode' => 'BT' . random_int(1000, 9999)], 'paymentAmountInfo' => ['approvedAmount' => $suma, 'depositedAmount' => 0]];
$laBanca = static function (string $operatie, string $id) use ($dosarBt): int {
    $n = 0;
    foreach (file($dosarBt . '/cereri.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linie) {
        $r = json_decode($linie, true);
        if (is_array($r) && basename((string) ($r['cale'] ?? '')) === $operatie && (string) ($r['parametri']['orderId'] ?? '') === $id) {
            $n++;
        }
    }
    return $n;
};
$setari = static fn (): array => Settings::all($db);
$verifica('BT în producție, deschis clienților, pe banca falsă: linkurile noi de factură merg prin BT',
    LinkPlataFactura::disponibil($db, $setari())['procesator'] === PaymentLink::PROCESATOR_BT);
$c10 = LinkPlataFactura::creeaza($db, $cerereLink(10, 510, 'TST110', 60.5), $setari());
$l10 = $c10['link'] ?? [];
$s10 = BtIpayPayments::pornestePlataFactura($db, $l10, 'http://127.0.0.1:' . $port . '/checkout/bt/retur', 'Mozilla/5.0');
$tx10 = BtIpayPayments::tx($db, (int) ($s10['tx_id'] ?? 0)) ?? [];
$verifica('pornirea: o plată la bancă „factura”, fără comandă, pe referința linkului (F-TST110-1), 60,50, „Factura TST110 F-TST110-1” (referința și în textul plății, pentru extrasul POS)',
    ($l10['procesator'] ?? '') === 'btipay' && $s10['ok'] && ($tx10['kind'] ?? '') === 'factura' && $tx10['order_id'] === null
    && (int) ($tx10['link_id'] ?? 0) === (int) ($l10['id'] ?? -1) && ($tx10['bt_order_number'] ?? '') === 'F-TST110-1'
    && (int) ($tx10['amount_minor'] ?? 0) === 6050 && str_contains((string) file_get_contents($dosarBt . '/cereri.jsonl'), 'Factura TST110 F-TST110-1'),
    json_encode([$c10, $s10, $tx10]));
$s10b = BtIpayPayments::pornestePlataFactura($db, $l10, 'http://127.0.0.1:' . $port . '/checkout/bt/retur');
$verifica('a doua pornire în 10 minute: aceeași plată (aceeași pagină a băncii)', $s10b['ok'] && $s10b['tx_id'] === $s10['tx_id']);
$platiteInainte = count($laErp('/api/site/facturi/link-plata/platit'));
$stariBt(['fals-F-TST110-1' => $autorizata(6050)]);
$cb = BtIpayPayments::verificaDinCallback($db, (int) $s10['tx_id']);
$tx10 = BtIpayPayments::tx($db, (int) $s10['tx_id']) ?? [];
$l10 = $link($ID_TEST + 10);
$platite = $laErp('/api/site/facturi/link-plata/platit');
$verifica('callback-ul autorizării: încasată imediat (deposit la bancă), socotită pe link', $cb['ok'] && ($tx10['state'] ?? '') === 'deposited'
    && (int) ($tx10['deposited_minor'] ?? 0) === 6050 && (int) ($tx10['in_comanda'] ?? 0) === 1 && $laBanca('deposit.do', 'fals-F-TST110-1') === 1,
    json_encode([$cb, $tx10]));
$verifica('… linkul plătit (60,50) și ERP-ul anunțat: procesatorul btipay, referința băncii', ($l10['status'] ?? '') === 'paid'
    && ($l10['suma_platita'] ?? '') === '60.50' && count($platite) === $platiteInainte + 1
    && ($platite[count($platite) - 1]['corp']['procesator'] ?? '') === 'btipay'
    && ($platite[count($platite) - 1]['corp']['referintaProcesator'] ?? '') === 'fals-F-TST110-1', json_encode($l10));

// Anulat între pornire și autorizare: nu se încasează nimic.
$c11 = LinkPlataFactura::creeaza($db, $cerereLink(11, 511, 'TST111', 40.0), $setari());
$s11 = BtIpayPayments::pornestePlataFactura($db, $c11['link'] ?? [], 'http://127.0.0.1:' . $port . '/checkout/bt/retur');
LinkPlataFactura::aplicaVesteErp($db, ['erpLinkId' => $ID_TEST + 11, 'actiune' => 'anuleaza', 'motiv' => 'Plătită prin OP.']);
$stariBt(['fals-F-TST111-1' => $autorizata(4000)]);
$platiteInainte = count($laErp('/api/site/facturi/link-plata/platit'));
BtIpayPayments::verificaDinCallback($db, (int) ($s11['tx_id'] ?? 0));
$tx11 = BtIpayPayments::tx($db, (int) ($s11['tx_id'] ?? 0)) ?? [];
$verifica('linkul anulat înainte de autorizare: suma NU se încasează, se eliberează (reverse), linkul rămâne anulat, ERP-ul nu primește nimic',
    $s11['ok'] && ($tx11['state'] ?? '') === 'reversed' && $laBanca('deposit.do', 'fals-F-TST111-1') === 0 && $laBanca('reverse.do', 'fals-F-TST111-1') === 1
    && ($link($ID_TEST + 11)['status'] ?? '') === 'cancelled' && count($laErp('/api/site/facturi/link-plata/platit')) === $platiteInainte,
    json_encode($tx11));

// Factura plătită altfel între pornire și autorizare (ERP-ul spune acum că nu mai e nimic de încasat): nu se încasează.
$c14 = LinkPlataFactura::creeaza($db, $cerereLink(14, 514, 'TST114', 33.0), $setari());
$s14 = BtIpayPayments::pornestePlataFactura($db, $c14['link'] ?? [], 'http://127.0.0.1:' . $port . '/checkout/bt/retur');
file_put_contents($dosarErp . '/link-plata-stare.json', '{"activ": false, "deIncasat": 0, "motiv": "Plătită prin OP."}');
$stariBt(['fals-F-TST114-1' => $autorizata(3300)]);
$platiteInainte = count($laErp('/api/site/facturi/link-plata/platit'));
BtIpayPayments::verificaDinCallback($db, (int) ($s14['tx_id'] ?? 0));
$tx14 = BtIpayPayments::tx($db, (int) ($s14['tx_id'] ?? 0)) ?? [];
$verifica('ERP-ul spune la autorizare că factura nu mai are nimic de încasat: nu se încasează, suma se eliberează, linkul anulat',
    ($tx14['state'] ?? '') === 'reversed' && $laBanca('deposit.do', 'fals-F-TST114-1') === 0 && ($link($ID_TEST + 14)['status'] ?? '') === 'cancelled'
    && count($laErp('/api/site/facturi/link-plata/platit')) === $platiteInainte, json_encode($tx14));
@unlink($dosarErp . '/link-plata-stare.json');

// Anulat, dar banii încasați totuși (din portalul băncii): plătit, cu „în plus”.
$c12 = LinkPlataFactura::creeaza($db, $cerereLink(12, 512, 'TST112', 25.0), $setari());
$s12 = BtIpayPayments::pornestePlataFactura($db, $c12['link'] ?? [], 'http://127.0.0.1:' . $port . '/checkout/bt/retur');
LinkPlataFactura::aplicaVesteErp($db, ['erpLinkId' => $ID_TEST + 12, 'actiune' => 'anuleaza', 'motiv' => 'Factura stornată.']);
$stariBt(['fals-F-TST112-1' => ['orderStatus' => 2, 'amount' => 2500, 'currency' => '946', 'actionCode' => 0,
    'paymentAmountInfo' => ['approvedAmount' => 2500, 'depositedAmount' => 2500]]]);
BtIpayPayments::verificaDinCallback($db, (int) ($s12['tx_id'] ?? 0));
$l12 = $link($ID_TEST + 12);
$ultima = $laErp('/api/site/facturi/link-plata/platit');
$ultima = $ultima[count($ultima) - 1] ?? [];
$verifica('bani încasați totuși pe un link anulat: linkul „plătit”, cu „plătit în plus” și nota; ERP-ul primește plata cu platitInPlus',
    ($l12['status'] ?? '') === 'paid' && (int) ($l12['platit_in_plus'] ?? 0) === 1 && str_contains((string) ($l12['nota'] ?? ''), 'rambursat')
    && (int) ($ultima['corp']['erpLinkId'] ?? 0) === $ID_TEST + 12 && ($ultima['corp']['platitInPlus'] ?? null) === true, json_encode([$l12, $ultima]));
foreach (['BT_IPAY_MODE' => 'test', 'BT_IPAY_LIVE_USER' => '', 'BT_IPAY_LIVE_PASS' => '', 'BT_IPAY_BASE_URL_OVERRIDE' => 'http://127.0.0.1:9'] as $cheie => $valoare) {
    putenv($cheie . '=' . $valoare);
    $_ENV[$cheie] = $valoare;
}

// ── E. ERP-ul căzut la anunț ─────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== E. ERP-ul căzut când vine plata: cronul reia anunțul');
$r13 = $api('', $cerereLink(13, 513, 'TST113', 15.0));
file_put_contents($dosarErp . '/mod', '500');
$ipn('F-TST113-1', '15.00');
$l13 = $link($ID_TEST + 13);
$verifica('plata a venit, ERP-ul a răspuns cu eroare: linkul plătit, anunțul neconfirmat, o încercare, următoarea programată',
    ($l13['status'] ?? '') === 'paid' && $l13['erp_anuntat_la'] === null && (int) $l13['erp_incercari'] === 1 && $l13['erp_urmatoarea'] !== null
    && (string) ($l13['erp_eroare'] ?? '') !== '', json_encode($l13));
file_put_contents($dosarErp . '/mod', 'normal');
$db->prepare('UPDATE link_plata_facturi SET erp_urmatoarea = :t WHERE erp_link_id = :id')->execute(['t' => date('Y-m-d H:i:s', time() - 5), 'id' => $ID_TEST + 13]);
$iesire = [];
exec('cd ' . escapeshellarg($radacina) . ' && ' . escapeshellarg($radacina . '/tools/dev/php.sh') . ' scripts/erp-sync.php 2>&1', $iesire);
$verifica('cronul ERP-ului (scripts/erp-sync.php) reia anunțul: ERP-ul îl primește, linkul e anunțat', $link($ID_TEST + 13)['erp_anuntat_la'] !== null
    && str_contains(implode("\n", $iesire), 'Plăți de facturi anunțate ERP-ului: 1 din 1'), implode(' | ', array_slice($iesire, 0, 8)));

// ── F. Limita de cereri ──────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== F. Limita de cereri pe pagina linkului');
$coduri = [];
for ($i = 0; $i < LinkPlataFactura::VIZITE_LA_15_MINUTE + 3; $i++) {
    $coduri[] = $cerere('GET', '/plata/factura/' . bin2hex(random_bytes(24)))['cod'];
}
$verifica('după ' . LinkPlataFactura::VIZITE_LA_15_MINUTE . ' de vizite în 15 minute (cu orice cheie), vizitatorul primește 429',
    in_array(429, $coduri, true) && $coduri[0] === 404 && end($coduri) === 429, implode(',', $coduri));

// ── G. Curățenia ─────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== G. Curățenia');
$puneLaLoc();
$verifica('rândurile testului șterse, setările puse la loc', (int) $unu('SELECT COUNT(*) FROM link_plata_facturi WHERE erp_link_id > :id', ['id' => $ID_TEST]) === 0
    && (int) $unu('SELECT COUNT(*) FROM bt_ipay_transactions WHERE id > :id', ['id' => $maxBt]) === 0);
$erori = is_file($fisierErori) ? (string) file_get_contents($fisierErori, false, null, $pozitieErori) : '';
$verifica('jurnalul PHP: niciun Warning, Notice sau Fatal nou', preg_match('/PHP (Warning|Notice|Fatal|Parse)/', $erori) !== 1, mb_substr($erori, 0, 1200));

$scrie('');
$scrie('Rezultat: ' . $trecute . ' trecute, ' . $esuate . ' eșuate. Raport: ' . $fisierRaport);
exit($esuate === 0 ? 0 : 1);
