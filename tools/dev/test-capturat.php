<?php

declare(strict_types=1);

/**
 * Testele cadrului capturat (App\Support\CadruCapturat, App\Support\CspSite, cheile `tema.json` → `cadru`, `runtime`, `csp`;
 * adoptarea WordPress, pasul 6), poarta G-capturat, pe o captură INVENTATĂ („Pensiunea Probă”, tools/dev/lib/captura-divi-proba.php),
 * fără WordPress și fără nicio dată a unui client:
 *
 *  1. documentele tăiate și scrise în proces (Divi4, Divi4Taiere, PlanCapturat, ScriereCapturata, cu P1 la import și scripturile
 *     runtime-ului din manifestul divi4@1) pe o bază nouă (scripts/install.php), cu paginile lor în `pages` și SEO-ul în
 *     `seo_pages`;
 *  2. un server cu `cadru` = `capturat` și `runtime` = `divi4@1`: fiecare pagină = T cu scripturile runtime-ului la sloturile lor,
 *     octet cu octet după normalizarea nonce-urilor (valoarea zilei), cu anul cererii; 404-ul capturat (statusul, antetele lui,
 *     calea cerută în formular și JSON-LD); cardul embed; variantele de antet (prima pagină are alt antet); nicio scurgere a
 *     layout-ului nucleului; un jeton necunoscut dă 500, fără nimic din pagină;
 *  3. CSP-ul (CspSite): aceeași politică la prima cerere, la a doua (cache-ul de pagini) și cu alt `Host`; `nosniff` peste tot;
 *     cardul embed fără `frame-ancestors`; `csp.mod` = `raport` o trimite ca Report-Only; o sursă în plus din `csp`;
 *  4. fără `cadru` (alt pachet, aceeași bază): paginile ies prin layout-ul nucleului, fără CSP și fără nosniff, ca înainte;
 *  5. Tema::valideaza pe cheile noi;
 *  7. răspunsurile înghețate (robots, sitemap-ul) din captură, octet cu octet, cu antetele lor, la GET și HEAD; fără cadru, ale
 *     nucleului;
 *  6. P1 după import (scripts/verifica-randare.php --capturat): la fel cu amprenta aprobată, o editare dă 1 până la --aproba, un
 *     script nepermis în ieșire e NU; `/health` are rândul `capturat:` doar pe cadrul capturat;
 * 12. editorul unei pagini capturate: politica HTML-ului la salvare (CadruCapturat::problemeContinut), previzualizarea = pagina
 *     publică cu ciorna (POST /admin/pages/{id}/previzualizare, cu jetonul), refuzul salvării (422), „Antet, subsol și meniu”, și
 *     în Chromium (tools/dev/capturat-editor.cjs; capturile de ecran la 1440 cu CMS_DEV_POZE=<dosar>);
 * 13. pluginul statistici pornit: scriptul runtime-ului și ax_statistici doar la răspunsul web, aceleași amprente P1, același corp
 *     ca scriptul nucleului în Chromium (tools/dev/capturat-statistici.cjs), căutarea WordPress notată (serverul +34).
 *
 *   tools/dev/php.sh tools/dev/test-capturat.php
 *
 * Baza (cms_capt), serverele (CMS_DEV_PORT+31…+34) și dosarul $CMS_DEV_DIR/test-capturat/ se șterg la final. Raport:
 * $CMS_DEV_DIR/test-capturat-raport.txt; cod 0 doar dacă totul a trecut.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$lucru = $dosarDev . '/test-capturat';
exec('rm -rf ' . escapeshellarg($lucru));
foreach (['site/storage', 'site-fara/storage', 'site-raport/storage', 'pachet/tema', 'pachet-fara', 'pachet-raport/tema', 'licenta'] as $d) {
    @mkdir($lucru . '/' . $d, 0770, true);
}

require_once $radacina . '/bootstrap.php';
require_once $radacina . '/tools/dev/lib/captura-divi-proba.php';

use App\Support\CadruCapturat;
use App\Support\CspSite;
use App\Support\ImportWordPress\Captura\DosarCapturi;
use App\Support\ImportWordPress\Captura\Normalizare;
use App\Support\ImportWordPress\Continut\Divi4;
use App\Support\ImportWordPress\Continut\Divi4Taiere;
use App\Support\ImportWordPress\PlanCapturat;
use App\Support\ImportWordPress\ScriereCapturata;
use App\Support\RaportCsp;
use App\Support\Tema;
use App\Support\Urmarire;

$fisierRaport = $dosarDev . '/test-capturat-raport.txt';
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
$scrie('Test cadrul capturat (G-capturat) — ' . date('Y-m-d H:i:s'));

// ---------------------------------------------------------------------------------------------------------------------
// Baza, serverele, cererile
// ---------------------------------------------------------------------------------------------------------------------
$socket = (string) (getenv('CMS_DEV_SOCK') ?: ini_get('pdo_mysql.default_socket'));
$utilizator = (string) (getenv('CMS_DEV_DB_USER') ?: 'root');
$parolaDb = (string) (getenv('CMS_DEV_DB_PAROLA') ?: '');
$root = new PDO('mysql:unix_socket=' . $socket . ';charset=utf8mb4', $utilizator, $parolaDb, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$baza = 'cms_capt';
$serverePornite = [];
register_shutdown_function(static function () use (&$serverePornite, $root, $baza, $lucru): void {
    foreach ($serverePornite as $pid) {
        if ($pid > 0) {
            // Doar procesele pornite aici (serverul și procesele lui de lucru).
            exec('pkill -TERM -P ' . (int) $pid . ' 2>/dev/null; kill ' . (int) $pid . ' 2>/dev/null');
            for ($i = 0; $i < 50 && trim((string) shell_exec('pgrep -P ' . (int) $pid . ' 2>/dev/null')) !== ''; $i++) {
                usleep(100000);
            }
        }
    }
    $GLOBALS['db'] = null;
    gc_collect_cycles();
    try {
        $root->exec('DROP DATABASE IF EXISTS `' . $baza . '`');
    } catch (Throwable) {
    }
    exec('rm -rf ' . escapeshellarg($lucru));
});

/** @return array{cod: int, antete: array<string, string>, corp: string} */
$cerere = static function (int $port, string $cale, array $antete = []): array {
    $c = curl_init('http://127.0.0.1:' . $port . $cale);
    $primite = [];
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOPROXY => '*', CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60,
        CURLOPT_PATH_AS_IS => true, CURLOPT_HTTPHEADER => $antete, CURLOPT_HEADERFUNCTION => static function ($c, string $linie) use (&$primite): int {
            if (str_contains($linie, ':')) {
                [$n, $v] = explode(':', $linie, 2);
                $primite[strtolower(trim($n))] = trim($v);
            }
            return strlen($linie);
        }]);
    $corp = (string) curl_exec($c);
    $cod = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    return ['cod' => $cod, 'antete' => $primite, 'corp' => $corp];
};
$pornesteServer = static function (int $port, string $pachet, string $dosarSite) use ($radacina, $lucru, $dosarDev, $baza, $cerere, &$serverePornite): bool {
    $preludiu = $dosarSite . '/preludiu.php';
    file_put_contents($preludiu, "<?php\ndefine('PLATFORMA_SITE_DIR', " . var_export($dosarSite, true) . ");\n");
    $ini = ['-d ' . escapeshellarg('auto_prepend_file=' . $preludiu)];
    foreach (['pdo_mysql.default_socket', 'error_reporting', 'display_errors', 'log_errors', 'error_log', 'memory_limit'] as $cheie) {
        $v = ini_get($cheie);
        if ($v !== false && $v !== '') {
            $ini[] = '-d ' . escapeshellarg($cheie . '=' . $v);
        }
    }
    $mediu = ['PHP_CLI_SERVER_WORKERS' => '2', 'DB_DATABASE' => $baza, 'SITE_DATE_DOSAR' => $pachet, 'LICENTA_DOSAR' => $lucru . '/licenta',
        'APP_URL' => 'https://pensiune-proba.example.test', 'APP_KEY' => 'cheie-de-proba-a-cadrului'];
    $env = '';
    foreach ($mediu as $n => $v) {
        $env .= ' ' . $n . '=' . escapeshellarg($v);
    }
    $pid = (int) trim((string) shell_exec('cd ' . escapeshellarg($radacina) . ' && env' . $env . ' nohup ' . escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $ini)
        . ' -S 127.0.0.1:' . $port . ' -t public tools/dev/router.php >> ' . escapeshellarg($dosarDev . '/server-capturat-' . $port . '.log') . ' 2>&1 & echo $!'));
    $serverePornite[$port] = $pid;
    for ($i = 0; $i < 60; $i++) {
        if ($cerere($port, '/health')['cod'] === 200) {
            return true;
        }
        usleep(200000);
    }
    return false;
};

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 1. Documentele tăiate și scrise în proces, pe o bază nouă');
$root->exec('DROP DATABASE IF EXISTS `' . $baza . '`');
$root->exec('CREATE DATABASE `' . $baza . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$p = proc_open([$radacina . '/tools/dev/php.sh', 'scripts/install.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina,
    array_merge(getenv(), ['CMS_DEV_DB' => $baza, 'CMS_DEV_LICENTA_DOSAR' => $lucru . '/licenta']));
$outI = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
fclose($pipe[1]);
fclose($pipe[2]);
$db = new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $baza . ';charset=utf8mb4', $utilizator, $parolaDb, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$verifica('scripts/install.php: baza cu tabelele capturii', proc_close($p) === 0 && ScriereCapturata::disponibil($db), $outI);
$url = 'https://pensiune-proba.example.test';
$an = date('Y');
$pagini = [
    ['cale' => '/', 'titlu' => 'Acasă', 'id' => 101, 'seoTitlu' => 'Pensiunea Probă: cazare la munte'],
    ['cale' => '/camere/', 'titlu' => 'Camere & prețuri', 'id' => 102, 'seoTitlu' => 'Camere & prețuri - Pensiunea Probă', 'descriere' => 'Camere confortabile.'],
    ['cale' => '/contact/', 'titlu' => 'Contact', 'id' => 103, 'formular' => true, 'seoTitlu' => 'Contact - Pensiunea Probă'],
];
$optiuni = ['url' => $url, 'nonce' => 'cccc111111', 'ua' => 'windows', 'an' => $an, 'antet' => 11, 'subsol' => 12, 'corp404' => 13,
    'meniu' => [['/', 'Acasă'], ['/camere/', 'Camere'], ['/contact/', 'Contact']], 'cale404' => '/x1-inexistent/', 'embed' => ['/camere/'], 'oembed' => ['/', '/contact/']];
capturaDiviProba($lucru . '/captura', $pagini, $optiuni);
// Prima pagină are un antet puțin altfel (o clasă în plus): două variante de antet.
$fisierAcasa = $lucru . '/captura/brut/' . hash('sha256', $url . '/') . '/chrome-win-1.corp';
file_put_contents($fisierAcasa, str_replace('et_pb_section_0_tb_header et_section_regular', 'et_pb_section_0_tb_header et_section_regular proba-acasa',
    (string) file_get_contents($fisierAcasa)));
$dosar = DosarCapturi::deschide($lucru . '/captura');
$aruncate = [];
foreach ($dosar->toate() as $x) {
    $r = $dosar->raspuns($x['url']);
    foreach ($r !== null && str_contains($r->corp, '<!DOCTYPE html>') ? (new Divi4())->transforma($r->corp, $url, [])->necunoscute : [] as $n) {
        if ($n['fel'] !== 'noscript' || str_contains($n['inceput'], 'googletagmanager')) {
            $aruncate[$n['sha256']] = ['sha256' => $n['sha256'], 'motiv' => 'proba: ' . ($n['id'] ?? $n['inceput'])];
        }
    }
}
$reguli = ['continut' => 'capturat', 'dialect' => 'divi4', 'scripturi_aruncate' => array_values($aruncate)];
$runtime = CadruCapturat::scripturiRuntime('divi4@1');
$verifica('scripturile runtime-ului din manifestul divi4@1: sincron, cu ?v=<12 hex>, incarcare.js primul în cap', str_starts_with($runtime['cap'], '<script src="/assets/compat/comun/v1/incarcare.js?v=')
    && preg_match_all('#<script src="/assets/compat/[a-z0-9]+/v1/[a-z0-9-]+\.js\?v=[0-9a-f]{12}"></script>#', $runtime['cap'] . $runtime['final']) >= 3
    && !str_contains($runtime['cap'] . $runtime['final'], 'async') && !str_contains($runtime['cap'] . $runtime['final'], 'defer'), json_encode($runtime));
$pc = new PlanCapturat();
$paginiDoc = [];
$paginiId = [];
$taieri = [];
$anModul = ['modul' => 'et_pb_text_0_tb_footer', 'an' => $an];
foreach ($pagini as $pg) {
    $r = $dosar->dupaCale($pg['cale']);
    $rd = (new Divi4($dosar))->transforma((string) $r?->corp, $url, $reguli, $pg['cale']);
    $seo = ['titlu' => $pg['seoTitlu'], 'descriere' => (string) ($pg['descriere'] ?? ''), 'canonical' => $url . $pg['cale'], 'robots' => '', 'imagine' => ''];
    $t = Divi4Taiere::taie($rd, ['tip' => 'pagina', 'cale' => $pg['cale'], 'seo' => $seo, 'an' => $anModul]);
    $cheie = 'pagina:' . $pg['id'];
    $pc->adaugaDocument($cheie, 'pagina', $t, ['titlu' => $pg['titlu'], 'wp_id' => $pg['id'], 'status' => 200, 'sha_captura' => (string) $r?->sha256(),
        'antete' => PlanCapturat::antete((array) $r?->antete, $url), 'valori_import' => ['cale' => $pg['cale']]]);
    $db->prepare('INSERT INTO pages (title, slug, html_content, is_published) VALUES (?, ?, ?, 1)')->execute([$pg['titlu'], trim($pg['cale'], '/'), $t->continut]);
    $id = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO seo_pages (page_type, page_ref, title, description, canonical_url) VALUES ('custom_page', ?, ?, ?, ?)")
        ->execute([(string) $id, $seo['titlu'], $seo['descriere'] !== '' ? $seo['descriere'] : null, $seo['canonical']]);
    $paginiDoc[$pg['cale']] = $cheie;
    $paginiId[$cheie] = $id;
    $taieri[$pg['cale']] = $t;
}
$pc->dinCaptura($dosar, $reguli, $paginiDoc, [], $anModul);
$pc->grupeaza();
$db->beginTransaction();
try {
    $scris = ScriereCapturata::scrie($db, $pc, $paginiId, $runtime);
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    $scris = ['eroare' => $e->getMessage()];
}
// oEmbed-ul primei pagini și al paginii de contact: înghețat la endpointul lui (calea din index e a paginii), nu peste rutele / și /contact.
$oembedInghetate = array_values(array_filter($pc->raspunsuri, static fn (array $x): bool => $x['sursa'] === 'captura:oembed'));
$verifica('oEmbed-ul paginilor / și /contact/: înghețat la /wp-json/oembed/1.0/embed?url=…, cu JSON-ul lui, fără ciocnire cu rutele / și /contact; nimic înghețat la / sau /contact/',
    count($oembedInghetate) === 2 && array_unique(array_column($oembedInghetate, 'cale')) === ['/wp-json/oembed/1.0/embed']
    && array_column($oembedInghetate, 'query') === ['url=' . rawurlencode($url . '/'), 'url=' . rawurlencode($url . '/contact/')]
    && str_contains((string) $oembedInghetate[0]['corp'], '"type":"rich"')
    && array_filter($pc->raspunsuri, static fn (array $x): bool => in_array($x['cale'], ['/', '/contact/', '/contact'], true)) === []
    && array_filter($pc->probleme, static fn (string $t): bool => str_contains($t, 'se ciocnește')) === [], json_encode([$pc->probleme, array_column($pc->raspunsuri, 'cale')], JSON_UNESCAPED_UNICODE));
$verifica('tăierea și scrierea: 5 documente (3 pagini, 404, embed), 2 variante de antet, P1 la import cu runtime-ul', $pc->probleme === [] && ($scris['documente'] ?? 0) === 5
    && count(array_filter($pc->fragmente, static fn (array $f): bool => $f['fel'] === 'antet')) === 2, json_encode([$pc->probleme, $scris], JSON_UNESCAPED_UNICODE));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 2. Serverul cu cadrul capturat: paginile = T cu runtime-ul, 404-ul, embed-ul, variantele, nicio scurgere, 500 pe un jeton necunoscut');
file_put_contents($lucru . '/pachet/tema/tema.json', json_encode(['cadru' => 'capturat', 'runtime' => 'divi4@1', 'csp' => ['img-src' => ['https://poze.example.test/p/']]]));
file_put_contents($lucru . '/pachet-raport/tema/tema.json', json_encode(['cadru' => 'capturat', 'runtime' => 'divi4@1', 'csp' => ['mod' => 'raport']]));
// Adresele ca WordPress (wp-compat.json): slash-ul final, ca în captură (un site mutat de pe WordPress îl are mereu).
foreach (['pachet', 'pachet-fara', 'pachet-raport'] as $pa) {
    file_put_contents($lucru . '/' . $pa . '/redirecturi.json', '{"exacte": [], "prefixe": []}');
    file_put_contents($lucru . '/' . $pa . '/seo.json', '{}');
    // Ghicirea pornită: pe cadrul capturat tot nu ghicește (VC-URL-024).
    file_put_contents($lucru . '/' . $pa . '/wp-compat.json', '{"slash_final": true, "majuscule": "200", "antete_404": "wordpress", "ghicire": true}');
}
$port = (int) (getenv('CMS_DEV_PORT') ?: 8701) + 31;
$verifica('serverul cu cadru = capturat pornește', $pornesteServer($port, $lucru . '/pachet', $lucru . '/site'));
$norm = new Normalizare($url);
// Răspunsul web = T cu runtime-ul, cu foile amânate ale dialectului (data-ax-tarziu) trimise ca foi obișnuite (CadruCapturat::foiTarziiCaFoi).
$asteptatPagina = static fn (string $cale): string => CadruCapturat::foiTarziiCaFoi(ScriereCapturata::asteptat($taieri[$cale], $runtime));
$egale = static function (string $a, string $b) use ($norm): ?int {
    $na = $norm->document($a);
    $nb = $norm->document($b);
    if ($na === $nb) {
        return null;
    }
    $i = 0;
    while ($i < min(strlen($na), strlen($nb)) && $na[$i] === $nb[$i]) {
        $i++;
    }
    return $i;
};
$politica = CspSite::politica(false, ['img-src' => ['https://poze.example.test/p/']]);
$dif = [];
$raspunsuri = [];
foreach (['/', '/camere/'] as $cale) {
    $raspunsuri[$cale] = $r = $cerere($port, $cale);
    if ($r['cod'] !== 200 || ($d = $egale($r['corp'], $asteptatPagina($cale))) !== null) {
        $dif[] = $cale . ' (cod ' . $r['cod'] . ', prima diferență la ' . ($d ?? '-') . ': „' . substr($norm->document($r['corp']), max(0, (int) $d - 40), 120) . '”)';
    }
}
$verifica('paginile = T cu scripturile runtime-ului la sloturi (octet cu octet, cu nonce-urile normalizate)', $dif === [], implode('; ', $dif));
$tarziuT = (string) (preg_match('/<link[^>]*proba-tarziu-css[^>]*>/', ScriereCapturata::asteptat($taieri['/'], $runtime), $mt) === 1 ? $mt[0] : '');
$tarziuServit = (string) (preg_match('/<link[^>]*proba-tarziu-css[^>]*>/', $raspunsuri['/']['corp'], $ms) === 1 ? $ms[0] : '');
$verifica('foaia amânată a dialectului (în T: <link rel="preload" as="style" … data-ax-tarziu>) pleacă la răspuns ca <link rel="stylesheet">, pe loc, '
    . 'fără as și fără data-ax-tarziu (aspectul nu depinde de un script); niciun alt link schimbat',
    str_contains($tarziuT, 'data-ax-tarziu') && str_contains($tarziuT, "rel='preload'") && str_contains($tarziuServit, "rel='stylesheet'")
    && !str_contains($tarziuServit, 'data-ax-tarziu') && !str_contains($tarziuServit, " as='style'") && !str_contains($raspunsuri['/']['corp'], 'data-ax-tarziu')
    && CadruCapturat::foiTarziiCaFoi("<head><link rel='preload' as='font' href='/f.woff2' data-ax-tarziu></head><body><p>data-ax-tarziu</p></body>")
        === "<head><link rel='preload' as='font' href='/f.woff2' data-ax-tarziu></head><body><p>data-ax-tarziu</p></body>", $tarziuT . " → " . $tarziuServit);
$camere = $raspunsuri['/camere/']['corp'];
$verifica('valorile cererii: nonce-ul legat de formular (calea, numărul) în câmpul formularului, al zilei în ax-date, anul de azi, niciun jeton rămas',
    !str_contains($camere, '{{ax:') && substr_count($camere, 'value="' . CadruCapturat::nonceFormular('/camere/', 0, null, 'cheie-de-proba-a-cadrului') . '"') === 1
    && !str_contains($camere, 'value="' . CadruCapturat::nonceZi(null, 'cheie-de-proba-a-cadrului') . '"') && str_contains($camere, '© ' . $an . ' ' . WP_PROBA_SITE)
    && str_contains($camere, '"et_frontend_nonce":"' . CadruCapturat::nonceZi(null, 'cheie-de-proba-a-cadrului') . '"'));
$verifica('variantele de antet: prima pagină cu antetul ei, celelalte cu al lor', str_contains($raspunsuri['/']['corp'], 'proba-acasa') && !str_contains($camere, 'proba-acasa'));
$verifica('nicio scurgere a layout-ului nucleului (app.css, site-shell, bannerul și scripturile nucleului)', !str_contains($camere, '/assets/css/app.css')
    && !str_contains($camere, 'site-shell') && !str_contains($camere, 'cookie-banner') && !str_contains($camere, '/assets/js/'), '');
$r404 = $cerere($port, '/nu-exista/');
$e404 = CadruCapturat::foiTarziiCaFoi(ScriereCapturata::randeazaDinBaza($db, '404', $runtime, ['cale' => '/nu-exista/', 'nonce' => 'abcdef0123', 'an' => $an]));
$d404 = $egale($r404['corp'], $e404);
$verifica('404-ul capturat: status 404, calea cerută în formular și JSON-LD, antetele capturii', $r404['cod'] === 404 && $d404 === null
    && str_contains($r404['corp'], 'value="/nu-exista/"') && str_contains($r404['corp'], '\/nu-exista\/') && str_starts_with($r404['antete']['content-type'] ?? '', 'text/html'),
    $r404['cod'] . ' diferența la ' . ($d404 ?? '-') . ': „' . substr($norm->document($r404['corp']), max(0, (int) $d404 - 60), 160) . '” față de „'
    . substr($norm->document($e404), max(0, (int) $d404 - 60), 160) . '” ' . json_encode($r404['antete']));
$rEmbed = $cerere($port, '/camere/embed/');
$verifica('cardul embed: 200 din documentul lui, foaia pe media="all", fără frame-ancestors în CSP', $rEmbed['cod'] === 200 && str_contains($rEmbed['corp'], 'media="all"')
    && !str_contains($rEmbed['corp'], 'onload') && !str_contains((string) ($rEmbed['antete']['content-security-policy'] ?? ''), 'frame-ancestors')
    && str_contains((string) ($rEmbed['antete']['content-security-policy'] ?? ''), "script-src 'self' 'inline-speculation-rules'"), $rEmbed['cod'] . ' ' . json_encode($rEmbed['antete']));
// Fonturile de iconițe din foile furnizorilor (Swiper: „swiper-icons” ca data:application/font-woff), ca pe site-ul live.
$verifica('CSP: font-src permite data: (fonturile de iconițe ale foilor furnizorilor), iar script-src nu', str_contains(CspSite::politica(), "font-src 'self' data:")
    && !preg_match("/script-src[^;]*data:/", CspSite::politica()) && !preg_match("/default-src[^;]*data:/", CspSite::politica()));
// Trackerele (Urmarire): declarate în pachet, id-urile în privat; doar cele active lărgesc CSP-ul și ajung în ax-date.
$declUrm = [
    ['fel' => 'gtag', 'categorie' => 'statistics', 'src' => 'https://www.googletagmanager.com/gtag/js?id={id}',
        'csp' => ['script-src' => ['https://www.googletagmanager.com'], 'connect-src' => ['https://region1.google-analytics.com']],
        'cookie_retragere' => ['_ga', '_ga_*'], 'parametri' => ['googlesitekit_post_type' => 'page'], 'seturi' => ['developer_id.proba' => true]],
    ['fel' => 'clarity', 'categorie' => 'statistics', 'src' => 'https://www.clarity.ms/tag/{id}?ref=wordpress',
        'csp' => ['script-src' => ['https://www.clarity.ms'], 'connect-src' => ['https://*.clarity.ms']],
        'csp_motiv' => ['https://*.clarity.ms' => 'subdomeniul de colectare e ales dinamic pe proiect'], 'cookie_retragere' => ['_clck']],
];
[$vu, $pu] = Urmarire::valideaza($declUrm);
$verifica('urmarire: declarația bună trece (gtag cu parametri și seturi, clarity cu *.clarity.ms motivată)', count($vu) === 2 && $pu === [], implode('; ', $pu));
$rele = [
    'fel necunoscut' => ['fel' => 'pixel'] + $declUrm[0],
    'script-src cu *.' => array_replace($declUrm[1], ['csp' => ['script-src' => ['https://*.clarity.ms']]]),
    '*. fără motiv' => array_replace($declUrm[1], ['csp_motiv' => []]),
    'motiv prea scurt' => array_replace($declUrm[1], ['csp_motiv' => ['https://*.clarity.ms' => 'dinamic']]),
    'gazda src lipsă din script-src' => array_replace($declUrm[0], ['src' => 'https://alt.example.test/g.js?id={id}']),
    'src pe http' => array_replace($declUrm[0], ['src' => 'http://www.googletagmanager.com/gtag/js?id={id}']),
    'src fără {id}' => array_replace($declUrm[0], ['src' => 'https://www.googletagmanager.com/gtag/js']),
    'sursă cu cale' => array_replace($declUrm[0], ['csp' => ['script-src' => ['https://www.googletagmanager.com/gtag/']]]),
    'sursă care închide directiva' => array_replace($declUrm[0], ['csp' => ['script-src' => ["https://www.googletagmanager.com; script-src 'unsafe-inline'"]]]),
    'directivă nepermisă' => array_replace($declUrm[0], ['csp' => ['default-src' => ['https://www.googletagmanager.com']]]),
    'parametri la clarity' => $declUrm[1] + ['parametri' => ['x' => 'y']],
    'valoare cu cod în seturi' => array_replace($declUrm[0], ['seturi' => ['x' => '<script>']]),
    'cookie cu ;' => array_replace($declUrm[0], ['cookie_retragere' => ['_ga;path=/']]),
    'cheie necunoscută' => $declUrm[0] + ['inline' => 'x'],
];
$scapate = [];
foreach ($rele as $nume => $t) {
    [$v, $p] = Urmarire::valideaza([$t]);
    if ($v !== [] || $p === []) {
        $scapate[] = $nume;
    }
}
[$vd, $pd] = Urmarire::valideaza([$declUrm[0], $declUrm[0]]);
$verifica('urmarire: fiecare declarație greșită e scoasă, cu problema ei (și felul dublat)', $scapate === [] && count($vd) === 1 && count($pd) === 1, implode(', ', $scapate));
$activeU = Urmarire::active($vu, ['gtag' => 'GT-PROBA123', 'clarity' => 'id rău"']);
$verifica('urmarire: activ doar trackerul cu id valid în privat; adresa cu id-ul', count($activeU) === 1 && $activeU[0]['adresa'] === 'https://www.googletagmanager.com/gtag/js?id=GT-PROBA123'
    && Urmarire::active($vu, []) === [] && Urmarire::date([]) === null);
$politicaU = CspSite::politica(false, [], Urmarire::csp(Urmarire::active($vu, ['gtag' => 'GT-PROBA123', 'clarity' => 'proba6789'])));
$verifica('CSP cu trackere active: gazdele lor exacte în script-src și connect-src (*.clarity.ms doar în connect-src); fără trackere active: politica strictă, neschimbată',
    str_contains($politicaU, "script-src 'self' 'inline-speculation-rules' https://www.googletagmanager.com https://www.clarity.ms;")
    && str_contains($politicaU, "connect-src 'self' https://region1.google-analytics.com https://*.clarity.ms;")
    && CspSite::politica(false, [], Urmarire::csp([])) === CspSite::politica() && CspSite::politica(false, [], []) === CspSite::politica(), $politicaU);
$verifica('CSP: o sursă a trackerelor care închide directiva, sau *. în script-src, e ignorată (apărare în adâncime)',
    CspSite::politica(false, [], ['script-src' => ["https://a.test; script-src *", 'https://*.b.test'], 'connect-src' => ['https://*.b.test']])
        === str_replace("connect-src 'self'", "connect-src 'self' https://*.b.test", CspSite::politica()));
$dateU = Urmarire::date(Urmarire::active($vu, ['gtag' => 'GT-PROBA123']));
$htmlU = CadruCapturat::randeaza(['html_atribute' => '', 'cap_html' => '<script type="application/json" id="ax-date">{{ax:date}}</script>', 'body_atribute' => '',
    'inainte' => '', 'dupa' => '</body>', 'date_pagina' => (object) ['file' => []], 'date_reteta' => ['file' => ['lista', ['pagina']]]], '', [],
    ['cale' => '/', 'nonce' => 'abcdef0123', 'an' => '2026', 'urmarire' => $dateU]);
$verifica('ax-date: ax_urmarire pus la randare (felul, cheia, categoria, id-ul, adresa, parametrii); fără trackere, cheia lipsește',
    str_contains($htmlU, '"ax_urmarire":[{"fel":"gtag","cheie":"gtag","categorie":"statistics","id":"GT-PROBA123","src":"https://www.googletagmanager.com/gtag/js?id=GT-PROBA123"')
    && str_contains($htmlU, '"parametri":{"googlesitekit_post_type":"page"}')
    && !str_contains(CadruCapturat::randeaza(['html_atribute' => '', 'cap_html' => '<script type="application/json" id="ax-date">{{ax:date}}</script>', 'body_atribute' => '',
        'inainte' => '', 'dupa' => '</body>', 'date_pagina' => (object) ['file' => []], 'date_reteta' => ['file' => ['lista', ['pagina']]]], '', [],
        ['cale' => '/', 'nonce' => 'abcdef0123', 'an' => '2026', 'urmarire' => []]), 'ax_urmarire'), substr($htmlU, 0, 400));
$verifica('import: cheia ax_urmarire nu e o cheie a capturii (importul nu o poate scrie)', !in_array(Urmarire::CHEIE_DATE, \App\Support\HtmlCapturat\SchemaDivi4::CHEI_AX_DATE, true));
// Pista F: mai multe `gtag` pe un site (Google Analytics din două pluginuri, Google Ads), fiecare cu cheia lui; id-urile după cheie.
$gtagCu = static fn (string $cheie, string $cat): array => ['fel' => 'gtag', 'cheie' => $cheie, 'categorie' => $cat, 'src' => 'https://www.googletagmanager.com/gtag/js?id={id}',
    'csp' => ['script-src' => ['https://www.googletagmanager.com']]];
$gtmCu = static fn (string $cheie): array => ['fel' => 'gtm', 'cheie' => $cheie, 'categorie' => 'statistics', 'src' => 'https://www.googletagmanager.com/gtm.js?id={id}',
    'csp' => ['script-src' => ['https://www.googletagmanager.com']]];
[$vm, $pm] = Urmarire::valideaza([$gtagCu('gtag', 'statistics'), $gtagCu('gtag_ga4', 'statistics'), $gtagCu('gtag_ads', 'marketing'), $gtmCu('gtm')]);
[$vm2, $pm2] = Urmarire::valideaza([$gtagCu('gtag', 'statistics'), $gtagCu('gtag', 'marketing'), $gtmCu('gtm'), $gtmCu('gtm2'), ['cheie' => 'Rau-x'] + $gtagCu('x', 'statistics')]);
$activeM = Urmarire::active($vm, ['gtag' => 'GT-PROBA1', 'gtag_ads' => 'AW-12345', 'gtm' => 'GTM-PROBA3']);
$verifica('urmarire, mai multe gtag: trei gtag cu chei diferite și un gtm trec; aceeași cheie de două ori, al doilea gtm și o cheie greșită: scoase, cu problema lor; '
    . 'id-urile după cheie (fără id în privat: inactiv); cheia în ax-date',
    count($vm) === 4 && $pm === [] && count($vm2) === 2 && count($pm2) === 3 && count($activeM) === 3
    && array_column($activeM, 'id') === ['GT-PROBA1', 'AW-12345', 'GTM-PROBA3'] && array_column((array) Urmarire::date($activeM), 'cheie') === ['gtag', 'gtag_ads', 'gtm']
    && Urmarire::areGtag($activeM) && !Urmarire::areGtag(Urmarire::active($vm, ['gtm' => 'GTM-PROBA3'])), json_encode([$pm, $pm2, $activeM]));
// Evenimentele magazinului (pista F): în ax-date doar cu trackere active și doar când cererea le dă (paginile fără cache).
$ev = [['name' => 'purchase', 'params' => ['transaction_id' => '1001', 'currency' => 'RON', 'value' => 150, 'items' => [['item_id' => '77', 'item_name' => 'Atelier <probă>', 'price' => 150, 'quantity' => 1]]]]];
$randeazaEv = static fn (array $cerere): string => CadruCapturat::randeaza(['html_atribute' => '', 'cap_html' => '<script type="application/json" id="ax-date">{{ax:date}}</script>',
    'body_atribute' => '', 'inainte' => '', 'dupa' => '</body>', 'date_pagina' => (object) ['file' => []], 'date_reteta' => ['file' => ['lista', ['pagina']]]], '', [],
    ['cale' => '/', 'nonce' => 'abcdef0123', 'an' => '2026'] + $cerere);
$cuEv = $randeazaEv(['urmarire' => $dateU, 'urmarire_evenimente' => $ev]);
$verifica('ax-date: ax_urmarire_ev (evenimentele magazinului) doar cu trackere active și doar când cererea le dă; numele produsului scăpat în JSON (fără „<”)',
    str_contains($cuEv, '"ax_urmarire_ev":[{"name":"purchase"') && !str_contains($cuEv, 'Atelier <probă>')
    && !str_contains($randeazaEv(['urmarire' => [], 'urmarire_evenimente' => $ev]), 'ax_urmarire_ev')
    && !str_contains($randeazaEv(['urmarire' => $dateU]), 'ax_urmarire_ev'), substr($cuEv, 0, 600));
$verifica('import: cheia ax_urmarire_ev nu e o cheie a capturii', !in_array(Urmarire::CHEIE_EVENIMENTE, \App\Support\HtmlCapturat\SchemaDivi4::CHEI_AX_DATE, true));
// Pista F: acordul din bannerul Complianz capturat ajunge și la server (sursa comenzii, clicul pe reclamă), doar pe un site capturat.
$cookieInainte = $_COOKIE;
\App\Support\DateSite::reseteaza(dirname(__DIR__, 2) . '/site-uri/pensiune');
Tema::reseteaza();
$_COOKIE = ['cmplz_statistics' => 'allow', 'cmplz_marketing' => 'deny'];
$cmplzSt = [\App\Support\CookieConsent::permite('statistici'), \App\Support\CookieConsent::permite('marketing'), \App\Support\CookieConsent::permite('extern')];
$_COOKIE = ['cmplz_statistics' => 'deny', 'cmplz_marketing' => 'allow'];
$cmplzMk = [\App\Support\CookieConsent::permite('statistici'), \App\Support\CookieConsent::permite('marketing'), \App\Support\CookieConsent::permite('extern')];
$_COOKIE = [];
$cmplzNimic = \App\Support\CookieConsent::permite('statistici');
$_COOKIE = ['cmplz_statistics' => 'allow', \App\Support\CookieConsent::nume() => \App\Support\CookieConsent::valoare([])];
$cmplzNucleu = \App\Support\CookieConsent::permite('statistici');
$faraCadru = $lucru . '/pachet-necapturat';
@mkdir($faraCadru . '/tema', 0777, true);
file_put_contents($faraCadru . '/tema/tema.json', '{"cadru": ""}');
\App\Support\DateSite::reseteaza($faraCadru);
Tema::reseteaza();
$_COOKIE = ['cmplz_statistics' => 'allow'];
$cmplzNecapturat = \App\Support\CookieConsent::permite('statistici');
$_COOKIE = $cookieInainte;
\App\Support\DateSite::reseteaza(null);
Tema::reseteaza();
$verifica('consimțământul pe server pe un site capturat: cmplz_statistics=allow → statistici; cmplz_marketing=allow → marketing și extern; fără alegere: nimic; '
    . 'cookie-ul bannerului nucleului are întâietate; pe un site necapturat, cookie-urile Complianz nu contează',
    $cmplzSt === [true, false, false] && $cmplzMk === [false, true, true] && $cmplzNimic === false && $cmplzNucleu === false && $cmplzNecapturat === false,
    json_encode([$cmplzSt, $cmplzMk, $cmplzNimic, $cmplzNucleu, $cmplzNecapturat]));
$cuManager = '<body><div id="cmplz-manage-consent-container" class="cmplz-manage-consent-container"></div></body>';
$verifica('șablonul managerului: bannerul într-un <template> înainte de </body>, doar pe pagina cu containerul; niciodată cu „</template” în el',
    CadruCapturat::puneSablonManager($cuManager, '<div id="cmplz-cookiebanner-container">B</div>')
        === '<body><div id="cmplz-manage-consent-container" class="cmplz-manage-consent-container"></div><template id="ax-cmplz-sablon"><div id="cmplz-cookiebanner-container">B</div></template></body>'
    && CadruCapturat::puneSablonManager('<body><p>x</p></body>', 'B') === '<body><p>x</p></body>'
    && CadruCapturat::puneSablonManager($cuManager, '</template><script>x</script>') === $cuManager && CadruCapturat::puneSablonManager($cuManager, '') === $cuManager);
[$tv, $tp] = Tema::valideaza(json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/site-uri/pensiune/tema/tema.json'), true), dirname(__DIR__, 2) . '/site-uri/pensiune');
$verifica('pachetul pensiune: trackerele declarate (gtag, gtm, clarity) trec de verificare, fără identificatoare în pachet', $tp === [] && array_column($tv['urmarire'], 'fel') === ['gtag', 'gtm', 'clarity']
    && !preg_match('/\b(?:GT|GTM|G)-[A-Z0-9]{6,}\b/', (string) file_get_contents(dirname(__DIR__, 2) . '/site-uri/pensiune/tema/tema.json')), implode('; ', $tp));

$db->exec("UPDATE pagini_capturate SET dupa = CONCAT(dupa, '{{ax:necunoscut}}') WHERE cheie = 'pagina:103'");
$r500 = $cerere($port, '/contact/');
$verifica('un jeton necunoscut în document: 500, fără nimic din pagină', $r500['cod'] === 500 && !str_contains($r500['corp'], 'et_pb_section') && !str_contains($r500['corp'], '{{ax:'),
    $r500['cod'] . ' ' . substr($r500['corp'], 0, 200));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 3. CSP-ul site-ului: același la fiecare cerere și pe orice gazdă; nosniff; Report-Only pe copia de verificare');
$r2 = $cerere($port, '/camere/');
$rGazda = $cerere($port, '/camere/', ['Host: alt.example.test']);
$verifica('politica: aceeași la prima cerere, la a doua și cu alt Host, cu sursa în plus din tema.json', ($raspunsuri['/camere/']['antete']['content-security-policy'] ?? '') === $politica
    && ($r2['antete']['content-security-policy'] ?? '') === $politica && ($rGazda['antete']['content-security-policy'] ?? '') === $politica
    && str_contains($politica, 'img-src \'self\' data: https://poze.example.test/p/') && str_contains($politica, "frame-ancestors 'self'")
    && !str_contains($politica, 'unsafe-eval') && !preg_match("/script-src[^;]*'unsafe-inline'/", $politica), $politica . ' | ' . json_encode($r2['antete']));
$verifica('nosniff pe pagini, pe 404, pe embed și pe /health', ($raspunsuri['/camere/']['antete']['x-content-type-options'] ?? '') === 'nosniff'
    && ($r404['antete']['x-content-type-options'] ?? '') === 'nosniff' && ($rEmbed['antete']['x-content-type-options'] ?? '') === 'nosniff'
    && ($cerere($port, '/health')['antete']['x-content-type-options'] ?? '') === 'nosniff');
// Recenzia 2, R2-2: politica site-ului doar pe cadrul capturat; adminul, logarea și celelalte pagini ale CMS-ului își rulează scripturile.
$fara22 = [];
foreach (['/admin/login', '/admin', '/admin/pages/1/edit', '/health'] as $c22) {
    if (isset($cerere($port, $c22)['antete']['content-security-policy'])) {
        $fara22[] = $c22;
    }
}
$verifica('CSP-ul site-ului nu pleacă pe paginile CMS-ului (adminul, logarea, /health, API-ul); pleacă pe pagini, pe 404 și pe embed',
    $fara22 === [] && isset($raspunsuri['/camere/']['antete']['content-security-policy']) && isset($r404['antete']['content-security-policy'])
    && isset($rEmbed['antete']['content-security-policy']), implode(', ', $fara22));
// Recenzia 3, R2-N1: fiecare tipar de rută GET înregistrat, cerut pe cadrul capturat (parametrii cu o valoare de probă): orice
// răspuns al cărui corp e un document capturat (ax-date) are politica site-ului; adminul n-o are.
$ruter = new \App\Http\Router();
(require $radacina . '/src/Http/rute.php')($ruter);
$faraCsp = [];
$admineCuCsp = [];
$verificate = 0;
foreach ($ruter->rute() as $ruta) {
    if (strtoupper((string) ($ruta['metoda'] ?? $ruta['method'] ?? 'GET')) !== 'GET') {
        continue;
    }
    $cale = (string) preg_replace('/\{[^}]*\*\}/', 'proba/x', (string) ($ruta['tipar'] ?? $ruta['pattern'] ?? ''));
    $cale = (string) preg_replace('/\{[^}]+\}/', '1', $cale);
    if ($cale === '' || $cale[0] !== '/') {
        continue;
    }
    $r = $cerere($port, $cale);
    $verificate++;
    $esteDoc = str_contains($r['corp'], 'id="ax-date"');
    if ($esteDoc && !isset($r['antete']['content-security-policy'])) {
        $faraCsp[] = $cale . ' (' . $r['cod'] . ')';
    }
    if (str_starts_with($cale, '/admin') && !$esteDoc && isset($r['antete']['content-security-policy'])) {
        $admineCuCsp[] = $cale;
    }
}
$verifica('fiecare rută GET (' . $verificate . ' de tipare): un document capturat are mereu CSP-ul site-ului (și pe căile rutelor CMS-ului fără răspuns); adminul, niciodată',
    $verificate > 50 && $faraCsp === [] && $admineCuCsp === [], 'fără CSP: ' . implode(', ', array_slice($faraCsp, 0, 8)) . ' | admin cu CSP: ' . implode(', ', array_slice($admineCuCsp, 0, 5)));
// Recenzia 2, R2-2, în Chromium: editorul unei pagini și galeria din admin, după logare, fără nicio încălcare CSP.
$idPagina = (int) $db->query('SELECT id FROM pages ORDER BY id LIMIT 1')->fetchColumn();
$envNode = ['CMS_DEV_URL=http://127.0.0.1:' . $port, 'CMS_DEV_ADMIN_EMAIL=' . (string) getenv('ADMIN_DEFAULT_EMAIL'), 'CMS_DEV_PAROLA=' . (string) getenv('ADMIN_DEFAULT_PASSWORD'),
    'CMS_DEV_PAGINA=' . $idPagina, 'PLAYWRIGHT_BROWSERS_PATH=' . (getenv('PLAYWRIGHT_BROWSERS_PATH') ?: '/opt/pw-browsers'),
    'NODE_PATH=' . (getenv('NODE_PATH') ?: '/opt/node22/lib/node_modules'), 'NO_PROXY=*', 'no_proxy=*'];
$iesireNode = [];
exec('env -u http_proxy -u https_proxy -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u all_proxy ' . implode(' ', array_map('escapeshellarg', $envNode))
    . ' node ' . escapeshellarg(__DIR__ . '/capturat-admin-csp.cjs') . ' 2>&1', $iesireNode, $codNode);
$rezNode = json_decode((string) end($iesireNode), true);
$adminOk = is_array($rezNode) && count($rezNode) === 2;
foreach (is_array($rezNode) ? $rezNode : [] as $x) {
    $adminOk = $adminOk && ($x['logat'] ?? false) && ($x['status'] ?? 0) === 200 && ($x['incalcari'] ?? 1) === 0 && ($x['csp'] ?? 'x') === '' && ($x['inline'] ?? 0) > 0;
}
$verifica('Chromium: editorul paginii și galeria din admin, pe cadrul capturat, rulează scripturile inline (0 încălcări CSP, fără politica site-ului)',
    $adminOk, implode("\n", array_slice($iesireNode, -3)));
$portR = $port + 2;
$verifica('serverul cu csp.mod = raport pornește', $pornesteServer($portR, $lucru . '/pachet-raport', $lucru . '/site-raport'));
$rR = $cerere($portR, '/camere/');
$verifica('csp.mod = raport: Content-Security-Policy-Report-Only, nu politica aplicată', isset($rR['antete']['content-security-policy-report-only'])
    && !isset($rR['antete']['content-security-policy']) && $rR['cod'] === 200, json_encode($rR['antete']));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 4. Fără cadru: paginile ies prin layout-ul nucleului, fără CSP, ca înainte');
$portF = $port + 1;
$verifica('serverul fără tema.json pornește', $pornesteServer($portF, $lucru . '/pachet-fara', $lucru . '/site-fara'));
$rF = $cerere($portF, '/camere/');
$verifica('fără cadru: /camere/ prin layout-ul nucleului, fără CSP și fără nosniff', $rF['cod'] === 200 && str_contains($rF['corp'], 'site-container')
    && !isset($rF['antete']['content-security-policy']) && !isset($rF['antete']['x-content-type-options']), $rF['cod'] . ' ' . json_encode($rF['antete']));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 6. P1 după import (scripts/verifica-randare.php --capturat), /health');
// Docroot-ul e cel al codului (public/, cu runtime-ul compat), ca pe serverul testului.
$p1 = static function (array $arg) use ($radacina, $lucru, $baza): array {
    $p = proc_open(array_merge([$radacina . '/tools/dev/php.sh', 'scripts/verifica-randare.php', '--capturat'], $arg),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina, array_merge(getenv(), ['CMS_DEV_DB' => $baza, 'SITE_DATE_DOSAR' => $lucru . '/pachet']));
    $out = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
    fclose($pipe[1]);
    fclose($pipe[2]);
    return [proc_close($p), $out];
};
[$c1, $o1] = $p1([]);
$verifica('cu un jeton necunoscut în document: cod 1, documentul nu se randează', $c1 === 1 && str_contains($o1, 'pagina:103: nu se randează'), $o1);
$db->exec("UPDATE pagini_capturate SET dupa = REPLACE(dupa, '{{ax:necunoscut}}', '') WHERE cheie = 'pagina:103'");
[$c2, $o2] = $p1([]);
$verifica('fără nicio schimbare: cod 0, fiecare document la fel ca amprenta aprobată la import', $c2 === 0 && substr_count($o2, 'la fel') === 5, $o2);
$db->exec("UPDATE pagini_capturate SET cap_html = REPLACE(cap_html, '<title>', '<title>Editat: ') WHERE cheie = 'pagina:102'");
[$c3, $o3] = $p1([]);
[$c4, $o4] = $p1(['--aproba=' . $paginiId['pagina:102']]);
[$c5, $o5] = $p1([]);
$verifica('o editare: cod 1 (diferă de amprenta aprobată); --aproba=<pagina> o aprobă; apoi cod 0', $c3 === 1 && str_contains($o3, 'pagina:102: randarea')
    && $c4 === 0 && str_contains($o4, 'aprobat   pagina:102') && $c5 === 0, $o3 . $o4 . $o5);
$db->exec("UPDATE pagini_capturate SET dupa = CONCAT('<script>alert(1)</script>', dupa) WHERE cheie = 'pagina:101'");
[$c6, $o6] = $p1(['--aproba-toate']);
$verifica('un script nepermis în ieșire: NU și la aprobare (cod 1)', $c6 === 1 && str_contains($o6, 'pagina:101: script nepermis în ieșire: <script>'), $o6);
$verifica('/health pe cadrul capturat: rândul „capturat:” (manifestul capturii, sau „lipsa”)', preg_match('/^capturat: (?:[0-9a-f]{12}|lipsa)$/m', $cerere($port, '/health')['corp']) === 1
    && !str_contains($cerere($portF, '/health')['corp'], 'capturat:'));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 7. Răspunsurile înghețate (pasul 9a): robots, sitemap-ul, din captură, înaintea rutelor nucleului');
$robots = $cerere($port, '/robots.txt');
$robotsCapturat = (string) file_get_contents($lucru . '/captura/brut/' . hash('sha256', $url . '/robots.txt') . '/chrome-win-1.corp');
$verifica('/robots.txt: corpul capturat, octet cu octet, cu tipul lui; fără content-encoding', $robots['cod'] === 200 && $robots['corp'] === $robotsCapturat
    && str_starts_with($robots['antete']['content-type'] ?? '', 'text/plain') && !isset($robots['antete']['content-encoding'])
    && ($robots['antete']['x-content-type-options'] ?? '') === 'nosniff', json_encode($robots['antete']) . ' ' . $robots['corp']);
$harta = $cerere($port, '/sitemap.xml');
$verifica('răspunsurile înghețate au CSP-ul site-ului și nicio sesiune (fără Set-Cookie; recenzia 2, R2-2 și R2-5)',
    isset($robots['antete']['content-security-policy']) && !isset($robots['antete']['set-cookie']));
$verifica('Location: doar o cale strict relativă (recenzia 2, R2-4); TAB, CR, LF, spațiu, „//”, „/\\”, „\\” refuzate',
    \App\Support\RaspunsuriInghetate::locatieSigura('/camere/') && \App\Support\RaspunsuriInghetate::locatieSigura('/?p=1')
    && !\App\Support\RaspunsuriInghetate::locatieSigura("/\t/rau.example/x") && !\App\Support\RaspunsuriInghetate::locatieSigura('//rau.example/x')
    && !\App\Support\RaspunsuriInghetate::locatieSigura('/\\rau.example/x') && !\App\Support\RaspunsuriInghetate::locatieSigura("/a\r\nSet-Cookie: x")
    && !\App\Support\RaspunsuriInghetate::locatieSigura('/a b') && !\App\Support\RaspunsuriInghetate::locatieSigura('https://rau.example/'));
$verifica('un răspuns înghețat pe o cale a CMS-ului (admin, login, health, API) e o ciocnire (NU la import, sărit la servire); robots, sitemap-urile, fluxurile, oEmbed nu',
    \App\Support\RaspunsuriInghetate::coliziune('/admin') !== null && \App\Support\RaspunsuriInghetate::coliziune('/admin/login') !== null
    && \App\Support\RaspunsuriInghetate::coliziune('/health') !== null && \App\Support\RaspunsuriInghetate::coliziune('/assets/x.css') !== null
    && \App\Support\RaspunsuriInghetate::coliziune('/robots.txt') === null && \App\Support\RaspunsuriInghetate::coliziune('/page-sitemap.xml') === null
    && \App\Support\RaspunsuriInghetate::coliziune('/feed/') === null && \App\Support\RaspunsuriInghetate::coliziune('/wp-json/oembed/1.0/embed') === null
    && \App\Support\RaspunsuriInghetate::coliziune('/camere/') === null);
$verifica('/sitemap.xml: cel capturat (cu adresele site-ului), nu sitemap-ul generat', $harta['cod'] === 200 && str_contains($harta['corp'], '<loc>' . $url . '/camere/</loc>')
    && str_starts_with($harta['antete']['content-type'] ?? '', 'text/xml'), substr($harta['corp'], 0, 200));
$c = curl_init('http://127.0.0.1:' . $port . '/robots.txt');
curl_setopt_array($c, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_NOPROXY => '*', CURLOPT_PROXY => '']);
$corpHead = (string) curl_exec($c);
$codHead = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
curl_close($c);
$verifica('HEAD /robots.txt: 200, fără corp', $codHead === 200 && $corpHead === '');
$robotsF = $cerere($portF, '/robots.txt');
$verifica('fără cadru: /robots.txt e al nucleului, nu cel capturat', $robotsF['cod'] === 200 && $robotsF['corp'] !== $robotsCapturat);
// VC-URL-024: niciun flux neînghețat și nicio ghicire pe cadrul capturat: 404-ul capturat, fără redirecționare.
$fara024 = [];
foreach (['/evenimente/feed/', '/camere/feed/', '/feed/rss2/', '/cam/', '/au/', '/h/'] as $c024) {
    $r024 = $cerere($port, $c024);
    if ($r024['cod'] !== 404 || isset($r024['antete']['location'])) {
        $fara024[] = $c024 . ' → ' . $r024['cod'] . ' ' . ($r024['antete']['location'] ?? '');
    }
}
$ghicitFara = $cerere($portF, '/cam/');
$verifica('VC-URL-024: fluxurile neînghețate și ghicirile pe prefix (/cam/, /au/, /h/) dau 404, fără Location; fără cadru, ghicirea merge ca înainte',
    $fara024 === [] && $ghicitFara['cod'] === 301 && str_ends_with($ghicitFara['antete']['location'] ?? '', '/camere/'), implode('; ', $fara024) . ' | ' . $ghicitFara['cod']);
// Fișierele de la rădăcină copiate de captură sub capturat/radacina/ (docroot-ul serverului de test e public/ al codului).
$dosarRad = $radacina . '/public/capturat/radacina';
$radNou = !is_dir($radacina . '/public/capturat');
register_shutdown_function(static function () use ($radacina, $radNou): void {
    if ($radNou) {
        exec('rm -rf ' . escapeshellarg($radacina . '/public/capturat'));
    }
});
@mkdir($dosarRad . '/wp-admin/images', 0755, true);
@mkdir($dosarRad . '/assets', 0755, true);
file_put_contents($dosarRad . '/favicon.ico', "\x00\x00\x01\x00proba");
file_put_contents($dosarRad . '/logo-proba.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>');
file_put_contents($dosarRad . '/wp-admin/images/proba.png', "\x89PNG\r\n\x1a\nproba");
file_put_contents($dosarRad . '/assets/ciocnire-proba.png', "\x89PNG\r\n\x1a\nciocnire");
file_put_contents($dosarRad . '/.ascuns.png', "\x89PNG\r\n\x1a\nascuns");
file_put_contents($dosarRad . '/scriptul.js', 'alert(1)');
$ico = $cerere($port, '/favicon.ico');
$svg = $cerere($port, '/logo-proba.svg');
$png = $cerere($port, '/wp-admin/images/proba.png');
$verifica('capturat/radacina: /favicon.ico și o poză sub wp-admin/images la adresa lor, octet cu octet, cu tipul fix și nosniff',
    $ico['cod'] === 200 && $ico['corp'] === "\x00\x00\x01\x00proba" && ($ico['antete']['content-type'] ?? '') === 'image/x-icon'
    && ($ico['antete']['x-content-type-options'] ?? '') === 'nosniff' && $png['cod'] === 200 && ($png['antete']['content-type'] ?? '') === 'image/png',
    json_encode([$ico['cod'], $ico['antete'], $png['cod']]));
$verifica('capturat/radacina: un SVG are CSP: sandbox în locul politicii site-ului', $svg['cod'] === 200 && ($svg['antete']['content-security-policy'] ?? '') === 'sandbox'
    && ($svg['antete']['content-type'] ?? '') === 'image/svg+xml', json_encode($svg['antete']));
$ciocnire = $cerere($port, '/assets/ciocnire-proba.png');
$ascuns = $cerere($port, '/.ascuns.png');
$js = $cerere($port, '/scriptul.js');
$urcare = $cerere($port, '/wp-admin/images/../../favicon.ico');
$faraRad = $cerere($portF, '/favicon.ico');
$verifica('capturat/radacina: nimic peste un dosar al CMS-ului (/assets/…), niciun fișier ascuns, niciun .js, nicio urcare cu „..”; fără cadru, nimic',
    $ciocnire['corp'] !== "\x89PNG\r\n\x1a\nciocnire" && $ascuns['corp'] !== "\x89PNG\r\n\x1a\nascuns" && $js['corp'] !== 'alert(1)'
    && $urcare['corp'] !== "\x00\x00\x01\x00proba" && $faraRad['corp'] !== "\x00\x00\x01\x00proba",
    json_encode([$ciocnire['cod'], $ascuns['cod'], $js['cod'], $urcare['cod'], $faraRad['cod']]));
// Diagnosticul fișierelor manifestului: copiile la calea publicată, cu sha256-ul lor; cele necopiate intenționat (cu motivul), doar numărate.
$verifica('diagnostic --capturat: copiate = la calea publicată (și capturat/radacina/) cu sha256-ul lor; necopiate cu motiv (.js, SVG refuzat) nu lipsesc; '
    . 'fără copie și fără motiv, o copie lipsă sau schimbată — NU', (static function () use ($lucru): bool {
    $dr = $lucru . '/docroot-diagnostic';
    exec('rm -rf ' . escapeshellarg($dr));
    @mkdir($dr . '/wp-content/themes/t', 0770, true);
    @mkdir($dr . '/capturat/radacina', 0770, true);
    file_put_contents($dr . '/wp-content/themes/t/a.css', 'p{}');
    file_put_contents($dr . '/capturat/radacina/favicon.ico', 'ico');
    file_put_contents($dr . '/wp-content/themes/t/b.css', 'schimbat');
    $sha = static fn (string $t): string => hash('sha256', $t);
    $f = static fn (string $cale, array $x): array => ['cale' => $cale, 'sha256' => str_repeat('0', 64)] + $x;
    $bune = ['fisiere' => [
        $f('/wp-content/themes/t/a.css', ['publicat' => '/wp-content/themes/t/a.css', 'sha256_publicat' => $sha('p{}')]),
        $f('/favicon.ico', ['publicat' => '/capturat/radacina/favicon.ico', 'sha256_publicat' => $sha('ico')]),
        $f('/wp-content/plugins/p/x.js', ['publicat' => '/wp-content/plugins/p/x.js', 'sha256_publicat' => null, 'necopiat' => 'tip nepermis: .js']),
        $f('/wp-includes/js/m/c.svg', ['publicat' => '/wp-includes/js/m/c.svg', 'sha256_publicat' => null, 'necopiat' => 'SVG refuzat de SvgSigur (element nepermis: <style>)']),
    ]];
    $r = \App\Support\CadruCapturat::verificaFisiereManifest($bune, $dr);
    $rele = ['fisiere' => [
        $f('/wp-content/themes/t/lipsa.css', ['publicat' => '/wp-content/themes/t/lipsa.css', 'sha256_publicat' => null]),
        $f('/wp-content/themes/t/c.css', ['publicat' => '/wp-content/themes/t/c.css', 'sha256_publicat' => $sha('c')]),
        $f('/wp-content/themes/t/b.css', ['publicat' => '/wp-content/themes/t/b.css', 'sha256_publicat' => $sha('b')]),
        $f('/wp-content/themes/t/gol.css', ['publicat' => '/wp-content/themes/t/gol.css', 'sha256_publicat' => null, 'necopiat' => ' ']),
        $f('/../x.css', []),
    ]];
    $q = \App\Support\CadruCapturat::verificaFisiereManifest($rele, $dr);
    exec('rm -rf ' . escapeshellarg($dr));
    return $r === ['verificate' => 2, 'necopiate' => 2, 'probleme' => []] && $q['necopiate'] === 0 && count($q['probleme']) === 5
        && in_array('lipsește /wp-content/themes/t/lipsa.css', $q['probleme'], true) && in_array('lipsește /wp-content/themes/t/c.css', $q['probleme'], true)
        && in_array('alt sha256 decât în manifest: /wp-content/themes/t/b.css', $q['probleme'], true)
        && in_array('lipsește /wp-content/themes/t/gol.css', $q['probleme'], true) && in_array('manifest: o intrare fără cale bună', $q['probleme'], true);
})());
$verifica('capturat/radacina: coliziunile ies la diagnostic (NU)', (static function (): bool {
    $c = \App\Support\RadacinaCapturata::coliziuni();
    return count($c) === 1 && str_contains($c[0], '/assets/ciocnire-proba.png');
})());

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 8. Rapoartele CSP (pasul 9a): /_andaxi/raport, înaintea sesiunii, numărători pe zi, nimic despre vizitator');
/** @return array{cod: int, antete: array<string, string>, corp: string} */
$trimite = static function (int $port, string $tip, string $corp, string $cale = '/_andaxi/raport'): array {
    $c = curl_init('http://127.0.0.1:' . $port . $cale);
    $primite = [];
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $corp, CURLOPT_NOPROXY => '*', CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Content-Type: ' . $tip], CURLOPT_HEADERFUNCTION => static function ($c, string $linie) use (&$primite): int {
            if (str_contains($linie, ':')) {
                [$n, $v] = explode(':', $linie, 2);
                $primite[strtolower(trim($n))][] = trim($v);
            }
            return strlen($linie);
        }]);
    $r = (string) curl_exec($c);
    $cod = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    return ['cod' => $cod, 'antete' => array_map(static fn (array $v): string => implode(', ', $v), $primite), 'corp' => $r];
};
$db->exec('DELETE FROM rapoarte_csp');
$raportVechi = (string) json_encode(['csp-report' => ['document-uri' => $url . '/camere/?email=cineva&x=1', 'violated-directive' => 'script-src-elem',
    'effective-directive' => 'script-src-elem', 'blocked-uri' => 'https://terta.example.test/s.js?id=123', 'source-file' => $url . '/camere/?a=b', 'line-number' => 12]]);
