<?php

declare(strict_types=1);

/**
 * Poarta G-export-wp: exportul unui site WordPress de pe găzduirea veche și restaurarea lui într-o oglindă (pista M a mutării unui site
 * WooCommerce; docs/MAGAZIN-WC.md, „M. Exportul de pe găzduirea veche”), pe WordPress-ul de probă (tools/dev/lib/wordpress-proba.php)
 * cu fixturile inventate tools/dev/fixturi-wp/woocommerce.sql și mailpoet.sql, plus secrete plantate:
 *
 *  1. exportatorul (deploy/gazda-veche/exporta.php), rulat ca `wp eval-file` peste un `$wpdb` de probă (tools/dev/lib/exporta-proba.php):
 *     refuză ieșirea sub docroot și un dosar străin; fișierele 0600, dosarul 0700; scrie doar PHP-ul unei găzduiri obișnuite (7.4);
 *  2. o rulare oprită (după o bucată, apoi în mijlocul unei bucăți) se reia și dă exact exportul unei rulări neoprite; `doar_mailpoet`
 *     scrie numai mailpoet-export.json (același ca al exportului întreg, fără tabele, liste, parole sau adrese), cu refuzurile lui;
 *  3. secretele lipsesc din tot ce scrie (opțiunile din afara listei, cheile din valorile permise, setările MailPoet ale trimiterii,
 *     session_tokens, cheia de resetare, tabelele cheilor API, webhook-urilor și sesiunilor, IP-ul jurnalului descărcărilor,
 *     wp-config.php cu sările și parola, jurnalele, copiile de siguranță);
 *  4. lista albă acoperă tot ce citesc importatorii: static (fiecare tabel, opțiune și setare MailPoet numite în
 *     src/Support/ImportWordPress) și dinamic (fiecare tabel, opțiune și meta a contului citite de planul importului pe fixtură);
 *  5. restaurarea (tools/migrare-wordpress/restaureaza-export-wp.php): lanțul sha256, cititorul strict, CHECKSUM TABLE la fel la întoarcere (aceeași
 *     versiune de server), conținutul rând cu rând, fișierele, wp-config.php sintetic, mailpoet-export.json în privat/;
 *  6. planul importului din oglindă = planul din WordPress (produsele, conturile, comenzile, cupoanele, newsletter-ul, paginile);
 *  7. cititorul refuză tot ce nu e un CREATE TABLE sau un INSERT permis (încărcături plantate), un tabel din afara listei, o bucată
 *     schimbată; restaurarea refuză oglinda sub un docroot și baza altui site;
 *  8. --anonimizeaza: nicio adresă, niciun nume sau telefon al fixturii nu rămâne, aceleași legături, același plan (numerele);
 *  9. mentenanța: .maintenance cu `$upgrading` în viitor, scoasă doar dacă e a exportului; adrese.json.
 *
 * Bazele de probă (cms_exp_*) și dosarul de lucru se șterg la final (CMS_DEV_PASTREAZA=1 le lasă). Raport: $CMS_DEV_DIR/test-export-wp-raport.txt.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$lucru = $dosarDev . '/test-export-wp';
if (!str_ends_with($lucru, '/test-export-wp')) {
    exit(2);
}
exec('rm -rf ' . escapeshellarg($lucru));
foreach (['site/storage', 'site/privat', 'pachet', 'licenta'] as $d) {
    @mkdir($lucru . '/' . $d, 0770, true);
}
define('PLATFORMA_SITE_DIR', $lucru . '/site');
require_once $radacina . '/bootstrap.php';
require_once __DIR__ . '/lib/wordpress-proba.php';
require_once $radacina . '/tools/migrare-wordpress/oglinda/CititorSql.php';
require_once $radacina . '/tools/migrare-wordpress/oglinda/Restaurare.php';
require_once $radacina . '/tools/migrare-wordpress/oglinda/Anonimizare.php';

use App\Support\DateSite;
use App\Support\ImportWordPress\EroareImport;
use App\Support\ImportWordPress\ImportWordPress;
use App\Support\ImportWordPress\Oglinda\Anonimizare;
use App\Support\ImportWordPress\Oglinda\CititorSql;
use App\Support\ImportWordPress\Oglinda\Restaurare;
use App\Support\WpCompat;

$fisierRaport = $dosarDev . '/test-export-wp-raport.txt';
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
        $scrie('  EȘEC  ' . $eticheta . ($detalii !== '' ? ': ' . mb_substr($detalii, 0, 2000) : ''));
    }
};
$scrie('Test exportul de pe găzduirea veche și oglinda (G-export-wp) — ' . date('Y-m-d H:i:s'));

$socket = (string) (getenv('CMS_DEV_SOCK') ?: ini_get('pdo_mysql.default_socket'));
$utilizator = (string) (getenv('CMS_DEV_DB_USER') ?: 'root');
$parolaDb = (string) (getenv('CMS_DEV_DB_PAROLA') ?: '');
$root = new PDO('mysql:unix_socket=' . $socket . ';charset=utf8mb4', $utilizator, $parolaDb, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$bazaWp = 'cms_exp_wp';
$baze = [$bazaWp, 'cms_exp_oglinda', 'cms_exp_anonim', 'cms_exp_strain'];
register_shutdown_function(static function () use ($root, $baze, $lucru): void {
    if (getenv('CMS_DEV_PASTREAZA') === '1') {
        return;
    }
    // Conexiunile încă deschise ale testului (planurile țin o tranzacție READ ONLY pe baza WordPress) ar bloca DROP DATABASE.
    $in = implode(', ', array_map(static fn (string $b): string => "'" . $b . "'", $baze));
    foreach ($root->query('SELECT ID FROM information_schema.PROCESSLIST WHERE DB IN (' . $in . ') AND ID <> CONNECTION_ID()')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        try {
            $root->exec('KILL ' . (int) $id);
        } catch (Throwable) {
        }
    }
    foreach ($baze as $b) {
        try {
            $root->exec('DROP DATABASE IF EXISTS `' . $b . '`');
        } catch (Throwable) {
        }
    }
    if (str_ends_with($lucru, '/test-export-wp')) {
        exec('rm -rf ' . escapeshellarg($lucru));
    }
});
$conectare = static fn (string $baza): PDO => new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $baza . ';charset=utf8mb4', $utilizator, $parolaDb,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
/** Rulează o comandă: [codul, ieșirea]. */
$ruleaza = static function (array $cmd, array $env = [], ?string $intrare = null) use ($radacina): array {
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, $radacina, array_merge(getenv(), $env));
    fwrite($pipe[0], (string) $intrare);
    fclose($pipe[0]);
    $out = (string) stream_get_contents($pipe[1]) . (string) stream_get_contents($pipe[2]);
    fclose($pipe[1]);
    fclose($pipe[2]);
    return [proc_close($p), $out];
};
$exporta = static function (array $args, array $env = []) use ($ruleaza, $radacina, &$dosarWp, $bazaWp): array {
    return $ruleaza(array_merge(['php', $radacina . '/tools/dev/lib/exporta-proba.php', $dosarWp, $bazaWp, 'wp_'], $args), $env + ['EXPORTA_PROBA_MAILPOET' => '1']);
};
/** Tot textul unui export (bucățile decomprimate, restul fișierelor). */
$textExport = static function (string $dosar): string {
    $t = '';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dosar, FilesystemIterator::SKIP_DOTS)) as $f) {
        $c = (string) file_get_contents((string) $f);
        $t .= str_ends_with((string) $f, '.gz') ? (string) gzdecode($c) : $c;
    }
    return $t;
};
$shaManifest = static function (string $iesire): string {
    preg_match('/sha256 manifest\.json: ([0-9a-f]{64})/', $iesire, $m);
    return $m[1] ?? '';
};

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== Pregătirea: WordPress-ul de probă cu WooCommerce și MailPoet (fixturile), secretele plantate');
$dosarWp = $lucru . '/wp';
wordpressProba($root, $bazaWp, $dosarWp, ['prefix' => 'wp_', 'divi4' => true]);
$wp = $conectare($bazaWp);
foreach (['woocommerce.sql', 'mailpoet.sql'] as $fx) {
    foreach (preg_split('/;\n/', (string) file_get_contents(__DIR__ . '/fixturi-wp/' . $fx)) as $instr) {
        $instr = trim((string) preg_replace('/^--.*$/m', '', $instr));
        if ($instr !== '') {
            $wp->exec($instr);
        }
    }
}
// Secretele (toate inventate, cu semnul SECRETPROBA): opțiuni din afara listei și o cheie într-o opțiune permisă, setările de trimitere
// MailPoet, sesiunile contului, cheia de resetare, tabelele cheilor API / webhook-urilor / sesiunilor WooCommerce, IP-ul descărcării,
// sările din wp-config.php, un jurnal, o copie de siguranță.
$ins = $wp->prepare('INSERT INTO wp_options (option_name, option_value) VALUES (?, ?)');
$ins->execute(['woocommerce_stripe_settings', serialize(['enabled' => 'yes', 'secret_key' => 'sk_live_SECRETPROBA01'])]);
$ins->execute(['_transient_wc_SECRETPROBA02', 'x']);
$ins->execute(['googlesitekit_credentials', 'SECRETPROBA03']);
$wp->prepare("UPDATE wp_options SET option_value = ? WHERE option_name = 'gtm4wp-options'")->execute([serialize(['gtm-code' => 'GTM-PROBA', 'api_key' => 'SECRETPROBA04'])]);
if ((int) $wp->query("SELECT COUNT(*) FROM wp_options WHERE option_name = 'gtm4wp-options'")->fetchColumn() === 0) {
    $ins->execute(['gtm4wp-options', serialize(['gtm-code' => 'GTM-PROBA', 'api_key' => 'SECRETPROBA04'])]);
}
// Cheile camelCase cu un prefix (openAiKey în AIOSEO, googleMapsApiKey, stripeSecretKey) și o valoare serializată de două ori, în opțiuni permise.
$aioseo = json_decode((string) $wp->query("SELECT option_value FROM wp_options WHERE option_name = 'aioseo_options'")->fetchColumn(), true);
$aioseo = is_array($aioseo) ? $aioseo : [];
$aioseo['advanced'] = ['openAiKey' => 'SECRETPROBA16', 'truSeo' => true];
$wp->prepare("UPDATE wp_options SET option_value = ? WHERE option_name = 'aioseo_options'")->execute([json_encode($aioseo)]);
$sitekit = unserialize((string) $wp->query("SELECT option_value FROM wp_options WHERE option_name = 'googlesitekit_analytics-4_settings'")->fetchColumn());
$sitekit = is_array($sitekit) ? $sitekit : [];
$sitekit['stripeSecretKey'] = 'SECRETPROBA17';
$sitekit['incuibat'] = serialize(['googleMapsApiKey' => 'SECRETPROBA18', 'zoom' => 5]);
$wp->prepare("UPDATE wp_options SET option_value = ? WHERE option_name = 'googlesitekit_analytics-4_settings'")->execute([serialize($sitekit)]);
$wp->prepare("UPDATE wp_mailpoet_settings SET value = ? WHERE name = 'mta'")->execute([serialize(['method' => 'SMTP', 'frequency' => ['emails' => '40', 'interval' => '10'],
    'host' => 'smtp.example.invalid', 'login' => 'utilizator-smtp', 'password' => 'SECRETPROBA05', 'mailpoet_api_key' => 'SECRETPROBA06'])]);
