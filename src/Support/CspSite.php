<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Politica CSP a unui site cu cadrul capturat (adoptarea WordPress, pasul 6; INSTRUCTIUNI-BUILDER-C2 §6, lecțiile CB-02/N4,
 * CB-05, CB-09, CB-11, CB-12): o singură politică pe tot site-ul, trimisă din `public/index.php` chiar înaintea cache-ului de
 * pagini (ResponseCache::beginRequest), deci aceeași la MISS, la HIT și la 304. Nu depinde de nimic din cerere (nici de gazdă:
 * adresele sunt relative sau fixe), doar de cale, pentru varianta cardurilor embed (fără `frame-ancestors`: le încadrează alte
 * site-uri).
 *
 *  - `script-src 'self' 'inline-speculation-rules'`: niciun script inline (C nu lasă să ruleze niciun script capturat; datele
 *    stau în `ax-date`, inert), fără hash-uri, fără `'unsafe-inline'` și fără `'unsafe-eval'`; cuvântul pentru blocul
 *    `speculationrules`, care rămâne în pagini ca date (D3) și căruia Chromium îi aplică `script-src`;
 *  - `style-src 'self' 'unsafe-inline'` (Divi are stiluri inline), `img-src 'self' data:`, `font-src 'self' data:` (foile
 *    furnizorilor au fonturi de iconițe ca URI `data:`, de exemplu Swiper; un font nu rulează nimic), `connect-src
 *    'self'`, `frame-src` doar harta Google, `object-src 'none'`, `base-uri 'self'`, `form-action 'self'`, `worker-src 'none'`,
 *    `frame-ancestors 'self'`, `upgrade-insecure-requests`, `report-uri /_andaxi/raport`; plus sursele exacte din `tema.json` →
 *    `csp` (Tema::CSP_DIRECTIVE), iar `csp.mod` = `raport` o trimite ca `Content-Security-Policy-Report-Only` (copia de
 *    verificare, înainte de comutare);
 *  - trackerele active ale site-ului (Urmarire: declarate în pachet, cu identificatorul în privat) adaugă sursele lor exacte în
 *    `script-src`, `connect-src`, `img-src` și `frame-src` (singura cale prin care `script-src` primește o gazdă străină); fără
 *    trackere active politica e cea strictă de mai sus, neschimbată;
 *  - extensia pe rută (EXTENSII, RUTE_EXTINSE; pista A a mutării unui site WooCommerce, docs/MAGAZIN-WC.md): doar pe un site cu
 *    `wp-compat.json` → `magazin_wc` și doar pe checkout (`/checkout/…`, unde stă formularul Stripe încorporat al plății, pista
 *    H), politica primește sursele documentate ale Stripe.js și ale Checkout-ului (pagina CSP a Stripe: `script-src` js.stripe.com,
 *    *.js.stripe.com și checkout.stripe.com; `frame-src` aceleași plus hooks.stripe.com (3-D Secure) și Link (link.com,
 *    *.link.com); `connect-src` api.stripe.com, merchant-ui-api.stripe.com, checkout.stripe.com și Link; `img-src` *.stripe.com și
 *    *.link.com; `form-action` checkout.stripe.com, pentru plata fără JavaScript pe pagina Stripe). Paginile metodelor de plată din
 *    cont nu mai au extensia (decizia proprietarului, decembrie 2026: fără carduri
 *    salvate, paginile lor sunt 404). Lista e închisă (gazdele cu `*` doar aici, în cod: tema.json și trackerele nu pot lărgi
 *    `script-src`); pe orice altă cale și pe orice alt site politica e cea de mai sus, neschimbată;
 *  - `X-Content-Type-Options: nosniff` pe tot.
 *
 * Fără `tema.json` → `cadru` = `capturat` nu trimite nimic: site-urile de azi ies octet cu octet ca înainte (G-cmp).
 */
final class CspSite
{
    /** Harta Google Maps, singura sursă de iframe a cadrului capturat (ca lista albă a politicii HTML-ului capturat). */
    public const HARTA = 'https://www.google.com/maps/embed';

    /** Adresa rapoartelor CSP (RaportCsp, pasul 9a). */
    public const RAPORT = '/_andaxi/raport';

