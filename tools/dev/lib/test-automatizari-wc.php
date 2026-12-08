<?php

declare(strict_types=1);

/**
 * Secțiunea W a porții G-automatizari (pista J a mutării unui site WooCommerce cu MailPoet; docs/MAGAZIN-WC.md, „J. Automatizările
 * newsletterului”), inclusă de tools/dev/test-automatizari.php înaintea secțiunii H, în același domeniu (aceleași ajutoare: $db,
 * $verifica, $automatizare, $abonat, $tura, $emailuriNoi, $rulari, $unu…; baza pusă la loc la final). În proces, cu pachetul unui
 * site mutat (wp-compat.json → mailpoet și magazin_wc, într-un dosar al testului):
 *
 *   W1 „Abonat nou” din confirmarea MailPoet adevărată (MailPoetCompat\Router, `subscription/confirm`) și din linkul CMS-ului: un
 *      singur drum (punctul `abonare.confirmata`), lista care a pornit fluxul în context, nicio a doua intrare; așteptarea de un minut;
 *   W2 acordul la fiecare email de marketing: abonatul scos de pe lista fluxului iese (`dezabonat_lista`), fără email;
 *   W3 „Cont nou” din checkout-ul WooCommerce (Checkout::plaseaza cu cont nou) și forma înregistrării din `/my-account/`;
 *   W4 „Comanda e livrată” pe drumul magazinului: o comandă doar cu un produs virtual și descărcabil, plătită (DupaPlata), trece în
 *      finalizată și pornește fluxul cu filtrul de produse; emailul de serviciu după cumpărare ajunge și la cumpărătorul neabonat
 *      (subsolul de serviciu, linkul de oprire, fără urmărire), emailul de marketing de după el nu (iese, `neabonat`); abonatul le
 *      primește pe amândouă; o comandă cu alt produs nu intră; validarea emailului de serviciu;
 *   W5 ritmul trimiterilor (RitmTrimitere): fără jeton, rularea rămâne scadentă la pasul ei, lotul se oprește și se reia;
 *   W6 nivelul „basic” al urmăririi MailPoet: emailurile automatizărilor fără pixel și fără linkuri rescrise.
 *
 * Toate datele sunt inventate (adrese @exemplu.ro).
 */

use App\Support\Automatizari\Ceas;
use App\Support\Automatizari\Flux;
use App\Support\DateSite;
use App\Support\Hooks;
use App\Support\MagazinWc\Checkout;
use App\Support\MagazinWc\Cos;
use App\Support\MagazinWc\DupaPlata;
use App\Support\MagazinWc\Produse;
use App\Support\MailPoetCompat\Jetoane;
use App\Support\MailPoetCompat\Router;
use App\Support\MailPoetCompat\Url;
use App\Support\NewsletterService;
use App\Support\Plugins;
use App\Support\RitmTrimitere;
use App\Support\Settings;
use App\Support\WpCompat;

$scrie('');
$scrie('== W. Pista J: declanșatorii unui site mutat de pe MailPoet și WooCommerce, acordul, ritmul, nivelul urmăririi');
$dosarW = $dosarDev . '/test-automatizari-w';
exec('rm -rf ' . escapeshellarg($dosarW));
@mkdir($dosarW . '/pachet', 0770, true);
file_put_contents($dosarW . '/pachet/wp-compat.json', '{"slash_final": true, "magazin_wc": true, "mailpoet": true}');
$pachetInainte = getenv('SITE_DATE_DOSAR') ?: null;
DateSite::reseteaza($dosarW . '/pachet');
WpCompat::reseteaza();
Plugins::folosesteStari($stariToate);
// Doar fluxurile acestei secțiuni sunt active (cele de mai sus, oprite; baza se pune la loc la final).
$db->exec("UPDATE automatizari SET stare = 'oprita' WHERE stare = 'activa'");
Ceas::fixeaza($acumReal());
$verifica('W: pachetul de probă are wp-compat → mailpoet și magazin_wc (în proces)', WpCompat::mailpoet() && WpCompat::magazinWc());

