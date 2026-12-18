<?php

declare(strict_types=1);

/**
 * Comanda facturată în ERP, corectată aici (decembrie 2026; docs/PLUGINURI.md, „Comanda corectată după facturare”).
 *
 * La ramburs se întâmplă ca, după ce ERP-ul a emis factura, clientul să primească o reducere, să mai ceară un produs ori să
 * se schimbe transportul. Omul deblochează comanda („🔓 Deblochează pentru corecție”) și o corectează aici. Până acum
 * schimbarea nu pleca în ERP (sau ERP-ul o refuza), iar comanda din „Comenzi site” rămânea cu produsele și totalul vechi.
 * Acum pleacă, ERP-ul își pune la zi comanda doar ca informație, iar factura de acolo se corectează separat, din Facturare.
 *
 *   tools/dev/php.sh tools/dev/test-erp-dupa-facturare.php
 *
 * Pe baza de test cu datele demo (comenzile 1027 — ramburs, procesată, cu AWB —, 1026 și 1030 — procesate, fără AWB), cu ERP-ul
 * fals (tools/dev/lib/erp-fals.php) pe un port liber; adminul e chemat în proces (AdminController).
 *
 * A. Produsele (orderItemsSave), pe comanda deblocată: pleacă în ERP (cantitatea nouă, totalul nou); ERP-ul care și-a pus
 *    comanda la zi după facturare: fără eroare, mesajul spune că factura (cu numărul ei) NU se schimbă singură, „corecteaz-o
 *    din Facturare”; fără notă în plus; avertismentul AWB-ului (alt AWB, rambursul nou); comanda „trimisă”, fără probleme.
 * B. Reducerea comercială (orderDiscountSave): pleacă în ERP; nota spune același lucru; avertismentul AWB-ului.
 * C. Transportul (orderShippingSave), pe comanda procesată: pleacă în ERP (înainte nu pleca); nota; avertismentul AWB-ului.
 * D. Un ERP vechi, care refuză schimbarea (`motivRespins`): eroarea cu motivul lui, iar nota site-ului spune de factură.
 * E. ERP căzut (500): eroarea, comanda „eșuată” (se reia singură), nota.
 * F. Vestea „comanda_modificata” din ERP (handleErpEvent): liniile rescrise aici, nicio cerere înapoi spre ERP, starea
 *    sincronizării neatinsă.
 * G. Comanda procesată pe care ERP-ul n-a primit-o niciodată (de dinainte de legare): transportul și produsele nu pleacă
 *    (ar intra în ERP ca o comandă nouă), fără notă.
 * H. Nota „n-are încă AWB” din răspunsul „aprobata”: rămâne la comanda cu livrare fără AWB, nu apare la ridicarea de la sediu.
 *    H2: comanda neprocesată aici, pe care ERP-ul spune că a pus-o la zi după facturare: nota de factură se arată și la
 *    reducere; fără răspunsul acela, nicio notă (ca înainte).
 * I. Curățenia: toată baza pusă la loc (CHECKSUM TABLE), ERP-ul fals oprit.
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
use App\Support\Database;
use App\Support\ErpSync;

// Ieșirea merge pe STDOUT cu fwrite, nu cu echo: controllerele chemate în proces trimit antete (header()), iar după un echo
// PHP le-ar socoti trimise deja.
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
if (!$db instanceof PDO || (int) $db->query("SELECT COUNT(*) FROM orders WHERE order_number IN ('1026', '1027', '1030')")->fetchColumn() !== 3) {
    $scrie("EROARE: baza de test nu are comenzile demo 1026, 1027 și 1030; rulează întâi tools/dev/instaleaza.sh\n");
    exit(1);
}
ErpSync::ensureSchema($db);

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

// ── ERP-ul fals ───────────────────────────────────────────────────────────────────────────────────────────────────────
$liber = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($liber === false) {
    $scrie("Nu găsesc un port liber: $errstr\n");
    exit(1);
}
$portErp = (int) substr((string) strrchr((string) stream_socket_get_name($liber, false), ':'), 1);
fclose($liber);
$dosarErp = sys_get_temp_dir() . '/erp-fals-dupa-facturare-' . getmypid();
if (!is_dir($dosarErp) && !mkdir($dosarErp, 0700, true) && !is_dir($dosarErp)) {
    $scrie("Nu pot face dosarul ERP-ului fals.\n");
    exit(1);
}
file_put_contents($dosarErp . '/cereri.jsonl', '');
file_put_contents($dosarErp . '/mod', 'normal');
$serverErp = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $portErp, $radacina . '/tools/dev/lib/erp-fals.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dosarErp . '/server.log', 'a'], 2 => ['file', $dosarErp . '/server.log', 'a']],
    $tevi,
    $radacina,
    ['ERP_FALS_DOSAR' => $dosarErp, 'PATH' => (string) getenv('PATH')],
);
$pusLaLoc = false;
$puneLaLoc = static function () use (&$pusLaLoc, &$serverErp, $dosarErp, $db, $tabeleBaza, $instantaneu): void {
    if ($pusLaLoc) {
        return;
    }
    $pusLaLoc = true;
    if (is_resource($serverErp)) {
        proc_terminate($serverErp);
        proc_close($serverErp);
    }
    foreach (glob($dosarErp . '/*') ?: [] as $fisier) {
        if (str_starts_with($fisier, $dosarErp . '/')) {
            unlink($fisier);
        }
    }
    if (is_dir($dosarErp)) {
        rmdir($dosarErp);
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
    $c = @fsockopen('127.0.0.1', $portErp, $errno, $errstr, 0.1);
    if ($c !== false) {
        fclose($c);
        $pornit = true;
        break;
    }
    usleep(100000);
}
$verifica('ERP-ul fals pornește', $pornit);
if (!$pornit) {
    exit(1);
}

$setare = static function (string $cheie, string $valoare) use ($db): void {
    $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
        ->execute(['k' => $cheie, 'v' => $valoare]);
};
$setare('erp_enabled', '1');
$setare('erp_url', 'http://127.0.0.1:' . $portErp);
$setare('erp_api_key', 'cheie-erp-fals');
$setare('erp_timeout', '5');

$raspunsErp = static function (?array $peste, string $mod = 'normal') use ($dosarErp): void {
    file_put_contents($dosarErp . '/mod', $mod);
    if ($peste === null) {
        @unlink($dosarErp . '/raspuns-ingest.json');
        return;
    }
    file_put_contents($dosarErp . '/raspuns-ingest.json', (string) json_encode($peste, JSON_UNESCAPED_UNICODE));
};
$cereriIngest = static function (string $numar) use ($dosarErp): array {
    $out = [];
    foreach (file($dosarErp . '/cereri.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linie) {
        $r = json_decode($linie, true);
        if (is_array($r) && ($r['cale'] ?? '') === '/api/comenzi-site/ingest' && ($r['numar'] ?? '') === $numar) {
            $out[] = $r;
        }
    }
    return $out;
};
$toateCererile = static function () use ($dosarErp): int {
    return count(file($dosarErp . '/cereri.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
};
$comanda = static function (string $numar) use ($db): array {
    $stmt = $db->prepare('SELECT * FROM orders WHERE order_number = :n AND deleted_at IS NULL');
    $stmt->execute(['n' => $numar]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : [];
};
$FACTURA = 'TDF-2026-000123';
$raspunsDupaFacturare = [
    'duplicat' => true,
    'actualizat' => true,
    'status' => 'aprobata',
    'actualizatDupaFacturare' => true,
    'facturaNumar' => $FACTURA,
    'probleme' => [],
    'clientAgresiv' => false,
];

// Comanda 1027: ramburs, procesată, cu AWB, facturată în ERP și deblocată pentru corecție.
$c1027 = $comanda('1027');
$id1027 = (int) $c1027['id'];
$awb1027 = trim((string) $c1027['fan_awb']);
$db->prepare("UPDATE orders SET status = 'processing', erp_status = 'sent', erp_order_id = 'FALS-1027', erp_factura_numar = :f,
    erp_problems = NULL, edit_unlocked_at = NOW(), edit_unlock_reason = 'Clientul a cerut încă un ceai', edit_unlocked_by = NULL
    WHERE id = :id")->execute(['f' => $FACTURA, 'id' => $id1027]);
$idProdus = (int) $db->query('SELECT product_id FROM order_items WHERE order_id = ' . $id1027 . ' ORDER BY id LIMIT 1')->fetchColumn();
$skuProdus = (string) $db->query('SELECT sku FROM products WHERE id = ' . $idProdus)->fetchColumn();

// Adminul, în proces.
$idAdmin = (int) $db->query('SELECT id FROM admins ORDER BY id LIMIT 1')->fetchColumn();
$_SESSION['admin_id'] = $idAdmin;
$_SESSION['admin_last_seen'] = time();
$_SESSION['admin_roles'] = ['general'];
$_SESSION['admin_role'] = 'general';
$admin = new AdminController();
$cheama = static function (string $metoda, string $cale, array $post, int $id) use ($admin): array {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = $cale;
    $_POST = $post;
    ob_start();
    $admin->{$metoda}(['id' => (string) $id]);
    $corp = (string) ob_get_clean();
    $_POST = [];
    $json = json_decode($corp, true);
    return is_array($json) ? $json : ['ok' => false, 'error' => 'răspuns care nu e JSON: ' . mb_substr($corp, 0, 300)];
};
$produse = static fn (int $cantitate): array => ['product_id' => [(string) $idProdus], 'quantity' => [(string) $cantitate]];

try {
    // ── A. Produsele ──────────────────────────────────────────────────────────────────────────────────────────────────
    $scrie("\nA. Produsele, pe comanda facturată în ERP și deblocată\n");
    $raspunsErp($raspunsDupaFacturare);
    $r = $cheama('orderItemsSave', '/admin/orders/' . $id1027 . '/items', $produse(3), $id1027);
    $verifica('salvarea merge', ($r['ok'] ?? false) === true, (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    $cereri = $cereriIngest('1027');
    $ultima = $cereri[count($cereri) - 1] ?? [];
    $verifica('schimbarea pleacă în ERP: cantitatea 3, totalul nou', count($cereri) === 1
        && (float) ($ultima['linii'][$skuProdus] ?? 0) === 3.0 && abs((float) ($ultima['total'] ?? 0) - (float) ($r['total'] ?? -1)) < 0.005,
        (string) json_encode($cereri, JSON_UNESCAPED_UNICODE));
    $erp = (array) ($r['erp_sync'] ?? []);
    $verifica('ERP-ul a pus comanda la zi: fără eroare', ($erp['ok'] ?? false) === true && ($erp['dupa_facturare'] ?? false) === true,
        (string) json_encode($erp, JSON_UNESCAPED_UNICODE));
    $verifica('mesajul: comanda din ERP actualizată, factura ' . $FACTURA . ' NU se schimbă singură, „corecteaz-o din Facturare”',
        str_contains((string) ($erp['message'] ?? ''), 'Comanda din ERP a fost actualizată')
        && str_contains((string) ($erp['message'] ?? ''), $FACTURA)
        && str_contains((string) ($erp['message'] ?? ''), 'corecteaz-o din Facturare'), (string) ($erp['message'] ?? ''));
    $verifica('fără notă în plus (ERP-ul a spus deja)', ($r['erp_note'] ?? null) === '', (string) ($r['erp_note'] ?? ''));
    $avertismente = implode(' ', array_map('strval', (array) ($r['warnings'] ?? [])));
    $verifica('avertismentul AWB-ului rămâne (alt AWB, rambursul nou)', $awb1027 !== '' && str_contains($avertismente, $awb1027)
        && str_contains($avertismente, 'Emite alt AWB'), $avertismente);
    $dupa = $comanda('1027');
    $verifica('comanda e „trimisă” în ERP, fără probleme (are AWB)', $dupa['erp_status'] === 'sent' && $dupa['erp_problems'] === null,
        $dupa['erp_status'] . ' / ' . (string) $dupa['erp_problems']);

    // ── B. Reducerea comercială ───────────────────────────────────────────────────────────────────────────────────────
    $scrie("\nB. Reducerea comercială\n");
    $r = $cheama('orderDiscountSave', '/admin/orders/' . $id1027 . '/discount', ['mode' => 'suma', 'value' => '5', 'reason' => 'Reducere promisă'], $id1027);
    $verifica('salvarea merge', ($r['ok'] ?? false) === true, (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    $cereri = $cereriIngest('1027');
    $ultima = $cereri[count($cereri) - 1] ?? [];
    $verifica('reducerea pleacă în ERP (5 lei)', count($cereri) === 2 && (float) ($ultima['discountManual'] ?? 0) === 5.0,
        (string) json_encode($ultima, JSON_UNESCAPED_UNICODE));
    $verifica('fără eroare de la ERP', (($r['erp_sync'] ?? [])['ok'] ?? false) === true);
    $verifica('nota: factura ' . $FACTURA . ' NU se schimbă singură', str_contains((string) ($r['erp_note'] ?? ''), $FACTURA)
        && str_contains((string) ($r['erp_note'] ?? ''), 'corecteaz-o din Facturare'), (string) ($r['erp_note'] ?? ''));
    $avertismente = implode(' ', array_map('strval', (array) ($r['warnings'] ?? [])));
    $verifica('avertismentul AWB-ului (totalul s-a schimbat)', str_contains($avertismente, $awb1027), $avertismente);
    $r0 = $cheama('orderDiscountSave', '/admin/orders/' . $id1027 . '/discount', ['mode' => 'suma', 'value' => '5', 'reason' => 'Reducere promisă'], $id1027);
    $verifica('aceeași reducere din nou: niciun avertisment de AWB (totalul nu s-a schimbat)', ($r0['ok'] ?? false) === true
        && ($r0['warnings'] ?? null) === [], (string) json_encode($r0['warnings'] ?? null, JSON_UNESCAPED_UNICODE));

    // ── C. Transportul ────────────────────────────────────────────────────────────────────────────────────────────────
    $scrie("\nC. Transportul, pe comanda procesată\n");
    $inainteC = count($cereriIngest('1027'));
    $r = $cheama('orderShippingSave', '/admin/orders/' . $id1027 . '/shipping', ['value' => '0'], $id1027);
    $verifica('salvarea merge', ($r['ok'] ?? false) === true, (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    $cereri = $cereriIngest('1027');
    $ultima = $cereri[count($cereri) - 1] ?? [];
    $verifica('transportul pleacă în ERP (înainte nu pleca pe comanda procesată)', count($cereri) === $inainteC + 1
        && (float) ($ultima['transport'] ?? -1) === 0.0, (string) json_encode($ultima, JSON_UNESCAPED_UNICODE));
    $verifica('fără eroare de la ERP', (($r['erp_sync'] ?? [])['ok'] ?? false) === true);
    $verifica('nota: factura NU se schimbă singură', str_contains((string) ($r['erp_note'] ?? ''), 'corecteaz-o din Facturare'),
        (string) ($r['erp_note'] ?? ''));
    $avertismente = implode(' ', array_map('strval', (array) ($r['warnings'] ?? [])));
    $verifica('avertismentul AWB-ului rămâne', str_contains($avertismente, $awb1027), $avertismente);

    // ── D. ERP vechi ──────────────────────────────────────────────────────────────────────────────────────────────────
    $scrie("\nD. Un ERP vechi, care refuză schimbarea comenzii facturate\n");
    $motiv = 'Comanda e deja facturată în ERP (factura ' . $FACTURA . '); modificarea NU a fost aplicată.';
    $raspunsErp(['duplicat' => true, 'actualizat' => false, 'status' => 'aprobata', 'motivRespins' => $motiv, 'probleme' => [],
        'clientAgresiv' => false]);
    $r = $cheama('orderItemsSave', '/admin/orders/' . $id1027 . '/items', $produse(2), $id1027);
    $verifica('produsele se salvează pe site', ($r['ok'] ?? false) === true);
    $verifica('eroarea ERP-ului: motivul lui', (($r['erp_sync'] ?? [])['ok'] ?? true) === false
        && (string) (($r['erp_sync'] ?? [])['message'] ?? '') === $motiv, (string) json_encode($r['erp_sync'] ?? null, JSON_UNESCAPED_UNICODE));
    $verifica('nota site-ului: factura se corectează din Facturare', ($r['erp_note'] ?? '') === AdminController::NOTA_FACTURA_ERP,
        (string) ($r['erp_note'] ?? ''));
    $r = $cheama('orderDiscountSave', '/admin/orders/' . $id1027 . '/discount', ['mode' => 'suma', 'value' => '0', 'reason' => ''], $id1027);
    $verifica('reducerea: aceeași notă', ($r['erp_note'] ?? '') === AdminController::NOTA_FACTURA_ERP, (string) ($r['erp_note'] ?? ''));

    // ── E. ERP căzut ──────────────────────────────────────────────────────────────────────────────────────────────────
    $scrie("\nE. ERP căzut\n");
    $raspunsErp(null, '500');
    $r = $cheama('orderItemsSave', '/admin/orders/' . $id1027 . '/items', $produse(4), $id1027);
    $verifica('produsele se salvează pe site', ($r['ok'] ?? false) === true);
    $verifica('eroarea ERP-ului', (($r['erp_sync'] ?? [])['ok'] ?? true) === false);
    $verifica('nota: factura se corectează din Facturare', ($r['erp_note'] ?? '') === AdminController::NOTA_FACTURA_ERP);
    $verifica('comanda e „eșuată”: se reia singură', $comanda('1027')['erp_status'] === ErpSync::STATUS_FAILED,
        (string) $comanda('1027')['erp_status']);
    $raspunsErp($raspunsDupaFacturare);
    $rezultat = ErpSync::push($db, $id1027, true);
    $verifica('reluarea ajunge: comanda pusă la zi în ERP, „trimisă”', ($rezultat['ok'] ?? false) === true
        && ($rezultat['dupa_facturare'] ?? false) === true && $comanda('1027')['erp_status'] === ErpSync::STATUS_SENT,
        (string) json_encode($rezultat, JSON_UNESCAPED_UNICODE));

    // ── F. Vestea din ERP nu se întoarce ──────────────────────────────────────────────────────────────────────────────
    $scrie("\nF. Vestea „comanda_modificata” din ERP nu pleacă înapoi\n");
    $cereriInainte = $toateCererile();
    $stareInainte = $comanda('1027')['erp_status'];
    $r = $admin->handleErpEvent([
        'eveniment' => 'comanda_modificata',
        'numarSite' => '1027',
        'motiv' => 'Modificat din ERP: cantitate.',
        'total' => '75.00',
        'transport' => '15.00',
        'linii' => [[
            'sku' => $skuProdus, 'denumire' => 'Produs din ERP', 'cantitate' => '4', 'pretUnitar' => '12.3967',
            'pretUnitarCuTva' => '15.00', 'valoareCuTva' => '60.00', 'cotaTva' => '21', 'reducere' => '0',
            'pretUnitarCuTvaInitial' => null,
        ]],
    ]);
    $verifica('vestea se aplică pe site', ($r['ok'] ?? false) === true, (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    $cant = (int) $db->query('SELECT quantity FROM order_items WHERE order_id = ' . $id1027 . ' ORDER BY id LIMIT 1')->fetchColumn();
    $verifica('liniile de pe site sunt cele din ERP (4 bucăți, total 75)', $cant === 4 && abs((float) $comanda('1027')['total'] - 75.0) < 0.005);
    $verifica('nicio cerere spre ERP după vestea lui', $toateCererile() === $cereriInainte, ($toateCererile() - $cereriInainte) . ' cereri');
    $verifica('starea sincronizării neatinsă', $comanda('1027')['erp_status'] === $stareInainte);

    // ── G. Comanda procesată pe care ERP-ul n-a văzut-o ───────────────────────────────────────────────────────────────
    $scrie("\nG. Comanda procesată pe care ERP-ul n-a primit-o niciodată nu pleacă acum\n");
    $c1026 = $comanda('1026');
    $id1026 = (int) $c1026['id'];
    $db->prepare("UPDATE orders SET status = 'completed', erp_status = 'pending', erp_order_id = NULL, erp_synced_at = NULL,
        edit_unlocked_at = NOW(), edit_unlock_reason = 'Corectură veche' WHERE id = :id")->execute(['id' => $id1026]);
    $r = $cheama('orderShippingSave', '/admin/orders/' . $id1026 . '/shipping', ['value' => '12'], $id1026);
    $verifica('transportul se salvează pe site', ($r['ok'] ?? false) === true, (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    $verifica('nu pleacă în ERP (ar intra acolo ca o comandă nouă), fără notă', $cereriIngest('1026') === []
        && ($r['erp_sync'] ?? null) === null && ($r['erp_note'] ?? null) === '', (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    $pid1026 = (int) $db->query('SELECT product_id FROM order_items WHERE order_id = ' . $id1026 . ' ORDER BY id LIMIT 1')->fetchColumn();
    $r = $cheama('orderItemsSave', '/admin/orders/' . $id1026 . '/items', ['product_id' => [(string) $pid1026], 'quantity' => ['1']], $id1026);
    $verifica('produsele: la fel, nimic spre ERP', ($r['ok'] ?? false) === true && $cereriIngest('1026') === []
        && ($r['erp_sync'] ?? null) === null && ($r['erp_note'] ?? null) === '', (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    $verifica('starea ERP a comenzii rămâne „în așteptare”', $comanda('1026')['erp_status'] === 'pending');

    // ── H. Nota „n-are încă AWB” ──────────────────────────────────────────────────────────────────────────────────────
    $scrie("\nH. Nota „n-are încă AWB” din răspunsul „aprobata”\n");
    $c1030 = $comanda('1030');
    $id1030 = (int) $c1030['id'];
    $db->prepare("UPDATE orders SET status = 'processing', fan_awb = NULL, erp_status = 'sent', erp_order_id = 'FALS-1030',
        erp_factura_numar = :f, erp_problems = NULL, pickup_in_person = 0 WHERE id = :id")->execute(['f' => $FACTURA, 'id' => $id1030]);
    $rezultat = ErpSync::push($db, $id1030, true);
    $verifica('livrare fără AWB: nota rămâne (aprobarea poate să nu fi generat AWB-ul)', ($rezultat['ok'] ?? false) === true
        && str_contains((string) $comanda('1030')['erp_problems'], 'n-are încă AWB'), (string) $comanda('1030')['erp_problems']);
    $db->prepare('UPDATE orders SET pickup_in_person = 1, erp_problems = NULL WHERE id = :id')->execute(['id' => $id1030]);
    $rezultat = ErpSync::push($db, $id1030, true);
    $verifica('ridicare de la sediu: fără nota de AWB', ($rezultat['ok'] ?? false) === true
        && !str_contains((string) $comanda('1030')['erp_problems'], 'AWB'), (string) $comanda('1030')['erp_problems']);
    $verifica('și tot mesajul despre factură', str_contains((string) ($rezultat['message'] ?? ''), 'corecteaz-o din Facturare'),
        (string) ($rezultat['message'] ?? ''));

    // ── H2. Comanda neprocesată aici, facturată în ERP ────────────────────────────────────────────────────────────────
    $scrie("\nH2. Comanda neprocesată aici, dar facturată în ERP (aprobarea n-a ajuns aici)\n");
    $db->prepare("UPDATE orders SET status = 'pending', pickup_in_person = 0, edit_unlocked_at = NULL WHERE id = :id")
        ->execute(['id' => $id1030]);
    $raspunsErp($raspunsDupaFacturare);
    $r = $cheama('orderDiscountSave', '/admin/orders/' . $id1030 . '/discount', ['mode' => 'suma', 'value' => '3', 'reason' => 'Test'], $id1030);
    $verifica('reducerea: ERP-ul spune că a pus-o la zi după facturare, iar nota o arată (cu factura)', ($r['ok'] ?? false) === true
        && str_contains((string) ($r['erp_note'] ?? ''), $FACTURA) && str_contains((string) ($r['erp_note'] ?? ''), 'corecteaz-o din Facturare'),
        (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    $raspunsErp(null);
    $r = $cheama('orderDiscountSave', '/admin/orders/' . $id1030 . '/discount', ['mode' => 'suma', 'value' => '0', 'reason' => ''], $id1030);
    $verifica('comanda în lucru și în ERP: fără notă despre factură, ca înainte', ($r['ok'] ?? false) === true
        && ($r['erp_note'] ?? null) === '' && (($r['erp_sync'] ?? [])['ok'] ?? false) === true, (string) json_encode($r, JSON_UNESCAPED_UNICODE));
} finally {
    // ── I. Curățenia ──────────────────────────────────────────────────────────────────────────────────────────────────
    $scrie("\nI. Curățenia\n");
    $puneLaLoc();
}
$verifica('baza pusă la loc: CHECKSUM TABLE identic pe fiecare tabel', $sumeBaza() === $sumeInainte,
    implode(', ', array_keys(array_diff_assoc($sumeBaza(), $sumeInainte))));
$verifica('ERP-ul fals oprit, dosarul lui șters', !is_dir($dosarErp));

$scrie("\n" . ($picate === 0
    ? "TOTUL E ÎN REGULĂ — $trecute verificări: comanda facturată, corectată aici, ajunge în ERP fără ca factura să se schimbe."
    : "$picate din " . ($trecute + $picate) . " verificări au picat (vezi ✗ mai sus).") . "\n");
exit($picate === 0 ? 0 : 1);
