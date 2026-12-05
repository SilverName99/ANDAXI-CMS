<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Tema site-ului: `tema/tema.json` din dosarul site-ului (DateSite::dosar(); formatul pachetului: docs/PACHETE.md).
 * Doar date (JSON și fișiere CSS, imagini, fonturi, scripturile declarate), niciun PHP: tot ce face o temă trece pe
 * aici, prin cheile de mai jos, în punctele lor din `views/layout.php` și din câteva vederi de rezervă (GR-18, DB-01).
 *
 * **Fără `tema.json` (sau cu fiecare cheie la valoarea ei implicită) paginile ies octet cu octet ca înainte**: fiecare
 * cheie are ca implicit exact ce făcea nucleul (comparația cu Bioscem, G-cmp; tools/dev/test-pluginuri.php, T).
 *
 * | Cheie | Implicit | Ce face |
 * |---|---|---|
 * | `css` | `[]` | foi de stil ale temei (`/tema/…css`), după `app.css`, înaintea CSS-ului din Design |
 * | `incarca_app_css` | `true` | `false`: paginile publice nu mai încarcă `/assets/css/app.css` (adminul da, din layoutul lui) |
 * | `fonturi` | DM Sans și Playfair din nucleu | fonturile din nucleu (`/assets/vendor/fonturi/<familie>/<familie>.css`); `[]` = niciunul |
 * | `fonturi_google` | `false` | `true`: legătura spre Google Fonts (DM Sans, Playfair), ca înainte de WP-40 |
 * | `bootstrap` | `false` | `true`: Bootstrap 5.3.8 din nucleu (CSS în head, JS cu defer la final) |
 * | `js_final` | `[]` | scripturile temei (`/tema/…js`), cu defer, înainte de `</body>` |
 * | `main` | `container` | `lat`: `<main class="site-container">`, fără `.container` (secțiunile își pun singure containerul) |
 * | `flash` | `panou` | `bootstrap`: mesajele ca `.alert` într-un `.container` propriu |
 * | `buton_sus` | `false` | `true`: butonul „Înapoi sus” (ancora `#inceput-pagina`, apare după un ecran derulat) |
 * | `culoare_principala` | `#2f8d5b` | culoarea butoanelor paginilor de rezervă (404, linkul de plată, verificarea BT) și a bannerelor |
 * | `logo_meniu_mobil` | (lipsă) | `{candidati, implicit, alt}`: logo-ul sertarului `{{mobile_menu}}` (primul fișier care există) |
 * | `iconite_categorii` | (lipsă) | `[[cuvânt, svg], …]`: iconițele `{{product_categories}}`, încercate în ordine înaintea celei implicite |
 * | `css_inline` | `{}` | `{"pagina_succes": "pagina-succes.css"}`: un bloc `<style>` al nucleului înlocuit cu fișierul din `tema/` |
 * | `newsletter` | (lipsă) | `{logo, logo_alt, culori}`: înfățișarea șabloanelor de newsletter, a emailurilor de confirmare și a paginilor publice ale newsletterului (`newsletter()`) |
 * | `cadru` | `""` | `"capturat"`: paginile cu un document în `pagini_capturate` (un site mutat de pe WordPress pe drumul capturat) ies prin cadrul capturat (CadruCapturat), cu politica CSP a site-ului (CspSite) |
 * | `runtime` | `""` | `"divi4@1"`: versiunea runtime-ului compat, al cărei manifest (`public/assets/compat/divi4/v1/sloturi.json`) dă scripturile sloturilor |
 * | `runtime_seturi` | `[]` | `["comportament", "magazin_wc", "calendar"]`: grupurile de module în plus ale manifestului (`seturi`), adăugate la sfârșitul slotului final (pista A a mutării unui site WooCommerce, docs/MAGAZIN-WC.md) |
 * | `csp` | `{}` | `{"mod": "aplica" \| "raport", "<directivă>": ["<sursă https>", …]}`: politica pe cadrul capturat (`raport`: Report-Only, pe copia de verificare) și sursele ei în plus |
 * | `urmarire` | `[]` | trackerele site-ului adoptat (Urmarire): felul (`gtag`, `gtm`, `clarity`), categoria de acord, adresa scriptului cu `{id}`, sursele CSP exacte pe directivă, cookie-urile de șters la retragere; identificatorii stau în `privat/urmarire.json` (git-ignorat); pornesc doar după acord |
 * | `previzualizare` | `[390, 820, 1440]` | lățimile previzualizării paginilor capturate în admin (pasul 12) |
 *
 * Fișierele publice ale temei stau în pachet în `tema/public/` și se servesc la `/tema/…`: pe server din
 * `public/tema/` (le copiază acolo instalarea și fiecare actualizare a pachetului), în dezvoltare direct din pachet
 * (tools/dev/router.php). Adresele primesc `?v=<data fișierului>`. Pe server, un fișier al temei care nu a ajuns în
 * `public/tema/` nu intră în pagină (nimeni nu l-ar servi): o temă copiată pe jumătate lasă doar o foaie sau un
 * script lipsă, nu legături spre pagina 404 (`scripts/diagnostic.php --pachet` spune ce lipsește).
 *
 * O valoare greșită nu oprește site-ul: cheia rămâne la implicit (un element greșit dintr-o listă se scoate) și se scrie
 * un rând în jurnalul PHP. `tools/dev/verifica-pachet.php` refuză un pachet cu astfel de probleme (`valideaza()`).
 *
 * Rulează în pagini, după autoloader; folosește doar DateSite, Paths, SvgSigur și Urmarire.
 */
