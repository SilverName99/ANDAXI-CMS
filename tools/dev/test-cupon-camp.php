<?php

declare(strict_types=1);

/**
 * Bifa „Arată câmpul de cupon pe site” din Cupoane (decembrie 2026, cerută de un magazin fără cupoane active; App\Support\Cupoane;
 * docs/PLUGINURI.md, „Cupoane”). Pornită implicit; debifată, câmpul de cupon dispare de pe site și codurile nu se mai aplică.
 *
 *   php tools/dev/test-cupon-camp.php                 # A–F, fără bază de date
 *   tools/dev/php.sh tools/dev/test-cupon-camp.php    # A–F și G, pe baza de test (doar citiri; scrierile din G într-o tranzacție
 *                                                     # anulată la sfârșit, cu setarea pusă la loc oricum)
 *
 * A. Regula: implicit pornită (Settings::DEFAULTS, setarea lipsă), „0” o oprește; campVizibil = pluginul „Cupoane” pornit și bifa
 *    pusă (pluginul care „se oprește” sau oprit ascunde câmpul oricum ar fi bifa); fără bază, ca până acum.
 * B. Coșul (views/site/cart.php), ambele locuri ale câmpului: sub produse și, cu cadouri în coș, în „Sumar comandă”. Pornită:
 *    pagina e octet cu octet cea de dinainte (aceeași cu regula de dinainte, pluginul pornit); oprită: fără câmp, octet cu octet
 *    ca pagina cu pluginul „Cupoane” care se oprește.
 * C. Checkout-ul (views/site/components/checkout-form.php): la fel.
 * D. Coșul plutitor (window.floatingCartConfig din views/layout.php): pornită, fără cheia faraCupon (configurația de dinainte);
 *    oprită, faraCupon = 1 și restul configurației neschimbat.
 * E. Cererile: POST /cos/cupon și POST /api/cart/coupon/apply refuzate cu mesajul (409 la API), niciun cod pus în coș;
 *    „Elimină cupon” merge; pluginul care se oprește are mesajul lui de dinainte; pornită, cererea trece de verificare.
 * F. Calculul (CheckoutCalculator::buildSummary): un cod rămas în sesiunea clientului nu mai e luat în seamă (nici reducere, nici
 *    eroare), cu bifa din setările date sau din bază; pornită, codul e verificat ca înainte.
 * G. Doar cu baza de test: DEMO10 (cuponul datelor demo) pe un produs adevărat: pornită, reducerea; oprită, sumarul e exact cel
 *    al coșului fără cod. Adminul (AdminController, în proces, într-o tranzacție anulată): bifa pe pagina Cupoane, salvarea cu
 *    jetonul (debifată / bifată), refuzul fără jeton, jurnalul de activitate, cache-ul de pagini golit; după salvare paginile
 *    (coșul, coșul plutitor) și cererea de aplicare citesc setarea din bază.
 *
 * Doar date inventate. Cod de ieșire 0 doar dacă totul a trecut.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
require $radacina . '/bootstrap.php';

use App\Http\Controllers\AdminController;
use App\Http\Controllers\SiteController;
use App\Support\Cart;
use App\Support\CheckoutCalculator;
use App\Support\Cupoane;
use App\Support\Database;
use App\Support\Flash;
use App\Support\Plugins;
use App\Support\ResponseCache;
use App\Support\Settings;
use App\Support\View;

// Ieșirea testului merge direct pe STDOUT (fwrite), nu prin echo: altfel PHP ar socoti antetele trimise, iar controllerele chemate în
// proces (E, G) n-ar mai putea pune codul HTTP al răspunsului (409 la API), pe care îl verificăm.
$scrie = static function (string $text): void {
    fwrite(STDOUT, $text);
};
$picate = 0;
$total = 0;
$verifica = static function (string $nume, bool $ok, string $detaliu = '') use (&$picate, &$total, $scrie): void {
    $total++;
    if ($ok) {
        $scrie('  ✓ ' . $nume . "\n");
        return;
    }
    $picate++;
    $scrie('  ✗ ' . $nume . ($detaliu !== '' ? ' — ' . $detaliu : '') . "\n");
};

// Pluginurile: magazinul și cupoanele pornite (restul oprite: calculul și paginile fără campanii, BBD, fidelitate…).
$pluginuri = static function (string $cupoane): void {
    Plugins::folosesteStari(['catalog' => 'pornit', 'magazin' => 'pornit', 'cupoane' => $cupoane]);
    Cupoane::uita();
};
$pluginuri('pornit');
$_SERVER['HTTP_HOST'] = 'exemplu.ro';
$_SERVER['REQUEST_METHOD'] = 'GET';

// Semnele câmpului de cupon dintr-o pagină a site-ului: formularul, butonul de scoatere, câmpul (un <input>; scriptul checkout-ului
// îl caută cu „input[name="coupon_code"]” și rămâne în pagină și fără câmp, ca la pluginul care se oprește).
$semneCamp = ['action="/cos/cupon"', 'formaction="/cos/cupon/sterge"'];
$areSemn = static function (string $html) use ($semneCamp): bool {
    foreach ($semneCamp as $semn) {
        if (str_contains($html, $semn)) {
            return true;
        }
    }
    return preg_match('/<input[^>]*name="coupon_code"/', $html) === 1;
};

// ---------------------------------------------------------------------------------------------------------------------
$scrie("\nA. Regula\n");
$verifica('implicit pornită: Settings::DEFAULTS are „cupon_camp_vizibil” = „1”', (Settings::all(null)[Cupoane::CHEIE] ?? null) === '1');
$verifica('bifa: lipsă, „1” și orice altceva = pusă; „0” (și cu spații) = scoasă',
    Cupoane::bifaPusa([]) && Cupoane::bifaPusa([Cupoane::CHEIE => '1']) && Cupoane::bifaPusa([Cupoane::CHEIE => 'da'])
    && !Cupoane::bifaPusa([Cupoane::CHEIE => '0']) && !Cupoane::bifaPusa([Cupoane::CHEIE => ' 0 ']));
$verifica('fără bază, fără rând: pusă (ca până acum)', Cupoane::bifaDinBaza(null));
$verifica('pluginul pornit, bifa pusă: câmpul pe site', Cupoane::campVizibil([Cupoane::CHEIE => '1']) && Cupoane::campVizibil(Settings::all(null)));
$verifica('pluginul pornit, bifa scoasă: fără câmp', !Cupoane::campVizibil([Cupoane::CHEIE => '0']));
$verifica('pluginul pornit, fără setări și fără bază: câmpul pe site', Cupoane::campVizibil());
$pluginuri('se_opreste');
$verifica('pluginul „se oprește”: fără câmp, oricum ar fi bifa', !Cupoane::campVizibil([Cupoane::CHEIE => '1']) && !Cupoane::campVizibil());
$pluginuri('oprit');
$verifica('pluginul oprit: fără câmp', !Cupoane::campVizibil([Cupoane::CHEIE => '1']));
$pluginuri('pornit');
Cupoane::folosesteBifa(false);
$verifica('bifa dată de test (folosesteBifa) trece peste setări', !Cupoane::campVizibil([Cupoane::CHEIE => '1']));
Cupoane::folosesteBifa(null);
$verifica('folosesteBifa(null): din nou setările', Cupoane::campVizibil([Cupoane::CHEIE => '1']) && !Cupoane::campVizibil([Cupoane::CHEIE => '0']));

// ---------------------------------------------------------------------------------------------------------------------
$scrie("\nB. Coșul (/cos)\n");
$sumar = [
    'lines' => [
        ['id' => 101, 'cart_item_key' => '101', 'name' => 'Produs de test A', 'price' => 50.0, 'quantity' => 1, 'line_total' => 50.0],
        ['id' => 102, 'cart_item_key' => '102', 'name' => 'Produs de test B', 'price' => 30.0, 'quantity' => 2, 'line_total' => 60.0],
    ],
    'subtotal' => 110.0, 'subtotal_without_vat' => 92.44, 'vat' => 17.56, 'discount' => 0.0, 'points_discount' => 0.0,
    'shipping' => 0.0, 'total' => 110.0, 'county' => 'Bucuresti', 'coupon' => null, 'coupon_error' => null,
];
$stareCadouri = ['baza' => 110.0, 'ales' => 0, 'mesaj' => null, 'jeton' => 'jeton-de-test', 'cadouri' => [
    ['id' => 7, 'nume' => 'Cadou de test', 'descriere' => 'Un cadou inventat.', 'prag' => 100.0, 'deblocat' => true, 'lipsa' => 0.0,
        'variante_stoc' => []],
]];
// Pagina coșului în cele trei stări: pornită (implicit), oprită, pluginul „se oprește” (fără bifă).
$cos = static function (?array $cadouri) use ($sumar): string {
    return View::fragment('site/cart', ['summary' => $sumar, 'quantityUi' => [], 'isLoggedIn' => false, 'stareCadouri' => $cadouri]);
};
$stari = static function (callable $randeaza) use ($pluginuri): array {
    $pluginuri('pornit');
    Cupoane::folosesteBifa(null);
    $implicit = $randeaza();
    Cupoane::folosesteBifa(true);
    $pusa = $randeaza();
    Cupoane::folosesteBifa(false);
    $scoasa = $randeaza();
    Cupoane::folosesteBifa(null);
    $pluginuri('se_opreste');
    $seOpreste = $randeaza();
    $pluginuri('pornit');
    return [$implicit, $pusa, $scoasa, $seOpreste];
};
[$implicit, $pusa, $scoasa, $seOpreste] = $stari(static fn (): string => $cos(null));
$verifica('pornită (implicit): câmpul „Cod cupon” sub produse, cu „Aplică” și „Elimină cupon”',
    $areSemn($implicit) && str_contains($implicit, 'placeholder="ex: BUNVENIT10"') && str_contains($implicit, 'Elimină cupon'));
$verifica('pornită: pagina octet cu octet aceeași cu regula de dinainte (pluginul pornit)', $implicit === $pusa);
$verifica('oprită: fără câmp, fără „ex: BUNVENIT10”', !$areSemn($scoasa) && !str_contains($scoasa, 'BUNVENIT10'));
$verifica('oprită: restul coșului rămâne (produsele, „Sumar comandă”)', str_contains($scoasa, 'Produs de test B') && str_contains($scoasa, 'Sumar comandă'));
$verifica('oprită = octet cu octet coșul cu pluginul „Cupoane” care se oprește', $scoasa === $seOpreste);
[$implicit, $pusa, $scoasa, $seOpreste] = $stari(static fn (): string => $cos($stareCadouri));
$verifica('cu cadouri, pornită: câmpul în „Sumar comandă” (id="cupon-sumar")', str_contains($implicit, 'id="cupon-sumar"') && $areSemn($implicit)
    && str_contains($implicit, 'Cadou de test'));
$verifica('cu cadouri, pornită: octet cu octet ca înainte', $implicit === $pusa);
$verifica('cu cadouri, oprită: fără câmp în sumar, cadourile rămân', !str_contains($scoasa, 'cupon-sumar') && !$areSemn($scoasa)
    && str_contains($scoasa, 'Cadou de test'));
$verifica('cu cadouri, oprită = octet cu octet pluginul care se oprește', $scoasa === $seOpreste);

// ---------------------------------------------------------------------------------------------------------------------
$scrie("\nC. Checkout-ul\n");
$checkout = static fn (): string => View::fragment('site/components/checkout-form', [
    'summary' => $sumar,
    'values' => ['billing_first_name' => 'Ion', 'billing_last_name' => 'Test', 'billing_email' => 'ion@exemplu.ro', 'payment_method' => 'cod'],
    'cardMethods' => [],
    'isLoggedIn' => false,
    'antiBot' => ['token' => 'token-de-test', 'rendered_at' => 1],
    'previewMode' => false,
    'checkoutInstanceId' => 'checkout-test',
]);
[$implicit, $pusa, $scoasa, $seOpreste] = $stari($checkout);
$verifica('pornită (implicit): câmpul de cupon în rezumat', str_contains($implicit, '<form class="bv-checkout-v3__coupon-form"') && $areSemn($implicit));
$verifica('pornită: octet cu octet ca înainte', $implicit === $pusa);
$verifica('oprită: fără câmp (nici caseta lui)', !str_contains($scoasa, '<form class="bv-checkout-v3__coupon-form"') && !$areSemn($scoasa)
    && !str_contains($scoasa, '<div class="bv-checkout-v3__coupon">'));
$verifica('oprită: restul formularului rămâne', str_contains($scoasa, 'Produs de test A') && str_contains($scoasa, 'checkout-test'));
$verifica('oprită = octet cu octet checkout-ul cu pluginul care se oprește', $scoasa === $seOpreste);

// ---------------------------------------------------------------------------------------------------------------------
$scrie("\nD. Coșul plutitor (configurația din fiecare pagină)\n");
$configPlutitor = static function () use ($sumar): ?array {
    $_SERVER['REQUEST_URI'] = '/despre-noi';
    ob_start();
    View::render('site/cart', ['title' => 'Coș', 'summary' => $sumar, 'quantityUi' => []]);
    $html = (string) ob_get_clean();
    if (preg_match('/window\.floatingCartConfig = (\{.*?\});\n/', $html, $m) !== 1) {
        return null;
    }
    $config = json_decode($m[1], true);
    return is_array($config) ? $config : null;
};
[$implicit, $pusa, $scoasa, $seOpreste] = $stari($configPlutitor);
$verifica('configurația e în pagină', is_array($implicit) && is_array($scoasa), var_export($implicit, true));
$verifica('pornită (implicit): fără cheia faraCupon (configurația de dinainte)', is_array($implicit) && !array_key_exists('faraCupon', $implicit)
    && $implicit === $pusa);
$verifica('oprită: faraCupon = 1 (coșul plutitor ascunde câmpul: floating-cart.js, couponWrap.hidden)',
    is_array($scoasa) && ($scoasa['faraCupon'] ?? null) === 1);
$faraCheie = is_array($scoasa) ? array_diff_key($scoasa, ['faraCupon' => 1]) : null;
$verifica('oprită: restul configurației neschimbat; la fel ca pluginul care se oprește', $faraCheie === $implicit && $scoasa === $seOpreste);
$js = (string) file_get_contents($radacina . '/public/assets/js/floating-cart.js');
$verifica('floating-cart.js citește faraCupon și ascunde caseta cuponului', str_contains($js, 'faraCupon: toBool01(cfg.faraCupon, false)')
    && str_contains($js, 'couponWrap.hidden = config.faraCupon;'));

// ---------------------------------------------------------------------------------------------------------------------
$scrie("\nE. Cererile de aplicare\n");
$site = new SiteController();
$cerereCos = static function (array $post) use ($site): ?string {
    $_POST = $post;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    unset($_SESSION['flash']);
    $site->cartApplyCoupon();
    $_POST = [];
    return Flash::get('error') ?? Flash::get('success');
};
$cerereApi = static function (array $post) use ($site): array {
    $_POST = $post;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    http_response_code(200);
    ob_start();
    $site->cartApplyCouponApi();
    $corp = (string) ob_get_clean();
    $_POST = [];
    return [(int) http_response_code(), json_decode($corp, true)];
};
Cart::clear();
Cupoane::folosesteBifa(false);
$mesaj = $cerereCos(['coupon_code' => 'DEMO10', 'redirect_to' => '/cos']);
$verifica('oprită: POST /cos/cupon refuzat cu „' . Cupoane::MESAJ_ASCUNS . '”, niciun cod în coș', $mesaj === Cupoane::MESAJ_ASCUNS && Cart::coupon() === null,
    (string) $mesaj);
[$cod, $json] = $cerereApi(['coupon_code' => 'DEMO10']);
$verifica('oprită: POST /api/cart/coupon/apply refuzat (409, ok=false, mesajul), niciun cod în coș',
    $cod === 409 && is_array($json) && ($json['ok'] ?? null) === false && ($json['message'] ?? '') === Cupoane::MESAJ_ASCUNS && Cart::coupon() === null,
    $cod . ' ' . json_encode($json, JSON_UNESCAPED_UNICODE));
$_SESSION['cart']['coupon'] = 'DEMO10';
unset($_SESSION['flash']);
$site->cartClearCoupon();
$verifica('oprită: „Elimină cupon” scoate un cod rămas în coș', Cart::coupon() === null && Flash::get('success') === 'Cupon eliminat.');
$pluginuri('se_opreste');
Cupoane::folosesteBifa(null);
$mesaj = $cerereCos(['coupon_code' => 'DEMO10']);
$verifica('pluginul „se oprește”: mesajul lui de dinainte („Cupoanele nu mai pot fi folosite.”)', $mesaj === 'Cupoanele nu mai pot fi folosite.', (string) $mesaj);
$pluginuri('pornit');
Cupoane::folosesteBifa(true);
$mesaj = $cerereCos(['coupon_code' => '']);
$verifica('pornită: cererea trece de verificare (un cod gol: „Introdu un cod de cupon.”, ca înainte)', $mesaj === 'Introdu un cod de cupon.', (string) $mesaj);
[$cod, $json] = $cerereApi(['coupon_code' => '']);
$verifica('pornită: la fel la API (422, „Introdu un cod de cupon.”)', $cod === 422 && ($json['message'] ?? '') === 'Introdu un cod de cupon.',
    $cod . ' ' . json_encode($json, JSON_UNESCAPED_UNICODE));
Cupoane::folosesteBifa(null);

// ---------------------------------------------------------------------------------------------------------------------
$scrie("\nF. Calculul: un cod rămas în sesiune\n");
Cart::clear();
Cart::add(101, 1);
Cart::applyCoupon('DEMO10');
$sumarCalcul = static fn (array $setari): array => CheckoutCalculator::buildSummary(null, $setari);
$pornit = $sumarCalcul(Settings::all(null));
$verifica('pornită: codul din sesiune e verificat (fără bază: „Cupon invalid sau inactiv.”, ca înainte)',
    ($pornit['coupon_error'] ?? null) === 'Cupon invalid sau inactiv.', json_encode($pornit['coupon_error'] ?? null));
$oprit = $sumarCalcul([Cupoane::CHEIE => '0'] + Settings::all(null));
$verifica('oprită (din setările date): codul nu e luat în seamă (fără cupon, fără eroare, fără reducere)',
    array_key_exists('coupon', $oprit) && $oprit['coupon'] === null
    && array_key_exists('coupon_error', $oprit) && $oprit['coupon_error'] === null && (float) ($oprit['discount'] ?? 1) === 0.0);
Cupoane::folosesteBifa(false);
$oprit2 = $sumarCalcul(Settings::all(null));
Cupoane::folosesteBifa(null);
$verifica('oprită (fără cheie în setări: bifa din bază) la fel', array_key_exists('coupon', $oprit2) && $oprit2['coupon'] === null
    && array_key_exists('coupon_error', $oprit2) && $oprit2['coupon_error'] === null);
$verifica('codul rămâne în sesiune (bifa pusă la loc îl verifică din nou)', Cart::coupon() === 'DEMO10');
Cart::clear();

// ---------------------------------------------------------------------------------------------------------------------
$scrie("\nG. Cu baza de test\n");
$config = require $radacina . '/config/app.php';
$db = Database::connection((array) ($config['db'] ?? []));
if (!$db instanceof PDO) {
    $scrie("  SĂRIT: fără bază (rulează cu tools/dev/php.sh pentru partea G)\n");
} else {
    $randSetare = static function () use ($db): ?string {
        $stmt = $db->prepare('SELECT `value` FROM settings WHERE `key` = :k LIMIT 1');
        $stmt->execute(['k' => Cupoane::CHEIE]);
        $v = $stmt->fetchColumn();
        return is_string($v) ? $v : null;
    };
    $setareInitiala = $randSetare();
    $verifica('bifaDinBaza = setarea din baza de test (' . ($setareInitiala ?? 'lipsă') . ')',
        Cupoane::bifaDinBaza($db) === Cupoane::bifaPusa([Cupoane::CHEIE => $setareInitiala ?? '1']));

    // Calculul cu DEMO10 pe un produs adevărat (doar citiri; setările date direct).
    $cupon = $db->query("SELECT code, type, value FROM coupons WHERE code = 'DEMO10' AND is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $idProdus = (int) $db->query('SELECT id FROM products WHERE deleted_at IS NULL AND is_active = 1 AND price > 20 ORDER BY id LIMIT 1')->fetchColumn();
    if (!is_array($cupon) || $idProdus <= 0) {
        $verifica('datele demo: DEMO10 activ și un produs activ', false, 'rulează tools/dev/instaleaza.sh');
    } else {
        $setari = Settings::all($db);
        Cart::clear();
        Cart::add($idProdus, 2);
        $faraCod = CheckoutCalculator::buildSummary($db, $setari);
        Cart::applyCoupon('DEMO10');
        $cuBifa = CheckoutCalculator::buildSummary($db, [Cupoane::CHEIE => '1'] + $setari);
        $faraBifa = CheckoutCalculator::buildSummary($db, [Cupoane::CHEIE => '0'] + $setari);
        $verifica('pornită: DEMO10 dă reducerea (' . number_format((float) ($cuBifa['discount'] ?? 0), 2) . ' lei)',
            (float) ($cuBifa['discount'] ?? 0) > 0 && ($cuBifa['coupon']['code'] ?? '') === 'DEMO10' && ($cuBifa['coupon_error'] ?? null) === null);
        $verifica('oprită: sumarul e exact cel al coșului fără cod (totaluri, linii, transport)', $faraBifa === $faraCod,
            'total ' . ($faraBifa['total'] ?? '?') . ' față de ' . ($faraCod['total'] ?? '?'));
        Cart::clear();
    }

    // Adminul și paginile, într-o tranzacție anulată la sfârșit (setarea pusă la loc oricum, în finally).
    $idAdmin = (int) $db->query('SELECT id FROM admins ORDER BY id LIMIT 1')->fetchColumn();
    $jurnal = static function () use ($db): int {
        return (int) $db->query("SELECT COUNT(*) FROM admin_activity_log WHERE action = 'cupon_camp_vizibil_salvat'")->fetchColumn();
    };
    $jurnalInitial = $jurnal();
    $sesiuneInainte = $_SESSION;
    $db->beginTransaction();
    try {
        $_SESSION['admin_id'] = $idAdmin;
        $_SESSION['admin_last_seen'] = time();
        $_SESSION['admin_roles'] = ['general'];
        $_SESSION['admin_role'] = 'general';
        $admin = new AdminController();
        $salveaza = static function (array $post) use ($admin): ?string {
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_SERVER['REQUEST_URI'] = '/admin/coupons';
            $_POST = $post;
            unset($_SESSION['flash']);
            $admin->couponsSave();
            $_POST = [];
            return Flash::get('error') ?? Flash::get('success');
        };
        $paginaAdmin = static function () use ($admin): string {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/admin/coupons';
            ob_start();
            $admin->coupons();
            return (string) ob_get_clean();
        };
        $bifa = static function (string $html): ?bool {
            if (preg_match('#<input type="checkbox" name="cupon_camp_vizibil" value="1"( checked)? style#', $html, $m) !== 1) {
                return null;
            }
            return ($m[1] ?? '') !== '';
        };
        $jeton = \App\Support\AdminCsrf::token();

        $html = $paginaAdmin();
        $verifica('pagina Cupoane: secțiunea „Câmpul de cupon pe site”, cu bifa, jetonul și nota despre automatizări / newslettere',
            str_contains($html, 'Câmpul de cupon pe site') && str_contains($html, 'Arată câmpul de cupon pe site')
            && str_contains($html, 'name="action" value="camp_cupon"') && str_contains($html, 'name="_csrf"')
            && str_contains($html, 'nici codurile trimise de automatizări sau în newslettere nu se pot folosi'));
        $verifica('bifa arată setarea de acum', $bifa($html) === Cupoane::bifaPusa(Settings::all($db)));

        // Cache-ul de pagini: o pagină ținută (inventată) trebuie să plece la salvare (coșul plutitor e în fiecare pagină).
        $dosarCache = ResponseCache::cacheDirectory();
        @mkdir($dosarCache, 0775, true);
        $paginaTinuta = $dosarCache . '/' . sha1('test-cupon-camp');
        file_put_contents($paginaTinuta . '.json', '{"path":"/despre-noi"}');
        file_put_contents($paginaTinuta . '.html', '<p>pagină ținută de test</p>');
        $inainte = $jurnal();

        $mesaj = $salveaza(['action' => 'camp_cupon', '_csrf' => $jeton]);
        $verifica('salvată debifată: setarea „0”, mesajul pentru birou', $randSetare() === '0' && is_string($mesaj)
            && str_contains($mesaj, 'Câmpul de cupon e ascuns pe site'), (string) $mesaj);
        $verifica('jurnalul de activitate: „cupon_camp_vizibil_salvat”', $jurnal() === $inainte + 1);
        $verifica('cache-ul de pagini golit la salvare', !is_file($paginaTinuta . '.json') && !is_file($paginaTinuta . '.html'));
        $verifica('pagina Cupoane: bifa scoasă', $bifa($paginaAdmin()) === false);

        // Paginile site-ului citesc acum setarea din bază (aceeași conexiune, în tranzacție).
        $config = $configPlutitor();
        $verifica('coșul plutitor: faraCupon = 1 (din setările paginii)', is_array($config) && ($config['faraCupon'] ?? null) === 1);
        $verifica('coșul: fără câmp', !$areSemn($cos(null)) && !$areSemn($cos($stareCadouri)));
        $verifica('checkout-ul: fără câmp', !$areSemn($checkout()));
        Cart::clear();
        $mesaj = $cerereCos(['coupon_code' => 'DEMO10']);
        $verifica('POST /cos/cupon refuzat, din setarea din bază', $mesaj === Cupoane::MESAJ_ASCUNS && Cart::coupon() === null, (string) $mesaj);

        $mesaj = $salveaza(['action' => 'camp_cupon', Cupoane::CHEIE => '1']);
        $verifica('fără jetonul formularului: refuzat, setarea neschimbată', $randSetare() === '0' && is_string($mesaj)
            && str_contains($mesaj, 'Reîncarcă pagina'), (string) $mesaj);

        $mesaj = $salveaza(['action' => 'camp_cupon', '_csrf' => $jeton, Cupoane::CHEIE => '1']);
        $verifica('salvată bifată: setarea „1”, mesajul', $randSetare() === '1' && is_string($mesaj)
            && str_contains($mesaj, 'se arată din nou'), (string) $mesaj);
        $verifica('pagina Cupoane: bifa pusă', $bifa($paginaAdmin()) === true);
        $config = $configPlutitor();
        $verifica('coșul plutitor fără faraCupon, coșul și checkout-ul cu câmpul', is_array($config) && !array_key_exists('faraCupon', $config)
            && $areSemn($cos(null)) && $areSemn($checkout()));
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $_SESSION = $sesiuneInainte;
        $_POST = [];
        Cupoane::uita();
        // Oricum (o instrucțiune de schemă ar fi încheiat tranzacția): setarea exact cum era.
        if ($randSetare() !== $setareInitiala) {
            if ($setareInitiala === null) {
                $db->prepare('DELETE FROM settings WHERE `key` = :k')->execute(['k' => Cupoane::CHEIE]);
            } else {
                Settings::save($db, [Cupoane::CHEIE => $setareInitiala]);
            }
        }
    }
    $verifica('baza de test: setarea ca la început (' . ($setareInitiala ?? 'lipsă') . '), jurnalul fără rânduri de test',
        $randSetare() === $setareInitiala && $jurnal() === $jurnalInitial);
}

$scrie("\n" . ($picate === 0
    ? "TOTUL E ÎN REGULĂ — $total verificări: câmpul de cupon se ascunde și se arată din Cupoane."
    : "$picate din $total verificări au picat (vezi ✗ mai sus).") . "\n");
exit($picate === 0 ? 0 : 1);
