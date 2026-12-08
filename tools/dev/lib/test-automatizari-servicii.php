<?php

declare(strict_types=1);

/**
 * Secțiunile emailurilor de serviciu ale porții G-automatizari (docs/PLUGINURI.md, „Automatizări newsletter”, declanșatorii
 * membrilor, ai donațiilor și ai conturilor), incluse de tools/dev/test-automatizari.php înaintea secțiunii H, în același
 * domeniu (aceleași ajutoare: $db, $cerere, $verifica, $automatizare, $tura, $emailuriNoi…; baza pusă la loc la final):
 *
 *   A2 regulile, fără server; B2 declanșatorii membrilor prin căile lor adevărate (decizia din admin, webhook-ul Stripe și
 *   întoarcerea de la Stripe pe un server al testului cu un Stripe fals, prelungirea din admin, scanările); C2 emailurile de
 *   serviciu; D2 linkul de oprire; D3 publicul; E2 bugetul și căderea; F2 stările pluginurilor; B3 declanșatorii donațiilor
 *   (webhook-urile Stripe și reluările lor, ștergerea contului, donatorul inactiv, condiția „A donat…”); B4 conturile (ziua
 *   ultimei logări, adresa neconfirmată, fără logare, „Are cont pe site”); B5 plata cotizației înainte de expirare (setarea
 *   din Setări conturi, oprită implicit); G2 adminul; L2 revizuirea (scanările nu se blochează în cei care nu pot intra,
 *   schimbarea declanșatorului scoate rulările în curs, ștergerea contului le scoate și pe cele ale donațiilor fără cont);
 *   K fără automatizări.
 *
 * Toate datele sunt inventate (adrese @exemplu.ro).
 */

use App\Support\Automatizari\CadereSimulata;
use App\Support\Automatizari\Catalog;
use App\Support\Automatizari\Ceas;
use App\Support\Automatizari\Conditii;
use App\Support\Automatizari\DeclansatoareServicii;
use App\Support\Automatizari\Flux;
use App\Support\Automatizari\Motor;
use App\Support\Automatizari\Rulari;
use App\Support\Automatizari\Sabloane;
use App\Support\Automatizari\Servicii;
use App\Support\Automatizari\Trimitere;
use App\Support\BugetTrimitere;
use App\Support\Hooks;
use App\Support\NewsletterService;
use App\Support\Plugins;
use App\Support\Settings;

// Fluxurile secțiunilor de dinainte se opresc (rulările lor nu mai sunt scadente aici); baza se pune oricum la loc la final.
$db->exec("UPDATE automatizari SET stare = 'oprita' WHERE stare = 'activa'");

// ── A2. Regulile, fără server ───────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== A2. Emailurile de serviciu: regulile, fără server');
$verifica('setările declanșatorilor membrilor curățate: zilele aduse între limite, id-urile doar numere',
    Catalog::setariDeclansator('cotizatie_expira', ['zile' => 999, 'categorii' => ['3', 'x', -1, 3]]) === ['zile' => 90, 'categorii' => [3]]
    && Catalog::setariDeclansator('cotizatie_expirata', ['zile' => 0]) === ['zile' => 1, 'categorii' => []]
    && Catalog::setariDeclansator('cotizatie_platita', ['si_gratuita' => 'on', 'doar_prima' => 'nu']) === ['si_gratuita' => true, 'doar_prima' => false, 'categorii' => []]
    && Catalog::setariDeclansator('cerere_aprobata', ['categorii' => '4, 5']) === ['categorii' => [4, 5]]);
$verifica('condiția „Categoria de membru este…”: doar id-uri', Catalog::setariPas('daca', ['conditie' => 'categorie_membru', 'categorii' => ['7', 'a']])
    === ['conditie' => 'categorie_membru', 'categorii' => [7]]);
$verifica('publicul: membrii = serviciu, comenzile = abonați; reintrarea mereu la cotizații', Catalog::eServiciu('cotizatie_expira')
    && !Catalog::eServiciu('comanda_plasata') && Catalog::reintrareMereu('cotizatie_platita') && !Catalog::reintrareMereu('cerere_aprobata'));
$verifica('un flux de serviciu nu are pasul „Cod unic de reducere”; unul de marketing îl are (cu cupoanele pe site)',
    !array_key_exists('cod_reducere', Catalog::pasiDisponibili('cotizatie_expira')) && array_key_exists('cod_reducere', Catalog::pasiDisponibili('comanda_plasata')));
$verifica('tipurile de pas rămân exact aceleași (PASI neschimbat)', array_keys(Catalog::PASI) === ['asteapta', 'daca', 'email', 'anunta', 'cod_reducere',
    'eticheta_adauga', 'eticheta_scoate', 'lista_muta', 'lista_adauga']);
$stariToateA2 = array_fill_keys(Plugins::chei(), Plugins::PORNIT);
Plugins::folosesteStari(array_merge($stariToateA2, ['membri' => Plugins::OPRIT]));
$faraMembri = [Catalog::declansatoareDisponibile(), Catalog::conditiiDisponibile(), Sabloane::lista()];
Plugins::folosesteStari(array_merge($stariToateA2, ['membri' => Plugins::SE_OPRESTE]));
$membriSeOpreste = Catalog::declansatoareDisponibile();
Plugins::folosesteStari($stariToateA2);
$verifica('fără membri: declanșatorii, condițiile și șabloanele lor nu se oferă; cât se oprește, se văd încă',
    !array_key_exists('cotizatie_expira', $faraMembri[0]) && !array_key_exists('membru_activ', $faraMembri[1]) && !array_key_exists('bun_venit_membru', $faraMembri[2])
    && array_key_exists('cotizatie_expira', $membriSeOpreste) && array_key_exists('membru_activ', Catalog::conditiiDisponibile()));
$verifica('codurile builderului: la membri cele ale membrilor, fără cod de reducere și comandă; la comenzi cele vechi și {{nume}}',
    Catalog::coduriPentru('cotizatie_expira') === ['{{prenume}}', '{{nume}}', '{{email}}', '{{magazin}}', '{{cod_membru}}', '{{categoria}}', '{{data_expirarii}}',
        '{{zile_ramase}}', '{{link_cotizatie}}']
    && Catalog::coduriPentru('comanda_plasata') === ['{{prenume}}', '{{nume}}', '{{email}}', '{{cod_reducere}}', '{{cod_reducere_valoare}}',
        '{{cod_reducere_expira}}', '{{numar_comanda}}', '{{total_comanda}}', '{{magazin}}'], json_encode(Catalog::coduriPentru('cotizatie_expira')));
$cheiPhpSql = [];
foreach ([['Ana.Membru@Exemplu.ro', 'expira:5:2026-12-01 10:00:00'], ['ana.membru@exemplu.ro', 'expirata:5:2027-01-31 23:59:59'],
    ['ana.membru@exemplu.ro', 'cotizatie:17'], ['ana.membru@exemplu.ro', 'cerere:3']] as [$e, $ev]) {
    $stmt = $db->prepare("SELECT SHA2(CONCAT(LOWER(:e), '|', :ev), 256)");
    $stmt->execute(['e' => $e, 'ev' => $ev]);
    $cheiPhpSql[] = Rulari::amprenta($e, $ev) === (string) $stmt->fetchColumn();
}
$stmt = $db->query("SELECT SHA2(CONCAT(LOWER('ana.membru@exemplu.ro'), '|expira:', 5, ':', DATE_FORMAT('2026-12-01 10:00:00', '%Y-%m-%d %H:%i:%s')), 256)");
$cheiPhpSql[] = Rulari::amprenta('ana.membru@exemplu.ro', 'expira:5:2026-12-01 10:00:00') === (string) $stmt->fetchColumn();
$verifica('cheia rulării: aceeași în PHP și în SQL pentru fiecare formă de eveniment (cu datele formatate în SQL)', !in_array(false, $cheiPhpSql, true),
    json_encode($cheiPhpSql));
$amprentaA2 = NewsletterService::amprentaAdresa('Oprire.Test@Exemplu.ro ');
$urlA2 = Servicii::urlOprire('cotizatie_expira', 'oprire.test@exemplu.ro');
$partiA2 = explode('/', (string) parse_url($urlA2, PHP_URL_PATH));
$tokenA2 = (string) end($partiA2);
$verifica('linkul de oprire: fără adresă, cu amprenta și semnătura; verificarea îl acceptă', str_contains($urlA2, '/automatizari/oprire/cotizatie_expira/' . $amprentaA2 . '/')
    && !str_contains($urlA2, '@') && Servicii::verificaOprire('cotizatie_expira', $amprentaA2, $tokenA2), $urlA2);
$verifica('linkul de oprire stricat: alt declanșator, altă amprentă, semnătură schimbată, declanșator necunoscut sau de marketing → refuzat',
    !Servicii::verificaOprire('cotizatie_expirata', $amprentaA2, $tokenA2) && !Servicii::verificaOprire('cotizatie_expira', str_repeat('a', 64), $tokenA2)
    && !Servicii::verificaOprire('cotizatie_expira', $amprentaA2, $tokenA2 . 'x') && !Servicii::verificaOprire('nu_exista', $amprentaA2, $tokenA2)
    && !Servicii::verificaOprire('abonat_confirmat', $amprentaA2, NewsletterService::semneaza('automatizare|o|abonat_confirmat|' . $amprentaA2))
    && !Servicii::verificaOprire('cotizatie_expira', strtoupper($amprentaA2), $tokenA2));
// Pista J: declanșatorii comenzilor au emailuri de serviciu după cumpărare, deci și linkul lor de oprire.
$verifica('linkul de oprire al emailurilor după cumpărare (pista J): acceptat la „Comanda e livrată”, cu semnătura lui',
    Servicii::verificaOprire('comanda_finalizata', $amprentaA2, NewsletterService::semneaza('automatizare|o|comanda_finalizata|' . $amprentaA2))
    && !Servicii::verificaOprire('comanda_finalizata', $amprentaA2, $tokenA2));
$valoriA2 = Trimitere::valoriCoduri(['prenume' => 'Ana <b>', 'cod_membru' => 'M-1'], 'a@exemplu.ro', $setari);
$verifica('codurile: necunoscutele ies goale, cele fără valoare goale, valorile scăpate în HTML',
    Trimitere::faraCoduriRamase(Trimitere::inlocuiesteCodurile('Salut {{prenume}} {{nu_exista}} {{data_expirarii}}|{{ X }}', $valoriA2, true))
        === 'Salut Ana &lt;b&gt;  |{{ X }}' && Trimitere::faraCoduriRamase('{{cod_membru}}') === '');