final class Tema
{
    public const FISIER = 'tema/tema.json';
    public const CULOARE_IMPLICITA = '#2f8d5b';
    public const BOOTSTRAP_CSS = '/assets/vendor/bootstrap/css/bootstrap.min.css';
    public const BOOTSTRAP_JS = '/assets/vendor/bootstrap/js/bootstrap.bundle.min.js';
    /** Foaia Google Fonts a cheii `fonturi_google` (DM Sans, Playfair): aceeași adresă ca în views/layout.php. */
    public const GOOGLE_FONTS_CSS = 'https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@600;700&display=swap';

    /** Valorile implicite: exact ce face nucleul fără temă. */
    public const IMPLICIT = [
        'css' => [],
        'incarca_app_css' => true,
        // WP-40 (SEO partea B, B6): fonturile paginilor publice (DM Sans, Playfair) din nucleu, nu de la Google Fonts: adresa
        // vizitatorului nu pleacă la un terț înainte de acordul pentru cookie-uri și pagina nu așteaptă alt server. Aceleași
        // familii și greutăți (fișierele pe care le dă Google pentru aceeași cerere), deci același aspect. Un site care
        // rămâne pe Google o spune în tema lui ("fonturi_google": true, "fonturi": []: site-urile existente, care își păstrează
        // fonturile de azi, decizia proprietarului din 5 nov 2026).
        'fonturi' => ['/assets/vendor/fonturi/dm-sans/dm-sans.css', '/assets/vendor/fonturi/playfair/playfair.css'],
        'fonturi_google' => false,
        'bootstrap' => false,
        'js_final' => [],
        'main' => 'container',
        'flash' => 'panou',
        'buton_sus' => false,
        'culoare_principala' => self::CULOARE_IMPLICITA,
        'logo_meniu_mobil' => null,
        'iconite_categorii' => null,
        'css_inline' => [],
        'newsletter' => null,
        // Pagina „Contul meu” a clientului logat (și intrarea în cont): `panou` = vederea nucleului (views/site/account.php),
        // `antet` = antetul mare cu numele, starea și statisticile, meniul cu iconițe și cardurile (views/site/account-antet.php,
        // pagina contului din codul vertij 9ab7999); înfățișarea ei (clasele `.acc-*`) o dă foaia temei.
        'pagina_cont' => 'panou',
        // Adoptarea WordPress pe drumul capturat (pasul 6): cadrul capturat, runtime-ul compat, CSP-ul lui, previzualizarea.
        'cadru' => '',
        'runtime' => '',
        'runtime_seturi' => [],
        'csp' => [],
        'urmarire' => [],
        'previzualizare' => [390, 820, 1440],
    ];

    /** Directivele CSP în care `csp` poate adăuga surse (restul politicii e fix, CspSite). */
    public const CSP_DIRECTIVE = ['img-src', 'connect-src', 'frame-src', 'font-src', 'media-src'];

    /**
     * Culorile implicite ale newsletterului (fără `newsletter.culori` în temă): o paletă neutră. Cheile: `principala`
     * (titlurile pe fundal, butoanele), `inchisa` (titlurile pe alb, codul cuponului), `fundal_deschis` (subsolul, citatul),
     * `text`, `text_secundar`, `linie` (separatorul cardurilor).
     */
    public const CULORI_NEWSLETTER = [
        'principala' => '#0f766e',
        'inchisa' => '#134e4a',
        'fundal_deschis' => '#f0fdfa',
        'text' => '#1f2937',
        'text_secundar' => '#64748b',
        'linie' => '#e2e8f0',
    ];

    /** Blocurile `<style>` ale nucleului pe care o temă le poate înlocui (`css_inline`). */
    public const BLOCURI_INLINE = ['pagina_succes'];

    /** @var array<string, mixed>|null */
    private static ?array $valori = null;
    /** @var list<string> */
    private static array $probleme = [];
    /** @var array<string, string> */
    private static array $continutInline = [];

    // -----------------------------------------------------------------
    // Cheile, pentru vederi
    // -----------------------------------------------------------------

    /** @return list<string> adresele foilor de stil ale temei (`/tema/…css`) */
    public static function css(): array
    {
        return self::existente((array) self::valori()['css']);
    }

    public static function incarcaAppCss(): bool
    {
        return (bool) self::valori()['incarca_app_css'];
    }

