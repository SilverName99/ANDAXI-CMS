<?php

declare(strict_types=1);

// Căile site-ului (.env, storage/, docroot-ul cu uploads/): App\Support\Paths, încărcat aici fiindcă tot ce urmează
// până la bootstrap.php rulează înaintea autoloader-ului. În așezarea din Etapa 2 sunt ale dosarului site-ului și ale
// public_html/ lui (stub-ul din deploy/stub/), nu ale versiunii de cod. Întâi jurnalul erorilor PHP al site-ului
// (storage/logs/php.log, dacă serverul nu are deja unul), ca și erorile de dinaintea bootstrap-ului să ajungă în el.
require_once __DIR__ . '/../src/Support/Paths.php';
\App\Support\Paths::alegeJurnalulPhp();

// Jurnalul erorilor fatale (din vertij, VT-C3, 4ac772b): o eroare fatală care oprește randarea lasă un rând în
// storage/logs/fatal.log al site-ului (momentul, calea cererii, mesajul, fișierul și linia), ca o pagină trunchiată
// să se poată explica. Doar calea, fără query string: acolo pot sta tokenuri (linkuri de plată, resetări, confirmări).
register_shutdown_function(static function (): void {
    $eroare = error_get_last();
    if ($eroare === null || !in_array($eroare['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        return;
    }
    $cale = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
    $dosar = \App\Support\Paths::stocareSite('logs');
    if (!is_dir($dosar) || !is_writable($dosar)) {
        return;
    }
    @file_put_contents(
        $dosar . '/fatal.log',
        date('c') . '  ' . ($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . $cale . "\n  " . $eroare['message']
            . "\n  in " . $eroare['file'] . ':' . $eroare['line'] . "\n\n",
        FILE_APPEND | LOCK_EX
    );
});

// Poarta (App\Support\Verificare, docs/VERIFICARE.md), prima, înaintea fișierelor încărcate,
// a stratului SEO și a sesiunii: un site fără bază configurată (deploy proaspăt, fără .env)
// răspunde 503 „neconfigurat”, nu paginile aplicației; site-ul de verificare
// (SITE_COPIE_VERIFICARE=1) cere parola și e noindex. Altfel nu face nimic.
require_once __DIR__ . '/../src/Support/Verificare.php';
\App\Support\Verificare::poarta();

// Serve /uploads/ files directly from disk; avoids 502 when nginx forwards missing static files to PHP.
(static function (): void {
    $reqPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
    if (!str_starts_with($reqPath, '/uploads/')) {
        return;
    }
    // Prevent path traversal
    $resolved = realpath(\App\Support\Paths::public() . $reqPath);
    $uploadsRoot = realpath(\App\Support\Paths::uploads());
    if ($resolved === false || $uploadsRoot === false || !str_starts_with($resolved, $uploadsRoot . DIRECTORY_SEPARATOR)) {
        // Site-ul de verificare (docs/VERIFICARE.md): pozele nu se copiază; una care lipsește → 302 spre site-ul sursă.
        if ($resolved === false) {
            \App\Support\Verificare::redirectUploadLipsa($reqPath);
        }
        http_response_code(404);
        exit;
    }
    if (!is_file($resolved)) {
        http_response_code(404);
        exit;
    }
    $ext = strtolower(pathinfo($resolved, PATHINFO_EXTENSION));
    $mimeMap = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'webp' => 'image/webp', 'gif' => 'image/gif', 'svg' => 'image/svg+xml',
        'mp4' => 'video/mp4', 'pdf' => 'application/pdf',
    ];
    $mime = $mimeMap[$ext] ?? 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($resolved));
    header('Cache-Control: public, max-age=604800');
    // N5 (revizuirea de securitate din 18 noiembrie 2026, docs/SECURITATE.md, „Fișierele încărcate”): browserul ia tipul de
    // mai sus, nu ghicește altul din conținut; un SVG sau un fișier de tip HTML/XML deschis direct e un document izolat
    // (fără scripturi, cu altă origine decât site-ul). Ca în public/.htaccess, unde serverul web le servește singur.
    header('X-Content-Type-Options: nosniff');
    if (in_array($ext, ['svg', 'svgz', 'html', 'htm', 'xhtml', 'xht', 'shtml', 'xml', 'xsl', 'xslt'], true)) {
        header('Content-Security-Policy: sandbox');
    }
    readfile($resolved);
    exit;
})();

// Poza pentru distribuire pe Facebook / WhatsApp (og:image, 1200×630):
// /og/{versiune}/uploads/… . Înaintea sesiunii și a redirecționărilor, ca o poză
// să nu trimită cookie-uri; vezi App\Support\ImagineDistribuire (nucleu: orice
// site, doar pozele din /uploads/products și /uploads/gallery).
if (str_starts_with((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? ''), '/og/')) {
    require_once __DIR__ . '/../src/Support/ImagineDistribuire.php';
    \App\Support\ImagineDistribuire::raspunde();
}

// O singură adresă pentru fiecare pagină (gazda din APP_URL, fără „/” final) și
// adresele vechi ale site-ului (redirecturi.json din dosarul site-ului, vezi
// docs/SEO.md). Doar GET/HEAD; niciodată pe coș, plată, cont, admin, API, health,
// confirmările de plată sau ERP și nici pe adresele „mereu deschise” ale
// pluginurilor (SeoRedirects::caiExcluse). Rulează înaintea sesiunii.
require_once __DIR__ . '/../src/Support/SeoRedirects.php';
\App\Support\SeoRedirects::incepe();

// WP-40 (B6): sesiunea pornește după ce se citesc setările (App\Support\SesiuneLaNevoie::decide, mai jos), nu în bootstrap.
define('ANDAXI_SESIUNE_AMANATA', true);
require_once __DIR__ . '/../bootstrap.php';

// Pingul monitorizării și al deploy-ului (GET/HEAD /_andaxi/ping, App\Support\Ping): imediat după bootstrap (fără
// sesiune), cu conexiunea lui, limitată la 2 secunde, înaintea setărilor, a pluginurilor, a pașilor de activare și a
// cache-ului de pagini. Nimic altceva nu rulează și nu așteaptă baza.
if (\App\Support\Ping::eCererea()) {
    \App\Support\Ping::raspunde();
    return;
}

// Jurnalul paginilor negăsite (WP-38, App\Support\Jurnal404): la oprirea scriptului, după SeoRedirects::termina (deci cu
// codul final), o adresă publică la care site-ul a răspuns 404 se notează (doar calea, fără parametri, fără IP).
register_shutdown_function([\App\Support\Jurnal404::class, 'laFinal']);

use App\Http\GardaCodActiv;
use App\Http\GardaPluginuri;
use App\Http\Router;
use App\Support\Database;
use App\Support\Plugins;
use App\Support\ResponseCache;
use App\Support\Settings;

// Setările site-ului (o singură citire, folosită și de cache-ul de pagină, mentenanță, pluginuri), apoi sesiunea: pornită
// ca înainte sau, cu sesiune_doar_la_nevoie, doar unde e nevoie (WP-40, B6; SesiuneLaNevoie). În același loc în care
// bootstrap.php o pornea până acum (înaintea cookie-ului reclamei), deci antetele pleacă în aceeași ordine.
$appConfig = require __DIR__ . '/../config/app.php';
$cacheDb = Database::connection((array) ($appConfig['db'] ?? []));
$cacheSettings = Settings::all($cacheDb);
// Pluginul statistici: evenimentul trimis de scriptul paginilor (POST /api/statistici), înaintea sesiunii, deci fără cookie și fără
// fișier de sesiune; răspunde 204 și nimic altceva. Cu pluginul oprit (sau pe orice altă adresă) nu face nimic.
if (\App\Support\Statistici::intercepteaza($cacheDb, $cacheSettings)) {
    return;
}
// Adoptarea WordPress (pasul 9a): rapoartele CSP ale cadrului capturat (POST /_andaxi/raport), tot înaintea sesiunii, deci fără
// cookie; răspunde 204 și nimic altceva (App\Support\RaportCsp). Fără cadrul capturat nu face nimic.
if (\App\Support\RaportCsp::intercepteaza($cacheDb)) {
    return;
}
// Pluginul newsletter: imaginea blocului „Countdown” din emailuri (GET /newsletter/numaratoare/…, App\Support\NumaratoareEmail),
// tot înaintea sesiunii: fără cookie, fără fișier de sesiune; o adresă nesemnată dă 404. Cu pluginul oprit nu face nimic.
if (\App\Support\NumaratoareEmail::intercepteaza()) {
    return;
}
if (!$faraSesiune) {
    \App\Support\SesiuneLaNevoie::decide($cacheSettings);
}
// WP-40 (B6): HSTS pe https, după setarea `hsts` (App\Support\Hsts: oprit, treptele 300 → 86400 → 31536000, 0 = oprirea de
// urgență cu max-age=0; HSTS=0 în .env). Pe http (dezvoltarea, un site fără certificat) nimic.
\App\Support\Hsts::trimite($cacheSettings);
// N2 (revizuirea de securitate din 18 noiembrie 2026, docs/SECURITATE.md, „Cererile venite din alte site-uri”): o cerere care
// schimbă ceva sub /admin (orice metodă în afară de GET, HEAD, OPTIONS) trece doar dacă vine de pe site-ul însuși
// (Sec-Fetch-Site, altfel Origin); fără niciunul dintre antete, ca înainte. Plățile, ERP-ul, formularele publice nu sunt sub /admin.
if (!\App\Support\GardaOrigine::verifica()) {
    return;
}

// Capture Google Ads click id (gclid / gbraid / wbraid) so an order placed
// later in the session can be attributed to the ad that brought the visitor.
// Revizuirea WP-39/40 (GDPR): doar cu acordul vizitatorului pentru statistici (atribuirea comenzii, ca ax_sursa; bannerul pe
// categorii, App\Support\ServiciiCookie); fără el, nimic. Fără acord (o retragere, o alegere veche), cookie-urile de atribuire
// rămase (bv_gclid, ax_sursa, care e HttpOnly și nu-l poate șterge pagina, nl_cid) se șterg.
(static function (): void {
    if (!\App\Support\CookieConsent::permite('statistici')) {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            foreach (['bv_gclid', \App\Support\SursaComenzii::COOKIE, 'nl_cid'] as $ramas) {
                if (isset($_COOKIE[$ramas])) {
                    setcookie($ramas, '', ['expires' => time() - 3600, 'path' => '/', 'samesite' => 'Lax']);
                    unset($_COOKIE[$ramas]);
                }
            }
        }
        return;
    }
    $clickId = '';
    foreach (['gclid', 'gbraid', 'wbraid'] as $param) {
        $value = trim((string) ($_GET[$param] ?? ''));
        if ($value !== '') {
            $clickId = $value;
            break;
        }
    }
    if ($clickId === '' && strtolower(trim((string) ($_GET['utm_source'] ?? ''))) === 'google') {
        $clickId = 'utm-google';
    }
    if ($clickId === '') {
        return;
    }
    $clickId = substr(preg_replace('/[^A-Za-z0-9_\-\.]/', '', $clickId) ?? '', 0, 255);
    if ($clickId === '') {
        return;
    }
    setcookie('bv_gclid', $clickId, [
        'expires' => time() + 60 * 60 * 24 * 30,
        'path' => '/',
        'samesite' => 'Lax',
    ]);
    $_COOKIE['bv_gclid'] = $clickId;
})();

