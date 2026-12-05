<?php

declare(strict_types=1);

/**
 * Testele pachetelor de produse refăcute (pluginul `pachete_produse`, 2 dec 2026; docs/PLUGINURI.md, „Pachete de produse”), pe
 * serverul de dezvoltare, pe baza de test cu datele demo și pachete inventate:
 *
 *   tools/dev/php.sh tools/dev/test-pachete-admin.php
 *
 * A. Fără server: cantitatea numerică a unui produs din pachet („2 cutii” = 2, „1,5”, fără număr = 1).
 * B. Adminul (licența „toate”): Produse → „Pachete produse” în meniu; lista goală; „Pachet nou” (șablonul ales singur: cel cu
 *    sloturile pachetului, altfel cel implicit); pachetul salvat din formularul editorului, pe ruta produsului, înapoi în
 *    editor; lista (poza, numele, prețul și cel redus, stocul, câte produse, starea, SKU-ul), căutarea; pachetul scos din lista
 *    Produse (și din numărul ei), numărat separat pe Acasă; `/admin/products/{id}/edit` (pachetul → editorul lui, un produs →
 *    lista cu editorul deschis), „#editeaza-<id>” spre un pachet și căutarea din admin; editarea (conținutul, ordinea,
 *    cantitatea; câmpurile produsului pe care editorul nu le arată rămân exact cum erau); „Transformă în pachet” (un produs
 *    obișnuit devine pachet din editorul pachetelor); ștergerea (în „Coș produse”, ca un produs) și restaurarea; rolul magazin.
 * C. Pe site: „Ce conține pachetul” în aspectul implicit și cu un șablon fără sloturi (pozele, numele, cantitățile, linkurile;
 *    produsul inactiv fără link), nimic cu un șablon cu sloturi (sloturile ca înainte); {{product_bundles_section}} și sloturile
 *    {{product_bundle_N_*}} pe pagina unui produs din pachete (doar cele active și cu stoc, de la cel mai ieftin, cel mult 6, gol
 *    fără pachete); codul în lista constructorului de șabloane.
 * D. „Stoc din produsele componente” (bifa, oprită implicit): stocul pachetului = min(stocul fiecărui produs / cantitatea lui), din
 *    ERP când produsul e legat prin SKU (ERP-ul simulat prin memoria lui de stoc), altfel de pe site; indisponibil când un produs
 *    nu ajunge; pagina produsului (plafonul), „Adaugă în coș”, plafonul din coș, „Schimbă în pachet”, verificarea de la plasare;
 *    comanda fixează conținutul pe linie, iar payload-ul ERP are linia pachetului (`faraMiscareStoc`) și produsele lui sub ea
 *    (SKU-ul, cantitatea totală, prețul 0, `parinteLinie`); bifa oprită: stocul și payload-ul de dinainte.
 * E. Recenziile la pachete (bifa „Recenziile se pot da și la pachete”, App\Support\RecenziiPachete): implicit și bifată (1), paginile
 *    octet cu octet ca setarea lipsă; debifată (jetonul, Jurnal activitate): pachetele lipsesc din {{product_review_form}}, recenzia
 *    trimisă pentru un pachet refuzată (302, nimic salvat), a unui produs primită; pagina pachetului (implicit și cu șablon) fără
 *    recenzii, tab-uri, coduri și aggregateRating; cardurile pachetelor fără stele (magazinul, categoria, products_by_template,
 *    produsele similare, API-ul), ale produselor neschimbate; nota din Recenzii; bifată la loc = paginile de la început; fără
 *    pluginul recenzii doar o notă.
 * F. Pluginul oprit (`toate pachete_produse=oprit`): fără intrare în meniu, 403 pe paginile lui, pachetul înapoi în lista Produse
 *    (cu editorul lui de produs), `/admin/products/{id}/edit` spre listă, nicio secțiune pe site, codurile goale, bifa ignorată;
 *    bifa recenziilor debifată nu mai contează (recenziile, stelele și formularul pachetului ca la orice produs).
 * G. Curățenia: toată baza pusă la loc (CHECKSUM TABLE), licența „toate”, cache-ul paginilor și al stocului ERP, sesiunile.
 *
 * Raportul: $CMS_DEV_DIR/test-pachete-admin-raport.txt; cod de ieșire 0 doar dacă totul a trecut. Toate datele sunt inventate.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
require_once $radacina . '/bootstrap.php';
require_once __DIR__ . '/lib/salvari-admin.php';

use App\Support\Database;
use App\Support\ErpStock;
use App\Support\ErpSync;
use App\Support\PacheteProduse;
use App\Support\Paths;
use App\Support\ResponseCache;

$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$fisierRaport = $dosarDev . '/test-pachete-admin-raport.txt';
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
$scrie('Test pachetele de produse (admin, site, stocul din componente) ANDAXI-CMS — ' . date('Y-m-d H:i:s') . ', PHP ' . PHP_VERSION);

// ── A. Fără server ───────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== A. Regulile, fără server');
$cantitati = ['2' => 2.0, '2 cutii' => 2.0, '1,5' => 1.5, 'x3' => 3.0, '' => 1.0, 'o cutie' => 1.0, '0' => 1.0, ' 4 ' => 4.0];
$gresite = [];
foreach ($cantitati as $text => $asteptat) {
    if (PacheteProduse::cantitateNumerica((string) $text) !== $asteptat) {
        $gresite[] = json_encode((string) $text) . ' → ' . PacheteProduse::cantitateNumerica((string) $text);
    }
}
$verifica('cantitatea numerică a unui produs din pachet („2 cutii” = 2, „1,5” = 1.5, fără număr sau 0 = 1)', $gresite === [], implode('; ', $gresite));

// ── Serverul și baza ─────────────────────────────────────────────────────────────────────────────────────────────────
$port = (int) (getenv('CMS_DEV_PORT') ?: '8701');
$baza = 'http://127.0.0.1:' . $port;
$browser = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
$cerere = static function (string $metoda, string $cale, ?string $jar = null, array|string $date = [], array $antete = []) use ($baza, $browser): array {
    $primite = [];
    $c = curl_init($baza . $cale);
    curl_setopt_array($c, [
        CURLOPT_CUSTOMREQUEST => $metoda, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOPROXY => '*',
        CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => array_merge(['User-Agent: ' . $browser, 'Accept: text/html,application/xhtml+xml,*/*;q=0.8',
            'Origin: ' . $baza], $antete),
        CURLOPT_HEADERFUNCTION => static function ($c, string $linie) use (&$primite): int {
            if (str_contains($linie, ':')) {
                [$nume, $valoare] = explode(':', $linie, 2);
                $primite[strtolower(trim($nume))] = trim($valoare);
            }
            return strlen($linie);
        },
    ]);
    if ($metoda === 'POST') {
        curl_setopt($c, CURLOPT_POSTFIELDS, is_string($date) ? $date : http_build_query($date));
    }
    if ($jar !== null) {
        curl_setopt($c, CURLOPT_COOKIEFILE, $jar);
        curl_setopt($c, CURLOPT_COOKIEJAR, $jar);
    }
    $corp = (string) curl_exec($c);
    $cod = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    return ['cod' => $cod, 'antete' => $primite, 'corp' => $corp, 'location' => (string) ($primite['location'] ?? '')];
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
try {
    $db->query('SELECT bundle_stock_from_components FROM products LIMIT 1');
    $db->query('SELECT bundle_components_json FROM order_items LIMIT 1');
} catch (Throwable) {
    $scrie('EROARE: baza nu are migrarea pachete_produse/0088 (tools/dev/php.sh scripts/migreaza.php --aplica)');
    exit(1);
}
$unu = static function (string $sql, array $param = []) use ($db): string {
    $stmt = $db->prepare($sql);
    $stmt->execute($param);
    $valoare = $stmt->fetchColumn();
    return $valoare === false || $valoare === null ? '' : (string) $valoare;
};

// Instantaneul întregii baze: fiecare tabel, pus la loc la final și verificat cu CHECKSUM TABLE.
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
    foreach ($db->query('CHECKSUM TABLE ' . $lista)->fetchAll(PDO::FETCH_NUM) as $rand) {
        $sume[(string) $rand[0]] = (string) $rand[1];
    }
    return $sume;
};
$instantaneu = salvari_instantaneu($db, $tabeleBaza);
$sumeInainte = $sumeBaza();
$sesiuniInainte = glob(Paths::stocare('sessions') . '/sess_*') ?: [];
$parolaAdmin = trim((string) @file_get_contents($dosarDev . '/admin-parola.txt'));
$jarAdmin = $dosarDev . '/test-pachete-admin-' . getmypid() . '.txt';
$jarMagazin = $dosarDev . '/test-pachete-magazin-' . getmypid() . '.txt';
$jarClient = $dosarDev . '/test-pachete-client-' . getmypid() . '.txt';
$fisierStocErp = Paths::stocare('cache/erp-stock.json');
$stocErpInainte = is_file($fisierStocErp) ? (string) file_get_contents($fisierStocErp) : null;
$licentaSchimbata = false;