    /** @return list<string> foile de stil ale fonturilor din nucleu */
    public static function fonturi(): array
    {
        return self::existente((array) self::valori()['fonturi']);
    }

    public static function fonturiGoogle(): bool
    {
        return (bool) self::valori()['fonturi_google'];
    }

    public static function bootstrap(): bool
    {
        return (bool) self::valori()['bootstrap'];
    }

    /**
     * Foile de stil ale paginilor publice, exact cele din `<head>`-ul lui views/layout.php și în aceeași ordine: Google
     * Fonts (`fonturi_google`), fonturile din nucleu (`fonturi`), Bootstrap (`bootstrap`), `app.css` (`incarca_app_css`,
     * cu `?v=<data fișierului>` și, ca în layout, `&v=<$versiune>`: ResponseCache::assetVersionToken) și foile temei
     * (`css`). Fără temă: DM Sans, Playfair și app.css. CSS-ul din Design (antet, meniu, subsol) vine în pagină după ele.
     *
     * O folosește previzualizarea din Admin → Antet, subsol și meniu (views/admin/design-site.php), ca antetul să se vadă
     * acolo cu stilurile site-ului. Layoutul își scrie etichetele singur (pagina publică rămâne octet cu octet aceeași);
     * testul temei (tools/dev/test-pluginuri.php, T) verifică pe fiecare temă că lista de aici e cea din pagina publică.
     *
     * @return list<string> adresele, în ordine (neescapate pentru HTML)
     */
    public static function foiDeStil(string $versiune = ''): array
    {
        $foi = self::fonturiGoogle() ? [self::GOOGLE_FONTS_CSS] : [];
        foreach (self::fonturi() as $font) {
            $foi[] = self::url($font);
        }
        if (self::bootstrap()) {
            $foi[] = self::url(self::BOOTSTRAP_CSS);
        }
        if (self::incarcaAppCss()) {
            $foi[] = '/assets/css/app.css?v=' . (@filemtime(Paths::public('assets/css/app.css')) ?: time())
                . ($versiune !== '' ? '&v=' . urlencode($versiune) : '');
        }
        foreach (self::css() as $css) {
            $foi[] = self::url($css);
        }
        return $foi;
    }

    /** @return list<string> scripturile temei (`/tema/…js`), în ordine */
    public static function jsFinal(): array
    {
        return self::existente((array) self::valori()['js_final']);
    }

    /** `container` (implicit) sau `lat`. */
    public static function main(): string
    {
        return (string) self::valori()['main'];
    }

    /** Clasa lui `<main>` după cheia `main`. */
    public static function clasaMain(): string
    {
        return self::main() === 'lat' ? 'site-container' : 'container site-container';
    }

    /** `panou` (implicit) sau `bootstrap`. */
    public static function flash(): string
    {
        return (string) self::valori()['flash'];
    }

    /** `panou` (implicit: vederea nucleului) sau `antet` (pagina contului cu antet, din vertij). */
    public static function paginaCont(): string
    {
        return (string) self::valori()['pagina_cont'];
    }

    /** `""` (implicit: paginile nucleului) sau `"capturat"` (cadrul paginilor capturate, pasul 6). */
    public static function cadru(): string
    {
        return (string) self::valori()['cadru'];
    }

    /** Versiunea runtime-ului compat (`divi4@1`), sau `""`. */
    public static function runtime(): string
    {
        return (string) self::valori()['runtime'];
    }

    /** @return list<string> grupurile de module în plus ale runtime-ului (`runtime_seturi`; manifestul → `seturi`), sau [] */
    public static function runtimeSeturi(): array
    {
        return array_values(array_map('strval', (array) self::valori()['runtime_seturi']));
    }

    /** @return array{mod?: string, img-src?: list<string>, connect-src?: list<string>, frame-src?: list<string>, font-src?: list<string>, media-src?: list<string>} */
    public static function csp(): array
    {
        return (array) self::valori()['csp'];
    }

    /** @return list<int> lățimile previzualizării paginilor capturate (pasul 12) */
    public static function previzualizare(): array
    {
        return array_map('intval', (array) self::valori()['previzualizare']);
    }

    public static function butonSus(): bool
    {
        return (bool) self::valori()['buton_sus'];
    }

    /** Culoarea principală a paginilor de rezervă (`#rgb` sau `#rrggbb`, deja verificată). */
    public static function culoarePrincipala(): string
    {
        return (string) self::valori()['culoare_principala'];
    }

