<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use Throwable;

/**
 * Șabloanele de pornire pentru un newsletter nou, cu înfățișarea magazinului:
 * logo, culorile site-ului și carduri de produs. Sunt făcute DOAR din blocurile
 * builderului (din 26 nov 2026 și blocurile „Logo” și „Produse”), deci după
 * alegere se modifică exact ca orice alt conținut.
 *
 * Din 30 nov 2026 (cerut de proprietar) șabloanele sunt refăcute, mai bogate: antetul cu logo (și meniul categoriilor),
 * o poză mare, eticheta mică deasupra titlului, butoane rotunjite, secțiunile pe culoarea deschisă a magazinului, cardurile
 * de produs albe pe ea și, la final, semnătura și datele de contact ale site-ului (emailul, telefonul și profilurile
 * sociale găsite în antetul și subsolul site-ului, ca datele structurate ale paginilor). Pozele pe care omul le pune pe
 * ale lui sunt poze de exemplu (POZE_EXEMPLU, desene neutre din public/assets/img/newsletter/): builderul le arată cu
 * eticheta „Imagine de exemplu”, iar lista de verificare dinaintea trimiterii spune „Ai lăsat imagini de exemplu”. Pozele
 * și butoanele au cheia `outlook` (lățimea pozei în pixeli, butonul într-un tabel; NewsletterService). Cheile șabloanelor
 * sunt aceleași (`noutati`, `oferta`, `sfat`, `anunt`); se schimbă doar punctul de pornire, nu emailurile făcute deja.
 * Cu pluginul blog, și trei șabloane pentru blog (grupul „blog”): articol nou, articolele lunii, articol recomandat cu alte
 * lecturi (blocul „Articole blog”, ArticoleEmail, ales la trimitere).
 *
 * Produsele din carduri sunt cele mai noi produse active, cu poză, alese în
 * blocul „Produse” („Aleg eu”); omul le poate schimba sau trece pe „Automat”.
 * Subsolul (datele firmei, de ce primește omul emailul, linkul de dezabonare)
 * NU e în șablon: se adaugă automat, personal, la trimitere
 * (NewsletterService::withNewsletterFooter); înainte de 26 nov șabloanele aveau
 * și un bloc de text cu numele magazinului, acum dublura lui.
 *
 * În codul comun (portat din codul vechi `42984c1`, `7123076`): logo-ul, textul
 * lui alternativ și culorile vin din tema pachetului site-ului (`tema/tema.json`
 * → `newsletter`, Tema::newsletter()); fără ele, fără logo și cu paleta neutră.
 * Numele magazinului e Brand::numeExpeditor (numele expeditorului emailurilor),
 * adresa site-ului din APP_URL, altfel Brand::gazda().
 */
final class NewsletterSabloane
{
    /** Începutul adresei pozelor de exemplu ale șabloanelor (aici și în cele simple din builder-script.php). */
    public const POZE_EXEMPLU = '/assets/img/newsletter/exemplu-';

    /** O culoare a temei (Tema::CULORI_NEWSLETTER: principala, inchisa, fundal_deschis, text, text_secundar, linie). */
    private static function culoare(string $nume): string
    {
        return (string) (Tema::newsletter()['culori'][$nume] ?? Tema::CULORI_NEWSLETTER[$nume]);
    }

