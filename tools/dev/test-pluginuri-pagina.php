<?php

declare(strict_types=1);

/**
 * Testele paginii „Pluginuri” din admin (poarta G-pluginuri; docs/PLUGINURI.md, „Pagina Pluginuri”): catalogul de pe pagină,
 * prețurile și abonamentul de la CRM (App\Support\AbonamentCrm), cererea unui plugin, cu un CRM simulat (`php -S` pe
 * CMS_DEV_PORT + 56, care servește ce îi scrie testul și notează fiecare cerere, cu antetele și corpul) și un server al
 * testului (CMS_DEV_PORT + 55) cu licența într-un dosar al lui, semnată cu o pereche de chei a testului:
 *
 *   tools/dev/php.sh tools/dev/test-pluginuri-pagina.php
 *   tools/dev/php.sh tools/dev/test-pluginuri-pagina.php --imagini-din=DIR   # verificarea pozelor pe alt dosar (DIR/config/…,
 *                                                                           # DIR/public/assets/img/pluginuri/), de exemplu o copie
 *
 * A. Fără rețea: pluginurile de pe pagină (cele 31 vândute, fără unealta internă), categoriile, adresele CRM-ului făcute din
 *    LICENTA_URL, verificarea răspunsului /abonament (fiecare regulă, pe rând), regula R și formatul banilor și al datelor,
 *    „Are nevoie și de” (lista „cel puțin unul dintre”: cel mai ieftin, la egalitate primul), pozele din manifest (un manifest
 *    al testului, într-un dosar temporar; galeria din detalii) și, dacă există, manifestul adevărat
 *    (config/pluginuri-imagini.json: titlurile de cel mult 90 de caractere, pozele 1200×750 WebP, cel mult 150 KB fiecare și
 *    8 MB în total, fiecare fișier listat; fără manifest, partea se sare, cu o notă).
 *    Comutatorul paginii (`pagina_pluginuri`): doar `true` o arată; lipsa, `false` sau altă valoare nu, fără să respingă
 *    răspunsul.
 * B. Preluarea prețurilor și a abonamentului de la CRM-ul simulat (ok, la zi, 404, 401, 429, JSON stricat, alt site, un
 *    răspuns prea mare, o adresă http:// spre altă mașină, o adresă care nu se termină în /licenta, copia de verificare),
 *    antetele trimise, fișierul scris (0660, fără fișiere temporare), jurnalul fără cheie; comutatorul pornit și oprit din CRM
 *    (fișierul rescris, nu „la zi”); cronul licenței: codul de ieșire depinde doar de licență.
 * C0. Pagina ascunsă (fără date de la CRM, cu `pagina_pluginuri` lipsă sau `false`): 404 pe /admin/pluginuri,
 *    /admin/pluginuri/{cheie} (și corpul sertarului) și POST /admin/pluginuri/cere (nicio cerere la CRM), ca o adresă de admin
 *    care nu există, și fără logare; niciun link în bara de jos, nicio intrare în căutare. Cu `true`: pagina și linkul.
 * C. Pagina, pe serverul testului (comutatorul pornit): licențele „toate”, „fara” și „bioscem” (exact cele 31 de carduri, starea fiecăruia, niciun
 *    cuvânt despre unealta internă), prețurile doar cu datele de la CRM, cardul abonamentului în fiecare variantă (fără,
 *    lunar, la 6 luni, anual, suspendat, încheiat), un `<script>` în denumire scăpat, detaliile (pagina întreagă și corpul
 *    sertarului), rolurile (doar administratorul general vede linkul și pagina), căutarea.
 * D. Cererea unui plugin (POST /admin/pluginuri/cere): fără jeton, cheie internă sau necunoscută, plugin activ, reușita (CRM-ul
 *    primește exact antetele și JSON-ul), a doua cerere oprită pe site, răspunsurile deja_cerut, deja_activ, 429 și 500, limita
 *    de 5 pe oră, fără CRM (niciun drum la CRM, adresa de email), rândul din jurnalul activității, alt site (Origin).
 *
 * Raportul: $CMS_DEV_DIR/test-pluginuri-pagina-raport.txt; cod de ieșire 0 doar dacă totul a trecut. Nu atinge licența bazei de
 * dezvoltare (storage/licenta); în bază scrie doar rândurile cererilor (jurnalul activității, limita), pe care le șterge la final.
 * Nu face fișiere în public/ sau config/ (pozele și manifestul vin din branch-ul lor; testul își face un manifest temporar).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
require_once $radacina . '/bootstrap.php';

use App\Http\Controllers\PluginuriController;
use App\Support\AbonamentCrm;
use App\Support\Auth;
use App\Support\CautareAdmin;
use App\Support\CrmClient;
use App\Support\Database;
use App\Support\Licenta;
use App\Support\LicentaSincronizare;
use App\Support\PaginaPluginuri;
use App\Support\Plugins;
use App\Support\ResponseCache;
use App\Support\View;

$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$fisierRaport = $dosarDev . '/test-pluginuri-pagina-raport.txt';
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

$dosarTest = $dosarDev . '/test-pluginuri-pagina';
exec('rm -rf ' . escapeshellarg($dosarTest));
mkdir($dosarTest . '/licenta', 0770, true);
mkdir($dosarTest . '/site-licenta', 0770, true);

// Perechea de chei a „CRM-ului” testului; site-ul testului e „demo” (LICENTA_SITE din tools/dev/comun.sh).
$pereche = sodium_crypto_sign_keypair();
$privata = sodium_crypto_sign_secretkey($pereche);
$publica = base64_encode(sodium_crypto_sign_publickey($pereche));
$site = 'demo';
$cheieSite = 'clsite0000000000000000077.' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
$portCrm = (int) (getenv('CMS_DEV_PORT') ?: 8701) + 56;
$portSite = (int) (getenv('CMS_DEV_PORT') ?: 8701) + 55;
$urlCrm = 'http://127.0.0.1:' . $portCrm . '/api/site/licenta';
$jurnalSinc = $dosarTest . '/licenta-sincronizare.log';
$catalog = Plugins::catalog();
$toate = array_keys($catalog['pluginuri']);
$interne = array_keys(array_filter($catalog['pluginuri'], static fn (array $d): bool => !empty($d['intern'])));
$vandute = array_values(array_filter($toate, static fn (string $k): bool => empty($catalog['pluginuri'][$k]['intern'])
    && ($catalog['pluginuri'][$k]['portat'] ?? true) !== false));
$versiune = 0;
$licentaText = static function (array $pluginuri) use ($privata, $site, &$versiune): string {
    $versiune++;
    return Licenta::semneaza(['site' => $site, 'emisa_la' => gmdate('Y-m-d\TH:i:s\Z'), 'versiune' => $versiune,
        'pluginuri' => array_fill_keys($pluginuri, 'pornit')], $privata);
};
$configureaza = static function (string $dosar, string $url = '') use ($publica, $site, $urlCrm, $cheieSite, $jurnalSinc): void {
    Licenta::configureaza(['dosar' => $dosar, 'cheie_publica' => $publica, 'site' => $site]);
    Plugins::reseteaza();
    Plugins::folosesteJurnal(dirname($jurnalSinc) . '/pluginuri.log');
    LicentaSincronizare::configureaza(['url' => $url !== '' ? $url : $urlCrm, 'cheie' => $cheieSite, 'jurnal' => $jurnalSinc], 3);
    AbonamentCrm::reseteaza();
};
$mod = static function (string $f): string {
    clearstatcache(true, $f);
    return is_file($f) ? sprintf('%04o', fileperms($f) & 0777) : 'lipsă';
};

// Datele de la CRM, inventate (prețurile nu sunt ale vreunui client): o listă de prețuri pentru toate pluginurile vândute.
$preturiTest = [];
foreach ($vandute as $i => $cheie) {
    $preturiTest[$cheie] = [3, 5, 8, 10, 15][$i % 5];
}
$preturiTest['magazin'] = 40;
$preturiTest['catalog'] = 9;
foreach (['plata_stripe', 'plata_euplatesc', 'plata_bt'] as $plata) {
    $preturiTest[$plata] = 5;
}
$raspunsAbonament = static function (array $extra = []) use ($site, $preturiTest): array {
    return array_replace_recursive([
        'format' => 1,
        'site' => $site,
        'generat_la' => gmdate('Y-m-d\TH:i:s\Z'),
        'preturi' => ['moneda' => 'EUR', 'fara_tva' => true, 'baza_lunar' => 40,
            'reduceri' => ['lunar' => 0, 'sase_luni' => 5, 'anual' => 10], 'pluginuri' => $preturiTest, 'actualizat_la' => null],
        'abonament' => null,
        'contact_email' => 'contact@exemplu.ro',
        'pagina_pluginuri' => true,
    ], $extra);
};
// Un CRM cu comutatorul pornit, dar fără prețuri, fără abonament și fără adresă de contact (pagina „Preț la cerere” peste tot).
$doarComutator = ['format' => 1, 'site' => $site, 'generat_la' => gmdate('Y-m-d\TH:i:s\Z'), 'preturi' => ['moneda' => 'EUR', 'fara_tva' => true,
    'baza_lunar' => null, 'reduceri' => null, 'pluginuri' => [], 'actualizat_la' => null], 'abonament' => null, 'contact_email' => null,
    'pagina_pluginuri' => true];
$faraCamp = static function (array $date, string $camp): array {
    unset($date[$camp]);
    return $date;
};

// ---------------------------------------------------------------- CRM-ul simulat
$fisierRaspuns = $dosarTest . '/crm-raspuns.json';
$fisierCereri = $dosarTest . '/crm-cereri.log';
file_put_contents($dosarTest . '/crm.php', <<<'PHP'
<?php
// CRM-ul simulat: răspunde pe fiecare capăt (licenta, abonament, cerere-plugin) cu ce scrie testul în crm-raspuns.json și
// notează fiecare cerere (metoda, calea, antetele, corpul) în crm-cereri.log.
$dosar = __DIR__;
$antete = function_exists('getallheaders') ? array_change_key_case((array) getallheaders(), CASE_LOWER) : [];
$corp = (string) file_get_contents('php://input');
$cale = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents($dosar . '/crm-cereri.log', json_encode(['metoda' => $_SERVER['REQUEST_METHOD'], 'cale' => $cale,
    'uri' => $_SERVER['REQUEST_URI'], 'antete' => $antete, 'corp' => $corp]) . "\n", FILE_APPEND | LOCK_EX);
$r = json_decode((string) file_get_contents($dosar . '/crm-raspuns.json'), true);
$capat = basename($cale);
if (!str_starts_with($cale, '/api/site/') || !isset($r[$capat])) {
    http_response_code(404);
    return;
}
if (($antete['authorization'] ?? '') !== 'Bearer ' . $r['cheie']) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo '{"error":"Cheie lipsa sau gresita."}';
    return;
}
http_response_code((int) $r[$capat]['status']);
foreach ((array) ($r[$capat]['antete'] ?? []) as $antet) {
    header($antet);
}
header('Content-Type: application/json; charset=utf-8');
echo base64_decode((string) $r[$capat]['corp']);
PHP);
$raspunsuri = ['cheie' => $cheieSite];
$raspunde = static function (string $capat, string $corp, int $status = 200, array $antete = []) use ($fisierRaspuns, &$raspunsuri): void {
    $raspunsuri[$capat] = ['status' => $status, 'corp' => base64_encode($corp), 'antete' => $antete];
    file_put_contents($fisierRaspuns, json_encode($raspunsuri));
};
$cereri = static function (?string $capat = null) use ($fisierCereri): array {
    $linii = is_file($fisierCereri) ? file($fisierCereri, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    $toate = array_map(static fn (string $l): array => (array) json_decode($l, true), $linii ?: []);
    return $capat === null ? $toate : array_values(array_filter($toate, static fn (array $c): bool => basename((string) ($c['cale'] ?? '')) === $capat));
};
$raspunde('abonament', '{}', 503);
$procese = [];
$asteaptaPort = static function (int $port): void {
    for ($i = 0; $i < 50; $i++) {
        usleep(100000);
        $s = @fsockopen('127.0.0.1', $port, $_e, $_m, 0.2);
        if ($s !== false) {
            fclose($s);
            return;
        }
    }
};
$pornesteCrm = static function () use ($portCrm, $dosarTest, &$procese, $asteaptaPort): void {
    $procese['crm'] = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $portCrm, $dosarTest . '/crm.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dosarTest . '/crm-server.log', 'a'], 2 => ['file', $dosarTest . '/crm-server.log', 'a']], $_);
    $asteaptaPort($portCrm);
};
$opreste = static function (string $nume) use (&$procese): void {
    if (!isset($procese[$nume])) {
        return;
    }
    $stare = proc_get_status($procese[$nume]);
    // Doar copiii acestui proces (după PID-ul lui), apoi el.
    exec('pkill -TERM -P ' . (int) $stare['pid'] . ' 2>/dev/null');
    proc_terminate($procese[$nume]);
    proc_close($procese[$nume]);
    unset($procese[$nume]);
    usleep(200000);
};
register_shutdown_function(static function () use (&$procese, $opreste): void {
    foreach (array_keys($procese) as $nume) {
        $opreste($nume);
    }
});
$pornesteCrm();

// =====================================================================
// A. Fără rețea
// =====================================================================
$scrie('== A. Pluginurile de pe pagină, adresele CRM-ului, verificarea răspunsului, regula R, dependențele, pozele');
$dosar = $dosarTest . '/licenta';
$configureaza($dosar);
Licenta::instaleaza($licentaText($toate));
Plugins::reseteaza();

$verifica('31 de pluginuri pe pagină (din 2 dec și cadouri_checkout, sertar_oferte), în ordinea catalogului, fără unealta internă', PaginaPluginuri::chei() === $vandute && count($vandute) === 31
    && $interne === ['migrare_wordpress'] && !PaginaPluginuri::arata('migrare_wordpress') && PaginaPluginuri::plugin('migrare_wordpress') === null,
    implode(',', PaginaPluginuri::chei()));
$verifica('pluginurile făcute pentru un client apar ca oricare altul', PaginaPluginuri::arata('fisiere_cloud') && PaginaPluginuri::arata('concurenta')
    && PaginaPluginuri::arata('manechin') && PaginaPluginuri::arata('acorduri_gdpr'));
$ordine = array_column(PaginaPluginuri::categorii(), 'cheie');
$verifica('categoriile în ordinea din catalog', $ordine === ['produse', 'plati', 'clienti', 'continut', 'analiza'] && $ordine === array_keys(Plugins::categorii()),
    implode(',', $ordine));
$peCategorii = array_merge(...array_map(static fn (array $c): array => array_column($c['pluginuri'], 'cheie'), PaginaPluginuri::categorii()));
sort($peCategorii);
$asteptate = $vandute;
sort($asteptate);
$verifica('fiecare plugin vândut într-o singură categorie', $peCategorii === $asteptate);

$adrese = [
    'https://crm.andaxi.ro/api/site/licenta' => 'https://crm.andaxi.ro/api/site/abonament',
    'https://crm.andaxi.ro/api/site/licenta/' => 'https://crm.andaxi.ro/api/site/abonament',
    'https://crm.andaxi.ro/api/site/licenta?x=1' => 'https://crm.andaxi.ro/api/site/abonament',
    'https://crm.andaxi.ro:8443/licenta' => 'https://crm.andaxi.ro:8443/abonament',
    'http://[::1]:9000/api/site/licenta' => 'http://[::1]:9000/api/site/abonament',
    'https://crm.andaxi.ro/api/site/licente' => null,
    'https://crm.andaxi.ro/api/site/licenta/v2' => null,
    'https://crm.andaxi.ro/' => null,
];
$greseli = [];
foreach ($adrese as $url => $asteptat) {
    LicentaSincronizare::configureaza(['url' => $url, 'cheie' => $cheieSite, 'jurnal' => $jurnalSinc], 3);
    if (AbonamentCrm::adresa('abonament') !== $asteptat) {
        $greseli[] = $url . ' → ' . var_export(AbonamentCrm::adresa('abonament'), true);
    }
}
LicentaSincronizare::configureaza(['url' => 'https://crm.andaxi.ro/api/site/licenta', 'cheie' => $cheieSite, 'jurnal' => $jurnalSinc], 3);
$verifica('adresele /abonament și /cerere-plugin făcute din LICENTA_URL (/licenta la final, „/” și parametrii nu contează)', $greseli === []
    && AbonamentCrm::adresa('cerere-plugin') === 'https://crm.andaxi.ro/api/site/cerere-plugin' && AbonamentCrm::configurat(), implode('; ', $greseli));
LicentaSincronizare::configureaza(['url' => 'https://crm.andaxi.ro/api/site/altceva', 'cheie' => $cheieSite, 'jurnal' => $jurnalSinc], 3);
$verifica('LICENTA_URL fără /licenta la final: neconfigurat pentru prețuri și cereri', !AbonamentCrm::configurat());
LicentaSincronizare::configureaza(['url' => 'http://crm.andaxi.ro/api/site/licenta', 'cheie' => $cheieSite, 'jurnal' => $jurnalSinc], 3);
$verifica('http:// spre altă mașină: neconfigurat', !AbonamentCrm::configurat());
LicentaSincronizare::configureaza(['url' => '', 'cheie' => '', 'jurnal' => $jurnalSinc], 3);
$verifica('fără LICENTA_URL și LICENTA_CHEIE: neconfigurat', !AbonamentCrm::configurat() && AbonamentCrm::adresa('abonament') === null);
$configureaza($dosar);

// Sumele abonamentului sunt inventate (nu sunt ale vreunui client): 130 €/lună listă, anual cu 10% = 1.404 € (117 €/lună).
$bun = $raspunsAbonament(['abonament' => ['denumire' => 'Găzduire și mentenanță', 'valoare' => 1404, 'perioada' => 'anual', 'luni' => 12,
    'echivalent_lunar' => 117, 'urmatoarea_plata' => '2027-03-01', 'stare' => 'activ'], 'camp_nou' => ['x' => 1]]);
$validat = AbonamentCrm::valideaza($bun, $motiv);
$verifica('un răspuns bun trece; câmpurile necunoscute se lasă deoparte', is_array($validat) && !isset($validat['camp_nou'])
    && $validat['preturi']['pluginuri'] === $preturiTest && $validat['abonament']['valoare'] === 1404, (string) $motiv);
$variante = [
    'format 0' => ['format' => 0],
    'format 2 (alt înțeles al câmpurilor)' => ['format' => 2],
    'format text' => ['format' => '1'],
    'alt site' => ['site' => 'alt-site'],
    'baza_lunar negativ' => ['preturi' => ['baza_lunar' => -1]],
    'baza_lunar prea mare' => ['preturi' => ['baza_lunar' => 100001]],
    'baza_lunar cu zecimale' => ['preturi' => ['baza_lunar' => 50.5]],
    'reducere 91' => ['preturi' => ['reduceri' => ['anual' => 91]]],
    'reducere text' => ['preturi' => ['reduceri' => ['sase_luni' => '5']]],
    'cheie de plugin cu majuscule' => ['preturi' => ['pluginuri' => ['Catalog' => 5]]],
    'preț cu zecimale' => ['preturi' => ['pluginuri' => ['catalog' => 9.5]]],
    'preț negativ' => ['preturi' => ['pluginuri' => ['catalog' => -1]]],
    'moneda RON' => ['preturi' => ['moneda' => 'RON']],
    'perioadă necunoscută' => ['abonament' => ['perioada' => 'trimestrial']],
    'luni nepotrivite' => ['abonament' => ['luni' => 6]],
    'denumire de 201 caractere' => ['abonament' => ['denumire' => str_repeat('a', 201)]],
    'stare necunoscută' => ['abonament' => ['stare' => 'pauza']],
    'dată greșită' => ['abonament' => ['urmatoarea_plata' => '2027-02-30']],
    'valoare text' => ['abonament' => ['valoare' => '1404']],
];
$trecuteGresit = [];
foreach ($variante as $nume => $schimbare) {
    if (AbonamentCrm::valideaza(array_replace_recursive($bun, $schimbare)) !== null) {
        $trecuteGresit[] = $nume;
    }
}
$verifica('respinse, fiecare: ' . implode(', ', array_keys($variante)), $trecuteGresit === [], implode(', ', $trecuteGresit));
$comutator = [];
foreach (['lipsă (CRM vechi)' => null, 'false' => false, 'true' => true, '"true"' => 'true', '1' => 1, 'null' => 'NULL'] as $nume => $valoare) {
    $raspuns = match (true) {
        $valoare === null => $faraCamp($bun, 'pagina_pluginuri'),
        $valoare === 'NULL' => array_replace($bun, ['pagina_pluginuri' => null]),
        default => array_replace($bun, ['pagina_pluginuri' => $valoare]),
    };
    $v = AbonamentCrm::valideaza($raspuns);
    $comutator[] = $nume . '=' . (!is_array($v) ? 'respins' : var_export($v['pagina_pluginuri'], true));
}
$verifica('comutatorul paginii (pagina_pluginuri): doar true o arată; lipsă, false, "true", 1, null o țin ascunsă, fără să respingă răspunsul',
    $comutator === ['lipsă (CRM vechi)=false', 'false=false', 'true=true', '"true"=false', '1=false', 'null=false'], implode(', ', $comutator));
$cuEmailRau = AbonamentCrm::valideaza(array_replace($bun, ['contact_email' => 'nu-e-email"><script>']));
$verifica('o adresă de contact greșită devine null (restul trece)', is_array($cuEmailRau) && $cuEmailRau['contact_email'] === null);
$faraAbonament = AbonamentCrm::valideaza(array_replace($bun, ['abonament' => null]));
$verifica('abonament null trece', is_array($faraAbonament) && $faraAbonament['abonament'] === null);
$cuJumatate = AbonamentCrm::valideaza(array_replace_recursive($bun, ['preturi' => ['reduceri' => ['sase_luni' => 2.5]]]));
$verifica('o reducere de 2,5% (pas de 0,5) trece', is_array($cuJumatate) && $cuJumatate['preturi']['reduceri']['sase_luni'] === 2.5);

$r = static fn (int $lunar, int $luni, int|float $red): string => implode(' / ', array_map([PaginaPluginuri::class, 'bani'],
    PaginaPluginuri::sumaPerioada($lunar, $luni, $red)));
$verifica('regula R: 130 la 6 luni (5%) = 741 € / 123,50 €, anual (10%) = 1.404 € / 117 €; 5 la 6 luni = 28,50 € / 4,75 €, anual = 54 € / 4,50 €',
    $r(130, 6, 5) === '741 € / 123,50 €' && $r(130, 12, 10) === '1.404 € / 117 €' && $r(5, 6, 5) === '28,50 € / 4,75 €' && $r(5, 12, 10) === '54 € / 4,50 €',
    $r(130, 6, 5) . ' | ' . $r(130, 12, 10) . ' | ' . $r(5, 6, 5) . ' | ' . $r(5, 12, 10));
$verifica('regula R cu jumătăți de procent și rotunjirea în sus: 15 la 6 luni (2,5%) = 87,75 € / 14,63 €', $r(15, 6, 2.5) === '87,75 € / 14,63 €', $r(15, 6, 2.5));
$fraze = [
    PaginaPluginuri::frazaReduceri(['lunar' => 0, 'sase_luni' => 5, 'anual' => 10]),
    PaginaPluginuri::frazaReduceri(['lunar' => 0, 'sase_luni' => 0, 'anual' => 12.25]),
    PaginaPluginuri::frazaReduceri(['lunar' => 0, 'sase_luni' => 2.5, 'anual' => null]),
    PaginaPluginuri::frazaReduceri(['lunar' => 0, 'sase_luni' => 0, 'anual' => 0]),
    PaginaPluginuri::frazaReduceri(null),
];
$verifica('fraza reducerilor: amândouă, doar una (12,25%, 2,5%), niciuna (0% sau lipsă: text gol, nu „ai 0% reducere”)', $fraze === [
    'Plătind la 6 luni ai 5% reducere, iar plătind anual ai 10% reducere.', 'Plătind anual ai 12,25% reducere.',
    'Plătind la 6 luni ai 2,5% reducere.', '', '',
], implode(' | ', $fraze));
$verifica('banii și datele în română: „1.404 €”, „123,50 €”, „5 €”, „1 martie 2027”', PaginaPluginuri::bani(140400) === '1.404 €'
    && PaginaPluginuri::bani(12350) === '123,50 €' && PaginaPluginuri::bani(500) === '5 €' && PaginaPluginuri::euro(123.5) === '123,50 €'
    && PaginaPluginuri::data(mktime(12, 0, 0, 3, 1, 2027)) === '1 martie 2027' && PaginaPluginuri::procent(2.5) === '2,5%');
$verifica('„1 plugin activ”, „3 pluginuri active”, „21 de pluginuri active”', PaginaPluginuri::numar(1, 'plugin activ', 'pluginuri active') === '1 plugin activ'
    && PaginaPluginuri::numar(3, 'plugin activ', 'pluginuri active') === '3 pluginuri active'
    && PaginaPluginuri::numar(21, 'plugin activ', 'pluginuri active') === '21 de pluginuri active');

// Dependențele (cu prețurile testului în dosarul licenței).
file_put_contents($dosar . '/' . AbonamentCrm::FISIER, json_encode(['preluat_la' => date('c'), 'date' => $validat]));
AbonamentCrm::reseteaza();
$inchidere = static fn (string $cheie): string => implode(', ', array_map(static fn (array $n): string => ($n['tip'] === 'una_dintre' ? 'una:' : '')
    . $n['cheie'], PaginaPluginuri::inchidere($cheie)));
Plugins::folosesteStari(array_fill_keys($toate, Plugins::OPRIT));
$verifica('fără nimic pe site: linkul de plată are nevoie de magazin, catalog și una dintre plăți (cea mai ieftină; la egalitate prima din listă)',
    $inchidere('link_plata') === 'magazin, catalog, una:plata_euplatesc', $inchidere('link_plata'));
$verifica('fidelitatea: magazin, catalog, conturi clienți', $inchidere('fidelitate') === 'magazin, catalog, conturi_clienti', $inchidere('fidelitate'));
Plugins::folosesteStari(array_merge(array_fill_keys($toate, Plugins::OPRIT), ['catalog' => Plugins::PORNIT, 'magazin' => Plugins::PORNIT]));
$verifica('cu magazinul pe site: doar una dintre plăți', $inchidere('link_plata') === 'una:plata_euplatesc', $inchidere('link_plata'));
Plugins::folosesteStari(array_merge(array_fill_keys($toate, Plugins::OPRIT), ['catalog' => Plugins::PORNIT, 'magazin' => Plugins::SE_OPRESTE,
    'plata_stripe' => Plugins::PORNIT]));
$verifica('cu o plată cu cardul pe site (și magazinul „se oprește”, deci vizibil): nimic', $inchidere('link_plata') === '', $inchidere('link_plata'));
$maiIeftin = $validat;
$maiIeftin['preturi']['pluginuri']['plata_bt'] = 4;
file_put_contents($dosar . '/' . AbonamentCrm::FISIER, json_encode(['preluat_la' => date('c'), 'date' => $maiIeftin]));
AbonamentCrm::reseteaza();
Plugins::folosesteStari(array_fill_keys($toate, Plugins::OPRIT));
$verifica('cu BT mai ieftin: BT e cea aleasă', $inchidere('link_plata') === 'magazin, catalog, una:plata_bt', $inchidere('link_plata'));
@unlink($dosar . '/' . AbonamentCrm::FISIER);
AbonamentCrm::reseteaza();
$verifica('fără prețuri: prima din listă', $inchidere('link_plata') === 'magazin, catalog, una:plata_euplatesc', $inchidere('link_plata'));
Plugins::reseteaza();

// Pozele: un manifest al testului (în dosarul testului, nu în config/).
$manifest = $dosarTest . '/pluginuri-imagini.json';
file_put_contents($manifest, json_encode(['format' => 1, 'generat_la' => '2026-11-30T12:00:00Z', 'latime' => 1200, 'inaltime' => 750, 'pluginuri' => [
    'catalog' => [['fisier' => 'catalog-1.webp', 'titlu' => 'Lista produselor, cu "ghilimele" & <b>'], ['fisier' => 'catalog-2.webp', 'titlu' => str_repeat('ș', 130)],
        ['fisier' => 'magazin-1.webp', 'titlu' => 'alt plugin'], ['fisier' => 'catalog-5.webp', 'titlu' => 'număr greșit'],
        ['fisier' => '../catalog-3.webp', 'titlu' => 'cale'], ['fisier' => 'catalog-3.webp', 'titlu' => '  '], ['fisier' => 'catalog-1.webp', 'titlu' => 'dublură'],
        ['fisier' => 'catalog-4.webp']],
    'migrare_wordpress' => [['fisier' => 'migrare_wordpress-1.webp', 'titlu' => 'intern']],
    'necunoscut' => [['fisier' => 'necunoscut-1.webp', 'titlu' => 'x']],
]], JSON_UNESCAPED_UNICODE));
// Fișierele pozelor (octeți oarecare: pagina verifică doar că există) într-un dosar al testului; catalog-3.webp lipsește.
$dosarPozeTest = $dosarTest . '/poze';
mkdir($dosarPozeTest, 0770, true);
foreach (['catalog-1.webp', 'catalog-2.webp', 'catalog-4.webp'] as $fisierPoza) {
    file_put_contents($dosarPozeTest . '/' . $fisierPoza, 'RIFF');
}
$date = json_decode((string) file_get_contents($manifest), true);
// Un titlu de exact 90 de caractere trece; unul cu fișierul lipsă (catalog-3.webp) se sare.
$date['pluginuri']['catalog'][] = ['fisier' => 'catalog-2.webp', 'titlu' => str_repeat('ț', 90)];
$date['pluginuri']['catalog'][] = ['fisier' => 'catalog-3.webp', 'titlu' => 'Fișierul nu e pe disc'];
file_put_contents($manifest, json_encode($date, JSON_UNESCAPED_UNICODE));
PaginaPluginuri::folosesteManifest($manifest, $dosarPozeTest);
$poze = PaginaPluginuri::imagini('catalog');
$verifica('manifestul: doar <cheie>-<1…4>.webp, cu titlu de cel mult 90 de caractere (unul mai lung se sare, nu se taie), fără dubluri, '
    . 'doar fișierele de pe disc; ?v= din generat_la',
    count($poze) === 2 && $poze[0]['url'] === '/assets/img/pluginuri/catalog-1.webp?v=20261130120000'
    && $poze[1]['url'] === '/assets/img/pluginuri/catalog-2.webp?v=20261130120000' && $poze[1]['titlu'] === str_repeat('ț', 90),
    json_encode($poze, JSON_UNESCAPED_UNICODE));
$verifica('manifestul: nimic pentru unealta internă și pentru o cheie necunoscută', PaginaPluginuri::imagini('migrare_wordpress') === []
    && PaginaPluginuri::imagini('necunoscut') === [] && PaginaPluginuri::imagini('magazin') === []);
$pluginTest = PaginaPluginuri::plugin('catalog');
$galerie = View::fragment('admin/pluginuri/detaliu', ['plugin' => $pluginTest, 'necesare' => [], 'imagini' => $poze, 'crm' => null,
    'crmConfigurat' => false, 'email' => PaginaPluginuri::EMAIL_ANDAXI, 'complet' => false]);
$verifica('galeria din detalii: <figure><a target=_blank rel=noopener><img loading=lazy 1200×750 alt> și <figcaption>, titlul scăpat',
    substr_count($galerie, '<figure>') === 2 && str_contains($galerie, '<a href="/assets/img/pluginuri/catalog-1.webp?v=20261130120000" target="_blank" rel="noopener">'
        . '<img src="/assets/img/pluginuri/catalog-1.webp?v=20261130120000" loading="lazy" width="1200" height="750" alt="Lista produselor, cu &quot;ghilimele&quot; &amp; &lt;b&gt;">')
    && str_contains($galerie, '<figcaption>Lista produselor, cu &quot;ghilimele&quot; &amp; &lt;b&gt;</figcaption>') && !str_contains($galerie, '<b>'),
    mb_substr($galerie, 0, 600));
file_put_contents($manifest, json_encode(['format' => 2, 'pluginuri' => ['catalog' => [['fisier' => 'catalog-1.webp', 'titlu' => 'x']]]]));
PaginaPluginuri::folosesteManifest($manifest);
$verifica('manifest cu alt format: nicio poză', PaginaPluginuri::imagini('catalog') === []);
PaginaPluginuri::folosesteManifest($dosarTest . '/lipsa.json');
$faraGalerie = View::fragment('admin/pluginuri/detaliu', ['plugin' => $pluginTest, 'necesare' => [], 'imagini' => PaginaPluginuri::imagini('catalog'),
    'crm' => null, 'crmConfigurat' => false, 'email' => PaginaPluginuri::EMAIL_ANDAXI, 'complet' => false]);
$verifica('fără manifest: nicio poză, fără galerie', PaginaPluginuri::imagini('catalog') === [] && !str_contains($faraGalerie, '<figure'));
PaginaPluginuri::folosesteManifest(null);

// Manifestul adevărat și pozele (din branch-ul capturilor): doar dacă există.
$radacinaImagini = $radacina;
foreach ($argv as $argument) {
    if (str_starts_with((string) $argument, '--imagini-din=')) {
        $radacinaImagini = rtrim(substr((string) $argument, 14), '/');
    }
}
$manifestReal = $radacinaImagini . '/config/pluginuri-imagini.json';
if (!is_file($manifestReal)) {
    $scrie('  SARIT config/pluginuri-imagini.json nu există (îl face tools/dev/capturi-pluginuri.cjs, docs/ui/pluginuri-imagini.md): '
        . 'verificarea pozelor adevărate e sărită.');
} else {
    $date = json_decode((string) file_get_contents($manifestReal), true);
    $probleme = [];
    if (!is_array($date) || ($date['format'] ?? null) !== 1 || !is_array($date['pluginuri'] ?? null)) {
        $probleme[] = 'manifestul nu are forma {"format": 1, "pluginuri": {…}}';
    }
    $dosarPoze = $radacinaImagini . '/public/assets/img/pluginuri';
    $listate = [];
    $totalOcteti = 0;
    foreach ((array) ($date['pluginuri'] ?? []) as $cheie => $lista) {
        if (!in_array($cheie, $vandute, true)) {
            $probleme[] = 'cheie care nu e un plugin vândut: ' . $cheie;
            continue;
        }
        foreach ((array) $lista as $intrare) {
            $fisier = (string) ($intrare['fisier'] ?? '');
            $titlu = $intrare['titlu'] ?? null;
            // Regula manifestului (contractul comun, 1.5): titlul are cel mult 90 de caractere (pagina sare o intrare mai lungă).
            if (preg_match('/^' . preg_quote((string) $cheie, '/') . '-[1-4]\.webp$/D', $fisier) !== 1 || !is_string($titlu) || trim($titlu) === ''
                || mb_strlen($titlu) > 90) {
                $probleme[] = $cheie . ': intrare greșită ' . json_encode($intrare, JSON_UNESCAPED_UNICODE);
                continue;
            }
            $cale = $dosarPoze . '/' . $fisier;
            $listate[$fisier] = true;
            if (!is_file($cale)) {
                $probleme[] = 'lipsește ' . $fisier;
                continue;
            }
            $info = @getimagesize($cale);
            $marime = (int) filesize($cale);
            $totalOcteti += $marime;
            if (!is_array($info) || $info[0] !== 1200 || $info[1] !== 750 || ($info['mime'] ?? '') !== 'image/webp') {
                $probleme[] = $fisier . ': nu e WebP 1200×750';
            }
            if ($marime > 150 * 1024) {
                $probleme[] = $fisier . ': ' . round($marime / 1024) . ' KB (peste 150 KB)';
            }
        }
    }
    foreach (glob($dosarPoze . '/*') ?: [] as $fisierPe) {
        if (!isset($listate[basename($fisierPe)])) {
            $probleme[] = 'fișier nelistat în manifest: ' . basename($fisierPe);
        }
    }
    if ($totalOcteti > 8 * 1024 * 1024) {
        $probleme[] = 'pozele au ' . round($totalOcteti / 1048576, 1) . ' MB (peste 8 MB)';
    }
    $verifica('manifestul pozelor: ' . count($listate) . ' poze, 1200×750 WebP, cel mult 150 KB fiecare și 8 MB în total, fiecare listată',
        $probleme === [], implode('; ', array_slice($probleme, 0, 15)));
}

// =====================================================================
// B. Preluarea prețurilor și a abonamentului
// =====================================================================
$scrie('');
$scrie('== B. Preluarea prețurilor și a abonamentului de la CRM-ul simulat');
$configureaza($dosar);
@unlink($jurnalSinc);
$fisierCache = $dosar . '/' . AbonamentCrm::FISIER;
@unlink($fisierCache);
AbonamentCrm::reseteaza();
$verifica('fără date de la CRM (niciun crm-abonament.json): pagina ascunsă', AbonamentCrm::date() === null && !AbonamentCrm::paginaActiva());
$raspunde('abonament', (string) json_encode($bun));
$inainte = count($cereri());
$rez = AbonamentCrm::sincronizeaza('test');
$toateCererile = $cereri();
$ultima = end($toateCererile) ?: [];
$verifica('ok: o cerere GET la /api/site/abonament, cu Authorization: Bearer, Accept: application/json și User-Agent: andaxi-cms/abonament',
    $rez === AbonamentCrm::OK && count($toateCererile) === $inainte + 1 && ($ultima['metoda'] ?? '') === 'GET' && ($ultima['uri'] ?? '') === '/api/site/abonament'
    && ($ultima['antete']['authorization'] ?? '') === 'Bearer ' . $cheieSite && ($ultima['antete']['accept'] ?? '') === 'application/json'
    && ($ultima['antete']['user-agent'] ?? '') === 'andaxi-cms/abonament', $rez . ' ' . json_encode($ultima));
$cache = json_decode((string) @file_get_contents($fisierCache), true);
$verifica('crm-abonament.json: {"preluat_la", "date"}, datele validate, 0660, fără fișiere temporare',
    is_array($cache) && is_string($cache['preluat_la'] ?? null) && ($cache['date'] ?? null) == $validat && $mod($fisierCache) === '0660'
    && (glob($dosar . '/*.tmp') ?: []) === [], $mod($fisierCache) . ' ' . json_encode($cache['date']['abonament'] ?? null));
AbonamentCrm::reseteaza();
$verifica('date(): datele citite din nou și validate; cu pagina_pluginuri: true, pagina se vede', (AbonamentCrm::date()['date']['abonament']['denumire'] ?? '') === 'Găzduire și mentenanță'
    && AbonamentCrm::paginaActiva());
clearstatcache();
$mtime = filemtime($fisierCache);
$inod = fileinode($fisierCache);
sleep(1);
$raspunde('abonament', (string) json_encode(array_replace($bun, ['generat_la' => '2030-01-01T00:00:00Z'])));
$rez = AbonamentCrm::sincronizeaza('test');
clearstatcache();
$verifica('a doua oară, același conținut (alt generat_la): „la_zi”, fișierul nu e rescris', $rez === AbonamentCrm::LA_ZI && filemtime($fisierCache) === $mtime
    && fileinode($fisierCache) === $inod, $rez);
$pastrat = static function (string $eticheta, string $asteptat) use ($fisierCache, $mtime, $verifica): void {
    AbonamentCrm::reseteaza();
    $rez = AbonamentCrm::sincronizeaza('test');
    clearstatcache();
    $verifica($eticheta . ' → ' . $asteptat . ', datele de până acum rămân', $rez === $asteptat && filemtime($fisierCache) === $mtime
        && (AbonamentCrm::date()['date']['abonament']['denumire'] ?? '') === 'Găzduire și mentenanță', $rez);
};
$raspunde('abonament', '{"error":"Not found"}', 404);
$pastrat('CRM vechi (HTTP 404)', AbonamentCrm::LIPSA);
$raspunsuri['cheie'] = 'alta-cheie';
$raspunde('abonament', (string) json_encode($bun));
$pastrat('cheia greșită (HTTP 401)', AbonamentCrm::EROARE);
$raspunsuri['cheie'] = $cheieSite;
$raspunde('abonament', '{"error":"Prea multe cereri."}', 429, ['Retry-After: 60']);
$pastrat('HTTP 429', AbonamentCrm::EROARE);
$raspunde('abonament', '<html>eroare</html>', 500);
$pastrat('HTTP 500', AbonamentCrm::EROARE);
$raspunde('abonament', '<html>nu e JSON</html>');
$pastrat('200 cu un corp care nu e JSON', AbonamentCrm::RESPINS);
$raspunde('abonament', (string) json_encode(array_replace($bun, ['site' => 'alt-site'])));
$pastrat('răspuns pentru alt site', AbonamentCrm::RESPINS);
$raspunde('abonament', (string) json_encode(array_replace_recursive($bun, ['preturi' => ['baza_lunar' => -5]])));
$pastrat('o valoare în afara limitelor', AbonamentCrm::RESPINS);
$raspunde('abonament', str_repeat(' ', CrmClient::MARIME_MAXIMA + 10) . json_encode($bun));
$pastrat('răspuns prea mare (peste 64 KB)', AbonamentCrm::EROARE);
$jurnal = (string) @file_get_contents($jurnalSinc);
$verifica('jurnalul: rândurile încep cu „abonament:”, cu motivul, fără cheie', str_contains($jurnal, 'abonament: test lipsa')
    && str_contains($jurnal, 'abonament: test respins') && str_contains($jurnal, '401') && !str_contains($jurnal, $cheieSite)
    && !str_contains($jurnal, explode('.', $cheieSite)[1]), $jurnal);
$liniiInainte = substr_count($jurnal, "\n");
AbonamentCrm::sincronizeaza('test');
$verifica('același eșec a doua oară: nimic nou în jurnal', substr_count((string) @file_get_contents($jurnalSinc), "\n") === $liniiInainte);

$inainte = count($cereri());
$configureaza($dosar, 'http://crm.andaxi.ro/api/site/licenta');
$verifica('o adresă http:// spre altă mașină: neconfigurat, nicio cerere', AbonamentCrm::sincronizeaza('test') === AbonamentCrm::NECONFIGURAT
    && count($cereri()) === $inainte);
$configureaza($dosar, 'http://127.0.0.1:' . $portCrm . '/api/site/licenta-veche');
$verifica('LICENTA_URL fără /licenta la final: neconfigurat, nicio cerere', AbonamentCrm::sincronizeaza('test') === AbonamentCrm::NECONFIGURAT
    && count($cereri()) === $inainte);
$configureaza($dosar);
putenv('SITE_COPIE_VERIFICARE=1');
$_ENV['SITE_COPIE_VERIFICARE'] = '1';
$verifica('copia de verificare: nicio cerere (prețuri și cererea unui plugin)', AbonamentCrm::sincronizeaza('test') === AbonamentCrm::VERIFICARE
    && AbonamentCrm::trimiteCerere('blog', 'activare', '', [])['rezultat'] === AbonamentCrm::VERIFICARE && count($cereri()) === $inainte);
putenv('SITE_COPIE_VERIFICARE');
unset($_ENV['SITE_COPIE_VERIFICARE']);
// Comutatorul, schimbat în CRM: fișierul se rescrie (nu e „la zi”), iar pagina se ascunde și apare din nou.
$sincComutator = static function (array $raspuns) use ($raspunde): string {
    $raspunde('abonament', (string) json_encode($raspuns));
    AbonamentCrm::reseteaza();
    $rez = AbonamentCrm::sincronizeaza('test');
    AbonamentCrm::reseteaza();
    return $rez . '/' . (AbonamentCrm::paginaActiva() ? 'arătată' : 'ascunsă');
};
$pasi = [$sincComutator(array_replace($bun, ['pagina_pluginuri' => false])), $sincComutator($faraCamp($bun, 'pagina_pluginuri')),
    $sincComutator($bun), $sincComutator($bun)];
$verifica('comutatorul oprit în CRM: ok/ascunsă; apoi fără câmp (CRM vechi): la_zi/ascunsă; pornit: ok/arătată; din nou: la_zi/arătată',
    $pasi === ['ok/ascunsă', 'la_zi/ascunsă', 'ok/arătată', 'la_zi/arătată'], implode(', ', $pasi));
$verifica('jurnalul spune starea paginii la fiecare schimbare („pagina Pluginuri ascunsă”, „pagina Pluginuri arătată”)',
    str_contains((string) @file_get_contents($jurnalSinc), 'pagina Pluginuri ascunsă)') && str_contains((string) @file_get_contents($jurnalSinc), 'pagina Pluginuri arătată)'));
$verifica('POST /admin/pluginuri/cere nu golește memoria paginilor (pleacă doar la CRM)', !ResponseCache::schimbaContinut('/admin/pluginuri/cere')
    && ResponseCache::schimbaContinut('/admin/abonament/verifica'));

// Cronul licenței, pe un dosar de site al testului (stub-ul din Etapa 2: PLATFORMA_SITE_DIR), cu .env-ul lui.
$dosarSite = $dosarTest . '/site';
mkdir($dosarSite . '/storage/licenta', 0770, true);
mkdir($dosarSite . '/storage/logs', 0770, true);
file_put_contents($dosarTest . '/cron.php', '<?php define("PLATFORMA_SITE_DIR", ' . var_export($dosarSite, true) . '); require '
    . var_export($radacina . '/scripts/licenta-sincronizare.php', true) . ';');
$scrieEnv = static function (string $url) use ($dosarSite, $publica, $site, $cheieSite): void {
    file_put_contents($dosarSite . '/.env', "APP_ENV=production\nLICENTA_CHEIE_PUBLICA=$publica\nLICENTA_SITE=$site\nLICENTA_DOSAR=\n"
        . 'LICENTA_URL=' . $url . "\nLICENTA_CHEIE=" . ($url === '' ? '' : $cheieSite) . "\n");
};
$cron = static function () use ($dosarTest): array {
    $env = ['PATH' => (string) getenv('PATH'), 'NO_PROXY' => '127.0.0.1,localhost', 'no_proxy' => '127.0.0.1,localhost'];
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $dosarTest . '/cron.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tevi, null, $env);
    $iesire = stream_get_contents($tevi[1]) . stream_get_contents($tevi[2]);
    return ['cod' => proc_close($proc), 'iesire' => $iesire];
};
$scrieEnv($urlCrm);
$vCron = $licentaText(['catalog', 'magazin']);
$raspunde('licenta', $vCron);
$raspunde('abonament', '<html>eroare</html>', 500);
$c = $cron();
$verifica('cronul: licența nouă, prețurile picate (500) → 0', $c['cod'] === 0 && str_contains($c['iesire'], 'Licența: ok')
    && str_contains($c['iesire'], 'Prețuri și abonament: eroare'), $c['iesire']);
$raspunde('abonament', '{"format":1,"site":"alt"}');
$c = $cron();
$verifica('cronul: licența la zi, prețurile respinse → 0', $c['cod'] === 0 && str_contains($c['iesire'], 'la_zi') && str_contains($c['iesire'], 'respins'), $c['iesire']);
$raspunde('abonament', (string) json_encode($bun));
$raspunde('licenta', '<html>nu</html>', 500);
$inainte = count($cereri('abonament'));
$c = $cron();
$verifica('cronul: licența picată, prețurile bune → 1 (doar licența contează), prețurile tot se iau', $c['cod'] === 1 && str_contains($c['iesire'], 'Prețuri și abonament: ok')
    && count($cereri('abonament')) === $inainte + 1 && is_file($dosarSite . '/storage/licenta/' . AbonamentCrm::FISIER), $c['iesire']);
$scrieEnv('');
$inainte = count($cereri());
$c = $cron();
$verifica('cronul fără LICENTA_URL: 2, nicio cerere la CRM', $c['cod'] === 2 && count($cereri()) === $inainte, $c['iesire']);
$jurnalSite = (string) @file_get_contents($dosarSite . '/storage/logs/' . LicentaSincronizare::FISIER_JURNAL);
$verifica('jurnalul site-ului: rândurile „abonament:”, fără cheie', str_contains($jurnalSite, 'abonament: cron ok') && !str_contains($jurnalSite, $cheieSite), $jurnalSite);
$raspunde('licenta', '{}', 404);

// =====================================================================
// C. Pagina, pe serverul testului
// =====================================================================
$scrie('');
$scrie('== C. Pagina „Pluginuri”, pe un server al testului (licența în dosarul lui)');
$dosarAdmin = $dosarTest . '/site-licenta';
Licenta::configureaza(['dosar' => $dosarAdmin, 'cheie_publica' => $publica, 'site' => $site]);
$puneLicenta = static function (?array $pluginuri) use ($dosarAdmin, $licentaText): void {
    if ($pluginuri === null) {
        foreach ([Licenta::FISIER, Licenta::FISIER_BUN, Plugins::FISIER_STARE] as $fisier) {
            @unlink($dosarAdmin . '/' . $fisier);
        }
        return;
    }
    Licenta::instaleaza($licentaText($pluginuri));
};
$puneLicenta($toate);
$phpDev = [PHP_BINARY];
foreach (['pdo_mysql.default_socket', 'sendmail_path', 'memory_limit', 'error_reporting'] as $ini) {
    if ((string) ini_get($ini) !== '') {
        array_push($phpDev, '-d', $ini . '=' . ini_get($ini));
    }
}
array_push($phpDev, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $dosarTest . '/php-erori.log');
$pornesteSite = static function (bool $cuCrm) use ($phpDev, $portSite, $radacina, $dosarTest, $dosarAdmin, $publica, $urlCrm, $cheieSite, $site, &$procese): void {
    putenv('LICENTA_DOSAR=' . $dosarAdmin);
    putenv('LICENTA_CHEIE_PUBLICA=' . $publica);
    putenv('LICENTA_SITE=' . $site);
    putenv('LICENTA_URL=' . ($cuCrm ? $urlCrm : ''));
    putenv('LICENTA_CHEIE=' . ($cuCrm ? $cheieSite : ''));
    putenv('APP_URL=http://127.0.0.1:' . $portSite);
    $procese['site'] = proc_open(array_merge($phpDev, ['-S', '127.0.0.1:' . $portSite, '-t', $radacina . '/public', $radacina . '/tools/dev/router.php']),
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dosarTest . '/site-server.log', 'a'], 2 => ['file', $dosarTest . '/site-server.log', 'a']], $_, $radacina);
    foreach (['LICENTA_DOSAR', 'LICENTA_URL', 'LICENTA_CHEIE'] as $nume) {
        putenv($nume);
    }
    for ($i = 0; $i < 60; $i++) {
        usleep(200000);
        $c = curl_init('http://127.0.0.1:' . $portSite . '/health');
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOPROXY => '*', CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 2]);
        curl_exec($c);
        $gata = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 200;
        curl_close($c);
        if ($gata) {
            return;
        }
    }
};
$cerere = static function (string $metoda, string $cale, string $jar, ?array $date = null, array $antete = []) use ($portSite): array {
    $c = curl_init('http://127.0.0.1:' . $portSite . $cale);
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $metoda, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_NOPROXY => '*', CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60, CURLOPT_HEADER => true,
        CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_HTTPHEADER => $antete]);
    if ($date !== null) {
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($date));
    }
    $tot = (string) curl_exec($c);
    $cod = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    $marime = (int) curl_getinfo($c, CURLINFO_HEADER_SIZE);
    curl_close($c);
    $antetePrimite = substr($tot, 0, $marime);
    return ['cod' => $cod, 'locatie' => preg_match('/^Location:\s*(\S+)/mi', $antetePrimite, $m) === 1 ? $m[1] : '', 'corp' => substr($tot, $marime)];
};
$parola = trim((string) @file_get_contents($dosarDev . '/admin-parola.txt'));
$logare = static function (string $email) use ($cerere, $parola, $dosarTest): string {
    $jar = $dosarTest . '/jar-' . md5($email) . '.txt';
    @unlink($jar);
    $cerere('GET', '/admin/login', $jar);
    $cerere('POST', '/admin/login', $jar, ['email' => $email, 'password' => $parola]);
    return $jar;
};
$jeton = static fn (string $html): string => preg_match('/name="_csrf" value="([^"]+)"/', $html, $m) === 1 ? $m[1] : '';
$adminEmail = (string) (getenv('CMS_DEV_ADMIN_EMAIL') ?: 'admin@exemplu.ro');
$carduri = static function (string $html): array {
    preg_match_all('#<article class="adm-plugin" data-plugin="([a-z0-9_]+)" data-stare="([a-z_]+)"(?: data-pret="(\d+)")?>#', $html, $m, PREG_SET_ORDER);
    $rezultat = [];
    foreach ($m as $potrivire) {
        $rezultat[$potrivire[1]] = ['stare' => $potrivire[2], 'pret' => isset($potrivire[3]) && $potrivire[3] !== '' ? (int) $potrivire[3] : null];
    }
    return $rezultat;
};
$cacheAdmin = $dosarAdmin . '/' . AbonamentCrm::FISIER;
$puneCache = static function (?array $date) use ($cacheAdmin): void {
    AbonamentCrm::reseteaza();
    if ($date === null) {
        @unlink($cacheAdmin);
        return;
    }
    file_put_contents($cacheAdmin, json_encode(['preluat_la' => '2026-11-30T10:05:00+02:00', 'date' => AbonamentCrm::valideaza($date)]));
};
$text = static fn (string $html): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(
    (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

$pornesteSite(true);
$jar = $logare($adminEmail);
$numeIntern = (string) $catalog['pluginuri']['migrare_wordpress']['nume'];

// C0. Comutatorul din CRM: pagina ascunsă de tot fără `pagina_pluginuri: true`.
$config = require $radacina . '/config/app.php';
$db = Database::connection($config['db']);
$cautaPluginuri = static function (array $roluri) use ($db): array {
    $adrese = [];
    foreach (['pluginuri', 'preturi', 'abonament'] as $termen) {
        foreach (CautareAdmin::cauta($db, $termen, $roluri)['grupuri'] as $grup) {
            $adrese = array_merge($adrese, array_column($grup['rezultate'], 'url'));
        }
    }
    return array_values(array_unique(array_filter($adrese, static fn (string $u): bool => str_starts_with($u, '/admin/pluginuri'))));
};
$puneLicenta($toate);
$jetonSetari = $jeton($cerere('GET', '/admin/settings/store', $jar)['corp']);
$inexistenta = $cerere('GET', '/admin/pagina-care-nu-exista', $jar);
$ascunsa = static function (string $cand) use ($cerere, $jar, $dosarTest, $verifica, $cereri, $jetonSetari, $inexistenta, $cautaPluginuri, $text): void {
    $inainte = count($cereri('cerere-plugin'));
    $lista = $cerere('GET', '/admin/pluginuri', $jar);
    $detaliu = $cerere('GET', '/admin/pluginuri/catalog', $jar);
    $sertar = $cerere('GET', '/admin/pluginuri/catalog', $jar, null, ['X-Requested-With: XMLHttpRequest']);
    $post = $cerere('POST', '/admin/pluginuri/cere', $jar, ['_csrf' => $jetonSetari, 'plugin' => 'cupoane', 'tip' => 'activare']);
    $anonim = $cerere('GET', '/admin/pluginuri', $dosarTest . '/jar-gol.txt');
    $verifica($cand . ': 404 pe /admin/pluginuri, /admin/pluginuri/catalog (și sertarul), POST /admin/pluginuri/cere și fără logare, '
        . 'ca o adresă de admin care nu există; nicio cerere la CRM',
        $inexistenta['cod'] === 404 && $lista['cod'] === 404 && $detaliu['cod'] === 404 && $sertar['cod'] === 404 && $post['cod'] === 404
        && $anonim['cod'] === 404 && $anonim['locatie'] === '' && $post['locatie'] === '' && count($cereri('cerere-plugin')) === $inainte
        && $text($lista['corp']) === $text($inexistenta['corp']) && !str_contains($lista['corp'] . $detaliu['corp'] . $sertar['corp'], 'data-plugin'),
        implode(' ', [$inexistenta['cod'], $lista['cod'], $detaliu['cod'], $sertar['cod'], $post['cod'], $anonim['cod'] . $anonim['locatie']]));
    $acasa = $cerere('GET', '/admin', $jar)['corp'];
    $paginaCautare = $cerere('GET', '/admin/cauta?q=pluginuri', $jar)['corp'];
    $verifica($cand . ': niciun link „Pluginuri” (bara de jos are doar „Vezi site-ul”), nimic în căutare',
        preg_match('#<div class="ax-bara-subsol">\s*<a class="ax-meniu-link" href="/" target="_blank"#', $acasa) === 1
        && !str_contains($acasa, '/admin/pluginuri') && !str_contains($paginaCautare, '/admin/pluginuri')
        && $cautaPluginuri([Auth::ROLE_GENERAL]) === [], json_encode($cautaPluginuri([Auth::ROLE_GENERAL])));
};
$puneCache(null);
$ascunsa('fără date de la CRM');
$puneCache($faraCamp($raspunsAbonament(), 'pagina_pluginuri'));
$ascunsa('CRM fără comutator (câmpul lipsă)');
$puneCache($raspunsAbonament(['pagina_pluginuri' => false]));
$ascunsa('comutatorul oprit (false)');
$puneCache($raspunsAbonament());
$acasa = $cerere('GET', '/admin', $jar)['corp'];
$verifica('comutatorul pornit (true): pagina (200), linkul din bara de jos și intrarea din căutare', $cerere('GET', '/admin/pluginuri', $jar)['cod'] === 200
    && $cerere('GET', '/admin/pluginuri/catalog', $jar)['cod'] === 200 && str_contains($acasa, '<a class="ax-meniu-link" href="/admin/pluginuri">')
    && $cautaPluginuri([Auth::ROLE_GENERAL]) === ['/admin/pluginuri']);
$licente = ['toate' => $toate, 'fara' => null, 'bioscem' => (array) $catalog['licente_dev']['bioscem']];
foreach ($licente as $numeLicenta => $lista) {
    $puneLicenta($lista);
    $puneCache($doarComutator);
    $pagina = $cerere('GET', '/admin/pluginuri', $jar);
    $gasite = $carduri($pagina['corp']);
    $stariAsteptate = $lista === null ? array_fill_keys($toate, Plugins::OPRIT) : Plugins::calculeazaStari(array_fill_keys($lista, 'pornit'))['stari'];
    $nepotrivite = [];
    foreach ($vandute as $cheie) {
        $asteptat = match ($stariAsteptate[$cheie] ?? Plugins::OPRIT) {
            Plugins::PORNIT => 'activ',
            Plugins::SE_OPRESTE => 'se_opreste',
            default => 'disponibil',
        };
        if (($gasite[$cheie]['stare'] ?? '') !== $asteptat) {
            $nepotrivite[] = $cheie . ' ' . ($gasite[$cheie]['stare'] ?? '—') . ' (așteptat ' . $asteptat . ')';
        }
    }
    $cheiGasite = array_keys($gasite);
    sort($cheiGasite);
    $verifica('licența „' . $numeLicenta . '”: exact cele 31 de carduri, starea fiecăruia ca în Plugins::stari()', $pagina['cod'] === 200
        && $cheiGasite === $asteptate && $nepotrivite === [], 'cod ' . $pagina['cod'] . '; ' . count($gasite) . ' carduri; ' . implode(', ', $nepotrivite));
    $verifica('licența „' . $numeLicenta . '”: niciun cuvânt despre unealta internă („migrare_wordpress”, „' . $numeIntern . '”)',
        !str_contains($pagina['corp'], 'migrare_wordpress') && !str_contains($pagina['corp'], $numeIntern));
    $verifica('licența „' . $numeLicenta . '”: fără prețuri de la CRM, niciun preț („Preț la cerere” pe fiecare card) și nicio sumă în euro',
        array_filter(array_column($gasite, 'pret'), static fn ($p): bool => $p !== null) === [] && substr_count($pagina['corp'], 'Preț la cerere') === 31
        && !str_contains($pagina['corp'], '€'));
}
$puneLicenta((array) $catalog['licente_dev']['bioscem']);
$detaliuIntern = $cerere('GET', '/admin/pluginuri/migrare_wordpress', $jar);
$detaliuNecunoscut = $cerere('GET', '/admin/pluginuri/nu_exista', $jar);
$verifica('detaliile unei chei interne sau necunoscute: 404, fără numele uneltei interne', $detaliuIntern['cod'] === 404 && $detaliuNecunoscut['cod'] === 404
    && !str_contains($detaliuIntern['corp'], $numeIntern) && !str_contains($detaliuIntern['corp'], 'migrare_wordpress"'), $detaliuIntern['cod'] . '/' . $detaliuNecunoscut['cod']);

// Prețurile, cu datele CRM-ului puse în dosarul licenței.
$puneCache($bun);
$pagina = $cerere('GET', '/admin/pluginuri', $jar);
$gasite = $carduri($pagina['corp']);
$preturiPrimite = array_map(static fn (array $c): ?int => $c['pret'], $gasite);
ksort($preturiPrimite);
$preturiAsteptate = $preturiTest;
ksort($preturiAsteptate);
$verifica('cu datele de la CRM: data-pret pe fiecare card, exact prețurile primite; „9 €/lună” pe catalog', $preturiPrimite === $preturiAsteptate
    && count($preturiPrimite) === 31 && preg_match('#data-plugin="catalog".*?9 €/lună#s', $pagina['corp']) === 1);
$verifica('fără un total calculat al listei', !str_contains($text($pagina['corp']), 'Total') && !str_contains($pagina['corp'], 'În total'));
$verifica('salturile la categorii și secțiunile lor (#categorie-<cheie>, „<n> active din <m>”)', substr_count($pagina['corp'], 'href="#categorie-') === 5
    && substr_count($pagina['corp'], '<section class="adm-pluginuri-categorie" id="categorie-') === 5 && preg_match('#\d+ active? din \d+#u', $text($pagina['corp'])) === 1);
$verifica('un singur sertar („plugin-detaliu”) și scriptul paginii (defer, ?v=)', substr_count($pagina['corp'], 'id="plugin-detaliu"') === 1
    && preg_match('#<script src="/assets/js/admin/pluginuri\.js\?v=\d+" defer></script>#', $pagina['corp']) === 1
    && preg_match('#<a class="adm-plugin__detalii" href="/admin/pluginuri/catalog" data-adm-panou="plugin-detaliu" data-adm-panou-sursa="/admin/pluginuri/catalog">Vezi detalii#',
        $pagina['corp']) === 1);

// Cardul abonamentului, în fiecare variantă.
$abonamentDe = static fn (array $a): array => ['abonament' => array_replace(['denumire' => 'Găzduire și mentenanță', 'valoare' => 1404, 'perioada' => 'anual',
    'luni' => 12, 'echivalent_lunar' => 117, 'urmatoarea_plata' => '2027-03-01', 'stare' => 'activ'], $a)];
$cardAbonament = static function () use ($cerere, $jar, $text): string {
    $corp = $cerere('GET', '/admin/pluginuri', $jar)['corp'];
    return preg_match('#<section class="adm-pluginuri-abonament" id="pluginuri-abonament".*?</section>#s', $corp, $m) === 1 ? $text($m[0]) : '';
};
$puneCache($raspunsAbonament());
$card = $cardAbonament();
$verifica('fără abonament ales: „Detaliile abonamentului nu sunt încă aici…”, adresa din CRM, explicația cu baza și reducerile',
    str_contains($card, 'Detaliile abonamentului nu sunt încă aici. Pentru întrebări, scrie-ne la contact@exemplu.ro.')
    && str_contains($card, 'Abonamentul acoperă găzduirea și mentenanța site-ului: 40 € pe lună pentru site, plus prețul fiecărui plugin activ. '
        . 'Plătind la 6 luni ai 5% reducere, iar plătind anual ai 10% reducere.') && str_contains($card, 'Prețuri în euro pe lună, fără TVA.')
    && str_contains($card, 'Date de la ANDAXI, actualizate pe 30 noiembrie 2026'), $card);
$puneCache($raspunsAbonament($abonamentDe(['valoare' => 130, 'perioada' => 'lunar', 'luni' => 1, 'echivalent_lunar' => 130, 'urmatoarea_plata' => null])));
$card = $cardAbonament();
$verifica('lunar: „Plătești: 130 € pe lună (fără TVA)”, fără „Pe lună” și fără reducere', str_contains($card, 'Abonament: Găzduire și mentenanță')
    && str_contains($card, 'Plătești: 130 € pe lună (fără TVA)') && !str_contains($card, 'Pe lună:') && !str_contains($card, 'Reducere:')
    && !str_contains($card, 'Următoarea plată'), $card);
$puneCache($raspunsAbonament($abonamentDe(['valoare' => 741, 'perioada' => 'sase_luni', 'luni' => 6, 'echivalent_lunar' => 123.5])));
$card = $cardAbonament();
$verifica('la 6 luni: „741 € la 6 luni”, „Pe lună: 123,50 €”, „Reducere: 5% pentru plata la 6 luni”, „Următoarea plată: 1 martie 2027”',
    str_contains($card, 'Plătești: 741 € la 6 luni (fără TVA)') && str_contains($card, 'Pe lună: 123,50 €')
    && str_contains($card, 'Reducere: 5% pentru plata la 6 luni') && str_contains($card, 'Următoarea plată: 1 martie 2027'), $card);
$puneCache($raspunsAbonament($abonamentDe([])));
$card = $cardAbonament();
$verifica('anual: „1.404 € pe an”, „Pe lună: 117 €”, „Reducere: 10% pentru plata anuală”', str_contains($card, 'Plătești: 1.404 € pe an (fără TVA)')
    && str_contains($card, 'Pe lună: 117 €') && str_contains($card, 'Reducere: 10% pentru plata anuală') && !str_contains($card, 'Suspendat'), $card);
$puneCache(array_replace_recursive($raspunsAbonament($abonamentDe([])), ['preturi' => ['reduceri' => ['sase_luni' => 0, 'anual' => 0]]]));
$card = $cardAbonament();
$verifica('reduceri de 0%: niciun „0% reducere” și niciun rând „Reducere:”', str_contains($card, 'plus prețul fiecărui plugin activ.')
    && !str_contains($card, '0% reducere') && !str_contains($card, 'Reducere:') && str_contains($card, 'Pe lună: 117 €'), $card);
$puneCache(array_replace_recursive($raspunsAbonament(), ['preturi' => ['reduceri' => ['sase_luni' => 0, 'anual' => 10]]]));
$card = $cardAbonament();
$verifica('doar reducerea anuală: „Plătind anual ai 10% reducere.”', str_contains($card, 'plus prețul fiecărui plugin activ. Plătind anual ai 10% reducere.')
    && !str_contains($card, 'Plătind la 6 luni'), $card);
$puneCache($raspunsAbonament($abonamentDe(['stare' => 'suspendat'])));
$verifica('suspendat: pastila „Suspendat”', str_contains($cardAbonament(), 'Suspendat'));
$puneCache($raspunsAbonament($abonamentDe(['stare' => 'anulat'])));
$verifica('anulat: pastila „Încheiat”', str_contains($cardAbonament(), 'Încheiat'));
$puneCache($doarComutator);
$card = $cardAbonament();
$verifica('CRM fără prețuri, abonament și adresă: adresa agenției, explicația fără sume', str_contains($card, 'scrie-ne la ' . PaginaPluginuri::EMAIL_ANDAXI . '.')
    && str_contains($card, 'Fiecare plugin activ adaugă prețul lui pe lună.') && !str_contains($card, '€'), $card);
$puneCache($raspunsAbonament($abonamentDe(['denumire' => '<script>alert(1)</script>']) + ['contact_email' => 'a"b@exemplu.ro']));
$pagina = $cerere('GET', '/admin/pluginuri', $jar);
$verifica('un <script> în denumirea abonamentului e scăpat', !str_contains($pagina['corp'], '<script>alert(1)') && str_contains($pagina['corp'], '&lt;script&gt;alert(1)'));

// Detaliile.
$puneCache($raspunsAbonament());
$puneLicenta(['catalog', 'magazin', 'conturi_clienti']);
$detaliu = $cerere('GET', '/admin/pluginuri/link_plata', $jar);
$fragment = $cerere('GET', '/admin/pluginuri/link_plata', $jar, null, ['X-Requested-With: XMLHttpRequest']);
$t = $text($detaliu['corp']);
$verifica('pagina întreagă: data-plugin-detaliu, „← Toate pluginurile”, cadrul adminului', $detaliu['cod'] === 200 && str_contains($detaliu['corp'], 'data-plugin-detaliu="link_plata"')
    && str_contains($t, '← Toate pluginurile') && str_contains($detaliu['corp'], 'class="ax-bara"'));
$verifica('corpul sertarului (X-Requested-With): fără cadru și fără linkul înapoi', $fragment['cod'] === 200 && str_starts_with(ltrim($fragment['corp']), '<div class="adm-plugin-detaliu"')
    && !str_contains($fragment['corp'], '<html') && !str_contains($fragment['corp'], 'Toate pluginurile'), mb_substr($fragment['corp'], 0, 200));
$verifica('„Pe scurt”, „Ce poți face” (lista), categoria, pastila „Disponibil”', str_contains($t, 'Pe scurt Trimiți clientului un link ca să plătească cu cardul o diferență.')
    && substr_count($fragment['corp'], '<li>') === 3 && str_contains($t, 'Plăți și livrare') && str_contains($t, 'Disponibil'), $t);
$verifica('„Are nevoie și de: una dintre: … (de la 5 €/lună)” și „În total: +10 €/lună.” (magazinul e pe site)',
    str_contains($t, 'Are nevoie și de una dintre: Plată cu cardul – EuPlătesc, Plată Banca Transilvania sau Plată cu cardul – Stripe (de la 5 €/lună)')
    && str_contains($t, 'În total: +10 €/lună.'), $t);
$verifica('„Cât costă” fără abonament ales: lunar și ambele perioade (regula R)', str_contains($t, '5 €/lună la plata lunară.')
    && str_contains($t, 'Cu plata la 6 luni: 28,50 € la 6 luni (4,75 €/lună).') && str_contains($t, 'Cu plata anuală: 54 € pe an (4,50 €/lună).'), $t);
$verifica('disponibil, cu CRM: formularul „Vreau acest plugin” (jeton, plugin, tip=activare, mesajul de cel mult 1000)',
    str_contains($detaliu['corp'], '<form method="post" action="/admin/pluginuri/cere"') && $jeton($detaliu['corp']) !== ''
    && str_contains($detaliu['corp'], 'name="plugin" value="link_plata"') && str_contains($detaliu['corp'], 'name="tip" value="activare"')
    && preg_match('#<textarea[^>]*name="mesaj" maxlength="1000"[^>]*placeholder="De exemplu: de când l-ai vrea pornit"#', $detaliu['corp']) === 1
    && str_contains($t, 'Mesaj pentru noi (opțional)') && str_contains($t, 'Vreau acest plugin')
    && str_contains($t, 'Te contactăm pentru detalii. Nu pornim nimic și nu plătești nimic fără acordul tău.'), $t);
$verifica('lângă formular, adresa de email ca link (dacă cererea nu pleacă, de exemplu la un CRM vechi): mailto cu subiectul pluginului',
    preg_match('#Dacă cererea nu pleacă, scrie-ne la <a href="mailto:contact@exemplu\.ro\?subject=Vreau%20pluginul%20[^"]*">contact@exemplu\.ro</a>\.#u',
        $detaliu['corp']) === 1, $t);
$fidelitate = $text($cerere('GET', '/admin/pluginuri/fidelitate', $jar, null, ['X-Requested-With: XMLHttpRequest'])['corp']);
$puneLicenta(null);
$fidelitateGol = $text($cerere('GET', '/admin/pluginuri/fidelitate', $jar, null, ['X-Requested-With: XMLHttpRequest'])['corp']);
$verifica('fără nimic pe site: „Magazin online (40 €/lună), Catalog produse (9 €/lună), Conturi clienți (…)” și totalul',
    !str_contains($fidelitate, 'Are nevoie și de') && preg_match('#Are nevoie și de Magazin online \(40 €/lună\), Catalog produse \(9 €/lună\), Conturi clienți \((\d+) €/lună\)#u',
        $fidelitateGol, $mc) === 1 && str_contains($fidelitateGol, 'În total: +' . ($preturiTest['fidelitate'] + 40 + 9 + (int) $mc[1]) . ' €/lună.'), $fidelitateGol);
$puneCache($raspunsAbonament($abonamentDe([])));
$anual = $text($cerere('GET', '/admin/pluginuri/blog', $jar, null, ['X-Requested-With: XMLHttpRequest'])['corp']);
$puneCache($raspunsAbonament($abonamentDe(['valoare' => 130, 'perioada' => 'lunar', 'luni' => 1, 'echivalent_lunar' => 130])));
$lunar = $text($cerere('GET', '/admin/pluginuri/blog', $jar, null, ['X-Requested-With: XMLHttpRequest'])['corp']);
$verifica('„Cât costă” cu abonament anual: doar plata anuală; cu abonament lunar: doar lunar', str_contains($anual, 'Cu plata anuală:')
    && !str_contains($anual, 'Cu plata la 6 luni') && !str_contains($lunar, 'Cu plata anuală') && !str_contains($lunar, 'Cu plata la 6 luni'), $anual . ' || ' . $lunar);
$puneCache($doarComutator);
$faraPret = $text($cerere('GET', '/admin/pluginuri/fidelitate', $jar, null, ['X-Requested-With: XMLHttpRequest'])['corp']);
$verifica('fără preț: „Prețul îl afli de la noi.”, dependențele doar cu numele, fără total', str_contains($faraPret, 'Prețul îl afli de la noi.')
    && str_contains($faraPret, 'Are nevoie și de Magazin online, Catalog produse, Conturi clienți') && !str_contains($faraPret, '€')
    && !str_contains($faraPret, 'În total'), $faraPret);
$puneLicenta(['catalog', 'magazin', 'blog']);
$activ = $text($cerere('GET', '/admin/pluginuri/blog', $jar, null, ['X-Requested-With: XMLHttpRequest'])['corp']);
$verifica('activ: „Pluginul e activ pe site-ul tău.”, fără formular', str_contains($activ, 'Pluginul e activ pe site-ul tău.') && !str_contains($activ, 'Vreau'));
// „Se oprește”: o licență cu blogul în „se oprește”.
Licenta::instaleaza(Licenta::semneaza(['site' => $site, 'emisa_la' => gmdate('Y-m-d\TH:i:s\Z'), 'versiune' => ++$versiune,
    'pluginuri' => ['catalog' => 'pornit', 'magazin' => 'pornit', 'blog' => 'se_opreste']], $privata));
$seOpreste = $cerere('GET', '/admin/pluginuri/blog', $jar, null, ['X-Requested-With: XMLHttpRequest'])['corp'];
$verifica('se oprește: „Pluginul se oprește din <data>: merge încă, dar nu mai pornește nimic nou. Dacă vrei să-l păstrezi, spune-ne.”, '
    . 'formularul cu tip=pastrare și „Vreau să-l păstrez”',
    preg_match('#Pluginul se oprește din \d{1,2} [a-z]+ \d{4}: merge încă, dar nu mai pornește nimic nou\. Dacă vrei să-l păstrezi, spune-ne\.#u',
        $text($seOpreste)) === 1
    && str_contains($seOpreste, 'name="tip" value="pastrare"') && str_contains($text($seOpreste), 'Vreau să-l păstrez'), $text($seOpreste));
$lista = $cerere('GET', '/admin/pluginuri', $jar)['corp'];
$verifica('se oprește: pe card data-stare="se_opreste" și pastila „Se oprește din …” (ziua din care e în „se oprește”)',
    preg_match('#data-plugin="blog" data-stare="se_opreste"#', $lista) === 1
    && preg_match('#data-plugin="blog".*?Se oprește din \d{1,2} [a-z]+ \d{4}#su', $lista) === 1);

// Rolurile: doar administratorul general vede linkul din bara de jos și pagina.
$puneLicenta($toate);
$pagina = $cerere('GET', '/admin/pluginuri', $jar)['corp'];
$verifica('administratorul general: linkul „Pluginuri” în bara de jos, imediat înaintea lui „Vezi site-ul”, activ pe pagină, nu în meniu',
    preg_match('#<div class="ax-bara-subsol">\s*<a class="ax-meniu-link is-active" href="/admin/pluginuri" aria-current="page"><span class="nav-icon"><svg[^>]*>.*?</svg></span>'
        . '<span class="ax-meniu-eticheta">Pluginuri</span></a>\s*<a class="ax-meniu-link" href="/" target="_blank"#s', $pagina) === 1
    && preg_match('#<nav class="ax-meniu"[^>]*>(.*?)</nav>#s', $pagina, $nav) === 1 && !str_contains($nav[1], '/admin/pluginuri'));
$acasa = $cerere('GET', '/admin', $jar)['corp'];
$verifica('pe Acasă linkul e acolo, dar nu e activ', str_contains($acasa, '<a class="ax-meniu-link" href="/admin/pluginuri">'));
foreach (['magazin@exemplu.ro' => Auth::ROLE_STORE, 'blog@exemplu.ro' => Auth::ROLE_BLOG, 'emailuri@exemplu.ro' => Auth::ROLE_EMAILS] as $emailRol => $rol) {
    $jarRol = $logare($emailRol);
    $inainte = count($cereri());
    $prima = $cerere('GET', Auth::defaultPathForRole($rol), $jarRol);
    $paginaRol = $cerere('GET', '/admin/pluginuri', $jarRol);
    $detaliuRol = $cerere('GET', '/admin/pluginuri/blog', $jarRol, null, ['X-Requested-With: XMLHttpRequest']);
    $cerereRol = $cerere('POST', '/admin/pluginuri/cere', $jarRol, ['_csrf' => $jeton($prima['corp']) ?: 'x', 'plugin' => 'cupoane', 'tip' => 'activare']);
    $verifica($emailRol . ': fără linkul „Pluginuri”; pagina, detaliile și cererea refuzate (302), nicio cerere la CRM', $prima['cod'] === 200
        && !str_contains($prima['corp'], 'href="/admin/pluginuri"') && $paginaRol['cod'] === 302 && $detaliuRol['cod'] === 302 && $cerereRol['cod'] === 302
        && !str_contains($paginaRol['corp'] . $detaliuRol['corp'], 'data-plugin') && count($cereri()) === $inainte,
        $prima['cod'] . ' ' . $paginaRol['cod'] . ' ' . $detaliuRol['cod'] . ' ' . $cerereRol['cod']);
}
$faraLogare = $cerere('GET', '/admin/pluginuri', $dosarTest . '/jar-gol.txt');
$verifica('fără logare: la /admin/login', $faraLogare['cod'] === 302 && $faraLogare['locatie'] === '/admin/login');

// Căutarea: „Pluginuri” doar pentru administratorul general, fără numele vreunui plugin.
Plugins::folosesteStari(array_fill_keys($toate, Plugins::PORNIT));
$titluri = static function (array $roluri) use ($db): array {
    $r = CautareAdmin::cauta($db, 'pluginuri', $roluri);
    $titluri = [];
    foreach ($r['grupuri'] as $grup) {
        foreach ($grup['rezultate'] as $rez) {
            $titluri[] = $rez['titlu'] . '|' . $rez['detaliu'] . '|' . $rez['url'];
        }
    }
    return $titluri;
};
$verifica('căutarea „pluginuri”: pagina „Pluginuri” pentru administratorul general (și „abonament”, „preturi”)', $titluri([Auth::ROLE_GENERAL]) === ['Pluginuri||/admin/pluginuri']
    && in_array('Pluginuri||/admin/pluginuri', $titluri([Auth::ROLE_GENERAL]), true)
    && in_array('/admin/pluginuri', array_column(array_merge(...array_column(CautareAdmin::cauta($db, 'preturi', [Auth::ROLE_GENERAL])['grupuri'], 'rezultate')), 'url'), true),
    implode('; ', $titluri([Auth::ROLE_GENERAL])));
$verifica('căutarea „pluginuri” pentru magazin, blog și emailuri: nimic', $titluri([Auth::ROLE_STORE]) === [] && $titluri([Auth::ROLE_BLOG]) === []
    && $titluri([Auth::ROLE_EMAILS]) === []);
$paginaCautare = $text($cerere('GET', '/admin/cauta?q=pluginuri', $jar)['corp']);
$verifica('pagina rezultatelor (/admin/cauta?q=pluginuri) are „Pluginuri”, fără numele vreunui plugin', str_contains($paginaCautare, 'Pluginuri')
    && !str_contains($paginaCautare, 'Catalog produse') && !str_contains($paginaCautare, $numeIntern));
Plugins::reseteaza();

// =====================================================================
// D. Cererea unui plugin
// =====================================================================
$scrie('');
$scrie('== D. Cererea unui plugin (POST /admin/pluginuri/cere)');
$db->exec("DELETE FROM register_submit_logs WHERE status = 'l:cerere_plugin'");
$db->exec("DELETE FROM admin_activity_log WHERE action = 'cerere_plugin'");
$puneLicenta(['catalog', 'magazin']);
$puneCache($raspunsAbonament());
$fisierCereriSite = $dosarAdmin . '/' . AbonamentCrm::FISIER_CERERI;
@unlink($fisierCereriSite);
$detaliu = $cerere('GET', '/admin/pluginuri/cupoane', $jar);
$csrf = $jeton($detaliu['corp']);
$flash = static function () use ($cerere, $jar, $text): string {
    $corp = $cerere('GET', '/admin/pluginuri', $jar)['corp'];
    preg_match_all('#<div class="adm-mesaj adm-mesaj--(succes|eroare)"[^>]*>.*?</div>\s*</div>#s', $corp, $m);
    return $text(implode(' ', $m[0]));
};
$posteaza = static function (array $date, array $antete = []) use ($cerere, $jar): array {
    return $cerere('POST', '/admin/pluginuri/cere', $jar, $date, $antete);
};
$inainte = count($cereri('cerere-plugin'));
$r1 = $posteaza(['plugin' => 'cupoane', 'tip' => 'activare']);
$f1 = $flash();
$r2 = $posteaza(['_csrf' => 'gresit', 'plugin' => 'cupoane', 'tip' => 'activare']);
$verifica('fără jeton sau cu jeton greșit: refuzat (303), „Sesiunea formularului a expirat”, nicio cerere la CRM', $r1['cod'] === 303 && $r2['cod'] === 303
    && str_contains($f1, 'Sesiunea formularului a expirat') && count($cereri('cerere-plugin')) === $inainte, $r1['cod'] . ' ' . $f1);
$posteaza(['_csrf' => $csrf, 'plugin' => 'migrare_wordpress', 'tip' => 'activare']);
$fIntern = $flash();
$posteaza(['_csrf' => $csrf, 'plugin' => 'nu_exista', 'tip' => 'activare']);
$fNec = $flash();
$verifica('cheie internă sau necunoscută: „Pluginul cerut nu există.”, nicio cerere, fără numele uneltei interne', str_contains($fIntern, 'Pluginul cerut nu există.')
    && str_contains($fNec, 'Pluginul cerut nu există.') && !str_contains($fIntern, $numeIntern) && count($cereri('cerere-plugin')) === $inainte);
$rActiv = $posteaza(['_csrf' => $csrf, 'plugin' => 'magazin', 'tip' => 'activare']);
$fActiv = $flash();
$posteaza(['_csrf' => $csrf, 'plugin' => 'cupoane', 'tip' => 'pastrare']);
$fTip = $flash();
$verifica('plugin activ sau tip nepotrivit: refuzat, nicio cerere', $rActiv['locatie'] === '/admin/pluginuri/magazin' && str_contains($fActiv, 'e deja pornit')
    && str_contains($fTip, 'nu se potrivește') && count($cereri('cerere-plugin')) === $inainte, $fActiv . ' | ' . $fTip);
$rStrain = $posteaza(['_csrf' => $csrf, 'plugin' => 'cupoane', 'tip' => 'activare'], ['Origin: https://alt-site.exemplu.ro']);
$verifica('de pe alt site (Origin): 403 de la garda originii, nicio cerere', $rStrain['cod'] === 403 && count($cereri('cerere-plugin')) === $inainte, (string) $rStrain['cod']);

$raspunde('cerere-plugin', '{"stare":"trimisa","cerut_la":"2026-11-30"}', 201);
$mesaj = "  Bună ziua,\r\naș vrea cupoanele\x07 de luna viitoare.\x00  ";
$r = $posteaza(['_csrf' => $csrf, 'plugin' => 'cupoane', 'tip' => 'activare', 'mesaj' => $mesaj]);
$f = $flash();
$trimise = $cereri('cerere-plugin');
$ultima = end($trimise) ?: [];
$corpTrimis = json_decode((string) ($ultima['corp'] ?? ''), true);
$verifica('reușita: 303 la /admin/pluginuri/cupoane, „Am primit cererea pentru „Cupoane”. Te contactăm în curând.”', $r['cod'] === 303
    && $r['locatie'] === '/admin/pluginuri/cupoane' && str_contains($f, 'Am primit cererea pentru „Cupoane”. Te contactăm în curând.'), $r['cod'] . ' ' . $f);
$verifica('CRM-ul primește POST /api/site/cerere-plugin cu Bearer, Content-Type JSON UTF-8, Accept, User-Agent: andaxi-cms/cerere-plugin',
    count($trimise) === $inainte + 1 && ($ultima['metoda'] ?? '') === 'POST' && ($ultima['uri'] ?? '') === '/api/site/cerere-plugin'
    && ($ultima['antete']['authorization'] ?? '') === 'Bearer ' . $cheieSite && ($ultima['antete']['content-type'] ?? '') === 'application/json; charset=utf-8'
    && ($ultima['antete']['accept'] ?? '') === 'application/json' && ($ultima['antete']['user-agent'] ?? '') === 'andaxi-cms/cerere-plugin', json_encode($ultima['antete'] ?? []));
$verifica('corpul JSON: plugin, tip, mesajul curățat (fără caractere de control, rândurile păstrate), cerut_de {nume: "", email: adminul}',
    $corpTrimis === ['plugin' => 'cupoane', 'tip' => 'activare', 'mesaj' => "Bună ziua,\naș vrea cupoanele de luna viitoare.",
        'cerut_de' => ['nume' => '', 'email' => $adminEmail]], (string) ($ultima['corp'] ?? ''));
$notata = json_decode((string) @file_get_contents($fisierCereriSite), true);
$lista = $cerere('GET', '/admin/pluginuri', $jar)['corp'];
$detaliuCerut = $text($cerere('GET', '/admin/pluginuri/cupoane', $jar, null, ['X-Requested-With: XMLHttpRequest'])['corp']);
$verifica('cererea notată pe site (cereri-pluginuri.json, 0660): cardul „Cerut”, detaliile „Ai cerut acest plugin pe 30 noiembrie 2026…”, fără formular',
    ($notata['format'] ?? 0) === 1 && ($notata['cereri']['cupoane']['tip'] ?? '') === 'activare' && $mod($fisierCereriSite) === '0660'
    && preg_match('#data-plugin="cupoane" data-stare="cerut"#', $lista) === 1
    && str_contains($detaliuCerut, 'Ai cerut acest plugin pe 30 noiembrie 2026. Te contactăm în curând.') && !str_contains($detaliuCerut, 'Vreau acest plugin'), $detaliuCerut);
$inainte = count($cereri('cerere-plugin'));
$posteaza(['_csrf' => $csrf, 'plugin' => 'cupoane', 'tip' => 'activare']);
$f = $flash();
$verifica('a doua cerere pentru același plugin: oprită pe site („Ai cerut deja „Cupoane” pe 30 noiembrie 2026…”), nicio cerere la CRM',
    count($cereri('cerere-plugin')) === $inainte && str_contains($f, 'Ai cerut deja „Cupoane” pe 30 noiembrie 2026. Te contactăm în curând.'), $f);

$raspunde('cerere-plugin', '{"stare":"deja_cerut","cerut_la":"2026-11-28"}', 200);
$posteaza(['_csrf' => $csrf, 'plugin' => 'recenzii', 'tip' => 'activare']);
$f = $flash();
$verifica('deja_cerut de la CRM: „Ai cerut deja „Recenzii produse” pe 28 noiembrie 2026…”, notată pe site', str_contains($f, 'Ai cerut deja „Recenzii produse” pe 28 noiembrie 2026.')
    && isset(json_decode((string) @file_get_contents($fisierCereriSite), true)['cereri']['recenzii']), $f);
$raspunde('cerere-plugin', '{"stare":"deja_activ"}', 200);
$posteaza(['_csrf' => $csrf, 'plugin' => 'precomenzi', 'tip' => 'activare']);
$f = $flash();
$verifica('deja_activ: „„Precomenzi” e deja pornit pentru site-ul tău. Apare aici în cel mult 5 minute.”, nenotată',
    str_contains($f, '„Precomenzi” e deja pornit pentru site-ul tău. Apare aici în cel mult 5 minute.')
    && !isset(json_decode((string) @file_get_contents($fisierCereriSite), true)['cereri']['precomenzi']), $f);
// Limita de 5 cereri pe oră (LimitaCereri): până acum 4 cereri trecute de verificări (cele oprite înainte nu se numără);
// a cincea trece, a șasea e oprită pe site.
$raspunde('cerere-plugin', '{"stare":"trimisa","cerut_la":"2026-11-30"}', 201);
$posteaza(['_csrf' => $csrf, 'plugin' => 'oferte_bbd', 'tip' => 'activare']);
$f = $flash();
$verifica('a cincea cerere în oră trece', str_contains($f, 'Am primit cererea pentru „Oferte BBD”.'), $f);
$inainte = count($cereri('cerere-plugin'));
$posteaza(['_csrf' => $csrf, 'plugin' => 'produse_promo', 'tip' => 'activare']);
$f = $flash();
$verifica('limita (5 pe oră, pe adresa adminului): „Ai trimis mai multe cereri într-un timp scurt…”, nicio cerere la CRM',
    count($cereri('cerere-plugin')) === $inainte && str_contains($f, 'Ai trimis mai multe cereri într-un timp scurt. Încearcă din nou peste o oră.'), $f);
$db->exec("DELETE FROM register_submit_logs WHERE status = 'l:cerere_plugin'");
$raspunde('cerere-plugin', '{"error":"Prea multe cereri azi. Incearca maine."}', 429, ['Retry-After: 3600']);
$posteaza(['_csrf' => $csrf, 'plugin' => 'produse_promo', 'tip' => 'activare']);
$f429 = $flash();
$raspunde('cerere-plugin', '<html>eroare</html>', 500);
$posteaza(['_csrf' => $csrf, 'plugin' => 'produse_promo', 'tip' => 'activare']);
$f500 = $flash();
unset($raspunsuri['cerere-plugin']);
file_put_contents($fisierRaspuns, json_encode($raspunsuri));
$posteaza(['_csrf' => $csrf, 'plugin' => 'produse_promo', 'tip' => 'activare']);
$f404 = $flash();
$verifica('429 de la CRM: mesajul limitei; 500 și 404 (CRM vechi): „Cererea nu a putut fi trimisă acum… scrie-ne la contact@exemplu.ro.”',
    str_contains($f429, 'Ai trimis mai multe cereri într-un timp scurt.') && str_contains($f500, 'Cererea nu a putut fi trimisă acum. Încearcă din nou mai târziu sau scrie-ne la contact@exemplu.ro.')
    && str_contains($f404, 'Cererea nu a putut fi trimisă acum.') && !isset(json_decode((string) @file_get_contents($fisierCereriSite), true)['cereri']['produse_promo']),
    $f429 . ' | ' . $f500 . ' | ' . $f404);
$jurnalActivitate = $db->query("SELECT context_json FROM admin_activity_log WHERE action = 'cerere_plugin' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$contexte = array_map(static fn ($c): array => (array) json_decode((string) $c, true), $jurnalActivitate);
$rezultate = array_map(static fn (array $c): string => ($c['plugin'] ?? '?') . ':' . ($c['rezultat'] ?? '?'), $contexte);
$verifica('jurnalul activității: un rând „cerere_plugin” pe cerere (plugin, tip, rezultat)', $rezultate === ['cupoane:trimisa', 'cupoane:deja_cerut',
    'recenzii:deja_cerut', 'precomenzi:deja_activ', 'oferte_bbd:trimisa', 'produse_promo:limita', 'produse_promo:limita', 'produse_promo:eroare',
    'produse_promo:eroare']
    && ($contexte[0]['tip'] ?? '') === 'activare', implode(', ', $rezultate));
$tot = (string) @file_get_contents($dosarTest . '/site-server.log') . implode('', $jurnalActivitate) . (string) @file_get_contents($fisierCereriSite);
$verifica('cheia site-ului nu apare în jurnalul serverului, în jurnalul activității și în fișierul cererilor', !str_contains($tot, $cheieSite));
$opreste('site');

// Fără CRM (LICENTA_URL gol): adresa de email, nicio cerere.
$pornesteSite(false);
$jar = $logare($adminEmail);
$db->exec("DELETE FROM register_submit_logs WHERE status = 'l:cerere_plugin'");
@unlink($fisierCereriSite);
// Datele primite înainte (comutatorul pornit) rămân pe site și după ce LICENTA_URL se golește; doar cererile nu mai pleacă.
$puneCache($doarComutator);
$detaliu = $cerere('GET', '/admin/pluginuri/blog', $jar);
$t = $text($detaliu['corp']);
$host = (string) parse_url('http://127.0.0.1:' . $portSite, PHP_URL_HOST);
$verifica('fără CRM: „Ca să ceri acest plugin, scrie-ne la contact@andaxi.ro.” și „Scrie-ne un email” (mailto cu subiectul), fără formular',
    str_contains($t, 'Ca să ceri acest plugin, scrie-ne la ' . PaginaPluginuri::EMAIL_ANDAXI . '.') && str_contains($t, 'Scrie-ne un email')
    && str_contains($detaliu['corp'], 'href="mailto:' . PaginaPluginuri::EMAIL_ANDAXI . '?subject=' . htmlspecialchars(rawurlencode('Vreau pluginul Blog pe ' . $host), ENT_QUOTES) . '"')
    && !str_contains($detaliu['corp'], 'action="/admin/pluginuri/cere"'), $t);
$inainte = count($cereri());
// Jetonul sesiunii, dintr-o pagină cu formular (Setări site); pagina „Pluginuri” fără CRM nu are niciunul.
$posteaza(['_csrf' => $jeton($cerere('GET', '/admin/settings/store', $jar)['corp']), 'plugin' => 'blog', 'tip' => 'activare']);
$f = $flash();
$verifica('fără CRM, un POST trimis totuși: „Ca să ceri acest plugin, scrie-ne la …”, nicio cerere la CRM', count($cereri()) === $inainte
    && str_contains($f, 'Ca să ceri acest plugin, scrie-ne la ' . PaginaPluginuri::EMAIL_ANDAXI . '.'), $f);
// Fără CRM, un plugin care se oprește: textul și subiectul emailului vorbesc despre păstrarea lui, nu despre o cerere nouă.
Licenta::instaleaza(Licenta::semneaza(['site' => $site, 'emisa_la' => gmdate('Y-m-d\TH:i:s\Z'), 'versiune' => ++$versiune,
    'pluginuri' => ['catalog' => 'pornit', 'magazin' => 'pornit', 'blog' => 'se_opreste']], $privata));
$detaliu = $cerere('GET', '/admin/pluginuri/blog', $jar);
$t = $text($detaliu['corp']);
$verifica('fără CRM, blogul se oprește: „Ca să-l păstrezi, scrie-ne la …” și subiectul „Vreau să păstrez pluginul Blog pe …”',
    str_contains($t, 'Ca să-l păstrezi, scrie-ne la ' . PaginaPluginuri::EMAIL_ANDAXI . '.') && !str_contains($t, 'Ca să ceri acest plugin')
    && str_contains($detaliu['corp'], '?subject=' . htmlspecialchars(rawurlencode('Vreau să păstrez pluginul Blog pe ' . $host), ENT_QUOTES) . '"'), $t);
$posteaza(['_csrf' => $jeton($cerere('GET', '/admin/settings/store', $jar)['corp']), 'plugin' => 'blog', 'tip' => 'pastrare']);
$f = $flash();
$verifica('fără CRM, POST „pastrare”: „Ca să-l păstrezi, scrie-ne la …”, nicio cerere la CRM', count($cereri()) === $inainte
    && str_contains($f, 'Ca să-l păstrezi, scrie-ne la ' . PaginaPluginuri::EMAIL_ANDAXI . '.'), $f);
$opreste('site');
$opreste('crm');

$db->exec("DELETE FROM register_submit_logs WHERE status = 'l:cerere_plugin'");
$db->exec("DELETE FROM admin_activity_log WHERE action = 'cerere_plugin'");
$verifica('mesajul clientului: rândurile păstrate, caracterele de control scoase, cel mult 1000', PluginuriController::curataMesaj("a\tb\r\nc\x1b") === "ab\nc"
    && mb_strlen(PluginuriController::curataMesaj(str_repeat('ă', 1200))) === 1000);
$erori = (string) @file_get_contents($dosarTest . '/php-erori.log');
$verifica('jurnalul PHP al serverului testului fără avertismente', !preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', $erori), $erori);

Licenta::reseteaza(true);
Plugins::folosesteJurnal(null);
Plugins::reseteaza();
LicentaSincronizare::configureaza(null);
AbonamentCrm::reseteaza();

$scrie('');
$scrie('Rezultat: ' . $trecute . ' trecute, ' . $esuate . ' eșuate.');
exit($esuate === 0 ? 0 : 1);
