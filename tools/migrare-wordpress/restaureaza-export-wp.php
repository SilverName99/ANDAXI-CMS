<?php

declare(strict_types=1);

/**
 * Restaurarea exportului unui site WordPress de pe găzduirea veche într-o OGLINDĂ pe găzduirea noastră (pista M; docs/DEPLOY.md,
 * „Mutarea de pe altă găzduire”; App\Support\ImportWordPress\Oglinda): baza oglinzii primește tabelele exportate (citite strict),
 * dosarul oglinzii (fișierele WordPress aduse cu rsync din `fisiere.lista`) primește un wp-config.php sintetic, iar
 * mailpoet-export.json ajunge în privat/ al site-ului. După ea, captura și importul rulează neschimbate cu `--wp=<oglinda>`.
 *
 *   php tools/migrare-wordpress/restaureaza-export-wp.php --export=<dosar> --sha-manifest=<sha256> --oglinda=<dosar> --baza=<nume> --utilizator=<u>
 *       [--gazda=localhost] [--privat=<dosar>] [--anonimizeaza] [--fara-fisiere] [--curata-oglinda] --plan|--aplica
 *
 * Parola bazei oglinzii se cere pe ecran (nu se vede când o scrii); la o reluare se ia din wp-config.php-ul oglinzii. `--plan`
 * verifică lanțul (manifestul, fiecare bucată, fiecare rând SQL, fișierele) fără să scrie nimic. `--anonimizeaza` (repetiția pe
 * copia de verificare, decizia 5) înlocuiește după verificare emailurile, numele, telefoanele, adresele, IP-urile, jetoanele și
 * hash-urile, la fel în toate tabelele. `--curata-oglinda` (după un export nou în aceeași oglindă) șterge fișierele oglinzii care nu
 * mai sunt în export; fără ea, un fișier în plus e NU. Ieșirea are doar numere și nume de tabele.
 *
 * Coduri de ieșire: 0 gata (sau planul fără NU), 1 NU, 2 folosire greșită.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 2) . '/bootstrap.php';
// Restaurarea trimite DDL (CREATE/DROP TABLE) doar în baza oglinzii, nu în a site-ului: stă cu uneltele mutării, în afara codului de pe
// site-uri pe care îl păzește tools/dev/verifica-migrari.php (docs/MIGRARI.md, „Verificarea fișierelor de migrare”), ca încărcarea copiei.
require_once __DIR__ . '/oglinda/CititorSql.php';
require_once __DIR__ . '/oglinda/Restaurare.php';
require_once __DIR__ . '/oglinda/Anonimizare.php';

use App\Support\ImportWordPress\EroareImport;
use App\Support\ImportWordPress\Oglinda\Anonimizare;
use App\Support\ImportWordPress\Oglinda\Restaurare;
use App\Support\Paths;

$o = ['export' => null, 'sha-manifest' => null, 'oglinda' => null, 'baza' => null, 'utilizator' => null, 'gazda' => 'localhost', 'privat' => null,
    'anonimizeaza' => false, 'fara-fisiere' => false, 'curata-oglinda' => false, 'plan' => false, 'aplica' => false];
$folosire = "Folosire: php tools/migrare-wordpress/restaureaza-export-wp.php --export=<dosar> --sha-manifest=<sha256> --oglinda=<dosar> --baza=<nume> "
    . "--utilizator=<u> [--gazda=…] [--privat=<dosar>] [--anonimizeaza] [--fara-fisiere] --plan|--aplica\n";
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--(export|sha-manifest|oglinda|baza|utilizator|gazda|privat)=(.+)$/', $a, $m) === 1) {
        $o[$m[1]] = $m[2];
    } elseif (in_array($a, ['--anonimizeaza', '--fara-fisiere', '--curata-oglinda', '--plan', '--aplica'], true)) {
        $o[substr($a, 2)] = true;
    } else {
        fwrite(STDERR, 'Argument necunoscut: ' . $a . "\n" . $folosire);
        exit(2);
    }
}
foreach (['export', 'sha-manifest', 'oglinda', 'baza', 'utilizator'] as $k) {
    if ($o[$k] === null) {
        fwrite(STDERR, $folosire);
        exit(2);
    }
}
if ($o['plan'] === $o['aplica']) {
    fwrite(STDERR, "--plan sau --aplica\n" . $folosire);
    exit(2);
}
$scrie = static function (string $fel, string $text): void {
    echo mb_str_pad($fel, 9) . $text, "\n";
};
umask(077);

/** O cale e sub un docroot (un dosar cu nume de docroot pe drum, sau public/ al codului)? */
$subDocroot = static function (string $cale): bool {
    foreach (explode('/', trim($cale, '/')) as $parte) {
        if (preg_match('/^(public_html(\..*)?|www|htdocs|httpdocs|html|wwwroot|public)$/i', $parte) === 1) {
            return true;
        }
    }
    return false;
};

