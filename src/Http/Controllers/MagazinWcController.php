<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\CadruCapturat;
use App\Support\CustomerAuth;
use App\Support\DateEvenimente\Alegere;
use App\Support\GardaOrigine;
use App\Support\LimitaCereri;
use App\Support\MagazinWc\Cadru;
use App\Support\MagazinWc\Checkout;
use App\Support\MagazinWc\Comenzi;
use App\Support\MagazinWc\Cos;
use App\Support\MagazinWc\Cupon;
use App\Support\MagazinWc\Jeton;
use App\Support\MagazinWc\Notificari;
use App\Support\MagazinWc\PlataStripe;
use App\Support\MagazinWc\Plutitor;
use App\Support\MagazinWc\Pret;
use App\Support\MagazinWc\Produse;
use App\Support\MagazinWc\RandareCos;
use App\Support\MagazinWc\Setari;
use App\Support\SesiuneLaNevoie;
use App\Support\Tema;
use App\Support\Urmarire;
use App\Support\WpCompat;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Magazinul în forma WooCommerce (mutarea unui site WooCommerce pe drumul capturat; docs/MAGAZIN-WC.md): pagina produsului și
 * adăugarea în coș fără JavaScript, coșul, checkout-ul, comanda primită și plata unei comenzi, cererile `/api/wc/*` ale
 * scripturilor din pagină și cheile WooCommerce de pe `/` (`?add-to-cart=`, `?wc-api=`; CompatWp\Interogari).
 *
 * Rutele lui (src/Http/rute.php) sunt condiționate de `wp-compat.json` → `magazin_wc` (Router::CONDITII): pe orice alt site nu
 * se potrivesc deloc. Pista A le-a înregistrat o dată, cu proprietarii lor; fiecare metodă e a pistei scrise în dreptul ei și
 * răspunde 404 până când pista e construită (PistaNeconstruita).
 */
final class MagazinWcController
{
    use PistaNeconstruita;
    use Comun;

    /** `GET /product/{slug}`: pagina produsului din documentul ei capturat (pista G); fără document, 404-ul site-ului. */
    public function produs(array $params): void
    {
        $db = $this->db();
        $doc = $db instanceof PDO ? $this->documentProdus($db, (string) ($params['slug'] ?? '')) : null;
        if ($doc === null) {
            $this->paginaNeconstruita();
            return;
        }
        CadruCapturat::raspunde($db, $doc, $this->cerere(), 200);
    }

    /**
     * `POST /product/{slug}`: adăugarea în coș fără JavaScript (formularul `form.cart`, pista G). Ca WooCommerce: după o adăugare
     * reușită, 302 la coș (cu `redirect_dupa_adaugare`, ca pe site-ul capturat) sau înapoi la produs. Refuzată (stoc, produs care
     * nu se poate cumpăra, un produs-eveniment fără o dată viitoare aleasă, pista K): 302 la coș, unde se arată eroarea (pagina
     * produsului stă în cache, fără notificări; WooCommerce arată eroarea pe pagina produsului).
     */
    public function produsAdauga(array $params): void
    {
        $db = $this->db();
        $doc = $db instanceof PDO ? $this->documentProdus($db, (string) ($params['slug'] ?? '')) : null;
        if ($doc === null || $this->origineStraina()) {
            $this->paginaNeconstruita();
            return;
        }
        $id = (int) ($_POST['add-to-cart'] ?? 0);
        $cant = (int) ($_POST['quantity'] ?? 1);
        if ($this->adaugaCuNotificare($db, $id, $cant, self::dataAleasa($_POST[Alegere::CAMP] ?? null))) {
            $this->redirect(Setari::get($db, 'redirect_dupa_adaugare') ? (string) Setari::get($db, 'pagina_cos') : $this->caleCerere());
            return;
        }
        $this->redirect((string) Setari::get($db, 'pagina_cos'));
    }

    /**
     * `GET /cos`: pagina coșului din documentul ei capturat, cu regiunile lui (pista G). Înainte, legăturile WooCommerce ale paginii:
     * `?remove_item=<cheie>&_wpnonce=` (eliminarea, cu „Anulezi?”), `?undo_item=` (restaurarea), `?remove_coupon=` (cuponul scos),
     * fiecare urmată de 302 la coș.
     */
    public function cos(): void
    {
        $db = $this->db();
        $doc = $db instanceof PDO ? $this->documentPagina($db, (string) Setari::get($db, 'pagina_cos')) : null;
        if ($doc === null) {
            $this->paginaNeconstruita();
            return;
        }
        SesiuneLaNevoie::porneste();
        $cos = Cos::din();
        $catre = null;
        if (is_string($_GET['remove_item'] ?? null) && preg_match('/^[a-f0-9]{32}$/', $_GET['remove_item']) === 1) {
            if (Jeton::verificaWp('woocommerce-cart', $_GET['_wpnonce'] ?? null) && ($r = Cos::elimina($cos, $_GET['remove_item'])) !== null) {
                // Ca WC_Form_Handler::update_cart_action: numele produsului (get_name), „Anulezi?” doar dacă produsul se poate pune la
                // loc (pe stoc, cu destul stoc), adresa ca esc_url (`&#038;`).
                $p = Produse::dupaWc($db, (int) $r['id']);
                $max = $p !== null ? Produse::maxim($p) : null;
                $poateReveni = $p !== null && Produse::peStoc($p) && ($max === null || (int) $r['cant'] <= $max);
                Notificari::adauga($cos, 'success', '&bdquo;' . Pret::e((string) ($p['name'] ?? '')) . '&rdquo; a fost eliminat.' . ($poateReveni ? ' <a href="'
                    . Pret::e((string) Setari::get($db, 'pagina_cos')) . '?undo_item=' . $_GET['remove_item'] . '&#038;_wpnonce=' . Jeton::wp('woocommerce-cart')
                    . '" class="restore-item">Anulezi?</a>' : ''));
            }
            $catre = (string) Setari::get($db, 'pagina_cos');
        } elseif (is_string($_GET['undo_item'] ?? null) && preg_match('/^[a-f0-9]{32}$/', $_GET['undo_item']) === 1) {
            if (Jeton::verificaWp('woocommerce-cart', $_GET['_wpnonce'] ?? null)) {
                Cos::restaureaza($cos, $_GET['undo_item']);
            }
            $catre = (string) Setari::get($db, 'pagina_cos');
        } elseif (is_string($_GET['remove_coupon'] ?? null) && $_GET['remove_coupon'] !== '') {
            $cos['cupoane'] = array_values(array_filter($cos['cupoane'], static fn (string $c): bool => mb_strtolower($c) !== mb_strtolower((string) $_GET['remove_coupon'])));
            Notificari::adauga($cos, 'success', 'Codul cuponului a fost înlăturat cu succes.');
            $catre = (string) Setari::get($db, 'pagina_cos');
        }
        if ($catre !== null) {
            Cos::salveaza($cos);
            $this->redirect($catre);
            return;
        }
        $vedere = $this->vedereCos($db, $cos);
        Cos::salveaza($cos);
        RandareCos::pregateste($vedere);
        // Pista F: evenimentele magazinului din sesiune (o adăugare fără JavaScript, de pe o adresă `?add-to-cart=`), pe pagina coșului (fără cache).
        CadruCapturat::raspunde($db, $doc, $this->cerere() + ['urmarire_evenimente' => Urmarire::iaEvenimente()], 200, null, true);
        RandareCos::pregateste(null);
    }

