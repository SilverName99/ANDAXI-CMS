<?php

declare(strict_types=1);

/**
 * Testele pluginului `sertar_oferte` (cerut de proprietar pe 2 dec 2026; docs/PLUGINURI.md, „Sertar lateral „Oferte””; poarta
 * G-sertar), cu serverul de dezvoltare, pe baza de test cu datele demo și produse și cadouri inventate:
 *
 *   tools/dev/php.sh tools/dev/test-sertar-oferte.php                 # A–G
 *   tools/dev/php.sh tools/dev/test-sertar-oferte.php --fara-browser  # fără partea F (Chromium)
 *
 * A. Fără server: setările (implicitele, normalizarea, numărul maxim), sumele scurte, ofertele fără loturile BBD.
 * B. Sertarul de până acum (pluginul oprit, oferte_bbd pornit): titlul și butonul de azi, bifa din Setări magazin îl oprește,
 *    caseta din Setări magazin; pluginul pornit cu setările implicite: paginile octet cu octet aceleași (/, /magazin, /cos, o
 *    pagină de produs), bifa veche nu mai contează, caseta din Setări magazin înlocuită de notă.
 * C. Produse → „Sertar oferte”: pagina (administratorul general și rolul magazin), meniul, salvarea fără jeton refuzată, modul
 *    trimis ca listă (salvat „Oferte”, fără avertisment PHP), titlul
 *    și butonul scrise (HTML scăpat pe site), numărul maxim, oprit = fără sertar, jurnalul; fără oferte_bbd, doar produsele cu
 *    preț redus (fără loturile BBD).
 * D. „Cadouri pe praguri”: pragurile crescător, „Mai adaugă X” după coșul vizitatorului, „Deblocat”, linkul spre coș, numele
 *    scăpate; fără cadouri de arătat = fără sertar; fără pluginul cadouri_checkout: modul refuzat la salvare, fără sertar pe site.
 *    Cu cache-ul paginilor: pagina vizitatorului fără coș din cache (pragurile întregi), cea a vizitatorului cu coș făcută acum,
 *    un cadou șters sau oprit din admin și un cadou a cărui perioadă începe sau se termină (fără nicio salvare) nu rămân în paginile
 *    ținute (SertarOferte::cheieCache).
 * E. Pluginul oprit și „se oprește”: sertarul de până acum (oferte_bbd), pagina din admin 403, intrarea din meniu lipsește; în
 *    „se oprește”, bifa sertarului de până acum din nou în Setări magazin și avertismentul pe pagina pluginului;
 *    fără niciunul dintre pluginuri, fără sertar.
 * F. În Chromium (tools/dev/sertar-oferte-browser.cjs), 1366 și 390 px: sertarul se deschide din buton, în ambele moduri,
 *    fără derulare laterală; capturile în $CMS_DEV_DIR/sertar-oferte/ (sau CMS_DEV_CAPTURI_SERTAR).
 * G. Curățenia: baza pusă la loc (CHECKSUM TABLE), licența „toate”, sesiunile, jurnalul PHP fără avertismente noi.
 *
 * Paginile campaniilor fără antet și subsol (Campanii::faraAntetSubsol) ascund sertarul pe aceeași cale (test-campanii.php, cu
 * licența „toate”, deci cu acest plugin pornit). Raportul: $CMS_DEV_DIR/test-sertar-oferte-raport.txt.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
require_once $radacina . '/bootstrap.php';
require_once __DIR__ . '/lib/salvari-admin.php';

use App\Support\BbdSidebarOffers;
use App\Support\Database;
use App\Support\Paths;
use App\Support\ResponseCache;
use App\Support\SertarOferte;

$faraBrowser = in_array('--fara-browser', $argv, true);
$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$fisierRaport = $dosarDev . '/test-sertar-oferte-raport.txt';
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
$scrie('Test pluginul sertar_oferte ANDAXI-CMS — ' . date('Y-m-d H:i:s') . ', PHP ' . PHP_VERSION);

// ── A. Fără server ───────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== A. Regulile, fără server');
$verifica('setările implicite: pornit, „Oferte”, fără texte scrise, 10 produse', SertarOferte::setari([])
    === ['activ' => true, 'mod' => 'oferte', 'titlu' => '', 'buton' => '', 'max' => 10, 'inaltime_desktop' => 0, 'inaltime_telefon' => 0,
        'texte' => array_fill_keys(array_keys(SertarOferte::TEXTE_CADOURI), ''), 'culori' => array_fill_keys(array_keys(SertarOferte::CULORI), '')]);
$verifica('culorile: doar #rrggbb sau #rgb (normalizate), altceva gol; fără culori, fără CSS', SertarOferte::culoare('#ABC') === '#aabbcc'
    && SertarOferte::culoare(' #E11D48 ') === '#e11d48' && SertarOferte::culoare('red') === '' && SertarOferte::culoare('#123;}body{') === ''
    && SertarOferte::culoare('#12345') === '' && SertarOferte::cssCulori(['culori' => []]) === ''
    && SertarOferte::cssCulori(['culori' => ['buton' => 'x;}a{color:red']]) === '');
$verifica('normalizarea: oprit doar cu „0”, modul necunoscut = „Oferte”, maximul între 1 și 24, textele de o linie, tăiate',
    SertarOferte::setari(['sertar_oferte_activ' => '0'])['activ'] === false && SertarOferte::setari(['sertar_oferte_mod' => 'altceva'])['mod'] === 'oferte'
    && SertarOferte::setari(['sertar_oferte_max' => '99'])['max'] === 24 && SertarOferte::setari(['sertar_oferte_max' => '0'])['max'] === 1
    && SertarOferte::setari(['sertar_oferte_max' => '-3'])['max'] === 10
    && SertarOferte::setari(['sertar_oferte_buton' => "Pro\nmo " . str_repeat('x', 50)])['buton'] === mb_substr('Pro mo ' . str_repeat('x', 50), 0, 20));
$verifica('sumele scurte: „200 lei”, „199,90 lei”', SertarOferte::leiScurt(200.0) === '200 lei' && SertarOferte::leiScurt(199.9) === '199,90 lei');

// ── Serverul și baza ─────────────────────────────────────────────────────────────────────────────────────────────────
$port = (int) (getenv('CMS_DEV_PORT') ?: '8701');
$baza = 'http://127.0.0.1:' . $port;
$browser = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
$cerere = static function (string $metoda, string $cale, ?string $jar = null, array $date = []) use ($baza, $browser): array {
    $primite = [];
    $c = curl_init($baza . $cale);
    curl_setopt_array($c, [
        CURLOPT_CUSTOMREQUEST => $metoda, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOPROXY => '*',
        CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['User-Agent: ' . $browser, 'Accept: text/html,application/xhtml+xml,*/*;q=0.8'],
        CURLOPT_HEADERFUNCTION => static function ($c, string $linie) use (&$primite): int {
            if (str_contains($linie, ':')) {
                [$nume, $valoare] = explode(':', $linie, 2);
                $primite[strtolower(trim($nume))] = trim($valoare);
            }
            return strlen($linie);
        },
    ]);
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
    return ['cod' => $cod, 'antete' => $primite, 'corp' => $corp];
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
    $valoare = $stmt->fetchColumn();
    return $valoare === false || $valoare === null ? '' : (string) $valoare;
};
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
$fisierErori = $dosarDev . '/php-erori.log';
$pozitieErori = is_file($fisierErori) ? (int) filesize($fisierErori) : 0;
$parolaAdmin = trim((string) @file_get_contents($dosarDev . '/admin-parola.txt'));
$adminEmail = (string) (getenv('CMS_DEV_ADMIN_EMAIL') ?: 'admin@exemplu.ro');
$jarAdmin = $dosarDev . '/test-sertar-admin-' . getmypid() . '.txt';
$jarMagazin = $dosarDev . '/test-sertar-magazin-' . getmypid() . '.txt';
$jar = $dosarDev . '/test-sertar-vizitator-' . getmypid() . '.txt';
$licentaSchimbata = false;
$puneLaLoc = static function () use (&$licentaSchimbata, $db, $tabeleBaza, $instantaneu, $radacina, $jarAdmin, $jarMagazin, $jar,
    $sesiuniInainte, $amPornitServerul): void {
    if ($licentaSchimbata) {
        exec(escapeshellarg($radacina . '/tools/dev/php.sh') . ' ' . escapeshellarg($radacina . '/tools/dev/licenta.php') . ' toate >/dev/null 2>&1');
        $licentaSchimbata = false;
    }
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
    salvari_pune_la_loc($db, $tabeleBaza, $instantaneu);
    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    ResponseCache::purgePageCache();
    foreach (array_diff(glob(Paths::stocare('sessions') . '/sess_*') ?: [], $sesiuniInainte) as $sesiune) {
        @unlink($sesiune);
    }
    @unlink($jarAdmin);
    @unlink($jarMagazin);
    @unlink($jar);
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
    ResponseCache::purgePageCache();
};
$csrf = static fn (string $html): string => preg_match('/name="_csrf" value="([^"]+)"/', $html, $m) === 1 ? $m[1] : '';
// Sertarul din pagină: null = nu e; altfel titlul, butonul, numărul de produse, rândurile de prag și HTML-ul lui.
$sertar = static function (string $html): ?array {
    if (preg_match('#<aside class="bv-bbd-sidebar" data-bv-bbd-sidebar>.*?</aside>#s', $html, $m) !== 1) {
        return null;
    }
    preg_match('#<h3>(.*?)</h3>#s', $m[0], $titlu);
    preg_match('#data-bv-bbd-sidebar-handle\s*><span>(.*?)</span>#s', $m[0], $buton);
    preg_match_all('#<strong>([^<]*)</strong>\s*<span data-sertar-lipsa>([^<]*)</span>#', $m[0], $praguri, PREG_SET_ORDER);
    return ['titlu' => $titlu[1] ?? '', 'buton' => $buton[1] ?? '', 'produse' => substr_count($m[0], 'class="bv-bbd-sidebar__item"'),
        'praguri' => array_map(static fn (array $p): string => html_entity_decode($p[1] . ' | ' . $p[2], ENT_QUOTES, 'UTF-8'), $praguri),
        'html' => $m[0]];
};
// Ce se schimbă de la o cerere la alta (jetoanele, clipa deschiderii formularului de recenzie, capcana anti-robot).
$normal = static fn (string $html): string => (string) preg_replace(['/"_csrf" value="[^"]*"/', '/name="jeton" value="[^"]*"/',
    '/name="review_opened_at" value="\d+"/'], '', $html);