    /**
     * Logo-ul sertarului de meniu mobil al temei: primul candidat care există ca fișier, altfel cel implicit, cu textul
     * lui alternativ. Null fără cheia în temă (atunci layoutul face ce făcea înainte).
     *
     * @return array{cale: string, alt: string}|null
     */
    public static function logoMeniuMobil(): ?array
    {
        $logo = self::valori()['logo_meniu_mobil'];
        if (!is_array($logo)) {
            return null;
        }
        // Un fișier al temei (/tema/…) primește versiunea, ca orice fișier al temei; pozele din galerie rămân ca azi.
        $adresa = static fn (string $cale): string => str_starts_with($cale, '/tema/') ? self::url($cale) : $cale;
        foreach ((array) $logo['candidati'] as $candidat) {
            $fisier = self::fisierPublic((string) $candidat);
            if ($fisier !== null && is_file($fisier)) {
                return ['cale' => $adresa((string) $candidat), 'alt' => (string) $logo['alt']];
            }
        }
        return ['cale' => $adresa((string) $logo['implicit']), 'alt' => (string) $logo['alt']];
    }

    /**
     * Iconițele categoriilor ale temei, `[cuvânt, svg]` în ordine (fiecare svg trecut prin SvgSigur::fragment). Null
     * fără cheia în temă (atunci HomeSections folosește lista lui).
     *
     * @return list<array{0: string, 1: string}>|null
     */
    public static function iconiteCategorii(): ?array
    {
        $perechi = self::valori()['iconite_categorii'];
        return is_array($perechi) ? $perechi : null;
    }

    /**
     * Înfățișarea newsletterului (șabloanele din builder, emailul de confirmare a abonării și cel cu linkul de dezabonare,
     * paginile publice de confirmare și dezabonare): logo-ul (o adresă a site-ului, PNG sau JPEG: WebP nu apare în
     * Outlook), textul lui alternativ și cele șase culori. Fără cheia în temă: fără logo, paleta neutră
     * (CULORI_NEWSLETTER); o culoare lipsă din temă rămâne cea neutră.
     *
     * @return array{logo: ?string, logo_alt: string, culori: array<string, string>}
     */
    public static function newsletter(): array
    {
        $tema = self::valori()['newsletter'];
        $tema = is_array($tema) ? $tema : [];
        return [
            'logo' => isset($tema['logo']) && is_string($tema['logo']) ? $tema['logo'] : null,
            'logo_alt' => isset($tema['logo_alt']) && is_string($tema['logo_alt']) ? $tema['logo_alt'] : '',
            'culori' => array_merge(self::CULORI_NEWSLETTER, (array) ($tema['culori'] ?? [])),
        ];
    }

    /**
     * Conținutul unui bloc `<style>` al nucleului: fișierul temei (`css_inline.<nume>`, din `tema/`), altfel $implicit.
     * Un fișier care lipsește sau conține `</style` nu se folosește (rândul din jurnal îl scrie valori()).
     */
    public static function cssInline(string $nume, string $implicit): string
    {
        $harta = (array) self::valori()['css_inline'];
        if (!isset($harta[$nume])) {
            return $implicit;
        }
        return self::$continutInline[$nume] ?? $implicit;
    }

    /**
     * Adresa unui fișier public al temei sau al nucleului, cu `?v=<data fișierului>` (o temă schimbată ajunge imediat
     * la vizitatori, fără cache vechi). Fără fișier, adresa rămâne fără versiune.
     */
    public static function url(string $cale): string
    {
        $fisier = self::fisierPublic($cale);
        $data = $fisier !== null ? @filemtime($fisier) : false;
        return $cale . ($data !== false ? '?v=' . $data : '');
    }

    /**
     * Fișierul de pe disc care servește o adresă publică (`/tema/…`, `/assets/…`, `/uploads/…`), sau null pentru o
     * adresă care nu e una dintre acestea (sau are „..”, „//”). Fișierul poate să nu existe (cine îl folosește verifică
     * cu is_file). `/tema/…`: `public/tema/` din docroot, singurul pe care îl servește serverul web; doar sub
     * tools/dev/router.php, care servește `/tema/…` direct din `tema/public/` al pachetului și o spune prin constanta
     * `ANDAXI_DEV_TEMA_DIN_PACHET` (dosarul acela), un fișier care lipsește din `public/tema/` se ia de acolo.
     */
    public static function fisierPublic(string $cale): ?string
    {
        if (preg_match('#^/(tema|assets|uploads)/((?:[A-Za-z0-9_][A-Za-z0-9._-]*/)*[A-Za-z0-9_][A-Za-z0-9._-]*)$#', $cale, $m) !== 1
            || str_contains($m[2], '..')) {
            return null;
        }
        if ($m[1] === 'uploads') {
            return Paths::uploads($m[2]);
        }
        if ($m[1] === 'assets') {
            return Paths::public('assets/' . $m[2]);
        }
        $dinDocroot = Paths::public('tema/' . $m[2]);
        $servitDinPachet = defined('ANDAXI_DEV_TEMA_DIN_PACHET') ? (string) constant('ANDAXI_DEV_TEMA_DIN_PACHET') : '';
        if (is_file($dinDocroot) || $servitDinPachet === '') {
            return $dinDocroot;
        }
        return $servitDinPachet . '/' . $m[2];
    }

    // -----------------------------------------------------------------
    // Citirea și verificarea
    // -----------------------------------------------------------------