    /**
     * @return array<string, array{titlu:string, descriere:string, grup:string, blocks:list<array>}>
     */
    public static function lista(PDO $db, array $settings): array
    {
        $produse = self::produse($db, 4);
        $numeMagazin = Brand::numeExpeditor($settings);
        // În codul comun: fără catalog pe site, șabloanele n-au carduri de produs, iar butoanele duc la prima pagină.
        $cuCatalog = Plugins::vizibil('catalog');
        $cuMagazin = Plugins::vizibil('magazin');
        $cuBlog = Plugins::vizibil('blog');
        $spreMagazin = $cuCatalog ? '/magazin' : '/';
        $spreBlog = $cuBlog ? '/blog' : '/';
        $antet = array_merge([self::logo()], $cuCatalog ? self::meniu($db) : []);
        // Finalul (semnătura, contactul); după o secțiune pe culoarea deschisă, cu o linie deasupra.
        $final = static fn (bool $dupaDeschis): array => self::final($numeMagazin, $settings, $dupaDeschis);

        $sabloane = [
            'noutati' => [
                'titlu' => 'Noutăți și produse',
                'descriere' => 'Logo, o poză mare, mesajul lunii, 4 produse pe carduri și buton spre magazin.',
                'grup' => 'magazin',
                'blocks' => array_merge(
                    $antet,
                    [
                        self::poza('banner', 'Noutățile lunii', $spreMagazin),
                        self::eticheta('Noutățile lunii'),
                        self::titluMare('Ce e nou la ' . $numeMagazin),
                        self::paragraf("Bună,\n\nScrie aici, în 2–3 fraze, vestea principală a lunii: un produs nou, o colecție, un sfat. Oamenii citesc pe telefon: fraze scurte, un singur mesaj."),
                        self::butonPrincipal($cuCatalog ? 'Vezi noutățile' : 'Vezi site-ul', $spreMagazin),
                    ],
                    $cuCatalog ? self::carduriProduse($produse, 'Produse recomandate') : self::treiNoutati(),
                    [self::butonPrincipal($cuCatalog ? 'Vezi tot magazinul' : 'Află mai multe', $spreMagazin, self::culoare('fundal_deschis'), 4, 36)],
                    $final(true)
                ),
            ],
            'oferta' => [
                'titlu' => 'Ofertă / reducere',
                'descriere' => 'Reducerea mare pe culoarea magazinului, o poză, codul de cupon, produsele în ofertă.',
                'grup' => 'magazin',
                'blocks' => array_merge(
                    [self::logo()],
                    [
                        self::titluPeCuloare('-20%', 64, 48, 36, 0),
                        self::textPeCuloare('la produsele selectate, doar până duminică', 20, 17, 4, 32),
                        self::poza('banner', 'Oferta lunii', $spreMagazin),
                        self::paragraf('Scrie aici pe scurt oferta: ce produse intră, până când e valabilă și cum se folosește codul.', 'center', 28, 8),
                    ],
                    $cuMagazin ? [[
                        'type' => 'coupon', 'code' => 'TOAMNA20', 'content' => 'Codul tău de reducere:', 'note' => 'Îl scrii în coș, la „Cod de reducere”.',
                        'align' => 'center', 'background' => '#ffffff', 'text_color' => self::culoare('text'), 'font_size' => 26,
                        'border_color' => self::culoare('principala'), 'code_background' => self::culoare('fundal_deschis'),
                        'code_color' => self::culoare('inchisa'), 'padding_top' => 12, 'padding_bottom' => 8, 'padding_left' => 40, 'padding_right' => 40,
                    ]] : [],
                    [
                        self::butonPrincipal($cuCatalog ? 'Cumpără acum' : 'Vezi site-ul', $spreMagazin, '#ffffff', 16, 16),
                        self::nota('Scrie aici condițiile ofertei: până când e valabilă, ce produse intră, dacă se cumulează cu alte reduceri.'),
                    ],
                    $cuCatalog ? self::carduriProduse(array_slice($produse, 0, 2), 'În ofertă') : [],
                    $final($cuCatalog)
                ),
            ],
            'sfat' => [
                'titlu' => 'Sfat / articol',
                'descriere' => 'O poză, un sfat util, un citat, link spre blog și două produse recomandate.',
                'grup' => 'magazin',
                'blocks' => array_merge(
                    [self::logo()],
                    [
                        self::poza('articol', 'Sfatul săptămânii', $spreBlog),
                        self::eticheta('Sfatul săptămânii'),
                        self::titluMare('Un sfat pentru săptămâna aceasta'),
                        self::paragraf("Scrie aici sfatul tău, în 3–4 rânduri. Oamenii citesc pe telefon: fraze scurte, un singur mesaj.\n\nPoți pune și un link spre articolul întreg de pe blog.", 'left'),
                        [
                            'type' => 'quote', 'content' => 'Un citat scurt sau părerea unui client.', 'author' => 'Numele clientului',
                            'align' => 'left', 'background' => self::culoare('fundal_deschis'), 'text_color' => self::culoare('inchisa'),
                            'border_color' => self::culoare('principala'), 'font_size' => 17,
                            'padding_top' => 18, 'padding_bottom' => 18, 'padding_left' => 28, 'padding_right' => 28,
                        ],
                        self::butonPrincipal('Citește tot articolul', $spreBlog, '#ffffff', 24, 32),
                    ],
                    $cuCatalog ? self::carduriProduse(array_slice($produse, 0, 2), 'Îți recomandăm') : [],
                    $final($cuCatalog)
                ),
            ],
            'anunt' => [
                'titlu' => 'Anunț scurt',
                'descriere' => 'Logo, o poză, titlul, două rânduri și un buton. Pentru vești rapide.',
                'grup' => 'magazin',
                'blocks' => array_merge(
                    [self::logo()],
                    [
                        self::poza('banner', 'Anunțul nostru', '/', 12, 32, 8),
                        self::eticheta('Anunț'),
                        self::titluMare('Titlul anunțului'),
                        self::paragraf('Scrie aici anunțul (program de sărbători, produs nou, livrare gratuită), în două-trei rânduri.'),
                        self::butonPrincipal('Află mai multe', '/', '#ffffff', 12, 36),
                    ],
                    $final(false)
                ),
            ],
        ];
        if ($cuBlog) {
            $sabloane += self::sabloaneBlog($db, $numeMagazin, $final);
        }
        return $sabloane;
    }

