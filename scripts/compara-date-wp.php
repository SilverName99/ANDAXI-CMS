<?php

declare(strict_types=1);

/**
 * Comparația datelor magazinului: oglinda WordPress (exportul restaurat pe găzduirea noastră, pista M) față de baza site-ului nou
 * (N3 din pista N a mutării unui site WooCommerce; docs/MAGAZIN-WC.md, „N. Comparația site vechi – site nou”). O rulează
 * proprietarul pe server, după import, prin linia de comandă a site-ului (baza nouă din site/.env):
 *
 *   $PHP ~/platforma/bin/platforma --site=<domeniu> scripts/compara-date-wp.php --wp=<dosarul oglinzii WordPress> \
 *       --iesire=<dosar nou, în afara repo-ului> [--url=https://<site-ul nou> [--poarta=verificare] [--calendar=/<pagina calendarului>/]]
 *
 * Ambele baze se citesc DOAR (oglinda prin SursaWordPress: sesiunea READ ONLY, un instantaneu; baza nouă într-o tranzacție
 * READ ONLY), iar valorile WooCommerce se citesc din tabelele WordPress direct, nu din planul importului (o greșeală a planului
 * n-ar fi văzută de o comparație făcută cu el):
 *
 *  - **comenzile** pe stare (HPOS sau postările `shop_order`, fără ciornele checkout-ului și gunoi): câte și suma totalurilor, față
 *    de `orders` cu `wc_id` (starea WooCommerce din `wc_status`); comenzile plasate pe site-ul nou (fără `wc_id`) doar numărate;
 *  - **produsele** (`product`, după `products.wc_id`): starea (publicat = activ), prețul, reducerea și perioada ei (ca momente:
 *    `_sale_price_dates_from/_to` față de `sale_price_periods_json`; una fără date față de `sale_price`), stocul gestionat,
 *    „epuizat”, datele evenimentelor (`_available_dates` față de `produse_date` active); produsele care lipsesc într-o parte;
 *  - cu `--url`, **paginile site-ului nou**: pe pagina fiecărui produs activ, prețul afișat (`.price`: cel redus în `<ins>` și cel
 *    întreg în `<del>`, sau unul singur) față de prețul de acum din oglindă, citit cu separatorii magazinului; cu `--calendar`,
 *    `data-events` al calendarului (`div.wc-products-calendar`): fiecare zi a fiecărui produs (id-ul WooCommerce) și `price_label`
 *    față de oglindă. Doar GET, fără cookie, o cerere pe secundă (`--pauza`, mai puțin doar pe calculatorul tău), parola porții
 *    copiei doar în VERIFICARE_POARTA_PAROLA.
 *
 * Ieșirea: pe ecran și în `--iesire` (0700; compara-date.txt și compara-date.json, 0600): doar numere, stări, id-uri WooCommerce
 * și slug-uri de produse (publice), niciun nume, nicio adresă, niciun email. Cod de ieșire: 0 „LA FEL”, 1 „DIFERĂ”, 2 refuzat
 * (argumentele, oglinda, ieșirea în repo), fără nimic citit.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../bootstrap.php';

use App\Support\Database;
use App\Support\ImportWordPress\ConfigWordPress;
use App\Support\ImportWordPress\SursaWordPress;
use App\Support\MagazinWc\Produse;
use App\Support\MagazinWc\Setari;

$refuz = static function (string $motiv): never {
    fwrite(STDERR, 'REFUZAT: ' . $motiv . ". N-am citit nimic.\n");
    exit(2);
};
$o = ['wp' => null, 'iesire' => null, 'url' => null, 'poarta' => null, 'calendar' => null, 'pauza' => '1'];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(wp|iesire|url|poarta|calendar|pauza)=(.+)$/s', $arg, $m) === 1) {
        $o[$m[1]] = $m[2];
    } else {
        $refuz('argument necunoscut: ' . (preg_match('/^--[a-z-]{1,30}/', $arg, $m) === 1 ? $m[0] : '(fără --)') . ' (vezi capul fișierului; parola porții doar în '
            . 'VERIFICARE_POARTA_PAROLA)');
    }
}
if ($o['wp'] === null || !is_dir((string) $o['wp'])) {
    $refuz('--wp=<dosarul oglinzii WordPress> (cu wp-config.php-ul ei) lipsește sau nu e un dosar');
}
if ($o['iesire'] === null) {
    $refuz('lipsește --iesire=<dosar> (în afara repo-ului)');
}
$iesire = rtrim(str_starts_with((string) $o['iesire'], '/') ? (string) $o['iesire'] : getcwd() . '/' . $o['iesire'], '/');
$parinte = realpath(dirname($iesire));
$repo = (string) realpath(dirname(__DIR__));
if ($parinte === false || !is_writable($parinte)) {
    $refuz('dosarul în care se face --iesire nu există sau nu se poate scrie');
}
$iesire = $parinte . '/' . basename($iesire);
if (in_array(basename($iesire), ['.', '..'], true) || $iesire === $repo || str_starts_with($iesire . '/', $repo . '/')) {
    $refuz('--iesire e în repo: raportul are datele unui magazin real, deci stă în afara lui');
}
if (file_exists($iesire) && (!is_dir($iesire) || array_diff((array) scandir($iesire), ['.', '..']) !== [])) {
    $refuz('--iesire=' . $iesire . ' există și nu e un dosar gol');
}
$url = null;
$local = false;
if ($o['url'] !== null) {
    $p = parse_url(rtrim((string) $o['url'], '/'));
    if (!is_array($p) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true) || ($p['host'] ?? '') === '' || isset($p['path']) || isset($p['query'])
        || isset($p['user'])) {
        $refuz('--url e adresa site-ului nou, fără cale (de exemplu https://exemplu.ro)');
    }
    $local = in_array(strtolower(trim((string) $p['host'], '[]')), ['127.0.0.1', 'localhost', '::1'], true);
    if (!$local && strtolower((string) $p['scheme']) !== 'https') {
        $refuz('--url: un site care nu e pe calculatorul tău se cere doar pe https');
    }
    $url = rtrim((string) $o['url'], '/');
}
if (preg_match('/^[0-9]{1,2}(\.[0-9]{1,3})?$/', (string) $o['pauza']) !== 1 || (!$local && (float) $o['pauza'] < 1.0)) {
    $refuz('--pauza e în secunde, cel puțin 1 pe un site care nu e pe calculatorul tău');
}
if ($o['calendar'] !== null && ($url === null || preg_match('#^/[^?\#\s]*$#', (string) $o['calendar']) !== 1)) {
    $refuz('--calendar=/<calea paginii calendarului>/ cere și --url');
}
$parola = null;
if ($o['poarta'] !== null) {
    $parola = (string) getenv('VERIFICARE_POARTA_PAROLA');
    if ($url === null || preg_match('/^[A-Za-z0-9._-]{1,64}$/', (string) $o['poarta']) !== 1 || $parola === '') {
        $refuz('--poarta=<utilizator> cere --url și parola porții în VERIFICARE_POARTA_PAROLA');
    }
}

// ── Cele două baze, doar citite ─────────────────────────────────────────────────────────────────────────────────────────────
try {
    $w = SursaWordPress::deschide(ConfigWordPress::citeste((string) $o['wp']));
} catch (Throwable $e) {
    $refuz('oglinda WordPress: ' . $e->getMessage());
}
$config = require __DIR__ . '/../config/app.php';
try {
    $db = Database::connection((array) ($config['db'] ?? []));
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('SET SESSION TRANSACTION READ ONLY');
    $db->exec('START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT');
} catch (Throwable) {
    $refuz('baza site-ului nou nu răspunde (site/.env; rulezi prin bin/platforma --site=<domeniu>)');
}
if (!$w->areTabel('posts') || (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' "
    . "AND COLUMN_NAME = 'wc_id'")->fetchColumn() !== 1) {
    $refuz('baza site-ului nou n-are importul WooCommerce (products.wc_id): rulezi după import');
}

$linii = [];
$diferente = [];
$spune = static function (string $t) use (&$linii): void {
    echo $t, "\n";
    $linii[] = $t;
};
$dif = static function (string $ce, string $detalii) use (&$diferente): void {
    $diferente[] = ['ce' => $ce, 'detalii' => $detalii];
};
$bani = static fn (mixed $v): ?string => $v === null || trim((string) $v) === '' ? null : number_format(round((float) str_replace(',', '.', (string) $v), 2), 2, '.', '');
$zona = new DateTimeZone((string) ($w->optiune('timezone_string', '') ?: 'Europe/Bucharest'));
$moment = static function (mixed $ts) use ($zona): ?string {
    $v = trim((string) $ts);
    return $v === '' || preg_match('/^\d{1,12}$/', $v) !== 1 || (int) $v === 0 ? null : (new DateTimeImmutable('@' . $v))->setTimezone($zona)->format('Y-m-d H:i:s');
};
$acum = (new DateTimeImmutable('now', $zona))->format('Y-m-d H:i:s');
$spune('Comparația datelor (N3): oglinda WordPress ' . basename((string) realpath((string) $o['wp'])) . ' față de baza site-ului nou; ambele doar citite; ' . $acum);

// ── Comenzile pe stare ──────────────────────────────────────────────────────────────────────────────────────────────────────
$sarite = ['checkout-draft', 'trash', 'auto-draft', 'draft'];
$stare = static fn (string $s): string => str_starts_with($s, 'wc-') ? substr($s, 3) : $s;
$comenziWp = [];
$hpos = $w->optiune('woocommerce_custom_orders_table_enabled', 'no') === 'yes' && $w->areTabel('wc_orders');
if ($hpos) {
    foreach ($w->randuri('SELECT status, COUNT(*) AS n, SUM(total_amount) AS suma FROM ' . $w->t('wc_orders') . " WHERE type = 'shop_order' GROUP BY status") as $r) {
        $comenziWp[$stare((string) $r['status'])] = ['n' => (int) $r['n'], 'suma' => (float) $r['suma']];
    }
} else {
    foreach ($w->randuri('SELECT p.post_status AS status, COUNT(*) AS n, SUM(CAST(m.meta_value AS DECIMAL(20,4))) AS suma FROM ' . $w->t('posts') . ' p LEFT JOIN '
        . $w->t('postmeta') . " m ON m.post_id = p.ID AND m.meta_key = '_order_total' WHERE p.post_type = 'shop_order' GROUP BY p.post_status") as $r) {
        $comenziWp[$stare((string) $r['status'])] = ['n' => (int) $r['n'], 'suma' => (float) $r['suma']];
    }
}
$comenziWp = array_diff_key($comenziWp, array_flip($sarite));
$comenziNoi = [];
foreach ($db->query('SELECT wc_status AS status, COUNT(*) AS n, SUM(total) AS suma FROM orders WHERE wc_id IS NOT NULL GROUP BY wc_status')->fetchAll() as $r) {
    $comenziNoi[$stare((string) $r['status'])] = ['n' => (int) $r['n'], 'suma' => (float) $r['suma']];
}
$plasateNou = (int) $db->query('SELECT COUNT(*) FROM orders WHERE wc_id IS NULL')->fetchColumn();
$stari = array_unique(array_merge(array_keys($comenziWp), array_keys($comenziNoi)));
sort($stari);
$spune('');
$spune('Comenzile pe stare (' . ($hpos ? 'HPOS' : 'postările shop_order') . '; fără ' . implode(', ', $sarite) . '): stare | oglinda: câte, suma | site-ul nou: câte, suma');
foreach ($stari as $s) {
    $a = $comenziWp[$s] ?? ['n' => 0, 'suma' => 0.0];
    $b = $comenziNoi[$s] ?? ['n' => 0, 'suma' => 0.0];
    $la = $a['n'] === $b['n'] && $bani($a['suma']) === $bani($b['suma']);
    $spune(sprintf('  %-4s %-14s %6d %14s | %6d %14s', $la ? 'OK' : 'NU', $s, $a['n'], $bani($a['suma']), $b['n'], $bani($b['suma'])));
    if (!$la) {
        $dif('comenzi', $s . ': ' . $a['n'] . ' / ' . $bani($a['suma']) . ' → ' . $b['n'] . ' / ' . $bani($b['suma']));
    }
}
$spune('  INFO comenzi plasate pe site-ul nou (fără wc_id, necomparate): ' . $plasateNou);

// ── Produsele ───────────────────────────────────────────────────────────────────────────────────────────────────────────────
$produseWp = [];
foreach ($w->postari(['product'], ['publish', 'private', 'draft', 'pending', 'future']) as $p) {
    $produseWp[(int) $p['ID']] = ['stare' => (string) $p['post_status'], 'slug' => (string) $p['post_name']];
}
$meta = $w->meta(array_keys($produseWp), ['_regular_price', '_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to', '_manage_stock', '_stock',
    '_stock_status', '_available_dates']);
$produseNoi = [];
foreach ($db->query('SELECT id, wc_id, slug, price, sale_price, sale_price_periods_json, stock, out_of_stock, is_active FROM products WHERE wc_id IS NOT NULL')->fetchAll() as $r) {
    $produseNoi[(int) $r['wc_id']] = $r;
}
$dateNoi = [];
if ((int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produse_date'")->fetchColumn() === 1) {
    foreach ($db->query('SELECT p.wc_id, d.data_inceput FROM produse_date d JOIN products p ON p.id = d.product_id WHERE d.activ = 1 AND p.wc_id IS NOT NULL '
        . 'ORDER BY d.data_inceput')->fetchAll() as $r) {
        $dateNoi[(int) $r['wc_id']][] = (string) $r['data_inceput'];
    }
}
/** Prețul de acum al unui produs din oglindă: cel redus în perioada lui (sau fără perioadă), altfel cel întreg. */
$pretAcum = static function (array $m) use ($bani, $moment, $acum): array {
    $intreg = $bani($m['_regular_price'] ?? null) ?? $bani($m['_price'] ?? null);
    $redus = $bani($m['_sale_price'] ?? null);
    $de = $moment($m['_sale_price_dates_from'] ?? '');
    $pana = $moment($m['_sale_price_dates_to'] ?? '');
    $activ = $redus !== null && ($de === null || $de <= $acum) && ($pana === null || $acum <= $pana);
    return ['intreg' => $intreg, 'redus' => $activ ? $redus : null];
};
/** Zilele `_available_dates` ale unui produs (lista desfăcută de SursaWordPress::meta, sau textul ei serializat). @return list<string> */
$zileDin = static function (array $m): array {
    $z = $m['_available_dates'] ?? [];
    $z = is_string($z) ? SursaWordPress::desface($z) : $z;
    return is_array($z) ? array_values(array_filter(array_map('strval', $z), static fn (string $x): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $x) === 1)) : [];
};
$numarProduse = ['comparate' => 0, 'lipsa_pe_nou' => 0, 'in_plus_pe_nou' => 0, 'cu_diferente' => 0, 'date' => 0];
foreach ($produseWp as $id => $p) {
    $m = $meta[$id] ?? [];
    $n = $produseNoi[$id] ?? null;
    if ($n === null) {
        $numarProduse['lipsa_pe_nou']++;
        $dif('produse', $id . ' (' . $p['slug'] . '): lipsește pe site-ul nou');
        continue;
    }
    $numarProduse['comparate']++;
    $campuri = [];
    $activWp = $p['stare'] === 'publish' ? 1 : 0;
    $campuri['activ'] = [$activWp, (int) $n['is_active']];
    $campuri['pret'] = [$bani($m['_regular_price'] ?? null) ?? $bani($m['_price'] ?? null) ?? '0.00', $bani($n['price'])];
    $redus = $bani($m['_sale_price'] ?? null);
    $de = $moment($m['_sale_price_dates_from'] ?? '');
    $pana = $moment($m['_sale_price_dates_to'] ?? '');
    $perioade = json_decode((string) ($n['sale_price_periods_json'] ?? ''), true);
    $redusNou = $bani($n['sale_price']);
    $deNou = null;
    $panaNou = null;
    if (is_array($perioade) && $perioade !== []) {
        $redusNou = $bani($perioade[0]['sale_price'] ?? null);
        $deNou = ($perioade[0]['start_date'] ?? null) === '2000-01-01 00:00:00' ? null : ($perioade[0]['start_date'] ?? null);
        $panaNou = ($perioade[0]['end_date'] ?? null) === '2099-12-31 23:59:59' ? null : ($perioade[0]['end_date'] ?? null);
    }
    $campuri['reducere'] = [($redus ?? '-') . ' ' . ($de ?? '…') . ' – ' . ($pana ?? '…'), ($redusNou ?? '-') . ' ' . ($deNou ?? '…') . ' – ' . ($panaNou ?? '…')];
    $gestionat = (string) ($m['_manage_stock'] ?? 'no') === 'yes';
    $campuri['stoc'] = [$gestionat ? (string) (int) ($m['_stock'] ?? 0) : '0', (string) (int) $n['stock']];
    $campuri['epuizat'] = [(string) ($m['_stock_status'] ?? 'instock') === 'outofstock' ? 1 : 0, (int) $n['out_of_stock']];
    $zile = $zileDin($m);
    $zileWp = is_array($zile) ? array_values(array_unique(array_map('strval', $zile))) : [];
    sort($zileWp);
    $zileNou = array_values(array_unique($dateNoi[$id] ?? []));
    sort($zileNou);
    if ($zileWp !== [] || $zileNou !== []) {
        $numarProduse['date']++;
    }
    $campuri['date'] = [implode(',', $zileWp) ?: '-', implode(',', $zileNou) ?: '-'];
    $rele = array_filter($campuri, static fn (array $x): bool => (string) $x[0] !== (string) $x[1]);
    if ($rele !== []) {
        $numarProduse['cu_diferente']++;
        foreach ($rele as $camp => [$a, $b]) {
            $dif('produse', $id . ' (' . $p['slug'] . ') ' . $camp . ': ' . $a . ' → ' . $b);
        }
    }
}
foreach (array_diff_key($produseNoi, $produseWp) as $wcId => $n) {
    if ((int) $n['is_active'] === 1) {
        $numarProduse['in_plus_pe_nou']++;
        $dif('produse', $wcId . ' (' . $n['slug'] . '): activ pe site-ul nou, dar nu e (sau e la gunoi) în oglindă');
    }
}
$spune('');
$spune('Produsele: ' . count($produseWp) . ' în oglindă, ' . count($produseNoi) . ' cu wc_id pe site-ul nou; comparate ' . $numarProduse['comparate'] . ' (starea, prețul, '
    . 'reducerea și perioada ei, stocul, „epuizat”, datele evenimentelor la ' . $numarProduse['date'] . '), cu diferențe ' . $numarProduse['cu_diferente'] . ', lipsă pe '
    . 'site-ul nou ' . $numarProduse['lipsa_pe_nou'] . ', active în plus pe site-ul nou ' . $numarProduse['in_plus_pe_nou']);

