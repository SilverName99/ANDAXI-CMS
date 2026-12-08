<?php

declare(strict_types=1);

/**
 * Poarta G-automatizari: pluginul `automatizari` (26 nov 2026; docs/PLUGINURI.md, „Automatizări newsletter”), pe baza de test
 * cu datele demo, abonați, comenzi și coșuri inventate (adrese @exemplu.ro), cu ceasul motorului înghețat
 * (App\Support\Automatizari\Ceas) și serverul de dezvoltare pentru căile adevărate (confirmarea abonării, înregistrarea,
 * schimbarea statusului unei comenzi, adminul, pixelul și clicurile):
 *
 *   tools/dev/php.sh tools/dev/test-automatizari.php                 # A–I
 *   tools/dev/php.sh tools/dev/test-automatizari.php --fara-browser  # fără H (Chromium)
 *
 * A. Regulile, fără server: setările curățate, arborele verificat (tipuri, chei, „Dacă” doar la capăt, adâncimea), așteptarea
 *    cu intervalul orar, amprenta subiectului (aceeași în PHP și în SQL), bugetul.
 * B. Fiecare declanșator, din calea lui adevărată: abonat confirmat (POST /newsletter/confirmare, cu și fără lista aleasă; „doar
 *    abonați noi”: adresa nouă și dubla confirmare intră, dezabonatul revenit, adresa de pe lista „nu trimite”, abonatul altei
 *    liste și urmele unui abonat șters nu; bifa oprită face exact ce făcea fluxul înainte),
 *    comandă plasată (punctul comanda.plasata, cu filtrul pe categorie și pe produs, plata cu cardul așteptată, comanda anulată),
 *    comandă finalizată (POST /admin/orders/{id}/status; doar prima comandă), coș abandonat (cronul; regula fără emailuri duble
 *    față de emailul clasic; „Produsele din coș”, 3 dec 2026: produsele coșului fiecărei rulări, fără cele oprite, în coloană, coșul
 *    gol, sursa oferită doar la „Coș abandonat”), client inactiv (fereastra de 30 de zile, o dată pe oră), cont nou (POST /register),
 *    etichetă primită.
 * C. Pașii: așteaptă (cu ceasul mutat; intervalul orar), dacă / altfel (fiecare condiție, deschiderea și clicul prin
 *    pixelul și linkul adevărate; „A folosit codul de reducere” și fluxul cod → email → 13 zile → amintire, 3 dec 2026;
 *    „Countdown” până expiră codul fiecărui abonat; „Produsele din ultima comandă” = produsele comenzii rulării), trimite email (codurile, subsolul de dezabonare semnat, List-Unsubscribe, urmărirea; fără
 *    urmărire pentru cine a refuzat-o), cod de reducere (cupon unic, idempotent), etichete, liste, anunță-mă.
 * D. O singură dată pe subiect, reintrarea (eveniment nou da, același eveniment nu), abonații dezabonați / respinși / pe
 *    lista „nu trimite” săriți la fiecare email, neabonații care nu intră deloc.
 * E. Bugetul comun cu campaniile (în proces și prin cronul adevărat), căderea la jumătate și reluarea fără retrimitere,
 *    eșecurile (3 încercări, apoi ieșirea; 5 la rând opresc trecerea), automatizarea oprită, pasul șters.
 * F. Pluginul se oprește / oprit: nimeni nu intră, fluxurile în curs se termină / nimic nu se mișcă; garda; linkurile din
 *    emailurile trimise merg; emailul clasic de coș abandonat ca înainte.
 * G. Adminul prin HTTP: lista, șabloanele, editorul, salvarea (CSRF, arbore greșit), pornirea, copia, ștergerea, emailul nou,
 *    testul, eticheta, previzualizarea izolată, builderul (type=automatizare), rolurile, scăparea textelor.
 * G3. „Statistici” (3 dec 2026): butonul din listă și din editor, cifrele unui flux cu rulări și trimiteri scrise direct, emailurile
 *    pe pași, oamenii (stare, pas, motiv, deschis, clic, codul folosit), filtrele, căutarea, paginarea, 404, rolurile, scăparea.
 * W. Pista J (tools/dev/lib/test-automatizari-wc.php), în proces, pe pachetul unui site mutat de pe MailPoet și WooCommerce: „Abonat nou”
 *    din confirmarea MailPoet adevărată (un singur drum, lista în context), acordul pe lista fluxului, „Cont nou” din checkout-ul
 *    WooCommerce, „Comanda e livrată” prin DupaPlata (virtual și descărcabil) cu emailul de serviciu la cumpărătorul neabonat și cel de
 *    marketing sărit, ritmul trimiterilor, nivelul „basic” al urmăririi.
 * H. În Chromium (tools/dev/automatizari-browser.cjs): editorul (adăugarea unui pas din „+”, panoul, salvarea), lista; fără
 *    erori JS; mișcarea redusă.
 * I. Curățenia: toată baza pusă la loc (CHECKSUM TABLE), licența „toate”, jurnalul PHP fără avertismente noi.
 *
 * Raportul: $CMS_DEV_DIR/test-automatizari-raport.txt. Cod de ieșire 0 doar dacă totul a trecut.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
require_once $radacina . '/bootstrap.php';
require_once __DIR__ . '/lib/salvari-admin.php';

use App\Support\Automatizari\Catalog;
use App\Support\Automatizari\Ceas;
use App\Support\Automatizari\CadereSimulata;
use App\Support\Automatizari\Conditii;
use App\Support\Automatizari\CoduriReducere;
use App\Support\Automatizari\Declansatoare;
use App\Support\Automatizari\Flux;
use App\Support\Automatizari\Motor;
use App\Support\Automatizari\Rulari;
use App\Support\Automatizari\Servicii;
use App\Support\Automatizari\Trimitere;
use App\Support\BugetTrimitere;
use App\Support\Database;
use App\Support\EmailAutomation;
use App\Support\Hooks;
use App\Support\NewsletterEtichete;
use App\Support\NewsletterService;
use App\Support\ProduseEmail;
use App\Support\Paths;
use App\Support\Plugins;
use App\Support\ResponseCache;
use App\Support\Settings;

$faraBrowser = in_array('--fara-browser', $argv, true);
$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$fisierRaport = $dosarDev . '/test-automatizari-raport.txt';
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
$scrie('Test automatizările newsletterului ANDAXI-CMS — ' . date('Y-m-d H:i:s') . ', PHP ' . PHP_VERSION);

// ── A. Regulile, fără server ─────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== A. Regulile, fără server');
$asteapta = Catalog::setariPas('asteapta', ['cat' => '99999', 'unitate' => 'secole', 'doar_ziua' => '1', 'ora_de' => 22, 'ora_pana' => 5]);
$verifica('așteptarea: numărul adus între limite, unitatea necunoscută → zile, un interval orar întors → 9–20',
    $asteapta === ['cat' => 1000, 'unitate' => 'zile', 'doar_ziua' => true, 'ora_de' => 9, 'ora_pana' => 20], json_encode($asteapta));
$cod = Catalog::setariPas('cod_reducere', ['tip' => 'percent', 'valoare' => 500, 'zile' => 0, 'prefix' => 'ab-c<1>"', 'cumulabil' => 'on']);
$verifica('codul de reducere: procentul cel mult 90, zilele cel puțin 1, începutul doar litere și cifre (mari)',
    $cod === ['tip' => 'percent', 'valoare' => 90.0, 'zile' => 1, 'prefix' => 'ABC1', 'cumulabil' => true], json_encode($cod));
// „Cod unic” (3 dec 2026): codurile cunoscute scrise cu litere mari sau cu spații tot se înlocuiesc; blocul „Cod unic” are
// mereu {{cod_reducere}}, iar în emailul compus apare codul abonatului.
$valoriTest = \App\Support\Automatizari\Trimitere::valoriCoduri(['cod_reducere' => ['cod' => 'BUN-7K2Q', 'valoare_text' => '10%', 'expira_text' => '17.12.2026'],
    'prenume' => 'Ana'], 'ana@exemplu.ro', []);
$inlocuit = \App\Support\Automatizari\Trimitere::faraCoduriRamase(\App\Support\Automatizari\Trimitere::inlocuiesteCodurile(
    '{{COD_REDUCERE}}|{{ Prenume }}|{{cod_reducere_valoare}}|{{Necunoscut_Aici}}|{{ }}', $valoriTest, true));
$verifica('codurile cu litere mari sau cu spații: {{COD_REDUCERE}} și {{ Prenume }} înlocuite, unul necunoscut rămâne', $inlocuit === 'BUN-7K2Q|Ana|10%|{{Necunoscut_Aici}}|{{ }}', $inlocuit);
$blocUnic = NewsletterService::normalizeBlocks([['type' => 'coupon', 'unic' => 1, 'code' => 'ALTCEVA', 'content' => '{{cod_reducere_valoare}} reducere',
    'note' => 'Valabil până pe {{cod_reducere_expira}}'], ['type' => 'coupon', 'code' => 'DEMO10']]);
$htmlUnic = \App\Support\Automatizari\Trimitere::inlocuiesteCodurile(NewsletterService::renderHtmlFromBlocks($blocUnic, 'Test', true, true), $valoriTest, true);
$verifica('blocul „Cod unic”: codul e mereu {{cod_reducere}}, în email codul abonatului, reducerea și data; „Cod reducere” rămâne cuponul ales',
    ($blocUnic[0]['unic'] ?? 0) === 1 && $blocUnic[0]['code'] === '{{cod_reducere}}' && !isset($blocUnic[1]['unic']) && $blocUnic[1]['code'] === 'DEMO10'
    && str_contains($htmlUnic, '>BUN-7K2Q</div>') && str_contains($htmlUnic, '10% reducere') && str_contains($htmlUnic, 'Valabil până pe 17.12.2026')
    && str_contains($htmlUnic, '>DEMO10</div>'), json_encode($blocUnic));
$conditie = Catalog::setariPas('daca', ['conditie' => 'rau', 'email_pas' => '../x']);
$verifica('condiția necunoscută → „A deschis”; o cheie de pas greșită se scoate', $conditie === ['conditie' => 'a_deschis', 'email_pas' => ''], json_encode($conditie));
$verifica('id-urile: doar numere pozitive, fără dubluri, din listă sau text', Catalog::iduri(['3', 3, '-1', 'x', 0, '7']) === [3, 7]
    && Catalog::iduri('4, 5 x 6') === [4, 5, 6]);
$anunt = Catalog::setariPas('anunta', ['destinatari' => 'a@exemplu.ro, rau, B@EXEMPLU.RO; c@exemplu.ro,d@exemplu.ro,e@exemplu.ro,f@exemplu.ro']);
$verifica('anunțul: doar adrese valide, cel mult 5, cu litere mici', $anunt['destinatari'] === 'a@exemplu.ro, b@exemplu.ro, c@exemplu.ro, d@exemplu.ro, e@exemplu.ro',
    $anunt['destinatari']);
[$randuri, $erori] = Flux::randuriDinArbore([
    ['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email_id' => 4]],
    ['cheie' => 'p2', 'tip' => 'daca', 'setari' => ['conditie' => 'a_deschis'], 'da' => [['cheie' => 'p3', 'tip' => 'asteapta', 'setari' => []]],
        'nu' => [['cheie' => 'p4', 'tip' => 'eticheta_adauga', 'setari' => ['eticheta_id' => 2]], ['cheie' => 'p5', 'tip' => 'lista_adauga', 'setari' => ['lista_id' => 1]]]],
]);
$harta = array_column($randuri, null, 'cheie');
$verifica('arborele → graful: următorul, ramurile Da / Nu, ordinea', $erori === [] && $harta['p1']['urmator'] === 'p2' && $harta['p2']['da'] === 'p3'
    && $harta['p2']['nu'] === 'p4' && $harta['p4']['urmator'] === 'p5' && $harta['p2']['urmator'] === null && $harta['p1']['ordine'] === 1, json_encode($randuri));
$pasiInapoi = [];
foreach ($randuri as $r) {
    $pasiInapoi[$r['cheie']] = $r;
}
$arboreInapoi = Flux::arbore($pasiInapoi);
$verifica('graful → arborele (dus-întors)', count($arboreInapoi) === 2 && $arboreInapoi[1]['nu'][1]['cheie'] === 'p5' && $arboreInapoi[1]['da'][0]['cheie'] === 'p3');
[, $erori] = Flux::randuriDinArbore([['cheie' => 'p1', 'tip' => 'daca', 'setari' => [], 'da' => [], 'nu' => []], ['cheie' => 'p2', 'tip' => 'email', 'setari' => []]]);
$verifica('arborele greșit: un pas după „Dacă / altfel” e refuzat', $erori !== [], json_encode($erori));
[, $erori] = Flux::randuriDinArbore([['cheie' => 'p1', 'tip' => 'email', 'setari' => []], ['cheie' => 'p2', 'tip' => 'actiune_proprie', 'setari' => []],
    ['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => []]]);
$verifica('arborele greșit: tip necunoscut (acțiune proprie, schimbarea rolului, a statusului comenzii nu există) și cheie repetată', count($erori) === 2, json_encode($erori));
$adanc = [];
for ($i = 15; $i >= 1; $i--) {
    $adanc = [['cheie' => 'd' . $i, 'tip' => 'daca', 'setari' => [], 'da' => $adanc, 'nu' => []]];
}
[, $erori] = Flux::randuriDinArbore($adanc);
$verifica('arborele greșit: prea multe ramuri una în alta', $erori !== [], json_encode($erori));
$verifica('tipurile de pas sunt exact cele cerute (fără acțiune proprie, rol, status de comandă)', array_keys(Catalog::PASI) === ['asteapta', 'daca', 'email',
    'anunta', 'cod_reducere', 'eticheta_adauga', 'eticheta_scoate', 'lista_muta', 'lista_adauga']);
// 2 dec 2026: pasul se numește „Cod unic de reducere” (doar numele arătat; cheia `cod_reducere` și datele rămân).
$verifica('pasul `cod_reducere` se numește „Cod unic de reducere” (cheia și grupul neschimbate)',
    Catalog::PASI['cod_reducere'] === ['eticheta' => 'Cod unic de reducere', 'grup' => 'mesaje']);
$fereastra = ['cat' => 1, 'unitate' => 'ore', 'doar_ziua' => true, 'ora_de' => 9, 'ora_pana' => 20];
$verifica('așteptarea cu intervalul orar: 19:30 + 1 oră → a doua zi la 9:00; 03:00 + 1 oră → 9:00; 10:00 + 1 oră → 11:00',
    Motor::scadentaAsteptare('2026-12-01 19:30:00', $fereastra)->format('Y-m-d H:i') === '2026-12-02 09:00'
    && Motor::scadentaAsteptare('2026-12-01 03:00:00', $fereastra)->format('Y-m-d H:i') === '2026-12-01 09:00'
    && Motor::scadentaAsteptare('2026-12-01 10:00:00', $fereastra)->format('Y-m-d H:i') === '2026-12-01 11:00'
    && Motor::scadentaAsteptare('2026-12-01 10:00:00', ['cat' => 3, 'unitate' => 'zile'])->format('Y-m-d H:i') === '2026-12-04 10:00');
$verifica('așteptarea în zile peste schimbarea orei (ora de vară, 28 martie 2027; cea de iarnă, 31 octombrie 2027): aceeași oră din zi, nu cu o oră alături',
    Motor::scadentaAsteptare('2027-03-27 19:30:00', ['cat' => 1, 'unitate' => 'zile'] + $fereastra)->format('Y-m-d H:i') === '2027-03-28 19:30'
    && Motor::scadentaAsteptare('2027-10-29 10:00:00', ['cat' => 3, 'unitate' => 'zile'])->format('Y-m-d H:i') === '2027-11-01 10:00'
    && Motor::scadentaAsteptare('2027-03-25 10:00:00', ['cat' => 1, 'unitate' => 'saptamani'])->format('Y-m-d H:i') === '2027-04-01 10:00'
    && Motor::scadentaAsteptare('2027-03-28 01:30:00', ['cat' => 2, 'unitate' => 'ore'])->format('Y-m-d H:i') === '2027-03-28 04:30',
    Motor::scadentaAsteptare('2027-03-27 19:30:00', ['cat' => 1, 'unitate' => 'zile'] + $fereastra)->format('Y-m-d H:i'));
$buget = new BugetTrimitere(3, null);
$buget->consuma(2);
$verifica('bugetul: 3 − 2 = 1, apoi epuizat', $buget->ramase() === 1 && !$buget->epuizat() && (function () use ($buget): bool { $buget->consuma(); return $buget->epuizat(); })());
$verifica('textul reducerii: 10% și 25,5 lei', Catalog::textReducere('percent', 10.0) === '10%' && Catalog::textReducere('fixed', 25.5) === '25,5 lei');

// ── Serverul și baza ─────────────────────────────────────────────────────────────────────────────────────────────────
$port = (int) (getenv('CMS_DEV_PORT') ?: '8701');
$baza = 'http://127.0.0.1:' . $port;
$cerere = static function (string $metoda, string $cale, ?string $jar = null, array $date = [], array $antete = []) use ($baza): array {
    $primite = [];
    $c = curl_init(str_starts_with($cale, 'http') ? $cale : $baza . $cale);
    curl_setopt_array($c, [
        CURLOPT_CUSTOMREQUEST => $metoda, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOPROXY => '*',
        CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => array_merge(['User-Agent: Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/124.0 Safari/537.36',
            'Accept: text/html,application/json,*/*;q=0.8', 'Origin: ' . $baza], $antete),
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
if (!Flux::disponibil($db) || !NewsletterEtichete::disponibil($db)) {
    $scrie('EROARE: baza nu are tabelele migrărilor automatizari/0078 și newsletter/0082 (tools/dev/php.sh scripts/migreaza.php --aplica)');
    exit(1);
}
if (!Plugins::activ('automatizari')) {
    $scrie('EROARE: licența de test nu are pluginul automatizari pornit (tools/dev/php.sh tools/dev/licenta.php toate)');
    exit(1);
}
$unu = static function (string $sql, array $p = []) use ($db): string {
    $stmt = $db->prepare($sql);
    $stmt->execute($p);
    $v = $stmt->fetchColumn();
    return $v === false || $v === null ? '' : (string) $v;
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
$fisierErori = $dosarDev . '/php-erori.log';
$pozitieErori = is_file($fisierErori) ? (int) filesize($fisierErori) : 0;
$parolaAdmin = trim((string) @file_get_contents($dosarDev . '/admin-parola.txt'));
$jarAdmin = $dosarDev . '/test-automatizari-admin-' . getmypid() . '.txt';
$jarEmailuri = $dosarDev . '/test-automatizari-emailuri-' . getmypid() . '.txt';
$jarMagazin = $dosarDev . '/test-automatizari-magazin-' . getmypid() . '.txt';
$jarClient = $dosarDev . '/test-automatizari-client-' . getmypid() . '.txt';
$licentaSchimbata = false;
$puneLaLoc = static function () use (&$licentaSchimbata, $db, $tabeleBaza, $instantaneu, $radacina, $jarAdmin, $jarEmailuri, $jarMagazin, $jarClient,
    $sesiuniInainte, $amPornitServerul): void {
    Ceas::fixeaza(null);
    Plugins::reseteaza();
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
    foreach ([$jarAdmin, $jarEmailuri, $jarMagazin, $jarClient] as $jar) {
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
$jeton = static fn (string $html): string => preg_match('/name="_csrf" value="([^"]+)"/', $html, $m) === 1 ? $m[1]
    : (preg_match('/"csrf":"([0-9a-f]{64})"/', $html, $m2) === 1 ? $m2[1] : '');

// Ce stare au pluginurile în proces (licența „toate”); pentru „se oprește” / „oprit” se schimbă doar automatizari.
$stariToate = array_fill_keys(Plugins::chei(), Plugins::PORNIT);
$cuStarea = static function (string $stare) use ($stariToate): void {
    Plugins::folosesteStari(array_merge($stariToate, ['automatizari' => $stare]));
};

// Datele inventate: liste, etichete, abonați, comenzi, coșuri. Toate adresele @exemplu.ro, numele fictive.
$setari = Settings::all($db);
$listaImplicita = NewsletterService::defaultListId($db);
$db->prepare('INSERT INTO newsletter_lists (name, description, is_default) VALUES (:n, :d, 0)')->execute(['n' => 'Test automatizări A', 'd' => 'Listă de test']);
$listaA = (int) $db->lastInsertId();
$db->prepare('INSERT INTO newsletter_lists (name, description, is_default) VALUES (:n, :d, 0)')->execute(['n' => 'Test automatizări B', 'd' => 'Listă de test']);
$listaB = (int) $db->lastInsertId();
$abonat = static function (string $email, string $stare = 'active', array $liste = [], int $faraUrmarire = 0, string $nume = 'Ana Exemplu') use ($db, $listaImplicita): int {
    $db->prepare('INSERT INTO newsletter_subscribers (email, name, status, fara_urmarire, confirmed_at) VALUES (:e, :n, :s, :f, NOW())')
        ->execute(['e' => $email, 'n' => $nume, 's' => $stare, 'f' => $faraUrmarire]);
    $id = (int) $db->lastInsertId();
    foreach (array_merge([$listaImplicita], $liste) as $l) {
        $db->prepare('INSERT IGNORE INTO newsletter_list_subscribers (list_id, subscriber_id) VALUES (:l, :s)')->execute(['l' => $l, 's' => $id]);
    }
    return $id;
};
$nrComanda = 990000;
$produse = $db->query('SELECT id, category_id FROM products WHERE deleted_at IS NULL AND is_active = 1 AND category_id IS NOT NULL ORDER BY id LIMIT 6')
    ->fetchAll(PDO::FETCH_ASSOC);
$produsA = (int) $produse[0]['id'];
$categorieA = (int) $produse[0]['category_id'];
$produsB = 0;
foreach ($produse as $p) {
    if ((int) $p['category_id'] !== $categorieA) {
        $produsB = (int) $p['id'];
        break;
    }
}
$comanda = static function (string $email, string $status = 'pending', float $total = 120.0, array $produseComanda = [], ?string $creata = null,
    string $prenume = 'Ana') use ($db, &$nrComanda): int {
    $nrComanda++;
    $db->prepare(
        'INSERT INTO orders (order_number, status, payment_method, payment_status, billing_first_name, billing_last_name, billing_email, billing_phone,
            billing_address_line1, billing_city, billing_county, billing_postcode, subtotal, shipping_cost, total, created_at)
         VALUES (:n, :s, :pm, :ps, :fn, :ln, :e, :ph, :a, :c, :j, :cp, :sub, 0, :t, :cr)'
    )->execute(['n' => (string) $nrComanda, 's' => $status, 'pm' => $status === 'pending_payment' ? 'stripe' : 'ramburs',
        'ps' => $status === 'pending_payment' ? 'unpaid' : 'paid', 'fn' => $prenume, 'ln' => 'Exemplu', 'e' => $email, 'ph' => '0700000000',
        'a' => 'Strada Exemplu 1', 'c' => 'Orașul Demo', 'j' => 'Demo', 'cp' => '000000', 'sub' => $total, 't' => $total,
        'cr' => $creata ?? date('Y-m-d H:i:s')]);
    $id = (int) $db->lastInsertId();
    foreach ($produseComanda as $pid) {
        $db->prepare('INSERT INTO order_items (order_id, product_id, product_name, quantity, unit_price, line_total) VALUES (:o, :p, :n, 1, :u, :u2)')
            ->execute(['o' => $id, 'p' => $pid, 'n' => 'Produs demo', 'u' => $total, 'u2' => $total]);
    }
    return $id;
};
/** O automatizare activă, cu pașii dați (emailurile: cheia locală → [subiect, text]). */
$automatizare = static function (string $declansator, array $setariD, array $pasi, array $emailuri = [], bool $reintrare = false, string $nume = '')
    use ($db, $setari): int {
    $definitii = [];
    foreach ($emailuri as $cheie => [$subiect, $text]) {
        $definitii[$cheie] = ['nume' => $subiect, 'subiect' => $subiect, 'blocuri' => [
            ['type' => 'header', 'content' => $subiect], ['type' => 'text', 'content' => $text],
            ['type' => 'button', 'label' => 'Vezi magazinul', 'url' => '/magazin']]];
    }
    $id = Flux::creeaza($db, $nume !== '' ? $nume : 'Test ' . $declansator, $declansator, $setariD, $pasi, null, $definitii);
    if ($reintrare) {
        $db->prepare('UPDATE automatizari SET permite_reintrarea = 1 WHERE id = :id')->execute(['id' => $id]);
    }
    $probleme = Flux::schimbaStarea($db, $id, 'activa');
    if ($probleme !== []) {
        throw new RuntimeException('automatizarea de test nu pornește: ' . implode(' ', $probleme));
    }
    return $id;
};
$rulari = static fn (int $a): array => $db->query('SELECT * FROM automatizari_rulari WHERE automatizare_id = ' . $a . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$trimise = static fn (int $a, string $stare = 'sent'): int => (int) $db->query("SELECT COUNT(*) FROM automatizari_trimiteri WHERE automatizare_id = {$a} AND stare = '{$stare}'")->fetchColumn();
$dosarMail = $dosarDev . '/mail';
@mkdir($dosarMail, 0775, true);
$emailuriNoi = static function (callable $fn) use ($dosarMail): array {
    $inainte = glob($dosarMail . '/*.eml') ?: [];
    $fn();
    clearstatcache();
    $noi = array_values(array_diff(glob($dosarMail . '/*.eml') ?: [], $inainte));
    sort($noi);
    return array_map(static function (string $f): string {
        $brut = (string) file_get_contents($f);
        // Corpul poate fi quoted-printable sau base64: îl decodăm cât să putem căuta în el.
        $decodat = quoted_printable_decode($brut);
        if (preg_match_all('/\r?\n\r?\n([A-Za-z0-9+\/=\r\n]{200,})/', $brut, $m)) {
            foreach ($m[1] as $bucata) {
                $b = base64_decode(preg_replace('/\s+/', '', $bucata) ?? '', true);
                if (is_string($b)) {
                    $decodat .= "\n" . $b;
                }
            }
        }
        return $decodat;
    }, $noi);
};
$tura = static function (?BugetTrimitere $b = null, array $optiuni = []) use ($db, $setari): array {
    return Motor::ruleaza($db, $setari, $b ?? new BugetTrimitere(1000, null), $optiuni);
};
$acumReal = static fn (): string => date('Y-m-d H:i:s');

// ── B. Declanșatoarele ──────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== B. Declanșatoarele, din căile lor adevărate');
// B1. Abonat nou confirmat, prin linkul adevărat (POST /newsletter/confirmare/{token}).
$aConfirmat = $automatizare('abonat_confirmat', ['lista_id' => 0], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    ['e1' => ['Bun venit, {{prenume}}!', 'Mulțumim, {{prenume}}.']]);
$aConfirmatLista = $automatizare('abonat_confirmat', ['lista_id' => $listaB], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    ['e1' => ['Bun venit în lista B', 'Text']]);
$db->prepare("INSERT INTO newsletter_subscribers (email, name, status, pending_at) VALUES ('confirmare.automat@exemplu.ro', 'Ioana Exemplu', 'pending', NOW())")->execute();
$idPending = (int) $db->lastInsertId();
$db->prepare('INSERT INTO newsletter_list_subscribers (list_id, subscriber_id) VALUES (:l, :s)')->execute(['l' => $listaA, 's' => $idPending]);
$url = NewsletterService::urlConfirmare($idPending, 'confirmare.automat@exemplu.ro', time());
$r = $cerere('POST', (string) parse_url($url, PHP_URL_PATH));
$rAbonat = $rulari($aConfirmat);
$verifica('abonat confirmat: POST /newsletter/confirmare → abonatul activ și o rulare în automatizare (cu prenumele lui)', $r['cod'] === 200
    && count($rAbonat) === 1 && $rAbonat[0]['email'] === 'confirmare.automat@exemplu.ro'
    && (json_decode((string) $rAbonat[0]['context_json'], true)['prenume'] ?? '') === 'Ioana', $r['cod'] . ' ' . json_encode($rAbonat));
$verifica('abonat confirmat, cu lista aleasă B: abonatul din lista A nu intră', $rulari($aConfirmatLista) === []);
$r = $cerere('POST', (string) parse_url($url, PHP_URL_PATH));
$verifica('al doilea clic pe același link nu mai face o rulare', count($rulari($aConfirmat)) === 1);
$verifica('jurnalul: „intrat” și „pas”, fără adresa de email în detalii', $unu('SELECT COUNT(*) FROM automatizari_jurnal WHERE automatizare_id = :a AND eveniment IN (\'intrat\', \'pas\')',
    ['a' => $aConfirmat]) === '2' && $unu("SELECT COUNT(*) FROM automatizari_jurnal WHERE detalii LIKE '%@%'") === '0');

// B1b. „Doar adresele abonate prima dată” (setarea `doar_noi` a declanșatorului; Declansatoare::abonareAnterioara): fluxul
// proprietarului (cod de reducere unic, apoi emailul) primește doar adresele care n-au mai fost niciodată abonate. Cererea
// trece prin formular (NewsletterService::cerereAbonare), confirmarea prin linkul adevărat (POST /newsletter/confirmare).
$verifica('„doar abonați noi”: bifa curățată ca listele, implicit oprită; o listă salvată înainte (`lista_id`) se citește ca lista ei (pista J)',
    Catalog::setariDeclansator('abonat_confirmat', ['lista_id' => '3', 'doar_noi' => 'on']) === ['liste' => [3], 'doar_noi' => true]
    && Catalog::setariDeclansator('abonat_confirmat', []) === ['liste' => [], 'doar_noi' => false]
    && Catalog::setariDeclansator('abonat_confirmat', ['lista_id' => 0, 'doar_noi' => 'nu'])['doar_noi'] === false
    && Catalog::setariDeclansator('abonat_confirmat', ['liste' => ['4', 4, 'x', 2], 'lista_id' => 2]) === ['liste' => [4, 2], 'doar_noi' => false]);
Flux::schimbaStarea($db, $aConfirmat, 'oprita');
$pasiNoi = [['cheie' => 'p1', 'tip' => 'cod_reducere', 'setari' => ['tip' => 'percent', 'valoare' => 10, 'zile' => 14, 'prefix' => 'NOU']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]];
$emailNoi = ['e1' => ['Bun venit! Codul tău: {{cod_reducere}}', 'Codul {{cod_reducere}} îți dă {{cod_reducere_valoare}}.']];
$aDoarNoi = $automatizare('abonat_confirmat', ['lista_id' => 0, 'doar_noi' => true], $pasiNoi, $emailNoi, false, 'Bun venit doar abonaților noi');
$aToti = $automatizare('abonat_confirmat', ['lista_id' => 0, 'doar_noi' => false], $pasiNoi, $emailNoi, false, 'Bun venit tuturor');
// Un flux salvat înainte de setare (fără cheia `doar_noi`): trebuie să meargă exact ca unul cu bifa oprită.
$aVechi = $automatizare('abonat_confirmat', ['lista_id' => 0], $pasiNoi, $emailNoi, false, 'Bun venit, salvat înainte de bifă');
$db->prepare('UPDATE automatizari SET setari_json = :s WHERE id = :a')->execute(['s' => '{"lista_id":0}', 'a' => $aVechi]);
$verifica('„doar abonați noi”: setarea ajunge în bază; un flux de dinainte (fără cheie) se citește cu bifa oprită',
    json_decode($unu('SELECT setari_json FROM automatizari WHERE id = :a', ['a' => $aDoarNoi]), true) === ['liste' => [], 'doar_noi' => true]
    && Flux::citeste($db, $aVechi)['setari'] === ['liste' => [], 'doar_noi' => false]);
$emailuriRulari = static fn (int $a): array => array_column($rulari($a), 'email');
$ipNoi = 40;
$idAdresa = static fn (string $email): int => (int) $unu('SELECT id FROM newsletter_subscribers WHERE email = :e', ['e' => $email]);
/** Cererea din formular, apoi clicul pe linkul de confirmare (calea adevărată, prin server). */
$cereSiConfirma = static function (string $email, int $lista = 0) use ($db, $setari, $cerere, &$ipNoi, $idAdresa): array {
    $ipNoi++;
    $stare = NewsletterService::cerereAbonare($db, $lista, $email, 'Elena Exemplu', '198.51.100.' . $ipNoi, $setari)['stare'];
    $id = $idAdresa($email);
    $cod = 0;
    if ($stare === 'trimis') {
        $cod = $cerere('POST', (string) parse_url(NewsletterService::urlConfirmare($id, $email, time()), PHP_URL_PATH))['cod'];
    }
    return ['stare' => $stare, 'cod' => $cod, 'id' => $id];
};
// 1. O adresă nouă: intră (emailul de confirmare din „Emailuri trimise” nu e o abonare de dinainte).
$s1 = $cereSiConfirma('prima.data@exemplu.ro');
$verifica('„doar abonați noi”: o adresă nouă, cerută din formular și confirmată din email, intră (confirmarea din istoric nu contează)',
    $s1['stare'] === 'trimis' && $s1['cod'] === 200 && in_array('prima.data@exemplu.ro', $emailuriRulari($aDoarNoi), true)
    && $unu("SELECT COUNT(*) FROM email_send_history WHERE recipient = 'prima.data@exemplu.ro' AND email_type = 'newsletter_confirmare'") === '1'
    && $unu("SELECT status FROM newsletter_subscribers WHERE email = 'prima.data@exemplu.ro'") === 'active', json_encode($s1));
// 2. Dubla confirmare: rândul „pending” de acum 3 zile (cu lista legată atunci), o a doua cerere azi, apoi clicul: tot nou.
$db->exec("INSERT INTO newsletter_subscribers (email, name, status, pending_at, created_at) VALUES ('asteapta.confirmarea@exemplu.ro', 'Mihai Exemplu',
    'pending', NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 3 DAY)");
$idAsteapta = (int) $db->lastInsertId();
$db->prepare('INSERT INTO newsletter_list_subscribers (list_id, subscriber_id, created_at) VALUES (:l, :s, NOW() - INTERVAL 3 DAY)')
    ->execute(['l' => $listaA, 's' => $idAsteapta]);
$s2 = $cereSiConfirma('asteapta.confirmarea@exemplu.ro', $listaA);
$verifica('„doar abonați noi”: dubla confirmare (rândul „pending” de acum 3 zile, a doua cerere azi, apoi clicul) intră',
    $s2['stare'] === 'trimis' && $s2['id'] === $idAsteapta && $s2['cod'] === 200 && in_array('asteapta.confirmarea@exemplu.ro', $emailuriRulari($aDoarNoi), true),
    json_encode($s2));
// 3. Abonat dinaintea automatizării, dezabonat din linkul newsletterului, revenit din formular: nu intră.
$idRevine = $abonat('revine.dupa.dezabonare@exemplu.ro', 'active', [$listaA], 0, 'Sorin Exemplu');
$db->prepare('UPDATE newsletter_subscribers SET confirmed_at = NOW() - INTERVAL 200 DAY WHERE id = :id')->execute(['id' => $idRevine]);
$tokenDez = basename((string) parse_url(NewsletterService::unsubscribeUrlForSubscriber(['id' => $idRevine, 'email' => 'revine.dupa.dezabonare@exemplu.ro']), PHP_URL_PATH));
$rDez = $cerere('POST', '/newsletter/unsubscribe/' . $tokenDez);
$dezabonat = $unu('SELECT status FROM newsletter_subscribers WHERE id = :id', ['id' => $idRevine]);
$s3 = $cereSiConfirma('revine.dupa.dezabonare@exemplu.ro', $listaB);
$verifica('„doar abonați noi”: dezabonat (linkul din newsletter), apoi reabonat din formular și confirmat: nu intră; fără bifă intră',
    $rDez['cod'] === 200 && $dezabonat === 'unsubscribed' && $s3['cod'] === 200
    && $unu('SELECT status FROM newsletter_subscribers WHERE id = :id', ['id' => $idRevine]) === 'active'
    && !in_array('revine.dupa.dezabonare@exemplu.ro', $emailuriRulari($aDoarNoi), true)
    && in_array('revine.dupa.dezabonare@exemplu.ro', $emailuriRulari($aToti), true), $rDez['cod'] . ' ' . $dezabonat . ' ' . json_encode($s3));
// 3b. Un abonat vechi din import (fără `confirmed_at`), dezabonat: tot nu e nou.
$db->exec("INSERT INTO newsletter_subscribers (email, name, status) VALUES ('import.vechi@exemplu.ro', 'Vlad Exemplu', 'unsubscribed')");
$s3b = $cereSiConfirma('import.vechi@exemplu.ro');
$verifica('„doar abonați noi”: un abonat vechi din import (fără dată de confirmare), dezabonat, revenit: nu intră',
    $s3b['cod'] === 200 && !in_array('import.vechi@exemplu.ro', $emailuriRulari($aDoarNoi), true)
    && in_array('import.vechi@exemplu.ro', $emailuriRulari($aToti), true), json_encode($s3b));
// 4. Un abonat șters din admin (lista „nu trimite”), revenit din formular: confirmarea scoate amprenta, dar fluxul o vede.
NewsletterService::suprima($db, 'sters.din.admin@exemplu.ro');
$s4 = $cereSiConfirma('sters.din.admin@exemplu.ro');
$verifica('„doar abonați noi”: o adresă de pe lista „nu trimite” (abonat șters), reabonată și confirmată: nu intră; amprenta iese de pe listă ca înainte',
    $s4['stare'] === 'trimis' && $s4['cod'] === 200 && !in_array('sters.din.admin@exemplu.ro', $emailuriRulari($aDoarNoi), true)
    && in_array('sters.din.admin@exemplu.ro', $emailuriRulari($aToti), true) && !NewsletterService::esteSuprimat($db, 'sters.din.admin@exemplu.ro'),
    json_encode($s4));
// 5. Abonat activ într-o listă care cere și alta: fără confirmare, fără flux; agățarea chemată totuși pe un abonat activ: nu e nou.
$idAltaLista = $abonat('alta.lista@exemplu.ro', 'active', [$listaA], 0, 'Irina Exemplu');
$s5 = $cereSiConfirma('alta.lista@exemplu.ro', $listaB);
$faraRulari = !in_array('alta.lista@exemplu.ro', array_merge($emailuriRulari($aDoarNoi), $emailuriRulari($aToti)), true);
Declansatoare::laAbonareConfirmata($db, $idAltaLista, 'alta.lista@exemplu.ro', ['status' => 'active', 'confirmed_at' => '2026-01-10 10:00:00', 'suprimat' => false]);
$verifica('„doar abonați noi”: abonat activ în lista A care se abonează și la B: lista B adăugată, nicio confirmare și nicio rulare; chemat ca abonare, tot nu intră',
    $s5['stare'] === 'deja_activ' && Declansatoare::inLista($db, $idAltaLista, $listaB) && $faraRulari
    && !in_array('alta.lista@exemplu.ro', $emailuriRulari($aDoarNoi), true) && in_array('alta.lista@exemplu.ro', $emailuriRulari($aToti), true),
    json_encode($s5));
// 6. Urmele unui abonat al cărui rând nu mai există (șters înainte de lista „nu trimite”): o campanie trimisă, „Emailuri trimise”,
// o rulare ca abonat activ.
$db->exec("INSERT INTO newsletter_campaign_sends (campaign_id, subscriber_id, email, status, attempts, sent_at)
    VALUES (990001, 990001, 'Campanie.Veche@exemplu.ro', 'sent', 1, NOW() - INTERVAL 400 DAY)");
$db->exec("INSERT INTO email_send_history (email_type, source, recipient, subject, status, sent_at)
    VALUES ('newsletter_campaign', 'newsletter_campaign_send', 'istoric.vechi@exemplu.ro', 'Noutăți', 'sent', NOW() - INTERVAL 300 DAY)");
$db->prepare("INSERT INTO automatizari_rulari (automatizare_id, cheie_unica, email, abonat_id, stare, urmatoarea_la, intrata_la, terminata_la)
    VALUES (:a, :c, 'rulare.veche@exemplu.ro', 990002, 'terminata', NOW() - INTERVAL 100 DAY, NOW() - INTERVAL 100 DAY, NOW() - INTERVAL 99 DAY)")
    ->execute(['a' => $aConfirmatLista, 'c' => Rulari::amprenta('rulare.veche@exemplu.ro')]);
$urme = [];
$urmeAsteptate = [];
foreach (['campanie.veche@exemplu.ro' => 'campanie', 'istoric.vechi@exemplu.ro' => 'istoric', 'rulare.veche@exemplu.ro' => 'automatizare'] as $e => $motiv) {
    $urmaInainte = Declansatoare::abonareAnterioara($db, $e, ['status' => 'pending']);
    $s6 = $cereSiConfirma($e);
    $urme[$e] = [$urmaInainte, $s6['cod'], in_array($e, $emailuriRulari($aDoarNoi), true), in_array($e, $emailuriRulari($aToti), true)];
    $urmeAsteptate[$e] = [$motiv, 200, false, true];
}
$verifica('„doar abonați noi”: o campanie primită cândva (și cu altă scriere a adresei), o campanie în „Emailuri trimise”, o rulare ca abonat activ: nu intră',
    $urme === $urmeAsteptate, json_encode($urme));
$verifica('„doar abonați noi”: urmele, în ordine (starea de dinainte, confirmarea veche, lista „nu trimite”); o adresă fără nicio urmă e nouă',
    Declansatoare::abonareAnterioara($db, 'oricine@exemplu.ro', ['status' => 'unsubscribed']) === 'stare'
    && Declansatoare::abonareAnterioara($db, 'oricine@exemplu.ro', ['status' => 'pending', 'confirmed_at' => '2025-05-01 10:00:00']) === 'confirmare'
    && Declansatoare::abonareAnterioara($db, 'oricine@exemplu.ro', ['status' => 'pending', 'suprimat' => true]) === 'nu_trimite'
    && Declansatoare::abonareAnterioara($db, 'oricine@exemplu.ro', ['status' => 'pending', 'confirmed_at' => '', 'suprimat' => false]) === null
    && Declansatoare::abonareAnterioara($db, 'oricine@exemplu.ro', []) === null);
// 7. Bifa oprită = exact ca înainte: aceleași rulări, octet cu octet, ca fluxul salvat înainte de setare; doar bifa le filtrează.
// Fără id-uri și fără ora intrării (ceasul adevărat al serverului; cele două fluxuri intră în aceeași cerere, la cel mult o secundă).
$oreRulare = ['pas_inceput_la' => 1, 'urmatoarea_la' => 1, 'intrata_la' => 1];
$coloaneRulare = static fn (int $a): array => array_map(static fn (array $r): array => array_diff_key($r, ['id' => 1, 'automatizare_id' => 1] + $oreRulare),
    $rulari($a));
$oreApropiate = true;
foreach (array_map(null, $rulari($aToti), $rulari($aVechi)) as [$rT, $rV]) {
    foreach (array_keys($oreRulare) as $coloana) {
        $oreApropiate = $oreApropiate && is_array($rT) && is_array($rV) && abs(strtotime((string) $rT[$coloana]) - strtotime((string) $rV[$coloana])) <= 1;
    }
}
$asteptateToti = ['prima.data@exemplu.ro', 'asteapta.confirmarea@exemplu.ro', 'revine.dupa.dezabonare@exemplu.ro', 'import.vechi@exemplu.ro',
    'sters.din.admin@exemplu.ro', 'alta.lista@exemplu.ro', 'campanie.veche@exemplu.ro', 'istoric.vechi@exemplu.ro', 'rulare.veche@exemplu.ro'];
$verifica('„doar abonați noi” oprită: aceleași rulări (cheia, adresa, abonatul, contextul, pasul, starea) ca fluxul salvat înainte de bifă, pentru toți cei 9; bifată: doar cei 2 noi',
    $coloaneRulare($aToti) === $coloaneRulare($aVechi) && $oreApropiate && $emailuriRulari($aToti) === $asteptateToti
    && $emailuriRulari($aDoarNoi) === ['prima.data@exemplu.ro', 'asteapta.confirmarea@exemplu.ro'],
    json_encode([$emailuriRulari($aToti), $emailuriRulari($aDoarNoi)]));
foreach ([$aDoarNoi, $aToti, $aVechi] as $idOprit) {
    Flux::schimbaStarea($db, $idOprit, 'oprita');
}
Flux::schimbaStarea($db, $aConfirmat, 'activa');

// B2. Comandă plasată (punctul comanda.plasata, chemat de checkout după tranzacție), cu filtrele.
$abonat('comanda.automat@exemplu.ro');
$aPlasataCat = $automatizare('comanda_plasata', ['categorii' => [$categorieA]], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    ['e1' => ['Mulțumim pentru comanda {{numar_comanda}}', 'Totalul: {{total_comanda}}']]);
$aPlasataProdus = $automatizare('comanda_plasata', ['produse' => [$produsB]], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    ['e1' => ['Produsul B', 'Text']]);
$cPlasata = $comanda('comanda.automat@exemplu.ro', 'pending', 150.0, [$produsA]);
Hooks::ruleaza('comanda.plasata', $db, $cPlasata);
$verifica('comandă plasată cu un produs din categoria aleasă: intră (cu numărul și totalul comenzii)', count($rulari($aPlasataCat)) === 1
    && (int) $rulari($aPlasataCat)[0]['comanda_id'] === $cPlasata);
$verifica('comandă plasată fără produsul ales: nu intră', $rulari($aPlasataProdus) === []);
$verifica('checkout-ul cheamă comanda.plasata după tranzacție (SiteController)', preg_match('/\$db->commit\(\);.{0,1400}Hooks::ruleaza\(\'comanda\.plasata\', \$db, \$orderId\)/s',
    (string) file_get_contents($radacina . '/src/Http/Controllers/SiteController.php')) === 1);
$abonat('card.automat@exemplu.ro');
$cCard = $comanda('card.automat@exemplu.ro', 'pending_payment', 80.0, [$produsA]);
Hooks::ruleaza('comanda.plasata', $db, $cCard);
$abonat('anulata.automat@exemplu.ro');
$cAnulata = $comanda('anulata.automat@exemplu.ro', 'pending_payment', 80.0, [$produsA]);
Hooks::ruleaza('comanda.plasata', $db, $cAnulata);
Ceas::fixeaza(date('Y-m-d H:i:s', time() + 60));
$raport = $tura();
$rCard = $db->query('SELECT * FROM automatizari_rulari WHERE comanda_id = ' . $cCard)->fetch(PDO::FETCH_ASSOC);
$verifica('plata cu cardul neconfirmată: fluxul așteaptă (fără email), plata confirmată: pleacă', is_array($rCard) && $rCard['stare'] === 'activa'
    && $rCard['pas_curent'] === 'p1' && $trimise($aPlasataCat) === 1, json_encode($rCard) . ' ' . json_encode($raport));
$db->exec("UPDATE orders SET status = 'pending', payment_status = 'paid' WHERE id = {$cCard}");
$db->exec("UPDATE orders SET status = 'cancelled' WHERE id = {$cAnulata}");
Ceas::avanseaza('+20 minutes');
$tura();
$verifica('după confirmarea plății emailul pleacă; comanda anulată iese din flux („comanda_anulata”), fără email', $trimise($aPlasataCat) === 2
    && $unu('SELECT motiv_iesire FROM automatizari_rulari WHERE comanda_id = :c', ['c' => $cAnulata]) === 'comanda_anulata');
// Anulată mai târziu (după ce fluxul a pornit, într-o așteptare): iese înaintea emailului, nu mulțumește pentru o comandă anulată.
Flux::schimbaStarea($db, $aPlasataCat, 'oprita');
$aPlasataAsteapta = $automatizare('comanda_plasata', [], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'zile']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], ['e1' => ['Cum ți se pare comanda {{numar_comanda}}?', 'Text']]);
$abonat('anulata.tarziu@exemplu.ro');
$cTarziu = $comanda('anulata.tarziu@exemplu.ro', 'pending', 70.0, [$produsA]);
Hooks::ruleaza('comanda.plasata', $db, $cTarziu);
$tura();
$pasInainte = $unu('SELECT pas_curent FROM automatizari_rulari WHERE comanda_id = :c AND automatizare_id = :a', ['c' => $cTarziu, 'a' => $aPlasataAsteapta]);
$db->exec("UPDATE orders SET status = 'cancelled' WHERE id = {$cTarziu}");
Ceas::avanseaza('+2 days');
$tura();
$verifica('comandă plasată, anulată în timpul unei așteptări: iese („comanda_anulata”) înaintea emailului', $pasInainte === 'p1'
    && $unu('SELECT motiv_iesire FROM automatizari_rulari WHERE comanda_id = :c AND automatizare_id = :a', ['c' => $cTarziu, 'a' => $aPlasataAsteapta]) === 'comanda_anulata'
    && $trimise($aPlasataAsteapta) === 0, $pasInainte . ' ' . json_encode($rulari($aPlasataAsteapta)));
Flux::schimbaStarea($db, $aPlasataAsteapta, 'oprita');
// Blocul „Produsele din ultima comandă” (3 dec 2026) într-un email pornit de o comandă: produsele ACELEI comenzi, nu ale celei mai
// noi comenzi a adresei (o comandă plasată după, fără flux); într-o coloană, cardurile cât coloana.
Flux::schimbaStarea($db, $aPlasataCat, 'oprita');
Flux::schimbaStarea($db, $aPlasataProdus, 'oprita');
$cuPozaUc = $db->query("SELECT id, name FROM products WHERE deleted_at IS NULL AND is_active = 1 AND COALESCE(hidden_in_catalog, 0) = 0
    AND image_url IS NOT NULL AND image_url <> '' AND image_url NOT LIKE '%.svg' ORDER BY id LIMIT 3")->fetchAll(PDO::FETCH_KEY_PAIR);
[$ucP1, $ucP2, $ucP3] = array_map('intval', array_keys($cuPozaUc));
$aUltima = $automatizare('comanda_plasata', [], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    ['e1' => ['Ce ai comandat', 'Mulțumim!']], false, 'Ultima comandă');
$emailUltima = (int) (Flux::pasi($db, $aUltima)['p1']['setari']['email_id'] ?? 0);
$blocuriUltima = json_decode($unu('SELECT blocks_json FROM automatizari_emailuri WHERE id = :id', ['id' => $emailUltima]), true);
$blocuriUltima[] = ['type' => 'columns_2', 'columns' => [[['type' => 'text', 'content' => 'Din comanda ta:']],
    [['type' => 'products', 'mod' => 'auto', 'sursa' => 'ultima_comanda', 'numar' => 3, 'pe_rand' => 3, 'title' => 'Comanda ta']]]];
$db->prepare('UPDATE automatizari_emailuri SET blocks_json = :b WHERE id = :id')
    ->execute(['b' => json_encode(NewsletterService::normalizeBlocks($blocuriUltima), JSON_UNESCAPED_UNICODE), 'id' => $emailUltima]);
$abonat('ultima.comanda@exemplu.ro');
$cUltima = $comanda('ultima.comanda@exemplu.ro', 'pending', 60.0, [$ucP1, $ucP2, $ucP1]);
Hooks::ruleaza('comanda.plasata', $db, $cUltima);
$comanda('ultima.comanda@exemplu.ro', 'pending', 30.0, [$ucP3], date('Y-m-d H:i:s', time() + 3600));
$emailuriUltima = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$corpUltima = implode('', array_filter($emailuriUltima, static fn (string $e): bool => str_contains($e, 'Ce ai comandat')));
$numeUc = static fn (int $id): string => htmlspecialchars((string) $cuPozaUc[$id], ENT_QUOTES);
$verifica('„Produsele din ultima comandă” într-un email pornit de o comandă: produsele comenzii rulării (o dată fiecare), nu ale comenzii mai noi '
    . 'a adresei; în coloană, cardurile cât ea (poza de 244 px); fără semne rămase',
    $trimise($aUltima) === 1 && $corpUltima !== '' && substr_count($corpUltima, '>' . $numeUc($ucP1) . '</div>') === 1
    && str_contains($corpUltima, '>' . $numeUc($ucP2) . '</div>') && !str_contains($corpUltima, '>' . $numeUc($ucP3) . '</div>')
    && str_contains($corpUltima, 'width="244"') && !str_contains($corpUltima, 'nl-produse-abonat'),
    json_encode([$trimise($aUltima), $cuPozaUc, strlen($corpUltima)], JSON_UNESCAPED_UNICODE));
// Fără comanda rulării (același email compus pentru adresa ei): cea mai nouă comandă a adresei; o adresă fără comenzi: fără bloc.
$emailUc = ['blocks_json' => json_encode([['type' => 'products', 'mod' => 'auto', 'sursa' => 'ultima_comanda', 'numar' => 3, 'title' => 'Comanda ta']]), 'subiect' => 'x'];
$faraRulare = \App\Support\Automatizari\Trimitere::compune($emailUc, ['id' => 0, 'email' => 'ultima.comanda@exemplu.ro'], [], $setari, false, 'abonat_confirmat');
$cuRulare = \App\Support\Automatizari\Trimitere::compune($emailUc, ['id' => 0, 'email' => 'ultima.comanda@exemplu.ro'], [], $setari, false, 'abonat_confirmat', $cUltima);
$faraComenzi = \App\Support\Automatizari\Trimitere::compune($emailUc, ['id' => 0, 'email' => 'nicio.comanda@exemplu.ro'], [], $setari, false, 'abonat_confirmat');
$verifica('„Produsele din ultima comandă” fără comanda rulării: cea mai nouă comandă a adresei; cu ea, comanda rulării; fără comenzi blocul lipsește',
    str_contains($faraRulare['html'], '>' . $numeUc($ucP3) . '</div>') && !str_contains($faraRulare['html'], '>' . $numeUc($ucP1) . '</div>')
    && str_contains($cuRulare['html'], '>' . $numeUc($ucP1) . '</div>') && !str_contains($cuRulare['html'], '>' . $numeUc($ucP3) . '</div>')
    && !str_contains($faraComenzi['html'], 'Comanda ta') && !str_contains($faraComenzi['html'], 'nl-produse-abonat'));
Flux::schimbaStarea($db, $aUltima, 'oprita');
Flux::schimbaStarea($db, $aPlasataProdus, 'activa');
Flux::schimbaStarea($db, $aPlasataCat, 'activa');

// B3. Comandă finalizată, din Admin → Comenzi (POST /admin/orders/{id}/status), doar prima comandă.
$aFinalizata = $automatizare('comanda_finalizata', ['doar_prima' => true], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    ['e1' => ['Mulțumim pentru prima comandă', 'Text']]);
$abonat('prima.automat@exemplu.ro');
$cPrima = $comanda('prima.automat@exemplu.ro', 'processing', 99.0, [$produsA], date('Y-m-d H:i:s', time() - 86400));
$cADoua = $comanda('prima.automat@exemplu.ro', 'processing', 49.0, [$produsA]);
$r = $cerere('POST', '/admin/login', $jarAdmin, ['email' => 'admin@exemplu.ro', 'password' => $parolaAdmin]);
$verifica('logarea administratorului general', $r['cod'] === 302, (string) $r['cod']);
$paginaComenzi = $cerere('GET', '/admin/orders', $jarAdmin);
$csrfAdmin = $jeton($paginaComenzi['corp']);
$r = $cerere('POST', '/admin/orders/' . $cADoua . '/status', $jarAdmin, ['_csrf' => $csrfAdmin, 'status' => 'completed']);
$verifica('a doua comandă finalizată din admin: nu e prima, nu intră', $r['cod'] === 302 && $rulari($aFinalizata) === [], $r['cod'] . ' ' . $r['location']);
$r = $cerere('POST', '/admin/orders/' . $cPrima . '/status', $jarAdmin, ['_csrf' => $csrfAdmin, 'status' => 'completed']);
$verifica('prima comandă finalizată din admin (POST /admin/orders/{id}/status): intră', count($rulari($aFinalizata)) === 1
    && (int) $rulari($aFinalizata)[0]['comanda_id'] === $cPrima, $r['cod'] . ' ' . json_encode($rulari($aFinalizata)));
$r = $cerere('POST', '/admin/orders/' . $cPrima . '/status', $jarAdmin, ['_csrf' => $csrfAdmin, 'status' => 'completed']);
$verifica('aceeași comandă salvată din nou „Finalizată” (fără schimbare de status): nicio rulare nouă', count($rulari($aFinalizata)) === 1);

// B4. Coș abandonat (cronul) și regula fără emailuri duble.
$aCos = $automatizare('cos_abandonat', ['dupa' => 30, 'unitate' => 'minute'], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    ['e1' => ['Ai uitat ceva în coș', 'Coșul tău te așteaptă.']]);
$abonat('cos.abonat@exemplu.ro');
$db->exec("INSERT INTO cart_abandonments (session_id, email, customer_name, cart_snapshot, last_seen_at, created_at)
    VALUES ('sess-test-auto-1', 'cos.abonat@exemplu.ro', 'Maria Exemplu', 'Ceai demo x 1', NOW() - INTERVAL 2 HOUR, NOW() - INTERVAL 3 HOUR),
           ('sess-test-auto-2', 'cos.neabonat@exemplu.ro', 'Radu Exemplu', 'Ceai demo x 2', NOW() - INTERVAL 2 HOUR, NOW() - INTERVAL 3 HOUR),
           ('sess-test-auto-3', 'cos.vechi@exemplu.ro', 'Dan Exemplu', 'Ceai demo x 1', NOW() - INTERVAL 10 DAY, NOW() - INTERVAL 10 DAY),
           ('sess-test-auto-4', 'cos.proaspat@exemplu.ro', 'Ilie Exemplu', 'Ceai demo x 1', NOW() - INTERVAL 5 MINUTE, NOW() - INTERVAL 5 MINUTE)");
$abonat('cos.vechi@exemplu.ro');
$abonat('cos.proaspat@exemplu.ro');
$verifica('regula: cu o automatizare „Coș abandonat” activă, coșurile abonaților sunt ale ei', Declansatoare::preiaCosurileAbonatilor($db));
Ceas::fixeaza($acumReal());
$raport = $tura();
$rCos = $rulari($aCos);
$verifica('coș abandonat: intră doar coșul abonatului, vechi de 2 ore (nu cel nevăzut de 5 minute, nu cel de acum 10 zile, nu neabonatul)',
    count($rCos) === 1 && $rCos[0]['email'] === 'cos.abonat@exemplu.ro' && $raport['cosuri'] === 1 && $trimise($aCos) === 1, json_encode($raport));
$verifica('coșul luat de automatizare e marcat: emailul clasic nu-l mai ia niciodată', $unu("SELECT abandoned_email_error FROM cart_abandonments WHERE session_id = 'sess-test-auto-1'") === 'automatizare'
    && $unu("SELECT abandoned_email_sent_at IS NOT NULL FROM cart_abandonments WHERE session_id = 'sess-test-auto-1'") === '1');
$setariCos = array_merge($setari, ['email_template_abandoned_cart_active' => '1', 'email_abandoned_after_minutes' => '30']);
$clasic = [];
$emailuriClasic = $emailuriNoi(static function () use ($db, $setariCos, &$clasic): void {
    $clasic = EmailAutomation::sendDueAbandonedCartEmails($db, $setariCos, 100);
});
$destinatariClasic = $db->query("SELECT session_id FROM cart_abandonments WHERE session_id LIKE 'sess-test-auto-%' AND abandoned_email_error IS NULL AND abandoned_email_sent_at IS NOT NULL ORDER BY session_id")->fetchAll(PDO::FETCH_COLUMN);
$verifica('fără emailuri duble: emailul clasic pleacă la neabonat, nu și la coșurile abonaților (nici la cel încă neintrat, de 10 zile)',
    $destinatariClasic === ['sess-test-auto-2'], json_encode($destinatariClasic) . ' ' . json_encode($clasic));
// Coș cumpărat între timp: emailul următor nu mai pleacă. (Prima automatizare de coș se oprește: un coș intră într-una singură.)
Flux::schimbaStarea($db, $aCos, 'oprita');
$aCos2 = $automatizare('cos_abandonat', ['dupa' => 30, 'unitate' => 'minute'], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'ore']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], ['e1' => ['Încă te așteaptă', 'Text']]);
$abonat('cos.cumpara@exemplu.ro');
$db->exec("INSERT INTO cart_abandonments (session_id, email, customer_name, cart_snapshot, last_seen_at, created_at)
    VALUES ('sess-test-auto-5', 'cos.cumpara@exemplu.ro', 'Vlad Exemplu', 'Ceai', NOW() - INTERVAL 2 HOUR, NOW() - INTERVAL 3 HOUR)");
$tura();
$db->exec("UPDATE cart_abandonments SET converted_at = NOW() WHERE session_id = 'sess-test-auto-5'");
Ceas::avanseaza('+2 hours');
$tura();
$rCumpara = $db->query("SELECT * FROM automatizari_rulari WHERE automatizare_id = {$aCos2} AND email = 'cos.cumpara@exemplu.ro'")->fetch(PDO::FETCH_ASSOC);
$verifica('coș cumpărat după intrare: fluxul iese („a_cumparat”) înainte de email', is_array($rCumpara) && $rCumpara['motiv_iesire'] === 'a_cumparat'
    && $unu('SELECT COUNT(*) FROM automatizari_trimiteri WHERE rulare_id = :r', ['r' => (int) $rCumpara['id']]) === '0', json_encode($rCumpara));
// Un coș căruia emailul clasic i-a trimis deja amintirea (de exemplu înainte ca automatizarea să pornească, sau cât a fost
// oprită) nu mai intră: altfel omul primea două emailuri pentru același coș.
$abonat('cos.clasic@exemplu.ro');
$db->exec("INSERT INTO cart_abandonments (session_id, email, customer_name, cart_snapshot, last_seen_at, created_at, abandoned_email_sent_at)
    VALUES ('sess-test-auto-6', 'cos.clasic@exemplu.ro', 'Sorin Exemplu', 'Ceai', NOW() - INTERVAL 2 HOUR, NOW() - INTERVAL 3 HOUR, NOW() - INTERVAL 1 HOUR)");
$tura();
$verifica('coșul care a primit deja emailul clasic nu intră în automatizare (niciun al doilea email pentru același coș)',
    $unu("SELECT COUNT(*) FROM automatizari_rulari WHERE email = 'cos.clasic@exemplu.ro'") === '0');
Flux::schimbaStarea($db, $aCos, 'oprita');
Flux::schimbaStarea($db, $aCos2, 'oprita');
// Cu reintrarea: același coș, văzut din nou (omul revine pe linkul din email, apoi pleacă iar), nu pornește a doua oară fluxul.
$aCosReintrare = $automatizare('cos_abandonat', ['dupa' => 30, 'unitate' => 'minute'], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    ['e1' => ['Coșul tău (reintrare)', 'Text']], true);
$abonat('cos.revine@exemplu.ro');
$db->prepare("INSERT INTO cart_abandonments (session_id, email, customer_name, cart_snapshot, last_seen_at, created_at)
    VALUES ('sess-test-auto-7', 'cos.revine@exemplu.ro', 'Mihai Exemplu', 'Ceai', :v, :c)")
    ->execute(['v' => Ceas::sql(Ceas::acum()->modify('-2 hours')), 'c' => Ceas::sql(Ceas::acum()->modify('-3 hours'))]);
$tura();
$db->prepare("UPDATE cart_abandonments SET last_seen_at = :v WHERE session_id = 'sess-test-auto-7'")->execute(['v' => Ceas::sql(Ceas::acum()->modify('+5 minutes'))]);
Ceas::avanseaza('+2 hours');
$tura();
$rulariRevine = array_values(array_filter($rulari($aCosReintrare), static fn (array $r): bool => $r['email'] === 'cos.revine@exemplu.ro'));
$verifica('cu reintrarea: coșul văzut din nou după primul email nu mai intră a doua oară (o rulare, un email)', count($rulariRevine) === 1
    && $unu("SELECT COUNT(*) FROM automatizari_trimiteri WHERE rulare_id = :r AND stare = 'sent'", ['r' => (int) ($rulariRevine[0]['id'] ?? 0)]) === '1',
    json_encode(array_column($rulariRevine, 'cheie_unica')));
$verifica('cu reintrarea: coșurile luate deja de altă automatizare (marcate) nu intră și aici', $unu(
    "SELECT COUNT(*) FROM automatizari_rulari WHERE automatizare_id = :a AND email IN ('cos.abonat@exemplu.ro', 'cos.cumpara@exemplu.ro')", ['a' => $aCosReintrare]) === '0');
Flux::schimbaStarea($db, $aCosReintrare, 'oprita');
// O întârziere mai lungă de 3 zile (editorul dă până la 168 de ore): coșul intră după ea (fereastra de 3 zile e după prag).
$aCosLung = $automatizare('cos_abandonat', ['dupa' => 96, 'unitate' => 'ore'], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    ['e1' => ['Coșul tău (după 4 zile)', 'Text']]);
$abonat('cos.lung@exemplu.ro');
$db->prepare("INSERT INTO cart_abandonments (session_id, email, customer_name, cart_snapshot, last_seen_at, created_at)
    VALUES ('sess-test-auto-8', 'cos.lung@exemplu.ro', 'Paul Exemplu', 'Ceai', :v, :c)")
    ->execute(['v' => Ceas::sql(Ceas::acum()->modify('-97 hours')), 'c' => Ceas::sql(Ceas::acum()->modify('-98 hours'))]);
$db->prepare("INSERT INTO cart_abandonments (session_id, email, customer_name, cart_snapshot, last_seen_at, created_at)
    VALUES ('sess-test-auto-9', 'cos.lung.vechi@exemplu.ro', 'Petru Exemplu', 'Ceai', :v, :c)")
    ->execute(['v' => Ceas::sql(Ceas::acum()->modify('-8 days')), 'c' => Ceas::sql(Ceas::acum()->modify('-8 days'))]);
$abonat('cos.lung.vechi@exemplu.ro');
$tura();
$verifica('coș abandonat „după 96 de ore”: coșul nevăzut de 97 de ore intră (cel de 8 zile nu: peste prag + 3 zile)',
    array_column($rulari($aCosLung), 'email') === ['cos.lung@exemplu.ro'], json_encode(array_column($rulari($aCosLung), 'email')));
Flux::schimbaStarea($db, $aCosLung, 'oprita');
$verifica('automatizarea de coș oprită: emailul clasic își ia înapoi coșurile abonaților (cele nemarcate)', !Declansatoare::preiaCosurileAbonatilor($db));

// B4b. „Produsele din coș” (3 dec 2026): blocul „Produse” cu sursa `cos` într-un email „Coș abandonat” arată produsele coșului
// rulării (`cos_id` din context): fiecare abonat pe ale lui, în ordinea din coș, o dată fiecare, cu cantitatea; fără produsele
// oprite; un coș fără produse rămase: fără bloc (sau, ales, cele mai vândute); și într-o coloană. Coșul unui vizitator e scris
// prin site (POST /cos/adauga, POST /api/cart/heartbeat), deci cu textul adevărat al coșului.
$cuPozaCos = $db->query("SELECT id, name FROM products WHERE deleted_at IS NULL AND is_active = 1 AND COALESCE(hidden_in_catalog, 0) = 0
    AND image_url IS NOT NULL AND image_url <> '' AND image_url NOT LIKE '%.svg' ORDER BY id DESC LIMIT 4")->fetchAll(PDO::FETCH_KEY_PAIR);
[$cosP1, $cosP2, $cosP3, $cosP4] = array_map('intval', array_keys($cuPozaCos));
$numeCos = static fn (int $id): string => '>' . htmlspecialchars((string) $cuPozaCos[$id], ENT_QUOTES) . '</div>';
$aCosProduse = $automatizare('cos_abandonat', ['dupa' => 30, 'unitate' => 'minute'], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    ['e1' => ['Ai lăsat ceva în coș', 'Coșul tău te așteaptă.']], false, 'Coș cu produse');
$emailCos = (int) (Flux::pasi($db, $aCosProduse)['p1']['setari']['email_id'] ?? 0);
$blocuriCos = json_decode($unu('SELECT blocks_json FROM automatizari_emailuri WHERE id = :id', ['id' => $emailCos]), true);
$blocuriCos[] = ['type' => 'products', 'mod' => 'auto', 'sursa' => 'cos', 'numar' => 3, 'pe_rand' => 3, 'title' => 'Din coșul tău'];
$blocuriCos[] = ['type' => 'columns_2', 'columns' => [[['type' => 'text', 'content' => 'Te așteaptă:']],
    [['type' => 'products', 'mod' => 'auto', 'sursa' => 'cos', 'numar' => 2, 'pe_rand' => 1, 'title' => '']]]];
$db->prepare('UPDATE automatizari_emailuri SET blocks_json = :b WHERE id = :id')
    ->execute(['b' => json_encode(NewsletterService::normalizeBlocks($blocuriCos), JSON_UNESCAPED_UNICODE), 'id' => $emailCos]);
$jarCos = $dosarDev . '/test-automatizari-cos-' . getmypid() . '.txt';
@unlink($jarCos);
$adaugat = [$cerere('POST', '/cos/adauga/' . $cosP1, $jarCos, ['quantity' => '2'])['cod'], $cerere('POST', '/cos/adauga/' . $cosP2, $jarCos, ['quantity' => '1'])['cod'],
    $cerere('POST', '/cos/adauga/' . $cosP3, $jarCos, ['quantity' => '1'])['cod']];
$rBataie = $cerere('POST', '/api/cart/heartbeat', $jarCos, ['email' => 'cos.unu@exemplu.ro', 'customer_name' => 'Ana Exemplu']);
$idCos1 = (int) $unu("SELECT id FROM cart_abandonments WHERE email = 'cos.unu@exemplu.ro' ORDER BY id DESC LIMIT 1");
$verifica('coșul unui vizitator scris prin site (POST /cos/adauga, POST /api/cart/heartbeat): textul coșului, fără id-uri',
    $adaugat === [302, 302, 302] && $idCos1 > 0 && ProduseEmail::liniiCos($unu('SELECT cart_snapshot FROM cart_abandonments WHERE id = :id', ['id' => $idCos1]))
        === [['id' => 0, 'nume' => (string) $cuPozaCos[$cosP1], 'cantitate' => 2], ['id' => 0, 'nume' => (string) $cuPozaCos[$cosP2], 'cantitate' => 1],
            ['id' => 0, 'nume' => (string) $cuPozaCos[$cosP3], 'cantitate' => 1]],
    json_encode([$adaugat, $rBataie['cod'], $idCos1], JSON_UNESCAPED_UNICODE));
$inainteCos = ['v' => Ceas::sql(Ceas::acum()->modify('-2 hours')), 'c' => Ceas::sql(Ceas::acum()->modify('-3 hours'))];
$db->prepare('UPDATE cart_abandonments SET last_seen_at = :v, created_at = :c WHERE id = :id')->execute($inainteCos + ['id' => $idCos1]);
// Al doilea coș: JSON-ul cu id-uri (ca datele demo); al treilea: doar un produs oprit până la trimitere.
$db->prepare("INSERT INTO cart_abandonments (session_id, email, customer_name, cart_snapshot, last_seen_at, created_at)
    VALUES ('sess-test-cos-doi', 'cos.doi@exemplu.ro', 'Dan Exemplu', :s, :v, :c)")->execute($inainteCos + ['s' => json_encode(['items' => [
        ['product_id' => $cosP4, 'name' => 'Alt nume', 'quantity' => 1, 'price' => 10]], 'total' => 10])]);
$idCos2 = (int) $db->lastInsertId();
$db->prepare("INSERT INTO cart_abandonments (session_id, email, customer_name, cart_snapshot, last_seen_at, created_at)
    VALUES ('sess-test-cos-gol', 'cos.gol@exemplu.ro', 'Gelu Exemplu', :s, :v, :c)")
    ->execute($inainteCos + ['s' => $cuPozaCos[$cosP3] . " x1 - 10.00 RON\nUn produs care nu există x2 - 5.00 RON"]);
$idCos3 = (int) $db->lastInsertId();
foreach (['cos.unu@exemplu.ro', 'cos.doi@exemplu.ro', 'cos.gol@exemplu.ro'] as $adresaCos) {
    $abonat($adresaCos);
}
$db->prepare('UPDATE products SET is_active = 0 WHERE id = :id')->execute(['id' => $cosP3]);
$emailuriCos = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$corpCos = static function (string $adresa) use ($emailuriCos): string {
    return implode('', array_filter($emailuriCos, static fn (string $e): bool => str_contains($e, $adresa) && str_contains($e, 'Ai lăsat ceva în coș')));
};
[$corpUnu, $corpDoi, $corpGol] = [$corpCos('cos.unu@exemplu.ro'), $corpCos('cos.doi@exemplu.ro'), $corpCos('cos.gol@exemplu.ro')];
$verifica('„Produsele din coș”: trei coșuri, trei emailuri, cu `cos_id` în contextul fiecărei rulări',
    $trimise($aCosProduse) === 3 && array_map(static fn (array $r): int => (int) (json_decode((string) $r['context_json'], true)['cos_id'] ?? 0), $rulari($aCosProduse))
        === [$idCos1, $idCos2, $idCos3], json_encode([$trimise($aCosProduse), array_column($rulari($aCosProduse), 'context_json')]));
$verifica('„Produsele din coș”: primul abonat vede produsele coșului lui (în ordinea din coș, cu „× 2”), fără produsul oprit și fără ale altui coș;'
    . ' în coloană cardurile cât ea (poza de 244 px)', $corpUnu !== '' && substr_count($corpUnu, $numeCos($cosP1)) === 2
    && substr_count($corpUnu, $numeCos($cosP2)) === 2 && strpos($corpUnu, $numeCos($cosP1)) < strpos($corpUnu, $numeCos($cosP2))
    && !str_contains($corpUnu, $numeCos($cosP3)) && !str_contains($corpUnu, $numeCos($cosP4)) && str_contains($corpUnu, '× 2')
    && str_contains($corpUnu, 'Din coșul tău') && str_contains($corpUnu, 'width="244"') && !str_contains($corpUnu, 'nl-produse-abonat'),
    json_encode([strlen($corpUnu), $cuPozaCos], JSON_UNESCAPED_UNICODE));
$verifica('„Produsele din coș”: al doilea abonat (coșul scris ca JSON) vede doar produsul coșului lui, fără cantitate la o bucată',
    $corpDoi !== '' && substr_count($corpDoi, $numeCos($cosP4)) === 2 && !str_contains($corpDoi, $numeCos($cosP1))
    && !str_contains($corpDoi, $numeCos($cosP2)) && !str_contains($corpDoi, '× '));
$verifica('„Produsele din coș”: coșul fără produse rămase (doar unul oprit și un nume necunoscut): emailul pleacă fără bloc (nici titlul)',
    $corpGol !== '' && !str_contains($corpGol, 'Din coșul tău') && !str_contains($corpGol, 'class="nl-prod"') && str_contains($corpGol, 'Coșul tău te așteaptă'));
// Același email compus direct: „Dacă coșul e gol” = cele mai vândute; fără coș (alt flux, o campanie) la fel ca un coș gol; testul
// și previzualizarea (fără coș, fără adresă de client): exemplul.
$emailCosVandute = ['blocks_json' => json_encode([['type' => 'products', 'mod' => 'auto', 'sursa' => 'cos', 'numar' => 3, 'fara_comanda' => 'vandute',
    'title' => 'Din coșul tău']]), 'subiect' => 'x'];
$emailCosAscunde = ['blocks_json' => json_encode([['type' => 'products', 'mod' => 'auto', 'sursa' => 'cos', 'numar' => 3, 'title' => 'Din coșul tău']]), 'subiect' => 'x'];
$abonatCos = ['id' => 0, 'email' => 'cos.gol@exemplu.ro'];
$golVandute = Trimitere::compune($emailCosVandute, $abonatCos, ['cos_id' => $idCos3], $setari, false, 'cos_abandonat');
$necunoscut = Trimitere::compune($emailCosAscunde, $abonatCos, ['cos_id' => 999999999], $setari, false, 'cos_abandonat');
$altFlux = Trimitere::compune($emailCosAscunde, ['id' => 0, 'email' => 'cos.unu@exemplu.ro'], [], $setari, false, 'abonat_confirmat');
$campanie = NewsletterService::produseAbonat(NewsletterService::renderHtmlFromBlocks(json_decode($emailCosAscunde['blocks_json'], true), 'x', true, true),
    'cos.unu@exemplu.ro');
$testCos = Trimitere::compune($emailCosAscunde, ['id' => 0, 'email' => 'test.admin@exemplu.ro'], Servicii::exemple(), $setari, true, 'cos_abandonat');
$verifica('„Dacă coșul e gol” = cele mai vândute: coșul fără produse rămase primește cardurile; un coș necunoscut, un alt flux și o campanie: fără bloc',
    str_contains($golVandute['html'], 'class="nl-prod"') && !str_contains($golVandute['html'], $numeCos($cosP3))
    && !str_contains($necunoscut['html'], 'Din coșul tău') && !str_contains($altFlux['html'], 'Din coșul tău')
    && !str_contains($campanie, 'Din coșul tău') && !str_contains($campanie, 'nl-produse-abonat'));
$exempluCos = ProduseEmail::rezolva($db, ['mod' => 'auto', 'sursa' => 'cos', 'numar' => 3]);
$rutaCos = json_decode($cerere('GET', '/admin/emails/builder/produse?mod=auto&sursa=cos&numar=3', $jarAdmin)['corp'], true);
$verifica('exemplul (pânza builderului, previzualizarea, testul): cel mai nou coș abandonat cu produse, cu cantitatea; ruta builderului îl dă la fel',
    $exempluCos !== [] && str_contains($testCos['html'], 'Din coșul tău') && str_contains($testCos['html'], 'class="nl-prod"')
    && array_column($rutaCos['items'] ?? [], 'id') === array_column($exempluCos, 'id')
    && array_column($rutaCos['items'] ?? [], 'cantitate') === array_column($exempluCos, 'cantitate'),
    json_encode([array_column($exempluCos, 'id'), array_column($rutaCos['items'] ?? [], 'id')]));
$db->prepare('UPDATE products SET is_active = 1 WHERE id = :id')->execute(['id' => $cosP3]);
// Sursa se oferă doar în builderul unui email „Coș abandonat” (nu în al altui flux, nu într-un șablon de newsletter).
$builderCos = $cerere('GET', '/admin/emails/builder?type=automatizare&id=' . $emailCos, $jarAdmin)['corp'];
$builderAltFlux = $cerere('GET', '/admin/emails/builder?type=automatizare&id=' . $emailUltima, $jarAdmin)['corp'];
$builderSablon = $cerere('GET', '/admin/emails/builder?type=template', $jarAdmin)['corp'];
$verifica('„Produsele din coș” se oferă doar în builderul unui email „Coș abandonat” (nu la „Comandă plasată”, nu într-un șablon de newsletter)',
    str_contains($builderCos, '"produseCos":true') && str_contains($builderCos, 'ultima comanda client cos abandonat')
    && str_contains($builderAltFlux, '"produseCos":false') && !str_contains($builderAltFlux, 'cos abandonat')
    && str_contains($builderSablon, '"produseCos":false'), json_encode([strlen($builderCos), strlen($builderAltFlux), strlen($builderSablon)]));
@unlink($jarCos);
Flux::schimbaStarea($db, $aCosProduse, 'oprita');

// B5. Client inactiv de X zile.
$aInactiv = $automatizare('client_inactiv', ['zile' => 90], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]], ['e1' => ['Ne e dor de tine', 'Text']]);
Ceas::fixeaza($acumReal());
$abonat('inactiv.automat@exemplu.ro');
$abonat('foarte.vechi@exemplu.ro');
$abonat('activ.recent@exemplu.ro');
$comanda('inactiv.automat@exemplu.ro', 'completed', 60.0, [$produsA], date('Y-m-d H:i:s', time() - 95 * 86400));
$comanda('foarte.vechi@exemplu.ro', 'completed', 60.0, [$produsA], date('Y-m-d H:i:s', time() - 200 * 86400));
$comanda('activ.recent@exemplu.ro', 'completed', 60.0, [$produsA], date('Y-m-d H:i:s', time() - 10 * 86400));
$comanda('inactiv.neabonat@exemplu.ro', 'completed', 60.0, [$produsA], date('Y-m-d H:i:s', time() - 95 * 86400));
Settings::save($db, ['automatizari_scanare_inactivi' => '']);
$n = Declansatoare::scaneazaInactivi($db);
$emailuriInactivi = array_column($rulari($aInactiv), 'email');
$verifica('client inactiv de 90 de zile: intră cel cu ultima comandă acum 95 de zile; nu cel de acum 200 (în afara ferestrei de 30), nu cel recent, nu neabonatul',
    $n === 1 && $emailuriInactivi === ['inactiv.automat@exemplu.ro'], json_encode($emailuriInactivi));
$verifica('scanarea clienților inactivi rulează cel mult o dată pe oră', Declansatoare::scaneazaInactivi($db) === 0);
// „Permite reintrarea” bifat pe o automatizare care a rulat deja: cine a intrat pentru aceeași ultimă comandă nu intră iar
// (altfel al doilea „Ne e dor de tine”, poate cu încă un cod, pentru același răstimp fără comenzi).
$db->prepare('UPDATE automatizari SET permite_reintrarea = 1 WHERE id = :a')->execute(['a' => $aInactiv]);
Settings::save($db, ['automatizari_scanare_inactivi' => '']);
$n = Declansatoare::scaneazaInactivi($db);
$verifica('reintrarea bifată după prima scanare: același client, aceeași ultimă comandă → nicio rulare nouă', $n === 0 && count($rulari($aInactiv)) === 1,
    $n . ' ' . json_encode(array_column($rulari($aInactiv), 'email')));
$db->prepare('UPDATE automatizari SET permite_reintrarea = 0 WHERE id = :a')->execute(['a' => $aInactiv]);

// B6. Cont nou de client, prin înregistrarea adevărată (POST /register).
$aCont = $automatizare('cont_creat', [], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]], ['e1' => ['Contul tău e gata', 'Text']]);
$abonat('cont.nou.automat@exemplu.ro');
// Limita înregistrărilor de pe aceeași adresă IP (alte teste au încercat de pe 127.0.0.1): jurnalul se golește, apoi se pune la loc.
$db->exec('DELETE FROM register_submit_logs');
$pagina = $cerere('GET', '/register', $jarClient);
preg_match('/name="register_form_token" value="([^"]+)"/', $pagina['corp'], $tok);
preg_match('/name="register_form_rendered_at" value="(\d+)"/', $pagina['corp'], $randat);
sleep(3);
$r = $cerere('POST', '/register', $jarClient, ['first_name' => 'Elena', 'last_name' => 'Exemplu', 'email' => 'cont.nou.automat@exemplu.ro',
    'password' => 'Parola-Test-Automat-1', 'password_confirm' => 'Parola-Test-Automat-1', 'register_form_token' => $tok[1] ?? '',
    'register_form_rendered_at' => $randat[1] ?? '', 'register_hp_website' => '']);
$rCont = $rulari($aCont);
$verifica('cont nou (POST /register) cu adresa unui abonat: intră, cu id-ul contului și prenumele; înregistrarea notează și ziua logării', $r['cod'] === 302 && count($rCont) === 1
    && $unu('SELECT last_login_at FROM users WHERE email = :e', ['e' => 'cont.nou.automat@exemplu.ro']) !== ''
    && (int) $rCont[0]['utilizator_id'] > 0 && (json_decode((string) $rCont[0]['context_json'], true)['prenume'] ?? '')
        === $unu('SELECT first_name FROM users WHERE id = :id', ['id' => (int) $rCont[0]['utilizator_id']]), $r['cod'] . ' ' . json_encode($rCont));
Hooks::ruleaza('cont.creat', $db, 999999, 'neabonat.cont@exemplu.ro');
$verifica('cont nou al cuiva care nu e abonat: nu intră', count($rulari($aCont)) === 1);

// B7. Primește o etichetă (pusă de pasul altei automatizări).
$etichetaVip = NewsletterEtichete::idDupaNume($db, 'Client fidel (test)');
$aEticheta = $automatizare('eticheta_primita', ['eticheta_id' => $etichetaVip], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    ['e1' => ['Ai primit statutul de client fidel', 'Text']]);
$aPuneEticheta = $automatizare('abonat_confirmat', ['lista_id' => $listaB], [['cheie' => 'p1', 'tip' => 'eticheta_adauga', 'setari' => ['eticheta_id' => $etichetaVip]]]);
$idEt = $abonat('eticheta.automat@exemplu.ro', 'active', [$listaB]);
Flux::schimbaStarea($db, $aConfirmatLista, 'oprita');
Declansatoare::laAbonareConfirmata($db, $idEt, 'eticheta.automat@exemplu.ro');
$tura();
$tura(); // rularea făcută de etichetă în timpul trecerii e luată la trecerea următoare
$verifica('pasul „Adaugă etichetă” pune eticheta, iar „Primește o etichetă” pornește cealaltă automatizare', NewsletterEtichete::are($db, $idEt, $etichetaVip)
    && count($rulari($aEticheta)) === 1 && $trimise($aEticheta) === 1, json_encode($rulari($aEticheta)));
$verifica('o etichetă pusă din nou (o avea deja) nu mai pornește nimic', !NewsletterEtichete::adauga($db, $idEt, $etichetaVip) && count($rulari($aEticheta)) === 1);

// ── C. Pașii ────────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== C. Pașii');
// C1. Așteaptă + trimite email + coduri + subsol + urmărire.
Ceas::fixeaza('2026-12-07 10:00:00');
$aFlux = $automatizare('abonat_confirmat', ['lista_id' => $listaA], [
    ['cheie' => 'p1', 'tip' => 'cod_reducere', 'setari' => ['tip' => 'percent', 'valoare' => 15, 'zile' => 10, 'prefix' => 'TEST']],
    ['cheie' => 'p2', 'tip' => 'asteapta', 'setari' => ['cat' => 3, 'unitate' => 'zile']],
    ['cheie' => 'p3', 'tip' => 'email', 'setari' => ['email' => 'e1']],
    ['cheie' => 'p4', 'tip' => 'asteapta', 'setari' => ['cat' => 2, 'unitate' => 'zile']],
    ['cheie' => 'p5', 'tip' => 'daca', 'setari' => ['conditie' => 'a_dat_clic', 'email_pas' => 'p3'],
        'da' => [['cheie' => 'p6', 'tip' => 'eticheta_adauga', 'setari' => ['eticheta_id' => $etichetaVip]], ['cheie' => 'p6b', 'tip' => 'lista_muta', 'setari' => ['lista_id' => $listaB, 'din_lista_id' => 0]]],
        'nu' => [['cheie' => 'p7', 'tip' => 'daca', 'setari' => ['conditie' => 'a_deschis', 'email_pas' => ''],
            'da' => [['cheie' => 'p8', 'tip' => 'lista_adauga', 'setari' => ['lista_id' => $listaB]]],
            'nu' => [['cheie' => 'p9', 'tip' => 'anunta', 'setari' => ['destinatari' => 'echipa@exemplu.ro', 'subiect' => 'Nu a deschis: {{email}}']]]]]],
], ['e1' => ['Salut, {{prenume}}: codul tău {{cod_reducere}}', "Codul {{cod_reducere}} îți dă {{cod_reducere_valoare}} până la {{cod_reducere_expira}}.\nLink: https://www.exemplu.ro/oferta?a=1&b=2"]],
    false, 'Flux complet de test');
$idDeschide = $abonat('deschide.automat@exemplu.ro', 'active', [$listaA], 0, 'Ana Exemplu');
$idClic = $abonat('clic.automat@exemplu.ro', 'active', [$listaA], 0, 'Bogdan Exemplu');
$idNimic = $abonat('nimic.automat@exemplu.ro', 'active', [$listaA], 0, 'Cristi Exemplu');
$idFaraUrm = $abonat('fara.urmarire@exemplu.ro', 'active', [$listaA], 1, 'Dana Exemplu');
foreach ([[$idDeschide, 'deschide.automat@exemplu.ro'], [$idClic, 'clic.automat@exemplu.ro'], [$idNimic, 'nimic.automat@exemplu.ro'],
    [$idFaraUrm, 'fara.urmarire@exemplu.ro']] as [$id, $e]) {
    Declansatoare::laAbonareConfirmata($db, $id, $e);
}
$tura();
$rFlux = $rulari($aFlux);
$verifica('intrarea: cei patru abonați trec de codul de reducere și așteaptă 3 zile', count($rFlux) === 4
    && array_unique(array_column($rFlux, 'pas_curent')) === ['p2'] && $trimise($aFlux) === 0, json_encode(array_column($rFlux, 'pas_curent')));
$cupoane = $db->query("SELECT * FROM coupons WHERE import_batch = 'automatizare-{$aFlux}' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$verifica('codul de reducere: patru cupoane unice, de o folosire, 15%, valabile 10 zile, cu începutul „TEST-”', count($cupoane) === 4
    && count(array_unique(array_column($cupoane, 'code'))) === 4 && array_unique(array_map('strval', array_column($cupoane, 'is_unique'))) === ['1']
    && array_unique(array_map('strval', array_column($cupoane, 'max_uses_total'))) === ['1'] && array_unique(array_column($cupoane, 'type')) === ['percent']
    && (float) $cupoane[0]['value'] === 15.0 && str_starts_with((string) $cupoane[0]['code'], 'TEST-')
    && str_starts_with((string) $cupoane[0]['ends_at'], '2026-12-17'), json_encode($cupoane));
$rulareDeschide = Rulari::citeste($db, (int) $db->query("SELECT id FROM automatizari_rulari WHERE automatizare_id = {$aFlux} AND email = 'deschide.automat@exemplu.ro'")->fetchColumn());
$a = Flux::citeste($db, $aFlux);
$din = CoduriReducere::genereaza($db, $a, $rulareDeschide, 'p1', ['tip' => 'percent', 'valoare' => 15, 'zile' => 10, 'prefix' => 'TEST']);
$verifica('codul de reducere e idempotent: aceeași rulare și același pas dau același cod, fără un al doilea cupon',
    $din['cod'] === $rulareDeschide['context']['cod_reducere']['cod'] && (int) $unu("SELECT COUNT(*) FROM coupons WHERE import_batch = 'automatizare-{$aFlux}'") === 4);
Ceas::fixeaza('2026-12-09 10:00:00');
$tura();
$verifica('după 2 zile (din 3): încă așteaptă, nimic trimis', $trimise($aFlux) === 0 && array_unique(array_column($rulari($aFlux), 'pas_curent')) === ['p2']);
Ceas::fixeaza('2026-12-10 10:00:30');
$mesaje = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$verifica('după 3 zile: patru emailuri trimise, rulările așteaptă la pasul următor (2 zile)', $trimise($aFlux) === 4 && count($mesaje) === 4
    && array_unique(array_column($rulari($aFlux), 'pas_curent')) === ['p4'], count($mesaje) . ' ' . json_encode(array_column($rulari($aFlux), 'pas_curent')));
$mesajAna = '';
$mesajDana = '';
foreach ($mesaje as $m) {
    if (str_contains($m, 'To: deschide.automat@exemplu.ro')) {
        $mesajAna = $m;
    }
    if (str_contains($m, 'To: fara.urmarire@exemplu.ro')) {
        $mesajDana = $m;
    }
}
$codAna = (string) $rulareDeschide['context']['cod_reducere']['cod'];
$verifica('emailul: prenumele și codul în subiect, valoarea și data codului în text, niciun cod {{…}} rămas',
    str_contains($mesajAna, 'Ana') && str_contains($mesajAna, $codAna) && str_contains($mesajAna, '15%') && str_contains($mesajAna, '17.12.2026')
    && !str_contains($mesajAna, '{{'), mb_substr($mesajAna, 0, 600));
$verifica('emailul: subsolul de dezabonare cu linkul semnat al abonatului și antetele List-Unsubscribe (cu un clic)',
    preg_match('#/newsletter/unsubscribe/[A-Za-z0-9_.%-]+#', $mesajAna) === 1 && str_contains($mesajAna, 'List-Unsubscribe-Post: List-Unsubscribe=One-Click')
    && str_contains($mesajAna, 'Dezabonează-mă'));
$verifica('emailul: pixelul de deschidere și linkurile de clic semnate (/automatizari/d/, /automatizari/c/)', str_contains($mesajAna, '/automatizari/d/')
    && str_contains($mesajAna, '/automatizari/c/'));
$verifica('abonatul care a refuzat urmărirea: fără pixel și fără linkuri rescrise (dezabonarea rămâne)', $mesajDana !== ''
    && !str_contains($mesajDana, '/automatizari/d/') && !str_contains($mesajDana, '/automatizari/c/') && str_contains($mesajDana, '/newsletter/unsubscribe/'));
$verifica('istoricul „Emailuri trimise”: tipul newsletter_automatizare, trimis', (int) $unu("SELECT COUNT(*) FROM email_send_history WHERE email_type = 'newsletter_automatizare' AND status = 'sent'") >= 4);

// C2. Deschiderea și clicul, prin pixelul și linkul adevărate (HTTP), apoi ramurile.
$trimitere = static fn (string $email) => (int) $db->query("SELECT t.id FROM automatizari_trimiteri t JOIN automatizari_rulari r ON r.id = t.rulare_id
    WHERE t.automatizare_id = {$aFlux} AND r.email = " . $db->quote($email))->fetchColumn();
$tDeschide = $trimitere('deschide.automat@exemplu.ro');
$tClic = $trimitere('clic.automat@exemplu.ro');
$pixel = $cerere('GET', '/automatizari/d/' . $tDeschide . '/' . NewsletterService::semneaza('automatizare|d|' . $tDeschide));
$verifica('pixelul semnat: un GIF, fără cache, deschiderea numărată', $pixel['cod'] === 200 && str_starts_with((string) ($pixel['antete']['content-type'] ?? ''), 'image/gif')
    && $unu('SELECT deschideri FROM automatizari_trimiteri WHERE id = :id', ['id' => $tDeschide]) === '1');
$pixelRau = $cerere('GET', '/automatizari/d/' . $tClic . '/semnatura-gresita');
$verifica('pixelul cu semnătură greșită: tot un GIF, dar nimic numărat', $pixelRau['cod'] === 200 && $unu('SELECT deschideri FROM automatizari_trimiteri WHERE id = :id', ['id' => $tClic]) === '0');
$dest = 'https://www.exemplu.ro/oferta?a=1&b=2';
$clic = $cerere('GET', '/automatizari/c/' . $tClic . '/' . NewsletterService::semneaza('automatizare|c|' . $tClic . '|' . $dest) . '?u=' . rawurlencode($dest));
$verifica('clicul semnat: 302 spre adresa din email (cu & corect), clicul numărat, niciun cookie de urmărire (doar sesiunea, ca la newsletter)',
    $clic['cod'] === 302 && $clic['location'] === $dest && $unu('SELECT clicuri FROM automatizari_trimiteri WHERE id = :id', ['id' => $tClic]) === '1'
    && preg_match('/^(PHPSESSID|' . preg_quote(session_name(), '/') . ')=/', (string) ($clic['antete']['set-cookie'] ?? 'PHPSESSID=')) === 1
    && !str_contains((string) ($clic['antete']['set-cookie'] ?? ''), 'nl_cid'), $clic['cod'] . ' ' . $clic['location'] . ' ' . ($clic['antete']['set-cookie'] ?? ''));
$rau = $cerere('GET', '/automatizari/c/' . $tClic . '/' . NewsletterService::semneaza('automatizare|c|' . $tClic . '|' . $dest) . '?u=' . rawurlencode('https://phishing.exemplu.net/'));
$verifica('clicul spre altă adresă decât cea semnată: pagina 404, nicio trambulină', $rau['cod'] === 404 && $rau['location'] === '', $rau['cod'] . ' ' . $rau['location']);
$clicAltaTrimitere = $cerere('GET', '/automatizari/c/' . $tDeschide . '/' . NewsletterService::semneaza('automatizare|c|' . $tClic . '|' . $dest) . '?u=' . rawurlencode($dest));
$verifica('semnătura unei trimiteri nu merge pentru alta', $clicAltaTrimitere['cod'] === 404);
// Refuzul urmăririi după ce emailul a plecat (cu pixel și linkuri): de atunci nu se mai numără nimic, dar linkul merge.
$db->prepare('UPDATE newsletter_subscribers SET fara_urmarire = 1 WHERE id = :id')->execute(['id' => $idDeschide]);
$deschideriInainte = $unu('SELECT deschideri FROM automatizari_trimiteri WHERE id = :id', ['id' => $tDeschide]);
$cerere('GET', '/automatizari/d/' . $tDeschide . '/' . NewsletterService::semneaza('automatizare|d|' . $tDeschide));
$clicRefuz = $cerere('GET', '/automatizari/c/' . $tDeschide . '/' . NewsletterService::semneaza('automatizare|c|' . $tDeschide . '|' . $dest) . '?u=' . rawurlencode($dest));
$verifica('abonatul care a refuzat urmărirea după trimitere: pixelul și clicul nu se mai numără, linkul duce tot unde trebuie',
    $unu('SELECT deschideri FROM automatizari_trimiteri WHERE id = :id', ['id' => $tDeschide]) === $deschideriInainte
    && $unu('SELECT clicuri FROM automatizari_trimiteri WHERE id = :id', ['id' => $tDeschide]) === '0'
    && $clicRefuz['cod'] === 302 && $clicRefuz['location'] === $dest, $deschideriInainte . ' ' . $clicRefuz['cod']);
$db->prepare('UPDATE newsletter_subscribers SET fara_urmarire = 0 WHERE id = :id')->execute(['id' => $idDeschide]);
$mesajeAnunt = [];
Ceas::fixeaza('2026-12-12 10:01:00');
$mesajeAnunt = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$stari = [];
foreach ($rulari($aFlux) as $rr) {
    $stari[$rr['email']] = $rr['stare'] . ':' . (string) $rr['motiv_iesire'];
}
$verifica('ramurile: toți patru au terminat fluxul', array_unique(array_values($stari)) === ['terminata:terminat'], json_encode($stari));
$verifica('„A apăsat un link” → Da: eticheta pusă și mutat în lista B (scos din A, lista implicită rămâne)', NewsletterEtichete::are($db, $idClic, $etichetaVip)
    && Declansatoare::inLista($db, $idClic, $listaB) && !Declansatoare::inLista($db, $idClic, $listaA) && Declansatoare::inLista($db, $idClic, $listaImplicita));
$verifica('„A apăsat” → Nu, „A deschis” → Da: adăugat în lista B (rămâne și în A), fără etichetă', !NewsletterEtichete::are($db, $idDeschide, $etichetaVip)
    && Declansatoare::inLista($db, $idDeschide, $listaB) && Declansatoare::inLista($db, $idDeschide, $listaA));
$anunturi = array_values(array_filter($mesajeAnunt, static fn (string $m): bool => str_contains($m, 'To: echipa@exemplu.ro')));
$verifica('fără deschidere și fără clic → „Anunță-mă”: câte un email la echipa@exemplu.ro pentru cei doi (cel fără urmărire e mereu „Nu”)', count($anunturi) === 2
    && !Declansatoare::inLista($db, $idNimic, $listaB) && !Declansatoare::inLista($db, $idFaraUrm, $listaB), count($anunturi) . ' din ' . count($mesajeAnunt));
$numere = Flux::numerePasi($db, $aFlux);
$verifica('numărătorile pe pas: p3 intrate 4 / în procesare 0 / ieșite 4, trimise 4, deschise 2 (clicul e și deschidere), clicuri 1; p6 intrate 1',
    ($numere['p3']['intrate'] ?? 0) === 4 && ($numere['p3']['in_procesare'] ?? 9) === 0 && ($numere['p3']['iesite'] ?? 0) === 4 && ($numere['p3']['trimise'] ?? 0) === 4
    && ($numere['p3']['deschise'] ?? 0) === 2 && ($numere['p3']['clicuri'] ?? 0) === 1 && ($numere['p6']['intrate'] ?? 0) === 1, json_encode($numere));
$verifica('numărătorile automatizării: intrate 4, în procesare 0, ieșite 4', Flux::numere($db, $aFlux) === ['intrate' => 4, 'in_procesare' => 0, 'iesite' => 4]);

// „Anunță-mă” cu un cod venit de la vizitator în subiect (prenumele din coș): niciun HTML străin în emailul adminului.
$anuntRau = $emailuriNoi(static function () use ($db, $setari): void {
    \App\Support\Automatizari\Trimitere::anuntaAdmin($db, ['id' => 1, 'nume' => 'Test anunț'], ['email' => 'vizitator@exemplu.ro',
        'context' => ['prenume' => '</title><a href="https://rau.exemplu.ro/">Apasă</a>']], ['destinatari' => 'echipa@exemplu.ro', 'subiect' => 'Coș: {{prenume}}'], $setari);
});
$corpAnuntRau = (string) (preg_split('/\r?\n\r?\n/', $anuntRau[0] ?? '', 2)[1] ?? '');
$verifica('„Anunță-mă”: prenumele vizitatorului din subiect nu ajunge ca HTML în emailul adminului (titlul scăpat; antetul Subject e text)',
    count($anuntRau) === 1 && !str_contains($corpAnuntRau, '<a href="https://rau.exemplu.ro/') && str_contains($corpAnuntRau, '&lt;/title&gt;'),
    mb_substr($corpAnuntRau, 0, 1500));
// C3. Celelalte condiții, pe rulări construite.
$rulareTest = ['id' => 0, 'email' => 'comanda.automat@exemplu.ro', 'comanda_id' => $cPlasata, 'intrata_la' => '2000-01-01 00:00:00', 'context' => []];
$verifica('„Valoarea comenzii cel puțin”: 150 ≥ 150 da, ≥ 150,01 nu, fără comandă nu', Conditii::adevarata($db, $rulareTest, ['conditie' => 'total_minim', 'valoare' => 150])
    && !Conditii::adevarata($db, $rulareTest, ['conditie' => 'total_minim', 'valoare' => 150.01])
    && !Conditii::adevarata($db, ['comanda_id' => 0] + $rulareTest, ['conditie' => 'total_minim', 'valoare' => 1]));
$cPlusUna = $comanda('comanda.automat@exemplu.ro', 'pending', 30.0, [$produsB], '2026-12-08 12:00:00');
$verifica('„A cumpărat”: produsul B (din altă comandă decât cea a fluxului) da, categoria A doar din comanda fluxului → nu, oricare da',
    Conditii::adevarata($db, $rulareTest, ['conditie' => 'a_cumparat', 'produse' => [$produsB], 'de_la_intrare' => false])
    && !Conditii::adevarata($db, $rulareTest, ['conditie' => 'a_cumparat', 'categorii' => [$categorieA], 'produse' => [], 'de_la_intrare' => false])
    && Conditii::adevarata($db, $rulareTest, ['conditie' => 'a_cumparat', 'de_la_intrare' => false]));
$verifica('„A cumpărat” doar de la intrare: o comandă de dinaintea intrării nu contează', !Conditii::adevarata($db, ['intrata_la' => '2026-12-09 00:00:00'] + $rulareTest,
    ['conditie' => 'a_cumparat', 'de_la_intrare' => true]));
$db->exec("UPDATE orders SET status = 'cancelled' WHERE id = {$cPlusUna}");
$verifica('„A cumpărat”: o comandă anulată nu contează', !Conditii::adevarata($db, $rulareTest, ['conditie' => 'a_cumparat', 'produse' => [$produsB], 'de_la_intrare' => false]));
$rulareAna = ['email' => 'clic.automat@exemplu.ro'] + $rulareTest;
$verifica('„Are eticheta” și „E în lista”', Conditii::adevarata($db, $rulareAna, ['conditie' => 'are_eticheta', 'eticheta_id' => $etichetaVip])
    && !Conditii::adevarata($db, ['email' => 'nimic.automat@exemplu.ro'] + $rulareTest, ['conditie' => 'are_eticheta', 'eticheta_id' => $etichetaVip])
    && Conditii::adevarata($db, $rulareAna, ['conditie' => 'in_lista', 'lista_id' => $listaB]) && !Conditii::adevarata($db, $rulareAna, ['conditie' => 'in_lista', 'lista_id' => $listaA]));
$idScoate = $automatizare('eticheta_primita', ['eticheta_id' => $etichetaVip], [['cheie' => 'p1', 'tip' => 'eticheta_scoate', 'setari' => ['eticheta_id' => $etichetaVip]]]);
NewsletterEtichete::scoate($db, $idNimic, $etichetaVip);
NewsletterEtichete::adauga($db, $idNimic, $etichetaVip, Ceas::sql());
$tura();
$verifica('„Scoate eticheta”: eticheta pusă, apoi scoasă de flux', !NewsletterEtichete::are($db, $idNimic, $etichetaVip) && count($rulari($idScoate)) === 1);
Flux::schimbaStarea($db, $idScoate, 'oprita');
Flux::schimbaStarea($db, $aEticheta, 'oprita');

// C4. „A folosit codul de reducere” (3 dec 2026, cerut de proprietar): codul unic al rulării are `used_at` (pus de checkout).
$rulareCod = Rulari::citeste($db, (int) $rulareDeschide['id']);
$fluxCodA = Flux::citeste($db, $aFlux);
$verifica('„A folosit codul”: codul rulării nefolosit → „Nu”', !Conditii::adevarata($db, $rulareCod, ['conditie' => 'a_folosit_codul'], $fluxCodA));
$db->prepare('UPDATE coupons SET used_at = :u WHERE code = :c')->execute(['u' => '2026-12-11 18:00:00', 'c' => $codAna]);
$verifica('„A folosit codul”: după folosire (used_at) → „Da”; fără cod în context, alt cod sau într-un flux de serviciu → „Nu”',
    Conditii::adevarata($db, $rulareCod, ['conditie' => 'a_folosit_codul'], $fluxCodA)
    && !Conditii::adevarata($db, ['context' => []] + $rulareCod, ['conditie' => 'a_folosit_codul'], $fluxCodA)
    && !Conditii::adevarata($db, ['context' => ['cod_reducere' => ['cod' => 'NU-EXISTA-77']]] + $rulareCod, ['conditie' => 'a_folosit_codul'], $fluxCodA)
    && !Conditii::adevarata($db, $rulareCod, ['conditie' => 'a_folosit_codul'], ['declansator' => 'cotizatie_platita'] + $fluxCodA));
$db->prepare('UPDATE coupons SET used_at = NULL WHERE code = :c')->execute(['c' => $codAna]);
$verifica('„A folosit codul”: oferită doar în fluxurile de marketing (cu pluginul cupoane), ca pasul codului',
    (Catalog::conditiiDisponibile()['a_folosit_codul'] ?? '') === 'A folosit codul de reducere'
    && isset(Catalog::conditiiDisponibile('abonat_confirmat')['a_folosit_codul']) && !isset(Catalog::conditiiDisponibile('cotizatie_platita')['a_folosit_codul'])
    && Catalog::setariPas('daca', ['conditie' => 'a_folosit_codul', 'email_pas' => 'p1']) === ['conditie' => 'a_folosit_codul']);
// Fluxul cerut de proprietar: Cod unic → Email → Așteaptă 13 zile → Dacă „A folosit codul” → Nu: amintirea. Doi abonați, unul
// folosește codul între timp; doar celălalt primește amintirea.
Ceas::fixeaza('2026-12-12 11:00:00');
$etichetaCod = NewsletterEtichete::idDupaNume($db, 'Test cod folosit');
$pasiAmintire = [
    ['cheie' => 'p1', 'tip' => 'cod_reducere', 'setari' => ['tip' => 'percent', 'valoare' => 10, 'zile' => 14, 'prefix' => 'AMINT']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']],
    ['cheie' => 'p3', 'tip' => 'asteapta', 'setari' => ['cat' => 13, 'unitate' => 'zile']],
    ['cheie' => 'p4', 'tip' => 'daca', 'setari' => ['conditie' => 'a_folosit_codul'], 'da' => [],
        'nu' => [['cheie' => 'p5', 'tip' => 'email', 'setari' => ['email' => 'e2']]]],
];
$aAmintire = $automatizare('eticheta_primita', ['eticheta_id' => $etichetaCod], $pasiAmintire,
    ['e1' => ['Codul tău {{cod_reducere}}', 'Reducere {{cod_reducere_valoare}}'], 'e2' => ['Amintire: {{cod_reducere}} expiră mâine', 'Până pe {{cod_reducere_expira}}']],
    false, 'Amintirea codului');
// Emailul cu codul are și un „Countdown” până expiră codul (3 dec 2026): în fiecare email, sfârșitul codului acelui abonat.
$emailCodE1 = (int) (Flux::pasi($db, $aAmintire)['p2']['setari']['email_id'] ?? 0);
$blocuriCodE1 = json_decode($unu('SELECT blocks_json FROM automatizari_emailuri WHERE id = :id', ['id' => $emailCodE1]), true);
$blocuriCodE1[] = ['type' => 'numaratoare', 'mod' => 'cod', 'content' => 'Codul tău expiră în:'];
$db->prepare('UPDATE automatizari_emailuri SET blocks_json = :b WHERE id = :id')
    ->execute(['b' => json_encode(NewsletterService::normalizeBlocks($blocuriCodE1), JSON_UNESCAPED_UNICODE), 'id' => $emailCodE1]);
$idFoloseste = $abonat('foloseste.codul@exemplu.ro', 'active', [], 0, 'Ioana Exemplu');
$idUita = $abonat('uita.codul@exemplu.ro', 'active', [], 0, 'Mihai Exemplu');
NewsletterEtichete::adauga($db, $idFoloseste, $etichetaCod, Ceas::sql());
NewsletterEtichete::adauga($db, $idUita, $etichetaCod, Ceas::sql());
$primele = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$codFoloseste = (string) (Rulari::citeste($db, (int) $unu("SELECT id FROM automatizari_rulari WHERE automatizare_id = :a AND email = 'foloseste.codul@exemplu.ro'",
    ['a' => $aAmintire]))['context']['cod_reducere']['cod'] ?? '');
$verifica('fluxul codului cu amintire: doi abonați, două coduri și două emailuri, apoi așteaptă 13 zile', count($primele) === 2 && $codFoloseste !== ''
    && array_unique(array_column($rulari($aAmintire), 'pas_curent')) === ['p3'], count($primele) . ' ' . json_encode(array_column($rulari($aAmintire), 'pas_curent')));
$codUita = (string) (Rulari::citeste($db, (int) $unu("SELECT id FROM automatizari_rulari WHERE automatizare_id = :a AND email = 'uita.codul@exemplu.ro'",
    ['a' => $aAmintire]))['context']['cod_reducere']['cod'] ?? '');
$sfarsitDinEmail = static function (string $eml): ?int {
    $text = quoted_printable_decode($eml);
    return preg_match('#/newsletter/numaratoare/([A-Za-z0-9_-]+)\.[A-Za-z0-9_-]{43}\.gif#', $text, $m) === 1
        ? (\App\Support\NumaratoareEmail::decodeaza($m[1])['sfarsit'] ?? null) : null;
};
$sfarsituriCod = [];
foreach ($primele as $eml) {
    $cine = str_contains($eml, 'foloseste.codul@exemplu.ro') ? $codFoloseste : $codUita;
    $sfarsituriCod[] = [$sfarsitDinEmail($eml), strtotime($unu('SELECT ends_at FROM coupons WHERE code = :c', ['c' => $cine]))];
}
$verifica('„Countdown” până expiră codul, în emailul trimis: imaginea semnată numără până la expirarea codului fiecărui abonat (ends_at al cuponului)',
    count($sfarsituriCod) === 2 && array_filter($sfarsituriCod, static fn (array $p): bool => $p[0] === null || $p[0] !== $p[1]) === [],
    json_encode($sfarsituriCod));
// Și direct, cu două coduri care expiră în zile diferite: fiecare email are sfârșitul lui; testul (exemplele) are un cod peste 14 zile.
$emailCod = ['blocks_json' => json_encode([['type' => 'numaratoare', 'mod' => 'cod']]), 'subiect' => 'x'];
$compusA = \App\Support\Automatizari\Trimitere::compune($emailCod, ['id' => 0, 'email' => 'a@exemplu.ro'],
    ['cod_reducere' => ['cod' => 'A-1', 'expira' => '2027-01-10 23:59:59']], $setari, true, 'abonat_confirmat');
$compusB = \App\Support\Automatizari\Trimitere::compune($emailCod, ['id' => 0, 'email' => 'b@exemplu.ro'],
    ['cod_reducere' => ['cod' => 'B-2', 'expira' => '2027-02-01 23:59:59']], $setari, true, 'abonat_confirmat');
$compusFara = \App\Support\Automatizari\Trimitere::compune($emailCod, ['id' => 0, 'email' => 'c@exemplu.ro'], [], $setari, true, 'abonat_confirmat');
$compusTest = \App\Support\Automatizari\Trimitere::compune($emailCod, ['id' => 0, 'email' => 'd@exemplu.ro'],
    \App\Support\Automatizari\Servicii::exemple(), $setari, true, 'abonat_confirmat');
$verifica('„Countdown” până expiră codul: sfârșitul fiecărui abonat (10 ian, 1 feb), fără cod în rulare nimic, la test codul de exemplu (peste 14 zile)',
    $sfarsitDinEmail($compusA['html']) === strtotime('2027-01-10 23:59:59') && $sfarsitDinEmail($compusB['html']) === strtotime('2027-02-01 23:59:59')
    && !str_contains($compusFara['html'], 'numaratoare') && abs((int) $sfarsitDinEmail($compusTest['html']) - strtotime(date('Y-m-d 23:59:59', time() + 14 * 86400))) <= 1);
$db->prepare('UPDATE coupons SET used_at = :u WHERE code = :c')->execute(['u' => '2026-12-15 12:00:00', 'c' => $codFoloseste]);
Ceas::fixeaza('2026-12-25 11:00:30');
$amintiri = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$verifica('după 13 zile: doar cine nu a folosit codul primește amintirea (cu codul lui); cine l-a folosit iese pe „Da”', count($amintiri) === 1
    && str_contains($amintiri[0], 'uita.codul@exemplu.ro') && !str_contains($amintiri[0], 'foloseste.codul@exemplu.ro')
    && $codUita !== '' && str_contains($amintiri[0], $codUita) && $trimise($aAmintire) === 3 && Flux::numere($db, $aAmintire)['iesite'] === 2,
    count($amintiri) . ' ' . json_encode(Flux::numere($db, $aAmintire)));
Flux::schimbaStarea($db, $aAmintire, 'oprita');
// Fără „Cod unic de reducere” înainte (ori doar pe altă ramură), sau într-un flux de serviciu: fluxul nu pornește.
$faraCod = Flux::creeaza($db, 'Fără cod înainte', 'eticheta_primita', ['eticheta_id' => $etichetaCod], [
    ['cheie' => 'p1', 'tip' => 'daca', 'setari' => ['conditie' => 'a_dat_clic'],
        'da' => [['cheie' => 'p2', 'tip' => 'cod_reducere', 'setari' => ['tip' => 'percent', 'valoare' => 10]]],
        'nu' => [['cheie' => 'p3', 'tip' => 'daca', 'setari' => ['conditie' => 'a_folosit_codul'], 'da' => [], 'nu' => []]]]]);
$problemeFaraCod = Flux::problemePornire($db, Flux::citeste($db, $faraCod), Flux::pasi($db, $faraCod));
$serviciuCod = Flux::creeaza($db, 'Serviciu cu condiția codului', 'cotizatie_platita', [], [
    ['cheie' => 'p1', 'tip' => 'daca', 'setari' => ['conditie' => 'a_folosit_codul'], 'da' => [], 'nu' => []]]);
$problemeServiciu = Flux::problemePornire($db, Flux::citeste($db, $serviciuCod), Flux::pasi($db, $serviciuCod));
$verifica('„A folosit codul” fără pas de cod înainte (cel de pe ramura vecină nu contează) sau într-un flux de serviciu: fluxul nu pornește, cu motivul',
    in_array('Condiția „A folosit codul de reducere” are nevoie de un pas „Cod unic de reducere” înaintea ei.', $problemeFaraCod, true)
    && Flux::schimbaStarea($db, $faraCod, 'activa') !== [] && (string) Flux::citeste($db, $faraCod)['stare'] !== 'activa'
    && in_array('Un flux de serviciu nu poate folosi condiția „A folosit codul de reducere” (nu dă coduri de reducere).', $problemeServiciu, true)
    && Flux::problemePornire($db, Flux::citeste($db, $aAmintire), Flux::pasi($db, $aAmintire)) === [],
    json_encode([$problemeFaraCod, $problemeServiciu], JSON_UNESCAPED_UNICODE));
Ceas::fixeaza('2026-12-12 10:01:00');

// ── D. O singură dată, reintrarea, dezabonații ─────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== D. O singură dată pe subiect, reintrarea, dezabonații');
$aOdata = $automatizare('comanda_plasata', [], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'zile']]], [], false, 'O dată');
$aReintra = $automatizare('comanda_plasata', [], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'zile']]], [], true, 'Cu reintrare');
$abonat('repetat.automat@exemplu.ro');
$c1 = $comanda('repetat.automat@exemplu.ro');
$c2 = $comanda('repetat.automat@exemplu.ro');
Hooks::ruleaza('comanda.plasata', $db, $c1);
Hooks::ruleaza('comanda.plasata', $db, $c2);
Hooks::ruleaza('comanda.plasata', $db, $c2);
$verifica('fără reintrare: două comenzi ale aceluiași abonat → o singură rulare', count($rulari($aOdata)) === 1);
$verifica('cu „Permite reintrarea”: fiecare comandă nouă intră (2), aceeași comandă de două ori nu', count($rulari($aReintra)) === 2);
$verifica('amprenta subiectului e aceeași în PHP și în SQL (SHA2 pe adresa cu litere mici)',
    Rulari::amprenta('Repetat.Automat@Exemplu.ro') === $unu("SELECT SHA2(LOWER('Repetat.Automat@Exemplu.ro'), 256)")
    && Rulari::amprenta('a@exemplu.ro', 'cos:5:2026-12-01 10:00:00') === $unu("SELECT SHA2(CONCAT(LOWER('a@exemplu.ro'), '|cos:', 5, ':', DATE_FORMAT('2026-12-01 10:00:00', '%Y-%m-%d %H:%i:%s')), 256)"));