Ceas::fixeaza('2026-12-01 10:00:00');
$db->prepare("INSERT INTO users (first_name, last_name, email, password_hash, account_status, account_active_until, member_code, created_at)
    VALUES ('Ana', 'Popescu', 'coduri.membru@exemplu.ro', 'x', 'approved', '2026-12-15 09:00:00', 'M-0042', NOW())")->execute();
$idCoduri = (int) $db->lastInsertId();
$valoriMembru = Servicii::valoriCoduri($db, ['declansator' => 'cotizatie_expira'], ['email' => 'coduri.membru@exemplu.ro', 'utilizator_id' => $idCoduri, 'context' => []]);
$verifica('codurile membrilor la trimitere: data expirării (d.m.Y), zilele rămase (rotunjite în sus), codul, numele, linkul cotizației',
    ($valoriMembru['data_expirarii'] ?? '') === '15.12.2026' && ($valoriMembru['zile_ramase'] ?? '') === '14' && ($valoriMembru['cod_membru'] ?? '') === 'M-0042'
    && ($valoriMembru['nume'] ?? '') === 'Popescu' && str_ends_with((string) ($valoriMembru['link_cotizatie'] ?? ''), '/contul-meu?section=activare'),
    json_encode($valoriMembru));
Ceas::fixeaza(null);
$verifica('donațiile, regulile: linkul facturii doar https pe stripe.com, suma ca „50,00 lei” / „1.234,56 EUR”, setările curățate',
    Servicii::urlFacturaStripe('https://invoice.stripe.com/i/acct_x/test') === 'https://invoice.stripe.com/i/acct_x/test'
    && Servicii::urlFacturaStripe('http://invoice.stripe.com/i/x') === '' && Servicii::urlFacturaStripe('https://stripe.com.exemplu.ro/x') === ''
    && Servicii::urlFacturaStripe('https://faux-stripe.com/x') === '' && Servicii::urlFacturaStripe('https://u:p@invoice.stripe.com/x') === ''
    && Servicii::textSuma(5000, 'ron') === '50,00 lei' && Servicii::textSuma(123456, 'eur') === '1.234,56 EUR'
    && Catalog::setariDeclansator('donatie_noua', ['frecventa' => 'x', 'suma_minima' => 999999, 'destinatii' => ['A', 'A', '', ['B']], 'doar_prima' => '1'])
        === ['frecventa' => 'oricare', 'lunile_urmatoare' => false, 'suma_minima' => 100000, 'destinatii' => ['A'], 'doar_prima' => true]
    && Catalog::setariDeclansator('donator_inactiv', ['zile' => 5]) === ['zile' => 30]
    && Catalog::setariDeclansator('donatie_oprita', ['de_cine' => 'altcineva']) === ['de_cine' => 'oricine']);
$verifica('donațiile, codurile din builder: suma și destinația la donații, linkul plății lunii doar la „Plata lunară a eșuat”, codul de reducere doar la donatorul inactiv (marketing)',
    in_array('{{link_plata_lunii}}', Catalog::coduriPentru('donatie_esuata'), true) && !in_array('{{link_plata_lunii}}', Catalog::coduriPentru('donatie_noua'), true)
    && in_array('{{suma_donatiei}}', Catalog::coduriPentru('donatie_oprita'), true) && !in_array('{{cod_reducere}}', Catalog::coduriPentru('donatie_noua'), true)
    && in_array('{{cod_reducere}}', Catalog::coduriPentru('donator_inactiv'), true) && !in_array('{{numar_comanda}}', Catalog::coduriPentru('donator_inactiv'), true)
    && !isset(Catalog::pasiDisponibili('donatie_esuata')['cod_reducere']) && Catalog::eServiciu('donatie_oprita') && !Catalog::eServiciu('donator_inactiv'));

// ── Pregătirea: categoriile de membru, Stripe-ul fals și un server al testului care vorbește cu el ─────────────────
$acumS = static fn (string $cu = ''): string => date('Y-m-d H:i:s', $cu === '' ? time() : (int) strtotime($cu));
$db->prepare("INSERT INTO professions (name, slug, activation_price, activation_months, is_active, sort_order) VALUES ('Membru titular test', 'membru-titular-test', 120, 12, 1, 90)")->execute();
$catA = (int) $db->lastInsertId();
$db->prepare("INSERT INTO professions (name, slug, activation_price, activation_months, is_active, sort_order) VALUES ('Membru asociat test', 'membru-asociat-test', 60, 12, 1, 91)")->execute();
$catB = (int) $db->lastInsertId();
/** Un membru inventat: contul și cererea (ultima). @return array{0: int, 1: int} */
$membru = static function (string $email, string $prenume, int $categorie, ?string $pana = null, string $cerere = 'approved') use ($db): array {
    $db->prepare("INSERT INTO users (first_name, last_name, email, password_hash, account_status, account_active_until, profession_id, member_code, created_at)
        VALUES (:f, 'Exemplu', :e, 'x', :s, :p, :c, :m, NOW())")
        ->execute(['f' => $prenume, 'e' => $email, 's' => $cerere === 'approved' ? 'approved' : 'pending', 'p' => $pana, 'c' => $categorie,
            'm' => 'M-' . substr(md5($email), 0, 4)]);
    $uid = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO account_verifications (user_id, profession_id, profession_name, status, gdpr_accepted, confirmed_at)
        VALUES (:u, :c, 'Categorie test', :s, 1, NOW())")->execute(['u' => $uid, 'c' => $categorie, 's' => $cerere]);
    return [$uid, (int) $db->lastInsertId()];
};
$activare = static function (int $uid, string $stare = 'pending', ?string $sesiune = null) use ($db, $catA): int {
    $db->prepare("INSERT INTO account_activations (user_id, profession_id, profession_name, amount, currency, status, months, stripe_session_id)
        VALUES (:u, :c, 'Membru titular test', 120, 'ron', :s, 12, :sid)")->execute(['u' => $uid, 'c' => $catA, 's' => $stare, 'sid' => $sesiune]);
    return (int) $db->lastInsertId();
};
$secretWebhook = 'whsec_test_automatizari_' . bin2hex(random_bytes(4));
Settings::save($db, ['stripe_webhook_secret' => $secretWebhook, 'stripe_secret_key' => 'sk_test_automatizari_inventata']);
$portStripe = $port + 6;
$portServerS = $port + 5;
$dosarStripe = $dosarDev . '/stripe-fals-automatizari-' . getmypid();
@mkdir($dosarStripe, 0775, true);
file_put_contents($dosarStripe . '/raspunsuri.json', '{}');
$procese = [];
$pornesteServer = static function (array $comanda, array $mediu, int $portServer) use (&$procese, $radacina): bool {
    $p = proc_open($comanda, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tevi, $radacina, $mediu);
    if (!is_resource($p)) {
        return false;
    }
    $procese[] = $p;
    for ($i = 0; $i < 100; $i++) {
        $c = curl_init('http://127.0.0.1:' . $portServer . '/robots.txt');
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*']);
        curl_exec($c);
        $cod = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_close($c);
        if ($cod > 0) {
            return true;
        }
        usleep(100000);
    }
    return false;
};
$opresteServerele = static function () use (&$procese, $dosarStripe): void {
    foreach ($procese as $p) {
        if (is_resource($p)) {
            $stare = proc_get_status($p);
            if (!empty($stare['running'])) {
                posix_kill((int) $stare['pid'], SIGTERM);
            }
            proc_close($p);
        }
    }
    $procese = [];
    foreach (glob($dosarStripe . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($dosarStripe);
};
register_shutdown_function($opresteServerele);
$mediuS = array_merge(getenv(), ['STRIPE_API_BASE' => 'http://127.0.0.1:' . $portStripe, 'STRIPE_FALS_DOSAR' => $dosarStripe, 'PHP_CLI_SERVER_WORKERS' => '2']);
$ini = ['-d', 'pdo_mysql.default_socket=' . (string) ini_get('pdo_mysql.default_socket'), '-d', 'sendmail_path=' . (string) ini_get('sendmail_path'),
    '-d', 'error_log=' . (string) ini_get('error_log'), '-d', 'log_errors=1', '-d', 'display_errors=0', '-d', 'allow_url_fopen=0', '-d', 'memory_limit=512M'];
$serverePornite = $pornesteServer([PHP_BINARY, '-S', '127.0.0.1:' . $portStripe, $radacina . '/tools/dev/lib/stripe-fals.php'], $mediuS, $portStripe)
    && $pornesteServer(array_merge([PHP_BINARY], $ini, ['-S', '127.0.0.1:' . $portServerS, '-t', $radacina . '/public', $radacina . '/tools/dev/router.php']),
        $mediuS, $portServerS);
$verifica('pregătirea: Stripe-ul fals și serverul testului (cu adresa lui) pornesc', $serverePornite);
$bazaS = 'http://127.0.0.1:' . $portServerS;
$raspunsStripe = static function (array $raspunsuri) use ($dosarStripe): void {
    file_put_contents($dosarStripe . '/raspunsuri.json', json_encode($raspunsuri, JSON_UNESCAPED_SLASHES));
};
$nrEv = 0;
$webhook = static function (string $tip, array $obiect, ?string $idEv = null) use ($cerere, $bazaS, $secretWebhook, &$nrEv): array {
    $nrEv++;
    $corp = (string) json_encode(['id' => $idEv ?? ('evt_aut_' . getmypid() . '_' . $nrEv), 'object' => 'event', 'type' => $tip,
        'api_version' => '2025-03-31.basil', 'livemode' => false, 'data' => ['object' => $obiect]], JSON_UNESCAPED_SLASHES);
    $t = time();
    $h = curl_init($bazaS . '/webhook/stripe');
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $corp, CURLOPT_HTTPHEADER => ['Content-Type: application/json',
            'Stripe-Signature: t=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $corp, $secretWebhook)]]);
    $raspuns = (string) curl_exec($h);
    $cod = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
    curl_close($h);
    return ['cod' => $cod, 'corp' => $raspuns];
};
$sesiunePlatita = static fn (string $idSesiune, int $idActivare): array => ['id' => $idSesiune, 'object' => 'checkout.session', 'payment_status' => 'paid',
    'payment_intent' => 'pi_' . substr(md5($idSesiune), 0, 16), 'metadata' => ['type' => 'account_activation', 'activation_id' => (string) $idActivare, 'months' => '12']];
$emailFlux = static fn (string $subiect): array => ['e1' => [$subiect, "Salut {{prenume}} {{nume}}: cod {{cod_membru}}, categoria {{categoria}}, expiră {{data_expirarii}} ({{zile_ramase}} zile). {{necunoscut_aici}}"]];
$pasEmail = [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']]];
$rulareCu = static fn (int $a, string $email): ?array => ($id = (int) $unu('SELECT id FROM automatizari_rulari WHERE automatizare_id = :a AND email = :e ORDER BY id DESC LIMIT 1',
    ['a' => $a, 'e' => $email])) > 0 ? Rulari::citeste($db, $id) : null;
$csrfAdminCerere = static function (int $vid) use ($cerere, $jarAdmin, $jeton): string {
    return $jeton($cerere('GET', '/admin/accounts/verifications/' . $vid, $jarAdmin)['corp']);
};

// ── B2. Declanșatorii membrilor, din căile lor adevărate ──────────────────────────────────────────────────────────
$scrie('');
$scrie('== B2. Declanșatorii membrilor, din căile lor adevărate');
Settings::save($db, ['automatizari_scanare_servicii' => '']);
$db->exec("DELETE FROM settings WHERE `key` = 'automatizari_scanare_servicii'");
Ceas::fixeaza($acumS());
$verifica('scanarea fără niciun flux de serviciu activ: nu face nimic și nu scrie setarea', DeclansatoareServicii::scaneaza($db) === 0
    && $unu("SELECT COUNT(*) FROM settings WHERE `key` = 'automatizari_scanare_servicii'") === '0');
$aCerere = $automatizare('cerere_aprobata', [], $pasEmail, $emailFlux('Cererea ta e aprobată, {{prenume}}'));
$aCerereB = $automatizare('cerere_aprobata', ['categorii' => [$catB]], $pasEmail, $emailFlux('Doar categoria B'));
[$uCerere, $vCerere] = $membru('cerere.aprobata@exemplu.ro', 'Irina', $catA, null, 'pending');
$r = $cerere('POST', '/admin/accounts/verifications/' . $vCerere . '/decision', $jarAdmin, ['_csrf' => $csrfAdminCerere($vCerere), 'decision' => 'approved']);
$rCerere = $rulari($aCerere);
$verifica('cerere aprobată din admin (POST …/decision): o rulare, pentru contul și cererea ei; categoria B nu', $r['cod'] === 302 && count($rCerere) === 1
    && (int) $rCerere[0]['utilizator_id'] === $uCerere && (json_decode((string) $rCerere[0]['context_json'], true)['cerere_id'] ?? 0) === $vCerere
    && $rCerere[0]['abonat_id'] === null && $rulari($aCerereB) === [], $r['cod'] . ' ' . json_encode($rCerere));
[$uRespins, $vRespins] = $membru('cerere.respinsa@exemplu.ro', 'Radu', $catB, null, 'pending');
$r = $cerere('POST', '/admin/accounts/verifications/' . $vRespins . '/decision', $jarAdmin, ['_csrf' => $csrfAdminCerere($vRespins), 'decision' => 'rejected']);
$verifica('cerere respinsă: nicio rulare', $r['cod'] === 302 && count($rulari($aCerere)) === 1 && $rulari($aCerereB) === []);
[$uSeOpreste, $vSeOpreste] = $membru('membri.se.opreste@exemplu.ro', 'Dan', $catA, null, 'approved');
Plugins::folosesteStari(array_merge($stariToate, ['membri' => Plugins::SE_OPRESTE]));
Hooks::ruleaza('membri.decizie', $db, $vSeOpreste, $uSeOpreste, 'approved');
Plugins::folosesteStari(array_merge($stariToate, ['automatizari' => Plugins::OPRIT]));
Hooks::ruleaza('membri.decizie', $db, $vSeOpreste, $uSeOpreste, 'approved');
Plugins::folosesteStari($stariToate);
$verifica('cât membri se oprește sau automatizările sunt oprite: decizia nu pornește nimic', $rulareCu($aCerere, 'membri.se.opreste@exemplu.ro') === null);

// Cotizația plătită: webhook-ul, reluările lui și întoarcerea de la Stripe, în ambele ordini.
$aPlatita = $automatizare('cotizatie_platita', [], $pasEmail, $emailFlux('Mulțumim pentru cotizație'));
$aPrima = $automatizare('cotizatie_platita', ['doar_prima' => true], $pasEmail, $emailFlux('Prima cotizație'));
$aGratuita = $automatizare('cotizatie_platita', ['si_gratuita' => true], $pasEmail, $emailFlux('Și gratuită'));
[$uPlata] = $membru('cotizatie.webhook@exemplu.ro', 'Maria', $catA);
$acW = $activare($uPlata, 'pending', 'cs_test_aut_w' . getmypid());
$evW = 'evt_aut_activare_' . getmypid();
$r1 = $webhook('checkout.session.completed', $sesiunePlatita('cs_test_aut_w' . getmypid(), $acW), $evW);
$r2 = $webhook('checkout.session.completed', $sesiunePlatita('cs_test_aut_w' . getmypid(), $acW), $evW);
$r3 = $webhook('checkout.session.completed', $sesiunePlatita('cs_test_aut_w' . getmypid(), $acW));
$rPlata = $rulari($aPlatita);
$verifica('cotizația plătită prin webhook (checkout.session.completed): o rulare; același eveniment „duplicate”, altul pentru aceeași sesiune tot una',
    $r1['cod'] === 200 && $r2['cod'] === 200 && str_contains($r2['corp'], 'duplicate') && $r3['cod'] === 200 && count($rPlata) === 1
    && (json_decode((string) $rPlata[0]['context_json'], true)['activare_id'] ?? 0) === $acW
    && $unu('SELECT status FROM account_activations WHERE id = :id', ['id' => $acW]) === 'paid', $r1['cod'] . ' ' . $r2['corp'] . ' ' . json_encode($rPlata));
$verifica('aceeași cotizație intră și în „Doar prima cotizație” (e prima) și în „Și gratuită”', count($rulari($aPrima)) === 1 && count($rulari($aGratuita)) === 1);
foreach (['retur_intai' => true, 'webhook_intai' => false] as $eticheta => $returIntai) {
    [$uRet] = $membru('cotizatie.' . $eticheta . '@exemplu.ro', 'Elena', $catA);
    $sid = 'cs_test_aut_' . $eticheta . getmypid();
    $acR = $activare($uRet, 'pending', $sid);
    $raspunsStripe(['GET /v1/checkout/sessions/' . $sid => ['cod' => 200, 'corp' => $sesiunePlatita($sid, $acR)]]);
    $jarRetur = $dosarDev . '/test-aut-retur-' . $eticheta . '-' . getmypid() . '.txt';
    $retur = static fn () => $cerere('GET', $bazaS . '/contul-meu/activare/retur?session_id=' . $sid, $jarRetur);
    $rA = $returIntai ? $retur() : $webhook('checkout.session.completed', $sesiunePlatita($sid, $acR));
    $rB = $returIntai ? $webhook('checkout.session.completed', $sesiunePlatita($sid, $acR)) : $retur();
    @unlink($jarRetur);
    $verifica('cotizația plătită, ' . ($returIntai ? 'întâi întoarcerea de la Stripe, apoi webhook-ul' : 'întâi webhook-ul, apoi întoarcerea') . ': o singură rulare',
        in_array($rA['cod'], [200, 302], true) && in_array($rB['cod'], [200, 302], true)
        && (int) $unu('SELECT COUNT(*) FROM automatizari_rulari WHERE automatizare_id = :a AND email = :e', ['a' => $aPlatita, 'e' => 'cotizatie.' . $eticheta . '@exemplu.ro']) === 1
        && $unu('SELECT status FROM account_activations WHERE id = :id', ['id' => $acR]) === 'paid', $rA['cod'] . ' ' . $rB['cod']);
}
// Prelungirea fără plată, din admin (POST …/extend): doar cu „Și când prelungești contul fără plată”.
[$uPrel, $vPrel] = $membru('prelungire.admin@exemplu.ro', 'Sorin', $catA, $acumS('+5 days'));
$activare($uPrel, 'paid');
$r = $cerere('POST', '/admin/accounts/verifications/' . $vPrel . '/extend', $jarAdmin, ['_csrf' => $csrfAdminCerere($vPrel), 'months' => '3', 'motiv' => 'test']);
$verifica('„Prelungește fără plată” din admin: intră doar în fluxul cu bifa „Și gratuită”, iar „Doar prima” vede plata de dinainte', $r['cod'] === 302
    && $rulareCu($aGratuita, 'prelungire.admin@exemplu.ro') !== null && $rulareCu($aPlatita, 'prelungire.admin@exemplu.ro') === null
    && $rulareCu($aPrima, 'prelungire.admin@exemplu.ro') === null, $r['cod'] . ' ' . $r['location']);
foreach ([$aPlatita, $aPrima, $aGratuita, $aCerere, $aCerereB] as $idA) {
    Flux::schimbaStarea($db, $idA, 'oprita');
}

// Scanările: ferestrele (± un minut), cererea neaprobată, categoria, pragul de o oră.
$acumScan = $acumS();
Ceas::fixeaza($acumScan);
$t = static fn (string $cu): string => Ceas::sql(Ceas::acum()->modify($cu));
$aExpira = $automatizare('cotizatie_expira', ['zile' => 14], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'zile']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], $emailFlux('Cotizația ta expiră pe {{data_expirarii}}'));
$aExpiraB = $automatizare('cotizatie_expira', ['zile' => 14, 'categorii' => [$catB]], $pasEmail, $emailFlux('Doar B expiră'));
$aExpirata = $automatizare('cotizatie_expirata', ['zile' => 3], $pasEmail, $emailFlux('Cotizația a expirat'));
$membru('expira.inauntru@exemplu.ro', 'Ana', $catA, $t('+14 days -1 minute'));
$membru('expira.afara@exemplu.ro', 'Bogdan', $catA, $t('+14 days +1 minute'));
$membru('expira.deja@exemplu.ro', 'Cristi', $catA, $t('-1 minute'));
$membru('expira.neaprobat@exemplu.ro', 'Dana', $catA, $t('+3 days'), 'pending');
$membru('expira.categoriab@exemplu.ro', 'Eugen', $catB, $t('+2 days'));
$membru('expira.intern@local.invalid', 'Fane', $catA, $t('+2 days'));
$membru('expirata.inauntru@exemplu.ro', 'Gabi', $catA, $t('-3 days -1 minute'));
$membru('expirata.prea.devreme@exemplu.ro', 'Horia', $catA, $t('-3 days +1 minute'));
$membru('expirata.margine@exemplu.ro', 'Ilie', $catA, $t('-33 days +1 minute'));
$membru('expirata.veche@exemplu.ro', 'Jana', $catA, $t('-33 days -1 minute'));
$n = DeclansatoareServicii::scaneaza($db);
$emailuriExpira = array_column($rulari($aExpira), 'email');
sort($emailuriExpira);
$emailuriExpirata = array_column($rulari($aExpirata), 'email');
sort($emailuriExpirata);
$verifica('„Cotizația expiră curând” (14 zile): intră cel cu 14 zile − 1 minut și cel din categoria B; nu cel cu 14 zile + 1 minut, cel expirat, cel neaprobat, adresa internă',
    $emailuriExpira === ['expira.categoriab@exemplu.ro', 'expira.inauntru@exemplu.ro'], json_encode($emailuriExpira));
$verifica('„Cotizația expiră curând” doar pentru categoria B: doar membrul din B', array_column($rulari($aExpiraB), 'email') === ['expira.categoriab@exemplu.ro']);
$verifica('„Cotizația a expirat” (3 zile): intră cei expirați de 3 zile + 1 minut și de 33 de zile − 1 minut; nu cei de 3 zile − 1 minut sau de 33 de zile + 1 minut',
    $emailuriExpirata === ['expirata.inauntru@exemplu.ro', 'expirata.margine@exemplu.ro'] && $n === 5, $n . ' ' . json_encode($emailuriExpirata));
$verifica('cheia: o rulare pe dată de expirare (evenimentul are id-ul contului și data, ca în SQL)', $rulari($aExpira)[0]['cheie_unica']
    === Rulari::amprenta((string) $rulari($aExpira)[0]['email'], 'expira:' . (string) (json_decode((string) $rulari($aExpira)[0]['context_json'], true)['utilizator_id'] ?? 0)
        . ':' . (string) (json_decode((string) $rulari($aExpira)[0]['context_json'], true)['expira_la'] ?? '')));
$membru('expira.tarziu@exemplu.ro', 'Kira', $catA, $t('+5 days'));
$verifica('pragul de o oră: a doua scanare nu face nimic; cu „oricând” intră și cel nou', DeclansatoareServicii::scaneaza($db) === 0
    && DeclansatoareServicii::scaneaza($db, true) === 1 && $unu("SELECT COUNT(*) FROM settings WHERE `key` = 'automatizari_scanare_servicii'") === '1');
$verifica('o scanare din nou nu dublează nimic (aceeași dată de expirare)', DeclansatoareServicii::scaneaza($db, true) === 0);
// Ieșirea „a_platit”: prelungirea contului între timp.
$uInauntru = (int) $unu("SELECT id FROM users WHERE email = 'expira.inauntru@exemplu.ro'");
\App\Support\ProfessionAccounts::extendActivation($db, $uInauntru, 12);
Ceas::avanseaza('+1 day +1 minute');
$mesajeExpira = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$rIes = $rulareCu($aExpira, 'expira.inauntru@exemplu.ro');
$verifica('„Cotizația expiră curând”: membrul care plătește (sau e prelungit) iese („a_platit”) înaintea emailului', ($rIes['motiv_iesire'] ?? '') === 'a_platit'
    && $unu('SELECT COUNT(*) FROM automatizari_trimiteri WHERE rulare_id = :r', ['r' => (int) ($rIes['id'] ?? 0)]) === '0', json_encode($rIes));

// ── C2. Emailurile de serviciu ────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== C2. Emailurile de serviciu');
$rB = $rulareCu($aExpira, 'expira.categoriab@exemplu.ro');
$mesajB = '';
foreach ($mesajeExpira as $m) {
    if (str_contains($m, 'To: expira.categoriab@exemplu.ro')) {
        $mesajB = $m;
    }
}
$verifica('un membru care nu e abonat la newsletter primește emailul de serviciu, cu codurile completate și codul necunoscut gol',
    $mesajB !== '' && str_contains($mesajB, 'Eugen') && str_contains($mesajB, 'Membru asociat test') && !str_contains($mesajB, '{{'), mb_substr($mesajB, 0, 800));
$verifica('subsolul: „de ce primești” și linkul de oprire, nu dezabonarea; antetele List-Unsubscribe duc la oprire',
    str_contains($mesajB, 'ai un cont de membru la') && str_contains($mesajB, '/automatizari/oprire/cotizatie_expira/') && !str_contains($mesajB, '/newsletter/unsubscribe/')
    && preg_match('#List-Unsubscribe: <[^>]*/automatizari/oprire/cotizatie_expira/#', $mesajB) === 1 && str_contains($mesajB, 'List-Unsubscribe-Post: List-Unsubscribe=One-Click'));
$verifica('neabonatul nu e urmărit: fără pixel, fără linkuri rescrise; istoricul are tipul automatizare_serviciu', !str_contains($mesajB, '/automatizari/d/')
    && !str_contains($mesajB, '/automatizari/c/') && (int) $unu("SELECT COUNT(*) FROM email_send_history WHERE email_type = 'automatizare_serviciu' AND recipient = 'expira.categoriab@exemplu.ro'") >= 1
    && $unu('SELECT abonat_id FROM automatizari_trimiteri WHERE rulare_id = :r', ['r' => (int) ($rB['id'] ?? 0)]) === '');
// Abonații: urmăriți doar cu fara_urmarire = 0; un dezabonat de la newsletter primește oricum.
$aUrm = $automatizare('cotizatie_platita', ['si_gratuita' => true], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']],
    ['cheie' => 'p2', 'tip' => 'eticheta_adauga', 'setari' => ['eticheta_id' => $etichetaVip]], ['cheie' => 'p3', 'tip' => 'lista_adauga', 'setari' => ['lista_id' => $listaB]]],
    ['e1' => ['Cotizația ta', 'Link: https://www.exemplu.ro/membri']]);
$abonat('serviciu.urmarit@exemplu.ro');
$abonat('serviciu.fara.urmarire@exemplu.ro', 'active', [], 1);
$abonat('serviciu.dezabonat@exemplu.ro', 'unsubscribed');
$abonatiInainte = $unu('SELECT COUNT(*) FROM newsletter_subscribers');
$intrateUrm = [];
foreach (['serviciu.urmarit@exemplu.ro', 'serviciu.fara.urmarire@exemplu.ro', 'serviciu.dezabonat@exemplu.ro', 'serviciu.neabonat@exemplu.ro'] as $e) {
    [$u] = $membru($e, 'Lia', $catA, $t('+300 days'));
    $intrateUrm[$e] = Rulari::intra($db, Flux::citeste($db, $aUrm), $e, ['prenume' => 'Lia', 'utilizator_id' => $u], 'cotizatie:' . $activare($u, 'granted'), $u);
}
$mesajeUrm = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$dupa = static function (string $email) use ($mesajeUrm): string {
    foreach ($mesajeUrm as $m) {
        if (str_contains($m, 'To: ' . $email)) {
            return $m;
        }
    }
    return '';
};
$verifica('abonatul activ e urmărit (pixel, linkuri rescrise; linkul de oprire rămâne direct); cel cu fara_urmarire nu',
    str_contains($dupa('serviciu.urmarit@exemplu.ro'), '/automatizari/d/') && str_contains($dupa('serviciu.urmarit@exemplu.ro'), '/automatizari/c/')
    && preg_match('#href="[^"]*/automatizari/oprire/#', $dupa('serviciu.urmarit@exemplu.ro')) === 1
    && $dupa('serviciu.fara.urmarire@exemplu.ro') !== '' && !str_contains($dupa('serviciu.fara.urmarire@exemplu.ro'), '/automatizari/d/'));
$verifica('cine s-a dezabonat de la newsletter primește totuși emailul de serviciu; neabonatul la fel', $dupa('serviciu.dezabonat@exemplu.ro') !== ''
    && $dupa('serviciu.neabonat@exemplu.ro') !== '' && !in_array(null, $intrateUrm, true), json_encode($intrateUrm));
$verifica('pașii cu etichete și liste nu abonează pe nimeni (abonații la fel de mulți; neabonatul fără etichetă)', $unu('SELECT COUNT(*) FROM newsletter_subscribers') === $abonatiInainte
    && $unu("SELECT COUNT(*) FROM newsletter_subscribers WHERE email IN ('serviciu.neabonat@exemplu.ro', 'serviciu.dezabonat@exemplu.ro') AND status = 'active'") === '0');
$verifica('o adresă internă (@local.invalid) nu intră niciodată', Rulari::intra($db, Flux::citeste($db, $aUrm), 'cineva@local.invalid', [], 'cotizatie:999999') === null);
Flux::schimbaStarea($db, $aUrm, 'oprita');
$aCuCod = Flux::creeaza($db, 'Serviciu cu cod', 'cotizatie_platita', [], [['cheie' => 'p1', 'tip' => 'cod_reducere', 'setari' => ['tip' => 'percent', 'valoare' => 10]]]);
$verifica('un flux de serviciu cu „Cod unic de reducere” nu poate porni', in_array('Un flux de serviciu (trimis și celor care nu sunt abonați) nu poate trimite coduri de reducere.',
    Flux::schimbaStarea($db, $aCuCod, 'activa'), true));
$emailExpira = (int) $unu('SELECT id FROM automatizari_emailuri WHERE automatizare_id = :a', ['a' => $aExpira]);
$prev = $cerere('GET', '/admin/automatizari/' . $aExpira . '/previzualizare?email=' . $emailExpira, $jarAdmin);
$verifica('previzualizarea: subsolul de serviciu în varianta de test, cu exemplele („Ana”, „M-0042”, „Membru titular”)', $prev['cod'] === 200
    && str_contains($prev['corp'], 'Email de test – linkul de oprire este inactiv.') && str_contains($prev['corp'], 'M-0042')
    && str_contains($prev['corp'], 'Membru titular') && !str_contains($prev['corp'], 'Dezabonează-mă'), mb_substr($prev['corp'], -900));

// ── D2. Linkul „Nu mai vreau aceste emailuri” ─────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== D2. Linkul de oprire');
$emailOprire = 'oprire.activa@exemplu.ro';
$membru($emailOprire, 'Mihai', $catA, $t('-4 days'));
$membru('oprire.inlucru@exemplu.ro', 'Nicu', $catA, $t('-4 days'));
foreach ([$aExpira, $aExpiraB, $aExpirata] as $idA) {
    Flux::schimbaStarea($db, $idA, 'oprita');
}
$aExpirata2 = $automatizare('cotizatie_expirata', ['zile' => 3], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 2, 'unitate' => 'zile']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], $emailFlux('A doua'));
DeclansatoareServicii::scaneaza($db, true);
$rActiva = $rulareCu($aExpirata2, $emailOprire);
$rInLucru = $rulareCu($aExpirata2, 'oprire.inlucru@exemplu.ro');
$db->prepare("UPDATE automatizari_rulari SET stare = 'in_lucru', revendicata_de = 'x', revendicata_la = :t WHERE id = :id")
    ->execute(['t' => Ceas::sql(), 'id' => (int) ($rInLucru['id'] ?? 0)]);
$urlOprire = Servicii::urlOprire('cotizatie_expirata', $emailOprire);
$caleOprire = (string) parse_url($urlOprire, PHP_URL_PATH);
$g = $cerere('GET', $caleOprire);
$verifica('GET pe link: 200, pagina cu butonul „Nu mai trimite”, noindex, fără cookie, fără cache; nu oprește nimic', $g['cod'] === 200
    && str_contains($g['corp'], 'Nu mai vrei aceste emailuri?') && str_contains($g['corp'], 'Nu mai trimite') && str_contains($g['corp'], '„Cotizația a expirat”')
    && ($g['antete']['x-robots-tag'] ?? '') === 'noindex' && !isset($g['antete']['set-cookie']) && str_contains((string) ($g['antete']['cache-control'] ?? ''), 'no-store')
    && $unu('SELECT COUNT(*) FROM automatizari_opriri') === '0', $g['cod'] . ' ' . json_encode($g['antete']));
$g2 = $cerere('GET', $caleOprire);
$verifica('pagina linkului nu ajunge în cache-ul de pagini (a doua cerere tot din controller, fără X-Cache)', $g2['cod'] === 200
    && !isset($g2['antete']['x-cache']) && !str_contains(strtolower(json_encode($g2['antete']) ?: ''), 'hit'), json_encode($g2['antete']));
$stricat = substr($caleOprire, 0, -2) . 'xx';
$necunoscut = $cerere('GET', '/automatizari/necunoscut-' . getmypid());
$gStricat = $cerere('GET', $stricat);
$pStricat = $cerere('POST', $stricat, null, ['List-Unsubscribe' => 'One-Click']);
$verifica('link stricat: GET = pagina 404 a site-ului (ca o adresă necunoscută), POST = 404 scurt; nimic oprit', $gStricat['cod'] === 404
    && $necunoscut['cod'] === 404 && $pStricat['cod'] === 404 && trim($pStricat['corp']) === 'Pagina nu a fost găsită.'
    && $unu('SELECT COUNT(*) FROM automatizari_opriri') === '0', $gStricat['cod'] . ' ' . $pStricat['cod'] . ' ' . $pStricat['corp']);
$p = $cerere('POST', $caleOprire, null, ['List-Unsubscribe' => 'One-Click']);
$verifica('POST „cu un clic” (List-Unsubscribe=One-Click): text „Gata”, oprirea notată (unu_clic), rularea care aștepta iese (oprit_de_destinatar)',
    $p['cod'] === 200 && trim($p['corp']) === 'Gata' && str_starts_with((string) ($p['antete']['content-type'] ?? ''), 'text/plain')
    && $unu('SELECT sursa FROM automatizari_opriri WHERE email_hash = :h AND declansator = :d', ['h' => NewsletterService::amprentaAdresa($emailOprire), 'd' => 'cotizatie_expirata']) === 'unu_clic'
    && Rulari::citeste($db, (int) ($rActiva['id'] ?? 0))['motiv_iesire'] === 'oprit_de_destinatar', $p['cod'] . ' ' . $p['corp']);
$verifica('aceeași adresă nu mai intră în fluxurile acestui declanșator; în altele da', Servicii::verificaAdresa($db, 'cotizatie_expirata', $emailOprire, null) === 'oprit_de_destinatar'
    && Servicii::verificaAdresa($db, 'cotizatie_expira', $emailOprire, null) === null);
$caleInLucru = (string) parse_url(Servicii::urlOprire('cotizatie_expirata', 'oprire.inlucru@exemplu.ro'), PHP_URL_PATH);
$pb = $cerere('POST', $caleInLucru, null, ['confirmare' => '1']);
$db->prepare("UPDATE automatizari_rulari SET stare = 'activa', revendicata_de = NULL, pas_curent = 'p2', urmatoarea_la = :t WHERE id = :id")
    ->execute(['t' => Ceas::sql(), 'id' => (int) ($rInLucru['id'] ?? 0)]);
$tura();
$verifica('butonul paginii (POST fără One-Click): pagina „Gata”, oprirea „link”; rularea aflată în lucru iese la pasul ei de email, fără email',
    $pb['cod'] === 200 && str_contains($pb['corp'], 'Gata') && $unu('SELECT sursa FROM automatizari_opriri WHERE email_hash = :h', ['h' => NewsletterService::amprentaAdresa('oprire.inlucru@exemplu.ro')]) === 'link'
    && Rulari::citeste($db, (int) ($rInLucru['id'] ?? 0))['motiv_iesire'] === 'oprit_de_destinatar'
    && $unu('SELECT COUNT(*) FROM automatizari_trimiteri WHERE rulare_id = :r', ['r' => (int) ($rInLucru['id'] ?? 0)]) === '0', $pb['cod'] . ' ' . json_encode(Rulari::citeste($db, (int) ($rInLucru['id'] ?? 0))));
Flux::schimbaStarea($db, $aExpirata2, 'oprita');
$licenta('toate', 'automatizari=se_opreste');
$gSeOpreste = $cerere('GET', $caleOprire);
$licenta('toate', 'automatizari=oprit');
$gOprit = $cerere('GET', $caleOprire);
$pOprit = $cerere('POST', (string) parse_url(Servicii::urlOprire('cotizatie_expira', 'oprit.plugin@exemplu.ro'), PHP_URL_PATH), null, ['List-Unsubscribe' => 'One-Click']);
$gOpritStricat = $cerere('GET', $stricat);
$licenta('toate');
$verifica('cu automatizările „se oprește” sau oprite, linkul din emailurile trimise merge (GET și POST); unul stricat dă tot 404', $gSeOpreste['cod'] === 200
    && $gOprit['cod'] === 200 && $pOprit['cod'] === 200 && trim($pOprit['corp']) === 'Gata' && $gOpritStricat['cod'] === 404,
    $gSeOpreste['cod'] . ' ' . $gOprit['cod'] . ' ' . $pOprit['cod'] . ' ' . $gOpritStricat['cod']);

// ── D3. Publicul: contul șters sau schimbat ───────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== D3. Contul șters sau schimbat în timpul fluxului');
$aCont = $automatizare('cotizatie_platita', ['si_gratuita' => true], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'ore']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], $emailFlux('Contul tău'));
[$uSters] = $membru('cont.sters@exemplu.ro', 'Oana', $catA, $t('+100 days'));
[$uSchimbat] = $membru('cont.schimbat@exemplu.ro', 'Paul', $catA, $t('+100 days'));
foreach ([$uSters => 'cont.sters@exemplu.ro', $uSchimbat => 'cont.schimbat@exemplu.ro'] as $u => $e) {
    Rulari::intra($db, Flux::citeste($db, $aCont), $e, ['utilizator_id' => $u], 'cotizatie:' . $activare($u, 'granted'), $u);
}
$db->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $uSters]);
$db->prepare("UPDATE users SET email = 'cont.altul@exemplu.ro' WHERE id = :id")->execute(['id' => $uSchimbat]);
Ceas::avanseaza('+2 hours');
$tura();
$verifica('contul șters iese („cont_sters”), cel cu altă adresă iese („cont_schimbat”), fără email', ($rulareCu($aCont, 'cont.sters@exemplu.ro')['motiv_iesire'] ?? '') === 'cont_sters'
    && ($rulareCu($aCont, 'cont.schimbat@exemplu.ro')['motiv_iesire'] ?? '') === 'cont_schimbat' && $trimise($aCont) === 0);
