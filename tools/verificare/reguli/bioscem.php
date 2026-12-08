<?php

declare(strict_types=1);

/**
 * Regulile încărcării anonimizate pentru Bioscem (tools/verificare/incarca.php --din=bioscem; docs/VERIFICARE.md,
 * „Încărcarea copiei”; planul de verificare §3.5.2). Acoperă fiecare tabel și fiecare coloană a schemei pe care o face
 * codul Bioscem la `4254ca4` (tools/dev/migrari/vechi/bs.sql: și tabelele avertismentului pe produs, product_warnings și
 * order_product_warnings; câmpurile SEO ale categoriilor și ale mărcilor sunt rânduri în seo_pages, tipurile „category”
 * și „brand”), plus ce adaugă migrările codului comun (database/migrari/asteptat.json) și tabelele runner-ului.
 *
 * Fiecare tabel are un mod:
 * - `anonimizeaza`: rândurile se copiază, cu coloanele din `transforma` schimbate în PHP între citire și scriere (datele
 *   personale nu ajung niciodată în baza copiei);
 * - `copiaza`: conținut public sau date de business (catalogul, paginile, nomenclatorul FAN), copiat cum e;
 * - `setari`: tabelul settings, copiat cu cheile din `setari` (mai jos) schimbate tot în drum;
 * - `doar_structura`: doar tabelul, niciun rând (jurnale cu IP-uri și cereri, resetări de parolă, acordurile GDPR cu CNP și
 *   semnătură, coșurile abandonate cu emailul și conținutul coșului).
 * Un tabel care nu e aici primește doar structura și apare pe ecran cu numele lui.
 *
 * Fiecare coloană a unui tabel copiat e numită fie în `pastreaza` (copiată cum e), fie în `transforma` (cu regula ei).
 * O coloană necunoscută oprește încărcarea înaintea oricărui rând (doar numele ei pe ecran), oricare i-ar fi numele: o
 * coloană nouă pe Bioscem (de exemplu dintr-o livrare SEO) cere întâi un rând aici. O coloană al cărei nume arată a date
 * personale (tiparul `TIPAR_PERSONAL` din tools/verificare/lib/live.php: email, telefon, nume, adresă, IP, parolă, token…)
 * păstrată cum e cere și motivul, în `motive`. `emailuri_publice` (cu motivul) scoate tabelul din căutarea generică a
 * adreselor de email de la final (aserțiunea A1): paginile, articolele și descrierile pot avea adresa magazinului.
 *
 * Regulile din `transforma` (tools/verificare/lib/incarcare.php, Transformari; H(x) = HMAC-SHA256 cu o sare aleatoare a
 * încărcării, ștearsă la final): `email` (E: `u` + 12 hex din H(adresa cu litere mici) + `@verificare.invalid`, aceeași
 * adresă dă același pseudonim în toate tabelele), `emailuri` (E pe fiecare adresă dintr-o listă), `email_admin`
 * (`admin<id>@verificare.invalid`), `telefon` (`07` + 8 cifre din H), `prenume` (`Client`), `nume` (6 hex mari din
 * H(email): `'email' => coloana`), `nume_client` / `nume_abonat` (`Client …` / `Abonat …` + 6 hex din H(nume): același
 * nume, același pseudonim, și în tabele diferite), `adresa` (`Strada Verificare N`), `numar_strada` (`1`), `cod_postal`
 * (`000000`), `text` (`[text anonimizat, N caractere]`; cu `'daca' => [coloana => valoare]` doar pe acele rânduri, iar pe
 * celelalte textul, public, rămâne cu fiecare adresă de email din el schimbată cu pseudonimul ei E), `ref`
 * (`anon-<id>`), `parola` (bcrypt al unei parole aleatoare, pe orice rând), `nul` (NULL, sau gol pe o coloană NOT NULL),
 * `valoare` (`'valoare' => …`, cu `'daca_nenul' => coloana`), `firma`, `cui`, `reg_com`, `subiect` (`'din' => coloana`),
 * `token` (64 hex noi), `cod_cupon` / `nume_cupon` / `cupon_comanda` (codurile unice devin `VERIF-<id>`, și în comenzi;
 * numele unui cupon unic, „Cupon unic VERIF-<id>”), `awb` (`DEMO<id>`), `awb_lista` (JSON-ul coletelor, fiecare AWB
 * rescris), `url_urmarire` (adresa FAN a noului AWB), `url_fara_interogare`. Un text gol sau NULL rămâne cum e (afară de
 * `parola` și `token`). Orașul și județul rămân (regulile livrării depind de ele), la fel sumele, stările, datele și
 * id-urile.
 *
 * Setările sunt și ele fail-closed (revizuirea WP-11b): o cheie din `settings` a sursei pe care n-o neutralizează lista de
 * mai jos și n-o știe codul (`cunoscute`: cheile codului comun și ale codului Bioscem la „ultimul commit revizuit”, din
 * tools/verificare/reguli/setari-cunoscute.php, generat de tools/dev/genereaza-setari-cunoscute.php; `cunoscute_tipar`:
 * familiile cu nume făcute din mers) oprește încărcarea înaintea oricărui rând, cu numele ei, ca o coloană fără regulă.
 * O cheie știută care arată a secret (parolă, cheie, jeton, IBAN) trebuie să fie neutralizată (altfel regulile au o greșeală).
 *
 * `versiune` crește la orice schimbare: o încărcare începută cu altă versiune nu se continuă cu --reia (--reincarca).
 * Biovitality, vertij și grafoanaytis primesc fișierele lor în porturile lor (WP-11b pentru Biovitality).
 */

$cunoscute = require __DIR__ . '/setari-cunoscute.php';