    /**
     * Valorile temei site-ului, verificate și completate cu cele implicite (o dată pe cerere).
     *
     * @return array<string, mixed>
     */
    public static function valori(): array
    {
        if (self::$valori !== null) {
            return self::$valori;
        }
        $dosar = DateSite::dosar();
        $brut = is_file($dosar . '/' . self::FISIER) ? DateSite::json(self::FISIER) : [];
        [$valori, $probleme] = self::valideaza($brut, $dosar, false);
        self::$probleme = $probleme;
        self::$continutInline = [];
        foreach ((array) $valori['css_inline'] as $nume => $fisier) {
            $continut = @file_get_contents($dosar . '/tema/' . $fisier);
            if (is_string($continut)) {
                self::$continutInline[(string) $nume] = $continut;
            }
        }
        if ($probleme !== []) {
            error_log('ANDAXI-CMS: ' . $dosar . '/' . self::FISIER . ': ' . implode('; ', $probleme) . ' (se folosesc valorile implicite).');
        }
        return self::$valori = $valori;
    }

    /** @return list<string> ce nu e în regulă în tema site-ului (gol = nimic) */
    public static function probleme(): array
    {
        self::valori();
        return self::$probleme;
    }

    /**
     * Verifică un `tema.json` citit (`$brut`) față de pachetul din `$dosarPachet`. Întoarce valorile de folosit (fiecare
     * cheie greșită la implicit, elementele greșite ale listelor scoase) și problemele găsite. `$strict` (unealta de
     * verificare): fișierele temei se caută doar în pachet (`tema/public/`), nu și în `public/tema/`.
     *
     * @param array<mixed> $brut
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public static function valideaza(array $brut, string $dosarPachet, bool $strict = true): array
    {
        $valori = self::IMPLICIT;
        $probleme = [];
        if ($brut !== [] && array_is_list($brut)) {
            return [$valori, ['tema.json trebuie să fie un obiect JSON, nu o listă']];
        }
        $dosarPachet = rtrim($dosarPachet, '/');
        $existaInTema = static function (string $relativ) use ($dosarPachet, $strict): bool {
            return is_file($dosarPachet . '/tema/public/' . $relativ) || (!$strict && is_file(Paths::public('tema/' . $relativ)));
        };
        foreach ($brut as $cheie => $valoare) {
            $cheie = (string) $cheie;
            if (str_starts_with($cheie, '_')) {
                continue;
            }
            if (!array_key_exists($cheie, self::IMPLICIT)) {
                $probleme[] = 'cheie necunoscută „' . $cheie . '”';
                continue;
            }
            switch ($cheie) {
                case 'incarca_app_css':
                case 'fonturi_google':
                case 'bootstrap':
                case 'buton_sus':
                    if (is_bool($valoare)) {
                        $valori[$cheie] = $valoare;
                    } else {
                        $probleme[] = $cheie . ' trebuie să fie true sau false';
                    }
                    break;
                case 'main':
                case 'flash':
                case 'pagina_cont':
                    $permise = match ($cheie) {
                        'main' => ['container', 'lat'],
                        'flash' => ['panou', 'bootstrap'],
                        default => ['panou', 'antet'],
                    };
                    if (is_string($valoare) && in_array($valoare, $permise, true)) {
                        $valori[$cheie] = $valoare;
                    } else {
                        $probleme[] = $cheie . ' trebuie să fie una dintre: ' . implode(', ', $permise);
                    }
                    break;
                case 'culoare_principala':
                    if (is_string($valoare) && preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $valoare) === 1) {
                        $valori[$cheie] = $valoare;
                    } else {
                        $probleme[] = 'culoare_principala trebuie să fie o culoare #rgb sau #rrggbb';
                    }
                    break;
                case 'css':
                case 'js_final':
                    $extensie = $cheie === 'css' ? 'css' : 'js';
                    $lista = [];
                    foreach (self::lista($valoare, $cheie, $probleme) as $adresa) {
                        $relativ = self::relativTema($adresa, $extensie);
                        if ($relativ === null) {
                            $probleme[] = $cheie . ': „' . $adresa . '” nu e o adresă /tema/….' . $extensie;
                        } elseif (!$existaInTema($relativ)) {
                            $probleme[] = $cheie . ': „' . $adresa . '” lipsește din tema/public/';
                        } else {
                            $lista[] = $adresa;
                        }
                    }
                    $valori[$cheie] = $lista;
                    break;
                case 'fonturi':
                    $lista = [];
                    $problemeInainte = count($probleme);
                    foreach (self::lista($valoare, $cheie, $probleme) as $adresa) {
                        if (preg_match('#^/assets/vendor/fonturi/([a-z0-9-]+)/\1\.css$#', $adresa) !== 1) {
                            $probleme[] = 'fonturi: „' . $adresa . '” nu e un font din nucleu (/assets/vendor/fonturi/<familie>/<familie>.css)';
                        } elseif (!is_file(Paths::public(ltrim($adresa, '/')))) {
                            $probleme[] = 'fonturi: „' . $adresa . '” nu există în nucleu';
                        } else {
                            $lista[] = $adresa;
                        }
                    }
                    // O listă doar cu adrese greșite lasă fonturile implicite (din WP-40 implicitul nu mai e gol); `[]` scris
                    // de mână rămâne „fără fonturi din nucleu”.
                    if ($lista !== [] || count($probleme) === $problemeInainte) {
                        $valori[$cheie] = $lista;
                    }
                    break;
                case 'logo_meniu_mobil':
                    $logo = self::logoValid($valoare);
                    if (is_string($logo)) {
                        $probleme[] = 'logo_meniu_mobil: ' . $logo;
                    } else {
                        $valori[$cheie] = $logo;
                    }
                    break;
                case 'iconite_categorii':
                    if (!is_array($valoare) || ($valoare !== [] && !array_is_list($valoare))) {
                        $probleme[] = 'iconite_categorii trebuie să fie o listă de perechi [cuvânt, svg]';
                        break;
                    }
                    $perechi = [];
                    foreach ($valoare as $i => $pereche) {
                        if (!is_array($pereche) || count($pereche) !== 2 || !array_is_list($pereche)
                            || !is_string($pereche[0]) || !is_string($pereche[1])) {
                            $probleme[] = 'iconite_categorii[' . $i . '] nu e o pereche [cuvânt, svg]';
                            continue;
                        }
                        if (preg_match('/^[a-z0-9][a-z0-9 -]*$/', $pereche[0]) !== 1) {
                            $probleme[] = 'iconite_categorii[' . $i . ']: cuvântul „' . $pereche[0] . '” trebuie scris cu litere mici, fără diacritice';
                            continue;
                        }
                        $problema = SvgSigur::problemaFragment($pereche[1]);
                        if ($problema !== null) {
                            $probleme[] = 'iconite_categorii[' . $i . '] („' . $pereche[0] . '”): ' . $problema;
                            continue;
                        }
                        $perechi[] = [$pereche[0], $pereche[1]];
                    }
                    $valori[$cheie] = $perechi;
                    break;
                case 'newsletter':
                    $newsletter = self::newsletterValid($valoare);
                    if (is_string($newsletter)) {
                        $probleme[] = 'newsletter: ' . $newsletter;
                    } else {
                        $valori[$cheie] = $newsletter;
                    }
                    break;
                case 'cadru':
                    if (is_string($valoare) && in_array($valoare, ['', 'capturat'], true)) {
                        $valori[$cheie] = $valoare;
                    } else {
                        $probleme[] = 'cadru trebuie să fie "" sau "capturat"';
                    }
                    break;
                case 'runtime':
                    if ($valoare === '') {
                        $valori[$cheie] = '';
                    } elseif (is_string($valoare) && preg_match('/^([a-z0-9]{2,20})@([1-9][0-9]{0,2})$/D', $valoare, $mr) === 1
                        && is_file(Paths::public('assets/compat/' . $mr[1] . '/v' . $mr[2] . '/sloturi.json'))) {
                        $valori[$cheie] = $valoare;
                    } else {
                        $probleme[] = 'runtime: „' . (is_string($valoare) ? $valoare : gettype($valoare)) . '” nu e o versiune a runtime-ului compat '
                            . '(<dialect>@<versiune>, cu public/assets/compat/<dialect>/v<versiune>/sloturi.json)';
                    }
                    break;
                case 'runtime_seturi':
                    if (is_array($valoare) && array_is_list($valoare) && count($valoare) <= 10
                        && array_filter($valoare, static fn (mixed $x): bool => !is_string($x) || preg_match('/^[a-z_]{2,40}$/D', $x) !== 1) === []
                        && count(array_unique($valoare)) === count($valoare)) {
                        $valori[$cheie] = $valoare; // seturile lor în manifestul runtime-ului: după bucla cheilor
                    } else {
                        $probleme[] = 'runtime_seturi trebuie să fie o listă de nume de seturi (litere mici și „_”), fiecare o dată';
                    }
                    break;
                case 'csp':
                    if (!is_array($valoare) || ($valoare !== [] && array_is_list($valoare))) {
                        $probleme[] = 'csp trebuie să fie un obiect {"mod": "aplica"|"raport", "<directivă>": ["<sursă>", …]}';
                        break;
                    }
                    $csp = [];
                    foreach ($valoare as $dir => $surse) {
                        $dir = (string) $dir;
                        if ($dir === 'mod') {
                            if (in_array($surse, ['aplica', 'raport'], true)) {
                                $csp['mod'] = $surse;
                            } else {
                                $probleme[] = 'csp.mod trebuie să fie "aplica" sau "raport"';
                            }
                            continue;
                        }
                        if (!in_array($dir, self::CSP_DIRECTIVE, true)) {
                            $probleme[] = 'csp: directiva „' . $dir . '” nu se poate lărgi (doar ' . implode(', ', self::CSP_DIRECTIVE) . ')';
                            continue;
                        }
                        foreach (is_array($surse) && array_is_list($surse) ? $surse : [null] as $sursa) {
                            // O sursă: o adresă https cu gazdă exactă (fără `*`) și, eventual, o cale; nimic care să închidă directiva.
                            if (is_string($sursa) && preg_match('#^https://[a-z0-9.-]+(?::[0-9]{2,5})?(?:/[A-Za-z0-9._~/-]*)?$#D', $sursa) === 1) {
                                $csp[$dir][] = $sursa;
                            } else {
                                $probleme[] = 'csp.' . $dir . ': „' . (is_string($sursa) ? mb_substr($sursa, 0, 60) : gettype($sursa)) . '” nu e o sursă https exactă';
                            }
                        }
                    }
                    $valori[$cheie] = $csp;
                    break;
                case 'urmarire':
                    [$valori[$cheie], $pb] = Urmarire::valideaza($valoare);
                    array_push($probleme, ...$pb);
                    break;
                case 'previzualizare':
                    if (is_array($valoare) && $valoare !== [] && array_is_list($valoare) && count($valoare) <= 6
                        && array_filter($valoare, static fn (mixed $l): bool => !is_int($l) || $l < 240 || $l > 3840) === []) {
                        $valori[$cheie] = $valoare;
                    } else {
                        $probleme[] = 'previzualizare trebuie să fie o listă de 1–6 lățimi întregi (240–3840)';
                    }
                    break;
                case 'css_inline':
                    if (!is_array($valoare) || ($valoare !== [] && array_is_list($valoare))) {
                        $probleme[] = 'css_inline trebuie să fie un obiect {"bloc": "fișier.css"}';
                        break;
                    }
                    $harta = [];
                    foreach ($valoare as $bloc => $fisier) {
                        $bloc = (string) $bloc;
                        if (!in_array($bloc, self::BLOCURI_INLINE, true)) {
                            $probleme[] = 'css_inline: blocul necunoscut „' . $bloc . '” (se pot înlocui: ' . implode(', ', self::BLOCURI_INLINE) . ')';
                        } elseif (!is_string($fisier) || preg_match('/^[a-z0-9][a-z0-9_-]*\.css$/', $fisier) !== 1) {
                            $probleme[] = 'css_inline.' . $bloc . ' trebuie să fie numele unui fișier .css din tema/';
                        } elseif (!is_file($dosarPachet . '/tema/' . $fisier)) {
                            $probleme[] = 'css_inline.' . $bloc . ': tema/' . $fisier . ' lipsește';
                        } elseif (preg_match('#</style#i', (string) file_get_contents($dosarPachet . '/tema/' . $fisier)) === 1) {
                            $probleme[] = 'css_inline.' . $bloc . ': tema/' . $fisier . ' conține „</style”';
                        } else {
                            $harta[$bloc] = $fisier;
                        }
                    }
                    $valori[$cheie] = $harta;
                    break;
            }
        }
        // runtime_seturi: fiecare set e în manifestul runtime-ului ales (manifestul → `seturi`); fără runtime, niciunul.
        if ($valori['runtime_seturi'] !== []) {
            $mr = [];
            $manifest = preg_match('/^([a-z0-9]{2,20})@([1-9][0-9]{0,2})$/D', (string) $valori['runtime'], $mr) === 1
                ? json_decode((string) @file_get_contents(Paths::public('assets/compat/' . $mr[1] . '/v' . $mr[2] . '/sloturi.json')), true) : null;
            $seturi = is_array($manifest) && is_array($manifest['seturi'] ?? null) ? $manifest['seturi'] : [];
            $necunoscute = array_values(array_filter($valori['runtime_seturi'], static fn (string $x): bool => !isset($seturi[$x])));
            if ($valori['runtime'] === '' || $necunoscute !== []) {
                $probleme[] = 'runtime_seturi: ' . ($valori['runtime'] === '' ? 'cere un runtime' : 'setul „' . $necunoscute[0] . '” nu e în manifestul runtime-ului '
                    . $valori['runtime']);
                $valori['runtime_seturi'] = [];
            }
        }
        return [$valori, $probleme];
    }

    /** Doar pentru teste și unelte: uită tema citită (alt dosar, fișiere schimbate). */
    public static function reseteaza(): void
    {
        self::$valori = null;
        self::$probleme = [];
        self::$continutInline = [];
    }

