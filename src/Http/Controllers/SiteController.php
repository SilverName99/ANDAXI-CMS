<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Auth;
use App\Support\AvertismentProduse;
use App\Support\BtIpayGateway;
use App\Support\BtIpayPayments;
use App\Support\Cart;
use App\Support\CheckoutCalculator;
use App\Support\CustomerAuth;
use App\Support\Database;
use App\Support\EmailAutomation;
use App\Support\FanCourierGateway;
use App\Support\Flash;
use App\Support\LoyaltyService;
use App\Support\NewsletterService;
use App\Support\OrderMailer;
use App\Support\OrderNumber;
use App\Support\PaymentMethods;
use App\Support\Sesiune;
use App\Support\Settings;
use App\Support\VideoEmbed;
use App\Support\EuPlatescGateway;
use App\Support\StripeGateway;
use App\Support\View;
use App\Support\WordPressPassword;
use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;

final class SiteController
{
    private const CART_FORM_TOKEN = '{{cart_form}}';
    private const CHECKOUT_FORM_TOKEN = '{{checkout_form}}';
    private const ACCOUNT_SECTION_TOKEN = '{{account_section}}';
    private const PRODUCT_REVIEW_FORM_TOKEN = '{{product_review_form}}';
    private const GDPR_AGREEMENTS_FORM_TOKEN = '{{gdpr_agreements_form}}';
    private const CHECKOUT_SUCCESS_ORDER_INFO_TOKEN = '{{checkout_success_order_info}}';
    private const BLOG_POSTS_PER_PAGE = 13;

    /**
     * Colația în care căutarea din blog ignoră diacriticele, ca „sanatate" să
     * găsească și „sănătate". Dacă serverul n-o acceptă pe coloanele astea,
     * căutarea se reface fără ea și rămâne o potrivire obișnuită.
     */
    private const BLOG_SEARCH_COLLATION = ' COLLATE utf8mb4_unicode_ci';
    private const FAN_LOCALITIES_API_ENDPOINT = '/api/fan/localities';
    private const CHECKOUT_SHIPPING_QUOTE_API_ENDPOINT = '/api/checkout/shipping-quote';
    private const CHECKOUT_ANTIBOT_SESSION_KEY = 'checkout_antibot_tokens';
    /**
     * Numele capcanei anti-bot. Nu trebuie să conțină cuvinte pe care le
     * recunoaște completarea automată din browser („company”, „website”,
     * „address”, „name”…), altfel Chrome/Safari o completează singur și
     * clientul real e blocat.
     */
    public const CHECKOUT_HONEYPOT_FIELD = 'bv_extra_ref';
    private const CHECKOUT_ANTIBOT_MIN_SECONDS = 2;
    private const CHECKOUT_ANTIBOT_MAX_AGE_SECONDS = 7200;
    private const CHECKOUT_ANTIBOT_MAX_ATTEMPTS_PER_15_MIN = 10;
    private const REGISTER_ANTIBOT_SESSION_KEY = 'register_antibot_tokens';
    private const REGISTER_ANTIBOT_MIN_SECONDS = 2;
    private const REGISTER_ANTIBOT_MAX_AGE_SECONDS = 7200;
    private const REGISTER_ANTIBOT_MAX_ATTEMPTS_PER_15_MIN = 8;
    private array $cachedSettings = [];
    /** Blocurile JSON-LD ale paginii curente (de exemplu firimiturile unei categorii). */
    private array $jsonLdPagina = [];
    /** @var list<array<string, mixed>> articolele afișate de ultima listă a blogului (WP-39: ItemList) */
    private array $articoleAfisate = [];
    /** Pagina afișată de ultima listă a blogului (cererea, limitată la ultima pagină; WP-39: canonicalul paginilor 2+). */
    private int $paginaBlog = 1;
    public function home(): void
    {
        $homePage = $this->findPublishedRootPage();
        if (is_array($homePage)) {
            $db = $this->db();
            if ($this->poartaMembri($db instanceof PDO ? $db : null, $homePage)) {
                return;
            }
            // Cadrul capturat (pasul 6): prima pagină a unui site mutat de pe WordPress, din documentul ei capturat.
            if ($this->paginaCapturata($db instanceof PDO ? $db : null, $homePage)) {
                return;
            }
            $settings = $this->cachedSettings($db);
            // {{produse:…}} și pe prima pagină (DesignuriProduse); fără cod, pagina rămâne neatinsă.
            $homePage['html_content'] = $this->inlocuiesteProduse($db instanceof PDO ? $db : null, (string) ($homePage['html_content'] ?? ''));
            View::render('site/custom-page', array_merge([
                'title' => (string) ($homePage['title'] ?? 'Acasă'),
                'page' => $homePage,
                'mannequinSectionHtml' => $this->renderMannequinSection($db, $settings),
                'jsonLd' => $this->jsonLdAcasa($settings),
            ], $this->customPageSeoMeta($db instanceof PDO ? $db : null, $homePage)));
            return;
        }

        $db = $this->db();
        // Pagina de start din cod arată produse și categorii doar cu catalogul,
        // articole doar cu blogul.
        $cuCatalog = \App\Support\Plugins::vizibil('catalog');
        [$products] = $cuCatalog ? $this->loadProducts(limit: 4) : [[]];

        View::render('site/home', [
            'products' => $products,
            'categories' => $cuCatalog ? $this->loadShopCatalogCategories($db instanceof PDO ? $db : null) : [],
            'blogPosts' => \App\Support\Plugins::vizibil('blog') ? $this->loadPublishedBlogPosts($db instanceof PDO ? $db : null, 3) : [],
            'title' => 'Acasă',
            'jsonLd' => $this->jsonLdAcasa($this->cachedSettings($db instanceof PDO ? $db : null)),
        ]);
    }

    /**
     * Păstrează structura de URL din site-ul vechi: /categorie/<slug>.
     * Slug-ul este rezolvat la numele categoriei, apoi se afișează magazinul filtrat.
     */
    public function shopCategory(array $params = []): void
    {
        $slug = trim((string) ($params['slug'] ?? ''), '/');
        $categoryName = $this->resolveCategoryNameBySlug($slug);

        if ($categoryName === '') {
            // Categorie inexistentă: pagina 404 a magazinului, nu tot magazinul sub
            // un 404 (A10). Doar când baza răspunde și adresa nu e o cale exclusă
            // scrisă cu „//” (vezi SeoIndexare::pagina404Magazin); altfel, ca înainte.
            $db = $this->db();
            if ($db instanceof PDO && \App\Support\SeoIndexare::pagina404Magazin((string) ($_SERVER['REQUEST_URI'] ?? '/'))) {
                $this->renderPagina404(
                    'Categoria căutată nu există',
                    'Este posibil ca linkul să fie vechi. Caută produsul dorit sau vezi tot magazinul.',
                    $db
                );
                return;
            }
            http_response_code(404);
        } else {
            // Aceeași categorie scrisă altfel (litere mari): 301 la forma salvată.
            $slugCorect = $this->slugCanonicCategorie($slug, $categoryName);
            if ($slugCorect !== '' && $slugCorect !== $slug
                && \App\Support\SeoRedirects::redirectCanonic('/categorie/' . rawurlencode($slugCorect))) {
                return;
            }
            $baza = rtrim($this->appUrl(), '/');
            $this->jsonLdPagina = [\App\Support\JsonLd::firimituri([
                ['name' => 'Acasă', 'url' => $baza . '/'],
                ['name' => $categoryName, 'url' => $baza . '/categorie/' . rawurlencode($slugCorect !== '' ? $slugCorect : $slug)],
            ])];
        }

        // Aceeași listă ca magazinul filtrat; filtrul vine din adresă, nu din query
        // string. $_GET['categorie'] rămâne setat pentru codul care îl citește
        // direct (de exemplu JavaScript-ul din pagina „magazin”).
        $_GET['categorie'] = $categoryName;
        $this->randeazaMagazin(
            $categoryName,
            $categoryName !== '' ? '/categorie/' . rawurlencode($slugCorect !== '' ? $slugCorect : $slug) : ''
        );
    }

    /**
     * Forma salvată a slug-ului unei categorii găsite (cea din product_categories,
     * altfel cea generată din nume), ca variantele cu litere mari să ducă la ea.
     * O categorie găsită după numele scris altfel (de exemplu
     * „vitamine-si-minerale” pentru slug-ul salvat „vitamine-minerale”) duce la
     * slug-ul salvat, aceeași adresă ca în sitemap și în firimituri.
     */
    private function slugCanonicCategorie(string $slugCerut, string $numeCategorie): string
    {
        $db = $this->db();
        if ($db instanceof PDO) {
            try {
                $stmt = $db->prepare('SELECT slug FROM product_categories WHERE LOWER(slug) = :slug LIMIT 1');
                $stmt->execute(['slug' => mb_strtolower(trim($slugCerut))]);
                $salvat = $stmt->fetchColumn();
                if (is_string($salvat) && trim($salvat) !== '') {
                    return trim($salvat);
                }
            } catch (Throwable) {
            }
        }
        $salvat = $this->slugCategoriePentruNume($numeCategorie);
        if ($salvat !== '') {
            return $salvat;
        }
        return $this->slugifyCategoryName($numeCategorie);
    }

    /**
     * Slug-ul la care /categorie/{slug} afișează categoria cu numele dat, sau
     * gol dacă nu există o astfel de pagină (pentru firimiturile produsului).
     */
    private function slugCategoriePentruNume(string $numeCategorie): string
    {
        // Aceeași regulă și pentru linkurile din meniu, liste și pagini.
        $db = $this->db();
        return \App\Support\LinkuriCategorii::slugPentruNume($db instanceof PDO ? $db : null, $numeCategorie);
    }

    /** Slug simplu, pentru comparat branduri și etichete scrise oricum. */
    private function slugSimplu(string $valoare): string
    {
        // Aceeași regulă și în sitemap: \App\Support\Slug.
        return \App\Support\Slug::simplu($valoare);
    }

    /**
     * Etichetele unui produs, ca listă de texte.
     *
     * @param array<string, mixed> $produs
     * @return string[]
     */
    private function productTags(array $produs): array
    {
        $brut = $produs['tags_json'] ?? null;
        if (is_array($brut)) {
            return array_values(array_filter(array_map('strval', $brut)));
        }
        $decoded = json_decode((string) $brut, true);
        if (!is_array($decoded)) {
            return [];
        }
        return array_values(array_filter(array_map(
            static fn ($v): string => trim((string) $v),
            $decoded
        ), static fn (string $v): bool => $v !== ''));
    }

    /**
     * Marca și etichetele unui produs, gata de pus în pagină.
     *
     * Aceleași linkuri ca în layoutul implicit: marca duce la /marca/<slug>,
     * fiecare etichetă la /eticheta/<slug>. Întors gol dacă produsul n-are
     * nici marcă, nici etichete — ca să nu rămână un bloc gol în template.
     *
     * @param array<string, mixed> $produs
     */
    private function buildProductTaxonomiesHtml(array $produs): string
    {
        $marca = trim((string) ($produs['brand'] ?? ''));
        $etichete = $this->productTags($produs);
        if ($marca === '' && $etichete === []) {
            return '';
        }

        $html = '<div class="product-meta-taxonomii" style="margin-top:16px;display:grid;gap:8px;'
            . 'font:500 14px/1.5 \'DM Sans\',Arial,sans-serif;color:#475569;">';
        if ($marca !== '') {
            $html .= '<p style="margin:0;">Marcă: ' . $this->buildProductBrandLinkHtml($marca) . '</p>';
        }
        if ($etichete !== []) {
            $html .= '<p style="margin:0;display:flex;flex-wrap:wrap;gap:6px;align-items:center;">'
                . '<span>Etichete:</span>' . $this->buildProductTagsHtml($etichete) . '</p>';
        }

        return $html . '</div>';
    }

    /** Marca, ca link către pagina ei. */
    private function buildProductBrandLinkHtml(string $marca): string
    {
        $marca = trim($marca);
        if ($marca === '') {
            return '';
        }

        return '<a href="/marca/' . rawurlencode($this->slugSimplu($marca)) . '"'
            . ' style="color:#0f766e;font-weight:600;">'
            . htmlspecialchars($marca, ENT_QUOTES) . '</a>';
    }

    /**
     * Etichetele, ca linkuri rotunjite.
     *
     * @param string[] $etichete
     */
    private function buildProductTagsHtml(array $etichete): string
    {
        $html = '';
        foreach ($etichete as $eticheta) {
            $eticheta = trim((string) $eticheta);
            if ($eticheta === '') {
                continue;
            }
            $html .= '<a href="/eticheta/' . rawurlencode($this->slugSimplu($eticheta)) . '"'
                . ' style="display:inline-block;padding:3px 10px;border:1px solid #d7e3dc;border-radius:999px;'
                . 'color:#274136;text-decoration:none;font-size:13px;">'
                . htmlspecialchars($eticheta, ENT_QUOTES) . '</a>';
        }

        return $html;
    }

    /** Pagina unei mărci: /marca/farabella. */
    public function shopBrand(array $params = []): void
    {
        $this->renderListaFiltrata('brand', trim((string) ($params['slug'] ?? ''), '/'));
    }

    /** Pagina unei etichete: /eticheta/fara-gluten. */
    public function shopTag(array $params = []): void
    {
        $this->renderListaFiltrata('eticheta', trim((string) ($params['slug'] ?? ''), '/'));
    }

    /**
     * Lista de produse a unei mărci sau a unei etichete, în același șablon ca
     * magazinul — omul vede aceleași carduri, doar lista e mai scurtă.
     */
    private function renderListaFiltrata(string $tip, string $slug): void
    {
        $slugCerut = $slug;
        $slug = $this->slugSimplu($slug);
        $db = $this->db();
        [$toate] = $this->loadProducts();
        $eticheta = '';
        foreach ($toate as $produs) {
            if ($tip === 'brand') {
                $valoare = trim((string) ($produs['brand'] ?? ''));
                if ($valoare !== '' && $this->slugSimplu($valoare) === $slug) {
                    $eticheta = $valoare;
                    break;
                }
                continue;
            }
            foreach ($this->productTags($produs) as $t) {
                if ($this->slugSimplu($t) === $slug) {
                    $eticheta = $t;
                    break 2;
                }
            }
        }

        if ($eticheta === '') {
            http_response_code(404);
        } elseif ($slugCerut !== $slug
            && \App\Support\SeoRedirects::redirectCanonic(($tip === 'brand' ? '/marca/' : '/eticheta/') . rawurlencode($slug))) {
            // Aceeași marcă sau etichetă scrisă altfel (litere mari): 301 la forma corectă.
            return;
        }

        $titlu = $eticheta !== ''
            ? ($tip === 'brand' ? $eticheta : 'Produse: ' . $eticheta)
            : 'Nu am găsit produse';
        $produseAfisate = [];
        $shopPage = $this->findPublishedPageBySlug('magazin');
        // {{shop_catalog|design=…}} pe pagina „magazin” (DesignuriProduse): același design și aici.
        $optiuniCatalog = is_array($shopPage) ? $this->optiuniCatalogDinPagina($shopPage) : [];
        $catalog = $this->renderShopCatalogSection(
            $db instanceof PDO ? $db : null,
            '',
            ['tip' => $tip, 'slug' => $slug, 'eticheta' => $eticheta],
            // Sortarea rămâne pe pagina mărcii sau a etichetei.
            $eticheta !== '' ? ($tip === 'brand' ? '/marca/' : '/eticheta/') . rawurlencode($slug) : \App\Support\Catalog::url($this->cachedSettings($this->db())),
            $produseAfisate,
            $optiuniCatalog
        );

        if ($eticheta !== '' && $db instanceof PDO) {
            // WP-37: textul scris deasupra listei mărcii sau etichetei (gol = lista ca înainte).
            $catalog = $this->introLista(\App\Support\Seo::citeste($db, $tip === 'brand' ? 'brand' : 'tag', $slug)['intro_html']) . $catalog;
        }
        if (is_array($shopPage)) {
            $settings = $this->cachedSettings($db instanceof PDO ? $db : null);
            View::render('site/custom-page', array_merge([
                'title' => $titlu,
                'page' => $shopPage,
                'mannequinSectionHtml' => $this->renderMannequinSection($db, $settings),
                'shopCatalogHtml' => $catalog,
                'shopCategoryLabel' => $titlu,
                'shopPageTitle' => $titlu,
                // WP-39 (B4): lista produselor mărcii sau etichetei (ItemList).
                'jsonLd' => $eticheta !== '' ? array_values(array_filter([$this->jsonLdListaProduse($produseAfisate, $titlu)])) : [],
            ], $this->seoListaFiltrata($db instanceof PDO ? $db : null, $tip, $slug, $eticheta, $produseAfisate, $shopPage)));
            return;
        }

        View::render('site/shop', [
            'products' => [],
            'title' => $titlu,
            'activeCategory' => '',
            'shopCatalogHtml' => $catalog,
        ]);
    }

    /**
     * SEO-ul paginii unei mărci sau etichete: titlul și descrierea scrise
     * pentru marcă (Admin → Categorii → Mărci), altfel o descriere automată din
     * produsele ei. Nu mai moștenește SEO-ul paginii „Magazin”. Etichetele scoase
     * de site din Google (seo.json → sitemap.etichete_excluse; la Bioscem cele cu
     * nume de boli, D3, încă nedecis) nu primesc descriere automată.
     *
     * @param list<array<string, mixed>> $produseAfisate
     */
    private function seoListaFiltrata(?PDO $db, string $tip, string $slug, string $eticheta, array $produseAfisate, array $shopPage): array
    {
        if (!\App\Support\SeoMeta::activ()) {
            // Ca înainte de livrarea 2.
            return $this->customPageSeoMeta($db, $shopPage);
        }
        if ($eticheta === '') {
            return [];
        }
        $seo = [];
        if ($db instanceof PDO) {
            // WP-37: și eticheta are rândul ei (seo_pages, tipul „tag”, după slug), ca marca.
            $seo = $this->seoMetaFor($db, $tip === 'brand' ? 'brand' : 'tag', $slug);
            unset($seo['metaCanonicalUrl']);
        }
        if (trim((string) ($seo['metaDescription'] ?? '')) === ''
            && !($tip !== 'brand' && \App\Support\Sitemap::etichetaExclusa($slug))) {
            $seo['metaDescription'] = \App\Support\SeoMeta::descriereLista(
                $tip === 'brand' ? 'marca' : 'eticheta',
                $eticheta,
                $produseAfisate,
                \App\Support\SeoMeta::numeMagazin($this->cachedSettings($db)),
                // Fără magazin (catalog de prezentare) produsele n-au preț pe pagină: nici în descriere.
                \App\Support\Plugins::vizibil('magazin')
            );
        }
        return $seo;
    }

    /**
     * Caută numele categoriei după slug: întâi în product_categories
     * (unde importul a păstrat slug-urile din WooCommerce), apoi prin
     * comparație pe slug generat din numele categoriilor existente.
     */
    private function resolveCategoryNameBySlug(string $slug): string
    {
        $slug = mb_strtolower(trim($slug));
        if ($slug === '') {
            return '';
        }

        $db = $this->db();
        if (!$db instanceof PDO) {
            return '';
        }

        try {
            $stmt = $db->prepare('SELECT name FROM product_categories WHERE LOWER(slug) = :slug LIMIT 1');
            $stmt->execute(['slug' => $slug]);
            $name = $stmt->fetchColumn();
            if (is_string($name) && trim($name) !== '') {
                return trim($name);
            }
        } catch (Throwable) {
            // Continuăm cu potrivirea pe slug generat.
        }

        foreach ($this->loadShopCatalogCategories($db) as $category) {
            if (!is_array($category)) {
                continue;
            }
            $value = trim((string) ($category['value'] ?? ''));
            if ($value !== '' && $this->slugifyCategoryName($value) === $slug) {
                return $value;
            }
        }

        return '';
    }

    private function slugifyCategoryName(string $value): string
    {
        // Aceeași regulă și în sitemap: \App\Support\Slug.
        return \App\Support\Slug::categorie($value);
    }

    public function shop(): void
    {
        // /magazin?category=X (sau ?categorie=X) e de fapt pagina categoriei: 301
        // la /categorie/{slug}, cu sortarea și parametrii de reclamă păstrați.
        // Doar când categoria e toată cererea (vezi LinkuriCategorii); altfel
        // pagina se afișează ca înainte, cu canonical spre categorie.
        $db = $this->db();
        $query = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY) ?? '');
        $tinta = \App\Support\LinkuriCategorii::tintaPentruMagazin($db instanceof PDO ? $db : null, $query);
        if ($tinta !== null && \App\Support\SeoRedirects::redirectCanonic($tinta['cale'], $tinta['query'])) {
            return;
        }
        // WP-19 (GR-09): catalogul stă pe altă pagină (catalog_pagina, de exemplu /produse): /magazin face 301 acolo,
        // cu parametrii păstrați (sortarea, căutarea, parametrii de reclamă).
        $urlCatalog = \App\Support\Catalog::url($this->cachedSettings($db));
        if ($urlCatalog !== '/magazin' && \App\Support\SeoRedirects::redirectCanonic($urlCatalog)) {
            return;
        }
        // Căutarea internă (/magazin?q=…): noindex,follow, fără canonical (A10).
        $this->randeazaMagazin($this->requestCategoryFilter(), '', \App\Support\SeoIndexare::pentruMagazin($_GET));
    }

    /**
     * Magazinul: tot catalogul sau o categorie. $caleCategorie e adresa paginii
     * de categorie când lista e afișată de /categorie/{slug} (atunci sortarea
     * rămâne pe acea adresă); gol pentru /magazin. $robots: meta robots și
     * „fără canonical” pentru căutare (vezi SeoIndexare::pentruMagazin).
     *
     * @param array{metaRobots?: string, faraCanonical?: bool} $robots
     */
    private function randeazaMagazin(string $categoryFilter, string $caleCategorie, array $robots = []): void
    {
        $db = $this->db();
        // WP-19 (GR-09): pagina catalogului din constructor (catalog_pagina; implicit „magazin”).
        $urlCatalog = \App\Support\Catalog::url($this->cachedSettings($db));
        $shopPage = $this->findPublishedPageBySlug(ltrim($urlCatalog, '/'));
        $pdo = $db instanceof PDO ? $db : null;
        $shopCategoryLabel = $this->normalizeShopCategoryFilter(
            $categoryFilter,
            $this->loadShopCatalogCategories($pdo)
        );
        if ($shopCategoryLabel !== '' && $caleCategorie === '') {
            $caleCategorie = \App\Support\LinkuriCategorii::cale($pdo, $shopCategoryLabel);
        }
        $produseAfisate = [];
        // {{shop_catalog|design=…}} (DesignuriProduse); fără opțiuni, catalogul de azi.
        $optiuniCatalog = is_array($shopPage) ? $this->optiuniCatalogDinPagina($shopPage) : [];
        $catalogHtml = $this->renderShopCatalogSection(
            $db,
            $categoryFilter,
            null,
            $shopCategoryLabel !== '' && $caleCategorie !== '' ? $caleCategorie : $urlCatalog,
            $produseAfisate,
            $optiuniCatalog
        );
        $seoLista = $this->seoListaMagazin($pdo, $shopCategoryLabel, $caleCategorie, $produseAfisate, $shopPage);
        // WP-39 (B4): lista produselor afișate (ItemList), lângă firimiturile categoriei.
        $jsonLdLista = array_values(array_filter(array_merge($this->jsonLdPagina,
            [$this->jsonLdListaProduse($produseAfisate, $shopCategoryLabel !== '' ? $shopCategoryLabel : (is_array($shopPage) ? (string) ($shopPage['title'] ?? '') : 'Magazin'))])));
        // WP-37: textul de deasupra listei: al categoriei (product_categories.intro_html) sau al listei tuturor produselor
        // (seo_pages, tipul „listing_default”). Gol = lista ca înainte. Nu pe căutarea internă.
        if (!is_string($_GET['q'] ?? null) || trim($_GET['q']) === '') {
            $catalogHtml = $this->introLista($shopCategoryLabel !== ''
                ? $this->introCategorie($pdo, $this->idCategoriePentruNume($pdo, $shopCategoryLabel))
                : \App\Support\Seo::citeste($pdo, 'listing_default', \App\Support\Seo::REF_LISTA)['intro_html']) . $catalogHtml;
        }

        if (is_array($shopPage)) {
            $settings = $this->cachedSettings($db);
            // WP-19 (C14e): {{products_by_template:…}} și pe pagina catalogului.
            $shopPage['html_content'] = $this->inlocuiesteProduseDupaSablon($pdo, (string) ($shopPage['html_content'] ?? ''));
            // {{produse:…}} (DesignuriProduse): secțiunile de produse cu sursa și designul lor.
            $shopPage['html_content'] = $this->inlocuiesteProduse($pdo, (string) $shopPage['html_content']);
            // Categoria validată (goală dacă filtrul din URL nu există),
            // ca pagina să poată afișa titlul categoriei curente.
            $pageTitle = $shopCategoryLabel !== ''
                ? $shopCategoryLabel
                : (string) ($shopPage['title'] ?? 'Magazin');
            View::render('site/custom-page', array_merge([
                'title' => $pageTitle,
                'page' => $shopPage,
                'mannequinSectionHtml' => $this->renderMannequinSection($db, $settings),
                'shopCatalogHtml' => $catalogHtml,
                'shopCategoryLabel' => $shopCategoryLabel,
                'shopPageTitle' => (string) ($shopPage['title'] ?? 'Magazin'),
                'jsonLd' => $jsonLdLista,
            ], $seoLista, $robots));
            return;
        }

        [$products] = $this->loadProducts(categoryFilter: $categoryFilter);
        View::render('site/shop', array_merge([
            'products' => $products,
            'title' => 'Magazin',
            'activeCategory' => $categoryFilter,
            'jsonLd' => $jsonLdLista,
        ], $seoLista, $robots));
    }

    /**
     * Titlul, descrierea și canonicalul magazinului sau ale unei categorii.
     *
     * Categoria are câmpurile ei (Admin → Categorii → SEO Google) și o
     * descriere automată din produsele ei; nu mai moștenește SEO-ul paginii
     * „Magazin” (un titlu sau un canonical pus pe Magazin s-ar fi copiat pe
     * toate categoriile). Magazinul fără filtru păstrează SEO-ul paginii lui.
     *
     * @param list<array<string, mixed>> $produseAfisate
     */
    private function seoListaMagazin(?PDO $db, string $categorie, string $caleCategorie, array $produseAfisate, ?array $shopPage): array
    {
        $activ = \App\Support\SeoMeta::activ();
        if ($categorie === '') {
            $seo = is_array($shopPage) ? $this->customPageSeoMeta($db, $shopPage) : [];
            if ($seo === []) {
                // WP-37: lista tuturor produselor are rândul ei (seo_pages, „listing_default”), folosit când pagina
                // catalogului din constructor n-are SEO scris (sau nu există).
                $seo = $this->seoMetaFor($db, 'listing_default', \App\Support\Seo::REF_LISTA);
            }
            if ($activ && trim((string) ($seo['metaDescription'] ?? '')) === '') {
                $seo['metaDescription'] = \App\Support\SeoMeta::descriereLista(
                    'magazin',
                    'Magazinul ' . \App\Support\SeoMeta::numeMagazin($this->cachedSettings($db)),
                    $produseAfisate,
                    \App\Support\SeoMeta::numeMagazin($this->cachedSettings($db)),
                    // Fără magazin (catalog de prezentare) produsele n-au preț pe pagină: nici în descriere.
                    \App\Support\Plugins::vizibil('magazin')
                );
            }
            return $seo;
        }
        if (!$activ) {
            // Ca înainte de livrarea 2: categoria primea SEO-ul paginii „Magazin”.
            return is_array($shopPage) ? $this->customPageSeoMeta($db, $shopPage) : [];
        }
        $seo = [];
        $idCategorie = $this->idCategoriePentruNume($db, $categorie);
        if ($db instanceof PDO && $idCategorie > 0) {
            $seo = $this->seoMetaFor($db, 'category', (string) $idCategorie);
            unset($seo['metaCanonicalUrl']);
        }
        if (trim((string) ($seo['metaDescription'] ?? '')) === '') {
            $seo['metaDescription'] = \App\Support\SeoMeta::descriereLista(
                'categorie',
                $categorie,
                $produseAfisate,
                \App\Support\SeoMeta::numeMagazin($this->cachedSettings($db)),
                // Fără magazin (catalog de prezentare) produsele n-au preț pe pagină: nici în descriere.
                \App\Support\Plugins::vizibil('magazin')
            );
        }
        if ($caleCategorie !== '') {
            $seo['metaCanonicalUrl'] = rtrim($this->appUrl(), '/') . $caleCategorie;
        }
        return $seo;
    }

    /** ID-ul din product_categories al categoriei cu numele dat (0 dacă nu are rând). */
    private function idCategoriePentruNume(?PDO $db, string $nume): int
    {
        if (!$db instanceof PDO || trim($nume) === '') {
            return 0;
        }
        try {
            $slug = \App\Support\LinkuriCategorii::slugPentruNume($db, $nume);
            if ($slug !== '') {
                $stmt = $db->prepare('SELECT id FROM product_categories WHERE LOWER(slug) = :slug ORDER BY id ASC LIMIT 1');
                $stmt->execute(['slug' => mb_strtolower($slug)]);
                $id = (int) ($stmt->fetchColumn() ?: 0);
                if ($id > 0) {
                    return $id;
                }
            }
            $stmt = $db->prepare('SELECT id FROM product_categories WHERE LOWER(TRIM(name)) = :nume ORDER BY id ASC LIMIT 1');
            $stmt->execute(['nume' => mb_strtolower(trim($nume))]);
            return (int) ($stmt->fetchColumn() ?: 0);
        } catch (Throwable) {
            return 0;
        }
    }

    public function blog(): void
    {
        // Filtrele din adresă (?q=, ?categorie=, ?eticheta=) le citește doar blogul avansat (WP-22); fără el, /blog e
        // pagina de dinainte, oricare ar fi adresa.
        $db = $this->db();
        $this->renderBlogIndex(
            \App\Support\BlogAvansat::pornit($this->cachedSettings($db instanceof PDO ? $db : null)) ? $this->requestBlogFilter() : []
        );
    }

    /**
     * Pagina de blog, cu sau fără filtre (WP-22: B3, din Biovitality 263b520). Aceeași pagină din admin, doar că
     * lista dinăuntru știe de categorie, etichetă și căutare.
     *
     * @param array{category?: string, tag?: string, q?: string} $filtru
     */
    private function renderBlogIndex(array $filtru = []): void
    {
        $db = $this->db();
        $pdo = $db instanceof PDO ? $db : null;
        $blogPage = $this->findPublishedPageBySlug('blog');
        // A11: titlul listei („Blog & Resurse”) e H1-ul paginii, când textul ei n-are deja unul.
        $blogPostsHtml = $this->renderBlogPostsSection(
            $pdo,
            \App\Support\SeoIndexare::titluBlogCaH1(is_array($blogPage) ? (string) ($blogPage['html_content'] ?? '') : '{{blog_posts}}'),
            $filtru
        );
        // /blog fără niciun articol publicat: noindex,follow (decizia D7, A10).
        $robots = \App\Support\SeoIndexare::pentruBlog(count($this->loadPublishedBlogPosts($pdo, 1)));
        // WP-39 (BV-B5): căutarea, canonicalul filtrelor din adresă și al paginilor 2+, etichetele cu prea puține articole.
        $robots = array_merge($robots, $this->seoListaBlog($pdo, $filtru));
        // WP-39 (B4): articolele afișate (ItemList), nu pe căutare.
        $jsonLdBlog = [];
        // Fără blogul avansat filtrul e gol (parametrii nu schimbă lista), deci nici lista din JSON-LD nu se schimbă.
        if (trim((string) ($filtru['q'] ?? '')) === '') {
            $bazaBlog = rtrim($this->appUrl(), '/');
            $jsonLdBlog = array_values(array_filter([\App\Support\JsonLd::lista(array_map(
                static fn (array $a): string => $bazaBlog . '/blog/' . rawurlencode((string) ($a['slug'] ?? '')),
                array_filter($this->articoleAfisate, static fn (array $a): bool => trim((string) ($a['slug'] ?? '')) !== '')
            ))]));
        }

        // WP-37: SEO-ul scris pentru categoria sau eticheta blogului (seo_pages, „blog_category”/„blog_tag”, după id) și
        // textul de deasupra listei; fără căutare. Fără rând: pagina ca înainte.
        $seoTermen = $this->seoTermenBlog($pdo, $filtru);
        if (($seoTermen['intro'] ?? '') !== '') {
            $blogPostsHtml = $this->introLista((string) $seoTermen['intro']) . $blogPostsHtml;
        }
        $seoTermen = (array) ($seoTermen['meta'] ?? []);

        // Titlul spune pe ce s-a filtrat, altfel toate paginile de categorie ar avea același titlu ca /blog și s-ar
        // bate cap în cap în Google.
        $titluFiltru = '';
        if (trim((string) ($filtru['category'] ?? '')) !== '') {
            $titluFiltru = $this->loadBlogTermName($pdo, 'blog_categories', (string) $filtru['category']);
        } elseif (trim((string) ($filtru['tag'] ?? '')) !== '') {
            $nume = $this->loadBlogTermName($pdo, 'blog_tags', (string) $filtru['tag']);
            $titluFiltru = $nume !== '' ? ('Eticheta: ' . $nume) : '';
        } elseif (trim((string) ($filtru['q'] ?? '')) !== '') {
            $titluFiltru = 'Căutare: ' . trim((string) $filtru['q']);
        }

        if (is_array($blogPage)) {
            $settings = $this->cachedSettings($pdo);
            $titlu = (string) ($blogPage['title'] ?? 'Blog');
            View::render('site/custom-page', array_merge([
                'title' => $titluFiltru !== '' ? ($titluFiltru . ' — ' . $titlu) : $titlu,
                'page' => $blogPage,
                'mannequinSectionHtml' => $this->renderMannequinSection($pdo, $settings),
                'blogPostsHtml' => $blogPostsHtml,
                'h1Implicit' => \App\Support\SeoIndexare::h1PentruPagina($titlu, 'blog', (string) ($blogPage['html_content'] ?? '')),
                'jsonLd' => $jsonLdBlog,
            ], $titluFiltru !== ''
                // Pe pagina filtrată nu folosim meta-urile paginii de blog: ar descrie altceva decât se vede.
                ? $seoTermen
                : $this->customPageSeoMeta($pdo, $blogPage), $robots));
            return;
        }

        View::render('site/custom-page', array_merge([
            'title' => $titluFiltru !== '' ? ($titluFiltru . ' — Blog') : 'Blog',
            'page' => [
                'html_content' => '{{blog_posts}}',
                'css_content' => '',
                'js_content' => '',
            ],
            'blogPostsHtml' => $blogPostsHtml,
            'mannequinSectionHtml' => '',
            'h1Implicit' => \App\Support\SeoIndexare::h1PentruPagina('Blog', 'blog'),
            'jsonLd' => $jsonLdBlog,
        ], $seoTermen, $robots));
    }

    /**
     * Ce mai spune lista blogului lui Google (WP-39, BV-B5):
     *  - cu blogul avansat (care citește filtrele din adresă): o căutare (?q= cu text) e noindex,follow, fără canonical
     *    (ca /magazin?q=), iar /blog?categorie=x și /blog?eticheta=x au canonicalul paginii categoriei sau etichetei
     *    (/blog/categorie/x, /blog/eticheta/x), când ea există; fără el, parametrii nu schimbă lista (pagina e /blog
     *    însuși), deci canonicalul rămâne /blog, ca înainte;
     *  - pagina 2, 3… a unei liste are canonicalul ei (cu ?page=N), nu al primei pagini;
     *  - o etichetă cu mai puține articole decât seo.json → blog.eticheta_minim_articole (implicit 1) e noindex,follow și
     *    lipsește din sitemap.
     * Fără niciuna, nimic (pagina ca înainte). Cu SEO_NOINDEX=0, nimic.
     *
     * @param array<string, mixed> $filtru
     * @return array{metaRobots?: string, faraCanonical?: bool, metaCanonicalUrl?: string}
     */
    private function seoListaBlog(?PDO $db, array $filtru): array
    {
        if (!\App\Support\SeoIndexare::activ()) {
            return [];
        }
        $text = static fn (string $cheie): string => is_string($_GET[$cheie] ?? null) ? trim((string) $_GET[$cheie]) : '';
        $avansat = \App\Support\BlogAvansat::pornit($this->cachedSettings($db));
        if ($avansat && $text('q') !== '') {
            return ['metaRobots' => 'noindex,follow', 'faraCanonical' => true];
        }
        $baza = rtrim($this->appUrl(), '/');
        $cale = rtrim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/blog'), PHP_URL_PATH), '/');
        $rez = [];
        if ($avansat && $cale === '/blog') {
            foreach (['categorie' => ['blog_categories', '/blog/categorie/'], 'eticheta' => ['blog_tags', '/blog/eticheta/']] as $cheie => [$tabela, $prefix]) {
                $slug = \App\Support\Slug::make($text($cheie));
                if ($slug !== '' && $this->loadBlogTermName($db, $tabela, $slug) !== '') {
                    $rez['metaCanonicalUrl'] = $baza . $prefix . rawurlencode($slug);
                    break;
                }
            }
        }
        $pagina = $this->paginaBlog;
        if (!isset($rez['metaCanonicalUrl']) && $pagina > 1) {
            $rez['metaCanonicalUrl'] = $baza . ($cale === '' ? '/blog' : implode('/', array_map('rawurlencode', array_map('rawurldecode', explode('/', $cale)))))
                . '?page=' . $pagina;
        }
        $eticheta = trim((string) ($filtru['tag'] ?? ''));
        if ($eticheta !== '' && str_starts_with($cale, '/blog/eticheta/')
            && $this->countPublishedBlogPosts($db, ['category' => '', 'tag' => $eticheta, 'q' => '']) < \App\Support\Sitemap::minimArticoleEticheta()) {
            $rez['metaRobots'] = 'noindex,follow';
        }
        return $rez;
    }

    /**
     * SEO-ul unei categorii sau etichete de blog (WP-37): rândul ei din seo_pages (după id) ca meta și textul de
     * deasupra listei. Doar pe lista filtrată după categorie sau etichetă, fără căutare.
     *
     * @param array<string, mixed> $filtru
     * @return array{meta?: array<string, string>, intro?: string}
     */
    private function seoTermenBlog(?PDO $db, array $filtru): array
    {
        if (!$db instanceof PDO || trim((string) ($filtru['q'] ?? '')) !== '') {
            return [];
        }
        [$tip, $tabela, $slug] = trim((string) ($filtru['category'] ?? '')) !== ''
            ? ['blog_category', 'blog_categories', trim((string) $filtru['category'])]
            : ['blog_tag', 'blog_tags', trim((string) ($filtru['tag'] ?? ''))];
        if ($slug === '') {
            return [];
        }
        try {
            $stmt = $db->prepare("SELECT id FROM {$tabela} WHERE slug = ? LIMIT 1");
            $stmt->execute([$slug]);
            $id = (int) ($stmt->fetchColumn() ?: 0);
        } catch (Throwable) {
            return [];
        }
        if ($id <= 0) {
            return [];
        }
        $harta = \App\Support\Seo::citesteHarta($db, $tip, [(string) $id]);
        $rand = $harta[(string) $id] ?? null;
        if ($rand === null) {
            return [];
        }
        $meta = \App\Support\Seo::meta($rand);
        // Canonicalul rămâne al paginii (adresa listei), ca la mărci și categorii.
        unset($meta['metaCanonicalUrl']);
        return ['meta' => array_filter($meta, static fn ($v): bool => $v !== ''), 'intro' => $rand['intro_html']];
    }

    public function blogPostsApi(): void
    {
        $db = $this->db();
        $posts = $this->loadPublishedBlogPosts($db, 24);
        $this->jsonResponse([
            'ok' => true,
            'count' => count($posts),
            'posts' => $posts,
        ]);
    }

    public function blogPostApi(array $params): void
    {
        $slug = trim((string) ($params['slug'] ?? ''));
        if ($slug === '') {
            $this->jsonResponse([
                'ok' => false,
                'error' => 'Articol invalid.',
            ], 400);
            return;
        }

        $db = $this->db();
        $post = $this->loadPublishedBlogPostBySlug($db, $slug);
        // WP-24 (VT-X2): un articol doar pentru membri nu scapă prin API: fără pluginul `membri` nu există (404), cu el
        // îl primește doar un membru activ (altfel 403, ca la vertij).
        $accesMembri = is_array($post) ? \App\Support\AccesMembri::decizie($db instanceof PDO ? $db : null, $post) : '';
        if (!is_array($post) || $accesMembri === \App\Support\AccesMembri::NEGASIT) {
            $this->jsonResponse([
                'ok' => false,
                'error' => 'Articolul nu a fost găsit.',
            ], 404);
            return;
        }
        if ($accesMembri === \App\Support\AccesMembri::NOTA) {
            $this->jsonResponse([
                'ok' => false,
                'requires_active_account' => true,
                'error' => 'Acest articol este disponibil doar membrilor cu cont activ.',
            ], 403);
            return;
        }
        unset($post['requires_active_account']);
        // Bifa „Arată autorul la articole” scoasă (BlogAutori): câmpurile autorului goale, ca pe pagina articolului.
        if (!\App\Support\BlogAutori::arata($this->cachedSettings($db instanceof PDO ? $db : null))) {
            $post = \App\Support\BlogAutori::golesteRand($post);
        }

        $this->jsonResponse([
            'ok' => true,
            'post' => $post,
        ]);
    }

    public function blogPost(array $params): void
    {
        $slug = trim((string) ($params['slug'] ?? ''));
        if ($slug === '') {
            $this->articolNegasit(null);
            return;
        }

        $db = $this->db();
        if (!$db instanceof PDO) {
            $this->articolNegasit(null);
            return;
        }
        $post = $this->loadPublishedBlogPostBySlug($db, $slug);
        if (!is_array($post)) {
            $this->articolNegasit($db);
            return;
        }
        // WP-24 (VT-X2): un articol doar pentru membri (fără pluginul `membri` nu există; cu el, nota pentru cine nu e
        // membru activ).
        $accesMembri = \App\Support\AccesMembri::decizie($db, $post);
        if ($accesMembri === \App\Support\AccesMembri::NEGASIT) {
            $this->articolNegasit($db);
            return;
        }
        if ($accesMembri === \App\Support\AccesMembri::NOTA) {
            $this->notaMembri($db, (string) ($post['title'] ?? ''));
            return;
        }

        $render = $this->buildBlogTemplateRender($post, $db);
        $seoMeta = $this->seoMetaFor($db, 'blog_post', (string) ((int) ($post['id'] ?? 0)));
        View::render('site/custom-page', array_merge([
            'title' => (string) ($post['title'] ?? 'Articol'),
            'page' => [
                'html_content' => (string) ($render['html'] ?? ''),
                'css_content' => (string) ($render['css'] ?? ''),
                'js_content' => (string) ($render['js'] ?? ''),
            ],
            'mannequinSectionHtml' => '',
            // WP-39 (BV-B5, VT-S1): BlogPosting, firimiturile și, la un articol-eveniment, Event.
            'jsonLd' => $this->jsonLdArticol($db, $post),
        ], $seoMeta));
    }

    /**
     * Datele structurate ale unui articol publicat (WP-39): BlogPosting (titlul, datele, autorul din Blog → Autori, poza,
     * descrierea, firma), firimiturile (Acasă → Blog → categoria activă a articolului → articolul) și, când articolul are o
     * dată de eveniment și un loc, Event. Pagina „doar pentru membri” nu ajunge aici (nota nu are date structurate).
     *
     * @return list<array<string, mixed>>
     */
    private function jsonLdArticol(PDO $db, array $post): array
    {
        try {
            $baza = rtrim($this->appUrl(), '/');
            $url = $baza . '/blog/' . rawurlencode((string) ($post['slug'] ?? ''));
            $settings = $this->cachedSettings($db);
            $firma = \App\Support\SeoMeta::numeMagazin($settings);
            $absolut = static function (string $adresa) use ($baza): string {
                $adresa = trim($adresa);
                if ($adresa === '' || str_contains($adresa, 'product-placeholder')) {
                    return '';
                }
                if (str_starts_with($adresa, '//')) {
                    return 'https:' . $adresa;
                }
                return preg_match('#^https?://#i', $adresa) === 1 ? $adresa : $baza . implode('/', array_map(
                    static fn (string $bucata): string => rawurlencode(rawurldecode($bucata)),
                    explode('/', '/' . ltrim($adresa, '/'))
                ));
            };
            $poza = $absolut((string) ($post['featured_image_url'] ?? ''));
            if ($poza === '') {
                $poza = $absolut((string) ($settings['store_seo_default_image_url'] ?? ''));
            }
            $descriere = trim(strip_tags((string) ($post['excerpt'] ?? '')));
            if ($descriere === '') {
                $descriere = (string) ($post['content'] ?? '');
            }
            $noduri = [];
            $articol = \App\Support\JsonLd::articol([
                'url' => $url,
                'titlu' => (string) ($post['title'] ?? ''),
                'publicat' => (string) ($post['published_at'] ?? ''),
                'modificat' => (string) ($post['updated_at'] ?? ''),
                // Bifa „Arată autorul la articole” scoasă (BlogAutori): autorul e firma (Organization), nu persoana.
                'autor' => \App\Support\BlogAutori::arata($settings) ? (string) ($post['author_name'] ?? '') : '',
                'imagini' => $poza !== '' ? [$poza] : [],
                'descriere' => $descriere,
                'firma' => $firma,
            ]);
            if ($articol !== []) {
                $noduri[] = $articol;
            }
            $firimituri = [['name' => 'Acasă', 'url' => $baza . '/'], ['name' => 'Blog', 'url' => $baza . '/blog']];
            $idCategorie = (int) ($post['category_id'] ?? 0);
            if ($idCategorie > 0) {
                $stmt = $db->prepare('SELECT name, slug FROM blog_categories WHERE id = ? AND is_active = 1 LIMIT 1');
                $stmt->execute([$idCategorie]);
                $categorie = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($categorie) && trim((string) $categorie['slug']) !== '' && trim((string) $categorie['name']) !== '') {
                    $firimituri[] = ['name' => (string) $categorie['name'], 'url' => $baza . '/blog/categorie/' . rawurlencode((string) $categorie['slug'])];
                }
            }
            $firimituri[] = ['name' => (string) ($post['title'] ?? '')];
            $nodFirimituri = \App\Support\JsonLd::firimituri($firimituri);
            if ($nodFirimituri !== []) {
                $noduri[] = $nodFirimituri;
            }
            if (trim((string) ($post['event_start_date'] ?? '')) !== '') {
                $pret = trim((string) ($post['event_price'] ?? ''));
                $eveniment = \App\Support\JsonLd::eveniment([
                    'url' => $url,
                    'nume' => (string) ($post['title'] ?? ''),
                    'inceput' => (string) $post['event_start_date'],
                    'sfarsit' => (string) ($post['event_end_date'] ?? ''),
                    'loc' => (string) ($post['event_location'] ?? ''),
                    'imagini' => $poza !== '' ? [$poza] : [],
                    'descriere' => $descriere,
                    // Prețul scris în articol: un număr (lei) sau „gratuit” (0); altfel fără ofertă.
                    'pret' => preg_match('/^\s*(gratuit|gratis|liber|free)\b/iu', $pret) === 1 ? 0.0
                        : (preg_match('/^\s*(\d+(?:[.,]\d+)?)/', $pret, $mPret) === 1 ? (float) str_replace(',', '.', $mPret[1]) : null),
                    'bilete' => (string) ($post['event_ticket_url'] ?? ''),
                    'organizator' => $firma,
                ]);
                if ($eveniment !== []) {
                    $noduri[] = $eveniment;
                }
            }
            return $noduri;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Articol de blog inexistent (nepublicat, programat, șters): pagina 404 a
     * magazinului, cu meniu, căutare și produse (A10), în loc de textul simplu de
     * până acum. Cu SEO_NOINDEX=0, sau pe o cale exclusă scrisă cu „//” (de exemplu
     * „//api/blog/posts”, citită de router ca /blog/posts), textul simplu, ca înainte.
     */
    private function articolNegasit(?PDO $db): void
    {
        if (!\App\Support\SeoIndexare::pagina404Magazin((string) ($_SERVER['REQUEST_URI'] ?? '/'))) {
            http_response_code(404);
            echo 'Articolul nu a fost găsit.';
            return;
        }
        $this->renderPagina404(
            'Articolul nu a fost găsit',
            'Este posibil ca linkul să fie vechi sau articolul să nu mai fie publicat. Caută produsul dorit sau vezi tot magazinul.',
            $db
        );
    }

    public function product(array $params): void
    {
        [$products, $db] = $this->loadProducts();
        $slug = $params['slug'] ?? '';

        $product = null;
        if ($db instanceof PDO) {
            $stmt = $db->prepare('SELECT * FROM products WHERE slug = :slug AND deleted_at IS NULL LIMIT 1');
            $stmt->execute(['slug' => $slug]);
            $product = $stmt->fetch() ?: null;
        }

        if ($product === null) {
            foreach ($products as $item) {
                if (($item['slug'] ?? '') === $slug) {
                    $product = $item;
                    break;
                }
            }
        }

        // WP-19 (C8): un produs inactiv se vede ca ciornă pe linkul lui (/produs/<slug>?draft=<cheie>), cu bara de ciornă,
        // fără cache și fără indexare; fără cheie, cu catalog_ascunde_inactive pornit, nu are pagină (ca un produs șters).
        $esteCiorna = false;
        if (is_array($product) && (int) ($product['is_active'] ?? 1) !== 1) {
            if (\App\Support\Catalog::cheiePotrivita($product, (string) ($_GET['draft'] ?? ''))) {
                $esteCiorna = true;
                header('Cache-Control: no-store, private');
                header('X-Robots-Tag: noindex, nofollow');
            } elseif (\App\Support\Catalog::ascundeInactive($this->cachedSettings($db))) {
                $product = null;
            }
        }

        if ($product === null) {
            // Modul WordPress (wp-compat.json): fără potrivirea aproximativă a nucleului; atașamentul, ghicirea, apoi 404,
            // ca la orice adresă necunoscută (paginaNegasita).
            if (\App\Support\WpCompat::activ()) {
                $this->paginaNegasita();
                return;
            }
            // Link vechi (site-ul anterior, Google, bookmark): dacă putem
            // identifica fără dubiu produsul, trimitem clientul direct la el.
            $potrivit = $this->gasesteProdusDupaSlugAproximativ($db, (string) $slug);
            if ($potrivit !== null && trim((string) ($potrivit['slug'] ?? '')) !== '') {
                header('Location: /produs/' . rawurlencode((string) $potrivit['slug']), true, 301);
                return;
            }
            $this->renderPagina404(
                'Produsul căutat nu mai există',
                'Este posibil ca linkul să fie vechi sau produsul să nu mai fie disponibil. Caută-l după nume sau vezi toate produsele din magazin.',
                $db
            );
            return;
        }

        // Pluginul statistici: produsul paginii, pentru scriptul ei (data paginii; nimic altceva nu se schimbă).
        \App\Support\Statistici::$produsPagina = (int) ($product['id'] ?? 0);
        // Același produs scris altfel (litere mari, alt fel de codare): 301 la
        // adresa lui, ca Google să vadă o singură adresă.
        $slugSalvat = (string) ($product['slug'] ?? '');
        if ($slugSalvat !== '' && $slugSalvat !== (string) $slug
            && \App\Support\SeoRedirects::redirectCanonic('/produs/' . rawurlencode($slugSalvat))) {
            return;
        }

        $product = $this->normalizeProduct($product);
        // Cu ERP-ul conectat, disponibilitatea vine din gestiune, nu din fișa
        // produsului. Dacă ERP-ul nu răspunde, rămâne stocul de pe site.
        $product = \App\Support\ErpStock::applyToProduct($db, $product);
        $product['bbd_entries'] = $this->decorateProductBbdEntriesWithAvailability($product);
        $isOutOfStock = (int) ($product['out_of_stock'] ?? 0) === 1;
        $extraFields = [];
        $template = null;
        $templateRender = null;
        $productReviews = [
            'count' => 0,
            'average' => 0.0,
            'average_label' => '0.0',
            'stars_html' => '',
            'list_html' => '<p class="product-reviews-empty">Nu există review-uri încă.</p>',
            'form_html' => '',
            'section_html' => '',
            'items' => [],
        ];
        // Setările înaintea produselor similare: cardurile lor scriu descrierea implicită (catalog_descriere_implicita) la un
        // produs fără descriere scurtă.
        $settings = $db instanceof PDO ? Settings::all($db) : [];
        $similarProducts = $this->buildSimilarProductsForSite($products, $product);
        $similarProductsSectionHtml = $this->buildSimilarProductsSectionHtml($similarProducts, $settings);
        if ($db instanceof PDO) {
            $this->ensureProductCustomSchema($db);
            $extraFields = $this->loadProductExtraFieldsForSite($db, (int) ($product['id'] ?? 0));
            $productReviews = $this->loadProductReviewsForSite($db, $product);
            $template = $this->loadProductTemplateForSite(
                $db,
                (int) ($product['product_template_id'] ?? 0)
            );
            if (is_array($template)) {
                // Pluginul pachete_produse (din Biovitality 90afd46): produsele pachetului, pentru sloturile {{bundle_item_N_*}}.
                $elementePachet = \App\Support\PacheteProduse::pentruPagina($db, $product['bundle_items_json'] ?? '[]');
                // Și pachetele din care face parte produsul, doar când șablonul le cere ({{product_bundles_section}},
                // {{product_bundle_N_*}}, {{product_bundles_count}}): altfel nicio citire în plus.
                $pacheteProdus = str_contains((string) ($template['html_content'] ?? '') . (string) ($template['css_content'] ?? '')
                    . (string) ($template['js_content'] ?? ''), '{{product_bundle') ? $this->pacheteProdusului($db, $products, $product) : [];
                $templateRender = $this->buildProductTemplateRender($template, $product, $extraFields, $settings, $productReviews, $similarProducts,
                    $elementePachet, $pacheteProdus);
            }
        }
        // Pluginul pachete_produse: „Ce conține pachetul” pe pagina unui pachet al cărui șablon nu folosește sloturile
        // {{bundle_item_…}}; altfel (și fără plugin) gol, iar pagina rămâne cea de dinainte.
        $pachetContinutHtml = $db instanceof PDO
            ? \App\Support\PacheteProduse::sectiuneContinut($db, $product, is_array($templateRender) ? $template : null)
            : '';

        $productSeoMeta = [];
        if ($db instanceof PDO) {
            $productSeoMeta = $this->seoMetaFor($db, 'product', (string) ((int) ($product['id'] ?? 0)));
        }
        if (\App\Support\SeoMeta::activ()) {
            // O singură regulă pentru titlul de produs (vezi SeoMeta::titluProdus):
            // titlul scris rămâne, cel care doar repetă numele se face din nume și
            // marcă. Fără descriere scrisă: descrierea scurtă a produsului.
            $productSeoMeta['metaTitle'] = \App\Support\SeoMeta::titluProdus(
                (string) ($product['name'] ?? ''),
                (string) ($product['brand'] ?? ''),
                (string) ($productSeoMeta['metaTitle'] ?? ''),
                \App\Support\SeoMeta::numeMagazin($settings !== [] ? $settings : $this->cachedSettings($db))
            );
            if (trim((string) ($productSeoMeta['metaDescription'] ?? '')) === '') {
                $productSeoMeta['metaDescription'] = \App\Support\SeoMeta::descriereProdus(
                    (string) ($product['short_description'] ?? ''),
                    (string) ($product['description'] ?? '')
                );
            }
        }
        // Poza la distribuire (og:image): poza scrisă la SEO, altfel poza
        // principală a produsului; layout-ul face din ea varianta 1200×630.
        if (trim((string) ($productSeoMeta['metaImageUrl'] ?? '')) === '') {
            foreach ($this->extractProductImageUrls($product, true) as $imagineProdus) {
                if (!str_contains((string) $imagineProdus, 'product-placeholder')) {
                    $productSeoMeta['metaImageUrl'] = (string) $imagineProdus;
                    break;
                }
            }
        }
        $productSeoMeta['metaImageAlt'] = (string) ($product['name'] ?? '');
        $jsonLd = [];
        try {
            $jsonLd = $this->jsonLdProdus($product, $productReviews, is_array($template) ? (string) ($template['html_content'] ?? '') : null);
        } catch (Throwable) {
            // Datele structurate nu au voie să strice pagina produsului.
            $jsonLd = [];
        }
        View::render('site/product', array_merge([
            'product' => $product,
            'esteCiorna' => $esteCiorna,
            'extraFields' => $extraFields,
            'productReviews' => $productReviews,
            'similarProducts' => $similarProducts,
            'similarProductsSectionHtml' => $similarProductsSectionHtml,
            'productTemplate' => $template,
            'productTemplateRender' => $templateRender,
            'pachetContinutHtml' => $pachetContinutHtml,
            'quantityConfig' => [
                'style' => in_array((string) ($settings['store_quantity_control_style'] ?? 'default'), ['default', 'stepper'], true)
                    ? (string) ($settings['store_quantity_control_style'] ?? 'default')
                    : 'default',
                'apply_product_template' => (string) ($settings['store_quantity_apply_product_template'] ?? '0') === '1',
            ],
            'isOutOfStock' => $isOutOfStock,
            // Textul unui produs similar fără descriere scurtă (WP-16, DB-14; un site existent își păstrează textul prin înghețare).
            'descriereImplicita' => (string) ($settings['catalog_descriere_implicita'] ?? ''),
            // Bulina de reducere lângă preț (portul 1ca7148), doar cu setarea (implicit oprită).
            'bulinaReducere' => (string) ($settings['produs_bulina_reducere'] ?? '0') === '1',
            'title' => (string) $product['name'],
            'jsonLd' => $jsonLd,
        ], $productSeoMeta));
    }

    public function productReviewSubmit(array $params): void
    {
        $slug = trim((string) ($params['slug'] ?? ''));
        if ($slug === '') {
            header('Location: ' . \App\Support\Catalog::url($this->cachedSettings($this->db())));
            return;
        }

        $db = $this->db();
        if (!$db instanceof PDO) {
            Flash::set('error', 'Conexiunea DB nu este disponibilă momentan.');
            header('Location: /produs/' . rawurlencode($slug) . '#product-reviews');
            return;
        }
        $this->ensureProductCustomSchema($db);

        $stmt = $db->prepare('SELECT id, slug, name FROM products WHERE slug = :slug AND deleted_at IS NULL LIMIT 1');
        $stmt->execute(['slug' => $slug]);
        $product = $stmt->fetch() ?: null;
        if (!is_array($product)) {
            $this->renderPagina404(
                'Produsul căutat nu mai există',
                'Recenzia nu a putut fi salvată pentru că produsul nu mai este disponibil.',
                $db
            );
            return;
        }
        // Bifa „Recenziile se pot da și la pachete” scoasă (App\Support\RecenziiPachete): la un pachet nu se primesc recenzii.
        if (\App\Support\RecenziiPachete::ascuns((int) ($product['id'] ?? 0), $db)) {
            Flash::set('error', 'La pachete nu se pot lăsa recenzii.');
            header('Location: /produs/' . rawurlencode((string) $product['slug']));
            return;
        }

        $customer = CustomerAuth::user($db);
        $defaultName = is_array($customer)
            ? trim((string) (($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? '')))
            : '';
        $name = trim((string) ($_POST['review_name'] ?? $defaultName));
        $rating = (int) ($_POST['review_rating'] ?? 5);
        $rating = max(1, min(5, $rating));
        $text = trim((string) ($_POST['review_text'] ?? ''));

        if (mb_strlen($name) < 2) {
            Flash::set('error', 'Completează numele pentru review.');
            header('Location: /produs/' . rawurlencode((string) $product['slug']) . '#product-reviews');
            return;
        }
        if (mb_strlen($text) < 6) {
            Flash::set('error', 'Review-ul este prea scurt.');
            header('Location: /produs/' . rawurlencode((string) $product['slug']) . '#product-reviews');
            return;
        }

        $payload = [
            'product_id' => (int) ($product['id'] ?? 0),
            'user_name' => $name,
            'user_email' => (string) (($customer['email'] ?? '') ?: ''),
            'rating' => $rating,
            'review_text' => $text,
            'source' => 'product_page',
        ];
        $motivSpam = $this->verificaSpamRecenzie($db, $name, $text, (string) $payload['user_email']);
        $idRecenzie = 0;
        try {
            $insert = $db->prepare(
                'INSERT INTO product_reviews (product_id, user_name, user_email, rating, review_text, source, is_approved)
                 VALUES (:product_id, :user_name, :user_email, :rating, :review_text, :source, 0)'
            );
            $insert->execute($payload);
            $idRecenzie = (int) $db->lastInsertId();
        } catch (Throwable) {
            try {
                $insert = $db->prepare(
                    'INSERT INTO product_reviews (product_id, user_name, user_email, rating, review_text, is_approved)
                     VALUES (:product_id, :user_name, :user_email, :rating, :review_text, 0)'
                );
                $insert->execute([
                    'product_id' => (int) $payload['product_id'],
                    'user_name' => (string) $payload['user_name'],
                    'user_email' => (string) $payload['user_email'],
                    'rating' => (int) $payload['rating'],
                    'review_text' => (string) $payload['review_text'],
                ]);
                $idRecenzie = (int) $db->lastInsertId();
            } catch (Throwable) {
                $legacyInsert = $db->prepare(
                    'INSERT INTO reviews (product_id, user_name, rating, review_text, is_approved)
                     VALUES (:product_id, :user_name, :rating, :review_text, 0)'
                );
                $legacyInsert->execute([
                    'product_id' => (int) $payload['product_id'],
                    'user_name' => (string) $payload['user_name'],
                    'rating' => (int) $payload['rating'],
                    'review_text' => (string) $payload['review_text'],
                ]);
            }
        }

        $this->marcheazaRecenzia($db, $idRecenzie, $motivSpam);

        Flash::set('success', 'Mulțumim! Review-ul tău a fost trimis și așteaptă aprobarea.');
        header('Location: /produs/' . rawurlencode((string) $product['slug']) . '#product-reviews');
    }

    public function reviewFormSubmit(): void
    {
        $redirectRaw = trim((string) ($_POST['redirect_to'] ?? '/'));
        $redirectTo = $this->safeRedirectPath($redirectRaw, '/');

        $db = $this->db();
        if (!$db instanceof PDO) {
            Flash::set('error', 'Conexiunea DB nu este disponibilă momentan.');
            header('Location: ' . $redirectTo);
            return;
        }
        $this->ensureProductCustomSchema($db);

        $productId = (int) ($_POST['product_id'] ?? 0);
        $customer = CustomerAuth::user($db);
        $defaultName = is_array($customer)
            ? trim((string) (($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? '')))
            : '';
        $name = trim((string) ($_POST['review_name'] ?? $defaultName));
        $email = trim((string) ($_POST['review_email'] ?? ''));
        if ($email === '' && is_array($customer)) {
            $email = trim((string) ($customer['email'] ?? ''));
        }
        $rating = (int) ($_POST['review_rating'] ?? 5);
        $rating = max(1, min(5, $rating));
        $text = trim((string) ($_POST['review_text'] ?? ''));

        if ($productId <= 0) {
            Flash::set('error', 'Selectează un produs pentru recenzie.');
            header('Location: ' . $redirectTo);
            return;
        }

        $stmt = $db->prepare('SELECT id FROM products WHERE id = :id AND deleted_at IS NULL LIMIT 1');
        $stmt->execute(['id' => $productId]);
        $product = $stmt->fetch() ?: null;
        if (!is_array($product)) {
            Flash::set('error', 'Produsul selectat nu a fost găsit.');
            header('Location: ' . $redirectTo);
            return;
        }
        // Un pachet, cu bifa „Recenziile se pot da și la pachete” scoasă: nu e în listă, deci nici aici.
        if (\App\Support\RecenziiPachete::ascuns($productId, $db)) {
            Flash::set('error', 'La pachete nu se pot lăsa recenzii. Alege un produs din listă.');
            header('Location: ' . $redirectTo);
            return;
        }

        if (mb_strlen($name) < 2) {
            Flash::set('error', 'Completează numele pentru recenzie.');
            header('Location: ' . $redirectTo);
            return;
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            Flash::set('error', 'Adresa de email nu este validă.');
            header('Location: ' . $redirectTo);
            return;
        }
        if (mb_strlen($text) < 6) {
            Flash::set('error', 'Recenzia este prea scurtă.');
            header('Location: ' . $redirectTo);
            return;
        }

        $payload = [
            'product_id' => $productId,
            'user_name' => $name,
            'user_email' => $email,
            'rating' => $rating,
            'review_text' => $text,
            'source' => 'qr_form',
        ];
        $motivSpam = $this->verificaSpamRecenzie($db, $name, $text, $email);
        try {
            $insert = $db->prepare(
                'INSERT INTO product_reviews (product_id, user_name, user_email, rating, review_text, source, is_approved)
                 VALUES (:product_id, :user_name, :user_email, :rating, :review_text, :source, 0)'
            );
            $insert->execute($payload);
        } catch (Throwable) {
            $insert = $db->prepare(
                'INSERT INTO product_reviews (product_id, user_name, user_email, rating, review_text, is_approved)
                 VALUES (:product_id, :user_name, :user_email, :rating, :review_text, 0)'
            );
            $insert->execute([
                'product_id' => (int) $payload['product_id'],
                'user_name' => (string) $payload['user_name'],
                'user_email' => (string) $payload['user_email'],
                'rating' => (int) $payload['rating'],
                'review_text' => (string) $payload['review_text'],
            ]);
        }

        $this->marcheazaRecenzia($db, (int) $db->lastInsertId(), $motivSpam);

        Flash::set('success', 'Mulțumim! Recenzia a fost trimisă și va apărea după aprobare.');
        header('Location: ' . $redirectTo);
    }

    /**
     * Cuponul comenzii (dacă are) mai poate fi folosit? Blochează rândul lui (SELECT … FOR UPDATE, până la sfârșitul
     * tranzacției comenzii) și refolosește regula din coș (CheckoutCalculator::cuponMaiPoateFiFolosit): unicul încă
     * nefolosit, cel cu max_uses_total sub limită. Fără cupon, fără rândul lui sau fără tabel: true, ca înainte.
     *
     * @param array<string, mixed> $summary
     */
    private function cuponulMaiPoateFiFolosit(PDO $db, array $summary): bool
    {
        $cod = strtoupper(trim((string) ($summary['coupon']['code'] ?? '')));
        if ($cod === '') {
            return true;
        }
        try {
            $stmt = $db->prepare('SELECT * FROM coupons WHERE code = :code LIMIT 1 FOR UPDATE');
            $stmt->execute(['code' => $cod]);
            $cupon = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return true;
        }
        return !is_array($cupon) || \App\Support\CheckoutCalculator::cuponMaiPoateFiFolosit($db, $cupon);
    }

    /**
     * WP-21 (C10, din Biovitality 8ba8ddd, 0c682b3): recenzia arată a spam? Formularele de recenzie sunt ținta
     * scanerelor automate (payload-uri de injecție), care umpleau lista „În așteptare” din admin. Motivul, sau null.
     */
    private function verificaSpamRecenzie(PDO $db, string $name, string $text, string $email): ?string
    {
        return \App\Support\ReviewGuard::motiv([
            'name' => $name,
            'text' => $text,
            'email' => $email,
            'ip' => \App\Support\ReviewGuard::ip(),
            'honeypot' => (string) ($_POST['review_website'] ?? ''),
            'opened_at' => (int) ($_POST['review_opened_at'] ?? 0),
        ], $db);
    }

    /**
     * WP-21 (C10): rândul tocmai inserat în product_reviews ($id; 0 = salvată în tabelul vechi `reviews`, nimic de
     * marcat) primește adresa vizitatorului și, dacă e cazul, marcajul de spam cu motivul.
     * Separat de INSERT, ca salvarea să meargă și pe o bază fără coloanele noi (migrarea recenzii/0030 încă nerulată):
     * acolo recenzia rămâne în așteptare, ca înainte.
     */
    private function marcheazaRecenzia(PDO $db, int $id, ?string $motivSpam): void
    {
        if ($id <= 0) {
            return;
        }
        \App\Support\ReviewGuard::curataAdreseVechi($db, $this->cachedSettings($db));
        try {
            $db->prepare('UPDATE product_reviews SET ip_address = :ip, is_spam = :spam, spam_reason = :motiv WHERE id = :id')
                ->execute([
                    'ip' => \App\Support\ReviewGuard::ip() !== '' ? \App\Support\ReviewGuard::ip() : null,
                    'spam' => $motivSpam === null ? 0 : 1,
                    'motiv' => $motivSpam,
                    'id' => $id,
                ]);
        } catch (Throwable) {
            // Fără coloanele anti-spamului: recenzia rămâne în așteptare.
        }
    }

    public function gdprAgreementSubmit(): void
    {
        $redirectRaw = trim((string) ($_POST['redirect_to'] ?? '/acorduri-gdpr#gdpr-agreement-form'));
        $redirectTo = $this->safeRedirectPath($redirectRaw, '/acorduri-gdpr#gdpr-agreement-form');

        $subiectNumeComplet = trim((string) ($_POST['subiect_nume_complet'] ?? ''));
        $ciSerie = strtoupper(trim((string) ($_POST['ci_serie'] ?? '')));
        $ciNumar = trim((string) ($_POST['ci_numar'] ?? ''));
        $ciEmitent = trim((string) ($_POST['ci_emitent'] ?? ''));
        $ciDataEliberare = trim((string) ($_POST['ci_data_eliberare'] ?? ''));
        $nume = trim((string) ($_POST['nume'] ?? ''));
        $prenume = trim((string) ($_POST['prenume'] ?? ''));
        $cnp = preg_replace('/\s+/', '', (string) ($_POST['cnp'] ?? '')) ?? '';
        $cuim = trim((string) ($_POST['cuim'] ?? ''));
        $telefon = trim((string) ($_POST['telefon'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $adresaCorespondenta = trim((string) ($_POST['adresa_corespondenta'] ?? ''));
        $institutieMedicala = trim((string) ($_POST['institutie_medicala'] ?? ''));
        $institutieActivitate = trim((string) ($_POST['institutie_activitate'] ?? ''));
        $institutieAdresa = trim((string) ($_POST['institutie_adresa'] ?? ''));
        $institutieActivitateAdresa = trim((string) ($_POST['institutie_activitate_adresa'] ?? ''));
        $tipMedic = trim((string) ($_POST['tip_medic'] ?? ''));
        $specializare = trim((string) ($_POST['specializare'] ?? ''));
        $dataSemnare = trim((string) ($_POST['data_semnare'] ?? ''));
        $numeSemnatura = trim((string) ($_POST['nume_semnatura'] ?? ''));
        $signatureDataUrl = trim((string) ($_POST['signature_data_url'] ?? ''));
        $formInput = [
            'subiect_nume_complet' => $subiectNumeComplet,
            'ci_serie' => $ciSerie,
            'ci_numar' => $ciNumar,
            'ci_emitent' => $ciEmitent,
            'ci_data_eliberare' => $ciDataEliberare,
            'nume' => $nume,
            'prenume' => $prenume,
            'cnp' => $cnp,
            'cuim' => $cuim,
            'telefon' => $telefon,
            'email' => $email,
            'adresa_corespondenta' => $adresaCorespondenta,
            'institutie_medicala' => $institutieMedicala,
            'institutie_activitate' => $institutieActivitate,
            'institutie_adresa' => $institutieAdresa,
            'institutie_activitate_adresa' => $institutieActivitateAdresa,
            'tip_medic' => $tipMedic,
            'specializare' => $specializare,
            'data_semnare' => $dataSemnare,
            'nume_semnatura' => $numeSemnatura,
            'signature_data_url' => $signatureDataUrl,
        ];
        $fail = function (string $message) use ($formInput, $redirectTo): void {
            $this->storeGdprAgreementOldInput($formInput);
            Flash::set('error', $message);
            header('Location: ' . $redirectTo);
        };

        $db = $this->db();
        if (!$db instanceof PDO) {
            $fail('Conexiunea DB nu este disponibilă momentan.');
            return;
        }
        $this->ensureGdprAgreementsSchema($db);

        if ($numeSemnatura === '') {
            $fail('Numele în clar este obligatoriu.');
            return;
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $fail('Adresa de email nu este validă.');
            return;
        }
        if ($cnp !== '' && preg_match('/^\d{13}$/', $cnp) !== 1) {
            $fail('CNP-ul trebuie să conțină exact 13 cifre.');
            return;
        }

        $ciDateNormalized = null;
        if ($ciDataEliberare !== '') {
            $ciDateNormalized = $this->normalizeFormDate($ciDataEliberare);
        }
        if ($ciDataEliberare !== '' && $ciDateNormalized === null) {
            $fail('Data eliberării CI nu este validă.');
            return;
        }
        $semnareDateNormalized = null;
        if ($dataSemnare !== '') {
            $semnareDateNormalized = $this->normalizeFormDate($dataSemnare);
        }
        if ($dataSemnare !== '' && $semnareDateNormalized === null) {
            $fail('Data semnării nu este validă.');
            return;
        }

        if (!str_starts_with($signatureDataUrl, 'data:image/png;base64,')
            && !str_starts_with($signatureDataUrl, 'data:image/jpeg;base64,')
            && !str_starts_with($signatureDataUrl, 'data:image/webp;base64,')
        ) {
            $fail('Semnătura este invalidă. Te rugăm semnează din nou.');
            return;
        }
        if (strlen($signatureDataUrl) > 2_500_000) {
            $fail('Semnătura este prea mare. Șterge și semnează din nou.');
            return;
        }

        try {
            $insert = $db->prepare(
                'INSERT INTO gdpr_agreements (
                    subiect_nume_complet, ci_serie, ci_numar, ci_emitent, ci_data_eliberare,
                    nume, prenume, cnp, cuim, telefon, email, adresa_corespondenta,
                    institutie_medicala, institutie_activitate, institutie_adresa, institutie_activitate_adresa,
                    tip_medic, specializare, data_semnare, nume_semnatura, signature_data_url,
                    source_url, ip_address, user_agent, created_at
                 ) VALUES (
                    :subiect_nume_complet, :ci_serie, :ci_numar, :ci_emitent, :ci_data_eliberare,
                    :nume, :prenume, :cnp, :cuim, :telefon, :email, :adresa_corespondenta,
                    :institutie_medicala, :institutie_activitate, :institutie_adresa, :institutie_activitate_adresa,
                    :tip_medic, :specializare, :data_semnare, :nume_semnatura, :signature_data_url,
                    :source_url, :ip_address, :user_agent, NOW()
                )'
            );
            $insert->execute([
                'subiect_nume_complet' => $subiectNumeComplet,
                'ci_serie' => $ciSerie,
                'ci_numar' => $ciNumar,
                'ci_emitent' => $ciEmitent,
                'ci_data_eliberare' => $ciDateNormalized,
                'nume' => $nume,
                'prenume' => $prenume,
                'cnp' => $cnp,
                'cuim' => $cuim,
                'telefon' => $telefon,
                'email' => $email,
                'adresa_corespondenta' => $adresaCorespondenta,
                'institutie_medicala' => $institutieMedicala,
                'institutie_activitate' => $institutieActivitate,
                'institutie_adresa' => $institutieAdresa,
                'institutie_activitate_adresa' => $institutieActivitateAdresa,
                'tip_medic' => $tipMedic,
                'specializare' => $specializare,
                'data_semnare' => $semnareDateNormalized,
                'nume_semnatura' => $numeSemnatura,
                'signature_data_url' => $signatureDataUrl,
                'source_url' => trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? ''))) ?: null,
                'ip_address' => \App\Support\IpClient::adresa() ?: null,
                'user_agent' => trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')) ?: null,
            ]);
        } catch (Throwable) {
            $fail('Nu am putut salva acordul GDPR. Încearcă din nou.');
            return;
        }

        $this->clearGdprAgreementOldInput();
        header('Location: /gdpr-agreements/success?back=' . rawurlencode($redirectTo));
    }

    public function gdprAgreementSuccess(): void
    {
        $backRaw = trim((string) ($_GET['back'] ?? '/acorduri-gdpr'));
        $backUrl = $this->safeRedirectPath($backRaw, '/acorduri-gdpr');
        View::render('site/gdpr-agreement-success', [
            'title' => 'Acord GDPR salvat',
            'backUrl' => $backUrl,
        ]);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function storeGdprAgreementOldInput(array $input): void
    {
        $allowed = [
            'subiect_nume_complet',
            'ci_serie',
            'ci_numar',
            'ci_emitent',
            'ci_data_eliberare',
            'nume',
            'prenume',
            'cnp',
            'cuim',
            'telefon',
            'email',
            'adresa_corespondenta',
            'institutie_medicala',
            'institutie_activitate',
            'institutie_adresa',
            'institutie_activitate_adresa',
            'tip_medic',
            'specializare',
            'data_semnare',
            'nume_semnatura',
            'signature_data_url',
        ];
        $old = [];
        foreach ($allowed as $field) {
            $value = (string) ($input[$field] ?? '');
            if ($field === 'signature_data_url' && strlen($value) > 2_500_000) {
                $value = '';
            }
            $old[$field] = $value;
        }
        $_SESSION['gdpr_agreement_old_input'] = $old;
    }

    /**
     * @return array<string, string>
     */
    private function consumeGdprAgreementOldInput(): array
    {
        $raw = $_SESSION['gdpr_agreement_old_input'] ?? null;
        unset($_SESSION['gdpr_agreement_old_input']);
        if (!is_array($raw)) {
            return [];
        }
        $clean = [];
        foreach ($raw as $field => $value) {
            if (!is_string($field)) {
                continue;
            }
            $clean[$field] = (string) $value;
        }
        return $clean;
    }

    private function clearGdprAgreementOldInput(): void
    {
        unset($_SESSION['gdpr_agreement_old_input']);
    }

    public function cart(): void
    {
        $db = $this->db();
        $cartState = $this->buildCartRenderState($db);
        $summary = $cartState['summary'];
        $quantityUi = $cartState['quantity_ui'];
        // Fereastra avertismentului pentru produsul abia adăugat pe drumul clasic.
        $avertismenteDeAratat = AvertismentProduse::preiaDeAratat($db);

        $cartPage = $this->findPublishedPageBySlug('cos');
        if (is_array($cartPage)) {
            $settings = $this->cachedSettings($db);
            View::render('site/custom-page', array_merge([
                'title' => (string) ($cartPage['title'] ?? 'Coș'),
                'page' => $cartPage,
                'mannequinSectionHtml' => $this->renderMannequinSection($db, $settings),
                'cartFormHtml' => $this->renderCartSection($summary, $quantityUi, (bool) ($cartState['is_logged_in'] ?? false)),
                'avertismenteDeAratat' => $avertismenteDeAratat,
            ], $this->customPageSeoMeta($db instanceof PDO ? $db : null, $cartPage)));
            return;
        }

        View::render('site/cart', [
            'title' => 'Coș',
            'summary' => $summary,
            'quantityUi' => $quantityUi,
            'avertismenteDeAratat' => $avertismenteDeAratat,
            // Pluginul cadouri_checkout: cadourile de sub produse (null = nimic, pagina de dinainte).
            'stareCadouri' => \App\Support\CadouriCheckout::stare($db, $summary),
        ]);
    }

    public function checkout(): void
    {
        if (isset($_GET['stripe_cancelled']) || isset($_GET['euplatesc_cancelled'])) {
            Flash::set('error', 'Plata cu cardul a fost anulată. Poți reîncerca checkout-ul.');
        }
        if (isset($_GET['euplatesc_failed'])) {
            Flash::set('error', 'Plata cu cardul nu a fost aprobată. Poți reîncerca sau alege plata ramburs.');
        }

        $db = $this->db();
        $checkoutState = $this->buildCheckoutRenderState($db);
        \App\Support\Statistici::laCheckout($db instanceof PDO ? $db : null);
        $summary = $checkoutState['summary'];
        $values = $checkoutState['values'];
        $fanCounties = $checkoutState['fan_counties'];
        $settings = $this->cachedSettings($db);
        $checkoutPage = $this->findPublishedPageBySlug('checkout');
        if (is_array($checkoutPage)) {
            View::render('site/custom-page', array_merge([
                'title' => (string) ($checkoutPage['title'] ?? 'Checkout'),
                'page' => $checkoutPage,
                'mannequinSectionHtml' => $this->renderMannequinSection($db, $settings),
                'checkoutFormHtml' => $this->renderCheckoutSection($summary, $values, $fanCounties, (bool) ($checkoutState['is_logged_in'] ?? false)),
            ], $this->customPageSeoMeta($db instanceof PDO ? $db : null, $checkoutPage)));
            return;
        }

        View::render('site/checkout', [
            'title' => 'Checkout',
            'summary' => $summary,
            'values' => $values,
            'checkoutHtml' => $this->renderCheckoutSection($summary, $values, $fanCounties, (bool) ($checkoutState['is_logged_in'] ?? false)),
        ]);
    }

    public function checkoutSubmit(): void
    {
        $db = $this->db();
        if (!$db instanceof PDO) {
            Flash::set('error', 'Baza de date nu este configurată. Comanda nu poate fi salvată.');
            header('Location: /checkout');
            return;
        }
        // Magazinul „se oprește”: nicio comandă nouă (cele începute se termină).
        if (!\App\Support\Plugins::permiteInceput('magazin')) {
            Flash::set('error', 'Momentan nu se mai pot plasa comenzi online.');
            header('Location: /checkout');
            return;
        }
        $this->ensureStripeSchema($db);
        $this->ensureCustomerSchema($db);
        $this->ensureCheckoutAntiBotSchema($db);
        $this->ensureProductCustomSchema($db);
        CheckoutCalculator::ensureOrderShippingSchema($db);

        // Datele completate se rețin ÎNAINTE de filtrul anti-bot: dacă filtrul
        // respinge cererea, clientul se întoarce pe /checkout cu formularul
        // completat, nu gol (altfel ar retasta toată adresa la fiecare eroare).
        $this->rememberCheckoutInput();

        // Ridicarea personală de la sediu (portul 807058e): transport 0 și fără AWB. Se primește doar cât e
        // pornită din Setări livrare (și pluginul livrării primește lucruri noi) — o bifă trimisă de mână cu opțiunea
        // oprită e refuzată, nu ignorată în tăcere (clientul ar plăti transportul crezând că ridică el comanda). Cu
        // FANbox nu se poate amândouă: una e la sediu, cealaltă la un locker.
        $ridicarePersonala = isset($_POST['ridicare_personala']);
        if ($ridicarePersonala && !\App\Support\RidicarePersonala::activa(Settings::all($db))) {
            \App\Support\RidicarePersonala::alege(false);
            Flash::set('error', 'Ridicarea personală de la sediu nu mai este disponibilă. Alege livrarea prin curier.');
            header('Location: /checkout');
            return;
        }
        if ($ridicarePersonala && isset($_POST['livrare_fanbox'])) {
            Flash::set('error', 'Alege fie ridicarea personală de la sediu, fie livrarea la FANbox — nu amândouă.');
            header('Location: /checkout');
            return;
        }
        \App\Support\RidicarePersonala::alege($ridicarePersonala);

        // Alegerea FANbox vine din formular; fără punct ales, comanda n-are
        // unde fi livrată, deci o oprim aici, nu la generarea AWB-ului.
        $laFanbox = !$ridicarePersonala && isset($_POST['livrare_fanbox']) && \App\Support\Plugins::permiteInceput('livrare_fan');
        $lockerId = $laFanbox ? (int) ($_POST['fan_locker_id'] ?? 0) : 0;
        \App\Support\CheckoutCalculator::alegeFanbox($lockerId, $laFanbox);
        $locker = null;
        if ($lockerId > 0) {
            $locker = \App\Support\FanLockers::dupaId($db, $lockerId);
            if ($locker === null) {
                Flash::set('error', 'Punctul FANbox ales nu mai este disponibil. Alege altul.');
                header('Location: /checkout');
                return;
            }
        } elseif ($laFanbox) {
            Flash::set('error', 'Alege punctul FANbox la care vrei livrarea.');
            header('Location: /checkout');
            return;
        }

        $antiBotError = $this->validateCheckoutAntiBot($db);
        if ($antiBotError !== null) {
            Flash::set('error', $antiBotError);
            header('Location: /checkout');
            return;
        }

        $billing = $this->validateCheckout($ridicarePersonala);
        if ($billing === null) {
            header('Location: /checkout');
            return;
        }

        Cart::setCounty($billing['billing_county']);
        CheckoutCalculator::setLocalitate((string) ($billing['billing_city'] ?? ''));
        $settings = Settings::all($db);
        $summary = CheckoutCalculator::buildSummary($db, $settings);
        // Pluginul campanii: un cupon refuzat fiindcă se aplica doar produselor din oferta campaniei nu dispare tăcut din
        // comandă: clientul e întors în coș, cu mesajul (cuponul nu se atașează, deci nu se consumă).
        if (($summary['coupon_error'] ?? null) === CheckoutCalculator::MESAJ_CUPON_OFERTA && Cart::coupon() !== null) {
            Cart::clearCoupon();
            Flash::set('error', CheckoutCalculator::MESAJ_CUPON_OFERTA);
            header('Location: /cos');
            return;
        }
        $requiresShippingCharge = $this->requiresFanLiveShippingCharge($settings, $summary);
        $shippingError = null;
        $liveShippingCost = $this->resolveFanLiveShipping($settings, $summary, $billing, $shippingError);
        if ($liveShippingCost !== null) {
            $summary['shipping'] = $liveShippingCost;
            $summary['total'] = max(
                0,
                (float) $summary['subtotal']
                    - (float) $summary['discount']
                    - (float) ($summary['points_discount'] ?? 0.0)
                    + $liveShippingCost
                    + (float) ($summary['vat_additional'] ?? 0.0)
            );
        } elseif (\App\Support\ShippingPricing::tarifLiveFan($settings) && $requiresShippingCharge) {
            $message = trim((string) $shippingError);
            if ($message === '') {
                $message = 'Nu am putut calcula transportul prin FAN Courier. Verifică localitatea/județul și încearcă din nou.';
            }
            Flash::set('error', $message);
            header('Location: /checkout');
            return;
        }

        // Ridicarea de la sediu: transportul e 0 orice ar fi spus calculele de mai sus, iar totalul se reface din
        // aceleași piese. Suma trimisă la procesatorul de card (BT, EuPlătesc, Stripe) vine din acest total.
        if ($ridicarePersonala) {
            $summary['shipping'] = 0.0;
            $summary['total'] = max(
                0,
                (float) $summary['subtotal']
                    - (float) $summary['discount']
                    - (float) ($summary['points_discount'] ?? 0.0)
                    + (float) ($summary['vat_additional'] ?? 0.0)
            );
        }

        if ($summary['lines'] === []) {
            Flash::set('error', 'Coșul este gol.');
            header('Location: /cos');
            return;
        }

        // Ultima verificare de stoc înainte de a scrie comanda: între adăugarea
        // în coș și plasare, altcineva putea cumpăra ultimele bucăți.
        foreach ($summary['lines'] as $linie) {
            $produsStoc = $this->findProductById((int) ($linie['id'] ?? 0));
            // Coșul arată acum și produsele marcate epuizate în fișa de pe site
            // (înainte dispăreau tăcut din listă, deși contorul le număra), deci
            // oprirea lor se face aici, la finalizare, cu mesaj — nu prin
            // ștergerea lor pe nesimțite din coș.
            if (
                is_array($produsStoc)
                && (int) ($produsStoc['out_of_stock'] ?? 0) === 1
                && !\App\Support\Precomanda::estePrecomanda($produsStoc)
            ) {
                Flash::set(
                    'error',
                    trim((string) ($linie['name'] ?? 'Un produs')) . ': produsul este epuizat momentan.'
                        . ' Scoate-l din coș ca să poți finaliza comanda.'
                );
                header('Location: /cos');
                return;
            }
            $limitaStoc = is_array($produsStoc) ? $this->limitaStocProdus($produsStoc) : null;
            if ($limitaStoc !== null && (int) ($linie['quantity'] ?? 0) > $limitaStoc) {
                Flash::set(
                    'error',
                    trim((string) ($linie['name'] ?? 'Un produs')) . ': ' . $this->mesajLimitaProdus($produsStoc, $limitaStoc)
                        . ' Ajustează cantitatea din coș.'
                );
                header('Location: /cos');
                return;
            }
        }
        // La fel stocul ofertelor BBD (WP-12, C1b): prețul redus al unei oferte se dă doar cât mai are
        // bucăți — stocul ei minus ce au rezervat comenzile active cu aceeași cheie
        // (decorateProductBbdEntriesWithAvailability). Coșul se verifică la adăugare, dar între timp
        // altcineva putea lua ultimele bucăți ale ofertei la prețul redus. Liniile coșului cu același
        // produs și aceeași ofertă se numără împreună, o singură dată.
        $peOferte = [];
        foreach ($summary['lines'] as $linie) {
            $cheieOferta = (string) ($linie['bbd_key'] ?? '');
            $idProdusOferta = (int) ($linie['id'] ?? 0);
            if ($cheieOferta === '' || $idProdusOferta <= 0) {
                continue;
            }
            $locOferta = $idProdusOferta . '|' . $cheieOferta;
            $peOferte[$locOferta] ??= ['id' => $idProdusOferta, 'cheie' => $cheieOferta,
                'nume' => trim((string) ($linie['name'] ?? 'Un produs')), 'cantitate' => 0];
            $peOferte[$locOferta]['cantitate'] += max(0, (int) ($linie['quantity'] ?? 0));
        }
        foreach ($peOferte as $oferta) {
            $produsOferta = $this->findProductById($oferta['id']);
            $intrareOferta = is_array($produsOferta) ? $this->resolveRequestedBbdSelection($produsOferta, $oferta['cheie']) : [];
            $ramaseOferta = $intrareOferta !== [] ? $this->resolveBbdEntryAvailableStock($intrareOferta) : null;
            if ($ramaseOferta !== null && $oferta['cantitate'] > $ramaseOferta) {
                Flash::set('error', ($oferta['nume'] !== '' ? $oferta['nume'] : 'Un produs') . ': ' . $this->mesajStocOferta($ramaseOferta));
                header('Location: /cos');
                return;
            }
        }

        // Produsele cu avertisment (ex. refrigerate) cer bifa de sub casetă,
        // verificată pe coșul de ACUM: între afișare și trimitere coșul se
        // putea schimba din alt tab. Fără ea, comanda nu se creează.
        $avertismente = AvertismentProduse::pentruCos($db, $summary['lines']);
        $eroareAvertisment = AvertismentProduse::verificaBifele($avertismente, $_POST);
        if ($eroareAvertisment !== null) {
            Flash::set('error', $eroareAvertisment);
            header('Location: /checkout');
            return;
        }
        // Tabelul confirmărilor îl face migrarea magazin/0032 (Bioscem îl crea aici, din mers).

        // Pluginul cadouri_checkout: cadoul ales, verificat din nou pe server pe sumarul final (activ, perioada, pragul, stocul,
        // un singur cadou). Unul care nu mai trece întoarce clientul în coș, cu mesajul; fără alegere, nimic.
        $cadouComanda = \App\Support\CadouriCheckout::pentruComanda($db, $summary);
        if (!$cadouComanda['ok']) {
            Flash::set('error', (string) $cadouComanda['mesaj']);
            header('Location: /cos');
            return;
        }

        $orderNumber = $this->generateOrderNumber($db, $settings);
        // Cardul și OP-ul așteaptă banii înainte de procesare; doar rambursul
        // intră direct în lucru.
        $status = PaymentMethods::esteCard((string) $billing['payment_method'])
            || $billing['payment_method'] === 'bank_transfer'
            ? 'pending_payment'
            : 'pending';
        $now = new DateTimeImmutable('now');
        $customer = CustomerAuth::user($db);
        $customerUserId = is_array($customer) ? (int) ($customer['id'] ?? 0) : 0;
        $pointsApplied = max(0, (int) ($summary['points']['applied'] ?? 0));
        $pointsDiscount = round(max(0.0, (float) ($summary['points_discount'] ?? 0.0)), 2);
        if ($customerUserId <= 0) {
            $pointsApplied = 0;
            $pointsDiscount = 0.0;
        }

        $cuponFolosit = false;
        try {
            $db->beginTransaction();

            // Cuponul, verificat din nou sub blocare (prima instrucțiune a tranzacției, ca numărătoarea de mai jos să vadă
            // comenzile celorlalte tranzacții încheiate): două finalizări în paralel cu același cupon unic, sau cu ultima
            // folosire a unui cupon cu max_uses_total, nu mai păstrează amândouă reducerea; a doua e trimisă înapoi în coș.
            if (!$this->cuponulMaiPoateFiFolosit($db, $summary)) {
                $cuponFolosit = true;
                throw new RuntimeException('Cuponul a fost deja folosit.');
            }

            $stmt = $db->prepare(
                'INSERT INTO orders (
                    order_number, user_id, status, payment_method, payment_status, shipping_method, shipping_cost,
                    discount_total, loyalty_points_used, loyalty_points_discount, subtotal, total, coupon_code,
                    billing_first_name, billing_last_name, billing_phone, billing_email,
                    billing_address_line1, billing_address_line2, billing_city, billing_county, billing_postcode,
                    billing_is_company, billing_company_name, billing_company_tax_id, billing_company_registration_no,
                    shipping_same_as_billing, shipping_first_name, shipping_last_name, shipping_phone,
                    shipping_address_line1, shipping_address_line2, shipping_city, shipping_county, shipping_postcode,
                    fan_locker_id, fan_locker_name, fan_locker_address, fan_locker_city,
                    fan_locker_county, fan_locker_postcode,
                    notes, terms_accepted_at, created_at
                ) VALUES (
                    :order_number, :user_id, :status, :payment_method, :payment_status, :shipping_method, :shipping_cost,
                    :discount_total, :loyalty_points_used, :loyalty_points_discount, :subtotal, :total, :coupon_code,
                    :billing_first_name, :billing_last_name, :billing_phone, :billing_email,
                    :billing_address_line1, :billing_address_line2, :billing_city, :billing_county, :billing_postcode,
                    :billing_is_company, :billing_company_name, :billing_company_tax_id, :billing_company_registration_no,
                    :shipping_same_as_billing, :shipping_first_name, :shipping_last_name, :shipping_phone,
                    :shipping_address_line1, :shipping_address_line2, :shipping_city, :shipping_county, :shipping_postcode,
                    :fan_locker_id, :fan_locker_name, :fan_locker_address, :fan_locker_city,
                    :fan_locker_county, :fan_locker_postcode,
                    :notes, :terms_accepted_at, :created_at
                )'
            );

            $stmt->execute([
                'order_number' => $orderNumber,
                'user_id' => $customerUserId > 0 ? $customerUserId : null,
                'status' => $status,
                'payment_method' => $billing['payment_method'],
                'payment_status' => 'unpaid',
                'fan_locker_id' => $locker !== null ? $locker['id'] : null,
                'fan_locker_name' => $locker !== null ? $locker['name'] : null,
                'fan_locker_address' => $locker !== null ? $locker['address'] : null,
                'fan_locker_city' => $locker !== null ? $locker['locality'] : null,
                'fan_locker_county' => $locker !== null ? $locker['county'] : null,
                'fan_locker_postcode' => $locker !== null ? ($locker['postcode'] ?? null) : null,
                'shipping_method' => $ridicarePersonala
                    ? \App\Support\RidicarePersonala::SHIPPING_METHOD
                    : ($locker !== null ? 'fan_box' : 'fan_courier'),
                'shipping_cost' => $ridicarePersonala ? 0.0 : $summary['shipping'],
                'discount_total' => $summary['discount'],
                'loyalty_points_used' => $pointsApplied,
                'loyalty_points_discount' => $pointsDiscount,
                'subtotal' => $summary['subtotal'],
                'total' => $summary['total'],
                'coupon_code' => $summary['coupon']['code'] ?? null,
                'billing_first_name' => $billing['billing_first_name'],
                'billing_last_name' => $billing['billing_last_name'],
                'billing_phone' => $billing['billing_phone'],
                'billing_email' => $billing['billing_email'],
                'billing_address_line1' => $billing['billing_address_line1'],
                'billing_address_line2' => $billing['billing_address_line2'],
                'billing_city' => $billing['billing_city'],
                'billing_county' => $billing['billing_county'],
                'billing_postcode' => $billing['billing_postcode'],
                'billing_is_company' => (int) ($billing['billing_is_company'] ?? 0),
                'billing_company_name' => trim((string) ($billing['billing_company_name'] ?? '')) !== '' ? trim((string) ($billing['billing_company_name'] ?? '')) : null,
                'billing_company_tax_id' => trim((string) ($billing['billing_company_tax_id'] ?? '')) !== '' ? trim((string) ($billing['billing_company_tax_id'] ?? '')) : null,
                'billing_company_registration_no' => trim((string) ($billing['billing_company_registration_no'] ?? '')) !== '' ? trim((string) ($billing['billing_company_registration_no'] ?? '')) : null,
                'shipping_same_as_billing' => (int) ($billing['shipping_same_as_billing'] ?? 1),
                'shipping_first_name' => trim((string) ($billing['shipping_first_name'] ?? '')) !== '' ? trim((string) ($billing['shipping_first_name'] ?? '')) : null,
                'shipping_last_name' => trim((string) ($billing['shipping_last_name'] ?? '')) !== '' ? trim((string) ($billing['shipping_last_name'] ?? '')) : null,
                'shipping_phone' => trim((string) ($billing['shipping_phone'] ?? '')) !== '' ? trim((string) ($billing['shipping_phone'] ?? '')) : null,
                'shipping_address_line1' => trim((string) ($billing['shipping_address_line1'] ?? '')) !== '' ? trim((string) ($billing['shipping_address_line1'] ?? '')) : null,
                'shipping_address_line2' => trim((string) ($billing['shipping_address_line2'] ?? '')) !== '' ? trim((string) ($billing['shipping_address_line2'] ?? '')) : null,
                'shipping_city' => trim((string) ($billing['shipping_city'] ?? '')) !== '' ? trim((string) ($billing['shipping_city'] ?? '')) : null,
                'shipping_county' => trim((string) ($billing['shipping_county'] ?? '')) !== '' ? trim((string) ($billing['shipping_county'] ?? '')) : null,
                'shipping_postcode' => trim((string) ($billing['shipping_postcode'] ?? '')) !== '' ? trim((string) ($billing['shipping_postcode'] ?? '')) : null,
                'notes' => $billing['notes'],
                'terms_accepted_at' => $billing['terms_accepted_at'] ?? null,
                'created_at' => $now->format('Y-m-d H:i:s'),
            ]);

            $orderId = (int) $db->lastInsertId();

            // Ridicarea personală de la sediu se îngheață pe comandă, cu adresa din acest moment (livrare_fan/0052, ca la
            // FANbox). Separat de INSERT, în aceeași tranzacție: o comandă obișnuită se scrie exact ca înainte.
            if ($ridicarePersonala) {
                $db->prepare('UPDATE orders SET pickup_in_person = 1, pickup_address = :adresa WHERE id = :id')
                    ->execute(['adresa' => \App\Support\RidicarePersonala::adresa($settings), 'id' => $orderId]);
            }
            // Pluginul campanii: oferta campaniei se îngheață pe comandă (campanii/0058; reducerea e deja în prețurile liniilor
            // și în subtotal). Separat de INSERT, în aceeași tranzacție: o comandă fără ofertă se scrie exact ca înainte.
            $ofertaComanda = is_array($summary['campanie_oferta'] ?? null) && (float) $summary['campanie_oferta']['reducere'] > 0
                ? $summary['campanie_oferta'] : null;
            if ($ofertaComanda !== null) {
                $db->prepare('UPDATE orders SET campanie_id = :c, campanie_oferta = :o, campanie_reducere = :r WHERE id = :id')
                    ->execute(['c' => (int) $ofertaComanda['id'], 'o' => mb_substr((string) $ofertaComanda['text'], 0, 200),
                        'r' => round((float) $ofertaComanda['reducere'], 2), 'id' => $orderId]);
            }

            // Numele scris la checkout repară contul rămas „Client Nou": data
            // viitoare clientul se vede cu numele lui, nu cu marcajul generic.
            $this->completeazaNumeleContului(
                $db,
                (string) $billing['billing_first_name'],
                (string) $billing['billing_last_name']
            );

            // Cupon unic (single-use): marchează-l ca folosit → trece în tabul „Cupoane folosite"
            $appliedCouponCode = strtoupper(trim((string) ($summary['coupon']['code'] ?? '')));
            if ($appliedCouponCode !== '') {
                $marcat = null;
                try {
                    $markUsed = $db->prepare(
                        'UPDATE coupons SET used_at = :now
                         WHERE code = :code AND is_unique = 1 AND used_at IS NULL
                         LIMIT 1'
                    );
                    $markUsed->execute(['now' => $now->format('Y-m-d H:i:s'), 'code' => $appliedCouponCode]);
                    $marcat = $markUsed->rowCount();
                } catch (\Throwable) {
                }
                // Un cupon unic se marchează exact o dată: altfel l-a folosit între timp altă comandă.
                if ($marcat !== 1 && ($summary['coupon']['is_unique'] ?? 0) == 1) {
                    $cuponFolosit = true;
                    throw new RuntimeException('Cuponul a fost deja folosit.');
                }
            }

            // Newsletter revenue attribution
            try {
                $nlCid = (int) ($_COOKIE['nl_cid'] ?? 0);
                if ($nlCid > 0 && $orderId > 0) {
                    $db->prepare('UPDATE orders SET nl_campaign_id=? WHERE id=?')->execute([$nlCid, $orderId]);
                }
            } catch (\Throwable) {
            }

            // Google Ads attribution
            try {
                $adClickId = substr(preg_replace('/[^A-Za-z0-9_\-\.]/', '', trim((string) ($_COOKIE['bv_gclid'] ?? ''))) ?? '', 0, 255);
                if ($adClickId !== '' && $orderId > 0) {
                    $db->prepare('UPDATE orders SET ad_source=?, ad_click_id=? WHERE id=?')
                        ->execute(['google_ads', $adClickId, $orderId]);
                }
            } catch (\Throwable) {
            }
            // WP-40 (B9): de unde a venit clientul (Google, reclamă, email, alt site, direct), pentru raportul din admin.
            \App\Support\SursaComenzii::salveaza($db, (int) $orderId, $this->cachedSettings($db));
            // Pluginul statistici: comanda legată de vizita din aceeași zi (hash-ul zilnic, fără cookie).
            \App\Support\Statistici::laComanda($db, (int) $orderId);

            $itemStmt = $db->prepare(
                'INSERT INTO order_items (order_id, product_id, product_name, bbd_key, quantity, unit_price, line_total)
                 VALUES (:order_id, :product_id, :product_name, :bbd_key, :quantity, :unit_price, :line_total)'
            );

            foreach ($summary['lines'] as $line) {
                $productName = (string) ($line['name'] ?? 'Produs');
                $bbdLabel = trim((string) ($line['bbd_label'] ?? ''));
                if ($bbdLabel !== '') {
                    $productName .= ' [Ofertă: ' . $bbdLabel . ']';
                }
                $itemStmt->execute([
                    'order_id' => $orderId,
                    'product_id' => $line['id'],
                    'product_name' => $productName,
                    'bbd_key' => trim((string) ($line['bbd_key'] ?? '')) !== '' ? trim((string) ($line['bbd_key'] ?? '')) : null,
                    'quantity' => $line['quantity'],
                    // O linie redusă de oferta campaniei are ca preț media bucăților (de exemplu 1+1 −50% pe 3 bucăți): pe
                    // comandă, la cent; totalul liniei rămâne exact, iar ERP-ul îl ia din el (ErpSync::buildLines).
                    'unit_price' => !empty($line['campanie_reducere']) ? round((float) $line['price'], 2) : $line['price'],
                    'line_total' => $line['line_total'],
                ]);
                if (!empty($line['campanie_reducere'])) {
                    $db->prepare('UPDATE order_items SET campanie_reducere = :r, campanie_pret_initial = :p WHERE id = :id')
                        ->execute(['r' => round((float) $line['campanie_reducere'], 2), 'p' => round((float) $line['campanie_pret_initial'], 2),
                            'id' => (int) $db->lastInsertId()]);
                }
            }
            // Pluginul cadouri_checkout: liniile cadoului (preț 0, „(Cadou)”), după cele cumpărate; totalurile de mai sus rămân.
            if (is_array($cadouComanda['cadou'])) {
                \App\Support\CadouriCheckout::scrieComanda($db, $orderId, $cadouComanda['cadou']);
            }
            // Ce a confirmat clientul rămâne pe comandă, chiar dacă textul
            // produsului se schimbă mai târziu.
            AvertismentProduse::salveazaConfirmari($db, $orderId, $avertismente, $now);
            // Pluginul pachete_produse: conținutul pachetelor cu „Stoc din produsele componente”, fixat pe linia lor (pentru ERP).
            \App\Support\PacheteProduse::ingheataPeComanda($db, (int) $orderId);
            if ($customerUserId > 0 && $pointsApplied > 0) {
                $consumed = LoyaltyService::consumePointsForOrder(
                    $db,
                    $customerUserId,
                    $orderId,
                    $pointsApplied,
                    $pointsDiscount
                );
                if (!$consumed) {
                    throw new RuntimeException('Nu am putut aplica punctele folosite pentru această comandă.');
                }
            }

            $db->commit();
        } catch (Throwable) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($cuponFolosit) {
                Cart::clearCoupon();
                Flash::set('error', 'Cuponul a fost deja folosit.');
                header('Location: /cos');
                return;
            }
            Flash::set('error', 'A apărut o eroare la salvarea comenzii. Reîncearcă.');
            header('Location: /checkout');
            return;
        }

        // Pagina de confirmare arată emailul întreg doar browserului care a plasat comanda.
        $this->tineMinteComandaPlasata($orderNumber);
        // 26 nov 2026: „Comandă plasată” pentru automatizări, după tranzacție (fără agățări, nimic).
        \App\Support\Hooks::ruleaza('comanda.plasata', $db, $orderId);

        // Comanda cu produse de precomandă se marchează acum, nu mai jos:
        // plata cu cardul pleacă la procesator și nu mai trece pe acolo, iar
        // confirmarea încasării ar fi împins-o în ERP nemarcată.
        \App\Support\Precomanda::marcheazaComanda($db, $orderId);

        if ($billing['payment_method'] === 'euplatesc') {
            try {
                $fields = $this->createEuPlatescRequest($db, $orderId, $orderNumber, $summary, $billing);
                // Coșul se golește abia la confirmarea plății (pe silent URL),
                // ca un client care renunță să-și găsească produsele la loc.
                unset($_SESSION['checkout_form']);
                View::render('site/euplatesc-redirect', [
                    'title' => 'Se deschide plata securizată',
                    'gatewayUrl' => EuPlatescGateway::GATEWAY_URL,
                    'fields' => $fields,
                    'orderNumber' => $orderNumber,
                ], 'layout-blank');
                return;
            } catch (RuntimeException $exception) {
                $this->markOrderPaymentFailed($db, $orderId, $exception->getMessage());
                Flash::set('error', 'Nu am putut inițializa plata cu cardul. ' . $exception->getMessage());
                header('Location: /checkout');
                return;
            }
        }

        if ($billing['payment_method'] === 'stripe') {
            try {
                $session = $this->createStripeCheckoutSession($db, $orderId, $orderNumber, $summary, $billing);
                header('Location: ' . (string) $session['url']);
                return;
            } catch (RuntimeException $exception) {
                $this->markOrderPaymentFailed($db, $orderId, $exception->getMessage());
                Flash::set('error', 'Nu am putut inițializa plata cu cardul. ' . $exception->getMessage());
                header('Location: /checkout');
                return;
            }
        }

        if ($billing['payment_method'] === PaymentMethods::BT_IPAY) {
            // Banca doar blochează suma acum (autorizare); încasarea vine la
            // aprobarea comenzii în ERP. Coșul rămâne plin până la întoarcere,
            // ca un client care renunță să-și găsească produsele la loc.
            $start = BtIpayPayments::pornestePlata(
                $db,
                $orderId,
                $this->appUrl() . '/checkout/bt/retur',
                (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
            );
            if ($start['ok']) {
                // Adresa de întoarcere e publică: răspunde (și întreabă banca)
                // doar pentru browserul care a pornit plata.
                BtIpayPayments::memoreazaInSesiune($start['numar']);
                unset($_SESSION['checkout_form']);
                header('Location: ' . $start['url']);
                return;
            }
            $this->markOrderPaymentFailed($db, $orderId, 'Banca Transilvania: ' . $start['eroare']);
            Flash::set('error', 'Nu am putut porni plata cu cardul. Încearcă din nou sau alege altă metodă de plată.');
            header('Location: /checkout');
            return;
        }

        EmailAutomation::sendOrderTemplateById($db, $settings, $orderId, 'new_order');
        // Comanda pleacă spre ERP; dacă ERP-ul nu răspunde, rămâne marcată
        // pentru reîncercare și clientul nu vede nicio eroare. Precomenzile se
        // opresc singure în `ErpSync`, până la butonul din „Precomenzi".
        \App\Support\ErpSync::push($db, $orderId);
        EmailAutomation::markCartConverted($db, Sesiune::cheieCosAbandonat());
        Cart::clear();
        unset($_SESSION['checkout_form']);

        header('Location: /checkout/succes/' . urlencode($orderNumber));
    }

    public function checkoutSuccess(array $params): void
    {
        $orderNumber = (string) ($params['orderNumber'] ?? '');
        $db = $this->db();
        $stripeReturn = isset($_GET['stripe']) && (string) $_GET['stripe'] === '1';
        // EuPlătesc trimite clientul înapoi prin POST, cu rezultatul semnat.
        // Confirmarea „oficială" vine pe silent URL; aici doar ne asigurăm că
        // pagina arată starea corectă chiar dacă notificarea a întârziat.
        $euplatescReturn = isset($_GET['euplatesc']) && (string) $_GET['euplatesc'] === '1';
        // Întoarcerea de la Banca Transilvania trece întâi prin /checkout/bt/retur,
        // care verifică plata la bancă; aici ajunge doar ca să golească coșul.
        $btReturn = isset($_GET['bt']) && (string) $_GET['bt'] === '1';
        // Fără magazin pe site, adresa răspunde (prin POST) doar întoarcerii semnate
        // de EuPlătesc, ca plata unui client să se confirme; oricui altcuiva, 404.
        if (!\App\Support\Plugins::vizibil('magazin') && !($db instanceof PDO && $euplatescReturn && $_POST !== []
            && EuPlatescGateway::verifyResponse($_POST, (string) (Settings::all($db)['euplatesc_secret_key'] ?? '')))) {
            $this->paginaNegasita();
            return;
        }
        if ($db instanceof PDO && $euplatescReturn && $_POST !== []) {
            try {
                $this->applyEuPlatescResult($db, $_POST);
            } catch (Throwable) {
                // Silent URL-ul rămâne sursa de adevăr; pagina se afișează oricum.
            }
        }
        if ($db instanceof PDO && $stripeReturn) {
            try {
                $this->syncStripeSessionFromReturn($db, $orderNumber, (string) ($_GET['session_id'] ?? ''));
            } catch (Throwable) {
                // Keep checkout success page accessible even if Stripe sync fails.
            }
        }
        // Coșul se marchează convertit la ORICE întoarcere de pe pagina de
        // plată, nu doar la Stripe. Altfel, clienții care plătesc prin
        // EuPlătesc — procesatorul implicit — rămâneau cu coșul „abandonat" și
        // primeau ulterior emailul „ați uitat produse în coș", deși plătiseră.
        if ($db instanceof PDO && ($stripeReturn || $euplatescReturn || $btReturn)) {
            EmailAutomation::markCartConverted($db, Sesiune::cheieCosAbandonat());
        }

        $paymentStatus = null;
        $orderStatus = null;
        $orderTotal = null;
        $orderEmail = '';
        $orderCurrency = strtoupper(trim((string) (($db instanceof PDO ? $this->cachedSettings($db) : [])['stripe_currency'] ?? 'ron')));
        if ($orderCurrency === '') {
            $orderCurrency = 'RON';
        }
        if ($db instanceof PDO && $orderNumber !== '') {
            $stmt = $db->prepare('SELECT id, payment_status, status, total, billing_email FROM orders WHERE order_number = :order_number AND deleted_at IS NULL LIMIT 1');
            $stmt->execute(['order_number' => $orderNumber]);
            $order = $stmt->fetch() ?: null;
            if (is_array($order)) {
                $paymentStatus = (string) ($order['payment_status'] ?? '');
                $orderStatus = (string) ($order['status'] ?? '');
                $orderTotal = round((float) ($order['total'] ?? 0), 2);
                $orderEmail = (string) ($order['billing_email'] ?? '');
                // Flag a one-time Google Ads conversion for the site layout to fire and clear.
                $_SESSION['google_ads_conversion'] = [
                    'order' => $orderNumber,
                    'value' => $orderTotal,
                ];

                // Build a GA4 ecommerce "purchase" event (captured by GTM) — fired once.
                $items = [];
                try {
                    $itemsStmt = $db->prepare(
                        'SELECT oi.id, oi.product_name, oi.quantity, oi.unit_price, p.sku
                         FROM order_items oi
                         LEFT JOIN products p ON p.id = oi.product_id
                         WHERE oi.order_id = :order_id'
                    );
                    $itemsStmt->execute(['order_id' => (int) $order['id']]);
                    // Pluginul cadouri_checkout: liniile cadoului (preț 0) nu sunt vânzări, deci nu intră în evenimentul GA4.
                    $liniiCadou = \App\Support\CadouriCheckout::liniiComanda($db, (int) $order['id']);
                    foreach (($itemsStmt->fetchAll() ?: []) as $row) {
                        if (isset($liniiCadou[(int) ($row['id'] ?? 0)])) {
                            continue;
                        }
                        $items[] = [
                            'item_id' => (string) ($row['sku'] ?? '') !== '' ? (string) $row['sku'] : (string) ($row['product_name'] ?? ''),
                            'item_name' => (string) ($row['product_name'] ?? ''),
                            'price' => round((float) ($row['unit_price'] ?? 0), 2),
                            'quantity' => max(1, (int) ($row['quantity'] ?? 1)),
                        ];
                    }
                } catch (Throwable) {
                    $items = [];
                }

                $_SESSION['ga4_purchase'] = [
                    'transaction_id' => $orderNumber,
                    'value' => $orderTotal,
                    'currency' => $orderCurrency,
                    'items' => $items,
                ];
            }
        }

        if ($stripeReturn || $euplatescReturn || $btReturn) {
            Cart::clear();
            unset($_SESSION['checkout_form']);
        }

        // Numărul comenzii stă în adresă (și numerele sunt consecutive): emailul
        // clientului îl vede întreg doar cine a plasat comanda; oricui altcuiva, mascat.
        if ($orderEmail !== '' && !$this->confirmareaEsteAClientului($db, $orderNumber, $euplatescReturn)) {
            $orderEmail = self::emailMascat($orderEmail);
        }

        // Precomanda se spune si aici: pagina de confirmare e ultimul loc in care
        // clientul mai citeste ceva inainte sa astepte coletul.
        $estePrecomanda = false;
        if ($db instanceof PDO && $orderNumber !== '') {
            try {
                $stmtPre = $db->prepare(
                    'SELECT preorder_status FROM orders WHERE order_number = :nr AND deleted_at IS NULL LIMIT 1'
                );
                $stmtPre->execute(['nr' => $orderNumber]);
                $estePrecomanda = trim((string) ($stmtPre->fetchColumn() ?: '')) !== '';
            } catch (Throwable) {
                $estePrecomanda = false;
            }
        }

        // Ridicarea de la sediu (portul 807058e): clientul trebuie să afle aici unde și când vine după comandă,
        // nu doar din email. Gol pentru orice altă comandă (pagina rămâne exact cea de dinainte).
        $notaRidicare = '';
        if ($db instanceof PDO && $orderNumber !== '') {
            try {
                $stmtRid = $db->prepare(
                    'SELECT pickup_in_person, pickup_address FROM orders WHERE order_number = :nr AND deleted_at IS NULL LIMIT 1'
                );
                $stmtRid->execute(['nr' => $orderNumber]);
                $rowRid = $stmtRid->fetch() ?: null;
                if (is_array($rowRid) && \App\Support\RidicarePersonala::esteComanda($rowRid)) {
                    $setariRid = $this->cachedSettings($db);
                    $notaRidicare = \App\Support\RidicarePersonala::htmlCaseta(
                        \App\Support\RidicarePersonala::adresaComenzii($rowRid, $setariRid),
                        \App\Support\RidicarePersonala::program($setariRid),
                        \App\Support\RidicarePersonala::ETICHETA,
                        \App\Support\RidicarePersonala::TEXT_CONFIRMARE
                    );
                }
            } catch (Throwable) {
                $notaRidicare = '';
            }
        }

        // Pluginul descarcari: fișierele comenzii plătite, doar pentru cine a plasat-o (ca emailul întreg); lipite de nota ridicării,
        // deci stau unde stă ea. Fără fișiere de descărcat, nimic (pagina rămâne cea de dinainte).
        if ($db instanceof PDO && $orderNumber !== '' && \App\Support\Descarcari\Descarcari::disponibil($db)
            && $this->confirmareaEsteAClientului($db, $orderNumber, false)) {
            try {
                $stmtDesc = $db->prepare('SELECT id, status, payment_status FROM orders WHERE order_number = :nr AND deleted_at IS NULL LIMIT 1');
                $stmtDesc->execute(['nr' => $orderNumber]);
                $rowDesc = $stmtDesc->fetch() ?: null;
                if (is_array($rowDesc)) {
                    $blocDesc = \App\Support\Descarcari\Permisiuni::htmlEmail(\App\Support\Descarcari\Permisiuni::pentruClient($db, $rowDesc));
                    $notaRidicare .= $blocDesc !== '' ? '<div style="text-align:left;margin-top:18px;" data-descarcari-comanda>' . $blocDesc . '</div>' : '';
                }
            } catch (Throwable) {
            }
        }

        if ($db instanceof PDO) {
            $successPage = $this->findPublishedPageBySlug('checkout/succes');
            if (is_array($successPage)) {
                $settings = $this->cachedSettings($db);
                $pageHtmlContent = (string) ($successPage['html_content'] ?? '');
                $checkoutSuccessOrderInfoHtml = '';
                if (str_contains($pageHtmlContent, self::CHECKOUT_SUCCESS_ORDER_INFO_TOKEN)) {
                    $checkoutSuccessOrderInfoHtml = $this->renderCheckoutSuccessOrderInfoSection(
                        $orderNumber,
                        $orderTotal,
                        $orderCurrency,
                        $orderEmail,
                        $estePrecomanda
                    ) . $notaRidicare;
                }

                View::render('site/custom-page', array_merge([
                    'title' => (string) ($successPage['title'] ?? 'Comandă plasată'),
                    'page' => $successPage,
                    'mannequinSectionHtml' => $this->renderMannequinSection($db, $settings),
                    'checkoutSuccessOrderInfoHtml' => $checkoutSuccessOrderInfoHtml,
                ], $this->customPageSeoMeta($db, $successPage)));
                return;
            }
        }

        // Comanda plătită prin OP: clientul are nevoie de datele de plată acum,
        // pe ecran — emailul poate ajunge în spam, iar banii nu pleacă singuri.
        $opInstructiuni = '';
        if ($db instanceof PDO && $orderNumber !== '') {
            $stmtOp = $db->prepare('SELECT payment_method FROM orders WHERE order_number = :nr AND deleted_at IS NULL LIMIT 1');
            $stmtOp->execute(['nr' => $orderNumber]);
            $metodaOp = strtolower((string) ($stmtOp->fetchColumn() ?: ''));
            if ($metodaOp === 'bank_transfer') {
                $opInstructiuni = trim((string) ($this->cachedSettings($db)['bank_transfer_instructiuni'] ?? ''));
            }
        }

        View::render('site/checkout-success', [
            'title' => 'Comandă plasată',
            'opInstructiuni' => $opInstructiuni,
            'orderNumber' => $orderNumber,
            'notaPrecomanda' => $estePrecomanda ? self::notaPrecomandaHtml() : '',
            'notaRidicare' => $notaRidicare,
            'ridicareConfigurata' => \App\Support\RidicarePersonala::configurata($this->cachedSettings($db)),
            'paymentStatus' => $paymentStatus,
            'orderStatus' => $orderStatus,
            'orderTotal' => $orderTotal,
            'orderCurrency' => $orderCurrency,
            'orderEmail' => $orderEmail,
            'stripeReturn' => $stripeReturn,
            'euplatescReturn' => $euplatescReturn,
            'btReturn' => $btReturn,
        ]);
    }

    /** Sesiunea ține minte comenzile plasate din acest browser (ultimele câteva). */
    private const SESIUNE_COMENZI_PLASATE = 'comenzi_plasate';

    private function tineMinteComandaPlasata(string $orderNumber): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE || $orderNumber === '') {
            return;
        }
        $lista = is_array($_SESSION[self::SESIUNE_COMENZI_PLASATE] ?? null) ? $_SESSION[self::SESIUNE_COMENZI_PLASATE] : [];
        $lista[$orderNumber] = time();
        arsort($lista);
        $_SESSION[self::SESIUNE_COMENZI_PLASATE] = array_slice($lista, 0, 10, true);
    }

    /**
     * Pagina de confirmare e văzută de cine a plasat comanda? Da, dacă sesiunea
     * a plasat-o. Întoarcerea de la EuPlătesc vine prin POST de pe alt site, deci
     * fără cookie-ul de sesiune (SameSite=Lax): acolo dovada e chiar răspunsul
     * semnat al procesatorului pentru comanda asta.
     */
    private function confirmareaEsteAClientului(?PDO $db, string $orderNumber, bool $euplatescReturn): bool
    {
        $lista = $_SESSION[self::SESIUNE_COMENZI_PLASATE] ?? null;
        if ($orderNumber !== '' && is_array($lista) && isset($lista[$orderNumber])) {
            return true;
        }
        if ($euplatescReturn && $db instanceof PDO && $orderNumber !== ''
            && trim((string) ($_POST['invoice_id'] ?? '')) === $orderNumber
            && EuPlatescGateway::verifyResponse($_POST, (string) ($this->cachedSettings($db)['euplatesc_secret_key'] ?? ''))) {
            $this->tineMinteComandaPlasata($orderNumber);
            return true;
        }
        return false;
    }

    /** „client.test@example.com" → „c***@example.com" (domeniul rămâne, ca greșelile de tastare să se vadă). */
    private static function emailMascat(string $email): string
    {
        $email = trim($email);
        $at = strrpos($email, '@');
        if ($at === false || $at === 0) {
            return '***';
        }
        return mb_substr($email, 0, 1) . '***' . substr($email, $at);
    }

    /**
     * Întoarcerea clientului de pe pagina de plată BT (returnUrl). Banca adaugă
     * `orderId`; noi ne luăm după referința noastră și citim starea DIRECT de
     * la bancă — parametrii din adresă nu dovedesc nimic.
     *
     * Adresa e publică, deci răspunde doar browserului care a pornit plata
     * (numărul plății e ținut în sesiunea lui la plecarea spre bancă). Oricui
     * altcuiva i se arată o pagină generică, fără niciun apel la bancă și fără
     * nimic despre plată. Pentru proprietar, banca e întrebată cel mult o dată
     * la 30 de secunde, cât plata se mai poate schimba, cu lacătul așteptat cel
     * mult 2 secunde; dacă banca nu răspunde (sau plata e ocupată), pagina spune
     * „verificăm plata" — nu „succes" —, coșul rămâne, iar confirmarea vine
     * prin callback sau cron.
     */
    public function btIpayReturn(): void
    {
        $db = $this->db();
        $ref = trim((string) ($_GET['ref'] ?? ''));
        if (!$db instanceof PDO || $ref === '' || !BtIpayPayments::sesiuneaDetine($ref)) {
            $this->randeazaVerificarePlataBt('', '');
            return;
        }
        BtIpayPayments::ensureSchema($db);

        $tx = BtIpayPayments::dupaNumar($db, $ref);
        if ($tx === null || (int) ($tx['order_id'] ?? 0) <= 0
            || !in_array((string) $tx['kind'], [BtIpayPayments::TIP_COMANDA, BtIpayPayments::TIP_LINK], true)) {
            $this->randeazaVerificarePlataBt('', '');
            return;
        }
        // Banca adaugă id-ul ei de plată; altul decât al nostru = nu e întoarcerea acestei plăți.
        $idBanca = trim((string) ($_GET['orderId'] ?? ''));
        $idSalvat = trim((string) ($tx['bt_order_id'] ?? ''));
        if ($idBanca !== '' && $idSalvat !== '' && !hash_equals($idSalvat, $idBanca)) {
            $this->randeazaVerificarePlataBt('', '');
            return;
        }

        $verificare = BtIpayPayments::verificaDinRetur($db, (int) $tx['id']);
        $tx = BtIpayPayments::tx($db, (int) $tx['id']) ?? $tx;
        $stare = (string) $tx['state'];
        $neclar = !empty($verificare['ocupat']) || !$verificare['ok']
            || (!empty($verificare['amanat']) && in_array($stare, [BtIpayPayments::STARE_INREGISTRATA, BtIpayPayments::STARE_3DS], true))
            || $stare === BtIpayPayments::STARE_3DS;

        // O diferență, sau plata comenzii pornită dintr-un link de plată întreagă: înapoi pe pagina linkului.
        if ((string) $tx['kind'] === BtIpayPayments::TIP_LINK || (int) ($tx['link_id'] ?? 0) > 0) {
            $this->btIpayReturLink($db, $tx, $ref, $neclar);
            return;
        }

        $stmt = $db->prepare('SELECT order_number, status, payment_status, deleted_at FROM orders WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => (int) $tx['order_id']]);
        $comanda = $stmt->fetch();
        $numar = is_array($comanda) ? (string) $comanda['order_number'] : '';
        $anulata = !is_array($comanda) || $comanda['deleted_at'] !== null
            || in_array((string) $comanda['status'], ['cancelled', 'refunded', 'returned'], true);
        $platita = is_array($comanda) && strtolower((string) $comanda['payment_status']) === 'paid';

        if ($anulata) {
            // Comanda a fost anulată înainte ca plata să se confirme: nu o
            // reînviem. O sumă abia blocată se eliberează imediat (sau din cron).
            Flash::set('error', 'Comanda ' . $numar . ' fusese anulată înainte să se confirme plata, așa că nu a fost reactivată.'
                . (in_array($stare, [BtIpayPayments::STARE_AUTORIZATA, BtIpayPayments::STARE_ANULATA], true)
                    ? ' Suma blocată pe card se eliberează automat; nu ți se ia niciun ban.'
                    : '')
                . ' Dacă vrei produsele, te rugăm să plasezi o comandă nouă.');
            header('Location: /checkout');
            return;
        }
        if ($platita) {
            header('Location: /checkout/succes/' . rawurlencode($numar) . '?bt=1');
            return;
        }
        if ($neclar || in_array($stare, [BtIpayPayments::STARE_AUTORIZATA, BtIpayPayments::STARE_INCASATA], true)) {
            // Banca nu a răspuns, plata e ocupată sau încă în 3-D Secure: nu
            // spunem nici „succes", nici „eșec". Fără conversii, coșul rămâne.
            $this->randeazaVerificarePlataBt($numar, '/checkout/bt/retur?ref=' . rawurlencode($ref));
            return;
        }
        if ($stare === BtIpayPayments::STARE_REFUZATA) {
            // Motivul exact al băncii doar pentru browserul care a plătit.
            Flash::set('error', 'Plata cu cardul nu a fost aprobată: '
                . BtIpayGateway::mesajRefuz((int) ($tx['action_code'] ?? 0))
                . ' Poți reîncerca sau alege altă metodă de plată.');
        } elseif ($stare === BtIpayPayments::STARE_EROARE) {
            Flash::set('error', 'Plata cu cardul nu a putut fi pornită. Poți reîncerca sau alege altă metodă de plată.');
        } else {
            Flash::set('error', 'Plata cu cardul nu a fost finalizată. Poți reîncerca sau alege altă metodă de plată.');
        }
        header('Location: /checkout');
    }

    /** Întoarcerea de la plata unei diferențe (link) prin BT: înapoi pe pagina linkului. */
    private function btIpayReturLink(PDO $db, array $tx, string $ref, bool $neclar): void
    {
        $link = \App\Support\PaymentLink::dupaId($db, (int) ($tx['link_id'] ?? 0));
        if ($link === null) {
            $this->randeazaVerificarePlataBt('', '');
            return;
        }
        $pagina = '/plata/' . rawurlencode((string) $link['token']);
        $stare = (string) $tx['state'];
        if ((string) $link['status'] === \App\Support\PaymentLink::STATUS_PLATIT) {
            header('Location: ' . $pagina . '?platit=1');
            return;
        }
        if ($neclar || in_array($stare, [BtIpayPayments::STARE_AUTORIZATA, BtIpayPayments::STARE_INCASATA], true)) {
            // Autorizată, dar încasarea (imediată) încă nu s-a confirmat.
            header('Location: ' . $pagina . '?verificare=' . rawurlencode($ref));
            return;
        }
        if ($stare === BtIpayPayments::STARE_REFUZATA) {
            Flash::set('error', 'Plata cu cardul nu a fost aprobată: ' . BtIpayGateway::mesajRefuz((int) ($tx['action_code'] ?? 0)));
        }
        header('Location: ' . $pagina . '?esuat=1');
    }

    /**
     * Pagina neutră „verificăm plata": fără conversii și fără să golească
     * coșul. Fără număr de comandă e varianta generică, pentru cine ajunge pe
     * adresa de întoarcere fără sesiunea care a pornit plata.
     */
    private function randeazaVerificarePlataBt(string $numar, string $urlReverificare): void
    {
        // Varianta generică (fără plata acestei sesiuni) e o pagină a pluginului BT:
        // fără BT pe site, cine ajunge aici fără o plată de-a lui primește 404.
        if ($numar === '' && $urlReverificare === '' && !\App\Support\Plugins::vizibil('plata_bt')) {
            $this->paginaNegasita();
            return;
        }
        View::render('site/checkout-bt-verificare', [
            'title' => 'Verificăm plata',
            'numar' => $numar,
            'urlReverificare' => $urlReverificare,
        ]);
    }

    /**
     * Notificarea server-la-server de la BT: corpul cererii e un JWT semnat
     * HS256 cu cheia primită de la bancă. Din el folosim doar numărul comenzii;
     * starea o citim apoi de la bancă, ca la retur. Răspuns: 200
     * {"success":true} (ca modulul BT), altfel cod de eroare.
     */
    public function btIpayCallback(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        $db = $this->db();
        if (!$db instanceof PDO) {
            http_response_code(500);
            echo json_encode(['success' => false]);
            return;
        }
        BtIpayPayments::ensureSchema($db);

        $corp = (string) file_get_contents('php://input', false, null, 0, 16384);
        $continut = BtIpayGateway::verificaJwt($corp, BtIpayGateway::cheiCallback());
        if ($continut === null) {
            // Adresa e publică: jurnalizăm cel mult un refuz pe minut, ca o
            // avalanșă de cereri false să nu umple tabela. Pentru diagnostic
            // (cheie greșită în .env) ajunge.
            if ($this->btJurnalPermis($db, 'http_code = 401')) {
                BtIpayGateway::jurnal($db, BtIpayGateway::mod(), 'callback', ['lungime' => strlen($corp)], 401, null, '', 0,
                    BtIpayGateway::cheiCallback() === []
                        ? 'Callback respins: cheia de callback lipsește din .env.'
                        : 'Callback respins: semnătura sau valabilitatea JWT nu se verifică.',
                    ['sursa' => 'callback']);
            }
            http_response_code(401);
            echo json_encode(['success' => false]);
            return;
        }

        $numar = BtIpayGateway::numarDinCallback($continut);
        $tx = $numar !== '' ? BtIpayPayments::dupaNumar($db, $numar) : null;
        if ($tx === null) {
            // Nu e o plată de-a noastră: răspundem 200 ca banca să nu insiste la
            // nesfârșit. Tot un rând pe minut, cel mult.
            if ($this->btJurnalPermis($db, 'tx_id IS NULL AND http_code = 200')) {
                BtIpayGateway::jurnal($db, BtIpayGateway::mod(), 'callback', ['orderNumber' => $numar], 200, null, '', 0,
                    'Callback pentru o plată necunoscută; ignorat.', ['sursa' => 'callback']);
            }
            echo json_encode(['success' => true]);
            return;
        }

        $rezultat = BtIpayPayments::verificaDinCallback($db, (int) $tx['id']);
        if (!empty($rezultat['verificat']) || !$rezultat['ok']) {
            BtIpayGateway::jurnal($db, (string) $tx['mode'], 'callback', ['orderNumber' => $numar], $rezultat['ok'] ? 200 : 500, null, '', 0,
                'Callback verificat; ' . $rezultat['mesaj'], ['tx_id' => (int) $tx['id'], 'order_id' => (int) ($tx['order_id'] ?? 0), 'sursa' => 'callback']);
        }
        if (!$rezultat['ok']) {
            // Inclusiv „plata e ocupată acum": banca poate reîncerca.
            http_response_code(500);
            echo json_encode(['success' => false]);
            return;
        }
        echo json_encode(['success' => true]);
    }

    /** Cel mult un rând pe minut în jurnalul BT pentru cererile publice de felul dat. */
    private function btJurnalPermis(PDO $db, string $conditie): bool
    {
        try {
            $ultim = $db->query(
                "SELECT created_at FROM bt_ipay_log WHERE action = 'callback' AND " . $conditie . ' ORDER BY id DESC LIMIT 1'
            )->fetchColumn();
        } catch (\Throwable) {
            return true;
        }
        return $ultim === false || (strtotime((string) $ultim) ?: 0) < time() - 60;
    }

    public function stripeWebhook(): void
    {
        $payload = file_get_contents('php://input');
        $payload = $payload === false ? '' : $payload;
        $signature = (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');

        $db = $this->db();
        if (!$db instanceof PDO) {
            http_response_code(500);
            echo 'db_unavailable';
            return;
        }
        $settings = Settings::all($db);
        $webhookSecret = trim((string) ($settings['stripe_webhook_secret'] ?? ''));
        if ($webhookSecret === '') {
            http_response_code(400);
            echo 'webhook_not_configured';
            return;
        }
        // După verificarea secretului (constatarea GR): o cerere spre un site fără Stripe configurat nu atinge schema.
        $this->ensureStripeSchema($db);

        if (!StripeGateway::verifyWebhookSignature($payload, $signature, $webhookSecret)) {
            http_response_code(400);
            echo 'invalid_signature';
            return;
        }

        $event = json_decode($payload, true);
        if (!is_array($event)) {
            http_response_code(400);
            echo 'invalid_payload';
            return;
        }

        // WP-25 (VT-X1): dispecerul (App\Support\StripeEvenimente): notarea evenimentului (un eveniment retrimis nu se
        // procesează de două ori), proprietarul (magazin, link_plata; donatii, membri în Etapa 4) și handler-ul lui.
        $this->inregistreazaHandlereStripe();
        $rezultat = \App\Support\StripeEvenimente::proceseaza($db, $event);
        http_response_code($rezultat['cod']);
        echo $rezultat['text'];
    }

    /**
     * WP-25 (VT-X1): handler-ele Stripe ale magazinului și ale linkurilor de plată sunt ramurile de dinainte ale
     * webhook-ului, neschimbate: sesiunea de checkout (plătită la „completed” cu payment_status = paid sau la
     * „async_payment_succeeded”; neplătită la „expired” și „async_payment_failed”) și PaymentIntent-ul. Plata unui link
     * (metadata.payment_link_token, proprietarul „link_plata”) trece prin aceleași metode, care o duc pe drumul ei (X5).
     */
    private function inregistreazaHandlereStripe(): void
    {
        $sesiune = fn (?bool $platita): callable => function (PDO $db, array $obiect) use ($platita): ?string {
            $this->applyStripeSessionResult($db, $obiect, $platita ?? ((string) ($obiect['payment_status'] ?? '') === 'paid'));
            return null;
        };
        $plata = fn (bool $platita): callable => function (PDO $db, array $obiect) use ($platita): ?string {
            $this->applyStripePaymentIntentResult($db, $obiect, $platita);
            return null;
        };
        foreach (['magazin', 'link_plata'] as $proprietar) {
            \App\Support\StripeEvenimente::handler($proprietar, 'checkout.session.completed', $sesiune(null));
            \App\Support\StripeEvenimente::handler($proprietar, 'checkout.session.async_payment_succeeded', $sesiune(true));
            \App\Support\StripeEvenimente::handler($proprietar, 'checkout.session.expired', $sesiune(false));
            \App\Support\StripeEvenimente::handler($proprietar, 'checkout.session.async_payment_failed', $sesiune(false));
            \App\Support\StripeEvenimente::handler($proprietar, 'payment_intent.succeeded', $plata(true));
            \App\Support\StripeEvenimente::handler($proprietar, 'payment_intent.payment_failed', $plata(false));
        }
        // Pista H a magazinului WooCommerce mutat: pe un site `magazin_wc` comenzile cu Stripe sunt ale lui (magazinul CMS-ului are
        // rutele închise acolo), iar evenimentele comenzilor importate poartă id-ul WooCommerce în metadata.order_id: handler-ele lui
        // țin locul celor de mai sus (MagazinWc\PlataStripe::handlere, docs/MAGAZIN-WC.md, „H. Plata Stripe”).
        if (\App\Support\MagazinWc\Mod::activ()) {
            foreach (\App\Support\MagazinWc\PlataStripe::handlere() as $tip => $fn) {
                \App\Support\StripeEvenimente::handler('magazin', $tip, $fn);
            }
        }
        // Etapa 4 (din vertij): donațiile și cotizațiile membrilor, cu handler-ele pluginurilor lor. Rulează în orice stare a
        // pluginului (banii primiți se notează mereu; abonamentele lunare se reînnoiesc și se notează în continuare).
        DonatiiController::handlereStripe();
        MembriController::handlereStripe();
    }

    public function cartHeartbeat(): void
    {
        // Ce trebuie din sesiune se citește înainte de a-i elibera lacătul: restul cererii (sumarul,
        // eventual stocul din ERP) nu mai are nevoie de el și nu ține în loc navigarea din același
        // browser (WP-12 C4, din Biovitality 6cc6fc5).
        $checkoutForm = is_array($_SESSION['checkout_form'] ?? null) ? $_SESSION['checkout_form'] : [];
        $this->elibereazaSesiunea();

        $db = $this->db();
        if (!$db instanceof PDO) {
            http_response_code(204);
            return;
        }

        $settings = Settings::all($db);
        $summary = CheckoutCalculator::buildSummary($db, $settings);
        if (($summary['lines'] ?? []) === []) {
            EmailAutomation::markCartConverted($db, Sesiune::cheieCosAbandonat());
            http_response_code(204);
            return;
        }

        $payload = $_POST;
        if ($payload === []) {
            $raw = file_get_contents('php://input');
            $decoded = $raw !== false ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }
        if (!is_array($payload)) {
            $payload = [];
        }

        $checkout = $checkoutForm;
        $email = trim((string) ($payload['email'] ?? $checkout['billing_email'] ?? ''));
        $customerName = trim((string) ($payload['customer_name'] ?? ((string) ($checkout['billing_first_name'] ?? '') . ' ' . (string) ($checkout['billing_last_name'] ?? ''))));

        // Clientul cu cont nu trebuie să ajungă până la finalizare ca să-i știm
        // adresa: o avem în fișa lui. Fără asta, cine punea produse în coș și
        // pleca nu primea niciodată emailul, fiindcă nu scrisese nimic nicăieri.
        if ($email === '' || $customerName === '') {
            $utilizator = CustomerAuth::user($db);
            if (is_array($utilizator)) {
                if ($email === '') {
                    $email = trim((string) ($utilizator['email'] ?? ''));
                }
                if ($customerName === '') {
                    $customerName = trim(
                        (string) ($utilizator['first_name'] ?? '') . ' ' . (string) ($utilizator['last_name'] ?? '')
                    );
                }
            }
        }

        $parts = [];
        foreach ((array) ($summary['lines'] ?? []) as $line) {
            $name = trim((string) ($line['name'] ?? 'Produs'));
            $qty = (int) ($line['quantity'] ?? 1);
            $lineTotal = number_format((float) ($line['line_total'] ?? 0), 2);
            $parts[] = $name . ' x' . $qty . ' - ' . $lineTotal . ' RON';
        }
        $cartSnapshot = implode("\n", $parts);

        // Cheia rândului e id-ul sesiunii de dinainte de prima logare (WP-12b, Sesiune::cheieCosAbandonat): un
        // browser are un singur rând, ca înainte ca logarea să schimbe id-ul; în sesiunea înlocuită la logare e
        // goală, deci nu se scrie nimic.
        EmailAutomation::touchCartAbandonment($db, Sesiune::cheieCosAbandonat(), [
            'email' => $email,
            'customer_name' => $customerName,
            'cart_snapshot' => $cartSnapshot,
        ]);

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    }

    public function cartSummaryApi(): void
    {
        // Doar citește coșul din sesiune: lacătul se eliberează, ca sondajul de fundal al coșului
        // plutitor să nu țină în loc clicurile din pagină.
        $this->elibereazaSesiunea();
        $db = $this->db();
        $payload = $this->buildFloatingCartPayload($db);
        $this->jsonResponse($payload);
    }

    /**
     * Casetele și bifele avertismentelor (ex. produs refrigerat) pentru coșul de
     * ACUM, ca HTML gata de pus deasupra butonului de plasare. Pagina /checkout
     * le cere când coșul se schimbă fără reîncărcare (coșul plutitor, alt tab):
     * produsul scos nu mai cere bifă. Coș fără avertismente = html gol.
     */
    public function cartAvertismenteApi(): void
    {
        $db = $this->db();
        $summary = CheckoutCalculator::buildSummary($db, Settings::all($db));
        $avertismente = AvertismentProduse::pentruCos($db, (array) ($summary['lines'] ?? []));
        $instanta = is_string($_GET['instanta'] ?? null) ? $_GET['instanta'] : '';
        if (preg_match('/^[a-z0-9_-]{1,40}$/', $instanta) !== 1) {
            $instanta = 'checkout-live';
        }
        header('Cache-Control: no-store, no-cache, must-revalidate');
        $this->jsonResponse([
            'ok' => true,
            'chei' => AvertismentProduse::cheiBife($avertismente),
            'html' => $avertismente === [] ? '' : $this->renderPhpView('site/components/checkout-avertismente', [
                'avertismente' => $avertismente,
                'instanceId' => $instanta,
                'previewMode' => false,
            ]),
        ]);
    }

    public function bestSellersApi(): void
    {
        $this->elibereazaSesiunea();
        $limit = (int) ($_GET['limit'] ?? 4);
        $limit = max(1, min(24, $limit));
        // Fără magazin pe site, „cele mai vândute” nu se mai iau din comenzi: ordinea
        // catalogului (etichetele „best seller”/„popular”, apoi cele mai noi).
        $items = array_map([self::class, 'faraPreturiFaraMagazin'], \App\Support\Plugins::vizibil('magazin')
            ? $this->loadBestSellersFromCompletedOrders($limit)
            : $this->produseRecomandateFaraMagazin($limit));
        $this->jsonResponse([
            'ok' => true,
            'items' => $items,
            'count' => count($items),
        ]);
    }

    public function shopCatalogApi(): void
    {
        $this->elibereazaSesiunea();
        $categoryFilter = $this->requestCategoryFilter();
        $sort = $this->requestShopCatalogSort();
        [$products] = $this->loadProducts();
        $products = self::faraAscunseDinCatalog($products);
        $products = $this->enrichShopCatalogProducts($this->db(), $products);
        $categories = $this->loadShopCatalogCategories($this->db());
        if ($categories === []) {
            $categories = $this->buildShopCatalogCategoriesFromProducts($products);
        }
        $categoryFilter = $this->normalizeShopCategoryFilter($categoryFilter, $categories);
        if ($categoryFilter !== '') {
            $products = array_values(array_filter(
                $products,
                static fn (array $product): bool => \App\Support\ProductCategories::matchesName($product, $categoryFilter)
            ));
        }
        $products = $this->applyShopCatalogSort($products, $sort);
        $urlCatalog = \App\Support\Catalog::url($this->cachedSettings($this->db()));
        $items = array_map(static function (array $product) use ($urlCatalog): array {
            $slug = trim((string) ($product['slug'] ?? ''));
            return [
                'id' => (int) ($product['id'] ?? 0),
                'name' => (string) ($product['name'] ?? 'Produs'),
                'slug' => $slug,
                'url' => $slug !== '' ? ('/produs/' . rawurlencode($slug)) : $urlCatalog,
                'category' => trim((string) ($product['category'] ?? '')),
                'short_description' => trim((string) ($product['short_description'] ?? '')),
                'image_url' => trim((string) ($product['image_url'] ?? '')) ?: '/assets/img/product-placeholder.svg',
                'price' => (float) ($product['price'] ?? 0.0),
                'base_price' => (float) ($product['base_price'] ?? $product['price'] ?? 0.0),
                'has_sale_price' => (bool) ($product['has_sale_price'] ?? false),
                'discount_badge_mode' => (string) ($product['discount_badge_mode'] ?? 'percent') === 'value' ? 'value' : 'percent',
                'discount_value_label' => ((bool) ($product['has_sale_price'] ?? false) && (float) ($product['base_price'] ?? 0) > (float) ($product['price'] ?? 0))
                    ? rtrim(rtrim(number_format((float) ($product['base_price'] ?? 0) - (float) ($product['price'] ?? 0), 2, '.', ''), '0'), '.')
                    : '',
                'reviews_count' => max(0, (int) ($product['reviews_count'] ?? 0)),
                'reviews_average' => max(0.0, min(5.0, (float) ($product['reviews_average'] ?? 0.0))),
                'sold_qty' => max(0, (int) ($product['sold_qty'] ?? 0)),
            ];
        }, $products);

        $this->jsonResponse([
            'ok' => true,
            'items' => array_values(array_map([self::class, 'faraPreturiFaraMagazin'], $items)),
            'categories' => array_values($categories),
            'activeCategory' => $categoryFilter,
            'sort' => $sort,
            'sortOptions' => $this->shopCatalogSortOptions(),
            'count' => count($items),
        ]);
    }

    /**
     * Produsele din API-urile publice, fără datele pluginurilor care nu sunt pe
     * site: fără magazin, fără prețuri și fără cantitățile vândute; fără recenzii,
     * fără numărul și media lor. Cu pluginurile pe site, produsul rămâne neatins.
     */
    private static function faraPreturiFaraMagazin(array $produs): array
    {
        if (!\App\Support\Plugins::vizibil('recenzii')
            || \App\Support\RecenziiPachete::ascuns((int) ($produs['id'] ?? 0))) {
            // Și un pachet fără recenzii în public (bifa „Recenziile se pot da și la pachete” scoasă).
            unset($produs['reviews_count'], $produs['reviews_average']);
        }
        if (\App\Support\Plugins::vizibil('magazin')) {
            return $produs;
        }
        foreach (['price', 'sale_price', 'regular_price', 'base_price', 'price_label', 'regular_price_label', 'discount_value_label',
            'sold_qty'] as $cheie) {
            unset($produs[$cheie]);
        }
        if (array_key_exists('has_sale_price', $produs)) {
            $produs['has_sale_price'] = false;
        }
        return $produs;
    }

    /**
     * Produsele pentru „recomandate / cele mai vândute” pe un site fără magazin:
     * ordinea „Popularitate” a catalogului, fără vânzări (etichetele, apoi cele mai noi).
     */
    private function produseRecomandateFaraMagazin(int $limit): array
    {
        [$produse] = $this->loadProducts();
        $produse = array_slice($this->applyShopCatalogSort($this->enrichShopCatalogProducts($this->db(), $produse), 'featured'), 0, $limit);
        return array_map(static function (array $produs): array {
            $slug = trim((string) ($produs['slug'] ?? ''));
            return [
                'id' => (int) ($produs['id'] ?? 0),
                'name' => (string) ($produs['name'] ?? 'Produs'),
                'slug' => $slug,
                'url' => $slug !== '' ? ('/produs/' . rawurlencode($slug)) : \App\Support\Catalog::urlSite(),
                'category' => trim((string) ($produs['category'] ?? '')),
                'short_description' => trim((string) ($produs['short_description'] ?? '')),
                'image_url' => trim((string) ($produs['image_url'] ?? '')) ?: '/assets/img/product-placeholder.svg',
                'reviews_count' => max(0, (int) ($produs['reviews_count'] ?? 0)),
                'reviews_average' => max(0.0, min(5.0, (float) ($produs['reviews_average'] ?? 0.0))),
                'out_of_stock' => (int) ($produs['out_of_stock'] ?? 0) === 1 ? 1 : 0,
            ];
        }, $produse);
    }

    public function productSearchApi(): void
    {
        $queryRaw = trim((string) ($_GET['q'] ?? ''));
        $query = preg_replace('/\s+/', ' ', $queryRaw);
        $query = is_string($query) ? trim($query) : '';
        if (mb_strlen($query) < 2) {
            $this->jsonResponse([
                'ok' => true,
                'query' => $query,
                'count' => 0,
                'items' => [],
            ]);
            return;
        }

        $db = $this->db();
        if (!$db instanceof PDO) {
            $this->jsonResponse([
                'ok' => true,
                'query' => $query,
                'count' => 0,
                'items' => [],
            ]);
            return;
        }

        $this->ensureProductCustomSchema($db);
        $queryLower = mb_strtolower($query);
        $like = '%' . $queryLower . '%';
        $prefix = $queryLower . '%';
        $items = [];

        try {
            $stmt = $db->prepare(
                'SELECT id, name, slug, short_description, description, image_url
                 FROM products
                 WHERE deleted_at IS NULL
                   AND is_active = 1
                   AND (
                        LOWER(COALESCE(name, "")) LIKE :like
                        OR LOWER(COALESCE(short_description, "")) LIKE :like
                        OR LOWER(COALESCE(description, "")) LIKE :like
                        OR LOWER(COALESCE(brand, "")) LIKE :like
                        OR LOWER(COALESCE(tags_json, "")) LIKE :like
                   )
                 ORDER BY
                    CASE WHEN LOWER(COALESCE(name, "")) LIKE :prefix THEN 0 ELSE 1 END,
                    CASE WHEN LOWER(COALESCE(name, "")) LIKE :like THEN 0 ELSE 1 END,
                    CASE WHEN LOWER(COALESCE(brand, "")) LIKE :like THEN 0 ELSE 1 END,
                    CASE WHEN LOWER(COALESCE(tags_json, "")) LIKE :like THEN 0 ELSE 1 END,
                    id DESC
                 LIMIT 12'
            );
            $stmt->execute([
                'like' => $like,
                'prefix' => $prefix,
            ]);
            $rows = $stmt->fetchAll() ?: [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $slug = trim((string) ($row['slug'] ?? ''));
                if ($slug === '') {
                    continue;
                }
                $items[] = [
                    'id' => (int) ($row['id'] ?? 0),
                    'name' => trim((string) ($row['name'] ?? 'Produs')),
                    'slug' => $slug,
                    'url' => '/produs/' . rawurlencode($slug),
                    'short_description' => trim((string) ($row['short_description'] ?? '')),
                    'description' => trim(strip_tags((string) ($row['description'] ?? ''))),
                    'image_url' => trim((string) ($row['image_url'] ?? '')) ?: '/assets/img/product-placeholder.svg',
                ];
            }
        } catch (Throwable) {
            $items = [];
        }
        // Pluginul statistici: căutarea (normalizată) și câte rezultate a avut; literele scrise una după alta devin o căutare.
        \App\Support\Statistici::cautare($query, count($items), $db);

        $this->jsonResponse([
            'ok' => true,
            'query' => $query,
            'count' => count($items),
            'items' => array_values($items),
        ]);
    }

    public function cartItemAddApi(array $params): void
    {
        $productId = (int) ($params['id'] ?? 0);
        $payload = $this->requestPayload();
        $quantity = max(1, (int) ($payload['quantity'] ?? $_POST['quantity'] ?? 1));
        $requestedBbdKey = strtolower(trim((string) ($payload['bbd_key'] ?? $_POST['bbd_key'] ?? '')));

        // Magazinul „se oprește”: nimic nou în coș (comenzile plasate se termină).
        if (!\App\Support\Plugins::permiteInceput('magazin')) {
            $this->jsonResponse([
                'ok' => false,
                'message' => 'Momentan nu se mai pot plasa comenzi online.',
            ], 409);
            return;
        }

        $product = $this->findProductById($productId);
        if ($product === null) {
            $this->jsonResponse([
                'ok' => false,
                'message' => 'Produsul nu a fost găsit.',
            ], 404);
            return;
        }
        // Precomanda se vinde tocmai pentru că n-are stoc: „epuizat" nu e un
        // motiv de oprire acolo, ci starea normală.
        if (
            (int) ($product['out_of_stock'] ?? 0) === 1
            && !\App\Support\Precomanda::estePrecomanda($product)
        ) {
            $this->jsonResponse([
                'ok' => false,
                'message' => 'Produsul este epuizat momentan.',
            ], 422);
            return;
        }
        $selectedBbd = $this->resolveRequestedBbdSelection($product, $requestedBbdKey);
        if ($this->productRequiresBbdSelection($product) && $selectedBbd === []) {
            $this->jsonResponse([
                'ok' => false,
                'message' => 'Alege oferta dorită înainte de a adăuga produsul în coș.',
            ], 422);
            return;
        }
        $selectedBbdKey = (string) ($selectedBbd['key'] ?? '');
        $existingCartQuantity = $selectedBbdKey !== ''
            ? $this->cartQuantityForProductBbd($productId, $selectedBbdKey)
            : 0;
        if ($selectedBbd !== [] && !$this->bbdSelectionHasAvailableStock($selectedBbd, $quantity + $existingCartQuantity)) {
            $this->jsonResponse([
                'ok' => false,
                'message' => 'Oferta selectată nu mai are stoc disponibil.',
            ], 422);
            return;
        }

        $limitaStoc = $this->limitaStocProdus($product);
        if ($limitaStoc !== null && $this->cantitateInCos($productId) + $quantity > $limitaStoc) {
            $this->jsonResponse([
                'ok' => false,
                'message' => $this->mesajLimitaProdus($product, $limitaStoc),
            ], 422);
            return;
        }

        Cart::add($productId, $quantity, (string) ($selectedBbd['key'] ?? ''));
        \App\Support\Statistici::laCos($productId);
        $db = $this->db();
        $response = $this->buildFloatingCartPayload($db);
        $response['message'] = 'Produs adăugat în coș.';
        // Produsul cu avertisment (ex. refrigerat): fereastra vine în acest
        // răspuns (POST, necacheabil), nu în HTML-ul paginii.
        $avertisment = AvertismentProduse::pentruFereastra($db, $productId);
        if ($avertisment !== null) {
            $response['avertisment'] = $avertisment;
        }
        $this->jsonResponse($response);
    }

    public function cartItemSetApi(array $params): void
    {
        $itemKey = trim((string) ($params['id'] ?? ''));
        $parsedItem = Cart::parseItemKey($itemKey);
        $productId = (int) ($parsedItem['product_id'] ?? 0);
        $bbdKey = $this->normalizeProductBbdKey((string) ($parsedItem['bbd_key'] ?? ''));
        $payload = $this->requestPayload();
        $quantity = (int) ($payload['quantity'] ?? $_POST['quantity'] ?? 1);
        $product = $this->findProductById($productId);
        if ($productId <= 0 || !is_array($product)) {
            $this->jsonResponse([
                'ok' => false,
                'message' => 'Produsul nu a fost găsit.',
            ], 404);
            return;
        }
        if ($quantity > 0 && $bbdKey !== '') {
            $selectedBbd = $this->resolveRequestedBbdSelection($product, $bbdKey);
            if ($selectedBbd === [] || !$this->bbdSelectionHasAvailableStock($selectedBbd, $quantity)) {
                $this->jsonResponse([
                    'ok' => false,
                    'message' => 'Oferta selectată nu mai are stoc disponibil.',
                ], 422);
                return;
            }
        }

        if ($quantity > 0) {
            $limitaStoc = $this->limitaStocProdus($product);
            $inAlteVariante = $this->cantitateInCos($productId)
                - max(0, (int) (Cart::items()[$itemKey] ?? 0));
            if ($limitaStoc !== null && $inAlteVariante + $quantity > $limitaStoc) {
                $this->jsonResponse([
                    'ok' => false,
                    'message' => $this->mesajLimitaProdus($product, $limitaStoc),
                ], 422);
                return;
            }
        }

        Cart::update($itemKey, $quantity);
        $db = $this->db();
        $response = $this->buildFloatingCartPayload($db);
        $response['message'] = $quantity <= 0 ? 'Produs eliminat din coș.' : 'Coș actualizat.';
        $this->jsonResponse($response);
    }

    public function cartItemRemoveApi(array $params): void
    {
        $itemKey = trim((string) ($params['id'] ?? ''));
        $parsedItem = Cart::parseItemKey($itemKey);
        if ((int) ($parsedItem['product_id'] ?? 0) <= 0) {
            $this->jsonResponse([
                'ok' => false,
                'message' => 'Produsul nu a fost găsit.',
            ], 404);
            return;
        }
        Cart::remove($itemKey);
        $db = $this->db();
        $response = $this->buildFloatingCartPayload($db);
        $response['message'] = 'Produs eliminat din coș.';
        $this->jsonResponse($response);
    }

    public function cartApplyCouponApi(): void
    {
        $payload = $this->requestPayload();
        $code = trim((string) ($payload['coupon_code'] ?? $_POST['coupon_code'] ?? ''));
        // Pluginul „Cupoane” se oprește: cupoanele nu se mai aplică la comenzi noi.
        if (!\App\Support\Plugins::permiteInceput('cupoane')) {
            $this->jsonResponse([
                'ok' => false,
                'message' => 'Cupoanele nu mai pot fi folosite.',
            ], 409);
            return;
        }
        if ($code === '') {
            $this->jsonResponse([
                'ok' => false,
                'message' => 'Introdu un cod de cupon.',
            ], 422);
            return;
        }

        Cart::applyCoupon($code);
        $db = $this->db();
        $settings = Settings::all($db);
        $summary = CheckoutCalculator::buildSummary($db, $settings);
        if (($summary['coupon_error'] ?? null) !== null) {
            Cart::clearCoupon();
            $this->jsonResponse([
                'ok' => false,
                'message' => (string) ($summary['coupon_error'] ?? 'Cupon invalid.'),
            ], 422);
            return;
        }

        $response = $this->buildFloatingCartPayload($db);
        $response['message'] = 'Cupon aplicat.';
        $this->jsonResponse($response);
    }

    public function cartClearCouponApi(): void
    {
        Cart::clearCoupon();
        $db = $this->db();
        $response = $this->buildFloatingCartPayload($db);
        $response['message'] = 'Cupon eliminat.';
        $this->jsonResponse($response);
    }

    public function cartAdd(array $params): void
    {
        $productId = (int) ($params['id'] ?? 0);
        $quantity = max(1, (int) ($_POST['quantity'] ?? 1));
        $requestedBbdKey = strtolower(trim((string) ($_POST['bbd_key'] ?? '')));

        // Magazinul „se oprește”: nimic nou în coș (comenzile plasate se termină).
        if (!\App\Support\Plugins::permiteInceput('magazin')) {
            Flash::set('error', 'Momentan nu se mai pot plasa comenzi online.');
            header('Location: /cos');
            return;
        }

        $product = $this->findProductById($productId);
        if ($product === null) {
            Flash::set('error', 'Produsul nu a fost găsit.');
            header('Location: ' . \App\Support\Catalog::url($this->cachedSettings($this->db())));
            return;
        }
        if (
            (int) ($product['out_of_stock'] ?? 0) === 1
            && !\App\Support\Precomanda::estePrecomanda($product)
        ) {
            Flash::set('error', 'Produsul este epuizat momentan.');
            header('Location: /produs/' . rawurlencode((string) ($product['slug'] ?? '')));
            return;
        }
        $selectedBbd = $this->resolveRequestedBbdSelection($product, $requestedBbdKey);
        if ($this->productRequiresBbdSelection($product) && $selectedBbd === []) {
            Flash::set('error', 'Alege oferta dorită înainte de a adăuga produsul în coș.');
            header('Location: /produs/' . rawurlencode((string) ($product['slug'] ?? '')));
            return;
        }
        $selectedBbdKey = (string) ($selectedBbd['key'] ?? '');
        $existingCartQuantity = $selectedBbdKey !== ''
            ? $this->cartQuantityForProductBbd($productId, $selectedBbdKey)
            : 0;
        if ($selectedBbd !== [] && !$this->bbdSelectionHasAvailableStock($selectedBbd, $quantity + $existingCartQuantity)) {
            Flash::set('error', 'Oferta selectată nu mai are stoc disponibil.');
            header('Location: /produs/' . rawurlencode((string) ($product['slug'] ?? '')));
            return;
        }
        $limitaStoc = $this->limitaStocProdus($product);
        if ($limitaStoc !== null && $this->cantitateInCos($productId) + $quantity > $limitaStoc) {
            Flash::set('error', $this->mesajLimitaProdus($product, $limitaStoc));
            header('Location: /produs/' . rawurlencode((string) ($product['slug'] ?? '')));
            return;
        }

        Cart::add($productId, $quantity, (string) ($selectedBbd['key'] ?? ''));
        \App\Support\Statistici::laCos($productId);
        Flash::set('success', 'Produs adăugat în coș.');
        // Drumul fără JS-ul coșului: fereastra avertismentului apare pe /cos,
        // pagină care nu intră niciodată în cache.
        if (AvertismentProduse::pentruFereastra($this->db(), $productId) !== null) {
            AvertismentProduse::tineMinteDeAratat($productId);
        }
        header('Location: /cos');
    }

    public function cartUpdate(): void
    {
        $quantities = $_POST['quantities'] ?? [];
        if (!is_array($quantities)) {
            header('Location: /cos');
            return;
        }

        foreach ($quantities as $itemKey => $quantity) {
            $safeItemKey = (string) $itemKey;
            $safeQuantity = (int) $quantity;
            if ($safeQuantity > 0) {
                $parsedItem = Cart::parseItemKey($safeItemKey);
                $productId = (int) ($parsedItem['product_id'] ?? 0);
                $bbdKey = $this->normalizeProductBbdKey((string) ($parsedItem['bbd_key'] ?? ''));
                if ($productId > 0 && $bbdKey !== '') {
                    $product = $this->findProductById($productId);
                    $selectedBbd = is_array($product) ? $this->resolveRequestedBbdSelection($product, $bbdKey) : [];
                    if ($selectedBbd === [] || !$this->bbdSelectionHasAvailableStock($selectedBbd, $safeQuantity)) {
                        Flash::set('error', 'Una dintre ofertele selectate nu mai are stoc disponibil.');
                        header('Location: /cos');
                        return;
                    }
                }
                if ($productId > 0) {
                    $produsStoc = $this->findProductById($productId);
                    $limitaStoc = is_array($produsStoc) ? $this->limitaStocProdus($produsStoc) : null;
                    $inAlteVariante = $this->cantitateInCos($productId)
                        - max(0, (int) (Cart::items()[$safeItemKey] ?? 0));
                    if ($limitaStoc !== null && $inAlteVariante + $safeQuantity > $limitaStoc) {
                        Flash::set(
                            'error',
                            trim((string) ($produsStoc['name'] ?? 'Un produs')) . ': ' . $this->mesajLimitaProdus($produsStoc, $limitaStoc)
                        );
                        header('Location: /cos');
                        return;
                    }
                }
            }
            Cart::update($safeItemKey, $safeQuantity);
        }

        header('Location: /cos');
    }

    public function cartRemove(array $params): void
    {
        Cart::remove((string) ($params['id'] ?? ''));
        Flash::set('success', 'Produs eliminat din coș.');
        header('Location: /cos');
    }

    public function cartApplyCoupon(): void
    {
        $code = trim($_POST['coupon_code'] ?? '');
        $redirectTo = trim((string) ($_POST['redirect_to'] ?? '/cos'));
        if (!in_array($redirectTo, ['/cos', '/checkout'], true)) {
            $redirectTo = '/cos';
        }
        // Pluginul „Cupoane” se oprește: cupoanele nu se mai aplică la comenzi noi.
        if (!\App\Support\Plugins::permiteInceput('cupoane')) {
            Flash::set('error', 'Cupoanele nu mai pot fi folosite.');
            header('Location: ' . $redirectTo);
            return;
        }
        if ($code === '') {
            Flash::set('error', 'Introdu un cod de cupon.');
            header('Location: ' . $redirectTo);
            return;
        }

        Cart::applyCoupon($code);
        $db = $this->db();
        $settings = Settings::all($db);
        $summary = CheckoutCalculator::buildSummary($db, $settings);

        if ($summary['coupon_error'] !== null) {
            Cart::clearCoupon();
            Flash::set('error', $summary['coupon_error']);
            header('Location: ' . $redirectTo);
            return;
        }

        Flash::set('success', 'Cupon aplicat.');
        header('Location: ' . $redirectTo);
    }

    public function cartApplyPoints(): void
    {
        $redirectTo = trim((string) ($_POST['redirect_to'] ?? '/cos'));
        if (!in_array($redirectTo, ['/cos', '/checkout'], true)) {
            $redirectTo = '/cos';
        }
        $points = max(0, (int) ($_POST['points'] ?? 0));
        // Pluginul „Puncte de fidelitate” se oprește: punctele nu se mai folosesc la comenzi noi.
        if (!\App\Support\Plugins::permiteInceput('fidelitate')) {
            Flash::set('error', 'Punctele de fidelitate nu mai pot fi folosite.');
            header('Location: ' . $redirectTo);
            return;
        }
        if ($points <= 0) {
            Flash::set('error', 'Introdu numărul de puncte pe care vrei să le folosești.');
            header('Location: ' . $redirectTo);
            return;
        }

        Cart::requestPoints($points);
        $db = $this->db();
        $settings = Settings::all($db);
        $summary = CheckoutCalculator::buildSummary($db, $settings);
        $pointsSummary = is_array($summary['points'] ?? null) ? $summary['points'] : [];
        $error = trim((string) ($pointsSummary['error'] ?? ''));
        if ($error !== '') {
            Cart::clearPointsRequest();
            Flash::set('error', $error);
            header('Location: ' . $redirectTo);
            return;
        }

        $applied = max(0, (int) ($pointsSummary['applied'] ?? 0));
        $discount = max(0.0, (float) ($summary['points_discount'] ?? 0.0));
        Flash::set('success', 'Puncte aplicate: ' . $applied . ' (reducere ' . number_format($discount, 2) . ' lei).');
        header('Location: ' . $redirectTo);
    }

    public function cartClearCoupon(): void
    {
        Cart::clearCoupon();
        Flash::set('success', 'Cupon eliminat.');
        header('Location: /cos');
    }

    public function cartClearPoints(): void
    {
        $redirectTo = trim((string) ($_POST['redirect_to'] ?? '/cos'));
        if (!in_array($redirectTo, ['/cos', '/checkout'], true)) {
            $redirectTo = '/cos';
        }
        Cart::clearPointsRequest();
        Flash::set('success', 'Punctele aplicate au fost eliminate.');
        header('Location: ' . $redirectTo);
    }

    public function cartSetCounty(): void
    {
        Cart::setCounty((string) ($_POST['county'] ?? 'Bucuresti'));
        header('Location: /cos');
    }

    public function account(): void
    {
        $requestPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $db = $this->db();
        $user = null;
        $settings = [];
        $orders = [];
        $addresses = [];
        $latestBillingOrder = null;
        $loyaltyTransactions = [];
        $registrationFields = [
            'first_name' => true,
            'last_name' => true,
            'email' => true,
            'phone' => true,
            'birth_date' => false,
            'gender' => false,
            'password' => true,
            'password_confirm' => true,
        ];
        $socialAuthConfig = [
            'google_enabled' => false,
            'google_auth_url' => '/auth/google',
        ];
        if ($db instanceof PDO) {
            $this->ensureCustomerSchema($db);
            $settings = Settings::all($db);
            $registrationFields = $this->customerRegistrationFields($settings);
            $user = CustomerAuth::user($db);
            if (is_array($user)) {
                // WP-25 (G-M4, OD-47): comenzile fără cont cu adresa contului (și completarea adresei de facturare din
                // ele) doar după ce clientul a dovedit adresa (App\Support\ConfirmareEmail).
                [$comenziAle, $parametriComenzi] = \App\Support\ConfirmareEmail::conditieComenzi($db, (int) ($user['id'] ?? 0),
                    (string) ($user['email'] ?? ''));
                $stmt = $db->prepare(
                    'SELECT id, order_number, status, payment_status, total, created_at,
                            billing_first_name, billing_last_name, billing_phone, billing_email,
                            billing_address_line1, billing_address_line2, billing_city, billing_county, billing_postcode
                     FROM orders
                     WHERE deleted_at IS NULL
                       AND ' . $comenziAle . '
                     ORDER BY id DESC
                     LIMIT 200'
                );
                $stmt->execute($parametriComenzi);
                $orders = $stmt->fetchAll();
                // Pluginul cadouri_checkout: numele cadoului ales, doar pe comenzile cu cadou.
                $orders = is_array($orders) ? \App\Support\CadouriCheckout::cuNumeCadou($db, $orders) : $orders;
                $comenziAscunse = \App\Support\ConfirmareEmail::comenziAscunse($db, (int) ($user['id'] ?? 0), (string) ($user['email'] ?? ''));
                if (!empty($orders) && is_array($orders[0])) {
                    $latestBillingOrder = $orders[0];
                }

                $addresses = $this->loadCustomerAddresses($db, (int) ($user['id'] ?? 0));
                $loyaltyTransactions = LoyaltyService::userTransactions($db, (int) ($user['id'] ?? 0), 120);
            }
        }
        if ($requestPath === '/register') {
            $activeView = 'register';
        } elseif ($requestPath === '/login') {
            $activeView = 'login';
        } else {
            $activeView = trim((string) ($_GET['view'] ?? 'login'));
            if (!in_array($activeView, ['login', 'register'], true)) {
                $activeView = 'login';
            }
        }
        $nextQuery = trim((string) ($_GET['next'] ?? ''));
        if (!is_array($user) && $requestPath === '/contul-meu') {
            $redirectTo = $activeView === 'register' ? '/register' : '/login';
            $safeNext = $this->safeRedirectPath($nextQuery, '/contul-meu');
            if ($nextQuery !== '') {
                $redirectTo .= '?' . http_build_query(['next' => $safeNext]);
            }
            header('Location: ' . $redirectTo);
            return;
        }
        if (is_array($user) && in_array($requestPath, ['/login', '/register'], true)) {
            header('Location: /contul-meu');
            return;
        }
        $accountSection = trim((string) ($_GET['section'] ?? 'profile'));
        // WP-25 (VT-X3): tab-urile pluginurilor (cont.taburi), doar cele cu conținut, intră în lista permisă.
        $taburiCont = is_array($user) && $db instanceof PDO ? $this->taburiCont($db, $user, $accountSection) : ['taburi' => [], 'html' => '', 'statistici' => []];
        if (!in_array($accountSection, array_merge(['profile', 'orders', 'addresses', 'points', 'settings'], array_keys($taburiCont['taburi'])), true)) {
            $accountSection = 'profile';
        }
        $next = $this->safeRedirectPath($nextQuery, '/contul-meu');
        $socialAuthConfig = $this->googleAuthViewConfig($settings, $next);
        $totalSpent = 0.0;
        foreach ($orders as $order) {
            $totalSpent += (float) ($order['total'] ?? 0);
        }

        if ($requestPath === '/contul-meu' && $db instanceof PDO) {
            $accountPage = $this->findPublishedPageBySlug('contul-meu');
            if (is_array($accountPage)) {
                $accountState = $this->buildAccountSectionState($db);
                View::render('site/custom-page', array_merge([
                    'title' => (string) ($accountPage['title'] ?? 'Contul meu'),
                    'page' => $accountPage,
                    'mannequinSectionHtml' => $this->renderMannequinSection($db, $settings),
                    'accountSectionHtml' => $this->renderAccountSection($accountState),
                ], $this->customPageSeoMeta($db, $accountPage)));
                return;
            }
        }

        // Tema site-ului alege pagina contului (tema.json → pagina_cont): vederea nucleului sau cea cu antet (vertij), cu aceleași
        // date; cea cu antet primește în plus starea membrului (`cont.stare`) și dacă magazinul e pe site (comenzile, adresele).
        $paginaCuAntet = \App\Support\Tema::paginaCont() === 'antet';
        View::render($paginaCuAntet ? 'site/account-antet' : 'site/account', ($paginaCuAntet ? [
            'stareCont' => is_array($user) && $db instanceof PDO ? \App\Support\Hooks::primul('cont.stare', $db, $user) : null,
            'magazinPeSite' => \App\Support\Plugins::vizibil('magazin'),
        ] : []) + [
            'title' => 'Contul meu',
            'customer' => $user,
            'orders' => $orders,
            'addresses' => $addresses,
            'latestBillingOrder' => $latestBillingOrder,
            'activeView' => $activeView,
            'accountSection' => $accountSection,
            'ordersCount' => count($orders),
            'ordersTotal' => $totalSpent,
            'registrationFields' => $registrationFields,
            'socialAuthConfig' => $socialAuthConfig,
            'loyaltyTransactions' => $loyaltyTransactions,
            // Punctele din cont: doar cu pluginul „Puncte de fidelitate” pe site.
            'loyaltyConfig' => array_merge(LoyaltyService::config($settings), \App\Support\Plugins::vizibil('fidelitate') ? [] : ['enabled' => false]),
            'dbReady' => $db instanceof PDO,
            'next' => $next,
            'registerAntiBot' => $this->issueRegisterAntiBotPayload(),
            // WP-25: tab-urile și statisticile pluginurilor, rândul comenzilor fără cont de confirmat, contul care
            // așteaptă confirmarea (pe pagina de intrare).
            'taburiPlugin' => $taburiCont['taburi'],
            'tabPluginHtml' => $taburiCont['html'],
            'statisticiPlugin' => $taburiCont['statistici'],
            'comenziAscunse' => $comenziAscunse ?? 0,
            'textComenziAscunse' => $this->textComenziAscunse($settings),
            'confirmareInAsteptare' => !is_array($user) && (int) ($_SESSION['confirmare_email_cont'] ?? 0) > 0,
        ]);
    }

    /**
     * WP-25 (VT-X3): tab-urile pluginurilor în contul clientului (punctul `cont.taburi`: listă de `{cheie, eticheta, icon,
     * insigna, render}`; un plugin dă un tab doar când are ce arăta), HTML-ul celui deschis și statisticile din antet
     * (`cont.antet`: listă de `{eticheta, valoare}`). Fără agățări: nimic, deci pagina contului rămâne cea de azi.
     *
     * @return array{taburi: array<string, array{eticheta: string, icon: string, insigna: string}>, html: string, statistici: list<array{eticheta: string, valoare: string, cheie: string}>}
     */
    private function taburiCont(PDO $db, array $user, string $sectiune): array
    {
        $taburi = [];
        $html = '';
        foreach (\App\Support\Hooks::ruleaza('cont.taburi', $db, $user) as $lista) {
            foreach (is_array($lista) ? $lista : [] as $tab) {
                $cheie = is_array($tab) ? trim((string) ($tab['cheie'] ?? '')) : '';
                if ($cheie === '' || preg_match('/^[a-z0-9_-]{1,40}$/', $cheie) !== 1
                    || in_array($cheie, ['profile', 'orders', 'addresses', 'points', 'settings'], true) || !is_callable($tab['render'] ?? null)) {
                    continue;
                }
                $taburi[$cheie] = [
                    'eticheta' => trim((string) ($tab['eticheta'] ?? $cheie)),
                    'icon' => (string) ($tab['icon'] ?? ''),
                    'insigna' => trim((string) ($tab['insigna'] ?? '')),
                ];
                if ($cheie === $sectiune) {
                    $html = (string) ($tab['render'])($db, $user);
                }
            }
        }
        $statistici = [];
        foreach (\App\Support\Hooks::ruleaza('cont.antet', $db, $user) as $lista) {
            foreach (is_array($lista) ? $lista : [] as $stat) {
                if (is_array($stat) && trim((string) ($stat['eticheta'] ?? '')) !== '') {
                    // `cheie` (opțională): pagina contului cu antet pune `cod_membru` în caseta lui; vederea nucleului n-o folosește.
                    $statistici[] = ['eticheta' => trim((string) $stat['eticheta']), 'valoare' => trim((string) ($stat['valoare'] ?? '')),
                        'cheie' => trim((string) ($stat['cheie'] ?? ''))];
                }
            }
        }
        return ['taburi' => $taburi, 'html' => $html, 'statistici' => $statistici];
    }

    /** Textul rândului „Ai comenzi mai vechi…” din cont (setarea `cont_comenzi_neconfirmate_text`). */
    private function textComenziAscunse(array $settings): string
    {
        $text = trim((string) ($settings['cont_comenzi_neconfirmate_text'] ?? ''));
        return $text !== '' ? $text : \App\Support\ConfirmareEmail::TEXT_IMPLICIT_COMENZI;
    }

    public function loginPage(): void
    {
        $db = $this->db();
        $settings = [];
        if ($db instanceof PDO) {
            $this->ensureCustomerSchema($db);
            $settings = Settings::all($db);
            $user = CustomerAuth::user($db);
            if (is_array($user)) {
                header('Location: /contul-meu');
                return;
            }
        }

        $runtimeSettings = $this->cachedSettings($db);
        $page = $this->findPublishedPageBySlug('login');
        if (is_array($page)) {
            $next = $this->safeRedirectPath((string) ($_GET['next'] ?? ''), '/contul-meu');
            $antiBot = $this->issueRegisterAntiBotPayload();
            View::render('site/custom-page', array_merge([
                'title' => (string) ($page['title'] ?? 'Login'),
                'page' => $page,
                'socialAuthConfig' => $this->googleAuthViewConfig($runtimeSettings, $next),
                'registerAntiBot' => $antiBot,
                // WP-25 (VT-C5): {{auth_form}} pe pagina „login”.
                'authFormHtml' => $this->authFormHtml($page, 'login', $next, $settings, $antiBot),
                'mannequinSectionHtml' => $this->renderMannequinSection($db, $runtimeSettings),
            ], $this->customPageSeoMeta($db instanceof PDO ? $db : null, $page)));
            return;
        }

        $this->account();
    }

    public function registerPage(): void
    {
        $db = $this->db();
        $settings = [];
        if ($db instanceof PDO) {
            $this->ensureCustomerSchema($db);
            $settings = Settings::all($db);
            $user = CustomerAuth::user($db);
            if (is_array($user)) {
                header('Location: /contul-meu');
                return;
            }
        }

        $runtimeSettings = $this->cachedSettings($db);
        $page = $this->findPublishedPageBySlug('register');
        if (is_array($page)) {
            $next = $this->safeRedirectPath((string) ($_GET['next'] ?? ''), '/contul-meu');
            $registrationFields = $this->customerRegistrationFields($settings);
            $antiBot = $this->issueRegisterAntiBotPayload();
            View::render('site/custom-page', array_merge([
                'title' => (string) ($page['title'] ?? 'Register'),
                'page' => $page,
                'registrationFieldVisibility' => $registrationFields,
                'socialAuthConfig' => $this->googleAuthViewConfig($runtimeSettings, $next),
                'registerAntiBot' => $antiBot,
                // WP-25 (VT-C5): {{auth_form}} pe pagina „register”.
                'authFormHtml' => $this->authFormHtml($page, 'register', $next, $settings, $antiBot),
                'mannequinSectionHtml' => $this->renderMannequinSection($db, $runtimeSettings),
            ], $this->customPageSeoMeta($db instanceof PDO ? $db : null, $page)));
            return;
        }

        $this->account();
    }

    /**
     * WP-25 (VT-C5): HTML-ul lui {{auth_form}} (views/site/components/auth-form.php), doar dacă pagina îl folosește; același
     * jeton anti-robot ca formularul paginii, ca să nu se emită două.
     */
    private function authFormHtml(array $page, string $vedere, string $next, array $settings, array $antiBot): string
    {
        if (!str_contains((string) ($page['html_content'] ?? ''), '{{auth_form}}')) {
            return '';
        }
        return $this->renderPhpView('site/components/auth-form', [
            'activeView' => $vedere,
            'next' => $next,
            'registrationFields' => $this->customerRegistrationFields($settings),
            'registerAntiBotToken' => (string) ($antiBot['token'] ?? ''),
            'registerAntiBotRenderedAt' => (int) ($antiBot['rendered_at'] ?? 0),
        ]);
    }

    public function googleAuthStart(): void
    {
        $db = $this->db();
        if (!$db instanceof PDO) {
            Flash::set('error', 'Conexiunea la baza de date nu este disponibilă.');
            header('Location: /login');
            return;
        }
        $this->ensureCustomerSchema($db);

        $settings = Settings::all($db);
        $oauth = $this->googleOAuthSettings($settings);
        if (!$oauth['enabled']) {
            Flash::set('error', 'Autentificarea cu Google nu este activă.');
            header('Location: /login');
            return;
        }

        $next = $this->safeRedirectPath((string) ($_GET['next'] ?? ''), '/contul-meu');
        $state = bin2hex(random_bytes(16));
        $_SESSION['google_oauth_state'] = $state;
        $_SESSION['google_oauth_next'] = $next;

        $query = http_build_query([
            'client_id' => $oauth['client_id'],
            'redirect_uri' => $oauth['redirect_uri'],
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'prompt' => 'select_account',
        ]);
        header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . $query);
    }

    public function googleAuthCallback(): void
    {
        $db = $this->db();
        if (!$db instanceof PDO) {
            Flash::set('error', 'Conexiunea la baza de date nu este disponibilă.');
            header('Location: /login');
            return;
        }
        $this->ensureCustomerSchema($db);

        $settings = Settings::all($db);
        $oauth = $this->googleOAuthSettings($settings);
        if (!$oauth['enabled']) {
            Flash::set('error', 'Autentificarea cu Google nu este activă.');
            header('Location: /login');
            return;
        }

        $state = trim((string) ($_GET['state'] ?? ''));
        $expectedState = (string) ($_SESSION['google_oauth_state'] ?? '');
        unset($_SESSION['google_oauth_state']);
        $next = $this->safeRedirectPath((string) ($_SESSION['google_oauth_next'] ?? ''), '/contul-meu');
        unset($_SESSION['google_oauth_next']);
        if ($state === '' || $expectedState === '' || !hash_equals($expectedState, $state)) {
            Flash::set('error', 'Sesiunea Google a expirat. Încearcă din nou.');
            header('Location: /login');
            return;
        }

        $error = trim((string) ($_GET['error'] ?? ''));
        if ($error !== '') {
            Flash::set('error', 'Autentificarea Google a fost anulată.');
            header('Location: /login');
            return;
        }

        $code = trim((string) ($_GET['code'] ?? ''));
        if ($code === '') {
            Flash::set('error', 'Codul Google lipsește.');
            header('Location: /login');
            return;
        }

        try {
            $token = $this->googleTokenExchange($oauth, $code);
            $userInfo = $this->googleFetchUserInfo((string) ($token['access_token'] ?? ''));
            $parolaAnulata = false;
            $userId = $this->resolveGoogleUser($db, $userInfo, $parolaAnulata);
            // WP-25 (G-M4): Google a verificat adresa (resolveGoogleUser refuză una neverificată); se confirmă doar dacă e
            // adresa de acum a contului (revizuirea WP-25: nu una pusă în profil după legarea contului de Google).
            $confirmare = \App\Support\ConfirmareEmail::marcheazaConfirmat($db, $userId, 'google', strtolower(trim((string) ($userInfo['email'] ?? ''))));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
            header('Location: /login');
            return;
        }

        CustomerAuth::login($userId);
        $claimedPoints = $confirmare['puncte'] + $this->claimPendingLoyaltyPointsForUser($db, $userId);
        $successMessage = 'Te-ai autentificat cu Google.';
        if ($parolaAnulata) {
            $successMessage .= ' Parola veche a contului a fost anulată (contul nu avea adresa confirmată): intri cu Google sau '
                . 'îți faci o parolă nouă din „Am uitat parola”.';
        }
        if ($claimedPoints > 0) {
            $successMessage .= ' Am adăugat ' . $claimedPoints . ' puncte de fidelitate din comenzile anterioare.';
        }
        Flash::set('success', $successMessage);
        header('Location: ' . $next);
    }

    public function accountRegister(): void
    {
        $db = $this->db();
        if (!$db instanceof PDO) {
            Flash::set('error', 'Conexiunea la baza de date nu este disponibilă.');
            header('Location: /register');
            return;
        }
        $this->ensureCustomerSchema($db);
        $this->ensureRegisterAntiBotSchema($db);
        $antiBotError = $this->validateRegisterAntiBot($db);
        if ($antiBotError !== null) {
            Flash::set('error', $antiBotError);
            header('Location: /register');
            return;
        }
        $settings = Settings::all($db);
        $registrationFields = $this->customerRegistrationFields($settings);
        // Etapa 4 (vertij, pluginul membri): un plugin poate cere alte câmpuri ale contului (cu tipurile de cont: prenumele,
        // numele și telefonul, fără data nașterii și gen); fără agățări, câmpurile din setări.
        foreach (\App\Support\Hooks::ruleaza('inregistrare.campuri', $db) as $campuriPlugin) {
            if (is_array($campuriPlugin)) {
                $registrationFields = array_merge($registrationFields, array_map('boolval', array_intersect_key($campuriPlugin, $registrationFields)));
            }
        }

        $firstName = $registrationFields['first_name'] ? trim((string) ($_POST['first_name'] ?? '')) : 'Client';
        $lastName = $registrationFields['last_name'] ? trim((string) ($_POST['last_name'] ?? '')) : 'Nou';
        $email = $registrationFields['email']
            ? strtolower(trim((string) ($_POST['email'] ?? '')))
            : 'guest+' . bin2hex(random_bytes(6)) . '@local.invalid';
        $phone = $registrationFields['phone'] ? trim((string) ($_POST['phone'] ?? '')) : '';
        $birthDateRaw = $registrationFields['birth_date'] ? self::dataNasteriiDinPost() : '';
        $genderRaw = $registrationFields['gender'] ? trim((string) ($_POST['gender'] ?? '')) : '';
        $gender = in_array($genderRaw, ['feminin', 'masculin'], true) ? $genderRaw : '';
        $password = $registrationFields['password'] ? (string) ($_POST['password'] ?? '') : bin2hex(random_bytes(16));
        $passwordConfirm = $registrationFields['password_confirm'] ? (string) ($_POST['password_confirm'] ?? '') : $password;
        $birthDate = null;

        if ($registrationFields['first_name'] && $firstName === '') {
            Flash::set('error', 'Prenumele este obligatoriu.');
            header('Location: /register');
            return;
        }
        if ($registrationFields['last_name'] && $lastName === '') {
            Flash::set('error', 'Numele este obligatoriu.');
            header('Location: /register');
            return;
        }
        if ($registrationFields['email'] && ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            Flash::set('error', 'Adresa de email este invalidă.');
            header('Location: /register');
            return;
        }
        if ($registrationFields['password'] && strlen($password) < 8) {
            Flash::set('error', 'Parola trebuie să aibă minimum 8 caractere.');
            header('Location: /register');
            return;
        }
        if ($registrationFields['password'] && $registrationFields['password_confirm'] && $password !== $passwordConfirm) {
            Flash::set('error', 'Parolele nu coincid.');
            header('Location: /register');
            return;
        }
        if ($registrationFields['birth_date'] && $birthDateRaw !== '') {
            // `checkdate`, nu `strtotime`: acesta din urmă acceptă 31 februarie
            // și o mută tăcut pe 3 martie. Cu ziua și luna alese din liste,
            // combinația imposibilă e la un clic distanță.
            $parti = [];
            $validDate = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $birthDateRaw, $parti) === 1
                && checkdate((int) $parti[2], (int) $parti[3], (int) $parti[1]);
            if (!$validDate) {
                Flash::set('error', 'Data nașterii este invalidă.');
                header('Location: /register');
                return;
            }
            $birthDate = $birthDateRaw;
        }

        // WP-24 (VT-X2): un plugin poate cere câmpuri în plus la înregistrare (de exemplu profesia, la `membri`) și le
        // validează aici, înainte de crearea contului; prima eroare oprește înregistrarea.
        $dateInregistrare = [];
        foreach (\App\Support\Hooks::ruleaza('inregistrare.valideaza', $db, $settings) as $rezultatPlugin) {
            if (!is_array($rezultatPlugin)) {
                continue;
            }
            $eroarePlugin = trim((string) ($rezultatPlugin['error'] ?? ''));
            if ($eroarePlugin !== '') {
                Flash::set('error', $eroarePlugin);
                header('Location: /register');
                return;
            }
            $dateInregistrare = array_merge($dateInregistrare, (array) ($rezultatPlugin['data'] ?? []));
        }

        $existsStmt = $db->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $attempts = 0;
        while (true) {
            $existsStmt->execute(['email' => $email]);
            if (!$existsStmt->fetchColumn()) {
                break;
            }

            if ($registrationFields['email']) {
                // WP-24: un plugin poate relua o înregistrare neterminată pe aceeași adresă (redirecționarea lui).
                $reluare = \App\Support\Hooks::primul('inregistrare.cont_existent', $db, $email, $dateInregistrare);
                if (is_string($reluare) && $reluare !== '') {
                    header('Location: ' . $this->safeRedirectPath($reluare, '/login'));
                    return;
                }
                Flash::set('error', 'Există deja un cont cu această adresă de email.');
                header('Location: /login');
                return;
            }

            $attempts++;
            if ($attempts > 5) {
                Flash::set('error', 'Contul nu a putut fi creat acum. Încearcă din nou.');
                header('Location: /register');
                return;
            }
            $email = 'guest+' . bin2hex(random_bytes(6)) . '@local.invalid';
        }

        $insert = $db->prepare(
            'INSERT INTO users (first_name, last_name, email, phone, birth_date, gender, password_hash)
             VALUES (:first_name, :last_name, :email, :phone, :birth_date, :gender, :password_hash)'
        );
        $insert->execute([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'phone' => $phone !== '' ? $phone : null,
            'birth_date' => $birthDate,
            'gender' => $gender !== '' ? $gender : null,
            'password_hash' => password_hash($password, PASSWORD_BCRYPT),
        ]);

        $userId = (int) $db->lastInsertId();
        // 26 nov 2026: „Cont nou de client” pentru automatizări (fără agățări, nimic).
        \App\Support\Hooks::ruleaza('cont.creat', $db, $userId, $email);
        // WP-24: după crearea contului, un plugin își salvează datele (de exemplu cererea de membru) și poate trimite
        // vizitatorul altundeva, fără logare automată (de exemplu „confirmă adresa”).
        $dupaCreare = \App\Support\Hooks::primul('inregistrare.dupa_creare', $db, $userId, $dateInregistrare);
        if (is_string($dupaCreare) && $dupaCreare !== '') {
            header('Location: ' . $this->safeRedirectPath($dupaCreare, '/login'));
            return;
        }
        // WP-25 (VT-C9): cu confirmarea cerută la înregistrare (customer_email_confirmation_required), contul primește linkul
        // pe email și intră doar după ce îl folosește.
        if ((string) ($settings['customer_email_confirmation_required'] ?? '0') === '1' && $registrationFields['email']) {
            $tokenConfirmare = \App\Support\ConfirmareEmail::linkNou($db, $userId, \App\Support\ConfirmareEmail::SCOP_INREGISTRARE);
            if ($tokenConfirmare !== null) {
                try {
                    \App\Support\ConfirmareEmail::trimiteEmail($db, $settings, ['email' => $email, 'first_name' => $firstName], $tokenConfirmare);
                } catch (Throwable) {
                    // Linkul se poate cere din nou de pe pagina de intrare.
                }
                $_SESSION['confirmare_email_cont'] = $userId;
                Flash::set('success', 'Contul a fost creat. Ți-am trimis un link la ' . $email . ': confirmă adresa ca să intri în cont.');
                header('Location: /login');
                return;
            }
        }
        CustomerAuth::login($userId);
        EmailAutomation::sendAccountWelcome($db, $settings, $email, trim($firstName . ' ' . $lastName));
        $claimedPoints = $this->claimPendingLoyaltyPointsForUser($db, $userId);
        $successMessage = 'Cont creat cu succes. Bine ai venit!';
        if ($claimedPoints > 0) {
            $successMessage .= ' Am adăugat ' . $claimedPoints . ' puncte de fidelitate din comenzile anterioare.';
        }
        Flash::set('success', $successMessage);
        $next = $this->safeRedirectPath((string) ($_POST['next'] ?? ''), '/contul-meu');
        header('Location: ' . $next);
    }

    public function accountLogin(): void
    {
        $db = $this->db();
        if (!$db instanceof PDO) {
            Flash::set('error', 'Conexiunea la baza de date nu este disponibilă.');
            header('Location: /login');
            return;
        }
        $this->ensureCustomerSchema($db);

        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        if ($email === '' || $password === '') {
            Flash::set('error', 'Introdu adresa de email și parola.');
            header('Location: /login');
            return;
        }

        $stmt = $db->prepare('SELECT id, password_hash FROM users WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch() ?: null;
        $storedHash = (string) ($user['password_hash'] ?? '');
        if (!is_array($user) || !WordPressPassword::verify($password, $storedHash)) {
            Flash::set('error', 'Datele de autentificare nu sunt corecte.');
            header('Location: /login');
            return;
        }

        // WP-25 (VT-C9): cu confirmarea cerută la înregistrare, un cont creat atunci și neconfirmat încă nu intră; pagina
        // de intrare îi oferă retrimiterea linkului.
        if (\App\Support\ConfirmareEmail::blocheazaLogarea($db, Settings::all($db), (int) ($user['id'] ?? 0))) {
            $_SESSION['confirmare_email_cont'] = (int) ($user['id'] ?? 0);
            Flash::set('error', 'Confirmă întâi adresa de email: ți-am trimis un link când ți-ai făcut contul.');
            header('Location: /login');
            return;
        }
        unset($_SESSION['confirmare_email_cont']);

        if (WordPressPassword::needsUpgradeToBcrypt($storedHash)) {
            $upgrade = $db->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id');
            $upgrade->execute([
                'password_hash' => password_hash($password, PASSWORD_BCRYPT),
                'id' => (int) ($user['id'] ?? 0),
            ]);
        }

        CustomerAuth::login((int) ($user['id'] ?? 0));
        $claimedPoints = $this->claimPendingLoyaltyPointsForUser($db, (int) ($user['id'] ?? 0));
        $successMessage = 'Te-ai autentificat cu succes.';
        if ($claimedPoints > 0) {
            $successMessage .= ' Am adăugat ' . $claimedPoints . ' puncte de fidelitate din comenzile anterioare.';
        }
        Flash::set('success', $successMessage);
        $next = $this->safeRedirectPath((string) ($_POST['next'] ?? ''), '/contul-meu');
        header('Location: ' . $next);
    }

    public function accountLogout(): void
    {
        CustomerAuth::logout();
        Flash::set('success', 'Te-ai delogat cu succes.');
        header('Location: /login');
    }

    /**
     * Data nașterii venită din formular, ca „aaaa-ll-zz" sau șir gol.
     *
     * Formularele trimit ziua, luna și anul separat — calendarul nativ cerea
     * prea mult scroll până la un an de naștere. Rămâne acceptat și un câmp
     * `birth_date` întreg, pentru formularele care încă îl trimit așa.
     * Verificarea propriu-zisă (data există în calendar) se face la apelant.
     */
    private static function dataNasteriiDinPost(): string
    {
        $intreg = trim((string) ($_POST['birth_date'] ?? ''));
        if ($intreg !== '') {
            return $intreg;
        }
        $zi = trim((string) ($_POST['birth_day'] ?? ''));
        $luna = trim((string) ($_POST['birth_month'] ?? ''));
        $an = trim((string) ($_POST['birth_year'] ?? ''));
        if ($zi === '' || $luna === '' || $an === '') {
            return '';
        }
        return sprintf('%04d-%02d-%02d', (int) $an, (int) $luna, (int) $zi);
    }

    public function accountProfileUpdate(): void
    {
        $db = $this->db();
        $userId = CustomerAuth::id();
        if (!$db instanceof PDO || $userId === null || $userId <= 0) {
            Flash::set('error', 'Trebuie să fii autentificat pentru a modifica profilul.');
            header('Location: /login');
            return;
        }
        $this->ensureCustomerSchema($db);

        $firstName = trim((string) ($_POST['first_name'] ?? ''));
        $lastName = trim((string) ($_POST['last_name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $birthDateRaw = self::dataNasteriiDinPost();
        $gender = trim((string) ($_POST['gender'] ?? ''));
        $allowedGenders = ['', 'feminin', 'masculin'];

        if ($firstName === '' || $lastName === '') {
            Flash::set('error', 'Prenumele și numele sunt obligatorii.');
            header('Location: /contul-meu?section=profile');
            return;
        }
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Flash::set('error', 'Adresa de email este invalidă.');
            header('Location: /contul-meu?section=profile');
            return;
        }
        if (!in_array($gender, $allowedGenders, true)) {
            $gender = '';
        }

        $birthDate = null;
        if ($birthDateRaw !== '') {
            // `checkdate`, nu `strtotime`: acesta din urmă acceptă 31 februarie
            // și o mută tăcut pe 3 martie. Cu ziua și luna alese din liste,
            // combinația imposibilă e la un clic distanță.
            $parti = [];
            $validDate = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $birthDateRaw, $parti) === 1
                && checkdate((int) $parti[2], (int) $parti[3], (int) $parti[1]);
            if (!$validDate) {
                Flash::set('error', 'Data nașterii este invalidă.');
                header('Location: /contul-meu?section=profile');
                return;
            }
            $birthDate = $birthDateRaw;
        }

        $existsStmt = $db->prepare('SELECT id FROM users WHERE email = :email AND id <> :id LIMIT 1');
        $existsStmt->execute([
            'email' => $email,
            'id' => $userId,
        ]);
        if ($existsStmt->fetchColumn()) {
            Flash::set('error', 'Adresa de email este folosită deja de alt cont.');
            header('Location: /contul-meu?section=profile');
            return;
        }

        $adresaVeche = $db->prepare('SELECT email FROM users WHERE id = :id');
        $adresaVeche->execute(['id' => $userId]);
        $emailVechi = (string) ($adresaVeche->fetchColumn() ?: '');
        $stmt = $db->prepare(
            'UPDATE users
             SET first_name = :first_name,
                 last_name = :last_name,
                 email = :email,
                 phone = :phone,
                 birth_date = :birth_date,
                 gender = :gender
             WHERE id = :id'
        );
        $stmt->execute([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'phone' => $phone !== '' ? $phone : null,
            'birth_date' => $birthDate,
            'gender' => $gender !== '' ? $gender : null,
            'id' => $userId,
        ]);
        // Revizuirea WP-25 (G-M4): confirmarea era a adresei de dinainte; cea nouă se confirmă din nou.
        \App\Support\ConfirmareEmail::adresaSchimbata($db, $userId, $emailVechi, $email);

        Flash::set('success', 'Profilul a fost actualizat.');
        header('Location: /contul-meu?section=profile');
    }

    public function accountPasswordUpdate(): void
    {
        $db = $this->db();
        $userId = CustomerAuth::id();
        if (!$db instanceof PDO || $userId === null || $userId <= 0) {
            Flash::set('error', 'Trebuie să fii autentificat pentru a schimba parola.');
            header('Location: /login');
            return;
        }
        $this->ensureCustomerSchema($db);

        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $newPasswordConfirm = (string) ($_POST['new_password_confirm'] ?? '');

        if ($currentPassword === '' || $newPassword === '' || $newPasswordConfirm === '') {
            Flash::set('error', 'Completează toate câmpurile pentru schimbarea parolei.');
            header('Location: /contul-meu?section=settings');
            return;
        }
        if (strlen($newPassword) < 8) {
            Flash::set('error', 'Parola nouă trebuie să aibă minimum 8 caractere.');
            header('Location: /contul-meu?section=settings');
            return;
        }
        if ($newPassword !== $newPasswordConfirm) {
            Flash::set('error', 'Confirmarea parolei nu coincide.');
            header('Location: /contul-meu?section=settings');
            return;
        }

        $stmt = $db->prepare('SELECT password_hash FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $userId]);
        $hash = (string) ($stmt->fetchColumn() ?: '');
        if ($hash === '' || !password_verify($currentPassword, $hash)) {
            Flash::set('error', 'Parola curentă nu este corectă.');
            header('Location: /contul-meu?section=settings');
            return;
        }

        $update = $db->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id');
        $update->execute([
            'password_hash' => password_hash($newPassword, PASSWORD_BCRYPT),
            'id' => $userId,
        ]);

        Flash::set('success', 'Parola a fost schimbată cu succes.');
        header('Location: /contul-meu?section=settings');
    }

    public function accountAddressCreate(): void
    {
        $db = $this->db();
        $userId = CustomerAuth::id();
        if (!$db instanceof PDO || $userId === null || $userId <= 0) {
            Flash::set('error', 'Trebuie să fii autentificat pentru a adăuga o adresă.');
            header('Location: /login');
            return;
        }
        $this->ensureCustomerSchema($db);

        $label = trim((string) ($_POST['label'] ?? ''));
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $street = trim((string) ($_POST['street'] ?? $_POST['billing_street'] ?? ''));
        $streetNo = trim((string) ($_POST['street_no'] ?? $_POST['billing_street_no'] ?? ''));
        $address1 = trim((string) ($_POST['address_line1'] ?? ''));
        $address2 = trim((string) ($_POST['address_line2'] ?? ''));
        $city = trim((string) ($_POST['city'] ?? ''));
        $county = trim((string) ($_POST['county'] ?? ''));
        $postcode = trim((string) ($_POST['postcode'] ?? ''));
        $isDefault = isset($_POST['is_default']) ? 1 : 0;

        if ($address1 === '' && $street !== '') {
            $address1 = $street . ($streetNo !== '' ? ' ' . $streetNo : '');
        }
        if ($street === '') {
            $street = $address1;
        }

        if ($fullName === '' || $street === '' || $streetNo === '' || $city === '' || $county === '' || $postcode === '') {
            Flash::set('error', 'Completează toate câmpurile obligatorii pentru adresă.');
            header('Location: /contul-meu?section=addresses');
            return;
        }

        if ($isDefault === 1) {
            $resetDefault = $db->prepare('UPDATE user_addresses SET is_default = 0 WHERE user_id = :user_id');
            $resetDefault->execute(['user_id' => $userId]);
        } else {
            $countStmt = $db->prepare('SELECT COUNT(*) FROM user_addresses WHERE user_id = :user_id');
            $countStmt->execute(['user_id' => $userId]);
            $isDefault = ((int) $countStmt->fetchColumn() === 0) ? 1 : 0;
        }

        try {
            $insert = $db->prepare(
                'INSERT INTO user_addresses (
                    user_id, label, full_name, phone, street, street_no, address_line1, address_line2, city, county, postcode, is_default
                 ) VALUES (
                    :user_id, :label, :full_name, :phone, :street, :street_no, :address_line1, :address_line2, :city, :county, :postcode, :is_default
                 )'
            );
            $insert->execute([
                'user_id' => $userId,
                'label' => $label !== '' ? $label : null,
                'full_name' => $fullName,
                'phone' => $phone !== '' ? $phone : null,
                'street' => $street !== '' ? $street : null,
                'street_no' => $streetNo !== '' ? $streetNo : null,
                'address_line1' => $address1,
                'address_line2' => $address2 !== '' ? $address2 : null,
                'city' => $city,
                'county' => $county,
                'postcode' => $postcode !== '' ? $postcode : null,
                'is_default' => $isDefault,
            ]);
        } catch (Throwable) {
            $insert = $db->prepare(
                'INSERT INTO user_addresses (
                    user_id, label, full_name, phone, address_line1, address_line2, city, county, postcode, is_default
                 ) VALUES (
                    :user_id, :label, :full_name, :phone, :address_line1, :address_line2, :city, :county, :postcode, :is_default
                 )'
            );
            $insert->execute([
                'user_id' => $userId,
                'label' => $label !== '' ? $label : null,
                'full_name' => $fullName,
                'phone' => $phone !== '' ? $phone : null,
                'address_line1' => $address1,
                'address_line2' => $address2 !== '' ? $address2 : null,
                'city' => $city,
                'county' => $county,
                'postcode' => $postcode !== '' ? $postcode : null,
                'is_default' => $isDefault,
            ]);
        }

        Flash::set('success', 'Adresa a fost adăugată.');
        header('Location: /contul-meu?section=addresses');
    }

    public function accountDelete(): void
    {
        $db = $this->db();
        $userId = CustomerAuth::id();
        if (!$db instanceof PDO || $userId === null || $userId <= 0) {
            Flash::set('error', 'Trebuie să fii autentificat pentru a șterge contul.');
            header('Location: /login');
            return;
        }
        $this->ensureCustomerSchema($db);

        if ((string) ($_POST['confirm_delete'] ?? '0') !== '1') {
            Flash::set('error', 'Confirmă ștergerea contului.');
            header('Location: /contul-meu?section=settings');
            return;
        }

        try {
            $db->beginTransaction();
            // Conținutul păstrat al emailurilor trimise adresei contului și al emailurilor comenzilor ei (App\Support\EmailContinut).
            $adresaCont = $db->prepare('SELECT email FROM users WHERE id = :id LIMIT 1');
            $adresaCont->execute(['id' => $userId]);
            \App\Support\EmailContinut::stergePentruAdrese($db, [(string) ($adresaCont->fetchColumn() ?: '')], true);
            $db->prepare('UPDATE orders SET user_id = NULL WHERE user_id = :user_id')
                ->execute(['user_id' => $userId]);
            $db->prepare('DELETE FROM user_addresses WHERE user_id = :user_id')
                ->execute(['user_id' => $userId]);
            $db->prepare('DELETE FROM loyalty_points_transactions WHERE user_id = :user_id')
                ->execute(['user_id' => $userId]);
            // WP-24 (VT-C15): pluginurile își curăță datele contului (documente, abonamente) înaintea ștergerii.
            \App\Support\Hooks::ruleaza('utilizator.sters', $db, [$userId], 'cont');
            $db->prepare('DELETE FROM users WHERE id = :id LIMIT 1')
                ->execute(['id' => $userId]);
            $db->commit();
        } catch (Throwable) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            Flash::set('error', 'Nu am putut șterge contul acum. Încearcă din nou.');
            header('Location: /contul-meu?section=settings');
            return;
        }

        CustomerAuth::logout();
        Flash::set('success', 'Contul a fost șters.');
        header('Location: /register');
    }

    public function passwordResetRequestForm(): void
    {
        View::render('site/account-reset-request', [
            'title' => 'Resetare parolă',
        ]);
    }

    public function passwordResetRequestSend(): void
    {
        $db = $this->db();
        if (!$db instanceof PDO) {
            Flash::set('error', 'Conexiunea la baza de date nu este disponibilă.');
            header('Location: /contul-meu/resetare-parola');
            return;
        }
        $this->ensureCustomerSchema($db);

        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $payload = $this->issuePasswordResetToken($db, $email);
            if (is_array($payload)) {
                $this->sendPasswordResetEmail(
                    $db,
                    (string) $payload['email'],
                    (string) $payload['name'],
                    (string) $payload['token']
                );
            }
        }

        Flash::set('success', 'Dacă adresa există în sistem, am trimis instrucțiuni pentru resetarea parolei.');
        header('Location: /contul-meu/resetare-parola');
    }

    public function passwordResetTokenForm(array $params): void
    {
        $token = trim((string) ($params['token'] ?? ''));
        $db = $this->db();
        if ($token === '' || !$db instanceof PDO) {
            Flash::set('error', 'Link-ul de resetare este invalid.');
            header('Location: /contul-meu/resetare-parola');
            return;
        }
        $this->ensureCustomerSchema($db);

        $reset = $this->findValidPasswordReset($db, $token);
        if (!is_array($reset)) {
            Flash::set('error', 'Link-ul de resetare este invalid sau expirat.');
            header('Location: /contul-meu/resetare-parola');
            return;
        }

        View::render('site/account-reset-password', [
            'title' => 'Setează parolă nouă',
            'token' => $token,
            'email' => (string) ($reset['email'] ?? ''),
        ]);
    }

    public function passwordResetTokenSubmit(array $params): void
    {
        $token = trim((string) ($params['token'] ?? ''));
        $db = $this->db();
        if ($token === '' || !$db instanceof PDO) {
            Flash::set('error', 'Link-ul de resetare este invalid.');
            header('Location: /contul-meu/resetare-parola');
            return;
        }
        $this->ensureCustomerSchema($db);

        $reset = $this->findValidPasswordReset($db, $token);
        if (!is_array($reset)) {
            Flash::set('error', 'Link-ul de resetare este invalid sau expirat.');
            header('Location: /contul-meu/resetare-parola');
            return;
        }

        $password = (string) ($_POST['password'] ?? '');
        $passwordConfirm = (string) ($_POST['password_confirm'] ?? '');
        if (strlen($password) < 8) {
            Flash::set('error', 'Parola trebuie să aibă minimum 8 caractere.');
            header('Location: /contul-meu/resetare-parola/' . urlencode($token));
            return;
        }
        if ($password !== $passwordConfirm) {
            Flash::set('error', 'Parolele nu coincid.');
            header('Location: /contul-meu/resetare-parola/' . urlencode($token));
            return;
        }

        $email = (string) ($reset['email'] ?? '');
        if ($email === '') {
            Flash::set('error', 'Resetarea parolei nu a putut fi finalizată.');
            header('Location: /contul-meu/resetare-parola');
            return;
        }

        $update = $db->prepare('UPDATE users SET password_hash = :password_hash WHERE email = :email');
        $update->execute([
            'password_hash' => password_hash($password, PASSWORD_BCRYPT),
            'email' => $email,
        ]);
        $use = $db->prepare('UPDATE customer_password_resets SET used_at = NOW() WHERE email = :email AND used_at IS NULL');
        $use->execute(['email' => $email]);
        // WP-25 (G-M4): linkul de resetare a venit pe această adresă, deci adresa e dovedită (comenzile fără cont cu ea
        // apar în cont). Revizuirea WP-25: orice altă sesiune a contului (de exemplu a cuiva care își făcuse contul cu
        // adresa altuia) nu mai e logată.
        $contResetat = $db->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $contResetat->execute(['email' => $email]);
        $idResetat = (int) ($contResetat->fetchColumn() ?: 0);
        CustomerAuth::incheieAlteSesiuni($db, $idResetat);
        \App\Support\ConfirmareEmail::marcheazaConfirmat($db, $idResetat, 'resetare', $email);

        CustomerAuth::logout();
        Flash::set('success', 'Parola a fost actualizată. Te poți autentifica acum.');
        header('Location: /login');
    }

    public function contact(): void
    {
        $contactPage = $this->findPublishedPageBySlug('contact');
        if (is_array($contactPage)) {
            $db = $this->db();
            // Cadrul capturat (pasul 6): pagina „contact” a unui site mutat de pe WordPress, din documentul ei capturat.
            if ($this->paginaCapturata($db instanceof PDO ? $db : null, $contactPage)) {
                return;
            }
            $settings = $this->cachedSettings($db);
            View::render('site/custom-page', array_merge([
                'title' => (string) ($contactPage['title'] ?? 'Contact'),
                'page' => $contactPage,
                'mannequinSectionHtml' => $this->renderMannequinSection($db, $settings),
            ], $this->customPageSeoMeta($db instanceof PDO ? $db : null, $contactPage)));
            return;
        }
        // Modul WordPress (wp-compat.json): fără pagina „contact”, adresa e necunoscută, ca pe WordPress (ghicirea, apoi 404),
        // nu formularul de contact al nucleului.
        if (\App\Support\WpCompat::activ()) {
            $this->paginaNegasita();
            return;
        }

        View::render('site/contact', ['title' => 'Contact']);
    }

    public function contactSend(): void
    {
        // Modul WordPress (wp-compat.json): formularul de contact al nucleului nu există pe un site mutat de pe WordPress (ca GET
        // /contact, mai sus), deci nici trimiterea lui: 404. Formularele site-ului sunt cele capturate (App\Support\FormularCapturat,
        // cu nonce-ul, capcana și plafoanele lor); altfel /contact/send, fără ele, ar umple aceeași listă de mesaje.
        if (\App\Support\WpCompat::activ()) {
            $this->paginaNegasita();
            return;
        }
        $db = $this->db();
        if (!$db instanceof PDO) {
            $this->jsonResponse([
                'ok' => false,
                'error' => 'Conexiunea DB nu este disponibilă.',
            ], 500);
            return;
        }
        $this->ensureContactFormsSchema($db);

        $rawPayload = trim((string) file_get_contents('php://input'));
        $payload = json_decode($rawPayload, true);
        if (!is_array($payload)) {
            $this->jsonResponse([
                'ok' => false,
                'error' => 'Date invalide.',
            ], 400);
            return;
        }

        $name = trim((string) ($payload['name'] ?? ''));
        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        $phone = trim((string) ($payload['phone'] ?? ''));
        $subject = trim((string) ($payload['subject'] ?? ''));
        $message = trim((string) ($payload['message'] ?? ''));

        if ($name === '' || $subject === '' || $message === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->jsonResponse([
                'ok' => false,
                'error' => 'Completează corect câmpurile obligatorii.',
            ], 422);
            return;
        }

        $settings = Settings::all($db);
        $destinatari = $this->destinatariFormularContact($settings);
        $safeName = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeEmail = htmlspecialchars($email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safePhone = htmlspecialchars($phone !== '' ? $phone : '-', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeSubject = htmlspecialchars($subject, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeMessage = nl2br(htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        $mailSubject = '[Contact site] ' . $subject;
        $mailHtml = '<h2 style="margin:0 0 12px;">Mesaj nou din formularul de contact</h2>'
            . '<p style="margin:0 0 8px;"><strong>Nume:</strong> ' . $safeName . '</p>'
            . '<p style="margin:0 0 8px;"><strong>Email:</strong> ' . $safeEmail . '</p>'
            . '<p style="margin:0 0 8px;"><strong>Telefon:</strong> ' . $safePhone . '</p>'
            . '<p style="margin:0 0 8px;"><strong>Subiect:</strong> ' . $safeSubject . '</p>'
            . '<hr style="border:none;border-top:1px solid #e2e8f0;margin:12px 0;">'
            . '<div><strong>Mesaj:</strong><br>' . $safeMessage . '</div>';

        try {
            $insert = $db->prepare(
                'INSERT INTO contact_form_messages (name, email, phone, subject, message, status, source_url, ip_address, user_agent, created_at)
                 VALUES (:name, :email, :phone, :subject, :message, "new", :source_url, :ip_address, :user_agent, NOW())'
            );
            $insert->execute([
                'name' => $name,
                'email' => $email,
                'phone' => $phone !== '' ? $phone : null,
                'subject' => $subject,
                'message' => $message,
                'source_url' => trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? ''))) ?: null,
                'ip_address' => \App\Support\IpClient::adresa() ?: null,
                'user_agent' => trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')) ?: null,
            ]);
        } catch (Throwable) {
            // Keep request flow and still attempt email send even if logging fails.
        }

        try {
            // Mesajul pleacă separat către fiecare destinatar: expedierea e
            // reușită dacă ajunge măcar la unul, ca o adresă greșită din
            // setări să nu blocheze restul.
            $trimise = 0;
            $ultimaEroare = null;
            foreach ($destinatari as $destinatar) {
                try {
                    OrderMailer::sendCustom($destinatar, $mailSubject, $mailHtml, $settings, $db, [
                        'email_type' => 'contact_form_notification',
                        'source' => 'contact_form',
                        'trigger' => 'contact_form_submit',
                        'from_email' => $email,
                        'from_name' => $name,
                    ]);
                    $trimise++;
                } catch (Throwable $e) {
                    $ultimaEroare = $e;
                }
            }
            if ($trimise === 0) {
                throw $ultimaEroare ?? new RuntimeException('Niciun destinatar valid pentru formularul de contact.');
            }
        } catch (Throwable) {
            $this->jsonResponse([
                'ok' => false,
                'error' => 'Mesajul nu a putut fi trimis momentan.',
            ], 500);
            return;
        }

        $this->jsonResponse([
            'ok' => true,
            'message' => 'Mesaj trimis cu succes.',
        ]);
    }

    /**
     * Adresele care primesc mesajele din formularul de contact. Se acceptă mai
     * multe, separate prin virgulă, punct-virgulă sau linii noi. Fără setare
     * validă, adresa de contact a site-ului (Brand::emailContact: contact_email,
     * apoi primul administrator general), ca formularul să nu tacă; fără niciuna,
     * mesajul rămâne doar în admin.
     *
     * @return list<string>
     */
    private function destinatariFormularContact(array $settings): array
    {
        // Aceeași regulă și pentru cererile de ofertă (WP-26): App\Support\Brand::destinatariContact.
        return \App\Support\Brand::destinatariContact($this->db(), $settings);
    }

    public function optInSubmit(array $params): void
    {
        $slug = trim((string) ($params['slug'] ?? ''));
        $db = $this->db();
        if ($slug === '' || !$db instanceof PDO) {
            http_response_code(404);
            echo 'Formularul nu există.';
            return;
        }

        NewsletterService::ensureSchema($db);
        $stmt = $db->prepare(
            'SELECT id, name, list_id, button_label, fields_json, success_message, is_active
             FROM newsletter_optin_forms
             WHERE slug = :slug
             LIMIT 1'
        );
        $stmt->execute(['slug' => $slug]);
        $form = $stmt->fetch() ?: null;
        if (!is_array($form) || (int) ($form['is_active'] ?? 0) !== 1) {
            http_response_code(404);
            echo 'Formularul nu există.';
            return;
        }

        $fields = json_decode((string) ($form['fields_json'] ?? '[]'), true);
        if (!is_array($fields)) {
            $fields = [];
        }
        $normalizedFields = [];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $type = trim((string) ($field['type'] ?? ''));
            if (in_array($type, ['__layout', '__meta', '__submit'], true)) {
                continue;
            }
            $name = trim((string) ($field['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $normalizedFields[] = [
                'name' => $name,
                'required' => (int) ($field['required'] ?? 0) === 1,
            ];
        }

        $payload = [];
        foreach ($normalizedFields as $field) {
            $value = trim((string) ($_POST[$field['name']] ?? ''));
            if ($field['required'] && $value === '') {
                $this->respondOptInError('Completează câmpurile obligatorii.');
                return;
            }
            $payload[$field['name']] = $value;
        }

        $email = strtolower(trim((string) ($payload['email'] ?? ($_POST['email'] ?? ''))));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->respondOptInError('Adresa de email este invalidă.');
            return;
        }
        $name = trim((string) ($payload['name'] ?? ($_POST['name'] ?? '')));
        if ($name === '') {
            $name = trim((string) ($payload['full_name'] ?? ''));
        }

        // Dubla confirmare: formularul nu abonează pe nimeni direct. Trimite un
        // email cu link de confirmare; abonatul devine activ doar după clic.
        // Același mesaj pentru adresă nouă, deja abonată sau cu cerere recentă,
        // ca formularul să nu spună nimănui cine e abonat.
        try {
            $rezultat = NewsletterService::cerereAbonare(
                $db,
                (int) ($form['list_id'] ?? 0),
                $email,
                $name,
                // Adresa vizitatorului doar prin IpClient (WP-12b, regulile lui sunt acolo).
                \App\Support\IpClient::adresa(),
                Settings::all($db)
            );
        } catch (RuntimeException $exception) {
            $this->respondOptInError(
                str_contains($exception->getMessage(), 'invalid')
                    ? $exception->getMessage()
                    : 'Nu am putut trimite emailul de confirmare. Încearcă din nou mai târziu.'
            );
            return;
        }
        if (in_array($rezultat['stare'], ['limita_ip', 'limita_globala', 'ocupat'], true)) {
            $this->respondOptInError('Prea multe cereri de abonare acum. Încearcă din nou peste o oră.', 429);
            return;
        }

        $this->respondOptInSuccess(
            'Aproape gata! Ți-am trimis un email la ' . $email . '. Apasă butonul „Confirm abonarea” din el '
            . '(verifică și folderul Spam). Dacă ești deja abonat, nu trebuie să faci nimic.'
        );
    }

    /**
     * Linkul din emailul de confirmare a abonării. GET arată doar o pagină cu
     * butonul „Confirm abonarea” (programele care deschid singure linkurile din
     * emailuri nu pot abona pe nimeni); POST-ul butonului confirmă.
     */
    public function newsletterConfirmare(array $params): void
    {
        $token = trim((string) ($params['token'] ?? ''));
        $db = $this->db();
        if ($token === '' || !$db instanceof PDO) {
            $this->paginaNewsletter('Link invalid', 'Linkul de confirmare nu este valid.', '', '', 404);
            return;
        }
        $estePost = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
        $rezultat = $estePost
            ? NewsletterService::confirmaAbonare($db, $token)
            : NewsletterService::verificaConfirmare($db, $token);
        if ($rezultat['motiv'] === 'deja_activ') {
            $this->paginaNewsletter('Ești abonat', 'Adresa ' . $rezultat['email'] . ' primește deja newsletterul. Nu trebuie să faci nimic.');
            return;
        }
        if (!$rezultat['ok']) {
            $this->paginaNewsletter(
                'Linkul nu mai e valabil',
                $rezultat['motiv'] === 'expirat'
                    ? 'Linkul de confirmare a expirat (e valabil ' . NewsletterService::ZILE_CONFIRMARE . ' de zile). Abonează-te din nou de pe site.'
                    : 'Linkul de confirmare nu este valid.',
                '',
                '',
                $rezultat['motiv'] === 'expirat' ? 410 : 404
            );
            return;
        }
        if ($estePost) {
            $this->paginaNewsletter('Gata, te-ai abonat!', 'De acum primești newsletterul pe adresa ' . $rezultat['email'] . '. Te poți dezabona oricând, din linkul de la finalul fiecărui email.');
            return;
        }
        $this->paginaNewsletter(
            'Confirmi abonarea?',
            'Vei primi newsletterul pe adresa ' . $rezultat['email'] . '.',
            'Confirm abonarea',
            '/newsletter/confirmare/' . rawurlencode($token)
        );
    }

    /**
     * Pagina simplă a fluxurilor publice de newsletter (confirmare abonare,
     * dezabonare): titlu, un rând de text și, la nevoie, un buton care trimite
     * un formular POST. Fără conținut din altă parte, fără scripturi.
     */
    private function paginaNewsletter(string $titlu, string $text, string $buton = '', string $actiune = '', int $cod = 200, string $camp = 'confirmare'): void
    {
        http_response_code($cod);
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex');
        $e = static fn(string $x): string => htmlspecialchars($x, ENT_QUOTES, 'UTF-8');
        // Culorile titlului și ale butonului: tema pachetului (`newsletter.culori`, ca șabloanele de newsletter), altfel neutre.
        $culori = \App\Support\Tema::newsletter()['culori'];
        echo '<!doctype html><html lang="ro"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . $e($titlu) . '</title></head>'
            . '<body style="margin:0;padding:24px;background:#f4f6f8;font-family:Arial,sans-serif;color:#1f2937;">'
            . '<div style="max-width:560px;margin:24px auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;padding:24px;text-align:center;">'
            . '<h1 style="margin:0 0 10px;font-size:26px;color:' . $e($culori['inchisa']) . ';">' . $e($titlu) . '</h1>'
            . '<p style="margin:0' . ($buton !== '' ? ' 0 18px' : '') . ';color:#475569;line-height:1.6;">' . $e($text) . '</p>'
            . ($buton !== ''
                ? '<form method="post" action="' . $e($actiune) . '" style="margin:0;"><input type="hidden" name="' . $e($camp) . '" value="1">'
                    . '<button type="submit" style="padding:12px 22px;border:0;border-radius:8px;background:' . $e($culori['principala']) . ';color:#fff;font-size:16px;font-weight:700;cursor:pointer;">' . $e($buton) . '</button></form>'
                : '')
            . '</div></body></html>';
    }

    /**
     * Linkul „Dezabonează-mă” din email (GET): arată doar pagina cu butonul
     * „Confirm dezabonarea”. Programele care deschid singure linkurile (filtre
     * antivirus, previzualizări) nu mai pot dezabona pe nimeni; dezabonează doar
     * POST-ul butonului sau cel „cu un clic” al clientului de email.
     */
    public function newsletterUnsubscribe(array $params): void
    {
        $token = trim((string) ($params['token'] ?? ''));
        // Fără newsletter pe site, adresa există doar pentru linkurile din newsletterele trimise: altceva primește pagina
        // 404 a site-ului, ca orice adresă a unui plugin pe care site-ul nu-l are.
        $cuNewsletter = \App\Support\Plugins::vizibil('newsletter');
        $db = $this->db();
        if ($token === '' || !$db instanceof PDO) {
            if (!$cuNewsletter) {
                $this->paginaNegasita();
                return;
            }
            $this->paginaNewsletter('Link invalid', 'Linkul de dezabonare nu este valid.', '', '', 400);
            return;
        }
        $rezultat = NewsletterService::verificaDezabonare($db, $token);
        if (!$rezultat['ok']) {
            if (!$cuNewsletter) {
                $this->paginaNegasita();
                return;
            }
            $this->paginaNewsletter('Link invalid', 'Linkul de dezabonare nu este valid sau a expirat.', '', '', 404);
            return;
        }
        if (!empty($rezultat['vechi'])) {
            // Link dintr-un email vechi: semnătura lui se poate falsifica, deci
            // pagina nu dezabonează și nu dă alt link; butonul trimite linkul
            // nou chiar pe adresa abonatului. Aceeași pagină pentru oricine.
            $this->paginaNewsletter(
                'Te dezabonezi de la newsletter?',
                'Linkul ăsta e dintr-un email mai vechi. Ca să fim siguri că ești chiar tu, îți trimitem pe email un link nou de dezabonare.',
                'Trimite-mi linkul de dezabonare pe email',
                '/newsletter/unsubscribe/' . rawurlencode($token),
                200,
                'trimite_link'
            );
            return;
        }
        if ($rezultat['deja']) {
            $this->paginaNewsletter('Ești dezabonat', 'Adresa ' . $rezultat['email'] . ' nu mai primește newslettere de la noi.');
            return;
        }
        $this->paginaNewsletter(
            'Te dezabonezi de la newsletter?',
            'Nu vei mai primi newslettere pe adresa ' . $rezultat['email'] . '.',
            'Confirm dezabonarea',
            '/newsletter/unsubscribe/' . rawurlencode($rezultat['token_nou'])
        );
    }

    /**
     * Dezabonarea „cu un clic” din clientul de email (RFC 8058): Gmail, Yahoo
     * și Apple Mail trimit singure un POST la linkul din antetul
     * List-Unsubscribe, fără să deschidă pagina. Răspunsul e doar un cod.
     * Tot aici ajunge butonul „Confirm dezabonarea” (cu `confirmare=1`), care
     * primește o pagină. Un token semnat doar cu cheia veche e refuzat: emailurile
     * vechi n-aveau antetul List-Unsubscribe, deci nu există POST-uri vechi legitime.
     */
    public function newsletterUnsubscribeOneClick(array $params): void
    {
        $token = trim((string) ($params['token'] ?? ''));
        $db = $this->db();
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex');
        if ($token === '' || !$db instanceof PDO) {
            http_response_code($token === '' ? 400 : 500);
            echo 'Eroare';
            return;
        }
        NewsletterService::ensureSchema($db);
        if ((string) ($_POST['trimite_link'] ?? '') === '1') {
            // Butonul de pe pagina unui link vechi: linkul nou pleacă doar pe
            // adresa abonatului. Răspunsul e mereu același.
            $stare = NewsletterService::trimiteLinkDezabonare($db, $token, \App\Support\IpClient::adresa(), Settings::all($db));
            if ($stare === 'gata') {
                $this->paginaNewsletter(
                    'Verifică-ți emailul',
                    'Dacă adresa e abonată la newsletter, i-am trimis un email cu linkul de dezabonare. Apasă butonul din el. (Cel mult un email pe zi.)'
                );
            } elseif ($stare === 'limita_ip') {
                $this->paginaNewsletter('Prea multe cereri', 'Au fost prea multe cereri de pe această conexiune. Încearcă din nou peste o oră.', '', '', 429);
            } else {
                // Emailul chiar n-a plecat: o spunem, ca omul să nu aștepte degeaba.
                $this->paginaNewsletter(
                    'Nu am putut trimite emailul',
                    'Emailul cu linkul de dezabonare nu a putut fi trimis acum. Încearcă din nou peste câteva minute sau scrie-ne și te dezabonăm noi.',
                    '',
                    '',
                    503
                );
            }
            return;
        }
        $result = NewsletterService::unsubscribeByToken($db, $token);
        if (!empty($result['confirmare'])) {
            http_response_code(403);
            echo 'Link vechi: deschide linkul din email și confirmă dezabonarea.';
            return;
        }
        if (!$result['ok'] && !\App\Support\Plugins::vizibil('newsletter')) {
            // Ca la GET: fără newsletter pe site, doar linkurile din newsletterele trimise au un răspuns al lor.
            $this->paginaNegasita();
            return;
        }
        if (!$result['ok']) {
            http_response_code(404);
            echo 'Link invalid';
            return;
        }
        if ((string) ($_POST['confirmare'] ?? '') === '1') {
            $this->paginaNewsletter('Te-ai dezabonat cu succes.', 'Nu vei mai primi newslettere de la noi pe adresa ' . (string) ($result['email'] ?? '') . '.');
            return;
        }
        echo 'Dezabonat';
    }

    /** GET /newsletter/numaratoare/{parametri}.{semnatura}.gif: imaginea blocului „Countdown” (de obicei o ia public/index.php). */
    public function newsletterNumaratoare(array $params): void
    {
        \App\Support\NumaratoareEmail::raspunde((string) ($params['imagine'] ?? ''), strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD');
    }

    public function newsletterTrackOpen(array $params): void
    {
        $campaignId  = (int) ($params['campaignId'] ?? 0);
        $subscriberId = (int) ($params['subscriberId'] ?? 0);
        $token       = trim((string) ($params['token'] ?? ''));

        $db = $this->db();
        $gif = '';
        if ($db instanceof \PDO && $campaignId > 0 && $subscriberId > 0 && $token !== '') {
            $gif = NewsletterService::handleOpenTrack($db, $campaignId, $subscriberId, $token);
        } else {
            $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        }

        header('Content-Type: image/gif');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
        echo $gif;
    }

    public function newsletterTrackClick(array $params): void
    {
        $campaignId  = (int) ($params['campaignId'] ?? 0);
        $subscriberId = (int) ($params['subscriberId'] ?? 0);
        $token       = trim((string) ($params['token'] ?? ''));
        // Adresa brută, exact cum a fost semnată; spațiile se curăță doar după
        // verificare (un link vechi cu spațiu la capăt rămâne valabil).
        $urlBrut     = (string) ($_GET['url'] ?? '');
        $destUrl     = trim($urlBrut);

        // Fără o adresă semnată de noi, linkul duce doar la prima pagină a site-ului.
        $fallback = \App\Support\AppUrl::absolut('/');
        if ($fallback === '') {
            $fallback = '/';
        }
        // Doar un link semnat de noi duce mai departe (și numără clicul); semnătura se verifică întâi pe adresa brută,
        // exact cum a fost semnată, apoi pe cea fără spații la capete.
        $db = $this->db();
        $clic = null;
        if ($destUrl !== '' && $db instanceof \PDO && $campaignId > 0 && $subscriberId > 0 && $token !== '') {
            $clic = NewsletterService::clicUrmarit($db, $campaignId, $subscriberId, $token, $urlBrut);
            if ($clic === null && $urlBrut !== $destUrl) {
                $clic = NewsletterService::clicUrmarit($db, $campaignId, $subscriberId, $token, $destUrl);
            }
        }
        $destinatie = $clic['destinatie'] ?? null;
        if ($destinatie === null) {
            // Un link care nu e dintr-un newsletter trimis: fără newsletter pe site, adresa nu există.
            if (!\App\Support\Plugins::vizibil('newsletter')) {
                $this->paginaNegasita();
                return;
            }
            header('Location: ' . $fallback);
            return;
        }
        $destUrl = trim($destinatie);

        // Atribuirea comenzilor la campanie: un cookie de statistici, doar cu acordul pentru ele (bannerul de cookie-uri), și doar
        // pentru un clic urmărit: pe un site mutat de pe MailPoet, cine a refuzat urmărirea nu-l primește (NewsletterService::clicUrmarit,
        // E-LEG-01); pe celelalte site-uri clicul e mereu urmărit.
        if ($campaignId > 0 && ($clic['urmarit'] ?? true) && \App\Support\CookieConsent::permite('statistici')) {
            setcookie('nl_cid', (string) $campaignId, [
                'expires'  => time() + 7 * 86400,
                'path'     => '/',
                'samesite' => 'Lax',
                'httponly' => false,
            ]);
        }

        // Un link relativ din newsletter („/produs/x”) duce în site; altceva decât http(s), la prima pagină.
        if (preg_match('#^/(?![/\\\\])#', $destUrl) === 1) {
            $destUrl = \App\Support\AppUrl::absolut($destUrl);
        } elseif (!in_array(parse_url($destUrl, PHP_URL_SCHEME), ['http', 'https'], true)) {
            $destUrl = $fallback;
        }

        header('Location: ' . $destUrl);
    }

    /**
     * Pagina 404 a site-ului pentru adresele pluginurilor pe care site-ul nu
     * le are (o cheamă GardaPluginuri). Aceeași pagină ca pentru o adresă
     * inexistentă: pagina „404” din admin, dacă e publicată, altfel cea din cod.
     * Fără căutarea „poate e un produs vechi”: adresa e a unui plugin, nu a unui produs.
     */
    /**
     * WP-24 (VT-X2): poarta unei pagini (sau a paginii de start) doar pentru membri (App\Support\AccesMembri). True dacă a
     * răspuns deja: 404 fără pluginul `membri`, nota „acces restricționat” (403) pentru cine nu e membru activ.
     */
    private function poartaMembri(?PDO $db, array $pagina): bool
    {
        $decizie = \App\Support\AccesMembri::decizie($db, $pagina);
        if ($decizie === \App\Support\AccesMembri::NEGASIT) {
            $this->paginaNegasita();
            return true;
        }
        if ($decizie === \App\Support\AccesMembri::NOTA) {
            $this->notaMembri($db, (string) ($pagina['title'] ?? ''));
            return true;
        }
        return false;
    }

    /** Nota „acces restricționat”: 403, noindex, nofollow, fără cache (pluginul `membri` o poate da prin `continut.nota`). */
    private function notaMembri(?PDO $db, string $titluContinut): void
    {
        http_response_code(403);
        header('Cache-Control: no-store, private');
        View::render('site/custom-page', [
            'title' => \App\Support\AccesMembri::titluNota($db),
            'page' => [
                'html_content' => \App\Support\AccesMembri::nota($db, $titluContinut),
                'css_content' => '',
                'js_content' => '',
            ],
            'mannequinSectionHtml' => '',
            'metaRobots' => 'noindex, nofollow',
        ]);
    }

    public function paginaNegasita(): void
    {
        $db = $this->db();
        // Modul WordPress (wp-compat.json): atașamentul de la această adresă (301 la fișier) sau pagina ghicită (301), ca
        // WordPress înaintea paginii 404 (App\Support\WpCompat::raspundeNegasit). Fără fișier nu face nimic.
        if (\App\Support\WpCompat::raspundeNegasit($db instanceof PDO ? $db : null, (string) ($_SERVER['REQUEST_URI'] ?? '/'))) {
            return;
        }
        // Pista B5: arhiva unui autor al blogului (`/author/<slug>/`, pe care captura n-o are) → 301 la lista blogului, și pentru autorii
        // adăugați în panou după import (cei importați au redirecționarea importului).
        if ($db instanceof PDO && \App\Support\Tema::cadru() === 'capturat'
            && ($tintaAutor = \App\Support\BlogCapturat\ArticoleNoi::arhivaAutorului($db, (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? ''))) !== null) {
            header('Location: ' . $tintaAutor, true, 301);
            return;
        }
        // Cadrul capturat (pasul 6): 404-ul capturat al site-ului (cu antetele lui), înaintea celui al nucleului.
        if ($db instanceof PDO && \App\Support\Tema::cadru() === 'capturat'
            && $this->documentCapturat($db, \App\Support\CadruCapturat::document($db, cheie: '404'), 404)) {
            return;
        }
        $notFoundPage = null;
        if ($db instanceof PDO) {
            $this->ensureOptionalPageSchema($db);
            $notFoundPage = $this->findPublishedPageBySlug('404');
        }
        if (!$db instanceof PDO || !is_array($notFoundPage)) {
            $this->renderPagina404(
                'Pagina nu a fost găsită',
                \App\Support\Plugins::vizibil('catalog')
                    ? 'Este posibil ca linkul să fie vechi. Caută produsul dorit sau vezi tot magazinul.'
                    : 'Este posibil ca linkul să fie vechi.',
                $db instanceof PDO ? $db : null
            );
            return;
        }
        http_response_code(404);
        View::render('site/custom-page', array_merge([
            'title' => (string) ($notFoundPage['title'] ?? 'Pagina nu a fost găsită'),
            'page' => $notFoundPage,
            'mannequinSectionHtml' => $this->renderMannequinSection($db, $this->cachedSettings($db)),
            'shopCatalogHtml' => '',
            'blogPostsHtml' => '',
            'cartFormHtml' => '',
            'checkoutFormHtml' => '',
            'accountSectionHtml' => '',
            'productReviewFormHtml' => '',
            'gdprAgreementsFormHtml' => '',
            'checkoutSuccessOrderInfoHtml' => '',
        ], $this->customPageSeoMeta($db, $notFoundPage)));
    }

    public function customPage(array $params): void
    {
        $slug = trim((string) ($params['slug'] ?? ''));
        if ($slug === '') {
            $this->renderPagina404('Pagina nu a fost găsită', 'Linkul accesat nu există.');
            return;
        }

        $db = $this->db();
        if (!$db instanceof PDO) {
            $this->renderPagina404('Pagina nu a fost găsită', 'Linkul accesat nu există.');
            return;
        }
        $this->ensureOptionalPageSchema($db);

        // Cadrul capturat (pasul 6): un card embed, o arhivă sau un articol capturat, după calea cererii (nu sunt pagini în `pages`).
        if (\App\Support\Tema::cadru() === 'capturat') {
            $docCale = \App\Support\CadruCapturat::document($db, cale: (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/'));
            $seoDoc = null;
            $faraCache = false;
            if (($docCale['tip'] ?? '') === 'articol') {
                // Pista B: pagina unui articol importat, doar cu blogul pe site și cât articolul e publicat (altfel 404, ca WordPress),
                // cu SEO-ul lui din panou; un articol doar pentru membri: ca pe blogul CMS-ului (nota pentru cine nu e membru activ,
                // pagina fără cache pentru cine e).
                $articol = \App\Support\Plugins::vizibil('blog') ? \App\Support\BlogCapturat\Articole::dinDocument($db, (string) $docCale['cheie']) : null;
                if ($articol !== null && \App\Support\AccesMembri::restrictionat($articol)) {
                    $acces = \App\Support\AccesMembri::decizie($db, $articol);
                    if ($acces === \App\Support\AccesMembri::NOTA) {
                        $this->notaMembri($db, (string) ($articol['title'] ?? ''));
                        return;
                    }
                    $articol = $acces === \App\Support\AccesMembri::NEGASIT ? null : $articol;
                    $faraCache = true;
                }
                $seoDoc = $articol !== null ? \App\Support\CadruCapturat::seoArticol($db, (int) $articol['id']) : null;
                $docCale = $articol !== null ? $docCale : null;
            }
            // Pista B: arhiva capturată a unei categorii de articole (cu lista ei), doar cât blogul e pe site și categoria există.
            if (($docCale['tip'] ?? '') === 'arhiva' && !\App\Support\BlogCapturat\Liste::documentViu($db, $docCale)) {
                $docCale = null;
            }
            // Pista B5: arhiva unei categorii fără arhivă capturată (nouă din panou, ori necapturată), în documentul-șablon al
            // categoriilor, cât categoria există și e activă.
            $caleCat = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
            if ($docCale === null && \App\Support\Plugins::vizibil('blog') && \App\Support\CadruCapturat\Regiuni::caleCategorie($caleCat)
                && \App\Support\CadruCapturat\Regiuni::paginaListei($caleCat) === null) {
                $categoriaNoua = \App\Support\BlogCapturat\CategoriiNoi::categoria($db, \App\Support\BlogCapturat\Liste::dinCale($db, $caleCat));
                $sablonCat = $categoriaNoua !== null ? \App\Support\BlogCapturat\CategoriiNoi::sablon($db) : null;
                if ($sablonCat !== null && $categoriaNoua !== null
                    && $this->documentCapturat($db, $sablonCat, 200, 0, [], false, \App\Support\BlogCapturat\CategoriiNoi::cerere($db, $sablonCat, $categoriaNoua))) {
                    return;
                }
            }
            if ($this->documentCapturat($db, $docCale, 200, 0, $seoDoc, $faraCache)) {
                return;
            }
        }
        $page = $this->findPublishedPageBySlug($slug);
        // Modul WordPress (wp-compat.json, App\Support\WpCompat): pagina găsită de colația bazei e cea cerută doar dacă
        // diferă cel mult literele mari ASCII (fără diacritice tăiate, fără `Ș` = `ș`), iar pagina „404” nu are adresă.
        $modWp = \App\Support\WpCompat::activ();
        if ($modWp && $page !== null && (!\App\Support\WpCompat::acelasiSlug($slug, (string) ($page['slug'] ?? ''))
            || trim((string) ($page['slug'] ?? ''), '/') === '404')) {
            $page = null;
        }
        // Pista B5: un articol scris în panou, la `/<slug>/` (după paginile site-ului, care au întâietate), în documentul-șablon al
        // articolelor, cât blogul e pe site; unul doar pentru membri, ca pe blogul CMS-ului.
        if ($page === null && \App\Support\Tema::cadru() === 'capturat' && \App\Support\Plugins::vizibil('blog')) {
            $articolNou = \App\Support\BlogCapturat\ArticoleNoi::dupaCale($db, (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/'));
            $sablonArticol = $articolNou !== null ? \App\Support\BlogCapturat\ArticoleNoi::sablon($db) : null;
            $articolNou = $sablonArticol !== null ? $articolNou : null;
            $faraCacheNou = false;
            if ($articolNou !== null && \App\Support\AccesMembri::restrictionat($articolNou)) {
                $acces = \App\Support\AccesMembri::decizie($db, $articolNou);
                if ($acces === \App\Support\AccesMembri::NOTA) {
                    $this->notaMembri($db, (string) ($articolNou['title'] ?? ''));
                    return;
                }
                $articolNou = $acces === \App\Support\AccesMembri::NEGASIT ? null : $articolNou;
                $faraCacheNou = true;
            }
            if ($articolNou !== null && $sablonArticol !== null) {
                $valoriNou = \App\Support\BlogCapturat\ArticoleNoi::cerere($db, $sablonArticol, $articolNou);
                if ($this->documentCapturat($db, $sablonArticol, 200, 0, $valoriNou['seo'], $faraCacheNou, ['articol' => $valoriNou['articol']])) {
                    return;
                }
            }
        }

        // Pagina e a unui plugin pe care site-ul nu-l are? Garda routerului o oprește
        // după adresă; aici o oprim și după slug-ul din bază (baza găsește pagina și
        // când adresa e scrisă cu alte litere sau fără diacritice).
        if ($page !== null) {
            $proprietarPagina = \App\Support\Plugins::proprietarPagina((string) ($page['slug'] ?? ''));
            if ($proprietarPagina !== null && !\App\Support\Plugins::vizibil($proprietarPagina)) {
                $this->paginaNegasita();
                return;
            }
            // WP-24 (VT-X2): pagina doar pentru membri.
            if ($this->poartaMembri($db, $page)) {
                return;
            }
        }

        // Aceeași pagină scrisă altfel (litere mari): 301 la adresa ei. În modul WordPress cu `majuscule` "200": 200, ca
        // WordPress, cu canonicalul cu litere mici (Seo::rezolva).
        $slugSalvat = is_array($page) ? (string) ($page['slug'] ?? '') : '';
        if ($slugSalvat !== '' && $slugSalvat !== $slug && !($modWp && \App\Support\WpCompat::majuscule200())) {
            $caleCorecta = '/' . implode('/', array_map('rawurlencode', explode('/', $slugSalvat)));
            $queryCorect = null;
            if ($slugSalvat === 'magazin') {
                // /Magazin?category=X: direct la /categorie/{slug}, într-un singur
                // salt (nu prin /magazin?category=X), după aceeași regulă ca shop().
                $tinta = \App\Support\LinkuriCategorii::tintaPentruMagazin(
                    $db,
                    (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY) ?? '')
                );
                if ($tinta !== null) {
                    $caleCorecta = $tinta['cale'];
                    $queryCorect = $tinta['query'];
                }
            }
            if (\App\Support\SeoRedirects::redirectCanonic($caleCorecta, $queryCorect)) {
                return;
            }
        }
        // WP-39 (OD-24, GR): pe pagina catalogului din constructor (catalog_pagina, de exemplu /produse), ?categorie=x
        // (sau ?category=x) e pagina categoriei: 301 la /categorie/{slug}, cu sortarea și parametrii de reclamă păstrați,
        // după aceeași regulă ca /magazin (LinkuriCategorii). /magazin însuși nu trece pe aici (ruta lui e shop()).
        if ($slugSalvat !== '' && $slugSalvat !== 'magazin' && \App\Support\Plugins::vizibil('catalog')
            && '/' . $slugSalvat === \App\Support\Catalog::url($this->cachedSettings($db))) {
            $tintaCatalog = \App\Support\LinkuriCategorii::tintaPentruMagazin(
                $db,
                (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY) ?? '')
            );
            if ($tintaCatalog !== null && \App\Support\SeoRedirects::redirectCanonic($tintaCatalog['cale'], $tintaCatalog['query'])) {
                return;
            }
        }

        if ($page === null) {
            // Modul WordPress: atașamentul de la adresă, ghicirea, apoi 404 (paginaNegasita); fără potrivirile aproximative.
            // Cadrul capturat: tot acolo, la 404-ul capturat.
            if ($modWp || \App\Support\Tema::cadru() === 'capturat') {
                $this->paginaNegasita();
                return;
            }
            $notFoundPage = $this->findPublishedPageBySlug('404');
            if (!is_array($notFoundPage)) {
                // Poate fi un link vechi către un produs, fără /produs/ în față
                // (doar cu catalogul pe site: altfel /produs/… dă oricum 404).
                $potrivit = \App\Support\Plugins::vizibil('catalog') ? $this->gasesteProdusDupaSlugAproximativ($db, $slug) : null;
                if ($potrivit !== null && trim((string) ($potrivit['slug'] ?? '')) !== '') {
                    header('Location: /produs/' . rawurlencode((string) $potrivit['slug']), true, 301);
                    return;
                }
                $this->renderPagina404(
                    'Pagina nu a fost găsită',
                    \App\Support\Plugins::vizibil('catalog')
                        ? 'Este posibil ca linkul să fie vechi. Caută produsul dorit sau vezi tot magazinul.'
                        : 'Este posibil ca linkul să fie vechi.',
                    $db
                );
                return;
            }
            http_response_code(404);
            View::render('site/custom-page', array_merge([
                'title' => (string) ($notFoundPage['title'] ?? 'Pagina nu a fost găsită'),
                'page' => $notFoundPage,
                'mannequinSectionHtml' => $this->renderMannequinSection($db, $this->cachedSettings($db)),
                'shopCatalogHtml' => '',
                'blogPostsHtml' => '',
                'cartFormHtml' => '',
                'checkoutFormHtml' => '',
                'accountSectionHtml' => '',
                'productReviewFormHtml' => '',
                'gdprAgreementsFormHtml' => '',
                'checkoutSuccessOrderInfoHtml' => '',
            ], $this->customPageSeoMeta($db, $notFoundPage)));
            return;
        }

        // Cadrul capturat (pasul 6): pagina din documentul ei capturat (bucățile, fragmentele, jetoanele), nu din layout.php.
        if ($this->paginaCapturata($db, $page)) {
            return;
        }
        $settings = $this->cachedSettings($db);
        // WP-19 (GR-09): pagina catalogului, alta decât „magazin” (catalog_pagina, de exemplu „produse”), se afișează
        // exact ca /magazin: lista, filtrul categoriei din adresă, SEO-ul listei și căutarea (noindex).
        $paginaCatalog = \App\Support\Catalog::pagina($settings);
        if ($paginaCatalog !== 'magazin' && mb_strtolower($slugSalvat !== '' ? $slugSalvat : $slug) === $paginaCatalog
            && \App\Support\Plugins::vizibil('catalog')) {
            $this->randeazaMagazin($this->requestCategoryFilter(), '', \App\Support\SeoIndexare::pentruMagazin($_GET));
            return;
        }
        $checkoutFormHtml = '';
        $cartFormHtml = '';
        $accountSectionHtml = '';
        $productReviewFormHtml = '';
        $gdprAgreementsFormHtml = '';
        // Tokenurile pluginurilor pe care site-ul nu le are (coș, checkout, cont,
        // recenzii, acorduri GDPR…) nici nu se mai calculează.
        $page['html_content'] = \App\Support\Plugins::curataTokenuri((string) ($page['html_content'] ?? ''));
        $pageHtmlContent = (string) $page['html_content'];
        if (str_contains($pageHtmlContent, self::CART_FORM_TOKEN)) {
            $cartState = $this->buildCartRenderState($db);
            $cartFormHtml = $this->renderCartSection(
                $cartState['summary'],
                $cartState['quantity_ui'],
                (bool) ($cartState['is_logged_in'] ?? false)
            );
        }
        if (str_contains($pageHtmlContent, self::CHECKOUT_FORM_TOKEN)) {
            $checkoutState = $this->buildCheckoutRenderState($db);
            $checkoutFormHtml = $this->renderCheckoutSection(
                $checkoutState['summary'],
                $checkoutState['values'],
                $checkoutState['fan_counties'],
                (bool) ($checkoutState['is_logged_in'] ?? false)
            );
        }
        if ($slug === 'contul-meu' && str_contains($pageHtmlContent, self::ACCOUNT_SECTION_TOKEN)) {
            $accountState = $this->buildAccountSectionState($db);
            if (!(bool) ($accountState['is_logged_in'] ?? false)) {
                $redirectTo = '/login?next=' . rawurlencode('/contul-meu');
                header('Location: ' . $redirectTo);
                return;
            }
            $accountSectionHtml = $this->renderAccountSection($accountState);
        }
        if (str_contains($pageHtmlContent, self::PRODUCT_REVIEW_FORM_TOKEN)) {
            $selectedProductId = (int) ($_GET['review_product_id'] ?? $_GET['product_id'] ?? 0);
            $productReviewFormHtml = $this->renderPublicProductReviewFormSection(
                $db,
                $selectedProductId > 0 ? $selectedProductId : null
            );
        }
        if (str_contains($pageHtmlContent, self::GDPR_AGREEMENTS_FORM_TOKEN)) {
            $gdprAgreementsFormHtml = $this->renderGdprAgreementFormSection();
        }
        // WP-19: {{products_by_template:…}} (C14e) și {{produse_serviciu}} (GR-17), calculate doar când pagina le are.
        $page['html_content'] = $this->inlocuiesteProduseDupaSablon($db, (string) $page['html_content']);
        $page['html_content'] = $this->inlocuiesteProduse($db, (string) $page['html_content']);
        if (str_contains((string) $page['html_content'], '{{produse_serviciu}}')) {
            $page['html_content'] = str_replace('{{produse_serviciu}}', $this->renderProduseServiciuSection($db, $slug),
                (string) $page['html_content']);
        }
        // {{shop_catalog|design=…}} pe pagina catalogului (DesignuriProduse); fără opțiuni, catalogul de azi.
        $optiuniCatalog = $slug === $paginaCatalog ? $this->optiuniCatalogDinPagina($page) : [];
        $nimic = null;
        $checkoutSuccessOrderInfoHtml = '';
        if ($slug === 'checkout/succes' && str_contains($pageHtmlContent, self::CHECKOUT_SUCCESS_ORDER_INFO_TOKEN)) {
            $orderNumber = trim((string) ($_GET['order_number'] ?? ''));
            // Al doilea parametru e totalul comenzii (float), nu starea: cu starea
            // (text) pagina cădea cu eroare 500 la deschiderea directă a /checkout/succes.
            $checkoutSuccessOrderInfoHtml = $this->renderCheckoutSuccessOrderInfoSection($orderNumber);
        }
        View::render('site/custom-page', array_merge([
            'title' => (string) $page['title'],
            'page' => $page,
            'mannequinSectionHtml' => $this->renderMannequinSection($db, $settings),
            'shopCatalogHtml' => $slug === $paginaCatalog ? $this->renderShopCatalogSection($db, $this->requestCategoryFilter(), null, '/magazin', $nimic,
                $optiuniCatalog) : '',
            'blogPostsHtml' => $slug === 'blog' ? $this->renderBlogPostsSection($db, \App\Support\SeoIndexare::titluBlogCaH1($pageHtmlContent)) : '',
            'cartFormHtml' => $cartFormHtml,
            'checkoutFormHtml' => $checkoutFormHtml,
            'accountSectionHtml' => $accountSectionHtml,
            'productReviewFormHtml' => $productReviewFormHtml,
            'gdprAgreementsFormHtml' => $gdprAgreementsFormHtml,
            'checkoutSuccessOrderInfoHtml' => $checkoutSuccessOrderInfoHtml,
            // A11: titlul paginii ca H1 când textul n-are (nu pe coș, comandă, cont, login).
            'h1Implicit' => \App\Support\SeoIndexare::h1PentruPagina((string) $page['title'], $slug, $pageHtmlContent),
        ], $this->seoPagina($db, $page, $slug)));
    }

    /**
     * SEO-ul unei pagini din constructor: cel scris în editor; fără descriere
     * scrisă, primul paragraf al paginii. Paginile de sistem (coș, comandă,
     * cont, login) și cele blocate în robots.txt rămân exact ca înainte.
     */
    private function seoPagina(PDO $db, array $page, string $slug): array
    {
        $seo = $this->customPageSeoMeta($db, $page);
        // Modul WordPress (wp-compat.json): canonicalul paginii găsite e adresa slug-ului ei din bază (ca AIOSEO din post_name),
        // nu a căii cerute. O cerere mai largă decât slug-ul (un spațiu tăiat de trim, un „/" codat %2f) găsește tot pagina, dar
        // n-ar mai primi un canonical pe care WordPress nu l-ar scrie niciodată (SPEC-R2-04). Un canonical scris pentru pagină
        // (seo_pages.canonical_url) are întâietate, ca până acum. Baza e aceeași ca a celorlalte canonicaluri (Seo::rezolva,
        // din views/layout.php: APP_URL sau schema și gazda cererii), nu doar gazda https a redirecționărilor.
        if (\App\Support\WpCompat::activ() && trim((string) ($seo['metaCanonicalUrl'] ?? '')) === '') {
            $seo['metaCanonicalUrl'] = $this->appUrl() . \App\Support\WpCompat::adresaPagina((string) ($page['slug'] ?? ''));
        }
        $slugMic = mb_strtolower(trim($slug, '/'));
        if (!\App\Support\SeoMeta::activ()
            || trim((string) ($seo['metaDescription'] ?? '')) !== ''
            || in_array($slugMic, \App\Support\Sitemap::PAGINI_SISTEM, true)
            || str_contains($slugMic, '/')
            || \App\Support\Robots::blocheaza('/' . $slugMic)) {
            return $seo;
        }
        $descriere = \App\Support\SeoMeta::descrierePagina((string) ($page['html_content'] ?? ''));
        if ($descriere !== '') {
            $seo['metaDescription'] = $descriere;
        }
        return $seo;
    }

    /**
     * Punctele FANbox dintr-un județ, pentru selecția din checkout.
     *
     * Lista vine din nomenclatorul importat local, nu din API-ul FAN: nu
     * există un endpoint public cu lockerele, iar o cerere externă la fiecare
     * pas din checkout ar fi oricum un punct de cădere în plus.
     */
    public function fanLockersApi(): void
    {
        // Lista de lockere e informație publică de la FAN; nu o închidem după
        // bifa magazinului. Altfel administratorul nu putea schimba destinația
        // unei comenzi cât timp bifa era oprită, iar mesajul spunea „niciun
        // punct în acest județ" — ceea ce e altceva decât „opțiunea e oprită".
        $db = $this->db();
        $judet = trim((string) ($_GET['county'] ?? ''));
        $localitate = trim((string) ($_GET['locality'] ?? ''));
        // Se întorc toate punctele din județ, cu cele din localitatea clientului
        // primele — nu doar acelea, ca să rămână vizibile alternativele.
        $puncte = \App\Support\FanLockers::pentruJudet($db, $judet, $localitate);

        $this->jsonResponse([
            'ok' => true,
            'items' => array_map(static fn (array $p): array => [
                'id' => $p['id'],
                'name' => $p['name'],
                'locality' => $p['locality'],
                'address' => $p['address'],
                'lat' => $p['lat'] ?? null,
                'lng' => $p['lng'] ?? null,
                'label' => trim($p['locality'] . ' — ' . $p['name'] . ($p['address'] !== '' ? ', ' . $p['address'] : '')),
            ], $puncte),
        ], 200);
    }

    public function fanLocalitiesApi(): void
    {
        $db = $this->db();
        if (!$db instanceof PDO) {
            $this->jsonResponse([
                'ok' => false,
                'items' => [],
            ], 503);
            return;
        }

        $this->ensureFanLocalitiesSchema($db);
        $county = trim((string) ($_GET['county'] ?? ''));
        $query = trim((string) ($_GET['q'] ?? ''));
        $limit = max(5, min(30, (int) ($_GET['limit'] ?? 20)));
        $countyNorm = $this->normalizeFanLocalityToken($county);
        $queryNorm = $this->normalizeFanLocalityToken($query);

        $sql = 'SELECT locality, county
                FROM fan_localities
                WHERE (:county_norm = "" OR county_norm = :county_norm)
                  AND (:query_norm = "" OR locality_norm LIKE :query_like)
                ORDER BY locality ASC
                LIMIT :limit';
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':county_norm', $countyNorm, PDO::PARAM_STR);
        $stmt->bindValue(':query_norm', $queryNorm, PDO::PARAM_STR);
        $stmt->bindValue(':query_like', $queryNorm . '%', PDO::PARAM_STR);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll() ?: [];

        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $locality = trim((string) ($row['locality'] ?? ''));
            $rowCounty = trim((string) ($row['county'] ?? ''));
            if ($locality === '' || $rowCounty === '') {
                continue;
            }
            $items[] = [
                'locality' => $locality,
                'county' => $rowCounty,
            ];
        }

        if ($countyNorm === 'bucuresti') {
            $queryMatchesSector = $queryNorm === ''
                || str_contains($queryNorm, 'bucuresti')
                || str_contains($queryNorm, 'sector')
                || preg_match('/\b[1-6]\b/', $queryNorm) === 1;
            if ($queryMatchesSector) {
                for ($sector = 1; $sector <= 6; $sector++) {
                    $label = 'Sector ' . $sector;
                    $normalized = $this->normalizeFanLocalityToken($label);
                    if ($queryNorm !== '' && !str_contains($normalized, $queryNorm) && !str_contains('bucuresti', $queryNorm)) {
                        continue;
                    }
                    $items[] = [
                        'locality' => $label,
                        'county' => 'Bucuresti',
                    ];
                }
            }
        }

        $deduplicated = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $locality = trim((string) ($item['locality'] ?? ''));
            $itemCounty = trim((string) ($item['county'] ?? ''));
            if ($locality === '' || $itemCounty === '') {
                continue;
            }
            $key = $this->normalizeFanLocalityToken($itemCounty) . '|' . $this->normalizeFanLocalityToken($locality);
            if ($key === '') {
                continue;
            }
            $deduplicated[$key] = [
                'locality' => $locality,
                'county' => $itemCounty,
            ];
        }
        $items = array_values($deduplicated);
        usort($items, static function (array $a, array $b): int {
            return strcmp((string) ($a['locality'] ?? ''), (string) ($b['locality'] ?? ''));
        });
        if (count($items) > $limit) {
            $items = array_slice($items, 0, $limit);
        }

        $this->jsonResponse([
            'ok' => true,
            'items' => $items,
            'count' => count($items),
        ]);
    }

    public function checkoutShippingQuoteApi(): void
    {
        $payload = $this->requestPayload();
        $payload['billing_county'] = trim((string) ($payload['billing_county'] ?? $_GET['billing_county'] ?? ''));
        $payload['billing_city'] = trim((string) ($payload['billing_city'] ?? $_GET['billing_city'] ?? ''));
        $payload['billing_street'] = trim((string) ($payload['billing_street'] ?? $_GET['billing_street'] ?? ''));
        $payload['billing_street_no'] = trim((string) ($payload['billing_street_no'] ?? $_GET['billing_street_no'] ?? ''));
        $payload['billing_postcode'] = trim((string) ($payload['billing_postcode'] ?? $_GET['billing_postcode'] ?? ''));
        // Alegerea FANbox schimbă prețul, deci o reținem înainte de a calcula:
        // sumarul afișat trebuie să fie cel pe care îl va plăti clientul.
        $fanboxBifat = $payload['livrare_fanbox'] ?? $_GET['livrare_fanbox'] ?? null;
        // Ridicarea de la sediu scoate transportul cu totul, deci se reține înaintea calculului, ca FANbox. Doar cât e
        // pornită din setări (portul 807058e).
        $ridicareBifata = (bool) (int) ($payload['ridicare_personala'] ?? $_GET['ridicare_personala'] ?? 0)
            && \App\Support\RidicarePersonala::activa($this->cachedSettings($this->db()));
        \App\Support\RidicarePersonala::alege($ridicareBifata);
        \App\Support\CheckoutCalculator::alegeFanbox(
            $ridicareBifata ? 0 : (int) ($payload['fan_locker_id'] ?? $_GET['fan_locker_id'] ?? 0),
            $ridicareBifata ? false : ($fanboxBifat === null ? null : (bool) (int) $fanboxBifat)
        );
        // Taxa de km suplimentari depinde de localitate: fără ea, sumarul ar
        // arăta prețul de bază, iar la finalizare s-ar adăuga taxa.
        \App\Support\Cart::setCounty($payload['billing_county']);
        \App\Support\CheckoutCalculator::setLocalitate($payload['billing_city']);
        $result = $this->checkoutShippingQuoteForPayload($payload);
        $status = trim((string) ($result['error'] ?? '')) === 'Conexiunea DB nu este disponibilă.' ? 503 : 200;
        $this->jsonResponse($result, $status);
    }

    private function checkoutShippingQuoteForPayload(array $payload): array
    {
        $db = $this->db();
        if (!$db instanceof PDO) {
            return [
                'ok' => false,
                'error' => 'Conexiunea DB nu este disponibilă.',
            ];
        }

        $county = trim((string) ($payload['billing_county'] ?? ''));
        $locality = trim((string) ($payload['billing_city'] ?? ''));
        $street = trim((string) ($payload['billing_street'] ?? ''));
        $streetNo = trim((string) ($payload['billing_street_no'] ?? ''));
        $postcode = trim((string) ($payload['billing_postcode'] ?? ''));
        $billing = [
            'billing_county' => $county,
            'billing_city' => $locality,
            'billing_street' => $street,
            'billing_street_no' => $streetNo,
            'billing_postcode' => $postcode,
        ];

        // Ridicarea de la sediu n-are transport de calculat: răspunsul vine pe loc, chiar și cu adresa de facturare încă
        // necompletată (portul 807058e).
        $settings = Settings::all($db);
        if (\App\Support\RidicarePersonala::aleasa($settings)) {
            $summary = CheckoutCalculator::buildSummary($db, $settings);
            $summary['county'] = $county;
            return [
                'ok' => true,
                'fan_live' => false,
                'shipping' => 0.0,
                'total' => max(
                    0.0,
                    (float) ($summary['subtotal'] ?? 0.0)
                        - (float) ($summary['discount'] ?? 0.0)
                        - (float) ($summary['points_discount'] ?? 0.0)
                        + (float) ($summary['vat_additional'] ?? 0.0)
                ),
                // Pentru eticheta FANbox (dacă clientul revine la ea): pragul de gratuitate.
                'requires_shipping_charge' => $this->requiresFanLiveShippingCharge($settings, $summary),
                'ridicare_personala' => true,
            ];
        }

        if (!$this->isFanShippingAddressComplete($billing)) {
            return [
                'ok' => false,
                'error' => 'Completează județul, localitatea, strada, numărul și codul poștal pentru calcul transport.',
            ];
        }

        $summary = CheckoutCalculator::buildSummary($db, $settings);
        $summary['county'] = $county;
        // Prețul fix e deja în sumar și nu depinde de interogarea FAN, deci
        // pentru acest răspuns tratăm magazinul ca fiind pe tarif propriu.
        $fanLiveEnabled = \App\Support\ShippingPricing::tarifLiveFan($settings)
            && !\App\Support\ShippingPricing::esteActiv($settings);
        $requiresShippingCharge = $this->requiresFanLiveShippingCharge($settings, $summary);

        if (!$fanLiveEnabled) {
            return [
                'ok' => true,
                'fan_live' => false,
                'shipping' => (float) ($summary['shipping'] ?? 0.0),
                'total' => (float) ($summary['total'] ?? 0.0),
                'requires_shipping_charge' => $requiresShippingCharge,
            ];
        }

        if (!$requiresShippingCharge) {
            $baseTotal = max(
                0.0,
                (float) ($summary['subtotal'] ?? 0.0)
                    - (float) ($summary['discount'] ?? 0.0)
                    - (float) ($summary['points_discount'] ?? 0.0)
                    + (float) ($summary['vat_additional'] ?? 0.0)
            );

            return [
                'ok' => true,
                'fan_live' => true,
                'shipping' => 0.0,
                'total' => $baseTotal,
                'requires_shipping_charge' => false,
            ];
        }

        $shippingError = null;
        $liveShipping = $this->resolveFanLiveShipping($settings, $summary, $billing, $shippingError);
        if ($liveShipping === null) {
            return [
                'ok' => false,
                'error' => trim((string) $shippingError) !== ''
                    ? trim((string) $shippingError)
                    : 'Nu am putut calcula transportul FAN pentru localitatea selectată.',
            ];
        }

        $total = max(
            0.0,
            (float) ($summary['subtotal'] ?? 0.0)
                - (float) ($summary['discount'] ?? 0.0)
                - (float) ($summary['points_discount'] ?? 0.0)
                + $liveShipping
                + (float) ($summary['vat_additional'] ?? 0.0)
        );

        return [
            'ok' => true,
            'fan_live' => true,
            'shipping' => $liveShipping,
            'total' => $total,
            'requires_shipping_charge' => true,
        ];
    }

    private function findPublishedPageBySlug(string $slug): ?array
    {
        $slug = trim($slug);
        if ($slug === '') {
            return null;
        }

        $db = $this->db();
        if (!$db instanceof PDO) {
            return null;
        }
        $this->ensureOptionalPageSchema($db);

        // WP-24 (VT-X2): și fanionul „doar pentru membri” (App\Support\AccesMembri, poarta din customPage).
        $stmt = $db->prepare(
            'SELECT id, title, slug, html_content, css_content, js_content' . \App\Support\AccesMembri::coloanaSql($db, 'pages', 'pages') . '
             FROM pages
             WHERE slug = :slug AND is_published = 1 AND deleted_at IS NULL
             LIMIT 1'
        );
        $stmt->execute(['slug' => $slug]);
        $page = $stmt->fetch() ?: null;
        return is_array($page) ? $page : null;
    }

    /**
     * Cadrul capturat (adoptarea WordPress, pasul 6; Tema::cadru() === 'capturat'): documentul capturat al paginii, randat de
     * CadruCapturat cu valorile cererii (calea, nonce-ul zilei, anul, SEO-ul din seo_pages). false: site-ul n-are cadrul capturat
     * sau pagina n-are document (iese ca înainte).
     *
     * @param array<string, mixed> $page
     */
    private function paginaCapturata(?PDO $db, array $page): bool
    {
        if (!$db instanceof PDO || \App\Support\Tema::cadru() !== 'capturat') {
            return false;
        }
        return $this->documentCapturat($db, \App\Support\CadruCapturat::document($db, pagina: (int) ($page['id'] ?? 0)), 200, (int) ($page['id'] ?? 0));
    }

    /**
     * Un document capturat ca răspuns (statusul lui: 200, ori 404 pentru pagina 404). false fără cadrul capturat sau fără document.
     *
     * @param array<string, mixed>|null $doc
     * @param array<string, string>|null $seo SEO-ul documentului (un articol, pista B); null: al paginii `$pagina`
     * @param bool $faraCache răspunsul nu intră în cache (un articol doar pentru membri, văzut de un membru)
     */
    private function documentCapturat(?PDO $db, ?array $doc, int $status, int $pagina = 0, ?array $seo = null, bool $faraCache = false, array $extra = []): bool
    {
        if (!$db instanceof PDO || $doc === null || \App\Support\Tema::cadru() !== 'capturat') {
            return false;
        }
        $seo ??= \App\Support\CadruCapturat::seoPagina($db, $pagina);
        // O adresă din care parse_url nu scoate o cale („/x:1/”: false, nu null) primește 404-ul capturat cu calea „/” (N6,
        // docs/SECURITATE.md): formularul subsolului trimite atunci la „/”, cu nonce-ul lui, nu la `action=""` cu nonce-ul căii goale.
        $cale = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        \App\Support\CadruCapturat::raspunde($db, $doc, ['cale' => $cale, 'nonce' => \App\Support\CadruCapturat::nonceZi(), 'an' => date('Y'), 'seo' => $seo] + $extra,
            $status, null, $faraCache);
        return true;
    }

    private function findPublishedRootPage(): ?array
    {
        $db = $this->db();
        if (!$db instanceof PDO) {
            return null;
        }
        $this->ensureOptionalPageSchema($db);

        $stmt = $db->query(
            "SELECT id, title, slug, html_content, css_content, js_content" . \App\Support\AccesMembri::coloanaSql($db, 'pages', 'pages') . "
             FROM pages
             WHERE (slug = '' OR LOWER(slug) IN ('acasa', 'home'))
               AND is_published = 1
               AND deleted_at IS NULL
             ORDER BY CASE WHEN slug = '' THEN 0 WHEN LOWER(slug) = 'acasa' THEN 1 ELSE 2 END, id DESC
             LIMIT 1"
        );
        $page = $stmt ? ($stmt->fetch() ?: null) : null;
        return is_array($page) ? $page : null;
    }

    /**
     * SEO-ul scris pentru o pagină (rândul ei din seo_pages, App\Support\Seo): titlul, descrierea, canonicalul, poza și,
     * din WP-37, robots și og:type (doar când sunt puse). Fără rând: [] (pagina iese ca înainte).
     */
    private function seoMetaFor(?PDO $db, string $pageType, string $pageRef): array
    {
        if (!$db instanceof PDO) {
            return [];
        }
        $this->ensureOptionalPageSchema($db);
        $harta = \App\Support\Seo::citesteHarta($db, $pageType, [$pageRef]);
        return \App\Support\Seo::meta($harta[trim($pageRef)] ?? null);
    }

    /**
     * Textul de deasupra unei liste (WP-37, `intro_html`): al mărcii, etichetei, listei tuturor produselor, categoriei
     * blogului (seo_pages) sau al categoriei de produse (product_categories.intro_html). Gol: lista rămâne ca înainte.
     */
    private function introLista(string $html): string
    {
        // Curățat și aici (HtmlSigur, lista albă): un rând scris pe altă cale decât adminul nu ajunge în pagină cum e.
        $html = \App\Support\HtmlSigur::curata(trim($html));
        return $html === '' ? '' : '<div class="lista-intro">' . $html . '</div>';
    }

    /** product_categories.intro_html al unei categorii (WP-37); gol fără migrarea catalog/0042. */
    private function introCategorie(?PDO $db, int $idCategorie): string
    {
        if (!$db instanceof PDO || $idCategorie <= 0) {
            return '';
        }
        try {
            $stmt = $db->prepare('SELECT intro_html FROM product_categories WHERE id = ? LIMIT 1');
            $stmt->execute([$idCategorie]);
            return trim((string) ($stmt->fetchColumn() ?: ''));
        } catch (Throwable) {
            return '';
        }
    }

    private function customPageSeoMeta(?PDO $db, array $page): array
    {
        $pageId = (int) ($page['id'] ?? 0);
        if ($pageId <= 0) {
            return [];
        }
        return $this->seoMetaFor($db, 'custom_page', (string) $pageId);
    }

    private function requestCategoryFilter(): string
    {
        return trim((string) ($_GET['categorie'] ?? $_GET['category'] ?? ''));
    }

    private function requestShopCatalogSort(): string
    {
        // WP-19 (GR-08): fără ?sort=, sortarea implicită din setări (catalog_sortare_implicita; nucleul: alfabetică).
        return $this->normalizeShopCatalogSort(is_string($_GET['sort'] ?? null) ? $_GET['sort']
            : \App\Support\Catalog::sortareImplicita($this->cachedSettings($this->db())));
    }

    /**
     * WP-19 (GR-16): banda {{product_produse_similare}} din șablonul paginii de produs: produsele similare (aceleași ca
     * {{product_similar_products_section}}) în cardurile simple, fără preț, stele și coș; titlul și subtitlul din setări.
     *
     * @param list<array<string, mixed>> $produseSimilare
     * @param array<string, mixed> $setari
     */
    private function renderProduseCategorieHtml(array $produseSimilare, array $setari): string
    {
        return $this->renderPhpView('site/components/produse-categorie', [
            'produse' => array_map(static fn (array $p): array => [
                // Id-ul: insigna pluginului campanii (Campanii::insignaInline); banda nu-l afișează.
                'id' => (int) ($p['id'] ?? 0),
                'name' => (string) ($p['name'] ?? ''),
                'slug' => (string) ($p['slug'] ?? ''),
                'short_description' => (string) ($p['short_description'] ?? ''),
                'image_url' => (string) ($p['image_url'] ?? ''),
            ], array_values(array_filter($produseSimilare, 'is_array'))),
            'titlu' => (string) ($setari['catalog_similare_titlu'] ?? ''),
            'subtitlu' => (string) ($setari['catalog_similare_subtitlu'] ?? ''),
            'textLegatura' => \App\Support\Catalog::textLegaturaProdus(),
            'idSectiune' => 'produse-similare',
        ]);
    }

    /**
     * WP-19 (GR-17, din grafoanaytis 8f51fe4): {{produse_serviciu}} pe o pagină de serviciu = produsele categoriei care
     * poartă slug-ul ultimului segment al paginii („/servicii/lipire-cutii” → categoria „lipire-cutii”), în ordinea din
     * catalog (poziția, apoi numele). Fără categorie sau fără produse, tokenul dispare.
     */
    private function renderProduseServiciuSection(PDO $db, string $slugPagina): string
    {
        $slugCategorie = (string) substr((string) strrchr('/' . trim($slugPagina, '/'), '/'), 1);
        if ($slugCategorie === '') {
            return '';
        }
        // Produsele categoriei: principală (category_id sau numele scris pe produs) ori suplimentară (legăturile).
        $sql = 'SELECT DISTINCT p.id, p.name, p.slug, p.short_description, p.image_url%s
             FROM products p
             INNER JOIN product_categories c ON c.slug = :slug
             LEFT JOIN product_category_links l ON l.product_id = p.id AND l.category_id = c.id
             WHERE p.deleted_at IS NULL' . \App\Support\Catalog::conditieActive($this->cachedSettings($db), 'p') . '
               AND (l.product_id IS NOT NULL OR p.category_id = c.id OR LOWER(TRIM(COALESCE(p.category, \'\'))) = LOWER(TRIM(c.name)))';
        try {
            try {
                $stmt = $db->prepare(sprintf($sql, ', p.sort_position'));
                $stmt->execute(['slug' => $slugCategorie]);
            } catch (Throwable) {
                // Fără catalog/0026 încă: ordinea doar după nume.
                $stmt = $db->prepare(sprintf($sql, ''));
                $stmt->execute(['slug' => $slugCategorie]);
            }
            $produse = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            return '';
        }
        if ($produse === []) {
            return '';
        }
        return $this->renderPhpView('site/components/produse-categorie', [
            'produse' => \App\Support\ProductOrder::dupaCatalog($produse),
            'titlu' => 'Ce executăm cu acest serviciu',
            'subtitlu' => '',
            'textLegatura' => \App\Support\Catalog::textLegaturaProdus(),
            'idSectiune' => 'produse-serviciu',
        ]);
    }

    /**
     * WP-19 (C14e, din Biovitality 1d4bee2): {{products_by_template:slug-sablon}} = produsele care folosesc un șablon de
     * produs, în cardurile catalogului. Opțiunile, oricâte și în orice ordine, după „|”: limit, link, text, titlu,
     * subtitlu (de exemplu {{products_by_template:pachete|limit=4|link=/pachete|text=Vezi toate pachetele}}).
     */
    private function inlocuiesteProduseDupaSablon(?PDO $db, string $html): string
    {
        // Căutarea doar scutește expresia regulată când pagina n-are codul (forma cu spații e tot validă).
        if (!str_contains($html, 'products_by_template')) {
            return $html;
        }
        return (string) preg_replace_callback(
            '/\{\{\s*products_by_template\s*:\s*([^}|]+?)\s*((?:\|[^}]*)?)\}\}/i',
            function (array $m) use ($db): string {
                $optiuni = [];
                foreach (explode('|', (string) ($m[2] ?? '')) as $bucata) {
                    $bucata = trim($bucata);
                    if ($bucata === '' || !str_contains($bucata, '=')) {
                        continue;
                    }
                    [$cheie, $valoare] = explode('=', $bucata, 2);
                    $optiuni[strtolower(trim($cheie))] = trim($valoare);
                }
                // Cu `design=` din lista albă: secțiunea în acel design (DesignuriProduse), cu aceleași produse. Fără, ca înainte.
                if (\App\Support\DesignuriProduse::design((string) ($optiuni['design'] ?? ''), \App\Support\DesignuriProduse::DESIGNURI_SECTIUNE) !== '') {
                    return $this->renderSectiuneProduse(
                        $db,
                        ['tip' => 'sablon', 'valoare' => mb_strtolower(trim((string) ($m[1] ?? ''))), 'iduri' => []],
                        \App\Support\DesignuriProduse::optiuniSectiune(\App\Support\DesignuriProduse::parseazaOptiuni((string) ($m[2] ?? '')), true)
                    );
                }
                return $this->renderProduseDupaSablonSection(
                    $db,
                    (string) ($m[1] ?? ''),
                    (int) ($optiuni['limit'] ?? 0),
                    (string) ($optiuni['link'] ?? ''),
                    (string) ($optiuni['text'] ?? ''),
                    (string) ($optiuni['titlu'] ?? ''),
                    (string) ($optiuni['subtitlu'] ?? ''),
                    in_array(mb_strtolower((string) ($optiuni['filtre'] ?? '')), ['da', '1', 'true'], true)
                );
            },
            $html
        );
    }

    /** Produsele unui șablon, în ordinea listelor (ProductOrder::aseaza, fără cele inactive cu setarea), tăiate la limită. */
    private function renderProduseDupaSablonSection(
        ?PDO $db,
        string $slugSablon,
        int $limita = 0,
        string $link = '',
        string $textLink = '',
        string $titlu = '',
        string $subtitlu = '',
        bool $cuFiltre = false
    ): string {
        $slugSablon = trim($slugSablon);
        if ($slugSablon === '' || !$db instanceof PDO) {
            return '';
        }
        try {
            $stmt = $db->prepare('SELECT id FROM product_templates WHERE slug = :slug LIMIT 1');
            $stmt->execute(['slug' => $slugSablon]);
            $idSablon = (int) ($stmt->fetchColumn() ?: 0);
        } catch (Throwable) {
            return '';
        }
        if ($idSablon <= 0) {
            return '';
        }
        [$produse] = $this->loadProducts();
        $produse = array_values(array_filter(
            $produse,
            static fn (array $p): bool => (int) ($p['product_template_id'] ?? 0) === $idSablon
        ));
        if ($produse === []) {
            return '';
        }
        if ($limita > 0) {
            $produse = array_slice($produse, 0, $limita);
        }
        // Un link doar spre o adresă a site-ului sau http(s), nu javascript: și altele.
        $link = trim($link);
        if ($link !== '' && preg_match('#^(/(?!/)|https?://)#i', $link) !== 1) {
            $link = '';
        }
        $produse = $this->enrichShopCatalogProducts($db, $produse);
        return $this->renderPhpView('site/components/products-by-template', [
            'products' => $produse,
            'descriereImplicita' => (string) ($this->cachedSettings($db)['catalog_descriere_implicita'] ?? ''),
            'sectionTitle' => $titlu,
            'sectionSubtitle' => $subtitlu,
            'bannerUrl' => $link,
            'bannerText' => $textLink,
            // `filtre=da`: bara cu „Conține produsul” (la pachete) și ordonarea, în pagină, fără reîncărcare.
            'filtre' => $cuFiltre ? $this->dateFiltreSectiune($db, $produse) : null,
        ]);
    }

    /**
     * Datele barei de filtre a unei secțiuni products_by_template (`filtre=da`), în ordinea cardurilor: prețul de azi, prețul
     * de bază și, cu pluginul pachete_produse, produsele din fiecare pachet; plus lista acelor produse (numele, câte pachete
     * le au), după nume. Fără pachete, lista e goală și bara are doar ordonarea.
     *
     * @param list<array<string, mixed>> $produse
     * @return array{randuri: list<array{id: int, pret: float, baza: float, produse: list<int>}>, produse: list<array{id: int, nume: string, numar: int}>}
     */
    private function dateFiltreSectiune(PDO $db, array $produse): array
    {
        $continut = [];
        $iduri = array_values(array_filter(array_map(static fn (array $p): int => (int) ($p['id'] ?? 0), $produse)));
        if ($iduri !== [] && \App\Support\PacheteProduse::activ()) {
            try {
                $stmt = $db->prepare('SELECT id, bundle_items_json FROM products WHERE id IN ('
                    . implode(',', array_fill(0, count($iduri), '?')) . ')');
                $stmt->execute($iduri);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rand) {
                    $continut[(int) $rand['id']] = array_map(static fn (array $e): int => (int) $e['id'],
                        \App\Support\PacheteProduse::normalizeaza($rand['bundle_items_json'] ?? '[]'));
                }
            } catch (Throwable) {
                $continut = [];
            }
        }
        $toateComponentele = array_values(array_unique(array_merge([], ...array_values($continut ?: [[]]))));
        $nume = [];
        if ($toateComponentele !== []) {
            try {
                $stmt = $db->prepare('SELECT id, name FROM products WHERE id IN ('
                    . implode(',', array_fill(0, count($toateComponentele), '?')) . ') AND deleted_at IS NULL');
                $stmt->execute($toateComponentele);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rand) {
                    $n = trim((string) ($rand['name'] ?? ''));
                    if ($n !== '') {
                        $nume[(int) $rand['id']] = $n;
                    }
                }
            } catch (Throwable) {
                $nume = [];
            }
        }
        $randuri = [];
        $numar = [];
        foreach ($produse as $p) {
            $id = (int) ($p['id'] ?? 0);
            $componente = array_values(array_filter($continut[$id] ?? [], static fn (int $c): bool => isset($nume[$c])));
            foreach ($componente as $c) {
                $numar[$c] = ($numar[$c] ?? 0) + 1;
            }
            $pret = (float) ($p['price'] ?? 0);
            $randuri[] = ['id' => $id, 'pret' => $pret, 'baza' => max($pret, (float) ($p['base_price'] ?? $pret)), 'produse' => $componente];
        }
        $lista = [];
        foreach ($numar as $c => $n) {
            $lista[] = ['id' => $c, 'nume' => $nume[$c], 'numar' => $n];
        }
        usort($lista, static fn (array $a, array $b): int => strcoll(mb_strtolower($a['nume']), mb_strtolower($b['nume'])) ?: $a['id'] <=> $b['id']);
        return ['randuri' => $randuri, 'produse' => $lista];
    }

    /**
     * {{produse:SURSA|param=…}} (decembrie 2026; App\Support\DesignuriProduse, docs/PLUGINURI.md, „Designurile listelor de
     * produse”): o secțiune de produse din sursa dată (șablon, categorie, reduse, noi, populare, alese), în grila de azi sau
     * într-unul dintre designuri. O sursă necunoscută sau fără produse: codul dispare. Pagina fără cod rămâne neatinsă.
     */
    private function inlocuiesteProduse(?PDO $db, string $html): string
    {
        if (stripos($html, 'produse') === false || preg_match('/\{\{\s*produse\s*:/i', $html) !== 1) {
            return $html;
        }
        // Fără catalog pe site codul rămâne: îl scoate din pagină, cu titlul lui, Plugins::curataTokenuri (tokenul „produse”).
        if (!\App\Support\Plugins::vizibil('catalog')) {
            return $html;
        }
        return (string) preg_replace_callback(
            '/\{\{\s*produse\s*:\s*([^{}]*?)\s*\}\}/iu',
            function (array $m) use ($db): string {
                $cod = \App\Support\DesignuriProduse::parseazaCod((string) ($m[1] ?? ''));
                if ($cod === null) {
                    return '';
                }
                return $this->renderSectiuneProduse($db, $cod['sursa'], \App\Support\DesignuriProduse::optiuniSectiune($cod['optiuni']));
            },
            $html
        );
    }

    /**
     * Secțiunea unei surse de produse: produsele catalogului (aceleași rânduri ca products_by_template: prețul de azi,
     * stocul din ERP, fără cele inactive cu setarea), alese de DesignuriProduse::selecteaza, apoi grila de azi
     * (products-by-template.php) sau vederea designului (produse-design.php).
     *
     * @param array{tip: string, valoare: string, iduri: list<int>} $sursa
     * @param array<string, mixed> $optiuni din DesignuriProduse::optiuniSectiune
     */
    private function renderSectiuneProduse(?PDO $db, array $sursa, array $optiuni): string
    {
        if (!$db instanceof PDO) {
            return '';
        }
        $context = [];
        if ($sursa['tip'] === 'sablon') {
            try {
                $stmt = $db->prepare('SELECT id FROM product_templates WHERE slug = :slug LIMIT 1');
                $stmt->execute(['slug' => $sursa['valoare']]);
                $context['id_sablon'] = (int) ($stmt->fetchColumn() ?: 0);
            } catch (Throwable) {
                return '';
            }
            if ($context['id_sablon'] <= 0) {
                return '';
            }
        } elseif ($sursa['tip'] === 'categorie') {
            $context['nume_categorie'] = $this->resolveCategoryNameBySlug($sursa['valoare']);
            if ($context['nume_categorie'] === '') {
                return '';
            }
        }
        [$toate] = $this->loadProducts();
        if ($sursa['tip'] === 'populare') {
            // „Popularitate” din catalog: vânzările (cu magazinul), insignele, recenziile (cu pluginul lor).
            $context['sorteaza_populare'] = fn (array $lista): array
                => $this->applyShopCatalogSort($this->enrichShopCatalogProducts($db, $lista), 'featured');
        }
        $produse = \App\Support\DesignuriProduse::selecteaza($toate, $sursa, $optiuni, $context);
        if ($produse === []) {
            return '';
        }
        // La `populare` rândurile au deja recenziile și vânzările (sortarea de mai sus): nu se mai cer o dată.
        if ($sursa['tip'] !== 'populare') {
            $produse = $this->enrichShopCatalogProducts($db, $produse);
        }
        $descriereImplicita = (string) ($this->cachedSettings($db)['catalog_descriere_implicita'] ?? '');
        if ($optiuni['design'] === '') {
            // Fără design: grila de azi a lui products_by_template, cu aceleași opțiuni.
            return $this->renderPhpView('site/components/products-by-template', [
                'products' => $produse,
                'descriereImplicita' => $descriereImplicita,
                'sectionTitle' => (string) $optiuni['titlu'],
                'sectionSubtitle' => (string) $optiuni['subtitlu'],
                'bannerUrl' => (string) $optiuni['link'],
                'bannerText' => (string) $optiuni['text'],
            ]);
        }
        $pachete = in_array($optiuni['design'], ['pachet', 'comparatie'], true) ? $this->pacheteDinLista($db, $produse, $toate) : [];
        return $this->renderPhpView('site/components/produse-design', [
            'products' => $produse,
            'descriereImplicita' => $descriereImplicita,
            'optiuni' => $optiuni,
            'pachete' => $pachete,
            'culoare' => \App\Support\Tema::culoarePrincipala(),
        ]);
    }

    /**
     * Pachetele dintre produsele date (pluginul pachete_produse pe site): id → produsele lor (numele, poza, adresa, în
     * ordinea din editor), câte sunt și economia față de suma prețurilor lor de azi (DesignuriProduse::economiePachet).
     * Fără plugin sau fără pachete: nimic (designurile arată atunci cardurile obișnuite).
     *
     * @param list<array<string, mixed>> $produse
     * @param list<array<string, mixed>> $toate rândurile catalogului (prețurile produselor din pachete)
     * @return array<int, array{componente: list<array<string, string>>, numar: int, suma: ?float, economie: ?float}>
     */
    private function pacheteDinLista(PDO $db, array $produse, array $toate): array
    {
        if (!\App\Support\PacheteProduse::activ()) {
            return [];
        }
        $iduri = array_values(array_filter(array_map(static fn (array $p): int => (int) ($p['id'] ?? 0), $produse)));
        if ($iduri === []) {
            return [];
        }
        try {
            $stmt = $db->prepare('SELECT id, bundle_items_json FROM products WHERE id IN (' . implode(',', array_fill(0, count($iduri), '?'))
                . ') AND deleted_at IS NULL');
            $stmt->execute($iduri);
            $randuri = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            return [];
        }
        $dupaId = [];
        foreach ($toate as $p) {
            $dupaId[(int) ($p['id'] ?? 0)] = $p;
        }
        $pretPachet = [];
        foreach ($produse as $p) {
            $pretPachet[(int) ($p['id'] ?? 0)] = (float) ($p['price'] ?? 0);
        }
        $elementePeId = [];
        foreach ($randuri as $rand) {
            $elemente = \App\Support\PacheteProduse::normalizeaza($rand['bundle_items_json'] ?? '[]');
            if ($elemente !== []) {
                $elementePeId[(int) $rand['id']] = $elemente;
            }
        }
        // Produsele tuturor pachetelor dintr-o singură interogare (nu una pe pachet: o secțiune poate avea 48).
        $componente = \App\Support\PacheteProduse::pentruPagini($db, $elementePeId);
        $rezultat = [];
        foreach ($elementePeId as $id => $elemente) {
            $economie = \App\Support\DesignuriProduse::economiePachet($elemente, $dupaId, $pretPachet[$id] ?? 0.0);
            $rezultat[$id] = [
                'componente' => $componente[$id] ?? [],
                'numar' => count($elemente),
                'suma' => $economie['suma'] ?? null,
                'economie' => $economie['economie'] ?? null,
            ];
        }
        return $rezultat;
    }

    /**
     * @param array{tip: string, slug: string}|null $filtruExtra brand sau etichetă
     */
    /**
     * ItemList cu produsele afișate într-o listă (WP-39, B4): adresele lor, în ordinea din pagină. Gol pe căutarea internă
     * (noindex) și fără produse.
     *
     * @param list<array<string, mixed>> $produse
     */
    private function jsonLdListaProduse(array $produse, string $nume): array
    {
        if ((is_string($_GET['q'] ?? null) && trim($_GET['q']) !== '') || $produse === []) {
            return [];
        }
        $baza = rtrim($this->appUrl(), '/');
        $adrese = [];
        foreach ($produse as $produs) {
            $slug = trim((string) ($produs['slug'] ?? ''));
            if ($slug !== '') {
                $adrese[] = $baza . '/produs/' . rawurlencode($slug);
            }
        }
        return \App\Support\JsonLd::lista($adrese, $nume);
    }

    private function renderShopCatalogSection(
        ?PDO $db,
        string $categoryFilter = '',
        ?array $filtruExtra = null,
        string $baseUrl = '/magazin',
        ?array &$produseAfisate = null,
        array $optiuniDesign = []
    ): string {
        $categoryFilter = trim($categoryFilter);
        $sort = $this->requestShopCatalogSort();
        [$products] = $this->loadProducts();
        // WP-19 (C14c): un produs bifat „ascuns din catalog” rămâne de cumpărat și are pagina lui, dar nu apare în listă.
        $products = self::faraAscunseDinCatalog($products);
        $products = $this->enrichShopCatalogProducts($db, $products);
        if ($filtruExtra !== null) {
            $tip = (string) ($filtruExtra['tip'] ?? '');
            $slug = (string) ($filtruExtra['slug'] ?? '');
            $products = array_values(array_filter(
                $products,
                fn (array $produs): bool => $tip === 'brand'
                    ? $this->slugSimplu((string) ($produs['brand'] ?? '')) === $slug
                    : in_array($slug, array_map(
                        fn ($e) => $this->slugSimplu((string) $e),
                        $this->productTags($produs)
                    ), true)
            ));
        }
        $categories = $this->loadShopCatalogCategories($db);
        if ($categories === []) {
            $categories = $this->buildShopCatalogCategoriesFromProducts($products);
        }
        $categoryFilter = $this->normalizeShopCategoryFilter($categoryFilter, $categories);
        if ($categoryFilter !== '') {
            $products = array_values(array_filter(
                $products,
                static fn (array $product): bool => \App\Support\ProductCategories::matchesName($product, $categoryFilter)
            ));
        }
        $products = $this->applyShopCatalogSort($products, $sort);
        $produseAfisate = $products;
        // Fiecare categorie din filtru duce la pagina ei, /categorie/{slug}.
        $categoryUrls = [];
        foreach ($categories as $category) {
            $value = trim((string) ($category['value'] ?? ''));
            if ($value !== '') {
                $categoryUrls[$value] = \App\Support\LinkuriCategorii::url($db, $value);
            }
        }
        $setari = Settings::all($db);
        $urlCatalog = \App\Support\Catalog::url($setari);
        if (($optiuniDesign['design'] ?? '') !== '') {
            return $this->renderShopCatalogDesign($db, $optiuniDesign, $products, $categories, $categoryUrls, $categoryFilter, $sort,
                $baseUrl !== '' ? $baseUrl : $urlCatalog, $urlCatalog, $setari, $filtruExtra);
        }
        return $this->renderPhpView('site/components/shop-catalog', [
            'products' => $products,
            'descriereImplicita' => (string) ($setari['catalog_descriere_implicita'] ?? ''),
            'categories' => $categories,
            'categoryUrls' => $categoryUrls,
            'activeCategory' => $categoryFilter,
            'sort' => $sort,
            'sortOptions' => $this->shopCatalogSortOptions(),
            'baseUrl' => $baseUrl !== '' ? $baseUrl : $urlCatalog,
            'urlCatalog' => $urlCatalog,
            'sortareVizibila' => \App\Support\Catalog::sortareVizibila($setari),
        ]);
    }

    /**
     * WP-19 (C14c): produsele fără cele bifate „ascuns din catalog” (products.hidden_in_catalog), pentru lista
     * {{shop_catalog}} și API-ul ei. Restul listelor (prima pagină, similare, căutarea, harta site-ului) le păstrează.
     *
     * @param list<array<string, mixed>> $produse
     * @return list<array<string, mixed>>
     */
    private static function faraAscunseDinCatalog(array $produse): array
    {
        return array_values(array_filter($produse, static fn (array $p): bool => (int) ($p['hidden_in_catalog'] ?? 0) !== 1));
    }

    /**
     * Opțiunile lui {{shop_catalog|…}} din textul paginii catalogului (DesignuriProduse::optiuniMagazin), din primul cod cu
     * opțiuni; fiecare cod cu opțiuni devine apoi {{shop_catalog}}, ca vederea paginii să-l înlocuiască la fel ca azi. O pagină
     * fără opțiuni nu se atinge (și dă []: catalogul de azi). Un design necunoscut dă tot catalogul de azi.
     *
     * @param array<string, mixed> $pagina
     * @return array<string, mixed>
     */
    private function optiuniCatalogDinPagina(array &$pagina): array
    {
        $html = (string) ($pagina['html_content'] ?? '');
        if (!str_contains($html, 'shop_catalog') || preg_match('/\{\{\s*shop_catalog\s*\|([^{}]*)\}\}/i', $html, $m) !== 1) {
            return [];
        }
        $pagina['html_content'] = (string) preg_replace('/\{\{\s*shop_catalog\s*\|[^{}]*\}\}/i', '{{shop_catalog}}', $html);
        $optiuni = \App\Support\DesignuriProduse::optiuniMagazin(\App\Support\DesignuriProduse::parseazaOptiuni((string) $m[1]));
        return $optiuni['design'] !== '' ? $optiuni : [];
    }

    /**
     * Catalogul într-un design (DesignuriProduse::DESIGNURI_MAGAZIN; views/site/components/shop-catalog-design.php): aceleași
     * produse, categorii, adrese ale filtrelor și ale sortării ca shop-catalog.php; în plus bannerul categoriei (titlul,
     * descrierea și poza din SEO-ul ei, Admin → Categorii; altfel poza produsului recomandat, cel mai popular din listă), plăcile
     * ghidului (categoriile alese în cod sau toate) și cutiile de promoție (Produse → Cutii de promoție, setarea
     * magazin_cutii_promo).
     *
     * @param array<string, mixed> $optiuni
     * @param list<array<string, mixed>> $products
     * @param array<string, mixed> $setari
     */
    private function renderShopCatalogDesign(?PDO $db, array $optiuni, array $products, array $categories, array $categoryUrls,
        string $categoryFilter, string $sort, string $baseUrl, string $urlCatalog, array $setari, ?array $filtruExtra): string
    {
        $design = (string) $optiuni['design'];
        $banner = null;
        if ($design === 'banner-categorie') {
            $banner = ['eticheta' => 'Magazin', 'titlu' => trim((string) $optiuni['titlu']), 'descriere' => trim((string) $optiuni['subtitlu']),
                'imagine' => '', 'produs' => null];
            if ($banner['titlu'] === '') {
                $banner['titlu'] = 'Toate produsele';
            }
            $seo = null;
            if ($categoryFilter !== '') {
                $idCategorie = $this->idCategoriePentruNume($db, $categoryFilter);
                $seo = $idCategorie > 0 ? \App\Support\Seo::citeste($db, 'category', (string) $idCategorie) : null;
                $banner['eticheta'] = 'Categorie';
                $banner['titlu'] = $categoryFilter;
                $banner['descriere'] = '';
            } elseif (is_array($filtruExtra) && trim((string) ($filtruExtra['eticheta'] ?? '')) !== '') {
                $seo = \App\Support\Seo::citeste($db, $filtruExtra['tip'] === 'brand' ? 'brand' : 'tag', (string) $filtruExtra['slug']);
                $banner['eticheta'] = $filtruExtra['tip'] === 'brand' ? 'Marcă' : 'Etichetă';
                $banner['titlu'] = trim((string) $filtruExtra['eticheta']);
                $banner['descriere'] = '';
            }
            if (is_array($seo)) {
                $banner['descriere'] = trim((string) ($seo['description'] ?? ''));
                $banner['imagine'] = trim((string) ($seo['image_url'] ?? ''));
            }
            // Produsul recomandat: cel mai popular din listă (sortarea „Popularitate”).
            $populare = $products !== [] ? $this->applyShopCatalogSort($products, 'featured') : [];
            $banner['produs'] = $populare[0] ?? null;
        }
        $placi = [];
        if ($design === 'ghid') {
            $dupaNume = [];
            foreach ($categories as $categorie) {
                $valoare = trim((string) ($categorie['value'] ?? ''));
                if ($valoare !== '') {
                    $dupaNume[mb_strtolower($valoare)] = $categorie;
                }
            }
            $alese = [];
            foreach ((array) $optiuni['categorii'] as $cerut) {
                $nume = \App\Support\LinkuriCategorii::numePentruSlug($db, (string) $cerut['slug']);
                $categorie = $dupaNume[mb_strtolower($nume)] ?? null;
                if (is_array($categorie)) {
                    $alese[] = [$categorie, (string) $cerut['eticheta']];
                }
            }
            if ($alese === []) {
                foreach ($categories as $categorie) {
                    if ((int) ($categorie['count'] ?? 0) > 0 && trim((string) ($categorie['value'] ?? '')) !== '') {
                        $alese[] = [$categorie, ''];
                    }
                }
                $alese = array_slice($alese, 0, 8);
            }
            foreach ($alese as [$categorie, $eticheta]) {
                $valoare = trim((string) $categorie['value']);
                $placi[] = [
                    'eticheta' => $eticheta !== '' ? $eticheta : trim((string) ($categorie['label'] ?? $valoare)),
                    'url' => (string) ($categoryUrls[$valoare] ?? ($urlCatalog . '?categorie=' . rawurlencode($valoare))),
                    'activa' => mb_strtolower($valoare) === mb_strtolower($categoryFilter),
                ];
            }
        }
        return $this->renderPhpView('site/components/shop-catalog-design', [
            'design' => $design,
            'optiuni' => $optiuni,
            'products' => $products,
            'descriereImplicita' => (string) ($setari['catalog_descriere_implicita'] ?? ''),
            'categories' => $categories,
            'categoryUrls' => $categoryUrls,
            'activeCategory' => $categoryFilter,
            'sort' => $sort,
            'sortOptions' => $this->shopCatalogSortOptions(),
            'baseUrl' => $baseUrl,
            'urlCatalog' => $urlCatalog,
            'sortareVizibila' => \App\Support\Catalog::sortareVizibila($setari),
            'banner' => $banner,
            'placi' => $placi,
            'cutii' => $design === 'mixt' ? \App\Support\DesignuriProduse::cutiiPromo($setari) : [],
            'culoare' => \App\Support\Tema::culoarePrincipala(),
        ]);
    }

    /**
     * Lista de articole ({{blog_posts}}). $titluH1: titlul listei („Blog & Resurse”)
     * e scris ca <h1>, cu aceleași stiluri, pentru că e H1-ul paginii /blog (A11).
     * $filtru (WP-22: B3, din Biovitality 263b520): categoria, eticheta și căutarea; fără, lista de dinainte.
     *
     * @param array{category?: string, tag?: string, q?: string} $filtru
     */
    private function renderBlogPostsSection(?PDO $db, bool $titluH1 = false, array $filtru = []): string
    {
        $filtru = [
            'category' => trim((string) ($filtru['category'] ?? '')),
            'tag' => trim((string) ($filtru['tag'] ?? '')),
            'q' => trim((string) ($filtru['q'] ?? '')),
        ];
        $areFiltru = $filtru['category'] !== '' || $filtru['tag'] !== '' || $filtru['q'] !== '';
        $settings = $this->cachedSettings($db);
        $avansat = \App\Support\BlogAvansat::pornit($settings);

        $perPage = self::BLOG_POSTS_PER_PAGE;
        $totalPosts = $this->countPublishedBlogPosts($db, $filtru);
        $totalPages = max(1, (int) ceil($totalPosts / $perPage));
        $currentPage = min($this->requestBlogPostsPage(), $totalPages);
        $offset = ($currentPage - 1) * $perPage;
        $posts = $this->loadPublishedBlogPosts($db, $perPage, $offset, $filtru);
        $this->articoleAfisate = array_values(array_filter($posts, 'is_array'));
        $this->paginaBlog = $currentPage;

        // La căutare, fiecare rezultat primește titlul și un fragment cu
        // termenul evidențiat — altfel nu se vede de ce a ieșit în listă.
        if ($filtru['q'] !== '') {
            foreach ($posts as &$post) {
                if (!is_array($post)) {
                    continue;
                }
                $post['title_highlighted'] = \App\Support\BlogSearch::highlight(
                    (string) ($post['title'] ?? ''),
                    $filtru['q']
                );
                $post['excerpt_highlighted'] = \App\Support\BlogSearch::highlight(
                    \App\Support\BlogSearch::bestSnippet(
                        (string) ($post['excerpt'] ?? ''),
                        (string) ($post['content'] ?? ''),
                        $filtru['q']
                    ),
                    $filtru['q']
                );
            }
            unset($post);
        }

        $numericPages = array_values(array_unique(array_filter([
            1,
            2,
            3,
            $currentPage - 1,
            $currentPage,
            $currentPage + 1,
            $totalPages - 2,
            $totalPages - 1,
            $totalPages,
        ], static fn (int $page): bool => $page >= 1 && $page <= $totalPages)));
        sort($numericPages, SORT_NUMERIC);

        $paginationItems = [];
        $previousPage = null;
        foreach ($numericPages as $page) {
            if ($previousPage !== null) {
                $gap = $page - $previousPage;
                if ($gap === 2) {
                    $missingPage = $previousPage + 1;
                    $paginationItems[] = [
                        'type' => 'page',
                        'page' => $missingPage,
                        'url' => $this->blogPostsPaginationUrl($missingPage),
                        'is_current' => $missingPage === $currentPage,
                    ];
                } elseif ($gap > 2) {
                    $paginationItems[] = ['type' => 'ellipsis'];
                }
            }

            $paginationItems[] = [
                'type' => 'page',
                'page' => $page,
                'url' => $this->blogPostsPaginationUrl($page),
                'is_current' => $page === $currentPage,
            ];
            $previousPage = $page;
        }

        $pagination = [
            'current_page' => $currentPage,
            'total_pages' => $totalPages,
            'total_posts' => $totalPosts,
            'per_page' => $perPage,
            'first_url' => $this->blogPostsPaginationUrl(1),
            'last_url' => $this->blogPostsPaginationUrl($totalPages),
            'prev_url' => $currentPage > 1 ? $this->blogPostsPaginationUrl($currentPage - 1) : '',
            'next_url' => $currentPage < $totalPages ? $this->blogPostsPaginationUrl($currentPage + 1) : '',
            'page_links' => $paginationItems,
            'items' => $paginationItems,
        ];

        return $this->renderPhpView('site/components/blog-posts', [
            'posts' => $posts,
            'baseUrl' => '/blog',
            'pagination' => $pagination,
            'titluH1' => $titluH1,
            // WP-22: comutatorul blogului avansat (căutarea și chips-urile categoriilor) și textele listei (DB-13).
            'avansat' => $avansat,
            'eticheta' => \App\Support\BlogAvansat::etichetaLista($settings),
            'titluLista' => \App\Support\BlogAvansat::titluLista($settings),
            'descriere' => \App\Support\BlogAvansat::descriereLista($settings),
            'autorImplicit' => \App\Support\BlogAvansat::autorImplicit($settings),
            'arataAutor' => \App\Support\BlogAutori::arata($settings),
            'categories' => $avansat ? $this->loadBlogCategoriesWithCounts($db) : [],
            'activeCategory' => $filtru['category'],
            'activeCategoryName' => $this->loadBlogTermName($db, 'blog_categories', $filtru['category']),
            'activeTag' => $filtru['tag'],
            'activeTagName' => $this->loadBlogTermName($db, 'blog_tags', $filtru['tag']),
            'query' => $filtru['q'],
            'hasFilter' => $areFiltru,
            'totalPosts' => $totalPosts,
        ]);
    }

    /**
     * Filtrele cerute prin adresă: /blog?categorie=…&eticheta=…&q=… (WP-22: B3, din Biovitality 263b520; doar cu blogul
     * avansat, vezi blog()).
     *
     * @return array{category: string, tag: string, q: string}
     */
    private function requestBlogFilter(): array
    {
        $parametru = static fn (string $cheie): string => is_string($_GET[$cheie] ?? null) ? (string) $_GET[$cheie] : '';
        return [
            'category' => \App\Support\Slug::make($parametru('categorie')),
            'tag' => \App\Support\Slug::make($parametru('eticheta')),
            // Căutarea rămâne cum a scris-o omul; o curățăm doar de spații și de lungimi absurde.
            'q' => mb_substr(trim($parametru('q')), 0, 120),
        ];
    }

    /** /blog/categorie/{slug}: articolele unei categorii active (WP-22: B3). */
    public function blogCategory(array $params): void
    {
        $this->blogFiltrat('category', 'blog_categories', (string) ($params['slug'] ?? ''));
    }

    /** /blog/eticheta/{slug}: articolele cu o etichetă (WP-22: B3). */
    public function blogTag(array $params): void
    {
        $this->blogFiltrat('tag', 'blog_tags', (string) ($params['slug'] ?? ''));
    }

    /**
     * Pagina unei categorii sau etichete. O categorie sau etichetă care nu există (sau o categorie inactivă) e pagina 404
     * a magazinului, ca un articol lipsă, nu o listă goală cu 200 (Biovitality o arăta așa). Căutarea (?q=) merge și aici
     * doar cu blogul avansat.
     */
    private function blogFiltrat(string $cheie, string $tabela, string $slugCerut): void
    {
        $db = $this->db();
        $pdo = $db instanceof PDO ? $db : null;
        $slug = \App\Support\Slug::make($slugCerut);
        if ($slug === '' || $this->loadBlogTermName($pdo, $tabela, $slug) === '') {
            $this->blogTermenNegasit($pdo, $cheie === 'tag' ? 'Eticheta nu a fost găsită' : 'Categoria nu a fost găsită');
            return;
        }
        $filtru = \App\Support\BlogAvansat::pornit($this->cachedSettings($pdo)) ? $this->requestBlogFilter() : ['category' => '', 'tag' => '', 'q' => ''];
        $filtru['category'] = $cheie === 'category' ? $slug : '';
        $filtru['tag'] = $cheie === 'tag' ? $slug : '';
        $this->renderBlogIndex($filtru);
    }

    private function blogTermenNegasit(?PDO $db, string $titlu): void
    {
        if (!\App\Support\SeoIndexare::pagina404Magazin((string) ($_SERVER['REQUEST_URI'] ?? '/'))) {
            http_response_code(404);
            echo $titlu . '.';
            return;
        }
        $this->renderPagina404(
            $titlu,
            'Este posibil ca linkul să fie vechi sau ca pagina să nu mai existe. Vezi toate articolele de pe blog sau caută produsul dorit.',
            $db
        );
    }

    private function renderPublicProductReviewFormSection(?PDO $db, ?int $selectedProductId = null): string
    {
        $products = $this->loadReviewFormProducts($db);
        if ($products === []) {
            return '<section id="qr-product-review-form" class="product-reviews product-reviews--public">'
                . '<div class="product-reviews-head"><div class="product-reviews-head__inline"><span class="product-reviews-head__label">Recenzie produs</span><p>Formularul este momentan indisponibil.</p></div></div>'
                . '</section>';
        }

        $selectedId = $selectedProductId !== null ? (int) $selectedProductId : 0;
        if ($selectedId <= 0) {
            $selectedId = (int) ($products[0]['id'] ?? 0);
        }
        $selectedExists = false;
        $options = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            $id = (int) ($product['id'] ?? 0);
            $name = trim((string) ($product['name'] ?? ''));
            if ($id <= 0 || $name === '') {
                continue;
            }
            $isSelected = $id === $selectedId;
            if ($isSelected) {
                $selectedExists = true;
            }
            $options[] = '<option value="' . $id . '"' . ($isSelected ? ' selected' : '') . '>'
                . htmlspecialchars($name, ENT_QUOTES)
                . '</option>';
        }
        if (!$selectedExists && $options !== []) {
            $options[0] = str_replace('<option ', '<option selected ', $options[0]);
        }

        $requestPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $requestPath = trim($requestPath) !== '' ? $requestPath : '/';
        $redirectTo = htmlspecialchars($requestPath . '#qr-product-review-form', ENT_QUOTES);
        $defaultName = '';
        $defaultEmail = '';
        if ($db instanceof PDO) {
            $customer = CustomerAuth::user($db);
            if (is_array($customer)) {
                $defaultName = trim((string) (($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? '')));
                $defaultEmail = trim((string) ($customer['email'] ?? ''));
            }
        }
        $ratingControls = '';
        for ($value = 1; $value <= 5; $value++) {
            $isActive = $value <= 5;
            $ratingControls .= '<button type="button" class="product-review-rating__star' . ($isActive ? ' is-active' : '') . '" data-rating-value="' . $value . '" aria-label="' . $value . ' stele" aria-pressed="' . ($isActive ? 'true' : 'false') . '">★</button>';
        }

        return '<section id="qr-product-review-form" class="product-reviews product-reviews--public">'
            . '<div class="product-reviews-head"><div class="product-reviews-head__inline"><span class="product-reviews-head__label">Recenzie produs</span></div></div>'
            . '<form method="post" action="/review-form/submit" class="product-review-form">'
            . '<input type="hidden" name="redirect_to" value="' . $redirectTo . '">'
            . \App\Support\Dev::marcaj('bv:recenzie-capcana-qr') . \App\Support\ReviewGuard::campuriFormular() . \App\Support\Dev::marcaj('bv:recenzie-capcana-qr', true)
            . '<div class="field"><label>Produs</label><select name="product_id" required>' . implode('', $options) . '</select></div>'
            . '<div class="field"><label>Nume</label><input type="text" name="review_name" value="' . htmlspecialchars($defaultName, ENT_QUOTES) . '" required></div>'
            . '<div class="field"><label>Email (opțional)</label><input type="email" name="review_email" value="' . htmlspecialchars($defaultEmail, ENT_QUOTES) . '" placeholder="nume@email.com"></div>'
            . '<div class="field"><label>Rating</label><div class="product-review-rating" data-review-rating="1"><input type="hidden" name="review_rating" value="5" data-review-rating-input="1">' . $ratingControls . '</div></div>'
            . '<div class="field"><label>Recenzie</label><textarea name="review_text" rows="4" required></textarea></div>'
            . '<button class="btn" type="submit">Trimite recenzia</button>'
            . '</form>'
            . '</section>';
    }

    private function renderGdprAgreementFormSection(): string
    {
        $requestPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/acorduri-gdpr'), PHP_URL_PATH);
        $requestPath = trim($requestPath) !== '' ? $requestPath : '/acorduri-gdpr';
        $redirectTo = htmlspecialchars($requestPath . '#gdpr-agreement-form', ENT_QUOTES);
        $oldInput = $this->consumeGdprAgreementOldInput();
        $old = static function (array $data, string $key, string $default = ''): string {
            if (!array_key_exists($key, $data)) {
                return $default;
            }
            return trim((string) ($data[$key] ?? ''));
        };
        $today = date('Y-m-d');
        $subiectNumeComplet = htmlspecialchars($old($oldInput, 'subiect_nume_complet'), ENT_QUOTES);
        $ciSerie = htmlspecialchars($old($oldInput, 'ci_serie'), ENT_QUOTES);
        $ciNumar = htmlspecialchars($old($oldInput, 'ci_numar'), ENT_QUOTES);
        $ciEmitent = htmlspecialchars($old($oldInput, 'ci_emitent'), ENT_QUOTES);
        $ciDataEliberare = htmlspecialchars($old($oldInput, 'ci_data_eliberare'), ENT_QUOTES);
        $nume = htmlspecialchars($old($oldInput, 'nume'), ENT_QUOTES);
        $prenume = htmlspecialchars($old($oldInput, 'prenume'), ENT_QUOTES);
        $cnp = htmlspecialchars($old($oldInput, 'cnp'), ENT_QUOTES);
        $cuim = htmlspecialchars($old($oldInput, 'cuim'), ENT_QUOTES);
        $telefon = htmlspecialchars($old($oldInput, 'telefon'), ENT_QUOTES);
        $email = htmlspecialchars($old($oldInput, 'email'), ENT_QUOTES);
        $adresaCorespondenta = htmlspecialchars($old($oldInput, 'adresa_corespondenta'), ENT_QUOTES);
        $institutieMedicala = htmlspecialchars($old($oldInput, 'institutie_medicala'), ENT_QUOTES);
        $institutieAdresa = htmlspecialchars($old($oldInput, 'institutie_adresa'), ENT_QUOTES);
        $institutieActivitate = htmlspecialchars($old($oldInput, 'institutie_activitate'), ENT_QUOTES);
        $institutieActivitateAdresa = htmlspecialchars($old($oldInput, 'institutie_activitate_adresa'), ENT_QUOTES);
        $tipMedic = htmlspecialchars($old($oldInput, 'tip_medic'), ENT_QUOTES);
        $specializare = htmlspecialchars($old($oldInput, 'specializare'), ENT_QUOTES);
        $dataSemnare = htmlspecialchars($old($oldInput, 'data_semnare', $today), ENT_QUOTES);
        $numeSemnatura = htmlspecialchars($old($oldInput, 'nume_semnatura'), ENT_QUOTES);
        $signatureDataUrl = htmlspecialchars($old($oldInput, 'signature_data_url'), ENT_QUOTES);

        /*
         * Datele operatorului și scopul vin din setări (Admin → Utilizatori → Acorduri GDPR; WP-18, GR-03, DB-15), nu din
         * cod. Un câmp necompletat apare ca spațiu de completat (un acord cu datele greșite ale operatorului n-ar avea
         * valoare), iar stilul lui se scrie doar atunci. Varianta textului (`gdpr_formular_varianta`): „medical”
         * (înscrierea la un eveniment medical: CUIM, instituția medicală, tipul medicului, specializarea) sau „general”
         * (un scop oarecare: CUI, compania, funcția, domeniul de activitate). Un site existent își păstrează textul prin
         * înghețarea setărilor.
         */
        $setariGdpr = Settings::all($this->db());
        $lipsesteDate = false;
        $dateOperator = static function (string $cheie) use ($setariGdpr, &$lipsesteDate): string {
            $valoare = trim((string) ($setariGdpr[$cheie] ?? ''));
            if ($valoare !== '') {
                return htmlspecialchars($valoare, ENT_QUOTES);
            }
            $lipsesteDate = true;
            return '<span class="de-completat">&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</span>';
        };
        $medical = trim((string) ($setariGdpr['gdpr_formular_varianta'] ?? '')) === 'medical';
        $scop = $dateOperator('gdpr_scop');
        $operatorNume = $dateOperator('gdpr_operator_nume');
        $operatorSediu = $dateOperator('gdpr_operator_sediu');
        $operatorTelefon = $dateOperator('gdpr_operator_telefon');
        $operatorRegCom = $dateOperator('gdpr_operator_regcom');
        $operatorCui = $dateOperator('gdpr_operator_cui');
        $operatorMarca = $dateOperator('gdpr_operator_marca');
        $operatorReprezentant = $dateOperator('gdpr_operator_reprezentant');
        // Adresa pentru retragerea acordului: a ei, altfel „<operator> - <sediu>”.
        $adresaRetragere = trim((string) ($setariGdpr['gdpr_operator_adresa_retragere'] ?? '')) !== ''
            ? $dateOperator('gdpr_operator_adresa_retragere') : $operatorNume . ' - ' . $operatorSediu;
        $operatorEmail = trim((string) ($setariGdpr['gdpr_operator_email'] ?? ''));
        $legaturaEmail = $operatorEmail !== ''
            ? '<a href="mailto:' . htmlspecialchars($operatorEmail, ENT_QUOTES) . '">' . htmlspecialchars($operatorEmail, ENT_QUOTES) . '</a>'
            : $dateOperator('gdpr_operator_email');
        $frazaScop = $medical
            ? "utilizarea datelor cu caracter personal pentru înscrierea mea la evenimentul medical\n            <strong>{$scop}</strong>,"
            : "prelucrarea datelor mele cu caracter personal în scopul\n            <strong>{$scop}</strong>,";
        $scopSectiuneaII = $medical ? 'pentru înscrierea la evenimentul medical menționat.' : 'în scopul menționat.';
        [$etCuim, $etInstitutie, $etInstitutieAdresa, $etActivitate, $etTipMedic, $etSpecializare] = $medical
            ? ['CUIM', 'DENUMIRE INSTITUȚIE MEDICALĂ', 'ADRESĂ INSTITUȚIE MEDICALĂ', 'DESFĂȘURARE ACTIVITATE (INSTITUȚIE)',
                'TIP MEDIC (primar, specialist, rezident)', 'SPECIALIZARE']
            : ['CUI', 'DENUMIRE COMPANIE', 'ADRESĂ COMPANIE', 'DESFĂȘURARE ACTIVITATE (COMPANIE)', 'FUNCȚIE', 'DOMENIU DE ACTIVITATE'];
        $stilDeCompletat = $lipsesteDate
            ? "        .gdpr-agreement .de-completat{display:inline-block;min-width:150px;border-bottom:1px dashed #94a3b8;vertical-align:baseline}\n"
            : '';

        return <<<HTML
<section id="gdpr-agreement-form" class="gdpr-agreement" data-gdpr-agreement-root="1">
    <style>
        .gdpr-agreement{max-width:980px;margin:0 auto;border:1px solid #d7dee7;background:#fff;padding:26px;border-radius:14px;color:#0f172a}
        .gdpr-agreement h2{margin:0 0 18px;font-size:32px;line-height:1.2;text-align:center}
        .gdpr-agreement h3{margin:22px 0 12px;font-size:32px;line-height:1.2}
        .gdpr-agreement p{margin:0 0 16px;line-height:1.78}
        .gdpr-agreement table{width:100%;border-collapse:collapse;margin:8px 0 16px}
        .gdpr-agreement th,.gdpr-agreement td{border:1px solid #9aa6b2;padding:10px;vertical-align:top}
        .gdpr-agreement th{width:34%;font-weight:700;background:#f8fafc;text-align:left}
        .gdpr-agreement .gdpr-form-error{margin:0 0 14px;padding:10px 12px;border:1px solid #fca5a5;border-radius:10px;background:#fef2f2;color:#991b1b;font:600 14px/1.45 "DM Sans",Arial,sans-serif}
        .gdpr-agreement .inline-fields{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
        .gdpr-agreement input[type="text"],
        .gdpr-agreement input[type="email"],
        .gdpr-agreement input[type="date"],
        .gdpr-agreement textarea,
        .gdpr-agreement select{width:100%;border:1px solid #cbd5e1;border-radius:8px;padding:9px 11px;font:500 14px/1.4 "DM Sans",Arial,sans-serif;box-sizing:border-box}
        .gdpr-agreement textarea{resize:vertical;min-height:60px}
        .gdpr-agreement .line-input{display:inline-flex;min-width:170px;max-width:280px;vertical-align:middle;margin:0 10px 10px 10px}
        .gdpr-agreement .line-input input{margin:0}
        .gdpr-agreement .signature-box{border:1px dashed #64748b;border-radius:10px;padding:10px;background:#f8fafc}
        .gdpr-agreement canvas{width:100%;height:180px;background:#fff;border:1px solid #cbd5e1;border-radius:8px;touch-action:none;display:block}
        .gdpr-agreement .signature-actions{display:flex;justify-content:space-between;align-items:center;gap:8px;margin-top:8px;flex-wrap:wrap}
        .gdpr-agreement .muted{color:#64748b;font-size:13px}
{$stilDeCompletat}        .gdpr-agreement .form-actions{margin-top:18px;display:flex;justify-content:flex-end}
        .gdpr-agreement .bullet-list{margin:0 0 12px 18px}
        .gdpr-agreement .bullet-list li{margin-bottom:6px}
        .gdpr-agreement .bottom-grid{display:grid;gap:16px;grid-template-columns:1fr 1.2fr;margin-top:18px}
        .gdpr-agreement .btn{display:inline-flex;align-items:center;justify-content:center;padding:10px 16px;border-radius:10px;border:1px solid #334155;background:#0f172a;color:#fff;font-weight:600;cursor:pointer}
        .gdpr-agreement .btn.btn-secondary{background:#fff;color:#0f172a}
        @media (max-width:1024px){
            .gdpr-agreement{margin-inline:24px}
        }
        @media (max-width:760px){
            .gdpr-agreement{padding:16px;margin-inline:12px}
            .gdpr-agreement h2{font-size:24px}
            .gdpr-agreement h3{font-size:21px}
            .gdpr-agreement .line-input{min-width:120px;max-width:100%;margin:0 8px 8px 8px}
            .gdpr-agreement .bottom-grid{grid-template-columns:1fr}
        }
    </style>
    <h2>Acord privind utilizarea și procesarea datelor cu caracter personal</h2>
    <form method="post" action="/gdpr-agreements/submit" novalidate>
        <input type="hidden" name="redirect_to" value="{$redirectTo}">
        <div class="gdpr-form-error" data-gdpr-form-error hidden></div>
        <p>
            Subsemnatul/a
            <span class="line-input"><input type="text" name="subiect_nume_complet" value="{$subiectNumeComplet}"></span>,
            legitimat/ă cu CI seria
            <span class="line-input"><input type="text" name="ci_serie" value="{$ciSerie}"></span>
            nr
            <span class="line-input"><input type="text" name="ci_numar" value="{$ciNumar}"></span>,
            eliberată de către
            <span class="line-input"><input type="text" name="ci_emitent" value="{$ciEmitent}"></span>
            la data de
            <span class="line-input"><input type="date" name="ci_data_eliberare" value="{$ciDataEliberare}"></span>,
            denumit în continuare <strong>subiect</strong>, îmi exprim acordul cu privire la {$frazaScop}
            de către operatorul de date cu caracter personal <strong>{$operatorNume}</strong>, persoană juridică română, cu sediul în {$operatorSediu}, telefon {$operatorTelefon}, înregistrată la Registrul Comerțului sub nr. {$operatorRegCom}, cod unic de înregistrare/cod TVA {$operatorCui}, identificată în acest document prin marca <strong>„{$operatorMarca}”</strong>, reprezentată legal prin {$operatorReprezentant}, în calitate de <strong>beneficiar</strong>, cunoscând următoarele:
        </p>

        <h3>I. Date procesate</h3>
        <table>
            <tbody>
            <tr><th>NUME</th><td><input type="text" name="nume" value="{$nume}"></td></tr>
            <tr><th>PRENUME</th><td><input type="text" name="prenume" value="{$prenume}"></td></tr>
            <tr><th>CNP</th><td><input type="text" name="cnp" inputmode="numeric" maxlength="13" value="{$cnp}"></td></tr>
            <tr><th>{$etCuim}</th><td><input type="text" name="cuim" value="{$cuim}"></td></tr>
            <tr><th>TELEFON</th><td><input type="text" name="telefon" value="{$telefon}"></td></tr>
            <tr><th>EMAIL</th><td><input type="email" name="email" value="{$email}"></td></tr>
            <tr><th>ADRESĂ DE CORESPONDENȚĂ</th><td><textarea name="adresa_corespondenta">{$adresaCorespondenta}</textarea></td></tr>
            <tr><th>{$etInstitutie}<br><small>DESFĂȘURARE ACTIVITATE</small></th><td><textarea name="institutie_medicala">{$institutieMedicala}</textarea></td></tr>
            <tr><th>{$etInstitutieAdresa}<br><small>DESFĂȘURARE ACTIVITATE</small></th><td><textarea name="institutie_adresa">{$institutieAdresa}</textarea></td></tr>
            <tr><th>{$etActivitate}</th><td><input type="text" name="institutie_activitate" value="{$institutieActivitate}"></td></tr>
            <tr><th>DESFĂȘURARE ACTIVITATE (ADRESĂ)</th><td><input type="text" name="institutie_activitate_adresa" value="{$institutieActivitateAdresa}"></td></tr>
            <tr><th>{$etTipMedic}</th><td><input type="text" name="tip_medic" value="{$tipMedic}"></td></tr>
            <tr><th>{$etSpecializare}</th><td><input type="text" name="specializare" value="{$specializare}"></td></tr>
            </tbody>
        </table>

        <h3>II. Scopul în care va fi utilizat consimțământul</h3>
        <p>Datele cu caracter personal vor fi utilizate strict {$scopSectiuneaII}</p>

        <h3>III. Drepturile subiectului</h3>
        <p>Subiectul este protejat de către Regulamentul nr. 679/2016 privind protecția persoanelor fizice în ceea ce privește prelucrarea datelor cu caracter personal și privind libera circulație a acestor date și de abrogare a Directivei 95/46/CE (Regulament General privind protecția datelor) și are dreptul de a solicita în orice moment:</p>
        <ul class="bullet-list">
            <li>Informarea și consultarea informațiilor vizate;</li>
            <li>Actualizarea informațiilor vizate;</li>
            <li>Ștergerea informațiilor vizate;</li>
            <li>Restricționarea și opunerea în prelucrarea informațiilor vizate.</li>
        </ul>

        <h3>IV. Valabilitate</h3>
        <p>Prezentul consimțământ este valabil până la retragerea expresă a acestuia, în formă scrisă prin utilizarea serviciilor poștale la {$adresaRetragere} sau prin utilizarea serviciilor de poștă electronică la adresa {$legaturaEmail}.</p>

        <h3>V. Declarație</h3>
        <p>Subiectul își exprimă consimțământul în favoarea beneficiarului cu privire la utilizarea neremunerată a datelor cu caracter personal descrise mai sus. Utilizarea datelor cu caracter personal, al imaginilor fotografice, înregistrărilor audio și video în alte scopuri decât cele descrise mai sus sau pentru comercializarea prin transferul datelor cu caracter personal, al imaginilor către alți terți decât cei menționați este strict interzisă.</p>

        <div class="bottom-grid">
            <div class="field">
                <label for="gdpr-data-semnare"><strong>Data</strong></label>
                <input id="gdpr-data-semnare" type="date" name="data_semnare" value="{$dataSemnare}">
            </div>
            <div class="field">
                <label><strong>Numele în clar și semnătura subiectului</strong></label>
                <input type="text" name="nume_semnatura" placeholder="Nume complet" value="{$numeSemnatura}">
                <div class="signature-box">
                    <canvas data-signature-canvas width="760" height="220"></canvas>
                    <div class="signature-actions">
                        <small class="muted">Semnează cu degetul pe tabletă în chenarul de mai sus.</small>
                        <button class="btn btn-secondary" type="button" data-signature-clear="1">Șterge semnătura</button>
                    </div>
                </div>
                <input type="hidden" name="signature_data_url" value="{$signatureDataUrl}" data-signature-output="1">
            </div>
        </div>

        <div class="form-actions">
            <button class="btn" type="submit">Salvează</button>
        </div>
    </form>
    <script>
        (() => {
            const root = document.querySelector('[data-gdpr-agreement-root="1"]');
            if (!(root instanceof HTMLElement) || root.dataset.gdprSignatureReady === '1') {
                return;
            }
            root.dataset.gdprSignatureReady = '1';
            const form = root.querySelector('form');
            const canvas = root.querySelector('[data-signature-canvas]');
            const output = root.querySelector('[data-signature-output]');
            const errorBox = root.querySelector('[data-gdpr-form-error]');
            const nameInput = form?.querySelector('[name="nume_semnatura"]');
            const cnpInput = form?.querySelector('[name="cnp"]');
            const emailInput = form?.querySelector('[name="email"]');
            const clearBtn = root.querySelector('[data-signature-clear]');
            if (!(form instanceof HTMLFormElement) || !(canvas instanceof HTMLCanvasElement) || !(output instanceof HTMLInputElement)) {
                return;
            }
            const showError = (message) => {
                if (!(errorBox instanceof HTMLElement)) {
                    return;
                }
                errorBox.textContent = String(message || 'Completează câmpurile obligatorii.');
                errorBox.hidden = false;
                if (typeof window.scrollTo === 'function') {
                    window.requestAnimationFrame(() => {
                        const top = Math.max(0, window.scrollY + root.getBoundingClientRect().top - 20);
                        window.scrollTo({
                            top,
                            behavior: 'smooth',
                        });
                    });
                }
            };
            const clearError = () => {
                if (!(errorBox instanceof HTMLElement)) {
                    return;
                }
                errorBox.hidden = true;
                errorBox.textContent = '';
            };
            const ctx = canvas.getContext('2d');
            if (!ctx) {
                return;
            }
            let drawing = false;
            let persistedSignature = output.value.trim();
            let hasInk = persistedSignature !== '';
            let hasRenderedSignature = false;
            let lastPoint = null;
            const resizeCanvas = () => {
                const ratio = Math.max(1, window.devicePixelRatio || 1);
                const rect = canvas.getBoundingClientRect();
                const backup = hasRenderedSignature ? canvas.toDataURL('image/png') : persistedSignature;
                canvas.width = Math.max(320, Math.round(rect.width * ratio));
                canvas.height = Math.max(140, Math.round(rect.height * ratio));
                ctx.setTransform(1, 0, 0, 1, 0, 0);
                ctx.scale(ratio, ratio);
                ctx.lineWidth = 2;
                ctx.lineCap = 'round';
                ctx.lineJoin = 'round';
                ctx.strokeStyle = '#0f172a';
                ctx.fillStyle = '#ffffff';
                ctx.fillRect(0, 0, rect.width, rect.height);
                if (backup !== '') {
                    const image = new Image();
                    image.onload = () => {
                        ctx.drawImage(image, 0, 0, rect.width, rect.height);
                        output.value = canvas.toDataURL('image/png');
                        persistedSignature = output.value;
                        hasInk = true;
                        hasRenderedSignature = true;
                    };
                    image.src = backup;
                }
            };
            const pointFromEvent = (event) => {
                const rect = canvas.getBoundingClientRect();
                return {
                    x: event.clientX - rect.left,
                    y: event.clientY - rect.top,
                };
            };
            const begin = (event) => {
                drawing = true;
                lastPoint = pointFromEvent(event);
                event.preventDefault();
            };
            const move = (event) => {
                if (!drawing || !lastPoint) {
                    return;
                }
                const next = pointFromEvent(event);
                ctx.beginPath();
                ctx.moveTo(lastPoint.x, lastPoint.y);
                ctx.lineTo(next.x, next.y);
                ctx.stroke();
                lastPoint = next;
                hasInk = true;
                output.value = canvas.toDataURL('image/png');
                persistedSignature = output.value;
                hasRenderedSignature = true;
                clearError();
                event.preventDefault();
            };
            const end = () => {
                if (!drawing) {
                    return;
                }
                drawing = false;
                lastPoint = null;
                if (hasInk) {
                    output.value = canvas.toDataURL('image/png');
                    persistedSignature = output.value;
                    hasRenderedSignature = true;
                }
            };
            canvas.addEventListener('pointerdown', begin);
            canvas.addEventListener('pointermove', move);
            canvas.addEventListener('pointerup', end);
            canvas.addEventListener('pointerleave', end);
            clearBtn?.addEventListener('click', () => {
                hasInk = false;
                hasRenderedSignature = false;
                persistedSignature = '';
                output.value = '';
                resizeCanvas();
            });
            if (nameInput instanceof HTMLInputElement) {
                nameInput.addEventListener('input', clearError);
            }
            if (cnpInput instanceof HTMLInputElement) {
                cnpInput.addEventListener('input', () => {
                    clearError();
                    cnpInput.value = cnpInput.value.replace(/[^\d]/g, '').slice(0, 13);
                });
            }
            if (emailInput instanceof HTMLInputElement) {
                emailInput.addEventListener('input', clearError);
            }
            form.addEventListener('submit', (event) => {
                const nameValue = nameInput instanceof HTMLInputElement ? nameInput.value.trim() : '';
                const cnpValue = cnpInput instanceof HTMLInputElement ? cnpInput.value.trim() : '';
                const emailValue = emailInput instanceof HTMLInputElement ? emailInput.value.trim() : '';
                if (nameValue === '') {
                    event.preventDefault();
                    showError('Câmpul „Numele în clar și semnătura subiectului” este obligatoriu.');
                    return;
                }
                if (cnpValue !== '' && !/^\d{13}$/.test(cnpValue)) {
                    event.preventDefault();
                    showError('CNP-ul trebuie să conțină exact 13 cifre.');
                    return;
                }
                if (emailInput instanceof HTMLInputElement && emailValue !== '' && !emailInput.checkValidity()) {
                    event.preventDefault();
                    showError('Adresa de email nu este validă.');
                    return;
                }
                if (!hasInk || output.value.trim() === '') {
                    event.preventDefault();
                    showError('Semnătura este obligatorie.');
                    return;
                }
                clearError();
            });
            window.addEventListener('resize', () => {
                resizeCanvas();
            });
            resizeCanvas();
        })();
    </script>
</section>
HTML;
    }

    private function renderCheckoutSuccessOrderInfoSection(
        string $orderNumber,
        ?float $orderTotal = null,
        string $orderCurrency = 'RON',
        string $orderEmail = '',
        bool $estePrecomanda = false
    ): string {
        $safeOrderNumber = trim($orderNumber);
        $safeCurrency = trim($orderCurrency) !== '' ? strtoupper(trim($orderCurrency)) : 'RON';

        // The label (text before ":") is non-selectable so dragging selects only the value.
        $labelStyle = 'user-select:none;-webkit-user-select:none;-moz-user-select:none;';
        $row = static function (string $label, string $value) use ($labelStyle): string {
            return '<p><strong style="' . $labelStyle . '">' . htmlspecialchars($label, ENT_QUOTES) . ': </strong>'
                . '<span class="order-info-value">' . htmlspecialchars($value, ENT_QUOTES) . '</span></p>';
        };

        $html = '<div class="checkout-success-order-info" data-checkout-success-order-info="1">'
            . $row('Număr comandă', $safeOrderNumber);
        if ($orderTotal !== null) {
            $html .= $row('Suma comenzii', number_format($orderTotal, 2, ',', '.'))
                . $row('Valută', $safeCurrency);
        }
        if (trim($orderEmail) !== '') {
            $html .= $row('Email', trim($orderEmail));
        }
        if ($estePrecomanda) {
            $html .= self::notaPrecomandaHtml();
        }
        $html .= '</div>';

        return $html;
    }

    /**
     * Mențiunea care îi spune clientului că a comandat marfă care încă n-a venit.
     *
     * Apare peste tot unde omul se uită după ce a apăsat butonul: în coș, în
     * checkout și pe pagina de confirmare. O precomandă neanunțată e o comandă
     * despre care clientul crede că pleacă mâine.
     */
    private static function notaPrecomandaHtml(): string
    {
        return '<div style="margin:14px 0 0;padding:12px 14px;border:1px solid #fcd34d;'
            . 'border-left:4px solid #f59e0b;border-radius:8px;background:#fffbeb;color:#78350f;'
            . 'font-size:13px;line-height:1.5;">'
            . '<strong style="display:block;margin-bottom:4px;">⏳ Comanda conține produse în precomandă</strong>'
            . 'Le-ai rezervat acum, dar comanda pleacă într-un singur colet, când ajunge și '
            . 'marfa aflată în precomandă — deci așteaptă și restul produselor. '
            . 'Te anunțăm pe email în momentul expedierii.'
            . '</div>';
    }

    private function claimPendingLoyaltyPointsForUser(PDO $db, int $userId): int
    {
        // Revizuirea WP-25 (G-M4): punctele comenzilor fără cont (și legarea lor de cont) doar pentru o adresă dovedită;
        // altfel le revendică linkul de confirmare cerut din cont (App\Support\ConfirmareEmail::marcheazaConfirmat).
        if ($userId <= 0 || !\App\Support\ConfirmareEmail::confirmat($db, $userId)) {
            return 0;
        }

        $stmt = $db->prepare('SELECT email FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $userId]);
        $email = strtolower(trim((string) ($stmt->fetchColumn() ?: '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 0;
        }

        return LoyaltyService::claimPendingPointsByEmail($db, $userId, $email);
    }

    private function loadReviewFormProducts(?PDO $db): array
    {
        if (!$db instanceof PDO) {
            return [];
        }

        try {
            $stmt = $db->query(
                'SELECT id, name
                 FROM products
                 WHERE deleted_at IS NULL AND is_active = 1
                 ORDER BY name ASC, id DESC
                 LIMIT 600'
            );
            $rows = $stmt ? ($stmt->fetchAll() ?: []) : [];
        } catch (Throwable) {
            try {
                $stmt = $db->query(
                    'SELECT id, name
                     FROM products
                     WHERE deleted_at IS NULL
                     ORDER BY name ASC, id DESC
                     LIMIT 600'
                );
                $rows = $stmt ? ($stmt->fetchAll() ?: []) : [];
            } catch (Throwable) {
                $rows = [];
            }
        }

        $products = [];
        // Fără pachete, cu bifa „Recenziile se pot da și la pachete” scoasă (altfel lista e cea de dinainte).
        $faraRecenzii = \App\Support\RecenziiPachete::ascunse($db);
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            $name = trim((string) ($row['name'] ?? ''));
            if ($id <= 0 || $name === '' || isset($faraRecenzii[$id])) {
                continue;
            }
            $products[] = [
                'id' => $id,
                'name' => $name,
            ];
        }
        return $products;
    }

    private function requestBlogPostsPage(): int
    {
        $page = (int) ($_GET['page'] ?? $_GET['blog_page'] ?? 1);
        return max(1, $page);
    }

    private function blogPostsPaginationUrl(int $page): string
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/blog'), PHP_URL_PATH);
        $path = trim($path) !== '' ? $path : '/blog';
        $page = max(1, $page);

        $query = $_GET;
        if (!is_array($query)) {
            $query = [];
        }
        unset($query['page'], $query['blog_page']);
        if ($page > 1) {
            $query['page'] = $page;
        }

        return $path . ($query !== [] ? ('?' . http_build_query($query)) : '');
    }

    private function renderAccountSection(array $state): string
    {
        $orders = is_array($state['orders'] ?? null) ? $state['orders'] : [];
        $addresses = is_array($state['addresses'] ?? null) ? $state['addresses'] : [];
        $latestOrder = [];
        if ($orders !== [] && is_array($orders[0])) {
            $latestOrder = $orders[0];
        }
        $settingsCardRows = [
            [
                'label' => 'Limbă',
                'description' => 'Limba interfeței',
                'value' => 'Română',
            ],
            [
                'label' => 'Monedă',
                'description' => 'Moneda afișată',
                'value' => 'RON (lei)',
            ],
        ];

        return $this->renderPhpView('site/components/account-section', [
            // WP-25 (G-M4): rândul „Ai comenzi mai vechi…” la un cont neconfirmat cu comenzi fără cont.
            'comenziAscunse' => (int) ($state['comenzi_ascunse'] ?? 0),
            'textComenziAscunse' => (string) ($state['text_comenzi_ascunse'] ?? ''),
            // WP-25 (VT-X3): tab-urile și statisticile pluginurilor.
            'taburiPlugin' => $state['taburi_plugin'] ?? [],
            'tabPluginHtml' => (string) ($state['tab_plugin_html'] ?? ''),
            'statisticiPlugin' => $state['statistici_plugin'] ?? [],
            'loyaltyEnabled' => !empty($state['loyalty_enabled']),
            'customer' => $state['customer'] ?? null,
            'orders' => $orders,
            'addresses' => $addresses,
            'accountSection' => $state['account_section'] ?? 'profile',
            'ordersCount' => $state['orders_count'] ?? 0,
            'loyaltyPoints' => $state['loyalty_points'] ?? 0,
            'latestOrderDateLabel' => $state['last_order_label'] ?? '-',
            'membershipLabel' => $state['membership_label'] ?? '-',
            'fullName' => $state['full_name'] ?? '',
            'email' => $state['email'] ?? '',
            'phone' => $state['phone'] ?? '',
            'avatarInitials' => $state['avatar_initials'] ?? 'CL',
            'latestOrder' => $latestOrder,
            'pointsHistory' => $state['loyalty_transactions'] ?? [],
            'profileEdit' => !empty($state['profile_edit']),
            'settingsCardRows' => $settingsCardRows,
        ]);
    }

    private function buildAccountSectionState(?PDO $db): array
    {
        $state = [
            'is_logged_in' => false,
            'customer' => null,
            'orders' => [],
            'addresses' => [],
            'loyalty_transactions' => [],
            'orders_count' => 0,
            'loyalty_points' => 0,
            'membership_label' => '-',
            'last_order_label' => '-',
            'full_name' => '',
            'email' => '',
            'phone' => '',
            'avatar_initials' => 'CL',
            'account_section' => 'profile',
            'profile_edit' => false,
            'loyalty_enabled' => true,
        ];
        if (!$db instanceof PDO) {
            return $state;
        }
        $this->ensureCustomerSchema($db);
        // Punctele din cont: doar cu pluginul „Puncte de fidelitate” pe site.
        $state['loyalty_enabled'] = !empty(LoyaltyService::config(Settings::all($db))['enabled']) && \App\Support\Plugins::vizibil('fidelitate');

        $customer = CustomerAuth::user($db);
        if (!is_array($customer)) {
            return $state;
        }
        $state['is_logged_in'] = true;
        $state['customer'] = $customer;

        $email = trim((string) ($customer['email'] ?? ''));
        $userId = (int) ($customer['id'] ?? 0);
        // WP-25 (G-M4, OD-47): ca în account(), comenzile fără cont doar după confirmarea adresei.
        [$comenziAle, $parametriComenzi] = \App\Support\ConfirmareEmail::conditieComenzi($db, $userId, $email);
        $ordersStmt = $db->prepare(
            'SELECT id, order_number, status, payment_status, total, created_at,
                    billing_first_name, billing_last_name, billing_phone, billing_email,
                    billing_address_line1, billing_address_line2, billing_city, billing_county, billing_postcode
             FROM orders
             WHERE deleted_at IS NULL
               AND ' . $comenziAle . '
             ORDER BY id DESC
             LIMIT 200'
        );
        $ordersStmt->execute($parametriComenzi);
        $orders = $ordersStmt->fetchAll() ?: [];
        // Pluginul cadouri_checkout: numele cadoului ales, doar pe comenzile cu cadou (celelalte rânduri rămân cum erau).
        $orders = \App\Support\CadouriCheckout::cuNumeCadou($db, $orders);
        $state['comenzi_ascunse'] = \App\Support\ConfirmareEmail::comenziAscunse($db, $userId, $email);
        $state['text_comenzi_ascunse'] = $this->textComenziAscunse(Settings::all($db));
        $addresses = $this->loadCustomerAddresses($db, $userId);

        $firstName = trim((string) ($customer['first_name'] ?? ''));
        $lastName = trim((string) ($customer['last_name'] ?? ''));
        // Numele generat la înregistrarea doar cu email se afișează ca email.
        $fullName = \App\Support\CustomerDisplay::nume($firstName, $lastName, $email);
        $state['orders'] = $orders;
        $state['addresses'] = $addresses;
        $state['loyalty_transactions'] = LoyaltyService::userTransactions($db, $userId, 120);
        $state['orders_count'] = count($orders);
        $state['loyalty_points'] = max(0, (int) ($customer['loyalty_points'] ?? 0));
        $state['membership_label'] = $this->formatAccountMonthYear((string) ($customer['created_at'] ?? ''));
        $state['last_order_label'] = $orders !== []
            ? $this->formatAccountShortDate((string) ($orders[0]['created_at'] ?? ''))
            : '-';
        $state['full_name'] = $fullName;
        $state['email'] = $email;
        $state['phone'] = trim((string) ($customer['phone'] ?? ''));
        $state['avatar_initials'] = \App\Support\CustomerDisplay::initiale($firstName, $lastName, $email);

        $section = trim((string) ($_GET['section'] ?? 'profile'));
        // WP-25 (VT-X3): tab-urile pluginurilor, ca în account().
        $taburiCont = $this->taburiCont($db, $customer, $section);
        $state['taburi_plugin'] = $taburiCont['taburi'];
        $state['tab_plugin_html'] = $taburiCont['html'];
        $state['statistici_plugin'] = $taburiCont['statistici'];
        if (!in_array($section, array_merge(['profile', 'orders', 'addresses', 'points', 'settings'], array_keys($taburiCont['taburi'])), true)) {
            $section = 'profile';
        }
        $editRaw = trim((string) ($_GET['edit'] ?? ''));
        $profileEdit = $section === 'profile' && in_array(mb_strtolower($editRaw), ['1', 'true', 'da', 'yes'], true);
        $state['account_section'] = $section;
        $state['profile_edit'] = $profileEdit;

        return $state;
    }

    private function formatAccountMonthYear(string $rawDate): string
    {
        $timestamp = strtotime($rawDate);
        if ($timestamp === false) {
            return '-';
        }
        $months = [
            1 => 'Ianuarie',
            2 => 'Februarie',
            3 => 'Martie',
            4 => 'Aprilie',
            5 => 'Mai',
            6 => 'Iunie',
            7 => 'Iulie',
            8 => 'August',
            9 => 'Septembrie',
            10 => 'Octombrie',
            11 => 'Noiembrie',
            12 => 'Decembrie',
        ];
        $monthIndex = (int) date('n', $timestamp);
        $year = (int) date('Y', $timestamp);
        $month = $months[$monthIndex] ?? date('F', $timestamp);
        return $month . ' ' . $year;
    }

    private function formatAccountShortDate(string $rawDate): string
    {
        $timestamp = strtotime($rawDate);
        if ($timestamp === false) {
            return '-';
        }
        $months = [
            1 => 'Ian',
            2 => 'Feb',
            3 => 'Mar',
            4 => 'Apr',
            5 => 'Mai',
            6 => 'Iun',
            7 => 'Iul',
            8 => 'Aug',
            9 => 'Sep',
            10 => 'Oct',
            11 => 'Noi',
            12 => 'Dec',
        ];
        $day = (int) date('j', $timestamp);
        $monthIndex = (int) date('n', $timestamp);
        $month = $months[$monthIndex] ?? date('M', $timestamp);
        return $day . ' ' . $month;
    }

    /**
     * Magazinul oferă FANbox ȘI are puncte în nomenclator? Fără puncte,
     * opțiunea ar fi o promisiune goală în checkout.
     */
    private function fanboxDisponibil(): bool
    {
        $db = $this->db();
        if (!\App\Support\ShippingPricing::fanboxPentruComenziNoi($this->cachedSettings($db))) {
            return false;
        }
        return \App\Support\FanLockers::numar($db) > 0;
    }

    /** Prețul de livrare la FANbox, când prețurile fixe sunt active. */
    private function fanboxPret(): ?float
    {
        $settings = $this->cachedSettings($this->db());
        return \App\Support\ShippingPricing::pretDeBaza($settings, true);
    }

    /**
     * Coșul a trecut deja de pragul de transport gratuit?
     *
     * Pragul se aplică la fel și la livrarea în FANbox — calculul o face
     * dintotdeauna —, dar eticheta opțiunii arăta tariful fix indiferent de
     * coș, iar clienții citeau de acolo că pragul nu se aplică la FANbox.
     */
    private function fanboxGratuit(array $summary): bool
    {
        $settings = $this->cachedSettings($this->db());
        if (!\App\Support\ShippingPricing::esteActiv($settings)) {
            return false;
        }
        return !$this->requiresFanLiveShippingCharge($settings, $summary);
    }

    private function renderCheckoutSection(array $summary, array $values, array $fanCounties, bool $isLoggedIn = false): string
    {
        // Magazinul „se oprește”: comenzile începute se termină, dar nu se mai
        // pot plasa altele noi. Formularul lasă locul unui mesaj.
        if (!\App\Support\Plugins::permiteInceput('magazin')) {
            return $this->renderPhpView('site/components/checkout-inchis', []);
        }
        return $this->renderPhpView('site/components/checkout-form', [
            'summary' => $summary,
            'values' => $values,
            'cardMethods' => $this->metodeCardActive(),
            'opActiv' => $this->opActiv(),
            'fanCounties' => $fanCounties,
            'localitiesEndpoint' => self::FAN_LOCALITIES_API_ENDPOINT,
            'shippingQuoteEndpoint' => self::CHECKOUT_SHIPPING_QUOTE_API_ENDPOINT,
            'isLoggedIn' => $isLoggedIn,
            'antiBot' => $this->issueCheckoutAntiBotPayload(),
            'fanboxDisponibil' => $this->fanboxDisponibil(),
            'fanboxAles' => \App\Support\CheckoutCalculator::fanboxAles(),
            'fanboxPret' => $this->fanboxPret(),
            'fanboxGratuit' => $this->fanboxGratuit($summary),
            // Ridicarea personală de la sediu (Setări livrare, portul 807058e): bifa, adresa și programul. Cu opțiunea
            // oprită, formularul e exact cel de dinainte.
            'ridicareDisponibila' => \App\Support\RidicarePersonala::activa($this->cachedSettings($this->db())),
            // Ridicarea configurată (adresa scrisă), chiar cu bifa oprită: scriptul și stilurile ei în pagină, ca în codul vechi.
            'ridicareSchelet' => \App\Support\RidicarePersonala::configurata($this->cachedSettings($this->db())),
            'ridicareAleasa' => \App\Support\RidicarePersonala::aleasa($this->cachedSettings($this->db())),
            'ridicareAdresa' => \App\Support\RidicarePersonala::adresa($this->cachedSettings($this->db())),
            'ridicareProgram' => \App\Support\RidicarePersonala::program($this->cachedSettings($this->db())),
            'previewMode' => false,
            'checkoutInstanceId' => 'checkout-live',
            // Caseta + bifa obligatorie pentru produsele cu avertisment; gol = nimic în pagină.
            'avertismente' => AvertismentProduse::pentruCos($this->db(), (array) ($summary['lines'] ?? [])),
            // Pluginul cadouri_checkout: alegerea cadoului, compactă, în rezumat (null = formularul de dinainte).
            'stareCadouri' => \App\Support\CadouriCheckout::stare($this->db(), $summary),
        ]);
    }

    private function renderCartSection(
        array $summary,
        array $quantityUi,
        bool $isLoggedIn = false,
        bool $previewMode = false
    ): string
    {
        return $this->renderPhpView('site/cart', [
            'summary' => $summary,
            'quantityUi' => $quantityUi,
            'isLoggedIn' => $isLoggedIn,
            'previewMode' => $previewMode,
            // Pluginul cadouri_checkout: cadourile de sub produse și cuponul mutat în sumar (null = pagina de dinainte).
            'stareCadouri' => $previewMode ? null : \App\Support\CadouriCheckout::stare($this->db(), $summary),
        ]);
    }

    private function buildCartRenderState(?PDO $db): array
    {
        $settings = Settings::all($db);
        $summary = CheckoutCalculator::buildSummary($db, $settings);
        if ($summary['coupon_error'] !== null && Cart::coupon() !== null) {
            Cart::clearCoupon();
            Flash::set('error', $summary['coupon_error']);
            $summary = CheckoutCalculator::buildSummary($db, $settings);
        }
        if (($summary['points']['error'] ?? null) !== null && Cart::pointsRequested() > 0) {
            Cart::clearPointsRequest();
            Flash::set('error', (string) ($summary['points']['error'] ?? 'Nu am putut aplica punctele.'));
            $summary = CheckoutCalculator::buildSummary($db, $settings);
        }
        return [
            'summary' => $summary,
            'quantity_ui' => [
                'style' => in_array((string) ($settings['store_quantity_control_style'] ?? 'default'), ['default', 'stepper'], true)
                    ? (string) ($settings['store_quantity_control_style'] ?? 'default')
                    : 'default',
                'apply_cart_page' => (string) ($settings['store_quantity_apply_cart_page'] ?? '0') === '1',
            ],
            'is_logged_in' => CustomerAuth::check(),
        ];
    }

    private function buildCheckoutRenderState(?PDO $db): array
    {
        if ($db instanceof PDO) {
            $this->ensureCustomerSchema($db);
        }
        $settings = Settings::all($db);
        // Ridicarea de la sediu oprită din setări între timp: bifa rămasă în sesiune nu mai are ce face (și nu mai e
        // arătată), deci se uită.
        if (!\App\Support\RidicarePersonala::activa($settings)) {
            \App\Support\RidicarePersonala::alege(false);
        }
        $summary = CheckoutCalculator::buildSummary($db, $settings);
        if ($summary['coupon_error'] !== null && Cart::coupon() !== null) {
            Cart::clearCoupon();
            Flash::set('error', $summary['coupon_error']);
            $summary = CheckoutCalculator::buildSummary($db, $settings);
        }
        if (($summary['points']['error'] ?? null) !== null && Cart::pointsRequested() > 0) {
            Cart::clearPointsRequest();
            Flash::set('error', (string) ($summary['points']['error'] ?? 'Nu am putut aplica punctele.'));
            $summary = CheckoutCalculator::buildSummary($db, $settings);
        }

        $values = is_array($_SESSION['checkout_form'] ?? null) ? (array) $_SESSION['checkout_form'] : [];
        if ($db instanceof PDO) {
            $user = CustomerAuth::user($db);
            if (is_array($user)) {
                // Conturile făcute doar cu email + parolă au numele generic
                // „Client Nou". Precompletat în checkout, clientul trecea peste
                // el fără să observe și numele generic ajungea pe comandă (și
                // de acolo în ERP). Lăsăm câmpurile goale: sunt obligatorii,
                // deci își scrie numele adevărat.
                $numeGenerat = \App\Support\CustomerDisplay::esteNumeGenerat(
                    (string) ($user['first_name'] ?? ''),
                    (string) ($user['last_name'] ?? '')
                );
                $defaults = [
                    'billing_first_name' => $numeGenerat ? '' : (string) ($user['first_name'] ?? ''),
                    'billing_last_name' => $numeGenerat ? '' : (string) ($user['last_name'] ?? ''),
                    'billing_phone' => (string) ($user['phone'] ?? ''),
                    'billing_email' => (string) ($user['email'] ?? ''),
                ];
                foreach ($defaults as $key => $value) {
                    if (!isset($values[$key]) || trim((string) $values[$key]) === '') {
                        $values[$key] = $value;
                    }
                }
            }
        }

        $selectedCounty = trim((string) ($values['billing_county'] ?? ($summary['county'] ?? Cart::county())));
        if ($selectedCounty !== '') {
            $summary['county'] = $selectedCounty;
        }
        $pretFixActiv = \App\Support\ShippingPricing::esteActiv($settings);
        if ($pretFixActiv || \App\Support\ShippingPricing::tarifLiveFan($settings)) {
            $previewBilling = [
                'billing_county' => $selectedCounty,
                'billing_city' => trim((string) ($values['billing_city'] ?? '')),
                'billing_street' => trim((string) ($values['billing_street'] ?? '')),
                'billing_street_no' => trim((string) ($values['billing_street_no'] ?? '')),
                'billing_postcode' => trim((string) ($values['billing_postcode'] ?? '')),
            ];
            // Tariful FAN are nevoie de adresa completă; prețul fix nu — el se
            // știe din prima, iar localitatea doar decide taxa de km suplimentari.
            $previewShipping =
                $pretFixActiv || $this->isFanShippingAddressComplete($previewBilling)
                    ? $this->resolveFanLiveShipping($settings, $summary, $previewBilling)
                    : null;
            $summary['shipping'] = $previewShipping ?? 0.0;
            $summary['total'] = max(
                0,
                (float) ($summary['subtotal'] ?? 0)
                    - (float) ($summary['discount'] ?? 0)
                    - (float) ($summary['points_discount'] ?? 0.0)
                    + (float) ($summary['shipping'] ?? 0.0)
                    + (float) ($summary['vat_additional'] ?? 0.0)
            );
        }

        return [
            'summary' => $summary,
            'values' => $values,
            'fan_counties' => $this->loadFanCounties($db),
            'is_logged_in' => CustomerAuth::check(),
        ];
    }

    private function loadFanCounties(?PDO $db): array
    {
        if (!$db instanceof PDO) {
            return [];
        }
        $this->ensureFanLocalitiesSchema($db);
        try {
            $stmt = $db->query('SELECT county FROM fan_localities GROUP BY county ORDER BY county ASC');
            $rows = $stmt ? ($stmt->fetchAll() ?: []) : [];
            $counties = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $county = trim((string) ($row['county'] ?? ''));
                if ($county !== '') {
                    $counties[] = $county;
                }
            }
            return array_values(array_unique($counties));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Condițiile de filtrare pentru listarea de blog: categorie, etichetă și
     * căutare liberă.
     *
     * `$colatie` e trucul prin care „sanatate" găsește și „sănătate": comparăm
     * într-o colație care ignoră diacriticele. Nu orice server o acceptă pe
     * orice coloană, de aceea apelantul reîncearcă fără ea.
     *
     * @param array{category?: string, tag?: string, q?: string} $filtru
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function blogPostsFilterSql(array $filtru, string $colatie): array
    {
        $conditii = '';
        $parametri = [];

        $categorie = trim((string) ($filtru['category'] ?? ''));
        if ($categorie !== '') {
            $conditii .= ' AND EXISTS (
                    SELECT 1 FROM blog_post_categories pc
                    INNER JOIN blog_categories c ON c.id = pc.category_id
                    WHERE pc.post_id = p.id AND c.slug = :filtruCategorie
                 )';
            $parametri['filtruCategorie'] = $categorie;
        }

        $eticheta = trim((string) ($filtru['tag'] ?? ''));
        if ($eticheta !== '') {
            $conditii .= ' AND EXISTS (
                    SELECT 1 FROM blog_post_tags pt
                    INNER JOIN blog_tags t ON t.id = pt.tag_id
                    WHERE pt.post_id = p.id AND t.slug = :filtruEticheta
                 )';
            $parametri['filtruEticheta'] = $eticheta;
        }

        $cautare = trim((string) ($filtru['q'] ?? ''));
        if ($cautare !== '') {
            // Revizuirea WP-24: la cine nu e membru activ, un articol doar pentru membri se potrivește doar după titlu și
            // rezumat (textul lui nu se arată, deci nici nu se caută în el; altfel căutarea ar dezvălui ce conține).
            $dbCautare = Database::connection([]);
            $faraTextRestrictionat = $dbCautare instanceof PDO && \App\Support\AccesMembri::areColoana($dbCautare, 'blog_posts')
                && \App\Support\AccesMembri::membriPeSite() && !\App\Support\AccesMembri::membruActiv($dbCautare)
                ? ' AND p.requires_active_account = 0' : '';
            $conditii .= ' AND (p.title' . $colatie . ' LIKE :filtruCautare'
                . ' OR p.excerpt' . $colatie . ' LIKE :filtruCautare'
                . ' OR (p.content' . $colatie . ' LIKE :filtruCautare' . $faraTextRestrictionat . '))';
            $parametri['filtruCautare'] = '%' . $cautare . '%';
        }

        return [$conditii, $parametri];
    }

    /**
     * @param array{category?: string, tag?: string, q?: string} $filtru
     */
    private function loadPublishedBlogPosts(?PDO $db, int $limit = 24, int $offset = 0, array $filtru = []): array
    {
        if (!$db instanceof PDO) {
            return [];
        }
        $this->ensureOptionalPageSchema($db);
        $safeLimit = max(1, min(60, $limit));
        $safeOffset = max(0, $offset);

        // Blogul avansat (Biovitality 263b520) dă și categoria fiecărui articol (în /api/blog/posts, pentru șabloanele
        // care o citesc); fără el, lista e cea de dinainte.
        $cuCategoria = \App\Support\BlogAvansat::pornit($this->cachedSettings($db)) ? 'p.category, ' : '';
        foreach ([self::BLOG_SEARCH_COLLATION, ''] as $colatie) {
            [$conditii, $parametri] = $this->blogPostsFilterSql($filtru, $colatie);
            try {
                $stmt = $db->prepare(
                    'SELECT p.id, p.title, p.slug, p.excerpt, p.content, p.reading_minutes, p.published_at,
                            ' . $cuCategoria . 'p.featured_image_url AS cover_image_url, COALESCE(a.name, "") AS author_name,
                            COALESCE(a.avatar_url, "") AS author_avatar_url' . \App\Support\AccesMembri::coloanaSql($db, 'p') . '
                     FROM blog_posts p
                     LEFT JOIN blog_authors a ON a.id = p.author_id
                     WHERE p.deleted_at IS NULL
                       AND p.is_published = 1
                       AND p.published_at <= NOW()' . $conditii . \App\Support\AccesMembri::conditieSql($db, 'p') . '
                     ORDER BY p.published_at DESC, p.id DESC
                     LIMIT :limit OFFSET :offset'
                );
                foreach ($parametri as $cheie => $valoare) {
                    $stmt->bindValue(':' . $cheie, $valoare);
                }
                $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
                $stmt->bindValue(':offset', $safeOffset, PDO::PARAM_INT);
                $stmt->execute();
                $rows = $stmt->fetchAll();
                if (!is_array($rows)) {
                    return [];
                }
                foreach ($rows as &$row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $row['cover_image_url'] = trim((string) ($row['cover_image_url'] ?? '')) ?: '/assets/img/product-placeholder.svg';
                    $published = trim((string) ($row['published_at'] ?? ''));
                    $row['published_at_label'] = $published !== '' ? date('d.m.Y', strtotime($published) ?: time()) : '';
                    $row['content_text'] = \App\Support\PlainText::fromHtml((string) ($row['content'] ?? '')); // vertij 7d7d8cc
                }
                unset($row);

                // WP-24 (VT-X2): cu `membri` pe site, la cine nu e membru activ, articolele lui rămân doar cu titlul și
                // rezumatul scris (`is_locked`); coloana nu apare în listă (nici în /api/blog/posts), ca până acum.
                $rows = \App\Support\AccesMembri::filtreazaLista($db, array_values(array_filter($rows, static fn ($row): bool => is_array($row))));
                foreach ($rows as &$row) {
                    unset($row['requires_active_account']);
                }
                unset($row);
                // Bifa „Arată autorul la articole” scoasă (BlogAutori): fără numele și poza autorului (prima pagină,
                // /api/blog/posts, cardurile listei).
                $rows = \App\Support\BlogAutori::golesteLista($rows, \App\Support\BlogAutori::arata($this->cachedSettings($db)));

                return $rows;
            } catch (Throwable) {
                if ($colatie === '') {
                    return [];
                }
            }
        }

        return [];
    }

    /**
     * @param array{category?: string, tag?: string, q?: string} $filtru
     */
    private function countPublishedBlogPosts(?PDO $db, array $filtru = []): int
    {
        if (!$db instanceof PDO) {
            return 0;
        }
        $this->ensureOptionalPageSchema($db);

        foreach ([self::BLOG_SEARCH_COLLATION, ''] as $colatie) {
            [$conditii, $parametri] = $this->blogPostsFilterSql($filtru, $colatie);
            try {
                $stmt = $db->prepare(
                    'SELECT COUNT(*) FROM blog_posts p
                     WHERE p.deleted_at IS NULL
                       AND p.is_published = 1
                       AND p.published_at <= NOW()' . $conditii . \App\Support\AccesMembri::conditieSql($db, 'p')
                );
                $stmt->execute($parametri);

                return max(0, (int) $stmt->fetchColumn());
            } catch (Throwable) {
                if ($colatie === '') {
                    return 0;
                }
            }
        }

        return 0;
    }

    /**
     * Categoriile de blog cu câte articole publicate are fiecare. Cele goale
     * nu apar: un filtru care duce la o pagină goală e doar în drum.
     *
     * @return array<int, array{name: string, slug: string, count: int}>
     */
    private function loadBlogCategoriesWithCounts(?PDO $db): array
    {
        if (!$db instanceof PDO) {
            return [];
        }
        try {
            $stmt = $db->query(
                'SELECT c.name, c.slug, COUNT(DISTINCT p.id) AS articole
                 FROM blog_categories c
                 INNER JOIN blog_post_categories pc ON pc.category_id = c.id
                 INNER JOIN blog_posts p ON p.id = pc.post_id
                     AND p.deleted_at IS NULL
                     AND p.is_published = 1
                     AND p.published_at <= NOW()' . \App\Support\AccesMembri::conditieSql($db, 'p') . '
                 WHERE c.is_active = 1
                 GROUP BY c.id, c.name, c.slug, c.sort_order
                 HAVING articole > 0
                 ORDER BY c.sort_order ASC, c.name ASC'
            );
            $categorii = [];
            foreach ($stmt ? ($stmt->fetchAll() ?: []) : [] as $rand) {
                if (!is_array($rand)) {
                    continue;
                }
                $nume = trim((string) ($rand['name'] ?? ''));
                $slug = trim((string) ($rand['slug'] ?? ''));
                if ($nume === '' || $slug === '') {
                    continue;
                }
                $categorii[] = ['name' => $nume, 'slug' => $slug, 'count' => (int) ($rand['articole'] ?? 0)];
            }

            return $categorii;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Numele unei categorii sau etichete după slug, pentru titlul paginii.
     */
    private function loadBlogTermName(?PDO $db, string $tabela, string $slug): string
    {
        $slug = trim($slug);
        if (!$db instanceof PDO || $slug === '' || !in_array($tabela, ['blog_categories', 'blog_tags'], true)) {
            return '';
        }
        try {
            // O categorie inactivă nu are pagină (nici chips-ul ei nu apare în listă).
            $stmt = $db->prepare("SELECT name FROM {$tabela} WHERE slug = :slug"
                . ($tabela === 'blog_categories' ? ' AND is_active = 1' : '') . ' LIMIT 1');
            $stmt->execute(['slug' => $slug]);

            return trim((string) ($stmt->fetchColumn() ?: ''));
        } catch (Throwable) {
            return '';
        }
    }

    private function loadPublishedBlogPostBySlug(?PDO $db, string $slug): ?array
    {
        $slug = trim($slug);
        if (!$db instanceof PDO || $slug === '') {
            return null;
        }
        $this->ensureOptionalPageSchema($db);
        try {
            $stmt = $db->prepare(
                'SELECT p.*, p.featured_image_url AS cover_image_url,
                        COALESCE(a.name, "") AS author_name, COALESCE(a.slug, "") AS author_slug, COALESCE(a.bio, "") AS author_bio,
                        COALESCE(a.avatar_url, "") AS author_avatar_url,
                        COALESCE(t.name, "") AS template_name, t.html_content AS template_html_content, t.css_content AS template_css_content, t.js_content AS template_js_content
                 FROM blog_posts p
                 LEFT JOIN blog_authors a ON a.id = p.author_id
                 LEFT JOIN blog_templates t ON t.id = p.template_id
                 WHERE p.slug = :slug
                   AND p.deleted_at IS NULL
                   AND p.is_published = 1
                   AND p.published_at <= NOW()
                 LIMIT 1'
            );
            $stmt->execute(['slug' => $slug]);
            $row = $stmt->fetch() ?: null;
            if (!is_array($row)) {
                return null;
            }
            $row['cover_image_url'] = trim((string) ($row['cover_image_url'] ?? '')) ?: '/assets/img/product-placeholder.svg';
            $row['published_at_label'] = date('d.m.Y', strtotime((string) ($row['published_at'] ?? 'now')) ?: time());
            return $row;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Randarea unui articol, pentru previzualizarea din admin.
     *
     * Trece exact prin codul care randează articolul pe site, ca ce se vede în
     * previzualizare să fie chiar ce se va vedea după salvare.
     *
     * @param array<string, mixed> $post
     *
     * @return array{html: string, css: string, js: string}
     */
    public function renderBlogPreview(array $post, ?PDO $db = null): array
    {
        return $this->buildBlogTemplateRender($post, $db);
    }

    /**
     * Articolul randat prin șablonul lui (sau prin cel implicit). WP-22 (B2, din Biovitality c078bd5, 9c549c7): cuprinsul
     * (ancore pe titlurile H2/H3), bibliografia cu citările legate, etichetele, articolele similare și lățimea copertei;
     * ce depinde de comutatorul blogului avansat și ce nu, în App\Support\BlogAvansat.
     *
     * @param array<string, mixed> $post
     * @return array{html: string, css: string, js: string}
     */
    private function buildBlogTemplateRender(array $post, ?PDO $db = null): array
    {
        $settings = $this->cachedSettings($db);
        $avansat = \App\Support\BlogAvansat::pornit($settings);
        $title = trim((string) ($post['title'] ?? 'Articol blog'));
        $slug = trim((string) ($post['slug'] ?? ''));
        $content = (string) ($post['content'] ?? '');
        $contentHtml = trim($content) !== '' ? $content : '<p>Conținut indisponibil.</p>';
        $templateHtml = trim((string) ($post['template_html_content'] ?? ''));
        $sablonImplicit = $templateHtml === '';

        // Cuprinsul pune ancore pe titluri, deci trebuie făcut înaintea oricărei alte prelucrări a conținutului. Cu
        // blogul avansat oprit, doar într-un șablon care cere {{blog_toc}} (titlurile rămân altfel fără id, ca înainte).
        $tocHtml = '';
        if ($avansat || str_contains($templateHtml, '{{blog_toc}}')) {
            $cuprins = \App\Support\BlogToc::build($contentHtml);
            $contentHtml = (string) $cuprins['html'];
            $tocHtml = (string) $cuprins['toc'];
        }

        // Bibliografia stă separat de text; citările „[1]" din articol capătă link către referința potrivită. Fără
        // bibliografie (NULL, ca toate articolele de dinainte) nu se schimbă nimic.
        $referencesRaw = trim((string) ($post['references_html'] ?? ''));
        $numereReferinte = \App\Support\BlogReferences::numere($referencesRaw);
        if ($numereReferinte !== []) {
            $contentHtml = \App\Support\BlogReferences::linkCitations($contentHtml, $numereReferinte);
        }
        $referencesHtml = $referencesRaw !== '' ? \App\Support\BlogReferences::render($referencesRaw) : '';

        $contentText = \App\Support\PlainText::fromHtml($contentHtml); // vertij 7d7d8cc: fără „&nbsp;” în rezumat
        $excerpt = trim((string) ($post['excerpt'] ?? ''));
        $excerptDinText = false;
        if ($excerpt === '' && $contentText !== '') {
            $excerpt = mb_substr($contentText, 0, 180) . (mb_strlen($contentText) > 180 ? '…' : '');
            $excerptDinText = true;
        }
        // Revizuirea de securitate (9 nov 2026): textul din PlainText are entitățile decodate („&lt;b&gt;” scris în articol
        // devine „<b>”), deci intră în șablon scăpat: ca HTML în paginile și CSS-ul șablonului, ca șir JavaScript în scriptul lui.
        // Rezumatul scris de admin rămâne cum e (ca înainte).
        $textHtml = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $textJs = static fn (string $t): string => substr((string) json_encode($t, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);
        $image = trim((string) ($post['cover_image_url'] ?? ''));
        if ($image === '') {
            $image = '/assets/img/product-placeholder.svg';
        }
        // Cât din lățimea articolului ocupă imaginea principală, ales din admin (100 = ca înainte).
        $coverWidth = (int) ($post['featured_image_width'] ?? 100);
        $coverWidth = max(10, min(100, $coverWidth > 0 ? $coverWidth : 100));
        // DB-13 (D4–D6): autorul, inițiala lui și categoria când articolul n-are, din setări (un site existent le are
        // înghețate la textele de până acum).
        $authorName = trim((string) ($post['author_name'] ?? \App\Support\BlogAvansat::autorImplicit($settings)));
        $authorInitials = mb_strtoupper(mb_substr($authorName !== '' ? $authorName : \App\Support\BlogAvansat::initialaImplicita($settings), 0, 1));
        $blogCategory = trim((string) ($post['category'] ?? \App\Support\BlogAvansat::categorieImplicita($settings)));
        $authorSlug = trim((string) ($post['author_slug'] ?? ''));
        $publishedAt = trim((string) ($post['published_at'] ?? ''));
        $publishedDate = $publishedAt !== '' ? date('d.m.Y', strtotime($publishedAt) ?: time()) : date('d.m.Y');
        $readingMinutes = max(1, (int) ($post['reading_minutes'] ?? 1));
        $readingLabel = $readingMinutes . ' min';
        $postUrl = $slug !== '' ? '/blog/' . rawurlencode($slug) : '/blog';
        $authorUrl = $authorSlug !== '' ? '/blog?autor=' . rawurlencode($authorSlug) : '/blog';
        $nowDate = date('d.m.Y');
        $nowYear = date('Y');

        $eventStartRaw = trim((string) ($post['event_start_date'] ?? ''));
        $eventEndRaw = trim((string) ($post['event_end_date'] ?? ''));
        $eventStartLabel = $eventStartRaw !== '' ? date('d.m.Y', strtotime($eventStartRaw) ?: time()) : '';
        $eventEndLabel = $eventEndRaw !== '' ? date('d.m.Y', strtotime($eventEndRaw) ?: time()) : '';
        if ($eventStartLabel !== '' && $eventEndLabel !== '' && $eventStartLabel !== $eventEndLabel) {
            $eventPeriod = $eventStartLabel . ' – ' . $eventEndLabel;
        } else {
            $eventPeriod = $eventStartLabel;
        }
        $eventPrice = trim((string) ($post['event_price'] ?? ''));
        $eventTicketUrl = trim((string) ($post['event_ticket_url'] ?? ''));
        $eventLocation = trim((string) ($post['event_location'] ?? ''));
        $videoUrl = trim((string) ($post['video_url'] ?? ''));
        $videoEmbed = VideoEmbed::render($videoUrl);

        // Etichetele: o interogare, nimic de arătat fără rânduri. Articolele similare doar unde se pot vedea.
        $postId = (int) ($post['id'] ?? 0);
        $tagsHtml = $this->renderBlogTagsHtml($this->loadBlogPostTags($db, $postId));
        $articoleInrudite = [];
        if ($avansat || str_contains($templateHtml, '{{blog_related_posts}}')) {
            $articoleInrudite = \App\Support\BlogRelatedPosts::find($db, $postId, 3);
        }
        $relatedHtml = \App\Support\BlogRelatedPosts::renderSection($articoleInrudite);

        if ($sablonImplicit) {
            // Șablonul implicit: cu blogul avansat are în plus cuprinsul, bibliografia, etichetele și articolele similare.
            $templateHtml = $avansat ? <<<HTML
<article class="blog-article-default">
    <header class="blog-article-default__hero">
        <span class="blog-article-default__category">{{blog_category}}</span>
        <h1>{{blog_title}}</h1>
        <div class="blog-article-default__meta-bar">
            <span class="blog-article-default__author-name">{{blog_author_name}}</span>
            <span class="blog-article-default__meta-item">{{blog_published_date}}</span>
            <span class="blog-article-default__meta-item">{{blog_reading_label}}</span>
            <span class="blog-article-default__share">Distribuie</span>
        </div>
    </header>
    <figure class="blog-article-default__cover">
        <img src="{{blog_image_url}}" alt="{{blog_title}}">
    </figure>
    <section class="blog-article-default__content">
        {{blog_toc}}
        {{blog_content_html}}
    </section>
    {{blog_references}}
    {{blog_tags}}
    {{blog_related_posts}}
</article>
HTML : <<<HTML
<article class="blog-article-default">
    <header class="blog-article-default__hero">
        <span class="blog-article-default__category">{{blog_category}}</span>
        <h1>{{blog_title}}</h1>
        <div class="blog-article-default__meta-bar">
            <span class="blog-article-default__author-name">{{blog_author_name}}</span>
            <span class="blog-article-default__meta-item">{{blog_published_date}}</span>
            <span class="blog-article-default__meta-item">{{blog_reading_label}}</span>
            <span class="blog-article-default__share">Distribuie</span>
        </div>
    </header>
    <figure class="blog-article-default__cover">
        <img src="{{blog_image_url}}" alt="{{blog_title}}">
    </figure>
    <section class="blog-article-default__content">
        {{blog_content_html}}
    </section>
</article>
HTML;
            // Poza articolului (șablonul implicit): width/height rezervă locul ei
            // (stilul de mai jos o face lată cât coloana, cu înălțimea proporțională).
            $dimensiuniCoperta = \App\Support\PozeOptimizate::dimensiuni($image);
            if ($dimensiuniCoperta !== '') {
                $templateHtml = str_replace(
                    '<img src="{{blog_image_url}}" alt="{{blog_title}}">',
                    '<img src="{{blog_image_url}}" alt="{{blog_title}}"' . $dimensiuniCoperta . '>',
                    $templateHtml
                );
            }
        }
        $templateCss = trim((string) ($post['template_css_content'] ?? ''));
        if ($templateCss === '') {
            $templateCss = <<<CSS
.blog-article-default{max-width:860px;margin:0 auto;padding:8px 0 30px;}
.blog-article-default__hero{margin:0 0 16px;}
.blog-article-default__category{display:inline-flex;margin:0 0 10px;padding:4px 10px;border-radius:999px;background:#e8f7f1;color:#0f7b53;font-family:"DM Sans",Arial,sans-serif;font-size:12px;font-weight:600;letter-spacing:.08em;text-transform:uppercase;}
.blog-article-default__hero h1{margin:0 0 10px;font-family:"Playfair Display",Georgia,serif;font-size:48px;line-height:1.08;font-weight:700;color:#0f172a;}
.blog-article-default__meta-bar{display:flex;align-items:center;flex-wrap:wrap;gap:10px;color:#64748b;}
.blog-article-default__meta-bar .blog-article-default__author-name{font-family:"DM Sans",Arial,sans-serif;font-size:14px;font-weight:600;color:#0f172a;}
.blog-article-default__meta-bar .blog-article-default__meta-item{font-family:"DM Sans",Arial,sans-serif;font-size:12px;font-weight:400;color:#64748b;}
.blog-article-default__meta-bar .blog-article-default__meta-item::before{content:"•";margin:0 8px 0 2px;color:#94a3b8;}
.blog-article-default__meta-bar .blog-article-default__share{margin-left:auto;font-family:"DM Sans",Arial,sans-serif;font-size:14px;font-weight:400;color:#64748b;}
.blog-article-default__cover{margin:0 0 16px;border-radius:20px;overflow:hidden;background:#f8fafc;}
.blog-article-default__cover img{display:block;width:100%;height:auto;object-fit:cover;}
.blog-article-default__content{color:#475569;font-family:"DM Sans",Arial,sans-serif;font-size:18px;line-height:1.75;}
.blog-article-default__content p{margin:0 0 20px;}
.blog-article-default__content h2{margin:40px 0 16px;font-family:"Playfair Display",Georgia,serif;font-size:24px;line-height:1.2;font-weight:700;color:#0f172a;}
.blog-article-default__content h3{margin:32px 0 12px;font-family:"Playfair Display",Georgia,serif;font-size:20px;line-height:1.25;font-weight:700;color:#0f172a;}
.blog-article-default__content strong,.blog-article-default__content b{font-weight:600;color:#0f172a;}
.blog-article-default__content a{color:#0f7b53;text-decoration:none;}
.blog-article-default__content a:hover{text-decoration:underline;}
@media (max-width:1024px){.blog-article-default__hero h1{font-size:36px;}}
@media (max-width:720px){.blog-article-default{max-width:90%;}.blog-article-default__hero h1{font-size:30px;}.blog-article-default__meta-bar .blog-article-default__share{width:100%;margin-left:0;}}
CSS;
            if ($avansat) {
                // Titlurile H4–H6 și pozele din text (editorul blogului avansat le pune; altfel H5/H6 ies mai mici decât
                // textul), după regulile H3 ale șablonului, ca în Biovitality.
                $templateCss = str_replace(
                    ".blog-article-default__content strong,",
                    ".blog-article-default__content h4{margin:26px 0 10px;font-family:\"DM Sans\",Arial,sans-serif;font-size:18px;line-height:1.3;font-weight:700;color:#0f172a;}\n.blog-article-default__content h5{margin:22px 0 8px;font-family:\"DM Sans\",Arial,sans-serif;font-size:16px;line-height:1.35;font-weight:700;color:#1f2937;}\n.blog-article-default__content h6{margin:20px 0 8px;font-family:\"DM Sans\",Arial,sans-serif;font-size:14px;line-height:1.4;font-weight:700;letter-spacing:.02em;text-transform:uppercase;color:#475569;}\n.blog-article-default__content img{max-width:100%;height:auto;border-radius:12px;}\n.blog-article-default__content strong,",
                    $templateCss
                );
            }
        }

        $templateJs = (string) ($post['template_js_content'] ?? '');
        // Bifa „Arată autorul la articole” scoasă (App\Support\BlogAutori, 4 dec 2026): elementele autorului pleacă din șablon,
        // iar tokenurile lui rămase se golesc (mai jos). În șablonul implicit, primul element de după autor nu mai are „•”.
        $arataAutor = \App\Support\BlogAutori::arata($settings);
        if (!$arataAutor) {
            $templateHtml = \App\Support\BlogAutori::scoateDinSablon($templateHtml);
            if (str_contains($templateCss, '.blog-article-default__meta-bar .blog-article-default__meta-item::before')) {
                $templateCss .= "\n.blog-article-default__meta-bar .blog-article-default__meta-item:first-child::before{content:none;margin:0;}";
            }
        }
        // Tokenurile noi (WP-22) se înlocuiesc întâi, în șablon, înainte să intre conținutul articolului: un text din
        // articol care arată ca un token nou rămâne cum e scris (ca înainte).
        $tokenuriNoi = [
            '{{blog_toc}}' => $tocHtml,
            '{{blog_references}}' => $referencesHtml,
            '{{blog_tags}}' => $tagsHtml,
            '{{blog_related_posts}}' => $relatedHtml,
            '{{blog_image_width}}' => $coverWidth . '%',
        ];
        $areTokenReferinte = str_contains($templateHtml, '{{blog_references}}');
        $areTokenEtichete = str_contains($templateHtml, '{{blog_tags}}');
        // Articolul folosește ceva din stilurile blogului avansat (cuprinsul arătat, citările, bibliografia, etichetele,
        // secțiunea articolelor similare)? Doar atunci se încarcă fișierele lui (mai jos).
        $folosesteAvansat = ($tocHtml !== '' && str_contains($templateHtml, '{{blog_toc}}'))
            || $referencesHtml !== '' || $tagsHtml !== ''
            || ($relatedHtml !== '' && str_contains($templateHtml, '{{blog_related_posts}}'));
        $templateHtml = strtr($templateHtml, $tokenuriNoi);
        $templateCss = strtr($templateCss, $tokenuriNoi);
        $templateJs = strtr($templateJs, $tokenuriNoi);
        $tokens = [
            '{{blog_title}}' => $title,
            '{{blog_slug}}' => $slug,
            '{{blog_excerpt}}' => $excerptDinText ? $textHtml($excerpt) : $excerpt,
            '{{blog_content}}' => $textHtml($contentText),
            '{{blog_content_html}}' => $contentHtml,
            '{{blog_image_url}}' => $image,
            '{{blog_category}}' => $blogCategory,
            '{{blog_published_date}}' => $publishedDate,
            '{{blog_published_date_raw}}' => $publishedAt,
            '{{blog_reading_minutes}}' => (string) $readingMinutes,
            '{{blog_reading_label}}' => $readingLabel,
            '{{blog_author_name}}' => $authorName,
            '{{blog_author_initials}}' => $authorInitials,
            '{{blog_author_bio}}' => trim((string) ($post['author_bio'] ?? '')),
            '{{blog_author_avatar}}' => trim((string) ($post['author_avatar_url'] ?? '')),
            '{{blog_author_url}}' => $authorUrl,
            '{{blog_post_url}}' => $postUrl,
            '{{blog_now_date}}' => $nowDate,
            '{{blog_now_year}}' => $nowYear,
            '{{blog_event_start_date}}' => $eventStartLabel,
            '{{blog_event_end_date}}' => $eventEndLabel,
            '{{blog_event_period}}' => $eventPeriod,
            '{{blog_event_price}}' => $eventPrice,
            '{{blog_event_ticket_url}}' => $eventTicketUrl,
            '{{blog_event_location}}' => $eventLocation,
            '{{blog_video_url}}' => $videoUrl,
            '{{blog_video}}' => $videoEmbed,
        ];
        if (!$arataAutor) {
            $tokens = \App\Support\BlogAutori::tokenuriGoale() + $tokens;
        }

        $renderHtml = $templateHtml;
        $renderCss = $templateCss;
        $renderJs = $templateJs;
        $tokensJs = ['{{blog_content}}' => $textJs($contentText)] + ($excerptDinText ? ['{{blog_excerpt}}' => $textJs($excerpt)] : []) + $tokens;
        foreach ($tokens as $needle => $value) {
            $renderHtml = str_replace($needle, $value, $renderHtml);
            $renderCss = str_replace($needle, $value, $renderCss);
            $renderJs = str_replace($needle, $tokensJs[$needle], $renderJs);
        }

        // Template-urile scrise înainte de bibliografie și etichete n-au
        // token-urile lor. Le punem oricum la sfârșit, altfel conținutul
        // există în baza de date, dar nu-l vede nimeni.
        if ($referencesHtml !== '' && !$areTokenReferinte) {
            $renderHtml = $this->appendInsideBlogArticle($renderHtml, $referencesHtml);
        }
        if ($tagsHtml !== '' && !$areTokenEtichete) {
            $renderHtml = $this->appendInsideBlogArticle($renderHtml, $tagsHtml);
        }

        // Secțiunea „articole interesante" din template-ul actual se umplea din JavaScript, cu articole luate la
        // întâmplare. Cu blogul avansat o umplem de pe server, cu articole din aceleași categorii și etichete.
        if ($avansat) {
            $renderHtml = \App\Support\BlogRelatedPosts::renameLegacyHeading($renderHtml);
            $renderHtml = \App\Support\BlogRelatedPosts::upgradeLegacySection($renderHtml, $articoleInrudite);
        }

        // Îngustarea imaginii principale trebuie să meargă la orice template, nu
        // doar la cel implicit, și fără să ceară cuiva să-și rescrie template-ul.
        // Se marchează prima imagine care are adresa copertei — doar prima:
        // aceeași poză folosită mai jos, în text, își păstrează lățimea ei.
        if ($coverWidth < 100 && $image !== '') {
            $marcate = 0;
            $renderHtml = (string) preg_replace_callback(
                '/<img\b[^>]*>/i',
                static function (array $m) use ($image, &$marcate): string {
                    if ($marcate > 0) {
                        return $m[0];
                    }
                    if (preg_match('/\bsrc\s*=\s*(["\'])(.*?)\1/i', $m[0], $src) !== 1
                        || html_entity_decode($src[2], ENT_QUOTES, 'UTF-8') !== $image) {
                        return $m[0];
                    }
                    $marcate++;

                    // Dacă imaginea are deja o clasă, ne adăugăm la ea; altfel
                    // punem una nouă. Două atribute `class` ar fi HTML stricat.
                    if (preg_match('/\bclass\s*=\s*(["\'])(.*?)\1/i', $m[0], $cls) === 1) {
                        return str_replace(
                            $cls[0],
                            'class=' . $cls[1] . trim($cls[2] . ' bv-cover-img') . $cls[1],
                            $m[0]
                        );
                    }

                    return preg_replace('/^<img\b/i', '<img class="bv-cover-img"', $m[0], 1) ?? $m[0];
                },
                $renderHtml
            );

            if ($marcate > 0) {
                $renderHtml = '<div class="bv-cover-scaled">' . $renderHtml . '</div>';
                $renderCss .= "\n.bv-cover-scaled img.bv-cover-img{max-width:" . $coverWidth
                    . "%;height:auto;margin-left:auto;margin-right:auto;}";
            }
        }

        // Stilurile și derularea lină ale blogului avansat, doar dacă articolul le folosește.
        if ($folosesteAvansat) {
            $renderHtml .= "\n" . \App\Support\BlogAvansat::fisiere();
        }

        return [
            'html' => $renderHtml,
            'css' => $renderCss,
            'js' => $renderJs,
        ];
    }

    /**
     * Pune o bucată de HTML la sfârșitul articolului, dar înaintea secțiunii cu
     * articole înrudite — bibliografia ține de articol, nu de recomandări.
     */
    private function appendInsideBlogArticle(string $html, string $bucata): string
    {
        if (trim($bucata) === '') {
            return $html;
        }

        if (preg_match('#<section\b[^>]*\bdata-blog-related\b#i', $html, $m, PREG_OFFSET_CAPTURE) === 1) {
            $pozitie = (int) $m[0][1];

            return substr($html, 0, $pozitie) . $bucata . substr($html, $pozitie);
        }

        $inchidere = strripos($html, '</article>');
        if ($inchidere !== false) {
            return substr($html, 0, $inchidere) . $bucata . substr($html, $inchidere);
        }

        return $html . $bucata;
    }

    /**
     * Etichetele unei postări, în ordine alfabetică.
     *
     * @return array<int, array{name: string, slug: string}>
     */
    private function loadBlogPostTags(?PDO $db, int $postId): array
    {
        if (!$db instanceof PDO || $postId <= 0) {
            return [];
        }
        try {
            $stmt = $db->prepare(
                'SELECT t.name, t.slug
                 FROM blog_post_tags pt
                 INNER JOIN blog_tags t ON t.id = pt.tag_id
                 WHERE pt.post_id = :id
                 ORDER BY t.name ASC'
            );
            $stmt->execute(['id' => $postId]);
            $randuri = $stmt->fetchAll() ?: [];

            $etichete = [];
            foreach ($randuri as $rand) {
                if (!is_array($rand)) {
                    continue;
                }
                $nume = trim((string) ($rand['name'] ?? ''));
                $slug = trim((string) ($rand['slug'] ?? ''));
                if ($nume !== '' && $slug !== '') {
                    $etichete[] = ['name' => $nume, 'slug' => $slug];
                }
            }

            return $etichete;
        } catch (Throwable) {
            // Tabela poate lipsi pe o bază care n-a trecut prin admin încă.
            return [];
        }
    }

    /**
     * @param array<int, array{name: string, slug: string}> $etichete
     */
    private function renderBlogTagsHtml(array $etichete): string
    {
        if ($etichete === []) {
            return '';
        }

        $chipuri = '';
        foreach ($etichete as $eticheta) {
            $chipuri .= '<a class="blog-tags__chip" href="/blog/eticheta/' . rawurlencode($eticheta['slug']) . '">'
                . htmlspecialchars($eticheta['name'], ENT_QUOTES)
                . '</a>';
        }

        return '<nav class="blog-tags" aria-label="Etichete">'
            . '<span class="blog-tags__label">Etichete</span>'
            . '<span class="blog-tags__list">' . $chipuri . '</span>'
            . '</nav>';
    }

    private function loadShopCatalogCategories(?PDO $db): array
    {
        if (!$db instanceof PDO) {
            return [];
        }
        $counts = [];
        // WP-19: numărătoarea urmează lista catalogului: fără produsele inactive (C8, cu setarea) și fără cele ascunse
        // din catalog (C14c, catalog/0026; până la migrare, fără această condiție).
        $faraInactive = \App\Support\Catalog::conditieActive($this->cachedSettings($db));
        $faraInactiveP = \App\Support\Catalog::conditieActive($this->cachedSettings($db), 'p');
        $cuAscunse = static function (callable $interogare) {
            try {
                return $interogare(' AND hidden_in_catalog = 0', ' AND p.hidden_in_catalog = 0');
            } catch (Throwable) {
                return $interogare('', '');
            }
        };
        try {
            $stmt = $cuAscunse(static fn (string $faraAscunse): \PDOStatement|false => $db->query(
                'SELECT TRIM(category) AS category_name, COUNT(*) AS products_count
                 FROM products
                 WHERE deleted_at IS NULL' . $faraInactive . $faraAscunse . '
                   AND TRIM(COALESCE(category, "")) <> ""
                 GROUP BY TRIM(category)'
            ));
            $rows = $stmt ? ($stmt->fetchAll() ?: []) : [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $name = trim((string) ($row['category_name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $key = mb_strtolower($name);
                $counts[$key] = [
                    'value' => $name,
                    'label' => $name,
                    'count' => max(0, (int) ($row['products_count'] ?? 0)),
                ];
            }
            // Produsele legate suplimentar se adaugă la numărătoarea categoriei.
            try {
                $extraStmt = $cuAscunse(static fn (string $_, string $faraAscunseP): \PDOStatement|false => $db->query(
                    'SELECT TRIM(pc.name) AS category_name, COUNT(*) AS products_count
                     FROM product_category_links l
                     INNER JOIN product_categories pc ON pc.id = l.category_id
                     INNER JOIN products p ON p.id = l.product_id AND p.deleted_at IS NULL' . $faraInactiveP . $faraAscunseP . '
                     WHERE TRIM(COALESCE(pc.name, "")) <> ""
                       AND LOWER(TRIM(COALESCE(p.category, ""))) <> LOWER(TRIM(pc.name))
                     GROUP BY TRIM(pc.name)'
                ));
                foreach (($extraStmt ? ($extraStmt->fetchAll() ?: []) : []) as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $name = trim((string) ($row['category_name'] ?? ''));
                    if ($name === '') {
                        continue;
                    }
                    $key = mb_strtolower($name);
                    if (!isset($counts[$key])) {
                        $counts[$key] = ['value' => $name, 'label' => $name, 'count' => 0];
                    }
                    $counts[$key]['count'] += max(0, (int) ($row['products_count'] ?? 0));
                }
            } catch (Throwable) {
                // Fără tabela de legături, numărătoarea rămâne pe categoria principală.
            }
        } catch (Throwable) {
        }

        try {
            $stmt = $db->query('SELECT name FROM product_categories ORDER BY name ASC');
            $rows = $stmt ? ($stmt->fetchAll() ?: []) : [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $name = trim((string) ($row['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $key = mb_strtolower($name);
                if (isset($counts[$key])) {
                    continue;
                }
                $counts[$key] = [
                    'value' => $name,
                    'label' => $name,
                    'count' => 0,
                ];
            }
        } catch (Throwable) {
        }

        $categories = array_values($counts);
        usort($categories, static function (array $left, array $right): int {
            return strcasecmp((string) ($left['label'] ?? ''), (string) ($right['label'] ?? ''));
        });
        return $categories;
    }

    private function buildShopCatalogCategoriesFromProducts(array $products): array
    {
        $counts = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            $name = trim((string) ($product['category'] ?? ''));
            if ($name === '') {
                continue;
            }
            $key = mb_strtolower($name);
            if (!isset($counts[$key])) {
                $counts[$key] = [
                    'value' => $name,
                    'label' => $name,
                    'count' => 0,
                ];
            }
            $counts[$key]['count'] = (int) ($counts[$key]['count'] ?? 0) + 1;
        }

        $categories = array_values($counts);
        usort($categories, static function (array $left, array $right): int {
            return strcasecmp((string) ($left['label'] ?? ''), (string) ($right['label'] ?? ''));
        });
        return $categories;
    }

    private function normalizeShopCategoryFilter(string $categoryFilter, array $categories): string
    {
        $categoryFilter = trim($categoryFilter);
        if ($categoryFilter === '') {
            return '';
        }
        $filterKey = mb_strtolower($categoryFilter);
        foreach ($categories as $category) {
            if (!is_array($category)) {
                continue;
            }
            $value = trim((string) ($category['value'] ?? ''));
            if ($value === '') {
                continue;
            }
            if (mb_strtolower($value) === $filterKey) {
                return $value;
            }
        }

        return '';
    }

    private function normalizeShopCatalogSort(string $sort): string
    {
        $sort = trim(strtolower($sort));
        // WP-19 (GR-08): „Ordinea din catalog” există doar când e chiar sortarea implicită a site-ului; altfel o adresă
        // cu ?sort=catalog dă alfabetica, ca înainte.
        $cuOrdineaCatalogului = \App\Support\Catalog::sortareImplicita($this->cachedSettings($this->db()))
            === \App\Support\Catalog::SORTARE_CATALOG;
        return match (true) {
            in_array($sort, ['alpha_asc', 'featured', 'price_asc', 'price_desc'], true) => $sort,
            $sort === \App\Support\Catalog::SORTARE_CATALOG && $cuOrdineaCatalogului => $sort,
            default => $cuOrdineaCatalogului ? \App\Support\Catalog::SORTARE_CATALOG : 'alpha_asc',
        };
    }

    private function shopCatalogSortOptions(): array
    {
        $optiuni = [
            'alpha_asc' => 'Alfabetică',
            'featured' => 'Popularitate',
            'price_asc' => 'Preț: mic → mare',
            'price_desc' => 'Preț: mare → mic',
        ];
        if (\App\Support\Catalog::sortareImplicita($this->cachedSettings($this->db())) === \App\Support\Catalog::SORTARE_CATALOG) {
            $optiuni = ['catalog' => 'Ordinea din catalog'] + $optiuni;
        }
        return $optiuni;
    }

    private function applyShopCatalogSort(array $products, string $sort): array
    {
        $sort = $this->normalizeShopCatalogSort($sort);
        if ($sort === \App\Support\Catalog::SORTARE_CATALOG) {
            return \App\Support\ProductOrder::dupaCatalog($products);
        }
        usort($products, static function (array $left, array $right) use ($sort): int {
            $leftId = (int) ($left['id'] ?? 0);
            $rightId = (int) ($right['id'] ?? 0);
            $leftPrice = (float) ($left['price'] ?? 0.0);
            $rightPrice = (float) ($right['price'] ?? 0.0);
            $leftReviews = (int) ($left['reviews_count'] ?? 0);
            $rightReviews = (int) ($right['reviews_count'] ?? 0);
            $leftSold = (int) ($left['sold_qty'] ?? 0);
            $rightSold = (int) ($right['sold_qty'] ?? 0);
            $leftName = trim((string) ($left['name'] ?? ''));
            $rightName = trim((string) ($right['name'] ?? ''));
            $leftBest = (int) ($left['badge_best_seller'] ?? $left['label_best_seller'] ?? 0);
            $rightBest = (int) ($right['badge_best_seller'] ?? $right['label_best_seller'] ?? 0);
            $leftPopular = (int) ($left['badge_popular'] ?? $left['label_popular'] ?? 0);
            $rightPopular = (int) ($right['badge_popular'] ?? $right['label_popular'] ?? 0);

            if ($sort === 'alpha_asc') {
                $cmp = strcasecmp($leftName, $rightName);
                return $cmp !== 0 ? $cmp : ($rightId <=> $leftId);
            }
            if ($sort === 'price_asc') {
                $cmp = $leftPrice <=> $rightPrice;
                return $cmp !== 0 ? $cmp : ($rightId <=> $leftId);
            }
            if ($sort === 'price_desc') {
                $cmp = $rightPrice <=> $leftPrice;
                return $cmp !== 0 ? $cmp : ($rightId <=> $leftId);
            }
            $cmp = $rightSold <=> $leftSold;
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = $rightBest <=> $leftBest;
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = $rightPopular <=> $leftPopular;
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = $rightReviews <=> $leftReviews;
            return $cmp !== 0 ? $cmp : ($rightId <=> $leftId);
        });

        return $products;
    }

    private function enrichShopCatalogProducts(?PDO $db, array $products): array
    {
        if ($products === []) {
            return [];
        }

        $ids = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            $id = (int) ($product['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return $products;
        }

        // Recenziile și vânzările intră în „Popularitate” doar cu pluginurile lor pe site.
        $reviewMap = \App\Support\Plugins::vizibil('recenzii') ? $this->loadShopCatalogReviewMap($db, $ids) : [];
        $soldMap = \App\Support\Plugins::vizibil('magazin') ? $this->loadShopCatalogSoldQtyMap($db, $ids) : [];

        foreach ($products as &$product) {
            if (!is_array($product)) {
                continue;
            }
            $id = (int) ($product['id'] ?? 0);
            $reviewStats = $reviewMap[$id] ?? ['count' => 0, 'average' => 0.0];
            $product['reviews_count'] = max(0, (int) ($reviewStats['count'] ?? 0));
            $product['reviews_average'] = max(0.0, min(5.0, (float) ($reviewStats['average'] ?? 0.0)));
            $product['sold_qty'] = max(0, (int) ($soldMap[$id] ?? 0));
        }
        unset($product);

        return $products;
    }

    private function loadShopCatalogReviewMap(?PDO $db, array $productIds): array
    {
        if (!$db instanceof PDO || $productIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $params = $productIds;

        try {
            $stmt = $db->prepare(
                "SELECT product_id, COUNT(*) AS reviews_count, AVG(rating) AS reviews_average
                 FROM product_reviews
                 WHERE is_approved = 1
                   AND product_id IN ($placeholders)
                 GROUP BY product_id"
            );
            $stmt->execute($params);
            $rows = $stmt->fetchAll() ?: [];
        } catch (Throwable) {
            try {
                $stmt = $db->prepare(
                    "SELECT product_id, COUNT(*) AS reviews_count, AVG(rating) AS reviews_average
                     FROM reviews
                     WHERE is_approved = 1
                       AND product_id IN ($placeholders)
                     GROUP BY product_id"
                );
                $stmt->execute($params);
                $rows = $stmt->fetchAll() ?: [];
            } catch (Throwable) {
                return [];
            }
        }

        $map = [];
        // Pachetele fără recenzii în public (bifa „Recenziile se pot da și la pachete” scoasă) n-au nici numărul, nici media:
        // nici pe card, nici în ordinea după recenzii.
        $faraRecenzii = \App\Support\RecenziiPachete::ascunse($db);
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $productId = (int) ($row['product_id'] ?? 0);
            if ($productId <= 0 || isset($faraRecenzii[$productId])) {
                continue;
            }
            $map[$productId] = [
                'count' => max(0, (int) ($row['reviews_count'] ?? 0)),
                'average' => max(0.0, min(5.0, (float) ($row['reviews_average'] ?? 0.0))),
            ];
        }

        return $map;
    }

    private function loadShopCatalogSoldQtyMap(?PDO $db, array $productIds): array
    {
        if (!$db instanceof PDO || $productIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        try {
            $stmt = $db->prepare(
                "SELECT oi.product_id, SUM(oi.quantity) AS sold_qty
                 FROM order_items oi
                 INNER JOIN orders o ON o.id = oi.order_id
                 WHERE o.status = 'completed'
                   AND oi.product_id IN ($placeholders)" . \App\Support\CadouriCheckout::faraLiniiCadou($db) . "
                 GROUP BY oi.product_id"
            );
            $stmt->execute($productIds);
            $rows = $stmt->fetchAll() ?: [];
        } catch (Throwable) {
            return [];
        }

        $map = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $productId = (int) ($row['product_id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }
            $map[$productId] = max(0, (int) ($row['sold_qty'] ?? 0));
        }

        return $map;
    }

    private function loadProducts(int $limit = 0, string $categoryFilter = ''): array
    {
        $db = $this->db();
        $categoryFilter = trim($categoryFilter);

        if ($db instanceof PDO) {
            $this->ensureProductCustomSchema($db);
            \App\Support\ProductCategories::ensureSchema($db);
            // WP-19 (C14b): limita se aplică după așezarea manuală (ProductOrder::aseaza), altfel un produs mutat pe
            // primul loc ar putea fi tăiat de SQL înainte să ajungă acolo. C8: fără produsele inactive, cu setarea.
            $limitSql = '';
            $whereSql = 'deleted_at IS NULL' . \App\Support\Catalog::conditieActive($this->cachedSettings($db));
            $params = [];
            if ($categoryFilter !== '') {
                // Categoria principală sau oricare dintre categoriile suplimentare.
                $whereSql .= ' AND (LOWER(TRIM(COALESCE(category, ""))) = LOWER(TRIM(:category_filter))'
                    . ' OR id IN (SELECT l.product_id FROM product_category_links l'
                    . ' INNER JOIN product_categories pc ON pc.id = l.category_id'
                    . ' WHERE LOWER(TRIM(pc.name)) = LOWER(TRIM(:category_filter2))))';
                $params['category_filter'] = $categoryFilter;
                $params['category_filter2'] = $categoryFilter;
            }
            // Interogările, de la cea completă la cele de rezervă ale schemelor vechi; prima care merge dă rândurile.
            // WP-19: prima cere și coloanele catalogului (poziția, ascunderea din catalog, șablonul, catalog/0026);
            // cât timp migrarea n-a rulat, a doua, fără ele, ca înainte.
            $coloane = 'id, name, slug, short_description, product_highlights, category, price, sale_price, sale_price_periods_json, discount_badge_mode, bbd_enabled, bbd_entries_json, post_cart_note_enabled, post_cart_note_text, out_of_stock, preorder_enabled, preorder_max_per_order, preorder_max_total, image_url, gallery_images_json, similar_products_json, badge_popular, badge_best_seller, badge_seasonal, brand, tags_json';
            $interogari = [
                ['SELECT ' . $coloane . ', sort_position, hidden_in_catalog, product_template_id FROM products WHERE ' . $whereSql . ' ORDER BY id DESC' . $limitSql, $params],
                ['SELECT ' . $coloane . ' FROM products WHERE ' . $whereSql . ' ORDER BY id DESC' . $limitSql, $params],
                ['SELECT id, name, slug, short_description, NULL AS product_highlights, category, price, sale_price, NULL AS sale_price_periods_json, 0 AS bbd_enabled, NULL AS bbd_entries_json, 0 AS post_cart_note_enabled, NULL AS post_cart_note_text, 0 AS out_of_stock, image_url, gallery_json AS gallery_images_json, similar_products_json, label_popular AS badge_popular, label_best_seller AS badge_best_seller, label_seasonal AS badge_seasonal FROM products WHERE ' . $whereSql . ' ORDER BY id DESC' . $limitSql, $params],
                ['SELECT id, name, slug, short_description, NULL AS product_highlights, NULL AS category, price, NULL AS sale_price, NULL AS sale_price_periods_json, 0 AS bbd_enabled, NULL AS bbd_entries_json, 0 AS post_cart_note_enabled, NULL AS post_cart_note_text, 0 AS out_of_stock, image_url FROM products WHERE deleted_at IS NULL' . \App\Support\Catalog::conditieActive($this->cachedSettings($db)) . ' ORDER BY id DESC' . $limitSql, []],
            ];
            $rows = [];
            foreach ($interogari as $nr => [$sql, $parametri]) {
                try {
                    $stmt = $db->prepare($sql);
                    $stmt->execute($parametri);
                    $rows = $stmt->fetchAll();
                    break;
                } catch (Throwable $e) {
                    // Ultima interogare, ca înainte, nu se înghite.
                    if ($nr === array_key_last($interogari)) {
                        throw $e;
                    }
                }
            }

            $rows = is_array($rows) ? $rows : [];
            // Întâi așezarea manuală, apoi tăierea la limită: un produs mutat pe primul loc trebuie să apară și în
            // listele scurte, de pe prima pagină. Fără nicio poziție, ordinea e exact cea de mai sus.
            $rows = \App\Support\ProductOrder::aseaza($rows);
            if ($limit > 0) {
                $rows = array_slice($rows, 0, $limit);
            }
            $rows = array_map(fn (array $row): array => $this->normalizeProduct($row), $rows);
            // Numele categoriilor suplimentare, pentru filtrarea din catalog.
            $extraNume = \App\Support\ProductCategories::namesForProducts(
                $db,
                array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), $rows)
            );
            foreach ($rows as &$row) {
                $row['extra_categories'] = $extraNume[(int) ($row['id'] ?? 0)] ?? [];
            }
            unset($row);
            // Cu ERP-ul conectat, disponibilitatea vine din gestiune — pentru toate
            // listele construite din aici (acasă, produse similare, widget-uri).
            \App\Support\ErpStock::applyToProducts($db, $rows);
            return [$rows, $db];
        }

        $fallback = [
            [
                'id' => 1,
                'name' => 'Colagen Premium',
                'slug' => 'colagen-premium',
                'short_description' => 'Supliment pentru articulații și piele.',
                'price' => 149.00,
                'image_url' => '/assets/img/product-placeholder.svg',
            ],
            [
                'id' => 2,
                'name' => 'Vitamina C 1000',
                'slug' => 'vitamina-c-1000',
                'short_description' => 'Suport imunitar zilnic.',
                'price' => 59.00,
                'image_url' => '/assets/img/product-placeholder.svg',
            ],
        ];

        if ($categoryFilter !== '') {
            $categoryFilterLc = mb_strtolower($categoryFilter);
            $fallback = array_values(array_filter($fallback, static function (array $item) use ($categoryFilterLc): bool {
                return mb_strtolower(trim((string) ($item['category'] ?? ''))) === $categoryFilterLc;
            }));
        }
        if ($limit > 0) {
            $fallback = array_slice($fallback, 0, $limit);
        }

        return [$fallback, null];
    }

    private function db(): ?PDO
    {
        $config = require __DIR__ . '/../../../config/app.php';
        return Database::connection($config['db']);
    }

    /**
     * Eliberează lacătul sesiunii cererii curente (WP-12 C4, din Biovitality `6cc6fc5`).
     *
     * PHP ține un lacăt exclusiv pe fișierul de sesiune de la `session_start()` până la finalul
     * scriptului, deci cererile aceluiași browser rulează una după alta. O cerere de fundal lentă
     * (heartbeat-ul din checkout, sumarul coșului plutitor, catalogul, cele mai vândute; pe un
     * magazin cu ERP, și stocul din ERP) ținea astfel în loc clicurile vizitatorului.
     *
     * Se cheamă DOAR după ce s-a citit din `$_SESSION` tot ce trebuie, într-o cerere care nu scrie
     * nimic de păstrat în ea: superglobala rămâne citibilă, dar ce se mai scrie nu se mai salvează
     * (verificat: sumarul nu scrie coșul; `Cart` normalizează doar ce citește; `CustomerAuth::user`
     * deloghează un cont șters, iar pierderea acelei scrieri e fără urmări, cererea următoare o
     * face din nou). `session_id()` și `Sesiune::cheieCosAbandonat()` merg în continuare.
     */
    private function elibereazaSesiunea(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    private function findProductById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        $db = $this->db();
        if (!$db instanceof PDO) {
            [$fallbackProducts] = $this->loadProducts();
            foreach ($fallbackProducts as $product) {
                if ((int) ($product['id'] ?? 0) === $id) {
                    return $product;
                }
            }

            return null;
        }

        $stmt = $db->prepare('SELECT id, name, slug, stock, out_of_stock, preorder_enabled, preorder_max_per_order, preorder_max_total, bbd_enabled, bbd_entries_json FROM products WHERE id = :id AND is_active = 1 AND deleted_at IS NULL LIMIT 1');
        $stmt->execute(['id' => $id]);
        $product = $stmt->fetch() ?: null;
        if (!is_array($product)) {
            return null;
        }

        $product = $this->normalizeProduct($product);
        // Disponibilitatea reală vine din gestiunea ERP (stoc minus rezervări).
        $product = \App\Support\ErpStock::applyToProduct($db, $product);
        $product['bbd_entries'] = $this->decorateProductBbdEntriesWithAvailability($product);
        return $product;
    }

    /**
     * Pluginul pachete_produse (PacheteProduseController, „Schimbă în pachet”): verificările lui „Adaugă în coș” pentru pachetul
     * care ia locul produsului (găsit și activ, nu epuizat, în limita stocului din ERP, cu ce e deja în coș), în ordinea și cu
     * mesajele codului Biovitality (7391226).
     *
     * @return array{ok: bool, message: string, status: int, nume: string}
     */
    public function verificaPachetPentruCos(int $idPachet, int $cantitate): array
    {
        $pachet = $this->findProductById($idPachet);
        if ($pachet === null) {
            return ['ok' => false, 'message' => 'Pachetul nu a fost găsit.', 'status' => 404, 'nume' => ''];
        }
        if ((int) ($pachet['out_of_stock'] ?? 0) === 1) {
            return ['ok' => false, 'message' => 'Pachetul este epuizat momentan.', 'status' => 409, 'nume' => ''];
        }
        $limita = $this->limitaStocProdus($pachet);
        if ($limita !== null && $this->cantitateInCos($idPachet) + $cantitate > $limita) {
            return ['ok' => false, 'message' => $this->mesajStocInsuficient($limita), 'status' => 409, 'nume' => ''];
        }

        return ['ok' => true, 'message' => '', 'status' => 200, 'nume' => (string) ($pachet['name'] ?? 'ales')];
    }

    /** Pluginul pachete_produse (PacheteProduseController): răspunsul coșului flotant, ca după orice schimbare din el. */
    public function raspunsCosFlotant(?PDO $db): array
    {
        return $this->buildFloatingCartPayload($db);
    }

    private function buildFloatingCartPayload(?PDO $db): array
    {
        $settings = Settings::all($db);
        $summary = CheckoutCalculator::buildSummary($db, $settings);
        $loyaltyConfig = LoyaltyService::config($settings);
        $eligibleAmount = max(
            0.0,
            (float) ($summary['subtotal'] ?? 0.0)
                - (float) ($summary['discount'] ?? 0.0)
                - (float) ($summary['points_discount'] ?? 0.0)
        );
        $earnedPoints = LoyaltyService::estimateEarnPoints($settings, $eligibleAmount);

        $productMap = [];
        $cartIds = array_map(static fn (array $line): int => (int) ($line['id'] ?? 0), (array) ($summary['lines'] ?? []));
        $safeIds = array_values(array_filter($cartIds, static fn (int $id): bool => $id > 0));
        if ($safeIds !== [] && $db instanceof PDO) {
            $placeholders = implode(',', array_fill(0, count($safeIds), '?'));
            $stmt = $db->prepare(
                "SELECT id, image_url, short_description, vat_percent, vat_included
                 FROM products
                 WHERE id IN ($placeholders)"
            );
            $stmt->execute($safeIds);
            foreach ($stmt->fetchAll() as $productRow) {
                if (!is_array($productRow)) {
                    continue;
                }
                $productMap[(int) ($productRow['id'] ?? 0)] = [
                    'image_url' => (string) ($productRow['image_url'] ?? ''),
                    'short_description' => trim((string) ($productRow['short_description'] ?? '')),
                    'vat_percent' => (float) ($productRow['vat_percent'] ?? 19.0),
                    'vat_included' => (int) ($productRow['vat_included'] ?? 1) === 1,
                ];
            }
        }

        $isBucharest = strtolower(trim((string) ($summary['county'] ?? ''))) === 'bucuresti';
        $includeCouponsForShipping = ((string) ($settings['shipping_include_coupons'] ?? '1')) === '1';
        $floatingCartFreeShippingThresholdRaw = (float) str_replace(',', '.', (string) ($settings['floating_cart_free_shipping_threshold'] ?? '0'));
        $shippingFreeThreshold = $floatingCartFreeShippingThresholdRaw > 0
            ? $floatingCartFreeShippingThresholdRaw
            : (
                $isBucharest
                    ? (float) ($settings['shipping_free_bucharest'] ?? 200)
                    : (float) ($settings['shipping_free_province'] ?? 200)
            );
        $shippingReference = $includeCouponsForShipping
            ? max(
                0.0,
                (float) ($summary['subtotal'] ?? 0.0)
                    - (float) ($summary['discount'] ?? 0.0)
                    - (float) ($summary['points_discount'] ?? 0.0)
            )
            : max(0.0, (float) ($summary['subtotal'] ?? 0.0));
        // Pluginul campanii: cu oferta în coș, referința pragului e a sumarului (CheckoutCalculator::buildSummary: subtotalul de
        // dinainte de ofertă, minus reducerile doar cu „shipping_include_coupons”), cea după care se socotește transportul. Fără
        // „shipping_include_coupons”, subtotalul de mai sus (redus de ofertă) spunea „Mai adaugă X lei” deși transportul era deja
        // gratuit. Fără ofertă, cele două sunt aceeași sumă.
        if (is_array($summary['campanie_oferta'] ?? null) && isset($summary['shipping_reference']) && empty($summary['shipping_free_by_product'])) {
            $shippingReference = max(0.0, (float) $summary['shipping_reference']);
        }
        $shippingRemainingForFree = max(0.0, $shippingFreeThreshold - $shippingReference);
        // WP-20 (C14a): transportul gratuit dintr-un produs: coșul flotant arată direct „Gratuit”.
        $gratuitDinProdus = !empty($summary['shipping_free_by_product']);
        if ($gratuitDinProdus) {
            $shippingRemainingForFree = 0.0;
        }

        $lines = [];
        $vatTotal = 0.0;
        foreach ((array) ($summary['lines'] ?? []) as $line) {
            if (!is_array($line)) {
                continue;
            }
            $id = (int) ($line['id'] ?? 0);
            $productMeta = is_array($productMap[$id] ?? null) ? $productMap[$id] : [];
            $lineTotal = (float) ($line['line_total'] ?? 0);
            $vatPercent = max(0.0, min(100.0, (float) ($productMeta['vat_percent'] ?? 19.0)));
            $vatIncluded = (bool) ($productMeta['vat_included'] ?? true);
            $vatValue = $vatPercent > 0.0
                ? (
                    $vatIncluded
                        ? ($lineTotal - ($lineTotal / (1.0 + ($vatPercent / 100.0))))
                        : ($lineTotal * ($vatPercent / 100.0))
                )
                : 0.0;
            $vatTotal += $vatValue;
            $cartItemKey = (string) ($line['cart_item_key'] ?? Cart::itemKey($id, (string) ($line['bbd_key'] ?? '')));
            $lineCouponDiscount = max(0.0, (float) ($line['coupon_discount'] ?? 0.0));
            $lineTotalAfterCoupon = max(
                0.0,
                (float) ($line['line_total_after_coupon'] ?? ($lineTotal - $lineCouponDiscount))
            );
            $lines[] = [
                'id' => $cartItemKey,
                'item_key' => $cartItemKey,
                'product_id' => $id,
                'name' => (string) ($line['name'] ?? ''),
                'slug' => (string) ($line['slug'] ?? ''),
                'url' => '/produs/' . rawurlencode((string) ($line['slug'] ?? '')),
                'image_url' => (string) ($productMeta['image_url'] ?? '/assets/img/product-placeholder.svg'),
                'short_description' => (string) ($productMeta['short_description'] ?? ''),
                'bbd_label' => trim((string) ($line['bbd_label'] ?? '')),
                'quantity' => (int) ($line['quantity'] ?? 1),
                'price' => (float) ($line['price'] ?? 0),
                'line_total' => $lineTotal,
                'coupon_discount' => $lineCouponDiscount,
                'line_total_after_coupon' => $lineTotalAfterCoupon,
                'vat_percent' => $vatPercent,
                'vat_included' => $vatIncluded,
                'vat_value' => $vatValue,
            ];
            // Pluginul campanii: oferta campaniei pe linie (doar pe liniile reduse; altfel linia e cea de dinainte).
            if (!empty($line['campanie_reducere'])) {
                $lines[count($lines) - 1] += [
                    'campanie_reducere' => (float) $line['campanie_reducere'],
                    'campanie_total_inainte' => (float) ($line['campanie_total_inainte'] ?? $lineTotal),
                    'campanie_eticheta' => (string) ($summary['campanie_oferta']['eticheta'] ?? ''),
                ];
            }
            // Pachetele din care face parte produsul (pluginul pachete_produse, din Biovitality 7391226): coșul flotant le arată pe
            // linie, cu „Vezi pachetul” și „Schimbă în pachet”. Doar pe liniile care au (fără plugin, niciuna).
            if (is_array($line['bundle_hints'] ?? null) && $line['bundle_hints'] !== []) {
                $lines[count($lines) - 1]['bundle_hints'] = array_map(static fn (array $p): array => [
                    'id' => (int) ($p['id'] ?? 0),
                    'name' => (string) ($p['name'] ?? ''),
                    'url' => (string) ($p['url'] ?? ''),
                    'price' => (float) ($p['price'] ?? 0),
                    'image_url' => (string) ($p['image_url'] ?? ''),
                ], $line['bundle_hints']);
            }
        }

        $raspuns = [
            'ok' => true,
            'items_count' => Cart::countItems(),
            'lines' => $lines,
            'subtotal' => (float) ($summary['subtotal'] ?? 0),
            'subtotal_without_vat' => (float) ($summary['subtotal_without_vat'] ?? ($summary['subtotal'] ?? 0)),
            'discount' => (float) ($summary['discount'] ?? 0),
            'points_discount' => (float) ($summary['points_discount'] ?? 0),
            'shipping' => (float) ($summary['shipping'] ?? 0),
            'vat_total' => $vatTotal,
            'total' => (float) ($summary['total'] ?? 0),
            'coupon' => is_array($summary['coupon'] ?? null) ? [
                'code' => (string) (($summary['coupon']['code'] ?? '')),
                'type' => (string) (($summary['coupon']['type'] ?? '')),
                'value' => (float) (($summary['coupon']['value'] ?? 0.0)),
                'applies_only_selected_products' => ((int) (($summary['coupon']['applies_only_selected_products'] ?? 0))) === 1,
                'eligible_subtotal' => (float) (($summary['coupon']['eligible_subtotal'] ?? 0.0)),
            ] : null,
            'coupon_error' => trim((string) ($summary['coupon_error'] ?? '')),
            'points' => [
                'available' => (int) ($summary['points']['available'] ?? 0),
                'requested' => (int) ($summary['points']['requested'] ?? 0),
                'applied' => (int) ($summary['points']['applied'] ?? 0),
                'error' => (string) ($summary['points']['error'] ?? ''),
            ],
            'estimated_earned_points' => $earnedPoints,
            'shipping_free_threshold' => $shippingFreeThreshold,
            'shipping_remaining_for_free' => $shippingRemainingForFree,
            'checkout_url' => '/checkout',
            'cart_url' => '/cos',
            'continue_shopping_url' => \App\Support\Catalog::url($this->cachedSettings($db)),
        ];
        if ($gratuitDinProdus) {
            // Doar atunci: răspunsul unui coș obișnuit rămâne exact cel de dinainte.
            $raspuns['shipping_free_by_product'] = true;
        }
        // Pluginul campanii: oferta campaniei (textul, reducerea deja inclusă în prețuri, îndemnul), doar cu ea în coș.
        if (is_array($summary['campanie_oferta'] ?? null)) {
            $raspuns['campanie_oferta'] = [
                'text' => (string) $summary['campanie_oferta']['text'],
                'reducere' => (float) $summary['campanie_oferta']['reducere'],
                'indiciu' => (string) $summary['campanie_oferta']['indiciu'],
                'cupon_exclus' => (bool) $summary['campanie_oferta']['cupon_exclus'],
            ];
        }
        // Pluginul pachete_produse: foaia de stil a casetei pachetelor, doar când o linie are pachete propuse.
        $stiluriPachete = \App\Support\PacheteProduse::adresaStiluri((array) ($summary['lines'] ?? []));
        if ($stiluriPachete !== '') {
            $raspuns['pachete_css'] = $stiluriPachete;
        }
        return $raspuns;
    }

    private function requestPayload(): array
    {
        $payload = $_POST;
        if ($payload !== [] && is_array($payload)) {
            return $payload;
        }

        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function loadBestSellersFromCompletedOrders(int $limit = 4): array
    {
        // WP-19 (C8): fără produsele inactive, cu catalog_ascunde_inactive pornit.
        $faraInactive = \App\Support\Catalog::conditieActive($this->cachedSettings($this->db()), 'p');
        $db = $this->db();
        if (!$db instanceof PDO) {
            return [];
        }
        // Pluginul cadouri_checkout: liniile de cadou (prețul 0) nu sunt vânzări.
        $faraCadou = \App\Support\CadouriCheckout::faraLiniiCadou($db);
        CheckoutCalculator::ensureProductVatSchema($db);

        $limitSql = max(1, min(24, $limit));
        $queryCandidates = [
            'SELECT p.id, p.name, p.slug, p.short_description, p.category, p.price, p.sale_price, p.sale_price_periods_json, p.discount_badge_mode, p.out_of_stock, p.image_url,
                    COALESCE(r.reviews_count, 0) AS reviews_count,
                    COALESCE(r.reviews_average, 0) AS reviews_average,
                    SUM(oi.quantity) AS sold_qty
             FROM order_items oi
             INNER JOIN orders o ON o.id = oi.order_id
             INNER JOIN products p ON p.id = oi.product_id
             LEFT JOIN (
                SELECT product_id, COUNT(*) AS reviews_count, AVG(rating) AS reviews_average
                FROM product_reviews
                WHERE is_approved = 1
                GROUP BY product_id
             ) r ON r.product_id = p.id
             WHERE o.status = "completed"
               AND p.deleted_at IS NULL' . $faraInactive . $faraCadou . '
             GROUP BY p.id, p.name, p.slug, p.short_description, p.category, p.price, p.sale_price, p.sale_price_periods_json, p.discount_badge_mode, p.out_of_stock, p.image_url, r.reviews_count, r.reviews_average
             ORDER BY sold_qty DESC, p.id DESC
             LIMIT ' . $limitSql,
            'SELECT p.id, p.name, p.slug, p.short_description, p.category, p.price, p.sale_price, p.sale_price_periods_json, p.discount_badge_mode, p.out_of_stock, p.image_url,
                    COALESCE(r.reviews_count, 0) AS reviews_count,
                    COALESCE(r.reviews_average, 0) AS reviews_average,
                    SUM(oi.quantity) AS sold_qty
             FROM order_items oi
             INNER JOIN orders o ON o.id = oi.order_id
             INNER JOIN products p ON p.id = oi.product_id
             LEFT JOIN (
                SELECT product_id, COUNT(*) AS reviews_count, AVG(rating) AS reviews_average
                FROM reviews
                WHERE is_approved = 1
                GROUP BY product_id
             ) r ON r.product_id = p.id
             WHERE o.status = "completed"
               AND p.deleted_at IS NULL' . $faraInactive . $faraCadou . '
             GROUP BY p.id, p.name, p.slug, p.short_description, p.category, p.price, p.sale_price, p.sale_price_periods_json, p.discount_badge_mode, p.out_of_stock, p.image_url, r.reviews_count, r.reviews_average
             ORDER BY sold_qty DESC, p.id DESC
             LIMIT ' . $limitSql,
            'SELECT p.id, p.name, p.slug, p.short_description, p.category, p.price, p.sale_price, NULL AS sale_price_periods_json, 0 AS out_of_stock, p.image_url,
                    COALESCE(r.reviews_count, 0) AS reviews_count,
                    COALESCE(r.reviews_average, 0) AS reviews_average,
                    SUM(oi.quantity) AS sold_qty
             FROM order_items oi
             INNER JOIN orders o ON o.id = oi.order_id
             INNER JOIN products p ON p.id = oi.product_id
             LEFT JOIN (
                SELECT product_id, COUNT(*) AS reviews_count, AVG(rating) AS reviews_average
                FROM product_reviews
                WHERE is_approved = 1
                GROUP BY product_id
             ) r ON r.product_id = p.id
             WHERE o.status = "completed"
               AND p.deleted_at IS NULL' . $faraInactive . $faraCadou . '
             GROUP BY p.id, p.name, p.slug, p.short_description, p.category, p.price, p.sale_price, p.image_url, r.reviews_count, r.reviews_average
             ORDER BY sold_qty DESC, p.id DESC
             LIMIT ' . $limitSql,
            'SELECT p.id, p.name, p.slug, p.short_description, p.category, p.price, p.sale_price, NULL AS sale_price_periods_json, 0 AS out_of_stock, p.image_url,
                    COALESCE(r.reviews_count, 0) AS reviews_count,
                    COALESCE(r.reviews_average, 0) AS reviews_average,
                    SUM(oi.quantity) AS sold_qty
             FROM order_items oi
             INNER JOIN orders o ON o.id = oi.order_id
             INNER JOIN products p ON p.id = oi.product_id
             LEFT JOIN (
                SELECT product_id, COUNT(*) AS reviews_count, AVG(rating) AS reviews_average
                FROM reviews
                WHERE is_approved = 1
                GROUP BY product_id
             ) r ON r.product_id = p.id
             WHERE o.status = "completed"
               AND p.deleted_at IS NULL' . $faraInactive . $faraCadou . '
             GROUP BY p.id, p.name, p.slug, p.short_description, p.category, p.price, p.sale_price, p.image_url, r.reviews_count, r.reviews_average
             ORDER BY sold_qty DESC, p.id DESC
             LIMIT ' . $limitSql,
        ];
        $stmt = false;
        foreach ($queryCandidates as $sql) {
            try {
                $stmt = $db->query($sql);
                if ($stmt) {
                    break;
                }
            } catch (Throwable) {
                $stmt = false;
            }
        }

        if (!$stmt) {
            return [];
        }

        $rows = $stmt->fetchAll() ?: [];
        \App\Support\ErpStock::applyToProducts($db, $rows);
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $normalized = $this->normalizeProduct($row);
            $slug = trim((string) ($normalized['slug'] ?? ''));
            $price = max(0.0, (float) ($normalized['price'] ?? 0.0));
            $basePrice = max(0.0, (float) ($normalized['base_price'] ?? $price));
            $hasSalePrice = (bool) ($normalized['has_sale_price'] ?? false)
                && $price > 0.0
                && $basePrice > $price;
            $items[] = [
                'id' => (int) ($normalized['id'] ?? 0),
                'name' => (string) ($normalized['name'] ?? 'Produs'),
                'slug' => $slug,
                'url' => $slug !== '' ? ('/produs/' . rawurlencode($slug)) : \App\Support\Catalog::urlSite(),
                'category' => trim((string) ($normalized['category'] ?? '')),
                'short_description' => trim((string) ($normalized['short_description'] ?? '')),
                'image_url' => (string) ($normalized['image_url'] ?? '/assets/img/product-placeholder.svg'),
                'price' => $price,
                'sale_price' => $hasSalePrice ? $price : null,
                'regular_price' => $basePrice,
                'base_price' => $basePrice,
                'has_sale_price' => $hasSalePrice ? 1 : 0,
                'discount_badge_mode' => (string) ($normalized['discount_badge_mode'] ?? 'percent') === 'value' ? 'value' : 'percent',
                'discount_value_label' => $hasSalePrice ? rtrim(rtrim(number_format($basePrice - $price, 2, '.', ''), '0'), '.') : '',
                'price_label' => number_format($price, 2) . ' lei',
                'regular_price_label' => $hasSalePrice ? number_format($basePrice, 2) . ' lei' : '',
                'reviews_count' => max(0, (int) ($normalized['reviews_count'] ?? 0)),
                'reviews_average' => max(0.0, min(5.0, (float) ($normalized['reviews_average'] ?? 0.0))),
                'sold_qty' => max(0, (int) ($normalized['sold_qty'] ?? 0)),
                'out_of_stock' => (int) ($normalized['out_of_stock'] ?? 0) === 1 ? 1 : 0,
            ];
        }

        return $items;
    }

    private function jsonResponse(array $payload, int $statusCode = 200): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Plata prin ordin de plată (transfer bancar), pornită din Setări plăți. */
    public function opActiv(?array $settings = null): bool
    {
        if ($settings === null) {
            $db = $this->db();
            $settings = $db instanceof PDO ? $this->cachedSettings($db) : [];
        }
        return (string) ($settings['bank_transfer_enabled'] ?? '0') === '1';
    }

    /**
     * Metodele de card oferite în checkout, în ordinea preferinței. Fiecare
     * procesator are bifa lui în Setări plăți: Banca Transilvania (când e
     * pornită, prima), EuPlătesc, apoi Stripe. Bifa ascunde doar opțiunea din
     * checkout; plățile deja începute (retur, notificări, cron, butoanele din
     * admin) merg mai departe și cu procesatorul oprit. La fel licența: un
     * procesator al cărui plugin nu e „pornit” nu mai primește plăți noi.
     *
     * @return string[]
     */
    public function metodeCardActive(?array $settings = null): array
    {
        if ($settings === null) {
            $db = $this->db();
            $settings = $db instanceof PDO ? $this->cachedSettings($db) : [];
        }

        $metode = [];
        // Doar citim sesiunea de admin: o vizită în checkout nu are voie să-i
        // reîmprospăteze ceasul de inactivitate (sau să-l delogheze).
        if (\App\Support\Plugins::permiteInceput('plata_bt')
            && BtIpayPayments::vizibilInCheckout($settings, Auth::esteAdminGeneralFaraReimprospatare())) {
            $metode[] = PaymentMethods::BT_IPAY;
        }
        if (\App\Support\Plugins::permiteInceput('plata_euplatesc') && EuPlatescGateway::isEnabled($settings)) {
            $metode[] = 'euplatesc';
        }
        if (
            \App\Support\Plugins::permiteInceput('plata_stripe')
            && (string) ($settings['stripe_enabled'] ?? '0') === '1'
            && trim((string) ($settings['stripe_secret_key'] ?? '')) !== ''
        ) {
            $metode[] = 'stripe';
        }
        return $metode;
    }

    /**
     * Pornește plata EuPlătesc: construiește formularul semnat și îl afișează
     * într-o pagină care se auto-trimite către gateway. (EuPlătesc nu are un
     * URL de sesiune ca Stripe — cererea pleacă prin POST din browser.)
     *
     * @return array<string, string> câmpurile formularului
     */
    private function createEuPlatescRequest(
        PDO $db,
        int $orderId,
        string $orderNumber,
        array $summary,
        array $billing
    ): array {
        $settings = Settings::all($db);
        $appUrl = $this->appUrl();

        $fields = EuPlatescGateway::buildRequest($settings, [
            'order_number' => $orderNumber,
            'amount' => (float) ($summary['total'] ?? 0),
            'description' => 'Comanda ' . $orderNumber,
            'first_name' => (string) ($billing['billing_first_name'] ?? ''),
            'last_name' => (string) ($billing['billing_last_name'] ?? ''),
            'address' => (string) ($billing['billing_address_line1'] ?? ''),
            'city' => (string) ($billing['billing_city'] ?? ''),
            'county' => (string) ($billing['billing_county'] ?? ''),
            'zip' => (string) ($billing['billing_postcode'] ?? ''),
            'phone' => (string) ($billing['billing_phone'] ?? ''),
            'email' => (string) ($billing['billing_email'] ?? ''),
            'success_url' => $appUrl . '/checkout/succes/' . rawurlencode($orderNumber) . '?euplatesc=1',
            'failed_url' => $appUrl . '/checkout?euplatesc_failed=1',
            'silent_url' => $appUrl . '/webhook/euplatesc',
            'back_url' => $appUrl . '/checkout?euplatesc_cancelled=1',
        ]);

        $stmt = $db->prepare(
            'UPDATE orders SET payment_error = NULL WHERE id = :id AND deleted_at IS NULL'
        );
        $stmt->execute(['id' => $orderId]);

        return $fields;
    }

    /**
     * Confirmarea unei plăți de diferență. Adaugă suma la `paid_amount` și
     * retrimite comanda în ERP, ca încasarea de acolo să fie la zi.
     *
     * @param array<string, mixed> $response
     * @param array<string, mixed> $settings
     */
    private function aplicaPlataLink(PDO $db, array $response, string $referinta, array $settings): bool
    {
        if (!EuPlatescGateway::verifyResponse($response, (string) ($settings['euplatesc_secret_key'] ?? ''))) {
            return false;
        }
        $link = \App\Support\PaymentLink::dupaReferinta($db, $referinta);
        if ($link === null) {
            return false;
        }
        if (!EuPlatescGateway::isApproved($response)) {
            return true; // Refuz de card: linkul rămâne valabil pentru o nouă încercare.
        }

        // Suma încasată trebuie să fie exact cea cerută pe link.
        $incasat = round((float) ($response['amount'] ?? 0), 2);
        $cerut = round((float) ($link['amount'] ?? 0), 2);
        if (abs($incasat - $cerut) > 0.01) {
            return false;
        }

        // O diferență: suma se adaugă, iar ERP-ul află noua sumă încasată. Linkul de plată întreagă al unei comenzi cu
        // plata eșuată: comanda devine plătită ca după checkout (emailul, ERP-ul; PaymentLink::efecteDupaConfirmare).
        $confirmare = \App\Support\PaymentLink::confirmaPlataDetaliat(
            $db,
            $link,
            (string) ($response['ep_id'] ?? ''),
            (string) ($response['approval'] ?? '')
        );
        if ($confirmare['eroare']) {
            // Plata nu s-a putut scrie: EuPlătesc primește o eroare și trimite notificarea din nou.
            return false;
        }
        \App\Support\PaymentLink::efecteDupaConfirmare($db, $confirmare);
        return true;
    }

    /** Pagina pe care o deschide clientul din emailul cu diferența de plată. */
    public function paymentLinkPage(array $params): void
    {
        $db = $this->db();
        if (!$db instanceof PDO) {
            $this->renderPagina404('Linkul de plată nu este disponibil', 'Încearcă din nou peste câteva minute.');
            return;
        }
        [$link, $order, $eroare] = $this->incarcaLinkPlata($db, (string) ($params['token'] ?? ''));
        if ($link === null) {
            $this->renderPagina404('Link de plată invalid', $eroare, $db);
            return;
        }
        // WP-20 (X5): întoarcerea de la Stripe. Webhook-ul e sursa de adevăr, dar poate întârzia: întrebăm direct
        // Stripe de sesiunea acestui link, ca pagina să nu-i spună „de plată” o sumă pe care tocmai a achitat-o.
        $sesiuneStripe = trim((string) ($_GET['session_id'] ?? ''));
        if ($sesiuneStripe !== '' && (string) ($link['status'] ?? '') === \App\Support\PaymentLink::STATUS_ASTEPTARE
            && \App\Support\PaymentLink::procesator($link) === \App\Support\PaymentLink::PROCESATOR_STRIPE) {
            try {
                $this->sincronizeazaPlataLinkStripe($db, $link, $sesiuneStripe);
            } catch (Throwable) {
                // Stripe nu răspunde acum: confirmarea vine prin webhook.
            }
            $link = \App\Support\PaymentLink::dupaId($db, (int) $link['id']) ?? $link;
        }

        $procesator = \App\Support\PaymentLink::procesorEfectiv($link, Settings::all($db));
        $esteplatit = (string) ($link['status'] ?? '') === \App\Support\PaymentLink::STATUS_PLATIT;
        // O plată BT a linkului e autorizată, dar încasarea (imediată) încă nu
        // s-a confirmat: clientul nu trebuie să plătească din nou.
        $inCurs = !$esteplatit && BtIpayPayments::areTabele($db)
            && BtIpayPayments::plataLinkInCurs($db, (int) $link['id']) !== null;
        // Întoarcerea de la bancă cu plata încă neconfirmată: o reverificăm
        // la reîncărcare (doar browserul care a pornit plata).
        $refVerificare = trim((string) ($_GET['verificare'] ?? ''));
        $urlReverificare = $refVerificare !== '' && BtIpayPayments::sesiuneaDetine($refVerificare)
            ? '/checkout/bt/retur?ref=' . rawurlencode($refVerificare)
            : '';

        $integrala = \App\Support\PaymentLink::esteIntegral($link);
        View::render('site/payment-link', [
            'title' => ($integrala ? 'Finalizează plata' : 'Plata diferenței') . ' — comanda ' . (string) ($order['order_number'] ?? ''),
            'integrala' => $integrala,
            'link' => $link,
            'order' => $order,
            'esteplatit' => $esteplatit,
            'procesator' => $procesator,
            'procesorOprit' => \App\Support\PaymentLink::procesorScosDinLicenta($procesator),
            'inCurs' => $inCurs || ($urlReverificare !== '' && !$esteplatit),
            'urlReverificare' => $urlReverificare,
        ]);
    }

    /** Pornește plata cu cardul pentru diferența de pe link. */
    public function paymentLinkStart(array $params): void
    {
        $db = $this->db();
        if (!$db instanceof PDO) {
            $this->renderPagina404('Linkul de plată nu este disponibil', 'Încearcă din nou peste câteva minute.');
            return;
        }
        [$link, $order, $eroare] = $this->incarcaLinkPlata($db, (string) ($params['token'] ?? ''));
        if ($link === null || (string) ($link['status'] ?? '') !== \App\Support\PaymentLink::STATUS_ASTEPTARE) {
            $this->renderPagina404('Link de plată invalid', $eroare !== '' ? $eroare : 'Plata a fost deja făcută.', $db);
            return;
        }

        $settings = Settings::all($db);
        $appUrl = $this->appUrl();
        $numarComanda = (string) ($order['order_number'] ?? '');

        // Procesatorul linkului nu mai e în licența site-ului: nicio plată nouă prin el.
        if (\App\Support\PaymentLink::procesorScosDinLicenta(\App\Support\PaymentLink::procesorEfectiv($link, $settings))) {
            header('Location: /plata/' . rawurlencode((string) $link['token']));
            return;
        }

        if (BtIpayPayments::areTabele($db) && BtIpayPayments::plataLinkInCurs($db, (int) $link['id']) !== null) {
            // Plata BT a acestui link e deja autorizată și se încasează: nu
            // pornim alta, pe niciun procesator (clientul ar plăti de două ori).
            Flash::set('error', 'Plata acestui link a fost deja autorizată și se încasează acum; nu e nevoie să plătești din nou.');
            header('Location: /plata/' . rawurlencode((string) $link['token']));
            return;
        }

        $integrala = \App\Support\PaymentLink::esteIntegral($link);
        if (\App\Support\PaymentLink::procesorEfectiv($link, $settings) === \App\Support\PaymentLink::PROCESATOR_BT) {
            // Diferența prin Banca Transilvania: o plată separată la bancă, pe
            // numărul linkului, încasată imediat după autorizare. Plata întreagă a
            // unei comenzi: o plată obișnuită a comenzii, în două faze, ca la checkout.
            $start = $integrala
                ? BtIpayPayments::pornestePlataIntegrala($db, $link, $appUrl . '/checkout/bt/retur', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))
                : BtIpayPayments::pornestePlataLink($db, $link, $appUrl . '/checkout/bt/retur', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
            if (!$start['ok']) {
                Flash::set('error', 'Plata nu a putut fi pornită: ' . $start['eroare']);
                header('Location: /plata/' . rawurlencode((string) $link['token']));
                return;
            }
            BtIpayPayments::memoreazaInSesiune($start['numar']);
            header('Location: ' . $start['url']);
            return;
        }

        if (\App\Support\PaymentLink::procesorEfectiv($link, $settings) === \App\Support\PaymentLink::PROCESATOR_STRIPE) {
            // WP-20 (X5, din Biovitality): diferența prin Stripe Checkout, o sesiune separată pe referința linkului.
            $secretKey = trim((string) ($settings['stripe_secret_key'] ?? ''));
            $campuri = $this->campuriStripeLink($link, $order, $settings, $appUrl);
            if ($secretKey === '' || $campuri === null) {
                $this->renderPagina404('Plata nu poate fi pornită', $secretKey === '' ? 'Plata cu cardul nu este configurată.' : 'Suma linkului este invalidă.', $db);
                return;
            }
            try {
                $session = $this->sesiuneStripeLink($db, $link, $secretKey, $campuri);
            } catch (Throwable $e) {
                $this->renderPagina404('Plata nu a putut fi pornită', $e->getMessage(), $db);
                return;
            }
            if ($session === null) {
                // Sesiunea pornită înainte a fost plătită între timp: linkul e plătit.
                header('Location: /plata/' . rawurlencode((string) $link['token']) . '?platit=1');
                return;
            }
            $checkoutUrl = trim((string) ($session['url'] ?? ''));
            if ($checkoutUrl === '') {
                $this->renderPagina404('Plata nu a putut fi pornită', 'Stripe nu a returnat o adresă de plată.', $db);
                return;
            }
            header('Location: ' . $checkoutUrl, true, 303);
            return;
        }

        try {
            $fields = EuPlatescGateway::buildRequest($settings, [
                // Referința e unică per încercare; la întoarcere o recunoaștem
                // ca aparținând comenzii.
                'order_number' => (string) $link['referinta'],
                'amount' => round((float) $link['amount'], 2),
                'description' => ($integrala ? 'Comanda ' : 'Diferență comanda ') . $numarComanda,
                'first_name' => (string) ($order['billing_first_name'] ?? ''),
                'last_name' => (string) ($order['billing_last_name'] ?? ''),
                'address' => (string) ($order['billing_address_line1'] ?? ''),
                'city' => (string) ($order['billing_city'] ?? ''),
                'county' => (string) ($order['billing_county'] ?? ''),
                'zip' => (string) ($order['billing_postcode'] ?? ''),
                'phone' => (string) ($order['billing_phone'] ?? ''),
                'email' => (string) ($order['billing_email'] ?? ''),
                'success_url' => $appUrl . '/plata/' . rawurlencode((string) $link['token']) . '?platit=1',
                'failed_url' => $appUrl . '/plata/' . rawurlencode((string) $link['token']) . '?esuat=1',
                'silent_url' => $appUrl . '/webhook/euplatesc',
                'back_url' => $appUrl . '/plata/' . rawurlencode((string) $link['token']),
            ]);
        } catch (Throwable $e) {
            $this->renderPagina404('Plata nu a putut fi pornită', $e->getMessage(), $db);
            return;
        }

        View::render('site/euplatesc-redirect', [
            'title' => 'Redirecționare către plată',
            'gatewayUrl' => EuPlatescGateway::GATEWAY_URL,
            'fields' => $fields,
            'orderNumber' => $numarComanda,
        ]);
    }

    /**
     * Sesiunea Stripe Checkout a unui link: cea pornită înainte, dacă e încă deschisă (aceeași pagină de plată: a doua
     * filă, „înapoi”, un al doilea clic), altfel una nouă, care expiră singură după LINK_STRIPE_MINUTE minute; id-ul ei
     * rămâne pe link (`ep_id`, până la plată). O sesiune pornită înainte și plătită între timp se confirmă aici (întoarce
     * null: linkul e plătit). Dacă Stripe nu spune ce e cu sesiunea de dinainte, nu se face alta (excepție): altfel
     * clientul ar putea plăti de două ori. Pe rând, pe link (lacăt MySQL).
     *
     * @param array<string, mixed> $link
     * @param array<string, string> $campuri
     * @return array<string, mixed>|null
     */
    private function sesiuneStripeLink(PDO $db, array $link, string $secretKey, array $campuri): ?array
    {
        $lacat = 'link-stripe:' . (int) $link['id'];
        if (!\App\Support\PaymentLink::blocheaza($db, $lacat, 10)) {
            throw new RuntimeException('Plata acestui link se pornește chiar acum; reîncearcă în câteva secunde.');
        }
        try {
            $link = \App\Support\PaymentLink::dupaId($db, (int) $link['id']) ?? $link;
            if ((string) ($link['status'] ?? '') !== \App\Support\PaymentLink::STATUS_ASTEPTARE) {
                return null;
            }
            $veche = trim((string) ($link['ep_id'] ?? ''));
            if (str_starts_with($veche, 'cs_')) {
                $sesiune = StripeGateway::retrieveCheckoutSession($secretKey, $veche);
                $tokenSesiune = trim((string) ($sesiune['metadata']['payment_link_token'] ?? ''));
                if ($tokenSesiune !== '' && hash_equals((string) ($link['token'] ?? ''), $tokenSesiune)) {
                    if ($this->sesiuneStripePlatita($sesiune)) {
                        $this->applyStripeSessionResult($db, $sesiune, true);
                        return null;
                    }
                    if (strtolower((string) ($sesiune['status'] ?? '')) === 'open' && trim((string) ($sesiune['url'] ?? '')) !== '') {
                        return $sesiune;
                    }
                }
            }
            $sesiune = StripeGateway::createCheckoutSession($secretKey, $campuri);
            $id = trim((string) ($sesiune['id'] ?? ''));
            if ($id !== '') {
                $db->prepare('UPDATE order_payment_links SET ep_id = :id WHERE id = :l AND status = :s')->execute([
                    'id' => substr($id, 0, 64), 'l' => (int) $link['id'], 's' => \App\Support\PaymentLink::STATUS_ASTEPTARE,
                ]);
            }
            return $sesiune;
        } finally {
            \App\Support\PaymentLink::elibereaza($db, $lacat);
        }
    }

    /** Cât trăiește sesiunea Stripe a unui link (minute; Stripe cere cel puțin 30). */
    private const LINK_STRIPE_MINUTE = 35;

    /**
     * WP-20 (X5): câmpurile sesiunii Stripe Checkout pentru diferența de pe un link: suma în subunități (bani), referința
     * linkului (`client_reference_id`, nu numărul comenzii: la întoarcere trebuie să știm că e o diferență, nu plata
     * inițială) și cheia linkului în metadate, pe sesiune și pe plată (`payment_link_token`), după care webhook-ul o
     * recunoaște. Fără `metadata[order_number]` / `[order_id]`: drumul plății inițiale nu are voie s-o ia drept a lui.
     * Null când suma nu e pozitivă.
     *
     * @param array<string, mixed> $link
     * @param array<string, mixed> $order
     * @param array<string, mixed> $settings
     * @return array<string, string>|null
     */
    private function campuriStripeLink(array $link, array $order, array $settings, string $appUrl): ?array
    {
        $suma = $this->toMinorAmount((float) ($link['amount'] ?? 0));
        if ($suma <= 0) {
            return null;
        }
        $currency = strtolower(trim((string) ($settings['stripe_currency'] ?? 'ron')));
        if (!preg_match('/^[a-z]{3}$/', $currency)) {
            $currency = 'ron';
        }
        $token = rawurlencode((string) ($link['token'] ?? ''));
        $numarComanda = (string) ($order['order_number'] ?? '');
        $campuri = [
            'payment_method_types[0]' => 'card',
            'mode' => 'payment',
            'success_url' => $appUrl . '/plata/' . $token . '?platit=1&session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $appUrl . '/plata/' . $token . '?esuat=1',
            'client_reference_id' => (string) ($link['referinta'] ?? ''),
            'metadata[payment_link_token]' => (string) ($link['token'] ?? ''),
            'metadata[payment_link_reference]' => (string) ($link['referinta'] ?? ''),
            'payment_intent_data[metadata][payment_link_token]' => (string) ($link['token'] ?? ''),
            'line_items[0][price_data][currency]' => $currency,
            'line_items[0][price_data][product_data][name]' => (\App\Support\PaymentLink::esteIntegral($link) ? 'Comanda ' : 'Diferență comanda ') . $numarComanda,
            'line_items[0][price_data][unit_amount]' => (string) $suma,
            'line_items[0][quantity]' => '1',
            'locale' => 'auto',
            // Sesiunea expiră singură, ca o pagină de plată uitată deschisă să nu mai poată fi plătită peste câteva zile.
            'expires_at' => (string) (time() + self::LINK_STRIPE_MINUTE * 60),
        ];
        $email = trim((string) ($order['billing_email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $campuri['customer_email'] = $email;
        }
        return $campuri;
    }

    /**
     * WP-20 (X5): întoarcerea clientului de la Stripe pe pagina linkului. Sesiunea trebuie să fie a ACESTUI link (cheia
     * din metadate), altfel nu se face nimic: o sesiune a altei comenzi, pusă în adresă, nu are voie să atingă nimic.
     *
     * @param array<string, mixed> $link
     */
    private function sincronizeazaPlataLinkStripe(PDO $db, array $link, string $sessionId): void
    {
        $secretKey = trim((string) (Settings::all($db)['stripe_secret_key'] ?? ''));
        if ($secretKey === '') {
            return;
        }
        $session = StripeGateway::retrieveCheckoutSession($secretKey, $sessionId, ['expand[]' => 'payment_intent']);
        $tokenSesiune = trim((string) ($session['metadata']['payment_link_token'] ?? ''));
        if ($tokenSesiune === '' || !hash_equals((string) ($link['token'] ?? ''), $tokenSesiune)) {
            return;
        }
        $this->applyStripeSessionResult($db, $session, $this->sesiuneStripePlatita($session));
    }

    /** Sesiunea Stripe e plătită (ca la întoarcerea din checkout: sesiunea sau plata ei)? */
    private function sesiuneStripePlatita(array $session): bool
    {
        $paymentStatus = strtolower(trim((string) ($session['payment_status'] ?? '')));
        $intentStatus = is_array($session['payment_intent'] ?? null)
            ? strtolower(trim((string) ($session['payment_intent']['status'] ?? '')))
            : '';
        return in_array($paymentStatus, ['paid', 'no_payment_required'], true) || $intentStatus === 'succeeded';
    }

    /**
     * WP-20 (X5, din Biovitality): confirmarea Stripe a unei plăți de diferență. Adaugă suma la `paid_amount`
     * (PaymentLink::confirmaPlata, idempotentă) și retrimite comanda în ERP; starea comenzii nu se schimbă (era deja
     * plătită). Suma încasată trebuie să fie exact cea a linkului, în subunități, și linkul trebuie să fie unul Stripe.
     *
     * @param array<string, mixed> $session
     */
    private function aplicaPlataLinkStripe(PDO $db, array $session): bool
    {
        $token = trim((string) ($session['metadata']['payment_link_token'] ?? ''));
        $link = $token !== '' ? \App\Support\PaymentLink::dupaToken($db, $token) : null;
        if ($link === null || \App\Support\PaymentLink::procesator($link) !== \App\Support\PaymentLink::PROCESATOR_STRIPE) {
            return false;
        }
        $incasat = (int) ($session['amount_total'] ?? 0);
        $cerut = $this->toMinorAmount((float) ($link['amount'] ?? 0));
        if ($cerut <= 0 || $incasat !== $cerut) {
            return false;
        }
        $intent = $session['payment_intent'] ?? '';
        $intentId = is_array($intent) ? (string) ($intent['id'] ?? '') : (string) $intent;
        // Ca la EuPlătesc: diferența se adaugă, plata întreagă face comanda plătită ca după checkout.
        $confirmare = \App\Support\PaymentLink::confirmaPlataDetaliat($db, $link, (string) ($session['id'] ?? ''), $intentId);
        if ($confirmare['eroare']) {
            // Webhook-ul răspunde cu o eroare, ca Stripe să-l trimită din nou (evenimentul rămâne neprocesat).
            throw new RuntimeException('Plata linkului de plată nu s-a putut scrie; Stripe reîncearcă.');
        }
        \App\Support\PaymentLink::efecteDupaConfirmare($db, $confirmare);
        return true;
    }

    /**
     * Linkul de plată și comanda lui, validate.
     *
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>, 2: string}
     */
    private function incarcaLinkPlata(PDO $db, string $token): array
    {
        $link = \App\Support\PaymentLink::dupaToken($db, $token);
        if ($link === null) {
            return [null, [], 'Linkul nu există sau a fost înlocuit de unul mai nou.'];
        }
        if ((string) ($link['status'] ?? '') === \App\Support\PaymentLink::STATUS_ANULAT) {
            // Linkul de plată întreagă anulat fiindcă plata comenzii s-a confirmat totuși: clientul nu mai are nimic de plătit.
            $motivAnulare = \App\Support\PaymentLink::motivAnulare($db, $link);
            return [null, [], $motivAnulare !== '' ? $motivAnulare : 'Linkul a fost anulat. Cere-ne unul nou.'];
        }
        if (\App\Support\PaymentLink::esteExpirat($link)) {
            return [null, [], 'Linkul a expirat. Cere-ne unul nou.'];
        }

        $stmt = $db->prepare(
            'SELECT id, order_number, total, paid_amount, payment_status, status, deleted_at,
                    billing_first_name, billing_last_name, billing_email, billing_phone,
                    billing_address_line1, billing_city, billing_county, billing_postcode
             FROM orders WHERE id = :id AND deleted_at IS NULL LIMIT 1'
        );
        $stmt->execute(['id' => (int) $link['order_id']]);
        $order = $stmt->fetch();
        if (!is_array($order)) {
            return [null, [], 'Comanda asociată nu mai există.'];
        }
        // Linkul de plată întreagă al unei comenzi plătite între timp (plata inițială confirmată totuși), anulate sau cu
        // totalul schimbat, ori o diferență mai mare decât restul de acum: nu se mai plătește, ca nimeni să nu plătească
        // de două ori. Linkul se anulează (PaymentLink::motivLinkNeplatibil).
        $neplatibil = \App\Support\PaymentLink::motivLinkNeplatibil($link, $order);
        if ($neplatibil !== '' && !(BtIpayPayments::areTabele($db) && BtIpayPayments::plataLinkInCurs($db, (int) $link['id']) !== null)) {
            \App\Support\PaymentLink::anuleaza($db, (int) $link['id']);
            return [null, [], $neplatibil];
        }
        return [$link, $order, ''];
    }

    /**
     * Confirmarea EuPlătesc, venită fie pe silent URL (sursa de adevăr), fie
     * odată cu întoarcerea clientului. Idempotentă: o comandă deja plătită nu
     * retrimite emailul și nu repetă împingerea în ERP.
     *
     * @param array<string, mixed> $response
     */
    private function applyEuPlatescResult(PDO $db, array $response): bool
    {
        $orderNumber = trim((string) ($response['invoice_id'] ?? ''));
        if ($orderNumber === '') {
            return false;
        }

        $this->ensureStripeSchema($db);
        $settings = Settings::all($db);
        // Plata unei diferențe („204026-P1") merge pe alt drum: adaugă suma la
        // ce s-a încasat deja, fără să atingă starea comenzii.
        if (\App\Support\PaymentLink::pareReferintaDeLink($orderNumber)) {
            return $this->aplicaPlataLink($db, $response, $orderNumber, $settings);
        }
        if (!EuPlatescGateway::verifyResponse($response, (string) ($settings['euplatesc_secret_key'] ?? ''))) {
            // Un răspuns nesemnat corect nu are voie să schimbe starea plății,
            // dar tăcerea completă ar lăsa comanda blocată în „în așteptare"
            // fără nicio urmă. Lăsăm doar o notă de diagnostic.
            $this->noteazaRaspunsEuPlatescNevalidat($db, $orderNumber);

            return false;
        }

        $stmt = $db->prepare(
            'SELECT id, payment_status, total FROM orders
             WHERE order_number = :order_number AND deleted_at IS NULL
             LIMIT 1'
        );
        $stmt->execute(['order_number' => $orderNumber]);
        $order = $stmt->fetch() ?: null;
        if (!is_array($order)) {
            return false;
        }
        $orderId = (int) $order['id'];
        // Doar pentru refuz (o notificare de refuz nu atinge o comandă plătită); plata reușită se hotărăște atomic, mai jos.
        $eraPlatita = strtolower((string) ($order['payment_status'] ?? '')) === 'paid';

        $epId = substr(trim((string) ($response['ep_id'] ?? '')), 0, 64);
        $approval = substr(trim((string) ($response['approval'] ?? '')), 0, 64);

        if (!EuPlatescGateway::isApproved($response)) {
            if ($eraPlatita) {
                // O notificare de refuz nu poate anula o plată deja încasată.
                return true;
            }
            $db->prepare(
                "UPDATE orders
                 SET payment_status = 'failed',
                     status = CASE WHEN status IN ('pending_payment') THEN 'failed' ELSE status END,
                     payment_error = :payment_error,
                     euplatesc_ep_id = :ep_id
                 WHERE id = :id"
            )->execute([
                'payment_error' => substr(EuPlatescGateway::errorMessage($response), 0, 1000),
                'ep_id' => $epId !== '' ? $epId : null,
                'id' => $orderId,
            ]);
            LoyaltyService::refundRedeemedPointsForOrder($db, $orderId);
            LoyaltyService::reverseAwardedPointsForOrder($db, $orderId);
            \App\Support\ErpSync::anuleaza(
                $db,
                $orderId,
                'Plata a fost respinsă; comanda nu se trimite în ERP.'
            );
            return true;
        }

        // Suma încasată trebuie să fie cea a comenzii; altfel marcăm și oprim.
        $incasat = round((float) ($response['amount'] ?? 0), 2);
        $datorat = round((float) ($order['total'] ?? 0), 2);
        if (abs($incasat - $datorat) > 0.01) {
            // Nota „Plătită de două ori” rămâne (mesajul se adaugă), iar pe o comandă plătită ep_id-ul plății socotite nu se schimbă.
            $mesaj = 'Suma încasată (' . number_format($incasat, 2) . ') diferă de totalul comenzii ('
                . number_format($datorat, 2) . '). Verifică în panoul EuPlătesc' . ($epId !== '' ? ' (ep_id ' . $epId . ')' : '') . '.';
            $db->prepare(
                "UPDATE orders
                 SET payment_error = CASE WHEN payment_error LIKE :nota THEN LEFT(CONCAT(payment_error, ' | ', :m1), 2000) ELSE :m2 END,
                     euplatesc_ep_id = CASE WHEN payment_status = 'paid' THEN euplatesc_ep_id ELSE :ep_id END
                 WHERE id = :id"
            )->execute([
                'nota' => \App\Support\PaymentLink::NOTA_DUBLA . '%',
                'm1' => $mesaj,
                'm2' => $mesaj,
                'ep_id' => $epId !== '' ? $epId : null,
                'id' => $orderId,
            ]);
            return true;
        }

        \App\Support\ErpSync::ensureSchema($db);
        // Doar trecerea „neplătită” → „plătită” face ceva (atomic: două confirmări deodată nu trimit de două ori
        // emailul sau comanda în ERP).
        $stmt = $db->prepare(
            "UPDATE orders
             SET payment_status = 'paid',
                 status = CASE WHEN status IN ('pending_payment', 'failed') THEN 'pending' ELSE status END,
                 paid_at = COALESCE(paid_at, NOW()),
                 payment_error = NULL,
                 paid_amount = COALESCE(paid_amount, :incasat),
                 euplatesc_ep_id = :ep_id,
                 euplatesc_approval = :approval
             WHERE id = :id AND payment_status <> 'paid'"
        );
        $stmt->execute([
            // Suma reală de la procesator; rămâne neschimbată dacă totalul
            // comenzii se modifică ulterior.
            'incasat' => number_format($incasat, 2, '.', ''),
            'ep_id' => $epId !== '' ? $epId : null,
            'approval' => $approval !== '' ? $approval : null,
            'id' => $orderId,
        ]);

        if ($stmt->rowCount() > 0) {
            // Plata comenzii s-a confirmat: linkurile neplătite mai mari decât restul (plata întreagă) nu se mai plătesc.
            \App\Support\PaymentLink::anuleazaDepasite($db, $orderId);
            // Comanda e plătită acum: pluginurile își fac partea (de pildă accesul la fișiere), înaintea emailului de confirmare.
            \App\Support\ComandaPlatita::anunta($db, $orderId, 'euplatesc');
            EmailAutomation::sendOrderTemplateById($db, $settings, $orderId, 'new_order');
            // Comanda pleacă spre ERP abia acum, după confirmarea încasării.
            \App\Support\ErpSync::push($db, $orderId);
        } else {
            // Comanda era deja plătită: printr-un link de plată întreagă, sau prin altă plată EuPlătesc (alt ep_id decât
            // cel socotit). Aceeași confirmare primită a doua oară (același ep_id) nu schimbă nimic.
            $stmt = $db->prepare('SELECT euplatesc_ep_id, euplatesc_approval FROM orders WHERE id = :id');
            $stmt->execute(['id' => $orderId]);
            $socotita = $stmt->fetch() ?: [];
            \App\Support\PaymentLink::semnaleazaPlataComandaDubla($db, $orderId, \App\Support\PaymentLink::PROCESATOR_EUPLATESC, $epId, $incasat,
                trim((string) ($socotita['euplatesc_approval'] ?? '')) !== '' ? trim((string) ($socotita['euplatesc_ep_id'] ?? '')) : '');
        }
        return true;
    }

    /**
     * Silent URL-ul EuPlătesc: confirmarea server-to-server. E singura sursă
     * de adevăr pentru plată — pagina de retur poate lipsi dacă clientul
     * închide browserul.
     */
    public function euPlatescIpn(): void
    {
        header('Content-Type: text/plain; charset=utf-8');

        $db = $this->db();
        if (!$db instanceof PDO) {
            http_response_code(500);
            echo 'db_unavailable';
            return;
        }

        $raspuns = $_POST !== [] ? $_POST : [];
        if ($raspuns === []) {
            http_response_code(400);
            echo 'empty_payload';
            return;
        }

        if (!$this->applyEuPlatescResult($db, $raspuns)) {
            http_response_code(400);
            echo 'invalid_signature_or_order';
            return;
        }

        echo 'ok';
    }

    private function createStripeCheckoutSession(
        PDO $db,
        int $orderId,
        string $orderNumber,
        array $summary,
        array $billing
    ): array {
        $settings = Settings::all($db);
        $secretKey = trim((string) ($settings['stripe_secret_key'] ?? ''));
        if ($secretKey === '') {
            throw new RuntimeException('Cheia Stripe secret nu este configurată în admin.');
        }

        $currency = strtolower(trim((string) ($settings['stripe_currency'] ?? 'ron')));
        if (!preg_match('/^[a-z]{3}$/', $currency)) {
            $currency = 'ron';
        }

        $totalAmount = $this->toMinorAmount((float) ($summary['total'] ?? 0));
        if ($totalAmount <= 0) {
            throw new RuntimeException('Valoarea totală a comenzii este invalidă.');
        }

        $successUrl = $this->appUrl() . '/checkout/succes/' . rawurlencode($orderNumber) . '?stripe=1&session_id={CHECKOUT_SESSION_ID}';
        $cancelUrl = $this->appUrl() . '/checkout?stripe_cancelled=1';

        $session = StripeGateway::createCheckoutSession($secretKey, [
            'payment_method_types[0]' => 'card',
            'mode' => 'payment',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'client_reference_id' => $orderNumber,
            'metadata[order_id]' => (string) $orderId,
            'metadata[order_number]' => $orderNumber,
            'metadata[billing_email]' => (string) ($billing['billing_email'] ?? ''),
            'payment_intent_data[metadata][order_id]' => (string) $orderId,
            'payment_intent_data[metadata][order_number]' => $orderNumber,
            'line_items[0][price_data][currency]' => $currency,
            'line_items[0][price_data][product_data][name]' => 'Comandă ' . $orderNumber,
            'line_items[0][price_data][unit_amount]' => (string) $totalAmount,
            'line_items[0][quantity]' => '1',
            'locale' => 'auto',
            // Sesiunea expiră odată cu plățile neterminate (bt_ipay_expire_minutes, 30–1440 de minute; Stripe cere 30 de
            // minute–24 de ore): după asta comanda se poate plăti doar printr-un link de plată trimis din admin.
            'expires_at' => (string) (time() + min(86340, max(31 * 60, BtIpayPayments::setari($settings)['minute_expirare'] * 60 + 60))),
        ]);

        $sessionId = (string) ($session['id'] ?? '');
        $checkoutUrl = (string) ($session['url'] ?? '');
        if ($sessionId === '' || $checkoutUrl === '') {
            throw new RuntimeException('Stripe nu a returnat un URL de plată valid.');
        }

        $stmt = $db->prepare(
            'UPDATE orders
             SET stripe_session_id = :session_id,
                 stripe_payment_intent_id = :payment_intent_id,
                 payment_error = NULL
             WHERE id = :id AND deleted_at IS NULL'
        );
        $stmt->execute([
            'session_id' => $sessionId,
            'payment_intent_id' => $this->idPlataStripe($session['payment_intent'] ?? ''),
            'id' => $orderId,
        ]);

        return $session;
    }

    /**
     * Notează că a venit un răspuns EuPlătesc a cărui semnătură nu se verifică.
     * Nu atinge starea plății: mesajul e neautentificat, deci nu are voie să
     * decidă nimic. Scrie doar pe comenzile care încă așteaptă plata, ca o
     * cerere trimisă la întâmplare să nu poată murdări comenzi încheiate.
     */
    private function noteazaRaspunsEuPlatescNevalidat(PDO $db, string $orderNumber): void
    {
        try {
            $db->prepare(
                "UPDATE orders
                    SET payment_error = :payment_error
                  WHERE order_number = :order_number
                    AND deleted_at IS NULL
                    AND payment_status <> 'paid'
                    AND status = 'pending_payment'"
            )->execute([
                'payment_error' => 'Am primit un răspuns de la EuPlătesc a cărui semnătură nu se verifică. '
                    . 'Cel mai probabil cheia secretă din Setări plăți nu este cea din contul EuPlătesc.',
                'order_number' => $orderNumber,
            ]);
        } catch (Throwable) {
            // Diagnosticul nu are voie să întrerupă procesarea notificării.
        }
    }

    /** Inițializarea plății a eșuat (orice procesator): comanda rămâne eșuată. */
    /**
     * Scrie în contul clientului numele completat la checkout, dacă în cont
     * stătea încă marcajul generic „Client Nou".
     *
     * Numele de pe comandă e cel adevărat — l-a scris clientul acum, pe un
     * câmp obligatoriu. Contul rămâne altfel veșnic „Client Nou", fiindcă
     * nimeni nu intră special în „Contul meu" ca să-l completeze.
     */
    private function completeazaNumeleContului(PDO $db, string $firstName, string $lastName): void
    {
        try {
            $user = CustomerAuth::user($db);
            if (!is_array($user)) {
                return;
            }
            if (!\App\Support\CustomerDisplay::esteNumeGenerat(
                (string) ($user['first_name'] ?? ''),
                (string) ($user['last_name'] ?? '')
            )) {
                return; // contul are deja un nume real
            }
            if (\App\Support\CustomerDisplay::esteNumeGenerat($firstName, $lastName)) {
                return; // nici comanda n-are un nume mai bun
            }
            $db->prepare(
                'UPDATE customers SET first_name = :first_name, last_name = :last_name WHERE id = :id'
            )->execute([
                'first_name' => trim($firstName),
                'last_name' => trim($lastName),
                'id' => (int) ($user['id'] ?? 0),
            ]);
        } catch (\Throwable) {
            // Completarea e un bonus; o eroare aici nu are voie să oprească comanda.
        }
    }

    private function markOrderPaymentFailed(PDO $db, int $orderId, string $message): void
    {
        $stmt = $db->prepare(
            'UPDATE orders
             SET status = :status,
                 payment_status = :payment_status,
                 payment_error = :payment_error
             WHERE id = :id AND deleted_at IS NULL'
        );
        $stmt->execute([
            'status' => 'failed',
            'payment_status' => 'failed',
            'payment_error' => substr($message, 0, 1000),
            'id' => $orderId,
        ]);
        LoyaltyService::refundRedeemedPointsForOrder($db, $orderId);
        LoyaltyService::reverseAwardedPointsForOrder($db, $orderId);
        \App\Support\ErpSync::anuleaza(
            $db,
            $orderId,
            'Plata nu a putut fi inițializată; comanda nu se trimite în ERP.'
        );
    }

    private function applyStripeSessionResult(PDO $db, array $session, bool $paid): void
    {
        // WP-20 (X5): plata unei diferențe (sesiunea unui link de plată) merge pe alt drum: adaugă suma la ce s-a
        // încasat deja, fără să atingă starea comenzii. O sesiune expirată sau refuzată lasă linkul valabil.
        if (trim((string) ($session['metadata']['payment_link_token'] ?? '')) !== '') {
            if ($paid) {
                $this->aplicaPlataLinkStripe($db, $session);
            }
            return;
        }
        $orderNumber = trim((string) ($session['metadata']['order_number'] ?? $session['client_reference_id'] ?? ''));
        $orderId = (int) ($session['metadata']['order_id'] ?? 0);
        $sessionId = trim((string) ($session['id'] ?? ''));
        // Sesiunea citită cu expand[]=payment_intent (întoarcerea clientului) are plata ca obiect: doar id-ul ei se scrie.
        $paymentIntentId = $this->idPlataStripe($session['payment_intent'] ?? '');

        if ($orderNumber === '' && $orderId <= 0) {
            return;
        }

        \App\Support\ErpSync::ensureSchema($db);
        $where = $orderNumber !== '' ? 'order_number = :order_number AND deleted_at IS NULL' : 'id = :id AND deleted_at IS NULL';
        // Plătită: doar trecerea „neplătită” → „plătită” scrie (atomic, cu rowCount); o comandă deja plătită își păstrează
        // sesiunea socotită. Neplătită: pe o comandă plătită nu se schimbă nimic (nici sesiunea, nici nota).
        $sql = $paid
            ? "UPDATE orders
               SET payment_status = 'paid',
                   status = CASE WHEN status IN ('pending_payment', 'failed') THEN 'pending' ELSE status END,
                   stripe_session_id = :session_id,
                   stripe_payment_intent_id = :payment_intent_id,
                   paid_at = NOW(),
                   payment_error = NULL,
                   paid_amount = COALESCE(paid_amount, total)
               WHERE $where AND payment_status <> 'paid'"
            : "UPDATE orders
               SET payment_status = 'failed',
                   status = CASE WHEN status IN ('pending_payment') THEN 'failed' ELSE status END,
                   stripe_session_id = :session_id,
                   stripe_payment_intent_id = :payment_intent_id,
                   payment_error = 'Plata nu a fost finalizată: card refuzat sau sesiune expirată.'
               WHERE $where AND payment_status <> 'paid'";

        $socotita = $paid ? $this->sesiuneStripeSocotita($db, $where, $orderNumber, $orderId) : [];
        $stmt = $db->prepare($sql);
        $params = [
            'session_id' => $sessionId,
            'payment_intent_id' => $paymentIntentId,
        ];
        if ($orderNumber !== '') {
            $params['order_number'] = $orderNumber;
        } else {
            $params['id'] = $orderId;
        }
        $stmt->execute($params);
        $trecuta = $stmt->rowCount() > 0;

        $targetOrderId = $this->resolveOrderIdForStripeSession($db, $orderNumber, $orderId);
        if ($paid) {
            $settings = Settings::all($db);
            if ($targetOrderId > 0) {
                if (!$trecuta) {
                    // Deja plătită: printr-un link de plată întreagă sau printr-o altă sesiune decât cea socotită.
                    // O altă sesiune decât cea socotită doar dacă id-ul socotit e unul de sesiune (cs_…) și plata sesiunii nu e cea
                    // socotită; altfel (aceeași plată primită pe alt drum, un id stricat) nu e o dublură.
                    $sesiuneSocotita = (string) ($socotita['stripe_session_id'] ?? '');
                    $plataSocotita = (string) ($socotita['stripe_payment_intent_id'] ?? '');
                    $altaSesiune = $this->idStripeValid($sesiuneSocotita, 'cs_')
                        && !($paymentIntentId !== '' && hash_equals($plataSocotita, $paymentIntentId)) ? $sesiuneSocotita : '';
                    \App\Support\PaymentLink::semnaleazaPlataComandaDubla($db, $targetOrderId, \App\Support\PaymentLink::PROCESATOR_STRIPE,
                        $sessionId, ((int) ($session['amount_total'] ?? 0)) / 100, $altaSesiune);
                    return;
                }
                \App\Support\PaymentLink::anuleazaDepasite($db, $targetOrderId);
                \App\Support\ComandaPlatita::anunta($db, $targetOrderId, 'stripe');
                EmailAutomation::sendOrderTemplateById($db, $settings, $targetOrderId, 'new_order');
                \App\Support\ErpSync::push($db, $targetOrderId);
            }
        } else {
            if ($targetOrderId > 0 && $trecuta) {
                LoyaltyService::refundRedeemedPointsForOrder($db, $targetOrderId);
                LoyaltyService::reverseAwardedPointsForOrder($db, $targetOrderId);
            }
        }
    }

    private function applyStripePaymentIntentResult(PDO $db, array $paymentIntent, bool $paid): void
    {
        // WP-20 (X5): plata unui link de diferență se confirmă pe sesiune (checkout.session.completed), nu aici.
        if (trim((string) ($paymentIntent['metadata']['payment_link_token'] ?? '')) !== '') {
            return;
        }
        $orderNumber = trim((string) ($paymentIntent['metadata']['order_number'] ?? ''));
        $orderId = (int) ($paymentIntent['metadata']['order_id'] ?? 0);
        $paymentIntentId = trim((string) ($paymentIntent['id'] ?? ''));
        if ($orderNumber === '' && $orderId <= 0) {
            return;
        }

        $where = $orderNumber !== '' ? 'order_number = :order_number AND deleted_at IS NULL' : 'id = :id AND deleted_at IS NULL';
        $sql = $paid
            ? "UPDATE orders
               SET payment_status = 'paid',
                   status = CASE WHEN status IN ('pending_payment', 'failed') THEN 'pending' ELSE status END,
                   stripe_payment_intent_id = :payment_intent_id,
                   paid_at = NOW(),
                   payment_error = NULL
               WHERE $where AND payment_status <> 'paid'"
            : "UPDATE orders
               SET payment_status = 'failed',
                   status = CASE WHEN status IN ('pending_payment') THEN 'failed' ELSE status END,
                   stripe_payment_intent_id = :payment_intent_id,
                   payment_error = 'Plata nu a fost finalizată: card refuzat sau sesiune expirată.'
               WHERE $where AND payment_status <> 'paid'";

        $socotita = $paid ? $this->sesiuneStripeSocotita($db, $where, $orderNumber, $orderId) : [];
        $stmt = $db->prepare($sql);
        $params = ['payment_intent_id' => $paymentIntentId];
        if ($orderNumber !== '') {
            $params['order_number'] = $orderNumber;
        } else {
            $params['id'] = $orderId;
        }
        $stmt->execute($params);
        $trecuta = $stmt->rowCount() > 0;

        $targetOrderId = $this->resolveOrderIdForStripeSession($db, $orderNumber, $orderId);
        if ($targetOrderId <= 0) {
            return;
        }

        if ($paid) {
            if (!$trecuta) {
                // Altă plată decât cea socotită doar dacă id-ul socotit e unul de plată (pi_…) și plata nu ține de sesiunea socotită
                // (metadatele ei); altfel (plata sesiunii socotite, un id lipsă sau stricat — „Array” de la o sesiune citită cu
                // expand) nu e o dublură.
                $plataSocotita = (string) ($socotita['stripe_payment_intent_id'] ?? '');
                $sesiuneSocotita = (string) ($socotita['stripe_session_id'] ?? '');
                $sesiunePlatii = trim((string) ($paymentIntent['metadata']['checkout_session_id'] ?? ''));
                $altaPlata = $this->idStripeValid($plataSocotita, 'pi_')
                    && !($sesiunePlatii !== '' && hash_equals($sesiuneSocotita, $sesiunePlatii)) ? $plataSocotita : '';
                \App\Support\PaymentLink::semnaleazaPlataComandaDubla($db, $targetOrderId, \App\Support\PaymentLink::PROCESATOR_STRIPE,
                    $paymentIntentId, ((int) ($paymentIntent['amount'] ?? 0)) / 100, $altaPlata);
                return;
            }
            $settings = Settings::all($db);
            \App\Support\PaymentLink::anuleazaDepasite($db, $targetOrderId);
            \App\Support\ComandaPlatita::anunta($db, $targetOrderId, 'stripe');
            EmailAutomation::sendOrderTemplateById($db, $settings, $targetOrderId, 'new_order');
            \App\Support\ErpSync::push($db, $targetOrderId);
            return;
        }

        if ($trecuta) {
            LoyaltyService::refundRedeemedPointsForOrder($db, $targetOrderId);
            LoyaltyService::reverseAwardedPointsForOrder($db, $targetOrderId);
        }
    }

    /** Id-ul unei plăți Stripe (PaymentIntent) dintr-un câmp care e fie id-ul, fie obiectul ei (o sesiune citită cu expand). */
    private function idPlataStripe(mixed $plata): string
    {
        return trim((string) (is_array($plata) ? ($plata['id'] ?? '') : (is_scalar($plata) ? $plata : '')));
    }

    /** Un id Stripe cu prefixul dat (cs_…, pi_…), din litere, cifre și „_”? */
    private function idStripeValid(string $id, string $prefix): bool
    {
        return preg_match('/^' . preg_quote($prefix, '/') . '[A-Za-z0-9_]+$/', $id) === 1;
    }

    /** Sesiunea și plata Stripe socotite acum pe comandă (pentru nota „Plătită de două ori”). @return array<string, mixed> */
    private function sesiuneStripeSocotita(PDO $db, string $where, string $orderNumber, int $orderId): array
    {
        try {
            $stmt = $db->prepare("SELECT stripe_session_id, stripe_payment_intent_id FROM orders WHERE $where AND payment_status = 'paid' LIMIT 1");
            $stmt->execute($orderNumber !== '' ? ['order_number' => $orderNumber] : ['id' => $orderId]);
            $rand = $stmt->fetch();
            return is_array($rand) ? $rand : [];
        } catch (Throwable) {
            return [];
        }
    }

    private function resolveOrderIdForStripeSession(PDO $db, string $orderNumber, int $orderId): int
    {
        if ($orderId > 0) {
            return $orderId;
        }
        if ($orderNumber === '') {
            return 0;
        }

        $lookup = $db->prepare('SELECT id FROM orders WHERE order_number = :order_number AND deleted_at IS NULL LIMIT 1');
        $lookup->execute(['order_number' => $orderNumber]);
        return (int) ($lookup->fetchColumn() ?: 0);
    }

    private function syncStripeSessionFromReturn(PDO $db, string $orderNumber, string $sessionId): void
    {
        $sessionId = trim($sessionId);
        if ($sessionId === '') {
            return;
        }

        $this->ensureStripeSchema($db);
        $settings = Settings::all($db);
        $secretKey = trim((string) ($settings['stripe_secret_key'] ?? ''));
        if ($secretKey === '') {
            return;
        }

        $session = StripeGateway::retrieveCheckoutSession($secretKey, $sessionId, ['expand[]' => 'payment_intent']);
        $sessionOrderNumber = trim((string) ($session['metadata']['order_number'] ?? $session['client_reference_id'] ?? ''));
        if ($orderNumber !== '' && $sessionOrderNumber !== '' && !hash_equals($orderNumber, $sessionOrderNumber)) {
            return;
        }

        $paymentStatus = strtolower(trim((string) ($session['payment_status'] ?? '')));
        $intentStatus = '';
        if (is_array($session['payment_intent'] ?? null)) {
            $intentStatus = strtolower(trim((string) (($session['payment_intent']['status'] ?? ''))));
        }
        $isPaid = in_array($paymentStatus, ['paid', 'no_payment_required'], true) || $intentStatus === 'succeeded';
        $this->applyStripeSessionResult($db, $session, $isPaid);
    }

    /**
     * robots.txt: blochează zonele private și tranzacționale ale pluginurilor
     * de pe site (n-au ce căuta în index și consumă degeaba bugetul de crawl) și
     * indică sitemap-ul. Regulile stau în \App\Support\Robots.
     */
    public function robots(): void
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: public, max-age=3600');

        // Același robots.txt și în modul mentenanță: paginile răspund atunci 503
        // cu Retry-After (Google înțelege că e temporar), pe când un
        // „Disallow: /” rămânea ținut minte de Google până la o zi după ce
        // mentenanța se terminase.
        echo \App\Support\Robots::text(rtrim($this->appUrl(), '/'));
    }

    /**
     * /sitemap.xml, construit din baza de date la fiecare cerere, doar cu
     * paginile pluginurilor de pe site (\App\Support\Sitemap). Un fișier
     * sitemap.xml vechi din public/ nu-l mai poate acoperi (public/.htaccess
     * trimite /sitemap.xml mereu aici).
     */
    public function sitemap(): void
    {
        $db = $this->db();
        if (!$db instanceof PDO) {
            http_response_code(503);
            header('Retry-After: 600');
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Sitemap indisponibil momentan.';
            return;
        }
        // WP-39 (B3): /sitemap.xml e indexul sitemap-urilor pe tipuri (pagini, produse, categorii, mărci, etichete, articole,
        // categoriile și etichetele blogului), fiecare la /sitemap-{tip}.xml.
        $baza = rtrim($this->appUrl(), '/');
        $xml = \App\Support\Sitemap::index(\App\Support\Sitemap::grupuri($db, $baza), $baza);
        header('Content-Type: application/xml; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        header('X-Robots-Tag: noindex');
        echo $xml;
    }

    /** /sitemap-{tip}.xml (WP-39, B3): adresele unui tip, cu data ultimei modificări și pozele; un tip gol sau necunoscut = 404. */
    public function sitemapTip(array $params): void
    {
        // /sitemap-{tip}.xml sau, peste Sitemap::MAX_PE_FISIER adrese, /sitemap-{tip}-{n}.xml.
        $nume = (string) ($params['tip'] ?? '');
        $tip = preg_match('/^(.+?)(?:-([2-9]|[1-9]\d+))?$/', $nume, $mTip) === 1 ? $mTip[1] : '';
        $db = in_array($tip, \App\Support\Sitemap::TIPURI, true) ? $this->db() : null;
        if (in_array($tip, \App\Support\Sitemap::TIPURI, true) && !$db instanceof PDO) {
            http_response_code(503);
            header('Retry-After: 600');
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Sitemap indisponibil momentan.';
            return;
        }
        $urls = $db instanceof PDO ? (\App\Support\Sitemap::fisiere(\App\Support\Sitemap::grupuri($db, rtrim($this->appUrl(), '/')))[$nume] ?? []) : [];
        if ($urls === []) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Robots-Tag: noindex');
            echo 'Sitemap inexistent.';
            return;
        }
        header('Content-Type: application/xml; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        header('X-Robots-Tag: noindex');
        echo \App\Support\Sitemap::xml($urls, true);
    }

    /**
     * /feed/google-merchant.xml: produsele active pentru Google Merchant Center
     * (vezi FluxGoogleMerchant). Doar citire, fără sesiune, ținut 15 minute în
     * cache. Nu e legat din site și nu intră în sitemap.
     */
    public function fluxGoogleMerchant(): void
    {
        // WP-40 (B8): fluxul se oprește din Setări magazin → SEO Google (setarea merchant_feed): atunci 404, ca un site fără el.
        $dbFlux = $this->db();
        if ((string) ($this->cachedSettings($dbFlux instanceof PDO ? $dbFlux : null)['merchant_feed'] ?? '1') !== '1') {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Robots-Tag: noindex');
            echo 'Fluxul de produse nu e pornit pe acest site.';
            return;
        }
        // Cât magazinul se oprește nu se mai poate cumpăra nimic: canalul rămâne, fără produse,
        // imediat (nu după cele 15 minute ale cache-ului, care ține doar fluxul cu produse).
        $cuProduse = \App\Support\Plugins::permiteInceput('magazin');
        $xml = $cuProduse ? \App\Support\FluxGoogleMerchant::dinCache() : null;
        if ($xml === null) {
            $db = $this->db();
            if (!$db instanceof PDO) {
                http_response_code(503);
                header('Retry-After: 600');
                header('Content-Type: text/plain; charset=utf-8');
                header('Cache-Control: no-store');
                echo 'Fluxul de produse e indisponibil momentan.';
                return;
            }
            $settings = $this->cachedSettings($db);
            $xml = \App\Support\FluxGoogleMerchant::xml(
                $cuProduse ? $this->produsePentruFlux($db, $settings) : [],
                rtrim($this->appUrl(), '/'),
                \App\Support\SeoMeta::numeMagazin($settings)
            );
            if ($cuProduse) {
                \App\Support\FluxGoogleMerchant::salveaza($xml);
            }
        }
        header('Content-Type: application/xml; charset=utf-8');
        header('Cache-Control: public, max-age=' . \App\Support\FluxGoogleMerchant::DURATA_CACHE);
        header('X-Robots-Tag: noindex');
        echo $xml;
    }

    /**
     * Produsele active pentru flux, cu aceleași reguli ca pagina produsului și
     * datele ei structurate: prețul cu reducerea activă, disponibilitatea după
     * ERP (o singură cerere pentru toate, ca în /magazin), precomanda, pozele
     * reale (fără poza goală), livrarea din PoliticaLivrare.
     *
     * @return list<array<string, mixed>>
     */
    private function produsePentruFlux(PDO $db, array $settings): array
    {
        try {
            $rows = $db->query('SELECT * FROM products WHERE is_active = 1 AND deleted_at IS NULL ORDER BY id ASC')->fetchAll() ?: [];
        } catch (Throwable) {
            return [];
        }
        \App\Support\ErpStock::applyToProducts($db, $rows);

        $baza = rtrim($this->appUrl(), '/');
        $absolut = static function (string $adresa) use ($baza): string {
            $adresa = trim($adresa);
            if ($adresa === '') {
                return '';
            }
            if (str_starts_with($adresa, '//')) {
                return 'https:' . $adresa;
            }
            if (preg_match('#^https?://#i', $adresa) === 1) {
                return $adresa;
            }
            // Calea, codată bucată cu bucată (spațiile și diacriticele din numele fișierelor).
            $cale = implode('/', array_map(
                static fn (string $bucata): string => rawurlencode(rawurldecode($bucata)),
                explode('/', '/' . ltrim($adresa, '/'))
            ));
            return $baza . $cale;
        };

        $skuVazute = [];
        foreach ($rows as $row) {
            $sku = strtoupper(trim((string) ($row['sku'] ?? '')));
            if ($sku !== '') {
                $skuVazute[$sku] = ($skuVazute[$sku] ?? 0) + 1;
            }
        }

        // Revizuirea WP-37/38: produsele scoase din Google de om (robots „noindex”, panoul SEO) nu intră nici în flux.
        $scoase = \App\Support\Seo::refuriNoindex($db)['product'] ?? [];
        $produse = [];
        foreach ($rows as $row) {
            if (!is_array($row) || isset($scoase[(string) ($row['id'] ?? '')])) {
                continue;
            }
            $product = $this->normalizeProduct($row);
            $slug = trim((string) ($product['slug'] ?? ''));
            if ($slug === '') {
                continue;
            }
            $imagini = [];
            foreach ($this->extractProductImageUrls($product, true) as $imagine) {
                if (!str_contains((string) $imagine, 'product-placeholder')) {
                    $imagini[] = $absolut((string) $imagine);
                }
            }
            $imagini = array_values(array_unique(array_filter($imagini)));

            if (\App\Support\Precomanda::estePrecomanda($product)) {
                $disponibil = 'PreOrder';
            } elseif ((int) ($product['out_of_stock'] ?? 0) === 1) {
                $disponibil = 'OutOfStock';
            } else {
                $disponibil = 'InStock';
            }

            // Reducerea: prețul redus și perioada lui (doar perioada activă acum,
            // ca priceValidUntil din datele structurate).
            $redusa = (bool) ($product['has_sale_price'] ?? false);
            $deLa = '';
            $panaLa = '';
            if ($redusa) {
                $acum = date('Y-m-d H:i:s');
                foreach ((array) ($product['sale_price_periods'] ?? []) as $perioada) {
                    if (!is_array($perioada)) {
                        continue;
                    }
                    $start = (string) ($perioada['start_date'] ?? '');
                    $final = (string) ($perioada['end_date'] ?? '');
                    if ($start !== '' && $final !== '' && $start <= $acum && $acum <= $final
                        && abs((float) ($perioada['sale_price'] ?? 0) - (float) ($product['price'] ?? 0)) < 0.005) {
                        $deLa = $start;
                        $panaLa = $final;
                        break;
                    }
                }
            }

            $sku = trim((string) ($product['sku'] ?? ''));
            $id = ($sku !== '' && ($skuVazute[strtoupper($sku)] ?? 0) === 1 && mb_strlen($sku) <= 50)
                ? $sku
                : \App\Support\FluxGoogleMerchant::prefixId() . (int) ($product['id'] ?? 0);
            $descriere = trim(strip_tags((string) ($product['short_description'] ?? ''))) !== ''
                ? (string) $product['short_description']
                : (string) ($product['description'] ?? '');
            $descriere = (string) preg_replace('/\{\{.*?\}\}/s', ' ', $descriere);
            $pretAfisat = (float) ($product['price'] ?? 0);

            $produse[] = [
                'id' => $id,
                'titlu' => (string) ($product['name'] ?? ''),
                'descriere' => $descriere,
                'link' => $baza . '/produs/' . rawurlencode($slug),
                'imagine' => $imagini[0] ?? '',
                'imagini_extra' => array_slice($imagini, 1),
                'disponibilitate' => $disponibil,
                'pret' => $redusa ? (float) ($product['base_price'] ?? $pretAfisat) : $pretAfisat,
                'pret_redus' => $redusa ? $pretAfisat : null,
                'reducere_de_la' => $deLa,
                'reducere_pana_la' => $panaLa,
                'marca' => (string) ($product['brand'] ?? ''),
                'categorie' => trim((string) (($product['category_name'] ?? $product['category']) ?? '')),
                // Codul EAN (catalog/0048, WP-39).
                'gtin' => (string) ($product['gtin'] ?? $product['ean'] ?? ''),
                'livrare' => \App\Support\PoliticaLivrare::optiuni($settings, $pretAfisat, (int) ($product['free_shipping'] ?? 0) === 1),
            ];
        }
        return $produse;
    }

    /**
     * JSON-LD pentru pagina unui produs: Product și firimiturile.
     *
     * Offer (prețul afișat, cu reducerea activă; stocul după ERP; precomanda ca
     * PreOrder) doar cu magazinul pornit: fără magazin pe site nu se văd prețuri,
     * iar când magazinul se oprește produsul nu se mai poate cumpăra. Stele doar
     * din recenzii reale aprobate, care se văd pe pagină (pluginul de recenzii).
     * Un Product fără ofertă și fără recenzii nu se scrie (Google cere una
     * dintre ele). Produsele inactive nu primesc Product, doar firimituri.
     * Oferta are și livrarea (prețurile fixe din Setări livrare) și politica de
     * retur a site-ului (vezi PoliticaLivrare).
     *
     * @return list<array<string, mixed>>
     */
    private function jsonLdProdus(array $product, array $productReviews, ?string $templateHtml): array
    {
        $baza = rtrim($this->appUrl(), '/');
        $slug = (string) ($product['slug'] ?? '');
        $nume = trim((string) ($product['name'] ?? ''));
        if ($baza === '' || $slug === '' || $nume === '') {
            return [];
        }
        $url = $baza . '/produs/' . rawurlencode($slug);
        $absolut = static function (string $adresa) use ($baza): string {
            $adresa = trim($adresa);
            if ($adresa === '' || preg_match('#^https?://#i', $adresa) === 1) {
                return $adresa;
            }
            if (str_starts_with($adresa, '//')) {
                return 'https:' . $adresa;
            }
            return $baza . '/' . ltrim($adresa, '/');
        };

        $noduri = [];
        $activ = !array_key_exists('is_active', $product) || (int) $product['is_active'] === 1;
        if ($activ) {
            $imagini = [];
            foreach ($this->extractProductImageUrls($product, true) as $imagine) {
                if (str_contains((string) $imagine, 'product-placeholder')) {
                    continue;
                }
                $imagini[] = $absolut((string) $imagine);
            }
            $descriere = trim((string) ($product['short_description'] ?? ''));
            if (trim(strip_tags($descriere)) === '') {
                $descriere = (string) ($product['description'] ?? '');
            }

            // Oferta: doar cu magazinul pornit (prețul se vede și produsul se poate cumpăra).
            $cuOferta = \App\Support\Plugins::permiteInceput('magazin');
            // Precomanda doar cât pluginul ei e pornit (ca pe pagină: Precomanda::estePrecomanda).
            if (\App\Support\Precomanda::estePrecomanda($product)) {
                $disponibil = 'PreOrder';
            } elseif ((int) ($product['out_of_stock'] ?? 0) === 1) {
                $disponibil = 'OutOfStock';
            } else {
                $disponibil = 'InStock';
            }

            // priceValidUntil doar când reducerea are o dată de final reală
            // (o perioadă de reducere activă acum), nu pentru „preț redus” fără termen.
            $panaLa = '';
            if ($cuOferta && (bool) ($product['has_sale_price'] ?? false)) {
                $acum = date('Y-m-d H:i:s');
                foreach ((array) ($product['sale_price_periods'] ?? []) as $perioada) {
                    if (!is_array($perioada)) {
                        continue;
                    }
                    $start = (string) ($perioada['start_date'] ?? '');
                    $final = (string) ($perioada['end_date'] ?? '');
                    if ($start !== '' && $final !== '' && $start <= $acum && $acum <= $final
                        && abs((float) ($perioada['sale_price'] ?? 0) - (float) ($product['price'] ?? 0)) < 0.005) {
                        $panaLa = substr($final, 0, 10);
                        break;
                    }
                }
            }

            // Recenziile apar în pagină în tab-uri (șablon) sau sub produs (fără șablon),
            // doar cu pluginul lor pe site.
            $recenziiVizibile = \App\Support\Plugins::vizibil('recenzii') && ($templateHtml === null
                || preg_match('/\{\{\s*product[_:](tabs_section|reviews|reviews_section|reviews_block|reviews_list)\s*\}\}/', $templateHtml) === 1);
            $recenzii = ['count' => 0, 'average' => 0.0, 'items' => []];
            if ($recenziiVizibile && (int) ($productReviews['count'] ?? 0) > 0) {
                $recenzii = [
                    'count' => (int) $productReviews['count'],
                    'average' => (float) ($productReviews['average'] ?? 0),
                    'items' => (array) ($productReviews['items'] ?? []),
                ];
            }

            // Livrarea și returul (A5 din planul SEO): costul transportului pentru
            // produsul comandat singur, la prețul afișat (cu reducerea), după regula
            // din coș, cu termenul de livrare, și politica de retur din termeni.
            // Vezi PoliticaLivrare.
            $livrare = \App\Support\PoliticaLivrare::optiuni(
                $this->cachedSettings($this->db()),
                (float) ($product['price'] ?? 0),
                (int) ($product['free_shipping'] ?? 0) === 1
            );

            $nodProdus = \App\Support\JsonLd::produs([
                'url' => $url,
                'name' => $nume,
                'images' => $imagini,
                'description' => $descriere,
                'sku' => (string) ($product['sku'] ?? ''),
                'gtin' => (string) ($product['ean'] ?? ''),
                'brand' => (string) ($product['brand'] ?? ''),
                'oferta' => $cuOferta,
                'price' => (float) ($product['price'] ?? 0),
                'availability' => $disponibil,
                'priceValidUntil' => $panaLa,
                'reviews' => $recenzii,
                'shipping' => $livrare,
                'returnPolicy' => \App\Support\PoliticaLivrare::activ($this->cachedSettings($this->db()))
                    ? \App\Support\JsonLd::politicaRetur($baza, $this->cachedSettings($this->db())) : [],
            ]);
            if ($nodProdus !== []) {
                $noduri[] = $nodProdus;
            }
        }

        $firimituri = [['name' => 'Acasă', 'url' => $baza . '/']];
        $categorie = trim((string) (($product['category_name'] ?? $product['category']) ?? ''));
        $slugCategorie = $this->slugCategoriePentruNume($categorie);
        if ($slugCategorie !== '') {
            $firimituri[] = ['name' => $categorie, 'url' => $baza . '/categorie/' . rawurlencode($slugCategorie)];
        }
        $firimituri[] = ['name' => $nume];
        $nodFirimituri = \App\Support\JsonLd::firimituri($firimituri);
        if ($nodFirimituri !== []) {
            $noduri[] = $nodFirimituri;
        }

        return $noduri;
    }

    /**
     * Organization + WebSite, pe prima pagină (nucleu, pe orice site). Numele e
     * cel din titlurile paginilor (SeoMeta::numeMagazin: numele magazinului din
     * setări, altfel cel din seo.json-ul site-ului, altfel APP_NAME). Emailul și telefonul din setări (sau din linkurile
     * mailto:/tel: din antet și subsol). Logo doar dacă are cel puțin 112×112 px
     * (cerința Google) și e aproape pătrat (cel mult 1,5:1; Google îl arată
     * într-un pătrat): întâi pozele din seo.json → organizatie.logo, apoi iconița
     * site-ului. sameAs doar cu profiluri sociale reale din antet și subsol.
     * Cu magazinul pe site, și politica de retur a magazinului (aceeași ca pe
     * produse, vezi PoliticaLivrare).
     *
     * @return list<array<string, mixed>>
     */
    private function jsonLdAcasa(array $settings): array
    {
        try {
            $baza = rtrim($this->appUrl(), '/');
            if ($baza === '') {
                return [];
            }
            // Același nume ca în titluri și în og:site_name (Admin → Setări magazin → SEO Google).
            $nume = \App\Support\SeoMeta::numeMagazin($settings);
            $htmlDesign = (string) ($settings['design_header_html'] ?? '') . "\n"
                . (string) ($settings['design_menu_html'] ?? '') . "\n"
                . (string) ($settings['design_footer_html'] ?? '');

            $email = trim((string) ($settings['contact_email'] ?? ''));
            if ($email === '' && preg_match('#href\s*=\s*["\']mailto:([^"\'?\s]+)#i', $htmlDesign, $m) === 1) {
                $email = trim(rawurldecode($m[1]));
            }
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $email = '';
            }
            $telefon = trim((string) ($settings['contact_phone'] ?? ''));
            if ($telefon === '' && preg_match('#href\s*=\s*["\']tel:([^"\'\s]+)#i', $htmlDesign, $m) === 1) {
                $telefon = trim(rawurldecode($m[1]));
            }
            if (preg_match('/\d{6,}/', (string) preg_replace('/\D+/', '', $telefon)) !== 1) {
                $telefon = '';
            }

            $logo = '';
            $candidati = array_map('strval', (array) \App\Support\DateSite::seo('organizatie.logo', []));
            $candidati[] = trim((string) ($settings['store_favicon_url'] ?? ''));
            foreach ($candidati as $candidat) {
                $candidat = trim($candidat);
                if ($candidat === '') {
                    continue;
                }
                $dim = \App\Support\ImageDimensions::pentru($candidat);
                // Cel puțin 112×112 și aproape pătrat (Google îl arată într-un
                // pătrat; un banner lat, de exemplu 977×240, ar ieși mărunt).
                if ($dim !== null && $dim[0] >= 112 && $dim[1] >= 112
                    && max($dim[0], $dim[1]) <= 1.5 * min($dim[0], $dim[1])) {
                    $logo = preg_match('#^https?://#i', $candidat) === 1 ? $candidat : $baza . '/' . ltrim($candidat, '/');
                    break;
                }
            }

            return array_values(array_filter([
                \App\Support\JsonLd::organizatie([
                    'name' => $nume,
                    'url' => $baza,
                    // WP-39 (VT-S1): tipul firmei din seo.json → organizatie.tip (vertij: NGO); implicit Organization.
                    'tip' => (string) \App\Support\DateSite::seo('organizatie.tip', ''),
                    'logo' => $logo,
                    'email' => $email,
                    'telephone' => $telefon,
                    'sameAs' => \App\Support\JsonLd::profiluriSociale($htmlDesign),
                    // Politica de retur e a magazinului: fără el (sau cu el oprindu-se), nu se scrie.
                    'returnPolicy' => \App\Support\Plugins::permiteInceput('magazin') && \App\Support\PoliticaLivrare::activ($settings)
                        ? \App\Support\JsonLd::politicaRetur($baza, $settings) : [],
                ]),
                \App\Support\JsonLd::site($nume, $baza),
            ]));
        } catch (Throwable) {
            return [];
        }
    }

    private function appUrl(): string
    {
        $config = require __DIR__ . '/../../../config/app.php';
        $appUrl = rtrim((string) ($config['url'] ?? ''), '/');
        if ($appUrl !== '') {
            return $appUrl;
        }

        $https = (string) ($_SERVER['HTTPS'] ?? '');
        $scheme = ($https !== '' && $https !== 'off') ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        return $scheme . '://' . $host;
    }

    private function googleOAuthSettings(array $settings): array
    {
        $clientId = trim((string) ($settings['customer_google_client_id'] ?? ''));
        $clientSecret = trim((string) ($settings['customer_google_client_secret'] ?? ''));
        // Pe site-ul de verificare login-ul cu Google e oprit, orice ar scrie în setări (docs/VERIFICARE.md).
        $enabled = (string) ($settings['customer_google_auth_enabled'] ?? '0') === '1'
            && $clientId !== ''
            && $clientSecret !== ''
            && \App\Support\Verificare::loginGooglePermis();

        return [
            'enabled' => $enabled,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => $this->appUrl() . '/auth/google/callback',
        ];
    }

    private function googleAuthViewConfig(array $settings, string $next): array
    {
        $oauth = $this->googleOAuthSettings($settings);
        $authUrl = '/auth/google';
        if ($next !== '') {
            $authUrl .= '?' . http_build_query(['next' => $next]);
        }

        return [
            'google_enabled' => $oauth['enabled'],
            'google_auth_url' => $authUrl,
        ];
    }

    private function googleTokenExchange(array $oauth, string $code): array
    {
        if ($code === '') {
            throw new RuntimeException('Codul Google lipsește.');
        }

        $payload = http_build_query([
            'client_id' => (string) ($oauth['client_id'] ?? ''),
            'client_secret' => (string) ($oauth['client_secret'] ?? ''),
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => (string) ($oauth['redirect_uri'] ?? ''),
        ]);

        return $this->requestJson(
            'POST',
            'https://oauth2.googleapis.com/token',
            ['Content-Type: application/x-www-form-urlencoded'],
            $payload
        );
    }

    private function googleFetchUserInfo(string $accessToken): array
    {
        if ($accessToken === '') {
            throw new RuntimeException('Google nu a returnat token de acces.');
        }

        return $this->requestJson(
            'GET',
            'https://www.googleapis.com/oauth2/v3/userinfo',
            ['Authorization: Bearer ' . $accessToken]
        );
    }

    private function requestJson(string $method, string $url, array $headers = [], string $payload = ''): array
    {
        $status = 0;
        if (function_exists('curl_init')) {
            $ch = curl_init();
            if ($ch === false) {
                throw new RuntimeException('Nu s-a putut inițializa conexiunea externă.');
            }

            $rawHeaders = $headers;
            if ($payload !== '') {
                $rawHeaders[] = 'Content-Length: ' . strlen($payload);
            }

            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $rawHeaders);
            if ($method === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            } elseif ($method !== 'GET') {
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
                if ($payload !== '') {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                }
            }

            $rawBody = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            if ($rawBody === false) {
                throw new RuntimeException('Serviciul extern nu răspunde: ' . $error);
            }
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => $method,
                    'header' => implode("\r\n", $headers),
                    'content' => $payload,
                    'timeout' => 30,
                    'ignore_errors' => true,
                ],
            ]);
            $rawBody = @file_get_contents($url, false, $context);
            if ($rawBody === false) {
                throw new RuntimeException('Serviciul extern nu răspunde.');
            }

            $responseHeaders = $http_response_header ?? [];
            foreach ($responseHeaders as $headerLine) {
                if (preg_match('#HTTP/\S+\s+(\d{3})#', (string) $headerLine, $matches)) {
                    $status = (int) $matches[1];
                    break;
                }
            }
        }

        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Răspuns invalid de la serviciul extern.');
        }
        if ($status < 200 || $status >= 300) {
            $errorValue = $decoded['error'] ?? null;
            $message = (string) ($decoded['error_description'] ?? '');
            if ($message === '' && is_array($errorValue)) {
                $message = (string) ($errorValue['message'] ?? '');
            }
            if ($message === '' && is_string($errorValue)) {
                $message = $errorValue;
            }
            if ($message === '') {
                $message = 'Autentificarea nu a putut fi finalizată.';
            }
            throw new RuntimeException($message);
        }

        return $decoded;
    }

    /**
     * Revizuirea WP-25: un cont existent, neconfirmat și nelegat încă de Google, la care intră cineva cu Google pe aceeași
     * adresă: parola lui se anulează (`$parolaAnulata`), iar sesiunile lui de până acum se încheie. Altfel cine și-ar fi
     * făcut contul cu adresa altuia ar intra în continuare, cu parola lui, în contul pe care proprietarul adresei îl
     * folosește de acum. Un rând în Jurnal activitate spune de ce.
     */
    private function resolveGoogleUser(PDO $db, array $googleUser, bool &$parolaAnulata = false): int
    {
        $googleId = trim((string) ($googleUser['sub'] ?? ''));
        $email = strtolower(trim((string) ($googleUser['email'] ?? '')));
        $emailVerified = filter_var($googleUser['email_verified'] ?? false, FILTER_VALIDATE_BOOL);
        if ($googleId === '') {
            throw new RuntimeException('Google nu a trimis identificatorul utilizatorului.');
        }
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !$emailVerified) {
            throw new RuntimeException('Contul Google trebuie să aibă email valid și verificat.');
        }

        $firstName = trim((string) ($googleUser['given_name'] ?? ''));
        $lastName = trim((string) ($googleUser['family_name'] ?? ''));
        if ($firstName === '' && $lastName === '') {
            $fullName = trim((string) ($googleUser['name'] ?? ''));
            if ($fullName !== '') {
                $parts = preg_split('/\s+/', $fullName) ?: [];
                $firstName = (string) ($parts[0] ?? '');
                $lastName = trim(implode(' ', array_slice($parts, 1)));
            }
        }
        if ($firstName === '') {
            $firstName = 'Client';
        }
        if ($lastName === '') {
            $lastName = 'Google';
        }

        $byGoogleId = $db->prepare('SELECT id FROM users WHERE google_id = :google_id LIMIT 1');
        $byGoogleId->execute(['google_id' => $googleId]);
        $userId = (int) ($byGoogleId->fetchColumn() ?: 0);
        if ($userId > 0) {
            return $userId;
        }

        $byEmail = $db->prepare('SELECT id, first_name, last_name FROM users WHERE email = :email LIMIT 1');
        $byEmail->execute(['email' => $email]);
        $existing = $byEmail->fetch() ?: null;
        if (is_array($existing)) {
            $userId = (int) ($existing['id'] ?? 0);
            if ($userId <= 0) {
                throw new RuntimeException('Contul nu poate fi asociat cu Google.');
            }

            if (!\App\Support\ConfirmareEmail::confirmat($db, $userId)) {
                $db->prepare('UPDATE users SET password_hash = :parola WHERE id = :id')
                    ->execute(['parola' => password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT), 'id' => $userId]);
                CustomerAuth::incheieAlteSesiuni($db, $userId);
                \App\Support\AdminActivityLog::log($db, 'cont_parola_anulata_google', ['user_id' => $userId,
                    'motiv' => 'logare cu Google într-un cont fără adresa confirmată']);
                $parolaAnulata = true;
            }
            $currentFirstName = trim((string) ($existing['first_name'] ?? ''));
            $currentLastName = trim((string) ($existing['last_name'] ?? ''));
            $update = $db->prepare(
                'UPDATE users
                 SET google_id = :google_id,
                     first_name = :first_name,
                     last_name = :last_name
                 WHERE id = :id'
            );
            $update->execute([
                'google_id' => $googleId,
                'first_name' => $currentFirstName !== '' ? $currentFirstName : $firstName,
                'last_name' => $currentLastName !== '' ? $currentLastName : $lastName,
                'id' => $userId,
            ]);
            return $userId;
        }

        $insert = $db->prepare(
            'INSERT INTO users (first_name, last_name, email, password_hash, google_id)
             VALUES (:first_name, :last_name, :email, :password_hash, :google_id)'
        );
        $insert->execute([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT),
            'google_id' => $googleId,
        ]);

        $newUserId = (int) $db->lastInsertId();
        if ($newUserId <= 0) {
            throw new RuntimeException('Contul Google nu a putut fi creat.');
        }
        \App\Support\Hooks::ruleaza('cont.creat', $db, $newUserId, $email);

        EmailAutomation::sendAccountWelcome(
            $db,
            Settings::all($db),
            $email,
            trim($firstName . ' ' . $lastName)
        );

        return $newUserId;
    }

    private function toMinorAmount(float $amount): int
    {
        return (int) max(0, round($amount * 100));
    }

    private function resolveFanLiveShipping(array $settings, array $summary, array $billing, ?string &$errorMessage = null): ?float
    {
        $errorMessage = null;

        // Ridicarea de la sediu nu are transport: nici preț fix, nici FAN (portul 807058e).
        if (\App\Support\RidicarePersonala::aleasa($settings)) {
            return 0.0;
        }

        // Prețul fix configurat în Setări livrare bate tariful curierului: îl
        // aplicăm aici, unde știm deja județul și localitatea comenzii, ca să
        // putem adăuga și taxa pentru localitățile cu km suplimentari.
        if (\App\Support\ShippingPricing::esteActiv($settings)) {
            if (!$this->requiresFanLiveShippingCharge($settings, $summary)) {
                return null; // comanda a atins pragul de transport gratuit
            }
            $dbFix = $this->db();
            return \App\Support\ShippingPricing::pret(
                $dbFix instanceof PDO ? $dbFix : null,
                $settings,
                trim((string) ($billing['billing_county'] ?? '')),
                trim((string) ($billing['billing_city'] ?? '')),
                \App\Support\CheckoutCalculator::livrareAleasaLaFanbox($settings)
            );
        }

        if (!\App\Support\ShippingPricing::tarifLiveFan($settings)) {
            return null;
        }

        if (!$this->requiresFanLiveShippingCharge($settings, $summary)) {
            return null;
        }

        $credentials = $this->fanCredentialsFromSettings($settings);
        if ($credentials === null) {
            $errorMessage = 'Date FAN lipsă: completează Client ID + Username API + Parolă API în Setări livrare (FAN).';
            return null;
        }

        $weightKg = $this->estimateShipmentWeightKg($summary, $settings);
        $recipientCounty = trim((string) ($billing['billing_county'] ?? ''));
        $recipientLocality = trim((string) ($billing['billing_city'] ?? ''));
        if (!$this->isFanShippingAddressComplete($billing)) {
            $errorMessage = 'Completează județul, localitatea, strada, numărul și codul poștal pentru calcul FAN.';
            return null;
        }
        $db = $this->db();
        $resolvedRecipient = $this->resolveFanAddressForApi(
            $db instanceof PDO ? $db : null,
            $recipientCounty,
            $recipientLocality
        );
        $recipientCounty = $resolvedRecipient['county'];
        $recipientLocality = $resolvedRecipient['locality'];
        // Gestiuni pe județe: expeditorul devine depozitul care deservește
        // județul clientului. Dacă ERP-ul nu răspunde sau județul nu e mapat,
        // rămâne expeditorul global.
        $senderOverride = \App\Support\ErpShipping::senderForCounty(
            $db instanceof PDO ? $db : null,
            $settings,
            $recipientCounty
        );
        if ($senderOverride !== null) {
            $settings = array_merge($settings, $senderOverride);
        }
        $senderCounty = trim((string) ($settings['fan_sender_county'] ?? ''));
        $senderLocality = trim((string) ($settings['fan_sender_locality'] ?? ''));
        $resolvedSender = $this->resolveFanAddressForApi(
            $db instanceof PDO ? $db : null,
            $senderCounty,
            $senderLocality
        );
        $senderCounty = $resolvedSender['county'];
        $senderLocality = $resolvedSender['locality'];

        $dimensions = $this->fanDimensionsFromSettings($settings);
        $shipmentType = trim((string) ($settings['fan_shipment_type'] ?? 'parcel'));
        if (!in_array($shipmentType, ['parcel', 'envelope'], true)) {
            $shipmentType = 'parcel';
        }
        $parcelCount = $shipmentType === 'parcel' ? max(1, (int) ($settings['fan_parcel_count'] ?? 1)) : 0;
        if ($shipmentType === 'parcel') {
            $parcelCount = $this->fanNumarColete($weightKg, $parcelCount, $settings);
        }
        $envelopeCount = $shipmentType === 'envelope' ? max(1, (int) ($settings['fan_envelope_count'] ?? 1)) : 0;
        $shippingPayer = trim((string) ($settings['fan_shipping_payer'] ?? 'recipient'));
        if (!in_array($shippingPayer, ['recipient', 'sender', 'third_party'], true)) {
            $shippingPayer = 'recipient';
        }
        $shippingOptions = $this->fanOptionCodesFromSettings($settings);
        $codPayer = trim((string) ($settings['fan_cod_payer'] ?? 'sender'));
        if (!in_array($codPayer, ['recipient', 'sender'], true)) {
            $codPayer = 'sender';
        }
        $declaredValueMode = trim((string) ($settings['fan_declared_value_mode'] ?? 'order_total'));
        $query = [
            'clientId' => $credentials['client_id'],
            'service' => trim((string) ($settings['fan_service_type'] ?? 'Standard')),
            'payment' => $shippingPayer,
            'weight' => $weightKg,
            'parcel' => $parcelCount,
            'envelope' => $envelopeCount,
            'recipientCounty' => $recipientCounty,
            'recipientLocality' => $recipientLocality,
            'senderCounty' => $senderCounty,
            'senderLocality' => $senderLocality,
        ];
        if ($declaredValueMode !== 'none') {
            $query['declaredValue'] = $declaredValueMode === 'zero'
                ? 0.0
                : max(0, (float) ($summary['total'] ?? 0));
        }
        if ($shippingOptions !== []) {
            $query['options'] = $shippingOptions;
        }
        if (($dimensions['height'] ?? 0) > 0) {
            $query['height'] = (float) $dimensions['height'];
        }
        if (($dimensions['width'] ?? 0) > 0) {
            $query['width'] = (float) $dimensions['width'];
        }
        if (($dimensions['length'] ?? 0) > 0) {
            $query['length'] = (float) $dimensions['length'];
        }

        if (trim((string) $query['senderCounty']) === '' || trim((string) $query['senderLocality']) === '') {
            $errorMessage = 'Date FAN incomplete: completează și Județ expeditor + Localitate expeditor în Setări livrare (FAN).';
            return null;
        }

        try {
            $result = FanCourierGateway::quoteInternalTariff($credentials, $query);
            $shipping = max(0, (float) ($result['total'] ?? 0));
            if ($shipping <= 0) {
                $errorMessage = 'FAN nu a returnat un tarif valid pentru localitatea selectată.';
                return null;
            }
            return $shipping;
        } catch (RuntimeException $exception) {
            $errorMessage = $this->friendlyFanShippingErrorMessage((string) $exception->getMessage());
            return null;
        }
    }

    private function friendlyFanShippingErrorMessage(string $rawMessage): string
    {
        $rawMessage = trim($rawMessage);
        if ($rawMessage === '') {
            return 'Nu am putut calcula transportul prin FAN Courier. Verifică localitatea/județul și încearcă din nou.';
        }

        $messageForChecks = mb_strtolower($rawMessage);
        $decoded = json_decode($rawMessage, true);
        if (is_array($decoded)) {
            $messageTokens = [];
            $rootMessage = trim((string) ($decoded['message'] ?? ''));
            if ($rootMessage !== '') {
                $messageTokens[] = $rootMessage;
            }
            $errors = $decoded['data']['errors'] ?? [];
            if (is_array($errors)) {
                foreach ($errors as $field => $errorList) {
                    $fieldText = trim((string) $field);
                    if ($fieldText !== '') {
                        $messageTokens[] = $fieldText;
                    }
                    if (!is_array($errorList)) {
                        continue;
                    }
                    foreach ($errorList as $errorValue) {
                        $errorText = trim((string) $errorValue);
                        if ($errorText !== '') {
                            $messageTokens[] = $errorText;
                        }
                    }
                }
            }
            if ($messageTokens !== []) {
                $messageForChecks = mb_strtolower(implode(' | ', $messageTokens));
            }
        }

        if (str_contains($messageForChecks, 'recipient.locality') || str_contains($messageForChecks, 'recipient locality')) {
            return 'Localitatea introdusă nu este recunoscută de FAN pentru județul selectat. Verifică județul/localitatea și încearcă din nou.';
        }
        if (str_contains($messageForChecks, 'recipient.county') || str_contains($messageForChecks, 'recipient county')) {
            return 'Județul selectat nu este recunoscut de FAN. Verifică datele adresei de livrare și încearcă din nou.';
        }
        if (str_contains($messageForChecks, 'sender.locality') || str_contains($messageForChecks, 'sender locality')) {
            return 'Momentan nu putem calcula transportul FAN (configurare expeditor invalidă). Te rugăm să încerci din nou puțin mai târziu.';
        }

        return 'Nu am putut calcula transportul prin FAN Courier. Verifică localitatea/județul și încearcă din nou.';
    }

    private function isFanShippingAddressComplete(array $billing): bool
    {
        $required = ['billing_county', 'billing_city', 'billing_street', 'billing_street_no', 'billing_postcode'];
        foreach ($required as $field) {
            if (trim((string) ($billing[$field] ?? '')) === '') {
                return false;
            }
        }

        return true;
    }

    private function requiresFanLiveShippingCharge(array $settings, array $summary): bool
    {
        // WP-20 (C14a): un produs cu transport gratuit în coș scutește comanda de transport; curierul nu se mai întreabă.
        if (!empty($summary['shipping_free_by_product'])) {
            return false;
        }
        $county = trim((string) ($summary['county'] ?? Cart::county()));
        $isBucharest = mb_strtolower($county) === 'bucuresti';
        $includeCoupons = ((string) ($settings['shipping_include_coupons'] ?? '1')) === '1';
        $threshold = $isBucharest
            ? (float) ($settings['shipping_free_bucharest'] ?? 200)
            : (float) ($settings['shipping_free_province'] ?? 200);
        $subtotal = max(0.0, (float) ($summary['subtotal'] ?? 0));
        $discount = max(0.0, (float) ($summary['discount'] ?? 0));
        $pointsDiscount = max(0.0, (float) ($summary['points_discount'] ?? 0));
        $effectiveDiscount = $discount + $pointsDiscount;
        $reference = $includeCoupons
            ? max(0.0, $subtotal - $effectiveDiscount)
            : $subtotal;
        return $reference < $threshold;
    }

    private function ensureStripeSchema(PDO $db): void
    {
        if (\App\Support\Migrari\Garda::stare($db) === 'la_zi') { return; } // R1: schema o fac migrările (docs/MIGRARI.md)
        try {
            $db->exec('ALTER TABLE orders ADD COLUMN stripe_session_id VARCHAR(255) DEFAULT NULL AFTER payment_status');
        } catch (Throwable) {
        }

        try {
            $db->exec('ALTER TABLE orders ADD COLUMN stripe_payment_intent_id VARCHAR(255) DEFAULT NULL AFTER stripe_session_id');
        } catch (Throwable) {
        }

        try {
            $db->exec('ALTER TABLE orders ADD COLUMN paid_at DATETIME DEFAULT NULL AFTER stripe_payment_intent_id');
        } catch (Throwable) {
        }

        try {
            $db->exec('ALTER TABLE orders ADD COLUMN payment_error TEXT DEFAULT NULL AFTER paid_at');
        } catch (Throwable) {
        }

        // EuPlătesc: identificatorul tranzacției lor și codul de autorizare,
        // ca plata să poată fi regăsită în panoul procesatorului.
        try {
            $db->exec('ALTER TABLE orders ADD COLUMN euplatesc_ep_id VARCHAR(64) DEFAULT NULL AFTER payment_error');
        } catch (Throwable) {
        }

        try {
            $db->exec('ALTER TABLE orders ADD COLUMN euplatesc_approval VARCHAR(64) DEFAULT NULL AFTER euplatesc_ep_id');
        } catch (Throwable) {
        }
    }

    private function ensureOptionalPageSchema(PDO $db): void
    {
        if (\App\Support\Migrari\Garda::stare($db) === 'la_zi') { return; } // R1: schema o fac migrările (docs/MIGRARI.md)
        try {
            $db->exec('ALTER TABLE pages ADD COLUMN css_content LONGTEXT NULL AFTER html_content');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE pages ADD COLUMN js_content LONGTEXT NULL AFTER css_content');
        } catch (Throwable) {
        }
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS seo_pages (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    page_type VARCHAR(50) NOT NULL,
                    page_ref VARCHAR(190) NOT NULL,
                    title VARCHAR(255) DEFAULT NULL,
                    description TEXT DEFAULT NULL,
                    canonical_url VARCHAR(255) DEFAULT NULL,
                    image_url VARCHAR(255) DEFAULT NULL,
                    UNIQUE KEY uniq_page_ref (page_type, page_ref)
                )'
            );
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE seo_pages ADD COLUMN image_url VARCHAR(255) DEFAULT NULL AFTER canonical_url');
        } catch (Throwable) {
        }
    }

    private function ensureContactFormsSchema(PDO $db): void
    {
        if (\App\Support\Migrari\Garda::stare($db) === 'la_zi') { return; } // R1: schema o fac migrările (docs/MIGRARI.md)
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS contact_form_messages (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(190) NOT NULL,
                    email VARCHAR(190) NOT NULL,
                    phone VARCHAR(60) DEFAULT NULL,
                    subject VARCHAR(255) NOT NULL,
                    message LONGTEXT NOT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT "new",
                    source_url VARCHAR(500) DEFAULT NULL,
                    ip_address VARCHAR(64) DEFAULT NULL,
                    user_agent VARCHAR(255) DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    KEY idx_contact_form_messages_created (created_at),
                    KEY idx_contact_form_messages_status (status)
                )'
            );
        } catch (Throwable) {
        }
    }

    private function ensureGdprAgreementsSchema(PDO $db): void
    {
        if (\App\Support\Migrari\Garda::stare($db) === 'la_zi') { return; } // R1: schema o fac migrările (docs/MIGRARI.md)
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS gdpr_agreements (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    subiect_nume_complet VARCHAR(190) NOT NULL,
                    ci_serie VARCHAR(30) NOT NULL,
                    ci_numar VARCHAR(40) NOT NULL,
                    ci_emitent VARCHAR(190) NOT NULL,
                    ci_data_eliberare DATE DEFAULT NULL,
                    nume VARCHAR(120) NOT NULL,
                    prenume VARCHAR(120) NOT NULL,
                    cnp VARCHAR(20) NOT NULL,
                    cuim VARCHAR(50) NOT NULL,
                    telefon VARCHAR(60) NOT NULL,
                    email VARCHAR(190) NOT NULL,
                    adresa_corespondenta VARCHAR(255) NOT NULL,
                    institutie_medicala VARCHAR(255) NOT NULL,
                    institutie_activitate VARCHAR(255) NOT NULL,
                    institutie_adresa VARCHAR(255) NOT NULL,
                    institutie_activitate_adresa VARCHAR(255) NOT NULL,
                    tip_medic VARCHAR(120) NOT NULL,
                    specializare VARCHAR(190) NOT NULL,
                    data_semnare DATE DEFAULT NULL,
                    nume_semnatura VARCHAR(190) NOT NULL,
                    signature_data_url LONGTEXT NOT NULL,
                    source_url VARCHAR(500) DEFAULT NULL,
                    ip_address VARCHAR(64) DEFAULT NULL,
                    user_agent VARCHAR(255) DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    KEY idx_gdpr_agreements_created (created_at),
                    KEY idx_gdpr_agreements_name (nume, prenume),
                    KEY idx_gdpr_agreements_email (email)
                )'
            );
        } catch (Throwable) {
        }
    }

    private function ensureCheckoutAntiBotSchema(PDO $db): void
    {
        if (\App\Support\Migrari\Garda::stare($db) === 'la_zi') { return; } // R1: schema o fac migrările (docs/MIGRARI.md)
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS checkout_submit_logs (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    ip_address VARCHAR(64) DEFAULT NULL,
                    user_agent VARCHAR(255) DEFAULT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT "allowed",
                    created_at DATETIME NOT NULL,
                    KEY idx_checkout_submit_logs_ip_created (ip_address, created_at),
                    KEY idx_checkout_submit_logs_created (created_at)
                )'
            );
        } catch (Throwable) {
        }
    }

    private function issueCheckoutAntiBotPayload(): array
    {
        $token = bin2hex(random_bytes(16));
        $issuedAt = time();
        if (!isset($_SESSION[self::CHECKOUT_ANTIBOT_SESSION_KEY]) || !is_array($_SESSION[self::CHECKOUT_ANTIBOT_SESSION_KEY])) {
            $_SESSION[self::CHECKOUT_ANTIBOT_SESSION_KEY] = [];
        }
        $bucket = (array) $_SESSION[self::CHECKOUT_ANTIBOT_SESSION_KEY];
        foreach ($bucket as $savedToken => $savedTimestamp) {
            if (!is_string($savedToken)) {
                unset($bucket[$savedToken]);
                continue;
            }
            if (!is_int($savedTimestamp) && !is_numeric($savedTimestamp)) {
                unset($bucket[$savedToken]);
                continue;
            }
            if ((int) $savedTimestamp < ($issuedAt - self::CHECKOUT_ANTIBOT_MAX_AGE_SECONDS)) {
                unset($bucket[$savedToken]);
            }
        }
        while (count($bucket) > 40) {
            array_shift($bucket);
        }
        $bucket[$token] = $issuedAt;
        $_SESSION[self::CHECKOUT_ANTIBOT_SESSION_KEY] = $bucket;

        return [
            'token' => $token,
            'rendered_at' => $issuedAt,
        ];
    }

    /**
     * Reține în sesiune ce a completat clientul, ca formularul să se repopuleze
     * după orice redirect cu eroare. Nu validează nimic — validarea rămâne în
     * validateCheckout(), care rescrie oricum aceleași chei.
     */
    private function rememberCheckoutInput(): void
    {
        $chei = [
            'billing_first_name', 'billing_last_name', 'billing_email', 'billing_phone',
            'billing_street', 'billing_street_no', 'billing_city', 'billing_county',
            'billing_postcode', 'billing_company_name', 'billing_company_tax_id',
            'billing_company_registration_no', 'notes', 'payment_method',
            'shipping_first_name', 'shipping_last_name', 'shipping_phone',
            'shipping_street', 'shipping_street_no', 'shipping_city',
            'shipping_county', 'shipping_postcode',
        ];

        $values = is_array($_SESSION['checkout_form'] ?? null) ? (array) $_SESSION['checkout_form'] : [];
        foreach ($chei as $cheie) {
            if (isset($_POST[$cheie]) && is_scalar($_POST[$cheie])) {
                $values[$cheie] = mb_substr(trim((string) $_POST[$cheie]), 0, 255);
            }
        }
        $values['billing_is_company'] = isset($_POST['billing_is_company']) ? 1 : 0;
        $hasShippingToggle = (string) ($_POST['has_shipping_toggle'] ?? '') === '1';
        $values['shipping_same_as_billing'] =
            ($hasShippingToggle ? isset($_POST['shipping_same_as_billing']) : true) ? 1 : 0;

        $_SESSION['checkout_form'] = $values;
    }

    private function validateCheckoutAntiBot(PDO $db): ?string
    {
        $ip = $this->checkoutClientIp();
        $userAgent = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $honeypot = trim((string) ($_POST[self::CHECKOUT_HONEYPOT_FIELD] ?? ''));
        $token = trim((string) ($_POST['checkout_form_token'] ?? ''));
        $renderedAt = (int) ($_POST['checkout_form_rendered_at'] ?? 0);
        $now = time();

        if ($this->checkoutRateLimited($db, $ip)) {
            $this->logCheckoutSubmitAttempt($db, $ip, $userAgent, 'rate_limited');
            return 'Prea multe încercări de comandă. Încearcă din nou în câteva minute.';
        }

        // Capcana veche se numea „company_website”, iar browserele (Chrome, în
        // special) o completau automat din profilul de adresă pentru că numele
        // conținea „company”. O mai citim, dar doar o marcăm în log — nu mai
        // blocăm clientul din cauza ei.
        if (trim((string) ($_POST['company_website'] ?? '')) !== '' && $honeypot === '') {
            $this->logCheckoutSubmitAttempt($db, $ip, $userAgent, 'honeypot_legacy');
        }

        if ($honeypot !== '') {
            $this->logCheckoutSubmitAttempt($db, $ip, $userAgent, 'bot_honeypot');
            return 'Nu am putut valida cererea (capcană anti-bot). Reîncarcă pagina checkout și încearcă din nou.';
        }

        if ($token === '' || strlen($token) < 20 || $renderedAt <= 0) {
            $this->logCheckoutSubmitAttempt($db, $ip, $userAgent, 'invalid_payload');
            return 'Nu am putut valida formularul. Reîncarcă pagina și încearcă din nou.';
        }

        $bucket = $_SESSION[self::CHECKOUT_ANTIBOT_SESSION_KEY] ?? [];
        if (!is_array($bucket)) {
            $bucket = [];
        }
        $issuedAt = (int) ($bucket[$token] ?? 0);
        if ($issuedAt <= 0) {
            $this->logCheckoutSubmitAttempt($db, $ip, $userAgent, 'token_missing');
            return 'Sesiunea checkout a expirat. Reîncarcă pagina și încearcă din nou.';
        }
        unset($bucket[$token]);
        $_SESSION[self::CHECKOUT_ANTIBOT_SESSION_KEY] = $bucket;

        $elapsed = $now - $issuedAt;
        if ($elapsed < self::CHECKOUT_ANTIBOT_MIN_SECONDS) {
            $this->logCheckoutSubmitAttempt($db, $ip, $userAgent, 'too_fast');
            return 'Comanda a fost trimisă prea repede după încărcarea paginii. Mai încearcă o dată.';
        }
        if ($elapsed > self::CHECKOUT_ANTIBOT_MAX_AGE_SECONDS) {
            $this->logCheckoutSubmitAttempt($db, $ip, $userAgent, 'expired');
            return 'Sesiunea checkout a expirat. Reîncarcă pagina și încearcă din nou.';
        }
        if (abs($renderedAt - $issuedAt) > 60) {
            $this->logCheckoutSubmitAttempt($db, $ip, $userAgent, 'timestamp_mismatch');
            return 'Nu am putut valida formularul. Reîncarcă pagina și încearcă din nou.';
        }

        $this->logCheckoutSubmitAttempt($db, $ip, $userAgent, 'allowed');
        return null;
    }

    private function checkoutRateLimited(PDO $db, string $ip): bool
    {
        if ($ip === '') {
            return false;
        }
        try {
            // Același vizitator: adresa întreagă; o adresă IPv6, cu toată rețeaua ei /64 (IpClient::conditieLimita).
            [$acelasiVizitator, $parametri] = \App\Support\IpClient::conditieLimita('ip_address', $ip);
            $stmt = $db->prepare(
                'SELECT COUNT(*)
                 FROM checkout_submit_logs
                 WHERE ' . $acelasiVizitator . '
                   AND created_at >= (NOW() - INTERVAL 15 MINUTE)'
            );
            $stmt->execute($parametri);
            return ((int) $stmt->fetchColumn()) >= self::CHECKOUT_ANTIBOT_MAX_ATTEMPTS_PER_15_MIN;
        } catch (Throwable) {
            return false;
        }
    }

    private function logCheckoutSubmitAttempt(PDO $db, string $ip, string $userAgent, string $status): void
    {
        try {
            $stmt = $db->prepare(
                'INSERT INTO checkout_submit_logs (ip_address, user_agent, status, created_at)
                 VALUES (:ip_address, :user_agent, :status, NOW())'
            );
            $stmt->execute([
                'ip_address' => $ip !== '' ? $ip : null,
                'user_agent' => $userAgent !== '' ? mb_substr($userAgent, 0, 255) : null,
                'status' => mb_substr(trim($status) !== '' ? $status : 'allowed', 0, 20),
            ]);
        } catch (Throwable) {
        }
    }

    private function checkoutClientIp(): string
    {
        // Adresa vizitatorului după regula IpClient (X-Forwarded-For doar de la un proxy de încredere; WP-12b).
        return mb_substr(\App\Support\IpClient::adresa(), 0, 64);
    }

    private function ensureRegisterAntiBotSchema(PDO $db): void
    {
        if (\App\Support\Migrari\Garda::stare($db) === 'la_zi') { return; } // R1: schema o fac migrările (docs/MIGRARI.md)
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS register_submit_logs (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    ip_address VARCHAR(64) DEFAULT NULL,
                    user_agent VARCHAR(255) DEFAULT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT "allowed",
                    created_at DATETIME NOT NULL,
                    KEY idx_register_submit_logs_ip_created (ip_address, created_at),
                    KEY idx_register_submit_logs_created (created_at)
                )'
            );
        } catch (Throwable) {
        }
    }

    private function issueRegisterAntiBotPayload(): array
    {
        $token = bin2hex(random_bytes(16));
        $issuedAt = time();
        if (!isset($_SESSION[self::REGISTER_ANTIBOT_SESSION_KEY]) || !is_array($_SESSION[self::REGISTER_ANTIBOT_SESSION_KEY])) {
            $_SESSION[self::REGISTER_ANTIBOT_SESSION_KEY] = [];
        }
        $bucket = (array) $_SESSION[self::REGISTER_ANTIBOT_SESSION_KEY];
        foreach ($bucket as $savedToken => $savedTimestamp) {
            if (!is_string($savedToken)) {
                unset($bucket[$savedToken]);
                continue;
            }
            if (!is_int($savedTimestamp) && !is_numeric($savedTimestamp)) {
                unset($bucket[$savedToken]);
                continue;
            }
            if ((int) $savedTimestamp < ($issuedAt - self::REGISTER_ANTIBOT_MAX_AGE_SECONDS)) {
                unset($bucket[$savedToken]);
            }
        }
        while (count($bucket) > 60) {
            array_shift($bucket);
        }
        $bucket[$token] = $issuedAt;
        $_SESSION[self::REGISTER_ANTIBOT_SESSION_KEY] = $bucket;

        return [
            'token' => $token,
            'rendered_at' => $issuedAt,
        ];
    }

    private function validateRegisterAntiBot(PDO $db): ?string
    {
        $ip = $this->registerClientIp();
        $userAgent = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $honeypot = trim((string) ($_POST['register_hp_website'] ?? ''));
        $token = trim((string) ($_POST['register_form_token'] ?? ''));
        $renderedAt = (int) ($_POST['register_form_rendered_at'] ?? 0);
        $now = time();

        if ($this->registerRateLimited($db, $ip)) {
            $this->logRegisterSubmitAttempt($db, $ip, $userAgent, 'rate_limited');
            return 'Prea multe încercări de înregistrare. Încearcă din nou în câteva minute.';
        }

        if ($honeypot !== '') {
            $this->logRegisterSubmitAttempt($db, $ip, $userAgent, 'bot_honeypot');
            return 'Nu am putut valida înregistrarea. Reîncarcă pagina și încearcă din nou.';
        }

        if ($token === '' || strlen($token) < 20 || $renderedAt <= 0) {
            $this->logRegisterSubmitAttempt($db, $ip, $userAgent, 'invalid_payload');
            return 'Nu am putut valida formularul de înregistrare. Reîncarcă pagina și încearcă din nou.';
        }

        $bucket = $_SESSION[self::REGISTER_ANTIBOT_SESSION_KEY] ?? [];
        if (!is_array($bucket)) {
            $bucket = [];
        }
        $issuedAt = (int) ($bucket[$token] ?? 0);
        if ($issuedAt <= 0) {
            $this->logRegisterSubmitAttempt($db, $ip, $userAgent, 'token_missing');
            return 'Sesiunea formularului a expirat. Reîncarcă pagina și încearcă din nou.';
        }
        unset($bucket[$token]);
        $_SESSION[self::REGISTER_ANTIBOT_SESSION_KEY] = $bucket;

        $elapsed = $now - $issuedAt;
        if ($elapsed < self::REGISTER_ANTIBOT_MIN_SECONDS) {
            $this->logRegisterSubmitAttempt($db, $ip, $userAgent, 'too_fast');
            return 'Nu am putut valida înregistrarea. Reîncarcă pagina și încearcă din nou.';
        }
        if ($elapsed > self::REGISTER_ANTIBOT_MAX_AGE_SECONDS) {
            $this->logRegisterSubmitAttempt($db, $ip, $userAgent, 'expired');
            return 'Sesiunea formularului a expirat. Reîncarcă pagina și încearcă din nou.';
        }
        if (abs($renderedAt - $issuedAt) > 60) {
            $this->logRegisterSubmitAttempt($db, $ip, $userAgent, 'timestamp_mismatch');
            return 'Nu am putut valida formularul de înregistrare. Reîncarcă pagina și încearcă din nou.';
        }

        $this->logRegisterSubmitAttempt($db, $ip, $userAgent, 'allowed');
        return null;
    }

    /**
     * Bugetul înregistrărilor de la aceeași adresă (15 minute). WP-25 (VT-C8, din vertij 26c74f9): retrimiterile linkului
     * de confirmare (rândurile „resend”) au bugetul lor, de 5, și nu se numără aici (App\Support\ConfirmareEmail::limitat).
     */
    private function registerRateLimited(PDO $db, string $ip, string $scope = 'register'): bool
    {
        return \App\Support\ConfirmareEmail::limitat($db, $ip, $scope);
    }

    private function logRegisterSubmitAttempt(PDO $db, string $ip, string $userAgent, string $status): void
    {
        try {
            $stmt = $db->prepare(
                'INSERT INTO register_submit_logs (ip_address, user_agent, status, created_at)
                 VALUES (:ip_address, :user_agent, :status, NOW())'
            );
            $stmt->execute([
                'ip_address' => $ip !== '' ? $ip : null,
                'user_agent' => $userAgent !== '' ? mb_substr($userAgent, 0, 255) : null,
                'status' => mb_substr(trim($status) !== '' ? $status : 'allowed', 0, 20),
            ]);
        } catch (Throwable) {
        }
    }

    private function registerClientIp(): string
    {
        // Adresa vizitatorului după regula IpClient (X-Forwarded-For doar de la un proxy de încredere; WP-12b).
        return mb_substr(\App\Support\IpClient::adresa(), 0, 64);
    }

    private function ensureFanLocalitiesSchema(PDO $db): void
    {
        if (\App\Support\Migrari\Garda::stare($db) === 'la_zi') { return; } // R1: schema o fac migrările (docs/MIGRARI.md)
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS fan_localities (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    county VARCHAR(120) NOT NULL,
                    locality VARCHAR(190) NOT NULL,
                    county_norm VARCHAR(120) NOT NULL,
                    locality_norm VARCHAR(190) NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    UNIQUE KEY uniq_fan_localities (county_norm, locality_norm),
                    KEY idx_fan_localities_county (county_norm),
                    KEY idx_fan_localities_locality (locality_norm)
                )'
            );
        } catch (Throwable) {
        }
    }

    private function normalizeFanLocalityToken(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = strtr($value, [
            'ă' => 'a',
            'â' => 'a',
            'î' => 'i',
            'ș' => 's',
            'ş' => 's',
            'ț' => 't',
            'ţ' => 't',
        ]);
        // Semnele de punctuație devin spații, nu dispar: „sat.Deleni" trebuie
        // să ajungă „sat deleni", ca prefixul să poată fi tăiat. Șterse pur și
        // simplu, ieșea „satdeleni" și nicio localitate nu se mai potrivea.
        $value = preg_replace('/[^a-z0-9\s\-]/', ' ', $value) ?? '';
        $value = preg_replace('/\s+/', ' ', $value) ?? '';
        return trim($value);
    }

    private function resolveFanAddressForApi(?PDO $db, string $county, string $locality): array
    {
        $county = trim($county);
        $locality = trim($locality);
        if ($county === '' || $locality === '' || !$db instanceof PDO) {
            return ['county' => $county, 'locality' => $locality];
        }

        $this->ensureFanLocalitiesSchema($db);
        $countyNorm = $this->normalizeFanCountyLookupToken($county);
        $localityCandidates = $this->fanLocalityLookupCandidates($locality, $countyNorm);
        if ($countyNorm === '' || $localityCandidates === []) {
            return ['county' => $county, 'locality' => $locality];
        }

        $stmt = $db->prepare(
            'SELECT county, locality
             FROM fan_localities
             WHERE county_norm = :county_norm AND locality_norm = :locality_norm
             LIMIT 1'
        );
        foreach ($localityCandidates as $candidateNorm) {
            $stmt->execute([
                'county_norm' => $countyNorm,
                'locality_norm' => $candidateNorm,
            ]);
            $row = $stmt->fetch() ?: null;
            if (!is_array($row)) {
                continue;
            }
            $rowCounty = trim((string) ($row['county'] ?? ''));
            $rowLocality = trim((string) ($row['locality'] ?? ''));
            if ($rowCounty !== '' && $rowLocality !== '') {
                return ['county' => $rowCounty, 'locality' => $rowLocality];
            }
        }

        return ['county' => $county, 'locality' => $locality];
    }

    private function normalizeFanCountyLookupToken(string $county): string
    {
        $token = $this->normalizeFanLocalityToken($county);
        if ($token === '') {
            return '';
        }
        $token = preg_replace('/^(judet(ul)?|municipiul)\s+/', '', $token) ?? $token;
        if (str_contains($token, 'bucuresti')) {
            return 'bucuresti';
        }
        return trim($token);
    }

    private function fanLocalityLookupCandidates(string $locality, string $countyNorm): array
    {
        $base = $this->normalizeFanLocalityToken($locality);
        if ($base === '') {
            return [];
        }
        $candidates = [$base];

        $trimmed = preg_replace('/^(municipiul|oras(ul)?|com(una)?|sat(ul)?)\s+/', '', $base) ?? $base;
        $trimmed = trim($trimmed);
        if ($trimmed !== '' && $trimmed !== $base) {
            $candidates[] = $trimmed;
        }

        // Clienții scriu des două localități într-un singur câmp: „Partestii de
        // Jos, sat. Deleni". FAN cunoaște satul, nu perechea, așa că se încearcă
        // fiecare bucată. Satul are prioritate: coletul acolo se duce, iar
        // comuna e doar reper administrativ.
        $sate = [];
        $simple = [];
        $comune = [];
        foreach (preg_split('/[,;\/]+/', $locality) ?: [] as $parte) {
            $token = $this->normalizeFanLocalityToken((string) $parte);
            if ($token === '' || $token === $base) {
                continue;
            }
            if (preg_match('/^sat(ul)?\s+(.+)$/', $token, $m) === 1) {
                $sate[] = trim($m[2]);
            } elseif (preg_match('/^(?:com|comuna)\s+(.+)$/', $token, $m) === 1) {
                $comune[] = trim($m[1]);
            } else {
                $simple[] = preg_replace('/^(municipiul|oras(ul)?)\s+/', '', $token) ?? $token;
            }
        }
        // Bucățile fără prefix se iau de la coadă spre început: forma obișnuită
        // e „comună, sat", deci ultima bucată e cea mai precisă.
        foreach ([...$sate, ...array_reverse($simple), ...$comune] as $parte) {
            $parte = trim((string) $parte);
            if ($parte !== '') {
                $candidates[] = $parte;
            }
        }

        // FAN typically expects locality "bucuresti", not sector variants.
        if ($countyNorm === 'bucuresti' && (str_contains($base, 'sector') || str_contains($base, 'bucuresti'))) {
            $candidates[] = 'bucuresti';
        }

        $withoutSector = preg_replace('/\bsector\b\s*[0-9ivx]+\b/u', '', $base) ?? $base;
        $withoutSector = trim(preg_replace('/\s+/', ' ', $withoutSector) ?? $withoutSector);
        if ($withoutSector !== '' && $withoutSector !== $base) {
            $candidates[] = $withoutSector;
        }

        $filtered = [];
        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '') {
                $filtered[] = $candidate;
            }
        }

        return array_values(array_unique($filtered));
    }

    private function customerRegistrationFields(array $settings): array
    {
        $passwordEnabled = (string) ($settings['customer_registration_field_password'] ?? '1') !== '0';
        // Implicit cerem minimul: email + parolă. Restul se activează din admin.
        return [
            'first_name' => (string) ($settings['customer_registration_field_first_name'] ?? '0') === '1',
            'last_name' => (string) ($settings['customer_registration_field_last_name'] ?? '0') === '1',
            'email' => (string) ($settings['customer_registration_field_email'] ?? '1') !== '0',
            'phone' => (string) ($settings['customer_registration_field_phone'] ?? '0') === '1',
            'birth_date' => (string) ($settings['customer_registration_field_birth_date'] ?? '0') === '1',
            'gender' => (string) ($settings['customer_registration_field_gender'] ?? '0') === '1',
            'password' => $passwordEnabled,
            'password_confirm' => $passwordEnabled
                && (string) ($settings['customer_registration_field_password_confirm'] ?? '1') !== '0',
        ];
    }

    private function loadCustomerAddresses(PDO $db, int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $stmt = $db->prepare(
            'SELECT id, label, full_name, phone, street, street_no, address_line1, address_line2, city, county, postcode, is_default, created_at
             FROM user_addresses
             WHERE user_id = :user_id
             ORDER BY is_default DESC, id DESC'
        );
        $stmt->execute(['user_id' => $userId]);
        return $stmt->fetchAll();
    }

    private function ensureCustomerSchema(PDO $db): void
    {
        if (\App\Support\Migrari\Garda::stare($db) === 'la_zi') { return; } // R1: schema o fac migrările (docs/MIGRARI.md)
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS customer_password_resets (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    email VARCHAR(190) NOT NULL,
                    token_hash VARCHAR(128) NOT NULL UNIQUE,
                    expires_at DATETIME NOT NULL,
                    used_at DATETIME DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )'
            );
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE users ADD COLUMN birth_date DATE DEFAULT NULL AFTER phone');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE users ADD COLUMN gender VARCHAR(20) DEFAULT NULL AFTER birth_date');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE users ADD COLUMN google_id VARCHAR(120) DEFAULT NULL AFTER password_hash');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE users ADD UNIQUE KEY uniq_users_google_id (google_id)');
        } catch (Throwable) {
        }
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS user_addresses (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    user_id INT UNSIGNED NOT NULL,
                    label VARCHAR(100) DEFAULT NULL,
                    full_name VARCHAR(190) NOT NULL,
                    phone VARCHAR(30) DEFAULT NULL,
                    street VARCHAR(190) DEFAULT NULL,
                    street_no VARCHAR(40) DEFAULT NULL,
                    address_line1 VARCHAR(255) NOT NULL,
                    address_line2 VARCHAR(255) DEFAULT NULL,
                    city VARCHAR(120) NOT NULL,
                    county VARCHAR(120) NOT NULL,
                    postcode VARCHAR(20) DEFAULT NULL,
                    is_default TINYINT(1) NOT NULL DEFAULT 0,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )'
            );
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE user_addresses ADD COLUMN street VARCHAR(190) DEFAULT NULL AFTER phone');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE user_addresses ADD COLUMN street_no VARCHAR(40) DEFAULT NULL AFTER street');
        } catch (Throwable) {
        }
        LoyaltyService::ensureSchema($db);
    }

    private function safeRedirectPath(string $path, string $default = '/'): string
    {
        $path = trim($path);
        if ($path === '') {
            return $default;
        }
        if (!str_starts_with($path, '/')) {
            return $default;
        }
        if (str_starts_with($path, '//') || str_contains($path, '://')) {
            return $default;
        }

        return $path;
    }

    private function normalizeFormDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        [$year, $month, $day] = array_map(static fn (string $part): int => (int) $part, explode('-', $value));
        if (!checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private function issuePasswordResetToken(PDO $db, string $email): ?array
    {
        $stmt = $db->prepare(
            'SELECT first_name, last_name, email
             FROM users
             WHERE email = :email
             LIMIT 1'
        );
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();
        if (!is_array($user)) {
            return null;
        }

        $db->prepare('UPDATE customer_password_resets SET used_at = NOW() WHERE email = :email AND used_at IS NULL')
            ->execute(['email' => $email]);

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $expiresAt = date('Y-m-d H:i:s', time() + 3600);
        $insert = $db->prepare(
            'INSERT INTO customer_password_resets (email, token_hash, expires_at)
             VALUES (:email, :token_hash, :expires_at)'
        );
        $insert->execute([
            'email' => $email,
            'token_hash' => $tokenHash,
            'expires_at' => $expiresAt,
        ]);

        return [
            'email' => (string) ($user['email'] ?? $email),
            'name' => trim((string) ($user['first_name'] ?? '') . ' ' . (string) ($user['last_name'] ?? '')),
            'token' => $token,
        ];
    }

    private function findValidPasswordReset(PDO $db, string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        $tokenHash = hash('sha256', $token);
        $stmt = $db->prepare(
            'SELECT id, email, expires_at, used_at
             FROM customer_password_resets
             WHERE token_hash = :token_hash
             LIMIT 1'
        );
        $stmt->execute(['token_hash' => $tokenHash]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }

        if (!empty($row['used_at'])) {
            return null;
        }
        $expiresAt = strtotime((string) ($row['expires_at'] ?? ''));
        if ($expiresAt === false || $expiresAt < time()) {
            return null;
        }

        return $row;
    }

    private function sendPasswordResetEmail(PDO $db, string $email, string $name, string $token): void
    {
        if ($email === '' || $token === '') {
            return;
        }

        $settings = Settings::all($db);
        $displayName = trim($name);
        if ($displayName === '') {
            $displayName = 'client';
        }
        $link = $this->appUrl() . '/contul-meu/resetare-parola/' . urlencode($token);
        $subject = 'Resetare parolă cont';
        $html = '<p>Bună ' . htmlspecialchars($displayName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ',</p>'
            . '<p>Am primit o cerere de resetare a parolei pentru contul tău.</p>'
            . '<p><a href="' . htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"'
            . ' style="display:inline-block;padding:10px 16px;background:#0f8f7a;color:#fff;text-decoration:none;border-radius:8px;">'
            . 'Resetează parola</a></p>'
            . '<p>Dacă butonul nu funcționează, folosește acest link:</p>'
            . '<p>' . htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
            . '<p>Link-ul expiră în 60 de minute.</p>';

        try {
            OrderMailer::sendCustom($email, $subject, $html, $settings, $db, [
                'email_type' => 'password_reset',
                'source' => 'customer_account',
                'trigger' => 'password_reset_request',
            ]);
        } catch (Throwable) {
            // Keep UX neutral; user receives same response regardless of email transport status.
        }
    }

    private function respondsWithJson(): bool
    {
        $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
        return str_contains($accept, 'application/json')
            || ((string) ($_POST['response'] ?? '') === 'json');
    }

    private function respondOptInSuccess(string $message): void
    {
        if ($this->respondsWithJson()) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'message' => $message], JSON_UNESCAPED_UNICODE);
            return;
        }
        Flash::set('success', $message);
        $redirect = (string) ($_SERVER['HTTP_REFERER'] ?? '/');
        if (!str_starts_with($redirect, '/')) {
            $host = parse_url($redirect, PHP_URL_HOST);
            $currentHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
            if (!is_string($host) || $host !== $currentHost) {
                $redirect = '/';
            }
        }
        header('Location: ' . ($redirect !== '' ? $redirect : '/'));
    }

    private function respondOptInError(string $message, int $cod = 422): void
    {
        if ($this->respondsWithJson()) {
            http_response_code($cod);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'message' => $message], JSON_UNESCAPED_UNICODE);
            return;
        }
        Flash::set('error', $message);
        $redirect = (string) ($_SERVER['HTTP_REFERER'] ?? '/');
        if (!str_starts_with($redirect, '/')) {
            $host = parse_url($redirect, PHP_URL_HOST);
            $currentHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
            if (!is_string($host) || $host !== $currentHost) {
                $redirect = '/';
            }
        }
        header('Location: ' . ($redirect !== '' ? $redirect : '/'));
    }

    private function validateCheckout(bool $ridicarePersonala = false): ?array
    {
        $required = [
            'billing_first_name' => 'Numele este obligatoriu.',
            'billing_last_name' => 'Prenumele este obligatoriu.',
            'billing_street' => 'Strada este obligatorie.',
            'billing_street_no' => 'Numărul este obligatoriu.',
            'billing_city' => 'Localitatea este obligatorie.',
            'billing_county' => 'Județul este obligatoriu.',
            'billing_postcode' => 'Codul poștal este obligatoriu.',
            'billing_phone' => 'Telefonul este obligatoriu.',
            'billing_email' => 'Emailul este obligatoriu.',
        ];

        $street = trim((string) ($_POST['billing_street'] ?? ''));
        $streetNo = trim((string) ($_POST['billing_street_no'] ?? ''));
        $addressLine1 = trim(($street . ' ' . $streetNo));
        if ($addressLine1 === '') {
            $addressLine1 = trim((string) ($_POST['billing_address_line1'] ?? ''));
        }

        $isCompany = isset($_POST['billing_is_company']) && (string) ($_POST['billing_is_company'] ?? '') === '1';
        $companyName = trim((string) ($_POST['billing_company_name'] ?? ''));
        $companyTaxId = trim((string) ($_POST['billing_company_tax_id'] ?? ''));
        $companyRegNo = trim((string) ($_POST['billing_company_registration_no'] ?? ''));

        $data = [
            'billing_first_name' => trim($_POST['billing_first_name'] ?? ''),
            'billing_last_name' => trim($_POST['billing_last_name'] ?? ''),
            'billing_street' => $street,
            'billing_street_no' => $streetNo,
            'billing_address_line1' => $addressLine1,
            'billing_address_line2' => trim($_POST['billing_address_line2'] ?? ''),
            'billing_city' => trim($_POST['billing_city'] ?? ''),
            'billing_county' => trim($_POST['billing_county'] ?? ''),
            'billing_postcode' => trim($_POST['billing_postcode'] ?? ''),
            'billing_phone' => trim($_POST['billing_phone'] ?? ''),
            'billing_email' => trim($_POST['billing_email'] ?? ''),
            'billing_is_company' => $isCompany ? 1 : 0,
            'billing_company_name' => $isCompany ? $companyName : '',
            'billing_company_tax_id' => $isCompany ? $companyTaxId : '',
            'billing_company_registration_no' => $isCompany ? $companyRegNo : '',
            'notes' => trim($_POST['notes'] ?? ''),
            'payment_method' => trim($_POST['payment_method'] ?? ''),
        ];

        // Metodele de card disponibile depind de ce e configurat în admin;
        // dacă niciuna nu e activă, rămâne rambursul. OP-ul intră doar dacă
        // e pornit din Setări plăți.
        $metodePermise = array_merge($this->metodeCardActive(), ['cod']);
        if ($this->opActiv()) {
            $metodePermise[] = 'bank_transfer';
        }
        if (!in_array($data['payment_method'], $metodePermise, true)) {
            $data['payment_method'] = $metodePermise[0] ?? 'cod';
        }

        // Adresă de livrare: implicit aceeași cu facturarea; dacă e diferită, se
        // completează câmpurile de livrare.
        $hasShippingToggle = (string) ($_POST['has_shipping_toggle'] ?? '') === '1';
        $shippingSame = $hasShippingToggle ? isset($_POST['shipping_same_as_billing']) : true;
        // La ridicarea de la sediu nu există adresă de livrare: se cer doar datele de facturare, iar câmpurile de livrare
        // (ascunse în pagină) nu se mai validează — oricât ar fi rămas completate (portul 807058e).
        if ($ridicarePersonala) {
            $shippingSame = true;
        }
        $data['shipping_same_as_billing'] = $shippingSame ? 1 : 0;
        if ($shippingSame) {
            $data['shipping_first_name'] = $data['billing_first_name'];
            $data['shipping_last_name'] = $data['billing_last_name'];
            $data['shipping_phone'] = $data['billing_phone'];
            $data['shipping_address_line1'] = $data['billing_address_line1'];
            $data['shipping_address_line2'] = $data['billing_address_line2'];
            $data['shipping_city'] = $data['billing_city'];
            $data['shipping_county'] = $data['billing_county'];
            $data['shipping_postcode'] = $data['billing_postcode'];
            $data['shipping_street'] = $data['billing_street'];
            $data['shipping_street_no'] = $data['billing_street_no'];
        } else {
            $shStreet = trim((string) ($_POST['shipping_street'] ?? ''));
            $shStreetNo = trim((string) ($_POST['shipping_street_no'] ?? ''));
            $data['shipping_first_name'] = trim((string) ($_POST['shipping_first_name'] ?? ''));
            $data['shipping_last_name'] = trim((string) ($_POST['shipping_last_name'] ?? ''));
            $data['shipping_phone'] = trim((string) ($_POST['shipping_phone'] ?? ''));
            $data['shipping_street'] = $shStreet;
            $data['shipping_street_no'] = $shStreetNo;
            $data['shipping_address_line1'] = trim($shStreet . ' ' . $shStreetNo);
            $data['shipping_address_line2'] = trim((string) ($_POST['shipping_address_line2'] ?? ''));
            $data['shipping_city'] = trim((string) ($_POST['shipping_city'] ?? ''));
            $data['shipping_county'] = trim((string) ($_POST['shipping_county'] ?? ''));
            $data['shipping_postcode'] = trim((string) ($_POST['shipping_postcode'] ?? ''));
        }

        // Consimțământul se verifică și pe server: bifa din pagină se poate
        // ocoli, iar dovada că a fost dat trebuie să fie a noastră, nu a
        // browserului. Momentul se scrie pe comandă.
        $data['terms_accepted_at'] = ((string) ($_POST['accept_terms'] ?? '')) === '1'
            ? date('Y-m-d H:i:s')
            : null;

        $_SESSION['checkout_form'] = $data;

        if ($data['terms_accepted_at'] === null) {
            Flash::set(
                'error',
                'Pentru a continua cumpărarea, trebuie să accepți termenii și condițiile și Politica de confidențialitate.',
            );
            return null;
        }

        foreach ($required as $field => $message) {
            if ($data[$field] === '') {
                Flash::set('error', $message);
                return null;
            }
        }

        if (!filter_var($data['billing_email'], FILTER_VALIDATE_EMAIL)) {
            Flash::set('error', 'Email invalid.');
            return null;
        }

        if (!preg_match('/^\d{6}$/', $data['billing_postcode'])) {
            Flash::set('error', 'Codul poștal trebuie să conțină exact 6 cifre.');
            return null;
        }

        if ($isCompany) {
            if ($companyName === '') {
                Flash::set('error', 'Completează denumirea completă a firmei.');
                return null;
            }
            if ($companyTaxId === '') {
                Flash::set('error', 'Completează CUI / codul fiscal.');
                return null;
            }
            if ($companyRegNo === '') {
                Flash::set('error', 'Completează numărul de ordine în Registrul Comerțului.');
                return null;
            }
        }

        if (($data['shipping_same_as_billing'] ?? 1) === 0) {
            $shippingRequired = [
                'shipping_first_name' => 'Numele pentru livrare este obligatoriu.',
                'shipping_last_name' => 'Prenumele pentru livrare este obligatoriu.',
                'shipping_phone' => 'Telefonul pentru livrare este obligatoriu.',
                'shipping_street' => 'Strada de livrare este obligatorie.',
                'shipping_street_no' => 'Numărul pentru livrare este obligatoriu.',
                'shipping_city' => 'Localitatea de livrare este obligatorie.',
                'shipping_county' => 'Județul de livrare este obligatoriu.',
                'shipping_postcode' => 'Codul poștal de livrare este obligatoriu.',
            ];
            foreach ($shippingRequired as $field => $message) {
                if (trim((string) ($data[$field] ?? '')) === '') {
                    Flash::set('error', $message);
                    return null;
                }
            }
            if (!preg_match('/^\d{6}$/', (string) $data['shipping_postcode'])) {
                Flash::set('error', 'Codul poștal de livrare trebuie să conțină exact 6 cifre.');
                return null;
            }
        }

        return $data;
    }

    private function generateOrderNumber(?PDO $db = null, array $settings = []): string
    {
        return OrderNumber::urmatorul($db, $settings);
    }

    private function normalizeProduct(array $product): array
    {
        $basePrice = max(0.0, (float) ($product['price'] ?? 0.0));
        $product['vat_percent'] = max(0.0, min(100.0, (float) ($product['vat_percent'] ?? 19.0)));
        $product['vat_included'] = ((int) ($product['vat_included'] ?? 1)) === 1 ? 1 : 0;
        $pricing = $this->resolveProductPricing(
            $basePrice,
            $product['sale_price'] ?? null,
            $product['sale_price_periods_json'] ?? '[]'
        );
        $product['base_price'] = $basePrice;
        $product['sale_price'] = $pricing['sale_price'] ?? null;
        $product['has_sale_price'] = (bool) ($pricing['has_sale_price'] ?? false);
        $product['price'] = (float) ($pricing['effective_price'] ?? $basePrice);
        $product['sale_price_periods'] = $pricing['periods'] ?? [];
        $product['bbd_enabled'] = (int) ($product['bbd_enabled'] ?? 0) === 1 ? 1 : 0;
        $product['bbd_entries'] = $this->normalizeProductBbdEntries($product['bbd_entries_json'] ?? '[]');
        $product['requires_bbd_selection'] = $this->productRequiresBbdSelection($product);
        $product['post_cart_note_enabled'] = (int) ($product['post_cart_note_enabled'] ?? 0) === 1 ? 1 : 0;
        $product['post_cart_note_text'] = trim((string) ($product['post_cart_note_text'] ?? ''));
        $product['out_of_stock'] = (int) ($product['out_of_stock'] ?? 0) === 1 ? 1 : 0;
        // Precomanda se citește o singură dată, aici: de la fișa produsului
        // până la butonul din pagină trec vreo zece funcții, iar fiecare ar fi
        // trebuit altfel să caute singură prin coloane.
        $product['preorder_enabled'] = (int) ($product['preorder_enabled'] ?? 0) === 1 ? 1 : 0;
        $product['discount_badge_mode'] = (string) ($product['discount_badge_mode'] ?? 'percent') === 'value' ? 'value' : 'percent';

        $imageUrl = trim((string) ($product['image_url'] ?? ''));
        if ($imageUrl === '' || str_contains($imageUrl, 'via.placeholder.com')) {
            $product['image_url'] = '/assets/img/product-placeholder.svg';
        }
        // `??` în lanț, fără paranteze: un produs fără coloana veche `gallery_json` nu mai
        // scoate avertisment (cu display_errors pornit, avertismentul strica redirectul din checkout).
        $galleryRaw = (string) ($product['gallery_images_json'] ?? $product['gallery_json'] ?? '');
        $gallery = [];
        if (trim($galleryRaw) !== '') {
            $decoded = json_decode($galleryRaw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $item) {
                    $url = trim((string) $item);
                    if ($url === '' || in_array($url, $gallery, true)) {
                        continue;
                    }
                    $gallery[] = $url;
                    if (count($gallery) >= 12) {
                        break;
                    }
                }
            }
        }
        if ($gallery === []) {
            $gallery[] = (string) ($product['image_url'] ?? '/assets/img/product-placeholder.svg');
        }
        $product['gallery_images'] = $gallery;
        $badges = $this->buildProductBadgeList($product);
        $product['badge_html'] = $this->buildProductBadgesHtml($badges);

        return $product;
    }

    private function normalizeProductSalePeriods(mixed $raw): array
    {
        $decoded = [];
        if (is_string($raw) && trim($raw) !== '') {
            $json = json_decode($raw, true);
            if (is_array($json)) {
                $decoded = $json;
            }
        } elseif (is_array($raw)) {
            $decoded = $raw;
        }

        $periods = [];
        $seen = [];
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }
            $start = $this->normalizeSalePeriodDate((string) ($item['start_date'] ?? $item['start'] ?? ''), false);
            $end = $this->normalizeSalePeriodDate((string) ($item['end_date'] ?? $item['end'] ?? ''), true);
            if ($start === '' || $end === '') {
                continue;
            }
            $startTs = strtotime($start);
            $endTs = strtotime($end);
            if ($startTs === false || $endTs === false || $startTs > $endTs) {
                continue;
            }
            $priceRaw = str_replace(',', '.', trim((string) ($item['sale_price'] ?? $item['price'] ?? '')));
            if ($priceRaw === '' || !is_numeric($priceRaw)) {
                continue;
            }
            $price = max(0.0, (float) $priceRaw);
            if ($price <= 0.0) {
                continue;
            }
            $key = $start . '|' . $end . '|' . number_format($price, 4, '.', '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $periods[] = [
                'start_date' => $start,
                'end_date' => $end,
                'sale_price' => (float) number_format($price, 2, '.', ''),
            ];
            if (count($periods) >= 24) {
                break;
            }
        }
        usort($periods, static function (array $left, array $right): int {
            return strcmp((string) ($left['start_date'] ?? ''), (string) ($right['start_date'] ?? ''));
        });
        return $periods;
    }

    private function normalizeSalePeriodDate(string $raw, bool $endOfDay): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        $timestamp = strtotime($raw);
        if ($timestamp === false) {
            return '';
        }
        return date($endOfDay ? 'Y-m-d 23:59:59' : 'Y-m-d 00:00:00', $timestamp);
    }

    private function resolveProductPricing(float $basePrice, mixed $salePriceRaw, mixed $salePeriodsRaw): array
    {
        $basePrice = max(0.0, $basePrice);
        $salePrice = null;
        if ($salePriceRaw !== null && $salePriceRaw !== '') {
            $candidate = max(0.0, (float) $salePriceRaw);
            if ($candidate > 0.0) {
                $salePrice = $candidate;
            }
        }

        $periods = $this->normalizeProductSalePeriods($salePeriodsRaw);
        $now = new DateTimeImmutable('now');
        $activePeriodSale = null;
        foreach ($periods as $period) {
            if (!is_array($period)) {
                continue;
            }
            $startRaw = (string) ($period['start_date'] ?? '');
            $endRaw = (string) ($period['end_date'] ?? '');
            $periodSale = max(0.0, (float) ($period['sale_price'] ?? 0.0));
            if ($startRaw === '' || $endRaw === '' || $periodSale <= 0.0) {
                continue;
            }
            try {
                $start = new DateTimeImmutable($startRaw);
                $end = new DateTimeImmutable($endRaw);
            } catch (Throwable) {
                continue;
            }
            if ($now < $start || $now > $end) {
                continue;
            }
            if ($activePeriodSale === null || $periodSale < $activePeriodSale) {
                $activePeriodSale = $periodSale;
            }
        }
        if ($activePeriodSale !== null) {
            $salePrice = $activePeriodSale;
        }

        $effectivePrice = $basePrice;
        $hasSalePrice = false;
        if ($salePrice !== null) {
            if ($basePrice <= 0.0) {
                $effectivePrice = $salePrice;
                $hasSalePrice = true;
            } elseif ($salePrice < $basePrice) {
                $effectivePrice = $salePrice;
                $hasSalePrice = true;
            }
        }

        return [
            'effective_price' => $effectivePrice,
            'sale_price' => $hasSalePrice ? $salePrice : null,
            'has_sale_price' => $hasSalePrice,
            'periods' => $periods,
        ];
    }

    private function normalizeProductBbdEntries(mixed $raw): array
    {
        $decoded = [];
        if (is_string($raw) && trim($raw) !== '') {
            $json = json_decode($raw, true);
            if (is_array($json)) {
                $decoded = $json;
            }
        } elseif (is_array($raw)) {
            $decoded = $raw;
        }

        $entries = [];
        $seen = [];
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }
            $dateRaw = trim((string) ($item['date'] ?? $item['bbd_date'] ?? ''));
            $timestamp = strtotime($dateRaw);
            if ($dateRaw === '' || $timestamp === false) {
                continue;
            }
            $date = date('Y-m-d', $timestamp);

            $priceRaw = str_replace(',', '.', trim((string) ($item['reduced_price'] ?? $item['price'] ?? '')));
            $reducedPrice = null;
            if ($priceRaw !== '' && is_numeric($priceRaw)) {
                $candidate = max(0.0, (float) $priceRaw);
                if ($candidate > 0.0) {
                    $reducedPrice = (float) number_format($candidate, 2, '.', '');
                }
            }

            $lot = strtoupper(trim((string) ($item['lot'] ?? $item['bbd_lot'] ?? '')));
            if ($lot !== '') {
                $lot = substr((string) (preg_replace('/[^A-Z0-9\-_.\/]/', '', $lot) ?? ''), 0, 40);
            }

            $stockRaw = trim((string) ($item['stock'] ?? $item['bbd_stock'] ?? ''));
            $stock = null;
            if ($stockRaw !== '') {
                $stockNumeric = str_replace(',', '.', $stockRaw);
                if (is_numeric($stockNumeric)) {
                    $stock = max(0, (int) floor((float) $stockNumeric));
                }
            }

            $key = $this->normalizeProductBbdKey((string) ($item['key'] ?? ''));
            if ($key === '') {
                $key = substr(sha1($date . '|' . $lot . '|' . ($reducedPrice === null ? '-' : number_format($reducedPrice, 2, '.', ''))), 0, 20);
            }
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $label = 'Expiră la data de: ' . date('d.m.Y', $timestamp);
            $entries[] = [
                'key' => $key,
                'date' => $date,
                'lot' => $lot,
                'label' => $label,
                'reduced_price' => $reducedPrice,
                'stock' => $stock,
                'is_available' => $stock === null ? true : $stock > 0,
            ];
            if (count($entries) >= 60) {
                break;
            }
        }

        usort($entries, static function (array $left, array $right): int {
            return strcmp((string) ($left['date'] ?? ''), (string) ($right['date'] ?? ''));
        });

        return $entries;
    }

    private function normalizeProductBbdKey(string $raw): string
    {
        $raw = strtolower(trim($raw));
        if ($raw === '') {
            return '';
        }
        if (preg_match('/^[a-z0-9]{1,64}$/', $raw) !== 1) {
            return '';
        }
        return $raw;
    }

    private function productRequiresBbdSelection(array $product): bool
    {
        // Pluginul „Oferte BBD”: fără el (sau când se oprește) produsul se vinde
        // ca oricare altul, la prețul lui, fără alegerea unei oferte.
        if ((int) ($product['bbd_enabled'] ?? 0) !== 1 || !\App\Support\Plugins::permiteInceput('oferte_bbd')) {
            return false;
        }
        $entries = is_array($product['bbd_entries'] ?? null)
            ? $product['bbd_entries']
            : $this->normalizeProductBbdEntries($product['bbd_entries_json'] ?? '[]');
        return $entries !== [];
    }

    private function resolveRequestedBbdSelection(array $product, string $requestedKey): array
    {
        if (!$this->productRequiresBbdSelection($product)) {
            return [];
        }
        $safeKey = $this->normalizeProductBbdKey($requestedKey);
        if ($safeKey === '') {
            return [];
        }
        $entries = is_array($product['bbd_entries'] ?? null)
            ? $product['bbd_entries']
            : $this->normalizeProductBbdEntries($product['bbd_entries_json'] ?? '[]');
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $entryKey = $this->normalizeProductBbdKey((string) ($entry['key'] ?? ''));
            if ($entryKey === '' || $entryKey !== $safeKey) {
                continue;
            }
            return $entry;
        }
        return [];
    }

    /**
     * Câte bucăți se pot vinde din produs. null = nelimitat (stocul nu e
     * urmărit prin ERP; fișa de pe site nu e destul de de încredere ca să
     * blocheze vânzări).
     */
    private function limitaStocProdus(array $product): ?int
    {
        // Produsul de precomandă nu se măsoară în stoc — stocul lui e zero,
        // asta e tot rostul precomenzii. Se măsoară în plafoanele campaniei:
        // cât ia un client odată și cât s-a precomandat deja în total.
        if (\App\Support\Precomanda::estePrecomanda($product)) {
            return \App\Support\Precomanda::limitaEfectiva($this->db(), $product);
        }

        if ((int) ($product['stock_from_erp'] ?? 0) !== 1) {
            return null;
        }

        return max(0, (int) ($product['stock'] ?? 0));
    }

    /** Mesajul potrivit: „epuizat" la marfă, „s-a închis" la precomandă. */
    private function mesajLimitaProdus(array $product, int $limita): string
    {
        return \App\Support\Precomanda::estePrecomanda($product)
            ? \App\Support\Precomanda::mesajLimita($limita)
            : $this->mesajStocInsuficient($limita);
    }

    /** Cantitatea totală din coș pentru un produs, cu toate variantele lui. */
    private function cantitateInCos(int $productId): int
    {
        if ($productId <= 0) {
            return 0;
        }
        $total = 0;
        foreach (Cart::items() as $itemKey => $quantity) {
            $parsed = Cart::parseItemKey((string) $itemKey);
            if ((int) ($parsed['product_id'] ?? 0) === $productId) {
                $total += max(0, (int) $quantity);
            }
        }

        return $total;
    }

    /** Mesajul pentru o ofertă BBD care nu mai are destule bucăți la finalizarea comenzii (WP-12, C1b). */
    private function mesajStocOferta(int $ramase): string
    {
        if ($ramase <= 0) {
            return 'oferta aleasă s-a epuizat. Scoate-o din coș sau alege altă ofertă.';
        }

        return ($ramase === 1 ? 'oferta mai are o singură bucată.' : "oferta mai are {$ramase} bucăți.")
            . ' Ajustează cantitatea din coș.';
    }

    private function mesajStocInsuficient(int $limita): string
    {
        if ($limita <= 0) {
            return 'Produsul este epuizat momentan.';
        }

        return $limita === 1
            ? 'Mai este o singură bucată în stoc.'
            : "Mai sunt doar {$limita} bucăți în stoc.";
    }

    private function cartQuantityForProductBbd(int $productId, string $bbdKey): int
    {
        if ($productId <= 0) {
            return 0;
        }
        $safeBbdKey = $this->normalizeProductBbdKey($bbdKey);
        if ($safeBbdKey === '') {
            return 0;
        }
        $total = 0;
        foreach (Cart::items() as $itemKey => $quantity) {
            $parsed = Cart::parseItemKey((string) $itemKey);
            $itemProductId = (int) ($parsed['product_id'] ?? 0);
            $itemBbdKey = $this->normalizeProductBbdKey((string) ($parsed['bbd_key'] ?? ''));
            if ($itemProductId !== $productId || $itemBbdKey !== $safeBbdKey) {
                continue;
            }
            $total += max(0, (int) $quantity);
        }
        return $total;
    }

    private function bbdSelectionAvailableStock(PDO $db, int $productId, string $bbdKey): ?int
    {
        $safeKey = $this->normalizeProductBbdKey($bbdKey);
        if ($productId <= 0 || $safeKey === '') {
            return null;
        }
        try {
            $stmt = $db->prepare(
                // Count only orders that genuinely reserve stock. Unpaid/abandoned
                // Stripe checkouts stay 'pending_payment' and must NOT consume stock,
                // otherwise abandoned or test checkouts permanently zero-out the offer.
                "SELECT COALESCE(SUM(oi.quantity), 0)
                 FROM order_items oi
                 INNER JOIN orders o ON o.id = oi.order_id
                 WHERE oi.product_id = :product_id
                   AND oi.bbd_key = :bbd_key
                   AND o.deleted_at IS NULL
                   AND o.status NOT IN ('cancelled', 'failed', 'refunded', 'returned', 'pending_payment')"
            );
            $stmt->execute([
                'product_id' => $productId,
                'bbd_key' => $safeKey,
            ]);
            return max(0, (int) $stmt->fetchColumn());
        } catch (Throwable) {
            return null;
        }
    }

    private function decorateProductBbdEntriesWithAvailability(array $product): array
    {
        $entries = is_array($product['bbd_entries'] ?? null)
            ? $product['bbd_entries']
            : $this->normalizeProductBbdEntries($product['bbd_entries_json'] ?? '[]');
        if ($entries === []) {
            return $entries;
        }

        $db = $this->db();
        if (!$db instanceof PDO) {
            foreach ($entries as &$entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $entry['is_available'] = true;
                $entry['stock_remaining'] = null;
            }
            unset($entry);
            return $entries;
        }

        $productId = (int) ($product['id'] ?? 0);
        foreach ($entries as &$entry) {
            if (!is_array($entry)) {
                continue;
            }
            $stockRaw = $entry['stock'] ?? null;
            if ($stockRaw === null || $stockRaw === '') {
                $entry['is_available'] = true;
                $entry['stock_remaining'] = null;
                continue;
            }
            $stock = max(0, (int) $stockRaw);
            $entryKey = $this->normalizeProductBbdKey((string) ($entry['key'] ?? ''));
            if ($entryKey === '') {
                $entry['is_available'] = true;
                $entry['stock_remaining'] = null;
                continue;
            }
            $used = $this->bbdSelectionAvailableStock($db, $productId, $entryKey);
            $remaining = max(0, $stock - max(0, (int) ($used ?? 0)));
            $entry['stock'] = $stock;
            $entry['stock_remaining'] = $remaining;
            $entry['is_available'] = $remaining > 0;
        }
        unset($entry);

        return $entries;
    }

    private function ensureProductCustomSchema(PDO $db): void
    {
        if (\App\Support\Migrari\Garda::stare($db) === 'la_zi') { return; } // R1: schema o fac migrările (docs/MIGRARI.md)
        CheckoutCalculator::ensureProductVatSchema($db);
        // Coloanele precomenzii se creează tot de aici: magazinul le citește la
        // fiecare listare, iar pe o bază neatinsă încă interogarea ar cădea pe
        // o coloană inexistentă — și n-ar mai afișa niciun produs.
        \App\Support\Precomanda::ensureSchema($db);
        // Marca și etichetele. Se creează și de aici, nu doar din admin: pagina
        // publică le citește, iar dacă nimeni n-a intrat încă în administrare
        // căutarea ar cădea pe o coloană inexistentă.
        try {
            $db->exec('ALTER TABLE products ADD COLUMN brand VARCHAR(120) DEFAULT NULL');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE products ADD COLUMN tags_json TEXT DEFAULT NULL');
        } catch (Throwable) {
        }
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS product_extra_fields (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(190) NOT NULL,
                    field_key VARCHAR(120) NOT NULL UNIQUE,
                    field_type VARCHAR(30) NOT NULL DEFAULT "textarea",
                    placeholder VARCHAR(255) DEFAULT NULL,
                    default_value LONGTEXT DEFAULT NULL,
                    is_required TINYINT(1) NOT NULL DEFAULT 0,
                    is_active TINYINT(1) NOT NULL DEFAULT 1,
                    sort_order INT NOT NULL DEFAULT 0,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                )'
            );
        } catch (Throwable) {
        }
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS product_extra_field_values (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    product_id INT UNSIGNED NOT NULL,
                    field_id INT UNSIGNED NOT NULL,
                    value LONGTEXT DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_product_field (product_id, field_id),
                    KEY idx_product_field_product (product_id),
                    KEY idx_product_field_field (field_id)
                )'
            );
        } catch (Throwable) {
        }
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS product_reviews (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    product_id INT UNSIGNED NOT NULL,
                    user_name VARCHAR(120) NOT NULL,
                    user_email VARCHAR(190) DEFAULT NULL,
                    rating TINYINT UNSIGNED NOT NULL DEFAULT 5,
                    review_text TEXT DEFAULT NULL,
                    is_approved TINYINT(1) NOT NULL DEFAULT 0,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_product_reviews_product (product_id),
                    KEY idx_product_reviews_approved (is_approved)
                )'
            );
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE product_reviews ADD COLUMN source VARCHAR(50) DEFAULT NULL AFTER is_approved');
        } catch (Throwable) {
        }
        try {
            $db->exec('UPDATE product_reviews SET source = "product_page" WHERE source IS NULL OR source = ""');
        } catch (Throwable) {
        }
        try {
            $db->exec(
                'INSERT INTO product_reviews (product_id, user_name, rating, review_text, is_approved, created_at)
                 SELECT r.product_id, r.user_name, r.rating, r.review_text, r.is_approved, r.created_at
                 FROM reviews r
                 LEFT JOIN product_reviews pr
                    ON pr.product_id = r.product_id
                    AND pr.user_name = r.user_name
                    AND pr.rating = r.rating
                    AND ((pr.review_text IS NULL AND r.review_text IS NULL) OR pr.review_text = r.review_text)
                    AND pr.created_at = r.created_at
                 WHERE pr.id IS NULL'
            );
        } catch (Throwable) {
        }
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS product_templates (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(190) NOT NULL,
                    slug VARCHAR(190) NOT NULL UNIQUE,
                    html_content LONGTEXT NOT NULL,
                    css_content LONGTEXT DEFAULT NULL,
                    js_content LONGTEXT DEFAULT NULL,
                    is_active TINYINT(1) NOT NULL DEFAULT 1,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                )'
            );
        } catch (Throwable) {
        }

        try {
            $db->exec('ALTER TABLE products ADD COLUMN product_template_id INT UNSIGNED DEFAULT NULL AFTER category_id');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE products ADD COLUMN vat_percent DECIMAL(5,2) NOT NULL DEFAULT 19.00 AFTER price');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE products ADD COLUMN vat_included TINYINT(1) NOT NULL DEFAULT 1 AFTER vat_percent');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE products ADD COLUMN sale_price_periods_json LONGTEXT DEFAULT NULL AFTER sale_price');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE products ADD COLUMN bbd_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER sale_price_periods_json');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE products ADD COLUMN bbd_entries_json LONGTEXT DEFAULT NULL AFTER bbd_enabled');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE products ADD COLUMN post_cart_note_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER bbd_entries_json');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE products ADD COLUMN post_cart_note_text TEXT DEFAULT NULL AFTER post_cart_note_enabled');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE order_items ADD COLUMN bbd_key VARCHAR(64) DEFAULT NULL AFTER product_name');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE products ADD COLUMN out_of_stock TINYINT(1) NOT NULL DEFAULT 0 AFTER stock');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE products ADD COLUMN gallery_images_json LONGTEXT DEFAULT NULL AFTER image_url');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE products ADD COLUMN similar_products_json LONGTEXT DEFAULT NULL AFTER gallery_images_json');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE products ADD COLUMN product_highlights TEXT DEFAULT NULL AFTER description');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE products ADD COLUMN badge_popular TINYINT(1) NOT NULL DEFAULT 0 AFTER gallery_images_json');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE products ADD COLUMN badge_best_seller TINYINT(1) NOT NULL DEFAULT 0 AFTER badge_popular');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE products ADD COLUMN badge_seasonal TINYINT(1) NOT NULL DEFAULT 0 AFTER badge_best_seller');
        } catch (Throwable) {
        }
        try {
            $db->exec('UPDATE products SET gallery_images_json = gallery_json WHERE (gallery_images_json IS NULL OR gallery_images_json = "") AND gallery_json IS NOT NULL');
        } catch (Throwable) {
        }
        try {
            $db->exec('UPDATE products SET gallery_images_json = image_gallery_json WHERE (gallery_images_json IS NULL OR gallery_images_json = "") AND image_gallery_json IS NOT NULL');
        } catch (Throwable) {
        }
        try {
            $db->exec('UPDATE products SET badge_popular = label_popular WHERE badge_popular = 0 AND label_popular = 1');
        } catch (Throwable) {
        }
        try {
            $db->exec('UPDATE products SET badge_best_seller = label_best_seller WHERE badge_best_seller = 0 AND label_best_seller = 1');
        } catch (Throwable) {
        }
        try {
            $db->exec('UPDATE products SET badge_seasonal = label_seasonal WHERE badge_seasonal = 0 AND label_seasonal = 1');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE product_extra_fields ADD COLUMN name VARCHAR(190) DEFAULT NULL AFTER id');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE product_extra_fields ADD COLUMN field_type VARCHAR(30) NOT NULL DEFAULT "textarea" AFTER field_key');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE product_extra_fields ADD COLUMN default_value LONGTEXT DEFAULT NULL AFTER placeholder');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE product_extra_fields ADD COLUMN is_required TINYINT(1) NOT NULL DEFAULT 0 AFTER default_value');
        } catch (Throwable) {
        }
        try {
            $db->exec('UPDATE product_extra_fields SET name = label WHERE (name IS NULL OR name = "") AND label IS NOT NULL');
        } catch (Throwable) {
        }
        try {
            $db->exec('UPDATE product_extra_fields SET field_type = input_type WHERE (field_type IS NULL OR field_type = "") AND input_type IS NOT NULL');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE product_templates ADD COLUMN description VARCHAR(255) DEFAULT NULL AFTER slug');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE product_templates ADD COLUMN html_content LONGTEXT NULL AFTER description');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE product_templates ADD COLUMN css_content LONGTEXT NULL AFTER html_content');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE product_templates ADD COLUMN js_content LONGTEXT NULL AFTER css_content');
        } catch (Throwable) {
        }
        try {
            $db->exec('UPDATE product_templates SET html_content = html_template WHERE (html_content IS NULL OR html_content = "") AND html_template IS NOT NULL');
        } catch (Throwable) {
        }
        try {
            $db->exec('UPDATE product_templates SET css_content = css_template WHERE css_content IS NULL AND css_template IS NOT NULL');
        } catch (Throwable) {
        }
        try {
            $db->exec('UPDATE product_templates SET js_content = js_template WHERE js_content IS NULL AND js_template IS NOT NULL');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE product_extra_field_values ADD COLUMN `value` LONGTEXT DEFAULT NULL AFTER field_id');
        } catch (Throwable) {
        }
        try {
            $db->exec('UPDATE product_extra_field_values SET `value` = value_text WHERE (`value` IS NULL OR `value` = "") AND value_text IS NOT NULL');
        } catch (Throwable) {
        }
    }

    private function loadProductExtraFieldsForSite(PDO $db, int $productId): array
    {
        if ($productId <= 0) {
            return [];
        }
        // WP-19 (C14d): `template_only` vine cu catalog/0027; cât timp migrarea n-a rulat, interogarea fără ea (0).
        $selectDeBaza = 'SELECT f.id, f.name, f.field_key, f.field_type, f.placeholder, f.sort_order, %s AS template_only,
                    v.`value` AS field_value
             FROM product_extra_fields f
             LEFT JOIN product_extra_field_values v ON v.field_id = f.id AND v.product_id = :product_id
             WHERE f.is_active = 1
             ORDER BY f.sort_order ASC, f.id ASC';
        try {
            $stmt = $db->prepare(sprintf($selectDeBaza, 'f.template_only'));
            $stmt->execute(['product_id' => $productId]);
        } catch (Throwable) {
            $stmt = $db->prepare(sprintf($selectDeBaza, '0'));
            $stmt->execute(['product_id' => $productId]);
        }
        $rows = $stmt->fetchAll();
        if (!is_array($rows)) {
            return [];
        }
        $fields = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = trim((string) ($row['field_key'] ?? ''));
            if ($key === '') {
                continue;
            }
            $fields[] = [
                'id' => (int) ($row['id'] ?? 0),
                'name' => (string) ($row['name'] ?? ''),
                'key' => $key,
                'type' => (string) ($row['field_type'] ?? 'text'),
                'placeholder' => (string) ($row['placeholder'] ?? ''),
                'template_only' => (int) ($row['template_only'] ?? 0) === 1,
                'value' => (string) ($row['field_value'] ?? ''),
            ];
        }
        return $fields;
    }

    private function loadProductTemplateForSite(PDO $db, int $templateId): ?array
    {
        if ($templateId <= 0) {
            return null;
        }
        $stmt = $db->prepare(
            'SELECT id, name, slug, html_content, css_content, js_content, is_active
             FROM product_templates
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $templateId]);
        $row = $stmt->fetch() ?: null;
        if (!is_array($row) || (int) ($row['is_active'] ?? 0) !== 1) {
            return null;
        }
        return $row;
    }

    private function buildProductTemplateRender(
        array $template,
        array $product,
        array $extraFields,
        array $settings = [],
        array $productReviews = [],
        array $similarProducts = [],
        array $bundleItems = [],
        array $pacheteProdus = []
    ): array
    {
        $shortDescription = (string) ($product['short_description'] ?? '');
        $fullDescription = trim((string) ($product['description'] ?? ''));
        $productHighlights = trim((string) ($product['product_highlights'] ?? ''));
        $productHighlightsHtml = $this->buildProductHighlightsHtml($productHighlights);
        if ($fullDescription === '') {
            $fullDescription = $shortDescription;
        }
        // Descrierile pot conține HTML editorial (inclusiv cele importate din
        // WooCommerce), deci sunt curățate și randate ca markup, nu escapate.
        $shortDescription = \App\Support\RichText::render($shortDescription);
        $fullDescription = \App\Support\RichText::render($fullDescription);
        $productId = (int) ($product['id'] ?? 0);
        $quantityControlStyle = (string) ($settings['store_quantity_control_style'] ?? 'default');
        $applyQuantityOnProductTemplate = (string) ($settings['store_quantity_apply_product_template'] ?? '0') === '1';
        $productName = (string) ($product['name'] ?? '');
        $productSlug = (string) ($product['slug'] ?? '');
        $productImages = $this->extractProductImageUrls($product, true);
        $mainImage = $productImages[0] ?? '/assets/img/product-placeholder.svg';
        // Caruselul este singura galerie din pagina produsului, deci trebuie
        // să înceapă cu imaginea principală (cea din listări). Duplicatele
        // sunt eliminate, dacă imaginea principală apare și în galerie.
        $carouselImages = $this->extractProductImageUrls($product, true);
        $galleryHtml = $this->buildProductImageGalleryHtml($productImages, $productName);
        $badges = $this->buildProductBadgeList($product);
        $badgesHtml = $this->buildProductBadgesHtml($badges);
        $galleryCarouselHtml = $this->buildProductImageCarouselHtml($carouselImages, $productName, $badgesHtml);
        $reviewSectionHtml = (string) ($productReviews['section_html'] ?? '');
        $reviewsListHtml = (string) ($productReviews['list_html'] ?? '');
        $reviewFormHtml = (string) ($productReviews['form_html'] ?? '');
        $reviewsCount = (int) ($productReviews['count'] ?? 0);
        $reviewsAverage = (float) ($productReviews['average'] ?? 0.0);
        $reviewsAverageLabel = (string) ($productReviews['average_label'] ?? number_format($reviewsAverage, 1, '.', ''));
        $reviewsStarsHtml = (string) ($productReviews['stars_html'] ?? '');
        $tabsSectionHtml = $this->buildProductTabsSectionHtml(
            $extraFields,
            $reviewsListHtml,
            $reviewFormHtml,
            $reviewsCount,
            $reviewsAverageLabel,
            $reviewsStarsHtml,
            $similarProducts,
            !empty($productReviews['ascunse'])
        );
        $similarProductsSectionHtml = $this->buildSimilarProductsSectionHtml($similarProducts, $settings);
        $productPrice = (float) ($product['price'] ?? 0);
        $productBasePrice = (float) ($product['base_price'] ?? $productPrice);
        $productSalePrice = (float) (($product['sale_price'] ?? 0) ?: 0);
        $productCategory = (string) (($product['category_name'] ?? $product['category']) ?? '');
        // Firimiturile și eticheta de categorie duc la pagina categoriei.
        $productCategoryDb = $this->db();
        $productCategoryUrl = \App\Support\LinkuriCategorii::url($productCategoryDb instanceof PDO ? $productCategoryDb : null, $productCategory);
        $hasSaleForTemplate = $productSalePrice > 0
            && $productBasePrice > 0
            && $productPrice > 0
            && $productSalePrice < $productBasePrice
            && abs($productPrice - $productSalePrice) < 0.0001;
        $requiresBbdSelection = $this->productRequiresBbdSelection($product);
        // Produsele cu template se randează pe drumul ăsta, nu prin
        // `views/site/product.php`. Precomanda trebuie deci spusă și aici:
        // altfel produsul bifat, dar fără stoc, arăta „Stoc epuizat" și
        // rămânea fără buton, exact ca oricare altul.
        $ePrecomandaTemplate = \App\Support\Precomanda::estePrecomanda($product);
        $epuizatTemplate = (int) ($product['out_of_stock'] ?? 0) === 1 && !$ePrecomandaTemplate;
        $productBbdSelectorHtml = $this->buildProductBbdSelectorHtml($product);
        $templateHtmlRaw = (string) ($template['html_content'] ?? '');
        $templateHasBbdPlaceholder = str_contains($templateHtmlRaw, '{{product_bbd_selector}}')
            || str_contains($templateHtmlRaw, '{{product:bbd_selector}}');
        $productQuantityInputHtml = $this->buildProductQuantityInputHtml(
            $quantityControlStyle,
            $applyQuantityOnProductTemplate,
            $epuizatTemplate,
            $requiresBbdSelection,
            $this->limitaStocProdus($product)
        );
        if ($requiresBbdSelection && !$templateHasBbdPlaceholder && $productBbdSelectorHtml !== '') {
            // Keep BBD selector close to quantity/add-to-cart controls, not at top of template.
            $productQuantityInputHtml = $productBbdSelectorHtml . $productQuantityInputHtml;
        }
        $productPostCartNoteHtml = $this->buildProductPostCartNoteHtml($product);
        // Marca și etichetele: dacă template-ul nu are niciun cod pentru ele,
        // se agață de butonul de coș, exact unde stau în layoutul implicit.
        // Altfel n-ar apărea deloc, iar omul care a făcut template-ul acum
        // doi ani n-avea de unde să pună un cod care nu exista.
        $productBrand = trim((string) ($product['brand'] ?? ''));
        $productTagList = $this->productTags($product);
        $productBrandLinkHtml = $this->buildProductBrandLinkHtml($productBrand);
        $productTagsHtml = $this->buildProductTagsHtml($productTagList);
        $productTaxonomiesHtml = $this->buildProductTaxonomiesHtml($product);
        $templateHasTaxonomyPlaceholder = false;
        foreach (['brand', 'tags', 'taxonomii'] as $bucata) {
            if (str_contains($templateHtmlRaw, '{{product_' . $bucata)
                || str_contains($templateHtmlRaw, '{{product:' . $bucata)) {
                $templateHasTaxonomyPlaceholder = true;
                break;
            }
        }
        $addToCartSuffixHtml = $productPostCartNoteHtml;
        if (!$templateHasTaxonomyPlaceholder) {
            $addToCartSuffixHtml .= $productTaxonomiesHtml;
        }
        // Banda se agață de buton, ca marca și etichetele: template-urile
        // făcute înainte de precomandă n-au de unde să aibă un cod pentru ea.
        $bandaPrecomandaHtml = $ePrecomandaTemplate
            ? '<p style="display:inline-flex;align-items:center;gap:8px;margin:0 0 10px;padding:8px 14px;'
                . 'border:1px solid #fde68a;background:#fffbeb;color:#92400e;font-weight:700;border-radius:999px;">'
                . 'Produs în precomandă — se livrează după ce marfa ajunge la noi'
                . '</p>'
            : '';
        // Butonul de coș, cu banda de precomandă în față și marca/etichetele după.
        $productAddToCartHtml = $bandaPrecomandaHtml . $this->buildProductAddToCartButtonHtml(
            $productId,
            $productPrice,
            $epuizatTemplate,
            $requiresBbdSelection,
            $ePrecomandaTemplate
        ) . $addToCartSuffixHtml;
        if (!\App\Support\Plugins::permiteInceput('magazin')) {
            // Fără magazin (catalog de prezentare) nu există coș; când magazinul
            // se oprește, locul butonului îl ia un mesaj scurt. Marca și
            // etichetele rămân, ele sunt ale catalogului.
            $productQuantityInputHtml = '';
            $productPostCartNoteHtml = '';
            $productAddToCartHtml = (\App\Support\Plugins::vizibil('magazin') ? self::mesajComenziInchiseHtml() : '')
                . ($templateHasTaxonomyPlaceholder ? '' : $productTaxonomiesHtml);
        }
        $map = [
            'product_name' => $productName,
            'product_slug' => $productSlug,
            'product_sku' => (string) ($product['sku'] ?? ''),
            'product_short_description' => $shortDescription,
            'product_description' => $fullDescription,
            'product_highlights' => $productHighlightsHtml,
            'product_price' => number_format($productPrice, 2, '.', ''),
            'product_price_label' => number_format($productPrice, 2) . ' lei',
            'product_price_display' => number_format($productPrice, 2) . ' lei',
            'product_sale_price' => $productSalePrice > 0 ? number_format($productSalePrice, 2, '.', '') : '',
            'product_regular_price' => number_format($productBasePrice, 2, '.', ''),
            'product_regular_price_display' => number_format($productBasePrice, 2) . ' lei',
            'product_old_price' => $hasSaleForTemplate ? number_format($productBasePrice, 2, '.', '') : '',
            'product_old_price_display' => $hasSaleForTemplate ? number_format($productBasePrice, 2) . ' lei' : '',
            'product_has_sale_price' => $hasSaleForTemplate ? '1' : '0',
            'product_image_url' => $mainImage,
            'product_image_gallery' => $galleryHtml,
            'product_image_carousel' => $galleryCarouselHtml,
            'product_category' => $productCategory,
            'product_category_url' => $productCategoryUrl,
            'product_reviews_count' => (string) $reviewsCount,
            'product_reviews_average' => $reviewsAverageLabel,
            'product_reviews_average_raw' => number_format($reviewsAverage, 2, '.', ''),
            'product_reviews_stars' => $reviewsStarsHtml,
            'product_reviews_list' => $reviewsListHtml,
            'product_review_form' => $reviewFormHtml,
            'product_reviews_section' => $reviewSectionHtml,
            'product_reviews' => $reviewSectionHtml,
            'product_reviews_block' => $reviewSectionHtml,
            'product_tabs_section' => $tabsSectionHtml,
            'product_similar_products_section' => $similarProductsSectionHtml,
            'product_icon_leaf' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19.1 5.1c-6 .2-10.4 3.9-10.4 6.5 0 2.9 2 4.9 4.5 4.9 4.2 0 7.7-4 8.2-9.6.1-.9-.6-1.8-2.3-1.8Z" fill="none" stroke="currentColor" stroke-width="1.55" stroke-linecap="round" stroke-linejoin="round"/><path d="M6.6 20.4c2.1-4.7 6.1-8 11.3-10.2" fill="none" stroke="currentColor" stroke-width="1.45" stroke-linecap="round"/></svg>',
            'product_icon_truck' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3.8 7.8h9.8v6.6H3.8Z" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M13.6 10.3h3.6l2.7 2.7v1.4h-6.3Z" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M5.8 16.9h1" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/><path d="M16.2 16.9h1.1" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/><circle cx="8" cy="18" r="1.75" fill="none" stroke="currentColor" stroke-width="1.7"/><circle cx="17.5" cy="18" r="1.75" fill="none" stroke="currentColor" stroke-width="1.7"/></svg>',
            'product_icon_shield' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 5 6v6c0 5 3.5 8.6 7 10 3.5-1.4 7-5 7-10V6l-7-3Z"/><path d="m9.4 12.3 1.8 1.8 3.5-3.5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>',
            'product_icon_star' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 2.9 5.88 6.5.95-4.7 4.58 1.1 6.49L12 17.8 6.2 20.9l1.1-6.49L2.6 9.83l6.5-.95L12 3z"/></svg>',
            'product_icon_camera' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5h6l1.2 2H20a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2h3.8L9 5zm3 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8z"/></svg>',
            'product_icon_sparkles' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2l1.8 4.2L18 8l-4.2 1.8L12 14l-1.8-4.2L6 8l4.2-1.8L12 2zm7 9l1 2.3L22 14l-2 .7L19 17l-1-2.3L16 14l2-.7L19 11zM5 14l1.2 2.8L9 18l-2.8 1.2L5 22l-1.2-2.8L1 18l2.8-1.2L5 14z"/></svg>',
            'product_icon_calendar' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 2h2v3H7V2zm8 0h2v3h-2V2zM4 5h16a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2zm0 5v10h16V10H4z"/></svg>',
            'product_icon_user' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 12a5 5 0 1 0 0-10 5 5 0 0 0 0 10zm0 2c-5 0-9 2.5-9 5.5V22h18v-2.5c0-3-4-5.5-9-5.5z"/></svg>',
            'product_bbd_selector' => $productBbdSelectorHtml,
            'product_requires_bbd' => $requiresBbdSelection ? '1' : '0',
            'product_quantity_input' => $productQuantityInputHtml,
            'product_add_to_cart_button' => $productAddToCartHtml,
            'product_preorder_notice' => $bandaPrecomandaHtml,
            'product_post_cart_note' => $productPostCartNoteHtml,
            'product_brand' => $productBrand,
            'product_brand_url' => $productBrand !== ''
                ? '/marca/' . rawurlencode($this->slugSimplu($productBrand))
                : '',
            'product_brand_link' => $productBrandLinkHtml,
            'product_tags' => $productTagsHtml,
            'product_tags_text' => implode(', ', $productTagList),
            'product_taxonomii' => $productTaxonomiesHtml,
            'product_stock' => (string) max(0, (int) ($product['stock'] ?? 0)),
            'product_weight_grams' => (string) max(0, (int) ($product['weight_grams'] ?? 0)),
            // WP-19 (GR-16): banda simplă a produselor din aceeași categorie (fără preț, stele și coș), doar când șablonul
            // o cere.
            'product_produse_similare' => str_contains($templateHtmlRaw, 'produse_similare')
                ? $this->renderProduseCategorieHtml($similarProducts, $settings)
                : '',
            // WP-26 (GR-15): butonul „Cere ofertă” și sertarul lui (pluginul cereri_oferta; gol fără el pornit), doar când
            // șablonul îl cere.
            'product_quote_button' => str_contains($templateHtmlRaw, 'quote_button')
                ? \App\Support\CereriOferta::butonHtml($settings, (string) ($product['slug'] ?? ''), (string) ($product['name'] ?? ''), $mainImage)
                : '',
        ];
        // Un pachet fără recenzii în public (bifa „Recenziile se pot da și la pachete” scoasă): codurile recenziilor ies goale.
        if (!empty($productReviews['ascunse'])) {
            foreach (['product_reviews_count', 'product_reviews_average', 'product_reviews_average_raw', 'product_reviews_stars',
                'product_reviews_list', 'product_review_form', 'product_reviews_section', 'product_reviews', 'product_reviews_block'] as $cheieRecenzii) {
                $map[$cheieRecenzii] = '';
            }
        }
        // Catalog fără magazin (de prezentare): produsele n-au preț.
        if (!\App\Support\Plugins::vizibil('magazin')) {
            foreach (['product_price', 'product_price_label', 'product_price_display', 'product_sale_price', 'product_regular_price',
                'product_regular_price_display', 'product_old_price', 'product_old_price_display'] as $cheiePret) {
                $map[$cheiePret] = '';
            }
            $map['product_has_sale_price'] = '0';
        }
        foreach ($map as $key => $value) {
            if (strpos($key, 'product_') === 0) {
                $map['product:' . substr($key, 8)] = $value;
            }
        }
        // WP-19 (C14d): câmpurile de tip „html” se pun în pagină așa cum au fost scrise (cu catalog_camp_html_brut pornit);
        // restul se escapează, ca un text oarecare să nu poată închide un tag.
        $tokenuriBrute = [];
        $htmlBrut = \App\Support\Catalog::campHtmlBrut($settings);
        foreach ($extraFields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $key = trim((string) ($field['key'] ?? ''));
            if ($key === '') {
                continue;
            }
            $map['field_' . $key] = (string) ($field['value'] ?? '');
            $map['field:' . $key] = (string) ($field['value'] ?? '');
            if ($htmlBrut && (string) ($field['type'] ?? '') === 'html') {
                $tokenuriBrute['field_' . $key] = true;
                $tokenuriBrute['field:' . $key] = true;
            }
        }
        // Sloturile pachetului (pluginul pachete_produse, din Biovitality 90afd46): toate, și cele necompletate, ca un șablon cu
        // patru carduri să nu rămână cu „{{bundle_item_4_name}}” pe ecran; fără plugin pe site, goale.
        \App\Support\PacheteProduse::sloturi($bundleItems, $map, $tokenuriBrute);
        // Pluginul pachete_produse: {{product_bundles_section}} și sloturile pachetelor din care face parte produsul (goale fără ele).
        \App\Support\PacheteProduse::sloturiPacheteProdus($pacheteProdus, \App\Support\PacheteProduse::sectiunePacheteProdus($pacheteProdus,
            (string) ($settings['catalog_descriere_implicita'] ?? '')), $map, $tokenuriBrute);

        // Un pachet fără recenzii în public: pleacă și „rândul recenziilor” din șablon, nu doar codurile (RecenziiPachete).
        $html = !empty($productReviews['ascunse']) ? \App\Support\RecenziiPachete::scoateDinSablon($templateHtmlRaw) : $templateHtmlRaw;
        $css = (string) ($template['css_content'] ?? '');
        $js = (string) ($template['js_content'] ?? '');
        foreach ($map as $key => $value) {
            $placeholder = '{{' . $key . '}}';
            if (isset($tokenuriBrute[$key]) || in_array($key, [
                'product_produse_similare',
                'product:produse_similare',
                'product_quote_button',
                'product:quote_button',
                'product_image_gallery',
                'product_image_carousel',
                'product_reviews_stars',
                'product_reviews_list',
                'product_review_form',
                'product_reviews_section',
                'product_reviews',
                'product_reviews_block',
                'product_tabs_section',
                'product_similar_products_section',
                'product_icon_leaf',
                'product_icon_truck',
                'product_icon_shield',
                'product_icon_star',
                'product_icon_camera',
                'product_icon_sparkles',
                'product_icon_calendar',
                'product_icon_user',
                'product_bbd_selector',
                'product_highlights',
                'product_description',
                'product_short_description',
                'product_quantity_input',
                'product_add_to_cart_button',
                'product_post_cart_note',
                'product_brand_link',
                'product_tags',
                'product_taxonomii',
            ], true)) {
                $html = str_replace($placeholder, $value, $html);
            } else {
                $html = str_replace($placeholder, htmlspecialchars($value, ENT_QUOTES), $html);
            }
            $css = str_replace($placeholder, $value, $css);
            $js = str_replace($placeholder, $value, $js);
        }
        // Linkurile de categorie scrise în șablon sau în descriere duc la /categorie/{slug}.
        $html = \App\Support\LinkuriCategorii::rescrie($html, $productCategoryDb instanceof PDO ? $productCategoryDb : null);

        return [
            'html' => $html,
            'css' => $css,
            'js' => $js,
        ];
    }

    /**
     * Mesajul scurt care ține locul butonului de coș cât magazinul „se oprește”
     * (pagina de produs, cardurile): comenzile deja plasate se termină, dar nu
     * se mai pot plasa altele noi.
     */
    public static function mesajComenziInchiseHtml(): string
    {
        return '<p class="magazin-inchis-nota" style="margin:8px 0 0;color:#92400e;font-weight:600;">'
            . 'Momentan nu se mai pot plasa comenzi online.</p>';
    }

    private function buildProductQuantityInputHtml(
        string $controlStyle,
        bool $enabled,
        bool $isOutOfStock = false,
        bool $requiresBbdSelection = false,
        ?int $stocMaxim = null
    ): string {
        if ($isOutOfStock) {
            return '';
        }
        $disabledAttr = $requiresBbdSelection ? ' disabled data-requires-bbd="1"' : '';
        // Limita de stoc merge în HTML, ca butonul „+" și tastarea să se
        // oprească la ea fără să mai întrebe serverul.
        $limitaAttr = $stocMaxim !== null && $stocMaxim > 0
            ? ' max="' . $stocMaxim . '" data-stoc-maxim="' . $stocMaxim . '"'
            : '';
        $noteHtml = $stocMaxim !== null && $stocMaxim > 0
            ? '<p class="qty-stoc-note" data-stoc-note hidden>Cantitate maximă în stoc</p>'
            : '';
        if (!$enabled || $controlStyle !== 'stepper') {
            return $noteHtml
                . '<input id="quantity" name="quantity" type="number" min="1" value="1" data-product-main-quantity="1"' . $limitaAttr . $disabledAttr . ' style="width:90px;padding:8px;border:1px solid #d1d5db;border-radius:8px;">';
        }

        // Grilă fixă (buton | câmp | buton): rămâne aliniat indiferent de
        // lățimea coloanei în care este pus și de stilurile temei.
        return $noteHtml
            . '<div class="qty-stepper" style="display:grid;grid-template-columns:40px minmax(0,1fr) 40px;align-items:center;gap:0;width:100%;max-width:170px;box-sizing:border-box;border:1px solid #d1d9e3;border-radius:12px;background:#fff;padding:3px;height:48px;vertical-align:middle;">'
            . '<button type="button" class="qty-stepper__btn" data-role="qty-minus" aria-label="Scade cantitatea"' . ($requiresBbdSelection ? ' disabled data-requires-bbd="1"' : '') . ' style="border:0;background:#eef4f4;border-radius:9px;width:100%;height:100%;line-height:1;font-size:20px;color:#0f3f46;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;box-sizing:border-box;">−</button>'
            . '<input id="quantity" name="quantity" type="number" min="1" value="1" class="qty-stepper__input" data-product-main-quantity="1"' . $limitaAttr . ($requiresBbdSelection ? ' disabled data-requires-bbd="1"' : '') . ' style="width:100%;min-width:0;border:0;background:transparent;text-align:center;font-size:16px;font-weight:700;color:#0f172a;padding:0;margin:0;outline:none;line-height:1;height:100%;display:block;box-sizing:border-box;-moz-appearance:textfield;">'
            . '<button type="button" class="qty-stepper__btn" data-role="qty-plus" aria-label="Crește cantitatea"' . ($requiresBbdSelection ? ' disabled data-requires-bbd="1"' : '') . ' style="border:0;background:#eef4f4;border-radius:9px;width:100%;height:100%;line-height:1;font-size:20px;color:#0f3f46;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;box-sizing:border-box;">+</button>'
            . '</div>';
    }

    private function buildProductAddToCartButtonHtml(
        int $productId,
        float $unitPrice,
        bool $isOutOfStock = false,
        bool $requiresBbdSelection = false,
        bool $ePrecomanda = false
    ): string {
        if ($isOutOfStock) {
            return '<span class="product-out-of-stock-label" style="display:inline-flex;align-items:center;justify-content:center;min-height:48px;padding:0 18px;border:1px solid #e2e8f0;background:#f8fafc;color:#64748b;font-size:15px;font-weight:700;border-radius:999px;">Stoc epuizat</span>';
        }
        $safeProductId = max(0, $productId);
        $safeUnitPrice = max(0.0, $unitPrice);
        $priceLabel = number_format($safeUnitPrice, 2, '.', '') . ' lei';
        $disabledAttr = $requiresBbdSelection ? ' disabled data-product-requires-bbd="1"' : '';

        return '<button class="btn" type="button" data-product-cart-button="1" data-product-id="' . $safeProductId . '" data-cart-url="/cos/adauga/' . $safeProductId . '" data-unit-price="' . htmlspecialchars((string) $safeUnitPrice, ENT_QUOTES) . '"' . $disabledAttr . ' style="display:inline-flex;align-items:center;gap:8px;height:48px;padding:0 24px;border:1px solid #107a4d;background:#107a4d;color:#fff;font-size:16px;font-weight:600;border-radius:999px;">'
            . '<svg viewBox="0 0 24 24" aria-hidden="true" style="width:18px;height:18px;flex:0 0 auto;"><path d="M3 4h2l1.7 8.1a2 2 0 0 0 2 1.6h7.8a2 2 0 0 0 1.9-1.4l1.5-5.2H7.4" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/><circle cx="8.7" cy="19" r="1.4" fill="none" stroke="currentColor" stroke-width="1.7"/><circle cx="17.5" cy="19" r="1.4" fill="none" stroke="currentColor" stroke-width="1.7"/></svg>'
            . '<span style="display:inline-flex;align-items:center;gap:4px;white-space:nowrap;">'
            . '<span>' . ($ePrecomanda ? 'Precomandă -' : 'Adaugă în coș -') . '</span>'
            . '<span data-cart-button-total>' . htmlspecialchars($priceLabel, ENT_QUOTES) . '</span>'
            . '</span>'
            . '</button>';
    }

    private function buildProductPostCartNoteHtml(array $product): string
    {
        if ((int) ($product['post_cart_note_enabled'] ?? 0) !== 1) {
            return '';
        }
        $text = trim((string) ($product['post_cart_note_text'] ?? ''));
        if ($text === '') {
            return '';
        }

        return '<div class="product-post-cart-note" style="margin-top:10px;font:500 13px/1.4 \'DM Sans\',Arial,sans-serif;color:#475569;">'
            . nl2br(htmlspecialchars($text, ENT_QUOTES))
            . '</div>';
    }

    private function buildProductBbdSelectorHtml(array $product): string
    {
        if (!$this->productRequiresBbdSelection($product)) {
            return '';
        }
        $entries = is_array($product['bbd_entries'] ?? null)
            ? $product['bbd_entries']
            : $this->normalizeProductBbdEntries($product['bbd_entries_json'] ?? '[]');
        if ($entries === []) {
            return '';
        }

        $defaultUnitPrice = max(0.0, (float) ($product['price'] ?? 0.0));
        $defaultUnitPriceAttr = htmlspecialchars(number_format($defaultUnitPrice, 2, '.', ''), ENT_QUOTES);
        $buttons = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $key = $this->normalizeProductBbdKey((string) ($entry['key'] ?? ''));
            if ($key === '') {
                continue;
            }
            $availableStock = $this->resolveBbdEntryAvailableStock($entry);
            $dateLabel = trim((string) ($entry['date'] ?? ''));
            $timestamp = $dateLabel !== '' ? strtotime($dateLabel) : false;
            if ($timestamp !== false) {
                $dateLabel = 'Expiră: ' . date('d.m.Y', $timestamp);
            } else {
                $dateLabel = trim((string) ($entry['label'] ?? ''));
            }
            if ($dateLabel === '') {
                $dateLabel = $key;
            }
            $price = $entry['reduced_price'] ?? null;
            $entryUnitPrice = $defaultUnitPrice;
            if ($price !== null && is_numeric((string) $price) && (float) $price > 0.0) {
                $entryUnitPrice = max(0.0, (float) $price);
            }
            $disabledAttr = ($availableStock !== null && $availableStock <= 0) ? ' disabled data-bbd-out-of-stock="1"' : '';
            if ($availableStock !== null && $availableStock <= 0) {
                $stockHtml = '<em>Stoc epuizat</em>';
            } elseif ($availableStock !== null && $availableStock < 10) {
                $stockHtml = '<em class="product-bbd-pill__low">Doar ' . $availableStock . ' în stoc</em>';
            } else {
                $stockHtml = '';
            }
            $buttons[] = '<button type="button" class="product-bbd-pill" data-bbd-option="1" data-bbd-key="' . htmlspecialchars($key, ENT_QUOTES) . '" data-unit-price="' . htmlspecialchars(number_format($entryUnitPrice, 2, '.', ''), ENT_QUOTES) . '"' . $disabledAttr . '>'
                . '<span>' . htmlspecialchars($dateLabel, ENT_QUOTES) . '</span>'
                . '<strong>' . htmlspecialchars(number_format($entryUnitPrice, 2) . ' lei', ENT_QUOTES) . '</strong>'
                . $stockHtml
                . '</button>';
        }
        if ($buttons === []) {
            return '';
        }

        return '<div class="product-bbd-selector" style="display:grid;gap:6px;margin:0 0 12px;">'
            . '<span style="font-weight:600;color:#274136;">Alege oferta</span>'
            . '<input id="product-bbd-select" name="bbd_key" type="hidden" value="" data-product-bbd-select="1" data-bbd-select="1" data-unit-price="' . $defaultUnitPriceAttr . '">'
            . '<div class="product-bbd-choice-group" data-bbd-choice-group="1">'
            . implode('', $buttons)
            . '</div>'
            . '</div>';
    }

    private function resolveBbdEntryAvailableStock(array $entry): ?int
    {
        $stockRaw = $entry['stock_remaining'] ?? $entry['stock'] ?? null;
        if ($stockRaw === null || $stockRaw === '') {
            return null;
        }
        if (!is_numeric((string) $stockRaw)) {
            return null;
        }
        return max(0, (int) $stockRaw);
    }

    private function bbdSelectionHasAvailableStock(array $bbdSelection, int $requestedQuantity): bool
    {
        $available = $this->resolveBbdEntryAvailableStock($bbdSelection);
        if ($available === null) {
            return true;
        }
        return $available >= max(1, $requestedQuantity);
    }

    private function buildProductHighlightsHtml(string $rawHighlights): string
    {
        $rawHighlights = trim($rawHighlights);
        if ($rawHighlights === '') {
            return '';
        }

        $tokens = preg_split('/[\r\n;|]+/', $rawHighlights) ?: [];
        $items = [];
        $leaf = '<svg class="product-highlights__icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M19.1 5.1c-6 .2-10.4 3.9-10.4 6.5 0 2.9 2 4.9 4.5 4.9 4.2 0 7.7-4 8.2-9.6.1-.9-.6-1.8-2.3-1.8Z" fill="none" stroke="currentColor" stroke-width="1.55" stroke-linecap="round" stroke-linejoin="round"/><path d="M6.6 20.4c2.1-4.7 6.1-8 11.3-10.2" fill="none" stroke="currentColor" stroke-width="1.45" stroke-linecap="round"/></svg>';
        foreach ($tokens as $token) {
            $text = trim((string) $token);
            if ($text === '') {
                continue;
            }
            $items[] = '<li class="product-highlights__item">' . $leaf . '<span>' . htmlspecialchars($text, ENT_QUOTES) . '</span></li>';
        }

        if ($items === []) {
            return '';
        }

        return '<ul class="product-highlights" aria-label="Puncte forte">' . implode('', $items) . '</ul>';
    }

    private function extractProductImageUrls(array $product, bool $includeMain = true): array
    {
        $urls = [];
        $main = trim((string) ($product['image_url'] ?? ''));
        if ($includeMain && $main !== '') {
            $urls[] = $main;
        }

        $galleryCandidates = [];
        if (isset($product['gallery_images']) && is_array($product['gallery_images'])) {
            $galleryCandidates = $product['gallery_images'];
        } else {
            $rawGallery = trim((string) ($product['gallery_images_json'] ?? $product['gallery_json'] ?? ''));
            if ($rawGallery !== '') {
                $decoded = json_decode($rawGallery, true);
                if (is_array($decoded)) {
                    $galleryCandidates = $decoded;
                }
            }
        }

        foreach ($galleryCandidates as $item) {
            $url = trim((string) $item);
            if ($url === '' || in_array($url, $urls, true)) {
                continue;
            }
            if (!$includeMain && $main !== '' && $url === $main) {
                continue;
            }
            $urls[] = $url;
            if (count($urls) >= 12) {
                break;
            }
        }

        if ($urls === []) {
            $urls[] = $main !== '' ? $main : '/assets/img/product-placeholder.svg';
        }
        return $urls;
    }

    private function buildProductImageGalleryHtml(array $urls, string $productName): string
    {
        $items = [];
        foreach ($urls as $url) {
            // Pozele mari refăcute (A8) se afișează din fișierul nou, mai mic.
            $url = \App\Support\PozeOptimizate::src((string) $url);
            $safeUrl = htmlspecialchars((string) $url, ENT_QUOTES);
            $safeAlt = htmlspecialchars($productName, ENT_QUOTES);
            // width/height: locul pozei e rezervat înainte să se încarce (fără „săritură”).
            $dimensiuni = \App\Support\ImageDimensions::atribute((string) $url);
            $items[] = '<img src="' . $safeUrl . '" alt="' . $safeAlt . '"' . $dimensiuni . ' loading="lazy" decoding="async" onerror="this.onerror=null;this.src=\'/assets/img/product-placeholder.svg\';">';
        }
        return '<div class="product-image-gallery">' . implode('', $items) . '</div>';
    }

    private function buildProductImageCarouselHtml(array $urls, string $productName, string $badgesHtml = ''): string
    {
        $slides = [];
        $thumbs = [];
        foreach ($urls as $index => $url) {
            // Pozele mari refăcute (A8) se afișează din fișierul nou, mai mic.
            $url = \App\Support\PozeOptimizate::src((string) $url);
            $safeUrl = htmlspecialchars((string) $url, ENT_QUOTES);
            $safeAlt = htmlspecialchars($productName, ENT_QUOTES);
            // width/height: locul pozei e rezervat înainte să se încarce (fără „săritură”).
            $dimensiuni = \App\Support\ImageDimensions::atribute((string) $url);
            // Prima poză e elementul principal al paginii (LCP): se încarcă imediat
            // și cu prioritate; restul rămân „leneșe”.
            $incarcare = $index === 0 ? 'loading="eager" fetchpriority="high"' : 'loading="lazy"';
            $slides[] = '<figure class="product-carousel__slide" data-slide="' . $index . '"><img src="' . $safeUrl . '" alt="' . $safeAlt . '"' . $dimensiuni . ' ' . $incarcare . ' decoding="async" draggable="false" data-carousel-image="1" data-target="' . $index . '" onerror="this.onerror=null;this.src=\'/assets/img/product-placeholder.svg\';"></figure>';
            $thumbs[] = '<button type="button" class="product-carousel__thumb" data-target="' . $index . '" aria-label="Imagine ' . ($index + 1) . '"><img src="' . $safeUrl . '" alt="' . $safeAlt . '"' . $dimensiuni . ' loading="lazy" decoding="async" onerror="this.onerror=null;this.src=\'/assets/img/product-placeholder.svg\';"></button>';
        }
        $overlayBadges = trim($badgesHtml) !== '' ? $badgesHtml : '';

        return '<div class="product-carousel" data-product-carousel data-current="0">'
            . '<div class="product-carousel__viewport" data-carousel-viewport>'
            . $overlayBadges
            . '<button type="button" class="product-carousel__fullscreen" data-action="fullscreen" aria-label="Afișează imaginea pe tot ecranul">'
            . '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 3H4a1 1 0 0 0-1 1v4h2V5h3V3zm13 0h-4v2h3v3h2V4a1 1 0 0 0-1-1zM3 16v4a1 1 0 0 0 1 1h4v-2H5v-3H3zm17 0v3h-3v2h4a1 1 0 0 0 1-1v-4h-2z"/></svg>'
            . '</button>'
            . '<div class="product-carousel__track">' . implode('', $slides) . '</div></div>'
            . '<div class="product-carousel__controls">'
            . '<button type="button" class="product-carousel__nav" data-action="prev" aria-label="Imagine anterioară">‹</button>'
            . '<div class="product-carousel__thumbs">' . implode('', $thumbs) . '</div>'
            . '<button type="button" class="product-carousel__nav" data-action="next" aria-label="Imagine următoare">›</button>'
            . '</div>'
            . '</div>';
    }

    private function buildProductBadgeList(array $product): array
    {
        $badges = [];
        if ((int) ($product['badge_popular'] ?? 0) === 1 || (int) ($product['label_popular'] ?? 0) === 1) {
            $badges[] = ['slug' => 'popular', 'label' => 'Popular'];
        }
        if ((int) ($product['badge_best_seller'] ?? 0) === 1 || (int) ($product['label_best_seller'] ?? 0) === 1) {
            $badges[] = ['slug' => 'best-seller', 'label' => 'Cel mai bine vândut'];
        }
        if ((int) ($product['badge_seasonal'] ?? 0) === 1 || (int) ($product['label_seasonal'] ?? 0) === 1) {
            $badges[] = ['slug' => 'seasonal', 'label' => 'De sezon'];
        }
        return $badges;
    }

    private function buildProductBadgesHtml(array $badges): string
    {
        if ($badges === []) {
            return '';
        }
        $chunks = [];
        foreach ($badges as $badge) {
            if (!is_array($badge)) {
                continue;
            }
            $slug = htmlspecialchars((string) ($badge['slug'] ?? ''), ENT_QUOTES);
            $label = htmlspecialchars((string) ($badge['label'] ?? ''), ENT_QUOTES);
            if ($slug === '' || $label === '') {
                continue;
            }
            $chunks[] = '<span class="product-badge product-badge--' . $slug . '">' . $label . '</span>';
        }
        if ($chunks === []) {
            return '';
        }
        return '<div class="product-badges">' . implode('', $chunks) . '</div>';
    }

    private function loadProductReviewsForSite(PDO $db, array $product): array
    {
        // Pluginul „Recenzii produse”: oprit, pagina produsului n-are nici
        // recenzii, nici formular; când se oprește, recenziile rămân, dar nu
        // se mai pot scrie altele noi.
        if (!\App\Support\Plugins::vizibil('recenzii')) {
            return [
                'count' => 0,
                'average' => 0.0,
                'average_label' => '0.0',
                'stars_html' => '',
                'list_html' => '',
                'form_html' => '',
                'section_html' => '',
                'items' => [],
            ];
        }
        // Un pachet, cu bifa „Recenziile se pot da și la pachete” scoasă: ca fără plugin (nici recenzii, nici formular, nici
        // date structurate), plus `ascunse`, ca șablonul să nu arate nici tab-urile, nici numărul și media.
        if (\App\Support\RecenziiPachete::ascuns((int) ($product['id'] ?? 0), $db)) {
            return [
                'count' => 0,
                'average' => 0.0,
                'average_label' => '0.0',
                'stars_html' => '',
                'list_html' => '',
                'form_html' => '',
                'section_html' => '',
                'items' => [],
                'ascunse' => true,
            ];
        }
        $reviews = $this->incarcaRecenziileProdusului($db, $product);
        if (!\App\Support\Plugins::permiteInceput('recenzii')) {
            $reviews['form_html'] = '';
            $reviews['section_html'] = $this->buildReviewSectionHtml(
                (string) $reviews['average_label'],
                (int) $reviews['count'],
                (string) $reviews['stars_html'],
                (string) $reviews['list_html'],
                '',
                false
            );
        }
        return $reviews;
    }

    private function incarcaRecenziileProdusului(PDO $db, array $product): array
    {
        $productId = (int) ($product['id'] ?? 0);
        if ($productId <= 0) {
            return [
                'count' => 0,
                'average' => 0.0,
                'average_label' => '0.0',
                'stars_html' => $this->buildReviewStarsHtml(0.0),
                'list_html' => '<p class="product-reviews-empty">Nu există review-uri încă.</p>',
                'form_html' => $this->buildReviewFormHtml((string) ($product['slug'] ?? ''), ''),
                'section_html' => $this->buildReviewSectionHtml('0.0', 0, $this->buildReviewStarsHtml(0.0), '<p class="product-reviews-empty">Nu există review-uri încă.</p>', $this->buildReviewFormHtml((string) ($product['slug'] ?? ''), ''), false),
                'items' => [],
            ];
        }

        try {
            $stmt = $db->prepare(
                'SELECT user_name, rating, review_text, created_at
                 FROM product_reviews
                 WHERE product_id = :product_id AND is_approved = 1
                 ORDER BY created_at DESC
                 LIMIT 50'
            );
            $stmt->execute(['product_id' => $productId]);
            $rows = $stmt->fetchAll();
        } catch (Throwable) {
            $stmt = $db->prepare(
                'SELECT user_name, rating, review_text, created_at
                 FROM reviews
                 WHERE product_id = :product_id AND is_approved = 1
                 ORDER BY created_at DESC
                 LIMIT 50'
            );
            $stmt->execute(['product_id' => $productId]);
            $rows = $stmt->fetchAll();
        }
        $items = is_array($rows) ? array_values(array_filter($rows, static fn ($row): bool => is_array($row))) : [];

        $count = count($items);
        $sum = 0.0;
        foreach ($items as $item) {
            $sum += max(1, min(5, (int) ($item['rating'] ?? 5)));
        }
        $average = $count > 0 ? ($sum / $count) : 0.0;
        $averageLabel = number_format($average, 1, '.', '');
        $starsHtml = $this->buildReviewStarsHtml($average);
        $listHtml = $this->renderProductReviewsListHtml($items);

        $defaultName = '';
        $customer = CustomerAuth::user($db);
        if (is_array($customer)) {
            $defaultName = trim((string) (($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? '')));
        }
        $slug = (string) ($product['slug'] ?? '');
        $formHtml = $this->buildReviewFormHtml($slug, $defaultName);
        $sectionHtml = $this->buildReviewSectionHtml($averageLabel, $count, $starsHtml, $listHtml, $formHtml, false);

        return [
            'count' => $count,
            'average' => $average,
            'average_label' => $averageLabel,
            'stars_html' => $starsHtml,
            'list_html' => $listHtml,
            'form_html' => $formHtml,
            'section_html' => $sectionHtml,
            'items' => $items,
        ];
    }

    private function buildReviewStarsHtml(float $average): string
    {
        $value = max(0.0, min(5.0, $average));
        $full = (int) floor($value);
        $html = '<span class="product-reviews-stars" aria-label="' . htmlspecialchars(number_format($value, 1, '.', '') . ' din 5', ENT_QUOTES) . '">';
        for ($i = 0; $i < 5; $i++) {
            $active = $i < $full ? ' is-active' : '';
            $html .= '<span class="star' . $active . '">★</span>';
        }
        $html .= '</span>';
        return $html;
    }

    private function renderProductReviewsListHtml(array $items): string
    {
        if ($items === []) {
            return '<p class="product-reviews-empty">Nu există review-uri încă.</p>';
        }
        $chunks = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = htmlspecialchars((string) ($item['user_name'] ?? 'Client'), ENT_QUOTES);
            $rating = max(1, min(5, (int) ($item['rating'] ?? 5)));
            $text = nl2br(htmlspecialchars((string) ($item['review_text'] ?? ''), ENT_QUOTES));
            $dateRaw = (string) ($item['created_at'] ?? '');
            $date = '';
            if ($dateRaw !== '') {
                try {
                    $date = (new DateTimeImmutable($dateRaw))->format('d.m.Y');
                } catch (Throwable) {
                    $date = '';
                }
            }
            $stars = '';
            for ($i = 0; $i < 5; $i++) {
                $stars .= '<span class="star' . ($i < $rating ? ' is-active' : '') . '">★</span>';
            }
            $chunks[] = '<article class="product-review-item"><header><strong>' . $name . '</strong><div class="product-review-stars">' . $stars . '</div></header>' . ($date !== '' ? '<small>' . htmlspecialchars($date, ENT_QUOTES) . '</small>' : '') . '<p>' . $text . '</p></article>';
        }
        if ($chunks === []) {
            return '<p class="product-reviews-empty">Nu există review-uri încă.</p>';
        }
        return '<div class="product-reviews-list">' . implode('', $chunks) . '</div>';
    }

    private function buildReviewFormHtml(string $slug, string $defaultName): string
    {
        $safeSlug = rawurlencode($slug);
        $safeDefaultName = htmlspecialchars($defaultName, ENT_QUOTES);
        $defaultRating = 5;
        $ratingControls = '';
        for ($value = 1; $value <= 5; $value++) {
            $isActive = $value <= $defaultRating;
            $ratingControls .= '<button type="button" class="product-review-rating__star' . ($isActive ? ' is-active' : '') . '" data-rating-value="' . $value . '" aria-label="' . $value . ' stele" aria-pressed="' . ($isActive ? 'true' : 'false') . '">★</button>';
        }
        return '<form method="post" action="/produs/' . $safeSlug . '/review#product-reviews" class="product-review-form">'
            . '<h4>Lasă un review</h4>'
            . \App\Support\Dev::marcaj('bv:recenzie-capcana') . \App\Support\ReviewGuard::campuriFormular() . \App\Support\Dev::marcaj('bv:recenzie-capcana', true)
            . '<div class="field"><label>Nume</label><input type="text" name="review_name" required value="' . $safeDefaultName . '"></div>'
            . '<div class="field"><label>Rating</label><div class="product-review-rating" data-review-rating="1"><input type="hidden" name="review_rating" value="' . $defaultRating . '" data-review-rating-input="1">' . $ratingControls . '</div></div>'
            . '<div class="field"><label>Review</label><textarea name="review_text" rows="4" required></textarea></div>'
            . '<button class="btn" type="submit">Trimite review</button>'
            . '</form>';
    }

    private function buildReviewSectionHtml(
        string $averageLabel,
        int $count,
        string $starsHtml,
        string $listHtml,
        string $formHtml,
        bool $insideTabs = true
    ): string
    {
        $summaryText = htmlspecialchars($averageLabel, ENT_QUOTES) . ' din 5 · ' . (int) $count . ' review-uri';
        $headClass = $insideTabs ? 'product-reviews-head product-reviews-head--inside' : 'product-reviews-head';
        $label = $insideTabs ? '<span class="product-reviews-head__label">Recenzii</span>' : '';
        $headHtml = '<div class="' . $headClass . '"><div class="product-reviews-head__inline">' . $label . $starsHtml . '<p>' . $summaryText . '</p></div></div>';
        return '<section id="product-reviews" class="product-reviews">'
            . $headHtml
            . $listHtml
            . $formHtml
            . '</section>';
    }

    private function buildProductTabsSectionHtml(
        array $extraFields,
        string $reviewsListHtml,
        string $reviewFormHtml,
        int $reviewsCount,
        string $reviewsAverageLabel,
        string $reviewsStarsHtml,
        array $similarProducts = [],
        bool $faraRecenzii = false
    ): string
    {
        $tabs = [];
        $panes = [];
        foreach ($extraFields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $key = trim((string) ($field['key'] ?? ''));
            if ($key === '') {
                continue;
            }
            // WP-19 (C14d): o imagine se pune prin token în șablon, nu ca tab de text; un câmp legat de șablon își are
            // locul lui în șablon.
            if (strtolower(trim((string) ($field['type'] ?? ''))) === 'image' || !empty($field['template_only'])) {
                continue;
            }
            $label = trim((string) ($field['name'] ?? ''));
            if ($label === '') {
                $label = 'Detalii';
            }
            $rawValue = (string) ($field['value'] ?? '');
            $value = trim($rawValue);
            if ($value === '') {
                continue;
            }
            $fieldType = strtolower(trim((string) ($field['type'] ?? 'text')));
            $isHtmlField = $fieldType === 'html';
            $safeKey = preg_replace('/[^a-z0-9_-]+/i', '-', strtolower($key)) ?: 'field-' . count($tabs);
            $tabs[] = [
                'id' => 'field-' . $safeKey,
                'label' => $label,
                'anchor' => $safeKey,
            ];
            $panes[] = [
                'id' => 'field-' . $safeKey,
                'title' => $label,
                'label' => $label,
                'content_html' => $isHtmlField
                    ? $rawValue
                    : '<p>' . nl2br(htmlspecialchars($value, ENT_QUOTES)) . '</p>',
            ];
        }

        $reviewsSummaryText = htmlspecialchars($reviewsAverageLabel, ENT_QUOTES)
            . ' din 5 · '
            . (int) $reviewsCount
            . ' review-uri';
        // Taburile de recenzii sunt ale pluginului „Recenzii produse”; „Lasă o
        // recenzie” doar cât pluginul e pornit. Niciunul la un pachet fără recenzii în public (RecenziiPachete).
        $cuRecenzii = \App\Support\Plugins::vizibil('recenzii') && !$faraRecenzii;
        $cuRecenzieNoua = \App\Support\Plugins::permiteInceput('recenzii') && !$faraRecenzii;
        if ($cuRecenzii) {
            $tabs[] = [
                'id' => 'reviews',
                'label' => 'Recenzii',
                'label_html' => '<span class="product-tabs__reviews-title">Recenzii</span>',
                'anchor' => 'recenzii',
            ];
        }
        if ($cuRecenzieNoua) {
            $tabs[] = [
                'id' => 'write-review',
                'label' => 'Lasă o recenzie',
                'label_html' => '<span class="product-tabs__reviews-title">Lasă o recenzie</span>',
            ];
        }
        if ($cuRecenzii) {
            $panes[] = [
                'id' => 'reviews',
                'title' => 'Recenzii',
                'hide_title' => true,
                'content_html' => '<section id="product-reviews" class="product-reviews">'
                    . '<div class="product-reviews-head product-reviews-head--inside">'
                    . '<div class="product-reviews-head__inline">'
                    . $reviewsStarsHtml
                    . '<p>' . $reviewsSummaryText . '</p>'
                    . '</div>'
                    . '</div>'
                    . ($reviewsListHtml !== '' ? $reviewsListHtml : '<p class="product-reviews-empty">Nu există review-uri încă.</p>')
                    . '</section>',
            ];
        }
        if ($cuRecenzieNoua) {
            $panes[] = [
                'id' => 'write-review',
                'title' => 'Lasă o recenzie',
                'hide_title' => true,
                'content_html' => '<section id="product-review-form" class="product-reviews product-reviews--write">'
                    . '<div class="product-reviews-head product-reviews-head--inside">'
                    . '<div class="product-reviews-head__inline">'
                    . '<span class="product-reviews-head__label">Scrie o recenzie</span>'
                    . '<p>Spune-ne experiența ta cu acest produs.</p>'
                    . '</div>'
                    . '</div>'
                    . ($reviewFormHtml !== '' ? $reviewFormHtml : '<p class="product-reviews-empty">Formular indisponibil.</p>')
                    . '</section>',
            ];
        }

        if ($tabs === [] || $panes === []) {
            return '';
        }

        $tabsHtml = [];
        foreach ($tabs as $index => $tab) {
            $labelHtml = isset($tab['label_html'])
                ? (string) $tab['label_html']
                : htmlspecialchars((string) ($tab['label'] ?? ''), ENT_QUOTES);
            $anchorAttr = isset($tab['anchor']) && (string) $tab['anchor'] !== ''
                ? ' data-anchor="' . htmlspecialchars((string) $tab['anchor'], ENT_QUOTES) . '"'
                : '';
            $tabsHtml[] = '<button type="button" class="product-tabs__tab' . ($index === 0 ? ' is-active' : '') . '" data-tab="' . htmlspecialchars((string) $tab['id'], ENT_QUOTES) . '"' . $anchorAttr . '>'
                . $labelHtml
                . '</button>';
        }

        $panesHtml = [];
        foreach ($panes as $index => $pane) {
            $panesHtml[] = '<article class="product-tabs__pane' . ($index === 0 ? ' is-active' : '') . '" data-pane="' . htmlspecialchars((string) $pane['id'], ENT_QUOTES) . '">'
                . (!((bool) ($pane['hide_title'] ?? false))
                    ? '<h3>' . htmlspecialchars((string) ($pane['label'] ?? $pane['title']), ENT_QUOTES) . '</h3>'
                    : '')
                . (string) $pane['content_html']
                . '</article>';
        }

        return '<section class="product-tabs" data-tabs-root="1">'
            . '<div class="product-tabs__nav" data-tabs-nav="1">' . implode('', $tabsHtml) . '</div>'
            . '<div class="product-tabs__content">' . implode('', $panesHtml) . '</div>'
            . '</section>';
    }

    /**
     * Pagina 404 a magazinului, cu design, căutare și câteva produse.
     * Înlocuiește pagina albă pe care o vedea clientul venit pe un link vechi.
     */
    private function renderPagina404(string $titlu, string $mesaj, ?PDO $db = null): void
    {
        http_response_code(404);
        $sugestii = [];
        // Fără catalog pe site, nici produse sugerate.
        if ($db instanceof PDO && \App\Support\Plugins::vizibil('catalog')) {
            try {
                $sugestii = $db->query(
                    'SELECT slug, name FROM products
                     WHERE deleted_at IS NULL AND is_active = 1 AND slug <> ""
                     ORDER BY created_at DESC LIMIT 4'
                )->fetchAll() ?: [];
            } catch (Throwable) {
                $sugestii = [];
            }
        }
        View::render('site/not-found', [
            'titlu404' => $titlu,
            'mesaj404' => $mesaj,
            'produseSugerate' => $sugestii,
            'title' => $titlu,
        ]);
    }

    /**
     * Forma „de comparat" a unui slug: fără diacritice, doar litere și cifre.
     * „Kit-Vacanță_2024" și „kit vacanta 2024" ajung la același rezultat.
     * Cu slug-urile Unicode (WpCompat::slugUnicode) literele altor alfabete rămân: două slug-uri grecești diferite nu mai
     * ajung amândouă la „” (sau doar la cifrele lor). Azi slug-urile Unicode sunt doar ale site-urilor cu wp-compat.json, pe
     * care potrivirea aproximativă (singurul apelant) e oprită de tot; ramura e pentru site-urile cu limbi (slugUnicode o va
     * porni și fără wp-compat.json), iar tools/dev/test-wp-compat.php (A) o verifică direct.
     */
    private function slugComparabil(string $value): string
    {
        $value = mb_strtolower(trim(rawurldecode($value)));
        $inlocuiri = [
            'ă' => 'a', 'â' => 'a', 'á' => 'a', 'à' => 'a', 'ä' => 'a',
            'î' => 'i', 'í' => 'i', 'ì' => 'i',
            'ș' => 's', 'ş' => 's', 'š' => 's',
            'ț' => 't', 'ţ' => 't',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
            'ç' => 'c', 'ñ' => 'n', 'ß' => 'ss',
        ];
        $value = strtr($value, $inlocuiri);
        if (\App\Support\WpCompat::slugUnicode()) {
            return (string) preg_replace('/[^\p{L}\p{N}]/u', '', $value);
        }
        return (string) preg_replace('/[^a-z0-9]/', '', $value);
    }

    /**
     * Produsul potrivit pentru un slug care nu s-a găsit exact — pentru
     * linkurile rămase din site-ul vechi, din Google sau din bookmark-uri.
     * Întoarce produsul doar dacă potrivirea e lipsită de ambiguitate.
     *
     * @return array<string, mixed>|null
     */
    private function gasesteProdusDupaSlugAproximativ(?PDO $db, string $slug): ?array
    {
        $cautat = $this->slugComparabil($slug);
        if (!$db instanceof PDO || $cautat === '' || strlen($cautat) < 4) {
            return null;
        }

        try {
            $randuri = $db->query(
                'SELECT id, slug, name FROM products WHERE deleted_at IS NULL AND is_active = 1'
            )->fetchAll() ?: [];
        } catch (Throwable) {
            return null;
        }

        $potriviriExacte = [];
        $potriviriPartiale = [];
        foreach ($randuri as $rand) {
            $slugProdus = $this->slugComparabil((string) ($rand['slug'] ?? ''));
            $numeProdus = $this->slugComparabil((string) ($rand['name'] ?? ''));
            if ($slugProdus === '' && $numeProdus === '') {
                continue;
            }
            if ($slugProdus === $cautat || $numeProdus === $cautat) {
                $potriviriExacte[] = $rand;
                continue;
            }
            // Linkuri vechi cu sufixe/prefixe („...-2", „produs-...").
            $contineSlug = $slugProdus !== '' && (str_contains($slugProdus, $cautat) || str_contains($cautat, $slugProdus));
            $contineNume = $numeProdus !== '' && (str_contains($numeProdus, $cautat) || str_contains($cautat, $numeProdus));
            if ($contineSlug || $contineNume) {
                $potriviriPartiale[] = $rand;
            }
        }

        if (count($potriviriExacte) === 1) {
            return $potriviriExacte[0];
        }
        if ($potriviriExacte !== []) {
            // Mai multe potriviri exacte = date duble; nu ghicim.
            return null;
        }
        if (count($potriviriPartiale) === 1) {
            return $potriviriPartiale[0];
        }
        // „harmony" se potrivește și cu „cmo-harmony", și cu „cmo-harmony-xl".
        // Alegem produsul cu numele cel mai apropiat ca lungime — pentru un
        // link scurt, produsul de bază, nu varianta cu sufix. Dacă două
        // produse sunt la fel de apropiate, rămâne 404 (nu ghicim).
        if ($potriviriPartiale !== []) {
            $celMaiApropiat = null;
            $diferentaMinima = PHP_INT_MAX;
            $laEgalitate = 0;
            foreach ($potriviriPartiale as $candidat) {
                $lungimeSlug = strlen($this->slugComparabil((string) ($candidat['slug'] ?? '')));
                $diferenta = abs($lungimeSlug - strlen($cautat));
                if ($diferenta < $diferentaMinima) {
                    $diferentaMinima = $diferenta;
                    $celMaiApropiat = $candidat;
                    $laEgalitate = 1;
                } elseif ($diferenta === $diferentaMinima) {
                    $laEgalitate++;
                }
            }
            if ($laEgalitate === 1 && $celMaiApropiat !== null) {
                return $celMaiApropiat;
            }
        }
        return null;
    }

    private function buildSimilarProductsForSite(array $products, array $currentProduct): array
    {
        // A14: 4–8 produse din aceeași categorie, scrise și în HTML (vezi
        // App\Support\ProduseSimilare); fără baza de date sau cu
        // SEO_PRODUSE_SIMILARE=0 rămâne secțiunea de dinainte (doar alegerea din admin).
        if (\App\Support\ProduseSimilare::activ()) {
            $alese = $this->produseSimilareDinCategorie($products, $currentProduct);
            if ($alese !== null) {
                return $alese;
            }
        }
        $items = [];
        $currentId = (int) ($currentProduct['id'] ?? 0);
        $selectedIds = $this->produseSimilareAleseInAdmin($currentProduct);

        $itemById = [];
        foreach ($products as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $item = $this->elementProdusSimilar($candidate);
            if ($item === null || $item['id'] === $currentId) {
                continue;
            }
            $id = $item['id'];
            $items[] = $item;
            $itemById[$id] = $item;
            if (count($items) >= 40) {
                break;
            }
        }

        $similarIds = array_values(array_filter(
            array_map('intval', array_keys($itemById)),
            static fn (int $id): bool => $id > 0
        ));
        if ($similarIds !== []) {
            $reviewMap = $this->loadShopCatalogReviewMap($this->db(), $similarIds);
            foreach ($itemById as $id => &$item) {
                if (!is_array($item)) {
                    continue;
                }
                $stats = $reviewMap[(int) $id] ?? null;
                if (!is_array($stats)) {
                    continue;
                }
                $item['reviews_count'] = max(0, (int) ($stats['count'] ?? 0));
                $item['reviews_average'] = max(0.0, min(5.0, (float) ($stats['average'] ?? 0.0)));
            }
            unset($item);
        }

        if ($selectedIds === []) {
            // Show only manually selected similar products from admin.
            return [];
        }

        $ordered = [];
        foreach ($selectedIds as $id) {
            if (!isset($itemById[$id])) {
                continue;
            }
            $ordered[] = $itemById[$id];
        }
        return array_slice($ordered, 0, 24);
    }

    /**
     * Produsele alese în admin pentru un produs (similar_products_json), în
     * ordinea lor, fără duplicate și fără produsul însuși; cel mult 12.
     *
     * @return list<int>
     */
    private function produseSimilareAleseInAdmin(array $currentProduct): array
    {
        $currentId = (int) ($currentProduct['id'] ?? 0);
        $selectedIds = [];
        $rawSelected = $currentProduct['similar_products_json'] ?? [];
        if (is_string($rawSelected) && trim($rawSelected) !== '') {
            $decoded = json_decode($rawSelected, true);
            $rawSelected = is_array($decoded) ? $decoded : [];
        }
        if (is_array($rawSelected)) {
            foreach ($rawSelected as $value) {
                $id = (int) $value;
                if ($id <= 0 || $id === $currentId || in_array($id, $selectedIds, true)) {
                    continue;
                }
                $selectedIds[] = $id;
                if (count($selectedIds) >= 12) {
                    break;
                }
            }
        }
        return $selectedIds;
    }

    /**
     * A14: produsele similare din aceeași categorie (regula e în
     * App\Support\ProduseSimilare::ordine). Doar produse active și nesterse.
     * Null dacă baza nu răspunde: atunci rămâne secțiunea de dinainte.
     *
     * @return list<array<string, mixed>>|null
     */
    private function produseSimilareDinCategorie(array $products, array $currentProduct): ?array
    {
        $db = $this->db();
        if (!$db instanceof PDO) {
            return null;
        }
        $meta = [];
        try {
            foreach ($db->query('SELECT id, category_id, is_active FROM products WHERE deleted_at IS NULL')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rand) {
                $meta[(int) $rand['id']] = [(int) ($rand['category_id'] ?? 0), (int) ($rand['is_active'] ?? 1) === 1];
            }
        } catch (Throwable) {
            return null;
        }
        $currentId = (int) ($currentProduct['id'] ?? 0);
        $candidati = [];
        $elemente = [];
        foreach ($products as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            if (!isset($candidate['base_price'])) {
                $candidate = $this->normalizeProduct($candidate);
            }
            $item = $this->elementProdusSimilar($candidate);
            if ($item === null) {
                continue;
            }
            $id = $item['id'];
            if ($id === $currentId || !isset($meta[$id]) || !$meta[$id][1]) {
                continue;
            }
            $candidati[$id] = [
                'categorie_id' => $meta[$id][0],
                'categorie' => (string) ($candidate['category'] ?? ''),
                'disponibil' => $item['out_of_stock'] !== 1,
                // Cu ofertă de ales (lot cu dată de expirare): butonul din card n-o poate alege.
                'alegere' => \App\Support\BbdOferte::cereAlegere($candidate),
            ];
            $elemente[$id] = $item;
        }
        $ids = \App\Support\ProduseSimilare::ordine(
            $currentId,
            [
                'categorie_id' => (int) ($currentProduct['category_id'] ?? ($meta[$currentId][0] ?? 0)),
                'categorie' => (string) ($currentProduct['category'] ?? ''),
            ],
            $this->produseSimilareAleseInAdmin($currentProduct),
            $candidati
        );
        if ($ids === []) {
            return [];
        }
        $reviewMap = $this->loadShopCatalogReviewMap($db, $ids);
        $ordonate = [];
        foreach ($ids as $id) {
            $item = $elemente[$id];
            $stats = $reviewMap[$id] ?? null;
            if (is_array($stats)) {
                $item['reviews_count'] = max(0, (int) ($stats['count'] ?? 0));
                $item['reviews_average'] = max(0.0, min(5.0, (float) ($stats['average'] ?? 0.0)));
            }
            // Pozele mari refăcute (A8) se afișează din fișierul nou, mai mic.
            $item['image_url'] = \App\Support\PozeOptimizate::src((string) $item['image_url']);
            $ordonate[] = $this->produsSimilarFaraPluginuriOprite($item);
        }
        return $ordonate;
    }

    /**
     * Pluginul pachete_produse, {{product_bundles_section}}: pachetele active care conțin produsul și care se pot cumpăra acum
     * (stocul fiecăruia după bifa lui „Stoc din produsele componente”, altfel stocul lui sau cel din ERP: ErpStock pe lista
     * produselor), ca elementele cardurilor produselor similare, de la cel mai ieftin, cel mult
     * PacheteProduse::MAX_PACHETE_PRODUS. Fără plugin sau fără pachete: [].
     *
     * @param list<array<string, mixed>> $products produsele paginii (loadProducts: normalizate, cu stocul pus)
     * @return list<array<string, mixed>>
     */
    private function pacheteProdusului(?PDO $db, array $products, array $product): array
    {
        $ids = array_flip(\App\Support\PacheteProduse::idPacheteCareContin($db, (int) ($product['id'] ?? 0)));
        if ($ids === []) {
            return [];
        }
        $carduri = [];
        foreach ($products as $candidat) {
            if (!is_array($candidat) || !isset($ids[(int) ($candidat['id'] ?? 0)])) {
                continue;
            }
            $card = $this->elementProdusSimilar($candidat);
            if ($card === null || (int) $card['out_of_stock'] === 1) {
                continue;
            }
            $card['image_url'] = \App\Support\PozeOptimizate::src((string) $card['image_url']);
            $carduri[] = $card;
        }
        usort($carduri, static fn (array $a, array $b): int => [(float) $a['price'], $a['id']] <=> [(float) $b['price'], $b['id']]);

        return array_slice($carduri, 0, \App\Support\PacheteProduse::MAX_PACHETE_PRODUS);
    }

    /**
     * Elementul unui produs pentru caruselul „Produse similare” (datele din care
     * JavaScript-ul desenează cardul), sau null dacă produsul n-are id, nume sau adresă.
     */
    private function elementProdusSimilar(array $candidate): ?array
    {
        // Products from loadProducts() are already normalized. Re-normalizing would
        // recompute base_price from the already-discounted price, collapsing
        // base_price to price and hiding the discount badge + old price.
        if (!isset($candidate['base_price'])) {
            $candidate = $this->normalizeProduct($candidate);
        }
        $id = (int) ($candidate['id'] ?? 0);
        $name = trim((string) ($candidate['name'] ?? ''));
        $slug = trim((string) ($candidate['slug'] ?? ''));
        if ($id <= 0 || $name === '' || $slug === '') {
            return null;
        }
        $currentPrice = (float) ($candidate['price'] ?? 0);
        $regularPrice = (float) ($candidate['base_price'] ?? $currentPrice);
        // Use the normalized has_sale_price (accounts for scheduled sale periods),
        // not just the raw sale_price field — otherwise a period-based discount shows
        // the reduced price but no discount badge.
        $hasSalePrice = (bool) ($candidate['has_sale_price'] ?? false)
            && $regularPrice > $currentPrice
            && $currentPrice > 0;
        $item = [
            'id' => $id,
            'name' => $name,
            'slug' => $slug,
            'url' => '/produs/' . rawurlencode($slug),
            'category' => (string) (($candidate['category_name'] ?? $candidate['category']) ?? ''),
            'image_url' => (string) ($candidate['image_url'] ?? '/assets/img/product-placeholder.svg'),
            'price' => $currentPrice,
            'regular_price' => $regularPrice,
            'has_sale_price' => $hasSalePrice ? 1 : 0,
            'discount_badge_mode' => (string) ($candidate['discount_badge_mode'] ?? 'percent') === 'value' ? 'value' : 'percent',
            'discount_value_label' => $hasSalePrice ? rtrim(rtrim(number_format($regularPrice - $currentPrice, 2, '.', ''), '0'), '.') : '',
            'price_label' => number_format($currentPrice, 2) . ' lei',
            'regular_price_label' => $hasSalePrice ? number_format($regularPrice, 2) . ' lei' : '',
            'short_description' => (string) ($candidate['short_description'] ?? ''),
            'reviews_count' => max(0, (int) ($candidate['reviews_count'] ?? 0)),
            'reviews_average' => max(0.0, min(5.0, (float) ($candidate['reviews_average'] ?? 0))),
            // Precomanda nu e „epuizat": marfa vine, doar mai târziu. Fără
            // asta, produsul bifat apărea fără buton și în carusel.
            'preorder' => \App\Support\Precomanda::estePrecomanda($candidate) ? 1 : 0,
            'out_of_stock' => (int) ($candidate['out_of_stock'] ?? 0) === 1
                && !\App\Support\Precomanda::estePrecomanda($candidate) ? 1 : 0,
        ];
        return $this->produsSimilarFaraPluginuriOprite($item);
    }

    /**
     * Catalog fără magazin (de prezentare): în pagină nu ajunge niciun preț;
     * fără recenzii, nici numărul și media lor.
     */
    private function produsSimilarFaraPluginuriOprite(array $item): array
    {
        if (!\App\Support\Plugins::vizibil('magazin')) {
            $item = array_merge($item, ['price' => 0.0, 'regular_price' => 0.0, 'has_sale_price' => 0,
                'discount_value_label' => '', 'price_label' => '', 'regular_price_label' => '']);
        }
        if (!\App\Support\Plugins::vizibil('recenzii')) {
            $item = array_merge($item, ['reviews_count' => 0, 'reviews_average' => 0.0]);
        } elseif (\App\Support\RecenziiPachete::ascuns((int) ($item['id'] ?? 0))) {
            // Un pachet fără recenzii în public: cardul fără stele (și în JavaScript, după `fara_recenzii`).
            $item = array_merge($item, ['reviews_count' => 0, 'reviews_average' => 0.0, 'fara_recenzii' => 1]);
        }
        return $item;
    }

    private function buildSimilarProductsSectionHtml(array $similarProducts, array $settings = []): string
    {
        if ($similarProducts === []) {
            return '';
        }
        // Pluginul campanii: produsele din campania activă primesc textul insignei (fără campanie, lista e aceeași).
        $similarProducts = \App\Support\Campanii::cuInsigne(array_values($similarProducts));
        $json = (string) json_encode(
            array_values($similarProducts),
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG
            | JSON_HEX_AMP
            | JSON_HEX_APOS
            | JSON_HEX_QUOT
        );
        return '<section class="similar-products" data-similar-products="1">'
            . '<div class="similar-products__head"><h3>Produse similare</h3></div>'
            . '<div class="similar-products__carousel">'
            . '<button type="button" class="similar-products__nav" data-action="prev" aria-label="Produse anterioare">‹</button>'
            // A14: cardurile sunt și în HTML (linkuri reale); JavaScript-ul le rearanjează ca înainte.
            . '<div class="similar-products__viewport"><div class="similar-products__track" data-similar-track="1">'
            . (\App\Support\ProduseSimilare::activ() ? \App\Support\ProduseSimilare::cardurileHtml(array_values($similarProducts),
                (string) ($settings['catalog_descriere_implicita'] ?? '')) : '')
            . '</div></div>'
            . '<button type="button" class="similar-products__nav" data-action="next" aria-label="Produse următoare">›</button>'
            . '</div>'
            . '<div class="similar-products__dots" data-similar-dots="1" aria-label="Paginare produse similare"></div>'
            . '<script type="application/json" class="similar-products__data">' . $json . '</script>'
            . '</section>';
    }

    private function fanCredentialsFromSettings(array $settings): ?array
    {
        $clientId = (int) ($settings['fan_client_id'] ?? 0);
        $username = trim((string) ($settings['fan_api_username'] ?? ''));
        $password = trim((string) ($settings['fan_api_password'] ?? ''));
        if ($clientId <= 0 || $username === '' || $password === '') {
            return null;
        }

        return [
            'client_id' => $clientId,
            'username' => $username,
            'password' => $password,
        ];
    }

    private function autoGenerateFanAwbForPaidOrder(PDO $db, string $orderNumber, int $orderId): void
    {
        $settings = Settings::all($db);
        // AWB-ul automat e al pluginului „Livrare FAN Courier” (și când se oprește:
        // termină comenzile în curs).
        if ((string) ($settings['fan_awb_auto'] ?? '0') !== '1' || !\App\Support\Plugins::vizibil('livrare_fan')) {
            return;
        }

        $credentials = $this->fanCredentialsFromSettings($settings);
        if ($credentials === null) {
            return;
        }

        // `paid_amount` și `fan_locker_id` se adaugă prin migrare, nu sunt în
        // schema de bază: fără asigurarea lor, interogarea de mai jos crapă.
        \App\Support\ErpSync::ensureSchema($db);
        CheckoutCalculator::ensureOrderShippingSchema($db);

        $order = $this->loadOrderForFanAwb($db, $orderNumber, $orderId);
        if (!is_array($order)) {
            return;
        }

        if (trim((string) ($order['fan_awb'] ?? '')) !== '') {
            return;
        }

        // Emiterea automată nu știe de lockere: ar trimite coletul la adresa de
        // acasă a clientului, pe serviciul de livrare la adresă. Comenzile la
        // FANbox rămân pe butonul din administrare, care le duce unde trebuie.
        if ((int) ($order['fan_locker_id'] ?? 0) > 0) {
            return;
        }
        // Ridicarea de la sediu nu pleacă la curier, pe niciun drum (portul 807058e).
        if (\App\Support\RidicarePersonala::esteComandaId($db, (int) ($order['id'] ?? 0))) {
            return;
        }

        $payload = $this->buildFanShipmentPayloadFromOrder($order, $settings, $credentials['client_id']);

        try {
            $result = FanCourierGateway::createInternalAwb($credentials, $payload);
            $awb = trim((string) ($result['awb'] ?? ''));
            if ($awb === '') {
                return;
            }

            $stmt = $db->prepare(
                'UPDATE orders
                 SET fan_awb = :fan_awb,
                     fan_tracking_url = :fan_tracking_url,
                     fan_tracking_status = :fan_tracking_status,
                     fan_tracking_synced_at = NOW()
                 WHERE id = :id AND deleted_at IS NULL'
            );
            $stmt->execute([
                'fan_awb' => $awb,
                'fan_tracking_url' => FanCourierGateway::trackingUrl($awb),
                'fan_tracking_status' => 'AWB generat automat (plata confirmata)',
                'id' => (int) $order['id'],
            ]);

            EmailAutomation::sendOrderTemplateById($db, $settings, (int) $order['id'], 'shipped');
        } catch (RuntimeException) {
            // Avoid failing webhook response when FAN API is unavailable.
        }
    }

    private function loadOrderForFanAwb(PDO $db, string $orderNumber, int $orderId): ?array
    {
        if ($orderNumber === '' && $orderId <= 0) {
            return null;
        }

        if ($orderNumber !== '') {
            $stmt = $db->prepare(
                'SELECT id, order_number, payment_method, payment_status, paid_amount,
                        total, fan_awb, fan_locker_id,
                        billing_first_name, billing_last_name, billing_phone, billing_email,
                        billing_address_line1, billing_city, billing_county, billing_postcode,
                        shipping_same_as_billing, shipping_first_name, shipping_last_name, shipping_phone,
                        shipping_address_line1, shipping_city, shipping_county, shipping_postcode
                 FROM orders
                 WHERE order_number = :order_number AND deleted_at IS NULL
                 LIMIT 1'
            );
            $stmt->execute(['order_number' => $orderNumber]);
        } else {
            $stmt = $db->prepare(
                'SELECT id, order_number, payment_method, payment_status, paid_amount,
                        total, fan_awb, fan_locker_id,
                        billing_first_name, billing_last_name, billing_phone, billing_email,
                        billing_address_line1, billing_city, billing_county, billing_postcode,
                        shipping_same_as_billing, shipping_first_name, shipping_last_name, shipping_phone,
                        shipping_address_line1, shipping_city, shipping_county, shipping_postcode
                 FROM orders
                 WHERE id = :id AND deleted_at IS NULL
                 LIMIT 1'
            );
            $stmt->execute(['id' => $orderId]);
        }

        $order = $stmt->fetch() ?: null;
        if (!is_array($order)) {
            return null;
        }

        $itemsStmt = $db->prepare(
            'SELECT oi.quantity, p.weight_grams
             FROM order_items oi
             LEFT JOIN products p ON p.id = oi.product_id
             WHERE oi.order_id = :order_id'
        );
        $itemsStmt->execute(['order_id' => (int) $order['id']]);
        $order['items'] = $itemsStmt->fetchAll();

        return $order;
    }

    private function buildFanShipmentPayloadFromOrder(array $order, array $settings, int $clientId): array
    {
        $service = trim((string) ($settings['fan_service_type'] ?? 'Standard'));
        if ($service === '') {
            $service = 'Standard';
        }
        $shippingPayer = trim((string) ($settings['fan_shipping_payer'] ?? 'recipient'));
        if (!in_array($shippingPayer, ['recipient', 'sender', 'third_party'], true)) {
            $shippingPayer = 'recipient';
        }
        $shipmentType = trim((string) ($settings['fan_shipment_type'] ?? 'parcel'));
        if (!in_array($shipmentType, ['parcel', 'envelope'], true)) {
            $shipmentType = 'parcel';
        }
        $parcelCount = $shipmentType === 'parcel' ? max(1, (int) ($settings['fan_parcel_count'] ?? 1)) : 0;
        $envelopeCount = $shipmentType === 'envelope' ? max(1, (int) ($settings['fan_envelope_count'] ?? 1)) : 0;
        $codPayer = trim((string) ($settings['fan_cod_payer'] ?? 'sender'));
        if (!in_array($codPayer, ['recipient', 'sender'], true)) {
            $codPayer = 'sender';
        }

        $defaultWeight = (float) ($settings['fan_default_weight_kg'] ?? 1);
        if ($defaultWeight <= 0) {
            $defaultWeight = 1;
        }

        $weight = $this->orderWeightKgFromItems((array) ($order['items'] ?? []), $defaultWeight);
        if ($shipmentType === 'parcel') {
            $parcelCount = $this->fanNumarColete($weight, $parcelCount, $settings);
        }
        $dimensions = $this->fanDimensionsFromSettings($settings);

        // AWB-ul se emite către adresa de LIVRARE dacă aceasta diferă de facturare.
        $sameAsBilling = (int) ($order['shipping_same_as_billing'] ?? 1) === 1;
        $shipStreet = trim((string) ($order['shipping_address_line1'] ?? ''));
        $useShipping = !$sameAsBilling && $shipStreet !== '';

        if ($useShipping) {
            $recipientName = trim((string) ($order['shipping_first_name'] ?? '') . ' ' . (string) ($order['shipping_last_name'] ?? ''));
            if ($recipientName === '') {
                $recipientName = trim((string) ($order['billing_first_name'] ?? '') . ' ' . (string) ($order['billing_last_name'] ?? ''));
            }
            $recipientPhone = trim((string) ($order['shipping_phone'] ?? '')) !== ''
                ? trim((string) ($order['shipping_phone'] ?? ''))
                : trim((string) ($order['billing_phone'] ?? ''));
            $recipientCounty = trim((string) ($order['shipping_county'] ?? ''));
            $recipientLocality = trim((string) ($order['shipping_city'] ?? ''));
            $recipientStreet = $shipStreet;
            $recipientZip = trim((string) ($order['shipping_postcode'] ?? ''));
        } else {
            $recipientName = trim((string) ($order['billing_first_name'] ?? '') . ' ' . (string) ($order['billing_last_name'] ?? ''));
            $recipientPhone = trim((string) ($order['billing_phone'] ?? ''));
            $recipientCounty = trim((string) ($order['billing_county'] ?? ''));
            $recipientLocality = trim((string) ($order['billing_city'] ?? ''));
            $recipientStreet = trim((string) ($order['billing_address_line1'] ?? ''));
            $recipientZip = trim((string) ($order['billing_postcode'] ?? ''));
        }
        $recipientEmail = trim((string) ($order['billing_email'] ?? ''));

        // Rambursul e ce a MAI RĂMAS de încasat, nu totalul: o comandă cu plata
        // la livrare poate fi achitată între timp printr-un link de plată, iar
        // cu totalul pus orbește curierul ar încasa banii a doua oară.
        $cod = 0.0;
        if ((string) ($order['payment_method'] ?? '') === 'cod') {
            $totalComanda = round((float) ($order['total'] ?? 0), 2);
            if (strtolower((string) ($order['payment_status'] ?? '')) === 'paid') {
                $incasat = $order['paid_amount'] ?? null;
                $incasat = ($incasat === null || $incasat === '')
                    ? $totalComanda
                    : round((float) $incasat, 2);
                $cod = max(0.0, round($totalComanda - $incasat, 2));
            } else {
                $cod = $totalComanda;
            }
        }

        // Coletul cu ramburs merge pe serviciul de „Cont Colector": doar pe el
        // FAN virează încasarea în contul din setări.
        if ($cod > 0) {
            $serviciuRamburs = trim((string) ($settings['fan_service_type_ramburs'] ?? ''));
            if ($serviciuRamburs !== '') {
                $service = $serviciuRamburs;
            }
        }

        // Contul în care FAN virează rambursul. Trimis gol, FAN alege singur cum
        // întoarce banii și îi poate aduce cash, prin curier.
        $codBank = $cod > 0 ? trim((string) ($settings['fan_cod_bank'] ?? '')) : '';
        $codIban = $cod > 0
            ? strtoupper(preg_replace('/\s+/', '', trim((string) ($settings['fan_cod_iban'] ?? ''))) ?? '')
            : '';

        $db = $this->db();
        $resolvedRecipient = $this->resolveFanAddressForApi(
            $db instanceof PDO ? $db : null,
            $recipientCounty,
            $recipientLocality
        );

        $declaredValueMode = trim((string) ($settings['fan_declared_value_mode'] ?? 'order_total'));
        $shipment = [
            'info' => [
                'service' => $service,
                'bank' => $codBank,
                'bankAccount' => $codIban,
                'packages' => [
                    'parcel' => $parcelCount,
                    'envelope' => $envelopeCount,
                ],
                'weight' => $weight,
                'cod' => $cod > 0 ? round($cod, 2) : 0,
                'payment' => $shippingPayer,
                'refund' => null,
                'returnPayment' => $cod > 0 ? $codPayer : null,
                'observation' => 'Comanda ' . (string) ($order['order_number'] ?? ''),
                'content' => 'Comanda ' . (string) ($order['order_number'] ?? ''),
                'costCenter' => null,
                'options' => $this->fanOptionCodesFromSettings($settings),
            ],
            'recipient' => [
                'name' => $recipientName !== '' ? $recipientName : 'Client',
                'phone' => $recipientPhone,
                'email' => $recipientEmail,
                'address' => [
                    'county' => $resolvedRecipient['county'],
                    'locality' => $resolvedRecipient['locality'],
                    'street' => $recipientStreet,
                    // Adresa completă (inclusiv numărul) e deja în `street`; nu adăugăm un
                    // număr fictiv, altfel FAN tipărește un „Nr. 1" greșit pe AWB.
                    'streetNo' => '',
                    'zipCode' => $recipientZip,
                ],
            ],
        ];
        if ($declaredValueMode !== 'none') {
            $shipment['info']['declaredValue'] = $declaredValueMode === 'zero'
                ? 0.0
                : round((float) ($order['total'] ?? 0), 2);
        }
        if (($dimensions['length'] ?? 0) > 0 && ($dimensions['width'] ?? 0) > 0 && ($dimensions['height'] ?? 0) > 0) {
            $shipment['info']['dimensions'] = [
                'length' => (float) $dimensions['length'],
                'width' => (float) $dimensions['width'],
                'height' => (float) $dimensions['height'],
            ];
        }

        $senderName = trim((string) ($settings['fan_sender_name'] ?? ''));
        $senderPhone = trim((string) ($settings['fan_sender_phone'] ?? ''));
        $senderEmail = trim((string) ($settings['fan_sender_email'] ?? ''));
        // Gestiuni pe județe: expeditorul devine depozitul care deservește
        // județul clientului. Dacă ERP-ul nu răspunde sau județul nu e mapat,
        // rămâne expeditorul global.
        $senderOverride = \App\Support\ErpShipping::senderForCounty(
            $db instanceof PDO ? $db : null,
            $settings,
            $recipientCounty
        );
        if ($senderOverride !== null) {
            $settings = array_merge($settings, $senderOverride);
        }
        $senderCounty = trim((string) ($settings['fan_sender_county'] ?? ''));
        $senderLocality = trim((string) ($settings['fan_sender_locality'] ?? ''));
        $resolvedSender = $this->resolveFanAddressForApi(
            $db instanceof PDO ? $db : null,
            $senderCounty,
            $senderLocality
        );
        $senderCounty = $resolvedSender['county'];
        $senderLocality = $resolvedSender['locality'];
        $senderStreet = trim((string) ($settings['fan_sender_street'] ?? ''));
        $senderStreetNo = trim((string) ($settings['fan_sender_street_no'] ?? ''));
        $senderZipCode = trim((string) ($settings['fan_sender_zip_code'] ?? ''));

        if (
            $senderName !== ''
            && $senderPhone !== ''
            && $senderEmail !== ''
            && $senderCounty !== ''
            && $senderLocality !== ''
            && $senderStreet !== ''
        ) {
            $shipment['sender'] = [
                'name' => $senderName,
                'phone' => $senderPhone,
                'contactPerson' => $senderName,
                'email' => $senderEmail,
                'address' => [
                    'county' => $senderCounty,
                    'locality' => $senderLocality,
                    'street' => $senderStreet,
                    'streetNo' => $senderStreetNo !== '' ? $senderStreetNo : '1',
                    'zipCode' => $senderZipCode,
                ],
            ];
        }

        return [
            'clientId' => $clientId,
            'shipments' => [$shipment],
        ];
    }

    private function orderWeightKgFromItems(array $items, float $defaultWeight): float
    {
        $grams = 0;
        foreach ($items as $item) {
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $weight = max(0, (int) ($item['weight_grams'] ?? 0));
            $grams += ($quantity * $weight);
        }

        return $grams > 0 ? max(0.1, $grams / 1000) : $defaultWeight;
    }

    private function estimateShipmentWeightKg(array $summary, array $settings): float
    {
        $totalWeightKg = max(0, (float) ($summary['total_weight_kg'] ?? 0));
        $fallback = (float) ($settings['fan_default_weight_kg'] ?? 1);
        if ($fallback <= 0) {
            $fallback = 1;
        }

        return $totalWeightKg > 0 ? $totalWeightKg : $fallback;
    }

    /**
     * Câte colete pleacă pentru greutatea dată.
     *
     * FAN plafonează coletul (implicit 13 kg); ce trece peste înseamnă încă un
     * colet. Declarat greșit — un colet de 1 kg pentru o comandă de 20 —, FAN
     * recântărește la depozit și taxează diferența. Setarea din „Număr colete"
     * rămâne un minim: cine expediază mereu în două cutii nu-l pierde.
     */
    private function fanNumarColete(float $weightKg, int $configurat, array $settings): int
    {
        $maxim = (float) str_replace(',', '.', (string) ($settings['fan_kg_max_colet'] ?? '13'));
        if ($maxim <= 0 || $weightKg <= 0) {
            return max(1, $configurat);
        }
        return max(1, $configurat, (int) ceil($weightKg / $maxim));
    }

    private function fanDimensionsFromSettings(array $settings): array
    {
        $length = (float) ($settings['fan_parcel_length_cm'] ?? 0);
        $width = (float) ($settings['fan_parcel_width_cm'] ?? 0);
        $height = (float) ($settings['fan_parcel_height_cm'] ?? 0);

        return [
            'length' => $length > 0 ? $length : 0,
            'width' => $width > 0 ? $width : 0,
            'height' => $height > 0 ? $height : 0,
        ];
    }

    private function fanOptionCodesFromSettings(array $settings): array
    {
        $raw = trim((string) ($settings['fan_option_codes'] ?? ''));
        if ($raw === '') {
            return [];
        }
        $pieces = preg_split('/[\s,;]+/', mb_strtoupper($raw)) ?: [];
        $allowed = ['A', 'B', 'C', 'D', 'E', 'F', 'M', 'O', 'P', 'S', 'V', 'W', 'X', 'Y'];
        $codes = [];
        foreach ($pieces as $piece) {
            $code = trim((string) $piece);
            if ($code === '' || !in_array($code, $allowed, true)) {
                continue;
            }
            $codes[] = $code;
        }

        return array_values(array_unique($codes));
    }

    private function cachedSettings(?PDO $db): array
    {
        if ($this->cachedSettings !== []) {
            return $this->cachedSettings;
        }
        $this->cachedSettings = Settings::all($db);
        return $this->cachedSettings;
    }

    private function renderMannequinSection(?PDO $db, array $settings): string
    {
        // Manechinul e un plugin; fără el, secțiunea nici nu se mai calculează.
        if (!$db instanceof PDO || !\App\Support\Plugins::vizibil('manechin')) {
            return '';
        }
        if ((string) ($settings['mannequin_enabled'] ?? '1') !== '1') {
            return '';
        }

        $points = $this->decodeMannequinPoints((string) ($settings['mannequin_points_json'] ?? '[]'));
        if ($points === []) {
            return '';
        }

        $productMap = $this->loadMannequinProductMap($db);
        if ($productMap === []) {
            return '';
        }

        $normalizedPoints = [];
        foreach ($points as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $pointId = trim((string) ($entry['id'] ?? ''));
            if ($pointId === '') {
                continue;
            }
            $label = trim((string) ($entry['label'] ?? 'Punct'));
            $x = max(0, min(100, (float) ($entry['x'] ?? 50)));
            $y = max(0, min(100, (float) ($entry['y'] ?? 50)));
            $products = [];
            $rawIds = $entry['product_ids'] ?? [];
            if (is_array($rawIds)) {
                foreach ($rawIds as $value) {
                    $productId = (int) $value;
                    if ($productId <= 0 || !isset($productMap[$productId])) {
                        continue;
                    }
                    $products[] = $productMap[$productId];
                }
            }
            $normalizedPoints[] = [
                'id' => $pointId,
                'label' => $label,
                'x' => round($x, 2),
                'y' => round($y, 2),
                'products' => $products,
            ];
        }
        if ($normalizedPoints === []) {
            return '';
        }

        $payload = [
            'title' => trim((string) ($settings['mannequin_title'] ?? 'Recomandări pe zone')),
            'subtitle' => trim((string) ($settings['mannequin_subtitle'] ?? 'Alege un punct de pe manechin pentru a vedea produsele recomandate.')),
            'emptyText' => trim((string) ($settings['mannequin_empty_text'] ?? 'Nu sunt produse pentru această categorie.')),
            'points' => $normalizedPoints,
        ];
        if (trim((string) $payload['emptyText']) === '') {
            $payload['emptyText'] = 'Nu sunt produse pentru această categorie.';
        }

        return $this->renderPhpView('site/components/mannequin-widget', [
            'widget' => $payload,
        ]);
    }

    private function decodeMannequinPoints(string $raw): array
    {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $points = [];
        $index = 0;
        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $id = trim((string) ($entry['id'] ?? ''));
            if ($id === '') {
                $id = 'point-' . ($index + 1);
            }
            $id = strtolower($this->slugify(str_replace('_', '-', $id)));
            if ($id === '') {
                $id = 'point-' . ($index + 1);
            }
            $label = trim((string) ($entry['label'] ?? 'Punct'));
            if ($label === '') {
                $label = 'Punct';
            }
            $x = max(0, min(100, (float) ($entry['x'] ?? 50)));
            $y = max(0, min(100, (float) ($entry['y'] ?? 50)));

            $productIds = [];
            $rawIds = $entry['product_ids'] ?? [];
            if (is_array($rawIds)) {
                foreach ($rawIds as $value) {
                    $productId = (int) $value;
                    if ($productId <= 0 || in_array($productId, $productIds, true)) {
                        continue;
                    }
                    $productIds[] = $productId;
                }
            }

            $points[] = [
                'id' => $id,
                'label' => $label,
                'x' => round($x, 2),
                'y' => round($y, 2),
                'product_ids' => $productIds,
            ];
            $index++;
            if (count($points) >= 80) {
                break;
            }
        }

        return $points;
    }

    private function loadMannequinProductMap(PDO $db): array
    {
        // WP-19 (C8): fără produsele inactive, cu catalog_ascunde_inactive pornit.
        $faraInactive = \App\Support\Catalog::conditieActive($this->cachedSettings($db), 'p');
        try {
            $stmt = $db->query(
                'SELECT p.id, p.name, p.slug, p.short_description, p.price, p.sale_price, p.sale_price_periods_json, p.out_of_stock, p.image_url,
                        COUNT(pr.id) AS reviews_count,
                        AVG(pr.rating) AS reviews_average
                 FROM products p
                 LEFT JOIN product_reviews pr ON pr.product_id = p.id AND pr.is_approved = 1
                 WHERE p.deleted_at IS NULL' . $faraInactive . '
                 GROUP BY p.id, p.name, p.slug, p.short_description, p.price, p.sale_price, p.sale_price_periods_json, p.out_of_stock, p.image_url
                 ORDER BY p.id DESC'
            );
        } catch (Throwable) {
            $stmt = $db->query(
                'SELECT p.id, p.name, p.slug, p.short_description, p.price, NULL AS sale_price, NULL AS sale_price_periods_json, 0 AS out_of_stock, p.image_url,
                        COUNT(pr.id) AS reviews_count,
                        AVG(pr.rating) AS reviews_average
                 FROM products p
                 LEFT JOIN product_reviews pr ON pr.product_id = p.id AND pr.is_approved = 1
                 WHERE p.deleted_at IS NULL' . $faraInactive . '
                 GROUP BY p.id, p.name, p.slug, p.short_description, p.price, p.image_url
                 ORDER BY p.id DESC'
            );
        }
        $rows = $stmt ? ($stmt->fetchAll() ?: []) : [];
        $map = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $productId = (int) ($row['id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }
            $slug = trim((string) ($row['slug'] ?? ''));
            $effectivePrice = max(0.0, (float) ($row['price'] ?? 0.0));
            $pricing = $this->resolveProductPricing(
                $effectivePrice,
                $row['sale_price'] ?? null,
                $row['sale_price_periods_json'] ?? '[]'
            );
            $effectivePrice = (float) ($pricing['effective_price'] ?? $effectivePrice);
            $isOutOfStock = (int) ($row['out_of_stock'] ?? 0) === 1;
            $map[$productId] = [
                'id' => $productId,
                'name' => trim((string) ($row['name'] ?? 'Produs')),
                'short_description' => trim((string) ($row['short_description'] ?? '')),
                'price' => $effectivePrice,
                'regular_price' => max(0.0, (float) ($row['price'] ?? 0.0)),
                'image_url' => trim((string) ($row['image_url'] ?? '')) ?: '/assets/img/product-placeholder.svg',
                'url' => $slug !== '' ? ('/produs/' . rawurlencode($slug)) : \App\Support\Catalog::urlSite(),
                'reviews_count' => max(0, (int) ($row['reviews_count'] ?? 0)),
                'reviews_average' => max(0, min(5, (float) ($row['reviews_average'] ?? 0))),
                'out_of_stock' => $isOutOfStock ? 1 : 0,
                'cart_add_url' => '/cos/adauga/' . $productId,
            ];
            // Un pachet fără recenzii în public (RecenziiPachete): fără stele pe cardul manechinului.
            if (\App\Support\RecenziiPachete::ascuns($productId, $db)) {
                $map[$productId] = array_merge($map[$productId], ['reviews_count' => 0, 'reviews_average' => 0, 'fara_recenzii' => 1]);
            }
        }
        return $map;
    }

    private function slugify(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9\- ]/i', '', $value) ?? '';
        $value = preg_replace('/[\s\-]+/', '-', $value) ?? '';
        return trim($value, '-');
    }

    private function renderPhpView(string $template, array $data = []): string
    {
        $templateFile = __DIR__ . '/../../../views/' . $template . '.php';
        if (!is_file($templateFile)) {
            return '';
        }

        extract($data, EXTR_SKIP);
        ob_start();
        require $templateFile;
        $output = ob_get_clean();
        return is_string($output) ? $output : '';
    }
}