    /**
     * `POST /cos`: formularul coșului fără JavaScript (pista G): „Aplică cuponul” sau „Actualizează coșul” (cantitățile; 0 = scos),
     * cu nonce-ul formularului; apoi 302 la coș, ca WooCommerce. Fără pagina coșului capturată, 404-ul site-ului (ca GET).
     */
    public function cosTrimis(): void
    {
        $db = $this->db();
        if (!$db instanceof PDO || $this->documentPagina($db, (string) Setari::get($db, 'pagina_cos')) === null || $this->origineStraina()) {
            $this->paginaNeconstruita();
            return;
        }
        SesiuneLaNevoie::porneste();
        $cos = Cos::din();
        $catreCos = (string) Setari::get($db, 'pagina_cos');
        if (!Jeton::verificaWp('woocommerce-cart', $_POST['woocommerce-cart-nonce'] ?? null)) {
            Notificari::adauga($cos, 'error', 'Sesiunea ta a expirat. Te rog încearcă din nou.');
            Cos::salveaza($cos);
            $this->redirect($catreCos);
            return;
        }
        if (isset($_POST['apply_coupon']) && is_string($_POST['coupon_code'] ?? null) && trim($_POST['coupon_code']) !== '') {
            $this->aplicaCupon($db, $cos, (string) $_POST['coupon_code']);
        } else {
            $actualizat = false;
            foreach (is_array($_POST['cart'] ?? null) ? $_POST['cart'] : [] as $cheie => $r) {
                if (is_string($cheie) && is_array($r) && isset($r['qty']) && isset($cos['randuri'][$cheie]) && (int) $r['qty'] !== (int) $cos['randuri'][$cheie]['cant']) {
                    [$ok, $mesaj] = Cos::cantitate($db, $cos, $cheie, max(0, (int) $r['qty']));
                    $ok ? $actualizat = true : Notificari::adauga($cos, 'error', $mesaj);
                }
            }
            if (isset($_POST['proceed'])) {
                Cos::salveaza($cos);
                $this->redirect((string) Setari::get($db, 'pagina_checkout'));
                return;
            }
            if ($actualizat) {
                Notificari::adauga($cos, 'success', 'Coș actualizat.');
            }
        }
        Cos::salveaza($cos);
        $this->redirect($catreCos);
    }