return [
    'site' => 'bioscem',
    // 2 (revizuirea WP-09): user_addresses.label transformată; adresele de email din recenziile aprobate, schimbate cu pseudonimul.
    // 3 (WP-18): reprezentantul și telefonul operatorului de pe acordul GDPR golite, emailul lui = adresa proprietarului
    // (valori private ale înghețării, OD-49: nu ajung pe copie).
    // 4 (WP-19, WP-20): coloanele noi ale catalogului (catalog/0026, catalog/0027) și transportul gratuit pe produs
    // (magazin/0028), copiate cum sunt.
    // 5 (WP-21): adresa de la care a venit o recenzie golită, marcajul de spam păstrat (recenzii/0030); „dat de” al produselor
    // promoționale (emailul adminului, produse_promo/0031) cu pseudonimul lui, „dat la” păstrat.
    // 6 (revizuirea WP-11b): lista albă a cheilor de setări (o cheie necunoscută și neneutralizată oprește încărcarea).
    // 7 (WP-22): blogul avansat (blog/0033): lățimea copertei, bibliografia și id-ul din WordPress ale articolelor, etichetele
    // și legăturile lor, copiate cum sunt (conținut public).
    // 8 (WP-24, WP-25): pages/blog_posts.requires_active_account copiate, users.email_confirmed_at păstrată (o dată),
    // customer_email_confirmations și stripe_events doar structura.
    // 9 (WP-26): quote_requests anonimizat (ca mesajele de contact), quote_submit_logs doar structura.
    // 10 (revizuirea WP-25): users.session_version păstrată (un contor); customer_email_confirmations.email_hash e într-un tabel
    // doar cu structura.
    // 11 (WP-R din 30 oct, newsletterul Bioscem e2e2d77 … 739f58c, newsletter/0040): lista „nu trimite” (amprenta adresei) și
    // jurnalul cererilor de confirmare (amprenta adresei, IP-ul) doar structura; pending_at/confirmed_at și attempts păstrate,
    // motivul opririi unei campanii anonimizat (răspunsul serverului de email poate avea o adresă); cheia de semnare a
    // linkurilor, pragul cheii vechi și starea limitei / cronului neutralizate.
    // 12 (WP-37, nucleu/0041, catalog/0042): robots, og:type, textul listelor și data paginilor SEO; textul categoriilor;
    // mărcile, etichetele produselor și legăturile lor (conținut public, copiat cum e).
    // 13 (WP-38, nucleu/0046, nucleu/0047): redirecționările site-ului copiate (adresele sunt publice; adminul care a adăugat
    // regula, cu pseudonimul emailului); jurnalul 404 doar structura (o copie nu are nevoie de el).
    // 14 (WP-39, catalog/0048): codul EAN al produselor (public, de pe ambalaj), copiat cum e.
    // 15 (WP-40, magazin/0051): sursa comenzii (felul vizitei: google, email, direct …; o categorie), copiată cum e.
    // 16 (portul Bioscem 807058e, livrare_fan/0052): ridicarea personală de la sediu pe comandă (bifa, adresa sediului — publică,
    // a magazinului — și momentul anunțului „gata de ridicare”), copiată cum e.
    // 17 (pluginul pachete_produse, pachete_produse/0055): conținutul pachetelor (`products.bundle_items_json`: din ce produse e
    // făcut un pachet, conținut public al catalogului), copiat cum e; până acum o coloană doar a codului Biovitality.
    // 18 (pluginul campanii, campanii/0054): campaniile de pe site și produsele lor, copiate cum sunt. Nicio dată personală:
    // numele campaniei, fereastra ei, pagina de deschidere (id-ul unei pagini), textele și culorile insignei și ale bannerului
    // (publice, pe site), id-uri de produse; niciun admin, nicio adresă. Pe o sursă fără ele (codul vechi) grupul nu are ce copia.
    // 19 (campanii/0056): pagina campaniei fără antet și subsol, bara și cardurile închise (bife) și textul de sub prețul
    // cardurilor (public, pe pagina campaniei), copiate cum sunt.
    // 20 (campanii/0057): colțurile cardurilor (o bifă), copiată cum e.
    // 21 (campanii/0058): oferta campaniei (tipul, numerele ei, prețul de campanie al produselor) și urma ei pe comenzi (campania,
    // textul ofertei, reducerea pe comandă și pe linie, prețul de dinainte al liniei): sume și texte ale magazinului, copiate cum sunt.
    // 22 (pluginul fisiere_cloud, fisiere_cloud/0059): cheile aplicației Windows, lacătele, versiunile și folderele cu parolă ale
    // fișierelor din cloud, doar structura (până acum doar în regulile Biovitality; codul comun le are acum pe orice bază), iar
    // setările bunny_* care pot deschide spațiul de stocare golite și bunny_enabled = 0 (o copie nu atinge fișierele adevărate).
    // 23 (pluginul concurenta, concurenta/0060): concurenții și prețurile lor (date de business ale produselor, publice; numele unui
    // magazin concurent e al unei firme), copiate cum sunt, în grupul catalogului (până acum doar în regulile Biovitality).
    // 24 (pluginul statistici, statistici/0061): evenimentele și agregatele statisticilor doar structura (o copie nu are nevoie de
    // ele; evenimentele au hash-ul zilnic al vizitatorilor), iar hash-ul zilnic de pe comenzi (orders.statistici_vizitator) golit.
    // 25 (pluginurile donatii și membri, din vertij, donatii/0062, membri/0063): donațiile (donatorii, sumele, abonamentele
    // Stripe), categoriile de membru cu câmpurile lor, cererile de înscriere cu răspunsurile și documentele lor (acte, diplome) și
    // plățile cotizației, doar structura (o copie nu primește webhook-uri și nu are nevoie de ele); pe conturi, categoria, starea
    // cererii și data până la care e activ contul păstrate (stări, nu date personale), codul de membru, poza de profil și clientul
    // Stripe golite.
    // 26 (nucleu/0067, „Vezi” din Emailuri trimise): conținutul păstrat al emailurilor trimise (HTML-ul lor comprimat: nume,
    // adrese, comenzi), doar structura; istoricul (`email_send_history`) rămâne cum era, anonimizat.
    // 27 (automatizari/0078, newsletter/0082, 26 nov 2026): automatizările newsletterului (fluxurile, emailurile lor, rulările
    // cu adresele abonaților, trimiterile, jurnalul) și etichetele abonaților, doar structura (o copie nu trimite fluxuri); pe
    // abonați, fanionul refuzului urmăririi (`fara_urmarire`, o stare, nu o dată personală) păstrat.
    // 28 (nucleu/0083, 30 nov 2026): numărătoarea pe zi a emailurilor trimise prin SMTP (limita zilnică), doar structura (o copie
    // nu trimite prin SMTP-ul site-ului și are limita ei de emailuri).
    // 29 (automatizari/0085, conturi_clienti/0086, 30 nov 2026): opririle emailurilor de serviciu ale automatizărilor (amprentele
    // adreselor), doar structura; momentul ultimei logări a unui cont (`users.last_login_at`, activitatea unei persoane) nu e în
    // `pastreaza`: transformarea `nul` îl golește pe copie.
    // 30 (cadouri_checkout/0087, 0089, pachete_produse/0088, decembrie 2026; plus campanii/0066, rămasă fără regulă): cadourile
    // din coș și conținutul lor (ale magazinului: numele, pragul, produsele), copiate; pe comenzi cadoul ales (id-ul, numele și
    // mărimea, ale magazinului), pe liniile comenzii cadoul și conținutul înghețat al unui pachet (produse și coduri ERP), pe
    // produse bifa „Stoc din produsele componente” și „arată și ascuns” al campaniei: niciuna nu e o dată a clientului, păstrate.
    // 31 (newsletter/0077, pista E, un site mutat de pe MailPoet): cozile și linkurile MailPoet, dezabonările (cu motivul scris la
    // sondaj), încercările greșite ale jetoanelor vechi și bugetul trimiterilor, doar structura; pe abonați, dovada consimțământului
    // (IP-urile) și amprentele jetoanelor MailPoet golite, prenumele și numele pseudonime, stările, sursa și datele păstrate.
    // 32 (catalog/0073, magazin/0074, descarcari/0075, conturi_clienti/0076, cupoane/0080, pista D, un site mutat de pe
    // WooCommerce): cardurile salvate (id-urile Stripe ale metodelor de plată), jetoanele de setare a parolei, folosirile
    // cupoanelor (amprenta adresei), permisiunile de descărcare (adresa clientului) și jurnalul descărcărilor, doar structura;
    // pe comenzi cheia comenzii WooCommerce (deschide comanda unui oaspete) devine o referință, pe conturi numele de utilizator
    // WordPress golit, pe cupoane descrierea anonimizată și adresele permise golite; notele comenzilor și datele liniilor (pot
    // numi participanți) anonimizate, cu cheile lor păstrate; id-urile WooCommerce, stările, regulile cupoanelor și fișierele
    // produselor (ale magazinului) păstrate.
    // 33 (date_evenimente/0079, pista K): datele produselor-eveniment (zilele, orele, nota scrisă de magazin), copiate.
    'versiune' => 33,
    'schema' => 'Nou-site-bioscem@c47f270 (tools/dev/migrari/vechi/bs.sql) + database/migrari/asteptat.json',
    // Pachetul de pluginuri pus pe copie (config/plugins.php → licente_dev) și pachetul site-ului (site-uri/<pachet>/).
    'licenta' => 'bioscem',
    'pachet' => 'bioscem',

    // Grupurile, în ordinea copierii. Un grup se copiază într-un singur instantaneu al sursei (START TRANSACTION WITH
    // CONSISTENT SNAPSHOT, READ ONLY) și se scrie pe copie într-o singură tranzacție: un grup oprit la jumătate nu lasă
    // nimic, iar --reia îl ia de la capăt. „comenzi” ține împreună tot ce leagă o comandă (clientul, cuponul, liniile,
    // plățile, punctele): cupoanele întâi, pentru codurile unice rescrise și în comenzi.
    'grupuri' => [
        'setari' => ['settings'],
        'platforma' => ['_platforma_migrari', '_platforma_stare'],
        'continut' => ['pages', 'seo_pages', 'seo_redirects', 'wp_harta', 'gallery_folders', 'gallery_images', 'mannequin_points', 'mannequin_point_products',
            'promotional_products', 'loyalty_points_rules'],
        'catalog' => ['product_categories', 'products', 'product_category_links', 'product_extra_fields', 'product_extra_field_values',
            'product_templates', 'product_template_fields', 'product_warnings', 'product_brands', 'product_tags', 'product_tag_links',
            // 32: fișierele produselor descărcabile (descarcari/0075).
            'produse_fisiere',
            // 33: datele produselor-eveniment (date_evenimente/0079; o dată arată spre un produs, fără chei străine).
            'produse_date',
            // 23: concurenții și prețurile lor (o celulă arată spre un produs, fără chei străine).
            'competition_partners', 'competition_prices'],
        // După catalog și conținut: o campanie arată spre o pagină și spre produse (id-uri, fără chei străine).
        'campanii' => ['campanii', 'campanii_produse'],
        // 30: cadourile din coș (un cadou arată spre produse, fără chei străine); înaintea comenzilor, care arată spre un cadou.
        'cadouri' => ['cadouri', 'cadouri_continut'],
        'blog' => ['blog_authors', 'blog_categories', 'blog_posts', 'blog_post_categories', 'blog_templates', 'blog_tags', 'blog_post_tags'],
        'fan' => ['fan_localities', 'fan_localities_extra_km', 'fan_lockers', 'fan_nomenclator_sync', 'fan_streets'],
        'comenzi' => ['coupons', 'users', 'user_addresses', 'orders', 'order_items', 'order_item_meta', 'order_notes', 'order_payment_links', 'bt_ipay_transactions',
            'loyalty_points_transactions', 'order_promo_items', 'order_product_warnings'],
        'recenzii' => ['product_reviews', 'reviews'],
        'newsletter' => ['newsletter_lists', 'newsletter_subscribers', 'newsletter_list_subscribers', 'newsletter_templates',
            'newsletter_optin_forms', 'newsletter_campaigns', 'newsletter_campaign_sends', 'newsletter_campaign_opens',
            'newsletter_campaign_clicks'],
        'mesaje' => ['contact_form_messages', 'email_logs', 'email_send_history', 'quote_requests'],
        'admini' => ['admins'],
    ],

    // Tabelele de lucru ale sincronizării FAN (o copie în curs, `fan_streets__sync`, sau păstrată, `__vechi`): regulile
    // tabelului de bază, în grupul lui.
    'modele' => [
        '/^(fan_[a-z_]+)__(sync|vechi)$/' => '$1',
    ],

    'tabele' => [
        // ── Doar structura ──
        'admin_activity_log' => ['mod' => 'doar_structura', 'motiv' => 'jurnalul adminilor: emailul și IP-ul lor, cereri'],
        'bt_ipay_log' => ['mod' => 'doar_structura', 'motiv' => 'jurnalul băncii: cererile și răspunsurile, cu datele cardului'],
        'checkout_submit_logs' => ['mod' => 'doar_structura', 'motiv' => 'IP-uri și browsere'],
        // 26: conținutul emailurilor trimise (nucleu/0067), doar structura.
        'email_send_bodies' => ['mod' => 'doar_structura', 'motiv' => 'conținutul emailurilor trimise: numele, adresele și comenzile destinatarilor'],
        // 28 (nucleu/0083): câte emailuri au plecat prin SMTP în fiecare zi; pe copie nu folosesc (are limita ei).
        'email_trimise_zilnic' => ['mod' => 'doar_structura', 'motiv' => 'numărătoarea zilnică a emailurilor trimise prin SMTP-ul site-ului'],
        'register_submit_logs' => ['mod' => 'doar_structura', 'motiv' => 'IP-uri și browsere'],
        'customer_password_resets' => ['mod' => 'doar_structura', 'motiv' => 'emailuri și jetoane de resetare a parolei'],
        'cart_abandonments' => ['mod' => 'doar_structura', 'motiv' => 'emailul, numele și conținutul coșului vizitatorilor'],
        'gdpr_agreements' => ['mod' => 'doar_structura', 'motiv' => 'acordurile semnate: CNP, buletin, semnătura (niciodată rânduri)'],
        // WP-25: linkurile de confirmare a adresei (hash-ul jetonului, al cui e contul) și evenimentele Stripe primite (id-urile
        // Stripe ale plăților; o copie nu primește webhook-uri, iar un eveniment notat ar face unul adevărat „duplicat”).
        'customer_email_confirmations' => ['mod' => 'doar_structura', 'motiv' => 'jetoanele de confirmare a adresei (hash) și contul lor'],
        // 24: statisticile site-ului (pluginul statistici): doar structura.
        'statistici_evenimente' => ['mod' => 'doar_structura', 'motiv' => 'evenimentele statisticilor: hash-ul zilnic al vizitatorilor'],
        'statistici_vizite' => ['mod' => 'doar_structura', 'motiv' => 'agregatele statisticilor: fără folos pe o copie'],
        'statistici_pagini' => ['mod' => 'doar_structura', 'motiv' => 'agregatele statisticilor'],
        'statistici_produse' => ['mod' => 'doar_structura', 'motiv' => 'agregatele statisticilor'],
        'statistici_cautari' => ['mod' => 'doar_structura', 'motiv' => 'căutările vizitatorilor pe site'],
        'statistici_comenzi' => ['mod' => 'doar_structura', 'motiv' => 'atribuirea comenzilor pe surse'],
        'statistici_zile' => ['mod' => 'doar_structura', 'motiv' => 'starea agregării statisticilor'],
        'stripe_events' => ['mod' => 'doar_structura', 'motiv' => 'evenimentele Stripe primite: id-urile plăților, fără folos pe o copie'],
        // 25: donațiile și membrii (din vertij): doar structura.
        'donations' => ['mod' => 'doar_structura', 'motiv' => 'donațiile: numele și emailul donatorilor, sumele, abonamentele Stripe'],
        'professions' => ['mod' => 'doar_structura', 'motiv' => 'categoriile de membru: fără folos pe o copie a unui site fără membri'],
        'profession_fields' => ['mod' => 'doar_structura', 'motiv' => 'câmpurile categoriilor de membru'],
        'account_verifications' => ['mod' => 'doar_structura', 'motiv' => 'cererile de înscriere: răspunsurile, IP-ul, browserul, jetonul confirmării'],
        'account_verification_documents' => ['mod' => 'doar_structura', 'motiv' => 'documentele cererilor (acte, diplome): numele fișierelor'],
        'account_activations' => ['mod' => 'doar_structura', 'motiv' => 'plățile cotizației: sumele, sesiunile Stripe, chitanțele'],
        // WP-26: trimiterile cererilor de ofertă (hash-ul adresei vizitatorului), doar pentru limită.
        'quote_submit_logs' => ['mod' => 'doar_structura', 'motiv' => 'trimiterile cererilor de ofertă: hash-ul adresei IP a vizitatorului'],
        // WP-R din 30 oct (newsletter/0040). Lista „nu trimite” ține doar amprenta SHA-256 a adresei unui abonat șters: o adresă
        // cunoscută se poate verifica împotriva ei, deci e o dată personală (pseudonimă); pe copie nu trebuie (fail-closed).
        'newsletter_suprimate' => ['mod' => 'doar_structura', 'motiv' => 'lista „nu trimite”: amprenta SHA-256 a adresei fiecărui abonat șters'],
        // 27: automatizările newsletterului și etichetele abonaților.
        'automatizari' => ['mod' => 'doar_structura', 'motiv' => 'fluxurile automate: o copie nu trimite emailuri'],
        'automatizari_pasi' => ['mod' => 'doar_structura', 'motiv' => 'pașii fluxurilor'],
        'automatizari_emailuri' => ['mod' => 'doar_structura', 'motiv' => 'conținutul emailurilor fluxurilor'],
        'automatizari_rulari' => ['mod' => 'doar_structura', 'motiv' => 'trecerea abonaților prin fluxuri: adresa de email, comanda, prenumele'],
        'automatizari_trimiteri' => ['mod' => 'doar_structura', 'motiv' => 'emailurile trimise de fluxuri, cu deschiderile și clicurile'],
        'automatizari_jurnal' => ['mod' => 'doar_structura', 'motiv' => 'jurnalul fluxurilor'],
        // 28: opririle emailurilor de serviciu.
        'automatizari_opriri' => ['mod' => 'doar_structura', 'motiv' => 'amprentele adreselor care au oprit emailurile automate de serviciu'],
        'newsletter_etichete' => ['mod' => 'doar_structura', 'motiv' => 'etichetele abonaților'],
        'newsletter_abonati_etichete' => ['mod' => 'doar_structura', 'motiv' => 'ce etichete are fiecare abonat'],
        'newsletter_cereri_confirmare' => ['mod' => 'doar_structura', 'motiv' => 'cererile de abonare și de link de dezabonare: amprenta adresei și IP-ul (2 zile)'],
        // newsletter/0077 (pista E): arhiva MailPoet a unui site mutat; pe celelalte site-uri goale. Cozile, linkurile și bugetul nu au date
        // personale, dar o copie nu le folosește; dezabonările au textul scris de om la sondaj; nepotrivirile, încercările unui jeton.
        'newsletter_mailpoet_cozi' => ['mod' => 'doar_structura', 'motiv' => 'cozile MailPoet importate (id-uri), doar pentru adresele vechi'],
        'newsletter_mailpoet_linkuri' => ['mod' => 'doar_structura', 'motiv' => 'linkurile emailurilor MailPoet arhivate, doar pentru adresele vechi'],
        'newsletter_dezabonari' => ['mod' => 'doar_structura', 'motiv' => 'dezabonările, cu motivul scris de abonat la sondaj'],
        'newsletter_mailpoet_nepotriviri' => ['mod' => 'doar_structura', 'motiv' => 'încercările greșite ale jetoanelor vechi MailPoet, pe abonat'],
        'buget_trimitere' => ['mod' => 'doar_structura', 'motiv' => 'bugetul trimiterilor (jetoanele), al site-ului live'],
        // 32 (pista D, un site mutat de pe WooCommerce).
        'metode_plata_salvate' => ['mod' => 'doar_structura', 'motiv' => 'cardurile salvate ale clienților: id-urile Stripe ale metodelor de plată, ultimele cifre'],
        'parole_setare' => ['mod' => 'doar_structura', 'motiv' => 'jetoanele (hash) cu care un client importat își pune parola'],
        'cupoane_folosiri' => ['mod' => 'doar_structura', 'motiv' => 'cine a folosit un cupon: contul sau amprenta adresei'],
        'permisiuni_descarcare' => ['mod' => 'doar_structura', 'motiv' => 'dreptul de descărcare al fiecărui client: adresa lui, contul, comanda'],
        'jurnal_descarcari' => ['mod' => 'doar_structura', 'motiv' => 'când a descărcat fiecare client'],
        // WP-38 (nucleu/0047): adresele negăsite ale site-ului live (fără IP, dar o cale poate avea orice a scris cineva).
        'seo_404_log' => ['mod' => 'doar_structura', 'motiv' => 'adresele cerute pe site-ul live care au dat 404 (texte scrise de vizitatori)'],
        // 22 (pluginul fisiere_cloud, fisiere_cloud/0059; din regulile Biovitality, aceleași): o copie nu le folosește.
        'admin_app_tokens' => ['mod' => 'doar_structura', 'motiv' => 'jetoanele aplicației Windows a adminilor: hash-ul jetonului, IP-ul ultimei folosiri'],
        'bunny_protected_folders' => ['mod' => 'doar_structura', 'motiv' => 'parolele dosarelor din cloud (hash) și emailul celui care le-a pus'],
        'bunny_folder_unlocks' => ['mod' => 'doar_structura', 'motiv' => 'cine a deschis un dosar protejat din cloud (adresa lui) și încercările greșite'],
        'file_locks' => ['mod' => 'doar_structura', 'motiv' => 'blocările fișierelor din cloud: emailul adminului, nota lui, căile documentelor'],
        'file_versions' => ['mod' => 'doar_structura', 'motiv' => 'versiunile fișierelor din cloud: emailul adminului, căile documentelor'],

        // 23 (pluginul concurenta, concurenta/0060; din regulile Biovitality, aceleași): concurenții și prețurile lor, date de business
        // publice, copiate cum sunt.
        'competition_partners' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'website', 'has_campaign', 'campaign_start', 'campaign_end',
            'is_active', 'sort_order', 'created_at'], 'motive' => ['name' => 'numele unui magazin concurent (o firmă, public)']],
        'competition_prices' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'partner_id', 'product_id', 'price', 'campaign_active', 'campaign_price',
            'campaign_start', 'campaign_end', 'out_of_stock', 'only_in_store', 'product_url', 'updated_at']],

        // ── Setările ──
        'settings' => ['mod' => 'setari', 'pastreaza' => ['key', 'value'], 'emailuri_publice' => 'textele site-ului (antet, subsol, '
            . 'emailuri) au adresa magazinului; destinatarii și cheile secrete le schimbă lista „setari” de mai jos'],

        // ── Runner-ul migrărilor (o bază deja adoptată) ──
        '_platforma_migrari' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'ord', 'proprietar', 'tip', 'sha256', 'blocanta', 'rezultat',
            'operatii', 'cursor_json', 'cod_versiune', 'server_versiune', 'inceputa_la', 'terminata_la', 'durata_ms']],
        '_platforma_stare' => ['mod' => 'copiaza', 'pastreaza' => ['cheie', 'valoare', 'actualizata_la']],

        // ── Conținut public ──
        'pages' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'title', 'slug', 'html_content', 'css_content', 'js_content', 'is_published',
            'deleted_at', 'created_at', 'updated_at',
            // WP-24 (nucleu/0034): pagina e doar pentru membri.
            'requires_active_account'], 'emailuri_publice' => 'paginile site-ului (contact, termeni) au adresa magazinului'],
        // Categoriile și mărcile au titlul și descrierea pentru Google aici (page_type „category” și „brand”, Bioscem 93d803f).
        // WP-37 (nucleu/0041): robots, og:type, textul de deasupra listelor și data ultimei schimbări, publice.
        'seo_pages' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'page_type', 'page_ref', 'title', 'description', 'canonical_url', 'image_url',
            'robots', 'og_type', 'intro_html', 'updated_at'],
            'emailuri_publice' => 'textele pentru Google ale paginilor sunt publice'],
        // WP-38 (nucleu/0046): harta adreselor vechi (publică: adresele și țintele site-ului); emailul adminului care a pus regula,
        // pseudonim.
        'seo_redirects' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'from_hash', 'from_path', 'is_prefix', 'to_url', 'code', 'is_active',
            'source', 'note', 'hits', 'last_hit_at', 'created_at', 'updated_at'], 'motive' => ['note' => 'nota publică a unei redirecționări',
            'from_path' => 'adresa veche, publică', 'to_url' => 'ținta, publică'],
            'transforma' => ['created_by' => ['email']]],
        // Adoptarea WordPress (nucleu/0069): harta adreselor vechi pe ID-uri, publică (slug-urile și căile site-ului mutat),
        // citită de stratul de adrese WordPress. Goală pe un site care nu vine din WordPress. Copiată, ca o copie de verificare a
        // unui site adoptat să dea aceleași 301-uri pe adresele vechi.
        'wp_harta' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'wp_id', 'tip', 'slug_wp', 'cale', 'stare', 'ordine', 'fisier', 'pagina_id'],
            'motive' => ['slug_wp' => 'slug-ul vechi WordPress, public', 'cale' => 'adresa veche, publică', 'fisier' => 'calea fișierului unui atașament, publică']],
        // Adoptarea WordPress (nucleu/0068): amprentele importului (hash-ul fiecărui rând scris, ca reimportul să nu scrie peste
        // munca oamenilor). Fără date personale (doar hash-uri sha256 și id-uri), dar o copie de verificare nu se reimportă: doar
        // structura. Goală pe un site care nu vine din WordPress.
        'import_amprente' => ['mod' => 'doar_structura', 'motiv' => 'amprentele importului WordPress (hash-urile rândurilor scrise): o copie nu se reimportă'],
        // Adoptarea WordPress pe drumul capturat (nucleu/0070): paginile capturate ale unui site mutat de pe WordPress, cu
        // fragmentele, răspunsurile înghețate, formularele (destinatarul lor e o adresă de email) și galeriile. Goale pe un site
        // care nu vine din WordPress; o copie de verificare le ia doar structura (se refac din captură, la import).
        'pagini_capturate' => ['mod' => 'doar_structura', 'motiv' => 'paginile capturate ale unui site mutat de pe WordPress: se refac din captură, la import'],
        'fragmente_capturate' => ['mod' => 'doar_structura', 'motiv' => 'antetele, subsolurile și bannerele capturate: se refac din captură, la import'],
        'raspunsuri_inghetate' => ['mod' => 'doar_structura', 'motiv' => 'răspunsurile înghețate din captură (robots, sitemap-uri, feed-uri): se refac la import'],
        'formulare_compat' => ['mod' => 'doar_structura', 'motiv' => 'formularele capturate, cu destinatarul lor (o adresă de email): se refac la import'],
        'galerii_capturate' => ['mod' => 'doar_structura', 'motiv' => 'galeriile capturate: se refac din captură, la import'],
        'galerii_capturate_elemente' => ['mod' => 'doar_structura', 'motiv' => 'elementele galeriilor capturate: se refac din captură, la import'],
        // Rapoartele CSP ale cadrului capturat (nucleu/0071): numărători pe zi, fără nimic despre vizitator, ale site-ului de pe care vin.
        'rapoarte_csp' => ['mod' => 'doar_structura', 'motiv' => 'rapoartele CSP ale site-ului (numărători pe zi): ale site-ului, nu ale copiei'],
        // Regiunile dinamice ale documentelor capturate (nucleu/0072; pista A a mutării unui site WooCommerce): octeții capturați ai
        // fiecărei regiuni (pot arăta starea unui coș capturat), refăcuți din captură la import. Goale pe un site fără regiuni.
        'regiuni_capturate' => ['mod' => 'doar_structura', 'motiv' => 'regiunile dinamice ale documentelor capturate: se refac din captură, la import'],
        'gallery_folders' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'slug', 'created_at'],
            'motive' => ['name' => 'numele unui dosar al galeriei']],
        'gallery_images' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'title', 'media_type', 'image_url', 'folder_id', 'alt_text', 'sort_order',
            'is_active', 'created_at'], 'emailuri_publice' => 'titlurile pozelor publice'],
        'mannequin_points' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'point_key', 'label', 'x_percent', 'y_percent', 'sort_order', 'is_active',
            'created_at', 'updated_at'], 'emailuri_publice' => 'etichetele publice ale manechinului'],
        'mannequin_point_products' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'point_id', 'product_id', 'created_at']],
        'promotional_products' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'notes', 'is_active', 'sort_order', 'created_at'],
            'motive' => ['name' => 'numele unui produs promoțional'], 'emailuri_publice' => 'notele produselor promoționale ale magazinului'],
        'loyalty_points_rules' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'description', 'multiplier', 'min_order_total', 'category_id',
            'starts_at', 'ends_at', 'is_active', 'created_at', 'updated_at'], 'motive' => ['name' => 'numele unei reguli de puncte'],
            'emailuri_publice' => 'descrierile regulilor de puncte, publice'],

        // ── Catalogul ──
        'product_categories' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'slug', 'created_at',
            // WP-37 (catalog/0042): textul public de deasupra listei categoriei.
            'intro_html'], 'motive' => ['name' => 'numele categoriei']],
        // WP-37 (catalog/0042): mărcile și etichetele produselor (din câmpul Marcă și din etichete) și legăturile lor, publice.
        'product_brands' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'slug', 'created_at'], 'motive' => ['name' => 'numele public al unei mărci']],
        'product_tags' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'slug', 'created_at'], 'motive' => ['name' => 'numele public al unei etichete de produs']],
        'product_tag_links' => ['mod' => 'copiaza', 'pastreaza' => ['product_id', 'tag_id']],

        // ── Campaniile de pe site (pluginul campanii, campanii/0054): conținut public, copiat cum e ──
        'campanii' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'nume', 'slug', 'pornita', 'incepe_la', 'se_termina_la', 'pagina_id',
            'pagina_la_intrare', 'text_inapoi', 'insigna_text', 'insigna_fundal', 'insigna_culoare', 'banner_pornit', 'banner_text',
            'banner_link', 'banner_fundal', 'banner_culoare', 'banner_font', 'banner_marime', 'banner_lipit', 'created_at', 'updated_at',
            'fara_antet_subsol', 'bara_inchisa', 'carduri_inchise', 'text_sub_pret', 'carduri_drepte', 'oferta_tip', 'oferta_n', 'oferta_m',
            'oferta_procent'],
            'motive' => ['nume' => 'numele campaniei, dat de magazin (de exemplu „Black Friday”), nu al unei persoane'],
            'emailuri_publice' => 'textul bannerului și al insignei e public (pe fiecare pagină a site-ului) și poate avea adresa magazinului'],
        'campanii_produse' => ['mod' => 'copiaza', 'pastreaza' => ['campanie_id', 'product_id', 'pret_campanie']],
        // 30 (cadouri_checkout/0087, 0089): cadourile din coș, ale magazinului (numele, poza, descrierea, pragul, perioada) și conținutul
        // lor (produsele sau codurile ERP, cantitatea, mărimea).
        'cadouri' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'nume', 'imagine', 'descriere', 'prag', 'activ', 'valabil_de', 'valabil_pana',
            'ordine', 'created_at', 'updated_at'],
            'motive' => ['nume' => 'numele cadoului, dat de magazin (de exemplu „Mostră de ceai”), nu al unei persoane'],
            'emailuri_publice' => 'descrierea cadoului e publică (în coș) și poate avea adresa magazinului'],
        'cadouri_continut' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'cadou_id', 'product_id', 'cod_erp', 'nume', 'cantitate', 'ordine', 'varianta'],
            'motive' => ['nume' => 'numele produsului din cadou (din catalog sau din ERP)']],
        'products' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'sku', 'category', 'category_id', 'product_template_id', 'slug',
            'short_description', 'description', 'product_highlights', 'price', 'vat_percent', 'vat_included', 'sale_price', 'sale_price_periods_json',
            'discount_badge_mode', 'bbd_enabled', 'bbd_entries_json', 'post_cart_note_enabled', 'post_cart_note_text', 'stock', 'out_of_stock',
            'preorder_enabled', 'preorder_max_per_order', 'preorder_max_total', 'weight_grams', 'image_url', 'gallery_json', 'gallery_images_json',
            'similar_products_json', 'badge_popular', 'badge_best_seller', 'badge_seasonal', 'is_active', 'deleted_at', 'created_at', 'updated_at',
            'brand', 'tags_json', 'preview_token', 'sort_position', 'hidden_in_catalog', 'free_shipping', 'ean', 'bundle_items_json',
            // 32 (catalog/0073): id-ul și tipul produsului în WooCommerce, virtual, descărcabil.
            'wc_id', 'wc_tip', 'wc_virtual', 'wc_descarcabil',
            // 30 (pachete_produse/0088, campanii/0066): bifa pachetului și „arată și ascuns” al campaniei.
            'bundle_stock_from_components', 'campanie_arata_ascuns',
            // 32 (descarcari/0090, pista I): limita și expirarea descărcărilor produsului (numere ale magazinului).
            'descarcari_limita', 'descarcari_zile'],
            'motive' => ['name' => 'numele produsului',
            'preview_token' => 'cheia linkului de ciornă al unui produs inactiv (WP-19): a produsului, nu a unui client; copia e privată'],
            'emailuri_publice' => 'descrierile produselor pot avea adresa magazinului'],
        'product_category_links' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'product_id', 'category_id']],
        // 32 (descarcari/0075): fișierele produselor descărcabile (numele arătat și adresa fișierului, ale magazinului).
        // 32 (descarcari/0090, pista I): calea fișierului în dosarul privat și mărimea lui (fișierul însuși nu e în bază).
        'produse_fisiere' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'product_id', 'wc_download_id', 'nume', 'cale', 'ordine', 'created_at', 'fisier', 'marime'],
            'motive' => ['nume' => 'numele fișierului unui produs (de exemplu „Materialul atelierului”), dat de magazin']],
        // 33 (date_evenimente/0079, pista K): datele unui produs-eveniment (zilele, orele, nota arătată lângă dată, ale magazinului).
        'produse_date' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'product_id', 'data_inceput', 'data_sfarsit', 'ora_inceput', 'ora_sfarsit', 'toata_ziua',
            'nota', 'ordine', 'activ', 'wc_cheie', 'created_at', 'updated_at'],
            'motive' => ['nota' => 'nota unei date a evenimentului (programul, locul), scrisă de magazin'],
            'emailuri_publice' => 'nota unei date poate avea adresa magazinului'],
        'product_extra_fields' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'field_key', 'field_type', 'placeholder', 'default_value',
            'is_required', 'sort_order', 'is_active', 'created_at', 'updated_at', 'template_only'], 'motive' => ['name' => 'numele unui câmp al produselor']],
        'product_extra_field_values' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'product_id', 'field_id', 'value', 'created_at', 'updated_at'],
            'emailuri_publice' => 'valorile câmpurilor de produs sunt conținut public'],
        'product_templates' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'slug', 'description', 'html_content', 'css_content', 'js_content',
            'is_active', 'created_at', 'updated_at'], 'motive' => ['name' => 'numele unui șablon'],
            'emailuri_publice' => 'șabloanele paginilor de produs pot avea adresa magazinului'],
        'product_template_fields' => ['mod' => 'copiaza', 'pastreaza' => ['template_id', 'field_id', 'created_at']],
        // Avertismentul pe produs (Bioscem 0582ce9): textul lui e al produsului, nu al unui client.
        'product_warnings' => ['mod' => 'copiaza', 'pastreaza' => ['product_id', 'title', 'body', 'checkbox_label', 'updated_at'],
            'emailuri_publice' => 'textul avertismentului e public (fereastra din coș) și poate avea adresa magazinului'],

        // ── Blogul ──
        'blog_authors' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'slug', 'bio', 'avatar_url', 'is_active', 'created_at', 'updated_at'],
            'motive' => ['name' => 'autorii publici ai articolelor (semnătura de pe blog)'],
            'emailuri_publice' => 'prezentarea publică a autorului, de pe blog'],
        'blog_categories' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'slug', 'sort_order', 'is_active', 'created_at'],
            'motive' => ['name' => 'numele categoriei']],
        'blog_posts' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'title', 'slug', 'excerpt', 'category', 'category_id', 'event_start_date',
            'event_end_date', 'event_price', 'event_ticket_url', 'event_location', 'content', 'reading_minutes', 'published_at', 'is_published',
            'template_id', 'author_id', 'featured_image_url', 'video_url', 'deleted_at', 'created_at', 'updated_at',
            // WP-22 (blog/0033): lățimea copertei, bibliografia (conținut public al articolului), id-ul articolului în WordPress.
            'featured_image_width', 'references_html', 'wp_post_id',
            // WP-24 (nucleu/0034): articolul e doar pentru membri.
            'requires_active_account'],
            'emailuri_publice' => 'articolele pot avea adresa magazinului sau a unui organizator de eveniment, publice'],
        'blog_post_categories' => ['mod' => 'copiaza', 'pastreaza' => ['post_id', 'category_id']],
        // WP-22 (blog/0033): etichetele articolelor (publice) și legăturile lor.
        'blog_tags' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'slug', 'created_at'], 'motive' => ['name' => 'numele public al unei etichete de blog']],
        'blog_post_tags' => ['mod' => 'copiaza', 'pastreaza' => ['post_id', 'tag_id']],
        'blog_templates' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'slug', 'description', 'html_content', 'css_content', 'js_content',
            'is_active', 'created_at', 'updated_at'], 'motive' => ['name' => 'numele unui șablon'],
            'emailuri_publice' => 'șabloanele articolelor pot avea adresa magazinului'],

        // ── Nomenclatorul FAN (public) ──
        'fan_localities' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'county', 'locality', 'county_norm', 'locality_norm', 'created_at', 'updated_at']],
        'fan_localities_extra_km' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'county', 'locality', 'county_norm', 'locality_norm', 'exterior_km',
            'created_at', 'updated_at']],
        'fan_lockers' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'code', 'fan_id', 'name', 'county', 'locality', 'address', 'postcode', 'lat', 'lng',
            'county_norm', 'locality_norm', 'active', 'created_at', 'updated_at'], 'motive' => ['name' => 'numele public al unui FANbox',
            'address' => 'adresa publică a unui FANbox', 'postcode' => 'codul poștal public al unui FANbox']],
        'fan_nomenclator_sync' => ['mod' => 'copiaza', 'pastreaza' => ['lista', 'stare', 'sursa', 'cursor_json', 'pas', 'pasi_total', 'randuri',
            'pornit_la', 'activ_la', 'reusit_la', 'reusit_sursa', 'reusit_randuri', 'reusit_detalii', 'eroare', 'eroare_la']],
        'fan_streets' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'county', 'locality', 'street', 'street_id', 'range_from', 'range_to', 'parity',
            'postal_code', 'street_type', 'agency', 'county_norm', 'locality_norm', 'street_norm', 'row_key', 'created_at', 'updated_at'],
            'motive' => ['street' => 'nomenclatorul public al străzilor FAN', 'street_id' => 'nomenclatorul public al străzilor FAN',
                'street_type' => 'nomenclatorul public al străzilor FAN', 'street_norm' => 'nomenclatorul public al străzilor FAN']],

        // ── Comenzile și clienții ──
        'coupons' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'type', 'value', 'product_ids_json', 'category_ids_json', 'min_items_count',
            'max_items_count', 'max_uses_total', 'allowed_user_ids_json', 'apply_only_selected_products', 'is_unique', 'used_at', 'import_batch',
            'stacks_with_discounts', 'is_active', 'starts_at', 'ends_at', 'created_at',
            // 32 (cupoane/0080): regulile unui cupon WooCommerce (id-uri, sume, limite, fanioane).
            'wc_id', 'wc_tip', 'wc_minim', 'wc_maxim', 'wc_individual', 'wc_exclude_produse_json', 'wc_exclude_categorii_json', 'wc_exclude_reduse',
            'wc_limita_per_client', 'wc_limita_articole', 'wc_utilizari', 'wc_transport_gratuit'],
            'transforma' => [
                // Un cod unic nefolosit e un voucher la purtător care ar merge pe site-ul adevărat.
                'code' => ['cod_cupon'],
                'name' => ['nume_cupon'],
                // 32: descrierea (o scrie magazinul, poate numi clientul) și adresele permise (pe copie, cuponul nu mai e legat de adrese).
                'wc_descriere' => ['text'],
                'wc_emailuri_json' => ['nul'],
            ]],
        'users' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'loyalty_points', 'created_at',
            // WP-25 (conturi_clienti/0036): când a confirmat clientul adresa (o dată, nu adresa); de ea depind comenzile fără
            // cont arătate în cont, deci copia o păstrează.
            'email_confirmed_at',
            // Revizuirea WP-25 (conturi_clienti/0038): un număr care crește la resetarea parolei, nu un identificator de sesiune.
            'session_version',
            // 25 (membri/0063): categoria, starea cererii și data până la care e activ contul de membru (stări, nu date personale).
            'profession_id', 'account_status', 'account_active_until',
            // 32 (conturi_clienti/0076): id-ul contului WordPress (un număr).
            'wp_user_id'],
            'motive' => ['email_confirmed_at' => 'data confirmării adresei, nu adresa (regula comenzilor fără cont depinde de ea)',
                'session_version' => 'un contor (0, 1, 2…) al sesiunilor închise de o resetare a parolei, nu un id de sesiune',
                'profession_id' => 'categoria de membru (un id), nu o dată personală',
                'account_status' => 'starea cererii de membru (none, pending, approved…), nu o dată personală',
                'account_active_until' => 'până când e plătită cotizația (o dată), nu o dată personală'],
            'transforma' => [
                'first_name' => ['prenume'],
                'last_name' => ['nume', 'email' => 'email'],
                'email' => ['email'],
                'phone' => ['telefon'],
                'birth_date' => ['nul'],
                'gender' => ['nul'],
                // Auth::attempt compară în clar o parolă salvată necriptat (App\Support\ParolaAdmin): toate devin bcrypt aleatoare.
                'password_hash' => ['parola'],
                'google_id' => ['nul'],
                // 25 (membri/0063): codul de membru (un identificator), poza de profil și clientul Stripe.
                'member_code' => ['nul'],
                'avatar_url' => ['nul'],
                'stripe_customer_id' => ['nul'],
                // 29 (conturi_clienti/0086): momentul ultimei logări (activitatea unei persoane), golit pe copie.
                'last_login_at' => ['nul'],
                // 32 (conturi_clienti/0076): numele de utilizator WordPress (adesea numele persoanei).
                'wp_login' => ['nul'],
            ]],
        'user_addresses' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'user_id', 'city', 'county', 'is_default', 'created_at'],
            'transforma' => [
                // Eticheta o scrie clientul în contul lui („Acasă”, „Birou”, dar și „La mama, Elena …”): un text liber al lui.
                'label' => ['text'],
                'full_name' => ['nume_client'],
                'phone' => ['telefon'],
                'street' => ['adresa'],
                'street_no' => ['numar_strada'],
                'address_line1' => ['adresa'],
                'address_line2' => ['nul'],
                'postcode' => ['cod_postal'],
            ]],
        'orders' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'order_number', 'user_id', 'status', 'preorder_status', 'preorder_released_at',
            'payment_method', 'payment_status', 'paid_at', 'shipping_method', 'shipping_cost', 'shipping_manual', 'discount_total', 'loyalty_points_used',
            'loyalty_points_discount', 'loyalty_points_awarded', 'loyalty_points_pending_claim', 'loyalty_points_awarded_at', 'subtotal', 'total',
            'billing_city', 'billing_county', 'billing_is_company', 'shipping_same_as_billing', 'shipping_city', 'shipping_county', 'fan_locker_id',
            'fan_locker_name', 'fan_locker_address', 'fan_locker_city', 'fan_locker_county', 'fan_locker_postcode', 'fan_tracking_status',
            'fan_tracking_last_event_at', 'fan_tracking_synced_at', 'completed_awb_email_sent_at', 'deleted_at', 'created_at', 'updated_at',
            'ad_source', 'nl_campaign_id', 'erp_status', 'erp_order_id', 'erp_attempts', 'erp_last_attempt_at', 'erp_next_retry_at', 'erp_synced_at',
            'erp_factura_numar', 'paid_amount', 'edit_unlocked_at', 'erp_client_agresiv', 'erp_client_agresiv_versiune', 'manual_discount',
            'manual_discount_percent', 'terms_accepted_at', 'sursa', 'pickup_in_person', 'pickup_address', 'pickup_ready_notified_at',
            // campanii/0058: oferta campaniei pe comandă (id-ul campaniei, textul ofertei dat de magazin, reducerea).
            'campanie_id', 'campanie_oferta', 'campanie_reducere',
            // 32 (magazin/0074): id-ul comenzii în WooCommerce, starea ei acolo, suma rambursată.
            'wc_id', 'wc_status', 'wc_rambursat',
            // 30 (cadouri_checkout/0087, 0089): cadoul ales pe comandă (id-ul, numele și mărimea, ale magazinului).
            'cadou_id', 'cadou_nume', 'cadou_varianta'],
            'motive' => ['cadou_nume' => 'numele cadoului ales, dat de magazin, nu al clientului',
                'cadou_varianta' => 'mărimea cadoului (o etichetă a magazinului)',
                'pickup_address' => 'adresa sediului magazinului de la care se ridică comanda (publică; livrare_fan/0052), nu a clientului',
                'sursa' => 'felul vizitei (google, email, direct …; WP-40, magazin/0051): o categorie, fără nicio dată a clientului',
                'fan_locker_name' => 'FANbox-ul ales: date publice ale lockerului', 'fan_locker_address' => 'adresa publică a FANbox-ului',
                'fan_locker_postcode' => 'codul poștal public al FANbox-ului', 'completed_awb_email_sent_at' => 'doar data trimiterii, fără adresă'],
            'transforma' => [
                'stripe_session_id' => ['ref'],
                'stripe_payment_intent_id' => ['ref'],
                // 32 (magazin/0074): cheia comenzii WooCommerce deschide comanda unui oaspete.
                'wc_order_key' => ['ref'],
                'euplatesc_ep_id' => ['ref'],
                'euplatesc_approval' => ['ref'],
                'payment_error' => ['text'],
                // 24: hash-ul zilnic al vizitatorului care a comandat (pluginul statistici): nu ajunge pe copie.
                'statistici_vizitator' => ['nul'],
                'coupon_code' => ['cupon_comanda'],
                'billing_first_name' => ['prenume'],
                'billing_last_name' => ['nume', 'email' => 'billing_email'],
                'billing_phone' => ['telefon'],
                'billing_email' => ['email'],
                'billing_address_line1' => ['adresa'],
                'billing_address_line2' => ['nul'],
                'billing_postcode' => ['cod_postal'],
                'billing_company_name' => ['firma'],
                'billing_company_tax_id' => ['cui'],
                'billing_company_registration_no' => ['reg_com'],
                'shipping_first_name' => ['prenume'],
                'shipping_last_name' => ['nume', 'email' => 'billing_email'],
                'shipping_phone' => ['telefon'],
                'shipping_address_line1' => ['adresa'],
                'shipping_address_line2' => ['nul'],
                'shipping_postcode' => ['cod_postal'],
                'fan_awb' => ['awb'],
                'fan_awb_list' => ['awb_lista'],
                'fan_awb_inlocuite' => ['awb_lista'],
                'fan_tracking_url' => ['url_urmarire'],
                'completed_awb_email_error' => ['nul'],
                'notes' => ['text'],
                'admin_notes' => ['text'],
                'ad_click_id' => ['nul'],
                // Mesajele ERP-ului și motivele scrise în admin pot numi clientul.
                'erp_last_error' => ['text'],
                'erp_problems' => ['nul'],
                'edit_unlock_reason' => ['text'],
                'edit_unlocked_by' => ['email'],
                'manual_discount_reason' => ['text'],
            ]],
        'order_items' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'order_id', 'product_id', 'product_name', 'bbd_key', 'quantity', 'unit_price',
            'line_total', 'created_at', 'erp_discount_percent', 'erp_price_before', 'campanie_reducere', 'campanie_pret_initial',
            // 30 (cadouri_checkout/0087, pachete_produse/0088): linia cadoului și conținutul înghețat al unui pachet (produse, coduri ERP).
            'cadou_id', 'cadou_cod_erp', 'bundle_components_json',
            // 32 (magazin/0074): id-ul liniei în WooCommerce.
            'wc_item_id'],
            'motive' => ['product_name' => 'numele produsului cumpărat',
                'bundle_components_json' => 'conținutul pachetului cumpărat (produsele lui și codurile ERP), fără nicio dată a clientului']],
        // 32 (magazin/0074): datele unei linii WooCommerce (opțiunile alese: „Data atelierului”, „Participanți”); cheia e eticheta
        // magazinului, valoarea poate numi persoane.
        'order_item_meta' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'order_item_id', 'cheie'],
            'transforma' => [
                'valoare' => ['text'],
            ]],
        // 32 (magazin/0074): notele comenzilor WooCommerce (ale magazinului sau trimise clientului): textul și autorul pot numi persoane.
        'order_notes' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'order_id', 'pentru_client', 'created_at', 'wc_comment_id'],
            'transforma' => [
                'nota' => ['text'],
                'autor' => ['text'],
            ]],
        'order_payment_links' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'order_id', 'referinta', 'amount', 'status', 'procesator',
            'created_at', 'expires_at', 'paid_at'],
            'transforma' => [
                // Un link dintr-un email adevărat nu se deschide niciodată pe copie (aserțiunea A8).
                'token' => ['token'],
                'ep_id' => ['ref'],
                'approval' => ['ref'],
            ]],
        'bt_ipay_transactions' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'order_id', 'link_id', 'kind', 'mode', 'bt_order_number',
            'amount_minor', 'currency', 'approved_minor', 'loy_minor', 'deposited_minor', 'loy_deposited_minor', 'refunded_minor', 'loy_refunded_minor',
            'state', 'bt_status', 'loy_status', 'in_comanda', 'action_code', 'action_desc', 'op_pending', 'deposit_requested_at',
            'deposit_requested_minor', 'deposit_attempts', 'reminder_sent_at', 'authorized_at', 'deposited_at', 'reversed_at', 'refunded_at',
            'last_checked_at', 'public_checked_at', 'callback_checked_at', 'created_at', 'updated_at'],
            'transforma' => [
                'bt_order_id' => ['ref'],
                'loy_order_id' => ['ref'],
                'form_url' => ['nul'],
                'approval_code' => ['nul'],
                'refund_reference' => ['nul'],
                'last_error' => ['text'],
                'alerts_json' => ['nul'],
                // Răspunsul complet al băncii: are datele cardului și ale titularului.
                'last_status_json' => ['nul'],
            ]],
        'loyalty_points_transactions' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'user_id', 'order_id', 'admin_id', 'tx_type', 'points_delta',
            'balance_after', 'created_at'],
            'transforma' => [
                'reason' => ['valoare', 'valoare' => 'Ajustare manuală', 'daca_nenul' => 'admin_id'],
                'meta_json' => ['nul'],
            ]],
        'order_promo_items' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'order_id', 'promo_product_id', 'name', 'quantity', 'created_at',
            'given_at'], 'motive' => ['name' => 'numele produsului promoțional dat'],
            'transforma' => [
                'given_by' => ['email'],
            ]],
        // Ce a confirmat clientul pe comandă (Bioscem 5f2e483): textele avertismentului produselor, nu ale clientului.
        'order_product_warnings' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'order_id', 'title', 'body', 'checkbox_label', 'checkbox_ticked',
            'product_ids_json', 'product_names_json', 'confirmed_at'],
            'emailuri_publice' => 'copia textului public al avertismentului, din momentul comenzii'],

        // ── Recenziile ──
        'product_reviews' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'product_id', 'rating', 'is_approved', 'source', 'created_at',
            'is_spam', 'spam_reason'],
            'transforma' => [
                'ip_address' => ['nul'],
                'user_name' => ['nume_client'],
                'user_email' => ['email'],
                // Cele aprobate sunt deja publice pe site și rămân, dar cu adresele de email din text schimbate cu pseudonimul lor
                // (le-a scris clientul; A1 rămâne strictă și pe acest tabel).
                'review_text' => ['text', 'daca' => ['is_approved' => 0]],
            ]],
        'reviews' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'product_id', 'rating', 'is_approved', 'created_at'],
            'transforma' => [
                'user_name' => ['nume_client'],
                // Ca la product_reviews (același text, același rezultat: migrarea recenziilor vechi le potrivește și după text).
                'review_text' => ['text', 'daca' => ['is_approved' => 0]],
            ]],

        // ── Newsletterul ──
        // Coloanele newsletter/0077 (pista E, un site mutat de pe MailPoet): pe site-urile fără MailPoet goale sau cu implicitele lor;
        // dovada consimțământului (IP-urile) și amprentele jetoanelor MailPoet nu ajung pe copie.
        'newsletter_lists' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'description', 'is_default', 'created_at', 'mailpoet_id', 'tip',
            'afisare_gestionare'],
            'motive' => ['name' => 'numele listei'], 'emailuri_publice' => 'descrierile listelor, scrise de magazin'],
        'newsletter_subscribers' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'status', 'created_at', 'updated_at', 'pending_at', 'confirmed_at',
            'fara_urmarire', 'last_subscribed_at', 'source', 'wp_user_id', 'is_woocommerce_user', 'mailpoet_id', 'last_engagement_at',
            'last_sending_at', 'email_count'],
            'motive' => ['email_count' => 'numărul emailurilor trimise abonatului (un număr, nu o adresă)'],
            'transforma' => [
                'email' => ['email'],
                'name' => ['nume_abonat'],
                'first_name' => ['prenume'],
                'last_name' => ['nume_abonat'],
                'subscribed_ip' => ['nul'],
                'confirmed_ip' => ['nul'],
                'mailpoet_token_hash' => ['nul'],
                'mailpoet_token_len' => ['nul'],
                'mailpoet_token6_hash' => ['nul'],
            ]],
        'newsletter_list_subscribers' => ['mod' => 'copiaza', 'pastreaza' => ['list_id', 'subscriber_id', 'created_at', 'status', 'updated_at']],
        'newsletter_templates' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'subject', 'blocks_json', 'html_content', 'is_active',
            'created_at', 'updated_at'], 'motive' => ['name' => 'numele șablonului'],
            'emailuri_publice' => 'șabloanele de newsletter au adresa magazinului'],
        'newsletter_optin_forms' => ['mod' => 'copiaza', 'pastreaza' => ['id', 'name', 'slug', 'list_id', 'button_label', 'success_message',
            'fields_json', 'is_active', 'created_at', 'updated_at'], 'motive' => ['name' => 'numele formularului'],
            'emailuri_publice' => 'textele publice ale formularului de abonare'],
        'newsletter_campaigns' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'name', 'template_type', 'template_ref', 'subscriber_list_id',
            'subscriber_list_ids', 'subject', 'blocks_json', 'html_content', 'status', 'scheduled_at', 'sent_at', 'total_recipients', 'total_sent',
            'total_failed', 'created_at', 'updated_at', 'total_opens', 'total_clicks', 'sursa', 'mailpoet_id', 'mailpoet_hash', 'text_content',
            'mailpoet_partajare'], 'motive' => ['name' => 'numele campaniei'],
            'emailuri_publice' => 'campaniile trimise au adresa magazinului',
            // De ce s-a oprit campania: poate fi răspunsul serverului de email, cu adresa unui abonat (de aceea tabelul e
            // „anonimizeaza” din v11: un tabel „copiaza” nu are transformări; restul coloanelor se păstrează ca înainte).
            'transforma' => ['last_error' => ['text']]],
        'newsletter_campaign_sends' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'campaign_id', 'subscriber_id', 'status', 'sent_at',
            'created_at', 'opened_at', 'open_count', 'clicked_at', 'click_count', 'attempts'],
            'transforma' => [
                'email' => ['email'],
                // Răspunsul serverului de email poate avea adresa abonatului.
                'error_message' => ['text'],
            ]],
        'newsletter_campaign_opens' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'campaign_id', 'send_id', 'opened_at'],
            'transforma' => ['ip' => ['nul']]],
        // url = linkul din campanie (același pentru toți abonații: NewsletterService::handleClickTrack).
        'newsletter_campaign_clicks' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'campaign_id', 'subscriber_id', 'url', 'clicked_at'],
            'transforma' => [
                'email' => ['email'],
                'ip' => ['nul'],
            ]],

        // ── Mesajele și emailurile trimise ──
        'contact_form_messages' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'status', 'created_at'],
            'transforma' => [
                'name' => ['nume_client'],
                'email' => ['email'],
                'phone' => ['telefon'],
                'subject' => ['text'],
                'message' => ['text'],
                'source_url' => ['url_fara_interogare'],
                'ip_address' => ['nul'],
                'user_agent' => ['nul'],
            ]],
        // WP-26 (cereri_oferta/0037): cererile de ofertă, ca mesajele de contact (cine a cerut, ce a scris, nota adminului);
        // produsul cerut (numele și adresa lui din catalog), starea și datele rămân.
        'quote_requests' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'product_id', 'product_name', 'product_slug', 'status',
            'consent_at', 'created_at', 'updated_at', 'deleted_at'],
            'motive' => ['product_name' => 'numele produsului cerut, din catalog (public)'],
            'transforma' => [
                'name' => ['nume_client'],
                'company' => ['firma'],
                'email' => ['email'],
                'phone' => ['telefon'],
                'message' => ['text'],
                'admin_note' => ['text'],
                'source_url' => ['url_fara_interogare'],
            ]],
        'email_logs' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'order_id', 'email_type', 'status', 'sent_at', 'created_at'],
            'motive' => ['email_type' => 'felul emailului (de exemplu new_order), nu o adresă'],
            'transforma' => [
                'recipient' => ['emailuri'],
                'subject' => ['subiect', 'din' => 'email_type'],
                'error_message' => ['nul'],
            ]],
        'email_send_history' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'order_id', 'email_type', 'source', 'status', 'provider', 'sent_at',
            'created_at'], 'motive' => ['email_type' => 'felul emailului (de exemplu new_order), nu o adresă'],
            'transforma' => [
                'recipient' => ['emailuri'],
                'subject' => ['subiect', 'din' => 'email_type'],
                'error_message' => ['nul'],
                'meta_json' => ['nul'],
            ]],

        // ── Adminii: adrese inventate, parole aleatoare; contul proprietarului îl face încărcarea ──
        'admins' => ['mod' => 'anonimizeaza', 'pastreaza' => ['id', 'role', 'roles_json', 'created_at'],
            'transforma' => [
                'email' => ['email_admin'],
                'password_hash' => ['parola'],
            ]],
    ],

    // Neutralizarea setărilor (planul de verificare §3.5.2), în drum (valorile site-ului adevărat nu ajung în baza copiei)
    // și încă o dată după migrări; aserțiunea A6 le verifică pe toate. Cheile lipsă se scriu, ca aplicația să nu cadă pe
    // valorile din cod.
    'setari' => [
        // Golite: cheile, parolele și id-urile conturilor externe; plus orice cheie care se potrivește tiparului.
        // 22: și orice cheie bunny_* (fișierele din cloud) în afara celor de configurare știute: zona, parola ei, regiunea, adresa CDN,
        // dosarul de bază, cheia API și orice cheie bunny_* nouă (port-biovitality.md §11).
        'goale_tipar' => '/(password|secret|api_key|_token$|client_secret)|^bunny_(?!(?:enabled|timeout|upload_target|gallery_folder|lock_expire_hours'
            . '|versions_keep|work_folder|app_download_path)$)/',
        'goale' => ['fan_client_id', 'fan_api_username', 'fan_api_password', 'smtp_host', 'smtp_username', 'smtp_password', 'sendgrid_api_key',
            'stripe_publishable_key', 'stripe_secret_key', 'stripe_webhook_secret', 'euplatesc_merchant_id', 'euplatesc_secret_key', 'erp_url',
            'erp_api_key', 'customer_google_client_id', 'customer_google_client_secret', 'tawk_property_id', 'tawk_api_key', 'google_analytics_id',
            'google_analytics_code', 'google_tag_manager_id', 'google_tag_manager_head_code', 'google_tag_manager_body_code', 'google_ads_conversion_id',
            'google_ads_conversion_label', 'microsoft_clarity_project_id', 'google_site_verification',
            // În plus față de plan (WP-09): adresele IP ale celor care văd site-ul în mentenanță, contul colector al rambursurilor,
            // persoana și telefonul expeditorului FAN (AWB-urile sunt oricum oprite pe copie).
            'maintenance_allowed_ips', 'fan_cod_iban', 'fan_sender_name', 'fan_sender_phone',
            // WP-18: persoana și telefonul operatorului din textul acordului GDPR (pe copie, spații de completat).
            'gdpr_operator_reprezentant', 'gdpr_operator_telefon',
            // WP-R din 30 oct (newsletterul): cheia de semnare a linkurilor din newslettere (secretă, Settings::CHEI_ASCUNSE; golită, Settings::secretGenerat face alta la
            // prima semnare, deci linkurile site-ului adevărat nu merg pe ea), nota limitei globale și ora ultimei rulări a cronului
            // (starea site-ului adevărat).
            'newsletter_cheie_semnare', 'newsletter_limita_globala_atinsa', 'newsletter_cron_ultima_rulare',
            // 22: fișierele din cloud (bunny.net), ca o copie să nu poată deschide spațiul de stocare adevărat.
            'bunny_storage_zone', 'bunny_storage_password', 'bunny_storage_region', 'bunny_cdn_url', 'bunny_base_folder', 'bunny_api_key'],
        'zero' => [
            // 22: integrarea bunny.net oprită pe copie.
            'bunny_enabled',
            // WP-R din 30 oct: pragul cheii vechi de semnare; „0” = niciun link semnat cu cheia veche nu e crezut pe copie (fail-closed).
            'newsletter_cheie_limita',
            'erp_enabled', 'erp_stock_enabled', 'euplatesc_enabled', 'stripe_enabled', 'bt_ipay_enabled', 'fan_awb_auto', 'fan_live_tariff_enabled',
            'customer_google_auth_enabled', 'tawk_enabled', 'microsoft_clarity_enabled', 'google_analytics_enabled', 'google_tag_manager_enabled',
            'google_ads_enabled'],
        // Adresa proprietarului (VERIFICARE_EMAIL).
        'proprietar' => ['contact_form_recipients', 'bt_ipay_notify_emails', 'fan_sender_email', 'gdpr_operator_email'],
        'proprietar_tipar' => '/^email_template_[a-z0-9_]+_admin_recipients$/',
        // Căsuța de trimitere a copiei (VERIFICARE_SMTP_UTILIZATOR), altfel o adresă care nu primește nimic.
        'casuta' => ['order_email_from_address'],
        // „VERIFICARE ” + valoarea de dinainte.
        'prefix' => ['order_email_from_name'],
        // O cheie nouă, a copiei (din sarea încărcării; aceeași la --reia).
        'aleatoare' => ['maintenance_key'],
        // Lista albă: cheile pe care le știe codul (cel comun și cel Bioscem), copiate cum sunt dacă nu sunt mai sus; orice altă
        // cheie a sursei oprește încărcarea (Reguli::scaneazaSetari), cu numele ei. Familiile cu nume făcute din mers, ca tipar.
        'cunoscute' => array_values(array_unique(array_merge($cunoscute['nucleu'], $cunoscute['bioscem']))),
        'cunoscute_tipar' => '/^(?:email_template_[a-z0-9_]+|customer_registration_field_[a-z0-9_]+)$/',
    ],
];