    /**
     * Șabloanele blogului (30 nov 2026), doar cu pluginul blog: articolul nou și articolul recomandat pornesc cu cel mai nou
     * articol publicat (coperta, titlul, rezumatul, linkul; fără articole, o poză și texte de exemplu), iar „Mai poți citi”,
     * „Articolele lunii” și „Alte lecturi” sunt blocul „Articole blog”, ales la trimitere (fără articolul de sus).
     *
     * @param callable(bool): list<array> $final
     * @return array<string, array{titlu:string, descriere:string, grup:string, blocks:list<array>}>
     */
    private static function sabloaneBlog(PDO $db, string $numeMagazin, callable $final): array
    {
        $ultimul = ArticoleEmail::recente($db, 1)[0] ?? null;
        $articol = static function (string $eticheta) use ($ultimul): array {
            $url = $ultimul !== null ? $ultimul['url'] : '/blog';
            $blocuri = [
                $ultimul !== null && $ultimul['image_url'] !== ''
                    ? self::pozaAdresa($ultimul['image_url'], $ultimul['title'], $url, 12, 32, 8)
                    : self::poza('articol', $ultimul !== null ? $ultimul['title'] : 'Coperta articolului', $url, 12, 32, 8),
                self::eticheta($eticheta),
                self::titluMare($ultimul !== null ? $ultimul['title'] : 'Titlul articolului'),
            ];
            if ($ultimul !== null && ($data = ArticoleEmail::dataRo($ultimul['date'])) !== '') {
                $blocuri[] = self::nota($data, 'center', 0, 4, '#ffffff');
            }
            $blocuri[] = self::paragraf($ultimul !== null && $ultimul['excerpt'] !== ''
                ? $ultimul['excerpt']
                : 'Scrie aici, în 2–3 fraze, despre ce e articolul și de ce merită citit.');
            $blocuri[] = self::butonPrincipal('Citește articolul', $url, '#ffffff', 12, 36);
            return $blocuri;
        };
        $articole = static fn (string $titlu, int $numar, int $peRand, string $fundal, string $card, int $cuData = 0): array => [
            'type' => 'articole', 'numar' => $numar, 'categorie_id' => 0, 'pe_rand' => $peRand,
            'arata_imagine' => 1, 'arata_rezumat' => 1, 'arata_data' => $cuData, 'title' => $titlu,
            'title_color' => self::culoare('inchisa'), 'background' => $fundal, 'card_background' => $card,
            'text_color' => self::culoare('inchisa'), 'excerpt_color' => self::culoare('text'), 'button_color' => self::culoare('principala'),
            'button_label' => 'Citește articolul', 'padding_top' => 28, 'padding_bottom' => 12, 'padding_left' => 20, 'padding_right' => 20,
        ];
        $deschis = self::culoare('fundal_deschis');
        return [
            'articol_nou' => [
                'titlu' => 'Articol nou pe blog',
                'descriere' => 'Coperta, titlul, rezumatul și butonul spre articol; dedesubt încă două articole, alese la trimitere.',
                'grup' => 'blog',
                'blocks' => array_merge(
                    [self::logo()],
                    $articol('Articol nou pe blog'),
                    [$articole('Mai poți citi', 2, 2, $deschis, '#ffffff')],
                    [self::butonPrincipal('Toate articolele', '/blog', $deschis, 4, 36)],
                    $final(true)
                ),
            ],
            'articolele_lunii' => [
                'titlu' => 'Articolele lunii',
                'descriere' => 'Ultimele 4 articole de pe blog, alese singure la trimitere, cu poză, dată, titlu și rezumat.',
                'grup' => 'blog',
                'blocks' => array_merge(
                    [self::logo()],
                    [
                        self::poza('banner', 'Articolele lunii', '/blog'),
                        self::titluPeCuloare('Articolele lunii', 32, 26, 32, 4),
                        self::textPeCuloare('Cele mai noi articole de pe blogul ' . $numeMagazin . ', într-un singur email.', 17, 15, 4, 32),
                        self::paragraf('Scrie aici un rând de început: ce găsesc cititorii în articolele de luna aceasta.', 'center', 28, 4),
                        $articole('', 4, 1, '#ffffff', $deschis, 1),
                        self::butonPrincipal('Toate articolele', '/blog', '#ffffff', 16, 36),
                    ],
                    $final(false)
                ),
            ],
            'articol_recomandat' => [
                'titlu' => 'Articol recomandat + alte lecturi',
                'descriere' => 'Un articol mare, ales de tine, și alte trei sub el, alese singure la trimitere.',
                'grup' => 'blog',
                'blocks' => array_merge(
                    [self::logo()],
                    $articol('Recomandarea noastră'),
                    [$articole('Alte lecturi', 3, 3, $deschis, '#ffffff')],
                    [self::butonPrincipal('Vezi tot blogul', '/blog', $deschis, 4, 36)],
                    $final(true)
                ),
            ],
        ];
    }