    /**
     * `GET /checkout`: finalizarea comenzii (pista L), pagina nouă în forma checkout-ului CMS-ului, în cadrul paginii capturate a
     * contului (Cadru, RandareCont): coșul pistei G cu totalurile lui, formularul de facturare (cu valorile trimise înainte, ale contului
     * sau goale), mesajele. Cu coșul gol, la coș (ca WooCommerce). Fără documentul contului, 404-ul site-ului.
     */
    public function checkout(): void
    {
        $db = $this->db();
        if (!$db instanceof PDO || Cadru::document($db) === null) {
            $this->paginaNeconstruita();
            return;
        }
        SesiuneLaNevoie::porneste();
        $cos = Cos::din();
        $contId = CustomerAuth::id();
        $l = Cos::linii($db, $cos);
        $t = Cos::totaluri($db, $cos, $l['linii'], $contId);
        foreach (array_merge($l['scoase'], $t['scoase']) as $m) {
            Notificari::adauga($cos, 'error', $m);
        }
        if ($l['linii'] === []) {
            // O plasare refuzată pentru că rândurile au ieșit din coș (pista K: data aleasă nu mai e disponibilă) aduce aici: mesajele
            // ei de eroare se arată în coșul gol, nu la o finalizare viitoare.
            foreach (Cadru::mesaje() as [$fel, $text]) {
                if ($fel === 'eroare') {
                    Notificari::adauga($cos, 'error', htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
                } else {
                    Cadru::mesaj($fel, $text);
                }
            }
            Cos::salveaza($cos);
            $this->redirect((string) Setari::get($db, 'pagina_cos'));
            return;
        }
        $mesaje = array_merge(Cadru::dinNotificari($cos), Cadru::mesaje());
        Cos::salveaza($cos);
        $optin = json_decode((string) (\App\Support\Settings::all($db)['mailpoet_optin_checkout'] ?? ''), true);
        $newsletter = WpCompat::mailpoet() && is_array($optin) && ($optin['activ'] ?? false) === true
            ? (trim((string) ($optin['eticheta'] ?? '')) !== '' ? trim((string) $optin['eticheta']) : 'Vreau să primesc noutăți pe email') : null;
        $vechi = session_status() === PHP_SESSION_ACTIVE && is_array($_SESSION['wc_checkout_bife'] ?? null) ? $_SESSION['wc_checkout_bife'] : [];
        unset($_SESSION['wc_checkout_bife']);
        $s = Setari::toate($db);
        Cadru::raspunde($db, ['sablon' => 'checkout', 'titlu' => 'Finalizare comandă',
            'clase' => ['scoate' => ['woocommerce-account'], 'adauga' => array_merge(['woocommerce-checkout'], $contId !== null ? ['logged-in'] : [])],
            'date' => ['db' => $db, 'v' => Checkout::valoriInitiale($db, $contId), 'erori' => Cadru::iaEroriCampuri(), 'mesaje' => $mesaje, 'linii' => $l['linii'],
                't' => $t, 'o' => ['jeton' => Jeton::wp('checkout'), 'logat' => $contId !== null, 'contNou' => !empty($vechi['cont_nou']),
                    'newsletterBifat' => !empty($vechi['newsletter']), 'paginaCont' => (string) $s['pagina_cont'], 'paginaCos' => (string) $s['pagina_cos'],
                    'termeni' => (string) $s['pagina_termeni'], 'confidentialitate' => (string) $s['pagina_confidentialitate'], 'newsletter' => $newsletter,
                    'cupoane' => (bool) $s['cupoane']]]]);
    }

    /**
     * `GET /checkout/order-received/{comanda}?key=…`: pagina de mulțumire (pista L), după cheia comenzii și numărul ei (al comenzii, sau
     * id-ul WooCommerce al uneia importate). Întreagă pentru sesiunea care a plasat-o și pentru contul ei; altfel fără date personale.
     * O cheie greșită: 404.
     */
    public function comandaPrimita(array $params): void
    {
        $db = $this->db();
        $c = $db instanceof PDO ? Comenzi::dupaCheie($db, (string) ($_GET['key'] ?? '')) : null;
        if (!$db instanceof PDO || $c === null || !Comenzi::areNumarul($c, rawurldecode((string) ($params['comanda'] ?? '')))) {
            $this->paginaNeconstruita();
            return;
        }
        SesiuneLaNevoie::porneste();
        // Întoarcerea din Stripe (pista H): sesiunea din adresă, dacă e chiar sesiunea ținută pe comandă, plătită, o confirmă (o
        // singură dată; webhook-ul o confirmă oricum). Plata e a sesiunii, nu a adresei: se citește de la Stripe, cu cheia secretă; o
        // altă valoare din adresă nu ajunge la Stripe.
        $sesiune = (string) ($_GET['session_id'] ?? '');
        $tinuta = (string) ($c['stripe_session_id'] ?? '');
        if (preg_match('/^cs_[A-Za-z0-9_]{8,250}$/', $sesiune) === 1 && $tinuta !== '' && hash_equals($tinuta, $sesiune) && Comenzi::dePlata($c)
            && PlataStripe::configurata($db)) {
            try {
                $s = \App\Support\StripeGateway::retrieveCheckoutSession(PlataStripe::chei($db)['secreta'], $sesiune);
                $confirmata = PlataStripe::confirma($db, $s, 'intoarcere');
                if ($confirmata !== null && (int) $confirmata['id'] === (int) $c['id']) {
                    $c = $confirmata;
                }
            } catch (Throwable $e) {
                error_log('ANDAXI-CMS: întoarcerea din Stripe a comenzii ' . $c['order_number'] . ': ' . $e->getMessage());
            }
        }
        $contId = CustomerAuth::id();
        $intreaga = Comenzi::aSesiunii(session_status() === PHP_SESSION_ACTIVE ? $_SESSION : [], (int) $c['id'])
            || ($contId !== null && (int) ($c['user_id'] ?? 0) === $contId);
        // Pista F: evenimentul „purchase” (ca Site Kit pe pagina de mulțumire), o dată pe comandă și browser, doar pentru cine a
        // plasat-o și doar plătită; pleacă după acordul pentru cookie-uri (urmarire.js).
        if ($intreaga && (string) ($c['payment_status'] ?? '') === 'paid') {
            $this->evenimentCumparare($db, $c);
        }
        $ok = Cadru::raspunde($db, ['sablon' => 'comanda-primita', 'titlu' => 'Comanda a fost primită',
            'clase' => ['scoate' => ['woocommerce-account'], 'adauga' => array_merge(['woocommerce-checkout', 'woocommerce-order-received'], $contId !== null ? ['logged-in'] : [])],
            'date' => ['db' => $db, 'comanda' => $c, 'liniiComanda' => $intreaga ? Comenzi::linii($db, (int) $c['id']) : [], 'intreaga' => $intreaga,
                'logat' => $contId !== null && (int) ($c['user_id'] ?? 0) === $contId, 'paginaCont' => (string) Setari::get($db, 'pagina_cont')]]);
        if (!$ok) {
            $this->paginaNeconstruita();
        }
    }

    /**
     * `GET /checkout/order-pay/{comanda}?pay_for_order=true&key=…`: plata unei comenzi (pista L): rezumatul și locul plății, pe care
     * îl umple pista H. Doar o comandă care încă așteaptă plata; una plătită (sau anulată) duce la pagina ei de mulțumire. Comanda unui
     * cont: doar contul ei (fără logare, la intrare; alt cont: 404). Una fără cont: oricine are linkul o poate plăti, dar detaliile ei
     * (adresa, emailul, produsele) le vede doar sesiunea care a plasat-o.
     */
    public function comandaPlata(array $params): void
    {
        $db = $this->db();
        $c = $db instanceof PDO ? Comenzi::dupaCheie($db, (string) ($_GET['key'] ?? '')) : null;
        if (!$db instanceof PDO || $c === null || !Comenzi::areNumarul($c, rawurldecode((string) ($params['comanda'] ?? '')))) {
            $this->paginaNeconstruita();
            return;
        }
        SesiuneLaNevoie::porneste();
        if (!Comenzi::dePlata($c)) {
            $this->redirect(Comenzi::adresaPrimita($db, $c));
            return;
        }
        $contId = CustomerAuth::id();
        $alCui = (int) ($c['user_id'] ?? 0);
        $intreaga = ($contId !== null && $alCui === $contId) || Comenzi::aSesiunii(session_status() === PHP_SESSION_ACTIVE ? $_SESSION : [], (int) $c['id']);
        if (!$intreaga && $alCui > 0) {
            // Comanda unui cont: doar contul ei o plătește (ca WooCommerce); fără logare, la intrare; alt cont: 404.
            if ($contId === null) {
                Cadru::mesaj('info', 'Intră în cont ca să plătești comanda ' . $c['order_number'] . '.');
                $this->redirect((string) Setari::get($db, 'pagina_cont'));
                return;
            }
            $this->paginaNeconstruita();
            return;
        }
        // O comandă fără cont, cerută din alt browser (cu linkul): se poate plăti, dar fără datele ei personale (doar numărul și suma).
        $ok = Cadru::raspunde($db, ['sablon' => 'comanda-plata', 'titlu' => 'Plata comenzii',
            'clase' => ['scoate' => ['woocommerce-account'], 'adauga' => array_merge(['woocommerce-checkout', 'woocommerce-order-pay'], $contId !== null ? ['logged-in'] : [])],
            'date' => ['db' => $db, 'comanda' => $c, 'liniiComanda' => $intreaga ? Comenzi::linii($db, (int) $c['id']) : [], 'intreaga' => $intreaga,
                'plata' => PlataStripe::configurata($db) ? \App\Support\MagazinWc\RandareCont::randeazaSablon('plata-stripe', [
                    'comanda' => $c, 'jeton' => Jeton::wp('plata'), 'cheie' => PlataStripe::chei($db)['publica'],
                ]) : '',
                'mesaje' => Cadru::mesaje()]]);
        if (!$ok) {
            $this->paginaNeconstruita();
        }
    }

    /** `GET /api/wc/jeton`: jetonul cererilor scripturilor din paginile capturate (pista G; pornește sesiunea). */
    public function jeton(): void
    {
        SesiuneLaNevoie::porneste();
        $jeton = Jeton::api();
        $this->json($jeton === '' ? ['success' => false] : ['success' => true, 'data' => ['jeton' => $jeton]], $jeton === '' ? 503 : 200);
    }

    /**
     * `GET /api/wc/cos-plutitor`: coșul plutitor (pista G): numărul, subtotalul, totalul și conținutul panoului, ca acțiunea
     * `get_cart_floating` a pluginului capturat. Un vizitator fără sesiune primește coșul gol, fără să pornească una
     * (SesiuneLaNevoie::API_FARA_SESIUNE).
     */
    public function cosPlutitor(): void
    {
        $db = $this->db();
        if (!$db instanceof PDO) {
            $this->jsonNeconstruit();
            return;
        }
        $cos = Cos::din();
        $date = Plutitor::date($db, $cos);
        $this->json(['success' => true, 'data' => $date]);
    }

    /**
     * `POST /api/wc/cos/{actiune}`: cererile scripturilor (pista G), cu antetul `X-WC-Jeton` (GET /api/wc/jeton) și originea
     * site-ului: `adauga` (`product_id`, `quantity`), `cantitate` (`cart_item_key`, `quantity`; 0 = scos), `sterge` (`cart_item_key`;
     * răspunsul are `removed_item` pentru „revii?”), `restaureaza` (`cart_item_key`), `cupon` (`coupon_code`), `cupon-sterge`
     * (`coupon_code`). Răspunsul: `{"success": true, "data": <coșul plutitor>}` sau `{"success": false, "data": {"message": …}}`
     * (text simplu).
     */
    public function cosApi(array $params): void
    {
        $db = $this->db();
        $actiune = (string) ($params['actiune'] ?? '');
        if (!$db instanceof PDO || !in_array($actiune, ['adauga', 'cantitate', 'sterge', 'restaureaza', 'cupon', 'cupon-sterge'], true)) {
            $this->jsonNeconstruit();
            return;
        }
        SesiuneLaNevoie::porneste();
        if ($this->origineStraina() || !Jeton::verificaApi($_SERVER['HTTP_X_WC_JETON'] ?? null)) {
            $this->json(['success' => false, 'data' => ['message' => 'Sesiunea ta a expirat. Reîncarcă pagina și încearcă din nou.']], 403);
            return;
        }
        $in = $this->requestPayload();
        $cos = Cos::din();
        $cheie = is_string($in['cart_item_key'] ?? null) && preg_match('/^[a-f0-9]{32}$/', $in['cart_item_key']) === 1 ? $in['cart_item_key'] : '';
        $eroare = null;
        $eliminat = null;
        switch ($actiune) {
            case 'adauga':
                [$ok, $rez] = Cos::adauga($db, $cos, (int) ($in['product_id'] ?? 0), (int) ($in['quantity'] ?? 1), [],
                    self::dataAleasa($in[Alegere::CAMP] ?? $in[Alegere::PARAMETRU] ?? null));
                $eroare = $ok ? null : $rez;
                $evAdaugare = $ok ? $this->evenimentAdaugare($db, (int) ($in['product_id'] ?? 0), max(1, (int) ($in['quantity'] ?? 1))) : null;
                break;
            case 'cantitate':
                $inainte = $cos['randuri'][$cheie] ?? null;
                [$ok, $rez] = Cos::cantitate($db, $cos, $cheie, max(0, (int) ($in['quantity'] ?? 1)));
                $eroare = $ok ? null : $rez;
                if ($ok && $inainte !== null && !isset($cos['randuri'][$cheie])) {
                    $eliminat = $inainte;
                }
                break;
            case 'sterge':
                $eliminat = Cos::elimina($cos, $cheie);
                $eroare = $eliminat === null ? 'Produsul nu mai e în coș.' : null;
                break;
            case 'restaureaza':
                $eroare = Cos::restaureaza($cos, $cheie) === null ? 'Produsul nu mai poate fi pus la loc.' : null;
                break;
            case 'cupon':
                $eroare = $this->aplicaCupon($db, $cos, (string) ($in['coupon_code'] ?? ''), false);
                break;
            case 'cupon-sterge':
                $cod = mb_strtolower(trim((string) ($in['coupon_code'] ?? '')));
                $cos['cupoane'] = array_values(array_filter($cos['cupoane'], static fn (string $c): bool => mb_strtolower($c) !== $cod));
                break;
        }
        $date = Plutitor::date($db, $cos, $scoase);
        // Ce a scos citirea (un produs care nu se mai poate cumpăra, un cupon expirat, stocul) se arată pe pagina coșului.
        foreach ($scoase as $m) {
            Notificari::adauga($cos, 'error', $m);
        }
        Cos::salveaza($cos);
        if ($eroare !== null) {
            $this->json(['success' => false, 'data' => ['message' => self::text($eroare)]]);
            return;
        }
        if ($eliminat !== null) {
            $p = Produse::dupaWc($db, (int) $eliminat['id']);
            $date['removed_item'] = ['cart_item_key' => $cheie, 'product_name' => (string) ($p['name'] ?? '')];
        }
        // Pista F: „add_to_cart” pentru încărcătorul trackerelor (îl trimite doar după acord), doar cu un `gtag` activ pe site.
        if (isset($evAdaugare) && $evAdaugare !== null) {
            $date['ax_eveniment'] = ['name' => 'add_to_cart', 'params' => $evAdaugare];
        }
        $this->json(['success' => true, 'data' => $date]);
    }

    /**
     * `POST /api/wc/checkout`: formularele paginii de finalizare (pista L), cu jetonul paginii și originea site-ului: `actiune` =
     * `comanda` (plasarea: câmpurile, acordul cu termenii, apoi Checkout::plaseaza; la succes, la plata comenzii sau, fără nimic de
     * plătit, la pagina de mulțumire), `cupon` (`coupon_code`), `cupon-sterge`. După o eroare, înapoi la finalizare, cu valorile
     * trimise și mesajele. Plasările au o limită pe adresă (20 în 15 minute).
     */
    public function checkoutApi(): void
    {
        $db = $this->db();
        if (!$db instanceof PDO || Cadru::document($db) === null) {
            $this->jsonNeconstruit();
            return;
        }
        SesiuneLaNevoie::porneste();
        $checkout = (string) Setari::get($db, 'pagina_checkout');
        if ($this->origineStraina() || !Jeton::verificaWp('checkout', $_POST['_jeton'] ?? null)) {
            Cadru::mesaj('eroare', 'Sesiunea ta a expirat. Te rog încearcă din nou.');
            $this->redirect($checkout);
            return;
        }
        $cos = Cos::din();
        $actiune = (string) ($_POST['actiune'] ?? '');
        if ($actiune === 'cupon' || $actiune === 'cupon-sterge') {
            if ($actiune === 'cupon') {
                $eroare = $this->aplicaCupon($db, $cos, (string) ($_POST['coupon_code'] ?? ''), false);
                Cadru::mesaj($eroare === null ? 'succes' : 'eroare', $eroare === null ? 'Cuponul a fost aplicat.' : Checkout::text($eroare));
            } else {
                $cod = mb_strtolower(trim((string) ($_POST['coupon_code'] ?? '')));
                $cos['cupoane'] = array_values(array_filter($cos['cupoane'], static fn (string $c): bool => mb_strtolower($c) !== $cod));
                Cadru::mesaj('succes', 'Cuponul a fost scos.');
            }
            Cos::salveaza($cos);
            $this->redirect($checkout);
            return;
        }
        if ($actiune !== 'comanda') {
            $this->redirect($checkout);
            return;
        }
        $v = Checkout::dinCerere($_POST);
        $bife = ['cont_nou' => !empty($_POST['createaccount']) && CustomerAuth::id() === null, 'newsletter' => !empty($_POST['mailpoet_woocommerce_checkout_optin'])];
        $erori = Checkout::erori($v);
        if (empty($_POST['terms'])) {
            $erori['termeni'] = 'Bifează acordul cu termenii și condițiile ca să plasezi comanda.';
        }
        $inapoi = function (array $erori, array $mesaje) use ($v, $bife, $checkout): void {
            Checkout::tineValori($v);
            $_SESSION['wc_checkout_bife'] = $bife;
            Cadru::eroriCampuri($erori);
            foreach ($mesaje as $m) {
                Cadru::mesaj('eroare', $m);
            }
            $this->redirect($checkout);
        };
        if ($erori !== []) {
            $inapoi($erori, [isset($erori['termeni']) && count($erori) === 1 ? $erori['termeni'] : 'Verifică datele marcate mai jos.']);
            return;
        }
        if (!LimitaCereri::incearca($db, 'checkout_wc', 20, 15)) {
            $inapoi([], ['Prea multe încercări de plasare. Așteaptă câteva minute și încearcă din nou.']);
            return;
        }
        $rez = Checkout::plaseaza($db, $cos, $v, CustomerAuth::id(), $bife);
        Cos::salveaza($cos);
        if (!$rez['ok']) {
            $inapoi($rez['campuri'] ?? [], $rez['erori']);
            return;
        }
        $c = $rez['comanda'];
        $this->redirect(Comenzi::dePlata($c) ? Comenzi::adresaPlata($db, $c) : Comenzi::adresaPrimita($db, $c));
    }

    /**
     * `POST /api/wc/stripe/{actiune}` (pista H). `sesiune`: sesiunea Stripe a plății unei comenzi (numărul și cheia ei, nonce-ul
     * paginii plății, originea site-ului, o limită pe adresă), cu aceleași drepturi ca pagina plății (comanda unui cont: doar contul
     * ei ori sesiunea care a plasat-o). Formularul din pagină primește `clientSecret` și Stripe.js-ul potrivit (JSON); fără
     * JavaScript (`mod=pagina`), un 303 la pagina de plată Stripe. `verifica-plata` nu se folosește (plata se confirmă pe pagina de
     * mulțumire, la întoarcere, și din webhook): 404, ca până acum.
     */
    public function stripeApi(array $params): void
    {
        if ((string) ($params['actiune'] ?? '') !== 'sesiune') {
            $this->jsonNeconstruit();
            return;
        }
        $db = $this->db();
        $pagina = (string) ($_POST['mod'] ?? '') === 'pagina';
        $c = $db instanceof PDO ? Comenzi::dupaCheie($db, (string) ($_POST['key'] ?? '')) : null;
        $inapoi = function (string $mesaj, int $cod) use ($db, $pagina, &$c): void {
            if ($pagina && $db instanceof PDO && $c !== null) {
                Cadru::mesaj('eroare', $mesaj);
                $this->redirect(Comenzi::dePlata($c) ? Comenzi::adresaPlata($db, $c) : Comenzi::adresaPrimita($db, $c));
                return;
            }
            $this->json(['success' => false, 'mesaj' => $mesaj], $cod);
        };
        if (!$db instanceof PDO || $c === null || !Comenzi::areNumarul($c, (string) ($_POST['comanda'] ?? ''))) {
            $c = null;
            $inapoi('Comanda nu a fost găsită.', 404);
            return;
        }
        SesiuneLaNevoie::porneste();
        if ($this->origineStraina() || !Jeton::verificaWp('plata', $_POST['jeton'] ?? null)) {
            $inapoi('Pagina a expirat. Reîncarcă pagina plății și încearcă din nou.', 403);
            return;
        }
        if (!LimitaCereri::incearca($db, 'stripe_sesiune_wc', 20, 15)) {
            $inapoi('Prea multe încercări. Reîncearcă în câteva minute.', 429);
            return;
        }
        if (!Comenzi::dePlata($c)) {
            if ($pagina) {
                $this->redirect(Comenzi::adresaPrimita($db, $c));
                return;
            }
            $this->json(['success' => false, 'platita' => true, 'adresa' => Comenzi::adresaPrimita($db, $c)], 409);
            return;
        }
        $contId = CustomerAuth::id();
        $alCui = (int) ($c['user_id'] ?? 0);
        if ($alCui > 0 && $contId !== $alCui && !Comenzi::aSesiunii(session_status() === PHP_SESSION_ACTIVE ? $_SESSION : [], (int) $c['id'])) {
            $inapoi('Intră în contul comenzii ca s-o plătești.', 403);
            return;
        }
        if (!PlataStripe::configurata($db)) {
            $inapoi('Plata online nu este disponibilă momentan.', 503);
            return;
        }
        $intoarcere = rtrim($this->appUrl(), '/') . Comenzi::adresaPrimita($db, $c) . '&session_id={CHECKOUT_SESSION_ID}';
        try {
            $s = PlataStripe::sesiune($db, $c, $intoarcere, !$pagina);
        } catch (RuntimeException $e) {
            $acum = Comenzi::dupaId($db, (int) $c['id']) ?? $c;
            if (!Comenzi::dePlata($acum)) {
                if ($pagina) {
                    $this->redirect(Comenzi::adresaPrimita($db, $acum));
                    return;
                }
                $this->json(['success' => false, 'platita' => true, 'adresa' => Comenzi::adresaPrimita($db, $acum)], 409);
                return;
            }
            error_log('ANDAXI-CMS: sesiunea Stripe a comenzii ' . $c['order_number'] . ': ' . $e->getMessage());
            $inapoi('Plata nu a putut fi pornită. Reîncearcă în câteva minute sau scrie-ne.', 502);
            return;
        }
        if ($pagina) {
            header('Cache-Control: no-store, private');
            header('Location: ' . $s['url'], true, 303);
            return;
        }
        $this->json(['success' => true, 'clientSecret' => $s['client_secret'], 'stripeJs' => $this->adresaStripeJsFals() ?? $s['stripe_js']]);
    }

    /**
     * Stripe.js-ul fals al testelor în locul celui adevărat (`/_dev/stripe-js-fals.js`), doar cu `APP_ENV=local` și
     * `CMS_DEV_STRIPE_JS_FALS=1`; altfel null.
     */
    private function adresaStripeJsFals(): ?string
    {
        return (string) \App\Support\Env::get('APP_ENV', '') === 'local' && (string) \App\Support\Env::get('CMS_DEV_STRIPE_JS_FALS', '') === '1'
            ? '/_dev/stripe-js-fals.js' : null;
    }

    /**
     * `?add-to-cart=<id>` pe orice adresă (CompatWp\Interogari; WooCommerce o citește pe orice pagină): adăugarea din adresă, pe
     * calea cerută (pista G). Întoarce true dacă a răspuns (după o adăugare reușită: 302 la `/cos/`, cu antetele nocache ale
     * WooCommerce) sau false ca cererea să meargă mai departe (adăugarea refuzată: pagina adresei cerute, 200, cu notificarea pusă în
     * coadă). Până la pista G: false, deci pagina se randează ca înainte, fără nimic adăugat.
     */
    public function adaugaDinAdresa(string $cale): bool
    {
        $db = $this->db();
        if (!$db instanceof PDO || !preg_match('/^\d{1,19}$/', (string) ($_GET['add-to-cart'] ?? ''))) {
            return false;
        }
        SesiuneLaNevoie::porneste();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        $cant = (int) ($_GET['quantity'] ?? 1);
        if ($this->adaugaCuNotificare($db, (int) $_GET['add-to-cart'], $cant > 0 ? $cant : 1, self::dataAleasa($_GET[Alegere::PARAMETRU] ?? null))) {
            header('Cache-Control: ' . WpCompat::CACHE_CONTROL_404);
            header('Expires: ' . WpCompat::EXPIRES_404);
            $this->redirect((string) Setari::get($db, 'pagina_cos'));
            return true;
        }
        header('Cache-Control: ' . WpCompat::CACHE_CONTROL_404);
        return false;
    }

    /** `POST /api/wc/stripe/metode/{actiune*}`: metodele de plată salvate: `sterge`, `implicita`, `adauga`, `adauga/confirma` (pista H). */
    public function stripeMetode(array $params): void
    {
        $this->jsonNeconstruit();
    }

    /**
     * `POST /admin/orders/{id}/rambursare-stripe`: rambursarea unei plăți Stripe din lista comenzilor (pista H, decizia proprietarului:
     * butonul din fișa comenzii). Adminul logat cu dreptul comenzilor (`guard`), jetonul anti-CSRF al acțiunilor cu bani, originea
     * site-ului; suma (lei, cu cel mult două zecimale; goală = tot ce a rămas), cel mult cât s-a plătit minus ce s-a rambursat. Cheia
     * de idempotență vine din cererea formularului (`cerere`, aleasă la afișare): un dublu-clic rambursează o singură dată.
     */
    public function rambursareStripe(array $params): void
    {
        if (!$this->guard()) {
            return;
        }
        $inapoi = (string) ($_POST['back_url'] ?? '');
        $inapoi = preg_match('#^/admin/orders(?:[/?][^\s]*)?$#', $inapoi) === 1 ? $inapoi : '/admin/orders';
        $gata = function (string $fel, string $mesaj) use ($inapoi): void {
            \App\Support\Flash::set($fel, $mesaj);
            $this->redirect($inapoi);
        };
        if ($this->origineStraina() || !\App\Support\AdminCsrf::valid()) {
            $gata('error', 'Sesiunea a expirat. Reîncarcă pagina comenzilor și încearcă din nou.');
            return;
        }
        $db = $this->db();
        $c = $db instanceof PDO ? Comenzi::dupaId($db, (int) ($params['id'] ?? 0)) : null;
        if (!$db instanceof PDO || $c === null) {
            $gata('error', 'Comanda nu a fost găsită.');
            return;
        }
        $text = trim(str_replace(' ', '', (string) ($_POST['suma'] ?? '')));
        if ($text !== '' && preg_match('/^\d{1,9}(?:[.,]\d{1,2})?$/', $text) !== 1) {
            $gata('error', 'Suma de rambursat nu e un număr (de pildă 50 sau 49,90).');
            return;
        }
        $cerere = (string) ($_POST['cerere'] ?? '');
        if (preg_match('/^[a-f0-9]{16,64}$/', $cerere) !== 1) {
            $gata('error', 'Cererea nu e completă. Reîncarcă pagina comenzilor și încearcă din nou.');
            return;
        }
        try {
            $r = PlataStripe::rambursare($db, $c, $text === '' ? null : (float) str_replace(',', '.', $text), (string) ($_POST['motiv'] ?? ''),
                'wc-rambursare-' . (int) $c['id'] . '-' . $cerere);
        } catch (RuntimeException $e) {
            $gata('error', 'Rambursarea comenzii ' . $c['order_number'] . ' nu s-a făcut: ' . $e->getMessage());
            return;
        }
        $gata('success', 'Am rambursat ' . number_format($r['rambursat'], 2, ',', '.') . ' lei pentru comanda ' . $c['order_number']
            . ($r['ramas'] > 0 ? ' (au mai rămas ' . number_format($r['ramas'], 2, ',', '.') . ' lei).' : ' (toată plata).'));
    }

    /**
     * `GET /_dev/stripe-js-fals.js`: Stripe.js-ul fals al testelor (tools/dev/lib/stripe-js-fals.js, scris de pista H), doar cu
     * `APP_ENV=local`. Pe orice alt mediu, sau fără fișier, 404-ul site-ului (un deploy nu are oricum tools/).
     */
    public function stripeJsFals(): void
    {
        $fisier = dirname(__DIR__, 3) . '/tools/dev/lib/stripe-js-fals.js';
        if ((string) \App\Support\Env::get('APP_ENV', '') !== 'local' || !is_file($fisier)) {
            $this->paginaNeconstruita();
            return;
        }
        header('Content-Type: text/javascript; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        readfile($fisier);
    }

    /**
     * `/?wc-api=wc_stripe` (CompatWp\Interogari; mereu deschisă): adresa webhook-ului Stripe a site-ului WooCommerce (pista H,
     * decizia proprietarului: CMS-ul răspunde și aici). La mutare, în Setări plăți se pune cheia de semnătură a endpoint-ului
     * existent (`stripe_webhook_secret`), fără nicio schimbare în Stripe: evenimentele merg pe același drum ca la `/webhook/stripe`
     * (semnătura, notarea, proprietarul, handler-ele). Doar POST; altceva (ori alt `wc-api`): 404.
     */
    public function wcApi(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || (string) ($_GET['wc-api'] ?? '') !== 'wc_stripe') {
            $this->jsonNeconstruit();
            return;
        }
        (new SiteController())->stripeWebhook();
    }

    // ───────────────────────────────────────────────────────────
    // Ajutoarele pistei G
    // ───────────────────────────────────────────────────────────

    /** Documentul capturat al produsului (`/product/<slug>/`, tip `produs`), pe cadrul capturat; altfel null. @return array<string, mixed>|null */
    private function documentProdus(PDO $db, string $slug): ?array
    {
        if (Tema::cadru() !== 'capturat' || $slug === '' || str_contains($slug, '/')) {
            return null;
        }
        // Ca WooCommerce: pagina unui produs care nu mai e publicat (inactiv, șters) e 404.
        $p = Produse::dupaSlug($db, rawurldecode($slug));
        if ($p === null || (int) $p['is_active'] !== 1) {
            return null;
        }
        $doc = CadruCapturat::document($db, cale: '/product/' . $slug . '/');
        if ($doc === null) {
            $doc = CadruCapturat::document($db, cale: '/product/' . rawurlencode(rawurldecode($slug)) . '/');
        }
        return $doc !== null && ($doc['tip'] ?? '') === 'produs' ? $doc : null;
    }

    /** Documentul capturat al unei pagini după adresa ei (`/cos/`), pe cadrul capturat. @return array<string, mixed>|null */
    private function documentPagina(PDO $db, string $cale): ?array
    {
        if (Tema::cadru() !== 'capturat') {
            return null;
        }
        $slug = trim($cale, '/');
        $q = $db->prepare('SELECT id FROM pages WHERE slug = ? AND is_published = 1 AND deleted_at IS NULL ORDER BY id LIMIT 1');
        $q->execute([$slug]);
        $id = $q->fetchColumn();
        return $id === false ? null : CadruCapturat::document($db, pagina: (int) $id);
    }

    /** Cererea pentru CadruCapturat::raspunde (calea, nonce-ul zilei, anul, SEO-ul documentului). @return array<string, mixed> */
    /**
     * Parametrii evenimentului „add_to_cart” (pista F, ca Site Kit: moneda, valoarea, produsul cu id-ul WooCommerce), sau null fără un
     * `gtag` activ pe site ori fără produs.
     *
     * @return array<string, mixed>|null
     */
    private function evenimentAdaugare(PDO $db, int $wcId, int $cant): ?array
    {
        if (!Urmarire::areGtag()) {
            return null;
        }
        $p = Produse::dupaWc($db, $wcId);
        if ($p === null) {
            return null;
        }
        $pret = Produse::pret($p);
        return ['currency' => 'RON', 'value' => round($pret * $cant, 2), 'items' => [Urmarire::articol($p, $pret, $cant)]];
    }

    /** Evenimentul „purchase” al unei comenzi plătite, o dată pe comandă și sesiune. @param array<string, mixed> $c */
    private function evenimentCumparare(PDO $db, array $c): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE || !Urmarire::areGtag() || !empty($_SESSION['ax_urmarire_cumparari'][(int) $c['id']])) {
            return;
        }
        $articole = [];
        $q = $db->prepare('SELECT i.quantity, i.unit_price, i.product_name, p.id, p.wc_id, p.name, p.category FROM order_items i
            LEFT JOIN products p ON p.id = i.product_id WHERE i.order_id = ? ORDER BY i.id');
        $q->execute([(int) $c['id']]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $articole[] = Urmarire::articol(['id' => $l['id'], 'wc_id' => $l['wc_id'], 'name' => $l['name'] ?? $l['product_name'], 'category' => $l['category']],
                (float) $l['unit_price'], (int) $l['quantity']);
        }
        if ($articole === []) {
            return;
        }
        Urmarire::eveniment('purchase', ['transaction_id' => (string) $c['order_number'], 'currency' => 'RON', 'value' => round((float) $c['total'], 2),
            'shipping' => round((float) ($c['shipping_cost'] ?? 0), 2), 'items' => $articole]);
        $_SESSION['ax_urmarire_cumparari'][(int) $c['id']] = true;
        $_SESSION['ax_urmarire_cumparari'] = array_slice((array) $_SESSION['ax_urmarire_cumparari'], -20, null, true);
    }