$wp->exec("INSERT INTO wp_usermeta (user_id, meta_key, meta_value) VALUES (10, 'session_tokens', 'a:1:{s:5:\"SECRETPROBA07\";i:1;}')");
$wp->exec("ALTER TABLE wp_users ADD COLUMN user_activation_key VARCHAR(255) NOT NULL DEFAULT ''");
$wp->exec("UPDATE wp_users SET user_activation_key = '1700000000:SECRETPROBA08' WHERE ID = 10");
$wp->exec('CREATE TABLE wp_woocommerce_api_keys (key_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, consumer_secret CHAR(43) NOT NULL)');
$wp->exec("INSERT INTO wp_woocommerce_api_keys (consumer_secret) VALUES ('cs_SECRETPROBA09')");
$wp->exec('CREATE TABLE wp_wc_webhooks (webhook_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, secret TEXT NOT NULL)');
$wp->exec("INSERT INTO wp_wc_webhooks (secret) VALUES ('SECRETPROBA10')");
$wp->exec('CREATE TABLE wp_woocommerce_sessions (session_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, session_value LONGTEXT NOT NULL)');
$wp->exec("INSERT INTO wp_woocommerce_sessions (session_value) VALUES ('SECRETPROBA11')");
$ipDescarcare = (string) $wp->query('SELECT user_ip_address FROM wp_wc_download_log LIMIT 1')->fetchColumn();
if ($ipDescarcare === '') {
    $wp->exec("UPDATE wp_wc_download_log SET user_ip_address = '203.0.113.77'");
    $ipDescarcare = '203.0.113.77';
}
file_put_contents($dosarWp . '/wp-config.php', str_replace("define( 'AUTH_KEY', 'proba' . time() );", "define( 'AUTH_KEY', 'SECRETPROBA12' );",
    (string) file_get_contents($dosarWp . '/wp-config.php')));
file_put_contents($dosarWp . '/wp-config.php.bak', "<?php define('DB_PASSWORD', 'SECRETPROBA13');\n");
file_put_contents($dosarWp . '/wp-content/debug.log', "PHP Notice: SECRETPROBA14\n");
file_put_contents($dosarWp . '/.htpasswd', "admin:SECRETPROBA19\n");
// Date personale în locurile pe care anonimizarea trebuie să le găsească și ele (inventate): un câmp al unui plugin de facturare,
// participantul pus pe produsul comandat, o cerere de date personale, un câmp MailPoet al abonatului, jurnalul unei automatizări.
$wp->exec("INSERT INTO wp_wc_orders_meta (order_id, meta_key, meta_value) VALUES (7001, '_billing_cnp', '1900101PROBA77')");
$wp->exec("INSERT INTO wp_woocommerce_order_itemmeta (order_item_id, meta_key, meta_value) VALUES (8001, 'Participant', 'participant.proba@example.test')");
$wp->exec("INSERT INTO wp_posts (post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, post_name, to_ping, pinged, "
    . "post_modified, post_modified_gmt, post_content_filtered, post_type, post_password) VALUES (0, '2024-06-01 10:00:00', '2024-06-01 07:00:00', '{}', "
    . "'cerere.proba@example.test', '', 'request-pending', 'export_personal_data', '', '', '2024-06-01 10:00:00', '2024-06-01 07:00:00', '', 'user_request', 'cheie-proba')");
$wp->exec("INSERT INTO wp_mailpoet_subscriber_custom_field (subscriber_id, custom_field_id, value, created_at) VALUES (1, 1, 'Strada Câmpului Probă 12', NOW())");
$wp->exec("UPDATE wp_mailpoet_automation_run_logs SET data = '{\"email\":\"jurnal.proba@example.test\"}' ORDER BY id LIMIT 1");
@mkdir($dosarWp . '/wp-content/ai1wm-backups', 0775, true);
file_put_contents($dosarWp . '/wp-content/ai1wm-backups/site.wpress', 'SECRETPROBA15');
@mkdir($dosarWp . '/wp-content/uploads/woocommerce_uploads/2024/06', 0775, true);
file_put_contents($dosarWp . '/wp-content/uploads/woocommerce_uploads/2024/06/caiet.pdf', "%PDF-1.4\n% caietul de probă\n");
@mkdir($dosarWp . '/wp-includes/js', 0775, true);
file_put_contents($dosarWp . '/wp-includes/js/proba.js', "console.log('proba');\n");
symlink($dosarWp . '/wp-config.php', $dosarWp . '/wp-content/legatura-config.php');
$verifica('fixturile se încarcă (WooCommerce și MailPoet peste WordPress-ul de probă), secretele plantate',
    (int) $wp->query("SELECT COUNT(*) FROM wp_posts WHERE post_type = 'product'")->fetchColumn() === 3
    && (int) $wp->query('SELECT COUNT(*) FROM wp_mailpoet_subscribers')->fetchColumn() === 12);
$secrete = ['SECRETPROBA', 'sk_live_', 'utilizator-smtp', 'smtp.example.invalid', $ipDescarcare];

// Pachetul: wp-compat cu magazin_wc și mailpoet, ca la ateliere.
file_put_contents($lucru . '/pachet/wp-compat.json', '{"slash_final": true, "magazin_wc": true, "mailpoet": true}');
DateSite::reseteaza($lucru . '/pachet');
WpCompat::reseteaza();

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 1. Exportatorul: refuzurile, PHP-ul găzduirii, drepturile');
[$cod, $out] = $exporta(['iesire=' . $dosarWp . '/wp-content/export']);
$verifica('ieșirea sub docroot (rădăcina WordPress): NU, codul 2, nimic scris', $cod === 2 && str_contains($out, 'e sub docroot') && !is_dir($dosarWp . '/wp-content/export'), $out);
@mkdir($lucru . '/strain', 0700);
file_put_contents($lucru . '/strain/altceva.txt', 'x');
[$cod, $out] = $exporta(['iesire=' . $lucru . '/strain']);
$verifica('un dosar care nu e gol și nu e un export început: NU, codul 2', $cod === 2 && str_contains($out, 'nu e gol'), $out);
[$cod, $out] = $exporta(['iesire=relativ/x']);
$verifica('o cale relativă: NU, codul 2', $cod === 2, $out);
[$cod, $out] = $exporta(['--iesire=' . $lucru . '/x']);
$verifica('un argument necunoscut (WP-CLI primește doar poziționale): NU, codul 2', $cod === 2 && str_contains($out, 'argument necunoscut'), $out);
// PHP-ul unei găzduiri obișnuite: nimic din PHP 8 în exportator (îl rulează PHP-ul WordPress-ului vechi).
$interzise = [];
$jetoane = token_get_all((string) file_get_contents($radacina . '/deploy/gazda-veche/exporta.php'));
foreach ($jetoane as $i => $j) {
    if (is_array($j) && in_array($j[0], [T_MATCH, T_NULLSAFE_OBJECT_OPERATOR, T_ATTRIBUTE, T_READONLY, T_ENUM, T_FN], true)) {
        $interzise[] = token_name($j[0]) . ' (rândul ' . $j[2] . ')';
    }
    if (is_array($j) && $j[0] === T_STRING && in_array(strtolower($j[1]), ['str_contains', 'str_starts_with', 'str_ends_with', 'array_is_list', 'get_debug_type',
        'fdiv', 'preg_last_error_msg', 'mixed', 'never'], true)) {
        $interzise[] = $j[1] . ' (rândul ' . $j[2] . ')';
    }
    if (is_array($j) && in_array($j[0], [T_NAMESPACE, T_DECLARE], true)) {
        $interzise[] = token_name($j[0]) . ' (eval-ul WP-CLI)';
    }
    if (is_array($j) && in_array($j[0], [T_FILE, T_DIR], true)) {
        $interzise[] = token_name($j[0]) . ' (sub eval nu e fișierul)';
    }
}
$verifica('exportatorul: fără construcțiile PHP 8 (match, ?->, atribute, readonly, enum, funcțiile noi), fără namespace/declare/__FILE__ (eval-ul WP-CLI)',
    $interzise === [], implode(', ', $interzise));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 2. Exportul întreg, apoi unul oprit de două ori și reluat');