$rV = $trimite($port, 'application/csp-report', $raportVechi);
$trimite($port, 'application/csp-report; charset=utf-8', $raportVechi);
$randuri = $db->query('SELECT document, directiva, blocat, sursa, linie, numar FROM rapoarte_csp')->fetchAll(PDO::FETCH_ASSOC);
$verifica('application/csp-report: 204, fără corp, fără cookie, no-store; un rând cu numărul 2', $rV['cod'] === 204 && $rV['corp'] === ''
    && !isset($rV['antete']['set-cookie']) && str_contains($rV['antete']['cache-control'] ?? '', 'no-store') && count($randuri) === 1
    && (int) $randuri[0]['numar'] === 2, json_encode([$rV, $randuri]));
$verifica('cele cinci câmpuri fără query: calea documentului, directiva, adresa blocată, sursa, linia', array_map('strval', $randuri[0] ?? []) === ['document' => '/camere/',
    'directiva' => 'script-src-elem', 'blocat' => 'https://terta.example.test/s.js', 'sursa' => $url . '/camere/', 'linie' => '12', 'numar' => '2'], json_encode($randuri));
$rN = $trimite($port, 'application/reports+json', (string) json_encode([
    ['type' => 'csp-violation', 'body' => ['documentURL' => $url . '/', 'effectiveDirective' => 'img-src', 'blockedURL' => 'data:image/png;base64,AAAA', 'lineNumber' => 0]],
    ['type' => 'csp-violation', 'body' => ['documentURL' => $url . '/', 'effectiveDirective' => 'script-src', 'blockedURL' => 'inline', 'sourceFile' => $url . '/', 'lineNumber' => 3]],
    ['type' => 'deprecation', 'body' => ['id' => 'x']],
]));
$noi = $db->query("SELECT directiva, blocat FROM rapoarte_csp WHERE document = '/' ORDER BY directiva")->fetchAll(PDO::FETCH_NUM);
$verifica('application/reports+json: 204; doar rapoartele csp-violation; data: rămâne doar schema, inline rămâne cuvântul', $rN['cod'] === 204
    && $noi === [['img-src', 'data'], ['script-src', 'inline']], json_encode([$rN['cod'], $noi]));
