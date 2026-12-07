# Pachetele de date ale site-urilor

Tot ce ține de un singur site și nu de codul comun stă în **pachetul lui de date**: harta adreselor vechi, regulile
SEO, constantele tehnice, tema, înghețarea setărilor, lista schimbărilor pentru client. Un pachet are doar date
(JSON, Markdown, CSS, imagini, fonturi și scripturile declarate ale temei), **niciodată PHP**: codul comun nu
`include`-ă nimic din el, doar citește fișiere. Formatul de aici e versiunea 1 (WP-13, DB-01; planul de-Bioscem §5).

| Unde | Ce |
|---|---|
| `site-uri/<site>/` | pachetele site-urilor existente: `bioscem`, `biovitality`, `vertij`, `grafoanaytis`; local, baza de dezvoltare în forma unuia: `tools/dev/instaleaza.sh --site=<site>` |
| `tools/dev/site-demo/` | pachetul inventat al site-ului de dezvoltare, **fără temă** (testele văd nucleul neschimbat) |
| `tools/dev/site-demo-tema/` | o temă inventată, doar pentru testul temei (fiecare cheie altfel decât implicitul) |
| pe server | dosarul din `SITE_DATE_DOSAR` (`.env`; gol = `site/` în rădăcina codului, ignorat de git); în Etapa 2 `~/domains/<d>/site/pachet/` |

Codul îl citește prin `App\Support\DateSite` (fișierele JSON, cu `DateSite::json`, `::seo`, `::site`) și
`App\Support\Tema` (tema). Un fișier lipsă înseamnă valorile implicite ale nucleului; unul stricat se ignoră, cu o
linie în jurnalul PHP (un fișier greșit nu oprește site-ul), dar `tools/dev/verifica-pachet.php` nu-l lasă să ajungă
pe un server, iar `scripts/diagnostic.php --pachet` îl vede pe server (mai jos).

## Ce poate conține un pachet

| Fișier | Cine îl citește | Când |
|---|---|---|
| `pachet.json` | `verifica-pachet.php`, `diagnostic.php --pachet`, deploy-ul din Etapa 2 | manifestul (mai jos) |
| `README.md` | oamenii | — |
| `ce-se-schimba.md` | proprietarul, la adoptare | **obligatoriu** în `site-uri/<site>/`: ce vede altfel clientul pe codul comun (G-m4) |
| `redirecturi.json` | `SeoRedirects` ([SEO.md](SEO.md), „Adresele vechi”) | la fiecare cerere |
| `seo.json` | `DateSite::seo` ([SEO.md](SEO.md), „Datele unui site”) | la fiecare cerere |
| `wp-compat.json` | `WpCompat` ([SEO.md](SEO.md), §1b: adresele unui site mutat de pe WordPress; validat de `WpCompat::valideaza`) | la fiecare cerere; fără el stratul e oprit |
| `import-wordpress.json` | `scripts/importa-wordpress.php` ([DEPLOY.md](DEPLOY.md), „Adoptarea unui site WordPress”; validat de `ImportWordPress::valideazaReguli`) | la import |
| `stripe-aspect.json` | plata Stripe a magazinului WooCommerce mutat ([MAGAZIN-WC.md](MAGAZIN-WC.md), pista H): opțiunile Stripe.js ale checkout-ului, `{"format": 1, "appearance": {…}, "fonts": [{"cssSrc": "https://…"}]}` (forma o cere `verifica-pachet.php`). **Nefolosit**: formularul ales la pista H e Stripe Checkout încorporat, al cărui aspect se alege în contul Stripe (Branding); fișierul rămâne loc rezervat, cu forma lui | nu (rezervat) |
| `site.json` | `DateSite::site` | la fiecare cerere: constantele tehnice care nu se schimbă niciodată pe un site existent (WP-16: `cookie_consimtamant`, numele cookie-ului acordului, `CookieConsent::nume`, implicit `cookie_consent`; `cheie_popup_inchis`, cheia din `localStorage` a ferestrei de bun venit închise, `Brand::cheiePopupInchis`, implicit `welcome_popup_inchis`; WP-17: `newsletter_sare_semnatura`, sarea cu care codul vechi își semna linkurile din newslettere, „bioscem”, „biovitality” sau „grafoanaytis”; o cheie fixă din `.env`, `NEWSLETTER_CHEIE_SEMNARE`, are întâietate). Un nume care nu e simplu (`[A-Za-z0-9_-]`) se ignoră, cu un rând în jurnal |
| `tema/tema.json`, `tema/*.css` | `Tema` (mai jos) | la fiecare cerere |
| `tema/public/**` | serverul web, la `/tema/**` | copiat în `public/tema/` la instalare și la fiecare actualizare |
| `public/**` | serverul web, la aceeași adresă | copiat peste `public/` la adoptare (mai jos) |
| `setari-inghetate.json` (și corecturile `setari-inghetate-<N>.json`) | `scripts/migreaza.php --aplica --site` ([MIGRARI.md](MIGRARI.md), „Înghețarea setărilor”) | o dată, la adoptare |
| `migrari.json` | migrările ([MIGRARI.md](MIGRARI.md), „Parametrii site-ului”) | la migrări |
| `pluginuri.json` | `tools/dev/licenta.php`, verificarea de la adoptare (WP-14) | doar unelte; licența vine numai de la CRM |
| `poze-optimizate.json` | `PozeOptimizate` ([SEO.md](SEO.md), „Pozele refăcute”) | la fiecare cerere: pozele mari afișate din fișierele WebP ale pachetului (`public/`), cu mărimea pozei vechi **de pe discul serverului** (`"marimi_de_pe": "disc"`) |
| `seo-texte.json`, `avertismente-produse.json`, `seo-continut.json` | `scripts/seo-texte.php`, `scripts/avertisment-produse.php`, `scripts/seo-continut.php` | o dată, de mână (`--plan`, `--aplica`) |
| `privat/*.json` | înghețarea setărilor | **ignorat de git** (decizia OD-49): valorile private, copiate de mână pe server; nu intră în manifest |
| `continut/**` | importatorul de conținut al unui site nou (GR-20, Etapa 4) | încă nu face parte din format: verificarea îl refuză până vine importatorul cu regulile lui |