if (!$licenta('toate')) {
    $scrie('EROARE: licența „toate” nu s-a pus');
    exit(1);
}
$licentaSchimbata = false;
foreach (['shipping_fixed_enabled' => '0', 'fan_live_tariff_enabled' => '0', 'shipping_free_province' => '500', 'shipping_free_bucharest' => '500',
    'erp_enabled' => '0', 'erp_stock_enabled' => '0', 'cache_pages_enabled' => '0', 'store_bbd_sidebar_enabled' => '1',
    // Fereastra de bun venit a site-ului demo ar acoperi butonul sertarului în Chromium.
    'welcome_popup_enabled' => '0'] as $cheie => $valoare) {
    $setare($cheie, $valoare);
}
// Produsele testului: unul cu preț redus și unul doar cu un lot BBD (fără reducere), cele mai noi (sertarul ia întâi produsele noi).
$ins = $db->prepare('INSERT INTO products (name, slug, sku, price, sale_price, is_active, out_of_stock, stock, short_description, bbd_enabled,
    bbd_entries_json, vat_percent, vat_included) VALUES (:n, :s, :k, :p, :sp, 1, 0, 10, :d, :b, :j, 21, 1)');
$ins->execute(['n' => 'Ceai demo la reducere', 's' => 'ceai-demo-la-reducere-sertar', 'k' => 'DEMO-SERTAR-RED', 'p' => 50.0, 'sp' => 40.0,
    'd' => 'Ceai demo', 'b' => 0, 'j' => null]);
