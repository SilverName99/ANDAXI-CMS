<?php

declare(strict_types=1);

/**
 * Toate rutele site-ului, într-un singur loc.
 *
 * Fișierul întoarce o funcție care le înregistrează pe un router: o folosește
 * `public/index.php` (la fiecare cerere) și `tools/dev/verifica-rute.php`
 * (care verifică că fiecare rută are un proprietar în `config/plugins.php`:
 * nucleul sau un plugin). O rută nouă fără proprietar face verificarea să pice.
 */

use App\Http\Controllers\AbonamentController;
use App\Http\Controllers\OferteBbdController;
use App\Http\Controllers\SertarOferteController;
use App\Http\Controllers\PacheteProduseAdminController;
use App\Http\Controllers\PacheteProduseController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AbonareCapturataController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AutomatizariController;
use App\Http\Controllers\BlogCapturatController;
use App\Http\Controllers\CadouriController;
use App\Http\Controllers\CampaniiController;
use App\Http\Controllers\StatisticiController;
use App\Http\Controllers\CereriOfertaController;
use App\Http\Controllers\CautareAdminController;
use App\Http\Controllers\ComponenteAdminController;
use App\Http\Controllers\ConcurentaController;
use App\Http\Controllers\ConfirmareEmailController;
use App\Http\Controllers\ContWcController;
use App\Http\Controllers\DateEvenimenteController;
use App\Http\Controllers\DescarcariController;
use App\Http\Controllers\DesktopApiController;
use App\Http\Controllers\DonatiiController;
use App\Http\Controllers\FisiereCloudController;
use App\Http\Controllers\CutiiPromoAdminController;
use App\Http\Controllers\IstoricEmailController;
use App\Http\Controllers\MagazinWcController;
use App\Http\Controllers\MembriController;
use App\Http\Controllers\PluginuriController;
use App\Http\Controllers\RedirectionariController;
use App\Http\Controllers\SeoAdminController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\SursaComenziiController;
use App\Http\Router;