Flux::schimbaStarea($db, $aOdata, 'oprita');
Flux::schimbaStarea($db, $aReintra, 'oprita');
// Dezabonat între pași, respins, pe lista „nu trimite”; neabonat care nu intră.
$aDez = $automatizare('comanda_plasata', [], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'ore']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], ['e1' => ['Email după o oră', 'Text']], false, 'Dezabonați');
Ceas::fixeaza('2026-12-20 10:00:00');
$ids = [];
foreach (['dezabonat.intre@exemplu.ro', 'respins.intre@exemplu.ro', 'sters.intre@exemplu.ro', 'ramas.activ@exemplu.ro'] as $e) {
    $ids[$e] = $abonat($e);
    Hooks::ruleaza('comanda.plasata', $db, $comanda($e));
}
Hooks::ruleaza('comanda.plasata', $db, $comanda('niciodata.abonat@exemplu.ro'));
$abonat('dezabonat.dinainte@exemplu.ro', 'unsubscribed');
Hooks::ruleaza('comanda.plasata', $db, $comanda('dezabonat.dinainte@exemplu.ro'));
$verifica('neabonații și dezabonații de dinainte nu intră deloc (4 rulări din 6 comenzi)', count($rulari($aDez)) === 4);
$tura();
$db->exec("UPDATE newsletter_subscribers SET status = 'unsubscribed' WHERE email = 'dezabonat.intre@exemplu.ro'");
$db->exec("UPDATE newsletter_subscribers SET status = 'bounced' WHERE email = 'respins.intre@exemplu.ro'");
NewsletterService::suprima($db, 'sters.intre@exemplu.ro');
Ceas::avanseaza('+61 minutes');
$tura();
$motive = [];
foreach ($rulari($aDez) as $rr) {
    $motive[$rr['email']] = (string) $rr['motiv_iesire'];
}
$verifica('la email: dezabonatul, respinsul și cel de pe lista „nu trimite” ies („neabonat”), fără email; cel activ îl primește',
    $motive === ['dezabonat.intre@exemplu.ro' => 'neabonat', 'respins.intre@exemplu.ro' => 'neabonat', 'sters.intre@exemplu.ro' => 'neabonat', 'ramas.activ@exemplu.ro' => 'terminat']
    && $trimise($aDez) === 1, json_encode($motive));