Doar aceste locuri și aceste tipuri: în rădăcină `.json` și `.md` (un nume necunoscut e doar ATENȚIE); în `tema/`
doar `tema.json` și blocuri `.css`; în `tema/public/` imagini (`svg png jpg jpeg webp gif avif ico`), fonturi `woff2`,
`.css` și **doar scripturile declarate** în `tema.json` → `js_final`; în `public/` doar imagini. Nicăieri `.php` (și
`.phtml`, `.phar` …), `.htaccess`, fișiere ascunse, legături simbolice sau fișiere peste 1 MB.

## Manifestul (`pachet.json`)

```json
{
    "format": 1,
    "site": "bioscem",
    "fisiere": {"redirecturi.json": "<sha256>", "seo.json": "<sha256>", "…": "…"},
    "obligatorii": ["redirecturi.json", "seo.json"]
}
```

- `site`: numele site-ului; pe server trebuie să fie `LICENTA_SITE` și `SITE_SLUG` din `.env`, ambele (pe copia de verificare
  licența e a copiei, `verificare…`, deci acolo doar `SITE_SLUG`; pachetele de dezvoltare au `demo`).
- `fisiere`: **fiecare** fișier al pachetului (fără manifest și fără `privat/`), cu sha256-ul lui. Un fișier lipsă,
  unul în plus sau unul schimbat se văd imediat.
- `obligatorii`: fișierele fără de care site-ul s-ar schimba fără să spună nimic (implicit cele citite la fiecare
  cerere care există în pachet: `redirecturi.json`, `seo.json`, `site.json`, `tema/tema.json`, `poze-optimizate.json`,
  `wp-compat.json`).

Îl scrie `tools/dev/php.sh tools/dev/verifica-pachet.php --actualizeaza-manifest` (determinist: aceleași fișiere, aceiași
octeți), după orice schimbare voită într-un pachet; `tools/inghetare/genereaza-setari.php` îl rescrie singur când
rescrie înghețarea. Clasa `App\Support\PachetSite` îl calculează și îl verifică (aceeași regulă în unealtă și pe server).

## Tema (`tema/tema.json`)

