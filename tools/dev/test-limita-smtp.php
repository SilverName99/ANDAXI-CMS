<?php

declare(strict_types=1);

/**
 * Poarta G-limita-smtp: limita zilnică a emailurilor trimise prin SMTP (30 nov 2026; App\Support\LimitaSmtp, migrarea
 * nucleu/0083, docs/PLUGINURI.md, „Limita zilnică a SMTP-ului”), pe baza de test cu datele demo, cu un server SMTP fals
 * (un proces PHP pe 127.0.0.1 care scrie fiecare mesaj într-un fișier; niciun email adevărat) și serverul de dezvoltare
 * pentru paginile adminului:
 *
 *   tools/dev/php.sh tools/dev/test-limita-smtp.php
 *
 * A. Regulile, fără SMTP: limita din .env (110 implicit, 0 = fără limită, o valoare greșită = 110), când se aplică (doar
 *    „smtp” cu server; nu SendGrid, nu rezerva mail(), nu copia de verificare), ziua în ora României (și cu fusul PHP pe UTC,
 *    vara și iarna), numărarea, rezervarea condiționată, eliberarea, trecerea la ziua următoare, ștergerea rândurilor de peste
 *    60 de zile, estimarea din builder, o bază fără tabel (nimic nu se oprește), 8 procese care se bat pe ultimele locuri
 *    (exact 110, niciunul în plus), BugetTrimitere::rezerva / elibereaza.
 * B. Cap-coadă, prin SMTP-ul fals: 7 emailuri obișnuite, apoi un newsletter la 150 de abonați: azi pleacă 103 (110 − 7),
 *    campania rămâne „în curs” (nu „Oprit”), nimic „eșuat” sau „pending”; emailurile obișnuite pleacă și peste limită (și se
 *    numără); cronul din aceeași zi nu trimite nimic; adminul: „Azi: N din 110 emailuri (limita zilnică pentru SMTP)”,
 *    „continuă mâine” în listă, estimarea din pasul „Trimite”, „Trimite acum” cu limita atinsă; a doua zi, două curse
 *    ale cronului adevărat (`--seconds=240`) în același timp: restul pleacă o singură dată fiecăruia; emailurile
 *    automatizărilor și emailul clasic de coș abandonat se opresc și continuă la fel. „Anunță-mă” pleacă și cu ziua plină și se
 *    numără, fără loc rezervat; o rulare oprită la un email nu oprește trecerea (rămâne neatinsă, și cu lotul plin de ele).
 *    Un coș al cărui email eșuează: cel mult 3 încercări (3 locuri), apoi nu se mai ia; două rulări suprapuse ale cronului de coș
 *    (un SMTP lent): una iese „ruleaza_deja”, deci nici a patra încercare, nici emailul de două ori. În cronul newsletterului
 *    automatizările trec înaintea campaniilor: își iau primele locurile zilei și bugetul rulării (`--per-run`). Emailurile de
 *    serviciu ale automatizărilor (membri, donații, conturi; și către neabonați) au același drum: se opresc la limită (cu locul
 *    rezervat, numărate o dată), așteaptă la pasul lor și pleacă a doua zi o singură dată; cu ziua plină nu se mai iau în lot;
 *    o trimitere deja „unknown” nu se retrimite, iar locul ei se dă înapoi; scanarea lor din cron („Cotizația expiră”) nu
 *    strică ordinea dinaintea campaniilor și bugetul `--per-run`.
 * C. Fără efect în rest: rezerva mail() (SMTP fără server), SMTP_LIMITA_ZILNICA=0 și SendGrid trimit ca înainte, fără
 *    numărătoare; adminul fără rândul limitei.
 * D. Curățenia: toată baza pusă la loc (CHECKSUM TABLE), serverul SMTP fals oprit (după PID), fișierele lui și emailurile
 *    capturate șterse; jurnalul PHP fără avertismente noi.
 *
 * Raportul: $CMS_DEV_DIR/test-limita-smtp-raport.txt. Cod de ieșire 0 doar dacă totul a trecut. Doar date inventate
 * (adrese @exemplu.ro).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
require_once $radacina . '/bootstrap.php';
require_once __DIR__ . '/lib/salvari-admin.php';

use App\Support\Automatizari\Flux;
use App\Support\Automatizari\Motor;
use App\Support\Automatizari\Rulari;
use App\Support\BugetTrimitere;
use App\Support\Database;
use App\Support\EmailAutomation;
use App\Support\LimitaSmtp;
use App\Support\NewsletterService;
use App\Support\OrderMailer;
use App\Support\Paths;
use App\Support\Settings;

$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$fisierRaport = $dosarDev . '/test-limita-smtp-raport.txt';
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
$scrie('Test limita zilnică a SMTP-ului ANDAXI-CMS — ' . date('Y-m-d H:i:s') . ', PHP ' . PHP_VERSION);

// ── Serverul de dezvoltare și baza ───────────────────────────────────────────────────────────────────────────────────
$port = (int) (getenv('CMS_DEV_PORT') ?: '8701');
$baza = 'http://127.0.0.1:' . $port;
$cerere = static function (string $metoda, string $cale, ?string $jar = null, array $date = []) use ($baza): array {
    $primite = [];
    $c = curl_init($baza . $cale);
    curl_setopt_array($c, [
        CURLOPT_CUSTOMREQUEST => $metoda, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOPROXY => '*',
        CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) test-limita-smtp'],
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
if (!$db instanceof PDO || (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'email_trimise_zilnic'")->fetchColumn() !== 1) {
    $scrie('EROARE: baza de test nu are migrarea nucleu/0083; rulează întâi tools/dev/instaleaza.sh');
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
    foreach ($db->query('CHECKSUM TABLE ' . $lista)->fetchAll(PDO::FETCH_NUM) as $r) {
        $sume[(string) $r[0]] = (string) $r[1];
    }
    return $sume;
};
$instantaneu = salvari_instantaneu($db, $tabeleBaza);
$sumeInainte = $sumeBaza();
$sesiuniInainte = glob(Paths::stocare('sessions') . '/sess_*') ?: [];
$dosarMail = $dosarDev . '/mail';
@mkdir($dosarMail, 0775, true);
$mailInainte = glob($dosarMail . '/*.eml') ?: [];
$fisierErori = $dosarDev . '/php-erori.log';
$pozitieErori = is_file($fisierErori) ? (int) filesize($fisierErori) : 0;
$parolaAdmin = trim((string) @file_get_contents($dosarDev . '/admin-parola.txt'));
$adminEmail = (string) (getenv('CMS_DEV_ADMIN_EMAIL') ?: 'admin@exemplu.ro');
$jarAdmin = $dosarDev . '/test-limita-smtp-admin-' . getmypid() . '.txt';
$dosarLucru = $dosarDev . '/test-limita-smtp-' . getmypid();
$dosarSmtp = $dosarLucru . '/smtp';
@mkdir($dosarSmtp, 0775, true);
$procesSmtp = null;
$fisierLimitaEnv = LimitaSmtp::CHEIE_ENV;

$puneLimita = static function (?string $valoare) use ($fisierLimitaEnv): void {
    // Env::get citește întâi $_ENV, apoi getenv(); procesele pornite de aici (cronul, concurenții) moștenesc getenv().
    unset($_ENV[$fisierLimitaEnv]);
    putenv($valoare === null ? $fisierLimitaEnv : $fisierLimitaEnv . '=' . $valoare);
};
$stergeDosar = static function (string $dosar) use (&$stergeDosar): void {
    foreach (glob($dosar . '/*') ?: [] as $f) {
        is_dir($f) ? $stergeDosar($f) : @unlink($f);
    }
    @rmdir($dosar);
};
$puneLaLoc = static function () use ($db, $tabeleBaza, $instantaneu, $jarAdmin, $sesiuniInainte, $amPornitServerul, $radacina, $dosarMail,
    $mailInainte, &$procesSmtp, $dosarLucru, $stergeDosar, $puneLimita): void {
    LimitaSmtp::fixeazaCeas(null);
    $puneLimita(null);
    putenv('SITE_COPIE_VERIFICARE');
    unset($_ENV['SITE_COPIE_VERIFICARE']);
    if (is_resource($procesSmtp)) {
        // Oprit după PID-ul lui (proc_terminate trimite SIGTERM doar procesului pornit de noi).
        proc_terminate($procesSmtp);
        proc_close($procesSmtp);
        $procesSmtp = null;
    }
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
    salvari_pune_la_loc($db, $tabeleBaza, $instantaneu);
    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    foreach (array_diff(glob(Paths::stocare('sessions') . '/sess_*') ?: [], $sesiuniInainte) as $sesiune) {
        @unlink($sesiune);
    }
    foreach (array_diff(glob($dosarMail . '/*.eml') ?: [], $mailInainte) as $mail) {
        @unlink($mail);
    }
    @unlink($jarAdmin);
    $stergeDosar($dosarLucru);
    if ($amPornitServerul) {
        exec(escapeshellarg($radacina . '/tools/dev/server.sh') . ' --opreste >/dev/null 2>&1');
    }
};
$pusLaLoc = false;
register_shutdown_function(static function () use ($puneLaLoc, &$pusLaLoc): void {
    if (!$pusLaLoc) {
        $puneLaLoc();
    }
});

$setariBaza = Settings::all($db);
$smtpFara = array_merge($setariBaza, ['email_delivery_method' => 'smtp', 'smtp_host' => '', 'order_email_from_address' => 'magazin@exemplu.ro']);
$sendgrid = array_merge($setariBaza, ['email_delivery_method' => 'sendgrid', 'smtp_host' => '127.0.0.1', 'sendgrid_api_key' => 'cheie-de-test']);
$azi = static fn (): int => (int) $unu('SELECT trimise FROM email_trimise_zilnic WHERE zi = :zi', ['zi' => LimitaSmtp::zi()]);
$puneAzi = static function (int $trimise) use ($db): void {
    $db->prepare('INSERT INTO email_trimise_zilnic (zi, trimise) VALUES (:zi, :t) ON DUPLICATE KEY UPDATE trimise = VALUES(trimise)')
        ->execute(['zi' => LimitaSmtp::zi(), 't' => $trimise]);
};
/** „A doua zi”: rândul de azi devine al zilei de ieri (ziua de azi pornește de la zero, ca după miezul nopții). */
$treceZiua = static function () use ($db): void {
    $db->prepare('DELETE FROM email_trimise_zilnic WHERE zi = DATE_SUB(:zi, INTERVAL 1 DAY)')->execute(['zi' => LimitaSmtp::zi()]);
    $db->prepare('UPDATE email_trimise_zilnic SET zi = DATE_SUB(zi, INTERVAL 1 DAY) WHERE zi = :zi')->execute(['zi' => LimitaSmtp::zi()]);
};

