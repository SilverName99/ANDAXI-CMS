<?php

declare(strict_types=1);

/**
 * Refuzurile de validare ale ERP-ului, spuse în română (decembrie 2026, App\Support\ErpMesajeValidare).
 *
 * O comandă Bioscem plătită cu cardul n-a intrat în ERP, iar Admin → Comenzi arăta „ERP a respins cererea (400).
 * firmaRegCom must be shorter than or equal to 40 characters”: cine lucra comenzile nu știa ce câmp să corecteze.
 * Acum mesajul spune „Reg. Comerțului (J): prea lung, cel mult 40 de caractere” și ce e de făcut (✏️, apoi 🔄).
 *
 *   php tools/dev/test-erp-mesaje.php
 *
 *  A. Traducerea, pe mesajele reale ale ERP-ului: fiecare formă de mai jos e copiată din răspunsul ERP-ului
 *     (ValidationPipe pe IngestComandaDto, class-validator 0.14, 16 dec 2026), cu traducerea așteptată; mesajele
 *     scrise de ERP în română trec neschimbate (și pe o linie a comenzii primesc „Produsul N: ”); o formă
 *     necunoscută pe un câmp cunoscut își ia eticheta; orice altceva rămâne cum a venit; repetările se strâng.
 *  B. ErpClient, cap la cap, pe ERP-ul fals (tools/dev/lib/erp-fals.php, modul `400`): refuzul comenzii în română,
 *     cu sfatul; același refuz la anulare, fără sfatul comenzii; un refuz cu un singur text (nu o listă) și eroarea
 *     500 rămân exact ca înainte (oracolul: formula de dinainte, copiată aici).
 *
 * Nu are nevoie de bază de date. Doar date de test.
 */

$radacina = dirname(__DIR__, 2);
require $radacina . '/bootstrap.php';

use App\Support\ErpClient;
use App\Support\ErpMesajeValidare;

$picate = 0;
$total = 0;
$verifica = static function (string $nume, bool $ok, string $detaliu = '') use (&$picate, &$total): void {
    $total++;
    if ($ok) {
        echo '  ✓ ' . $nume . "\n";
        return;
    }
    $picate++;
    echo '  ✗ ' . $nume . ($detaliu !== '' ? ' — ' . $detaliu : '') . "\n";
};
$egal = static function (string $nume, string $primit, string $asteptat) use ($verifica): void {
    $verifica($nume, $primit === $asteptat, 'primit ' . json_encode($primit, JSON_UNESCAPED_UNICODE) . ', așteptat '
        . json_encode($asteptat, JSON_UNESCAPED_UNICODE));
};

