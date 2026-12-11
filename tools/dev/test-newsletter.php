<?php

declare(strict_types=1);

/**
 * Testele newsletterului portat din codul vechi în WP-R din 30 oct 2026 (Bioscem e2e2d77 … 739f58c; codul vechi n-avea teste
 * scrise, doar verificările descrise în mesajele commit-urilor, refăcute aici), cu serverul de dezvoltare, pe baza de test.
 * Ce se vede în pagini și ce rămâne în bază după fiecare flux public sau din admin, față de codul Bioscem însuși, îl dovedește
 * comparația (tools/dev/compara-cu-baza.sh, cazurile „newsletter: …”); aici, ce nu se vede acolo:
 *
 *   tools/dev/php.sh tools/dev/test-newsletter.php
 *   tools/dev/php.sh tools/dev/test-newsletter.php --fara-browser
 *
 * A. Cheile: pragul cheii vechi scris de migrarea newsletter/0040; cheia de semnare aleatoare (Settings::secretGenerat), refăcută
 *    după ce e golită; ascunse din Settings::all și din Settings::save; IPv6 numărat pe /64; tokenul vechi doar sub prag; lista de
 *    verificare nu cere adrese din rețeaua serverului (SSRF).
 * B. Trimiterea (serverul de email care refuză e un port închis): oprirea după 5 respingeri, cel mult 3 încercări, cronul nu
 *    reia o campanie oprită sau o ciornă, lacătul campaniei (altă conexiune îl ține: nimic trimis), fiecare o singură dată, a
 *    doua apăsare refuzată, antetele List-Unsubscribe / List-Unsubscribe-Post.
 * C. Dubla confirmare: „pending” și emailul, limita pe adresă, pe IP (IPv6 /64), plafonul global și nota lui, linkul de
 *    dezabonare în afara plafonului, curățenia din cron.
 * D. Lista „nu trimite” (doar amprenta) și importurile care nu reactivează un dezabonat.
 * E. Pe site: GET-ul arată doar butonul, POST-ul „cu un clic” din antet dezabonează, tokenul vechi pe POST e refuzat, clicurile
 *    (cheia nouă, cheia veche peste prag), 12 cereri de abonare în paralel = un email, pluginul oprit.
 * F. Statistici newsletter, comenzile atribuite unei campanii (20 nov 2026): aceeași condiție ca totalul din card, cele mai noi
 *    întâi, paginile, linkul spre comandă (și spre coș), etichetele listei comenzilor, textul scris ca text; fără comenzi nimic
 *    nou; rolul emailuri și un site fără pluginul magazin nu văd panoul (nici datele clienților).
 * H. Builderul „C – clasic, curățat” (26 nov 2026), pe server: emailurile făcute cu builderul de dinainte (fiecare tip vechi de bloc,
 *    campaniile și șabloanele demo) ies octet cu octet ca la codul a4e8547 (NewsletterService de atunci, din git, sub alt nume), în
 *    afara subsolului; subsolul cu datele firmei, linkul de dezabonare și politica de confidențialitate; blocurile noi (logo, meniu,
 *    cod, produse); produsele „Automat” față de interogări scrise separat; recomandările pe abonat la o trimitere adevărată; „Produsele
 *    din ultima comandă” (H7a–H7c, 3 dec 2026: fiecare abonat, fără comenzi, exemplul, o trimitere cu blocul într-o coloană) și
 *    produsele într-o coloană (lățimile pentru Outlook); curățarea
 *    textului; ruta produselor; încărcarea pozelor din builder (CSRF, doar poze); paleta; Setări site → Datele firmei.
 * S. Șabloanele refăcute (30 nov 2026): fiecare șablon din „Alege un șablon” (ale magazinului, ale blogului, cele simple) se
 *    randează fără erori (în proces și prin ruta previzualizării), cu subsolul de dezabonare o singură dată, fără scripturi, cu
 *    text alternativ la poze; pozele de exemplu (fișierele, PNG, mici) și avertismentul „Ai lăsat imagini de exemplu”; poza și
 *    butonul „outlook” (lățimea în pixeli, tabelul, tabelul de 680 px doar cu ele); blocul „Articole blog” (cele mai noi
 *    publicate, categoria, fără ciorne, viitoare, șterse, doar pentru membri, fără articolul cu link deja în email; pluginul blog
 *    oprit: nimic); grupul „Blog” și blocul din paletă doar cu pluginul blog; o campanie trimisă în două loturi, cu un articol
 *    publicat între ele, trimite tuturor aceleași articole (cele de la începutul trimiterii), și „Vezi” le arată pe acestea (S8).
 * N. Blocul „Countdown” (3 dec 2026): normalizarea, emailul (imaginea semnată, linkul, textul alternativ), modul „până expiră codul”
 *    (semnul, abonatul, campania), imaginea prin server (200 image/gif, 60 de cadre, no-store, fără cookie; 404 la o semnătură greșită;
 *    un cadru după sfârșit), timpul și mărimea desenului, cache-ul, paleta, pluginul oprit.
 * Q. Builderul (11 dec 2026): „Tăiat” (butonul S, Ctrl+Shift+X; salvat și randat cu <s>), conturul și colțurile (pe caseta blocului, pe fiecare
 *    coloană; cheile doar când sunt folosite: fără ele octet cu octet ca înainte), „Păstrează coloanele și pe telefon” (un rând de tabel), blocul
 *    „Cod HTML” (HtmlEmailSigur: ce se scoate, ce rămâne, idempotența, CodActiv; stilurile puse pe elemente și cele rămase limitate la bloc; în
 *    email un singur </body>, al doilea <style> doar cu ele; aceleași liste pe pânză; lista de verificare; garda codului activ cu rolul emailuri;
 *    Q13: xmlns / xml:…, „<” în valori, CSS neechilibrat, <body> din comentarii, cod stricat idempotent, randarea fără minute întregi;
 *    Q14: nimic din codul lipit nu se mută peste subsolul cu dezabonarea — position, top / left, z-index, transform, margini negative).
 * G. Builderul în Chromium (tools/dev/newsletter-builder-browser.cjs), pe un newsletter nou, nesalvat: Desktop → Mobil → Editez →
 *    Desktop → Mobil → Desktop arată de fiecare dată emailul (680 / 375 px), într-un cadru izolat nou; înălțimea e a emailului; doar
 *    ultimul clic se pune; o eroare se spune; titlul pus într-o coloană se vede, cu eticheta lui; pânza e lipită și de aceeași înălțime
 *    ca emailul randat; scrisul pe pânză (bara de text, lipirea) și codul din panou care nu rulează; pozele trase și lipite; Anulează /
 *    Refă; tastatura; salvarea automată; 1366 px; „Alege un șablon” (G14–G19): miniaturile adevărate, tastatura, previzualizarea Desktop /
 *    Mobil, întrebarea peste un email cu conținut, Anulează, aceleași blocuri ca înainte, 390 px; mișcarea pe pânză (G20: aceeași ordine a
 *    blocurilor cu mișcarea pornită și cu „mișcare redusă”); „Produse” într-o secțiune cu 2 coloane, cu „Produsele din ultima comandă”
 *    (G23; fără „Produsele din coș”, care e doar la automatizările „Coș abandonat”: test-automatizari.php, B4b); „Tăiat” în bara de text (G7b),
 *    un cod rău într-un bloc „Cod HTML” care nu rulează în pagina adminului (G8b), blocurile noi cu pânza = emailul și pe telefon (G24).
 *    Fără Chromium: --fara-browser.
 * P. Popup-ul de abonare (public/assets/{css,js}/optin-popup.*) în Chromium (tools/dev/optin-popup-browser.cjs, 4 dec 2026), cu un
 *    antet de test ca al Biovitality: după „Mă abonez” mesajul rămâne (tot deschis după 5 s), cu „Închide”; Esc, fundalul, „×”;
 *    amânarea de 365 de zile; eroarea lasă formularul; înainte de abonare fundalul și Esc nu închid. Fără Chromium: --fara-browser.
 *
 * Toată baza (fiecare tabel) e pusă la loc la final, verificat cu CHECKSUM TABLE; la fel licența „toate”, sesiunile și emailurile
 * capturate. Raportul: $CMS_DEV_DIR/test-newsletter-raport.txt; cod de ieșire 0 doar dacă totul a trecut. Date inventate.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
require_once $radacina . '/bootstrap.php';
require_once __DIR__ . '/lib/salvari-admin.php';

use App\Support\Database;
use App\Support\Paths;
use App\Support\ResponseCache;
use App\Support\Settings;

$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$fisierRaport = $dosarDev . '/test-newsletter-raport.txt';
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
$scrie('Test newsletter (WP-R din 30 oct: codul vechi e2e2d77 … 739f58c) ANDAXI-CMS — ' . date('Y-m-d H:i:s') . ', PHP ' . PHP_VERSION);

$faraBrowser = in_array('--fara-browser', $argv, true);
$port = (int) (getenv('CMS_DEV_PORT') ?: '8701');
$baza = 'http://127.0.0.1:' . $port;

/**
 * O cerere spre serverul de dezvoltare; antetele cu numele scris mic. `$date`: un tablou (formular; cu un CURLFile devine
 * multipart) sau un text (corpul trimis așa, de exemplu JSON).
 */
