<?php

declare(strict_types=1);

/**
 * FAN Courier fals al testelor (tools/dev/test-awb-ramburs.php): un router pentru `php -S` pe 127.0.0.1, care răspunde ca
 * API-ul FAN doar cât le trebuie AWB-urilor (FAN_API_BASE spre el) și notează fiecare cerere. Nicio cerere nu pleacă de aici.
 *
 *   FAN_FALS_DOSAR=<dosar> php -S 127.0.0.1:<port> tools/dev/lib/fan-fals.php
 *
 * În <dosar> (citite la fiecare cerere, deci testul schimbă comportamentul fără să repornească serverul):
 *  - `mod`: `normal` (implicit: fiecare AWB primește un număr nou) sau `cere-cod` (orice AWB pe alt serviciu decât
 *    „Standard” e refuzat cu „COD is required for this service”, ca FAN când serviciul ales cere ramburs);
 *  - `cereri.jsonl`: scris de aici, un rând pe cerere: metoda, calea și, la /intern-awb, payload-ul întreg;
 *  - `contor`: ultimul număr de AWB dat (scris de aici).
 *
 * Răspunsuri: POST/GET /login (un jeton inventat), POST /intern-awb (AWB-ul, ca FAN: data[0].awbNumber, sau eroarea
 * modului), GET /api/site/ping (pornirea), orice altceva 404. Datele de acces nu se verifică. Doar date de test.
 */

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$dosar = rtrim((string) getenv('FAN_FALS_DOSAR'), '/');
if ($dosar === '' || !is_dir($dosar)) {
    http_response_code(500);
    echo 'FAN_FALS_DOSAR lipsește';
    return true;
}
$metoda = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$cale = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$corp = json_decode((string) file_get_contents('php://input'), true);
$rand = ['metoda' => $metoda, 'cale' => $cale, 'la' => microtime(true)];
if ($cale === '/intern-awb') {
    $rand['payload'] = is_array($corp) ? $corp : null;
}
file_put_contents($dosar . '/cereri.jsonl', json_encode($rand, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');

if ($cale === '/api/site/ping') {
    echo json_encode(['ok' => true]);
    return true;
}
if ($cale === '/login') {
    echo json_encode(['status' => 'success', 'data' => ['token' => 'jeton-fan-fals-' . bin2hex(random_bytes(8))]]);
    return true;
}
if ($cale === '/intern-awb' && $metoda === 'POST') {
    $mod = is_file($dosar . '/mod') ? trim((string) file_get_contents($dosar . '/mod')) : 'normal';
    $serviciu = (string) ($corp['shipments'][0]['info']['service'] ?? '');
    if ($mod === 'cere-cod' && strtolower($serviciu) !== 'standard') {
        echo json_encode(['status' => 'success', 'data' => [['errors' => ['info.cod' => ['COD is required for this service']]]]]);
        return true;
    }
    $fisierContor = $dosar . '/contor';
    $contor = (is_file($fisierContor) ? (int) file_get_contents($fisierContor) : 0) + 1;
    file_put_contents($fisierContor, (string) $contor, LOCK_EX);
    echo json_encode(['status' => 'success', 'data' => [['awbNumber' => sprintf('7000%08d', $contor), 'errors' => null]]]);
    return true;
}
http_response_code(404);
echo json_encode(['status' => 'error', 'message' => 'necunoscut în FAN-ul fals']);
return true;
