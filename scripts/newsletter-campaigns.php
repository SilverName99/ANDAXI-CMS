<?php

declare(strict_types=1);

/**
 * Cron pentru newsletter. Rulează des (din 5 în 5 minute e suficient) și face
 * trei lucruri, în ordinea asta:
 *
 *  1. cu pluginul „Automatizări newsletter” pe site, duce mai departe fluxurile automate (App\Support\Automatizari\Motor;
 *     docs/PLUGINURI.md, „Automatizări newsletter”). Întâi ele, fiindcă țin de un moment (bun venit, după comandă,
 *     amintirea coșului);
 *  2. continuă campaniile rămase în curs — o listă de zeci de mii de abonați nu
 *     pleacă dintr-o singură execuție PHP, așa că trimiterea merge pe bucăți și
 *     fiecare rulare o duce mai departe de unde a rămas;
 *  3. pornește campaniile programate care au ajuns la scadență.
 *
 * Campaniile primesc ce au lăsat automatizările: din bugetul rulării (`--per-run`) și, cu trimiterea prin SMTP, din locurile
 * zilei. Cu trimiterea prin SMTP, toate trei se opresc la limita zilnică (App\Support\LimitaSmtp, implicit 110 emailuri pe zi,
 * ora României): fluxurile la pasul lor, campaniile „în curs”, iar a doua zi cronul continuă de unde au rămas.
 *
 * Campaniile oprite („Oprit”: serverul de email a refuzat mesaje la rând sau
 * lista a dispărut) NU se reiau singure; le repornește un om din admin, cu
 * „Reia trimiterea”, după ce vede motivul.
 *
 * `--seconds=` ține rularea sub limita de execuție a serverului: la expirare se
 * oprește curat, iar ce a rămas pleacă la următoarea trecere.
 *
 * Exemplu de cron (Hostinger), la fiecare 5 minute:
 *   /usr/bin/php /home/USER/domains/DOMENIU/public_html/scripts/newsletter-campaigns.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../bootstrap.php';

use App\Support\Database;
use App\Support\NewsletterService;
use App\Support\Paths;
use App\Support\Settings;

// Cronul e al unui plugin (config/plugins.php). Dacă licența site-ului nu-l
// are (sau, la cronurile care pornesc ceva nou, dacă pluginul se oprește),
// nu face nimic.
if (!\App\Support\Plugins::cronPermis(__FILE__)) {
    // Ieșire 0 când licența oprește pluginul; 2 când site-ul n-are licență (de văzut în monitorizare).
    [$mesajCron, $codCron] = \App\Support\Plugins::cronOprit(__FILE__);
    echo $mesajCron . "\n";
    exit($codCron);
}

$config = require __DIR__ . '/../config/app.php';
$db = Database::connection($config['db']);

if (!$db instanceof PDO) {
    fwrite(STDERR, "Conexiunea la baza de date nu este disponibila.\n");
    exit(1);
}

$limit = 20;        // câte campanii programate se pornesc într-o trecere
$perRun = 2000;     // câți destinatari, cel mult, per campanie per trecere
$seconds = 240;     // bugetul de timp al rulării

foreach ((array) ($argv ?? []) as $argument) {
    $argument = (string) $argument;
    if (str_starts_with($argument, '--limit=')) {
        $candidate = (int) substr($argument, 8);
        if ($candidate > 0 && $candidate <= 200) {
            $limit = $candidate;
        }
    }
    if (str_starts_with($argument, '--per-run=')) {
        $candidate = (int) substr($argument, 10);
        if ($candidate > 0 && $candidate <= 50000) {
            $perRun = $candidate;
        }
    }
    if (str_starts_with($argument, '--seconds=')) {
        $candidate = (int) substr($argument, 10);
        if ($candidate > 0 && $candidate <= 3600) {
            $seconds = $candidate;
        }
    }
}

// Două rulări suprapuse ar trimite de două ori acelorași oameni în fereastra
// dintre selecție și marcarea ca trimis. Lacătul e pe fișier: dacă rularea
// precedentă încă lucrează, aceasta iese fără să facă nimic.
$lockPath = Paths::stocare('newsletter-cron.lock');
$lock = @fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "Newsletter cron: ruleaza deja, ies.\n";
    exit(0);
}

@set_time_limit(0);
$deadline = time() + $seconds;

NewsletterService::ensureSchema($db);
$settings = Settings::all($db);

// Cererile de abonare neconfirmate în 30 de zile (dubla confirmare) se curăță.
try {
    NewsletterService::curataCereriExpirate($db);
} catch (Throwable) {
}

// Automatizările newsletterului (pluginul `automatizari`, 26 nov 2026): întâi, fiindcă țin de un moment (bun venit, după
// comandă, amintirea coșului), sub același lacăt, cu bugetul de trimiteri al rulării (--per-run) și până la același termen.
// Cu trimiterea prin SMTP își iau primele locurile zilei (App\Support\LimitaSmtp). Fără plugin pe site nu rulează nimic de aici.
$buget = new \App\Support\BugetTrimitere($perRun, $deadline);
$automatizari = null;
if (\App\Support\Plugins::vizibil('automatizari')) {
    try {
        $automatizari = \App\Support\Automatizari\Motor::ruleaza($db, $settings, $buget);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Automatizari: trecerea a eșuat (' . get_class($e) . ").\n");
    }
}

// Campaniile, cu ce au lăsat automatizările din bugetul rulării (limita pe campanie) și din locurile zilei; până la același
// termen. Când automatizările au folosit tot bugetul, campaniile continuă la trecerea următoare.
$perCampanie = $buget->ramase();
$continuate = $perCampanie > 0 ? NewsletterService::continueRunningCampaigns($db, $settings, $perCampanie, $deadline) : [];
// Cât pluginul „Newsletter” se oprește, campaniile pornite se termină, dar
// cele programate nu mai pornesc (rămân programate, pentru o eventuală repornire).
$programate = $perCampanie > 0 && \App\Support\Plugins::permiteInceput('newsletter')
    ? NewsletterService::sendDueScheduledCampaigns($db, $settings, $limit, $deadline, $perCampanie)
    : [];

// Ora ultimei rulări încheiate: lista de verificare din builder avertizează
// dacă cronul s-a oprit (fără el, programările nu pleacă).
try {
    Settings::save($db, ['newsletter_cron_ultima_rulare' => date('Y-m-d H:i:s')]);
} catch (Throwable) {
}

flock($lock, LOCK_UN);
fclose($lock);

echo 'Newsletter cron: ';
echo 'reluate=' . (int) ($continuate['resumed_campaigns'] ?? 0) . ', ';
echo 'terminate=' . (int) ($continuate['finished_campaigns'] ?? 0) . ', ';
echo 'programate_pornite=' . (int) ($programate['processed_campaigns'] ?? 0) . ', ';
echo 'trimise=' . ((int) ($continuate['sent'] ?? 0) + (int) ($programate['sent'] ?? 0)) . ', ';
echo 'esuate=' . ((int) ($continuate['failed'] ?? 0) + (int) ($programate['failed'] ?? 0)) . "\n";
if (is_array($automatizari)) {
    echo 'Automatizari: rulari=' . (int) $automatizari['rulari'] . ', trimise=' . (int) $automatizari['trimise']
        . ', esuate=' . (int) $automatizari['esuate'] . ', intrate_cos=' . (int) $automatizari['cosuri']
        . ', intrate_inactivi=' . (int) $automatizari['inactivi'] . ', intrate_servicii=' . (int) ($automatizari['servicii'] ?? 0) . "\n";
}
// Doar cu trimiterea prin SMTP (limita zilnică se aplică): câte au plecat azi din cât.
$limitaSmtp = \App\Support\LimitaSmtp::stare($db, $settings);
if ($limitaSmtp !== null) {
    echo 'Limita SMTP: azi=' . $limitaSmtp['trimise'] . '/' . $limitaSmtp['limita']
        . ($limitaSmtp['atinsa'] ? ', atinsa (restul pleaca maine)' : '') . "\n";
}