// ── A. Regulile, fără SMTP ───────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== A. Regulile');
$puneLimita(null);
$cuServer = ['email_delivery_method' => 'smtp', 'smtp_host' => 'smtp.exemplu.ro'];
$verifica('A1 limita implicită 110; SMTP_LIMITA_ZILNICA=250 → 250; 0 → 0 (fără limită); „abc” sau „-5” → 110', (function () use ($puneLimita): bool {
    $r = [LimitaSmtp::limita()];
    foreach (['250', '0', 'abc', '-5'] as $v) {
        $puneLimita($v);
        $r[] = LimitaSmtp::limita();
    }
    $puneLimita(null);
    return $r === [110, 250, 0, 110, 110];
})());
$verifica('A2 se aplică doar la „smtp” cu server (și fără metodă salvată: implicit smtp); nu la SendGrid, nu la SMTP fără server (rezerva mail()), nu cu limita 0',
    LimitaSmtp::seAplica($cuServer) && LimitaSmtp::seAplica(['smtp_host' => 'smtp.exemplu.ro']) && LimitaSmtp::seAplica(['email_delivery_method' => ' SMTP ', 'smtp_host' => 'x'])
    && !LimitaSmtp::seAplica($sendgrid) && !LimitaSmtp::seAplica(['email_delivery_method' => 'smtp', 'smtp_host' => ' '])
    && !(function () use ($puneLimita, $cuServer): bool { $puneLimita('0'); $r = LimitaSmtp::seAplica($cuServer); $puneLimita(null); return $r; })());
putenv('SITE_COPIE_VERIFICARE=1');
$peCopie = LimitaSmtp::seAplica($cuServer);
putenv('SITE_COPIE_VERIFICARE');
$verifica('A2 nu pe copia de verificare (are limita ei de 100 pe zi)', $peCopie === false && LimitaSmtp::seAplica($cuServer));

$fusVechi = date_default_timezone_get();
date_default_timezone_set('UTC');
$zile = [];
foreach (['2031-01-15 23:59:59', '2031-01-15T22:00:05Z', '2031-01-15T21:59:59Z', '2031-07-15T20:59:59Z', '2031-07-15T21:00:01Z'] as $moment) {
    LimitaSmtp::fixeazaCeas($moment);
    $zile[] = LimitaSmtp::zi();
}
date_default_timezone_set($fusVechi);
$verifica('A3 ziua e a României, și cu fusul PHP pe UTC: 23:59:59 → aceeași zi; 22:00:05 UTC iarna (00:00:05) → ziua următoare; vara la 21:00 UTC',
    $zile === ['2031-01-15', '2031-01-16', '2031-01-15', '2031-07-15', '2031-07-16'], json_encode($zile));

// Numărătoarea pe o zi inventată (tabelul golit; baza se pune la loc la final).
$db->exec('DELETE FROM email_trimise_zilnic');
LimitaSmtp::fixeazaCeas('2031-01-15 12:00:00');
$puneLimita('5');
LimitaSmtp::numara($db, $cuServer);
LimitaSmtp::numara($db, $cuServer);
$r1 = LimitaSmtp::rezerva($db, $cuServer);
$r2 = LimitaSmtp::rezerva($db, $cuServer, 2);
$r3 = LimitaSmtp::rezerva($db, $cuServer);
$dupaPlin = $azi();
LimitaSmtp::numara($db, $cuServer);
$pestePlin = $azi();
$verifica('A4 numărare (+1 mereu), rezervare (1, apoi 2 deodată) până la limita 5, a șasea rezervare refuzată; un email obișnuit trece peste (6)',
    $r1 === '2031-01-15' && $r2 === '2031-01-15' && $r3 === false && $dupaPlin === 5 && $pestePlin === 6);
LimitaSmtp::elibereaza($db, '2031-01-15', 3);
$dupaEliberare = $azi();
$r4 = LimitaSmtp::rezerva($db, $cuServer, 3);
$r5 = LimitaSmtp::rezerva($db, $cuServer, 2);
$verifica('A4 eliberarea dă locurile înapoi (6 − 3 = 3); 3 deodată nu încap în 2 libere (nimic luat), 2 da',
    $dupaEliberare === 3 && $r4 === false && $r5 === '2031-01-15' && $azi() === 5);
LimitaSmtp::fixeazaCeas('2031-01-14 09:00:00');
$puneLimita('3');
$grupMare = LimitaSmtp::rezerva($db, $cuServer, 5);
$grupMare2 = LimitaSmtp::rezerva($db, $cuServer, 5);
$verifica('A4 un grup mai mare decât limita întreagă (5 adrese, limita 3) pleacă doar într-o zi goală (nu așteaptă la nesfârșit), apoi nimic',
    $grupMare === '2031-01-14' && $grupMare2 === false && $azi() === 5);
$puneLimita('5');
LimitaSmtp::fixeazaCeas('2031-01-15 23:59:50');
$seara = LimitaSmtp::rezerva($db, $cuServer);
LimitaSmtp::fixeazaCeas('2031-01-15T22:00:05Z');
$dimineata = LimitaSmtp::rezerva($db, $cuServer);
$verifica('A5 ziua următoare (miezul nopții, ora României): la 23:59:50 plin, la 00:00:05 un rând nou, iar ziua de ieri rămâne cum era',
    $seara === false && $dimineata === '2031-01-16' && $azi() === 1 && (int) $unu("SELECT trimise FROM email_trimise_zilnic WHERE zi = '2031-01-15'") === 5);
LimitaSmtp::elibereaza($db, '2031-01-15', 2);
$verifica('A5 un loc rezervat ieri și dat înapoi după miezul nopții se scade din ziua lui, nu din cea nouă',
    $azi() === 1 && (int) $unu("SELECT trimise FROM email_trimise_zilnic WHERE zi = '2031-01-15'") === 3);
// Ziua D = 2031-06-01: D − 61 (2031-04-01) se șterge; D − 60 (2031-04-02), D − 59 și ieri rămân.
$db->exec('DELETE FROM email_trimise_zilnic');
$db->exec("INSERT INTO email_trimise_zilnic (zi, trimise) VALUES ('2031-04-01', 9), ('2031-04-02', 8), ('2031-04-03', 7), ('2031-05-31', 6)");
LimitaSmtp::fixeazaCeas('2031-06-01 08:00:00');
LimitaSmtp::numara($db, $cuServer);
$ramase = $db->query('SELECT zi FROM email_trimise_zilnic ORDER BY zi')->fetchAll(PDO::FETCH_COLUMN);
$verifica('A6 primul email al unei zile noi șterge rândurile de peste 60 de zile (D − 61), păstrează D − 60, D − 59 și ziua de ieri',
    $ramase === ['2031-04-02', '2031-04-03', '2031-05-31', '2031-06-01'], json_encode($ramase));
$puneLimita(null);
$puneAzi(37);
$e480 = LimitaSmtp::estimare($db, $cuServer, 480);
$e50 = LimitaSmtp::estimare($db, $cuServer, 50);
$e1 = LimitaSmtp::estimare($db, $cuServer, 1);
$puneAzi(110);
$ePlin = LimitaSmtp::estimare($db, $cuServer, 480);
$eMaine = LimitaSmtp::estimare($db, $cuServer, 100);
$verifica('A7 estimarea: 37 azi, 480 de abonați → „La 110 emailuri pe zi … cei 480 de abonați primesc newsletterul în aproximativ 5 zile”',
    str_starts_with($e480, 'La 110 emailuri pe zi (limita zilnică pentru SMTP), cei 480 de abonați primesc newsletterul în aproximativ 5 zile: azi pleacă 73'), $e480);
$verifica('A7 50 de abonați încap azi; un singur abonat; limita atinsă: „începând de mâine” / „mâine”',
    str_contains($e50, 'cei 50 de abonați primesc newsletterul azi (azi mai sunt 73 de locuri libere)') && str_contains($e1, 'abonatul ales primește newsletterul azi')
    && str_contains($ePlin, 'în aproximativ 5 zile, începând de mâine: limita de azi e atinsă') && str_contains($eMaine, 'primesc newsletterul mâine: limita de azi e atinsă'),
    implode(' | ', [$e50, $e1, $ePlin, $eMaine]));
$verifica('A7 fără SMTP (SendGrid, fără server): nicio estimare, nicio stare', LimitaSmtp::estimare($db, $sendgrid, 480) === ''
    && LimitaSmtp::estimare($db, $smtpFara, 480) === '' && LimitaSmtp::stare($db, $sendgrid) === null && LimitaSmtp::stare(null, $cuServer) === null);

