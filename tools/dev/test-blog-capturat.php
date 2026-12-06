<?php

declare(strict_types=1);

/**
 * Poarta G-blog: blogul unui site WordPress mutat pe cadrul capturat (pista B; docs/MAGAZIN-WC.md, „B. Blogul”), pe date
 * INVENTATE (WordPress-ul de probă din tools/dev/lib/wordpress-proba.php, cu articole, categorii, o etichetă și o poză puse aici;
 * captura de probă din tools/dev/lib/captura-divi-proba.php, cu paginile articolelor în forma șablonului Divi al unui articol):
 *
 *  1. planul: articolele publicate (fără cel de exemplu al WordPress și fără ciorne), cu categoriile, eticheta, poza, SEO-ul AIOSEO,
 *     conținutul din regiunea `articol:continut` a paginii capturate și documentul `articol:<id>`; fără regula conținutului, NU; pe
 *     drumul necapturat, NU-ul de dinainte;
 *  2. scrierea: `blog_posts` (după `wp_post_id`), categoriile, etichetele, legăturile, SEO-ul `blog_post`, documentele și regiunile
 *     lor dovedite; reimportul fără dubluri; un articol editat după import e un conflict (refuzat fără `--suprascrie`);
 *  3. un server cu cadrul capturat: pagina articolului (titlul, conținutul și poza din panou, SEO-ul din panou), 404 pentru un
 *     articol scos din publicare sau mutat în coș;
 *  4. listele (B2): pagina blogului, paginile ei următoare (pagina 2 capturată, cu numărul paginii pe jeton; pagina 3 același document)
 *     și arhiva unei categorii, cu articolele în markup-ul modulului Divi; setările listelor deduse din captură; autorii; pe server,
 *     paginile listelor (și cele necapturate), 301/404 ca WordPress, legăturile categoriilor, rutele blogului CMS-ului închise.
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
// Docroot-ul importului din proces (pista B2: mărimea de 400×250 a pozei principale, căutată pe disc de listă).
@mkdir($lucru . '/public', 0770, true);
define('PLATFORMA_PUBLIC_DIR', $lucru . '/public');
symlink($radacina . '/public/assets', $lucru . '/public/assets');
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
$scrie('Test blogul capturat: articolele, paginile lor și listele (G-blog) — ' . date('Y-m-d H:i:s'));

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
// Poza SEO a unui articol cu poza AIOSEO „implicită” (og_image_type default): a profilului (nimic de pus pe jeton) cât sursa globală
// (Social → Facebook) e „default”; poza principală cu sursa „featured”.
$imagineImplicita = (string) ($articole[$p1]['seo']['imagine'] ?? '?');
$optAioseo = (string) $wp->query("SELECT option_value FROM wp_options WHERE option_name = 'aioseo_options'")->fetchColumn();
$wp->prepare("UPDATE wp_options SET option_value = ? WHERE option_name = 'aioseo_options'")->execute([(string) json_encode(
    ['social' => ['facebook' => ['general' => ['defaultImageSourcePosts' => 'featured']]]] + (array) json_decode($optAioseo, true))]);
$cuFeatured = (string) ($planifica($reguli, $dosarCaptura)['inventar']->seo[$p1]['imagine'] ?? '');
$wp->prepare("UPDATE wp_options SET option_value = ? WHERE option_name = 'aioseo_options'")->execute([$optAioseo]);
$verifica('AIOSEO: poza de distribuire implicită a unui articol: a profilului (goală, înghețată în head) cu sursa globală „default”, poza principală cu „featured”',
    $imagineImplicita === '' && str_contains($cuFeatured, 'camera-dubla'), json_encode([$imagineImplicita, $cuFeatured]));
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
    $eroare === null && ($rez['blog'] ?? null) === ['articole' => 2, 'articole_noi' => 2, 'categorii' => 2, 'etichete' => 1, 'autori' => 1, 'seo' => 2,
        'scoase_din_publicare' => 0]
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
// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 4. Listele (B2): blogul, paginile lui, o categorie');
// Trei articole în plus (2 articole pe pagină: blogul are 3 pagini, categoria 2) și pagina „Blog” cu lista.
$p5 = $articolNou('Al cincilea articol despre vise', 'al-cincilea-articol', 'publish', '2026-03-06 08:00:00');
$p6 = $articolNou('Al șaselea articol de probă', 'al-saselea-articol', 'publish', '2026-03-07 08:00:00');
$p7 = $articolNou('Al șaptelea articol de probă', 'al-saptelea-articol', 'publish', '2026-03-08 08:00:00');
$wp->prepare('INSERT INTO wp_term_relationships (object_id, term_taxonomy_id) VALUES (?, ?)')->execute([$p5, $ttGanduri]);
$wp->prepare("INSERT INTO wp_posts (post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, post_name, to_ping, pinged,
    post_modified, post_modified_gmt, post_content_filtered, guid, post_type) VALUES (1, ?, ?, '<p>Articole</p>', 'Blog', '', 'publish', 'blog', '', '', ?, ?, '', '', 'page')")
    ->execute([$acum, $acum, $acum, $acum]);
$pBlog = (int) $wp->lastInsertId();
$continuturi2 = $continuturi + [
    $p5 => "\n<p>Al cincilea articol vorbește despre visele de noapte și despre ce rămâne din ele dimineața.</p>\n",
    $p6 => "\n<p>Al șaselea articol de probă are și el un text mai lung decât rezumatul din listă.</p>\n<p>Mai are un paragraf, destul de lung cât "
        . 'rezumatul din fluxul RSS să fie tăiat la cincizeci și cinci de cuvinte, ca în WordPress: unu doi trei patru cinci șase șapte opt nouă zece '
        . 'unsprezece doisprezece treisprezece paisprezece cincisprezece șaisprezece șaptesprezece optsprezece nouăsprezece douăzeci de cuvinte în plus.</p>' . "\n",
    $p7 => "\n<p>Al șaptelea articol de probă încheie seria articolelor folosite de test.</p>\n",
];
$titluriHtml = [$p1 => 'Primul articol de probă &#8211; gânduri &#038; vise', $p2 => 'Al doilea articol de probă &#8212; &#8220;citat&#8221;',
    $p5 => 'Al cincilea articol despre vise', $p6 => 'Al șaselea articol de probă', $p7 => 'Al șaptelea articol de probă'];
$inv2 = $planifica(['continut' => 'capturat', 'dialect' => 'divi4'], null)['inventar'];
$u = WP_PROBA_URL;
$caleArt = static fn (int $id): string => (string) $inv2->articole[$id]['cale_wp'];
// Lista, cum o dădea modulul de blog Divi al WordPress (forma listelor capturate reale): rezumatul scris de mână sau `truncate_post(40)`,
// data „M j, Y” în românește, autorul, clasele categoriilor (după nume) și ale etichetei, poza de 400×250 (doar primul articol are poză).
$trunchiaza = static function (string $html, int $n): string {
    $t = trim((string) preg_replace('/[\n\r\t ]+/', ' ', strip_tags($html)), ' ');
    $puncte = strlen($html) > $n;
    $t = rtrim(mb_strlen($t) > $n ? mb_substr($t, 0, $n) : $t);
    if ($puncte) {
        $w = explode(' ', $t);
        array_pop($w);
        $t = implode(' ', $w) . '...';
    }
    return $t;
};
$luni = [1 => 'ian.', 'feb.', 'mart.', 'apr.', 'mai', 'iun.', 'iul.', 'aug.', 'sept.', 'oct.', 'nov.', 'dec.'];
$dateArt = [$p1 => '2026-03-01', $p2 => '2026-03-05', $p5 => '2026-03-06', $p6 => '2026-03-07', $p7 => '2026-03-08'];
$catArt = [$p1 => ['ganduri-proba', 'uncategorized'], $p2 => ['ganduri-proba'], $p5 => ['ganduri-proba'], $p6 => [], $p7 => []];
$urlPoza400 = (string) preg_replace('/(\.[a-z0-9]+)$/i', '-400x250$1', $urlPoza);
@mkdir(dirname($lucru . '/public' . $urlPoza400), 0770, true);
touch($lucru . '/public' . $urlPoza400);
$articolWp = static function (int $id, int $i) use ($u, $caleArt, $titluriHtml, $trunchiaza, $luni, $dateArt, $catArt, $continuturi2, $p1, $urlPoza, $urlPoza400): string {
    $url = $u . $caleArt($id);
    $clase = 'et_pb_post clearfix' . ($id === $p1 ? '' : ' et_pb_no_thumb') . ' et_pb_blog_item_0_' . $i . ' post-' . $id . ' post type-post status-publish format-standard' . ($id === $p1 ? ' has-post-thumbnail' : '')
        . ' hentry' . implode('', array_map(static fn (string $c): string => ' category-' . $c, $catArt[$id])) . ($id === $p1 ? ' tag-eticheta-proba' : '');
    $img = $id === $p1 ? '<div class="et_pb_image_container"><a href="' . $url . '" class="entry-featured-image-url"><img ' . ($i === 0 ? 'fetchpriority="high" ' : '')
        . 'decoding="async" src="' . $u . $urlPoza400 . '" alt="' . $titluriHtml[$id] . '" class="" srcset="' . $u . $urlPoza . ' 479w, ' . $u . $urlPoza400 . ' 480w " '
        . 'sizes="(max-width:479px) 479px, 100vw "  width="400" height="250" /></a></div>' : '';
    $t = strtotime($dateArt[$id]);
    $rezumat = $id === $p1 ? 'Rezumatul primului articol.' : $trunchiaza($continuturi2[$id], 40);
    return '<article id="post-' . $id . '" class="' . $clase . "\">\n\n\t\t\t\t" . $img . "\n\t\t\t\t\t\t\t\t\t\t\t\t\t\t<h2 class=\"entry-title\">\n\t\t\t\t\t\t\t\t\t\t\t\t\t<a href=\""
        . $url . '">' . $titluriHtml[$id] . "</a>\n\t\t\t\t\t\t\t\t\t\t\t</h2>\n\t\t\t\t\n\t\t\t\t\t<p class=\"post-meta\">de <span class=\"author vcard\"><a href=\"" . $u
        . '/author/autorul-probei/" title="Postări de Autorul probei" rel="author">Autorul probei</a></span> | <span class="published">' . $luni[(int) date('n', $t)] . ' '
        . date('j, Y', $t) . '</span></p><div class="post-content"><div class="post-content-inner et_multi_view_hidden"><p>' . $rezumat . "</p>\n</div></div>\t\t\t\n\t\t\t</article>";
};
$listaWp = static function (array $ids, string $baza, int $n, int $pagini) use ($u, $articolWp): string {
    $art = [];
    foreach (array_values($ids) as $i => $id) {
        $art[] = $articolWp($id, $i);
    }
    $mai = $n < $pagini ? '<a href="' . $u . $baza . 'page/' . ($n + 1) . '/?et_blog" >&laquo; Intrări Mai Vechi</a>' : '';
    $noi = $n > 1 ? '<a href="' . $u . $baza . ($n > 2 ? 'page/' . ($n - 1) . '/' : '') . '?et_blog" >Următoarele Intrări &raquo;</a>' : '';
    return "\n\t\t\t\t\t\t<div class=\"et_pb_salvattore_content\" data-columns>\n\t\t\t" . implode("\n\t\t\t\t\n\t\t\t", $art)
        . "\n\t\t\t\t</div><div><div class=\"pagination clearfix\">\n\t<div class=\"alignleft\">" . $mai . "</div>\n\t<div class=\"alignright\">" . $noi . "</div>\n</div></div>";
};
// Legăturile categoriilor le scria un script al temei, din /wp-json/ (captura are textul de dinaintea lui); scriptul se aruncă la import.
$modulLista = static fn (string $interior): string => "<div id=\"post-categories\" class=\"post-cats\">\n  Loading categories...\n</div>\n<script>\n(async function () {\n"
    . "  const c = document.getElementById(\"post-categories\");\n  const r = await fetch(\"/wp-json/wp/v2/categories?per_page=100\");\n})();\n</script>\n"
    . '<div class="et_pb_with_border et_pb_module et_pb_blog_0 et_pb_blog_grid_wrapper et_pb_bg_layout_light"><div class="et_pb_blog_grid clearfix ">'
    . '<div class="et_pb_ajax_pagination_container">' . $interior . "</div>\n</div></div>\n";
$corpArticol2 = static fn (int $id): string => '<div class="et_pb_module et_pb_post_title et_pb_post_title_0_tb_body"><div class="et_pb_title_featured_container">'
    . ($id === $p1 ? $imgPoza : '') . '</div><div class="et_pb_title_container"><h1 class="entry-title">' . $titluriHtml[$id] . '</h1></div></div>' . "\n"
    . '<div class="et_pb_module et_pb_post_content et_pb_post_content_0_tb_body">' . $continuturi2[$id] . "</div>\n";
$paginiProba2 = [];
foreach ($inv2->pagini as $id => $pg) {
    if ($pg['stare'] === 'publish' && !$pg['parola']) {
        $paginiProba2[] = ['cale' => $id === $prima ? '/' : (string) ($pg['cale_wp'] ?? $pg['cale']), 'titlu' => (string) $pg['titlu'], 'id' => (int) $id,
            'formular' => $pg['slug'] === 'contact', 'seoTitlu' => (string) ($inv2->seo[$id]['titlu'] ?? ''), 'descriere' => (string) ($inv2->seo[$id]['descriere'] ?? '')]
            + ($id === $pBlog ? ['inCorp' => $modulLista($listaWp([$p7, $p6], '/blog/', 1, 3))] : []);
    }
}
// Al cincilea articol e șablonul articolelor scrise în panou (pista B5): pagina lui are capul unui articol AIOSEO (BlogPosting cu firul de
// navigare, datele, autorul, fluxul comentariilor lui, oEmbed) și `postid-<id>` în clasele corpului.
$capArticolWp = static function (int $id) use ($u, $caleArt, $inv2): array {
    $url = $u . $caleArt($id);
    $titlu = (string) $inv2->articole[$id]['titlu'];
    $nume = (string) ($inv2->seo[$id]['titlu'] ?? '');
    $autor = $u . '/author/autorul-probei/';
    $cat = $u . '/category/ganduri-proba/';
    $date = ['datePublished' => '2026-03-06T08:00:00+02:00', 'dateModified' => '2026-03-06T08:00:00+02:00'];
    $g = ['@context' => 'https://schema.org', '@graph' => [
        ['@type' => 'BlogPosting', '@id' => $url . '#blogposting', 'name' => $nume, 'headline' => $titlu, 'author' => ['@id' => $autor . '#author'],
            'publisher' => ['@id' => $u . '/#person']] + $date + ['inLanguage' => 'ro-RO', 'mainEntityOfPage' => ['@id' => $url . '#webpage'],
            'isPartOf' => ['@id' => $url . '#webpage'], 'articleSection' => 'Gânduri de probă'],
        ['@type' => 'BreadcrumbList', '@id' => $url . '#breadcrumblist', 'itemListElement' => [
            ['@type' => 'ListItem', '@id' => $u . '/#listItem', 'position' => 1, 'name' => 'Home', 'item' => $u . '/',
                'nextItem' => ['@type' => 'ListItem', '@id' => $cat . '#listItem', 'name' => 'Gânduri de probă']],
            ['@type' => 'ListItem', '@id' => $cat . '#listItem', 'position' => 2, 'name' => 'Gânduri de probă', 'item' => $cat,
                'nextItem' => ['@type' => 'ListItem', '@id' => $url . '#listItem', 'name' => $titlu],
                'previousItem' => ['@type' => 'ListItem', '@id' => $u . '/#listItem', 'name' => 'Home']],
            ['@type' => 'ListItem', '@id' => $url . '#listItem', 'position' => 3, 'name' => $titlu,
                'previousItem' => ['@type' => 'ListItem', '@id' => $cat . '#listItem', 'name' => 'Gânduri de probă']]]],
        ['@type' => 'Person', '@id' => $u . '/#person', 'name' => WP_PROBA_SITE],
        ['@type' => 'Person', '@id' => $autor . '#author', 'url' => $autor, 'name' => 'Autorul probei'],
        ['@type' => 'WebPage', '@id' => $url . '#webpage', 'url' => $url, 'name' => $nume, 'inLanguage' => 'ro-RO', 'isPartOf' => ['@id' => $u . '/#website'],
            'breadcrumb' => ['@id' => $url . '#breadcrumblist'], 'author' => ['@id' => $autor . '#author'], 'creator' => ['@id' => $autor . '#author']] + $date,
        ['@type' => 'WebSite', '@id' => $u . '/#website', 'url' => $u . '/', 'name' => WP_PROBA_SITE, 'inLanguage' => 'ro-RO', 'publisher' => ['@id' => $u . '/#person']],
    ]];
    return ['jsonld' => (string) json_encode($g), 'capExtra' => "<meta property=\"article:published_time\" content=\"2026-03-06T06:00:00+00:00\" />\n"
        . "<meta property=\"article:modified_time\" content=\"2026-03-06T06:00:00+00:00\" />\n<meta name=\"author\" content=\"Autorul probei\"/>\n"
        . '<link rel="alternate" type="application/rss+xml" title="' . WP_PROBA_SITE . ' &raquo; Flux comentarii ' . htmlspecialchars($titlu) . '" href="' . $url . "feed/\" />\n"
        . '<link rel="alternate" title="oEmbed (JSON)" type="application/json+oembed" href="' . $u . '/wp-json/oembed/1.0/embed?url=' . urlencode($url) . "\" />\n",
        'claseBody' => 'wp-singular post-template-default single single-post postid-' . $id . ' single-format-standard et-tb-has-template et-tb-has-header '
            . 'et-tb-has-footer et_pb_gutter windows et_divi_theme'];
};
foreach ([$p1, $p2, $p5, $p6, $p7] as $id) {
    $paginiProba2[] = ['cale' => $caleArt($id), 'titlu' => (string) $inv2->articole[$id]['titlu'], 'id' => $id, 'seoTitlu' => (string) ($inv2->seo[$id]['titlu'] ?? ''),
        'descriere' => (string) ($inv2->seo[$id]['descriere'] ?? ''), 'inCorp' => $corpArticol2($id)] + ($id === $p5 ? $capArticolWp($id) : []);
}
foreach ([2 => [$p5, $p2], 3 => [$p1]] as $n => $ids) {
    $paginiProba2[] = ['cale' => '/blog/page/' . $n . '/', 'titlu' => 'Blog', 'id' => $pBlog, 'seoTitlu' => 'Blog – ' . WP_PROBA_SITE . ' – Page ' . $n,
        'inCorp' => $modulLista($listaWp($ids, '/blog/', $n, 3))];
}
$urlCat = $u . '/category/ganduri-proba/';
$numeCatSeo = 'Gânduri de probă – ' . WP_PROBA_SITE;
$jsonCat = (string) json_encode(['@context' => 'https://schema.org', '@graph' => [
    ['@type' => 'BreadcrumbList', '@id' => $urlCat . '#breadcrumblist', 'itemListElement' => [
        ['@type' => 'ListItem', '@id' => $u . '/#listItem', 'position' => 1, 'name' => 'Home', 'item' => $u . '/',
            'nextItem' => ['@type' => 'ListItem', '@id' => $urlCat . '#listItem', 'name' => 'Gânduri de probă']],
        ['@type' => 'ListItem', '@id' => $urlCat . '#listItem', 'position' => 2, 'name' => 'Gânduri de probă',
            'previousItem' => ['@type' => 'ListItem', '@id' => $u . '/#listItem', 'name' => 'Home']]]],
    ['@type' => 'CollectionPage', '@id' => $urlCat . '#collectionpage', 'url' => $urlCat, 'name' => $numeCatSeo, 'inLanguage' => 'ro-RO',
        'isPartOf' => ['@id' => $u . '/#website'], 'breadcrumb' => ['@id' => $urlCat . '#breadcrumblist']],
    ['@type' => 'WebSite', '@id' => $u . '/#website', 'url' => $u . '/', 'name' => WP_PROBA_SITE]]]);
$paginiProba2[] = ['cale' => '/category/ganduri-proba/', 'titlu' => 'Gânduri de probă', 'id' => 0, 'inCorp' => $modulLista($listaWp([$p5, $p2], '/category/ganduri-proba/', 1, 2)),
    'jsonld' => $jsonCat, 'capExtra' => '<link rel="next" href="' . $urlCat . "page/2/\" />\n"
        . '<link rel="alternate" type="application/rss+xml" title="' . WP_PROBA_SITE . ' &raquo; Flux categorie Gânduri de probă" href="' . $urlCat . "feed/\" />\n",
    'claseBody' => 'archive category category-ganduri-proba category-' . $tGanduri . ' et-tb-has-template et-tb-has-header et-tb-has-footer et_pb_gutter windows et_divi_theme'];
// Fluxul RSS, cum îl dădea WordPress (pista B3): RSS 2.0 cu legăturile cu `utm_*` și paragraful AIOSEO după rezumat și conținut, datele
// în GMT, categoriile și etichetele după nume, rezumatul scris de mână sau primele 55 de cuvinte.
$localeArt = [$p1 => '2026-03-01 10:00:00', $p2 => '2026-03-05 18:30:00', $p5 => '2026-03-06 08:00:00', $p6 => '2026-03-07 08:00:00', $p7 => '2026-03-08 08:00:00'];
$termeniArt = [$p1 => ['Gânduri de probă', 'Uncategorized', 'Etichetă de probă'], $p2 => ['Gânduri de probă'], $p5 => ['Gânduri de probă'], $p6 => [], $p7 => []];
$dataRss = static fn (string $local): string => (new DateTimeImmutable($local, new DateTimeZone('Europe/Bucharest')))->setTimezone(new DateTimeZone('UTC'))
    ->format('D, d M Y H:i:s') . ' +0000';
$fluxWp = static function (array $ids) use ($u, $caleArt, $titluriHtml, $continuturi2, $localeArt, $termeniArt, $dataRss, $p1): string {
    $itemi = [];
    foreach ($ids as $id) {
        $url = $u . $caleArt($id);
        $slug = trim($caleArt($id), '/');
        $subsol = '<p>The post <a href="' . $url . '">' . $titluriHtml[$id] . '</a> first appeared on <a href="' . $u . '">' . WP_PROBA_SITE . '</a>.</p>';
        $cuv = preg_split('/[\n\r\t ]+/', trim(strip_tags($continuturi2[$id])), -1, PREG_SPLIT_NO_EMPTY);
        $rez = $id === $p1 ? 'Rezumatul primului articol.' : implode(' ', array_slice($cuv, 0, 55)) . (count($cuv) > 55 ? ' [&#8230;]' : '');
        $cat = '';
        foreach ($termeniArt[$id] as $t) {
            $cat .= "\t\t<category><![CDATA[" . $t . "]]></category>\n";
        }
        $itemi[] = "<item>\n\t\t<title>" . $titluriHtml[$id] . "</title>\n\t\t<link>" . $url . '?utm_source=rss&#038;utm_medium=rss&#038;utm_campaign=' . $slug
            . "</link>\n\t\t\t\t\t<comments>" . $url . "#respond</comments>\n\t\t\n\t\t<dc:creator><![CDATA[Autorul probei]]></dc:creator>\n\t\t<pubDate>"
            . $dataRss($localeArt[$id]) . "</pubDate>\n\t\t" . $cat . "\t\t<guid isPermaLink=\"false\">" . $u . '/?p=' . $id . "</guid>\n\n\t\t\t\t\t<description><![CDATA[<p>"
            . $rez . "</p>\n" . $subsol . "]]></description>\n\t\t\t\t\t\t\t\t\t\t<content:encoded><![CDATA[" . trim($continuturi2[$id]) . $subsol
            . "]]></content:encoded>\n\t\t\t\t\t\n\t\t\t\t\t<wfw:commentRss>" . $url . "feed/</wfw:commentRss>\n\t\t\t<slash:comments>0</slash:comments>\n\t\t\n\t\t\n\t\t\t</item>";
    }
    return "<?xml version=\"1.0\" encoding=\"UTF-8\"?><rss version=\"2.0\"\n\txmlns:content=\"http://purl.org/rss/1.0/modules/content/\"\n"
        . "\txmlns:wfw=\"http://wellformedweb.org/CommentAPI/\"\n\txmlns:dc=\"http://purl.org/dc/elements/1.1/\"\n\txmlns:atom=\"http://www.w3.org/2005/Atom\"\n\t>\n\n"
        . "<channel>\n\t<title>" . WP_PROBA_SITE . "</title>\n\t<atom:link href=\"" . $u . "/feed/\" rel=\"self\" type=\"application/rss+xml\" />\n\t<link>" . $u
        . "</link>\n\t<description></description>\n\t<lastBuildDate>" . $dataRss($localeArt[$ids[0]]) . "</lastBuildDate>\n\t<language>ro-RO</language>\n\t"
        . implode("\n\t", $itemi) . "\n\t</channel>\n</rss>\n";
};
// Căutarea (pista B4), cum o arăta WordPress: modulul de căutare al temei (4 pe pagină, rezumatul de 60 de caractere, categoriile în
// meta, „citește mai mult”), rezultatele pentru „articol”: cele 5 articole (în titlu), apoi pagina „Blog” (în conținut).
$elementCautare = static function (int $id, int $i) use ($u, $caleArt, $titluriHtml, $trunchiaza, $continuturi2, $catArt): string {
    $url = $u . $caleArt($id);
    $nume = ['ganduri-proba' => 'Gânduri de probă', 'uncategorized' => 'Uncategorized'];
    $meta = implode(', ', array_map(static fn (string $c): string => '<a href="' . $u . '/category/' . $c . '/" rel="tag">' . $nume[$c] . '</a>', $catArt[$id]));
    return '<article id="post-' . $id . '" class="et_pb_post clearfix et_pb_no_thumb et_pb_blog_item_0_' . $i . ' post-' . $id . ' post type-post status-publish '
        . 'format-standard hentry' . implode('', array_map(static fn (string $c): string => ' category-' . $c, $catArt[$id])) . "\">\n\n\t\t\t\t\n\t\t\t\t\t\t\t\t\t\t\t\t\t\t"
        . "<h2 class=\"entry-title\">\n\t\t\t\t\t\t\t\t\t\t\t\t\t<a href=\"" . $url . '">' . $titluriHtml[$id] . "</a>\n\t\t\t\t\t\t\t\t\t\t\t</h2>\n\t\t\t\t\n\t\t\t\t\t"
        . '<p class="post-meta">' . $meta . '</p><div class="post-content"><div class="post-content-inner et_multi_view_hidden"><p>' . $trunchiaza($continuturi2[$id], 60)
        . "</p>\n</div><a href=\"" . $url . "\" class=\"more-link\">citește mai mult</a></div>\t\t\t\n\t\t\t</article>";
};
$paginaCautare = static function (string $termen = 'articol') use ($u, $elementCautare, $optiuni, $p7, $p6, $p5, $p2): string {
    $art = [];
    foreach ([$p7, $p6, $p5, $p2] as $i => $id) {
        $art[] = $elementCautare($id, $i);
    }
    $interior = "\n\t\t\t\t\t\t<div class=\"et_pb_salvattore_content\" data-columns>\n\t\t\t" . implode("\n\t\t\t\t\n\t\t\t", $art)
        . "\n\t\t\t\t</div><div><div class=\"pagination clearfix\">\n\t<div class=\"alignleft\"><a href=\"" . $u . "/page/2/?s=" . $termen . "&#038;et_blog\" >&laquo; "
        . "Intrări Mai Vechi</a></div>\n\t<div class=\"alignright\"></div>\n</div></div>";
    $modul = '<div class="et_pb_with_border et_pb_module et_pb_blog_0_tb_body et_pb_blog_grid_wrapper et_pb_bg_layout_light"><div class="et_pb_blog_grid clearfix ">'
        . '<div class="et_pb_ajax_pagination_container">' . $interior . "</div>\n</div></div>\n";
    $html = paginaDiviProba(['cale' => '/?s=' . $termen, 'titlu' => 'Căutare', 'id' => 0, 'seoTitlu' => $termen . ' – ' . WP_PROBA_SITE, 'inCorp' => $modul], $optiuni);
    return str_replace('<body class="page-template-default page page-id-0 ', '<body class="search search-results ', $html);
};
$dosarCaptura2 = $lucru . '/captura-liste';
$caleArtS = $caleArt;
$facCaptura2 = static function (string $dosarC, ?callable $schimba = null, ?callable $schimbaFlux = null, string $termen = 'articol') use ($caleArtS, $paginiProba2, $optiuni, $pBlog, $fluxWp, $p7, $p6,
    $p5, $p2, $p1, $paginaCautare): void {
    capturaDiviProba($dosarC, $paginiProba2, $optiuni);
    // Clasele corpului paginilor următoare, ca WordPress (`paged`, `paged-<n>`, `page-paged-<n>`).
    foreach ([2, 3] as $n) {
        $f = $dosarC . '/brut/' . hash('sha256', WP_PROBA_URL . '/blog/page/' . $n . '/') . '/chrome-win-1.corp';
        $html = str_replace('<body class="page-template-default page page-id-' . $pBlog . ' ', '<body class="paged page-template-default page page-id-' . $pBlog
            . ' paged-' . $n . ' page-paged-' . $n . ' ', (string) file_get_contents($f));
        file_put_contents($f, $schimba !== null ? $schimba($n, $html) : $html);
    }
    // Fluxul RSS, ca răspuns capturat.
    $flux = $fluxWp([$p7, $p6, $p5, $p2, $p1]);
    $url = WP_PROBA_URL . '/feed/';
    $sha = hash('sha256', $url);
    @mkdir($dosarC . '/brut/' . $sha, 0770, true);
    file_put_contents($dosarC . '/brut/' . $sha . '/chrome-win-1.corp', $schimbaFlux !== null ? $schimbaFlux($flux) : $flux);
    file_put_contents($dosarC . '/brut/' . $sha . '/chrome-win-1.antete', "content-type: application/rss+xml; charset=UTF-8\r\nx-robots-tag: noindex, follow\r\n");
    $ix = json_decode((string) file_get_contents($dosarC . '/index.json'), true);
    $ix['adrese'][] = ['fel' => 'raspuns', 'cale' => '/feed/', 'url' => $url, 'referinta' => 'brut/' . $sha . '/chrome-win-1.corp', 'status' => 200];
    // Sitemap-urile AIOSEO ale articolelor și categoriilor (pista B5), cea mai nouă modificare întâi, cu poza principală la primul.
    $antetSitemap = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!-- This sitemap was dynamically generated on March 9, 2026 at 10:00 am by All in One SEO "
        . "v4.9.9 - the original SEO plugin for WordPress. -->\n\n<?xml-stylesheet type=\"text/xsl\" href=\"" . WP_PROBA_URL . "/default-sitemap.xsl?ver=4.9.9\"?>\n"
        . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\" xmlns:image=\"http://www.google.com/schemas/sitemap-image/1.1\">\n";
    $adresaSitemap = static fn (string $loc, string $lastmod, string $poza = ''): string => "\t<url>\n\t\t<loc><![CDATA[" . $loc . "]]></loc>\n\t\t<lastmod><![CDATA["
        . $lastmod . "]]></lastmod>\n" . ($poza !== '' ? "\t\t<image:image>\n\t\t\t<image:loc><![CDATA[" . $poza . "]]></image:loc>\n\t\t</image:image>\n" : '') . "\t</url>\n";
    $sitemapArticole = $antetSitemap;
    foreach ([$p7 => '2026-03-08T06:00:00+00:00', $p6 => '2026-03-07T06:00:00+00:00', $p5 => '2026-03-06T06:00:00+00:00', $p2 => '2026-03-05T08:00:00+00:00',
        $p1 => '2026-03-01T08:00:00+00:00'] as $id => $data) {
        $sitemapArticole .= $adresaSitemap(WP_PROBA_URL . $caleArtS($id), $data, $id === $p1 ? WP_PROBA_URL . '/wp-content/uploads/2024/05/camera-dubla.jpg' : '');
    }
    $sitemapArticole .= "</urlset>\n";
    $sitemapCategorii = $antetSitemap . $adresaSitemap(WP_PROBA_URL . '/category/ganduri-proba/', '2026-03-06T06:00:00+00:00')
        . $adresaSitemap(WP_PROBA_URL . '/category/uncategorized/', '2026-03-01T08:00:00+00:00') . "</urlset>\n";
    foreach (['/post-sitemap.xml' => $sitemapArticole, '/category-sitemap.xml' => $sitemapCategorii] as $caleS => $corpS) {
        $shaS = hash('sha256', WP_PROBA_URL . $caleS);
        @mkdir($dosarC . '/brut/' . $shaS, 0770, true);
        file_put_contents($dosarC . '/brut/' . $shaS . '/chrome-win-1.corp', $corpS);
        file_put_contents($dosarC . '/brut/' . $shaS . '/chrome-win-1.antete', "content-type: text/xml; charset=UTF-8\r\nx-robots-tag: noindex, follow\r\n");
        $ix['adrese'][] = ['fel' => 'raspuns', 'cale' => $caleS, 'url' => WP_PROBA_URL . $caleS, 'referinta' => 'brut/' . $shaS . '/chrome-win-1.corp', 'status' => 200];
    }
    // Căutarea, ca pagină capturată (felul `cautare`).
    $urlC = WP_PROBA_URL . '/?s=' . $termen;
    $shaC = hash('sha256', $urlC);
    @mkdir($dosarC . '/brut/' . $shaC, 0770, true);
    file_put_contents($dosarC . '/brut/' . $shaC . '/chrome-win-1.corp', $paginaCautare($termen));
    file_put_contents($dosarC . '/brut/' . $shaC . '/chrome-win-1.antete', "content-type: text/html; charset=UTF-8\r\n");
    $ix['adrese'][] = ['fel' => 'cautare', 'cale' => '/?s=' . $termen, 'url' => $urlC, 'referinta' => 'brut/' . $shaC . '/chrome-win-1.corp', 'status' => 200];
    file_put_contents($dosarC . '/index.json', json_encode($ix, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    sigileazaCapturaProba($dosarC, WP_PROBA_URL);
};
$facCaptura2($dosarCaptura2);
$dosar2 = DosarCapturi::deschide($dosarCaptura2);
foreach ($dosar2->toate() as $x) {
    $r = $dosar2->raspuns($x['url']);
    foreach ($r !== null && str_contains($r->corp, '<!DOCTYPE html>') ? (new Divi4())->transforma($r->corp, WP_PROBA_URL, [])->necunoscute : [] as $n) {
        if ($n['fel'] !== 'noscript' || str_contains($n['inceput'], 'googletagmanager')) {
            $aruncate[$n['sha256']] = ['sha256' => $n['sha256'], 'motiv' => 'proba: ' . ($n['id'] ?? $n['inceput'])];
        }
    }
}
$reguliListe = [['document' => '/blog/', 'selector' => 'div.et_pb_blog_grid > div.et_pb_ajax_pagination_container', 'regiune' => 'blog:lista'],
    ['document' => '/blog/', 'selector' => 'div#post-categories', 'regiune' => 'blog:categorii'],
    ['document' => 'categorie:*', 'selector' => 'div.et_pb_blog_grid > div.et_pb_ajax_pagination_container', 'regiune' => 'blog:lista'],
    ['document' => 'categorie:*', 'selector' => 'div#post-categories', 'regiune' => 'blog:categorii']];
$reguliCautare = [['document' => 'sablon:cautare', 'selector' => 'div.et_pb_blog_grid > div.et_pb_ajax_pagination_container', 'regiune' => 'cautare:rezultate'],
    ['document' => 'sablon:cautare', 'jeton' => 'clase_body']];
$reguli2 = ['continut' => 'capturat', 'dialect' => 'divi4', 'scripturi_aruncate' => array_values($aruncate), 'regiuni' => array_merge($reguliArticol, $reguliListe,
    $reguliCautare, [['document' => 'sablon:articol', 'selector' => 'div.et_pb_title_featured_container', 'regiune' => 'articol:imagine'],
    ['document' => 'sablon:articol', 'selector' => 'h1.entry-title', 'regiune' => 'articol:titlu'],
    ['document' => 'sablon:articol', 'selector' => 'div.et_pb_post_content', 'regiune' => 'articol:continut'],
    ['document' => 'sablon:categorie', 'selector' => 'div.et_pb_blog_grid > div.et_pb_ajax_pagination_container', 'regiune' => 'blog:lista'],
    ['document' => 'sablon:categorie', 'selector' => 'div#post-categories', 'regiune' => 'blog:categorii'],
    ['document' => 'sablon:categorie', 'selector' => 'div.et_pb_text_inner > h1', 'regiune' => 'categorie:nume'],
    ['document' => 'categorie:*', 'selector' => 'div.et_pb_text_inner > h1', 'regiune' => 'categorie:nume']]),
    'sabloane' => ['cautare' => '/?s=articol', 'articol' => $caleArt($p5), 'categorie' => '/category/ganduri-proba/']];
$plan2 = $planifica($reguli2, $dosarCaptura2)['plan'];
$cheieLista = 'lista:' . substr(hash('sha256', '/blog/'), 0, 16);
$catWp = array_map('intval', $wp->query("SELECT t.slug, t.term_id FROM wp_terms t JOIN wp_term_taxonomy tt ON tt.term_id = t.term_id AND tt.taxonomy = 'category'")
    ->fetchAll(PDO::FETCH_KEY_PAIR));
ksort($catWp);
$setariAsteptate = ['pe_pagina' => 2, 'rezumat' => 40, 'id_baza' => $p7, 'cautare_pe_pagina' => 4, 'cautare_rezumat' => 60, 'cautare_mai_mult' => 'citește mai mult',
    'cale_blog' => '/blog/', 'id_baza_categorii' => max($catWp)];
$catPlan = (array) ($plan2->blogListe['categorii_wp'] ?? []);
ksort($catPlan);
$docLista = $plan2->capturata->documente[$cheieLista] ?? null;
$autorRedirect = array_values(array_filter($plan2->redirecturi, static fn (array $r): bool => $r['din'] === '/author/autorul-probei'));
$verifica('planul: niciun NU; setările listelor din captură (2 articole pe pagină, rezumatul de 40 de caractere); documentul paginilor următoare ale blogului '
    . '(din pagina 2, cu numărul paginii pe jeton; pagina 3, același document, nu se scrie); arhiva categoriei; 301 de la arhiva autorului la blog',
    $plan2->probleme === [] && array_diff_key($plan2->blogListe, ['categorii_wp' => 1]) === $setariAsteptate && $catPlan === $catWp
    && is_array($docLista) && $docLista['tip'] === 'arhiva'
    && ($docLista['cale'] ?? null) === null && ($docLista['valori_import']['pagina'] ?? null) === 2
    && str_contains($docLista['taiere']->cap . $docLista['taiere']->bodyAtribute, '{{ax:pagina}}')
    && !isset($plan2->capturata->documente[$cheieLista . ':3']) && array_filter($plan2->capturata->documente, static fn (array $d): bool
        => in_array($d['cale'] ?? '', ['/blog/page/2/', '/blog/page/3/'], true)) === []
    && array_filter($plan2->capturata->documente, static fn (array $d): bool => ($d['cale'] ?? '') === '/category/ganduri-proba/' && $d['tip'] === 'arhiva') !== []
    && count($autorRedirect) === 1 && $autorRedirect[0]['spre'] === '/blog/' && $autorRedirect[0]['cod'] === 301,
    json_encode([array_slice($plan2->probleme, 0, 4), $plan2->blogListe, $docLista['valori_import'] ?? null, $autorRedirect], JSON_UNESCAPED_UNICODE));
$docCautare = $plan2->capturata->documente['sablon:cautare'] ?? null;
$verifica('planul (B4): șablonul căutării (sablon:cautare) cu termenul capturat pe jetoane în head (titlul, JSON-LD-ul, legăturile) și regiunea rezultatelor',
    is_array($docCautare) && substr_count($docCautare['taiere']->cap, '{{ax:cautare') >= 3 && ($docCautare['valori_import']['cautare'] ?? null) === 'articol'
    && in_array('cautare:rezultate', array_column($docCautare['taiere']->regiuni, 'regiune'), true),
    json_encode([is_array($docCautare), $docCautare['valori_import'] ?? null, substr((string) ($docCautare['taiere']->cap ?? ''), 0, 600)], JSON_UNESCAPED_UNICODE));
$verifica('planul (B3): fluxul RSS capturat refăcut din articole, identic (forma lui în blogFlux: utm, paragraful AIOSEO, 10 articole); fluxul înghețat nu se mai scrie',
    is_array($plan2->blogFlux) && ($plan2->blogFlux['utm'] ?? null) === true && ($plan2->blogFlux['pe_flux'] ?? null) === 10
    && str_contains((string) ($plan2->blogFlux['subsol'] ?? ''), '%link%') && array_filter($plan2->capturata->raspunsuri, static fn (array $r): bool
        => $r['cale'] === '/feed/') === [], json_encode([$plan2->blogFlux['subsol'] ?? null, array_column($plan2->capturata->raspunsuri, 'cale'),
        array_slice($plan2->probleme, 0, 2)], JSON_UNESCAPED_UNICODE));
$docSablonA = $plan2->capturata->documente['sablon:articol'] ?? null;
$vaA = is_array($docSablonA) ? ($docSablonA['taiere']->valori['articol'] ?? null) : null;
$capA = is_array($docSablonA) ? (string) $docSablonA['taiere']->cap : '';
$verifica('planul (B5): șablonul articolelor (sablon:articol, pagina celui de-al cincilea) cu capul pe jetoane: SEO-ul, datele, autorul, JSON-LD-ul întreg '
    . '(dovedit: refăcut identic), id-ul din clasele corpului, legăturile fără sens pentru un articol din panou (fluxul comentariilor, oEmbed, shortlink)',
    is_array($docSablonA) && $docSablonA['tip'] === 'sablon_articol' && is_array($vaA) && ($vaA['jsonld_dovedit'] ?? null) === true
    && ($vaA['id'] ?? null) === (string) $p5 && ($vaA['sufix_titlu'] ?? '') !== '' && count((array) ($vaA['sters'] ?? [])) >= 2
    && !preg_match('#<link[^>]*(?:oembed|/\?p=' . $p5 . '|Flux comentarii)#i', $capA)
    && str_contains($capA, '{{ax:seo.titlu|html}}') && str_contains($capA, '{{ax:articol.publicat|attr}}') && str_contains($capA, '{{ax:articol.modificat|attr}}')
    && str_contains($capA, '{{ax:articol.autor|attr}}') && str_contains($capA, '{{ax:articol.jsonld}}') && str_contains($capA, '{{ax:articol.sters.1}}')
    && str_contains((string) $docSablonA['taiere']->bodyAtribute, 'postid-{{ax:articol.id|attr}}')
    && in_array('articol:continut', array_column($docSablonA['taiere']->regiuni, 'regiune'), true)
    // Pagina de probă are titlul și într-un modul de text (în afara regiunilor): atenționarea o spune.
    && array_filter($plan2->avertismente, static fn (string $x): bool => str_contains($x, 'titlul articolului-șablon apare în corp')) !== [],
    json_encode([is_array($docSablonA), $vaA === null ? null : array_diff_key($vaA, ['jsonld' => 1, 'sters' => 1]), substr($capA, 0, 1500)], JSON_UNESCAPED_UNICODE));
$docSablonC = $plan2->capturata->documente['sablon:categorie'] ?? null;
$vcC = is_array($docSablonC) ? ($docSablonC['taiere']->valori['categorie'] ?? null) : null;
$capC = is_array($docSablonC) ? (string) $docSablonC['taiere']->cap : '';
$verifica('planul (B5): șablonul categoriilor (arhiva capturată a categoriei de probă) cu capul pe jetoane: numele din titlu, adresa, legătura spre pagina '
    . 'următoare, JSON-LD-ul (dovedit), clasele corpului (slug-ul, id-ul WordPress), fluxul categoriei scos; regiunile listei și a numelui',
    is_array($docSablonC) && $docSablonC['tip'] === 'sablon_categorie' && is_array($vcC) && ($vcC['jsonld_dovedit'] ?? null) === true
    && ($vcC['id'] ?? null) === (string) $tGanduri && ($vcC['sufix_titlu'] ?? '') === ' – ' . WP_PROBA_SITE
    && str_contains($capC, '<title>{{ax:categorie.nume|html}} – ') && str_contains($capC, '{{ax:categorie.url|attr}}') && str_contains($capC, '{{ax:categorie.urmator}}')
    && str_contains($capC, '{{ax:categorie.jsonld}}') && str_contains($capC, '{{ax:categorie.sters.0}}')
    && str_contains((string) $docSablonC['taiere']->bodyAtribute, 'category-{{ax:categorie.slug|attr}} category-{{ax:categorie.id|attr}}')
    && in_array('blog:lista', array_column($docSablonC['taiere']->regiuni, 'regiune'), true)
    && in_array('categorie:nume', array_column($docSablonC['taiere']->regiuni, 'regiune'), true),
    json_encode([is_array($docSablonC), $vcC === null ? null : array_diff_key($vcC, ['jsonld' => 1, 'sters' => 1, 'urmator' => 1]), substr($capC, 0, 1200),
        is_array($docSablonC) ? $docSablonC['taiere']->bodyAtribute : null], JSON_UNESCAPED_UNICODE));
$verifica('planul (B5): sitemap-urile articolelor și categoriilor capturate, refăcute identic din import (forma lor în blogHarta); cele înghețate nu se mai scriu',
    is_array($plan2->blogHarta) && isset($plan2->blogHarta['articole'], $plan2->blogHarta['categorii'])
    && count($plan2->blogHarta['articole']['adrese']) === 5 && ($plan2->blogHarta['articole']['ordine'] ?? '') === 'noi'
    && array_filter($plan2->capturata->raspunsuri, static fn (array $r): bool => in_array($r['cale'], ['/post-sitemap.xml', '/category-sitemap.xml'], true)) === [],
    json_encode([is_array($plan2->blogHarta) ? array_keys($plan2->blogHarta) : null, array_slice($plan2->avertismente, 0, 6)], JSON_UNESCAPED_UNICODE));
// Pagina 3 care diferă de pagina 2 și în afara numărului paginii: NU; un flux capturat care nu se poate reface: NU. Căutarea capturată
// aici e „media” (și numele unui atribut din head: `media='all'`): termenul se pune doar în valori, niciodată în locul unui atribut.
$dosarCaptura3 = $lucru . '/captura-liste-alta';
$facCaptura2($dosarCaptura3, static fn (int $n, string $html): string => $n === 3
    ? str_replace("<meta charset=\"UTF-8\" />\n", "<meta charset=\"UTF-8\" />\n<meta name=\"description\" content=\"Altă pagină\" />\n", $html) : $html,
    static fn (string $f): string => (string) preg_replace('/Autorul probei/', 'Alt autor', $f, 1), 'media');
$plan3 = $planifica(['sabloane' => ['cautare' => '/?s=media']] + $reguli2, $dosarCaptura3)['plan'];
$capMedia = (string) (($plan3->capturata->documente['sablon:cautare'] ?? null)['taiere']->cap ?? '');
$verifica('șablonul căutării „media” (B4): termenul pe jeton doar în valori (titlul), niciodată în locul atributului `media` al foilor de stil',
    str_contains($capMedia, '<title>{{ax:cautare|html}} – ') && !preg_match('/\{\{ax:cautare[^}]*\}\}\s*=/', $capMedia) && str_contains($capMedia, "media='all'"),
    substr($capMedia, 0, 900));
$verifica('o pagină 3 capturată care diferă de pagina 2 și în afara numărului paginii și a listei: NU (paginile listei n-ar avea un singur document); un flux '
    . 'capturat care nu iese din articole: NU',
    array_filter($plan3->probleme, static fn (string $x): bool => str_contains($x, 'pagina 3 a listei /blog/ diferă de pagina 2')) !== []
    && array_filter($plan3->probleme, static fn (string $x): bool => str_contains($x, 'fluxul RSS refăcut din articolele importate diferă')) !== []
    && $plan3->blogFlux === null, json_encode(array_slice($plan3->probleme, 0, 3), JSON_UNESCAPED_UNICODE));
$plan3 = null;
$faraBlog = $planifica($reguli2, $dosarCaptura2, ['articole'])['plan'];
$verifica('cu --fara-articole și regulile listelor: NU pe fiecare listă (lista se face din articolele importate)',
    count(array_filter($faraBlog->probleme, static fn (string $x): bool => str_contains($x, 'lista de articole (blog:lista) se face din articolele importate'))) >= 2,
    json_encode(array_slice($faraBlog->probleme, 0, 4), JSON_UNESCAPED_UNICODE));
$faraBlog = null;

$root->exec('DROP DATABASE IF EXISTS `' . $bazaSite . '`');
$root->exec('CREATE DATABASE `' . $bazaSite . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
exec('env CMS_DEV_DB=' . $bazaSite . ' CMS_DEV_LICENTA_DOSAR=' . escapeshellarg($lucru . '/licenta-instalare') . ' ' . escapeshellarg($radacina . '/tools/dev/php.sh')
    . ' scripts/install.php 2>&1', $outI2, $codI2);
$db = $conectare($bazaSite);
$GLOBALS['db'] = $db;
$unu = static function (string $sql, array $p = []) use ($db): mixed {
    $q = $db->prepare($sql);
    $q->execute($p);
    return $q->fetchColumn();
};
Articole::reseteaza();
\App\Support\BlogCapturat\Liste::reseteaza();
$eroareL = null;
try {
    $rezL = Importator::aplica($plan2, $db, false);
} catch (Throwable $e) {
    $rezL = [];
    $eroareL = get_class($e) . ': ' . $e->getMessage();
}
$autor = $db->query("SELECT id, name FROM blog_authors WHERE slug = 'autorul-probei'")->fetch() ?: [];
$verifica('aplicarea: 5 articole, autorul lor (numele din WordPress) pe fiecare, setările listelor; dovada regiunilor blog:lista și blog:categorii trecută pe pagina '
    . 'blogului, pe documentul paginilor următoare, pe arhiva categoriei și pe șablonul categoriilor',
    $codI2 === 0 && $eroareL === null && ($rezL['blog']['articole'] ?? 0) === 5 && ($rezL['blog']['autori'] ?? 0) === 1 && ($autor['name'] ?? '') === 'Autorul probei'
    && (int) $unu('SELECT COUNT(*) FROM blog_posts WHERE author_id = ?', [(int) ($autor['id'] ?? 0)]) === 5
    && array_diff_key((array) json_decode((string) $unu("SELECT `value` FROM settings WHERE `key` = 'blog_capturat'"), true), ['categorii_wp' => 1]) === $setariAsteptate
    && (string) $unu("SELECT tip FROM pagini_capturate WHERE cheie = 'sablon:cautare'") === 'sablon_cautare'
    && (int) $unu("SELECT COUNT(*) FROM regiuni_capturate WHERE document = 'sablon:cautare' AND regiune = 'cautare:rezultate'") === 1
    && is_array(json_decode((string) $unu("SELECT `value` FROM settings WHERE `key` = 'blog_flux'"), true))
    && (int) $unu("SELECT COUNT(*) FROM regiuni_capturate WHERE regiune = 'blog:lista'") === 4
    && (int) $unu("SELECT COUNT(*) FROM regiuni_capturate WHERE regiune = 'blog:categorii'") === 4
    && str_contains((string) $unu('SELECT valori_import FROM pagini_capturate WHERE cheie = ?', [$cheieLista]), '"pagina":2'),
    (string) $eroareL . ' ' . json_encode($rezL['blog'] ?? null) . ' ' . implode(' ', array_slice($outI2, -3)));

file_put_contents($lucru . '/pachet/wp-compat.json', '{"slash_final": true, "majuscule": "200", "antete_404": "wordpress", "magazin_wc": true, "cautare_wp": true}');
$l1 = $cerere($port, '/blog/');
$l2 = $cerere($port, '/blog/page/2/');
$l3 = $cerere($port, '/blog/page/3/');
$titlu = static fn (string $html): string => preg_match('#<title>(.*?)</title>#s', $html, $m) === 1 ? $m[1] : '';
$verifica('GET /blog/ și paginile lui: articolele paginii (cele mai noi întâi), paginarea („Intrări Mai Vechi”, „Următoarele Intrări”), legăturile categoriilor '
    . 'din panou (fără „Uncategorized”, fără scriptul temei); pagina 3, necapturată: documentul paginii 2 cu numărul 3 (titlul, clasele corpului)',
    $l1['cod'] === 200 && str_contains($l1['corp'], 'href="/al-saptelea-articol/"') && str_contains($l1['corp'], 'href="/al-saselea-articol/"')
    && !str_contains($l1['corp'], 'href="/al-cincilea-articol/"') && str_contains($l1['corp'], 'href="/blog/page/2/?et_blog" >&laquo; Intrări Mai Vechi</a>')
    && str_contains($l1['corp'], '<a href="/category/ganduri-proba/">Gânduri de probă</a>') && !str_contains($l1['corp'], 'Loading categories')
    && !str_contains($l1['corp'], '>Uncategorized</a>') && !str_contains($l1['corp'], 'wp-json/wp/v2/categories')
    && $l2['cod'] === 200 && str_contains($l2['corp'], 'href="/al-cincilea-articol/"') && str_contains($l2['corp'], 'href="/al-doilea-articol-proba/"')
    && str_contains($titlu($l2['corp']), 'Page 2') && str_contains($l2['corp'], ' paged-2 page-paged-2 ') && str_contains($l2['corp'], 'href="/blog/?et_blog" >Următoarele')
    && $l3['cod'] === 200 && str_contains($l3['corp'], 'href="/primul-articol-proba/"') && str_contains($titlu($l3['corp']), 'Page 3')
    && str_contains($l3['corp'], ' paged-3 page-paged-3 ') && str_contains($l3['corp'], 'href="/blog/page/2/?et_blog" >Următoarele')
    && str_contains($l3['corp'], '<div class="alignleft"></div>') && str_contains($l3['corp'], '<p>Rezumatul primului articol.</p>'),
    json_encode([$l1['cod'], $l2['cod'], $l3['cod'], $titlu($l2['corp']), $titlu($l3['corp']), substr($l3['corp'], (int) strpos($l3['corp'], 'et_pb_ajax_pagination_container'), 900)],
        JSON_UNESCAPED_UNICODE));
$f1 = $cerere($port, '/feed/');
$f0 = $cerere($port, '/feed');
$verifica('GET /feed/ (B3): fluxul din panou (tipul RSS, noindex), cu adresele site-ului nou, autorul, categoriile, rezumatul tăiat la 55 de cuvinte; /feed → 301',
    $f1['cod'] === 200 && str_contains($f1['antete']['content-type'] ?? '', 'application/rss+xml') && str_contains($f1['antete']['x-robots-tag'] ?? '', 'noindex')
    && str_contains($f1['corp'], '<link>http://127.0.0.1:' . $port . '/al-saptelea-articol/?utm_source=rss&#038;utm_medium=rss&#038;utm_campaign=al-saptelea-articol</link>')
    && str_contains($f1['corp'], '<atom:link href="http://127.0.0.1:' . $port . '/feed/"') && substr_count($f1['corp'], '<item>') === 5
    && str_contains($f1['corp'], '<category><![CDATA[Etichetă de probă]]></category>') && str_contains($f1['corp'], ' [&#8230;]</p>')
    && str_contains($f1['corp'], '<dc:creator><![CDATA[Autorul probei]]></dc:creator>') && $f0['cod'] === 301 && ($f0['antete']['location'] ?? '') === '/feed/',
    json_encode([$f1['cod'], $f1['antete']['content-type'] ?? null, $f0['cod'], $f0['antete']['location'] ?? null, substr($f1['corp'], 0, 700)], JSON_UNESCAPED_UNICODE));
$s1 = $cerere($port, '/?s=articol');
$s2 = $cerere($port, '/page/2/?s=articol');
$s3 = $cerere($port, '/page/3/?s=articol');
$s0 = $cerere($port, '/page/1/?s=articol');
$sGol = $cerere($port, '/?s=zzzinexistent');
$sXss = $cerere($port, '/?s=' . rawurlencode('<b>x"'));
$verifica('căutarea (B4): șablonul capturat cu rezultatele din panou (articolele în titlu, apoi pagina), 4 pe pagină, cu paginarea căutării; termenul în titlu; '
    . 'page/1 = 301, peste ultima = 404, fără rezultate: mesajul temei și search-no-results; termenul scăpat; fără cache',
    $s1['cod'] === 200 && str_contains($s1['corp'], '<title>articol – ' . WP_PROBA_SITE . '</title>') && str_contains($s1['corp'], 'href="/al-saptelea-articol/" class="more-link">')
    && strpos($s1['corp'], '/al-saptelea-articol/') < strpos($s1['corp'], '/al-saselea-articol/') && str_contains($s1['corp'], 'href="/page/2/?s=articol&#038;et_blog"')
    && str_contains($s1['corp'], 'citește mai mult') && str_contains($s1['antete']['cache-control'] ?? '', 'no-store')
    && $s2['cod'] === 200 && str_contains($s2['corp'], 'href="/primul-articol-proba/"') && str_contains($s2['corp'], ' page type-page status-publish hentry')
    && str_contains($s2['corp'], 'href="/?s=articol&#038;et_blog" >Următoarele') && $s3['cod'] === 404 && $s0['cod'] === 301
    && ($s0['antete']['location'] ?? '') === '/?s=articol' && $sGol['cod'] === 200 && str_contains($sGol['corp'], 'Niciun Rezultat')
    && str_contains($sGol['corp'], 'search-no-results') && !preg_match('/<body[^>]*\bsearch-results\b/', $sGol['corp'])
    && str_contains($sXss['corp'], '<title>&lt;b&gt;x&quot; – ') && !str_contains($sXss['corp'], '<b>x"'),
    json_encode([$s1['cod'], $s2['cod'], $s3['cod'], $s0['cod'], $s0['antete']['location'] ?? null, $sGol['cod'], substr($s1['corp'], (int) strpos($s1['corp'], '<title'), 200),
        substr($s2['corp'], (int) strpos($s2['corp'], 'et_pb_ajax_pagination_container'), 900)], JSON_UNESCAPED_UNICODE));
// Pagina 2: clasele corpului ca body_class() (`paged` după `search-results`, `paged-2 search-paged-2`); fără rezultate: `search-no-results`
// pe locul lui `search-results`. O pagină doar pentru membri: căutată de un vizitator, nu apare (membri oprit) sau apare fără rezumat.
$db->exec("UPDATE pages SET requires_active_account = 1 WHERE slug = 'blog'");
foreach (glob($lucru . '/site/storage/cache/cautare/*.json') ?: [] as $f) {
    unlink($f);
}
$sM = $cerere($port, '/page/2/?s=articol&membri=1');
$db->exec("UPDATE pages SET requires_active_account = 0 WHERE slug = 'blog'");
foreach (glob($lucru . '/site/storage/cache/cautare/*.json') ?: [] as $f) {
    unlink($f);
}
$verifica('căutarea (B4): pagina 2 cu clasele corpului ale WordPress (paged, paged-2, search-paged-2), fără rezultate search-no-results în locul lui '
    . 'search-results; o pagină doar pentru membri nu se arată unui vizitator (sau se arată fără rezumat)',
    preg_match('/<body[^>]*class="search search-results paged [^"]*\bpaged-2 search-paged-2\b/', $s2['corp']) === 1
    && preg_match('/<body[^>]*class="search search-no-results /', $sGol['corp']) === 1
    && ($sM['cod'] === 404 || ($sM['cod'] === 200 && !str_contains(substr($sM['corp'], (int) strpos($sM['corp'], 'et_pb_ajax_pagination_container')), ' page type-page status-publish hentry'))
        || ($sM['cod'] === 200 && preg_match('#class="et_pb_post clearfix et_pb_no_thumb et_pb_blog_item_0_\d+ post-\d+ page type-page status-publish hentry">.*?<div class="post-content-inner[^"]*"></div>#s', $sM['corp']) === 1)),
    json_encode([$sM['cod'], substr($sM['corp'], (int) strpos($sM['corp'], 'et_pb_ajax_pagination_container'), 1200), substr($sGol['corp'], (int) strpos($sGol['corp'], '<body'), 200)],
        JSON_UNESCAPED_UNICODE));
$l4 = $cerere($port, '/blog/page/4/');
$l1b = $cerere($port, '/blog/page/1/');
$l2b = $cerere($port, '/blog/page/2');
$c1 = $cerere($port, '/category/ganduri-proba/');
$c2 = $cerere($port, '/category/ganduri-proba/page/2/');
$c3 = $cerere($port, '/category/ganduri-proba/page/3/');
$verifica('paginile listelor ca WordPress: o pagină peste ultima = 404, page/1/ → 301 la listă, fără „/” final → 301 cu „/”; categoria: pagina 1 capturată, pagina 2 '
    . '(necapturată) din ea, pagina 3 = 404',
    $l4['cod'] === 404 && $l1b['cod'] === 301 && ($l1b['antete']['location'] ?? '') === '/blog/' && $l2b['cod'] === 301 && ($l2b['antete']['location'] ?? '') === '/blog/page/2/'
    && $c1['cod'] === 200 && str_contains($c1['corp'], 'href="/al-cincilea-articol/"') && str_contains($c1['corp'], 'href="/category/ganduri-proba/page/2/?et_blog"')
    && $c2['cod'] === 200 && str_contains($c2['corp'], 'href="/primul-articol-proba/"') && !str_contains($c2['corp'], 'href="/al-cincilea-articol/"')
    && str_contains($c2['corp'], 'href="/category/ganduri-proba/?et_blog" >Următoarele') && $c3['cod'] === 404,
    json_encode([$l4['cod'], $l1b['cod'], $l1b['antete']['location'] ?? null, $l2b['cod'], $l2b['antete']['location'] ?? null, $c1['cod'], $c2['cod'], $c3['cod']]));
$db->prepare('UPDATE blog_posts SET is_published = 0 WHERE wp_post_id = ?')->execute([$p7]);
$db->exec("UPDATE blog_categories SET is_active = 0 WHERE slug = 'ganduri-proba'");
$l1c = $cerere($port, '/blog/?dupa=1');
$l3c = $cerere($port, '/blog/page/3/?dupa=1');
$c1c = $cerere($port, '/category/ganduri-proba/?dupa=1');
$c2c = $cerere($port, '/category/ganduri-proba/page/2/?dupa=1');
// Copia hărții redirecționărilor a serverului e a bazei de dinainte: o cerere o reface din baza nouă (la sfârșitul ei).
foreach (glob($lucru . '/site/storage/cache/redirecturi-*.json') ?: [] as $f) {
    unlink($f);
}
$cerere($port, '/inexistent-pentru-harta/');
$db->prepare('UPDATE blog_posts SET title = ? WHERE wp_post_id = ?')->execute(['Titlu "nou" & <x>', $p1]);
$lTitlu = $cerere($port, '/blog/page/2/?titlu=1');
$api = $cerere($port, '/api/blog/posts');
$catCms = $cerere($port, '/blog/categorie/ganduri-proba');
$autorR = $cerere($port, '/author/autorul-probei/');
$db->prepare('UPDATE blog_posts SET requires_active_account = 1 WHERE wp_post_id = ?')->execute([$p6]);
$f2 = $cerere($port, '/feed/');
$db->prepare('UPDATE blog_posts SET requires_active_account = 0 WHERE wp_post_id = ?')->execute([$p6]);
$verifica('fluxul după panou: fără articolul scos din publicare și fără cel doar pentru membri; titlul schimbat, scăpat',
    $f2['cod'] === 200 && !str_contains($f2['corp'], '/al-saptelea-articol/') && !str_contains($f2['corp'], '/al-saselea-articol/')
    && str_contains($f2['corp'], '<title>Titlu &quot;nou&quot; &#038; &lt;x&gt;</title>') && substr_count($f2['corp'], '<item>') === 3,
    json_encode([$f2['cod'], substr_count($f2['corp'], '<item>'), substr($f2['corp'], (int) strpos($f2['corp'], '<item>'), 300)], JSON_UNESCAPED_UNICODE));
$verifica('din panou: un articol scos din publicare dispare din listă (paginile se mută), o categorie oprită = 404 (și dispare din legături); rutele blogului CMS-ului '
    . 'nu există (404); arhiva autorului → 301 la blog; un titlu schimbat cu ghilimele și „<”: scăpat în alt și în titlu',
    $l1c['cod'] === 200 && !str_contains($l1c['corp'], 'href="/al-saptelea-articol/"') && str_contains($l1c['corp'], 'href="/al-cincilea-articol/"')
    && !str_contains($l1c['corp'], 'href="/category/ganduri-proba/"') && $l3c['cod'] === 404 && $c1c['cod'] === 404 && $c2c['cod'] === 404
    && $api['cod'] === 404 && !str_starts_with(ltrim($api['corp']), '[') && $catCms['cod'] === 404
    && $autorR['cod'] === 301 && in_array($autorR['antete']['location'] ?? '', ['/blog/', WP_PROBA_URL . '/blog/', 'http://127.0.0.1:' . $port . '/blog/'], true)
    && str_contains($lTitlu['corp'], 'alt="Titlu &quot;nou&quot; &#038; &lt;x&gt;"') && str_contains($lTitlu['corp'], '>Titlu "nou" &#038; &lt;x&gt;</a>'),
    json_encode([$l1c['cod'], $l3c['cod'], $c1c['cod'], $c2c['cod'], $api['cod'], substr($api['corp'], 0, 80), $catCms['cod'], $autorR['cod'], $autorR['antete']['location'] ?? null,
        substr($lTitlu['corp'], (int) strpos($lTitlu['corp'], 'primul-articol-proba'), 600)], JSON_UNESCAPED_UNICODE));
// Articolele scrise în panou (pista B5): pagina lor în șablonul articolelor, în liste, în flux și în căutare; slug-ul schimbat (al lui și al
// unui articol importat): adresa nouă, cea veche 301; arhiva unui autor adăugat în panou: 301 la blog.
$db->prepare('UPDATE blog_posts SET is_published = 1 WHERE wp_post_id = ?')->execute([$p7]);
$db->exec("UPDATE blog_categories SET is_active = 1 WHERE slug = 'ganduri-proba'");
$autorId = (int) $unu('SELECT author_id FROM blog_posts WHERE wp_post_id = ?', [$p5]);
$db->prepare("INSERT INTO blog_posts (title, slug, excerpt, content, published_at, is_published, author_id) VALUES (?, 'articol-nou-din-panou', '',
    '<p>Textul articolului scris în panou, cu cuvântul articol.</p>', DATE_SUB(NOW(), INTERVAL 1 HOUR), 1, ?)")->execute(['Articol nou "din" panou & <x>', $autorId]);
$idNou = (int) $db->lastInsertId();
$db->prepare("INSERT INTO blog_post_categories (post_id, category_id) SELECT ?, id FROM blog_categories WHERE slug = 'ganduri-proba'")->execute([$idNou]);
foreach (array_merge(glob($lucru . '/site/storage/cache/cautare/*.json') ?: [], glob($lucru . '/site/storage/cache/pagini/*') ?: []) as $f) {
    @unlink($f);
}
$an1 = $cerere($port, '/articol-nou-din-panou/');
$anBlog = $cerere($port, '/blog/?nou=1');
$anFlux = $cerere($port, '/feed/?nou=1');
$anCaut = $cerere($port, '/?s=panou');
$idAfisat = $p7 + $idNou;
$verifica('B5: GET /<slug>/ al unui articol scris în panou: șablonul articolelor cu titlul (scăpat), conținutul, titlul SEO (titlul și sufixul site-ului), '
    . 'canonicalul, datele, postid-ul după cele importate, JSON-LD-ul lui (titlul, adresa, categoria); fără legăturile articolului-șablon; în blog, în flux, '
    . 'în căutare',
    $an1['cod'] === 200 && str_contains($an1['corp'], '<h1 class="entry-title">Articol nou "din" panou &#038; &lt;x&gt;</h1>')
    && str_contains($an1['corp'], 'Textul articolului scris în panou') && str_contains($an1['corp'], '<title>Articol nou &quot;din&quot; panou &amp; &lt;x&gt;')
    && str_contains($an1['corp'], '<link rel="canonical" href="' . WP_PROBA_URL . '/articol-nou-din-panou/"')
    && preg_match('/<body[^>]*\bpostid-' . $idAfisat . '\b/', $an1['corp']) === 1 && !str_contains($an1['corp'], '?p=' . $p5)
    && !str_contains($an1['corp'], 'oEmbed') && !str_contains($an1['corp'], 'Flux comentarii')
    && !str_contains($an1['corp'], '<h1 class="entry-title">Al cincilea articol despre vise</h1>')
    && str_contains($an1['corp'], '"headline":"Articol nou \\"din\\" panou & \\u003Cx>"') && str_contains($an1['corp'], '\/articol-nou-din-panou\/#blogposting')
    && str_contains($an1['corp'], '"articleSection":"G\\u00e2nduri de prob\\u0103"') && str_contains($an1['corp'], 'property="article:published_time" content="20')
    && str_contains($anBlog['corp'], 'href="/articol-nou-din-panou/"') && str_contains($anFlux['corp'], '/articol-nou-din-panou/')
    && str_contains($anCaut['corp'], 'href="/articol-nou-din-panou/"'),
    json_encode([$an1['cod'], substr($an1['corp'], 0, 2200), str_contains($anBlog['corp'], 'articol-nou-din-panou'), str_contains($anFlux['corp'], 'articol-nou-din-panou'),
        str_contains($anCaut['corp'], 'articol-nou-din-panou')], JSON_UNESCAPED_UNICODE));
// Slug-ul schimbat în panou (ce face AdminController după salvare): al articolului nou și al unui articol importat (documentul lui se mută).
$db->prepare("UPDATE blog_posts SET slug = 'articol-nou-redenumit' WHERE id = ?")->execute([$idNou]);
$mesajNou = \App\Support\BlogCapturat\ArticoleNoi::laSchimbareaSlugului($db, $idNou, 'articol-nou-din-panou', 'test@exemplu.ro');
$idP6 = (int) $unu('SELECT id FROM blog_posts WHERE wp_post_id = ?', [$p6]);
$db->prepare("UPDATE blog_posts SET slug = 'al-saselea-redenumit' WHERE id = ?")->execute([$idP6]);
$mesajP6 = \App\Support\BlogCapturat\ArticoleNoi::laSchimbareaSlugului($db, $idP6, 'al-saselea-articol', 'test@exemplu.ro');
$db->prepare("INSERT INTO blog_authors (name, slug, is_active) VALUES ('Autor nou', 'autor-nou', 1)")->execute();
foreach (array_merge(glob($lucru . '/site/storage/cache/redirecturi-*.json') ?: [], glob($lucru . '/site/storage/cache/pagini/*') ?: []) as $f) {
    @unlink($f);
}
$cerere($port, '/inexistent-pentru-harta-2/');
$rn1 = $cerere($port, '/articol-nou-redenumit/');
$rn0 = $cerere($port, '/articol-nou-din-panou/');
$r61 = $cerere($port, '/al-saselea-redenumit/');
$r60 = $cerere($port, '/al-saselea-articol/');
$autorNou = $cerere($port, '/author/autor-nou/');
$db->prepare('UPDATE blog_posts SET requires_active_account = 1 WHERE id = ?')->execute([$idNou]);
$rnM = $cerere($port, '/articol-nou-redenumit/?membri=1');
$db->prepare('UPDATE blog_posts SET requires_active_account = 0, is_published = 0 WHERE id = ?')->execute([$idNou]);
$rnN = $cerere($port, '/articol-nou-redenumit/?nepublicat=1');
$verifica('B5: slug-ul schimbat în panou: adresa nouă (articolul nou și unul importat, cu documentul lui mutat), cea veche 301 spre ea; arhiva unui autor '
    . 'adăugat în panou → 301 la blog; articolul nou doar pentru membri: nu pagina pentru un vizitator; nepublicat: 404',
    $rn1['cod'] === 200 && str_contains($rn1['corp'], 'Textul articolului scris în panou') && $rn0['cod'] === 301
    && str_ends_with((string) ($rn0['antete']['location'] ?? ''), '/articol-nou-redenumit/')
    && $r61['cod'] === 200 && str_contains($r61['corp'], 'Al șaselea articol de probă are și el') && $r60['cod'] === 301
    && str_ends_with((string) ($r60['antete']['location'] ?? ''), '/al-saselea-redenumit/')
    && (string) $unu("SELECT cale FROM pagini_capturate WHERE cheie = ?", ['articol:' . $p6]) === '/al-saselea-redenumit/'
    && $autorNou['cod'] === 301 && str_ends_with((string) ($autorNou['antete']['location'] ?? ''), '/blog/')
    && in_array($rnM['cod'], [403, 404], true) && !str_contains($rnM['corp'], 'Textul articolului scris în panou') && $rnN['cod'] === 404,
    json_encode([$mesajNou, $mesajP6, $rn1['cod'], $rn0['cod'], $rn0['antete']['location'] ?? null, $r61['cod'], $r60['cod'], $r60['antete']['location'] ?? null,
        $autorNou['cod'], $autorNou['antete']['location'] ?? null, $rnM['cod'], $rnN['cod']], JSON_UNESCAPED_UNICODE));
// Categoriile fără arhivă capturată (pista B5): una nouă din panou și una importată necapturată (Uncategorized), prin șablonul
// categoriilor: numele, adresa, lista, clasele, JSON-LD-ul; fără pagina următoare (o singură pagină) și fără fluxul categoriei.
$db->prepare("INSERT INTO blog_categories (name, slug, is_active) VALUES (?, 'categorie-noua', 1)")->execute(['Categorie nouă & <x>']);
$idCatNoua = (int) $db->lastInsertId();
$db->prepare('INSERT INTO blog_post_categories (post_id, category_id) VALUES (?, ?)')->execute([$idP6, $idCatNoua]);
$cn1 = $cerere($port, '/category/categorie-noua/');
$cn2 = $cerere($port, '/category/categorie-noua/page/2/');
$cnU = $cerere($port, '/category/uncategorized/');
$cnX = $cerere($port, '/category/nu-exista/');
// Doar adresa exactă: o altă formă a slug-ului (litere mari) sau sub altă categorie: 404; o categorie cu „{{ax:” în nume: pagina, nu 500.
$cnM = $cerere($port, '/category/Categorie-Noua/');
$cnP = $cerere($port, '/category/ganduri-proba/categorie-noua/');
$db->prepare("INSERT INTO blog_categories (name, slug, is_active) VALUES ('Nume {{ax:titlu}} ciudat', 'nume-ciudat', 1)")->execute();
$db->prepare('INSERT INTO blog_post_categories (post_id, category_id) VALUES (?, ?)')->execute([$idP6, (int) $db->lastInsertId()]);
$cnJ = $cerere($port, '/category/nume-ciudat/');
$verifica('B5: arhiva unei categorii noi din panou (și a uneia importate fără arhivă capturată) în șablonul categoriilor: titlul, canonicalul, numele în corp, '
    . 'lista ei, clasele corpului (id-ul după cele WordPress; al celei importate, cel WordPress), JSON-LD-ul ei; fără rel="next" și fără fluxul categoriei-șablon; '
    . 'pagina 2 inexistentă și o categorie necunoscută: 404',
    $cn1['cod'] === 200 && str_contains($cn1['corp'], '<title>Categorie nouă &amp; &lt;x&gt; – ' . WP_PROBA_SITE . '</title>')
    && str_contains($cn1['corp'], '<link rel="canonical" href="' . WP_PROBA_URL . '/category/categorie-noua/"')
    && str_contains($cn1['corp'], '<h1>Categorie nouă &#038; &lt;x&gt;</h1>') && str_contains($cn1['corp'], 'href="/al-saselea-redenumit/"')
    && !str_contains($cn1['corp'], 'href="/al-cincilea-articol/"') && !str_contains($cn1['corp'], 'rel="next"') && !str_contains($cn1['corp'], 'Flux categorie')
    && preg_match('/<body[^>]*\bcategory-categorie-noua category-' . (max($catWp) + $idCatNoua) . '\b/', $cn1['corp']) === 1
    && str_contains($cn1['corp'], '\/category\/categorie-noua\/#collectionpage') && str_contains($cn1['corp'], '"name":"Categorie nou\\u0103 & \\u003Cx>"')
    && $cnU['cod'] === 200 && preg_match('/<body[^>]*\bcategory-uncategorized category-' . (int) ($catWp['uncategorized'] ?? 0) . '\b/', $cnU['corp']) === 1
    && str_contains($cnU['corp'], '<h1>Uncategorized</h1>') && $cn2['cod'] === 404 && $cnX['cod'] === 404
    && $cnM['cod'] === 404 && $cnP['cod'] === 404 && $cnJ['cod'] === 200 && str_contains($cnJ['corp'], '<title>Nume &#123;&#123;ax:titlu}} ciudat'),
    json_encode([$cn1['cod'], $cn2['cod'], $cnU['cod'], $cnX['cod'], $cnM['cod'], $cnP['cod'], $cnJ['cod'], substr($cn1['corp'], 0, 2500)], JSON_UNESCAPED_UNICODE));
// Sitemap-urile vii (pista B5): articolul importat neschimbat întocmai (cu poza lui), cel cu slug-ul schimbat la adresa nouă (modelul),
// fără cel nepublicat; categoria nouă (cu un articol) după model, cele capturate întocmai.
$db->prepare('UPDATE blog_posts SET is_published = 1 WHERE id = ?')->execute([$idNou]);
$hs1 = $cerere($port, '/post-sitemap.xml');
$hs2 = $cerere($port, '/category-sitemap.xml');
$db->prepare('UPDATE blog_posts SET is_published = 0 WHERE id = ?')->execute([$idNou]);
$verifica('B5: /post-sitemap.xml și /category-sitemap.xml din panou, în forma capturată: articolul importat neschimbat întocmai, cel schimbat în panou după model (fără poza capturată), cel redenumit la '
    . 'adresa nouă, articolul scris în panou; categoria nouă; tipul XML și noindex capturate',
    $hs1['cod'] === 200 && str_contains($hs1['antete']['content-type'] ?? '', 'text/xml') && str_contains($hs1['antete']['x-robots-tag'] ?? '', 'noindex')
    && str_contains($hs1['corp'], '<loc><![CDATA[' . WP_PROBA_URL . $caleArt($p5) . ']]></loc>' . "\n\t\t<lastmod><![CDATA[2026-03-06T06:00:00+00:00]]></lastmod>")
    && !str_contains($hs1['corp'], '<lastmod><![CDATA[2026-03-01T08:00:00+00:00]]></lastmod>') && !str_contains($hs1['corp'], 'camera-dubla.jpg')
    && str_contains($hs1['corp'], '<loc><![CDATA[' . WP_PROBA_URL . '/al-saselea-redenumit/]]></loc>') && !str_contains($hs1['corp'], '/al-saselea-articol/')
    && str_contains($hs1['corp'], '<loc><![CDATA[' . WP_PROBA_URL . '/articol-nou-redenumit/]]></loc>') && str_starts_with($hs1['corp'], '<?xml version="1.0"')
    && str_ends_with($hs1['corp'], "</urlset>\n")
    && $hs2['cod'] === 200 && str_contains($hs2['corp'], '<loc><![CDATA[' . WP_PROBA_URL . '/category/categorie-noua/]]></loc>')
    && str_contains($hs2['corp'], '<loc><![CDATA[' . WP_PROBA_URL . '/category/ganduri-proba/]]></loc>'),
    json_encode([$hs1['cod'], $hs1['antete']['content-type'] ?? null, substr($hs1['corp'], 0, 1500), $hs2['cod'], substr($hs2['corp'], 0, 900)], JSON_UNESCAPED_UNICODE));
\App\Support\BlogCapturat\Liste::reseteaza();
$plan2 = $inv2 = null;
Articole::reseteaza();
// Citirile WordPress (SursaWordPress) țin o tranzacție deschisă pe baza WordPress până se închid.
$rp = $inv = $plan = $fara = $necapturat = null;
gc_collect_cycles();

$scrie('');
$scrie('Rezultat: ' . $trecute . ' verificări trecute, ' . $esuate . ' eșuate.');
exit($esuate === 0 ? 0 : 1);