    /**
     * Câte poze de exemplu (POZE_EXEMPLU) au rămas în blocuri (și în coloane): poza, logo-ul ales, coperta video, fundalul.
     *
     * @param list<array<string, mixed>> $blocuri
     */
    public static function pozeDeExemplu(array $blocuri): int
    {
        $n = 0;
        foreach ($blocuri as $bloc) {
            if (!is_array($bloc)) {
                continue;
            }
            foreach (['image_url', 'thumbnail_url', 'bg_image'] as $cheie) {
                if (self::estePozaExemplu((string) ($bloc[$cheie] ?? ''))) {
                    $n++;
                }
            }
            foreach (is_array($bloc['columns'] ?? null) ? $bloc['columns'] : [] as $coloana) {
                if (is_array($coloana)) {
                    $n += self::pozeDeExemplu($coloana);
                }
            }
        }
        return $n;
    }

    /** O adresă (relativă sau completă) a unei poze de exemplu a șabloanelor? */
    public static function estePozaExemplu(string $url): bool
    {
        $cale = (string) (parse_url(trim($url), PHP_URL_PATH) ?? '');
        return str_starts_with($cale, self::POZE_EXEMPLU) && str_ends_with($cale, '.png');
    }

    /**
     * Emailul de confirmare a abonării (dubla confirmare): logo, culorile
     * magazinului, un singur buton. Tranzacțional: fără subsol de dezabonare.
     */
    public static function emailConfirmare(string $url, string $numeMagazin): array
    {
        return array_merge(
            self::antet(),
            [
                self::titlu('Mai e un singur pas', 26, 22),
                self::text(
                    "Bună,\n\nCineva (sperăm că tu) a cerut să primească newsletterul " . $numeMagazin
                    . " pe această adresă. Apasă butonul de mai jos ca să confirmi abonarea.\n\n"
                    . "Dacă nu ai cerut tu, ignoră acest email: nu te abonăm și nu-ți mai scriem.",
                    'left'
                ),
                self::buton('Confirm abonarea', $url),
                [
                    'type' => 'text',
                    'content' => 'Linkul e valabil ' . NewsletterService::ZILE_CONFIRMARE . ' de zile.',
                    'align' => 'center', 'background' => '#ffffff', 'text_color' => self::culoare('text_secundar'),
                    'font_size' => 13, 'font_size_mobile' => 13, 'padding_bottom' => 20,
                ],
            ],
            self::subsolSimplu($numeMagazin)
        );
    }

    /**
     * Emailul cu linkul personal de dezabonare, cerut de pe pagina unui link
     * vechi. Tranzacțional: fără subsol de newsletter.
     */
    public static function emailLinkDezabonare(string $url, string $numeMagazin): array
    {
        return array_merge(
            self::antet(),
            [
                self::titlu('Linkul tău de dezabonare', 26, 22),
                self::text(
                    "Bună,\n\nCineva (probabil tu) a cerut, de pe site, linkul de dezabonare de la newsletterul "
                    . $numeMagazin . " pentru această adresă. Apasă butonul de mai jos și apoi „Confirm dezabonarea”.\n\n"
                    . "Dacă nu ai cerut tu, ignoră acest email: rămâi abonat și nu se schimbă nimic.",
                    'left'
                ),
                self::buton('Mergi la dezabonare', $url),
            ],
            self::subsolSimplu($numeMagazin)
        );
    }

    private static function subsolSimplu(string $numeMagazin): array
    {
        $site = preg_replace('#^https?://#', '', NewsletterService::appBaseUrl()) ?: Brand::gazda();
        return [[
            'type' => 'text', 'content' => '<b>' . $numeMagazin . '</b> · ' . $site,
            'align' => 'center', 'background' => self::culoare('fundal_deschis'), 'text_color' => self::culoare('text_secundar'),
            'font_size' => 13, 'font_size_mobile' => 13, 'padding_top' => 16, 'padding_bottom' => 16,
        ]];
    }

    /** Cele mai noi produse active, cu poză și preț. */
    private static function produse(PDO $db, int $cate): array
    {
        try {
            $stmt = $db->prepare(
                'SELECT id, name, slug, price, sale_price, image_url
                 FROM products
                 WHERE is_active = 1 AND deleted_at IS NULL AND image_url IS NOT NULL AND image_url <> ""
                 ORDER BY badge_best_seller DESC, id DESC
                 LIMIT ' . max(1, min(8, $cate))
            );
            $stmt->execute();
            return $stmt->fetchAll() ?: [];
        } catch (Throwable) {
            return [];
        }
    }

