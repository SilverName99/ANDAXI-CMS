<?php

declare(strict_types=1);

/**
 * Secțiunile emailurilor de serviciu ale porții G-automatizari (docs/PLUGINURI.md, „Automatizări newsletter”, declanșatorii
 * membrilor, ai donațiilor și ai conturilor), incluse de tools/dev/test-automatizari.php înaintea secțiunii H, în același
 * domeniu (aceleași ajutoare: $db, $cerere, $verifica, $automatizare, $tura, $emailuriNoi…; baza pusă la loc la final):
 *
 *   A2 regulile, fără server; B2 declanșatorii prin căile lor adevărate (decizia din admin, webhook-ul Stripe și întoarcerea
 *   de la Stripe pe un server al testului cu un Stripe fals, prelungirea din admin, scanările); C2 emailurile de serviciu;
 *   D2 linkul de oprire; D3 publicul; E2 bugetul și căderea; F2 stările pluginurilor; G2 adminul; K fără automatizări.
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
$verifica('un flux de serviciu nu are pasul „Cod de reducere”; unul de marketing îl are (cu cupoanele pe site)',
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
    && !Servicii::verificaOprire('comanda_plasata', $amprentaA2, NewsletterService::semneaza('automatizare|o|comanda_plasata|' . $amprentaA2))
    && !Servicii::verificaOprire('cotizatie_expira', strtoupper($amprentaA2), $tokenA2));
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
$verifica('un flux de serviciu cu „Cod de reducere” nu poate porni', in_array('Un flux de serviciu (trimis și celor care nu sunt abonați) nu poate trimite coduri de reducere.',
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

// ── G2. Adminul ───────────────────────────────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== G2. Adminul: editorul, salvarea, builderul, șabloanele, lista');
$lista2 = $cerere('GET', '/admin/automatizari', $jarAdmin);
$csrf2 = $jeton($lista2['corp']);
$sabloaneCreate = [];
foreach (['bun_venit_membru', 'reamintire_cotizatie'] as $sab) {
    $r = $cerere('POST', '/admin/automatizari/noua', $jarAdmin, ['_csrf' => $csrf2, 'sablon' => $sab]);
    $idSab = (int) $unu('SELECT MAX(id) FROM automatizari');
    $a = Flux::citeste($db, $idSab);
    $sabloaneCreate[$sab] = $r['cod'] === 302 && ($a['sablon'] ?? '') === $sab && ($a['stare'] ?? '') === 'ciorna' && !empty($a['permite_reintrarea'])
        && Flux::problemePornire($db, $a, Flux::pasi($db, $idSab)) === [];
}
$idReamintire = (int) $unu("SELECT MAX(id) FROM automatizari WHERE sablon = 'reamintire_cotizatie'");
$blocuriReamintire = (string) $unu('SELECT blocks_json FROM automatizari_emailuri WHERE automatizare_id = :a ORDER BY id LIMIT 1', ['a' => $idReamintire]);
$verifica('șabloanele „Bun venit membru” și „Reamintire cotizație”: ciorne complete, cu reintrarea, butonul cu {{link_cotizatie}}', !in_array(false, $sabloaneCreate, true)
    && str_contains($blocuriReamintire, '{{link_cotizatie}}'), json_encode($sabloaneCreate));
$ed = $cerere('GET', '/admin/automatizari/' . $idReamintire, $jarAdmin);
$verifica('editorul: declanșatorii pe grupuri, categoriile de membru, reintrarea forțată, avertismentul plății (0 zile)', $ed['cod'] === 200
    && str_contains($ed['corp'], '"grup":"Membri"') && str_contains($ed['corp'], 'Membru titular test') && str_contains($ed['corp'], '"reintrare_mereu":["cotizatie_expira"')
    && str_contains($ed['corp'], '"plata_inainte_zile":0') && str_contains($ed['corp'], '"public":"serviciu"'));
$csrfEd2 = $jeton($ed['corp']);
$fluxNou = ['nume' => 'Reamintire salvată', 'declansator' => 'cotizatie_expirata', 'setari' => ['zile' => 9999, 'categorii' => ['x', (string) $catA]],
    'permite_reintrarea' => false, 'pasi' => json_decode(json_encode(Flux::arbore(Flux::pasi($db, $idReamintire))), true)];
$r = $cerere('POST', '/admin/automatizari/' . $idReamintire . '/salveaza', $jarAdmin, ['_csrf' => $csrfEd2, 'flux' => json_encode($fluxNou)]);
$salvata = Flux::citeste($db, $idReamintire);
$verifica('salvarea: setările curățate (365 de zile, doar categoria bună), reintrarea pusă oricum la cotizații', $r['cod'] === 200
    && $salvata['setari'] === ['zile' => 365, 'categorii' => [$catA]] && $salvata['permite_reintrarea'] === true, $r['corp'] . ' ' . json_encode($salvata['setari']));
$emailReamintire = (int) $unu('SELECT id FROM automatizari_emailuri WHERE automatizare_id = :a ORDER BY id LIMIT 1', ['a' => $idReamintire]);
$builder = $cerere('GET', '/admin/emails/builder?type=automatizare&id=' . $emailReamintire, $jarAdmin);
$verifica('builderul: codurile acestui flux (ale membrilor, fără cod de reducere)', $builder['cod'] === 200 && str_contains($builder['corp'], '{{data_expirarii}}')
    && !str_contains($builder['corp'], '{{cod_reducere_valoare}}'));
$listaDupa = $cerere('GET', '/admin/automatizari', $jarAdmin);
$verifica('lista: descrierile („Cotizația a expirat de 365 de zile”, „Cotizația expiră în 14 zile”, „(doar prima cotizație)”)',
    str_contains($listaDupa['corp'], 'Cotizația a expirat de 365 de zile') && str_contains($listaDupa['corp'], 'Cotizația expiră în 14 zile')
    && str_contains($listaDupa['corp'], 'Cotizație plătită (doar prima cotizație)'));
$aConditie = Flux::creeaza($db, 'Condiție fără categorie', 'cotizatie_platita', [], [['cheie' => 'p1', 'tip' => 'daca', 'setari' => ['conditie' => 'categorie_membru'], 'da' => [], 'nu' => []]]);
$verifica('„Dacă” cu „Categoria de membru este…” fără categorie: fluxul nu poate porni', in_array('Alege categoria în pasul „Dacă”.', Flux::schimbaStarea($db, $aConditie, 'activa'), true));

// ── K. Fără automatizări: nimic nu se mișcă ────────────────────────────────────────────────────────────────────────
$scrie('');
$scrie('== K. Fără automatizări (licența de tip vertij: membri, donații, conturi pornite; automatizari oprit)');
$numaraK = static fn (): array => array_map('intval', [$unu('SELECT COUNT(*) FROM automatizari_rulari'), $unu('SELECT COUNT(*) FROM automatizari_trimiteri'),
    $unu('SELECT COUNT(*) FROM automatizari_jurnal'), $unu('SELECT COUNT(*) FROM automatizari_opriri')]);
$aK = $automatizare('cotizatie_platita', ['si_gratuita' => true], $pasEmail, $emailFlux('K'));
$aKExpira = $automatizare('cotizatie_expira', ['zile' => 60], $pasEmail, $emailFlux('K expira'));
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
$raportK = $tura();
$licenta('toate');
Plugins::folosesteStari($stariToate);
$verifica('K: decizia, plata prin webhook, prelungirea și cronul cu automatizările oprite: 0 rânduri noi în rulări, trimiteri, jurnal, opriri',
    $rK['cod'] === 302 && $rKw['cod'] === 200 && $rKe['cod'] === 302 && $numaraK() === $inainteK && $raportK['rulari'] === 0
    && $unu('SELECT status FROM account_activations WHERE id = :id', ['id' => $acK]) === 'paid'
    && $unu("SELECT COUNT(*) FROM email_send_history WHERE email_type LIKE '%automatizare%'") === $tipuriInainteK, json_encode([$numaraK(), $inainteK, $raportK]));
$verifica('K: scanarea nu a rulat (setarea automatizari_scanare_servicii lipsește)', $unu("SELECT COUNT(*) FROM settings WHERE `key` = 'automatizari_scanare_servicii'") === '0');
Flux::schimbaStarea($db, $aK, 'oprita');
Flux::schimbaStarea($db, $aKExpira, 'oprita');
$opresteServerele();
Ceas::fixeaza(null);
