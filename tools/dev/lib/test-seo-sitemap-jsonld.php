<?php

declare(strict_types=1);

/**
 * tools/dev/test-seo.php, secțiunea E3 (WP-39, SEO partea B, B3/B4, BV-B5, VT-S1, GR): sitemap-ul pe tipuri, datele
 * structurate ale fiecărui fel de pagină, livrarea și returul din admin, codul EAN, lista blogului, catalogul GR și
 * verificarea adreselor vechi (tools/verificare/verifica-redirecturi.php). Inclus de test-seo.php după E2, cu
 * variabilele lui ($verifica, $scrie, $cerere, $port, $db, $radacina, $jarNou, $adminEmail, $parola, $locatie, $app).
 *
 *  1. /sitemap.xml e indexul; fiecare sitemap din el răspunde 200 (XML); fiecare adresă din fiecare sitemap răspunde
 *     200, are canonicalul spre ea și nu are noindex; <lastmod> unde adresa are o dată (nicio dată inventată); împărțirea peste
 *     50.000 de adrese; produsele cu poze au <image:image>.
 *  2. Nu intră: pagina ștearsă, nepublicată, de sistem, doar pentru membri, produsul inactiv, categoria de blog
 *     „noindex”, eticheta de blog sub minimul de articole (intră cu un articol publicat).
 *  3. Datele structurate: Product (name, image, offers.price/priceCurrency/availability; gtin13 cu un EAN valid),
 *     BreadcrumbList (position/name/item), BlogPosting (headline, datePublished, author, image), Organization (name,
 *     url, logo; NGO din seo.json → organizatie.tip), Event (name, startDate, location), ItemList (itemListElement);
 *     niciun bloc pe o pagină doar pentru membri.
 *  4. Livrarea și returul din admin (Setări magazin → SEO Google), codul EAN din editorul produsului (unul greșit nu se
 *     salvează), blogul (căutarea, filtrele din adresă, paginile 2+), /produse?categorie= pe catalogul GR.
 *  5. verifica-redirecturi.php pe o listă inventată de 40 de adrese (200, 301, 410 voit și o problemă voită); ținta și canonicalul
 *     pe exact gazda lui --baza, Location relativ, parametrii de urmărire, 301 spre prima pagină.
 */

use App\Support\DateSite;
use App\Support\JsonLd;
use App\Support\PoliticaLivrare;
use App\Support\Seo;
use App\Support\Settings;
use App\Support\Sitemap;

$scrie('');
$scrie('== E3. Sitemap-ul pe tipuri, datele structurate, verificarea adreselor vechi (WP-39)');

$cale = static fn (string $adresa): string => (string) (parse_url($adresa, PHP_URL_PATH) ?? '/')
    . (parse_url($adresa, PHP_URL_QUERY) !== null ? '?' . parse_url($adresa, PHP_URL_QUERY) : '');
/** Toate adresele sitemap-urilor: [tip => [loc => ['lastmod' => …, 'poze' => n]]]. */
$citesteSitemapuri = static function () use ($cerere, $port, $cale): array {
    Sitemap::golesteCache(); // testul schimbă baza direct; adresele ținute 15 minute se refac
    $index = $cerere($port, 'GET', '/sitemap.xml')['corp'];
    preg_match_all('#<sitemap>\s*<loc>([^<]+)</loc>#', $index, $m);
    $tipuri = [];
    foreach ($m[1] as $loc) {
        $r = $cerere($port, 'GET', $cale($loc));
        $tip = (string) preg_replace('#^/sitemap-([a-z-]+)\.xml$#', '$1', $cale($loc));
        $tipuri[$tip] = ['cod' => $r['cod'], 'xml' => str_contains($r['corp'], '<urlset'), 'adrese' => []];
        preg_match_all('#<url>(.*?)</url>#s', $r['corp'], $u);
        foreach ($u[1] as $bloc) {
            preg_match('#<loc>([^<]+)</loc>#', $bloc, $l);
            preg_match('#<lastmod>([^<]+)</lastmod>#', $bloc, $d);
            $tipuri[$tip]['adrese'][html_entity_decode((string) ($l[1] ?? ''), ENT_QUOTES | ENT_XML1)] = [
                'lastmod' => (string) ($d[1] ?? ''), 'poze' => substr_count($bloc, '<image:loc>')];
        }
    }
    return ['index' => $index, 'tipuri' => $tipuri];
};
$toateAdresele = static function (array $s): array {
    $toate = [];
    foreach ($s['tipuri'] as $tip) {
        $toate += $tip['adrese'];
    }
    return $toate;
};

// ---------------------------------------------------------------------------------------------------------------------
// 1. Indexul și sitemap-urile pe tipuri.
// ---------------------------------------------------------------------------------------------------------------------
$s = $citesteSitemapuri();
$verifica('/sitemap.xml e indexul sitemap-urilor pe tipuri (pagini, produse, categorii, mărci, etichete, articole, categoriile blogului), '
    . 'fiecare 200 cu <urlset>', str_contains($s['index'], '<sitemapindex') && array_diff(['pagini', 'produse', 'categorii', 'marci', 'articole',
    'blog-categorii'], array_keys($s['tipuri'])) === [] && array_filter($s['tipuri'], static fn (array $t): bool => $t['cod'] !== 200 || !$t['xml']) === [],
    implode(', ', array_keys($s['tipuri'])));
$verifica('un tip necunoscut sau gol: 404 (/sitemap-nimic.xml, /sitemap-blog-etichete.xml fără etichete cu articole)',
    $cerere($port, 'GET', '/sitemap-nimic.xml')['cod'] === 404 && (static function () use ($cerere, $port): bool {
        Sitemap::golesteCache();
        return $cerere($port, 'GET', '/sitemap-blog-etichete.xml')['cod'] === 404;
    })());
$toate = $toateAdresele($s);
$rele = [];
$faraData = [];
foreach ($toate as $loc => $info) {
    // Revizuirea WP-39/40: <lastmod> doar unde adresa are o dată a ei (nicio dată inventată): produsele, categoriile, articolele,
    // paginile cu date, listele după produsele/articolele lor; rutele fixe (/contact) fără.
    $cuDataProprie = preg_match('#^/(produs|categorie|marca|eticheta|blog)(/|$)#', $cale($loc)) === 1;
    if (($info['lastmod'] !== '' && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $info['lastmod']) !== 1)
        || ($cuDataProprie && $info['lastmod'] === '') || ($cale($loc) === '/contact' && $info['lastmod'] !== '')) {
        $faraData[] = $cale($loc) . ' „' . $info['lastmod'] . '”';
    }
    $r = $cerere($port, 'GET', $cale($loc));
    preg_match('#<link rel="canonical" href="([^"]+)"#', $r['corp'], $c);
    if ($r['cod'] !== 200 || ($c[1] ?? '') !== $loc || preg_match('#<meta name="robots" content="[^"]*noindex#', $r['corp']) === 1
        || str_contains(strtolower((string) ($r['antete']['x-robots-tag'] ?? '')), 'noindex')) {
        $rele[] = $cale($loc) . ' (' . $r['cod'] . ', canonical ' . ($c[1] ?? '—') . ')';
    }
}
$verifica('fiecare adresă din fiecare sitemap (' . count($toate) . ') răspunde 200, are canonicalul spre ea și nu are noindex', $rele === [],
    implode('; ', array_slice($rele, 0, 5)));