Fără `tema.json` (sau cu fiecare cheie la valoarea ei implicită) **paginile ies octet cu octet ca înainte**: fiecare
cheie are ca implicit exact ce făcea nucleul. Dovada: comparația cu codul Bioscem (G-cmp), care, pe lângă paginile ei,
are cazul „vederi” (`tools/dev/compara-cu-baza.php`: paginile din bază „404” și „checkout/succes” nepublicate și un antet
cu `{{mobile_menu}}`, deci vederile de rezervă și sertarul de meniu, octet cu octet ca la Bioscem), și testul temei
(`test-pluginuri.php` T3: fără temă = `tema.json` gol = fiecare cheie scrisă la implicit, cu semnele codului de dinainte).
O temă aduce doar ce cheile de mai jos permit; tot restul înfățișării unui site (antetul, subsolul, paginile) e conținut
în baza lui.

| Cheie | Implicit | Ce face (punctul din `views/layout.php` sau vederea) |
|---|---|---|
| `css` | `[]` | foile de stil ale temei (`/tema/…css`), după `app.css`, înaintea CSS-ului din Design |
| `incarca_app_css` | `true` | `false`: paginile publice nu încarcă `/assets/css/app.css` (adminul îl încarcă din layoutul lui) |
| `fonturi` | DM Sans + Playfair (WP-40) | fonturile din nucleu: `/assets/vendor/fonturi/<familie>/<familie>.css` (`rubik`, `dm-sans`, `playfair`; OFL); implicit `dm-sans` și `playfair`, aceleași familii și greutăți ca cererea spre Google Fonts |
| `fonturi_google` | `false` (WP-40) | `true`: legătura spre Google Fonts (DM Sans și Playfair), ca înainte de WP-40; Bioscem și Biovitality o păstrează în `tema.json` (`"fonturi_google": true, "fonturi": []`): fiecare site își păstrează fonturile (decizia proprietarului din 5 nov 2026; SEO B6) |
| `bootstrap` | `false` | `true`: Bootstrap 5.3.8 din nucleu (`/assets/vendor/bootstrap/`, MIT), CSS-ul în `<head>`, JavaScript-ul cu `defer` înainte de `</body>` |
| `js_final` | `[]` | scripturile temei (`/tema/…js`), cu `defer`, în ordine, înainte de `</body>` |
| `main` | `"container"` | `"lat"`: `<main class="site-container">`, fără `.container` (secțiunile își pun singure containerul) |
| `flash` | `"panou"` | `"bootstrap"`: mesajele ca `.alert` (Bootstrap) într-un `.container` propriu |
| `buton_sus` | `false` | `true`: butonul „Înapoi sus” (ancora spre `#inceput-pagina`, imediat după `<body>`, apare după un ecran derulat); înfățișarea (`.sus`) o dă CSS-ul temei |
| `culoare_principala` | `"#2f8d5b"` | culoarea butoanelor paginilor de rezervă (404, linkul de plată, verificarea plății BT), a popup-ului și, implicit, a butoanelor „Accept toate” și „Refuz” din bannerul de cookie-uri (Setări → Cookie și popup poate da alta, `cookie_banner_culoare`) |
| `logo_meniu_mobil` | (lipsă) | `{"candidati": [...], "implicit": "...", "alt": "..."}`: logo-ul sertarului `{{mobile_menu}}`, primul candidat care există ca fișier (`/uploads/…`, `/tema/…`, `/assets/…`), altfel `implicit`; fără cheie, ca azi |
| `iconite_categorii` | (lipsă) | `[["cuvânt", "<path …/>"], …]`: iconițele din `{{product_categories}}`, încercate în ordine (cuvântul în numele categoriei, cu litere mici, fără diacritice) înaintea celei implicite; fără cheie, lista de azi a nucleului |
| `css_inline` | `{}` | `{"pagina_succes": "pagina-succes.css"}`: blocul `<style>` al paginii de mulțumire (`views/site/checkout-success.php`) înlocuit cu fișierul din `tema/` |
| `pagina_cont` | `"panou"` | `"antet"`: pagina „Contul meu” (`/contul-meu`, `/login`, `/register` fără pagină în bază) e `views/site/account-antet.php`, pagina contului din vertij 9ab7999: antetul cu poza, numele, adresa, starea și statisticile, meniul cu iconițe, cardurile, „Șterge contul” în Setări; aceleași date, formulare, adrese și tab-uri ale pluginurilor ca vederea nucleului (`views/site/account.php`), comenzile și adresele doar cu pluginul `magazin`; fiecare secțiune e o pagină. Înfățișarea (clasele `.acc-*`) o dă foaia temei |
| `newsletter` | (lipsă) | `{"logo": "/uploads/…png", "logo_alt": "…", "culori": {"principala", "inchisa", "fundal_deschis", "text", "text_secundar", "linie"}}`: înfățișarea șabloanelor de newsletter („Alege un șablon”), a emailurilor de confirmare a abonării și cu linkul de dezabonare, a paginilor publice de confirmare și dezabonare (WP-R din 30 oct, Bioscem `42984c1`, `7123076`). Logo-ul: o adresă `/uploads/`, `/tema/` sau `/assets/` a unei poze PNG, JPEG sau GIF (WebP nu apare în Outlook). Fără cheie: fără logo, paleta neutră a nucleului (`Tema::CULORI_NEWSLETTER`); o culoare nedată rămâne neutră |
| `cadru` | `""` | `"capturat"`: cadrul paginilor capturate ale unui site mutat de pe WordPress (pasul 6; `App\Support\CadruCapturat`): prima pagină, paginile, `/contact`, cardurile embed, arhivele și 404-ul cu un document în `pagini_capturate` ies din bucățile, fragmentele și jetoanele lor, nu prin `views/layout.php`; politica CSP a site-ului (`App\Support\CspSite`) și `nosniff` pe orice răspuns |
| `runtime` | `""` | `"divi4@1"`: versiunea runtime-ului compat; manifestul ei (`public/assets/compat/divi4/v1/sloturi.json`) dă scripturile sloturilor `cap` și `final`, fiecare `<script src="/assets/compat/<cale>?v=<12 hex din sha256>">`, sincron, în ordine |
| `runtime_seturi` | `[]` | `["comportament", "magazin_wc", "calendar"]`: grupurile de module în plus ale manifestului runtime-ului (`seturi` din `sloturi.json`), adăugate la sfârșitul slotului `final`, în ordinea manifestului ([MAGAZIN-WC.md](MAGAZIN-WC.md)); un nume care nu e în manifest, sau cheia fără `runtime`, e o problemă (cheia rămâne goală). Fără cheie, paginile, P1 și amprentele rămân aceleași |
| `csp` | `{}` | `{"mod": "aplica" \| "raport", "img-src" \| "connect-src" \| "frame-src" \| "font-src" \| "media-src": ["https://…"]}`: `raport` trimite politica ca `Content-Security-Policy-Report-Only` (copia de verificare, înainte de comutare); sursele https exacte (fără `*`) se adaugă directivelor lor; `script-src` nu se poate lărgi |
| `urmarire` | `[]` | trackerele site-ului adoptat (`App\Support\Urmarire`): o listă de `{"fel": "gtag" \| "gtm" \| "clarity", "cheie": "<nume>" (opțional, implicit felul; mai multe `gtag` — Google Analytics din două pluginuri, Google Ads — au chei diferite; `gtm` și `clarity` câte unul), "categorie": "statistics" \| "marketing" \| "preferences", "src": "https://…{id}…", "csp": {"script-src" \| "connect-src" \| "img-src" \| "frame-src": ["https://<gazdă>"]}, "csp_motiv": {"https://*.<domeniu>": "<de ce>"}, "cookie_retragere": ["_ga", "_ga_*"], "parametri": {}, "seturi": {}}` (`parametri`, `seturi`: doar la `gtag`); gazdele exacte, fără cale; `*.` doar în `connect-src`/`img-src` și doar cu motivul scris; gazda lui `src` trebuie să fie în `script-src`. Identificatorii nu stau aici: `privat/urmarire.json` (`{"<cheie>": "<id>"}`, git-ignorat). Un tracker e activ doar cu id; doar cele active lărgesc CSP-ul și ajung în pagină (`ax-date` → `ax_urmarire`), iar încărcătorul `comun/v1/urmarire.js` le pornește doar după acordul categoriei |
| `previzualizare` | `[390, 820, 1440]` | lățimile previzualizării paginilor capturate în admin (1–6 întregi, 240–3840) |