    /** Logo-ul din temă (pe un site fără logo în temă, niciun bloc: titlul colorat deschide emailul). */
    private static function antet(): array
    {
        $tema = Tema::newsletter();
        if ($tema['logo'] === null) {
            return [];
        }
        return [[
            'type' => 'image', 'image_url' => $tema['logo'], 'alt' => $tema['logo_alt'] !== '' ? $tema['logo_alt'] : Brand::numeSite([]),
            'width' => 40, 'align' => 'center',
            'link_url' => '/', 'background' => '#ffffff', 'padding_top' => 20, 'padding_bottom' => 16,
        ]];
    }

    /**
     * Blocul „Logo” al șabloanelor: logo-ul site-ului (din temă sau din setări, ales la randare; fără logo, numele
     * magazinului) pe fundal alb, cu link spre prima pagină.
     */
    private static function logo(): array
    {
        return [
            'type' => 'logo', 'image_url' => '', 'width' => 180, 'align' => 'center', 'link_url' => '/',
            'background' => '#ffffff', 'text_color' => self::culoare('principala'), 'font_size' => 26,
            'padding_top' => 28, 'padding_bottom' => 20,
        ];
    }

    /**
     * Meniul de sub logo: cele patru categorii ale catalogului cu cele mai multe produse vizibile (active, neșterse, neascunse
     * din catalog; categoria principală sau una suplimentară), fără categoriile goale. Fără astfel de categorii, niciun bloc.
     */
    private static function meniu(PDO $db): array
    {
        try {
            $randuri = $db->query('SELECT c.id, c.name, c.slug, COUNT(DISTINCT p.id) AS n FROM product_categories c
                JOIN products p ON p.is_active = 1 AND p.deleted_at IS NULL AND COALESCE(p.hidden_in_catalog, 0) = 0
                    AND (p.category_id = c.id OR EXISTS (SELECT 1 FROM product_category_links l WHERE l.product_id = p.id AND l.category_id = c.id))
                GROUP BY c.id, c.name, c.slug ORDER BY n DESC, c.name ASC LIMIT 40')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            return [];
        }
        $linkuri = [];
        foreach ($randuri as $rand) {
            $slug = trim((string) ($rand['slug'] ?? ''));
            $nume = trim((string) ($rand['name'] ?? ''));
            if ($slug !== '' && $nume !== '') {
                $linkuri[] = ['label' => mb_substr($nume, 0, 60), 'url' => '/categorie/' . rawurlencode($slug), 'category_id' => (int) $rand['id']];
            }
            if (count($linkuri) >= 4) {
                break;
            }
        }
        if ($linkuri === []) {
            return [];
        }
        return [[
            'type' => 'menu', 'items' => $linkuri, 'align' => 'center', 'background' => self::culoare('principala'),
            'text_color' => '#ffffff', 'font_size' => 14, 'padding_top' => 8, 'padding_bottom' => 8, 'padding_left' => 12, 'padding_right' => 12,
        ]];
    }

    /** O poză de exemplu a șabloanelor (de înlocuit), lată cât emailul sau între margini, cu colțuri rotunjite. */
    private static function poza(string $nume, string $alt, string $link, int $raza = 0, int $margini = 0, int $sus = 0): array
    {
        return self::pozaAdresa(self::POZE_EXEMPLU . $nume . '.png', $alt, $link, $raza, $margini, $sus);
    }

    private static function pozaAdresa(string $adresa, string $alt, string $link, int $raza = 0, int $margini = 0, int $sus = 0): array
    {
        return [
            'type' => 'image', 'image_url' => $adresa, 'alt' => $alt, 'width' => 100, 'align' => 'center',
            'border_radius' => $raza, 'link_url' => $link, 'background' => '#ffffff', 'outlook' => 1,
            'padding_top' => $sus, 'padding_bottom' => 0, 'padding_left' => $margini, 'padding_right' => $margini,
        ];
    }

    /** Eticheta mică, cu majuscule, pe culoarea magazinului, deasupra titlului. */
    private static function eticheta(string $text): array
    {
        return [
            'type' => 'text', 'content' => '<b>' . mb_strtoupper($text) . '</b>', 'align' => 'center',
            'background' => '#ffffff', 'text_color' => self::culoare('principala'), 'font_size' => 13, 'font_size_mobile' => 12,
            'padding_top' => 32, 'padding_bottom' => 0, 'padding_left' => 40, 'padding_right' => 40,
        ];
    }

    /** Titlul mare, închis, pe alb. */
    private static function titluMare(string $text, int $marime = 30, int $marimeMobil = 24): array
    {
        return [
            'type' => 'header', 'content' => $text, 'align' => 'center',
            'background' => '#ffffff', 'text_color' => self::culoare('inchisa'),
            'font_size' => $marime, 'font_size_mobile' => $marimeMobil,
            'padding_top' => 8, 'padding_bottom' => 8, 'padding_left' => 40, 'padding_right' => 40,
        ];
    }

    /** Titlul alb pe culoarea principală a magazinului (banda de sus a ofertei, a articolelor lunii). */
    private static function titluPeCuloare(string $text, int $marime, int $marimeMobil, int $sus, int $jos): array
    {
        return [
            'type' => 'header', 'content' => $text, 'align' => 'center',
            'background' => self::culoare('principala'), 'text_color' => '#ffffff',
            'font_size' => $marime, 'font_size_mobile' => $marimeMobil,
            'padding_top' => $sus, 'padding_bottom' => $jos, 'padding_left' => 32, 'padding_right' => 32,
        ];
    }

    private static function textPeCuloare(string $text, int $marime, int $marimeMobil, int $sus, int $jos): array
    {
        return [
            'type' => 'text', 'content' => $text, 'align' => 'center',
            'background' => self::culoare('principala'), 'text_color' => '#ffffff',
            'font_size' => $marime, 'font_size_mobile' => $marimeMobil,
            'padding_top' => $sus, 'padding_bottom' => $jos, 'padding_left' => 32, 'padding_right' => 32,
        ];
    }

    private static function paragraf(string $continut, string $aliniere = 'center', int $sus = 8, int $jos = 16): array
    {
        return [
            'type' => 'text', 'content' => $continut, 'align' => $aliniere,
            'background' => '#ffffff', 'text_color' => self::culoare('text'),
            'font_size' => 16, 'font_size_mobile' => 16,
            'padding_top' => $sus, 'padding_bottom' => $jos, 'padding_left' => 40, 'padding_right' => 40,
        ];
    }

    /** Un rând mic, gri (condițiile ofertei, data articolului). */
    private static function nota(string $continut, string $aliniere = 'center', int $sus = 0, int $jos = 28, string $fundal = '#ffffff'): array
    {
        return [
            'type' => 'text', 'content' => $continut, 'align' => $aliniere,
            'background' => $fundal, 'text_color' => self::culoare('text_secundar'),
            'font_size' => 13, 'font_size_mobile' => 13,
            'padding_top' => $sus, 'padding_bottom' => $jos, 'padding_left' => 40, 'padding_right' => 40,
        ];
    }

    /** Butonul rotunjit pe culoarea magazinului, sigur în Outlook (cheia `outlook`). */
    private static function butonPrincipal(string $eticheta, string $adresa, string $fundal = '#ffffff', int $sus = 12, int $jos = 32): array
    {
        return [
            'type' => 'button', 'label' => $eticheta, 'url' => $adresa, 'align' => 'center',
            'background' => $fundal, 'button_color' => self::culoare('principala'), 'text_color' => '#ffffff',
            'border_radius' => 8, 'font_size' => 16, 'btn_pad_v' => 14, 'btn_pad_h' => 32, 'outlook' => 1,
            'padding_top' => $sus, 'padding_bottom' => $jos,
        ];
    }

    /**
     * Pe un site fără catalog, în locul produselor: trei noutăți pe coloane, fiecare cu o poză de exemplu, un titlu, un rând
     * și un buton (pe telefon una sub alta).
     */
    private static function treiNoutati(): array
    {
        $coloana = static fn (int $k, string $titlu): array => [
            ['type' => 'image', 'image_url' => self::POZE_EXEMPLU . 'mic-' . $k . '.png', 'alt' => $titlu, 'width' => 100, 'align' => 'center',
                'border_radius' => 8, 'link_url' => '/', 'background' => '', 'outlook' => 1, 'padding_top' => 0, 'padding_bottom' => 0],
            ['type' => 'header', 'content' => $titlu, 'align' => 'left', 'background' => '', 'text_color' => self::culoare('inchisa'),
                'font_size' => 17, 'font_size_mobile' => 18, 'padding_top' => 12, 'padding_bottom' => 0],
            ['type' => 'text', 'content' => 'Scrie aici un rând despre ea.', 'align' => 'left', 'background' => '', 'text_color' => self::culoare('text'),
                'font_size' => 14, 'font_size_mobile' => 15, 'padding_top' => 4, 'padding_bottom' => 4],
        ];
        return [
            ['type' => 'header', 'content' => 'Pe scurt', 'align' => 'center', 'background' => self::culoare('fundal_deschis'),
                'text_color' => self::culoare('inchisa'), 'font_size' => 22, 'font_size_mobile' => 20, 'padding_top' => 28, 'padding_bottom' => 4,
                'padding_left' => 32, 'padding_right' => 32],
            ['type' => 'columns_3', 'background' => self::culoare('fundal_deschis'), 'padding_left' => 10, 'padding_right' => 10, 'padding_top' => 4,
                'padding_bottom' => 12, 'columns' => [$coloana(1, 'Prima noutate'), $coloana(2, 'A doua noutate'), $coloana(3, 'A treia noutate')]],
        ];
    }

    /**
     * Finalul șabloanelor, înaintea subsolului automat: semnătura și, dacă site-ul le are, emailul și telefonul de contact
     * și profilurile sociale (aceleași surse ca datele structurate ale paginilor: setările `contact_email`, `contact_phone`,
     * altfel linkurile mailto: / tel: și profilurile din antetul, meniul și subsolul site-ului).
     *
     * @return list<array>
     */
    private static function final(string $numeMagazin, array $settings, bool $dupaDeschis): array
    {
        $deschis = self::culoare('fundal_deschis');
        $contact = self::contactSite($settings);
        $blocuri = $dupaDeschis ? [[
            'type' => 'divider', 'background' => $deschis, 'color' => self::culoare('linie'), 'width' => 100, 'thickness' => 1,
            'padding_top' => 8, 'padding_bottom' => 0, 'padding_left' => 40, 'padding_right' => 40,
        ]] : [];
        $blocuri[] = [
            'type' => 'text', 'content' => "Cu drag,\n<b>Echipa " . $numeMagazin . '</b>', 'align' => 'center',
            'background' => $deschis, 'text_color' => self::culoare('text'), 'font_size' => 15, 'font_size_mobile' => 15,
            'padding_top' => 28, 'padding_bottom' => $contact['email'] !== '' || $contact['telefon'] !== '' || $contact['social'] !== [] ? 4 : 28,
            'padding_left' => 40, 'padding_right' => 40,
        ];
        // Linkurile în culoarea textului (un span în link: clienții de email colorează altfel linkurile în albastru); telefonul
        // fără rupere de rând (spații de neîntrerupt). Textul trece prin curățarea blocului Text (doar etichetele editorului).
        $culoareLink = self::culoare('inchisa');
        $link = static fn (string $adresa, string $text): string => '<a href="' . $adresa . '"><span style="color:' . $culoareLink . '">' . $text . '</span></a>';
        $parti = [];
        if ($contact['email'] !== '') {
            $parti[] = 'scrie-ne la ' . $link('mailto:' . $contact['email'], $contact['email']);
        }
        if ($contact['telefon'] !== '') {
            $parti[] = 'sună-ne la ' . $link('tel:' . (string) preg_replace('/[^0-9+]/', '', $contact['telefon']), str_replace(' ', "\u{00A0}", $contact['telefon']));
        }
        if ($parti !== []) {
            $blocuri[] = [
                'type' => 'text', 'content' => 'Ai o întrebare? ' . ucfirst(implode(' sau ', $parti)) . '.', 'align' => 'center',
                'background' => $deschis, 'text_color' => self::culoare('text_secundar'), 'font_size' => 14, 'font_size_mobile' => 14,
                'padding_top' => 4, 'padding_bottom' => $contact['social'] !== [] ? 4 : 28, 'padding_left' => 40, 'padding_right' => 40,
            ];
        }
        if ($contact['social'] !== []) {
            $blocuri[] = [
                'type' => 'social', 'links' => $contact['social'], 'align' => 'center', 'background' => $deschis, 'icon_size' => 30,
                'padding_top' => 8, 'padding_bottom' => 28,
            ];
        }
        return $blocuri;
    }

    /**
     * Datele de contact ale site-ului pentru finalul șabloanelor.
     *
     * @return array{email: string, telefon: string, social: list<array{platform: string, url: string}>}
     */
    public static function contactSite(array $settings): array
    {
        $html = (string) ($settings['design_header_html'] ?? '') . "\n" . (string) ($settings['design_menu_html'] ?? '') . "\n"
            . (string) ($settings['design_footer_html'] ?? '');
        $email = trim((string) ($settings['contact_email'] ?? ''));
        if ($email === '' && preg_match('#href\s*=\s*["\']mailto:([^"\'?\s]+)#i', $html, $m) === 1) {
            $email = trim(rawurldecode($m[1]));
        }
        // O adresă validă poate avea `'` sau `&` (o'brien@…): scăpate în blocul Text, linkul `mailto:` nu mai e recunoscut și
        // emailul ar arăta eticheta ca text (și un `</a>` fără pereche). Atunci rândul de contact rămâne doar cu telefonul.
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || preg_match('/[\'"&<>]/', $email) === 1) {
            $email = '';
        }
        $telefon = trim((string) ($settings['contact_phone'] ?? ''));
        if ($telefon === '' && preg_match('#href\s*=\s*["\']tel:([^"\'\s]+)#i', $html, $m) === 1) {
            $telefon = trim(rawurldecode($m[1]));
        }
        if (preg_match('/^\+?[0-9 ().\/-]{6,30}$/', $telefon) !== 1) {
            $telefon = '';
        }
        $platforme = ['facebook.com' => 'facebook', 'instagram.com' => 'instagram', 'tiktok.com' => 'tiktok', 'youtube.com' => 'youtube',
            'x.com' => 'twitter', 'twitter.com' => 'twitter', 'linkedin.com' => 'linkedin', 'pinterest.com' => 'pinterest'];
        $social = [];
        foreach (JsonLd::profiluriSociale($html) as $profil) {
            $gazda = (string) preg_replace('/^(www\.|m\.)/', '', strtolower((string) parse_url($profil, PHP_URL_HOST)));
            $platforma = $platforme[$gazda] ?? '';
            if ($platforma !== '' && !in_array($platforma, array_column($social, 'platform'), true)) {
                $social[] = ['platform' => $platforma, 'url' => $profil];
            }
            if (count($social) >= 5) {
                break;
            }
        }
        return ['email' => $email, 'telefon' => $telefon, 'social' => $social];
    }