    // -----------------------------------------------------------------

    /** Calea din `tema/public/` a unei adrese `/tema/<cale>.<extensie>`, sau null. */
    public static function relativTema(string $adresa, string $extensie): ?string
    {
        if (preg_match('#^/tema/((?:[A-Za-z0-9_][A-Za-z0-9._-]*/)*[A-Za-z0-9_][A-Za-z0-9._-]*\.' . preg_quote($extensie, '#') . ')$#', $adresa, $m) !== 1
            || str_contains($m[1], '..')) {
            return null;
        }
        return $m[1];
    }

    /**
     * @param list<string> $probleme
     * @return list<string>
     */
    private static function lista(mixed $valoare, string $cheie, array &$probleme): array
    {
        if (!is_array($valoare) || ($valoare !== [] && !array_is_list($valoare))) {
            $probleme[] = $cheie . ' trebuie să fie o listă de adrese';
            return [];
        }
        $lista = [];
        foreach ($valoare as $element) {
            if (!is_string($element)) {
                $probleme[] = $cheie . ': un element nu e text';
                continue;
            }
            $lista[] = $element;
        }
        return $lista;
    }

    /** @return array{candidati: list<string>, implicit: string, alt: string}|string valoarea bună sau problema */
    private static function logoValid(mixed $valoare): array|string
    {
        if (!is_array($valoare) || array_is_list($valoare)) {
            return 'trebuie să fie un obiect {candidati, implicit, alt}';
        }
        $necunoscute = array_diff(array_filter(array_keys($valoare), static fn ($k): bool => !str_starts_with((string) $k, '_')),
            ['candidati', 'implicit', 'alt']);
        if ($necunoscute !== []) {
            return 'chei necunoscute: ' . implode(', ', $necunoscute);
        }
        $candidati = $valoare['candidati'] ?? null;
        if (!is_array($candidati) || ($candidati !== [] && !array_is_list($candidati))) {
            return 'candidati trebuie să fie o listă de adrese';
        }
        foreach (array_merge($candidati, [$valoare['implicit'] ?? null]) as $adresa) {
            if (!is_string($adresa) || self::fisierPublic($adresa) === null) {
                return 'adresa „' . (is_string($adresa) ? $adresa : gettype($adresa)) . '” nu e o adresă /uploads/…, /tema/… sau /assets/…';
            }
        }
        if (!is_string($valoare['alt'] ?? null)) {
            return 'alt (textul alternativ) lipsește';
        }
        return ['candidati' => array_values(array_map('strval', $candidati)), 'implicit' => (string) $valoare['implicit'],
            'alt' => (string) $valoare['alt']];
    }