$exp = $lucru . '/export';
[$cod, $out] = $exporta(['iesire=' . $exp, 'piesa_kb=4']);
$sha = $shaManifest($out);
$m = json_decode((string) @file_get_contents($exp . '/manifest.json'), true);
$verifica('exportul: codul 0, GATA cu sha256-ul manifestului, o singură imagine a bazei', $cod === 0 && $sha !== '' && is_array($m) && $m['instantaneu'] === true
    && hash_file('sha256', $exp . '/manifest.json') === $sha, $out);
$drepturi = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($exp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
    $mod = fileperms((string) $f) & 0777;
    if (($f->isDir() && $mod !== 0700) || ($f->isFile() && $mod !== 0600)) {
        $drepturi[] = substr((string) $f, strlen($exp)) . ' ' . decoct($mod);
    }
}
$verifica('dosarul de ieșire 0700, fiecare fișier 0600', (fileperms($exp) & 0777) === 0700 && $drepturi === [], implode(', ', $drepturi));
$verifica('tabelele exportate: exact cele din listă care există (nu wp_woocommerce_api_keys, wp_wc_webhooks, wp_woocommerce_sessions)', is_array($m)
    && !isset($m['tabele']['woocommerce_api_keys']) && isset($m['tabele']['wc_orders'], $m['tabele']['mailpoet_subscribers'], $m['tabele']['options'])
    && array_diff(array_keys($m['tabele']), Restaurare::TABELE) === [] && $m['liste']['tabele'] === Restaurare::TABELE, json_encode(array_keys($m['tabele'] ?? [])));
$verifica('mai multe bucăți pe tabelele mari (piesa_kb=4), ordonate după cheie', is_array($m) && count($m['tabele']['posts']['piese']) > 2
    && count($m['tabele']['postmeta']['piese']) > 2, json_encode(array_map(static fn (array $t): int => count($t['piese']), $m['tabele'] ?? [])));
$exp2 = $lucru . '/export-reluat';
[$cod1, $out1] = $exporta(['iesire=' . $exp2, 'piesa_kb=4'], ['PLATFORMA_TEST_OPRESTE_DUPA' => 'piesa:posts:1']);
[$cod2, $out2] = $exporta(['iesire=' . $exp2, 'piesa_kb=4'], ['PLATFORMA_TEST_OPRESTE_DUPA' => 'jumatate:postmeta:2']);
$jumatate = is_file($exp2 . '/sql/postmeta.0002.sql.gz');
[$cod3, $out3] = $exporta(['iesire=' . $exp2, 'piesa_kb=4']);
$m2 = json_decode((string) @file_get_contents($exp2 . '/manifest.json'), true);
$piese = static fn (?array $x): array => array_map(static fn (array $t): array => array_map(static fn (array $p): string => $p['sha256'] . ':' . $p['continut'], $t['piese']),
    $x['tabele'] ?? []);
$verifica('oprit după o bucată (9), apoi în mijlocul unei bucăți (9, bucata pe jumătate pe disc), reluat: aceleași bucăți (sha256 și conținut) ca exportul '
    . 'neoprit, aceeași listă de fișiere, reluarea spusă în manifest', $cod1 === 9 && $cod2 === 9 && $jumatate && $cod3 === 0 && is_array($m2)
    && $piese($m2) === $piese($m) && (int) $m2['reluari'] === 2 && $m2['parti']['fisiere.tsv']['sha256'] === $m['parti']['fisiere.tsv']['sha256'],
    $out1 . $out2 . $out3);
[$cod, $out] = $exporta(['iesire=' . $exp2, 'piesa_kb=4']);
$verifica('un export terminat nu se scrie peste: NU, codul 2', $cod === 2 && str_contains($out, 'export terminat'), $out);
// doar_mailpoet (adoptarea pe același cont: importul citește baza direct, îi trebuie doar randările pe care le face un WordPress pornit):
// numai mailpoet-export.json, același ca al exportului întreg, fără tabele, liste, stare sau manifest, deci fără parole și adrese.
$expMp = $lucru . '/export-mailpoet';
[$cod, $out] = $exporta(['iesire=' . $expMp, 'doar_mailpoet']);
$numeMp = is_dir($expMp) ? array_values(array_diff((array) scandir($expMp), ['.', '..'])) : [];
$textMp = (string) @file_get_contents($expMp . '/mailpoet-export.json');
$verifica('doar_mailpoet: codul 0, numai mailpoet-export.json (0600, dosarul 0700), în formatul importului, cu aceleași randări ca exportul întreg; fără SQL, '
    . 'fără liste, fără stare și manifest, fără hash-uri de parole, adrese ale abonaților sau secrete',
    $cod === 0 && str_contains($out, 'GATA: ' . $expMp . '/mailpoet-export.json') && $numeMp === ['mailpoet-export.json'] && (fileperms($expMp) & 0777) === 0700
    && (fileperms($expMp . '/mailpoet-export.json') & 0777) === 0600 && (json_decode($textMp, true)['format'] ?? '') === 'andaxi-mailpoet-export/1'
    && $textMp === (string) @file_get_contents($exp . '/mailpoet-export.json') && !str_contains($textMp, '$P$') && !str_contains($textMp, '$wp$')
    && !str_contains($textMp, '@example.invalid') && array_filter($secrete, static fn (string $x): bool => $x !== '' && str_contains($textMp, $x)) === [],
    $out . ' ' . json_encode($numeMp));
[$cod, $out] = $exporta(['iesire=' . $expMp, 'doar_mailpoet']);
$verifica('doar_mailpoet a doua oară în același dosar: înlocuiește fișierul, codul 0', $cod === 0 && array_values(array_diff((array) scandir($expMp), ['.', '..']))
    === ['mailpoet-export.json'], $out);
$refuzuriMp = [
    'cu mentenanta' => [['iesire=' . $lucru . '/mp-x', 'doar_mailpoet', 'mentenanta=porneste'], 'fără mentenanta'],
    'cu piesa_kb' => [['iesire=' . $lucru . '/mp-x', 'doar_mailpoet', 'piesa_kb=4'], 'fără piesa_kb'],
    'cu fara_fisiere' => [['iesire=' . $lucru . '/mp-x', 'doar_mailpoet', 'fara_fisiere'], 'fără fara_fisiere'],
    'fără iesire' => [['doar_mailpoet'], 'lipsește iesire='],
    'sub docroot' => [['iesire=' . $dosarWp . '/wp-content/export-mp', 'doar_mailpoet'], 'e sub docroot'],
    'în dosarul unui export întreg' => [['iesire=' . $exp, 'doar_mailpoet'], 'și alte fișiere'],
];
$rele = [];
foreach ($refuzuriMp as $nume => [$arg, $asteptat]) {
    [$c, $o] = $exporta($arg);
    if ($c !== 2 || !str_contains($o, $asteptat)) {
        $rele[] = $nume . ': ' . $c . ' ' . trim($o);
    }
}
$verifica('doar_mailpoet: refuzurile (' . count($refuzuriMp) . '), codul 2, nimic scris', $rele === [] && !is_dir($lucru . '/mp-x') && !is_dir($dosarWp . '/wp-content/export-mp')
    && !file_exists($dosarWp . '/.maintenance'), implode(' | ', $rele));
[$cod, $out] = $exporta(['iesire=' . $lucru . '/mp-fara', 'doar_mailpoet'], ['EXPORTA_PROBA_MAILPOET' => '0']);
$verifica('doar_mailpoet fără MailPoet pornit: NU, codul 1, cu motivul; dosarul rămâne gol', $cod === 1 && str_contains($out, 'MailPoet nu e pornit')
    && array_values(array_diff((array) @scandir($lucru . '/mp-fara'), ['.', '..'])) === [], $out);

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 3. Secretele lipsesc');
$text = $textExport($exp);
$gasite = array_values(array_filter($secrete, static fn (string $s): bool => $s !== '' && str_contains($text, $s)));
$verifica('niciun secret plantat în export (bucățile decomprimate și restul fișierelor)', $gasite === [], implode(', ', $gasite));
$hexe = [];
foreach ($secrete as $s) {
    if ($s !== '' && str_contains($text, strtoupper(bin2hex($s)))) {
        $hexe[] = $s;
    }
}
$verifica('niciun secret nici în forma hexa a valorilor', $hexe === [], implode(', ', $hexe));
$sitekitExport = null;
foreach (preg_split('/\n/', $text) as $l) {
    if (str_contains($l, strtoupper(bin2hex('googlesitekit_analytics-4_settings')))
        && preg_match_all("/X'([0-9A-F]*)'/", $l, $mm) > 0) {
        foreach ($mm[1] as $h) {
            $x = @unserialize((string) hex2bin($h), ['allowed_classes' => false]);
            if (is_array($x)) {
                $sitekitExport = $x;
            }
        }
    }
}
$verifica('o opțiune permisă cu chei camelCase și o valoare serializată de două ori: fără cheile secrete, cu restul (measurementID, zoom)',
    is_array($sitekitExport) && ($sitekitExport['measurementID'] ?? null) === 'G-PROBA123' && !isset($sitekitExport['stripeSecretKey'])
    && @unserialize((string) ($sitekitExport['incuibat'] ?? '')) === ['zoom' => 5], json_encode($sitekitExport));