    private static function titlu(string $text, int $marime = 28, int $marimeMobil = 22): array
    {
        return [
            'type' => 'header', 'content' => $text, 'align' => 'center',
            'background' => self::culoare('principala'), 'text_color' => '#ffffff',
            'font_size' => $marime, 'font_size_mobile' => $marimeMobil,
            'padding_top' => 26, 'padding_bottom' => 26, 'padding_left' => 20, 'padding_right' => 20,
        ];
    }

    private static function text(string $continut, string $aliniere): array
    {
        return [
            'type' => 'text', 'content' => $continut, 'align' => $aliniere,
            'background' => '#ffffff', 'text_color' => self::culoare('text'),
            'font_size' => 16, 'font_size_mobile' => 15,
            'padding_top' => 20, 'padding_bottom' => 12, 'padding_left' => 28, 'padding_right' => 28,
        ];
    }

    private static function buton(string $eticheta, string $adresa): array
    {
        return [
            'type' => 'button', 'label' => $eticheta, 'url' => $adresa, 'align' => 'center',
            'background' => '#ffffff', 'button_color' => self::culoare('principala'), 'text_color' => '#ffffff',
            'border_radius' => 6, 'font_size' => 16, 'btn_pad_v' => 13, 'btn_pad_h' => 28,
            'padding_top' => 16, 'padding_bottom' => 26,
        ];
    }