Flux::schimbaStarea($db, $aDez, 'oprita');

// ── E. Bugetul, căderea, eșecurile, oprirea ─────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== E. Bugetul comun, căderea și reluarea, eșecurile');
$aBuget = $automatizare('comanda_plasata', [], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]], ['e1' => ['Buget', 'Text']], false, 'Buget');
Ceas::fixeaza($acumReal());
foreach (['buget1', 'buget2', 'buget3'] as $b) {
    $abonat($b . '@exemplu.ro');
    Hooks::ruleaza('comanda.plasata', $db, $comanda($b . '@exemplu.ro'));
}
$bugetMic = new BugetTrimitere(10, null);
$bugetMic->consuma(8); // 8 din 10 deja folosite în trecerea asta
$tura($bugetMic);
$verifica('bugetul comun: cu 8 din 10 deja folosite, automatizările trimit 2, a treia rămâne scadentă', $trimise($aBuget) === 2
    && $unu("SELECT COUNT(*) FROM automatizari_rulari WHERE automatizare_id = {$aBuget} AND stare = 'activa' AND pas_curent = 'p1'") === '1');
$tura(new BugetTrimitere(10, null));
$verifica('trecerea următoare trimite restul', $trimise($aBuget) === 3);
// Cronul adevărat: automatizările întâi (țin de un moment), apoi o campanie, doar cu ce a rămas din bugetul rulării (--per-run).
$abonat('buget4@exemplu.ro');
Hooks::ruleaza('comanda.plasata', $db, $comanda('buget4@exemplu.ro'));
$db->exec("UPDATE automatizari_rulari SET urmatoarea_la = NOW() - INTERVAL 1 MINUTE WHERE automatizare_id = {$aBuget} AND stare = 'activa'");
$db->prepare("INSERT INTO newsletter_campaigns (name, subject, html_content, status, subscriber_list_id, subscriber_list_ids, sent_at)
    VALUES ('Campanie test buget', 'Campanie test', '<p>Test</p>', 'sending', :l, :ls, NOW())")->execute(['l' => $listaA, 'ls' => json_encode([$listaA])]);
$campanieBuget = (int) $db->lastInsertId();
$activiA = (int) $unu("SELECT COUNT(*) FROM newsletter_list_subscribers ls JOIN newsletter_subscribers s ON s.id = ls.subscriber_id AND s.status = 'active' WHERE ls.list_id = :l", ['l' => $listaA]);
exec(escapeshellarg($radacina . '/tools/dev/php.sh') . ' ' . escapeshellarg($radacina . '/scripts/newsletter-campaigns.php') . ' --per-run=' . $activiA . ' 2>&1', $iesireCron, $codCron);
$iesireCron = implode("\n", $iesireCron);
$trimiseCron = static function (string $iesire, string $rand): int {
    return preg_match('/^' . $rand . ':.*\btrimise=(\d+)/m', $iesire, $m) === 1 ? (int) $m[1] : -1;
};
$cronAut = $trimiseCron($iesireCron, 'Automatizari');
$cronNl = $trimiseCron($iesireCron, 'Newsletter cron');
$verifica('cronul (--per-run=' . $activiA . '): automatizarea trimite întâi, campania doar ce a rămas din bugetul rulării (comun)', $codCron === 0
    && $trimise($aBuget) === 4 && $cronAut >= 1 && $cronNl === $activiA - $cronAut, $iesireCron);
$iesireCron = [];
exec(escapeshellarg($radacina . '/tools/dev/php.sh') . ' ' . escapeshellarg($radacina . '/scripts/newsletter-campaigns.php') . ' --per-run=' . $activiA . ' 2>&1', $iesireCron, $codCron);
$iesireCron = implode("\n", $iesireCron);
$verifica('rularea următoare a cronului: campania trimite restul și se termină, automatizarea nu mai trimite nimic', $codCron === 0 && $trimise($aBuget) === 4
    && $trimiseCron($iesireCron, 'Newsletter cron') === $cronAut && $unu("SELECT status FROM newsletter_campaigns WHERE id = {$campanieBuget}") === 'sent', $iesireCron);
Flux::schimbaStarea($db, $aBuget, 'oprita');

// Căderea la jumătate și reluarea.
$aCadere = $automatizare('comanda_plasata', [], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']],
    ['cheie' => 'p2', 'tip' => 'eticheta_adauga', 'setari' => ['eticheta_id' => $etichetaVip]]], ['e1' => ['Cădere', 'Text']], false, 'Cădere');