Flux::schimbaStarea($db, $aCont, 'oprita');

// ── E2. Bugetul și căderea ────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== E2. Bugetul comun și căderea, la emailurile de serviciu');
$aBuget = $automatizare('cotizatie_platita', ['si_gratuita' => true], $pasEmail, $emailFlux('Buget'));
[$uBuget] = $membru('serviciu.buget@exemplu.ro', 'Rita', $catA, $t('+100 days'));
Rulari::intra($db, Flux::citeste($db, $aBuget), 'serviciu.buget@exemplu.ro', ['utilizator_id' => $uBuget], 'cotizatie:' . $activare($uBuget, 'granted'), $uBuget);
$tura(new BugetTrimitere(0, null));
$rBuget = $rulareCu($aBuget, 'serviciu.buget@exemplu.ro');
$verifica('bugetul terminat: emailul de serviciu nu pleacă, rularea rămâne scadentă la pasul ei', ($rBuget['stare'] ?? '') === 'activa' && ($rBuget['pas_curent'] ?? '') === 'p1'
    && $trimise($aBuget) === 0);
$cazut = false;
try {
    $tura(null, ['cad_dupa_rezervare' => true]);
} catch (CadereSimulata) {
    $cazut = true;
}
Ceas::avanseaza('+20 minutes');
$mesajeCadere = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$verifica('căderea după rezervare: la reluare emailul nu se retrimite („unknown”), fluxul merge mai departe', $cazut && $mesajeCadere === []
    && $unu('SELECT stare FROM automatizari_trimiteri WHERE rulare_id = :r', ['r' => (int) ($rBuget['id'] ?? 0)]) === 'unknown'
    && ($rulareCu($aBuget, 'serviciu.buget@exemplu.ro')['stare'] ?? '') === 'terminata');