$verifica('<lastmod> (data ultimei schimbări, UTC) pe fiecare produs, categorie, marcă, etichetă, articol și listă; fără dată inventată pe o rută fixă (/contact)',
    $faraData === [], implode(', ', array_slice($faraData, 0, 5)));
$verifica('un tip cu peste MAX_PE_FISIER adrese se împarte (Sitemap::fisiere): 5 adrese câte 2 → produse, produse-2, produse-3',
    array_map('count', Sitemap::fisiere(['produse' => array_fill(0, 5, ['loc' => 'x', 'lastmod' => ''])], 2)) === ['produse' => 2, 'produse-2' => 2, 'produse-3' => 1]);
$produseCuPoze = array_filter($s['tipuri']['produse']['adrese'], static fn (array $i): bool => $i['poze'] > 0);
$verifica('produsele cu poze au <image:image> în sitemap-ul produselor (' . count($produseCuPoze) . ' din '
    . count($s['tipuri']['produse']['adrese']) . '); articolele cu poză la fel', count($produseCuPoze) > 0
    && count($produseCuPoze) === (int) $db->query("SELECT COUNT(*) FROM products WHERE deleted_at IS NULL AND is_active = 1
        AND TRIM(COALESCE(image_url, '')) <> '' AND image_url NOT LIKE '%product-placeholder%'")->fetchColumn()
    && array_filter($s['tipuri']['articole']['adrese'], static fn (array $i): bool => $i['poze'] > 0) !== []);
$verifica('fără seo_pages.updated_at la <lastmod>: Sitemap nu citește tabelul seo_pages decât pentru noindex',
    preg_match('/FROM\s+seo_pages|seo_pages\.updated_at\s*[,)]|updated_at.*seo_pages/i', (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', '',
        (string) file_get_contents($radacina . '/src/Support/Sitemap.php'))) !== 1);

// ---------------------------------------------------------------------------------------------------------------------
// 2. Ce nu intră.
// ---------------------------------------------------------------------------------------------------------------------
$idPaginaE3 = 0;
$idProdusE3 = 0;
$idCategorieBlog = (int) $db->query("SELECT id FROM blog_categories WHERE slug = 'noutati'")->fetchColumn();
$idEticheta = (int) $db->query("SELECT id FROM blog_tags WHERE slug = 'ceaiuri-demo'")->fetchColumn();
$idArticol = (int) $db->query("SELECT id FROM blog_posts WHERE slug = 'cum-alegi-un-ceai-pentru-seara'")->fetchColumn();
$setariInainte = Settings::all($db);
try {
    $db->exec("DELETE FROM pages WHERE slug LIKE 'e3-%'");
    $pune = $db->prepare('INSERT INTO pages (title, slug, html_content, is_published, deleted_at, requires_active_account) VALUES (?, ?, ?, ?, ?, ?)');
    $pune->execute(['E3 ștearsă', 'e3-stearsa', '<p>x</p>', 1, date('Y-m-d H:i:s'), 0]);
    $pune->execute(['E3 ciornă', 'e3-ciorna', '<p>x</p>', 0, null, 0]);
    $pune->execute(['E3 membri', 'e3-membri', '<p>x</p>', 1, null, 1]);
    $pune->execute(['E3 publică', 'e3-publica', '<p>x</p>', 1, null, 0]);
    $idPaginaE3 = (int) $db->query("SELECT id FROM pages WHERE slug = 'e3-publica'")->fetchColumn();
    $db->prepare("INSERT INTO products (name, slug, price, stock, is_active, description, short_description) VALUES ('Produs E3 inactiv', 'produs-e3-inactiv', 10, 5, 0, '', '')")->execute();
    $idProdusE3 = (int) $db->lastInsertId();
    Settings::save($db, ['catalog_ascunde_inactive' => '1']);
    Seo::salveaza($db, 'blog_category', (string) $idCategorieBlog, ['robots' => 'noindex,follow']);
    $s2 = $citesteSitemapuri();
    $toate2 = array_map($cale, array_keys($toateAdresele($s2)));
    $intrate = array_values(array_intersect(['/e3-stearsa', '/e3-ciorna', '/e3-membri', '/cos', '/checkout', '/contul-meu', '/404',
        '/produs/produs-e3-inactiv', '/blog/categorie/noutati', '/blog/eticheta/ceaiuri-demo'], $toate2));
    $verifica('nu intră: pagina ștearsă, ciorna, pagina doar pentru membri, paginile de sistem, produsul inactiv (cu catalog_ascunde_inactive), '
        . 'categoria de blog „noindex”, eticheta de blog fără articole publicate; pagina publicată nouă intră', $intrate === []
        && in_array('/e3-publica', $toate2, true), implode(', ', $intrate));
    // Eticheta de blog cu un articol publicat intră (și pagina ei e indexabilă); sub minimul din seo.json, noindex.
    $db->prepare('INSERT IGNORE INTO blog_post_tags (post_id, tag_id) VALUES (?, ?)')->execute([$idArticol, $idEticheta]);
    $s3 = $citesteSitemapuri();
    $paginaEticheta = $cerere($port, 'GET', '/blog/eticheta/ceaiuri-demo')['corp'];
    $verifica('eticheta de blog cu un articol publicat: în /sitemap-blog-etichete.xml și fără noindex; fără articole: noindex,follow',
        isset($s3['tipuri']['blog-etichete']) && in_array('/blog/eticheta/ceaiuri-demo', array_map($cale, array_keys($toateAdresele($s3))), true)
        && !str_contains($paginaEticheta, 'noindex') && Sitemap::minimArticoleEticheta() === 1);
} finally {
    $db->exec("DELETE FROM pages WHERE slug LIKE 'e3-%'");
    if ($idProdusE3 > 0) {
        $db->prepare('DELETE FROM products WHERE id = ?')->execute([$idProdusE3]);
    }
    $db->prepare('DELETE FROM blog_post_tags WHERE post_id = ? AND tag_id = ?')->execute([$idArticol, $idEticheta]);
    Seo::sterge($db, 'blog_category', (string) $idCategorieBlog);
    Settings::save($db, ['catalog_ascunde_inactive' => (string) ($setariInainte['catalog_ascunde_inactive'] ?? '1')]);
}
$verifica('eticheta fără articole publicate: pagina ei e noindex,follow', str_contains($cerere($port, 'GET', '/blog/eticheta/ceaiuri-demo')['corp'],
    '<meta name="robots" content="noindex,follow">'));

// ---------------------------------------------------------------------------------------------------------------------
// 3. Datele structurate.
// ---------------------------------------------------------------------------------------------------------------------
$jsonLd = static function (string $corp): array {
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $corp, $m);
    $noduri = [];
    foreach ($m[1] as $json) {
        $nod = json_decode($json, true);
        if (is_array($nod)) {
            $noduri[(string) ($nod['@type'] ?? '?')] = $nod;
        }
    }
    return $noduri;
};
$are = static fn (array $nod, array $chei): array => array_values(array_filter($chei, static function (string $cheie) use ($nod): bool {
    $valoare = $nod;
    foreach (explode('.', $cheie) as $parte) {
        if (!is_array($valoare) || !array_key_exists($parte, $valoare)) {
            return true;
        }
        $valoare = $valoare[$parte];
    }
    return $valoare === '' || $valoare === [] || $valoare === null;
}));
$idMenta = (int) $db->query("SELECT id FROM products WHERE slug = 'ceai-de-menta'")->fetchColumn();
$eanInainte = $db->query('SELECT ean FROM products WHERE id = ' . $idMenta)->fetchColumn();
try {
    $db->prepare('UPDATE products SET ean = ? WHERE id = ?')->execute(['5901234123457', $idMenta]);
    $produs = $jsonLd($cerere($port, 'GET', '/produs/ceai-de-menta')['corp']);
    $lipsa = $are($produs['Product'] ?? [], ['name', 'image', 'offers.price', 'offers.priceCurrency', 'offers.availability']);
    $verifica('Product: name, image, offers.price, offers.priceCurrency, offers.availability; cu EAN valid, gtin13', $lipsa === []
        && ($produs['Product']['gtin13'] ?? '') === '5901234123457', implode(', ', $lipsa));
    $firimituri = (array) ($produs['BreadcrumbList']['itemListElement'] ?? []);
    $faraItem = array_filter(array_slice($firimituri, 0, -1), static fn (array $e): bool => !isset($e['position'], $e['name'], $e['item']));
    $verifica('BreadcrumbList: fiecare element cu position, name și item (ultimul, pagina curentă, fără item)', count($firimituri) >= 2
        && $faraItem === [] && isset(end($firimituri)['position'], end($firimituri)['name']));
    $fluxFisier = \App\Support\FluxGoogleMerchant::fisierCache();
    @unlink($fluxFisier);
    $flux = $cerere($port, 'GET', '/feed/google-merchant.xml')['corp'];
    $verifica('fluxul Google Merchant: g:gtin pentru produsul cu EAN', str_contains($flux, '<g:gtin>5901234123457</g:gtin>'));
    @unlink($fluxFisier);
} finally {
    $db->prepare('UPDATE products SET ean = ? WHERE id = ?')->execute([$eanInainte === false ? null : $eanInainte, $idMenta]);
}
$articol = $jsonLd($cerere($port, 'GET', '/blog/cum-alegi-un-ceai-pentru-seara')['corp']);
$lipsa = $are($articol['BlogPosting'] ?? [], ['headline', 'datePublished', 'author.name', 'image']);
$verifica('BlogPosting: headline, datePublished, author, image; firimiturile Acasă → Blog → categoria → articolul', $lipsa === []
    && array_column((array) ($articol['BreadcrumbList']['itemListElement'] ?? []), 'name') === ['Acasă', 'Blog', 'Noutăți', 'Cum alegi un ceai pentru seară'],
    implode(', ', $lipsa) . ' ' . json_encode(array_column((array) ($articol['BreadcrumbList']['itemListElement'] ?? []), 'name'), JSON_UNESCAPED_UNICODE));