    /**
     * Blocul „Produse” („Aleg eu”, câte două pe rând, pe telefon unul sub altul) cu produsele date, pe culoarea deschisă a
     * magazinului, cu carduri albe; fără produse cu poză, blocul „Automat” cu cele mai noi produse (se umple singur când apar).
     */
    private static function carduriProduse(array $produse, string $titluSectiune): array
    {
        $alese = [];
        foreach ($produse as $produs) {
            $slug = trim((string) ($produs['slug'] ?? ''));
            $pret = (float) ($produs['price'] ?? 0);
            $redus = $produs['sale_price'] !== null && (float) $produs['sale_price'] > 0 && (float) $produs['sale_price'] < $pret
                ? (float) $produs['sale_price'] : null;
            $alese[] = [
                'id' => (int) ($produs['id'] ?? 0), 'name' => (string) ($produs['name'] ?? ''),
                'image_url' => (string) ($produs['image_url'] ?? ''), 'url' => $slug !== '' ? '/produs/' . rawurlencode($slug) : '',
                'price' => $redus ?? $pret, 'old_price' => $redus !== null ? $pret : null,
            ];
        }
        $alese = array_values(array_filter($alese, static fn (array $p): bool => $p['id'] > 0));
        return [[
            'type' => 'products', 'mod' => $alese !== [] ? 'manual' : 'auto', 'sursa' => 'noi', 'numar' => max(2, count($alese)),
            'pe_rand' => 2, 'produse' => $alese, 'title' => $titluSectiune, 'title_color' => self::culoare('inchisa'),
            'background' => self::culoare('fundal_deschis'), 'card_background' => '#ffffff', 'text_color' => self::culoare('text'),
            'price_color' => self::culoare('inchisa'), 'button_color' => self::culoare('principala'), 'button_text_color' => '#ffffff',
            'button_label' => 'Vezi produsul', 'show_price' => 1, 'show_button' => 1,
            'padding_top' => 28, 'padding_bottom' => 12, 'padding_left' => 20, 'padding_right' => 20,
        ]];
    }
}