return static function (Router $router): void {
    // Starea site-ului pentru monitorizare și pentru deploy: „ok” și, pe al doilea rând, schema bazei
    // față de migrările din cod (App\Support\Migrari\Garda: la_zi, in_urma, fara_registru, eroare).
    // O bază în urma codului dă 503, ca verificarea de după un deploy să întoarcă codul la loc.
    // Al treilea rând (WP-16, DB-08): pachetul site-ului din SITE_DATE_DOSAR, ca primele 12 caractere
    // ale sha256-ului manifestului (pachet.json), sau „lipsa”: un pachet lipsă ar schimba ce văd vizitatorii (numele
    // cookie-ului de acord, tema), deci deploy-ul și monitorul îl văd aici.
    $router->get('/health', static function (): void {
        $schema = \App\Support\Migrari\Garda::stareSite();
        $pachet = 'pachet: ' . (\App\Support\PachetSite::amprenta(\App\Support\DateSite::dosar()) ?? 'lipsa');
        // Adoptarea WordPress, pasul 7: pe cadrul capturat, și manifestul capturii (primele 12 caractere ale sha256-ului lui).
        if (\App\Support\Tema::cadru() === 'capturat') {
            $manifest = \App\Support\CadruCapturat::fisierManifest();
            $pachet .= "\ncapturat: " . (is_file($manifest) ? substr((string) hash_file('sha256', $manifest), 0, 12) : 'lipsa');
        }
        header('Content-Type: text/plain; charset=utf-8');
        if ($schema === \App\Support\Migrari\Garda::IN_URMA) {
            http_response_code(503);
            echo "indisponibil\nschema: " . $schema . "\n" . $pachet;
            return;
        }
        echo "ok\nschema: " . $schema . "\n" . $pachet;
    });

    // robots.txt e servit dinamic (regulile în App\Support\Robots, doar ale
    // pluginurilor de pe site); rămâne același și în mentenanță.
    $router->get('/robots\.txt', [SiteController::class, 'robots']);
    // sitemap.xml e construit din baza de date la fiecare cerere (public/.htaccess
    // îl trimite mereu aici, chiar dacă pe server a rămas un fișier vechi).
    $router->get('/sitemap\.xml', [SiteController::class, 'sitemap']);
    // WP-39 (B3): sitemap-urile pe tipuri din indexul de mai sus (App\Support\Sitemap::TIPURI).
    $router->get('/sitemap-{tip}\.xml', [SiteController::class, 'sitemapTip']);

    $router->get('/', [SiteController::class, 'home']);
    $router->get('/magazin', [SiteController::class, 'shop'], 'fara_magazin_wc');
    // URL-urile de categorie din site-ul vechi (/categorie/probiotice) rămân valide.
    $router->get('/categorie/{slug}', [SiteController::class, 'shopCategory'], 'fara_magazin_wc');
    // Marca și eticheta au pagini proprii, ca pe site-ul vechi: linkuri pe care
    // firma le dă clienților („toate produsele Farabella") și pe care Google le
    // indexează separat.
    $router->get('/marca/{slug}', [SiteController::class, 'shopBrand'], 'fara_magazin_wc');
    $router->get('/eticheta/{slug}', [SiteController::class, 'shopTag'], 'fara_magazin_wc');
    // Blogul CMS-ului: pe un site cu magazin_wc blogul e cel capturat (pista B: pagina blogului, articolele la adresele lor WordPress,
    // categoriile la /category/…), deci aceste adrese nu există acolo (cererea merge la /{slug*}).
    $router->get('/blog', [SiteController::class, 'blog'], 'fara_magazin_wc');
    $router->get('/blog/{slug}', [SiteController::class, 'blogPost'], 'fara_magazin_wc');
    $router->get('/api/blog/posts', [SiteController::class, 'blogPostsApi'], 'fara_magazin_wc');
    $router->get('/api/blog/posts/{slug}', [SiteController::class, 'blogPostApi'], 'fara_magazin_wc');
    $router->get('/produs/{slug}', [SiteController::class, 'product'], 'fara_magazin_wc');
    $router->post('/produs/{slug}/review', [SiteController::class, 'productReviewSubmit'], 'fara_magazin_wc');
    $router->post('/review-form/submit', [SiteController::class, 'reviewFormSubmit']);
    $router->post('/gdpr-agreements/submit', [SiteController::class, 'gdprAgreementSubmit']);
    $router->get('/gdpr-agreements/success', [SiteController::class, 'gdprAgreementSuccess']);
    // Magazinul în forma WooCommerce (wp-compat.json → magazin_wc; docs/MAGAZIN-WC.md, pista A): adresele WooCommerce ale unui
    // site mutat, înregistrate o singură dată aici, cu proprietarii lor din config/plugins.php. Toate au condiția „magazin_wc”
    // (Router::CONDITII): pe orice alt site nu se potrivesc deloc și cererea merge mai departe exact ca înainte (/cos și /checkout
    // la coșul și checkout-ul nucleului, restul la /{slug*}). Cu condiția, coșul și checkout-ul WooCommerce stau înaintea celor ale
    // nucleului, pe aceleași adrese. Metodele răspund 404 până la pista lor (MagazinWcController, ContWcController,
    // BlogCapturatController, AbonareCapturataController). Invers, rutele magazinului și ale conturilor CMS-ului de mai jos au condiția
    // „fara_magazin_wc”: pe un site cu magazin_wc nu există (decizia D5: magazinul e doar la adresele WooCommerce; cererea lor ajunge
    // la ruta de după, adică la 404-ul site-ului), pe toate celelalte sunt exact ca înainte. Adresele mereu deschise (întoarcerile
    // plăților, linkurile din emailurile trimise) și webhook-urile rămân fără condiție.
    $router->get('/product/{slug}', [MagazinWcController::class, 'produs'], 'magazin_wc');
    $router->post('/product/{slug}', [MagazinWcController::class, 'produsAdauga'], 'magazin_wc');
    $router->get('/cos', [MagazinWcController::class, 'cos'], 'magazin_wc');
    $router->post('/cos', [MagazinWcController::class, 'cosTrimis'], 'magazin_wc');
    $router->get('/checkout', [MagazinWcController::class, 'checkout'], 'magazin_wc');
    $router->get('/checkout/order-received/{comanda}', [MagazinWcController::class, 'comandaPrimita'], 'magazin_wc');
    $router->get('/checkout/order-pay/{comanda}', [MagazinWcController::class, 'comandaPlata'], 'magazin_wc');
    // Pluginul descarcari (pista I): linkul semnat al unui fișier cumpărat, pe orice magazin (mereu deschis).
    $router->get('/descarcare/{id}/{semnatura}', [DescarcariController::class, 'descarcaNativ']);
    $router->get('/my-account', [ContWcController::class, 'cont'], 'magazin_wc');
    $router->post('/my-account', [ContWcController::class, 'contTrimis'], 'magazin_wc');
    $router->get('/my-account/{endpoint*}', [ContWcController::class, 'cont'], 'magazin_wc');
    $router->post('/my-account/{endpoint*}', [ContWcController::class, 'contTrimis'], 'magazin_wc');
    $router->get('/api/wc/jeton', [MagazinWcController::class, 'jeton'], 'magazin_wc');
    $router->get('/api/wc/cos-plutitor', [MagazinWcController::class, 'cosPlutitor'], 'magazin_wc');
    $router->post('/api/wc/cos/{actiune}', [MagazinWcController::class, 'cosApi'], 'magazin_wc');
    $router->post('/api/wc/checkout', [MagazinWcController::class, 'checkoutApi'], 'magazin_wc');
    $router->post('/api/wc/stripe/{actiune}', [MagazinWcController::class, 'stripeApi'], 'magazin_wc');
    // Metodele de plată salvate (pista H): `sterge`, `implicita`, `adauga`, `adauga/confirma` (de aceea {actiune*}).
    $router->post('/api/wc/stripe/metode/{actiune*}', [MagazinWcController::class, 'stripeMetode'], 'magazin_wc');
    // Rambursarea unei plăți Stripe din fișa comenzii (pista H).
    $router->post('/admin/orders/{id}/rambursare-stripe', [MagazinWcController::class, 'rambursareStripe'], 'magazin_wc');
    // Stripe.js-ul fals al testelor (pista H, tools/dev/lib/stripe-js-fals.js): doar cu APP_ENV=local; altfel 404.
    $router->get('/_dev/stripe-js-fals\.js', [MagazinWcController::class, 'stripeJsFals'], 'magazin_wc');
    // Paginile 2… ale listelor de articole ale blogului capturat (pista B): ale blogului și ale unei categorii WordPress (și ale unei
    // subcategorii: `/category/<părinte>/<copil>/page/2/`).
    $router->get('/blog/page/{n}', [BlogCapturatController::class, 'paginaBlog'], 'magazin_wc');
    $router->get('/category/{slug*}/page/{n}', [BlogCapturatController::class, 'paginaCategorie'], 'magazin_wc');
    // Abonarea din formularele Divi ale paginilor capturate, la listele newsletterului (wp-compat.json → mailpoet; pista E,
    // App\Support\AbonareCapturata).
    $router->post('/_andaxi/abonare/{n}', [AbonareCapturataController::class, 'trimite'], 'mailpoet');
    $router->get('/cos', [SiteController::class, 'cart'], 'fara_magazin_wc');
    $router->post('/cos/adauga/{id}', [SiteController::class, 'cartAdd'], 'fara_magazin_wc');
    $router->post('/cos/actualizeaza', [SiteController::class, 'cartUpdate'], 'fara_magazin_wc');
    $router->post('/cos/sterge/{id*}', [SiteController::class, 'cartRemove'], 'fara_magazin_wc');
    $router->post('/cos/cupon', [SiteController::class, 'cartApplyCoupon'], 'fara_magazin_wc');
    $router->post('/cos/cupon/sterge', [SiteController::class, 'cartClearCoupon'], 'fara_magazin_wc');
    $router->post('/cos/puncte', [SiteController::class, 'cartApplyPoints'], 'fara_magazin_wc');
    $router->post('/cos/puncte/sterge', [SiteController::class, 'cartClearPoints'], 'fara_magazin_wc');
    $router->post('/cos/judet', [SiteController::class, 'cartSetCounty'], 'fara_magazin_wc');
    $router->post('/api/cart/heartbeat', [SiteController::class, 'cartHeartbeat'], 'fara_magazin_wc');
    $router->get('/api/cart/summary', [SiteController::class, 'cartSummaryApi'], 'fara_magazin_wc');
    $router->get('/api/products/best-sellers', [SiteController::class, 'bestSellersApi'], 'fara_magazin_wc');
    $router->get('/api/search/products', [SiteController::class, 'productSearchApi'], 'fara_magazin_wc');
    $router->get('/api/shop/catalog', [SiteController::class, 'shopCatalogApi'], 'fara_magazin_wc');
    $router->get('/api/fan/localities', [SiteController::class, 'fanLocalitiesApi'], 'fara_magazin_wc');
    $router->get('/api/fan/lockers', [SiteController::class, 'fanLockersApi'], 'fara_magazin_wc');
    $router->get('/api/checkout/shipping-quote', [SiteController::class, 'checkoutShippingQuoteApi'], 'fara_magazin_wc');
    $router->post('/api/checkout/shipping-quote', [SiteController::class, 'checkoutShippingQuoteApi'], 'fara_magazin_wc');
    $router->post('/api/cart/items/{id}/add', [SiteController::class, 'cartItemAddApi'], 'fara_magazin_wc');
    $router->post('/api/cart/items/{id*}/set', [SiteController::class, 'cartItemSetApi'], 'fara_magazin_wc');
    $router->post('/api/cart/items/{id*}/remove', [SiteController::class, 'cartItemRemoveApi'], 'fara_magazin_wc');
    $router->post('/api/cart/coupon/apply', [SiteController::class, 'cartApplyCouponApi'], 'fara_magazin_wc');
    $router->post('/api/cart/coupon/clear', [SiteController::class, 'cartClearCouponApi'], 'fara_magazin_wc');
    $router->get('/checkout', [SiteController::class, 'checkout'], 'fara_magazin_wc');
    $router->post('/checkout', [SiteController::class, 'checkoutSubmit'], 'fara_magazin_wc');
    // Plata diferenței rămase pe o comandă, din linkul trimis clientului pe email.
    $router->get('/plata/{token}', [SiteController::class, 'paymentLinkPage'], 'fara_magazin_wc');
    $router->post('/plata/{token}', [SiteController::class, 'paymentLinkStart'], 'fara_magazin_wc');
    $router->get('/checkout/succes/{orderNumber}', [SiteController::class, 'checkoutSuccess'], 'fara_magazin_wc');
    $router->post('/checkout/succes/{orderNumber}', [SiteController::class, 'checkoutSuccess']);
    // Banca Transilvania iPay: întoarcerea clientului și notificarea (JWT) de la bancă.
    $router->get('/checkout/bt/retur', [SiteController::class, 'btIpayReturn']);
    $router->post('/webhook/bt-ipay', [SiteController::class, 'btIpayCallback']);
    $router->post('/webhook/stripe', [SiteController::class, 'stripeWebhook']);
    $router->post('/webhook/euplatesc', [SiteController::class, 'euPlatescIpn']);
    // Notificările venite din ERP (aprobare/anulare comandă), autentificate cu cheia de integrare.
    $router->post('/api/erp/notificare', [AdminController::class, 'erpNotification']);
    // Adresele curente ale unor comenzi, cerute de ERP ca să completeze fișele de client.
    $router->post('/api/erp/adrese', [AdminController::class, 'erpOrderAddresses']);
    $router->post('/newsletter/optin/{slug}', [SiteController::class, 'optInSubmit']);
    $router->get('/newsletter/unsubscribe/{token}', [SiteController::class, 'newsletterUnsubscribe']);
    // Dezabonarea „cu un clic” (RFC 8058, antetul List-Unsubscribe-Post) și butonul „Confirm dezabonarea”; dubla
    // confirmare a abonării (GET arată butonul, POST confirmă). Codul vechi e2e2d77, fd07fc3, 7123076.
    $router->post('/newsletter/unsubscribe/{token}', [SiteController::class, 'newsletterUnsubscribeOneClick']);
    $router->get('/newsletter/confirmare/{token}', [SiteController::class, 'newsletterConfirmare']);
    $router->post('/newsletter/confirmare/{token}', [SiteController::class, 'newsletterConfirmare']);
    $router->get('/newsletter/track/open/{campaignId}/{subscriberId}/{token}', [SiteController::class, 'newsletterTrackOpen']);
    $router->get('/newsletter/track/click/{campaignId}/{subscriberId}/{token}', [SiteController::class, 'newsletterTrackClick']);
    // Imaginea blocului „Countdown” din emailuri (3 dec 2026; App\Support\NumaratoareEmail): o ia de obicei public/index.php
    // înaintea sesiunii; aici doar dacă ajunge la router.
    $router->get('/newsletter/numaratoare/{imagine}', [SiteController::class, 'newsletterNumaratoare']);
    $router->get('/contul-meu', [SiteController::class, 'account'], 'fara_magazin_wc');
    $router->get('/login', [SiteController::class, 'loginPage'], 'fara_magazin_wc');
    $router->get('/register', [SiteController::class, 'registerPage'], 'fara_magazin_wc');
    $router->get('/auth/google', [SiteController::class, 'googleAuthStart'], 'fara_magazin_wc');
    $router->get('/auth/google/callback', [SiteController::class, 'googleAuthCallback'], 'fara_magazin_wc');
    $router->post('/login', [SiteController::class, 'accountLogin'], 'fara_magazin_wc');
    $router->post('/register', [SiteController::class, 'accountRegister'], 'fara_magazin_wc');
    $router->post('/contul-meu/inregistrare', [SiteController::class, 'accountRegister'], 'fara_magazin_wc');
    $router->post('/contul-meu/login', [SiteController::class, 'accountLogin'], 'fara_magazin_wc');
    $router->post('/contul-meu/logout', [SiteController::class, 'accountLogout'], 'fara_magazin_wc');
    $router->post('/contul-meu/profil', [SiteController::class, 'accountProfileUpdate'], 'fara_magazin_wc');
    $router->post('/contul-meu/parola', [SiteController::class, 'accountPasswordUpdate'], 'fara_magazin_wc');
    $router->post('/contul-meu/adrese', [SiteController::class, 'accountAddressCreate'], 'fara_magazin_wc');
    $router->post('/contul-meu/sterge', [SiteController::class, 'accountDelete'], 'fara_magazin_wc');
    $router->get('/contul-meu/resetare-parola', [SiteController::class, 'passwordResetRequestForm'], 'fara_magazin_wc');
    $router->post('/contul-meu/resetare-parola', [SiteController::class, 'passwordResetRequestSend'], 'fara_magazin_wc');
    $router->get('/contul-meu/resetare-parola/{token}', [SiteController::class, 'passwordResetTokenForm'], 'fara_magazin_wc');
    $router->post('/contul-meu/resetare-parola/{token}', [SiteController::class, 'passwordResetTokenSubmit'], 'fara_magazin_wc');
    $router->get('/contact', [SiteController::class, 'contact']);
    $router->post('/contact/send', [SiteController::class, 'contactSend']);

    $router->get('/admin/login', [AuthController::class, 'showLogin']);
    $router->post('/admin/login', [AuthController::class, 'login']);
    $router->post('/admin/logout', [AuthController::class, 'logout']);

    $router->get('/admin', [AdminController::class, 'dashboard']);
    $router->get('/admin/users', [AdminController::class, 'users']);
    $router->post('/admin/users/import', [AdminController::class, 'usersImport']);
    $router->post('/admin/users/import-backup', [AdminController::class, 'usersImportDump']);
    $router->post('/admin/users/save', [AdminController::class, 'usersSave']);
    $router->post('/admin/users/delete-selected', [AdminController::class, 'usersDeleteSelected']);
    $router->get('/admin/users/settings', [AdminController::class, 'usersSettings']);
    $router->post('/admin/users/settings', [AdminController::class, 'usersSettingsSave']);
    $router->get('/admin/users/points', [AdminController::class, 'usersPoints']);
    $router->get('/admin/users/points/history', [AdminController::class, 'usersPointsHistory']);
    $router->post('/admin/users/points', [AdminController::class, 'usersPointsSave']);
    $router->post('/admin/users/points/import', [AdminController::class, 'usersPointsImport']);
    $router->get('/admin/users/security', [AdminController::class, 'usersFormSecurity']);
    $router->get('/admin/users/gdpr-agreements', [AdminController::class, 'gdprAgreements']);
    $router->get('/admin/users/gdpr-agreements/export', [AdminController::class, 'gdprAgreementsExport']);
    $router->get('/admin/users/{id}', [AdminController::class, 'userDetails']);
    $router->get('/admin/products', [AdminController::class, 'products']);
    $router->get('/admin/products/fields', [AdminController::class, 'productFields']);
    $router->post('/admin/products/fields', [AdminController::class, 'productFieldsSave']);
    $router->get('/admin/products/templates/new', [AdminController::class, 'productTemplatesNew']);
    $router->get('/admin/products/templates/builder', [AdminController::class, 'productTemplateBuilderEntry']);
    $router->get('/admin/products/templates/{id}/builder', [AdminController::class, 'productTemplateBuilder']);
    $router->post('/admin/products/templates/create-basic', [AdminController::class, 'productTemplatesSave']);
    $router->get('/admin/products/templates', [AdminController::class, 'productTemplates']);
    $router->post('/admin/products/templates', [AdminController::class, 'productTemplatesSave']);
    $router->get('/admin/blog/posts', [AdminController::class, 'blogPosts']);
    $router->post('/admin/blog/posts', [AdminController::class, 'blogPostsSave']);
    $router->post('/admin/blog/posts/image-upload', [AdminController::class, 'productImageUpload']);
    $router->post('/admin/blog/posts/import', [AdminController::class, 'blogPostsImport']);
    $router->get('/admin/blog/posts/trash', [AdminController::class, 'blogPostsTrash']);
    $router->get('/admin/blog/posts/new', [AdminController::class, 'blogPostNew']);
    $router->get('/admin/blog/posts/editor', [AdminController::class, 'blogPostEditor']);
    $router->get('/admin/blog/categories', [AdminController::class, 'blogCategories']);
    $router->post('/admin/blog/categories', [AdminController::class, 'blogCategoryCreate']);
    $router->post('/admin/blog/categories/{id}/update', [AdminController::class, 'blogCategoryUpdate']);
    $router->post('/admin/blog/categories/{id}/delete', [AdminController::class, 'blogCategoryDelete']);
    $router->get('/admin/blog/templates', [AdminController::class, 'blogTemplates']);
    $router->post('/admin/blog/templates', [AdminController::class, 'blogTemplatesSave']);
    $router->get('/admin/blog/templates/builder', [AdminController::class, 'blogTemplateBuilderEntry']);
    $router->get('/admin/blog/templates/{id}/builder', [AdminController::class, 'blogTemplateBuilder']);
    $router->get('/admin/blog/authors', [AdminController::class, 'blogAuthors']);
    $router->post('/admin/blog/authors', [AdminController::class, 'blogAuthorsSave']);
    $router->get('/admin/products/reviews', [AdminController::class, 'productReviews']);
    $router->post('/admin/products/reviews', [AdminController::class, 'productReviewsSave']);
    $router->post('/admin/products/reviews/import', [AdminController::class, 'productReviewsImport']);
    $router->get('/admin/categories', [AdminController::class, 'categories']);
    $router->post('/admin/categories', [AdminController::class, 'createCategory']);
    $router->post('/admin/categories/{id}/update', [AdminController::class, 'updateCategory']);
    $router->post('/admin/categories/{id}/delete', [AdminController::class, 'deleteCategory']);
    $router->get('/admin/coupons', [AdminController::class, 'coupons']);
    $router->post('/admin/coupons', [AdminController::class, 'couponsSave']);
    $router->get('/admin/coupons/unique', [AdminController::class, 'couponsUnique']);
    $router->post('/admin/coupons/unique/import', [AdminController::class, 'couponsUniqueImport']);
    $router->post('/admin/coupons/unique/action', [AdminController::class, 'couponsUniqueAction']);
    $router->get('/admin/products/trash', [AdminController::class, 'productsTrash']);
    $router->get('/admin/products/export', [AdminController::class, 'productsExport']);
    $router->get('/admin/products/new', [AdminController::class, 'createProductForm']);
    // Adresa editorului unui produs: un pachet (pluginul pachete_produse pe site) se deschide în editorul pachetelor, orice alt
    // produs în lista produselor, cu editorul deschis (#editeaza-<id>).
    $router->get('/admin/products/{id}/edit', [AdminController::class, 'productEditRedirect']);
    $router->post('/admin/products', [AdminController::class, 'createProduct']);
    $router->post('/admin/products/{id}/update', [AdminController::class, 'updateProduct']);
    $router->post('/admin/products/{id}/stoc-erp', [AdminController::class, 'productErpStockRefresh']);
    $router->post('/admin/products/{id}/delete', [AdminController::class, 'deleteProduct']);
    $router->post('/admin/products/{id}/restore', [AdminController::class, 'restoreProduct']);
    $router->post('/admin/products/{id}/force-delete', [AdminController::class, 'forceDeleteProduct']);
    $router->post('/admin/products/image-upload', [AdminController::class, 'productImageUpload']);
    // Pluginul descarcari (pista I): fișierele de descărcat ale unui produs, accesul unei comenzi, pagina Produse → Descărcări.
    // Pluginul date_evenimente (pista K): datele unui produs-eveniment, Produse → Evenimente (participanții, exportul, setările).
    $router->get('/admin/products/evenimente', [DateEvenimenteController::class, 'lista']);
    $router->post('/admin/products/evenimente', [DateEvenimenteController::class, 'setari']);
    $router->get('/admin/products/evenimente/{id}', [DateEvenimenteController::class, 'participanti']);
    $router->get('/admin/products/evenimente/{id}/export', [DateEvenimenteController::class, 'export']);
    $router->get('/admin/products/{id}/date', [DateEvenimenteController::class, 'produs']);
    $router->post('/admin/products/{id}/date', [DateEvenimenteController::class, 'produsTrimis']);
    $router->get('/admin/products/{id}/fisiere', [DescarcariController::class, 'produs']);
    $router->post('/admin/products/{id}/fisiere', [DescarcariController::class, 'produsTrimis']);
    $router->get('/admin/orders/{id}/descarcari', [DescarcariController::class, 'comanda']);
    $router->post('/admin/orders/{id}/descarcari', [DescarcariController::class, 'comandaTrimisa']);
    $router->get('/admin/descarcari', [DescarcariController::class, 'lista']);
    $router->post('/admin/descarcari', [DescarcariController::class, 'setari']);
    $router->get('/admin/orders', [AdminController::class, 'orders']);
    $router->get('/admin/orders/export', [AdminController::class, 'ordersExport']);
    // WP-40 (B9): Rapoarte → Sursa comenzilor (pluginul magazin; App\Support\SursaComenzii).
    $router->get('/admin/orders/sursa-comenzilor', [SursaComenziiController::class, 'raport']);
    $router->post('/admin/orders/sursa-comenzilor/comutator', [SursaComenziiController::class, 'comutator']);
    $router->post('/admin/orders/{id}/erp-retry', [AdminController::class, 'orderErpRetry']);
    $router->post('/admin/orders/{id}/confirma-plata-op', [AdminController::class, 'orderMarkPaid']);
    $router->get('/admin/orders/trash', [AdminController::class, 'ordersTrash']);
    $router->post('/admin/orders/{id}/status', [AdminController::class, 'updateOrderStatus']);
    $router->post('/admin/orders/{id}/delete', [AdminController::class, 'deleteOrder']);
    $router->post('/admin/orders/{id}/restore', [AdminController::class, 'restoreOrder']);
    $router->post('/admin/orders/{id}/force-delete', [AdminController::class, 'forceDeleteOrder']);
    $router->post('/admin/orders/{id}/address', [AdminController::class, 'updateOrderAddress']);
    $router->post('/admin/orders/{id}/promo', [AdminController::class, 'orderPromoSave']);
    $router->post('/admin/orders/{id}/items', [AdminController::class, 'orderItemsSave']);
    $router->post('/admin/orders/{id}/deblocheaza', [AdminController::class, 'orderUnlockEdit']);
    $router->post('/admin/orders/{id}/blocheaza', [AdminController::class, 'orderLockEdit']);
    $router->post('/admin/orders/{id}/fanbox', [AdminController::class, 'orderFanboxSave']);
    $router->post('/admin/orders/{id}/gata-de-ridicare', [AdminController::class, 'orderPickupReady']);
    $router->post('/admin/orders/{id}/discount', [AdminController::class, 'orderDiscountSave']);
    $router->post('/admin/orders/{id}/note-interne', [AdminController::class, 'orderNotesSave']);
    $router->post('/admin/orders/{id}/shipping', [AdminController::class, 'orderShippingSave']);
    $router->get('/admin/orders/{id}/payment-link', [AdminController::class, 'orderPaymentLinks']);
    $router->post('/admin/orders/{id}/payment-link', [AdminController::class, 'orderPaymentLinkSend']);
    $router->post('/admin/orders/{id}/incasare', [AdminController::class, 'orderIncasareManuala']);
    $router->post('/admin/orders/{id}/bt/{actiune}', [AdminController::class, 'orderBtIpayAction']);
    $router->post('/admin/orders/{id}/precomanda-elibereaza', [AdminController::class, 'precomandaElibereaza']);
    $router->get('/admin/orders/{id}/client-promo', [AdminController::class, 'orderClientPromo']);
    $router->get('/admin/promo-products/search', [AdminController::class, 'promoClientSearchApi']);
    $router->get('/admin/promo-products/export', [AdminController::class, 'promoProductsExport']);
    $router->get('/admin/promo-products/{id}/recipients', [AdminController::class, 'promoProductRecipientsApi']);
    $router->get('/admin/promo-products', [AdminController::class, 'promoProducts']);
    $router->post('/admin/promo-products', [AdminController::class, 'promoProductSave']);
    $router->post('/admin/promo-products/{id}/delete', [AdminController::class, 'promoProductDelete']);
    $router->post('/admin/orders/{id}/fan-awb', [AdminController::class, 'createFanAwb']);
    $router->get('/admin/orders/{id}/fan-awb-preview', [AdminController::class, 'previewFanAwb']);
    $router->post('/admin/orders/{id}/fan-tracking', [AdminController::class, 'refreshFanTracking']);
    $router->post('/admin/orders/bulk', [AdminController::class, 'ordersBulkAction']);
    $router->get('/admin/settings/store', [AdminController::class, 'storeSettingsForm']);
    $router->post('/admin/settings/store', [AdminController::class, 'storeSettingsSave']);
    $router->get('/admin/settings/admins', [AdminController::class, 'adminsSettingsForm']);
    $router->post('/admin/settings/admins', [AdminController::class, 'adminsSettingsSave']);
    $router->get('/admin/activity-log', [AdminController::class, 'activityLog']);
    $router->get('/admin/settings/mannequin', [AdminController::class, 'mannequinSettingsForm']);
    $router->post('/admin/settings/mannequin', [AdminController::class, 'mannequinSettingsSave']);
    $router->get('/admin/settings/google', [AdminController::class, 'googleSettingsForm']);
    $router->post('/admin/settings/google', [AdminController::class, 'googleSettingsSave']);
    $router->get('/admin/settings/floating-cart', [AdminController::class, 'floatingCartSettingsForm']);
    $router->post('/admin/settings/floating-cart', [AdminController::class, 'floatingCartSettingsSave']);
    $router->get('/admin/settings/shipping', [AdminController::class, 'shippingSettingsForm']);
    $router->get('/admin/settings/shipping/judete/export', [AdminController::class, 'shippingJudeteExport']);
    $router->get('/admin/settings/shipping/localitati/export', [AdminController::class, 'shippingLocalitatiExport']);
    $router->get('/admin/settings/shipping/localities/search', [AdminController::class, 'shippingLocalitiesSearch']);
    $router->post('/admin/settings/shipping', [AdminController::class, 'shippingSettingsSave']);
    $router->post('/admin/settings/shipping/localities/import', [AdminController::class, 'shippingLocalitiesImport']);
    $router->post('/admin/settings/shipping/streets/import', [AdminController::class, 'shippingStreetsImport']);
    $router->post('/admin/settings/shipping/extra-km/import', [AdminController::class, 'shippingLocalitiesKmImport']);
    $router->post('/admin/settings/shipping/fanbox/import', [AdminController::class, 'shippingFanboxImport']);
    $router->post('/admin/settings/shipping/fanbox/sync', [AdminController::class, 'fanLockersSync']);
    $router->post('/admin/settings/shipping/fan-nomenclator/sync', [AdminController::class, 'fanNomenclatorSync']);
    $router->get('/admin/settings/erp', [AdminController::class, 'erpSettingsForm']);
    $router->post('/admin/settings/erp', [AdminController::class, 'erpSettingsSave']);
    $router->get('/admin/settings/payments', [AdminController::class, 'paymentSettingsForm']);
    $router->post('/admin/settings/payments', [AdminController::class, 'paymentSettingsSave']);
    $router->post('/admin/settings/payments/bt', [AdminController::class, 'btIpaySettingsSave']);
    $router->post('/admin/settings/payments/bt/test-connection', [AdminController::class, 'btIpayTestConnection']);
    $router->post('/admin/settings/payments/bt/test-payment', [AdminController::class, 'btIpayTestPaymentStart']);
    $router->get('/admin/settings/payments/bt/test-return', [AdminController::class, 'btIpayTestPaymentReturn']);
    $router->post('/admin/settings/payments/bt/test-action', [AdminController::class, 'btIpayTestPaymentAction']);
    $router->get('/admin/emails', [AdminController::class, 'emails']);
    $router->get('/admin/emails/builder', [AdminController::class, 'emailsBuilder']);
    $router->post('/admin/emails/builder', [AdminController::class, 'emailsBuilderSave']);
    $router->post('/admin/emails/builder/preview', [AdminController::class, 'emailsBuilderPreview']);
    // Lista de verificare dinaintea trimiterii unui newsletter (pasul 3 din builder; JSON, nu trimite nimic).
    $router->post('/admin/emails/builder/verificare', [AdminController::class, 'emailsBuilderVerificare']);
    $router->post('/admin/emails/builder/video-lookup', [AdminController::class, 'emailsVideoLookup']);
    // Produsele blocului „Produse” al builderului (căutarea din „Aleg eu”, cele alese, cele dintr-un bloc „Automat”; JSON).
    $router->get('/admin/emails/builder/produse', [AdminController::class, 'emailsBuilderProduse']);
    $router->get('/admin/emails/{section}', [AdminController::class, 'emailsSection']);
    $router->post('/admin/emails', [AdminController::class, 'emailsSave']);
    $router->post('/admin/emails/test', [AdminController::class, 'emailsSendTest']);
    $router->post('/admin/emails/history/resend', [AdminController::class, 'emailsHistoryResend']);
    // „Vezi” din Emailuri trimise (16 nov 2026): corpul sertarului și emailul izolat (App\Http\Controllers\IstoricEmailController).
    $router->get('/admin/emails/history/vezi', [IstoricEmailController::class, 'vezi']);
    $router->get('/admin/emails/history/continut', [IstoricEmailController::class, 'continut']);
    $router->post('/admin/emails/contact-recipients', [AdminController::class, 'contactRecipientsSave']);
    $router->get('/admin/pages', [AdminController::class, 'pages']);
    $router->get('/admin/pages/trash', [AdminController::class, 'pagesTrash']);
    $router->get('/admin/pages/new', [AdminController::class, 'pageCreateForm']);
    $router->get('/admin/pages/{id}/edit', [AdminController::class, 'pageEditForm']);
    $router->post('/admin/pages/save', [AdminController::class, 'pageSave']);
    $router->post('/admin/pages/{id}/previzualizare', [AdminController::class, 'pagePreview']);
    $router->post('/admin/pages/{id}/delete', [AdminController::class, 'deletePage']);
    $router->post('/admin/pages/{id}/restore', [AdminController::class, 'restorePage']);
    $router->post('/admin/pages/{id}/force-delete', [AdminController::class, 'forceDeletePage']);
    $router->get('/admin/pages/gdpr-agreements', [AdminController::class, 'gdprAgreements']);
    $router->get('/admin/pages/gdpr-agreements/export', [AdminController::class, 'gdprAgreementsExport']);
    // WP-18 (GR-03): datele operatorului din textul acordului GDPR (blocul de deasupra listei acordurilor).
    $router->post('/admin/pages/gdpr-agreements/settings', [AdminController::class, 'gdprAgreementsSettingsSave']);
    $router->get('/admin/gallery', [AdminController::class, 'gallery']);
    $router->post('/admin/gallery/folders', [AdminController::class, 'createGalleryFolder']);
    $router->post('/admin/gallery/folders/{id}/delete', [AdminController::class, 'deleteGalleryFolder']);
    $router->post('/admin/gallery/move-folder', [AdminController::class, 'moveGalleryItemToFolder']);
    $router->post('/admin/gallery', [AdminController::class, 'galleryCreate']);
    $router->post('/admin/gallery/{id}/update', [AdminController::class, 'galleryUpdate']);
    $router->post('/admin/gallery/{id}/delete', [AdminController::class, 'galleryDelete']);
    $router->post('/admin/gallery/bulk-delete', [AdminController::class, 'galleryBulkDelete']);
    $router->get('/admin/design', [AdminController::class, 'designSite']);
    $router->get('/admin/design/previzualizare', [AdminController::class, 'designPreviewCapturat']);
    $router->post('/admin/design/save', [AdminController::class, 'designSiteSave']);

    // WP-R (20 oct 2026, Bioscem 9f59e79..4254ca4): livrarea 2 SEO și avertismentul pe produs.
    // Titlul și descrierea Google ale unei mărci (Admin → Categorii → Mărci; catalogul).
    $router->post('/admin/categories/brand-seo', [AdminController::class, 'brandSeoUpdate']);
    // Fluxul de produse pentru Google Merchant Center (doar citire, fără sesiune: excepția e
    // în bootstrap.php; al magazinului). Nu e legat din nicio pagină; îl adaugă proprietarul
    // în Merchant Center.
    $router->get('/feed/google-merchant\.xml', [SiteController::class, 'fluxGoogleMerchant']);
    // Casetele avertismentelor (ex. produs refrigerat) pentru coșul de acum; pagina /checkout le
    // reface după o schimbare a coșului.
    $router->get('/api/cart/avertismente', [SiteController::class, 'cartAvertismenteApi'], 'fara_magazin_wc');

    // WP-07 (infra, punctul A): pingul monitorizării (CRM-ul, la 5 minute) și al verificării de după un deploy. JSON cu
    // baza (SELECT 1 în cel mult 2 secunde), versiunea codului și starea schemei; 503 fără bază; Cache-Control: no-store,
    // fără sesiune (App\Support\Ping; al nucleului, catalogul: /_andaxi/*). public/index.php îl servește chiar după
    // bootstrap (și cu „/” la sfârșit, Ping::eCererea), înaintea restului aplicației; ruta e aici pentru catalog și unelte.
    $router->get('/_andaxi/ping', static function (): void {
        \App\Support\Ping::raspunde();
    });

    // WP-22 (B3, din Biovitality 263b520): paginile unei categorii și ale unei etichete de blog (articolele ei, cu titlul
    // ei; o categorie sau etichetă inexistentă = 404). `/blog/{slug}` nu le prinde (un singur segment). Pe un site cu magazin_wc,
    // nu (pista B: categoriile sunt la /category/…).
    $router->get('/blog/categorie/{slug}', [SiteController::class, 'blogCategory'], 'fara_magazin_wc');
    $router->get('/blog/eticheta/{slug}', [SiteController::class, 'blogTag'], 'fara_magazin_wc');

    // WP-23 (B4, din Biovitality 49c4f5b): previzualizarea unui articol din editor (desktop/telefon), cu codul care îl
    // randează pe site; al pluginului blog (/admin/blog/*).
    $router->post('/admin/blog/posts/preview', [AdminController::class, 'blogPostPreview']);

    // WP-15 (GR-05, din grafoanaytis 74e4b25): încărcarea mai multor fișiere odată în galerie (nucleu, ca /admin/gallery).
    $router->post('/admin/gallery/bulk-upload', [AdminController::class, 'galleryBulkUpload']);
    // WP-25 (VT-X1, VT-C9, VT-C8): „Verifică webhook-ul” din Setări plăți (plata_stripe); confirmarea adresei de email a
    // unui cont de client, din linkul primit pe email (mereu deschis) și retrimiterea lui din cont (conturi_clienti).
    $router->post('/admin/settings/payments/verifica-webhook', [AdminController::class, 'stripeWebhookVerifica']);
    $router->get('/cont/confirmare/{token}', [ConfirmareEmailController::class, 'confirma']);
    // Revizuirea WP-25: linkul confirmă doar la apăsarea butonului din pagina lui (POST), nu la deschidere.
    $router->post('/cont/confirmare/{token}', [ConfirmareEmailController::class, 'confirmaPost']);
    $router->post('/contul-meu/confirmare-email', [ConfirmareEmailController::class, 'retrimite'], 'fara_magazin_wc');
    // Portul Biovitality 0e54737: linkul din emailurile de confirmare trimise de codul Biovitality duce la cel de aici.
    $router->get('/contul-meu/confirmare/{token}', [ConfirmareEmailController::class, 'linkVechi']);
    // WP-26 (GR-15, din grafoanaytis): cererea de ofertă din sertarul de pe produs și lista cererilor în admin (cereri_oferta).
    $router->post('/api/cerere-oferta', [CereriOfertaController::class, 'trimite']);
    $router->get('/admin/cereri-oferta', [CereriOfertaController::class, 'lista']);
    $router->post('/admin/cereri-oferta/{id}/stare', [CereriOfertaController::class, 'stare']);
    $router->post('/admin/cereri-oferta/{id}/sterge', [CereriOfertaController::class, 'sterge']);
    // WP-26 (OD-51): linkul unic, 24 de ore, al unui export de date legale făcut cu scripts/exporta-date-legale.php (al
    // nucleului, /_andaxi/*; 404 fără un token valabil).
    $router->get('/_andaxi/export/{token}', static function (array $params): void {
        \App\Support\ExportDateLegale::serveste((string) ($params['token'] ?? ''));
    });
    // WP-31 (faza D): pagina de probă a componentelor adminului (doar administratorul general, fără intrare în meniu).
    $router->get('/admin/componente', [ComponenteAdminController::class, 'proba']);
    // WP-32 (faza D, OD-52 = b): „Abonamentul tău”, modulele din licența aplicată (doar administratorul general).
    $router->get('/admin/abonament', [AbonamentController::class, 'arata']);
    // „Verifică acum”: preluarea licenței de la CRM, pe loc (App\Support\LicentaSincronizare; jetonul formularului).
    $router->post('/admin/abonament/verifica', [AbonamentController::class, 'verifica']);
    // Pagina „Pluginuri” (doar administratorul general; docs/PLUGINURI.md, „Pagina Pluginuri”): toate pluginurile de vânzare,
    // cu prețul și starea lor, detaliile unuia (pagina întreagă sau corpul sertarului) și cererea unui plugin, trimisă la CRM.
    $router->get('/admin/pluginuri', [PluginuriController::class, 'lista']);
    $router->get('/admin/pluginuri/{cheie}', [PluginuriController::class, 'detaliu']);
    $router->post('/admin/pluginuri/cere', [PluginuriController::class, 'cere']);
    // WP-35 (IA-05): „Oferte BBD”, toate ofertele cu dată minimă de valabilitate din toate produsele (doar citire).
    $router->get('/admin/products/oferte-bbd', [OferteBbdController::class, 'lista']);
    // Pluginul sertar_oferte (2 dec 2026; App\Support\SertarOferte): Produse → „Sertar oferte”, setările sertarului lateral.
    $router->get('/admin/products/sertar-oferte', [SertarOferteController::class, 'pagina']);
    $router->post('/admin/products/sertar-oferte', [SertarOferteController::class, 'salveaza']);
    // WP-36 (faza D): căutarea în tot adminul (Ctrl+K): JSON pentru fereastra ei, pagina rezultatelor fără JavaScript.
    $router->get('/admin/cauta', [CautareAdminController::class, 'cauta']);
    // WP-37 (B1): verificările panoului SEO (lipsă, prea lung, duplicat; JSON, doar citire), sub paginile fiecărui rol:
    // produsele și listele lor (catalog), articolele (blog), restul (nucleu, administratorul general).
    $router->get('/admin/products/seo-verifica', [SeoAdminController::class, 'verifica']);
    $router->get('/admin/blog/posts/seo-verifica', [SeoAdminController::class, 'verifica']);
    $router->get('/admin/seo/verifica', [SeoAdminController::class, 'verifica']);
    // WP-37 (B1): SEO-ul unei etichete de blog, din Categorii blog (al pluginului blog, /admin/blog/*).
    $router->post('/admin/blog/categories/eticheta-seo', [AdminController::class, 'blogTagSeoUpdate']);
    // WP-38 (B2): Setări → Redirecționări și 404 (nucleu, administratorul general; App\Support\Redirectionari, Jurnal404).
    $router->get('/admin/seo/redirectionari', [RedirectionariController::class, 'lista']);
    $router->get('/admin/seo/redirectionari/export', [RedirectionariController::class, 'export']);
    $router->post('/admin/seo/redirectionari/adauga', [RedirectionariController::class, 'adauga']);
    $router->post('/admin/seo/redirectionari/importa', [RedirectionariController::class, 'importa']);
    $router->post('/admin/seo/redirectionari/pachet', [RedirectionariController::class, 'pachet']);
    $router->post('/admin/seo/redirectionari/{id}/stare', [RedirectionariController::class, 'stare']);
    $router->post('/admin/seo/redirectionari/{id}/sterge', [RedirectionariController::class, 'sterge']);
    $router->get('/admin/seo/404', [RedirectionariController::class, 'jurnal']);
    $router->post('/admin/seo/404/goleste', [RedirectionariController::class, 'goleste404']);
    $router->post('/admin/seo/404/{id}/sterge', [RedirectionariController::class, 'sterge404']);
    // Pluginul pachete_produse (din Biovitality 7391226; App\Support\PacheteProduse): „Schimbă în pachet” din pagina coșului
    // (formularul coșului) și din coșul flotant (JSON).
    $router->post('/cos/schimba-pachet', [PacheteProduseController::class, 'schimbaInCos'], 'fara_magazin_wc');
    $router->post('/api/cart/swap-bundle', [PacheteProduseController::class, 'schimbaInCosApi'], 'fara_magazin_wc');
    // Produse → „Pachete produse” (2 dec 2026): lista pachetelor și editorul lor; salvarea și ștergerea trec pe rutele produsului.
    $router->get('/admin/products/pachete', [PacheteProduseAdminController::class, 'lista']);
    $router->get('/admin/products/pachete/nou', [PacheteProduseAdminController::class, 'nou']);
    $router->get('/admin/products/pachete/{id}', [PacheteProduseAdminController::class, 'editor']);
    // Bifa „Recenziile se pot da și la pachete” (3 dec 2026; App\Support\RecenziiPachete), din lista pachetelor.
    $router->post('/admin/products/pachete/recenzii', [PacheteProduseAdminController::class, 'salveazaRecenzii']);
    // Produse → „Cutii de promoție” (decembrie 2026, pluginul catalog; App\Support\DesignuriProduse): cutiile grilei magazinului
    // în designul „mixt” ({{shop_catalog|design=mixt}}).
    $router->get('/admin/products/cutii-promo', [CutiiPromoAdminController::class, 'pagina']);
    $router->post('/admin/products/cutii-promo', [CutiiPromoAdminController::class, 'salveaza']);
    // Pluginul automatizari (26 nov 2026; App\Support\Automatizari\*): Marketing → Automatizări newsletter (lista, șabloanele,
    // editorul vizual, pornirea și oprirea, copia, ștergerea, emailul de test) și, mereu deschise, pixelul și linkurile de clic
    // din emailurile trimise de un flux.
    $router->get('/admin/automatizari', [AutomatizariController::class, 'lista']);
    $router->post('/admin/automatizari/noua', [AutomatizariController::class, 'noua']);
    $router->get('/admin/automatizari/{id}', [AutomatizariController::class, 'editor']);
    $router->get('/admin/automatizari/{id}/previzualizare', [AutomatizariController::class, 'previzualizare']);
    // Statisticile unei automatizări (3 dec 2026): cifrele, emailurile pe pași, cine a intrat, a deschis, a dat clic (doar citiri).
    $router->get('/admin/automatizari/{id}/statistici', [AutomatizariController::class, 'statistici']);
    $router->post('/admin/automatizari/{id}/salveaza', [AutomatizariController::class, 'salveaza']);
    $router->post('/admin/automatizari/{id}/stare', [AutomatizariController::class, 'stare']);
    $router->post('/admin/automatizari/{id}/duplica', [AutomatizariController::class, 'duplica']);
    $router->post('/admin/automatizari/{id}/sterge', [AutomatizariController::class, 'sterge']);
    $router->post('/admin/automatizari/{id}/email-nou', [AutomatizariController::class, 'emailNou']);
    $router->post('/admin/automatizari/{id}/email-test', [AutomatizariController::class, 'emailTest']);
    $router->post('/admin/automatizari/{id}/eticheta', [AutomatizariController::class, 'eticheta']);
    $router->get('/automatizari/d/{trimitere}/{token}', [AutomatizariController::class, 'deschidere']);
    $router->get('/automatizari/c/{trimitere}/{token}', [AutomatizariController::class, 'clic']);
    // Linkul „Nu mai vreau aceste emailuri” al emailurilor de serviciu (semnat; pagina cu butonul și POST-ul lui, și cel „cu un
    // clic” al clientului de email). Mereu deschis: linkurile din emailurile trimise merg și cu pluginul oprit.
    $router->get('/automatizari/oprire/{tip}/{amprenta}/{token}', [AutomatizariController::class, 'oprire']);
    $router->post('/automatizari/oprire/{tip}/{amprenta}/{token}', [AutomatizariController::class, 'oprire']);
    // Pluginul campanii (5 nov 2026, pentru Biovitality; App\Support\Campanii): pagina de deschidere a campaniei active și
    // Marketing → Campanii pe site (administratorul general).
    $router->get('/campanie/{slug}', [CampaniiController::class, 'pagina']);
    $router->get('/admin/campanii', [CampaniiController::class, 'lista']);
    $router->get('/admin/campanii/noua', [CampaniiController::class, 'noua']);
    $router->post('/admin/campanii/salveaza', [CampaniiController::class, 'salveaza']);
    $router->get('/admin/campanii/{id}', [CampaniiController::class, 'editeaza']);
    $router->post('/admin/campanii/{id}/sterge', [CampaniiController::class, 'sterge']);
    // Pluginul cadouri_checkout (2 dec 2026; App\Support\CadouriCheckout): alegerea cadoului din coș și din checkout (formularul
    // sau JSON, jetonul sesiunii) și Marketing → Cadouri (administratorul general).
    $router->post('/cos/cadou', [CadouriController::class, 'alege'], 'fara_magazin_wc');
    $router->get('/admin/cadouri', [CadouriController::class, 'lista']);
    $router->get('/admin/cadouri/nou', [CadouriController::class, 'nou']);
    $router->post('/admin/cadouri/salveaza', [CadouriController::class, 'salveaza']);
    // Textele blocului de pe site (titlul, subtitlul, mesajul alegerii, butoanele checkout-ului), din lista cadourilor.
    $router->post('/admin/cadouri/texte', [CadouriController::class, 'texte']);
    $router->get('/admin/cadouri/{id}', [CadouriController::class, 'editeaza']);
    $router->post('/admin/cadouri/{id}/sterge', [CadouriController::class, 'sterge']);
    // Pluginul fisiere_cloud (din Biovitality; App\Http\Controllers\FisiereCloudController, DesktopApiController): Setări → bunny.net,
    // Conținut → bunny.net (fișierele zonei, lacătele, versiunile, parolele pe foldere), Aplicația de desktop și API-ul aplicației
    // Windows (autentificare cu cheie de aplicație, nu cu sesiune; adresele și răspunsurile codului Biovitality, neschimbate).
    $router->get('/admin/settings/bunny', [FisiereCloudController::class, 'bunnySettingsForm']);
    $router->post('/admin/settings/bunny', [FisiereCloudController::class, 'bunnySettingsSave']);
    $router->post('/admin/settings/bunny/use-zone', [FisiereCloudController::class, 'bunnySettingsUseZone']);
    $router->get('/api/desktop/ping', [DesktopApiController::class, 'ping']);
    $router->get('/api/desktop/files', [DesktopApiController::class, 'listFiles']);
    $router->get('/api/desktop/locks', [DesktopApiController::class, 'locks']);
    $router->get('/api/desktop/download', [DesktopApiController::class, 'download']);
    $router->post('/api/desktop/checkout', [DesktopApiController::class, 'checkout']);
    $router->post('/api/desktop/upload', [DesktopApiController::class, 'upload']);
    $router->post('/api/desktop/release', [DesktopApiController::class, 'release']);
    $router->post('/api/desktop/release-all', [DesktopApiController::class, 'releaseAll']);
    $router->post('/api/desktop/upload-new', [DesktopApiController::class, 'uploadNew']);
    $router->post('/api/desktop/rename', [DesktopApiController::class, 'rename']);
    $router->post('/api/desktop/folders', [DesktopApiController::class, 'createFolder']);
    $router->post('/api/desktop/delete', [DesktopApiController::class, 'delete']);
    $router->post('/api/desktop/folders/unlock', [DesktopApiController::class, 'unlockFolder']);
    $router->post('/api/desktop/folders/lock', [DesktopApiController::class, 'lockFolder']);
    $router->get('/admin/bunny', [FisiereCloudController::class, 'bunnyMedia']);
    $router->post('/admin/bunny/upload', [FisiereCloudController::class, 'bunnyUpload']);
    $router->post('/admin/bunny/folders', [FisiereCloudController::class, 'bunnyCreateFolder']);
    $router->post('/admin/bunny/delete', [FisiereCloudController::class, 'bunnyDelete']);
    $router->post('/admin/bunny/import', [FisiereCloudController::class, 'bunnyImportToGallery']);
    $router->get('/admin/bunny/app', [FisiereCloudController::class, 'bunnyAppAccess']);
    $router->post('/admin/bunny/app/tokens', [FisiereCloudController::class, 'bunnyAppTokenCreate']);
    $router->post('/admin/bunny/app/tokens/revoke', [FisiereCloudController::class, 'bunnyAppTokenRevoke']);
    $router->get('/admin/bunny/download', [FisiereCloudController::class, 'bunnyDownload']);
    $router->post('/admin/bunny/checkout', [FisiereCloudController::class, 'bunnyCheckout']);
    $router->post('/admin/bunny/release', [FisiereCloudController::class, 'bunnyRelease']);
    $router->post('/admin/bunny/replace', [FisiereCloudController::class, 'bunnyReplace']);
    $router->post('/admin/bunny/rename', [FisiereCloudController::class, 'bunnyRename']);
    $router->post('/admin/bunny/folders/protect', [FisiereCloudController::class, 'bunnyFolderProtect']);
    $router->post('/admin/bunny/folders/unprotect', [FisiereCloudController::class, 'bunnyFolderUnprotect']);
    $router->post('/admin/bunny/folders/unlock', [FisiereCloudController::class, 'bunnyFolderUnlock']);
    $router->post('/admin/bunny/folders/lock', [FisiereCloudController::class, 'bunnyFolderLock']);
    // Pluginul concurenta (din Biovitality; App\Http\Controllers\ConcurentaController): Produse → Analiza competiție.
    $router->get('/admin/competition/export', [ConcurentaController::class, 'competitionExport']);
    $router->get('/admin/competition', [ConcurentaController::class, 'competition']);
    $router->post('/admin/competition/partners', [ConcurentaController::class, 'competitionPartnerSave']);
    $router->post('/admin/competition/partners/{id}/delete', [ConcurentaController::class, 'competitionPartnerDelete']);
    $router->post('/admin/competition/cell', [ConcurentaController::class, 'competitionCellSave']);
    $router->post('/admin/competition/save-all', [ConcurentaController::class, 'competitionSaveAll']);
    $router->post('/admin/competition/clear', [ConcurentaController::class, 'competitionClear']);
    // Pluginul statistici (8 nov 2026; App\Support\Statistici): evenimentul scriptului paginilor (îl ia de obicei public/index.php
    // înaintea sesiunii; aici doar dacă ajunge la router) și Rapoarte → Statistici.
    $router->post('/api/statistici', [StatisticiController::class, 'eveniment']);
    $router->get('/admin/statistici', [StatisticiController::class, 'tablou']);
    $router->get('/admin/statistici/acum', [StatisticiController::class, 'acum']);
    $router->get('/admin/statistici/export', [StatisticiController::class, 'export']);
    $router->get('/admin/statistici/impact', [StatisticiController::class, 'impact']);
    $router->get('/admin/statistici/setari', [StatisticiController::class, 'setari']);
    $router->post('/admin/statistici/setari', [StatisticiController::class, 'setari']);
    // Etapa 4: pluginul donatii (din vertij; App\Http\Controllers\DonatiiController), aceleași adrese ca în vertij: plata din
    // sertarul „SUSȚINE”, oprirea donației lunare din cont, Admin → Donații și Setări donații.
    $router->post('/api/donations/intent', [DonatiiController::class, 'intent']);
    $router->post('/contul-meu/donatii/opreste', [DonatiiController::class, 'opreste'], 'fara_magazin_wc');
    $router->get('/admin/donations', [DonatiiController::class, 'lista']);
    $router->get('/admin/settings/donations', [DonatiiController::class, 'setari']);
    $router->post('/admin/settings/donations', [DonatiiController::class, 'setariSalveaza']);
    // Etapa 4: pluginul membri (din vertij; App\Http\Controllers\MembriController), aceleași adrese ca în vertij. Linkul de
    // confirmare al unei cereri (/cont/confirmare/{token}) e al nucleului, care îl dă pluginului (ConfirmareEmailController).
    $router->get('/cont/verifica-email', [MembriController::class, 'verificaEmail']);
    $router->post('/cont/retrimite-confirmarea', [MembriController::class, 'retrimite']);
    $router->post('/contul-meu/poza', [MembriController::class, 'poza'], 'fara_magazin_wc');
    $router->post('/contul-meu/activare', [MembriController::class, 'activare'], 'fara_magazin_wc');
    $router->get('/contul-meu/activare/retur', [MembriController::class, 'activareRetur']);
    $router->get('/contul-meu/cerere-noua', [MembriController::class, 'cerereNoua'], 'fara_magazin_wc');
    $router->post('/contul-meu/cerere-noua', [MembriController::class, 'cerereNouaTrimite'], 'fara_magazin_wc');
    $router->get('/admin/accounts/professions', [MembriController::class, 'profesii']);
    $router->post('/admin/accounts/professions', [MembriController::class, 'profesiiSalveaza']);
    $router->post('/admin/accounts/professions/fields', [MembriController::class, 'campuriSalveaza']);
    $router->get('/admin/accounts/verifications', [MembriController::class, 'cereri']);
    $router->get('/admin/accounts/verifications/{id}', [MembriController::class, 'cerere']);
    $router->post('/admin/accounts/verifications/{id}/decision', [MembriController::class, 'decizie']);
    $router->post('/admin/accounts/verifications/{id}/extend', [MembriController::class, 'prelungeste']);
    $router->get('/admin/accounts/documents/{id}', [MembriController::class, 'document']);
    $router->get('/admin/accounts/settings', [MembriController::class, 'setari']);
    $router->post('/admin/accounts/settings', [MembriController::class, 'setariSalveaza']);
    $router->get('/{slug*}', [SiteController::class, 'customPage']);
};
