<?php

declare(strict_types=1);

/**
 * Catalogul pluginurilor: singurul loc în care scrie ce plugin are fiecare
 * bucată de site (rute, meniu, pagini, cronuri, tabele).
 *
 * Ce plugin e pornit pe un site NU se hotărăște aici, ci în licența semnată de
 * CRM (`storage/licenta/licenta.json`, vezi `App\Support\Licenta`). Aici e doar
 * harta: „ruta asta e a magazinului”, „intrarea asta din meniu e a blogului”.
 *
 * Câmpurile unui plugin:
 *  - nume, descriere: textele în română (pentru CRM și pentru oameni);
 *  - categorie: cheia grupului din `categorii` (mai jos) în care apare pluginul pe pagina „Pluginuri” a adminului și pe
 *    andaxi.ro (aceleași chei în CRM și pe andaxi.ro); obligatorie pentru toate;
 *  - scurt: o propoziție pentru client, cel mult 90 de caractere („Pe scurt” pe pagina „Pluginuri”);
 *  - ce_poti_face: 3–5 rânduri pentru client, fiecare cel mult 120 de caractere („Ce poți face”). Unealta internă are
 *    `'scurt' => ''` și `'ce_poti_face' => []` (nu se arată nicăieri). Le verifică `tools/dev/verifica-rute.php`, iar
 *    CRM-ul le preia în catalogul lui (`server/scripts/catalog-cms.php`);
 *  - necesita: de ce alte pluginuri are nevoie; o listă în listă înseamnă
 *    „cel puțin unul dintre” (ex. linkul de plată merge cu oricare plată cu cardul);
 *  - bani: pluginul atinge bani (comenzi, plăți, donații). La CRM: trece în
 *    „oprit” cel mai devreme după 30 de zile de „se oprește”;
 *  - intern: unealtă doar pentru ANDAXI, nu se vinde niciodată;
 *  - client: funcție făcută pentru un singur client (devenită plugin ca oricare altul);
 *  - portat: false = pluginul există în alt site și codul lui nu e încă adus aici
 *    (sursa spune de unde vine); până atunci nu are nicio rută, meniu sau cron;
 *  - rute_admin, rute_publice: rutele pluginului. Un tipar fără „/*” la final e
 *    o rută exactă; cu „/*” acoperă ruta și tot ce e sub ea. Se poate pune metoda
 *    în față („POST /cale”). Parametrii se scriu ca în router („{id}”), numele lor
 *    nu contează. Câștigă declarația cea mai precisă (ex. `/admin/products/reviews/*`
 *    a recenziilor bate `/admin/products/*` a catalogului);
 *  - rute_conditionate: rutele cu o condiție (Router::CONDITII), pe condiții: `['magazin_wc' => ['/product/*']]`. O declarație
 *    de aici contează doar pe un site cu condiția ei (Plugins::declaratiiPentru): pe celelalte site-uri rutele ei nu există, iar
 *    adresele lor (ajunse la pagina generală) rămân ale cui erau, deci linkurile, paginile din bază și garda nu se schimbă.
 *    verifica-rute.php cere ca o declarație condiționată să fie cea câștigătoare doar pentru rute cu aceeași condiție;
 *  - stripe_evenimente, stripe_evenimente_conditionate: evenimentele Stripe pe care le cere pluginul (Setări plăți, verificarea
 *    webhook-ului; StripeEvenimente::ceruteDePluginuri); cele condiționate, doar pe un site cu condiția lor;
 *  - rute_mereu_deschise: adrese la care răspund procesatorii de plăți, ERP-ul sau
 *    linkurile din emailurile deja trimise. Răspund ORICE stare ar avea pluginul
 *    (cu pluginul oprit, cererea se notează în jurnal), altfel o plată sau o
 *    notificare deja pornită s-ar pierde;
 *  - pagini: pagini din baza de date (slug) care sunt ale pluginului;
 *  - tokenuri: codurile din paginile scrise în admin („{{shop_catalog}}”,
 *    „{{latest_posts:3}}” …) care afișează bucăți ale pluginului. Cu pluginul
 *    oprit, codul se scoate din pagină (Plugins::curataTokenuri);
 *  - meniu: intrările lui din meniul adminului (grup, ordine în grup, etichetă,
 *    adresă, iconiță, regula „activ”: listă de prefixe sau o funcție);
 *  - cron: scripturile lui programate și ce stare cer: „vizibil” (pornit sau se
 *    oprește: termină ce e în curs) sau „pornit” (pornește ceva nou);
 *  - tabele: unde stau datele lui (nu se șterg niciodată): „tabel” sau
 *    „tabel.coloană*” (coloanele unui plugin pe tabelul altuia, ex. `orders.fan_*`).
 *
 * Verificare: `tools/dev/verifica-rute.php` cere ca fiecare rută din router să
 * aibă aici un proprietar (nucleu sau plugin) și fiecare declarație să
 * corespundă unei rute. `tools/dev/verifica-migrari.php` cere ca fiecare tabel,
 * coloană și index pe care îl face o migrare să fie, după `tabele`, al
 * proprietarului ei (dosarul ei din database/migrari/).
 */

// Regula „activ” pentru intrările din meniu care nu sunt simple prefixe.
// Primește verificatorul de prefixe al meniului, calea curentă și tab-ul din URL (null dacă lipsește).
$activExact = static fn (string ...$cai): Closure => static fn (callable $prefix, string $cale, ?string $tab): bool => in_array($cale, $cai, true);
$activTab = static fn (string $tabCerut): Closure => static fn (callable $prefix, string $cale, ?string $tab): bool
    => $prefix(['/admin/emails/newsletters']) && ($tab ?? 'templates') === $tabCerut;