Reguli:

- **Fișierele publice ale temei** stau în pachet în `tema/public/` și se servesc la `/tema/…`, cu `?v=<data fișierului>`
  (`Tema::url`), ca o temă schimbată să ajungă imediat la vizitatori. Pe server stau în `public/tema/` (ignorat de git),
  copiate din pachet la instalare și la fiecare actualizare, și numai de acolo intră în pagină: o foaie, un script sau un
  logo al temei care nu a ajuns în `public/tema/` nu se pune în pagină (serverul web n-ar avea ce servi; `diagnostic.php
  --pachet` spune ce lipsește). În dezvoltare `tools/dev/router.php` le servește direct din pachetul ales
  (`SITE_DATE_DOSAR`), doar din `tema/public/` și doar tipurile de mai sus, și o spune aplicației prin constanta
  `ANDAXI_DEV_TEMA_DIN_PACHET` (`Tema::fisierPublic`).
- **SVG-ul** care ajunge în pagini trece printr-o listă albă (`App\Support\SvgSigur`): iconițele (`fragment`) doar
  `path circle rect line polyline polygon ellipse` cu atributele de geometrie, fișierele `.svg` (`problemaFisier`) fără
  `script`, `foreignObject`, `image`, `a`, `style`, atribute `on…`, `href`/`url()` în afara fișierului, DOCTYPE sau entități.