// ---------------------------------------------------------------------------------------------------------------------
echo "\nA. Traducerea mesajelor de validare ale ERP-ului\n";
$cazuri = [
    // Cazul de la Bioscem.
    'firmaRegCom must be shorter than or equal to 40 characters' => 'Reg. Comerțului (J): prea lung, cel mult 40 de caractere',
    // Formele adunate din răspunsul ERP-ului.
    'clientTelefon must be shorter than or equal to 40 characters' => 'Telefonul clientului: prea lung, cel mult 40 de caractere',
    'livrareTara must be shorter than or equal to 2 characters' => 'Țara de livrare: prea lung, cel mult 2 caractere',
    'livrareCodPostal must be shorter than or equal to 12 characters' => 'Codul poștal de livrare: prea lung, cel mult 12 caractere',
    'clientNume must be shorter than or equal to 190 characters' => 'Numele clientului: prea lung, cel mult 190 de caractere',
    'firmaDenumire must be shorter than or equal to 255 characters' => 'Denumirea firmei: prea lung, cel mult 255 de caractere',
    'dataComanda must be a string' => 'Data comenzii: trebuie să fie text',
    'esteFirma must be a boolean value' => 'Bifa „Persoană juridică”: trebuie să fie „da” sau „nu”',
    'total must not be less than 0' => 'Totalul comenzii: nu poate fi sub 0',
    'metodaPlata must be one of the following values: ramburs, card, op' => 'Metoda de plată: valoare necunoscută pentru ERP (acceptă: ramburs, card, op)',
    'sumaIncasata must be a number conforming to the specified constraints' => 'Suma încasată: trebuie să fie un număr',
    'linii.0.denumire must be longer than or equal to 1 characters' => 'Produsul 1, denumirea lipsește',
    'linii.0.pretUnitar must not be less than 0' => 'Produsul 1, prețul: nu poate fi sub 0',
    'linii.2.cotaTva must not be greater than 100' => 'Produsul 3, cota de TVA: nu poate fi peste 100',
    'linii.0.cadou must be a boolean value' => 'Produsul 1, bifa „cadou”: trebuie să fie „da” sau „nu”',
    'linii.0.parinteLinie must not be less than 1' => 'Produsul 1, legătura cu pachetul: nu poate fi sub 1',
    'linii.0.parinteLinie must be an integer number' => 'Produsul 1, legătura cu pachetul: trebuie să fie un număr întreg',
    'linii must be an array' => 'Produsele comenzii: lipsesc sau nu sunt o listă',
    'each value in nested property linii must be either object or array' => 'Produsele comenzii: lista nu e bună',
    // Mesajele scrise de ERP în română trec neschimbate; pe o linie primesc numărul produsului.
    'Numărul comenzii este obligatoriu' => 'Numărul comenzii este obligatoriu',
    'linii.0.SKU-ul liniei este obligatoriu' => 'Produsul 1: SKU-ul liniei este obligatoriu',
    'linii.1.Cantitatea trebuie să fie > 0' => 'Produsul 2: Cantitatea trebuie să fie > 0',
    'Cantitatea trebuie să fie > 0' => 'Cantitatea trebuie să fie > 0',
    // Alte forme ale class-validator, pe care ERP-ul le poate folosi.
    'clientEmail must be an email' => 'Emailul clientului: nu e o adresă de email',
    'clientNume should not be empty' => 'Numele clientului lipsește',
    'dataComanda must be a valid ISO 8601 date string' => 'Data comenzii: nu e o dată',
    'firmaCui must be longer than or equal to 2 characters' => 'CUI / Cod fiscal: prea scurt, cel puțin 2 caractere',
    'linii.0.cantitate must not be less than 0.0001' => 'Produsul 1, cantitatea: nu poate fi sub 0,0001',
    'discountCupon must not be less than 0' => 'Reducerea din cupon: nu poate fi sub 0',
    'property foo should not exist' => 'Câmpul „foo”: ERP-ul nu cunoaște câmpul',
    // Un câmp necunoscut cu o regulă cunoscută; un câmp cunoscut cu o regulă necunoscută; o formă cu totul nouă.
    'campNou must be a string' => 'Câmpul „campNou”: trebuie să fie text',
    'linii.0.altCamp must be a string' => 'Produsul 1, câmpul „altCamp”: trebuie să fie text',
    'firmaRegCom must match /^J/ regular expression' => 'Reg. Comerțului (J): must match /^J/ regular expression',
    'Something completely different' => 'Something completely different',
    '' => '',
];
foreach ($cazuri as $mesaj => $asteptat) {
    $egal('„' . $mesaj . '”', ErpMesajeValidare::traduce((string) $mesaj), $asteptat);
}
$egal('mai multe mesaje: despărțite prin „; ”, repetările strânse, golurile scoase',
    ErpMesajeValidare::traduceToate(['firmaRegCom must be shorter than or equal to 40 characters', '',
        'firmaRegCom must be shorter than or equal to 40 characters', 'total must not be less than 0']),
    'Reg. Comerțului (J): prea lung, cel mult 40 de caractere; Totalul comenzii: nu poate fi sub 0');
$egal('un element care nu e text e sărit', ErpMesajeValidare::traduceToate([['x'], 'total must not be less than 0']),
    'Totalul comenzii: nu poate fi sub 0');

// ---------------------------------------------------------------------------------------------------------------------
echo "\nB. ErpClient pe ERP-ul fals\n";
// Întâi portul, apoi dosarul: o ieșire de aici nu lasă în urmă un dosar gol.
$liber = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($liber === false) {
    fwrite(STDERR, "Nu găsesc un port liber: $errstr\n");
    exit(1);
}
$port = (int) substr((string) strrchr((string) stream_socket_get_name($liber, false), ':'), 1);
fclose($liber);
$dosar = sys_get_temp_dir() . '/erp-fals-mesaje-' . getmypid();
if (!is_dir($dosar) && !mkdir($dosar, 0700, true) && !is_dir($dosar)) {
    fwrite(STDERR, "Nu pot face dosarul ERP-ului fals.\n");
    exit(1);
}
$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, $radacina . '/tools/dev/lib/erp-fals.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dosar . '/server.log', 'a'], 2 => ['file', $dosar . '/server.log', 'a']],
    $tevi,
    $radacina,
    ['ERP_FALS_DOSAR' => $dosar, 'PATH' => (string) getenv('PATH')],
);
$opreste = static function () use (&$server, $dosar): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    foreach (glob($dosar . '/*') ?: [] as $fisier) {
        if (str_starts_with($fisier, $dosar . '/')) {
            unlink($fisier);
        }
    }
    if (is_dir($dosar)) {
        rmdir($dosar);
    }
};
for ($i = 0; $i < 50; $i++) {
    $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
    if ($c !== false) {
        fclose($c);
        break;
    }
    usleep(100000);
}

