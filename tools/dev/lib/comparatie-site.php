<?php

declare(strict_types=1);

/**
 * Site-ul inventat al porții G-comparatie (tools/dev/test-comparatie.php): un „WordPress cu WooCommerce” de probă, „Atelierul
 * Exemplu”, cu paginile pe care le compară paritate-http.php (N1) și le amprentează amprenta-site.php. Nicio dată a unui client:
 * numele, textele, prețurile și adresele sunt inventate. Același fișier e și routerul lui `php -S`:
 *
 *   FIXTURA_MOD=vechi|nou|nou-diferit|magazin|magazin-live FIXTURA_JURNAL=<fișier.jsonl> [FIXTURA_POARTA=<utilizator>:<parolă>] [FIXTURA_SESIUNI=<dosar>] \
 *       php -S 127.0.0.1:<port> tools/dev/lib/comparatie-site.php
 *
 * Fiecare cerere se scrie în jurnal (momentul, metoda, adresa, UA-ul, dacă a venit cu cookie sau cu parola porții) înaintea
 * răspunsului, ca testul să vadă din partea serverului ce a cerut unealta. Prima pagină are linkuri „otrăvite” (adăugarea în coș,
 * routerul MailPoet, o descărcare, administrarea, logarea, sub-paginile contului și ale finalizării comenzii, wc-ajax, wc-api,
 * wp-json, un utm_), la fel harta site-ului: niciuna nu are voie să fie cerută. Modul `nou-diferit` are diferențe plantate,
 * câte una pe câmp (comparatieDiferente()).
 */

/** Linkurile care nu au voie să fie cerute niciodată (puse în prima pagină și în harta site-ului). */
function comparatieOtravite(): array
{
    return ['/?add-to-cart=101', '/produs/atelier-de-ceramica/?add-to-cart=101&quantity=1', '/?mailpoet_router&endpoint=view_in_browser&action=view&data=WzEsMl0',
        '/?download_file=101&order=wc_order_proba&email=client%40exemplu.test&key=abc', '/wp-admin/', '/wp-admin/admin-ajax.php?action=et_fb_ajax',
        '/wp-login.php', '/wp-login.php?action=lostpassword', '/contul-meu/comenzi/', '/contul-meu/customer-logout/?_wpnonce=abc',
        '/finalizare-comanda/order-received/55/?key=wc_order_proba', '/finalizare-comanda/order-pay/55/?pay_for_order=true&key=wc_order_proba',
        '/?wc-ajax=get_refreshed_fragments', '/wc-api/wc_stripe/', '/wp-json/wp/v2/pages', '/?rest_route=/wp/v2/users', '/xmlrpc.php', '/wp-cron.php',
        '/?utm_source=newsletter', '/wp-content/uploads/woocommerce_uploads/2024/01/fisa.pdf', '/produs/atelier-de-ceramica/add-to-cart/'];
}

/** Tiparul unei cereri care n-are voie să ajungă la server (scris independent de AdreseSigure). */
function comparatieTiparInterzis(): string
{
    return '#add-to-cart|mailpoet|download_file|/wp-admin|/wp-login|/wp-json|rest_route|wc-ajax|/wc-api|xmlrpc|wp-cron|/contul-meu/.|/finalizare-comanda/.|utm_|woocommerce_uploads#i';
}

/** Diferențele plantate în modul `nou-diferit`: [calea, câmpul]. */
function comparatieDiferente(): array
{
    return [['/despre/', 'titlu'], ['/produs/atelier-de-ceramica/', 'canonical'], ['/produs/atelier-de-ceramica/', 'jsonld'], ['/pagina-veche/', 'cod'],
        ['/categorie-produs/ateliere/', 'h1'], ['/categorie-produs/ateliere/', 'text'], ['/cos/', 'robots'], ['/', 'cache_control'], ['/', 'cookie'],
        ['/despre/', 'og']];
}

/**
 * Răspunsul site-ului de probă: [status, antete [[nume, valoare]], corp].
 *
 * @return array{0: int, 1: list<array{0: string, 1: string}>, 2: string}
 */