    /**
     * Extensiile închise ale politicii, pe directivă (pista A; folosite doar pe RUTE_EXTINSE, pe un site cu magazin_wc): `stripe` =
     * sursele documentate ale Stripe.js pentru Payment Element și Checkout Sessions (https; subdomeniile js.stripe.com, pe care
     * Stripe.js își încarcă bucățile, prin `*.js.stripe.com`, ca în pagina CSP a Stripe).
     *
     * @var array<string, array<string, list<string>>>
     */
    public const EXTENSII = [
        'stripe' => [
            'script-src' => ['https://js.stripe.com', 'https://*.js.stripe.com', 'https://checkout.stripe.com'],
            'frame-src' => ['https://js.stripe.com', 'https://*.js.stripe.com', 'https://hooks.stripe.com', 'https://checkout.stripe.com',
                'https://link.com', 'https://*.link.com'],
            'connect-src' => ['https://api.stripe.com', 'https://merchant-ui-api.stripe.com', 'https://checkout.stripe.com',
                'https://link.com', 'https://*.link.com'],
            'img-src' => ['https://*.stripe.com', 'https://*.link.com'],
            // Plata fără JavaScript: formularul de rezervă trimite la pagina Stripe (un 303 după POST, oprit de `form-action 'self'`).
            'form-action' => ['https://checkout.stripe.com'],
        ],
    ];

    /**
     * Căile cu o extensie (pista A; pista H a scos paginile metodelor de plată ale contului): prefixul căii (cu litere mici; se
     * potrivește calea însăși, fără „/” final, și tot ce e sub ea) → extensia din EXTENSII. Doar checkout-ul.
     *
     * @var array<string, string>
     */
    public const RUTE_EXTINSE = [
        '/checkout/' => 'stripe',
    ];

    /**
     * Politica, ca text de antet. `$embed`: varianta cardurilor embed (fără `frame-ancestors`).
     *
     * @param array<string, mixed> $extra sursele în plus, pe directivă (Tema::csp())
     * @param array<string, mixed> $urmarire sursele trackerelor active, pe directivă (Urmarire::csp())
     * @param string|null $extensie o cheie din EXTENSII (extensie()), sau null: politica fără extensie
     */
    public static function politica(bool $embed = false, array $extra = [], array $urmarire = [], ?string $extensie = null): string
    {
        $d = [
            'default-src' => ["'self'"],
            'script-src' => ["'self'", "'inline-speculation-rules'"],
            'style-src' => ["'self'", "'unsafe-inline'"],
            'img-src' => ["'self'", 'data:'],
            'font-src' => ["'self'", 'data:'],
            'connect-src' => ["'self'"],
            'media-src' => ["'self'"],
            'frame-src' => [self::HARTA],
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
            'worker-src' => ["'none'"],
        ];
        if (!$embed) {
            $d['frame-ancestors'] = ["'self'"];
        }
        foreach (Tema::CSP_DIRECTIVE as $dir) {
            foreach ((array) ($extra[$dir] ?? []) as $sursa) {
                if (is_string($sursa) && preg_match('#^https://[a-z0-9.-]+(?::[0-9]{2,5})?(?:/[A-Za-z0-9._~/-]*)?$#D', $sursa) === 1
                    && !in_array($sursa, $d[$dir], true)) {
                    $d[$dir][] = $sursa;
                }
            }
        }
        foreach (Urmarire::DIRECTIVE as $dir) {
            foreach ((array) ($urmarire[$dir] ?? []) as $sursa) {
                $bun = is_string($sursa) && (preg_match('#^https://[a-z0-9-]+(?:\.[a-z0-9-]+)+$#D', $sursa) === 1
                    || (in_array($dir, Urmarire::DIRECTIVE_STEA, true) && preg_match('#^https://\*(?:\.[a-z0-9-]+){2,}$#D', $sursa) === 1));
                if ($bun && !in_array($sursa, $d[$dir], true)) {
                    $d[$dir][] = $sursa;
                }
            }
        }
        foreach (self::EXTENSII[$extensie ?? ''] ?? [] as $dir => $surse) {
            foreach ($surse as $sursa) {
                if (isset($d[$dir]) && !in_array($sursa, $d[$dir], true)) {
                    $d[$dir][] = $sursa;
                }
            }
        }
        $parti = [];
        foreach ($d as $dir => $surse) {
            $parti[] = $dir . ' ' . implode(' ', $surse);
        }
        $parti[] = 'upgrade-insecure-requests';
        $parti[] = 'report-uri ' . self::RAPORT;
        return implode('; ', $parti);
    }

