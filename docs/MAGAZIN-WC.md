# Magazinul unui site WooCommerce mutat pe cadrul capturat

Un site WordPress cu Divi, WooCommerce și MailPoet se mută pe CMS pe drumul capturat ([DEPLOY.md](DEPLOY.md), „Adoptarea unui
site WordPress”): paginile rămân octet cu octet cele de pe WordPress, iar ce depinde de vizitator (coșul, checkout-ul, contul,
calendarul, pagina abonamentului) îl randează codul nostru, în markupul site-ului, prin **regiunile dinamice**. Lucrul e împărțit
pe piste, fiecare cu spațiul ei de nume și migrarea ei; pista A (fundația, mai jos) a scris o singură dată tot ce împart pistele:
înregistrările (rutele, pluginurile, cheile de pe `/`, modulele runtime-ului, schema dialectului), cadrul regiunilor și pachetul
`site-uri/ateliere/`. Toate sunt inerte până la pista lor și pe orice alt site: fără `wp-compat.json` → `magazin_wc` nicio rută,
nicio cheie și nicio sursă CSP nouă nu există, iar fără reguli `regiuni` nicio tăiere nu se schimbă (G-cmp, instantaneele rutelor,
G-capturat, G-wp).

Planul mutării (pistele, datele reale ale site-ului, capturile) stă în afara repo-ului; aici e doar ce e în cod.

## A. Fundația (pista A)

### Pornirea: `wp-compat.json` → `magazin_wc`, `mailpoet`

Două chei noi ale stratului de adrese WordPress ([SEO.md](SEO.md), §1b), `true` sau lipsă: `magazin_wc` (magazinul în forma
WooCommerce: rutele, cheile WooCommerce de pe `/`, sursele Stripe din CSP; `App\Support\MagazinWc\Mod::activ()`) și `mailpoet`
(cheile MailPoet de pe `/`; `WpCompat::mailpoet()`). Pachetul `site-uri/ateliere/` le are pe amândouă.

### Regiunile dinamice

Mecanismul (regulile, tăierea, dovada, randarea, cache-ul, clasele corpului și titlul) e descris în [DEPLOY.md](DEPLOY.md),
„Regiunile dinamice”. Catalogul randatorilor (`App\Support\CadruCapturat\Regiuni::CATALOG`) e lista închisă a id-urilor; fiecare
id are felul cache-ului, modurile, pista și **clasa** randatorului, în spațiul de nume al pistei. O pistă își construiește
randatorul scriind doar clasa (o implementare `CadruCapturat\Randator`, cu un constructor fără argumente) și dovada ei în poarta ei;
catalogul nu se schimbă. Până atunci regiunea e „neconstruită”: un document cu ea nu se poate importa (dovada e NU), deci un site nu
poate ajunge pe server cu o regiune înghețată în starea capturii.

| Id | Cache | Moduri | Pista | Clasa (`App\Support\…`) |
|---|---|---|---|---|
| `wc:adauga_in_cos` | pagina | interior | G (cu data, K) | `MagazinWc\RandareProdus` |
| `wc:jsonld_produs` | pagina | interior | G | `MagazinWc\RandareProdus` |
| `wc:magazin_lista` | pagina | interior | G | `MagazinWc\RandareProdus` |
| `wc:cos_notificari` | sesiune | interior | G | `MagazinWc\RandareCos` |
| `wc:cos_produse`, `wc:cos_totaluri` | sesiune | interior; atribut `class` (modulul primește `et_pb_wc_cart_empty` la coșul gol) | G | `MagazinWc\RandareCos` |
| `wc:cos_gol` | sesiune | interior | G | `MagazinWc\RandareCos` |
| `wc:cont` (tot conținutul paginii contului: finalizarea, comanda primită, plata, contul; „L”) | sesiune | interior | L | `MagazinWc\RandareCont` |
| `wcpc:evenimente` | pagina | atribut `data-events` | K | `DateEvenimente\RandareCalendar` |
| `wcpc:categorii` | pagina | interior | K | `DateEvenimente\RandareCalendar` |
| `mailpoet:pagina` | sesiune | interior | E | `MailPoetCompat\RandarePagina` |
| `articol:titlu`, `articol:meta`, `articol:continut` | pagina | interior | B | `BlogCapturat\RandareArticol` |
| `blog:lista` | pagina | interior | B | `BlogCapturat\RandareLista` |
| `cautare:rezultate` | sesiune | interior | B | `BlogCapturat\RandareCautare` |

O clasă care servește mai multe id-uri sau ambele moduri ale unui id le deosebește prin `ContextRegiune::regiune()`, `mod()` și
`atribut()`. Contractul unui randator (`Randator`): își scapă singur datele (`Regiuni::html`, `Regiuni::attr`, `Regiuni::jsonAttr`;
`Regiuni::jsonAttrWp`, ca `esc_attr( wp_json_encode( … ) )`, fără să codeze din nou o referință deja în text, de pildă `&#038;` din
titlurile trecute prin wptexturize; ieșirea nu mai trece prin jetoane), o regiune care depinde de zi (datele viitoare ale unui eveniment,
pista K) o ia din `ContextRegiune::azi()` (la dovadă, ziua capturii, `index.json` → `facuta`, prin `PlanCapturat::ziCaptura`), un randator `pagina` nu citește sesiunea (`ContextRegiune::sesiune` aruncă, iar `$_SESSION` e
un tablou gol cât randează; o scriere în el = 500; docs/DEPLOY.md, „Cache-ul”), iar `normalizari()` își alege, pentru dovadă,
câmpurile volatile doar din lista închisă `Regiuni::NORMALIZARI` (§13 din specificația markupului): `quantity_uniqid` (id-urile
`quantity_<13 hexa>`), `nonce:<numele câmpului>` (nonce-ul de 10 hexa al unui `<input name="…">` sau al parametrului din adresă, nu
orice hexa), `cheie_cos` (cheile de 32 hexa ale rândurilor coșului în `cart[…]`, `data-cart-item-key`, `remove_item=`,
`undo_item=`, `fcwc-qty-…`), `recaptcha` și `atribuire_comanda` (blocurile care există doar pe live: câmpul reCAPTCHA al logării și
`<wc-order-attribution-inputs>`), `gestionare_mailpoet` (diferența declarată VC-MP-03 a formularului de administrare MailPoet,
`form.mailpoet-manage-subscription`, doar în cele două forme întregi: a lui MailPoet, cu acțiunea `/wp-admin/admin-post.php` și fără
`_ax`, și a noastră, cu adresa de administrare a paginii și câmpul `_ax` de 10 hexa imediat după `token`; acțiunea devine
`{{actiune_gestionare}}`, `_ax` se scoate, iar o formă amestecată, altă acțiune, alt atribut sau alt câmp rămân NU; o alege doar
`mailpoet:pagina`). O normalizare din afara listei e NU la dovadă. Octeții capturați ai regiunii îi dă
`ContextRegiune::capturat()` (la o cerere din `regiuni_capturate`, la dovadă din tăiere): de pildă clasele Divi ale modulelor
coșului, la care randatorul adaugă sau scoate `et_pb_wc_cart_empty`. Un randator care scrie în `<script type="application/ld+json">`
(`wc:jsonld_produs`) își codează datele cu `Regiuni::jsonScript` (`<`, `>`, `&`, ghilimelele ca `\u003C`…); cadrul refuză (500)
o ieșire cu `<` acolo. La dovadă, toate regiunile documentului primesc același context, iar clasele corpului și titlul de la sfârșit
trebuie să fie cele capturate (o regiune care, cu starea capturii, scoate `woocommerce-cart` sau schimbă titlul e NU).
Clasele corpului pe care le poate cere o regiune sunt lista închisă `SchemaDivi4::CLASE_BODY` (`logged-in`,
`woocommerce-account`, `woocommerce-cart`, `woocommerce-checkout`, `woocommerce-order-received`, `woocommerce-order-pay` și cele
ale endpointurilor contului); schimbarea `woocommerce-no-js` → `woocommerce-js` o face un modul al runtime-ului, ca scriptul inline
al WooCommerce, nu o regiune.

Documentele noi ale capturii (coloana `pagini_capturate.tip`, `VARCHAR`, fără DDL): `produs` (o adresă capturată sub
`/product/<slug>/`, `PlanCapturat::RE_PRODUS`, cheia `produs:<sha16>`, regulile cu `"document": "produs:*"`; lista capturii din
inventar le pune singură, cu felul `postare`; categoriile produselor cu produse au felul `arhiva` (documente `arhiva` ale importului),
iar cadrele P și R ale paginii MailPoet tot `postare`: [DEPLOY.md](DEPLOY.md), „Captura”; nu e nevoie de un fel nou) și șabloanele
`sablon_articol`, `sablon_categorie`, `sablon_cautare` (un articol, o categorie și o căutare capturate) și `sablon_comanda` (comanda
primită, `/checkout/order-received/<n>/?key=…`; rezervat, nefolosit: pista L face comanda primită o pagină nouă, „L”), câte unul pe intrarea din
`privat/import-wordpress.json` → `sabloane`, cu cheia `sablon:<fel>`, fără cale (nu se servește la o adresă) și regulile
`sablon:<fel>`. O adresă din `sabloane` lipsă din captură (sau cu alt status decât 200) e NU; o regulă `produs:*` sau
`sablon:<fel>` care nu ajunge la niciun document, când captura are pagini de produs sau șablonul e în `sabloane`, e NU. Locurile
regiunilor: niciuna pe `<html>`, `<head>`, `<body>` (doar jetonul `clase_body` pe `class`-ul lui `<body>`) și niciuna `interior`
într-un element cu text brut sau RCDATA (`script`, `style`, `textarea`, `title`, `noscript`, `iframe`, `xmp`…), în afara lui
`<script type="application/ld+json">`.

### Rutele

Înregistrate o singură dată în `src/Http/rute.php`, toate cu condiția `magazin_wc` (`Router::CONDITII`: o rută condiționată nu se
potrivește deloc fără condiție, deci pe celelalte site-uri cererea merge mai departe exact ca înainte, `/cos` și `/checkout` la
coșul și checkout-ul nucleului, restul la `/{slug*}`), în afara abonării, cu condiția `mailpoet`. Cu condiția, ele stau înaintea
rutelor nucleului cu aceleași adrese. Instantaneele rutelor (`tools/dev/instantanee/`) le arată cu „(doar cu magazin_wc)”, iar
testul B al pluginurilor le cere doar pe un site cu condiția. Până la pista lor, fiecare metodă răspunde 404 (`PistaNeconstruita`):
pe o pagină, 404-ul site-ului (cel capturat, pe cadrul capturat); sub `/api/wc/`, la rambursarea din admin și la abonare JSON-ul
scurt al gărzii, `{"ok":false,…}`, cu `Cache-Control: no-store, private` (pe un site cu `antete_404` = `wordpress`, ca ateliere,
și cu antetele nocache ale WordPress: `no-cache, must-revalidate, max-age=0, no-store, private`).

Proprietarii lor stau în `config/plugins.php` → `rute_conditionate` (`['magazin_wc' => […]]`, pe plugin): o declarație de acolo
contează doar pe un site cu condiția ei (`Plugins::declaratiiPentru`, `conditiiSite()`). Pe celelalte site-uri adresele rutelor
condiționate ajung la pagina generală și rămân ale nucleului, ca înainte: aceleași linkuri în pagini (`filtreazaLinkuri`), aceeași
gardă, aceleași pagini din bază (INERT-1, verificat în G-regiuni pe licențele vertij, grafoanaytis, prezentare și toate).
`verifica-rute.php` cere ca o declarație condiționată să câștige doar pe rute cu aceeași condiție, iar uneltele (instantaneele,
raportul rutelor) întreabă o rută condiționată „pe un site cu condiția ei”.

| Metoda și adresa | Controllerul și metoda | Proprietarul (config/plugins.php) | Pista |
|---|---|---|---|
| `GET /product/{slug}` | `MagazinWcController::produs` | `catalog` | G |
| `POST /product/{slug}` (adăugarea în coș fără JavaScript) | `MagazinWcController::produsAdauga` | `magazin` | G |
| `GET /cos`, `POST /cos` | `MagazinWcController::cos`, `cosTrimis` | `magazin` | G |
| `GET /checkout` | `MagazinWcController::checkout` | `magazin` | L |
| `GET /checkout/order-received/{comanda}` | `MagazinWcController::comandaPrimita` | `magazin` | L |
| `GET /checkout/order-pay/{comanda}` | `MagazinWcController::comandaPlata` | `magazin` | L |
| `GET`, `POST /my-account` și `/my-account/{endpoint*}` | `ContWcController::cont`, `contTrimis` | `conturi_clienti` | L |
| `GET /api/wc/jeton` | `MagazinWcController::jeton` | `magazin` | G |
| `GET /api/wc/cos-plutitor` | `MagazinWcController::cosPlutitor` | `magazin` | G |
| `POST /api/wc/cos/{actiune}` | `MagazinWcController::cosApi` | `magazin` | G |
| `POST /api/wc/checkout` | `MagazinWcController::checkoutApi` | `magazin` | L |
| `POST /api/wc/stripe/{actiune}` (`sesiune`; `verifica-plata` nefolosit: 404) | `MagazinWcController::stripeApi` | `plata_stripe` | H |
| `POST /api/wc/stripe/metode/{actiune*}` (`sterge`, `implicita`, `adauga`, `adauga/confirma`; cardurile salvate nu se folosesc: 404) | `MagazinWcController::stripeMetode` | `plata_stripe` | H |
| `POST /admin/orders/{id}/rambursare-stripe` | `MagazinWcController::rambursareStripe` | `magazin` (comenzile, `/admin/orders/*`) | H |
| `GET /_dev/stripe-js-fals.js` (Stripe.js-ul fals al testelor, `tools/dev/lib/stripe-js-fals.js`; doar cu `APP_ENV=local`, altfel 404; sesiunea îl dă în locul celui adevărat doar cu `CMS_DEV_STRIPE_JS_FALS=1` în plus) | `MagazinWcController::stripeJsFals` | `plata_stripe` | H |
| `GET /blog/page/{n}`, `GET /category/{slug*}/page/{n}` (paginile 2… ale listelor de articole) | `BlogCapturatController::paginaBlog`, `paginaCategorie` | `blog` | B |
| `POST /_andaxi/abonare/{n}` (condiția `mailpoet`: formularele de abonare Divi) | `AbonareCapturataController::trimite` | `newsletter` | E |

Rutele magazinului și ale conturilor CMS-ului au condiția inversă, `fara_magazin_wc` (decizia D5: pe acest fel de site magazinul e
doar la adresele WooCommerce): `/magazin`, `/categorie/…`, `/marca/…`, `/eticheta/…`, `/produs/…` (și recenzia), `GET /cos` și
POST-urile `/cos/…`, `/api/cart/…`, `/api/checkout/…`, `/api/products/…`, `/api/search/products`, `/api/shop/catalog`,
`/api/fan/…`, `GET` și `POST /checkout`, `GET /checkout/succes/…`, `/plata/…`, `/contul-meu` și `/contul-meu/…`, `/login`,
`/register`, `/auth/google…` și `POST /cos/cadou` al cadourilor din coș; de la pista B2, și blogul CMS-ului: `/blog`, `/blog/{slug}`,
`/blog/categorie/…`, `/blog/eticheta/…`, `/api/blog/posts` și `/api/blog/posts/{slug}` (blogul acestui fel de site e cel capturat; 68
de rute; cadoul s-a adăugat la unirea cu codul comun, decembrie 2026). Pe un site `magazin_wc` ele nu se potrivesc: un GET ajunge la pagina generală (404-ul
capturat), un POST la 404-ul routerului, deci niciun al doilea drum de comandă și nicio a doua logare, pe lângă regulile
WooCommerce (data din viitor, validarea câmpurilor checkout-ului, Stripe, apărările formularelor). Pe toate celelalte site-uri
sunt exact ca înainte. Rămân fără condiție adresele mereu deschise (`POST /checkout/succes/…`, `GET /checkout/bt/retur`,
`GET /contul-meu/confirmare/…`, `GET /contul-meu/activare/retur`) și webhook-urile.

După plată, pista H cheamă `App\Support\MagazinWc\DupaPlata::ruleaza($db, $comanda, $sursa)` (locul l-a pus pista A, gol; îl umplu
pistele L și I: emailurile stărilor, permisiunile de descărcare, lista 2 a newsletterului, evenimentul comenzii, stocul). Contractul:
poate fi chemată de mai multe ori pentru aceeași comandă, și în paralel; fiecare efect se întâmplă o singură dată, păzit de propria
lui revendicare. Opțiunile Stripe.js ale checkout-ului (`appearance`, `fonts`) ar sta în pachet, în `stripe-aspect.json` (scheletul l-a
scris pista A; `verifica-pachet.php` îi cere forma); formularul ales la pista H (Stripe Checkout încorporat) își ia aspectul din
contul Stripe, deci fișierul a rămas nefolosit, loc rezervat. Evenimentele Stripe în plus ale magazinului WooCommerce
(`payment_intent.processing`, `charge.refunded`, `charge.refund.updated`, `charge.dispute.created`, `charge.dispute.closed`) stau în
`config/plugins.php` → `magazin` → `stripe_evenimente_conditionate`, deci doar pe un site `magazin_wc` le cer Setări plăți și
verificarea webhook-ului; pe celelalte site-uri lista e cea de dinainte.

### Cheile WordPress din adresă: pe `/` și `?add-to-cart=` (`App\Support\CompatWp\Interogari`)

Un singur dispecer, chemat o dată din `public/index.php`, după mentenanță și politica CSP, înaintea formularelor capturate și a
cache-ului de pagini. Doar pe calea `/` (`add-to-cart`: pe orice cale, ca WooCommerce, doar cu un id numeric), doar cu grupul cheii
pornit în `wp-compat.json`; o cheie care nu e în listă trece mai departe neatinsă, iar mai multe chei în aceeași cerere: câștigă prima
din ordinea de mai jos. O adresă din care parse_url nu scoate o cale (N6, [SECURITATE.md](SECURITATE.md)) nu are nicio cheie. Cu
pluginul proprietar oprit, 404-ul site-ului, în afara cheilor mereu deschise, care ajung la proprietar în orice stare (notificarea
Stripe veche, adresele MailPoet din emailurile trimise: dezabonarea e mereu posibilă, RFC 8058). Până la pista lor, proprietarii
răspund 404 (`add-to-cart`: pagina cerută, fără nimic adăugat).

`add-to-cart` ca pe live (WooCommerce citește `?add-to-cart=<id>` pe orice pagină): proprietarul primește calea cererii
(`adaugaDinAdresa(string $cale): bool`) și trimite antetele nocache ale WooCommerce; după o adăugare reușită răspunde el, 302 la
`/cos/` (true); refuzată (stoc, dată, variantă), pune notificarea în coadă și întoarce false, iar cererea merge mai departe: pagina
adresei cerute, 200; notificarea o arată prima pagină cu notificările coșului (regiunea `wc:cos_notificari`, `sesiune`). Un id care nu e numeric nu e o cheie: WooCommerce nu
adaugă nimic, deci nici dispecerul nu se amestecă.

| Cheia | Grupul | Pluginul | Mereu deschisă | Proprietarul | Pista |
|---|---|---|---|---|---|
| `wc-api` (`/?wc-api=wc_stripe`, adresa webhook-ului Stripe a site-ului WooCommerce; doar POST, alt `wc-api`: 404) | `magazin_wc` | `plata_stripe` | da | `MagazinWcController::wcApi` → `SiteController::stripeWebhook` | H |
| `wc-ajax` | `magazin_wc` | — | — | 404 în JSON (endpointurile AJAX ale WooCommerce nu se portează; scripturile noastre au `/api/wc/*`) | — |
| `download_file` | `magazin_wc` | `descarcari` | da (clienții au plătit fișierele) | `DescarcariController::descarca` | I |
| `mailpoet_router`, `mailpoet_page` | `mailpoet` | `newsletter` | da | `MailPoetCompat\Router::raspunde($cheie)` (statică) | E |
| `add-to-cart` (pe orice cale, cu un id numeric) | `magazin_wc` | `magazin` | nu | `MagazinWcController::adaugaDinAdresa($cale)`: 302 la `/cos/` după o adăugare reușită, altfel pagina cerută | G |

### CSP pe rută

`App\Support\CspSite` are o extensie închisă pe rută (`EXTENSII`, `RUTE_EXTINSE`), doar pe un site `magazin_wc` și doar pe
`/checkout/…` (calea comparată cu litere mici; acolo stă formularul încorporat al plății), cu sursele din pagina CSP a Stripe pentru
Stripe.js și Checkout: `script-src` `https://js.stripe.com`, `https://*.js.stripe.com` și `https://checkout.stripe.com`; `frame-src`
aceleași, plus `https://hooks.stripe.com` (3-D Secure) și Link (`https://link.com`, `https://*.link.com`); `connect-src`
`https://api.stripe.com`, `https://merchant-ui-api.stripe.com`, `https://checkout.stripe.com` și Link; `img-src` `https://*.stripe.com`
și `https://*.link.com`; `form-action` `https://checkout.stripe.com` (plata fără JavaScript: formularul de rezervă primește un 303 spre
pagina Stripe, pe care `form-action 'self'` l-ar opri în Chrome și Safari). Gazdele cu `*` doar aici, în constanta din cod (`tema.json` și trackerele nu pot lărgi `script-src`). Paginile
metodelor de plată din cont n-o mai au (pista H: fără carduri salvate, paginile lor sunt 404). Restul politicii e același; pe orice altă cale și pe orice alt site politica e cea de până acum, octet cu octet (G-regiuni, G-capturat).