- **Un bloc `css_inline`** nu are voie să conțină `</style`; nicio foaie a pachetului nu încarcă ceva de pe alt server,
  ca adresa vizitatorului să nu plece la un terț înainte de acordul pentru cookie-uri: niciun `@import` (foile se declară
  în `css`), nicio adresă cu schemă (alta decât `data:`) sau care începe cu `//` în `url()`/`src()` și niciun șir care
  începe cu `http:`, `https:` sau `//` (`image-set()`). Foaia se citește ca de browser: comentariile se sar, escape-urile
  (`\68ttps`, `u\72l(`) se decodează.
- **O valoare greșită** nu oprește site-ul: cheia rămâne la implicit (un element greșit dintr-o listă se scoate) și se
  scrie un rând în jurnalul PHP. `verifica-pachet.php` refuză pachetul (`Tema::valideaza`).
- **Fonturile și Bootstrap-ul** sunt ale nucleului (`public/assets/vendor/`, proveniența în `VERSIUNE.txt`, licențele
  alături): o temă le cere prin chei, nu le copiază în pachet.
- **Previzualizarea din Admin → Antet, subsol și meniu** (`views/admin/design-site.php`) arată antetul și subsolul cu
  stilurile paginilor publice (23 noiembrie 2026; înainte, pe grafoanaytis, antetul Bootstrap ieșea cu linkuri albastre și
  buline): în cadrul ei intră aceleași foi ca în `<head>`-ul lui `views/layout.php`, în aceeași ordine (`Tema::foiDeStil`:
  Google Fonts sau fonturile din nucleu, Bootstrap, `app.css`, foile temei), după stilul ei de bază și înaintea CSS-ului
  din Design, plus JavaScript-ul Bootstrap când tema îl cere (butonul de meniu pe telefon). Foaia șablonului
  (`sablon-site.css`) și scripturile `js_final` nu intră: stilizează și pornesc ce construiește layoutul (căutarea,
  sertarul `{{mobile_menu}}`, apariția blocurilor), pe care previzualizarea nu le are. Cadrul e izolat (originea lui e
  opacă, [SECURITATE.md](SECURITATE.md), N1), iar browserul nu-i dă fonturile site-ului (le cere cu CORS): pagina
  adminului citește regulile `@font-face` din foile site-ului și îi trimite fișierele prin `postMessage`. Previzualizarea
  urmează ce se tastează (citește editoarele CodeMirror, nu textarea-urile, pe care ele le scriu doar la salvare) și se reface
  la 300 ms după ultima tastă, nu la fiecare. Testul temei (T2, T3, T5) verifică lista față de pagina publică și, în
  Chromium, antetul din cadru, tastarea și salvarea.
- O temă schimbă CSS-ul, deci se dovedește cu stilurile calculate (G-vizual, `tools/dev/capturi-publice.sh`;
  [DEZVOLTARE.md](DEZVOLTARE.md), „Bioscem nu se schimbă”), nu doar cu HTML-ul.