// ── Paginile site-ului nou (--url): prețul afișat și calendarul ─────────────────────────────────────────────────────────────
$pagini = ['cerute' => 0, 'comparate' => 0, 'calendar' => null];
if ($url !== null) {
    $formatSuma = Setari::toate($db);
    $curl = curl_init();
    $ultima = 0.0;
    $cere = static function (string $cale) use ($curl, $url, $o, $parola, &$ultima, &$pagini): array {
        $asteapta = $ultima + (float) $o['pauza'] - microtime(true);
        if ($ultima > 0 && $asteapta > 0) {
            usleep((int) ceil($asteapta * 1000000));
        }
        $ultima = microtime(true);
        $pagini['cerute']++;
        curl_reset($curl);
        curl_setopt_array($curl, [CURLOPT_URL => $url . $cale, CURLOPT_HTTPGET => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_ENCODING => '', CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'ANDAXI-compara-date/1.0']
            + ($parola !== null ? [CURLOPT_HTTPAUTH => CURLAUTH_BASIC, CURLOPT_USERPWD => (string) $o['poarta'] . ':' . $parola] : []));
        $corp = curl_exec($curl);
        return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), is_string($corp) ? $corp : ''];
    };
    /** O sumă afișată (textul unui `.woocommerce-Price-amount`), cu separatorii magazinului. */
    $suma = static function (string $text) use ($formatSuma): ?string {
        $t = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = str_replace([(string) $formatSuma['simbol'], "\u{a0}", ' '], '', $t);
        if ((string) $formatSuma['sep_mii'] !== '') {
            $t = str_replace((string) $formatSuma['sep_mii'], '', $t);
        }
        $t = str_replace((string) $formatSuma['sep_zecimale'], '.', $t);
        return preg_match('/^-?[0-9]+(\.[0-9]+)?$/', $t) === 1 ? number_format((float) $t, 2, '.', '') : null;
    };
    $dom = static function (string $html): DOMXPath {
        $d = new DOMDocument();
        $vechi = libxml_use_internal_errors(true);
        $d->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($vechi);
        return new DOMXPath($d);
    };
    foreach ($produseWp as $id => $p) {
        $n = $produseNoi[$id] ?? null;
        if ($n === null || $p['stare'] !== 'publish' || (int) $n['is_active'] !== 1) {
            continue;
        }
        $cale = Produse::adresa(['slug' => (string) $n['slug']]);
        [$cod, $html] = $cere($cale);
        if ($cod !== 200) {
            $dif('pagini', $id . ' (' . $p['slug'] . ') ' . $cale . ': codul ' . $cod);
            continue;
        }
        $x = $dom($html);
        $pret = $x->query('//*[contains(concat(" ", normalize-space(@class), " "), " price ")]')->item(0);
        $vazut = ['intreg' => null, 'redus' => null];
        if ($pret !== null) {
            $suma1 = static fn (string $xp): ?string => ($nod = $x->query($xp, $pret)->item(0)) !== null ? $suma((string) $x->document->saveHTML($nod)) : null;
            $del = $suma1('.//del//*[contains(@class, "woocommerce-Price-amount")]');
            $ins = $suma1('.//ins//*[contains(@class, "woocommerce-Price-amount")]');
            $vazut = $del !== null || $ins !== null ? ['intreg' => $del, 'redus' => $ins] : ['intreg' => $suma1('.//*[contains(@class, "woocommerce-Price-amount")]'), 'redus' => null];
        }
        $asteptat = $pretAcum($meta[$id] ?? []);
        $pagini['comparate']++;
        if ($vazut !== $asteptat) {
            $dif('pagini', $id . ' (' . $p['slug'] . ') ' . $cale . ' prețul afișat: ' . ($asteptat['intreg'] ?? '-') . ($asteptat['redus'] !== null ? ' redus ' . $asteptat['redus'] : '')
                . ' → ' . ($vazut['intreg'] ?? '-') . ($vazut['redus'] !== null ? ' redus ' . $vazut['redus'] : ''));
        }
    }
    if ($o['calendar'] !== null) {
        [$cod, $html] = $cere((string) $o['calendar']);
        $nod = $cod === 200 ? $dom($html)->query('//div[contains(concat(" ", normalize-space(@class), " "), " wc-products-calendar ")]/@data-events')->item(0) : null;
        $evenimente = $nod !== null ? json_decode((string) $nod->nodeValue, true) : null;
        if (!is_array($evenimente)) {
            $dif('calendar', (string) $o['calendar'] . ': ' . ($cod !== 200 ? 'codul ' . $cod : 'fără data-events citibil'));
        } else {
            $vazute = [];
            foreach ($evenimente as $e) {
                $wcId = (int) ($e['extendedProps']['product_id'] ?? 0);
                $vazute[$wcId][] = (string) ($e['extendedProps']['date'] ?? '');
                $asteptat = $pretAcum($meta[$wcId] ?? []);
                $eticheta = $suma((string) ($e['extendedProps']['price_label'] ?? ''));
                if ($eticheta !== ($asteptat['redus'] ?? $asteptat['intreg'])) {
                    $dif('calendar', $wcId . ' ' . (string) ($e['extendedProps']['date'] ?? '') . ' price_label: ' . ($asteptat['redus'] ?? $asteptat['intreg'] ?? '-') . ' → '
                        . ($eticheta ?? '-'));
                }
            }
            $asteptate = [];
            foreach ($produseWp as $id => $p) {
                $zile = $zileDin($meta[$id] ?? []);
                if ($p['stare'] === 'publish' && is_array($zile) && $zile !== [] && isset($produseNoi[$id])) {
                    $asteptate[$id] = array_values(array_unique(array_map('strval', $zile)));
                }
            }
            foreach (array_unique(array_merge(array_keys($asteptate), array_keys($vazute))) as $wcId) {
                $a = $asteptate[$wcId] ?? [];
                $b = $vazute[$wcId] ?? [];
                sort($a);
                sort($b);
                if ($a !== $b) {
                    $dif('calendar', $wcId . ' zilele: ' . (implode(',', $a) ?: '-') . ' → ' . (implode(',', $b) ?: '-'));
                }
            }
            $pagini['calendar'] = count($evenimente);
        }
    }
    curl_close($curl);
    $spune('');
    $spune('Paginile site-ului nou (' . $url . '): ' . $pagini['cerute'] . ' cerute, prețul afișat comparat pe ' . $pagini['comparate'] . ' produse'
        . ($o['calendar'] !== null ? ', calendarul ' . (string) $o['calendar'] . ': ' . ($pagini['calendar'] ?? 0) . ' evenimente' : ''));
} else {
    $spune('');
    $spune('Paginile site-ului nou: necomparate (fără --url)');
}