### Modulele runtime-ului: seturile

Manifestul `public/assets/compat/divi4/v1/sloturi.json` are `seturi`, grupuri de module adăugate la sfârșitul slotului `final`
(înaintea scriptului unui plugin) doar pe site-urile a căror temă le cere (`tema.json` → `runtime_seturi`, [PACHETE.md](PACHETE.md));
fără cheie, paginile, P1 și amprentele rămân aceleași. Un modul al unei piste neconstruite e un loc rezervat care nu face nimic
(`wc/v1/cos-plutitor.js` și `wc/v1/cos.js` le-a scris pista G); pista lui îl scrie, iar contractul lui e cel al runtime-ului ([DEPLOY.md](DEPLOY.md), „Runtime-ul compat”): nu face nimic când DOM-ul lui
lipsește, fără excepții, fără scripturi inline.

| Setul | Modulele | Pista |
|---|---|---|
| `comportament` | `comun/v1/comutatoare.js`, `divi4/v1/salvattore.js`, `divi4/v1/video-fundal.js`, `divi4/v1/audio.js`, `divi4/v1/abonare.js` | C |
| `magazin_wc` | `wc/v1/cos-plutitor.js`, `wc/v1/cos.js`, `wc/v1/checkout.js`, `wc/v1/selectie.js`, `wc/v1/cont.js`, `wc/v1/stripe-oc.js` (singurul care încarcă Stripe.js, doar pe rutele cu extensia CSP) | G, L, H |
| `calendar` | `wcpc/v1/calendar.js` | K |

### Schema dialectului

`HtmlCapturat\SchemaDivi4` primește configurația inline a calendarului (`var wcpcCalendarConfig = {…}`, în `CONFIG`: dialectul o mută
în `ax-date`, de unde o citește `wcpc/v1/calendar.js`; pista K), atributele `data-*` ale markupului WooCommerce și Divi pe care le poartă
documentele magazinului
(`data-events` JSON; `data-columns`, `data-priority`, `data-product_id`, `data-product_sku`, `data-quantity`, `data-placeholder`
scalare), atributele regiunilor (`REGIUNI_ATRIBUTE`: `data-events`, `class`), forma jetonului unei regiuni (`RE_JETON_REGIUNE`) și
clasele corpului (`CLASE_BODY`). Runda 1 de reparații (SPEC-A-03) adaugă, adunate cu `Divi4::transforma` și politica `import` de
pe toate documentele capturii reale (doar numele, unealta în afara repo-ului): `data-checkout-session` și `data-parsley-names`
(JSON); `data-cart-item-key`, `data-coupon`, `data-input-classes`, `data-label`, `data-installed`, `data-order_button_text`,
`data-payment-method-type`, `data-count`, `data-automation-id`, `data-value`, `data-parsley-errors-container`, `data-toggle`,
`data-shortcode_index`, `data-mdb-original-title` (text fără `<`, ca `data-title`), `data-mdb-tooltip-init`,
`data-mdb-tooltip-initialized`, `data-start`, `data-end` (scalare). `HtmlCapturat::TAGURI_HTML` primește singurul element
personalizat al formularelor WooCommerce, `<wc-order-attribution-inputs>` (gol; fără scriptul atribuirii comenzii, care nu se
portează, e inert). După ele, pe documentele capturii reale (cu scripturile necunoscute scoase), politica nu mai refuză coșul,
checkout-ul, contul sau paginile simple; rămân doar documentele care nu sunt pagini (foile XSL ale sitemap-urilor, oEmbed) și
iframe-urile din afara listei albe (pista C). Doar lărgesc politica pentru documentele care au aceste atribute; niciun document
de azi nu se schimbă.

### Pluginurile noi și migrările rezervate

Două pluginuri noi în catalog, fără rute, meniu sau cronuri până la pista lor ([PLUGINURI.md](PLUGINURI.md)): `descarcari` (cere
`magazin`; construit de pista I) și `date_evenimente` (cere `catalog`; construit de pista K, „K. Datele evenimentelor”), cu tabelele migrărilor lor. Al treilea plugin rezervat aici, `automatizari` (cere
`newsletter`, migrarea 0078), a fost construit între timp ca pluginul general al automatizărilor newsletterului (26 noiembrie 2026,
pe toate site-urile; [PLUGINURI.md](PLUGINURI.md), „Automatizări newsletter”): pista J își pune declanșatorii WooCommerce în el. Tabelele noi ale
pluginurilor existente sunt și ele în catalog (`order_item_meta`, `order_notes` la `magazin`; `metode_plata_salvate`,
`parole_setare` la `conturi_clienti`; `newsletter_mailpoet_cozi`, `newsletter_mailpoet_linkuri`, `buget_trimitere`,
`newsletter_dezabonari`, `newsletter_mailpoet_nepotriviri` la `newsletter`). Numerele migrărilor sunt fixate de acum, ca pistele să nu se ciocnească:

| Nr | Migrarea | Pista |
|---|---|---|
| 0072 | `nucleu/0072_regiuni_capturate` (făcută: tabelul `regiuni_capturate`, [MIGRARI.md](MIGRARI.md)) | A |
| 0073 | `catalog/0073_produse_wc` (făcută, „D. Datele magazinului”) | D |
| 0074 | `magazin/0074_comenzi_wc` (făcută) | D |
| 0075 | `descarcari/0075_descarcari` (făcută: schema și datele importate; descărcarea însăși e a pistei I) | D (schema), I |
| 0090 | `descarcari/0090_descarcari_magazin` (pista I: limita și expirarea pe produs, fișierele private; primul număr liber după 0089) | I |
| 0076 | `conturi_clienti/0076_conturi_wp` (făcută) | D |
| 0077 | `newsletter/0077_mailpoet` | E |
| 0078 | `automatizari/0078_automatizari` (făcută: pluginul general al automatizărilor, 26 nov 2026) | J (declanșatorii) |
| 0079 | `date_evenimente/0079_date_produse` (făcută: tabelul `produse_date`, „K. Datele evenimentelor”) | K |
| 0080 | `cupoane/0080_cupoane_wc` (făcută) | D |
| 0081 | nefolosit: pista H n-a avut nevoie de un tabel (sesiunea, PaymentIntent-ul și rambursarea stau în coloanele `orders` existente); numărul nu se refolosește | H |
| 0091 | `automatizari/0091_automatizari_mailpoet` (pista J: id-urile MailPoet ale automatizărilor, pașilor, emailurilor și rulărilor importate, hash-ul și randarea MailPoet a emailurilor, trimiterea fiecărei cozi vechi; primul număr liber după 0090) | J |

### Ce dă pista E celorlalte piste (newsletter-ul MailPoet)

Totul în [PLUGINURI.md](PLUGINURI.md), „Newsletter” → „Pe un site mutat de pe MailPoet”. Pe scurt, ce cheamă alte piste, fără să
schimbe codul pistei E:

| Pentru | Ce | Unde |
|---|---|---|
| D, L (conturile) | un cont nou → lista utilizatorilor WordPress | `MailPoetCompat\Sincronizare::contCreat($db, $contId, $email, $prenume, $nume, $ip)` |
| D, I, L (comenzile) | fiecare comandă cu adresa de facturare (și a unui client cu cont) → clientul WooCommerce, lista clienților, prenumele și numele din facturare | `Sincronizare::comanda($db, $email, $prenume, $nume, $contId)` |
| L (checkout) | bifa `mailpoet_woocommerce_checkout_optin` (eticheta, listele și `activ` în setarea `mailpoet_optin_checkout`; cu `activ` oprit, checkout-ul n-o arată și nicio valoare trimisă nu abonează), la plasarea comenzii, în locul lui `comanda()` (o cheamă ea) | `Sincronizare::optinCheckout($db, $email, $prenume, $nume, $bifata, $ip, $setari, $contId)` |
| J (automatizările), oricine trimite | ritmul trimiterilor (limita de trimitere importată din MailPoet; `RitmTrimitere`, numită `BugetTrimitere` pe pista E până la unirea cu codul comun, unde `BugetTrimitere` e bugetul unei treceri a cronului) | `RitmTrimitere::ia($db)` înaintea unui email care poate aștepta, `consuma($db)` după unul care nu |
| J | momentul „abonare confirmată” (o listă nouă a unui abonat activ) | punctul `abonare.confirmata` din `config/hooks.php` (`NewsletterService::abonareConfirmata`) |
| J | cozile și linkurile emailurilor automatizărilor (adresele vechi merg) | `newsletter_mailpoet_cozi` (`tip` = `automatizare`; `email_automatizare_id` și `trimitere_automatizare_id` le scrie J, „J. Automatizările”), `newsletter_mailpoet_linkuri` |
| C (antetul, subsolul) | formularele de abonare Divi | `divi4/v1/abonare.js` + `AbonareCapturata` ([DEPLOY.md](DEPLOY.md), „Formularele de abonare”) |

### Licența de dezvoltare și pachetul

`config/plugins.php` → `licente_dev` → `ateliere`: `catalog`, `magazin`, `plata_stripe`, `cupoane`, `conturi_clienti`, `blog`,
`newsletter`, `statistici`, `descarcari`, `automatizari`, `date_evenimente` (fără `livrare_fan`: livrarea e zero, fiecare produs e
un serviciu; `migrare_wordpress` se adaugă doar pe durata mutării). `tools/dev/php.sh tools/dev/licenta.php ateliere`.

Pachetul `site-uri/ateliere/` (numele e neutru): `tema/tema.json` (cadrul capturat, `divi4@1`, seturile `comportament`,
`magazin_wc`, `calendar`), `wp-compat.json` (ca la `pensiune`, plus `magazin_wc` și `mailpoet`), `import-wordpress.json` (drumul
capturat cu dialectul `divi4` și regulile `regiuni` cu selectori neutri: clasele modulelor Divi și WooCommerce, doar pe adresele
WooCommerce ale coșului, checkout-ului și contului, pe paginile de produs, pe documentele-șablon și pe cadrul R al paginilor
MailPoet: `head > title` → jetonul titlului, `h1.entry-title` și `div.entry-content` → `mailpoet:pagina` 0 și 1), `seo.json`, `ce-se-schimba.md`
și `README.md`. Tot ce ține de site (regulile pe paginile al căror nume e al site-ului, adresele șabloanelor, scripturile scoase,
trackerele) stă în `privat/` (git-ignorat), al cărui exemplu, cu valori inventate, îl descrie README-ul pachetului.

### Poarta

**G-regiuni** (`tools/dev/test-regiuni.php`, în `tools/dev/porti.sh`; [DEZVOLTARE.md](DEZVOLTARE.md)): pe o captură inventată și
randatori de probă (`tools/dev/lib/regiuni-proba.php`, încărcați doar de unelte: `tools/dev/lib/router-regiuni.php`), gramatica
regulilor, tăierea, dovada pe octeți, randarea pe un server cu `magazin_wc` și pe unul fără, cache-ul, CSP-ul, rutele și cheile
noi, înregistrările de mai sus.

**Porțile pistei** (`tools/dev/porti.sh --wp=MAGAZIN-WC-A`: G-rute G-regiuni G-capturat G-compat G-wp G-html5 G-html-capturat
G-deploy-wp G-plug G-cmp G-smoke G-seo G-php) și ce cer ca să ruleze (IG-06):

- G-rute: verificarea 11b cere lista neagră a pachetului `ateliere` (lista canonică a site-ului, din afara repo-ului, cu rândul
  `# site: ateliere`, dată prin `CMS_DEV_LISTA_NEAGRA`; la fel lista pachetului `pensiune`); fără ea pică, cum trebuie.
- G-smoke și G-php: testul de fum rulează `test-securitate.php`, care pornește MySQL 8 pentru a doua jumătate a verificării
  limitelor; într-un mediu în care MySQL 8 nu are voie să pornească, cu `CMS_DEV_DOAR_MARIADB=1` verificarea e doar pe MariaDB
  (rândul ei o spune).
  `test-admin-faza-d.php` (tot din testul de fum) cere arborele codului Bioscem scos de `compara-cu-baza.sh`, deci G-cmp înaintea
  lui (ordinea din `porti.sh`); G-cmp cere valorile private ale înghețării Bioscem (`tools/inghetare/genereaza-setari.php
  --site=bioscem`, în `site-uri/bioscem/privat/`).
- G-plug (și testele pluginurilor din G-php) citesc comenzile demo ale bazei de dezvoltare (`cms_dev`): după o rulare întreruptă
  (un test de fum oprit la jumătate poate lăsa baza fără comenzi), baza se face din nou cu `tools/dev/instaleaza.sh` înaintea
  porților; altfel pică „API-urile catalogului” (lista celor mai vândute e goală) și „se oprește” (comanda existentă nu se găsește),
  fără nicio legătură cu codul.
- Testul de fum al pachetului însuși (`SITE_DATE_DOSAR=site-uri/ateliere tools/dev/smoke.sh --pachet=ateliere --fara-capturi`) nu e
  o poartă: e scris pentru un pachet cu magazinul CMS-ului, deci pe ateliere are 32 de eșecuri așteptate (106 trecute la runda 1 de
  reparații), toate din deciziile de mai sus:
  - rutele magazinului și ale conturilor CMS-ului închise cu `magazin_wc` (D5, 404): categoria, marca, cele patru produse (și
    datele structurate ale produsului, adresa lui cu „/” final, produsele din sitemap), căutarea, `POST /cos/adauga/{id}` (de
    două ori), `GET /cos`, `/api/cart/summary`, `GET` și `POST /checkout` (deci nici comanda din bază, nici emailul ei),
    `GET /login`, `GET /register`, `POST /login`, antetul gărzii pe `POST /produs/{slug}/review` (ruta nu mai există);
  - stratul de adrese WordPress (`slash_final`): `/magazin`, `/blog`, un articol și o pagină legală răspund 301 spre adresa cu „/”;
  - cadrul capturat fără documente capturate (baza demo, nu un import): `/contact` și adresa veche din datele demo răspund 404-ul;
  - `GET /contul-meu` cu un client: pagina demo cu secțiunea contului trimite la `/login` (302), care e închisă.
  Fără `magazin_wc` (orice alt pachet) testul de fum e cel de dinainte.

### Cum aterizează o pistă

1. Scrie clasele din spațiul ei de nume: randatorii numiți în catalog, metodele controllerelor de mai sus (în locul răspunsului
   404), proprietarul cheilor ei, modulele ei din seturi (fișierele există deja).
2. Adaugă dovada fiecărui randator în poarta ei, pe stări inventate, și o rulează pe capturile reale în afara repo-ului.
3. Nu schimbă înregistrările de mai sus; dacă îi lipsește ceva (o rută, un atribut, o clasă a corpului), o cere în fundație.
4. Fișierele generate (`database/migrari/asteptat.json`, `migrari.lock`, `ultima.php`, `tools/dev/instantanee/*`) le reface
   integratorul după fiecare îmbinare, cu generatoarele lor.

## B. Blogul (pista B)

Proprietarul a ales (6 decembrie 2026): blogul rămâne viu, cu aspectul de azi (articolele se editează și se scriu în panou, paginile
arată ca pe WordPress), fluxul RSS se păstrează din articole, iar căutarea găsește pagini, articole și produse. Pista e făcută pe
bucăți: B1 (importul articolelor și paginile lor, mai jos), B2 (listele: `/blog/` și paginile lui, categoriile), B3 (RSS), B4
(căutarea), B5 (articolele noi, scrise în panou, prin documentul-șablon al unui articol; slug-urile schimbate).

**B1. Importul articolelor și paginile lor.** Pe drumul capturat, importul WordPress ia articolele publicate (fără articolul de exemplu
al WordPress; ciornele, cele private, cele programate și cele cu parolă nu, n-au pagină capturată: o informație cu numărul lor; unul
cu parolă primește 410) în blogul CMS-ului:

| Din WordPress | În CMS | Cum |
|---|---|---|
| articolul publicat | `blog_posts` (după `wp_post_id`: un reimport nu dublează nimic) | titlul (decodat), slug-ul, rezumatul, data publicării (ora site-ului), publicat, poza principală (`/wp-content/uploads/…`), categoria principală (prima, fără „Uncategorized” lângă altele), minutele de citit; conținutul e interiorul regiunii `articol:continut` din pagina lui capturată (HTML-ul arătat de WordPress) |
| categoriile, etichetele | `blog_categories`, `blog_tags`, `blog_post_categories`, `blog_post_tags` | după slug (un nume deja al altui slug primește slug-ul în paranteză) |
| SEO-ul (AIOSEO) | `seo_pages` (`blog_post`) | ca la pagini: valorile exacte, canonicalul adresa absolută a articolului |
| pagina capturată a articolului | documentul `articol:<id WordPress>` (`pagini_capturate`, tip `articol`) | tăiat ca o pagină, cu head-ul pe jetoanele SEO (cât valorile AIOSEO se potrivesc) și regiunile regulilor `articol:*` |

Regulile `articol:*` (în pachet: clasele neutre ale șablonului Divi al articolelor): `articol:imagine` (poza principală,
`div.et_pb_title_featured_container`), `articol:titlu` (`h1.entry-title`), `articol:continut` (`div.et_pb_post_content`); fără regula
conținutului, un articol e NU (n-ar putea fi editat). Un articol n-are bucata conținutului a paginilor (conținutul lui e regiunea;
unul făcut cu constructorul Divi are `.et-l--post` chiar în ea). Randatorul (`BlogCapturat\RandareArticol`, cache `pagina`) ia din
articolul din panou titlul (cel capturat cât titlul din panou are aceeași formă simplă, `Articole::formaSimpla`, deci regulile rare ale
wptexturize nu pot strica o pagină importată; unul schimbat, ca `get_the_title`, `Articole::titlu`), conținutul (întocmai) și poza
(cea capturată cât e aceeași sau o variantă de mărime a ei, `-<L>x<Î>`, altfel poza nouă, fără mărimile WordPress); `articol:meta`
dă octeții capturați. Pe drumul necapturat, articolele rămân NU (`--fara-articole` sau `articole.spre`). NU-uri în plan: o adresă a
unui articol care e a unei rute a CMS-ului (de pildă permalinkurile sub `/blog/`, ruta blogului CMS-ului) sau și a unei pagini
importate, un titlu, slug sau o adresă a pozei mai lungi de 255 de caractere, o categorie sau etichetă prea lungă; la scriere, un
slug deja al unui articol care nu vine din același articol WordPress (scris în panou), înainte de orice scriere. Adresele cu un
slug vechi al articolului (`_wp_old_slug`) primesc 301 spre el.

Pagina articolului se servește la adresa lui WordPress (`/<slug>/`, documentul după cale), doar cu blogul pe site și cât articolul
e publicat (publicat, nu în coș, cu data trecută; altfel 404, ca WordPress), cu SEO-ul lui din panou (`CadruCapturat::seoArticol`);
un articol doar pentru membri, ca pe blogul CMS-ului (nota membrilor, 403, pentru cine nu e membru activ; pentru cine e, pagina fără
cache). O salvare în panou golește cache-ul de pagini (orice POST reușit din admin). Reimportul nu scrie peste munca oamenilor: un
articol editat după import (și categoriile sau etichetele lui, în amprentă), un SEO editat, un articol mutat în coș sau șters
definitiv e un conflict (`Amprente`, felurile `articol` și `seo_articol`), refuzat fără `--suprascrie`. Un articol importat înainte
care nu mai e publicat în WordPress (gunoi, ciornă, șters) e scos din publicare la reimport, cât n-a fost editat în panou.
Articolele noi și slug-urile schimbate în panou: B5, mai jos.

**B2. Listele: blogul, paginile lui, categoriile.** Listele de articole se randează din blogul din panou, în markup-ul modulului de
blog Divi (grila), octet cu octet ca WordPress: pagina blogului (pagina capturată, de pildă `/blog/`), paginile ei următoare
(`/blog/page/<n>/`) și arhivele categoriilor (`/category/<slug>/`, cu paginile lor). Regulile din pachet (clase neutre ale temei):
`blog:lista` pe interiorul containerului grilei (`div.et_pb_blog_grid > div.et_pb_ajax_pagination_container`) al paginii blogului și
al arhivelor categoriilor (documentul `categorie:*`, nou în gramatica regulilor: toate arhivele capturate de sub `/category/`), și
`blog:categorii` pe locul legăturilor categoriilor (`div#post-categories`). O regulă pe calea unei liste se aplică și paginilor ei
următoare capturate (`<cale>page/<n>/`).