    /** @return array{logo?: string, logo_alt?: string, culori: array<string, string>}|string valoarea bună sau problema */
    private static function newsletterValid(mixed $valoare): array|string
    {
        if (!is_array($valoare) || array_is_list($valoare)) {
            return 'trebuie să fie un obiect {logo, logo_alt, culori}';
        }
        $necunoscute = array_diff(array_filter(array_keys($valoare), static fn ($k): bool => !str_starts_with((string) $k, '_')),
            ['logo', 'logo_alt', 'culori']);
        if ($necunoscute !== []) {
            return 'chei necunoscute: ' . implode(', ', $necunoscute);
        }
        $bun = ['culori' => []];
        if (array_key_exists('logo', $valoare)) {
            $logo = $valoare['logo'];
            if (!is_string($logo) || self::fisierPublic($logo) === null || preg_match('#\.(png|jpe?g|gif)$#i', $logo) !== 1) {
                return 'logo trebuie să fie o adresă /uploads/…, /tema/… sau /assets/… a unei poze PNG, JPEG sau GIF';
            }
            $bun['logo'] = $logo;
        }
        if (array_key_exists('logo_alt', $valoare)) {
            if (!is_string($valoare['logo_alt']) || mb_strlen($valoare['logo_alt']) > 120) {
                return 'logo_alt trebuie să fie un text de cel mult 120 de caractere';
            }
            $bun['logo_alt'] = $valoare['logo_alt'];
        }
        $culori = $valoare['culori'] ?? [];
        if (!is_array($culori) || ($culori !== [] && array_is_list($culori))) {
            return 'culori trebuie să fie un obiect {nume: "#rrggbb"}';
        }
        foreach ($culori as $nume => $culoare) {
            if (!array_key_exists((string) $nume, self::CULORI_NEWSLETTER)) {
                return 'culoarea necunoscută „' . $nume . '” (se pot da: ' . implode(', ', array_keys(self::CULORI_NEWSLETTER)) . ')';
            }
            if (!is_string($culoare) || preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $culoare) !== 1) {
                return 'culori.' . $nume . ' trebuie să fie o culoare #rgb sau #rrggbb';
            }
            $bun['culori'][(string) $nume] = $culoare;
        }
        return $bun;
    }

    /**
     * Doar adresele cu fișier servit (fisierPublic: pe server, cel din `public/tema/`), deci o temă copiată pe jumătate
     * pe server nu pune în pagină legături spre fișiere lipsă.
     *
     * @param array<mixed> $adrese
     * @return list<string>
     */
    private static function existente(array $adrese): array
    {
        $bune = [];
        foreach ($adrese as $adresa) {
            $fisier = self::fisierPublic((string) $adresa);
            if ($fisier !== null && is_file($fisier)) {
                $bune[] = (string) $adresa;
            } else {
                error_log('ANDAXI-CMS: tema: ' . $adresa . ' lipsește; nu se pune în pagină.');
            }
        }
        return $bune;
    }
}