Ceas::fixeaza('2026-12-21 10:00:00');
$idCadere = $abonat('cadere.automat@exemplu.ro');
Hooks::ruleaza('comanda.plasata', $db, $comanda('cadere.automat@exemplu.ro'));
$cazut = false;
$mesajeCadere = $emailuriNoi(static function () use ($tura, &$cazut): void {
    try {
        $tura(null, ['cad_dupa_rezervare' => true]);
    } catch (CadereSimulata) {
        $cazut = true;
    }
});
$rCad = $rulari($aCadere)[0];
$verifica('căderea după rezervarea emailului: nimic trimis, rularea rămâne revendicată, trimiterea „pending”', $cazut && $mesajeCadere === []
    && $rCad['stare'] === 'in_lucru' && $trimise($aCadere, 'pending') === 1);
$verifica('altă trecere nu o poate lua cât revendicarea e proaspătă (lacătul)', Rulari::revendica($db, (int) $rCad['id']) === null
    && $tura()['rulari'] === 0);
Ceas::avanseaza('+16 minutes');
$mesajeReluare = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$verifica('după 15 minute rularea se reia: emailul NU se retrimite („unknown”), fluxul merge mai departe și se termină',
    $mesajeReluare === [] && $trimise($aCadere, 'unknown') === 1 && $trimise($aCadere, 'sent') === 0 && $rulari($aCadere)[0]['stare'] === 'terminata'
    && NewsletterEtichete::are($db, $idCadere, $etichetaVip), json_encode($rulari($aCadere)[0]));