$eveniment = $jsonLd($cerere($port, 'GET', '/blog/atelier-demo-de-degustare')['corp']);
$lipsa = $are($eveniment['Event'] ?? [], ['name', 'startDate', 'location.name']);
$verifica('Event pe articolul-eveniment: name, startDate (ziua), location; „Gratuit” = ofertă de 0 lei', $lipsa === []
    // Ziua din bază (datele demo pun evenimentul la 20 de zile de la încărcarea lor), nu o dată scrisă în test.
    && ($eveniment['Event']['startDate'] ?? '') === substr((string) $db->query("SELECT event_start_date FROM blog_posts WHERE slug = 'atelier-demo-de-degustare'")->fetchColumn(), 0, 10)
    && ($eveniment['Event']['offers']['price'] ?? '') === '0.00'
    && !isset($articol['Event']), implode(', ', $lipsa) . ' ' . json_encode($eveniment['Event'] ?? null, JSON_UNESCAPED_UNICODE));
$acasa = $jsonLd($cerere($port, 'GET', '/')['corp']);
$lipsa = $are($acasa['Organization'] ?? [], ['name', 'url', 'logo']);
$verifica('Organization pe prima pagină: name, url, logo', $lipsa === [], implode(', ', $lipsa));
$dosarDemoE3 = DateSite::dosar();
try {
    DateSite::reseteaza($radacina . '/site-uri/vertij');
    $tipVt = (string) DateSite::seo('organizatie.tip', '');
    $nodVt = JsonLd::organizatie(['name' => 'Asociația Demo', 'url' => 'https://exemplu.test', 'tip' => $tipVt, 'logo' => 'https://exemplu.test/l.png']);
} finally {
    DateSite::reseteaza($dosarDemoE3);
}
$verifica('vertij (seo.json → organizatie.tip): NGO cu name, url, logo; un tip necunoscut rămâne Organization', ($nodVt['@type'] ?? '') === 'NGO'
    && $are($nodVt, ['name', 'url', 'logo']) === [] && JsonLd::organizatie(['name' => 'X', 'url' => 'https://x.test', 'tip' => 'Ceva'])['@type'] === 'Organization');
// Adresa firmei pentru Google (9 decembrie 2026): PostalAddress în firmă doar cu strada și localitatea; fără ele, nodul de dinainte.
// Adresa e inventată (repo public).
$bazaOrg = ['name' => 'Firma Demo', 'url' => 'https://exemplu.test', 'email' => 'contact@exemplu.ro', 'telephone' => '0700000000',
    'sameAs' => ['https://www.facebook.com/firmademo']];