$db->exec('ROLLBACK');
$spune('');
$peFel = [];
foreach ($diferente as $d) {
    $peFel[$d['ce']][] = $d['detalii'];
}
foreach ($peFel as $ce => $l) {
    $spune('DIFERĂ ' . $ce . ': ' . count($l));
    foreach (array_slice($l, 0, 60) as $r) {
        $spune('  ' . $r);
    }
    if (count($l) > 60) {
        $spune('  … încă ' . (count($l) - 60));
    }
}
$rezultat = $diferente === [] ? 'LA FEL' : 'DIFERĂ';
$spune('REZULTAT: ' . $rezultat);
$umask = umask(0077);
@mkdir($iesire, 0700, true);
@chmod($iesire, 0700);
file_put_contents($iesire . '/compara-date.txt', implode("\n", $linii) . "\n");
file_put_contents($iesire . '/compara-date.json', json_encode(['format' => 'compara-date/1', 'ora' => gmdate('Y-m-d\TH:i:s\Z'), 'rezultat' => $rezultat,
    'comenzi' => ['oglinda' => $comenziWp, 'nou' => $comenziNoi, 'plasate_pe_nou' => $plasateNou], 'produse' => $numarProduse, 'pagini' => $pagini,
    'diferente' => $diferente], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
@chmod($iesire . '/compara-date.txt', 0600);
@chmod($iesire . '/compara-date.json', 0600);
umask($umask);
echo 'Scris în ', $iesire, ': compara-date.txt, compara-date.json', "\n";
exit($rezultat === 'LA FEL' ? 0 : 1);