$puneLaLoc = static function () use (&$licentaSchimbata, $db, $tabeleBaza, $instantaneu, $radacina, $jarAdmin, $jarMagazin, $jarClient,
    $sesiuniInainte, $amPornitServerul, $fisierStocErp, $stocErpInainte): void {
    if ($licentaSchimbata) {
        exec(escapeshellarg($radacina . '/tools/dev/php.sh') . ' ' . escapeshellarg($radacina . '/tools/dev/licenta.php') . ' toate >/dev/null 2>&1');
        $licentaSchimbata = false;
    }
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
    salvari_pune_la_loc($db, $tabeleBaza, $instantaneu);
    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    ResponseCache::purgePageCache();
    if ($stocErpInainte === null) {
        @unlink($fisierStocErp);
    } else {
        @file_put_contents($fisierStocErp, $stocErpInainte);
    }
    foreach (array_diff(glob(Paths::stocare('sessions') . '/sess_*') ?: [], $sesiuniInainte) as $sesiune) {
        @unlink($sesiune);
    }
    foreach ([$jarAdmin, $jarMagazin, $jarClient] as $jar) {
        @unlink($jar);
    }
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
$flash = static function (string $html): string {
    return preg_match('#<div class="adm-mesaj [^"]*" id="ax-mesaj-(?:succes|eroare)"[^>]*>(.*?)</div>\s*</div>#s', $html, $m) === 1
        ? trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8')) : '';
};
/**
 * Ce trimite un browser din formularul cu id-ul dat: câmpurile cu nume (ascunse, text, numere), bifele bifate, opțiunea aleasă,
 * textul din textarea. Ca listă de perechi (numele se pot repeta: extra_category_ids[]).
 *
 * @return list<array{0: string, 1: string}>
 */
$formular = static function (string $html, string $idFormular): array {
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8">' . $html);
    $xp = new DOMXPath($dom);
    $perechi = [];
    $noduri = $xp->query('//*[@id="' . $idFormular . '"]//*[self::input or self::select or self::textarea][@name] | //*[@form="' . $idFormular . '"][@name]');
    foreach ($noduri ?: [] as $nod) {
        if (!$nod instanceof DOMElement || $nod->hasAttribute('disabled')) {
            continue;
        }
        $nume = $nod->getAttribute('name');
        if ($nod->tagName === 'input') {
            $tip = strtolower($nod->getAttribute('type') ?: 'text');
            if (in_array($tip, ['checkbox', 'radio'], true)) {
                if ($nod->hasAttribute('checked')) {
                    $perechi[] = [$nume, $nod->hasAttribute('value') ? $nod->getAttribute('value') : 'on'];
                }
                continue;
            }
            if (in_array($tip, ['submit', 'button', 'file'], true)) {
                continue;
            }
            $perechi[] = [$nume, $nod->getAttribute('value')];
        } elseif ($nod->tagName === 'select') {
            $ales = '';
            foreach ($nod->getElementsByTagName('option') as $i => $opt) {
                if ($i === 0 || $opt->hasAttribute('selected')) {
                    $ales = $opt->getAttribute('value');
                }
                if ($opt->hasAttribute('selected')) {
                    break;
                }
            }
            $perechi[] = [$nume, $ales];
        } else {
            $perechi[] = [$nume, $nod->textContent];
        }
    }
    return $perechi;
};
/** Perechile, cu unele câmpuri schimbate (null = scos). @param list<array{0:string,1:string}> $perechi */
$cuSchimbari = static function (array $perechi, array $schimbari): string {
    $iesire = [];
    $puse = [];
    foreach ($perechi as [$nume, $valoare]) {
        if (array_key_exists($nume, $schimbari)) {
            if ($schimbari[$nume] === null || isset($puse[$nume])) {
                continue;
            }
            $valoare = (string) $schimbari[$nume];
            $puse[$nume] = true;
        }
        $iesire[] = rawurlencode($nume) . '=' . rawurlencode($valoare);
    }
    foreach ($schimbari as $nume => $valoare) {
        if ($valoare !== null && !isset($puse[$nume]) && !in_array($nume, array_column($perechi, 0), true)) {
            $iesire[] = rawurlencode((string) $nume) . '=' . rawurlencode((string) $valoare);
        }
    }
    return implode('&', $iesire);
};
$produsRand = static function (int $id) use ($db): array {
    $stmt = $db->prepare('SELECT * FROM products WHERE id = :id');
    $stmt->execute(['id' => $id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
};
$pagina = static function (string $slug) use ($cerere): string {
    ResponseCache::purgePageCache();
    return $cerere('GET', '/produs/' . rawurlencode($slug))['corp'];
};

if (!$licenta('toate')) {
    $scrie('EROARE: licența „toate” nu s-a pus');
    exit(1);
}
$licentaSchimbata = false;

// Datele inventate: patru produse demo active, fără reducere, cu stoc (din care se fac pachetele); un al cincilea, inactiv.
$produse = array_map('intval', $db->query("SELECT id FROM products WHERE deleted_at IS NULL AND is_active = 1 AND out_of_stock = 0 AND stock >= 20
    AND COALESCE(bbd_enabled, 0) = 0 AND COALESCE(preorder_enabled, 0) = 0 AND slug <> '' AND (sale_price IS NULL OR sale_price <= 0)
    AND (sale_price_periods_json IS NULL OR sale_price_periods_json IN ('', '[]')) ORDER BY id LIMIT 4")->fetchAll(PDO::FETCH_COLUMN));
[$pA, $pB, $pC, $pD] = $produse;
$pInactiv = (int) $unu('SELECT id FROM products WHERE deleted_at IS NULL AND id NOT IN (' . implode(',', $produse) . ') AND slug <> "" ORDER BY id DESC LIMIT 1');
$db->prepare('UPDATE products SET is_active = 0 WHERE id = :id')->execute(['id' => $pInactiv]);
$db->prepare('UPDATE products SET stock = 30, sku = CONCAT("TPCH-", id) WHERE id IN (' . implode(',', $produse) . ')')->execute();
$numeDe = static fn (int $id): string => $unu('SELECT name FROM products WHERE id = :id', ['id' => $id]);
$slugDe = static fn (int $id): string => $unu('SELECT slug FROM products WHERE id = :id', ['id' => $id]);
$verifica('datele testului: patru produse active cu stoc, unul inactiv', count($produse) === 4 && $pInactiv > 0, implode(',', $produse));
$totalProduse = (int) $unu('SELECT COUNT(*) FROM products WHERE deleted_at IS NULL');

// ── B. Adminul ─────────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== B. Adminul: lista, „Pachet nou”, editorul, ștergerea, Produse');
$r = $cerere('POST', '/admin/login', $jarAdmin, ['email' => 'admin@exemplu.ro', 'password' => $parolaAdmin]);
$verifica('logarea administratorului general', $r['cod'] === 302, (string) $r['cod']);
$acasa = $cerere('GET', '/admin', $jarAdmin)['corp'];
$verifica('meniul: Produse → „Pachete produse” (/admin/products/pachete)', preg_match('#<a[^>]+href="/admin/products/pachete"[^>]*>.*?Pachete produse#s', $acasa) === 1);
$verifica('Acasă fără pachete: „N Produse” ca înainte (toate produsele), fără „Pachete”',
    str_contains($acasa, '<span class="adm-mono">' . $totalProduse . '</span> Produse') && !str_contains($acasa, 'href="/admin/products/pachete"><span class="adm-mono">'),
    preg_match('#<p class="adm-acasa__scurt">.*?</p>#s', $acasa, $m) === 1 ? $m[0] : substr($acasa, 0, 300));
$lista = $cerere('GET', '/admin/products/pachete', $jarAdmin);
$verifica('lista goală: „Nu ai încă niciun pachet.”, cu „+ Pachet nou”', $lista['cod'] === 200 && str_contains($lista['corp'], 'Nu ai încă niciun pachet.')
    && str_contains($lista['corp'], 'href="/admin/products/pachete/nou"'), (string) $lista['cod']);
$produseInainte = $cerere('GET', '/admin/products', $jarAdmin)['corp'];
$verifica('lista Produse fără pachete: toate produsele (' . $totalProduse . ')', str_contains($produseInainte, '>' . $totalProduse . ' produse</span>'));

// Șablonul ales singur: fără niciun șablon cu sloturi, cel implicit; cu unul, acela.
$nou = $cerere('GET', '/admin/products/pachete/nou', $jarAdmin)['corp'];
$campuri = $formular($nou, 'pachet-form');
$sablonAles = (string) ($campuri[array_search('product_template_id', array_column($campuri, 0), true)][1] ?? 'lipsă');
$verifica('„Pachet nou” fără șablon de pachet: șablonul implicit al produselor', $sablonAles === '', $sablonAles);
$db->prepare("INSERT INTO product_templates (name, slug, html_content, css_content, js_content, is_active) VALUES (:n, :s, :h, '', '', 1)")
    ->execute(['n' => 'Pachet test', 's' => 'sablon-pachet-test', 'h' => '<div id="test-sloturi">{{product_name}}|{{bundle_items_count}}|{{bundle_item_1_name}}|{{bundle_item_2_qty}}</div>']);
$idSablonSloturi = (int) $db->lastInsertId();
$db->prepare("INSERT INTO product_templates (name, slug, html_content, css_content, js_content, is_active) VALUES (:n, :s, :h, '', '', 1)")
    ->execute(['n' => 'Fără sloturi test', 's' => 'sablon-fara-sloturi-test', 'h' => '<div id="test-fara-sloturi"><h1>{{product_name}}</h1>{{product_price_display}}</div>']);
$idSablonFara = (int) $db->lastInsertId();
$nou = $cerere('GET', '/admin/products/pachete/nou', $jarAdmin)['corp'];
$campuri = $formular($nou, 'pachet-form');
$sablonAles = (string) ($campuri[array_search('product_template_id', array_column($campuri, 0), true)][1] ?? 'lipsă');
$verifica('„Pachet nou” cu un șablon care folosește sloturile: el, ales singur', $sablonAles === (string) $idSablonSloturi, $sablonAles);
$verifica('editorul: conținutul, bifa stocului (oprită), SKU-ul, prețul redus și perioadele, imaginile, SEO, independent de șablon',
    str_contains($nou, 'id="pachet-cauta"') && str_contains($nou, 'name="bundle_stock_from_components"') && !str_contains($nou, 'name="bundle_stock_from_components" value="1" checked')
    && str_contains($nou, 'name="sku"') && str_contains($nou, 'name="sale_price"') && str_contains($nou, 'id="pachet-perioade"')
    && str_contains($nou, 'data-pachet-poza="principala"') && str_contains($nou, 'name="seo_title"') && str_contains($nou, 'action="/admin/products"'));

// Salvarea, cu exact ce trimite editorul (conținutul îl pune scriptul în câmpul ascuns).
$continut = [['id' => $pA, 'qty' => '2', 'desc' => ''], ['id' => $pB, 'qty' => '1 cutie', 'desc' => 'Descriere proprie <b>demo</b>'],
    ['id' => $pInactiv, 'qty' => '1', 'desc' => '']];
$corp = $cuSchimbari($campuri, ['name' => 'Pachet test de seară', 'slug' => 'pachet-test-de-seara', 'price' => '60', 'sale_price' => '54.50',
    'sku' => 'TPCH-PACHET', 'stock' => '7', 'short_description' => 'Pachet inventat pentru test.', 'image_url' => '/uploads/demo/set-cadou-ceaiuri.png',
    'bundle_items_json' => json_encode($continut, JSON_UNESCAPED_UNICODE), 'product_template_id' => '']);
$r = $cerere('POST', '/admin/products', $jarAdmin, $corp);
$idPachet = (int) $unu("SELECT id FROM products WHERE slug = 'pachet-test-de-seara'");
$verifica('salvarea pe ruta produsului (POST /admin/products), înapoi în editorul pachetului', $r['cod'] === 302 && $idPachet > 0
    && $r['location'] === '/admin/products/pachete/' . $idPachet, $r['cod'] . ' ' . $r['location']);
$rand = $produsRand($idPachet);
$verifica('pachetul salvat ca un produs: prețul, prețul redus, SKU-ul, stocul, activ, conținutul în ordine, bifa oprită',
    (float) $rand['price'] === 60.0 && (float) $rand['sale_price'] === 54.5 && $rand['sku'] === 'TPCH-PACHET' && (int) $rand['stock'] === 7
    && (int) $rand['is_active'] === 1 && (int) $rand['bundle_stock_from_components'] === 0
    && array_column(PacheteProduse::normalizeaza($rand['bundle_items_json']), 'id') === [$pA, $pB, $pInactiv], json_encode($rand, JSON_UNESCAPED_UNICODE));
$editor = $cerere('GET', '/admin/products/pachete/' . $idPachet, $jarAdmin)['corp'];
$verifica('editorul pachetului: formularul spre /admin/products/{id}/update, conținutul în câmpul ascuns, mesajul salvării',
    str_contains($editor, 'action="/admin/products/' . $idPachet . '/update"') && str_contains($editor, 'id="p_bundle_items_json"')
    && str_contains(html_entity_decode($editor), '"id":' . $pB) && $flash($editor) === 'Produsul a fost adăugat.', $flash($editor));
$lista = $cerere('GET', '/admin/products/pachete', $jarAdmin)['corp'];
$randLista = preg_match('#<tr[^>]*data-pachet-id="' . $idPachet . '".*?</tr>#s', $lista, $m) === 1 ? $m[0] : '';
$verifica('lista: poza, numele (spre editor), prețul redus și cel tăiat, stocul, 3 produse, „Activ”, SKU-ul, Editează și Șterge',
    str_contains($randLista, 'src="/uploads/demo/set-cadou-ceaiuri.png"') && str_contains($randLista, 'Pachet test de seară')
    && str_contains($randLista, '54,50 lei') && str_contains($randLista, '<s>60,00 lei</s>') && str_contains($randLista, '>7</span>')
    && preg_match('#<span class="adm-mono">3</span>#', $randLista) === 1 && str_contains($randLista, 'Activ') && str_contains($randLista, 'TPCH-PACHET')
    && str_contains($randLista, 'action="/admin/products/' . $idPachet . '/delete"') && str_contains($randLista, 'name="pachet_editor" value="1"'), $randLista);
$verifica('căutarea după nume („seara”, fără diacritice) și după SKU; un cuvânt străin: niciun rând',
    str_contains($cerere('GET', '/admin/products/pachete?q=seara', $jarAdmin)['corp'], 'data-pachet-id="' . $idPachet . '"')
    && str_contains($cerere('GET', '/admin/products/pachete?q=tpch-pachet', $jarAdmin)['corp'], 'data-pachet-id="' . $idPachet . '"')
    && str_contains($cerere('GET', '/admin/products/pachete?q=inexistent', $jarAdmin)['corp'], 'Niciun pachet nu se potrivește'));
$produseDupa = $cerere('GET', '/admin/products', $jarAdmin)['corp'];
// Un produs în plus în bază (pachetul), același număr în lista Produse.
$verifica('lista Produse fără pachet: același număr (pachetul nu se numără), rândul lipsește; „Transformă în pachet” în editorul produsului',
    str_contains($produseDupa, '>' . $totalProduse . ' produse</span>') && !str_contains($produseDupa, 'action="/admin/products/' . $idPachet . '/delete"')
    && str_contains($produseDupa, 'id="pachet-legatura-link"') && str_contains($produseDupa, '"pachete":[' . $idPachet . ']'),
    (preg_match('#product-search-count">[^<]*#', $produseDupa, $m) === 1 ? $m[0] : '?') . ' | '
    . (preg_match('#id="pachete-editor-date">[^<]*#', $produseDupa, $m) === 1 ? $m[0] : 'fără date'));
$acasa = $cerere('GET', '/admin', $jarAdmin)['corp'];
$verifica('Acasă: „N Produse” (fără pachet, ca lista) și „1 Pachet”, fiecare spre lista lui',
    str_contains($acasa, '<span class="adm-mono">' . $totalProduse . '</span> Produse')
    && str_contains($acasa, '<a href="/admin/products/pachete"><span class="adm-mono">1</span> Pachet</a>'),
    preg_match('#<p class="adm-acasa__scurt">.*?</p>#s', $acasa, $m) === 1 ? $m[0] : '');
$r1 = $cerere('GET', '/admin/products/' . $idPachet . '/edit', $jarAdmin);
$r2 = $cerere('GET', '/admin/products/' . $pC . '/edit', $jarAdmin);
$verifica('/admin/products/{id}/edit: pachetul → editorul pachetelor; un produs → lista cu editorul lui deschis',
    $r1['location'] === '/admin/products/pachete/' . $idPachet && $r2['location'] === '/admin/products#editeaza-' . $pC, $r1['location'] . ' | ' . $r2['location']);
$cauta = $cerere('GET', '/admin/cauta?q=' . rawurlencode('Pachet test de seară'), $jarAdmin)['corp'];
$verifica('căutarea din admin: pachetul duce în editorul lui', str_contains($cauta, '/admin/products/pachete/' . $idPachet));

// Editarea: ordinea, cantitatea, un produs scos și unul adăugat; câmpurile produsului pe care editorul nu le arată rămân.
$db->prepare("UPDATE products SET brand = 'Marca Demo', tags_json = :t, product_highlights = 'Punct forte demo', badge_popular = 1,
    similar_products_json = :s, discount_badge_mode = 'value', sale_price_periods_json = :p WHERE id = :id")
    ->execute(['t' => json_encode(['seara', 'cadou']), 's' => json_encode([$pC, $pD]), 'id' => $idPachet,
        'p' => json_encode([['start_date' => date('Y-m-d', time() - 86400), 'end_date' => date('Y-m-d', time() + 86400 * 5), 'sale_price' => 50]])]);
$idCamp = (int) $unu('SELECT id FROM product_extra_fields ORDER BY id LIMIT 1');
if ($idCamp > 0) {
    $db->prepare('INSERT INTO product_extra_field_values (product_id, field_id, `value`) VALUES (:p, :f, :v)')->execute(['p' => $idPachet, 'f' => $idCamp, 'v' => 'Valoare demo']);
}
$idCategorie = (int) $unu('SELECT id FROM product_categories ORDER BY id LIMIT 1');
\App\Support\ProductCategories::sync($db, $idPachet, [$idCategorie], 0);
\App\Support\Seo::salveaza($db, 'product', (string) $idPachet, ['title' => 'Titlu SEO demo', 'description' => '', 'canonical_url' => 'https://exemplu.ro/pachet',
    'image_url' => '/uploads/demo/ceai-de-menta.png', 'robots' => 'noindex,follow']);
$randInainte = $produsRand($idPachet);
$seoInainte = \App\Support\Seo::citeste($db, 'product', (string) $idPachet);
$editor = $cerere('GET', '/admin/products/pachete/' . $idPachet, $jarAdmin)['corp'];
$campuri = $formular($editor, 'pachet-form');
$continutNou = [['id' => $pB, 'qty' => '3', 'desc' => 'Descriere proprie <b>demo</b>'], ['id' => $pA, 'qty' => '2', 'desc' => ''], ['id' => $pC, 'qty' => '1', 'desc' => '']];
$r = $cerere('POST', '/admin/products/' . $idPachet . '/update', $jarAdmin, $cuSchimbari($campuri, ['bundle_items_json' => json_encode($continutNou)]));
$randDupa = $produsRand($idPachet);
$schimbate = array_keys(array_diff_assoc(salvari_fara_coloane($randInainte, ['updated_at', 'bundle_items_json', 'sale_price_periods_json']),
    salvari_fara_coloane($randDupa, ['updated_at', 'bundle_items_json', 'sale_price_periods_json'])));
// Perioadele se scriu din nou, curățate de salvarea produsului (ca din editorul produsului): aceleași zile, același preț.
$perioada = static fn (string $json): array => array_map(static fn (array $p): array => [substr((string) $p['start_date'], 0, 10),
    substr((string) $p['end_date'], 0, 10), round((float) $p['sale_price'], 2)], (array) json_decode($json, true));
if ($perioada((string) $randInainte['sale_price_periods_json']) !== $perioada((string) $randDupa['sale_price_periods_json'])) {
    $schimbate[] = 'sale_price_periods_json: ' . $randInainte['sale_price_periods_json'] . ' → ' . $randDupa['sale_price_periods_json'];
}
$verifica('salvarea editorului pe /admin/products/{id}/update: înapoi în editor, „Produsul a fost actualizat.”',
    $r['cod'] === 302 && $r['location'] === '/admin/products/pachete/' . $idPachet
    && $flash($cerere('GET', $r['location'], $jarAdmin)['corp']) === 'Produsul a fost actualizat.', $r['cod'] . ' ' . $r['location']);
$verifica('conținutul nou: ordinea (B, A, C), cantitatea 3, produsul inactiv scos, C adăugat',
    PacheteProduse::normalizeaza($randDupa['bundle_items_json']) === array_map(static fn (array $e): array => ['id' => $e['id'], 'qty' => $e['qty'], 'desc' => $e['desc']], $continutNou),
    (string) $randDupa['bundle_items_json']);
$verifica('nimic altceva din produs nu s-a schimbat (marca, etichetele, punctele forte, insigna, produsele similare, bulina, perioadele)',
    $schimbate === [], implode(', ', $schimbate));
$verifica('câmpul suplimentar, categoria în plus și SEO-ul (titlul, canonicalul, poza, robots) rămân',
    ($idCamp === 0 || $unu('SELECT `value` FROM product_extra_field_values WHERE product_id = :p AND field_id = :f', ['p' => $idPachet, 'f' => $idCamp]) === 'Valoare demo')
    && in_array($idCategorie, \App\Support\ProductCategories::idsForProducts($db, [$idPachet])[$idPachet] ?? [], true)
    && \App\Support\Seo::citeste($db, 'product', (string) $idPachet) === $seoInainte, json_encode(\App\Support\Seo::citeste($db, 'product', (string) $idPachet)));

// „Transformă în pachet”: un produs obișnuit, deschis în editorul pachetelor, devine pachet.
$editorD = $cerere('GET', '/admin/products/pachete/' . $pD, $jarAdmin)['corp'];
$verifica('un produs obișnuit se deschide în editorul pachetelor („Produsul devine pachet când îi pui conținutul.”)',
    str_contains($editorD, 'Produsul devine pachet când îi pui conținutul.') && str_contains($editorD, 'action="/admin/products/' . $pD . '/update"'));
// Salvarea produsului scrie listele goale ca „[]” (și din editorul produsului): NULL și „[]” sunt același lucru.
$faraListeGoale = static fn (array $r): array => array_map(static fn ($v) => $v === null || $v === '[]' ? '[]' : $v,
    salvari_fara_coloane($r, ['updated_at', 'bundle_items_json']));
$randD = $produsRand($pD);
$r = $cerere('POST', '/admin/products/' . $pD . '/update', $jarAdmin, $cuSchimbari($formular($editorD, 'pachet-form'),
    ['bundle_items_json' => json_encode([['id' => $pC, 'qty' => '2', 'desc' => '']])]));
$verifica('salvat cu conținut, e pachet: în lista pachetelor, nu în Produse; restul produsului neatins',
    str_contains($cerere('GET', '/admin/products/pachete', $jarAdmin)['corp'], 'data-pachet-id="' . $pD . '"')
    && !str_contains($cerere('GET', '/admin/products', $jarAdmin)['corp'], 'action="/admin/products/' . $pD . '/delete"')
    && array_diff_assoc($faraListeGoale($randD), $faraListeGoale($produsRand($pD))) === [],
    json_encode(array_diff_assoc($faraListeGoale($randD), $faraListeGoale($produsRand($pD))), JSON_UNESCAPED_UNICODE));
$cerere('POST', '/admin/products/' . $pD . '/update', $jarAdmin, $cuSchimbari($formular($cerere('GET', '/admin/products/pachete/' . $pD, $jarAdmin)['corp'], 'pachet-form'),
    ['bundle_items_json' => '[]']));
$verifica('golit, redevine produs obișnuit (înapoi în Produse)', PacheteProduse::estePachet($db, $pD) === false
    && str_contains($cerere('GET', '/admin/products', $jarAdmin)['corp'], 'action="/admin/products/' . $pD . '/delete"'));

// Ștergerea, ca la un produs: în „Coș produse”, de unde se restaurează.
$db->prepare('INSERT INTO products (name, slug, price, stock, is_active, bundle_items_json) VALUES (:n, :s, 10, 1, 1, :b)')
    ->execute(['n' => 'Pachet de șters test', 's' => 'pachet-de-sters-test', 'b' => json_encode([['id' => $pA, 'qty' => '1', 'desc' => '']])]);
$idSters = (int) $db->lastInsertId();
$r = $cerere('POST', '/admin/products/' . $idSters . '/delete', $jarAdmin, ['pachet_editor' => '1']);
$verifica('ștergerea din listă (POST /admin/products/{id}/delete): în „Coș produse”, înapoi în listă, mesajul produsului',
    $r['location'] === '/admin/products/pachete' && $unu('SELECT deleted_at IS NOT NULL FROM products WHERE id = :id', ['id' => $idSters]) === '1'
    && $flash($cerere('GET', '/admin/products/pachete', $jarAdmin)['corp']) === 'Produsul a fost mutat în coșul de gunoi.'
    && str_contains($cerere('GET', '/admin/products/trash', $jarAdmin)['corp'], 'Pachet de șters test'), $r['location']);
$cerere('POST', '/admin/products/' . $idSters . '/restore', $jarAdmin);
$verifica('restaurat din „Coș produse”: înapoi în lista pachetelor',
    str_contains($cerere('GET', '/admin/products/pachete', $jarAdmin)['corp'], 'data-pachet-id="' . $idSters . '"'));
$r = $cerere('POST', '/admin/products/' . $idSters . '/delete', $jarAdmin);
$verifica('ștergerea din editorul produsului (fără câmpul pachetului): ca înainte, spre /admin/products', $r['location'] === '/admin/products', $r['location']);
$r = $cerere('POST', '/admin/products/' . $idPachet . '/update', $jarAdmin, $cuSchimbari($formular($cerere('GET', '/admin/products/pachete/' . $idPachet, $jarAdmin)['corp'], 'pachet-form'),
    ['name' => '']));
$verifica('fără nume: refuzat, înapoi în editorul pachetului, conținutul neatins', $r['location'] === '/admin/products/pachete/' . $idPachet
    && $produsRand($idPachet)['name'] === 'Pachet test de seară', $r['location']);

$r = $cerere('POST', '/admin/login', $jarMagazin, ['email' => 'magazin@exemplu.ro', 'password' => $parolaAdmin]);
$verifica('rolul magazin: intrarea din meniu și paginile pachetelor', $r['cod'] === 302
    && str_contains($cerere('GET', '/admin/products', $jarMagazin)['corp'], 'href="/admin/products/pachete"')
    && $cerere('GET', '/admin/products/pachete', $jarMagazin)['cod'] === 200 && $cerere('GET', '/admin/products/pachete/' . $idPachet, $jarMagazin)['cod'] === 200);

// ── C. Pe site ─────────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== C. Pe site: „Ce conține pachetul” și {{product_bundles_section}}');
$db->prepare('UPDATE products SET bundle_items_json = :b WHERE id = :id')->execute(['id' => $idPachet,
    'b' => json_encode([['id' => $pB, 'qty' => '3', 'desc' => ''], ['id' => $pA, 'qty' => '2 cutii', 'desc' => 'Pentru <seară> & dimineață'], ['id' => $pInactiv, 'qty' => '', 'desc' => '']])]);
$html = $pagina('pachet-test-de-seara');
$sectiune = preg_match('#<section class="pachet-continut".*?</section>#s', $html, $m) === 1 ? $m[0] : '';
preg_match_all('#<li class="pachet-continut__produs">(.*?)</li>#s', $sectiune, $produseSectiune);
$verifica('aspectul implicit: „Ce conține pachetul”, cu foaia de stil, produsele în ordine (B, A, inactivul)',
    $sectiune !== '' && str_contains($html, 'href="/assets/css/pachete-produse.css?v=') && str_contains($sectiune, '>Ce conține pachetul</h2>')
    && count($produseSectiune[1]) === 3 && str_contains($produseSectiune[1][0], htmlspecialchars($numeDe($pB), ENT_QUOTES))
    && str_contains($produseSectiune[1][1], htmlspecialchars($numeDe($pA), ENT_QUOTES)), $sectiune);
$verifica('fiecare cu poza, numele cu linkul, cantitatea; produsul inactiv fără link, fără cantitate goală',
    str_contains($produseSectiune[1][0], 'href="/produs/' . rawurlencode($slugDe($pB)) . '"') && str_contains($produseSectiune[1][0], 'Cantitate: 3')
    && str_contains($produseSectiune[1][1], 'Cantitate: 2 cutii') && str_contains($produseSectiune[1][0], '<img class="pachet-continut__img"')
    && !str_contains($produseSectiune[1][2] ?? '', 'href=') && !str_contains($produseSectiune[1][2] ?? '', 'Cantitate'), $produseSectiune[1][2] ?? '');
$verifica('descrierea proprie din pachet, escapată, doar unde e scrisă (fără ea, nicio descriere)',
    str_contains($produseSectiune[1][1], '<span class="pachet-continut__desc">Pentru &lt;seară&gt; &amp; dimineață</span>')
    && !str_contains($produseSectiune[1][0], 'pachet-continut__desc') && !str_contains($produseSectiune[1][2] ?? '', 'pachet-continut__desc'),
    $produseSectiune[1][1] ?? '');
$db->prepare('UPDATE products SET product_template_id = :t WHERE id = :id')->execute(['t' => $idSablonFara, 'id' => $idPachet]);
$html = $pagina('pachet-test-de-seara');
$verifica('șablon fără sloturi: secțiunea vine după șablon', str_contains($html, 'id="test-fara-sloturi"')
    && strpos($html, 'class="pachet-continut"') > strpos($html, 'id="test-fara-sloturi"'));
$db->prepare('UPDATE products SET product_template_id = :t WHERE id = :id')->execute(['t' => $idSablonSloturi, 'id' => $idPachet]);
$html = $pagina('pachet-test-de-seara');
$verifica('șablon cu sloturi: fără secțiune, sloturile ca înainte (3 produse, primul B, al doilea „2 cutii”), fără foaia de stil',
    !str_contains($html, 'pachet-continut') && !str_contains($html, 'pachete-produse.css')
    && str_contains($html, '|3|' . htmlspecialchars($numeDe($pB), ENT_QUOTES) . '|2 cutii</div>'), preg_match('#<div id="test-sloturi">.*?</div>#s', $html, $m) ? $m[0] : '');
$htmlProdus = $pagina($slugDe($pC));
$verifica('un produs obișnuit (fără conținut): pagina fără secțiune și fără foaia de stil',
    !str_contains($htmlProdus, 'pachet-continut') && !str_contains($htmlProdus, 'pachete-produse.css'));

// {{product_bundles_section}}: pachetele din care face parte produsul A (patru active cu stoc, unul inactiv, unul epuizat).
$sablonProdus = '<div id="test-pachete-produs">{{product_bundles_section}}</div><p id="test-sloturi-pachete">{{product_bundles_count}}|{{product_bundle_1_name}}|'
    . '{{product_bundle_1_url}}|{{product_bundle_1_price}}|{{product_bundle_2_name}}|{{product_bundle_6_name}}|{{product_bundle_6_image_url}}</p>';
$db->prepare("INSERT INTO product_templates (name, slug, html_content, css_content, js_content, is_active) VALUES ('Produs cu pachete test', 'produs-cu-pachete-test', :h, '', '', 1)")
    ->execute(['h' => $sablonProdus]);
$idSablonProdus = (int) $db->lastInsertId();
$db->prepare('UPDATE products SET product_template_id = :t WHERE id = :id')->execute(['t' => $idSablonProdus, 'id' => $pA]);
$cuA = json_encode([['id' => $pA, 'qty' => '1', 'desc' => '']]);
$pachetePeA = [];
foreach ([['Pachet A scump', 99.0, null, 1, 0], ['Pachet A ieftin', 40.0, 30.0, 1, 0], ['Pachet A mediu', 50.0, null, 1, 0], ['Pachet A inactiv', 10.0, null, 0, 0],
    ['Pachet A epuizat', 11.0, null, 1, 1], ['Pachet A 5', 60.0, null, 1, 0], ['Pachet A 6', 70.0, null, 1, 0], ['Pachet A 7', 80.0, null, 1, 0]] as $i => [$n, $pret, $redus, $activ, $epuizat]) {
    $db->prepare('INSERT INTO products (name, slug, price, sale_price, stock, out_of_stock, is_active, image_url, bundle_items_json) VALUES (:n, :s, :p, :r, 5, :e, :a, :i, :b)')
        ->execute(['n' => $n, 's' => 'test-pachet-a-' . $i, 'p' => $pret, 'r' => $redus, 'e' => $epuizat, 'a' => $activ, 'i' => '/uploads/demo/ceai-de-tei.png', 'b' => $cuA]);
    $pachetePeA[$n] = (int) $db->lastInsertId();
}
$html = $pagina($slugDe($pA));
$sectiune = preg_match('#<div id="test-pachete-produs">(.*?)</div><p id="test-sloturi-pachete">#s', $html, $m) === 1 ? $m[1] : '';
preg_match_all('#<article class="similar-product-card">.*?</article>#s', $sectiune, $carduri);
$ordine = array_map(static fn (string $c): string => preg_match('#similar-product-card__name"><a href="[^"]*">([^<]*)</a>#', $c, $mm) === 1 ? $mm[1] : '?', $carduri[0]);
$verifica('{{product_bundles_section}}: „Face parte din pachetele:”, foaia de stil, cardurile produselor similare',
    str_contains($sectiune, 'Face parte din pachetele:') && str_contains($sectiune, 'pachete-produse.css?v=') && str_contains($sectiune, 'class="pachete-produs"'), $sectiune);
// Pachetul „de seară” conține A: 50 lei azi (perioada de reducere), la egalitate cu „mediu”, deci înaintea lui (mai vechi).
$verifica('doar pachetele active și cu stoc, de la cel mai ieftin (prețul de azi, cu reducerea), cel mult 6',
    $ordine === ['Pachet A ieftin', 'Pachet test de seară', 'Pachet A mediu', 'Pachet A 5', 'Pachet A 6', 'Pachet A 7'], implode(' | ', $ordine));
$verifica('cardul: poza, linkul, prețul redus cu cel vechi tăiat, „Adaugă în coș”',
    str_contains($carduri[0][0] ?? '', 'src="/uploads/demo/ceai-de-tei.png"') && str_contains($carduri[0][0] ?? '', 'href="/produs/test-pachet-a-1"')
    && str_contains($carduri[0][0] ?? '', '30.00 lei<span class="similar-product-card__old">40.00 lei</span>')
    && str_contains($carduri[0][0] ?? '', 'action="/cos/adauga/' . $pachetePeA['Pachet A ieftin'] . '"'), $carduri[0][0] ?? '');
$verifica('sloturile: {{product_bundles_count}} 6, primul pachet (nume, link, preț), al doilea, al șaselea',
    str_contains($html, '<p id="test-sloturi-pachete">6|Pachet A ieftin|/produs/test-pachet-a-1|30.00 lei|Pachet test de seară|Pachet A 7|/uploads/demo/ceai-de-tei.png</p>'),
    preg_match('#<p id="test-sloturi-pachete">.*?</p>#s', $html, $m) ? $m[0] : '');
$db->prepare('UPDATE products SET product_template_id = :t WHERE id = :id')->execute(['t' => $idSablonProdus, 'id' => $pC]);
$db->prepare('UPDATE products SET bundle_items_json = :b WHERE id = :id')->execute(['b' => json_encode([['id' => $pB, 'qty' => '3', 'desc' => ''], ['id' => $pA, 'qty' => '2', 'desc' => '']]), 'id' => $idPachet]);
$html = $pagina($slugDe($pC));
$verifica('un produs care nu e în niciun pachet: codul iese gol, sloturile goale, fără foaia de stil',
    str_contains($html, '<div id="test-pachete-produs"></div><p id="test-sloturi-pachete">||||||</p>') && !str_contains($html, 'pachete-produse.css'),
    preg_match('#<div id="test-pachete-produs">.*?</p>#s', $html, $m) ? $m[0] : '');
$constructor = $cerere('GET', '/admin/products/templates/' . $idSablonProdus . '/builder', $jarAdmin)['corp'];
// Lista codurilor din editoare (decembrie 2026, componenta coduri-disponibile): codurile pachetelor în grupul „Pachete”.
$verifica('constructorul de șabloane, grupul „Pachete”: „Pachete din care face parte produsul” cu {{product_bundles_section}} și sloturile',
    str_contains($constructor, 'Pachete din care face parte produsul') && str_contains($constructor, '<code class="adm-coduri__sir">{{product_bundles_section}}</code>')
    && str_contains($constructor, '<code class="adm-coduri__sir">{{product_bundle_1_price}}</code>')
    && str_contains($constructor, '<code class="adm-coduri__sir">{{product_bundles_count}}</code>') && str_contains($constructor, '>Pachete</h4>'));
foreach ($pachetePeA as $id) {
    $db->prepare('UPDATE products SET deleted_at = NOW() WHERE id = :id')->execute(['id' => $id]);
}

// ── D. „Stoc din produsele componente” ─────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== D. „Stoc din produsele componente”: stocul, coșul, comanda, ERP-ul');
$db->prepare('UPDATE products SET product_template_id = NULL WHERE id IN (' . implode(',', [$idPachet, $pA, $pC]) . ')')->execute();
$db->prepare('UPDATE products SET stock = 30, out_of_stock = 0 WHERE id IN (' . implode(',', $produse) . ')')->execute();
$db->prepare('UPDATE products SET stock = 7, out_of_stock = 0, is_active = 1 WHERE id = :id')->execute(['id' => $idPachet]);
// Pachetul: 3 × B + 2 × A. Fără bifă: stocul lui (7), ca orice produs.
$stocPagina = static function (string $html): string {
    if (preg_match('/data-stoc-maxim="(\d+)"/', $html, $m) === 1) {
        return $m[1];
    }
    // Doar butonul paginii („Stoc epuizat” în locul formularului), nu cardurile produselor similare.
    return preg_match('#<p [^>]*>Stoc epuizat</p>#', $html) === 1 ? 'epuizat' : 'fără plafon';
};
$verifica('bifa oprită: pagina pachetului fără plafon de stoc (stocul de pe site, ca orice produs fără ERP)', $stocPagina($pagina('pachet-test-de-seara')) === 'fără plafon');
$editor = $cerere('GET', '/admin/products/pachete/' . $idPachet, $jarAdmin)['corp'];
$cerere('POST', '/admin/products/' . $idPachet . '/update', $jarAdmin, $cuSchimbari($formular($editor, 'pachet-form'), ['bundle_stock_from_components' => '1']));
$verifica('bifa salvată din editor (bundle_stock_from_components = 1), stocul propriu neatins (7)',
    $unu('SELECT bundle_stock_from_components FROM products WHERE id = :id', ['id' => $idPachet]) === '1'
    && $unu('SELECT stock FROM products WHERE id = :id', ['id' => $idPachet]) === '7');
PacheteProduse::uita();
$verifica('stocul socotit: min(30 / 3, 30 / 2) = 10', PacheteProduse::stocPachete($db, [$idPachet]) === [$idPachet => 10], json_encode(PacheteProduse::stocPachete($db, [$idPachet])));
$verifica('pagina pachetului: plafonul 10 (data-stoc-maxim)', $stocPagina($pagina('pachet-test-de-seara')) === '10');
$lista = $cerere('GET', '/admin/products/pachete', $jarAdmin)['corp'];
$verifica('lista pachetelor: 10, „din componente”', preg_match('#data-pachet-id="' . $idPachet . '".*?<span class="adm-mono">10</span><br><span class="adm-text-slab"[^>]*>din componente#s', $lista) === 1);
// ERP: produsul A legat prin SKU, cu 5 bucăți în gestiune (memoria stocului ERP, proaspătă); B fără SKU cunoscut în ERP.
foreach (['erp_enabled', 'erp_stock_enabled'] as $cheie) {
    $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')->execute(['k' => $cheie, 'v' => '1']);
}
$skuA = $unu('SELECT sku FROM products WHERE id = :id', ['id' => $pA]);
$puneStocErp = static function (array $stoc) use ($fisierStocErp): void {
    @mkdir(dirname($fisierStocErp), 0775, true);
    file_put_contents($fisierStocErp, json_encode($stoc));
    ErpStock::flush();
    file_put_contents($fisierStocErp, json_encode($stoc));
    PacheteProduse::uita();
};
$puneStocErp([strtoupper($skuA) => 5]);
$verifica('cu ERP-ul: A are 5 în gestiune → min(30 / 3, 5 / 2) = 2', PacheteProduse::stocPachete($db, [$idPachet]) === [$idPachet => 2]
    && $stocPagina($pagina('pachet-test-de-seara')) === '2', json_encode(PacheteProduse::stocPachete($db, [$idPachet])));
$puneStocErp([strtoupper($skuA) => 1]);
$verifica('A cu 1 în ERP (sub cele 2 din pachet): pachetul indisponibil, „epuizat” pe pagină', PacheteProduse::stocPachete($db, [$idPachet]) === [$idPachet => 0]
    && $stocPagina($pagina('pachet-test-de-seara')) === 'epuizat');
$r = $cerere('POST', '/cos/adauga/' . $idPachet, $jarClient, ['quantity' => '1']);
$verifica('„Adaugă în coș” refuzat: „Produsul este epuizat momentan.”', str_contains($cerere('GET', '/produs/pachet-test-de-seara', $jarClient)['corp'], 'Produsul este epuizat momentan.'));
$puneStocErp([strtoupper($skuA) => 9]);
$db->prepare('UPDATE products SET stock = 9 WHERE id = :id')->execute(['id' => $pB]);
// min(9 / 3, 9 / 2) = 3; B de pe site (fără ERP), A din ERP.
$r = $cerere('POST', '/api/cart/items/' . $idPachet . '/add', $jarClient, ['quantity' => '5'], ['Accept: application/json']);
$raspuns = json_decode($r['corp'], true);
$verifica('coșul flotant: 5 pachete cerute, plafonul 3 (stocul socotit)', is_array($raspuns) && ($raspuns['ok'] ?? null) === false
    && str_contains((string) ($raspuns['message'] ?? ''), '3'), $r['cod'] . ' ' . $r['corp']);
$r = $cerere('POST', '/cos/adauga/' . $idPachet, $jarClient, ['quantity' => '2']);
$cos = $cerere('GET', '/api/cart/summary', $jarClient, [], ['Accept: application/json']);
$sumar = json_decode($cos['corp'], true);
$linieCos = array_values(array_filter((array) ($sumar['lines'] ?? $sumar['items'] ?? []), static fn ($l): bool => (int) ($l['id'] ?? $l['product_id'] ?? 0) === $idPachet))[0] ?? [];
$verifica('2 pachete în coș, cu plafonul liniei 3', (int) ($linieCos['quantity'] ?? 0) === 2, substr($cos['corp'], 0, 600));
// „Schimbă în pachet”: produsul C în coș, un pachet cu C epuizat din cauza componentelor.
$db->prepare('INSERT INTO products (name, slug, price, stock, is_active, bundle_items_json, bundle_stock_from_components) VALUES (:n, :s, 20, 50, 1, :b, 1)')
    ->execute(['n' => 'Pachet C test', 's' => 'pachet-c-test', 'b' => json_encode([['id' => $pC, 'qty' => '1', 'desc' => ''], ['id' => $pD, 'qty' => '40', 'desc' => '']])]);
$idPachetC = (int) $db->lastInsertId();
PacheteProduse::uita();
$cerere('POST', '/cos/adauga/' . $pC, $jarClient, ['quantity' => '1']);
$r = $cerere('POST', '/api/cart/swap-bundle', $jarClient, ['item_key' => (string) $pC, 'bundle_id' => (string) $idPachetC], ['Accept: application/json']);
$verifica('„Schimbă în pachet” spre un pachet cu un produs fără destul stoc (D: 30 < 40): 409, „Pachetul este epuizat momentan.”',
    $r['cod'] === 409 && str_contains($r['corp'], 'Pachetul este epuizat momentan.'), $r['cod'] . ' ' . $r['corp']);
$cosHtml = $cerere('GET', '/cos', $jarClient)['corp'];
$verifica('coșul nu-l propune pe linia lui C (indisponibil după produsele lui)', !str_contains($cosHtml, 'Pachet C test'));
$db->prepare('UPDATE products SET stock = 45 WHERE id = :id')->execute(['id' => $pD]);
$cosHtml = $cerere('GET', '/cos', $jarClient)['corp'];
$verifica('cu D 45: coșul îl propune („Face parte dintr-un pachet”), chiar dacă pachetul e marcat „Fără stoc” pe site nu (stoc 50)',
    str_contains($cosHtml, 'Pachet C test') && str_contains($cosHtml, 'Face parte dintr-un pachet'));
$cerere('POST', '/cos/sterge/' . $pC, $jarClient);
$db->prepare('DELETE FROM products WHERE id = :id')->execute(['id' => $idPachetC]);
PacheteProduse::uita();

// Verificarea de la plasare: între coș și comandă, B scade la 3 (un pachet); în coș sunt 2.
$db->prepare('UPDATE products SET stock = 3 WHERE id = :id')->execute(['id' => $pB]);
$puneStocErp([strtoupper($skuA) => 9]);
$plaseaza = static function () use ($cerere, $jarClient, $db): array {
    $pagina = $cerere('GET', '/checkout', $jarClient)['corp'];
    preg_match('/name="checkout_form_token" value="([^"]*)"/', $pagina, $jeton);
    preg_match('/name="checkout_form_rendered_at" value="([^"]*)"/', $pagina, $randat);
    sleep(3);
    $ultima = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM orders')->fetchColumn();
    $trimis = $cerere('POST', '/checkout', $jarClient, [
        'checkout_form_token' => $jeton[1] ?? '', 'checkout_form_rendered_at' => $randat[1] ?? '',
        'billing_first_name' => 'Test', 'billing_last_name' => 'Pachet', 'billing_phone' => '0700000782',
        'billing_email' => 'pachet-test@exemplu.ro', 'billing_street' => 'Strada Exemplului', 'billing_street_no' => '12',
        'billing_city' => 'Cluj-Napoca', 'billing_county' => 'Cluj', 'billing_postcode' => '400001',
        'shipping_same_as_billing' => '1', 'payment_method' => 'cod', 'accept_terms' => '1',
    ]);
    $comanda = $db->query('SELECT * FROM orders WHERE id > ' . $ultima . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    return [$trimis, is_array($comanda) ? $comanda : null];
};
[$trimis, $comanda] = $plaseaza();
$verifica('la plasare: 2 pachete, dar B ajunge doar pentru 1 → comanda oprită, înapoi în coș, cu mesajul stocului', $comanda === null
    && str_contains($trimis['location'], '/cos'), $trimis['cod'] . ' ' . $trimis['location']);
$db->prepare('UPDATE products SET stock = 30 WHERE id = :id')->execute(['id' => $pB]);
$puneStocErp([strtoupper($skuA) => 9]);
[$trimis, $comanda] = $plaseaza();
$idComanda = (int) ($comanda['id'] ?? 0);
$linieComanda = $idComanda > 0 ? $db->query('SELECT * FROM order_items WHERE order_id = ' . $idComanda . ' AND product_id = ' . $idPachet)->fetch(PDO::FETCH_ASSOC) : [];
$fixat = json_decode((string) ($linieComanda['bundle_components_json'] ?? ''), true);
$verifica('comanda plasată: conținutul pachetului fixat pe linia lui (id, SKU, nume, cantitatea pe un pachet)', $idComanda > 0
    && is_array($fixat) && array_column($fixat, 'id') === [$pB, $pA] && array_map('floatval', array_column($fixat, 'qty')) === [3.0, 2.0]
    && $fixat[1]['sku'] === $skuA, json_encode($linieComanda, JSON_UNESCAPED_UNICODE));
$payload = $idComanda > 0 ? ErpSync::buildPayload($db, $comanda) : [];
$liniiErp = (array) ($payload['linii'] ?? []);
$pozPachet = array_search('TPCH-PACHET', array_column($liniiErp, 'sku'), true);
$verifica('payload-ul ERP: linia pachetului (prețul și SKU-ul lui, 2 bucăți) cu `faraMiscareStoc`', $pozPachet !== false
    && ($liniiErp[$pozPachet]['faraMiscareStoc'] ?? null) === true && (int) $liniiErp[$pozPachet]['cantitate'] === 2
    && (float) $liniiErp[$pozPachet]['pretUnitar'] > 0, json_encode($liniiErp, JSON_UNESCAPED_UNICODE));
$verifica('sub ea, produsele lui: SKU-ul, cantitatea totală (3 × 2 = 6, 2 × 2 = 4), prețul 0, `parinteLinie` = linia pachetului',
    $pozPachet !== false && ($liniiErp[$pozPachet + 1]['sku'] ?? '') === $unu('SELECT sku FROM products WHERE id = :id', ['id' => $pB])
    && (float) ($liniiErp[$pozPachet + 1]['cantitate'] ?? 0) === 6.0 && (float) ($liniiErp[$pozPachet + 1]['pretUnitar'] ?? 1) === 0.0
    && ($liniiErp[$pozPachet + 1]['parinteLinie'] ?? 0) === $pozPachet + 1 && ($liniiErp[$pozPachet + 2]['sku'] ?? '') === $skuA
    && (float) ($liniiErp[$pozPachet + 2]['cantitate'] ?? 0) === 4.0 && ($liniiErp[$pozPachet + 2]['parinteLinie'] ?? 0) === $pozPachet + 1,
    json_encode($liniiErp, JSON_UNESCAPED_UNICODE));
// Bifa oprită: aceeași comandă (fără conținut fixat) pleacă exact ca înainte.
$db->prepare('UPDATE order_items SET bundle_components_json = NULL WHERE order_id = :o')->execute(['o' => $idComanda]);
$payloadFara = $idComanda > 0 ? ErpSync::buildPayload($db, $comanda) : [];
$verifica('fără conținut fixat (bifa oprită): o linie pe produs, fără cheile noi, ca înainte',
    count((array) ($payloadFara['linii'] ?? [])) === count($liniiErp) - 2
    && !str_contains((string) json_encode($payloadFara), 'faraMiscareStoc') && !str_contains((string) json_encode($payloadFara), 'parinteLinie'));
$db->exec("UPDATE settings SET `value` = '0' WHERE `key` IN ('erp_enabled', 'erp_stock_enabled')");
ErpStock::flush();
$db->prepare('UPDATE products SET bundle_stock_from_components = 0 WHERE id = :id')->execute(['id' => $idPachet]);
PacheteProduse::uita();
$verifica('bifa oprită din nou: pachetul fără plafon, ca orice produs', $stocPagina($pagina('pachet-test-de-seara')) === 'fără plafon');

// ── E. Recenziile la pachete ───────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== E. Recenziile la pachete: bifa „Recenziile se pot da și la pachete”');
// Datele: un pachet nou (cu produsele A și B), în categoria lui C, cu două recenzii aprobate și una în așteptare; C (produs obișnuit)
// cu o recenzie aprobată; un șablon cu tab-urile și codurile recenziilor, pe pachet și pe C; o pagină cu {{products_by_template:…}}
// și {{product_review_form}}.
$db->prepare("INSERT INTO product_templates (name, slug, html_content, css_content, js_content, is_active) VALUES (:n, :s, :h, '', '', 1)")
    ->execute(['n' => 'Recenzii pachete test', 's' => 'sablon-recenzii-pachete-test', 'h' => '<h1>{{product_name}}</h1><p id="test-coduri-recenzii">'
        . '{{product_reviews_count}}|{{product_reviews_average}}|{{product_reviews_stars}}</p>'
        // „Rândul recenziilor” cu text scris în jurul codurilor (ca pe Biovitality, 4 dec 2026: rămânea „( recenzii)”).
        . '<div class="test-rand-recenzii"><span>{{product_reviews_stars}}</span> <span>({{product_reviews_count}} recenzii)</span></div>'
        . '<p class="test-descriere">Descriere {{product_name}}, ({{product:reviews_count}} recenzii) și mult text ca să nu plece.</p>'
        . '{{product_tabs_section}}']);
$idSablonRecenzii = (int) $db->lastInsertId();
$coloane = array_values(array_diff($db->query('SHOW COLUMNS FROM products')->fetchAll(PDO::FETCH_COLUMN),
    ['id', 'name', 'slug', 'sku', 'bundle_items_json', 'product_template_id', 'created_at', 'updated_at']));
$listaColoane = implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $coloane));
$db->prepare("INSERT INTO products (name, slug, sku, bundle_items_json, product_template_id, $listaColoane)
    SELECT 'Pachet recenzii test', 'pachet-recenzii-test', 'TPCH-RECENZII', :b, NULL, $listaColoane FROM products WHERE id = :c")
    ->execute(['b' => json_encode([['id' => $pA, 'qty' => '1', 'desc' => ''], ['id' => $pB, 'qty' => '1', 'desc' => '']]), 'c' => $pC]);
$idPachetRec = (int) $db->lastInsertId();
$db->prepare("INSERT INTO products (name, slug, sku, bundle_items_json, product_template_id, $listaColoane)
    SELECT 'Pachet recenzii sablon test', 'pachet-recenzii-sablon-test', 'TPCH-RECENZII-2', :b, :t, $listaColoane FROM products WHERE id = :c")
    ->execute(['b' => json_encode([['id' => $pC, 'qty' => '1', 'desc' => '']]), 't' => $idSablonRecenzii, 'c' => $pC]);
$idPachetSablon = (int) $db->lastInsertId();
$db->prepare('UPDATE products SET product_template_id = :t WHERE id = :id')->execute(['t' => $idSablonRecenzii, 'id' => $pC]);
$recenzie = $db->prepare("INSERT INTO product_reviews (product_id, user_name, user_email, rating, review_text, is_approved, source)
    VALUES (:p, :n, :e, :r, :t, :a, 'product_page')");
foreach ([[$idPachetRec, 'Ana Test', 5, 'Pachetul de test e foarte bun.', 1], [$idPachetRec, 'Ion Test', 4, 'Pachet bun, recomand.', 1],
    [$idPachetRec, 'Dan Test', 3, 'Recenzie în așteptare.', 0], [$idPachetSablon, 'Eva Test', 5, 'Pachetul cu șablon e bun.', 1],
    [$pC, 'Maria Test', 4, 'Produsul C de test e bun.', 1]] as [$p, $n, $r, $t, $a]) {
    $recenzie->execute(['p' => $p, 'n' => $n, 'e' => 'test@exemplu.ro', 'r' => $r, 't' => $t, 'a' => $a]);
}
$db->prepare("INSERT INTO pages (title, slug, html_content, css_content, js_content, is_published) VALUES ('Recenzii pachete test',
    'recenzii-pachete-test', '<h1>Test</h1>{{products_by_template:sablon-recenzii-pachete-test}}{{product_review_form}}', '', '', 1)")->execute();
$db->prepare("DELETE FROM settings WHERE `key` = 'recenzii_la_pachete'")->execute();
PacheteProduse::uita();
$slugC = $slugDe($pC);
// Recenziile aprobate ale lui C (cele demo și a testului): numărul și media, ca pe pagină.
$aprobateC = (int) $unu('SELECT COUNT(*) FROM product_reviews WHERE product_id = :p AND is_approved = 1', ['p' => $pC]);
$medieC = number_format((float) $unu('SELECT AVG(rating) FROM product_reviews WHERE product_id = :p AND is_approved = 1', ['p' => $pC]), 1, '.', '');
$categorieC = (string) $unu('SELECT COALESCE(c.name, p.category) FROM products p LEFT JOIN product_categories c ON c.id = p.category_id WHERE p.id = :id',
    ['id' => $pC]);
$urlCategorie = parse_url(\App\Support\LinkuriCategorii::url($db, $categorieC), PHP_URL_PATH) ?: '/magazin';
$adrese = ['/produs/pachet-recenzii-test', '/produs/pachet-recenzii-sablon-test', '/produs/' . $slugC, '/produs/' . $slugDe($pA), '/magazin',
    $urlCategorie, '/recenzii-pachete-test', '/api/shop/catalog'];
$citeste = static function (string $cale) use ($cerere): string {
    ResponseCache::purgePageCache();
    return (string) preg_replace('/(name="review_opened_at" value=")[^"]*/', '$1X', $cerere('GET', $cale)['corp']);
};
$toate = static function () use ($adrese, $citeste): array {
    $pagini = [];
    foreach ($adrese as $cale) {
        $pagini[$cale] = $citeste($cale);
    }
    return $pagini;
};
/** Cardul catalogului (product-card.php) al produsului cu slug-ul dat, din pagină. */
$card = static function (string $html, string $slug): string {
    return preg_match('#<article class="bv-popular-card(?:(?!</article>).)*?href="/produs/' . preg_quote(rawurlencode($slug), '#')
        . '"(?:(?!</article>).)*</article>#s', $html, $m) === 1 ? $m[0] : '';
};
$cuStele = static fn (string $card): bool => str_contains($card, 'bv-popular-card__rating');
$optiune = static fn (string $html, int $id): bool => str_contains($html, '<option value="' . $id . '"');
$recenziiApi = static function (string $json, int $id): ?array {
    foreach ((array) (json_decode($json, true)['items'] ?? []) as $p) {
        if ((int) ($p['id'] ?? 0) === $id) {
            return array_intersect_key($p, ['reviews_count' => 1, 'reviews_average' => 1]);
        }
    }
    return null;
};

// Implicit (setarea lipsă): ca până acum.
$implicit = $toate();
$listaAdmin = $cerere('GET', '/admin/products/pachete', $jarAdmin)['corp'];
$verifica('adminul: „Recenzii la pachete” în Produse → Pachete produse, bifa „Recenziile se pot da și la pachete” bifată (implicit), 3 aprobate',
    str_contains($listaAdmin, 'id="pachete-recenzii"') && str_contains($listaAdmin, 'action="/admin/products/pachete/recenzii"')
    && str_contains($listaAdmin, 'name="recenzii_la_pachete" value="1" checked') && str_contains($listaAdmin, 'Recenziile se pot da și la pachete')
    && str_contains($listaAdmin, '(acum 3 aprobate)'));
$verifica('implicit: pachetul în formularul de recenzii, pagina lui cu recenziile, stelele și aggregateRating, cardul cu stele',
    $optiune($implicit['/recenzii-pachete-test'], $idPachetRec) && str_contains($implicit['/produs/pachet-recenzii-test'], 'id="product-reviews"')
    && str_contains($implicit['/produs/pachet-recenzii-test'], 'Pachetul de test e foarte bun.') && str_contains($implicit['/produs/pachet-recenzii-test'], '"aggregateRating"')
    && str_contains($implicit['/produs/pachet-recenzii-sablon-test'], '<p id="test-coduri-recenzii">1|5.0|<span class="product-reviews-stars"')
    && str_contains($implicit['/produs/pachet-recenzii-sablon-test'], 'data-tab="reviews"')
    && str_contains($implicit['/produs/pachet-recenzii-sablon-test'], '<span>(1 recenzii)</span></div>')
    && $cuStele($card($implicit['/magazin'], 'pachet-recenzii-test')) && $cuStele($card($implicit[$urlCategorie], 'pachet-recenzii-test'))
    && $cuStele($card($implicit['/recenzii-pachete-test'], 'pachet-recenzii-sablon-test'))
    && $recenziiApi($implicit['/api/shop/catalog'], $idPachetRec) === ['reviews_count' => 2, 'reviews_average' => 4.5]);

// Salvată bifată (valoarea '1'): exact paginile setării lipsă.
$campuriRecenzii = $formular($listaAdmin, 'pachete-recenzii-form');
$r = $cerere('POST', '/admin/products/pachete/recenzii', $jarAdmin, $cuSchimbari($campuriRecenzii, []));
$verifica('„Salvează” cu bifa pusă: setarea 1, înapoi în listă, mesajul', $r['cod'] === 302 && str_starts_with($r['location'], '/admin/products/pachete')
    && $unu("SELECT `value` FROM settings WHERE `key` = 'recenzii_la_pachete'") === '1'
    && $flash($cerere('GET', '/admin/products/pachete', $jarAdmin)['corp']) === 'Recenziile se pot da și la pachete.', $r['cod'] . ' ' . $r['location']);
$cuUnu = $toate();
$diferite = array_keys(array_filter($adrese, static fn (string $cale): bool => $cuUnu[$cale] !== $implicit[$cale]));
$verifica('bifa salvată (1) = setarea lipsă: aceleași pagini, octet cu octet (pachetele, C, A, magazinul, categoria, products_by_template, formularul, API-ul)',
    $diferite === [], implode(', ', array_map(static fn (int $i): string => $adrese[$i], $diferite)));

// Debifată.
$jurnalInainte = (int) $unu("SELECT COUNT(*) FROM admin_activity_log WHERE action = 'pachete_recenzii_salvat'");
$r = $cerere('POST', '/admin/products/pachete/recenzii', $jarAdmin, $cuSchimbari($campuriRecenzii, ['recenzii_la_pachete' => null]));
$listaAdmin = $cerere('GET', '/admin/products/pachete', $jarAdmin)['corp'];
$verifica('debifată și salvată: setarea 0, un rând în Jurnal activitate, mesajul, bifa debifată în pagină', $r['cod'] === 302
    && $unu("SELECT `value` FROM settings WHERE `key` = 'recenzii_la_pachete'") === '0'
    && (int) $unu("SELECT COUNT(*) FROM admin_activity_log WHERE action = 'pachete_recenzii_salvat'") === $jurnalInainte + 1
    && $flash($listaAdmin) === 'Pachetele nu mai au recenzii pe site.' && str_contains($listaAdmin, 'name="recenzii_la_pachete" value="1" style'),
    $flash($listaAdmin));
$r = $cerere('POST', '/admin/products/pachete/recenzii', $jarAdmin, ['recenzii_la_pachete' => '1']);
$verifica('fără jetonul formularului: refuzat, setarea neschimbată', $unu("SELECT `value` FROM settings WHERE `key` = 'recenzii_la_pachete'") === '0'
    && str_contains($flash($cerere('GET', '/admin/products/pachete', $jarAdmin)['corp']), 'Sesiunea formularului a expirat'));
$oprit = $toate();
$verifica('formularul de recenzii ({{product_review_form}}) fără pachete (nici cele demo), cu produsele obișnuite',
    !$optiune($oprit['/recenzii-pachete-test'], $idPachetRec) && !$optiune($oprit['/recenzii-pachete-test'], $idPachetSablon)
    && !$optiune($citeste('/recenzii-pachete-test?review_product_id=' . $idPachetRec), $idPachetRec)
    && $optiune($oprit['/recenzii-pachete-test'], $pC) && $optiune($oprit['/recenzii-pachete-test'], $pA));
$recenziiInainte = (int) $unu('SELECT COUNT(*) FROM product_reviews');
$r1 = $cerere('POST', '/produs/pachet-recenzii-test/review', $jarClient, ['review_name' => 'Client Test', 'review_rating' => '5',
    'review_text' => 'O recenzie pentru pachet.']);
$mesaj1 = $citeste('/produs/pachet-recenzii-test');
$r2 = $cerere('POST', '/review-form/submit', $jarClient, ['redirect_to' => '/recenzii-pachete-test', 'product_id' => (string) $idPachetRec,
    'review_name' => 'Client Test', 'review_rating' => '5', 'review_text' => 'O recenzie pentru pachet.']);
$mesaj2 = $cerere('GET', '/recenzii-pachete-test', $jarClient)['corp'];
$verifica('o recenzie trimisă pentru un pachet (pagina lui și formularul): refuzată cu mesaj (302, nu 500), nimic salvat',
    $r1['cod'] === 302 && $r2['cod'] === 302 && (int) $unu('SELECT COUNT(*) FROM product_reviews') === $recenziiInainte
    && str_contains($cerere('GET', '/produs/pachet-recenzii-test', $jarClient)['corp'] . $mesaj2, 'La pachete nu se pot lăsa recenzii'),
    $r1['cod'] . ' ' . $r2['cod']);
$recenziiC = (int) $unu('SELECT COUNT(*) FROM product_reviews WHERE product_id = :p', ['p' => $pC]);
$r3 = $cerere('POST', '/review-form/submit', $jarClient, ['redirect_to' => '/recenzii-pachete-test', 'product_id' => (string) $pC,
    'review_name' => 'Client Test', 'review_rating' => '5', 'review_text' => 'O recenzie pentru produsul C.']);
$verifica('o recenzie pentru un produs obișnuit se primește ca până acum', $r3['cod'] === 302
    && (int) $unu('SELECT COUNT(*) FROM product_reviews WHERE product_id = :p', ['p' => $pC]) === $recenziiC + 1);
$paginaPachet = $oprit['/produs/pachet-recenzii-test'];
$verifica('pagina pachetului (aspectul implicit): fără secțiunea recenziilor, fără formular, fără aggregateRating/review în datele structurate',
    !str_contains($paginaPachet, 'id="product-reviews"') && !str_contains($paginaPachet, 'Pachetul de test e foarte bun.')
    && !str_contains($paginaPachet, 'product-review-form') && !str_contains($paginaPachet, '"aggregateRating"')
    && !str_contains($paginaPachet, '"review"') && str_contains($paginaPachet, '"@type":"Product"'));
$paginaSablon = $oprit['/produs/pachet-recenzii-sablon-test'];
$verifica('pagina pachetului cu șablon: „rândurile recenziilor” plecate (și textul din jurul codurilor), paranteza din text plecată, '
    . 'fără tab-urile „Recenzii” și „Lasă o recenzie”',
    !str_contains($paginaSablon, 'test-coduri-recenzii') && !str_contains($paginaSablon, 'test-rand-recenzii')
    && !str_contains($paginaSablon, 'recenzii)') && str_contains($paginaSablon, '<p class="test-descriere">Descriere Pachet recenzii sablon test, și mult text')
    && !str_contains($paginaSablon, 'data-tab="reviews"')
    && !str_contains($paginaSablon, 'data-tab="write-review"') && !str_contains($paginaSablon, 'Pachetul cu șablon e bun.')
    && !str_contains($paginaSablon, '"aggregateRating"'));
$verifica('produsul obișnuit C (același șablon): recenziile, tab-urile, codurile și aggregateRating ca până acum',
    str_contains($oprit['/produs/' . $slugC], 'data-tab="reviews"') && str_contains($oprit['/produs/' . $slugC], 'Produsul C de test e bun.')
    && str_contains($oprit['/produs/' . $slugC], '<p id="test-coduri-recenzii">' . $aprobateC . '|' . $medieC . '|') && str_contains($oprit['/produs/' . $slugC], '"aggregateRating"')
    && str_contains($oprit['/produs/' . $slugC], '<div class="test-rand-recenzii"><span>') && str_contains($oprit['/produs/' . $slugC], '(' . $aprobateC . ' recenzii)'));
$verifica('cardurile pachetelor fără stele (magazinul, categoria, products_by_template; și pachetele demo), ale produselor cu stele',
    $card($oprit['/magazin'], 'pachet-recenzii-test') !== '' && !$cuStele($card($oprit['/magazin'], 'pachet-recenzii-test'))
    && !$cuStele($card($oprit[$urlCategorie], 'pachet-recenzii-test')) && $card($oprit['/recenzii-pachete-test'], 'pachet-recenzii-sablon-test') !== ''
    && !$cuStele($card($oprit['/recenzii-pachete-test'], 'pachet-recenzii-sablon-test'))
    && $cuStele($card($oprit['/magazin'], $slugC)) && $cuStele($card($oprit[$urlCategorie], $slugC)) && $cuStele($card($oprit['/recenzii-pachete-test'], $slugC)));
// Toate cardurile din magazin: fără stele doar pachetele (și cele demo), celelalte exact ca înainte.
$steleCarduri = static function (string $html): array {
    preg_match_all('#<article class="bv-popular-card(?:(?!</article>).)*?bv-popular-card__name"><a href="/produs/([^"]+)"(?:(?!</article>).)*</article>#s', $html, $m, PREG_SET_ORDER);
    $harta = [];
    foreach ($m as $c) {
        $harta[rawurldecode($c[1])] = str_contains($c[0], 'bv-popular-card__rating');
    }
    return $harta;
};
$slugPachete = array_map($slugDe, array_keys(PacheteProduse::idPachete($db)));
$asteptat = $steleCarduri($implicit['/magazin']);
foreach ($slugPachete as $slugPachet) {
    if (isset($asteptat[$slugPachet])) {
        $asteptat[$slugPachet] = false;
    }
}
$verifica('magazinul: fără stele toate cardurile pachetelor (' . count($slugPachete) . ', și cele demo), restul cardurilor neschimbate',
    count($slugPachete) >= 2 && $steleCarduri($oprit['/magazin']) === $asteptat && count(array_filter($asteptat)) > 5,
    json_encode(array_diff_assoc($steleCarduri($oprit['/magazin']), $asteptat)));
// Produsele similare de pe pagina unui pachet (aceeași categorie): celălalt pachet fără stele (datele și cardul din HTML), C cu ele.
$similare = preg_match('#<script type="application/json" class="similar-products__data">(.*?)</script>#s', $paginaPachet, $m) === 1
    ? array_column((array) json_decode(html_entity_decode($m[1]), true), null, 'id') : [];
$verifica('produsele similare: pachetul fără stele (`fara_recenzii`, 0 recenzii, cardul din HTML fără stele), C cu recenzia lui',
    ($similare[$idPachetSablon]['fara_recenzii'] ?? null) === 1 && ($similare[$idPachetSablon]['reviews_count'] ?? null) === 0
    && !isset($similare[$pC]['fara_recenzii']) && ($similare[$pC]['reviews_count'] ?? null) === $aprobateC
    && str_contains($paginaPachet, "+ (item.fara_recenzii ? '' : '<div class=\"similar-product-card__rating\">")
    && (preg_match('#<article class="similar-product-card">(?:(?!</article>).)*?href="/produs/pachet-recenzii-sablon-test"(?:(?!</article>).)*</article>#s',
        $paginaPachet, $mc) !== 1 || !str_contains($mc[0], 'similar-product-card__rating')),
    json_encode([$similare[$idPachetSablon] ?? null, $similare[$pC] ?? null], JSON_UNESCAPED_UNICODE));
$verifica('API-ul catalogului: pachetul fără numărul și media recenziilor, produsul C cu ele',
    $recenziiApi($oprit['/api/shop/catalog'], $idPachetRec) === [] && $recenziiApi($oprit['/api/shop/catalog'], $pC) !== []
    && $recenziiApi($oprit['/api/shop/catalog'], $pC) !== null);
$recenziiAdmin = $cerere('GET', '/admin/products/reviews?status=all&q=' . rawurlencode('Pachetul de test'), $jarAdmin)['corp'];
$verifica('Produse → Recenzii: recenziile pachetului rămân, cu nota „Pachet: nu se vede pe site”', str_contains($recenziiAdmin, 'Pachetul de test e foarte bun.')
    && str_contains($recenziiAdmin, 'data-recenzie-pachet-ascunsa'));

// Bifată la loc: totul ca la început.
$r = $cerere('POST', '/admin/products/pachete/recenzii', $jarAdmin, $cuSchimbari($formular($cerere('GET', '/admin/products/pachete', $jarAdmin)['corp'],
    'pachete-recenzii-form'), ['recenzii_la_pachete' => '1']));
$db->prepare('DELETE FROM product_reviews WHERE product_id = :p AND user_name = :n')->execute(['p' => $pC, 'n' => 'Client Test']);
$laLoc = $toate();
$diferite = array_keys(array_filter($adrese, static fn (string $cale): bool => $laLoc[$cale] !== $implicit[$cale]));
$verifica('bifată la loc: recenziile pachetelor se văd din nou, paginile exact ca la început', $diferite === [],
    implode(', ', array_map(static fn (int $i): string => $adrese[$i], $diferite)));

// Fără pluginul recenzii: bifa n-are ce face (doar o notă), salvarea refuzată.
$licenta('toate', 'recenzii=oprit');
$listaAdmin = $cerere('GET', '/admin/products/pachete', $jarAdmin)['corp'];
$r = $cerere('POST', '/admin/products/pachete/recenzii', $jarAdmin, $cuSchimbari($campuriRecenzii, ['recenzii_la_pachete' => null]));
$verifica('pluginul recenzii oprit: în locul bifei o notă, salvarea refuzată (setarea rămâne 1)', str_contains($listaAdmin, 'data-pachete-recenzii-nota')
    && !str_contains($listaAdmin, 'name="recenzii_la_pachete"') && $unu("SELECT `value` FROM settings WHERE `key` = 'recenzii_la_pachete'") === '1');
$licenta('toate');
$licentaSchimbata = false;
$db->prepare("UPDATE settings SET `value` = '0' WHERE `key` = 'recenzii_la_pachete'")->execute();

// ── F. Pluginul oprit ──────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== F. Pluginul oprit: totul ca înainte');
$db->prepare('UPDATE products SET bundle_stock_from_components = 1, product_template_id = NULL WHERE id = :id')->execute(['id' => $idPachet]);
$db->prepare('UPDATE products SET product_template_id = :t WHERE id = :id')->execute(['t' => $idSablonProdus, 'id' => $pA]);
$licenta('toate', 'pachete_produse=oprit');
$acasa = $cerere('GET', '/admin', $jarAdmin)['corp'];
$verifica('meniul fără „Pachete produse”; Acasă: toate produsele, fără „Pachete”', !str_contains($acasa, 'href="/admin/products/pachete"')
    && str_contains($acasa, '<span class="adm-mono">' . (int) $unu('SELECT COUNT(*) FROM products WHERE deleted_at IS NULL') . '</span> Produse'));
$paginaRec = $citeste('/produs/pachet-recenzii-test');
$verifica('bifa „Recenziile se pot da și la pachete” debifată, dar fără plugin: n-are efect (pagina cu recenziile și aggregateRating, '
    . 'cardul cu stele, pachetul în formular)', $unu("SELECT `value` FROM settings WHERE `key` = 'recenzii_la_pachete'") === '0'
    && str_contains($paginaRec, 'Pachetul de test e foarte bun.') && str_contains($paginaRec, '"aggregateRating"')
    && $cuStele($card($citeste('/magazin'), 'pachet-recenzii-test')) && $optiune($citeste('/recenzii-pachete-test'), $idPachetRec));
$verifica('paginile pachetelor: 403 („Modulul nu este inclus în abonament”)', $cerere('GET', '/admin/products/pachete', $jarAdmin)['cod'] === 403
    && $cerere('GET', '/admin/products/pachete/' . $idPachet, $jarAdmin)['cod'] === 403);
$produseOprit = $cerere('GET', '/admin/products', $jarAdmin)['corp'];
$verifica('pachetul înapoi în lista Produse (editorul lui de produs), fără „Transformă în pachet”',
    str_contains($produseOprit, 'action="/admin/products/' . $idPachet . '/delete"') && !str_contains($produseOprit, 'pachet-legatura')
    && !str_contains($produseOprit, 'pachete-editor-date'));
$verifica('/admin/products/{id}/edit spre lista produselor, și pentru pachet', $cerere('GET', '/admin/products/' . $idPachet . '/edit', $jarAdmin)['location']
    === '/admin/products#editeaza-' . $idPachet);
$html = $pagina('pachet-test-de-seara');
$verifica('pagina pachetului: fără „Ce conține pachetul”, fără foaia de stil, fără plafonul bifei', !str_contains($html, 'pachet-continut')
    && !str_contains($html, 'pachete-produse.css') && $stocPagina($html) === 'fără plafon');
$html = $pagina($slugDe($pA));
$verifica('{{product_bundles_section}} și sloturile ies goale', str_contains($html, '<div id="test-pachete-produs"></div><p id="test-sloturi-pachete">||||||</p>'));
$verifica('constructorul de șabloane nu mai oferă codul (rămâne doar în HTML-ul șablonului)', !str_contains($cerere('GET', '/admin/products/templates/'
    . $idSablonProdus . '/builder', $jarAdmin)['corp'], '<code class="adm-coduri__sir">{{product_bundles_section}}</code>'));
$licenta('toate');

// ── G. Curățenia ───────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== G. Curățenia');
$puneLaLoc();
$verifica('baza pusă la loc (CHECKSUM TABLE pe toate tabelele)', $sumeBaza() === $sumeInainte,
    implode(', ', array_keys(array_diff_assoc($sumeBaza(), $sumeInainte))));

$scrie('');
$scrie(sprintf('Rezultat: %d trecute, %d eșuate', $trecute, $esuate));
exit($esuate === 0 ? 0 : 1);