Flux::schimbaStarea($db, $aBuget, 'oprita');

// ── F2. Stările pluginului sursă ──────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== F2. Pluginul membri se oprește / oprit');
$aStari2 = $automatizare('cotizatie_platita', ['si_gratuita' => true], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'ore']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], $emailFlux('Stări membri'));
[$uSt1] = $membru('stari.membri1@exemplu.ro', 'Sara', $catA, $t('+100 days'));
[$uSt2] = $membru('stari.membri2@exemplu.ro', 'Toma', $catA, $t('+100 days'));
Hooks::ruleaza('membri.cotizatie', $db, $activare($uSt1, 'granted'), $uSt1, 'gratuita');
Plugins::folosesteStari(array_merge($stariToate, ['membri' => Plugins::SE_OPRESTE]));
Hooks::ruleaza('membri.cotizatie', $db, $activare($uSt2, 'granted'), $uSt2, 'gratuita');
Ceas::avanseaza('+2 hours');
$tura();
$verifica('membri „se oprește”: nimeni nu mai intră, dar fluxul în curs merge (emailul pleacă)', $rulareCu($aStari2, 'stari.membri2@exemplu.ro') === null
    && $trimise($aStari2) === 1);
Plugins::folosesteStari($stariToate);
Hooks::ruleaza('membri.cotizatie', $db, $activare($uSt2, 'granted'), $uSt2, 'gratuita');
Plugins::folosesteStari(array_merge($stariToate, ['membri' => Plugins::OPRIT]));
Ceas::avanseaza('+2 hours');
$tura();
$rOprit = $rulareCu($aStari2, 'stari.membri2@exemplu.ro');
$condOprit = Conditii::adevarata($db, ['email' => 'stari.membri1@exemplu.ro', 'utilizator_id' => $uSt1, 'id' => 0, 'context' => []], ['conditie' => 'membru_activ']);
$probleme = Flux::problemePornire($db, Flux::citeste($db, $aStari2), Flux::pasi($db, $aStari2));
Plugins::folosesteStari($stariToate);
$condPornit = Conditii::adevarata($db, ['email' => 'stari.membri1@exemplu.ro', 'utilizator_id' => $uSt1, 'id' => 0, 'context' => []], ['conditie' => 'membru_activ']);
$verifica('membri oprit: rularea iese („plugin_oprit”) fără email; condiția membrilor e „Nu”; fluxul nu poate porni', ($rOprit['motiv_iesire'] ?? '') === 'plugin_oprit'
    && $trimise($aStari2) === 1 && !$condOprit && $condPornit && in_array('Declanșatorul nu se poate folosi pe acest site.', $probleme, true), json_encode($rOprit));
$verifica('condiția „Categoria de membru este…”: da pentru categoria lui, nu pentru alta, nu fără categorii alese',
    Conditii::adevarata($db, ['email' => 'stari.membri1@exemplu.ro', 'utilizator_id' => $uSt1, 'id' => 0], ['conditie' => 'categorie_membru', 'categorii' => [$catA]])
    && !Conditii::adevarata($db, ['email' => 'stari.membri1@exemplu.ro', 'utilizator_id' => $uSt1, 'id' => 0], ['conditie' => 'categorie_membru', 'categorii' => [$catB]])
    && !Conditii::adevarata($db, ['email' => 'stari.membri1@exemplu.ro', 'utilizator_id' => $uSt1, 'id' => 0], ['conditie' => 'categorie_membru', 'categorii' => []]));
Flux::schimbaStarea($db, $aStari2, 'oprita');

// ── B3. Declanșatorii donațiilor, din webhook-urile Stripe ───────────────────────────────────────────────────────
$scrie('');
$scrie('== B3. Declanșatorii donațiilor, din webhook-urile Stripe (și reluările lor)');
Ceas::fixeaza($acumS());
$nrDon = 0;
/** O donație inventată (rândul din `donations`, ca după sertar). */
$donatieRand = static function (string $email, string $nume, int $lei, string $frecventa = 'once', string $stare = 'pending', ?string $abonament = null,
    ?int $cont = null, string $destinatie = 'Cercetare', ?string $platitLa = null, ?string $factura = null) use ($db, &$nrDon): int {
    $nrDon++;
    $db->prepare('INSERT INTO donations (reference, user_id, donor_name, donor_email, amount_cents, currency, frequency, designation, consent, status,
            stripe_payment_intent_id, stripe_subscription_id, stripe_invoice_id, paid_at)
        VALUES (:r, :u, :n, :e, :s, \'ron\', :f, :d, 1, :st, :pi, :sub, :inv, :p)')->execute([
        'r' => 'DON-T' . getmypid() . '-' . $nrDon, 'u' => $cont, 'n' => $nume, 'e' => $email, 's' => $lei * 100, 'f' => $frecventa, 'd' => $destinatie,
        'st' => $stare, 'pi' => 'pi_aut_' . getmypid() . '_' . $nrDon, 'sub' => $abonament, 'inv' => $factura, 'p' => $platitLa]);
    return (int) $db->lastInsertId();
};
$plataDonatie = static fn (int $id): array => ['id' => 'pi_aut_' . getmypid() . '_x' . $id, 'object' => 'payment_intent',
    'metadata' => ['type' => 'donation', 'donation_id' => (string) $id]];
$factura = static fn (string $id, string $abonament, array $extra = []): array => array_merge(['id' => $id, 'object' => 'invoice',
    'subscription' => $abonament, 'amount_paid' => 5000, 'amount_due' => 5000, 'total' => 5000], $extra);
$emailDon = static fn (string $subiect): array => ['e1' => [$subiect,
    'Salut {{prenume}} {{nume}}: donația de {{suma_donatiei}} pentru {{destinatia}}. Plătește: {{link_plata_lunii}} Cont: {{link_donatii_cont}} Site: {{link_doneaza}}']];

// Donație nouă: o singură dată pe plată, cu filtrele.
$aDon = $automatizare('donatie_noua', [], $pasEmail, $emailDon('Mulțumim, {{prenume}}'));
$aDonLunar = $automatizare('donatie_noua', ['frecventa' => 'lunara', 'lunile_urmatoare' => true], $pasEmail, $emailDon('Lunară'));
$aDonUnica = $automatizare('donatie_noua', ['frecventa' => 'unica', 'suma_minima' => 100], $pasEmail, $emailDon('Unică de cel puțin 100'));
$aDonDest = $automatizare('donatie_noua', ['destinatii' => ['Educația pacienților']], $pasEmail, $emailDon('Destinație'));
$aDonPrima = $automatizare('donatie_noua', ['doar_prima' => true], $pasEmail, $emailDon('Prima donație'));
$dUnica = $donatieRand('donator.unic@exemplu.ro', 'Paula Donescu', 150, 'once', 'pending', null, null, 'Educația pacienților');
$evDon = 'evt_aut_donatie_' . getmypid();
$r1 = $webhook('payment_intent.succeeded', $plataDonatie($dUnica), $evDon);
$r2 = $webhook('payment_intent.succeeded', $plataDonatie($dUnica), $evDon);
$r3 = $webhook('payment_intent.succeeded', $plataDonatie($dUnica));
$rDon = $rulari($aDon);
$verifica('donație plătită (payment_intent.succeeded): o rulare, fără abonat, cu prenumele din numele donatorului; reluarea „duplicate”, alt eveniment pentru aceeași plată nimic',
    $r1['cod'] === 200 && str_contains($r2['corp'], 'duplicate') && $r3['cod'] === 200 && count($rDon) === 1 && $rDon[0]['abonat_id'] === null
    && (json_decode((string) $rDon[0]['context_json'], true)['prenume'] ?? '') === 'Paula'
    && $rDon[0]['cheie_unica'] === Rulari::amprenta('donator.unic@exemplu.ro', 'donatie:' . $dUnica), json_encode([$r1, $r2['corp'], $rDon]));
$verifica('filtrele: „doar cele făcute o dată” de cel puțin 100 lei da, „doar lunare” nu, destinația aleasă da, „doar prima donație” da',
    count($rulari($aDonUnica)) === 1 && $rulari($aDonLunar) === [] && count($rulari($aDonDest)) === 1 && count($rulari($aDonPrima)) === 1);
$dMica = $donatieRand('donator.unic@exemplu.ro', 'Paula Donescu', 50);
$webhook('payment_intent.succeeded', $plataDonatie($dMica));
$verifica('a doua donație (50 lei, altă destinație): în „orice donație” intră din nou (reintrarea e mereu pornită); nu sub suma minimă, nu altă destinație, nu „doar prima”',
    count($rulari($aDon)) === 2 && count($rulari($aDonUnica)) === 1 && count($rulari($aDonDest)) === 1 && count($rulari($aDonPrima)) === 1);
$dEsuata = $donatieRand('donator.esuat@exemplu.ro', 'Ion', 80);
$rF = $webhook('payment_intent.payment_failed', $plataDonatie($dEsuata));
$verifica('o plată eșuată (payment_intent.payment_failed): nicio rulare', $rF['cod'] === 200 && $rulareCu($aDon, 'donator.esuat@exemplu.ro') === null);

// Donația lunară: prima lună, lunile următoare (invoice.paid / invoice.payment_succeeded pentru aceeași factură).
$sub = 'sub_aut_' . getmypid();
$dLunar = $donatieRand('donator.lunar@exemplu.ro', 'Luca Lunar', 50, 'monthly', 'pending', $sub);
$rL1 = $webhook('invoice.paid', $factura('in_aut_' . getmypid() . '_1', $sub));
$verifica('prima lună (invoice.paid pe rândul donației): intră în „orice donație” și în „doar lunare”', $rL1['cod'] === 200
    && $rulareCu($aDon, 'donator.lunar@exemplu.ro') !== null && $rulareCu($aDonLunar, 'donator.lunar@exemplu.ro') !== null
    && $unu('SELECT status FROM donations WHERE id = :id', ['id' => $dLunar]) === 'paid', json_encode($rL1));
$rL2 = $webhook('invoice.paid', $factura('in_aut_' . getmypid() . '_2', $sub));
$rL2b = $webhook('invoice.payment_succeeded', $factura('in_aut_' . getmypid() . '_2', $sub));
$luna2 = (int) $unu('SELECT id FROM donations WHERE stripe_invoice_id = :i', ['i' => 'in_aut_' . getmypid() . '_2']);
$verifica('luna a doua (invoice.paid, apoi invoice.payment_succeeded pentru aceeași factură): un rând nou; „Și la fiecare lună” intră o dată, „orice donație” (fără bifă) nu',
    $rL2['cod'] === 200 && $rL2b['cod'] === 200 && $luna2 > 0
    && (int) $unu('SELECT COUNT(*) FROM automatizari_rulari WHERE automatizare_id = :a AND email = :e', ['a' => $aDonLunar, 'e' => 'donator.lunar@exemplu.ro']) === 2
    && (int) $unu('SELECT COUNT(*) FROM automatizari_rulari WHERE automatizare_id = :a AND email = :e', ['a' => $aDon, 'e' => 'donator.lunar@exemplu.ro']) === 1);