$total = (int) $db->query('SELECT SUM(numar) FROM rapoarte_csp')->fetchColumn();
$coduri = [
    'tip' => $trimite($port, 'application/json', $raportVechi)['cod'],
    'mare' => $trimite($port, 'application/csp-report', '{"csp-report": {"document-uri": "' . str_repeat('a', 9000) . '"}}')['cod'],
    'stricat' => $trimite($port, 'application/csp-report', '{"csp-report": ')['cod'],
    'fara-raport' => $trimite($port, 'application/reports+json', '[{"type": "deprecation", "body": {}}]')['cod'],
];
$verifica('alt tip 415, peste 8 KB 413, JSON stricat 400, niciun raport CSP 400; nimic numărat', $coduri === ['tip' => 415, 'mare' => 413, 'stricat' => 400, 'fara-raport' => 400]
    && (int) $db->query('SELECT SUM(numar) FROM rapoarte_csp')->fetchColumn() === $total, json_encode($coduri));
$get = $cerere($port, '/_andaxi/raport');
$fara = $trimite($portF, 'application/csp-report', $raportVechi);
$verifica('GET pe adresa raportului nu e raport (404); fără cadru, POST-ul nu e interceptat și nu numără nimic', $get['cod'] === 404 && $fara['cod'] !== 204
    && (int) $db->query('SELECT SUM(numar) FROM rapoarte_csp')->fetchColumn() === $total, $get['cod'] . ' ' . $fara['cod']);
