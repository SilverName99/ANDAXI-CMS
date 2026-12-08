<?php

declare(strict_types=1);

/**
 * Poarta G-comparatie: comparația site vechi (WordPress) – site nou a mutării unui site WooCommerce (pista N; docs/MAGAZIN-WC.md,
 * „N. Comparația site vechi – site nou”; docs/VERIFICARE.md), pe un site inventat, „Atelierul Exemplu” (tools/dev/lib/comparatie-site.php),
 * servit local ca site vechi și ca site nou, cu jurnalul fiecărei cereri scris de server:
 *
 *  A. fără server: regula adreselor (lib/adrese-sigure.php) pe adresele otrăvite și pe cele bune (și codate, cu litere mari, cu
 *     paginile contului ale site-ului), amprenta-site.php care o folosește, câmpurile unui răspuns, configurația și refuzurile ei;
 *  B. paritate-http.php (N1) pe o captură verificată inventată (făcută ca a lui captureaza-wordpress.php: index, manifest, raport,
 *     sha256-urile) și pe adrese.json-ul unui export inventat (produsul, categoria, paginile WooCommerce, adrese otrăvite):
 *     refuzurile (cod 2, nicio cerere), „LA FEL” pe un site nou identic, golurile capturii cerute de pe site-ul vechi cel mult o
 *     dată pe secundă (văzut din jurnalul serverului), nicio adresă otrăvită cerută de pe niciun site, doar GET, fără cookie,
 *     „DIFERĂ” cu fiecare diferență plantată numită și cele declarate deoparte, bugetul (PARȚIAL), poarta copiei, după comutare
 *     (--buget=0), fișierele 0600 în afara repo-ului;
 *  C. dovezile P2-http primite de tools/dev/paritate-wp/raport.cjs --dovezi= (trecut pe „LA FEL”, picat pe „DIFERĂ” doar la ID-urile
 *     atinse), iar `raport.cjs verifica` le recunoaște sha256-ul;
 *  D. amprenta-site.php pe site-ul vechi: nicio adresă otrăvită din prima pagină sau din harta site-ului.
 *
 * Totul local, pe porturile CMS_DEV_PORT+60 … +65; dosarul de lucru $CMS_DEV_DIR/comparatie se șterge la final. Raport:
 * $CMS_DEV_DIR/test-comparatie-raport.txt.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$lucru = $dosarDev . '/comparatie';
if (!str_ends_with($lucru, '/comparatie')) {
    exit(2);
}

require_once $radacina . '/tools/verificare/lib/paritate-http.php';
require_once $radacina . '/tools/verificare/lib/amprenta.php';
require_once __DIR__ . '/lib/comparatie-site.php';

use Unelte\Verificare\AdreseSigure;
use Unelte\Verificare\AmprentaSite;
use Unelte\Verificare\ParitateHttp;
use Unelte\Verificare\RefuzParitateHttp;

$fisierRaport = $dosarDev . '/test-comparatie-raport.txt';
@mkdir($dosarDev, 0770, true);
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
        $scrie('  EȘEC  ' . $eticheta . ($detalii !== '' ? ': ' . mb_substr($detalii, 0, 3000) : ''));
    }
};
$scrie('Test comparația site vechi – site nou (G-comparatie) — ' . date('Y-m-d H:i:s') . ', PHP ' . PHP_VERSION);

$port = (int) (getenv('CMS_DEV_PORT') ?: 8701) + 60;
$servere = [];
$opreste = static function () use (&$servere): void {
    foreach ($servere as $nume => $p) {
        $stare = proc_get_status($p);
        if ($stare['running']) {
            posix_kill((int) $stare['pid'], SIGTERM);
            for ($i = 0; $i < 50 && proc_get_status($p)['running']; $i++) {
                usleep(100000);
            }
        }
        proc_close($p);
        unset($servere[$nume]);
    }
};
register_shutdown_function(static function () use ($opreste, $lucru): void {
    $opreste();
    if (getenv('CMS_DEV_PASTREAZA') !== '1' && str_ends_with($lucru, '/comparatie')) {
        exec('rm -rf ' . escapeshellarg($lucru));
    }
});
exec('rm -rf ' . escapeshellarg($lucru));
mkdir($lucru, 0770, true);

/** Pornește site-ul de probă (exec: PID-ul e chiar serverul) și așteaptă să răspundă. */
$porneste = static function (string $nume, int $p, string $mod, string $jurnal, string $poarta = '') use (&$servere, $radacina): bool {
    $servere[$nume] = proc_open(['/bin/sh', '-c', 'exec "$0" -S 127.0.0.1:' . $p . ' tools/dev/lib/comparatie-site.php', PHP_BINARY],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipe, $radacina,
        ['FIXTURA_MOD' => $mod, 'FIXTURA_JURNAL' => $jurnal, 'FIXTURA_POARTA' => $poarta, 'FIXTURA_SESIUNI' => dirname($jurnal) . '/sesiuni', 'PATH' => (string) getenv('PATH')]);
    for ($i = 0; $i < 100; $i++) {
        $f = @fsockopen('127.0.0.1', $p, $en, $es, 0.2);
        if ($f !== false) {
            fclose($f);
            @unlink($jurnal);
            return true;
        }
        usleep(100000);
    }
    return false;
};
/** Rândurile jurnalului unui server. @return list<array<string, mixed>> */
$jurnal = static function (string $fisier): array {
    $l = [];
    foreach (is_file($fisier) ? (file($fisier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [] as $r) {
        $l[] = (array) json_decode($r, true);
    }
    return $l;
};
/** paritate-http.php cu argumentele date. @return array{cod: int, iesire: string} */
$n1 = static function (array $argumente, array $mediu = []) use ($radacina): array {
    $p = proc_open(array_merge([PHP_BINARY, $radacina . '/tools/verificare/paritate-http.php'], $argumente), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina,
        array_merge(['PATH' => (string) getenv('PATH')], $mediu));
    $iesire = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
    fclose($pipe[1]);
    fclose($pipe[2]);
    return ['cod' => proc_close($p), 'iesire' => $iesire];
};

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== A. Fără server: regula adreselor, amprenta, câmpurile, configurația');
$paginiSite = ['/contul-meu-atelier/'];
$interzise = array_merge(comparatieOtravite(), ['/?add%2Dto%2Dcart=1', '/wp%2Dadmin/', '/%77p-login.php', '/WP-ADMIN/', '/?s=a&add-to-cart=1', '/?p=abc',
    '/?mailpoet_page=subscriptions&data=x', '/?action=logout', '/contul-meu/edit-address/', '/CONTUL-MEU/comenzi/', '/my-account/orders/', '/checkout/order-received/1/',
    '/contul-meu-atelier/comenzi/', '/x.php', '/wp-content/plugins/mailpoet/public/x.css', '/?s[]=a', '/a/../wp-admin/', '//alt-site.test/', '/?page_id=1&et_fb=1',
    '/%252e%252e/x', "/a\nb", '/?wc-api=wc_stripe', '/feed/?utm_medium=rss', '/produs/x/?attribute_pa_marime=m',
    // „//” după decodare (nginx unește barele: /wp-admin/) și „;” (parametrii de cale, /x/..;/ pe unele servere).
    '/%2Fwp-admin/', '/%2fwp-login.php', '/x/%2F%2Fwp-json/', '/x/..;/wp-admin/', '/contul-meu;x/orders/', '/wp-admin;/']);
$permise = ['/', '/despre/', '/?s=ceramica', '/?p=12', '/?page_id=7', '/blog/?paged=2', '/categorie-produs/ateliere/?orderby=price-desc', '/?et_blog', '/contul-meu/',
    '/contul-meu', '/finalizare-comanda/', '/cos/', '/feed/', '/index.php', '/index.php?p=3', '/produs/atelier-de-ceramica/', '/sitemap.xml',
    '/wp-content/uploads/2024/01/coperta.jpg', '/%c8%99coala/', '/contul-meu-atelier/'];
$gresite = array_merge(array_filter($interzise, static fn (string $c): bool => AdreseSigure::refuz($c, $paginiSite) === null),
    array_map(static fn (string $c): string => $c . ' (' . AdreseSigure::refuz($c, $paginiSite) . ')',
        array_filter($permise, static fn (string $c): bool => AdreseSigure::refuz($c, $paginiSite) !== null)));
$verifica('regula adreselor: fiecare adresă otrăvită refuzată (adăugarea în coș, MailPoet, descărcările, administrarea, logarea, REST, cronul, '
    . 'wc-ajax, wc-api, sub-paginile contului și ale finalizării, și codate, cu litere mari, cu cheile interogării nepermise); paginile bune nu',
    $gresite === [], implode(' | ', $gresite));
$verifica('regula adreselor: felul refuzului fără valorile din adresă', AdreseSigure::fel((string) AdreseSigure::refuz('/?add-to-cart=101'))
    === 'cheia de interogare' && !str_contains(AdreseSigure::fel((string) AdreseSigure::refuz('/?email=client%40exemplu.test')), 'client'));
$amprentaGresite = array_merge(array_filter(array_merge(comparatieOtravite(), ['/my-account/orders/', '/?utm_source=x']), [AmprentaSite::class, 'permisa']),
    array_filter(['/magazin?category=ceaiuri', '/?s=ceai', '/cos', '/checkout', '/api/cart/avertismente', '/contact'], static fn (string $c): bool => !AmprentaSite::permisa($c)));
$verifica('amprenta-site.php: aceeași regulă (nicio adresă otrăvită), plus adresa veche a categoriei pe care o face ea (/magazin?category=)',
    $amprentaGresite === [] && !AmprentaSite::permisa('/despre/?category=x'), implode(' | ', $amprentaGresite));

$gazde = ['vechi.exemplu.test', '127.0.0.1:9999'];
[$st, $ant, $corp] = comparatiePagina('vechi', '/produs/atelier-de-ceramica/', 'vechi.exemplu.test');
$c = ParitateHttp::campuri(['cod' => $st, 'antete' => array_map(static fn (array $a): array => [strtolower($a[0]), $a[1]], $ant), 'corp' => $corp], $gazde);
[$st2, $ant2, $corp2] = comparatiePagina('vechi', '/produs/atelier-de-ceramica/', '127.0.0.1:9999');
$c2 = ParitateHttp::campuri(['cod' => $st2, 'antete' => array_map(static fn (array $a): array => [strtolower($a[0]), $a[1]], $ant2), 'corp' => $corp2], $gazde);
$verifica('câmpurile unei pagini de produs: titlul, descrierea, robots, canonical cu {GAZDA}, og, tipurile JSON-LD, H1, textul; aceleași pe ambele gazde',
    $c['titlu'] === 'Atelier de ceramică – Atelierul Exemplu' && $c['descriere'] === 'Atelier de o zi, cu materialele incluse.' && $c['robots'] === 'index, follow'
    && $c['canonical'] === '{GAZDA}/produs/atelier-de-ceramica/' && $c['og'] === 'og:title=Atelier de ceramică ; og:type=product'
    && str_starts_with($c['jsonld'], 'Offer,Product #') && $c['h1'] === 'Atelier de ceramică' && preg_match('/^[0-9a-f]{12}$/', $c['text']) === 1 && $c === $c2,
    json_encode([$c, $c2], JSON_UNESCAPED_UNICODE) ?: '');
[$st3, $ant3, $corp3] = comparatiePagina('vechi', '/', 'vechi.exemplu.test');
$c3 = ParitateHttp::campuri(['cod' => $st3, 'antete' => array_map(static fn (array $a): array => [strtolower($a[0]), $a[1]], array_merge($ant3,
    [['Set-Cookie', 'wp_woocommerce_session_0123456789abcdef0123456789abcdef=x; path=/'], ['Set-Cookie', 'b=1'], ['X-Robots-Tag', 'noarchive']])), 'corp' => $corp3], $gazde);
$verifica('câmpurile primei pagini: Cache-Control sortat, numele cookie-urilor (sufixul hash-ului WordPress {HASH}), X-Robots-Tag lângă meta robots, og:url cu {GAZDA}',
    $c3['cache_control'] === 'max-age=600, public' && $c3['cookie'] === 'b, wp_woocommerce_session_{HASH}' && str_ends_with($c3['robots'], ' ; x: noarchive')
    && str_contains($c3['og'], 'og:url={GAZDA}/') && str_contains($c3['og'], 'og:image={GAZDA}/wp-content/uploads/2024/01/coperta.jpg')
    && str_starts_with($c3['jsonld'], 'Organization,WebSite #'), json_encode($c3, JSON_UNESCAPED_UNICODE) ?: '');
$c4 = ParitateHttp::campuri(['cod' => 301, 'antete' => [['location', 'https://www.vechi.exemplu.test/despre/']], 'corp' => ''], $gazde);
$verifica('o redirecționare: codul și Location cu {GAZDA} (și cu www.), restul „-”', $c4['cod'] === '301' && $c4['location'] === '{GAZDA}/despre/' && $c4['titlu'] === '-',
    json_encode($c4) ?: '');
$configuri = [
    'o cheie necunoscută' => ['http' => ['necunoscut' => 1]],
    'o declarație fără motiv' => ['http' => ['declarate' => [['cale' => '*', 'camp' => 'cookie', 'motiv' => '']]]],
    'o declarație pe un câmp necunoscut' => ['http' => ['declarate' => [['cale' => '*', 'camp' => 'corp', 'motiv' => 'x']]]],
    'o dovadă cu altă sondă' => ['http' => ['dovezi' => [['id' => '*', 'sonda' => 'P3-head']]]],
    'o dovadă cu un câmp necunoscut' => ['http' => ['dovezi' => [['id' => 'VC-X-1', 'sonda' => 'P2-http', 'campuri' => ['corp']]]]],
    'o pagină WooCommerce care nu e o cale' => ['http' => ['pagini_wc' => ['contul-meu']]],
];
$refuzuriConfig = [];
foreach ($configuri as $nume => $cfg) {
    file_put_contents($lucru . '/cfg.json', json_encode($cfg));
    try {
        ParitateHttp::citesteConfig($lucru . '/cfg.json');
        $refuzuriConfig[] = $nume . ' (primit)';
    } catch (RefuzParitateHttp) {
    }
}
file_put_contents($lucru . '/cfg.json', '{"captura": {}}');
$implicit = ParitateHttp::citesteConfig($lucru . '/cfg.json');
$exemplu = ParitateHttp::citesteConfig($radacina . '/site-uri/ateliere/paritate.exemplu.json');
$exemploCaptura = json_decode((string) file_get_contents($radacina . '/site-uri/ateliere/paritate.exemplu.json'), true);
$verifica('site-uri/ateliere/paritate.exemplu.json: secțiunea http citită de paritate-http.php, secțiunea captura cu cele trei interacțiuni și modulul lor',
    count($exemplu['dovezi']) === 2 && $exemplu['pagini_wc'] !== [] && array_keys($exemploCaptura['captura']['interactiuni'] ?? []) === ['meniu-mobil', 'calendar', 'cos-plutitor']
    && is_file(realpath($radacina . '/site-uri/ateliere/privat') !== false ? $radacina . '/site-uri/ateliere/privat/' . $exemploCaptura['captura']['scenarii']
        : $radacina . '/tools/dev/paritate-wp/scenarii/interactiuni.cjs'));
$verifica('configurația (http din privat/paritate.json): fiecare formă greșită refuzată; fără secțiune, o singură dovadă {"id": "*", "sonda": "P2-http"}',
    $refuzuriConfig === [] && $implicit['dovezi'] === [['id' => '*', 'sonda' => 'P2-http', 'feluri' => null, 'cai' => null, 'campuri' => null]],
    implode(', ', $refuzuriConfig) . ' ' . json_encode($implicit));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== B. paritate-http.php (N1) pe site-ul vechi și pe site-ul nou, locale');
$pV = $port;
$pN = $port + 1;
$pD = $port + 2;
$jV = $lucru . '/jurnal-vechi.jsonl';
$jN = $lucru . '/jurnal-nou.jsonl';
$jD = $lucru . '/jurnal-nou-diferit.jsonl';
$verifica('serverele de probă pornesc (vechi, nou identic, nou cu diferențe și poarta)', $porneste('vechi', $pV, 'vechi', $jV) && $porneste('nou', $pN, 'nou', $jN)
    && $porneste('nou-diferit', $pD, 'nou-diferit', $jD, 'verificare:parola-portii-proba'));
$vechi = 'http://127.0.0.1:' . $pV;

// Captura verificată inventată, în forma lui captureaza-wordpress.php (Captura, DosarCapturi::deschideVerificat).
$dosarCaptura = $lucru . '/captura';
$intrariCaptura = [['pagina', '/'], ['pagina', '/despre/'], ['redirectionare', '/pagina-veche/'], ['raspuns', '/sitemap.xml'], ['raspuns', '/robots.txt'],
    ['cautare', '/?s=ceramica'], ['404', '/a1b2c3d4e5-inexistent/'], ['oembed', '/despre/']];
$facCaptura = static function () use ($dosarCaptura, $intrariCaptura, $vechi, $pV): string {
    mkdir($dosarCaptura . '/brut', 0770, true);
    $index = [];
    $brut = [];
    foreach ($intrariCaptura as [$fel, $cale]) {
        $url = $fel === 'oembed' ? $vechi . '/wp-json/oembed/1.0/embed?url=' . rawurlencode($vechi . $cale) : $vechi . $cale;
        [$st, $ant, $corp] = $fel === 'oembed' ? [200, [['Content-Type', 'application/json']], '{"type":"rich"}'] : comparatiePagina('vechi', $cale, '127.0.0.1:' . $pV);
        $h = hash('sha256', $url);
        @mkdir($dosarCaptura . '/brut/' . $h, 0770, true);
        $rel = 'brut/' . $h . '/chrome-win-1.corp';
        file_put_contents($dosarCaptura . '/' . $rel, $corp);
        $antete = 'HTTP/1.1 ' . $st . " X\r\n";
        foreach ($ant as [$n, $v]) {
            $antete .= $n . ': ' . $v . "\r\n";
        }
        file_put_contents($dosarCaptura . '/brut/' . $h . '/chrome-win-1.antete', $antete);
        $brut[] = ['fisier' => $rel, 'sha256' => hash('sha256', $corp)];
        $brut[] = ['fisier' => 'brut/' . $h . '/chrome-win-1.antete', 'sha256' => hash('sha256', $antete)];
        $index[] = ['fel' => $fel, 'cale' => $cale, 'url' => $url, 'referinta' => $rel, 'status' => $st, 'identice' => true];
    }
    $textIndex = (string) json_encode(['format' => 1, 'url' => $vechi, 'facuta' => date('c'), 'mod' => 'http', 'adrese' => $index], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $textManifest = (string) json_encode(['brut' => $brut], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    file_put_contents($dosarCaptura . '/index.json', $textIndex);
    file_put_contents($dosarCaptura . '/manifest.json', $textManifest);
    $textRaport = (string) json_encode(['url' => $vechi, 'probleme' => [], 'oprit' => null, 'sha256_fisiere' => ['index.json' => hash('sha256', $textIndex),
        'manifest.json' => hash('sha256', $textManifest)]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    file_put_contents($dosarCaptura . '/raport-captura.json', $textRaport);
    return hash('sha256', $textRaport);
};
$shaCaptura = $facCaptura();
// adrese.json al exportului (pista M), în forma exportatorului deploy/gazda-veche/exporta.php (felurile capturii, cu `tip` și `wp_id`;
// G-export-wp arată că cel scris de exportator trece prin citesteAdrese): lista capturii plus produsul, categoria, paginile
// WooCommerce; și adrese otrăvite.
$adrese = ['format' => 'andaxi-adrese/1', 'url' => $vechi, 'adrese' => [['fel' => 'pagina', 'cale' => '/', 'tip' => 'prima'],
    ['fel' => 'postare', 'cale' => '/produs/atelier-de-ceramica/', 'tip' => 'product', 'wp_id' => 101],
    ['fel' => 'arhiva', 'cale' => '/categorie-produs/ateliere/', 'tip' => 'product_cat', 'wp_id' => 7],
    ['fel' => 'pagina', 'cale' => '/contul-meu/', 'tip' => 'woocommerce:myaccount', 'wp_id' => 9],
    ['fel' => 'pagina', 'cale' => '/finalizare-comanda/', 'tip' => 'woocommerce:checkout', 'wp_id' => 8],
    ['fel' => 'pagina', 'cale' => '/cos/', 'tip' => 'woocommerce:cart', 'wp_id' => 6], ['fel' => '404', 'cale' => '/{aleator}-inexistent/'],
    ['fel' => 'pagina', 'cale' => '/?add-to-cart=101'], ['fel' => 'pagina', 'cale' => '/contul-meu/comenzi/', 'tip' => 'woocommerce:myaccount'],
    ['fel' => 'pagina', 'cale' => '/wp-login.php'], ['fel' => 'pagina', 'cale' => '/?mailpoet_router&endpoint=subscription'],
    ['fel' => 'pagina', 'cale' => '/?download_file=1&key=x']]];
file_put_contents($lucru . '/adrese.json', json_encode($adrese, JSON_UNESCAPED_SLASHES));
// Un fel pe care captura nu-l primește (ListaAdrese::FELURI) și alt format: același fișier merge și la captureaza-wordpress.php --lista=.
file_put_contents($lucru . '/adrese-fel-strain.json', json_encode(['adrese' => [['fel' => 'produs', 'cale' => '/produs/atelier-de-ceramica/']]]));
file_put_contents($lucru . '/adrese-alt-format.json', json_encode(['format' => 'altceva/9', 'adrese' => []]));
$configTest = ['_despre' => 'configurația inventată a testului', 'captura' => ['pagini' => []], 'harta' => ['zone' => ['global' => ['*']]],
    'http' => ['pagini_wc' => ['/contul-meu/', '/finalizare-comanda/'], 'declarate' => [['cale' => '/', 'camp' => 'cache_control', 'motiv' => 'codul comun nu pune cache public pe prima pagină (inventat)'],
        ['cale' => '*', 'camp' => 'cookie', 'motiv' => 'sesiunea site-ului nou (inventat)']],
        'dovezi' => [['id' => 'VC-HTTP-001', 'sonda' => 'P2-http'], ['id' => 'VC-HTTP-002', 'sonda' => 'P2-http(redirecționări)', 'feluri' => ['redirectionare']],
            ['id' => 'VC-HTTP-003', 'sonda' => 'P2-http(contul)', 'cai' => ['/contul-meu/']]]]];
$fisierConfig = $lucru . '/privat-paritate.json';
file_put_contents($fisierConfig, json_encode($configTest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
$baza = ['--vechi=' . $vechi, '--captura=' . $dosarCaptura, '--sha-captura=' . $shaCaptura, '--adrese=' . $lucru . '/adrese.json', '--config=' . $fisierConfig];

// Refuzurile: cod 2, nicio cerere pe niciun server.
$refuzuri = [
    'fără --iesire' => [array_merge($baza, ['--nou=http://127.0.0.1:' . $pN]), 'lipsește --iesire'],
    'ieșirea în repo' => [array_merge($baza, ['--nou=http://127.0.0.1:' . $pN, '--iesire=' . $radacina . '/storage/paritate-test']), 'e în repo'],
    'un sha256 greșit al capturii' => [array_merge(array_diff($baza, ['--sha-captura=' . $shaCaptura]), ['--sha-captura=' . str_repeat('0', 64),
        '--nou=http://127.0.0.1:' . $pN, '--iesire=' . $lucru . '/r0']), 'captura'],
    'un site nou pe http (nu local)' => [array_merge($baza, ['--nou=http://nou.exemplu.test', '--iesire=' . $lucru . '/r0']), 'doar pe https'],
    'pauza sub o secundă pe un site care nu e local' => [array_merge($baza, ['--nou=https://nou.exemplu.test', '--pauza-nou=0.2', '--iesire=' . $lucru . '/r0']), 'cel puțin 1 secundă'],
    'același site fără --buget=0' => [array_merge($baza, ['--nou=' . $vechi, '--iesire=' . $lucru . '/r0']), '--buget=0'],
    'parola porții în linia de comandă' => [array_merge($baza, ['--nou=http://127.0.0.1:' . $pN, '--parola=x', '--iesire=' . $lucru . '/r0']), 'VERIFICARE_POARTA_PAROLA'],
    '--poarta fără parola în mediu' => [array_merge($baza, ['--nou=http://127.0.0.1:' . $pN, '--poarta=verificare', '--iesire=' . $lucru . '/r0']), 'VERIFICARE_POARTA_PAROLA'],
    'fără listă de adrese' => [['--vechi=' . $vechi, '--nou=http://127.0.0.1:' . $pN, '--iesire=' . $lucru . '/r0'], 'dă lista adreselor'],
    'adrese.json cu un fel pe care captura nu-l primește' => [array_merge(array_diff($baza, ['--adrese=' . $lucru . '/adrese.json']), ['--adrese=' . $lucru
        . '/adrese-fel-strain.json', '--nou=http://127.0.0.1:' . $pN, '--iesire=' . $lucru . '/r0']), 'felurile capturii'],
    'adrese.json în alt format' => [array_merge(array_diff($baza, ['--adrese=' . $lucru . '/adrese.json']), ['--adrese=' . $lucru . '/adrese-alt-format.json',
        '--nou=http://127.0.0.1:' . $pN, '--iesire=' . $lucru . '/r0']), 'andaxi-adrese/1'],
    'o configurație cu o cheie necunoscută' => [array_merge(array_diff($baza, ['--config=' . $fisierConfig]), ['--config=' . $lucru . '/rea.json',
        '--nou=http://127.0.0.1:' . $pN, '--iesire=' . $lucru . '/r0']), 'cheie necunoscută'],
];
file_put_contents($lucru . '/rea.json', '{"http": {"dovada": []}}');
$rele = [];
foreach ($refuzuri as $nume => [$args, $asteptat]) {
    $r = $n1($args);
    if ($r['cod'] !== 2 || !str_contains($r['iesire'], $asteptat) || !str_contains($r['iesire'], 'Nu am cerut nimic')) {
        $rele[] = $nume . ': cod ' . $r['cod'] . ', ' . trim($r['iesire']);
    }
}
$verifica('refuzurile (' . count($refuzuri) . '): cod 2, motivul, „Nu am cerut nimic”', $rele === [], implode(' | ', $rele));
$verifica('refuzurile: nicio cerere spre vreun server și niciun dosar de ieșire făcut', $jurnal($jV) === [] && $jurnal($jN) === [] && $jurnal($jD) === []
    && !file_exists($lucru . '/r0') && !file_exists($radacina . '/storage/paritate-test'));

// „LA FEL” pe un site nou identic.
$t0 = microtime(true);
$r = $n1(array_merge($baza, ['--nou=http://127.0.0.1:' . $pN, '--pauza-nou=0', '--iesire=' . $lucru . '/r1']));
$cereriV = $jurnal($jV);
$cereriN = $jurnal($jN);
$verifica('site nou identic: cod 0, „REZULTAT: LA FEL”, 12 adrese (7 din captură, oembed sărit; 5 goluri de pe live), refuzate 5 (nicio cerere)', $r['cod'] === 0
    && str_contains($r['iesire'], 'REZULTAT: LA FEL') && str_contains($r['iesire'], 'adrese comparate: 12 (vechi: 7 din captură, 5 de pe live; 5 cereri')
    && str_contains($r['iesire'], 'nu le cer niciodată (pe niciun site): 5 '), $r['iesire']);
$caiV = array_map(static fn (array $x): string => (string) $x['u'], $cereriV);
sort($caiV);
$verifica('site-ul vechi: doar golurile capturii (produsul, categoria, contul, finalizarea, coșul), fiecare o dată', $caiV === ['/categorie-produs/ateliere/', '/contul-meu/',
    '/cos/', '/finalizare-comanda/', '/produs/atelier-de-ceramica/'], json_encode($caiV) ?: '');
$pauze = [];
for ($i = 1; $i < count($cereriV); $i++) {
    $pauze[] = round((float) $cereriV[$i]['t'] - (float) $cereriV[$i - 1]['t'], 3);
}
$verifica('site-ul vechi: cel mult o cerere pe secundă, văzut din jurnalul serverului (pauzele ≥ 0,98 s)', $pauze !== [] && min($pauze) >= 0.98, json_encode($pauze) ?: '');
$toate = array_merge($cereriV, $cereriN);
$rele = array_values(array_filter($toate, static fn (array $x): bool => preg_match(comparatieTiparInterzis(), (string) $x['u']) === 1 || $x['m'] !== 'GET' || $x['cookie']
    || $x['ua'] !== \App\Support\ImportWordPress\Captura\Cereri::UA['chrome-win'] || str_contains((string) $x['u'], '/wp-content/') || str_contains((string) $x['u'], 'oembed')));
$verifica('nicio adresă otrăvită (coș, MailPoet, descărcare, admin, logare, sub-paginile contului și finalizării, wc-ajax, wc-api, wp-json, utm_), '
    . 'nicio foaie sau poză, niciun oembed, pe niciun site; doar GET, fără cookie, UA-ul capturii', $rele === [] && count($cereriN) === 12, json_encode($rele) ?: '');
$dosarR1 = $lucru . '/r1';
$verifica('ieșirea: dosarul 0700, cele trei fișiere 0600 (raportul, textul, dovezile)', is_dir($dosarR1) && (fileperms($dosarR1) & 0777) === 0700
    && array_filter(['paritate-http.json', 'paritate-http.txt', 'dovezi-p2-http.json'], static fn (string $f): bool => (@fileperms($dosarR1 . '/' . $f) & 0777) !== 0600) === []);
$dovezi1 = json_decode((string) @file_get_contents($dosarR1 . '/dovezi-p2-http.json'), true);
$verifica('dovezile P2-http: trei, toate „trecut”, cu sha256-ul raportului', is_array($dovezi1) && count($dovezi1['dovezi'] ?? []) === 3
    && array_column($dovezi1['dovezi'], 'stare') === ['trecut', 'trecut', 'trecut'] && ($dovezi1['sha256_raport'] ?? '') === hash_file('sha256', $dosarR1 . '/paritate-http.json'),
    json_encode($dovezi1, JSON_UNESCAPED_UNICODE) ?: '');
$scrie('  INFO  durata rulării „LA FEL”: ' . round(microtime(true) - $t0, 1) . ' s');

// „DIFERĂ” pe site-ul nou cu diferențe plantate (și cu poarta copiei de verificare).
@unlink($jV);
$r = $n1(array_merge($baza, ['--nou=http://127.0.0.1:' . $pD, '--pauza-nou=0', '--poarta=verificare', '--iesire=' . $lucru . '/r2']),
    ['VERIFICARE_POARTA_PAROLA' => 'parola-portii-proba']);
$raport2 = json_decode((string) @file_get_contents($lucru . '/r2/paritate-http.json'), true);
$gasite = [];
$declarate = [];
foreach ((array) ($raport2['randuri'] ?? []) as $rand) {
    foreach ($rand['stari'] as $camp => $stare) {
        if ($stare === 'diferă') {
            $gasite[] = $rand['cale'] . ' ' . $camp;
        } elseif ($stare === 'declarat') {
            $declarate[] = $rand['cale'] . ' ' . $camp;
        }
    }
}
sort($gasite);
$asteptate = array_values(array_filter(array_map(static fn (array $d): string => $d[0] . ' ' . $d[1], comparatieDiferente()),
    static fn (string $x): bool => !in_array($x, ['/ cache_control', '/ cookie'], true)));
sort($asteptate);
$verifica('site nou cu diferențe: cod 1, „REZULTAT: DIFERĂ”, exact diferențele plantate (titlul, og, canonical, JSON-LD, codul, H1, textul, robots), '
    . 'Cache-Control și cookie-ul primei pagini declarate', $r['cod'] === 1 && str_contains($r['iesire'], 'REZULTAT: DIFERĂ') && $gasite === $asteptate
    && $declarate === ['/ cache_control', '/ cookie'] && str_contains($r['iesire'], 'cookie declarat: 1') && str_contains($r['iesire'], 'sesiunea site-ului nou (inventat)')
    && str_contains($r['iesire'], 'titlu diferă: 1') && str_contains($r['iesire'], '/pagina-veche/ (301 → 302)'),
    json_encode(['gasite' => $gasite, 'asteptate' => $asteptate, 'declarate' => $declarate]) . "\n" . $r['iesire']);
$verifica('poarta copiei: fiecare cerere spre site-ul nou cu parola; site-ul vechi fără', array_filter($jurnal($jD), static fn (array $x): bool => !$x['parola']) === []
    && array_filter($jurnal($jV), static fn (array $x): bool => $x['parola']) === [] && $jurnal($jD) !== []);
$dovezi2 = json_decode((string) @file_get_contents($lucru . '/r2/dovezi-p2-http.json'), true);
$verifica('dovezile pe diferențe: VC-HTTP-001 (toate) picat, VC-HTTP-002 (redirecționările: 302) picat, VC-HTTP-003 (contul, neatins) trecut',
    is_array($dovezi2) && array_column($dovezi2['dovezi'] ?? [], 'stare') === ['picat', 'picat', 'trecut'], json_encode($dovezi2, JSON_UNESCAPED_UNICODE) ?: '');
$r = $n1(array_merge($baza, ['--nou=http://127.0.0.1:' . $pD, '--pauza-nou=0', '--poarta=verificare', '--iesire=' . $lucru . '/r3']),
    ['VERIFICARE_POARTA_PAROLA' => 'alta-parola']);
$verifica('poarta cu o parolă greșită: „OPRIT”, cod 1, niciun raport', $r['cod'] === 1 && str_contains($r['iesire'], 'OPRIT: poarta site-ului nou a răspuns 401')
    && !file_exists($lucru . '/r3/paritate-http.json'), $r['iesire']);

// Bugetul: două cereri spre site-ul vechi, restul golurilor necerute, PARȚIAL.
@unlink($jV);
$r = $n1(array_merge($baza, ['--nou=http://127.0.0.1:' . $pN, '--pauza-nou=0', '--buget=2', '--iesire=' . $lucru . '/r4']));
$dovezi4 = json_decode((string) @file_get_contents($lucru . '/r4/dovezi-p2-http.json'), true);
$verifica('bugetul de 2 cereri: exact 2 cereri spre site-ul vechi, 3 adrese necerute, „REZULTAT: PARȚIAL”, cod 1, dovezile picate', $r['cod'] === 1
    && count($jurnal($jV)) === 2 && str_contains($r['iesire'], '3 necerute (bugetul s-a terminat)') && str_contains($r['iesire'], 'REZULTAT: PARȚIAL')
    && array_unique(array_column((array) ($dovezi4['dovezi'] ?? []), 'stare')) === ['picat'], $r['iesire']);

// După comutare: domeniul e al site-ului nou, site-ul vechi doar captura (--buget=0), golurile necomparate.
@unlink($jV);
$r = $n1(array_merge(array_diff($baza, ['--adrese=' . $lucru . '/adrese.json']), ['--nou=' . $vechi, '--buget=0', '--pauza-nou=0', '--iesire=' . $lucru . '/r5']));
$verifica('după comutare (--nou = --vechi, --buget=0): doar adresele capturii, cerute o dată fiecare, „LA FEL” (site-ul de probă e chiar cel capturat)',
    $r['cod'] === 0 && str_contains($r['iesire'], 'REZULTAT: LA FEL') && count($jurnal($jV)) === 7, $r['iesire']);

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== C. Dovezile P2-http în raportul de paritate (tools/dev/paritate-wp/raport.cjs --dovezi=)');
$node = trim((string) shell_exec('command -v node 2>/dev/null'));
if ($node === '') {
    $verifica('node există (raport.cjs)', false, 'node lipsește din PATH');
} else {
    $verificare = ['puncte' => [
        ['id' => 'VC-HTTP-001', 'zona' => 'global', 'clasa' => 'N', 'critic' => true, 'sonde' => ['P2-http'], 'latimi' => '-', 'felie' => 1, 'diferenta_declarata' => null],
        ['id' => 'VC-HTTP-002', 'zona' => 'global', 'clasa' => 'N', 'critic' => true, 'sonde' => ['P2-http(redirecționări)'], 'latimi' => '-', 'felie' => 1, 'diferenta_declarata' => null],
        ['id' => 'VC-HTTP-003', 'zona' => 'global', 'clasa' => 'N', 'critic' => false, 'sonde' => ['P2-http(contul)'], 'latimi' => '-', 'felie' => 1, 'diferenta_declarata' => null],
    ]];
    file_put_contents($lucru . '/verificare.json', json_encode($verificare, JSON_UNESCAPED_UNICODE));
    @mkdir($lucru . '/ref', 0770);
    @mkdir($lucru . '/cand', 0770);
    file_put_contents($lucru . '/comparatii.json', json_encode(['felie' => 1, 'referinta' => $lucru . '/ref', 'candidat' => $lucru . '/cand', 'rezultate' => []]));
    $raportCjs = static function (string $dovezi, string $iesire) use ($node, $radacina, $lucru, $fisierConfig): array {
        $p = proc_open([$node, $radacina . '/tools/dev/paritate-wp/raport.cjs', 'scrie', '--comparatii=' . $lucru . '/comparatii.json', '--verificare=' . $lucru . '/verificare.json',
            '--config=' . $fisierConfig, '--iesire=' . $iesire, '--dovezi=' . $dovezi, '--commit=' . str_repeat('ab12', 10), '--amprenta-baza=proba'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina);
        $out = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
        fclose($pipe[1]);
        fclose($pipe[2]);
        return ['cod' => proc_close($p), 'iesire' => $out, 'raport' => json_decode((string) @file_get_contents($iesire . '/raport.json'), true)];
    };
    $stari = static fn (?array $rap): array => array_map(static fn (array $p): string => $p['id'] . ' ' . $p['stare'], (array) ($rap['puncte'] ?? []));
    $a = $raportCjs($lucru . '/r1/dovezi-p2-http.json', $lucru . '/raport-la-fel');
    $verifica('raport.cjs cu dovezile „LA FEL”: cod 0, verdictul „trecut”, fiecare punct trecut cu dovada lui paritate-http', $a['cod'] === 0 && ($a['raport']['verdict'] ?? '') === 'trecut'
        && $stari($a['raport']) === ['VC-HTTP-001 trecut', 'VC-HTTP-002 trecut', 'VC-HTTP-003 trecut']
        && str_contains((string) json_encode($a['raport']['puncte'][1]['sonde'] ?? [], JSON_UNESCAPED_UNICODE), 'dovezi-p2-http.json: paritate-http:'), $a['iesire']);
    $b = $raportCjs($lucru . '/r2/dovezi-p2-http.json', $lucru . '/raport-diferit');
    $verifica('raport.cjs cu dovezile „DIFERĂ”: cod 1, verdictul „picat”, doar punctele atinse picate', $b['cod'] === 1 && ($b['raport']['verdict'] ?? '') === 'picat'
        && $stari($b['raport']) === ['VC-HTTP-001 picat', 'VC-HTTP-002 picat', 'VC-HTTP-003 trecut'], $b['iesire']);
    $p = proc_open([$node, $radacina . '/tools/dev/paritate-wp/raport.cjs', 'verifica', $lucru . '/raport-la-fel/raport.json'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina);
    $out = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
    fclose($pipe[1]);
    fclose($pipe[2]);
    $verifica('raport.cjs verifica: sha256-ul raportului cu dovezile P2-http e cel scris', proc_close($p) === 0, $out);

    // Pasul 11 (--paritate-ok= al adoptării, deploy/lib/paritate.php): același sha256 ca raport.cjs, fără Node.
    require_once $radacina . '/deploy/lib/paritate.php';
    $bun = $lucru . '/raport-la-fel/raport.json';
    $shaBun = (string) (json_decode((string) file_get_contents($bun), true)['sha256'] ?? '');
    $commit = str_repeat('ab12', 10);
    $shaCfg = hash_file('sha256', $fisierConfig);
    $pb = static fn (string $f, ?string $sha, string $c = '', ?string $cfg = 'implicit'): array => \Platforma\Deploy\RaportParitate::probleme($f, $sha, $c !== '' ? $c : $commit,
        $cfg === 'implicit' ? $shaCfg : $cfg);
    $schimbat = $lucru . '/raport-schimbat.json';
    file_put_contents($schimbat, str_replace('"verdict": "picat"', '"verdict": "trecut"', (string) file_get_contents($lucru . '/raport-diferit/raport.json')));
    $verificare2 = $verificare;
    $verificare2['puncte'][] = ['id' => 'VC-HTTP-009', 'zona' => 'global', 'clasa' => 'N', 'critic' => false, 'sonde' => ['P2-http'], 'latimi' => '-', 'felie' => 2,
        'diferenta_declarata' => null];
    file_put_contents($lucru . '/verificare.json', json_encode($verificare2, JSON_UNESCAPED_UNICODE));
    $c2 = $raportCjs($lucru . '/r1/dovezi-p2-http.json', $lucru . '/raport-felie');
    $shaFelie = (string) ($c2['raport']['sha256'] ?? '');
    // Numerele cu virgulă ale unui raport (diferențe de pixeli, dreptunghiuri, durate) în forma lui JSON.stringify, semnat ca semnatura()
    // din raport.cjs: json_encode le-ar scrie altfel (1.2e-5, 1.0e+21) și pasul 11 ar refuza un raport bun.
    $numere = $lucru . '/raport-numere.json';
    $p = proc_open([$node, '-e', 'const fs=require("fs"),c=require("crypto");const r=JSON.parse(fs.readFileSync(process.argv[1]));'
        . 'r.proba_numere={mici:[0.000012,1.5e-7,-3.75e-9,0.1],mari:[1e21,1e20,123456789012345680000,2.5e+25],fractii:[12.25,0.30000000000000004,123.5]};'
        . 'r.sha256=c.createHash("sha256").update(JSON.stringify({...r,sha256:""})).digest("hex");fs.writeFileSync(process.argv[2],JSON.stringify(r,null,1));'
        . 'process.stdout.write(r.sha256)', $bun, $numere], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina);
    $shaNumere = trim((string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]));
    fclose($pipe[1]);
    fclose($pipe[2]);
    proc_close($p);
    $cazuri = [
        'raportul bun, cu sha256-ul dat' => [$pb($bun, $shaBun), []],
        'un raport bun cu numere mici, mari și cu virgulă (forma lui JSON.stringify)' => [$pb($numere, $shaNumere), []],
        'fără --sha-paritate' => [$pb($bun, null), ['lipsește --sha-paritate']],
        'alt sha256 dat' => [$pb($bun, str_repeat('0', 64)), ['nu e cel pe care ți l-am dat']],
        'un raport „picat”' => [$pb($lucru . '/raport-diferit/raport.json', (string) ($b['raport']['sha256'] ?? '')), ['verdictul raportului de paritate e „picat”']],
        'un raport „picat” schimbat de mână în „trecut”' => [$pb($schimbat, (string) ($b['raport']['sha256'] ?? '')), ['a fost schimbat după ce a fost scris']],
        'alt cod decât versiunea' => [$pb($bun, $shaBun, str_repeat('cd34', 10)), ['făcut pe alt cod']],
        'altă configurație decât cea de pe server' => [$pb($bun, $shaBun, '', str_repeat('1', 64)), ['altă configurație']],
        'o felie cu puncte în așteptare' => [$pb($lucru . '/raport-felie/raport.json', $shaFelie), ['1 puncte „în așteptare”']],
        'un fișier care nu e raport' => [$pb($fisierConfig, $shaBun), ['nu e un raport al harness-ului']],
    ];
    $rele = [];
    foreach ($cazuri as $nume => [$probleme, $asteptate]) {
        $ok = $asteptate === [] ? $probleme === [] : array_filter($asteptate, static fn (string $a): bool => !str_contains(implode(' | ', $probleme), $a)) === [];
        if (!$ok) {
            $rele[] = $nume . ': ' . (implode(' | ', $probleme) ?: 'nicio problemă');
        }
    }
    $verifica('pasul 11 (deploy/lib/paritate.php, --paritate-ok= --sha-paritate=): sha256-ul recalculat ca raport.cjs; bun doar raportul „trecut”, nemodificat, '
        . 'cel dat, pe codul versiunii, cu configurația de pe server, fără puncte în așteptare', $rele === [], implode(' || ', $rele));
}

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== D. amprenta-site.php pe site-ul vechi (linkurile otrăvite din prima pagină și din harta site-ului)');
@unlink($jV);
$p = proc_open([PHP_BINARY, $radacina . '/tools/verificare/amprenta-site.php', '--baza=' . $vechi, '--iesire=' . $lucru . '/amprenta.tsv', '--pauza=0'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina);
$out = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
fclose($pipe[1]);
fclose($pipe[2]);
$codA = proc_close($p);
$cereriA = $jurnal($jV);
$releA = array_values(array_filter($cereriA, static fn (array $x): bool => preg_match(comparatieTiparInterzis(), (string) $x['u']) === 1 || $x['m'] !== 'GET' || $x['cookie']));
$verifica('amprenta-site.php: amprenta scrisă, nicio adresă otrăvită cerută (doar GET, fără cookie), cele bune din prima pagină da (?s=, ?p=, ?orderby=)',
    $codA === 0 && $releA === [] && in_array('/?s=ceramica', array_column($cereriA, 'u'), true) && in_array('/categorie-produs/ateliere/?orderby=price', array_column($cereriA, 'u'), true)
    && preg_match('/sărite: [1-9][0-9]* adrese pe care unealta nu le cere niciodată/', $out) === 1, $out . "\n" . json_encode($releA));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== E. compara-date-wp.php (N3): oglinda WordPress (fixtura WooCommerce) față de baza site-ului nou importată');
require_once __DIR__ . '/lib/wordpress-proba.php';
$socket = (string) (getenv('CMS_DEV_SOCK') ?: ini_get('pdo_mysql.default_socket'));
$utilizatorDb = (string) (getenv('CMS_DEV_DB_USER') ?: 'root');
$parolaDb = (string) (getenv('CMS_DEV_DB_PAROLA') ?: '');
$root = new PDO('mysql:unix_socket=' . $socket . ';charset=utf8mb4', $utilizatorDb, $parolaDb, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$bazaWp = 'cms_cmp_wp';
$bazaSite = 'cms_cmp_site';
register_shutdown_function(static function () use ($root, $bazaWp, $bazaSite): void {
    if (getenv('CMS_DEV_PASTREAZA') !== '1') {
        foreach ([$bazaWp, $bazaSite] as $b) {
            try {
                $root->exec('DROP DATABASE IF EXISTS `' . $b . '`');
            } catch (Throwable) {
            }
        }
    }
});
$conectare = static fn (string $b): PDO => new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $b . ';charset=utf8mb4', $utilizatorDb, $parolaDb,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$dosarWp = $lucru . '/wp';
wordpressProba($root, $bazaWp, $dosarWp, ['prefix' => 'wp_', 'divi4' => true]);
$wpDb = $conectare($bazaWp);
foreach (preg_split('/;\n/', (string) file_get_contents(__DIR__ . '/fixturi-wp/woocommerce.sql')) as $instr) {
    $instr = trim((string) preg_replace('/^--.*$/m', '', $instr));
    if ($instr !== '') {
        $wpDb->exec($instr);
    }
}
// Un produs-eveniment (pista K): două zile, cu detaliile lor în forma pluginului calendarului.
$detaliu = static fn (string $oi, string $os): array => ['all_day' => '0', 'duration_type' => 'single', 'end_date' => '', 'start_time' => $oi, 'end_time' => $os, 'note' => ''];
$wpDb->prepare("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (5002, '_available_dates', ?), (5002, '_available_date_details', ?)")
    ->execute([serialize(['2030-03-01', '2030-03-08']), serialize(['2030-03-01' => $detaliu('10:00', '13:00'), '2030-03-08' => $detaliu('10:00', '13:00')])]);
$root->exec('DROP DATABASE IF EXISTS `' . $bazaSite . '`');
$root->exec('CREATE DATABASE `' . $bazaSite . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
@mkdir($lucru . '/licenta', 0770, true);
$p = proc_open([$radacina . '/tools/dev/php.sh', 'scripts/install.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina,
    array_merge(getenv(), ['CMS_DEV_DB' => $bazaSite, 'CMS_DEV_LICENTA_DOSAR' => $lucru . '/licenta']));
$outI = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
fclose($pipe[1]);
fclose($pipe[2]);
$codI = proc_close($p);
$site = $conectare($bazaSite);
$plan = \App\Support\ImportWordPress\WooCommerce\PlanWooCommerce::fa(new \App\Support\ImportWordPress\WooCommerce\SursaWooCommerce(
    \App\Support\ImportWordPress\SursaWordPress::deschide(\App\Support\ImportWordPress\ConfigWordPress::citeste($dosarWp))));
$site->beginTransaction();
\App\Support\ImportWordPress\WooCommerce\ScriereWooCommerce::aplica($site, $plan);
$site->commit();
$verifica('pregătirea: install.php pe baza nouă, importul WooCommerce al fixturii (3 produse, 3 comenzi, 2 zile ale produsului-eveniment)', $codI === 0
    && $plan->probleme === [] && (int) $site->query('SELECT COUNT(*) FROM products WHERE wc_id IS NOT NULL')->fetchColumn() === 3
    && (int) $site->query('SELECT COUNT(*) FROM orders WHERE wc_id IS NOT NULL')->fetchColumn() === 3
    && (int) $site->query('SELECT COUNT(*) FROM produse_date WHERE activ = 1')->fetchColumn() === 2, $outI . ' ' . implode(' | ', $plan->probleme));
$sumeWp = static function () use ($wpDb): array {
    $r = [];
    foreach ($wpDb->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $r[$t] = (string) $wpDb->query('CHECKSUM TABLE `' . $t . '`')->fetch()['Checksum'];
    }
    return $r;
};
$sumeSite = static function () use ($site): array {
    $r = [];
    foreach (['products', 'orders', 'produse_date', 'settings'] as $t) {
        $r[$t] = (string) $site->query('CHECKSUM TABLE `' . $t . '`')->fetch()['Checksum'];
    }
    return $r;
};
$inainteWp = $sumeWp();
$inainteSite = $sumeSite();
/** compara-date-wp.php pe baza site-ului de probă. @return array{cod: int, iesire: string} */
$n3 = static function (array $argumente, array $mediu = []) use ($radacina, $bazaSite): array {
    $p = proc_open(array_merge([$radacina . '/tools/dev/php.sh', 'scripts/compara-date-wp.php'], $argumente), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina,
        array_merge(getenv(), ['CMS_DEV_DB' => $bazaSite], $mediu));
    $iesire = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
    fclose($pipe[1]);
    fclose($pipe[2]);
    return ['cod' => proc_close($p), 'iesire' => $iesire];
};
$rele = [];
foreach ([
    'fără --wp' => [['--iesire=' . $lucru . '/d0'], '--wp='],
    'ieșirea în repo' => [['--wp=' . $dosarWp, '--iesire=' . $radacina . '/storage/compara-test'], 'e în repo'],
    '--calendar fără --url' => [['--wp=' . $dosarWp, '--iesire=' . $lucru . '/d0', '--calendar=/calendar/'], 'cere și --url'],
    'un site nou pe http (nu local)' => [['--wp=' . $dosarWp, '--iesire=' . $lucru . '/d0', '--url=http://nou.exemplu.test'], 'doar pe https'],
    'parola porții în linia de comandă' => [['--wp=' . $dosarWp, '--iesire=' . $lucru . '/d0', '--parola=x'], 'argument necunoscut'],
] as $nume => [$args, $asteptat]) {
    $r = $n3($args);
    if ($r['cod'] !== 2 || !str_contains($r['iesire'], $asteptat)) {
        $rele[] = $nume . ': cod ' . $r['cod'] . ', ' . trim($r['iesire']);
    }
}
$verifica('compara-date-wp.php: refuzurile (cod 2, nimic citit, nimic scris)', $rele === [] && !file_exists($lucru . '/d0'), implode(' | ', $rele));

// Paginile site-ului nou, randate cu codul site-ului (prețul ca wc_price, calendarul cu RandareCalendar), servite static.
$pH = $port + 3;
$docroot = $lucru . '/pagini-nou';
$randeaza = static function (?array $pretGresit = null) use ($site, $docroot): void {
    \App\Support\MagazinWc\Setari::reseteaza();
    exec('rm -rf ' . escapeshellarg($docroot));
    foreach ($site->query('SELECT * FROM products WHERE wc_id IS NOT NULL AND is_active = 1')->fetchAll() as $pr) {
        $cale = \App\Support\MagazinWc\Produse::adresa($pr);
        $pret = \App\Support\MagazinWc\Produse::pret($pr);
        if ($pretGresit !== null && (int) $pr['wc_id'] === $pretGresit[0]) {
            $pret = $pretGresit[1];
        }
        $html = (float) $pr['price'] > $pret
            ? '<del aria-hidden="true">' . \App\Support\MagazinWc\Pret::html($site, (float) $pr['price']) . '</del> <ins>' . \App\Support\MagazinWc\Pret::html($site, $pret) . '</ins>'
            : \App\Support\MagazinWc\Pret::html($site, $pret);
        @mkdir($docroot . $cale, 0770, true);
        file_put_contents($docroot . $cale . 'index.html', '<!DOCTYPE html><html><head><title>' . htmlspecialchars((string) $pr['name']) . '</title></head><body>'
            . '<div class="et_pb_module et_pb_wc_price"><p class="price">' . $html . '</p></div></body></html>');
    }
    @mkdir($docroot . '/calendar-exemplu', 0770, true);
    file_put_contents($docroot . '/calendar-exemplu/index.html', '<!DOCTYPE html><html><body><div class="wc-products-calendar" data-events="'
        . \App\Support\CadruCapturat\Regiuni::jsonAttrWp(\App\Support\DateEvenimente\RandareCalendar::evenimente($site, '/calendar-exemplu/')) . '"></div></body></html>');
};
$randeaza();
$servere['pagini'] = proc_open(['/bin/sh', '-c', 'exec "$0" -S 127.0.0.1:' . $pH . ' -t ' . escapeshellarg($docroot), PHP_BINARY],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipe, $lucru);
for ($i = 0; $i < 100 && ($f = @fsockopen('127.0.0.1', $pH, $en, $es, 0.2)) === false; $i++) {
    usleep(100000);
}
$argsN3 = ['--wp=' . $dosarWp, '--url=http://127.0.0.1:' . $pH, '--calendar=/calendar-exemplu/', '--pauza=0'];
$r = $n3(array_merge($argsN3, ['--iesire=' . $lucru . '/d1']));
$verifica('după import: „REZULTAT: LA FEL”, cod 0; comenzile pe stare cu sumele lor, produsele (prețul, reducerea programată, stocul, datele), prețul afișat '
    . 'pe paginile celor 2 produse active și cele 2 zile ale calendarului, față de oglindă', $r['cod'] === 0 && str_contains($r['iesire'], 'REZULTAT: LA FEL')
    && preg_match('/OK\s+processing\s+1\s/', $r['iesire']) === 1 && str_contains($r['iesire'], 'comparate 3 (') && str_contains($r['iesire'], 'datele evenimentelor la 1)')
    && str_contains($r['iesire'], 'prețul afișat comparat pe 2 produse') && str_contains($r['iesire'], 'calendarul /calendar-exemplu/: 2 evenimente'), $r['iesire']);
$verifica('ieșirea: dosarul 0700, compara-date.txt și .json 0600; în ea doar numere, stări, id-uri și slug-uri (niciun email, nicio adresă a fixturii)',
    (fileperms($lucru . '/d1') & 0777) === 0700 && (fileperms($lucru . '/d1/compara-date.json') & 0777) === 0600
    && preg_match('/@|example\.invalid|Strada/i', (string) file_get_contents($lucru . '/d1/compara-date.txt') . (string) file_get_contents($lucru . '/d1/compara-date.json')) !== 1
    && preg_match('/@|example\.invalid/i', $r['iesire']) !== 1);
$verifica('ambele baze neatinse (CHECKSUM TABLE): oglinda și site-ul nou doar citite', $sumeWp() === $inainteWp && $sumeSite() === $inainteSite);

// Diferențele plantate în baza site-ului nou (și o pagină cu alt preț afișat): fiecare numită.
$site->exec('UPDATE products SET price = price + 1 WHERE wc_id = 5002');
$site->exec('UPDATE products SET stock = stock + 3 WHERE wc_id = 5002');
$site->exec("UPDATE produse_date d JOIN products p ON p.id = d.product_id SET d.activ = 0 WHERE p.wc_id = 5002 AND d.data_inceput = '2030-03-08'");
$site->exec("UPDATE orders SET wc_status = 'wc-cancelled' WHERE wc_id = (SELECT MIN(wc_id) FROM (SELECT wc_id FROM orders WHERE wc_id IS NOT NULL) x)");
$site->exec('UPDATE products SET is_active = 1 WHERE wc_id = 5003');
$randeaza([5001, 1.0]);
$r = $n3(array_merge($argsN3, ['--iesire=' . $lucru . '/d2']));
$verifica('diferențele plantate: cod 1, „DIFERĂ”, numite: comenzile (o stare schimbată), prețul, stocul și zilele produsului-eveniment, o ciornă activată, '
    . 'prețul afișat greșit pe o pagină (baza bună) și calendarul (ziua lipsă, prețul)', $r['cod'] === 1 && str_contains($r['iesire'], 'REZULTAT: DIFERĂ') && str_contains($r['iesire'], 'DIFERĂ comenzi: 2')
    && preg_match('/5002 \([^)]*\) pret: \d+\.\d\d → \d+\.\d\d/', $r['iesire']) === 1 && preg_match('/5002 \([^)]*\) stoc: 12 → 15/', $r['iesire']) === 1
    && str_contains($r['iesire'], 'date: 2030-03-01,2030-03-08 → 2030-03-01') && preg_match('/5003 \([^)]*\) activ: 0 → 1/', $r['iesire']) === 1
    && preg_match('/5001 \([^)]*\) \/product\/[^ ]+ prețul afișat: 300\.00 redus 250\.00 → 300\.00 redus 1\.00/', $r['iesire']) === 1 && str_contains($r['iesire'], 'DIFERĂ calendar') && str_contains($r['iesire'], '5002 zilele: 2030-03-01,2030-03-08 → 2030-03-01'),
    $r['iesire']);

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== F. fum-magazin.php (N4): coșul și finalizarea doar pe site-ul nou');
@mkdir($lucru . '/sesiuni', 0770, true);
$pM = $port + 4;
$pL = $port + 5;
$jM = $lucru . '/jurnal-magazin.jsonl';
$jL = $lucru . '/jurnal-magazin-live.jsonl';
$verifica('serverele de probă ale magazinului pornesc (Stripe de test și Stripe live)', $porneste('magazin', $pM, 'magazin', $jM) && $porneste('magazin-live', $pL, 'magazin-live', $jL));
$n4 = static function (array $argumente, array $mediu = []) use ($radacina): array {
    $p = proc_open(array_merge([PHP_BINARY, $radacina . '/tools/verificare/fum-magazin.php'], $argumente), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina,
        array_merge(['PATH' => (string) getenv('PATH')], $mediu));
    $iesire = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
    fclose($pipe[1]);
    fclose($pipe[2]);
    return ['cod' => proc_close($p), 'iesire' => $iesire];
};
@unlink($jV);
$rele = [];
foreach ([
    'fără --produs' => [['--url=http://127.0.0.1:' . $pM], '--produs'],
    'o adresă cu cale' => [['--url=http://127.0.0.1:' . $pM . '/x', '--produs=/product/atelier-de-proba/'], '--url'],
    'un site pe http (nu local)' => [['--url=http://nou.exemplu.test', '--produs=/product/atelier-de-proba/'], 'doar pe https'],
    'o adresă de email care nu e inventată' => [['--url=http://127.0.0.1:' . $pM, '--produs=/product/atelier-de-proba/', '--email=client@gmail.com'], 'inventată'],
    'parola porții în linia de comandă' => [['--url=http://127.0.0.1:' . $pM, '--produs=/product/atelier-de-proba/', '--parola=x'], 'argument necunoscut'],
] as $nume => [$args, $asteptat]) {
    $r = $n4($args);
    if ($r['cod'] !== 2 || !str_contains($r['iesire'], $asteptat)) {
        $rele[] = $nume . ': cod ' . $r['cod'] . ', ' . trim($r['iesire']);
    }
}
$verifica('fum-magazin.php: refuzurile (cod 2), nicio cerere', $rele === [] && $jurnal($jM) === [], implode(' | ', $rele));
$r = $n4(['--url=' . $vechi, '--produs=/produs/atelier-de-ceramica/', '--checkout=/finalizare-comanda/', '--plaseaza']);
$cereriVechi = $jurnal($jV);
$verifica('pe site-ul vechi (WordPress): paza oprește după /_andaxi/ping, cod 1; o singură cerere GET, nimic pus în coș, nicio comandă', $r['cod'] === 1
    && str_contains($r['iesire'], 'NU    paza: /_andaxi/ping') && count($cereriVechi) === 1 && $cereriVechi[0]['u'] === '/_andaxi/ping' && $cereriVechi[0]['m'] === 'GET',
    $r['iesire'] . json_encode($cereriVechi));
$r = $n4(['--url=http://127.0.0.1:' . $pM, '--produs=/product/atelier-de-proba/']);
$verifica('pe site-ul nou (oglinda locală), fără --plaseaza: paza, produsul cu ziua aleasă adăugat, coșul plutitor cu 1 produs, coșul, finalizarea cu jetonul, '
    . 'Stripe fără cheie live; „TRECE”, nicio comandă', $r['cod'] === 0 && str_contains($r['iesire'], 'REZULTAT: TRECE') && str_contains($r['iesire'], 'DA    coșul plutitor (/api/wc/cos-plutitor): 1 produse')
    && !in_array('/api/wc/checkout', array_column($jurnal($jM), 'u'), true), $r['iesire']);
@unlink($jM);
$r = $n4(['--url=http://127.0.0.1:' . $pM, '--produs=/product/atelier-de-proba/', '--plaseaza']);
$posturi = array_values(array_map(static fn (array $x): string => (string) $x['u'], array_filter($jurnal($jM), static fn (array $x): bool => $x['m'] === 'POST')));
$verifica('cu --plaseaza: comanda plasată cu date inventate (jetonul, Origin), pagina plății cu Stripe în modul de test, coșul golit; „TRECE”; doar două POST-uri, '
    . 'ambele spre site-ul nou', $r['cod'] === 0 && str_contains($r['iesire'], 'DA    comanda plasată: 302 → /checkout/order-pay/7/')
    && str_contains($r['iesire'], 'Stripe în modul de test') && str_contains($r['iesire'], 'DA    coșul golit') && $posturi === ['/product/atelier-de-proba/', '/api/wc/checkout'],
    $r['iesire'] . json_encode($posturi));
$r = $n4(['--url=http://127.0.0.1:' . $pL, '--produs=/product/atelier-de-proba/', '--plaseaza']);
$verifica('o cheie Stripe live pe finalizare: oprit înaintea comenzii, „PICĂ”, cod 1, nicio comandă', $r['cod'] === 1 && str_contains($r['iesire'], 'NU    Stripe: nicio cheie live')
    && !in_array('/api/wc/checkout', array_column($jurnal($jL), 'u'), true), $r['iesire']);
$verifica('pe tot testul, site-ul vechi n-a primit niciun POST și nicio adăugare în coș', array_filter($jurnal($jV), static fn (array $x): bool => $x['m'] !== 'GET'
    || preg_match(comparatieTiparInterzis(), (string) $x['u']) === 1) === []);

$opreste();
$scrie('');
$scrie('REZUMAT G-comparatie: ' . $trecute . ' trecute, ' . $esuate . ' eșuate');
exit($esuate === 0 ? 0 : 1);