return [
    /**
     * Ordinea din meniul adminului (WP-30, faza D: cele opt grupuri ale machetelor „B — Compact” și ale inventarului din
     * docs/ARHITECTURA-ADMIN.md). „link” = o singură intrare pe primul nivel; „grup” = grup care se deschide, cu intrările
     * pluginurilor în el. Un grup fără nicio intrare vizibilă nu apare deloc, iar unul cu o singură intrare vizibilă (pentru
     * licența site-ului și rolul adminului) apare ca un singur link, cu numele intrării (de exemplu „Cereri de ofertă” pe un
     * catalog fără magazin). „deschis”: adresele (prefixe) la care grupul stă deschis, pe lângă paginile intrărilor lui.
     * WP-30 înlocuiește grupurile de până atunci (Utilizatori, Magazin, Configurare, Blog, Setări email, Email-uri) și
     * eticheta „Produse” a grupului Magazin fără magazin (GR-14c, OD-25).
     */
    'meniu_admin' => [
        ['cheie' => 'acasa', 'tip' => 'link'],
        ['cheie' => 'comenzi', 'tip' => 'grup', 'eticheta' => 'Comenzi', 'icon' => 'orders',
            'deschis' => ['/admin/orders', '/admin/cereri-oferta']],
        ['cheie' => 'produse', 'tip' => 'grup', 'eticheta' => 'Produse', 'icon' => 'products',
            'deschis' => ['/admin/products', '/admin/categories', '/admin/promo-products']],
        ['cheie' => 'clienti', 'tip' => 'grup', 'eticheta' => 'Clienți', 'icon' => 'users',
            'deschis' => ['/admin/users/settings', '/admin/users/gdpr-agreements', '/admin/pages/gdpr-agreements']],
        ['cheie' => 'marketing', 'tip' => 'grup', 'eticheta' => 'Marketing', 'icon' => 'coupon',
            'deschis' => ['/admin/coupons', '/admin/users/points', '/admin/emails/automation', '/admin/emails/builder', '/admin/campanii',
                '/admin/cadouri']],
        ['cheie' => 'continut', 'tip' => 'grup', 'eticheta' => 'Conținut', 'icon' => 'pages',
            'deschis' => ['/admin/pages', '/admin/blog', '/admin/gallery', '/admin/design']],
        ['cheie' => 'rapoarte', 'tip' => 'grup', 'eticheta' => 'Rapoarte', 'icon' => 'stats',
            'deschis' => ['/admin/activity-log', '/admin/users/security', '/admin/statistici']],
        ['cheie' => 'setari', 'tip' => 'grup', 'eticheta' => 'Setări', 'icon' => 'settings',
            'deschis' => ['/admin/settings', '/admin/emails/sender', '/admin/emails/test']],
    ],

    /**
     * Categoriile pluginurilor, în ordinea în care apar pe pagina „Pluginuri” a adminului (/admin/pluginuri): cheia fixă
     * (aceeași în CRM și pe andaxi.ro) și numele în română. Fiecare plugin își spune categoria în `categorie`.
     */
    'categorii' => [
        'produse' => 'Produse și vânzare',
        'plati' => 'Plăți și livrare',
        'clienti' => 'Clienți și marketing',
        'continut' => 'Conținut și comunitate',
        'analiza' => 'Analiză și legături',
    ],

    /** Ce are orice site, indiferent de licență. */
    'nucleu' => [
        'nume' => 'Nucleu',
        'descriere' => 'Pagini cu editor și SEO, antet, subsol și meniu, galerie, harta site-ului, modul „Revenim în curând”, '
            . 'memoria rapidă, bannerul de cookie cu Google și Clarity după acord, trimiterea emailurilor cu istoric, '
            . 'formularul de contact, administratori cu roluri și jurnal, protecția anti-robot, popupul de anunț.',
        'rute_admin' => [
            '/admin', '/admin/login', '/admin/logout',
            '/admin/settings/store', '/admin/settings/admins', '/admin/settings/google',
            '/admin/activity-log',
            '/admin/pages/*', '/admin/gallery/*', '/admin/design/*',
            '/admin/emails', '/admin/emails/test', '/admin/emails/history/*', '/admin/emails/contact-recipients',
            // WP-31: pagina de probă a componentelor adminului (faza D).
            '/admin/componente',
            // WP-32: „Abonamentul tău” (modulele din licență); „Verifică acum”, preluarea licenței de la CRM.
            '/admin/abonament', 'POST /admin/abonament/verifica',
            // Pagina „Pluginuri” (doar administratorul general): toate pluginurile de vânzare, cu prețul și starea lor, detaliile
            // unuia și cererea unui plugin (POST /admin/pluginuri/cere, trimisă la CRM).
            '/admin/pluginuri', '/admin/pluginuri/*',
            // WP-36: căutarea în tot adminul (fiecare rol vede doar sursele lui; App\Support\CautareAdmin).
            '/admin/cauta',
            // WP-37, WP-38: SEO-ul nucleului (verificările panoului SEO; managerul redirecționărilor și jurnalul 404).
            '/admin/seo/*',
        ],
        // /_andaxi/*: adresele platformei (pingul monitorizării; în Etapa 2 și preluarea licenței).
        'rute_publice' => ['/', '/health', '/_andaxi/*', '/robots\.txt', '/sitemap\.xml', '/sitemap-{tip}\.xml', '/contact/*', '/{slug*}'],
        'meniu' => [
            // WP-30: „Acasă” (machetele), activă doar pe pagina ei.
            ['grup' => 'acasa', 'ordine' => 10, 'eticheta' => 'Acasă', 'href' => '/admin', 'icon' => 'dashboard',
                'activ' => $activExact('/admin')],
            // Încercările de înregistrare (conturi de clienți) și de comandă (magazin), cu protecția anti-robot.
            ['grup' => 'rapoarte', 'ordine' => 20, 'eticheta' => 'Încercări de înregistrare și comandă', 'href' => '/admin/users/security',
                'icon' => 'shield', 'activ' => ['/admin/users/security'], 'oricare_din' => ['magazin', 'conturi_clienti'],
                // WP-35 (IA-10): fără magazin sunt doar înregistrări, fără conturi de clienți doar comenzi.
                'eticheta_fara' => ['magazin' => 'Încercări de înregistrare', 'conturi_clienti' => 'Încercări de comandă']],
            // Pagina e a nucleului (SEO, cache, mentenanță…); fără magazin pe site se numește „Setări site”.
            ['grup' => 'setari', 'ordine' => 10, 'eticheta' => 'Setări magazin', 'href' => '/admin/settings/store',
                'icon' => 'settings', 'activ' => ['/admin/settings/store', '/admin/settings/google'], 'eticheta_fara' => ['magazin' => 'Setări site']],
            // WP-35 (IA-04): „Google” nu mai are intrare: e partea „Google” a tab-ului „SEO și Google” din Setări magazin / site.
            ['grup' => 'setari', 'ordine' => 110, 'eticheta' => 'Administratori', 'href' => '/admin/settings/admins',
                'icon' => 'users', 'activ' => ['/admin/settings/admins']],
            // WP-32 (OD-52 = b): modulele site-ului, din licența aplicată.
            // WP-38 (B2): harta adreselor vechi și jurnalul 404 (o pagină cu două părți).
            ['grup' => 'setari', 'ordine' => 15, 'eticheta' => 'Redirecționări și 404', 'href' => '/admin/seo/redirectionari',
                'icon' => 'pages', 'activ' => ['/admin/seo/redirectionari', '/admin/seo/404']],
            ['grup' => 'setari', 'ordine' => 120, 'eticheta' => 'Abonamentul tău', 'href' => '/admin/abonament',
                'icon' => 'shield', 'activ' => ['/admin/abonament']],
            ['grup' => 'rapoarte', 'ordine' => 10, 'eticheta' => 'Jurnal activitate', 'href' => '/admin/activity-log',
                'icon' => 'shield', 'activ' => ['/admin/activity-log']],
            ['grup' => 'continut', 'ordine' => 10, 'eticheta' => 'Pagini', 'href' => '/admin/pages', 'icon' => 'pages',
                'activ' => ['/admin/pages']],
            ['grup' => 'continut', 'ordine' => 60, 'eticheta' => 'Galerie', 'href' => '/admin/gallery', 'icon' => 'gallery',
                'activ' => ['/admin/gallery']],
            ['grup' => 'continut', 'ordine' => 70, 'eticheta' => 'Antet, subsol și meniu', 'href' => '/admin/design',
                'icon' => 'design', 'activ' => ['/admin/design']],
            ['grup' => 'setari', 'ordine' => 80, 'eticheta' => 'Setări trimitere', 'href' => '/admin/emails/sender',
                'icon' => 'emails', 'activ' => ['/admin/emails/sender']],
            ['grup' => 'setari', 'ordine' => 90, 'eticheta' => 'Trimite email test', 'href' => '/admin/emails/test',
                'icon' => 'orders', 'activ' => ['/admin/emails/test'], 'icon_fara' => ['magazin' => 'emails']],
            ['grup' => 'clienti', 'ordine' => 40, 'eticheta' => 'Mesaje de contact',
                'href' => '/admin/emails/newsletters?tab=contact_forms', 'icon' => 'emails', 'activ' => $activTab('contact_forms')],
            ['grup' => 'rapoarte', 'ordine' => 40, 'eticheta' => 'Emailuri trimise',
                'href' => '/admin/emails/newsletters?tab=history', 'icon' => 'emails', 'activ' => $activTab('history')],
        ],
        'tabele' => ['admins', 'settings', 'pages', 'seo_pages', 'gallery_images', 'gallery_folders', 'contact_form_messages',
            'email_send_history', 'email_send_bodies', 'admin_activity_log', 'checkout_submit_logs', 'register_submit_logs',
            // WP-24 (VT-X2): fanionul „doar pentru membri” al articolelor e al nucleului (poarta, App\Support\AccesMembri),
            // nu al blogului (migrarea nucleu/0034).
            'blog_posts.requires_active_account',
            // WP-38 (B2): redirecționările site-ului și jurnalul 404 (nucleu/0046, nucleu/0047; docs/SEO.md §2).
            'seo_redirects', 'seo_404_log',
            // Adoptarea WordPress: amprentele importului (nucleu/0068; reimportul nu scrie peste munca oamenilor), harta
            // WordPress pe ID-uri a stratului de adrese (nucleu/0069; App\Support\WpCompat\Harta) și paginile capturate
            // (nucleu/0070; App\Support\ImportWordPress\ScriereCapturata, App\Support\CadruCapturat).
            'import_amprente', 'wp_harta', 'pagini_capturate', 'fragmente_capturate', 'raspunsuri_inghetate', 'formulare_compat',
            'galerii_capturate', 'galerii_capturate_elemente',
            // Rapoartele CSP ale cadrului capturat (nucleu/0071; App\Support\RaportCsp): numărătorile pe zi.
            'rapoarte_csp',
            // Regiunile dinamice ale documentelor capturate (nucleu/0072; App\Support\CadruCapturat\Regiuni): octeții capturați ai
            // fiecărei regiuni (dovada randatorului), scriși de import.
            'regiuni_capturate',
            // Limita zilnică a SMTP-ului (nucleu/0083, App\Support\LimitaSmtp): câte emailuri au plecat în fiecare zi.
            'email_trimise_zilnic'],
    ],

    'pluginuri' => [
        'catalog' => [
            'nume' => 'Catalog produse',
            'descriere' => 'Produse, categorii, câmpuri suplimentare, șabloane de pagină de produs, mărci, etichete și căutare.',
            'categorie' => 'produse',
            'scurt' => 'Produsele tale pe site, pe categorii, cu filtre și căutare.',
            'ce_poti_face' => [
                'Adaugi produse cu poze, preț, descriere și câmpuri proprii.',
                'Le așezi pe categorii, mărci și etichete.',
                'Vizitatorii găsesc repede ce caută, cu filtre și căutare.',
                'Îți arăți oferta și fără coș de cumpărături.',
            ],
            'necesita' => [],
            'rute_admin' => ['/admin/products/*', '/admin/categories/*'],
            'rute_publice' => ['/magazin', '/categorie/*', '/marca/*', '/eticheta/*', '/produs/*',
                '/api/products/*', '/api/search/*', '/api/shop/*'],
            // Magazinul în forma WooCommerce (wp-compat.json → magazin_wc, docs/MAGAZIN-WC.md): pagina produsului la adresa
            // WooCommerce; ruta are condiția magazin_wc (Router::CONDITII), deci pe celelalte site-uri nu există.
            'rute_conditionate' => ['magazin_wc' => ['/product/*']],
            // WP-19: produsele unui șablon de produs (C14e) și produsele unei pagini de serviciu (GR-17).
            'tokenuri' => ['shop_catalog', 'shop_category', 'shop_title', 'featured_products', 'product_categories',
                'products_by_template', 'produse_serviciu', 'produse'],
            'meniu' => [
                ['grup' => 'produse', 'ordine' => 10, 'eticheta' => 'Produse', 'href' => '/admin/products', 'icon' => 'products',
                    'activ' => $activExact('/admin/products')],
                ['grup' => 'produse', 'ordine' => 20, 'eticheta' => 'Categorii produse', 'href' => '/admin/categories',
                    'icon' => 'categories', 'activ' => ['/admin/categories']],
                // WP-35 (IA-02): câmpurile suplimentare și șabloanele produselor sunt o pagină cu două tab-uri (ambele adrese rămân).
                ['grup' => 'produse', 'ordine' => 30, 'eticheta' => 'Câmpuri și șabloane', 'href' => '/admin/products/fields',
                    'icon' => 'design', 'activ' => ['/admin/products/fields', '/admin/products/templates']],
                // Decembrie 2026: cutiile de promoție ale grilei magazinului ({{shop_catalog|design=mixt}}; CutiiPromoAdminController).
                ['grup' => 'produse', 'ordine' => 35, 'eticheta' => 'Cutii de promoție', 'href' => '/admin/products/cutii-promo',
                    'icon' => 'design', 'activ' => ['/admin/products/cutii-promo']],
            ],
            'tabele' => ['products', 'product_categories', 'product_category_links', 'product_extra_fields',
                'product_extra_field_values', 'product_templates', 'product_template_fields',
                // WP-37 (B1): mărcile și etichetele ca entități (migrarea catalog/0042; App\Support\MarciEtichete).
                'product_brands', 'product_tags', 'product_tag_links'],
        ],

        'magazin' => [
            'nume' => 'Magazin online',
            'descriere' => 'Coș, finalizarea comenzii (checkout), comenzi, plata ramburs și prin ordin de plată, emailurile de comandă, '
                . 'coșul abandonat și coșul flotant, avertismentul pe produs (ex. refrigerat) și fluxul de produse pentru Google Merchant Center.',
            'categorie' => 'produse',
            'scurt' => 'Coș de cumpărături și comenzi online, cu plata la livrare sau prin transfer.',
            'ce_poti_face' => [
                'Clienții pun produse în coș și plasează singuri comanda.',
                'Primești comenzile în admin și le urmărești până la livrare.',
                'Clientul primește singur emailurile despre comandă.',
                'Încasezi ramburs sau prin ordin de plată; pentru card adaugi un plugin de plată.',
                'Le amintești clienților de coșul abandonat.',
            ],
            'necesita' => ['catalog'],
            'bani' => true,
            // WP-25 (VT-X1): evenimentele Stripe pe care le procesează (App\Support\StripeEvenimente; Setări plăți le cere
            // în endpoint-ul de webhook al contului).
            'stripe_evenimente' => ['checkout.session.completed', 'checkout.session.async_payment_succeeded',
                'checkout.session.async_payment_failed', 'checkout.session.expired', 'payment_intent.succeeded', 'payment_intent.payment_failed'],
            'rute_admin' => ['/admin/orders/*', '/admin/settings/floating-cart'],
            // Fluxul Merchant Center are prețuri și disponibilitate: e al magazinului, nu al catalogului (WP-R).
            'rute_publice' => ['/cos/*', '/api/cart/*', '/api/checkout/*', '/checkout', '/checkout/succes/*', '/feed/google-merchant\.xml'],
            // Magazinul în forma WooCommerce (wp-compat.json → magazin_wc, docs/MAGAZIN-WC.md; rutele au condiția magazin_wc):
            // adăugarea în coș fără JavaScript de pe pagina produsului, comanda primită, plata unei comenzi, cererile scripturilor.
            'rute_conditionate' => ['magazin_wc' => ['POST /product/*', '/checkout/order-received/*', '/checkout/order-pay/*', '/api/wc/*']],
            // Evenimentele în plus ale magazinului WooCommerce (specificația plății, §5.9.2): plata în curs, rambursările și disputele,
            // doar pe un site cu magazin_wc, ca verificarea webhook-ului pe celelalte site-uri să rămână aceeași.
            'stripe_evenimente_conditionate' => ['magazin_wc' => ['payment_intent.processing', 'charge.refunded', 'charge.refund.updated',
                'charge.dispute.created', 'charge.dispute.closed']],
            // EuPlătesc trimite clientul înapoi prin POST, cu rezultatul semnat al plății.
            'rute_mereu_deschise' => ['POST /checkout/succes/{orderNumber}'],
            'pagini' => ['checkout/succes'],
            'tokenuri' => ['cart_form', 'checkout_form', 'checkout_success_order_info', 'cart_count'],
            'meniu' => [
                ['grup' => 'comenzi', 'ordine' => 10, 'eticheta' => 'Comenzi', 'href' => '/admin/orders', 'icon' => 'orders',
                    'activ' => $activExact('/admin/orders', '/admin/orders/trash')],
                // WP-40 (B9): comenzile pe săptămâni și pe surse (Google, reclamă, email, alt site, direct).
                ['grup' => 'rapoarte', 'ordine' => 15, 'eticheta' => 'Sursa comenzilor', 'href' => '/admin/orders/sursa-comenzilor', 'icon' => 'stats',
                    'activ' => ['/admin/orders/sursa-comenzilor']],
                ['grup' => 'setari', 'ordine' => 50, 'eticheta' => 'Coș flotant', 'href' => '/admin/settings/floating-cart',
                    'icon' => 'store', 'activ' => ['/admin/settings/floating-cart']],
                // Pagina de plăți are și ordinul de plată (al magazinului), și procesatorii de card.
                ['grup' => 'setari', 'ordine' => 20, 'eticheta' => 'Setări plăți', 'href' => '/admin/settings/payments',
                    'icon' => 'payments', 'activ' => ['/admin/settings/payments'],
                    'oricare_din' => ['magazin', 'plata_stripe', 'plata_euplatesc', 'plata_bt']],
                ['grup' => 'marketing', 'ordine' => 80, 'eticheta' => 'Automatizări', 'href' => '/admin/emails/automation',
                    'icon' => 'automation', 'activ' => ['/admin/emails/automation']],
                ['grup' => 'setari', 'ordine' => 70, 'eticheta' => 'Emailuri de comandă',
                    'href' => '/admin/emails/newsletters?tab=ecommerce', 'icon' => 'orders', 'activ' => $activTab('ecommerce')],
            ],
            // Emailurile de coș abandonat invită clientul să termine comanda: nu și cu checkout-ul închis.
            'cron' => ['scripts/abandoned-cart-emails.php' => 'pornit'],
            // Avertismentul pe produs (WP-R, din Bioscem 0582ce9): textele pe produs și ce a confirmat clientul pe comandă.
            // Transportul gratuit pe produs (WP-20, C14a, din Biovitality): coloana magazinului în tabelul catalogului.
            'tabele' => ['orders', 'order_items', 'email_logs', 'cart_abandonments', 'product_warnings', 'order_product_warnings',
                'products.free_shipping',
                // Magazinul în forma WooCommerce (migrarea rezervată magazin/0074, docs/MAGAZIN-WC.md): metadatele rândurilor comenzii
                // și istoricul comenzii.
                'order_item_meta', 'order_notes'],
        ],

        'livrare_fan' => [
            'nume' => 'Livrare FAN Courier',
            'descriere' => 'Tarif, AWB, urmărirea coletelor, FANbox și nomenclatorul de localități și străzi FAN.',
            'categorie' => 'plati',
            'scurt' => 'Livrare prin FAN Courier, cu AWB făcut automat și FANbox.',
            'ce_poti_face' => [
                'Costul livrării apare singur în coș.',
                'Clientul alege livrare la adresă sau la un FANbox.',
                'Faci AWB-ul din admin, fără să-l scrii de mână.',
                'Clientul își urmărește coletul.',
            ],
            'necesita' => ['magazin'],
            'rute_admin' => ['/admin/settings/shipping/*', '/admin/orders/{id}/fan-awb', '/admin/orders/{id}/fan-awb-preview',
                '/admin/orders/{id}/fan-tracking', '/admin/orders/{id}/fanbox',
                // Ridicarea personală de la sediu (portul 807058e): anunțul „Gata de ridicare” din Comenzi.
                'POST /admin/orders/{id}/gata-de-ridicare'],
            'rute_publice' => ['/api/fan/*'],
            'meniu' => [
                ['grup' => 'setari', 'ordine' => 30, 'eticheta' => 'Setări livrare', 'href' => '/admin/settings/shipping',
                    'icon' => 'shipping', 'activ' => ['/admin/settings/shipping']],
            ],
            'cron' => [
                'scripts/fan-tracking-sync.php' => 'vizibil',
                'scripts/fan-lockers-sync.php' => 'vizibil',
                'scripts/fan-nomenclator-sync.php' => 'vizibil',
            ],
            // Ridicarea personală de la sediu (portul 807058e): orders.pickup_* (livrare_fan/0052).
            'tabele' => ['fan_lockers', 'fan_localities', 'fan_localities_extra_km', 'fan_streets', 'fan_nomenclator_sync', 'orders.fan_*',
                'orders.completed_awb_email_*', 'orders.pickup_*'],
        ],

        'plata_stripe' => [
            'nume' => 'Plată cu cardul – Stripe',
            'descriere' => 'Plata cu cardul prin Stripe și notificările trimise de Stripe.',
            'categorie' => 'plati',
            'scurt' => 'Plata cu cardul prin Stripe, cu Apple Pay și Google Pay.',
            'ce_poti_face' => [
                'Clienții plătesc cu cardul direct pe site.',
                'Merg și Apple Pay și Google Pay.',
                'Vezi în comandă dacă plata a trecut.',
                'Merge și pentru donații și cotizații.',
            ],
            'necesita' => [],
            'bani' => true,
            'rute_mereu_deschise' => ['POST /webhook/stripe'],
            // WP-25 (VT-X1): „Verifică webhook-ul” din Setări plăți (endpoint-ul contului, versiunea, evenimentele lipsă).
            'rute_admin' => ['/admin/settings/payments/verifica-webhook'],
            // Magazinul în forma WooCommerce (docs/MAGAZIN-WC.md, rutele cu condiția magazin_wc): sesiunea Stripe Checkout și metodele
            // de plată salvate, cerute de scripturile paginilor capturate; Stripe.js-ul fals al testelor (doar cu APP_ENV=local).
            // Rambursarea din fișa comenzii (`POST /admin/orders/{id}/rambursare-stripe`) e a comenzilor, deci a magazinului
            // (`/admin/orders/*`): fără magazin, nicio rută a comenzilor nu ajunge la controller.
            'rute_conditionate' => ['magazin_wc' => ['/api/wc/stripe/*', 'GET /_dev/stripe-js-fals\.js']],
            'tabele' => ['orders.stripe_*', 'stripe_events'],
        ],

        'plata_euplatesc' => [
            'nume' => 'Plată cu cardul – EuPlătesc',
            'descriere' => 'Plata cu cardul prin EuPlătesc și notificările (IPN) trimise de EuPlătesc.',
            'categorie' => 'plati',
            'scurt' => 'Plata cu cardul prin EuPlătesc, cu cardul oricărei bănci.',
            'ce_poti_face' => [
                'Clienții plătesc cu cardul oricărei bănci.',
                'Plata se confirmă singură în comandă.',
                'Folosești contul tău de EuPlătesc.',
            ],
            'necesita' => ['magazin'],
            'bani' => true,
            'rute_mereu_deschise' => ['POST /webhook/euplatesc'],
            'tabele' => ['orders.euplatesc_*'],
        ],

        'plata_bt' => [
            'nume' => 'Plată Banca Transilvania',
            'descriere' => 'Plata prin Banca Transilvania iPay, cu rate și puncte STAR: suma se blochează pe card la comandă și se '
                . 'încasează la aprobarea comenzii (sau automat după 96 de ore).',
            'categorie' => 'plati',
            'scurt' => 'Plata cu cardul prin Banca Transilvania, cu rate și puncte STAR.',
            'ce_poti_face' => [
                'Clienții plătesc cu cardul, în rate sau cu puncte STAR.',
                'La comandă, suma doar se blochează pe card.',
                'Banii se încasează când aprobi comanda sau singuri, după 4 zile.',
            ],
            'necesita' => ['magazin'],
            'bani' => true,
            'rute_admin' => ['/admin/settings/payments/bt/*', '/admin/orders/{id}/bt/*'],
            // Întoarcerea clientului de la bancă verifică plata la bancă; trebuie să meargă oricând.
            'rute_mereu_deschise' => ['POST /webhook/bt-ipay', 'GET /checkout/bt/retur'],
            'cron' => ['scripts/bt-ipay-sync.php' => 'vizibil'],
            'tabele' => ['bt_ipay_transactions', 'bt_ipay_log'],
        ],

        'link_plata' => [
            'nume' => 'Link de plată pentru diferențe',
            'descriere' => 'Clientul plătește cu cardul, dintr-un link primit pe email, diferența rămasă la o comandă.',
            'categorie' => 'plati',
            'scurt' => 'Trimiți clientului un link ca să plătească cu cardul o diferență.',
            'ce_poti_face' => [
                'Din comandă, îi trimiți clientului pe email un link de plată.',
                'Clientul plătește cu cardul suma rămasă.',
                'Vezi plata în comandă.',
            ],
            'necesita' => ['magazin', ['plata_euplatesc', 'plata_bt', 'plata_stripe']],
            'bani' => true,
            'rute_admin' => ['/admin/orders/{id}/payment-link'],
            'rute_publice' => ['/plata/*'],
            // WP-25: plata unui link prin Stripe se confirmă pe sesiunea lui de checkout (StripeEvenimente, proprietarul
            // „link_plata” după metadata.payment_link_token).
            'stripe_evenimente' => ['checkout.session.completed', 'checkout.session.async_payment_succeeded'],
            'tabele' => ['order_payment_links'],
        ],

        'erp' => [
            'nume' => 'Legătura cu ERP-ul ANDAXI',
            'descriere' => 'Comenzile și stocul cu ERP-ul, retururile, aprobarea comenzilor din ERP, „client agresiv”.',
            'categorie' => 'analiza',
            'scurt' => 'Comenzile și stocul, legate direct de ANDAXI ERP.',
            'ce_poti_face' => [
                'Comenzile intră singure în ANDAXI ERP.',
                'Stocul din ERP se vede pe site.',
                'Aprobi comenzile și faci retururile din ERP.',
            ],
            'necesita' => ['magazin'],
            // Comenzile pleacă în ERP (facturi, încasări): la CRM, ca orice plugin cu bani (OD-36, D7).
            'bani' => true,
            // „Ia stocul acum din ERP” din editorul de produs (portul 6476108).
            'rute_admin' => ['/admin/settings/erp', '/admin/orders/{id}/erp-retry', '/admin/products/{id}/stoc-erp'],
            'rute_mereu_deschise' => ['POST /api/erp/notificare', 'POST /api/erp/adrese'],
            'meniu' => [
                ['grup' => 'setari', 'ordine' => 40, 'eticheta' => 'ERP ANDAXI', 'href' => '/admin/settings/erp',
                    'icon' => 'settings', 'activ' => ['/admin/settings/erp']],
            ],
            'cron' => ['scripts/erp-sync.php' => 'vizibil'],
            'tabele' => ['orders.erp_*', 'order_items.erp_*'],
        ],

        'cupoane' => [
            'nume' => 'Cupoane',
            'descriere' => 'Cupoane de reducere și coduri unice încărcate din Excel.',
            'categorie' => 'clienti',
            'scurt' => 'Coduri de reducere, generale sau unice.',
            'ce_poti_face' => [
                'Faci coduri de reducere pe care clienții le scriu în coș.',
                'Încarci coduri unice dintr-un fișier Excel.',
                'Clientul vede reducerea pe loc, în coș.',
            ],
            'necesita' => ['magazin'],
            'rute_admin' => ['/admin/coupons/*'],
            'rute_publice' => ['/cos/cupon/*', '/api/cart/coupon/*'],
            'meniu' => [
                ['grup' => 'marketing', 'ordine' => 10, 'eticheta' => 'Cupoane', 'href' => '/admin/coupons', 'icon' => 'coupon',
                    'activ' => ['/admin/coupons']],
                // WP-35 (IA-06): „Cupoane unice” e tab-ul „Coduri unice” al paginii Cupoane (adresa rămâne), fără intrare proprie.
            ],
            // Cupoanele unui magazin mutat de pe WooCommerce (cupoane/0080, docs/MAGAZIN-WC.md): cine a folosit un cupon (limita pe client).
            'tabele' => ['coupons', 'cupoane_folosiri'],
        ],

        'fidelitate' => [
            'nume' => 'Puncte de fidelitate',
            'descriere' => 'Clienții câștigă puncte la comenzi și le folosesc la comenzile următoare.',
            'categorie' => 'clienti',
            'scurt' => 'Clienții strâng puncte la comenzi și le folosesc la următoarele.',
            'ce_poti_face' => [
                'Clienții primesc puncte la fiecare comandă.',
                'Folosesc punctele ca reducere la comanda următoare.',
                'Vezi punctele fiecărui client în admin.',
            ],
            'necesita' => ['magazin', 'conturi_clienti'],
            'rute_admin' => ['/admin/users/points/*'],
            'rute_publice' => ['/cos/puncte/*'],
            'meniu' => [
                ['grup' => 'marketing', 'ordine' => 30, 'eticheta' => 'Fidelitate', 'href' => '/admin/users/points',
                    'icon' => 'stats',
                    'activ' => static fn (callable $prefix, string $cale, ?string $tab): bool => $prefix(['/admin/users/points'])
                        || ($prefix(['/admin/users/settings']) && ($tab ?? 'settings') === 'points')],
            ],
            'tabele' => ['loyalty_points_transactions', 'loyalty_points_rules', 'users.loyalty_points', 'orders.loyalty_*'],
        ],

        'recenzii' => [
            'nume' => 'Recenzii produse',
            'descriere' => 'Formular de recenzie, moderare și protecție anti-spam.',
            'categorie' => 'produse',
            'scurt' => 'Clienții lasă stele și păreri la produse.',
            'ce_poti_face' => [
                'Clienții dau note și scriu păreri pe pagina produsului.',
                'Tu aprobi fiecare recenzie înainte să apară.',
                'Mesajele spam sunt oprite automat.',
            ],
            'necesita' => ['catalog'],
            'rute_admin' => ['/admin/products/reviews/*'],
            'rute_publice' => ['/produs/{slug}/review', '/review-form/*'],
            'tokenuri' => ['product_review_form'],
            'meniu' => [
                // WP-21 (C10): bulina recenziilor care așteaptă aprobare (fără spam), după setarea recenzii_insigna_meniu.
                ['grup' => 'produse', 'ordine' => 50, 'eticheta' => 'Recenzii', 'href' => '/admin/products/reviews',
                    'icon' => 'star', 'activ' => ['/admin/products/reviews'], 'insigna' => [\App\Support\ReviewGuard::class, 'insignaMeniu']],
            ],
            'tabele' => ['product_reviews'],
        ],

        'precomenzi' => [
            'nume' => 'Precomenzi',
            'descriere' => 'Vânzare fără stoc, cu limite pe comandă și în total; comenzile așteaptă până le eliberezi, când vine marfa.',
            'categorie' => 'produse',
            'scurt' => 'Vinzi produse înainte să ajungă marfa.',
            'ce_poti_face' => [
                'Primești comenzi pentru produse care nu sunt încă pe stoc.',
                'Pui o limită pe comandă și una în total.',
                'Comenzile așteaptă până le eliberezi, când vine marfa.',
            ],
            'necesita' => ['magazin'],
            'rute_admin' => ['/admin/orders/{id}/precomanda-elibereaza'],
            'tabele' => ['products.preorder_*', 'orders.preorder_*'],
        ],

        'oferte_bbd' => [
            'nume' => 'Oferte BBD',
            'descriere' => 'Loturi cu dată minimă de valabilitate și preț propriu, alese înainte de adăugarea în coș; panoul lateral „Oferte”.',
            'categorie' => 'produse',
            'scurt' => 'Produsele aproape de expirare, vândute la preț redus.',
            'ce_poti_face' => [
                'Pui în vânzare loturi cu termen apropiat, fiecare cu prețul lui.',
                'Clientul alege lotul înainte să pună produsul în coș.',
                'Ofertele apar și într-un panou „Oferte” pe site.',
                'Vinzi stocul care expiră în loc să-l arunci.',
            ],
            'necesita' => ['magazin'],
            // WP-35 (IA-05): lista tuturor ofertelor, în Produse (rolul magazin o vede: e sub /admin/products).
            'rute_admin' => ['/admin/products/oferte-bbd'],
            'meniu' => [
                ['grup' => 'produse', 'ordine' => 35, 'eticheta' => 'Oferte BBD', 'href' => '/admin/products/oferte-bbd',
                    'icon' => 'products', 'activ' => ['/admin/products/oferte-bbd']],
            ],
            'tabele' => ['products.bbd_*', 'order_items.bbd_key'],
        ],

        // Cerut de proprietar pe 2 dec 2026, generic, gratuit (prețul îl pune CRM-ul): sertarul lateral „Oferte” ca plugin separat,
        // cu setările lui (Produse → „Sertar oferte”): pornit/oprit, conținutul („Oferte”: produsele cu preț redus și, cu oferte_bbd,
        // loturile BBD; „Cadouri pe praguri”: doar cu cadouri_checkout), titlul, butonul, numărul maxim. Pornit, setările lui câștigă
        // peste bifa din Setări magazin; fără el, site-urile cu oferte_bbd își păstrează sertarul de până acum. Nu e în niciun pachet și
        // în nicio licență de dezvoltare. App\Support\SertarOferte, SertarOferteController; docs/PLUGINURI.md, „Sertar lateral „Oferte””.
        'sertar_oferte' => [
            'nume' => 'Sertar lateral „Oferte”',
            'descriere' => 'Sertarul de pe marginea site-ului, cu produsele la preț redus (și loturile BBD, cu pluginul lor) sau cu '
                . 'cadourile pe praguri și cât mai are clientul de adăugat; pornit sau oprit, cu titlul, butonul și numărul de produse alese în admin.',
            'categorie' => 'produse',
            'scurt' => 'Un sertar pe marginea site-ului, cu ofertele sau cu cadourile pe praguri.',
            'ce_poti_face' => [
                'Arăți pe orice pagină un sertar cu produsele la preț redus, cu prețul vechi tăiat.',
                'Sau arăți cadourile pe praguri și cât mai are clientul de adăugat până la fiecare.',
                'Alegi titlul, textul butonului și câte produse apar.',
                'Îl pornești sau îl oprești dintr-o bifă.',
            ],
            'necesita' => ['magazin'],
            'rute_admin' => ['/admin/products/sertar-oferte'],
            'meniu' => [
                ['grup' => 'produse', 'ordine' => 36, 'eticheta' => 'Sertar oferte', 'href' => '/admin/products/sertar-oferte',
                    'icon' => 'products', 'activ' => ['/admin/products/sertar-oferte']],
            ],
        ],

        'produse_promo' => [
            'nume' => 'Produse promoționale',
            'descriere' => 'Mostre și cadouri adăugate în comenzi, cu raport pe client.',
            'categorie' => 'produse',
            'scurt' => 'Mostre și cadouri puse în colete, cu istoric pe fiecare client.',
            'ce_poti_face' => [
                'Adaugi mostre sau cadouri într-o comandă, din admin.',
                'Vezi ce a primit fiecare client, comandă cu comandă.',
                'Ai un raport cu tot ce ai oferit.',
            ],
            'necesita' => ['magazin'],
            'rute_admin' => ['/admin/promo-products/*', '/admin/orders/{id}/promo', '/admin/orders/{id}/client-promo'],
            'meniu' => [
                ['grup' => 'produse', 'ordine' => 60, 'eticheta' => 'Produse promoționale', 'href' => '/admin/promo-products',
                    'icon' => 'coupon', 'activ' => ['/admin/promo-products']],
            ],
            'tabele' => ['promotional_products', 'order_promo_items'],
        ],

        // Din Biovitality (90afd46, 83067d3, afc6fd7, 7391226; App\Support\PacheteProduse, PacheteProduseController, migrarea
        // pachete_produse/0055): un pachet e un produs ca oricare altul (prețul, TVA-ul, stocul, linia comenzii și ERP-ul sunt ale
        // lui), care știe din ce produse ale magazinului e făcut. Pluginul adaugă conținutul pachetului în editorul produsului,
        // sloturile {{bundle_item_N_*}} în șablonul paginii lui și, în coș, pachetele din care face parte un produs, cu „Schimbă
        // în pachet”. docs/PLUGINURI.md, „Pachete de produse”.
        'pachete_produse' => [
            'nume' => 'Pachete de produse',
            'descriere' => 'Produse vândute împreună, ca pachet: conținutul pachetului ales din magazin (pe pagina lui, din șablonul '
                . 'produsului) și, în coș, pachetele din care face parte un produs, cu schimbarea dintr-un clic.',
            'categorie' => 'produse',
            'scurt' => 'Mai multe produse vândute împreună, ca pachet.',
            'ce_poti_face' => [
                'Faci pachete din produsele tale.',
                'Pe pagina pachetului, clientul vede ce conține.',
                'În coș, clientul vede pachetele din care face parte un produs și trece la pachet dintr-un clic.',
            ],
            'necesita' => ['magazin'],
            'sursa' => 'Biovitality',
            // 2 dec 2026: Produse → „Pachete produse”, lista tuturor pachetelor și editorul lor (PacheteProduseAdminController).
            // Rolul magazin o vede (e sub /admin/products); pachetele se salvează și se șterg pe rutele produsului.
            'rute_admin' => ['/admin/products/pachete/*'],
            'meniu' => [
                ['grup' => 'produse', 'ordine' => 15, 'eticheta' => 'Pachete produse', 'href' => '/admin/products/pachete',
                    'icon' => 'products', 'activ' => ['/admin/products/pachete']],
            ],
            'rute_publice' => ['POST /cos/schimba-pachet', 'POST /api/cart/swap-bundle'],
            'tabele' => ['products.bundle_items_json', 'products.bundle_stock_from_components', 'order_items.bundle_components_json'],
        ],

        'conturi_clienti' => [
            'nume' => 'Conturi clienți',
            'descriere' => 'Înregistrare, autentificare (și cu Google), adrese, resetarea parolei, lista clienților în admin.',
            'categorie' => 'clienti',
            'scurt' => 'Clienții își fac cont, își salvează adresele și își văd comenzile.',
            'ce_poti_face' => [
                'Clienții își fac cont, și cu Google.',
                'Își salvează adresele și le aleg la comandă.',
                'Își schimbă singuri parola, dacă au uitat-o.',
                'Vezi toți clienții într-o listă, în admin.',
            ],
            'necesita' => [],
            'rute_admin' => ['/admin/users/*'],
            'rute_publice' => ['/contul-meu/*', '/login', '/register', '/auth/google/*'],
            // Magazinul în forma WooCommerce (docs/MAGAZIN-WC.md, rutele cu condiția magazin_wc): contul la adresele WooCommerce.
            'rute_conditionate' => ['magazin_wc' => ['/my-account/*']],
            // WP-25 (VT-C9): linkul de confirmare a adresei din emailurile trimise merge în orice stare a pluginului.
            // Revizuirea WP-25: pagina cu butonul (GET) și confirmarea (POST). Portul Biovitality 0e54737: adresa linkului din
            // emailurile trimise de codul Biovitality (GET, duce la prima).
            'rute_mereu_deschise' => ['GET /cont/confirmare/{token}', 'POST /cont/confirmare/{token}', 'GET /contul-meu/confirmare/{token}'],
            'pagini' => ['resetare-parola'],
            // WP-25 (VT-C5): {{auth_form}} = formularul de intrare / înregistrare, pe paginile „login” și „register”.
            'tokenuri' => ['account_section', 'auth_google_button', 'auth_form'],
            'meniu' => [
                ['grup' => 'clienti', 'ordine' => 10, 'eticheta' => 'Clienți', 'href' => '/admin/users', 'icon' => 'users',
                    'activ' => static fn (callable $prefix, string $cale, ?string $tab): bool => $prefix(['/admin/users'])
                        && !$prefix(['/admin/users/settings', '/admin/users/points', '/admin/users/security', '/admin/users/gdpr-agreements'])],
                ['grup' => 'clienti', 'ordine' => 20, 'eticheta' => 'Conturi clienți', 'href' => '/admin/users/settings',
                    'icon' => 'settings',
                    'activ' => static fn (callable $prefix, string $cale, ?string $tab): bool => $prefix(['/admin/users/settings'])
                        && ($tab ?? 'settings') !== 'points'],
            ],
            'tabele' => ['users', 'user_addresses', 'customer_password_resets', 'customer_email_confirmations',
                // Conturile importate din WordPress (migrarea rezervată conturi_clienti/0076, docs/MAGAZIN-WC.md): metodele de plată
                // salvate și linkurile de setare a parolei.
                'metode_plata_salvate', 'parole_setare'],
        ],

        'blog' => [
            'nume' => 'Blog',
            // WP-22 (B1): blogul avansat din Biovitality (etichete, căutare, cuprins, bibliografie, articole similare).
            'descriere' => 'Articole, categorii, etichete, autori, șabloane de articol și evenimente; căutare și filtrare în '
                . 'listă, cuprins, bibliografie și articole similare în articol.',
            'categorie' => 'continut',
            'scurt' => 'Articole pe care le citesc clienții și Google.',
            'ce_poti_face' => [
                'Scrii articole cu categorii, etichete și autori.',
                'Cititorii caută și filtrează articolele.',
                'Articolele au cuprins și articole asemănătoare la final.',
                'Aduci vizitatori noi din Google, fără reclame plătite.',
            ],
            'necesita' => [],
            'rute_admin' => ['/admin/blog/*'],
            'rute_publice' => ['/blog/*', '/api/blog/*'],
            // Blogul capturat al unui site WooCommerce mutat (docs/MAGAZIN-WC.md, ruta cu condiția magazin_wc): paginile 2… ale unei
            // categorii WordPress (`/category/<slug>/page/<n>/`; ale blogului, `/blog/page/<n>/`, sunt sub `/blog/*`).
            'rute_conditionate' => ['magazin_wc' => ['/category/*']],
            'tokenuri' => ['blog_posts', 'latest_posts', 'category_posts', 'category_grid', 'category_events', 'next_event_image',
                'next_event_url', 'next_event_title', 'next_event_excerpt', 'next_event_period', 'next_event_video',
                // WP-24 (VT-C4, din vertij): rândurile de evenimente și grila paginată din mai multe categorii.
                'category_event_rows', 'category_grid_paged'],
            'meniu' => [
                ['grup' => 'continut', 'ordine' => 20, 'eticheta' => 'Postări blog', 'href' => '/admin/blog/posts', 'icon' => 'pages',
                    'activ' => ['/admin/blog/posts']],
                // Ca în codul de dinainte de pluginuri: „Categorii” apare cui are voie la postări.
                ['grup' => 'continut', 'ordine' => 30, 'eticheta' => 'Categorii', 'href' => '/admin/blog/categories', 'icon' => 'pages',
                    'activ' => ['/admin/blog/categories'], 'permisiune' => '/admin/blog/posts'],
                ['grup' => 'continut', 'ordine' => 40, 'eticheta' => 'Șabloane blog', 'href' => '/admin/blog/templates', 'icon' => 'design',
                    'activ' => ['/admin/blog/templates']],
                ['grup' => 'continut', 'ordine' => 50, 'eticheta' => 'Autori blog', 'href' => '/admin/blog/authors', 'icon' => 'users',
                    'activ' => ['/admin/blog/authors']],
            ],
            'tabele' => ['blog_posts', 'blog_categories', 'blog_post_categories', 'blog_authors', 'blog_templates', 'blog_tags',
                'blog_post_tags'],
        ],

        'newsletter' => [
            'nume' => 'Newsletter',
            'descriere' => 'Liste de abonați, formulare de abonare, campanii și statistici.',
            'categorie' => 'clienti',
            'scurt' => 'Abonați, campanii pe email și statistici.',
            'ce_poti_face' => [
                'Pui pe site un formular de abonare.',
                'Ții abonații pe liste.',
                'Trimiți campanii pe email.',
                'Vezi câți au deschis fiecare email.',
            ],
            'necesita' => [],
            // Lista de verificare dinaintea trimiterii (pasul 3 din builderul unui newsletter).
            'rute_admin' => ['/admin/emails/builder/verificare'],
            'rute_publice' => ['/newsletter/*'],
            // Abonarea din formularele Divi ale paginilor capturate (docs/MAGAZIN-WC.md, ruta cu condiția mailpoet; pista E).
            'rute_conditionate' => ['mailpoet' => ['POST /_andaxi/abonare/{n}']],
            // Linkurile din newsletterele deja trimise (dezabonare, urmărire) trebuie să meargă mereu; la fel dezabonarea
            // „cu un clic” a clientului de email (List-Unsubscribe-Post) și butonul „Confirm dezabonarea” al paginii, care
            // trimit un POST la același link. Dubla confirmare a abonării nu: fără newsletter nu mai abonează nimeni.
            'rute_mereu_deschise' => [
                'GET /newsletter/unsubscribe/{token}',
                'POST /newsletter/unsubscribe/{token}',
                'GET /newsletter/track/open/{campaignId}/{subscriberId}/{token}',
                'GET /newsletter/track/click/{campaignId}/{subscriberId}/{token}',
            ],
            'meniu' => [
                // WP-30: campaniile (trimiterea unui newsletter) au intrare în meniu; până atunci se ajungea la ele doar din tab-uri.
                ['grup' => 'marketing', 'ordine' => 40, 'eticheta' => 'Newslettere',
                    'href' => '/admin/emails/newsletters?tab=campaigns', 'icon' => 'newsletter', 'activ' => $activTab('campaigns')],
                ['grup' => 'marketing', 'ordine' => 50, 'eticheta' => 'Șabloane newsletter',
                    'href' => '/admin/emails/newsletters?tab=templates', 'icon' => 'pages', 'activ' => $activTab('templates')],
                ['grup' => 'marketing', 'ordine' => 60, 'eticheta' => 'Liste abonați',
                    'href' => '/admin/emails/newsletters?tab=subscribers', 'icon' => 'dashboard', 'activ' => $activTab('subscribers')],
                ['grup' => 'marketing', 'ordine' => 70, 'eticheta' => 'Formulare opt-in',
                    'href' => '/admin/emails/newsletters?tab=optin', 'icon' => 'emails', 'activ' => $activTab('optin')],
                ['grup' => 'rapoarte', 'ordine' => 30, 'eticheta' => 'Statistici newsletter',
                    'href' => '/admin/emails/newsletters?tab=stats', 'icon' => 'stats', 'activ' => $activTab('stats')],
            ],
            'cron' => ['scripts/newsletter-campaigns.php' => 'vizibil'],
            'tabele' => ['newsletter_templates', 'newsletter_lists', 'newsletter_subscribers', 'newsletter_list_subscribers',
                'newsletter_campaigns', 'newsletter_campaign_sends', 'newsletter_optin_forms', 'newsletter_campaign_opens',
                'newsletter_campaign_clicks', 'orders.nl_campaign_id',
                // Codul vechi e2e2d77…739f58c (migrarea newsletter/0040): lista „nu trimite” și jurnalul cererilor de
                // confirmare; coloanele noi ale abonaților, campaniilor și trimiterilor.
                'newsletter_suprimate', 'newsletter_cereri_confirmare', 'newsletter_subscribers.pending_at',
                'newsletter_subscribers.confirmed_at', 'newsletter_campaigns.last_error', 'newsletter_campaign_sends.attempts',
                // Abonații și arhiva MailPoet ale unui site mutat (migrarea newsletter/0077, docs/MAGAZIN-WC.md): cozile
                // trimise, linkurile din emailurile vechi, bugetul comun al trimiterilor; dezabonările (cu motivul din sondaj)
                // și jetoanele MailPoet greșite din ultimele 24 de ore (pista E).
                'newsletter_mailpoet_cozi', 'newsletter_mailpoet_linkuri', 'buget_trimitere', 'newsletter_dezabonari',
                'newsletter_mailpoet_nepotriviri',
                // 26 nov 2026 (newsletter/0082): etichetele abonaților și refuzul urmăririi pe abonat (App\Support\NewsletterEtichete;
                // le pun și le citesc automatizările).
                'newsletter_etichete', 'newsletter_abonati_etichete', 'newsletter_subscribers.fara_urmarire'],
        ],

        // Cerut de proprietar (26 nov 2026), generic, pentru orice site cu newsletter: fluxuri automate (un declanșator, apoi
        // pași în ordine, cu ramuri „Dacă / altfel”), în editorul vizual din Marketing → Automatizări newsletter. Motorul
        // rulează în cronul newsletterului (scripts/newsletter-campaigns.php), cu același buget de trimiteri ca și campaniile.
        // Oprit pe orice site până îl pune CRM-ul în licență; nu e în niciun pachet și în nicio licență de dezvoltare, în afara licenței
        // „ateliere” a site-ului WooCommerce mutat (docs/MAGAZIN-WC.md).
        // App\Support\Automatizari\*, AutomatizariController; docs/PLUGINURI.md, „Automatizări newsletter”.
        'automatizari' => [
            'nume' => 'Automatizări newsletter',
            'descriere' => 'Fluxuri automate de emailuri: bun venit, coș abandonat, mulțumire după comandă, clienți inactivi; '
                . 'așteptări, ramuri „Dacă / altfel”, coduri de reducere unice, etichete și liste.',
            'categorie' => 'clienti',
            'scurt' => 'Emailuri care pleacă singure: bun venit, coș abandonat, mulțumire după comandă.',
            'ce_poti_face' => [
                'Fiecare abonat nou primește singur un email de bun venit.',
                'Clienții primesc o amintire când lasă produse în coș.',
                'Mulțumești după comandă și îi chemi înapoi pe clienții inactivi.',
                'Alegi pașii: pauze, ramuri „Dacă / altfel”, coduri de reducere unice.',
            ],
            'necesita' => ['newsletter'],
            'rute_admin' => ['/admin/automatizari', '/admin/automatizari/*'],
            'rute_publice' => ['/automatizari/*'],
            // Pixelul de deschidere și linkurile din emailurile deja trimise de un flux (semnate): merg mereu, ca linkurile
            // newsletterului; cu pluginul oprit nu se mai numără nimic, iar un link nesemnat dă 404.
            'rute_mereu_deschise' => [
                'GET /automatizari/d/{trimitere}/{token}',
                'GET /automatizari/c/{trimitere}/{token}',
                // 30 nov 2026: linkul „Nu mai vreau aceste emailuri” din emailurile de serviciu (semnat, fără logare): pagina cu
                // butonul și POST-ul lui (și cel „cu un clic” al clientului de email, RFC 8058). Merge și cu pluginul oprit.
                'GET /automatizari/oprire/{tip}/{amprenta}/{token}',
                'POST /automatizari/oprire/{tip}/{amprenta}/{token}',
            ],
            'meniu' => [
                ['grup' => 'marketing', 'ordine' => 85, 'eticheta' => 'Automatizări newsletter', 'href' => '/admin/automatizari',
                    'icon' => 'automation', 'activ' => ['/admin/automatizari']],
            ],
            'tabele' => ['automatizari', 'automatizari_pasi', 'automatizari_emailuri', 'automatizari_rulari',
                'automatizari_trimiteri', 'automatizari_jurnal',
                // 30 nov 2026 (automatizari/0085): opririle emailurilor de serviciu (amprenta adresei + declanșatorul).
                'automatizari_opriri',
                // Pista J (automatizari/0091): trimiterea unei cozi vechi a unui email de automatizare MailPoet (deschiderile și
                // clicurile din emailurile vechi intră în statisticile automatizării).
                'newsletter_mailpoet_cozi.trimitere_automatizare_id'],
        ],

        'chat_live' => [
            'nume' => 'Chat live',
            'descriere' => 'Fereastra de chat tawk.to pe site, pornită doar după acordul pentru cookie-uri.',
            'categorie' => 'clienti',
            'scurt' => 'Vorbești pe loc cu vizitatorii site-ului.',
            'ce_poti_face' => [
                'Apare o fereastră de chat în colțul site-ului.',
                'Răspunzi vizitatorilor și de pe telefon.',
                'Chatul pornește doar după ce vizitatorul acceptă cookie-urile.',
            ],
            'necesita' => [],
            'tabele' => [],
        ],

        // Din vertij (32db865 … 8412906, dc52498 … ca1120c; DonatiiController, DonationService, migrarea donatii/0062): sertarul
        // „SUSȚINE” (o dată sau lunar, comisionul acoperit, modul „Exemplu”), plata prin Stripe, chitanțele, tab-ul „Donații” din
        // cont, Admin → Donații și Setări donații. docs/PLUGINURI.md, „Donații”.
        'donatii' => [
            'nume' => 'Donații',
            'descriere' => 'Donații o dată sau lunar, cu istoric în contul donatorului.',
            'categorie' => 'continut',
            'scurt' => 'Donații cu cardul, o dată sau lunar.',
            'ce_poti_face' => [
                'Oamenii donează cu cardul, o dată sau în fiecare lună.',
                'Donatorii își văd istoricul în cont.',
                'Vezi toate donațiile în admin.',
            ],
            'necesita' => ['plata_stripe'],
            'bani' => true,
            'sursa' => 'vertij-tinitus.ro',
            'rute_admin' => ['/admin/donations', '/admin/settings/donations'],
            // Sertarul trimite donația aici; oprirea donației lunare din cont (o adresă a contului, deci mai precisă decât
            // `/contul-meu/*` al conturilor de clienți). Webhook-ul e al nucleului (/webhook/stripe, plata_stripe).
            'rute_publice' => ['/api/donations/*', '/contul-meu/donatii/*'],
            'meniu' => [
                ['grup' => 'clienti', 'ordine' => 50, 'eticheta' => 'Donații', 'href' => '/admin/donations', 'icon' => 'coupon',
                    'activ' => ['/admin/donations']],
                ['grup' => 'setari', 'ordine' => 57, 'eticheta' => 'Setări donații', 'href' => '/admin/settings/donations',
                    'icon' => 'settings', 'activ' => ['/admin/settings/donations']],
            ],
            // Evenimentele Stripe pe care le procesează pluginul („Verifică webhook-ul” din Setări plăți le cere endpoint-ului):
            // plata unei donații, fiecare lună plătită (invoice.paid; invoice.payment_succeeded, dacă endpoint-ul îl are, e
            // procesat la fel) sau neplătită, abonamentul încheiat sau oprit, rambursările (decizia proprietarului, 9 nov 2026).
            'stripe_evenimente' => ['payment_intent.succeeded', 'payment_intent.payment_failed', 'invoice.paid',
                'invoice.payment_failed', 'customer.subscription.updated', 'customer.subscription.deleted', 'charge.refunded'],
            'tabele' => ['donations'],
        ],

        // Din vertij (d3439a5 … ffa3d9c, 50ef812, af8ab87, 7d7d8cc, b0a81e1; MembriController, ProfessionAccounts, migrarea
        // membri/0063): categoriile de membru cu câmpurile lor, cererile cu documente și aprobarea lor, cotizația pe 1–12 luni prin
        // Stripe Checkout, conținutul doar pentru membri, poza de profil, plata cotizației în listele adminului. docs/PLUGINURI.md,
        // „Membri”.
        'membri' => [
            'nume' => 'Membri',
            'descriere' => 'Categorii de membri, documente, aprobare, cotizație pe 1–12 luni și pagini doar pentru membri.',
            'categorie' => 'continut',
            'scurt' => 'Membri cu cotizație plătită online și pagini doar pentru ei.',
            'ce_poti_face' => [
                'Oamenii cer să devină membri, iar tu îi aprobi.',
                'Plătesc cotizația online, pe 1–12 luni.',
                'Au pagini și documente doar pentru membri.',
                'Îi împarți pe categorii de membri.',
            ],
            'necesita' => ['conturi_clienti', 'plata_stripe'],
            'bani' => true,
            'sursa' => 'vertij-tinitus.ro',
            'rute_admin' => ['/admin/accounts/*'],
            // Adresele contului ale pluginului, mai precise decât `/contul-meu/*` al conturilor de clienți.
            'rute_publice' => ['/contul-meu/activare', '/contul-meu/poza', '/contul-meu/cerere-noua', '/cont/verifica-email',
                '/cont/retrimite-confirmarea'],
            // Întoarcerea de la Stripe după plata cotizației: plata se notează în orice stare a pluginului (ca webhook-ul).
            'rute_mereu_deschise' => ['GET /contul-meu/activare/retur'],
            'meniu' => [
                ['grup' => 'clienti', 'ordine' => 25, 'eticheta' => 'Cereri conturi', 'href' => '/admin/accounts/verifications',
                    'icon' => 'shield', 'activ' => ['/admin/accounts/verifications']],
                ['grup' => 'clienti', 'ordine' => 26, 'eticheta' => 'Tipuri de cont', 'href' => '/admin/accounts/professions',
                    'icon' => 'categories', 'activ' => ['/admin/accounts/professions']],
                ['grup' => 'clienti', 'ordine' => 27, 'eticheta' => 'Setări conturi', 'href' => '/admin/accounts/settings',
                    'icon' => 'settings', 'activ' => ['/admin/accounts/settings']],
            ],
            // Sesiunile de plată ale cotizației (metadata.type = account_activation; plățile lor nu au handler, ca în vertij) și
            // rambursarea unei cotizații (charge.refunded: semnalată în admin, contul nu se dezactivează singur; 9 nov 2026).
            'stripe_evenimente' => ['checkout.session.completed', 'checkout.session.async_payment_succeeded',
                'checkout.session.async_payment_failed', 'checkout.session.expired', 'charge.refunded'],
            'tabele' => ['professions', 'profession_fields', 'account_verifications', 'account_verification_documents',
                'account_activations', 'users.profession_id', 'users.account_status', 'users.account_active_until',
                'users.member_code', 'users.avatar_url', 'users.stripe_customer_id'],
        ],

        // WP-26 (GR-15, din grafoanaytis): butonul „Cere ofertă” cu sertarul lui pe pagina de produs ({{product_quote_button}}),
        // cererile salvate (cu stare) și lista lor în admin. App\Support\CereriOferta, CereriOfertaController.
        'cereri_oferta' => [
            'nume' => 'Cereri de ofertă',
            'descriere' => 'Buton pe produs, formular de cerere de ofertă și lista cererilor în admin.',
            'categorie' => 'produse',
            'scurt' => 'Butonul „Cere ofertă” pe fiecare produs.',
            'ce_poti_face' => [
                'Pe fiecare produs apare butonul „Cere ofertă”.',
                'Clientul completează un formular scurt.',
                'Vezi toate cererile într-o listă, în admin.',
                'Merge și fără coș și fără prețuri afișate.',
            ],
            'necesita' => ['catalog'],
            'sursa' => 'grafoanaytis.ro',
            'rute_admin' => ['/admin/cereri-oferta', '/admin/cereri-oferta/*'],
            'rute_publice' => ['POST /api/cerere-oferta'],
            'tokenuri' => ['product_quote_button'],
            'meniu' => [
                ['grup' => 'comenzi', 'ordine' => 20, 'eticheta' => 'Cereri de ofertă', 'href' => '/admin/cereri-oferta', 'icon' => 'orders',
                    'activ' => ['/admin/cereri-oferta']],
            ],
            'tabele' => ['quote_requests', 'quote_submit_logs'],
        ],

        // Din Biovitality (f5486ee … f9b4d78; FisiereCloudController, DesktopApiController, App\Support\BunnyStorage, FileLocks,
        // FileVersions, FolderPasswords, AppTokens, FisiereCloud; migrarea fisiere_cloud/0059): fișierele unei zone de storage bunny.net
        // în admin, cu lacăt la editare, versiunile vechi în `_versiuni`, parole pe foldere, cheile aplicației Windows și API-ul ei
        // (`/api/desktop/*`, aceleași răspunsuri ca în codul Biovitality). Rolul „Cloud user” (Auth::ROLE_CLOUD) vede doar asta.
        // docs/PLUGINURI.md, „Fișiere în cloud”.
        'fisiere_cloud' => [
            'nume' => 'Fișiere în cloud',
            'descriere' => 'Foldere în cloud, cu parolă și versiuni, plus aplicația Windows.',
            'categorie' => 'continut',
            'scurt' => 'Foldere în cloud, cu parolă și versiuni, plus aplicație pentru Windows.',
            'ce_poti_face' => [
                'Ții fișierele echipei sau ale clienților în foldere în cloud.',
                'Pui parolă pe foldere.',
                'Păstrezi versiunile vechi ale fișierelor.',
                'Lucrezi cu fișierele și din aplicația pentru Windows.',
            ],
            'necesita' => [],
            'client' => true,
            'sursa' => 'Biovitality',
            'rute_admin' => ['/admin/bunny', '/admin/bunny/*', '/admin/settings/bunny', '/admin/settings/bunny/*'],
            // Aplicația Windows a administratorilor (cheie de aplicație, fără sesiune). Nu e „mereu deschisă”: cu pluginul oprit
            // primește JSON-ul 404 al gărzii (cu `error`, pe care aplicația îl arată).
            'rute_publice' => ['/api/desktop/*'],
            'meniu' => [
                ['grup' => 'continut', 'ordine' => 65, 'eticheta' => 'bunny.net', 'href' => '/admin/bunny', 'icon' => 'cloud',
                    'activ' => ['/admin/bunny']],
                ['grup' => 'setari', 'ordine' => 55, 'eticheta' => 'bunny.net', 'href' => '/admin/settings/bunny', 'icon' => 'cloud',
                    'activ' => ['/admin/settings/bunny']],
            ],
            'tabele' => ['admin_app_tokens', 'bunny_*', 'file_locks', 'file_versions'],
        ],

        // Din Biovitality (649c837, 7ee1a86, 729d6fa, ea927aa; ConcurentaController, migrarea concurenta/0060): Produse → Analiza
        // competiție, prețurile concurenților produs cu produs față de prețul nostru (cel plătit), cu campaniile lor, stocul și linkul,
        // exportul Excel. Are nevoie de catalog (produsele). docs/PLUGINURI.md, „Analiza prețurilor concurenței”.
        'concurenta' => [
            'nume' => 'Analiza prețurilor concurenței',
            'descriere' => 'Prețurile concurenților, comparate cu ale magazinului.',
            'categorie' => 'analiza',
            'scurt' => 'Prețurile concurenților lângă ale tale, produs cu produs.',
            'ce_poti_face' => [
                'Vezi prețurile concurenților lângă ale tale.',
                'Afli unde ești mai scump și unde mai ieftin.',
                'Compari produs cu produs.',
            ],
            'necesita' => ['catalog'],
            'client' => true,
            'sursa' => 'Biovitality',
            'rute_admin' => ['/admin/competition', '/admin/competition/*'],
            'meniu' => [
                ['grup' => 'produse', 'ordine' => 75, 'eticheta' => 'Analiza competiție', 'href' => '/admin/competition', 'icon' => 'stats',
                    'activ' => ['/admin/competition']],
            ],
            'tabele' => ['competition_partners', 'competition_prices'],
        ],

        'manechin' => [
            'nume' => 'Manechin',
            'descriere' => 'Clientul alege o zonă a corpului pe un manechin și vede produsele recomandate.',
            'categorie' => 'produse',
            'scurt' => 'Clientul alege o zonă a corpului și vede produsele potrivite.',
            'ce_poti_face' => [
                'Pe site apare un manechin pe care clientul alege o zonă a corpului.',
                'Pentru fiecare zonă alegi tu produsele recomandate.',
                'Potrivit pentru farmacii, produse naturiste și cosmetice.',
            ],
            'necesita' => ['catalog'],
            'client' => true,
            'rute_admin' => ['/admin/settings/mannequin'],
            'tokenuri' => ['mannequin_section'],
            'meniu' => [
                ['grup' => 'setari', 'ordine' => 60, 'eticheta' => 'Manechin', 'href' => '/admin/settings/mannequin',
                    'icon' => 'design', 'activ' => ['/admin/settings/mannequin']],
            ],
            'tabele' => ['settings.mannequin_points_json'],
        ],

        'acorduri_gdpr' => [
            'nume' => 'Acorduri GDPR semnate',
            'descriere' => 'Formular de acord semnat de medici, cu export Excel.',
            'categorie' => 'continut',
            'scurt' => 'Acorduri și formulare semnate online, cu export Excel.',
            'ce_poti_face' => [
                'Partenerii tăi completează și semnează online un acord.',
                'Ai toate acordurile semnate într-o listă.',
                'Le exporți în Excel.',
            ],
            'necesita' => [],
            'client' => true,
            'rute_admin' => ['/admin/users/gdpr-agreements/*', '/admin/pages/gdpr-agreements/*'],
            'rute_publice' => ['/gdpr-agreements/*'],
            'pagini' => ['acorduri-gdpr'],
            'tokenuri' => ['gdpr_agreements_form'],
            'meniu' => [
                ['grup' => 'clienti', 'ordine' => 30, 'eticheta' => 'Acorduri GDPR', 'href' => '/admin/users/gdpr-agreements',
                    'icon' => 'pages', 'activ' => ['/admin/users/gdpr-agreements']],
            ],
            'tabele' => ['gdpr_agreements'],
        ],

        // Cerut pentru Biovitality (5 nov 2026), generic: o campanie programată (început, sfârșit) cu pagina ei de deschidere,
        // arătată o dată pe vizită la prima intrare pe site (cu butonul „← Înapoi în site-ul principal”), insigna produselor
        // alese și bannerul de sus. Oprit pe orice site până îl pune CRM-ul în licență; nu e în niciun pachet și în nicio
        // licență de dezvoltare. App\Support\Campanii, CampaniiController; docs/PLUGINURI.md, „Campanii pe site”.
        'campanii' => [
            'nume' => 'Campanii pe site',
            'descriere' => 'O campanie programată: pagina ei arătată o dată pe vizită la intrarea pe site, insigna pe produsele '
                . 'alese și bannerul de sus, doar între data de început și cea de sfârșit.',
            'categorie' => 'clienti',
            'scurt' => 'Campanii programate: banner, insigne și pagină, pornite și oprite singure.',
            'ce_poti_face' => [
                'Programezi o campanie, de exemplu Black Friday.',
                'Bannerul de sus și insignele de pe produse apar la data de început.',
                'Pagina campaniei se arată o dată pe vizită.',
                'Totul dispare singur la data de sfârșit.',
            ],
            'necesita' => [],
            'rute_admin' => ['/admin/campanii', '/admin/campanii/*'],
            'rute_publice' => ['/campanie/*'],
            'meniu' => [
                ['grup' => 'marketing', 'ordine' => 90, 'eticheta' => 'Campanii pe site', 'href' => '/admin/campanii', 'icon' => 'stats',
                    'activ' => ['/admin/campanii']],
            ],
            // campanii/0058: oferta campaniei, păstrată pe comandă și pe liniile ei.
            // campanii/0066: coloana bifei „arată pe pagina campaniei” (12 nov 2026), scoasă din folosință în aceeași zi: produsele
            // alese în campanie apar pe pagina ei oricum. Migrarea rămâne (publicată și aplicată), coloana nu mai e citită.
            'tabele' => ['campanii', 'campanii_produse', 'orders.campanie_*', 'order_items.campanie_*', 'products.campanie_*'],
        ],

        // Cerut de proprietar pe 2 dec 2026, generic: cadouri alese de client în coș sau în checkout, deblocate de un prag al
        // comenzii (produsele cu TVA, după cupon și reduceri, fără transport). Un singur cadou pe comandă; liniile lui intră pe
        // comandă la prețul 0, cu „(Cadou)” în nume, iar în ERP cu codul produsului și `cadou: true` (stocul scade la cost).
        // Oprit pe orice site până îl pune CRM-ul în licență; nu e în niciun pachet și în nicio licență de dezvoltare.
        // App\Support\CadouriCheckout, CadouriController, migrarea cadouri_checkout/0087; docs/PLUGINURI.md, „Cadouri în Checkout”.
        'cadouri_checkout' => [
            'nume' => 'Cadouri în Checkout',
            'descriere' => 'Cadouri pe care clientul le alege singur în coș sau în checkout, deblocate de valoarea comenzii: un '
                . 'produs sau un pachet de produse, la preț 0 pe comandă și pe factură, scăzute din stoc.',
            'categorie' => 'clienti',
            'scurt' => 'Clientul alege un cadou în coș când comanda trece de un prag.',
            'ce_poti_face' => [
                'Faci cadouri dintr-un produs sau din mai multe, cu poză și descriere.',
                'Pui pentru fiecare cadou suma de la care se deblochează.',
                'În coș, clientul vede cât mai are de adăugat și alege cadoul dintr-un clic.',
                'Cadoul intră pe comandă și pe factură la preț 0 și iese din stoc.',
            ],
            'necesita' => ['magazin'],
            'rute_admin' => ['/admin/cadouri', '/admin/cadouri/*'],
            'rute_publice' => ['POST /cos/cadou'],
            'meniu' => [
                ['grup' => 'marketing', 'ordine' => 15, 'eticheta' => 'Cadouri', 'href' => '/admin/cadouri', 'icon' => 'coupon',
                    'activ' => ['/admin/cadouri']],
            ],
            'tabele' => ['cadouri', 'cadouri_continut', 'orders.cadou_*', 'order_items.cadou_*'],
        ],

        // Cerut pentru Biovitality (8 nov 2026), generic: analiza proprie a vizitelor, fără cookie-uri și fără nimic ținut în
        // browser (hash zilnic cu sare ștearsă a doua zi; nicio adresă IP păstrată). Scriptul paginilor (layout.final_body) trimite
        // pagina văzută la POST /api/statistici (luat din public/index.php înaintea sesiunii); coșul, comanda și căutările se notează
        // pe server. Rapoarte → Statistici. Oprit pe orice site până îl pune CRM-ul în licență; nu e în niciun pachet și în nicio
        // licență de dezvoltare. App\Support\Statistici, StatisticiAgregare, StatisticiRaport; docs/PLUGINURI.md, „Statistici site”.
        'statistici' => [
            'nume' => 'Statistici site',
            'descriere' => 'Analiza proprie a vizitelor, fără cookie-uri: vizitatori, surse (Google, rețele sociale, campanii), pagini, '
                . 'produse, căutări pe site, comenzi și venituri pe sursă, „Acum pe site” și impactul unei postări pe ore.',
            'categorie' => 'analiza',
            'scurt' => 'Câți vizitatori ai și de unde vin, fără cookie-uri.',
            'ce_poti_face' => [
                'Vezi câți vizitatori ai și ce pagini citesc.',
                'Afli de unde vin: Google, rețele sociale, campanii.',
                'Vezi câte comenzi și ce venit aduce fiecare sursă.',
                'Vezi cine e pe site chiar acum.',
                'Nu folosește cookie-uri.',
            ],
            'necesita' => [],
            'rute_admin' => ['/admin/statistici', '/admin/statistici/*'],
            'rute_publice' => ['POST /api/statistici'],
            'meniu' => [
                ['grup' => 'rapoarte', 'ordine' => 5, 'eticheta' => 'Statistici', 'href' => '/admin/statistici', 'icon' => 'stats',
                    'activ' => ['/admin/statistici']],
            ],
            'cron' => ['scripts/statistici-agregare.php' => 'vizibil'],
            'tabele' => ['statistici_*', 'orders.statistici_*'],
        ],

        // Mutarea unui site WooCommerce (docs/MAGAZIN-WC.md): două pluginuri noi, scrise o singură dată de pista A, cu dependențele și
        // tabelele lor (migrările rezervate 0075, 0079). Oprite pe orice site până le pune CRM-ul în licență; în licența de dezvoltare
        // „ateliere”. `descarcari` e construit (pista I, decembrie 2026): merge în orice magazin al CMS-ului (magazinul obișnuit și cel
        // al unui site mutat de pe WooCommerce; App\Support\Descarcari, DescarcariController; docs/PLUGINURI.md, „Descărcări”).
        // `date_evenimente` e construit (pista K, decembrie 2026): datele produselor, paginile din panou și participanții pentru orice
        // magazin al CMS-ului; calendarul public și alegerea datei pe pagina produsului, deocamdată doar pe un site mutat de pe
        // WooCommerce (App\Support\DateEvenimente, DateEvenimenteController; docs/PLUGINURI.md, „Date pentru evenimente”). Al treilea
        // plugin rezervat de pista A, `automatizari` (migrarea 0078), e acum pluginul general al automatizărilor newsletterului (mai sus).
        'descarcari' => [
            'nume' => 'Descărcări',
            'descriere' => 'Fișierele produselor descărcabile: păstrate în afara site-ului, date după plată, cu limite și expirare, '
                . 'lista lor în contul clientului și în emailuri.',
            'categorie' => 'produse',
            'scurt' => 'Vinzi fișiere: clientul le descarcă după plată.',
            'ce_poti_face' => [
                'Pui fișiere la produse: ghiduri, cursuri, materiale.',
                'Clientul primește linkul de descărcare după plată.',
                'Stabilești de câte ori se poate descărca și până când.',
            ],
            'necesita' => ['magazin'],
            'bani' => true,
            'rute_admin' => ['/admin/descarcari', '/admin/products/{id}/fisiere', '/admin/orders/{id}/descarcari'],
            // Clienții au plătit fișierele: linkurile din emailurile trimise merg oricare ar fi starea pluginului.
            'rute_mereu_deschise' => ['GET /descarcare/{id}/{semnatura}'],
            'meniu' => [
                ['grup' => 'produse', 'ordine' => 12, 'eticheta' => 'Descărcări', 'href' => '/admin/descarcari', 'icon' => 'download',
                    'activ' => ['/admin/descarcari']],
            ],
            'tabele' => ['produse_fisiere', 'permisiuni_descarcare', 'jurnal_descarcari', 'products.descarcari_*'],
        ],

        'date_evenimente' => [
            'nume' => 'Date pentru evenimente',
            'descriere' => 'Datele unui produs-eveniment (zilele, orele, nota) și participanții fiecărei date; pe un magazin mutat de pe '
                . 'WooCommerce, și alegerea datei la cumpărare și calendarul evenimentelor.',
            'categorie' => 'produse',
            'scurt' => 'Vinzi locuri la ateliere și evenimente, pe date.',
            'ce_poti_face' => [
                'Pui zilele, orele și o notă la fiecare eveniment.',
                'Vezi participanții plătiți ai fiecărei date și îi descarci într-un fișier.',
                'Pe un magazin mutat de pe WooCommerce: clientul alege data când cumpără, iar evenimentele apar într-un calendar.',
            ],
            'necesita' => ['catalog'],
            'rute_admin' => ['/admin/products/evenimente', '/admin/products/evenimente/*', '/admin/products/{id}/date'],
            'meniu' => [
                ['grup' => 'produse', 'ordine' => 13, 'eticheta' => 'Evenimente', 'href' => '/admin/products/evenimente', 'icon' => 'products',
                    'activ' => ['/admin/products/evenimente']],
            ],
            'tabele' => ['produse_date'],
        ],

        'migrare_wordpress' => [
            'nume' => 'Migrare din WordPress',
            'descriere' => 'Unealtă internă ANDAXI: importul clienților și al listelor de email dintr-o copie WordPress.',
            'categorie' => 'continut',
            'scurt' => '',
            'ce_poti_face' => [],
            'necesita' => [],
            'intern' => true,
            'rute_admin' => ['POST /admin/users/import-backup'],
            'tabele' => [],
        ],
    ],

    /**
     * Rute folosite de mai multe pluginuri, al căror proprietar depinde de un
     * parametru al cererii (din rută, din adresă sau din formular). Regulile se
     * citesc în ordine; prima care se potrivește câștigă. O regulă fără condiții
     * se potrivește mereu. O listă de pluginuri înseamnă „oricare dintre ele”.
     * O valoare terminată în „*” e un prefix.
     */
    'rute_impartite' => [
        'GET /admin/emails/{section}' => [
            [['ruta.section' => ['automation']], 'magazin'],
            [['ruta.section' => ['newsletters'], 'get.tab' => ['ecommerce']], 'magazin'],
            [['ruta.section' => ['newsletters'], 'get.tab' => ['contact_forms', 'history']], 'nucleu'],
            [['ruta.section' => ['newsletters']], 'newsletter'],
            [[], 'nucleu'],
        ],
        'POST /admin/emails' => [
            [['post.section' => ['template-single', 'template-toggle', 'automation',
                'newsletter-ecommerce-save', 'newsletter-ecommerce-send-test']], 'magazin'],
            [['post.section' => ['newsletter-*']], 'newsletter'],
            [[], 'nucleu'],
        ],
        'GET /admin/emails/builder' => [
            [['get.type' => ['ecommerce']], 'magazin'],
            // 26 nov 2026: conținutul unui email dintr-o automatizare (același builder).
            [['get.type' => ['automatizare']], 'automatizari'],
            [[], 'newsletter'],
        ],
        'POST /admin/emails/builder' => [
            [['post.builder_type' => ['ecommerce']], 'magazin'],
            [['post.builder_type' => ['automatizare']], 'automatizari'],
            [[], 'newsletter'],
        ],
        'POST /admin/emails/builder/preview' => [
            [[], ['newsletter', 'magazin']],
        ],
        // WP-21 (C11d): coperta și titlul unui link video pentru blocul „Video / TikTok” (newslettere și emailuri ecommerce).
        'POST /admin/emails/builder/video-lookup' => [
            [[], ['newsletter', 'magazin']],
        ],
        // 26 nov 2026: produsele blocului „Produse” (newslettere și emailuri ecommerce), ca preview-ul.
        'GET /admin/emails/builder/produse' => [
            [[], ['newsletter', 'magazin']],
        ],
        // Jurnalul anti-robot al formularelor: înregistrarea e a conturilor, checkout-ul al magazinului.
        'GET /admin/users/security' => [
            [[], ['magazin', 'conturi_clienti']],
        ],
        // Acțiunile în masă din comenzi: AWB-ul e al livrării FAN, retrimiterea în ERP a ERP-ului.
        'POST /admin/orders/bulk' => [
            [['post.bulk_action' => ['awb']], 'livrare_fan'],
            [['post.bulk_action' => ['erp_retry']], 'erp'],
            [[], 'magazin'],
        ],
        'GET /admin/settings/payments' => [
            [[], ['magazin', 'plata_stripe', 'plata_euplatesc', 'plata_bt']],
        ],
        'POST /admin/settings/payments' => [
            [[], ['magazin', 'plata_stripe', 'plata_euplatesc', 'plata_bt']],
        ],
    ],

    /**
     * Pachetele de abonament (propunere din analiză; sursa adevărului va fi
     * CRM-ul). Aici le folosesc doar uneltele de dezvoltare și testele.
     * „cel_putin_una_din”: pachetul cere cel puțin unul; uneltele le pun pe toate.
     */
    'pachete' => [
        'prezentare' => [
            'nume' => 'Prezentare',
            'pluginuri' => [],
            'optionale' => ['blog', 'newsletter', 'chat_live'],
        ],
        'catalog' => [
            'nume' => 'Catalog',
            'pluginuri' => ['catalog'],
            'optionale' => ['blog', 'newsletter', 'chat_live', 'recenzii', 'cereri_oferta'],
        ],
        'magazin' => [
            'nume' => 'Magazin',
            'pluginuri' => ['catalog', 'magazin', 'livrare_fan'],
            'cel_putin_una_din' => ['plata_stripe', 'plata_euplatesc', 'plata_bt'],
            'optionale' => ['blog', 'newsletter', 'chat_live', 'recenzii', 'cupoane', 'fidelitate', 'conturi_clienti', 'erp'],
        ],
        'asociatie' => [
            'nume' => 'Asociație',
            'pluginuri' => ['conturi_clienti', 'plata_stripe', 'donatii', 'membri'],
            'optionale' => ['blog', 'newsletter', 'chat_live'],
        ],
    ],

    /**
     * Licențele de dezvoltare ale celor patru site-uri existente, scrise explicit
     * (tools/dev/licenta.php <site>, compara-cu-baza.sh --licenta=bioscem,
     * instantaneu-rute.php). Doar pentru teste: ce funcții are codul vechi al
     * fiecărui site (din repo-ul lui), nu contractul clientului. Contractul îl
     * hotărăște CRM-ul și nu stă în acest repo.
     *
     * Scrise de mână, nu „tot ce e portat”: un plugin portat mai târziu (de exemplu
     * cereri_oferta din grafoanaytis) nu intră singur în licența Bioscem, deci
     * comparația cu Bioscem nu-l poate ascunde. Un plugin nou intră aici doar
     * explicit, cu motivul lui.
     */
    'licente_dev' => [
        // Ce avea codul Bioscem la 4915478 (tot ce era portat, fără unealta internă);
        // instantaneu-rute.php verifică lista. plata_stripe rămâne până la decizia OD-33.
        'bioscem' => ['catalog', 'magazin', 'livrare_fan', 'plata_stripe', 'plata_euplatesc', 'plata_bt', 'link_plata', 'erp',
            'cupoane', 'fidelitate', 'recenzii', 'precomenzi', 'oferte_bbd', 'produse_promo', 'conturi_clienti', 'blog',
            'newsletter', 'chat_live', 'manechin', 'acorduri_gdpr'],
        // Codul Biovitality: fără EuPlătesc, BT și precomenzi; cu pachetele (pachete_produse), fișierele în cloud (fisiere_cloud) și
        // concurența (concurenta), toate portate.
        'biovitality' => ['catalog', 'magazin', 'livrare_fan', 'plata_stripe', 'link_plata', 'erp', 'cupoane', 'fidelitate',
            'recenzii', 'oferte_bbd', 'produse_promo', 'pachete_produse', 'conturi_clienti', 'blog', 'newsletter', 'chat_live',
            'fisiere_cloud', 'concurenta', 'manechin', 'acorduri_gdpr'],
        // vertij: asociația (conturi, Stripe, donații, membri), blogul și newsletterul; magazinul e adormit.
        'vertij' => ['conturi_clienti', 'plata_stripe', 'donatii', 'membri', 'blog', 'newsletter'],
        // grafoanaytis: catalog fără prețuri și cereri de ofertă în locul coșului (pachetul „Catalog”).
        'grafoanaytis' => ['catalog', 'cereri_oferta'],
        // ateliere (pachetul site-uri/ateliere/, un site WooCommerce mutat pe drumul capturat; docs/MAGAZIN-WC.md): magazinul cu plata
        // Stripe, cupoanele, conturile, blogul, newsletterul, statisticile și cele trei pluginuri noi; fără livrarea FAN (livrarea e
        // zero, fiecare produs e un serviciu). migrare_wordpress se adaugă doar pe durata mutării.
        'ateliere' => ['catalog', 'magazin', 'plata_stripe', 'cupoane', 'conturi_clienti', 'blog', 'newsletter', 'statistici', 'descarcari',
            'automatizari', 'date_evenimente'],
    ],
];