$client = new ErpClient('http://127.0.0.1:' . $port, 'cheie-erp-fals', 5);
$eroare = static function (callable $f): string {
    try {
        $f();
        return '(fără eroare)';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
};
// Formula de dinainte (errorMessage până în decembrie 2026), pentru refuzurile care nu sunt o listă.
$oracol = static function (int $status, mixed $decoded, string $raw): string {
    $detail = '';
    if (is_array($decoded)) {
        $message = $decoded['message'] ?? null;
        if (is_array($message)) {
            $detail = implode(' ', array_map('strval', $message));
        } elseif (is_string($message)) {
            $detail = $message;
        }
    }
    if ($detail === '') {
        $detail = trim(mb_substr($raw, 0, 300));
    }
    return match (true) {
        $status === 401 => 'ERP: cheie de integrare invalidă sau integrarea e dezactivată în ERP. ' . $detail,
        $status === 404 => 'ERP: adresa configurată nu răspunde la această rută (verifică URL-ul). ' . $detail,
        $status >= 500 => 'ERP: eroare pe server (' . $status . '). ' . $detail,
        default => 'ERP a respins cererea (' . $status . '). ' . $detail,
    };
};

try {
    file_put_contents($dosar . '/mod', '400');
    $corpBioscem = json_encode(['message' => ['firmaRegCom must be shorter than or equal to 40 characters'],
        'error' => 'Bad Request', 'statusCode' => 400]);
    file_put_contents($dosar . '/corp-400.json', (string) $corpBioscem);
    $m = $eroare(static fn () => $client->pushOrder(['numarSite' => '1001']));
    $egal('comanda refuzată: în română, cu câmpul și cu ce e de făcut', $m,
        'ERP a respins cererea (400). Reg. Comerțului (J): prea lung, cel mult 40 de caractere. '
        . 'Corectează datele în comandă (✏️) și apasă 🔄.');
    $verifica('martor: formula de dinainte dădea textul în engleză',
        str_contains($oracol(400, json_decode((string) $corpBioscem, true), (string) $corpBioscem), 'firmaRegCom must be shorter'));

    file_put_contents($dosar . '/corp-400.json', (string) json_encode(['message' => [
        'clientTelefon must be shorter than or equal to 40 characters', 'linii.0.SKU-ul liniei este obligatoriu',
    ], 'error' => 'Bad Request', 'statusCode' => 400], JSON_UNESCAPED_UNICODE));
    $egal('mai multe câmpuri deodată', $eroare(static fn () => $client->pushOrder(['numarSite' => '1001'])),
        'ERP a respins cererea (400). Telefonul clientului: prea lung, cel mult 40 de caractere; '
        . 'Produsul 1: SKU-ul liniei este obligatoriu. Corectează datele în comandă (✏️) și apasă 🔄.');
    $egal('la anulare: tradus, fără sfatul comenzii', $eroare(static fn () => $client->cancelOrder('1001', 'x')),
        'ERP a respins cererea (400). Telefonul clientului: prea lung, cel mult 40 de caractere; '
        . 'Produsul 1: SKU-ul liniei este obligatoriu');

    file_put_contents($dosar . '/corp-400.json', (string) json_encode(['message' => ['Pe AWB pleacă cel puțin un colet.'],
        'error' => 'Bad Request', 'statusCode' => 400], JSON_UNESCAPED_UNICODE));
    $egal('un mesaj în română cu punct la sfârșit: sfatul fără „..”',
        $eroare(static fn () => $client->pushOrder(['numarSite' => '1001'])),
        'ERP a respins cererea (400). Pe AWB pleacă cel puțin un colet. Corectează datele în comandă (✏️) și apasă 🔄.');

    $corpText = (string) json_encode(['message' => 'Comanda e deja facturată.', 'error' => 'Bad Request', 'statusCode' => 400],
        JSON_UNESCAPED_UNICODE);
    file_put_contents($dosar . '/corp-400.json', $corpText);
    $egal('un refuz cu un singur text: exact ca înainte', $eroare(static fn () => $client->pushOrder(['numarSite' => '1001'])),
        $oracol(400, json_decode($corpText, true), $corpText));

    file_put_contents($dosar . '/corp-400.json', 'nu e json');
    $egal('un refuz fără JSON: exact ca înainte', $eroare(static fn () => $client->pushOrder(['numarSite' => '1001'])),
        $oracol(400, null, 'nu e json'));

    file_put_contents($dosar . '/mod', '500');
    $corp500 = (string) json_encode(['error' => 'Eroare de test a ERP-ului fals.']);
    $egal('eroarea 500: exact ca înainte', $eroare(static fn () => $client->pushOrder(['numarSite' => '1001'])),
        $oracol(500, json_decode($corp500, true), $corp500));

    file_put_contents($dosar . '/mod', 'normal');
    $raspuns = $client->pushOrder(['numarSite' => '1001']);
    $egal('ERP-ul fals în modul normal primește comanda', (string) ($raspuns['comandaId'] ?? ''), 'FALS-1001');
} finally {
    $opreste();
}

echo "\n" . ($picate === 0
    ? "TOTUL E ÎN REGULĂ — $total verificări: refuzurile ERP-ului se citesc în română."
    : "$picate din $total verificări au picat (vezi ✗ mai sus).") . "\n";
exit($picate === 0 ? 0 : 1);