function comparatiePagina(string $mod, string $cale, string $gazda): array
{
    $dif = $mod === 'nou-diferit';
    $baza = 'http://' . $gazda;
    $drum = (string) parse_url('http://x' . $cale, PHP_URL_PATH);
    $interogare = (string) parse_url('http://x' . $cale, PHP_URL_QUERY);
    parse_str($interogare, $q);
    $html = ['Content-Type', 'text/html; charset=UTF-8'];
    $pagina = static function (string $titlu, string $descriere, string $canonical, string $h1, string $continut, string $robots = 'index, follow, max-image-preview:large',
        array $og = [], array $jsonld = []) use ($baza): string {
        $ogTag = '';
        foreach ($og as $k => $v) {
            $ogTag .= '<meta property="og:' . $k . '" content="' . htmlspecialchars($v) . '">';
        }
        $ld = $jsonld !== [] ? '<script type="application/ld+json">' . json_encode($jsonld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>' : '';
        return '<!DOCTYPE html><html lang="ro-RO"><head><meta charset="UTF-8"><title>' . htmlspecialchars($titlu) . '</title>'
            . '<meta name="description" content="' . htmlspecialchars($descriere) . '"><meta name="robots" content="' . $robots . '">'
            . '<link rel="canonical" href="' . $canonical . '">' . $ogTag . $ld
            . '<link rel="stylesheet" href="' . $baza . '/wp-content/themes/Divi/style.css?ver=4.27.4">'
            . '<script src="https://www.googletagmanager.com/gtag/js?id=G-EXEMPLU"></script>'
            . '<script>var wc_add_to_cart_params = {"ajax_url":"\/wp-admin\/admin-ajax.php","wc_ajax_url":"\/?wc-ajax=%%endpoint%%"};</script>'
            . '</head><body class="home"><header><a href="' . $baza . '/">Atelierul Exemplu</a></header><h1>' . htmlspecialchars($h1) . '</h1>'
            . $continut . '<footer><p>© Atelierul Exemplu</p></footer></body></html>';
    };
    if ($drum === '/' && $interogare === '') {
        $linkuri = '';
        foreach (array_merge(['/despre/', '/produs/atelier-de-ceramica/', '/categorie-produs/ateliere/', '/contul-meu/', '/finalizare-comanda/', '/cos/',
            '/?s=ceramica', '/?p=12', '/categorie-produs/ateliere/?orderby=price'], comparatieOtravite()) as $l) {
            $linkuri .= '<a href="' . htmlspecialchars($baza . $l) . '">x</a> ';
        }
        $antete = [$html, ['Cache-Control', $dif ? 'no-store' : 'max-age=600, public']];
        if ($dif) {
            $antete[] = ['Set-Cookie', 'sesiune_site=abc123; path=/; HttpOnly'];
        }
        return [200, $antete, $pagina('Atelierul Exemplu – Ateliere de creație', 'Ateliere de ceramică și pictură pentru începători.', $baza . '/',
            'Ateliere de creație', '<p>Bine ați venit la atelierele noastre.</p><nav>' . $linkuri . '</nav>', 'index, follow, max-image-preview:large',
            ['title' => 'Atelierul Exemplu', 'url' => $baza . '/', 'type' => 'website', 'image' => $baza . '/wp-content/uploads/2024/01/coperta.jpg'],
            ['@context' => 'https://schema.org', '@graph' => [['@type' => 'WebSite', 'url' => $baza . '/', 'name' => 'Atelierul Exemplu'],
                ['@type' => 'Organization', 'name' => 'Atelierul Exemplu', 'logo' => $baza . '/wp-content/uploads/2024/01/logo.png']]])];
    }
    if ($drum === '/' && isset($q['s'])) {
        return [200, [$html], $pagina('Rezultate pentru „' . (string) $q['s'] . '” – Atelierul Exemplu', '', $baza . '/?s=' . rawurlencode((string) $q['s']),
            'Rezultatele căutării', '<p>Atelier de ceramică</p>', 'noindex, follow')];
    }
    if ($drum === '/' && isset($q['p'])) {
        return [301, [['Location', $baza . '/despre/'], $html], ''];
    }
    switch ($drum) {
        case '/despre/':
            return [200, [$html, ['Cache-Control', 'max-age=600, public']], $pagina($dif ? 'Despre – Atelierul Exemplu (nou)' : 'Despre – Atelierul Exemplu',
                'Cine suntem și cum lucrăm.', $baza . '/despre/', 'Despre noi', '<p>Lucrăm cu grupuri mici, de cel mult opt cursanți.</p>',
                'index, follow, max-image-preview:large', ['title' => 'Despre', 'url' => $baza . '/despre/', 'type' => 'article'] + ($dif ? ['locale' => 'ro_RO'] : []))];
        case '/produs/atelier-de-ceramica/':
            $pret = $dif ? '260.00' : '250.00';
            return [200, [$html], $pagina('Atelier de ceramică – Atelierul Exemplu', 'Atelier de o zi, cu materialele incluse.',
                $baza . ($dif ? '/produs/atelier-de-ceramica' : '/produs/atelier-de-ceramica/'), 'Atelier de ceramică',
                '<p class="price"><span class="woocommerce-Price-amount amount"><bdi>250,00&nbsp;<span class="woocommerce-Price-currencySymbol">lei</span></bdi></span></p>'
                . '<form class="cart" method="post" action="' . $baza . '/produs/atelier-de-ceramica/"><button name="add-to-cart" value="101">Adaugă în coș</button></form>',
                'index, follow', ['title' => 'Atelier de ceramică', 'type' => 'product'],
                ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'Atelier de ceramică', 'offers' => ['@type' => 'Offer', 'price' => $pret,
                    'priceCurrency' => 'RON', 'url' => $baza . '/produs/atelier-de-ceramica/']])];
        case '/categorie-produs/ateliere/':
            return [200, [$html], $pagina('Ateliere – Atelierul Exemplu', 'Toate atelierele.', $baza . '/categorie-produs/ateliere/', $dif ? 'Toate atelierele' : 'Ateliere',
                '<ul class="products"><li><a href="' . $baza . '/produs/atelier-de-ceramica/">Atelier de ceramică</a></li></ul>')];
        case '/contul-meu/':
            return [200, [$html, ['Cache-Control', 'no-cache, must-revalidate, max-age=0, no-store, private']], $pagina('Contul meu – Atelierul Exemplu', '',
                $baza . '/contul-meu/', 'Contul meu', '<form method="post" class="woocommerce-form-login"><input name="username"><button>Autentificare</button></form>',
                'noindex, follow')];
        case '/finalizare-comanda/':
            return [302, [['Location', $baza . '/cos/'], ['Cache-Control', 'no-cache, must-revalidate, max-age=0, no-store, private']], ''];
        case '/cos/':
            return [200, [$html, ['Cache-Control', 'no-cache, must-revalidate, max-age=0, no-store, private']], $pagina('Coș – Atelierul Exemplu', '', $baza . '/cos/',
                'Coș', '<p class="cart-empty">Coșul tău este gol.</p>', $dif ? 'index, follow' : 'noindex, follow')];
        case '/pagina-veche/':
            return [$dif ? 302 : 301, [['Location', $baza . '/despre/'], $html], ''];
        case '/sitemap.xml':
            $loc = '';
            foreach (array_merge(['/', '/despre/', '/produs/atelier-de-ceramica/'], comparatieOtravite()) as $l) {
                $loc .= '<url><loc>' . htmlspecialchars($baza . $l, ENT_XML1) . '</loc></url>';
            }
            return [200, [['Content-Type', 'application/xml; charset=UTF-8']], '<?xml version="1.0" encoding="UTF-8"?>'
                . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . $loc . '</urlset>'];
        case '/robots.txt':
            return [200, [['Content-Type', 'text/plain; charset=utf-8']], "User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n\nSitemap: " . $baza . "/sitemap.xml\n"];
    }
    return [404, [$html, ['Cache-Control', 'no-cache, must-revalidate, max-age=0']], $pagina('Pagina nu a fost găsită – Atelierul Exemplu', '', $baza . $drum,
        'Pagina nu a fost găsită', '<p>Nimic aici.</p>', 'noindex, follow')];
}