// Plata lunară eșuată: doar de la a doua lună, o dată pe factură, cu linkul Stripe; iese când luna se încasează.
$aEsuata = $automatizare('donatie_esuata', [], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'zile']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], $emailDon('Plata donației tale lunare nu a trecut'));
$aEsuataImediat = $automatizare('donatie_esuata', [], $pasEmail, $emailDon('Plata nu a trecut (imediat)'));
$inv3 = 'in_aut_' . getmypid() . '_3';
$rE1 = $webhook('invoice.payment_failed', $factura($inv3, $sub, ['hosted_invoice_url' => 'https://invoice.stripe.com/i/aut_' . getmypid()]));
$rE2 = $webhook('invoice.payment_failed', $factura($inv3, $sub, ['hosted_invoice_url' => 'https://invoice.stripe.com/i/aut_' . getmypid()]));
$rEs = $rulari($aEsuata);
$ctxEs = json_decode((string) ($rEs[0]['context_json'] ?? '{}'), true);
$verifica('luna a treia neplătită (invoice.payment_failed, apoi reîncercarea lui Stripe pentru aceeași factură): o rulare, cu linkul facturii Stripe păstrat',
    $rE1['cod'] === 200 && $rE2['cod'] === 200 && count($rEs) === 1 && ($ctxEs['url_factura'] ?? '') === 'https://invoice.stripe.com/i/aut_' . getmypid()
    && ($ctxEs['abonament'] ?? '') === $sub, json_encode([$rE1, $rEs]));
$sub0 = 'sub_aut_prima_' . getmypid();
$donatieRand('donator.prima.esuata@exemplu.ro', 'Mara', 40, 'monthly', 'pending', $sub0);
$webhook('invoice.payment_failed', $factura('in_aut_prima_' . getmypid(), $sub0, ['hosted_invoice_url' => 'https://invoice.stripe.com/i/x']));
$verifica('prima lună neplătită (donatorul o vede pe ecran): nicio rulare', $rulareCu($aEsuata, 'donator.prima.esuata@exemplu.ro') === null);
$sub4 = 'sub_aut_link_' . getmypid();
$donatieRand('donator.link@exemplu.ro', 'Nae', 40, 'monthly', 'paid', $sub4, null, 'Cercetare', $acumS('-40 days'), 'in_aut_link0_' . getmypid());
$webhook('invoice.payment_failed', $factura('in_aut_link1_' . getmypid(), $sub4, ['hosted_invoice_url' => 'https://phishing.exemplu.ro/stripe.com']));
// Rulările făcute de serverul testului au ora lui (cea reală): ceasul motorului trece de ea.
Ceas::fixeaza($acumS('+2 seconds'));
$mesajeEsuat = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$mesajLink = '';
foreach ($mesajeEsuat as $m) {
    if (str_contains($m, 'donator.link@exemplu.ro') && str_contains($m, 'Plata nu a trecut (imediat)')) {
        $mesajLink = $m;
    }
}
$verifica('un link de factură care nu e pe stripe.com nu se păstrează: emailul duce la donațiile din cont; suma lunii neîncasate (a facturii) ca „50,00 lei”',
    $mesajLink !== '' && !str_contains($mesajLink, 'phishing.exemplu.ro') && str_contains($mesajLink, '/contul-meu?section=donations')
    && str_contains($mesajLink, '50,00 lei'), substr($mesajLink, 0, 300));
$rWin = $webhook('invoice.paid', $factura($inv3, $sub));
Ceas::avanseaza('+1 day +1 minute');
$tura();
$rEsIes = $rulareCu($aEsuata, 'donator.lunar@exemplu.ro');
$verifica('luna încasată la reîncercare (invoice.paid pentru aceeași factură): rularea iese („a_platit”) înaintea emailului', $rWin['cod'] === 200
    && ($rEsIes['motiv_iesire'] ?? '') === 'a_platit'
    && $unu('SELECT COUNT(*) FROM automatizari_trimiteri WHERE rulare_id = :r', ['r' => (int) ($rEsIes['id'] ?? 0)]) === '0', json_encode($rEsIes));

// Donația lunară oprită: doar trecerea în „oprit”, felul opririi, niciodată la ștergerea contului.
$aOprita = $automatizare('donatie_oprita', [], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'zile']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], $emailDon('Donația ta lunară s-a oprit'));
$aOpritaPlata = $automatizare('donatie_oprita', ['de_cine' => 'plata'], $pasEmail, $emailDon('Oprită după plăți eșuate'));
$aOpritaCerere = $automatizare('donatie_oprita', ['de_cine' => 'cerere'], $pasEmail, $emailDon('Oprită la cerere'));
sleep(1); // ultima plată a abonamentului cade înainte de intrare (ieșirea „a_donat” cere o plată de la intrare încolo)
$rS1 = $webhook('customer.subscription.deleted', ['id' => $sub, 'object' => 'subscription', 'status' => 'canceled',
    'cancellation_details' => ['reason' => 'payment_failed']]);
$rS2 = $webhook('customer.subscription.deleted', ['id' => $sub, 'object' => 'subscription', 'status' => 'canceled']);
$rS3 = $webhook('customer.subscription.updated', ['id' => $sub, 'object' => 'subscription', 'status' => 'canceled']);
$rOp = $rulari($aOprita);
$verifica('abonament încheiat de Stripe după plăți eșuate (customer.subscription.deleted): o rulare, „plata” da, „cerere” nu; reluările (deleted, updated) nimic',
    $rS1['cod'] === 200 && $rS2['cod'] === 200 && $rS3['cod'] === 200 && count($rOp) === 1 && count($rulari($aOpritaPlata)) === 1 && $rulari($aOpritaCerere) === []
    && (int) (json_decode((string) $rOp[0]['context_json'], true)['donatie_id'] ?? 0)
        === (int) $unu("SELECT MAX(id) FROM donations WHERE stripe_subscription_id = :s AND status IN ('paid', 'refunded')", ['s' => $sub]),
    json_encode([$rS1, $rOp]));
$verifica('DonationService::markSubscriptionCancelled: true doar la trecerea în „oprit”, momentul opririi neschimbat la a doua chemare',
    \App\Support\DonationService::markSubscriptionCancelled($db, $sub) === false
    && $unu('SELECT COUNT(*) FROM donations WHERE stripe_subscription_id = :s AND cancelled_at IS NULL', ['s' => $sub]) === '0');
$rReact = $webhook('customer.subscription.updated', ['id' => $sub, 'object' => 'subscription', 'status' => 'active']);
Ceas::avanseaza('+1 day +1 minute');
$tura();
$rOpIes = $rulareCu($aOprita, 'donator.lunar@exemplu.ro');
$verifica('abonamentul pornit din nou (customer.subscription.updated „active”): rularea iese („reactivata”), fără email', $rReact['cod'] === 200
    && ($rOpIes['motiv_iesire'] ?? '') === 'reactivata' && $trimise($aOprita) === 0, json_encode($rOpIes));
$subNeplatit = 'sub_aut_neplatit_' . getmypid();
$donatieRand('donator.neplatit@exemplu.ro', 'Olga', 30, 'monthly', 'failed', $subNeplatit);
$webhook('customer.subscription.updated', ['id' => $subNeplatit, 'object' => 'subscription', 'status' => 'incomplete_expired']);
$verifica('un abonament niciodată plătit (incomplete_expired): nicio rulare', $rulareCu($aOprita, 'donator.neplatit@exemplu.ro') === null);
// Ștergerea contului (Admin → Utilizatori): donația lunară se oprește în Stripe, dar fluxul nu pornește (nici la webhook-ul de după).
$db->prepare("INSERT INTO users (first_name, last_name, email, password_hash, created_at) VALUES ('Petra', 'Cont', 'donator.cont@exemplu.ro', 'x', NOW())")->execute();
$uDon = (int) $db->lastInsertId();
$subCont = 'sub_aut_cont_' . getmypid();
$donatieRand('donator.cont@exemplu.ro', 'Petra Cont', 60, 'monthly', 'paid', $subCont, $uDon, 'Cercetare', $acumS('-10 days'), 'in_aut_cont_' . getmypid());
$raspunsStripe(['DELETE /v1/subscriptions/' . $subCont => ['cod' => 200, 'corp' => ['id' => $subCont, 'object' => 'subscription', 'status' => 'canceled']]]);
$csrfUtil = $jeton($cerere('GET', $bazaS . '/admin/users', $jarAdmin)['corp']);
$rDel = $cerere('POST', $bazaS . '/admin/users/delete-selected', $jarAdmin, ['_csrf' => $csrfUtil, 'user_ids' => [(string) $uDon]]);
$webhook('customer.subscription.deleted', ['id' => $subCont, 'object' => 'subscription', 'status' => 'canceled']);
$verifica('contul șters din admin: donația lunară oprită (Stripe), dar nicio rulare „Donație lunară oprită” (nici după webhook)', in_array($rDel['cod'], [200, 302], true)
    && $unu('SELECT COUNT(*) FROM users WHERE id = :id', ['id' => $uDon]) === '0'
    && $unu('SELECT COUNT(*) FROM donations WHERE stripe_subscription_id = :s AND cancelled_at IS NULL', ['s' => $subCont]) === '0'
    && $rulareCu($aOprita, 'donator.cont@exemplu.ro') === null, $rDel['cod'] . ' ' . $rDel['location']);

// Donația din cont: contul șters între timp → iese; o adresă de donație diferită de a contului nu oprește fluxul.
$db->prepare("INSERT INTO users (first_name, last_name, email, password_hash, created_at) VALUES ('Rita', 'Cont', 'rita.cont@exemplu.ro', 'x', NOW())")->execute();
$uRita = (int) $db->lastInsertId();
$aDonAsteapta = $automatizare('donatie_noua', [], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'ore']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], $emailDon('Mulțumim (după o oră)'));
$dRita = $donatieRand('rita.alta@exemplu.ro', 'Rita Cont', 70, 'once', 'pending', null, $uRita);
$webhook('payment_intent.succeeded', $plataDonatie($dRita));
$verifica('o donație din cont cu altă adresă decât a contului: intră (emailul pleacă la adresa donației)', $rulareCu($aDonAsteapta, 'rita.alta@exemplu.ro') !== null);
$db->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $uRita]);
Ceas::avanseaza('+2 hours');
$tura();
$verifica('contul șters între timp: rularea iese („cont_sters”), fără email', ($rulareCu($aDonAsteapta, 'rita.alta@exemplu.ro')['motiv_iesire'] ?? '') === 'cont_sters');

// Donatorul inactiv (marketing): cronul, fereastra, doar abonații; iese dacă donează din nou.
Ceas::fixeaza($acumS());
$aInactiv = $automatizare('donator_inactiv', ['zile' => 365], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'zile']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], $emailDon('Ne e dor de tine, {{prenume}}'));
$tI = static fn (string $cu): string => Ceas::sql(Ceas::acum()->modify($cu));
foreach (['inactiv.inauntru' => '-365 days -1 minute', 'inactiv.recent' => '-365 days +1 minute', 'inactiv.vechi' => '-395 days -1 minute',
    'inactiv.neabonat' => '-366 days'] as $cine => $cand) {
    $donatieRand($cine . '@exemplu.ro', 'Sanda ' . $cine, 50, 'once', 'paid', null, null, 'Cercetare', $tI($cand));
    if ($cine !== 'inactiv.neabonat') {
        $db->prepare("INSERT INTO newsletter_subscribers (email, name, status, confirmed_at) VALUES (:e, 'Sanda', 'active', NOW())")->execute(['e' => $cine . '@exemplu.ro']);
    }
}
$nI = DeclansatoareServicii::scaneaza($db, true);
$emailuriI = array_column($rulari($aInactiv), 'email');
$verifica('„Donator inactiv” (365 de zile): intră abonatul cu ultima donație de 365 de zile + 1 minut; nu cel mai recent, nu cel vechi (peste fereastră), nu cel neabonat',
    $emailuriI === ['inactiv.inauntru@exemplu.ro'] && $nI === 1, $nI . ' ' . json_encode($emailuriI));
$verifica('„Donator inactiv” e marketing: rularea are abonatul; o scanare din nou nu dublează', $rulari($aInactiv)[0]['abonat_id'] !== null
    && DeclansatoareServicii::scaneaza($db, true) === 0);
$donatieRand('inactiv.inauntru@exemplu.ro', 'Sanda', 25, 'once', 'paid', null, null, 'Cercetare', $tI('-1 minute'));
Ceas::avanseaza('+1 day +1 minute');
$tura();
$verifica('donatorul inactiv donează din nou: iese („a_donat”) înaintea emailului', ($rulareCu($aInactiv, 'inactiv.inauntru@exemplu.ro')['motiv_iesire'] ?? '') === 'a_donat'
    && $trimise($aInactiv) === 0);

// Condiția „A donat…”: nu se numără donația care a pornit fluxul, nici una rambursată; „în ultimele zile”.
$rC = ['email' => 'donator.unic@exemplu.ro', 'id' => 0, 'context' => ['donatie_id' => $dUnica]];
$verifica('condiția „A donat…”: da (are și altă donație plătită), nu doar cu donația fluxului, nu cu una rambursată, „în ultimele 30 de zile” după data plății',
    Conditii::adevarata($db, $rC, ['conditie' => 'a_donat', 'perioada' => 'oricand'])
    && !Conditii::adevarata($db, ['email' => 'donator.esuat@exemplu.ro', 'id' => 0, 'context' => ['donatie_id' => $dEsuata]], ['conditie' => 'a_donat'])
    && (static function () use ($db, $donatieRand, $tI): bool {
        $id = $donatieRand('donator.rambursat@exemplu.ro', 'Vali', 20, 'once', 'refunded', null, null, 'Cercetare', $tI('-2 days'));
        $vechi = $donatieRand('donator.rambursat@exemplu.ro', 'Vali', 20, 'once', 'paid', null, null, 'Cercetare', $tI('-90 days'));
        $r = ['email' => 'donator.rambursat@exemplu.ro', 'id' => 0, 'context' => ['donatie_id' => 0]];
        return Conditii::adevarata($db, $r, ['conditie' => 'a_donat'])
            && !Conditii::adevarata($db, $r, ['conditie' => 'a_donat', 'perioada' => 'zile', 'zile' => 30])
            && !Conditii::adevarata($db, ['email' => 'donator.rambursat@exemplu.ro', 'id' => 0, 'context' => ['donatie_id' => $vechi]], ['conditie' => 'a_donat'])
            && $id > 0;
    })());

// Emailul donației: codurile, subsolul de serviciu cu „ai donat”.
Ceas::fixeaza($acumS());
$aDonEmail = $automatizare('donatie_noua', ['destinatii' => ['Evenimente și conferințe']], $pasEmail, $emailDon('Mulțumim pentru donația de {{suma_donatiei}}'));
$dEmail = $donatieRand('donator.email@exemplu.ro', 'Tudor Mihai Pop', 75, 'once', 'pending', null, null, 'Evenimente și conferințe');
$webhook('payment_intent.succeeded', $plataDonatie($dEmail));
Ceas::fixeaza($acumS('+2 seconds'));
$mesajeDon = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$mesajDon = '';
foreach ($mesajeDon as $m) {
    if (str_contains($m, 'donator.email@exemplu.ro')) {
        $mesajDon = $m;
    }
}
$verifica('emailul donației: suma, destinația, prenumele și numele, linkurile; subsolul „ai donat” și linkul de oprire; nu e urmărit (neabonat)',
    str_contains($mesajDon, '75,00 lei') && str_contains($mesajDon, 'Evenimente și conferințe') && str_contains($mesajDon, 'Salut Tudor Mihai Pop')
    && str_contains($mesajDon, 'ai donat pentru') && str_contains($mesajDon, '/automatizari/oprire/donatie_noua/') && !str_contains($mesajDon, '/automatizari/d/'),
    substr($mesajDon, 0, 400));