// Ce nu se poate desface iese gol (fail-closed), nu așa cum e: exportatorul încărcat singur, peste valori făcute aici.
$proba = $lucru . '/fara-secrete.php';
file_put_contents($proba, '<?php define("ABSPATH", "/nicaieri/"); $s = (string) file_get_contents($argv[1]); eval("?>" . substr($s, 0, (int) strpos($s, "$" . "andaxiCod = ")));'
    . ' $r = []; foreach (json_decode((string) file_get_contents($argv[2]), true) as $k => $v) { $r[$k] = AndaxiExportWp::faraSecrete($v); }'
    . ' echo json_encode(["r" => $r, "n" => AndaxiExportWp::$nedesfacute]);');
$valoriProba = [
    'stricata' => 'a:2:{s:7:"api_key";s:99:"SECRETPROBA20";s:4:"zoom";i:5;}',
    'obiect' => 'a:1:{s:1:"m";O:8:"stdClass":1:{s:7:"api_key";s:13:"SECRETPROBA21";}}',
    'obiect_sus' => 'O:8:"stdClass":1:{s:7:"api_key";s:13:"SECRETPROBA22";}',
    'json_stricat' => '{"recaptchaSecretKey": "SECRETPROBA23", "x": ',
    'json_in_serializat' => serialize(['cfg' => json_encode(['clientSecret' => 'SECRETPROBA24', 'id' => 2])]),
    'text' => '[beta] a: un text cu paranteze',
    'bypass' => serialize(['bypass' => 'da', 'obsolete_link_tokens_accepted_until' => 5]),
];
file_put_contents($lucru . '/fara-secrete.json', json_encode($valoriProba));
$rez = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($proba) . ' ' . escapeshellarg($radacina . '/deploy/gazda-veche/exporta.php')
    . ' ' . escapeshellarg($lucru . '/fara-secrete.json')), true);
$r = is_array($rez) ? $rez['r'] : [];
$verifica('o valoare permisă serializată stricată, cu obiecte (și ca valoare întreagă) sau un JSON stricat cu o cheie secretă iese GOALĂ (numărată în manifest); '
    . 'un JSON dintr-o valoare serializată se curăță; textul și cheile ca bypass rămân neatinse', is_array($rez) && $r['stricata'] === '' && $r['obiect'] === ''
    && $r['obiect_sus'] === '' && $r['json_stricat'] === '' && $rez['n'] === 4 && !str_contains((string) $r['json_in_serializat'], 'SECRETPROBA')
    && str_contains((string) $r['json_in_serializat'], '"id":2') && $r['text'] === $valoriProba['text'] && $r['bypass'] === $valoriProba['bypass'],
    json_encode($rez));
$tsv = (string) @file_get_contents($exp . '/fisiere.tsv');
$verifica('fisiere.tsv: fără wp-config.php (nici .bak), .htpasswd, jurnale, copii de siguranță, legături simbolice; cu .htaccess, codul, uploads/ și woocommerce_uploads/',
    !preg_match('#(^|/)wp-config\.php#m', $tsv) && !str_contains($tsv, '.htpasswd') && !str_contains($tsv, 'debug.log') && !str_contains($tsv, 'ai1wm') && !str_contains($tsv, 'legatura-config')
    && str_contains($tsv, ".htaccess\t") && str_contains($tsv, "wp-includes/version.php\t") && str_contains($tsv, 'wp-content/uploads/woocommerce_uploads/2024/06/caiet.pdf')
    && preg_match("#^wp-content/uploads/2024/05/[^\t]+\t[0-9]+\t[0-9a-f]{64}$#m", $tsv) === 1
    && (string) @file_get_contents($exp . '/fisiere.lista') === implode('', array_map(static fn (string $l): string => explode("\t", $l)[0] . "\n",
        array_filter(explode("\n", $tsv)))), substr($tsv, 0, 600));
$setariMp = [];
foreach (preg_split('/\n/', (string) gzdecode((string) file_get_contents($exp . '/sql/mailpoet_settings.0001.sql.gz'))) as $l) {
    if (preg_match("/\(([0-9]+),X'([0-9A-F]+)',X'([0-9A-F]*)'/", $l, $x) === 1) {
        $setariMp[(string) hex2bin($x[2])] = (string) hex2bin($x[3]);
    }
}
$verifica('mailpoet_settings: doar ramurile citite de import (mta doar cu frequency), fără rândurile nepermise (installed_at, sharing)',
    isset($setariMp['mta']) && unserialize($setariMp['mta']) === ['frequency' => ['emails' => '40', 'interval' => '10']] && !isset($setariMp['installed_at'])
    && !isset($setariMp['sharing']) && isset($setariMp['signup_confirmation']), json_encode(array_keys($setariMp)));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 4. Lista albă acoperă ce citesc importatorii');
$static = ['tabele' => [], 'optiuni' => [], 'setari' => []];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($radacina . '/src/Support/ImportWordPress', FilesystemIterator::SKIP_DOTS)) as $f) {
    if (!str_ends_with((string) $f, '.php') || str_contains((string) $f, '/Oglinda/')) {
        continue;
    }
    $c = (string) file_get_contents((string) $f);
    preg_match_all("/(?:->t|areTabel|->numar)\('([a-z0-9_]+)'/", $c, $x);
    $static['tabele'] = array_merge($static['tabele'], $x[1]);
    preg_match_all("/foreach \(\[((?:'[a-z_]+',?\s*)+)\] as \\\$t\)\s*\{\s*if \(!\\\$this->areTabel\(\\\$t\)/", $c, $x);
    foreach ($x[1] as $lista) {
        preg_match_all("/'([a-z_]+)'/", $lista, $y);
        $static['tabele'] = array_merge($static['tabele'], $y[1]);
    }
    preg_match_all("/(?:optiune|\\\$o)\('([A-Za-z0-9_.-]+)'/", $c, $x);
    $static['optiuni'] = array_merge($static['optiuni'], $x[1]);
    preg_match_all("/setare\('([A-Za-z0-9_.]+)'/", $c, $x);
    $static['setari'] = array_merge($static['setari'], $x[1]);
}
// Locurile cu nume calculate, știute (un loc nou de acest fel pică aici până e trecut în listă și acoperit de exportator).
$dinamice = [
    "optiune('theme_mods_' . \$stylesheet" => 'theme_mods_ (tema activă: exportatorul o adaugă)',
    "setare('subscription.pages.' . \$k" => 'subscription.pages',
    'optiune($n, $i)' => 'închiderea $o din SursaWooCommerce::afisare',
];
$necunoscute = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($radacina . '/src/Support/ImportWordPress', FilesystemIterator::SKIP_DOTS)) as $f) {
    if (!str_ends_with((string) $f, '.php') || str_contains((string) $f, '/Oglinda/')) {
        continue;
    }
    foreach (explode("\n", (string) file_get_contents((string) $f)) as $nr => $l) {
        if (preg_match("/(->optiune|->setare|->t|areTabel)\((?!')(?!string )/", $l) === 1) {
            $cunoscut = false;
            foreach (array_keys($dinamice) as $d) {
                $cunoscut = $cunoscut || str_contains($l, $d);
            }
            if (!$cunoscut && !preg_match('/->t\(\$(tabel|t)\)|areTabel\(\$(tabel|t)\)/', $l)) {
                $necunoscute[] = basename((string) $f) . ':' . ($nr + 1) . ' ' . trim($l);
            }
        }
    }
}
$verifica('niciun alt loc cu nume de tabel, opțiune sau setare calculat în importatori (în afara celor știute)', $necunoscute === [], implode(' | ', $necunoscute));
$static = array_map(static fn (array $x): array => array_values(array_unique($x)), $static);
$static['setari'][] = 'subscription.pages.manage';
$lipsaTabele = array_values(array_diff($static['tabele'], $m['liste']['tabele']));
$lipsaOptiuni = array_values(array_diff($static['optiuni'], $m['liste']['optiuni'], ['theme_mods_']));
$acoperita = static fn (string $drum, array $permise): bool => array_filter($permise, static fn (string $p): bool => $drum === $p || str_starts_with($drum, $p . '.')) !== [];
$lipsaSetari = array_values(array_filter($static['setari'], static fn (string $s): bool => !$acoperita($s, $m['liste']['setari_mailpoet'])));
$verifica('static: fiecare tabel (' . count($static['tabele']) . '), opțiune (' . count($static['optiuni']) . ') și setare MailPoet (' . count($static['setari'])
    . ') numite de importatori e în lista exportatorului', $lipsaTabele === [] && $lipsaOptiuni === [] && $lipsaSetari === [] && count($static['tabele']) > 40,
    json_encode([$lipsaTabele, $lipsaOptiuni, $lipsaSetari]));