    /**
     * Politica previzualizării unei pagini capturate în editorul din admin (CadruCapturat::trimitePrevizualizare): cea a site-ului
     * cu sursele din `tema.json`, fără trackere (nicio sursă de la Urmarire), fără `report-uri` (încălcările din previzualizare nu
     * sunt ale vizitatorilor) și mereu aplicată (și când site-ul e în `csp.mod` = `raport`).
     */
    public static function politicaPrevizualizare(): string
    {
        return (string) preg_replace('/; report-uri [^;]*$/', '', self::politica(false, Tema::csp(), []));
    }

    /**
     * Extensia politicii pentru o adresă (pista A): cheia din EXTENSII, doar pe un site cu `wp-compat.json` → `magazin_wc`
     * (MagazinWc\Mod) și doar pe o cale din RUTE_EXTINSE; altfel null (politica fără extensie).
     */
    public static function extensie(string $uri): ?string
    {
        if (!MagazinWc\Mod::activ()) {
            return null;
        }
        $cale = strtolower((string) (parse_url($uri, PHP_URL_PATH) ?? ''));
        foreach (self::RUTE_EXTINSE as $prefix => $extensie) {
            if ($cale === rtrim($prefix, '/') || str_starts_with($cale, $prefix)) {
                return $extensie;
            }
        }
        return null;
    }

    /** O cale de card embed (`/<pagină>/embed/`, cu sau fără query). */
    public static function caleEmbed(string $uri): bool
    {
        $cale = (string) (parse_url($uri, PHP_URL_PATH) ?? '');
        return preg_match('#/embed/?$#', $cale) === 1 && $cale !== '/embed/' && $cale !== '/embed';
    }

    /**
     * Trimite antetele (pe cadrul capturat): politica, ca antet HTTP, și `nosniff`. Întoarce dacă a trimis ceva.
     */
    public static function trimite(string $uri, bool $raspunsCapturat = false): bool
    {
        if (Tema::cadru() !== 'capturat' || headers_sent()) {
            return false;
        }
        header('X-Content-Type-Options: nosniff');
        // Doar pe cadrul capturat (recenzia 2, R2-2): pe paginile CMS-ului însuși (adminul, contul, logarea, API-ul, paginile
        // pluginurilor) scripturile lor inline trebuie să ruleze, deci politica site-ului nu se trimite acolo. Cadrul răspunde
        // pe prima pagină, pe pagina generală, pe /contact și pe 404 (nicio rută); răspunsurile înghețate o cer singure.
        if (!$raspunsCapturat && !self::rutaCadru($uri, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'))) {
            return false;
        }
        $csp = Tema::csp();
        $antet = ($csp['mod'] ?? 'aplica') === 'raport' ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy';
        header($antet . ': ' . self::politica(self::caleEmbed($uri), $csp, Urmarire::csp(), self::extensie($uri)));
        return true;
    }

    /** Tiparele de rută pe care răspunde cadrul capturat (SiteController: home, customPage, contact). */
    public const RUTE_CADRU = ['/', '/{slug*}', '/contact'];

    /**
     * Cererea ajunge la cadrul capturat (o rută a lui sau nicio rută, deci 404-ul capturat)? După metoda cererii: un POST spre o
     * rută a CMS-ului fără pereche GET (`/admin/pages/save`, care poate răspunde cu formularul și mesajul refuzului) e al CMS-ului,
     * nu al cadrului; HEAD ca GET.
     */
    public static function rutaCadru(string $uri, string $metoda = 'GET'): bool
    {
        $cale = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        $metoda = strtoupper($metoda);
        try {
            $t = \App\Support\ImportWordPress\Captura\CopiereStatica::rutaCms($cale, $metoda === 'HEAD' ? 'GET' : $metoda);
        } catch (\Throwable) {
            return true; // la îndoială, politica strictă
        }
        return $t === null || in_array($t, self::RUTE_CADRU, true);
    }
}