// Stările pluginului donatii.
$dSeOpreste = $donatieRand('donatii.se.opreste@exemplu.ro', 'Uca', 60);
$db->prepare("UPDATE donations SET status = 'paid', paid_at = NOW() WHERE id = :id")->execute(['id' => $dSeOpreste]);
Plugins::folosesteStari(array_merge($stariToate, ['donatii' => Plugins::SE_OPRESTE]));
Hooks::ruleaza('donatii.platita', $db, $dSeOpreste);
Plugins::folosesteStari($stariToate);
$verifica('donatii „se oprește”: o donație plătită nu pornește nimic', $rulareCu($aDon, 'donatii.se.opreste@exemplu.ro') === null);
Hooks::ruleaza('donatii.platita', $db, $dSeOpreste);
Plugins::folosesteStari(array_merge($stariToate, ['donatii' => Plugins::OPRIT]));
Ceas::avanseaza('+2 hours');
$tura();
$rDonOprit = $rulareCu($aDonAsteapta, 'donatii.se.opreste@exemplu.ro');
Plugins::folosesteStari($stariToate);
$verifica('donatii oprit: rularea iese („plugin_oprit”), fără email', ($rDonOprit['motiv_iesire'] ?? '') === 'plugin_oprit', json_encode($rDonOprit));
foreach ([$aDon, $aDonLunar, $aDonUnica, $aDonDest, $aDonPrima, $aEsuata, $aEsuataImediat, $aOprita, $aOpritaPlata, $aOpritaCerere, $aDonAsteapta,
    $aInactiv, $aDonEmail] as $idA) {
    Flux::schimbaStarea($db, $idA, 'oprita');
}
$raspunsStripe([]);

// ── B4. Conturile de clienți: ultima logare, adresa neconfirmată, fără logare ───────────────────────────────────
$scrie('');
$scrie('== B4. Conturile de clienți: ziua ultimei logări, „Adresă neconfirmată”, „Fără logare de X zile”');
Ceas::fixeaza($acumS());
$confirmareInainte = (string) (Settings::all($db)['customer_email_confirmation_required'] ?? '0');
$cont = static function (string $email, string $prenume, ?string $creat = null, ?string $confirmat = null, ?string $logare = null) use ($db): int {
    $db->prepare('INSERT INTO users (first_name, last_name, email, password_hash, created_at, email_confirmed_at, last_login_at)
        VALUES (:f, \'Exemplu\', :e, :p, :c, :ec, :l)')->execute(['f' => $prenume, 'e' => $email,
        'p' => password_hash('Parola-Logare-Test-1', PASSWORD_DEFAULT), 'c' => $creat ?? date('Y-m-d H:i:s'), 'ec' => $confirmat, 'l' => $logare]);
    return (int) $db->lastInsertId();
};
$uLogare = $cont('logare.client@exemplu.ro', 'Lia', null, date('Y-m-d H:i:s'));
$jarLogare = $dosarDev . '/test-aut-logare-' . getmypid() . '.txt';
$rLog = $cerere('POST', '/login', $jarLogare, ['email' => 'logare.client@exemplu.ro', 'password' => 'Parola-Logare-Test-1']);
@unlink($jarLogare);
$ultimaLogare = (string) $unu('SELECT last_login_at FROM users WHERE id = :id', ['id' => $uLogare]);
$verifica('logarea clientului (POST /login) notează users.last_login_at (acum)', in_array($rLog['cod'], [200, 302], true) && $ultimaLogare !== ''
    && abs(strtotime($ultimaLogare) - time()) < 300, $rLog['cod'] . ' ' . $ultimaLogare);
// O bază fără coloană (înainte de conturi_clienti/0086): logarea merge ca înainte, fără nicio eroare în jurnal.
$db->exec('ALTER TABLE users DROP COLUMN last_login_at');
try {
    $jarFara = $dosarDev . '/test-aut-fara-coloana-' . getmypid() . '.txt';
    $rFara = $cerere('POST', '/login', $jarFara, ['email' => 'logare.client@exemplu.ro', 'password' => 'Parola-Logare-Test-1']);
    $contFara = $cerere('GET', '/contul-meu', $jarFara);
    @unlink($jarFara);
} finally {
    $db->exec('ALTER TABLE users ADD COLUMN last_login_at DATETIME NULL');
}
$verifica('o bază fără coloana last_login_at: logarea merge (302, contul se deschide)', $rFara['cod'] === 302 && $contFara['cod'] === 200,
    $rFara['cod'] . ' ' . $contFara['cod']);

// Adresa neconfirmată (serviciu): doar cu confirmarea cerută la înregistrare.
$tC = static fn (string $cu): string => Ceas::sql(Ceas::acum()->modify($cu));
Settings::save($db, ['customer_email_confirmation_required' => '0']);
$aNeconf = Flux::creeaza($db, 'Adresă neconfirmată (test)', 'adresa_neconfirmata', ['zile' => 2], [['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']],
    ['cheie' => 'p2', 'tip' => 'asteapta', 'setari' => ['cat' => 5, 'unitate' => 'zile']], ['cheie' => 'p3', 'tip' => 'email', 'setari' => ['email' => 'e2']]],
    null, ['e1' => ['nume' => 'e1', 'subiect' => 'Confirmă adresa, {{prenume}}', 'blocuri' => [['type' => 'text', 'content' => 'Cere un link nou: {{link_confirmare}}']]],
        'e2' => ['nume' => 'e2', 'subiect' => 'Ultima amintire', 'blocuri' => [['type' => 'text', 'content' => 'Ultima amintire: {{link_confirmare}}']]]]);
$verifica('„Adresă neconfirmată” cu confirmarea oprită la înregistrare: fluxul nu pornește, cu motivul', in_array(
    'Confirmarea adresei la înregistrare e oprită (Clienți → Conturi clienți), deci fluxul nu ar porni pentru nimeni.', Flux::schimbaStarea($db, $aNeconf, 'activa'), true));
Settings::save($db, ['customer_email_confirmation_required' => '1']);
$verifica('cu confirmarea cerută, fluxul pornește', Flux::schimbaStarea($db, $aNeconf, 'activa') === []);
// Linkul de înregistrare, ca ConfirmareEmail (hash-ul jetonului și al adresei); întoarce jetonul.
$cuLink = static function (int $uid, string $email) use ($db): string {
    $jeton = bin2hex(random_bytes(32));
    $db->prepare("INSERT INTO customer_email_confirmations (user_id, token_hash, scop, created_at, email_hash) VALUES (:u, :t, 'inregistrare', NOW(), :h)")
        ->execute(['u' => $uid, 't' => hash('sha256', $jeton), 'h' => hash('sha256', strtolower(trim($email)))]);
    return $jeton;
};
$jetonNe = $cuLink($uNeInauntru = $cont('neconf.inauntru@exemplu.ro', 'Nina', $tC('-2 days -1 minute')), 'neconf.inauntru@exemplu.ro');
$cuLink($cont('neconf.recent@exemplu.ro', 'Ovidiu', $tC('-2 days +1 minute')), 'neconf.recent@exemplu.ro');
$cuLink($cont('neconf.vechi@exemplu.ro', 'Paul', $tC('-9 days -1 minute')), 'neconf.vechi@exemplu.ro');
$cuLink($cont('neconf.confirmat@exemplu.ro', 'Raluca', $tC('-3 days'), $tC('-2 days')), 'neconf.confirmat@exemplu.ro');
$cuLink($cont('neconf.intern@local.invalid', 'Sebi', $tC('-3 days')), 'neconf.intern@local.invalid');
$cont('neconf.fara.link@exemplu.ro', 'Tania', $tC('-3 days'));
$uNeMembru = $cont('neconf.membru@exemplu.ro', 'Ursu', $tC('-3 days'));
$db->prepare("INSERT INTO account_verifications (user_id, profession_id, profession_name, status, gdpr_accepted) VALUES (:u, :c, 'Categorie test', 'awaiting_email', 1)")
    ->execute(['u' => $uNeMembru, 'c' => $catA]);
$db->exec("DELETE FROM settings WHERE `key` = 'automatizari_scanare_servicii'");
$nN = DeclansatoareServicii::scaneaza($db, true);
$emailuriN = array_column($rulari($aNeconf), 'email');
sort($emailuriN);
$verifica('„Adresă neconfirmată” (2 zile): intră contul cu linkul de înregistrare de 2 zile + 1 minut și cererea de membru care așteaptă confirmarea; nu cel mai nou, nu cel peste fereastra de 7 zile, nu cel confirmat, nu adresa internă, nu cel fără link',
    $emailuriN === ['neconf.inauntru@exemplu.ro', 'neconf.membru@exemplu.ro'], $nN . ' ' . json_encode($emailuriN));
$rNe = $rulareCu($aNeconf, 'neconf.inauntru@exemplu.ro');
$verifica('e un flux de serviciu: rularea are contul, nu abonatul', (int) ($rNe['utilizator_id'] ?? 0) === $uNeInauntru && ($rNe['abonat_id'] ?? null) === null);
Ceas::fixeaza($acumS('+2 seconds'));
$mesajeNe = $emailuriNoi(static function () use ($tura): void {
    $tura();
});
$mesajNe = '';
foreach ($mesajeNe as $m) {
    if (str_contains($m, 'neconf.inauntru@exemplu.ro')) {
        $mesajNe = $m;
    }
}
$verifica('emailul: linkul spre pagina de intrare (fără token), subsolul „ți-ai făcut cont pe”, linkul de oprire', str_contains($mesajNe, '/login')
    && str_contains($mesajNe, 'cont pe') && str_contains($mesajNe, '/automatizari/oprire/adresa_neconfirmata/') && !str_contains($mesajNe, 'token='),
    substr($mesajNe, 0, 300));
$jarConf = $dosarDev . '/test-aut-confirmare-' . getmypid() . '.txt';
$rConf = $cerere('POST', '/cont/confirmare/' . $jetonNe, $jarConf, ['password' => 'Parola-Logare-Test-1']);
@unlink($jarConf);
Ceas::avanseaza('+5 days +1 minute');
$tura();
$verifica('adresa confirmată între timp (POST /cont/confirmare/{token}, cu parola): rularea iese („confirmat”) înaintea celui de-al doilea email; intrarea prin link notează și ziua logării',
    $rConf['cod'] === 302 && $unu('SELECT email_confirmed_at FROM users WHERE id = :id', ['id' => $uNeInauntru]) !== ''
    && $unu('SELECT last_login_at FROM users WHERE id = :id', ['id' => $uNeInauntru]) !== ''
    && ($rulareCu($aNeconf, 'neconf.inauntru@exemplu.ro')['motiv_iesire'] ?? '') === 'confirmat'
    && $unu('SELECT COUNT(*) FROM automatizari_trimiteri WHERE rulare_id = :r', ['r' => (int) ($rNe['id'] ?? 0)]) === '1', (string) $rConf['cod']);
Settings::save($db, ['customer_email_confirmation_required' => '0']);
Ceas::fixeaza($acumS());
$cuLink($cont('neconf.setare.oprita@exemplu.ro', 'Vasile', $tC('-2 days -5 minutes')), 'neconf.setare.oprita@exemplu.ro');
$verifica('cu confirmarea oprită, scanarea nu mai ia pe nimeni pentru „Adresă neconfirmată”', DeclansatoareServicii::scaneaza($db, true) === 0
    && $rulareCu($aNeconf, 'neconf.setare.oprita@exemplu.ro') === null);
Settings::save($db, ['customer_email_confirmation_required' => '1']);
Flux::schimbaStarea($db, $aNeconf, 'oprita');

// Fără logare (marketing): doar abonații, fereastra de 30 de zile; iese dacă se loghează.
$aFaraLogare = $automatizare('fara_logare', ['zile' => 90], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'zile']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], ['e1' => ['Ne e dor de tine, {{prenume}}', 'Intră în cont']]);
foreach (['logare.inauntru' => '-90 days -1 minute', 'logare.recenta' => '-90 days +1 minute', 'logare.veche' => '-120 days -1 minute',
    'logare.neabonat' => '-91 days', 'logare.nula' => null] as $cine => $cand) {
    $cont($cine . '@exemplu.ro', 'Xenia', $tC('-400 days'), $tC('-400 days'), $cand !== null ? $tC($cand) : null);
    if ($cine !== 'logare.neabonat') {
        $db->prepare("INSERT INTO newsletter_subscribers (email, name, status, confirmed_at) VALUES (:e, 'Xenia', 'active', NOW())")->execute(['e' => $cine . '@exemplu.ro']);
    }
}
$nL = DeclansatoareServicii::scaneaza($db, true);
$emailuriL = array_column($rulari($aFaraLogare), 'email');
$verifica('„Fără logare de X zile” (90): intră abonatul cu ultima logare de 90 de zile + 1 minut; nu cel mai recent, nu cel peste fereastră, nu cel neabonat, nu cel fără logare notată',
    $emailuriL === ['logare.inauntru@exemplu.ro'] && $nL === 1 && $rulari($aFaraLogare)[0]['abonat_id'] !== null, $nL . ' ' . json_encode($emailuriL));
$verifica('o scanare din nou nu dublează', DeclansatoareServicii::scaneaza($db, true) === 0);
$jarL = $dosarDev . '/test-aut-logare2-' . getmypid() . '.txt';
$rL2 = $cerere('POST', '/login', $jarL, ['email' => 'logare.inauntru@exemplu.ro', 'password' => 'Parola-Logare-Test-1']);
@unlink($jarL);
Ceas::avanseaza('+1 day +1 minute');
$tura();
$verifica('clientul se loghează între timp (POST /login): iese („s_a_logat”) înaintea emailului', $rL2['cod'] === 302
    && ($rulareCu($aFaraLogare, 'logare.inauntru@exemplu.ro')['motiv_iesire'] ?? '') === 's_a_logat' && $trimise($aFaraLogare) === 0, (string) $rL2['cod']);
Flux::schimbaStarea($db, $aFaraLogare, 'oprita');
$verifica('condiția „Are cont pe site”: da pentru adresa unui cont (și cu litere mari), nu pentru alta',
    Conditii::adevarata($db, ['email' => 'Logare.Client@Exemplu.ro', 'id' => 0, 'context' => []], ['conditie' => 'are_cont'])
    && !Conditii::adevarata($db, ['email' => 'fara.cont.deloc@exemplu.ro', 'id' => 0, 'context' => []], ['conditie' => 'are_cont']));
Ceas::fixeaza($acumS());