Flux::schimbaStarea($db, $aCadere, 'oprita');

// Eșecurile: serverul de email refuză (SMTP pe un port închis).
$aEsec = $automatizare('comanda_plasata', [], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]], ['e1' => ['Eșec', 'Text']], false, 'Eșec');
Ceas::fixeaza('2026-12-22 10:00:00');
foreach (range(1, 6) as $i) {
    $abonat('esec' . $i . '@exemplu.ro');
    Hooks::ruleaza('comanda.plasata', $db, $comanda('esec' . $i . '@exemplu.ro'));
}
$setariRele = array_merge($setari, ['email_delivery_method' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => '9', 'smtp_encryption' => 'none']);
$raport = Motor::ruleaza($db, $setariRele, new BugetTrimitere(100, null));
$verifica('5 eșecuri la rând opresc trecerea (serverul de email are o problemă): al șaselea nu se mai încearcă', $raport['esuate'] === 5
    && $trimise($aEsec, 'failed') === 5 && $trimise($aEsec, 'pending') === 0, json_encode($raport));
Ceas::avanseaza('+16 minutes');
Motor::ruleaza($db, $setariRele, new BugetTrimitere(100, null));
Ceas::avanseaza('+16 minutes');
Motor::ruleaza($db, $setariRele, new BugetTrimitere(100, null));
Ceas::avanseaza('+16 minutes');
Motor::ruleaza($db, $setariRele, new BugetTrimitere(100, null));
$primul = $db->query("SELECT r.stare, r.motiv_iesire, t.incercari FROM automatizari_rulari r JOIN automatizari_trimiteri t ON t.rulare_id = r.id
    WHERE r.automatizare_id = {$aEsec} AND r.email = 'esec1@exemplu.ro'")->fetch(PDO::FETCH_ASSOC);
$verifica('un email respins se reîncearcă la 15 minute, de cel mult 3 ori, apoi rularea iese („eroare_trimitere”)', is_array($primul)
    && (int) $primul['incercari'] === 3 && $primul['stare'] === 'iesita' && $primul['motiv_iesire'] === 'eroare_trimitere', json_encode($primul));
Flux::schimbaStarea($db, $aEsec, 'oprita');

// Automatizare oprită și pas șters.
$aOprita = $automatizare('comanda_plasata', [], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'ore']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], ['e1' => ['Oprită', 'Text']], false, 'Oprită');
Ceas::fixeaza('2026-12-23 10:00:00');
$abonat('oprita.automat@exemplu.ro');
Hooks::ruleaza('comanda.plasata', $db, $comanda('oprita.automat@exemplu.ro'));
Flux::schimbaStarea($db, $aOprita, 'oprita');
Ceas::avanseaza('+2 hours');
$tura();
$verifica('automatizarea oprită: rularea stă pe loc (la așteptare), nimic trimis; nimeni nou nu intră', $rulari($aOprita)[0]['pas_curent'] === 'p1'
    && $trimise($aOprita) === 0);