// Dinamic: planul întreg al importului pe fixtură, cu o conexiune care ține minte fiecare citire.
final class PdoInregistrat extends PDO
{
    /** @var list<array{0: string, 1: array}> */
    public static array $citiri = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $st = parent::prepare($query, $options);
        return $st === false ? false : new StmtInregistrat($st, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        self::$citiri[] = [$query, []];
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}
final class StmtInregistrat extends PDOStatement
{
    public function __construct(private PDOStatement $st, private string $sql)
    {
    }

    public function execute(?array $params = null): bool
    {
        PdoInregistrat::$citiri[] = [$this->sql, (array) $params];
        return $this->st->execute($params);
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->st->fetch($mode, $cursorOrientation, $cursorOffset);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->st->fetchAll($mode, ...$args);
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->st->fetchColumn($column);
    }
}
$pdoRec = new PdoInregistrat('mysql:unix_socket=' . $socket . ';dbname=' . $bazaWp . ';charset=utf8mb4', $utilizator, $parolaDb,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$reguli = ImportWordPress::reguli();
$exportMp = __DIR__ . '/fixturi-wp/mailpoet-export.json';
$planDirect = ImportWordPress::planifica($dosarWp, WP_PROBA_URL, [], ['export_mailpoet' => $exportMp], $reguli, $pdoRec);
$citite = ['tabele' => [], 'optiuni' => [], 'meta' => []];
foreach (PdoInregistrat::$citiri as [$sql, $par]) {
    preg_match_all('/`wp_([a-z0-9_]+)`/', $sql, $x);
    $citite['tabele'] = array_merge($citite['tabele'], $x[1]);
    if (str_contains($sql, 'information_schema.TABLES')) {
        foreach ($par as $p) {
            $citite['tabele'][] = substr((string) $p, 3);
        }
    }
    if (str_contains($sql, '`wp_options`') && str_contains($sql, 'option_name = ?')) {
        $citite['optiuni'][] = (string) $par[0];
    }
    if (str_contains($sql, '`wp_usermeta`') && str_contains($sql, 'meta_key IN')) {
        $citite['meta'] = array_merge($citite['meta'], array_map('strval', $par));
    }
}
$citite = array_map(static fn (array $x): array => array_values(array_unique($x)), $citite);
$faraTabele = array_values(array_diff($citite['tabele'], $m['liste']['tabele']));
$faraOptiuni = array_values(array_filter(array_diff($citite['optiuni'], $m['liste']['optiuni']), static fn (string $o): bool => !str_starts_with($o, 'theme_mods_')));
$faraMeta = array_values(array_diff($citite['meta'], $m['liste']['meta_conturi']));
$verifica('dinamic: planul importului pe fixtură citește ' . count($citite['tabele']) . ' tabele, ' . count($citite['optiuni']) . ' opțiuni și '
    . count($citite['meta']) . ' meta ale conturilor, toate în listele exportatorului (theme_mods_<tema> din tema activă)',
    $faraTabele === [] && $faraOptiuni === [] && $faraMeta === [] && count($citite['optiuni']) > 20 && count($citite['meta']) > 20,
    json_encode([$faraTabele, $faraOptiuni, $faraMeta]));
$verifica('rândurile Action Scheduler exportate (hook = mailpoet/automation/step) sunt cele pe care le citește importul',
    str_contains((string) file_get_contents($radacina . '/src/Support/ImportWordPress/MailPoet/SursaMailPoet.php'), "WHERE hook = 'mailpoet/automation/step' AND status = 'pending'")
    && ($m['liste']['randuri']['actionscheduler_actions'] ?? '') === "hook = 'mailpoet/automation/step'");

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 5. Restaurarea în oglindă');
$oglinda = $lucru . '/oglinda-wp';
@mkdir($oglinda, 0700);
// rsync --files-from=fisiere.lista, făcut aici cu copy (aceleași căi relative).
foreach (array_filter(explode("\n", (string) file_get_contents($exp . '/fisiere.lista'))) as $rel) {
    @mkdir(dirname($oglinda . '/' . $rel), 0700, true);
    copy($dosarWp . '/' . $rel, $oglinda . '/' . $rel);
}
$root->exec('DROP DATABASE IF EXISTS cms_exp_oglinda');
$root->exec('CREATE DATABASE cms_exp_oglinda CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$restaureaza = static function (array $arg, array $env = []) use ($ruleaza, $radacina, $socket, $utilizator, $parolaDb, $lucru): array {
    return $ruleaza(array_merge([$radacina . '/tools/dev/php.sh', 'tools/migrare-wordpress/restaureaza-export-wp.php', '--utilizator=' . $utilizator, '--gazda=' . $socket,
        '--privat=' . $lucru . '/site/privat'], $arg), $env + ['SITE_DATE_DOSAR' => $lucru . '/pachet'], $parolaDb . "\n");
};
[$cod, $out] = $restaureaza(['--export=' . $exp, '--sha-manifest=' . $sha, '--oglinda=' . $oglinda, '--baza=cms_exp_oglinda', '--plan']);
$verifica('--plan: lanțul, fiecare rând SQL, fișierele; nimic scris (baza goală, fără wp-config.php)', $cod === 0 && str_contains($out, 'PLAN: nimic scris')
    && (int) $root->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'cms_exp_oglinda'")->fetchColumn() === 0
    && !is_file($oglinda . '/wp-config.php'), $out);
[$cod, $out] = $restaureaza(['--export=' . $exp, '--sha-manifest=' . $sha, '--oglinda=' . $oglinda, '--baza=cms_exp_oglinda', '--aplica']);
$verifica('--aplica: GATA, fiecare tabel cu conținutul = exportul', $cod === 0 && str_contains($out, 'GATA: oglinda e în') && !str_contains($out, 'NU'), $out);
$sumeWp = [];
$sumeOgl = [];
foreach ($m['tabele'] as $t => $d) {
    $sumeWp[$t] = (string) $wp->query('CHECKSUM TABLE `wp_' . $t . '`')->fetch()['Checksum'];
    $sumeOgl[$t] = (string) $root->query('CHECKSUM TABLE cms_exp_oglinda.`wp_' . $t . '`')->fetch()['Checksum'];
}
$nefiltrate = array_keys(array_filter($m['tabele'], static fn (array $d): bool => !$d['filtrat']));
$diferite = array_values(array_filter($nefiltrate, static fn (string $t): bool => $sumeWp[$t] !== $sumeOgl[$t]));
$verifica('CHECKSUM TABLE la fel dus-întors pe fiecare tabel copiat întreg (' . count($nefiltrate) . '); filtrate doar options, usermeta, users, mailpoet_settings, '
    . 'wc_download_log, actionscheduler_actions', $diferite === [] && count($nefiltrate) > 30 && str_contains($out, 'CHECKSUM TABLE = exportul'),
    json_encode($diferite) . ' ' . json_encode(array_keys(array_filter($m['tabele'], static fn (array $d): bool => $d['filtrat']))));
$cfg = (string) @file_get_contents($oglinda . '/wp-config.php');
$verifica('wp-config.php sintetic (0600): baza oglinzii, prefixul, fără sări', (fileperms($oglinda . '/wp-config.php') & 0777) === 0600
    && str_contains($cfg, "define('DB_NAME', 'cms_exp_oglinda')") && str_contains($cfg, "\$table_prefix = 'wp_'") && !str_contains($cfg, 'AUTH_KEY'), $cfg);
$verifica('mailpoet-export.json (randatorul MailPoet al instalării) în privat/ (0600), în formatul importului',
    is_file($lucru . '/site/privat/mailpoet-export.json') && (fileperms($lucru . '/site/privat/mailpoet-export.json') & 0777) === 0600
    && (json_decode((string) file_get_contents($lucru . '/site/privat/mailpoet-export.json'), true)['format'] ?? '') === 'andaxi-mailpoet-export/1'
    && count(json_decode((string) file_get_contents($lucru . '/site/privat/mailpoet-export.json'), true)['newslettere'] ?? []) > 0);
// Comparația datelor (N3, pista N: scripts/compara-date-wp.php --wp=<oglinda>) citește oglinda ca importul: ConfigWordPress și SursaWordPress.
$cfgN3 = \App\Support\ImportWordPress\ConfigWordPress::citeste($oglinda);
$sursaN3 = \App\Support\ImportWordPress\SursaWordPress::deschide($cfgN3);
$verifica('wp-config.php al oglinzii citit ca la N3 (scripts/compara-date-wp.php --wp=<oglinda>: ConfigWordPress, SursaWordPress): baza oglinzii, socketul, '
    . 'prefixul; posts și comenzile WooCommerce în ea', $cfgN3->constanta('DB_NAME') === 'cms_exp_oglinda' && $cfgN3->gazdaBazei()['socket'] === $socket
    && $sursaN3->areTabel('posts') && $sursaN3->areTabel('woocommerce_order_items') && $sursaN3->numar('posts', "post_type = 'product'") > 0, $cfgN3->descriere());
// Sursa ține o tranzacție READ ONLY pe baza oglinzii: închisă înainte de restaurarea din nou (DROP TABLE ar aștepta).
$sursaN3 = null;
gc_collect_cycles();
[$cod, $out] = $restaureaza(['--export=' . $exp, '--sha-manifest=' . $sha, '--oglinda=' . $oglinda, '--baza=cms_exp_oglinda', '--aplica']);
$verifica('a doua restaurare (parola din wp-config.php-ul oglinzii): aceleași tabele, GATA', $cod === 0 && str_contains($out, 'GATA'), $out);

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 6. Planul importului din oglindă = planul din WordPress');
$normalizeaza = static function (array $r, string $dosar): string {
    $p = $r['plan'];
    $parti = ['raport' => $p->raport(), 'pagini' => $p->pagini, 'redirecturi' => $p->redirecturi, 'setari' => $p->setari, 'harta' => $p->hartaWp,
        'probleme' => $p->probleme, 'avertismente' => $p->avertismente, 'media' => $p->media, 'magazin' => $p->magazin, 'newsletter' => $p->newsletter];
    return str_replace($dosar, '<WP>', (string) json_encode($parti, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
};
$planOglinda = ImportWordPress::planifica($oglinda, WP_PROBA_URL, [], ['export_mailpoet' => $lucru . '/site/privat/mailpoet-export.json'], $reguli);
$planDirectMp = ImportWordPress::planifica($dosarWp, WP_PROBA_URL, [], ['export_mailpoet' => $lucru . '/site/privat/mailpoet-export.json'], $reguli);
$a = $normalizeaza($planDirectMp, $dosarWp);
$b = $normalizeaza($planOglinda, $oglinda);
$pd = $planDirectMp['plan'];
$verifica('planul importului din oglindă = planul din WordPress (paginile, setările, harta, mediile, magazinul, problemele), cu magazinul planificat',
    $a === $b && $pd->magazin !== null && count($pd->magazin->comenzi) === 3,
    json_encode([$pd->probleme, $pd->magazin?->raport(), $pd->newsletter?->raport()], JSON_UNESCAPED_UNICODE) . ' lungimi ' . strlen($a) . '/' . strlen($b) . '; diferă de la octetul ' . strspn($a ^ $b, "\0") . ': ' . substr($a, max(0, strspn($a ^ $b, "\0") - 200), 400) . ' ≠ ' . substr($b, max(0, strspn($a ^ $b, "\0") - 200), 400));

// Newsletter-ul (pista E) se planifică doar pe drumul capturat: planul lui, direct, pe amândouă (fără cadrele capturii, deci cu NU-urile lor).
$planMp = static function (string $dosar) use ($lucru): string {
    $s = new \App\Support\ImportWordPress\MailPoet\SursaMailPoet(\App\Support\ImportWordPress\SursaWordPress::deschide(
        \App\Support\ImportWordPress\ConfigWordPress::citeste($dosar)), $lucru . '/site/privat/mailpoet-export.json');
    $p = \App\Support\ImportWordPress\MailPoet\PlanMailPoet::fa($s, null, true, []);
    return (string) json_encode([$p, $p->raport()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
};
$mpDirect = $planMp($dosarWp);
$mpOglinda = $planMp($oglinda);
// Planurile țin o tranzacție READ ONLY pe baza oglinzii (SursaWordPress): închise aici, altfel o restaurare din nou (DROP TABLE) așteaptă.
$planOglinda = null;
$planDirect = null;
$pdoRec = null;
gc_collect_cycles();
$verifica('planul newsletter-ului MailPoet (abonații, listele, campaniile, cozile, linkurile, setările, automatizările) din oglindă = din WordPress',
    $mpDirect === $mpOglinda && str_contains($mpDirect, '"abonati":1') === false && preg_match('/"abonati":[1-9]/', $mpDirect) === 1,
    substr($mpDirect, 0, 300) . ' ≠ ' . substr($mpOglinda, 0, 300));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 7. Cititorul strict și refuzurile restaurării');
$bun = "CREATE TABLE `wp_x` (\n  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `v` longtext DEFAULT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
$refuzuri = [
    'DATA DIRECTORY' => $bun . " DATA DIRECTORY='/tmp'",
    'comentariu executabil' => str_replace('ENGINE=InnoDB', '/*!50100 ENGINE=InnoDB */', $bun),
    'a doua instrucțiune' => $bun . '; DROP DATABASE cms_dev',
    'coloană calculată' => str_replace('`v` longtext DEFAULT NULL', '`v` longtext AS (LOAD_FILE(\'/etc/passwd\')) VIRTUAL', $bun),
    'cheie străină' => str_replace('PRIMARY KEY (`id`)', 'PRIMARY KEY (`id`), CONSTRAINT `f` FOREIGN KEY (`id`) REFERENCES `mysql`.`user` (`id`)', $bun),
    'motorul CONNECT' => str_replace('ENGINE=InnoDB', 'ENGINE=CONNECT', $bun),
    'CREATE … SELECT' => $bun . ' SELECT * FROM mysql.user',
    'tabel în altă bază' => str_replace('`wp_x`', '`mysql`.`wp_x`', $bun),
    'DEFAULT calculat' => str_replace('`v` longtext DEFAULT NULL', '`v` varchar(10) DEFAULT (USER())', $bun),
    'UNION (MERGE)' => $bun . ' UNION=(`wp_users`)',
];
$prinse = [];
foreach ($refuzuri as $ce => $sql) {
    try {
        CititorSql::creare($sql);
    } catch (EroareImport) {
        $prinse[] = $ce;
    }
}
$c = CititorSql::creare($bun);
$verifica('CREATE TABLE: fiecare încărcătură plantată refuzată (' . count($refuzuri) . '); cel bun refăcut fără nimic în plus',
    count($prinse) === count($refuzuri) && $c['tabel'] === 'wp_x' && CititorSql::ddl($c, 'wp_x', static fn (string $s): string => "'" . $s . "'", static fn (string $s): string => $s)
    === "CREATE TABLE `wp_x` (\n  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,\n  `v` LONGTEXT NULL DEFAULT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    json_encode(array_diff(array_keys($refuzuri), $prinse)));
$antet = CititorSql::antet('wp_x', ['id', 'v']);
$randuri = [
    'un șir între ghilimele' => $antet . "(1,'abc');",
    'o funcție' => $antet . '(1,LOAD_FILE(0x2F));',
    'o a doua instrucțiune' => $antet . "(1,X'41'); DROP TABLE wp_users;",
    'alt tabel' => CititorSql::antet('wp_users', ['id', 'v']) . "(1,X'41');",
    'altă listă de coloane' => CititorSql::antet('wp_x', ['id', 'user_pass']) . "(1,X'41');",
    'prea puține valori' => $antet . '(1);',
    'două tupluri' => $antet . "(1,X'41'),(2,X'42');",
    'hexa impar' => $antet . "(1,X'414');",
    'hexa cu litere mici' => $antet . "(1,X'4a');",
    'un comentariu' => $antet . "(1,X'41')/*x*/;",
    'o subinterogare' => $antet . '(1,(SELECT 1));',
];
$prinseR = [];
foreach ($randuri as $ce => $l) {
    try {
        CititorSql::rand($l, $antet, 2);
    } catch (EroareImport) {
        $prinseR[] = $ce;
    }
}
$verifica('INSERT: fiecare rând plantat refuzat (' . count($randuri) . '); unul bun trece (NULL, numere, X\'…\')', count($prinseR) === count($randuri)
    && CititorSql::rand($antet . "(-1.5e3,X'00FF');", $antet, 2) === "(-1.5e3,X'00FF')" && CititorSql::rand($antet . '(NULL,NULL);', $antet, 2) === '(NULL,NULL)',
    json_encode(array_diff(array_keys($randuri), $prinseR)));
// Un export schimbat: o bucată, un tabel din afara listei în manifest, sha-ul manifestului.
$schimbat = $lucru . '/export-schimbat';
exec('cp -a ' . escapeshellarg($exp) . ' ' . escapeshellarg($schimbat));
$gz = gzdecode((string) file_get_contents($schimbat . '/sql/users.0001.sql.gz'));
file_put_contents($schimbat . '/sql/users.0001.sql.gz', gzencode((string) $gz . "-- adăugat pe drum\n"));
$refuz = static function (callable $f): string {
    try {
        $f();
        return '';
    } catch (EroareImport $e) {
        return $e->getMessage();
    }
};
$r1 = $refuz(static fn () => Restaurare::manifest($schimbat, $sha));
$mm = json_decode((string) file_get_contents($exp . '/manifest.json'), true);
$mm['tabele']['woocommerce_api_keys'] = $mm['tabele']['users'];
$mm['tabele']['woocommerce_api_keys']['nume'] = 'wp_woocommerce_api_keys';
file_put_contents($schimbat . '/manifest.json', $tm = json_encode($mm));
copy($exp . '/sql/users.0001.sql.gz', $schimbat . '/sql/users.0001.sql.gz');
$r2 = $refuz(static fn () => Restaurare::manifest($schimbat, hash('sha256', $tm)));
$r3 = $refuz(static fn () => Restaurare::manifest($exp, str_repeat('0', 64)));
// O bucată cu un rând nepermis, cu manifestul refăcut ca să treacă de sha256 (site-ul vechi compromis își poate face exportul cum vrea).
$mm = json_decode((string) file_get_contents($exp . '/manifest.json'), true);
$rau = gzencode(CititorSql::antet('wp_users', $mm['tabele']['users']['coloane']) . "(1,'x');\n");
file_put_contents($schimbat . '/sql/users.0001.sql.gz', $rau);
$mm['tabele']['users']['piese'][1]['sha256'] = hash('sha256', $rau);
file_put_contents($schimbat . '/manifest.json', $tm = json_encode($mm));
$r4 = $refuz(static function () use ($schimbat, $tm): void {
    $x = Restaurare::manifest($schimbat, hash('sha256', $tm));
    Restaurare::verificaSql($schimbat, $x);
});
// Un manifest „semnat” de site-ul vechi care ridică limita decomprimării (bucăți de 4 GB: o bombă gz) sau dă o cheie din afara coloanelor.
$mm = json_decode((string) file_get_contents($exp . '/manifest.json'), true);
$mm['piesa_octeti'] = 4 * 1073741824;
file_put_contents($schimbat . '/manifest.json', $tm = json_encode($mm));
$r5 = $refuz(static fn () => Restaurare::manifest($schimbat, hash('sha256', $tm)));
$mm = json_decode((string) file_get_contents($exp . '/manifest.json'), true);
$mm['tabele']['options']['cheie'] = ['nu_exista'];
file_put_contents($schimbat . '/manifest.json', $tm = json_encode($mm));
$r6 = $refuz(static fn () => Restaurare::manifest($schimbat, hash('sha256', $tm)));
$verifica('restaurarea refuză: o bucată schimbată pe drum (sha256), un tabel din afara listei în manifest, alt sha256 al manifestului, un rând nepermis '
    . 'într-un export „semnat” de site-ul vechi, bucăți peste 64 MB (limita decomprimării), o cheie din afara coloanelor', str_contains($r1, 'sha256')
    && str_contains($r2, 'lista albă') && str_contains($r3, 'sha256') && $r4 !== '' && str_contains($r5, 'piesa_octeti') && str_contains($r6, 'cheia'),
    json_encode([$r1, $r2, $r3, $r4, $r5, $r6], JSON_UNESCAPED_UNICODE));
[$cod, $out] = $restaureaza(['--export=' . $exp, '--sha-manifest=' . $sha, '--oglinda=' . $lucru . '/public_html/oglinda', '--baza=cms_exp_oglinda', '--plan']);
$root->exec('DROP DATABASE IF EXISTS cms_exp_strain');
$root->exec('CREATE DATABASE cms_exp_strain');
$root->exec('CREATE TABLE cms_exp_strain.settings (k VARCHAR(10))');
[$cod2, $out2] = $restaureaza(['--export=' . $exp, '--sha-manifest=' . $sha, '--oglinda=' . $oglinda, '--baza=cms_exp_strain', '--plan']);
$verifica('restaurarea refuză oglinda sub un docroot (public_html) și baza altui site (un tabel care nu e al exportului)', $cod === 1 && str_contains($out, 'docroot')
    && $cod2 === 1 && str_contains($out2, 'nu e al exportului'), $out . $out2);
file_put_contents($oglinda . '/wp-content/uploads/2024/05/plantat.jpg', "\xFF\xD8\xFF<?php system(\$_GET['c']); ?>");
file_put_contents($lucru . '/fisiere-plus.tsv', '');
[$cod, $out] = $restaureaza(['--export=' . $exp, '--sha-manifest=' . $sha, '--oglinda=' . $oglinda, '--baza=cms_exp_oglinda', '--plan']);
$verifica('un fișier în plus în oglindă (o poză cu PHP plantată): NU', $cod === 1 && str_contains($out, 'plantat.jpg'), $out);
[$codP, $outP] = $restaureaza(['--export=' . $exp, '--sha-manifest=' . $sha, '--oglinda=' . $oglinda, '--baza=cms_exp_oglinda', '--curata-oglinda', '--plan']);
$ramas = is_file($oglinda . '/wp-content/uploads/2024/05/plantat.jpg');
[$codA, $outA] = $restaureaza(['--export=' . $exp, '--sha-manifest=' . $sha, '--oglinda=' . $oglinda, '--baza=cms_exp_oglinda', '--curata-oglinda', '--aplica']);
clearstatcache();
$verifica('--curata-oglinda (după un export nou): la plan doar numărat, la --aplica fișierul în plus șters', $codP === 0 && $ramas
    && str_contains($outP, '1 care nu mai sunt în export de șters') && $codA === 0 && !is_file($oglinda . '/wp-content/uploads/2024/05/plantat.jpg'),
    $outP . $outA);

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 8. --anonimizeaza');
$root->exec('DROP DATABASE IF EXISTS cms_exp_anonim');
$root->exec('CREATE DATABASE cms_exp_anonim CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$oglindaA = $lucru . '/oglinda-anonim';
exec('cp -a ' . escapeshellarg($oglinda) . ' ' . escapeshellarg($oglindaA));
unlink($oglindaA . '/wp-config.php');
// Semnul unei restaurări reușite (neanonimizate, al aceluiași manifest) nu supraviețuiește uneia oprite după încărcare, înaintea
// anonimizării: altfel adopta-wp.sh --din-export ar lua drept exportul final o bază pe jumătate făcută.
$semnInainte = is_file($oglindaA . '/.andaxi-oglinda.json');
[$cod, $out] = $restaureaza(['--export=' . $exp, '--sha-manifest=' . $sha, '--oglinda=' . $oglindaA, '--baza=cms_exp_anonim', '--anonimizeaza', '--aplica'],
    ['PLATFORMA_TEST_OPRESTE_DUPA' => 'restaurare:incarcat']);
clearstatcache();
$verifica('o restaurare oprită după încărcare (înaintea anonimizării): semnul oglinzii de dinainte e șters, deci adoptarea n-o ia drept exportul final',
    $semnInainte && $cod === 9 && !is_file($oglindaA . '/.andaxi-oglinda.json'), json_encode([$semnInainte, $cod, is_file($oglindaA . '/.andaxi-oglinda.json')])
    . ' ' . substr($out, -600));
[$cod, $out] = $restaureaza(['--export=' . $exp, '--sha-manifest=' . $sha, '--oglinda=' . $oglindaA, '--baza=cms_exp_anonim', '--anonimizeaza', '--aplica']);
$an = $conectare('cms_exp_anonim');
$personale = [];
foreach (['SELECT user_email AS v FROM wp_users WHERE ID >= 10', 'SELECT display_name AS v FROM wp_users WHERE ID >= 10', 'SELECT email AS v FROM wp_mailpoet_subscribers',
    'SELECT first_name AS v FROM wp_mailpoet_subscribers', 'SELECT phone AS v FROM wp_wc_order_addresses', 'SELECT address_1 AS v FROM wp_wc_order_addresses',
    'SELECT billing_email AS v FROM wp_wc_orders', 'SELECT ip_address AS v FROM wp_wc_orders', "SELECT meta_value AS v FROM wp_usermeta WHERE meta_key IN ('billing_phone', 'first_name')",
    "SELECT meta_value AS v FROM wp_wc_orders_meta WHERE meta_key = '_billing_cnp'", 'SELECT unsubscribe_token AS v FROM wp_mailpoet_subscribers',
    "SELECT meta_value AS v FROM wp_woocommerce_order_itemmeta WHERE meta_key = 'Participant'", 'SELECT value AS v FROM wp_mailpoet_subscriber_custom_field',
    "SELECT 'jurnal.proba@example.test' AS v"] as $q) {
    foreach ($wp->query($q)->fetchAll(PDO::FETCH_COLUMN) as $v) {
        if (is_string($v) && strlen(trim($v)) >= 4) {
            $personale[] = trim($v);
        }
    }
}
$personale = array_values(array_unique($personale));
$dump = '';
// Conținutul public (corpul emailurilor MailPoet și randarea lor, paginile) poate avea adresa firmei: nu e a unui client.
foreach (array_diff($an->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), ['wp_mailpoet_newsletters', 'wp_mailpoet_sending_queues', 'wp_posts']) as $t) {
    foreach ($an->query('SELECT * FROM `' . $t . '`')->fetchAll(PDO::FETCH_NUM) as $r) {
        $dump .= implode("\x1F", array_map('strval', $r)) . "\n";
    }
}
$ramase = array_values(array_filter($personale, static fn (string $v): bool => stripos($dump, $v) !== false));
$cereri = implode("\x1F", array_map(static fn (array $r): string => implode("\x1F", $r),
    $an->query("SELECT post_title, post_content, post_password FROM wp_posts WHERE post_type = 'user_request'")->fetchAll(PDO::FETCH_NUM)));
if (str_contains($cereri, 'cerere.proba@example.test') || str_contains($cereri, 'cheie-proba')) {
    $ramase[] = 'user_request: ' . $cereri;
}
$emailCont = (string) $an->query('SELECT user_email FROM wp_users WHERE ID = (SELECT customer_id FROM wp_wc_orders WHERE customer_id > 0 LIMIT 1)')->fetchColumn();
$emailComanda = (string) $an->query('SELECT billing_email FROM wp_wc_orders WHERE customer_id > 0 LIMIT 1')->fetchColumn();
$emailContVechi = (string) $wp->query('SELECT user_email FROM wp_users WHERE ID = (SELECT customer_id FROM wp_wc_orders WHERE customer_id > 0 LIMIT 1)')->fetchColumn();
$emailComandaVechi = (string) $wp->query('SELECT billing_email FROM wp_wc_orders WHERE customer_id > 0 LIMIT 1')->fetchColumn();
$verifica('anonimizată: niciuna din ' . count($personale) . ' valori personale ale fixturii (emailuri, nume, telefoane, adrese, IP-uri; și câmpul unui plugin '
    . 'de facturare, participantul de pe produsul comandat, jetonul de dezabonare, câmpul MailPoet, jurnalul automatizării, cererea de date) nu rămâne în oglindă',
    $cod === 0 && str_contains($out, '(anonimizată)') && count($personale) > 15 && $ramase === [], json_encode($ramase, JSON_UNESCAPED_UNICODE) . ' ' . $out);
$verifica('aceeași adresă → aceeași adresă nouă în tabele diferite (contul și comanda lui), @exemplu.invalid',
    str_ends_with($emailCont, '@exemplu.invalid') && (strcasecmp($emailContVechi, $emailComandaVechi) === 0) === ($emailCont === $emailComanda), json_encode([$emailCont, $emailComanda]));
$planA = ImportWordPress::planifica($oglindaA, WP_PROBA_URL, [], ['export_mailpoet' => $lucru . '/site/privat/mailpoet-export.json'], $reguli);
$verifica('planul importului din oglinda anonimizată: aceleași numere (produse, conturi, comenzi, cupoane, abonați), aceleași NU-uri',
    $planA['plan']->raport() === $pd->raport() && $planA['plan']->probleme === $pd->probleme && $planA['plan']->magazin?->raport() === $pd->magazin->raport(),
    json_encode([$planA['plan']->probleme, $pd->probleme], JSON_UNESCAPED_UNICODE));
$anon = new Anonimizare($an, 'wp_', 'cheie');
$verifica('emailurile din valorile serializate: înlocuite cu serializarea refăcută', ($s = $anon->emailuriDin(serialize(['recipient' => 'Ana@Example.test, b@example.test'])))
    !== '' && is_array($u = unserialize($s)) && preg_match('/^c[0-9a-f]{12}@exemplu\.invalid, c[0-9a-f]{12}@exemplu\.invalid$/', (string) $u['recipient']) === 1
    && $anon->valoare('email', ' ana@example.test ') === $anon->valoare('email', 'Ana@Example.test'), $s);

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 9. Mentenanța și adresele');
[$cod, $out] = $exporta(['mentenanta=porneste']);
$mt = (string) @file_get_contents($dosarWp . '/.maintenance');
preg_match('/\$upgrading = ([0-9]+);/', $mt, $x);
$verifica('mentenanta=porneste: .maintenance cu $upgrading peste ~12 ore (WordPress o ține cât time() - $upgrading < 600)', $cod === 0
    && (int) ($x[1] ?? 0) > time() + 11 * 3600, $out . $mt);
[$cod, $out] = $exporta(['mentenanta=opreste']);
$verifica('mentenanta=opreste: .maintenance a exportului ștearsă', $cod === 0 && !file_exists($dosarWp . '/.maintenance'), $out);
file_put_contents($dosarWp . '/.maintenance', "<?php \$upgrading = time();\n");
[$cod, $out] = $exporta(['mentenanta=opreste']);
$verifica('o .maintenance străină (o actualizare WordPress) nu se șterge: NU', $cod === 1 && file_exists($dosarWp . '/.maintenance'), $out);
unlink($dosarWp . '/.maintenance');
$adr = json_decode((string) file_get_contents($exp . '/adrese.json'), true);
$cai = array_column((array) ($adr['adrese'] ?? []), 'cale');
$feluri = array_unique(array_column((array) ($adr['adrese'] ?? []), 'fel'));
$verifica('adrese.json: prima pagină, paginile, produsele publicate (nu ciorna), categoriile de produse, 404, căutarea, răspunsurile; felurile capturii',
    in_array('/', $cai, true) && in_array('/camere/', $cai, true) && in_array('/product/atelier-online-de-proba/', $cai, true) && !in_array('/product/produs-in-ciorna/', $cai, true)
    && array_filter($cai, static fn (string $c): bool => str_starts_with($c, '/product-category/')) !== [] && in_array('/{aleator}-inexistent/', $cai, true)
    && array_diff($feluri, \App\Support\ImportWordPress\Captura\ListaAdrese::FELURI) === [], json_encode($cai));
$lista = \App\Support\ImportWordPress\Captura\ListaAdrese::dinFisier($exp . '/adrese.json', WP_PROBA_URL, 'aleator');
$verifica('captureaza-wordpress.php --lista= o primește (ListaAdrese::dinFisier)', count($lista) === count($adr['adrese']));
// Același fișier merge la comparația HTTP (N1, pista N: tools/verificare/paritate-http.php --adrese=): citit cu forma lui (formatul, felurile
// capturii), fiecare rând, {aleator} rezolvat, și nicio adresă refuzată de regula adreselor (deci exportul nu cere nimic nesigur de pe live).
require_once $radacina . '/tools/verificare/lib/paritate-http.php';
$n1 = \Unelte\Verificare\ParitateHttp::citesteAdrese($exp . '/adrese.json');
$refuzateN1 = array_values(array_filter(array_map(static fn (array $a): ?string => ($motiv = \Unelte\Verificare\AdreseSigure::refuz($a['cale'])) !== null
    ? $a['cale'] . ': ' . $motiv : null, $n1)));
$caiExport = array_column($adr['adrese'], 'cale');
$verifica('paritate-http.php (N1) primește adrese.json-ul exportului (ParitateHttp::citesteAdrese): fiecare rând, aceleași feluri și căi, {aleator} '
    . 'rezolvat; nicio adresă refuzată de regula adreselor (AdreseSigure)', ($adr['format'] ?? '') === \Unelte\Verificare\ParitateHttp::FORMAT_ADRESE
    && array_column($n1, 'fel') === array_column($adr['adrese'], 'fel') && count($n1) === count($adr['adrese'])
    && array_filter($n1, static fn (array $a): bool => str_contains($a['cale'], '{aleator}')) === []
    && array_values(array_column(array_filter($n1, static fn (array $a): bool => !in_array($a['cale'], $caiExport, true)), 'fel')) === ['cautare', '404']
    && $refuzateN1 === [], json_encode([$refuzateN1, array_slice($n1, 0, 5)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

// ---------------------------------------------------------------------------------------------------------------------
$scrie('');
$scrie('== 10. Comenzile venite după mutare (decizia 7: lista din admin în primele 48 de ore)');
$root->exec('DROP DATABASE IF EXISTS cms_exp_strain');
$root->exec('CREATE DATABASE cms_exp_strain');
$sd = $conectare('cms_exp_strain');
$sd->exec('CREATE TABLE orders (id INT PRIMARY KEY, wc_id BIGINT NULL, created_at TIMESTAMP NULL, deleted_at DATETIME NULL)');
$sd->exec('CREATE TABLE import_amprente (id INT PRIMARY KEY, scris_la DATETIME NOT NULL)');
$mutare = date('Y-m-d H:i:s', time() - 3600);
$sd->prepare('INSERT INTO import_amprente VALUES (1, ?), (2, ?)')->execute([date('Y-m-d H:i:s', time() - 86400 * 3), $mutare]);
$sd->prepare('INSERT INTO orders VALUES (1, 7001, ?, NULL), (2, NULL, ?, NULL), (3, NULL, ?, NULL), (4, NULL, ?, ?), (5, NULL, ?, NULL)')->execute([
    date('Y-m-d H:i:s', time() - 7200), date('Y-m-d H:i:s', time() - 7200), date('Y-m-d H:i:s', time() - 60), date('Y-m-d H:i:s', time() - 60),
    date('Y-m-d H:i:s'), date('Y-m-d H:i:s', time() - 30)]);
$cdm = \App\Support\MagazinWc\ComenziDupaMutare::class;
[$unde, $par] = $cdm::conditie($sd);
$q = $sd->prepare('SELECT id FROM orders WHERE deleted_at IS NULL AND ' . implode(' AND ', $unde) . ' ORDER BY id');
$q->execute($par);
$verifica('momentul mutării = ultimul import (import_amprente); comenzile site-ului (fără wc_id) de atunci, neșterse: 3 și 5 (nu cea importată, nu cea de '
    . 'dinainte, nu cea ștearsă); mesajul în primele 48 de ore, cu numărul; după 48 de ore, nimic', $cdm::moment($sd) === $mutare
    && $q->fetchAll(PDO::FETCH_COLUMN) === [3, 5] && $cdm::numar($sd) === 2 && str_contains($cdm::mesaj($sd), 'Comenzi venite după mutare')
    && str_contains($cdm::mesaj($sd), ': 2.') && $cdm::inFereastra($sd) && !$cdm::inFereastra($sd, time() + 48 * 3600), $cdm::mesaj($sd));
file_put_contents($lucru . '/pachet/wp-compat.json', '{"slash_final": true}');
DateSite::reseteaza($lucru . '/pachet');
WpCompat::reseteaza();
[$undeFara] = $cdm::conditie($sd);
$verifica('fără magazin_wc (orice alt site): niciun moment, niciun mesaj, filtrul nu potrivește nimic', $cdm::moment($sd) === null && $cdm::mesaj($sd) === ''
    && $undeFara === ['1 = 0']);
$sd = null;

$scrie('');
$scrie('Rezultat: ' . $trecute . ' trecute, ' . $esuate . ' eșuate');
exit($esuate === 0 ? 0 : 1);