$nodToate = JsonLd::organizatie($bazaOrg + ['address' => JsonLd::adresaDinSetari(['seo_adresa_strada' => 'Str. Exemplului nr. 10',
    'seo_adresa_localitate' => 'Cluj-Napoca', 'seo_adresa_judet' => 'Cluj', 'seo_adresa_cod_postal' => '400000', 'seo_adresa_tara' => 'ro'])]);
$verifica('adresa firmei, toate câmpurile: address = PostalAddress (streetAddress, addressLocality, addressRegion, postalCode, addressCountry; '
    . '„ro” → „RO”), după telefon și înaintea lui sameAs', ($nodToate['address'] ?? null) === ['@type' => 'PostalAddress',
    'streetAddress' => 'Str. Exemplului nr. 10', 'addressLocality' => 'Cluj-Napoca', 'addressRegion' => 'Cluj', 'postalCode' => '400000',
    'addressCountry' => 'RO'] && array_keys($nodToate) === ['@type', '@id', 'name', 'url', 'email', 'telephone', 'address', 'sameAs'],
    json_encode($nodToate, JSON_UNESCAPED_UNICODE));
$nodPartial = JsonLd::organizatie($bazaOrg + ['address' => ['streetAddress' => 'Str. Exemplului nr. 10', 'addressLocality' => 'Cluj-Napoca',
    'addressRegion' => '  ', 'postalCode' => '']]);
$verifica('adresa firmei, doar strada și localitatea: fără județ și cod poștal (câmpurile goale lipsesc), țara implicită RO',
    ($nodPartial['address'] ?? null) === ['@type' => 'PostalAddress', 'streetAddress' => 'Str. Exemplului nr. 10', 'addressLocality' => 'Cluj-Napoca',
    'addressCountry' => 'RO'], json_encode($nodPartial['address'] ?? null, JSON_UNESCAPED_UNICODE));
$faraAdresa = JsonLd::script(JsonLd::organizatie($bazaOrg));
$verifica('adresa firmei goală, fără stradă sau fără localitate (și una doar din etichete HTML): nodul firmei octet cu octet cel de dinainte, fără address',
    !str_contains($faraAdresa, 'address') && JsonLd::script(JsonLd::organizatie($bazaOrg + ['address' => JsonLd::adresaDinSetari([])])) === $faraAdresa
    && JsonLd::script(JsonLd::organizatie($bazaOrg + ['address' => ['addressLocality' => 'Cluj-Napoca', 'addressRegion' => 'Cluj',
        'postalCode' => '400000', 'addressCountry' => 'RO']])) === $faraAdresa
    && JsonLd::script(JsonLd::organizatie($bazaOrg + ['address' => ['streetAddress' => 'Str. Exemplului nr. 10', 'addressLocality' => '<b> </b>']])) === $faraAdresa
    && JsonLd::adresaDinSetari([]) === ['streetAddress' => '', 'addressLocality' => '', 'addressRegion' => '', 'postalCode' => '', 'addressCountry' => '']);
$scriptRau = JsonLd::script(JsonLd::organizatie($bazaOrg + ['address' => [
    'streetAddress' => '  <b>Str.</b> „Exemplului” & "Co" </script><script>alert(1)</script> a < b, nr. 10 ',
    'addressLocality' => "Cluj-\n\tNapoca", 'addressRegion' => str_repeat('Județul Exemplu ', 20), 'postalCode' => '400<000',
    'addressCountry' => 'Romania']]));
$jsonRau = (string) preg_replace('#^<script type="application/ld\+json">(.*)</script>$#s', '$1', $scriptRau);
$adresaRea = (array) ((json_decode($jsonRau, true) ?: [])['address'] ?? []);
$verifica('adresa firmei, escaparea: HTML-ul scos, „<”, „>”, „&” ca \\u003C, \\u003E, \\u0026 (un singur </script>), spațiile strânse, județul '
    . 'tăiat la 100 de caractere, un cod poștal cu alte semne lipsește, o țară care nu e un cod de două litere devine RO',
    substr_count($scriptRau, '<') === 2 && substr_count($scriptRau, '>') === 2 && !str_contains($jsonRau, '&') && str_contains($jsonRau, '\\u0026')
    && str_contains($jsonRau, '\\u003C b') && ($adresaRea['streetAddress'] ?? '') === 'Str. „Exemplului” & "Co" a < b, nr. 10' && ($adresaRea['addressLocality'] ?? '') === 'Cluj- Napoca'
    && mb_strlen((string) ($adresaRea['addressRegion'] ?? '')) <= 101 && str_ends_with((string) ($adresaRea['addressRegion'] ?? ''), '…')
    && !isset($adresaRea['postalCode']) && ($adresaRea['addressCountry'] ?? '') === 'RO', $scriptRau);
$verifica('tipul firmei din admin (seo_organizatie_tip): unul din TIPURI_ORGANIZATIE câștigă peste pachet; gol sau necunoscut = cel din pachet',
    JsonLd::tipOrganizatie(['seo_organizatie_tip' => 'LocalBusiness'], 'NGO') === 'LocalBusiness' && JsonLd::tipOrganizatie([], 'NGO') === 'NGO'
    && JsonLd::tipOrganizatie(['seo_organizatie_tip' => ''], '') === '' && JsonLd::tipOrganizatie(['seo_organizatie_tip' => 'Restaurant'], 'NGO') === 'NGO'
    && JsonLd::organizatie(['name' => 'X', 'url' => 'https://x.test', 'tip' => JsonLd::tipOrganizatie([], '')])['@type'] === 'Organization');
$lista = $jsonLd($cerere($port, 'GET', '/categorie/ceaiuri')['corp']);
$elemente = (array) ($lista['ItemList']['itemListElement'] ?? []);
$verifica('ItemList pe categorie: itemListElement cu position și url (produsele afișate); nu pe căutare', $elemente !== []
    && array_filter($elemente, static fn (array $e): bool => !isset($e['position'], $e['url']) || !str_contains((string) $e['url'], '/produs/')) === []
    && !isset($jsonLd($cerere($port, 'GET', '/magazin?q=ceai')['corp'])['ItemList'])
    && isset($jsonLd($cerere($port, 'GET', '/blog')['corp'])['ItemList']));
// Un articol doar pentru membri: nicio dată structurată.
try {
    $db->prepare('UPDATE blog_posts SET requires_active_account = 1 WHERE id = ?')->execute([$idArticol]);
    $restrans = $cerere($port, 'GET', '/blog/cum-alegi-un-ceai-pentru-seara');
    $verifica('un articol doar pentru membri: niciun bloc JSON-LD pe pagina lui (' . $restrans['cod'] . ')',
        !str_contains($restrans['corp'], 'application/ld+json'));
} finally {
    $db->prepare('UPDATE blog_posts SET requires_active_account = 0 WHERE id = ?')->execute([$idArticol]);
}