$pRedus = (int) $db->lastInsertId();
$ins->execute(['n' => 'Miere demo lot BBD', 's' => 'miere-demo-lot-bbd-sertar', 'k' => 'DEMO-SERTAR-BBD', 'p' => 30.0, 'sp' => null,
    'd' => 'Miere demo', 'b' => 1, 'j' => json_encode([['date' => date('Y-m-d', time() + 40 * 86400), 'lot' => 'L1', 'reduced_price' => 20, 'stock' => 5]])]);
$pBbd = (int) $db->lastInsertId();
$idsOferte = static fn (array $oferte): array => array_map(static fn (array $o): int => (int) $o['id'], $oferte);
$verifica('ofertele: produsul cu preț redus și lotul BBD; fără BBD (pluginul sertar_oferte fără oferte_bbd), doar cel cu preț redus',
    in_array($pRedus, $idsOferte(BbdSidebarOffers::load($db, 24)), true) && in_array($pBbd, $idsOferte(BbdSidebarOffers::load($db, 24)), true)
    && in_array($pRedus, $idsOferte(BbdSidebarOffers::load($db, 24, false)), true) && !in_array($pBbd, $idsOferte(BbdSidebarOffers::load($db, 24, false)), true));
$slugProdus = $unu('SELECT slug FROM products WHERE id = :id', ['id' => $pRedus]);

// ── B. Sertarul de până acum și pluginul cu setările implicite ──────────────────────────────────────────────────────────
$scrie('');
$scrie('== B. Sertarul de până acum (oferte_bbd) și pluginul pornit cu setările implicite: octet cu octet la fel');
$pagini = ['/', '/magazin', '/cos', '/produs/' . $slugProdus];
$licenta('toate', 'sertar_oferte=oprit');
$vechi = [];
foreach ($pagini as $cale) {
    $vechi[$cale] = $normal($cerere('GET', $cale)['corp']);
}
$s = $sertar($vechi['/']);
$verifica('pluginul oprit, oferte_bbd pornit: sertarul de până acum („Produse cu preț redus”, butonul „Oferte”, cu oferta și lotul BBD)',
    $s !== null && $s['titlu'] === 'Produse cu preț redus' && $s['buton'] === 'Oferte' && str_contains($s['html'], 'Ceai demo la reducere')
    && str_contains($s['html'], 'Miere demo lot BBD') && str_contains($s['html'], 'aria-label="Deschide ofertele BBD"'), json_encode($s));
$setare('store_bbd_sidebar_enabled', '0');
$verifica('pluginul oprit: bifa din Setări magazin oprește sertarul (ca până acum)', $sertar($cerere('GET', '/')['corp']) === null);
$r = $cerere('POST', '/admin/login', $jarAdmin, ['email' => $adminEmail, 'password' => $parolaAdmin]);
$setariMagazin = $cerere('GET', '/admin/settings/store', $jarAdmin)['corp'];
$verifica('pluginul oprit: caseta „Sertar lateral „Oferte”” din Setări magazin, cu bifa ei, fără notă; fără intrarea „Sertar oferte”',
    str_contains($setariMagazin, 'name="store_bbd_sidebar_enabled"') && !str_contains($setariMagazin, 'data-sertar-oferte-nota')
    && !str_contains($setariMagazin, 'href="/admin/products/sertar-oferte"'), '');
$setare('store_bbd_sidebar_enabled', '1');
$licenta('toate');
$identice = [];
foreach ($pagini as $cale) {
    // Singura diferență: stilul sertarului cu pluginul pornit (lista derulabilă și pe calculator).
    $nou = str_replace("<style>" . SertarOferte::cssBaza() . "</style>\n    ", '', $normal($cerere('GET', $cale)['corp']));
    if ($nou !== $vechi[$cale]) {
        $identice[] = $cale;
        file_put_contents($dosarDev . '/test-sertar-' . md5($cale) . '-vechi.html', $vechi[$cale]);
        file_put_contents($dosarDev . '/test-sertar-' . md5($cale) . '-nou.html', $nou);
    }
}
$verifica('pluginul pornit, setările implicite: ' . implode(', ', $pagini) . ' octet cu octet ca sertarul de până acum (în afară de stilul listei derulabile)', $identice === [],
    'diferite: ' . implode(', ', $identice));
$setare('store_bbd_sidebar_enabled', '0');
$verifica('pluginul pornit: bifa veche din Setări magazin nu mai contează (sertarul rămâne)', $sertar($cerere('GET', '/')['corp']) !== null);
$setariMagazin = $cerere('GET', '/admin/settings/store', $jarAdmin)['corp'];
$setare('store_bbd_sidebar_enabled', '1');
$verifica('pluginul pornit: în Setări magazin, nota cu linkul spre Produse → Sertar oferte în locul bifei', str_contains($setariMagazin, 'data-sertar-oferte-nota')
    && str_contains($setariMagazin, 'href="/admin/products/sertar-oferte"') && !str_contains($setariMagazin, 'name="store_bbd_sidebar_enabled"'), '');