| Ce | Cum |
|---|---|
| articolele paginii | publicate, nu în coș, cu data trecută, cele mai noi întâi (`published_at`, apoi id-ul); pe pagină câte spune setarea `blog_capturat` → `pe_pagina`; ale categoriei: cele legate de ea (`blog_post_categories`). Un articol doar pentru membri apare cât pluginul membri e pe site, cu rezumatul scris de mână (niciodată unul din textul lui: lista e aceeași pentru toți, deci stă în cache) |
| un articol | `<article id="post-<id WordPress>">` cu clasele lui (`et_pb_blog_item_<m>_<i>`, `has-post-thumbnail`, `category-<slug>` și `tag-<slug>` după nume, ca WordPress), poza de 400×250 (fișierul `-400x250` de lângă original, al unei poze mari din numele fără `-scaled`; fără el, originalul), prima cu `fetchpriority="high"`, celelalte cu `loading="lazy"` doar dacă lista capturată le avea așa (lista din conținutul unei pagini), titlul (cel din pagina capturată a articolului cât e același, `Liste::titlu`), „de <autor> \| <dată>” (data „M j, Y” cu lunile scurte românești), rezumatul: cel scris de mână sau `truncate_post` al temei pe conținut, de `rezumat` caractere |
| paginarea | „« Intrări Mai Vechi” (`<bază>page/<n+1>/?et_blog`) și „Următoarele Intrări »” (`<bază>?et_blog` de pe pagina 2), în locurile lor goale când nu sunt |
| o listă goală | mesajul temei („Niciun Rezultat”), ca în căutarea capturată fără rezultate |
| legăturile categoriilor | `<a href="/category/<slug>/">Nume</a>` lipite, după nume, fără „Uncategorized”, din categoriile active; pe WordPress le scria un script al temei din `/wp-json/`, care nu mai există (scriptul se aruncă la import, cu restul scripturilor) |

**Paginile următoare** (`BlogCapturatController`, rutele `/blog/page/{n}` și `/category/{slug*}/page/{n}`, condiția `magazin_wc`): la
import, cea mai mică pagină următoare capturată a unei liste (de pildă `/blog/page/2/`) devine documentul tuturor paginilor ei de la 2
încolo (`lista:<sha16(bază)>`, fără cale), cu numărul paginii pe jetonul nou `{{ax:pagina}}` în locurile puse de WordPress și AIOSEO
(titlul „Page n”, clasele `paged-n` ale corpului, adresele `/page/n` din JSON-LD, „Pagină n”): o pagină necapturată (a 4-a) are
același cap ca pagina 2, cu numărul ei. Celelalte pagini capturate ale listei trebuie să fie același document la numărul lor, în afara
listei (altfel NU), și nu se mai scriu; o legătură spre pagina următoare în afara listei (`rel="next"`) e NU. O listă fără pagină
următoare capturată (o categorie) își servește paginile următoare din documentul primei pagini (lista e a paginii cerute, capul e al
primei pagini). Ca WordPress: `page/1/` → 301 la listă, o adresă fără „/” final → 301 cu „/”, o pagină peste ultima → 404; o listă
care nu mai există (pagina blogului nepublicată sau doar pentru membri, categoria ștearsă sau oprită în panou) sau blogul oprit → 404,
și pentru prima pagină a arhivei unei categorii. Paginile următoare ale blogului au capul și conținutul paginii 2 capturate: o
schimbare a textului sau a SEO-ului paginii „Blog” în panou se vede doar pe prima pagină (lista e vie pe toate). Doar `/blog/` și
categoriile au rutele paginilor următoare: o listă (`blog:lista`) la altă adresă, sau paginile următoare ale ei, sunt NU; la fel
listele când blogul nu se importă (`--fara-articole`). La dovada importului, lista se face doar din articolele venite din WordPress
(unul scris între timp în panou nu e în lista capturată); o altă schimbare din panou care atinge o listă capturată (autorul redenumit,
o categorie oprită) face dovada să spună NU, ca orice editare a omului. Regula șablonului căutării e `cautare:rezultate` (pista B4).

**Setările listelor** (`settings` → `blog_capturat`, JSON, `BlogCapturat\Liste`) le scrie importul, deduse din listele capturate
(`Plan::planificaListe`): câte articole are o pagină (o listă cu legătura „Intrări Mai Vechi” are exact atâtea; liste cu numere
diferite = NU; fără ea, cel puțin câte are, implicit 10, ca modulul Divi) și lungimea rezumatului din text (lungimile care refac toate
rezumatele capturate ale articolelor fără rezumat scris de mână: 270, implicitul modulului, dacă e printre ele, altfel cea mai mică
rotundă, altfel cea mai mică; niciuna = NU). Autorii articolelor intră în `blog_authors` (după slug, cu numele afișat din WordPress;
unul existent rămâne cum e) și pe fiecare articol (`author_id`, în amprentă). Arhivele autorilor (`/author/<slug>/`, pe care captura
nu le are) primesc 301 spre lista blogului (redirecționările importului). Pe un site `magazin_wc`, rutele blogului CMS-ului nu există
(condiția `fara_magazin_wc`, mai sus): `/blog/` e pagina capturată a blogului. Legăturile categoriilor duc la arhiva capturată a
fiecăreia (a unei subcategorii: `/category/<părinte>/<copil>/`); un articol scris în panou intră în liste (și în flux, în căutare)
doar cu șablonul articolelor (B5: altfel n-ar avea pagină), cu un id după cele importate.
Jetonul `{{ax:pagina}}` se pune doar în head și în clasele corpului, doar în tiparele „Page n”, „Pagina/Pagină n”, `paged-n` și
`/page/n` urmat de „/”, „\/”, „#” sau ghilimele; un `rel="prev"` în head e NU, numărul rămas în titlu o atenționare.