Exemplu, tema grafoanaytis (GR-19, `site-uri/grafoanaytis/tema/`, 17 noiembrie 2026, după prima adoptare întoarsă: fără
temă paginile au ieșit cu stilurile nucleului). Reface ce încărca `views/layout.php` al codului grafoanaytis de la `d3c4b79`
pe paginile publice: Rubik, Bootstrap, `tokens.css` (fără `app.css`), apoi `bootstrap.bundle.min.js`, `imagini.js`,
`sertar-oferta.js` (al pluginului `cereri_oferta`) și `miscare.js`. `catalog.css` e blocul `<style>` pe care codul
grafoanaytis îl punea după stilurile catalogului în modul prezentare, iar `produs.css` potrivește pagina produsului cu
ce scrie codul comun (descrierea cu `<br>`, pozele cu `width`/`height`). Foile temei vin în `<head>`, înaintea blocurilor
`<style>` din pagină (ale componentelor, ale șabloanelor din bază), deci o regulă care în codul vechi câștiga doar fiindcă
venea după ele are în față `html body`. Dovada: capturile la 1440 și 390 px, codul vechi față de codul comun pe aceeași bază
(docs/DEPLOY.md, „Adoptarea grafoanaytis”).

```json
{
  "fonturi": ["/assets/vendor/fonturi/rubik/rubik.css"],
  "fonturi_google": false,
  "bootstrap": true,
  "incarca_app_css": false,
  "css": ["/tema/css/tokens.css", "/tema/css/catalog.css", "/tema/css/produs.css"],
  "js_final": ["/tema/js/imagini.js", "/tema/js/miscare.js"],
  "main": "lat",
  "flash": "bootstrap",
  "buton_sus": true,
  "culoare_principala": "#0f766e"
}
```

## Fișierele publice la o adresă fixă (`public/`)

Unele fișiere ale unui site au deja o adresă pe care o știu paginile lui, Google și cache-urile, de exemplu variantele
WebP ale logo-ului Bioscem (`/assets/img/bioscem-logo-2-212.webp`, Bioscem `a14e803`, în `seo.json` → `logo_antet`).
Adresa nu se poate muta sub `/tema/` fără să schimbe paginile, deci pachetul le ține în `public/` cu aceeași cale:
la adoptare se copiază peste `public/` al site-ului (în Etapa 2, în docroot). Doar imagini, niciuna peste un fișier al
nucleului (verificarea compară cu fișierele din git), în `uploads/` (pozele clientului) sau în `tema/`.
`tools/dev/compara-cu-baza.sh` le pune în `public/` doar pe durata comparației.

**Pozele refăcute** (`poze-optimizate.json`, Bioscem `e2c97dc`, `070e1af`): fișierele WebP noi stau tot aici
(`public/assets/img/optimizate/`), iar lista spune pentru fiecare poză veche din `/uploads/` mărimea ei în octeți. Lecția
Bioscem `070e1af`: mărimea se ia **pe server, de pe disc** (`stat -c %s`), niciodată descărcând poza (CDN-ul Hostinger
trimite pozele refăcute, cu alți octeți; cu mărimile luate așa nicio poză nu trecea pe WebP). Verificarea cere
`"marimi_de_pe": "disc"`, poze vechi în `/uploads/` cu extensie de imagine, mărimi întregi pozitive și fiecare fișier nou în
`public/`, WebP adevărat și mai mic decât poza veche; `scripts/diagnostic.php --pachet` compară pe server fiecare mărime cu
fișierul de pe disc. `tools/dev/compara-cu-baza.sh` pune pe durata comparației poze vechi inventate, de exact mărimea din
listă.

## Verificarea (`tools/dev/verifica-pachet.php`)

```sh
tools/dev/php.sh tools/dev/verifica-pachet.php                         # site-uri/*, tools/dev/site-demo, tools/dev/site-demo-tema
tools/dev/php.sh tools/dev/verifica-pachet.php --actualizeaza-manifest # după o schimbare voită într-un pachet
tools/dev/php.sh tools/dev/verifica-pachet.php --autotest              # fiecare greșeală plantată într-o copie e prinsă
```