// ---------------------------------------------------------------------------------------------------------------------
// 4. Livrarea și returul din admin, codul EAN, blogul, catalogul GR.
// ---------------------------------------------------------------------------------------------------------------------
$verifica('PoliticaLivrare: fără seo.json (demo) și fără setări, nimic; cu setările din admin, returul lor; „0” oprește chiar și cu seo.json',
    !PoliticaLivrare::activ([]) && PoliticaLivrare::retur([]) === []
    && PoliticaLivrare::retur(['seo_livrare_retur' => '1', 'seo_retur_zile' => '30', 'seo_retur_pagina' => '/retur', 'seo_retur_taxe' => 'gratuit'])
        === ['zile' => 30, 'pagina' => '/retur', 'taxe' => 'gratuit']
    && PoliticaLivrare::retur(['seo_livrare_retur' => '1', 'seo_retur_zile' => 'x', 'seo_retur_pagina' => '/retur']) === []
    && !PoliticaLivrare::activ(['seo_livrare_retur' => '0']));
$jarE3 = $jarNou('seo-e3');
$cerere($port, 'POST', '/admin/login', [], $jarE3, ['email' => $adminEmail, 'password' => $parola]);
$paginaSetari = $cerere($port, 'GET', '/admin/settings/store?tab=seo', [], $jarE3)['corp'];
preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $paginaSetari, $mJeton);
$cheiLivrare = array_merge(PoliticaLivrare::SETARI_ADMIN, ['seo_livrare_pregatire_min', 'seo_livrare_pregatire_max', 'seo_livrare_transport_min',
    'seo_livrare_transport_max']);
$livrareInainte = array_intersect_key(Settings::all($db), array_flip($cheiLivrare));
try {
    $cerere($port, 'POST', '/admin/settings/store', [], $jarE3, ['action' => 'save_livrare_retur_google', 'seo_livrare_retur' => '1',
        'seo_retur_zile' => '14', 'seo_retur_pagina' => '/termeni-si-conditii', 'seo_retur_taxe' => 'client', 'seo_livrare_serviciu' => 'Curier Demo']);
    $faraJeton = (string) (Settings::all($db)['seo_retur_zile'] ?? '');
    $r = $cerere($port, 'POST', '/admin/settings/store', [], $jarE3, ['_csrf' => (string) ($mJeton[1] ?? ''), 'action' => 'save_livrare_retur_google',
        'seo_livrare_retur' => '1', 'seo_retur_zile' => '14', 'seo_retur_pagina' => '/termeni-si-conditii', 'seo_retur_taxe' => 'client',
        'seo_livrare_serviciu' => 'Curier Demo', 'seo_livrare_pregatire_min' => '0', 'seo_livrare_pregatire_max' => '1',
        'seo_livrare_transport_min' => '1', 'seo_livrare_transport_max' => '3']);
    $acasaCuRetur = $jsonLd($cerere($port, 'GET', '/')['corp']);
    $verifica('Setări magazin → SEO Google → „Livrare și retur în Google”: secțiunea există, fără jeton nu salvează, cu jeton returul ajunge în '
        . 'Organization (14 zile, transportul plătit de client, linkul condițiilor)', str_contains($paginaSetari, 'id="setari-livrare-retur"')
        && $faraJeton === (string) ($livrareInainte['seo_retur_zile'] ?? '') && $r['cod'] === 302
        && ($acasaCuRetur['Organization']['hasMerchantReturnPolicy']['merchantReturnDays'] ?? null) === 14
        && str_ends_with((string) ($acasaCuRetur['Organization']['hasMerchantReturnPolicy']['merchantReturnLink'] ?? ''), '/termeni-si-conditii'),
        json_encode($acasaCuRetur['Organization']['hasMerchantReturnPolicy'] ?? null));
    $cerere($port, 'POST', '/admin/settings/store', [], $jarE3, ['_csrf' => (string) ($mJeton[1] ?? ''), 'action' => 'save_livrare_retur_google',
        'seo_livrare_retur' => '0', 'seo_retur_zile' => '14', 'seo_retur_pagina' => '/termeni-si-conditii']);
    $verifica('„Nu”: returul dispare din Organization', !isset($jsonLd($cerere($port, 'GET', '/')['corp'])['Organization']['hasMerchantReturnPolicy']));
} finally {
    Settings::save($db, array_merge(array_fill_keys($cheiLivrare, ''), $livrareInainte));
}
// Adresa firmei pentru Google din admin (9 decembrie 2026; Setări → SEO și Google → „Adresa firmei pentru Google”): fără jeton nu
// salvează; cu toate câmpurile și „Firmă locală”, LocalBusiness cu adresa întreagă; doar strada și localitatea, adresa fără ele;
// golită, prima pagină e octet cu octet cea de dinainte. Cât e goală, formularul propune adresa expeditorului FAN, fără s-o trimită.
// Adresele sunt inventate (repo public). La final, rândurile de dinainte (sau lipsa lor) la loc.
$cheiAdresa = array_merge(array_keys(JsonLd::SETARI_ADRESA), [JsonLd::SETARE_TIP, 'fan_sender_street', 'fan_sender_street_no',
    'fan_sender_locality', 'fan_sender_county', 'fan_sender_zip_code']);