$cerere = static function (string $metoda, string $cale, ?string $jar = null, array|string $date = [], array $antete = [], int $timeout = 60) use ($baza): array {
    $primite = [];
    $c = curl_init(str_starts_with($cale, 'http') ? $cale : $baza . $cale);
    curl_setopt_array($c, [
        CURLOPT_CUSTOMREQUEST => $metoda,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_NOPROXY => '*',
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => $antete,
        CURLOPT_HEADERFUNCTION => static function ($c, string $linie) use (&$primite): int {
            if (str_contains($linie, ':')) {
                [$nume, $valoare] = explode(':', $linie, 2);
                $primite[strtolower(trim($nume))] = trim($valoare);
            }
            return strlen($linie);
        },
    ]);
    if ($metoda === 'POST') {
        $multipart = is_array($date) && array_filter($date, static fn ($v): bool => $v instanceof CURLFile) !== [];
        curl_setopt($c, CURLOPT_POSTFIELDS, is_string($date) || $multipart ? $date : http_build_query($date));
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

// Serverul de dezvoltare: îl pornește testul dacă nu merge.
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
if (!$db instanceof PDO || (int) $db->query('SELECT COUNT(*) FROM newsletter_subscribers')->fetchColumn() < 20) {
    $scrie('EROARE: baza de test nu are datele demo; rulează întâi tools/dev/instaleaza.sh');
    exit(1);
}
$unu = static function (string $sql, array $param = []) use ($db): string {
    $stmt = $db->prepare($sql);
    $stmt->execute($param);
    $valoare = $stmt->fetchColumn();
    return $valoare === false || $valoare === null ? '' : (string) $valoare;
};

// ── Instantaneul întregii baze: fiecare tabel, pus la loc la final și verificat cu CHECKSUM TABLE.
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
$dosarMail = $dosarDev . '/mail';
@mkdir($dosarMail, 0775, true);
$mailInainte = glob($dosarMail . '/*.eml') ?: [];
$uploadsInainte = [];
foreach (['gallery', 'documente'] as $sub) {
    $uploadsInainte[$sub] = glob(Paths::uploads($sub) . '/*') ?: [];
}
$fatalLog = Paths::stocare('logs') . '/fatal.log';
$fatalInainte = is_file($fatalLog) ? (string) file_get_contents($fatalLog) : null;
$cacheTmpInainte = glob(Paths::stocare('cache/pages') . '/*.tmp') ?: [];

$parolaAdmin = trim((string) @file_get_contents($dosarDev . '/admin-parola.txt'));
$adminEmail = (string) (getenv('CMS_DEV_ADMIN_EMAIL') ?: 'admin@exemplu.ro');
$jarAdmin = $dosarDev . '/test-newsletter-admin-' . getmypid() . '.txt';
$jarClient = $dosarDev . '/test-newsletter-client-' . getmypid() . '.txt';
$licentaSchimbata = false;
$fisiereTest = [];
$procese = [];
$dosarLucru = $dosarDev . '/test-newsletter-' . getmypid();
@mkdir($dosarLucru, 0700, true);

$puneLaLoc = static function () use (&$licentaSchimbata, &$fisiereTest, &$procese, $db, $tabeleBaza, $instantaneu, $radacina, $jarAdmin,
    $jarClient, $sesiuniInainte, $amPornitServerul, $dosarMail, $mailInainte, $uploadsInainte, $fatalLog, $fatalInainte, $dosarLucru): void {
    foreach ($procese as $proces) {
        if (is_resource($proces)) {
            $stare = proc_get_status($proces);
            if (($stare['running'] ?? false) && (int) ($stare['pid'] ?? 0) > 0) {
                exec('pkill -TERM -P ' . (int) $stare['pid'] . ' 2>/dev/null');
                posix_kill((int) $stare['pid'], SIGTERM);
            }
            proc_close($proces);
        }
    }
    $procese = [];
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
    foreach (array_diff(glob($dosarMail . '/*.eml') ?: [], $mailInainte) as $mail) {
        @unlink($mail);
    }
    foreach ($uploadsInainte as $sub => $inainte) {
        foreach (array_diff(glob(Paths::uploads($sub) . '/*') ?: [], $inainte) as $fisier) {
            is_dir($fisier) ? exec('rm -rf ' . escapeshellarg($fisier)) : @unlink($fisier);
        }
    }
    if ($fatalInainte === null) {
        @unlink($fatalLog);
    } else {
        file_put_contents($fatalLog, $fatalInainte);
    }
    foreach ($fisiereTest as $fisier) {
        @unlink($fisier);
    }
    $fisiereTest = [];
    exec('rm -rf ' . escapeshellarg($dosarLucru));
    @unlink($jarAdmin);
    @unlink($jarClient);
    if ($amPornitServerul) {
        exec(escapeshellarg($radacina . '/tools/dev/server.sh') . ' --opreste >/dev/null 2>&1');
    }
};
register_shutdown_function(static function () use ($puneLaLoc): void {
    $puneLaLoc();
});

$logareAdmin = static function () use ($cerere, $jarAdmin, $adminEmail, $parolaAdmin): bool {
    @unlink($jarAdmin);
    $r = $cerere('POST', '/admin/login', $jarAdmin, ['email' => $adminEmail, 'password' => $parolaAdmin]);
    return $r['cod'] === 302 && str_starts_with((string) ($r['antete']['location'] ?? ''), '/admin');
};
$setare = static function (string $cheie, ?string $valoare) use ($db): void {
    if ($valoare === null) {
        $db->prepare('DELETE FROM settings WHERE `key` = :k')->execute(['k' => $cheie]);
    } else {
        $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
            ->execute(['k' => $cheie, 'v' => $valoare]);
    }
    ResponseCache::purgePageCache();
};
$licenta = static function (string ...$argumente) use ($radacina, &$licentaSchimbata): bool {
    exec(escapeshellarg($radacina . '/tools/dev/php.sh') . ' ' . escapeshellarg($radacina . '/tools/dev/licenta.php') . ' '
        . implode(' ', array_map('escapeshellarg', $argumente)) . ' 2>&1', $iesire, $cod);
    $licentaSchimbata = $argumente !== ['toate'];
    ResponseCache::purgePageCache();
    return $cod === 0;
};
/** Mesajul flash din sesiune, citit din pagina următoare. */
$flash = static function (string $html): string {
    // Din WP-31 adminul arată mesajul cu componenta mesaj (id ax-mesaj-succes / ax-mesaj-eroare); paginile site-ului, ca înainte.
    if (preg_match('#<div class="adm-mesaj [^"]*" id="ax-mesaj-(?:succes|eroare)"[^>]*>(.*?)</div>\s*</div>#s', $html, $m) === 1) {
        return trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8'));
    }
    return preg_match('#<section class="panel" style="border-color:\#(?:34d399|fca5a5);[^"]*">(.*?)</section>#s', $html, $m) === 1
        ? trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8')) : '';
};
/** Emailurile capturate după un moment (fișierele noi din dosarul de mail), cel mai nou la final. */
$mailuriNoi = static function (array $dinainte) use ($dosarMail): array {
    $noi = array_values(array_diff(glob($dosarMail . '/*.eml') ?: [], $dinainte));
    sort($noi);
    return array_map(static fn (string $f): string => (string) file_get_contents($f), $noi);
};
/** Un antet dintr-un email capturat (prima apariție, fără continuările de rând). */
$antetMail = static function (string $eml, string $nume): string {
    $cap = (string) preg_split("/\r?\n\r?\n/", $eml, 2)[0];
    return preg_match('/^' . preg_quote($nume, '/') . ':\s*(.*)$/mi', $cap, $m) === 1 ? trim($m[1]) : '';
};
/** Pornește un proces în fundal (oprit la final); întoarce resursa. */
$porneste = static function (array $comanda, array $mediu = []) use (&$procese): mixed {
    $proces = proc_open($comanda, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipe, null, array_merge(getenv(), $mediu));
    if (is_resource($proces)) {
        $procese[] = $proces;
    }
    return $proces;
};

$ns = \App\Support\NewsletterService::class;
/** O metodă privată a lui NewsletterService (cheile, tokenurile, lacătul). */
$privat = static fn (string $metoda, mixed ...$argumente): mixed => (new ReflectionMethod($ns, $metoda))->invoke(null, ...$argumente);
/** Uită cheia și pragul ținute minte în proces (după ce testul le schimbă în bază). */
$uita = static function () use ($ns): void {
    foreach (['cheieSemnare' => null, 'limitaVeche' => null] as $proprietate => $valoare) {
        (new ReflectionProperty($ns, $proprietate))->setValue(null, $valoare);
    }
};
$b64 = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
$tokenCu = static fn (int $id, string $email, string $cheie): string => $b64($id . '|' . strtolower($email)) . '.'
    . $b64(hash_hmac('sha256', $b64($id . '|' . strtolower($email)), $cheie, true));
$setari = Settings::all($db);

// Datele testului: o listă cu 6 abonați inventați și o ciornă trimisă doar lor.
$db->exec("INSERT INTO newsletter_lists (name, description, is_default) VALUES ('Lista testului newsletter', 'test', 0)");
$listaTest = (int) $db->lastInsertId();
$abonatiTest = [];
for ($k = 1; $k <= 6; $k++) {
    $db->prepare('INSERT INTO newsletter_subscribers (email, name, status) VALUES (?, ?, \'active\')')->execute([sprintf('nltest%02d@exemplu.ro', $k), 'Test ' . $k]);
    $abonatiTest[] = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO newsletter_list_subscribers (list_id, subscriber_id) VALUES (?, ?)')->execute([$listaTest, end($abonatiTest)]);
}
$campanieNoua = static function (string $nume) use ($db, $listaTest): int {
    $db->prepare('INSERT INTO newsletter_campaigns (name, template_type, subscriber_list_id, subject, html_content, status)
        VALUES (?, \'newsletter\', ?, \'Subiect de test\', \'<p>Salut <a href="https://exemplu.ro/x?a=1&amp;b=2">link</a></p>\', \'draft\')')
        ->execute([$nume, $listaTest]);
    return (int) $db->lastInsertId();
};

// =====================================================================
$scrie('');
$scrie('== A. Cheile, pragul, adresele (codul vechi 9aae46a, fd07fc3, 739f58c)');
$verifica('A1 migrarea newsletter/0040 a scris pragul cheii vechi pe baza nouă: {"campanie":0,"abonat":0} (un site nou n-are linkuri vechi)',
    $unu("SELECT value FROM settings WHERE `key` = 'newsletter_cheie_limita'") === '{"campanie":0,"abonat":0}');
$db->exec("DELETE FROM settings WHERE `key` = 'newsletter_cheie_semnare'");
$uita();
$cheie1 = $privat('cheieSemnare');
$db->exec("UPDATE settings SET `value` = '' WHERE `key` = 'newsletter_cheie_semnare'");
$uita();
$cheie2 = $privat('cheieSemnare');
$uita();
$verifica('A2 cheia de semnare: 64 hex aleatoare, făcută la prima semnare; golită (ca pe copia de verificare), alta nouă, o singură dată',
    preg_match('/^[0-9a-f]{64}$/', $cheie1) === 1 && preg_match('/^[0-9a-f]{64}$/', $cheie2) === 1 && $cheie1 !== $cheie2
    && $privat('cheieSemnare') === $cheie2 && $unu("SELECT value FROM settings WHERE `key` = 'newsletter_cheie_semnare'") === $cheie2);
Settings::save($db, ['newsletter_cheie_semnare' => 'scris-din-formular', 'newsletter_cheie_limita' => 'x']);
$toate = Settings::all($db);
$verifica('A3 cheia și pragul nu ies prin Settings::all și nu se scriu cu Settings::save (Settings::CHEI_ASCUNSE)',
    !isset($toate['newsletter_cheie_semnare']) && !isset($toate['newsletter_cheie_limita'])
    && $unu("SELECT value FROM settings WHERE `key` = 'newsletter_cheie_semnare'") === $cheie2);
$verifica('A4 limita pe IP: IPv4 pe adresă, IPv6 pe rețeaua /64', $ns::cheieIp('198.51.100.7') === '198.51.100.7'
    && $ns::cheieIp('2001:db8:1:2:aaaa::1') === '2001:db8:1:2::/64' && $ns::cheieIp('2001:db8:1:2:bbbb::9') === '2001:db8:1:2::/64');
$cheieVeche = $privat('cheieVeche');
$db->exec("UPDATE settings SET `value` = '{\"campanie\":0,\"abonat\":" . $abonatiTest[2] . "}' WHERE `key` = 'newsletter_cheie_limita'");
$uita();
$sub = $privat('parseUnsubscribeToken', $tokenCu($abonatiTest[0], 'nltest01@exemplu.ro', $cheieVeche));
$peste = $privat('parseUnsubscribeToken', $tokenCu($abonatiTest[4], 'nltest05@exemplu.ro', $cheieVeche));
$nou = $privat('parseUnsubscribeToken', $tokenCu($abonatiTest[4], 'nltest05@exemplu.ro', $cheie2));
$verifica('A5 tokenul vechi e crezut doar pentru abonații de sub prag (și marcat „vechi”), cel nou pentru oricine, unul falsificat deloc',
    ($sub['vechi'] ?? null) === true && $peste === null && ($nou['vechi'] ?? null) === false
    && $privat('parseUnsubscribeToken', $tokenCu($abonatiTest[0], 'nltest01@exemplu.ro', str_repeat('0', 64))) === null);
$ipPublic = static fn (string $u): ?string => (new ReflectionMethod(\App\Support\NewsletterVerificare::class, 'ipPublic'))->invoke(null, $u);
$neRefuzate = array_filter(['http://127.0.0.1/x', 'http://10.1.2.3/', 'http://192.168.1.1/', 'http://169.254.169.254/latest', 'http://100.64.0.1/',
    'https://8.8.8.8:8443/', 'ftp://8.8.8.8/'], static fn (string $u): bool => $ipPublic($u) !== null);
$verifica('A6 lista de verificare nu cere adrese din rețeaua serverului (SSRF): buclă, private, link-local, CGNAT, alt port, altă schemă',
    $neRefuzate === [] && $ipPublic('http://8.8.8.8/') === '8.8.8.8', implode(', ', $neRefuzate));

// =====================================================================
$scrie('');
$scrie('== B. Trimiterea: o singură dată, încercările, oprirea (codul vechi e2e2d77, 9aae46a)');
$pica = ['email_delivery_method' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => '9', 'smtp_encryption' => 'none'] + $setari;
$c1 = $campanieNoua('Test: serverul refuză');
$r = $ns::sendCampaignNow($db, $c1, $pica, 100, null, 'admin');
$rand = $db->query('SELECT status, last_error FROM newsletter_campaigns WHERE id = ' . $c1)->fetch(PDO::FETCH_ASSOC);
$trimiteri = $db->query('SELECT status, attempts FROM newsletter_campaign_sends WHERE campaign_id = ' . $c1)->fetchAll(PDO::FETCH_ASSOC);
$verifica('B1 după 5 respingeri la rând campania trece în „Oprit”, cu motivul; 5 adrese „failed” cu o încercare, a șasea neatinsă',
    ($r['paused'] ?? false) === true && ($rand['status'] ?? '') === 'paused' && str_contains((string) $rand['last_error'], 'Serverul de email a refuzat 5')
    && count($trimiteri) === 5 && array_unique(array_map(static fn (array $t): string => $t['status'] . '/' . $t['attempts'], $trimiteri)) === ['failed/1'],
    json_encode([$r, $rand, $trimiteri], JSON_UNESCAPED_UNICODE));
$verifica('B2 cronul nu reia singur o campanie oprită (pornire „cron” doar din „sending”), nici o ciornă',
    !empty($ns::sendCampaignNow($db, $c1, $pica, 100, null, 'cron')['nepornit'])
    && !empty($ns::sendCampaignNow($db, $campanieNoua('Test: ciornă'), $setari, 100, null, 'cron')['nepornit']));
$ns::sendCampaignNow($db, $c1, $pica, 100, null, 'admin');
$ns::sendCampaignNow($db, $c1, $pica, 100, null, 'admin');
$incercari = $db->query('SELECT MAX(attempts) FROM newsletter_campaign_sends WHERE campaign_id = ' . $c1)->fetchColumn();
$verifica('B3 o adresă respinsă se reîncearcă de cel mult 3 ori: după 3 treceri nu mai e de servit',
    (int) $incercari === 3 && $ns::remainingCount($db, $c1, [$listaTest]) === 1, 'încercări ' . $incercari . ', rămase ' . $ns::remainingCount($db, $c1, [$listaTest]));
$c2 = $campanieNoua('Test: lacăt ocupat');
$alta = new PDO('mysql:host=localhost;dbname=' . (string) $app['db']['database'] . ';charset=utf8mb4', (string) $app['db']['username'],
    (string) $app['db']['password']);
$alta->query("SELECT GET_LOCK(" . $alta->quote($privat('numeLacat', $db, $c2)) . ', 0)')->fetchColumn();
$ocupat = $ns::sendCampaignNow($db, $c2, $setari, 100, null, 'admin');
$alta->query("SELECT RELEASE_LOCK(" . $alta->quote($privat('numeLacat', $db, $c2)) . ')');
$alta = null;
$mailuriC2 = $mailuriNoi($mailInainte);
$r2 = $ns::sendCampaignNow($db, $c2, $setari, 100, null, 'admin');
$r3 = null;
try {
    $ns::sendCampaignNow($db, $c2, $setari, 100, null, 'admin');
} catch (RuntimeException $e) {
    $r3 = $e->getMessage();
}
$mailuriCampanie = array_values(array_filter(array_diff_key($mailuriNoi($mailInainte), $mailuriC2),
    static fn (string $m): bool => str_contains($m, 'Subiect de test') || str_contains($m, '=?UTF-8?B?')));
$verifica('B4 cât altcineva ține lacătul campaniei, „Trimite acum” nu trimite nimic (busy); apoi fiecare din cei 6 o singură dată, iar a doua '
    . 'apăsare e refuzată („deja trimis”)', !empty($ocupat['busy']) && ($ocupat['sent'] ?? -1) === 0 && ($r2['sent'] ?? 0) === 6
    && ($r2['finished'] ?? false) === true && is_string($r3) && str_contains($r3, 'deja trimis')
    && (int) $unu('SELECT COUNT(*) FROM newsletter_campaign_sends WHERE campaign_id = ' . $c2 . ' AND status = \'sent\' AND attempts = 1') === 6,
    json_encode([$ocupat, $r2, $r3], JSON_UNESCAPED_UNICODE));
// Emailul campaniei: antetele de dezabonare (RFC 8058), linkul personal, clicurile cu „&” decodat.
$emlCampanie = '';
foreach ($mailuriNoi($mailInainte) as $eml) {
    if (str_contains($eml, 'List-Unsubscribe-Post') && str_contains($eml, 'nltest01@exemplu.ro')) {
        $emlCampanie = $eml;
    }
}
$linkDezabonare = preg_match('/^List-Unsubscribe:\s*<([^>]+)>/mi', $emlCampanie, $m) === 1 ? $m[1] : '';
$verifica('B5 newsletterul are List-Unsubscribe (linkul personal, cu adresa completă) și List-Unsubscribe-Post: List-Unsubscribe=One-Click',
    str_starts_with($linkDezabonare, rtrim((string) getenv('APP_URL'), '/') . '/newsletter/unsubscribe/')
    && $antetMail($emlCampanie, 'List-Unsubscribe-Post') === 'List-Unsubscribe=One-Click', mb_substr($emlCampanie, 0, 600));

// =====================================================================
$scrie('');
$scrie('== C. Dubla confirmare și limitele (codul vechi 7123076, f56a3b5, 739f58c)');
$cerereA = static fn (string $email, string $ip) => $ns::cerereAbonare($db, $listaTest, $email, 'Persoană', $ip, $setari)['stare'];
$db->exec('DELETE FROM newsletter_cereri_confirmare');
$p1 = $cerereA('limita-adresa@exemplu.ro', '203.0.113.5');
$p2 = $cerereA('limita-adresa@exemplu.ro', '203.0.113.6');
$verifica('C1 o adresă nouă devine „pending” (nu „active”) și primește emailul; a doua cerere în 5 minute nu mai trimite',
    $p1 === 'trimis' && $p2 === 'limita_adresa' && $unu("SELECT status FROM newsletter_subscribers WHERE email = 'limita-adresa@exemplu.ro'") === 'pending'
    && (int) $unu("SELECT COUNT(*) FROM email_send_history WHERE recipient = 'limita-adresa@exemplu.ro' AND email_type = 'newsletter_confirmare'") === 1);
$scrieCereri = static function (int $cate, ?string $ip, string $tip) use ($db): void {
    $ins = $db->prepare('INSERT INTO newsletter_cereri_confirmare (email_hash, ip, tip, created_at) VALUES (?, ?, ?, NOW())');
    for ($k = 0; $k < $cate; $k++) {
        $ins->execute([hash('sha256', $tip . $k . microtime()), $ip, $tip]);
    }
};
$scrieCereri(20, '2001:db8:1:2::/64', 'abonare');
$verifica('C2 limita pe IP (20 pe oră) numără IPv6 pe rețeaua /64: altă adresă din aceeași /64 e refuzată, una din altă /64 trece',
    $cerereA('ipv6-a@exemplu.ro', '2001:db8:1:2:aaaa::1') === 'limita_ip' && $cerereA('ipv6-b@exemplu.ro', '2001:db8:1:3::1') === 'trimis');
$db->exec('DELETE FROM newsletter_cereri_confirmare');
$db->exec("DELETE FROM settings WHERE `key` = 'newsletter_limita_globala_atinsa'");
$scrieCereri(\App\Support\NewsletterService::LIMITA_GLOBALA_ORA, null, 'abonare');
$global = $cerereA('globala@exemplu.ro', '203.0.113.9');
$verifica('C3 plafonul global (' . \App\Support\NewsletterService::LIMITA_GLOBALA_ORA . ' confirmări pe oră) oprește cererile și se vede în admin '
    . '(newsletter_limita_globala_atinsa)', $global === 'limita_globala' && $unu("SELECT value FROM settings WHERE `key` = 'newsletter_limita_globala_atinsa'") !== '');
$db->exec("UPDATE settings SET `value` = '{\"campanie\":1000000,\"abonat\":1000000}' WHERE `key` = 'newsletter_cheie_limita'");
$uita();
$mailuriInainteLink = $mailuriNoi($mailInainte);
$stareLink = $ns::trimiteLinkDezabonare($db, $tokenCu($abonatiTest[1], 'nltest02@exemplu.ro', $cheieVeche), '203.0.113.10', $setari);
$verifica('C4 emailul „linkul tău de dezabonare” nu intră în plafonul global (nimeni nu poate bloca o dezabonare): pleacă, cu linkul nou',
    $stareLink === 'gata' && (int) $unu("SELECT COUNT(*) FROM email_send_history WHERE recipient = 'nltest02@exemplu.ro' AND email_type = 'newsletter_link_dezabonare'") === 1
    && $unu('SELECT status FROM newsletter_subscribers WHERE id = ' . $abonatiTest[1]) === 'active');
// Curățenia din cron: cererile neconfirmate mai vechi de 30 de zile.
$db->exec("UPDATE newsletter_subscribers SET pending_at = NOW() - INTERVAL 31 DAY WHERE email = 'limita-adresa@exemplu.ro'");
$db->exec("UPDATE newsletter_subscribers SET status = 'unsubscribed', pending_at = NOW() - INTERVAL 31 DAY WHERE id = " . $abonatiTest[5]);
$db->exec("UPDATE newsletter_cereri_confirmare SET created_at = NOW() - INTERVAL 3 DAY LIMIT 5");
$inainteCereri = (int) $unu('SELECT COUNT(*) FROM newsletter_cereri_confirmare');
$sterse = $ns::curataCereriExpirate($db);
$verifica('C5 curățenia: adresa neconfirmată în 30 de zile se șterge (și din liste), dezabonatul rămâne (fără pending_at), jurnalul pierde rândurile de peste 2 zile',
    $sterse >= 1 && $unu("SELECT COUNT(*) FROM newsletter_subscribers WHERE email = 'limita-adresa@exemplu.ro'") === '0'
    && $unu('SELECT CONCAT(status, \'/\', COALESCE(pending_at, \'NULL\')) FROM newsletter_subscribers WHERE id = ' . $abonatiTest[5]) === 'unsubscribed/NULL'
    && (int) $unu('SELECT COUNT(*) FROM newsletter_cereri_confirmare') === $inainteCereri - 5);

// =====================================================================
$scrie('');
$scrie('== D. Abonații: lista „nu trimite”, importurile nu reactivează (codul vechi e2e2d77, 7123076)');
$ns::suprima($db, 'Sters.Test@Exemplu.ro ');
$refuz = '';
try {
    $ns::subscribeToList($db, $listaTest, 'sters.test@exemplu.ro', 'X');
} catch (\App\Support\AdresaSuprimata $e) {
    $refuz = $e->getMessage();
}
$verifica('D1 lista „nu trimite” ține doar amprenta adresei normalizate; adăugarea din admin sau din import e refuzată (AdresaSuprimata)',
    $refuz !== '' && $unu("SELECT motiv FROM newsletter_suprimate WHERE email_hash = '" . hash('sha256', 'sters.test@exemplu.ro') . "'") === 'stergere_admin'
    && (int) $unu("SELECT COUNT(*) FROM newsletter_suprimate WHERE email_hash LIKE '%@%'") === 0);
$ns::subscribeToList($db, $listaTest, 'nltest06@exemplu.ro', '');
$verifica('D2 un import (adăugare fără consimțământ nou) nu reactivează un dezabonat și nu-i șterge numele',
    $unu('SELECT CONCAT(status, \'/\', name) FROM newsletter_subscribers WHERE id = ' . $abonatiTest[5]) === 'unsubscribed/Test 6');

// =====================================================================
$scrie('');
$scrie('== E. Pe site: dezabonarea, clicurile, formularul, pluginul oprit');
$verifica('E1 logarea adminului', $logareAdmin());
$cheieAcum = $privat('cheieSemnare');
$tokenNou = $tokenCu($abonatiTest[2], 'nltest03@exemplu.ro', $cheieAcum);
$get = $cerere('GET', '/newsletter/unsubscribe/' . rawurlencode($tokenNou));
$verifica('E2 GET pe linkul de dezabonare arată doar butonul „Confirm dezabonarea” (noindex) și nu dezabonează',
    $get['cod'] === 200 && str_contains($get['corp'], 'Confirm dezabonarea</button>') && ($get['antete']['x-robots-tag'] ?? '') === 'noindex'
    && $unu('SELECT status FROM newsletter_subscribers WHERE id = ' . $abonatiTest[2]) === 'active');
$unClic = $cerere('POST', $linkDezabonare, null, ['List-Unsubscribe' => 'One-Click']);
$verifica('E3 POST-ul „cu un clic” al clientului de email, la linkul din List-Unsubscribe, dezabonează (text simplu, 200)',
    $unClic['cod'] === 200 && trim($unClic['corp']) === 'Dezabonat' && $unu('SELECT status FROM newsletter_subscribers WHERE id = ' . $abonatiTest[0]) === 'unsubscribed');
$vechiPost = $cerere('POST', '/newsletter/unsubscribe/' . rawurlencode($tokenCu($abonatiTest[3], 'nltest04@exemplu.ro', $cheieVeche)), null, ['x' => '1']);
$verifica('E4 un POST direct cu tokenul vechi e refuzat (403) și nu dezabonează', $vechiPost['cod'] === 403
    && $unu('SELECT status FROM newsletter_subscribers WHERE id = ' . $abonatiTest[3]) === 'active');
// Clicurile: semnate cu cheia nouă duc mai departe (cu „&” decodat) și pun cookie-ul de atribuire; cu cheia veche doar sub prag.
$c3 = $campanieNoua('Test: clicuri');
$url = 'https://exemplu.ro/x?a=1&amp;b=2';
$semn = static fn (string $cheie, int $camp, string $u): string => $b64(hash_hmac('sha256', 'click|' . $camp . '|' . $abonatiTest[4] . '|' . $u, $cheie, true));
// nl_cid e un cookie de statistici (bannerul de cookie-uri pe categorii): doar cu acordul pentru ele.
$clicFaraAcord = $cerere('GET', '/newsletter/track/click/' . $c3 . '/' . $abonatiTest[4] . '/' . $semn($cheieAcum, $c3, $url) . '?url=' . rawurlencode($url));
$clicNou = $cerere('GET', '/newsletter/track/click/' . $c3 . '/' . $abonatiTest[4] . '/' . $semn($cheieAcum, $c3, $url) . '?url=' . rawurlencode($url), null, [],
    ['Cookie: ' . \App\Support\CookieConsent::nume() . '=' . \App\Support\CookieConsent::valoare(['statistici'])]);
$db->exec("UPDATE settings SET `value` = '{\"campanie\":0,\"abonat\":1000000}' WHERE `key` = 'newsletter_cheie_limita'");
$clicVechi = $cerere('GET', '/newsletter/track/click/' . $c3 . '/' . $abonatiTest[4] . '/' . $semn($cheieVeche, $c3, $url) . '?url=' . rawurlencode($url));
$verifica('E5 clicul semnat cu cheia nouă duce la adresă („&amp;” decodat) cu cookie-ul nl_cid (cu acordul pentru statistici; fără el, '
    . 'aceeași adresă, fără cookie); semnat cu cheia veche pentru o campanie de după prag: prima pagină, fără cookie', $clicNou['cod'] === 302
    && $clicFaraAcord['cod'] === 302 && ($clicFaraAcord['antete']['location'] ?? '') === 'https://exemplu.ro/x?a=1&b=2'
    && !str_contains((string) ($clicFaraAcord['antete']['set-cookie'] ?? ''), 'nl_cid') && ($clicNou['antete']['location'] ?? '') === 'https://exemplu.ro/x?a=1&b=2'
    && str_contains((string) ($clicNou['antete']['set-cookie'] ?? ''), 'nl_cid=' . $c3) && $clicVechi['cod'] === 302
    && rtrim((string) ($clicVechi['antete']['location'] ?? ''), '/') === rtrim((string) getenv('APP_URL'), '/')
    && !str_contains((string) ($clicVechi['antete']['set-cookie'] ?? ''), 'nl_cid'), json_encode([$clicNou['antete'], $clicVechi['antete']]));
// Formularul public: cereri în paralel pentru aceeași adresă trimit un singur email (rezervarea sub lacăt).
$db->prepare('INSERT INTO newsletter_optin_forms (name, slug, list_id, fields_json, is_active) VALUES (?, ?, ?, ?, 1)')
    ->execute(['Formularul testului', 'formular-test-nl', $listaTest, json_encode([['type' => 'email', 'name' => 'email', 'required' => 1]])]);
$db->exec('DELETE FROM newsletter_cereri_confirmare');
$multi = curl_multi_init();
$manere = [];
for ($k = 0; $k < 12; $k++) {
    $h = curl_init('http://127.0.0.1:' . $port . '/newsletter/optin/formular-test-nl');
    curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['email' => 'paralel@exemplu.ro', 'response' => 'json']),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT => 30]);
    curl_multi_add_handle($multi, $h);
    $manere[] = $h;
}
do {
    curl_multi_exec($multi, $active);
    curl_multi_select($multi, 0.2);
} while ($active);
$coduri = array_map(static fn ($h): int => (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), $manere);
foreach ($manere as $h) {
    curl_multi_remove_handle($multi, $h);
    curl_close($h);
}
curl_multi_close($multi);
$verifica('E6 12 cereri de abonare în paralel pentru aceeași adresă: un singur email de confirmare și un singur rând în jurnal (lacătul)',
    (int) $unu("SELECT COUNT(*) FROM email_send_history WHERE recipient = 'paralel@exemplu.ro' AND email_type = 'newsletter_confirmare'") === 1
    && (int) $unu('SELECT COUNT(*) FROM newsletter_cereri_confirmare') === 1 && array_diff($coduri, [200]) === [], implode(',', $coduri));
// Pluginul oprit: doar linkurile din newsletterele trimise mai au răspuns.
$licenta('toate', 'newsletter=oprit');
$tokenOprit = $tokenCu($abonatiTest[3], 'nltest04@exemplu.ro', $cheieAcum);
$gresit = $cerere('GET', '/newsletter/unsubscribe/nu-e-bun.zzz');
$bun = $cerere('POST', '/newsletter/unsubscribe/' . rawurlencode($tokenOprit), null, ['List-Unsubscribe' => 'One-Click']);
$confirmare = $cerere('GET', '/newsletter/confirmare/ceva.zzz');
$verificare = $cerere('POST', '/admin/emails/builder/verificare', $jarAdmin, ['subject' => 'x', 'list_ids' => (string) $listaTest]);
$licenta('toate', 'catalog=oprit', 'magazin=oprit');
$builderFaraCatalog = $cerere('GET', '/admin/emails/builder?type=campaign&id=' . $c3, $jarAdmin);
$licenta('toate');
$builderCuCatalog = $cerere('GET', '/admin/emails/builder?type=campaign&id=' . $c3, $jarAdmin);
$verifica('E8 șabloanele newsletterului fără catalog pe site: niciun card de produs, butonul duce la prima pagină („Vezi site-ul”); cu catalogul, '
    . 'cardurile cu „Vezi produsul”', $builderFaraCatalog['cod'] === 200 && !str_contains($builderFaraCatalog['corp'], 'Vezi produsul')
    && str_contains($builderFaraCatalog['corp'], 'Vezi site-ul') && str_contains($builderCuCatalog['corp'], 'Vezi produsul'),
    $builderFaraCatalog['cod'] . ' ' . $builderCuCatalog['cod']);
$verifica('E7 newsletterul oprit: un link nevalid dă pagina 404 a site-ului, dezabonarea „cu un clic” merge (mereu deschisă), confirmarea '
    . 'abonării și lista de verificare din admin nu (garda)', $gresit['cod'] === 404 && !isset($gresit['antete']['x-andaxi-garda'])
    && $bun['cod'] === 200 && trim($bun['corp']) === 'Dezabonat' && $confirmare['cod'] === 404 && isset($confirmare['antete']['x-andaxi-garda'])
    && $verificare['cod'] === 403, json_encode([$gresit['cod'], $bun['cod'], $confirmare['cod'], $verificare['cod']]));

// =====================================================================
$scrie('');
$scrie('== F. Statistici newsletter: comenzile atribuite unei campanii (20 nov 2026)');
// O campanie trimisă și 28 de comenzi demo atribuite ei: una anulată și una cu plata neconfirmată (nu se numără), una mutată în
// coș (se numără, ca în card), una cu un nume și o adresă care ar strica pagina dacă n-ar fi scrise ca text.
$cF = $campanieNoua('Test: comenzi atribuite');
$db->exec("UPDATE newsletter_campaigns SET status = 'sent', sent_at = NOW() WHERE id = " . $cF);
$cGoala = $campanieNoua('Test: fără comenzi');
$db->exec("UPDATE newsletter_campaigns SET status = 'sent', sent_at = NOW() WHERE id = " . $cGoala);
$idsF = array_map('intval', $db->query('SELECT id FROM orders WHERE deleted_at IS NULL ORDER BY id LIMIT 28')->fetchAll(PDO::FETCH_COLUMN));
$db->exec("UPDATE orders SET nl_campaign_id = " . $cF . ", status = 'completed' WHERE id IN (" . implode(',', $idsF) . ')');
$db->exec("UPDATE orders SET status = 'processing' WHERE id = " . $idsF[4]);
$db->exec("UPDATE orders SET status = 'pending' WHERE id = " . $idsF[5]);
$db->exec("UPDATE orders SET status = 'cancelled' WHERE id = " . $idsF[0]);
$db->exec("UPDATE orders SET status = 'pending_payment' WHERE id = " . $idsF[1]);
$db->exec('UPDATE orders SET deleted_at = NOW() WHERE id = ' . $idsF[2]);
$db->prepare('UPDATE orders SET billing_first_name = :n, billing_last_name = :p, billing_email = :e WHERE id = :id')
    ->execute(['n' => '<img src=x onerror=alert(1)>', 'p' => 'Proba', 'e' => 'ana&"proba"@exemplu.ro', 'id' => $idsF[3]]);
$undeF = 'o.nl_campaign_id = :c AND o.status NOT IN ("cancelled","refunded","failed","returned","trash","pending_payment")';
$asteptateF = $db->prepare('SELECT o.order_number FROM orders o WHERE ' . $undeF . ' ORDER BY o.created_at DESC, o.id DESC');
$asteptateF->execute(['c' => $cF]);
$asteptateF = array_map('strval', $asteptateF->fetchAll(PDO::FETCH_COLUMN));
$nrInCos = $unu('SELECT order_number FROM orders WHERE id = ' . $idsF[2]);
$numereExcluse = [$unu('SELECT order_number FROM orders WHERE id = ' . $idsF[0]), $unu('SELECT order_number FROM orders WHERE id = ' . $idsF[1])];
$adresaF = '/admin/emails/newsletters?tab=stats&campaign_id=' . $cF;
/** Numerele de comandă din panou, în ordine, și linkurile lor. */
$randuriF = static function (string $html): array {
    preg_match_all('#<td class="ac-nr">\s*<a class="nl-stats-ancora" href="([^"]*)">([^<]*)</a>#', $html, $m);
    return ['numere' => array_map(static fn (string $v): string => html_entity_decode($v, ENT_QUOTES), $m[2]), 'linkuri' => $m[1]];
};
$verifica('F1 logarea adminului', $logareAdmin());
$p1 = $cerere('GET', $adresaF, $jarAdmin);
$p2 = $cerere('GET', $adresaF . '&com_page=2', $jarAdmin);
$r1 = $randuriF($p1['corp']);
$r2 = $randuriF($p2['corp']);
$verifica('F2 cardul „Venituri atribuite”: „N comenzi” e o ancoră spre panoul „Comenzile atribuite (N)”, cu N numărat cu aceeași condiție '
    . '(fără cea anulată și cea cu plata neconfirmată, cu cea din coș)', $p1['cod'] === 200 && count($asteptateF) === 26
    && str_contains($p1['corp'], '<a class="nl-stats-ancora" href="#nl-comenzi-panel">26 comenzi</a>')
    && str_contains($p1['corp'], '<div class="nl-stats-panel" id="nl-comenzi-panel">')
    && str_contains($p1['corp'], 'Comenzile atribuite (26)</p>'), $p1['cod'] . ' ' . count($asteptateF));
$verifica('F3 lista: cele mai noi întâi, 25 pe pagină, a doua pagină cu restul (com_page=2, ancora panoului), aceleași comenzi ca în card',
    count($r1['numere']) === 25 && count($r2['numere']) === 1 && array_merge($r1['numere'], $r2['numere']) === $asteptateF
    && str_contains($p1['corp'], 'Pagina 1 din 2 — 26 comenzi') && str_contains($p1['corp'], 'com_page=2#nl-comenzi-panel')
    && array_intersect($numereExcluse, array_merge($r1['numere'], $r2['numere'])) === [],
    json_encode([count($r1['numere']), count($r2['numere'])]));
$toateLinkurile = array_combine(array_merge($r1['numere'], $r2['numere']), array_merge($r1['linkuri'], $r2['linkuri']));
$nrObisnuit = $asteptateF[0] === $nrInCos ? $asteptateF[1] : $asteptateF[0];
$verifica('F4 numărul duce la comanda din Admin → Comenzi (căutată după număr); cea mutată în coș, la coș, cu eticheta „în coș”',
    ($toateLinkurile[$nrObisnuit] ?? '') === '/admin/orders?q=' . rawurlencode($nrObisnuit)
    && ($toateLinkurile[$nrInCos] ?? '') === '/admin/orders/trash' && str_contains($p1['corp'] . $p2['corp'], 'title="Mutată în coș din Admin → Comenzi">în coș</span>'),
    json_encode([$nrObisnuit => $toateLinkurile[$nrObisnuit] ?? null, $nrInCos => $toateLinkurile[$nrInCos] ?? null]));