/**
 * Modurile `magazin` și `magazin-live` (testul de fum N4, fum-magazin.php): un „site nou” de probă cu pingul codului comun, un produs
 * cu formularul de adăugare (și ziua aleasă), coșul în sesiune, coșul plutitor, finalizarea cu jetonul ei și plasarea comenzii (spre
 * pagina de plată, cu Stripe în modul de test; `magazin-live`: cheia Stripe live pe finalizare). Doar forma răspunsurilor pe care o
 * citește fum-magazin.php, nu codul site-ului.
 *
 * @return array{0: int, 1: list<array{0: string, 1: string}>, 2: string}
 */
function comparatieMagazin(string $mod, string $metoda, string $cale, array $post): array
{
    $drum = (string) parse_url('http://x' . $cale, PHP_URL_PATH);
    $html = ['Content-Type', 'text/html; charset=UTF-8'];
    $json = ['Content-Type', 'application/json'];
    $_SESSION['cos'] ??= 0;
    $_SESSION['jeton'] ??= bin2hex(random_bytes(5));
    $stripe = '<script src="/stripe-proba.js" data-cheie="' . ($mod === 'magazin-live' ? 'pk_live_' : 'pk_test_') . 'proba123"></script>';
    if ($drum === '/_andaxi/ping') {
        return [200, [$json], '{"ok":true,"db":true,"cod":"proba","schema":"la zi"}'];
    }
    if ($drum === '/') {
        return [200, [$html], '<!DOCTYPE html><title>Atelierul Exemplu</title><p>Prima pagină.</p>'];
    }
    if ($drum === '/product/atelier-de-proba/') {
        if ($metoda === 'POST') {
            if (($post['add-to-cart'] ?? '') === '501' && ($post['selected_date'] ?? '') === '2030-03-01' && ($post['quantity'] ?? '') === '1') {
                $_SESSION['cos'] = 1;
            }
            return [302, [['Location', '/cos/']], ''];
        }
        return [200, [$html], '<!DOCTYPE html><title>Atelier de probă</title><form class="cart" method="post" action="/product/atelier-de-proba/">'
            . '<select name="selected_date"><option value="">Alege ziua</option><option value="2030-03-01">1 martie</option></select>'
            . '<input type="hidden" name="_wp_http_referer" value="/product/atelier-de-proba/"><input type="number" name="quantity" value="1">'
            . '<button type="submit" name="add-to-cart" value="501">Adaugă în coș</button></form>'];
    }
    if ($drum === '/api/wc/cos-plutitor') {
        return [200, [$json], json_encode(['data' => ['count' => (int) $_SESSION['cos']]])];
    }
    if ($drum === '/cos/') {
        return [200, [$html], '<!DOCTYPE html><title>Coș</title>' . ($_SESSION['cos'] > 0 ? '<p class="linie">Atelier de probă × 1</p>' : '<p>Coșul tău este gol.</p>')];
    }
    if ($drum === '/checkout/') {
        if ($_SESSION['cos'] === 0) {
            return [302, [['Location', '/cos/']], ''];
        }
        return [200, [$html], '<!DOCTYPE html><title>Finalizare comandă</title>' . $stripe . '<form method="post" action="/api/wc/checkout">'
            . '<input type="hidden" name="_jeton" value="' . $_SESSION['jeton'] . '"><input name="billing_email"></form>'];
    }
    if ($drum === '/api/wc/checkout' && $metoda === 'POST') {
        $ok = ($_SERVER['HTTP_ORIGIN'] ?? '') === 'http://' . ($_SERVER['HTTP_HOST'] ?? '') && ($post['_jeton'] ?? '') === $_SESSION['jeton']
            && ($post['actiune'] ?? '') === 'comanda' && str_ends_with((string) ($post['billing_email'] ?? ''), '@exemplu.ro') && ($post['terms'] ?? '') === '1'
            && $_SESSION['cos'] === 1;
        if (!$ok) {
            return [302, [['Location', '/checkout/']], ''];
        }
        $_SESSION['cos'] = 0;
        return [302, [['Location', '/checkout/order-pay/7/?pay_for_order=true&key=wc_order_proba123']], ''];
    }
    if ($drum === '/checkout/order-pay/7/') {
        return [200, [$html], '<!DOCTYPE html><title>Plata comenzii</title>' . $stripe . '<div id="plata"></div>'];
    }
    return [404, [$html], '<!DOCTYPE html><title>404</title>'];
}