// ── B5. Plata cotizației înainte de expirare (setarea account_activation_renew_days, oprită implicit) ─────────────────
$scrie('');
$scrie('== B5. Plata cotizației înainte de expirare (Clienți → Setări conturi), pe serverul testului');
$setariB5 = $db->query('SELECT `key`, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$db->exec("DELETE FROM settings WHERE `key` = 'account_activation_renew_days'");
[$uB5] = $membru('plata.inainte@exemplu.ro', 'Ioana', $catA, date('Y-m-d H:i:s', time() + 20 * 86400 - 60));
$db->prepare('UPDATE users SET password_hash = :p WHERE id = :id')->execute(['p' => password_hash('Parola-Cotizatie-Test-1', PASSWORD_DEFAULT), 'id' => $uB5]);
$activare($uB5, 'paid');
$panaB5 = (string) $unu('SELECT account_active_until FROM users WHERE id = :id', ['id' => $uB5]);
$jarB5 = $dosarDev . '/test-aut-plata-inainte-' . getmypid() . '.txt';
$rB5 = $cerere('POST', $bazaS . '/login', $jarB5, ['email' => 'plata.inainte@exemplu.ro', 'password' => 'Parola-Cotizatie-Test-1']);
$paginaB5 = static fn (): array => $cerere('GET', $bazaS . '/contul-meu?section=activare', $jarB5);
$platesteB5 = static function (array $pagina) use ($cerere, $bazaS, $jarB5, $jeton): array {
    return $cerere('POST', $bazaS . '/contul-meu/activare', $jarB5, ['_csrf' => $jeton($pagina['corp']), 'activation_months' => '12']);
};
$plataNoua = static fn (): int => (int) $unu("SELECT COUNT(*) FROM account_activations WHERE user_id = :u AND status = 'pending'", ['u' => $uB5]);
$p0 = $paginaB5();
$r0 = $platesteB5($p0);
$verifica('setarea lipsă (0, ca înainte): membrul activ (20 de zile) nu are formularul de plată, butonul spune „Reînnoire disponibilă peste 20 zile”, plata e refuzată',
    $rB5['cod'] === 302 && $p0['cod'] === 200 && !str_contains($p0['corp'], 'Plătește perioada următoare') && !str_contains($p0['corp'], 'name="activation_months"')
    && str_contains($p0['corp'], 'Reînnoire disponibilă peste 20 zile') && $r0['cod'] === 302 && str_contains($r0['location'], 'section=activare') && $plataNoua() === 0,
    $rB5['cod'] . ' ' . $p0['cod'] . ' ' . $r0['cod'] . ' ' . $r0['location']);
Settings::save($db, ['account_activation_renew_days' => '10']);
$p10 = $paginaB5();
$r10 = $platesteB5($p10);
$verifica('10 zile înainte (membrul are 20): tot fără plată, butonul spune „peste 10 zile”', !str_contains($p10['corp'], 'Plătește perioada următoare')
    && str_contains($p10['corp'], 'Reînnoire disponibilă peste 10 zile') && $r10['cod'] === 302 && $plataNoua() === 0, $r10['cod'] . ' ' . $r10['location']);
Settings::save($db, ['account_activation_renew_days' => '30']);
$raspunsStripe(['POST /v1/checkout/sessions' => ['cod' => 200, 'corp' => ['id' => 'cs_test_aut_inainte' . getmypid(), 'object' => 'checkout.session',
    'url' => 'https://checkout.stripe.com/c/pay/cs_test_aut_inainte' . getmypid()]]]);
$p30 = $paginaB5();
$r30 = $platesteB5($p30);
$verifica('30 de zile înainte: cardul contului activ și formularul „Plătește perioada următoare” (perioada nouă de la data expirării); plata pornește la Stripe',
    str_contains($p30['corp'], 'Cont activ') && str_contains($p30['corp'], 'Plătește perioada următoare') && str_contains($p30['corp'], 'name="activation_months"')
    && str_contains($p30['corp'], 'Perioada nouă începe pe ' . date('d.m.Y', (int) strtotime($panaB5)))
    && $r30['cod'] === 302 && str_starts_with($r30['location'], 'https://checkout.stripe.com/') && $plataNoua() === 1,
    $r30['cod'] . ' ' . $r30['location']);
$acB5 = (int) $unu("SELECT id FROM account_activations WHERE user_id = :u AND status = 'pending' ORDER BY id DESC LIMIT 1", ['u' => $uB5]);
$sidB5 = (string) $unu('SELECT stripe_session_id FROM account_activations WHERE id = :id', ['id' => $acB5]);
$rW5 = $webhook('checkout.session.completed', $sesiunePlatita($sidB5 !== '' ? $sidB5 : 'cs_test_aut_inainte' . getmypid(), $acB5));
$panaNou = (string) $unu('SELECT account_active_until FROM users WHERE id = :id', ['id' => $uB5]);
$verifica('plata trece: perioada nouă de 12 luni pornește de la vechea expirare (nicio zi pierdută)', $rW5['cod'] === 200
    && $unu('SELECT status FROM account_activations WHERE id = :id', ['id' => $acB5]) === 'paid'
    && date('Y-m-d', (int) strtotime($panaNou)) === date('Y-m-d', (int) strtotime('+12 months', (int) strtotime($panaB5))), $panaB5 . ' → ' . $panaNou);
@unlink($jarB5);
// Adminul: câmpul și salvarea (0–60; 0 pe un site care n-a avut-o niciodată nu se scrie).
$pagSetari = $cerere('GET', '/admin/accounts/settings', $jarAdmin);
$db->exec("DELETE FROM settings WHERE `key` = 'account_activation_renew_days'");
$rS0 = $cerere('POST', '/admin/accounts/settings', $jarAdmin, ['_csrf' => $jeton($pagSetari['corp']), 'account_activation_renew_days' => '0']);
$dupa0 = $unu("SELECT COUNT(*) FROM settings WHERE `key` = 'account_activation_renew_days'");
$rS99 = $cerere('POST', '/admin/accounts/settings', $jarAdmin, ['_csrf' => $jeton($pagSetari['corp']), 'account_activation_renew_days' => '99']);
$dupa99 = $unu("SELECT value FROM settings WHERE `key` = 'account_activation_renew_days'");
$rS0b = $cerere('POST', '/admin/accounts/settings', $jarAdmin, ['_csrf' => $jeton($pagSetari['corp']), 'account_activation_renew_days' => '0']);
$verifica('Setări conturi: câmpul „Plata cotizației înainte de expirare (zile)”; 0 nu se scrie pe un site fără ea, 99 devine 60, înapoi la 0 se scrie 0',
    $pagSetari['cod'] === 200 && str_contains($pagSetari['corp'], 'Plata cotizației înainte de expirare (zile)') && str_contains($pagSetari['corp'], 'name="account_activation_renew_days"')
    && $rS0['cod'] === 302 && $dupa0 === '0' && $rS99['cod'] === 302 && $dupa99 === '60' && $rS0b['cod'] === 302
    && $unu("SELECT value FROM settings WHERE `key` = 'account_activation_renew_days'") === '0', $dupa0 . ' ' . $dupa99);
// Setările de dinainte (salvarea formularului a scris și celelalte câmpuri, goale).
$db->exec('DELETE FROM settings');
$puneSetare = $db->prepare('INSERT INTO settings (`key`, value) VALUES (:k, :v)');
foreach ($setariB5 as $k => $v) {
    $puneSetare->execute(['k' => $k, 'v' => $v]);
}

// ── G2. Adminul ───────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== G2. Adminul: editorul, salvarea, builderul, șabloanele, lista');
$lista2 = $cerere('GET', '/admin/automatizari', $jarAdmin);
$csrf2 = $jeton($lista2['corp']);
$sabloaneCreate = [];
foreach (['bun_venit_membru', 'reamintire_cotizatie', 'multumire_donatie', 'plata_donatie_esuata', 'confirma_adresa'] as $sab) {
    $r = $cerere('POST', '/admin/automatizari/noua', $jarAdmin, ['_csrf' => $csrf2, 'sablon' => $sab]);
    $idSab = (int) $unu('SELECT MAX(id) FROM automatizari');
    $a = Flux::citeste($db, $idSab);
    $sabloaneCreate[$sab] = $r['cod'] === 302 && ($a['sablon'] ?? '') === $sab && ($a['stare'] ?? '') === 'ciorna' && !empty($a['permite_reintrarea'])
        && Flux::problemePornire($db, $a, Flux::pasi($db, $idSab)) === [];
}
$idReamintire = (int) $unu("SELECT MAX(id) FROM automatizari WHERE sablon = 'reamintire_cotizatie'");
$blocuriReamintire = (string) $unu('SELECT blocks_json FROM automatizari_emailuri WHERE automatizare_id = :a ORDER BY id LIMIT 1', ['a' => $idReamintire]);
$blocuriEsuata = (string) $unu("SELECT e.blocks_json FROM automatizari_emailuri e JOIN automatizari a ON a.id = e.automatizare_id WHERE a.sablon = 'plata_donatie_esuata' ORDER BY e.id DESC LIMIT 1");
$blocuriConfirma = (string) $unu("SELECT GROUP_CONCAT(e.blocks_json) FROM automatizari_emailuri e WHERE e.automatizare_id = (SELECT MAX(id) FROM automatizari WHERE sablon = 'confirma_adresa')");
$verifica('șabloanele „Bun venit membru”, „Reamintire cotizație”, „Mulțumire donație”, „Plata donației a eșuat”, „Confirmă adresa”: ciorne complete, cu reintrarea, butoanele cu {{link_cotizatie}} / {{link_plata_lunii}} / {{link_confirmare}} (două emailuri)',
    !in_array(false, $sabloaneCreate, true) && str_contains($blocuriReamintire, '{{link_cotizatie}}') && str_contains($blocuriEsuata, '{{link_plata_lunii}}')
    && substr_count($blocuriConfirma, '{{link_confirmare}}') >= 2 && str_contains($blocuriConfirma, 'Ultima amintire'),
    json_encode($sabloaneCreate));
$ed = $cerere('GET', '/admin/automatizari/' . $idReamintire, $jarAdmin);
$verifica('editorul: declanșatorii pe grupuri, categoriile de membru, reintrarea forțată, avertismentul plății (0 zile), confirmarea cerută, condiția „Are cont pe site”', $ed['cod'] === 200
    && str_contains($ed['corp'], '"grup":"Membri"') && str_contains($ed['corp'], 'Membru titular test') && str_contains($ed['corp'], '"reintrare_mereu":["cotizatie_expira"')
    && str_contains($ed['corp'], '"plata_inainte_zile":0') && str_contains($ed['corp'], '"public":"serviciu"')
    && str_contains($ed['corp'], '"confirmare_ceruta":true') && str_contains($ed['corp'], '"are_cont"'));
$csrfEd2 = $jeton($ed['corp']);
$fluxNou = ['nume' => 'Reamintire salvată', 'declansator' => 'cotizatie_expirata', 'setari' => ['zile' => 9999, 'categorii' => ['x', (string) $catA]],
    'permite_reintrarea' => false, 'pasi' => json_decode(json_encode(Flux::arbore(Flux::pasi($db, $idReamintire))), true)];
$r = $cerere('POST', '/admin/automatizari/' . $idReamintire . '/salveaza', $jarAdmin, ['_csrf' => $csrfEd2, 'flux' => json_encode($fluxNou)]);
$salvata = Flux::citeste($db, $idReamintire);
$verifica('salvarea: setările curățate (365 de zile, doar categoria bună), reintrarea pusă oricum la cotizații', $r['cod'] === 200
    && $salvata['setari'] === ['zile' => 365, 'categorii' => [$catA]] && $salvata['permite_reintrarea'] === true, $r['corp'] . ' ' . json_encode($salvata['setari']));
$emailReamintire = (int) $unu('SELECT id FROM automatizari_emailuri WHERE automatizare_id = :a ORDER BY id LIMIT 1', ['a' => $idReamintire]);
$builder = $cerere('GET', '/admin/emails/builder?type=automatizare&id=' . $emailReamintire, $jarAdmin);
$verifica('builderul: codurile acestui flux (ale membrilor, fără cod de reducere, fără blocul „Cod unic”; „Countdown” doar până la o dată)', $builder['cod'] === 200 && str_contains($builder['corp'], '{{data_expirarii}}')
    && !str_contains($builder['corp'], '{{cod_reducere_valoare}}') && !str_contains($builder['corp'], 'data-block-type="coupon_unic"')
    && str_contains($builder['corp'], '"codUnic":null') && str_contains($builder['corp'], 'data-block-type="numaratoare"')
    && str_contains($builder['corp'], '"numaratoareCod":false'));
$listaDupa = $cerere('GET', '/admin/automatizari', $jarAdmin);
$verifica('lista: descrierile („Cotizația a expirat de 365 de zile”, „Cotizația expiră în 14 zile”, „(doar prima cotizație)”)',
    str_contains($listaDupa['corp'], 'Cotizația a expirat de 365 de zile') && str_contains($listaDupa['corp'], 'Cotizația expiră în 14 zile')
    && str_contains($listaDupa['corp'], 'Cotizație plătită (doar prima cotizație)') && str_contains($listaDupa['corp'], 'Donator fără donație de 365 de zile')
    && str_contains($listaDupa['corp'], 'Donație nouă (doar prima donație)'));
$idMultumire = (int) $unu("SELECT MAX(id) FROM automatizari WHERE sablon = 'multumire_donatie'");
$edDon = $cerere('GET', '/admin/automatizari/' . $idMultumire, $jarAdmin);
$fluxDon = ['nume' => 'Donație salvată', 'declansator' => 'donatie_noua', 'setari' => ['frecventa' => 'lunara', 'destinatii' => ['Cercetare', 'Nu există'], 'suma_minima' => 20],
    'permite_reintrarea' => false, 'pasi' => json_decode(json_encode(Flux::arbore(Flux::pasi($db, $idMultumire))), true)];
$r = $cerere('POST', '/admin/automatizari/' . $idMultumire . '/salveaza', $jarAdmin, ['_csrf' => $jeton($edDon['corp']), 'flux' => json_encode($fluxDon)]);
$donSalvata = Flux::citeste($db, $idMultumire);
$verifica('editorul donațiilor: grupul „Donații”, destinațiile din setări; la salvare rămân doar destinațiile din setările donațiilor', $edDon['cod'] === 200
    && (str_contains($edDon['corp'], '"grup":"Donații"') || str_contains($edDon['corp'], '"grup":"Dona\u021bii"'))
    && str_contains($edDon['corp'], '"destinatii_donatii":["') && $r['cod'] === 200
    && ($donSalvata['setari']['destinatii'] ?? null) === ['Cercetare'] && ($donSalvata['setari']['suma_minima'] ?? 0) === 20, $r['corp'] . ' ' . json_encode($donSalvata['setari'] ?? null));
Settings::save($db, ['customer_email_confirmation_required' => $confirmareInainte]);
$aConditie = Flux::creeaza($db, 'Condiție fără categorie', 'cotizatie_platita', [], [['cheie' => 'p1', 'tip' => 'daca', 'setari' => ['conditie' => 'categorie_membru'], 'da' => [], 'nu' => []]]);
$verifica('„Dacă” cu „Categoria de membru este…” fără categorie: fluxul nu poate porni', in_array('Alege categoria în pasul „Dacă”.', Flux::schimbaStarea($db, $aConditie, 'activa'), true));

// ── L2. Revizuirea: scanările, schimbarea declanșatorului, ștergerea contului ─────────────────────────────────────────
$scrie('');
$scrie('== L2. Scanările nu se blochează în cei refuzați; publicul rămâne al intrării; ștergerea contului');
Ceas::fixeaza($acumS());
$tL = static fn (string $cu): string => Ceas::sql(Ceas::acum()->modify($cu));
/** Un membru aprobat, fără cod de membru (sute de rânduri: codul e unic). @return int id-ul contului */
$membruL = static function (string $email, string $pana) use ($db, $catA): int {
    $db->prepare("INSERT INTO users (first_name, last_name, email, password_hash, account_status, account_active_until, profession_id, created_at)
        VALUES ('Lia', 'Exemplu', :e, 'x', 'approved', :p, :c, NOW())")->execute(['e' => $email, 'p' => $pana, 'c' => $catA]);
    $uid = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO account_verifications (user_id, profession_id, profession_name, status, gdpr_accepted, confirmed_at)
        VALUES (:u, :c, 'Categorie test', 'approved', 1, NOW())")->execute(['u' => $uid, 'c' => $catA]);
    return $uid;
};
$aLExpirata = $automatizare('cotizatie_expirata', ['zile' => 3], $pasEmail, $emailFlux('L: cotizația a expirat'));
$uL = [];
$puneOprireL = $db->prepare("INSERT INTO automatizari_opriri (email_hash, declansator, sursa, created_at) VALUES (:h, 'cotizatie_expirata', 'link', :c)");
for ($i = 0; $i < 201; $i++) {
    $e = sprintf('l.oprit.%03d@exemplu.ro', $i);
    $uL[] = $membruL($e, $tL('-20 days -' . $i . ' minutes'));
    $puneOprireL->execute(['h' => NewsletterService::amprentaAdresa($e), 'c' => Ceas::sql()]);
}
for ($i = 0; $i < 201; $i++) {
    // Două puncte la rând: trece de filtrul SQL (are „@”, nu e internă), dar nu de verificarea adresei (Servicii::adresaValida).
    $uL[] = $membruL(sprintf('l.invalid..%03d@exemplu.ro', $i), $tL('-15 days -' . $i . ' minutes'));
}
$uL[] = $membruL('l.eligibil@exemplu.ro', $tL('-10 days'));
DeclansatoareServicii::scaneaza($db, true);
$rL = array_column($rulari($aLExpirata), 'email');
$verifica('scanarea: 201 membri care au oprit „Cotizația a expirat” și 201 adrese invalide, toți expirați înaintea unui membru bun: membrul bun intră la prima trecere, ceilalți nu',
    in_array('l.eligibil@exemplu.ro', $rL, true) && preg_grep('/^l\.(oprit|invalid)/', $rL) === [], json_encode($rL));
$verifica('Servicii::adresaValida refuză adresa de test cu două puncte (altfel testul de mai sus nu ar dovedi nimic)', !Servicii::adresaValida('l.invalid..000@exemplu.ro'));
$verifica('filtrul opririlor din SQL folosește aceeași amprentă ca linkul (NewsletterService::amprentaAdresa: litere mici, fără spații la capete)',
    $unu("SELECT SHA2(LOWER(TRIM(' L.Oprit.000@Exemplu.RO ')), 256)") === NewsletterService::amprentaAdresa(' L.Oprit.000@Exemplu.RO '));
Flux::schimbaStarea($db, $aLExpirata, 'oprita');
$inL = implode(',', array_map('intval', $uL));
$db->exec("DELETE FROM account_verifications WHERE user_id IN ({$inL})");
$db->exec("DELETE FROM users WHERE id IN ({$inL})");
$db->exec("DELETE FROM automatizari_opriri WHERE declansator = 'cotizatie_expirata' AND sursa = 'link' AND email_hash IN ("
    . implode(',', array_map(static fn (int $i): string => $db->quote(NewsletterService::amprentaAdresa(sprintf('l.oprit.%03d@exemplu.ro', $i))), range(0, 200))) . ')');

// Schimbarea declanșatorului: un abonat intrat într-un flux de marketing, dezabonat apoi, nu primește emailul ca email de serviciu.
$pasiAsteptare = [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 7, 'unitate' => 'zile']], ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]];
$abonat('l.marketing@exemplu.ro');
$abonat('l.marketing2@exemplu.ro');
$aLMarketing = $automatizare('abonat_confirmat', [], $pasiAsteptare, $emailFlux('L: marketing'));
$aLMarketing2 = $automatizare('abonat_confirmat', [], $pasiAsteptare, $emailFlux('L: marketing 2'));
$rLM = Rulari::intra($db, Flux::citeste($db, $aLMarketing), 'l.marketing@exemplu.ro', [], 'abonare:l1');
$rLM2 = Rulari::intra($db, Flux::citeste($db, $aLMarketing2), 'l.marketing2@exemplu.ro', [], 'abonare:l2');
$db->exec("UPDATE newsletter_subscribers SET status = 'unsubscribed' WHERE email = 'l.marketing@exemplu.ro'");
$salveazaL = static function (int $id, string $declansator, array $setariD) use ($cerere, $jarAdmin, $jeton, $db): array {
    $ed = $cerere('GET', '/admin/automatizari/' . $id, $jarAdmin);
    $flux = ['nume' => 'L ' . $declansator, 'declansator' => $declansator, 'setari' => $setariD, 'permite_reintrarea' => false,
        'pasi' => json_decode(json_encode(Flux::arbore(Flux::pasi($db, $id))), true)];
    return $cerere('POST', '/admin/automatizari/' . $id . '/salveaza', $jarAdmin, ['_csrf' => $jeton($ed['corp']), 'flux' => json_encode($flux)]);
};
$sL = $salveazaL($aLMarketing, 'cerere_aprobata', []);
$sL2 = $salveazaL($aLMarketing2, 'client_inactiv', ['zile' => 90]);
$rLMDupa = Rulari::citeste($db, (int) $rLM);
$verifica('schimbarea declanșatorului din editor, de la „Abonat confirmat” (marketing) la „Cerere de membru aprobată” (serviciu): fluxul rămâne activ, rularea în curs iese („declansator_schimbat”), cu rândul ei în jurnal',
    $sL['cod'] === 200 && (Flux::citeste($db, $aLMarketing)['stare'] ?? '') === 'activa' && ($rLMDupa['stare'] ?? '') === 'iesita'
    && ($rLMDupa['motiv_iesire'] ?? '') === 'declansator_schimbat'
    && $unu("SELECT COUNT(*) FROM automatizari_jurnal WHERE rulare_id = :r AND eveniment = 'iesit' AND detalii = 'declansator_schimbat'", ['r' => (int) $rLM]) === '1',
    $sL['corp'] . ' ' . json_encode($rLMDupa));
