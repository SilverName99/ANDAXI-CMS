<?php

declare(strict_types=1);

/**
 * Testele designurilor listelor de produse (decembrie 2026; docs/PLUGINURI.md, „Catalog produse” → „Designurile listelor de
 * produse”; poarta G-designuri), cu serverul de dezvoltare, pe baza de test cu datele demo și câteva date inventate ale testului
 * (două pachete, o pagină de probă, cutii de promoție, descrierea SEO a unei categorii):
 *
 *   tools/dev/php.sh tools/dev/test-designuri.php                 # A–F
 *   tools/dev/php.sh tools/dev/test-designuri.php --fara-browser  # fără partea E (Chromium)
 *
 * A. Fără server: codul {{produse:…}} (sursele, cele greșite), opțiunile (lista albă a designurilor, limitele, linkurile,
 *    culorile, `ordine`, `pana`, `prag_stoc`), alegerea produselor pe fiecare sursă (și ascunsele, ordinea înainte/după
 *    limită), stocul arătat doar cunoscut și sub prag, timpul rămas, economia pachetului, cutiile de promoție și grila mixtă.
 * B. Secțiunile din pagini: fiecare design randat pe o pagină cu produse, grila de azi fără design (și products_by_template
 *    neschimbat), sursele (sablon, categorie, reduse, noi, populare, alese, cele necunoscute), escaparea, oferta (stocul din ERP
 *    sub și peste prag, epuizat, necunoscut; termenul viitor, trecut, greșit), comparația (coloana recomandată, rândul
 *    pachetelor), pachetul (cu și fără pachete, cu pluginul oprit), magazinul oprit (fără prețuri și coș), catalogul oprit.
 * C. Catalogul cu design: fiecare design pe /magazin, aceleași adrese ale filtrelor și ale sortării ca azi, filtrul
 *    categoriei, sortarea după preț, un design necunoscut = pagina de azi octet cu octet, bannerul categoriei (SEO-ul ei),
 *    ghidul (plăcile alese), grila mixtă (cutiile la poziția lor, cele peste listă lipsă, fără cutii nimic).
 * D. Adminul: lista codurilor în cele patru editoare (fiecare cod de dinainte prezent, grupurile, constructorul doar în
 *    editorul paginilor, codurile pluginurilor oprite lipsă), Produse → „Cutii de promoție” (fără jeton refuzat, salvarea
 *    curățată, ștergerea).
 * E. În Chromium (tools/dev/designuri-browser.cjs), 1280 și 390 px: fără derulare laterală pe fiecare pagină, butoanele și
 *    tastele caruselului, sertarul filtrelor, căutarea ghidului, numărătoarea ofertei, lista codurilor (căutarea, „Inserează” în
 *    CodeMirror, constructorul). Capturile în $CMS_DEV_DIR/designuri/ (sau CMS_DEV_CAPTURI_DESIGNURI).
 * F. Curățenia: toată baza pusă la loc (CHECKSUM TABLE), licența „toate”, cache-ul paginilor și al stocului din ERP; jurnalul
 *    PHP fără avertismente noi.
 *
 * Raportul: $CMS_DEV_DIR/test-designuri-raport.txt. Cod de ieșire 0 doar dacă totul a trecut.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
require_once $radacina . '/bootstrap.php';
require_once __DIR__ . '/lib/salvari-admin.php';

use App\Support\Database;
use App\Support\DesignuriProduse as D;
use App\Support\Paths;
use App\Support\ResponseCache;

$faraBrowser = in_array('--fara-browser', $argv, true);
$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$fisierRaport = $dosarDev . '/test-designuri-raport.txt';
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
$scrie('Test designurile listelor de produse ANDAXI-CMS — ' . date('Y-m-d H:i:s') . ', PHP ' . PHP_VERSION);

// ── A. Fără server ───────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== A. Regulile, fără server');
$c = D::parseazaCod('sablon=Pachete-Iarna|design=carusel|limit=4|titlu=Ce &amp; cum');
$verifica('codul: sursa cu valoare (slug cu litere mici), opțiunile, entitățile citite ca text',
    $c !== null && $c['sursa']['tip'] === 'sablon' && $c['sursa']['valoare'] === 'pachete-iarna' && $c['optiuni']['design'] === 'carusel'
    && $c['optiuni']['limit'] === '4' && $c['optiuni']['titlu'] === 'Ce & cum', json_encode($c));
$verifica('codul: sursele fără valoare (reduse, noi, populare)', D::parseazaCod('reduse')['sursa']['tip'] === 'reduse'
    && D::parseazaCod(' noi |limit=3')['sursa']['tip'] === 'noi' && D::parseazaCod('populare')['sursa']['valoare'] === '');
$verifica('codul: alese în ordinea scrisă, fără dubluri și fără ce nu e număr', D::parseazaCod('alese=18, 12;18,x,25')['sursa']['iduri'] === [18, 12, 25]);
$verifica('codul: sursa necunoscută, alese fără id-uri, slug cu caractere interzise → nimic', D::parseazaCod('toate') === null
    && D::parseazaCod('alese=x') === null && D::parseazaCod('categorie=<b>') === null && D::parseazaCod('sablon=') === null);
$o = D::optiuniSectiune(['design' => '<script>', 'limit' => '999', 'link' => 'javascript:alert(1)', 'ordine' => 'DROP', 'prag_stoc' => '-3']);
$verifica('opțiunile: design în afara listei albe → grila de azi; limita tăiată la 48; link javascript: scos; ordine necunoscută scoasă; pragul implicit',
    $o['design'] === '' && $o['limit'] === 48 && $o['link'] === '' && $o['ordine'] === '' && $o['prag_stoc'] === 15, json_encode($o));
$verifica('opțiunile: limita implicită 8, 5 la evidentiat, 4 la comparatie; products_by_template fără limită',
    D::optiuniSectiune([])['limit'] === 8 && D::optiuniSectiune(['design' => 'evidentiat'])['limit'] === 5
    && D::optiuniSectiune(['design' => 'COMPARATIE'])['limit'] === 4 && D::optiuniSectiune([], true)['limit'] === 0
    && D::optiuniSectiune(['limit' => '0'])['limit'] === 1);
$verifica('linkurile: doar /cale sau http(s); nu //gazdă, nu ghilimele', D::linkSigur('/pachete') === '/pachete' && D::linkSigur('https://ex.ro/a') === 'https://ex.ro/a'
    && D::linkSigur('//rau.ro') === '' && D::linkSigur('/a" onmouseover="x') === '' && D::linkSigur('data:text/html,x') === '');
$verifica('linkurile: nu „/\\gazdă” (browserul o citește //gazdă), nu „\\” și nu caractere de control', D::linkSigur('/\\rau.ro/x') === ''
    && D::linkSigur('/a\\b') === '' && D::linkSigur("/a\x01b") === '' && D::linkSigur("/a\x7f") === '' && D::linkSigur('/categorie/ceai-verde?x=1&y=2') === '/categorie/ceai-verde?x=1&y=2');
$verifica('culorile: doar #rgb/#rrggbb', D::culoareSigura('#D93A3A', '') === '#d93a3a' && D::culoareSigura('red;background:url(x)', '#000') === '#000');
$verifica('termenul: AAAA-LL-ZZ HH:MM în ora României; o dată greșită nu', D::pana('2026-12-31 23:00') === (new DateTimeImmutable('2026-12-31 23:00', new DateTimeZone('Europe/Bucharest')))->getTimestamp()
    && D::pana('2026-02-30 10:00') === null && D::pana('mâine') === null && D::pana('2026-12-31T23:00') !== null);
$verifica('timpul rămas: zile, ore, minute; gol după termen', D::timpRamas(1000 + 86400 + 3600 * 14 + 60 * 22, 1000) === '1 zi 14 h 22 min'
    && D::timpRamas(1000 + 300, 1000) === '5 min' && D::timpRamas(900, 1000) === '');
$om = D::optiuniMagazin(['design' => 'ghid', 'categorii' => 'ceaiuri:Somn liniștit, miere ,<x>:rău', 'intrebare' => 'Ce cauți?']);
$verifica('opțiunile catalogului: design din listă, plăcile slug:Eticheta în ordine (cele greșite sărite)',
    $om['design'] === 'ghid' && $om['categorii'] === [['slug' => 'ceaiuri', 'eticheta' => 'Somn liniștit'], ['slug' => 'miere', 'eticheta' => '']]
    && D::optiuniMagazin(['design' => 'altceva'])['design'] === '', json_encode($om));
$p = static fn (int $id, array $x = []): array => array_merge(['id' => $id, 'name' => 'P' . $id, 'price' => 10.0 * $id, 'base_price' => 10.0 * $id,
    'category' => 'A', 'extra_categories' => [], 'hidden_in_catalog' => 0, 'product_template_id' => 0], $x);
$lista = [$p(1, ['product_template_id' => 7]), $p(2, ['category' => 'B', 'hidden_in_catalog' => 1, 'price' => 5.0]), $p(3, ['price' => 20.0]),
    $p(4, ['extra_categories' => ['B']]), $p(5, ['product_template_id' => 7, 'hidden_in_catalog' => 1])];
$iduri = static fn (array $l): array => array_map(static fn (array $x): int => (int) $x['id'], $l);
$alege = static fn (string $tip, array $o, array $ctx = [], array $id = []): array
    => $iduri(D::selecteaza($lista, ['tip' => $tip, 'valoare' => '', 'iduri' => $id], $o + ['limit' => 0, 'ordine' => ''], $ctx));
$verifica('sursa sablon: produsele șablonului, și cel ascuns din listă (ca products_by_template)', $alege('sablon', [], ['id_sablon' => 7]) === [1, 5]);
$verifica('sursa categorie: principală sau suplimentară, fără cele ascunse', $alege('categorie', [], ['nume_categorie' => 'b']) === [4]);
$verifica('sursa reduse: prețul de azi sub cel de bază, fără cele ascunse', $alege('reduse', []) === [3]);
$verifica('sursa noi: id-ul descrescător, limita, apoi ordinea', $alege('noi', ['limit' => 2]) === [4, 3] && $alege('noi', ['limit' => 2, 'ordine' => 'pret-crescator']) === [3, 4]);
$verifica('sursa populare: sortarea dată (vânzările), fără ascunse', $alege('populare', ['limit' => 2], ['sorteaza_populare' => static fn (array $l): array
    => array_reverse($l)]) === [4, 3]);
$verifica('sursa alese: ordinea scrisă, un id lipsă sărit, și cel ascuns', $alege('alese', [], [], [5, 99, 2, 1]) === [5, 2, 1]);
$verifica('ordine la celelalte surse: înaintea limitei (cele mai ieftine N)', $alege('alese', ['ordine' => 'pret-crescator', 'limit' => 2], [], [4, 3, 1]) === [1, 3]);
$verifica('stocul arătat: doar din ERP sau din pachet, peste 0 și sub prag; precomanda niciodată',
    D::aratStocRamas(['stock' => 7], 15) === null && D::aratStocRamas(['stock' => 7, 'stock_from_erp' => 1], 15) === 7
    && D::aratStocRamas(['stock' => 20, 'stock_from_erp' => 1], 15) === null && D::aratStocRamas(['stock' => 0, 'stock_from_erp' => 1], 15) === null
    && D::aratStocRamas(['stock' => 3, 'stock_from_erp' => 1, 'preorder_enabled' => 1, 'out_of_stock' => 1], 15) === null);
$dupaId = [1 => $p(1), 3 => $p(3)];
$verifica('economia pachetului: suma prețurilor × cantitatea față de preț; produs lipsă sau sumă mai mică → nimic',
    D::economiePachet([['id' => 1, 'qty' => '2 cutii'], ['id' => 3, 'qty' => '']], $dupaId, 30.0) === ['suma' => 50.0, 'economie' => 20.0]
    && D::economiePachet([['id' => 1, 'qty' => '1'], ['id' => 9, 'qty' => '1']], $dupaId, 1.0) === null
    && D::economiePachet([['id' => 1, 'qty' => '1']], $dupaId, 15.0) === null);
$cutii = D::cutiiPromo([D::CHEIE_CUTII => json_encode([['text' => 'B', 'pozitie' => 3, 'link' => 'javascript:x', 'culoare' => 'rosu'],
    ['text' => '', 'pozitie' => 1], ['text' => 'A', 'pozitie' => 0, 'latime' => 2, 'culoare' => '#ABC'], ['text' => 'Oprită', 'activa' => false]])]);
$verifica('cutiile: fără text sărite, cele oprite sărite, linkul și culoarea curățate, în ordinea poziției',
    array_column($cutii, 'text') === ['A', 'B'] && $cutii[1]['link'] === '' && $cutii[1]['culoare'] === '' && $cutii[0]['culoare'] === '#abc'
    && $cutii[0]['latime'] === 2, json_encode($cutii));
$grila = D::grilaMixta([$p(1), $p(2)], [['text' => 'X', 'pozitie' => 0] + $cutii[0], ['pozitie' => 1] + $cutii[1], ['pozitie' => 5] + $cutii[1]]);
$verifica('grila mixtă: cutia 0 înainte, cutia după primul produs, cea peste listă lipsă',
    array_column($grila, 'tip') === ['cutie', 'produs', 'cutie', 'produs'], json_encode(array_column($grila, 'tip')));
$verifica('fără setare: nicio cutie', D::cutiiPromo([]) === [] && D::cutiiPromo([D::CHEIE_CUTII => 'nu e json']) === []);

// ── Serverul și baza ─────────────────────────────────────────────────────────────────────────────────────────────────
$port = (int) (getenv('CMS_DEV_PORT') ?: '8701');
$baza = 'http://127.0.0.1:' . $port;
$cerere = static function (string $metoda, string $cale, ?string $jar = null, array $date = []) use ($baza): array {
    $c = curl_init($baza . $cale);
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $metoda, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_NOPROXY => '*', CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/124.0 Safari/537.36',
            'Accept: text/html,*/*;q=0.8']]);
    if ($metoda === 'POST') {
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($date));
    }
    if ($jar !== null) {
        curl_setopt($c, CURLOPT_COOKIEFILE, $jar);
        curl_setopt($c, CURLOPT_COOKIEJAR, $jar);
    }
    $corp = (string) curl_exec($c);
    $cod = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    return ['cod' => $cod, 'corp' => $corp];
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
if (!$db instanceof PDO || (int) $db->query('SELECT COUNT(*) FROM products WHERE deleted_at IS NULL AND is_active = 1')->fetchColumn() < 10) {
    $scrie('EROARE: baza de test nu are datele demo; rulează întâi tools/dev/instaleaza.sh');
    exit(1);
}
$unu = static function (string $sql, array $param = []) use ($db): string {
    $stmt = $db->prepare($sql);
    $stmt->execute($param);
    $v = $stmt->fetchColumn();
    return $v === false || $v === null ? '' : (string) $v;
};
$tabeleBaza = [];
foreach ($db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
    ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN) as $tabel) {
    $chei = $db->prepare("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t
        AND CONSTRAINT_NAME = 'PRIMARY'");
    $chei->execute(['t' => $tabel]);
    $coloaneCheie = $chei->fetchAll(PDO::FETCH_COLUMN);
    $tabeleBaza[] = ['tabel' => (string) $tabel, 'unde' => '1 = 1', 'cheie' => count($coloaneCheie) === 1 ? (string) $coloaneCheie[0] : null];
}
$sumeBaza = static function () use ($db, $tabeleBaza): array {
    $sume = [];
    foreach ($db->query('CHECKSUM TABLE ' . implode(', ', array_map(static fn (array $t): string => '`' . $t['tabel'] . '`', $tabeleBaza)))
        ->fetchAll(PDO::FETCH_NUM) as $rand) {
        $sume[(string) $rand[0]] = (string) $rand[1];
    }
    return $sume;
};
$instantaneu = salvari_instantaneu($db, $tabeleBaza);
$sumeInainte = $sumeBaza();
$cacheErp = Paths::stocare('cache/erp-stock.json');
$cacheErpInainte = is_file($cacheErp) ? (string) file_get_contents($cacheErp) : null;
$fisierErori = $dosarDev . '/php-erori.log';
$pozitieErori = is_file($fisierErori) ? (int) filesize($fisierErori) : 0;
$parolaAdmin = trim((string) @file_get_contents($dosarDev . '/admin-parola.txt'));
$adminEmail = (string) (getenv('CMS_DEV_ADMIN_EMAIL') ?: 'admin@exemplu.ro');
$jarAdmin = $dosarDev . '/test-designuri-admin-' . getmypid() . '.txt';
$sesiuniInainte = glob(Paths::stocare('sessions') . '/sess_*') ?: [];
$licentaSchimbata = false;
$puneLaLoc = static function () use (&$licentaSchimbata, $db, $tabeleBaza, $instantaneu, $radacina, $jarAdmin, $amPornitServerul, $cacheErp,
    $cacheErpInainte, $sesiuniInainte): void {
    if ($licentaSchimbata) {
        exec(escapeshellarg($radacina . '/tools/dev/php.sh') . ' ' . escapeshellarg($radacina . '/tools/dev/licenta.php') . ' toate >/dev/null 2>&1');
        $licentaSchimbata = false;
    }
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
    salvari_pune_la_loc($db, $tabeleBaza, $instantaneu);
    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    ResponseCache::purgePageCache();
    \App\Support\ErpStock::flush();
    if ($cacheErpInainte !== null) {
        @file_put_contents($cacheErp, $cacheErpInainte);
    } else {
        @unlink($cacheErp);
    }
    foreach (array_diff(glob(Paths::stocare('sessions') . '/sess_*') ?: [], $sesiuniInainte) as $sesiune) {
        @unlink($sesiune);
    }
    @unlink($jarAdmin);
    if ($amPornitServerul) {
        exec(escapeshellarg($radacina . '/tools/dev/server.sh') . ' --opreste >/dev/null 2>&1');
    }
};
register_shutdown_function(static function () use ($puneLaLoc): void {
    $puneLaLoc();
});
$licenta = static function (string ...$argumente) use ($radacina, &$licentaSchimbata): bool {
    exec(escapeshellarg($radacina . '/tools/dev/php.sh') . ' ' . escapeshellarg($radacina . '/tools/dev/licenta.php') . ' '
        . implode(' ', array_map('escapeshellarg', $argumente)) . ' 2>&1', $iesire, $cod);
    $licentaSchimbata = $argumente !== ['toate'];
    ResponseCache::purgePageCache();
    return $cod === 0;
};
$setare = static function (string $cheie, string $valoare) use ($db): void {
    $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
        ->execute(['k' => $cheie, 'v' => $valoare]);
};
if (!$licenta('toate')) {
    $scrie('EROARE: licența „toate” nu s-a pus');
    exit(1);
}
$licentaSchimbata = false;
foreach (['erp_enabled' => '0', 'erp_stock_enabled' => '0', D::CHEIE_CUTII => ''] as $cheie => $valoare) {
    $setare($cheie, $valoare);
}

// Datele inventate ale testului: două pachete (din produsele demo), o pagină de probă, descrierea SEO a categoriei Ceaiuri.
$id = static fn (string $slug): int => (int) $unu('SELECT id FROM products WHERE slug = :s', ['s' => $slug]);
$pMenta = $id('ceai-de-menta');
$pMusetel = $id('ceai-de-musetel');
$pSencha = $id('ceai-verde-sencha');
$pTei = $id('ceai-de-tei');
$pSet = $id('set-cadou-ceaiuri');
$pCos = $id('cos-cadou-cu-miere');
$pMiereS = $id('miere-de-salcam');
$pMiereT = $id('miere-de-tei');
$pZinc = $id('zinc-15-mg');
$pD3 = $id('vitamina-d3-2000-ui');
$pMagneziu = $id('magneziu-bisglicinat');
$pEpuizat = $id('ceai-de-fructe-de-padure');
$db->prepare('UPDATE products SET bundle_items_json = :j WHERE id = :id')->execute(['id' => $pSet, 'j' => json_encode([
    ['id' => $pMenta, 'qty' => '1', 'desc' => ''], ['id' => $pMusetel, 'qty' => '1', 'desc' => ''], ['id' => $pSencha, 'qty' => '2', 'desc' => '']])]);
$db->prepare('UPDATE products SET bundle_items_json = :j WHERE id = :id')->execute(['id' => $pCos, 'j' => json_encode([
    ['id' => $pMiereS, 'qty' => '2', 'desc' => ''], ['id' => $pMiereT, 'qty' => '2', 'desc' => ''], ['id' => $pTei, 'qty' => '1', 'desc' => '']])]);
$idCeaiuri = (int) $unu("SELECT id FROM product_categories WHERE slug = 'ceaiuri'");
$db->prepare("INSERT INTO seo_pages (page_type, page_ref, title, description, image_url) VALUES ('category', :r, '', :d, '')
    ON DUPLICATE KEY UPDATE description = VALUES(description)")->execute(['r' => (string) $idCeaiuri, 'd' => 'Ceaiuri din plante alese, pentru seri liniștite.']);
$pagina = static function (string $html) use ($db): void {
    $db->prepare("DELETE FROM pages WHERE slug = 'proba-designuri'")->execute();
    $db->prepare("INSERT INTO pages (title, slug, html_content, css_content, js_content, is_published) VALUES ('Probă designuri', 'proba-designuri', :h, '', '', 1)")
        ->execute(['h' => $html]);
    ResponseCache::purgePageCache();
};
$html = static function (string $cale) use ($cerere): string {
    return $cerere('GET', $cale)['corp'];
};
$sectiuni = static function (string $corp): array {
    preg_match_all('#<section class="pd pd--([a-z-]+)"#', $corp, $m);
    return $m[1];
};
// Id-urile produselor dintr-o bucată de pagină, în ordine (formularul de coș sau linkul spre produs + slug).
$idDinCarduri = static function (string $corp) use ($db): array {
    preg_match_all('#href="/produs/([a-z0-9-]+)"#', $corp, $m);
    $iduri = [];
    $st = $db->prepare('SELECT id FROM products WHERE slug = :s');
    foreach ($m[1] as $slug) {
        $st->execute(['s' => $slug]);
        $i = (int) $st->fetchColumn();
        if ($i > 0 && !in_array($i, $iduri, true)) {
            $iduri[] = $i;
        }
    }
    return $iduri;
};
$bucata = static function (string $corp, string $design): string {
    $i = strpos($corp, '<section class="pd pd--' . $design . '"');
    if ($i === false) {
        return '';
    }
    $j = strpos($corp, '</section>', $i);
    return substr($corp, $i, $j === false ? null : $j - $i);
};

// ── B. Secțiunile din pagini ─────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== B. {{produse:…}} și designurile secțiunilor');
$pagina('<h1>Probă</h1>{{produse:noi|design=carusel|titlu=Recomandate pentru tine|limit=10}}{{produse:reduse|design=evidentiat|titlu=Produsul lunii}}'
    . '{{produse:categorie=ceaiuri|design=carduri-late|titlu=Ceaiuri|limit=4|link=/categorie/ceaiuri|text=Vezi toate ceaiurile}}'
    . '{{produse:reduse|design=oferta|titlu=Oferte de iarnă}}{{produse:alese=' . $pSet . ',' . $pCos . ',' . $pSencha . '|design=comparatie|recomandat=' . $pCos . '}}'
    . '{{produse:alese=' . $pSet . ',' . $pCos . ',' . $pMenta . '|design=pachet|titlu=Pachete}}');
$r = $cerere('GET', '/proba-designuri');
$verifica('pagina cu toate designurile: 200 și fiecare design în ordine', $r['cod'] === 200
    && $sectiuni($r['corp']) === ['carusel', 'evidentiat', 'carduri-late', 'oferta', 'comparatie', 'pachet'], json_encode($sectiuni($r['corp'])));
$verifica('niciun cod rămas în pagină; stilurile și scriptul designurilor o singură dată', !str_contains($r['corp'], '{{produse')
    && substr_count($r['corp'], '.pd-carusel__nav{') === 1 && substr_count($r['corp'], 'data-pd-carusel]:not') === 1);
$verifica('culoarea temei pe fiecare secțiune', substr_count($r['corp'], 'style="--pd-accent:' . \App\Support\Tema::culoarePrincipala() . '"') === 6);
$car = $bucata($r['corp'], 'carusel');
$verifica('carusel: cardurile catalogului (10), butoanele și rândul care se poate selecta', substr_count($car, 'class="bv-popular-card ') === 10
    && str_contains($car, 'data-pd-inapoi') && str_contains($car, 'data-pd-inainte') && str_contains($car, 'tabindex="0" role="region"'));
$evi = $bucata($r['corp'], 'evidentiat');
$verifica('evidentiat: unul mare cu descriere și coș, patru mici', substr_count($evi, 'class="pd-evid__mare"') === 1 && substr_count($evi, 'class="pd-mic"') === 4
    && str_contains($evi, 'class="pd-desc"') && str_contains($evi, 'action="/cos/adauga/'));
$lat = $bucata($r['corp'], 'carduri-late');
$verifica('carduri-late: patru ceaiuri, „Vezi produsul”, epuizatul marcat, banda „Vezi toate ceaiurile”', substr_count($lat, 'class="pd-lat"') === 4
    && substr_count($lat, '>Vezi produsul</a>') === 4 && preg_match('#<a class="pd-banner" href="/categorie/ceaiuri">\s*<span>Vezi toate ceaiurile</span>#', $r['corp']) === 1);
$verifica('produsele categoriei sunt toate din Ceaiuri', array_diff($idDinCarduri($lat), array_map('intval', $db->query("SELECT id FROM products WHERE category = 'Ceaiuri'")->fetchAll(PDO::FETCH_COLUMN))) === []);
$verifica('produsul cu oferte BBD: „Alege oferta” spre pagina lui (nu formularul coșului)', str_contains($bucata($r['corp'], 'oferta'), '>Alege oferta</a>')
    || !str_contains($r['corp'], 'OFERTE PREȚ'));

// Grila de azi fără design; products_by_template fără design neschimbat (aceeași vedere).
$pagina('{{produse:noi|limit=4|titlu=Noutăți}}{{products_by_template:sablon-demo-produs|limit=4}}{{products_by_template:sablon-demo-produs|limit=3|design=carusel}}');
$r = $cerere('GET', '/proba-designuri');
$verifica('fără design: grila de azi a lui products_by_template (4 pe rând), cu titlul', substr_count($r['corp'], '<section class="bv-tpl-products">') === 2
    && str_contains($r['corp'], 'bv-tpl-products__title">Noutăți</h2>'));
$verifica('products_by_template cu design=carusel: caruselul, cu produsele șablonului', $sectiuni($r['corp']) === ['carusel']
    && count($idDinCarduri($bucata($r['corp'], 'carusel'))) === 3);
$iduriNoi = array_map('intval', $db->query('SELECT id FROM products WHERE deleted_at IS NULL AND is_active = 1 AND hidden_in_catalog = 0 ORDER BY id DESC LIMIT 4')->fetchAll(PDO::FETCH_COLUMN));
$primaGrila = substr($r['corp'], (int) strpos($r['corp'], '<section class="bv-tpl-products">'));
$primaGrila = substr($primaGrila, 0, (int) strpos($primaGrila, '</section>'));
$verifica('sursa noi: cele mai noi 4 produse active, în ordinea id-ului', $idDinCarduri($primaGrila) === $iduriNoi, json_encode([$idDinCarduri($primaGrila), $iduriNoi]));

// products_by_template cu filtre=da: bara „Conține produsul” (din produsele pachetelor) și „Ordonează”, datele în ordinea cardurilor.
$pagina('{{products_by_template:sablon-demo-produs|filtre=da}}{{products_by_template:sablon-demo-produs|limit=2}}');
$r = $cerere('GET', '/proba-designuri');
$numeProdus = static fn (int $i): string => (string) $unu('SELECT name FROM products WHERE id = :i', ['i' => $i]);
$asteptateOptiuni = [];
foreach ([$pMenta, $pMusetel, $pSencha, $pMiereS, $pMiereT, $pTei] as $i) {
    $asteptateOptiuni[$numeProdus($i)] = $i;
}
uksort($asteptateOptiuni, static fn (string $a, string $b): int => strcoll(mb_strtolower($a), mb_strtolower($b)));
preg_match_all('#data-tpl-produs="(\d+)">([^<]*) <span>\((\d+)\)</span></button>#', $r['corp'], $opt, PREG_SET_ORDER);
$optiuniVazute = [];
foreach ($opt as $o) {
    $optiuniVazute[html_entity_decode($o[2], ENT_QUOTES, 'UTF-8')] = (int) $o[1];
}
preg_match('#<script type="application/json" data-tpl-filtre-date>(.*?)</script>#s', $r['corp'], $jd);
$dateFiltre = json_decode($jd[1] ?? '', true);
$primaSectiune = substr($r['corp'], (int) strpos($r['corp'], '<section class="bv-tpl-products">'));
$primaSectiune = substr($primaSectiune, 0, (int) strpos($primaSectiune, '</section>'));
$randSet = null;
foreach ((array) ($dateFiltre['randuri'] ?? []) as $rand) {
    if ((int) $rand['id'] === $pSet) {
        $randSet = $rand;
    }
}
$verifica('filtre=da: bara (ascunsă până pornește scriptul), „Filtre” cu sertarul „Conține produsul” (produsele celor două pachete, după nume, câte 1), „Ordonează”',
    substr_count($r['corp'], 'data-tpl-filtre hidden') === 1 && $optiuniVazute === $asteptateOptiuni && count($opt) === 6
    && str_contains($r['corp'], 'data-tpl-ordine="pret-asc">Preț crescător</button>') && str_contains($r['corp'], 'data-tpl-filtre-deschide')
    && str_contains($r['corp'], 'data-tpl-produs="">Toate</button>'), json_encode([$optiuniVazute, $asteptateOptiuni], JSON_UNESCAPED_UNICODE));
$verifica('filtre=da: datele în ordinea cardurilor (id, prețul, baza; la set, produsele lui), a doua secțiune fără bară',
    is_array($dateFiltre) && array_map(static fn (array $x): int => (int) $x['id'], $dateFiltre['randuri']) === $idDinCarduri($primaSectiune)
    && $randSet !== null && $randSet['produse'] === [$pMenta, $pMusetel, $pSencha] && substr_count($r['corp'], '<script type="application/json" data-tpl-filtre-date>') === 1
    && substr_count($r['corp'], '<section class="bv-tpl-products">') === 2, json_encode([$randSet, [$pMenta, $pMusetel, $pSencha],
    array_map(static fn (array $x): int => (int) $x['id'], (array) ($dateFiltre['randuri'] ?? [])), $idDinCarduri($primaSectiune)]));

$iesireFiltre = shell_exec('env -u http_proxy -u https_proxy -u HTTP_PROXY -u HTTPS_PROXY NO_PROXY=* no_proxy=* CMS_DEV_URL='
    . escapeshellarg($baza . '/proba-designuri') . ' CMS_DEV_PRODUS=' . $pMiereS . ' CMS_DEV_ASTEPTAT=1 CMS_DEV_CAPTURI=' . escapeshellarg($dosarDev) . ' node '
    . escapeshellarg(__DIR__ . '/filtre-sectiune-browser.cjs') . ' 2>/dev/null');

$rezFiltre = json_decode((string) $iesireFiltre, true);
if (!is_array($rezFiltre) || $rezFiltre === []) {
    $verifica('bara de filtre în Chromium', false, 'scriptul nu a răspuns: ' . substr((string) $iesireFiltre, 0, 300));
} else {
    foreach ($rezFiltre as $rez) {
        $verifica('Chromium, filtre: ' . $rez['eticheta'], (bool) $rez['ok'], (string) $rez['detalii']);
    }
}

// Sursele.
$sold = $db->query("SELECT oi.product_id FROM order_items oi INNER JOIN orders o ON o.id = oi.order_id INNER JOIN products p ON p.id = oi.product_id
    WHERE o.status = 'completed' AND p.deleted_at IS NULL AND p.is_active = 1 AND p.hidden_in_catalog = 0 GROUP BY oi.product_id
    ORDER BY SUM(oi.quantity) DESC, oi.product_id DESC LIMIT 1")->fetchColumn();
$pagina('{{produse:populare|design=carduri-late|limit=3}}');
$popul = $idDinCarduri($bucata($html('/proba-designuri'), 'carduri-late'));
$verifica('sursa populare: întâi cel mai vândut în comenzile finalizate', $sold !== false && ($popul[0] ?? 0) === (int) $sold, json_encode([$popul, $sold]));
$pagina('{{produse:reduse|design=carduri-late|limit=48}}');
$reduse = $idDinCarduri($bucata($html('/proba-designuri'), 'carduri-late'));
$cuReducere = array_map('intval', $db->query('SELECT id FROM products WHERE deleted_at IS NULL AND is_active = 1 AND hidden_in_catalog = 0
    AND sale_price IS NOT NULL AND sale_price > 0 AND sale_price < price')->fetchAll(PDO::FETCH_COLUMN));
sort($cuReducere);
$reduseSort = $reduse;
sort($reduseSort);
$verifica('sursa reduse: exact produsele cu preț redus', $reduseSort === $cuReducere && $reduse !== [], json_encode([$reduse, $cuReducere]));
$pagina('{{produse:alese=' . $pZinc . ',999999,' . $pMenta . '|design=carduri-late}}{{produse:categorie=nu-exista}}{{produse:sablon=nu-exista}}{{produse:toate}}');
$r = $cerere('GET', '/proba-designuri');
$verifica('sursa alese: ordinea scrisă, id-ul inexistent sărit', $idDinCarduri($bucata($r['corp'], 'carduri-late')) === [$pZinc, $pMenta]);
$verifica('categorie sau șablon inexistent, sursă necunoscută: codul dispare', !str_contains($r['corp'], '{{produse') && count($sectiuni($r['corp'])) === 1);
$pagina('{{produse:alese=' . $pZinc . ',' . $pMenta . ',' . $pTei . '|design=carduri-late|ordine=pret-crescator|limit=2}}');
$verifica('ordine=pret-crescator: cele mai ieftine, înaintea limitei', $idDinCarduri($bucata($html('/proba-designuri'), 'carduri-late')) === [$pMenta, $pTei]);

// Escaparea.
$pagina('{{produse:noi|design=carusel|limit=2|titlu=<script>alert(1)</script>|subtitlu="><img src=x onerror=alert(2)>|link=javascript:alert(3)|text=x}}'
    . '{{produse:noi|design=<b>rău</b>|limit=2}}{{produse:noi|design=evidentiat|limit=2|link=/a" onmouseover="alert(4)}}');
$r = $cerere('GET', '/proba-designuri');
$verifica('escaparea: titlul și subtitlul ca text, linkul javascript: și cel cu ghilimele scoase', str_contains($r['corp'], '&lt;script&gt;alert(1)&lt;/script&gt;')
    && !str_contains($r['corp'], '<script>alert(1)') && !str_contains($r['corp'], '<img src=x') && !str_contains($r['corp'], 'javascript:alert(3)')
    && !str_contains($r['corp'], 'onmouseover="alert(4)'));
$verifica('un design în afara listei albe: grila de azi', $sectiuni($r['corp']) === ['carusel', 'evidentiat'] && str_contains($r['corp'], '<section class="bv-tpl-products">'));
// Fiecare parametru cu entități (editorul scrie &amp; și altele), cu ghilimele și etichete: text sau nimic, niciodată HTML.
$pagina('{{produse:noi|design=oferta|limit=2|titlu=&lt;b&gt;T&lt;/b&gt;|subtitlu=S&quot;&gt;&lt;i&gt;|link=/&#92;rau.ro|text=&lt;u&gt;x&lt;/u&gt;|pana=&quot;&gt;&lt;x|prag_stoc=5&quot;&gt;}}'
    . '{{produse:noi|design=carusel|limit=1|link=&#106;avascript:alert(5)|text=Vezi}}'
    . '{{produse:alese=' . $pSet . '&quot;&gt;&lt;b&gt;|design=comparatie|recomandat=' . $pSet . '&quot;&gt;&lt;i&gt;}}'
    . '{{produse:categorie=ceaiuri&quot;&gt;&lt;b&gt;|design=carusel}}{{produse:sablon=x&lt;y|design=carusel}}');
$r = $cerere('GET', '/proba-designuri');
$verifica('escaparea fiecărui parametru: titlu, subtitlu, text ca text; link „/\\…” și „&#106;avascript:” scoase; pana, prag_stoc și recomandat greșite '
    . 'ignorate; alese doar numerele; slug-urile cu caractere interzise = codul scos',
    str_contains($r['corp'], '&lt;b&gt;T&lt;/b&gt;') && str_contains($r['corp'], 'S&quot;&gt;&lt;i&gt;') && !str_contains($r['corp'], '<b>T')
    && !str_contains($r['corp'], 'rau.ro') && !str_contains($r['corp'], 'avascript:') && !str_contains($r['corp'], 'class="pd-banner"')
    && !str_contains($r['corp'], 'data-pd-pana="') && !preg_match('#<(b|i|u|x)>#', $bucata($r['corp'], 'oferta') . $bucata($r['corp'], 'comparatie'))
    && $sectiuni($r['corp']) === ['oferta', 'carusel', 'comparatie'] && !str_contains($bucata($r['corp'], 'comparatie'), '>Recomandat</span>')
    && !str_contains($r['corp'], '{{produse'), json_encode($sectiuni($r['corp'])));

// Oferta: stocul din ERP (cache-ul ErpStock, fără cerere spre ERP), pragul, termenul.
$setare('erp_enabled', '1');
$setare('erp_stock_enabled', '1');
$setare('erp_url', 'http://127.0.0.1:9');
$sku = static fn (int $idP): string => strtoupper($unu('SELECT sku FROM products WHERE id = :id', ['id' => $idP]));
@mkdir(dirname($cacheErp), 0775, true);
file_put_contents($cacheErp, (string) json_encode([$sku($pSencha) => 7, $sku($pMagneziu) => 40, $sku($pD3) => 0]));
touch($cacheErp);
$viitor = (new DateTimeImmutable('+3 days', new DateTimeZone('Europe/Bucharest')))->format('Y-m-d H:i');
$pagina('{{produse:alese=' . $pSencha . ',' . $pMagneziu . ',' . $pD3 . ',' . $pMenta . '|design=oferta|titlu=Oferte|pana=' . $viitor . '}}');
$of = $bucata($html('/proba-designuri'), 'oferta');
$carduriOferta = preg_split('#<article class="pd-of">#', $of);
array_shift($carduriOferta);
$verifica('oferta: „Mai sunt 7 bucăți” doar la stocul din ERP sub prag (nu la 40, nu la 0, nu la stocul scris pe site)', count($carduriOferta) === 4
    && str_contains($carduriOferta[0], 'Mai sunt 7 bucăți') && !str_contains($carduriOferta[1], 'pd-stoc') && !str_contains($carduriOferta[2], 'pd-stoc')
    && !str_contains($carduriOferta[3], 'pd-stoc'), mb_substr($of, 0, 600));
$verifica('oferta: produsul cu stocul 0 din ERP e „Stoc epuizat”, fără formularul coșului', str_contains($carduriOferta[2] ?? '', 'Stoc epuizat')
    && !str_contains($carduriOferta[2] ?? '', '/cos/adauga/'));
$asteptat = D::pana($viitor) * 1000;
$verifica('oferta: termenul viitor scris de server (momentul în ms) și „Se termină în …”', str_contains($of, 'data-pd-pana="' . $asteptat . '"')
    && preg_match('#Se termină în <span data-pd-pana-text>2 zile 23 h \d+ min</span>|Se termină în <span data-pd-pana-text>3 zile 0 h 0 min</span>#u', $of) === 1);
$pagina('{{produse:alese=' . $pSencha . '|design=oferta|prag_stoc=5|pana=2020-01-01 10:00}}{{produse:alese=' . $pSencha . '|design=oferta|prag_stoc=5|pana=31.12.2026}}');
$r = $cerere('GET', '/proba-designuri');
$verifica('oferta: prag_stoc=5 ascunde 7 bucăți; termenul trecut sau greșit nu se arată', !str_contains($r['corp'], 'class="pd-stoc__text"')
    && !str_contains($r['corp'], 'data-pd-pana="') && count($sectiuni($r['corp'])) === 2);
$verifica('oferta fără titlu, cu termenul trecut: fără capul gol al secțiunii', !str_contains($r['corp'], 'class="pd-cap"'));
// Două secțiuni scrise la fel în aceeași pagină: id-uri diferite, iar butoanele fiecărui carusel arată spre pista lui.
$pagina('{{produse:noi|design=carusel|limit=6|titlu=La fel}}<p>între</p>{{produse:noi|design=carusel|limit=6|titlu=La fel}}');
$r = $cerere('GET', '/proba-designuri');
preg_match_all('#<section class="pd pd--carusel" id="([^"]+)"#', $r['corp'], $mId);
preg_match_all('#aria-controls="(pd-[^"]+)"#', $r['corp'], $mCtrl);
preg_match_all('#class="pd-carusel" id="([^"]+)"#', $r['corp'], $mPista);
$verifica('două secțiuni la fel: id-uri unice (a doua cu „-2”), aria-controls spre pista fiecăreia', count($mId[1]) === 2
    && $mId[1][1] === $mId[1][0] . '-2' && $mPista[1] === [$mId[1][0] . '-pista', $mId[1][1] . '-pista']
    && $mCtrl[1] === [$mPista[1][0], $mPista[1][0], $mPista[1][1], $mPista[1][1]], json_encode([$mId[1], $mCtrl[1]]));
$setare('erp_enabled', '0');
$setare('erp_stock_enabled', '0');
\App\Support\ErpStock::flush();
// Pachetul cu „Stoc din produsele componente” are stocul cunoscut (socotit): bara apare și fără ERP.
$db->exec('UPDATE products SET stock = 4 WHERE id = ' . $pMiereS);
$db->exec('UPDATE products SET bundle_stock_from_components = 1 WHERE id = ' . $pCos);
$pagina('{{produse:alese=' . $pCos . '|design=oferta}}');
$verifica('oferta: pachetul cu stocul socotit din produse (2 × miere cu stocul 4) arată „Mai sunt 2 bucăți”',
    str_contains($html('/proba-designuri'), 'Mai sunt 2 bucăți'));
$db->exec('UPDATE products SET bundle_stock_from_components = 0 WHERE id = ' . $pCos);

// Comparația și pachetele.
$pagina('{{produse:alese=' . $pSet . ',' . $pCos . ',' . $pSencha . '|design=comparatie|recomandat=' . $pCos . '}}{{produse:alese=' . $pMenta . ',' . $pTei . '|design=comparatie}}');
$r = $cerere('GET', '/proba-designuri');
[$comp1, $comp2] = array_pad(array_slice(explode('<section class="pd pd--comparatie"', $r['corp']), 1), 2, '');
$verifica('comparatie: coloana recomandată (eticheta o dată, celulele ei evidențiate pe fiecare rând), butonul ei plin', substr_count($comp1, '>Recomandat</span>') === 1
    && substr_count($comp1, ' class="is-rec"') >= 6 && substr_count($comp1, 'class="pd-btn pd-btn--contur"') === 2);
$verifica('comparatie: rândul „Produse în pachet” cu 3 și 3, „—” la produsul simplu', str_contains($comp1, 'Produse în pachet')
    && preg_match_all('#<td[^>]*>3</td>#', $comp1) === 2 && str_contains($comp1, '>—</td>'));
$verifica('comparatie fără pachete și fără recomandat: fără rândul pachetelor și fără evidențiere', !str_contains($comp2, 'Produse în pachet')
    && !str_contains($comp2, 'is-rec') && str_contains($comp2, 'overflow-x') === false && str_contains($comp2, 'class="pd-comp"'));
$pagina('{{produse:alese=' . $pSet . ',' . $pCos . ',' . $pMenta . '|design=pachet}}');
$pa = $bucata($html('/proba-designuri'), 'pachet');
$sumaCos = round(2 * (float) $unu('SELECT price FROM products WHERE id = ' . $pMiereS) + 2 * (float) $unu('SELECT price FROM products WHERE id = ' . $pMiereT)
    + (float) $unu('SELECT price FROM products WHERE id = ' . $pTei), 2);
$pretCos = (float) $unu('SELECT COALESCE(NULLIF(sale_price, 0), price) FROM products WHERE id = ' . $pCos);
$verifica('pachet: două pachete cu produsele lor și „+” între ele, „Adaugă pachetul”', substr_count($pa, '<article class="pd-pachet">') === 2
    && substr_count($pa, 'pd-pachet__plus') === 4 && substr_count($pa, '>Adaugă pachetul</button>') === 2);
$verifica('pachet: prețul redus al pachetului arată reducerea lui; altfel economia față de suma produselor (sau nimic dacă suma e mai mică)',
    str_contains($pa, 'Economisești') && str_contains($pa, '3 produse: 1 × ') && str_contains($pa, '2 × '), 'suma ' . $sumaCos . ' preț ' . $pretCos);
$verifica('pachet: produsul care nu e pachet are cardul obișnuit', substr_count($pa, 'class="bv-popular-card ') === 1);
// Produsele pachetelor unei secțiuni se citesc dintr-o singură interogare (nu una pe pachet): aceleași rânduri ca pagina pachetului.
$brutePachete = [];
foreach ([$pSet, $pCos] as $idPachet) {
    $brutePachete[$idPachet] = $unu('SELECT bundle_items_json FROM products WHERE id = ' . $idPachet);
}
$selecturi = static fn (): int => (int) $db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1];
$inainte = $selecturi();
$impreuna = \App\Support\PacheteProduse::pentruPagini($db, $brutePachete + [999999 => '[]', 999998 => 'nu e json']);
$cateSelecturi = $selecturi() - $inainte;
$verifica('pachetele unei secțiuni: produsele lor dintr-o singură interogare, la fel ca pe pagina fiecărui pachet (și cele goale, goale)',
    $cateSelecturi === 1 && $impreuna[$pSet] === \App\Support\PacheteProduse::pentruPagina($db, $brutePachete[$pSet])
    && $impreuna[$pCos] === \App\Support\PacheteProduse::pentruPagina($db, $brutePachete[$pCos]) && count($impreuna[$pCos]) === 3
    && $impreuna[999999] === [] && $impreuna[999998] === [], json_encode(['selecturi' => $cateSelecturi, 'chei' => array_keys($impreuna)]));
$licenta('toate', 'pachete_produse=oprit');
$pa = $bucata($html('/proba-designuri'), 'pachet');
$verifica('pachet cu pluginul pachete_produse oprit: toate cardurile obișnuite', substr_count($pa, 'class="bv-popular-card ') === 3 && !str_contains($pa, 'pd-pachet__comp'));
$licenta('toate', 'magazin=oprit');
$pagina('{{produse:reduse|design=oferta|limit=3}}{{produse:alese=' . $pSet . ',' . $pCos . '|design=comparatie}}{{produse:noi|design=evidentiat}}');
$r = $cerere('GET', '/proba-designuri');
$verifica('magazinul oprit: fără prețuri, reduceri și coș în designuri', count($sectiuni($r['corp'])) === 3 && !str_contains($r['corp'], 'class="pd-pret"')
    && !str_contains($r['corp'], '/cos/adauga/') && !str_contains($r['corp'], 'class="pd-bula') && !str_contains($r['corp'], 'Economisești'));
$licenta('toate', 'catalog=oprit', 'magazin=oprit');
$pagina('<h2>Din magazin</h2>{{produse:noi|design=carusel}}<p>rămâne</p>');
$r = $cerere('GET', '/proba-designuri');
$verifica('catalogul oprit: codul și titlul lui scoase din pagină, restul rămâne', !str_contains($r['corp'], '{{produse') && !str_contains($r['corp'], 'Din magazin')
    && str_contains($r['corp'], '<p>rămâne</p>') && $sectiuni($r['corp']) === []);
$licenta('toate');
$licentaSchimbata = false;
// Prima pagină: codul merge și acolo.
$htmlAcasa = $unu("SELECT html_content FROM pages WHERE slug = '' AND deleted_at IS NULL LIMIT 1");
$db->prepare("UPDATE pages SET html_content = :h WHERE slug = '' AND deleted_at IS NULL")->execute(['h' => $htmlAcasa . '{{produse:noi|design=carusel|limit=4}}']);
ResponseCache::purgePageCache();
$verifica('prima pagină: {{produse:…}} randat', $sectiuni($html('/')) === ['carusel']);
$db->prepare("UPDATE pages SET html_content = :h WHERE slug = '' AND deleted_at IS NULL")->execute(['h' => $htmlAcasa]);
ResponseCache::purgePageCache();

// ── C. Catalogul cu design ──────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== C. {{shop_catalog|design=…}}');
$htmlMagazin = $unu("SELECT html_content FROM pages WHERE slug = 'magazin'");
$magazin = static function (string $cod) use ($db, $htmlMagazin): void {
    $db->prepare("UPDATE pages SET html_content = :h WHERE slug = 'magazin'")->execute(['h' => str_replace('{{shop_catalog}}', $cod, $htmlMagazin)]);
    ResponseCache::purgePageCache();
};
$hrefuri = static function (string $corp, string $tipar): array {
    preg_match_all($tipar, $corp, $m);
    $l = array_values(array_unique(array_map(static fn (string $h): string => html_entity_decode($h, ENT_QUOTES), $m[1])));
    sort($l);
    return $l;
};
$sortari = static fn (string $corp): array => $hrefuri($corp, '#class="shop-catalog-v2__sort-option[^"]*" href="([^"]+)"#');
// Produsele din listă (grila sau vitrina), fără bannerul și plăcile de deasupra.
$dinLista = static function (string $corp) use ($idDinCarduri): array {
    $start = strpos($corp, 'class="scd-lista"');
    $start = $start !== false ? $start : (int) strpos($corp, 'data-shop-catalog-token="1"');
    $final = strpos($corp, '</section>', $start);
    return $idDinCarduri(substr($corp, $start, $final === false ? null : $final - $start));
};
$catalogulDeAzi = [];
foreach (['/magazin', '/categorie/ceaiuri', '/magazin?sort=price_asc', '/marca/livada-demo'] as $cale) {
    $catalogulDeAzi[$cale] = $html($cale);
}
$filtreAzi = $hrefuri($catalogulDeAzi['/magazin'], '#data-filter-url="([^"]+)"#');
$produseAzi = $dinLista($catalogulDeAzi['/magazin']);
$magazin('{{shop_catalog|design=nu-exista}}');
$verifica('design necunoscut: /magazin, categoria, sortarea și marca octet cu octet ca azi', $html('/magazin') === $catalogulDeAzi['/magazin']
    && $html('/categorie/ceaiuri') === $catalogulDeAzi['/categorie/ceaiuri'] && $html('/magazin?sort=price_asc') === $catalogulDeAzi['/magazin?sort=price_asc']
    && $html('/marca/livada-demo') === $catalogulDeAzi['/marca/livada-demo']);
foreach (D::DESIGNURI_MAGAZIN as $design) {
    $magazin('{{shop_catalog|design=' . $design . '}}');
    $corp = $html('/magazin');
    $filtre = $hrefuri($corp, '#<li><a href="([^"]+)"#');
    $verifica('design ' . $design . ': randat, aceleași produse și în aceeași ordine ca azi, aceleași adrese ale sortării și ale categoriilor',
        str_contains($corp, 'class="shop-catalog-v2 scd scd--' . $design . '"') && $dinLista($corp) === $produseAzi
        && $sortari($corp) === $sortari($catalogulDeAzi['/magazin'])
        && ($design === 'ghid' || $filtre === $filtreAzi) && !str_contains($corp, '{{shop_catalog'),
        json_encode([$filtre, $filtreAzi]));
    $cat = $html('/categorie/ceaiuri');
    $verifica('design ' . $design . ': filtrul categoriei și sortarea pe pagina ei, ca azi', $dinLista($cat) === $dinLista($catalogulDeAzi['/categorie/ceaiuri'])
        && $sortari($cat) === $sortari($catalogulDeAzi['/categorie/ceaiuri']));
    $verifica('design ' . $design . ': sortarea după preț, ca azi', $dinLista($html('/magazin?sort=price_asc')) === $dinLista($catalogulDeAzi['/magazin?sort=price_asc']));
}
$magazin('{{shop_catalog|design=coloana}}');
$corp = $html('/magazin');
$verifica('coloana: filtrele în coloană, butonul „Filtre” pentru telefon, numărătoarea', str_contains($corp, 'class="scd-filtre"') && str_contains($corp, 'data-scd-filtre-deschide')
    && preg_match('#data-scd-numar>(\d+) de produse<#', $corp, $nr) === 1 && (int) $nr[1] === count($produseAzi));
$magazin('{{shop_catalog|design=banner-categorie|titlu=Magazinul <i>nostru</i>|subtitlu=Tot ce avem}}');
$corp = $html('/magazin');
$cat = $html('/categorie/ceaiuri');
$verifica('banner-categorie fără categorie: titlu= și subtitlu= (escapate)', str_contains($corp, 'scd-banner__titlu">Magazinul &lt;i&gt;nostru&lt;/i&gt;</h2>')
    && str_contains($corp, 'Tot ce avem'));
$verifica('banner-categorie pe categorie: numele, descrierea din SEO-ul ei, produsul recomandat', str_contains($cat, 'scd-banner__titlu">Ceaiuri</h2>')
    && str_contains($cat, 'Ceaiuri din plante alese, pentru seri liniștite.') && str_contains($cat, '>Vezi recomandarea'));
$magazin('{{shop_catalog|design=ghid|intrebare=Ce te supără?|categorii=miere:Pentru gât,ceaiuri:Somn liniștit,nu-exista}}');
$corp = $html('/magazin');
preg_match_all('#class="scd-placa[^"]*" href="([^"]+)"[^>]*>([^<]+)<#u', $corp, $pl);
$verifica('ghid: întrebarea, căutarea, plăcile alese în ordine (cea inexistentă sărită), spre pagina categoriei', str_contains($corp, '>Ce te supără?</h2>')
    && str_contains($corp, 'data-scd-cauta') && $pl[2] === ['Pentru gât', 'Somn liniștit'] && $pl[1] === ['/categorie/miere', '/categorie/ceaiuri'], json_encode($pl));
$magazin('{{shop_catalog|design=ghid}}');
preg_match_all('#class="scd-placa#', $html('/magazin'), $pl);
$verifica('ghid fără categorii=: plăcile categoriilor cu produse (cel mult 8)', count($pl[0]) >= 3 && count($pl[0]) <= 8);
$magazin('{{shop_catalog|design=mixt}}');
$corp = $html('/magazin');
$verifica('mixt fără cutii: grila fără nicio cutie; filtrele sub butonul „Filtre” (sertarul cu categoriile)', !str_contains($corp, 'data-scd-promo')
    && str_contains($corp, 'data-scd-filtre-deschide') && str_contains($corp, 'class="scd-filtre"'));
$setare(D::CHEIE_CUTII, (string) json_encode([['text' => 'Pachete de iarnă', 'subtext' => 'până la -25%', 'link' => '/categorie/cadouri', 'pozitie' => 2, 'latime' => 2],
    ['text' => 'Transport gratuit', 'culoare' => '#d93a3a', 'pozitie' => 5], ['text' => 'Prea departe', 'pozitie' => 400]]));
ResponseCache::purgePageCache();
$corp = $html('/magazin');
$grila = substr($corp, (int) strpos($corp, 'data-scd-grila'));
$p1 = strpos($grila, 'data-scd-promo>');
$verifica('mixt: cutiile după produsul 2 și 5, cea peste listă lipsă, linkul și culoarea ei', substr_count($corp, 'data-scd-promo>') === 2
    && substr_count(substr($grila, 0, (int) $p1), 'class="bv-popular-card ') === 2 && str_contains($corp, 'href="/categorie/cadouri" data-scd-promo>')
    && str_contains($corp, 'style="--scd-promo:#d93a3a" data-scd-promo>') && !str_contains($corp, 'Prea departe'));
$magazin('{{shop_catalog}}');
$verifica('înapoi la {{shop_catalog}}: /magazin octet cu octet ca azi', $html('/magazin') === $catalogulDeAzi['/magazin']);
$setare(D::CHEIE_CUTII, '');

// ── D. Adminul ───────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== D. Adminul: lista codurilor și cutiile de promoție');
@unlink($jarAdmin);
$cerere('POST', '/admin/login', $jarAdmin, ['email' => $adminEmail, 'password' => $parolaAdmin]);
$idPagina = (int) $unu("SELECT id FROM pages WHERE slug = 'proba-designuri'");
$coduri = static function (string $corp): array {
    preg_match_all('#<code class="adm-coduri__sir">([^<]+)</code>#', $corp, $m);
    return array_map(static fn (string $c): string => html_entity_decode($c, ENT_QUOTES), $m[1]);
};
$ed = $cerere('GET', '/admin/pages/' . $idPagina . '/edit', $jarAdmin)['corp'];
$deDinainte = ['{{mannequin_section}}', '{{shop_catalog}}', '{{products_by_template:slug-template}}', '{{produse_serviciu}}', '{{blog_posts}}', '{{cart_form}}',
    '{{checkout_form}}', '{{checkout_success_order_info}}', '{{account_section}}', '{{auth_google_button}}', '{{product_review_form}}', '{{gdpr_agreements_form}}',
    '{{next_event_image}}', '{{next_event_url}}', '{{next_event_title}}', '{{next_event_excerpt}}', '{{next_event_period}}', '{{next_event_video}}',
    '{{category_posts:slug-categorie}}', '{{category_grid:slug-categorie}}', '{{category_events:slug-categorie}}', '{{category_event_rows:slug-categorie}}',
    '{{category_grid_paged:slug1,slug2,...}}'];
$verifica('editorul paginilor: fiecare cod de dinainte, plus {{produse:SURSA}}, pe grupuri, cu căutare și constructorul',
    array_diff($deDinainte, $coduri($ed)) === [] && in_array('{{produse:SURSA}}', $coduri($ed), true) && str_contains($ed, 'data-adm-coduri-cauta')
    && str_contains($ed, 'data-adm-constructor') && str_contains($ed, '>Coș și comandă</h4>') && str_contains($ed, '>Evenimente</h4>')
    && substr_count($ed, 'data-adm-insereaza') >= count($deDinainte), json_encode(array_values(array_diff($deDinainte, $coduri($ed)))));
$verifica('editorul paginilor: constructorul are șabloanele și categoriile', str_contains($ed, '<option value="sablon-demo-produs">') && str_contains($ed, '<option value="ceaiuri">Ceaiuri</option>'));
$idSablonProdus = (int) $unu('SELECT id FROM product_templates ORDER BY id LIMIT 1');
$rsp = $cerere('GET', '/admin/products/templates/' . $idSablonProdus . '/builder', $jarAdmin);
$sp = $rsp['corp'];
$deDinainteProdus = ['{{product_name}}', '{{product_price_display}}', '{{product_tabs_section}}', '{{product_add_to_cart_button}}', '{{product_produse_similare}}',
    '{{product_bundles_section}}', '{{product_bundle_1_price}}', '{{product_reviews_section}}', '{{product_icon_user}}', '{{product_quote_button}}'];
$verifica('șablonul de produs: codurile de dinainte (generale, pachete, recenzii, iconițe, cererea de ofertă) și sloturile pachetului',
    array_diff($deDinainteProdus, $coduri($sp)) === [] && in_array('{{bundle_item_1_name}}', $coduri($sp), true) && in_array('{{product_stock}}', $coduri($sp), true)
    && !str_contains($sp, 'class="adm-coduri__constructor"') && count($coduri($sp)) === count(array_unique($coduri($sp))),
    $rsp['cod'] . ' ' . $idSablonProdus . ' ' . json_encode(array_values(array_diff($deDinainteProdus, $coduri($sp)))) . mb_substr(strip_tags($sp), 0, 300));
$idSablonBlog = (int) $unu('SELECT id FROM blog_templates ORDER BY id LIMIT 1');
if ($idSablonBlog > 0) {
    $sb = $cerere('GET', '/admin/blog/templates/' . $idSablonBlog . '/builder', $jarAdmin)['corp'];
    $verifica('șablonul de blog: 31 de coduri pe grupuri (articol, autor, date, evenimente)', count($coduri($sb)) === 31 && str_contains($sb, '>Autor</h4>')
        && in_array('{{blog_event_ticket_url}}', $coduri($sb), true), (string) count($coduri($sb)));
}
$an = $cerere('GET', '/admin/design?section=header', $jarAdmin)['corp'];
$sub = $cerere('GET', '/admin/design?section=footer', $jarAdmin)['corp'];
$verifica('antetul: {{menu}}, {{mobile_menu}}, {{an}}; subsolul: doar {{an}}', $coduri($an) === ['{{menu}}', '{{mobile_menu}}', '{{an}}'] && $coduri($sub) === ['{{an}}'],
    json_encode([$coduri($an), $coduri($sub)]));
$licenta('lista', 'catalog=pornit');
$ed = $cerere('GET', '/admin/pages/' . $idPagina . '/edit', $jarAdmin)['corp'];
$verifica('fără blog, magazin, evenimente: codurile lor lipsesc din listă, ale catalogului rămân', !in_array('{{blog_posts}}', $coduri($ed), true)
    && !in_array('{{cart_form}}', $coduri($ed), true) && !in_array('{{next_event_url}}', $coduri($ed), true) && in_array('{{shop_catalog}}', $coduri($ed), true)
    && in_array('{{produse:SURSA}}', $coduri($ed), true), json_encode($coduri($ed)));
$licenta('toate');
$licentaSchimbata = false;
$cerere('POST', '/admin/login', $jarAdmin, ['email' => $adminEmail, 'password' => $parolaAdmin]);
$pag = $cerere('GET', '/admin/products/cutii-promo', $jarAdmin);
$csrf = preg_match('/name="_csrf" value="([^"]+)"/', $pag['corp'], $m) === 1 ? $m[1] : '';
$verifica('cutiile de promoție: pagina, cu un rând gol pentru o cutie nouă', $pag['cod'] === 200 && str_contains($pag['corp'], 'Cutie nouă') && $csrf !== '');
$trimite = ['cutii' => [
    ['text' => 'Pachete <b>de iarnă</b>', 'subtext' => 'până la -25%', 'link' => 'javascript:alert(1)', 'culoare' => '#123456', 'pozitie' => '3', 'latime' => '2', 'activa' => '1'],
    ['text' => '', 'pozitie' => '1'],
    ['text' => 'Transport', 'link' => '/livrare', 'culoare_tema' => '1', 'culoare' => '#ffffff', 'pozitie' => '1', 'latime' => '1'],
]];
$r = $cerere('POST', '/admin/products/cutii-promo', $jarAdmin, $trimite);
$verifica('fără jeton: refuzat, nimic salvat', $r['cod'] === 302 && $unu('SELECT `value` FROM settings WHERE `key` = :k', ['k' => D::CHEIE_CUTII]) === '');
$r = $cerere('POST', '/admin/products/cutii-promo', $jarAdmin, $trimite + ['_csrf' => $csrf]);
$salvat = json_decode($unu('SELECT `value` FROM settings WHERE `key` = :k', ['k' => D::CHEIE_CUTII]), true);
$verifica('salvarea: două cutii în ordinea poziției, linkul javascript: scos, culoarea temei ca gol, cea fără text sărită, oprită dacă nu e bifată',
    is_array($salvat) && array_column($salvat, 'text') === ['Transport', 'Pachete <b>de iarnă</b>'] && $salvat[1]['link'] === '' && $salvat[0]['culoare'] === ''
    && $salvat[1]['culoare'] === '#123456' && $salvat[1]['latime'] === 2 && $salvat[0]['activa'] === false && $salvat[1]['activa'] === true, json_encode($salvat));
$pag = $cerere('GET', '/admin/products/cutii-promo', $jarAdmin)['corp'];
$verifica('pagina arată cutiile salvate, cu textul escapat', str_contains($pag, 'value="Pachete &lt;b&gt;de iarnă&lt;/b&gt;"') && str_contains($pag, 'Cutia 2'));
$verifica('jurnalul adminilor: salvarea cutiilor', (int) $unu("SELECT COUNT(*) FROM admin_activity_log WHERE action = 'cutii_promo_salvate'") >= 1);
$r = $cerere('POST', '/admin/products/cutii-promo', $jarAdmin, ['_csrf' => $csrf, 'cutii' => [['text' => 'Transport', 'sterge' => '1'], ['text' => 'X', 'sterge' => '1']]]);
$verifica('ștergerea tuturor: setarea goală', $unu('SELECT `value` FROM settings WHERE `key` = :k', ['k' => D::CHEIE_CUTII]) === '');
// Rolurile: administratorul de blog nu vede pagina și nici nu poate salva (chiar cu un jeton valid al sesiunii lui); cel de magazin da.
$parolaRol = 'Rol-test-' . bin2hex(random_bytes(4));
$db->prepare("UPDATE admins SET password_hash = :h WHERE email IN ('blog@exemplu.ro', 'magazin@exemplu.ro')")
    ->execute(['h' => password_hash($parolaRol, PASSWORD_BCRYPT)]);
$jarRol = $dosarDev . '/test-designuri-rol-' . getmypid() . '.txt';
@unlink($jarRol);
$cerere('POST', '/admin/login', $jarRol, ['email' => 'blog@exemplu.ro', 'password' => $parolaRol]);
$paginaBlog = $cerere('GET', '/admin/blog/posts', $jarRol);
$gBlog = $cerere('GET', '/admin/products/cutii-promo', $jarRol);
$pBlog = $cerere('POST', '/admin/products/cutii-promo', $jarRol, ['_csrf' => $csrf, 'cutii' => [['text' => 'De la blog', 'pozitie' => '1', 'activa' => '1']]]);
$verifica('rolul blog (logat: Blog se deschide): Cutii de promoție → 302 fără pagină, salvarea refuzată, nimic scris',
    $paginaBlog['cod'] === 200 && $gBlog['cod'] === 302 && !str_contains($gBlog['corp'], 'Cutie nouă') && $pBlog['cod'] === 302
    && $unu('SELECT `value` FROM settings WHERE `key` = :k', ['k' => D::CHEIE_CUTII]) === '', json_encode([$paginaBlog['cod'], $gBlog['cod'], $pBlog['cod']]));
@unlink($jarRol);
$cerere('POST', '/admin/login', $jarRol, ['email' => 'magazin@exemplu.ro', 'password' => $parolaRol]);
$verifica('rolul magazin: pagina Cutii de promoție se deschide', $cerere('GET', '/admin/products/cutii-promo', $jarRol)['cod'] === 200);
@unlink($jarRol);

// ── E. Chromium ──────────────────────────────────────────────────────────────────────────────────────────────────────
if ($faraBrowser) {
    $scrie('');
    $scrie('== E. Chromium: sărit (--fara-browser)');
} else {
    $scrie('');
    $scrie('== E. Chromium 1280 și 390 px');
    $pagina('<h1 style="width:min(1200px,92%);margin:20px auto">Designuri</h1>{{produse:noi|design=carusel|titlu=Recomandate pentru tine|limit=10}}'
        . '{{produse:reduse|design=evidentiat|titlu=Produsul lunii}}{{produse:categorie=ceaiuri|design=carduri-late|titlu=Ceaiuri pentru seară|limit=4|link=/categorie/ceaiuri|text=Vezi toate ceaiurile}}'
        . '{{produse:reduse|design=oferta|titlu=Oferte de iarnă|limit=4|pana=' . $viitor . '}}'
        . '{{produse:alese=' . $pSet . ',' . $pCos . ',' . $pSencha . '|design=comparatie|recomandat=' . $pCos . '|titlu=Alege pachetul potrivit}}'
        . '{{produse:alese=' . $pSet . ',' . $pCos . ',' . $pMenta . '|design=pachet|titlu=Pachete}}');
    $setare(D::CHEIE_CUTII, (string) json_encode([['text' => 'Pachete de iarnă', 'subtext' => 'până la -25%', 'link' => '/categorie/cadouri', 'pozitie' => 2, 'latime' => 2],
        ['text' => 'Transport gratuit peste 200 lei', 'culoare' => '#d93a3a', 'pozitie' => 5]]));
    $idPagina = (int) $unu("SELECT id FROM pages WHERE slug = 'proba-designuri'");
    // Stocul din ERP știut pentru „Mai sunt X bucăți” în captura ofertei.
    $setare('erp_enabled', '1');
    $setare('erp_stock_enabled', '1');
    $skuReduse = [];
    foreach ($db->query('SELECT sku FROM products WHERE sale_price IS NOT NULL AND sale_price > 0 AND sale_price < price AND sku IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) as $i => $s) {
        $skuReduse[strtoupper((string) $s)] = [7, 12, 3, 30, 9][$i % 5];
    }
    file_put_contents($cacheErp, (string) json_encode($skuReduse));
    touch($cacheErp);
    ResponseCache::purgePageCache();
    $dosarCapturi = (string) (getenv('CMS_DEV_CAPTURI_DESIGNURI') ?: $dosarDev . '/designuri');
    @mkdir($dosarCapturi, 0775, true);
    $env = ['CMS_DEV_URL=' . $baza, 'CMS_DEV_ADMIN_EMAIL=' . $adminEmail, 'CMS_DEV_PAROLA=' . $parolaAdmin, 'CMS_DEV_CAPTURI=' . $dosarCapturi,
        'CMS_DEV_PAGINA_ADMIN=' . $idPagina, 'CMS_DEV_DESIGNURI=' . implode(',', D::DESIGNURI_MAGAZIN), 'NO_PROXY=*', 'no_proxy=*'];
    $magazinCu = static function (string $design) use ($magazin): void {
        $magazin($design === '' ? '{{shop_catalog}}' : '{{shop_catalog|design=' . $design . ($design === 'ghid' ? '|categorii=ceaiuri:Somn liniștit,miere:Pentru gât,suplimente:Imunitate,cosmetice-naturale:Piele' : '') . '}}');
    };
    // Scriptul cere, pe rând, fiecare design al magazinului: îl pune aici, prin fișierul de comandă.
    $fisierComanda = $dosarDev . '/designuri-comanda-' . getmypid() . '.txt';
    $env[] = 'CMS_DEV_COMANDA=' . $fisierComanda;
    $proces = proc_open('env -u http_proxy -u https_proxy -u HTTP_PROXY -u HTTPS_PROXY ' . implode(' ', array_map('escapeshellarg', $env))
        . ' node ' . escapeshellarg(__DIR__ . '/designuri-browser.cjs'), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tevi);
    $iesire = '';
    if (is_resource($proces)) {
        stream_set_blocking($tevi[1], false);
        while (true) {
            $iesire .= (string) stream_get_contents($tevi[1]);
            clearstatcache();
            if (is_file($fisierComanda) && ($cmd = trim((string) file_get_contents($fisierComanda))) !== '' && str_starts_with($cmd, 'magazin:')) {
                $magazinCu(substr($cmd, 8));
                file_put_contents($fisierComanda, 'gata:' . substr($cmd, 8));
            }
            $stare = proc_get_status($proces);
            if (!$stare['running']) {
                $iesire .= (string) stream_get_contents($tevi[1]);
                break;
            }
            usleep(100000);
        }
        $erori = (string) stream_get_contents($tevi[2]);
        proc_close($proces);
    }
    @unlink($fisierComanda);
    $linii = array_values(array_filter(explode("\n", trim($iesire))));
    $rezultate = json_decode((string) end($linii), true);
    if (!is_array($rezultate) || $rezultate === []) {
        $verifica('Chromium a rulat', false, mb_substr($iesire . ' ' . ($erori ?? ''), -1500));
    } else {
        foreach ($rezultate as $rezultat) {
            $verifica((string) $rezultat['eticheta'], (bool) $rezultat['ok'], (string) $rezultat['detalii']);
        }
        $scrie('  INFO  capturile: ' . $dosarCapturi);
    }
    $magazin('{{shop_catalog}}');
}

// ── F. Curățenia ─────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== F. Curățenia');
$puneLaLoc();
$verifica('baza pusă la loc: CHECKSUM TABLE identic pe fiecare tabel', $sumeBaza() === $sumeInainte,
    implode(', ', array_keys(array_diff_assoc($sumeBaza(), $sumeInainte))));
clearstatcache();
$eroriNoi = is_file($fisierErori) ? (string) file_get_contents($fisierErori, false, null, $pozitieErori) : '';
$verifica('jurnalul PHP fără avertismente sau erori noi', !preg_match('/PHP (Warning|Fatal|Parse|Notice|Deprecated)/', $eroriNoi), mb_substr($eroriNoi, 0, 800));
$scrie('');
$scrie('Rezultat: ' . $trecute . ' trecute, ' . $esuate . ' eșuate. Raport: ' . $fisierRaport);
exit($esuate === 0 ? 0 : 1);