Rulează în testul de fum (pasul 1, și autotestul), deci în porțile G-smoke și G-php. Verifică locul și tipul fiecărui
fișier, conținutul (JSON valid, UTF-8, CSS fără `</style`, fără `@import` și fără alt server, SVG din lista albă), `tema.json`
(`Tema::valideaza`), lista pozelor refăcute (`poze-optimizate.json`, mai sus), înghețarea setărilor (se citește ca la runner-ul migrărilor și e a site-ului; restul îl verifică
`tools/inghetare/verifica-inghetare.php`), manifestul (`PachetSite::verifica`) și `ce-se-schimba.md` la fiecare site.
Autotestul plantează,
pe rând, într-o copie a temei demo: un `.php`, un `.phtml`, un `.htaccess`, o legătură simbolică, patru SVG-uri
periculoase, un script nedeclarat, un fișier de peste 1 MB, două iconițe periculoase, un bloc cu `</style`, un font de la
Google și alte unsprezece forme ale unei cereri spre alt server (`image-set()` cu un șir, `url()` cu escape, numele
`u\72l(`, `//`, `\/`, `\\`, `http:` fără `//`, un tab în schemă, `@import` scris cu escape, `@import` al unui
`data:text/css`, un comentariu cu apostrof înaintea unui `image-set()`; o foaie cu adrese locale, un SVG `data:` și un șir
obișnuit trece),
o cheie necunoscută, o foaie lipsă, un fișier schimbat sau nou față de manifest, manifestul lipsă, un pachet de
client fără `ce-se-schimba.md`, un fișier peste unul al nucleului sau în `uploads/`, `continut/`, un fișier ascuns, un
JSON stricat, altceva decât JSON în `privat/`, o înghețare pe care runner-ul n-o citește și trei liste de poze
refăcute greșite (fără `"marimi_de_pe": "disc"`, fără fișierul nou, cu mărimea scrisă ca text; una bună trece).

## Pe server

- **Versiunile de cod** (`git archive`, Etapa 2) nu conțin `site-uri/` și nici `tools/` (`.gitattributes`,
  `export-ignore`): un site primește doar pachetul lui, separat, ca datele unui client să nu ajungă pe serverul altuia.
  Pachetul unui site se scoate cu `git archive <tag>:site-uri/<site>` (subarborele; regula de mai sus nu se aplică în
  el). Site-ul de verificare ia codul cu `git clone`, deci are și `site-uri/`, și `tools/`.
- **La adoptare** ([MIGRARI.md](MIGRARI.md), „Pe server, la adoptare”, pasul 1): pachetul în `SITE_DATE_DOSAR`,
  `tema/public/` în `public/tema/`, `public/` peste `public/`, apoi `$PHP scripts/diagnostic.php --pachet`, al cărui
  ultim rând trebuie să fie `rezultat     : ok` (manifestul, site-ul = `LICENTA_SITE` = `SITE_SLUG`, ambele obligatorii,
  fiecare sha256, tema, copiile
  publice; altfel iese cu 1 și spune ce lipsește sau diferă). Un pachet lipsă sau stricat nu are voie să treacă
  neobservat: valorile ar reveni la cele implicite (de exemplu numele cookie-ului de acord: fiecare vizitator ar vedea
  din nou bannerul). De aceea `site.json` și `tema/tema.json` sunt obligatorii în pachetele Bioscem și Biovitality, iar `/health` arată
  pe al treilea rând `pachet: <primele 12 caractere ale sha256-ului lui pachet.json>` sau `pachet: lipsa` (WP-16).
- **Deploy-ul din Etapa 2** ([DEPLOY.md](DEPLOY.md)): pachetul vine din repo, la commit-ul versiunii
  (`git archive <commit>:site-uri/<site>`), în `site/pachet/` (`SITE_DATE_DOSAR`), cu `privat/` copiat din `site/privat/`
  (pus o dată de proprietar, niciodată șters). `adopta.sh` și `actualizeaza.sh` copiază `tema/public/` în
  `public_html/tema/` și `public/` peste `public_html/`, rulează `diagnostic.php --pachet` și cer `pachet: <amprenta>` pe
  `/health`. `actualizeaza.sh` înlocuiește pachetul dintr-o bucată (`site/pachet.nou` → `site/pachet`, cel vechi în
  `site/.pachet-<versiune>`) și îl pune la loc singur dacă diagnosticul sau testul de fum pică (planul de-Bioscem §5.2).

## Ce urmează

- **Făcut în WP-14:** restul pachetului Bioscem (`pluginuri.json` = `licente_dev.bioscem`, citit de `tools/dev/licenta.php
  site=bioscem` și de `instaleaza.sh --site=bioscem`; `README.md`), baza de dezvoltare făcută ca a Bioscem (`cms_dev_bioscem`)
  și comparația pe ea (`compara-cu-baza.sh`, implicit `--site=bioscem`), faza emailurilor, sonda pachetului pe server
  (`tools/sonda/pachet-site.php --site=bioscem`, V1–V12, [VERIFICARE.md](VERIFICARE.md)).