$verifica('între doi declanșatori de marketing („Abonat confirmat” → „Client inactiv”) rularea merge mai departe, ca înainte', $sL2['cod'] === 200
    && (Rulari::citeste($db, (int) $rLM2)['stare'] ?? '') === 'activa', $sL2['corp']);
Ceas::avanseaza('+8 days');
$tura();
$verifica('după așteptare: dezabonatul nu primește emailul fluxului devenit de serviciu', $trimise($aLMarketing) === 0
    && $unu('SELECT COUNT(*) FROM automatizari_trimiteri WHERE automatizare_id = :a', ['a' => $aLMarketing]) === '0');
Flux::schimbaStarea($db, $aLMarketing, 'oprita');
Flux::schimbaStarea($db, $aLMarketing2, 'oprita');

// Ștergerea contului: o donație făcută fără cont, cu adresa unui cont confirmat; contul se șterge înaintea mulțumirii.
Ceas::fixeaza($acumS());
$aLDon = $automatizare('donatie_noua', [], [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 2, 'unitate' => 'zile']],
    ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']]], $emailDon('L: mulțumim'));
$db->prepare("INSERT INTO users (first_name, last_name, email, password_hash, email_confirmed_at, created_at) VALUES ('Luca', 'Cont', 'l.donator@exemplu.ro', 'x', NOW(), NOW())")->execute();
$uLDon = (int) $db->lastInsertId();
$db->prepare("INSERT INTO users (first_name, last_name, email, password_hash, created_at) VALUES ('Lena', 'Cont', 'l.neconfirmat@exemplu.ro', 'x', NOW())")->execute();
$uLNec = (int) $db->lastInsertId();
$dL1 = $donatieRand('l.donator@exemplu.ro', 'Luca Cont', 50);
$dL2 = $donatieRand('l.neconfirmat@exemplu.ro', 'Lena Cont', 50);
$webhook('payment_intent.succeeded', $plataDonatie($dL1));
$webhook('payment_intent.succeeded', $plataDonatie($dL2));
$rLD = $rulareCu($aLDon, 'l.donator@exemplu.ro');
$rLN = $rulareCu($aLDon, 'l.neconfirmat@exemplu.ro');
$verifica('donațiile fără cont intră în „Donație nouă” fără cont legat (utilizator_id gol)', $rLD !== null && $rLN !== null
    && $rLD['utilizator_id'] === null && $rLN['utilizator_id'] === null, json_encode([$rLD, $rLN]));
$csrfL = $jeton($cerere('GET', $bazaS . '/admin/users', $jarAdmin)['corp']);
$rDelL = $cerere('POST', $bazaS . '/admin/users/delete-selected', $jarAdmin, ['_csrf' => $csrfL, 'user_ids' => [(string) $uLDon, (string) $uLNec]]);
$rLDDupa = Rulari::citeste($db, (int) ($rLD['id'] ?? 0));
$rLNDupa = Rulari::citeste($db, (int) ($rLN['id'] ?? 0));
$verifica('contul cu adresa confirmată șters din admin: rularea donației fără cont cu aceeași adresă iese pe loc („cont_sters”); la contul neconfirmat rularea rămâne (donația nu era a contului)',
    in_array($rDelL['cod'], [200, 302], true) && $unu('SELECT COUNT(*) FROM users WHERE id IN (' . $uLDon . ',' . $uLNec . ')') === '0'
    && ($rLDDupa['stare'] ?? '') === 'iesita' && ($rLDDupa['motiv_iesire'] ?? '') === 'cont_sters' && ($rLNDupa['stare'] ?? '') === 'activa',
    $rDelL['cod'] . ' ' . json_encode([$rLDDupa['stare'] ?? null, $rLDDupa['motiv_iesire'] ?? null, $rLNDupa['stare'] ?? null]));
Ceas::avanseaza('+2 days +1 minute');
$tura();
$verifica('după așteptare: adresa contului șters nu primește mulțumirea; cea a contului neconfirmat da', $unu('SELECT COUNT(*) FROM automatizari_trimiteri WHERE rulare_id = :r', ['r' => (int) ($rLD['id'] ?? 0)]) === '0'
    && $unu("SELECT COUNT(*) FROM automatizari_trimiteri WHERE rulare_id = :r AND stare = 'sent'", ['r' => (int) ($rLN['id'] ?? 0)]) === '1');
$verifica('ștergerea unui cont fără nicio rulare de serviciu nu aruncă (agățarea chemată direct, cu un id care nu există)', (static function () use ($db): bool {
    Servicii::laUtilizatorSters($db, [999999999, 0, 'x'], 'admin');
    return true;
})());
Flux::schimbaStarea($db, $aLDon, 'oprita');
Ceas::fixeaza(null);

// ── K. Fără automatizări: nimic nu se mișcă ────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== K. Fără automatizări (licența de tip vertij: membri, donații, conturi pornite; automatizari oprit)');
$numaraK = static fn (): array => array_map('intval', [$unu('SELECT COUNT(*) FROM automatizari_rulari'), $unu('SELECT COUNT(*) FROM automatizari_trimiteri'),
    $unu('SELECT COUNT(*) FROM automatizari_jurnal'), $unu('SELECT COUNT(*) FROM automatizari_opriri')]);
$aK = $automatizare('cotizatie_platita', ['si_gratuita' => true], $pasEmail, $emailFlux('K'));
$aKExpira = $automatizare('cotizatie_expira', ['zile' => 60], $pasEmail, $emailFlux('K expira'));
$aKDon = $automatizare('donatie_noua', [], $pasEmail, $emailDon('K donație'));
$aKOprita = $automatizare('donatie_oprita', [], $pasEmail, $emailDon('K oprită'));
$aKEsuata = $automatizare('donatie_esuata', [], $pasEmail, $emailDon('K eșuată'));
$db->exec("DELETE FROM settings WHERE `key` = 'automatizari_scanare_servicii'");
$inainteK = $numaraK();
$tipuriInainteK = $unu("SELECT COUNT(*) FROM email_send_history WHERE email_type LIKE '%automatizare%'");
$licenta('toate', 'automatizari=oprit');
Plugins::folosesteStari(array_merge($stariToate, ['automatizari' => Plugins::OPRIT]));
[$uK, $vK] = $membru('k.cerere@exemplu.ro', 'Vlad', $catA, null, 'pending');
$rK = $cerere('POST', '/admin/accounts/verifications/' . $vK . '/decision', $jarAdmin, ['_csrf' => $csrfAdminCerere($vK), 'decision' => 'approved']);
$acK = $activare($uK, 'pending', 'cs_test_aut_k' . getmypid());
$rKw = $webhook('checkout.session.completed', $sesiunePlatita('cs_test_aut_k' . getmypid(), $acK));
$rKe = $cerere('POST', '/admin/accounts/verifications/' . $vK . '/extend', $jarAdmin, ['_csrf' => $csrfAdminCerere($vK), 'months' => '1', 'motiv' => 'k']);
Hooks::ruleaza('membri.cotizatie', $db, $acK, $uK, 'platita');
$dK = $donatieRand('k.donator@exemplu.ro', 'Kora', 40);
$rKd = $webhook('payment_intent.succeeded', $plataDonatie($dK));
$subK = 'sub_aut_k_' . getmypid();
$donatieRand('k.lunar@exemplu.ro', 'Kora', 40, 'monthly', 'paid', $subK, null, 'Cercetare', $acumS('-40 days'), 'in_aut_k0_' . getmypid());
$rKf = $webhook('invoice.payment_failed', $factura('in_aut_k1_' . getmypid(), $subK, ['hosted_invoice_url' => 'https://invoice.stripe.com/i/k']));
$rKs = $webhook('customer.subscription.deleted', ['id' => $subK, 'object' => 'subscription', 'status' => 'canceled']);
$uK2 = $cont('k.logare@exemplu.ro', 'Kim', null, date('Y-m-d H:i:s'));
$jarK = $dosarDev . '/test-aut-k-' . getmypid() . '.txt';
$rKl = $cerere('POST', '/login', $jarK, ['email' => 'k.logare@exemplu.ro', 'password' => 'Parola-Logare-Test-1']);
@unlink($jarK);
$raportK = $tura();
$licenta('toate');
Plugins::folosesteStari($stariToate);
$verifica('K: decizia, plata cotizației, prelungirea, donația plătită, luna eșuată, abonamentul oprit, logarea clientului (ziua ei se notează) și cronul cu automatizările oprite: 0 rânduri noi în rulări, trimiteri, jurnal, opriri',
    $rK['cod'] === 302 && $rKw['cod'] === 200 && $rKe['cod'] === 302 && $rKd['cod'] === 200 && $rKf['cod'] === 200 && $rKs['cod'] === 200
    && $unu('SELECT status FROM donations WHERE id = :id', ['id' => $dK]) === 'paid'
    && $unu('SELECT COUNT(*) FROM donations WHERE stripe_subscription_id = :s AND cancelled_at IS NULL', ['s' => $subK]) === '0'
    && in_array($rKl['cod'], [200, 302], true) && $unu('SELECT last_login_at FROM users WHERE id = :id', ['id' => $uK2]) !== ''
    && $numaraK() === $inainteK && $raportK['rulari'] === 0
    && $unu('SELECT status FROM account_activations WHERE id = :id', ['id' => $acK]) === 'paid'
    && $unu("SELECT COUNT(*) FROM email_send_history WHERE email_type LIKE '%automatizare%'") === $tipuriInainteK, json_encode([$numaraK(), $inainteK, $raportK]));
$verifica('K: scanarea nu a rulat (setarea automatizari_scanare_servicii lipsește)', $unu("SELECT COUNT(*) FROM settings WHERE `key` = 'automatizari_scanare_servicii'") === '0');
Flux::schimbaStarea($db, $aK, 'oprita');
Flux::schimbaStarea($db, $aKExpira, 'oprita');
foreach ([$aKDon, $aKOprita, $aKEsuata] as $idA) {
    Flux::schimbaStarea($db, $idA, 'oprita');
}
$opresteServerele();
Ceas::fixeaza(null);