Flux::schimbaStarea($db, $aOprita, 'activa');
$tura();
$verifica('pornită din nou: rularea merge mai departe și emailul pleacă', $trimise($aOprita) === 1);
$aSters = $automatizare('comanda_plasata', [], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'ore']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], ['e1' => ['Pas șters', 'Text']], false, 'Pas șters');
$abonat('pas.sters@exemplu.ro');
Hooks::ruleaza('comanda.plasata', $db, $comanda('pas.sters@exemplu.ro'));
$emailSters = (int) $unu('SELECT id FROM automatizari_emailuri WHERE automatizare_id = :a', ['a' => $aSters]);
Flux::salveaza($db, $aSters, 'Pas șters', 'comanda_plasata', [], false, [['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email_id' => $emailSters]]]);
Ceas::avanseaza('+2 hours');
$tura();
$verifica('o rulare care aștepta la un pas șters din editor iese („pas_sters”), fără email', $rulari($aSters)[0]['motiv_iesire'] === 'pas_sters' && $trimise($aSters) === 0);
Flux::schimbaStarea($db, $aOprita, 'oprita');
Flux::schimbaStarea($db, $aSters, 'oprita');

// ── F. Pluginul se oprește / oprit ─────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== F. Pluginul se oprește / oprit');
$aStari = $automatizare('comanda_plasata', [], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'ore']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], ['e1' => ['Stări', 'Text']], true, 'Stări');
Ceas::fixeaza('2026-12-24 10:00:00');
$abonat('stari.automat@exemplu.ro');
Hooks::ruleaza('comanda.plasata', $db, $comanda('stari.automat@exemplu.ro'));
$cuStarea(Plugins::SE_OPRESTE);
Hooks::ruleaza('comanda.plasata', $db, $comanda('stari.automat@exemplu.ro'));
$verifica('se oprește: o comandă nouă nu mai intră (agățarea e doar „pornit”)', count($rulari($aStari)) === 1);
$verifica('se oprește: emailul clasic de coș abandonat își ia înapoi coșurile abonaților', !Declansatoare::preiaCosurileAbonatilor($db));
Ceas::avanseaza('+2 hours');
$tura();
$verifica('se oprește: fluxul în curs se termină (emailul pleacă)', $trimise($aStari) === 1);
$cuStarea(Plugins::OPRIT);
$abonat('oprit.automat@exemplu.ro');
Hooks::ruleaza('comanda.plasata', $db, $comanda('oprit.automat@exemplu.ro'));
$cuStarea(Plugins::PORNIT);
Hooks::ruleaza('comanda.plasata', $db, $c = $comanda('oprit.automat@exemplu.ro'));
$idOprit = (int) $unu("SELECT id FROM automatizari_rulari WHERE automatizare_id = :a AND email = 'oprit.automat@exemplu.ro'", ['a' => $aStari]);
$cuStarea(Plugins::OPRIT);
Ceas::avanseaza('+2 hours');
$raportOprit = $tura();
$verifica('oprit: comanda de cât era oprit nu a intrat; motorul nu mișcă nimic (rularea pornită înainte stă pe loc)', count($rulari($aStari)) === 2
    && $raportOprit['rulari'] === 0 && Rulari::citeste($db, $idOprit)['pas_curent'] === 'p1', json_encode($raportOprit));
$tEmailStari = (int) $unu("SELECT id FROM automatizari_trimiteri WHERE automatizare_id = :a AND stare = 'sent'", ['a' => $aStari]);
Plugins::reseteaza();
$licenta('toate', 'automatizari=oprit');
$verifica('oprit: Marketing → Automatizări newsletter dă „Modulul nu este inclus” (403), fără intrare în meniu', ($pg = $cerere('GET', '/admin/automatizari', $jarAdmin))['cod'] === 403
    && !str_contains($cerere('GET', '/admin', $jarAdmin)['corp'], 'href="/admin/automatizari"'), (string) $pg['cod']);
$verifica('oprit: builderul cu type=automatizare și salvarea lui dau 403', $cerere('GET', '/admin/emails/builder?type=automatizare&id=1', $jarAdmin)['cod'] === 403
    && $cerere('POST', '/admin/emails/builder', $jarAdmin, ['builder_type' => 'automatizare', 'builder_id' => '1'])['cod'] === 403);
$clicOprit = $cerere('GET', '/automatizari/c/' . $tEmailStari . '/' . NewsletterService::semneaza('automatizare|c|' . $tEmailStari . '|/magazin') . '?u=' . rawurlencode('/magazin'));
$verifica('oprit: un link dintr-un email deja trimis merge (302 în site), fără să numere clicul', $clicOprit['cod'] === 302
    && str_ends_with($clicOprit['location'], '/magazin') && $unu('SELECT clicuri FROM automatizari_trimiteri WHERE id = :id', ['id' => $tEmailStari]) === '0',
    $clicOprit['cod'] . ' ' . $clicOprit['location']);
$verifica('oprit: un link nesemnat dă pagina 404 a site-ului', $cerere('GET', '/automatizari/c/' . $tEmailStari . '/x?u=%2Fmagazin')['cod'] === 404);
$iesireCron = [];
exec(escapeshellarg($radacina . '/tools/dev/php.sh') . ' ' . escapeshellarg($radacina . '/scripts/newsletter-campaigns.php') . ' 2>&1', $iesireCron, $codCron);
$verifica('oprit: cronul newsletterului nu mai are rândul automatizărilor', $codCron === 0 && !str_contains(implode("\n", $iesireCron), 'Automatizari'), implode(' ', $iesireCron));
$licenta('toate');
Plugins::reseteaza();
Ceas::fixeaza(null);

// ── G. Adminul ──────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== G. Adminul');
$lista = $cerere('GET', '/admin/automatizari', $jarAdmin);
$csrf = $jeton($lista['corp']);
$verifica('lista: automatizările, comutatorul, numărătorile, șabloanele (bun venit, coș, mulțumire, inactivi), intrarea din meniu', $lista['cod'] === 200
    && str_contains($lista['corp'], 'Flux complet de test') && str_contains($lista['corp'], 'role="switch"') && str_contains($lista['corp'], 'În procesare')
    && str_contains($lista['corp'], 'value="bun_venit"') && str_contains($lista['corp'], 'value="cos_abandonat"') && str_contains($lista['corp'], 'value="multumire"')
    && str_contains($lista['corp'], 'value="recastigare"') && str_contains($lista['corp'], 'href="/admin/automatizari"') && $csrf !== '', (string) $lista['cod']);
$nrAutomatizari = $unu('SELECT COUNT(*) FROM automatizari');
$r = $cerere('POST', '/admin/automatizari/noua', $jarAdmin, ['sablon' => 'bun_venit']);
$verifica('o automatizare nouă fără jeton: refuzată, nimic creat', $r['cod'] === 302 && $unu('SELECT COUNT(*) FROM automatizari') === $nrAutomatizari);
$r = $cerere('POST', '/admin/automatizari/noua', $jarAdmin, ['_csrf' => $csrf, 'sablon' => 'bun_venit']);
$idNou = (int) $unu("SELECT MAX(id) FROM automatizari WHERE sablon = 'bun_venit'");
$verifica('din șablonul „Bun venit”: ciornă cu 3 pași și 2 emailuri, deschisă în editor', $r['cod'] === 302 && $r['location'] === '/admin/automatizari/' . $idNou
    && $unu('SELECT COUNT(*) FROM automatizari_pasi WHERE automatizare_id = :a', ['a' => $idNou]) === '3'
    && $unu('SELECT COUNT(*) FROM automatizari_emailuri WHERE automatizare_id = :a', ['a' => $idNou]) === '2'
    && $unu('SELECT stare FROM automatizari WHERE id = :a', ['a' => $idNou]) === 'ciorna', $r['cod'] . ' ' . $r['location']);
$nrSabloane = (int) $unu("SELECT COUNT(*) FROM automatizari WHERE sablon IN ('cos_abandonat', 'multumire', 'recastigare', 'gol')");
foreach (['cos_abandonat', 'multumire', 'recastigare', 'gol'] as $sablon) {
    $cerere('POST', '/admin/automatizari/noua', $jarAdmin, ['_csrf' => $csrf, 'sablon' => $sablon]);
}
$idRecastig = (int) $unu("SELECT MAX(id) FROM automatizari WHERE sablon = 'recastigare'");
$verifica('celelalte șabloane se fac și pot porni pe loc (recâștigarea are eticheta „Reactivat” făcută)', (int) $unu("SELECT COUNT(*) FROM automatizari WHERE sablon IN ('cos_abandonat', 'multumire', 'recastigare', 'gol')") === $nrSabloane + 4
    && Flux::problemePornire($db, Flux::citeste($db, $idRecastig), Flux::pasi($db, $idRecastig)) === [] && NewsletterEtichete::idDupaNume($db, 'Reactivat', false) > 0);
