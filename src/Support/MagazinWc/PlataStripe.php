<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use App\Support\Env;
use App\Support\PaymentLink;
use App\Support\Settings;
use App\Support\StripeGateway;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Plata cu cardul a unei comenzi a magazinului în forma WooCommerce (pista H; docs/MAGAZIN-WC.md, „H. Plata Stripe”).
 *
 * Decizia proprietarului (decembrie 2026): formularul Stripe stă încorporat în pagina plății comenzii (`/checkout/order-pay/…`),
 * între antetul și subsolul capturate — o sesiune Stripe Checkout „încorporată” (Embedded Checkout), cu alegerea monedei (Adaptive
 * Pricing, după setarea contului Stripe), 3-D Secure și fără carduri salvate (cele importate rămân în bază, nefolosite). Fără
 * JavaScript, pagina trimite la pagina de plată Stripe (o sesiune „găzduită”), cu aceeași întoarcere.
 *
 *  - `sesiune()`: sesiunea comenzii, una singură deschisă (refolosită cât e deschisă și pe aceeași sumă; sub un lacăt pe comandă).
 *    Valorile `ui_mode` s-au schimbat în versiunea API 2026-03-25.dahlia (`embedded_page`, `hosted_page`; `embedded` și `hosted`
 *    sunt refuzate de acolo încolo): se cere forma nouă, iar la un refuz al ei (cont pe o versiune mai veche), cea veche.
 *  - `confirma()`: plata primită (sesiunea plătită, PaymentIntent-ul reușit): comanda trece pe `processing` / `paid` (o singură dată,
 *    cu nota ei; niciodată una rambursată), apoi `DupaPlata::ruleaza`. O cheamă pagina de mulțumire (întoarcerea din Stripe,
 *    `session_id`), webhook-ul și sesiunea cerută din nou. O a doua plată a unei comenzi deja plătite: nota de plată dublă.
 *  - Marcajul plăților noastre: `metadata.sursa` = `magazin_wc`, `site` = gazda site-ului (un cont Stripe folosit și de alte
 *    site-uri nu le încurcă comenzile), `order_id` și `order_number`; toate trebuie să se potrivească.
 *  - `handlere()`: handler-ele webhook-ului pentru proprietarul `magazin` pe un site `magazin_wc` (în locul celor ale magazinului
 *    CMS-ului, care pe un asemenea site nu are comenzi cu Stripe): sesiunea, PaymentIntent-ul, rambursările și disputele.
 *    Evenimentele comenzilor importate (WooCommerce scria `metadata.order_id` = id-ul comenzii WooCommerce, nu al nostru) își
 *    găsesc comanda după PaymentIntent (`stripe_payment_intent_id`, importat) ori după `wc_id`, niciodată după `orders.id`.
 *  - `rambursare()`: rambursarea din fișa comenzii (pista H, butonul din panou), iar `noteazaRambursarea()` ține `wc_rambursat`
 *    egal cu ce spune Stripe (`charge.amount_refunded`), oricine ar fi rambursat (panoul sau contul Stripe).
 */
final class PlataStripe
{
    /** Marcajul sesiunilor și plăților noastre (metadata.sursa). */
    public const SURSA = 'magazin_wc';

    /** Cheia publică (pentru Stripe.js) și cea secretă, din Setări plăți. */
    public static function chei(PDO $db): array
    {
        $s = Settings::all($db);
        return [
            'publica' => trim((string) ($s['stripe_publishable_key'] ?? '')),
            'secreta' => trim((string) ($s['stripe_secret_key'] ?? '')),
            'moneda' => preg_match('/^[a-z]{3}$/', strtolower(trim((string) ($s['stripe_currency'] ?? 'ron')))) === 1
                ? strtolower(trim((string) $s['stripe_currency'])) : 'ron',
        ];
    }

    /** Plata cu cardul e configurată (amândouă cheile)? */
    public static function configurata(PDO $db): bool
    {
        $c = self::chei($db);
        return $c['publica'] !== '' && $c['secreta'] !== '';
    }

    /** Suma în subunități (bani), din totalul comenzii. */
    public static function subunitati(float $suma): int
    {
        return (int) round($suma * 100);
    }

    /** Gazda site-ului (din APP_URL, cu litere mici, fără „www.”): marcajul `site` al plăților noastre. */
    public static function gazda(): string
    {
        $h = strtolower((string) (parse_url((string) Env::get('APP_URL', ''), PHP_URL_HOST) ?? ''));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }

    /** Gazda unei adrese (fără „www.”), ca gazda() — pentru `metadata.site_url` al plăților WooCommerce. */
    private static function gazdaDin(string $adresa): string
    {
        $h = strtolower((string) (parse_url(trim($adresa), PHP_URL_HOST) ?? ''));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }

    /** PaymentIntent-ul unui obiect Stripe (al lui, la un PaymentIntent; altfel câmpul `payment_intent`, id sau obiect extins). */
    private static function intentia(array $o): string
    {
        if ((string) ($o['object'] ?? '') === 'payment_intent') {
            return (string) ($o['id'] ?? '');
        }
        return is_array($o['payment_intent'] ?? null) ? (string) ($o['payment_intent']['id'] ?? '') : (string) ($o['payment_intent'] ?? '');
    }

    /** Moneda obiectului e a magazinului (sau obiectul nu o spune)? */
    private static function monedaBuna(PDO $db, array $o): bool
    {
        $m = strtolower(trim((string) ($o['currency'] ?? '')));
        return $m === '' || $m === self::chei($db)['moneda'];
    }

    /**
     * Sesiunea Stripe a comenzii: `incorporata` = formularul din pagină (întoarce și `client_secret`), altfel pagina Stripe (`url`).
     * Refolosește sesiunea deschisă a comenzii, de același fel și pe aceeași sumă; altfel face una nouă și o ține minte pe comandă.
     *
     * @param array<string, mixed> $comanda rândul din `orders` (de plată: Comenzi::dePlata)
     * @return array{id: string, client_secret: string, url: string, stripe_js: string}
     */
    public static function sesiune(PDO $db, array $comanda, string $adresaIntoarcere, bool $incorporata): array
    {
        $chei = self::chei($db);
        if ($chei['secreta'] === '') {
            throw new RuntimeException('Plata cu cardul nu este configurată.');
        }
        $id = (int) $comanda['id'];
        $suma = self::subunitati((float) $comanda['total']);
        if ($suma <= 0) {
            throw new RuntimeException('Comanda nu are nimic de plătit.');
        }
        $lacat = 'wc_stripe_sesiune_' . $id;
        $q = $db->prepare('SELECT GET_LOCK(?, 10)');
        $q->execute([$lacat]);
        if ((int) $q->fetchColumn() !== 1) {
            throw new RuntimeException('Plata acestei comenzi se pornește chiar acum; reîncearcă în câteva secunde.');
        }
        try {
            $comanda = Comenzi::dupaId($db, $id) ?? $comanda;
            if (!Comenzi::dePlata($comanda)) {
                throw new RuntimeException('Comanda nu mai așteaptă plata.');
            }
            $veche = trim((string) ($comanda['stripe_session_id'] ?? ''));
            // Sesiunea de dinainte: una nouă doar dacă cea veche nu mai poate fi plătită (expirată, închisă de noi, ori inexistentă la
            // Stripe: alt cont). Orice altă eroare oprește (o sesiune deschisă necitită ar putea fi plătită alături de cea nouă).
            $s = str_starts_with($veche, 'cs_') ? self::citesteSesiunea($chei['secreta'], $veche) : null;
            if ($s !== null && self::sesiuneaComenzii($s, $comanda)) {
                if (self::platita($s)) {
                    self::confirma($db, $s, 'intoarcere');
                    throw new RuntimeException('Comanda a fost deja plătită.');
                }
                $deschisa = strtolower((string) ($s['status'] ?? '')) === 'open';
                if ($deschisa && (int) ($s['amount_total'] ?? 0) === $suma && self::felul($s) === ($incorporata ? 'incorporata' : 'pagina')) {
                    return self::raspuns($s);
                }
                // Deschisă, dar de alt fel ori pe altă sumă: se închide întâi, ca să nu se poată plăti de două ori.
                if ($deschisa) {
                    try {
                        StripeGateway::expireCheckoutSession($chei['secreta'], $veche);
                    } catch (RuntimeException) {
                        $s2 = StripeGateway::retrieveCheckoutSession($chei['secreta'], $veche);
                        if (self::platita($s2)) {
                            self::confirma($db, $s2, 'intoarcere');
                            throw new RuntimeException('Comanda a fost deja plătită.');
                        }
                        if (strtolower((string) ($s2['status'] ?? '')) !== 'expired') {
                            throw new RuntimeException('Sesiunea de plată de dinainte a comenzii nu s-a putut închide.');
                        }
                    }
                }
            }
            $s = self::creeaza($chei, $comanda, $suma, $adresaIntoarcere, $incorporata);
            $db->prepare('UPDATE orders SET stripe_session_id = ? WHERE id = ?')->execute([substr((string) $s['id'], 0, 255), $id]);
            return self::raspuns($s);
        } finally {
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lacat]);
        }
    }

    /**
     * Sesiunea nouă: o linie cu totalul comenzii („Comanda <nr>”), doar cardul (ca pe site-ul de azi), emailul de facturare,
     * comanda în metadata (și în a PaymentIntent-ului, ca rambursările și disputele să-și găsească comanda). Expiră după 24 de ore.
     *
     * @param array{secreta: string, moneda: string} $chei
     * @param array<string, mixed> $comanda
     * @return array<string, mixed>
     */
    private static function creeaza(array $chei, array $comanda, int $suma, string $intoarcere, bool $incorporata): array
    {
        $numar = (string) $comanda['order_number'];
        $campuri = [
            'mode' => 'payment',
            'payment_method_types[0]' => 'card',
            'client_reference_id' => $numar,
            'metadata[sursa]' => self::SURSA,
            'metadata[site]' => self::gazda(),
            'metadata[order_id]' => (string) $comanda['id'],
            'metadata[order_number]' => $numar,
            'payment_intent_data[metadata][sursa]' => self::SURSA,
            'payment_intent_data[metadata][site]' => self::gazda(),
            'payment_intent_data[metadata][order_id]' => (string) $comanda['id'],
            'payment_intent_data[metadata][order_number]' => $numar,
            'payment_intent_data[description]' => 'Comanda ' . $numar,
            'line_items[0][price_data][currency]' => $chei['moneda'],
            'line_items[0][price_data][product_data][name]' => 'Comanda ' . $numar,
            'line_items[0][price_data][unit_amount]' => (string) $suma,
            'line_items[0][quantity]' => '1',
            'locale' => 'ro',
            'expires_at' => (string) (time() + 86000),
        ];
        $email = trim((string) ($comanda['billing_email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $campuri['customer_email'] = $email;
        }
        // Formularul din pagină: întoarcerea pe pagina de mulțumire (return_url, cu {CHECKOUT_SESSION_ID}); pagina Stripe: la fel,
        // ca success_url, iar „înapoi” duce la plata comenzii.
        $variante = $incorporata
            ? [['ui_mode' => 'embedded_page', 'return_url' => $intoarcere], ['ui_mode' => 'embedded', 'return_url' => $intoarcere]]
            : [['success_url' => $intoarcere], []];
        $ultima = null;
        foreach ($variante as $i => $fel) {
            if (!$incorporata && $i === 1) {
                break;
            }
            try {
                $s = StripeGateway::createCheckoutSession($chei['secreta'], $campuri + $fel);
            } catch (RuntimeException $e) {
                $ultima = $e;
                // Doar refuzul valorii `ui_mode` (contul pe o versiune API de dinainte de 2026-03-25) trece la forma veche.
                if ($incorporata && $i === 0 && stripos($e->getMessage(), 'ui_mode') !== false) {
                    continue;
                }
                throw $e;
            }
            if (trim((string) ($s['id'] ?? '')) === '' || ($incorporata ? trim((string) ($s['client_secret'] ?? '')) === '' : trim((string) ($s['url'] ?? '')) === '')) {
                throw new RuntimeException('Stripe nu a întors o sesiune de plată validă.');
            }
            return $s;
        }
        throw $ultima ?? new RuntimeException('Stripe nu a întors o sesiune de plată validă.');
    }

    /** O sesiune citită de la Stripe; null doar dacă nu există (404: ștearsă, alt cont); orice altă eroare trece mai departe. */
    private static function citesteSesiunea(string $secreta, string $id): ?array
    {
        try {
            return StripeGateway::retrieveCheckoutSession($secreta, $id);
        } catch (RuntimeException $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        }
    }

    /** Stripe.js-ul formularului încorporat: cel versionat „dahlia” pentru `embedded_page`, v3 pentru `embedded` (versiunile vechi). */
    public const STRIPE_JS_NOU = 'https://js.stripe.com/dahlia/stripe.js';
    public const STRIPE_JS_VECHI = 'https://js.stripe.com/v3/';

    /**
     * Ce primește pagina: id-ul, secretul formularului încorporat, adresa paginii Stripe și Stripe.js-ul potrivit sesiunii (metoda de
     * montare o alege scriptul: `createEmbeddedCheckoutPage`, ori `initEmbeddedCheckout` la v3).
     *
     * @return array{id: string, client_secret: string, url: string, stripe_js: string}
     */
    private static function raspuns(array $s): array
    {
        return [
            'id' => (string) $s['id'],
            'client_secret' => (string) ($s['client_secret'] ?? ''),
            'url' => (string) ($s['url'] ?? ''),
            'stripe_js' => (string) ($s['ui_mode'] ?? '') === 'embedded' ? self::STRIPE_JS_VECHI : self::STRIPE_JS_NOU,
        ];
    }

    /** Felul unei sesiuni citite: `incorporata` (embedded / embedded_page) ori `pagina`. */
    private static function felul(array $s): string
    {
        return in_array((string) ($s['ui_mode'] ?? ''), ['embedded', 'embedded_page'], true) ? 'incorporata' : 'pagina';
    }

    /**
     * Obiectul poartă marcajul nostru pentru comandă (sursa, site-ul, id-ul și numărul)? Fără site (`$faraSite`) doar pentru sesiunea
     * ținută pe comandă (am făcut-o noi; o schimbare a domeniului în APP_URL nu o lasă neconfirmată).
     */
    private static function alComenzii(array $o, array $comanda, bool $faraSite = false): bool
    {
        $m = is_array($o['metadata'] ?? null) ? $o['metadata'] : [];
        return (string) ($m['sursa'] ?? '') === self::SURSA && ($faraSite || (string) ($m['site'] ?? '') === self::gazda())
            && (int) ($m['order_id'] ?? 0) === (int) $comanda['id'] && (string) ($m['order_number'] ?? '') === (string) $comanda['order_number'];
    }

    /** Sesiunea e cea ținută pe comandă (id-ul ei) și poartă marcajul comenzii? */
    private static function sesiuneaComenzii(array $s, array $comanda): bool
    {
        $tinuta = (string) ($comanda['stripe_session_id'] ?? '');
        return $tinuta !== '' && hash_equals($tinuta, (string) ($s['id'] ?? '')) && self::alComenzii($s, $comanda, true);
    }

    /** O sesiune plătită (cardul e plătit pe loc; `no_payment_required` nu apare la o comandă cu sumă). */
    public static function platita(array $s): bool
    {
        return (string) ($s['payment_status'] ?? '') === 'paid';
    }

    /**
     * Plata primită pe o sesiune a noastră: comanda (din metadata) trece pe plătită, o singură dată, dacă suma și moneda sunt ale ei.
     * Întoarce comanda (rândul de acum) sau null (nu e a noastră, neplătită, sumă diferită).
     *
     * @param array<string, mixed> $s sesiunea Stripe
     * @return array<string, mixed>|null
     */
    public static function confirma(PDO $db, array $s, string $sursa): ?array
    {
        return self::confirmaDetaliat($db, $s, $sursa)[0];
    }

    /**
     * Ca confirma(), plus dacă acum comanda a trecut pe plătită (false: era deja plătită, ori e rambursată).
     *
     * @return array{0: array<string, mixed>|null, 1: bool}
     */
    private static function confirmaDetaliat(PDO $db, array $s, string $sursa): array
    {
        $m = is_array($s['metadata'] ?? null) ? $s['metadata'] : [];
        if ((string) ($m['sursa'] ?? '') !== self::SURSA || !self::platita($s)) {
            return [null, false];
        }
        $c = Comenzi::dupaId($db, (int) ($m['order_id'] ?? 0));
        if ($c === null || !(self::alComenzii($s, $c) || self::sesiuneaComenzii($s, $c))) {
            return [null, false];
        }
        $suma = (int) ($s['amount_total'] ?? -1);
        if ($suma !== self::subunitati((float) $c['total']) || !self::monedaBuna($db, $s)) {
            error_log('ANDAXI-CMS: plata Stripe a comenzii ' . $c['order_number'] . ' are altă sumă sau monedă (' . $suma . ' '
                . ($s['currency'] ?? '') . ' față de ' . self::subunitati((float) $c['total']) . '); comanda rămâne neplătită, de verificat în Stripe');
            return [null, false];
        }
        $schimbat = self::marcheazaPlatita($db, $c, (float) $c['total'], (string) $s['id'], self::intentia($s), $sursa);
        return [Comenzi::dupaId($db, (int) $c['id']) ?? $c, $schimbat];
    }

    /**
     * Comanda plătită: `processing` / `paid` / `stripe` / `wc-processing`, data și suma plății, sesiunea și PaymentIntent-ul, o notă —
     * doar dacă încă nu era plătită și nimic din ea n-a fost rambursat (un eveniment întârziat nu readuce pe „plătită” o comandă
     * rambursată); apoi efectele de după plată (`DupaPlata`, și la a doua: contractul lor e o singură dată pe efect). O comandă deja
     * plătită cu alt PaymentIntent: nota de plată dublă (PaymentLink::semnaleazaPlataComandaDubla), de rambursat din Stripe.
     * Întoarce true dacă acum a trecut pe plătită.
     *
     * @param array<string, mixed> $c
     */
    private static function marcheazaPlatita(PDO $db, array $c, float $suma, string $sesiune, string $intentie, string $sursa): bool
    {
        $acum = date('Y-m-d H:i:s');
        $u = $db->prepare("UPDATE orders SET status = 'processing', payment_status = 'paid', payment_method = 'stripe', paid_at = ?,
                paid_amount = ?, wc_status = 'wc-processing', stripe_session_id = COALESCE(NULLIF(?, ''), stripe_session_id),
                stripe_payment_intent_id = COALESCE(NULLIF(?, ''), stripe_payment_intent_id)
            WHERE id = ? AND payment_status NOT IN ('paid', 'refunded') AND COALESCE(wc_rambursat, 0) = 0");
        $u->execute([$acum, round($suma, 2), substr($sesiune, 0, 255), substr($intentie, 0, 255), (int) $c['id']]);
        if ($u->rowCount() !== 1) {
            $dupa = Comenzi::dupaId($db, (int) $c['id']) ?? $c;
            $socotita = trim((string) ($dupa['stripe_payment_intent_id'] ?? ''));
            if ($intentie !== '' && $socotita !== '' && !hash_equals($socotita, $intentie)
                && in_array((string) ($dupa['payment_status'] ?? ''), ['paid', 'refunded'], true)) {
                PaymentLink::semnaleazaPlataComandaDubla($db, (int) $c['id'], PaymentLink::PROCESATOR_STRIPE, $intentie, $suma, $socotita);
            }
            if ((string) ($dupa['payment_status'] ?? '') === 'paid') {
                DupaPlata::ruleaza($db, (int) $c['id'], 'stripe:' . $sursa);
            }
            return false;
        }
        self::nota($db, (int) $c['id'], 'Plata cu cardul (Stripe) a fost primită: ' . number_format($suma, 2, ',', '.') . ' lei'
            . ($intentie !== '' ? ' (' . $intentie . ')' : '') . '.', 'sistem:stripe');
        DupaPlata::ruleaza($db, (int) $c['id'], 'stripe:' . $sursa);
        return true;
    }

    /** O notă a comenzii (`order_notes`), a magazinului (nu trimisă clientului). */
    private static function nota(PDO $db, int $comanda, string $text, string $autor): void
    {
        try {
            $db->prepare('INSERT INTO order_notes (order_id, nota, pentru_client, autor, created_at) VALUES (?, ?, 0, ?, NOW())')
                ->execute([$comanda, mb_substr($text, 0, 2000), $autor]);
        } catch (Throwable $e) {
            error_log('ANDAXI-CMS: nota comenzii ' . $comanda . ' nu s-a scris: ' . $e->getMessage());
        }
    }

    // ───────────────────────────────────────────────────────────
    // Webhook-ul
    // ───────────────────────────────────────────────────────────

    /**
     * Comanda unui obiect Stripe (sesiune, PaymentIntent, încasare, rambursare, dispută): a noastră după marcaj (sursa, site-ul,
     * id-ul și numărul comenzii; o încasare ori o dispută doar a plății socotite a comenzii); a unei comenzi importate după
     * PaymentIntent (`stripe_payment_intent_id`, scris de import), apoi după `metadata.order_id` = id-ul WooCommerce (`wc_id`), doar cu
     * `metadata.site_url` al acestui site. Niciodată `orders.id` = metadata fără marcajul nostru.
     *
     * @return array<string, mixed>|null
     */
    public static function comandaObiectului(PDO $db, array $obiect): ?array
    {
        $m = is_array($obiect['metadata'] ?? null) ? $obiect['metadata'] : [];
        $tip = (string) ($obiect['object'] ?? '');
        $intentie = in_array($tip, ['payment_intent', 'charge', 'dispute', 'refund', 'checkout.session'], true) ? self::intentia($obiect) : '';
        if ((string) ($m['sursa'] ?? '') === self::SURSA) {
            $c = Comenzi::dupaId($db, (int) ($m['order_id'] ?? 0));
            if ($c === null || !self::alComenzii($obiect, $c)) {
                return null;
            }
            // O încasare, o rambursare ori o dispută a altei plăți decât cea socotită a comenzii (de pildă a doua plată, dublă): nu e a ei.
            $socotita = trim((string) ($c['stripe_payment_intent_id'] ?? ''));
            if (in_array($tip, ['charge', 'dispute', 'refund'], true) && $intentie !== '' && $socotita !== '' && !hash_equals($socotita, $intentie)) {
                return null;
            }
            return $c;
        }
        if (str_starts_with($intentie, 'pi_')) {
            $q = $db->prepare('SELECT id FROM orders WHERE stripe_payment_intent_id = ? ORDER BY id DESC LIMIT 1');
            $q->execute([$intentie]);
            $id = $q->fetchColumn();
            if ($id !== false) {
                return Comenzi::dupaId($db, (int) $id);
            }
        }
        // După id-ul WooCommerce: doar o plată a magazinului WooCommerce de pe acest site (metadata.site_url, scrisă de pluginul lui).
        $wc = (int) ($m['order_id'] ?? 0);
        if ($wc > 0 && self::gazda() !== '' && self::gazdaDin((string) ($m['site_url'] ?? '')) === self::gazda()) {
            $q = $db->prepare('SELECT id FROM orders WHERE wc_id = ? LIMIT 1');
            $q->execute([$wc]);
            $id = $q->fetchColumn();
            if ($id !== false) {
                return Comenzi::dupaId($db, (int) $id);
            }
        }
        return null;
    }

    /**
     * Handler-ele webhook-ului (proprietarul `magazin`) pe un site `magazin_wc`. Sesiunea plătită (completed cu `paid`,
     * async_payment_succeeded) și PaymentIntent-ul reușit confirmă plata; sesiunea expirată uită sesiunea comenzii; plata eșuată
     * și disputa lasă o notă; rambursările țin `wc_rambursat`. O comandă negăsită: „fara_comanda” (de pildă un eveniment al
     * altui site pe același cont Stripe).
     *
     * @return array<string, callable>
     */
    public static function handlere(): array
    {
        $sesiune = static function (PDO $db, array $o): ?string {
            if (!self::platita($o)) {
                return 'neplatita';
            }
            [$c, $schimbat] = self::confirmaDetaliat($db, $o, 'webhook');
            return $c === null ? 'fara_comanda' : ($schimbat ? 'platita' : 'deja');
        };
        return [
            'checkout.session.completed' => $sesiune,
            'checkout.session.async_payment_succeeded' => $sesiune,
            'checkout.session.async_payment_failed' => static function (PDO $db, array $o): ?string {
                $c = self::comandaObiectului($db, $o);
                if ($c === null) {
                    return 'fara_comanda';
                }
                self::nota($db, (int) $c['id'], 'Plata cu cardul a eșuat (Stripe).', 'sistem:stripe');
                return 'esuata';
            },
            'checkout.session.expired' => static function (PDO $db, array $o): ?string {
                $c = self::comandaObiectului($db, $o);
                if ($c === null) {
                    return 'fara_comanda';
                }
                $db->prepare('UPDATE orders SET stripe_session_id = NULL WHERE id = ? AND stripe_session_id = ?')
                    ->execute([(int) $c['id'], (string) ($o['id'] ?? '')]);
                return 'expirata';
            },
            'payment_intent.succeeded' => static function (PDO $db, array $o): ?string {
                $c = self::comandaObiectului($db, $o);
                if ($c === null) {
                    return 'fara_comanda';
                }
                // O plată a noastră ori plata socotită a unei comenzi importate (de pildă una începută în WooCommerce și terminată după
                // mutare); pe suma și în moneda comenzii.
                $primit = (int) ($o['amount_received'] ?? $o['amount'] ?? -1);
                if ($primit !== self::subunitati((float) $c['total']) || !self::monedaBuna($db, $o)) {
                    error_log('ANDAXI-CMS: PaymentIntent ' . ($o['id'] ?? '') . ' pe altă sumă sau monedă decât comanda ' . $c['order_number']);
                    return 'alta_suma';
                }
                return self::marcheazaPlatita($db, $c, (float) $c['total'], '', (string) ($o['id'] ?? ''), 'webhook') ? 'platita' : 'deja';
            },
            'payment_intent.processing' => static fn (PDO $db, array $o): ?string => self::comandaObiectului($db, $o) !== null ? 'in_curs' : 'fara_comanda',
            'payment_intent.payment_failed' => static function (PDO $db, array $o): ?string {
                $c = self::comandaObiectului($db, $o);
                if ($c === null) {
                    return 'fara_comanda';
                }
                $motiv = trim((string) ($o['last_payment_error']['message'] ?? ''));
                self::nota($db, (int) $c['id'], 'O încercare de plată cu cardul a eșuat' . ($motiv !== '' ? ': ' . $motiv : '') . '.', 'sistem:stripe');
                return 'esuata';
            },
            'charge.refunded' => static function (PDO $db, array $o): ?string {
                $c = self::comandaObiectului($db, $o);
                if ($c === null) {
                    return 'fara_comanda';
                }
                self::noteazaRambursarea($db, $c, (int) ($o['amount_refunded'] ?? 0), (int) ($o['amount'] ?? 0));
                return 'rambursata';
            },
            'charge.refund.updated' => static function (PDO $db, array $o): ?string {
                $c = self::comandaObiectului($db, $o);
                if ($c === null) {
                    return 'fara_comanda';
                }
                if (in_array((string) ($o['status'] ?? ''), ['failed', 'canceled'], true)) {
                    self::nota($db, (int) $c['id'], 'Rambursarea ' . ($o['id'] ?? '') . ' n-a reușit (Stripe: ' . ($o['status'] ?? '') . ').', 'sistem:stripe');
                    return 'rambursare_esuata';
                }
                return 'rambursare_actualizata';
            },
            'charge.dispute.created' => static function (PDO $db, array $o): ?string {
                $c = self::comandaObiectului($db, $o);
                if ($c === null) {
                    return 'fara_comanda';
                }
                self::nota($db, (int) $c['id'], 'Clientul a contestat plata la bancă (disputa ' . ($o['id'] ?? '') . ', '
                    . number_format(((int) ($o['amount'] ?? 0)) / 100, 2, ',', '.') . ' lei). Răspunsul se dă din contul Stripe.', 'sistem:stripe');
                return 'disputa';
            },
            'charge.dispute.closed' => static function (PDO $db, array $o): ?string {
                $c = self::comandaObiectului($db, $o);
                if ($c === null) {
                    return 'fara_comanda';
                }
                $stare = (string) ($o['status'] ?? '');
                self::nota($db, (int) $c['id'], 'Disputa ' . ($o['id'] ?? '') . ' s-a încheiat: ' . ($stare === 'won' ? 'câștigată' : ($stare === 'lost' ? 'pierdută' : $stare)) . '.', 'sistem:stripe');
                return 'disputa_inchisa';
            },
        ];
    }

    // ───────────────────────────────────────────────────────────
    // Rambursarea
    // ───────────────────────────────────────────────────────────

    /**
     * Rambursarea totală de până acum, cum o spune Stripe (subunități): `wc_rambursat` = atât; toată suma → `refunded`
     * (`wc-refunded`), cu o notă la fiecare schimbare. Nu adună: o rambursare din panou și evenimentul ei dau aceeași cifră.
     *
     * @param array<string, mixed> $c
     */
    public static function noteazaRambursarea(PDO $db, array $c, int $rambursat, int $platit): void
    {
        $suma = round($rambursat / 100, 2);
        if ($suma <= round((float) ($c['wc_rambursat'] ?? 0), 2) + 0.001) {
            return;
        }
        $total = $platit > 0 && $rambursat >= $platit;
        // Valoarea de dinainte, citită și pusă în condiție (comparare și scriere): două apeluri deodată (webhook-ul și panoul) nu
        // scriu amândouă, iar emailul rambursării spune exact cât s-a rambursat acum.
        $q = $db->prepare('SELECT COALESCE(wc_rambursat, 0) FROM orders WHERE id = ?');
        $q->execute([(int) $c['id']]);
        $vechi = (string) $q->fetchColumn();
        $u = $db->prepare('UPDATE orders SET wc_rambursat = ?' . ($total ? ", status = 'refunded', payment_status = 'refunded', wc_status = 'wc-refunded'" : '')
            . ' WHERE id = ? AND COALESCE(wc_rambursat, 0) = ? AND COALESCE(wc_rambursat, 0) < ?');
        $u->execute([$suma, (int) $c['id'], $vechi, $suma]);
        if ($u->rowCount() === 1) {
            self::nota($db, (int) $c['id'], 'Rambursat prin Stripe, în total: ' . number_format($suma, 2, ',', '.') . ' lei'
                . ($total ? ' (toată plata)' : '') . '.', 'sistem:stripe');
            // Pista I: emailul „Comandă rambursată” (ca `customer_refunded_order` al WooCommerce), la fiecare rambursare.
            try {
                \App\Support\EmailAutomation::sendOrderTemplateById($db, Settings::all($db), (int) $c['id'], 'refunded', true, [
                    'refund_amount' => number_format(max(0.0, $suma - (float) $vechi), 2, ',', '.') . ' lei',
                    'refund_total' => number_format($suma, 2, ',', '.') . ' lei',
                ]);
            } catch (\Throwable $e) {
                error_log('ANDAXI-CMS: emailul rambursării comenzii ' . (int) $c['id'] . ' a eșuat (' . $e->getMessage() . ')');
            }
        }
    }

    /**
     * Rambursarea din panou: `$suma` (lei; null = tot ce a rămas) din plata comenzii, cu o cheie de idempotență (aceeași cerere
     * trimisă de două ori nu rambursează de două ori). Ce s-a plătit și ce s-a rambursat se citesc întâi de la Stripe (PaymentIntent-ul
     * cu încasarea lui): o rambursare de dinainte al cărei răspuns s-a pierdut ori una făcută din contul Stripe, încă fără eveniment,
     * se socotește, iar `wc_rambursat` se aliniază la Stripe. Cel mult plătit minus rambursat. O eroare de transport ori un 5xx la
     * rambursare: încă o încercare cu aceeași cheie (Stripe întoarce aceeași rambursare dacă prima s-a făcut).
     *
     * @param array<string, mixed> $c
     * @return array{rambursat: float, ramas: float}
     */
    public static function rambursare(PDO $db, array $c, ?float $suma, string $motiv, string $cheieIdempotenta): array
    {
        $chei = self::chei($db);
        if ($chei['secreta'] === '') {
            throw new RuntimeException('Plata cu cardul nu este configurată (cheia Stripe secretă lipsește).');
        }
        // Sub un lacăt pe comandă și pe rândul de acum: două cereri deodată (dublu-clic, două file) nu trec amândouă de verificarea sumei.
        $lacat = 'wc_stripe_rambursare_' . (int) $c['id'];
        $q = $db->prepare('SELECT GET_LOCK(?, 10)');
        $q->execute([$lacat]);
        if ((int) $q->fetchColumn() !== 1) {
            throw new RuntimeException('O altă rambursare a comenzii e în curs; reîncearcă în câteva secunde.');
        }
        try {
            $c = Comenzi::dupaId($db, (int) $c['id']) ?? $c;
            $intentie = trim((string) ($c['stripe_payment_intent_id'] ?? ''));
            if (!str_starts_with($intentie, 'pi_') || !in_array((string) ($c['payment_status'] ?? ''), ['paid', 'refunded'], true)) {
                throw new RuntimeException('Comanda nu are o plată cu cardul prin Stripe.');
            }
            $pi = StripeGateway::retrievePaymentIntent($chei['secreta'], $intentie, ['expand' => ['latest_charge']]);
            $incasare = is_array($pi['latest_charge'] ?? null) ? $pi['latest_charge'] : [];
            $platitBani = (int) ($pi['amount_received'] ?? 0);
            if ((string) ($pi['status'] ?? '') !== 'succeeded' || $platitBani <= 0 || $incasare === []) {
                throw new RuntimeException('Stripe nu arată o plată încasată pentru comandă (' . ($pi['status'] ?? '?') . ').');
            }
            $rambursatBani = (int) ($incasare['amount_refunded'] ?? 0);
            self::aliniazaRambursarea($db, $c, $rambursatBani, $platitBani);
            $ramas = round(($platitBani - $rambursatBani) / 100, 2);
            if ($ramas <= 0) {
                throw new RuntimeException('Plata comenzii a fost deja rambursată în întregime.');
            }
            $deRambursat = $suma === null ? $ramas : round($suma, 2);
            if ($deRambursat <= 0 || $deRambursat > $ramas + 0.001) {
                throw new RuntimeException('Suma de rambursat trebuie să fie între 0,01 și ' . number_format($ramas, 2, ',', '.') . ' lei'
                    . ($rambursatBani > 0 ? ' (s-au rambursat deja ' . number_format($rambursatBani / 100, 2, ',', '.') . ' lei)' : '') . '.');
            }
            $campuri = [
                'payment_intent' => $intentie,
                'amount' => (string) self::subunitati($deRambursat),
                'metadata[sursa]' => self::SURSA,
                'metadata[site]' => self::gazda(),
                'metadata[order_id]' => (string) $c['id'],
                'metadata[order_number]' => (string) $c['order_number'],
            ];
            $motiv = trim($motiv);
            if ($motiv !== '') {
                $campuri['metadata[motiv]'] = mb_substr($motiv, 0, 400);
            }
            try {
                $r = StripeGateway::createRefund($chei['secreta'], $campuri, $cheieIdempotenta);
            } catch (RuntimeException $e) {
                if ($e->getCode() !== 0 && $e->getCode() < 500) {
                    throw $e;
                }
                try {
                    $r = StripeGateway::createRefund($chei['secreta'], $campuri, $cheieIdempotenta);
                } catch (RuntimeException $e2) {
                    if ($e2->getCode() !== 0 && $e2->getCode() < 500) {
                        throw $e2;
                    }
                    throw new RuntimeException('Stripe nu a răspuns, deci nu știm dacă s-a rambursat. Verifică plata în contul Stripe '
                        . 'înainte să încerci din nou.');
                }
            }
            if (in_array((string) ($r['status'] ?? ''), ['failed', 'canceled'], true)) {
                throw new RuntimeException('Stripe a refuzat rambursarea (' . ($r['status'] ?? '') . ').');
            }
            $idRambursare = (string) ($r['id'] ?? '');
            // Aceeași cerere a doua oară (aceeași cheie de idempotență): Stripe întoarce rambursarea de atunci; nimic nou de notat.
            if ($idRambursare !== '' && self::areNota($db, (int) $c['id'], '(' . $idRambursare . ')')) {
                return ['rambursat' => $deRambursat, 'ramas' => $ramas];
            }
            self::nota($db, (int) $c['id'], 'Rambursare cerută din panou: ' . number_format($deRambursat, 2, ',', '.') . ' lei ('
                . $idRambursare . ')' . ($motiv !== '' ? '. Motiv: ' . mb_substr($motiv, 0, 400) : '') . '.', 'sistem:stripe');
            self::noteazaRambursarea($db, Comenzi::dupaId($db, (int) $c['id']) ?? $c, $rambursatBani + self::subunitati($deRambursat), $platitBani);
            return ['rambursat' => $deRambursat, 'ramas' => round($ramas - $deRambursat, 2)];
        } finally {
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lacat]);
        }
    }

    /**
     * `wc_rambursat` = ce spune Stripe acum (subunități), în ambele sensuri (o rambursare eșuată după ce a fost socotită scade
     * suma la loc): o notă la o schimbare; toată plata → `refunded`. Doar din rambursarea din panou, cu datele citite chiar atunci.
     *
     * @param array<string, mixed> $c
     */
    private static function aliniazaRambursarea(PDO $db, array $c, int $rambursat, int $platit): void
    {
        $suma = round($rambursat / 100, 2);
        $acum = round((float) ($c['wc_rambursat'] ?? 0), 2);
        if (abs($suma - $acum) < 0.005) {
            return;
        }
        if ($suma > $acum) {
            self::noteazaRambursarea($db, $c, $rambursat, $platit);
            return;
        }
        $db->prepare('UPDATE orders SET wc_rambursat = ? WHERE id = ?')->execute([$suma, (int) $c['id']]);
        self::nota($db, (int) $c['id'], 'Rambursat prin Stripe, în total (după Stripe, corectat): ' . number_format($suma, 2, ',', '.') . ' lei.',
            'sistem:stripe');
    }

    /** Comanda are o notă a plății cu cardul care conține `$bucata` (id-ul unei rambursări)? */
    private static function areNota(PDO $db, int $comanda, string $bucata): bool
    {
        $q = $db->prepare("SELECT 1 FROM order_notes WHERE order_id = ? AND autor = 'sistem:stripe' AND INSTR(nota, ?) > 0 LIMIT 1");
        $q->execute([$comanda, $bucata]);
        return $q->fetchColumn() !== false;
    }
}