ResponseCache::applyAssetCacheHeaders($cacheSettings, (string) ($_SERVER['REQUEST_URI'] ?? ''));
// Mod mentenanță: se verifică înaintea cache-ului de pagină, ca vizitatorii să
// nu primească o pagină salvată dinainte de activare.
if (\App\Support\Maintenance::intercepteaza(
    $cacheSettings,
    (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    (string) ($_SERVER['REQUEST_URI'] ?? '/')
)) {
    return;
}
// WP-40 (B5): pozele cu variantele lor (srcset), după comutatorul imagini_srcset.
\App\Support\VarianteImagini::configureaza($cacheSettings);
// WP-40 (B9): felul vizitei (Google, reclamă, email, alt site) într-un cookie, pentru sursa comenzii (App\Support\SursaComenzii).
\App\Support\SursaComenzii::laIntrare($cacheSettings);
// Pluginurile site-ului, din licență. Înaintea cache-ului de pagină: dacă
// licența s-a schimbat, cache-ul se golește aici, ca nimeni să nu primească o
// pagină salvată de când pluginul avea altă stare.
Plugins::incarca();
// Pașii de activare ai unui plugin pornit de curând (config/activari.php: pagina /acorduri-gdpr,
// pragul ERP), o singură dată pe bază; fără nicio interogare în plus când nu e nimic de făcut.
\App\Support\Activari::laCerere($cacheDb, $cacheSettings);
if (Plugins::hartaSiteDeRefacut()) {
    (new \App\Http\Controllers\AdminController())->refaHartaSiteDupaPluginuri();
}
// Cadrul capturat (adoptarea WordPress, pasul 6): politica CSP a site-ului și nosniff, pe orice răspuns de aici încolo (și pe
// redirecționările stratului WordPress), înaintea cache-ului de pagini, deci aceeași la MISS, la HIT și la 304
// (App\Support\CspSite). Fără tema.json → cadru = capturat nu trimite nimic.
\App\Support\CspSite::trimite((string) ($_SERVER['REQUEST_URI'] ?? '/'));
// Mutarea unui site WooCommerce (docs/MAGAZIN-WC.md, pista A): cheile WordPress de pe prima pagină (?add-to-cart=, ?download_file=,
// ?wc-api=, ?wc-ajax=, ?mailpoet_router, ?mailpoet_page=) la proprietarii lor, după starea pluginurilor; o cheie necunoscută trece
// mai departe (App\Support\CompatWp\Interogari). Fără wp-compat.json → magazin_wc sau mailpoet nu face nimic.
if (\App\Support\CompatWp\Interogari::intercepteaza((string) ($_SERVER['REQUEST_URI'] ?? '/'))) {
    return;
}
// Pasul 9b: formularele de contact Divi ale paginilor capturate (POST la adresa paginii, cu et_pb_contactform_submit_N): nonce-ul
// legat de formular, capcana, bugetul vizitatorului, mesajul scris în baza site-ului înaintea emailului, apoi pagina cu mesajul în
// locul formularului (App\Support\FormularCapturat). Înaintea cache-ului de pagini. Fără cadrul capturat nu face nimic.
if (\App\Support\FormularCapturat::intercepteaza($cacheDb instanceof PDO ? $cacheDb : null, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    (string) ($_SERVER['REQUEST_URI'] ?? '/'))) {
    return;
}
// Mutarea unui site WooCommerce (pista E): formularele de abonare Divi ale paginilor capturate (POST /_andaxi/abonare/{n}, din
// runtime-ul compat divi4/v1/abonare.js): aceleași protecții ca formularele de contact, lista din documentul capturat, dubla
// confirmare (App\Support\AbonareCapturata). Fără cadrul capturat sau fără wp-compat.json → mailpoet nu face nimic.
if (\App\Support\AbonareCapturata::intercepteaza($cacheDb instanceof PDO ? $cacheDb : null, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    (string) ($_SERVER['REQUEST_URI'] ?? '/'))) {
    return;
}
// Pasul 9b: căutarea WordPress (GET /?s=…, wp-compat.json → cautare_wp): rezultatele în cadrul site-ului capturat (antetul și
// subsolul capturate), noindex, niciodată în cache (App\Support\CautareCapturata). Fără cadrul capturat nu face nimic.
if (\App\Support\CautareCapturata::intercepteaza($cacheDb instanceof PDO ? $cacheDb : null, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    (string) ($_SERVER['REQUEST_URI'] ?? '/'))) {
    return;
}
// Pista B3: fluxul RSS al blogului importat (/feed/), din articolele din panou, înaintea fluxului înghețat al capturii
// (App\Support\BlogCapturat\Flux). Fără flux importat nu face nimic.
if (\App\Support\BlogCapturat\Flux::intercepteaza($cacheDb instanceof PDO ? $cacheDb : null, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    (string) ($_SERVER['REQUEST_URI'] ?? '/'))) {
    return;
}
// Pista B5: sitemap-urile articolelor și ale categoriilor (/post-sitemap.xml, /category-sitemap.xml), din panou, în forma celor
// capturate, înaintea celor înghețate (App\Support\BlogCapturat\Harta). Fără ele dovedite la import nu face nimic.
if (\App\Support\BlogCapturat\Harta::intercepteaza($cacheDb instanceof PDO ? $cacheDb : null, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    (string) ($_SERVER['REQUEST_URI'] ?? '/'))) {
    return;
}
// Pasul 9a: răspunsurile înghețate din captură (robots, sitemap-urile, XSL, feed-urile, oEmbed), înaintea stratului de adrese
// WordPress, a ghicirii și a lui 404 (App\Support\RaspunsuriInghetate). Fără cadrul capturat nu face nimic.
if (\App\Support\RaspunsuriInghetate::intercepteaza($cacheDb instanceof PDO ? $cacheDb : null, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    (string) ($_SERVER['REQUEST_URI'] ?? '/'))) {
    return;
}
// Pasul 9a: fișierele de la rădăcina site-ului WordPress, copiate sub capturat/radacina/, la adresa lor (nosniff; SVG în sandbox;
// nimic peste un fișier sau o rută a CMS-ului: App\Support\RadacinaCapturata). Fără cadrul capturat nu face nimic.
if (\App\Support\RadacinaCapturata::intercepteaza((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($_SERVER['REQUEST_URI'] ?? '/'))) {
    return;
}
// Adresele unui site mutat de pe WordPress (wp-compat.json, App\Support\WpCompat): resturile tehnice (410, în afara
// endpointurilor compatibile), sitemap-urile vechi (302), ?page_id=, ?p=, ?cat=, ?author=, ?attachment_id= și /index.php
// (301), înaintea campaniilor și a cache-ului de pagini. Fără wp-compat.json nu face nimic.
if (\App\Support\WpCompat::intercepteaza($cacheDb, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($_SERVER['REQUEST_URI'] ?? '/'))) {
    return;
}
// Pluginul campanii: la prima intrare pe site, vizitatorul (un om, pe o pagină de conținut) vede o dată pagina campaniei
// active; înaintea cache-ului de pagini, ca o pagină din cache să nu-l ocolească. Fără campanie activă nu face nimic.
if (\App\Support\Campanii::intercepteaza($cacheDb)) {
    return;
}
// N6 (docs/SECURITATE.md, „Adresele din care parse_url nu scoate o cale”): o adresă din care parse_url nu scoate o cale
// („/x:1/?s=…”: un „:cifre” urmat de „/” pare un port; „//x?s=…”: „x” pare o gazdă) nu e prima pagină. Routerul și cache-ul de
// pagini o citeau ca „/”, cu parametrii ei ($_GET) în afara cheii, deci o singură cerere schimba pagina primei pagini din cache.
// Acum primește răspunsul unei adrese necunoscute, fără cache-ul de pagini: la GET pagina 404 a site-ului (ca ruta generală pentru
// o pagină care nu există), altfel 404-ul routerului; cu Cache-Control: no-store.
if (Router::caleCerere((string) ($_SERVER['REQUEST_URI'] ?? '/')) === null) {
    header('Cache-Control: no-store', true);
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET') {
        (new \App\Http\Controllers\SiteController())->paginaNegasita();
        return;
    }
}
$pageCacheContext = ResponseCache::beginRequest(
    (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    (string) ($_SERVER['REQUEST_URI'] ?? '/'),
    $cacheSettings
);
if (($pageCacheContext['served'] ?? false) === true) {
    return;
}

// Rutele stau în src/Http/rute.php. Garda oprește rutele pluginurilor pe care
// site-ul nu le are (404 pe site, „Modulul nu este inclus în abonament” în admin), apoi codul care poate rula salvat din
// admin de un rol parțial (N1b, App\Http\GardaCodActiv: doar administratorul general salvează cod).
$router = new Router(static fn (string $metoda, string $tipar, array $parametri): bool
    => GardaPluginuri::permite($metoda, $tipar, $parametri) && GardaCodActiv::permite($metoda, $tipar, $parametri));
(require __DIR__ . '/../src/Http/rute.php')($router);

$router->dispatch($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
// Revizuirea WP-39/40: orice POST reușit din admin (o salvare: designul, o categorie, o promoție, setările Google…) golește
// cache-ul de pagini și adresele sitemap-urilor, ca nicio pagină să nu rămână cu conținutul de dinainte; nu doar salvările
// care o făceau singure. Logarea și ieșirea nu schimbă conținut.
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' && http_response_code() < 400
    && ResponseCache::schimbaContinut((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/'))) {
    ResponseCache::purgePageCache();
}
// WP-40 (B6): o pagină fără sesiune care a scris totuși în $_SESSION primește acum sesiunea (o dată; și la oprire), înaintea
// cache-ului de pagini: cookie-ul ei face pagina „necacheabilă”, deci o pagină care a scris în sesiune nu ajunge în cache.
\App\Support\SesiuneLaNevoie::laFinal();
ResponseCache::finishRequest($pageCacheContext);
// Exporturile de date legale expirate (WP-26, OD-51): șterse cel mult o dată pe zi, după răspuns.
\App\Support\ExportDateLegale::curataOdataPeZi();