// Rândul unei comenzi: data, clientul (ca în lista comenzilor), totalul, starea și plata cu etichetele listei comenzilor.
$randRef = $db->query('SELECT order_number, created_at, billing_first_name, billing_last_name, billing_email, total, status, payment_method
    FROM orders WHERE id = ' . $idsF[5])->fetch(PDO::FETCH_ASSOC);
$etichetaPlata = ['cod' => 'Ramburs', 'euplatesc' => 'Card', 'stripe' => 'Card', 'btipay' => 'Card BT', 'card' => 'Card', 'bank_transfer' => 'OP'];
$etichetaStare = ['pending' => 'În așteptare', 'processing' => 'În procesare', 'completed' => 'Finalizată'];
$htmlRand = '';
foreach ([$p1['corp'], $p2['corp']] as $corpF) {
    if (preg_match('#<tr>\s*<td class="ac-nr">\s*<a class="nl-stats-ancora" href="[^"]*">' . preg_quote(htmlspecialchars((string) $randRef['order_number'], ENT_QUOTES), '#')
        . '</a>.*?</tr>#s', $corpF, $mr) === 1) {
        $htmlRand = $mr[0];
    }
}
$verifica('F5 un rând: data și ora plasării, clientul și adresa lui, totalul, starea și plata cu etichetele din lista comenzilor',
    $htmlRand !== '' && str_contains($htmlRand, '<td class="ac-data">' . date('d.m.Y H:i', (int) strtotime((string) $randRef['created_at'])) . '</td>')
    && str_contains($htmlRand, '<strong>' . htmlspecialchars(\App\Support\CustomerDisplay::nume((string) $randRef['billing_first_name'],
        (string) $randRef['billing_last_name'], (string) $randRef['billing_email']), ENT_QUOTES) . '</strong>')
    && str_contains($htmlRand, '<span class="nl-stats-mic">' . htmlspecialchars((string) $randRef['billing_email'], ENT_QUOTES) . '</span>')
    && str_contains($htmlRand, '<strong>' . number_format((float) $randRef['total'], 2) . ' RON</strong>')
    && str_contains($htmlRand, '>' . ($etichetaStare[(string) $randRef['status']] ?? '?') . '</span>')
    && str_contains($htmlRand, '<td class="ac-plata">' . ($etichetaPlata[strtolower((string) $randRef['payment_method'])] ?? '?') . '</td>'),
    mb_substr(strip_tags($htmlRand), 0, 400));
$verifica('F6 numele și adresa clientului sunt scrise ca text (niciun <img> din numele comenzii)',
    !str_contains($p1['corp'] . $p2['corp'], '<img src=x onerror') && str_contains($p1['corp'] . $p2['corp'], '&lt;img src=x onerror=alert(1)&gt; Proba')
    && str_contains($p1['corp'] . $p2['corp'], 'ana&amp;&quot;proba&quot;@exemplu.ro'));
$goala = $cerere('GET', '/admin/emails/newsletters?tab=stats&campaign_id=' . $cGoala, $jarAdmin);
$verifica('F7 o campanie fără comenzi atribuite: cardul fără „comenzi” și fără panou (pagina ca înainte)', $goala['cod'] === 200
    && str_contains($goala['corp'], '<div class="nl-kpi-sub"></div>') && !str_contains($goala['corp'], 'nl-comenzi-panel'));
// Rolul emailuri vede statisticile newsletterului, dar nu și Admin → Comenzi: nici lista, nici datele clienților.
$jarEmailuri = $dosarLucru . '/jar-emailuri.txt';
$logareEmailuri = $cerere('POST', '/admin/login', $jarEmailuri, ['email' => 'emailuri@exemplu.ro', 'password' => $parolaAdmin]);
$rolEmailuri = $cerere('GET', $adresaF, $jarEmailuri);
$comenziEmailuri = $cerere('GET', '/admin/orders', $jarEmailuri);
$emailuriClienti = $db->query('SELECT DISTINCT billing_email FROM orders WHERE nl_campaign_id = ' . $cF)->fetchAll(PDO::FETCH_COLUMN);
$scapate = array_values(array_filter($emailuriClienti, static fn ($e): bool => str_contains($rolEmailuri['corp'], htmlspecialchars((string) $e, ENT_QUOTES))));
$verifica('F8 rolul emailuri (fără Admin → Comenzi): vede cardul cu „26 comenzi” ca text, fără ancoră, fără panou și fără nicio adresă de client',
    $logareEmailuri['cod'] === 302 && $comenziEmailuri['cod'] === 302 && $rolEmailuri['cod'] === 200
    && str_contains($rolEmailuri['corp'], '<div class="nl-kpi-sub">26 comenzi</div>') && !str_contains($rolEmailuri['corp'], 'nl-comenzi-panel')
    && $scapate === [], json_encode([$logareEmailuri['cod'], $comenziEmailuri['cod'], $rolEmailuri['cod'], $scapate]));
// Fără pluginul magazin, Admin → Comenzi nu există: nici panoul (garda paginii comenzilor, Plugins::adresaVizibila).
$licenta('toate', 'magazin=oprit');
$faraMagazin = $cerere('GET', $adresaF, $jarAdmin);
$licenta('toate');
$verifica('F9 fără pluginul magazin (fără Admin → Comenzi): cardul ca text, fără panou', $faraMagazin['cod'] === 200
    && str_contains($faraMagazin['corp'], '<div class="nl-kpi-sub">26 comenzi</div>') && !str_contains($faraMagazin['corp'], 'nl-comenzi-panel'),
    (string) $faraMagazin['cod']);

// =====================================================================
$scrie('');
$scrie('== H. Builderul „C – clasic, curățat” pe server: emailurile vechi, blocurile noi, produsele, subsolul, încărcarea (26 nov 2026)');
/** Partea HTML a unui email capturat: corpul după antete (mail()) sau partea base64 din MIME (OrderMailer, SMTP). */
$corpMail = static function (string $eml): string {
    $parti = preg_split("/\r?\n\r?\n/", $eml, 2);
    if (str_contains((string) ($parti[1] ?? ''), '<body')) {
        return (string) $parti[1];
    }
    preg_match_all('/Content-Transfer-Encoding: base64\r?\n\r?\n([A-Za-z0-9+\/=\r\n]+)/', $eml, $m);
    foreach ($m[1] as $bucata) {
        $html = (string) base64_decode(preg_replace('/\s+/', '', $bucata), true);
        if (str_contains($html, '<body')) {
            return $html;
        }
    }
    return '';
};
$faraSubsol = static fn (string $h): string => (string) preg_replace('/<!-- newsletter-unsubscribe-footer:start -->.*?<!-- newsletter-unsubscribe-footer:end -->/s', '', $h);
// Codul de dinainte de builderul nou (a4e8547, linia comună): NewsletterService de atunci, sub alt nume, în același proces.
$bazaBuilder = 'a4e8547';
$codVechi = (string) shell_exec('git -C ' . escapeshellarg($radacina) . ' show ' . $bazaBuilder . ':src/Support/NewsletterService.php 2>/dev/null');
$areVechi = str_contains($codVechi, 'final class NewsletterService');
if ($areVechi) {
    $fisierVechi = $dosarLucru . '/NewsletterServiceBaza.php';
    // __DIR__ (config/app.php) e al codului de acum: fișierul stă în dosarul testului.
    file_put_contents($fisierVechi, str_replace(['final class NewsletterService', '__DIR__'],
        ['final class NewsletterServiceBaza', var_export($radacina . '/src/Support', true)], $codVechi));
    require_once $fisierVechi;
}
$vechi = '\\App\\Support\\NewsletterServiceBaza';
// Emailuri făcute cu builderul de dinainte: fiecare tip vechi de bloc, cu formele vechi ale coloanelor, textele cu etichetele
// editorului, linkuri markdown și adrese scrise direct, fonturi, fundaluri cu imagine, ascunderea pe dispozitive, blocuri fără chei.
$blocuriVechi = [
    [['type' => 'header', 'content' => "Ofertă <b>specială</b>\nla ceaiuri", 'align' => 'center', 'font_size' => 32, 'font_size_mobile' => 24,
        'background' => '#2d7d5f', 'text_color' => '#ffffff', 'font_family' => 'georgia', 'padding_top' => 20, 'padding_bottom' => 20],
     ['type' => 'text', 'content' => "Salut <i>tuturor</i> & <u>bine</u> ați venit!\n[Vezi oferta](https://exemplu.ro/oferta) sau www.exemplu.ro/x\n<s>vechi</s> <strong>nou</strong> <em>e</em>",
        'align' => 'left', 'font_size' => 16, 'font_size_mobile' => 14, 'background' => '#ffffff', 'text_color' => '#333333', 'padding_left' => 28, 'padding_right' => 28],
     ['type' => 'image', 'image_url' => '/uploads/demo/ceai-de-menta.png', 'alt' => 'Ceai', 'width' => 80, 'link_url' => '/magazin', 'border_radius' => 6],
     ['type' => 'button', 'label' => 'Cumpără', 'url' => '/magazin', 'button_color' => '#dc2626', 'btn_pad_v' => 12, 'btn_pad_h' => 30, 'radius' => 4],
     ['type' => 'divider', 'line_color' => '#cccccc', 'width' => 60, 'thickness' => 2, 'padding_top' => 8],
     ['type' => 'spacer', 'height' => 18, 'background' => '#f9fafb', 'hide_mobile' => 1],
     ['type' => 'quote', 'content' => "Cel mai bun <b>ceai</b>\nde până acum", 'author' => 'Ana', 'hide_desktop' => 1],
     ['type' => 'social', 'links' => [['platform' => 'facebook', 'url' => 'https://facebook.com/x'], ['platform' => 'necunoscut', 'url' => '']], 'icon_size' => 28],
     ['type' => 'video', 'video_url' => 'https://www.youtube.com/watch?v=abc', 'thumbnail_url' => '/uploads/video-thumbs/x.jpg', 'title' => 'Clip', 'label' => '▶ Vezi'],
     ['type' => 'text', 'content' => 'Fond', 'bg_image' => '/uploads/demo/ceai-de-menta.png', 'bg_size' => 'contain', 'hide_tablet' => 1]],
    [['type' => 'columns_2', 'background' => '#f0fdf4', 'padding_left' => 12, 'columns' => [
        [['type' => 'header', 'content' => 'Stânga', 'background' => '', 'text_color' => '#1f2937', 'align' => 'left'], ['type' => 'image', 'image_url' => '/uploads/demo/ceai-de-tei.png']],
        [['type' => 'button', 'label' => 'Dreapta', 'url' => 'https://exemplu.ro'], ['type' => 'spacer', 'height' => 8]]]],
     ['type' => 'columns_3', 'columns_content' => ['unu', ['doi', 'trei'], ['type' => 'text', 'content' => 'patru']]],
     ['type' => 'columns_2_6040', 'content_columns' => [[['type' => 'text', 'content' => 'Șaizeci']], []]],
     ['type' => 'columns_2_3070', 'columns' => [[], [['type' => 'divider']]]],
     ['type' => 'necunoscut', 'content' => 'devine text'],
     ['content' => 'fără tip'],
     'nu e bloc'],
    [],
];
$campaniiDemo = $db->query("SELECT subject, blocks_json FROM newsletter_campaigns WHERE blocks_json IS NOT NULL AND blocks_json NOT IN ('', '[]')
    UNION ALL SELECT subject, blocks_json FROM newsletter_templates WHERE blocks_json IS NOT NULL AND blocks_json NOT IN ('', '[]')")->fetchAll(PDO::FETCH_ASSOC);
// Doar cele făcute numai din tipurile de dinainte (o campanie făcută între timp cu blocurile noi nu e „veche”).
$tipuriVechi = ['header', 'text', 'image', 'video', 'button', 'quote', 'social', 'divider', 'spacer', 'columns_2', 'columns_2_6040', 'columns_2_4060',
    'columns_2_7030', 'columns_2_3070', 'columns_3'];
$doarVechi = static function (mixed $lista) use (&$doarVechi, $tipuriVechi): bool {
    foreach (is_array($lista) ? $lista : [] as $bloc) {
        if (is_array($bloc) && isset($bloc['type']) && (!in_array($bloc['type'], $tipuriVechi, true)
            || (isset($bloc['columns']) && is_array($bloc['columns']) && !$doarVechi(array_merge(...array_values(array_filter($bloc['columns'], 'is_array'))))))) {
            return false;
        }
    }
    return true;
};
foreach ($campaniiDemo as $rand) {
    $blocuriDemo = json_decode((string) $rand['blocks_json'], true) ?: [];
    if ($doarVechi($blocuriDemo)) {
        $blocuriVechi[] = $blocuriDemo;
    }
}
$identice = 0;
$diferite = [];
foreach ($blocuriVechi as $k => $blocuri) {
    if (!$areVechi) {
        break;
    }
    $cuSubsolV = $vechi::renderHtmlFromBlocks($blocuri, 'Subiect ' . $k);
    $cuSubsolN = $ns::renderHtmlFromBlocks($blocuri, 'Subiect ' . $k);
    $faraV = $vechi::renderHtmlFromBlocks($blocuri, 'Subiect ' . $k, false);
    $faraN = $ns::renderHtmlFromBlocks($blocuri, 'Subiect ' . $k, false);
    $normV = json_encode($vechi::normalizeBlocks($blocuri));
    $normN = json_encode($ns::normalizeBlocks($blocuri));
    if ($faraSubsol($cuSubsolV) === $faraSubsol($cuSubsolN) && $faraV === $faraN && $normV === $normN
        && substr_count($cuSubsolN, 'newsletter-unsubscribe-footer:start') === 1) {
        $identice++;
    } else {
        $diferite[] = $k;
    }
}
$verifica('H1 emailurile făcute cu builderul de dinainte (' . count($blocuriVechi) . ': fiecare tip vechi de bloc, coloanele în formele vechi, '
    . 'campaniile și șabloanele demo) ies octet cu octet ca la codul ' . $bazaBuilder . ': HTML-ul fără subsol, emailul de comandă (fără subsol) și '
    . 'blocurile normalizate; doar subsolul e altul', $areVechi && $diferite === [] && $identice === count($blocuriVechi),
    $areVechi ? 'diferite: ' . json_encode($diferite) : 'nu găsesc codul ' . $bazaBuilder . ' în git');
// Subsolul: datele firmei din setări (inventate), linkul de dezabonare personal, politica de confidențialitate doar spre o pagină publicată.
$setare('gdpr_operator_nume', 'Firma Demo SRL');
$setare('gdpr_operator_sediu', 'Str. Exemplu 10, Cluj-Napoca');
$setare('gdpr_operator_regcom', 'J12/0000/2020');
$setare('gdpr_operator_cui', 'RO00000000');
$setare('account_gdpr_url', '/politica-de-confidentialitate');
$ns::uitaDateSubsol();
$paginaPolitica = (int) $unu("SELECT COUNT(*) FROM pages WHERE slug = 'politica-de-confidentialitate' AND is_published = 1 AND deleted_at IS NULL");
$linkTest = rtrim((string) getenv('APP_URL'), '/') . '/newsletter/unsubscribe/TOKEN-TEST';
$subsol = $ns::withNewsletterFooter('<html><body><p>x</p></body></html>', $linkTest);
$verifica('H2 subsolul automat: denumirea, sediul, Reg. Com., CUI-ul, de ce primește omul emailul, butonul „Dezabonează-mă” cu linkul '
    . 'personal (neschimbat), politica de confidențialitate spre pagina publicată, între semnele de până acum', $paginaPolitica === 1
    && str_contains($subsol, '<!-- newsletter-unsubscribe-footer:start -->') && str_contains($subsol, '<!-- newsletter-unsubscribe-footer:end -->')
    && str_contains($subsol, '<b style="color:#334155;">Firma Demo SRL</b> &middot; Str. Exemplu 10, Cluj-Napoca &middot; Reg. Com. J12/0000/2020 &middot; CUI RO00000000')
    && str_contains($subsol, 'Primești acest email pentru că adresa ta e abonată la newsletterul')
    && str_contains($subsol, '<a href="' . htmlspecialchars($linkTest, ENT_QUOTES) . '" style="display:inline-block;padding:8px 14px;border:1px solid #cbd5e1;border-radius:999px;background:#ffffff;color:#334155;font-weight:600;text-decoration:none;">Dezabonează-mă</a>')
    && str_contains($subsol, 'href="' . rtrim((string) getenv('APP_URL'), '/') . '/politica-de-confidentialitate"'), $subsol);
$setare('account_gdpr_url', '/pagina-care-nu-exista');
$setare('gdpr_operator_cui', '');
$ns::uitaDateSubsol();
$subsolTest = $ns::withNewsletterFooter('<html><body><p>x</p></body></html>', '#test', true);
$lipsa = $ns::dateSubsol()['lipsa'];
$verifica('H3 fără pagina politicii nu apare linkul (nu un link spre 404), un câmp gol lipsește din subsol și e numit în avertisment; emailul '
    . 'de test: „Email de test – linkul de dezabonare este inactiv.”, fără buton', !str_contains($subsolTest, 'Politica de confidențialitate')
    && !str_contains($subsolTest, 'CUI') && str_contains($subsolTest, 'Email de test – linkul de dezabonare este inactiv.')
    && !str_contains($subsolTest, 'Dezabonează-mă') && $lipsa === ['CUI-ul'], json_encode($lipsa, JSON_UNESCAPED_UNICODE));
$setare('gdpr_operator_cui', 'RO00000000');
$setare('account_gdpr_url', '/politica-de-confidentialitate');
$ns::uitaDateSubsol();
// Blocurile noi: logo, meniu, cod de reducere, produse alese, în HTML de email (stiluri pe elemente, tabele pentru Outlook).
$produseDemo = $db->query("SELECT id, name, slug, price, image_url FROM products WHERE deleted_at IS NULL AND is_active = 1
    AND image_url LIKE '/uploads/%' ORDER BY id LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
$baza = rtrim((string) getenv('APP_URL'), '/');
$blocuriNoi = [
    ['type' => 'logo', 'background' => '#ffffff', 'width' => 150, 'padding_top' => 20, 'padding_bottom' => 16],
    ['type' => 'logo', 'image_url' => '/uploads/demo/ceai-de-menta.png', 'width' => 120, 'link_url' => '/magazin', 'align' => 'left'],
    ['type' => 'menu', 'background' => '#0f766e', 'text_color' => '#ffffff', 'items' => [['label' => 'Ceaiuri', 'url' => '/categorie/ceaiuri'],
        ['label' => 'Rău', 'url' => 'javascript:alert(1)'], ['label' => '', 'url' => '/gol']]],
    ['type' => 'coupon', 'code' => 'TOAMNA20', 'content' => 'Folosește <b>codul</b>:', 'note' => 'Până duminică', 'border_color' => 'red;background:url(x)'],
    ['type' => 'products', 'mod' => 'manual', 'pe_rand' => 2, 'title' => 'Alese de noi', 'produse' => array_map(static fn (array $p): array =>
        ['id' => (int) $p['id'], 'name' => 'nume vechi', 'image_url' => '', 'url' => '', 'price' => 1], $produseDemo)],
];
$htmlNoi = $ns::renderHtmlFromBlocks($blocuriNoi, 'Blocuri noi', false);
$numeSite = \App\Support\BrandedEmail::brandName(Settings::all($db));
$okProduse = $produseDemo !== [];
foreach ($produseDemo as $p) {
    $okProduse = $okProduse && str_contains($htmlNoi, '>' . htmlspecialchars((string) $p['name'], ENT_QUOTES) . '</div>')
        && str_contains($htmlNoi, 'href="' . $baza . '/produs/' . rawurlencode((string) $p['slug']) . '"')
        && str_contains($htmlNoi, 'src="' . $baza . (string) $p['image_url'] . '"');
}
$verifica('H4 blocurile noi în email: logo-ul site-ului (fără logo, numele magazinului) cu link spre prima pagină, logo ales cu link, meniul '
    . '(linkurile complete; javascript: → „#”; o etichetă goală nu apare), codul de reducere (o culoare care nu e culoare nu ajunge în stil), '
    . 'produsele alese cu datele de acum din catalog (numele, poza, linkul), 2 pe rând, cu tabel pentru Outlook, fără script',
    str_contains($htmlNoi, 'href="' . $baza . '/" target="_blank"') && str_contains($htmlNoi, '>' . htmlspecialchars($numeSite, ENT_QUOTES) . '</span>')
    && str_contains($htmlNoi, '<img src="' . $baza . '/uploads/demo/ceai-de-menta.png" alt="' . htmlspecialchars($numeSite, ENT_QUOTES) . '" width="120"')
    && str_contains($htmlNoi, 'href="' . $baza . '/categorie/ceaiuri"') && str_contains($htmlNoi, '<a href="#" target="_blank"') && !str_contains($htmlNoi, 'javascript:')
    && !str_contains($htmlNoi, '/gol"') && str_contains($htmlNoi, '>TOAMNA20</div>') && str_contains($htmlNoi, 'Folosește <b>codul</b>:')
    && !str_contains($htmlNoi, 'url(x)') && str_contains($htmlNoi, 'border:2px dashed #2d7d5f')
    && $okProduse && !str_contains($htmlNoi, 'nume vechi') && str_contains($htmlNoi, 'max-width:300px')
    && str_contains($htmlNoi, '<!--[if mso]><table role="presentation"') && !str_contains($htmlNoi, '<script'), mb_substr($htmlNoi, 0, 600));
// Produsele „Automat”: aceeași alegere ca o interogare scrisă separat.
\App\Support\ProduseEmail::uita();
$stariFara = "'cancelled','failed','refunded','returned','pending_payment'";
$cuPoza = "p.image_url IS NOT NULL AND p.image_url <> '' AND p.image_url NOT LIKE '%.svg'";
$vanduteAsteptat = array_map('intval', $db->query("SELECT p.id FROM products p INNER JOIN (SELECT oi.product_id, SUM(oi.quantity) q FROM order_items oi
    INNER JOIN orders o ON o.id = oi.order_id WHERE o.deleted_at IS NULL AND o.status NOT IN ($stariFara) AND o.created_at >= NOW() - INTERVAL 365 DAY
    GROUP BY oi.product_id) v ON v.product_id = p.id WHERE p.deleted_at IS NULL AND p.is_active = 1 AND COALESCE(p.hidden_in_catalog, 0) = 0 AND $cuPoza
    ORDER BY v.q DESC, p.id DESC LIMIT 4")->fetchAll(PDO::FETCH_COLUMN));
$noiAsteptat = array_map('intval', $db->query("SELECT p.id FROM products p WHERE p.deleted_at IS NULL AND p.is_active = 1 AND COALESCE(p.hidden_in_catalog, 0) = 0
    AND $cuPoza ORDER BY p.created_at DESC, p.id DESC LIMIT 4")->fetchAll(PDO::FETCH_COLUMN));
$catTest = (int) $unu("SELECT p.category_id FROM products p WHERE p.deleted_at IS NULL AND p.is_active = 1 AND p.category_id IS NOT NULL AND $cuPoza
    GROUP BY p.category_id ORDER BY COUNT(*) DESC LIMIT 1");
$dinCat = array_map('intval', $db->query("SELECT p.id FROM products p WHERE p.deleted_at IS NULL AND p.is_active = 1 AND (p.category_id = $catTest
    OR EXISTS (SELECT 1 FROM product_category_links l WHERE l.product_id = p.id AND l.category_id = $catTest))")->fetchAll(PDO::FETCH_COLUMN));
$idRedus = (int) $unu("SELECT p.id FROM products p WHERE p.deleted_at IS NULL AND p.is_active = 1 AND $cuPoza ORDER BY p.id DESC LIMIT 1");
$db->exec('UPDATE products SET sale_price = ROUND(price * 0.5, 2) WHERE id = ' . $idRedus);
$ids = static fn (array $lista): array => array_map(static fn (array $p): int => (int) $p['id'], $lista);
$rez = static fn (array $bloc): array => \App\Support\ProduseEmail::rezolva($db, $bloc + ['mod' => 'auto', 'numar' => 4]);
$rVandute = $ids($rez(['sursa' => 'vandute', 'zile' => 365]));
$rNoi = $ids($rez(['sursa' => 'noi']));
$rCat = $ids($rez(['sursa' => 'categorie', 'categorie_id' => $catTest]));
$rReduse = $rez(['sursa' => 'reduse']);
$verifica('H5 produsele „Automat”, alese la trimitere: cele mai vândute în N zile (fără comenzile anulate, eșuate, rambursate, returnate, '
    . 'neplătite), cele noi, din categorie (principală sau suplimentară), reduse acum (cea mai mare reducere întâi, cu prețul vechi); doar '
    . 'active, cu poză', count($vanduteAsteptat) === 4 && $rVandute === $vanduteAsteptat && $rNoi === $noiAsteptat
    && $rCat !== [] && array_diff($rCat, $dinCat) === [] && ($rReduse[0]['id'] ?? 0) === $idRedus && ($rReduse[0]['old_price'] ?? null) !== null
    && (float) $rReduse[0]['price'] < (float) $rReduse[0]['old_price'],
    json_encode([$rVandute, $vanduteAsteptat, $rNoi, $noiAsteptat, $rCat, $ids($rReduse), $idRedus]));
// Recomandările pe abonat: nlrec1 are o comandă recentă (o comandă demo mutată pe adresa lui), nlrec2 n-are niciuna.
$comandaRec = (int) $unu("SELECT o.id FROM orders o INNER JOIN order_items oi ON oi.order_id = o.id INNER JOIN products p ON p.id = oi.product_id
    WHERE o.deleted_at IS NULL AND o.status = 'completed' AND p.category_id IS NOT NULL GROUP BY o.id ORDER BY o.id LIMIT 1");
$db->exec("UPDATE orders SET billing_email = 'nlrec1@exemplu.ro', created_at = NOW() WHERE id = " . $comandaRec);
$cumparate = array_map('intval', $db->query('SELECT product_id FROM order_items WHERE order_id = ' . $comandaRec)->fetchAll(PDO::FETCH_COLUMN));
$categoriiCumparate = array_map('intval', $db->query('SELECT DISTINCT category_id FROM products WHERE id IN (' . implode(',', $cumparate) . ')')->fetchAll(PDO::FETCH_COLUMN));
$candidati = array_map('intval', $db->query('SELECT p.id FROM products p WHERE p.deleted_at IS NULL AND p.is_active = 1 AND ' . $cuPoza
    . ' AND p.id NOT IN (' . implode(',', $cumparate) . ') AND (p.category_id IN (' . implode(',', $categoriiCumparate) . ')'
    . ' OR EXISTS (SELECT 1 FROM product_category_links l WHERE l.product_id = p.id AND l.category_id IN (' . implode(',', $categoriiCumparate) . ')))')->fetchAll(PDO::FETCH_COLUMN));
$blocRec = ['type' => 'products', 'mod' => 'auto', 'sursa' => 'recomandate', 'numar' => 2, 'pe_rand' => 2, 'title' => 'Pentru tine'];
$rec1 = $ids(\App\Support\ProduseEmail::rezolva($db, $blocRec, 'NLrec1@exemplu.ro'));
$rec2 = $ids(\App\Support\ProduseEmail::rezolva($db, $blocRec, 'nlrec2@exemplu.ro'));
$vandute90 = $ids($rez(['sursa' => 'vandute', 'zile' => 90, 'numar' => 2]));
$cuSemn = $ns::renderHtmlFromBlocks([$blocRec], 'Rec', true, true);
$verifica('H6 „Recomandate fiecărui abonat”: din categoriile ultimei lui comenzi, fără ce a cumpărat; fără comenzi, cele mai vândute; la '
    . 'trimitere emailul are un semn (un comentariu) înlocuit pentru fiecare destinatar, iar previzualizarea arată cele mai vândute',
    $candidati !== [] && $rec1 !== [] && in_array($rec1[0], $candidati, true) && array_intersect($rec1, $cumparate) === [] && $rec2 === $vandute90
    && str_contains($cuSemn, '<!--nl-produse-abonat:') && !str_contains($ns::produseAbonat($cuSemn, 'nlrec1@exemplu.ro'), 'nl-produse-abonat')
    && !str_contains($ns::renderHtmlFromBlocks([$blocRec], 'Rec'), 'nl-produse-abonat'), json_encode([$rec1, $candidati, $cumparate, $rec2, $vandute90]));
// Trimiterea adevărată (pe serverul de email capturat): fiecare abonat primește produsele lui și subsolul cu linkul lui.
$db->exec("INSERT INTO newsletter_lists (name, description, is_default) VALUES ('Lista recomandărilor', 'test', 0)");
$listaRec = (int) $db->lastInsertId();
foreach (['nlrec1@exemplu.ro', 'nlrec2@exemplu.ro'] as $adresaRec) {
    $db->prepare('INSERT INTO newsletter_subscribers (email, name, status) VALUES (?, ?, \'active\')')->execute([$adresaRec, 'Rec']);
    $db->prepare('INSERT INTO newsletter_list_subscribers (list_id, subscriber_id) VALUES (?, ?)')->execute([$listaRec, (int) $db->lastInsertId()]);
}
$db->prepare('INSERT INTO newsletter_campaigns (name, template_type, subscriber_list_id, subject, html_content, blocks_json, status)
    VALUES (\'Test: produse pe abonat\', \'newsletter\', ?, \'Recomandări\', \'\', ?, \'draft\')')
    ->execute([$listaRec, json_encode([['type' => 'text', 'content' => 'Salut'], $blocRec])]);
$cH = (int) $db->lastInsertId();
$mailInainteH = glob($dosarMail . '/*.eml') ?: [];
$ns::uitaDateSubsol();
$rH = $ns::sendCampaignNow($db, $cH, $setari, 100, null, 'admin');
$corpuri = [];
$antetDezabonare = [];
foreach ($mailuriNoi($mailInainteH) as $eml) {
    if (preg_match('/^To:.*?(nlrec[12]@exemplu\.ro)/mi', $eml, $m) === 1) {
        $corpuri[$m[1]] = $corpMail($eml);
        $antetDezabonare[$m[1]] = preg_match('/^List-Unsubscribe:\s*<([^>]+)>/mi', $eml, $mu) === 1 ? $mu[1] : '-';
    }
}
$nume = static fn (int $id): string => htmlspecialchars((string) $unu('SELECT name FROM products WHERE id = ' . $id), ENT_QUOTES);
$verifica('H7 trimiterea: nlrec1 primește recomandările lui, nlrec2 cele mai vândute; fiecare are subsolul cu firma și linkul personal de '
    . 'dezabonare (același ca în antetul List-Unsubscribe), niciun semn rămas', ($rH['sent'] ?? 0) === 2 && count($corpuri) === 2
    && str_contains($corpuri['nlrec1@exemplu.ro'] ?? '', $nume($rec1[0])) && str_contains($corpuri['nlrec2@exemplu.ro'] ?? '', $nume($vandute90[0]))
    && !str_contains(implode('', $corpuri), 'nl-produse-abonat') && substr_count(implode('', $corpuri), 'Firma Demo SRL') === 2
    && count(array_filter(array_keys($corpuri), static fn (string $a): bool => str_starts_with($antetDezabonare[$a], $baza . '/newsletter/unsubscribe/')
        && str_contains($corpuri[$a], 'href="' . htmlspecialchars($antetDezabonare[$a], ENT_QUOTES) . '" style="display:inline-block;padding:8px 14px;'))) === 2,
    json_encode([$rH, array_map(static fn (string $c): int => strlen($c), $corpuri)]));
// „Produsele din ultima comandă” (3 dec 2026): fiecare abonat vede produsele celei mai noi comenzi a lui (după adresa de
// facturare), fără cele anulate și fără o comandă mai veche; fără comenzi, blocul lipsește (sau, ales, cele mai vândute).
$arataComanda = static function (int $idComanda) use ($db, $cuPoza): array {
    $vazute = [];
    foreach ($db->query('SELECT oi.product_id FROM order_items oi INNER JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ' . $idComanda
        . ' AND oi.cadou_id IS NULL AND p.deleted_at IS NULL AND p.is_active = 1 AND COALESCE(p.hidden_in_catalog, 0) = 0 AND ' . $cuPoza
        . ' ORDER BY oi.id')->fetchAll(PDO::FETCH_COLUMN) as $idProdus) {
        $vazute[(int) $idProdus] = true;
    }
    return array_keys($vazute);
};
$comenziUc = array_map('intval', $db->query("SELECT o.id FROM orders o WHERE o.deleted_at IS NULL AND o.status = 'completed' AND o.id <> $comandaRec
    AND NOT EXISTS (SELECT 1 FROM order_items x WHERE x.order_id = o.id AND x.cadou_id IS NOT NULL) ORDER BY o.id")->fetchAll(PDO::FETCH_COLUMN));
$ucA = $ucB = $ucVeche = $ucAnulata = 0;
foreach ($comenziUc as $idC) {
    $p = $arataComanda($idC);
    if (count($p) < 2) {
        continue;
    }
    if ($ucA === 0) {
        $ucA = $idC;
    } elseif ($ucB === 0 && array_intersect($p, $arataComanda($ucA)) === []) {
        $ucB = $idC;
    } elseif ($ucB > 0 && $ucVeche === 0 && array_intersect($p, $arataComanda($ucA)) === []) {
        $ucVeche = $idC;
    } elseif ($ucVeche > 0 && $ucAnulata === 0 && array_intersect($p, $arataComanda($ucA)) === []) {
        $ucAnulata = $idC;
        break;
    }
}
// nluc1: comanda A (azi), una mai veche și una anulată mai nouă (amândouă cu alte produse); A are și un produs de două ori și unul
// oprit (nu apar). nluc2: comanda B. nluc3: nicio comandă. Comenzile se pun la loc după H7c (vânzările din H9 rămân aceleași).
$comenziInainteUc = $db->query("SELECT id, billing_email, status, created_at FROM orders WHERE id IN ($ucA, $ucB, $ucVeche, $ucAnulata)")->fetchAll(PDO::FETCH_ASSOC);
$liniiInainteUc = (int) $unu('SELECT COALESCE(MAX(id), 0) FROM order_items');
$db->exec("UPDATE orders SET billing_email = 'NLuc1@exemplu.ro ', created_at = NOW() - INTERVAL 1 HOUR WHERE id = $ucA");
$db->exec("UPDATE orders SET billing_email = 'nluc1@exemplu.ro', created_at = NOW() - INTERVAL 40 DAY WHERE id = $ucVeche");
$db->exec("UPDATE orders SET billing_email = 'nluc1@exemplu.ro', status = 'cancelled', created_at = NOW() WHERE id = $ucAnulata");
$db->exec("UPDATE orders SET billing_email = 'nluc2@exemplu.ro', created_at = NOW() - INTERVAL 2 HOUR WHERE id = $ucB");
$produseA = $arataComanda($ucA);
$produseB = $arataComanda($ucB);
$oprit = (int) $unu('SELECT id FROM products WHERE is_active = 0 OR deleted_at IS NOT NULL ORDER BY id LIMIT 1');
$db->exec("INSERT INTO order_items (order_id, product_id, product_name, quantity, unit_price, line_total)
    SELECT $ucA, product_id, product_name, 1, unit_price, unit_price FROM order_items WHERE order_id = $ucA ORDER BY id LIMIT 1");
if ($oprit > 0) {
    $db->exec("INSERT INTO order_items (order_id, product_id, product_name, quantity, unit_price, line_total) VALUES ($ucA, $oprit, 'Oprit', 1, 10, 10)");
}
$blocUc = ['type' => 'products', 'mod' => 'auto', 'sursa' => 'ultima_comanda', 'numar' => 6, 'pe_rand' => 3, 'title' => 'Din comanda ta'];
$uc1 = $ids(\App\Support\ProduseEmail::rezolva($db, $blocUc, 'nluc1@exemplu.ro'));
$uc2 = $ids(\App\Support\ProduseEmail::rezolva($db, $blocUc, 'nluc2@exemplu.ro'));
$uc3 = $ids(\App\Support\ProduseEmail::rezolva($db, $blocUc, 'nluc3@exemplu.ro'));
$uc3v = $ids(\App\Support\ProduseEmail::rezolva($db, ['fara_comanda' => 'vandute', 'numar' => 2] + $blocUc, 'nluc3@exemplu.ro'));
$uc1Doi = $ids(\App\Support\ProduseEmail::rezolva($db, ['numar' => 1] + $blocUc, 'nluc1@exemplu.ro'));
$ucDinComanda = $ids(\App\Support\ProduseEmail::rezolva($db, $blocUc, 'nluc1@exemplu.ro', $ucB));
// Exemplul (fără adresă: builderul, previzualizarea; testul unei adrese fără comenzi): cea mai nouă comandă a magazinului cu produse.
$exempluAsteptat = [];
foreach ($db->query("SELECT o.id FROM orders o WHERE o.deleted_at IS NULL AND o.status NOT IN ($stariFara) ORDER BY o.created_at DESC, o.id DESC LIMIT 20")
    ->fetchAll(PDO::FETCH_COLUMN) as $idC) {
    if (($exempluAsteptat = array_slice($arataComanda((int) $idC), 0, 6)) !== []) {
        break;
    }
}
$ucExemplu = $ids(\App\Support\ProduseEmail::rezolva($db, $blocUc, null));
$ucTest = $ids(\App\Support\ProduseEmail::rezolva($db, $blocUc, 'nluc3@exemplu.ro', null, true));
$normUc = $ns::normalizeBlocks([$blocUc + ['fara_comanda' => 'vandute'], $blocUc + ['fara_comanda' => 'altceva'],
    ['type' => 'columns_2', 'columns' => [[['type' => 'text', 'content' => 'Stânga']], [$blocUc + ['fara_comanda' => 'vandute']]]]]);
$verifica('H7a „Produsele din ultima comandă”: sursa și „Dacă nu are comenzi” rămân la salvare (și într-o coloană; o valoare străină devine '
    . '„ascunde”); produsele celei mai noi comenzi a adresei (fără majuscule și spații), în ordinea din comandă, o singură dată, fără produsul oprit, '
    . 'nu ale celei mai vechi sau ale celei anulate; „Câte produse” le taie; comanda dată (a automatizării) are întâietate; fără comenzi nimic sau, '
    . 'ales, cele mai vândute; fără adresă și la testul unei adrese fără comenzi, exemplul (cea mai nouă comandă a magazinului)',
    $ucA > 0 && $ucB > 0 && $ucVeche > 0 && $ucAnulata > 0 && $produseA !== [] && $uc1 === $produseA && $uc2 === $produseB && $uc3 === []
    && $uc3v === $vandute90 && $uc1Doi === [$produseA[0]] && $ucDinComanda === $produseB && $exempluAsteptat !== [] && $ucExemplu === $exempluAsteptat
    && $ucTest === $exempluAsteptat && !in_array($oprit, $uc1, true)
    && ($normUc[0]['sursa'] ?? '') === 'ultima_comanda' && ($normUc[0]['fara_comanda'] ?? '') === 'vandute' && ($normUc[1]['fara_comanda'] ?? '') === 'ascunde'
    && ($normUc[2]['columns'][1][0]['type'] ?? '') === 'products' && ($normUc[2]['columns'][1][0]['sursa'] ?? '') === 'ultima_comanda'
    && ($normUc[2]['columns'][1][0]['fara_comanda'] ?? '') === 'vandute',
    json_encode([$ucA, $ucB, $ucVeche, $ucAnulata, $uc1, $produseA, $uc2, $produseB, $uc3, $uc3v, $vandute90, $uc1Doi, $ucDinComanda, $ucExemplu, $exempluAsteptat, $ucTest]));
// Produsele într-o coloană: câte unul pe rând, cât coloana (50%: 280 px, poza de 244), două doar de la 400 px (70%: poza de 164); lățimea
// pozei și în etichetă (Outlook), celula Outlook pe toată coloana; în emailul întreg, ca înainte.
$manualCol = ['type' => 'products', 'mod' => 'manual', 'pe_rand' => 3, 'produse' => array_map(static fn (int $id): array => ['id' => $id], array_slice($noiAsteptat, 0, 3))];
$latimiPoze = static function (string $html): array {
    preg_match_all('/<img src="[^"]+" alt="[^"]*" width="(\d+)" style="display:block;width:100%;max-width:(\d+)px;/', $html, $m, PREG_SET_ORDER);
    return array_map(static fn (array $x): string => $x[1] . '/' . $x[2], $m);
};
$col50 = $ns::renderHtmlFromBlocks([['type' => 'columns_2', 'columns' => [[['type' => 'text', 'content' => 'Text']], [$manualCol]]]], 'x', false);
$col70 = $ns::renderHtmlFromBlocks([['type' => 'columns_2_7030', 'columns' => [[$manualCol], [['type' => 'text', 'content' => 'Text']]]]], 'x', false);
$col33 = $ns::renderHtmlFromBlocks([['type' => 'columns_3', 'columns' => [[$manualCol], [], []]]], 'x', false);
$intreg = $ns::renderHtmlFromBlocks([$manualCol], 'x', false);
$verifica('H7b produsele într-o coloană: câte unul pe rând, cât coloana (50%: cardul de 280 px, poza de 244 px și în etichetă; 33%: 142 px), două '
    . 'pe rând doar în coloana de 70% (poza de 164 px, celula Outlook de 50%); în emailul întreg 3 pe rând, ca înainte',
    $latimiPoze($col50) === ['244/244', '244/244', '244/244'] && str_contains($col50, 'class="nl-prod" style="display:inline-block;vertical-align:top;width:100%;max-width:280px;')
    && substr_count($col50, '<!--[if mso]><td width="100%" valign="top"><![endif]--><div class="nl-prod"') === 3
    && $latimiPoze($col70) === ['164/164', '164/164', '164/164'] && substr_count($col70, '<!--[if mso]><td width="50%" valign="top"><![endif]--><div class="nl-prod"') === 3
    && $latimiPoze($col33) === ['142/142', '142/142', '142/142'] && $latimiPoze($intreg) === ['164/164', '164/164', '164/164']
    && substr_count($intreg, '<!--[if mso]><td width="33%" valign="top"><![endif]--><div class="nl-prod"') === 3,
    json_encode([$latimiPoze($col50), $latimiPoze($col70), $latimiPoze($col33), $latimiPoze($intreg)]));
// Trimiterea adevărată, cu blocul într-o coloană: semnul (cu lățimea coloanei) e găsit și înlocuit pentru fiecare destinatar.
$db->exec("INSERT INTO newsletter_lists (name, description, is_default) VALUES ('Lista ultimei comenzi', 'test', 0)");
$listaUc = (int) $db->lastInsertId();
foreach (['nluc1@exemplu.ro', 'nluc2@exemplu.ro', 'nluc3@exemplu.ro'] as $adresaUc) {
    $db->prepare('INSERT INTO newsletter_subscribers (email, name, status) VALUES (?, ?, \'active\')')->execute([$adresaUc, 'Uc']);
    $db->prepare('INSERT INTO newsletter_list_subscribers (list_id, subscriber_id) VALUES (?, ?)')->execute([$listaUc, (int) $db->lastInsertId()]);
}
$blocUcCol = ['numar' => 3, 'title' => 'Comanda ta'] + $blocUc;
$db->prepare('INSERT INTO newsletter_campaigns (name, template_type, subscriber_list_id, subject, html_content, blocks_json, status)
    VALUES (\'Test: ultima comandă\', \'newsletter\', ?, \'Ultima comandă\', \'\', ?, \'draft\')')
    ->execute([$listaUc, json_encode([['type' => 'text', 'content' => 'Salut'],
        ['type' => 'columns_2', 'columns' => [[['type' => 'text', 'content' => 'Mulțumim!']], [$blocUcCol]]]])]);
$cUc = (int) $db->lastInsertId();
$mailInainteUc = glob($dosarMail . '/*.eml') ?: [];
$rUc = $ns::sendCampaignNow($db, $cUc, $setari, 100, null, 'admin');
$corpuriUc = [];
foreach ($mailuriNoi($mailInainteUc) as $eml) {
    if (preg_match('/^To:.*?(nluc[123]@exemplu\.ro)/mi', $eml, $m) === 1) {
        $corpuriUc[$m[1]] = $corpMail($eml);
    }
}
$areToate = static fn (string $corp, array $lista): bool => $lista !== [] && array_filter($lista, static fn (int $id): bool => !str_contains($corp, $nume($id))) === [];
$verifica('H7c trimiterea, cu blocul într-o coloană: nluc1 primește produsele comenzii lui (nu și pe ale lui nluc2), nluc2 pe ale lui, nluc3 '
    . 'emailul fără bloc (nici titlul); cardurile cât coloana (poza de 244 px); niciun semn rămas; linkurile spre produs, fără nimic din comandă',
    ($rUc['sent'] ?? 0) === 3 && count($corpuriUc) === 3 && $areToate($corpuriUc['nluc1@exemplu.ro'] ?? '', array_slice($produseA, 0, 3))
    && !str_contains($corpuriUc['nluc1@exemplu.ro'] ?? '', $nume($produseB[0])) && $areToate($corpuriUc['nluc2@exemplu.ro'] ?? '', array_slice($produseB, 0, 3))
    && !str_contains($corpuriUc['nluc2@exemplu.ro'] ?? '', $nume($produseA[0])) && str_contains($corpuriUc['nluc1@exemplu.ro'] ?? '', 'Comanda ta')
    && !str_contains($corpuriUc['nluc3@exemplu.ro'] ?? 'Comanda ta', 'Comanda ta') && str_contains($corpuriUc['nluc3@exemplu.ro'] ?? '', 'Mulțumim!')
    && !str_contains(implode('', $corpuriUc), 'nl-produse-abonat') && in_array('244/244', $latimiPoze($corpuriUc['nluc1@exemplu.ro'] ?? ''), true)
    && ($hrefUc = preg_match_all('/href="([^"]+)"/', $corpuriUc['nluc1@exemplu.ro'] ?? '', $mh) ? $mh[1] : []) !== []
    && count(array_filter($hrefUc, static fn (string $u): bool => str_contains(rawurldecode(html_entity_decode($u)), '/produs/'))) >= 2
    && !preg_match('/order|comand/i', rawurldecode(html_entity_decode(implode(' ', $hrefUc)))),
    json_encode([$rUc, array_map('strlen', $corpuriUc)]));
$db->exec('DELETE FROM order_items WHERE id > ' . $liniiInainteUc);
$comandaLaLoc = $db->prepare('UPDATE orders SET billing_email = :e, status = :s, created_at = :c WHERE id = :id');
foreach ($comenziInainteUc as $r) {
    $comandaLaLoc->execute(['e' => $r['billing_email'], 's' => $r['status'], 'c' => $r['created_at'], 'id' => $r['id']]);
}
// Textul scris pe pânză se curăță la randare, ca înainte: doar etichetele editorului; linkurile doar spre adrese sigure.
$rau = "a <b onmouseover=\"alert(1)\">x</b> <img src=x onerror=alert(2)> <script>alert(3)</script> <a href=\"javascript:alert(4)\">j</a> "
    . "<a href=\" JavaScript:alert(5)\">k</a> <span style=\"color:red;background:url(x)\">s</span> <span style=\"color:#ff0000\">roșu</span> "
    . "<a href=\"https://exemplu.ro/?a=1&b=2\">bun</a> <a href=\"/magazin\">cale</a> <a href=\"mailto:x@exemplu.ro\">m</a>";
$curat = '';
foreach (['text', 'header', 'quote'] as $tipRau) {
    $curat .= $ns::renderHtmlFromBlocks([['type' => $tipRau, 'content' => $rau]], 'x', false);
}
$previzRau = json_decode($cerere('POST', '/admin/emails/builder/preview', $jarAdmin, ['blocks_json' => json_encode([['type' => 'text', 'content' => $rau]]),
    'subject' => 'x'])['corp'], true);
$verifica('H8 curățarea textului (scris pe pânză sau în panou): fără atribute on…, <img>, <script>, javascript: (și cu spații sau majuscule), '
    . 'stiluri străine; rămân <b>, <span style="color:#…">, linkurile http(s) (și cu &), căile din site, mailto; la fel în previzualizarea serverului',
    !preg_match('/<[^>]+\son\w+=/i', $curat) && !str_contains($curat, '<img src=x') && !str_contains($curat, '<script') && !preg_match('/href="\s*javascript/i', $curat)
    && !preg_match('/style="[^"]*url\(/', $curat) && str_contains($curat, '<span style="color:#ff0000">roșu</span>') && str_contains($curat, '<a href="https://exemplu.ro/?a=1&amp;b=2">bun</a>')
    && str_contains($curat, '<a href="/magazin">cale</a>') && str_contains($curat, '<a href="mailto:x@exemplu.ro">m</a>') && substr_count($curat, '<a href="#">') === 10
    && is_array($previzRau) && ($previzRau['ok'] ?? false) === true && !preg_match('/<[^>]+\son\w+=/i', (string) $previzRau['html'])
    && !str_contains((string) $previzRau['html'], '<script>alert'), mb_substr($curat, 0, 900));
// Ruta produselor pentru builder și încărcarea pozelor din builder (aceeași rută ca Galerie, cu jetonul CSRF, doar poze, JSON).
$cautare = json_decode($cerere('GET', '/admin/emails/builder/produse?q=ceai', $jarAdmin)['corp'], true);
$anonim = $cerere('GET', '/admin/emails/builder/produse?q=ceai');
$automat = json_decode($cerere('GET', '/admin/emails/builder/produse?sursa=vandute&zile=365&numar=4', $jarAdmin)['corp'], true);
$verifica('H9 GET /admin/emails/builder/produse: căutarea („ceai”), alegerea automată ca la trimitere; fără admin, nimic',
    is_array($cautare) && ($cautare['ok'] ?? false) && ($cautare['items'] ?? []) !== []
    && array_filter($cautare['items'], static fn (array $p): bool => !str_contains(mb_strtolower($p['name']), 'ceai')) === []
    && $ids($automat['items'] ?? []) === $vanduteAsteptat && $anonim['cod'] === 302 && !str_contains($anonim['corp'], '"items":[{'),
    json_encode([$cautare['items'][0] ?? null, $anonim['cod']]));
$paginaBuilder = $cerere('GET', '/admin/emails/builder?type=campaign&id=' . $cH, $jarAdmin)['corp'];
// Jetonul AdminCsrf al sesiunii (același pe toate paginile): din datele builderului, altfel din bara comenzilor.
$jeton = preg_match('/"csrf":"([0-9a-f]{64})"/', $paginaBuilder, $m) === 1 ? $m[1]
    : (preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $cerere('GET', '/admin/orders', $jarAdmin)['corp'], $m) === 1 ? $m[1] : '');
$png = $dosarLucru . '/poza-test.png';
$imgTest = imagecreatetruecolor(40, 20);
imagefill($imgTest, 0, 0, imagecolorallocate($imgTest, 30, 120, 90));
imagepng($imgTest, $png);
$falsa = $dosarLucru . '/nu-e-poza.png';
file_put_contents($falsa, "<?php echo 'x';");
$pdf = $dosarLucru . '/document.pdf';
file_put_contents($pdf, "%PDF-1.4\n%test\n");
$incarca = static fn (array $date, array $antete) => $cerere('POST', '/admin/gallery/bulk-upload', $jarAdmin, $date, $antete);
$randuriGalerie = (int) $unu('SELECT COUNT(*) FROM gallery_images');
$bun = $incarca(['raspuns' => 'json', 'image_files[0]' => new CURLFile($png, 'image/png', 'Poza din builder.png')], ['X-CSRF-Token: ' . $jeton]);
$bunJ = json_decode($bun['corp'], true);
$faraJeton = $incarca(['raspuns' => 'json', 'image_files[0]' => new CURLFile($png, 'image/png', 'a.png')], []);
$jetonGresit = $incarca(['raspuns' => 'json', 'image_files[0]' => new CURLFile($png, 'image/png', 'a.png')], ['X-CSRF-Token: ' . str_repeat('0', 64)]);
$fals = json_decode($incarca(['raspuns' => 'json', 'image_files[0]' => new CURLFile($falsa, 'image/png', 'nu-e-poza.png')], ['X-CSRF-Token: ' . $jeton])['corp'], true);
$doc = json_decode($incarca(['raspuns' => 'json', 'image_files[0]' => new CURLFile($pdf, 'application/pdf', 'document.pdf')], ['X-CSRF-Token: ' . $jeton])['corp'], true);
$anonimUp = $cerere('POST', '/admin/gallery/bulk-upload', null, ['raspuns' => 'json', 'image_files[0]' => new CURLFile($png, 'image/png', 'a.png')]);
$urlUrcat = (string) ($bunJ['imagini'][0]['url'] ?? '');
$verifica('H10 încărcarea din builder (POST /admin/gallery/bulk-upload, raspuns=json): poza intră în galerie (fișierul și rândul), cu jetonul '
    . 'CSRF; fără jeton sau cu altul 403; un fișier care nu e poză (și cu nume .png) sau un PDF refuzat cu mesaj; fără admin 401; nimic altceva scris',
    $bun['cod'] === 200 && ($bunJ['ok'] ?? false) === true && str_starts_with($urlUrcat, '/uploads/gallery/') && is_file(Paths::uploads(substr($urlUrcat, 9)))
    && (int) $unu('SELECT COUNT(*) FROM gallery_images WHERE image_url = ' . $db->quote($urlUrcat)) === 1
    && $faraJeton['cod'] === 403 && $jetonGresit['cod'] === 403 && ($fals['ok'] ?? true) === false && str_contains((string) ($fals['mesaj'] ?? ''), 'doar poze')
    && ($doc['ok'] ?? true) === false && $anonimUp['cod'] === 401 && (int) $unu('SELECT COUNT(*) FROM gallery_images') === $randuriGalerie + 1,
    json_encode([$bun['cod'], $bunJ, $faraJeton['cod'], $jetonGresit['cod'], $fals, $doc, $anonimUp['cod']], JSON_UNESCAPED_UNICODE));
// Pagina builderului: paleta (cele trei grupuri și „Mai mult”), avertismentul datelor firmei doar când lipsesc, șabloanele cu blocurile noi.
$setare('gdpr_operator_sediu', '');
$cuAvertisment = $cerere('GET', '/admin/emails/builder?type=campaign&id=' . $cH, $jarAdmin)['corp'];
$setare('gdpr_operator_sediu', 'Str. Exemplu 10, Cluj-Napoca');
$faraAvertisment = $paginaBuilder;
$verifica('H11 builderul: paleta Magazin (Logo, Meniu, Produse, Cod reducere), Conținut, Așezare și „Mai mult” (secțiunile 60/40…, social); '
    . 'avertismentul „Subsolul automat … nu are încă: sediul” doar cu date lipsă; șabloanele magazinului încep cu blocul Logo și au blocul Produse, '
    . 'fără blocul de text de subsol (subsolul e automat)', str_contains($faraAvertisment, '<h3 class="eb-grup-titlu">Magazin</h3>')
    && str_contains($faraAvertisment, '<h3 class="eb-grup-titlu">Conținut</h3>') && str_contains($faraAvertisment, '<h3 class="eb-grup-titlu">Așezare</h3>')
    && count(array_filter(['logo', 'menu', 'products', 'coupon', 'header', 'text', 'image', 'button', 'video', 'quote', 'columns_2', 'columns_3', 'divider',
        'spacer', 'columns_2_6040', 'columns_2_4060', 'columns_2_7030', 'columns_2_3070', 'social'],
        static fn (string $t): bool => str_contains($faraAvertisment, 'data-block-type="' . $t . '"'))) === 19
    && !str_contains($faraAvertisment, 'id="eb-avertisment-firma"') && str_contains($cuAvertisment, 'id="eb-avertisment-firma"')
    && str_contains($cuAvertisment, 'nu are încă: sediul (adresa).')
    && str_contains($faraAvertisment, '"noutati":[{"type":"logo"') && str_contains($faraAvertisment, '{"type":"products","mod":"manual"')
    && !str_contains($faraAvertisment, 'Primești acest email pentru că te-ai abonat'));
// Datele firmei se completează din Setări site → Datele firmei.
$salvareFirma = $cerere('POST', '/admin/settings/store', $jarAdmin, ['action' => 'save_date_firma', 'gdpr_operator_nume' => '  Altă  Firma SRL ',
    'gdpr_operator_sediu' => 'Str. Test 1', 'gdpr_operator_regcom' => 'J40/1/2020', 'gdpr_operator_cui' => 'RO1', 'account_gdpr_url' => '/politica-de-confidentialitate']);
$paginaSetari = $cerere('GET', '/admin/settings/store?tab=general', $jarAdmin)['corp'];
$verifica('H12 Setări site → Datele firmei: salvează denumirea (spațiile strânse), sediul, Reg. Com., CUI-ul și pagina politicii (aceleași chei ca '
    . 'operatorul GDPR); caseta e pe pagină', $salvareFirma['cod'] === 302 && $unu("SELECT value FROM settings WHERE `key` = 'gdpr_operator_nume'") === 'Altă Firma SRL'
    && $unu("SELECT value FROM settings WHERE `key` = 'gdpr_operator_cui'") === 'RO1' && str_contains($paginaSetari, 'id="setari-firma"')
    && str_contains($paginaSetari, 'name="gdpr_operator_regcom" maxlength="190" value="J40/1/2020"'), (string) $salvareFirma['cod']);
$setare('gdpr_operator_nume', 'Firma Demo SRL');
$ns::uitaDateSubsol();

// =====================================================================
$scrie('');
$scrie('== S. Șabloanele refăcute, pozele de exemplu, blocul „Articole blog” (30 nov 2026)');
$nsab = \App\Support\NewsletterSabloane::class;
// Șabloanele simple stau în scriptul builderului (EB_STARTERI): obiectul citit cu Node, ca JSON.
$starteriJson = (string) shell_exec('node -e ' . escapeshellarg('const s=require("fs").readFileSync(process.argv[1],"utf8");'
    . 'const a=s.indexOf("const EB_STARTERI = {");const b=s.indexOf("\n};",a);'
    . 'process.stdout.write(JSON.stringify((0,eval)("("+s.slice(a+"const EB_STARTERI = ".length,b+2)+")")));')
    . ' ' . escapeshellarg($radacina . '/views/admin/emails/builder-script.php') . ' 2>/dev/null');
$starteri = json_decode($starteriJson, true);
$sabloaneServer = $nsab::lista($db, Settings::all($db));
$toateSabloanele = [];
foreach ($sabloaneServer as $cheie => $sablon) {
    $toateSabloanele[(string) ($sablon['grup'] ?? 'magazin') . ':' . $cheie] = $sablon['blocks'];
}
foreach (is_array($starteri) ? $starteri : [] as $cheie => $blocuri) {
    $toateSabloanele[$cheie] = $blocuri;
}
$probleme = [];
$pozeFolosite = [];
foreach ($toateSabloanele as $cheie => $blocuri) {
    try {
        $html = $ns::renderHtmlFromBlocks($blocuri, 'Șablon ' . $cheie);
    } catch (Throwable $e) {
        $probleme[] = $cheie . ': ' . $e->getMessage();
        continue;
    }
    preg_match_all('/<img\s[^>]*>/i', $html, $poze);
    $faraAlt = array_filter($poze[0], static fn (string $img): bool => preg_match('/\salt="[^"]+"/', $img) !== 1);
    preg_match_all('#/assets/img/newsletter/(exemplu-[a-z0-9-]+\.png)#', $html, $ex);
    $pozeFolosite = array_merge($pozeFolosite, $ex[1]);
    if (substr_count($html, 'newsletter-unsubscribe-footer:start') !== 1 || stripos($html, '<script') !== false || $faraAlt !== []
        || strlen($html) > 102 * 1024 || !str_contains($html, 'max-width:680px')) {
        $probleme[] = $cheie . ' (subsol ' . substr_count($html, 'newsletter-unsubscribe-footer:start') . ', poze fără alt ' . count($faraAlt) . ', ' . strlen($html) . ' octeți)';
    }
}
$cheiAsteptate = ['magazin:noutati', 'magazin:oferta', 'magazin:sfat', 'magazin:anunt', 'blog:articol_nou', 'blog:articolele_lunii',
    'blog:articol_recomandat', 'blank', 'welcome', 'promo', 'newsletter', 'order', 'simple'];
$verifica('S1 fiecare dintre cele ' . count($toateSabloanele) . ' șabloane (4 ale magazinului, 3 ale blogului, 6 simple) se randează fără erori, '
    . 'cu subsolul de dezabonare o singură dată, fără scripturi, cu text alternativ la fiecare poză, sub 102 KB, în cartela de 680 px',
    array_keys($toateSabloanele) === $cheiAsteptate && $probleme === [], json_encode(['chei' => array_keys($toateSabloanele), 'probleme' => $probleme], JSON_UNESCAPED_UNICODE));
// Rândul de contact din finalul șabloanelor: o adresă validă cu `'` sau `&` ar ieși, scăpată în blocul Text, ca etichetă afișată.
$contactCiudat = $nsab::contactSite(['contact_email' => "o'brien@exemplu.ro", 'contact_phone' => '0700 000 000']);
$contactBun = $nsab::contactSite(['contact_email' => 'contact@exemplu.ro', 'contact_phone' => '']);
$verifica('S1 rândul de contact: o adresă cu „\'” sau „&” (validă, dar stricată de scăparea blocului Text) e lăsată deoparte, telefonul rămâne; '
    . 'o adresă obișnuită rămâne', $contactCiudat['email'] === '' && $contactCiudat['telefon'] === '0700 000 000'
    && $contactBun['email'] === 'contact@exemplu.ro', json_encode([$contactCiudat, $contactBun], JSON_UNESCAPED_UNICODE));
// Aceeași cale ca builderul (miniaturile, Desktop / Mobil): ruta previzualizării, pentru fiecare șablon.
$rutaRea = [];
foreach ($toateSabloanele as $cheie => $blocuri) {
    $r = json_decode($cerere('POST', '/admin/emails/builder/preview', $jarAdmin, ['blocks_json' => json_encode($blocuri), 'subject' => 'Șablon ' . $cheie])['corp'], true);
    if (!is_array($r) || ($r['ok'] ?? false) !== true || substr_count((string) ($r['html'] ?? ''), 'newsletter-unsubscribe-footer:start') !== 1) {
        $rutaRea[] = $cheie;
    }
}
$verifica('S2 ruta previzualizării (POST /admin/emails/builder/preview) randează fiecare șablon, cu subsolul de dezabonare', $rutaRea === [],
    json_encode($rutaRea));
// Pozele de exemplu: fișierele există, sunt PNG (Gmail nu arată SVG), mici; fiecare e folosită.
$dosarPoze = $radacina . '/public/assets/img/newsletter';
$fisierePoze = array_map('basename', glob($dosarPoze . '/exemplu-*.png') ?: []);
$pozeRele = [];
foreach ($fisierePoze as $f) {
    $info = @getimagesize($dosarPoze . '/' . $f);
    if (!is_array($info) || $info[2] !== IMAGETYPE_PNG || $info[0] < 300 || filesize($dosarPoze . '/' . $f) > 30 * 1024) {
        $pozeRele[] = $f;
    }
}
$pozeFolosite = array_values(array_unique($pozeFolosite));
sort($pozeFolosite);
$verifica('S3 pozele de exemplu (' . count($fisierePoze) . '): PNG de cel puțin 300 px, sub 30 KB fiecare, toate folosite de șabloane și niciuna lipsă; '
    . 'recunoscute ca poze de exemplu (relative sau complete), altele nu', count($fisierePoze) >= 6 && $pozeRele === []
    && $pozeFolosite === array_values(array_intersect($fisierePoze, $pozeFolosite)) && array_diff($fisierePoze, $pozeFolosite) === []
    && $nsab::estePozaExemplu('/assets/img/newsletter/exemplu-banner.png') && $nsab::estePozaExemplu($baza . '/assets/img/newsletter/exemplu-mic-1.png')
    && !$nsab::estePozaExemplu('/uploads/gallery/exemplu-banner.png') && !$nsab::estePozaExemplu('/assets/img/newsletter/exemplu-banner.svg'),
    json_encode(['fisiere' => $fisierePoze, 'rele' => $pozeRele, 'folosite' => $pozeFolosite]));
// Lista de verificare dinaintea trimiterii: „Ai lăsat imagini de exemplu” cât rămân, nimic după ce sunt înlocuite.
$verificaBlocuri = static fn (array $blocuri): array => \App\Support\NewsletterVerificare::verifica($db, Settings::all($db), $blocuri, 'Noutățile lunii de test', [$listaTest], false);
$cuExemple = $verificaBlocuri($starteri['welcome'] ?? []);
$inlocuite = json_decode((string) preg_replace('#/assets/img/newsletter/exemplu-[a-z0-9-]+\.png#', '/uploads/demo/ceai-de-menta.png', (string) json_encode($starteri['welcome'] ?? [], JSON_UNESCAPED_SLASHES)), true);
$faraExemple = $verificaBlocuri(is_array($inlocuite) ? $inlocuite : []);
$punctExemple = array_values(array_filter($cuExemple['puncte'], static fn (array $p): bool => $p['cheie'] === 'poze_exemplu'))[0] ?? null;
$punctTexte = array_values(array_filter($cuExemple['puncte'], static fn (array $p): bool => $p['cheie'] === 'texte'))[0] ?? null;
$verifica('S4 lista de verificare: „Ai lăsat imagini de exemplu” (avertisment, nu oprește trimiterea; 5 în „Bun venit”, și cele din coloane), '
    . 'și textele de exemplu; după înlocuirea pozelor punctul dispare', $punctExemple !== null && $punctExemple['stare'] === 'avertisment'
    && $punctExemple['titlu'] === 'Ai lăsat imagini de exemplu' && str_starts_with((string) ($punctExemple['detalii'][0] ?? ''), '5 imagini de exemplu')
    && $punctTexte !== null && $punctTexte['stare'] === 'avertisment' && $nsab::pozeDeExemplu($starteri['welcome'] ?? []) === 5
    && array_filter($faraExemple['puncte'], static fn (array $p): bool => $p['cheie'] === 'poze_exemplu') === [],
    json_encode([$punctExemple, $punctTexte['detalii'] ?? null], JSON_UNESCAPED_UNICODE));
// Poza și butonul „outlook”: lățimea în pixeli (cadrul fără margini, cât arată procentul; în coloană, coloana), butonul în tabel,
// tabelul de 680 px al emailului doar cu ele; fără cheie (emailurile de dinainte) nimic nou, nici în blocurile normalizate.
$htmlOutlook = $ns::renderHtmlFromBlocks([
    ['type' => 'image', 'image_url' => '/uploads/demo/ceai-de-menta.png', 'alt' => 'Ceai', 'width' => 100, 'outlook' => 1],
    ['type' => 'image', 'image_url' => '/uploads/demo/ceai-de-menta.png', 'alt' => 'Ceai', 'width' => 50, 'padding_left' => 40, 'padding_right' => 40, 'outlook' => 1],
    ['type' => 'columns_2', 'columns' => [[['type' => 'image', 'image_url' => '/uploads/demo/ceai-de-tei.png', 'alt' => 'Tei', 'width' => 100, 'outlook' => 1]], []]],
    ['type' => 'button', 'label' => 'Cumpără', 'url' => '/magazin', 'button_color' => '#9a3412', 'btn_pad_v' => 14, 'btn_pad_h' => 32, 'border_radius' => 8, 'align' => 'center', 'outlook' => 1],
], 'Outlook', false);
$htmlFaraOutlook = $ns::renderHtmlFromBlocks([['type' => 'image', 'image_url' => '/uploads/demo/ceai-de-menta.png', 'alt' => 'Ceai'],
    ['type' => 'button', 'label' => 'Cumpără', 'url' => '/magazin']], 'Fără', false);
$verifica('S5 poza „outlook” are lățimea în pixeli (680; 300 = 50% din 680 − 80; 280 în coloana de 300), butonul „outlook” e în tabel '
    . '(bgcolor, mso-padding-alt, colțurile), emailul cu ele stă în tabelul de 680 px pentru Outlook; fără cheia `outlook` nimic din toate '
    . 'astea, iar blocurile normalizate nu primesc cheia', str_contains($htmlOutlook, 'alt="Ceai" width="680" style="width:100%;')
    && str_contains($htmlOutlook, 'alt="Ceai" width="300" style="width:50%;') && str_contains($htmlOutlook, 'alt="Tei" width="280" style=')
    && str_contains($htmlOutlook, '<td bgcolor="#9a3412" style="background:#9a3412;border-radius:8px;mso-padding-alt:14px 32px;">')
    && str_contains($htmlOutlook, 'href="' . $baza . '/magazin" target="_blank" style="display:inline-block;background:#9a3412;')
    && substr_count($htmlOutlook, '<!--[if mso]><table role="presentation" align="center" width="680"') === 1
    && !str_contains($htmlFaraOutlook, 'width="680"') && !str_contains($htmlFaraOutlook, 'mso-padding-alt') && !str_contains($htmlFaraOutlook, 'align="center" width="680"')
    && !str_contains((string) json_encode($ns::normalizeBlocks([['type' => 'image', 'image_url' => '/x.png'], ['type' => 'button']])), 'outlook')
    && str_contains((string) json_encode($ns::normalizeBlocks([['type' => 'image', 'image_url' => '/x.png', 'outlook' => 1]])), '"outlook":1'),
    mb_substr($htmlOutlook, 0, 1500));
// Subsolul automat (dezabonarea) intră în tabelul de 680 px pentru Outlook, înaintea închiderii lui; fără tabel, ca înainte.
$cuSubsol = $ns::withNewsletterFooter($htmlOutlook, $baza . '/newsletter/unsubscribe/test', true);
$faraSubsolMso = $ns::withNewsletterFooter($htmlFaraOutlook, $baza . '/newsletter/unsubscribe/test', true);
$mso = '<!--[if mso]></td></tr></table><![endif]-->';
$verifica('S5 subsolul automat stă în tabelul pentru Outlook (înaintea închiderii lui, chiar înainte de </body>); un email fără blocuri '
    . '„outlook” îl primește ca înainte, chiar înainte de </body>', substr_count($cuSubsol, $mso) === 1
    && strpos($cuSubsol, '<!-- newsletter-unsubscribe-footer:start -->') < strpos($cuSubsol, $mso)
    && str_contains($cuSubsol, '<!-- newsletter-unsubscribe-footer:end -->' . $mso . '</body></html>') && !str_contains($faraSubsolMso, $mso)
    && preg_match('#newsletter-unsubscribe-footer:end -->\s*</body>#', $faraSubsolMso) === 1, mb_substr($cuSubsol, -900));
// Blocul „Articole blog”: cele mai noi articole publicate, alese la randare.
$publicate = static fn (string $unde = '1 = 1', int $cate = 3): array => array_map('intval', $db->query("SELECT p.id FROM blog_posts p
    WHERE p.deleted_at IS NULL AND p.is_published = 1 AND p.published_at <= NOW() AND p.requires_active_account = 0 AND " . $unde
    . " ORDER BY p.published_at DESC, p.id DESC LIMIT " . $cate)->fetchAll(PDO::FETCH_COLUMN) ?: []);
$titluri = static fn (array $ids): array => array_map(static fn (int $id): string => (string) $unu('SELECT title FROM blog_posts WHERE id = ?', [$id]), $ids);
$inainteArticole = $publicate('1 = 1', 4);
// Un articol din viitor, unul șters, unul doar pentru membri, o ciornă: niciunul nu intră.
$db->exec("INSERT INTO blog_posts (title, slug, excerpt, content, published_at, is_published) VALUES
    ('Articol din viitor (test)', 'articol-din-viitor-test', '', 'x', DATE_ADD(NOW(), INTERVAL 3 DAY), 1),
    ('Articol șters (test)', 'articol-sters-test', '', 'x', NOW(), 1),
    ('Articol pentru membri (test)', 'articol-membri-test', '', 'x', NOW(), 1),
    ('Ciornă (test)', 'ciorna-test', '', 'x', NOW(), 0)");
$db->exec("UPDATE blog_posts SET deleted_at = NOW() WHERE slug = 'articol-sters-test'");
$db->exec("UPDATE blog_posts SET requires_active_account = 1 WHERE slug = 'articol-membri-test'");
$bloc = ['type' => 'articole', 'numar' => 3, 'pe_rand' => 3, 'title' => 'Din blog'];
$htmlArticole = $ns::renderHtmlFromBlocks([$bloc], 'Articole', false);
$asteptate = $publicate('1 = 1', 3);
$cuLink = $ns::renderHtmlFromBlocks([['type' => 'button', 'label' => 'Citește', 'url' => '/blog/' . $unu('SELECT slug FROM blog_posts WHERE id = ?', [$asteptate[0]])], $bloc], 'Articole', false);
$categorie = (int) $unu('SELECT category_id FROM blog_posts WHERE id = ?', [$asteptate[0]]);
$dinCategorie = \App\Support\ArticoleEmail::rezolva($db, ['numar' => 6, 'categorie_id' => $categorie]);
$asteptateCategorie = $publicate('(p.category_id = ' . $categorie . ' OR EXISTS (SELECT 1 FROM blog_post_categories c WHERE c.post_id = p.id AND c.category_id = ' . $categorie . '))', 6);
$lista = $ns::renderHtmlFromBlocks([$bloc + ['pe_rand' => 1, 'arata_data' => 1]], 'Lista', false);
$ordine = static function (string $html, array $titluri): bool {
    $poz = -1;
    foreach ($titluri as $t) {
        $p = strpos($html, '>' . htmlspecialchars($t, ENT_QUOTES) . '</a>');
        if ($p === false || $p < $poz) {
            return false;
        }
        $poz = $p;
    }
    return true;
};
$verifica('S6 blocul „Articole blog”: cele mai noi 3 articole publicate (ordinea, titlul ca link complet, coperta, rezumatul, „Citește articolul”), '
    . 'fără ciornă, articol din viitor, șters sau doar pentru membri; un articol cu link deja în email nu se repetă (vine următorul); '
    . 'categoria; lista cu data în română; în HTML de email (tabele, fără script); pe telefon cardurile cât ecranul (regula `nl-art-col`, doar în '
    . 'emailurile cu bloc)', count($asteptate) === 3 && $ordine($htmlArticole, $titluri($asteptate))
    && str_contains($htmlArticole, '.nl-art-col{max-width:100%!important;}') && substr_count($htmlArticole, 'class="nl-col-div nl-art-col"') === 3
    && !str_contains($htmlFaraOutlook, 'nl-art-col') && !str_contains($htmlOutlook, 'nl-art-col')
    && str_contains($htmlArticole, 'href="' . $baza . '/blog/') && str_contains($htmlArticole, 'Citește articolul &rarr;')
    && !preg_match('/\(test\)/', $htmlArticole) && !str_contains($htmlArticole, '<script') && str_contains($htmlArticole, '<table role="presentation"')
    && !str_contains($cuLink, '>' . htmlspecialchars($titluri([$asteptate[0]])[0], ENT_QUOTES) . '</a>')
    && $ordine($cuLink, $titluri(array_slice($publicate('1 = 1', 4), 1, 3)))
    && array_map(static fn (array $a): int => $a['id'], $dinCategorie) === $asteptateCategorie
    && preg_match('/\d{1,2} (ianuarie|februarie|martie|aprilie|mai|iunie|iulie|august|septembrie|octombrie|noiembrie|decembrie) \d{4}/u', $lista) === 1,
    json_encode(['asteptate' => $asteptate, 'categorie' => [$categorie, $asteptateCategorie, array_column($dinCategorie, 'id')], 'inainte' => $inainteArticole]));
// Ce leagă deja emailul: doar /blog/<slug> relativ (nu în mijlocul altei căi) sau cu gazda site-ului; rezumatul gol după etichete ia
// începutul textului; o copertă //cdn… primește https:, una relativă adresa site-ului; un articol fără titlu nu ia locul altuia.
$ae = \App\Support\ArticoleEmail::class;
$gazdaTest = (string) parse_url($baza, PHP_URL_HOST);
$db->exec("INSERT INTO blog_posts (title, slug, excerpt, content, published_at, is_published) VALUES ('', 'fara-titlu-test', '', 'x', NOW(), 1)");
$faraTitlu = array_column($ae::rezolva($db, ['numar' => 3]), 'id');
$db->exec("DELETE FROM blog_posts WHERE slug = 'fara-titlu-test'");
$cardCdn = $ae::html(['numar' => 2, 'pe_rand' => 2], [['title' => 'A', 'url' => '/blog/a', 'image_url' => '//cdn.exemplu.ro/a.jpg', 'excerpt' => '', 'date' => ''],
    ['title' => 'B', 'url' => '/blog/b', 'image_url' => 'uploads/b.jpg', 'excerpt' => '', 'date' => '']], 'https://site.exemplu.ro');
$verifica('S6 ce leagă deja emailul: /blog/<slug> relativ sau cu gazda site-ului (și www.), nu blogul altui site, nu /uploads/blog/…; '
    . 'rezumatul „<p>&nbsp;</p>” ia începutul textului; coperta //cdn… cu https:, cea relativă cu adresa site-ului; un articol fără titlu '
    . 'nu micșorează blocul', $ae::sluguriDinText('{"url":"/blog/unu","c":"<a href=\\"https://www.' . $gazdaTest . '/blog/doi\\">x</a> '
    . 'https://alt-site.ro/blog/trei //alt-site.ro/blog/patru /uploads/blog/cinci.jpg /x/blog/sase /blog/categorie/ceaiuri"}', $gazdaTest) === ['unu', 'doi']
    && $ae::sluguriDinText('https://' . $gazdaTest . '/blog/unu', '') === []
    && $ae::rezumat('<p>&nbsp;</p>', '<p>Textul articolului, pe larg.</p>') === 'Textul articolului, pe larg.'
    && $ae::rezumat('Rezumatul scris', 'Altceva') === 'Rezumatul scris'
    // Revizuirea din 30 nov: paragrafele nu se lipesc, textul scripturilor nu intră, entitățile decodate nu fac etichete.
    && $ae::rezumat('', '<p>Primul paragraf.</p><script>evil()</script><p>Al doilea&nbsp;paragraf.</p>') === 'Primul paragraf. Al doilea paragraf.'
    && !str_contains($ae::rezumat('&lt;a href=&quot;https://x.ro&quot;&gt;Link&lt;/a&gt; și text', ''), '<')
    && str_contains($cardCdn, 'src="https://cdn.exemplu.ro/a.jpg"') && str_contains($cardCdn, 'src="https://site.exemplu.ro/uploads/b.jpg"')
    && $faraTitlu === array_slice($publicate("TRIM(p.title) <> ''", 3), 0, 3), json_encode(['faraTitlu' => $faraTitlu, 'gazda' => $gazdaTest,
    'sluguri' => $ae::sluguriDinText('/blog/unu https://alt-site.ro/blog/trei /uploads/blog/cinci.jpg', $gazdaTest)]));
$db->exec("DELETE FROM blog_posts WHERE slug IN ('articol-din-viitor-test', 'articol-sters-test', 'articol-membri-test', 'ciorna-test')");
// Grupul „Blog” din „Alege un șablon” și blocul din paletă: doar cu pluginul blog; nu în emailurile comenzilor.
$cuBlog = $cerere('GET', '/admin/emails/builder?type=campaign&id=' . $cH, $jarAdmin)['corp'];
$comanda = $cerere('GET', '/admin/emails/builder?type=ecommerce&ref=new_order', $jarAdmin)['corp'];
$licenta('toate', 'blog=oprit');
$faraBlog = $cerere('GET', '/admin/emails/builder?type=campaign&id=' . $cH, $jarAdmin)['corp'];
$previzFaraBlog = json_decode($cerere('POST', '/admin/emails/builder/preview', $jarAdmin, ['blocks_json' => json_encode([['type' => 'text', 'content' => 'Sus'], $bloc]), 'subject' => 'x'])['corp'], true);
$licenta('toate');
$verifica('S7 cu pluginul blog: tabul „Blog 3”, cele trei carduri ale blogului, „Toate 13”, blocul „Articole blog” în paletă, articolele recente '
    . 'în datele pânzei (fără ciorne), și cele mai noi din fiecare categorie; fără pluginul blog: nici tabul, nici cardurile, nici blocul, iar blocul dintr-un email nu mai arată nimic; '
    . 'emailurile comenzilor fără bloc', str_contains($cuBlog, 'data-sab-grup="blog"') && str_contains($cuBlog, 'Blog <span>3</span>')
    && str_contains($cuBlog, 'Toate <span>13</span>') && substr_count($cuBlog, 'data-sablon="blog:') === 3 && str_contains($cuBlog, 'data-block-type="articole"')
    && str_contains($cuBlog, '"articole":[{"id":') && !str_contains($cuBlog, 'articol-in-lucru-ciorna') && str_contains($cuBlog, '"articolePeCategorie":{"c')
    && !str_contains($faraBlog, 'data-sab-grup="blog"') && !str_contains($faraBlog, 'data-sablon="blog:') && !str_contains($faraBlog, 'data-block-type="articole"')
    && str_contains($faraBlog, 'Toate <span>10</span>') && is_array($previzFaraBlog) && ($previzFaraBlog['ok'] ?? false) === true
    && !str_contains((string) $previzFaraBlog['html'], '/blog/') && $comanda !== '' && !str_contains($comanda, 'data-block-type="articole"'),
    json_encode([strlen($cuBlog), strlen($faraBlog), strlen($comanda)]));
// O campanie cu blocul „Articole blog” trimisă în două loturi (ca o campanie continuată a doua zi de limita zilnică a SMTP-ului),
// cu un articol publicat între loturi: toți abonații primesc aceleași articole (cele publicate până la începutul trimiterii), iar
// „Vezi” din Emailuri trimise le arată pe acestea; o randare nouă (builderul, previzualizarea) ia articolul nou.
$db->exec("INSERT INTO newsletter_lists (name, description, is_default) VALUES ('Lista articolelor', 'test', 0)");
$listaArt = (int) $db->lastInsertId();
$adreseArt = ['nlart1@exemplu.ro', 'nlart2@exemplu.ro', 'nlart3@exemplu.ro', 'nlart4@exemplu.ro'];
foreach ($adreseArt as $adresaArt) {
    $db->prepare('INSERT INTO newsletter_subscribers (email, name, status) VALUES (?, ?, \'active\')')->execute([$adresaArt, 'Art']);
    $db->prepare('INSERT INTO newsletter_list_subscribers (list_id, subscriber_id) VALUES (?, ?)')->execute([$listaArt, (int) $db->lastInsertId()]);
}
$blocArt = ['type' => 'articole', 'numar' => 2, 'pe_rand' => 2];
$db->prepare('INSERT INTO newsletter_campaigns (name, template_type, subscriber_list_id, subject, html_content, blocks_json, status)
    VALUES (\'Test: articole în două loturi\', \'newsletter\', ?, \'Din blog\', \'\', ?, \'draft\')')
    ->execute([$listaArt, json_encode([['type' => 'text', 'content' => 'Salut'], $blocArt])]);
$cArt = (int) $db->lastInsertId();
$mailInainteArt = glob($dosarMail . '/*.eml') ?: [];
$lot1 = $ns::sendCampaignNow($db, $cArt, $setari, 2, null, 'admin');
$inceputArt = (string) $unu('SELECT sent_at FROM newsletter_campaigns WHERE id = ?', [$cArt]);
$articoleLot1 = $publicate('1 = 1', 2);
sleep(1);
$db->exec("INSERT INTO blog_posts (title, slug, excerpt, content, published_at, is_published) VALUES
    ('Articol publicat între loturi (test)', 'articol-intre-loturi-test', 'Nou', 'x', NOW(), 1)");
$lot2 = $ns::sendCampaignNow($db, $cArt, $setari, 100, null, 'cron');
$corpuriArt = [];
foreach ($mailuriNoi($mailInainteArt) as $eml) {
    if (preg_match('/^To:.*?(nlart[1-4]@exemplu\.ro)/mi', $eml, $m) === 1) {
        $corpuriArt[$m[1]] = $corpMail($eml);
    }
}
$titluNou = 'Articol publicat între loturi (test)';
$aceleasi = count($corpuriArt) === 4 && count($articoleLot1) === 2 && count(array_filter($corpuriArt, static fn (string $c): bool
    => $ordine($c, $titluri($articoleLot1)) && !str_contains($c, htmlspecialchars($titluNou, ENT_QUOTES)))) === 4;
$idVezi = (int) $unu("SELECT id FROM email_send_history WHERE email_type = 'newsletter_campaign' AND recipient = 'nlart4@exemplu.ro' ORDER BY id DESC LIMIT 1");
$vezi = \App\Support\EmailContinut::previzualizare($db, $idVezi);
$acum = $ns::renderHtmlFromBlocks([$blocArt], 'Acum', false);
$verifica('S8 „Articole blog” într-o campanie trimisă în două loturi (ca una continuată a doua zi de limita zilnică), cu un articol '
    . 'publicat între ele: toți cei 4 abonați primesc aceleași 2 articole (cele publicate până la începutul trimiterii, sent_at), nu '
    . 'pe cel nou; „Vezi” din Emailuri trimise arată tot pe acestea; previzualizarea de acum ia articolul nou',
    ($lot1['sent'] ?? 0) === 2 && ($lot2['sent'] ?? 0) === 2 && ($lot2['finished'] ?? false) === true && $inceputArt !== '' && $aceleasi
    && ($vezi['stare'] ?? '') === 'campanie' && $ordine((string) $vezi['html'], $titluri($articoleLot1))
    && !str_contains((string) $vezi['html'], htmlspecialchars($titluNou, ENT_QUOTES))
    && str_contains($acum, htmlspecialchars($titluNou, ENT_QUOTES)),
    json_encode(['lot1' => $lot1['sent'] ?? null, 'lot2' => $lot2['sent'] ?? null, 'inceput' => $inceputArt, 'asteptate' => $titluri($articoleLot1),
        'cuNou' => array_keys(array_filter($corpuriArt, static fn (string $c): bool => str_contains($c, htmlspecialchars($titluNou, ENT_QUOTES)))),
        'mailuri' => count($corpuriArt), 'vezi' => $vezi['stare'] ?? null], JSON_UNESCAPED_UNICODE));
$db->exec("DELETE FROM blog_posts WHERE slug = 'articol-intre-loturi-test'");

// =====================================================================
$scrie('');
$scrie('== N. Blocul „Countdown”: normalizarea, emailul, imaginea semnată, cache-ul, paleta (3 dec 2026)');
$nu = \App\Support\NumaratoareEmail::class;
$gifA = \App\Support\GifAnimat::class;
$blocN = ['type' => 'numaratoare', 'sfarsit' => '2027-01-15T18:30', 'content' => 'Oferta se încheie în:', 'text_final' => 'Oferta s-a încheiat',
    'eticheta_zile' => 'zile', 'marime' => 'mediu', 'link_url' => '/magazin', 'box_color' => '#be185d', 'background' => '#fdf2f8'];
$normN = $ns::normalizeBlocks([$blocN, ['type' => 'numaratoare', 'sfarsit' => '2027-02-30T10:00', 'marime' => 'urias', 'mod' => 'altceva'],
    ['type' => 'numaratoare', 'mod' => 'cod', 'sfarsit' => 'x']]);
$verifica('N1 normalizarea: data și ora (ora României, forma câmpului datetime-local), o dată greșită golită, mărimea necunoscută → mare, '
    . 'modul necunoscut → data, „cod” rămâne; etichetele implicite', $normN[0]['type'] === 'numaratoare' && $normN[0]['sfarsit'] === '2027-01-15T18:30'
    && $normN[0]['mod'] === 'data' && $normN[0]['marime'] === 'mediu' && $normN[0]['eticheta_ore'] === 'ore' && $normN[1]['sfarsit'] === ''
    && $normN[1]['marime'] === 'mare' && $normN[1]['mod'] === 'data' && $normN[2]['mod'] === 'cod' && $normN[2]['sfarsit'] === '',
    json_encode($normN, JSON_UNESCAPED_UNICODE));
$htmlN = $ns::renderHtmlFromBlocks([$normN[0], $normN[1]], 'Countdown', false);
$urlN = preg_match('#<img src="(https?://[^"]+/newsletter/numaratoare/[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}\.gif)" width="480" height="94" alt="([^"]*)"#', $htmlN, $mN) === 1
    ? html_entity_decode($mN[1], ENT_QUOTES) : '';
$paramN = $urlN !== '' ? $nu::decodeaza(explode('.', basename($urlN))[0]) : null;
$verifica('N2 emailul: textul de deasupra, imaginea semnată (480×94, lățimea și înălțimea în etichetă, max-width pentru telefon), textul alternativ '
    . 'cu data, toată imaginea în linkul ales; parametrii: sfârșitul (ora României), culorile, etichetele cu litere mari, fără adresa de email; '
    . 'blocul cu data greșită nu desenează nimic', $urlN !== '' && str_contains($htmlN, 'Oferta se încheie în:') && str_contains($mN[2], '15.01.2027, ora 18:30')
    && str_contains($htmlN, 'max-width:100%') && preg_match('#<a href="https?://[^"]+/magazin"[^>]*><img src="[^"]+numaratoare#', $htmlN) === 1
    && is_array($paramN) && $paramN['sfarsit'] === (new DateTimeImmutable('2027-01-15 18:30', new DateTimeZone('Europe/Bucharest')))->getTimestamp()
    && $paramN['cutie'] === '#be185d' && $paramN['fundal'] === '#fdf2f8' && $paramN['zile'] === 'ZILE' && $paramN['final'] === 'OFERTA S-A ÎNCHEIAT'
    && substr_count($htmlN, '/newsletter/numaratoare/') === 1 && !str_contains($urlN, '@') && !str_contains(json_encode($paramN), '@'), mb_substr($htmlN, 0, 1500) . ' ' . json_encode($paramN, JSON_UNESCAPED_UNICODE));
// Modul „cod”: la trimitere semnul (înlocuit pentru fiecare abonat), în builder un cod de exemplu, într-o campanie nimic.
$cuSemn = $ns::renderHtmlFromBlocks([$normN[2]], 'Cod', false, true);
$faraSemn = $ns::renderHtmlFromBlocks([$normN[2]], 'Cod', false);
$abonatN = $ns::numaratoareAbonat($cuSemn, '2027-01-05 23:59:59');
$urlAbonatN = preg_match('#numaratoare/([A-Za-z0-9_-]+)\.#', $abonatN, $mA) === 1 ? $nu::decodeaza($mA[1]) : null;
$urlExempluN = preg_match('#numaratoare/([A-Za-z0-9_-]+)\.#', $faraSemn, $mE) === 1 ? $nu::decodeaza($mE[1]) : null;
$verifica('N3 modul „până expiră codul”: la trimitere un semn, înlocuit cu sfârșitul abonatului; fără cod (o campanie) blocul dispare; în builder '
    . 'și în previzualizări un cod de exemplu, peste 14 zile', str_contains($cuSemn, '<!--nl-numaratoare-cod:') && !str_contains($cuSemn, '<img')
    && ($urlAbonatN['sfarsit'] ?? 0) === (new DateTimeImmutable('2027-01-05 23:59:59'))->getTimestamp()
    && !str_contains($ns::numaratoareAbonat($cuSemn, null), 'numaratoare') && !str_contains($ns::numaratoareAbonat($cuSemn, null), '<img')
    && abs((int) ($urlExempluN['sfarsit'] ?? 0) - (time() + 14 * 86400)) < 86400 + 60, json_encode([$urlAbonatN, $urlExempluN]));
// Imaginea, prin serverul adevărat.
$imgN = $cerere('GET', $urlN);
$infoN = null;
try {
    $infoN = $gifA::descrie($imgN['corp']);
} catch (Throwable $e) {
    $infoN = $e->getMessage();
}
$verifica('N4 GET-ul adresei semnate: 200, image/gif, Cache-Control no-store, fără cookie; GIF89a întreg (antet, sfârșit „;”), 480×94, 60 de cadre '
    . 'de câte o secundă (60 de extensii de control), fără repetare la nesfârșit', $imgN['cod'] === 200 && ($imgN['antete']['content-type'] ?? '') === 'image/gif'
    && str_contains($imgN['antete']['cache-control'] ?? '', 'no-store') && !isset($imgN['antete']['set-cookie'])
    && str_starts_with($imgN['corp'], 'GIF89a') && str_ends_with($imgN['corp'], ';') && is_array($infoN) && $infoN['latime'] === 480 && $infoN['inaltime'] === 94
    && $infoN['cadre'] === 60 && $infoN['controale'] === 60 && $infoN['netscape'] === false && substr_count($imgN['corp'], "\x21\xF9\x04\x04\x64\x00") >= 60,
    json_encode([$imgN['cod'], $imgN['antete'], $infoN, strlen($imgN['corp'])]));
[$parN, $semnN] = explode('.', basename($urlN));
$altParam = $nu::parametri(['latime' => 600, 'fundal' => '#000000', 'cutie' => '#ff0000', 'cifre' => '#ffffff', 'etichete' => '#ffffff', 'zile' => 'Z',
    'ore' => 'O', 'min' => 'M', 'sec' => 'S', 'final' => ''], 1900000000);
$rauSemn = $cerere('GET', '/newsletter/numaratoare/' . $parN . '.' . strrev($semnN) . '.gif');
$rauParam = $cerere('GET', '/newsletter/numaratoare/' . $altParam . '.' . $semnN . '.gif');
$rauForma = $cerere('GET', '/newsletter/numaratoare/nimic.gif');
$cap = $cerere('HEAD', $urlN);
$verifica('N5 o semnătură greșită, alți parametri cu semnătura altora sau o adresă fără formă: 404, fără imagine; HEAD: 200 fără corp',
    $rauSemn['cod'] === 404 && $rauParam['cod'] === 404 && $rauForma['cod'] === 404 && !str_contains($rauSemn['corp'], 'GIF8')
    && !str_contains($rauParam['corp'], 'GIF8') && $cap['cod'] === 200 && $cap['corp'] === '', json_encode([$rauSemn['cod'], $rauParam['cod'], $rauForma['cod'], $cap['cod']]));
$expiratN = $ns::renderHtmlFromBlocks($ns::normalizeBlocks([['type' => 'numaratoare', 'sfarsit' => '2025-06-01T10:00', 'text_final' => 'Gata']]), 'x', false);
$urlExpN = preg_match('#src="([^"]+numaratoare[^"]+)"#', $expiratN, $mX) === 1 ? html_entity_decode($mX[1], ENT_QUOTES) : '';
$imgExpN = $cerere('GET', $urlExpN);
$infoExpN = null;
try {
    $infoExpN = $gifA::descrie($imgExpN['corp']);
} catch (Throwable $e) {
    $infoExpN = $e->getMessage();
}
$verifica('N6 după sfârșit: un singur cadru (00 și textul de după sfârșit), tot 200 image/gif', $imgExpN['cod'] === 200 && is_array($infoExpN)
    && $infoExpN['cadre'] === 1 && $infoExpN['latime'] === 600, json_encode([$imgExpN['cod'], $infoExpN]));
// Cadrele, desenul și cache-ul, direct.
$setN = $nu::decodeaza($parN);
$timpiN = [];
for ($i = 0; $i < 3; $i++) {
    $t0 = microtime(true);
    $gifN = $nu::gif(['sfarsit' => time() + 3 * 86400 + 3725] + $nu::setari(['marime' => 'mare']), time());
    $timpiN[] = (microtime(true) - $t0) * 1000;
}
sort($timpiN);
$finalN = $nu::gif(['sfarsit' => 1000 + 3] + $nu::setari(['marime' => 'mic']), 1000);
$verifica('N7 desenul: un GIF de 600 px se face repede (mediana sub 200 ms), cel mult 60 de cadre, mic (sub 80 KB); aproape de sfârșit se oprește la 00 (4 cadre)',
    $timpiN[1] < 200 && strlen($gifN) < 80000 && $gifA::descrie($gifN)['cadre'] === 60 && $gifA::descrie($finalN)['cadre'] === 4,
    json_encode([$timpiN, strlen($gifN), $gifA::descrie($finalN)]));
$dosarN = Paths::stocareSite('cache/numaratoare');
$vechiN = $dosarN . '/vechi-test.gif';
file_put_contents($vechiN, 'x');
touch($vechiN, time() - 3600);
@unlink($dosarN . '/.curatat');
$acumN = time() + 7;
$primulN = $nu::dinCache($parN, $setN, $acumN);
$alDoileaN = $nu::dinCache($parN, $setN, $acumN);
$verifica('N8 cache-ul: același GIF pentru aceleași setări în aceeași secundă (fișierul din storage/cache/numaratoare); fișierele vechi se șterg',
    $primulN === $alDoileaN && is_file($dosarN . '/' . sha1($parN) . '-' . $acumN . '.gif') && !is_file($vechiN), json_encode(glob($dosarN . '/*')));
@unlink($dosarN . '/' . sha1($parN) . '-' . $acumN . '.gif');
// Paleta builderului și pluginul oprit.
$builderN = $cerere('GET', '/admin/emails/builder?type=campaign&id=' . $cH, $jarAdmin)['corp'];
$comandaN = $cerere('GET', '/admin/emails/builder?type=ecommerce&ref=new_order', $jarAdmin)['corp'];
$licenta('toate', 'newsletter=oprit');
$opritN = $cerere('GET', $urlN);
$licenta('toate');
$verifica('N9 paleta: „Countdown” în newslettere (fără modul codului unic), nu în emailurile comenzilor; cu pluginul newsletter oprit adresa dă 404',
    str_contains($builderN, 'data-block-type="numaratoare"') && str_contains($builderN, '"numaratoareCod":false')
    && !str_contains($comandaN, 'data-block-type="numaratoare"') && $opritN['cod'] === 404, json_encode([strlen($builderN), strlen($comandaN), $opritN['cod']]));

// =====================================================================
$scrie('');
$scrie('== Q. Builderul (11 dec 2026): „Tăiat”, conturul și colțurile, coloanele păstrate pe telefon, blocul „Cod HTML”');
$hes = \App\Support\HtmlEmailSigur::class;
$bazaQ = rtrim((string) getenv('APP_URL'), '/');
$jsonQ = static fn (mixed $v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$scriptQ = (string) file_get_contents($radacina . '/views/admin/emails/builder-script.php');
// Q2: conturul și colțurile pe un bloc simplu, pe caseta lui (cea cu fundalul); cheile doar când sunt folosite.
$simpluQ = ['type' => 'image', 'image_url' => '/uploads/demo/ceai-de-menta.png', 'alt' => 'Ceai', 'background' => '#fef3c7', 'outlook' => 1, 'padding_left' => 20, 'padding_right' => 20];
$normQ2 = $ns::normalizeBlocks([$simpluQ + ['contur_latime' => 2, 'contur_culoare' => '#be185d', 'contur_stil' => 'dashed', 'colturi' => 16],
    $simpluQ + ['contur_latime' => 99, 'contur_culoare' => 'red;background:url(x)', 'contur_stil' => 'groove', 'colturi' => 400],
    $simpluQ + ['contur_latime' => 0, 'colturi' => 0, 'contur_culoare' => '#000000', 'contur_stil' => 'dotted']]);
$htmlQ2 = $ns::renderHtmlFromBlocks([$normQ2[0]], 'x', false);
$tipuriQ2 = [['type' => 'header', 'content' => 'T'], ['type' => 'text', 'content' => 'T'], ['type' => 'image', 'image_url' => '/x.png'], ['type' => 'button', 'label' => 'B'],
    ['type' => 'button', 'label' => 'B', 'outlook' => 1], ['type' => 'divider'], ['type' => 'video', 'video_url' => 'https://www.youtube.com/watch?v=abc'],
    ['type' => 'quote', 'content' => 'Q'], ['type' => 'social', 'links' => [['platform' => 'facebook', 'url' => 'https://facebook.com/x']]], ['type' => 'logo'],
    ['type' => 'menu', 'items' => [['label' => 'A', 'url' => '/a']]], ['type' => 'coupon', 'code' => 'X'], ['type' => 'spacer'], ['type' => 'html', 'cod' => '<p>h</p>']];
$faraConturQ2 = [];
foreach ($tipuriQ2 as $tipQ) {
    $faraConturQ2[$tipQ['type']] = !str_contains($ns::renderHtmlFromBlocks([$tipQ + ['contur_latime' => 1, 'colturi' => 3]], 'x', false),
        'border:1px solid #d1d5db;border-radius:3px;overflow:hidden;');
}
$verifica('Q2 conturul și colțurile pe un bloc simplu: pe caseta lui, cea cu fundalul (border, border-radius, overflow:hidden), pe fiecare tip de bloc; '
    . 'cheile se normalizează (grosimea 1–10 px, culoarea doar #…, linia solid / dashed / dotted, colțurile 1–40 px) și se scriu doar când sunt '
    . 'folosite: cu 0 (sau fără ele) blocul normalizat și emailul sunt octet cu octet cele de dinainte',
    str_contains($htmlQ2, '<div style="padding-top:0px;padding-bottom:0px;padding-left:20px;padding-right:20px;text-align:center;background:#fef3c7;'
        . 'border:2px dashed #be185d;border-radius:16px;overflow:hidden;"><img')
    && $normQ2[0]['contur_latime'] === 2 && $normQ2[0]['contur_culoare'] === '#be185d' && $normQ2[0]['contur_stil'] === 'dashed' && $normQ2[0]['colturi'] === 16
    && $normQ2[1]['contur_latime'] === 10 && $normQ2[1]['contur_culoare'] === '#d1d5db' && !isset($normQ2[1]['contur_stil']) && $normQ2[1]['colturi'] === 40
    && array_intersect_key($normQ2[2], array_flip(['contur_latime', 'contur_culoare', 'contur_stil', 'colturi'])) === []
    && $jsonQ($normQ2[2]) === $jsonQ($ns::normalizeBlocks([$simpluQ])[0]) && $ns::renderHtmlFromBlocks([$normQ2[2]], 'x') === $ns::renderHtmlFromBlocks([$simpluQ], 'x')
    && array_keys(array_filter($faraConturQ2)) === [], $jsonQ([$normQ2[1], array_keys(array_filter($faraConturQ2)), mb_substr($htmlQ2, -700)]));
// Q3: pe o secțiune cu coloane, pe fiecare coloană (nu pe secțiune), cu 5 px în jur; pozele „outlook” cât rămâne; tabelul pentru Outlook neatins.
$sectiuneQ3 = ['type' => 'columns_2', 'background' => '#f1f5f9', 'contur_latime' => 2, 'contur_culoare' => '#0f766e', 'colturi' => 12, 'columns' => [
    [['type' => 'image', 'image_url' => '/uploads/demo/ceai-de-tei.png', 'alt' => 'Tei', 'outlook' => 1, 'background' => '']],
    [['type' => 'text', 'content' => 'Dreapta', 'background' => '']]]];
$htmlQ3 = $ns::renderHtmlFromBlocks([$sectiuneQ3], 'x', false);
$farQ3 = $ns::renderHtmlFromBlocks([array_diff_key($sectiuneQ3, ['contur_latime' => 1, 'contur_culoare' => 1, 'colturi' => 1])], 'x', false);
$verifica('Q3 conturul și colțurile pe o secțiune cu coloane: pe fiecare coloană (caseta cu fundalul ei, nu pe secțiune), cu 5 px în jur (box-sizing, '
    . 'deci coloanele nu se rup); poza „outlook” din coloană are lățimea fără contur și spațiu (266 în loc de 280); tabelul condiționat pentru '
    . 'Outlook (<!--[if mso]>) e același', substr_count($htmlQ3, 'padding:10px;line-height:1.55;border:2px solid #0f766e;border-radius:12px;overflow:hidden;">') === 2
    && str_contains($htmlQ3, '<div style="padding-top:0px;padding-bottom:0px;background:#f1f5f9;font-size:0;text-align:center;"><!--[if mso]>')
    && substr_count($htmlQ3, 'text-align:left;box-sizing:border-box;padding:5px;">') === 2 && str_contains($htmlQ3, 'alt="Tei" width="266"')
    && str_contains($farQ3, 'alt="Tei" width="280"') && !str_contains($farQ3, 'border:2px')
    && substr_count($htmlQ3, '<!--[if mso]><td width="50%" valign="top"><![endif]-->') === 2 && substr_count($htmlQ3, '<!--[if mso]></td><![endif]-->') === 2
    && str_contains($htmlQ3, '<!--[if mso]><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="table-layout:fixed;"><tr><![endif]-->')
    && str_contains($htmlQ3, '<!--[if mso]></tr></table><![endif]-->'), mb_substr($htmlQ3, mb_strpos($htmlQ3, 'nl-card'), 1500));
// Q4: „Păstrează coloanele și pe telefon”: un rând de tabel adevărat; cheia doar bifat.
$sectiuneQ4 = ['type' => 'columns_3', 'background' => '#ffffff', 'pastreaza_mobil' => 1, 'columns' => [[['type' => 'text', 'content' => 'Unu']],
    [['type' => 'image', 'image_url' => '/uploads/demo/ceai-de-tei.png', 'alt' => 'Doi', 'outlook' => 1]], [['type' => 'text', 'content' => 'Trei']]]];
$normQ4 = $ns::normalizeBlocks([$sectiuneQ4, array_merge($sectiuneQ4, ['pastreaza_mobil' => 0]), array_diff_key($sectiuneQ4, ['pastreaza_mobil' => 1])]);
$htmlQ4 = $ns::renderHtmlFromBlocks([$normQ4[0]], 'x', false);
$sectiuneHtmlQ4 = (string) preg_replace('#^.*<div class="nl-card"[^>]*>|</div><!--\[if mso\]></td></tr></table><!\[endif\]--></body></html>$#s', '', $htmlQ4);
$verifica('Q4 „Păstrează coloanele și pe telefon”: secțiunea e un rând de tabel (<table role="presentation" width="100%">, <td width="33%" / "34%" '
    . 'valign="top">), fără coloanele care se rup (nl-col-div) și fără tabelul condiționat; poza „outlook” din coloană ca înainte (184 px); cheia '
    . '`pastreaza_mobil` = 1 doar bifat, altfel lipsește (blocul și emailul de dinainte)', str_contains($sectiuneHtmlQ4,
        '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;table-layout:fixed;"><tr><td width="33%" valign="top" '
        . 'style="width:33%;vertical-align:top;font-size:14px;text-align:left;"><div style="background:#ffffff;color:#1f2937;padding:10px;line-height:1.55;">')
    && substr_count($sectiuneHtmlQ4, '<td width="33%" valign="top"') === 2 && substr_count($sectiuneHtmlQ4, '<td width="34%" valign="top"') === 1
    && !str_contains($sectiuneHtmlQ4, 'nl-col-div') && !str_contains($sectiuneHtmlQ4, '<!--[if mso]><td') && str_contains($sectiuneHtmlQ4, 'alt="Doi" width="184"')
    && $normQ4[0]['pastreaza_mobil'] === 1 && !array_key_exists('pastreaza_mobil', $normQ4[1]) && $jsonQ($normQ4[1]) === $jsonQ($normQ4[2])
    && $ns::renderHtmlFromBlocks([$normQ4[1]], 'x') === $ns::renderHtmlFromBlocks([$normQ4[2]], 'x')
    && str_contains($ns::renderHtmlFromBlocks([$normQ4[1]], 'x', false), 'nl-col-div'), mb_substr($sectiuneHtmlQ4, 0, 900));
// Q5: HtmlEmailSigur: tot ce poate rula sau nu merge în email pleacă; markupul de email rămâne; documentul rămâne document.
$rauQ5 = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta http-equiv="refresh" content="0;url=https://rau.example"><title>T</title><base href="https://rau.example/">'
    . '<link rel="stylesheet" href="https://fonts.example/x.css"><script>alert(1)</script><style>@import url(https://rau.example/a.css);p{color:#333}</style></head>'
    . '<body onload="alert(2)" bgcolor="#eeeeee"><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" align="center" bgcolor="#ffffff">'
    . '<tr><td valign="top" colspan="2" style="padding:20px;background:url(javascript:alert(3))">Salut <b>{{prenume}}</b></td></tr></table>'
    . '<p onclick="alert(4)" style="color:red;width:expression(alert(5))">p</p><a href="javascript:alert(6)">j</a><a href=" JaVaScRiPt:alert(7)">k</a>'
    . '<a href="vbscript:msgbox(1)">v</a><a href="https://exemplu.ro/x?a=1&amp;b=2" target="_blank">bun</a><a href="mailto:x@exemplu.ro">m</a>'
    . '<a href="tel:+40700000000">t</a><a href="/magazin">cale</a><img src="data:image/png;base64,AAAA" alt="d"><img src="x" onerror="alert(8)">'
    . '<img src="https://exemplu.ro/p.png" alt="poza" width="300" style="display:block"><iframe src="https://rau.example" srcdoc="<script>alert(9)</script>"></iframe>'
    . '<object data="x"></object><embed src="x"><form action="/x"><input name="q"><button>Trimite</button><select><option>1</option></select><textarea>t</textarea></form>'
    . '<svg onload="alert(10)"><circle r="5"/></svg><video src="x.mp4"></video><div srcdoc="x" data-x="1" style="behavior:url(x.htc);-moz-binding:url(x);color:blue">d</div>'
    . '<center><font color="#ff0000" face="Arial" size="2">vechi</font></center><!--[if mso]><p>doar outlook</p><![endif]--><ul><li>unu</li></ul><h1>Titlu</h1>'
    . '<hr><br><sup>1</sup><sub>2</sub><small>mic</small><blockquote>c</blockquote><p title="</body></html><!--">t</p></body></html><script>alert(11)</script>';
$curatQ5 = $hes::curata($rauQ5);
$raportQ5 = $hes::raport($rauQ5);
$interziseQ5 = array_values(array_filter(['alert(', '<script', '<iframe', '<object', '<embed', '<form', '<input', '<button', '<select', '<textarea', '<svg', '<video',
    '<meta', '<title', '<base', '<link', 'srcdoc', 'data-x', 'data:image', 'behavior', '-moz-binding', '@import', 'expression', 'vbscript', 'doar outlook', '<!--'],
    static fn (string $x): bool => stripos($curatQ5, $x) !== false));
$pastrateQ5 = array_values(array_filter(['<html><head><style>p{color:#333}</style></head><body bgcolor="#eeeeee">',
    '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" align="center" bgcolor="#ffffff"><tr><td valign="top" colspan="2">Salut <b>{{prenume}}</b></td></tr></table>',
    '<p style="color:red">p</p><a>j</a><a>k</a><a>v</a><a href="https://exemplu.ro/x?a=1&amp;b=2" target="_blank" rel="noopener noreferrer">bun</a>',
    '<a href="mailto:x@exemplu.ro">m</a><a href="tel:+40700000000">t</a><a href="/magazin">cale</a><img src="https://exemplu.ro/p.png" alt="poza" width="300" style="display:block">',
    '<div style="color:blue">d</div><center><font color="#ff0000" face="Arial" size="2">vechi</font></center>',
    '<ul><li>unu</li></ul><h1>Titlu</h1><hr><br><sup>1</sup><sub>2</sub><small>mic</small><blockquote>c</blockquote><p>t</p></body></html>'],
    static fn (string $x): bool => !str_contains($curatQ5, $x)));
$asteptatScosQ5 = ['scripturi', 'cadre și obiecte (iframe, object, embed)', 'formulare (câmpuri și butoane de formular)', 'desene SVG', 'video, audio sau canvas',
    'atribute care pot rula cod (onclick, onload…, srcdoc)', 'adrese javascript:, vbscript: sau data:', 'stiluri nesigure (@import, expression(), behavior, url() care nu e https)',
    'foi de stil externe (<link>): stilurile lor nu ajung în email', 'eticheta <base>'];
$verifica('Q5 HtmlEmailSigur::curata (ce se salvează): pleacă scripturile, cadrele (iframe, object, embed), formularele, svg, video, meta, link, base, title, '
    . 'atributele on… și srcdoc, adresele javascript: / vbscript: / data: (și data:image), expression() / behavior / -moz-binding / @import, comentariile '
    . '(și cele pentru Outlook) și tot ce e după </body>; rămân tabelele de email cu atributele lor, linkurile http(s) / mailto / tel / căile, pozele '
    . 'https, center / font, {{token}}-urile; documentul rămâne document; e idempotentă; CodActiv nu mai găsește nimic; raportul numește ce s-a scos',
    $interziseQ5 === [] && $pastrateQ5 === [] && $hes::curata($curatQ5) === $curatQ5 && \App\Support\CodActiv::parti($curatQ5) === []
    && \App\Support\CodActiv::parti($rauQ5) !== [] && array_diff($asteptatScosQ5, $raportQ5['scos']) === [] && $raportQ5['nepuse'] === [],
    $jsonQ(['interzise' => $interziseQ5, 'lipsa' => $pastrateQ5, 'raport' => $raportQ5, 'curat' => $curatQ5]));
// Q6: stilurile puse pe elemente: specificitatea, ordinea, stilul propriu, !important, body / html, variabilele, @media și :hover în <style>.
$codQ6 = '<html><head><style>:root{--brand:#be185d}'
    . 'html{font-size:15px} body{margin:0;padding:24px;background:#f8fafc} body p{line-height:1.5}'
    . 'p{color:#333333;margin:0 0 12px} .lead{color:#0f766e} #nota{color:#7c3aed} p.lead{font-weight:700} td > p{margin:0}'
    . '.titlu{color:var(--brand);font-size:26px} .apasat{color:#111111 !important} [align=center]{text-align:center}'
    . 'a{color:#1d4ed8;text-decoration:none} a:hover{text-decoration:underline} @media only screen and (max-width:600px){.col{display:block;width:100%} p{font-size:17px}}'
    . 'tr:nth-child(even) td{background:#f1f5f9} @font-face{font-family:Proba;src:url(https://fonts.example/p.woff2)}</style></head>'
    . '<body><h1 class="titlu">Titlu</h1><p class="lead" id="nota">Lead</p><p class="lead">Al doilea</p><p style="color:#dc2626;margin:4px">Propriu</p>'
    . '<p class="apasat" style="color:#00ff00">Apăsat</p><table><tr><td align="center" class="col"><p>în celulă</p></td></tr></table><a href="https://exemplu.ro">link</a></body></html>';
$eQ6 = $hes::pentruEmail($hes::curata($codQ6), 'nl-html-q6');
$asteptatQ6 = '<div class="nl-html-q6" style="font-size:15px;margin:0;padding:24px;background:#f8fafc"><h1 class="titlu" style="color:#be185d;font-size:26px">Titlu</h1>'
    . '<p class="lead" id="nota" style="margin:0 0 12px;line-height:1.5;font-weight:700;color:#7c3aed">Lead</p>'
    . '<p class="lead" style="margin:0 0 12px;line-height:1.5;color:#0f766e;font-weight:700">Al doilea</p>'
    . '<p style="line-height:1.5;color:#dc2626;margin:4px">Propriu</p><p class="apasat" style="margin:0 0 12px;line-height:1.5;color:#111111 !important">Apăsat</p>'
    . '<table><tr><td align="center" class="col" style="text-align:center"><p style="color:#333333;line-height:1.5;margin:0">în celulă</p></td></tr></table>'
    . '<a href="https://exemplu.ro" style="color:#1d4ed8;text-decoration:none">link</a></div>';
$cssAsteptatQ6 = '.nl-html-q6 a:hover{text-decoration:underline !important}@media only screen and (max-width:600px){.nl-html-q6 .col{display:block !important;'
    . 'width:100% !important}.nl-html-q6 p{font-size:17px !important}}.nl-html-q6 tr:nth-child(even) td{background:#f1f5f9 !important}'
    . '@font-face{font-family:Proba;src:url(https://fonts.example/p.woff2)}';
$verifica('Q6 stilurile din <style> puse pe elemente (la randare): în ordinea specificității și apoi a scrierii (eticheta < clasa < id, „td > p”, „body p”), '
    . 'fără să schimbe stilul propriu al elementului (doar !important câștigă peste el, ca în browser), [atribut=valoare], var(--x) din :root înlocuit; '
    . 'body și html = învelișul blocului; ce nu se poate pune pe elemente (:hover, @media, :nth-child, @font-face) rămâne, limitat la bloc (.nl-html-…, '
    . 'și în @media), cu !important; deterministă (aceeași ieșire din codul salvat de două ori)',
    $eQ6['html'] === $asteptatQ6 && $eQ6['css'] === $cssAsteptatQ6
    && $eQ6['nepuse'] === ['a:hover', '@media only screen and (max-width:600px)', 'tr:nth-child(even) td', '@font-face']
    && $hes::pentruEmail($hes::curata($hes::curata($codQ6)), 'nl-html-q6') === $eQ6, $jsonQ($eQ6));
// Q7: blocul în email: conținutul lui <body> (fără <body>/</html> lipite), stilurile rămase într-un al doilea <style> din <head> (doar cu ele),
// un „p{}” lipit nu schimbă restul emailului, subsolul o singură dată (și cu tabelul pentru Outlook), linkurile urmărite, {{token}}-urile.
$blocuriQ7 = [['type' => 'text', 'content' => 'Textul de sus', 'background' => '#ffffff'],
    ['type' => 'html', 'cod' => $codQ6 . '<script>alert(1)</script>', 'colturi' => 10],
    ['type' => 'image', 'image_url' => '/uploads/demo/ceai-de-menta.png', 'alt' => 'c', 'outlook' => 1],
    ['type' => 'columns_2', 'columns' => [[['type' => 'html', 'cod' => '<style>p{color:#b91c1c} p:hover{color:#000}</style><p>Salut {{prenume}}, <a href="https://exemplu.ro/oferta">oferta</a></p>']], []]]];
$plinQ7 = $ns::renderHtmlFromBlocks($blocuriQ7, 'Subiect Q7');
preg_match_all('#<style>(.*?)</style>#s', $plinQ7, $stiluriQ7);
$doarTextQ7 = $ns::renderHtmlFromBlocks([$blocuriQ7[0]], 'x', false);
$textQ7 = (string) preg_replace('#^.*<div class="nl-card"[^>]*>|</div></body></html>$#s', '', $doarTextQ7);
$urmaritQ7 = $ns::injectClickTracking($plinQ7, 7, 9, $bazaQ);
$cssHtmlQ7 = (string) ($stiluriQ7[1][1] ?? '');
preg_match_all('/(?:^|})\s*([^{}@]+)\{/', (string) preg_replace('/@media[^{]*\{/', '}', $cssHtmlQ7), $selectoriQ7);
$verifica('Q7 blocul „Cod HTML” în email (și într-o coloană): conținutul lui <body> într-un tabel, cu clasa blocului, fără <body> / </html> / <script> '
    . 'lipite (un singur </body>, un singur </html>); stilurile rămase într-un al doilea <style> din <head>, fiecare selector limitat la un bloc; '
    . 'un email fără bloc „Cod HTML” (sau cu stiluri puse toate pe elemente) are un singur <style>; un „p{}” lipit nu schimbă blocul Text; subsolul o '
    . 'singură dată, înaintea sfârșitului tabelului pentru Outlook; linkurile din cod trec prin urmărirea clicurilor; {{prenume}} rămâne',
    count($stiluriQ7[1]) === 2 && str_contains($cssHtmlQ7, '@media only screen and (max-width:600px){.nl-html-')
    && array_filter(array_map('trim', $selectoriQ7[1]), static fn (string $s): bool => !str_starts_with($s, '.nl-html-') && $s !== 'font-family:Proba;src:url(https://fonts.example/p.woff2)') === []
    && str_contains($plinQ7, $textQ7) && substr_count($plinQ7, '</body>') === 1 && substr_count($plinQ7, '</html>') === 1 && substr_count($plinQ7, '<body') === 1
    && !str_contains($plinQ7, 'alert(1)') && substr_count($plinQ7, 'newsletter-unsubscribe-footer:start') === 1
    && str_contains($plinQ7, 'newsletter-unsubscribe-footer:end --><!--[if mso]></td></tr></table><![endif]--></body></html>')
    && str_contains($plinQ7, '<div style="padding-top:0px;padding-bottom:0px;border-radius:10px;overflow:hidden;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td><div class="nl-html-')
    && preg_match('#line-height:1\.55;"><div style="padding-top:0px;padding-bottom:0px;"><table role="presentation"[^>]*><tr><td><div class="nl-html-[0-9a-f]{10}"><p style="color:\#b91c1c">Salut \{\{prenume\}\}, <a href="https://exemplu\.ro/oferta">oferta</a></p></div></td></tr></table></div>#', $plinQ7) === 1
    && str_contains($cssHtmlQ7, ' p:hover{color:#000 !important}')
    && str_contains($urmaritQ7, '/newsletter/track/click/7/9/') && str_contains($urmaritQ7, '?url=' . rawurlencode('https://exemplu.ro/oferta'))
    && count(preg_match_all('#<style>#', $ns::renderHtmlFromBlocks([$blocuriQ7[0], ['type' => 'html', 'cod' => '<style>p{color:red}</style><p>x</p>']], 'x'), $m0) ? $m0[0] : []) === 1
    && count(preg_match_all('#<style>#', $doarTextQ7, $m1) ? $m1[0] : []) === 1, $jsonQ([count($stiluriQ7[1]), $cssHtmlQ7, mb_substr($plinQ7, mb_strpos($plinQ7, '<body'), 2500)]));
// Q8: normalizarea blocului: codul curățat la salvare, fără fundal implicit, și într-o coloană; un cod din care nu rămâne nimic nu desenează nimic.
$normQ8 = $ns::normalizeBlocks([['type' => 'html', 'cod' => '<p onclick="x()">a</p><script>b</script>'],
    ['type' => 'columns_2', 'columns' => [[['type' => 'html', 'cod' => '<iframe src="https://x"></iframe><b>c</b>', 'padding_top' => 4]], []]], ['type' => 'html', 'cod' => '<script>x</script>']]);
$verifica('Q8 normalizarea blocului „Cod HTML”: codul curățat (HtmlEmailSigur::curata) la salvare, fără fundal implicit, și într-o coloană; normalizarea '
    . 'e idempotentă; un cod din care nu rămâne nimic (doar un script) nu lasă nimic în email', $normQ8[0]['type'] === 'html' && $normQ8[0]['cod'] === '<p>a</p>'
    && $normQ8[0]['background'] === '' && $normQ8[1]['columns'][0][0]['type'] === 'html' && $normQ8[1]['columns'][0][0]['cod'] === '<b>c</b>'
    && $normQ8[1]['columns'][0][0]['padding_top'] === 4 && $jsonQ($ns::normalizeBlocks($normQ8)) === $jsonQ($normQ8)
    && !str_contains($ns::renderHtmlFromBlocks([$normQ8[2]], 'x', false), 'nl-html-') && $normQ8[2]['cod'] === '', $jsonQ($normQ8));
// Q9: builderul și HtmlEmailSigur folosesc aceleași liste (pânza curăță ca serverul); blocul e în paletă și se poate pune într-o coloană.
$listaJsQ9 = static fn (string $nume): array => preg_match('/const ' . $nume . ' = \[([^\]]*)\];/', $scriptQ, $m) === 1
    ? array_map(static fn (string $x): string => trim($x, " '"), explode(',', $m[1])) : [];
$verifica('Q9 pânza curăță codul cu aceleași liste ca serverul (HTML_ETICHETE / HTML_FARA / HTML_ATRIBUTE = HtmlEmailSigur::ETICHETE / FARA_CONTINUT / '
    . 'ATRIBUTE), într-un cadru cu sandbox fără allow-scripts; „Cod HTML” se poate pune și într-o coloană',
    $listaJsQ9('HTML_ETICHETE') === $hes::ETICHETE && $listaJsQ9('HTML_FARA') === $hes::FARA_CONTINUT && $listaJsQ9('HTML_ATRIBUTE') === $hes::ATRIBUTE
    && str_contains($scriptQ, 'sandbox="allow-same-origin" srcdoc=') && !str_contains($scriptQ, 'allow-same-origin allow-scripts') && in_array('html', $listaJsQ9('IN_COLOANA'), true),
    $jsonQ([array_diff($hes::ETICHETE, $listaJsQ9('HTML_ETICHETE')), array_diff($hes::FARA_CONTINUT, $listaJsQ9('HTML_FARA'))]));
// Q1: „Tăiat” pe pânză (butonul S, Ctrl+Shift+X; G7b îl încearcă în Chromium) → salvat din builder → în bază și în emailul salvat.
$paginaQ = $cerere('GET', '/admin/emails/builder?type=campaign&id=' . $cH, $jarAdmin)['corp'];
$blocTaiatQ = ['type' => 'text', 'content' => "Preț <s>199 lei</s> <b>149 lei</b>\nși <strike>vechi</strike>, <del>șters</del>", 'background' => '#ffffff'];
$salvareQ1 = json_decode($cerere('POST', '/admin/emails/builder', $jarAdmin, ['builder_type' => 'template', 'builder_id' => '0', 'builder_name' => 'Proba tăiat Q1',
    'builder_subject' => 'Q1', 'builder_blocks_json' => $jsonQ([$blocTaiatQ]), 'builder_is_active' => '1', 'ajax' => '1'])['corp'], true);
$randQ1 = $db->query('SELECT blocks_json, html_content FROM newsletter_templates WHERE id = ' . (int) ($salvareQ1['id'] ?? 0))->fetch(PDO::FETCH_ASSOC) ?: [];
$blocuriQ1 = json_decode((string) ($randQ1['blocks_json'] ?? ''), true);
$verifica('Q1 „Tăiat” (S): bara de pe pânză are butonul S (execCommand strikeThrough, „Tăiat (Ctrl+Shift+X)”) și scurtătura Ctrl+Shift+X; un text cu '
    . '<s> (și <strike>, <del>) salvat din builder rămâne în bază exact așa, iar emailul salvat și cel randat din bază îl au tăiat',
    str_contains($paginaQ, '<button type="button" data-cmd="strikeThrough" aria-label="Tăiat (Ctrl+Shift+X)" title="Tăiat (Ctrl+Shift+X)"><s>S</s></button>')
    && str_contains($scriptQ, "e.shiftKey && e.key.toLowerCase() === 'x'") && str_contains($scriptQ, "document.execCommand('strikeThrough')")
    && ($salvareQ1['ok'] ?? false) === true && is_array($blocuriQ1) && ($blocuriQ1[0]['content'] ?? '') === $blocTaiatQ['content']
    && str_contains((string) ($randQ1['html_content'] ?? ''), 'Preț <s>199 lei</s> <b>149 lei</b><br>și <strike>vechi</strike>, <del>șters</del>')
    && str_contains($ns::renderHtmlFromBlocks($blocuriQ1, 'x', false), 'Preț <s>199 lei</s>'), $jsonQ([$salvareQ1, $blocuriQ1[0]['content'] ?? null]));
// Q10: conturul și pe blocurile care citesc din bază (Produse, Countdown); paleta și panoul.
$produsQ = $db->query("SELECT id, name FROM products WHERE deleted_at IS NULL AND is_active = 1 AND image_url LIKE '/uploads/%' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
$cuConturQ10 = $ns::renderHtmlFromBlocks([['type' => 'products', 'mod' => 'manual', 'produse' => [['id' => (int) ($produsQ['id'] ?? 0), 'name' => 'x']], 'contur_latime' => 1, 'colturi' => 3],
    ['type' => 'numaratoare', 'sfarsit' => '2027-01-15T18:30', 'contur_latime' => 1, 'colturi' => 3]], 'x', false);
$verifica('Q10 conturul și pe blocurile Produse și Countdown; paleta are „Cod HTML” (Conținut), panoul „Contur și colțuri” (și „pe fiecare coloană”) '
    . 'și „Păstrează coloanele și pe telefon”; adminul general nu vede nota despre cod',
    substr_count($cuConturQ10, 'border:1px solid #d1d5db;border-radius:3px;overflow:hidden;') === 2 && str_contains($paginaQ, 'data-block-type="html"')
    && str_contains($paginaQ, 'aria-label="Adaugă blocul Cod HTML"') && str_contains($scriptQ, "'Contur și colțuri (pe fiecare coloană)'")
    && str_contains($scriptQ, "bifa('pastreaza_mobil'") && str_contains($scriptQ, 'Păstrează coloanele și pe telefon') && str_contains($paginaQ, '"adminGeneral":true'),
    mb_substr($cuConturQ10, 0, 600));
// Q11: lista de verificare: ce s-a scos din codul lipit și stilurile care nu se pot pune pe elemente; fără bloc „Cod HTML”, nimic nou.
$verQ11 = \App\Support\NewsletterVerificare::verifica($db, $setari, [['type' => 'header', 'content' => 'Salut'],
    ['type' => 'html', 'cod' => '<style>@media (max-width:600px){p{color:red}} a:hover{color:blue} p{margin:0}</style><p>x</p><script>alert(1)</script><form><input name="q"></form>'],
    ['type' => 'columns_2', 'columns' => [[['type' => 'html', 'cod' => '<iframe src="https://exemplu.ro"></iframe><p>y</p>']], []]]], 'Subiect Q11', [$listaTest], false);
$puncteQ11 = array_column($verQ11['puncte'], null, 'cheie');
$faraQ11 = array_column(\App\Support\NewsletterVerificare::verifica($db, $setari, [['type' => 'header', 'content' => 'Salut']], 'Subiect Q11', [$listaTest], false)['puncte'], null, 'cheie');
$verifica('Q11 lista de verificare: „Blocul Cod HTML are stiluri care nu se pot pune pe elemente (@media …, a:hover); unele programe de email nu le arată.” '
    . 'și „Din blocul Cod HTML s-au scos părți…” (scripturi, formulare, cadre; și dintr-o coloană), ca avertismente; fără bloc „Cod HTML”, niciunul',
    ($puncteQ11['html_stiluri']['stare'] ?? '') === 'avertisment'
    && ($puncteQ11['html_stiluri']['titlu'] ?? '') === 'Blocul Cod HTML are stiluri care nu se pot pune pe elemente (@media (max-width:600px), a:hover); unele programe de email nu le arată.'
    && ($puncteQ11['html_scos']['stare'] ?? '') === 'avertisment'
    && array_diff(['scripturi', 'formulare (câmpuri și butoane de formular)', 'cadre și obiecte (iframe, object, embed)'], $puncteQ11['html_scos']['detalii'] ?? []) === []
    && !isset($faraQ11['html_stiluri']) && !isset($faraQ11['html_scos']), $jsonQ([$puncteQ11['html_stiluri'] ?? null, $puncteQ11['html_scos'] ?? null]));
// Q12: garda codului activ: rolul emailuri nu poate salva un cod HTML cu script (mesajul spune ce să scoată; nimic salvat), dar fără script da;
// adminul general poate, iar în bază ajunge codul fără script; previzualizarea serverului e curată și are stilurile în <head>.
$jarEmailuriQ = $dosarLucru . '/jar-emailuri-q.txt';
$logareQ12 = $cerere('POST', '/admin/login', $jarEmailuriQ, ['email' => 'emailuri@exemplu.ro', 'password' => $parolaAdmin]);
$cuScriptQ = [['type' => 'html', 'cod' => '<p>Ofertă</p><script>alert(1)</script><img src="x" onerror="alert(2)">']];
$salvareQ12 = static fn (string $jar, array $blocuri, string $nume): array => $cerere('POST', '/admin/emails/builder', $jar, ['builder_type' => 'template',
    'builder_id' => '0', 'builder_name' => $nume, 'builder_subject' => 'Q12', 'builder_blocks_json' => $jsonQ($blocuri), 'builder_is_active' => '1', 'ajax' => '1']);
$sabloaneInainteQ = (int) $unu('SELECT COUNT(*) FROM newsletter_templates');
$refuzQ12 = $salvareQ12($jarEmailuriQ, $cuScriptQ, 'Proba Q12 refuz');
$refuzJQ12 = json_decode($refuzQ12['corp'], true);
$sabloaneDupaQ = (int) $unu('SELECT COUNT(*) FROM newsletter_templates');
$bunQ12 = json_decode($salvareQ12($jarEmailuriQ, [['type' => 'html', 'cod' => '<p>Ofertă</p>']], 'Proba Q12 curat')['corp'], true);
$generalQ12 = json_decode($salvareQ12($jarAdmin, $cuScriptQ, 'Proba Q12 general')['corp'], true);
$codGeneralQ12 = (json_decode((string) $unu('SELECT blocks_json FROM newsletter_templates WHERE id = ' . (int) ($generalQ12['id'] ?? 0)), true) ?: [[]])[0]['cod'] ?? null;
$previzQ12 = json_decode($cerere('POST', '/admin/emails/builder/preview', $jarAdmin, ['blocks_json' => $jsonQ([['type' => 'html', 'cod' => $codQ6 . '<script>alert(3)</script>']]),
    'subject' => 'Q12'])['corp'], true);
$verifica('Q12 garda codului activ (GardaCodActiv): rolul emailuri care salvează un bloc „Cod HTML” cu <script> e refuzat (422, mesajul cu ce să scoată din '
    . 'codul lipit, nimic salvat), fără script salvarea trece; adminul general salvează, iar în bază ajunge codul fără script și onerror; previzualizarea '
    . 'serverului: fără script, cu stilurile rămase în al doilea <style>', $logareQ12['cod'] === 302 && $refuzQ12['cod'] === 422 && ($refuzJQ12['ok'] ?? true) === false
    && str_contains((string) ($refuzJQ12['message'] ?? ''), \App\Http\GardaCodActiv::MESAJ_BUILDER) && str_contains((string) ($refuzJQ12['message'] ?? ''), 'Primul cod găsit')
    && $sabloaneDupaQ === $sabloaneInainteQ && ($bunQ12['ok'] ?? false) === true && ($generalQ12['ok'] ?? false) === true && $codGeneralQ12 === '<p>Ofertă</p>'
    && is_array($previzQ12) && ($previzQ12['ok'] ?? false) === true && !str_contains((string) $previzQ12['html'], 'alert(3)')
    && substr_count((string) $previzQ12['html'], '<style>') === 2 && str_contains((string) $previzQ12['html'], ' a:hover{text-decoration:underline !important}'),
    $jsonQ([$logareQ12['cod'], $refuzQ12['cod'], $refuzJQ12, $bunQ12, $generalQ12, $codGeneralQ12]));
// Q13 (revizuirea din 11 dec 2026): atributele xmlns / xmlns:… / xml:… (removeAttribute nu le scotea, nici cu javascript:), un „<” într-o
// valoare (CodActiv îl citea drept cod), CSS-ul neechilibrat (un șir sau o paranteză neînchisă înghițea în browser regulile de după, ale
// celorlalte blocuri), <body> din comentarii, codul stricat (un <tr> în afara tabelului) idempotent, randarea fără minute întregi (selectori lungi, mii de reguli).
$codQ13 = '<p xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:x" xml:lang="ro" xmlns:x="javascript:alert(1)" xml:base="javascript:alert(2)//">a</p>'
    . '<a href="/x" title="<script>alert(3)</script>">b</a><img src="https://exemplu.ro/p.png" alt="<img src=x onerror=alert(4)>" width="300">';
$cssQ13 = $hes::pentruEmail($hes::curata("<style>a:hover{font-family:\"A\n;color:red} b:hover{width:calc(100%} p[title=\"a\n]:hover{color:red} "
    . 'i:hover{color:green;font-family:"Open Sans",Arial;width:calc(100% - 2px)}</style><p style="font-family:\'B">x</p>'), 'nl-html-q13');
// Un „\"” scăpat nu deschide un șir: „/*” de după el e un comentariu (până la sfârșit), nu ajunge în CSS-ul emailului.
$comentQ13 = $hes::pentruEmail($hes::curata('<style>a:hover{content:\\"/*;color:red}' . "\n" . 'b:hover{color:blue}</style><p>x</p>'), 'nl-html-q13')['css'];
// Un „<body>” dintr-un comentariu, din <title> / <style> / <script> sau dintr-un atribut nu e corpul documentului (înainte, stilul lui <body> se pierdea).
$corpQ13 = $hes::curata('<!DOCTYPE html><html><head><!-- Fix pentru <body> --><title>Despre <body></title><style>/* <body> */ p{color:red}</style>'
    . '<script>var b="<body>";</script></head><body style="margin:0;background:#eeeeee"><p title="<body>">x</p></body></html>');
$malQ13 = '<p>a<tr><td>b</td></tr></p><table><td>c</table><a href="/x"><td>d</td></a><td>e';
$timpQ13 = microtime(true);
$adancQ13 = $hes::pentruEmail('<style>span ' . str_repeat('div ', 9) . 'p{color:red} div > p{margin:0}</style>' . str_repeat('<div>', 80) . '<p>x</p>' . str_repeat('</div>', 80), 'nl-html-q13');
$multeQ13 = $hes::pentruEmail('<style>' . str_repeat('*{color:#123}', 6000) . '</style>' . str_repeat('<p>x</p>', 6000), 'nl-html-q13');
$timpQ13 = microtime(true) - $timpQ13;
$verifica('Q13 HtmlEmailSigur, revizuirea: xmlns, xmlns:… și xml:… pleacă (și cu javascript:), ca orice atribut din afara listei; o valoare cu „<” pleacă '
    . '(după curățare CodActiv nu găsește nimic); din CSS pleacă declarațiile și selectorii cu un șir sau o paranteză neînchisă (sau cu „/*”, și după '
    . 'un „\\"” scăpat), iar regulile de după rămân; un <body> dintr-un comentariu, <title>, <style>, <script> sau atribut nu e corpul documentului; '
    . 'codul cu un <tr> / <td> în afara tabelului e idempotent; un selector cu 11 descendenți peste 80 de div-uri și 6000 de reguli `*` pentru 6000 de '
    . 'elemente se randează în câteva zecimi de secundă (înainte: minute)', $hes::curata($codQ13) === '<p>a</p><a href="/x">b</a><img src="https://exemplu.ro/p.png" width="300">'
    && \App\Support\CodActiv::parti($codQ13) !== [] && \App\Support\CodActiv::parti($hes::curata($codQ13)) === []
    && $cssQ13['css'] === '.nl-html-q13 a:hover{color:red !important}.nl-html-q13 i:hover{color:green !important;font-family:"Open Sans",Arial !important;'
        . 'width:calc(100% - 2px) !important}' && $cssQ13['html'] === '<div class="nl-html-q13"><p>x</p></div>'
    && $comentQ13 === '.nl-html-q13 a:hover{content:\\" !important}'
    && $corpQ13 === '<html><head><style>p{color:red}</style></head><body style="margin:0;background:#eeeeee"><p>x</p></body></html>'
    && $hes::curata($hes::curata($malQ13)) === $hes::curata($malQ13) && str_contains($adancQ13['html'], '<p style="margin:0">x</p>')
    && str_contains($multeQ13['html'], '<p style="color:#123">x</p>') && $timpQ13 < 5,
    $jsonQ(['curat' => $hes::curata($codQ13), 'css' => $cssQ13, 'coment' => $comentQ13, 'corp' => $corpQ13, 'mal' => [$hes::curata($malQ13), $hes::curata($hes::curata($malQ13))], 'timp' => $timpQ13]));

// Q14 (11 dec 2026): codul lipit nu se mută peste restul emailului — mai ales peste subsolul cu dezabonarea, care trebuie să se vadă.
// Pleacă position fixed / absolute (rămâne static / relative), deplasările (top, left, inset…), z-index, transform (și cu prefix) și marginile
// negative, din style="" și din <style> (și din regulile rămase, :hover); marginile pozitive rămân. Pânza are aceeași listă.
$codQ14 = '<style>.a{position:fixed;top:0;z-index:9;color:red} .b:hover{-webkit-transform:translateY(-500px);'
    . 'margin-top:-200px;margin-bottom:8px}</style><div class="a" style="position:absolute;left:-9px;margin:0 -10px;padding:4px">x</div>'
    . '<p class="b" style="position:relative;margin:10px auto;inset:0">y</p>';
$q14 = $hes::pentruEmail($hes::curata($codQ14), 'nl-html-q14');
$totQ14 = $q14['html'] . '|' . $q14['css'];
$verifica('Q14 HtmlEmailSigur: position fixed / absolute, top / left / inset, z-index, transform (și -webkit-) și marginile negative pleacă din '
    . 'style="" și din <style>, ca blocul să nu poată acoperi subsolul cu dezabonarea; position:relative, marginile pozitive și restul rămân; '
    . 'verificarea pomenește „poziționări”; pânza are aceeași listă (HTML_POZITIE = PROPRIETATI_POZITIE)',
    preg_match('/position:\s*(fixed|absolute)|z-index|transform|(^|[;{"\s])(top|left|inset):|margin:0 -10px|margin-top:-200px/', $totQ14) !== 1
    && str_contains($q14['html'], 'position:relative') && str_contains($q14['html'], 'margin:10px auto') && str_contains($q14['html'], 'padding:4px')
    && str_contains($q14['html'], 'color:red') && str_contains($q14['css'], 'margin-bottom:8px')
    && str_contains(implode('|', $hes::raport($codQ14)['scos']), 'poziționări') && $listaJsQ9('HTML_POZITIE') === $hes::PROPRIETATI_POZITIE,
    $jsonQ(['q14' => $q14, 'raport' => $hes::raport($codQ14), 'js' => $listaJsQ9('HTML_POZITIE')]));

// =====================================================================
if (!$faraBrowser) {
    $scrie('');
    $scrie('== G. Builderul în Chromium: Desktop / Mobil, pânza, scrisul pe pânză, pozele, tastatura (26 nov 2026)');
    $dosarCapturi = $dosarDev . '/newsletter-builder';
    @mkdir($dosarCapturi, 0775, true);
    $env = ['CMS_DEV_URL=' . $baza, 'CMS_DEV_ADMIN_EMAIL=' . $adminEmail, 'CMS_DEV_PAROLA=' . $parolaAdmin, 'CMS_DEV_CAPTURI=' . $dosarCapturi,
        'NO_PROXY=*', 'no_proxy=*'];
    $iesire = [];
    exec('env -u http_proxy -u https_proxy -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u all_proxy ' . implode(' ', array_map('escapeshellarg', $env))
        . ' node ' . escapeshellarg(__DIR__ . '/newsletter-builder-browser.cjs') . ' 2>&1', $iesire, $codNode);
    $rezultate = json_decode((string) end($iesire), true);
    if (!is_array($rezultate) || $rezultate === []) {
        $verifica('Chromium a rulat', false, 'cod ' . $codNode . ': ' . implode("\n", array_slice($iesire, -15)));
    } else {
        foreach ($rezultate as $rezultat) {
            $verifica((string) $rezultat['eticheta'], (bool) $rezultat['ok'], (string) $rezultat['detalii']);
        }
        $scrie('  INFO  capturile: ' . $dosarCapturi);
    }
}

// =====================================================================
if (!$faraBrowser) {
    $scrie('');
    $scrie('== P. Popup-ul de abonare în Chromium: mesajul rămâne după „Mă abonez”, cu „Închide” (4 dec 2026)');
    // Un antet ca al Biovitality (popup-ul e în antetul scris în admin; CSS-ul și JS-ul în public/assets), cu texte inventate.
    $db->prepare('INSERT INTO newsletter_optin_forms (name, slug, list_id, fields_json, is_active) VALUES (?, ?, ?, ?, 1)')
        ->execute(['Popup testului', 'popup-test-nl', $listaTest, json_encode([['type' => 'email', 'name' => 'email', 'required' => 1]])]);
    $db->exec('DELETE FROM newsletter_cereri_confirmare');
    $setare('welcome_popup_enabled', '0');   // popup-ul de bun venit al datelor demo ar acoperi formularul
    $setare('design_header_html', '<link rel="stylesheet" href="/assets/css/optin-popup.css">'
        . '<header style="padding:16px;border-bottom:1px solid #e5e7eb"><a href="/">Magazin Demo</a></header>'
        . '<div class="bv-optin" id="bv-optin" hidden><div class="bv-optin__backdrop"></div>'
        . '<div class="bv-optin__dialog" role="dialog" aria-modal="true" aria-labelledby="bv-optin-title">'
        . '<button type="button" class="bv-optin__x" aria-label="Închide" data-bv-optin-close>&times;</button>'
        . '<p class="bv-optin__kicker">NEWSLETTER</p><h2 class="bv-optin__title" id="bv-optin-title">Primește noutățile magazinului</h2>'
        . '<p class="bv-optin__text">Oferte și articole noi, o dată pe săptămână.</p>'
        . '<form class="bv-optin__form" id="bv-optin-form" method="post" action="/newsletter/optin/popup-test-nl">'
        . '<label class="bv-optin__label" for="bv-optin-email">Adresa de email</label>'
        . '<input class="bv-optin__input" id="bv-optin-email" type="email" name="email" required placeholder="nume@exemplu.ro">'
        . '<button type="submit" class="bv-optin__submit">Mă abonez</button></form>'
        . '<p class="bv-optin__msg" id="bv-optin-msg" hidden></p>'
        . '<button type="button" class="bv-optin__later" data-bv-optin-close>Nu acum</button></div></div>'
        . '<script src="/assets/js/optin-popup.js" defer></script>');
    $dosarCapturiP = $dosarDev . '/optin-popup';
    @mkdir($dosarCapturiP, 0775, true);
    $env = ['CMS_DEV_URL=' . $baza, 'CMS_DEV_CAPTURI=' . $dosarCapturiP, 'CMS_DEV_COOKIE=' . \App\Support\CookieConsent::nume(),
        'CMS_DEV_COOKIE_VAL=' . \App\Support\CookieConsent::valoare([]), 'NO_PROXY=*', 'no_proxy=*'];
    $iesire = [];
    exec('env -u http_proxy -u https_proxy -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u all_proxy ' . implode(' ', array_map('escapeshellarg', $env))
        . ' node ' . escapeshellarg(__DIR__ . '/optin-popup-browser.cjs') . ' 2>&1', $iesire, $codNode);
    $rezultate = json_decode((string) end($iesire), true);
    if (!is_array($rezultate) || $rezultate === []) {
        $verifica('Chromium a rulat (popup-ul)', false, 'cod ' . $codNode . ': ' . implode("\n", array_slice($iesire, -15)));
    } else {
        foreach ($rezultate as $rezultat) {
            $verifica((string) $rezultat['eticheta'], (bool) $rezultat['ok'], (string) $rezultat['detalii']);
        }
        $scrie('  INFO  capturile: ' . $dosarCapturiP);
    }
    $verifica('P11 abonările din popup: cereri de confirmare (dubla confirmare), niciun abonat activat direct',
        (int) $unu("SELECT COUNT(*) FROM newsletter_cereri_confirmare") >= 1
        && (int) $unu("SELECT COUNT(*) FROM newsletter_subscribers WHERE email LIKE 'popup-test%' AND status = 'active'") === 0);
}

// =====================================================================
$scrie('');
$scrie('== Final');
$puneLaLoc();
$verifica('baza pusă la loc: CHECKSUM TABLE identic pe fiecare tabel', $sumeBaza() === $sumeInainte,
    implode(', ', array_keys(array_diff_assoc($sumeBaza(), $sumeInainte))));
$eroriNoi = is_file($fisierErori) ? substr((string) file_get_contents($fisierErori), $pozitieErori) : '';
$verifica('nicio eroare PHP nouă în jurnal', preg_match_all('/PHP (Warning|Notice|Fatal error|Parse error)/', $eroriNoi) === 0, mb_substr($eroriNoi, 0, 1500));
$scrie('');
$scrie('Rezultat: ' . $trecute . ' verificări trecute, ' . $esuate . ' eșuate. Raport: ' . $fisierRaport);
exit($esuate === 0 ? 0 : 1);