    private function cerere(): array
    {
        return ['cale' => $this->caleCerere(), 'nonce' => CadruCapturat::nonceZi(), 'an' => date('Y'), 'seo' => []];
    }

    private function caleCerere(): string
    {
        return (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
    }

    /** Vederea coșului pentru regiunile paginii: rândurile, totalurile, notificările (scoase din coș: se arată o dată). @return array<string, mixed> */
    private function vedereCos(PDO $db, array &$cos): array
    {
        $l = Cos::linii($db, $cos);
        $t = Cos::totaluri($db, $cos, $l['linii']);
        foreach (array_merge($l['scoase'], $t['scoase']) as $m) {
            Notificari::adauga($cos, 'error', $m);
        }
        $notificari = $cos['notificari'];
        $cos['notificari'] = [];
        return ['linii' => $l['linii'], 'totaluri' => $t, 'notificari' => $notificari, 'jeton' => Jeton::wp('woocommerce-cart')];
    }

    /** Data aleasă a unui produs-eveniment, așa cum a venit (un șir scurt), sau null (pista K; Alegere o verifică). */
    private static function dataAleasa(mixed $v): ?string
    {
        return is_string($v) && strlen($v) <= 40 ? $v : null;
    }

    /**
     * Adaugă și pune notificarea WooCommerce (succesul cu „Continuă cumpărăturile”, sau eroarea); true la o adăugare reușită. Data
     * aleasă (pista K) merge la Cos::adauga, care o verifică.
     */
    private function adaugaCuNotificare(PDO $db, int $id, int $cant, ?string $dataAleasa = null): bool
    {
        SesiuneLaNevoie::porneste();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        $cos = Cos::din();
        [$ok, $rez] = Cos::adauga($db, $cos, $id, $cant, [], $dataAleasa);
        if ($ok) {
            $ev = $this->evenimentAdaugare($db, $id, $cant);
            if ($ev !== null) {
                Urmarire::eveniment('add_to_cart', $ev);
            }
            $p = Produse::dupaWc($db, $id);
            $titlu = ($cant > 1 ? $cant . ' &times; ' : '') . '&bdquo;' . Pret::titlu((string) ($p['name'] ?? '')) . '&rdquo;';
            $s = Setari::toate($db);
            $link = $s['redirect_dupa_adaugare']
                ? ' <a href="' . Pret::e($this->inapoi((string) $s['pagina_magazin'])) . '" class="button wc-forward">Continuă cumpărăturile</a>'
                : ' <a href="' . Pret::e((string) $s['pagina_cos']) . '" class="button wc-forward">Vezi coșul</a>';
            Notificari::adauga($cos, 'success', $titlu . ($cant > 1 ? ' au fost adăugate în coș.' : ' a fost adăugat în coș.') . $link);
        } else {
            Notificari::adauga($cos, 'error', $rez);
        }
        Cos::salveaza($cos);
        return $ok;
    }

    /**
     * Unde duce „Continuă cumpărăturile” (ca `wc_add_to_cart_message` cu redirecționarea după adăugare): pagina de unde a venit
     * cererea (`_wp_http_referer` sau Referer, doar de pe site, fără gazdă în linkul pus), altfel pagina magazinului.
     */
    private function inapoi(string $magazin): string
    {
        $ref = $_POST['_wp_http_referer'] ?? $_SERVER['HTTP_REFERER'] ?? '';
        if (!is_string($ref) || $ref === '' || strlen($ref) > 2000) {
            return $magazin;
        }
        $u = parse_url($ref);
        $site = parse_url($this->appUrl());
        if (!is_array($u) || !is_array($site) || !isset($u['path']) || !str_starts_with($u['path'], '/') || str_starts_with($u['path'], '//')) {
            return $magazin;
        }
        if (isset($u['host']) && (strtolower($u['host']) !== strtolower((string) ($site['host'] ?? '')) || ($u['port'] ?? null) !== ($site['port'] ?? null))) {
            return $magazin;
        }
        if (isset($u['scheme']) !== isset($u['host']) || preg_match('/[\x00-\x20\x7f\\\\]/', $u['path'] . ($u['query'] ?? '')) === 1) {
            return $magazin;
        }
        return $u['path'] . (isset($u['query']) ? '?' . $u['query'] : '');
    }

    /** Aplică un cupon (cu notificarea lui, sau întoarce eroarea fără notificare); null la succes. */
    private function aplicaCupon(PDO $db, array &$cos, string $cod, bool $cuNotificare = true): ?string
    {
        $cod = trim($cod);
        $eroare = null;
        if ($cod === '') {
            $eroare = 'Te rog introdu un cod de cupon.';
        } elseif (!Setari::get($db, 'cupoane')) {
            $eroare = 'Cupoanele nu sunt active.';
        } else {
            $c = Cupon::dupaCod($db, $cod);
            $linii = Cos::linii($db, $cos)['linii'];
            $subtotal = round(array_sum(array_column($linii, 'subtotal')), 2);
            // „Deja aplicat” după cupon, nu după textul cerut: baza găsește același cupon și cu alte litere mari sau accente.
            $aplicat = $c !== null && array_filter($cos['cupoane'], static fn (string $x): bool => (int) (Cupon::dupaCod($db, $x)['id'] ?? 0) === (int) $c['id']) !== [];
            $eroare = $aplicat ? 'Codul cuponului a fost deja aplicat!'
                : ($c === null ? Cupon::mesajInexistent($cod) : Cupon::valideaza($db, $c, $linii, $subtotal, null, $cos['cupoane']));
            if ($eroare === null) {
                // Un cupon „doar singur” scoate cupoanele de dinainte (ca WooCommerce).
                if ((int) ($c['wc_individual'] ?? 0) === 1) {
                    $cos['cupoane'] = [];
                }
                $cos['cupoane'][] = (string) $c['code'];
            }
        }
        if ($cuNotificare) {
            Notificari::adauga($cos, $eroare === null ? 'success' : 'error', $eroare ?? 'Codul cuponului a fost aplicat cu succes.');
        }
        return $eroare;
    }

    /** O cerere POST venită de pe altă origine (antetele browserului; GardaOrigine::aceeasiOrigine)? */
    private function origineStraina(): bool
    {
        return GardaOrigine::aceeasiOrigine($_SERVER, $this->appUrl()) !== null;
    }

    private function redirect(string $catre): void
    {
        header('Cache-Control: no-store, private');
        header('Location: ' . $catre, true, 302);
    }

    /** @param array<string, mixed> $date */
    private function json(array $date, int $cod = 200): void
    {
        http_response_code($cod);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        echo json_encode($date, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
    }

    /** Un mesaj HTML al coșului ca text simplu (pentru scripturi: îl arată cu textContent). */
    private static function text(string $html): string
    {
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