try {
    $export = realpath((string) $o['export']);
    if ($export === false || !is_dir($export)) {
        throw new EroareImport('--export=' . $o['export'] . ' nu e un dosar');
    }
    $oglinda = rtrim((string) $o['oglinda'], '/');
    if (!str_starts_with($oglinda, '/') || str_contains($oglinda, '/..') || $subDocroot($oglinda) || $subDocroot($export)) {
        throw new EroareImport('oglinda și exportul stau în afara oricărui docroot (de exemplu ~/domains/<domeniu>/site/oglinda-wp): codul WordPress din '
            . 'oglindă nu trebuie să poată rula niciodată');
    }
    $privat = rtrim((string) ($o['privat'] ?? (dirname(Paths::env()) . '/privat')), '/');
    echo '== Restaurarea exportului WordPress ' . ($o['aplica'] ? '' : '— PLAN') . "\n";
    $m = Restaurare::manifest($export, (string) $o['sha-manifest']);
    $scrie('  OK', 'manifest.json (sha256 dat), ' . count($m['tabele']) . ' tabele, prefixul ' . $m['prefix'] . ', exportat ' . $m['facut']
        . ($m['instantaneu'] ? ', o singură imagine a bazei' : ', fără imagine consecventă') . ($m['mentenanta'] ? ', WordPress în mentenanță' : ''));
    foreach ((array) $m['probleme'] as $p) {
        $scrie('  ATENȚIE', 'exportul: ' . $p);
    }
    $sql = Restaurare::verificaSql($export, $m);
    $scrie('  OK', 'SQL: fiecare CREATE TABLE și fiecare rând (' . array_sum(array_column($sql, 'randuri')) . ') în forma permisă');
    // Baza oglinzii: parola din wp-config.php-ul oglinzii (o reluare), altfel întrebată pe ecran.
    $parola = null;
    if (is_file($oglinda . '/wp-config.php')) {
        $cfg = \App\Support\ImportWordPress\ConfigWordPress::citeste($oglinda);
        if ($cfg->constanta('DB_NAME') === $o['baza'] && $cfg->constanta('DB_USER') === $o['utilizator']) {
            $parola = $cfg->constanta('DB_PASSWORD');
        }
    }
    if ($parola === null) {
        $tty = function_exists('posix_isatty') && posix_isatty(STDIN);
        if ($tty) {
            echo 'Parola bazei oglinzii (' . $o['baza'] . '): ';
            shell_exec('stty -echo');
        }
        $parola = rtrim((string) fgets(STDIN), "\r\n");
        if ($tty) {
            shell_exec('stty echo');
            echo "\n";
        }
    }
    $gazda = (string) $o['gazda'];
    $dsn = str_starts_with($gazda, '/') ? 'mysql:unix_socket=' . $gazda : 'mysql:host=' . $gazda;
    $pdo = Restaurare::conectare($dsn . ';dbname=' . $o['baza'] . ';charset=utf8mb4', (string) $o['utilizator'], $parola);
    Restaurare::verificaBaza($pdo, (string) $m['prefix']);
    $scrie('  OK', 'baza oglinzii ' . $o['baza'] . ': răspunde, fără tabelele altui site');
    if (!$o['fara-fisiere'] && !isset($m['parti']['fisiere.tsv'])) {
        throw new EroareImport('exportul n-are lista fișierelor (exportat cu fara_fisiere): restaurarea cu --fara-fisiere');
    }
    if (!$o['fara-fisiere']) {
        $f = Restaurare::verificaFisiere($export, $oglinda, $o['curata-oglinda'] ? ($o['aplica'] ? 'sterge' : 'numara') : 'nu');
        foreach (array_slice($f['probleme'], 0, 20) as $p) {
            $scrie('  NU', 'fișierele: ' . $p);
        }
        if ($f['probleme'] !== []) {
            throw new EroareImport(count($f['probleme']) . ' fișiere ale oglinzii nu sunt cele din export (rsync-ul cu fisiere.lista, din nou)');
        }
        $scrie('  OK', 'fișierele oglinzii: ' . $f['numar'] . ' (' . round($f['octeti'] / 1048576, 1) . ' MB), fiecare cu sha256-ul din export'
            . ($f['in_plus'] > 0 ? '; ' . $f['in_plus'] . ' care nu mai sunt în export ' . ($o['aplica'] ? 'șterse' : 'de șters la --aplica') : ''));
    } elseif (!is_dir($oglinda) && $o['aplica'] && !@mkdir($oglinda, 0700, true)) {
        throw new EroareImport('nu pot face ' . $oglinda);
    }
    if (!$o['aplica']) {
        echo "PLAN: nimic scris. Restaurarea: aceeași comandă cu --aplica.\n";
        exit(0);
    }
    // Semnul oglinzii (.andaxi-oglinda.json, pe care adopta-wp.sh --din-export îl cere) se scrie doar la sfârșitul unei restaurări
    // reușite: cel al unei restaurări de dinainte se șterge acum, deci una oprită la jumătate (tabelele pe jumătate încărcate sau
    // încă neanonimizate) nu lasă în urmă semnul alteia, pe care adoptarea l-ar lua drept exportul final.
    $semn = $oglinda . '/.andaxi-oglinda.json';
    if ((is_file($semn) || is_link($semn)) && !@unlink($semn)) {
        throw new EroareImport('nu pot șterge ' . $semn . ' (semnul restaurării de dinainte)');
    }
    $rez = Restaurare::incarca($pdo, $export, $m, static function (string $t, array $r) use ($scrie): void {
        $scrie('  OK', $t . ': ' . $r['randuri'] . ' rânduri, conținutul = exportul' . ($r['checksum_la_fel'] === null ? ' (filtrat la export)'
            : ($r['checksum_la_fel'] ? ', CHECKSUM TABLE = exportul' : ', CHECKSUM TABLE diferit (alt server; conținutul e verificat rând cu rând)')));
    });
    if ((string) getenv('PLATFORMA_TEST_OPRESTE_DUPA') === 'restaurare:incarcat') {
        fwrite(STDERR, "PLATFORMA_TEST_OPRESTE_DUPA: oprit după încărcare\n");
        exit(9);
    }
    // Un socket se scrie ca în wp-config.php-ul WordPress: `localhost:/cale/socket` (ConfigWordPress::gazdaBazei).
    Restaurare::scrieConfig($oglinda, $m, ['nume' => (string) $o['baza'], 'utilizator' => (string) $o['utilizator'], 'parola' => $parola,
        'gazda' => str_starts_with($gazda, '/') ? 'localhost:' . $gazda : $gazda]);
    $scrie('  OK', 'wp-config.php al oglinzii (0600): doar baza oglinzii și prefixul');
    if (isset($m['parti']['mailpoet-export.json'])) {
        if (!is_dir($privat) && !@mkdir($privat, 0700, true)) {
            throw new EroareImport('nu pot face ' . $privat);
        }
        copy($export . '/mailpoet-export.json', $privat . '/mailpoet-export.json.tmp');
        chmod($privat . '/mailpoet-export.json.tmp', 0600);
        rename($privat . '/mailpoet-export.json.tmp', $privat . '/mailpoet-export.json');
        $scrie('  OK', 'mailpoet-export.json în ' . $privat . ' (0600)');
    }
    $anonimizat = false;
    if ($o['anonimizeaza']) {
        $n = (new Anonimizare($pdo, (string) $m['prefix']))->ruleaza();
        $anonimizat = true;
        $scrie('  OK', 'anonimizată: ' . implode(', ', array_map(static fn (string $t, int $x): string => $t . ' ' . $x, array_keys($n), $n)));
    }
    $textSemn = json_encode(['manifest' => $o['sha-manifest'], 'restaurat' => date('c'), 'anonimizat' => $anonimizat,
        'tabele' => array_map(static fn (array $r): int => $r['randuri'], $rez)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    if (@file_put_contents($semn . '.tmp', $textSemn) !== strlen($textSemn) || !@chmod($semn . '.tmp', 0600) || !@rename($semn . '.tmp', $semn)) {
        throw new EroareImport('nu pot scrie ' . $semn);
    }
    echo 'GATA: oglinda e în ' . $oglinda . ($anonimizat ? ' (anonimizată)' : '') . '; captura și importul: --wp=' . $oglinda . "\n";
    exit(0);
} catch (EroareImport $e) {
    fwrite(STDERR, 'NU: ' . $e->getMessage() . "\n");
    exit(1);
} catch (\PDOException $e) {
    fwrite(STDERR, 'NU: baza oglinzii: ' . preg_replace('/\s+/', ' ', $e->getMessage()) . "\n");
    exit(1);
}