**B3. Fluxul RSS.** `/feed/` (și `/feed/rss2/`; `/feed` → 301) se face din articolele din panou (`BlogCapturat\Flux`, înaintea
răspunsurilor înghețate, în `public/index.php`), în forma fluxului WordPress capturat: capul canalului și finalul (cu adresa site-ului
nou în locul celei vechi), separatorul articolelor, legăturile cu `utm_*` dacă le avea (MonsterInsights) și paragraful de după
rezumat și conținut (AIOSEO, „The post … first appeared on …”), cu legătura articolului și a site-ului ca locuri; antetele capturate
(tipul, `x-robots-tag`). Un articol: titlul (al listelor), legătura, `<comments>` și `wfw:commentRss` ca WordPress, autorul, data în
GMT (din ora site-ului), categoriile și etichetele după nume, `guid` `/?p=<id>`, rezumatul (cel scris de mână, altfel primele 55 de
cuvinte ale textului cu „ [&#8230;]”, ca `wp_trim_excerpt`) și conținutul (cu adresele proprii din nou absolute). Câte articole
(`pe_flux`): cât are fluxul capturat când blogul are mai multe, altfel cel puțin 10. Articolele doar pentru membri nu intră (fluxul
e public, cu tot textul). `guid` păstrează adresa site-ului capturat (cititoarele recunosc articolele după el; un articol scris în
panou are id-ul după cele importate, `blog_capturat` → `id_baza`); `lastBuildDate` e cea mai nouă modificare a articolelor din flux.
Titlurile au entitățile ca `ent2ncr` (numerice; una necunoscută scapă „&”), iar textele, fără caracterele interzise în XML; adresele
proprii se fac absolute doar în taguri (atributele cu o adresă, `srcset`, `url(…)` din `style`), niciodată în text. Forma (setarea
`blog_flux`) o scrie importul doar după două dovezi: la plan (`Plan::planificaFlux`, din articolele planului) și la scriere, după
documente (`Flux::dovada`, din ce s-a scris în bază, cu data capturată): fluxul refăcut e octet cu octet cel capturat, altfel NU și
nimic scris; atunci fluxul înghețat nu se mai scrie. Fără flux capturat sau fără blog importat, setarea se șterge (`/feed/` rămâne cel
înghețat, dacă e). Răspunsul: fără sesiune și fără cookie, doar tipul XML și `x-robots-tag` capturate. Fluxul comentariilor capturat (`/comments/feed/`, gol) rămâne înghețat; fluxurile unui
articol, ale unei categorii sau ale unui autor nu sunt în captură (404).

**B4. Căutarea.** Cu șablonul căutării capturat (regula privată `sabloane.cautare`: adresa unei căutări **cu rezultate**, de pildă
`/?s=<un cuvânt din articole>`; documentul `sablon:cautare`, tip `sablon_cautare`; regula `cautare:rezultate` pe interiorul grilei
modulului, `div.et_pb_ajax_pagination_container`, și jetonul `clase_body`, în pachet), `/?s=<termeni>` și `/page/<n>/?s=<termeni>`
primesc pagina de rezultate a temei (`CautareCapturata` → `BlogCapturat\Cautare`, `RandareCautare`), în locul listei de pagini din
documentul 404 (pasul 9b, [DEPLOY.md](DEPLOY.md), „Căutarea”, care rămâne fără șablon):

| Ce | Cum |
|---|---|
| capul | cel capturat, cu termenul cererii pe jetonul nou `{{ax:cautare}}` doar în valori: textul din `<title>`, valorile șirurilor din JSON-LD (nu cheile) și valorile atributelor `content` și `title` ale lui `<link>`/`<meta>`; forma de adresă (`{{ax:cautare.url}}`, `urlencode`) doar după `/search/`, `?s=`, `&s=`, în `href`, `content` și JSON-LD; ca cuvânt întreg (un termen care e și numele unui atribut, ca `media`, nu se pune în locul lui). Un `rel="prev"`/`rel="next"` în head e NU (alege o căutare cu o singură pagină de rezultate); termenul rămas în corp în afara regiunilor, o atenționare |
| clasele corpului | ca `body_class()`: `search-results`, fără rezultate `search-no-results` pe locul lui; de la pagina 2, `paged` după el și `paged-<n> search-paged-<n>` înaintea clasei temei (`wp-theme-…`) |
| ce se găsește | paginile capturate publicate (nu ale unui plugin oprit), articolele publicate cu data trecută, produsele active și vizibile în catalog (doar cu `magazin_wc`, adresa lor fiind `/product/<slug>/`); fiecare termen în titlu, rezumat sau conținut, ca la pasul 9b (`WP_Query::parse_search`: frazele, cuvintele de legătură și literele singure scoase, niciunul rămas sau peste 9: toată cererea ca o frază, `-termen` exclus, fără deosebire de litere mari și diacritice), în textul WordPress cât pagina sau articolul n-a fost schimbat în panou, altfel în textul de acum. O pagină sau un articol doar pentru membri: cu pluginul `membri` oprit nu apare; pentru cine nu e membru activ se găsește doar după titlu (articolul și după rezumatul scris), fără rezumat din text. `/?s=` gol nu e o căutare: prima pagină, ca WordPress |
| ordinea | a WordPress (`parse_search_order`): cu mai multe bucăți în cerere (numărate înainte de scoaterea cuvintelor de legătură), titlul cu toată fraza, titlul cu toți termenii (sub 7), cu unul (2–6), rezumatul cu fraza, conținutul cu fraza, restul (fraza nu contează când cererea are un `-termen`); cu una singură, cele cu termenul în titlu întâi; apoi cele mai noi (data WordPress a articolului, a paginii, a produsului), apoi id-ul |
| un rezultat | markup-ul modulului Divi al căutării: `<article id="post-<id WordPress>">` (un produs scris în panou: după cel mai mare id WooCommerce importat) cu clasele felului (articolul ca în liste; pagina `page type-page`; produsul cu clasele WooCommerce: categoriile, `first`/`last` la 4 pe rând, stocul, `sale`, `downloadable`, `virtual`, `purchasable`, tipul), `et_pb_no_thumb` fără poză, rândul de meta cu categoriile (ale articolului `/category/…`, ale produsului `/product-category/…`, despărțite de „, ”; nimic la o pagină), rezumatul (al produsului: descrierea scurtă, dacă o are; altfel `truncate_post` de `cautare_rezumat` caractere pe text, fără blocurile `caption`, `audio`, `embed`, `et_pb_post_nav`, `et_pb_code` și fără shortcoduri, ca `et_strip_shortcodes`; gol: nimic) și legătura „citește mai mult” (textul capturat) |
| paginarea | `cautare_pe_pagina` pe pagină, „« Intrări Mai Vechi” (`/page/<n+1>/?s=<termen>&#038;et_blog`) și „Următoarele Intrări »”; `/page/1/?s=` → 301 la `/?s=`, o pagină peste ultima → 404-ul capturat; titlul paginilor 2+ e al primei (captura n-are forma lui) |
| fără rezultate | mesajul temei („Niciun Rezultat”) |
| răspunsul | niciodată în cache (`no-store`), cu `noindex` din capul capturat; căutarea se notează în statistici ca la pasul 9b. Textele în care se caută (pliate) stau 15 minute în `storage/cache/cautare/`, golite odată cu cache-ul de pagini (orice salvare din panou) |

Setările (`blog_capturat` → `cautare_pe_pagina`, `cautare_rezumat`, `cautare_mai_mult`) le deduce importul din căutarea capturată
(`Plan::planificaCautare`, ca listele): câte rezultate are pagina (exact atâtea cu „Intrări Mai Vechi”, altfel cel puțin 10), lungimea
rezumatului din articolele găsite fără rezumat scris de mână, textul legăturii; și fără blog importat (căutarea găsește și paginile și
produsele). Un șablon fără rezultate e NU (alege un termen care găsește ceva). Vizibilitatea WooCommerce „doar în magazin” sau „doar în
căutare” nu trece (importul ține doar „ascuns din catalog”): un astfel de produs apare, respectiv nu apare, în căutare. Dovada importului reface regiunea pentru termenul capturat, doar din paginile, articolele și produsele venite din
WordPress: octet cu octet cea capturată, altfel NU. Pe capturile reale (în afara repo-ului) o căutare cu articole, o pagină și un
produs iese identic; rezumatul unei pagini sau al unui produs făcut din conținutul cu shortcoduri (și cel din descrierea scurtă a unui
produs) e verificat doar pe captura de probă, deci dovada importului pe server e cea care îl confirmă.

**B5. Articolele noi.** Un articol scris în panou (fără pagină capturată) are pagina la `/<slug>/` (forma permalinkurilor
`/%postname%/`), făcută din documentul-șablon al articolelor: pagina capturată a unui articol importat, din regula privată
`sabloane.articol` (adresa lui; `BlogCapturat\ArticoleNoi`). Importul îl taie ca `sablon_articol` cu valorile articolului lui
(`Plan::sablonArticol`): regulile `sablon:articol` (în pachet: poza, titlul, conținutul; fără una dintre ele, NU), SEO-ul pe
jetoanele `seo.*` (un cap SEO înghețat, fără titlu sau canonical pe jeton, ori un robots propriu al articolului-șablon: NU, altfel
fiecare articol din panou ar avea SEO-ul lui) și jetoanele noi `articol.*`:

| În capul șablonului | La un articol din panou |
|---|---|
| `<title>`, descrierea, canonicalul, Open Graph, Twitter (`seo.*`) | SEO-ul scris în panou; fără el, titlul cu sufixul capturat (ce urma după titlu în titlul SEO al articolului-șablon, de pildă „ \| <site>”), descrierea: rezumatul scris, altfel primele 55 de cuvinte ale textului (ca AIOSEO), canonicalul: adresa lui, poza de distribuire (cât e pe jeton): poza lui principală (mărimea din `og:image:width`/`height` rămâne a șablonului) |
| `article:published_time`, `article:modified_time` (`articol.publicat`, `articol.modificat`) | data publicării și a ultimei modificări, în GMT |
| `<meta name="author">` (`articol.autor`, cât e al autorului articolului-șablon) | numele autorului lui (fără autor activ: gol) |
| JSON-LD-ul AIOSEO întreg (`articol.jsonld`) | graful șablonului cu valorile lui (`BlogCapturat\JsonLdArticol`: adresa, și în orice `@id` legat de adresa șablonului, titlul SEO, titlul, descrierea, poza cu mărimea fișierului, datele cu fusul orar, categoriile după nume, prima în firul de navigare, autorul: un alt autor decât al șablonului primește un nod nou, doar cu adresa și numele); dovedit la import (valorile scoase și puse la loc dau aceiași octeți), altfel un graf gol și o atenționare; „<” și „{{” din texte, scăpate |
| fluxul comentariilor articolului, oEmbed, shortlink (`articol.sters.<k>`) | nimic (nu există pentru un articol din panou) |
| `postid-<n>` în clasele corpului (`articol.id`) | id-ul lui, după cele importate (`id_baza`) |

Titlul articolului-șablon rămas în corp în afara regiunilor e o atenționare la import (ar fi același la orice articol). Pagina se
servește după paginile site-ului (o pagină cu același slug are întâietate; panoul avertizează când articolul e adăugat sau slug-ul
schimbat, nu și când pagina vine după), doar cu blogul pe site și
cât articolul e publicat, cu data trecută; unul doar pentru membri, ca pe blogul CMS-ului. Fără șablon, un articol scris în panou nu
are pagină și nu intră în liste, în flux sau în căutare (panoul o spune la salvare).

**Slug-ul schimbat în panou** (AdminController → `ArticoleNoi::laSchimbareaSlugului`): adresa se mută și cea veche primește 301 spre
ea (Redirectionari, ca orice adresă schimbată din panou), doar pentru un articol cu pagină (publicat; unul din panou, cu șablonul
articolelor). Un articol importat își mută documentul capturat (ultimul segment al căii, care trebuie să fie slug-ul vechi; o
adresă nouă care e a unei pagini sau a altui document: rămâne la cea veche, cu mesaj), cu canonicalul SEO dacă era adresa veche;
listele, fluxul și căutarea urmează adresa nouă. La reimport, articolul editat e un conflict, ca orice editare.

**Arhiva unui autor** adăugat în panou după import (`/author/<slug>/`, autorul activ): 301 la lista blogului (setarea `cale_blog`,
scrisă de import), ca arhivele autorilor importați.

Pe capturile reale (în afara repo-ului): capul șablonului, cu valorile oricărui alt articol, e octet cu octet capul acelui articol
(28 din 28, afară de foile CSS proprii fiecărui articol, `et-cache/<id>/`, care rămân ale șablonului), iar JSON-LD-ul refăcut din
șablon pentru fiecare dintre ele e cel capturat (784 de perechi).

**B5. Categoriile noi.** Arhiva unei categorii fără arhivă capturată (una adăugată în panou, ori una importată pe care captura n-o
are) se face din documentul-șablon al categoriilor: arhiva capturată a unei categorii, din regula privată `sabloane.categorie`
(`BlogCapturat\CategoriiNoi`), la `/category/<slug>/` și paginile ei (`BlogCapturatController`), cât categoria e activă: doar la
adresa ei exactă (slug-ul scris întocmai; nu o altă formă pe care colația bazei o socotește la fel, nici sub altă categorie: 404) și
doar fără o arhivă capturată a ei (una sub părinte, `/category/<părinte>/<slug>/`, rămâne a ei). Importul o
taie ca `sablon_categorie` cu categoria ei (slug-ul din adresă, id-ul WordPress din clasele corpului, numele din JSON-LD-ul AIOSEO;
fără nume, o atenționare și nicio arhivă nouă), cu regulile `sablon:categorie` (lista, legăturile categoriilor; numele din corp:
regiunea nouă `categorie:nume`, dintr-o regulă privată, după tema site-ului, pusă și pe `categorie:*`, ca numele schimbat în panou
să se vadă pe orice arhivă: octeții capturați cât numele are aceeași formă simplă, altfel ca `single_cat_title`, cu wptexturize; la
dovadă, cei capturați) și cu jetoanele `categorie.*` (fără numele din titlu și adresa pe jetoane, nicio arhivă nouă: atenționare;
la fel pentru numele categoriei-șablon rămas în head sau în corp):

| În capul șablonului | La o categorie fără arhivă capturată |
|---|---|
| numele de la începutul `<title>` (`categorie.nume`) | numele ei (restul titlului, „ \| <site>”, rămâne) |
| canonicalul, `og:url` (`categorie.url`) | adresa ei |
| `<link rel="next">` (`categorie.urmator`, cu rândul lui) | aceeași legătură spre pagina de după cea cerută (`<adresa ei>page/<n+1>/`), cât mai are pagini; fără `rel="prev"` (ca arhivele capturate, VC-BLOG-04); o arhivă-șablon fără ea (o singură pagină) n-o poate da: atenționare la import |
| JSON-LD-ul AIOSEO (`categorie.jsonld`) | `BlogCapturat\JsonLdCategorie`: firul de navigare (Acasă → categoria) și `CollectionPage` (adresa, titlul) cu valorile ei; dovedit ca la articole |
| fluxul categoriei (`categorie.sters.<k>`) | nimic (nu există) |
| `category-<slug> category-<id>` în clasele corpului (`categorie.slug`, `categorie.id`) | slug-ul ei; id-ul WordPress al unei categorii importate (`blog_capturat` → `categorii_wp`), al unei noi după cel mai mare id WordPress (`id_baza_categorii`) |

Numele categoriei-șablon rămas în corp în afara regiunilor e o atenționare la import. Pe capturile reale (în afara repo-ului): capul
arhivei-șablon cu valorile altei categorii e capul ei (13 din 16 perechi; cele 3 rămase: arhiva-șablon cu o singură pagină, fără
`rel="next"`, pentru categoriile cu mai multe), iar JSON-LD-ul refăcut e cel capturat (16 perechi).

**B5. Sitemap-urile blogului.** `/post-sitemap.xml` și `/category-sitemap.xml` (AIOSEO) se fac din panou (`BlogCapturat\Harta`,
înaintea răspunsurilor înghețate), în forma celor capturate: începutul și finalul, fiecare adresă capturată întocmai (cu pozele ei și
data WordPress) cât articolul importat n-a fost schimbat în panou și e la aceeași adresă, iar un articol schimbat, redenumit sau scris
în panou (cu pagină) după modelul primei adrese capturate (fără poze), cu data ultimei modificări în GMT; fără cele nepublicate sau
doar pentru membri sau `noindex` în SEO-ul lor. Categoriile (active, cu cel puțin un astfel de articol și cu pagină): cele capturate
întocmai cât n-au articole mai noi decât data lor capturată, celelalte după model, cu data celui mai nou articol. Ordinea: cea mai
nouă modificare întâi, dacă așa era captura, altfel a capturii. Importul le face vii doar după o verificare (`Plan::planificaHarta`):
adresele capturate sunt exact ale articolelor importate (fără cele `noindex`), respectiv ale categoriilor lor care vor avea pagină, iar
bucățile (începutul, adresele, finalul) refac sitemap-ul capturat octet cu octet; atunci cel înghețat nu se mai scrie (setarea
`blog_harta`). Altfel rămâne cel înghețat, cu o atenționare (articolele noi nu apar în el). Verificarea e a formei și a listei de
adrese, nu a sitemap-ului viu din baza scrisă (un articol importat doar pentru membri, de pildă, lipsește din cel viu). Indexul (`/sitemap.xml`) rămâne cel capturat. Captura de probă are sitemap-urile; capturile reale de
acum nu le au (captura finală le descoperă din `/sitemap.xml`), deci dovada pe server e cea care le face vii.

**Poarta**: **G-blog** (`tools/dev/test-blog-capturat.php`, pe WordPress-ul de probă cu articole inventate; [DEZVOLTARE.md](DEZVOLTARE.md));
grupul `tools/dev/porti.sh --wp=MAGAZIN-WC-B`.

## D. Datele magazinului (pista D)

Importul WordPress ([DEPLOY.md](DEPLOY.md), „Adoptarea unui site WordPress”) are o parte nouă, `magazin`, pornită singură când
baza WordPress are WooCommerce (tabelele lui sau produse, comenzi, cupoane în postări); `--fara-magazin` o sare (cu un avertisment).
Cere `wp-compat.json` → `magazin_wc` (NU fără el, ca MailPoet cu `mailpoet`): datele importate (regulile cupoanelor, cheile comenzilor,
coloanele `wc_*`) le folosesc doar pistele magazinului WooCommerce, iar cu `magazin_wc` coșul și checkout-ul CMS-ului sunt închise (D5),
deci un cupon importat nu se poate folosi fără regulile lui WooCommerce. Codul e în
`App\Support\ImportWordPress\WooCommerce`: `SursaWooCommerce` citește (doar citire, în tranzacția `READ ONLY` a `SursaWordPress`),
`PlanWooCommerce` face planul (rândurile deja în forma tabelelor CMS-ului, legăturile pe id-urile WooCommerce), `ScriereWooCommerce`
scrie în tranzacția importului (`Importator`), înaintea newsletterului. Comenzile se citesc din tabelele HPOS (`wc_orders`,
`wc_order_addresses`, `wc_order_operational_data`, `wc_orders_meta`) când WooCommerce le folosește (opțiunea
`woocommerce_custom_orders_table_enabled` = `yes`), altfel din postările `shop_order` / `shop_order_refund` și meta lor: același
plan. Datele GMT ale WooCommerce trec în ora site-ului (Europe/Bucharest).

**Ce intră**

| Din WooCommerce | În CMS | Cum |
|---|---|---|
| produsele simple (publicate, private, ciorne, în așteptare, programate) | `products` (+ `wc_id`, `wc_tip`, `wc_virtual`, `wc_descarcabil`), `product_categories`, `product_category_links` | prețul, reducerea (una programată doar în perioada ei: `sale_price_periods_json` în forma coșului, `start_date`, `end_date`, `sale_price`, un capăt lipsă = de oricând / pentru totdeauna, fără preț redus permanent), SKU-ul, stocul gestionat, „epuizat”, greutatea (în grame), poza și galeria (adresele din `/wp-content/uploads/`, servite de stratul WordPress), categoriile (potrivite după slug; prima, fără „Uncategorized” lângă altele, = categoria principală), „ascuns din catalog”; doar cele publicate sunt active. TVA-ul: magazin fără taxe → 0 cu prețul „cu TVA”; cu taxe → cota română a clasei produsului (`woocommerce_tax_rates`; o clasă fără cotă pentru România, ca „Zero rate”, 0%), prețul cu sau fără TVA după setarea WooCommerce; o ciornă cu slug-ul unui produs publicat primește slug-ul cu id-ul ei la coadă |
| fișierele produselor descărcabile | `produse_fisiere` | numele, adresa sau calea, ordinea, id-ul WooCommerce al fișierului |
| conturile clienților | `users` (+ `wp_user_id`, `wp_login`), `user_addresses` | numele, telefonul, data înregistrării, hash-ul parolei WordPress (phpass `$P$` sau bcrypt `$wp$` din 6.8: login-ul îl știe, `WordPressPassword`, și îl trece pe bcrypt la prima logare; un hash mai vechi, MD5, e numărat într-un avertisment: acei clienți își resetează parola), clientul Stripe, adresa de facturare (implicită) și cea de livrare (dacă e alta). Județul: în România numele lui după cod; în altă țară regiunea și țara („BY, DE”), codul comun n-având coloana țării. Conturile doar de personal (administrator, editor, manager…) sau fără rol, fără nicio comandă, nu devin clienți (o informație cu numărul lor) |
| cardurile salvate (Stripe) | `metode_plata_salvate` | id-ul metodei de plată, marca, ultimele 4 cifre, expirarea, implicit; cel al altui procesator se sare (avertisment) |
| comenzile (fără ciorna checkout-ului, coș și gunoi) | `orders` (+ `wc_id`, `wc_order_key`, `wc_status`, `wc_rambursat`), `order_items` (+ `wc_item_id`), `order_item_meta`, `order_notes` | numărul (al WooCommerce: `_order_number` al unui plugin de numerotare, altfel id-ul comenzii), starea (`STARI`: `wc-processing` → `processing`/`paid`, `wc-on-hold` → `pending`/`unpaid` …), plata (`stripe`, `bank_transfer`, `cod`; alta rămâne cu id-ul WooCommerce), data și suma plății (doar la cele plătite), intenția Stripe, adresele (livrarea „alta” doar când diferă de facturare), firma, nota clientului, transportul (metoda și costul, cu taxa lui), reducerea (cu taxa ei) și cuponul (primul), rambursările (suma lor în `wc_rambursat`); liniile înaintea cuponului (ca ale coșului de aici: subtotalul = suma liniilor, reducerea separat) cu produsul, cantitatea, prețul pe bucată și datele lor (opțiunile alese, fără cheile interne; o valoare serializată → JSON); notele (ale magazinului sau trimise clientului, autorul „sistem” pentru cele scrise de WooCommerce) |
| cupoanele | `coupons` (+ coloanele `wc_*`), `cupoane_folosiri` | codul, tipul (`percent`; `fixed_cart` și `fixed_product` → `fixed`, tipul exact în `wc_tip`), valoarea, expirarea (`date_expires`, sau `expiry_date` la un cupon din WooCommerce 2.x), un cupon legat doar de produse sau categorii care nu se importă intră inactiv (s-ar aplica altfel întregului catalog), limita totală și pe client, produsele și categoriile (cu id-urile site-ului), excluderile, coșul minim și maxim, „doar singur”, adresele permise, transportul gratuit, de câte ori a fost folosit; folosirile: contul sau amprenta SHA-256 a adresei (niciodată adresa) |
| permisiunile de descărcare și jurnalul lor | `permisiuni_descarcare`, `jurnal_descarcari` | produsul, fișierul, comanda, contul, descărcările rămase, perioada; jurnalul fără IP |
| datele evenimentelor (pluginul calendarului: `_available_dates`, `_available_date_details`, opțiunea `wcpc_settings`) | `produse_date`, setarea `date_evenimente` | zilele, orele, nota, ordinea; textele calendarului și categoriile WordPress; NU pe o formă necunoscută; o dată dispărută din WooCommerce devine ascunsă („K. Datele evenimentelor”) |

**Reimportul** e o repetiție înainte de comutare, cât WooCommerce e încă magazinul adevărat: nu dublează nimic (fiecare rând se
găsește după cheia lui WooCommerce, coloanele `wc_*` / `wp_user_id`, unice) și rescrie din WooCommerce prețurile, stocul, stările,
datele conturilor. Rămân ale site-ului nou doar adresele unui cont care are deja adrese, parola unui cont care s-a logat (hash-ul
trecut pe bcrypt) și folosirile cupoanelor de către comenzile site-ului nou. Ce a dispărut între timp din WooCommerce (gunoi, șters):
produsele și cupoanele devin inactive, cardurile salvate și permisiunile de descărcare se șterg. După comutare nu se mai reimportă.

**Datele și numerele**: coloanele `TIMESTAMP` (`created_at`, `updated_at` ale produselor, conturilor, comenzilor, liniilor,
cupoanelor) primesc momentul WooCommerce prin `FROM_UNIXTIME`, același vara și iarna oricare ar fi fusul sesiunii; cele `DATETIME`
(`paid_at`, notele, descărcările), ora site-ului. Contorul numerelor de comandă (`order_number_next`, `OrderNumber`) trece de cel mai
mare număr importat, ca o comandă nouă să nu nimerească un număr WooCommerce. Categoriile se potrivesc după slug, apoi după nume
(numele e unic pe site). Pe o bază fără migrările 0073–0080 planul o spune, iar aplicarea se oprește înainte de orice scriere.

**NU** (importul nu pornește): un pachet fără `magazin_wc`; o monedă a magazinului alta decât leul; un produs care nu e simplu
(variabil, grupat, extern) sau variante de produs; două produse publicate cu același slug, două categorii cu același nume, două
conturi cu aceeași adresă, două comenzi cu același număr, două cupoane cu același cod (fără majuscule și diacritice, ca baza); o
stare de comandă, un tip de comandă (și abonamentele, `shop_subscription`), o linie sau un tip de cupon necunoscute; o comandă în
altă monedă. Cu baza site-ului (`verificaSite`, și în `--plan`): un slug de produs, o adresă de cont, un număr de comandă sau un cod
de cupon deja ale unor rânduri care nu vin din acest WooCommerce. Avertismente: un cont sau o permisiune fără adresă validă, un cupon
fără cod (nu se importă), un card al altui procesator (nu se importă), un cupon legat doar de produse neimportate (inactiv), o ciornă
cu slug-ul altui produs, parolele în formă veche, taxele suplimentare ale unei comenzi (intră în total, fără o linie a lor).

**Datele personale**: ieșirea (planul, aplicarea, `--plan`) are doar numere și id-uri, niciodată o adresă, un nume, un telefon, un
jeton sau un hash. Importul cu datele reale rulează doar pe server, la mutare (datele clienților nu trec pe aici); pista e
construită și testată doar pe date inventate.

**Ce dă pista D celorlalte**: G și L citesc produsele și conturile din tabelele obișnuite (coloanele `wc_*` doar pentru legătura cu
WooCommerce), H folosește `users.stripe_customer_id` și `metode_plata_salvate` (cardurile salvate), I `produse_fisiere`,
`permisiuni_descarcare` și `jurnal_descarcari`, L `orders.wc_order_key` (adresa veche a comenzii unui oaspete, `?key=`),
`order_item_meta` și `order_notes` (comanda în cont), J și cupoanele `cupoane_folosiri` (limita pe client), M (exportul de pe
găzduirea veche, „M”) `orders.wc_id`: o comandă fără el e a site-ului nou (lista „Comenzi venite după mutare”); comenzile noi nu se
mai duc înapoi în WooCommerce (decizia 7). `parole_setare` e pentru L (un client importat fără parolă își pune una).

**Poarta**: **G-wc-import** (`tools/dev/test-import-woocommerce.php`, pe fixtura inventată `tools/dev/fixturi-wp/woocommerce.sql`;
[DEZVOLTARE.md](DEZVOLTARE.md)); grupul `tools/dev/porti.sh --wp=MAGAZIN-WC-D`.

## G. Magazinul, partea 1: produsul, coșul, panoul plutitor

Pagina produsului, adăugarea în coș, pagina coșului, coșul plutitor și lista produselor, în markupul WooCommerce al site-ului,
din produsele și cupoanele importate de pista D. Codul e în `App\Support\MagazinWc` (fără niciun cod de furnizor; șabloanele
WooCommerce sunt reproduse după octeții capturați) și în `MagazinWcController`. Checkout-ul, comanda și contul sunt ale pistei L („L”),
data aleasă a unui atelier (datele rândului din coș) a pistei K.

**Setările** (`settings` → `magazin_wc`, JSON; `MagazinWc\Setari`): le scrie importul WordPress din opțiunile WooCommerce
(`SursaWooCommerce::afisare`, la fiecare import, pe lângă produse); fără ele, valorile implicite ale WooCommerce. Un JSON scris de mână
e adus în forma lui (`Setari::curata`: numere în limite, separatori fără HTML, adrese locale fără `..`).

| Cheia | Din WooCommerce | Folosită la |
|---|---|---|
| `zecimale`, `sep_zecimale`, `sep_mii`, `pozitie`, `simbol` | `woocommerce_price_num_decimals`, `_decimal_sep`, `_thousand_sep`, `woocommerce_currency_pos`; simbolul leului, `lei` | prețul ca `wc_price` (`Pret::html`) |
| `miniatura_latime`, `miniatura_decupare`, `miniatura_raport` | `woocommerce_thumbnail_image_width`, `_cropping`, `_cropping_custom_width` / `_height` (implicit 300, `1:1`, 4:3) | miniatura din coș, listă și panou: fișierul decupat al WordPress (`<nume>-<L>x<Î>.<ext>`) dacă există în docroot, altfel poza întreagă |
| `pagina_magazin`, `pagina_cos`, `pagina_checkout`, `pagina_cont` | id-urile paginilor (`woocommerce_shop_page_id` …), ca adrese (`/parinte/copil/`; prima pagină `/`) | „Înapoi la magazin”, acțiunea formularului coșului, butoanele panoului, redirecționările |
| `redirect_dupa_adaugare` | `woocommerce_cart_redirect_after_add` | după o adăugare fără JavaScript: 302 la coș și „Continuă cumpărăturile”, altfel înapoi la produs și „Vezi coșul” |
| `cupoane` | `woocommerce_enable_coupons` | câmpul cuponului din coș; fără el, un cupon trimis e refuzat |

Ordinea din meniu a produselor (`menu_order`) intră în `products.sort_position` (ordinea implicită a listei). Rutele fiind fixe, o
pagină a coșului, a checkout-ului sau a contului WooCommerce la altă adresă decât `/cos/`, `/checkout/`, `/my-account/` e NU la import.

**Coșul** (`MagazinWc\Cos`, în sesiune: `$_SESSION['wc_cos']`, separat de coșul CMS-ului, închis pe acest fel de site): rândurile
după cheia WooCommerce (md5 din id-ul produsului și, cu date, din amprenta lor), cu id-ul WooCommerce, cantitatea și datele afișate
sub nume; rândurile eliminate (pentru „Anulezi?” / „revii?”, cel mult 10); cupoanele aplicate; notificările de arătat o dată.
Regulile și mesajele sunt ale WooCommerce, în română: un produs care nu se poate cumpăra (inactiv, șters), epuizat sau peste stocul
gestionat (`stock` > 0; importul pune 0 la un stoc negestionat) e refuzat cu mesajul lui; aceeași cheie adună cantitatea; 0 elimină
rândul. Prețul se ia la fiecare citire din produs (reducerea în perioada ei, ca în coșul CMS-ului); un rând al cărui produs nu se
mai poate cumpăra iese din coș cu mesajul WooCommerce, iar un produs cu mai multe bucăți în coș decât stocul de acum (stocul a scăzut,
„Anulezi?”) are mesajul stocului la fiecare citire (ca `check_cart_items`; checkout-ul, pista L, nu trece cu el).

**Cupoanele** (`MagazinWc\Cupon`): regulile cupoanelor importate (coloanele `wc_*`) și ale celor făcute în panou pe același site:
`percent` (din rândurile eligibile, cel mult `wc_limita_articole` bucăți, cele mai scumpe întâi, rotunjit în jos la zecimalele
site-ului pe total, ca `WC_Discounts`),
`fixed_product` (pe bucată), `fixed_cart` (o dată pe coș); perioada, limita totală (cu folosirile importate), limita pe client,
clienții permiși, coșul minim și maxim, numărul de produse, produsele și categoriile, excluderile, „fără produsele reduse”,
„doar singur”, fiecare cu mesajul WooCommerce. Un cupon care nu mai e valabil iese din coș la următoarea citire, cu mesajul lui.
Același cupon se aplică o singură dată, oricum ar fi scris (colația bazei nu deosebește literele mari și accentele: „deja aplicat”).
Adresele de email permise, clienții permiși ai unui cupon din panou și limita pe client a unui oaspete se verifică la checkout
(pista L), unde se știu adresa și contul.

**Regiunile** (randatorii catalogului, dovediți pe capturile reale în afara repo-ului: formularul, lista, coșul gol și plin cu
clasele modulelor, notificarea adăugării, totalurile, panoul; toate identice după normalizările declarate):

- `wc:adauga_in_cos` (`RandareProdus`, cache `pagina`): formularul `simple.php` al produsului paginii (din calea ei), cu `max` =
  stocul gestionat și textul butonului capturat (al site-ului); epuizat: „Stoc epuizat”; un produs care nu se poate cumpăra: nimic.
- `wc:jsonld_produs` (`RandareProdus`, `pagina`): JSON-LD-ul capturat cu oferta de acum (prețul plătit, disponibilitatea,
  valabilitatea anul următor; la dovadă cea capturată). Regula lui așteaptă o formă de selector pentru scriptul fără clasă al
  WooCommerce (gramatica `SchemaDivi4::selectorSigur` n-o are încă); până atunci JSON-LD-ul produsului rămâne cel capturat.
- `wc:magazin_lista` (`RandareProdus`, `pagina`): numărul rezultatelor, sortarea (`?orderby=`: implicită, popularitatea din
  liniile comenzilor, data, prețul crescător și descrescător; evaluarea ca implicita) și produsele active, vizibile, cu `wc_id`,
  în bucla WooCommerce (clasele, reducerea cu `del`/`ins` și textul ascuns, miniatura, prima fără `loading="lazy"`); arhiva
  `/product-category/<slug>/` doar cu produsele categoriei; restul modulului rămâne cel capturat.
- `wc:cos_notificari`, `wc:cos_produse`, `wc:cos_totaluri`, `wc:cos_gol` (`RandareCos`, cache `sesiune`): notificările
  (`wc_print_notices`), formularul `cart.php` (nonce-ul formularului, „×” cu `?remove_item=`, cantitatea, cuponul), `cart-totals.php`
  (cu rândurile cupoanelor), mesajul coșului gol; în modul `atribut` clasa modulului Divi primește sau pierde `et_pb_wc_cart_empty`.
  Vederea coșului o pregătește controllerul (o citire, notificările scoase o dată); la dovadă, starea capturii (`cos`: rândurile
  cu `id`, `cant`, `date`; `cupoane`; `notificari`).

**Adresele** (rutele pistei A):

- `GET /product/{slug}`: documentul capturat al produsului (`produs:<sha16>`), doar pentru un produs activ; altfel 404-ul site-ului.
- `POST /product/{slug}` (formularul `form.cart` fără JavaScript): adăugarea, cu notificarea; după succes 302 la coș
  (`redirect_dupa_adaugare`; „Continuă cumpărăturile” duce înapoi la pagina de unde s-a adăugat, după Referer, doar de pe site, altfel
  la magazin) sau înapoi la produs; refuzată, 302 la coș, unde se arată eroarea (pagina produsului stă în cache, fără notificări).
- `GET /cos`: pagina coșului (documentul paginii de la `pagina_cos`), no-store; întâi legăturile WooCommerce `?remove_item=` și
  `?undo_item=` (cu nonce-ul coșului) și `?remove_coupon=`, fiecare urmată de 302 la coș.
- `POST /cos`: „Aplică cuponul” sau „Actualizează coșul” (cantitățile; 0 = scos), cu `woocommerce-cart-nonce`; „proceed” duce la
  checkout; apoi 302 la coș. Un nonce greșit nu schimbă nimic („Sesiunea ta a expirat”).
- `?add-to-cart=<id>` pe orice adresă (dispecerul cheilor, mai sus): după succes 302 la coș, cu antetele nocache ale WooCommerce;
  refuzată, pagina cerută, iar eroarea se arată la următoarea pagină cu notificări (coșul).
- `GET /api/wc/jeton`: jetonul scripturilor (pornește sesiunea). `GET /api/wc/cos-plutitor`: coșul plutitor ca date
  (`MagazinWc\Plutitor`: `count`, `subtotal`, `total` și `panou`, cu rândurile, cupoanele, totalurile, adresele și textele
  răspunsului `get_cart_floating` capturat; prețurile în părți, numărul și simbolul); un vizitator fără sesiune primește coșul
  gol, fără cookie. `POST /api/wc/cos/{actiune}` (`adauga`, `cantitate`, `sterge`, `restaureaza`, `cupon`,
  `cupon-sterge`), cu antetul `X-WC-Jeton` și originea site-ului: `{"success": true, "data": <coșul plutitor>}` (la ștergere și
  `removed_item`), altfel `{"success": false, "data": {"message": …}}` cu mesajul ca text; fără jeton sau de pe altă origine, 403.

Toate răspunsurile cu coș sunt `no-store, private`; paginile produselor și listele rămân în cache (regiunile lor sunt `pagina`, nu
citesc sesiunea), iar coșul îl arată panoul plutitor, cerut de script. POST-urile de pe altă origine (`GardaOrigine`) primesc 404.
Nonce-urile (`MagazinWc\Jeton`) sunt HMAC-uri cu `APP_KEY` peste un secret al sesiunii (10 hexa, ca `wp_create_nonce`), deci
trec doar pe sesiunea lor; jetonul API e același HMAC, de 64 hexa ([SECURITATE.md](SECURITATE.md)).

**Modulele runtime-ului** (setul `magazin_wc`): `wc/v1/cos-plutitor.js` face ce făcea pluginul coșului plutitor, pe `/api/wc/*`:
la încărcare cere coșul (pagina din cache are panoul gol al capturii) și construiește panoul element cu element din datele lui
(runtime-ul nu face HTML din text; panoul construit are aceleași elemente, clase, atribute și texte ca cel capturat), deschide și închide panoul (butonul, „×”, overlay-ul, Esc),
schimbă cantitatea (când panoul are câmpul ei; în răspunsul capturat, al unui atelier, cutia cantității e goală, deci și a
noastră), elimină cu „Ai eliminat din coș … revii?” (9 secunde), trimite formularul `form.cart` prin API și deschide
panoul (`openOnAdd`), arată eroarea 3,5 secunde; trece `woocommerce-no-js` în `woocommerce-js`. Opțiunile lui (`fcwcData`) vin din
`ax-date`. Fără JavaScript, formularele merg la server (adăugarea, coșul). `wc/v1/cos.js`: butonul „Actualizează coșul” oprit până
se schimbă o cantitate, ca în WooCommerce.

**Poarta**: **G-wc-cos** (`tools/dev/test-magazin-wc.php`, pe date inventate: în proces și pe un server cu o captură de probă
importată; [DEZVOLTARE.md](DEZVOLTARE.md)); grupul `tools/dev/porti.sh --wp=MAGAZIN-WC-G`. Setările scrise de import le verifică
G-wc-import, rutele și catalogul randatorilor G-regiuni.

## H. Plata Stripe

**Deciziile proprietarului (decembrie 2026):** formularul de card stă **în pagina plății comenzii** (`/checkout/order-pay/…`, pagina nouă
a pistei L), ca o sesiune Stripe Checkout încorporată (Embedded Checkout: cardul, 3-D Secure, alegerea monedei după setarea contului
Stripe); **cardurile salvate nu se folosesc** (cele importate rămân în `metode_plata_salvate`, nefolosite; paginile lor și rutele
`/api/wc/stripe/metode/…`: 404); **rambursarea** se face din panou, din lista comenzilor (toată suma rămasă ori o parte, și la comenzile
importate); **adresa webhook-ului rămâne** `/?wc-api=wc_stripe`: la mutare, în Setări plăți se pune cheia de semnătură a
endpoint-ului existent (`stripe_webhook_secret`), fără nicio schimbare în contul Stripe. Codul: `App\Support\MagazinWc\PlataStripe`,
`MagazinWcController::stripeApi`, `comandaPrimita`, `rambursareStripe`, `wcApi`, `views/magazin-wc/plata-stripe.php`,
`public/assets/compat/wc/v1/stripe-oc.js`. Fără tabel nou (0081 a rămas nefolosit).

**Pagina plății.** Cu cheile Stripe puse (Setări plăți: cheia publică și cea secretă), `plata` e `views/magazin-wc/plata-stripe.php`:
locul formularului (`[data-ax-wc-stripe-formular]`), un mesaj de stare și un formular de rezervă („Plătește cu cardul”, POST la
`/api/wc/stripe/sesiune` cu `mod=pagina`). `wc/v1/stripe-oc.js` (setul `magazin_wc`, singurul care încarcă Stripe.js, doar unde e
`[data-ax-wc-stripe]`) ascunde rezerva, cere sesiunea, încarcă Stripe.js-ul întors de server și montează formularul cu
`createEmbeddedCheckoutPage` (ori `initEmbeddedCheckout`, numele vechi); orice eroare (Stripe căzut, Stripe.js blocat) arată un mesaj
și rezerva. Fără JavaScript rămâne rezerva: un 303 la pagina de plată Stripe (o sesiune găzduită), cu aceeași întoarcere.

**Sesiunea** (`POST /api/wc/stripe/sesiune`, `PlataStripe::sesiune`): comanda după cheie și număr, originea site-ului, nonce-ul paginii
plății (`Jeton::wp('plata')`), o limită (20 în 15 minute pe adresă), aceleași drepturi ca pagina plății (comanda unui cont: contul ei
ori sesiunea care a plasat-o). O comandă care nu mai e de plătit: 409 cu adresa paginii de mulțumire (JSON), ori direct acolo
(`mod=pagina`, cu mesajul unei erori în pagina plății). Sub un lacăt pe comandă (`GET_LOCK`), sesiunea ținută pe comandă
(`orders.stripe_session_id`) se citește de la Stripe: plătită (fereastra închisă înainte de întoarcere), comanda se confirmă și
răspunsul e 409; deschisă, de același fel și pe aceeași sumă, se refolosește; altfel se închide (`expire`), ca o comandă să nu se
poată plăti de două ori. O sesiune nouă se face doar dacă cea veche nu mai poate fi plătită: expirată, închisă (după un `expire`
eșuat, recitită: altfel nimic nou), ori inexistentă la Stripe (404: alt cont); orice altă eroare (Stripe căzut) oprește cererea
(502), fiindcă o sesiune deschisă necitită ar putea fi plătită alături de cea nouă (`StripeGateway`: codul excepției e codul HTTP).
Sesiunea nouă: `mode=payment`, doar cardul, o linie „Comanda <n>” cu totalul comenzii în bani (`stripe_currency`, implicit `ron`),
emailul de facturare, `locale=ro`, expirarea după aproape 24 de ore, marcajul în metadata sesiunii și a PaymentIntent-ului (`sursa` =
`magazin_wc`, `site` = gazda site-ului din `APP_URL`, fără „www.”, `order_id` = id-ul nostru, `order_number`); întoarcerea pe pagina de mulțumire cu `session_id={CHECKOUT_SESSION_ID}` (`return_url` la cea încorporată,
`success_url` la cea găzduită). Valorile `ui_mode` s-au schimbat în versiunea API 2026-03-25.dahlia (`embedded_page`; `embedded` e
refuzat de acolo încolo): se cere forma nouă, iar la un refuz al lui `ui_mode` (un cont pe o versiune mai veche), cea veche. Stripe.js-ul
urmează sesiunea: `https://js.stripe.com/dahlia/stripe.js` pentru `embedded_page`, `https://js.stripe.com/v3/` pentru `embedded`.

**Confirmarea** (`PlataStripe::confirma`): sesiunea plătită (`payment_status` = `paid`), cu marcajul întreg (sursa, site-ul, id-ul și
numărul comenzii), pe suma și în moneda comenzii; altfel nimic (o sumă diferită: un rând în jurnalul de erori, comanda rămâne
neplătită, de verificat în Stripe). Comanda trece pe `processing`, `paid`, `stripe`, `wc-processing`, cu data și suma plății, sesiunea
și PaymentIntent-ul, o singură dată și niciodată după o rambursare (`payment_status` nu e `paid` ori `refunded` și `wc_rambursat` = 0:
un eveniment întârziat nu readuce pe „plătită” o comandă rambursată), cu nota `sistem:stripe`; apoi `DupaPlata::ruleaza` (stocul, accesul la fișiere, finalizarea pe loc a unei comenzi doar cu produse
virtuale și descărcabile, emailul de confirmare; fiecare o dată, „I. Descărcările și emailurile”); o rambursare notată (`wc_rambursat`
crește) trimite emailul „Comandă rambursată”. O a doua plată a unei comenzi deja plătite (alt PaymentIntent decât
cel socotit) se semnalează în comandă, ca la magazinul CMS-ului (`PaymentLink::semnaleazaPlataComandaDubla`: `payment_error`, jurnalul
adminului), de rambursat din Stripe. O cheamă trei drumuri, oricare primul: pagina de mulțumire (`session_id` din adresă, doar dacă e
chiar sesiunea ținută pe comandă; citită de la Stripe cu cheia secretă: plata e a sesiunii, nu a adresei; altă valoare nu ajunge la
Stripe), webhook-ul și sesiunea cerută din nou.

**Webhook-ul** (`/webhook/stripe` și `/?wc-api=wc_stripe`, același drum: semnătura, `stripe_events`, proprietarul, handler-ul). Pe un
site `magazin_wc`, handler-ele proprietarului `magazin` sunt `PlataStripe::handlere()` (în locul ramurilor magazinului CMS-ului, care
aici nu are comenzi): `checkout.session.completed` și `async_payment_succeeded` confirmă; `async_payment_failed` și
`payment_intent.payment_failed` lasă o notă; `checkout.session.expired` uită sesiunea comenzii; `payment_intent.succeeded` confirmă
doar o plată a noastră (marcajul, pe suma comenzii); `charge.refunded` ține `wc_rambursat` egal cu `amount_refunded` (toată plata:
`refunded`, `wc-refunded`); `charge.refund.updated` (eșuată, anulată), `charge.dispute.created` și `closed`: note. `payment_intent.succeeded` confirmă și plata
socotită a unei comenzi importate încă neplătite (un PaymentIntent WooCommerce terminat după mutare, de pildă 3-D Secure ori o plată
întârziată), pe suma comenzii. Comanda unui obiect (`PlataStripe::comandaObiectului`): după marcajul nostru întreg (alt site pe același
cont Stripe ori alt număr: a nimănui; o încasare, o rambursare ori o dispută doar a plății socotite a comenzii); fără marcaj (o comandă
importată: WooCommerce scria acolo id-ul lui), după PaymentIntent (`orders.stripe_payment_intent_id`, scris de import), apoi după
`wc_id` = `metadata.order_id`, doar cu `metadata.site_url` al acestui site; **niciodată** `orders.id` = `metadata.order_id` fără
marcaj (un eveniment vechi ar fi plătit altă comandă). O încasare, o rambursare ori
o dispută fără metadata își găsește proprietarul după PaymentIntent (`StripeEvenimente::alUneiComenzi`, doar cu `magazin_wc`).

**Rambursarea** (`POST /admin/orders/{id}/rambursare-stripe`, `PlataStripe::rambursare`): butonul ↩️ din lista comenzilor, la o
comandă plătită prin Stripe (cu PaymentIntent) și nerambursată toată; suma o cere la apăsare (gol = tot ce a rămas). Adminul cu dreptul
comenzilor, jetonul anti-CSRF al acțiunilor cu bani, originea site-ului. Sub un lacăt pe comandă, plata și rambursările de până acum
se citesc întâi de la Stripe (PaymentIntent-ul cu `latest_charge`): suma cel mult încasat minus rambursat după Stripe (o rambursare al
cărei răspuns s-a pierdut ori una din contul Stripe încă fără eveniment se socotește), iar `wc_rambursat` se aliniază la Stripe, în
ambele sensuri, cu o notă. Cererea spre Stripe (`POST /v1/refunds`, PaymentIntent-ul, suma, metadata cu marcajul) are cheia de
idempotență a formularului (`cerere`, aleasă la afișare): un dublu-clic ori o retrimitere întoarce aceeași rambursare, recunoscută
după id-ul ei din notă, deci nimic în plus; la o eroare de transport ori un 5xx, încă o încercare cu aceeași cheie, apoi mesajul „nu
știm dacă s-a rambursat, verifică în Stripe”. Rambursările făcute din contul Stripe ajung prin `charge.refunded`; `wc_rambursat` e
mereu totalul spus de Stripe, nu o sumă adunată.

**La mutare**: cheile Stripe (publică, secretă) și cheia de semnătură a endpoint-ului existent (`/?wc-api=wc_stripe`) în Setări plăți;
opțional `stripe_api_version` = `2026-03-25.dahlia`. Evenimentele cerute de endpoint: cele din Setări plăți („Verifică webhook-ul”).

**Poarta**: G-wc-cos (`tools/dev/test-magazin-wc.php`, partea 4, cu un Stripe fals: `tools/dev/lib/stripe-fals.php`, prin
`STRIPE_API_BASE`; formularul încorporat într-un browser adevărat, `tools/dev/stripe-oc-browser.cjs`, cu Stripe.js-ul fals, și același
browser fără JavaScript, cu butonul de rezervă până la pagina Stripe);
grupul `tools/dev/porti.sh --wp=MAGAZIN-WC-H` (aceeași poartă). CSP-ul și rutele: G-regiuni.

## F. Cookie-urile și urmărirea vizitatorilor

**Deciziile proprietarului (decembrie 2026):** trackerele de pe live rămân, cu aceleași identificatoare, dar pornesc doar după acordul
categoriei lor (regula VC-TRACKING a site-urilor adoptate), cu semnalele de acord Google; evenimentele magazinului („adăugat în coș”,
„cumpărare”) se trimit și de pe paginile noi, doar după acord; pagina „Politica cookie” se refă ca ciornă în afara repo-ului, aprobată
înainte de mutare; reCAPTCHA nu mai e (ca la contul de la pista L).

**Ce e pe live** (din capturi): eticheta Google a Site Kit (`GT-…`, pornită înainte de orice alegere, cu Consent Mode „denied” în UE),
Google Ads (`AW-…`, în Site Kit și în containerul GTM), Google Analytics 4 din MonsterInsights (`G-…`) și Google Tag Manager (`GTM-…`),
ultimele două blocate de Complianz până la acordul pentru statistici; evenimentele WooCommerce ale Site Kit (`add_to_cart`, `purchase`);
atribuirea comenzilor WooCommerce (sourcebuster, `sbjs_*`); reCAPTCHA v3 pe formulare.

**Pe site-ul nou** (`App\Support\Urmarire`, `comun/v1/urmarire.js`; [DEPLOY.md](DEPLOY.md), „Adoptarea unui site WordPress”):

- **Declarația**, în pachet (`site-uri/ateliere/tema/tema.json` → `urmarire`): patru trackere, fiecare cu `cheie` lui (un site poate avea
  acum mai multe `gtag`): `gtag` (eticheta Google, statistici), `gtag_ga4` (GA4, statistici), `gtag_ads` (Google Ads, marketing),
  `gtm` (statistici), cu sursele CSP exacte ale fiecăruia (Google Analytics: googletagmanager.com, google-analytics.com și gazdele
  regionale; Google Ads: googleadservices.com, googleads.g.doubleclick.net, www.google.com, www.google.ro, pagead2.googlesyndication.com,
  td.doubleclick.net în `frame-src`). Identificatorii stau în `privat/urmarire.json` (`{"gtag", "gtag_ga4", "gtag_ads", "gtm"}`),
  puși la mutare. Un tracker fără id nu e activ și nu lărgește CSP-ul.
- **Pornirea**: nimic înainte de o alegere. După ea, înaintea primului tracker Google, `gtag('consent', 'default', …)` (totul refuzat),
  apoi `gtag('consent', 'update', …)` la fiecare alegere (statistici → `analytics_storage`; marketing → `ad_storage`, `ad_user_data`,
  `ad_personalization`; preferințe → `personalization_storage`; funcționale → mereu acordate). Un singur gtag.js pentru toate `gtag`-urile
  (`config` pentru fiecare, pe categoria lui), GTM o dată. Retragerea unei categorii șterge cookie-urile trackerelor ei și reîncarcă pagina.
  Containerul GTM poate avea etichete noi: orice gazdă care nu e în declarație o oprește CSP-ul (raportată la `/_andaxi/raport`), până
  o adăugăm în pachet.
- **Evenimentele magazinului** (ca Site Kit; `Urmarire::eveniment`, `ax-date` → `ax_urmarire_ev`): `add_to_cart` (moneda, valoarea,
  produsul cu id-ul WooCommerce, prețul, cantitatea, categoria) în răspunsul coșului plutitor (`ax_eveniment`, trimis de
  `wc/v1/cos-plutitor.js` la încărcător) și, după o adăugare fără JavaScript sau de pe o adresă `?add-to-cart=`, pe pagina coșului;
  `purchase` (`transaction_id` = numărul comenzii, valoarea, transportul, produsele) pe pagina de mulțumire a unei comenzi plătite,
  pentru cine a plasat-o, o dată pe comandă și browser. Doar cu un `gtag` activ; doar pe pagini fără cache; încărcătorul le trimite
  doar după ce un `gtag` a pornit (deci după acord), altfel nu pleacă niciodată.
- **Acordul pe server**: pe un site capturat, bannerul e cel Complianz, deci `CookieConsent::permite` citește și cookie-urile lui
  (`cmplz_statistics`, `cmplz_marketing`; aceleași ca pe WordPress): sursa comenzii (`ax_sursa`), clicul pe reclamă (`bv_gclid`) și
  campania de newsletter (`nl_cid`) se notează doar cu acordul pentru statistici, ca pe celelalte site-uri. Cookie-ul bannerului
  nucleului, dacă există, are întâietate. Cheia cache-ului de pagini nu se schimbă.
- **reCAPTCHA**: scripturile lui (Google și cel al temei) le scoate deja importul (dialectul `divi4`, `SchemaDivi4::scriptAruncat`);
  formularele au limitele și capcana CMS-ului.
- **Politica cookie**: ciorna (doar cookie-urile pe care le pune site-ul nou: sesiunea `PHPSESSID`, `cmplz_*`, Stripe pe pagina plății,
  `ax_sursa`, `bv_gclid`, `nl_cid`, `_ga`, `_ga_*`, `_gcl_au`, cu ce s-a scos și ce s-a adăugat față de azi) stă în afara repo-ului
  (are datele site-ului); pagina se schimbă la mutare, după aprobare.

**Poarta**: G-compat (`tools/dev/compat-browser.cjs`, „urmarire”: semnalele de acord înaintea primului tracker, al doilea `gtag` pe
marketing fără alt gtag.js, evenimentele după acord și niciunul cu „Respinge”), G-capturat (`tools/dev/test-capturat.php`: declarațiile
cu chei, `ax_urmarire_ev` doar cu trackere active și cerut de pagină, acordul Complianz pe server), G-wc-cos (partea 5: evenimentele pe
server, cu un tracker activ și fără).

## I. Descărcările și emailurile WooCommerce

**Deciziile proprietarului (decembrie 2026):** emailurile comenzilor sunt ale CMS-ului (șabloanele din Email-uri, în culorile site-ului,
editabile), ca emailurile contului de la pista L; fișierele de descărcat sunt un plugin general, „Descărcări”, pentru orice magazin al
CMS-ului (magazinul obișnuit și cel WooCommerce), cu fișierele încărcate la produs și accesul văzut la comandă.

**Descărcările**: pluginul `descarcari`, descris întreg în [PLUGINURI.md](PLUGINURI.md), „Descărcări”. Pe un site mutat de pe WooCommerce:
linkurile emailurilor trimise de WooCommerce (`/?download_file=…`, cu `uid` sau `email`) merg, ca și linkurile noi, semnate
(`/descarcare/<id>/<semnătura>`); accesul se dă după plată (`DupaPlata` → `comanda.platita`), ca WooCommerce (limita produsului ×
cantitatea, expirarea de la plată, permisă cât comanda e plătită sau finalizată); fișierele apar pe pagina de mulțumire, în comanda
din cont și la `/my-account/downloads/` (meniul contului, „Descărcări”); importul aduce fișierele din dosarul protejat al WooCommerce în
dosarul privat al site-ului, limitele produselor și setarea „cere contul”.

**Emailurile comenzii** (`OrderMailer`, `EmailAutomation`):

| Momentul | Emailul (Email-uri) | Ca WooCommerce |
|---|---|---|
| plata (Stripe, sau o comandă fără nimic de plătit) | „Comandă nouă” (`new_order`), cu caseta fișierelor; o singură dată (jurnalul emailurilor), după accesul la fișiere | „Comanda ta a fost primită” (`customer_processing_order`) |
| la fel, pentru administrator | același email, cu destinatarii din WooCommerce (`woocommerce_new_order_settings` → `recipient`, altfel adresa administratorului WordPress; importul îi scrie doar dacă lipsesc: `email_template_new_order_recipient_mode` = `client_admin`), fără linkurile de descărcare | „Comandă nouă” (`new_order`, la admin) |
| comanda doar cu produse virtuale și descărcabile | finalizată pe loc (`completed`, `wc-completed`, nota `sistem:finalizare`), fără al doilea email | finalizarea automată (`needs_processing`) |
| „Finalizată” din panou | „Comandă livrată/finalizată” (`delivered`), nu „Comandă expediată”; starea WooCommerce urmează starea din panou | „Comanda ta e finalizată” (`customer_completed_order`) |
| „Anulată” din panou | „Comandă anulată” (`cancelled`) | — (WooCommerce anunță doar adminul) |
| o rambursare (din panou, din contul Stripe prin webhook), întreagă sau parțială | „Comandă rambursată” (`refunded`, nou): suma de acum și totalul rambursat, la fiecare rambursare | „Comanda ta a fost rambursată” (`customer_refunded_order`) |
| accesul la fișiere venit după confirmare (de pildă din panou) | „Fișierele comenzii” (`downloads`, nou, doar cu pluginul `descarcari`; și „Trimite clientului emailul cu fișierele” din fișa comenzii) | — |

Datele unei linii (`order_item_meta`, de pildă data aleasă a unui atelier) apar după numele produsului, în toate emailurile comenzii.

**Poarta**: G-wc-cos (`tools/dev/test-magazin-wc.php`, partea 5: fișierul încărcat din panou, accesul după plată, emailul de
confirmare cu fișierul, pagina de mulțumire, linkul vechi și cel semnat, bucata cerută cu `Range`, ora unei descărcări, limita, semnătura greșită,
„Oprește” care rămâne după finalizare, fișa comenzii, finalizarea pe loc, contul, emailul rambursării), G-import-wc (`tools/dev/test-import-woocommerce.php`: limitele, setările,
fișierele protejate copiate o dată).

## L. Magazinul, partea 2: checkout-ul, comanda, contul

**Decizia proprietarului (decembrie 2026):** antetul, subsolul, stilul și toate celelalte pagini ale site-ului rămân exact ca pe site-ul
de azi; finalizarea comenzii, pagina de mulțumire de după comandă și paginile contului sunt **pagini noi, în forma paginilor CMS-ului**
(checkout-ul v3, contul v2, pagina de mulțumire), puse între antetul și subsolul capturate. Coșul rămâne cel din pista G, identic cu cel
de azi. Emailurile contului sunt ale CMS-ului (BrandedEmail). Pe site-ul capturat nu se pot captura oricum: checkout-ul cere un coș plin
(cu coșul gol, WooCommerce trimite la coș), comanda primită o comandă reală, paginile contului o logare.

**Captura și importul paginii de finalizare** (`woocommerce_checkout_page_id`): captura nu adaugă niciodată ceva în coș, deci pagina
răspunde 302 la coș. Lista capturii (`ListaAdrese::checkout`, din inventar: pagina de finalizare și pagina coșului, `woocommerce_cart_page_id`)
îi dă `spre` = adresa coșului; captura notează în `index.json` redirecționarea așteptată (`redirectionare_asteptata`: `spre`,
`potrivita`), cu un rând de informare, iar un alt răspuns decât 200 sau 302 la coș e ATENȚIE. Importul (`Plan::sariCheckout`), cu
`wp-compat.json` → `magazin_wc`, nu scrie pagina când captura ei e 302 la pagina coșului: o trece la cele neimportate, cu motivul („o face
pista L”), deci fără NU-ul dialectului („statusul 302”) și fără răspunsul înghețat sau cardul embed peste ruta `GET /checkout`. Ruta nu
cere nimic din captura paginii: doar documentul paginii contului (`pagina_cont`, cadrul de mai jos). Fără `magazin_wc`, sau cu alt
răspuns capturat (alt status, 302 în altă parte), pagina rămâne una de importat, ca înainte. Poarta: G-captura (serverul de probă trimite
finalizarea fără coș la coș) și G-wc-import (5b: planul capturat, cu și fără `magazin_wc`, și un 302 în altă parte).

**Cadrul** (`MagazinWc\Cadru`, `MagazinWc\RandareCont`, regiunea `wc:cont`): documentul capturat al paginii contului
(`pagina_cont`, `/my-account/`), cu regula publică pe tot conținutul paginii (`div.et-l--post > div.et_builder_inner_content`, exact bucata
conținutului, deci fără să treacă peste o margine a tăierii) și cu jetoanele `clase_body` și `titlu`. La o cerere, controllerul pregătește
pagina (șablonul din `views/magazin-wc/`, titlul, clasele corpului) și randatorul o pune în locul conținutului: titlul primește partea
de după numele paginii din titlul capturat („ – <site>”), corpul `woocommerce-checkout` în locul lui `woocommerce-account` la finalizare
(plus `woocommerce-order-received`, `woocommerce-order-pay`), endpointul contului (`woocommerce-orders`…) și `logged-in`. La dovadă
(importul) randatorul dă octeții capturați: se dovedește cadrul, nu conținutul (care e altul prin decizie). Stilul paginilor
(`views/magazin-wc/stil.php`, sub `.ax-wc`, inline: politica CSP permite stilurile inline) e cel al paginilor CMS-ului, în culoarea
principală a temei (`tema.json` → `culoare_principala`; la ateliere, portocaliul butoanelor site-ului) și cu fontul site-ului. Fără
JavaScript totul merge (formulare simple, PRG); `wc/v1/checkout.js` doar ajută (județul după țară, valorile păstrate la cupon, acordul
cu termenii, un singur clic). Regiunile vechi ale checkout-ului rezervate de pista A (`wc:checkout_*`, `wc:comanda_primita`,
`wc:comanda_plata`) au ieșit din catalog; documentul-șablon `sablon_comanda` rămâne în fundație, nefolosit.

**Finalizarea comenzii** (`GET /checkout`, `POST /api/wc/checkout`; `MagazinWc\Checkout`): pe coșul pistei G (aceleași linii, cupoane și
totaluri; coșul gol duce la coș). Câmpurile sunt cele ale checkout-ului de azi (prenumele, numele, firma și CUI-ul, țara, strada,
apartamentul, localitatea, județul, codul poștal, telefonul, emailul, notele), țara din lista ISO (`MagazinWc\Tari`, numele din ICU),
județul României din lista WooCommerce, al altei țări scris (în comandă, ca la import: numele județului, altfel „<regiune>, <cod>”).
Un client logat are formularul completat din contul lui (numele, telefonul, adresa de facturare, firma din ultima comandă). Formularele
au jetonul paginii (`Jeton::wp('checkout')`) și originea site-ului; plasările au o limită (20 în 15 minute pe adresă). Cuponul se aplică
și se scoate din rezumat. La plasare: coșul citit din nou (produsele, stocul gestionat, cupoanele cu contul clientului), restricțiile
cupoanelor față de client (adresele permise `wc_emailuri_json`, cu `*`; clienții permiși ai unui cupon din panou; limita pe client a
unui oaspete, după amprenta adresei) — un cupon care cade oprește plasarea, ca totalul să-l vadă clientul întâi; „Creează-mi un cont”
cu o adresă care are deja cont: oprit (se intră în cont). În tranzacție, sub lacăt pe rândurile cupoanelor și ale produselor, totul se
verifică din nou (două plasări simultane nu trec amândouă de o limită): cupoanele (`Cupon::valideaza` pe rândul blocat, apoi
restricțiile față de client) și stocul liber (stocul gestionat minus ce țin comenzile plasate aici încă neplătite din ultima oră și
cele plătite al căror stoc n-a scăzut încă: `Checkout::rezervat`, ca stocul ținut de WooCommerce); un refuz nu scrie nimic. Un cupon
unic (din panou sau al unei automatizări) primește `used_at`, ca la checkout-ul CMS-ului. O folosire a unui cupon contează la limite
(`Cupon::folosireActiva`) cât comanda ei nu e anulată, eșuată sau lăsată neplătită peste o oră. Comanda se scrie, în forma comenzilor importate (pista D):
`orders` (numărul din `OrderNumber`, cheia `wc_order_<13>`, `wc_status`, facturarea copiată și în livrare, `terms_accepted_at`),
`order_items` (prețul plătit acum, rândul înainte de reducere), `order_item_meta` (datele rândului, de pildă data aleasă a unui
atelier), `cupoane_folosiri` (cu amprenta adresei), adresa de facturare a contului. Apoi: coșul golit, comanda ținută minte în sesiune,
contul nou logat și emailul lui cu linkul de setare a parolei, contul nou în lista MailPoet (`Sincronizare::contCreat`, după
tranzacție), bifa newsletterului (`Sincronizare::optinCheckout`), sursa comenzii,
statisticile și punctul `comanda.plasata`. O comandă fără nimic de plătit (un cupon de 100%) e plătită pe loc (`processing`,
`paid`, metoda `fara_plata`, nota ei) și trece prin `DupaPlata`; una de plătit rămâne `pending_payment` (`stripe`, `wc-pending`) și
duce la plata comenzii.

**Comanda primită** (`GET /checkout/order-received/<n>/?key=…`): după cheie și număr (al comenzii sau id-ul WooCommerce al uneia
importate, ca adresele din emailurile vechi). Întreagă (emailul, totalul, produsele, adresa) doar pentru sesiunea care a plasat-o și
pentru contul ei; în alt browser doar numărul, data și starea (fără date personale). O cheie greșită: 404.

**Plata comenzii** (`GET /checkout/order-pay/<n>/?pay_for_order=true&key=…`): rezumatul și locul plății, pe care îl umple pista H
(`plata`: formularul Stripe încorporat, „H. Plata Stripe”); fără Stripe configurat, un mesaj. O comandă plătită sau care nu mai așteaptă plata duce la pagina ei de mulțumire. A unui
cont: doar contul ei (fără logare, la intrarea în cont; alt cont: 404). Una fără cont se poate plăti de oricine are linkul, dar
detaliile ei (adresa, emailul, produsele) le vede doar sesiunea care a plasat-o (în alt browser: numărul și suma).

**După plată** (`MagazinWc\DupaPlata::ruleaza`, contractul din „Rutele”): fiecare efect sub un lacăt pe comandă (`GET_LOCK`), o singură
dată, păzit de nota lui (`order_notes.autor` = `sistem:<efect>`, scrisă în aceeași tranzacție). Efectul pistei L: `stoc` (stocul
gestionat scade cu cantitatea comandată; la 0, produsul e epuizat). Pista I adaugă comanda plătită anunțată pluginurilor (`comanda.platita`:
accesul la fișiere), finalizarea pe loc a unei comenzi doar cu produse virtuale și descărcabile (`finalizare`) și emailul de confirmare
(„I. Descărcările și emailurile”).

**Contul** (`GET`/`POST /my-account/…`, `ContWcController`, `MagazinWc\Conturi`), la adresele WooCommerce, ca linkurile vechi să meargă:

| Adresa | Pagina |
|---|---|
| `/my-account/` fără logare | intrarea (emailul sau numele de utilizator WordPress, `users.wp_login`; parola WordPress, phpass sau `$wp$2y$`, trecută pe bcrypt la prima intrare) și, cu `?inregistrare`, contul nou (ca formularul CMS-ului: prenumele, numele, emailul, telefonul, parola; capcana pentru roboți); `?redirect=checkout` întoarce la finalizare |
| `/my-account/lost-password/` | „Ai uitat parola?” (același răspuns cu sau fără cont; emailul doar pentru cont) și, cu `?key=…&id=…`, parola nouă din link (`parole_setare`: doar amprenta jetonului; 24 de ore, 7 zile pentru contul nou din checkout; folosit o dată; celelalte sesiuni ale contului ies, adresa e dovedită) |
| `/my-account/` cu logare | panoul: numele, comenzile recente, scurtăturile |
| `/my-account/orders/`, `/orders/<n>/` | comenzile, câte 10 pe pagină (o pagină dincolo de ultima: 404) |
| `/my-account/view-order/<n>/` | o comandă a contului (numărul ei sau id-ul WooCommerce); a altui cont: 404 |
| `/my-account/edit-address/`, `/edit-address/billing/` | adresa de facturare (`user_addresses`, eticheta „Facturare”) |
| `/my-account/edit-account/` | numele, telefonul și parola (cu cea de acum; linkurile de setare a parolei încă nefolosite nu mai sunt bune, celelalte sesiuni ies); emailul nu se schimbă de aici |
| `/my-account/customer-logout/` | ieșirea: cu jetonul ei, direct; fără, o pagină de confirmare (ieșirea e un POST) |
| `/my-account/downloads/` | descărcările contului (pista I; doar cu pluginul `descarcari`, altfel 404) |
| alt endpoint (metodele de plată: nefolosite, decizia pistei H) | 404 |

Formularele contului au jetonul paginii și originea site-ului; intrarea (10 în 15 minute), „Ai uitat parola?” (5 pe oră), parola nouă
și schimbarea parolei au limite pe adresă. reCAPTCHA de pe formularele de azi nu mai e (formularele au limitele și capcana CMS-ului).
Verificarea parolei durează la fel cu cont, fără cont sau cu o parolă WordPress veche (o verificare bcrypt în plus).

**Setările**: `magazin_wc` primește `pagina_termeni` (`woocommerce_terms_page_id`) și `pagina_confidentialitate`
(`wp_page_for_privacy_policy`), citite de import (SursaWooCommerce::afisare); goale, linkurile lipsesc.

**Poarta**: G-wc-cos (`tools/dev/test-magazin-wc.php`, partea 3: finalizarea, comanda primită, plata, contul pe serverul de probă, cu
pagina contului în captura de probă); pe captura reală, regula se taie (o regiune, octeții capturați ai conținutului) și dovada
cadrului trece.

## K. Datele evenimentelor

**Deciziile proprietarului (decembrie 2026):** calendarul arată toate datele, și cele trecute; se cumpără doar datele care urmează
(ziua de azi a site-ului inclusă). Pe pagina produsului, deasupra butonului „Adaugă în coș”, lista „Selectează data” cu datele care
urmează (rândul gol din setări), aleasă deja când se vine din calendar (`?selected_date=`); fără date care urmează, nicio listă. Un
produs cu date nu se adaugă în coș fără o dată bună, pe niciun drum. Etichetele datelor din comandă rămân „Selected Date”, „Selected
Time”, „Date Note”, schimbabile din panou. Fără limită de locuri. Datele, panoul și participanții sunt pentru orice magazin al CMS-ului;
calendarul public și alegerea datei, doar cu `magazin_wc`. `calendar.js` e scris de noi (fără biblioteca de pe CDN), cu o împrospătare
ușoară a aspectului (site-uri/ateliere/ce-se-schimba.md, VC-K-*). Paginile de produs noi, din șablon, nu sunt ale acestei piste.

Pluginul `date_evenimente` (cere `catalog`; [PLUGINURI.md](PLUGINURI.md), „Date pentru evenimente”), codul în `App\Support\DateEvenimente`.

**Datele** (`produse_date`, migrarea `date_evenimente/0079`; `Date`): un rând pe dată a unui produs: ziua de început
(`data_inceput`), cea de sfârșit (`data_sfarsit`, doar pentru mai multe zile), orele (`ora_inceput`, `ora_sfarsit`, fără ele sau cu
`toata_ziua` = toată ziua), nota pentru client (cel mult 2000 de caractere), ordinea, `activ` (o dată ascunsă nu se arată și nu se
alege; comenzile ei rămân) și `wc_cheie` (ziua din WooCommerce a unei date importate: reimportul o găsește, `UNIQUE (product_id,
wc_cheie)`). Cel mult 200 de date pe produs. „Urmează” = `data_inceput` ≥ ziua de azi a site-ului (`Alegere::azi`, Europe/Bucharest).
O dată folosită de o comandă (cheia `_wcpc_data_id`) nu se șterge, doar se ascunde. Un produs cu măcar o dată (și ascunsă sau trecută)
se cumpără doar cu o dată care urmează și se arată: unul cu toate datele ascunse nu devine un produs fără dată (`Date::areDate`).

**Setarea** `date_evenimente` (`Setari`, JSON): `etichete` (`data`, `ora`, `nota`: perechile arătate ale liniei comenzii; nu încep cu
„_”, fără `<` `>`, cel mult 120 de caractere), `texte` (lista paginii produsului: `lista_eticheta`, `lista_gol`; fereastra calendarului:
`buton`, `alege_produs`, `alege_indiciu`, `eticheta_data`, `eticheta_ora`, `eticheta_pret`) și `categorii_wp` (id-ul categoriei site-ului →
id-ul termenului WordPress din care a venit, scris de import; o categorie fără el apare în calendar cu id-ul ei plus 1 000 000).

**Calendarul** (regiunile `wcpc:evenimente`, atributul `data-events` al `div.wc-products-calendar`, și `wcpc:categorii`, interiorul
`select.wcpc-category-filter`; `RandareCalendar`, cache `pagina`): JSON-ul pluginului WooCommerce al calendarului, aceleași chei în
aceeași ordine (`title`, `start`, `allDay`, `url`, `extendedProps` cu `product_id`, `product_url`, `image_url` (miniatura),
`date`, `date_label` („d-m-Y” sau „d-m-Y to d-m-Y”), `time_label` („HH:MM to HH:MM”), `schedule_label`, `price_label` (textul lui
`wc_price`), `all_day`, `is_multi_day`, `end_date`, `start_time`, `end_time`, `note`, `excerpt`, `category_ids`, `add_to_cart_url`
(adresa paginii calendarului cu `?add-to-cart=<wc_id>&selected_date=<zi>`), apoi `end` la mai multe zile), codat ca
`esc_attr( wp_json_encode() )` (`Regiuni::jsonAttrWp`: titlul trecut prin wptexturize, cu `&#038;`, nu se codează a doua oară).
Produsele: active, cu `wc_id` și cu măcar o dată arătată, de la cel mai nou (`created_at`, data postării WordPress); datele fiecăruia
în ordinea lor. Filtrul: categoriile produselor calendarului, după nume, în whitespace-ul pluginului; primul rând e cel capturat. Cu
pluginul oprit (sau fără tabel), `data-events="[]"` și doar primul rând al filtrului. La dovadă, randatorul folosește schema chiar dacă
pluginul nu e încă în licență, iar „azi” e ziua capturii (`ContextRegiune::azi`): `data-events` nu depinde de zi, lista paginii
produsului da. Configurația pluginului (`var wcpcCalendarConfig`) trece în `ax-date` (`SchemaDivi4::CONFIG`), biblioteca de pe CDN
e scoasă la import (`scripturi_aruncate`).

**`wcpc/v1/calendar.js`** (setul `calendar` al manifestului, `runtime_seturi`): citește `data-events` (doar text, `textContent`;
adresele doar de pe același site, `adresaSigura`; o poză sau un link străin se ignoră) și configurația din `ax-date`, și desenează luna:
6 săptămâni de la luni, azi marcat (`aria-current`), zilele trecute estompate, cel mult două etichete pe zi cu ora, apoi „+N încă”,
fereastra evenimentului (poza dacă `showImage`, titlul, zilele în română, „Program” (și când configurația spune „Pregram”), prețul,
nota dacă `showNote`, butonul spre pagina produsului cu data aleasă), deschisă la trecerea mouse-ului sau la clic (fixată, cu focusul pe
„×”; Esc o închide și întoarce focusul), o zi cu mai multe evenimente ca listă de alegere, navigarea între luni, filtrul. Pe telefon
(sub 768 px), zilele cu evenimente au numărul lor și deschid lista zilei jos pe ecran. Stilul (alb, negru, griuri, bleumarin
`#1f2a44`) e pus de modul (`<style id="ax-wcpc-stil">`, CSP-ul paginilor capturate are `style-src 'unsafe-inline'`) și acoperă și lista
datelor de pe pagina produsului. Fără `.wc-products-calendar` și fără `.wcpc-product-date-field`, nu face nimic; inclus de două ori,
o dată.

**Alegerea datei** (`Alegere`, doar cu `magazin_wc` și pluginul vizibil): lista din formularul produsului (regiunea
`wc:adauga_in_cos`, înaintea cantității): `div.wcpc-product-date-field` cu eticheta și `select name="wcpc_selected_date" required`,
opțiunile = id-urile datelor care urmează, cu eticheta în română; `?selected_date=` (ziua „Y-m-d” sau id-ul) o alege. Verificarea
(`Alegere::valideaza`) pe fiecare drum al adăugării: formularul fără JavaScript (`POST`, câmpul `wcpc_selected_date`), adresa
`?add-to-cart=<id>&selected_date=<zi>` (linkurile calendarului), API-ul scripturilor (`wcpc_selected_date` sau `selected_date`) și
`cos-plutitor.js` (trimite câmpul listei). Refuzul: mesajul WooCommerce în coș sau în panoul coșului („Te rog alege o dată pentru
„…”.”, „Data aleasă pentru „…” nu mai este disponibilă. Te rog alege altă dată.”, „Ne pare rău, „…” nu are acum nicio dată la care
să te poți înscrie.”). Rândul coșului ține id-ul datei (`data_id`; cheia rândului e din produs și id-ul datei, deci aceeași dată adună cantitatea și după ce
s-au schimbat nota, ora sau etichetele, iar alta face un rând nou) și perechile
arătate, refăcute la fiecare citire (`Cos::linii` → `Alegere::verificaRand`): o dată ascunsă, ștearsă, a altui produs sau trecută scoate
rândul, cu mesajul lui. La plasare, datele se citesc încă o dată sub lacăt (`SELECT … FOR UPDATE`, `Checkout::verificaSubLacat`); o
plasare refuzată care golește coșul arată mesajul în coș. Linia comenzii primește perechile arătate (`order_item_meta`: eticheta zilei
= ziua „Y-m-d”, a orei = „HH:MM to HH:MM”, a notei = nota) și cheile ascunse `_wcpc_data_id` (id-ul datei) și `_wcpc_data` (ziua). Pagina
de mulțumire, comanda din cont și emailurile arată perechile (fără cheile cu „_”; o valoare de cel mult 500 de caractere).

**Panoul** (`DateEvenimenteController`, rutele sub `/admin/products/`, deci și pentru administratorul magazinului):

| Adresa | Ce face |
|---|---|
| `/admin/products/evenimente` (meniul Produse → „Evenimente”) | datele care urmează și cele trecute (ultimele 200), cu participanții plătiți ai fiecăreia; setările etichetelor și ale listei |
| `/admin/products/evenimente/{id}` | participanții unei date: comanda, numele, emailul, telefonul, starea, locurile; cu `?toate=1` și comenzile neplătite sau anulate (marcate, nu se numără) |
| `/admin/products/evenimente/{id}/export` | aceeași listă în CSV (UTF-8 cu BOM, „;”; o valoare care începe cu `=`, `+`, `-`, `@` primește un apostrof) |
| `/admin/products/{id}/date` (butonul 📅 din Produse) | datele produsului: adăugare, schimbare, sus/jos, ascunde/arată, șterge (doar fără comenzi) |

Participanții unei date: liniile produsului cu `_wcpc_data_id` = id-ul datei sau, la comenzile importate (fără cheia ascunsă), cu
perechea „Selected Date” (sau eticheta din setări) = ziua datei; plătiți = `payment_status` `paid` și starea nu `cancelled`,
`refunded`, `failed`. În Comenzi, o comandă cu o dată aleasă are datele sub fiecare produs (`date_eveniment`, `items[].date`; celelalte
comenzi rămân cum erau, octet cu octet), iar produsele ei nu se modifică din fișă (`orderItemsSave` refuză, oricare ar fi starea
pluginului: data și participanții rămân ai comenzii). Formularele au jetonul panoului și originea site-ului.

**Pluginul oprit** (din licență): rutele panoului răspund 403, meniul și butonul 📅 lipsesc, lista paginii produsului nu mai e (produsele
se vând fără dată), calendarul are `data-events="[]"`; comenzile vechi își păstrează perechile (pagina de mulțumire, contul, emailurile)
și produsele lor tot nu se modifică din fișa comenzii.

**Importul** (pista D, `PlanWooCommerce::planificaDate`, `ScriereWooCommerce::scrieDate`): din meta produsului `_available_dates` (lista
serializată a zilelor „Y-m-d”, în ordinea pluginului) și `_available_date_details` (zi → `all_day` „0”/„1”, `duration_type`
„single”/„multi”, `end_date`, `start_time`, `end_time` „HH:MM”, `note`, toate texte). NU (nimic ghicit): altă formă decât o listă și un
tablou serializate, o zi care nu e „Y-m-d”, o zi de două ori, o zi fără detalii, alte chei sau valori decât acestea, „multi” cu sfârșitul
nu după început, o notă peste 2000 de caractere, peste 200 de zile; „single” își ignoră `end_date` (pluginul arată ziua de început).
Detaliile unei zile care nu e în listă: un avertisment, nu se importă. Datele trecute se importă și ele (calendarul le arată). Scrierea:
`INSERT … ON DUPLICATE KEY UPDATE` pe `(product_id, wc_cheie)`, fără să atingă `activ` (o dată ascunsă din panou rămâne ascunsă); o dată
importată care nu mai e în WooCommerce devine ascunsă (nu ștearsă); datele adăugate în panou (`wc_cheie` gol) rămân. Setarea: textele
din `wcpc_settings` (`dropdown_label`, `dropdown_placeholder`, `popup_*_text`; „Pregram” → „Program”) și `categorii_wp` din potrivirea
categoriilor. Comenzile vechi au doar perechile arătate (fără `_wcpc_data_id`): participanții lor se găsesc după zi.

**Poarta**: G-evenimente (`tools/dev/test-date-evenimente.php`, pe date inventate: modelul, randatorii și dovada lor pe o captură
scrisă independent, alegerea datei pe toate drumurile, coșul, comanda, emailul, contul, panoul, participanții, CSV-ul, pluginul oprit,
importul pe fixtura WooCommerce cu meta inventate; `CMS_DEV_CAPTURI_EVENIMENTE=<dosar>` face și capturile calendarului nou: luna și
fereastra pe calculator, luna și lista zilei pe telefon, lista paginii produsului) și G-compat (scenariul „calendar”, cu ceasul
browserului fixat). Grupul `tools/dev/porti.sh --wp=MAGAZIN-WC-K`.

**Ce rămâne de văzut pe captura reală**: markupul listei datelor de pe pagina produsului a pluginului de azi n-a putut fi capturat (toate
datele trecuseră), deci lista e a noastră (VC-K-04); formele „toată ziua” și „fără oră” nu apar în captură (dovada lor e pe captura de
probă); ordinea produselor din `data-events` e cea a datei postării WordPress (dovada importului o verifică pe captura reală).

## J. Automatizările: declanșatorii WooCommerce și importul celor MailPoet

**Deciziile proprietarului (decembrie 2026):** automatizările MailPoet vin în pluginul general `automatizari` ([PLUGINURI.md](PLUGINURI.md),
„Automatizări newsletter”), active dacă trec validarea. Emailurile lor trec în blocurile builderului, cu subsolul CMS-ului și linkul de
dezabonare (obligatoriu); antetul și subsolul MailPoet, cu linkurile lor, se scot; randarea MailPoet din export rămâne doar pentru
„vezi în browser” al trimiterilor vechi. Rulările în curs continuă de la pasul lor. Istoricul (rulările, trimiterile, deschiderile,
clicurile) vine întreg, deci „o singură dată pe abonat” rămâne adevărat. Emailurile `automation` pleacă doar abonaților activi; cele
`automation_transactional`, oricărui cumpărător, ca emailuri de serviciu. Fără coș abandonat. Expeditorul e cel al site-ului. Importul nu
schimbă starea niciunui abonat.

**Declanșatorii** (pe un site cu `wp-compat.json` → `mailpoet`):

| MailPoet | Motorul | Calea |
|---|---|---|
| `mailpoet:someone-subscribes` (`segment_ids`) | „Abonat nou (confirmat)”, setarea `liste` (oricare dintre ele; goală = orice listă) | doar punctul `abonare.confirmata` (o listă nouă a unui abonat activ: formularul, confirmarea, administrarea, bifa din checkout; `Declansatoare::laAbonareLista`): o rulare pe listă, lista în context; evenimentul newsletterului (`newsletter.abonare_confirmata`) nu, deci nicio pornire dublă. Pe celelalte site-uri, invers |
| `mailpoet:wp-user-registered` (fără roluri) | „Cont nou creat” | `cont.creat`: contul nou din finalizarea comenzii (`MagazinWc\Checkout`, după bifa abonării) și din `/my-account/?inregistrare` (`ContWcController`) |
| `woocommerce:buys-a-product` (`to` = `wc-completed`, `product_ids`) | „Comanda e livrată”, cu produsele (id-urile CMS după `products.wc_id`) | `comanda.status` → `completed`: finalizarea din panou și finalizarea pe loc a unei comenzi doar cu produse virtuale și descărcabile (`DupaPlata`, pista I) |

**Emailul după cumpărare** (`automation_transactional`): pasul „Trimite email” bifat „email după cumpărare” (`serviciu` în setările
pasului; doar într-un flux pornit de o comandă, `Catalog::DECLANSATOARE_EMAIL_SERVICIU`, și doar imediat după declanșator sau după alte
emailuri de serviciu, `Flux::problemePornire`). Un astfel de flux primește orice cumpărător (`Rulari::intraCumparator`; abonatul, dacă
există, se leagă), emailul de serviciu pleacă cu subsolul de serviciu („Primești acest email pentru că ai cumpărat de pe …” și „Nu mai
trimite”, oprirea acestui fel de email pentru adresă), iar următorul email de marketing al aceluiași flux pleacă doar unui abonat activ
(altfel rularea iese, `neabonat`).

**Acordul la fiecare email** (`Motor::pasEmail`): un email de marketing pleacă doar unui abonat activ (`neabonat`) care e încă pe lista
care a pornit rularea (`dezabonat_lista`); altfel rularea iese, cu motivul în statistici. Fără urmărire (pixel, linkuri rescrise) pentru
cine a refuzat-o și, cu nivelul MailPoet „basic” (`mailpoet_nivel_urmarire`), pentru nimeni (`NewsletterService::faraUrmarireMailPoet`).

**Ritmul**: înaintea fiecărui email (de marketing sau de serviciu), un jeton din `RitmTrimitere` (limita de trimitere importată din
MailPoet). Fără jeton, rularea rămâne scadentă, trecerea cronului se oprește, iar rularea pleacă la o trecere următoare, de la același pas.

**Importul** (`ImportWordPress\MailPoet\PlanAutomatizari`, `EmailMailPoet`, `ScriereAutomatizari`; în planul newsletterului, afară de
`--fara-automatizari`):

- fluxurile: ultima versiune; pașii `core:delay` (minute, ore, zile, săptămâni) și `mailpoet:send-email`, cu cheile din id-urile
  MailPoet (`mp<id>`); `mailpoet:run-once-per-subscriber` → reintrarea oprită; starea `active` → activă (prin `Flux::schimbaStarea`, deci
  cu aceeași validare ca din editor), `deactivating` → oprită (avertisment), altfel ciornă. Un flux oprit sau editat pe site rămâne cum e;
- emailurile (folosite de un flux, sau cu trimiteri): blocurile MailPoet → blocurile builderului (text, titlu, imagine, buton, linie,
  spațiu, rețele, coloane), fără antet și subsol MailPoet și fără codurile linkurilor abonamentului; hash-ul și randarea MailPoet (din
  export, altfel din coadă) în `mailpoet_hash`, `mailpoet_html`, `mailpoet_text`;
- rulările: terminate, eșuate, anulate și în curs (la pasul lor, cu ora din Action Scheduler), cu abonatul, lista sau comanda (după
  `orders.wc_id`), cheia „o singură dată” (adresa) și jurnalul pașilor;
- trimiterile vechi (`automatizari_trimiteri`) din cozi, cu deschiderile și clicurile din statisticile MailPoet; fiecare coadă primește
  emailul și trimiterea ei (`newsletter_mailpoet_cozi.email_automatizare_id`, `trimitere_automatizare_id`);
- a doua aplicare: aceleași rânduri (amprentele `automatizare`, `email_automatizare`, `rulare_automatizare`); o rulare mișcată pe site
  rămâne cum e; un flux sau un email editat pe site e conflict: importul se oprește, afară de `--suprascrie`.

NU, numite în plan (importul nu începe): emailurile de tipuri vechi (welcome, automatic, notification, re_engagement: linkurile lor n-ar
mai merge), emailurile editorului nou (`wp_post_id`, `email_wp_post_id` al pasului), filtrele pașilor, `core:if-else`, declanșatorii și
pașii necunoscuți, un argument necunoscut al unui declanșator sau pas (`PlanAutomatizari::ARGUMENTE`; la `send-email`, în afară de
`email_id` și `name`, sunt copia câmpurilor emailului), rolurile declanșatorului „cont nou”, altă stare a comenzii decât `wc-completed`,
un declanșator „cumpără un produs” fără produse sau cu altceva decât id-uri în `product_ids` (în motor, fără produse ar porni la orice
comandă, iar emailul de serviciu ar pleca oricărui cumpărător), `segment_ids` cu altceva decât id-uri (gol = orice listă, ca la MailPoet),
mai mult de 50 de liste sau produse (cât citește motorul), o așteptare care nu e un număr întreg, emailul tranzacțional care nu stă
imediat după declanșatorul unei comenzi, o rulare în curs la un pas care nu e în versiunea curentă a fluxului (motorul ar scoate-o fără
emailul ei; se termină sau se anulează întâi în MailPoet), blocurile `coupon` și cele necunoscute, codurile scurte necunoscute (altele
decât linkurile abonamentului), un link sau un buton cu o adresă care nu e http(s), mailto, tel sau o cale a site-ului (fără schemă,
`//gazdă`, `javascript:`, `[postLink]`…; gol și „#” rămân fără destinație), produsele declanșatorului care nu sunt pe site (sau în
importul magazinului), un declanșator al cărui plugin nu e în licență, pluginul `automatizari` lipsă.

**Linkurile vechi** (`MailPoetCompat\Urmarire`, `Arhiva`): clicurile și deschiderile din cozile vechi ale emailurilor de automatizare se
numără pe trimiterea cozii, deci în statisticile automatizării; „vezi în browser” (`view_in_browser`) găsește emailul automatizării după
id-ul și hash-ul MailPoet și arată randarea MailPoet cu linkurile cozii (fără ea, emailul din builder); dezabonarea din coada unui email
de automatizare își notează emailul (`newsletter_dezabonari.email_automatizare_id`).

**Poarta**: `tools/dev/porti.sh --wp=MAGAZIN-WC-J` (G-rute G-mig G-verif G-automatizari G-limita-smtp G-mp-import G-wp G-mailpoet-compat
G-wc-cos G-plug G-cmp G-smoke G-seo G-php): G-automatizari, partea W (`tools/dev/lib/test-automatizari-wc.php`: „Abonat nou” prin routerul
MailPoet, o singură cale, orice listă; lista părăsită; „Cont nou” din checkout; emailul după cumpărare cu un produs virtual și
descărcabil; ritmul; nivelul „basic”); G-mp-import, partea J (`tools/dev/test-import-mailpoet.php`, pe fixtura inventată
`tools/dev/fixturi-wp/mailpoet.sql` și `mailpoet-export.json`); G-mailpoet-compat, partea J din runda 2 (cozile automatizărilor). Pe
exportul real, planul (`scripts/importa-wordpress.php --plan`) se rulează în afara repo-ului, înainte de comutare.

## M. Exportul de pe găzduirea veche, oglinda și comenzile venite după mutare

**Deciziile proprietarului (8 decembrie 2026):** datele vin printr-un EXPORT de pe găzduirea veche (adoptarea pe același cont nu merge
acolo: `proc_open` e oprit, `wp db query` și `mysql` cu parola din wp-config.php sunt refuzate; merge doar `wp eval-file` cu `$wpdb`),
restaurat la noi ca o OGLINDĂ WordPress; exportatorul e un singur fișier rulat de proprietar, doar cu tabelele și opțiunile din lista
albă (niciodată toată baza); fișierele vin cu rsync dintr-o listă (se reia), cu un tar împărțit ca rezervă; hash-urile parolelor
clienților vin (își păstrează parola; VC-L-04), doar în exportul întreg, niciodată prin chat sau repo; repetiția e pe copia de staging,
cu datele personale anonimizate (`--anonimizeaza`); exportul final, în noaptea comutării, cu WordPress în mentenanță (`.maintenance`)
câteva minute; comutarea e o schimbare DNS a proprietarului, iar revenirea DNS-ul înapoi. Comenzile noi NU se exportă înapoi în
WooCommerce: primele 48 de ore, lista comenzilor arată ce a venit pe site-ul nou (decizia 7). Pașii proprietarului: [DEPLOY.md](DEPLOY.md),
„Mutarea de pe altă găzduire”.

**Revizuit (9 decembrie 2026):** site-ul `ateliere` stă pe același cont de găzduire cu platforma, deci se adoptă pe drumul obișnuit
(`deploy/adopta-wp.sh` fără `--din-export`; [DEPLOY.md](DEPLOY.md), „Adoptarea unui site WordPress”): baza WordPress se citește direct,
fără export și fără oglindă. Din exportator îi trebuie cel mult `mailpoet-export.json`, făcut cu `doar_mailpoet` (mai jos; DEPLOY.md,
„Exportul MailPoet pe același cont”). Pista M rămâne drumul unui site de pe altă găzduire.

**Exportatorul** (`deploy/gazda-veche/exporta.php`, `wp eval-file exporta.php iesire=<dosar> [mentenanta=porneste] [piesa_kb=<n>]
[fara_fisiere]`, sau `iesire=<dosar> doar_mailpoet`; argumentele poziționale, fiindcă WP-CLI nu primește alte opțiuni la
eval-file): scris pentru PHP-ul găzduirii vechi
(7.4 sau mai nou; poarta refuză orice construcție PHP 8), fără spațiu de nume, `declare`, `__FILE__` sau `__DIR__` (WP-CLI rulează
fișierul cu eval), doar cu `$wpdb` și câteva funcții WordPress (`get_permalink`, `get_term_link`, `home_url`, `wc_get_page_id`, MailPoet).
Refuză un dosar de ieșire sub docroot (rădăcina WordPress și orice dosar de deasupra ei cu nume de docroot: `public_html`, `www`,
`htdocs`…) și unul străin (care nu e gol și n-are `stare.json`); dosarul 0700, fișierele 0600, fiecare scris atomic. Într-o singură
imagine a bazei (`START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT`, cu rezerva fără `READ ONLY`; manifestul spune dacă a avut-o):

| Ce | Unde | Cum |
|---|---|---|
| tabelele din lista albă `TABELE` (46: nucleul, HPOS și restul WooCommerce citit de pista D, MailPoet 5.45.2, `actionscheduler_actions`) | `sql/<tabel>.0000.sql.gz` (`SHOW CREATE TABLE`), `sql/<tabel>.<n>.sql.gz` | un INSERT pe rând, valorile ca NULL, numere (doar coloanele numerice) sau `X'<HEXA>'`; în ordinea cheii primare (paginat pe cheie, deci reluabil), cel mult `piesa_kb` (implicit 32 MB, cel mult 64 MB: restaurarea nu primește bucăți mai mari) necomprimat pe bucată; hash-ul conținutului fiecărei bucăți în manifest |
| `<prefix>options` | doar `OPTIUNI` (cele citite de importatori) și `theme_mods_<tema activă>` | fără cheile secrete dinăuntru (`CHEI_SECRETE`: licențe, chei API, parole, jetoane, după sfârșitul numelui, deci și camelCase cu prefix: `openAiKey`, `googleMapsApiKey`, `stripeSecretKey`), în valorile serializate sau JSON, la orice adâncime (și într-un șir serializat sau JSON din valoare); o valoare fără ele rămâne octet cu octet; una care nu se poate desface (serializarea stricată, obiecte, un JSON stricat cu o cheie secretă) iese GOALĂ, numărată la problemele manifestului |
| `<prefix>usermeta` | doar `first_name`, `last_name`, `<prefix>capabilities`, `_stripe_customer_id` (și cu prefix), `billing_*`, `shipping_*` | fără `session_tokens` și restul |
| `<prefix>mailpoet_settings` | doar ramurile `SETARI_MAILPOET` (de exemplu `mta` doar cu `frequency`) | fără serviciul de trimitere, SMTP-ul, cheia MailPoet |
| coloanele golite | `users.user_activation_key`, `wc_download_log.user_ip_address` (VC-MAG-06) | NULL sau șirul gol |
| rândurile Action Scheduler | doar `hook = 'mailpoet/automation/step'` (pașii programați ai automatizărilor, citiți de pista J) | |
| `mailpoet-export.json` | formatul `andaxi-mailpoet-export/1` al importului (pista E) | randarea fiecărui email standard și al automatizărilor cu randatorul MailPoet al instalării (`ContainerWrapper` → `NewslettersRepository`, `Renderer`), partajarea (`ShareVisibility::canShare`, `Url::getPublicShareIdentifier`) și emailul de confirmare din editor; ce nu se poate randa lipsește, iar planul importului spune NU unde îi trebuie |
| `adrese.json` | lista capturii (`{"format": "andaxi-adrese/1", "adrese": [{"fel", "cale"}]}`, felurile `ListaAdrese::FELURI`, plus `tip` și `wp_id`; aceeași formă o cere și comparația HTTP, N1) | făcută de WordPress: prima pagină, paginile (cu cardul embed), articolele, produsele și proiectele publicate fără parolă, categoriile și etichetele cu postări (și ale produselor), paginile WooCommerce (magazinul, coșul, checkout-ul, contul), 404-ul, căutarea, robots, sitemap-urile, fluxurile; `captureaza-wordpress.php --lista=` o primește |
| `fisiere.tsv`, `fisiere.lista` | cale, mărime, sha256 / doar căile (pentru `rsync --files-from=`) | tot ce e sub rădăcina WordPress, în ordinea parcurgerii (reluabil), fără `wp-config*.php` (în afara lui `wp-config-sample.php`), `.maintenance`, `.env`, `.htpasswd`, cheile private (`*.pem`, `*.key`, `id_rsa`…), copiile bazei și jurnalele (`*.sql*`, `*.log`, `debug.log`, `error_log`, `*.wpress`, `*.bak`), arhivele din afara `uploads/`, dosarele copiilor de siguranță, jurnalelor și cache-ului (`EXCLUSE_DOSARE`), `.git`, legăturile simbolice (numărate); `.htaccess`, codul, temele, pluginurile și `uploads/` (cu `woocommerce_uploads/`) intră |
| `manifest.json` | fără date personale | formatul, prefixul, WP_HOME, WP_SITEURL, WP_CONTENT_DIR, UPLOADS, versiunile, imaginea, mentenanța, pe tabel rândurile, coloanele, cheia, `CHECKSUM TABLE` și numărul rândurilor la început și la sfârșit (`schimbat`), bucățile cu sha256; sha256-ul fiecărei părți; listele albe; problemele (un tabel schimbat în timpul exportului, valorile opțiunilor ieșite goale, emailurile MailPoet fără randare) |

`doar_mailpoet` (adoptarea pe același cont, unde importul citește baza direct): numai `mailpoet-export.json`, cu aceleași randări ca al
exportului întreg, într-un dosar nou sau gol (ori unul doar cu fișierul unei rulări de dinainte, înlocuit), cu aceleași refuzuri ale
docroot-ului și aceleași drepturi; nicio tabelă, nicio listă, niciun `stare.json` sau `manifest.json`, deci niciun hash de parolă și nicio
adresă. Se dă doar cu `iesire=` (cu `mentenanta`, `piesa_kb` sau `fara_fisiere`: codul 2); fără MailPoet pornit: NU, codul 1, cu motivul.
Opțiunea `woocommerce_permalinks` (bazele adreselor produselor și ale categoriilor, citite de lista capturii) e în `OPTIUNI`.

O rulare oprită (SSH-ul căzut, procesul omorât) se reia cu aceeași comandă: `stare.json` ține bucățile terminate (cu cheia ultimului
rând) și lista fișierelor până la ultima cale scrisă; ce era la jumătate se scrie din nou. Un export terminat nu se scrie peste.
`mentenanta=porneste` scrie `.maintenance` cu `$upgrading` peste 12 ore (WordPress arată pagina de mentenanță cât `time() - $upgrading <
600`), cu semnul exportului; `mentenanta=opreste` o scoate doar pe aceea (una a unei actualizări WordPress rămâne). Ultimul rând:
`GATA: … sha256 manifest.json: <sha256>`, ancora restaurării.

**Restaurarea** (`tools/migrare-wordpress/restaureaza-export-wp.php --export=<dosar> --sha-manifest=<sha256> --oglinda=<dosar> --baza=<nume>
--utilizator=<u> [--gazda=] [--privat=] [--anonimizeaza] [--fara-fisiere] [--curata-oglinda] --plan|--aplica`; clasele
`App\Support\ImportWordPress\Oglinda\…` din `tools/migrare-wordpress/oglinda/`, rulate din clona repo-ului: trimit DDL doar în baza
oglinzii, deci stau în afara codului de pe site-uri pe care îl păzește `tools/dev/verifica-migrari.php`, ca încărcarea copiei de verificare):
site-ul vechi poate fi compromis, deci exportul e de neîncredere. `Restaurare::manifest` verifică lanțul (sha256-ul manifestului dat,
apoi al fiecărei bucăți și părți), tabelele doar din `Restaurare::TABELE` (aceeași listă ca a exportatorului; poarta le compară), cu
numele `<prefix><tabel>`, cheia din coloanele tabelului, bucățile de cel mult 64 MB necomprimat (`PIESA_MAXIMA`: limita decomprimării). `CititorSql` desface fiecare `CREATE TABLE` pe o gramatică închisă (tipurile din `TIPURI`, setul de caractere,
colația, NULL, DEFAULT cu un literal sau CURRENT_TIMESTAMP, ON UPDATE CURRENT_TIMESTAMP, AUTO_INCREMENT, cheile PRIMARY/UNIQUE/KEY/
FULLTEXT, ENGINE InnoDB/MyISAM/Aria, ROW_FORMAT; forma `CHECK (json_valid(…))` a MariaDB lăsată deoparte) și îl SCRIE DIN NOU
(`ddl()`), fără comentarii: o coloană calculată, o cheie străină, `DATA DIRECTORY`, `CONNECTION`, `UNION`, partițiile, un comentariu
`/*!…*/`, o a doua instrucțiune sau `CREATE … SELECT` sunt refuzate; o colație MySQL 8 (`utf8mb4_0900_*`) pe un server fără ea devine
`utf8mb4_unicode_520_ci`. Un rând e exact `INSERT INTO <tabel> (<coloanele exportului>) VALUES (<valori>);`, antetul comparat octet cu
octet, fiecare valoare NULL, un număr sau `X'…'` (cu litere mari, număr par de cifre); conexiunea trimite o singură instrucțiune pe
cerere. Baza oglinzii trebuie să fie doar a ei (un tabel care nu e `<prefix><tabel din listă>` e NU). După încărcare, fiecare tabel
se recitește din oglindă în ordinea cheii: numărul rândurilor și hash-ul conținutului fiecărei bucăți = manifestul (altfel NU);
`CHECKSUM TABLE` = cel de la export pe tabelele copiate întregi (un server de altă versiune îl poate calcula altfel: spus, nu NU).
Fișierele oglinzii (aduse cu rsync) = `fisiere.tsv`: fiecare există, fără legături simbolice pe drum, cu mărimea și sha256-ul lui; în
`wp-content/uploads/` și verificările lui `Media` (cel mult 200 MB, fără cod PHP: `Media::motivPhp`); un fișier în plus e NU, afară de
`--curata-oglinda` (după un export nou în aceeași oglindă: șters la `--aplica`, doar numărat la plan).
`wp-config.php` sintetic (0600): doar baza oglinzii (un socket ca `localhost:/cale`), prefixul și WP_HOME, WP_SITEURL, UPLOADS ale
site-ului vechi; fără sări; nimic nu-l rulează (oglinda stă în afara oricărui docroot: restaurarea refuză altfel). `mailpoet-export.json`
în `privat/` al site-ului (0600), unde îl ia importul. `--anonimizeaza` (`Oglinda\Anonimizare`, după verificare): emailurile
(`c<12 hexa>@exemplu.invalid`, după forma lor fără majuscule), numele, telefoanele, adresele, IP-urile, jetoanele, cheile comenzilor,
clienții Stripe și hash-urile parolelor (bcrypt-ul unei parole aleatoare) devin valori inventate cu un HMAC al rulării, aceeași valoare
veche → aceeași nouă în toate tabelele (contul și comenzile lui, abonatul și clientul), și emailurile din textele rămase (valorile
serializate refăcute); la fel jetonul de dezabonare MailPoet, câmpurile abonatului (`mailpoet_subscriber_custom_field`), orice alt meta
`_billing_…`/`_shipping_…` al unui plugin de facturare (CNP, CUI; afară de țară, județ, metodă și sume), emailurile din meta-urile
produselor comandate (participanții) și din jurnalele automatizărilor, cererile de date personale (`user_request`). Semnul oglinzii
(`.andaxi-oglinda.json`, cerut de adoptare) se șterge înainte de încărcare și se scrie doar la sfârșitul unei restaurări reușite, deci
una oprită la jumătate (încărcată pe jumătate sau încă neanonimizată) nu poate trece drept exportul final. După restaurare, captura și
importul rulează neschimbate cu `--wp=<oglinda>`.

**Comenzile venite după mutare** (decizia 7; `App\Support\MagazinWc\ComenziDupaMutare`): pe un site `magazin_wc`, 48 de ore de la mutare
(ultimul import WordPress aplicat: cea mai nouă `import_amprente.scris_la`, scrisă din nou de fiecare `--aplica`), Admin → Comenzi arată
deasupra câte comenzi ale site-ului (fără `wc_id`) au venit de atunci, cu „Vezi lista” (`/admin/orders?dupa_mutare=1`) și „Descarcă CSV”
(`/admin/orders/export?dupa_mutare=1`, CSV-ul obișnuit al comenzilor). Pe orice alt site filtrul nu potrivește nimic și mesajul lipsește.
La o revenire pe WordPress, proprietarul le reintroduce de mână din CSV ([DEPLOY.md](DEPLOY.md), „Revenirea pe găzduirea veche”).

**Adoptarea din oglindă** (`deploy/adopta-wp.sh … --din-export=<oglinda> --sha-export=<sha256 al manifest.json>
--adresa-verificare=<adresa>`; capul lui `deploy/lib/adopta-wp.php`): fazele adoptării obișnuite, cu sursa = oglinda și fără să atingă
găzduirea veche. Verificările cer semnul oglinzii (`.andaxi-oglinda.json`, scris de restaurare) cu sha256-ul manifestului exportului
FINAL (`--sha-export`; o oglindă anonimizată sau a altui export e NU), fișierele WordPress în ea, oglinda în afara oricărui docroot și
un `public_html` al site-ului pe găzduirea noastră care nu e WordPress (gol sau pagina pusă de găzduire). Adresa publică (`--url`,
implicit `https://<d>`) rămâne cea a site-ului (APP_URL, importul), dar până la schimbarea DNS duce la găzduirea veche, deci nu se cere
niciodată: fiecare cerere a adoptării (sonda web, verificarea, deschiderea) merge la `--adresa-verificare`, adresa la care găzduirea
noastră servește `public_html` înainte de DNS (domeniul temporar Hostinger, `https://<nume>.hostingersite.com`; adresa publică însăși,
varianta ei cu sau fără `www` și ea pe alt port sunt refuzate, fiindcă DNS-ul lor duce la găzduirea veche; sonda web pusă o clipă în
`public_html` și cerută acolo arată că e chiar acel dosar, deci `--fara-sonda-web` e refuzat); o redirecționare spre adresa publică se
urmează tot pe adresa de verificare (`Http::$doarOrigine` în `deploy/lib/deploy.php`), spre altă gazdă deloc. Faza `copie` nu copiază
WordPress-ul (e neatins pe găzduirea veche; sursa e exportul): ține minte oglinda în `site/deploy/copii/<data>-din-export/sursa.json`.
La comutare, ce era în `public_html` trece neatins în `public_html.vechi`, iar fișierele de verificare a domeniului și `.well-known/` vin
din oglindă. Pasul 11 (`--paritate-ok=`, pista N) e același. Comutarea pentru vizitatori e schimbarea DNS a proprietarului, iar
revenirea DNS-ul înapoi: `deploy/revino.sh` nu pune nimic la loc în acest mod (planul spune pașii: DNS-ul, `mentenanta=opreste` pe
găzduirea veche, comenzile venite după mutare; `--aplica` refuză, cod 1); oprită înainte de comutare, șterge doar `public_html.nou`.

**Poarta**: **G-export-wp** (`tools/dev/test-export-wp.php`; exportatorul rulat ca `wp eval-file` de `tools/dev/lib/exporta-proba.php`,
cu un `$wpdb` peste PDO și un MailPoet de probă cu forma API-ului folosit, `tools/dev/lib/exporta-proba-mailpoet.php`), pe WordPress-ul de
probă cu fixturile `woocommerce.sql` și `mailpoet.sql` și secrete plantate: refuzurile, drepturile, PHP-ul găzduirii, reluarea (oprit
după o bucată, apoi în mijlocul alteia: aceleași bucăți ca exportul neoprit), secretele absente (și în hexa), lista albă = ce citesc
importatorii (static: fiecare `->t('…')`, `areTabel`, `numar`, `optiune`, `$o`, `setare` din `src/Support/ImportWordPress`, cu locurile
calculate știute; dinamic: planul întreg, cu o conexiune care înregistrează fiecare tabel, opțiune și meta a contului citite), restaurarea
(lanțul, `CHECKSUM TABLE` la fel dus-întors pe fiecare tabel copiat întreg, wp-config.php, privat/), planul importului și al
newsletter-ului din oglindă = din WordPress, cititorul strict (încărcături plantate), refuzurile restaurării, `--anonimizeaza`,
mentenanța, `adrese.json` (primit și de comparația HTTP, N1: `ParitateHttp::citesteAdrese`, fără nicio adresă refuzată de
`AdreseSigure`), wp-config.php-ul oglinzii citit ca la N3, comenzile venite după mutare; **G-deploy-wp** (`tools/dev/test-deploy-wp.php`,
secțiunea 5): adoptarea din export cap-coadă pe două găzduiri simulate (exportul final cu mentenanța, aducerea fișierelor, restaurarea,
raportul de paritate al pasului 11 făcut de `raport.cjs`, refuzurile, `--aplica` până la deschidere la adresa de verificare, niciun rând
în jurnalul serverului găzduirii vechi, WordPress-ul și oglinda neatinse, `revino.sh` doar cu pașii DNS). Grupul: `tools/dev/porti.sh
--wp=MAGAZIN-WC-M` (G-rute G-export-wp G-wp G-wc-import G-mp-import G-captura G-deploy-wp G-php).

**Ce rămâne de văzut pe găzduirea veche** (la repetiția pe staging): API-ul MailPoet al versiunii instalate (numele claselor folosite
mai sus sunt ale lui MailPoet 5; o randare care lipsește se vede ca NU în planul importului), WP-CLI în mentenanță (dacă `wp eval-file`
refuză să ruleze cu `.maintenance`, `rm .maintenance` de mână) și dimensiunea exportului.

## N. Comparația site vechi – site nou (pista N)

Mutarea se dovedește automat, în patru părți, înainte de comutare (și N1 o dată după): proprietarul rulează pe server **N1**
(HTTP și SEO) și **N3** (datele), noi rulăm **N2** (vizual) și **N4** (coșul și finalizarea, doar pe site-ul nou) pe copia de
verificare sau pe o oglindă locală făcută din exportul anonimizat (decizia 8 a proprietarului). Site-ul vechi, live, se citește
doar ca un vizitator: fără coș, fără formulare, fără logare, fără trackere (decizia 9). Rapoartele stau în afara repo-ului (fiecare
unealtă refuză o ieșire în el); configurația site-ului stă în `site-uri/ateliere/privat/paritate.json` (git-ignorat, pe server în
`site/privat/`), cu forma în `site-uri/ateliere/paritate.exemplu.json` (valori inventate). Pașii proprietarului, cu comenzile:
[DEPLOY.md](DEPLOY.md), „Comparația site vechi – site nou (pista N)”.

**Regula adreselor** (`tools/verificare/lib/adrese-sigure.php`, `AdreseSigure::refuz`), una pentru N1 și pentru
`tools/verificare/amprenta-site.php`: o interogare doar cu cheile `s`, `paged`, `orderby`, `et_blog`, `p`, `page_id` (fiecare cu forma
valorii ei; orice altă cheie, deci `add-to-cart`, `wc-ajax`, `wc-api`, `download_file`, routerul MailPoet, `rest_route`, `utm_*`, face
adresa refuzată), niciodată administrarea, logarea, `wp-json`, `xmlrpc`, `wp-cron`, API-ul WooCommerce, descărcările protejate
(`woocommerce_uploads`), MailPoet, un fișier `.php` (afară de `/index.php`), segmentele `add-to-cart`, ieșirea din cont, comanda primită,
plata unei comenzi, și nicio sub-pagină a contului, a coșului sau a finalizării (paginile însele da; cele ale site-ului, în plus față de
cele în engleză și în româna WooCommerce, din `http.pagini_wc`). Calea se compară decodată și cu litere mici; o adresă codată de două ori
e refuzată, la fel una care decodată are „//” (`/%2Fwp-admin/`: nginx unește barele) sau „;” (`/x/..;/wp-admin/`). Amprenta paginilor folosește aceeași regulă pe linkurile primei pagini și pe hărțile site-ului (era nesigură pe un WordPress
live: urma și `?add-to-cart=`, routerul MailPoet, descărcările); singura excepție a ei e adresa veche a unei categorii a codului comun,
`/magazin?category=`, pe care o face ea.

**N1, `tools/verificare/paritate-http.php`** (capul lui `lib/paritate-http.php`): lista adreselor din captura verificată
(`DosarCapturi::deschideVerificat`, cu sha256-ul lui `raport-captura.json`) și din `adrese.json` al exportului (pista M: lista capturii
plus produsele, categoriile de produse și paginile WooCommerce, în forma ei: formatul `andaxi-adrese/1`, felurile capturii, un produs
`postare` cu `tip` „product”; un alt fel sau alt format e refuzat, cod 2). Site-ul vechi se citește din captură; doar golurile ei se cer de pe
live: doar GET, fără cookie-uri, fără redirecționări urmate, cel mult o cerere pe secundă (fără opțiune care s-o micșoreze), în buget
(`--buget`, implicit 200; la buget atins „PARȚIAL”). Site-ul nou (copia de verificare cu parola porții, oglinda locală sau, după comutare,
domeniul cu `--buget=0`) se cere la fel. Pe fiecare adresă: codul, `Location` (un salt), `Cache-Control`, numele cookie-urilor, felul,
titlul, descrierea, robots (și `X-Robots-Tag`), canonical, `og:*`, JSON-LD (tipurile și amprenta), H1 și amprenta textului vizibil, cu
adresele ambelor gazde `{GAZDA}`. Diferențele declarate (`http.declarate`: calea, câmpul, motivul) sunt deoparte. Scrie
`paritate-http.json`, `paritate-http.txt` și **dovezile P2-http** (`dovezi-p2-http.json`, forma lui `raport.cjs --dovezi=`: pe fiecare
regulă din `http.dovezi`, ID-ul, sonda `P2-http` sau `P2-http(<calificativ>)`, adresele alese după fel și cale, câmpurile), fiecare
„trecut” doar fără diferențe nedeclarate, fără erori și fără goluri necerute.

**N2, harness-ul de paritate** (`tools/dev/paritate-wp/`, [DEPLOY.md](DEPLOY.md), „Adoptarea unui site WordPress”), cu scenariile de
interacțiune (`scenarii/interactiuni.cjs`, configurate în `captura.interactiuni`): după încărcare, pașii (`clic`, `hover`, `asteapta`,
`tasta`), apoi zona deschisă măsurată ca un pas al baleiajului (`lib/zona.cjs`) și comparată de `compara.cjs` pe geometrie, stil și
pixeli: **meniul de telefon** și **fereastra calendarului**, pe ambele site-uri; **coșul plutitor**, doar la candidat (`doar_candidat`):
pe referință scenariul nu face nimic, la candidat rulează într-un context al lui, fără rețeaua harness-ului (care nu trimite cookie-uri),
doar pe o oglindă locală și doar spre originea ei, și se judecă după verificările lui (sonda `scenariu`). Pe referință un `clic` pe un
link, un formular sau un câmp e refuzat și orice navigare pornită de scenariu e abortată. Raportul feliei (`raport.cjs`, cu dovezile
P2-http ale lui N1) e intrarea **pasului 11**: `deploy/adopta-wp.sh … --paritate-ok=<raport.json> --sha-paritate=<sha256>`
(`deploy/lib/paritate.php`, fără Node: sha256-ul recalculat ca `raport.cjs verifica`, cu numerele cu virgulă în forma lui JSON.stringify, verdictul „trecut”, niciun punct „în așteptare”,
commit-ul versiunii adoptate, `config_sha256` = sha256 al lui `site/privat/paritate.json` de pe server); obligatoriu când acel fișier
există (NU la verificări, deci nicio schimbare).

**N3, `scripts/compara-date-wp.php`** (prin `bin/platforma --site=<domeniu>`, baza nouă din `site/.env`): oglinda WordPress (exportul
restaurat, pista M) și baza nouă, ambele doar citite, valorile WooCommerce luate din tabelele WordPress direct (nu din planul importului):
comenzile pe stare (câte și suma, HPOS sau `shop_order`, fără ciornele checkout-ului și gunoi; cele plasate pe site-ul nou doar
numărate), pe fiecare produs starea, prețul, reducerea și perioada ei (ca momente), stocul, „epuizat”, zilele evenimentelor; cu `--url`,
prețul afișat pe pagina fiecărui produs activ (cu separatorii magazinului, `<del>`/`<ins>`) și, cu `--calendar`, `data-events` al
calendarului (zilele și `price_label`) față de oglindă. Ieșirea are doar numere, stări, id-uri WooCommerce și slug-uri.

**N4, `tools/verificare/fum-magazin.php`**: un cumpărător de probă, prin HTTP, cu cookie-urile lui: paza (`/_andaxi/ping` al codului
comun, deci niciodată WordPress-ul vechi; și site-ul pe calculatorul tău sau o copie de verificare, deci niciodată domeniul live, nici
după comutare), produsul adăugat din formularul paginii (cu ziua aleasă), coșul plutitor și pagina coșului, finalizarea cu jetonul ei
(o cheie Stripe `pk_live_` oprește totul) și, cu `--plaseaza`, comanda cu date inventate, pagina plății (Stripe în modul de test) și coșul
golit. Emailurile pleacă doar spre proprietar (gărzile copiei) sau în cutia de dezvoltare; cronurile sunt oprite pe copie.

**Poarta**: **G-comparatie** (`tools/dev/test-comparatie.php`, pe „Atelierul Exemplu”, un site inventat servit local ca site vechi și
ca site nou, `tools/dev/lib/comparatie-site.php`; [VERIFICARE.md](VERIFICARE.md), „Testele”) și pasul 8 al lui G-paritate (scenariile de
interacțiune); grupul `tools/dev/porti.sh --wp=MAGAZIN-WC-N` (G-rute G-comparatie G-calc G-paritate G-deploy-wp G-verif G-sonde G-php).