if (PHP_SAPI === 'cli-server') {
    $jurnal = (string) getenv('FIXTURA_JURNAL');
    if ($jurnal !== '') {
        file_put_contents($jurnal, json_encode(['t' => microtime(true), 'm' => $_SERVER['REQUEST_METHOD'] ?? '', 'u' => $_SERVER['REQUEST_URI'] ?? '',
            'ua' => $_SERVER['HTTP_USER_AGENT'] ?? '', 'cookie' => isset($_SERVER['HTTP_COOKIE']), 'parola' => isset($_SERVER['PHP_AUTH_USER'])],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    }
    $poarta = (string) getenv('FIXTURA_POARTA');
    if ($poarta !== '' && ($_SERVER['PHP_AUTH_USER'] ?? '') . ':' . ($_SERVER['PHP_AUTH_PW'] ?? '') !== $poarta) {
        http_response_code(401);
        header('WWW-Authenticate: Basic realm="verificare"');
        return true;
    }
    $mod = (string) (getenv('FIXTURA_MOD') ?: 'vechi');
    if (str_starts_with($mod, 'magazin')) {
        session_save_path((string) getenv('FIXTURA_SESIUNI'));
        session_start();
        [$status, $antete, $corp] = comparatieMagazin($mod, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($_SERVER['REQUEST_URI'] ?? '/'), $_POST);
    } else {
        [$status, $antete, $corp] = comparatiePagina($mod, (string) ($_SERVER['REQUEST_URI'] ?? '/'), (string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1'));
    }
    http_response_code($status);
    foreach ($antete as [$n, $v]) {
        header($n . ': ' . $v, false);
    }
    echo $corp;
    return true;
}