$db->exec("INSERT INTO newsletter_lists (name, description, is_default) VALUES ('Test J lista unu', 'Listă de test', 0)");
$listaW1 = (int) $db->lastInsertId();
$db->exec("INSERT INTO newsletter_lists (name, description, is_default) VALUES ('Test J lista doi', 'Listă de test', 0)");
$listaW2 = (int) $db->lastInsertId();
/** Un abonat în așteptare pe listele date (rândurile `subscribed`, ca după cererea din formular). */
$pendingW = static function (string $email, array $liste) use ($db): int {
    $db->prepare("INSERT INTO newsletter_subscribers (email, name, status, pending_at) VALUES (:e, 'Ilinca Proba', 'pending', NOW())")->execute(['e' => $email]);
    $id = (int) $db->lastInsertId();
    foreach ($liste as $l) {
        $db->prepare("INSERT INTO newsletter_list_subscribers (list_id, subscriber_id, status, updated_at) VALUES (:l, :s, 'subscribed', NOW())")
            ->execute(['l' => $l, 's' => $id]);
    }
    return $id;
};
/** Confirmarea prin routerul MailPoet adevărat (GET `?mailpoet_router&endpoint=subscription&action=confirm&data=…`), în proces. */
$confirmaMailPoet = static function (int $id, string $email) use ($db): void {
    $url = Url::abonare($db, 'confirm', ['id' => $id, 'email' => $email], Jetoane::ax1($id, $email));
    parse_str((string) parse_url($url, PHP_URL_QUERY), $get);
    // În proces (CLI) antetele și codul răspunsului nu se pot pune după ieșirea testului: doar acele avertismente se ignoră.
    set_error_handler(static fn (int $n, string $m): bool => str_contains($m, 'headers already sent'));
    ob_start();
    try {
        Router::router($db, $get, [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/?' . (string) parse_url($url, PHP_URL_QUERY)]);
    } finally {
        ob_end_clean();
        restore_error_handler();
    }
};
$pasiW1 = [['cheie' => 'w1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'minute']], ['cheie' => 'w2', 'tip' => 'email', 'setari' => ['email' => 'e1']]];
$aW1 = $automatizare('abonat_confirmat', ['liste' => [$listaW1]], $pasiW1, ['e1' => ['Bun venit pe lista unu', 'Mulțumim.']], false, 'J: abonat pe lista unu');
$aW1Oricare = $automatizare('abonat_confirmat', ['liste' => []], [['cheie' => 'w1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    ['e1' => ['Bun venit pe orice listă', 'Text']], true, 'J: abonat pe orice listă, cu reintrare');

// W1. Confirmarea MailPoet: un singur drum.
$sW1 = $pendingW('j.confirmare@exemplu.ro', [$listaW1, $listaW2]);
$confirmaMailPoet($sW1, 'j.confirmare@exemplu.ro');
$rW1 = $rulari($aW1);
$rW1o = $rulari($aW1Oricare);
$listeOricare = array_map(static fn (array $r): int => (int) (json_decode((string) $r['context_json'], true)['lista_id'] ?? 0), $rW1o);
sort($listeOricare);
$verifica('W1: confirmarea MailPoet (routerul adevărat) → abonatul activ, o singură rulare în fluxul listei unu, cu lista în context',
    $unu('SELECT status FROM newsletter_subscribers WHERE id = :id', ['id' => $sW1]) === 'active' && count($rW1) === 1
    && (int) (json_decode((string) $rW1[0]['context_json'], true)['lista_id'] ?? 0) === $listaW1 && (int) $rW1[0]['abonat_id'] === $sW1,
    json_encode($rW1));
$verifica('W1: „orice listă” cu reintrare: câte o rulare pe fiecare listă confirmată (ca MailPoet, un eveniment pe listă), nimic din punctul vechi',
    $listeOricare === [min($listaW1, $listaW2), max($listaW1, $listaW2)]
    && $unu("SELECT COUNT(*) FROM automatizari_jurnal WHERE automatizare_id = :a AND eveniment = 'intrat'", ['a' => $aW1]) === '1', json_encode($rW1o));
// Punctul CMS-ului (`newsletter.abonare_confirmata`) nu mai pornește nimic pe un site mutat: chemat direct, nicio rulare nouă.
Hooks::ruleaza('newsletter.abonare_confirmata', $db, $sW1, 'j.confirmare@exemplu.ro', []);
$confirmaMailPoet($sW1, 'j.confirmare@exemplu.ro');
$verifica('W1: punctul newsletter.abonare_confirmata chemat din nou și al doilea clic pe link → nicio a doua intrare',
    count($rulari($aW1)) === 1 && count($rulari($aW1Oricare)) === 2);
Flux::schimbaStarea($db, $aW1Oricare, 'oprita');
// Linkul de confirmare al CMS-ului, pe același site: tot prin abonare.confirmata, o singură rulare.
$sW1b = $pendingW('j.confirmare.cms@exemplu.ro', [$listaW1]);
NewsletterService::confirmaAbonare($db, (string) basename((string) parse_url(NewsletterService::urlConfirmare($sW1b, 'j.confirmare.cms@exemplu.ro', time()), PHP_URL_PATH)));
$verifica('W1: linkul de confirmare al CMS-ului pe site-ul mutat → aceeași cale, o singură rulare cu lista ei',
    count(array_filter($rulari($aW1), static fn (array $r): bool => $r['email'] === 'j.confirmare.cms@exemplu.ro')) === 1);
// Așteptarea de un minut, apoi emailul.
$mesajeW1a = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
Ceas::fixeaza(date('Y-m-d H:i:s', time() + 120));
$mesajeW1b = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$catreW1 = array_values(array_filter($mesajeW1b, static fn (string $m): bool => str_contains($m, 'Bun venit pe lista unu')));
$verifica('W1: așteptarea de un minut (nimic înainte), apoi emailul fluxului listei unu, câte unul pentru fiecare abonat',
    array_filter($mesajeW1a, static fn (string $m): bool => str_contains($m, 'Bun venit pe lista unu')) === [] && count($catreW1) === 2
    && $unu("SELECT COUNT(*) FROM automatizari_rulari WHERE automatizare_id = :a AND stare = 'terminata'", ['a' => $aW1]) === '2', (string) count($catreW1));

// W2. Acordul: scos de pe lista fluxului înaintea emailului → iese, fără email.
Ceas::fixeaza($acumReal());
$sW2 = $pendingW('j.scos.de.pe.lista@exemplu.ro', [$listaW1]);
$confirmaMailPoet($sW2, 'j.scos.de.pe.lista@exemplu.ro');
$db->prepare("UPDATE newsletter_list_subscribers SET status = 'unsubscribed', updated_at = NOW() WHERE list_id = :l AND subscriber_id = :s")
    ->execute(['l' => $listaW1, 's' => $sW2]);
Ceas::fixeaza(date('Y-m-d H:i:s', time() + 120));
$mesajeW2 = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$rW2 = array_values(array_filter($rulari($aW1), static fn (array $r): bool => $r['email'] === 'j.scos.de.pe.lista@exemplu.ro'));
$verifica('W2: abonatul activ scos de pe lista care a pornit fluxul → iese (`dezabonat_lista`), fără email',
    count($rW2) === 1 && $rW2[0]['stare'] === 'iesita' && $rW2[0]['motiv_iesire'] === 'dezabonat_lista'
    && array_filter($mesajeW2, static fn (string $m): bool => str_contains($m, 'j.scos.de.pe.lista@exemplu.ro')) === [], json_encode($rW2));

// W3. „Cont nou” din checkout-ul WooCommerce.
Ceas::fixeaza($acumReal());
$produsW = $db->query('SELECT id FROM products WHERE deleted_at IS NULL AND is_active = 1 AND price > 0 ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
$db->prepare('UPDATE products SET wc_id = :w, wc_virtual = 1, wc_descarcabil = 1, stock = 0, out_of_stock = 0 WHERE id = :id')
    ->execute(['w' => 990101, 'id' => (int) $produsW[0]]);
$db->prepare('UPDATE products SET wc_id = :w, wc_virtual = 1, wc_descarcabil = 1, stock = 0, out_of_stock = 0 WHERE id = :id')
    ->execute(['w' => 990102, 'id' => (int) $produsW[1]]);
$plaseaza = static function (string $email, int $wcId, bool $contNou) use ($db): int {
    $cos = Cos::din([]);
    Cos::adauga($db, $cos, $wcId, 1);
    $v = array_merge(Checkout::gol(), ['prenume' => 'Radu', 'nume' => 'Proba', 'email' => $email, 'telefon' => '0700000000', 'strada' => 'Strada Exemplu 1',
        'localitate' => 'Orașul Demo', 'judet' => 'CJ', 'cod_postal' => '000000']);
    $r = Checkout::plaseaza($db, $cos, $v, null, ['cont_nou' => $contNou, 'newsletter' => false]);
    if (empty($r['ok'])) {
        throw new RuntimeException('checkout-ul de probă n-a plasat comanda: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
    }
    return (int) $r['comanda']['id'];
};
$aW3 = $automatizare('cont_creat', [], [['cheie' => 'w1', 'tip' => 'email', 'setari' => ['email' => 'e1']]], ['e1' => ['Contul tău nou', 'Bine ai venit.']], false,
    'J: cont nou');
$abonat('j.cont.abonat@exemplu.ro', 'active', [$listaW2]);
$plaseaza('j.cont.abonat@exemplu.ro', 990102, true);
$plaseaza('j.cont.neabonat@exemplu.ro', 990102, true);
$rW3 = $rulari($aW3);
$verifica('W3: checkout-ul WooCommerce cu cont nou → cont.creat: abonatul activ intră în „Cont nou creat”, cumpărătorul neabonat nu (marketing)',
    count($rW3) === 1 && $rW3[0]['email'] === 'j.cont.abonat@exemplu.ro' && (int) $rW3[0]['utilizator_id'] > 0
    && $unu('SELECT COUNT(*) FROM users WHERE email = :e', ['e' => 'j.cont.neabonat@exemplu.ro']) === '1', json_encode($rW3));
Flux::schimbaStarea($db, $aW3, 'oprita');
$sursaCheckout = (string) file_get_contents($radacina . '/src/Support/MagazinWc/Checkout.php');
$sursaCont = (string) file_get_contents($radacina . '/src/Http/Controllers/ContWcController.php');
$verifica('W3: înregistrarea din /my-account/ și checkout-ul cheamă cont.creat după crearea contului (ContWcController, Checkout::plaseaza)',
    preg_match('/Conturi::creeaza\(\$db, \$r\[\'email\'\].{0,400}Hooks::ruleaza\(\'cont\.creat\', \$db, \$id,/s', $sursaCont) === 1
    && preg_match('/optinCheckout.{0,400}Hooks::ruleaza\(\'cont\.creat\', \$db, \$contId, \$v\[\'email\'\]\)/s', $sursaCheckout) === 1);

// W4. „Comanda e livrată” prin DupaPlata (comanda doar cu un produs virtual și descărcabil se finalizează pe loc), cu filtrul de produse.
$aW4 = $automatizare('comanda_finalizata', ['produse' => [(int) $produsW[0]]], [
    ['cheie' => 'w1', 'tip' => 'email', 'setari' => ['email' => 'e1', 'serviciu' => true]],
    ['cheie' => 'w2', 'tip' => 'email', 'setari' => ['email' => 'e2']],
], ['e1' => ['Fișierele comenzii tale', 'Mulțumim pentru comandă, {{prenume}}.'], 'e2' => ['Încă o idee pentru tine', 'Un email de marketing.']], true,
    'J: după cumpărare');
$platesteW = static function (int $comanda) use ($db): void {
    $db->prepare("UPDATE orders SET status = 'processing', payment_status = 'paid', paid_at = NOW(), wc_status = 'wc-processing' WHERE id = :id")
        ->execute(['id' => $comanda]);
    DupaPlata::ruleaza($db, $comanda, 'webhook');
};
$abonat('j.cumparator.abonat@exemplu.ro', 'active', [$listaW2], 0, 'Sorina Proba');
$cNeabonat = $plaseaza('j.cumparator.neabonat@exemplu.ro', 990101, false);
$cAbonat = $plaseaza('j.cumparator.abonat@exemplu.ro', 990101, false);
$cAltProdus = $plaseaza('j.alt.produs@exemplu.ro', 990102, false);
foreach ([$cNeabonat, $cAbonat, $cAltProdus] as $c) {
    $platesteW($c);
}
$rW4 = $rulari($aW4);
$verifica('W4: comenzile plătite doar cu produse virtuale și descărcabile trec în „finalizată” prin DupaPlata și pornesc fluxul (cu filtrul de produse): '
    . 'cumpărătorul neabonat intră (fără abonat_id), abonatul la fel, comanda cu alt produs nu',
    $unu('SELECT status FROM orders WHERE id = :id', ['id' => $cNeabonat]) === 'completed' && count($rW4) === 2
    && count(array_filter($rW4, static fn (array $r): bool => $r['email'] === 'j.cumparator.neabonat@exemplu.ro' && $r['abonat_id'] === null
        && (int) $r['comanda_id'] === $cNeabonat)) === 1
    && count(array_filter($rW4, static fn (array $r): bool => $r['email'] === 'j.alt.produs@exemplu.ro')) === 0, json_encode($rW4));
$mesajeW4 = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$pentru = static fn (array $mesaje, string $adresa, string $subiect): array => array_values(array_filter($mesaje,
    static fn (string $m): bool => str_contains($m, 'To: ' . $adresa) && str_contains($m, $subiect)));
$tNeabonat = $pentru($mesajeW4, 'j.cumparator.neabonat@exemplu.ro', 'Fișierele comenzii tale');
$verifica('W4: emailul de serviciu după cumpărare ajunge la cumpărătorul neabonat: subsolul de serviciu cu linkul de oprire al declanșatorului, '
    . 'fără pixel și fără linkuri rescrise, fără dezabonarea newsletterului', count($tNeabonat) === 1
    && str_contains($tNeabonat[0], '/automatizari/oprire/comanda_finalizata/') && str_contains($tNeabonat[0], 'ai cumpărat de pe')
    && !str_contains($tNeabonat[0], '/automatizari/d/') && !str_contains($tNeabonat[0], '/automatizari/c/')
    && !str_contains($tNeabonat[0], '/newsletter/unsubscribe/'), mb_substr(implode("\n----\n", $tNeabonat), 0, 600));
$rNeabonat = array_values(array_filter($rulari($aW4), static fn (array $r): bool => $r['email'] === 'j.cumparator.neabonat@exemplu.ro'));
$verifica('W4: emailul de marketing de după el nu pleacă la cumpărătorul neabonat: rularea iese (`neabonat`) la pasul lui',
    $pentru($mesajeW4, 'j.cumparator.neabonat@exemplu.ro', 'Încă o idee pentru tine') === [] && ($rNeabonat[0]['stare'] ?? '') === 'iesita'
    && ($rNeabonat[0]['motiv_iesire'] ?? '') === 'neabonat' && ($rNeabonat[0]['pas_curent'] ?? '') === 'w2', json_encode($rNeabonat));
$mAbonat = $pentru($mesajeW4, 'j.cumparator.abonat@exemplu.ro', 'Încă o idee pentru tine');
$verifica('W4: abonatul le primește pe amândouă: emailul de serviciu (urmărit, fiind abonat activ) și cel de marketing, cu dezabonarea newsletterului',
    count($pentru($mesajeW4, 'j.cumparator.abonat@exemplu.ro', 'Fișierele comenzii tale')) === 1 && count($mAbonat) === 1
    && str_contains($mAbonat[0], '/newsletter/unsubscribe/') && str_contains($mAbonat[0], '/automatizari/d/')
    && $unu("SELECT COUNT(*) FROM automatizari_trimiteri WHERE automatizare_id = :a AND stare = 'sent'", ['a' => $aW4]) === '3');
// Validarea: emailul de serviciu doar la declanșatorii comenzilor și doar chiar după declanșator.
$pasiRai = Flux::pasi($db, $aW4);
$pasiRai['w2']['setari']['serviciu'] = true;
$pasiRai['w1']['setari'] = ['email_id' => (int) $pasiRai['w1']['setari']['email_id']];
$problemeDupa = Flux::problemePornire($db, Flux::citeste($db, $aW4), $pasiRai);
$abonatSrv = Flux::citeste($db, $aW1);
$problemeAbonat = Flux::problemePornire($db, $abonatSrv, ['w2' => ['cheie' => 'w2', 'tip' => 'email', 'setari' => ['email_id' => 0, 'serviciu' => true],
    'urmator' => null, 'da' => null, 'nu' => null, 'ordine' => 1]]);
$verifica('W4: validarea: un email de serviciu după un email de marketing nu pornește; nici într-un flux „Abonat nou”',
    count(array_filter($problemeDupa, static fn (string $p): bool => str_contains($p, 'chiar după declanșator'))) === 1
    && count(array_filter($problemeAbonat, static fn (string $p): bool => str_contains($p, 'doar într-un flux pornit de o comandă'))) === 1,
    json_encode([$problemeDupa, $problemeAbonat]));
Flux::schimbaStarea($db, $aW4, 'oprita');

// W5. Ritmul trimiterilor: un jeton, două emailuri scadente.
$aW5 = $automatizare('abonat_confirmat', ['liste' => [$listaW2]], [['cheie' => 'w1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    ['e1' => ['Ritmul trimiterilor', 'Text']], false, 'J: ritmul');
foreach (['j.ritm.unu@exemplu.ro', 'j.ritm.doi@exemplu.ro'] as $e) {
    $confirmaMailPoet($pendingW($e, [$listaW2]), $e);
}
RitmTrimitere::uita();
RitmTrimitere::configureaza($db, 1, 3600);
$mesajeW5a = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$asteaptaW5 = $unu("SELECT COUNT(*) FROM automatizari_rulari WHERE automatizare_id = :a AND stare = 'activa' AND pas_curent = 'w1' AND urmatoarea_la <= :acum",
    ['a' => $aW5, 'acum' => Ceas::sql()]);
$db->exec("UPDATE buget_trimitere SET jetoane = 1 WHERE nume = 'smtp'");
$mesajeW5b = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$db->exec("DELETE FROM buget_trimitere WHERE nume = 'smtp'");
RitmTrimitere::uita();
$verifica('W5: ritmul (1 jeton): un email pleacă, a doua rulare rămâne scadentă la pasul ei și lotul se oprește; cu un jeton nou, pleacă și ea',
    count(array_filter($mesajeW5a, static fn (string $m): bool => str_contains($m, 'Ritmul trimiterilor'))) === 1 && $asteaptaW5 === '1'
    && count(array_filter($mesajeW5b, static fn (string $m): bool => str_contains($m, 'Ritmul trimiterilor'))) === 1
    && $unu("SELECT COUNT(*) FROM automatizari_rulari WHERE automatizare_id = :a AND stare = 'terminata'", ['a' => $aW5]) === '2', $asteaptaW5);

// W6. Nivelul „basic” al urmăririi MailPoet: fără pixel și fără linkuri rescrise, și pentru abonații care n-au refuzat urmărirea.
Settings::save($db, [NewsletterService::CHEIE_NIVEL_URMARIRE => 'basic']);
$aW6 = $automatizare('abonat_confirmat', ['liste' => [$listaW1]], [['cheie' => 'w1', 'tip' => 'email', 'setari' => ['email' => 'e1']]],
    ['e1' => ['Nivelul basic', 'Vezi https://exemplu.ro/oferta']], false, 'J: basic');
Flux::schimbaStarea($db, $aW1, 'oprita');
$confirmaMailPoet($pendingW('j.basic@exemplu.ro', [$listaW1]), 'j.basic@exemplu.ro');
$mesajeW6 = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$db->prepare('DELETE FROM settings WHERE `key` = :k')->execute(['k' => NewsletterService::CHEIE_NIVEL_URMARIRE]);
$basic = array_values(array_filter($mesajeW6, static fn (string $m): bool => str_contains($m, 'Nivelul basic')));
$verifica('W6: nivelul „basic” al urmăririi MailPoet → emailul automatizării fără pixel și fără linkuri rescrise, cu dezabonarea',
    count($basic) === 1 && !str_contains($basic[0], '/automatizari/d/') && !str_contains($basic[0], '/automatizari/c/')
    && str_contains($basic[0], '/newsletter/unsubscribe/'), mb_substr($basic[0] ?? '', 0, 400));

foreach ([$aW1Oricare, $aW3, $aW4, $aW5, $aW6] as $idW) {
    Flux::schimbaStarea($db, $idW, 'oprita');
}
Ceas::fixeaza(null);
DateSite::reseteaza($pachetInainte);
WpCompat::reseteaza();
Produse::reseteaza();
exec('rm -rf ' . escapeshellarg($dosarW));