// ── C. Produse → „Sertar oferte” ──────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== C. Produse → „Sertar oferte”');
$pagina = $cerere('GET', '/admin/products/sertar-oferte', $jarAdmin);
$verifica('pagina: 200, intrarea din meniu, bifa, cele două conținuturi, titlul, butonul, maximul (10)', $pagina['cod'] === 200
    && str_contains($pagina['corp'], 'href="/admin/products/sertar-oferte"') && str_contains($pagina['corp'], 'name="activ" value="1" checked')
    && str_contains($pagina['corp'], 'name="mod" value="oferte" checked') && str_contains($pagina['corp'], 'name="mod" value="cadouri"')
    && str_contains($pagina['corp'], 'name="titlu"') && str_contains($pagina['corp'], 'name="buton"') && str_contains($pagina['corp'], 'name="max" min="1" max="24" step="1" value="10"')
    && !str_contains($pagina['corp'], 'id="sertar-oferte-se-opreste"'),
    (string) $pagina['cod']);
$cerere('POST', '/admin/login', $jarMagazin, ['email' => 'magazin@exemplu.ro', 'password' => $parolaAdmin]);
$verifica('rolul magazin are pagina (e sub Produse)', $cerere('GET', '/admin/products/sertar-oferte', $jarMagazin)['cod'] === 200);
$salveaza = static function (array $date, ?string $jarCine = null) use ($cerere, $jarAdmin, $csrf): array {
    $jarCine ??= $jarAdmin;
    $jeton = $csrf($cerere('GET', '/admin/products/sertar-oferte', $jarCine)['corp']);
    return $cerere('POST', '/admin/products/sertar-oferte', $jarCine, ['_csrf' => $jeton] + $date);
};
$r = $cerere('POST', '/admin/products/sertar-oferte', $jarAdmin, ['_csrf' => '', 'activ' => '1', 'mod' => 'oferte', 'titlu' => 'Fără jeton', 'max' => '3']);
$verifica('salvarea fără jetonul formularului: refuzată, nimic scris', $r['cod'] === 302 && $unu("SELECT COUNT(*) FROM settings WHERE `key` LIKE 'sertar\\_oferte\\_%'") === '0');
$r = $salveaza(['activ' => '1', 'mod' => 'oferte', 'titlu' => 'Reduceri <b>demo</b> & "altele"', 'buton' => '<i>Promo</i>', 'max' => '2']);
$s = $sertar($cerere('GET', '/')['corp']);
$verifica('titlul și butonul scrise, scăpate pe site; cel mult 2 produse; jurnalul adminilor', $r['cod'] === 302 && $s !== null
    && $s['titlu'] === 'Reduceri &lt;b&gt;demo&lt;/b&gt; &amp; &quot;altele&quot;' && $s['buton'] === '&lt;i&gt;Promo&lt;/i&gt;' && $s['produse'] === 2
    && (int) $unu("SELECT COUNT(*) FROM admin_activity_log WHERE action = 'sertar_oferte_salvat'") >= 1, json_encode($s ? array_diff_key($s, ['html' => 1]) : null));
$r = $salveaza(['mod' => 'oferte', 'titlu' => '', 'buton' => '', 'max' => '10']);
$verifica('fără bifa „Afișează”: niciun sertar pe site', $r['cod'] === 302 && $sertar($cerere('GET', '/')['corp']) === null
    && $unu("SELECT `value` FROM settings WHERE `key` = 'sertar_oferte_activ'") === '0');
$pozitieJurnalC = is_file($fisierErori) ? (int) filesize($fisierErori) : 0;
$r = $salveaza(['activ' => '1', 'mod' => ['cadouri'], 'max' => '10']);
clearstatcache();
$jurnalC = is_file($fisierErori) ? (string) file_get_contents($fisierErori, false, null, $pozitieJurnalC) : '';
$verifica('modul trimis ca listă (mod[]=…): salvat ca „Oferte”, fără avertisment PHP', $r['cod'] === 302
    && $unu("SELECT `value` FROM settings WHERE `key` = 'sertar_oferte_mod'") === 'oferte' && !preg_match('/PHP (Warning|Notice)/', $jurnalC),
    mb_substr($jurnalC, 0, 600));
$r = $salveaza(['activ' => '1', 'mod' => 'oferte', 'titlu' => 'Produse cu preț redus', 'buton' => 'Oferte', 'max' => '10']);
$verifica('textele scrise exact ca implicitele se țin goale (urmează implicitul modului)', $unu("SELECT CONCAT(`value`, '|') FROM settings WHERE `key` = 'sertar_oferte_titlu'") === '|'
    && $unu("SELECT CONCAT(`value`, '|') FROM settings WHERE `key` = 'sertar_oferte_max'") === '|');
$licenta('toate', 'oferte_bbd=oprit');
$s = $sertar($cerere('GET', '/')['corp']);
$verifica('fără pluginul oferte_bbd: sertarul pluginului, doar cu produsele cu preț redus (lotul BBD lipsește, nici în eticheta butonului)', $s !== null
    && str_contains($s['html'], 'Ceai demo la reducere') && !str_contains($s['html'], 'Miere demo lot BBD')
    && str_contains($s['html'], 'aria-label="Deschide ofertele"'), json_encode($s ? array_diff_key($s, ['html' => 1]) : null));
$pagina = $cerere('GET', '/admin/products/sertar-oferte', $jarAdmin)['corp'];
$verifica('fără oferte_bbd, pagina nu pomenește loturile BBD', !preg_match('/\bBBD\b/u', strip_tags($pagina)));
$licenta('toate');