$lung = RaportCsp::citeste('application/csp-report', (string) json_encode(['csp-report' => ['document-uri' => 'https://x.test/' . str_repeat('ă', 300) . "\x01",
    'effective-directive' => '<b>rău</b>', 'blocked-uri' => 'javascript:alert(1)', 'line-number' => '9']]));
$verifica('câmpurile: tăiate la 200 de caractere, fără caractere de control; o directivă nevalidă goală; javascript: doar schema; linia doar întreg',
    $lung !== null && mb_strlen($lung[0]['document']) === 200 && !str_contains($lung[0]['document'], "\x01") && $lung[0]['directiva'] === ''
    && $lung[0]['blocat'] === 'javascript' && $lung[0]['linie'] === 0, json_encode($lung));
// Cel mult MAX_RANDURI_ZI rânduri pe zi: restul pe rândul „altele” (pe o zi de probă, ca să nu atingă rândurile de mai sus).
$ziProba = strtotime('2026-01-15 12:00:00');
for ($i = 0; $i <= RaportCsp::MAX_RANDURI_ZI + 2; $i++) {
    RaportCsp::primeste($db, 'application/csp-report', (string) json_encode(['csp-report' => ['document-uri' => $url . '/p' . $i . '/', 'effective-directive' => 'img-src']]), $ziProba);
}
$peZi = (int) $db->query("SELECT COUNT(*) FROM rapoarte_csp WHERE zi = '2026-01-15'")->fetchColumn();
$altele = (int) $db->query("SELECT numar FROM rapoarte_csp WHERE zi = '2026-01-15' AND directiva = 'altele'")->fetchColumn();
$verifica('cel mult ' . RaportCsp::MAX_RANDURI_ZI . ' rânduri pe zi, restul numărate pe „altele”', $peZi === RaportCsp::MAX_RANDURI_ZI + 1 && $altele === 3, $peZi . ' ' . $altele);
RaportCsp::primeste($db, 'application/csp-report', $raportVechi, $ziProba + (RaportCsp::PASTREAZA_ZILE + 1) * 86400);
$verifica('rândurile mai vechi de ' . RaportCsp::PASTREAZA_ZILE . ' de zile se șterg', (int) $db->query("SELECT COUNT(*) FROM rapoarte_csp WHERE zi = '2026-01-15'")->fetchColumn() === 0);
// Ziua PHP-ului (fusul aplicației), nu CURDATE() al serverului bazei: aproape de miezul nopții pot fi zile diferite.
// Recenzia 2, R2-3: nicio adresă IP și niciun agent scrise (nici în register_submit_logs); găleata zilei, cu sare, expiră; plafonul zilei.
$galeti = $lucru . '/galeti-csp';
$t0 = strtotime('2026-03-10 12:00:00');
$okuri = 0;
for ($i = 0; $i <= RaportCsp::BUGET; $i++) {
    $okuri += RaportCsp::inGaleata('203.0.113.7', $t0, $galeti) ? 1 : 0;
}
$altul = RaportCsp::inGaleata('203.0.113.8', $t0, $galeti);
$maine = RaportCsp::inGaleata('203.0.113.7', $t0 + 86400, $galeti);
$numeGaleti = (string) @file_get_contents($galeti . '/2026-03-11.json');
// Recenzia 3, R2-N2: o rețea IPv6 /64 e o singură găleată (altă adresă din același /64 nu primește buget nou); un singur fișier pe zi.
for ($i = 0; $i < RaportCsp::BUGET; $i++) {
    RaportCsp::inGaleata('2001:db8:1:2::' . dechex($i + 1), $t0 + 86400, $galeti);
}
$v6 = RaportCsp::inGaleata('2001:db8:1:2:ffff::1', $t0 + 86400, $galeti);
$v6alt = RaportCsp::inGaleata('2001:db8:1:3::1', $t0 + 86400, $galeti);
$fisiere = array_map('basename', glob($galeti . '/*') ?: []);
$verifica('rapoartele CSP: fără APP_KEY, numele gălețile vin dintr-un secret aleator scris o dată (niciodată o cheie fixă)', (static function (): bool {
    $d = sys_get_temp_dir() . '/raport-csp-secret-' . getmypid();
    $env = getenv('APP_KEY');
    putenv('APP_KEY=');
    $_ENV['APP_KEY'] = '';
    $ok1 = \App\Support\RaportCsp::inGaleata('198.51.100.9', time(), $d);
    $s1 = (string) @file_get_contents($d . '/secret');
    \App\Support\RaportCsp::inGaleata('198.51.100.9', time(), $d);
    $s2 = (string) @file_get_contents($d . '/secret');
    if ($env !== false) {
        putenv('APP_KEY=' . $env);
        $_ENV['APP_KEY'] = $env;
    } else {
        unset($_ENV['APP_KEY']);
    }
    exec('rm -rf ' . escapeshellarg($d));
    return $ok1 && strlen($s1) === 64 && $s1 === $s2 && !str_contains((string) file_get_contents(__DIR__ . '/../../src/Support/RaportCsp.php'), 'fara-cheie');
})());
$verifica('rapoartele CSP: găleata pe zi și pe rețea (BUGET, apoi refuz; un /64 e o găleată), alt vizitator separat, a doua zi de la capăt, ziua trecută ștearsă, un fișier pe zi, numele găleții nu e adresa',
    $okuri === RaportCsp::BUGET && $altul && $maine && !is_file($galeti . '/2026-03-10.json') && !str_contains($numeGaleti, '203.0.113')
    && !$v6 && $v6alt && count(array_filter($fisiere, static fn (string $f): bool => str_ends_with($f, '.json'))) === 1, $okuri . ' ' . implode(',', $fisiere));
