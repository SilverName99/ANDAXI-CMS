<?php

declare(strict_types=1);

/**
 * Poarta G-blog: blogul unui site WordPress mutat pe cadrul capturat, partea 1 (pista B; docs/MAGAZIN-WC.md, „B. Blogul”), pe date
 * INVENTATE (WordPress-ul de probă din tools/dev/lib/wordpress-proba.php, cu articole, categorii, o etichetă și o poză puse aici;
 * captura de probă din tools/dev/lib/captura-divi-proba.php, cu paginile articolelor în forma șablonului Divi al unui articol):
 *
 *  1. planul: articolele publicate (fără cel de exemplu al WordPress și fără ciorne), cu categoriile, eticheta, poza, SEO-ul AIOSEO,
 *     conținutul din regiunea `articol:continut` a paginii capturate și documentul `articol:<id>`; fără regula conținutului, NU; pe
 *     drumul necapturat, NU-ul de dinainte;
 *  2. scrierea: `blog_posts` (după `wp_post_id`), categoriile, etichetele, legăturile, SEO-ul `blog_post`, documentele și regiunile
 *     lor dovedite; reimportul fără dubluri; un articol editat după import e un conflict (refuzat fără `--suprascrie`);
 *  3. un server cu cadrul capturat: pagina articolului (titlul, conținutul și poza din panou, SEO-ul din panou), 404 pentru un
 *     articol scos din publicare sau mutat în coș.
 *
 *   tools/dev/php.sh tools/dev/test-blog-capturat.php
 *
 * Bazele (cms_blog_wp, cms_blog_site), serverul (CMS_DEV_PORT+66) și dosarul $CMS_DEV_DIR/test-blog-capturat/ se șterg la final.
 * Raport: $CMS_DEV_DIR/test-blog-capturat-raport.txt; cod 0 doar dacă totul a trecut.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$lucru = $dosarDev . '/test-blog-capturat';
if (!str_ends_with($lucru, '/test-blog-capturat') || strlen($lucru) < 26) {
    fwrite(STDERR, "dosarul de lucru nu e cel așteptat\n");
    exit(2);
}
exec('rm -rf ' . escapeshellarg($lucru));
foreach (['site/storage', 'pachet/tema', 'pachet/privat', 'licenta'] as $d) {
    @mkdir($lucru . '/' . $d, 0770, true);
}
putenv('APP_KEY=cheie-de-proba-a-blogului');
$_ENV['APP_KEY'] = 'cheie-de-proba-a-blogului';
require_once $radacina . '/bootstrap.php';
require_once $radacina . '/tools/dev/lib/wordpress-proba.php';
require_once $radacina . '/tools/dev/lib/captura-divi-proba.php';

use App\Support\BlogCapturat\Articole;
use App\Support\CadruCapturat;
use App\Support\ImportWordPress\Captura\DosarCapturi;
use App\Support\ImportWordPress\Continut\Divi4;
use App\Support\ImportWordPress\EroareImport;
use App\Support\ImportWordPress\ImportWordPress;
use App\Support\ImportWordPress\Importator;
use App\Support\ImportWordPress\ScriereCapturata;

$fisierRaport = $dosarDev . '/test-blog-capturat-raport.txt';
@file_put_contents($fisierRaport, '');
$trecute = 0;
$esuate = 0;
$scrie = static function (string $linie) use ($fisierRaport): void {
    fwrite(STDOUT, $linie . "\n");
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
$scrie('Test blogul capturat, partea 1: importul articolelor și paginile lor (G-blog) — ' . date('Y-m-d H:i:s'));

$socket = (string) (getenv('CMS_DEV_SOCK') ?: ini_get('pdo_mysql.default_socket'));
$utilizator = (string) (getenv('CMS_DEV_DB_USER') ?: 'root');
$parolaDb = (string) (getenv('CMS_DEV_DB_PAROLA') ?: '');
$root = new PDO('mysql:unix_socket=' . $socket . ';charset=utf8mb4', $utilizator, $parolaDb, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bazaWp = 'cms_blog_wp';
$bazaSite = 'cms_blog_site';
$serverPornit = 0;
register_shutdown_function(static function () use (&$serverPornit, $root, $bazaWp, $bazaSite, $lucru): void {
    if ($serverPornit > 0) {
        exec('pkill -TERM -P ' . (int) $serverPornit . ' 2>/dev/null; kill ' . (int) $serverPornit . ' 2>/dev/null');
        for ($i = 0; $i < 50 && trim((string) shell_exec('pgrep -P ' . (int) $serverPornit . ' 2>/dev/null')) !== ''; $i++) {
            usleep(100000);
        }
    }
    $GLOBALS['db'] = null;
    gc_collect_cycles();
    foreach ([$bazaWp, $bazaSite] as $b) {
        try {
            // Legăturile rămase ale procesului (citirea WordPress ține o tranzacție deschisă) ar ține DROP-ul pe loc.
            foreach ($root->query("SELECT ID FROM information_schema.PROCESSLIST WHERE DB = '" . $b . "' AND ID <> CONNECTION_ID()")->fetchAll(PDO::FETCH_COLUMN) as $idL) {
                $root->exec('KILL ' . (int) $idL);
            }
            $root->exec('DROP DATABASE IF EXISTS `' . $b . '`');
        } catch (Throwable) {
        }
    }
    if (str_ends_with($lucru, '/test-blog-capturat')) {
        exec('rm -rf ' . escapeshellarg($lucru));
    }
});
$conectare = static fn (string $baza): PDO => new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $baza . ';charset=utf8mb4', $utilizator, $parolaDb,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
/** @return array{cod: int, antete: array<string, string>, corp: string} */
$cerere = static function (int $port, string $cale): array {
    $c = curl_init('http://127.0.0.1:' . $port . $cale);
    $primite = [];
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOPROXY => '*', CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60,
        CURLOPT_PATH_AS_IS => true, CURLOPT_HEADERFUNCTION => static function ($c, string $linie) use (&$primite): int {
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

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 1. Planul: articolele publicate, cu paginile lor capturate');
$dosarWp = $lucru . '/wp';
$idsWp = wordpressProba($root, $bazaWp, $dosarWp, ['prefix' => 'wp_', 'divi4' => true]);
$wp = $conectare($bazaWp);
// Articolele inventate: două publicate (unul cu poză, două categorii și o etichetă), o ciornă.
$acum = '2026-03-10 09:00:00';
$insPost = $wp->prepare("INSERT INTO wp_posts (post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, post_name, to_ping, pinged,
    post_modified, post_modified_gmt, post_content_filtered, guid, post_type) VALUES (1, ?, ?, ?, ?, ?, ?, ?, '', '', ?, ?, '', '', 'post')");
$articolNou = static function (string $titlu, string $slug, string $stare, string $data, string $rezumat = '') use ($wp, $insPost): int {
    $insPost->execute([$data, $data, '<p>' . $titlu . '</p>', $titlu, $rezumat, $stare, $slug, $data, $data]);
    return (int) $wp->lastInsertId();
};
$p1 = $articolNou('Primul articol de probă - gânduri & vise', 'primul-articol-proba', 'publish', '2026-03-01 10:00:00', 'Rezumatul primului articol.');
$p2 = $articolNou('Al doilea articol de probă -- "citat"', 'al-doilea-articol-proba', 'publish', '2026-03-05 18:30:00');
$p3 = $articolNou('O ciornă de probă', 'ciorna-proba', 'draft', $acum);
$p4 = $articolNou('Un articol cu parolă', 'articol-cu-parola', 'publish', $acum);
$wp->prepare("UPDATE wp_posts SET post_password = 'secret' WHERE ID = ?")->execute([$p4]);
$wp->exec("INSERT INTO wp_terms (name, slug) VALUES ('Gânduri de probă', 'ganduri-proba'), ('Etichetă de probă', 'eticheta-proba')");
$tGanduri = (int) $wp->query("SELECT term_id FROM wp_terms WHERE slug = 'ganduri-proba'")->fetchColumn();
$tEticheta = (int) $wp->query("SELECT term_id FROM wp_terms WHERE slug = 'eticheta-proba'")->fetchColumn();
$wp->prepare("INSERT INTO wp_term_taxonomy (term_id, taxonomy, description, parent, count) VALUES (?, 'category', '', 0, 2), (?, 'post_tag', '', 0, 1)")
    ->execute([$tGanduri, $tEticheta]);
$ttGanduri = (int) $wp->query("SELECT term_taxonomy_id FROM wp_term_taxonomy WHERE term_id = {$tGanduri}")->fetchColumn();
$ttEticheta = (int) $wp->query("SELECT term_taxonomy_id FROM wp_term_taxonomy WHERE term_id = {$tEticheta}")->fetchColumn();
$ttUncat = (int) $wp->query("SELECT term_taxonomy_id FROM wp_term_taxonomy tt JOIN wp_terms t ON t.term_id = tt.term_id WHERE t.slug = 'uncategorized'")->fetchColumn();
$wp->prepare('INSERT INTO wp_term_relationships (object_id, term_taxonomy_id) VALUES (?, ?), (?, ?), (?, ?), (?, ?)')
    ->execute([$p1, $ttGanduri, $p1, $ttUncat, $p1, $ttEticheta, $p2, $ttGanduri]);
// Poza principală a primului articol: un atașament imagine al fixturii.
$poza = $wp->query("SELECT p.ID, m.meta_value FROM wp_posts p JOIN wp_postmeta m ON m.post_id = p.ID AND m.meta_key = '_wp_attached_file'
    WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%' ORDER BY p.ID LIMIT 1")->fetch();
$wp->prepare("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, '_thumbnail_id', ?)")->execute([$p1, (string) $poza['ID']]);
$wp->prepare("INSERT INTO wp_aioseo_posts (post_id, title, description, robots_default, robots_noindex, og_image_type) VALUES (?, ?, ?, 1, 0, 'default')")
    ->execute([$p1, 'Primul articol de probă #separator_sa #site_title', 'Descrierea SEO a primului articol.']);
$urlPoza = '/wp-content/uploads/' . $poza['meta_value'];

$planifica = static function (array $reguli, ?string $dosarCaptura, array $fara = []) use ($dosarWp): array {
    return ImportWordPress::planifica($dosarWp, WP_PROBA_URL, $dosarCaptura !== null ? [new Divi4(DosarCapturi::deschide($dosarCaptura))] : [], ['fara' => $fara], $reguli);
};
// Inventarul (fără captură) dă adresele și SEO-ul paginilor și articolelor, pentru captura de probă.
$inv = $planifica(['continut' => 'capturat', 'dialect' => 'divi4'], null)['inventar'];
$prima = (int) $inv->site['prima_pagina'];
$paginiProba = [];
foreach ($inv->pagini as $id => $pg) {
    if ($pg['stare'] === 'publish' && !$pg['parola']) {
        $paginiProba[] = ['cale' => $id === $prima ? '/' : (string) ($pg['cale_wp'] ?? $pg['cale']), 'titlu' => (string) $pg['titlu'], 'id' => (int) $id,
            'formular' => $pg['slug'] === 'contact', 'seoTitlu' => (string) ($inv->seo[$id]['titlu'] ?? ''), 'descriere' => (string) ($inv->seo[$id]['descriere'] ?? '')];
    }
}
// Pagina unui articol, în forma șablonului Divi al articolelor: poza principală, titlul (ca get_the_title), conținutul.
$continuturi = [$p1 => "\n<h2>Un subtitlu de probă</h2>\n<p>Primul paragraf al articolului de probă.</p>\n", $p2 => "\n<p>Al doilea articol are un singur paragraf.</p>\n"];
$corpArticol = static fn (int $id, string $titluHtml, ?string $img): string => '<div class="et_pb_module et_pb_post_title et_pb_post_title_0_tb_body">'
    . '<div class="et_pb_title_featured_container">' . ($img ?? '') . '</div><div class="et_pb_title_container"><h1 class="entry-title">' . $titluHtml . '</h1></div></div>'
    . "\n" . '<div class="et_pb_module et_pb_post_content et_pb_post_content_0_tb_body">' . $continuturi[$id] . "</div>\n";
// Poza din pagină e o variantă de mărime a pozei principale (`-800x600`), ca de obicei la Divi; titlul al doilea, cu „--” și ghilimele
// drepte, în forma lui wptexturize (linia de pauză lungă, ghilimelele curbe), pe care randatorul o păstrează cât titlul nu se schimbă.
$urlVarianta = (string) preg_replace('/(\.[a-z0-9]+)$/i', '-800x600$1', $urlPoza);
$imgPoza = '<span class="et_pb_image_wrap"><img decoding="async" width="800" height="600" src="' . WP_PROBA_URL . $urlVarianta . '" alt="" /></span>';
foreach ([[$p1, 'Primul articol de probă &#8211; gânduri &#038; vise', $imgPoza], [$p2, 'Al doilea articol de probă &#8212; &#8220;citat&#8221;', null]]
    as [$id, $titluHtml, $img]) {
    $paginiProba[] = ['cale' => (string) $inv->articole[$id]['cale_wp'], 'titlu' => (string) $inv->articole[$id]['titlu'], 'id' => $id,
        'seoTitlu' => (string) ($inv->seo[$id]['titlu'] ?? ''), 'descriere' => (string) ($inv->seo[$id]['descriere'] ?? ''), 'inCorp' => $corpArticol($id, $titluHtml, $img)];
}
$optiuni = ['url' => WP_PROBA_URL, 'nonce' => 'bbbb444444', 'ua' => 'windows', 'an' => '2031', 'antet' => $idsWp['tb_antet'], 'subsol' => $idsWp['tb_subsol'],
    'corp404' => $idsWp['tb_corp404'], 'meniu' => [['/', 'Acasă'], ['/camere/', 'Camere'], ['/contact/', 'Contact']], 'cale404' => '/x4-inexistent/'];
$dosarCaptura = $lucru . '/captura';
capturaDiviProba($dosarCaptura, $paginiProba, $optiuni);
$dosar = DosarCapturi::deschide($dosarCaptura);
$aruncate = [];
foreach ($dosar->toate() as $x) {
    $r = $dosar->raspuns($x['url']);
    foreach ($r !== null && str_contains($r->corp, '<!DOCTYPE html>') ? (new Divi4())->transforma($r->corp, WP_PROBA_URL, [])->necunoscute : [] as $n) {
        if ($n['fel'] !== 'noscript' || str_contains($n['inceput'], 'googletagmanager')) {
            $aruncate[$n['sha256']] = ['sha256' => $n['sha256'], 'motiv' => 'proba: ' . ($n['id'] ?? $n['inceput'])];
        }
    }
}
$reguliArticol = [['document' => 'articol:*', 'selector' => 'div.et_pb_title_featured_container', 'regiune' => 'articol:imagine'],
    ['document' => 'articol:*', 'selector' => 'h1.entry-title', 'regiune' => 'articol:titlu'],
    ['document' => 'articol:*', 'selector' => 'div.et_pb_post_content', 'regiune' => 'articol:continut']];
$reguli = ['continut' => 'capturat', 'dialect' => 'divi4', 'scripturi_aruncate' => array_values($aruncate), 'regiuni' => $reguliArticol];
$rp = $planifica($reguli, $dosarCaptura);
$plan = $rp['plan'];
$articole = array_column($plan->articole, null, 'wp_id');
$verifica('planul: niciun NU; cele două articole publicate (nu exemplul WordPress, nu ciorna, nu cel cu parolă, fără captură), cu documentul articol:<id> și conținutul din regiunea articol:continut',
    $plan->probleme === [] && array_keys($articole) === [$p1, $p2] && ($articole[$p1]['document'] ?? '') === 'articol:' . $p1
    && ($articole[$p1]['continut'] ?? '') === $continuturi[$p1] && ($articole[$p2]['continut'] ?? '') === $continuturi[$p2]
    && in_array(1, array_column($plan->neimportate, 'wp_id'), true) && !isset($articole[$p3])
    && array_filter($plan->info, static fn (string $x): bool => str_contains($x, '2 articole nepublicate sau cu parolă')) !== []
    && in_array($p4, array_column($plan->neimportate, 'wp_id'), true),
    json_encode([$plan->probleme, array_map(static fn (array $a): array => [$a['wp_id'], $a['document'], $a['continut']], $plan->articole)], JSON_UNESCAPED_UNICODE));
$verifica('planul: titlul din WordPress, slug-ul, data, rezumatul, categoriile (Uncategorized la sfârșit: nu e cea principală), eticheta, poza principală, SEO-ul AIOSEO '
    . '(titlul cu numele site-ului)',
    ($articole[$p1]['titlu'] ?? '') === 'Primul articol de probă - gânduri & vise' && $articole[$p1]['slug'] === 'primul-articol-proba'
    && $articole[$p1]['data'] === '2026-03-01 10:00:00' && $articole[$p1]['rezumat'] === 'Rezumatul primului articol.'
    && array_column($articole[$p1]['categorii'], 'slug') === ['ganduri-proba', 'uncategorized'] && array_column($articole[$p1]['etichete'], 'slug') === ['eticheta-proba']
    && $articole[$p1]['poza'] === $urlPoza && $articole[$p2]['poza'] === null && str_starts_with((string) ($articole[$p1]['seo']['titlu'] ?? ''), 'Primul articol de probă - ')
    && ($articole[$p1]['seo']['descriere'] ?? '') === 'Descrierea SEO a primului articol.',
    json_encode($articole[$p1] ?? null, JSON_UNESCAPED_UNICODE));
$fara = $planifica(array_merge($reguli, ['regiuni' => array_slice($reguliArticol, 0, 2)]), $dosarCaptura)['plan'];
$necapturat = $planifica(['continut' => 'html'], null)['plan'];
$verifica('fără regula articol:continut: NU pe fiecare articol (conținutul n-ar putea fi editat); pe drumul necapturat: NU-ul de dinainte (blogul doar pe drumul '
    . 'capturat), cu --fara-articole ca ieșire',
    count(array_filter($fara->probleme, static fn (string $x): bool => str_contains($x, 'n-are regiunea articol:continut'))) === 2
    && array_filter($necapturat->probleme, static fn (string $x): bool => str_contains($x, 'importul blogului se face doar pe drumul capturat')) !== [],
    json_encode([$fara->probleme, $necapturat->probleme], JSON_UNESCAPED_UNICODE));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 2. Scrierea: blogul, SEO-ul, documentele și dovada regiunilor; reimportul');
$root->exec('DROP DATABASE IF EXISTS `' . $bazaSite . '`');
$root->exec('CREATE DATABASE `' . $bazaSite . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$p = proc_open([$radacina . '/tools/dev/php.sh', 'scripts/install.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina,
    array_merge(getenv(), ['CMS_DEV_DB' => $bazaSite, 'CMS_DEV_LICENTA_DOSAR' => $lucru . '/licenta']));
$outI = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
fclose($pipe[1]);
fclose($pipe[2]);
$codI = proc_close($p);
$db = $conectare($bazaSite);
$GLOBALS['db'] = $db;
$verifica('scripts/install.php: baza site-ului, cu blogul și tabelele capturii', $codI === 0 && ScriereCapturata::disponibil($db), $outI);
$eroare = null;
try {
    $rez = Importator::aplica($plan, $db, false);
} catch (Throwable $e) {
    $rez = [];
    $eroare = get_class($e) . ': ' . $e->getMessage();
}
$unu = static function (string $sql, array $p = []) use ($db): mixed {
    $q = $db->prepare($sql);
    $q->execute($p);
    return $q->fetchColumn();
};
$b1 = $db->query('SELECT * FROM blog_posts WHERE wp_post_id = ' . $p1)->fetch() ?: [];
$b2 = $db->query('SELECT * FROM blog_posts WHERE wp_post_id = ' . $p2)->fetch() ?: [];
$verifica('aplicarea: 2 articole noi, 2 categorii, 1 etichetă, 2 SEO (al doilea din șablonul AIOSEO al articolelor); P1 și dovada regiunilor articol:* trecute; documentele articol:<id> la adresele articolelor',
    $eroare === null && ($rez['blog'] ?? null) === ['articole' => 2, 'articole_noi' => 2, 'categorii' => 2, 'etichete' => 1, 'seo' => 2, 'scoase_din_publicare' => 0]
    && (int) $unu("SELECT COUNT(*) FROM pagini_capturate WHERE tip = 'articol'") === 2
    && (string) $unu("SELECT cale FROM pagini_capturate WHERE cheie = ?", ['articol:' . $p1]) === '/primul-articol-proba/'
    && (int) $unu("SELECT COUNT(*) FROM regiuni_capturate WHERE document = ?", ['articol:' . $p1]) === 3
    && (int) $unu("SELECT COUNT(*) FROM regiuni_capturate WHERE document = ?", ['articol:' . $p2]) === 3,
    (string) $eroare . ' ' . json_encode($rez['blog'] ?? null));
$verifica('blog_posts: titlul, slug-ul, rezumatul, conținutul capturat, data publicării (ora site-ului), publicat, poza, categoria principală, wp_post_id; legăturile '
    . 'categoriilor și etichetei; SEO-ul blog_post',
    ($b1['title'] ?? '') === 'Primul articol de probă - gânduri & vise' && $b1['slug'] === 'primul-articol-proba' && $b1['excerpt'] === 'Rezumatul primului articol.'
    && $b1['content'] === $continuturi[$p1] && $b1['published_at'] === '2026-03-01 10:00:00' && (int) $b1['is_published'] === 1 && $b1['featured_image_url'] === $urlPoza
    && $b1['category'] === 'Gânduri de probă' && $b2['excerpt'] === null && $b2['featured_image_url'] === null
    && (int) $unu('SELECT COUNT(*) FROM blog_post_categories WHERE post_id = ?', [(int) $b1['id']]) === 2
    && (int) $unu('SELECT COUNT(*) FROM blog_post_tags WHERE post_id = ?', [(int) $b1['id']]) === 1
    && (string) $unu("SELECT description FROM seo_pages WHERE page_type = 'blog_post' AND page_ref = ?", [(string) $b1['id']]) === 'Descrierea SEO a primului articol.',
    json_encode([$b1, $b2], JSON_UNESCAPED_UNICODE));
$doc1 = CadruCapturat::document($db, cale: '/primul-articol-proba/');
$p1Html = $doc1 !== null ? CadruCapturat::randeazaRand($db, $doc1, ScriereCapturata::cerereImport($doc1), CadruCapturat::scripturiRuntime('divi4@1')) : '';
$verifica('documentul articolului: găsit după cale, randat cu octeții capturați (titlul texturizat, conținutul, poza: o variantă de mărime a pozei principale), '
    . 'jetoanele SEO în head',
    ($doc1['tip'] ?? '') === 'articol' && str_contains($p1Html, '<h1 class="entry-title">Primul articol de probă &#8211; gânduri &#038; vise</h1>')
    && str_contains($p1Html, $continuturi[$p1]) && str_contains($p1Html, $urlVarianta) && str_contains((string) ($doc1['cap_html'] ?? ''), '{{ax:seo.titlu'),
    json_encode([$doc1['tip'] ?? null, substr($p1Html, (int) strpos($p1Html, 'et_pb_title_featured'), 600), substr((string) ($doc1['cap_html'] ?? ''), 0, 400)], JSON_UNESCAPED_UNICODE));
$inainte = array_map(static fn (string $t): int => (int) $db->query('SELECT COUNT(*) FROM ' . $t)->fetchColumn(), ['blog_posts', 'blog_categories', 'blog_tags', 'seo_pages']);
$eroare2 = null;
try {
    $rez2 = Importator::aplica($planifica($reguli, $dosarCaptura)['plan'], $db, false);
} catch (Throwable $e) {
    $rez2 = [];
    $eroare2 = $e->getMessage();
}
$dupa = array_map(static fn (string $t): int => (int) $db->query('SELECT COUNT(*) FROM ' . $t)->fetchColumn(), ['blog_posts', 'blog_categories', 'blog_tags', 'seo_pages']);
$db->prepare('UPDATE blog_posts SET content = ? WHERE id = ?')->execute(['<p>Editat în panou.</p>', (int) $b1['id']]);
$eroare3 = null;
try {
    Importator::aplica($planifica($reguli, $dosarCaptura)['plan'], $db, false);
} catch (EroareImport $e) {
    $eroare3 = $e->getMessage();
}
$dupaRefuz = (string) $unu('SELECT content FROM blog_posts WHERE id = ?', [(int) $b1['id']]);
Importator::aplica($planifica($reguli, $dosarCaptura)['plan'], $db, false, true);
$dupaSuprascrie = (string) $unu('SELECT content FROM blog_posts WHERE id = ?', [(int) $b1['id']]);
$verifica('reimportul: niciun rând nou (aceleași numere), niciun articol nou; un articol editat în panou după import: refuzat fără --suprascrie (rămâne editat), '
    . 'cu --suprascrie rescris din WordPress',
    $eroare2 === null && $dupa === $inainte && ($rez2['blog']['articole_noi'] ?? -1) === 0 && is_string($eroare3) && str_contains($eroare3, 'a fost editat după import')
    && $dupaRefuz === '<p>Editat în panou.</p>' && $dupaSuprascrie === $continuturi[$p1],
    json_encode([$eroare2, $inainte, $dupa, $eroare3, $dupaRefuz], JSON_UNESCAPED_UNICODE));

// O categorie scoasă în panou (editare), un articol șters definitiv: conflicte; --suprascrie le face din nou.
$db->prepare('DELETE FROM blog_post_categories WHERE post_id = ? AND category_id = (SELECT id FROM blog_categories WHERE slug = ?)')
    ->execute([(int) $b1['id'], 'uncategorized']);
$eroareCat = null;
try {
    Importator::aplica($planifica($reguli, $dosarCaptura)['plan'], $db, false);
} catch (EroareImport $e) {
    $eroareCat = $e->getMessage();
}
Importator::aplica($planifica($reguli, $dosarCaptura)['plan'], $db, false, true);
$db->prepare('DELETE FROM blog_posts WHERE wp_post_id = ?')->execute([$p2]);
$eroareSters = null;
try {
    Importator::aplica($planifica($reguli, $dosarCaptura)['plan'], $db, false);
} catch (EroareImport $e) {
    $eroareSters = $e->getMessage();
}
$faraRand = (int) $unu('SELECT COUNT(*) FROM blog_posts WHERE wp_post_id = ?', [$p2]);
Importator::aplica($planifica($reguli, $dosarCaptura)['plan'], $db, false, true);
$verifica('o categorie scoasă din articol în panou și un articol șters definitiv după import: conflicte (nimic scris), --suprascrie le face din nou',
    is_string($eroareCat) && str_contains($eroareCat, 'a fost editat după import') && is_string($eroareSters) && str_contains($eroareSters, 'șters definitiv')
    && $faraRand === 0 && (int) $unu('SELECT COUNT(*) FROM blog_posts WHERE wp_post_id = ?', [$p2]) === 1
    && (int) $unu('SELECT COUNT(*) FROM blog_post_categories WHERE post_id = ?', [(int) $b1['id']]) === 2, json_encode([$eroareCat, $eroareSters]));
// Un articol dus la gunoi în WordPress după import: scos din publicare la reimport; publicat din nou, publicat din nou.
$wp->prepare("UPDATE wp_posts SET post_status = 'trash' WHERE ID = ?")->execute([$p2]);
$rezGunoi = Importator::aplica($planifica($reguli, $dosarCaptura)['plan'], $db, false);
$publicatDupaGunoi = (int) $unu('SELECT is_published FROM blog_posts WHERE wp_post_id = ?', [$p2]);
$wp->prepare("UPDATE wp_posts SET post_status = 'publish' WHERE ID = ?")->execute([$p2]);
Importator::aplica($planifica($reguli, $dosarCaptura)['plan'], $db, false);
$verifica('un articol dus la gunoi în WordPress: la reimport scos din publicare (needitat în panou); publicat din nou în WordPress: publicat din nou, fără conflict',
    ($rezGunoi['blog']['scoase_din_publicare'] ?? null) === 1 && $publicatDupaGunoi === 0
    && (int) $unu('SELECT is_published FROM blog_posts WHERE wp_post_id = ?', [$p2]) === 1, json_encode($rezGunoi['blog'] ?? null));
// Un slug deja al unui articol scris în panou: NU înainte de orice scriere; o structură a permalinkurilor sub /blog/: NU în plan.
$db->exec("INSERT INTO blog_posts (title, slug, content, published_at, is_published) VALUES ('Scris în panou', 'slug-ocupat', '<p>x</p>', NOW(), 1)");
$eroareSlug = null;
try {
    \App\Support\ImportWordPress\ScriereBlog::aplica($db, [['wp_id' => 999, 'slug' => 'slug-ocupat', 'titlu' => 'x', 'document' => 'articol:999', 'continut' => '']]);
} catch (EroareImport $e) {
    $eroareSlug = $e->getMessage();
}
$db->exec("DELETE FROM blog_posts WHERE slug = 'slug-ocupat'");
$wp->exec("UPDATE wp_options SET option_value = '/blog/%postname%/' WHERE option_name = 'permalink_structure'");
$planBlog = $planifica($reguli, $dosarCaptura)['plan'];
$wp->exec("UPDATE wp_options SET option_value = '/%postname%/' WHERE option_name = 'permalink_structure'");
$verifica('un slug deja al unui articol scris în panou: NU cu slug-ul, nimic scris; articolele sub /blog/ (ruta blogului CMS-ului): NU în plan',
    is_string($eroareSlug) && str_contains($eroareSlug, '„slug-ocupat”') && array_filter($planBlog->probleme, static fn (string $x): bool
        => str_contains($x, 'e a unei rute a CMS-ului')) !== [], json_encode([$eroareSlug, array_slice($planBlog->probleme, 0, 3)], JSON_UNESCAPED_UNICODE));
$planBlog = null;
$b2 = $db->query('SELECT * FROM blog_posts WHERE wp_post_id = ' . $p2)->fetch() ?: [];

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 3. Serverul: pagina articolului din panou');
file_put_contents($lucru . '/pachet/tema/tema.json', json_encode(['cadru' => 'capturat', 'runtime' => 'divi4@1']));
file_put_contents($lucru . '/pachet/redirecturi.json', '{"exacte": [], "prefixe": []}');
file_put_contents($lucru . '/pachet/seo.json', '{}');
file_put_contents($lucru . '/pachet/wp-compat.json', '{"slash_final": true, "majuscule": "200", "antete_404": "wordpress"}');
exec('env CMS_DEV_LICENTA_DOSAR=' . escapeshellarg($lucru . '/licenta') . ' ' . escapeshellarg($radacina . '/tools/dev/php.sh') . ' '
    . escapeshellarg($radacina . '/tools/dev/licenta.php') . ' toate statistici=oprit 2>&1', $outL, $codL);
$port = (int) (getenv('CMS_DEV_PORT') ?: 8701) + 66;
$ini = [];
foreach (['pdo_mysql.default_socket', 'error_reporting', 'display_errors', 'log_errors', 'error_log', 'memory_limit'] as $cheie) {
    $v = ini_get($cheie);
    if ($v !== false && $v !== '') {
        $ini[] = '-d ' . escapeshellarg($cheie . '=' . $v);
    }
}
$mediu = ['PHP_CLI_SERVER_WORKERS' => '2', 'DB_DATABASE' => $bazaSite, 'SITE_DATE_DOSAR' => $lucru . '/pachet', 'LICENTA_DOSAR' => $lucru . '/licenta',
    'APP_URL' => 'http://127.0.0.1:' . $port, 'APP_KEY' => 'cheie-de-proba-a-blogului', 'CMS_DEV_SITE_DIR' => $lucru . '/site', 'CMS_DEV_PUBLIC_DIR' => $radacina . '/public'];
$env = '';
foreach ($mediu as $n => $v) {
    $env .= ' ' . $n . '=' . escapeshellarg($v);
}
$serverPornit = (int) trim((string) shell_exec('cd ' . escapeshellarg($radacina) . ' && env' . $env . ' nohup ' . escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $ini)
    . ' -S 127.0.0.1:' . $port . ' -t public tools/dev/lib/router-regiuni.php >> ' . escapeshellarg($dosarDev . '/server-blog-capturat-' . $port . '.log') . ' 2>&1 & echo $!'));
$pornit = false;
for ($i = 0; $i < 60 && !$pornit; $i++) {
    $pornit = $cerere($port, '/health')['cod'] === 200;
    if (!$pornit) {
        usleep(200000);
    }
}
$verifica('licența și serverul cu cadrul capturat pornesc', $codL === 0 && $pornit, implode(' ', $outL));
$r1 = $cerere($port, '/primul-articol-proba/');
$r0 = $cerere($port, '/al-doilea-articol-proba/');
$db->prepare('UPDATE blog_posts SET title = ?, content = ?, featured_image_url = ? WHERE id = ?')
    ->execute(['Titlu schimbat <în> panou', '<p>Conținut nou scris în panou.</p>', '/wp-content/uploads/poza-noua.jpg', (int) $b1['id']]);
$db->prepare("UPDATE seo_pages SET title = ? WHERE page_type = 'blog_post' AND page_ref = ?")->execute(['Titlu SEO din panou', (string) $b1['id']]);
$r2 = $cerere($port, '/primul-articol-proba/');
$db->prepare('UPDATE blog_posts SET is_published = 0 WHERE id = ?')->execute([(int) $b2['id']]);
$r3 = $cerere($port, '/al-doilea-articol-proba/');
$db->prepare('UPDATE blog_posts SET is_published = 1, deleted_at = NOW() WHERE id = ?')->execute([(int) $b2['id']]);
$r4 = $cerere($port, '/al-doilea-articol-proba/');
$verifica('GET /<articol>/: pagina capturată cu titlul, conținutul și poza din panou (titlul scăpat), titlul SEO din panou; un articol nepublicat sau în coș: 404',
    $r1['cod'] === 200 && $r0['cod'] === 200 && str_contains($r0['corp'], '<h1 class="entry-title">Al doilea articol de probă &#8212; &#8220;citat&#8221;</h1>') && str_contains($r1['corp'], $continuturi[$p1]) && $r2['cod'] === 200 && str_contains($r2['corp'], '<h1 class="entry-title">Titlu schimbat &lt;în&gt; panou</h1>')
    && str_contains($r2['corp'], '<p>Conținut nou scris în panou.</p>') && str_contains($r2['corp'], 'src="/wp-content/uploads/poza-noua.jpg"')
    && !str_contains($r2['corp'], $continuturi[$p1]) && str_contains($r2['corp'], '<title>Titlu SEO din panou</title>') && $r3['cod'] === 404 && $r4['cod'] === 404,
    json_encode([$r1['cod'], $r2['cod'], $r3['cod'], $r4['cod'], substr($r2['corp'], (int) strpos($r2['corp'], '<title'), 120), substr($r2['corp'], (int) strpos($r2['corp'], 'et_pb_title_featured'), 300)], JSON_UNESCAPED_UNICODE));
$db->prepare('UPDATE blog_posts SET published_at = DATE_ADD(NOW(), INTERVAL 2 DAY) WHERE id = ?')->execute([(int) $b1['id']]);
$rViitor = $cerere($port, '/primul-articol-proba/');
$db->prepare("UPDATE blog_posts SET published_at = '2026-03-01 10:00:00', requires_active_account = 1 WHERE id = ?")->execute([(int) $b1['id']]);
$rMembri = $cerere($port, '/primul-articol-proba/');
$db->prepare('UPDATE blog_posts SET requires_active_account = 0 WHERE id = ?')->execute([(int) $b1['id']]);
$verifica('un articol cu data publicării în viitor: 404; un articol doar pentru membri, cerut de un vizitator: nu pagina (nota membrilor sau 404), fără cache',
    $rViitor['cod'] === 404 && in_array($rMembri['cod'], [403, 404], true) && !str_contains($rMembri['corp'], 'Conținut nou scris în panou')
    && ($rMembri['cod'] === 404 || str_contains($rMembri['antete']['cache-control'] ?? '', 'no-store')),
    json_encode([$rViitor['cod'], $rMembri['cod'], $rMembri['antete']['cache-control'] ?? null]));
Articole::reseteaza();
// Citirile WordPress (SursaWordPress) țin o tranzacție deschisă pe baza WordPress până se închid.
$rp = $inv = $plan = $fara = $necapturat = null;
gc_collect_cycles();

$scrie('');
$scrie('Rezultat: ' . $trecute . ' verificări trecute, ' . $esuate . ' eșuate.');
exit($esuate === 0 ? 0 : 1);