// ── D. „Cadouri pe praguri” ───────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== D. „Cadouri pe praguri”');
$pCos = (int) $unu("SELECT id FROM products WHERE deleted_at IS NULL AND is_active = 1 AND out_of_stock = 0 AND slug <> '' AND COALESCE(bbd_enabled, 0) = 0
    AND (sale_price IS NULL OR sale_price <= 0) AND COALESCE(preorder_enabled, 0) = 0 ORDER BY id LIMIT 1");
$db->prepare('UPDATE products SET price = 50.00, sale_price = NULL, vat_percent = 21, vat_included = 1, free_shipping = 0 WHERE id = :id')->execute(['id' => $pCos]);
$insCadou = $db->prepare('INSERT INTO cadouri (nume, descriere, prag, activ, ordine) VALUES (:n, :d, :p, 1, :o)');
$insContinut = $db->prepare('INSERT INTO cadouri_continut (cadou_id, product_id, cantitate, ordine) VALUES (:c, :p, 1, 0)');
$cadouNou = static function (string $nume, float $prag, int $ordine) use ($insCadou, $insContinut, $db, $pRedus): int {
    $insCadou->execute(['n' => $nume, 'd' => 'Un cadou demo', 'p' => $prag, 'o' => $ordine]);
    $id = (int) $db->lastInsertId();
    $insContinut->execute(['c' => $id, 'p' => $pRedus]);
    return $id;
};
$g1 = $cadouNou('Ceai demo <cadou>', 200.0, 1);
$g2 = $cadouNou('Cană demo', 50.0, 2);
$g3 = $cadouNou('Set demo', 200.0, 3);
$pagina = $cerere('GET', '/admin/products/sertar-oferte', $jarAdmin)['corp'];
$verifica('cu pluginul cadouri_checkout, „Cadouri pe praguri” se poate alege', preg_match('#name="mod" value="cadouri"(?![^>]*disabled)#', $pagina) === 1);
$r = $salveaza(['activ' => '1', 'mod' => 'cadouri', 'titlu' => '', 'buton' => '', 'max' => '10']);
@unlink($jar);
$s = $sertar($cerere('GET', '/', $jar)['corp']);
$verifica('coșul gol: „Cadouri la comandă”, butonul „Cadouri”, pragurile crescător, cu cât mai lipsește', $r['cod'] === 302 && $s !== null
    && $s['titlu'] === 'Cadouri la comandă' && $s['buton'] === 'Cadouri'
    && $s['praguri'] === ['Peste 50 lei | Mai adaugă 50,00 lei', 'Peste 200 lei | Mai adaugă 200,00 lei'] && str_contains($s['html'], 'aria-label="Deschide cadourile"'),
    json_encode($s ? array_diff_key($s, ['html' => 1]) : null, JSON_UNESCAPED_UNICODE));
$verifica('cadourile sub pragul lor (cele de 200 lei împreună), numele scăpate, linkurile spre coș și „Vezi coșul”', $s !== null
    && preg_match('#data-sertar-prag="50.00".*Cană demo.*data-sertar-prag="200.00".*Ceai demo &lt;cadou&gt;.*Set demo.*Vezi coșul#s', $s['html']) === 1
    && substr_count($s['html'], 'href="/cos#cadouri"') === 4 && !str_contains($s['html'], '<cadou>'));
$cerere('POST', '/cos/adauga/' . $pCos, $jar, ['quantity' => '2']); // 100 lei
$s = $sertar($cerere('GET', '/', $jar)['corp']);
$verifica('coșul de 100 lei: pragul de 50 „Deblocat”, la 200 „Mai adaugă 100,00 lei”', $s !== null
    && $s['praguri'] === ['Peste 50 lei | Deblocat: îl alegi în coș', 'Peste 200 lei | Mai adaugă 100,00 lei'],
    json_encode($s ? $s['praguri'] : null, JSON_UNESCAPED_UNICODE));
$salveaza(['activ' => '1', 'mod' => 'cadouri', 'max' => '10', 'inaltime_desktop' => '55', 'inaltime_telefon' => '999',
    'text_prag' => 'De la {suma} <b>', 'text_lipsa' => 'Încă {suma}', 'text_deblocat' => 'Gata', 'text_cos' => 'Spre coș', 'text_fara_descriere' => '']);
$corp = $cerere('GET', '/', $jar)['corp'];
$s = $sertar($corp);
$verifica('textele scrise (scăpate, cu {suma}) și înălțimile (55% pe calculator, 999 → 100% pe telefon) apar pe site', $s !== null
    && $s['praguri'] === ['De la 50 lei <b> | Gata', 'De la 200 lei <b> | Încă 100,00 lei'] && str_contains($s['html'], 'De la 50 lei &lt;b&gt;')
    && !str_contains($s['html'], 'lei <b>') && str_contains($s['html'], 'Spre coș')
    && str_contains($corp, 'height:55vh;') && str_contains($corp, 'height:100vh;') && $unu("SELECT `value` FROM settings WHERE `key` = 'sertar_oferte_text_fara_descriere'") === '',
    json_encode($s ? $s['praguri'] : null, JSON_UNESCAPED_UNICODE));
$salveaza(['activ' => '1', 'mod' => 'cadouri', 'max' => '10', 'inaltime_desktop' => '55', 'inaltime_telefon' => '999',
    'text_prag' => 'De la {suma} <b>', 'text_lipsa' => 'Încă {suma}', 'text_deblocat' => 'Gata', 'text_cos' => 'Spre coș', 'text_fara_descriere' => '',
    'culoare_buton' => '#E11D48', 'culoare_buton_text' => '#ff0', 'culoare_cos' => 'red;}body{display:none', 'culoare_cos_text' => '#FFFFFF']);
$corp = $cerere('GET', '/', $jar)['corp'];
$verifica('culorile scrise apar pe site (butonul de pe margine: fundal și text), cele nevalide sau implicite nu', str_contains($corp,
    '.bv-bbd-sidebar .bv-bbd-sidebar__handle{background:#e11d48 !important;color:#ffff00 !important;}')
    && !str_contains($corp, '.bv-bbd-sidebar .bv-sertar-cadouri__cos a{') && !str_contains($corp, 'body{display:none')
    && $unu("SELECT `value` FROM settings WHERE `key` = 'sertar_oferte_culoare_cos'") === ''
    && $unu("SELECT `value` FROM settings WHERE `key` = 'sertar_oferte_culoare_cos_text'") === ''
    && $unu("SELECT `value` FROM settings WHERE `key` = 'sertar_oferte_culoare_buton'") === '#e11d48',
    preg_match('#<style>[^<]*</style>\s*<aside class="bv-bbd-sidebar"#', $corp, $m) === 1 ? substr($m[0], 0, 900) : 'fără stil');
$pagina = $cerere('GET', '/admin/products/sertar-oferte', $jarAdmin)['corp'];
$verifica('pagina din admin arată culorile salvate (gol = implicitul în pătrățel)', str_contains($pagina, 'name="culoare_buton" maxlength="7" value="#e11d48"')
    && str_contains($pagina, 'name="culoare_cos" maxlength="7" value="" placeholder="#2b8a57"')
    && str_contains($pagina, 'data-sertar-culoare="sertar-culoare-cos" data-implicit="#2b8a57" value="#2b8a57"'), '');
$verifica('pagina din admin arată textele și înălțimile salvate', str_contains($pagina, 'name="inaltime_desktop" min="30" max="100" step="1" value="55"')
    && str_contains($pagina, 'value="Încă {suma}"') && str_contains($pagina, 'placeholder="Vezi coșul"'), '');
$salveaza(['activ' => '1', 'mod' => 'cadouri', 'max' => '10', 'inaltime_desktop' => 'abc', 'text_prag' => 'Peste {suma}']);
$corp = $cerere('GET', '/', $jar)['corp'];
$verifica('înălțime nevalidă = cea de până acum; textul scris exact ca implicitul rămâne gol', !str_contains($corp, 'height:55vh')
    && $unu("SELECT `value` FROM settings WHERE `key` = 'sertar_oferte_text_prag'") === ''
    && $unu("SELECT `value` FROM settings WHERE `key` = 'sertar_oferte_inaltime_desktop'") === '');
$salveaza(['activ' => '1', 'mod' => 'cadouri', 'max' => '2']);
$s = $sertar($cerere('GET', '/', $jar)['corp']);
$verifica('maximul (2) se aplică și cadourilor', $s !== null && $s['produse'] === 2);
$db->exec('UPDATE cadouri SET activ = 0');
$verifica('niciun cadou de arătat: niciun sertar', $sertar($cerere('GET', '/', $jar)['corp']) === null);
$db->exec('UPDATE cadouri SET activ = 1');
$licenta('toate', 'cadouri_checkout=oprit');
$verifica('fără pluginul cadouri_checkout: modul ales „Cadouri” = niciun sertar pe site', $sertar($cerere('GET', '/', $jar)['corp']) === null);
$pagina = $cerere('GET', '/admin/products/sertar-oferte', $jarAdmin)['corp'];
$r = $salveaza(['activ' => '1', 'mod' => 'cadouri', 'max' => '10']);
$verifica('fără pluginul cadouri_checkout: avertismentul, „Cadouri pe praguri” dezactivat, salvarea lui refuzată',
    str_contains($pagina, 'Sertarul nu apare pe site') && preg_match('#name="mod" value="cadouri"[^>]*disabled#', $pagina) === 1
    && str_contains($cerere('GET', '/admin/products/sertar-oferte', $jarAdmin)['corp'], 'doar cu pluginul Cadouri în Checkout pornit'), '');
$licenta('toate');
// Cache-ul paginilor (cel extins, implicit pe /, /magazin, /produs/*): paginile vizitatorilor fără coș se țin cu sertarul
// cadourilor, deci un cadou schimbat sau șters din Marketing → Cadouri golește cache-ul (altfel sertarul l-ar arăta până la TTL).
$salveaza(['activ' => '1', 'mod' => 'cadouri', 'max' => '10']);
$setare('cache_pagini_extins', '1');
$cerere('GET', '/');
$r = $cerere('GET', '/');
$s = $sertar($r['corp']);
$verifica('cache: pagina vizitatorului fără coș vine din cache (HIT), cu sertarul cadourilor și pragurile întregi',
    ($r['antete']['x-page-cache'] ?? '') === 'HIT' && $s !== null && str_contains($s['html'], 'Set demo')
    && $s['praguri'] === ['Peste 50 lei | Mai adaugă 50,00 lei', 'Peste 200 lei | Mai adaugă 200,00 lei'],
    ($r['antete']['x-page-cache'] ?? '-') . ' ' . json_encode($s ? $s['praguri'] : null, JSON_UNESCAPED_UNICODE));
$cerere('GET', '/cos', $jar); // coșul vizitatorului (100 lei): pagina lui nu vine din cache
$r = $cerere('GET', '/', $jar);
$verifica('cache: vizitatorul cu produse în coș primește pagina făcută acum, cu pragurile după coșul lui',
    ($r['antete']['x-page-cache'] ?? '') === '' && ($sertar($r['corp'])['praguri'][1] ?? '') === 'Peste 200 lei | Mai adaugă 100,00 lei',
    ($r['antete']['x-page-cache'] ?? '-') . ' ' . json_encode($sertar($r['corp'])['praguri'] ?? null, JSON_UNESCAPED_UNICODE));
$r = $cerere('POST', '/admin/cadouri/' . $g3 . '/sterge', $jarAdmin, ['_csrf' => $csrf($cerere('GET', '/admin/cadouri', $jarAdmin)['corp'])]);
$s = $sertar($cerere('GET', '/')['corp']);
$verifica('cache: un cadou șters din admin dispare din sertarul paginilor ținute în cache', $r['cod'] === 302 && $s !== null
    && !str_contains($s['html'], 'Set demo') && str_contains($s['html'], 'Cană demo'), $s !== null ? 'cadoul încă în sertar' : 'fără sertar');
$cerere('GET', '/');
$listaCadouri = $cerere('GET', '/admin/cadouri/' . $g2, $jarAdmin)['corp'];
$r = $cerere('POST', '/admin/cadouri/salveaza', $jarAdmin, ['_csrf' => $csrf($listaCadouri), 'id' => (string) $g2, 'nume' => 'Cană demo',
    'prag' => '50', 'ordine' => '2', 'continut_tip' => ['produs'], 'continut_produs' => [(string) $pRedus], 'continut_cantitate' => ['1']]);
$s = $sertar($cerere('GET', '/')['corp']);
$verifica('cache: un cadou oprit din editor (fără bifa „Activ”) dispare din sertarul paginilor ținute în cache', $r['cod'] === 302
    && $unu('SELECT activ FROM cadouri WHERE id = :id', ['id' => $g2]) === '0' && $s !== null && !str_contains($s['html'], 'Cană demo'),
    $r['cod'] . ' ' . ($s !== null ? 'cadoul încă în sertar' : 'fără sertar'));
$db->prepare('UPDATE cadouri SET activ = 1 WHERE id = :id')->execute(['id' => $g2]);
$g3 = $cadouNou('Set demo', 200.0, 3);
// Perioada unui cadou începe sau se termină fără nicio salvare din admin (deci fără golirea cache-ului): aici scrisă direct în bază,
// ca trecerea timpului. Cheia paginilor are cadourile în perioadă acum, deci pagina din cache nu mai arată un cadou încheiat.
$cerere('GET', '/');
$r = $cerere('GET', '/');
$verifica('cache: pagina cu cele trei cadouri vine din cache', ($r['antete']['x-page-cache'] ?? '') === 'HIT'
    && str_contains($sertar($r['corp'])['html'] ?? '', 'Ceai demo &lt;cadou&gt;'), $r['antete']['x-page-cache'] ?? '-');
$perioada = $db->prepare('UPDATE cadouri SET valabil_de = :de, valabil_pana = :pana WHERE id = :id');
$perioada->execute(['de' => null, 'pana' => date('Y-m-d H:i:s', time() - 60), 'id' => $g1]);
$verifica('cache: un cadou a cărui perioadă s-a încheiat dispare din sertarul paginilor ținute în cache',
    !str_contains($sertar($cerere('GET', '/')['corp'])['html'] ?? '', 'Ceai demo &lt;cadou&gt;'));
$perioada->execute(['de' => date('Y-m-d H:i:s', time() + 86400), 'pana' => null, 'id' => $g1]);
ResponseCache::purgePageCache();
$cerere('GET', '/');
$r = $cerere('GET', '/');
$verifica('cache: un cadou care începe mâine nu e în pagina din cache', ($r['antete']['x-page-cache'] ?? '') === 'HIT'
    && !str_contains($sertar($r['corp'])['html'] ?? '', 'Ceai demo &lt;cadou&gt;'), $r['antete']['x-page-cache'] ?? '-');
$perioada->execute(['de' => date('Y-m-d H:i:s', time() - 60), 'pana' => null, 'id' => $g1]);
$verifica('cache: un cadou a cărui perioadă a început apare în sertarul paginilor ținute în cache',
    str_contains($sertar($cerere('GET', '/')['corp'])['html'] ?? '', 'Ceai demo &lt;cadou&gt;'));
$perioada->execute(['de' => null, 'pana' => null, 'id' => $g1]);
$verifica('cheia cache-ului: partea sertarului e goală în afara modului „Cadouri pe praguri” (cheia de dinainte), altfel cadourile în perioadă',
    SertarOferte::cheieCache(['sertar_oferte_mod' => 'oferte']) === '' && SertarOferte::cheieCache(['sertar_oferte_mod' => 'cadouri', 'sertar_oferte_activ' => '0']) === ''
    && SertarOferte::cheieCache(['sertar_oferte_mod' => 'cadouri']) === '|sertar-cadouri:' . implode(',', array_map(static fn (array $c): int => (int) $c['id'],
        \App\Support\CadouriCheckout::deArata($db))), SertarOferte::cheieCache(['sertar_oferte_mod' => 'cadouri']));
$setare('cache_pagini_extins', '0');

// ── F. Chromium (înaintea părții E: are nevoie de ambele moduri pornite) ────────────────────────────────────────────────
if (!$faraBrowser) {
    $scrie('');
    $scrie('== F. În Chromium (desktop 1366 px, telefon 390 px)');
    $dosarCapturi = (string) (getenv('CMS_DEV_CAPTURI_SERTAR') ?: $dosarDev . '/sertar-oferte');
    @mkdir($dosarCapturi, 0775, true);
    $db->prepare("UPDATE cadouri SET nume = 'Ceai demo cadou' WHERE id = :id")->execute(['id' => $g1]);
    foreach (['oferte', 'cadouri'] as $mod) {
        // În modul cadourilor: înălțimea aleasă (30% pe calculator, 45% pe telefon) și textele scrise, ca lista să se deruleze.
        $cuInaltime = $mod === 'cadouri';
        $salveaza(['activ' => '1', 'mod' => $mod, 'max' => '6'] + ($cuInaltime ? ['inaltime_desktop' => '30', 'inaltime_telefon' => '45',
            'text_deblocat' => 'Gata: alege-l în coș', 'text_lipsa' => 'Încă {suma}', 'culoare_buton' => '#7c3aed', 'culoare_buton_text' => '#fde68a',
            'culoare_cos' => '#e11d48', 'culoare_cos_text' => '#ffffff'] : []));
        $env = ['CMS_DEV_URL=' . $baza, 'CMS_DEV_MOD=' . $mod, 'CMS_DEV_PRODUS_COS=' . $pCos, 'CMS_DEV_CAPTURI=' . $dosarCapturi, 'NO_PROXY=*', 'no_proxy=*'];
        if ($cuInaltime) {
            array_push($env, 'CMS_DEV_INALTIME_DESKTOP=30', 'CMS_DEV_INALTIME_TELEFON=45', 'CMS_DEV_DEBLOCAT=Gata: alege-l în coș', 'CMS_DEV_LIPSA=Încă 100,00 lei',
                'CMS_DEV_CULORI=rgb(124, 58, 237)|rgb(253, 230, 138)|rgb(225, 29, 72)|rgb(255, 255, 255)');
        }
        $iesire = [];
        exec('env -u http_proxy -u https_proxy -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u all_proxy ' . implode(' ', array_map('escapeshellarg', $env))
            . ' node ' . escapeshellarg(__DIR__ . '/sertar-oferte-browser.cjs') . ' 2>&1', $iesire, $codNode);
        $rezultate = json_decode((string) end($iesire), true);
        if (!is_array($rezultate) || $rezultate === []) {
            $verifica('Chromium a rulat (' . $mod . ')', false, 'cod ' . $codNode . ': ' . implode("\n", array_slice($iesire, -15)));
        } else {
            foreach ($rezultate as $rezultat) {
                $verifica((string) $rezultat['eticheta'], (bool) $rezultat['ok'], (string) $rezultat['detalii']);
            }
        }
    }
    $scrie('  INFO  capturile: ' . $dosarCapturi);
}

// ── E. Pluginul oprit și „se oprește” ────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== E. Pluginul oprit și „se oprește”');
$salveaza(['mod' => 'oferte', 'max' => '10']); // oprit din setări: pluginul oprit nu le mai citește
$licenta('toate', 'sertar_oferte=oprit');
$s = $sertar($cerere('GET', '/')['corp']);
$verifica('oprit: sertarul de până acum (oferte_bbd, bifa veche), oricare ar fi setările pluginului', $s !== null && $s['titlu'] === 'Produse cu preț redus'
    && $s['buton'] === 'Oferte' && str_contains($s['html'], 'Miere demo lot BBD'));
$verifica('oprit: pagina din admin 403, fără intrarea din meniu', $cerere('GET', '/admin/products/sertar-oferte', $jarAdmin)['cod'] === 403
    && !str_contains($cerere('GET', '/admin', $jarAdmin)['corp'], 'href="/admin/products/sertar-oferte"'));
$verifica('oprit: salvarea din admin refuzată (403)', $salveaza(['activ' => '1', 'mod' => 'oferte'])['cod'] === 403);
$licenta('toate', 'sertar_oferte=se_opreste');
$s = $sertar($cerere('GET', '/')['corp']);
$verifica('„se oprește”: sertarul de până acum (nimic nou al pluginului)', $s !== null && $s['titlu'] === 'Produse cu preț redus');
// Cât sertarul de pe site e cel de până acum, bifa lui din Setări magazin e din nou a lui (nu nota spre pagina pluginului, ale cărei
// setări nu se mai aplică), iar pagina pluginului spune asta.
$setariMagazin = $cerere('GET', '/admin/settings/store', $jarAdmin)['corp'];
$pagina = $cerere('GET', '/admin/products/sertar-oferte', $jarAdmin)['corp'];
$verifica('„se oprește”: în Setări magazin bifa sertarului de până acum (fără nota), iar pagina pluginului avertizează',
    str_contains($setariMagazin, 'name="store_bbd_sidebar_enabled"') && !str_contains($setariMagazin, 'data-sertar-oferte-nota')
    && str_contains($pagina, 'id="sertar-oferte-se-opreste"'), '');
$licenta('toate', 'sertar_oferte=oprit', 'oferte_bbd=oprit');
$verifica('fără niciunul dintre pluginuri: fără sertar', $sertar($cerere('GET', '/')['corp']) === null);
$licenta('toate');

// ── G. Curățenia ───────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== G. Curățenia');
$puneLaLoc();
$verifica('baza pusă la loc: CHECKSUM TABLE identic pe fiecare tabel', $sumeBaza() === $sumeInainte,
    implode(', ', array_keys(array_diff_assoc($sumeBaza(), $sumeInainte))));
clearstatcache();
$eroriNoi = is_file($fisierErori) ? (string) file_get_contents($fisierErori, false, null, $pozitieErori) : '';
$verifica('jurnalul PHP fără avertismente sau erori noi', !preg_match('/PHP (Warning|Fatal|Parse|Notice|Deprecated)/', $eroriNoi), mb_substr($eroriNoi, 0, 800));

$scrie('');
$scrie('Rezultat: ' . $trecute . ' trecute, ' . $esuate . ' eșuate. Raport: ' . $fisierRaport);
exit($esuate === 0 ? 0 : 1);