$randuriAdresa = [];
foreach ($cheiAdresa as $cheie) {
    $st = $db->prepare('SELECT `value` FROM settings WHERE `key` = ?');
    $st->execute([$cheie]);
    $randuriAdresa[$cheie] = $st->fetchColumn();
}
$blocuriJsonLd = static function (string $corp): string {
    preg_match_all('#<script type="application/ld\+json">.*?</script>#s', $corp, $m);
    return implode("\n", $m[0]);
};
try {
    // Pornim de la adresa goală și fără expeditorul FAN (datele demo îl au: fără el, nicio propunere în formular).
    $db->exec("DELETE FROM settings WHERE `key` IN ('" . implode("', '", $cheiAdresa) . "')");
    \App\Support\ResponseCache::purgePageCache();
    $acasaInainte = $cerere($port, 'GET', '/');
    $acasaInainte2 = $cerere($port, 'GET', '/');
    $paginaAdresa = $cerere($port, 'GET', '/admin/settings/store?tab=seo', [], $jarE3)['corp'];
    preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $paginaAdresa, $mJetonAdresa);
    $jetonAdresa = (string) ($mJetonAdresa[1] ?? '');
    $postAdresa = ['action' => 'save_adresa_google', 'seo_adresa_strada' => '  Str. Exemplului   nr. 10 ', 'seo_adresa_localitate' => 'Cluj-Napoca',
        'seo_adresa_judet' => 'Cluj', 'seo_adresa_cod_postal' => '400000', 'seo_adresa_tara' => 'ro', 'seo_organizatie_tip' => 'LocalBusiness'];
    $cerere($port, 'POST', '/admin/settings/store', [], $jarE3, $postAdresa);
    $faraJetonAdresa = (string) (Settings::all($db)['seo_adresa_strada'] ?? '');
    $r = $cerere($port, 'POST', '/admin/settings/store', [], $jarE3, ['_csrf' => $jetonAdresa] + $postAdresa);
    $acasaCuAdresa = $jsonLd($cerere($port, 'GET', '/')['corp']);
    $verifica('Setări → SEO și Google → „Adresa firmei pentru Google”: secțiunea există (cu „Google nu primește acum nicio adresă”), fără jeton nu '
        . 'salvează, cu jeton și „Firmă locală” prima pagină are LocalBusiness cu adresa întreagă (spațiile strânse, „ro” → „RO”), iar WebSite rămâne',
        str_contains($paginaAdresa, 'id="setari-adresa-google"') && str_contains($paginaAdresa, 'Google nu primește acum nicio adresă')
        && $faraJetonAdresa === '' && $r['cod'] === 302 && str_contains((string) ($r['antete']['location'] ?? ''), 'tab=seo')
        && ($acasaCuAdresa['LocalBusiness']['address'] ?? null) === ['@type' => 'PostalAddress', 'streetAddress' => 'Str. Exemplului nr. 10',
            'addressLocality' => 'Cluj-Napoca', 'addressRegion' => 'Cluj', 'postalCode' => '400000', 'addressCountry' => 'RO']
        && !isset($acasaCuAdresa['Organization']) && isset($acasaCuAdresa['WebSite']),
        json_encode($acasaCuAdresa['LocalBusiness'] ?? array_keys($acasaCuAdresa), JSON_UNESCAPED_UNICODE));
    $cerere($port, 'POST', '/admin/settings/store', [], $jarE3, ['_csrf' => $jetonAdresa, 'action' => 'save_adresa_google',
        'seo_adresa_strada' => 'Str. Exemplului nr. 10', 'seo_adresa_localitate' => 'Cluj-Napoca', 'seo_adresa_judet' => '', 'seo_adresa_cod_postal' => '4000<0',
        'seo_adresa_tara' => '', 'seo_organizatie_tip' => 'Restaurant']);
    $setariPartial = Settings::all($db);
    $acasaPartial = $jsonLd($cerere($port, 'GET', '/')['corp']);
    $verifica('doar strada și localitatea (un cod poștal cu alte semne și un tip necunoscut nu se salvează): Organization cu adresa fără județ și cod, țara RO',
        ($setariPartial['seo_adresa_cod_postal'] ?? '') === '' && ($setariPartial[JsonLd::SETARE_TIP] ?? '') === ''
        && ($acasaPartial['Organization']['address'] ?? null) === ['@type' => 'PostalAddress', 'streetAddress' => 'Str. Exemplului nr. 10',
            'addressLocality' => 'Cluj-Napoca', 'addressCountry' => 'RO'], json_encode($acasaPartial['Organization'] ?? null, JSON_UNESCAPED_UNICODE));
    $cerere($port, 'POST', '/admin/settings/store', [], $jarE3, ['_csrf' => $jetonAdresa, 'action' => 'save_adresa_google',
        'seo_adresa_strada' => 'Str. Exemplului nr. 10', 'seo_adresa_localitate' => '', 'seo_organizatie_tip' => '']);
    $faraLocalitate = $cerere($port, 'GET', '/')['corp'];
    $cerere($port, 'POST', '/admin/settings/store', [], $jarE3, ['_csrf' => $jetonAdresa, 'action' => 'save_adresa_google', 'seo_adresa_strada' => '',
        'seo_adresa_localitate' => '', 'seo_adresa_judet' => '', 'seo_adresa_cod_postal' => '', 'seo_adresa_tara' => '', 'seo_organizatie_tip' => '']);
    $acasaGoala = $cerere($port, 'GET', '/');
    $verifica('fără localitate, apoi golită: datele structurate ale primei pagini sunt cele de dinainte; golită, toată pagina e octet cu octet '
        . 'cea de dinainte (două cereri de dinainte sunt și ele la fel)', $acasaInainte['corp'] === $acasaInainte2['corp']
        && $blocuriJsonLd($faraLocalitate) === $blocuriJsonLd($acasaInainte['corp']) && !str_contains($faraLocalitate, 'PostalAddress')
        && $acasaGoala['corp'] === $acasaInainte['corp'] && $acasaGoala['cod'] === $acasaInainte['cod'] && $blocuriJsonLd($acasaInainte['corp']) !== '');
    // Propunerea din adresa expeditorului FAN (Setări livrare): până la prima salvare (niciun rând seo_adresa_*), în câmpuri, cu
    // nota ei; Google tot nu primește nimic. După o salvare, chiar goală, nu mai revine (altfel o salvare făcută doar pentru tip ar
    // trimite lui Google adresa expeditorului, poate un depozit).
    $db->exec("DELETE FROM settings WHERE `key` IN ('" . implode("', '", array_keys(JsonLd::SETARI_ADRESA)) . "')");
    Settings::save($db, ['fan_sender_street' => 'Strada Demo', 'fan_sender_street_no' => '7', 'fan_sender_locality' => 'Brașov',
        'fan_sender_county' => 'Brașov', 'fan_sender_zip_code' => '500001']);
    \App\Support\ResponseCache::purgePageCache();
    $paginaPropusa = $cerere($port, 'GET', '/admin/settings/store?tab=seo', [], $jarE3)['corp'];
    $verifica('adresa nesalvată încă și expeditorul FAN scris: câmpurile propun adresa lui („Strada Demo, nr. 7”, Brașov, 500001) cu nota '
        . '„propuse”, iar prima pagină rămâne fără adresă', str_contains($paginaPropusa, 'data-adresa-google-propusa')
        && str_contains($paginaPropusa, 'name="seo_adresa_strada" maxlength="200" value="Strada Demo, nr. 7"')
        && str_contains($paginaPropusa, 'name="seo_adresa_cod_postal" maxlength="12" value="500001"')
        && $blocuriJsonLd($cerere($port, 'GET', '/')['corp']) === $blocuriJsonLd($acasaInainte['corp']));
    $cerere($port, 'POST', '/admin/settings/store', [], $jarE3, ['_csrf' => $jetonAdresa, 'action' => 'save_adresa_google', 'seo_adresa_strada' => '',
        'seo_adresa_localitate' => '', 'seo_adresa_judet' => '', 'seo_adresa_cod_postal' => '', 'seo_adresa_tara' => '', 'seo_organizatie_tip' => 'NGO']);
    $paginaDupaGolire = $cerere($port, 'GET', '/admin/settings/store?tab=seo', [], $jarE3)['corp'];
    $acasaDoarTip = $jsonLd($cerere($port, 'GET', '/')['corp']);
    $verifica('adresa salvată goală (doar tipul ales), cu expeditorul FAN tot scris: nicio propunere și câmpurile goale (o nouă salvare nu '
        . 'trimite adresa expeditorului), prima pagină cu tipul ales și fără adresă', !str_contains($paginaDupaGolire, 'data-adresa-google-propusa')
        && str_contains($paginaDupaGolire, 'name="seo_adresa_strada" maxlength="200" value=""')
        && str_contains($paginaDupaGolire, 'Google nu primește acum nicio adresă')
        && isset($acasaDoarTip['NGO']) && !isset($acasaDoarTip['NGO']['address']) && !isset($acasaDoarTip['Organization']),
        json_encode(array_keys($acasaDoarTip), JSON_UNESCAPED_UNICODE));
} finally {
    $db->exec("DELETE FROM settings WHERE `key` IN ('" . implode("', '", $cheiAdresa) . "')");
    $puneRand = $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (?, ?)');
    foreach ($randuriAdresa as $cheie => $valoare) {
        if ($valoare !== false) {
            $puneRand->execute([$cheie, (string) $valoare]);
        }
    }
    \App\Support\ResponseCache::purgePageCache();
}
// Codul EAN din editorul produsului (pe un produs adăugat aici, șters la final).
$idProdusEan = 0;
try {
    $db->exec("DELETE FROM products WHERE slug = 'produs-e3-ean'");
    $db->prepare("INSERT INTO products (name, slug, price, stock, is_active, description, short_description) VALUES ('Produs E3 EAN', 'produs-e3-ean', 10, 5, 1, '', '')")
        ->execute();
    $idProdusEan = (int) $db->lastInsertId();
    $salveaza = static fn (string $ean): array => $cerere($port, 'POST', '/admin/products/' . $idProdusEan . '/update', [], $jarE3, [
        'name' => 'Produs E3 EAN', 'slug' => 'produs-e3-ean', 'price' => '10', 'stock' => '5', 'is_active' => '1', 'vat_percent' => '21',
        'vat_included' => '1', 'ean' => $ean]);
    $salveaza('5901234123457');
    $bun = $db->query('SELECT ean FROM products WHERE id = ' . $idProdusEan)->fetchColumn();
    $salveaza('5901234123458');
    $dupaGresit = $db->query('SELECT ean FROM products WHERE id = ' . $idProdusEan)->fetchColumn();
    $mesaj = $cerere($port, 'GET', '/admin/products', [], $jarE3)['corp'];
    $verifica('codul EAN din editor: unul valid se salvează, unul cu cifra de control greșită nu (rămâne cel de dinainte), cu mesaj; câmpul e în editor',
        $bun === '5901234123457' && $dupaGresit === '5901234123457' && str_contains($mesaj, 'nu e valid') && str_contains($mesaj, 'name="ean" id="p_ean"'),
        var_export([$bun, $dupaGresit], true));
} finally {
    if ($idProdusEan > 0) {
        $db->prepare('DELETE FROM products WHERE id = ?')->execute([$idProdusEan]);
    }
}
// Blogul: căutarea, filtrele din adresă, paginile 2+.
$cautare = $cerere($port, 'GET', '/blog?q=ceai')['corp'];
$filtru = $cerere($port, 'GET', '/blog?categorie=noutati')['corp'];
$filtruEticheta = $cerere($port, 'GET', '/blog?eticheta=ceaiuri-demo')['corp'];
$verifica('blogul (avansat): căutarea e noindex,follow fără canonical; ?categorie= și ?eticheta= au canonicalul paginii lor',
    str_contains($cautare, '<meta name="robots" content="noindex,follow">') && !str_contains($cautare, 'rel="canonical"')
    && str_contains($filtru, '<link rel="canonical" href="http://127.0.0.1:' . $port . '/blog/categorie/noutati">')
    && str_contains($filtruEticheta, '<link rel="canonical" href="http://127.0.0.1:' . $port . '/blog/eticheta/ceaiuri-demo">'));