// O bază fără tabel (migrarea nerulată): nimic nu se oprește, nimic nu aruncă.
$bazaGoala = 'cms_limita_smtp_gol_' . getmypid();
$db->exec('CREATE DATABASE `' . $bazaGoala . '`');
try {
    $dbGoala = new PDO('mysql:host=' . $app['db']['host'] . ';port=' . (int) $app['db']['port'] . ';dbname=' . $bazaGoala . ';charset=utf8mb4',
        (string) $app['db']['username'], (string) $app['db']['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    LimitaSmtp::numara($dbGoala, $cuServer);
    $verifica('A8 fără tabel: numărarea tace, rezervarea lasă emailul să plece (\'\'), starea arată 0',
        LimitaSmtp::rezerva($dbGoala, $cuServer) === '' && (LimitaSmtp::stare($dbGoala, $cuServer)['trimise'] ?? -1) === 0);
    $dbGoala = null;
} finally {
    $db->exec('DROP DATABASE `' . $bazaGoala . '`');
}

// Concurența: 8 procese, câte 30 de rezervări fiecare, pe aceeași zi (ceasul adevărat), cu limita 110.
LimitaSmtp::fixeazaCeas(null);
$db->prepare('DELETE FROM email_trimise_zilnic WHERE zi = :zi')->execute(['zi' => LimitaSmtp::zi()]);
$scriptConcurent = $dosarLucru . '/concurent.php';
file_put_contents($scriptConcurent, '<?php
require ' . var_export($radacina . '/bootstrap.php', true) . ';
$app = require ' . var_export($radacina . '/config/app.php', true) . ';
$db = App\Support\Database::connection((array) $app["db"]);
$setari = ["email_delivery_method" => "smtp", "smtp_host" => "smtp.exemplu.ro"];
while (!is_file($argv[1])) { usleep(2000); }
$ok = 0;
for ($i = 0; $i < 30; $i++) { if (App\Support\LimitaSmtp::rezerva($db, $setari) !== false) { $ok++; } }
echo $ok;
');
$start = $dosarLucru . '/start';
$procese = [];
$teviProcese = [];
for ($i = 0; $i < 8; $i++) {
    $procese[] = proc_open([PHP_BINARY, '-d', 'pdo_mysql.default_socket=' . (string) ini_get('pdo_mysql.default_socket'), $scriptConcurent, $start],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tevi);
    $teviProcese[] = $tevi;
}
usleep(300000);
touch($start);
$reusite = 0;
$eroriConcurente = '';
foreach ($procese as $i => $p) {
    $reusite += (int) stream_get_contents($teviProcese[$i][1]);
    $eroriConcurente .= (string) stream_get_contents($teviProcese[$i][2]);
    proc_close($p);
}
$verifica('A9 8 procese × 30 de rezervări în același timp: exact 110 reușite și 110 în numărătoare (UPDATE-ul condiționat, niciunul în plus)',
    $reusite === 110 && $azi() === 110, 'reușite ' . $reusite . ', numărătoare ' . $azi() . ' ' . $eroriConcurente);

$db->prepare('DELETE FROM email_trimise_zilnic WHERE zi = :zi')->execute(['zi' => LimitaSmtp::zi()]);
$puneAzi(107);
$buget = new BugetTrimitere(10, null);
$b1 = $buget->rezerva($db, $cuServer, 2);
$b2 = $buget->rezerva($db, $cuServer, 2);
$verifica('A10 BugetTrimitere::rezerva: o unitate din bugetul trecerii, 2 locuri din zi (107 → 109); al doilea anunț (2) nu mai încape: bugetul devine „epuizat”',
    $b1 && !$b2 && $buget->folosite() === 1 && $azi() === 109 && $buget->limitaZilnicaAtinsa() && $buget->epuizat());
$buget2 = new BugetTrimitere(10, null);
$buget2->rezerva($db, $cuServer, 1);
$buget2->elibereaza($db);
$verifica('A10 elibereaza: bugetul și locul zilei înapoi; fără SMTP (SendGrid) rezervarea nu numără nimic',
    $buget2->folosite() === 0 && $azi() === 109 && (new BugetTrimitere(10, null))->rezerva($db, $sendgrid, 3) && $azi() === 109);
$db->prepare('DELETE FROM email_trimise_zilnic WHERE zi = :zi')->execute(['zi' => LimitaSmtp::zi()]);

// ── B. Cap-coadă, prin SMTP-ul fals ──────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== B. Cap-coadă (SMTP fals, ceasul adevărat)');
$liber = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$portSmtp = (int) substr((string) strrchr((string) stream_socket_get_name($liber, false), ':'), 1);
fclose($liber);
$scriptSmtp = $dosarLucru . '/smtp-fals.php';
file_put_contents($scriptSmtp, '<?php
// Server SMTP fals: răspunde ca un server adevărat și scrie fiecare mesaj în <dosar>/<nr>.eml (destinatarul pe primul rând).
[, $port, $dosar] = $argv;
$s = stream_socket_server("tcp://127.0.0.1:" . $port, $e, $es);
if ($s === false) { fwrite(STDERR, "SMTP fals: " . $es . "\n"); exit(1); }
touch($dosar . "/gata");
$n = 0;
while (true) {
    $c = @stream_socket_accept($s, 3600);
    if ($c === false) { continue; }
    fwrite($c, "220 smtp.fals ESMTP\r\n");
    $date = false; $mesaj = ""; $rcpt = [];
    while (($l = fgets($c)) !== false) {
        if ($date) {
            if (rtrim($l, "\r\n") === ".") {
                $date = false; $n++;
                file_put_contents(sprintf("%s/%06d.eml", $dosar, $n), "X-Rcpt: " . implode(",", $rcpt) . "\r\n" . $mesaj);
                $mesaj = ""; $rcpt = [];
                fwrite($c, "250 primit\r\n");
            } else { $mesaj .= $l; }
            continue;
        }
        $cmd = strtoupper(substr(trim($l), 0, 4));
        if ($cmd === "EHLO" || $cmd === "HELO") { fwrite($c, "250 smtp.fals\r\n"); }
        elseif ($cmd === "RCPT") { if (preg_match("/<([^>]+)>/", $l, $m)) { $rcpt[] = strtolower($m[1]); } fwrite($c, "250 ok\r\n"); }
        elseif ($cmd === "DATA") { $date = true; fwrite($c, "354 trimite\r\n"); }
        elseif ($cmd === "QUIT") { fwrite($c, "221 pa\r\n"); break; }
        else { fwrite($c, "250 ok\r\n"); }
    }
    fclose($c);
}
');
$procesSmtp = proc_open([PHP_BINARY, $scriptSmtp, (string) $portSmtp, $dosarSmtp], [1 => ['file', $dosarLucru . '/smtp.log', 'a'],
    2 => ['file', $dosarLucru . '/smtp.log', 'a']], $teviSmtp);
for ($i = 0; $i < 100 && !is_file($dosarSmtp . '/gata'); $i++) {
    usleep(50000);
}
$verifica('serverul SMTP fals ascultă pe 127.0.0.1:' . $portSmtp, is_file($dosarSmtp . '/gata'));
$smtp = array_merge($setariBaza, ['email_delivery_method' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => (string) $portSmtp,
    'smtp_encryption' => 'none', 'smtp_username' => '', 'smtp_password' => '', 'order_email_from_address' => 'magazin@exemplu.ro']);
/** Mesajele primite de SMTP-ul fals: destinatarul fiecăruia, în ordine. @return list<string> */
$primite = static function () use ($dosarSmtp): array {
    clearstatcache();
    $fisiere = glob($dosarSmtp . '/*.eml') ?: [];
    sort($fisiere);
    return array_map(static fn (string $f): string => trim(substr((string) strtok((string) file_get_contents($f), "\r\n"), 8)), $fisiere);
};
/** Câte mesaje a primit fiecare adresă care începe cu `$prefix`. @return array<string, int> */
$pePersoana = static function (string $prefix) use ($primite): array {
    return array_count_values(array_values(array_filter($primite(), static fn (string $r): bool => str_starts_with($r, $prefix))));
};

$listaImplicita = NewsletterService::defaultListId($db);
$lista = static function (string $nume, string $prefix, int $cati) use ($db): int {
    $db->prepare('INSERT INTO newsletter_lists (name, description, is_default) VALUES (:n, :d, 0)')->execute(['n' => $nume, 'd' => 'Listă de test']);
    $id = (int) $db->lastInsertId();
    for ($i = 1; $i <= $cati; $i++) {
        $db->prepare('INSERT INTO newsletter_subscribers (email, name, status, confirmed_at) VALUES (:e, :n, \'active\', NOW())')
            ->execute(['e' => sprintf('%s%03d@exemplu.ro', $prefix, $i), 'n' => 'Abonat Exemplu ' . $i]);
        $db->prepare('INSERT INTO newsletter_list_subscribers (list_id, subscriber_id) VALUES (:l, :s)')->execute(['l' => $id, 's' => (int) $db->lastInsertId()]);
    }
    return $id;
};
$campanie = static function (string $nume, int $listaId) use ($db): int {
    $db->prepare('INSERT INTO newsletter_campaigns (name, template_type, subscriber_list_id, subject, html_content, status)
        VALUES (:n, \'newsletter\', :l, \'Noutăți de iarnă\', \'<p>Salut! Avem produse noi.</p>\', \'draft\')')->execute(['n' => $nume, 'l' => $listaId]);
    return (int) $db->lastInsertId();
};
$stareCampanie = static fn (int $id): array => (array) $db->query('SELECT status, last_error, total_sent, total_failed FROM newsletter_campaigns WHERE id = ' . $id)
    ->fetch(PDO::FETCH_ASSOC);
$trimiteri = static fn (int $id): array => array_map('intval', array_column($db->query('SELECT status, COUNT(*) n FROM newsletter_campaign_sends
    WHERE campaign_id = ' . $id . ' GROUP BY status')->fetchAll(PDO::FETCH_ASSOC), 'n', 'status'));
$obisnuit = static function (int $i, string $tip) use ($smtp, $db): void {
    if ($tip === 'comanda') {
        OrderMailer::sendTemplate('processing', ['to' => sprintf('client.limita%02d@exemplu.ro', $i), 'customer_name' => 'Client Exemplu',
            'order_number' => (string) (880000 + $i)], $smtp, $db, ['source' => 'test_limita']);
        return;
    }
    $subiect = $tip === 'parola' ? 'Resetare parolă' : 'Mesaj nou din formularul de contact';
    OrderMailer::sendCustom(sprintf('%s.limita%02d@exemplu.ro', $tip, $i), $subiect, '<p>Mesaj de test.</p>', $smtp, $db,
        ['email_type' => $tip === 'parola' ? 'password_reset' : 'contact_form', 'source' => 'test_limita']);
};

$listaNl = $lista('Limita SMTP: 150', 'limita.nl', 150);
$c1 = $campanie('Limita SMTP: newsletter de 150', $listaNl);
foreach ([[1, 'contact'], [2, 'comanda'], [3, 'parola'], [4, 'contact'], [5, 'comanda'], [6, 'contact'], [7, 'parola']] as [$i, $tip]) {
    $obisnuit($i, $tip);
}
$verifica('B1 7 emailuri obișnuite (contact, comandă, parolă) pleacă prin SMTP și se numără: 7', count($primite()) === 7 && $azi() === 7,
    count($primite()) . ' / ' . $azi());
$r = NewsletterService::sendCampaignNow($db, $c1, $smtp, 2000, null, 'admin');
$st = $stareCampanie($c1);
$tr = $trimiteri($c1);
$verifica('B2 newsletterul la 150 de abonați: azi pleacă 103 (110 − 7), rămân 47, campania „în curs” (nu „Oprit”), fără motiv de oprire',
    ($r['sent'] ?? -1) === 103 && ($r['remaining'] ?? -1) === 47 && !empty($r['limita_zilnica']) && empty($r['paused']) && ($st['status'] ?? '') === 'sending'
    && array_key_exists('last_error', $st) && $st['last_error'] === null, json_encode([$r, $st]));
$verifica('B2 evidența: 103 „sent”, niciun „pending”, „failed” sau „unknown”; numărătoarea 110; SMTP-ul a primit 110, câte unul fiecărui abonat servit',
    $tr === ['sent' => 103] && $azi() === 110 && count($primite()) === 110 && count($pePersoana('limita.nl')) === 103
    && max($pePersoana('limita.nl')) === 1 && (int) $st['total_failed'] === 0, json_encode([$tr, $azi()]));
foreach ([[8, 'comanda'], [9, 'parola'], [10, 'contact']] as [$i, $tip]) {
    $obisnuit($i, $tip);
}
$verifica('B3 peste limită, emailurile obișnuite (comandă, parolă, contact) pleacă oricum și se numără: 113',
    count($primite()) === 113 && $azi() === 113 && (int) $unu("SELECT COUNT(*) FROM email_send_history WHERE source = 'test_limita' AND status = 'sent'") === 10);
$rCron = NewsletterService::continueRunningCampaigns($db, $smtp, 2000, time() + 240);
$verifica('B4 cronul în aceeași zi: nimic trimis, nimic eșuat, campania tot „în curs”',
    ($rCron['sent'] ?? -1) === 0 && ($rCron['failed'] ?? -1) === 0 && count($primite()) === 113 && ($stareCampanie($c1)['status'] ?? '') === 'sending',
    json_encode($rCron));

// Adminul (prin serverul de dezvoltare, cu setările SMTP salvate în bază).
Settings::save($db, ['email_delivery_method' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => (string) $portSmtp, 'smtp_encryption' => 'none',
    'smtp_username' => '', 'smtp_password' => '', 'order_email_from_address' => 'magazin@exemplu.ro']);
$login = $cerere('POST', '/admin/login', $jarAdmin, ['email' => $adminEmail, 'password' => $parolaAdmin]);
$sender = $cerere('GET', '/admin/emails/sender', $jarAdmin);
$verifica('B5 Setări trimitere: „Azi: 113 din 110 emailuri (limita zilnică pentru SMTP)” și limita atinsă',
    $login['cod'] === 302 && $sender['cod'] === 200 && str_contains($sender['corp'], '<strong>Azi: 113 din 110 emailuri</strong> (limita zilnică pentru SMTP)')
    && str_contains($sender['corp'], 'Limita de azi e atinsă.'), (string) $sender['cod']);
$listaPag = $cerere('GET', '/admin/emails/newsletters?tab=campaigns', $jarAdmin);
$verifica('B5 lista newsletterelor: campania oprită de limită arată „continuă mâine”', $listaPag['cod'] === 200
    && str_contains($listaPag['corp'], 'în curs 103/150 · continuă mâine') && str_contains($listaPag['corp'], 'continuă mâine, singur, de unde a rămas'));
$verificare = json_decode($cerere('POST', '/admin/emails/builder/verificare', $jarAdmin, ['subject' => 'Noutăți', 'list_ids' => (string) $listaNl,
    'internet' => '0'])['corp'], true);
$verifica('B5 pasul „Trimite”: estimarea pentru cei 150 de abonați (limita de azi atinsă → începând de mâine)',
    is_array($verificare) && str_contains((string) ($verificare['estimare_smtp'] ?? ''), 'La 110 emailuri pe zi (limita zilnică pentru SMTP), cei 150 de abonați primesc newsletterul în aproximativ 2 zile, începând de mâine'),
    (string) ($verificare['estimare_smtp'] ?? json_encode($verificare)));
$builder = $cerere('GET', '/admin/emails/builder?type=campaign&id=' . $c1 . '&pas=4', $jarAdmin);
$verifica('B5 builderul campaniei în curs: „Limita zilnică pentru SMTP (110 emailuri) e atinsă azi, așa că restul pleacă mâine”',
    $builder['cod'] === 200 && str_contains($builder['corp'], 'Limita zilnică pentru SMTP (110 emailuri) e atinsă azi, așa că restul pleacă mâine'));
$listaMica = $lista('Limita SMTP: 20', 'limita.mic', 20);
$c2 = $campanie('Limita SMTP: newsletter de 20', $listaMica);
$paginaC2 = $cerere('GET', '/admin/emails/builder?type=campaign&id=' . $c2, $jarAdmin)['corp'];
$csrf = preg_match('/name="_csrf" value="([^"]+)"/', $paginaC2, $m) === 1 ? $m[1]
    : (preg_match('/"csrf":"([0-9a-f]{64})"/', $paginaC2, $m2) === 1 ? $m2[1] : '');
$acum = $cerere('POST', '/admin/emails', $jarAdmin, ['section' => 'newsletter-campaign-send-now', 'campaign_id' => (string) $c2, 'from_builder' => '1',
    '_csrf' => $csrf]);
$dupaAcum = $cerere('GET', '/admin/emails/builder?type=campaign&id=' . $c2, $jarAdmin)['corp'];
$verifica('B6 „Trimite acum” cu limita atinsă: nimic plecat, campania „în curs”, mesajul „îl primesc de mâine, automat”',
    $acum['cod'] === 302 && ($stareCampanie($c2)['status'] ?? '') === 'sending' && $trimiteri($c2) === [] && count($primite()) === 113
    && str_contains($dupaAcum, 'Limita zilnică de 110 emailuri prin SMTP e atinsă azi, așa că abonații (20) îl primesc de mâine, automat.'),
    json_encode([$acum['cod'], $stareCampanie($c2), $csrf !== '']));

// A doua zi: două curse ale cronului adevărat, pornite deodată.
$treceZiua();
$cron = static function () use ($radacina): array {
    $p = [];
    $t = [];
    for ($i = 0; $i < 2; $i++) {
        $p[$i] = proc_open([$radacina . '/tools/dev/php.sh', 'scripts/newsletter-campaigns.php', '--seconds=240'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $t[$i], $radacina);
    }
    $iesiri = [];
    foreach ($p as $i => $proc) {
        $iesiri[] = trim((string) stream_get_contents($t[$i][1]) . (string) stream_get_contents($t[$i][2]));
        proc_close($proc);
    }
    return $iesiri;
};
$iesiri = $cron();
$pe1 = $pePersoana('limita.nl');
$pe2 = $pePersoana('limita.mic');
$verifica('B7 a doua zi, două curse ale cronului (--seconds=240) deodată: restul de 47 și cei 20 pleacă, fiecare abonat o singură dată',
    count($pe1) === 150 && max($pe1) === 1 && count($pe2) === 20 && max($pe2) === 1 && count($primite()) === 180, json_encode($iesiri, JSON_UNESCAPED_UNICODE));
$verifica('B7 ambele campanii „Trimis”, fără eșecuri; numărătoarea zilei noi 67, cea de ieri neatinsă (113); ieșirea cronului: „Limita SMTP: azi=67/110”',
    ($stareCampanie($c1)['status'] ?? '') === 'sent' && ($stareCampanie($c2)['status'] ?? '') === 'sent' && $trimiteri($c1) === ['sent' => 150]
    && $trimiteri($c2) === ['sent' => 20] && $azi() === 67
    && (int) $unu('SELECT trimise FROM email_trimise_zilnic WHERE zi = DATE_SUB(:zi, INTERVAL 1 DAY)', ['zi' => LimitaSmtp::zi()]) === 113
    && str_contains(implode("\n", $iesiri), 'Limita SMTP: azi=67/110'), json_encode($iesiri, JSON_UNESCAPED_UNICODE));
$iesiriA = $cron();
$verifica('B7 încă o dată cronul: nimic nou (fără duble)', count($primite()) === 180 && $azi() === 67, json_encode($iesiriA, JSON_UNESCAPED_UNICODE));

// Automatizările: emailul unui pas și „Anunță-mă” (un loc pe destinatar).
$listaAut = $lista('Limita SMTP: automatizare', 'limita.aut', 30);
$aut = Flux::creeaza($db, 'Limita SMTP: bun venit', 'abonat_confirmat', ['lista_id' => 0], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    null, ['e1' => ['nume' => 'Bun venit', 'subiect' => 'Bun venit', 'blocuri' => [['type' => 'text', 'content' => 'Mulțumim că te-ai abonat.']]]]);
$pornire = Flux::schimbaStarea($db, $aut, 'activa');
$autRand = Flux::citeste($db, $aut);
for ($i = 1; $i <= 30; $i++) {
    Rulari::intra($db, (array) $autRand, sprintf('limita.aut%03d@exemplu.ro', $i), [], 'confirmare');
}
$puneAzi(100);
$rap1 = Motor::ruleaza($db, $smtp, new BugetTrimitere(2000, null));
$trAut = array_map('intval', array_column($db->query('SELECT stare, COUNT(*) n FROM automatizari_trimiteri WHERE automatizare_id = ' . $aut
    . ' GROUP BY stare')->fetchAll(PDO::FETCH_ASSOC), 'n', 'stare'));
$asteapta = (int) $unu("SELECT COUNT(*) FROM automatizari_rulari WHERE automatizare_id = :a AND stare = 'activa' AND pas_curent = 'p1'", ['a' => $aut]);
$verifica('B8 automatizarea: cu 100 azi pleacă 10 emailuri, apoi se oprește; ceilalți 20 așteaptă la pasul lor, fără „failed” / „pending” / „unknown”',
    $pornire === [] && ($rap1['trimise'] ?? -1) === 10 && $trAut === ['sent' => 10] && $asteapta === 20 && $azi() === 110
    && count($pePersoana('limita.aut')) === 10, json_encode([$rap1, $trAut, $asteapta, $pornire]));
$treceZiua();
$rap2 = Motor::ruleaza($db, $smtp, new BugetTrimitere(2000, null));
$peAut = $pePersoana('limita.aut');
$verifica('B8 a doua zi: ceilalți 20 primesc emailul; fiecare din cei 30, o singură dată; numărătoarea 20',
    ($rap2['trimise'] ?? -1) === 20 && count($peAut) === 30 && max($peAut) === 1 && $azi() === 20
    && (int) $unu("SELECT COUNT(*) FROM automatizari_rulari WHERE automatizare_id = :a AND stare = 'activa'", ['a' => $aut]) === 0, json_encode($rap2));
Flux::schimbaStarea($db, $aut, 'oprita');
// „Anunță-mă” e un anunț către administrator, ca celelalte: pleacă și peste limită, fără loc rezervat, și se numără (câte unul
// pe destinatar). O rulare oprită la un email (ziua plină) nu mai oprește trecerea: rămâne neatinsă, iar celelalte merg.
$anunt = Flux::creeaza($db, 'Limita SMTP: anunț', 'abonat_confirmat', ['lista_id' => 0],
    [['cheie' => 'p1', 'tip' => 'anunta', 'setari' => ['destinatari' => 'echipa1@exemplu.ro, echipa2@exemplu.ro, echipa3@exemplu.ro']]]);
Flux::schimbaStarea($db, $anunt, 'activa');
$rAnunt = (int) Rulari::intra($db, (array) Flux::citeste($db, $anunt), 'limita.aut001@exemplu.ro', [], 'confirmare');
$puneAzi(110);
$rapAnunt = Motor::ruleaza($db, $smtp, new BugetTrimitere(2000, null));
$verifica('B8 „Anunță-mă” către 3 adrese cu ziua plină (110 din 110): pleacă la toți trei, ca un anunț către administrator, și se numără (113)',
    count($pePersoana('echipa')) === 3 && max($pePersoana('echipa')) === 1 && $azi() === 113
    && $unu('SELECT stare FROM automatizari_trimiteri WHERE rulare_id = :r', ['r' => $rAnunt]) === 'sent'
    && $unu('SELECT stare FROM automatizari_rulari WHERE id = :r', ['r' => $rAnunt]) === 'terminata', json_encode([$rapAnunt, $azi()]));
$listaAnunt = $lista('Limita SMTP: email și anunț', 'limita.anunt', 3);
$autEmail = Flux::creeaza($db, 'Limita SMTP: email înaintea anunțului', 'abonat_confirmat', ['lista_id' => 0],
    [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]], null,
    ['e1' => ['nume' => 'Salut', 'subiect' => 'Salut', 'blocuri' => [['type' => 'text', 'content' => 'Mulțumim.']]]]);
Flux::schimbaStarea($db, $autEmail, 'activa');
$rE1 = (int) Rulari::intra($db, (array) Flux::citeste($db, $autEmail), 'limita.anunt001@exemplu.ro', [], 'confirmare');
$rE2 = (int) Rulari::intra($db, (array) Flux::citeste($db, $autEmail), 'limita.anunt002@exemplu.ro', [], 'confirmare');
$rA2 = (int) Rulari::intra($db, (array) Flux::citeste($db, $anunt), 'limita.anunt003@exemplu.ro', [], 'confirmare');
// Ordinea scadențelor: cele două emailuri întâi, anunțul la urmă.
$db->exec("UPDATE automatizari_rulari SET urmatoarea_la = NOW() - INTERVAL 12 MINUTE WHERE id = {$rE1}");
$db->exec("UPDATE automatizari_rulari SET urmatoarea_la = NOW() - INTERVAL 11 MINUTE WHERE id = {$rE2}");
$db->exec("UPDATE automatizari_rulari SET urmatoarea_la = NOW() - INTERVAL 5 MINUTE WHERE id = {$rA2}");
$scadentaE2 = $unu('SELECT urmatoarea_la FROM automatizari_rulari WHERE id = :r', ['r' => $rE2]);
$puneAzi(109);
$rapMijloc = Motor::ruleaza($db, $smtp, new BugetTrimitere(2000, null));
$verifica('B8 ziua se umple în trecere (109 + 1): a doua rulare de la un email așteaptă neatinsă (fără trimitere, aceeași scadență), dar trecerea merge mai departe și „Anunță-mă” al altei rulări pleacă (113)',
    count($pePersoana('limita.anunt')) === 1 && count($pePersoana('echipa')) === 3 && max($pePersoana('echipa')) === 2 && $azi() === 113
    && $unu('SELECT COUNT(*) FROM automatizari_trimiteri WHERE rulare_id = :r', ['r' => $rE2]) === '0'
    && $unu("SELECT CONCAT(stare, ' ', pas_curent, ' ', urmatoarea_la) FROM automatizari_rulari WHERE id = :r", ['r' => $rE2]) === 'activa p1 ' . $scadentaE2
    && $unu('SELECT stare FROM automatizari_trimiteri WHERE rulare_id = :r', ['r' => $rA2]) === 'sent', json_encode([$rapMijloc, $azi(), $pePersoana('echipa')]));
// Ziua plină de la începutul trecerii, cu un lot de o singură rulare: cea de la email (cea mai veche) nu se mai ia, lotul
// ajunge la „Anunță-mă”; a doua zi emailul pleacă.
$rA3 = (int) Rulari::intra($db, (array) Flux::citeste($db, $anunt), 'limita.anunt002@exemplu.ro', [], 'confirmare');
$rapLot = Motor::ruleaza($db, $smtp, new BugetTrimitere(2000, null), ['lot' => 1]);
$anuntLot = $unu('SELECT stare FROM automatizari_trimiteri WHERE rulare_id = :r', ['r' => $rA3]);
$echipaLot = $pePersoana('echipa');
$aziLot = $azi();
$treceZiua();
Motor::ruleaza($db, $smtp, new BugetTrimitere(2000, null));
$verifica('B8 ziua plină de la început, lotul 1: rularea de la email nu se mai ia, lotul ajunge la „Anunță-mă” (116); a doua zi emailul ei pleacă, o singură dată',
    $anuntLot === 'sent' && count($echipaLot) === 3 && max($echipaLot) === 3 && $aziLot === 116 && $azi() === 1 && count($pePersoana('limita.anunt')) === 2 && max($pePersoana('limita.anunt')) === 1
    && $unu('SELECT stare FROM automatizari_trimiteri WHERE rulare_id = :r', ['r' => $rE2]) === 'sent', json_encode([$rapLot, $anuntLot, $echipaLot, $aziLot]));
Flux::schimbaStarea($db, $anunt, 'oprita');
Flux::schimbaStarea($db, $autEmail, 'oprita');

// Emailul clasic de coș abandonat (cronul magazinului), pentru adrese care nu sunt abonate.
$cosuri = $smtp + [];
$cosuri['email_template_abandoned_cart_active'] = '1';
// Coșurile demo ale bazei de test sunt deja „servite” aici (baza se pune la loc la final): rămân doar cele 12 ale testului.
$db->exec("UPDATE cart_abandonments SET abandoned_email_sent_at = NOW() WHERE abandoned_email_sent_at IS NULL");
for ($i = 1; $i <= 12; $i++) {
    $db->prepare('INSERT INTO cart_abandonments (session_id, email, customer_name, cart_snapshot, last_seen_at, created_at)
        VALUES (:s, :e, \'Client Exemplu\', \'Ceai demo x 1\', NOW() - INTERVAL 3 HOUR, NOW() - INTERVAL 4 HOUR)')
        ->execute(['s' => 'sess-limita-smtp-' . $i, 'e' => sprintf('cos.limita%02d@exemplu.ro', $i)]);
}
$puneAzi(105);
$rCos = EmailAutomation::sendDueAbandonedCartEmails($db, $cosuri, 100);
$neatinse = (int) $unu("SELECT COUNT(*) FROM cart_abandonments WHERE session_id LIKE 'sess-limita-smtp-%' AND abandoned_email_sent_at IS NULL
    AND abandoned_email_error IS NULL");
$verifica('B9 coșul abandonat (emailul clasic): cu 105 azi pleacă 5, ceilalți 7 rămân neatinși (nemarcați, fără eroare)',
    ($rCos['sent'] ?? -1) === 5 && ($rCos['failed'] ?? -1) === 0 && !empty($rCos['limita_zilnica']) && $neatinse === 7 && $azi() === 110
    && count($pePersoana('cos.limita')) === 5, json_encode($rCos));
$treceZiua();
$rCos2 = EmailAutomation::sendDueAbandonedCartEmails($db, $cosuri, 100);
$peCos = $pePersoana('cos.limita');
$verifica('B9 a doua zi: ceilalți 7; fiecare coș o singură dată', ($rCos2['sent'] ?? -1) === 7 && empty($rCos2['limita_zilnica'])
    && count($peCos) === 12 && max($peCos) === 1 && $azi() === 7, json_encode($rCos2));

// Un coș al cărui email eșuează (serverul îl refuză): cel mult 3 încercări în total, ca la campanii și automatizări, apoi nu se
// mai ia (nu mai ia un loc din zi la fiecare rulare a cronului).
$liberCos = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$portInchis = (int) substr((string) strrchr((string) stream_socket_get_name($liberCos, false), ':'), 1);
fclose($liberCos);
$cosuriRele = array_merge($cosuri, ['smtp_port' => (string) $portInchis]);
$cosNou = static function (string $sesiune, string $adresa) use ($db): void {
    $db->prepare('INSERT INTO cart_abandonments (session_id, email, customer_name, cart_snapshot, last_seen_at, created_at)
        VALUES (:s, :e, \'Client Exemplu\', \'Ceai demo x 1\', NOW() - INTERVAL 3 HOUR, NOW() - INTERVAL 4 HOUR)')->execute(['s' => $sesiune, 'e' => $adresa]);
};
$cuIncercari = $unu("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cart_abandonments'
    AND COLUMN_NAME = 'abandoned_email_attempts'") === '1';
$incercariCos = static fn (string $sesiune): int => $cuIncercari
    ? (int) $unu('SELECT abandoned_email_attempts FROM cart_abandonments WHERE session_id = :s', ['s' => $sesiune]) : -1;
$cosNou('sess-limita-smtp-esec', 'cos.esec@exemplu.ro');
$inainteEsec = $azi();
$rEsec = [];
for ($i = 0; $i < 4; $i++) {
    $rEsec[] = EmailAutomation::sendDueAbandonedCartEmails($db, $cosuriRele, 100);
}
$randEsec = (array) $db->query("SELECT abandoned_email_sent_at, abandoned_email_error FROM cart_abandonments WHERE session_id = 'sess-limita-smtp-esec'")
    ->fetch(PDO::FETCH_ASSOC);
$istoricEsec = (int) $unu("SELECT COUNT(*) FROM email_send_history WHERE source = 'abandoned_cart_automation' AND status = 'failed'
    AND recipient = 'cos.esec@exemplu.ro'");
$verifica('B10 coșul abandonat al cărui email eșuează (serverul refuză): 3 încercări în 4 rulări, câte un loc fiecare (3), apoi nu se mai ia; rămâne netrimis, cu eroarea și 3 încercări',
    array_map(static fn (array $r): int => (int) ($r['failed'] ?? -1), $rEsec) === [1, 1, 1, 0] && $azi() - $inainteEsec === 3 && $istoricEsec === 3
    && array_key_exists('abandoned_email_sent_at', $randEsec) && $randEsec['abandoned_email_sent_at'] === null
    && trim((string) ($randEsec['abandoned_email_error'] ?? '')) !== ''
    && $incercariCos('sess-limita-smtp-esec') === 3, json_encode([$rEsec, $azi() - $inainteEsec, $istoricEsec, $randEsec, $incercariCos('sess-limita-smtp-esec')]));
$cosNou('sess-limita-smtp-esec2', 'cos.esec2@exemplu.ro');
EmailAutomation::sendDueAbandonedCartEmails($db, $cosuriRele, 100);
EmailAutomation::sendDueAbandonedCartEmails($db, $cosuriRele, 100);
$rRevenit = EmailAutomation::sendDueAbandonedCartEmails($db, $cosuri, 100);
$rDupa = EmailAutomation::sendDueAbandonedCartEmails($db, $cosuri, 100);
$verifica('B10 cu serverul înapoi: coșul oprit după 3 încercări rămâne neatins; unul cu 2 eșecuri pleacă la a treia încercare, o singură dată',
    ($rRevenit['sent'] ?? -1) === 1 && ($rRevenit['total'] ?? -1) === 1 && ($rDupa['total'] ?? -1) === 0 && $pePersoana('cos.esec') === ['cos.esec2@exemplu.ro' => 1]
    && $unu("SELECT abandoned_email_sent_at IS NULL FROM cart_abandonments WHERE session_id = 'sess-limita-smtp-esec'") === '1',
    json_encode([$rRevenit, $rDupa, $pePersoana('cos.esec')]));
// Două rulări suprapuse ale cronului de coș (scripts/abandoned-cart-emails.php), cu un server SMTP lent (răspunde la RCPT după
// 2 secunde): una singură lucrează, cealaltă iese („ocupat”). Fără lacăt, amândouă citeau același coș: unul care eșuează trecea
// de 3 încercări (4, două locuri din zi), unul bun primea emailul de două ori.
$dosarLent = $dosarLucru . '/smtp-lent';
@mkdir($dosarLent, 0775, true);
file_put_contents($dosarLucru . '/smtp-lent.php', '<?php
// Server SMTP lent, un client odată: la RCPT așteaptă 2 secunde, apoi refuză (550) sau primește; mesajele în <dosar>/<nr>.eml.
[, $port, $dosar, $mod] = $argv;
$s = stream_socket_server("tcp://127.0.0.1:" . $port, $e, $es);
if ($s === false) { exit(1); }
touch($dosar . "/gata");
$n = 0;
while (true) {
    $c = @stream_socket_accept($s, 3600);
    if ($c === false) { continue; }
    fwrite($c, "220 smtp.lent ESMTP\r\n");
    $date = false; $mesaj = ""; $rcpt = [];
    while (($l = fgets($c)) !== false) {
        if ($date) {
            if (rtrim($l, "\r\n") === ".") {
                $date = false; $n++;
                file_put_contents(sprintf("%s/%06d.eml", $dosar, $n), "X-Rcpt: " . implode(",", $rcpt) . "\r\n" . $mesaj);
                $mesaj = ""; $rcpt = [];
                fwrite($c, "250 primit\r\n");
            } else { $mesaj .= $l; }
            continue;
        }
        $cmd = strtoupper(substr(trim($l), 0, 4));
        if ($cmd === "RCPT") {
            sleep(2);
            if ($mod === "refuza") { fwrite($c, "550 adresa refuzata\r\n"); continue; }
            if (preg_match("/<([^>]+)>/", $l, $m)) { $rcpt[] = strtolower($m[1]); }
            fwrite($c, "250 ok\r\n");
        }
        elseif ($cmd === "EHLO" || $cmd === "HELO") { fwrite($c, "250 smtp.lent\r\n"); }
        elseif ($cmd === "DATA") { $date = true; fwrite($c, "354 trimite\r\n"); }
        elseif ($cmd === "QUIT") { fwrite($c, "221 pa\r\n"); break; }
        else { fwrite($c, "250 ok\r\n"); }
    }
    fclose($c);
}
');
$cursaCos = static function (string $mod, string $sesiune, string $adresa, int $incercari) use ($db, $dosarLucru, $dosarLent, $radacina, $cosNou,
    $cuIncercari, $azi, $portSmtp): array {
    foreach (glob($dosarLent . '/*') ?: [] as $f) {
        @unlink($f);
    }
    $liber = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($liber, false), ':'), 1);
    fclose($liber);
    $server = proc_open([PHP_BINARY, $dosarLucru . '/smtp-lent.php', (string) $port, $dosarLent, $mod], [1 => ['file', $dosarLucru . '/smtp.log', 'a'],
        2 => ['file', $dosarLucru . '/smtp.log', 'a']], $teviLent);
    for ($i = 0; $i < 100 && !is_file($dosarLent . '/gata'); $i++) {
        usleep(50000);
    }
    $cosNou($sesiune, $adresa);
    if ($cuIncercari) {
        $db->prepare('UPDATE cart_abandonments SET abandoned_email_attempts = :n WHERE session_id = :s')->execute(['n' => $incercari, 's' => $sesiune]);
    }
    Settings::save($db, ['smtp_port' => (string) $port, 'email_template_abandoned_cart_active' => '1']);
    $inainte = $azi();
    $p = [];
    $t = [];
    for ($i = 0; $i < 2; $i++) {
        $p[$i] = proc_open([$radacina . '/tools/dev/php.sh', 'scripts/abandoned-cart-emails.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $t[$i], $radacina);
    }
    $iesiri = [];
    foreach ($p as $i => $proc) {
        $iesiri[] = trim((string) stream_get_contents($t[$i][1]) . (string) stream_get_contents($t[$i][2]));
        proc_close($proc);
    }
    // Serverul lent oprit după PID-ul lui (proc_terminate trimite SIGTERM doar procesului pornit de noi).
    proc_terminate($server);
    proc_close($server);
    Settings::save($db, ['smtp_port' => (string) $portSmtp]);
    $stmt = $db->prepare('SELECT abandoned_email_sent_at IS NOT NULL AS trimis' . ($cuIncercari ? ', abandoned_email_attempts AS incercari' : '')
        . ' FROM cart_abandonments WHERE session_id = :s');
    $stmt->execute(['s' => $sesiune]);
    $rand = (array) $stmt->fetch(PDO::FETCH_ASSOC);
    return ['emailuri' => count(glob($dosarLent . '/*.eml') ?: []), 'locuri' => $azi() - $inainte, 'trimis' => (int) ($rand['trimis'] ?? -1),
        'incercari' => (int) ($rand['incercari'] ?? -1), 'iesiri' => $iesiri];
};
$cursaRea = $cursaCos('refuza', 'sess-limita-smtp-cursa1', 'cos.cursa1@exemplu.ro', 2);
$cursaBuna = $cursaCos('primeste', 'sess-limita-smtp-cursa2', 'cos.cursa2@exemplu.ro', 0);
$ocupat = static fn (array $c): int => count(array_filter($c['iesiri'], static fn (string $i): bool => str_contains($i, 'ruleaza_deja=da')));
$verifica('B10 două rulări suprapuse ale cronului de coș (SMTP lent): un coș cu 2 eșecuri ajunge la 3 încercări (nu 4, un singur loc); unul bun primește emailul o singură dată (un loc); cealaltă rulare iese „ruleaza_deja”',
    $cursaRea['incercari'] === 3 && $cursaRea['locuri'] === 1 && $cursaRea['trimis'] === 0 && $ocupat($cursaRea) === 1
    && $cursaBuna['emailuri'] === 1 && $cursaBuna['locuri'] === 1 && $cursaBuna['trimis'] === 1 && $cursaBuna['incercari'] === 0 && $ocupat($cursaBuna) === 1,
    json_encode([$cursaRea, $cursaBuna], JSON_UNESCAPED_UNICODE));

// Cronul newsletterului: automatizările trec înaintea campaniilor (țin de un moment), deci își iau primele locurile zilei și
// bugetul rulării; campaniile primesc ce rămâne.
$listaOrdNl = $lista('Limita SMTP: campania de după automatizări', 'limita.ordnl', 10);
$listaOrdAut = $lista('Limita SMTP: automatizarea dinaintea campaniei', 'limita.ordaut', 4);
$c5 = $campanie('Limita SMTP: după automatizări', $listaOrdNl);
$puneAzi(110);
NewsletterService::sendCampaignNow($db, $c5, $smtp, 2000, null, 'admin');
$autOrd = Flux::creeaza($db, 'Limita SMTP: înaintea campaniilor', 'abonat_confirmat', ['lista_id' => 0],
    [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]], null,
    ['e1' => ['nume' => 'Bun venit', 'subiect' => 'Bun venit', 'blocuri' => [['type' => 'text', 'content' => 'Mulțumim că te-ai abonat.']]]]);
Flux::schimbaStarea($db, $autOrd, 'activa');
foreach ([1, 2] as $i) {
    Rulari::intra($db, (array) Flux::citeste($db, $autOrd), sprintf('limita.ordaut%03d@exemplu.ro', $i), [], 'confirmare');
}
$cronUnu = static function (string ...$argumente) use ($radacina): string {
    $iesire = [];
    exec(implode(' ', array_map('escapeshellarg', array_merge([$radacina . '/tools/dev/php.sh', $radacina . '/scripts/newsletter-campaigns.php'],
        $argumente))) . ' 2>&1', $iesire);
    return implode("\n", $iesire);
};
$treceZiua();
$puneAzi(105);
$iesireOrd = $cronUnu('--seconds=240');
$verifica('B11 cronul newsletterului cu 5 locuri libere: automatizarea (2 emailuri) trece înaintea campaniei, campania ia restul (3); ziua 110, campania „în curs”',
    count($pePersoana('limita.ordaut')) === 2 && count($pePersoana('limita.ordnl')) === 3 && $azi() === 110 && ($stareCampanie($c5)['status'] ?? '') === 'sending'
    && $trimiteri($c5) === ['sent' => 3], $iesireOrd);
foreach ([3, 4] as $i) {
    Rulari::intra($db, (array) Flux::citeste($db, $autOrd), sprintf('limita.ordaut%03d@exemplu.ro', $i), [], 'confirmare');
}
$treceZiua();
$iesirePerRun = $cronUnu('--seconds=240', '--per-run=4');
$verifica('B11 bugetul rulării (--per-run=4) a doua zi: automatizarea își ia întâi 2, campania primește restul de 2',
    count($pePersoana('limita.ordaut')) === 4 && max($pePersoana('limita.ordaut')) === 1 && count($pePersoana('limita.ordnl')) === 5 && $azi() === 4
    && $trimiteri($c5) === ['sent' => 5], $iesirePerRun);
Flux::schimbaStarea($db, $autOrd, 'oprita');

// Emailurile de serviciu ale automatizărilor (membri, donații, conturi; pleacă și celor neabonați): sunt tot emailurile unui pas,
// deci au același drum ca emailul unui pas de marketing (BugetTrimitere::rezerva, LimitaSmtp::REZERVAT): se opresc la limită și
// continuă a doua zi, o singură dată fiecăruia; cu ziua plină, rulările ajunse la un email de serviciu nu se mai iau în lot.
$autSrv = Flux::creeaza($db, 'Limita SMTP: donație nouă (serviciu)', 'donatie_noua', [], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    null, ['e1' => ['nume' => 'Mulțumim', 'subiect' => 'Mulțumim pentru donație', 'blocuri' => [['type' => 'text', 'content' => 'Mulțumim, {{prenume}}.']]]]);
$pornireSrv = Flux::schimbaStarea($db, $autSrv, 'activa');
$rulariSrv = [];
for ($i = 1; $i <= 6; $i++) {
    $rulariSrv[$i] = (int) Rulari::intra($db, (array) Flux::citeste($db, $autSrv), sprintf('limita.srv%03d@exemplu.ro', $i), ['donatie_id' => 0],
        'donatie:' . (900 + $i));
}
// Ordinea scadențelor: 1…5 în ordine, a șasea (folosită a doua zi) mai târziu, ca să nu intre în cele 3 locuri de azi.
foreach ($rulariSrv as $i => $idSrv) {
    $db->exec('UPDATE automatizari_rulari SET urmatoarea_la = NOW() - INTERVAL ' . (30 - $i) . " MINUTE WHERE id = {$idSrv}");
}
$db->exec("UPDATE automatizari_rulari SET urmatoarea_la = NOW() + INTERVAL 1 HOUR WHERE id = {$rulariSrv[6]}");
$istoricSrv = static fn (): int => (int) $unu("SELECT COUNT(*) FROM email_send_history WHERE email_type = 'automatizare_serviciu' AND recipient LIKE 'limita.srv%'");
$puneAzi(107);
$rapSrv1 = Motor::ruleaza($db, $smtp, new BugetTrimitere(2000, null));
$trSrv = array_map('intval', array_column($db->query('SELECT stare, COUNT(*) n FROM automatizari_trimiteri WHERE automatizare_id = ' . $autSrv
    . ' GROUP BY stare')->fetchAll(PDO::FETCH_ASSOC), 'n', 'stare'));
$asteaptaSrv = (int) $unu("SELECT COUNT(*) FROM automatizari_rulari WHERE automatizare_id = :a AND stare = 'activa' AND pas_curent = 'p1'
    AND urmatoarea_la <= NOW()", ['a' => $autSrv]);
$scadentaSrv5 = $unu('SELECT urmatoarea_la FROM automatizari_rulari WHERE id = :r', ['r' => $rulariSrv[5]]);
$verifica('B12 emailurile de serviciu (donație nouă, adrese neabonate) se opresc la limită ca orice email al unei automatizări: cu 107 azi pleacă 3 (cu locul rezervat, numărate o dată: 110), ceilalți 2 așteaptă la pasul lor, fără „failed” / „pending” / „unknown”',
    $pornireSrv === [] && min($rulariSrv) > 0 && ($rapSrv1['trimise'] ?? -1) === 3 && $trSrv === ['sent' => 3] && $asteaptaSrv === 2 && $azi() === 110
    && count($pePersoana('limita.srv')) === 3 && $istoricSrv() === 3, json_encode([$pornireSrv, $rapSrv1, $trSrv, $asteaptaSrv, $azi(), $pePersoana('limita.srv')]));
// Ziua plină de la începutul trecerii, lotul de o singură rulare: rulările de la emailul de serviciu (cele mai vechi) nu se mai
// iau, lotul ajunge la „Anunță-mă” al altei rulări.
Flux::schimbaStarea($db, $anunt, 'activa');
$rA4 = (int) Rulari::intra($db, (array) Flux::citeste($db, $anunt), 'limita.aut010@exemplu.ro', [], 'confirmare');
$rapSrvLot = Motor::ruleaza($db, $smtp, new BugetTrimitere(2000, null), ['lot' => 1]);
Flux::schimbaStarea($db, $anunt, 'oprita');
$verifica('B12 ziua plină de la început, lotul 1: rulările de la un email de serviciu nu se mai iau (fără trimitere, aceeași scadență), lotul ajunge la „Anunță-mă”',
    $unu('SELECT stare FROM automatizari_trimiteri WHERE rulare_id = :r', ['r' => $rA4]) === 'sent' && count($pePersoana('limita.srv')) === 3
    && $unu('SELECT COUNT(*) FROM automatizari_trimiteri WHERE rulare_id IN (' . $rulariSrv[4] . ',' . $rulariSrv[5] . ')') === '0'
    && $unu("SELECT CONCAT(stare, ' ', pas_curent, ' ', urmatoarea_la) FROM automatizari_rulari WHERE id = :r", ['r' => $rulariSrv[5]]) === 'activa p1 ' . $scadentaSrv5,
    json_encode([$rapSrvLot, $pePersoana('limita.srv')]));
// A doua zi: cei 2 primesc emailul; a șasea rulare are deja trimiterea pasului (o trecere oprită după trimitere: „unknown”), deci
// nu se retrimite, iar locul rezervat pentru ea se dă înapoi (BugetTrimitere::elibereaza).
$db->prepare("INSERT INTO automatizari_trimiteri (rulare_id, automatizare_id, pas_cheie, email_id, abonat_id, stare, incercari, created_at)
    VALUES (:r, :a, 'p1', NULL, NULL, 'unknown', 1, NOW())")->execute(['r' => $rulariSrv[6], 'a' => $autSrv]);
$db->exec("UPDATE automatizari_rulari SET urmatoarea_la = NOW() - INTERVAL 1 MINUTE WHERE id = {$rulariSrv[6]}");
$treceZiua();
$rapSrv2 = Motor::ruleaza($db, $smtp, new BugetTrimitere(2000, null));
$rapSrv3 = Motor::ruleaza($db, $smtp, new BugetTrimitere(2000, null));
$peSrv = $pePersoana('limita.srv');
$verifica('B12 a doua zi: ceilalți 2 primesc emailul de serviciu, fiecare din cei 5 o singură dată; a șasea nu primește nimic (trimiterea ei era deja „unknown”) și locul ei se dă înapoi: numărătoarea 2; încă o trecere nu mai trimite nimic',
    ($rapSrv2['trimise'] ?? -1) === 2 && ($rapSrv3['trimise'] ?? -1) === 0 && count($peSrv) === 5 && max($peSrv) === 1 && !isset($peSrv['limita.srv006@exemplu.ro'])
    && $azi() === 2 && $istoricSrv() === 5
    && (int) $unu("SELECT COUNT(*) FROM automatizari_rulari WHERE automatizare_id = :a AND stare = 'terminata'", ['a' => $autSrv]) === 6,
    json_encode([$rapSrv2, $rapSrv3, $peSrv, $azi()]));
Flux::schimbaStarea($db, $autSrv, 'oprita');
// Scanările de serviciu din cron (DeclansatoareServicii, aici „Cotizația expiră curând”) doar pun rulări în coadă: în cronul
// adevărat emailurile lor pleacă tot înaintea campaniilor și din același buget al rulării (--per-run).
$autMembri = Flux::creeaza($db, 'Limita SMTP: cotizația expiră (serviciu)', 'cotizatie_expira', ['zile' => 14],
    [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]], null,
    ['e1' => ['nume' => 'Reamintire', 'subiect' => 'Cotizația expiră curând', 'blocuri' => [['type' => 'text', 'content' => 'Cotizația ta expiră pe {{data_expirarii}}.']]]]);
$pornireMembri = Flux::schimbaStarea($db, $autMembri, 'activa');
for ($i = 1; $i <= 3; $i++) {
    $db->prepare("INSERT INTO users (first_name, last_name, email, password_hash, account_status, account_active_until, created_at)
        VALUES ('Membru', 'Exemplu', :e, 'x', 'approved', NOW() + INTERVAL 5 DAY, NOW())")->execute(['e' => sprintf('limita.membru%03d@exemplu.ro', $i)]);
    $db->prepare("INSERT INTO account_verifications (user_id, profession_name, status, gdpr_accepted, confirmed_at)
        VALUES (:u, 'Categorie test', 'approved', 1, NOW())")->execute(['u' => (int) $db->lastInsertId()]);
}
Settings::save($db, ['automatizari_scanare_servicii' => '']);
$inainteOrdNl = count($pePersoana('limita.ordnl'));
$treceZiua();
$iesireMembri = $cronUnu('--seconds=240', '--per-run=4');
$verifica('B13 cronul newsletterului cu scanarea de serviciu (3 membri cu cotizația care expiră) și --per-run=4: cei 3 intră și primesc emailul înaintea campaniei, campania primește 1; ziua 4',
    $pornireMembri === [] && str_contains($iesireMembri, 'intrate_servicii=3') && count($pePersoana('limita.membru')) === 3
    && max($pePersoana('limita.membru')) === 1 && count($pePersoana('limita.ordnl')) - $inainteOrdNl === 1 && $azi() === 4 && $trimiteri($c5) === ['sent' => 6],
    json_encode([$pornireMembri, $iesireMembri, $pePersoana('limita.membru'), $azi()], JSON_UNESCAPED_UNICODE));
Flux::schimbaStarea($db, $autMembri, 'oprita');

// ── C. Fără efect în rest ────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== C. Fără efect în rest');
$db->exec('DELETE FROM email_trimise_zilnic');
$listaMare = $lista('Limita SMTP: fără limită', 'limita.fara', 150);
$c3 = $campanie('Limita SMTP: prin mail()', $listaMare);
$mailInainteC = glob($dosarMail . '/*.eml') ?: [];
$r3 = NewsletterService::sendCampaignNow($db, $c3, $smtpFara, 2000, null, 'admin');
$capturate = count(array_diff(glob($dosarMail . '/*.eml') ?: [], $mailInainteC));
$verifica('C1 SMTP ales, dar fără server (rezerva mail()): toți 150 pleacă deodată, nimic numărat',
    ($r3['sent'] ?? -1) === 150 && empty($r3['limita_zilnica']) && ($stareCampanie($c3)['status'] ?? '') === 'sent' && $capturate === 150
    && (int) $unu('SELECT COUNT(*) FROM email_trimise_zilnic') === 0, json_encode([$r3, $capturate]));
$puneLimita('0');
$c4 = $campanie('Limita SMTP: limita 0', $listaMare);
$inainteC4 = count($primite());
$r4 = NewsletterService::sendCampaignNow($db, $c4, $smtp, 2000, null, 'admin');
$puneLimita(null);
$verifica('C2 SMTP_LIMITA_ZILNICA=0: prin SMTP, toți 150 deodată, nimic numărat',
    ($r4['sent'] ?? -1) === 150 && count($primite()) - $inainteC4 === 150 && (int) $unu('SELECT COUNT(*) FROM email_trimise_zilnic') === 0, json_encode($r4));
LimitaSmtp::numara($db, $sendgrid);
$verifica('C3 SendGrid: rezervarea nu oprește și nu numără, numărarea nu scrie nimic', LimitaSmtp::rezerva($db, $sendgrid, 5) === ''
    && (int) $unu('SELECT COUNT(*) FROM email_trimise_zilnic') === 0);
Settings::save($db, ['email_delivery_method' => 'sendgrid']);
$senderSg = $cerere('GET', '/admin/emails/sender', $jarAdmin)['corp'];
$listaSg = $cerere('GET', '/admin/emails/newsletters?tab=campaigns', $jarAdmin)['corp'];
$verificareSg = json_decode($cerere('POST', '/admin/emails/builder/verificare', $jarAdmin, ['subject' => 'Noutăți', 'list_ids' => (string) $listaNl,
    'internet' => '0'])['corp'], true);
$verifica('C4 adminul cu SendGrid: fără rândul limitei, fără „continuă mâine”, fără estimare',
    !str_contains($senderSg, 'limita zilnică pentru SMTP') && !str_contains($senderSg, 'limita-smtp-azi') && !str_contains($listaSg, 'continuă mâine')
    && is_array($verificareSg) && ($verificareSg['estimare_smtp'] ?? 'x') === '' && str_contains($senderSg, 'Setări generale trimitere'));

// ── D. Curățenia ─────────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== D. Curățenia');
$puneLaLoc();
$pusLaLoc = true;
$verifica('baza pusă la loc: CHECKSUM TABLE identic pe fiecare tabel', $sumeBaza() === $sumeInainte,
    implode(', ', array_keys(array_diff_assoc($sumeBaza(), $sumeInainte))));
$verifica('serverul SMTP fals oprit, fișierele lui și emailurile capturate de test șterse', !is_dir($dosarLucru)
    && array_diff(glob($dosarMail . '/*.eml') ?: [], $mailInainte) === []);
$erori = is_file($fisierErori) ? (string) file_get_contents($fisierErori, false, null, $pozitieErori) : '';
$verifica('jurnalul PHP: niciun Warning, Notice sau Fatal nou', preg_match('/PHP (Warning|Notice|Fatal|Parse)/', $erori) !== 1, mb_substr($erori, 0, 1200));

$scrie('');
$scrie('Rezultat: ' . $trecute . ' trecute, ' . $esuate . ' eșuate. Raport: ' . $fisierRaport);
exit($esuate === 0 ? 0 : 1);
