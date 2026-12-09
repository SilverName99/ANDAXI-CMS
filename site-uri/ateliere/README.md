# Pachetul `ateliere`

Pachetul de date al unui site WooCommerce (Divi 4, cu magazin, newsletter și calendar de evenimente) mutat de pe WordPress pe
drumul capturat (docs/DEPLOY.md, „Adoptarea unui site WordPress”; docs/MAGAZIN-WC.md). Acesta e **scheletul** pistei A (fundația):
doar configurația generică, fără nicio dată a site-ului real.

| Fișier | Ce ține |
|---|---|
| `tema/tema.json` | cadrul capturat, runtime-ul `divi4@1` și seturile lui (`runtime_seturi`: comportament, magazin_wc, calendar) |
| `wp-compat.json` | adresele ca WordPress, plus `magazin_wc` (rutele, cheile și CSP-ul magazinului în forma WooCommerce) și `mailpoet` (adresele vechi ale MailPoet de pe `/`) |
| `import-wordpress.json` | drumul capturat, dialectul și regulile publice ale regiunilor dinamice (selectori neutri, doar pe coș, checkout, cont, produse, șabloane și cadrul R al paginilor MailPoet) |
| `seo.json` | regulile SEO (goale deocamdată) |
| `stripe-aspect.json` | opțiunile Stripe.js ale checkout-ului (`appearance`, `fonts`): locul l-a pus pista A, gol; valorile le scrie pista H (docs/MAGAZIN-WC.md) |
| `ce-se-schimba.md` | ce se schimbă pentru client (se completează de fiecare pistă, în commit-ul care schimbă) |
| `paritate.exemplu.json` | forma lui `privat/paritate.json`, cu valori inventate (pista N, comparația site vechi – site nou; nu-l citește codul) |

Licența de dezvoltare a site-ului e `ateliere` (config/plugins.php → `licente_dev`): `tools/dev/php.sh tools/dev/licenta.php ateliere`.

Regulile regiunilor din pachet sunt un schelet: fiecare pistă își verifică selectorii pe captura reală (dovada regiunilor, la import)
odată cu randatorul ei. Până la randatorul ei, un document cu o regiune se refuză la import (NU, cu pista care lipsește).

Tot ce ține de site-ul real stă **doar** în `privat/`, ignorat de git și copiat de mână pe server:

| Fișier din `privat/` | Ce ține | Cine îl citește |
|---|---|---|
| `import-wordpress.json` | `scripturi_aruncate` (sha256 cu motivul), `captura.nonce`, `regiuni` pe paginile al căror nume e al site-ului (magazinul, calendarul), `sabloane` (adresele capturate ale unui articol, ale unei categorii, un termen de căutare, o comandă primită) | `ImportWordPress::reguli()` |
| `captura-structura.json` | `{"<cale>": {"et-last-child": [...]}}` | `ImportWordPress::reguli()` → `captura.structura` |
| `urmarire.json` | identificatorii trackerelor (pista F), după cheia lor din `tema.json` → `urmarire`: `{"gtag": "GT-…", "gtag_ga4": "G-…", "gtag_ads": "AW-…", "gtm": "GTM-…"}`; un tracker fără id nu pornește | `Urmarire` |
| `paritate.json` | referința și pragurile harness-ului de paritate, cu scenariile de interacțiune (`captura.interactiuni`: meniul de telefon, fereastra calendarului, coșul plutitor doar la candidat) și secțiunea `http` a comparației HTTP (paginile contului și ale finalizării, diferențele declarate, dovezile P2-http); forma: `paritate.exemplu.json`. Pe server în `site/privat/`: sha256-ul lui e cerut în raportul de paritate la adoptare (pasul 11) | `tools/dev/paritate-wp/`, `tools/verificare/paritate-http.php`, `deploy/lib/paritate.php` |
| `lista-neagra.txt` | termenii care nu au voie în git: numele în ambele ordini, domeniul și domeniile temporare, contul găzduirii, firma și înregistrarea ei, telefoanele, adresele, id-urile WordPress ale paginilor, articolelor și produselor, prefixul claselor antetului, căile și numele produselor, listele MailPoet, trackerele, cheia publică Stripe (lista canonică stă în afara repo-ului, cu rândul `# site: ateliere`, dată prin `CMS_DEV_LISTA_NEAGRA`; fără ea G-rute pică) | verificarea 11b din `tools/dev/verifica-rute.php` |

Forma lui `privat/import-wordpress.json`, cu valori inventate:

```json
{
    "regiuni": [
        {"document": "/magazin-exemplu/", "selector": "div.et_pb_shop", "regiune": "wc:magazin_lista"},
        {"document": "/product-category/exemplu/", "selector": "div#left-area", "regiune": "wc:magazin_lista"},
        {"document": "/calendar-exemplu/", "selector": "div.wc-products-calendar", "regiune": "wcpc:evenimente", "mod": "atribut", "atribut": "data-events"},
        {"document": "/calendar-exemplu/", "selector": "select.wcpc-category-filter", "regiune": "wcpc:categorii"}
    ],
    "sabloane": {"articol": "/articol-exemplu/", "categorie": "/category/exemplu/", "cautare": "/?s=exemplu",
        "comanda": "/checkout/order-received/1234/?key=wc_order_exemplu"},
    "scripturi_aruncate": []
}
```

**Mutarea datelor** ([docs/DEPLOY.md](../../docs/DEPLOY.md), „Adoptarea unui site WordPress”): site-ul stă pe același cont de găzduire
cu platforma, deci se adoptă pe drumul obișnuit, `deploy/adopta-wp.sh` fără `--din-export`: importul citește baza WordPress direct (doar
citită), iar WordPress rămâne întreg în `public_html.vechi/`. Captura, din clona repo-ului, cu `--wp=<public_html>`: lista din inventar
are produsele, categoriile lor, paginile WooCommerce și cadrele P și R ale paginii MailPoet; finalizarea comenzii (302 la coș fără coș)
e așteptată și n-o scrie importul (o face pista L). Singurul fișier de la WordPress-ul pornit e `site/privat/mailpoet-export.json`
(randările MailPoet, când planul importului îl cere), făcut cu exportatorul în modul `doar_mailpoet` (doar acel fișier: nicio parolă,
nicio adresă; DEPLOY.md, „Exportul MailPoet pe același cont”); planul adoptării spune dacă l-a găsit și îl dă importului. Exportul
întreg și oglinda (pista M, „Mutarea de pe altă găzduire”) nu se folosesc aici: ar avea hash-urile parolelor și datele clienților
(stau doar în `~/domains/<domeniu>/site/export-wp*/`, 0700, niciodată în `privat/` al pachetului, în git sau în chat).