// Șablonul „Cod de bun venit cu amintire” (3 dec 2026): cod unic → email → 13 zile → „A folosit codul de reducere”? Nu: amintirea.
$cerere('POST', '/admin/automatizari/noua', $jarAdmin, ['_csrf' => $csrf, 'sablon' => 'cod_amintire']);
$idCodAmintire = (int) $unu("SELECT MAX(id) FROM automatizari WHERE sablon = 'cod_amintire'");
$pasiCodAmintire = $idCodAmintire > 0 ? Flux::pasi($db, $idCodAmintire) : [];
$verifica('șablonul „Cod de bun venit cu amintire”: în listă, cu pașii cod → email → 13 zile → „A folosit codul” (Nu: amintirea), poate porni',
    str_contains($lista['corp'], 'value="cod_amintire"') && $idCodAmintire > 0
    && array_column($pasiCodAmintire, 'tip') === ['cod_reducere', 'email', 'asteapta', 'daca', 'email']
    && ($pasiCodAmintire['p4']['setari']['conditie'] ?? '') === 'a_folosit_codul' && ($pasiCodAmintire['p4']['nu'] ?? '') === 'p5'
    && array_key_exists('da', $pasiCodAmintire['p4'] ?? []) && $pasiCodAmintire['p4']['da'] === null && (int) ($pasiCodAmintire['p3']['setari']['cat'] ?? 0) === 13
    && Flux::problemePornire($db, Flux::citeste($db, $idCodAmintire), $pasiCodAmintire) === [], json_encode($pasiCodAmintire, JSON_UNESCAPED_UNICODE));
$blocuriAmintire = (string) $unu('SELECT blocks_json FROM automatizari_emailuri WHERE id = :id', ['id' => (int) ($pasiCodAmintire['p5']['setari']['email_id'] ?? 0)]);
$verifica('șablonul „Cod de bun venit cu amintire”: amintirea are un „Countdown” până expiră codul abonatului',
    str_contains($blocuriAmintire, '"type":"numaratoare"') && str_contains($blocuriAmintire, '"mod":"cod"'), mb_substr($blocuriAmintire, 0, 300));
$editor = $cerere('GET', '/admin/automatizari/' . $idNou, $jarAdmin);
$verifica('editorul: condiția „A folosit codul de reducere” în date, marcată doar pentru marketing',
    str_contains($editor['corp'], '"a_folosit_codul":"A folosit codul de reducere"') && str_contains($editor['corp'], '"conditii_marketing":["a_folosit_codul"]'));
$verifica('editorul: pânza, panoul, datele în JSON (fără </script> nescăpat), scriptul', $editor['cod'] === 200 && str_contains($editor['corp'], 'id="af-flux"')
    && str_contains($editor['corp'], 'id="af-date"') && str_contains($editor['corp'], 'automatizari-editor.js') && str_contains($editor['corp'], 'au intrat'),
    (string) $editor['cod']);
// „?” de lângă titlul panoului, la „Cod unic de reducere”: componenta de ajutor (ascunsă până la un pas de cod), cu explicația.
$ajutorCod = (string) (preg_match('~<div class="adm-ajutor af-panou-ajutor" id="af-panou-ajutor"[^>]*hidden>(.*?)</div>~s', $editor['corp'], $mAj) ? $mAj[1] : '');
$verifica('editorul: „?” la „Cod unic de reducere” (aria-label, aria-expanded, aria-controls, ascuns), cu explicația: un cod pe om, '
    . 'Cupoane → Coduri unice, 14 zile, emailul de după cu cele trei coduri, bifa abonaților noi',
    (bool) preg_match('~<button type="button" class="adm-ajutor__buton" id="af-panou-ajutor-buton" aria-expanded="false" aria-controls="af-panou-ajutor"\s+'
        . 'aria-label="Ce face pasul „Cod unic de reducere”\?" hidden>\?</button>~u', $editor['corp'])
    && str_contains($ajutorCod, 'bun o singură dată') && str_contains($ajutorCod, 'Cupoane → Coduri unice') && str_contains($ajutorCod, '14 zile')
    && str_contains($ajutorCod, '„Trimite email” pus după acesta') && str_contains($ajutorCod, '{{cod_reducere}}')
    && str_contains($ajutorCod, '{{cod_reducere_valoare}}') && str_contains($ajutorCod, '{{cod_reducere_expira}}')
    && str_contains($ajutorCod, '„Doar adresele abonate prima dată”') && str_contains($ajutorCod, 'nimeni nu primește două coduri')
    && str_contains($editor['corp'], '"cod_reducere":{"eticheta":"Cod unic de reducere"'), $ajutorCod);
$csrfEd = $jeton($editor['corp']);
$fluxBun = ['nume' => 'Bun venit <script>alert(1)</script>', 'declansator' => 'abonat_confirmat', 'setari' => ['lista_id' => 0], 'permite_reintrarea' => false,
    'pasi' => Flux::arbore(Flux::pasi($db, $idNou))];
$fluxBun['pasi'][] = ['cheie' => 'px1', 'tip' => 'lista_adauga', 'setari' => ['lista_id' => $listaB]];
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/salveaza', $jarAdmin, ['flux' => json_encode($fluxBun)]);
$verifica('salvarea fără jeton: 419, nimic schimbat', $r['cod'] === 419 && $unu('SELECT COUNT(*) FROM automatizari_pasi WHERE automatizare_id = :a', ['a' => $idNou]) === '3', (string) $r['cod']);
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/salveaza', $jarAdmin, ['_csrf' => $csrfEd, 'flux' => json_encode($fluxBun)]);
$j = json_decode($r['corp'], true);
$verifica('salvarea cu jetonul: 4 pași, numele nou', $r['cod'] === 200 && ($j['ok'] ?? false) === true
    && $unu('SELECT COUNT(*) FROM automatizari_pasi WHERE automatizare_id = :a', ['a' => $idNou]) === '4', $r['corp']);
$fluxNoi = $fluxBun;
$fluxNoi['setari'] = ['lista_id' => '0', 'doar_noi' => true, 'necunoscuta' => 'x'];
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/salveaza', $jarAdmin, ['_csrf' => $csrfEd, 'flux' => json_encode($fluxNoi)]);
$listaNoi = $cerere('GET', '/admin/automatizari', $jarAdmin);
$verifica('salvarea cu „Doar adresele abonate prima dată” bifat: setarea curățată în bază, lista arată „(doar abonați noi)”', $r['cod'] === 200
    && json_decode($unu('SELECT setari_json FROM automatizari WHERE id = :a', ['a' => $idNou]), true) === ['liste' => [], 'doar_noi' => true]
    && str_contains($listaNoi['corp'], 'Abonat nou (confirmat) (doar abonați noi)'), $r['corp']);
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/salveaza', $jarAdmin, ['_csrf' => $csrfEd, 'flux' => json_encode($fluxBun)]);
$verifica('salvată din nou fără bifă: `doar_noi` oprit', $r['cod'] === 200
    && json_decode($unu('SELECT setari_json FROM automatizari WHERE id = :a', ['a' => $idNou]), true) === ['liste' => [], 'doar_noi' => false], $r['corp']);
$fluxRau = $fluxBun;
$fluxRau['pasi'] = [['cheie' => 'q1', 'tip' => 'daca', 'setari' => [], 'da' => [], 'nu' => []], ['cheie' => 'q2', 'tip' => 'asteapta', 'setari' => []]];
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/salveaza', $jarAdmin, ['_csrf' => $csrfEd, 'flux' => json_encode($fluxRau)]);
$verifica('salvarea unui arbore greșit: 422 cu motivul, pașii de dinainte rămân', $r['cod'] === 422 && str_contains($r['corp'], 'Dacă')
    && $unu('SELECT COUNT(*) FROM automatizari_pasi WHERE automatizare_id = :a', ['a' => $idNou]) === '4', $r['corp']);
$fluxStrain = $fluxBun;
$fluxStrain['pasi'][0]['setari']['email_id'] = (int) $unu('SELECT id FROM automatizari_emailuri WHERE automatizare_id = :a LIMIT 1', ['a' => $aFlux]);
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/salveaza', $jarAdmin, ['_csrf' => $csrfEd, 'flux' => json_encode($fluxStrain)]);
$verifica('un pas care arată spre emailul altei automatizări e refuzat', $r['cod'] === 422, $r['corp']);
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/stare', $jarAdmin, ['_csrf' => $csrfEd, 'stare' => 'activa', 'ajax' => '1']);
$verifica('pornirea din editor: activă', $r['cod'] === 200 && $unu('SELECT stare FROM automatizari WHERE id = :a', ['a' => $idNou]) === 'activa', $r['corp']);
$fluxGol = $fluxBun;
$fluxGol['pasi'] = [['cheie' => 'z1', 'tip' => 'email', 'setari' => ['email_id' => 0]]];
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/salveaza', $jarAdmin, ['_csrf' => $csrfEd, 'flux' => json_encode($fluxGol)]);
$j = json_decode($r['corp'], true);
$verifica('o automatizare activă salvată cu un email nefăcut: se oprește singură, cu motivul', ($j['oprita'] ?? false) === true
    && $unu('SELECT stare FROM automatizari WHERE id = :a', ['a' => $idNou]) === 'oprita' && str_contains(implode(' ', $j['probleme'] ?? []), 'emailul'), $r['corp']);
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/stare', $jarAdmin, ['_csrf' => $csrfEd, 'stare' => 'activa', 'ajax' => '1']);
$verifica('pornirea unui flux incomplet: refuzată (422), cu motivul', $r['cod'] === 422 && str_contains($r['corp'], 'emailul'), $r['corp']);
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/salveaza', $jarAdmin, ['_csrf' => $csrfEd, 'flux' => json_encode($fluxBun)]);
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/email-nou', $jarAdmin, ['_csrf' => $csrfEd]);
$j = json_decode($r['corp'], true);
$emailNou = (int) ($j['email']['id'] ?? 0);
$verifica('„Fă emailul”: un email nou al automatizării, cu conținut de pornire', $r['cod'] === 200 && $emailNou > 0
    && $unu('SELECT automatizare_id FROM automatizari_emailuri WHERE id = :id', ['id' => $emailNou]) === (string) $idNou, $r['corp']);
$prev = $cerere('GET', '/admin/automatizari/' . $idNou . '/previzualizare?email=' . $emailNou, $jarAdmin);
$verifica('previzualizarea: emailul izolat (CSP sandbox, fără scripturi), cu exemplele în locul codurilor', $prev['cod'] === 200
    && str_contains((string) ($prev['antete']['content-security-policy'] ?? ''), 'sandbox') && str_contains($prev['corp'], 'Ana') && !str_contains($prev['corp'], '{{prenume}}'));
$verifica('previzualizarea unui email al altei automatizări: 404', $cerere('GET', '/admin/automatizari/' . $idNou . '/previzualizare?email='
    . (int) $unu('SELECT id FROM automatizari_emailuri WHERE automatizare_id = :a LIMIT 1', ['a' => $aFlux]), $jarAdmin)['cod'] === 404);
$builder = $cerere('GET', '/admin/emails/builder?type=automatizare&id=' . $emailNou, $jarAdmin);
$verifica('builderul (varianta C) deschide emailul automatizării: „Email automatizare”, înapoi la editor, codurile', $builder['cod'] === 200
    && str_contains($builder['corp'], 'Email automatizare') && str_contains($builder['corp'], 'href="/admin/automatizari/' . $idNou)
    && str_contains($builder['corp'], '{{cod_reducere}}') && !str_contains($builder['corp'], 'Template activ'), (string) $builder['cod']);
$verifica('builderul unui email de automatizare de marketing: blocul „Cod unic” în paletă, cu textele lui implicite',
    str_contains($builder['corp'], 'data-block-type="coupon_unic"') && str_contains($builder['corp'], '"codUnic":{"cod":"{{cod_reducere}}"'));
$verifica('builderul unui email de automatizare de marketing: „Countdown” în paletă, cu modul „până expiră codul unic”',
    str_contains($builder['corp'], 'data-block-type="numaratoare"') && str_contains($builder['corp'], '"numaratoareCod":true'));
$blocuri = [['type' => 'header', 'content' => 'Titlu nou din builder'], ['type' => 'text', 'content' => 'Salut, {{prenume}}!']];
$r = $cerere('POST', '/admin/emails/builder', $jarAdmin, ['builder_type' => 'automatizare', 'builder_id' => (string) $emailNou, 'builder_name' => 'Email din builder',
    'builder_subject' => 'Subiect din builder', 'builder_blocks_json' => json_encode($blocuri)]);
$verifica('salvarea din builder: blocurile, subiectul și HTML-ul emailului automatizării', $r['cod'] === 302
    && $unu('SELECT subiect FROM automatizari_emailuri WHERE id = :id', ['id' => $emailNou]) === 'Subiect din builder'
    && str_contains($unu('SELECT html_content FROM automatizari_emailuri WHERE id = :id', ['id' => $emailNou]), 'Titlu nou din builder'), $r['cod'] . ' ' . $r['location']);
$testMesaje = $emailuriNoi(static function () use ($cerere, $jarAdmin, $idNou, $csrfEd, $emailNou, &$rTest): void {
    $rTest = $cerere('POST', '/admin/automatizari/' . $idNou . '/email-test', $jarAdmin, ['_csrf' => $csrfEd, 'email_id' => (string) $emailNou, 'adresa' => 'test.admin@exemplu.ro']);
});
$verifica('emailul de test: pleacă la adresa dată, cu [Test] și exemplele, fără urmărire, fără nicio rulare', ($rTest['cod'] ?? 0) === 200 && count($testMesaje) === 1
    && str_contains($testMesaje[0], 'test.admin@exemplu.ro') && str_contains($testMesaje[0], 'Ana') && !str_contains($testMesaje[0], '/automatizari/d/')
    && $unu('SELECT COUNT(*) FROM automatizari_rulari WHERE automatizare_id = :a', ['a' => $idNou]) === '0', ($rTest['corp'] ?? '') . ' ' . count($testMesaje));
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/email-test', $jarAdmin, ['_csrf' => $csrfEd, 'email_id' => (string) $emailNou, 'adresa' => 'nu-e-adresa']);
$verifica('emailul de test la o adresă greșită: 422, nimic trimis', $r['cod'] === 422);
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/eticheta', $jarAdmin, ['_csrf' => $csrfEd, 'nume' => '  Client <b>nou</b>  ']);
$j = json_decode($r['corp'], true);
$verifica('eticheta nouă din editor (numele curățat de spații, păstrat ca text)', $r['cod'] === 200 && ($j['eticheta']['nume'] ?? '') === 'Client <b>nou</b>', $r['corp']);
$lista = $cerere('GET', '/admin/automatizari', $jarAdmin);
$verifica('textele scăpate: numele cu <script> apare ca text în listă și în JSON-ul editorului', !str_contains($lista['corp'], '<script>alert(1)</script>')
    && str_contains($lista['corp'], '&lt;script&gt;alert(1)&lt;/script&gt;')
    && !str_contains($cerere('GET', '/admin/automatizari/' . $idNou, $jarAdmin)['corp'], '<script>alert(1)'));
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/duplica', $jarAdmin, ['_csrf' => $csrf]);
$idCopie = (int) $unu('SELECT MAX(id) FROM automatizari');
$verifica('„Duplică”: o ciornă cu aceiași pași și emailurile copiate (alte id-uri), fără rulări', $r['cod'] === 302 && $idCopie > $idNou
    && $unu('SELECT stare FROM automatizari WHERE id = :a', ['a' => $idCopie]) === 'ciorna'
    && $unu('SELECT COUNT(*) FROM automatizari_pasi WHERE automatizare_id = :a', ['a' => $idCopie]) === $unu('SELECT COUNT(*) FROM automatizari_pasi WHERE automatizare_id = :a', ['a' => $idNou])
    && $unu('SELECT COUNT(*) FROM automatizari_emailuri WHERE automatizare_id = :a', ['a' => $idCopie]) === $unu('SELECT COUNT(*) FROM automatizari_emailuri WHERE automatizare_id = :a', ['a' => $idNou]));
$r = $cerere('POST', '/admin/automatizari/' . $aFlux . '/stare', $jarAdmin, ['_csrf' => $csrf, 'stare' => 'oprita']);
$verifica('comutatorul din listă (formular): oprește', $r['cod'] === 302 && $unu('SELECT stare FROM automatizari WHERE id = :a', ['a' => $aFlux]) === 'oprita');
$r = $cerere('POST', '/admin/automatizari/' . $aFlux . '/sterge', $jarAdmin, ['_csrf' => $csrf]);
$verifica('„Șterge”: automatizarea, pașii, emailurile, rulările, trimiterile și jurnalul pleacă; cupoanele trimise rămân', $r['cod'] === 302
    && $unu('SELECT COUNT(*) FROM automatizari WHERE id = :a', ['a' => $aFlux]) === '0' && $unu('SELECT COUNT(*) FROM automatizari_rulari WHERE automatizare_id = :a', ['a' => $aFlux]) === '0'
    && $unu('SELECT COUNT(*) FROM automatizari_jurnal WHERE automatizare_id = :a', ['a' => $aFlux]) === '0'
    && $unu("SELECT COUNT(*) FROM coupons WHERE import_batch = 'automatizare-{$aFlux}'") === '4');
$clicSters = $cerere('GET', '/automatizari/c/' . $tClic . '/' . NewsletterService::semneaza('automatizare|c|' . $tClic . '|' . $dest) . '?u=' . rawurlencode($dest));
$verifica('un link dintr-un email al unei automatizări șterse duce tot unde trebuie', $clicSters['cod'] === 302 && $clicSters['location'] === $dest);
// Rolurile: administratorul de emailuri da; cel de magazin nu.
$parolaRol = $parolaAdmin;
$r = $cerere('POST', '/admin/login', $jarEmailuri, ['email' => 'emailuri@exemplu.ro', 'password' => $parolaRol]);
$verifica('„Administrator email-uri”: lista automatizărilor și editorul (același drept ca newsletterele)', $cerere('GET', '/admin/automatizari', $jarEmailuri)['cod'] === 200
    && $cerere('GET', '/admin/automatizari/' . $idNou, $jarEmailuri)['cod'] === 200);
// Codul de reducere face cupoane adevărate: „Administrator email-uri” (fără Cupoane) nu-l poate adăuga sau schimba.
$edEmailuri = $cerere('GET', '/admin/automatizari/' . $idNou, $jarEmailuri);
$csrfEmailuri = $jeton($edEmailuri['corp']);
$pasiInainteCod = $unu('SELECT COUNT(*) FROM automatizari_pasi WHERE automatizare_id = :a', ['a' => $idNou]);
$fluxCod = $fluxBun;
// Fără <script> în nume: garda rolurilor parțiale (codul activ, docs/SECURITATE.md, N1) l-ar refuza oricum.
$fluxCod['nume'] = 'Bun venit cu cod';
$fluxCod['pasi'][] = ['cheie' => 'pcod', 'tip' => 'cod_reducere', 'setari' => ['tip' => 'percent', 'valoare' => 90, 'zile' => 365]];
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/salveaza', $jarEmailuri, ['_csrf' => $csrfEmailuri, 'flux' => json_encode($fluxCod)]);
$verifica('„Administrator email-uri”: un pas „Cod unic de reducere” nou e refuzat (403), nimic salvat; editorul știe (poate_cupoane false)',
    $r['cod'] === 403 && $unu('SELECT COUNT(*) FROM automatizari_pasi WHERE automatizare_id = :a', ['a' => $idNou]) === $pasiInainteCod
    && str_contains($edEmailuri['corp'], '"poate_cupoane":false') && str_contains($editor['corp'], '"poate_cupoane":true'), $r['cod'] . ' ' . $r['corp']);
$r = $cerere('POST', '/admin/automatizari/' . $idNou . '/salveaza', $jarAdmin, ['_csrf' => $csrfEd, 'flux' => json_encode($fluxCod)]);
$verifica('administratorul general adaugă pasul „Cod unic de reducere”', $r['cod'] === 200
    && $unu("SELECT COUNT(*) FROM automatizari_pasi WHERE automatizare_id = :a AND tip = 'cod_reducere'", ['a' => $idNou]) === '1', $r['corp']);
$fluxCodNume = $fluxCod;
$fluxCodNume['nume'] = 'Bun venit, salvat de emailuri';
$r1 = $cerere('POST', '/admin/automatizari/' . $idNou . '/salveaza', $jarEmailuri, ['_csrf' => $csrfEmailuri, 'flux' => json_encode($fluxCodNume)]);
$fluxCodMare = $fluxCod;
$fluxCodMare['pasi'][count($fluxCodMare['pasi']) - 1]['setari']['tip'] = 'fixed';
$fluxCodMare['pasi'][count($fluxCodMare['pasi']) - 1]['setari']['valoare'] = 10000;
$r2 = $cerere('POST', '/admin/automatizari/' . $idNou . '/salveaza', $jarEmailuri, ['_csrf' => $csrfEmailuri, 'flux' => json_encode($fluxCodMare)]);
$fluxFaraCod = $fluxBun;
$fluxFaraCod['nume'] = 'Bun venit fără cod';
$r3 = $cerere('POST', '/admin/automatizari/' . $idNou . '/salveaza', $jarEmailuri, ['_csrf' => $csrfEmailuri, 'flux' => json_encode($fluxFaraCod)]);
$verifica('„Administrator email-uri”: salvează fluxul cu pasul de cod neschimbat (200), nu-i poate schimba valoarea (403), îl poate șterge (200)',
    $r1['cod'] === 200 && $r2['cod'] === 403 && $r3['cod'] === 200
    && $unu("SELECT COUNT(*) FROM automatizari_pasi WHERE automatizare_id = :a AND tip = 'cod_reducere'", ['a' => $idNou]) === '0',
    $r1['cod'] . ' ' . $r2['cod'] . ' ' . $r3['cod'] . ' ' . $r1['corp']);
$r = $cerere('POST', '/admin/login', $jarMagazin, ['email' => 'magazin@exemplu.ro', 'password' => $parolaRol]);
$rm = $cerere('GET', '/admin/automatizari', $jarMagazin);
$rmJson = $cerere('POST', '/admin/automatizari/' . $idNou . '/salveaza', $jarMagazin, ['_csrf' => $csrfEd, 'flux' => json_encode($fluxBun)]);
$verifica('„Administrator magazin”: trimis la pagina lui, salvarea JSON refuzată (403)', $rm['cod'] === 302 && !str_contains($rm['location'], '/admin/automatizari')
    && $rmJson['cod'] === 403, $rm['cod'] . ' ' . $rm['location'] . ' ' . $rmJson['cod']);
$verifica('nelogat: lista trimite la login, salvarea JSON dă 401', $cerere('GET', '/admin/automatizari')['location'] === '/admin/login'
    && $cerere('POST', '/admin/automatizari/' . $idNou . '/salveaza', null, ['flux' => '{}'])['cod'] === 401);