$idsNoi = [];
try {
    $puneArticol = $db->prepare("INSERT INTO blog_posts (title, slug, excerpt, content, is_published, published_at, category_id) VALUES (?, ?, 'E3', '<p>E3</p>', 1, NOW() - INTERVAL 1 DAY, ?)");
    for ($i = 0; $i < 14; $i++) {
        $puneArticol->execute(['Articol E3 ' . $i, 'articol-e3-' . $i, $idCategorieBlog]);
        $idsNoi[] = (int) $db->lastInsertId();
    }
    $pagina2 = $cerere($port, 'GET', '/blog?page=2')['corp'];
    $pagina99 = $cerere($port, 'GET', '/blog?page=99')['corp'];
    preg_match('#<link rel="canonical" href="([^"]+)"#', $pagina99, $c99);
    $verifica('pagina 2 a blogului are canonicalul ei (?page=2); o pagină care nu există (?page=99) e ultima, cu canonicalul ei',
        str_contains($pagina2, '<link rel="canonical" href="http://127.0.0.1:' . $port . '/blog?page=2">')
        && preg_match('#/blog\?page=\d$#', (string) ($c99[1] ?? '')) === 1 && !str_contains((string) ($c99[1] ?? ''), 'page=99'), (string) ($c99[1] ?? ''));
} finally {
    if ($idsNoi !== []) {
        $db->exec('DELETE FROM blog_post_categories WHERE post_id IN (' . implode(',', $idsNoi) . ')');
        $db->exec('DELETE FROM blog_posts WHERE id IN (' . implode(',', $idsNoi) . ')');
    }
}
// Catalogul pe altă pagină (GR, OD-24): /produse?categorie=x → 301 /categorie/x.
$catalogInainte = (string) ($setariInainte['catalog_pagina'] ?? 'magazin');
try {
    $db->exec("DELETE FROM pages WHERE slug = 'produse-e3'");
    $db->prepare("INSERT INTO pages (title, slug, html_content, is_published) VALUES ('Produse E3', 'produse-e3', '{{shop_catalog}}', 1)")->execute();
    Settings::save($db, ['catalog_pagina' => 'produse-e3']);
    $r1 = $cerere($port, 'GET', '/produse-e3?categorie=ceaiuri&sort=price_asc');
    $r2 = $cerere($port, 'GET', '/produse-e3');
    $r3 = $cerere($port, 'GET', '/categorie/ceaiuri');
    preg_match('#<link rel="canonical" href="([^"]+)"#', $r3['corp'], $c3);
    $verifica('catalogul pe altă pagină (GR: /produse): ?categorie=x → 301 la /categorie/x (sortarea păstrată); pagina catalogului 200; '
        . 'categoria cu canonicalul ei', $r1['cod'] === 301 && $locatie($r1) === '/categorie/ceaiuri?sort=price_asc' && $r2['cod'] === 200
        && ($c3[1] ?? '') === 'http://127.0.0.1:' . $port . '/categorie/ceaiuri', $r1['cod'] . ' ' . $locatie($r1));
} finally {
    Settings::save($db, ['catalog_pagina' => $catalogInainte]);
    $db->exec("DELETE FROM pages WHERE slug = 'produse-e3'");
}