$db->prepare("INSERT INTO rapoarte_csp (zi, cheie, directiva, numar, ultimul_la) VALUES ('2026-03-11', ?, 'img-src', ?, '2026-03-11 10:00:00')")
    ->execute([str_repeat('c', 64), RaportCsp::MAX_PE_ZI]);
$codPlafon = RaportCsp::primeste($db, 'application/csp-report', $raportVechi, strtotime('2026-03-11 12:00:00'));
$randuriPlafon = (int) $db->query("SELECT COUNT(*) FROM rapoarte_csp WHERE zi = '2026-03-11'")->fetchColumn();
$ipuri = (int) $db->query("SELECT COUNT(*) FROM register_submit_logs WHERE status LIKE 'l:raport%'")->fetchColumn();
$verifica('rapoartele CSP: peste plafonul zilei (' . RaportCsp::MAX_PE_ZI . ') 204 fără nimic scris; niciun rând cu IP sau agent în register_submit_logs',
    $codPlafon === 204 && $randuriPlafon === 1 && $ipuri === 0, $codPlafon . ' ' . $randuriPlafon . ' ' . $ipuri);
$db->prepare('DELETE FROM rapoarte_csp WHERE zi <> ?')->execute([date('Y-m-d')]);
\App\Support\DateSite::reseteaza($lucru . '/pachet-fara');
Tema::reseteaza();
$sanatateFara = RaportCsp::sanatate($db);
\App\Support\DateSite::reseteaza($lucru . '/pachet');
Tema::reseteaza();
$sanatate = RaportCsp::sanatate($db);
\App\Support\DateSite::reseteaza(null);
Tema::reseteaza();
$verifica('sănătatea: fără cadru nicio bucată; pe cadru, numărul pe 7 zile și cel mai des (text simplu); recente(): cel mai des primul', $sanatateFara === []
    && count($sanatate) === 1 && $sanatate[0]['ton'] === 'atentie' && str_contains($sanatate[0]['text'], '4 rapoarte în ultimele 7 zile; cel mai des: script-src-elem → https://terta.example.test/s.js pe /camere/ (2)')
    && (RaportCsp::recente($db)[0]['numar'] ?? 0) === 2, json_encode([$sanatateFara, $sanatate]));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 9. Stilurile comune (StiluriComune, import-wordpress.json → stiluri_comune): subsolul Theme Builder rămas vechi în foaia unei pagini');
{
    $S = \App\Support\ImportWordPress\StiluriComune::class;
    // Drumul CSS-ului din <style>-uri până la forma copiilor publicate (Statice: CopiereStatica::textCss, adresele proprii relative).
    $drum = static fn (string $c): string => \App\Support\ImportWordPress\Captura\CopiereStatica::textCss($c, new \App\Support\ImportWordPress\Captura\Normalizare('https://site.test'));
    // Foile inventate (deja în forma copiilor: adresele proprii relative): sursa (subsolul nou), una veche, una cu același subsol
    // în forma CPT (.et-db #et-boc .et-l, spații după virgule, altă regulă de ligaturi), una fără reguli de subsol, una veche a
    // unei pagini care are și un <style> cu o regulă veche.
    $nou = '.et_pb_row_0_tb_footer{border-bottom-width:1px}.et_pb_text_0_tb_footer,.et_pb_text_1_tb_footer{font-weight:700}'
        . 'div.et_pb_section_0_tb_footer{background-size:16% auto;background-image:url(/wp-content/uploads/cerb.png)!important}'
        . '@media only screen and (max-width:980px){.et_pb_row_0_tb_footer{width:90%}}body.iphone .et_pb_text_0_tb_footer h4{font-variant-ligatures:no-common-ligatures}';
    $vechi = '.et_pb_row_0_tb_footer{border-bottom-width:0}@media only screen and (max-width:767px){.alta{color:red}.et_pb_row_0_tb_footer{display:none}}'
        . '@media only screen and (max-width:980px){.et_pb_text_9_tb_footer{font-size:9px}}';
    $foi = [
        '/wp-content/et-cache/1/sursa.css' => '.et_pb_section_0{padding:1px}' . $nou . '.et_pb_section_1{padding:2px}',
        '/wp-content/et-cache/2/veche.css' => '.et_pb_section_0{padding:3px}' . $vechi . '/* sfârșit */',
        '/wp-content/et-cache/3/cpt.css' => '.et-db #et-boc .et-l .et_pb_row_0_tb_footer{border-bottom-width:1px}.et-db #et-boc .et-l .et_pb_text_0_tb_footer, '
            . '.et-db #et-boc .et-l .et_pb_text_1_tb_footer{font-weight:700}.et-db #et-boc .et-l div.et_pb_section_0_tb_footer{background-size:16% auto;'
            . 'background-image:url(/wp-content/uploads/cerb.png)!important}@media only screen and (max-width:980px){.et-db #et-boc .et-l .et_pb_row_0_tb_footer{width:90%}}'
            . 'body.uiwebview .et_pb_text_0_tb_footer h2{font-variant-ligatures:no-common-ligatures}',
        '/wp-content/et-cache/4/fara.css' => '.et_pb_section_0{padding:4px}',
        '/wp-content/et-cache/5/amestec.css' => '.et_pb_section_5{padding:5px}' . $vechi,
    ];
    // Același subsol, doar în <style>-ul din HTML (ca Contact, Galerie, Politica și Cookie Policy pe site-ul real), scris altfel:
    // adresa proprie absolută între ghilimele (foile copiate au adresele relative), spații și rânduri noi, declarațiile și
    // selectorii în altă ordine, „! important”, prefixul CPT, spații în @media.
    $formatat = "\ndiv.et_pb_section_0_tb_footer { background-image: url(\"https://site.test/wp-content/uploads/cerb.png\") ! important; background-size: 16% auto }\n"
        . ".et_pb_text_1_tb_footer , .et_pb_text_0_tb_footer { font-weight: 700 }\n.et-db #et-boc .et-l .et_pb_row_0_tb_footer { border-bottom-width: 1px; }\n"
        . "@media only screen and ( max-width: 980px ) {\n .et_pb_row_0_tb_footer { width: 90% }\n}\n.et_pb_section_7 { padding: 7px }\n";
    $pag = static fn (string $stil, string ...$f): string => '<html><head>' . implode('', array_map(static fn (string $x): string => "<link rel='stylesheet' href='https://site.test" . $x . "?ver=1' />", $f))
        . ($stil !== '' ? '<style id="et-critical-inline-css">' . $stil . '</style>' : '') . '</head><body></body></html>';
    $pagini = ['/' => $pag('', '/wp-content/et-cache/1/sursa.css'), '/camere/' => $pag('', '/wp-content/et-cache/2/veche.css'), '/404/' => $pag('', '/wp-content/et-cache/3/cpt.css'),
        '/contact/' => $pag('', '/wp-content/et-cache/4/fara.css'), '/galerie/' => $pag($formatat, '/wp-content/et-cache/4/fara.css'), '/inline/' => $pag($vechi),
        '/amestec/' => $pag('.et_pb_text_9_tb_footer{font-size:9px}', '/wp-content/et-cache/5/amestec.css')];
    $u = $S::unifica($pagini, $foi, ['_tb_footer' => '/'], $drum);
    $scrisa = $u['foi']['/wp-content/et-cache/2/veche.css'] ?? '';
    $verifica('o pagină cu subsolul vechi în foaia ei: regulile vechi scoase (și din @media, unde blocul gol dispare, iar cel cu alte reguli rămâne), '
        . 'ale sursei adăugate la sfârșit cu @media-urile lor; restul foii octet cu octet',
        array_keys($u['foi']) === ['/wp-content/et-cache/2/veche.css', '/wp-content/et-cache/5/amestec.css'] && $u['pagini'] === ['/camere/', '/amestec/']
        && $scrisa === ".et_pb_section_0{padding:3px}@media only screen and (max-width:767px){.alta{color:red}}/* sfârșit */\n" . $nou . "\n", $scrisa);
    $verifica('același subsol în <style>-ul din HTML, scris altfel (adresa proprie absolută, spațiile, ordinea, „! important”, prefixul CPT) sau în forma CPT a '
        . 'unei foi: egal, nimic de spus; o pagină fără reguli de subsol: neatinsă; nicio problemă (NU)',
        !isset($u['foi']['/wp-content/et-cache/3/cpt.css']) && !isset($u['foi']['/wp-content/et-cache/4/fara.css']) && $u['probleme'] === []
        && array_filter($u['atentii'], static fn (string $a): bool => str_contains($a, '/galerie/') || str_contains($a, '/404/')) === [],
        (string) json_encode($u, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $verifica('un subsol vechi doar în <style>-ul din HTML: ATENȚIE cu rezumatul (reguli, lipsă, în plus, primul selector diferit), nu NU; o pagină cu foaia '
        . 'rescrisă, dar cu o regulă veche în <style>: ATENȚIE',
        $u['atentii'] === ['stiluri_comune._tb_footer: /inline/ are alte reguli decât / doar în <style>-ul din HTML (nu se rescrie; 3 reguli față de 4, 4 lipsesc, '
            . '3 în plus; prima diferită: .et_pb_row_0_tb_footer)', 'stiluri_comune._tb_footer: /amestec/: foile rescrise, dar <style>-ul din HTML are încă alte reguli '
            . 'decât / (5 reguli față de 4, 0 lipsesc, 1 în plus; prima diferită: .et_pb_text_9_tb_footer)'], (string) json_encode($u['atentii'], JSON_UNESCAPED_UNICODE));
    $faraDrum = $S::unifica(['/' => $pagini['/'], '/galerie/' => $pagini['/galerie/']], $foi, ['_tb_footer' => '/']);
    $verifica('fără drumul <style>-urilor, comparația singură trece peste adresa absolută și formatare (egal)', $faraDrum['atentii'] === [] && $faraDrum['probleme'] === [],
        (string) json_encode($faraDrum, JSON_UNESCAPED_UNICODE));
    $doi = $S::unifica($pagini, array_merge($foi, $u['foi']), ['_tb_footer' => '/'], $drum);
    $verifica('a doua trecere peste foile rescrise nu mai schimbă nimic (idempotent); o sursă absentă sau fără reguli e o problemă (NU)',
        $doi['foi'] === [] && $S::unifica($pagini, $foi, ['_tb_footer' => '/lipsa/'])['probleme'] === ['stiluri_comune._tb_footer: pagina-sursă /lipsa/ nu e în captură']
        && $S::unifica($pagini, $foi, ['_tb_footer' => '/contact/'])['probleme'] === ['stiluri_comune._tb_footer: pagina-sursă /contact/ n-are reguli _tb_footer'], (string) json_encode($doi, JSON_UNESCAPED_UNICODE));
    $verifica('regula pachetului: doar {"_tb_footer"|"_tb_header": "/cale/"}', $S::valideaza(['_tb_footer' => '/']) === [] && $S::valideaza(['_tb_header' => '/acasa/']) === []
        && $S::valideaza(['body' => '/']) !== [] && $S::valideaza(['_tb_footer' => 'https://x/']) !== [] && $S::valideaza(['/']) !== [] && $S::valideaza('x') !== []);
}

$scrie('');
$scrie('== 10. Stilurile după model (StiluriComune::dupaModel, import-wordpress.json → stiluri_dupa_model): o secțiune rămasă cu regulile vechi');
{
    $S = \App\Support\ImportWordPress\StiluriComune::class;
    // Foaia inventată a unei pagini: modelul (secțiunea 1, blurbul 1, poza 1) și ținta (secțiunea 2, blurbul 2, poza 2), cu reguli
    // de grup, din @media, una veche doar a țintei, una doar a țintei într-un @media (blocul dispare) și o clasă cu alt număr.
    $foaie = ".et_pb_section_0{padding:1px}\n.et_pb_blurb_1.et_pb_blurb .et_pb_module_header{text-align:center;font-weight:700}\n"
        . ".et_pb_blurb_0 .et-pb-icon,.et_pb_blurb_1 .et-pb-icon,.et_pb_blurb_2 .et-pb-icon{color:#000}\n.et_pb_image_1 .et_pb_image_wrap{border-radius:25px}\n"
        . ".et_pb_image_2 .et_pb_image_wrap{transition:border 300ms}\n.et_pb_section_1>.et_pb_row, .et_pb_section_1.et_section_specialty>.et_pb_row{max-width:2560px}\n"
        . "@media only screen and (max-width:980px){.et_pb_blurb_1.et_pb_blurb .et_pb_module_header{font-size:19px}.alta{color:red}}\n"
        . "@media only screen and (max-width:767px){.et_pb_image_2{width:50%}}\n.et_pb_blurb_10{color:red}\n";
    $set = ['et_pb_section_2' => 'et_pb_section_1', 'et_pb_blurb_2' => 'et_pb_blurb_1', 'et_pb_image_2' => 'et_pb_image_1'];
    $r = $S::dupaModel($foaie, [$set]);
    $asteptat = ".et_pb_section_0{padding:1px}\n.et_pb_blurb_1.et_pb_blurb .et_pb_module_header,.et_pb_blurb_2.et_pb_blurb .et_pb_module_header{text-align:center;font-weight:700}\n"
        . ".et_pb_blurb_0 .et-pb-icon,.et_pb_blurb_1 .et-pb-icon,.et_pb_blurb_2 .et-pb-icon{color:#000}\n.et_pb_image_1 .et_pb_image_wrap,.et_pb_image_2 .et_pb_image_wrap{border-radius:25px}\n"
        . ".et_pb_section_1>.et_pb_row,.et_pb_section_1.et_section_specialty>.et_pb_row,.et_pb_section_2>.et_pb_row,.et_pb_section_2.et_section_specialty>.et_pb_row{max-width:2560px}\n"
        . "@media only screen and (max-width:980px){.et_pb_blurb_1.et_pb_blurb .et_pb_module_header,.et_pb_blurb_2.et_pb_blurb .et_pb_module_header{font-size:19px}.alta{color:red}}\n"
        . ".et_pb_blurb_10{color:red}\n";
    $verifica('ținta primește regulile modelului în aceleași reguli (și în @media), regulile ei vechi se scot (o regulă și un @media rămase goale '
        . 'dispar), .et_pb_blurb_10 neatins, restul octet cu octet', $r['css'] === $asteptat && $r['adaugate'] === 6 && $r['scoase'] === 3, $r['css']);
    $doi = $S::dupaModel($r['css'], [$set]);
    $verifica('a doua trecere dă același text (idempotent)', $doi['css'] === $r['css'], $doi['css']);
    $html = static fn (string $stil, string ...$foi): string => '<html><head>' . implode('', array_map(static fn (string $f): string => "<link rel='stylesheet' href='" . $f . "?ver=1' />", $foi))
        . ($stil !== '' ? '<style>' . $stil . '</style>' : '') . '</head><body><div class="et_pb_section et_pb_section_1"><div class="et_pb_blurb et_pb_blurb_1"></div>'
        . '<div class="et_pb_image et_pb_image_1"></div></div><div class="et_pb_section et_pb_section_2"><div class="et_pb_blurb et_pb_blurb_2"></div>'
        . '<div class="et_pb_image et_pb_image_2"></div></div></body></html>';
    $foi = ['/wp-content/et-cache/9/amanat.css' => $foaie, '/wp-content/et-cache/global/global.css' => '.et_pb_blurb{margin:0}'];
    $pag = ['/obiective/' => $html('.et_pb_section_0{color:red}', '/wp-content/et-cache/9/amanat.css', '/wp-content/et-cache/global/global.css'),
        '/alta/' => '<html><head><link rel="stylesheet" href="/wp-content/et-cache/global/global.css"></head><body></body></html>'];
    $site = $S::dupaModelSite($pag, $foi, ['/obiective/' => [$set]]);
    $verifica('pe site: doar foaia paginii (nu și cea globală) rescrisă, cu numărătorile; nicio problemă, nicio atenție',
        array_keys($site['foi']) === ['/wp-content/et-cache/9/amanat.css'] && $site['foi']['/wp-content/et-cache/9/amanat.css'] === $asteptat
        && $site['pagini'] === ['/obiective/' => ['seturi' => 1, 'adaugate' => 6, 'scoase' => 3]] && $site['probleme'] === [] && $site['atentii'] === [],
        (string) json_encode($site, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $pb = static fn (array $pagini, array $cfg, array $f = []): array => $S::dupaModelSite($pagini, $f ?: $foi, $cfg);
    $comun = $pb(['/obiective/' => $pag['/obiective/'], '/alta/' => $html('', '/wp-content/et-cache/9/amanat.css')], ['/obiective/' => [$set]]);
    $lipsa = $pb($pag, ['/obiective/' => [['et_pb_blurb_7' => 'et_pb_blurb_1']]]);
    $faraPagina = $pb($pag, ['/nu-e/' => [$set]]);
    $verifica('NU: o foaie folosită și de altă pagină (acolo aceleași numere sunt alte module), o clasă care nu e pe pagină, o pagină care nu e în captură',
        $comun['foi'] === [] && str_contains(implode(' ', $comun['probleme']), 'e și a paginilor /alta/')
        && $lipsa['probleme'] === ['stiluri_dupa_model./obiective/: clasele et_pb_blurb_7 nu sunt pe pagină'] && $faraPagina['probleme'] === ['stiluri_dupa_model./nu-e/: pagina nu e în captură'],
        (string) json_encode([$comun['probleme'], $lipsa['probleme'], $faraPagina['probleme']], JSON_UNESCAPED_UNICODE));
    $inline = $pb(['/obiective/' => $html('.et_pb_blurb_1{color:blue}', '/wp-content/et-cache/9/amanat.css')], ['/obiective/' => [$set]]);
    $faraReguli = $pb(['/obiective/' => $html('', '/wp-content/et-cache/global/global.css')], ['/obiective/' => [$set]]);
    $verifica('ATENȚIE, nu NU: reguli ale modelului în <style>-ul din HTML (nu se refac), modele fără nicio regulă în foile paginii',
        $inline['probleme'] === [] && count($inline['atentii']) === 1 && str_contains($inline['atentii'][0], '<style>-ul din HTML') && isset($inline['foi']['/wp-content/et-cache/9/amanat.css'])
        && $faraReguli['probleme'] === [] && $faraReguli['atentii'] === ['stiluri_dupa_model./obiective/: modelele n-au nicio regulă în foile et-cache ale paginii: nimic de adăugat'],
        (string) json_encode([$inline['atentii'], $faraReguli], JSON_UNESCAPED_UNICODE));
    $v = static fn (mixed $x): array => $S::valideazaModel($x);
    $verifica('regula pachetului: {"/cale/": [{"țintă": "model"}]}, același fel de modul, ținta o dată pe pagină și niciodată model',
        $v(['/obiective/' => [$set, ['et_pb_row_inner_14' => 'et_pb_row_inner_10', 'et_pb_text_3_tb_footer' => 'et_pb_text_2_tb_footer']]]) === []
        && $v(['/obiective/' => [['et_pb_blurb_2' => 'et_pb_image_1']]]) !== [] && $v(['/obiective/' => [['et_pb_blurb_2' => 'et_pb_blurb_2']]]) !== []
        && $v(['/obiective/' => [['et_pb_blurb_2' => 'et_pb_blurb_1'], ['et_pb_blurb_2' => 'et_pb_blurb_3']]]) !== []
        && $v(['/obiective/' => [['et_pb_blurb_2' => 'et_pb_blurb_1', 'et_pb_blurb_1' => 'et_pb_blurb_0']]]) !== []
        && $v(['/obiective/' => [['et_pb_blurb_2' => 'et_pb_blurb_1', 'et_pb_blurb_3' => 'et_pb_blurb_1']]]) !== []
        && $v(['https://x/' => [$set]]) !== [] && $v(['/obiective/' => []]) !== [] && $v(['/obiective/' => [['x' => 'y']]]) !== [] && $v([$set]) !== []);
}

$scrie('');
$scrie('== 11. P1 la import: valorile de la import fără adaosurile răspunsului web, mesajul diferenței');
{
    $ci = ScriereCapturata::cerereImport(['valori_import' => '{"cale":"/camere/","an":"2026"}']);
    $verifica('cerereImport: fără trackere (urmarire = []) și fără șablonul managerului Cookie Policy (sablon_cmplz = ""), deci fără fișierul privat',
        $ci['urmarire'] === [] && $ci['sablon_cmplz'] === '' && $ci['cale'] === '/camere/' && $ci['an'] === '2026', (string) json_encode($ci));
    $m = ScriereCapturata::diferenta("<head>\n<script id=\"ax-date\">{\"a\":1}</script>", "<head>\n<script id=\"ax-date\">{\"a\":1,\"ax_urmarire\":[]}</script>");
    $verifica('mesajul P1: octetul primei diferențe, lungimile și câte un fragment din fiecare parte (de la 30 de octeți înainte; rândurile noi ca ⏎)',
        $m === ' (prima diferență la octetul 34 din 44 așteptați / 61 randați; T: „d>⏎<script id="ax-date">{"a":1}</script>”; randat: „d>⏎<script id="ax-date">{"a":1,"ax_urmarire":[]}</script>”)'
        && ScriereCapturata::diferenta('x', 'x') === '', $m);
}

$scrie('');
$scrie('== 12. Editorul unei pagini capturate: previzualizarea = pagina de pe site cu ciorna; politica HTML-ului la salvare; antetul și subsolul în „Antet, subsol și meniu”');
{
    $idCamere = $paginiId['pagina:102'];
    $docCamere = CadruCapturat::document($db, pagina: $idCamere);
    $salvatCamere = (string) $db->query('SELECT html_content FROM pages WHERE id = ' . $idCamere)->fetchColumn();
    // Politica la salvare (în proces): codul salvat trece; scripturile, handlerele, schemele de script, un al doilea ax-date și
    // un jeton necunoscut nu, fiecare cu motivul și rândul lui din codul paginii; problemele head-ului și ale fragmentelor nu se
    // pun pe seama paginii (pagina:101 are de la secțiunea 6 un script în bucata de după conținut).
    $pb = static fn (string $c, string $cheie = 'pagina:102'): array => CadruCapturat::problemeContinut($db, (array) CadruCapturat::document($db, cheie: $cheie), $c);
    $randuri = substr_count($salvatCamere, "\n") + 1;
    $cuScript = $pb($salvatCamere . "\n<script>alert(1)</script>");
    $verifica('politica la salvare: codul salvat trece (și pe o pagină cu o problemă în afara conținutului); un <script> e refuzat cu rândul lui din cod',
        $pb($salvatCamere) === [] && $pb((string) $db->query('SELECT html_content FROM pages WHERE id = ' . $paginiId['pagina:101'])->fetchColumn(), 'pagina:101') === []
        && count($cuScript) === 1 && str_starts_with($cuScript[0], 'rândul ' . ($randuri + 1) . ': '), json_encode($cuScript, JSON_UNESCAPED_UNICODE) . ' (rânduri: ' . $randuri . ')');
    $rele = ['<img src="/x.png" onerror="alert(1)">', '<a href="javascript:alert(1)">x</a>', '<script type="application/json" id="ax-date">{}</script>',
        '<iframe src="https://rau.example.test/"></iframe>', '<object data="/x"></object>', '<div style="background:url(javascript:alert(1))">x</div>', '{{ax:necunoscut}}',
        '<base href="https://rau.example.test/">', '<meta http-equiv="refresh" content="0;url=https://rau.example.test/">'];
    $trecute12 = [];
    foreach ($rele as $r) {
        if ($pb($salvatCamere . "\n" . $r) === []) {
            $trecute12[] = $r;
        }
    }
    $jeton = $pb($salvatCamere . '{{ax:necunoscut}}');
    $verifica('politica la salvare: handlerele on…, javascript:, un al doilea ax-date, iframe-uri din afara listei albe, object, url(javascript:) în style, '
        . '<base>, meta refresh și un jeton necunoscut (pagina ar da 500) sunt refuzate', $trecute12 === [] && count($jeton) === 1 && str_contains($jeton[0], 'jeton'),
        'trecute: ' . implode(' | ', $trecute12) . ' ' . json_encode($jeton, JSON_UNESCAPED_UNICODE));
    $verifica('politica previzualizării: a site-ului (cu sursele din tema.json), fără trackere, fără report-uri, aplicată', CspSite::politicaPrevizualizare()
        === preg_replace('/; report-uri [^;]*$/', '', CspSite::politica(false, Tema::csp(), [])) && !str_contains(CspSite::politicaPrevizualizare(), 'report-uri')
        && str_contains(CspSite::politicaPrevizualizare(), "script-src 'self' 'inline-speculation-rules';") && str_contains(CspSite::politicaPrevizualizare(), "frame-ancestors 'self'"));

    // Foile inventate ale temei (public/ al codului e docroot-ul serverului; public/wp-content/ e ignorat de git și se șterge la
    // final): fundalul antetului în foaia temei, chenarul subsolului în foaia amânată a paginii (data-ax-tarziu).
    $publicWp = $radacina . '/public/wp-content';
    $foiNoi = !file_exists($publicWp);
    if ($foiNoi) {
        register_shutdown_function(static function () use ($publicWp): void {
            exec('rm -rf ' . escapeshellarg($publicWp));
        });
        @mkdir($publicWp . '/themes/Divi', 0775, true);
        @mkdir($publicWp . '/et-cache/102', 0775, true);
        file_put_contents($publicWp . '/themes/Divi/style.css', "body{margin:0;font-family:Georgia,'Times New Roman',serif;color:#2d2a26;background:#f7f3ec}\n"
            . ".et_pb_section{padding:36px 0}.et_pb_row{max-width:1080px;margin:0 auto;padding:0 24px}\n"
            . ".et_pb_section_0_tb_header{background-color:rgb(31, 77, 58);padding:18px 0}\n"
            . ".et-menu{display:flex;gap:28px;justify-content:center;list-style:none;margin:0;padding:0}\n"
            . ".et-menu a{color:#f2e8d5;text-decoration:none;font:600 14px/1.4 system-ui,sans-serif;letter-spacing:.06em;text-transform:uppercase}\n"
            . ".current-menu-item>a{border-bottom:2px solid #e0b062;padding-bottom:4px}\n"
            . ".et_pb_text_inner p{font-size:18px;line-height:1.7}.et_pb_text_inner h1,.et_pb_text_inner h2{font-weight:400;color:#1f4d3a}\n"
            . ".et_pb_section_0_tb_footer{background:#1c1a17;color:#d9d2c5}.et_pb_section_0_tb_footer input,.et_pb_section_0_tb_footer textarea{"
            . "display:block;width:100%;max-width:420px;margin:6px 0;padding:10px;border:1px solid #4a453d;background:#2a2722;color:#f2e8d5}\n"
            . ".et_pb_button{display:inline-block;background:#e0b062;color:#1c1a17;border:0;padding:10px 22px;font:600 14px system-ui,sans-serif}\n"
            . ".ax-proba-ciorna{max-width:1080px;margin:0 auto;padding:16px 24px;background:#fff4dc;border-left:4px solid #e0b062}\n");
        file_put_contents($publicWp . '/et-cache/102/et-proba-late.css', ".et_pb_section_0_tb_footer{border-top:6px solid rgb(224, 176, 98)}\n");
    }

    // Prin server, după logare: previzualizarea codului salvat = pagina publică (aceleași foi, antet, subsol, runtime), nonce-urile
    // normalizate; CSRF-ul cerut; cu ciorna, ciorna; cu un script, problemele.
    $borcan = $lucru . '/borcan-admin.txt';
    $http = static function (string $metoda, string $cale, array $campuri = []) use ($port, $borcan): array {
        $c = curl_init('http://127.0.0.1:' . $port . $cale);
        $antete = [];
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOPROXY => '*', CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60,
            CURLOPT_COOKIEJAR => $borcan, CURLOPT_COOKIEFILE => $borcan, CURLOPT_HEADERFUNCTION => static function ($c, string $l) use (&$antete): int {
                if (str_contains($l, ':')) {
                    [$n, $v] = explode(':', $l, 2);
                    $antete[strtolower(trim($n))] = trim($v);
                }
                return strlen($l);
            }]);
        if ($metoda === 'POST') {
            curl_setopt($c, CURLOPT_POST, true);
            curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($campuri));
        }
        $corp = (string) curl_exec($c);
        $cod = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_close($c);
        return ['cod' => $cod, 'antete' => $antete, 'corp' => $corp];
    };
    $politicaP = (string) preg_replace('/; report-uri [^;]*$/', '', CspSite::politica(false, ['img-src' => ['https://poze.example.test/p/']], []));
    // Secțiunea 6 a lăsat un script în bucata de după conținut a primei pagini (P1 îl prinde); înapoi, ca previzualizarea antetului să fie a paginii.
    $db->exec("UPDATE pagini_capturate SET dupa = REPLACE(dupa, '<script>alert(1)</script>', '') WHERE cheie = 'pagina:101'");
    $faraLogare = $http('POST', '/admin/pages/' . $idCamere . '/previzualizare', ['html_content_b64' => base64_encode('<p>x</p>')]);
    $http('GET', '/admin/login');
    $logare = $http('POST', '/admin/login', ['email' => (string) getenv('ADMIN_DEFAULT_EMAIL'), 'password' => (string) getenv('ADMIN_DEFAULT_PASSWORD')]);
    $editor = $http('GET', '/admin/pages/' . $idCamere . '/edit');
    preg_match('#id="previzualizare-capturata-form"[^>]*>\s*<input type="hidden" name="_csrf" value="([0-9a-f]{64})">#', $editor['corp'], $mj);
    $jetonP = $mj[1] ?? '';
    $previz = static fn (string $cod, string $jeton) => $http('POST', '/admin/pages/' . $idCamere . '/previzualizare', ['_csrf' => $jeton, 'html_content_b64' => base64_encode($cod)]);
    $faraJeton = $previz($salvatCamere, '');
    $pSalvat = $previz($salvatCamere, $jetonP);
    $public = $cerere($port, '/camere/');
    $dP = $egale($pSalvat['corp'], $public['corp']);
    $verifica('previzualizarea: fără logare spre logare, fără jetonul sesiunii 403; cu el, codul salvat dă exact pagina publică (octet cu octet, cu nonce-urile '
        . 'normalizate: head-ul capturat cu foile lui, foile amânate ca foi, antetul, subsolul, runtime-ul), cu politica previzualizării, fără cache, noindex',
        $faraLogare['cod'] === 302 && str_ends_with($faraLogare['antete']['location'] ?? '', '/admin/login') && $logare['cod'] === 302 && $jetonP !== ''
        && !isset($faraLogare['antete']['content-security-policy'])
        && $faraJeton['cod'] === 403 && !str_contains($faraJeton['corp'], 'et_pb_section') && $pSalvat['cod'] === 200 && $dP === null && $public['cod'] === 200
        && ($pSalvat['antete']['content-security-policy'] ?? '') === $politicaP && str_contains($pSalvat['antete']['cache-control'] ?? '', 'no-store')
        && str_contains($pSalvat['antete']['x-robots-tag'] ?? '', 'noindex') && ($pSalvat['antete']['x-content-type-options'] ?? '') === 'nosniff'
        && CadruCapturat::scripturiNepermise($pSalvat['corp'], $runtime) === [] && !str_contains($pSalvat['corp'], 'data-ax-tarziu'),
        $faraLogare['cod'] . ' ' . $logare['cod'] . ' ' . $faraJeton['cod'] . ' ' . $pSalvat['cod'] . ' ' . json_encode($pSalvat['antete']) . ' '
        . json_encode(CadruCapturat::scripturiNepermise($pSalvat['corp'], $runtime)) . ' dif ' . ($dP ?? '-') . ': „'
        . substr($norm->document($pSalvat['corp']), max(0, (int) $dP - 60), 160) . '” față de „' . substr($norm->document($public['corp']), max(0, (int) $dP - 60), 160) . '”');
    $ciornaP = $previz($salvatCamere . "\n<p class=\"ax-proba-ciorna\">Ciorna din editor</p>", $jetonP);
    $scriptP = $previz($salvatCamere . "\n<script>alert(1)</script>", $jetonP);
    $verifica('previzualizarea unei ciorne: ciorna în locul conținutului, restul paginii la fel; o ciornă cu un script dă problemele (rândul lui), nu pagina',
        $ciornaP['cod'] === 200 && str_contains($ciornaP['corp'], '<p class="ax-proba-ciorna">Ciorna din editor</p>') && str_contains($ciornaP['corp'], 'et-l--header')
        && str_contains($ciornaP['corp'], 'et-l--footer') && CadruCapturat::scripturiNepermise($ciornaP['corp'], $runtime) === []
        && $scriptP['cod'] === 200 && str_contains($scriptP['corp'], 'ar fi refuzată') && str_contains($scriptP['corp'], 'rândul ' . ($randuri + 1) . ':')
        && !str_contains($scriptP['corp'], '<script>alert') && !str_contains($scriptP['corp'], 'et_pb_section'), substr($scriptP['corp'], 0, 600));
    $designP = $http('GET', '/admin/design/previzualizare');
    $verifica('„Antet, subsol și meniu”: antetul și subsolul paginilor capturate (prima pagină), cu head-ul și foile lor și locul conținutului; politica previzualizării',
        $designP['cod'] === 200 && str_contains($designP['corp'], 'et-l--header') && str_contains($designP['corp'], 'et-l--footer')
        && str_contains($designP['corp'], CadruCapturat::LOC_CONTINUT) && str_contains($designP['corp'], '/wp-content/themes/Divi/style.css')
        && ($designP['antete']['content-security-policy'] ?? '') === $politicaP && CadruCapturat::scripturiNepermise($designP['corp'], $runtime) === [],
        $designP['cod'] . ' ' . substr($designP['corp'], 0, 300));
    $verifica('editorul pe o pagină capturată: nota, doar tabul HTML, cadrul numit cu sandbox="allow-scripts" (fără allow-same-origin), formularul previzualizării '
        . 'cu jetonul; fără tabul JS și CSS', str_contains($editor['corp'], 'id="nota-pagina-capturata"') && !str_contains($editor['corp'], 'data-code-type="js"')
        && !str_contains($editor['corp'], 'id="js-code"') && str_contains($editor['corp'], '<iframe id="page-preview" name="page-preview-capturata" title="Preview pagină" sandbox="allow-scripts"></iframe>')
        && preg_match('#<iframe[^>]*allow-same-origin#', $editor['corp']) !== 1, (string) (preg_match('#<iframe[^>]*>#', $editor['corp'], $mi) === 1 ? $mi[0] : substr($editor['corp'], 0, 300)));

    // Salvarea: un script e refuzat cu motivul (422), codul rămâne în editor, nimic scris; un cod CSS sau JS trimis e refuzat; codul bun se salvează.
    $inainte = (string) $db->query('SELECT html_content FROM pages WHERE id = ' . $idCamere)->fetchColumn();
    $campuriSalvare = static fn (string $html, array $extra = []): array => ['id' => (string) $idCamere, 'title' => 'Camere & prețuri', 'slug' => 'camere',
        'is_published' => '1', 'html_content_b64' => base64_encode($html)] + $extra;
    $refuz = $http('POST', '/admin/pages/save', $campuriSalvare($salvatCamere . "\n<script>alert(1)</script>"));
    $dupaRefuz = (string) $db->query('SELECT html_content FROM pages WHERE id = ' . $idCamere)->fetchColumn();
    $refuzJs = $http('POST', '/admin/pages/save', $campuriSalvare($salvatCamere, ['js_content_b64' => base64_encode('alert(1)')]));
    $verifica('salvarea unei pagini capturate cu un <script>: refuzată (422) cu motivul în română și rândul lui, codul trimis rămas în editor (pagina adminului, '
        . 'fără politica site-ului: un POST spre o rută a CMS-ului nu e al cadrului), baza neschimbată; '
        . 'un cod JavaScript trimis pentru pagină: refuzat la fel', $refuz['cod'] === 422 && str_contains($refuz['corp'], 'Pagina nu s-a salvat')
        && str_contains($refuz['corp'], 'rândul ' . ($randuri + 1) . ':') && str_contains($refuz['corp'], htmlspecialchars('<script>alert(1)</script>', ENT_NOQUOTES))
        && !isset($refuz['antete']['content-security-policy']) && $dupaRefuz === $inainte && $refuzJs['cod'] === 422 && str_contains($refuzJs['corp'], 'codul CSS și JavaScript al paginii nu se folosește')
        && (string) $db->query('SELECT js_content FROM pages WHERE id = ' . $idCamere)->fetchColumn() === '', $refuz['cod'] . ' ' . $refuzJs['cod']);

    // În Chromium: editorul, cadrul previzualizării (foile capturate aplicate, runtime-ul rulat, izolat de admin), ciorna, refuzul, salvarea.
    preg_match('#<p>([^<>{}]{6,60})<#u', $salvatCamere, $mt);
    $envNode = ['CMS_DEV_URL=http://127.0.0.1:' . $port, 'CMS_DEV_ADMIN_EMAIL=' . (string) getenv('ADMIN_DEFAULT_EMAIL'), 'CMS_DEV_PAROLA=' . (string) getenv('ADMIN_DEFAULT_PASSWORD'),
        'CMS_DEV_PAGINA=' . $idCamere, 'CMS_DEV_TEXT=' . ($mt[1] ?? ''), 'CMS_DEV_POZE=' . (string) getenv('CMS_DEV_POZE'),
        'PLAYWRIGHT_BROWSERS_PATH=' . (getenv('PLAYWRIGHT_BROWSERS_PATH') ?: '/opt/pw-browsers'), 'NODE_PATH=' . (getenv('NODE_PATH') ?: '/opt/node22/lib/node_modules'),
        'NO_PROXY=*', 'no_proxy=*'];
    $iesireNode = [];
    exec('env -u http_proxy -u https_proxy -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u all_proxy ' . implode(' ', array_map('escapeshellarg', $envNode))
        . ' node ' . escapeshellarg(__DIR__ . '/capturat-editor.cjs') . ' 2>&1', $iesireNode, $codNode);
    $n = json_decode((string) end($iesireNode), true);
    $n = is_array($n) ? $n : [];
    if ((string) getenv('CMS_DEV_POZE') !== '') {
        file_put_contents(getenv('CMS_DEV_POZE') . '/editor.json', json_encode($n, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $ce = $n['editor']['cadru'] ?? [];
    $stiluri = !$foiNoi || (($ce['fundalAntet'] ?? '') === 'rgb(31, 77, 58)' && ($ce['chenarSubsol'] ?? '') === 'rgb(224, 176, 98)');
    $scripturiCadru = $ce['scripturi'] ?? ['?'];
    $doarRuntime = $scripturiCadru !== [] && array_filter($scripturiCadru, static fn (string $s): bool => !str_starts_with($s, 'src /assets/compat/')
        && preg_match('#^inline (?:application/json ax-date|application/ld\+json |speculationrules )$#', $s) !== 1) === [];
    $verifica('Chromium, editorul: previzualizarea e pagina de pe site (antetul, subsolul, foaia temei și foaia amânată aplicate' . ($foiNoi ? '' : ' — sărit: public/wp-content există')
        . '), runtime-ul a rulat (html.js), doar scripturile runtime-ului, origine opacă (adminul și cookie-urile lui de neatins), 0 încălcări CSP',
        ($n['logat'] ?? false) && ($n['editor']['status'] ?? 0) === 200 && ($ce['antet'] ?? false) && ($ce['subsol'] ?? false) && $stiluri && ($ce['htmlJs'] ?? false)
        && $doarRuntime && ($ce['tarzii'] ?? 1) === 0 && ($ce['origine'] ?? '') === 'null' && ($ce['parinte'] ?? '') === 'blocat' && ($ce['cookie'] ?? 'citit') !== 'citit'
        && ($ce['incalcari'] ?? ['?']) === [] && ($n['editor']['incalcariSus'] ?? ['?']) === [] && ($n['editor']['areText'] ?? false)
        && str_contains((string) ($ce['text'] ?? ''), html_entity_decode((string) ($mt[1] ?? '?'), ENT_QUOTES | ENT_HTML5, 'UTF-8')) && ($n['editor']['sandbox'] ?? '') === 'allow-scripts'
        && ($n['editor']['taburi'] ?? []) === ['html'] && ($n['editor']['nota'] ?? false), json_encode([array_diff_key($ce, ['text' => 1, 'foi' => 1, 'scripturi' => 1]),
            array_diff_key($n['editor'] ?? [], ['cadru' => 1]), $doarRuntime, $mt[1] ?? null, $n['eroare'] ?? null], JSON_UNESCAPED_UNICODE));
    $verifica('Chromium, ciorna: previzualizarea se reface cu codul nesalvat; cu un script, problemele în cadru și niciun dialog',
        str_contains((string) ($n['ciorna']['text'] ?? ''), 'Text de probă din editor, încă nesalvat') && ($n['ciorna']['antet'] ?? false) && ($n['ciorna']['subsol'] ?? false)
        && str_contains((string) ($n['ciornaScript']['text'] ?? ''), 'ar fi refuzată') && !($n['ciornaScript']['antet'] ?? true) && ($n['dialoguri'] ?? 1) === 0,
        json_encode([$n['ciorna'] ?? null, $n['ciornaScript'] ?? null], JSON_UNESCAPED_UNICODE));
    $verifica('Chromium, salvarea: cu scriptul refuzată (422, motivul, codul rămas în editorul de cod, previzualizarea cu problemele, nicio încălcare CSP pe '
        . 'pagina adminului), fără el salvată; pagina publică are apoi ciorna',
        ($n['refuz']['status'] ?? 0) === 422 && str_contains((string) ($n['refuz']['eroare'] ?? ''), 'Pagina nu s-a salvat') && ($n['refuz']['codRamas'] ?? false)
        && ($n['refuz']['taburi'] ?? []) === ['html'] && ($n['refuz']['codemirror'] ?? false) && preg_grep('/Content Security Policy/i', (array) ($n['refuz']['consola'] ?? ['?'])) === []
        && str_contains((string) ($n['refuz']['cadru']['text'] ?? ''), 'ar fi refuzată') && ($n['salvare']['status'] ?? 0) === 200 && str_contains((string) ($n['salvare']['succes'] ?? ''), 'salvată')
        && str_contains($cerere($port, '/camere/')['corp'], 'Text de probă din editor, încă nesalvat')
        && !str_contains((string) $db->query('SELECT html_content FROM pages WHERE id = ' . $idCamere)->fetchColumn(), '<script'),
        json_encode([$n['refuz'] ?? null, $n['salvare'] ?? null], JSON_UNESCAPED_UNICODE));
    $cd = $n['design']['cadru'] ?? [];
    $verifica('Chromium, „Antet, subsol și meniu”: nota, cadrul izolat cu antetul și subsolul capturate, cu foile lor, și locul conținutului',
        ($n['design']['status'] ?? 0) === 200 && ($n['design']['nota'] ?? false) && ($n['design']['sandbox'] ?? '') === 'allow-scripts' && ($cd['antet'] ?? false)
        && ($cd['subsol'] ?? false) && ($cd['loc'] ?? false) && (!$foiNoi || ($cd['fundalAntet'] ?? '') === 'rgb(31, 77, 58)') && ($cd['incalcari'] ?? ['?']) === [],
        json_encode($n['design'] ?? null, JSON_UNESCAPED_UNICODE));
}

$scrie('');
$scrie('== 13. Pluginul „Statistici site” pe paginile capturate: pagina văzută ca scriptul nucleului (runtime-ul, fără script inline), căutarea; amprentele neschimbate');
{
    // Amprentele aprobate cu pluginul oprit (pagina 102 a fost salvată din editor la secțiunea 12), apoi pluginul pornit în licența serverelor.
    [$cA] = $p1(['--aproba-toate']);
    $faraPlugin = $cerere($port, '/camere/');
    $licentaSt = static function (string ...$arg) use ($radacina, $lucru): int {
        exec('env CMS_DEV_LICENTA_DOSAR=' . escapeshellarg($lucru . '/licenta') . ' ' . escapeshellarg($radacina . '/tools/dev/php.sh') . ' '
            . escapeshellarg($radacina . '/tools/dev/licenta.php') . ' ' . implode(' ', array_map('escapeshellarg', $arg)) . ' 2>&1', $o, $c);
        return $c;
    };
    $codLicenta = $licentaSt('lista', 'statistici=pornit');
    $cuPlugin = ['corp' => ''];
    for ($i = 0; $i < 50 && !str_contains($cuPlugin['corp'], 'statistici.js'); $i++) {
        $cuPlugin = $cerere($port, '/camere/');
        usleep(100000);
    }
    [$cB, $oB] = $p1([]);
    $scriptSt = (string) ($runtime['pluginuri']['statistici'] ?? '?');
    $dateSt = '"ax_statistici":{"t":"pagina","n":true,"q":"q"}';
    // Fără cele două adaosuri (scriptul la sfârșitul slotului final și cheia din ax-date), pagina e cea de cu pluginul oprit.
    $scos = str_replace([$scriptSt, ',' . $dateSt], '', $cuPlugin['corp']);
    $dSt = $egale($scos, $faraPlugin['corp']);
    $verifica('pluginul oprit: nimic (nici scriptul, nici cheia); pornit: scriptul runtime-ului (comun/v1/statistici.js, din manifest → pluginuri) la sfârșitul '
        . 'slotului final și ax_statistici în ax-date (felul paginii, DNT, parametrul căutării), altfel pagina octet cu octet aceeași; aceeași politică CSP',
        $cA === 0 && $codLicenta === 0 && str_starts_with($scriptSt, '<script src="/assets/compat/comun/v1/statistici.js?v=') && !str_contains($faraPlugin['corp'], 'statistici.js') && !str_contains($faraPlugin['corp'], 'ax_statistici')
        && substr_count($cuPlugin['corp'], $scriptSt) === 1 && str_contains($cuPlugin['corp'], '/assets/compat/comun/v1/consimtamant.js?v=' . substr((string) hash_file('sha256',
            $radacina . '/public/assets/compat/comun/v1/consimtamant.js'), 0, 12) . '"></script>' . $scriptSt) && substr_count($cuPlugin['corp'], $dateSt) === 1 && $dSt === null
        && ($cuPlugin['antete']['content-security-policy'] ?? '') === ($faraPlugin['antete']['content-security-policy'] ?? 'x'),
        $cA . ' ' . $codLicenta . ' ' . $scriptSt . ' dif ' . ($dSt ?? '-') . ': „' . substr($norm->document($scos), max(0, (int) $dSt - 80), 200) . '”');
    $verifica('pornit: P1 după import (verifica-randare.php --capturat) dă aceleași amprente (fără --aproba): scriptul și cheia vin doar la răspunsul web',
        $cB === 0 && substr_count($oB, 'la fel') === 5, $oB);
    $r404St = $cerere($port, '/nu-exista/');
    $pSt = $previz($salvatCamere, $jetonP);
    $dSt2 = $http('GET', '/admin/design/previzualizare');
    $verifica('pornit: nimic pe 404, în previzualizarea editorului și în cea a antetului (nicio vizită numărată din admin)',
        $r404St['cod'] === 404 && $pSt['cod'] === 200 && $dSt2['cod'] === 200 && array_filter([$r404St['corp'], $pSt['corp'], $dSt2['corp']],
            static fn (string $c): bool => str_contains($c, 'statistici.js') || str_contains($c, 'ax_statistici')) === [], $r404St['cod'] . ' ' . $pSt['cod'] . ' ' . $dSt2['cod']);

    // În Chromium: aceeași adresă cu aceiași parametri pe pagina capturată și pe pagina nucleului (serverul fără cadru, aceeași bază):
    // aceleași corpuri, primite (204), scrise la fel; „Acum pe site” le vede.
    $db->exec('DELETE FROM statistici_evenimente');
    $envNode = ['CMS_DEV_URL=http://127.0.0.1:' . $port, 'CMS_DEV_URL_NUCLEU=http://127.0.0.1:' . $portF, 'CMS_DEV_CALE=/camere/',
        'PLAYWRIGHT_BROWSERS_PATH=' . (getenv('PLAYWRIGHT_BROWSERS_PATH') ?: '/opt/pw-browsers'), 'NODE_PATH=' . (getenv('NODE_PATH') ?: '/opt/node22/lib/node_modules'),
        'NO_PROXY=*', 'no_proxy=*'];
    $iesireSt = [];
    exec('env -u http_proxy -u https_proxy -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u all_proxy ' . implode(' ', array_map('escapeshellarg', $envNode))
        . ' node ' . escapeshellarg(__DIR__ . '/capturat-statistici.cjs') . ' 2>&1', $iesireSt);
    $st = json_decode((string) end($iesireSt), true);
    $st = is_array($st) ? $st : [];
    $vC = $st['capturat']['trimise'][0]['corp'] ?? '?';
    $vN = $st['nucleu']['trimise'][0]['corp'] ?? '!';
    $lC = json_decode((string) ($st['capturat']['trimise'][1]['corp'] ?? ''), true);
    $lN = json_decode((string) ($st['nucleu']['trimise'][1]['corp'] ?? ''), true);
    $verifica('Chromium: pagina capturată (runtime-ul, fără script inline) și pagina nucleului (scriptul layout-ului) trimit același corp la pagina văzută, '
        . 'octet cu octet, și aceleași chei la plecare; amândouă primite (204), fără cookie, fără încălcări CSP',
        $vC === $vN && str_starts_with($vC, '{"e":"v","p":"/camere/","r":"","w":1366,"u":{"source":"TikTok","campaign":"video-viral"},"c":"g","q":0,"t":"pagina","i":0}')
        && is_array($lC) && is_array($lN) && array_keys($lC) === ['e', 'p', 'd'] && array_keys($lN) === ['e', 'p', 'd'] && $lC['e'] === 'l'
        && ($st['capturat']['statusuri'] ?? []) === [204, 204] && ($st['nucleu']['statusuri'] ?? []) === [204, 204]
        && array_key_exists('cookie', $st['capturat']['trimise'][0] ?? []) && $st['capturat']['trimise'][0]['cookie'] === null && ($st['capturat']['incalcari'] ?? ['?']) === []
        && ($st['capturat']['scriptRuntime'] ?? false) && !($st['capturat']['scriptInline'] ?? true) && ($st['nucleu']['scriptInline'] ?? false),
        json_encode($st, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $randuriSt = $db->query('SELECT tip, cale, tip_pagina, sursa, utm_sursa, utm_campanie FROM statistici_evenimente ORDER BY id')->fetchAll();
    $acumSt = \App\Support\StatisticiRaport::acum($db);
    $verifica('scrise la fel (pagina văzută și plecarea, calea, felul paginii, sursa din utm, campania), pentru amândouă; „Acum pe site” are pagina și sursa',
        count($randuriSt) === 4 && $randuriSt[0] === $randuriSt[2] && $randuriSt[1] === $randuriSt[3] && (int) $randuriSt[0]['tip'] === 1
        && $randuriSt[0]['cale'] === '/camere/' && $randuriSt[0]['tip_pagina'] === 'pagina' && $randuriSt[0]['utm_sursa'] === 'tiktok' && (int) $randuriSt[1]['tip'] === 2
        && in_array('/camere/', array_column($acumSt['pagini'], 'cale'), true) && $acumSt['vizitatori'] >= 1,
        json_encode([$randuriSt, $acumSt], JSON_UNESCAPED_UNICODE));

    // Căutarea WordPress (/?s=, wp-compat.json → cautare_wp) pe un server al ei (același site, aceeași bază): notată ca la căutarea
    // nucleului (Statistici::cautare), iar pagina rezultatelor are q = "s" (pagina văzută intră la „cautare”).
    exec('cp -r ' . escapeshellarg($lucru . '/pachet') . ' ' . escapeshellarg($lucru . '/pachet-cautare'));
    @mkdir($lucru . '/site-cautare/storage', 0770, true);
    file_put_contents($lucru . '/pachet-cautare/wp-compat.json', '{"slash_final": true, "majuscule": "200", "antete_404": "wordpress", "ghicire": true, "cautare_wp": true}');
    $portC = $port + 3;
    $pornitC = $pornesteServer($portC, $lucru . '/pachet-cautare', $lucru . '/site-cautare');
    $db->exec('DELETE FROM statistici_evenimente');
    $uaOm = 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';
    $rCaut = $cerere($portC, '/?s=Camere', [$uaOm]);
    $rRobot = $cerere($portC, '/?s=Contact', ['User-Agent: Googlebot/2.1 (+http://www.google.com/bot.html)']);
    $cautari = $db->query('SELECT tip, cautare, rezultate FROM statistici_evenimente ORDER BY id')->fetchAll();
    $verifica('căutarea WordPress cu pluginul pornit: notată pe server ca a nucleului (o căutare, termenul normalizat, numărul rezultatelor; nimic de la un robot); '
        . 'pagina rezultatelor are scriptul și q = "s"', $pornitC && $rCaut['cod'] === 200 && $rRobot['cod'] === 200 && count($cautari) === 1 && (int) $cautari[0]['tip'] === 6
        && $cautari[0]['cautare'] === 'camere' && (int) $cautari[0]['rezultate'] >= 1 && str_contains($rCaut['corp'], '"ax_statistici":{"t":"acasa","n":true,"q":"s"}')
        && str_contains($rCaut['corp'], $scriptSt), json_encode([$rCaut['cod'], $cautari], JSON_UNESCAPED_UNICODE));
    $licentaSt('fara');
}

$scrie('');
$scrie('== 5. Tema::valideaza pe cheile cadrului capturat');
[$v, $pb] = Tema::valideaza(['cadru' => 'capturat', 'runtime' => 'divi4@1', 'csp' => ['mod' => 'raport', 'img-src' => ['https://poze.example.test/p/']],
    'previzualizare' => [390, 1440]], $lucru . '/pachet');
$verifica('valorile bune trec', $pb === [] && $v['cadru'] === 'capturat' && $v['runtime'] === 'divi4@1' && $v['csp']['mod'] === 'raport', implode('; ', $pb));
[, $pbRau] = Tema::valideaza(['cadru' => 'altul', 'runtime' => 'divi4@9', 'csp' => ['script-src' => ['https://rau.example.test/x.js'], 'img-src' => ['http://x.test/', 'https://*.x.test/'],
    'mod' => 'altul'], 'previzualizare' => [10]], $lucru . '/pachet');
$verifica('valorile rele: cadrul, un runtime fără manifest, script-src lărgit, surse http și cu *, modul, lățimile — 7 probleme', count($pbRau) === 7, implode('; ', $pbRau));

$scrie('');
$scrie('Rezultat: ' . $trecute . ' verificări trecute, ' . $esuate . ' eșuate.');
exit($esuate === 0 ? 0 : 1);