// ── G3. Statisticile unei automatizări (3 dec 2026): GET /admin/automatizari/{id}/statistici ────────────────────────────
$scrie('');
$scrie('== G3. Statisticile unei automatizări');
// Un flux oprit (nimic nu se mișcă în testele de după), cu rulări și trimiteri scrise direct: cinci oameni inventați.
$aStat = $automatizare('abonat_confirmat', ['lista_id' => 0], [
    ['cheie' => 's1', 'tip' => 'cod_reducere', 'setari' => ['tip' => 'percent', 'valoare' => 10, 'zile' => 14, 'prefix' => 'STAT']],
    ['cheie' => 's2', 'tip' => 'email', 'setari' => ['email' => 'e1']],
    ['cheie' => 's3', 'tip' => 'asteapta', 'setari' => ['cat' => 2, 'unitate' => 'zile']],
    ['cheie' => 's4', 'tip' => 'email', 'setari' => ['email' => 'e2']],
], ['e1' => ['Bun venit statistici', 'Salut, {{prenume}}!'], 'e2' => ['A doua amintire', 'Încă un email.']], false, 'Statistici <de> test & „probă”');
Flux::schimbaStarea($db, $aStat, 'oprita');
$pasiStat = Flux::pasi($db, $aStat);
$e1 = (int) $pasiStat['s2']['setari']['email_id'];
$e2 = (int) $pasiStat['s4']['setari']['email_id'];
$abonatFaraUrm = $abonat('elena.stat@exemplu.ro', 'active', [], 1, 'Elena Exemplu');
$rulareStat = static function (string $email, string $stare, ?string $pas, string $intrata, ?string $motiv = null, ?int $abonatId = null, bool $cuCod = false)
    use ($db, $aStat): int {
    $db->prepare('INSERT INTO automatizari_rulari (automatizare_id, cheie_unica, email, abonat_id, context_json, stare, pas_curent, urmatoarea_la,
            motiv_iesire, intrata_la, terminata_la) VALUES (:a, :c, :e, :ab, :ctx, :s, :p, :u, :m, :i, :t)')
        ->execute(['a' => $aStat, 'c' => hash('sha256', 'stat|' . $email), 'e' => $email, 'ab' => $abonatId, 'ctx' => '{}', 's' => $stare, 'p' => $pas,
            'u' => '2030-01-01 00:00:00', 'm' => $motiv, 'i' => $intrata, 't' => in_array($stare, ['terminata', 'iesita'], true) ? $intrata : null]);
    $rid = (int) $db->lastInsertId();
    if ($cuCod) {
        $cod = CoduriReducere::genereaza($db, (array) Flux::citeste($db, $aStat), ['id' => $rid], 's1', ['tip' => 'percent', 'valoare' => 10, 'zile' => 14, 'prefix' => 'STAT']);
        Rulari::salveazaContext($db, $rid, ['cod_reducere' => $cod]);
    }
    return $rid;
};
$trimitereStat = static function (int $rid, string $pas, int $emailId, string $stare, ?string $deschis = null, ?string $clic = null, ?int $abonatId = null)
    use ($db, $aStat): void {
    $db->prepare('INSERT INTO automatizari_trimiteri (rulare_id, automatizare_id, pas_cheie, email_id, abonat_id, stare, incercari, trimis_la, deschis_la,
            deschideri, clic_la, clicuri, created_at) VALUES (:r, :a, :p, :e, :ab, :s, 1, :t, :d, :nd, :c, :nc, :cr)')
        ->execute(['r' => $rid, 'a' => $aStat, 'p' => $pas, 'e' => $emailId, 'ab' => $abonatId, 's' => $stare, 't' => '2026-12-01 10:00:00', 'd' => $deschis,
            'nd' => $deschis !== null ? 2 : 0, 'c' => $clic, 'nc' => $clic !== null ? 1 : 0, 'cr' => '2026-12-01 10:00:00']);
};
$rAna = $rulareStat('ana.stat@exemplu.ro', 'activa', 's3', '2026-12-01 09:00:00', null, null, true);
$trimitereStat($rAna, 's2', $e1, 'sent', '2026-12-01 11:15:00', '2026-12-01 11:20:00');
$rBogdan = $rulareStat('bogdan.stat@exemplu.ro', 'terminata', null, '2026-12-01 09:10:00', 'terminat', null, true);
$trimitereStat($rBogdan, 's2', $e1, 'sent');
$trimitereStat($rBogdan, 's4', $e2, 'sent', '2026-12-03 08:05:00');
$rCristi = $rulareStat('cristi.stat@exemplu.ro', 'iesita', 's4', '2026-12-01 09:20:00', 'neabonat');
$trimitereStat($rCristi, 's2', $e1, 'sent');
$trimitereStat($rCristi, 's4', $e2, 'failed');
$rDan = $rulareStat('dan&<i>stat</i>@exemplu.ro', 'activa', 's3', '2026-12-01 09:30:00');
$trimitereStat($rDan, 's2', $e1, 'sent');
$rElena = $rulareStat('elena.stat@exemplu.ro', 'in_lucru', 's3', '2026-12-01 09:40:00', null, $abonatFaraUrm);
$trimitereStat($rElena, 's2', $e1, 'sent', null, null, $abonatFaraUrm);
$codAna = (string) (json_decode($unu('SELECT context_json FROM automatizari_rulari WHERE id = :id', ['id' => $rAna]), true)['cod_reducere']['cod'] ?? '');
$codBogdan = (string) (json_decode($unu('SELECT context_json FROM automatizari_rulari WHERE id = :id', ['id' => $rBogdan]), true)['cod_reducere']['cod'] ?? '');
// Codul Anei a fost folosit la o comandă (ca la plasare: SiteController::checkoutSubmit pune used_at).
$db->prepare('UPDATE coupons SET used_at = :u WHERE code = :c')->execute(['u' => '2026-12-02 18:30:00', 'c' => $codAna]);
// Rândurile unui tabel din pagină (text simplu, fără etichete, spațiile strânse).
$randuriTabel = static function (string $html, string $idTabel): array {
    if (preg_match('~<table[^>]*id="' . preg_quote($idTabel, '~') . '".*?<tbody>(.*?)</tbody>~s', $html, $m) !== 1) {
        return [];
    }
    preg_match_all('~<tr\b[^>]*>(.*?)</tr>~s', $m[1], $randuri);
    return array_map(static fn (string $r): string => trim((string) preg_replace('/\s+/u', ' ',
        html_entity_decode(strip_tags((string) preg_replace('~<(span|/t[dh])\b~', ' <$1', $r)), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), $randuri[1]);
};
$valoareCard = static fn (string $html, string $idCard): string => preg_match('~id="' . preg_quote($idCard, '~')
    . '">\s*<span class="adm-card__titlu">[^<]*</span>\s*<span class="adm-card__valoare">([^<]*)</span>(?:\s*<span class="adm-card__detaliu">([^<]*)</span>)?~', $html, $m) === 1
    ? trim($m[1] . ' | ' . ($m[2] ?? '')) : '';
$cuEmail = static fn (array $randuri, string $email): string => (string) (array_values(array_filter($randuri, static fn (string $r): bool => str_contains($r, $email)))[0] ?? '');

$lista = $cerere('GET', '/admin/automatizari', $jarAdmin);
$verifica('lista: butonul „Statistici” pe fiecare rând (lângă Editează), spre pagina automatizării', $lista['cod'] === 200
    && preg_match('~<a class="btn" href="/admin/automatizari/' . $aStat . '">Editează</a>\s*<a class="btn btn-secondary" href="/admin/automatizari/' . $aStat
        . '/statistici"\s+aria-label="Statistici: Statistici &lt;de&gt; test &amp; „probă”">Statistici</a>~u', $lista['corp']) === 1
    && preg_match_all('~href="/admin/automatizari/\d+/statistici"~', $lista['corp']) === (int) $unu('SELECT COUNT(*) FROM automatizari'), (string) $lista['cod']);
$verifica('editorul: „Statistici” în bara de sus', str_contains($cerere('GET', '/admin/automatizari/' . $aStat, $jarAdmin)['corp'],
    'id="af-statistici" href="/admin/automatizari/' . $aStat . '/statistici">Statistici</a>'));
$st = $cerere('GET', '/admin/automatizari/' . $aStat . '/statistici', $jarAdmin);
$verifica('pagina: 200 pentru administrator, antetul (numele scăpat, Oprită, declanșatorul, ← Automatizări, Editează)', $st['cod'] === 200
    && str_contains($st['corp'], 'Statistici &lt;de&gt; test &amp; „probă”') && !str_contains($st['corp'], 'Statistici <de> test')
    && str_contains($st['corp'], '<span class="adm-stare adm-stare--oprit">Oprită</span>') && str_contains($st['corp'], 'Pornește când: <strong>Abonat nou (confirmat)</strong>')
    && str_contains($st['corp'], 'href="/admin/automatizari">← Automatizări</a>') && str_contains($st['corp'], 'href="/admin/automatizari/' . $aStat . '">Editează</a>'),
    (string) $st['cod']);
$carduri = [];
foreach (['intrate', 'in-procesare', 'iesite', 'trimise', 'deschise', 'clicuri', 'coduri', 'coduri-folosite'] as $c) {
    $carduri[$c] = $valoareCard($st['corp'], 'aut-stat-' . $c);
}
$verifica('cifrele: 5 intrate, 3 în procesare, 2 ieșite, 6 emailuri trimise (1 eșuat), 2 deschise (33%), 1 clic (17%), 2 coduri generate, 1 folosit (50%)',
    $carduri === ['intrate' => '5 |', 'in-procesare' => '3 |', 'iesite' => '2 |', 'trimise' => '6 | eșuate: 1', 'deschise' => '2 | 33% din trimise',
        'clicuri' => '1 | 17% din trimise', 'coduri' => '2 |', 'coduri-folosite' => '1 | 50% din generate, la o comandă plasată'], json_encode($carduri, JSON_UNESCAPED_UNICODE));
$pePas = $randuriTabel($st['corp'], 'aut-stat-emailuri');
$verifica('emailurile pe pași, în ordinea fluxului: trimise, eșuate, deschise și clicuri (cu procentele)', $pePas === [
    'Bun venit statistici Subiect: Bun venit statistici 5 0 1 20% 1 20%',
    'A doua amintire Subiect: A doua amintire 1 1 1 100% 0 0%'], json_encode($pePas, JSON_UNESCAPED_UNICODE));
$oameni = $randuriTabel($st['corp'], 'aut-stat-oameni');
$verifica('oamenii: câte un rând pe rulare, cei mai noi primii', count($oameni) === 5 && str_contains($oameni[0], 'elena.stat@exemplu.ro')
    && str_contains($oameni[4], 'ana.stat@exemplu.ro'), json_encode($oameni, JSON_UNESCAPED_UNICODE));
$verifica('rândul Anei: în procesare la „Așteaptă 2 zile”, 1 email, deschis și clic cu ora, codul folosit',
    str_contains($cuEmail($oameni, 'ana.stat'), 'În procesare la pasul: Așteaptă 2 zile 1 da 01.12.2026 11:15 da 01.12.2026 11:20 ' . $codAna . ' folosit 02.12.2026 18:30'),
    $cuEmail($oameni, 'ana.stat'));
$verifica('rândul lui Bogdan: terminat, 2 emailuri, deschis (al doilea), fără clic, codul nefolosit',
    str_contains($cuEmail($oameni, 'bogdan.stat'), 'Terminat 01.12.2026 09:10 2 da 03.12.2026 08:05 nu ' . $codBogdan . ' nefolosit'), $cuEmail($oameni, 'bogdan.stat'));
$verifica('rândul lui Cristi: ieșit, cu motivul pe românește; fără cod', str_contains($cuEmail($oameni, 'cristi.stat'),
    'Ieșit nu mai e abonat (dezabonat, respins sau șters), 01.12.2026 09:20 1 nu nu —'), $cuEmail($oameni, 'cristi.stat'));
$verifica('rândul Elenei (a refuzat urmărirea): „nu se știe” în loc de „nu”', str_contains($cuEmail($oameni, 'elena.stat'), '1 nu se știe nu se știe'),
    $cuEmail($oameni, 'elena.stat'));
$verifica('adresa cu caractere speciale apare scăpată (fără <i> în pagină)', str_contains($st['corp'], 'dan&amp;&lt;i&gt;stat&lt;/i&gt;<wbr>@exemplu.ro')
    && !str_contains($st['corp'], '<i>stat</i>'));
$verifica('nota de sub tabel: „deschis” nu se poate ști pentru toată lumea (refuzul urmăririi, Apple Mail), cifrele sunt un minim',
    (bool) preg_match('~id="aut-stat-nota-deschis">„Deschis” nu se poate ști pentru toată lumea:.*refuzat urmărirea.*minim.*Apple Mail~su', $st['corp']));
$verifica('tab-urile filtrelor, cu numerele: Toți 5, Au deschis 2, N-au deschis 3, Au dat clic 1, În procesare 3, Ieșiți 2',
    (bool) preg_match('~Toți</span>\s*<span class="adm-numar">5</span>.*Au deschis</span>\s*<span class="adm-numar">2</span>.*N-au deschis</span>\s*<span class="adm-numar">3</span>'
        . '.*Au dat clic</span>\s*<span class="adm-numar">1</span>.*În procesare</span>\s*<span class="adm-numar">3</span>.*Ieșiți</span>\s*<span class="adm-numar">2</span>~su', $st['corp']));
$filtrat = static function (string $parametri) use ($cerere, $jarAdmin, $aStat, $randuriTabel): array {
    $r = $cerere('GET', '/admin/automatizari/' . $aStat . '/statistici?' . $parametri, $jarAdmin);
    return $r['cod'] === 200 ? array_map(static fn (string $rand): string => (string) strtok($rand, ' '), $randuriTabel($r['corp'], 'aut-stat-oameni')) : ['cod ' . $r['cod']];
};
$fDeschis = $filtrat('filtru=deschis');
$fNedeschis = $filtrat('filtru=nedeschis');
$fClic = $filtrat('filtru=clic');
$fProcesare = $filtrat('filtru=in_procesare');
$fIesiti = $filtrat('filtru=iesiti');
$verifica('filtrele: deschis (Bogdan, Ana), nedeschis (Elena, Dan, Cristi), clic (Ana), în procesare, ieșiți',
    $fDeschis === ['bogdan.stat@exemplu.ro', 'ana.stat@exemplu.ro'] && $fNedeschis === ['elena.stat@exemplu.ro', 'dan&<i>stat</i>@exemplu.ro', 'cristi.stat@exemplu.ro']
    && $fClic === ['ana.stat@exemplu.ro'] && $fProcesare === ['elena.stat@exemplu.ro', 'dan&<i>stat</i>@exemplu.ro', 'ana.stat@exemplu.ro']
    && $fIesiti === ['cristi.stat@exemplu.ro', 'bogdan.stat@exemplu.ro'], json_encode([$fDeschis, $fNedeschis, $fClic, $fProcesare, $fIesiti], JSON_UNESCAPED_UNICODE));
$fCautare = $filtrat('q=bogdan');
$fCautareDeschis = $filtrat('q=STAT%40exemplu&filtru=nedeschis');
$fProcent = $filtrat('q=%25');
$fNecunoscut = $filtrat('filtru=altceva&pagina=abc');
$verifica('căutarea după adresă (q), cu filtrul păstrat; „%” e o literă, nu un șablon; un filtru necunoscut = toți',
    $fCautare === ['bogdan.stat@exemplu.ro'] && $fCautareDeschis === ['elena.stat@exemplu.ro', 'cristi.stat@exemplu.ro'] && $fProcent === []
    && count($fNecunoscut) === 5, json_encode([$fCautare, $fCautareDeschis, $fProcent, $fNecunoscut], JSON_UNESCAPED_UNICODE));
// 50 pe pagină: încă 50 de rulări terminate (mai noi), deci a doua pagină are cele cinci de mai sus.
for ($i = 1; $i <= 50; $i++) {
    $rulareStat('pagina' . $i . '.stat@exemplu.ro', 'terminata', null, '2026-12-02 10:00:00', 'terminat');
}
$p1 = $cerere('GET', '/admin/automatizari/' . $aStat . '/statistici', $jarAdmin);
$p2 = $filtrat('pagina=2');
$verifica('paginarea: 50 pe pagină, „Pagina 1 din 2 (55 oameni)”, „Înainte →”; pagina 2 are cele 5 mai vechi', count($randuriTabel($p1['corp'], 'aut-stat-oameni')) === 50
    && str_contains($p1['corp'], 'Pagina 1 din 2 (55 oameni)') && str_contains($p1['corp'], 'href="/admin/automatizari/' . $aStat . '/statistici?pagina=2">Înainte →</a>')
    && count($p2) === 5 && $p2[4] === 'ana.stat@exemplu.ro', json_encode($p2, JSON_UNESCAPED_UNICODE));
$verifica('o automatizare necunoscută: 404 (și un id care nu e număr)', $cerere('GET', '/admin/automatizari/999999/statistici', $jarAdmin)['cod'] === 404
    && $cerere('GET', '/admin/automatizari/abc/statistici', $jarAdmin)['cod'] === 404);
$verifica('o automatizare fără nimeni: cifrele 0, stările goale, fără carduri de coduri', (static function () use ($cerere, $jarAdmin, $idCopie, $valoareCard): bool {
    $r = $cerere('GET', '/admin/automatizari/' . $idCopie . '/statistici', $jarAdmin);
    return $r['cod'] === 200 && $valoareCard($r['corp'], 'aut-stat-intrate') === '0 |' && $valoareCard($r['corp'], 'aut-stat-deschise') === '0 |'
        && str_contains($r['corp'], 'Nimeni n-a intrat încă în această automatizare.') && !str_contains($r['corp'], 'id="aut-stat-coduri"');
})());
$rEm = $cerere('GET', '/admin/automatizari/' . $aStat . '/statistici', $jarEmailuri);
$rMag = $cerere('GET', '/admin/automatizari/' . $aStat . '/statistici', $jarMagazin);
$verifica('rolurile: „Administrator email-uri” vede pagina; „Administrator magazin” e trimis la pagina lui; nelogat → login', $rEm['cod'] === 200
    && str_contains($rEm['corp'], 'id="aut-stat-oameni"') && $rMag['cod'] === 302 && !str_contains($rMag['location'], '/admin/automatizari')
    && $cerere('GET', '/admin/automatizari/' . $aStat . '/statistici')['location'] === '/admin/login', $rEm['cod'] . ' ' . $rMag['cod'] . ' ' . $rMag['location']);
// Fluxul de statistici pleacă (cu cupoanele și abonatul lui), ca testele de după să nu-l vadă.
Flux::sterge($db, $aStat);
$db->prepare('DELETE FROM coupons WHERE import_batch = :l')->execute(['l' => 'automatizare-' . $aStat]);
$db->prepare('DELETE FROM newsletter_list_subscribers WHERE subscriber_id = :s')->execute(['s' => $abonatFaraUrm]);
$db->prepare('DELETE FROM newsletter_subscribers WHERE id = :s')->execute(['s' => $abonatFaraUrm]);

// ── A2–K. Emailurile de serviciu: membri, donații, conturi (tools/dev/lib/test-automatizari-servicii.php) ─────────────
require __DIR__ . '/lib/test-automatizari-servicii.php';

// ── W. Pista J: site-ul mutat de pe MailPoet și WooCommerce (tools/dev/lib/test-automatizari-wc.php) ──────────────────
require __DIR__ . '/lib/test-automatizari-wc.php';

// ── H. Chromium ─────────────────────────────────────────────────────────────────────────────────────────────────────
if (!$faraBrowser) {
    $scrie('');
    $scrie('== H. Chromium (tools/dev/automatizari-browser.cjs)');
    $iesireB = [];
    // O ciornă goală pentru declanșatorii membrilor (grupul „Membri” din lista declanșatorilor).
    $idMembriB = Flux::creeaza($db, 'Browser membri', 'abonat_confirmat', [], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'zile']]]);
    // Și una pentru bifa „Doar adresele abonate prima dată”.
    $idNoiB = Flux::creeaza($db, 'Bun venit abonaților noi', 'abonat_confirmat', ['lista_id' => 0],
        [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'zile']]]);
    // Și una cu pasul „Cod unic de reducere” (numele și „?” de lângă titlul panoului).
    $idCodB = Flux::creeaza($db, 'Cod unic abonaților noi', 'abonat_confirmat', ['lista_id' => 0, 'doar_noi' => true],
        [['cheie' => 'p1', 'tip' => 'cod_reducere', 'setari' => ['tip' => 'percent', 'valoare' => 10, 'zile' => 14]],
            ['cheie' => 'p2', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'zile']],
            ['cheie' => 'p3', 'tip' => 'daca', 'setari' => ['conditie' => 'a_folosit_codul'], 'da' => [], 'nu' => []]]);
    // Și una cu „A folosit codul de reducere” fără pasul codului înainte (avertismentul; condiția ascunsă la serviciu).
    $idFaraCodB = Flux::creeaza($db, 'Condiția codului fără cod', 'abonat_confirmat', ['lista_id' => 0],
        [['cheie' => 'p1', 'tip' => 'daca', 'setari' => ['conditie' => 'a_folosit_codul'], 'da' => [], 'nu' => []]]);
    exec('node ' . escapeshellarg(__DIR__ . '/automatizari-browser.cjs') . ' ' . escapeshellarg($baza) . ' ' . escapeshellarg($parolaAdmin) . ' '
        . escapeshellarg((string) $idCopie) . ' ' . escapeshellarg($dosarDev . '/automatizari') . ' ' . escapeshellarg((string) $idMembriB) . ' '
        . escapeshellarg((string) $idNoiB) . ' ' . escapeshellarg((string) $idCodB) . ' ' . escapeshellarg((string) $idFaraCodB) . ' 2>&1', $iesireB, $codB);
    $rezB = json_decode((string) end($iesireB), true);
    if (!is_array($rezB)) {
        $verifica('scriptul din browser a rulat', false, implode("\n", array_slice($iesireB, -15)));
    } else {
        foreach ((array) ($rezB['verificari'] ?? []) as [$eticheta, $ok, $detalii]) {
            $verifica((string) $eticheta, (bool) $ok, (string) $detalii);
        }
        $pasiDupa = Flux::pasi($db, $idCopie);
        $verifica('după „Salvează” din browser: pasul „Așteaptă” adăugat din „+” e în bază', count(array_filter($pasiDupa, static fn (array $p): bool => $p['tip'] === 'asteapta')) >= 2,
            json_encode(array_column($pasiDupa, 'tip')));
        $membriB = Flux::citeste($db, $idMembriB);
        $verifica('după „Salvează” din browser: declanșatorul „Cotizația expiră curând” cu 21 de zile și reintrarea forțată, în bază',
            ($membriB['declansator'] ?? '') === 'cotizatie_expira' && (int) ($membriB['setari']['zile'] ?? 0) === 21 && (int) ($membriB['permite_reintrarea'] ?? 0) === 1,
            json_encode([$membriB['declansator'] ?? null, $membriB['setari'] ?? null, $membriB['permite_reintrarea'] ?? null]));
        $noiB = Flux::citeste($db, $idNoiB);
        $verifica('după „Salvează” din browser: „Abonat nou (confirmat)” cu „doar abonați noi” în bază', ($noiB['setari'] ?? null) === ['liste' => [], 'doar_noi' => true],
            json_encode($noiB['setari'] ?? null));
    }
}

// ── I. Curățenia ────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== I. Curățenia');
$puneLaLoc();
$verifica('baza pusă la loc: CHECKSUM TABLE identic pe fiecare tabel', $sumeBaza() === $sumeInainte,
    implode(', ', array_keys(array_diff_assoc($sumeBaza(), $sumeInainte))));
$verifica('licența „toate” la loc (automatizari pornit)', Plugins::activ('automatizari'));
$erori = is_file($fisierErori) ? (string) file_get_contents($fisierErori, false, null, $pozitieErori) : '';
$verifica('jurnalul PHP: niciun Warning, Notice sau Fatal nou', preg_match('/PHP (Warning|Notice|Fatal|Parse)/', $erori) !== 1, mb_substr($erori, 0, 1200));

$scrie('');
$scrie('Rezultat: ' . $trecute . ' trecute, ' . $esuate . ' eșuate. Raport: ' . $fisierRaport);
exit($esuate === 0 ? 0 : 1);