- **Făcut în WP-16:** identitatea Bioscem a ieșit din nucleu în pachetul ei: logo-ul sertarului (`logo_meniu_mobil`),
  iconițele (`iconite_categorii`), blocul paginii de mulțumire (`tema/pagina-succes.css`, `css_inline.pagina_succes`),
  cookie-ul și popup-ul (`site.json`); BV și GR au `site.json` cu cookie-ul lor (`bv_cookie_consent`). Testul pachetului
  (G-pachet, `tools/dev/test-pachet-site.php bioscem|neutru`) compară valorile pachetului Bioscem cu cele scrise în
  codul Bioscem și caută numele unui client în paginile, emailurile și implicitele nucleului cu pachetul demo.
- **Făcut în WP-17:** sarea semnăturii newsletterului în `site.json` (Bioscem, Biovitality, vertij, grafoanaytis). SEO B6: fonturile locale pentru Bioscem (`fonturi`; din WP-40 implicitul nucleului, Bioscem rămâne pe Google prin `tema.json`, ca Biovitality: decizia proprietarului din 5 nov 2026).
- **Făcut în pachetul Biovitality** (30 octombrie; ordinea proprietarului din 28 octombrie, B5: Biovitality e primul site pe
  codul comun): `tema/tema.json` cu logo-ul sertarului din codul Biovitality (`tema/tema.json` obligatoriu, ca la Bioscem),
  `README.md` (ce e și ce nu e în pachet, și de ce), baza de dezvoltare în forma unui site (`tools/dev/instaleaza.sh
  --site=<site>`, înghețarea emulată de `tools/dev/pachet-site.php`; [DEZVOLTARE.md](DEZVOLTARE.md), „Baza în forma unui
  site”) și `test-pachet-site.php biovitality` (valorile pachetului față de codul Biovitality, apoi baza servită cu el). Fără
  `redirecturi.json` și `seo.json` (codul Biovitality n-are nimic de păstrat; SEO-ul lui la adoptare, în Faza E) și fără
  `pluginuri.json` (WP-14). Banda partenerilor și restul temei Biovitality: Etapa 4 (P5).
- **Făcut în pachetul vertij** (9 noiembrie, odată cu pluginurile `donatii` și `membri`): `tema/tema.json` doar cu foaia
  `/tema/css/cont.css` (paginile de intrare în cont și de resetare a parolei în culorile site-ului, vertij `5e1d8bd`,
  `6c4d97c`: aceleași reguli, pe aceleași clase, mutate din blocurile `<style>` ale vederilor); restul înfățișării vertij e
  conținutul din baza lui. Din 12 noiembrie (proprietarul: „s-a stricat de la mutare interfața de la contul meu”) și
  `"pagina_cont": "antet"`: contul clientului ca în vertij `9ab7999`, cu blocul `<style>` al paginii mutat în aceeași foaie
  (`html` → `html:has(.acc-wrap)`, ca rezerva barei de derulare să rămână a paginii contului). Dovada:
  `tools/dev/test-donatii-membri.php` (semnele paginii vertij pe ambele coduri, fără comenzi și adrese pe codul comun).
- **Făcut în pachetul grafoanaytis** (17 noiembrie 2026, după prima adoptare, întoarsă: pachetul n-avea temă): tema
  (`tema/tema.json`, foile `tokens.css`, `catalog.css`, `produs.css`, scripturile `imagini.js`, `miscare.js`, liniile
  decorative) și pozele din `/assets/img/` pe care codul vechi le ținea în git (`public/assets/img/`: sigla, sigla AFAS,
  banda de sigle, pozele de producție și de produs; certificatele scanate, poza cu oameni și PDF-urile proiectului nu,
  docs/DEPLOY.md, „Adoptarea grafoanaytis”). Verificarea lasă acum `scroll-behavior` în CSS (refuză tot `behavior:`, al
  IE) și `vector-effect` în SVG (`SvgSigur`). `adopta.sh` spune, ca ATENȚIE, foile legate de layoutul vechi fără
  `tema/tema.json` în pachet și fișierele publice din git ale codului vechi pe care nu le are nici versiunea, nici pachetul.
- Etapa 4: conținutul de pornire grafoanaytis (`continut/`, GR-20).