// ---------------------------------------------------------------------------------------------------------------------
// 5. verifica-redirecturi.php: 40 de adrese inventate.
// ---------------------------------------------------------------------------------------------------------------------
$listaE3 = ['adresa_veche'];
foreach (array_slice(array_map($cale, array_keys($toate)), 0, 30) as $c) {
    $listaE3[] = 'https://site-vechi.example' . $c;
}
foreach (['/produse', '/brand/livada-demo', '/articol-vechi-despre-ceai', '/produs/ceai-menta-vechi', '/jurnal-vechi', '/Majuscule-Veche/'] as $c) {
    $listaE3[] = $c;
}
$listaE3[] = '/disparut';
$listaE3[] = '/wp-admin/setup-config.php';
$listaE3[] = '/tag/js';
$listaE3[] = '/adresa-e3-care-nu-exista';
$fisierLista = sys_get_temp_dir() . '/lista-e3-' . getmypid() . '.csv';
file_put_contents($fisierLista, implode("\n", $listaE3) . "\n");
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($radacina . '/tools/verificare/verifica-redirecturi.php') . ' --lista=' . escapeshellarg($fisierLista)
    . ' --baza=http://127.0.0.1:' . $port . ' --pauza=0 --pachet=demo 2>&1', $iesire, $codIesire);
@unlink($fisierLista);
$text = implode("\n", $iesire);
$verifica('verifica-redirecturi.php: 40 de adrese (30 din sitemap → 200, 6 reguli → 301 într-un salt, 3 reguli 410 voite) și o problemă voită '
    . '(404): codul 1 și exact acea cale', count($listaE3) - 1 === 40 && $codIesire === 1 && str_contains($text, '30  200 (pagină indexabilă')
    && str_contains($text, '6  301 într-un salt') && str_contains($text, '3  410 (dispărută voit)') && str_contains($text, 'PROBLEME (1)')
    && str_contains($text, '/adresa-e3-care-nu-exista  →  404'), $text);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($radacina . '/tools/verificare/verifica-redirecturi.php') . ' --lista=/nu/exista.csv --baza=http://127.0.0.1:'
    . $port . ' 2>&1', $iesire2, $cod2);
$verifica('verifica-redirecturi.php: o listă care nu există e refuzată (cod 2, nicio cerere)', $cod2 === 2);

// Revizuirea WP-39/40: ținta adevărată a unui 301 (Location relativ rezolvat, schema și gazda), canonicalul pe exact gazda
// lui --baza, parametrii de urmărire ignorați, 301 în masă spre prima pagină semnalat.
require_once $radacina . '/tools/verificare/lib/redirecturi.php';
$vr = \Unelte\Verificare\VerificaRedirecturi::class;
$verifica('verifica-redirecturi: un Location relativ („c”, „../x”, „?p=2”, „//alt”) se rezolvă față de adresa cerută; schema://gazda[:port] '
    . 'cu portul implicit scos; utm_*, gclid și fbclid ignorați la comparație',
    $vr::rezolva('http://h.test/a/b', 'c') === 'http://h.test/a/c' && $vr::rezolva('http://h.test/a/b/c', '../x') === 'http://h.test/a/x'
    && $vr::rezolva('https://h.test/a', '?p=2') === 'https://h.test/a?p=2' && $vr::rezolva('https://h.test/a', '//alt.test/z') === 'https://alt.test/z'
    && $vr::rezolva('https://h.test/a', '/z#sus') === 'https://h.test/z' && $vr::rezolva('https://h.test/a', "/z\r\nX: y") === null
    && $vr::origine('HTTPS://H.Test:443/x') === 'https://h.test' && $vr::origine('http://h.test:8080/') === 'http://h.test:8080'
    && $vr::normalizeaza('/p?utm_source=a&x=1&gclid=2&fbclid=3') === '/p?x=1' && $vr::normalizeaza('/p?utm_medium=e') === '/p');
$amprentaRegula = static fn (string $de): string => \App\Support\Redirectionari::amprenta($de, false);
$puneRegula = $db->prepare("INSERT INTO seo_redirects (from_hash, from_path, is_prefix, to_url, code, is_active, source) VALUES (?, ?, 0, ?, 301, 1, 'manual')");
try {
    $puneRegula->execute([$amprentaRegula('/e3-spre-acasa'), '/e3-spre-acasa', '/']);
    $puneRegula->execute([$amprentaRegula('/index.php'), '/index.php', '/']);
    \App\Support\Redirectionari::reconstruieste($db);
    $fisierLista2 = sys_get_temp_dir() . '/lista-e3b-' . getmypid() . '.csv';
    file_put_contents($fisierLista2, "/e3-spre-acasa\n/index.php\n/magazin?utm_source=test&gclid=x\n");
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($radacina . '/tools/verificare/verifica-redirecturi.php') . ' --lista=' . escapeshellarg($fisierLista2)
        . ' --baza=http://127.0.0.1:' . $port . ' --pauza=0 2>&1', $iesire3, $cod3);
    @unlink($fisierLista2);
    $text3 = implode("\n", $iesire3);
    $verifica('verifica-redirecturi: 301 spre prima pagină = problemă (afară de /index.php, un alias al ei); /magazin?utm_source=…&gclid=… = 200 bun '
        . '(parametrii de urmărire ignorați la canonical)', $cod3 === 1 && str_contains($text3, 'PROBLEME (1)')
        && str_contains($text3, '/e3-spre-acasa  →  301 → /') && str_contains($text3, '1  301 într-un salt') && str_contains($text3, '1  200 (pagină indexabilă'), $text3);
} finally {
    $db->exec("DELETE FROM seo_redirects WHERE from_path IN ('/e3-spre-acasa', '/index.php') AND source = 'manual'");
    \App\Support\Redirectionari::reconstruieste($db);
}
