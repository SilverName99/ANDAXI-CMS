# Pluginurile și licența

Un site primește **nucleul** (pagini, meniu, galerie, SEO, emailuri, formular de
contact, administratori) și **pluginurile** din contractul lui. Ce pluginuri are
un site hotărăște doar CRM-ul, printr-o licență semnată; clientul nu poate porni
nimic și nu vede nimic despre pluginurile pe care nu le are. **O singură excepție**
(hotărârea proprietarului, 30 noiembrie 2026): pagina **„Pluginuri”** din admin
(`/admin/pluginuri` și `/admin/pluginuri/{cheie}`, doar administratorul general), unde
se văd toate pluginurile de vânzare, cu prețul și starea lor (mai jos, „Pagina
Pluginuri”), doar pe site-urile unde proprietarul a pornit-o din CRM (comutatorul
„Pagina «Pluginuri» în adminul site-ului”, oprit implicit). Uneltele interne nu apar nici acolo. Meniul, Acasă, „Abonamentul tău”,
căutarea (în afară de titlul paginii) și site-ul public rămân sub regula de mai sus.

## Unde stă fiecare lucru

| Fișier | Ce e |
|---|---|
| `config/plugins.php` | **Catalogul**: pentru fiecare plugin numele, descrierea, de ce are nevoie, rutele, paginile, intrările din meniu, cronurile, tabelele. Plus ordinea meniului adminului, rutele împărțite între pluginuri, pachetele de abonament și licențele de dezvoltare ale celor patru site-uri existente și a site-ului WooCommerce mutat, `ateliere` (`licente_dev`, doar pentru teste). |
| `src/Support/Licenta.php` | Citirea și verificarea licenței (`storage/licenta/licenta.json`) și memoria „ultima bună”. |
| `src/Support/LicentaSincronizare.php`, `scripts/licenta-sincronizare.php` | Preluarea automată a licenței de la CRM (cronul la 5 minute și „Verifică acum” din Admin → Abonamentul tău); mai jos, „Preluarea automată”. |
| `src/Support/CrmClient.php` | Cererile spre CRM (licența, prețurile și abonamentul, cererea unui plugin): doar HTTPS, certificatul verificat, fără redirecționări, termene și mărime maximă, cheia ascunsă în mesaje. |
| `src/Support/AbonamentCrm.php` | Prețurile pluginurilor și abonamentul site-ului de la CRM (`crm-abonament.json`), cererea unui plugin și cererile notate pe site (`cereri-pluginuri.json`); mai jos, „Pagina Pluginuri”. |
| `src/Support/PaginaPluginuri.php`, `src/Http/Controllers/PluginuriController.php`, `views/admin/pluginuri.php`, `views/admin/pluginuri/`, `public/assets/js/admin/pluginuri.js` | Pagina „Pluginuri” din admin (`/admin/pluginuri`): ce arată (categoriile, starea, prețul, dependențele, pozele, regula R), detaliile, cererea. |
| `config/pluginuri-imagini.json`, `public/assets/img/pluginuri/` | Pozele pluginurilor de pe pagina „Pluginuri” (capturi cu date inventate) și manifestul lor; [ui/pluginuri-imagini.md](ui/pluginuri-imagini.md). Fără ele pagina merge, fără poze. |
| `tools/dev/test-pluginuri-pagina.php` | Testele paginii „Pluginuri”, cu un CRM simulat (poarta G-pluginuri). |
| `src/Support/Plugins.php` | Întrebările pentru tot codul: `activ`, `permiteInceput`, `vizibil`, `stare`; regula dependențelor; proprietarul unei rute; meniul. |
| `src/Http/rute.php` | Toate rutele site-ului (mutate din `public/index.php`). |
| `src/Http/GardaPluginuri.php` | Garda routerului: o rută a unui plugin care nu e pe site nu ajunge la controller. |
| `tools/dev/licenta.php` | Chei și licențe de test (dezvoltare). |
| `tools/dev/verifica-rute.php` | Verifică că fiecare rută are proprietar, că catalogul corespunde codului și că blocurile pluginurilor din șabloane închid HTML-ul pe care îl deschid. |
| `tools/dev/instantaneu-rute.php` | Instantaneul rutelor: ce face garda cu fiecare rută, meniul și cronurile, pe fiecare licență de test, față de fișierele din `tools/dev/instantanee/` (în git); plus regulile fixe care nu depind de catalog. |
| `tools/dev/test-pluginuri.php` | Testele: licența, garda, fiecare pachet parcurs pagină cu pagină (și cu browserul, inclusiv textul vizibil), „se oprește”, comparația cu codul de bază, la cerere fiecare plugin oprit pe rând. |
| `tools/dev/compara-cu-baza.sh` | Cu licența „toate” (sau, cu `--licenta=bioscem`, cu licența de dezvoltare a Bioscem, fără unealta internă), compară HTML-ul paginilor-cheie cu cel al codului Bioscem însuși (ultimul commit revizuit din `docs/de-portat.md`); diferențele voite sunt declarate explicit, cu motivul lor, și se scot înainte. Istoric: `--baza=f5ae5ea`, codul dinaintea pluginurilor. |
| `scripts/diagnostic.php --licenta` | Verificarea dinaintea unui deploy: licența se verifică cu cheia și site-ul din `.env`? Iese cu 1 dacă nu. Arată și dacă preluarea automată e configurată și ultima ei rulare. |
| `tools/dev/test-licenta-sincronizare.php` | Testele preluării automate, cu un CRM simulat (poarta G-lic). |
| `tools/dev/crawl-pachet.cjs` | Trecerea cu Playwright prin paginile unui pachet (DOM și text după JavaScript, ferestrele comenzilor și ale produselor, contul clientului, erori JS, captura meniului). |
| `tools/dev/test-seo.php` | Testele SEO pe fiecare pachet: sitemap, robots.txt, date structurate, redirecționări (niciodată pe adresele mereu deschise). Vezi [SEO.md](SEO.md). |

## Stările unui plugin

| Stare | Site | Admin | Cronuri și adrese de confirmare | Date |
|---|---|---|---|---|
| `pornit` | normal | normal | normal | — |
| `se_opreste` | nu începe nimic nou: checkout-ul se închide cu un mesaj, plățile cu cardul ale pluginului nu mai apar, nu se mai trimit linkuri de plată noi (detaliile, pe pluginuri, mai jos) | paginile rămân, ca să se termine ce e în curs (comenzi, rambursări, AWB-uri, plăți) | rulează cronurile care termină lucruri; nu rulează cele care pornesc ceva nou (emailurile de coș abandonat) | neatinse |
| `oprit` (sau lipsă din licență) | adresele pluginului dau 404 (pagina 404 a site-ului) sau duc unde scrie în licență | meniul lui dispare; adresa deschisă direct arată „Modulul nu este inclus în abonament” (403) | cronurile lui nu fac nimic; adresele de confirmare răspund **mereu** | **nu se șterg niciodată**; la repornire totul revine |

În cod:

```php
use App\Support\Plugins;

Plugins::activ('magazin');           // pornit
Plugins::permiteInceput('magazin');  // pornit: se poate începe ceva nou (comandă, plată, donație)
Plugins::vizibil('magazin');         // pornit sau se_opreste: meniuri și pagini, ca să se termine ce e în curs
Plugins::stare('magazin');           // 'pornit' | 'se_opreste' | 'oprit'
```

Nucleul (`'nucleu'`) e mereu pornit. O cheie greșită în cod dă „oprit” și se
notează în jurnal; `verifica-rute.php` prinde cheile greșite din cod înainte.

**Datele cu păstrare legală ale unui plugin oprit** (WP-26, decizia OD-51 = b): un
plugin oprit nu arată nimic în admin, dar rândurile lui rămân. Când clientul le cere
(comenzile pentru contabilitate, acordurile GDPR semnate, donațiile), ANDAXI rulează
pe server `php scripts/exporta-date-legale.php --ce=comenzi|acorduri_gdpr|donatii
[--din=AAAA-LL-ZZ]` (oricare ar fi starea pluginului; citește tabelele direct). Scriptul
scrie un CSV în `storage/export/` (drepturi 0600) și afișează doar numărul de rânduri
și un link `/_andaxi/export/<token>`, bun o singură dată, 24 de ore; fișierul se șterge
după descărcare, iar unul expirat la următoarea rulare, la următoarea cerere spre
`/_andaxi/export/…`, la prima cerere a zilei, la `migreaza.php --aplica` (deploy) și din Dashboard. Pe disc stă doar hash-ul tokenului; fără un token valabil adresa
dă 404. În admin nu apare nimic (App\Support\ExportDateLegale).

**Dependențele** („are nevoie de” din catalog): un plugin nu poate fi mai pornit
decât pluginurile de care are nevoie. Dacă una e oprită, e tratat ca oprit. Dacă
una se oprește, se oprește și el: altfel, de exemplu, livrarea FAN ar dispărea
exact când magazinul își termină comenzile. O listă în listă înseamnă „cel puțin
unul dintre” (linkul de plată merge cu oricare plată cu cardul).

## Licența

`storage/licenta/licenta.json` (sau în dosarul din `LICENTA_DOSAR`):

```json
{
    "site": "bioscem",
    "emisa_la": "2026-10-18T09:15:02Z",
    "versiune": 17,
    "pluginuri": {"catalog": "pornit", "magazin": "se_opreste"},
    "redirectionari": {"blog": "/"},
    "semnatura": "<Ed25519, base64>"
}
```

- `pluginuri`: doar ce nu e oprit; o cheie lipsă = oprit; o cheie pe care codul
  nu o cunoaște se ignoră (o licență mai nouă decât codul nu strică nimic).
- `redirectionari` (opțional): unde duc adresele publice (GET) ale unui plugin
  oprit, în loc de 404. Doar căi din același site (`/…`).
- **Semnătura**: Ed25519 (sodium), separată de conținut, peste
  `"andaxi-licenta-v1\n"` + JSON-ul canonic al tuturor câmpurilor în afară de
  `semnatura`: cheile obiectelor sortate după octeți (UTF-8), fără spații, fără
  escape la `/`, la diacritice și la U+2028/U+2029; numerele doar întregi (fără
  zecimale). Cu aceste reguli, `JSON.stringify` cu cheile sortate dă exact același
  text (testul compară cu Node, inclusiv o cale cu diacritice și U+2028). Așa
  ordinea câmpurilor și spațiile din fișier nu contează, dar orice valoare schimbată da.
- **Cheia publică** a CRM-ului: `LICENTA_CHEIE_PUBLICA` (base64 sau base64url, 32
  de octeți); mai multe, separate prin virgulă, cât timp se schimbă cheia.
  `LICENTA_SITE`: identificatorul site-ului; o licență pentru alt site se respinge.

Reguli la fiecare cerere (verificarea durează câteva zeci de microsecunde):

1. `licenta.json` bună și cu `versiune` ≥ cea a ultimei bune → se folosește și
   devine `licenta-buna.json`.
2. Semnătură greșită sau lipsă, alt site, JSON stricat, versiune mai mică → se
   ignoră; rămâne `licenta-buna.json`.
3. **Nicio licență nu se verifică acum, dar site-ul a avut una** (cheia publică sau
   `LICENTA_SITE` greșite în `.env`, cheia CRM schimbată fără site, sodium lipsă,
   fișierele șterse) → site-ul merge mai departe cu **ultima licență aplicată**,
   ținută în `stare-aplicata.json` (conținutul verificat atunci, fără semnătură).
   Nimic nu se oprește: magazinul primește comenzi, cronurile BT/ERP/FAN își
   termină plățile și AWB-urile. Jurnalul spune motivul, iar în admin apare o notă
   neutră („Licența site-ului nu a putut fi verificată… contactați ANDAXI”).
4. Nicio licență, niciodată (site nou, fără `stare-aplicata.json`) → doar nucleul,
   iar în admin apare „Licența lipsește”. Cronurile pluginurilor ies atunci cu
   **codul 2** (o problemă de rezolvat, vizibilă în monitorizarea cronurilor), nu
   cu 0 ca atunci când licența oprește un plugin.

**Înainte de a urca o versiune nouă de cod pe un site** (mai ales prima dată, pe
Bioscem): `php scripts/diagnostic.php --licenta` arată licența, problemele ei și
stările pluginurilor și iese cu 1 dacă nicio licență nu se verifică cu cheia și
site-ul din `.env`. Un site nou, cu codul urcat înaintea licenței, ar merge doar
cu nucleul (magazinul ar da 404).

Fiecare problemă se scrie **o singură dată** în `storage/logs/pluginuri.log`
(nu la fiecare cerere), la fel orice schimbare de stări. La o schimbare de stări
se golește memoria rapidă a paginilor; în plus, amprenta stărilor face parte din
cheia ei, deci o pagină randată sub alte stări (de exemplu chiar în clipa
schimbării) nu se mai servește. Cererile primite la adresele de confirmare ale
unui plugin oprit se notează tot acolo, **o dată pe zi pentru fiecare adresă**
(pixelul unui newsletter vechi sau un robot nu umplu discul); ce s-a notat azi
stă în `storage/logs/pluginuri-azi.json`.

**Dosarul licenței fără drept de scriere**: stările se aplică oricum (din
`licenta.json`), dar nu se poate ține minte nimic: problema se scrie în jurnal o
dată pe zi, în admin apare nota „Licența site-ului nu poate fi salvată pe server”,
harta site-ului nu se mai reface singură, iar momentul intrării în „se oprește”
se ia din data emiterii licenței.

**`stare-aplicata.json`** (scris de site, nu de CRM): amprentele stărilor și ale
mesajelor, stările efective, de când e fiecare plugin în „se oprește”
(`se_opreste_din`, folosit de ERP) și ultima licență aplicată (pentru regula 3).
Cine poate scrie în `storage/` poate schimba și codul, deci fișierul nu e semnat.

### Preluarea automată

Licența nu mai trebuie generată, descărcată și urcată de mână: site-ul o ia singur de la CRM. Omul bifează pluginul în
CRM (Site-uri → site-ul → Salvează); CRM-ul semnează pe loc licența următoare (versiunea +1) și o ține ca licența
curentă a site-ului; site-ul o preia în cel mult 5 minute (sau imediat, cu „Verifică acum”).

- **Cine cere:** cronul `scripts/licenta-sincronizare.php` la 5 minute (prin `bin/platforma`, [DEPLOY.md](DEPLOY.md),
  „Cronurile”) și butonul **Verifică acum** din Admin → Abonamentul tău (doar administratorul general, cu jetonul
  formularului; `POST /admin/abonament/verifica`). Amândouă cheamă `App\Support\LicentaSincronizare::ruleaza()`; un
  lacăt (`storage/licenta/.sincronizare.lock`) face ca doar unul să lucreze odată.
- **Ce cere:** `GET LICENTA_URL` (`https://crm.andaxi.ro/api/site/licenta`) cu `Authorization: Bearer LICENTA_CHEIE`
  (cheia site-ului din CRM), ambele din `.env`-ul site-ului. CRM-ul răspunde cu fișierul semnat, neschimbat.
- **Ce acceptă** (toate, altfel nimic nu se schimbă): semnătura Ed25519 se verifică cu `LICENTA_CHEIE_PUBLICA`
  (aceeași verificare `Licenta::verifica` ca pentru un fișier urcat de mână) și licența e pentru acest site
  (`LICENTA_SITE` = `site`-ul licenței de acum); `versiune` ≥ cea de acum (licența folosită sau, dacă acum nu se
  verifică niciuna, ultima aplicată din `stare-aplicata.json`), iar aceeași versiune doar cu exact același conținut:
  nicio întoarcere la o listă veche, nicio reluare. Licența nu are dată de expirare (nici urcată de mână): e bună
  până vine una mai nouă.
- **Doar HTTPS**, cu certificatul verificat, fără să urmeze redirecționări, cel mult 256 KB; `http://` doar spre
  `127.0.0.1`/`localhost` (testele). O adresă cu `user:parola@` e refuzată.
- **Cum scrie:** `Licenta::instaleaza($json)`, cu drepturile 0660 ale unei licențe puse de mână: fișier temporar în același dosar + `rename`, deci nimeni nu
  citește o licență pe jumătate (testul o verifică cu un cititor în buclă). Apoi stările se aplică pe loc
  (`Plugins`: `stare-aplicata.json`, jurnalul pluginurilor, golirea memoriei paginilor), exact ce ar face prima cerere
  după un fișier urcat de mână.
- **La eșec** (CRM-ul căzut, HTTP 401/404/429/500, un răspuns respins, disc fără drept de scriere): licența de acum
  rămâne, site-ul merge mai departe. Motivul ajunge în `storage/licenta/sincronizare.json` (0660; îl arată
  Abonamentul tău și `diagnostic.php --licenta`) și în `storage/logs/licenta-sincronizare.log` (o schimbare, sau
  același eșec cel mult o dată pe oră). Cheia nu se scrie nicăieri.
- **Ieșirea cronului:** 0 licență nouă sau la zi, 1 un răspuns respins sau CRM-ul care nu răspunde, 2 preluarea
  neconfigurată.
- **Prețurile și abonamentul** (pagina „Pluginuri”, mai jos): după licență, dacă preluarea e configurată și nu rulează alta,
  cronul și „Verifică acum” cer și `GET …/api/site/abonament` (`AbonamentCrm::sincronizeaza`), separat de licență: un eșec
  acolo se notează în jurnal (rândurile încep cu `abonament:`) și pe rândul `Prețuri și abonament: …` din ieșirea cronului,
  dar nu schimbă nimic la licență, nici mesajul lui „Verifică acum”, nici codul de ieșire.

**La fel ca un fișier urcat de mână.** Licența preluată trece prin aceleași reguli (1–4 de mai sus) și același cod.
Un plugin pornit astfel:

- **Pașii de activare** (`config/activari.php`: pagina `/acorduri-gdpr`, pragul `erp_trimite_din` al ERP-ului) rulează
  ca azi, la prima cerere web de după (`Activari::laCerere`) sau la următorul `erp-sync.php`, o singură dată pe bază
  și doar pe o bază la zi cu migrările (garda). Cronul preluării nu atinge baza.
- **Migrările:** schema nu depinde de pluginuri (fiecare site are toate tabelele, oricare ar fi licența), deci un plugin
  pornit nu cere nicio migrare. Doar un plugin care vine cu o **versiune nouă de cod** (o migrare nouă) cere
  actualizarea obișnuită (`deploy/actualizeaza.sh`, care rulează `migreaza.php --aplica`); până atunci garda ține
  pașii de activare în așteptare, ca la un fișier urcat de mână.
- **Oprirea** unui plugin din CRM e tot o licență nouă (lista fără el, versiunea +1); datele lui nu se șterg. Pentru un
  plugin cu bani rămâne regula: întâi „se oprește”.

Cheia site-ului din CRM nu e ancora de încredere: o cheie furată lasă pe cineva doar să citească licența acelui site
(care nici nu e secretă). Semnătura e cea care contează; fără cheia privată a CRM-ului nu se poate face o licență pe
care site-ul s-o accepte.

### Vector de test (pentru CRM)

Cheia privată din sămânța de 32 de octeți `0x01` repetat:

- cheia publică: `iojj3XQJ8ZX9UtstPLpdcspnCb8dlBIb83SIAbQPb1w=`
- conținut: `{"site":"exemplu","emisa_la":"2026-10-18T09:15:02Z","versiune":17,"pluginuri":{"magazin":"se_opreste","catalog":"pornit"}}`
- mesajul semnat: `andaxi-licenta-v1\n{"emisa_la":"2026-10-18T09:15:02Z","pluginuri":{"catalog":"pornit","magazin":"se_opreste"},"site":"exemplu","versiune":17}`
- semnătura: `v+hUHsCMbP45/pNdtfuQAaesPpyOrrAYGaEY5pso+siktOE3kuICn/2284CZX5iL3ibD0WWlpYQEQDJIS2x6DA==`

Aceeași semnătură iese din PHP (`sodium_crypto_sign_detached`) și din Node
(`crypto.sign(null, …)`); `test-pluginuri.php` verifică vectorul.

## Garda rutelor

Fiecare rută din `src/Http/rute.php` are un proprietar în catalog:

- `rute_admin`, `rute_publice`: tipare exacte (`/admin/settings/erp`) sau prefixe
  (`/admin/coupons/*` = ruta și tot ce e sub ea), opțional cu metoda în față
  (`POST /admin/users/import-backup`). Câștigă declarația cea mai precisă:
  exactă înaintea prefixului, cu metodă înaintea celei fără, prefixul mai lung
  înaintea celui mai scurt (`/admin/products/reviews/*` al recenziilor bate
  `/admin/products/*` al catalogului);
- `rute_mereu_deschise`: adresele la care răspund procesatorii de plăți, ERP-ul
  sau linkurile din emailurile deja trimise (webhook-uri Stripe, EuPlătesc, BT,
  notificările ERP, întoarcerea de la bancă, dezabonarea din newsletter). Ajung
  la controller oricare ar fi starea pluginului, ca nicio plată sau notificare
  pornită să nu se piardă (Stripe oprește un webhook după zile de erori);
- `rute_conditionate`: proprietarii rutelor cu o condiție (`Router::CONDITII`, de
  exemplu `['magazin_wc' => ['/product/*', '/my-account/*']]`, rutele magazinului
  WooCommerce, [MAGAZIN-WC.md](MAGAZIN-WC.md)). Contează doar pe un site cu
  condiția lor; pe celelalte, adresele lor ajung la pagina generală și rămân ale
  nucleului (aceleași linkuri, aceeași gardă, aceleași pagini din bază).
  `verifica-rute.php` cere ca o astfel de declarație să câștige doar pe rute cu
  aceeași condiție. Rutele magazinului și ale conturilor CMS-ului au condiția
  inversă, `fara_magazin_wc` (pe un site cu magazinul WooCommerce nu există), dar
  proprietarii lor rămân cei din `rute_publice`;
- `pagini`: pagini din baza de date ale unui plugin (`acorduri-gdpr`), servite de
  ruta generală `/{slug*}`;
- `rute_impartite`: rutele folosite de mai multe pluginuri, al căror proprietar
  depinde de un parametru (de exemplu `/admin/emails/newsletters?tab=ecommerce` e
  al magazinului, `?tab=templates` al newsletterului, `?tab=contact_forms` al
  nucleului). Se pot da și liste „oricare dintre”: pagina Setări plăți se vede
  dacă e pe site magazinul sau oricare plată, Încercări de înregistrare și comandă (încercările de
  înregistrare și de comandă) dacă e pe site magazinul sau conturile de clienți.
  Acțiunile în masă din comenzi (`POST /admin/orders/bulk`) sunt ale magazinului,
  dar „AWB” e a livrării FAN, iar „Retrimite în ERP” a ERP-ului.

Ce face garda cu o rută a unui plugin care nu e vizibil:

- admin: „Modulul nu este inclus în abonament” (403), în aspectul adminului;
  nelogat, la login, ca orice pagină de admin;
- site: pagina 404 a site-ului (pagina „404” din admin, dacă e publicată), sau
  redirecționarea din licență, doar dacă duce la o pagină care se vede pe site
  (o redirecționare spre pagina altui plugin oprit dă 404: fără bucle, fără 302
  spre un 404); `/api/…` primesc un 404 scurt în JSON, `{"ok":false,"message":"Pagina nu a fost găsită.","error":"Pagina nu a fost găsită."}`
  (textul și în `error` din WP-12, X6: aplicațiile care vorbesc cu site-ul, de exemplu aplicația Windows a
  fișierelor din cloud a Biovitality, citesc doar `error`);
- adresele mereu deschise: ajung la controller (se notează în jurnal o dată pe zi
  pe adresă). Controllerul procesează ce vine de la procesator sau dintr-un email
  trimis (plata semnată, linkul semnat); fără pluginul pe site, unei cereri care
  nu e a lor îi răspunde cu pagina 404: întoarcerea EuPlătesc
  (`POST /checkout/succes/…`) fără rezultat semnat, `/checkout/bt/retur` fără
  plata pornită din sesiunea vizitatorului, dezabonarea și linkul de urmărire din
  newsletter cu semnătură greșită.

O rută nouă fără proprietar face `tools/dev/verifica-rute.php` să pice.

## Meniul și dashboard-ul

Meniul adminului se construiește din catalog (`meniu_admin` = ordinea grupurilor,
iar fiecare plugin își declară intrările cu grupul și ordinea). Intrările
pluginurilor care nu sunt vizibile lipsesc; un grup rămas gol nu apare. Peste
asta se aplică, ca înainte, rolurile adminilor. Din WP-30 (faza D) grupurile sunt
cele opt ale adminului refăcut: Acasă, Comenzi, Produse, Clienți, Marketing,
Conținut, Rapoarte, Setări ([ARHITECTURA-ADMIN.md](ARHITECTURA-ADMIN.md)); un grup
cu o singură intrare vizibilă apare ca link, cu numele intrării. Ce trimite și ce
citește fiecare pagină de admin (inclusiv linkurile meniului) îl păzește contractul
adminului (`tools/dev/contract-admin.php`, poarta G-admin), pe patru roluri și trei
licențe; instantaneele rutelor (G-rute) arată meniul fiecărei licențe.

Dashboard-ul arată cardurile și listele doar pentru pluginurile vizibile
(Produse = catalog; Comenzi și „Comenzi recente” = magazin; Utilizatori și
„Utilizatori recenți” = conturi de clienți).

## Punctele de legătură și conținutul pentru membri (WP-24)

**Punctele de legătură** (`App\Support\Hooks`, din vertij VT-X2, port-vertij §4.2): nucleul cheamă un punct,
un plugin se agață de el dintr-un singur loc, `config/hooks.php` (din 9 noiembrie 2026 și `membri`, `donatii`, portate
din vertij: mai jos). O agățare contează doar cât pluginul ei e vizibil (sau, cu `'stare' => 'activ'`, doar pornit); fără
agățări, nucleul se poartă exact ca înainte. Punctele și locul lor: `inregistrare.formular` (formularul de
înregistrare din contul clientului; și `{{auth_form}}`, WP-25), `inregistrare.valideaza` / `inregistrare.cont_existent` /
`inregistrare.dupa_creare` (`accountRegister`: înainte de creare, adresa care are deja cont, după creare — o
redirecționare a pluginului înseamnă fără logare automată), `cont.taburi` și `cont.antet` (pagina contului, WP-25; o
statistică poate avea și `cheie`), `cont.stare` (doar pagina contului cu antet, tema → `pagina_cont: antet`: insigna de sub nume
și cardul de stare din „Profilul meu”),
`continut.membru_activ` și `continut.nota` (poarta de mai jos), `editor.pagina.campuri` / `editor.articol.campuri`
(câmpurile din editorul paginii și al articolului), `utilizator.sters` (din Admin → Utilizatori și din „Șterge contul”,
înaintea ștergerii, în aceeași tranzacție), `layout.final_body` (înainte de `</body>` pe paginile publice),
`plugin.lucruri_in_curs` (pentru lucrurile în curs, WP-27), `layout.inceput_body` (imediat după `<body>` pe paginile publice:
bannerul pluginului `campanii`), evenimentele pentru automatizări (26 nov 2026, pluginul `automatizari`, doar pornit):
`newsletter.abonare_confirmata`, `newsletter.eticheta_adaugata`, `cont.creat`, `comanda.plasata`, `comanda.status` (mai jos,
„Automatizări newsletter”), apoi (30 nov 2026) cele ale membrilor: `membri.decizie` (cererea de membru aprobată sau respinsă, o
singură dată pe cerere) și `membri.cotizatie` (o cotizație plătită prin Stripe sau luni acordate din admin), și ale donațiilor:
`donatii.platita` (o donație trecută în „paid”, o singură dată pe rând), `donatii.luna_esuata` (o lună neîncasată, pe un rând nou)
și `donatii.abonament_oprit` (o donație lunară trecută acum în „oprită”, `cerere` sau `plata`; nu la ștergerea contului). În dezvoltare (`APP_ENV=local`), `CMS_DEV_HOOKS` poate da un
fișier cu agățări de probă (`tools/dev/test-porturi-vt-gr.php`).

**Conținutul pentru membri** (`App\Support\AccesMembri`, migrarea `nucleu/0034`): o pagină sau un articol cu
`requires_active_account = 1`. Cu pluginul `membri` oprit sau lipsă, rândul nu există pentru nimeni: 404 (API: JSON
404), lipsește din `/blog`, din API-ul listei, din `{{latest_posts}}`, `{{category_*}}`, articolele similare, numărătorile
categoriilor, iar linkurile spre el pleacă din pagini (ca ale unui plugin oprit, `Plugins::adresaVizibila`). Cu `membri`
pornit sau „se oprește”: un membru activ (agățarea `continut.membru_activ`) îl vede; oricine altcineva primește nota
„acces restricționat” (403, `noindex, nofollow`, fără cache; a pluginului prin `continut.nota`, altfel a nucleului), iar în
liste rămâne doar titlul și rezumatul scris (`is_locked`, fără text). Harta site-ului și `{{next_event_*}}` nu-l iau
niciodată. Editoarele scriu fanionul doar când formularul trimite `requires_active_account_present=1` (câmpul îl
adaugă pluginul); altfel valoarea salvată rămâne. Pe o bază nemigrată coloana lipsește și nimic nu e restricționat.

## Dincolo de rute: ce mai ascunde site-ul

Garda oprește adresele; restul îl fac câteva mecanisme comune, apoi verificări
puse exact în locurile unde începe ceva nou:

- **Linkurile și formularele** spre paginile unui plugin ascuns se scot din HTML-ul
  gata făcut, și pe site (antetul, meniul și subsolul scrise de client în
  Design, conținutul paginilor), și în admin (butoanele dintre pagini, tab-urile).
  `Plugins::filtreazaLinkuri()` întreabă routerul cine e proprietarul fiecărei
  adrese; un `<li>` rămas gol **din cauza filtrului** și o listă golită așa dispar
  și ele. Listele și elementele goale scrise așa de client (de umplut din
  JavaScript, separatoare de meniu) rămân neatinse. Conținutul din `<script>`,
  `<style>` și `<textarea>` nu se atinge. Cu toate pluginurile care au cod pe
  site filtrul nici nu rulează; uneltele interne (migrarea din WordPress) nu
  contează aici, deci nici licența de dezvoltare a Bioscem, fără ele, nu-l pornește.
- **Codurile din pagini** (`{{shop_catalog}}`, `{{latest_posts:3}}` …) ale unui
  plugin ascuns se scot din pagină (`Plugins::curataTokenuri`, lista lor e în
  catalog la „tokenuri”); în editorul de pagini nu mai apar în lista de coduri.
- **Harta site-ului** (`/sitemap.xml`) se construiește din bază la fiecare cerere,
  doar cu paginile pluginurilor de pe site: produsele, categoriile, mărcile și
  etichetele cu catalogul, articolele cu blogul, paginile din bază ale unui plugin
  (coș, checkout, acorduri GDPR…) doar cu pluginul lor. O copie statică cu alt nume,
  dacă există, se reface la prima cerere de după o schimbare de stări.
- **Datele structurate** (JSON-LD): firma și site-ul pe prima pagină (nucleu);
  firimiturile pe produs și categorie (catalog); `Product` cu `Offer` doar cu
  magazinul pornit (fără magazin nu se văd prețuri), stele doar cu pluginul de
  recenzii; un produs fără ofertă și fără recenzii nu primește deloc `Product`
  (Google l-ar raporta ca eroare); livrarea și returul doar cu magazinul pornit și cu
  condițiile din datele site-ului. Detalii în [SEO.md](SEO.md).
- **Livrarea 2 SEO** (WP-R, de ce stă unde stă): titlurile, numele magazinului din titluri
  (Setări magazin → SEO Google), etichetele de distribuire (`og:*`, `twitter:card`), poza
  de distribuire `/og/…` și logo-ul WebP din antet sunt ale **nucleului**, fiindcă orice
  site are pagini și antet; adresele `/categorie/{slug}`, rescrierea linkurilor vechi spre
  categorii și câmpurile SEO ale categoriilor și mărcilor sunt ale **catalogului** (fără
  catalog, linkurile din antet rămân cum le-a scris adminul); fluxul Merchant, livrarea și
  returul pentru Google și avertismentul pe produs sunt ale **magazinului** (au prețuri sau
  țin de coș și de comandă).
- **Redirecționările SEO** (adresa unică, adresele vechi ale site-ului) nu ating
  niciodată adresele mereu deschise ale pluginurilor: lista lor se ia din catalog
  (`rute_mereu_deschise`), deci un plugin nou cu un webhook își declară adresa acolo
  și e exclus automat (`verifica-rute.php` verifică). O adresă veche care ar duce la
  pagina unui plugin ascuns rămâne 404.
- **Lista de pagini** din admin și lista „Pagini” din constructorul de meniu nu mai
  arată paginile pluginurilor ascunse (coș, checkout, blog …). Paginile rămân în
  bază, neatinse.
- **Paginile de setări** care amestecă pluginuri (Setări magazin, Setări plăți) arată
  doar secțiunile pluginurilor de pe site, iar la salvare nu ating setările
  pluginurilor ascunse (bifa și datele lor rămân pentru o repornire).
- **Cronurile** pluginurilor care nu au voie să ruleze ies imediat, cu cod 0 și o
  singură linie („Pluginul … nu este pornit pe acest site; nu fac nimic.”); fără
  nicio licență, cu codul 2 („Licența site-ului lipsește…”).
- **Editoarele din admin**: editorul de pagini nu mai calculează și nu mai pune în
  sursa paginii previzualizarea codurilor pluginurilor ascunse (catalogul cu
  produsele, coșul, checkout-ul cu procesatorii, contul clientului, formularul de
  recenzii, acordurile GDPR); în previzualizările rămase, punctele, cuponul și
  procesatorii de card apar doar cu pluginurile lor. Constructorul de șablon de
  produs nu mai oferă prețul, cantitatea, butonul de coș și nota de sub el fără
  magazin, nici codurile și tab-ul de recenzii fără recenzii (și previzualizarea
  nu le mai arată).
- **API-urile catalogului** (`/api/shop/catalog`, `/api/products/best-sellers`,
  produsele similare din pagina de produs) nu mai dau numărul și media
  recenziilor fără recenzii, nici cantitățile vândute fără magazin; fără magazin,
  „cele mai vândute” vin din ordinea catalogului (etichetele, apoi cele mai noi),
  iar „Popularitate” nu mai ține cont de vânzări.
- **robots.txt** pomenește doar adresele pluginurilor de pe site (fiecare regulă din
  `App\Support\Robots::DISALLOW` are pluginul ei; ale nucleului, inclusiv `/_andaxi/`, sunt pe orice site).
- **Adresele platformei** (`/_andaxi/*`, azi pingul `GET /_andaxi/ping`; [DEZVOLTARE.md](DEZVOLTARE.md), „Unde
  scrie codul”) sunt ale nucleului (`nucleu.rute_publice`), deci răspund în orice licență.
- **Emailurile** unui plugin pleacă doar cu pluginul lui (vezi mai jos).
- **Textele care pomenesc alt plugin** se adaptează: explicațiile din comenzi, din
  Setări plăți, din fișa produsului sau din pagina ERP care spun „pleacă în ERP”,
  „se generează AWB-ul”, „returnează punctele”, „rămân pe EuPlătesc” își pierd
  bucata respectivă când pluginul nu e pe site (în `views/admin/orders.php`, de
  exemplu, prin `$cuErp('text cu ERP', 'text fără ERP')`). Datele vechi rămân așa
  cum s-au întâmplat: o comandă veche arată în continuare „Reducere cupon (COD)”,
  „Card BT” sau „ID tranzacție EuPlătesc”, ca totalul și istoricul să se lege.
- **Titlul pus de client chiar înaintea unui cod** de plugin ascuns
  (`<h2>Din blog</h2>{{latest_posts:3}}`, doar spații între ele) pleacă odată cu
  codul.
- **Etichete care depind de un plugin**: o intrare de meniu poate avea
  `eticheta_fara` și `icon_fara` (`'Setări magazin'` devine `'Setări site'` fără
  magazin, iar coșul de lângă „Trimite email test” devine un plic); la fel
  titlul paginii și tab-ul „Pagini magazin” / „Pagini site”. Și un grup din
  `meniu_admin` le poate avea (WP-26, GR-14c). Din WP-30 niciun grup nu mai are nevoie:
  „Produse” e un grup al lui oricum, iar pe un catalog fără magazin „Cereri de ofertă” e
  singura intrare din „Comenzi”, deci apare ca link cu numele ei (OD-25).
- **Rolurile de administrator** legate de un plugin („Administrator magazin” fără
  catalog, „Administrator Blog” fără blog) nu se mai oferă în Administratori; un
  administrator care are deja rolul îl păstrează la salvare (câmp ascuns). După
  login, fiecare rol ajunge pe prima lui pagină care e pe site
  (`Auth::defaultPathForRole`), nu pe „Modulul nu este inclus în abonament”.
- **Setările ascunse se păstrează la salvare**: pe lângă Setări magazin și Setări
  plăți, și rândurile cu puncte din Coș flotant, bifa „încasează la aprobarea din
  ERP” a BT și restricția unui cupon pe utilizatori (fără conturi de clienți)
  rămân în bază neatinse.

Cu licența „toate” și cu licența de dezvoltare a Bioscem (lista explicită din
`licente_dev`, fără unealta internă) nimic din toate acestea nu schimbă vreun octet:
paginile-cheie (prima pagină, produs, coș, checkout, contul clientului, linkul de plată,
dashboard, comenzi cu fereastra comenzii, produse, clienți, cupoane, setări,
coșul flotant, administratori, emailuri, editorul de pagini, pe patru roluri de
admin), pagina pe care ajunge fiecare rol după login, sitemap-ul și harta adreselor
vechi se compară cu **codul Bioscem însuși**, la ultimul commit revizuit
(`compara-cu-baza.sh`, cu datele site-ului din `site-uri/bioscem/`). Singurele
diferențe sunt scrise una câte una, cu motivul lor, în `$deBioscem` din
`compara-cu-baza.php` și în `site-uri/bioscem/ce-se-schimba.md`: azi explicația
„Sitemap XML” din Setări magazin (pomenește și articolele) și locul regulii
`/cos-cumparaturi` în robots.txt, ambele din portarea generalizată a livrării 1 SEO, plus
rândul `Disallow: /_andaxi/` din robots.txt (WP-07); adresa nouă `/_andaxi/ping` (și cu „/” la sfârșit) e
declarată în `$coduriDeBioscem` (404 în Bioscem).

## Pașii de activare

Migrările fac aceeași schemă pe orice site, oricare ar fi pluginurile (OD-02), deci
un plugin nu-și face tabelele când pornește: le are deja. Ce mai pune un plugin pe
bază, o singură dată, când devine „pornit”, stă în `config/activari.php` (detaliile
în [MIGRARI.md](MIGRARI.md), „Pașii de activare ai pluginurilor”):

| Plugin | Pasul | Ce face |
|---|---|---|
| `acorduri_gdpr` | `pagina_acorduri_gdpr` | pagina `acorduri-gdpr` cu formularul, doar dacă nu există (nici ștearsă) |
| `erp` | `prag_trimitere_erp` | setarea `erp_trimite_din` = momentul pornirii, doar dacă lipsește |

Pașii rulează la prima cerere de după ce pluginul a devenit „pornit” (și în
`scripts/install.php`, `tools/dev/licenta.php`, cronul ERP), o singură dată pe bază,
doar pe o bază la zi cu migrările (pe una încă neadoptată sau în urma codului nu scriu
nimic și așteaptă `scripts/migreaza.php --aplica`): ce s-a făcut stă în setarea
`activari_pluginuri`. Un plugin trecut în „oprit” iese
de acolo, deci o repornire îi rulează pașii din nou; fiecare pas e idempotent (o
pagină care există nu se mai face, o cheie existentă nu se atinge). „Se oprește” nu
schimbă nimic. Fiecare pas rulat apare în Jurnal activitate („Plugin pornit: pas de
activare”, fără administrator). Un plugin nou care are conținut de pus pe bază își
scrie aici pasul, nu într-o migrare (migrările nu scriu conținut) și nu într-o
funcție chemată la fiecare cerere.

## Emailurile trimise și conținutul lor (nucleu)

Admin → Rapoarte → **Emailuri trimise** (`/admin/emails/newsletters?tab=history`, tabelul „Istoric trimitere email-uri”) are,
din 16 noiembrie 2026 (cererea proprietarului Biovitality, după un client care a văzut alt preț în checkout decât în emailul de
expediere), butonul **„Vezi”** pe fiecare rând: emailul se deschide în sertarul din dreapta **exact cum a plecat**, nu refăcut
din datele de azi. Codul: `App\Support\EmailContinut`, `App\Http\Controllers\IstoricEmailController`,
`views/admin/emails/istoric-vezi.php`, migrarea `nucleu/0067`; testul: `tools/dev/test-emailuri-trimise.php` (și în testul de fum).

- **Ce se păstrează.** Fiecare rând nou din `email_send_history` scris de `OrderMailer` (singurul loc care trimite emailuri:
  comenzile — comandă nouă, OP, procesare, expediere/AWB, livrare, anulare, ridicare, rambursare, fișierele comenzii —, linkul de plată, contul, resetarea
  parolei, confirmarea adresei, formularul de contact, cererile de ofertă, donațiile, membrii, coșul abandonat, confirmările și
  linkurile de dezabonare ale newsletterului, testele), trimis sau eșuat, primește în `email_send_bodies` HTML-ul exact dat
  furnizorului (SMTP, SendGrid, `mail()`), **comprimat** cu `gzcompress` (nivelul 6; un email de comandă de ~30 KB ajunge la
  ~5 KB). Partea text/plain a SMTP-ului e `OrderMailer::htmlInText` din același HTML, deci nu se păstrează separat: „Vezi” o
  arată calculată din el („Varianta text”). Peste 4 MB de HTML nu se păstrează nimic (`prea_mare`). O greșeală la păstrare
  nu oprește trimiterea; pe o bază fără migrarea `nucleu/0067` nu se păstrează nimic.
- **Ce nu se păstrează: newsletterele trimise.** O campanie pleacă la mii de abonați cu același conținut, deci rândurile
  `newsletter_campaign` nu au o copie fiecare: „Vezi” le arată din campanie (`newsletter_campaigns`, după `campaign_id` din
  `meta_json`; blocurile constructorului sau HTML-ul salvat, ca la trimitere; blocul „Articole blog” cu articolele publicate
  până la începutul trimiterii, ca la trimitere, nu cu cele de azi), cu subsolul de dezabonare al trimiterii, dar cu
  un loc gol (`#link-dezabonare-abonat`) în locul linkului personal al abonatului și fără pixelul și linkurile de urmărire.
  O campanie ștearsă: „Newsletterul a plecat dintr-o campanie care nu mai există…”. Newsletterul de test (un destinatar) se
  păstrează ca orice email.
- **Emailurile de dinainte** (fără rând în `email_send_bodies`): „Conținutul nu a fost păstrat (email trimis înainte de
  <data migrării `nucleu/0067` pe site>).”
- **Păstrarea limitată: 90 de zile** (`EmailContinut::ZILE_PASTRARE`). Conținutul mai vechi se golește (`html_gz` = NULL,
  `cleared_reason` = `retentie`; rândul rămâne, ca „Vezi” să spună „Conținutul a fost șters automat pe <data>: se păstrează
  90 de zile de la trimitere.”) la fiecare email nou și la fiecare deschidere a istoricului, câte cel mult 500 o dată (indexul
  `cleared_at, created_at`; fără cron nou). Pe un site cu ~150 de emailuri pe zi (~5 KB comprimat fiecare): ~0,75 MB pe zi, ~70 MB în total.
- **Izolarea.** HTML-ul emailului nu intră niciodată în pagina adminului. Sertarul încarcă fragmentul
  `GET /admin/emails/history/vezi?id=<rând>` (datele rândului, starea conținutului, varianta text escapată), cu emailul într-un
  `<iframe sandbox="">` (fără `allow-scripts`, fără `allow-same-origin`, fără formulare și ferestre) spre
  `GET /admin/emails/history/continut?id=<rând>`, care trimite emailul cu `Content-Security-Policy: sandbox; default-src 'none';
  img-src * data: cid:; style-src 'unsafe-inline' *; …; frame-ancestors 'self'` și `Referrer-Policy: no-referrer`: și deschis
  direct (Ctrl+clic pe „Vezi”, „Deschide emailul într-un tab nou”) rulează într-o origine opacă, fără scripturi. Imaginile și
  stilurile de pe alte site-uri din email se încarcă (fără Referer).
- **Cine vede.** Aceeași gardă ca pagina istoricului (`/admin/emails…`: administratorul general și cel de emailuri; magazinul,
  blogul și cloudul nu; nelogat: login). GET-uri doar de citire, fără jeton; `Cache-Control: no-store`, `noindex`.
- **Datele personale.** Conținutul are nume, adrese, comenzi: nu se scrie în niciun jurnal, nu iese din pagina de mai sus, iar
  pe copia de verificare tabelul vine **doar cu structura** (regulile Bioscem 26, `tools/verificare/reguli/bioscem.php`).
  Ștergerea unui cont (Admin → Utilizatori, „Șterge contul” din contul clientului) golește conținutul emailurilor trimise
  adresei lui și al emailurilor comenzilor plasate cu ea (și copiile adminului); ștergerea unui abonat (Liste abonați) pe al
  emailurilor trimise adresei lui (`cleared_reason` = `gdpr`; „Conținutul a fost șters pe <data>, odată cu datele
  destinatarului…”). Rândurile istoricului (destinatarul, subiectul) rămân, ca până acum. Codul nu are altă ștergere a datelor
  unui om (exportul `scripts/exporta-date-legale.php` doar citește).
- **Compararea cu Bioscem.** Butonul îl pune un script dintr-un singur bloc de sub tabel (lista id-urilor rândurilor, stilul,
  sertarul), între marcajele `em:istoric-vezi` (`$marcajePort` din `tools/dev/compara-cu-baza.php`): rândurile tabelului rămân
  octet cu octet cele din bază. Rândul din `site-uri/*/ce-se-schimba.md`.

## Limita zilnică a SMTP-ului (nucleu)

Cerută de proprietar pe 30 noiembrie 2026 (varianta recomandată): o căsuță de email de la găzduire trimite doar un număr mic
de emailuri pe zi, iar peste el refuză tot, deci și confirmarea unei comenzi. Când site-ul trimite prin **„Folosire SMTP”**
(Email-uri → Setări trimitere, cu serverul completat), pleacă cel mult **110 emailuri pe zi calendaristică**, ziua din ora
României (miezul nopții la București, oricare ar fi `APP_TIMEZONE` sau fusul serverului). Codul: `App\Support\LimitaSmtp`,
apelat din `OrderMailer` (singurul drum al emailurilor), `NewsletterService::sendCampaignNow`, `App\Support\BugetTrimitere`
(automatizările) și `EmailAutomation::sendDueAbandonedCartEmails`; migrările `nucleu/0083` și `magazin/0084`; poarta
`tools/dev/test-limita-smtp.php` (G-limita-smtp, și în testul de fum).

- **Se numără toate** emailurile care pleacă prin SMTP: comenzile și statusurile lor, resetarea parolei, confirmarea adresei,
  contul nou, formularul de contact, cererile de ofertă, chitanțele donațiilor și ale membrilor, anunțurile către
  administrator (BT iPay, cererile noi, pasul „Anunță-mă” al automatizărilor), testele, newsletterele, automatizările, coșul
  abandonat. Fiecare încercare se numără chiar înaintea serverului (și una respinsă: o căsuță o poate număra și ea).
- **Emailurile în masă se opresc la limită și continuă a doua zi, de unde au rămas**: campaniile newsletterului
  (cronul și „Trimite acum”), emailurile pașilor automatizărilor (și cele de serviciu, ale membrilor, donațiilor și
  conturilor: sunt tot emailurile unui pas, cu același drum, `BugetTrimitere::rezerva`; nu sunt chitanțe sau emailuri ale
  contului, deci nu „pleacă mereu”) și emailul clasic de coș abandonat (`scripts/abandoned-cart-emails.php`). Fiecare își rezervă locul **înainte** să atingă destinatarul; fără loc, lotul se
  oprește curat: campania rămâne „Se trimite” (nu „Oprit”, fără motiv de oprire), rularea automatizării rămâne la pasul ei,
  scadentă, coșul rămâne nemarcat. Nimic nu se pierde, nimic nu pleacă de două ori (un destinatar e atins doar cu locul luat),
  nimic nu ajunge „eșuat” din cauza limitei. A doua zi cronul (la 5 minute, `--seconds=240`) le ia de unde au rămas, în
  ordinea de dinainte. O campanie continuată a doua zi trimite tuturor aceleași articole în blocul „Articole blog”: cele
  publicate până la începutul trimiterii (un articol publicat între timp nu intră; produsele „Automat” se aleg însă din nou la
  fiecare lot).
- **Automatizările înaintea campaniilor**: în cronul newsletterului (`scripts/newsletter-campaigns.php`) automatizările trec
  primele, fiindcă țin de un moment (bun venit, după comandă, amintirea coșului), deci își iau primele locurile zilei;
  campaniile primesc ce rămâne. Scanările declanșatorilor din cron (coșurile, clienții inactivi și, din 30 nov 2026, cei ai
  membrilor, donațiilor și conturilor, `DeclansatoareServicii::scaneaza`, cel mult o dată pe oră) doar pun rulări în coadă,
  fără să trimită nimic și fără să ia din buget; emailurile lor pleacă în aceeași trecere, tot înaintea campaniilor și din
  același buget (`--per-run`), până la același termen (`--seconds`). Cu ziua plină, doar rulările ajunse la un email (și unul
  de serviciu) așteaptă ziua de mâine (neatinse, cu scadența lor, deci în aceeași ordine); celelalte merg mai departe în aceeași trecere (așteptările, condițiile, etichetele, listele,
  codurile de reducere și „Anunță-mă”). Ordinea e doar într-o trecere: ce au luat campaniile în trecerile de mai devreme ale
  zilei rămâne luat (nu există locuri ținute deoparte pentru automatizări). Emailul clasic de coș abandonat are cronul lui
  (al magazinului), cu rezervarea lui atomică pe coș: nu intră în ordinea asta. O singură rulare a lui lucrează odată (lacăt
  `GET_LOCK` pe bază, ca la campanii): una pornită cât cea de dinainte încă trimite (un server de email lent) iese fără să atingă
  nimic și scrie `ruleaza_deja=da` în ieșire; altfel două rulări citeau aceleași coșuri, iar clientul primea emailul de două ori
  (două locuri din zi).
- **Un email de coș abandonat care eșuează** (serverul îl refuză, adresa e greșită) se reîncearcă la rulările următoare ale
  cronului de cel mult **3 ori în total**, ca trimiterile campaniilor și ale automatizărilor; fiecare încercare ia un loc din
  zi. Apoi coșul nu se mai ia: rămâne netrimis, cu ultima eroare în `cart_abandonments.abandoned_email_error` și
  `abandoned_email_attempts` = 3 (`EmailAutomation::INCERCARI_COS_ABANDONAT`, migrarea `magazin/0084`). Adminul vede
  fiecare încercare eșuată în Emailuri trimise (tipul `abandoned_cart`, statusul `failed`, cu eroarea); un ecran care să arate
  starea emailului pe coș nu există. Fără coloană (migrarea nerulată) cronul trimite ca înainte, fără plafon. Plafonul ține și
  cu rulări suprapuse ale cronului (lacătul de mai sus): un coș nu ajunge la 4 încercări.
- **Emailurile obișnuite pleacă mereu**, și peste limită (se numără și ele): un client nu rămâne fără confirmarea comenzii,
  fără linkul de resetare sau fără confirmarea adresei. La fel anunțurile către administrator, și pasul „Anunță-mă” al
  automatizărilor: pleacă și cu ziua plină, fără loc rezervat (`OrderMailer` îl numără la plecare, câte unul pe destinatar);
  îl opresc doar bugetul și timpul trecerii.
- **Adminul**: în Setări trimitere, sub câmpurile SMTP, „Azi: 37 din 110 emailuri (limita zilnică pentru SMTP)” (și „Limita
  de azi e atinsă.”), cu ce se oprește și ce nu; în lista newsletterelor, o campanie oprită de limită are „în curs 103/150 ·
  continuă mâine”; în builderul newsletterului, pasul „Trimite” arată estimarea pentru listele alese („La 110 emailuri pe zi
  (limita zilnică pentru SMTP), cei 480 de abonați primesc newsletterul în aproximativ 5 zile: azi pleacă 73, restul singur, în
  zilele următoare.”; câmpul `estimare_smtp` din `POST /admin/emails/builder/verificare`), iar o campanie în curs, „Limita
  zilnică pentru SMTP (110 emailuri) e atinsă azi, așa că restul pleacă mâine”; „Trimite acum” cu limita atinsă spune că
  abonații îl primesc de mâine, automat. Ieșirea cronului newsletterului are rândul `Limita SMTP: azi=N/110`, iar a cronului
  de coș abandonat `limita_zilnica_smtp=atinsa` când s-a oprit la limită.
- **Cine o schimbă**: doar agenția, pe server: `SMTP_LIMITA_ZILNICA=<număr>` în `.env`-ul site-ului (`0` = fără limită; altă
  valoare decât un număr = 110; [DEPLOY.md](DEPLOY.md), „Limita zilnică a SMTP-ului”). Nu e o setare în admin.
- **Unde nu se aplică**: SendGrid; SMTP ales, dar fără server (emailurile pleacă prin `mail()`-ul găzduirii, nu prin căsuță;
  lista de verificare a newsletterului avertizează deja); copia de verificare (are limita ei de 100 pe zi). Acolo nimic nu se
  numără și nimic nu se oprește, ca înainte.
- **Numărătoarea**: tabelul `email_trimise_zilnic` (`zi` cheia, `trimise`, `actualizat_la`), un rând pe zi. Un email obișnuit:
  `INSERT … ON DUPLICATE KEY UPDATE trimise = trimise + 1`; o rezervare în masă: un singur `UPDATE … SET trimise = trimise + n
  WHERE zi = azi AND trimise + n <= limita`, deci cronul și o cerere web („Trimite acum”) nu pot lua amândouă ultimul loc; un
  loc rezervat și nefolosit (destinatarul nu mai trebuia servit) se dă înapoi. Emailul în masă pleacă cu
  `LimitaSmtp::REZERVAT` în `$historyMeta`, ca `OrderMailer` să nu-l numere a doua oară. Primul email al unei zile noi șterge
  rândurile mai vechi de 60 de zile. Fără tabel (migrarea nerulată) sau la o eroare a bazei, nimic nu se oprește și nimic nu
  aruncă: emailurile pleacă nenumărate. Pe copia de verificare tabelul vine doar cu structura (regulile Bioscem 28).
- **Bugetul trecerii** (`BugetTrimitere`, al cronului newsletterului): automatizările îl folosesc primele, campaniile primesc
  ce a rămas (ca limită pe campanie; când nu rămâne nimic, continuă la trecerea următoare); termenul (`--seconds`) e același
  pentru toate. `rezerva` ia deodată o unitate din el și locurile din zi, iar o zi plină îl face „epuizat” pentru emailurile
  în masă din tot restul trecerii (`trecereTerminata` = doar bugetul sau timpul, pentru „Anunță-mă”).

## Bannerul de cookie-uri (nucleu)

Pe fiecare site, din 26 noiembrie 2026: acordul pentru cookie-uri **pe categorii** (GDPR/ePrivacy). Codul:
`App\Support\CookieConsent` (cookie-ul acordului), `App\Support\ServiciiCookie` (serviciile, categoriile, politica),
`views/site/components/banner-cookie.php` (inclus de `views/layout.php` după deschiderea lui `<body>`, înaintea antetului),
`public/assets/js/consimtamant.js`; adminul: Setări magazin/site → tab-ul **Cookie și popup**. Testul:
`tools/dev/test-banner-cookie.php` (cu `banner-cookie-browser.cjs`).

- **Categoriile** apar singure, din ce e pornit pe site (`ServiciiCookie::servicii`, după setări și pluginuri); o categorie
  fără niciun serviciu activ nu se arată, iar fără nicio categorie nu e nimic de cerut (nici banner, nici butonul din colț).
  Fiecare serviciu e într-o singură categorie și pornește doar cu acordul ei; decizia se ia pe server, deci fără acord
  codul nici nu e trimis în pagină:

  | Categoria | Serviciile (cookie-urile) | Ce cere acordul |
  |---|---|---|
  | Necesare (mereu, nu se pot refuza) | sesiunea (`PHPSESSID`), cookie-ul acordului, anunțul de bun venit închis (stocare locală), chatul tawk.to pus pe „Întotdeauna (strict necesar)” | — |
  | Statistici | Google Analytics (`_ga`, `_ga_*`), Google Tag Manager (fără cookie al lui), Microsoft Clarity (`_clck`, `_clsk`, `CLID`, `MUID`), sursa comenzii (`ax_sursa`, `bv_gclid`; cu magazinul și `sursa_comenzii` pornită), campania de newsletter (`nl_cid`; cu newsletterul) | `views/layout.php` (GA, GTM, Clarity), `SursaComenzii::laIntrare`/`pentruComanda`, `public/index.php` (`bv_gclid`), `SiteController` (clicul din newsletter, `nl_cid`) |
  | Marketing | Google Ads (`_gcl_au`, `_gcl_aw`; eticheta gtag și conversia de pe pagina de mulțumire) | `views/layout.php` |
  | Conținut extern | playerul YouTube (`youtube-nocookie.com`) și Vimeo (`dnt=1`) din articolele publicate cu un link de video (o interogare pe cerere, doar cu blogul), chatul tawk.to care cere acord | `VideoEmbed::render`, `ChatLive::activ` |

  Meta/TikTok nu sunt în nucleu: un pixel pus în Tag Manager sau în codul GA scris de mână trebuie să respecte acordul din
  setările lui (nota din admin). Statisticile proprii (pluginul `statistici`) nu folosesc cookie-uri și nu cer acord.
- **Cookie-ul acordului** are numele de până acum (`site.json` → `cookie_consimtamant`, `CookieConsent::nume`) și valoarea
  `2.<oferite>.<acceptate>` (literele `s`, `m`, `e`; `-` = niciuna), de exemplu `2.sme.s`; 6 luni, `SameSite=Lax`, `Secure`
  pe https. **Valorile vechi (`all`, `necessary`) nu mai sunt un răspuns**: la actualizare, fiecare vizitator vede bannerul nou
  o dată, ca să aleagă pe categorii. Când apare o categorie pe care vizitatorul n-a văzut-o (nu e în „oferite”), bannerul se
  arată din nou, cu alegerile de atunci bifate; până la noua alegere rămân în vigoare doar categoriile acceptate atunci.
- **Butoanele**: „Accept toate”, „Refuz” și „Setări”, la fel de mari și de rotunjite (pe telefon unul sub altul, toate pe
  toată lățimea); primele două pline, în aceeași culoare (`cookie_banner_culoare`, #rrggbb; gol = culoarea principală a temei,
  `Tema::culoarePrincipala`), textul alb sau închis după contrast; „Setări” conturat în aceeași culoare. „Setări” deschide
  categoriile (comutatoare: `checkbox` cu `role="switch"` și etichetă, nebifate la prima alegere) și „Salvează alegerea”.
- **După alegere** rămâne un buton mic (44 px) în colțul de jos, „Setări cookie-uri”, care redeschide bannerul (în stânga;
  în dreapta dacă acolo stau coșul plutitor sau bulina de chat; deasupra lor dacă ambele colțuri sunt ocupate). Orice link
  `href="#setari-cookie"` sau cu `data-cookie-setari` (de exemplu cel din politica generată) deschide direct setările.
- **O alegere** care schimbă categoriile acceptate față de cele cu care a fost făcută pagina o reîncarcă (acceptarea pornește
  serviciile, retragerea le scoate); una care nu schimbă nimic doar închide bannerul. La retragere pagina șterge cookie-urile
  pe care le poate șterge (`_ga*`, `_gid`, `_gat*`, `_clck`, `_clsk`, `_gcl_*`, `bv_gclid`, `nl_cid`, ale lui tawk.to), iar
  serverul pe cele de atribuire, și pe `ax_sursa` (HttpOnly), la prima cerere fără acordul pentru statistici.
- **Paza paginii**: o pagină cu servicii acceptate are în `<head>`, înaintea oricărui script, un rând care compară cookie-ul
  de acum cu cel pentru care a fost făcută; altul (o pagină din memoria browserului, de dinaintea unei retrageri) = se
  oprește și se reîncarcă (o singură dată pe valoare, `sessionStorage`). La fel la întoarcerea dintr-o pagină din istoric
  (`pageshow`).
- **Modul de consimțământ Google v2** (cu GTM sau gtag în pagină): `gtag('consent', 'default', …)` cu totul refuzat (și
  `wait_for_update`), apoi `update` cu `analytics_storage` după Statistici și `ad_storage`, `ad_user_data`,
  `ad_personalization` după Marketing, înaintea etichetelor; la o alegere în pagină, și un `update` înainte de reîncărcare.
- **Cache-ul de pagini**: cheia are `CookieConsent::cheieCache()` = `nou` (fără alegere validă, inclusiv valorile vechi) sau
  valoarea normalizată, deci o pagină cu etichete nu ajunge niciodată la cine n-a acceptat categoria lor.
- **Accesibilitate**: bannerul e o regiune cu nume, primul în pagină (primul Tab ajunge la el), fără să fure focusul la prima
  afișare; Escape nu face nimic fără alegere. Redeschis din colț, focusul trece pe banner, Escape (sau „×”) îl închide fără
  schimbări și focusul revine pe buton. Fără JavaScript bannerul nu se arată (nimic nu pornește oricum fără acord).
- **Textul**: Setări → Cookie și popup → Text; gol = textul implicit (`ServiciiCookie::TEXT_IMPLICIT`), bannerul nu se mai
  ascunde pe tăcute. Linkurile: „Politica de cookie-uri” (pagina generată, `cookie_politica_url`) și „Politica de
  confidențialitate” (`cookie_banner_policy_url`, ca până acum; o folosesc și cererile de ofertă).
- **Adminul** (tab-ul Cookie și popup): lista serviciilor găsite, pe categorii; un **avertisment roșu** când bannerul e oprit,
  dar site-ul are servicii care cer acord (fără banner ele nu pornesc pentru nimeni); butonul **„Generează pagina Politica de
  cookie-uri”**: o pagină publicată (prima oară `/politica-de-cookie-uri`, sau cu un număr după, dacă slug-ul e luat; apoi
  aceeași pagină, `cookie_politica_pagina_id`, i se rescriu doar textul și stilul) cu fiecare cookie (nume, serviciul și
  furnizorul, scop, durată, categorie), datele firmei (operatorul din Acorduri GDPR, altfel numele și contactul magazinului),
  cum se retrage acordul, statisticile fără cookie-uri, datele trimise în afara UE. La generare se ține amprenta serviciilor
  (`cookie_politica_amprenta`); alta acum = avertismentul „Politica de cookie-uri e veche — generează-o din nou”. Textul e un
  punct de plecare, de verificat de un jurist (spus în admin).
- **Pluginurile**: `chat_live` și `blog` (videoul) doar adaugă servicii; fără ele, categoria lor nu apare.

## Categoriile și textele pentru client

Catalogul (`config/plugins.php`) are, pe lângă `nume` și `descriere` (texte pentru CRM și pentru oameni), textele pe care le
citește clientul despre fiecare plugin, aceleași în CMS, în CRM (catalogul lui, generat din acest fișier de
`server/scripts/catalog-cms.php`) și, cu aceleași chei de categorie, pe andaxi.ro:

- `categorii` (cheie de pe primul nivel): grupurile, în ordinea de afișare: `produse` „Produse și vânzare”, `plati` „Plăți și
  livrare”, `clienti` „Clienți și marketing”, `continut` „Conținut și comunitate”, `analiza` „Analiză și legături”. Cheile
  nu se schimbă (le folosesc CRM-ul și andaxi.ro); numele da. `Plugins::categorii()` le dă în ordine.
- La fiecare plugin: `categorie` (una dintre cheile de mai sus, obligatorie pentru toate), `scurt` (o propoziție pentru
  client, cel mult 90 de caractere) și `ce_poti_face` (3–5 rânduri, fiecare cel mult 120 de caractere). Unealta internă
  (`'intern' => true`) are `'scurt' => ''` și `'ce_poti_face' => []`: nu se arată nicăieri.
- `tools/dev/verifica-rute.php` (verificarea 12, în poarta G-rute) pică dacă o categorie lipsește din `categorii`, dacă un
  plugin vândut n-are textele sau le are prea lungi, dacă unealta internă are texte sau dacă o categorie rămâne fără niciun
  plugin vândut.

Textele se scriu simplu, pentru omul care cumpără, nu tehnic („Clienții pun produse în coș și plasează singuri comanda.”),
fără numele unui client.

## Pagina „Pluginuri”

Singura excepție de la regula „clientul nu vede nimic despre pluginurile pe care nu le are” (capul documentului): în
**Admin → Pluginuri** (linkul din bara de jos a meniului, deasupra lui „Vezi site-ul”), administratorul general vede **toate
pluginurile de vânzare**, cu prețul și starea lor, și poate cere unul. Celelalte roluri nu au linkul și nu ajung la pagină (nicio
listă de roluri din `Auth` nu are `/admin/pluginuri`). Meniul, Acasă, „Abonamentul tău”, căutarea (unde apare doar titlul paginii,
„Pluginuri”, tot doar pentru administratorul general) și site-ul public rămân sub regulă.

**Comutatorul din CRM** (hotărârea proprietarului, 1 decembrie 2026: „deocamdată” pagina nu se arată): în CRM, la fiecare site,
„Pagina «Pluginuri» în adminul site-ului”, **oprit implicit**. Site-ul îl primește în același răspuns ca prețurile (`GET
…/api/site/abonament`, câmpul opțional `"pagina_pluginuri": true|false`, tot în `format` 1) și îl ține în `crm-abonament.json`
cu restul datelor. Pagina se vede doar cu `true` în ultimele date primite (`AbonamentCrm::paginaActiva`). Fără date de la CRM
(niciodată primite, fișier stricat), de la un CRM de dinainte de comutator (câmpul lipsă), cu `false` sau cu orice altă valoare
(`"true"`, `1`; răspunsul nu se respinge pentru atât, prețurile se păstrează): **ascunsă de tot**, adică fără linkul din bara de
jos, fără intrarea din căutare, iar `GET /admin/pluginuri`, `GET /admin/pluginuri/{cheie}` (și corpul sertarului) și `POST
/admin/pluginuri/cere` răspund ca o adresă care nu există (404: la GET pagina 404 a site-ului, la POST 404-ul scurt al
routerului; înaintea gărzii, deci și fără logare). Rutele rămân înregistrate (instantaneele rutelor
nu se schimbă), prețurile și abonamentul se preiau și se păstrează ca până acum; restul adminului nu se schimbă. O schimbare a
comutatorului în CRM ajunge pe site la următorul cron al licenței (cel mult 5 minute) sau la „Verifică acum” (Abonamentul tău):
fișierul se rescrie (conținut nou, nu „la zi”), iar rândul `abonament: … ok: …` din jurnal spune „pagina Pluginuri arătată” sau
„ascunsă”. Fără `LICENTA_URL`, pagina rămâne cum au lăsat-o ultimele date primite (fișierul nu se șterge); cererile nu pleacă.

- **Ce pluginuri apar:** toate din catalog, în afară de uneltele interne (`'intern' => true`, azi `migrare_wordpress`: niciodată, nici
  numele lor) și de cele încă neportate (`'portat' => false`). Cele făcute pentru un client (`'client' => true`) apar ca oricare
  altul, fără nicio insignă.
- **Adresele** (ale nucleului): `GET /admin/pluginuri` (lista), `GET /admin/pluginuri/{cheie}` (detaliile: pagina întreagă, sau doar
  corpul sertarului când îl cere `panou.js`, cu `X-Requested-With: XMLHttpRequest`, layout-ul `admin/fragment`; 404 pentru o cheie
  necunoscută, internă sau neportată), `POST /admin/pluginuri/cere` (cererea). `App\Http\Controllers\PluginuriController`, datele din
  `App\Support\PaginaPluginuri`.
- **Lista:** cardul „Abonamentul tău” (mai jos), salturile la categorii, apoi fiecare categorie (`categorii`, în ordinea lor; „<n>
  active din <m>”) cu cardurile pluginurilor, în ordinea catalogului: numele, „pe scurt”, prețul („<p> €/lună”, „Inclus” la 0, „Preț
  la cerere” fără preț), starea („Activ”, „Se oprește din <data>”, „Disponibil”, „Cerut”) și „Vezi detalii”, care deschide sertarul
  (fără JavaScript, pagina detaliilor; `?plugin=<cheie>` îl deschide la încărcare). Pe card: `data-plugin`, `data-stare`
  (`activ|se_opreste|disponibil|cerut`) și, cu preț, `data-pret`. Niciun total calculat al listei.
- **Starea:** din `Plugins::stari()`: pornit = activ, se_opreste = se oprește (data: `Plugins::seOpresteDin`, momentul din care e
  în „se oprește”, deci „din <data>”, ca în „Abonamentul tău”, nu o zi viitoare), oprit = disponibil. „Cerut” dacă pe site e
  notată o cerere din ultimele 7 zile și pluginul nu e activ.
- **Detaliile:** numele, categoria, starea; pozele (dacă sunt); „Pe scurt”; „Ce poți face”; „Are nevoie și de” (dependențele pe care
  site-ul nu le are, cu ale lor: un plugin din `necesita` lipsă se adaugă; o listă „cel puțin unul dintre” fără niciunul pe site
  adaugă pe cel mai ieftin, la egalitate sau fără prețuri primul din listă, arătată „una dintre: A, B sau C (de la <p> €/lună)”);
  „Cât costă” (prețul lunar; cu plata la 6 luni sau anuală după abonamentul ales, amândouă fără abonament; „În total: +<suma>
  €/lună” când s-au adăugat dependențe și toate au preț; fără preț: „Prețul îl afli de la noi.”); apoi, după stare: activ = doar
  textul; disponibil = formularul „Vreau acest plugin” (un mesaj opțional de cel mult 1000 de caractere; sub el, „Dacă cererea nu
  pleacă, scrie-ne la <adresa>.”, cu linkul `mailto:`); se oprește = „Pluginul se oprește din <data>: merge încă, dar nu mai
  pornește nimic nou…” și „Vreau să-l păstrez”; cerut = „Ai cerut acest plugin pe <data>. Te contactăm în curând.”. Fără legătura
  cu CRM-ul, în locul formularului: „Ca să ceri acest plugin, scrie-ne la <adresa>.” și „Scrie-ne un email” (`mailto:` cu
  subiectul „Vreau pluginul <nume> pe <site>”); pentru unul care se oprește, „Ca să-l păstrezi, scrie-ne la <adresa>.” și
  subiectul „Vreau să păstrez pluginul <nume> pe <site>”.

**De unde vin prețurile și abonamentul.** De la CRM, singurul loc unde stau prețurile (le schimbă proprietarul acolo, fără
deploy): `GET <bază>/api/site/abonament`, cu aceeași adresă și aceeași cheie ca licența. Adresele se fac din `LICENTA_URL`: calea
lui se termină în `/licenta` („/” final și parametrii nu contează), iar ultimul segment devine `abonament` sau `cerere-plugin`;
altfel site-ul nu e configurat pentru ele (licența merge ca până acum). Cererea pleacă din cronul licenței și din „Verifică acum”
(mai sus, „Preluarea automată”), cu `Authorization: Bearer <LICENTA_CHEIE>`, `Accept: application/json`, `User-Agent:
andaxi-cms/abonament`. Răspunsul (`format`, `site`, `generat_la`, `preturi` cu `baza_lunar`, `reduceri`, `pluginuri`,
`actualizat_la`; `abonament` cu denumirea, valoarea, perioada, lunile, echivalentul lunar, următoarea plată și starea, sau null;
`contact_email`; `pagina_pluginuri`, comutatorul de mai sus, opțional) trece prin `AbonamentCrm::valideaza` (doar `format` 1, ca pe andaxi.ro: un format nou poate schimba înțelesul
câmpurilor, deci se respinge până la o versiune a site-ului care îl știe; câmpurile necunoscute se lasă deoparte; unul respins
lasă datele de până acum și se notează în jurnal) și se scrie în `storage/licenta/crm-abonament.json`: `{"preluat_la": "…",
"date": {…}}` (fișier temporar + rename, 0660). Același conținut (fără `generat_la`) = „la zi”, fișierul nu se rescrie; „Date de
la ANDAXI, actualizate pe …” arată deci momentul ultimei schimbări. La citire datele se validează din nou. Rezultatele: `ok`,
`la_zi`, `lipsa` (404: un CRM care nu are încă adresa), `respins`, `eroare` (rețea, 401, 429, 5xx), `neconfigurat`, `verificare`
(copia de verificare nu cere nimic). Jurnalul (`storage/logs/licenta-sincronizare.log`, rândurile cu `abonament:`) se scrie doar
la o schimbare de rezultat sau, pentru același eșec, cel mult o dată pe oră (starea în
`storage/licenta/crm-abonament-stare.json`).

**Cardul „Abonamentul tău”:** cu un abonament ales în CRM: denumirea, „Plătești: <valoare> pe lună / la 6 luni / pe an (fără
TVA)”, la 6 luni și anual „Pe lună: <echivalent>” și reducerea perioadei, „Următoarea plată: <data>”, „Suspendat” sau „Încheiat”
după stare; fără el (sau fără date de la CRM): „Detaliile abonamentului nu sunt încă aici. Pentru întrebări, scrie-ne la
<adresa>.”. Apoi explicația (cu baza: „<baza> € pe lună pentru site, plus prețul fiecărui plugin activ”, și reducerile, din
`PaginaPluginuri::frazaReduceri`: o reducere de 0% nu se pomenește, nici în rândul „Reducere:” al abonamentului), câte pluginuri
sunt active din câte și nota „Prețuri în euro pe lună, fără TVA.”. Adresa: `contact_email` de la CRM, altfel a agenției
(`PaginaPluginuri::EMAIL_ANDAXI`, `contact@andaxi.ro`). Tot ce vine de la CRM se scapă la afișare.

**Regula R** (aceeași în CMS, CRM și pe andaxi.ro; `PaginaPluginuri::sumaPerioada`): cu reducerea perioadei `r` (procent, pași de
0,5), `b = round((100 − r) × 100)`, totalul perioadei în cenți `= round(lunar × luni × b / 100)` (în sus de la jumătate), echivalentul
lunar `= round(total / luni)` cenți. Lunile: lunar 1, la 6 luni 6, anual 12. De exemplu 5 €/lună anual cu 10%: 54 € pe an (4,50
€/lună). Banii: „1.404 €”, „123,50 €”, „5 €” (zecimalele doar când nu sunt zero); datele: „1 martie 2027”.

**Cererea unui plugin.** Formularul trimite `POST /admin/pluginuri/cere` (jetonul formularului, `plugin`, `tip` = `activare` pentru un
plugin disponibil sau `pastrare` pentru unul care se oprește, `mesaj`). Controllerul verifică garda, jetonul, pluginul (de vânzare)
și tipul față de stare, curăță mesajul (fără caractere de control, rândurile păstrate, cel mult 1000), aplică limita de 5 cereri pe
oră (`LimitaCereri`, `cerere_plugin`), iar o cerere notată pe site în ultimele 7 zile nu mai pleacă la CRM. Altfel `POST
<bază>/api/site/cerere-plugin` cu `{"plugin", "tip", "mesaj", "cerut_de": {"nume": "", "email": <adminul>}}` (`User-Agent:
andaxi-cms/cerere-plugin`). CRM-ul face o sarcină și anunță proprietarul; site-ul nu trimite niciun email. Răspunsurile și mesajele:

| CRM | Mesajul din admin |
|---|---|
| 201 `trimisa` | „Am primit cererea pentru „<nume>”. Te contactăm în curând.” (notată pe site) |
| 200 `deja_cerut` (sau notată pe site) | „Ai cerut deja „<nume>” pe <data>. Te contactăm în curând.” (notată pe site) |
| 200 `deja_activ` | „„<nume>” e deja pornit pentru site-ul tău. Apare aici în cel mult 5 minute.” |
| 429 (sau limita de pe site) | „Ai trimis mai multe cereri într-un timp scurt. Încearcă din nou peste o oră.” |
| eroare, 404 (CRM vechi), alt cod | „Cererea nu a putut fi trimisă acum. Încearcă din nou mai târziu sau scrie-ne la <adresa>.” |
| fără legătură cu CRM-ul | „Ca să ceri acest plugin, scrie-ne la <adresa>.” („Ca să-l păstrezi, …” pentru unul care se oprește) |
| copia de verificare | „Pe copia de verificare cererile nu se trimit.” |

Cererile notate stau în `storage/licenta/cereri-pluginuri.json` (`{"format": 1, "cereri": {"<cheie>": {"la": "…", "tip":
"activare", "cerut_la": "AAAA-LL-ZZ"}}}`; `cerut_la` e ziua din răspunsul CRM-ului); cele mai vechi de 7 zile se scot la
următoarea scriere. Fiecare cerere se notează în jurnalul activității adminilor (`cerere_plugin`: pluginul, tipul, rezultatul).
Un POST la `/admin/pluginuri/cere` nu golește memoria paginilor.

**Fără CRM sau cu unul vechi.** Fără `LICENTA_URL`/`LICENTA_CHEIE` (sau cu o adresă care nu se termină în `/licenta`): nicio cerere
spre CRM; pagina arată pluginurile fără prețuri și fără abonament, iar în locul butonului, adresa de email. Un CRM fără
`/api/site/abonament` (404): la fel, plus rândul din jurnal; o cerere trimisă primește mesajul de eroare cu adresa de email, iar
sub formular adresa e și link (`mailto:`). Licența, versiunile și pornirea pluginurilor nu depind de nimic din toate acestea.

**Pozele.** Din `config/pluginuri-imagini.json` (format 1; fiecare plugin: cel mult 4 intrări `{"fisier": "<cheie>-<1…4>.webp",
"titlu": "…"}`), fișierele în `public/assets/img/pluginuri/`, cum se fac și regulile lor: [ui/pluginuri-imagini.md](ui/pluginuri-imagini.md).
Pagina ia din manifest doar intrările bune (fișierul de forma cerută și chiar urcat în `public/assets/img/pluginuri/`, titlul de
cel mult 90 de caractere; o intrare greșită se sare, nu se taie), cu `?v=<cifrele lui generat_la>`; fără manifest sau cu unul
stricat, nicio poză, iar o poză din manifest care lipsește de pe disc nu lasă o imagine stricată. În detalii:
`<figure>` cu poza (1200×750, `loading="lazy"`, linkul spre poza întreagă) și titlul ei.

**Testele:** `tools/dev/php.sh tools/dev/test-pluginuri-pagina.php` (poarta G-pluginuri; și cu PHP-ul minim): fără rețea (pluginurile de
pe pagină, adresele, verificarea răspunsului și a comutatorului, regula R, dependențele, manifestul pozelor și, când există, pozele
adevărate), preluarea de la un CRM simulat (fiecare rezultat, antetele, fișierul, jurnalul, comutatorul oprit și pornit, codul de
ieșire al cronului), pagina ascunsă (fără date, câmpul lipsă, `false`: 404 pe fiecare adresă, și fără logare, niciun link, nimic în
căutare) și arătată (`true`), pagina pe un server al testului (licențele „toate”, „fara”, „bioscem”, prețurile, cardul abonamentului în fiecare variantă, detaliile, rolurile, căutarea) și cererea
(fiecare răspuns, limita, a doua cerere, fără CRM, jurnalul activității).

## Pluginurile, unul câte unul

„Se oprește” și „oprit” descriu ce se schimbă față de „pornit”. Datele nu se
șterg în niciuna dintre stări. Pentru toate: cu pluginul oprit, adresele lui de
admin dau „Modulul nu este inclus în abonament”, cele publice 404 (sau
redirecționarea din licență), intrările lui din meniu și din harta site-ului
dispar, iar linkurile spre el se scot din pagini.

### Catalog produse (`catalog`)

- **Conține**: meniul Produse → Produse, Categorii produse, Câmpuri și șabloane (tab-urile Câmpuri suplimentare și
  Șabloane produse, WP-35); paginile `/magazin`, `/categorie/…`, `/marca/…`,
  `/eticheta/…`, `/produs/…`, căutarea și API-urile de produse; codurile
  `{{shop_catalog}}`, `{{shop_category}}`, `{{shop_title}}`,
  `{{featured_products}}`, `{{product_categories}}`, `{{products_by_template:…}}`, `{{produse_serviciu}}`, `{{produse:…}}`
  (decembrie 2026, mai jos); Produse → „Cutii de promoție”; cardul „Produse” din
  dashboard; tab-ul „TVA” din Setări magazin; din livrarea 2 SEO (WP-R): adresele
  `/categorie/{slug}` ale categoriilor și 301-ul de la `/magazin?category=…`, rescrierea
  linkurilor vechi spre categorii din pagini, antet, meniu și subsol
  (`LinkuriCategorii`), câmpurile SEO (titlu, descriere) ale categoriilor și mărcilor
  din Admin → Categorii (`POST /admin/categories/brand-seo`) și descrierile automate ale
  listelor de produse (`SeoMeta`). Tabele: `products`,
  `product_categories`, `product_category_links`, `product_extra_*`,
  `product_template*`.
- **Vizibilitatea, ordinea și paginile catalogului (WP-19, din Biovitality și grafoanaytis)**, cu setările din
  `App\Support\Catalog` (implicitul nucleului e comportamentul nou; cele patru site-uri vechi își păstrează
  comportamentul prin înghețare, `site-uri/<site>/setari-inghetate.json`):
  - `catalog_ascunde_inactive` (`1`): un produs inactiv nu apare în nicio listă (magazinul, categoriile și numărătoarea
    lor, prima pagină, cele mai vândute, manechinul, `{{products_by_template:…}}`) și nu are pagină; se vede doar pe
    linkul lui de ciornă, `/produs/<slug>?draft=<cheie>` (`products.preview_token`, din migrarea `catalog/0026`;
    `hash_equals`; bara „Ciornă”, `Cache-Control: no-store, private`, `X-Robots-Tag: noindex, nofollow`, deci nici în
    cache-ul paginilor). Cu `0` (Bioscem, vertij, grafoanaytis înghețate; BV `1`) produsul inactiv apare ca înainte,
    iar linkul de ciornă merge oricum. Din noiembrie 2026 se schimbă din admin: Setări magazin → Magazin → „Produsele
    inactive” → bifa „Ascunde de pe site produsele inactive” (acțiunea `save_catalog_inactive`, golește cache-ul paginilor). Linkul îl dă Admin → Produse (editorul și eticheta „ciornă” din listă); un produs
    nou, sau unul fără cheie, o primește la salvare. Un produs inactiv nu se poate cumpăra, cu sau fără setare;
  - `products.sort_position` (Admin → Produse, „Poziție în liste”): locul fix în listele în ordinea bazei (prima pagină,
    produsele similare din alegerea adminului, `{{products_by_template:…}}`), `App\Support\ProductOrder::aseaza`, și
    cheia sortării „Ordinea din catalog” (`catalog`, `ProductOrder::dupaCatalog`: pozițiile crescător, apoi restul
    alfabetic), care există doar când `catalog_sortare_implicita` = `catalog` (grafoanaytis); altfel catalogul pornește
    cu `catalog_sortare_implicita` (`alpha_asc`) și `?sort=catalog` dă alfabetica. `catalog_sortare_vizibila` = `0`
    ascunde butonul sortării (grafoanaytis);
  - `products.hidden_in_catalog` („Ascuns din lista magazinului”): lipsește din `{{shop_catalog}}`, din
    `/api/shop/catalog` și din numărătoarea categoriilor, dar are pagina lui, e în harta site-ului și se poate cumpăra;
  - `catalog_pagina` (`magazin`): pagina din constructor care ține catalogul; alta (grafoanaytis: `produse`) se afișează
    exact ca `/magazin` (filtrul categoriei, căutarea cu noindex), `/magazin` face 301 acolo cu parametrii păstrați, iar
    harta site-ului și linkurile de rezervă („Vezi toate produsele”, pagina 404, coșul gol, mulțumirea, linkul de plată)
    duc acolo. Catalogul apare doar pe pagina din setare (verificarea BS-V1 din WP-10, o pagină Bioscem cu
    `{{shop_catalog}}` în afara „magazin”, n-a rulat; până atunci regula strictă);
  - câmpurile suplimentare (Admin → Câmpuri și șabloane → Câmpuri suplimentare): tipul „Imagine” (adresa unei imagini din galerie) și bifa
    „Apare doar la template-urile care îl folosesc” (`product_extra_fields.template_only`, `catalog/0027`): în editorul
    produsului câmpul apare doar când șablonul ales îl conține (cu mesajul celor ascunse și „Arată-le oricum”), iar pe
    pagina produsului nu intră în lista de informații și nici ca tab (nici câmpurile „Imagine”). Un câmp „html” intră în
    șablon ca markup cu `catalog_camp_html_brut` = `1` (BV), altfel escapat ca textul (Bioscem, vertij, grafoanaytis);
  - codurile `{{products_by_template:slug-sablon|limit=…|link=…|text=…|titlu=…|subtitlu=…}}` (produsele unui șablon, în
    cardurile catalogului: `views/site/components/product-card.php` și `product-card-styles.php`, aceleași în
    `{{shop_catalog}}`; un `link` doar spre o adresă a site-ului sau `http(s)://`; cu `filtre=da`, cerut pe 3 decembrie
    2026, deasupra cardurilor bara magazinului: butonul „Filtre” deschide „Conține produsul” sub el, în pagină, pe calculator
    (alt clic îl închide), iar pe telefon (până la 680 px) în sertarul din stânga, peste butonul „Cadouri”; produsele din pachetele secțiunii, după nume, cu câte pachete le au, doar cu pluginul `pachete_produse`; un clic
    filtrează și închide lista, iar bulina „1” arată filtrul pus. Urmează numărul produselor și „Ordonează”, ca pastilă
    cu meniu: Recomandate, adică ordinea paginii, Preț crescător, Preț descrescător, Reducere mare, Cele mai noi. Grila are
    două carduri pe rând și pe telefon, ca magazinul. Totul în pagină, fără reîncărcare, așa că pagina din cache rămâne aceeași.
    Datele vin într-un `<script type="application/json">` în ordinea cardurilor (`SiteController::dateFiltreSectiune`).
    Bara e ascunsă până pornește scriptul. Fără `filtre=da`, și cu `design=`, secțiunea e cea de până acum. Testul e în
    G-designuri: PHP și Chromium, `tools/dev/filtre-sectiune-browser.cjs`), `{{produse_serviciu}}` (pe o pagină
    de serviciu, produsele categoriei cu slug-ul ultimului segment al paginii, în ordinea catalogului) și, în șabloanele
    de produs, `{{product_produse_similare}}` (produsele similare în cardurile simple `produse-categorie.php`, fără
    preț, stele și coș; titlul și subtitlul din `catalog_similare_titlu`/`_subtitlu`; legătura „Cere ofertă” doar cu
    `cereri_oferta` portat și pe site, WP-26, altfel „Vezi produsul”). Fără magazin, cardul catalogului nu mai are
    rândul de jos gol.
- **Pe un site WooCommerce mutat** (`wp-compat.json` → `magazin_wc`; [MAGAZIN-WC.md](MAGAZIN-WC.md), pista A): pagina
  produsului la adresa WooCommerce, `GET /product/{slug}` (ruta cu condiția `magazin_wc`, pe celelalte site-uri nu există;
  pista G: documentul capturat al produsului, cu formularul de adăugare în coș, JSON-LD-ul și lista magazinului randate din
  produsele de acum, [MAGAZIN-WC.md](MAGAZIN-WC.md), „G. Magazinul, partea 1”; fără document, 404-ul site-ului). Migrarea `catalog/0073` (pista D): `products.wc_id`, `wc_tip`, `wc_virtual`, `wc_descarcabil`, scrise de
  importul WordPress din produsele WooCommerce ([MAGAZIN-WC.md](MAGAZIN-WC.md), „D. Datele magazinului”); pe orice alt site NULL sau 0.
- **Designurile listelor de produse** (decembrie 2026, ales de proprietar din mostre; `App\Support\DesignuriProduse`,
  vederile `views/site/components/produse-design.php`, `shop-catalog-design.php` și `produs-buton.php`; testele:
  `tools/dev/test-designuri.php`, poarta G-designuri). **Fără `design=` și fără codul nou, paginile ies octet cu octet ca
  înainte** (codurile de azi trec pe aceleași căi). Culoarea designurilor e a temei site-ului (`tema.json` →
  `culoare_principala`), fonturile sunt ale paginii, iar cardurile sunt cele ale catalogului (`product-card.php`): prețul,
  reducerea, coșul, ofertele BBD („Alege oferta”), precomanda, „Stoc epuizat”, insigna campaniei și regulile pluginurilor
  (fără magazin: fără prețuri și coș; stelele doar cu recenziile) rămân exact ca în catalog. Numele designului se ia doar din
  lista albă (altfel aspectul de azi), numerele în limite, linkurile doar spre o adresă a site-ului sau `http(s)://`, iar
  textele se escapează.
  - `{{produse:SURSA|param=…}}`: o secțiune de produse într-o pagină (pagini, prima pagină, pagina catalogului). Sursa:
    `sablon=slug` (produsele cu acel șablon de produs, ca `products_by_template`), `categorie=slug` (principală sau
    suplimentară), `reduse` (prețul de azi sub prețul de bază), `noi` (id-ul descrescător), `populare` (sortarea
    „Popularitate” a catalogului: cantitatea vândută în comenzile finalizate, fără liniile de cadou, apoi insignele „cel mai
    vândut” și „popular”, apoi numărul recenziilor; fără comenzi rămân insignele și recenziile, apoi cele mai noi),
    `alese=12,18,25` (exact acele produse, în ordinea scrisă; un id inexistent sau inactiv se sare). La `categorie`,
    `reduse`, `noi` și `populare` lipsesc și produsele ascunse din lista magazinului; `sablon` și `alese` le păstrează.
    Parametrii: `design=`, `limit=` (implicit 8; 5 la `evidentiat`, 4 la `comparatie`; cel mult 48), `titlu=`,
    `subtitlu=`, `link=` și `text=` (banda „Vezi toate” de jos, ca la `products_by_template`), `ordine=` (`pret-crescator`,
    `pret-descrescator`, `noi`, `nume`; la `noi` și `populare` așază primele N alese, la celelalte sortează înaintea
    limitei). O sursă necunoscută, un șablon sau o categorie inexistente, ori nicio potrivire: codul dispare. Fără
    `design=`: grila de azi a lui `products_by_template` (4 pe rând). `{{products_by_template:…}}` merge ca înainte și
    primește și el `design=` (atunci fără limită implicită, ca azi).
  - designurile secțiunilor: `carusel` (un rând care se derulează nativ, cu oprire pe fiecare card, butoanele ‹ › și
    tastele ← → pe rândul selectat; butoanele dispar când totul încape), `evidentiat` (primul produs mare: poza, descrierea
    scurtă, prețul, coșul; următoarele patru mici lângă el), `carduri-late` (câte două pe rând, poza în stânga, descrierea
    și „Vezi produsul” în dreapta), `oferta` (reducerea mare pe poză, prețul vechi tăiat, bara „Mai sunt X bucăți” doar când
    stocul e cunoscut, adică din ERP sau socotit din produsele unui pachet, peste 0 și cel mult `prag_stoc=` (implicit 15;
    stocul scris de mână pe site nu se arată, ca la plafonul din coș); cu `pana=AAAA-LL-ZZ HH:MM` (ora României)
    „Se termină în …”, scris de server și numărat de un script mic, ascuns când trece; în cache-ul paginilor: scriptul socotește
    din momentul fix din pagină, nu din textul serverului, deci o pagină ținută arată timpul corect și ascunde numărătoarea
    la termen; „Mai sunt X” vine din aceleași rânduri ca „Stoc epuizat” al cardurilor, deci e vechi cel mult cât restul
    magazinului din cache: 60 de secunde cu stocul din ERP, altfel durata regulii de cache a paginii), `comparatie` (produsele pe coloane:
    poza, câte produse are pachetul, doar dacă e vreun pachet, prețul, prețul vechi, „Economisești”, „Alege”; `recomandat=<id>`
    evidențiază o coloană; pe telefon tabelul se derulează lateral, cu prima coloană fixă) și `pachet` (pachetele pluginului
    `pachete_produse`, cu pozele produselor lor și „+” între ele, lista lor și economia: suma prețurilor de azi ale
    produselor înmulțite cu cantitatea față de prețul pachetului; un pachet cu preț redus arată reducerea lui; un produs care
    nu e pachet, sau totul fără plugin, are cardul obișnuit).
  - `{{shop_catalog|design=…}}`: catalogul în alt aspect, cu aceleași produse, filtrul categoriilor (adresele
    `/categorie/{slug}`), sortarea (`?sort=`) și numărătoarea; codul cu opțiuni devine `{{shop_catalog}}` înainte de vedere,
    deci restul paginii rămâne la fel. `coloana` (filtrele mereu la vedere în stânga, produsele câte 3; pe telefon sub butonul
    „Filtre”, într-un sertar), `pastile` (categoriile pe un rând, un clic filtrează; produsele câte 4, sortarea în dreapta),
    `vitrina` (poze mari, 3 pe rând, 2 pe telefon, fără chenare, numele și prețul centrate; filtrele sub buton), `banner-categorie`
    (bannerul categoriei deschise: numele, descrierea și poza din SEO-ul ei, Admin → Categorii, altfel poza produsului recomandat,
    cel mai popular din listă, cu „Vezi recomandarea”; fără categorie `titlu=` și `subtitlu=`, implicit „Toate produsele”;
    pe pagina unei mărci sau etichete, numele și SEO-ul ei; apoi pastilele și grila), `ghid` (căutarea mare, care filtrează pe
    loc produsele din pagină, fără diacritice, și „Cu ce te putem ajuta?”, `intrebare=`, cu plăcile nevoilor: categoriile din
    `categorii=slug:Eticheta,slug2`, în ordinea scrisă, altfel primele 8 categorii cu produse; categoriile n-au ierarhie) și
    `mixt` (grila de azi cu cutiile de promoție printre produse; filtrele categoriilor se deschid sub butonul „Filtre”, în
    pagină, ca la catalogul de dinainte; pe telefon în sertarul din stânga, ca la `vitrina`). Sertarele designurilor stau
    peste butonul „Cadouri” al sertarului de oferte.
  - Produse → „Cutii de promoție” (`/admin/products/cutii-promo`, `CutiiPromoAdminController`): cutiile grilei `mixt`, fără
    cod: textul, subtextul, linkul, culoarea (implicit a temei), o poză, după al câtelea produs (0 = înaintea primului) și
    lățimea (una sau două coloane), cel mult 12. Se țin în setarea `magazin_cutii_promo` (JSON); o cutie cu poziția peste
    numărul produselor din listă nu apare; fără cutii, grila n-are cutii. Salvarea cere jetonul CSRF, golește cache-ul
    paginilor și intră în jurnalul adminilor (`cutii_promo_salvate`).
  - Listele de coduri din editoarele de cod (pagini, șabloane de produs și de blog, antetul și subsolul din Design site) sunt
    o singură componentă (`views/admin/componente/coduri-disponibile.php`, codurile în `App\Support\CoduriEditoare`): pe
    grupuri (Produse, Coș și comandă, Cont client, Blog, Evenimente, Altele; la șablonul de produs Produs, Pachete, Câmpuri
    suplimentare, Recenzii, Iconițe), cu căutare, o propoziție și un exemplu la fiecare cod, „Copiază” (clipboard; fără el,
    textul rămâne selectat) și „Inserează” la cursor în editorul HTML (CodeMirror). În editorul paginilor, și constructorul
    codurilor `{{produse:…}}` și `{{shop_catalog|design=…}}`: se aleg sursa, designul, limita, titlul și restul, iar codul se
    scrie pe loc. Aceleași coduri ca înainte, doar ale pluginurilor de pe site; la șablonul de produs se adaugă codurile pe
    care pagina produsului le înlocuia deja fără să fie în listă (prețul redus, stocul, greutatea, marca, etichetele,
    sloturile `{{bundle_item_N_*}}` ale pachetului), iar la pagini `{{shop_title}}`, `{{shop_category}}`,
    `{{featured_products}}`, `{{product_categories}}` și `{{latest_posts}}`.
- **Are nevoie de**: nimic.
- **Se oprește**: ca pornit (nu începe nimic cu bani; produsele rămân vizibile cât
  magazinul își termină comenzile).
- **Oprit**: prima pagină fără secțiunile de produse, pagina 404 fără „Vezi toate
  produsele” și fără căutarea „poate e un produs vechi” (nici redirecționarea 301
  spre `/produs/…`, și fără o pagină „404” publicată), fără produse în harta
  site-ului și în căutare; editorul de pagini nu mai pune catalogul în sursa
  paginii; Google: fără „Merchant Center”.

### Magazin online (`magazin`)

- **Conține**: meniul Comenzi, Coș flotant, Automatizări, Emailuri de comandă și
  ordinul de plată din Setări plăți; coșul, checkout-ul, `/checkout/succes/…`,
  coșul flotant, numărul din coș, prețurile și butoanele „Adaugă în coș”;
  emailurile de comandă (comandă nouă, schimbările de status, datele de plată
  OP); cronul `scripts/abandoned-cart-emails.php` (un email care eșuează se reîncearcă de cel mult 3 ori pe coș:
  `cart_abandonments.abandoned_email_attempts`, migrarea `magazin/0084`; o singură rulare odată, lacăt `GET_LOCK`, iar una
  pornită peste ea iese cu `ruleaza_deja=da`); numerotarea comenzilor și
  cantitățile din Setări magazin; dashboard: „Comenzi” și „Comenzi recente”;
  codurile `{{cart_form}}`, `{{checkout_form}}`, `{{checkout_success_order_info}}`,
  `{{cart_count}}`; bulina cu reducerea (procent sau lei, ca pe cardul din listă) lângă prețul de pe pagina produsului, și
  lângă prețul unui șablon de produs, pusă de scriptul paginii (din Bioscem `1ca7148`; doar cu setarea
  `produs_bulina_reducere`, implicit `0`, fără câmp în admin: fără ea pagina și scriptul ei sunt cele de dinainte; Bioscem
  înghețat `1`); din livrarea 2 SEO (WP-R): fluxul `/feed/google-merchant.xml` (are
  prețuri; `FluxGoogleMerchant`, cu `Allow` în robots.txt) și livrarea și returul din datele
  structurate (`PoliticaLivrare`); **avertismentul pe produs** (Bioscem `0582ce9` …
  `4254ca4`, de exemplu „ATENȚIE – PRODUS REFRIGERAT”): cardul „Avertisment la coș și la
  finalizarea comenzii” din editorul produsului (titlu, text, eticheta bifei; toate goale =
  fără avertisment), fereastra de la adăugarea în coș, caseta și bifa obligatorie de deasupra
  butonului de plasare (verificată și la trimitere, pe coșul de atunci; `/api/cart/avertismente`
  reface caseta când coșul se schimbă fără reîncărcare), confirmarea pe comandă (Admin →
  Comenzi) și blocul din emailul de confirmare (`{{avertismente_produse}}`, sau singur sub
  produse); oprire de urgență `AVERTISMENT_PRODUSE=0` (textele și confirmările rămân);
  `scripts/avertisment-produse.php` pune textele unui site din `avertismente-produse.json`
  din dosarul lui (Bioscem: cele trei produse refrigerate); **transportul gratuit pe produs**
  (WP-20, C14a, din Biovitality `2b8a618`, `a14df64`): bifa „Transport gratuit pentru acest
  produs” din editorul produsului (`products.free_shipping`, migrarea `magazin/0028`); un singur
  produs bifat în coș face toată comanda fără transport, peste prag, prețul fix și tariful
  curierului (coșul arată „Ai transport gratuit pe comandă.”, cota FAN nu se mai cere), iar în
  admin (reducerea comercială, schimbarea produselor, trecerea pe FANbox) ordinea e: transportul
  pus de mână > produsul gratuit > pragul > transportul curent; livrarea din datele structurate și
  din fluxul Merchant e 0 lei la produsul bifat. Fără produs bifat (implicit), totul e ca înainte.
  Tabele: `orders`, `order_items`, `email_logs`, `cart_abandonments`, `product_warnings`,
  `order_product_warnings` (migrarea `magazin/0032`) și coloana `products.free_shipping`.
- **Pe un site WooCommerce mutat** (`wp-compat.json` → `magazin_wc`; [MAGAZIN-WC.md](MAGAZIN-WC.md), pista A): rutele
  WooCommerce `POST /product/{slug}`, `/cos`, `/checkout`, `/checkout/order-received/{comanda}`, `/checkout/order-pay/{comanda}`,
  `/api/wc/jeton`, `/api/wc/cos-plutitor`, `/api/wc/cos/{actiune}`, `/api/wc/checkout` (cu condiția `magazin_wc`: pe celelalte
  site-uri nu există, iar `/cos` și `/checkout` rămân ale coșului de aici) și cheia `/?add-to-cart=`. Pista G (făcută): adăugarea
  în coș (formularul produsului, `?add-to-cart=`, API-ul), pagina coșului cu cupoanele WooCommerce, coșul plutitor, setările
  `magazin_wc` scrise de import ([MAGAZIN-WC.md](MAGAZIN-WC.md), „G. Magazinul, partea 1”). Pista L (făcută): finalizarea comenzii,
  pagina de mulțumire și plata unei comenzi, pagini noi în forma paginilor CMS-ului în cadrul paginii capturate a contului; comanda
  scrisă în forma celor importate, stocul scăzut după plată (`MagazinWc\DupaPlata`); plata cu cardul pe pagina plății: pista H
  ([MAGAZIN-WC.md](MAGAZIN-WC.md), „L. Magazinul, partea 2”).
  Migrarea `magazin/0074` (pista D, făcută): `orders.wc_id`, `wc_order_key`, `wc_status`, `wc_rambursat`, `order_items.wc_item_id` și
  tabelele `order_item_meta` (datele liniilor), `order_notes` (notele comenzii); le scrie importul WordPress din comenzile
  WooCommerce ([MAGAZIN-WC.md](MAGAZIN-WC.md), „D. Datele magazinului”). Pe orice alt site rămân goale.
- **Are nevoie de**: catalog.
- **Se oprește**: checkout-ul și coșul arată „Momentan nu se mai pot plasa comenzi
  online.”; „Adaugă în coș” dispare de pe produse (cu același mesaj) și e refuzat
  și la cererile directe; cupoanele și punctele nu se mai aplică în coș. Comenzile
  existente se văd și se lucrează în admin (status, adresă, produse, note, AWB,
  rambursări), plățile lor se confirmă (adresele procesatorilor răspund),
  emailurile lor pleacă, sincronizarea cu ERP-ul și AWB-urile merg mai departe.
  Cronul coșului abandonat nu mai trimite (cere „pornit”).
- **Cu automatizările newsletterului** (pluginul `automatizari`, mai jos): cât o automatizare „Coș abandonat” e activă, emailul
  clasic de coș abandonat sare coșurile abonaților activi (le trimite automatizarea; regula „fără emailuri duble”).
- **Oprit**: fără coș, checkout, prețuri și butoane de coș pe tot site-ul;
  catalogul (dacă e pe site) rămâne vitrină: produsele fără preț, iar API-urile de
  produse nu mai dau prețuri. Emailurile de comandă nu mai pleacă. Contul
  clientului (dacă are conturi) arată comenzile vechi doar pentru citire, fără
  linkuri spre coș sau plată. Întoarcerea EuPlătesc (`POST /checkout/succes/…`)
  răspunde mereu rezultatului semnat al unei plăți (oricui altcuiva: 404). Setări
  magazin se numește „Setări site” (și tab-ul „Pagini site”, cu lista paginilor
  care chiar se generează); „Trimite email test” nu mai oferă și nu mai trimite
  (nici la cerere directă) șabloanele de comandă. Istoricul emailurilor fără
  coloana „Comandă” și fără „Retrimite toate eșuatele”; fără ferestrele ascunse ale
  emailurilor ecommerce și fără șablonul de start „Email comandă” în constructorul
  de newslettere. În API-urile catalogului: fără cantitățile vândute, „cele mai
  vândute” din ordinea catalogului. Setări magazin, mentenanța și cache-ul nu mai
  pomenesc plățile, checkout-ul și coșul; Google: conversia fără „finalizarea
  comenzii”; produsele: „Gestionează produsele tale”, iar rolul „Administrator
  magazin” se cheamă „Administrator produse” (pe un site cu catalog). Fără fluxul
  Merchant (404) și regula lui din robots.txt, fără livrare și retur în datele
  structurate, descrierile listelor fără prețuri și fără „Comandă online”; fără
  cardul avertismentului (un avertisment salvat rămâne în bază, neatins la salvarea
  produsului), fără fereastră, casetă și bifă. **Se oprește**, în plus: fluxul rămâne,
  fără produse, imediat (nu din cache-ul de 15 minute).

### Livrare FAN Courier (`livrare_fan`)

- **Conține**: Setări livrare (meniul Configurare); în fereastra comenzii: AWB,
  previzualizarea AWB, urmărirea, FANbox; în checkout: alegerea unui FANbox și
  tariful calculat live de FAN (sub FANbox și ridicarea de la sediu, cât niciuna nu e bifată, nota „🚚 Dacă nu alegi
  niciuna dintre opțiunile de mai sus, coletul se livrează prin curier la adresa de mai sus.”, cerută pentru Bioscem,
  12 nov 2026); AWB-ul generat automat la comanda plătită sau
  aprobată și emailul cu AWB; cu ERP-ul pe site, regula coletelor trimisă cu
  fiecare comandă (`coleteCalcul`: colet sau plic, kg maxim pe colet, minimul din
  setări, greutatea implicită, un singur AWB sau câte unul per depozit, cu
  aceleași valori implicite ca la emiterea AWB-ului) și numărul de colete ales în
  ERP la aprobare (`coleteAlese`, întreg 1–99; trece pe AWB când comanda pleacă pe
  un singur AWB; pe AWB-urile per depozit nu se aplică și se notează în jurnalul de
  activitate); `/api/fan/…`; cronurile `fan-tracking-sync`,
  `fan-lockers-sync`, `fan-nomenclator-sync` (cer „vizibil”). Tabele: `fan_*`,
  `orders.fan_*`, `orders.completed_awb_email_*` (emailul cu AWB-ul la finalizare),
  `orders.pickup_*` (ridicarea personală, `livrare_fan/0052`).
- **Ridicarea personală de la sediu** (din Bioscem `807058e`, `fe122fd`; `App\Support\RidicarePersonala`): în Setări
  livrare, bifa „Oferă ridicare personală de la sediu” (`shipping_pickup_enabled`, implicit `0`), adresa sediului
  (`shipping_pickup_address`, implicit goală: fără ea opțiunea nu apare) și programul (`shipping_pickup_program`). Cât e
  oprită, checkout-ul, stilurile și scriptul lui ies exact ca înainte, iar o bifă `ridicare_personala` trimisă de mână e
  refuzată; excepție, un site cu adresa sediului scrisă (`RidicarePersonala::configurata`, Bioscem prin înghețare): ca în
  codul Bioscem (`c47f270`), stilurile, atributele și scriptul ridicării sunt în checkout și cu bifa oprită, iar pagina de
  mulțumire are spațiile blocului ei, doar caseta lipsește. Pornită: în checkout bifa cu adresa și programul; transportul 0 (fără prag, fără km suplimentari, fără tarif
  FAN; și în cotare, la plasare, în suma trimisă la BT, EuPlătesc, Stripe și în recalculările din admin), doar datele de
  facturare (FANbox și adresa de livrare separată dispar), rambursul ca „Plată la ridicare (numerar sau card)”; comanda
  îngheață `pickup_in_person` și adresa. Niciun AWB pentru ea, pe niciun drum (butonul, emiterea în masă, aprobarea din
  ERP, reîncercările, emiterea automată, previzualizarea), oricare ar fi starea pluginului; fără „Comandă expediată”. În
  Comenzi: „Ridicare personală — fără AWB”, butonul 🏬 „Gata de ridicare” (`POST /admin/orders/{id}/gata-de-ridicare`,
  emailul `pickup_ready` din Emailuri de comandă, cu `{{ridicare_personala}}`, `{{pickup_address}}`, `{{pickup_program}}`;
  contează doar dacă a ajuns la adresa clientului; retrimiterea cere confirmare) și destinația adresă / FANbox / ridicare
  înainte de facturare. ERP: `ridicarePersonala`, `ridicareAdresa` (doar pe comenzile cu ridicare), livrarea = sediul
  (județul expeditorului FAN; localitatea din ultima bucată a adresei de ridicare, „…, București”, ca în codul Bioscem — altfel a expeditorului FAN; la fel `pickup_city` pentru BT), `transport` 0. Șablonul de email și codurile lui apar doar cu pluginul pe site.
  La aprobarea din ERP (Bioscem `81766bc`) emailul „Gata de ridicare” pleacă singur, o singură dată (comanda se rezervă cu
  `pickup_ready_notified_at` IS NULL; dacă emailul nu ajunge la client, rezervarea se ridică și butonul rămâne), cu bifa
  „Trimite automat emailul…” din Setări livrare (`shipping_pickup_auto_ready`, implicit `1`; bifa apare și se salvează doar cu
  pluginul `erp` vizibil); mesajul aprobării spune dacă a plecat. Adresa trimisă la BT în `orderBundle` (`postAddress`, livrare
  și facturare) e tăiată la ultimul cuvânt întreg din 50 de caractere (Bioscem `c47f270`: producția BT refuză mai lung, cod 8).
- **Are nevoie de**: magazin.
- **Se oprește**: comenzile noi nu mai primesc FANbox, tarif live și ridicarea de la sediu (rămân regulile
  de transport generale); comenzile existente își fac AWB-ul, urmărirea și
  emailul cu AWB, iar cele cu ridicare își primesc anunțul „Gata de ridicare”; cronurile rulează.
- **Oprit**: nimic FAN în checkout, în comandă sau în meniu; niciun AWB nu se mai
  cere la FAN, de nicăieri: nici automat la plată, nici din aprobarea venită din
  ERP (comanda trece doar în procesare; răspunsul către ERP spune că livrarea nu
  se face prin FAN de pe site; un `coleteAlese` venit de acolo se ignoră, iar
  comenzile trimise în ERP nu mai poartă `coleteCalcul`), nici din acțiunea în
  masă din comenzi („AWB” în masă dă „Modulul nu este inclus în abonament”);
  datele de acces FAN rămân în
  setări, nefolosite. Exportul comenzilor fără coloana „AWB”. Cronurile ies cu o linie. În checkout localitatea se scrie de
  mână (nu se mai cere lista de localități FAN; județele rămân din datele
  salvate, altfel câmp liber). Explicațiile despre AWB din Automatizări, din
  pagina ERP și din comenzi dispar; emailurile „Comandă expediată” și „Comandă
  livrată” pornesc doar dintr-un AWB, deci nu mai pleacă automat (vezi mai jos).

### Plată Stripe / EuPlătesc / Banca Transilvania (`plata_stripe`, `plata_euplatesc`, `plata_bt`)

- **Conține**: opțiunea de plată din checkout; secțiunea procesatorului din Setări
  plăți (BT: tab-ul „Banca Transilvania”, testele, plata de test și butoanele
  din comandă: capturare, anulare, rambursare); adresa de confirmare
  (`/webhook/stripe`, `/webhook/euplatesc`, `/webhook/bt-ipay`,
  `/checkout/bt/retur`) — mereu deschisă; BT: cronul `bt-ipay-sync` („vizibil”).
  Tabele: `orders.stripe_*`, `orders.euplatesc_*`, `bt_ipay_transactions`,
  `bt_ipay_log`. Plata de test BT (din Bioscem `c1f458b`, `72d7a83`, `5afe196`): un formular cu datele clientului plătitor
  (nume, email, telefon, oraș, adresă; trimise în `orderBundle`, ca la o comandă reală; ținute în sesiune pentru testul
  următor) și suma, 1–99 lei (implicit 1); textul spre bancă „Plata de test <magazin>”; lista testelor arată `mdOrder` (și
  pe cel al părții cu puncte STAR), iar la o plată refuzată codul brut al băncii (`actionCode`, descrierea, statusul).
- **Pe un site WooCommerce mutat** (`wp-compat.json` → `magazin_wc`; [MAGAZIN-WC.md](MAGAZIN-WC.md), pista A): `plata_stripe`
  are `POST /api/wc/stripe/sesiune` (cu condiția `magazin_wc`: sesiunea Stripe Checkout încorporată a plății unei comenzi) și
  cheia mereu deschisă `/?wc-api=wc_stripe` (adresa webhook-ului site-ului WooCommerce: același drum ca `/webhook/stripe`, cu
  aceeași cheie de semnătură); pe un asemenea site, handler-ele magazinului sunt cele din `MagazinWc\PlataStripe` (comenzile
  importate își găsesc plata după PaymentIntent, nu după `metadata.order_id`, care la WooCommerce era id-ul lui). Checkout-ul
  primește sursele Stripe.js și ale Checkout-ului în CSP. Cardurile salvate nu se folosesc (rutele lor: 404). Rambursarea din
  lista comenzilor e a magazinului ([MAGAZIN-WC.md](MAGAZIN-WC.md), „H. Plata Stripe”).
- **Are nevoie de**: EuPlătesc și BT de magazin; Stripe de nimic (îl folosesc și
  donațiile, și membrii).
- **Se oprește**: procesatorul nu mai apare în checkout și nu se mai trimit linkuri
  de plată noi prin el; plățile începute se confirmă, capturile și rambursările
  din comandă merg, linkurile deja trimise se pot plăti; setările lui se văd. BT:
  plata de test nu mai pornește (butonul e inactiv, cu explicație, iar
  cererea directă e refuzată); testele începute se pot anula sau rambursa.
- **Oprit**: dispare din checkout, din comandă și din Setări plăți (rândul lui din
  tabelul de sus, tab-ul BT); salvarea paginii nu-i atinge setările; adresa de
  confirmare răspunde în continuare (prima cerere din zi se notează în
  `storage/logs/pluginuri.log`); fără BT, `/checkout/bt/retur` fără o plată pornită
  din sesiunea vizitatorului dă 404; editorul de pagini nu mai arată procesatorul
  în previzualizarea checkout-ului. Un link de plată deja trimis prin EuPlătesc se
  plătește prin BT dacă BT e pe site; dacă procesatorul linkului nu mai e pe site
  deloc, pagina `/plata/…` arată suma și cere clientului să ne contacteze (nu mai
  pornește nicio plată). Textele BT care trimit la EuPlătesc („linkurile rămân pe
  EuPlătesc”) se schimbă.
- **Webhook-ul Stripe** (`App\Support\StripeEvenimente`, WP-25, VT-X1; migrarea `plata_stripe/0035`): după semnătură,
  fiecare eveniment se notează în `stripe_events` (unul retrimis primește 200 „duplicate” și nu se mai procesează; două
  livrări în aceeași clipă: doar cea care îl ia în lucru, atomic, îl procesează, cealaltă primește 409 și Stripe o
  retrimite; unul luat de peste 5 minute se reia, o eroare a handler-ului îl eliberează — `in_lucru_la`, revizuirea WP-25),
  primește un proprietar (membri → donatii → link_plata → magazin, după metadata și tabelul donațiilor) și trece prin
  handler-ul lui, **în orice stare a pluginului** (banii se înregistrează mereu; emailurile către clienți ale pluginurilor
  noi doar cu pluginul vizibil; cu proprietarul oprit, un rând pe zi în `pluginuri.log`). Handler-ele magazinului și ale
  linkului de plată sunt ramurile de dinainte, neschimbate. Fiecare plugin își declară evenimentele (`stripe_evenimente`
  în catalog; cele care țin de o condiție a rutelor, în `stripe_evenimente_conditionate`, de exemplu evenimentele în plus ale
  magazinului WooCommerce, doar cu `magazin_wc`); Setări plăți le arată, cu ultimul eveniment primit pe tipuri și butonul „Verifică webhook-ul”
  (`POST /admin/settings/payments/verifica-webhook`, cu jetonul CSRF: endpoint-ul contului pentru adresa site-ului, pornit
  sau nu, versiunea lui API, evenimentele care îi lipsesc). Fără magazin, secțiunea Stripe nu mai vorbește de checkout și
  bifa „plata prin Stripe în checkout” nu se arată (nici nu se schimbă la salvare).
- **Stripe, cererile spre API** (`App\Support\StripeGateway`, WP-15, VT-C10 din vertij): pe lângă Checkout, și
  PaymentIntent, Customer, Product și Subscription (creare, citire, anulare cu DELETE) pentru donații și membri
  (Etapa 4), cu `Idempotency-Key` la creări, și lista endpoint-urilor de webhook. Antetul `Stripe-Version` vine din
  setarea `stripe_api_version` (fără câmp în admin; goală = fără antet, contul folosește versiunea lui implicită, ca
  până acum pe toate cele patru site-uri); webhook-urile urmează versiunea endpoint-ului, nu antetul. Pentru teste,
  `STRIPE_API_BASE` poate trimite cererile la un server local (doar `http://127.0.0.1:…` sau `http://localhost:…`).

### Link de plată pentru diferențe (`link_plata`)

- **Conține**: butonul „Trimite link de plată” din comandă; pagina `/plata/…`.
  Tabel: `order_payment_links`. Procesatorul unui link nou: Banca Transilvania (pornită în
  producție), altfel EuPlătesc, altfel **Stripe** (WP-20, X5, din Biovitality: pornit în Setări
  plăți, cu cheia secretă): o sesiune Stripe Checkout pe referința linkului, confirmată de
  webhook-ul `checkout.session.completed` (suma verificată în bani) sau la întoarcerea clientului;
  suma se adaugă la încasat, starea comenzii nu se schimbă. Un link își păstrează procesatorul.
- **Link de plată pentru o comandă cu plata eșuată** (9 nov 2026, cerut de Bioscem): o comandă cu cardul (orice procesator al
  site-ului) a cărei plată a eșuat, a expirat, a fost anulată (suma BT eliberată) sau n-a fost terminată („Plată în așteptare” de
  peste `bt_ipay_expire_minutes`, implicit 60 de minute), neanulată, nefinalizată și fără nimic încasat, primește din fereastra
  comenzii (și din butonul 💳 al rândului din listă) „Trimite link de plată” pentru tot totalul: `POST /admin/orders/{id}/payment-link`
  cu `tip=integrala` și jetonul anti-CSRF (AdminCsrf, ca acțiunile BT); `GET` pe aceeași adresă dă fereastrei lista linkurilor
  comenzii (trimis, plătit, anulat, expirat) și dacă se poate trimite acum. Același procesator ca la diferențe, același tabel și
  felul scris la creare în referință, `{nr}-PI{n}` (`PaymentLink::esteIntegral`; nicio coloană nouă). Plătit, linkul
  face comanda plătită ca o plată reușită din checkout (`PaymentLink::confirmaPlataDetaliat`, `efecteDupaConfirmare`: starea,
  emailul „comandă nouă”, ERP-ul). La BT linkul pornește o plată obișnuită a comenzii (`order`, „{nr}-R{n}”, cu `link_id`;
  `BtIpayPayments::pornestePlataIntegrala`), deci autorizarea, încasarea la factura din ERP sau la 96 de ore și eliberarea sunt
  ale comenzii. Gărzile împotriva plății duble: nu se trimite cât o plată BT a comenzii e autorizată sau în curs (sau plata unui
  link al ei); plata inițială confirmată totuși (callback, cron, retur, „Plătit prin link extern”) anulează linkurile de plată
  întreagă rămase; un asemenea link nu mai pornește pe o comandă plătită; o plată BT de prisos doar autorizată se eliberează
  singură; banii veniți totuși de două ori lasă pe comandă nota „Plătită de două ori: …” (`PaymentLink::NOTA_DUBLA`, în
  `payment_error`), cu plata de rambursat și cea socotită, fiecare cu procesatorul și id-ul ei; plata BT socotită a unei asemenea
  comenzi nu se eliberează / rambursează din fereastră fără `confirm_dubla=1` (btActiune îl trimite după o fereastră de confirmare care
  numește plata socotită). Pentru toate linkurile: orice încasare anulează
  linkurile neplătite mai mari decât restul (`anuleazaDepasite`), o diferență mai mare decât restul nu mai pornește, același link
  plătit a doua oară (alt ep_id / altă sesiune) lasă nota; confirmările EuPlătesc și Stripe sunt atomice (`UPDATE … WHERE
  payment_status <> 'paid'`), iar o scriere nereușită răspunde cu eroare (procesatorul reîncearcă). Stripe: sesiunea linkului se
  refolosește cât e deschisă și expiră după 35 de minute, a checkout-ului după `bt_ipay_expire_minutes`; înainte de un link de
  plată întreagă, sesiunea checkout-ului comenzii se expiră (`/v1/checkout/sessions/{id}/expire`). Trimiterea linkului pentru
  diferență cere și ea jetonul AdminCsrf. Testele: `tools/dev/test-link-plata.php` (și în testul de fum), cu o bancă BT falsă
  (`tools/dev/lib/bt-fals.php`).
- **Are nevoie de**: magazin și cel puțin o plată cu cardul.
- **Se oprește**: nu se mai trimit linkuri noi; cele trimise se pot plăti.
- **Oprit**: butonul dispare, `/plata/…` dă 404.

### Legătura cu ERP-ul ANDAXI (`erp`)

- **Conține**: Setări → ERP ANDAXI; în comenzi: starea ERP, „Retrimite în ERP”,
  bannerul modulului „Magazin online” din ERP; stocul din ERP pe produse și în
  coș; expeditorul FAN pe gestiuni; cronul `scripts/erp-sync.php` („vizibil”);
  adresele `/api/erp/notificare` și `/api/erp/adrese` (mereu deschise). Tabele:
  `orders.erp_*`, `order_items.erp_*`.
- **Are nevoie de**: magazin. Ține de bani (`'bani' => true` în catalog, ca plățile):
  la CRM trece în „oprit” cel mai devreme după 30 de zile de „se oprește” (OD-36, D7);
  pe site nimic nu citește încă marcajul.
- **Pornește**: pasul de activare scrie `erp_trimite_din` = momentul pornirii, doar
  dacă setarea lipsește cu totul (o valoare goală, ca la înghețarea Bioscem,
  înseamnă „fără prag” și rămâne). Trimiterile o respectă din WP-12 (E1;
  `ErpSync::pragTrimitere` și `filtruPrag`): pornit pe un site care nu l-a avut, ERP-ul nu
  primește tot istoricul „pending”. Cronul `erp-sync.php` și „Retrimite” din Setări → ERP ANDAXI
  nu trimit istoricul pe care ERP-ul nu l-a văzut niciodată: comenzile plasate înainte de prag,
  netrimise și neîncercate de atunci (cronul scrie de ce); contoarele „În așteptare” și „Eșuate”
  le numără la fel (pe acestea separat, cu o notă), iar Admin → Comenzi le arată cu „ERP: înainte
  de legare” (`ErpSync::comenziTinuteDePrag`, același filtru); 🔄 trimite una anume de mână, cu
  confirmare. O comandă de dinainte ajunsă în ERP, sau a cărei trimitere a pornit de la prag (🔄,
  plata, confirmarea OP, o modificare din admin; ținută și de modulul „Magazin online” oprit în
  ERP), e ca oricare alta (`ErpSync::filtruPrag`): o trimitere eșuată a ei se reîncearcă automat,
  cum spune fereastra comenzii („se reîncearcă automat”), iar plata, anularea sau returul unei
  comenzi trimise merg ca înainte (`ErpSync::push`). Cheia goală: fără prag, ca înainte; cheia lipsă (pasul de activare n-a rulat,
  de exemplu baza nu e la zi cu migrările) sau o valoare care nu e o dată: nicio comandă nu pleacă
  automat până la scrierea pragului.
- **Stocul din ERP** (WP-12, C3, din Biovitality): pe paginile magazinului ERP-ul e întrebat cu un
  timeout de 3 secunde (`ErpClient::fromDbRapid`; trimiterile și restul operațiilor folosesc
  `erp_timeout`); un eșec se ține minte 60 de secunde (`cache/erp-stock-esec`: între timp nu se mai
  întreabă deloc), la fel un SKU pe care ERP-ul nu-l cunoaște (`necunoscut_la`, în `cache/erp-stock.json`).
  Rezultatul rămâne „fail open”: fără răspuns, sau pentru un SKU necunoscut, rămâne stocul de pe site.
  În editorul produsului, lângă un stoc venit din ERP, butonul „↻ Ia stocul acum din ERP” (din Bioscem `6476108`;
  `POST /admin/products/{id}/stoc-erp`, al pluginului, cu jetonul formularului, JSON): golește memoria (și eșecul ținut
  minte), cache-ul paginilor și întreabă ERP-ul pe loc de acel produs.
- **Se oprește**: comenzile plasate **înainte** de oprire pleacă în ERP ca de
  obicei, oricând li s-ar confirma plata (EuPlătesc, BT, Stripe, OP) sau ar trece
  prin reîncercările cronului; doar o comandă plasată **după** momentul în care
  ERP-ul a intrat în „se oprește” (ținut minte în `stare-aplicata.json`) nu mai
  pleacă: stă „în așteptare”, cu motivul scris pe ea, și pleacă singură dacă
  pluginul e pornit din nou (fără să consume din încercări). Dacă ERP-ul se
  oprește doar pentru că se oprește magazinul (licența îl are „pornit”),
  checkout-ul e închis și toate comenzile de pe site pleacă. Comenzile trimise își
  duc mai departe modificările, anulările, retururile și AWB-ul; stocul se citește
  în continuare; cronul rulează.
- **Oprit**: site-ul nu mai vorbește deloc cu ERP-ul (`ErpClient` nu se mai
  creează): fără trimiteri, fără stoc și gestiuni din ERP; anulările și retururile
  comenzilor trimise așteaptă pe starea lor; meniul și coloanele ERP dispar;
  cronul iese cu o linie. Explicațiile care spun ce face ERP-ul (în comenzi, în
  Setări plăți, în fișa produsului: „pleacă în ERP”, „factura există deja în
  ERP”, „aprobarea din ERP”; în Setări livrare, numărul de colete schimbat din
  ERP) se scurtează la ce se întâmplă pe site; bifa BT
  „încasează la aprobarea din ERP” se ascunde și își păstrează valoarea; o
  precomandă eliberată doar iese din așteptare. Emailurile BT către magazin
  („aprobând comanda în ERP”, „nu fuseseră aprobate în ERP la timp”) pierd bucata
  despre ERP. „Retrimite în ERP” în masă dă „Modulul nu este inclus în
  abonament”. Cât pluginul e pornit, `ErpModul` (starea modulului din ERP)
  lucrează exact ca înainte.

### Cupoane (`cupoane`)

- **Conține**: meniul Cupoane (tab-urile Cupoane și Coduri unice, WP-35; cu produsele schimbate în masă, WP-21 C12, din
  Biovitality `222ed71`; din 12 nov 2026 coloana „Lot” la ambele stări, cu legătura spre filtrul lotului, iar la „Coduri
  folosite”, sub numărul comenzii, clientul, adresa lui de email și produsele cumpărate, cu cantitățile și totalul); câmpul de cupon din coș, din
  coșul flotant și din checkout; reducerea cu cupon din fereastra comenzii.
  Tabel: `coupons`. Un cod scris cu spații („AZ 987”) găsește cuponul AZ987 când nu există
  exact așa (WP-20, C9, din Biovitality `aed0cee`); comanda ține codul din bază. În tranzacția
  comenzii, rândul cuponului se blochează (`SELECT … FOR UPDATE`) și cuponul se verifică din nou
  (unicul nefolosit, `max_uses_total` sub limită; marcarea unicului trebuie să schimbe exact un rând):
  altfel comanda nu se creează și clientul e trimis în coș cu „Cuponul a fost deja folosit.”.
- **Are nevoie de**: magazin.
- **Se oprește**: câmpul de cupon dispare, un cupon nu se mai aplică unei comenzi
  noi (cererea directă e refuzată, cu mesaj); comenzile existente își păstrează
  reducerea.
- **Oprit**: la fel, plus meniul, reducerea cu cupon din comandă și coloana
  „Cupon” din exportul comenzilor; previzualizările din editorul de pagini fără cupon.
- **Pe un site WooCommerce mutat** (pista D, migrarea `cupoane/0080`): cupoanele WooCommerce importate păstrează regulile pe care
  cuponul de aici nu le are (`coupons.wc_*`: tipul exact, coșul minim și maxim, „doar singur”, excluderile, adresele permise,
  limita pe client și de articole, transportul gratuit) și cine le-a folosit (`cupoane_folosiri`: contul sau amprenta adresei).
  Le aplică checkout-ul magazinului WooCommerce (pista L); coșul de aici nu le citește, deci pe orice alt site nimic nu se schimbă, iar
  importul cere `magazin_wc`, cu care coșul de aici e închis ([MAGAZIN-WC.md](MAGAZIN-WC.md), „D. Datele magazinului”).

### Puncte de fidelitate (`fidelitate`)

- **Conține**: meniul Fidelitate (din WP-35 cu tab-uri; istoricul unui client e în fișa lui, la Clienți); punctele din coș, checkout și contul
  clientului; punctele din fereastra comenzii și din fișa clientului. Tabele:
  `loyalty_points_*`, `users.loyalty_points`, `orders.loyalty_*`.
- **Are nevoie de**: magazin și conturi de clienți.
- **Se oprește**: comenzile noi nu mai folosesc și nu mai câștigă puncte (nici
  afișarea „Primești … puncte”); comenzile existente își primesc punctele la
  finalizare, iar la anulare punctele se întorc.
- **Oprit**: punctele nu se mai văd nicăieri și nu se mai acordă; întoarcerea
  punctelor la anulare merge oricând (banii clientului). Rândurile cu puncte din
  Setări coș flotant dispar și își păstrează valorile la salvare. Nici
  previzualizările coșului și ale contului din editorul de pagini nu le mai arată.

### Recenzii produse (`recenzii`)

- **Conține**: tab-ul și formularul de recenzii de pe produs, stelele din catalog,
  `{{product_review_form}}`, `/review-form/…`, meniul Recenzii (moderare). Tabel:
  `product_reviews`. **Anti-spamul** (WP-21, C10, din Biovitality `8ba8ddd`, `0c682b3`;
  `App\Support\ReviewGuard`, migrarea `recenzii/0030`): câmpul-capcană `review_website`,
  formularul trimis la sub 3 secunde, peste 4 recenzii pe oră de la aceeași adresă (regula
  `IpClient`, IPv6 pe /64), același text în 30 de zile, tipare de atac (SQLi, XSS, JNDI),
  linkuri, BBCode, domenii de test, nume generate. Recenzia suspectă se salvează marcată
  (`is_spam`, `spam_reason`, cu adresa în `ip_address`) și stă în filtrul „Spam”, nu în
  „Pending”; „Detectează spamul” (recenziile primite înainte), „Golește spamul”, „Spam” / „Nu e
  spam” pe rând. Bulina din meniu cu recenziile care așteaptă (fără spam), după setarea
  `recenzii_insigna_meniu` (nucleul 1; Bioscem înghețat 0). Adresa unei recenzii se golește după
  `recenzii_ip_zile` zile (implicit 90, recomandarea OD-15; 0 = cât recenzia), la o recenzie nouă, la
  deschiderea listei din admin și la fiecare rulare a cronului `scripts/abandoned-cart-emails.php`
  (pe un site fără magazin, doar primele două). Un formular fără `review_opened_at` e primit
  `ReviewGuard::ZILE_GRATIE_FARA_MOMENT` (7) zile după migrarea `recenzii/0030` (paginile din cache
  n-au câmpul), apoi e spam („formular fără momentul deschiderii”). „Aprobă” scoate recenzia din spam;
  „Golește spamul” șterge doar spamul neaprobat.
- **Recenziile la pachete** (cerute de proprietar pe 3 decembrie 2026, pentru Biovitality; `App\Support\RecenziiPachete`): bifa
  „Recenziile se pot da și la pachete” stă în Produse → „Pachete produse” (pluginul `pachete_produse`, mai jos; pluginul
  recenziilor n-are o pagină de setări), setarea `recenzii_la_pachete` (implicit și lipsă = `1`, ca până acum). Debifată, un pachet
  (un produs cu conținut) n-are recenzii în public: nu apare în `{{product_review_form}}`, o recenzie trimisă pentru el (pe
  `/produs/{slug}/review` sau `/review-form/submit`) e refuzată cu un mesaj (302, nimic salvat), pagina lui n-are secțiunea, tab-urile
  „Recenzii” și „Lasă o recenzie”, stelele și nici `aggregateRating`/`review` în datele structurate (codurile
  `{{product_reviews_*}}` și `{{product_review_form}}` ies goale; din 4 dec 2026 pleacă și „rândul recenziilor” din șablonul
  paginii, cu textul scris în jurul codurilor, ca să nu rămână „( recenzii)”: o paranteză cu codul în ea, apoi cel mai mare element
  care cuprinde codul, până la 4 niveluri, cu cel mult 40 de caractere de text și fără alte coduri, poze, butoane, formulare sau
  linkuri în afară de cele spre recenzii; `RecenziiPachete::scoateDinSablon`), iar cardurile lui n-au stele (catalogul și categoriile, toate
  designurile, `{{products_by_template:…}}`, produsele similare și `{{product_bundles_section}}`, manechinul); API-urile
  catalogului (`/api/shop/catalog`, `/api/products/best-sellers`) nu mai au `reviews_count`/`reviews_average` pentru el, iar
  ordinea după recenzii nu-i mai numără recenziile. Recenziile lui rămân în bază și în Produse → Recenzii (cu nota „Pachet: nu se
  vede pe site”); bifată la loc, se văd din nou. Pachetele se citesc o dată pe cerere, doar cu bifa scoasă; bifată (sau fără
  `pachete_produse`), paginile sunt octet cu octet cele de dinainte (testul compară setarea lipsă cu `1` și cu bifa pusă la loc).
- **Are nevoie de**: catalog.
- **Se oprește**: recenziile existente se văd, cele noi nu se mai primesc.
- **Oprit**: nimic despre recenzii pe site sau în admin: nici codurile și tab-ul
  „Coduri recenzii” din constructorul de șablon de produs, nici numărul și media
  recenziilor în API-urile catalogului și în produsele similare.

### Precomenzi (`precomenzi`)

- **Conține**: vânzarea fără stoc (eticheta „Precomandă”, limitele), câmpurile de
  precomandă din formularul de produs, coloana și butonul „Eliberează spre ERP”
  din comenzi. Coloane: `products.preorder_*`, `orders.preorder_*`.
- **Are nevoie de**: magazin.
- **Se oprește**: produsele fără stoc nu mai pot fi precomandate; precomenzile
  plasate se eliberează normal din comandă.
- **Oprit**: nimic despre precomenzi pe site sau în admin; câmpurile de precomandă
  ale produselor rămân salvate (formularul de produs nu le atinge). Fără ERP,
  textele lor nu mai pomenesc „Comenzi site” din ERP: precomanda „așteaptă până
  apeși ▶”.

### Oferte BBD (`oferte_bbd`)

- **Conține**: alegerea lotului cu dată minimă de valabilitate pe produs, panoul
  lateral „Oferte”, câmpurile BBD din formularul de produs, caseta „Sertar lateral
  „Oferte”” din Setări magazin (tab-ul Magazin) și pagina **Oferte BBD** (meniul Produse,
  `GET /admin/products/oferte-bbd`, `OferteBbdController`, WP-35 IA-05: toate ofertele, doar
  citire). Coloane: `products.bbd_*`, `order_items.bbd_key`.
- **Are nevoie de**: magazin.
- **Se oprește**: ofertele nu mai apar și nu se mai aplică în coș; comenzile cu
  oferte își păstrează prețul.
- **Oprit**: la fel, plus câmpurile din admin (rămân salvate pe produs) și pagina Oferte BBD
  („Modulul nu este inclus”).
- **Sertarul** rămâne al acestui plugin cât pluginul `sertar_oferte` (mai jos) nu e pornit: exact ca până acum, cu bifa din
  Setări magazin. Cu `sertar_oferte` pornit, sertarul și setările lui sunt ale aceluia (caseta din Setări magazin arată doar o notă).

### Sertar lateral „Oferte” (`sertar_oferte`)

Cerut de proprietar pe 2 decembrie 2026, generic, **gratuit** (prețul 0 îl pune CRM-ul). `App\Support\SertarOferte`,
`SertarOferteController`, vederile `views/admin/sertar-oferte.php` și `views/site/components/sertar-cadouri.php`, sertarul din
`views/layout.php` (același `<aside class="bv-bbd-sidebar">`, aceleași stiluri și același script), testele
`tools/dev/test-sertar-oferte.php` (poarta G-sertar, și în testul de fum pe „toate”) și `tools/dev/sertar-oferte-browser.cjs`. Nu e în niciun pachet și în nicio
licență de dezvoltare; „toate” îl are. **Are nevoie de**: magazin. Fără tabele: setările stau în `settings` (`sertar_oferte_activ`,
`_mod`, `_titlu`, `_buton`, `_max`, `_inaltime_desktop`, `_inaltime_telefon`, `_text_<cheie>`, `_culoare_<cheie>`; gol = implicit).

- **Conține**: Produse → **Sertar oferte** (`GET`/`POST /admin/products/sertar-oferte`; administratorul general și rolul magazin, ca
  orice pagină din Produse; jetonul formularului, un rând în Jurnal activitate `sertar_oferte_salvat`, cache-ul paginilor golit):
  bifa „Afișează sertarul pe site”, **conținutul** („Oferte” sau „Cadouri pe praguri”), titlul din sertar, textul butonului de pe
  margine (cel mult 20 de caractere) și câte produse (sau cadouri) apar, 1–24 (implicit 10). Un text lăsat gol (sau scris exact ca
  implicitul) folosește implicitul conținutului ales.
- **Înălțimea sertarului deschis** (cerută pe 2 decembrie 2026): separat pe calculator (peste 768 px) și pe telefon, în procente din
  înălțimea ecranului, 30–100 (o valoare mai mare devine 100, una mai mică 30; gol sau nevalidă = înălțimea de până acum,
  `SertarOferte::inaltime`). Se scrie ca `<style>` lângă sertar (`SertarOferte::cssInaltime`, `vh` și `dvh`); pe telefon, cu o
  înălțime aleasă, lista nu mai are limita ei de 248 px.
- **Culorile sertarului** (cerute pe 2 decembrie 2026, lângă înălțime): fundalul și textul butonului de pe margine, fundalul și
  textul butonului „Vezi coșul” (`SertarOferte::CULORI`), fiecare cu pătrățelul de culoare și codul (#rrggbb sau #rgb). Gol,
  nevalid sau exact culoarea implicită = culoarea de până acum (se salvează gol). Doar culorile scrise intră în `<style>`-ul de
  lângă sertar (`SertarOferte::cssCulori`); valorile sunt doar coduri hexazecimale, deci nu pot ieși din regula CSS.
- **Lista se derulează și pe calculator**: cu pluginul pornit, panoul sertarului e o coloană cât sertarul, iar lista ia cât
  rămâne și se derulează (cu rotița sau degetul; `SertarOferte::cssBaza`, tot un `<style>` lângă sertar). Înainte, pe calculator,
  cadourile (sau ofertele) care nu încăpeau erau tăiate, fără derulare. Fără pluginul acesta (doar `oferte_bbd`), sertarul e
  neatins.
- **Textele „Cadouri pe praguri”** (secțiunea „Textele cadourilor pe praguri” din pagină, câte un rând, cel mult 80 de caractere,
  `SertarOferte::TEXTE_CADOURI`): pragul („Peste {suma}”), cadourile fără prag („La orice comandă”), cât mai are de adăugat
  clientul („Mai adaugă {suma}”), pragul atins („Deblocat: îl alegi în coș”), sub cadourile fără descriere („Cadou la comandă”) și
  butonul de jos („Vezi coșul”). `{suma}` se înlocuiește cu suma; textele sunt scăpate pe site. Gol (sau exact implicitul) = implicitul.
- **„Oferte”**: produsele cu preț redus (prețul vechi tăiat, inclusiv perioadele de reducere) și, cu pluginul `oferte_bbd` pornit,
  loturile BBD (`BbdSidebarOffers::load`, cu `$cuBbd`); titlul implicit „Produse cu preț redus”, butonul „Oferte”.
- **„Cadouri pe praguri”** (se poate alege doar cu pluginul `cadouri_checkout` pornit; salvarea lui altfel e refuzată, iar dacă
  pluginul cadourilor se oprește după, sertarul nu mai apare și pagina din admin spune de ce): cadourile active, în perioadă, cu stoc
  (aceeași regulă ca în coș, cu coșul vizitatorului), pe praguri, crescător: „Peste 200 lei”, cât mai are clientul de adăugat după
  coșul lui („Mai adaugă 37,02 lei”) sau „Deblocat: îl alegi în coș”, apoi cadourile pragului (poza, numele, descrierea), fiecare cu
  linkul spre `/cos#cadouri`, și „Vezi coșul” la final. Fără niciun cadou de arătat, fără sertar. Titlul implicit „Cadouri la
  comandă”, butonul „Cadouri”. Paginile din cache (doar ale vizitatorilor fără coș) au coșul gol, deci pragurile întregi; un
  vizitator cu produse în coș primește mereu pagina făcută atunci. Orice salvare din admin golește cache-ul, iar cheia paginilor
  are, în acest mod, cadourile în perioadă acum (`SertarOferte::cheieCache`, ca `Campanii::cheieCache`): un cadou care începe sau se
  termină fără nicio salvare nu rămâne (și nu lipsește) din paginile ținute. În orice alt caz cheia e exact cea de dinainte.
- **Cu pluginul pornit, setările lui câștigă**: bifa veche din Setări magazin (`store_bbd_sidebar_enabled`) nu mai contează, iar în
  locul ei caseta arată o notă cu linkul spre Produse → Sertar oferte. **Cu setările implicite** (nimic salvat), sertarul e octet cu
  octet cel de până acum (titlul, butonul, eticheta pentru cititorul de ecran, 10 oferte; testul compară `/`, `/magazin`, `/cos` și o
  pagină de produs cu pluginul oprit, în afară de stilul listei derulabile de mai sus; G-cmp pe „toate”).
- **Paginile campaniilor fără antet și subsol** (`Campanii::faraAntetSubsol`) nu arată sertarul, în orice mod.
- **Se oprește** / **Oprit**: sertarul e din nou cel de până acum, al pluginului `oferte_bbd` (cu bifa din Setări magazin, care se
  vede din nou acolo în locul notei), sau niciunul fără `oferte_bbd`; în „se oprește” pagina din admin spune că setările ei nu se
  mai aplică; oprit, și pagina din admin 403 și intrarea din meniu lipsesc. Setările rămân în bază.

### Produse promoționale (`produse_promo`)

- **Conține**: meniul Produse promoționale; mostrele și cadourile din fereastra
  comenzii și raportul pe client. Tabele: `promotional_products`,
  `order_promo_items` (WP-21, C13, din Biovitality `657c0cf`, `2ebc0cb`, `9cca65b`: „dat la” și
  „dat de”, `given_at`/`given_by` din `produse_promo/0031`, păstrate peste re-salvările comenzii;
  exportul Excel `GET /admin/promo-products/export`, cu `App\Support\XlsxWriter` din nucleu: foile
  „Produse” și „Cui a fost dat”, pe intervalul filtrat; fereastra „Cui a fost dat” derulează). Butonul 🎁 din lista de
  comenzi (`GET /admin/orders/{id}/client-promo`) deschide fereastra clientului pe două zone (Biovitality `f78ecb7`): în
  stânga promoționalele primite, în dreapta ultimele 100 de comenzi ale lui, cu produse, prețuri, transport, total și ce
  promoționale s-au dat pe fiecare („Fără promoționale” altfel); totalul de sus nu numără comenzile anulate, rambursate,
  returnate sau eșuate. Pe telefon, zonele stau una sub alta.
- **Are nevoie de**: magazin.
- **Se oprește**: ca pornit (se folosește doar în admin, pe comenzile existente).
- **Oprit**: nimic promo în comenzi sau în meniu.

### Conturi clienți (`conturi_clienti`)

- **Conține**: `/login`, `/register`, `/contul-meu/…` (profil, comenzi, adrese,
  resetarea parolei), autentificarea cu Google, `{{account_section}}`,
  `{{auth_google_button}}`; meniul Clienți și Conturi clienți;
  dashboard: „Utilizatori” și „Utilizatori recenți”; emailul de bun venit. Tabele:
  `users`, `user_addresses`, `customer_password_resets`.
- **Din vertij** (WP-25): `{{auth_form}}` (VT-C5: formularul de intrare și de înregistrare, doar pe paginile cu adresa
  `login` și `register`, cu capcana anti-robot a codului comun și culoarea principală a temei; câmpurile unui plugin prin
  `inregistrare.formular`); tab-urile pluginurilor în cont (VT-X3, `cont.taburi`, doar cele cu conținut; `cont.antet`
  pentru statistici; decizia OD-20 luată ca recomandarea: pagina de cont a nucleului, nu cea refăcută a vertij; din 12 nov 2026, la
  cererea proprietarului vertij, un site își poate alege din temă pagina contului cu antet, a vertij: `pagina_cont` în
  [PACHETE.md](PACHETE.md), cu aceleași date, tab-uri și formulare);
  confirmarea adresei (VT-C9, OD-19 ca recomandarea, `App\Support\ConfirmareEmail`, migrarea `conturi_clienti/0036`):
  `users.email_confirmed_at`, linkurile din `customer_email_confirmations` (hash sha256, 7 zile, o folosire),
  `GET /cont/confirmare/{token}` (pagina cu butonul) și `POST /cont/confirmare/{token}` (confirmarea), mereu deschise,
  retrimiterea din cont `POST /contul-meu/confirmare-email` cu bugetul ei (5 la 15 minute, separat de înregistrări,
  VT-C8); setarea `customer_email_confirmation_required` (oprită implicit; vertij și Biovitality înghețate pornit, BV din
  decizia proprietarului din 30 octombrie): contul creat cât e pornită primește linkul și nu intră până nu-l folosește,
  conturile de dinainte intră ca înainte.
- **Comenzile fără cont** (regula nucleului G-M4, decizia OD-47, fără setare): o comandă plasată fără cont cu adresa unui
  cont apare în el (și îi completează adresa de facturare) doar după ce clientul dovedește adresa: linkul de confirmare
  (cerut de el, din rândul „Ai comenzi mai vechi făcute cu această adresă…”, textul în `cont_comenzi_neconfirmate_text`;
  nicio trimitere în masă), un link de resetare a parolei folosit sau o logare cu Google. Atunci punctele de fidelitate în
  așteptare ale acelor comenzi se revendică și comenzile se leagă de cont (`orders.user_id`, un rând „cont_comenzi_legate”
  în Jurnal activitate); la înregistrare sau la logare, fără adresa dovedită, nu se revendică nimic.
  **Revizuirea WP-25** (dovada e a unei adrese, nu a contului): linkul ține hash-ul adresei la care a plecat
  (`customer_email_confirmations.email_hash`, migrarea `conturi_clienti/0038`) și confirmă doar dacă adresa contului e tot
  aceea; resetarea și Google confirmă doar adresa pe care au dovedit-o; o adresă schimbată (din cont sau din admin) își
  pierde confirmarea. Linkul se deschide într-o pagină cu un buton (deschiderea singură nu confirmă nimic): cel cerut din
  cont se apasă logat în acel cont, cel de înregistrare cere parola contului (cine și-a făcut cont cu adresa altuia nu-l
  poate confirma prin proprietarul adresei). Resetarea parolei închide celelalte sesiuni ale contului
  (`users.session_version`, verificată de `CustomerAuth`); prima intrare cu Google într-un cont neconfirmat, cu parolă,
  anulează parola veche și sesiunile lui (rândul „cont_parola_anulata_google” în Jurnal activitate).
- **Din Biovitality** (`0e54737`, 5 noiembrie; aceeași regulă, pe care codul comun o avea deja): bifa „Cere confirmarea
  adresei de email” în Conturi clienți (`customer_email_confirmation_required`, acțiunea `save_email_confirmation`);
  `GET /contul-meu/confirmare/{token}` (mereu deschisă), adresa linkului din emailurile trimise de codul Biovitality, duce
  (302) la `/cont/confirmare/{token}`; migrarea adoptivă `conturi_clienti/0053` aduce schema confirmării făcută de codul
  Biovitality la regula de aici (implicitul NULL al lui `users.email_confirmed_at`, linkurile BV legate de adresa lor), iar
  pasul `site/biovitality/0001_confirmare_email` păstrează bifa BV oprită (`customer_email_confirmation_enabled` = 0).
- **Pe un site WooCommerce mutat** (`wp-compat.json` → `magazin_wc`; [MAGAZIN-WC.md](MAGAZIN-WC.md), pista A): contul la
  adresele WooCommerce, `GET`/`POST /my-account` și `/my-account/{endpoint*}` (cu condiția `magazin_wc`). Pista L (făcută): intrarea
  (cu emailul sau numele de utilizator WordPress), contul nou, „Ai uitat parola?”, panoul, comenzile, o comandă, adresa de
  facturare, detaliile contului și ieșirea, pagini noi în forma contului CMS-ului; emailurile contului în forma CMS-ului (BrandedEmail);
  descărcările (pista I) și metodele de plată (pista H): 404 până la pistele lor ([MAGAZIN-WC.md](MAGAZIN-WC.md), „L. Magazinul,
  partea 2”).
  Migrarea `conturi_clienti/0076` (pista D, făcută): `users.wp_user_id`, `wp_login` și tabelele `metode_plata_salvate` (cardurile
  salvate la Stripe, importate din WooCommerce), `parole_setare` (linkurile de setare a parolei ale pistei L: contul nou din checkout,
  „Ai uitat parola?”). Importul WordPress aduce conturile clienților cu
  hash-ul parolei WordPress (login-ul îl știe și îl trece pe bcrypt la prima logare) și adresele lor ([MAGAZIN-WC.md](MAGAZIN-WC.md),
  „D. Datele magazinului”). Pe orice alt site rămân goale.
- **Ziua ultimei logări** (30 nov 2026, migrarea `conturi_clienti/0086`, pentru automatizarea „Fără logare de X zile”):
  `users.last_login_at` (`DATETIME NULL`) se scrie la fiecare intrare în cont, oricare ar fi calea (parola, înregistrarea,
  Google, linkul de confirmare, linkul unei cereri de membru: toate trec prin `CustomerAuth::login`), pe orice site cu conturi,
  cu sau fără automatizări. Doar în bază: nu se arată nicăieri și nu schimbă nicio pagină; o greșeală (sau o bază încă fără
  coloană) nu oprește logarea. NULL = nu s-a logat de la actualizare. O citește doar scanarea automatizărilor. Pe copia de
  verificare se golește (regulile Bioscem 29: activitatea unei persoane).
- **Are nevoie de**: nimic.
- **Se oprește**: ca pornit (clienții își văd contul și comenzile).
- **Oprit**: fără conturi pe site (linkurile „Contul meu”/„Autentificare” se scot);
  „Încercări de comandă” (fosta Securitate formulare) arată doar încercările de comandă (și dispare cu totul fără
  magazin);
  emailurile de comandă duc la prima pagină în loc de „Comenzile mele”; emailul
  de bun venit nu mai pleacă (nici în „Trimite email test”). La cupoane,
  restricția „Doar pentru utilizatori” dispare și se păstrează la salvare.

### Blog (`blog`)

- **Conține**: `/blog`, articolele, API-ul blogului, codurile `{{blog_posts}}`,
  `{{latest_posts}}`, `{{category_*}}`, `{{next_event_*}}`, articolele de pe prima
  pagină, meniul Blog; din vertij (WP-24, VT-C4) cardurile de eveniment în sliderul `{{category_posts}}` (doar pentru
  postările cu data unui eveniment: data în colț, locația, „Vezi detalii”; săgețile și punctele merg card cu card),
  `{{category_event_rows:slug}}` (rânduri compacte, câte 3 pe pagină) și `{{category_grid_paged:slug1,slug2}}` (grila
  din mai multe categorii, câte 6), cu clasele `vtcs__`/`vtcg__`/`vter__` ale conținutului vertij; videoul postării și al evenimentului următor (`VideoEmbed`, din
  vertij `0fc2b2c`: YouTube, Vimeo sau un fișier video urcat în Galerie; playerul YouTube
  sau Vimeo se încarcă singur doar cu acordul pentru „Conținut extern” (bannerul de cookie-uri), altfel la apăsarea
  casetei „Pornește videoclipul”; Vimeo cu `dnt=1`). În builderul newsletterului (30 nov 2026, la Newsletter): blocul „Articole
  blog” (ultimele articole, alese la trimitere, `App\Support\ArticoleEmail`) și grupul de șabloane Blog. Tabele: `blog_*`.
- **Blogul avansat** (WP-22, din Biovitality `c078bd5` … `6ea2cb1`; migrarea `blog/0033`):
  etichetele (`blog_tags`, `blog_post_tags`), bibliografia (`blog_posts.references_html`), lățimea
  copertei (`featured_image_width`), id-ul din WordPress (`wp_post_id`). Comutatorul
  `blog_avansat` (OD-13 luată ca recomandarea, de confirmat de proprietar: un singur comutator; nucleul 1, Bioscem înghețat 0,
  `App\Support\BlogAvansat`): pe `/blog` căutarea (`?q=`, fără grijă la diacritice, cu termenul
  evidențiat; `App\Support\BlogSearch`) și chips-urile categoriilor cu articole publicate (cu
  numărul lor; `?categorie=`, `?eticheta=`); în articol cuprinsul automat (ancore pe H2/H3,
  `App\Support\BlogToc`), iar șablonul implicit are în plus cuprinsul, bibliografia, etichetele,
  articolele similare și stilurile H4–H6; secțiunea veche „Articole interesante” a unui șablon
  (`data-blog-related-list`, umplută din JavaScript la întâmplare) o umple serverul cu articole
  din aceleași categorii și etichete (`App\Support\BlogRelatedPosts`). Cu el oprit, `/blog` și
  articolele sunt cele de dinainte. **Mereu** (fără date noi nu schimbă nimic): bibliografia și
  citările „[1]” legate de ea (`App\Support\BlogReferences`, ancora `#surse` păstrată), etichetele
  articolului (adăugate la sfârșit unui șablon fără `{{blog_tags}}` / `{{blog_references}}`),
  coperta sub 100%, tokenurile noi într-un șablon (`{{blog_toc}}`, `{{blog_references}}`,
  `{{blog_tags}}`, `{{blog_related_posts}}`, `{{blog_image_width}}`), paginile
  `/blog/categorie/{slug}` și `/blog/eticheta/{slug}` (o categorie inactivă sau un slug necunoscut:
  404, pagina magazinului). Stilurile și derularea lină (`public/assets/css/blog-avansat.css`,
  `public/assets/js/blog-anchors.js`) se încarcă doar pe un articol care le folosește. Textele
  listei și ale articolului din setări (DB-13): `blog_eticheta_lista`, `blog_titlu_lista`,
  `blog_descriere_lista`, `blog_autor_implicit` (gol = numele site-ului; și inițiala lui),
  `blog_categorie_implicita`; fiecare site vechi le are înghețate la ale lui.
- **Editorul blogului avansat** (WP-23, din Biovitality `c078bd5`, `9c549c7`, `49c4f5b`, `3ea6a31`,
  `e2c33d3`): H5/H6 și „Text normal”, aliniere, chenarul pozelor din text (lățimea în procente),
  lățimea copertei, bibliografia (cu numerotare și renumerotare), etichetele (create la salvare,
  cu sugestii; `syncBlogPostTags`), dialogul de link (Ctrl+K, cu trimiterile la bibliografie),
  textul alternativ al pozelor, cardul Google (60/155 de caractere), previzualizarea desktop/telefon
  (`POST /admin/blog/posts/preview`, același cod ca pe site), „Salvează ca draft”; slug-ul unei
  postări noi păstrează literele cu diacritice (`Slug::make`); duplicarea copiază și bibliografia,
  lățimea copertei și etichetele; lista din admin își schimbă paginile fără reîncărcare. Câmpurile
  noi se scriu într-o instrucțiune separată, care tace pe o bază fără migrarea `blog/0033` (postarea
  se salvează ca înainte). Editorul se reface în Faza D.
- **Autorul ascuns** (cerut de proprietar pe 4 dec 2026, pentru Biovitality; `App\Support\BlogAutori`): bifa „Arată autorul la
  articole” din **Blog → Autori**, secțiunea „Afișare pe site” (setarea `blog_arata_autor`; bifată sau lipsă = ca până acum, paginile
  octet cu octet; salvarea cere jetonul formularului, scrie `blog_autor_afisare_salvat` în Jurnal activitate și golește cache-ul
  paginilor). Debifată, autorii rămân în bază, la articole și în admin (se administrează ca înainte), dar pe site nu se mai vede niciun
  autor: cardurile listei (`/blog`, categoriile, etichetele, căutarea, `{{blog_posts}}`, și previzualizarea lor din editorul de
  pagini) fără numele și poza autorului; articolul — în șablonul implicit fără numele din rândul de sus (data nu mai are „•” în
  față), în orice șablon elementele autorului scoase (cele cu o clasă `author`/`autor`, de exemplu `author-box`, cu tot ce au
  înăuntru; un element care are doar un token al autorului; poza `{{blog_author_avatar}}`; un link spre `{{blog_author_url}}`;
  separatorul lipit de ele, `<span>•</span>`), iar tokenurile `{{blog_author_name}}`, `_bio`, `_avatar`, `_url`, `_initials` rămase
  (texte, atribute, CSS, JS) goale; articolele de pe prima pagină (`{{latest_posts}}` și pagina din cod) fără eticheta autorului;
  `/api/blog/posts` și `/api/blog/posts/{slug}` cu câmpurile autorului goale (cheile rămân); datele structurate BlogPosting cu
  autorul firma (`Organization`, numele magazinului; Google cere un autor). Nu există pagini de autor (linkul `{{blog_author_url}}`
  ducea la `/blog?autor=…`, adică la lista întreagă), deci nu e nimic de dat 404 sau de scos din sitemap; nu există flux RSS; blocul
  „Articole blog” din emailuri și articolele similare nu arătau autorul. Testul: `test-blog-avansat.php`, partea J.
- **Pe un site WordPress mutat pe cadrul capturat** ([MAGAZIN-WC.md](MAGAZIN-WC.md), „B. Blogul”, pista B): importul aduce
  articolele publicate în `blog_posts` (cu `wp_post_id`), categoriile, etichetele și SEO-ul lor; pagina fiecărui articol rămâne cea
  capturată, la adresa lui WordPress, cu titlul, conținutul și poza principală din panou (regiunile `articol:*`), doar cât e publicat.
  Listele (pagina blogului, paginile ei următoare, arhivele categoriilor) se randează din articolele din panou în markup-ul modulului
  Divi (regiunile `blog:lista`, `blog:categorii`); rutele blogului CMS-ului (`/blog`, `/blog/{slug}`, `/blog/categorie/…`,
  `/blog/eticheta/…`, `/api/blog/posts…`) nu există pe un site `magazin_wc` (condiția `fara_magazin_wc`). Fluxul RSS (`/feed/`) se
  face din articolele din panou, în forma fluxului capturat (`BlogCapturat\Flux`). Căutarea (`/?s=`, cu șablonul ei capturat) găsește
  paginile, articolele publicate și produsele, în pagina de rezultate a temei (`BlogCapturat\Cautare`, regiunea `cautare:rezultate`).
  Un articol scris în panou are pagina la `/<slug>/`, în documentul-șablon al articolelor (pagina unui articol importat, cu capul
  pe jetoane: SEO, date, autor, JSON-LD; `BlogCapturat\ArticoleNoi`); un slug schimbat mută adresa, cu 301 de la cea veche. O
  categorie fără arhivă capturată (nouă din panou) are arhiva în documentul-șablon al categoriilor (`BlogCapturat\CategoriiNoi`), iar
  sitemap-urile articolelor și categoriilor (AIOSEO) se fac din panou, în forma celor capturate (`BlogCapturat\Harta`).
- **Are nevoie de**: nimic. **Se oprește**: ca pornit. **Oprit**: nimic din blog
  pe site, în pagini, în meniu sau în harta site-ului; titlul pus chiar înaintea
  codului (`<h2>Din blog</h2>`) pleacă odată cu el; rolul „Administrator Blog” nu
  se mai oferă (cine îl are îl păstrează); paginile de categorie, de etichetă și căutarea
  (`/blog/...`, `/blog?q=`) dau 404 ca restul blogului; builderul newsletterului nu mai oferă blocul „Articole blog” și
  șabloanele Blog, iar un bloc „Articole blog” dintr-un email salvat nu mai desenează nimic.

### Newsletter (`newsletter`)

- **Conține**: meniul Newslettere, Șabloane newsletter, Liste abonați, Formulare opt-in, Statistici newsletter
  (și campaniile); formularele de abonare; cronul
  `scripts/newsletter-campaigns.php` („vizibil”); dezabonarea și urmărirea
  deschiderilor/clickurilor (mereu deschise). Tabele: `newsletter_*`,
  `orders.nl_campaign_id`. Din Biovitality (WP-21, C11): destinatarii unei campanii filtrați și
  paginați pe server, fără reîncărcarea paginii (`95f904f`, `f4dd2c0`); diagnosticul unei campanii
  în `tools/newsletter/diagnostic-campanie.php` (doar numere, fără adrese); blocurile din coloane fără
  fundal propriu și cu aliniere (`b9fcaf8`; un fundal gol nu mai scrie `background:;`); blocul
  „Video / TikTok” (`84e29a9`: coperta cu buton, nu player; `POST /admin/emails/builder/video-lookup`
  ia titlul și coperta prin oEmbed de la TikTok, YouTube, Vimeo și păstrează coperta în
  `uploads/video-thumbs`; ruta e și a magazinului, ca preview-ul); popup-ul de abonare în
  `public/assets/{css,js}/optin-popup.*` (`855dab2`, folosit de antetul Biovitality). Din 4 dec 2026, după „Mă abonez” reușit
  popup-ul **nu se mai închide singur** (înainte: după 2,2 s, mesajul dublei confirmări nu apuca să fie citit): formularul și „Nu acum”
  pleacă, mesajul serverului rămâne într-un chenar verde (`aria-live="polite"`, pus de script dacă antetul nu-l are), dedesubt apare
  butonul „Închide” (făcut de script, `.bv-optin__done`), care primește focusul și e descris de mesaj. Se închide din „Închide”, „×”,
  Esc sau clic pe fundal; orice închidere după abonare păstrează amânarea de 365 de zile (`bv_optin_pana_la`). Până la abonare, ca
  înainte: doar „×” și „Nu acum” închid (o zi), fundalul doar clatină fereastra, Esc nu face nimic; o eroare lasă formularul, cu
  mesajul roșu. `[hidden]` ascunde acum și formularul (`.bv-optin__form{display:block}` îl acoperea: formularul rămânea vizibil sub
  mesaj). Celelalte formulare de abonare (Formulare opt-in → „Cod embed”, puse în pagini sau în subsol) trimit formularul normal și
  arată mesajul ca flash pe pagina următoare, fără nicio ascundere automată. Testul: `test-newsletter.php`, partea P.
  Din Bioscem (WP-R din 30 oct, `e2e2d77` … `739f58c`): fiecare abonat primește o campanie o singură dată (lacăt pe campanie,
  adresa trecută „pending” înaintea trimiterii; o trimitere neconfirmată de serverul de email rămâne „unknown”, nu se reia), un
  mesaj respins se reîncearcă de cel mult 3 ori, după 5 respingeri la rând campania trece în „Oprit” (`last_error`) și așteaptă
  „Reia trimiterea”; „Oprește trimiterea”, „Anulează programarea”; un newsletter care a plecat nu se mai modifică, nu se
  programează și nu se retrimite; antetele `List-Unsubscribe` / `List-Unsubscribe-Post`. Formularul public face **dubla
  confirmare** (`newsletter_cereri_confirmare`: limite pe adresă, pe IP — `IpClient::adresa()`, IPv6 pe /64 —, pe tot site-ul
  300 pe oră, nota `newsletter_limita_globala_atinsa` în admin; rutele `GET/POST /newsletter/confirmare/{token}`); linkul de
  dezabonare arată butonul „Confirm dezabonarea”, iar `POST /newsletter/unsubscribe/{token}` (butonul și dezabonarea „cu un clic”
  a clientului de email) e **mereu deschis**, ca GET-ul; un abonat șters intră pe lista „nu trimite” (`newsletter_suprimate`, doar
  amprenta SHA-256 a adresei); importurile și adăugarea din admin nu reactivează un dezabonat. Linkurile se semnează cu o cheie
  aleatoare (`NEWSLETTER_SECRET` din `.env`, altfel `newsletter_cheie_semnare`, `Settings::secretGenerat`); cheia de dinainte
  (WP-17) verifică doar linkurile trimise înainte, până la pragul `newsletter_cheie_limita` (amândouă în `Settings::CHEI_ASCUNSE`).
  Builderul unei campanii are pașii Conținut → Destinatari → Verificare → Trimite / Programează (`views/admin/emails/newsletter/`,
  `public/assets/js/admin/newsletter-pasi.js`), lista de verificare (`NewsletterVerificare`, `POST /admin/emails/builder/verificare`,
  a pluginului; adresele din afara site-ului cerute doar dacă sunt publice, fără redirecționări) și „Alege un șablon” cu
  șabloanele magazinului (`NewsletterSabloane`: logo-ul și culorile din tema pachetului, `tema.json` → `newsletter`, altfel fără
  logo și paleta neutră; fără catalogul pe site, fără carduri de produs; fără magazin, fără prețuri). Componentele adminului
  folosite de pași (`views/admin/componente/`) sunt ale nucleului ([ui/README.md](ui/README.md)). Previzualizarea Desktop / Mobil
  din builder (26 nov 2026): fiecare clic pune emailul într-un cadru izolat nou, pus în pagină vizibil înainte de `srcdoc` (înainte,
  același cadru era ascuns și reîncărcat la fiecare clic: după prima previzualizare, Mobil și din nou Desktop puteau rămâne un chenar
  alb gol până la „Salvează”); doar ultimul clic se pune (un răspuns întârziat nu-l mai acoperă); o eroare (sesiune expirată, refuz)
  se scrie în locul lui „Se generează previzualizarea…”; înălțimea cadrului e a emailului (`body`, trimisă la fiecare schimbare de
  mărime), și în pasul Verificare, nu mai crește la fiecare clic. Un titlu (Header) tras într-o coloană a unei secțiuni pornește cu
  textul închis (`#1f2937`): fără fundal propriu, textul alb implicit era alb pe coloana albă (nevăzut pe pânză și în email); titlurile
  puse deja așa își păstrează culoarea.
  **Builderul, varianta „C – clasic, curățat” (26 nov 2026, aprobată de proprietar)** — `views/admin/emails/builder.php` (așezarea,
  stilul) și `builder-script.php` (scriptul, tot în pagină); același pentru newslettere, șabloanele lor și emailurile comenzilor:
  - **Așezarea.** Bara de sus: ← Înapoi, numele, starea (Ciornă…), starea salvării, Anulează / Refă, Editez / Desktop / Mobil,
    Salvează, Continuă la destinatari (pașii newsletterului rămân sub ea). Stânga, paleta de 260 px cu căutare și trei grupuri:
    Magazin (Logo, Meniu, Produse — cu catalogul pe site —, Cod reducere — cu magazinul), Conținut (Titlu, Text, Imagine, Buton,
    Video, Citat, Countdown — nu în emailurile comenzilor —, Articole blog — cu blogul pe site, nu în emailurile comenzilor —), Așezare (2 coloane, 3 coloane, Separator,
    Spațiu) și „Mai mult” (coloanele 60/40, 40/60, 70/30, 30/70, Social media).
    Un bloc se adaugă cu clic (după blocul ales; într-o coloană, dacă e ales un bloc din ea) sau trăgându-l în email ori într-o
    coloană. Mijloc: subiectul și emailul de 680 px (lățimea emailului pe calculator), desenat cu același HTML ca
    `NewsletterService::renderBlock` (varianta de calculator), blocurile lipite, fără benzi gri între ele (o linie albă de sus a unei
    poze se vede ca în inbox), subsolul automat dedesubt. Blocul ales are chenar, eticheta lui (și într-o coloană) și ⠿ (tragere)
    ↑ ↓ Duplică Șterge. Desktop / Mobil arată în același loc emailul randat de server (`/admin/emails/builder/preview`) la 680 / 375
    px (sub 641 px emailul își pune singur mărimile de telefon, deci „Desktop” e 680, nu 640 ca în machetă). Dreapta, panoul de 340
    px cu Conținut / Aspect / Afișare (fără bloc ales: subiectul, numele și setările șablonului). Sub 1600 px meniul adminului se
    strânge singur (dacă omul nu l-a deschis anume), ca la 1366 px să încapă emailul și cele două panouri.
  - **Scrisul pe pânză.** Textul, titlul și citatul blocului ales se scriu direct în email (contenteditable), cu bara mică B / I / U /
    link / culoare / scoate formatarea; Enter = rând nou. Textul ajunge în bloc în formatul de până acum (text cu rânduri noi și
    etichetele editorului; culoarea ca `<span style="color:#rrggbb">`), câmpul „Textul” din panou rămâne. Lipirea aduce doar text.
    Pânza desenează textul ca serverul: totul scăpat, apoi doar etichetele editorului (`allowRichTags`), deci un text cu cod nu rulează
    în admin ([SECURITATE.md](SECURITATE.md), „Builderul newsletterului”).
  - **Logo** — logo-ul site-ului (tema pachetului `tema.json` → `newsletter.logo`, ca șabloanele; altfel `email_logo_url`, apoi
    `store_logo_url`; fără niciunul, numele magazinului scris mare) pe fundal alb, cu mărimea (lățimea în px), alinierea, linkul (prima
    pagină) și o altă poză, opțional. **Meniu** — categoriile catalogului cu adresele lor (`/categorie/<slug>`), alese din listă,
    reordonate, redenumite, sau linkuri scrise de mână; fundalul și culoarea textului. **Cod reducere** — codul (cupoanele active ale
    magazinului, fără cele unice, sugerate), textul de deasupra și de dedesubt, culorile.
  - **Countdown** (3 dec 2026, cerut de proprietar; tipul `numaratoare`, `App\Support\NumaratoareEmail`, `FontLinii`, `GifAnimat`):
    o numărătoare inversă zile : ore : minute : secunde, ca **GIF animat făcut de site când se deschide emailul**, ca la magazinele
    mari. În newslettere, șabloanele lor și emailurile automatizărilor (nu în emailurile comenzilor). Setările: până la **o dată și o
    oră** (câmpul datetime-local, ora României: `sfarsit` = „2026-12-24T23:59”) sau, doar în emailul unei automatizări de marketing cu
    magazinul (unde e și „Cod unic”, `numaratoareCod`), până **expiră codul unic al fiecărui abonat** (`mod` = `cod`, mai jos); textul
    de deasupra (opțional, HTML, ca la „Cod reducere”), textul de după sfârșit (de exemplu „Oferta s-a încheiat”, desenat în imagine),
    etichetele (zile / ore / min / sec, desenate cu litere mari; doar literele fontului: A–Z, ă â î ș ț, cifrele și semnele obișnuite),
    mărimea (Mică 360 px, Medie 480, Mare 600; înălțimea 118 px la 600), alinierea, culorile (fundalul, căsuțele, cifrele, etichetele și
    textul de la final, textul de deasupra) și un link opțional (toată imaginea e un `<a>`, deci trece prin urmărirea clicurilor ca orice
    link). Pe pânză blocul e desenat cu HTML (aceeași așezare, timpul de acum, în ora României); Desktop / Mobil arată imaginea adevărată.
    În email: `<img>` cu lățimea și înălțimea în etichetă (Outlook) și `max-width:100%` (telefon), textul alternativ „Timp rămas până pe
    24.12.2026, ora 23:59”. **Imaginea**: `GET /newsletter/numaratoare/{parametri}.{semnatura}.gif` — `parametri` = base64url al
    setărilor imaginii (sfârșitul ca timestamp, lățimea, cele patru culori, etichetele, textul de la final; nicio dată personală),
    `semnatura` = `NewsletterService::semneaza('numaratoare|' . parametri)` (cheia secretă a newsletterului): o semnătură greșită, alți
    parametri sau o formă greșită dau 404, deci nimeni nu poate cere site-ului altă imagine. Răspunsul îl dă `public/index.php` înaintea
    sesiunii (ca `POST /api/statistici`: fără cookie, fără fișier de sesiune), cât pluginul `newsletter` e pe site (oprit: 404); ruta
    există și în router, pentru `verifica-rute`. `Content-Type: image/gif`, `Cache-Control: no-store, no-cache, must-revalidate,
    max-age=0`. **Cadrele**: 60, câte o secundă, de la secunda cererii (sau până la 00:00:00:00, unde se oprește); GIF-ul se joacă o
    singură dată și rămâne pe ultimul cadru (fără extensia NETSCAPE2.0 de repetare: o repetare ar întoarce timpul cu un minut);
    după sfârșit un singur cadru cu 00 și textul de după sfârșit în locul etichetelor. Outlook pe Windows arată doar primul cadru
    (timpul de la deschidere, fără să se miște): nota din panou o spune. Zilele peste 99 au trei cifre mai mici (cel mult 999).
    **Desenul**: doar GD, fără FreeType și fără fișier de font: cifrele și literele sunt trasee ale fontului nostru (`FontLinii`, linii
    groase cu capete rotunde), desenate de 4 ori mai mari și micșorate (margini netede), cu o paletă fixă de 64 de culori (cele patru
    culori și treptele dintre ele); primul cadru e imaginea întreagă, următoarele doar cifrele căsuțelor care s-au schimbat (de obicei
    secundele), puse peste. GD scrie un singur cadru, deci `GifAnimat` (scris aici, după specificația GIF89a) ia din `imagegif()` fiecărui
    cadru tabelul culorilor și datele LZW și le pune cap la cap: antetul, tabelul global, extensia de control a fiecărui cadru (1 s,
    „nu șterge”), descriptorul cu poziția bucății. Un GIF de 600 px: ~43 KB, 30–70 ms; după sfârșit ~5 KB. **Cache**:
    `storage/cache/numaratoare/<sha1(parametri)>-<secunda>.gif` (după sfârșit `-gata`), scris atomic; fișierele mai vechi de 5 minute
    se șterg (cel mult o dată pe minut). **Modul „până expiră codul”**: la trimitere (`renderHtmlFromBlocks` cu semnele pe abonat)
    blocul devine un semn (comentariu HTML, ca la produsele „Recomandate”), iar `NewsletterService::numaratoareAbonat($html, $sfarsit)`
    îl înlocuiește cu imaginea semnată pentru sfârșitul acelui abonat: `Trimitere::compune` dă `cod_reducere.expira` al rulării (ora
    aplicației), deci semnătura acoperă sfârșitul fiecăruia. Fără cod în rulare (niciun pas „Cod unic de reducere” înainte) blocul nu
    apare; într-o campanie (fără coduri) la fel. Testul unui pas și previzualizările folosesc codul de exemplu (`Servicii::exemple`,
    peste 14 zile), builderul și emailul salvat un sfârșit de exemplu peste 14 zile. Testele: `test-newsletter.php` (N, G22) și
    `test-automatizari.php` (sfârșitul fiecărui abonat într-un email trimis, paleta).
  - **Produse** (`App\Support\ProduseEmail`, folosibil și de automatizări): „Aleg eu” (căutare după nume sau cod, cel mult 12
    produse, reordonate; la trimitere se iau numele, poza și prețul de atunci, un produs oprit sau șters nu mai apare) sau
    „Automat”, ales la trimitere: cele mai vândute în ultimele N zile (fără comenzile anulate, eșuate, rambursate, returnate,
    neplătite; prea puține vânzări: completat cu cele noi), produse noi, din categoria X (principală sau suplimentară), reduse acum
    (prețul redus sau o perioadă de reducere în curs, ca oferta campaniei), „Recomandate fiecărui abonat” (din categoriile ultimei lui
    comenzi după adresa de email, fără ce a cumpărat; fără comenzi, cele mai vândute în 90 de zile). La „Automat” intră doar produse
    active, cu poză (nu SVG: Gmail nu le arată), neascunse din catalog. 1, 2 sau 3 pe rând (pe telefon unul sub altul, coloane
    „spongioase” cu tabel pentru Outlook); prețul doar cu magazinul pe site. „Recomandate” se aleg pentru fiecare destinatar:
    `sendCampaignNow` randează emailul o dată cu un semn (comentariu HTML) în locul blocului, iar `NewsletterService::produseAbonat`
    îl înlocuiește pentru fiecare abonat (testul primește recomandările adresei de test; previzualizarea, „Vezi” din Emailuri trimise
    și emailul salvat, cele mai vândute). Celelalte „Automat” se aleg o dată la fiecare lot al trimiterii.
    **„Produsele din ultima comandă”** (din 3 dec 2026, cerut de proprietar), tot pe abonat, cu același semn: produsele celei mai
    noi comenzi a destinatarului, după adresa de facturare (`billing_email`, fără majuscule și spații; ca „Recomandate” și condițiile
    automatizărilor), fără comenzile șterse și fără `AcasaAdmin::FARA_VANZARE` (anulate, eșuate, rambursate, returnate, neplătite).
    Într-un email de automatizare a cărui rulare are o comandă (`comanda_id`: „Comandă plasată”, „Comandă finalizată”),
    `Trimitere::compune` dă comanda rulării, deci se arată produsele ei, nu ale unei comenzi mai noi. Produsele: în ordinea liniilor,
    o dată fiecare, fără liniile cadou, doar cele care se mai pot arăta (active, cu poză, neascunse din catalog), cel mult „Câte
    produse”, cu cardurile obișnuite (poza, numele, prețul de acum, butonul spre pagina produsului; nimic din comandă în linkuri).
    Cine n-are nicio comandă (sau ale cărui produse nu mai există): după câmpul „Dacă nu are comenzi” (`fara_comanda`), blocul nu
    apare deloc (`ascunde`, implicit; nici titlul) sau are cele mai vândute din 90 de zile (`vandute`). Fără adresă (pânza
    builderului, previzualizarea, „Vezi”, emailul salvat) și la un email de test (campania sau pasul unei automatizări) a cărui
    adresă n-are comenzi: exemplul, produsele celei mai noi comenzi a magazinului care mai are produse (altfel cele mai vândute);
    pe pânză blocul are nota „Pentru fiecare client: produsele din ultima lui comandă” (doar acolo, nu în email).
    **„Produsele din coș”** (`sursa` = `cos`, din 3 dec 2026, cerut de proprietar), tot pe abonat, cu același semn: doar în emailurile
    automatizărilor „Coș abandonat” (mai jos, „Automatizări newsletter”). Builderul o oferă doar acolo (`declansator` din
    `AutomatizariController::datePentruBuilder` → `produseCos` în datele paginii; în căutarea paletei și „cos abandonat”); într-o
    campanie, un șablon sau alt flux nu apare în listă, iar un bloc salvat cu ea (de exemplu copiat) e la trimitere ca un coș gol
    (pe pânză, o notă în locul exemplului). `Trimitere::compune` dă coșul rulării (`cos_id` din contextul ei =
    `cart_abandonments.id`, pus de `Declansatoare::scaneazaCosuri`). Coșul nu ține id-urile produselor: `cart_snapshot` e textul
    scris de `SiteController::cartHeartbeat` („<nume> x<cantitate> - <total> RON” pe rând, același text din care emailul clasic își
    face lista), deci `ProduseEmail::liniiCos` îl citește ca `OrderMailer` și produsul se găsește după nume (exact, neșters; dintre
    mai multe cu același nume, întâi cel care se poate arăta, apoi cel mai vechi); un produs redenumit după ce a fost pus în coș nu
    se mai găsește. Un coș scris ca JSON cu `product_id` (datele demo) se citește după id. Produsele: în ordinea din coș, o dată
    fiecare (cantitățile adunate; „× 2” sub nume de la 2 bucăți, pe pânză la fel), doar cele care se mai pot arăta, cel mult „Câte
    produse”, cardurile obișnuite (prețul de acum; nimic din coș în linkuri). Variantele, mărimile și loturile BBD sunt ale
    produsului de bază (linia coșului are numele lui); cadoul ales nu e o linie a coșului, deci nu apare. Coș gol (sau fără niciun
    produs rămas), coș necunoscut, fără coș: același câmp, aici „Dacă coșul e gol” (`fara_comanda`: ascunde / cele mai vândute din
    90 de zile). Pânza, previzualizarea și testul: exemplul, cel mai nou coș abandonat al magazinului care mai are produse (altfel
    cele mai vândute), cu nota „Pentru fiecare client: produsele din coșul lui”; merge și într-o coloană, ca mai jos.
    **Într-o coloană** (din 3 dec 2026): „Produse” se poate pune și într-o secțiune cu 2 sau 3 coloane (tras din paletă, cu clic
    cu un bloc din coloană ales, sau din „+ Adaugă” al secțiunii; doar cu catalogul pe site). Acolo cardurile stau câte unul pe
    rând, cât coloana (cel mult 320 px; într-o coloană de 50%, cardul de 280 px și poza de 244), și câte cel mult două doar de la
    400 px (coloana de 70%): două carduri de ~140 px ar avea poze mici și butonul mai lat decât cardul. Lățimea pozei e scrisă și
    în etichetă (Outlook), celula Outlook a cardului e toată coloana. Pe telefon coloanele trec una sub alta, cardurile rămân cât
    coloana. Un bloc pe abonat dintr-o coloană își ține lățimea coloanei în semn (`_latime`), deci `produseAbonat` îl desenează la
    fel. Din coloană blocul pornește cu 2 produse, câte unul pe rând, fără titlu. Ruta builderului:
    `GET /admin/emails/builder/produse` (căutarea, cele alese, alegerea automată de acum; a newsletterului și a magazinului).
  - **Subsolul automat** (`NewsletterService::withNewsletterFooter`, aceleași semne și același link de dezabonare semnat): denumirea
    firmei, sediul, nr. Reg. Com., CUI-ul, „Primești acest email pentru că adresa ta e abonată la newsletterul <magazin> (<site>).”,
    butonul „Dezabonează-mă” (obligatoriu, nu e un bloc, nu se poate scoate) și linkul „Politica de confidențialitate” doar spre o
    adresă https sau o pagină publicată a site-ului (`account_gdpr_url`). Datele firmei: Setări site → General → **Datele firmei**
    (aceleași chei ca operatorul acordurilor GDPR: `gdpr_operator_nume`, `gdpr_operator_sediu`, `gdpr_operator_regcom`,
    `gdpr_operator_cui`); fără denumire apare numele magazinului, un câmp gol lipsește. Cât lipsește ceva, builderul arată sub bară
    „Subsolul automat al newsletterului nu are încă: …” (cu linkul spre Datele firmei pentru administratorul general). Singura schimbare
    a emailurilor deja făcute e subsolul: în rest ies octet cu octet ca înainte (testul H1).
  - **Pozele**: „Trage poza aici” (panoul blocului Imagine, Logo, coperta video) și fereastra „Alege imagine” primesc o poză trasă din
    calculator, aleasă sau lipită (Ctrl+V, și pe blocul ales); o poză trasă pe pânză face un bloc Imagine (sau o pune în blocul de
    sub ea). Se încarcă în Galerie prin aceeași rută și aceeași verificare ca acolo (`POST /admin/gallery/bulk-upload` cu
    `raspuns=json`: doar JPG, PNG, WebP, GIF, cu jetonul `AdminCsrf`).
  - **Restul**: Anulează / Refă (butoane, Ctrl+Z / Ctrl+Y), Ctrl+S, salvarea automată a ciornei unui newsletter și a unui șablon
    de newsletter (la 4 s după ultima schimbare, aceeași rută cu `ajax=1`; emailurile comenzilor se salvează doar cu „Salvează”,
    fiindcă pleacă pe loc), starea salvării lângă butoane, tastatura (butoane adevărate cu nume, blocurile se aleg cu Tab și Enter,
    Alt+↑/↓ le mută, Esc iese din scris, tab-urile panoului cu săgețile). Blocurile noi (`logo`, `menu`, `products`, `coupon`) le
    normalizează și randează `NewsletterService` (un cod mai vechi le-ar face text). Șabloanele magazinului (`NewsletterSabloane`)
    încep cu blocul Logo, au blocul Produse („Aleg eu”, cu cele mai noi produse) și un Cod reducere, fără blocul de text de subsol
    (subsolul e automat); cum arată din 30 nov 2026, mai jos („Șabloanele refăcute”).
  - **Mișcarea pe pânză** (26 nov 2026): un bloc mutat (↑ ↓, Alt+↑/↓, tras cu ⠿) alunecă la locul nou și vecinii după el; un bloc
    nou (din paletă, cu clic sau tras, și într-o coloană; o poză trasă pe pânză) sau duplicat apare (se mărește puțin și se luminează
    scurt); unul șters se stinge și se strânge în locul lui vechi, cât ceilalți urcă. FLIP cu Web Animations, 220 ms, fără bibliotecă:
    pozițiile de dinainte, apoi datele și pânza noi pe loc, apoi fiecare bloc pornește din locul vechi; un bloc șters e o copie doar de
    desen (fără atribute, `inert`), scoasă la final. Blocurile, istoricul (Anulează / Refă nu se animă), salvarea și emailul nu se schimbă;
    cu „mișcare redusă” în sistem (`prefers-reduced-motion`) nu se mișcă nimic. Testul G20 face aceleași acțiuni cu și fără mișcare.
  - **„Alege un șablon”** (26 nov 2026, refăcut): o fereastră mare (sub 760 px tot ecranul), în doi pași. **Galeria**: fiecare
    șablon are o miniatură adevărată, emailul lui randat de server (`POST /admin/emails/builder/preview`, aceeași cale ca Desktop /
    Mobil), micșorat, într-un cadru izolat fără scripturi (`sandbox=""`, fără clicuri, scos din Tab), cerut doar când cardul ajunge
    pe ecran (câte trei cereri odată; răspunsul e ținut minte cât e deschisă pagina și folosit și la pasul 2); numele și o descriere
    scurtă; „Blank” are conturul unui email gol; grupurile Toate / Magazin / Blog (doar cu blogul pe site) / Simple și căutarea
    (fără diacritice). **Previzualizarea**: clic (sau Enter) pe un card arată șablonul mare, Desktop / Mobil la 680 / 375 px, ca
    previzualizarea builderului (cadru izolat nou
    la fiecare schimbare, cu înălțimea emailului; pe un ecran îngust pornește pe Mobil), cu „← Înapoi la șabloane” și „Folosește acest
    șablon”. Peste un email cu conținut (orice în afară de textul de exemplu al unui „Newsletter nou” neatins) întrebarea e în fereastră:
    „Șablonul înlocuiește conținutul de acum. Continui?” (Renunță / Da, înlocuiește). Alegerea intră în istoric: după ea, mesajul „Am
    pus șablonul …” are „Anulează”, iar Anulează / Ctrl+Z pune conținutul înapoi. Tastatura: un singur card în Tab, săgețile (și pe
    rânduri), Home / End, săgețile între grupuri, Tab ținut în fereastră, Esc închide (focusul revine unde era). Șabloanele și blocurile
    pe care le pun sunt aceleași (cele simple: `EB_STARTERI` din `builder-script.php`, verificat de testul G18; ale magazinului și
    ale blogului: `NewsletterSabloane`); `ebApplyStarter(cheie)` pune un șablon direct, fără fereastră și fără întrebare.
  - **Șabloanele refăcute și cele de blog** (30 nov 2026): aceleași chei și aceleași blocuri ale builderului, doar așezate altfel:
    logo-ul sus, o poză mare, eticheta mică deasupra titlului, titluri mari, butoane rotunjite, produsele pe carduri albe pe fundalul
    deschis al temei, citate, separatoare și un final cu „Cu drag, Echipa <magazin>”, rândul de contact (`contact_email`,
    `contact_phone`, altfel adresele `mailto:` / `tel:` din antetul, meniul sau subsolul site-ului; o adresă cu `'` sau `&` e
    lăsată deoparte, fiindcă blocul Text n-ar mai face din ea un link) și profilurile sociale ale
    site-ului (aceleași ca în JSON-LD, `JsonLd::profiluriSociale`; fără ele rândul lipsește, nu rămân linkuri goale). Magazinul
    (cu logo-ul și culorile din tema pachetului): Noutăți și produse (sub logo meniul cu cele 4 categorii cu cele mai multe produse
    vizibile, fără categoriile goale), Ofertă / reducere, Sfat / articol, Anunț scurt. **Blog** (doar
    cu pluginul Blog pe site, nu în emailurile comenzilor): „Articol nou pe blog” (coperta, titlul, rezumatul și butonul spre
    articol, apoi „Mai poți citi”: încă două articole alese la trimitere), „Articolele lunii” (ultimele 4 articole, ca listă cu poza
    în stânga, cu data) și „Articol recomandat + alte lecturi” (un articol mare, ales de om, apoi alte trei alese la trimitere); cu
    articole pe blog, cel mare pornește completat cu cel mai nou articol. Cele simple: Blank, Bun venit, Promoție, Newsletter și Simplu
    refăcute la fel; „Email comandă” a rămas cum era. Emailurile salvate nu se schimbă (testul H1): ce aduc șabloanele nou e doar
    în blocurile pe care le pun.
    **Pozele de exemplu**: unde omul pune poza lui, șabloanele pun un desen neutru, făcut aici (cer, dealuri, soare și semnul
    „poză”, fără fotografii, fără oameni, fără text, fără mărci; `public/assets/img/newsletter/exemplu-*.png`, PNG fiindcă Gmail nu
    arată SVG, câțiva KB; refăcute de `tools/dev/poze-exemplu-newsletter.cjs`; în cele simple și locul logo-ului e un astfel de
    desen, iar cele ale magazinului și ale blogului încep cu blocul Logo, deci cu logo-ul site-ului).
    Pe pânză o poză de exemplu are eticheta „Imagine de exemplu · înlocuiește-o”, panoul ei spune același lucru și are butonul
    **„Înlocuiește imaginea”** (fereastra „Alege imagine”: încărcare din calculator, Galerie sau adresă; se poate și trage o poză
    peste ea). Lista de verificare dinaintea trimiterii are avertismentul **„Ai lăsat imagini de exemplu”** (câte; nu oprește
    trimiterea). Una uitată pleacă așa cum e: un desen neutru, nu o poză stricată.
    **Blocul „Articole blog”** (`App\Support\ArticoleEmail`, tipul `articole`): ultimele 1–6 articole publicate, opțional dintr-o
    categorie (principală sau suplimentară), alese **la trimitere** (la fiecare lot, ca produsele „Automat”, dar doar dintre
    articolele publicate până la începutul trimiterii campaniei, `newsletter_campaigns.sent_at`: o campanie întinsă pe mai multe
    loturi sau zile — limita zilnică a SMTP-ului — trimite tuturor abonaților aceleași articole, iar „Vezi” din Emailuri trimise
    le arată pe acestea; un articol scos din publicare între timp iese totuși din bloc; automatizările aleg la fiecare email,
    dintre cele publicate până atunci; previzualizarea și
    pânza arată ce s-ar alege acum; pânza alege din cele mai noi 40 de articole și din cele mai noi 12 ale fiecărei categorii,
    primite cu pagina, fără o rută nouă); 1 pe rând
    (listă: poza în stânga, textul în dreapta) sau 2–3 pe rând (carduri; pe telefon unul sub altul și cât ecranul — regula `nl-art-col` din capul emailului, pusă doar în emailurile cu acest bloc —,
    tabel pentru Outlook); poza,
    data și rezumatul (`excerpt`, altfel începutul textului) se pot ascunde, textul linkului „Citește articolul →” se schimbă (gol =
    fără). Intră doar articolele publicate, cu data publicării trecută, neșterse și **fără cele doar pentru membri** (newsletterul îl
    primesc toți abonații) și fără articolele fără titlu; un articol spre care emailul are deja un link (`/blog/<slug>` relativ sau
    cu gazda site-ului, de exemplu cel recomandat deasupra; un link spre blogul altui site nu contează) nu se repetă. Rezumatul e text simplu, ca în
    listele blogului (`PlainText`: paragrafele despărțite de un spațiu, fără textul scripturilor și al stilurilor, entitățile decodate
    nu devin etichete); gol după etichete (`<p>&nbsp;</p>` din importuri), ia începutul textului; coperta `//…` primește `https:`, una relativă adresa site-ului. Fără articole, blocul nu apare; cu blogul oprit nu mai e în paletă și un bloc salvat nu desenează nimic (linkurile ar
    duce la 404).
    **Outlook** (cheia `outlook` a blocurilor Imagine și Buton, pusă de blocurile noi și de șabloane): poza primește și lățimea în
    pixeli (`width="…"`, din lățimea emailului sau a coloanei și din procentul ei; Outlook pe Windows ignoră lățimea din stil), iar
    butonul e desenat ca tabel cu `bgcolor` și `mso-padding-alt` (în Outlook butonul rămâne colorat, cu tot spațiul lui); emailul
    care are măcar un astfel de bloc e pus pentru Outlook într-un tabel de 680 px (comentarii condiționale `<!--[if mso]>`, pe care
    celelalte programe nu le văd), cu subsolul automat înăuntru. Un bloc fără cheie (orice email salvat înainte) iese octet cu octet ca înainte.
  Tabelele și coloanele noi:
  migrarea `newsletter/0040`. Statisticile unei campanii (20 nov 2026): „N comenzi” din cardul „Venituri atribuite” e o
  ancoră spre panoul „Comenzile atribuite”, exact comenzile numărate în card (aceeași condiție: `orders.nl_campaign_id`, fără
  cele anulate, rambursate, eșuate, returnate sau cu plata neconfirmată), cele mai noi întâi, câte 25 pe pagină (`com_page`):
  numărul (spre Admin → Comenzi căutată după el; una mutată în coș, spre coș), data și ora, clientul și adresa lui, totalul,
  starea și plata, cu etichetele listei comenzilor. Panoul și citirea lui sunt doar pentru cine vede Admin → Comenzi (rolul,
  pluginul magazin; un admin cu rolul emailuri vede doar numărul), iar fără comenzi atribuite pagina rămâne cum era.
  Testele: `tools/dev/test-newsletter.php`.
  **Limita zilnică a SMTP-ului** (30 nov 2026; mai sus, „Limita zilnică a SMTP-ului”): cu trimiterea prin SMTP, o campanie
  se oprește la 110 emailuri pe zi (împreună cu toate celelalte emailuri ale site-ului) și continuă a doua zi, rămânând „Se
  trimite”; în listă, „continuă mâine”; pasul „Trimite” arată în câte zile pleacă. În cron, automatizările trec înaintea
  campaniilor: campaniile primesc ce rămâne din bugetul rulării și din locurile zilei. Blocul „Articole blog” rămâne același
  în toate zilele trimiterii (articolele publicate până la începutul ei).
  **Etichetele abonaților și refuzul urmăririi** (26 nov 2026, migrarea `newsletter/0082`, `App\Support\NewsletterEtichete`):
  `newsletter_etichete` (numele, unic) și `newsletter_abonati_etichete` (ce etichete are fiecare abonat, de când); le pun și le
  scot pașii automatizărilor, iar o etichetă nouă pe un abonat cheamă punctul `newsletter.eticheta_adaugata` („Primește o
  etichetă”). `newsletter_subscribers.fara_urmarire` = 1: abonatul a refuzat urmărirea (emailurile automatizărilor pleacă fără
  pixel și fără linkuri rescrise). Deocamdată fără ecran în Liste abonați: le folosesc doar automatizările (mai jos); campaniile nu
  se schimbă. Confirmarea dublei abonări cheamă `newsletter.abonare_confirmata` (fără agățări, nimic), cu rândul abonatului
  de chiar dinaintea clicului (starea, data unei confirmări mai vechi, dacă adresa era pe lista „nu trimite”), citit înainte ca
  confirmarea să le schimbe (2 dec 2026; le folosește „Doar adresele abonate prima dată” a automatizărilor).
- **Pe un site mutat de pe MailPoet** (`wp-compat.json` → `mailpoet`; [MAGAZIN-WC.md](MAGAZIN-WC.md), pista E;
  specificația din dosarul mutării, `mailpoet.md`). Pe orice alt site nu se schimbă nimic din ce se vede: stările noi nu există,
  rândurile vechi ale listelor au implicit `subscribed`, bugetul lipsește (nicio limită), setarea ștergerii neconfirmaților lipsește
  (30 de zile, ca înainte), punctul `abonare.confirmata` n-are legături, lista internă „Toți abonații” rămâne ca înainte. Ce se schimbă
  acolo fără să se vadă: fiecare confirmare și fiecare reactivare din admin scrie și `last_subscribed_at`; proba ritmului trimiterilor
  (`RitmTrimitere`, fără rândul lui: nicio limită) adaugă 3 instrucțiuni SQL la fiecare rulare a cronului campaniilor (6765 → 6768 în
  diferențialul pe fiecare pachet) și una pe proces la emailurile de confirmare și ale linkului de dezabonare; curățarea neconfirmaților citește și setarea
  `newsletter_sterge_neconfirmati_zile`; pagina statisticilor din admin diferă doar prin spațiile din HTML.
  - **Importul** (`ImportWordPress\MailPoet`: `SursaMailPoet` citește baza WordPress doar pentru citire, `PlanMailPoet` planifică cu
    NU-urile lui, `ScriereMailPoet` scrie în tranzacția importului, înaintea documentelor capturate; doar numere în ieșire): abonații
    cu `mailpoet_id` (subscribed → `active`, unconfirmed → `pending`, `unsubscribed`, `inactive`, `bounced`), dovada
    consimțământului (`subscribed_ip`, `confirmed_ip`, `confirmed_at`, `last_subscribed_at`, `source`), amprenta jetonului MailPoet
    (`mailpoet_token_hash` = sha256, `mailpoet_token_len`, `mailpoet_token6_hash` al primelor 6 caractere ale unui jeton actualizat;
    jetonul nu se scrie nicăieri), cei din coș pe lista „nu trimite” (`mailpoet_cos`); listele (`tip`: `static`, `wp_users`,
    `woocommerce_users`; `afisare_gestionare`), apartenența cu starea pe listă (`newsletter_list_subscribers.status`); arhiva
    campaniilor trimise (`sursa` = `mailpoet`, doar citire: nicio modificare, niciun test, nicio trimitere, nicio duplicare), cu
    HTML-ul păstrat (codurile MailPoet pe loc), trimiterile procesate, deschiderile (MailPoet ține doar prima: „deschideri unice”),
    clicurile, cozile (`newsletter_mailpoet_cozi`, și ale emailurilor automatizărilor) și linkurile lor (`newsletter_mailpoet_linkuri`);
    automatizările MailPoet, cu emailurile, rulările și istoricul lor, în pluginul `automatizari` (pista J, mai jos, „Automatizări
    newsletter” → „Pe un site mutat de pe MailPoet”; afară de `--fara-automatizari`); emailurile de tipuri vechi (welcome, automatic,
    notification, re_engagement) sunt NU, numite: importul nu le aduce, deci linkurile lor n-ar mai merge;
    dezabonările (`newsletter_dezabonari`, un rând pe rândul MailPoet, după `mailpoet_id`); setările `mailpoet_*` (și nivelul urmăririi,
    `tracking.level` → `mailpoet_nivel_urmarire`: full, partial sau basic; altă valoare e NU) și bugetul.
    Randările emailurilor fără corp păstrat și emailul de confirmare din editor vin din exportul MailPoet (`--export-mailpoet=`,
    formatul `andaxi-mailpoet-export/1`, cu identificatorii de partajare ai campaniilor; [DEPLOY.md](DEPLOY.md)). Datele MailPoet
    (UTC): în coloanele `DATETIME` ora Bucureștiului, cu regula orei de vară pentru fiecare valoare; în cele `TIMESTAMP` același
    moment (`FROM_UNIXTIME`). Un nume (prenume și nume) peste 190 de caractere se taie în `name` și se numără; prenumele și numele
    rămân întregi. NU și pentru: o etichetă a editorului nou (`[mailpoet/…]`, `[woocommerce/…]`, și ca `<!--[…]-->`, `%5B…%5D`,
    `&#91;…&#93;`) în corpul, textul sau subiectul unei campanii, în emailul de confirmare ori în adresa unui link urmărit (codul comun
    nu le rezolvă încă); o adresă de link mai lungă de 2048 de caractere (cât păstrează statisticile clicurilor); autorul paginilor
    MailPoet capturate într-o formă necunoscută (mai jos). MailPoet instalat, dar fără niciun abonat, nu e NU: nimic de importat (o
    informație). Avertismente, doar cu numere: valorile din dovada acordului care nu sunt adrese IP (o listă de proxy-uri, un port; nu
    se importă, câmpul rămâne gol), jetoanele MailPoet mai scurte de 32 de caractere (le apără numărul de nepotriviri, mai jos). Cu
    baza site-ului (`PlanMailPoet::verificaSite`, după plan, doar citire): expeditorul MailPoet (numele, adresa, Reply-To) față de
    Admin → Emailuri — ce diferă e un avertisment cu numele câmpului, fără nicio adresă, iar doar fără nicio diferență rămâne
    amintirea expeditorului; o adresă din MailPoet care e deja a altui abonat al site-ului e NU, doar cu id-urile (și scrierea, dacă
    ajunge acolo, se oprește cu o eroare cu id-urile); abonații păstrați la o nouă aplicare (mai jos), un avertisment cu perechile de
    id-uri. Rândul NU al unei erori neașteptate a scriptului are doar clasa, codul SQLSTATE și locul ei, niciodată mesajul bazei (care
    citează valoarea unei chei unice, adică o adresă).
  - **Autorul paginilor MailPoet** (`ImportWordPress\MailPoet\CadreMailPoet`, VC-MP-25): în cadrele P și R (documentele capturate cu
    adresa `/?mailpoet_page=…`), linia `p.post-meta` a temei pierde cuvântul dinaintea autorului, spanul `author vcard` cu legătura
    spre `/author/…` și separatorul ` | ` de după el; rămâne data (fără nimic după autor, dispare tot paragraful). Paragraful trebuie
    să stea o singură dată, cu aceiași octeți, în document și în bucățile lui, în afara regiunilor; dovada: bucățile tăierii noi refac
    exact documentul nou și în el nu mai rămâne niciun `/author/` și niciun `class="author vcard"`. Orice altă formă e NU, cu adresa
    documentului: importul nu scrie o pagină care ar arăta numele (adesea adresa de email) contului care a instalat pluginul.
  - **O nouă aplicare** (a doua adoptare, revenirea; `ScriereMailPoet::pastrati`): fiecare rând se scrie din nou după cheia lui
    MailPoet, afară de deciziile luate pe site-ul nou. Un abonat „păstrat” primește din MailPoet doar legătura cu adresele vechi
    (`mailpoet_id`, amprentele jetonului, contul WordPress), nu și starea, dovada acordului, numele sau listele; e păstrat dacă:
    s-a abonat direct pe site-ul nou cu aceeași adresă (un rând fără `mailpoet_id`); s-a dezabonat pe site-ul nou (un rând în
    `newsletter_dezabonari` fără `mailpoet_id`); starea lui e o retragere (dezabonat, sărit), cea din MailPoet nu, iar acordul din
    MailPoet nu e mai nou decât ultima schimbare a rândului de pe site; și-a dat acordul pe site-ul nou (ultimul `confirmed_at` /
    `last_subscribed_at` după cel din MailPoet); rândul lui s-a schimbat pe site-ul nou după ultima lui schimbare din MailPoet
    (`updated_at`: aplicarea scrie exact momentul MailPoet, orice schimbare de pe site îl mută înainte); un rând al listelor lui
    importate are altă stare decât rândul MailPoet (sau lipsește din MailPoet) și e scris după el. Regulile compară rândul site-ului cu
    datele lui de acum din MailPoet, fără un moment al ultimului import, deci țin la oricâte aplicări. O retragere din MailPoet mai nouă
    decât acordul de pe site se aplică și unui abonat păstrat (dezabonat sau sărit, cu `updated_at`-ul MailPoet după ultimul acord al
    site-ului; la o listă, rândul MailPoet dezabonat mai nou decât rândul site-ului): o retragere nu se pierde niciodată. Protecția
    greșește doar spre retragere și păstrare: o schimbare oarecare a rândului pe site (o deschidere sau un clic urmărit, legarea de un
    cont de client) păstrează și ea abonatul, care din MailPoet mai primește atunci doar retragerile; un rând MailPoet al unui abonat
    retras acolo, schimbat după acordul dat pe site-ul nou, aduce retragerea din nou (nu se știe dacă e mai veche). Fără nicio schimbare
    pe site-ul nou, a doua aplicare dă aceleași rânduri și aceleași numere.
  - **Lista internă „Toți abonații”** (`newsletter_lists.is_default`): pe un site mutat de pe MailPoet nu primește pe nimeni — nici la
    import (rândurile ei de la un import mai vechi, ale abonaților importați, se scot), nici la abonare (formularele Divi, administrarea,
    un cont nou, checkout-ul) — și nu e o țintă: lipsește din listele formularelor de campanie din admin (deci nu e aleasă dinainte),
    iar o campanie care o are printre liste nu trimite prin ea. Fiecare abonare e pe lista ei, cu acordul ei, ca la MailPoet.
  - **Adresele vechi** (cheile `/?mailpoet_router…` și `/?mailpoet_page=…`, mereu deschise; `MailPoetCompat\Router`): capetele
    `subscription` (confirmarea, administrarea cu formularul MailPoet, dezabonarea cu pagina de confirmare și „cu un clic” RFC 8058,
    sondajul de după dezabonare, oprirea urmăririi, reangajarea), `track` (clicul doar spre adresa importată, deschiderea: mereu
    GIF-ul de 43 de octeți; un abonat inactiv care deschide sau dă clic redevine abonat pe loc, afară de un clic pe un link al
    abonamentului: dezabonarea, administrarea, oprirea urmăririi) și `view_in_browser` (arhiva, cu un CSP propriu fără scripturi; un
    hash de link necunoscut duce la prima pagină; adresele linkurilor păstrate intră cum sunt, o entitate HTML din ele nu se codează a
    doua oară; fără fonturile Google ale emailului: legătura lor se scoate, iar CSP-ul nu le permite, deci nicio cerere la Google, cu
    fonturile de rezervă ale emailului); antetele lui MailPoet (`no-store`; `noindex` și `no-referrer` pe paginile abonamentului, pe
    200-ul gol al dezabonării „cu un clic” și pe 403-ul unui formular). Bugetul: 60 de cereri pe minut de pe aceeași rețea pentru tot
    routerul (`BugetRouter`: un rând în `register_submit_logs`, starea `l:mailpoet`, cu o amprentă HMAC a rețelei în locul adresei, fără
    user agent; rândurile mai vechi de o oră se șterg la fiecare cerere); peste el, un GET primește răspunsul unui jeton greșit, iar orice
    alt POST pe `track/click` același 200 gol, fără ca jetonul să fie cântărit. Un POST pe linkul de dezabonare al cozii (antetul
    `List-Unsubscribe` urmărit) e dezabonarea „cu un clic”: răspunde mereu același 200 gol, oricare ar fi jetonul, sub și peste buget, și
    dezabonează cu jetonul bun. Retragerile nu țin seama de buget: dezabonarea „cu un clic”, paginile dezabonării și butonul lor, oprirea
    urmăririi.
    Jetoanele: prefixul jetonului MailPoet (regula 5.45), cele 6 caractere vechi cât ține perioada de grație
    (`mailpoet_jetoane_vechi_pana_la`, cel mult 10 încercări greșite în 24 de ore), un jeton păstrat mai scurt de 32 de caractere doar
    cât abonatul are sub 10 nepotriviri în 24 de ore (apoi, 24 de ore, nici cel bun: paginile, clicurile și „vezi în browser” arată dacă
    jetonul e bun), jetonul CMS `ax1.` (HMAC, fără să expire) în linkurile noi. Dezabonarea „cu un clic” (un-clicul neurmărit și POST-ul pe
    linkul urmărit de dezabonare, al căror 200 gol nu spune nimic) primește jetonul întreg și peste limită, ca MailPoet: oricine poate
    număra nepotriviri pentru un abonat, nimeni nu-l poate opri să se dezaboneze; o nepotrivire a ei se numără ca oricare alta. Paginile sunt regiunea `mailpoet:pagina` a cadrului capturat R (`RandarePagina`), cu textele pachetului ro_RO, fără
    trackerele site-ului (adresa lor poartă adresa de email și jetonul abonatului; VC-MP-23). POST-urile routerului nu pornesc sesiunea
    (`SesiuneLaNevoie`: niciun cookie de la un clic dintr-un email). Formularele paginilor (sondajul, oprirea urmăririi, administrarea)
    cer originea site-ului (`Sec-Fetch-Site`, altfel `Origin`), cu o excepție: `Origin: null` fără `Sec-Fetch-Site` (browserele mai vechi,
    după `Referrer-Policy: no-referrer`) trece mai departe la nonce-ul formularului, care rămâne obligatoriu. Previzualizarea urmează
    regula lui MailPoet, doar pe `data`: `preview` adevărat și niciun `token` → pagina dezabonării (un `preview` în adresă nu contează);
    butonul paginii de confirmare a dezabonării, în previzualizare → pagina dezabonării, 200, fără să caute pe cineva. Confirmarea:
    un HEAD nu confirmă nimic (VC-MP-24), iar o confirmare scoate adresa de pe lista „nu trimite”, ca linkul de confirmare al CMS-ului.
    Oprirea urmăririi (`fara_urmarire`): campaniile site-ului pleacă spre acel abonat fără pixel și fără linkuri urmărite, iar
    deschiderile și clicurile lui nu se notează; un clic al lui pe un link urmărit al site-ului (dintr-o campanie trimisă înainte să
    refuze) duce la adresă fără cookie-ul atribuirii comenzilor `nl_cid` (`NewsletterService::clicUrmarit`, ca MailPoet, care nu pune
    niciun cookie fără acordul urmăririi); cu nivelul MailPoet „basic”, pentru toți. `[site:title]` intră scăpat în HTML.
  - **Sondajul de după dezabonare** (`Abonati::textSimplu`): textul liber (cu „Altele”, dacă setarea îl permite) devine text simplu
    după regula lui MailPoet pentru acest câmp, scrisă aici în cuvinte: întâi dispare fiecare bloc `<script…>…</script>` și
    `<style…>…</style>` cu tot conținutul lui (numele etichetei fără deosebire între litere mari și mici, oricare atribute, până la
    prima etichetă de închidere scrisă exact `</script>` sau `</style>`; un bloc neînchis rămâne, iar eticheta lui pleacă la pasul
    următor), apoi restul etichetelor, apoi fiecare șir de spații, tab-uri și rânduri noi devine un singur spațiu, iar spațiile de la
    capete pleacă; în baza site-ului ajung cel mult 500 de caractere, fără caracterele de control. Un al doilea răspuns îl înlocuiește
    pe primul.
  - **Codurile scurte** (`Shortcoduri`, în emailurile importate: arhiva, emailul de confirmare, linkurile cozilor): un cod e `[`,
    categoria (un cuvânt: litere ASCII, cifre, `_`), `:`, apoi orice până la primul `]` de pe același rând; `[cuvânt://` nu e un cod (o
    adresă între paranteze drepte). Codurile nu se suprapun: după un cod, căutarea continuă după `]`-ul lui. În cod, acțiunea e cuvântul
    de imediat după `:`; urmează fie `]`, fie, după primul `|`, argumentul (primul cuvânt urmat direct de `:`) și valoarea lui (restul,
    până la `]`). Un cod cu un `[` în el se citește de la primul `[` de la care are această formă. Altă formă: un cod fără categorie și
    acțiune, care rămâne cum e.
  - **Clicurile din emailurile vechi** (`Urmarire`): un clic duce doar la adresa importată a linkului, după înlocuirea codurilor
    abonatului, și doar dacă rezultatul începe cu partea fixă a adresei importate (citită din adresa așa cum e păstrată sau din forma
    ei decodată: procentele, apoi entitățile HTML); altfel, la prima pagină. Partea fixă: la o adresă cu gazdă (`schemă://gazdă…` sau
    `//gazdă…`), totul până la primul `/`, `?` sau `#` de după gazdă, inclusiv (dacă după gazdă vine altceva, un cod de exemplu, gazda
    nu e fixă și contează doar regulile următoare); la `mailto:`, `tel:`, `sms:`, schema; la altă schemă fără gazdă (nu http sau https),
    schema și primul caracter de după ea, dacă nu e `/`, `\` sau un spațiu. Schema e o literă urmată de litere, cifre, `+`, `.` sau `-`,
    apoi `:`. O adresă fără parte fixă nu se poate schimba deloc. Acțiunea unui link de abonament e textul dintre `[link:` și primul `]`
    de după el, fără spațiile de la capete.
  - **Formularul de administrare**: numele și starea; abonat → dezabonat schimbă doar starea globală (cu dezabonarea sursei
    `manage`, listele rămân); orice altă stare → abonat, fără dubla confirmare (ca MailPoet). Cu starea finală abonat, listele
    vizibile bifate devin `subscribed`, cele nebifate `unsubscribed`, cele ascunse nu se ating. Evenimentul `abonare.confirmata`:
    doar pentru listele vizibile bifate al căror rând nu era `subscribed` (și la o reabonare globală). Emailul „Abonat nou la …”
    către administrator: la o reabonare globală cu toate listele abonate acum (și cele ascunse), altfel cu listele vizibile nou
    bifate; listele în ordinea id-urilor lor MailPoet; cu limitele lui (mai jos).
  - **Abonarea din formularele Divi** (`et_pb_signup`, furnizorul MailPoet): clientul `divi4/v1/abonare.js` (setul `comportament`),
    serverul `AbonareCapturata` (`POST /_andaxi/abonare/{n}`, fără sesiune; [DEPLOY.md](DEPLOY.md), „Formularele de abonare”): lista
    din documentul capturat, dubla confirmare cu emailul MailPoet (`mailpoet_email_confirmare`). Emailul de confirmare: cel din editor
    (randat de exportator), cu `[activation_link]` → adresa de confirmare și `[lists_to_confirm]` → numele fiecărei liste pe care
    abonatul are un rând, oricare ar fi starea lui; în modul simplu (fără cheia `use_mailpoet_editor`, ca MailPoet) subiectul și corpul
    din setări, ca ConfirmationEmailMailer: `nl2br`, numele listelor în `<strong>`, legătura de confirmare cu `target="_blank"`,
    spațiile strânse. Partea text a emailului o face trimiterea din HTML. O adresă deja abonată care se abonează din nou primește
    doar listele cerute (evenimentul pentru cele noi), iar administratorul emailul „Abonat nou la <listele cerute>”, ca
    API::subscribeToLists al lui MailPoet (și când era deja abonată la ele), cu limitele lui (mai jos).
  - **Listele automate și bifa din checkout** (`MailPoetCompat\Sincronizare`, un singur serviciu pentru pistele D, I, L):
    `contCreat()` (lista utilizatorilor WordPress), `comanda()` (lista clienților, ca MailPoet; prenumele și numele din facturare la
    fiecare comandă, peste cele de dinainte, fiecare doar nevid și fără `<` sau `>`), `optinCheckout()` (câmpul
    `mailpoet_woocommerce_checkout_optin`, sursa `woocommerce_checkout`, listele din `mailpoet_optin_checkout`, doar cu bifa pornită
    acolo, `activ`: altfel nicio abonare și niciun email, oricare ar fi câmpul trimis): un abonat activ primește listele pe loc (și,
    dacă n-avea nicio dovadă a confirmării, IP-ul și momentul de acum), oricare altă stare dubla confirmare, cu limitele formularelor
    publice.
  - **Ritmul trimiterilor** (`App\Support\RitmTrimitere`, tabelul `buget_trimitere`; peste bugetul fiecărei treceri a cronului,
    `BugetTrimitere`, și limita zilnică a SMTP-ului, `LimitaSmtp`; la campanii, locul din limita zilnică se ia întâi și se dă înapoi
    fără jeton): campaniile, automatizările (pista J: înaintea fiecărui email, și al celor de serviciu) și emailul „Abonat nou” iau un jeton (`ia()`; fără jeton, lotul se oprește și se reia la cronul următor, iar emailul „Abonat nou” nu
    pleacă), confirmările și linkul de dezabonare cerut din pagină se numără (`consuma()`). Importul îl pune din limita de trimitere a
    MailPoet (câte emailuri în câte minute).
  - **Momentul „abonare confirmată”**: `NewsletterService::abonareConfirmata()` cheamă punctul `abonare.confirmata`
    (`Hooks::PUNCTE`; argumentele: baza, abonatul, lista, sursa), pentru fiecare listă nouă a unui abonat activ (confirmare,
    administrare, cont, checkout); pista J se leagă acolo din `config/hooks.php`, fără să schimbe codul. Emailul „Abonat nou la …”
    (setarea `mailpoet_notificare_abonat_nou`, adresa `mailpoet_notificare_adresa` din MailPoet; fără adresă, niciunul): la
    confirmare cu fiecare listă pe care abonatul are un rând. Limitele lui (oricine poate retrimite un formular de abonare cu adresa
    unui abonat activ; VC-MP-26): o listă anunțată pentru un abonat nu se mai anunță 24 de ore; după 60 de perechi (abonat, listă)
    anunțate în ultima oră pe tot site-ul nu mai pleacă niciunul; fiecare ia un jeton din ritmul trimiterilor (ritmul nu coboară sub zero).
    Evidența: `newsletter_cereri_confirmare`, felul `notificare`, un rând pe pereche, cu amprenta perechii (nicio adresă).
  - **Stările** `inactive` („inactiv”) și `bounced` („sărit”) nu primesc niciodată campanii; un abonat sărit nu se reactivează din
    admin. Curățarea neconfirmaților urmează `newsletter_sterge_neconfirmati_zile` (0 = niciodată, ca MailPoet fără setarea lui) și
    nu șterge niciodată un neconfirmat cu cont (`wp_user_id`) sau client al magazinului (`is_woocommerce_user`), ca MailPoet.
    Regula inactivității a MailPoet (un abonat fără nicio deschidere în `mailpoet_zile_inactiv` zile devine inactiv) nu rulează
    încă pe site-ul mutat: abonații vin cu starea lor din MailPoet, iar setarea se păstrează pentru ea.
  Regulile scrise mai sus în cuvinte (codurile scurte, partea fixă a unei adrese, textul sondajului) sunt descrierea după care e scris
  codul, fără cod MailPoet sau WordPress copiat. Tabelele și coloanele: migrarea `newsletter/0077` ([MIGRARI.md](MIGRARI.md)). Testele:
  `tools/dev/test-import-mailpoet.php` (G-mp-import), `tools/dev/test-mailpoet-compat.php` (G-mailpoet-compat), cazul `abonare` din
  G-compat.
- **Are nevoie de**: nimic.
- **Se oprește**: campaniile pornite se termină (cronul le duce la capăt); „Trimite
  acum” și „Programează” sunt refuzate, iar cronul nu mai pornește campaniile
  programate (rămân programate). Linkurile din newsletterele trimise merg.
- **Oprit**: nimic din newsletter în admin sau pe site; cronul iese cu o linie;
  dezabonarea (GET-ul paginii și POST-ul butonului sau „cu un clic”) și linkurile din newsletterele trimise merg în continuare
  (cu semnătura lor); un link de dezabonare sau de urmărire nevalid dă 404, la fel confirmarea abonării și lista de verificare
  din admin (garda). Pagina
  Email-uri (emailurile magazinului, formularele de contact, istoricul) își
  schimbă descrierea.
- **Oricând**: linkul de urmărire a clickurilor duce în afară doar dacă adresa e
  semnată de noi (era o trambulină spre orice site); altfel, la prima pagină a
  site-ului (adresa din `APP_URL`, nu bioscem.ro). Un link relativ din newsletter
  duce în site.

### Automatizări newsletter (`automatizari`)

Cerut de proprietar pe 26 noiembrie 2026, generic (orice site cu newsletter: Biovitality, Bioscem, alții): fluxuri de emailuri
care pleacă singure, într-un editor vizual în stilul editorului de automatizări din MailPoet, mai simplu (macheta aprobată
„Automatizări – editorul de flux”). Oprit pe orice site până îl pune CRM-ul în licență; nu e în niciun pachet și în nicio
licență de dezvoltare, în afara licenței `ateliere` a site-ului WooCommerce mutat ([MAGAZIN-WC.md](MAGAZIN-WC.md): pista A
îl rezervase, cu migrarea 0078; pista J îi adaugă declanșatorii WooCommerce). Codul: `App\Support\Automatizari\*` (`Catalog`, `Flux`, `Rulari`, `Declansatoare`, `Motor`, `Conditii`,
`CoduriReducere`, `Trimitere`, `Sabloane`, `Ceas`, `Servicii`, `DeclansatoareServicii`), `App\Http\Controllers\AutomatizariController`, `views/admin/automatizari/`,
`public/assets/js/admin/automatizari-editor.js`; migrările `automatizari/0078_automatizari`, `newsletter/0082_etichete_abonati` și
`automatizari/0085_automatizari_servicii` și `automatizari/0091_automatizari_mailpoet` (pista J, importul MailPoet);
poarta `tools/dev/test-automatizari.php` (G-automatizari, și în testul de fum; partea W, a site-ului mutat de pe WooCommerce și MailPoet,
în `tools/dev/lib/test-automatizari-wc.php`).

- **Conține**: Marketing → **Automatizări newsletter** (`/admin/automatizari`): lista fluxurilor cu comutatorul pornit / oprit,
  numărătorile (**Intrate** = câți au intrat, **În procesare** = câți sunt acum pe drum, de exemplu într-o așteptare, **Ieșite**
  = câți au terminat sau au ieșit) și emailurile lor (trimise, deschise, clicuri), Editează / Statistici / Duplică / Șterge, și „Automatizare
  nouă” cu șabloanele: **Flux gol**, **Bun venit** (abonat confirmat → email → 3 zile → al doilea email), **Coș abandonat**
  (o oră → amintirea coșului → o zi → dacă n-a cumpărat, cod unic de reducere și al doilea email), **Mulțumire după prima comandă**
  (prima comandă finalizată → 3 zile → cod unic de reducere și mulțumire), **Recâștigă clienții inactivi** (90 de zile fără comandă →
  cod → email → 7 zile → dacă a apăsat un link, eticheta „Reactivat”, altfel o ultimă amintire), cu pluginul `cupoane`
  **Cod de bun venit cu amintire** (din 3 dec 2026: abonat nou, doar adresele abonate prima dată → cod unic de 10%, valabil 14 zile
  → emailul cu codul → 13 zile → „A folosit codul de reducere”? Nu: amintirea „Codul tău expiră mâine”, cu un „Countdown” până
  expiră codul), iar cu pluginul `membri` și
**Bun venit membru** (prima cotizație plătită → o zi → bun venit cu codul de membru) și **Reamintire cotizație** (cu 14 zile
înainte de expirare → amintire → 7 zile → încă una; iese dacă plătește), iar cu pluginul `donatii` **Mulțumire donație** (prima
donație → 2 zile → un mulțumesc, pe lângă chitanță) și **Plata donației a eșuat** (o lună neîncasată → o zi → linkul de plată cu
alt card; iese dacă plata trece), iar cu conturile de clienți **Confirmă adresa** (contul neconfirmat de 2 zile → linkul spre pagina
de intrare, de unde se cere un link nou → 5 zile → „Ultima amintire”; iese la confirmare). Un șablon e o ciornă: se citește,
  se schimbă, apoi se pornește. Administratorul general și „Administrator email-uri” (ca la newslettere); ceilalți nu. Pasul
  „Cod unic de reducere” face cupoane adevărate, deci îl adaugă sau îi schimbă setările doar cine are acces la Cupoane (administratorul
  general): „Administrator email-uri” îl vede, îl poate muta sau șterge, dar o salvare cu un cod nou sau schimbat e refuzată (403).
- **Statistici** (`GET /admin/automatizari/{id}/statistici`, `AutomatizariController::statistici`, `App\Support\Automatizari\Statistici`,
  `views/admin/automatizari/statistici.php`; cerută de proprietar pe 3 dec 2026: „cine a deschis și alte chestii”): butonul
  „Statistici” de pe fiecare rând al listei și din bara de sus a editorului. Pagina, doar citire, pentru o singură automatizare:
  antetul (numele, starea, declanșatorul cu setările lui, ← Automatizări, Editează); cardurile **Intrate**, **În procesare**,
  **Ieșite** (aceleași definiții ca lista: în procesare = rulările `activa` / `in_lucru`), **Emailuri trimise** (trimiterile `sent`
  ale pașilor „Trimite email”; anunțurile către administrator nu; sub cifră, eșuatele = `failed`), **Deschise** și **Clicuri**
  (unice: o dată pe email trimis, cu procentul din trimise) și, dacă fluxul are (sau a avut) un pas „Cod unic de reducere”,
  **Coduri generate** (cupoanele lotului `automatizare-<id>`) și **Coduri folosite** (cele cu `coupons.used_at`, pus în tranzacția
  comenzii care a folosit codul; Cupoane → Coduri unice, „Folosite”); tabelul **Emailurile fluxului** (fiecare pas „Trimite email”,
  în ordinea fluxului, plus pașii șterși care au trimis ceva: numele, subiectul, trimise, eșuate, deschise și clicuri cu procentul);
  tabelul **Oamenii din flux**, câte un rând pe rulare, cei mai noi primii, 50 pe pagină: adresa, „Intrat la”, starea (**În procesare**
  cu pasul de acum în cuvintele editorului, de exemplu „Așteaptă 2 zile”; **Terminat** cu data; **Ieșit** cu motivul pe românește și
  data), câte emailuri a primit, **Deschis** și **Clic** (da cu prima oră, nu, „—” fără niciun email, „nu se știe” la cine a refuzat
  urmărirea sau a primit un email de serviciu fără să fie abonat) și codul de reducere din rulare (folosit cu data / nefolosit /
  expirat / șters din Cupoane). Tab-urile cu numere (`?filtru=` toti, deschis, nedeschis, clic, in_procesare, iesiti) și căutarea
  după adresă (`?q=`, „%” și „_” ca litere) stau în adresă; sub tabel, nota că „deschis” nu se poate ști pentru toată lumea (refuzul
  urmăririi, Apple Mail), deci cifrele sunt un minim. Aceeași gardă și aceleași roluri ca lista (administratorul general și
  „Administrator email-uri”); o automatizare necunoscută dă 404. Citirile: rulările paginii după `automatizare_id` (cu
  `EXISTS` pe trimiterile rulării, prin cheia unică rulare + pas, pentru deschis / clic), apoi trimiterile, abonații fără urmărire și
  cupoanele doar pentru cele 50 de rulări ale paginii; fără tabele noi.
- **Editorul** (`/admin/automatizari/{id}`): bara de sus (← Automatizări, numele, starea Activă / Oprită / Ciornă, „au intrat / în
  curs / au terminat”, Statistici, Oprește / Pornește, Salvează și Ctrl+S); pânza cu puncte: cardul „Pornește când”, apoi pașii unul sub
  altul, cu „+” între ei (fereastra pașilor pe grupuri — Timp și condiții, Mesaje, Abonat — cu căutare fără diacritice, Esc
  închide); „Dacă / altfel” are ramurile **Da** și **Nu** alături (o ramură goală = „Gata, iese din automatizare”; fluxul continuă
  doar pe ramuri, nu se mai unesc); panoul din dreapta are setările pasului ales, numărătorile lui și ↑ Mută sus / ↓ Mută jos /
  Șterge pasul. Un pas adăugat apare, unul mutat alunecă, unul șters se stinge (FLIP cu Web Animations, 220 ms, ca builderul);
  cu „mișcare redusă” în sistem nu se mișcă nimic. Sub 1600 px meniul adminului se strânge singur (ca la builder). La salvare
  serverul verifică din nou arborele (tipuri, chei, „Dacă” doar la capăt, cel mult 100 de pași și 12 ramuri una în alta, emailurile
  doar ale acestei automatizări); o automatizare activă salvată cu un flux incomplet (de exemplu un email nefăcut) se oprește
  singură, cu motivul pe pânză.
- **Declanșatorii** (fiecare doar cu pluginul lui pe site; în editor pe grupuri: Newsletter, Magazin, Conturi clienți, Membri,
  Donații):
  - **Abonat nou (confirmat)** — după dubla confirmare (`NewsletterService::confirmaAbonare`), opțional doar pentru anumite liste
    (setarea `liste`, oricare dintre ele; vechea setare `lista_id` se citește ca o listă) și
    **„Doar adresele abonate prima dată (n-au mai fost niciodată abonate)”** (mai jos);
  - **Comandă plasată** — după tranzacția comenzii din checkout, opțional doar cu anumite produse sau categorii (principală sau
    suplimentară); o comandă plătită cu cardul sau prin OP așteaptă confirmarea plății (cel mult 3 zile, apoi iese:
    `plata_neconfirmata`), una anulată iese (`comanda_anulata`), oricând, înaintea pasului următor (și după o așteptare);
  - **Comanda e livrată / finalizată** — statusul trece în „Finalizată” (`completed`: din Comenzi, la generarea AWB-ului, din
    ERP, și finalizarea pe loc a unei comenzi doar cu produse virtuale și descărcabile, `DupaPlata`), cu produse / categorii și
    „Doar la prima comandă a clientului” (nicio comandă neanulată mai veche pe aceeași adresă);
  - **Coș abandonat** — coșul (`cart_abandonments`) unui abonat activ, nevăzut de N minute / ore (cel mult 168), dar trecut de ele de cel mult 3 zile, fără o
    comandă a aceleiași adrese de la începutul coșului (sau din ultimele 7 zile, plasa emailului clasic); dacă omul cumpără între
    timp, fluxul se oprește înaintea următorului email (`a_cumparat`);
  - **Client inactiv de X zile** — abonații a căror ultimă comandă neanulată a trecut de X zile, doar cei care au trecut pragul în
    ultimele 30 de zile (nu toți clienții vechi deodată, la pornire); se verifică cel mult o dată pe oră (setarea
    `automatizari_scanare_inactivi`);
  - **Cont nou creat** — înregistrarea din cont și prima intrare cu Google (adresele interne `@local.invalid` nu); pe un site mutat
    de pe WooCommerce, contul nou din finalizarea comenzii și din `/my-account/?inregistrare` (punctul `cont.creat`);
  - **Primește o etichetă** — eticheta pusă de pasul „Adaugă etichetă” al altei automatizări;
  - **Cerere de membru aprobată** (`membri`, emailuri de serviciu, mai jos) — adminul aprobă cererea în Clienți → Cereri conturi
    (o singură dată pe cerere), opțional doar pentru anumite categorii (ale cererii);
  - **Cotizația expiră curând** — membrii aprobați a căror cotizație expiră în cel mult X zile (1–90, implicit 14); iese dacă
    între timp contul e prelungit (plată sau luni acordate: `a_platit`). Cât membrii pot plăti abia după expirare (setarea „Plata
    cotizației înainte de expirare” din Setări conturi e 0, implicit; mai jos, „Membri”), editorul avertizează: emailul să spună
    data, nu să îndemne la plată;
  - **Cotizația a expirat** — membrii aprobați a căror cotizație a expirat de X zile (1–365, implicit 3), dar de cel mult X + 30
    (doar cine a trecut pragul recent, nu toți membrii vechi deodată); iese la plată (`a_platit`);
  - **Cotizație plătită** — o cotizație plătită prin Stripe (o singură dată pe plată, și la webhook, și la întoarcere), opțional și
    lunile acordate din admin fără plată („Și când prelungești contul fără plată”), doar la prima cotizație a membrului, doar pentru
    anumite categorii; iese dacă plata e rambursată (`rambursata`);
  - **Donație nouă** (`donatii`, serviciu) — o donație plătită (o singură dată pe rând: plata unică sau prima lună a unei donații
    lunare; cu „Și la fiecare lună plătită” și lunile următoare); opțional doar cele făcute o dată sau doar cele lunare, o sumă
    minimă (lei), doar anumite destinații (din Setări donații; la salvare rămân doar cele de acolo), doar la prima donație a omului
    (nicio altă donație plătită sau rambursată mai veche a aceleiași adrese). Emailul pleacă la adresa scrisă în donație; contul
    (dacă donația e din cont) contează doar ca să nu scriem unui cont șters (`cont_sters`, fără `cont_schimbat`). Iese dacă donația
    e rambursată (`rambursata`);
  - **Donație lunară oprită** — abonamentul trece acum în „oprit” (oprirea din cont sau din Stripe: `cerere`; Stripe după plăți
    eșuate: `plata`, din `cancellation_details.reason`), doar dacă a fost plătit măcar o dată; adresa și contul primului rând,
    donația ultimei plăți. Opțiunea „Oprită”: oricum / doar la cerere / doar după plăți eșuate. **Nu pornește la ștergerea
    contului** (regula proprietarului „niciun email unui cont șters” are întâietate). Iese dacă omul donează din nou după intrare
    (`a_donat`) sau abonamentul pornește iar (`reactivata`);
  - **Plata lunară a eșuat** — o lună a unei donații lunare nu se încasează (`invoice.payment_failed`, un rând nou „failed”; o
    reîncercare a lui Stripe pentru aceeași factură nu mai pornește nimic), doar de la a doua lună (prima o vede donatorul pe
    ecran) și doar cât abonamentul nu e oprit. Linkul facturii Stripe (`hosted_invoice_url`) se păstrează în rulare doar dacă e
    https pe `stripe.com` (altfel `{{link_plata_lunii}}` duce la donațiile din cont). Iese dacă luna se încasează între timp
    (`a_platit`) sau abonamentul se oprește (`donatie_oprita`). Dacă și Stripe trimite emailurile lui despre plăți eșuate, omul
    le primește pe amândouă;
  - **Donator inactiv de X zile** (marketing: doar abonații activi) — ultima donație plătită a adresei a trecut de X zile (30–1095,
    implicit 365), dar de cel mult X + 30; iese dacă donează din nou (`a_donat`);
  - **Adresă neconfirmată după X zile** (conturi clienți, serviciu) — conturile create de X zile (1–30, implicit 2), dar de cel mult
    X + 7, a căror adresă nu e încă confirmată (`users.email_confirmed_at` gol) și care au un link de confirmare de la
    înregistrare (`customer_email_confirmations`, `scop` = `inregistrare`) sau, cu `membri`, o cerere de membru care așteaptă
    confirmarea pe email; nu adresele interne. **Doar cât confirmarea adresei la înregistrare e pornită**
    (`customer_email_confirmation_required`): altfel scanarea nu ia pe nimeni, iar fluxul nu pornește („Confirmarea adresei la
    înregistrare e oprită…”; în editor o casetă spune același lucru). Cât e pornită, un asemenea cont nu intră până nu confirmă,
    iar pagina de intrare îi oferă un link nou: `{{link_confirmare}}` duce acolo (niciodată un jeton). Iese la confirmare
    (`confirmat`);
  - **Fără logare de X zile** (conturi clienți, marketing: doar abonații activi) — clienții a căror ultimă logare
    (`users.last_login_at`, mai jos, „Conturi clienți”) a trecut de X zile (30–730, implicit 90; minimul e durata unei sesiuni),
    dar de cel mult X + 30; o logare nouă după intrare îl scoate (`s_a_logat`). Ziua logării se notează de la actualizarea din 30
    nov 2026: până atunci `last_login_at` e gol și nu intră nimeni, deci fluxul începe să aibă intrări abia după X zile.
  La cele trei ale cotizației și la cele trei de serviciu ale donațiilor fiecare eveniment pornește fluxul din nou (cheia rulării are mereu evenimentul: o cotizație sau o
  dată de expirare), deci „O singură dată pe persoană” nu se poate bifa (în editor o notă ține locul bifei). Categoria
  membrului e `users.profession_id`, altfel a ultimei cereri.
  Evenimentele vin din codul site-ului prin punctele `App\Support\Hooks` (`newsletter.abonare_confirmata`,
  `newsletter.eticheta_adaugata`, `cont.creat`, `comanda.plasata`, `comanda.status`, `membri.decizie`, `membri.cotizatie`;
  `donatii.platita`, `donatii.luna_esuata`, `donatii.abonament_oprit`; `config/hooks.php`, doar cu pluginul pornit, iar cele ale
  membrilor și ale donațiilor și cu pluginul sursă pornit); coșurile, clienții inactivi, cotizațiile care expiră sau au expirat,
  donatorii inactivi, conturile neconfirmate și clienții care nu s-au mai logat le caută cronul (cele noi cel mult o dată pe oră, setarea `automatizari_scanare_servicii`, și doar cât
  există un flux activ cu ele; cel mult 200 pe automatizare într-o trecere). Cine a oprit emailurile acelui declanșator nu e
  printre candidații cotizațiilor și ai adresei neconfirmate (`automatizari_opriri`, în SQL), iar un candidat care totuși nu
  poate intra (de exemplu o adresă respinsă de verificarea adresei) nu ține locul altora: scanarea trece de el, cel mult 10
  pagini de câte 200 (`DeclansatoareServicii::PAGINI_SCANARE`). De ce nu intră nimeni de două ori: evenimentele
  Stripe repetate primesc „duplicate”, punctele se cheamă doar la o schimbare reală de stare (rândul trecut acum în „paid”,
  factura nouă, abonamentul trecut acum în „oprit”: `DonationService::markSubscriptionCancelled` întoarce true doar atunci), iar
  cheia rulării are id-ul rândului sursă. O agățare nu aruncă niciodată (o greșeală nu oprește o comandă, o
  abonare sau o înregistrare): se notează în jurnalul PHP, fără date personale.
- **Pașii**: **Așteaptă** (minute, ore, zile, săptămâni; „Trimite doar între 9:00 și 20:00”, orele alese: o scadență în afara
  intervalului se mută la începutul lui următor), **Dacă / altfel** (condițiile: a deschis emailul anterior — unul anume sau
  oricare de mai sus —, a apăsat un link, a cumpărat — orice, anumite produse sau categorii, opțional doar de la intrarea în flux;
  o comandă anulată nu contează —, totalul comenzii fluxului cel puțin X lei, are eticheta, e în lista; cu `membri`: **e membru cu
cotizația la zi** — ultima cerere aprobată și cotizația plătită până acum — și **categoria de membru este…** — fără nicio
categorie aleasă fluxul nu pornește; cu `donatii`: **a donat…** — o donație plătită a aceleiași adrese, oricând sau în ultimele N
zile, fără donația care a pornit fluxul și fără cele rambursate; cu `conturi_clienti`: **are cont pe site** — un cont cu aceeași
adresă de email; cu `cupoane`, doar în fluxurile de marketing: **a folosit codul de reducere** — mai jos; o condiție al cărei
plugin e oprit e „Nu”, iar fluxul cu ea nu pornește), **Trimite email**
  (conținutul în builderul newsletterului, varianta C: `/admin/emails/builder?type=automatizare&id=<email>`, același builder,
  aceleași blocuri, „← Înapoi” la pasul din editor; în panou previzualizarea izolată și „Trimite un test”), **Anunță-mă pe email**
  (administratorul: destinatarii pasului sau adresa de contact a site-ului, cu adresa abonatului și numărul comenzii),
  **Cod unic de reducere** (pluginul `cupoane`: un cupon unic, de o singură folosire, procent sau lei, valabil N zile, implicit
  14, în lotul `automatizare-<id>` din Cupoane → Coduri unice; codul e făcut din semnătura rulării, deci o rulare reluată primește
  același cod; până pe 2 dec 2026 pasul se numea „Cod de reducere”: s-a schimbat doar numele arătat, cheia `cod_reducere`, datele
  salvate și migrările au rămas; lângă titlul panoului, un „?” explică pasul, mai jos),
  **Adaugă etichetă** / **Scoate eticheta**, **Mută în listă** (din toate celelalte liste sau dintr-una anume; lista implicită
  rămâne) și **Adaugă în listă**. Nu există, voit: acțiune proprie, schimbarea rolului, schimbarea statusului comenzii.
- **Condiția „A folosit codul de reducere”** (cheia `a_folosit_codul`, 3 dec 2026, cerută de proprietar): „Da” dacă codul unic
  făcut pentru rulare de pasul „Cod unic de reducere” de mai sus (contextul rulării, `cod_reducere.cod`) a fost folosit la o
  comandă: cuponul lui (`coupons`, `is_unique` = 1, lotul `automatizare-<id>`) are `used_at`, pus de checkout în tranzacția
  comenzii (ca „Coduri folosite” din Statistici). Fără cod în rulare (niciun pas de cod înainte, cupoanele oprite) „Nu”. Folosirea
  obișnuită: Cod unic (14 zile) → Trimite email → Așteaptă 13 zile → Dacă „A folosit codul de reducere” → Nu: o amintire că
  expiră mâine (șablonul „Cod de bun venit cu amintire”). Ca pasul codului, se oferă doar cu pluginul `cupoane`
  (`Catalog::CONDITII_PLUGINURI`) și doar în fluxurile de marketing (`Catalog::CONDITII_MARKETING`: editorul nu o arată când
  declanșatorul e de serviciu; `Catalog::conditiiDisponibile($declansator)`). **Validarea** (`Flux::problemePornire`, ca o condiție
  fără pluginul ei): fluxul **nu pornește** (și unul activ salvat așa se oprește singur, cu motivul pe pânză) dacă pe drumul de la
  început până la condiție nu e niciun pas „Cod unic de reducere” (`Flux::tipuriInainte`; un pas de cod de pe ramura vecină nu
  contează) — altfel condiția ar fi mereu „Nu” și amintirea ar pleca la toți — sau dacă fluxul e de serviciu. Editorul arată
  același lucru dinainte, ca avertisment în panoul pasului „Dacă”, plus nota cu așteptarea. Testul: `tools/dev/test-automatizari.php`
  (C4: nefolosit „Nu”, folosit „Da”, fără cod „Nu”, serviciu „Nu”, fluxul cu amintire pe doi abonați, validarea; G: șablonul și datele
  editorului; H: avertismentul și lista condițiilor la un declanșator de serviciu).
- **„?” la „Cod unic de reducere”** (2 dec 2026, cerut de proprietar): lângă titlul panoului pasului, butonul „?” al componentei
  de ajutor a adminului (`adm-ajutor__buton` / `adm-ajutor`, din `componente.js`: clicul sau atingerea, Enter și Spațiu îl deschid
  și îl închid, Esc îl închide; `aria-label`, `aria-expanded`, `aria-controls`). În plus, în editor, trecerea mouse-ului îl
  deschide, iar ieșirea din antetul panoului îl închide, dacă nu l-a fixat un clic. Explică pe scurt: fiecare om care ajunge la
  pas primește un cod doar al lui, făcut automat, bun o singură dată; codurile sunt în Cupoane → Coduri unice; valabilitatea de 14
  zile (de la început, se schimbă la „Valabil (zile)”); omul primește codul doar printr-un pas „Trimite email” de după, cu
  `{{cod_reducere}}`, `{{cod_reducere_valoare}}` și `{{cod_reducere_expira}}`; cu bifa „Doar adresele abonate prima dată” a
  declanșatorului „Abonat nou (confirmat)” nimeni nu primește două coduri. La ceilalți pași și la declanșator „?” nu apare. Testul:
  `tools/dev/test-automatizari.php` (A, G și H: numele în fereastra „+”, pe card și în panou, mouse, clic, tastatură, atingere).
- **Codurile din emailuri** (subiect și text): `{{prenume}}` (sau „acolo”), `{{nume}}`, `{{email}}`, `{{cod_reducere}}`,
  `{{cod_reducere_valoare}}`, `{{cod_reducere_expira}}`, `{{numar_comanda}}`, `{{total_comanda}}`, `{{magazin}}`; la declanșatorii
  membrilor și `{{cod_membru}}`, `{{categoria}}`, `{{data_expirarii}}` (zi.lună.an), `{{zile_ramase}}` și `{{link_cotizatie}}`
  (pagina cotizației din cont), luate din cont la trimitere; la donații `{{suma_donatiei}}` („50,00 lei”), `{{destinatia}}`,
  `{{link_doneaza}}` (prima pagină, cu butonul de donație), `{{link_donatii_cont}}` și, doar la „Plata lunară a eșuat”,
  `{{link_plata_lunii}}`; la „Adresă neconfirmată” `{{link_confirmare}}` (pagina de intrare, unde se cere un link nou de
  confirmare; nu conține niciun jeton); valorile se scapă în HTML. Builderul arată doar codurile
  declanșatorului (fără cele de reducere în fluxurile de serviciu, fără cele ale comenzii la declanșatorii noi). **Un cod necunoscut
  sau scris greșit iese gol** (din 30 nov 2026, în subiect, în text și în anunțul către administrator; înainte rămânea în email
  ca text). Un cod cunoscut scris cu litere mari sau cu spații (`{{COD_REDUCERE}}`, `{{ Prenume }}`) se înlocuiește ca forma lui
  (din 3 dec 2026, `Trimitere::inlocuiesteCodurile`; câmpul codului din blocul „Cod reducere” arată literele mari, deci așa se
  scria ușor); restul acoladelor rămân neatinse. Blocul „Cod reducere” al builderului primește `{{cod_reducere}}` ca cod.
  **Blocul „Cod unic”** (din 3 dec 2026, cerut de proprietar): în paleta builderului, grupul Magazin, doar în emailul unei
  automatizări de marketing (codurile declanșatorului au `{{cod_reducere}}`) și cu magazinul; e un bloc „coupon” cu `unic: 1`, al
  cărui cod e mereu `{{cod_reducere}}` (`NewsletterService::normalizeBlock` îl rescrie la salvare), fără câmpul codului: panoul
  spune că fiecare abonat primește codul lui de la pasul „Cod unic de reducere”. Pornește cu „{{cod_reducere_valoare}} reducere la
  prima ta comandă” deasupra și „Valabil până pe {{cod_reducere_expira}}” dedesubt (textele vin din pagină, `codUnic`, doar unde
  blocul e în paletă). Aspectul e al blocului „Cod reducere”. **Blocul „Countdown”** (din 3 dec 2026; mai sus, „Newsletter”) are,
  tot doar acolo, modul „Expirarea codului unic”: fiecare abonat vede timpul rămas până expiră codul lui (`cod_reducere.expira` al
  rulării, pus în imaginea semnată la trimitere); fără cod în rulare blocul nu apare. Șablonul „Cod de bun venit cu amintire” îl are
  în amintire. Blocurile „Produse” „Recomandate” și „Produsele din ultima comandă” se aleg pentru
  fiecare abonat (ca la campanii); „Produsele din ultima comandă” arată, la declanșatorii comenzilor, comanda care a pornit
  rularea (`comanda_id`), altfel cea mai nouă comandă a adresei; fără comandă blocul nu apare (sau, ales, cele mai vândute).
  **„Produsele din coș”** (din 3 dec 2026; mai sus, „Newsletter”) e doar în emailurile fluxurilor „Coș abandonat”: fiecare abonat
  vede produsele coșului care a pornit rularea (`cos_id`), cu cantitatea; un coș rămas fără produse care se vând: fără bloc (sau,
  ales în „Dacă coșul e gol”, cele mai vândute). **Fără link de refacere a coșului**: coșul stă în sesiunea browserului
  (`$_SESSION['cart']`), iar `cart_abandonments` ține doar textul lui; emailul clasic trimite spre `/cos` (`cart_action_url`), care
  arată coșul doar în același browser, cât sesiunea mai există. De aceea nu există un cod `{{link_cos}}`: un buton „Finalizează
  comanda” spre `/cos` merge doar pentru cine deschide emailul în browserul în care a lăsat coșul.
- **Cine intră și cine primește** (fix pe declanșator, scris în catalog: `public`):
  - **marketing** (toți declanșatorii newsletterului, ai magazinului, „Cont nou creat”, „Donator inactiv” și „Fără logare”): doar **abonații activi** ai
    newsletterului (status `active`, nu pe lista „nu trimite”); o adresă care nu e abonată nu intră deloc (nici la comenzi, coșuri
    sau conturi). **La fiecare email** abonatul se verifică din nou: un dezabonat, respins (`bounced`) sau șters iese din flux
    (`neabonat`), fără email. Fiecare email are subsolul de dezabonare cu linkul semnat al abonatului (obligatoriu, ca la campanii)
    și antetele `List-Unsubscribe` / `List-Unsubscribe-Post`;
  - **serviciu** (cei patru ai membrilor, trei ai donațiilor și „Adresă neconfirmată”; 30 nov 2026): **toți cei în cauză**, abonați sau nu, chiar dezabonați de la newsletter
    (lista „nu trimite” a newsletterului nu contează: e a marketingului). Și ei se verifică la intrare și **înaintea fiecărui
    email** (`Servicii::destinatar`), în ordine: există lista opririlor (`lista_oprire_lipsa`, altfel nu intră nimeni), adresa e
    validă și nu e internă `@local.invalid` (`adresa_invalida`), omul nu a oprit emailurile de acest fel (`oprit_de_destinatar`),
    contul fluxului există (`cont_sters`) și are aceeași adresă (`cont_schimbat`); unui cont șters nu i se mai trimite nimic. Fiecare
    email are subsolul „de ce primești acest email” (cu datele firmei, ca la newsletter) și linkul **„Nu mai vreau aceste emailuri”**
    (mai jos), plus antetele `List-Unsubscribe` / `List-Unsubscribe-Post` spre el. Un flux de serviciu **nu poate avea „Cod unic
    de reducere”** (pasul nu se oferă, iar fluxul cu el nu pornește), iar pașii cu etichete și liste nu fac nimic pentru cine nu e
    abonat (**nu abonăm pe nimeni**). Emailurile de serviciu trec prin același buget al trimiterii; în istoricul emailurilor au tipul
    `automatizare_serviciu`.
- **Linkul „Nu mai vreau aceste emailuri”** (doar la emailurile de serviciu): `GET` și `POST /automatizari/oprire/{tip}/{amprenta}/{token}`
  (`AutomatizariController::oprire`), **mereu deschise** (linkurile din emailurile trimise merg și cu pluginul oprit sau după ce
  automatizarea e ștearsă). Adresa nu conține adresa de email și niciun id: `{tip}` e declanșatorul, `{amprenta}` SHA-256 al
  adresei (ca `NewsletterService::amprentaAdresa`), `{token}` semnătura lor cu cheia newsletterului (prefixul `automatizare|o|`,
  deci nu poate semna altceva). GET arată pagina „Nu mai vrei aceste emailuri?” cu un singur buton; POST-ul butonului sau POST-ul
  „cu un clic” al clientului de email (`List-Unsubscribe=One-Click`, RFC 8058, răspuns `text/plain` „Gata”) scrie oprirea în
  `automatizari_opriri` (amprenta, declanșatorul, sursa `link` / `unu_clic`) și scoate pe loc rulările active ale acelui
  declanșator pentru acea adresă (`oprit_de_destinatar`; cele luate chiar atunci de cron se opresc la emailul lor). Oprirea e
  pe fel de email (declanșator), pentru o singură adresă, fără logare; nu există (voit) o anulare din admin: panoul declanșatorului
  arată doar câte persoane au cerut-o. Fără sesiune, fără cookie, `Cache-Control: no-store, private`, `X-Robots-Tag: noindex`,
  `Referrer-Policy: no-referrer`. Un link nesemnat sau stricat primește ce dă site-ul unei adrese necunoscute (GET: pagina 404 a
  site-ului, prin aceeași gardă a pluginurilor; POST: textul 404 al routerului), oricare ar fi starea pluginului. Fiind o adresă
  mereu deschisă, prefixul `/automatizari/oprire/` e, ca orice astfel de adresă (regula verificată de G-seo, A1), printre căile
  pe care stratul SEO nu le atinge (`SeoRedirects::caiExcluse`: fără redirecționări, fără rând în jurnalul 404, fără cookie-ul
  sursei vizitei), iar pagina 404 de acolo are capul de dinainte de livrarea SEO (cu canonical și `og:url`, fără `og:site_name`
  / `og:locale`), ca la `/automatizari/d/` și `/automatizari/c/`. Doar aceste adrese, care înainte nu existau, se văd altfel pe un
  site fără plugin.
- **Doar adresele abonate prima dată** (bifa declanșatorului „Abonat nou (confirmat)”, setarea `doar_noi`, oprită implicit; 2 dec
  2026, cerută de proprietar pentru fluxul „abonat nou → cod de reducere → email”): fără reintrare, o adresă intră oricum o singură
  dată, dar cine s-a mai abonat înainte să existe fluxul (sau înainte de o ștergere) ar primi un cod nou. Cu bifa, cine s-a mai
  abonat vreodată nu intră (fără email, fără cod, fără rând în jurnal); pe card, „· doar abonați noi”, în listă „(doar abonați
  noi)”. Verdictul (`Declansatoare::abonareAnterioara`) se ia o dată pe confirmare, înaintea oricărei intrări (rularea făcută chiar
  atunci de alt flux nu contează), și doar dacă un flux activ are bifa (altfel nicio cerere în plus). O adresă **nu e nouă** dacă
  are măcar una dintre urmele de mai jos, în ordinea verificării:
  1. **Starea de dinainte a rândului** nu era „pending” (de obicei „unsubscribed”: s-a dezabonat singur, din linkul newsletterului,
     sau din admin). Un rând se naște „pending” din formular sau „active” din admin / import și nu redevine „pending” niciodată,
     deci „pending” înseamnă că rândul n-a fost activ. Starea o dă confirmarea (`$inainte`, citit înaintea UPDATE-ului, care o
     suprascrie). Dubla confirmare (rândul „pending”, oricâte cereri, apoi clicul) e deci o abonare nouă; un abonat activ care se
     abonează și la altă listă nu trece deloc pe aici (formularul îi adaugă lista, fără email de confirmare: `deja_activ`).
  2. **O confirmare mai veche** (`confirmed_at` al rândului înaintea clicului; tot din `$inainte`).
  3. **Lista „nu trimite”** (`newsletter_suprimate`): adresa unui abonat șters din admin. Confirmarea o scoate de pe listă
     înaintea agățărilor, deci contează valoarea citită înainte (și, pentru o chemare fără ea, lista de acum). Lista nu spune dacă
     rândul șters fusese confirmat: o adresă ștearsă cât aștepta confirmarea e socotită tot abonată (fără cod, ca la orice dubiu).
  4. **O campanie trimisă** adresei (`newsletter_campaign_sends`, după adresă, fără litere mari): campaniile pleacă doar la
     abonații activi, iar rândurile rămân și după ștergerea abonatului (de exemplu una de dinainte de lista „nu trimite”).
  5. **„Emailuri trimise”** (`email_send_history`) are spre adresă o campanie (`newsletter_campaign`) sau un email al unei
     automatizări de marketing (`newsletter_automatizare`): doar abonaților activi; rămân și după ștergerea campaniei sau a
     automatizării. Confirmările abonării (`newsletter_confirmare`), testele și emailurile de serviciu nu contează (pleacă și
     adreselor neabonate).
  6. **O rulare de automatizare ca abonat activ** (`automatizari_rulari` cu `abonat_id`): `abonat_id` se pune doar când adresa
     era abonat activ la intrare (la fluxurile de serviciu e gol pentru cine nu e abonat).

  Ce nu e o urmă, voit: **listele** (`newsletter_list_subscribers`): adresa are un singur rând (`email` unic), legăturile cu listele
  se fac la cerere, înaintea confirmării, iar o a doua cerere neconfirmată ar arăta o legătură „mai veche”; o abonare în altă listă
  se vede deja la 1 sau 2. **Emailurile de confirmare** și **comenzile / conturile** (nu sunt abonări). O adresă scrisă altfel (alt
  domeniu, un alias) e altă adresă. Ce nu se mai poate ști: un abonat șters înainte de lista „nu trimite” care n-a primit nicio
  campanie păstrată și niciun email de automatizare. Cererile 4 și 5 citesc tabele fără index pe adresă; rulează doar la o
  confirmare și doar cu bifa. Testul: `tools/dev/test-automatizari.php` (B1b, plus salvarea din G și bifa din H).
- **O singură dată pe persoană**: implicit, un abonat intră o singură dată într-o automatizare (cheia unică = amprenta adresei).
  Debifat („permite reintrarea”): după fiecare eveniment nou (altă comandă, alt coș, altă confirmare) intră din nou, dar același
  eveniment tot o singură dată (și când bifa se schimbă după ce automatizarea a rulat: un coș care a primit deja o amintire sau
  un client inactiv intrat după ultima lui comandă nu intră a doua oară).
- **Urmărirea**: pixelul de deschidere și linkurile de clic (`GET /automatizari/d/{trimitere}/{token}`,
  `GET /automatizari/c/{trimitere}/{token}?u=…`), semnate cu cheia secretă a newsletterului (mesajul are prefixul lor, deci nu
  poate semna un link de campanie sau de dezabonare); clicul duce doar la adresa semnată pentru acea trimitere (altfel pagina 404,
  nicio trambulină), nu pune niciun cookie de urmărire (doar sesiunea, ca linkurile newsletterului) și e numărat și ca deschidere.
  Sunt **mereu deschise**: linkurile din emailurile deja trimise merg și cu pluginul oprit (fără să mai numere). **Refuzul
  urmăririi**: un abonat cu `newsletter_subscribers.fara_urmarire` = 1 primește emailurile automatizărilor fără pixel și fără
  linkuri rescrise, iar condițiile „a deschis / a apăsat” sunt „Nu” pentru el; dacă refuză după ce un email a plecat (cu pixel și
  linkuri), de atunci pixelul și clicurile lui nu se mai numără (linkul duce tot unde trebuie). Testul nu e urmărit niciodată.
  **Emailurile de serviciu** sunt urmărite doar pentru un abonat activ care nu a refuzat urmărirea; cine nu e abonat nu a văzut
  niciodată anunțul urmăririi din newsletter, deci emailul lui pleacă fără pixel și fără linkuri rescrise, iar „a deschis / a
  apăsat” sunt „Nu”. Linkul de oprire nu se rescrie niciodată.
- **Cronul și bugetul comun**: motorul (`Motor::ruleaza`) rulează în `scripts/newsletter-campaigns.php`, **înaintea
  campaniilor** (din 30 nov 2026: fluxurile țin de un moment, campaniile pot aștepta), sub același lacăt și cu același buget al
  rulării (`--per-run`, `App\Support\BugetTrimitere`; și anunțurile către administrator se numără): automatizările îl folosesc
  primele, campaniile primesc ce a rămas (ca limită pe campanie), iar ce nu încape pleacă la trecerea următoare (rularea
  rămâne scadentă, la pasul ei; campania „Se trimite”). Cel mult 200 de rulări și 30 de pași pe rulare într-o trecere; până la
  același termen (`--seconds`), pentru toate. Peste buget, cu trimiterea prin SMTP, limita zilnică (mai sus, „Limita zilnică a
  SMTP-ului”): emailul unui pas (și unul de serviciu, `Motor::pasEmailServiciu`) își rezervă locul din zi înaintea rezervării
  trimiterii (`BugetTrimitere::rezerva`); fără loc,
  rularea rămâne la pasul ei, cu scadența ei, și pleacă a doua zi, iar trecerea merge mai departe cu celelalte rulări (cu ziua
  plină, cele ajunse la un email nici nu se mai iau). „Anunță-mă” e un anunț către administrator: pleacă și cu ziua plină, fără
  loc rezervat, și se numără (câte unul pe destinatar). Un rând în plus în ieșirea cronului: `Automatizari: rulari=…, trimise=…,
  esuate=…, intrate_cos=…, intrate_inactivi=…, intrate_servicii=…`. Lista avertizează când cronul nu a rulat în ultima oră.
- **Fără trimiteri duble, și după o cădere**: o rulare scadentă e revendicată (`automatizari_rulari.revendicata_*`, un jeton);
  fiecare email e rezervat („pending”, unic pe rulare și pas) **înaintea** trimiterii. Un proces oprit la jumătate lasă rularea
  revendicată: după 15 minute o trecere o reia, iar un „pending” rămas devine „unknown” (poate a plecat) și **nu se retrimite**,
  fluxul merge mai departe (ca trimiterile campaniilor). Un email respins se reîncearcă la 15 minute, de cel mult 3 ori, apoi
  rularea iese (`eroare_trimitere`); după 5 respingeri la rând trecerea se oprește (serverul de email are o problemă). Ceasul
  motorului (`Ceas`) e înghețat în teste.
- **Ieșirile noi** (30 nov 2026; în jurnal, motivul ieșirii): `adresa_invalida`, `oprit_de_destinatar`, `lista_oprire_lipsa`,
  `cont_sters`, `cont_schimbat` (emailurile de serviciu, mai sus), `a_platit` (cotizația a fost plătită sau prelungită după ce
  omul a intrat într-un flux „expiră” / „a expirat”), `rambursata` (cotizația fluxului „plătită” a fost rambursată),
  `a_donat` (a donat din nou), `reactivata` (donația lunară a pornit iar), `donatie_oprita` (abonamentul lunii neîncasate s-a
  oprit), `confirmat` (adresa contului a fost confirmată), `s_a_logat` (clientul s-a logat după intrare), `plugin_oprit`
  (pluginul sursă al declanșatorului e oprit: nicio amintire spre pagini care nu mai există; cât „se oprește”, rulările merg mai
  departe). Se verifică înaintea fiecărui pas al declanșatorilor membrilor, ai donațiilor și ai conturilor (cei noi). Și
  `declansator_schimbat`: declanșatorul fluxului s-a schimbat în editor dinspre sau spre unul de serviciu, iar rulările în curs
  au ieșit la salvare (publicul unei rulări e al declanșatorului cu care a intrat: un abonat intrat într-un flux de marketing nu
  primește emailurile lui ca emailuri de serviciu; între declanșatorii de marketing rulările merg mai departe, ca înainte).
- **Emailurile existente rămân neschimbate**: confirmarea plății cotizației (`account_activation_paid`) și emailul deciziei
  (`account_verification_decision`) și chitanța de mulțumire a donației (`donation_thanks`) pleacă exact ca până acum, orice ar face
  automatizările; o automatizare e mereu ceva în plus,
  trimis din cron, niciodată în cererea care a pornit-o.
- **Coșul abandonat: regula fără emailuri duble** (față de emailul clasic din Emailuri de comandă → Coș abandonat,
  `EmailAutomation::sendDueAbandonedCartEmails`): **cât o automatizare „Coș abandonat” e activă (cu pluginul pornit), coșurile
  abonaților activi sunt ale ei**, iar emailul clasic le sare; cei care nu sunt abonați primesc emailul clasic ca până acum (dacă
  e pornit). Un coș luat de automatizare e marcat pe loc (`abandoned_email_sent_at`, `abandoned_email_error` = `automatizare`),
  deci emailul clasic nu-l mai ia niciodată, nici după ce automatizarea se oprește. Și invers: un coș care are deja o amintire
  (`abandoned_email_sent_at`: emailul clasic, trimis de exemplu înainte ca automatizarea să pornească sau cât a fost oprită, ori
  altă automatizare „Coș abandonat”) nu mai intră; un coș intră o singură dată, și cu reintrarea (omul care revine pe linkul din
  email și pleacă iar nu primește fluxul de la capăt). Cu automatizarea oprită (sau pluginul oprit
  ori „se oprește”) emailul clasic își ia înapoi coșurile abonaților care n-au fost luate. Regula se vede în listă, în panoul
  declanșatorului și pe pagina Automatizări (emailurile comenzilor).
- **Oprirea, ștergerea, copia**: o automatizare oprită nu-și mișcă rulările (stau unde au ajuns) și nu primește pe nimeni; la
  repornire merg mai departe. Un pas șters din editor: rulările care așteptau la el ies (`pas_sters`). „Duplică” face o ciornă cu
  aceiași pași și o copie a emailurilor, fără rulări. „Șterge” scoate automatizarea cu pașii, emailurile, rulările, trimiterile și
  jurnalul; cupoanele trimise rămân valabile, iar linkurile din emailurile trimise merg.
- **Tabele**: `automatizari`, `automatizari_pasi` (graful: următorul, Da, Nu), `automatizari_emailuri`, `automatizari_rulari`
  (UNIQUE automatizare + subiect), `automatizari_trimiteri`, `automatizari_jurnal` (fără adrese de email: id-uri, pași, motive;
  din el vin numărătorile pe pas); în newsletter `newsletter_etichete`, `newsletter_abonati_etichete` și
  `newsletter_subscribers.fara_urmarire` (migrarea `newsletter/0082`; mai sus, „Newsletter”); `automatizari_opriri` (migrarea
  `automatizari/0085`: amprenta adresei, declanșatorul, sursa, data; fără adresa însăși). `automatizari_rulari.abonat_id` e NULL
  la cine nu e abonat (emailurile de serviciu); rulările păstrează adresa de email, iar ștergerea unui cont nu le șterge: la
  ștergere (agățarea `utilizator.sters`, cât pluginul e vizibil) rulările în curs ale fluxurilor de serviciu ale contului ies pe
  loc cu `cont_sters`, și cele ale donațiilor făcute fără cont cu adresa lui, dacă adresa e confirmată (ca la donațiile din cont);
  celelalte ies la următorul pas cu `cont_sters`. Pe copia de verificare: doar structura (regulile Bioscem 27 și 29).
- **Are nevoie de**: newsletter. Declanșatorii comenzilor, ai coșului și ai clienților inactivi cer și magazinul, „Cont nou”,
  „Adresă neconfirmată”, „Fără logare” și condiția „Are cont pe site” cer conturile de clienți, cei ai membrilor (și condițiile lor) cer `membri`, cei ai donațiilor (și „A donat…”) cer `donatii`, codul de
  reducere și condiția „A folosit codul de reducere” cer cupoanele (fără ele nu se oferă,
  iar un pas rămas e sărit).
- **Se oprește**: nimeni nu mai intră (agățările și scanările cer „pornit”); fluxurile în curs se termină din cron; emailul
  clasic de coș abandonat ia din nou coșurile abonaților neluate. Adminul rămâne. La fel când se oprește pluginul sursă
  (`membri`, `donatii`, `conturi_clienti`): nu mai intră nimeni în fluxurile lui, iar cele în curs merg mai departe; cu pluginul sursă oprit ies (`plugin_oprit`).
- **Oprit**: meniul dispare, adresele adminului dau „Modulul nu este inclus în abonament”, builderul cu `type=automatizare` la fel;
  motorul nu mișcă nimic, cronul newsletterului nu mai are rândul automatizărilor, coșurile abonaților se întorc la emailul
  clasic; pixelul și linkurile din emailurile trimise merg (fără să numere), la fel linkul „Nu mai vreau aceste emailuri” (oprirea
  se scrie), un link nesemnat dă pagina 404. Datele rămân.
- **Emailul după cumpărare** (pista J, decembrie 2026): în fluxurile pornite de o comandă („Comandă plasată”, „Comanda e
  livrată”), pasul „Trimite email” are bifa **„Email de serviciu după cumpărare”** (setarea pasului `serviciu`). Un email bifat pleacă
  oricărui cumpărător, abonat sau nu, cu subsolul de serviciu („Primești acest email pentru că ai cumpărat de pe …” și „Nu mai
  trimite”, oprirea acestui fel de email pentru adresă), fără urmărire pentru cine nu e abonat. Doar imediat după declanșator (sau
  după alte emailuri bifate); altfel fluxul nu pornește. Un flux cu un astfel de email primește orice cumpărător, iar emailurile lui
  de marketing de după pleacă doar abonaților activi (ceilalți ies, `neabonat`).
- **Acordul la fiecare email** (pista J): un email de marketing pleacă doar unui abonat activ (`neabonat`) care e încă pe lista care
  a pornit rularea, dacă a pornit-o o listă (`dezabonat_lista`); altfel rularea iese, cu motivul în statistici.
- **Pe un site mutat de pe MailPoet** (`wp-compat.json` → `mailpoet`; pista J, [MAGAZIN-WC.md](MAGAZIN-WC.md), „J. Automatizările”):
  „Abonat nou” pornește din punctul `abonare.confirmata` (o rulare pe listă, lista în context), nu din evenimentul newsletterului,
  deci o singură dată; cu nivelul de urmărire MailPoet „basic”, emailurile pleacă fără pixel și fără linkuri rescrise; fiecare email
  ia un jeton din ritmul trimiterilor (fără jeton, rularea așteaptă trecerea următoare, la același pas). Importul aduce
  automatizările MailPoet (fluxurile active dacă trec validarea, emailurile în blocurile builderului, rulările în curs la pasul lor,
  istoricul trimiterilor, deschiderilor și clicurilor), iar linkurile emailurilor lor vechi merg: clicurile și deschiderile se
  numără în statisticile automatizării, „vezi în browser” arată emailul, dezabonarea merge. Neincluse, voit (NU la import): coșul
  abandonat MailPoet, filtrele pașilor, ramurile `core:if-else`, blocurile cuponului. Tot NU (nimic lăsat deoparte în tăcere): un
  argument necunoscut al unui declanșator sau pas, „cumpără un produs” fără produse (în motor ar porni la orice comandă), o rulare în
  curs la un pas care nu mai e în flux, un link sau un buton cu o adresă care nu e http(s), mailto, tel sau o cale a site-ului
  ([MAGAZIN-WC.md](MAGAZIN-WC.md), „J. Automatizările”, lista NU-urilor).

### Chat live (`chat_live`)

- **Conține**: bulina tawk.to de pe site (pornită doar după acordul pentru
  „Conținut extern” din bannerul de cookie-uri, afară de varianta „Întotdeauna”, care o face strict necesară; cu numele și
  emailul clientului logat), tab-ul „Chat live” din
  Setări magazin. Setări: `tawk_*`. Fără tabele.
- **Are nevoie de**: nimic.
- **Se oprește**: bulina nu mai apare (o conversație nouă nu mai începe); tab-ul se
  vede.
- **Oprit**: nici bulina, nici tab-ul; setările rămân în bază.

### Manechin (`manechin`)

- **Conține**: `{{mannequin_section}}` (zonele corpului cu produsele recomandate),
  Setări → Manechin. Setări: `mannequin_*` (punctele în
  `mannequin_points_json`).
- **Are nevoie de**: catalog.
- **Se oprește**: ca pornit.
- **Oprit**: codul se scoate din pagini, meniul dispare, adresa de admin dă
  „Modulul nu este inclus în abonament”.

### Acorduri GDPR (`acorduri_gdpr`)

- **Conține**: pagina `acorduri-gdpr` cu `{{gdpr_agreements_form}}` (formularul
  de acord semnat pe tabletă), `/gdpr-agreements/…`, Utilizatori → Acorduri GDPR
  (lista, exportul Excel și blocul „Datele operatorului”, salvat la
  `POST /admin/pages/gdpr-agreements/settings`). Tabel: `gdpr_agreements`.
- **Setări** (WP-18, din grafoanaytis): `gdpr_formular_varianta` (`general`, implicit:
  „în scopul …”, CUI, compania, funcția, domeniul de activitate; `medical`: „înscrierea
  la evenimentul medical …”, CUIM, instituția medicală, tipul medicului, specializarea;
  etichetele exportului Excel o urmează), `gdpr_scop`, `gdpr_operator_{nume, sediu,
  telefon, email, regcom, cui, marca, reprezentant}` și `gdpr_operator_adresa_retragere`
  (goală = „<denumire> - <sediu>”). O valoare goală apare în formular ca spațiu de
  completat (iar stilul lui se scrie doar atunci); fără email nu apare linkul.
  Bioscem, Biovitality și vertij au textul de azi prin înghețare (cu reprezentantul,
  telefonul și emailul ca valori private), grafoanaytis varianta `general`.
- **Are nevoie de**: nimic.
- **Pornește**: pasul de activare face pagina `acorduri-gdpr` o singură dată, dacă
  nu există. O pagină ștearsă de admin rămâne ștearsă (înainte de migrări se
  readucea la fiecare cerere de admin); o readuce butonul „Generează pagini
  necesare” din Setări magazin.
- **Se oprește**: ca pornit.
- **Oprit**: pagina dă 404 (și scrisă altfel), nu se mai creează la generarea
  paginilor; meniul dispare; semnăturile rămân în bază.

### Cereri de ofertă (`cereri_oferta`)

WP-26 (GR-15, din grafoanaytis `d3c4b79`). Un catalog care nu vinde primește cereri în
loc de comenzi.

- **Conține**: codul `{{product_quote_button}}` din șablonul de produs (butonul și un
  sertar lateral cu formularul: nume, companie, email, telefon, mesaj, acordul; un
  offcanvas Bootstrap 5, cu marcajul și clasele din grafoanaytis), `POST /api/cerere-oferta`
  (JSON; capcana pentru roboți, câmpurile mărginite, produsul căutat după slug pe server;
  cererea se salvează întâi, apoi pleacă emailul la destinatarii formularului de contact,
  cu Reply-To = vizitatorul), Magazin/Produse → Cereri de ofertă (lista cu filtrul pe
  stare, starea și nota internă pe rând, ștergerea „moale”; jeton anti-CSRF, un rând în
  Jurnal activitate). Tabele: `quote_requests`, `quote_submit_logs` (migrarea
  `cereri_oferta/0037`; pe grafoanaytis tabelul există deja și e adoptat cu rândurile lui).
- **Limita**: 5 trimiteri la 10 minute de la același vizitator (429), numărate doar cu un
  HMAC al adresei (IPv6 pe /64), nu cu adresa; cheia HMAC e un secret aleator al site-ului (`cereri_oferta_secret_ip`, făcut
  la prima folosire, ascuns din `Settings::all` ca toate `Settings::CHEI_ASCUNSE`); rândurile mai vechi de o zi se șterg din
  mers.
- **Setări** (textele, implicit neutre; grafoanaytis are textele lui prin înghețare, OD-26):
  `cereri_oferta_buton` („Cere ofertă”), `cereri_oferta_titlu`, `cereri_oferta_intro`,
  `cereri_oferta_eticheta_mesaj`, `cereri_oferta_multumire` (răspunsul după trimitere),
  `cereri_oferta_confidentialitate_url` (goală = adresa bannerului de cookie; amândouă
  goale = fără link). Încă fără ecran în admin: se pun prin pachetul site-ului.
- **Bootstrap**: o temă cu `"bootstrap": true` are deja CSS-ul și JavaScript-ul; altfel
  codul aduce JavaScript-ul Bootstrap din nucleu și câteva reguli CSS doar pentru sertar.
- **Rol**: „Administrator magazin” vede lista (lângă comenzi).
- **Are nevoie de**: `catalog`. Fără magazin, cardurile simple de produse spun „Cere
  ofertă” în loc de „Vezi produsul” (GR-16), iar în meniul adminului „Cereri de ofertă” stă în grupul „Comenzi” (singură, deci ca
  link, pe un catalog fără magazin; WP-30, în locul grupului „Produse” al GR-14c).
- **Se oprește**: butonul nu se mai arată (nici scriptul lui), o cerere nouă primește 403;
  lista din admin rămâne.
- **Oprit**: `/api/cerere-oferta` dă 404 (JSON), adminul 403, meniul dispare; rândurile
  rămân (exportul de mai sus nu le cuprinde: nu sunt date cu păstrare legală).

### Campanii pe site (`campanii`)

Cerut pentru Biovitality (5 noiembrie 2026), făcut generic. `App\Support\Campanii`, `CampaniiController`, migrările
`campanii/0054`, `campanii/0056` (pagina fără antet și subsol, codul `{{campanie_produse}}`), `campanii/0057` (colțurile
cardurilor), `campanii/0058` (oferta campaniei, `App\Support\OfertaCampanie`) și `campanii/0066` (coloana
`products.campanie_arata_ascuns` a unei bife scoase în aceeași zi; nefolosită), testele `tools/dev/test-campanii.php` (în testul de fum pe „toate”) și `tools/dev/campanii-browser.cjs`.
**Oprit pe orice site**: nu e în niciun pachet și în nicio licență de dezvoltare (`licente_dev`); îl pune doar CRM-ul în
licență (`"campanii": "pornit"`). Pentru teste: `tools/dev/php.sh tools/dev/licenta.php biovitality campanii=pornit`.

- **Conține**: Marketing → **Campanii pe site** (`/admin/campanii`, lista; `/admin/campanii/noua`, `/admin/campanii/{id}`,
  editorul; `POST /admin/campanii/salveaza`, `POST /admin/campanii/{id}/sterge`, cu jetonul formularului și un rând în Jurnal
  activitate; doar administratorul general, rolurile parțiale nu au adresa în `Auth::canAccessPath`); pagina campaniei
  `/campanie/{slug}`; agățarea de punctul nou `layout.inceput_body` (bannerul și bara paginii campaniei); insigna din
  `views/site/components/product-card.php` și `views/site/product.php`; trimiterea de la prima intrare din `public/index.php`.
  Tabele: `campanii`, `campanii_produse`.
- **O campanie** are o fereastră (început, sfârșit, ora României, câmpurile `datetime-local`) și bifa „Pornită”; în afara
  ferestrei (sau nebifată) **nu se vede nimic**: nici pagina (404), nici insignele, nici bannerul. Se pot pregăti oricâte
  campanii, dar **două campanii pornite nu au voie să aibă ferestre care se suprapun** (refuzat la salvare, 422, cu numele
  celeilalte), deci pe site e activă cel mult una (decizia de simplitate; dacă totuși ar fi două, din bază, câștigă cea care a
  început ultima). Lista arată starea: Activă acum, Programată, Încheiată, Oprită.
- **Pagina de deschidere**: o pagină din Conținut → Pagini (editorul de pagini al nucleului, cu codurile lui), aleasă în
  campanie; se recomandă o pagină **nepublicată** (ciornă): așa se vede doar prin campanie și doar cât campania e activă
  (o pagină publicată rămâne și la adresa ei, ca orice pagină). Se randează în aspectul site-ului (antetul, subsolul, bannerul
  de cookie-uri), cu o bară lipită sus și butonul **„← Înapoi în site-ul principal”** în stânga (textul se poate schimba),
  spre adresa cerută la intrare. Popup-ul de anunț al nucleului nu se pune peste ea (apare pe pagina următoare). Codurile care
  cer pregătire în controller (`{{shop_catalog}}`, coșul, checkout-ul, contul, formularul de recenzii, `{{products_by_template:…}}`,
  `{{produse_serviciu}}`) ies goale pe ea; celelalte (`{{featured_products}}`, `{{latest_posts}}`, categoriile…) merg.
  `noindex, follow` (meta și `X-Robots-Tag`), fără canonical, `Cache-Control: no-store, private`, nu e în harta site-ului.
  Administratorul logat o vede și în afara ferestrei, ca **previzualizare** (cu o notă), fără să primească cookie-ul.
- **„Pagina campaniei fără antetul și subsolul site-ului”** (bifa din „Pagina de deschidere”; `campanii.fara_antet_subsol`,
  `campanii/0056`): **bifată la o campanie nouă**; în bază 0, deci o campanie făcută înainte de `0056` rămâne cum era până o
  bifează cineva (și se salvează). Bifată, **doar la `/campanie/<slug>`** (`Campanii::faraAntetSubsol`; niciodată la adresa
  proprie a paginii), `views/layout.php` nu mai pune antetul (`$designHeaderOutput` sau antetul de rezervă), subsolul
  (`$designFooterOutput`), sertarul „Oferte” (BBD) și butonul coșului plutitor (scriptul coșului rămâne, ascuns doar butonul,
  ca „Adaugă în coș” de pe carduri să meargă ca în magazin); bannerul de sus al campaniei și popup-ul de anunț nu erau oricum pe
  ea. Rămân: bara „← Înapoi în site-ul principal”, bannerul de cookie-uri, bannerul copiei de verificare, GTM-ul (și
  `noscript`-ul lui), CSS-ul și scripturile site-ului (inclusiv JavaScript-ul antetului și al subsolului, care trebuie să nu
  cadă fără markup-ul lor: de verificat cu tema site-ului; un antet fix care pune `padding-top` pe `body` din CSS lasă spațiul).
  **„Bara de sus”** (lista de lângă bifă; `bara_inchisa`): deschisă (albă, ca până acum) sau închisă (neagră, linia de jos gri
  închis), pentru o pagină cu fundal închis; butonul rămâne în culoarea principală a temei.
- **Codul `{{campanie_produse}}`** (în conținutul paginii campaniei, Conținut → Pagini): pe `/campanie/<slug>` devine grila
  produselor alese ale campaniei (`Campanii::htmlProduse`, randată pe server, în `views/site/custom-page.php`); în rest (la
  adresa proprie a paginii, pe orice altă pagină, cu pluginul oprit) și fără niciun produs vizibil iese **gol**; o pagină fără
  cod nu se schimbă. Produsele: cele bifate în campanie, active și neșterse, **inclusiv cele ascunse din lista magazinului**
  (alese anume în campanie; în magazin rămân ascunse; decizia proprietarului, 12 nov 2026), după nume; disponibilitatea din ERP, ca în catalog. Fiecare card: poza (fișierul refăcut, dimensiunile, variantele, ca pe
  cardul magazinului), numele, insigna campaniei (textul și culorile ei), prețul curent (prețul redus sau al unei perioade de
  reducere în curs, ca pe cardul magazinului, același format) cu prețul vechi tăiat, rândul opțional **„Text sub preț”**,
  **„Adaugă în coș”** și **„Vezi produsul”** (spre `/produs/<slug>`). „Adaugă în coș” are regulile cardului din magazin
  (`views/site/components/product-card.php`): același formular (`POST /cos/adauga/<id>`, o bucată, prins de coșul plutitor,
  deci aceleași reguli de coș, stoc și precomandă); epuizat = „Stoc epuizat”, fără formular; precomanda („Precomandă”) și un
  produs cu oferte BBD de ales („Alege oferta”) duc la pagina produsului; fără magazin pornit, fără buton (și fără preț, fără
  magazin pe site). „Text sub preț” (`text_sub_pret`, 160 de caractere, escapat): `{pret}` = prețul curent, `{pret*1.5}` (sau
  `{pret x 1.5}`, `{pret×1,5}`) = prețul curent înmulțit, de exemplu „2 bucăți: {pret*1.5}”; gol = fără rând. **„Cardurile
  produselor”** (`carduri_inchise`): deschise (albe, chenar gri) sau închise (card `#161616` pe fundal negru, text alb, ca pe
  pagina Biovitality). **Prețul ofertei** (cu oferta campaniei aleasă, doar cât campania arătată e cea activă, nu la
  previzualizarea adminului; `Campanii::randOfertaCard`, aceeași rotunjire ca în coș, de la prețul de acum al produsului, deci
  la un produs cu o reducere proprie de la prețul redus, mai jos, „Produsele campaniei cu o reducere proprie”): un rând sub
  preț, cu prețul tăiat în roșu (`#c0392b`; `#f87171` pe cardurile închise) și prețul de ofertă îngroșat: „1+1 −50%”: „71.67 lei +
  ~~71.67~~ 35.83 lei” (reducerea 35,835 se rotunjește la 35,84, deci a doua bucată costă 35,83, ca în coș); „Al 3-lea la
  −30%”: „Al 3-lea: ~~71.67~~ 50.17 lei”; „3 la preț de 2”: „3 la preț de 2: ~~215.01~~ 143.34 lei” (N × prețul tăiat, M ×
  prețul); „−10%”: „~~71.67~~ 64.50 lei”; prețul de campanie: „~~71.67~~ 59.99 lei” (doar sub prețul produsului). Un produs
  redus (100 lei redus la 90, −20%): prețul cardului „90.00 lei ~~100.00 lei~~”, apoi rândul ofertei „~~90.00~~ 72.00 lei”. Un
  produs cu **oferte BBD de ales** (`Campanii::randOfertaLot`): cardul și pagina lui nu știu ce lot va alege clientul, deci nici
  prețul de la care pornește oferta în coș (al lotului, dacă e mai mic); rândul are doar eticheta, fără sume: „**−20%** în coș,
  la oferta aleasă” (la prețul de campanie, doar cu un preț sub prețul de acum al produsului). Sume socotite de la prețul fără
  lot ar fi greșite (prea mari) pentru loturile reduse, de aceea nu se arată. Fără ofertă sau campanie inactivă: cardul de
  dinainte. **Pagina produsului** are același rând (`Campanii::ofertaPagina`, cu eticheta ofertei într-o pastilă): sub preț în
  aspectul fără șablon; în aspectul cu șablon, scriptul paginii îl mută după primul element de preț al șablonului (`.pdp-price`,
  `.product-price`, `[data-product-price]`, `.price`, altfel elementul cu textul prețului), altfel sub titlu. Prețul tăiat e
  `<s>`, cel nou `<b>` (scriptul paginii care caută prețul printre `span`/`strong` nu le ia drept prețul produsului).
  **Insigna** produsului din campanie stă, în aspectul cu șablon, chiar deasupra titlului (înaintea primului `<h1>` al
  șablonului; fără `<h1>`, în capul panoului, ca înainte).
  **„Colțurile cardurilor”** (`carduri_drepte`, `campanii/0057`): rotunjite (implicit, aspectul de până
  acum) sau drepte (cardul, cutia pozei și butoanele cu `border-radius: 0`; insigna rămâne rotunjită). Editorul nu are o
  previzualizare a cardurilor (se vede pe pagina campaniei, și ca previzualizare a administratorului). Responsivă: câte încap de minimum 230 px pe desktop, două pe rând sub 600 px.
- **Intrarea pe site** (`Campanii::intercepteaza`, înaintea cache-ului de pagini; deciziile proprietarului din 5 nov: **la
  fiecare intrare din afară**, și când vizitatorul a văzut deja pagina în aceeași sesiune, de exemplu a închis fila și a venit
  iar de pe Google): un om care intră pe site, de pe orice link din afară (Google, un email, o rețea socială) sau fără Referer
  (adresa scrisă de mână, un semn de carte, o aplicație care nu trimite Referer), primește `302` la
  `/campanie/<slug>?inapoi=<calea și parametrii ceruți>` (`Cache-Control: no-store, private`), fără niciun cookie. `inapoi` e verificat ca o cale a acestui site (`/…`, fără `//`, `\`, schemă, gazdă, caractere de
  control, nici `/campanie/…`); orice altceva duce la `/` (nicio redirecționare deschisă). **Nu se trimite niciodată**: altă
  metodă decât GET (POST, HEAD), roboții și previzualizările de linkuri (Googlebot, Bing, AdsBot, rețelele sociale, unelte,
  `HeadlessChrome`, fără User-Agent; `Campanii::eRobot`), o cerere care nu cere `text/html` sau nu e navigarea unui document
  (`Sec-Fetch-Dest`/`Sec-Fetch-Mode`, preîncărcările, AJAX), navigarea din interiorul site-ului (`Referer` de pe același site,
  și `www.`: singurul lucru care oprește trimiterea după prima intrare; un browser sau o extensie care nu trimite Referer nici
  pe clicurile din site ar fi trimis la campanie la fiecare clic, caz rar), un administrator logat, adresele excluse din stratul SEO (`SeoRedirects::eExclusa`: admin, API, `/_andaxi/`, coș, checkout, cont, login,
  plăți și întoarcerile lor, webhook-uri, newsletter, fișiere, `/uploads`, `/assets`, adresele mereu deschise ale tuturor
  pluginurilor, `cai_excluse` din `seo.json`) și cele blocate în `robots.txt`, `/campanie`, `/cont`, `/og`, `/tema`,
  `/sitemap…`, `/feed`, `/review-form`, orice cale cu extensie de fișier, paginile altor pluginuri decât catalogul și blogul
  (cele din `pagini`, ex. `checkout/succes`, `acorduri-gdpr`) și paginile de sistem ale hărții site-ului, linkul de ciornă al
  unui produs (`?draft=`). Fără pagină aleasă sau cu „Arată pagina campaniei la prima intrare” debifată, nu se trimite nimeni
  (insigna și bannerul rămân). Cât se plimbă prin site (clicurile din site), vizitatorul nu e trimis la ea; o mai vede la
  următoarea intrare din afară sau dacă apasă bannerul (mai jos).
- **Fără cookie** (de la a doua decizie din 5 nov): `campanie_vazuta` nu se mai pune și nu se mai citește (unul rămas de la
  versiunea de dinainte nu schimbă nimic); se poate scoate din politica de cookie-uri a site-ului.
- **Produsele campaniei cu o reducere proprie** (decizia proprietarului din 10 nov; de pe 5 nov până atunci, un astfel de produs
  nu se putea alege, ca să nu se cumuleze două reduceri): un produs care are deja o schimbare de preț **se poate alege**, iar
  **reducerile se adună**: oferta campaniei se aplică peste prețul lui redus. Reducerea proprie (`Campanii::motivReducere`):
  prețul redus sau o perioadă de reducere în curs (prețul de pe card sub prețul lui, ca în magazin) și ofertele BBD de ales
  (pluginul „Oferte BBD” pornit); precomanda nu are preț propriu în acest cod, deci nu contează. În editor bifa lui e ca a
  oricărui produs, cu nota „(are deja o reducere: <motiv>; oferta campaniei se adaugă peste ea)”, iar salvarea îl primește.
  Exemplu: 100 lei redus la 90, cu −20%: 72 lei. Prețul de la care pornește oferta e prețul liniei din coș de dinainte de ofertă
  (`CheckoutCalculator::effectiveProductPrice`, cu lotul BBD ales): prețul redus, al perioadei în curs (cel mai mic) sau al
  lotului BBD ales (dacă lotul are un preț mai mic; un lot fără preț propriu are prețul produsului). Un produs redus după
  salvare rămâne în ofertă, de la noul lui preț. Regulile pe tipuri sunt mai jos („Oferta campaniei”).
- **Insigna** (textul, implicit „Campanie”, și două culori): pe produsele alese (lista cu căutare din editor), pe pagina
  produsului (în capul panoului, în ambele aspecte: cu șablon și fără), pe cardurile catalogului (`{{shop_catalog}}`,
  `/magazin`, `/categorie/…`, `{{products_by_template:…}}`; jos în stânga pozei, sus sunt reducerea și ofertele BBD), în grila
  `{{featured_products}}` de pe prima pagină (`HomeSections`), pe cardurile produselor similare de pe pagina produsului (cele
  scrise de server, `ProduseSimilare`, și cele refăcute din JavaScript: datele lor primesc `campanie_insigna`, iar rândul din
  șablonul JavaScript din `views/site/product.php` există doar cât e o campanie activă) și în banda
  `{{product_produse_similare}}` / `{{produse_serviciu}}` (`produse-categorie.php`); pe ultimele trei, ca o etichetă în corpul
  cardului (stilul lor vine din pagină sau din temă). Doar cu catalogul pe site. Pagina de prezentare de rezervă
  (`views/site/home.php`, fără pagina „acasă” în admin) nu o are.
- **Bannerul de sus**: textul, linkul (decizia proprietarului din 5 nov: **fără link scris, cât pagina campaniei e pornită,
  bannerul duce la pagina campaniei**, `/campanie/<slug>?inapoi=<pagina curentă>`, deci butonul „Înapoi” de acolo îl întoarce
  pe vizitator unde era; un link scris în campanie, o cale a site-ului sau `http(s)://…`, are întâietate), fundalul și culoarea textului, fontul
  (al site-ului; DM Sans, Playfair, Rubik, IBM Plex din nucleu, locale; Arial, Georgia, Verdana, al sistemului), mărimea (11–32
  px), lipit sus la derulare (`position: sticky`) sau nu; imediat după `<body>`, pe toate paginile publice (nu pe pagina
  campaniei). Editorul are o **previzualizare** care se schimbă cât scrii (un chenar care se derulează, ca să se vadă și
  „lipit”), plus a insignei. Un antet al site-ului lipit și el sus poate sta peste banner (`z-index` 1040): de verificat cu
  tema site-ului.
- **Oferta campaniei** (secțiunea „Oferta campaniei” din editor; `campanii.oferta_tip`, `oferta_n`, `oferta_m`, `oferta_procent`,
  `campanii_produse.pret_campanie`; `App\Support\OfertaCampanie`): o reducere fără cod, doar pe produsele alese ale campaniei,
  doar cât campania e activă (și cu magazinul pornit). Tipurile:
  - **„Al N-lea la −Y%”** (`al_n`; „1+1 −50%” = N 2, Y 50; eticheta „1+1 −50%”, altfel „Al N-lea la −Y%”);
  - **„N la preț de M”** (`n_la_m`, N > M ≥ 1; de exemplu 3 la preț de 2): cele mai ieftine N−M bucăți din fiecare grupă, gratuite;
  - **„−X%”** (`procent`) pe fiecare linie eligibilă;
  - **„Preț de campanie”** (`pret_fix`): prețul scris lângă fiecare produs în lista din editor, care **înlocuiește** prețul (nu
    se adaugă peste o reducere). La salvare: un preț (lipsă, 0 sau un text dau 422) mai mic decât prețul produsului (egal sau
    peste dă 422, „un preț mai mic decât prețul lui (100.00 lei)”, fiindcă nu s-ar aplica niciodată). Unul care nu e sub
    **prețul de acum** (un preț redus sau o perioadă de reducere în curs; editorul arată prețul de acum lângă câmp) se salvează,
    cu un **avertisment** în editor, „Prețuri de campanie care acum nu schimbă nimic” (produsul, prețul de campanie, prețul
    redus și cel de bază; `Campanii::avertismentPretCampanie`), care nu oprește salvarea: se poate pregăti o campanie pentru
    după o reducere temporară, iar o campanie se poate salva sau opri și după ce un produs a primit o reducere mai mare. În coș
    se aplică doar liniilor al căror preț e mai mare (prețul mai mic câștigă; `OfertaCampanie::eligibila`): A redus la 90 cu
    prețul de campanie 85 plătește 85; un lot BBD de 70 cu prețul de campanie 75 rămâne 70; o reducere pusă după salvare sub
    prețul de campanie (A redus la 80) rămâne 80. O linie cu prețul de campanie lipsă, egal sau mai mare **nu e a ofertei**:
    nicio reducere, nu aduce rândul ofertei în coș și primește cuponul ca orice alt produs (lotul de 70 cu DEMO10: −7,00).
  **Perechile și grupele** (`al_n`, `n_la_m`), deterministe: toate bucățile eligibile din coș (peste linii) se pun în ordinea
  prețului, de la cel mai scump; la preț egal, în ordinea liniilor din coș, apoi a bucăților; se iau câte N la rând, iar în
  fiecare grupă întreagă reducerea merge pe ultimele bucăți (cele mai ieftine ale grupei). Bucățile care nu fac o grupă întreagă
  rămân la preț întreg. **Rotunjirea**, în bani întregi (cenți): reducerea unei bucăți (`al_n`) sau a unei linii (`procent`) =
  prețul × procentul, rotunjit la cent, jumătatea în sus (de exemplu 45,99 la −50% = 23,00); gratuitatea și prețul fix sunt
  exacte. **Eligibile** (`OfertaCampanie::eligibila`): liniile produselor campaniei, și cele cu o reducere proprie (prețul
  redus, o perioadă în curs, lotul BBD ales); la prețul de campanie, doar cele cu un preț mai mare decât el (mai sus).
  **Reducerile se adună**: prețul unei bucăți e cel al liniei de dinainte de ofertă (același cu care se
  socotește linia, o singură dată), deci perechile și grupele se fac după prețurile reduse: „−20%” pe 90 (redus de la 100) =
  72,00, pe 3 × 33,33 = 99,99 → 79,99 (19,998 rotunjit la 20,00); „1+1 −50%” pe A redus de la 100 la 70 și B la preț întreg
  80: perechea (80, 70), reducerea 35,00 pe A (cel mai ieftin după prețul de acum); „3 la preț de 2” pe 100, 90 (redus) și un
  lot BBD de 70: lotul gratuit (70,00).
  **Calculul** (`CheckoutCalculator::buildSummary`): reducerea scade din prețul liniei înaintea TVA-ului, deci linia, prețul
  mediu al bucății, TVA-ul liniei (cu cota ei), subtotalul și totalul sunt cele de după ofertă; linia păstrează prețul și
  totalul de dinainte de ofertă (`campanie_pret_initial`, `campanie_total_inainte`; cele reduse, la o linie cu o reducere
  proprie) și reducerea (`campanie_reducere`), iar sumarul are `campanie_oferta` (textul „<campania>: <eticheta>”, reducerea
  totală, îndemnul, nota cuponului) doar cu cel puțin o bucată eligibilă în coș. **Transportul gratuit și punctele** socotesc
  oferta ca pe un cupon: pragul pe subtotalul de dinainte de ofertă, minus reducerile (oferta, cuponul, punctele) doar cu
  „shipping_include_coupons” (implicit da, deci pe ce se plătește); punctele (folosite și câștigate) pe subtotal minus cupon,
  adică pe prețurile de după ofertă, ca la un cupon. **Cuponul** nu se aplică niciunei linii eligibile pentru ofertă (redusă sau
  rămasă fără pereche; și o linie cu o reducere proprie a unui produs al campaniei e eligibilă, deci nu primește cuponul: se
  adună reducerea proprie și oferta, nu și cuponul; o linie la care prețul de campanie nu schimbă nimic nu e eligibilă și
  primește cuponul): se socotește doar pe produsele din afara campaniei (subtotalul eligibil, ca la un cupon „fără cumulare”),
  iar coșul și checkout-ul spun „Cuponul nu se aplică produselor din oferta campaniei”. Dacă, fără produsele ofertei, cuponul nu
  mai are pe ce să se aplice, e **refuzat** cu mesajul „Cuponul nu se aplică produselor din oferta campaniei, iar în coș nu sunt
  alte produse pe care să se aplice.”
  (`CheckoutCalculator::MESAJ_CUPON_OFERTA`): la aplicare (scos din coș, cu mesajul) și la trimiterea comenzii (comanda nu
  se plasează, clientul e întors în coș cu mesajul), deci nu se atașează comenzii și nu consumă un cupon unic sau o
  folosire din `max_uses_total`. **Îndemnul** „Mai adaugă un produs din
  ofertă ca să primești reducerea” (sub sumar, în coș, coșul plutitor și checkout) cât lipsește o bucată pentru prima grupă
  (cu mai multe lipsă: „Mai adaugă N produse …”). **Afișarea**: pe fiecare linie redusă, prețul de dinainte tăiat și „<eticheta>:
  −X lei”; în sumar, rândul „<campania>: <eticheta> (inclusă în prețuri) −X lei” (în pagina coșului, coșul plutitor,
  checkout, emailurile comenzii, sub produse, o singură dată chiar dacă șablonul are și `{{order_items_html}}`, și
  `{{order_summary_rows}}`, și Admin → Comenzi, cu reducerea pe linie). **Pe comandă** (separat de INSERT,
  ca o comandă fără ofertă să se scrie exact ca înainte): `orders.campanie_id`, `campanie_oferta` (textul, înghețat),
  `campanie_reducere`; pe linii `order_items.campanie_reducere`, `campanie_pret_initial`, `line_total` redus și `unit_price` =
  media la cent. **ERP**: cuponul pleacă azi pe comandă (`discountCupon`, o linie de serviciu la cota dominantă), iar ERP-ul
  ține o singură linie pe produs (două linii pe același produs opresc aprobarea), fără reducere pe linie la primire; de aceea
  oferta nu pleacă ca un cupon, ci în prețul liniei: `pretUnitar` = totalul redus al liniei / cantitate, cu 4 zecimale (cât ține
  ERP-ul), deci factura are prețul plătit și TVA-ul cu cota fiecărui produs; `total` e al comenzii. Pentru cantități sub 100,
  totalul liniei din ERP iese la cent cel al site-ului. Liniile fără ofertă pleacă exact ca înainte. **Admin → Comenzi**: produsele unei
  comenzi cu ofertă **nu se editează** (`POST /admin/orders/{id}/items` răspunde „Comanda are oferta campaniei: produsele nu
  se pot modifica aici. Anulează comanda și plaseaz-o din nou, sau modific-o în ERP.”, iar editorul arată liniile doar de
  citit, cu același text): refacerea liniilor le-ar reprețui fără ofertă. Reducerea comercială și destinația (FANbox, ridicare)
  se schimbă ca la orice comandă; transportul lor recalculat socotește oferta ca în coș (subtotalul de dinainte de ofertă,
  oferta printre reduceri). **Din ERP** (`comanda_modificata`, o comandă schimbată acolo și trimisă înapoi;
  `AdminController::applyErpOrderChange`): liniile primite sunt cele facturate de ERP (prețul și totalul lor), iar `orders.subtotal`
  se reface din ele (suma liniilor; până pe 16 nov rămânea cel de la plasare, deci „Produse” din emailuri și punctele câștigate
  erau ale comenzii vechi). Pe liniile ofertei păstrate, reducerea se reface din ce a rămas: prețul de dinainte de ofertă ×
  cantitatea nouă − totalul nou al liniei (ERP-ul păstrează prețul plătit, media perechii, deci o bucată scoasă scade și
  reducerea: A 100 + B 80 cu 1+1 −50%, B dus în ERP la 2 bucăți de 40 → linia 80, „2 × 80 − 80”); o linie fără nimic sub prețul
  de dinainte iese din ofertă, iar `orders.campanie_reducere` e suma liniilor (NULL la 0; textul ofertei rămâne, informativ). Până
  pe 16 nov coloanele rămâneau cele de la plasare și emailul de expediere arăta „2 × 80,00 · ofertă: −40,00” lângă 80,00 lei, cu
  rândul ofertei −40,00 și „Produse” 140,00 lângă un total de 199,00. Fără ofertă aleasă (implicit) sau fără campanie activă, coșul,
  comanda și ERP-ul sunt octet cu octet cele de dinainte (sumarul coșului nu are nicio cheie nouă).
- **Consecvența sumelor** (verificarea din 16 nov 2026, `tools/dev/test-preturi-comenzi.php`, după o clientă cu „1+1 −50%” care a
  văzut la checkout altă sumă decât în emailul de expediere): după plasare, sursa unică e rândul comenzii (`orders`, `order_items`);
  fiecare suprafață îl citește, nu catalogul. Testul plasează 18 combinații (fiecare tip de ofertă, peste reducerile proprii și
  lotul BBD; cupoanele, și cele fără cumulare, pe produse alese, cu minim de bucăți, unice; punctele; transportul sub și peste
  prag, produsul cu transport gratuit, FANbox, ridicarea; precomanda; ramburs și EuPlătesc) și compară coșul plutitor, pagina
  coșului, checkout-ul, comanda, emailurile „Comandă nouă” și „Comandă expediată” (din Admin și din aprobarea ERP, cu șablonul
  implicit și cu `{{order_totals_html}}`), contul, Admin → Comenzi, payload-ul ERP și suma trimisă la plată. Reparate atunci, pe
  lângă corectura din ERP de mai sus: tabelul totalurilor din emailuri (`{{order_totals_html}}`) are și rândul „Reducere
  comercială” (pusă din Admin după plasare, scăzută din total; fără el Produse − reduceri + transport ≠ Total); coșul plutitor
  socotește pragul transportului gratuit cu referința sumarului cât e oferta în coș (cu `shipping_include_coupons` = 0 spunea „Mai
  adaugă 20 lei” la 230 de lei după ofertă, deși transportul era deja gratuit la 280 înainte de ofertă); fereastra comenzii din
  Admin arată pe o comandă blocată totalul liniei, nu preț × cantitate (după un preț scris în ERP, 4 × 700,00 = 2.800,00 față de
  linia facturată 2.799,99). **De știut**: șablonul implicit „Comandă expediată” are doar produsele (fără transport, reduceri și
  total), iar rândul ofertei „−X lei (inclusă în prețuri)” stă sub ele: clientul vede liniile reduse și încă un −X, fără totalul
  plătit; un șablon cu `{{order_totals_html}}` arată și totalurile. **Din 16 nov 2026** (decizia proprietarului): emailurile
  comenzii trimise din automatizare (expediată, livrată, în procesare, gata de ridicare…) pun totalurile (produse, reduceri,
  puncte, reducere comercială, transport, total, TVA) singure sub produse când șablonul are produsele (`{{order_items_html}}`
  ori `{{order_summary_rows}}`) dar n-are niciunul dintre `{{order_totals_html}}`, `{{order_total}}`, `{{order_summary}}`
  (`OrderMailer`, după blocul produselor); șabloanele care le pun deja rămân cum sunt.
- **Cache-ul paginilor**: cheia primește `|campanie:<id>:<updated_at>` doar cât e o campanie activă (fără ea, cheia e exact
  cea de dinainte); salvarea și ștergerea golesc cache-ul. Un CDN care ține pagini HTML întregi pentru vizitatori le-ar servi
  fără PHP (atunci nici trimiterea, nici bannerul nu se schimbă până expiră copia).
- **Fără campanie activă** (cazul de pe orice site azi): o singură interogare pe cerere (cu pluginul pe site), niciun octet
  schimbat în pagini (comparația cu Bioscem, G-cmp, pe licența „toate”, care îl are pornit).
- **Are nevoie de**: nimic (insigna, de catalog). **Se oprește**: ca pornit (nu începe nimic cu bani). **Oprit**: `/campanie/…`
  404, adminul 403, meniul dispare, nicio trimitere, insignă sau banner; campaniile rămân în bază, la repornire revin.
- **Folosirea recomandată** (proprietarul a acceptat prudența SEO pe 5 nov): pagina campaniei doar pe **perioade scurte** (zile,
  o campanie anume); pentru o promoție lungă, doar bannerul și insignele (debifat „Arată pagina campaniei la prima intrare”).
  Detaliile: [SEO.md](SEO.md), §5b, „Pagina campaniei (interstițial)”. Adminul rămâne doar al administratorului general.

### Cadouri în Checkout (`cadouri_checkout`)

Cerut de proprietar pe 2 decembrie 2026, generic. `App\Support\CadouriCheckout`, `CadouriController`, vederile
`views/site/components/cadouri.php` (cardurile, în coș și în checkout), `views/admin/cadouri.php` și `views/admin/cadou-editor.php`,
migrarea `cadouri_checkout/0087`, testele `tools/dev/test-cadouri.php` (poarta G-cadouri, și în testul de fum pe „toate”) și
`tools/dev/cadouri-browser.cjs`. **Oprit pe orice site**: nu e în niciun pachet și în nicio licență de dezvoltare (`licente_dev`); îl
pune doar CRM-ul în licență (`"cadouri_checkout": "pornit"`). Pentru teste: `tools/dev/php.sh tools/dev/licenta.php magazin
cadouri_checkout=pornit` (sau „toate”, care îl are). **Are nevoie de**: magazin.

- **Conține**: Marketing → **Cadouri** (`/admin/cadouri`, lista cu starea, pragul, conținutul, stocul și previzualizarea cardurilor
  la o valoare a coșului aleasă în pagină, și secțiunea „Texte”; `/admin/cadouri/nou`, `/admin/cadouri/{id}`, editorul; `POST
  /admin/cadouri/salveaza`, `POST /admin/cadouri/{id}/sterge`, `POST /admin/cadouri/texte`, cu jetonul formularului și un rând în
  Jurnal activitate, `cadou_salvat` / `cadou_sters` / `cadouri_texte_salvate`; doar administratorul general); alegerea din coș și din checkout (`POST /cos/cadou`); liniile cadoului pe comandă, în emailuri, în contul
  clientului, în Admin → Comenzi și în ERP. Tabele: `cadouri`, `cadouri_continut` (și `varianta`, `cadouri_checkout/0089`),
  `orders.cadou_*` (și `cadou_varianta`), `order_items.cadou_*`; setările `cadouri_text_*` (textele).
  Previzualizarea din editor și din listă e blocul de pe site în modul `previzualizare`, care e un `<div>` (fără formularul și
  jetonul coșului): în editor stă în formularul cadoului, iar un `<form>` al ei îl închidea înaintea butonului „Salvează cadoul”
  (reparat pe 2 dec; testul verifică formularul butonului și salvează din Chromium).
- **Un cadou** are numele (160), poza (încărcată din editor, intră și în galerie, sau aleasă din galerie; pe site ajunge doar o
  adresă care e în `gallery_images`; fără poză, cardul ia poza primului produs), descrierea scurtă (300), **pragul** (lei), bifa
  „Activ”, o perioadă opțională (de la / până la, ora României, câmpurile `datetime-local`), ordinea și conținutul: cel mult 12 rânduri,
  fiecare **un produs din magazin** (și unul ascuns sau inactiv: se dă doar cadou, nu are nevoie de pagină pe site) sau **un cod din
  ERP** scris de mână, cu numele lui (apare pe comandă și pe factură), fiecare cu cantitatea (1–99) și, opțional, **varianta
  (mărimea)**, mai jos. Un rând gol nu se salvează.
  Refuzuri la salvare (422, formularul rămâne completat): fără nume, fără conținut, pragul negativ, perioada întoarsă, codul cu alte
  caractere decât litere, cifre, `. _ / -` și spații, codul fără nume, poza din afara galeriei, cantitatea în afara 1–99, un produs
  șters, o mărime mai lungă de 40 de caractere sau cu alte caractere decât litere, cifre, spații și `. , _ / + ( ) -`. Ștergerea unui cadou nu atinge comenzile plasate cu el.
- **Mărimile unui cadou** (hotărârea proprietarului din 2 dec: un singur cadou își are mărimile în el; `cadouri_checkout/0089`,
  coloana `cadouri_continut.varianta`): în „Ce conține”, coloana **„Variantă (mărime)”**, o etichetă scurtă („23-26”). Rândurile
  **fără** etichetă intră mereu în cadou (ca înainte); rândurile **cu** etichetă sunt alternative: clientul alege exact o etichetă
  și primește toate rândurile ei (o mărime poate avea mai multe rânduri). Un cadou cu rânduri etichetate cere alegerea mărimii. Se
  oferă **doar mărimile cu stoc** pe toate rândurile lor, socotite împreună cu rândurile fără etichetă (aceeași regulă a stocului:
  ERP-ul, pachetele cu stoc din componente, ce e deja în coș; `CadouriCheckout::cuStoc` dă `variante_stoc`); fără nicio mărime cu
  stoc, cadoul nu apare (ca un cadou fără stoc). Pragul (blocat / deblocat) nu se schimbă. Editorul arată „Mărimi pe site acum”
  (și cele fără stoc), lista „Mărimi cu stoc: …”; conținutul se citește „1 × Șosete demo 23-26 (23-26)”. Cadourile fără etichete
  merg exact ca înainte (și se salvează fără coloana nouă, deci și pe o bază încă nemigrată, unde se citesc fără mărimi).
- **Pragul** (decizia 2): valoarea produselor din coș **cu TVA, după cupon și reduceri, fără transport**: `subtotal − cupon − puncte +
  TVA-ul adăugat` din sumarul coșului (`CadouriCheckout::bazaPrag`; oferta campaniei e deja în prețuri), comparată la bani întregi.
- **Stocul** (hotărârea proprietarului din 2 dec): un cadou cu un produs fără stoc **nu apare deloc** (nici gri, nici „indisponibil”),
  nici în coș, nici în checkout, și e refuzat la alegere și la plasare. Produsul de pe site: stocul din ERP când site-ul e legat de ERP
  (Setări → ERP ANDAXI, stocul pornit) și ERP-ul îl știe — cât cere cadoul plus cât e deja în coș din același produs —, altfel bifa
  „epuizat” a produsului (ca în magazin). **Codul din ERP**: doar stocul din ERP (`ErpStock::availability`, același cache de 60 de
  secunde ca magazinul); fără legătura de stoc, cu ERP-ul care nu răspunde sau nu știe codul, stocul e **necunoscut** și cadoul nu se
  arată. Editorul și lista spun asta pe rând: „în stoc”, „fără stoc — nu se afișează”, „stoc necunoscut — nu se afișează”.
  **Un pachet cu „Stoc din produsele componente”** (pluginul `pachete_produse`) urmează regula pachetului, nu fișa lui: dat cadou, are
  stoc când fiecare produs al lui (disponibilul din ERP după SKU, altfel stocul de pe site, ca la pachet:
  `PacheteProduse::disponibilProduse`) ajunge pentru cât cere cadoul (pachete × cantitatea din pachet) plus cât ia deja coșul din
  același produs; iar un pachet bifat aflat în coș ia din stoc produsele lui (nu pachetul), deci ele se adună la „cât e deja în coș” al
  oricărui produs sau cod din ERP al cadoului. Un pachet fără bifă e un produs ca oricare. Pragul socotește pachetul din coș la prețul
  lui, ca pe orice produs. Pe comandă, linia unui pachet bifat dat cadou își fixează și ea conținutul, iar în ERP pleacă cu
  `cadou: true` și `faraMiscareStoc`, cu produsele lui dedesubt la 0, cu `parinteLinie` și tot cu `cadou: true` (pragul de adaos nu
  le judecă; ERP-ul de la integrarea pachetelor cu cadourile, migrările ERP `20261202120000` și `20261202130000`).
- **În coș** (doar cu pluginul pornit **și** cel puțin un cadou activ, în perioadă, cu stoc; altfel pagina e octet cu octet cea de
  dinainte): **cuponul** („Cod cupon”, Aplică, Elimină cupon, cu notele lui) trece în **„Sumar comandă”** (dreapta, sub bara
  transportului gratuit); în locul lui, sub produse, blocul **„Alege un cadou”**: cardurile, în ordinea lor. Cel deblocat e un buton
  („Alege cadoul”; ales: chenarul verde și „✓ Ales”, „Renunț la cadou” dedesubt); cel blocat e gri, cu **lacătul** peste el,
  „Pentru comenzi de la X lei” și **„Mai adaugă X lei”**. Pe telefon (coloana unică a coșului) cadourile stau **înaintea sumarului**,
  câte unul pe rând, cu ținte de atingere de cel puțin 72 px. Punctele de fidelitate rămân sub produse. Cardul unui cadou cu mărimi
  arată doar numele și poza; clicul deschide **fereastra mărimilor** (un `<dialog>` modal: focusul în ea, Esc și clicul pe fundal
  o închid; pe telefon, foaie jos pe ecran), cu mărimile cu stoc ca butoane radio mari (cel puțin 44 px), „Renunță” și
  „Confirmă”; ales, cardul spune „Cadoul tău · mărimea 23-26”. „Renunță” (cerut pe 3 decembrie 2026) scoate cadoul ales
  (`cadou=0`, fără să ceară mărimea): clientul care nu vrea cadou nu rămâne cu el; „×” doar închide. Textul lui „×” stă într-un
  `<span>`, ca scriptul numărului din coș (layout, linkurile text spre `/cos`) să nu-i adauge „(3)”.
- **În checkout**, compact, în „Rezumat comandă”, sub produse („Cadoul tău”), fără lista cardurilor (prea lungă pe telefon): cu un
  cadou ales, poza, numele, „Mărimea X” și butonul **„Modifică”**; fără cadou ales și cu cel puțin unul deblocat, butonul **„Alege
  cadoul”**; fără niciunul deblocat, doar rândul **„Mai adaugă X lei ca să primești un cadou”** (cea mai mică lipsă până la un prag,
  `CadouriCheckout::lipsaMinima`), fără buton. „Modifică” / „Alege cadoul” deschid fereastra cu doi pași: 1. cadoul (cardurile, cele
  blocate gri, cu lacăt; „Renunț la cadou”), 2. mărimea (doar la un cadou cu mărimi; „Înapoi”, „Confirmă”). Cu JavaScript alegerea
  pleacă fără reîncărcarea paginii (ce s-a scris în formular rămâne); fără el, formularul obișnuit și întoarcerea la `/cos#cadouri`
  sau `/checkout#cadouri`, iar fereastra se deschide din adresă: `/checkout?cadouri=alege` (butoanele sunt linkuri spre ea) și
  `?cadou_marimi=<id>` (mărimile unui cadou, în coș sau în checkout; doar un număr: o listă `?cadou_marimi[]=` nu deschide nimic).
- **Textele** (Marketing → Cadouri → „Texte”, `POST /admin/cadouri/texte`, setările `cadouri_text_*`; gol sau scris exact ca azi =
  textul de azi, `CadouriCheckout::TEXTE`): titlul „Alege un cadou”, subtitlul, mesajul „Ai ales: {cadou}. Primești cadoul în colet,
  la preț 0.” (`{cadou}` = numele cu mărimea), butoanele „Alege cadoul” (și pe cardurile deblocate) și „Modifică”, rândul „Mai
  adaugă {suma} ca să primești un cadou”. Totul e scăpat (`CadouriCheckout::textHtml`); doar valorile locurilor intră, scăpate,
  în `<strong>`.
- **Alegerea** (`POST /cos/cadou`, `cadou` = id-ul sau 0 = renunț, `varianta` = mărimea, `jeton`, `redirect_to` = doar `/cos` sau
  `/checkout`; cu `Accept: application/json` răspunde `{ok, mesaj, ales, html}`): jetonul sesiunii vizitatorului
  (`CadouriCheckout::jeton`, anti-CSRF; lipsă sau greșit = 403), **un singur cadou** (o listă `cadou[]` = refuz), cadoul de arătat acum
  (activ, în perioadă, cu stoc) și deblocat de coșul de acum; la un cadou cu mărimi, o singură mărime (`varianta[]` = refuz), una
  dintre cele cu stoc (fără ea: „Alege mărimea cadoului.”, iar fără JavaScript întoarcerea cu `?cadou_marimi=<id>`); la un cadou fără
  mărimi, `varianta` se ignoră. Altfel 422 cu mesajul. Alegerea stă în sesiunea coșului (`$_SESSION['cart']['cadou']`, id-ul, și
  `['cadou_varianta']`, mărimea), se golește odată cu coșul. **Clientul nu e crezut pe cuvânt**: la fiecare afișare a coșului și a checkout-ului alegerea se verifică din nou și, dacă
  nu mai trece (sub prag, oprit, în afara perioadei, șters, fără stoc, mărimea aleasă fără stoc), se scoate singură cu o notă scurtă
  („Cadoul „X” a fost scos: valoarea produselor din coș a scăzut sub Y lei.” / „Cadoul ales nu mai este disponibil și a fost scos din
  comandă.” / „Cadoul „X” a fost scos: mărimea 23-26 nu mai este pe stoc. Îl poți alege din nou, cu altă mărime.”).
- **La plasare** (`SiteController::checkoutSubmit`, `CadouriCheckout::pentruComanda`) totul se verifică încă o dată pe sumarul final;
  un cadou care nu mai trece oprește comanda și întoarce clientul în coș cu mesajul (nicio comandă, nimic consumat). În tranzacția
  comenzii, după liniile cumpărate, fiecare produs al cadoului devine o linie `order_items` cu **prețul 0** și „**(Cadou)**” la
  capătul numelui (`cadou_id`; `product_id` sau, pentru un cod din ERP, NULL și `cadou_cod_erp`), iar comanda primește `cadou_id` și
  `cadou_nume` (înghețat). Cu o mărime, mărimea se verifică și ea (fără stoc între timp: nicio comandă, înapoi în coș); pe comandă
  intră doar rândurile ei și cele fără etichetă, rândurile mărimii cu „mărimea 23-26” înainte de „(Cadou)” („Șosete demo 27-30
  mărimea 27-30 (Cadou)”), `cadou_nume` = „<cadou>, mărimea 27-30”, `cadou_varianta` = „27-30”. ERP-ul primește aceleași linii, de
  aceeași formă (`cadou: true`, prețul 0, codul fiecărui rând): nu are nevoie de nicio schimbare. Totalurile se socotesc înainte, din sumarul coșului: **subtotalul, cuponul, TVA-ul, transportul, totalul și
  suma de plată** (ramburs, OP, EuPlătesc, Stripe, BT) sunt exact cele ale aceleiași comenzi fără cadou (testul le compară).
- **Unde se vede cadoul**: emailurile comenzii (linia „(Cadou)” la 0,00 lei; TVA-ul din tabelul totalurilor nu socotește liniile de
  cadou); contul clientului (sub numărul comenzii, „Cadou: <nume> (1 × …)”, în toate cele trei aspecte ale paginii); Admin → Comenzi
  (liniile „(Cadou)” la 0 și, în fereastra comenzii, caseta „Cadou ales de client”). Produsele unei comenzi cu cadou **nu se editează**
  din Admin → Comenzi (`orderItemsSave` răspunde `AdminController::MESAJ_CADOU_PRODUSE`; refacerea liniilor ar pierde cadoul), ca la
  oferta campaniei; reducerea comercială și destinația se schimbă ca la orice comandă. Codul ferestrei comenzii pentru cadou se scrie în
  pagină doar când lista are o comandă cu cadou (altfel pagina e cea de dinainte). Din ERP (`comanda_modificata`) liniile de cadou se
  potrivesc separat de cea cumpărată din același produs (cheia `cadou|<cod>`, cu `cadou: true` venit de la ERP).
- **ERP** (`ErpSync::buildLines`): liniile cadoului pleacă cu `sku` = codul din ERP al cadoului sau SKU-ul produsului, `pretUnitar` 0,
  „(Cadou)” în `denumire` și **`cadou: true`**; celelalte linii exact ca înainte (fără cheia `cadou`), `total` e al comenzii. ERP-ul
  (de la commit-ul „Comenzi site: cadoul ales de client pe site”, migrarea ERP `20261202120000_cadou_comanda_site`) le ține pe comandă
  și pe factură cu semnul de cadou, le rezervă și le descarcă din stoc la cost, nu le judecă la pragul de adaos, le lasă lângă linia
  cumpărată din același produs și în BI le ține costul, fără bucăți. Un ERP mai vechi ignoră cheia: linia ajunge ca o linie la prețul
  0 (pragul de adaos, pornit, ar opri-o; două linii din același produs ar opri aprobarea), deci **ERP-ul se actualizează înaintea
  pornirii pluginului** pe un site legat de ERP.
- **Vânzările numărate** nu iau liniile de cadou (`CadouriCheckout::faraLiniiCadou`, doar pe o bază la zi cu migrările): „cele mai
  vândute” din magazin și din newslettere, declanșatorul „a cumpărat” al automatizărilor, evenimentul GA4 `purchase` de pe pagina de
  mulțumire. Tot așa, un produs dat cadou nu schimbă comanda plătită: nu-i dă transport gratuit (`comandaAreTransportGratuit`), nu o
  pune în așteptare ca precomandă și nu intră în cantitatea precomandată (`Precomanda`), nu aduce bonusul de puncte al categoriei
  (`LoyaltyService`).
- **Se oprește**: nimic nou: blocul dispare din coș și din checkout (pagina de dinainte), alegerea rămasă în sesiune se scoate, iar o
  comandă plasată nu mai primește cadou; adminul rămâne, comenzile plasate își păstrează liniile. **Oprit**: la fel, plus `POST
  /cos/cadou` 404, adminul 403, meniul dispare; cadourile rămân în bază.
- **Fără niciun cadou de arătat** (cazul de pe orice site cu pluginul pornit și fără cadouri): o interogare pe afișarea coșului și a
  checkout-ului, niciun octet schimbat (testul compară coșul și checkout-ul cu pluginul pornit, fără cadouri, cu cele cu pluginul oprit;
  G-cmp pe „toate”).
- **De confirmat cu contabilul**: cum se trece un cadou dat la vânzare (protocol sau reclamă, TVA-ul pentru bunurile date gratuit);
  site-ul și ERP-ul fac factura cu linia la 0 și descarcă stocul la cost.

### Pachete de produse (`pachete_produse`)

Din Biovitality (`90afd46`, `83067d3`, `afc6fd7`, `7391226`; „ultimul commit revizuit” `d95598e`). `App\Support\PacheteProduse`,
`PacheteProduseController`, `PacheteProduseAdminController` (din 2 dec 2026), migrările `pachete_produse/0055` și `0088`. Pe Biovitality (`licente_dev.biovitality`, deci și licența copiei de
verificare) și pe „toate”; pe niciun alt site și în niciun pachet de abonament (îl pune CRM-ul în licență doar unui site care
vinde pachete).

- **Un pachet e un produs ca oricare altul**: prețul (cu reducerea și perioadele ei), TVA-ul, stocul (și cel din ERP), greutatea,
  transportul gratuit, cuponul, punctele, linia comenzii și ce pleacă în ERP sunt ale lui, deci coșul, checkout-ul, comanda și
  ERP-ul îl socotesc exact ca pe orice produs (ca în codul Biovitality, nu se desface în componente; excepția, doar cu bifa
  „Stoc din produsele componente”, mai jos). În plus știe din ce produse
  ale magazinului e făcut: `products.bundle_items_json`, `[{"id": <produs>, "qty": "<cantitatea, text>", "desc": "<descrierea
  proprie>"}]`, în ordinea din editor, cel mult 12, fiecare produs o dată.
- **Adminul** (din 2 dec 2026, hotărârea proprietarului; `PacheteProduseAdminController`, `views/admin/pachete-produse.php`,
  `views/admin/pachete-editor.php`, `public/assets/js/admin/pachete.js`): Produse → **„Pachete produse”** (`/admin/products/pachete`,
  `rute_admin` ale pluginului, deci și rolul magazin), lista tuturor pachetelor (orice produs neșters cu conținut, și cele de dinainte):
  poza, numele (spre editor) cu adresa, prețul și prețul redus de azi (o perioadă care cuprinde ziua, altfel prețul redus), stocul (al
  lui, „din ERP” sau „din componente”), câte produse conține, starea (activ, ascuns din catalog, fără stoc), SKU-ul; căutarea după
  nume sau SKU (fără diacritice), „+ Pachet nou”, „Editează” și „Șterge” (`POST /admin/products/{id}/delete`, aceeași ștergere ca a
  unui produs: în „Coș produse”, de unde se restaurează). **Editorul pachetului** (`/admin/products/pachete/nou`,
  `/admin/products/pachete/{id}`), independent de șablon: numele, slug-ul, categoria, șablonul paginii (la un pachet nou ales singur:
  șablonul activ cu sloturi `{{bundle_item_…}}` folosit de cele mai multe pachete, altfel primul cu sloturi, altfel cel implicit),
  activ și „Ascuns din lista magazinului”; conținutul (produsele magazinului căutate după nume sau SKU, și cele ascunse din catalog
  sau inactive, marcate; cantitatea, descrierea proprie, ↑ ↓, ✕, cel mult 12, fiecare o dată — regulile de dinainte); prețul,
  prețul redus și perioadele lui, TVA-ul și „TVA în preț”; SKU-ul (codul pachetului în ERP), stocul (din ERP, doar citit), greutatea,
  „Fără stoc” și bifa **„Stoc din produsele componente”** (mai jos); imaginea și galeria (din Galerie sau încărcate pe loc); descrierea
  scurtă și cea lungă; titlul și descrierea pentru Google (panoul SEO comun). Formularul pleacă pe rutele produsului (`POST
  /admin/products`, `POST /admin/products/{id}/update`), cu `pachet_editor=1`, deci salvarea e chiar a produsului (coșul, cupoanele,
  punctele, comenzile și ERP-ul îl tratează ca înainte); după salvare omul se întoarce în editorul pachetului
  (`AdminController::adresaDupaProdus`). Câmpurile produsului pe care editorul nu le arată (marca, etichetele, punctele forte,
  insignele, bulina reducerii, produsele similare, câmpurile suplimentare, categoriile în plus, ofertele BBD, precomanda, nota de sub
  coș, canonicalul și poza SEO) pleacă ascunse, cu valoarea din bază; cele scrise doar când vin în formular (EAN, poziția în liste,
  transportul gratuit, avertismentul, robots/og) lipsesc, deci rămân. **Pachetele stau doar acolo**: lista Produse (și numărul ei, și
  „N Produse” de pe Acasă, unde pachetele au „N Pachete”, spre lista lor) nu le mai arată; produsele similare, sugestiile de mărci și
  etichete din editorul produsului le păstrează. `GET /admin/products/{id}/edit` (nouă, a catalogului) duce un pachet în editorul lui
  și orice alt produs în lista Produse, cu editorul deschis (`#editeaza-<id>`); un `#editeaza-<id>` spre un pachet (căutarea din
  admin, SEO, Oferte BBD) duce tot acolo, iar căutarea din admin trimite pachetele direct în editorul lor. În editorul produsului,
  caseta „Conținutul pachetului” a plecat (formularul nu mai trimite `bundle_items_json`, deci o salvare de acolo nu atinge
  conținutul); în locul ei, la un produs salvat, „Transformă în pachet” (editorul pachetelor pe același produs: îl face pachet când
  i se pune conținutul; golit, redevine produs obișnuit, înapoi în Produse). Fără plugin, nimic din toate acestea: meniul, lista
  Produse (cu pachetele în ea, ca produse) și editorul produsului sunt cele de dinainte.
- **Conține, pe site**: în șablonul produsului, sloturile
  `{{bundle_item_N_name}}`, `_desc` (descrierea proprie, altfel descrierea scurtă a produsului), `_qty`, `_url`, `_image_url`,
  `_image` (un `<img>` gata făcut; restul se escapează) pentru N = 1…12 și `{{bundle_items_count}}`: numele, poza și descrierea se
  citesc din produsul ales la fiecare afișare, un produs șters e sărit, sloturile necompletate ies goale. **„Ce conține pachetul”**
  (`PacheteProduse::sectiuneContinut`): pe pagina unui pachet al cărui șablon NU folosește sloturile (aspectul implicit al paginii
  de produs, sub butonul de coș, sau un șablon fără `{{bundle_item_…}}`, după el), o secțiune cu produsele lui, în ordine: poza,
  numele cu linkul spre pagina lui (un produs inactiv fără link), cantitatea („Cantitate: …”) și descrierea proprie din pachet,
  dacă e scrisă (fără ea, nimic: descrierea scurtă a produsului rămâne doar pentru sloturi), cu stilurile din
  `pachete-produse.css`, încărcate doar atunci. Cu un șablon cu sloturi nu se schimbă nimic. **`{{product_bundles_section}}`**
  (constructorul de șabloane, „Coduri generale produse”, cardul „Pachete din care face parte produsul”, doar cu pluginul): pe pagina
  unui produs, secțiunea „Face parte din pachetele:” cu cardul produselor similare (`ProduseSimilare::cardHtml`: poza, numele,
  prețul cu cel vechi tăiat, linkul, „Adaugă în coș”) pentru fiecare pachet activ care îl conține și se poate cumpăra acum (stocul
  după bifa lui, mai jos, ori al lui / din ERP), de la cel mai ieftin (prețul de azi), cel mult 6; plus `{{product_bundles_count}}`
  și `{{product_bundle_N_name|url|image_url|price}}` pentru N = 1…6. Fără pachete (sau fără plugin) codurile ies goale și foaia de
  stil nu se încarcă; pachetele se citesc doar dacă șablonul are un astfel de cod. În coș (pagina coșului și
  coșul flotant), pe linia unui produs care intră în pachete, caseta „Face parte dintr-un pachet” / „Face parte din N pachete”:
  fiecare pachet activ, cu stoc și care nu e deja în coș, de la cel mai ieftin (prețul redus, altfel prețul), cu poza, „Vezi
  pachetul” și „Schimbă în pachet” (`POST /cos/schimba-pachet`, formularul coșului, butonul cu „cheie:idPachet”; `POST
  /api/cart/swap-bundle`, JSON, pentru coșul flotant): produsul iese din coș și intră pachetul, o bucată, după ce perechea e
  verificată în bază (pachetul activ chiar conține produsul: altfel 422) și pachetul ca la „Adaugă în coș” (găsit, nu epuizat, în
  limita stocului din ERP; altfel 404/409, cu mesajele codului Biovitality). Stilurile casetei stau în
  `public/assets/css/pachete-produse.css` (regulile din `app.css` al codului Biovitality), încărcată doar când un produs din coș
  are pachete (pagina coșului o pune înaintea listei, coșul flotant o cere din răspunsul lui, `pachete_css`); `bundle_hints` apare
  în liniile sumarului și ale coșului flotant doar unde sunt propuneri. Cu niciun pachet pe site (azi pe orice site în afară de
  Biovitality), paginile, coșul și răspunsurile lui sunt octet cu octet cele de dinainte (G-cmp).
- **Recenziile la pachete** (3 dec 2026; `App\Support\RecenziiPachete`, la „Recenzii produse” mai sus): în lista pachetelor,
  secțiunea „Recenzii la pachete” cu bifa „Recenziile se pot da și la pachete” (bifată implicit), cu câte recenzii aprobate au acum
  pachetele; `POST /admin/products/pachete/recenzii` (jetonul formularului, un rând `pachete_recenzii_salvat` în Jurnal activitate,
  cache-ul paginilor golit). Fără pluginul `recenzii` pe site, în locul bifei o notă, iar salvarea e refuzată. Fără acest plugin
  bifa nu contează: pachetele sunt produse obișnuite, cu recenziile lor.
- **Paginile cu pachete** (`/pachete` la Biovitality): pagini din Conținut → Pagini cu `{{products_by_template:…}}` (al catalogului,
  WP-19), în cardurile catalogului.
- **„Stoc din produsele componente”** (bifa din editorul pachetului, oprită implicit; `products.bundle_stock_from_components`,
  migrarea `pachete_produse/0088`): oprită, stocul pachetului e cel de azi (al lui sau cel din ERP după SKU-ul lui). Pornită, pachetul
  are câte se pot face acum: min peste produsele lui din floor(disponibilul produsului / cantitatea lui în pachet) — disponibilul din
  ERP când produsul e legat prin SKU (și ERP-ul îl știe), altfel stocul de pe site (0 la „Fără stoc”, șters sau inactiv); cantitatea
  scrisă ca text („2 cutii”) se citește ca număr (fără număr, 1). Un singur loc: `ErpStock::applyToProducts` îl pune după ERP
  (`PacheteProduse::stocDinComponente`), deci se aplică peste tot unde se citește stocul: pagina produsului (plafonul cantității),
  cardurile, „Adaugă în coș”, plafonul din coș, „Schimbă în pachet” (și propunerile din coș), checkout-ul și verificarea de la
  plasare; plafonul se aplică pachetului ca unui produs cu stoc din ERP (`stock_from_erp`). La plasarea comenzii, conținutul fiecărui
  pachet bifat se fixează pe linia lui (`order_items.bundle_components_json`: id, SKU, nume, cantitatea pe un pachet; și după ce
  adminul rescrie liniile comenzii), iar în ERP (`ErpSync::buildLines` → `PacheteProduse::liniiErp`) pleacă linia pachetului ca până
  acum (prețul și SKU-ul lui, o linie pe factură) cu `faraMiscareStoc: true`, iar imediat sub ea produsele lui, „conținut pachet”:
  SKU-ul, numele, cantitatea totală (pe pachet × pachete), prețul 0, cota lor de TVA și `parinteLinie` = numărul liniei pachetului
  (1, 2, …). În ERP (ANDAXI-ERP, `comenzi-site/pachete.ts`) pachetul nu rezervă și nu scoate marfă, produsele lui ies din stoc la
  cost, chiar sub linia pachetului pe factură („(din pachetul …)”), pragul de adaos judecă pachetul cu costul lor, iar BI-ul îi pune
  pachetului costul lor. **ERP-ul se actualizează înaintea magazinului**: un ERP mai vechi n-ar ști cheile și ar scoate din stoc și
  pachetul. Fără bifă (orice pachet de azi) payload-ul e octet cu octet cel de dinainte. Cu pluginul `cadouri_checkout`: un pachet
  bifat poate fi dat cadou (stocul lui după produsele lui, liniile lui în ERP cu `cadou: true`; „Cadouri în Checkout”, „Stocul”), iar
  produsele pachetelor bifate din coș contează la stocul cadourilor.
- **Are nevoie de**: magazin. **Se oprește**: ca pornit (nu începe nimic cu bani; „Schimbă în pachet” e refuzat oricum cât magazinul
  se oprește, „Momentan nu se mai pot plasa comenzi online.”). **Oprit**: nicio casetă în coș, nicio pagină „Pachete produse” (403) și nicio intrare în meniu, adresele de
  schimbare 404, sloturile și codurile șablonului ies goale, nicio secțiune „Ce conține pachetul”, bifa stocului ignorată; produsele-pachet rămân produse obișnuite (se vând, cu prețul lor), conținutul lor rămâne în
  bază, neatins la salvarea produsului.
- **Dovada**: `tools/dev/test-pachete-admin.php` (adminul, pagina „Ce conține pachetul”, `{{product_bundles_section}}`, stocul din
  produsele componente cu ERP-ul simulat, comanda și payload-ul ERP, recenziile la pachete, pluginul oprit; baza pusă la loc); `tools/dev/test-calcule-bv.php` (în G-calc) față de codul Biovitality la `d95598e`, pe o bază făcută ca a lui, cu
  pachete inventate: calculele coșurilor cu pachete (și pachetele propuse pe linii), pagina pachetului, cardurile, caseta din coș,
  coșul flotant și „Schimbă în pachet”, și în Chromium; pe copia de verificare, `compara-calcule.php --profil=biovitality`.

### Fișiere în cloud (`fisiere_cloud`)

Din Biovitality (`f5486ee` … `f9b4d78`, 26–31 august; „ultimul commit revizuit” `d95598e`), portat pe 6 noiembrie, după adoptarea
biovitality.ro (pe codul comun, adresele lui dădeau „Modulul nu este inclus în abonament” sau 404). `App\Support\BunnyStorage`,
`FileLocks`, `FileVersions`, `FolderPasswords`, `AppTokens` (copiate cum sunt, fără `ensureSchema`), `App\Support\FisiereCloud`,
`FisiereCloudController` (metodele `bunny*` ale lui `AdminController` din Biovitality), `DesktopApiController` (neschimbat), migrarea
`fisiere_cloud/0059`, stilurile în `public/assets/css/fisiere-cloud.css` (regulile `bunny-*` ale `app.css` din Biovitality, încărcate
doar pe paginile lui). Pe Biovitality (`licente_dev.biovitality`, deci și licența copiei de verificare) și pe „toate”; în niciun pachet
de abonament (`client`: îl pune CRM-ul în licență doar unui site care îl folosește).

- **Conținut → bunny.net** (`/admin/bunny`): folderele și fișierele zonei de storage bunny.net (Storage Zone; adresa publică din Pull
  Zone), căutarea în folder, folder nou (marcajul ascuns `.bunny-folder`: Bunny n-are „mkdir”), urcarea (numele curățat de diacritice
  și spații, un nume luat primește „-1”), ștergerea și redenumirea (fișier sau folder: Bunny n-are redenumire, deci copiere +
  ștergere; un folder cu peste 400 de elemente se refuză; dacă ceva pică la mijloc, originalul rămâne neatins), trimiterea pozelor și
  clipurilor în Galerie (cu adresa de pe CDN). **Preluarea pentru editare**: lacătul pe fișier (cine, de când, nota), expiră după
  `bunny_lock_expire_hours` (24); doar cel care l-a preluat salvează versiunea nouă, iar copia de dinainte merge în `_versiuni/<cale>/
  <AAAALLZZ-HHMMSS>-<nume>` (se păstrează `bunny_versions_keep`, 10); arhiva `_versiuni` nu se redenumește, nu se șterge și nu se
  scrie nimic în ea de aici (nici din aplicație: o scrie doar codul care face copiile);
  Administratorul General eliberează forțat (scris în Jurnal activitate). Descărcarea trece prin server, cu cheia zonei (nu prin
  adresa publică). **Folderele cu parolă**: parola (`password_hash`, cel puțin 6 caractere, indiciu opțional) apără tot ce e înăuntru,
  oricât de adânc, și copiile lui din `_versiuni` (câștigă folderul cel mai adânc; de aceea parola unui subfolder o pune doar cine are
  deschise folderele de deasupra; căile se compară fără litere mari); deschiderea ține o oră de la ultima folosire, legată de sesiune
  (browserul) sau de cheia de aplicație; 5 parole greșite = 5 minute de pauză, numărate pe administrator și protecție (oricâte
  sesiuni sau chei ar avea; cheia e id-ul protecției, deci nici o redenumire nu șterge numărătoarea); schimbarea parolei închide folderul pentru toți; o parolă se pune doar pe un folder și se schimbă sau se scoate
  doar cu cea veche, verificată prin aceeași frână (Administratorul General poate fără ea, scris în jurnal); redenumirea mută parola
  după folder, literă cu literă (exact calea mutată), ștergerea o șterge (un folder cu un subfolder cu parolă închis nu se șterge
  și nu se redenumește; aici literele mari nu contează, ca să refuze mai mult). Dacă folderul a primit o parolă între afișare și
  trimiterea formularului „Pune parolă”, cererea se refuză (nu scrie peste ea). Într-un folder cu parolă nu se arată
  adresele publice și miniaturile de pe CDN, iar în Galerie nu pleacă nimic (nici deschis). Dacă lista folderelor cu parolă nu se poate
  citi, totul e închis. E o barieră între colegi: fișierul din bunny.net rămâne necriptat, iar adresa lui publică merge pentru cine o
  știe.
- **Aplicația de desktop** (`/admin/bunny/app`): fiecare administrator își face chei (`bvd_` + 48 hex, arătate o singură dată; în bază
  rămâne doar amprenta sha256), câte una pe calculator (cel mult 10 active), și le retrage; Administratorul General le vede și le
  retrage și pe ale celorlalți (un calculator pierdut); butonul de descărcare a programului din zonă
  (`bunny_app_download_path`). **API-ul aplicației Windows** (`/api/desktop/*`: ping, files, locks, download, checkout, upload,
  release, release-all, upload-new, rename, folders, delete, folders/unlock, folders/lock; `Authorization: Bearer` sau `X-App-Token`,
  fără sesiune; drepturile adminului care a făcut cheia, `Auth::canAccessPath('/admin/bunny')`): adresele, codurile de stare (200, 401,
  403, 409, 413, 422, 423, 502, 503), antetele și cheile JSON sunt exact ale codului Biovitality, deci aplicația instalată
  (`desktop/BiovitalityFiles` din repo-ul Biovitality) merge neschimbată. Garda căilor: orice cale trece prin
  `BunnyStorage::normalizePath` (fără `..`, `.`, segmente goale, `\`), deci nu iese din zonă.
- **Setări → bunny.net** (`/admin/settings/bunny`, doar administratorul general): zona, parola ei (păstrată când rândul e lăsat gol,
  arătată doar cu ultimele 4 caractere), regiunea, adresa CDN, dosarul de bază, „Testează conexiunea”, „Detectează zonele din cont”
  (cu cheia API a contului; parolele zonelor găsite rămân 15 minute în sesiune, pe server, iar formularul trimite doar numărul zonei), ținta încărcărilor din admin (`bunny_upload_target`: „În bunny.net (CDN)” trimite pozele urcate din
  Galerie, produse, blog direct în zonă, `galerie/<secțiune>`; dacă Bunny nu răspunde, rămân pe server), orele lacătului, versiunile
  păstrate, locul programului. Setările stau în `settings` (`bunny_*`; fără valori implicite în `Settings::DEFAULTS`: rezervele din cod
  sunt cele ale codului Biovitality, iar pe Biovitality înghețarea le-a scris la adoptare).
- **Rolul „Cloud user”** (`Auth::ROLE_CLOUD` = `utilizator_cloud`): doar `/admin/bunny` (fișierele, aplicația de desktop), ajunge acolo
  după logare. Cele patru roluri ale Bioscem au și ele `/admin/bunny`, iar „Administrator magazin” și `/admin/competition`, ca în
  codul Biovitality. Rolul e cunoscut pe orice site (altfel `Auth::normalizeRole` l-ar face Administrator General); în Administratori se
  oferă doar cu pluginul pe site, iar un cont care îl are îl păstrează la salvare (câmp ascuns). **De știut:** migrarea de date
  `nucleu/0020` (rolurile adminilor, din WP-03) știe doar cele patru roluri, deci la adoptarea Biovitality (5 noiembrie) orice cont
  „Cloud user” a devenit Administrator General în bază (`role` și `roles_json` rescrise). Lista ei de roluri stă doar în 0020, care e
  publicată și aplicată (o schimbare ar da codul 12 pe fiecare site) și nu mai rulează pe nicio bază pe care a rulat; în rest, codul
  (`Auth::roles`, și rezerva `Auth::ensureSchema`) știe rolul, deci nimic nu-l mai rescrie. **Rolul Cloud user după adoptare**: îl pune
  la loc `scripts/restaureaza-roluri-cloud.php` (prin `bin/platforma`, ca celelalte scripturi), din copia de dinainte
  (`--copie=<…>/copii/<data>/baza-inainte.sql.gz`): citește din ea doar rândurile din `admins` (trecute rând cu rând, fără s-o
  încarce), arată „email: acum <roluri> → <roluri vechi>”, iar cu `--aplica` scrie, într-o tranzacție, role și roles_json de atunci
  doar conturilor pe care 0020 le-a lăsat cum le-a lăsat (cele schimbate de mână după adoptare și cele șterse doar se arată) și retrage
  cheile de aplicație ale acestor conturi făcute după 5 noiembrie, 20:00 (`--din=`); fără hash-uri de parolă în ieșire, un rând în
  Jurnal activitate. Sesiunile deja deschise țin rolul de la logare: după el, oamenii se deloghează și se loghează din nou.
- **CSRF** (în plus față de codul Biovitality, care se baza doar pe cookie-ul `SameSite=Lax`): fiecare POST din admin cere jetonul
  formularului (`App\Support\AdminCsrf`); fără el, nimic nu se face („Sesiunea formularului a expirat…”). O cerere mai mare decât
  `post_max_size` (PHP îi aruncă tot corpul, cu jeton cu tot) primește „Fișierul e prea mare”; din browser, ca în aplicație, cel mult
  64 MB pe fișier. API-ul aplicației nu are sesiune, deci nici cookie: cheia din antet e singura dovadă.
- **Ce s-a strâns după revizia de securitate** (6 noiembrie, înainte de pornire): copiile din `_versiuni` păzite de parola
  originalului și ascunse din listă cât folderul e închis (browser, aplicație, Galerie); căile cu alte litere mari (`Contracte/…`)
  păzite la fel; parola unui subfolder doar cu folderele de deasupra deschise, doar pe foldere; parola actuală (schimbare, scoatere)
  prin frâna deblocării; frâna pe administrator și folder, cu o scriere atomică înaintea verificării (10 cereri trimise deodată primesc
  tot cel mult 5 verificări; numărătoarea ține de protecție, nu de cale); redenumirea unui folder cu un subfolder cu parolă închis se
  refuză ca ștergerea, iar protecțiile se mută doar pe calea mutată exact (altfel `a` → `b` lua protecția lui `A/secret`); Galeria verifică fiecare cale bifată și refuză tot ce e într-un folder cu parolă; ștergerea unui folder cu
  un subfolder cu parolă închis se refuză; fără adrese CDN și miniaturi într-un folder cu parolă; nimic scris de mână în `_versiuni`;
  parolele care nu se pot citi închid tot (în aplicație 503, în browser „Nu pot verifica acum parolele folderelor”); textele din
  `confirm()` (numele folderului, emailul din lacăt, numele partenerului la `concurenta`) ca JSON, nu ca șir care se poate închide;
  limita de 64 MB și mesajul la `post_max_size`; parolele zonelor detectate nu mai ajung în pagină; cel mult 10 chei active pe
  administrator, iar Administratorul General le retrage pe ale oricui; încărcările din admin nu merg într-un folder de galerie cu
  parolă (rămân pe server). **API-ul aplicației**: aceleași adrese și forme de răspuns; se schimbă doar cererile refuzate acum pe drept,
  cu coduri pe care aplicația le știe deja: 423 `folder_locked` (o copie din `_versiuni` a unui folder închis, ștergerea sau
  redenumirea unui folder cu un subfolder închis), 409 `archive` (scrieri în `_versiuni`), 503 (parolele nu se pot citi), iar pauza după greșeli ține pentru toate
  cheile aceluiași administrator. **Rămâne, de știut**: un fișier HTML sau SVG urcat în zonă se deschide de pe adresa CDN ca pagină, cu
  scripturile lui (pe domeniul CDN-ului, nu al site-ului, deci fără sesiunea adminului); fișierele de lucru nu se filtrează după tip,
  iar dacă trebuie, din bunny.net (Pull Zone → Edge Rules: `Content-Disposition: attachment` pentru `.html`, `.htm`, `.svg`). Tot
  neschimbate: un id de administrator refolosit după ștergerea contului (lacătele și cheile se leagă de id) și fereastra dintre
  verificarea și mutarea de la redenumirea unui folder.
- **Se oprește**: ca pornit (nu e nimic cu bani; fișierele în lucru se pot termina). **Oprit**: paginile dau „Modulul nu este inclus în
  abonament”, meniul și butonul din Galerie dispar, `/api/desktop/*` răspunde cu JSON-ul 404 al gărzii (cu `error`, pe care aplicația
  îl arată), încărcările din admin rămân pe server; tabelele, setările și fișierele din zonă rămân neatinse.
- **Schema**: `fisiere_cloud/0059`, adoptivă (definițiile codului Biovitality, `bv.sql`): pe biovitality.ro tabelele există cu
  rânduri și migrarea le găsește („detectata”, 0 operații). Pe copia de verificare: doar structura, bunny.net oprit și fără chei
  (regulile Bioscem 22, `tools/verificare/reguli/bioscem.php`).
- **Dovada**: `tools/dev/test-fisiere-cloud.php` (în testul de fum, pe „toate”), față de codul Biovitality la `d95598e`, pe două baze
  făcute ca a lui și câte o zonă bunny.net falsă (`tools/dev/lib/bunny-fals.php`): A adoptarea (cele cinci tabele, rândurile și
  setările `bunny_*` neschimbate de migrări); B aceleași 90 de cereri ale aplicației pe ambele coduri (fiecare adresă, Bearer și
  X-App-Token, JSON și multipart, parola de folder cu frâna, lacătele, versiunile, redenumirile, integrarea oprită): același cod,
  același Content-Type, același JSON octet cu octet (momentele înlocuite), același fișier descărcat, apoi aceleași fișiere în zonă,
  aceleași rânduri în tabele și în jurnal, aceleași cereri spre Bunny (singura cerere cu alt răspuns, declarată: ștergerea unui folder
  cu un subfolder cu parolă închis, 409 → 423; pauza după greșeli e pe administrator, nu pe cheie); C doar pe codul comun: pluginul
  oprit, CSRF, „Cloud user”; D revizia de securitate, punct cu punct; plus, în A, scriptul de roluri pe o copie făcută ca la adoptare.

### Analiza prețurilor concurenței (`concurenta`)

Din Biovitality (`649c837`, `7ee1a86`, `729d6fa`, `ea927aa`, 20 august – 4 septembrie; „ultimul commit revizuit” `d95598e`), portat pe
6 noiembrie, după `fisiere_cloud`. `ConcurentaController` (metodele `competition*` ale lui `AdminController` din Biovitality), vederea
`views/admin/competition.php` (stilurile și scripturile ei, în pagină, ca în codul Biovitality), migrarea `concurenta/0060`. Prețul
nostru vine din `AdminController::pretulProdusului` (aceeași regulă ca lista produselor: prețul redus și perioadele lui). Pe Biovitality
(`licente_dev.biovitality`) și pe „toate”; în niciun pachet de abonament (`client`).

- **Produse → Analiza competiție** (`/admin/competition`; administratorul general și „Administrator magazin”, ca în codul Biovitality):
  partenerii (concurenții) ca o bandă de carduri (numele, site-ul, o perioadă implicită de campanie, activ sau nu, ordinea; editare,
  ștergere cu tot cu prețurile lui), iar în tabel câte o pereche de coloane pentru fiecare partener activ: prețul lui și diferența
  față de prețul nostru (RON și %, mai ieftin / mai scump). Prețul care contează la partener e cel de campanie dacă e bifată la acel
  produs, completată și perioada ei (sau, fără ea, perioada implicită a partenerului) acoperă ziua de azi; altfel prețul normal. Plus,
  pe celulă: „Out of stock”, „Doar în magazin” (nu e pe site-ul lui, dar e în magazinul fizic), linkul produsului. Fiecare câmp se
  salvează singur (`POST /admin/competition/cell`, JSON: câmpul, valoarea curățată: sumele cu virgulă sau punct, un preț 0 = „neaflat”,
  datele ISO, linkul cu `https://` pus dacă lipsește); „Salvează tot” (fără JavaScript) scrie tot formularul într-o tranzacție.
  „Golește tabelul” șterge toate prețurile (partenerii rămân). **Exportul Excel** (`GET /admin/competition/export`): foaia „Comparație
  prețuri” (produsele, prețul nostru și, pe fiecare partener activ, prețul, diferența, campania, perioada, stocul, linkul) și foaia
  „Parteneri”.
- **Reparat față de codul Biovitality**: bifa „Doar în magazin” se citea din bază, dar nu ajungea în celulă (`competitionPricesMap`),
  deci după reîncărcare apărea mereu goală, „Salvează tot” o scria înapoi 0, iar exportul arăta „Disponibil”; acum se vede, se păstrează
  și apare în export.
- **CSRF** (în plus față de codul Biovitality): fiecare POST cere jetonul formularului (`_csrf`; la celule antetul `X-CSRF-Token`, trimis de
  scriptul tabelului; fără el celula răspunde 403 JSON). Numele coloanei scrise de o celulă vine doar din lista fixă a câmpurilor; restul
  SQL-ului e cu parametri.
- **Are nevoie de**: catalog (produsele). **Se oprește**: ca pornit. **Oprit**: pagina dă „Modulul nu este inclus în abonament”, intrarea
  din meniu dispare; partenerii și prețurile rămân în bază.
- **Schema**: `concurenta/0060`, adoptivă (definițiile codului Biovitality, cu coloanele adăugate de ALTER-urile lui): pe biovitality.ro
  „detectata”, 0 operații. Pe copia de verificare: copiate cum sunt (regulile Bioscem 23).
- **Dovada**: `tools/dev/test-concurenta.php` (în testul de fum, pe „toate”), față de codul Biovitality la `d95598e`, pe două baze făcute
  ca a lui: A adoptarea; B aceeași parte a paginii sub antet (cardurile, tabelul, prețurile efective), octet cu octet, și aceleași răspunsuri
  și rânduri după fiecare acțiune (partenerii, celulele, „Salvează tot”, exportul celulă cu celulă, ștergerea, golirea, rolurile); C bifa
  „Doar în magazin”, singura diferență, declarată pe celula ei; D CSRF și pluginul oprit, doar pe codul comun.

### Statistici site (`statistici`)

Cerut pentru Biovitality (8 noiembrie 2026, după un video viral: traficul pe ore din TikTok, Instagram și Facebook și comenzile
venite de acolo), făcut generic. `App\Support\Statistici` (colectarea, sarea, clasificările), `StatisticiAgregare`, `StatisticiRaport`,
`StatisticiController`, vederile `views/admin/statistici*.php`, cronul `scripts/statistici-agregare.php`, migrarea `statistici/0061`,
testele `tools/dev/test-statistici.php` (în testul de fum, pe „toate”) și `tools/dev/statistici-browser.cjs`. **Oprit pe orice site**: nu
e în niciun pachet și în nicio licență de dezvoltare (`licente_dev`); îl pune doar CRM-ul în licență (`"statistici": "pornit"`). Pentru
teste: `tools/dev/php.sh tools/dev/licenta.php biovitality statistici=pornit`.

- **Fără cookie-uri, fără stocare în browser, fără amprentare.** Un vizitator e, pe o zi, `sha256(sarea zilei + site + IP + User-Agent)`
  (primii 16 octeți). Sarea: 32 de octeți aleatori în `storage/statistici/sare-AAAALLZZ.bin` (0600), făcută la prima cerere a zilei
  (atomic, cu `link`) și ștearsă a doua zi (la prima cerere a zilei noi și la fiecare rulare a cronului). Adresa IP (`IpClient`) și
  User-Agent-ul nu se scriu nicăieri: doar familia browserului (inclusiv „TikTok (aplicație)”, „Instagram (app)”, „Facebook (aplicație)”; până pe 9 nov, „Instagram (aplicație)” avea 21 de caractere, peste coloana de 20, deci un server strict nu scria rândul), a sistemului și
  felul dispozitivului (desktop, telefon, tabletă), plus treapta lățimii ecranului. Fără consimțământ (nu se citește și nu se scrie nimic
  pe dispozitivul vizitatorului), deci se numără toți vizitatorii, și cei care n-au acceptat cookie-urile.
- **Nu se numără**: administratorii logați (scriptul nu e pus în pagina lor; punctul de primire citește sesiunea doar dacă browserul are
  deja cookie-ul ei, fără sesiune nouă), roboții (`Campanii::eRobot`: Googlebot, previzualizările de linkuri ale rețelelor, unelte,
  HeadlessChrome, fără User-Agent), browserele automatizate (`navigator.webdriver`), preîncărcările (`Sec-Purpose: prefetch`; scriptul
  așteaptă `prerenderingchange` și o filă vizibilă), „Do Not Track” și „Global Privacy Control” (setarea `statistici_respecta_dnt`,
  implicit da, în Rapoarte → Statistici → Setări).
- **Scriptul** (`Statistici::scriptPagina`, agățat de `layout.final_body`, 1,4 KB, în HTML, deci merge și pe o pagină servită din cache-ul
  de pagini sau dintr-un CDN): la pagina văzută trimite cu `navigator.sendBeacon` (altfel `fetch` cu `keepalive`) `{e:"v", p: calea fără
  parametri, r: document.referrer, w: lățimea, u: utm_source/medium/campaign/content/term, c: semnele gclid/gbraid/wbraid (g), fbclid (f),
  ttclid (t), q: are ?q=, t: felul paginii, i: id-ul produsului}`; la ascunderea filei sau la plecare, `{e:"l", p, d: secundele active}`.
  Nimic altceva din adresă (niciun alt parametru, niciun email din adresă). Pe o pagină de eroare (404, 410, 503) scriptul nu se pune,
  deci o adresă care nu există nu ajunge în statistici; nici pentru administratorul logat.
- **Pe un site capturat** (adoptat de pe WordPress, `tema.json` → `cadru` = `capturat`; docs/DEPLOY.md, „Cadrul capturat”): paginile
  capturate nu au layout-ul nucleului, iar politica lor CSP nu permite niciun script inline, deci scriptul de mai sus stă în runtime-ul
  compat, ca fișier: `public/assets/compat/comun/v1/statistici.js` (din manifestul runtime-ului, `divi4/v1/sloturi.json` → `pluginuri`).
  Cu pluginul pornit, cadrul îl pune la sfârșitul slotului final, cu configurația în `ax-date` → `ax_statistici`
  (`Statistici::dateCapturat`: felul paginii, setarea DNT, parametrul căutării: `s` pe căutarea WordPress), doar pe un răspuns web
  reușit (nu pe 404); nici pentru administratorul logat (ca în layout). Trimite exact aceleași corpuri, cu cheile în aceeași ordine,
  la același `POST /api/statistici` (pe aceeași origine: `connect-src 'self'`), fără cookie-uri și fără stocare în browser; nimic de la
  un browser automatizat, cu DNT/GPC (cu setarea) sau dintr-un cadru izolat (previzualizarea din admin, unde oricum nu se pune).
  Roboții, administratorii, plafoanele și „Acum pe site” sunt ale punctului de primire, ca pentru nucleu. Căutarea WordPress (`/?s=`,
  `CautareCapturata`) se notează pe server ca a nucleului (`Statistici::cautare`, cu numărul rezultatelor); formularele de contact nu
  se notează (nici în nucleu). **Cu pluginul oprit, paginile ies octet cu octet ca înainte.** Pornit, P1 (`verifica-randare.php
  --capturat`) dă aceleași amprente: scriptul și cheia vin doar la răspunsul web, ca trackerele, deci nu trebuie `--aproba-toate`
  (dacă vreodată o amprentă diferă după o actualizare a runtime-ului: `$PHP ~/platforma/bin/platforma --site=<domeniu>
  scripts/verifica-randare.php --capturat --aproba-toate`, după ce ai văzut paginile). Porțile: G-compat (modulul, pe pagini
  inventate), G-capturat (secțiunea 13: același corp ca scriptul nucleului în Chromium, amprentele, căutarea).
- **Punctul de primire** `POST /api/statistici` (`Statistici::intercepteaza`, din `public/index.php`, după citirea setărilor și înaintea
  sesiunii: niciun cookie, niciun fișier de sesiune, nicio redirecționare SEO; ruta e și în router, a pluginului, pentru gardă): `Origin`
  al site-ului (fără el, `Sec-Fetch-Site: same-origin` sau un Referer al site-ului), altfel 403; corpul cel mult 2 KB (413), JSON validat
  (400); cel mult 120 de evenimente pe minut de la o adresă (`Statistici::cheieIp`: sarea zilei + adresa, IPv6 cu toată rețeaua /64, fără
  browser, deci un robot care își schimbă User-Agent-ul tot cade în ea; 120, nu 60, fiindcă în spatele unei adrese de operator mobil stau
  mulți oameni), altfel 429; plafoanele întregului site, numărate într-un fișier sub `flock` (`storage/statistici/contor.json`, fără
  interogare): `statistici_max_minut` pe minut (implicit 1500; de ridicat înaintea unui vârf așteptat) și `statistici_max_zi` pe zi (implicit
  200 000), ambele în Setări; peste ele evenimentul se aruncă (204); utm-urile în
  litere mici, cel mult 100 de caractere, cele cu „@” aruncate; un singur `INSERT`; răspunsul 204, `Cache-Control: no-store`; orice
  eroare e prinsă (500/503 fără corp), deci nu oprește și nu încetinește pagina. Nu are nevoie de excepție CSRF: nu folosește sesiunea.
- **Pe server**, cu același hash calculat din cerere: adăugarea în coș (`SiteController::cartAdd`, `cartItemAddApi`, înlocuirea cu un
  pachet), pagina checkout, comanda plasată (`Statistici::laComanda`, lângă `SursaComenzii::salveaza`: și hash-ul pe comandă, în
  `orders.statistici_vizitator`), căutarea de produse din antet (`/api/search/products`: textul normalizat — litere mici, spațiile strânse,
  100 de caractere — și numărul de rezultate; literele scrise una după alta, la cel mult 90 de secunde, devin o singură căutare). O căutare
  care pare o dată personală (un „@” sau 6 cifre la rând, și cu spații sau liniuțe între ele: email, telefon, CNP, număr de comandă sau de
  card) nu se păstrează deloc, și nici începutul ei scris până atunci (evenimentul ultimei căutări din 90 de secunde care e începutul
  ei se șterge). În agregatele zilei rămân doar termenii a cel puțin 2 vizitatori diferiți ai zilei (cel mult 200); restul „(altele)”,
  care nu se arată. Evenimentele nu au id-ul comenzii.
- **Vizita**: același vizitator, cel mult 30 de minute între două evenimente (sarea se schimbă la miezul nopții, deci o vizită nu trece în
  ziua următoare). Sursa ei e a primei pagini: întâi semnele de reclamă (gclid → Google Ads, ttclid → TikTok, fbclid → Facebook sau
  Instagram), apoi utm (cpc/ppc/paid + google → Google Ads; email/newsletter → Email; facebook, fb, ig, instagram, tiktok, youtube,
  pinterest, linkedin, twitter/x, whatsapp, bing; alt `utm_source` → „Campanie (utm)”, cu sursa și mediul ca detaliu), apoi Referer-ul
  (Facebook cu l./m./lm.facebook.com, Instagram, TikTok, YouTube, Pinterest, LinkedIn, X/t.co, WhatsApp/wa.me; Google organic; Bing;
  DuckDuckGo, Yahoo, Yandex, Ecosia, Brave, Baidu… → „Alte motoare de căutare”; webmailurile → Email; aplicațiile Android
  `android-app://`; orice alt domeniu → „Alte site-uri”, cu domeniul), apoi browserul aplicației (TikTok, Instagram și Facebook deschid
  linkul în browserul lor, adesea fără Referer: se recunosc după User-Agent), altfel „Direct”. O pagină cerută din site la începutul unei
  vizite noi = Direct. „Angajată” = cel puțin 2 pagini, 10 secunde active, o adăugare în coș sau o comandă; „rata de respingere” = restul.
- **Comanda** se atribuie ultimei vizite a vizitatorului din aceeași zi, de dinaintea comenzii, care n-a fost Direct (ca Google Analytics);
  fără ea, vizitei în care a comandat; fără nicio vizită (scriptul blocat de browser), „Necunoscută”. O comandă plasată a doua zi după
  vizită nu se poate lega (hash-ul s-a schimbat): e prețul lipsei cookie-urilor. Comenzile și veniturile sunt cele de acum din `orders`:
  fără cele șterse, anulate, eșuate, rambursate, returnate sau neplătite încă (`AcasaAdmin::FARA_VANZARE`). Lângă ele, tabelul „Sursa
  comenzilor (cookie, cu acord)” arată `orders.sursa` (WP-40) pentru perioada aleasă.
- **Agregarea** (`StatisticiAgregare`): fiecare zi neîncheiată se reface întreagă (șterge și scrie, într-o tranzacție, cu lacătul
  `GET_LOCK`) în `statistici_vizite` (o vizită pe rând, cu vizitatorul doar ca număr de ordine al zilei), `statistici_pagini`,
  `statistici_produse`, `statistici_cautari` (pe zi și sursă) și `statistici_comenzi` (atribuirea); `statistici_zile` ține ce s-a agregat.
  Evenimentele zilei se citesc pe 16 bucăți, după primul octet al hash-ului (un vizitator e întreg într-o bucată), deci memoria nu crește cu
  traficul. **Gunoiul nu ajunge în agregatele păstrate**: o cale văzută de un singur vizitator (sau peste primele 500 ale zilei) devine
  „(altele)”, și ca pagină de intrare; un produs care nu e în catalog se sare. O zi agregată după 00:15 a zilei următoare e încheiată: nu
  se mai reface, hash-ul ei se golește de pe comenzi (după cheia primară, în tranzacții scurte) și evenimentele „comandă” ale zilei se
  șterg, iar cheia limitei pe adresă (`ip_cheie`) se golește, deci după încheiere nimic nu mai leagă o comandă de evenimentele brute
  (atribuirea rămâne în `statistici_comenzi`: doar sursa, detaliul, campania și dispozitivul, fără vizita ei). În `statistici_vizite`
  vizitatorul e un număr aleator de 32 de biți, unic în zi și altul la fiecare agregare (doar pentru numărarea vizitatorilor unici),
  deci nu spune ordinea sosirii.
  Cronul agregă zilele neîncheiate și șterge evenimentele brute mai vechi de `statistici_zile_brute` zile (implicit 30; agregatele
  rămân). Pagina din admin agregă la deschidere doar dacă agregarea a rămas în urmă de peste 2 ore (cronul lipsește), cel mult 2 zile pe
  cerere, cu o limită de timp; dacă rulează altă agregare sau nu merge, arată ultimele date cu nota „Statisticile se calculează”, niciodată o
  eroare. Cu cronul la oră, cifrele de azi sunt de cel mult o oră („Acum pe site” e mereu din evenimentele brute).
- **Tab-urile** (din 9 nov, la cererea proprietarului; `?tab=`, cu perioada și filtrele păstrate la schimbare, deci se pot pune în
  semne de carte): Prezentare (cifrele, „Acum pe site”, graficele, primele 5 din surse, pagini, produse, căutări), Surse (și campaniile
  UTM), Pagini și produse, Căutări, Vânzări (comenzile, conversia și veniturile pe sursă, cu graficele lor), Dispozitive, Impact postare,
  Setări (`/admin/statistici/impact` și `/admin/statistici/setari` rămân și ele). Perioada din butoane (Azi, Ieri, 7, 30, 90 de zile,
  Personalizat); comparația, un buton. Fiecare cifră cu culoarea și iconița ei și diferența ca o pastilă verde/roșie; fiecare sursă cu
  insigna ei (TikTok, Instagram, Facebook, Google, Google Ads, email, direct…); în tabele, bara cotei din total în spatele rândului;
  graficele cu explicația la trecerea cu mouse-ul (sau la atingere); „Acum pe site” cu punctul verde și paginile și sursele ca etichete;
  o perioadă fără vizite arată un mesaj („Încă nu sunt vizite înregistrate…”, și că administratorii logați nu se numără), nu zerouri.
- **Rapoarte → Statistici** (`/admin/statistici`; administratorul general, „Administrator magazin” și „Administrator emailuri”): perioada
  (azi, ieri, 7/30/90 de zile, altă perioadă) și comparația cu perioada dinainte; „Acum pe site” (vizitatorii din ultimele 5 minute, cu
  paginile și sursele, reîmprospătat la 30 de secunde); cifrele (vizitatori unici, vizite, pagini, pagini/vizită, durata medie, rata de
  respingere, adăugări în coș, comenzi, rata de conversie, venituri); graficul vizitelor și al veniturilor pe ore (1–2 zile) sau pe zile
  (SVG în pagină, fără bibliotecă); tabelele, sortabile la clic pe antet, cu exportul CSV fiecare (`;`, UTF-8 cu BOM): Surse (cu detaliile
  la ▸: domeniul, aplicația, utm), Campanii UTM, Pagini cele mai vizitate, Pagini de intrare, Produse cele mai văzute (cu rata de
  adăugare în coș), Categorii, Căutări pe site, Căutări fără rezultat, Dispozitive, Browsere, Sisteme, Țări (doar dacă găzduirea trimite un
  antet de țară: `CF-IPCountry`, `X-Country-Code`…; fără bază GeoIP; fără antet, tabelul lipsește). Un clic pe o sursă, un detaliu, o
  campanie sau un dispozitiv filtrează tot tabloul (paginile, produsele și căutările doar după sursă). **Impactul unei campanii sau
  postări** (`/admin/statistici/impact`): sursa (de exemplu TikTok) sau campania utm și momentul postării, apoi vizitele, comenzile și
  veniturile pe ore, lângă aceleași ore cu o săptămână înainte (și CSV). Cuvintele căutate pe Google nu se văd (Google nu le trimite):
  pagina o spune; o legătură cu Google Search Console poate veni mai târziu.
- **Propoziția pentru politica de confidențialitate** (și în Setări, cu numărul de zile al site-ului): „Pentru statistici de trafic folosim
  o analiză proprie, fără cookie-uri. Nu păstrăm adresa IP; pentru a număra vizitele unei zile folosim un cod care se schimbă zilnic. Datele
  detaliate se șterg după 30 de zile, iar rapoartele (paginile vizitate, sursa vizitei, tipul dispozitivului și al browserului) sunt
  agregate. Dacă browserul dumneavoastră trimite semnalul «Do Not Track» sau «Global Privacy Control», nu sunteți numărat.”
- **Vizitatori unici pe mai multe zile** = suma vizitatorilor unici ai fiecărei zile („Vizitatori unici (pe zile)”): fără cookie-uri, același
  om venit în două zile se numără de două ori. Pagina o spune la „?”.
- **Cronul** (în hPanel, ca celelalte): `17 * * * * /opt/alt/php83/usr/bin/php -d extension=sodium.so /home/uXXXXXXXXX/platforma/bin/platforma
  --site=/home/uXXXXXXXXX/domains/<domeniu>/site scripts/statistici-agregare.php`.
- **Un CDN în fața site-ului**: hash-ul folosește adresa din `IpClient` (`REMOTE_ADDR`, sau `X-Forwarded-For` doar de la un proxy din
  `IP_PROXY_DE_INCREDERE`). Dacă CDN-ul găzduirii e în față și rețelele lui nu sunt în `IP_PROXY_DE_INCREDERE`, toți vizitatorii au
  adresa CDN-ului: vizitatorii unici ies mult prea puțini (doar browserele diferă) și limita de 60 pe minut se împarte. De verificat cu
  `tools/verificare/stare.php` (clasa lui `REMOTE_ADDR`) înainte de pornire; aceeași setare ține limitele checkout-ului.
- **Are nevoie de**: nimic (coșul și comenzile doar cu magazinul). **Se oprește**: ca pornit. **Oprit**: niciun script în pagini (paginile
  ies octet cu octet ca înainte), `POST /api/statistici` primește 404-ul JSON al gărzii, adminul 403, meniul dispare, cronul nu face
  nimic, iar comenzile nu primesc hash-ul; datele rămân. Cu licența „toate”, comparația cu Bioscem (G-cmp) scoate scriptul din fiecare
  pagină publică (`$seoB`, „statistici: scriptul paginilor”).
- **Ce lipsește încă**: legătura cu Google Search Console (cuvintele căutate pe Google); căutarea din blog nu se notează (doar căutarea
  de produse); o comandă plasată în altă zi decât vizita nu se leagă de sursa vizitei (fără cookie nu se poate).

### Donații (`donatii`)

Din vertij (`32db865` … `8412906` „fundație, popup, mod Exemplu”, 22 iulie; `dc52498` … `ca1120c` „donații lunare, chitanțe,
versiunea API Stripe”, 5 octombrie; „ultimul commit revizuit” `9ab7999`), portat pe 9 noiembrie 2026. `DonatiiController`,
`App\Support\DonationService` (copiată, fără `ensureSchema`), vederile `views/site/donation-widget.php`, `views/site/donatii/tab-cont.php`,
`views/admin/donations.php`, `views/admin/settings-donations.php`, scriptul `public/assets/js/donation-widget.js` (aceiași octeți),
migrarea `donatii/0062`. Are nevoie de `plata_stripe`; în pachetul „Asociație” și în `licente_dev.vertij`.

- **Sertarul „SUSȚINE”** (agățarea `layout.final_body`, pe paginile publice): o dată sau lunar, sumele, destinațiile, comisionul acoperit
  la cerere, numele, emailul, abonarea la newsletter, acordul; apare cu donațiile pornite (`donations_enabled`) și cheia publică Stripe,
  sau în **modul „Exemplu”** (`donations_demo_enabled`, ori fără cheie: tot fluxul, fără nicio plată). Plata: `POST /api/donations/intent`
  (JSON) face rândul „pending” și, pentru o donație unică, un PaymentIntent; pentru una lunară, clientul Stripe, produsul „Donație lunară”
  (făcut o dată, ținut în `donations_stripe_product_id`, uitat dacă Stripe refuză) și abonamentul (`default_incomplete`, cheia de
  confirmare din `confirmation_secret`, cu rezerva pentru versiunile API de dinainte de basil). Cu pluginul „se oprește” sertarul
  dispare și nicio donație nouă nu pornește.
- **Webhook-ul** (același `/webhook/stripe`, aceeași semnătură, prin dispecerul `StripeEvenimente`, mai sus; proprietarul: metadata
  `type = donation` sau un abonament, o factură, o plată găsite în `donations`): `payment_intent.succeeded` („paid”, chitanța cerută la
  Stripe, emailul de mulțumire, o singură dată), `payment_intent.payment_failed` („failed”, o plată reușită rămâne „paid”), `invoice.paid`
  și `invoice.payment_succeeded` (fiecare lună a unei donații lunare: un rând nou „paid”, cu factura, chitanța și emailul; ambele forme ale
  facturii; indexul unic pe `stripe_invoice_id` oprește dublurile, deci un endpoint care trimite ambele tipuri nu dublează nimic),
  `customer.subscription.deleted` (`cancelled_at`). Deciziile proprietarului din 9 noiembrie: prima factură a unei donații lunare încă
  „pending” o marchează plătită (orice formă a facturii, deci orice versiune API a contului Stripe); `invoice.payment_failed` (luna
  neîncasată: un rând „failed”, același rând „paid” dacă Stripe reîncasează), `customer.subscription.updated` (`canceled`, `unpaid`,
  `incomplete_expired` = `cancelled_at`; `active`, `past_due` îl golesc la loc, `unpaid` nu schimbă nimic: cât Stripe poate încasa,
  donatorul își vede donația și o poate opri), `charge.refunded` (`refunded_cents`, `refunded_at`; întreagă = starea `refunded`; în
  admin, în tab și în totaluri; o donație rambursată nu mai trece în „paid”/„failed” la un eveniment întârziat și nu primește alt email).
  În versiunile basil, factura lunilor 2+ vine fără plată: plata se cere la Stripe (`expand[]=payments`), ca rambursarea lunii să se
  găsească; dacă cererea nu reușește, rambursarea acelei luni nu se notează. **Handler-ele rulează în orice stare a pluginului**: un abonament lunar al unui site
  cu pluginul oprit se reînnoiește la Stripe și se notează mai departe (fără email).
- **Contul donatorului** (tab-ul „Donații”, `cont.taburi`, doar pentru cine a donat; insigna „lunar”): fiecare donație lunară activă
  cu „Oprește donația lunară” (`POST /contul-meu/donatii/opreste`: formularul trimite `subscription_id`, acceptat doar dacă e al uneia din
  donațiile active ale contului; abonamentul anulat la Stripe, `cancelled_at`) și istoricul cu chitanțele și rambursările. Ștergerea
  contului (`utilizator.sters`) oprește în Stripe donațiile lui lunare active și dezleagă rândurile de cont. Donațiile făcute fără cont cu adresa contului apar (și se pot opri) doar după ce adresa e
  dovedită (`users.email_confirmed_at`, regula comenzilor fără cont, G-M4); până atunci tab-ul arată „Confirmă adresa ca să le vezi aici”
  cu butonul nucleului (`/contul-meu/confirmare-email`).
- **Automatizările** (30 nov 2026, doar cu pluginul `automatizari` pornit; „Automatizări newsletter”, mai sus): `applyDonationResult`
  cheamă punctul `donatii.platita` după trecerea reală în „paid” (înaintea emailului de mulțumire), handler-ul lunilor
  (`invoice.paid` / `invoice.payment_succeeded`) la fel pentru rândul trecut acum în „paid”; `invoice.payment_failed` cheamă
  `donatii.luna_esuata` doar pentru un rând nou; `opreste()` (din cont, `cerere`), `customer.subscription.deleted` și
  `customer.subscription.updated` încheiat cheamă `donatii.abonament_oprit` doar când `DonationService::markSubscriptionCancelled`
  întoarce true (de acum `bool`: true doar dacă măcar un rând nu era oprit; starea din bază rămâne aceeași ca înainte, rândurile
  deja oprite își păstrează momentul). Ștergerea contului (`utilizatorSters`) nu cheamă punctul. Fiecare chemare e într-un
  `try/catch`: o greșeală a automatizărilor nu oprește webhook-ul (Stripe nu-l reia din cauza noastră). Răspunsurile webhook-ului
  și chitanța rămân aceleași.
- **Admin** (Clienți → Donații, Setări → Setări donații): lista cu filtrul de stare, căutarea și totalurile (încasat, luna curentă, plătite,
  donatori lunari activi); setările sertarului.
- **Diferențe față de vertij** (în `site-uri/vertij/ce-se-schimba.md`): jetonul formularului (AdminCsrf) pe setări și pe oprirea donației;
  donația doar ca JSON (415 altfel); `Idempotency-Key` pe creările spre Stripe (`donatie-<referință>…`); chitanța arătată doar ca link
  `https://`; configurarea sertarului scrisă cu `JSON_HEX_TAG`; donațiile fără cont doar după dovada adresei (și doar cele fără cont,
  `user_id IS NULL`); revizuirea de securitate din 9 noiembrie: bugetul vizitatorului (`App\Support\LimitaCereri`, 10 donații la 15
  minute, apoi 429), suma maximă (`DonationService::MAX_LEI`, 100.000 lei), destinația doar din listă, mesajul Stripe doar în
  `storage/logs/account.log` (vizitatorul primește un text general), mai multe donații lunare, rambursările, ștergerea contului.
- **Stări**: **se oprește** — fără sertar și fără donații noi, contul și adminul rămân; **oprit** — adresele 404/403, meniul dispare,
  rândurile rămân, webhook-ul notează în continuare banii primiți (export legal: `scripts/exporta-date-legale.php --ce=donatii`). Un
  abonament lunar nu se oprește singur odată cu pluginul: se oprește din Stripe (decizia proprietarului).
- **Schema**: `donatii/0062`, adoptivă (definițiile `DonationService::ensureSchema` din vertij, cu coloanele și indexurile adăugate
  după): pe vertij-tinitus.ro „detectata”, 0 operații. Pe copia de verificare: doar structura (regulile Bioscem 25).

### Membri (`membri`)

Din vertij (`d3439a5` … `ffa3d9c` „conturi profesionale, categorii de membri, cereri noi”, 30 august – 5 octombrie; `50ef812`
„confirmarea emailului”; `af8ab87` „poza de profil”; `7d7d8cc` + `b0a81e1` „plata activării în listele adminului”, 26 octombrie),
portat pe 9 noiembrie 2026. `MembriController`, `App\Support\ProfessionAccounts` (copiată, fără `ensureSchema`, dosarul documentelor
prin `Paths`), vederile `views/site/membri/*`, `views/admin/account-*.php`, `views/admin/membri/activation-*.php`, migrarea `membri/0063`.
Are nevoie de `conturi_clienti` și `plata_stripe`; în pachetul „Asociație” și în `licente_dev.vertij`.

- **Tipurile de cont** (Clienți → Tipuri de cont, `/admin/accounts/professions`): categoriile de membru (nume, slug, descriere, cotizația
  și perioada ei, activ, ordinea) și câmpurile fiecăreia (text, text lung, număr, dată, listă, bifă, document; obligatoriu, activ, ajutor).
- **Înscrierea** (agățările `inregistrare.*`, doar cu pluginul pornit): cu măcar o categorie activă, formularul de înregistrare
  (`/register`, `{{auth_form}}`) e cel al categoriei (`inregistrare.inlocuieste_campurile`, `inregistrare.formular`, cu
  `enctype="multipart/form-data"`): tipul de cont, datele contului (prenume, nume, email, telefon, parolă: `inregistrare.campuri`),
  câmpurile categoriei, documentele (extensiile și mărimea din setări, conținutul verificat cu finfo; în `storage/account-documents`,
  `Paths::stocareSite`, numele opac, 0640) și acordul GDPR. Contul primește codul de membru (`<prefix>-00042`), cererea „așteaptă
  confirmarea pe email” și emailul de confirmare (linkul `/cont/confirmare/{token}`, doar hash-ul sha256 al tokenului în
  `account_verifications`; valabil 7 zile de la trimitere), apoi `/cont/verifica-email` (cu retrimiterea, `POST /cont/retrimite-confirmarea`,
  cu jetonul formularului, 5 la 15 minute). O înscriere nouă pe o adresă care are deja cont (`inregistrare.cont_existent`) **nu schimbă
  contul** (revizuirea de securitate din 9 noiembrie; vertij relua înscrierea peste cont, cu parola nouă): cu adresa nedovedită, ultima
  cerere „awaiting_email” și contul nefolosit, linkul cererii se retrimite și celelalte sesiuni se încheie; altfel, „Intră în cont sau
  resetează parola”.
- **Confirmarea**: linkul unei cereri e servit de pagina nucleului (`ConfirmareEmailController`: `confirmare.link_plugin` la GET, butonul
  „Confirmă adresa” și parola contului; `confirmare.foloseste_plugin` la POST): cererea trece „în verificare”, adresa e dovedită și pentru
  nucleu (`ConfirmareEmail::marcheazaConfirmat`), adminul primește emailul (`account_verification_notify_email`), clientul intră în cont.
  Orice altă dovadă a adresei (un link al nucleului, resetarea parolei, logarea cu Google: `confirmare.dupa`, din
  `ConfirmareEmail::marcheazaConfirmat`) face la fel. Cu `customer_email_confirmation_required` (vertij: înghețat 1), un cont cu cererea
  neconfirmată nu intră (`logare.blocata`), afară de cererile de dinainte de adoptare (mai vechi decât momentul în care `membri/0063` a
  găsit tabelele vertij), care intră ca pe codul vertij (și cărora o înscriere nouă nu le închide sesiunile). La adoptare,
  `site/vertij/0001` dovedește adresa membrilor care o confirmaseră cu linkul pe codul vertij (nu și pe cea a „cererilor noi” născute
  confirmate sau a cererilor decise fără confirmare).
- **Cererile** (Clienți → Cereri conturi): pe stări, cu căutarea, numărul documentelor și **ultima plată a cotizației** (suma, perioada
  achitată, starea, intervalul, plătit la; plățile încasate întâi, altfel ultima încercare); cererea cu răspunsurile, documentele
  (`/admin/accounts/documents/{id}`: doar adminului, PDF și imaginile inline, cu `Content-Security-Policy: … sandbox`, restul descărcate),
  plățile, decizia (aprobată / respinsă cu motivul; jurnalul de activitate și emailul deciziei; doar pe o cerere „pending” care e ultima a
  contului). O cotizație rambursată din Stripe (`charge.refunded`, găsită după plata ei; `membri/0065`) apare „Rambursată” în listă, în
  cerere și în lista utilizatorilor, cu un rând în jurnal; contul nu se dezactivează singur. Aceleași cinci coloane în Clienți →
  Clienți (`admin.utilizatori.coloane`), cu derularea pe orizontală a tabelului (`.admin-table-scroll`, vertij `b0a81e1`).
- **Prelungirea fără plată** (12 noiembrie 2026, doar pe codul comun): în cererea aprobată care e ultima a contului, panoul
  „Prelungește contul fără plată” (`POST /admin/accounts/verifications/{id}/extend`, 1–60 de luni, motivul opțional) prelungește contul ca
  o plată (`ProfessionAccounts::extendActivation`: de la expirare dacă mai are zile, altfel de azi), cu un rând `granted` („Acordat fără
  plată”, suma 0) în `account_activations` și `account_extended_free` (cu motivul) în jurnalul adminului. Fără email, fără Stripe; rândul nu
  apare în „Cotizația mea” (acolo doar plățile).
- **Cotizația** (tab-ul „Activează contul” / „Cotizația mea”, `cont.taburi`, cu insigna zilelor rămase sau „!”): pe 1, 3, 6, 12 luni
  (`account_activation_durations`, prețul proporțional cu cel al categoriei); `POST /contul-meu/activare` face plata „pending” și sesiunea
  Stripe Checkout (`metadata.type = account_activation`); întoarcerea (`GET /contul-meu/activare/retur`, **mereu deschisă**) și webhook-ul
  (`checkout.session.completed` plătită, `async_payment_succeeded`; `expired`, `async_payment_failed` = „failed”) prelungesc contul de la
  data expirării dacă mai are zile, o singură dată (doar cererea care trece plata în „paid”), cu chitanța și emailul „Contul tău este
  activ”. Întoarcerea are un buget pe vizitator (20 la 15 minute) și primește doar un id de sesiune Checkout (`cs_…`). Cu pluginul „se
  oprește” nu pornește nicio plată nouă. Cererea nouă după o respingere: `/contul-meu/cerere-noua`.
  **Plata înainte de expirare** (30 nov 2026, setarea `account_activation_renew_days`, 0–60 de zile, **implicit 0**): cu 0 (sau
  nescrisă) membrul plătește abia după expirare, ca până acum (pagina și răspunsurile neschimbate octet cu octet); cu N > 0 un membru
  activ căruia îi mai rămân cel mult N zile vede, sub cardul contului activ, formularul „Plătește perioada următoare” (perioada nouă
  începe de la data expirării, deci nu pierde nicio zi), iar butonul dezactivat de dinainte spune „Reînnoire disponibilă peste
  <zile rămase − N> zile” (`ProfessionAccounts::accountState` → `can_pay`; `POST /contul-meu/activare` refuză doar un membru activ
  fără `can_pay`).
- **Conținutul pentru membri**: poarta nucleului (`AccesMembri`, mai sus), cu agățările `continut.membru_activ` (aprobat și cotizația la zi),
  `continut.nota` și `continut.nota_titlu` (explicația pe stări a vertij: oaspete, confirmare, verificare, respins, neactivat, expirat; 403,
  noindex); bifa „Doar cont activ” din editorul paginii și al articolului.
- **Contul**: poza de profil (`cont.profil`, în „Profilul meu”: `POST /contul-meu/poza`, JPG/PNG/WebP până la `account_avatar_max_mb`, în
  `uploads/gallery/profile` și în Galerie, folderul `account_avatar_folder`; cea veche ștearsă); categoria, starea și codul de membru în
  antetul contului (`cont.antet`, cu cheile `categorie`, `status`, `cod_membru`). Pe pagina contului cu antet (tema vertij, `pagina_cont:
  antet`, ca în vertij 9ab7999): poza în antet, codul de membru în caseta lui de sub nume, iar `cont.stare` dă insigna de sub nume
  („Membru activ”, „Cerere în verificare”, „Confirmă emailul”, „Cerere respinsă”, „Cotizație neachitată”, „Cont fără cerere de membru”)
  și cardul „Statutul de membru” din „Profilul meu” (cod, categorie, stare, valabilitatea; „Vezi cotizația”). La ștergerea unui cont (din admin sau de client, `utilizator.sters`): cererile, documentele de pe disc,
  plățile cotizației și poza de profil.
- **Automatizările** (30 nov 2026, doar cu pluginul `automatizari` pornit): `decizie` cheamă punctul `membri.decizie` după ce
  cererea a trecut din „pending” (o singură dată pe cerere, după jurnalul adminului, înaintea emailului deciziei);
  `applyActivationSessionResult` cheamă `membri.cotizatie` (`platita`) după ce plata a trecut în „paid” (o singură dată pe plată,
  înaintea emailului de confirmare); `prelungeste` îl cheamă cu `gratuita` după rândul `granted`. Fiecare chemare e într-un
  `try/catch`: o greșeală a automatizărilor nu oprește decizia, plata sau webhook-ul. Emailurile pluginului rămân aceleași
  (mai sus, „Automatizări newsletter”).
- **Setări conturi** (Clienți → Setări conturi): documentele, duratele, prefixul codului (implicit „M”; vertij înghețat „SVTH”), eticheta
  contului din antet, numele și logo-ul emailurilor, poza de profil, acordul GDPR, textele secțiunii de activare și ale notei, „Plata
  cotizației înainte de expirare (zile)” (mai sus; cât e 0 și n-a fost scrisă niciodată, o salvare nu o scrie).
- **Diferențe față de vertij** (în `site-uri/vertij/ce-se-schimba.md`): linkul de confirmare cere apăsarea butonului și parola contului
  (vertij confirma și loga la simpla deschidere); logarea unui cont neconfirmat oprită; jetonul formularului pe POST-urile din admin și
  pe formularele contului (cotizația, poza, cererea nouă); documentul cu CSP sandbox; plata cotizației prelungește contul o singură dată
  și la două confirmări simultane; poza de profil ștearsă odată cu contul; cererile șterse și la „Șterge contul” (vertij: doar din admin).
- **Stări**: **se oprește** — fără înscrieri noi de membru (formularul devine cel clasic) și fără plăți noi ale cotizației; restul rămâne;
  **oprit** — adresele 404/403, meniul și coloanele dispar, paginile „doar cont activ” dau 404; rândurile, documentele și pozele rămân,
  webhook-ul și întoarcerea de la Stripe notează în continuare plățile.
- **Schema**: `membri/0063`, adoptivă (cele cinci tabele și coloanele contului `profession_id`, `account_status`, `account_active_until`,
  `member_code` unic, `avatar_url`, `stripe_customer_id`, exact ca în vertij): pe vertij-tinitus.ro „detectata”, 0 operații (indexul unic
  al codului de membru e acolo sub două nume). Pe copia de verificare: tabelele doar structura, pe conturi categoria, starea și data
  păstrate, codul, poza și clientul Stripe golite (regulile Bioscem 25).

**Dovada (ambele pluginuri)**: `tools/dev/test-donatii-membri.php` (în testul de fum, pe „toate”), față de codul vertij la `9ab7999`, pe
două baze făcute ca a lui, fiecare cod cu un Stripe fals al lui (în copia codului vertij, singura schimbare e adresa API-ului): A
adoptarea; B webhook-ul (aceleași răspunsuri, rânduri, cereri spre Stripe și emailuri; un eveniment retrimis: „duplicate”); C sertarul,
donațiile din sertar, înscrierea cu documente, verificarea emailului, confirmarea, secțiunea cotizației octet cu octet, plata și
întoarcerea, tab-ul donațiilor și oprirea, poza, cererea nouă, nota pe stări, fiecare pagină de admin (partea pluginului octet cu octet)
și acțiune, celulele din lista de utilizatori, ștergerea unui membru; D doar pe codul comun: CSRF, JSON, logarea, donațiile după dovadă,
pluginurile oprite și reparațiile revizuirii de securitate din 9 noiembrie (unde codul comun diferă voit de vertij, declarate la locul
lor): înscrierea peste un cont existent, resetarea parolei ca dovadă, expirarea linkului, decizia, bugetul și limitele donației, mai multe
donații lunare, evenimentele Stripe noi, rambursările, ștergerea contului, membrii vechi la adoptare.

### Descărcări (`descarcari`)

Construit de pista I a mutării unui site WooCommerce ([MAGAZIN-WC.md](MAGAZIN-WC.md), „I. Descărcările și emailurile”), pentru orice
magazin al CMS-ului: magazinul obișnuit și cel al unui site mutat de pe WooCommerce. Cod: `App\Support\Descarcari\{Descarcari,
Fisiere, Permisiuni, Livrare}`, `DescarcariController`, `App\Support\ComandaPlatita`.

- **Fișierele** (`produse_fisiere`): la produs, din Produse → butonul 📥 „Fișiere” al produsului (`/admin/products/{id}/fisiere`):
  - încarci un fișier (pdf, epub, zip, rar, 7z, audio, video, imagini, documente Office/OpenDocument, txt, csv; nimic executabil, nici
    HTML sau SVG; cel mult cât primește serverul, arătat pe pagină) sau pui o adresă https a unui fișier găzduit altundeva;
  - îl redenumești, îl înlocuiești (aceeași cheie: clienții cu acces primesc fișierul nou, cu același link) sau îl scoți;
  - cu „Îl primesc și clienții care au cumpărat deja produsul” (bifat implicit), comenzile deja plătite primesc și ele fișierul, ca
    WooCommerce;
  - limita de descărcări pe bucată cumpărată (`products.descarcari_limita`, gol = oricât) și expirarea în zile de la plată
    (`products.descarcari_zile`, gol = nu expiră), pentru comenzile de acum înainte.
  Fișierele încărcate stau în dosarul privat al site-ului (`storage/descarcari/<32 hex>/<numele fișierului>`, cu gardul `.htaccess`; în
  Etapa 2 în afara docroot-ului), deci nimeni nu le deschide fără un link de descărcare.
- **Accesul** (`permisiuni_descarcare`): un rând pe fișier și comandă, dat o singură dată, sub un lacăt pe comandă: după plată
  (punctul `comanda.platita`, din fiecare drum al plății: checkout-ul cu cardul EuPlătesc, BT, Stripe; linkul de plată; „Marchează
  plătită”; plata Stripe a magazinului WooCommerce și comanda fără nimic de plătit) și la comanda finalizată (`comanda.status`, de pildă
  plata la livrare). Limita produsului × cantitatea; expirarea de la acordare. Descărcarea merge cât comanda e plătită sau finalizată și
  nu e anulată, rambursată întreg, eșuată sau returnată.
- **Descărcarea**: linkul semnat al CMS-ului, `/descarcare/<id>/<semnătura>` (HMAC cu secretul `descarcari_cheie_semnare`, din
  `Settings::secretGenerat`), mereu deschis (clienții au plătit fișierele, oricare ar fi starea pluginului); pe un site mutat de pe
  WooCommerce și linkurile vechi `/?download_file=<produs>&order=<cheia comenzii>&uid=<sha256 adresei>|email=…&key=<fișier>`. Fișierul
  privat pleacă ca atașament, cu tipul lui, `nosniff`, fără cache și fără indexare, citit bucată cu bucată; o bucată cerută cu `Range`
  dă 206; o adresă trimite acolo (302). Fiecare descărcare scade din cele rămase și se notează în `jurnal_descarcari`; cererile din
  ora de după o descărcare socotită (reluarea ei, bucățile cu `Range`, sonda unui manager de descărcări, încă o cerere) fac parte din
  ea și nu se mai socotesc, chiar dacă ea a atins limita (`Permisiuni::FEREASTRA_MINUTE`). „Oprește” din panou lasă rândul fără
  descărcări și expirat, ca acordarea automată de mai târziu (comanda finalizată) să nu-l refacă; doar „Dă din nou” îl repornește. Un link greșit: 404; unul bun fără acces acum (comanda neplătită, limita atinsă, expirat): o pagină
  scurtă cu motivul. Cu setarea „Descărcarea cere intrarea în cont” (Produse → Descărcări, `descarcari_cere_cont`), o comandă făcută
  dintr-un cont se descarcă doar din acel cont (comenzile fără cont doar cu linkul).
- **Unde le vede clientul**: în emailul de confirmare a comenzii (caseta `{{descarcari}}`, pusă singură sub produse; doar la client,
  nu și în copia adminului), în emailul nou „Fișierele comenzii” (Email-uri; pleacă singur când accesul vine după confirmare, de pildă
  la o comandă cu plata la livrare marcată plătită, sau din panou), pe pagina de mulțumire (doar pentru cine a plasat comanda), în
  contul clientului (magazinul CMS-ului: tab-ul „Descărcări”, agățarea `cont.taburi`; magazinul WooCommerce: `/my-account/downloads/`
  și cardul „Descărcări” al comenzii). În istoricul emailurilor (Rapoarte → Emailuri trimise) linkurile apar cu semnătura ascunsă
  (`EmailContinut::faraLinkuriDescarcare`): un link bun e cheia fișierului plătit, iar istoricul îl văd și rolurile fără comenzi.
- **În panou**: Produse → Descărcări (`/admin/descarcari`): setarea, produsele cu fișiere și ultimele 30 de descărcări; la o comandă,
  butonul 📥 din Comenzi (`/admin/orders/{id}/descarcari`): fiecare fișier, descărcările făcute și rămase, expirarea, ultima descărcare,
  linkul clientului, „Dă din nou” (descărcările și expirarea de la capăt), „Oprește”, „Dă accesul la fișierele lipsă” și „Trimite
  clientului emailul cu fișierele”.
- **Importul WordPress** (pista D, completat de pista I): fișierele și permisiunile WooCommerce; limita și expirarea din meta produsului
  (`_download_limit`, `_download_expiry`); fișierele din dosarul protejat `uploads/woocommerce_uploads/` copiate în dosarul privat (o
  dată; fără legături simbolice, fără ieșiri din dosar, doar tipurile primite; altfel un avertisment); setarea „cere contul” din
  `woocommerce_downloads_require_login`, scrisă doar dacă lipsește.
- **Tabele**: `produse_fisiere`, `permisiuni_descarcare`, `jurnal_descarcari` (migrarea `descarcari/0075`), `products.descarcari_*`,
  `produse_fisiere.fisier`, `produse_fisiere.marime` (migrarea `descarcari/0090`).
- **Are nevoie de**: `magazin`.
- **Oprit pe orice site** până îl pune CRM-ul în licență; în licența de dezvoltare `ateliere`. Ajunge pe celelalte site-uri odată cu
  codul pistelor GT în codul comun.
- **Poarta**: G-wc-cos (`tools/dev/test-magazin-wc.php`, partea 5) și G-import-wc (`tools/dev/test-import-woocommerce.php`).

### Date pentru evenimente (`date_evenimente`)

Construit de pista K a mutării unui site WooCommerce ([MAGAZIN-WC.md](MAGAZIN-WC.md), „K. Datele evenimentelor”). Datele, panoul și
participanții sunt pentru orice magazin al CMS-ului; calendarul public și alegerea datei la cumpărare, doar pe un magazin mutat de pe
WooCommerce (`wp-compat.json` → `magazin_wc`). Cod: `App\Support\DateEvenimente\{DateEvenimente, Date, Setari, Alegere, Participanti,
RandareCalendar}`, `DateEvenimenteController`, modulul `wcpc/v1/calendar.js`.

- **Datele unui produs** (`produse_date`): din Produse → butonul 📅 al produsului (`/admin/products/{id}/date`): ziua (sau zilele, la
  rând), orele sau „toată ziua”, o notă pentru client; ordinea (sus/jos), ascunderea (data nu se mai vede și nu se mai alege; comenzile ei
  rămân), ștergerea (doar a unei date fără comenzi). Un produs cu date se cumpără doar cu o dată care urmează (ziua de azi inclusă) și
  se arată; fără limită de locuri.
- **Evenimentele** (Produse → „Evenimente”, `/admin/products/evenimente`): datele care urmează și cele trecute, cu participanții plătiți
  ai fiecăreia; la o dată, lista participanților (comanda, numele, emailul, telefonul, starea, locurile; cu „Arată și comenzile
  neplătite sau anulate” și celelalte) și fișierul CSV. Setările: etichetele datelor din comandă (implicit „Selected Date”, „Selected
  Time”, „Date Note”, ca WooCommerce) și textele listei de pe pagina produsului.
- **Comanda** (cele cu o dată aleasă: din magazinul WooCommerce, și cele importate): fiecare linie are perechile arătate (în coș, la finalizare, pe pagina de mulțumire, în cont, în emailuri, în fișa
  comenzii din panou) și cheile ascunse ale datei; produsele unei comenzi cu o dată aleasă nu se modifică din fișa comenzii.
- **Pe un magazin mutat de pe WooCommerce**: lista „Selectează data” pe pagina produsului, verificarea datei pe fiecare drum al
  adăugării în coș și din nou la citirea coșului și la plasare, calendarul de pe pagina capturată (regiunile `wcpc:evenimente`,
  `wcpc:categorii`) desenat de `wcpc/v1/calendar.js`, fără biblioteca de pe CDN.
- **Importul WordPress** (pista D, completat de pista K): datele din meta produselor (`_available_dates`, `_available_date_details`),
  textele calendarului (`wcpc_settings`) și categoriile; reimportul nu dublează, o dată dispărută devine ascunsă.
- **Oprit**: rutele panoului 403, meniul și butonul 📅 lipsesc, produsele se vând fără dată, calendarul e gol; comenzile vechi își
  păstrează datele.
- **Tabele**: `produse_date` (migrarea `date_evenimente/0079`); setarea `date_evenimente`.
- **Are nevoie de**: `catalog`.
- **Oprit pe orice site** până îl pune CRM-ul în licență; în licența de dezvoltare `ateliere`. Ajunge pe celelalte site-uri odată cu
  codul pistelor GT în codul comun.
- **Poarta**: G-evenimente (`tools/dev/test-date-evenimente.php`) și G-compat (scenariul „calendar”).

### Unealta internă `migrare_wordpress`

Nu se vinde și nu apare în pachete; o pune doar ANDAXI în licență, pe durata unei
migrări. **Conține**: importul din backup WordPress (UpdraftPlus) din Utilizatori →
Import utilizatori (`POST /admin/users/import-backup`); după un import fără erori (conturi, adrese,
abonați) al unui fișier citit până la capăt (rândul „-- Dump completed” al lui mysqldump sau coada
gzip, ISIZE, egală cu ce s-a citit) fișierul se șterge din `storage/import` (are datele clienților) și
mesajul o spune; altfel rămâne, cu motivul în mesaj (o arhivă tăiată, erori). Importul
articolelor dintr-un export WordPress (WXR; WP-23, din Biovitality `14d19dc`), în linia de
comandă: `$PHP tools/migrare-wordpress/import-wordpress-posts.php <export.xml> [--dry-run]`
(cere și pluginul blog și migrarea `blog/0033`; refuză cu codul 2 altfel): titlul, slug-ul,
conținutul curățat, rezumatul, data, ciorna, autorul, categoriile, etichetele, coperta, bibliografia
(câmpul „surse”), titlul și descrierea SEO; pozele de pe domeniile exportului se aduc în
`uploads/blog/<an>/<lună>` (pe copia de verificare nu); o rulare repetată actualizează (după
`blog_posts.wp_post_id`), nu dublează; `--post-type` (implicit `post`; Biovitality: `project`; cu 0
postări scriptul arată tipurile din export). **Nu suprascrie** (revizuirea WP-23): o postare din CMS
fără `wp_post_id` cu același slug (se adaugă una nouă, cu slug-ul liber următor; `--adopta-dupa-slug`
o preia; `--dry-run` listează potrivirile separat), una din coș (sărită și raportată, nu se scoate din
coș) sau una adusă de import și editată după aceea în admin (`updated_at > created_at`: importul le
scrie egale; sărită, decât cu `--suprascrie`; o salvare care schimbă doar etichetele, categoriile sau
SEO nu atinge rândul). Termenii (categorii, etichete, autori) se fac în tranzacția postării; o eroare
la ei, la legături sau la SEO anulează postarea, se numără și golește memoria termenilor. **Pozele**:
doar http/https, doar de pe domeniile exportului și `--extra-host` (verificat și după fiecare
redirecționare, urmărite de mână), doar spre adrese IP publice (nu private, loopback, link-local,
rezervate; adresa fixată cu `CURLOPT_RESOLVE`, fără proxy), fără svg, cel mult 15 MB, Content-Type și
conținut jpeg/png/webp/gif/avif; un fișier existent cu același nume e refolosit doar cu același
conținut, altfel imaginea primește „-2” (`CMS_DEV_IMPORT_ADRESE_LOCALE=1` permite 127.0.0.1, doar
pentru teste). **Fișierul exportului se șterge** (are emailurile autorilor) doar când toate sunt
adevărate: e un export WordPress (`<wp:wxr_version>`), are cel puțin o postare de tipul cerut, fără
`--limit` și `--only-published`, nicio imagine eșuată, nicio eroare, nicio postare editată sărită, e în
`storage/import`, nu e `--dry-run` sau `--pastreaza-sursa`; altfel scriptul spune de ce a rămas. **Oprit**: nu apar nici formularul, nici explicația lui; importul
CSV/XLSX de clienți rămâne (e al conturilor de clienți); importul articolelor refuză.

## Ce nu se poate ascunde fără o refacere mai adâncă

- **Setări livrare** ține la un loc tarifele FAN și regulile generale de transport
  (prag de transport gratuit, cost fix). Pagina e a pluginului FAN, deci un magazin
  fără FAN nu-și poate schimba din admin regulile generale (se aplică ce era
  salvat). Trebuie despărțită în două pagini.
- **Livrarea fără FAN**: transportul e azi doar FAN. Un magazin fără pluginul FAN
  primește comenzi (localitatea scrisă de mână, costul din regulile generale), dar
  emailurile „Comandă expediată” și „Comandă livrată” pornesc doar din AWB-ul FAN,
  deci nu mai pleacă singure, iar statusurile de livrare se pun de mână (coloana
  internă `orders.shipping_method` primește tot `fan_courier`; nu se afișează și
  nu pleacă nicăieri). E nevoie
  de o livrare generică în magazin (status „expediată” pus din admin, cu emailul
  lui), apoi FAN devine doar un curier printre altele.
- **Datele vechi ale comenzilor**: tot ce s-a salvat pe o comandă se arată și cu
  pluginul oprit, ca istoric: textele venite din ERP (note, probleme, „client
  agresiv”, discountul pus din ERP), „Card BT” / „ID tranzacție EuPlătesc”,
  „Reducere cupon (COD)”, numărul AWB. Fără ele totalurile și istoricul nu s-ar
  mai lega.
- **Coloana `erp_status`** are implicit „pending”: pornit după luni de pauză,
  pluginul ERP ar trimite și comenzile vechi, încă netrimise. Pragul
  `erp_trimite_din` (pasul de activare, mai sus) se scrie doar o dată, când cheia
  lipsește; la o repornire după o pauză trebuie ales din nou de la ce dată se
  trimit (Etapa 2, la CRM).
- **Precomenzile ținute**: cu pluginul oprit, butonul de eliberare dispare, deci
  precomenzile plasate și neeliberate rămân ținute până la repornire.
- **Textul implicit al emailului „Comandă livrată”** invită la o recenzie; e text
  editabil de client în Emailuri de comandă, nu se ascunde singur fără recenzii.
- **Emailurile tranzacționale și formularele de contact** stau, ca în Bioscem, în
  aceeași pagină cu newsletterul (tab-urile nucleului rămân și fără newsletter).
- **Schema bazei**: migrările fac pe orice site și tabelele și coloanele
  pluginurilor oprite (OD-02, [MIGRARI.md](MIGRARI.md)); nu se văd, dar există.
- **Pagina de prezentare de rezervă** (`views/site/home.php`, folosită când nu e
  nicio pagină „acasă” în admin) are texte Bioscem; linkurile ei spre pluginuri
  ascunse se scot, textul rămâne. E pe lista rămasă a verificării 11 din
  `verifica-rute.php` (modul ratchet: lista poate doar să scadă); dacă Bioscem o
  folosește azi spune sonda pachetului înaintea adoptării (`tools/sonda/pachet-site.php
  --site=bioscem`, V2: paginile publicate cu slug gol, „acasa” sau „home”; WP-14).
- **Constructorul de meniu** din Design arată mai departe intrările deja puse în
  meniu spre pagini ale pluginurilor ascunse (sunt datele clientului; pe site
  filtrul le scoate). Doar lista de pagini propuse e filtrată.
- **Link direct în admin**: o pagină de plugin din baza de date (de exemplu
  `/admin/pages/{id}/edit` pentru „coș”) se deschide dacă cineva are adresa; din
  liste și meniuri nu mai e accesibilă.
- **Codul JavaScript** care construiește adrese în browser (ferestrele din comenzi)
  nu trece prin filtru; secțiunile lui sunt ascunse în PHP. Testul cu Playwright
  deschide ferestrele de detalii și de acțiuni ale comenzilor și fișa produselor,
  dar nu și celelalte ferestre deschise la click (harta FANbox, constructorul de
  newslettere, editoarele de șabloane).
- **Textul scris de client** în pagini, antet, subsol sau în emailurile editabile:
  linkurile și formularele spre pluginuri ascunse se scot, codurile `{{…}}` și
  titlul pus chiar înaintea lor la fel, dar orice alt text care vorbește despre un
  plugin (o frază „Vezi blogul nostru” fără link, un paragraf despre livrare FAN)
  rămâne: e conținutul clientului și se schimbă din admin. La fel JavaScript-ul
  scris de client în antet sau în pagini (de exemplu o căutare de produse care
  cheamă `/api/search/products`): primește 404 de la gardă și nu arată nimic.
- **Rolurile de administrator** sunt cele patru din Bioscem, plus „Cloud user” al pluginului `fisiere_cloud`
  (mai sus), cu prefixele de adrese scrise în `Auth::canAccessPath`; pluginurile nu-și declară încă rolurile.
  Rolurile legate de un plugin se ascund (vezi mai sus), dar un plugin nou cu
  pagini de admin are nevoie de o declarație de rol în catalog. Până atunci,
  `/admin/cereri-oferta` (WP-26) e scris la „Administrator magazin”, lângă comenzi.
- **Șabloanele de email ale magazinului** („Comandă expediată”, „Comandă livrată”)
  rămân în Emailuri de comandă și fără FAN (sunt textul clientului); nu se mai
  trimit singure (vezi „Livrarea fără FAN”).
- **Ultima licență aplicată** (`stare-aplicata.json`) nu e semnată: cine poate
  scrie în `storage/` și șterge licențele poate pune acolo alte stări. Oricum,
  cine poate scrie acolo poate schimba și codul; în Etapa 2, check-in-ul la CRM va
  arăta un site care merge fără licență verificabilă.
- **Prima urcare a codului pe un site existent** (Bioscem): fără `licenta.json` în
  `storage/licenta/` (dosarul nu e în git) și fără stare aplicată, site-ul merge
  doar cu nucleul. Verificarea `scripts/diagnostic.php --licenta` se rulează
  înainte de a muta codul.

## Dezvoltare

**Codul nou al unui plugin** stă într-un controller al lui (`src/Http/Controllers/<Nume>Controller.php`), nu în
`SiteController`/`AdminController`, care nu se mai lungesc. Controllerele noi folosesc trăsătura `Comun` (WP-25, VT-X4:
`db()`, `jsonResponse()`, `requestPayload()`, `appUrl()`, garda adminului `guard()`), ca `ConfirmareEmailController`
(WP-25) și `CereriOfertaController` (WP-26).

`tools/dev/instaleaza.sh` pune licența „toate” (toate pluginurile, inclusiv unealta
internă). Licențele de dezvoltare ale celor patru site-uri existente sunt scrise
explicit în `config/plugins.php` → `licente_dev`: `bioscem` (ce avea codul Bioscem la
`4915478`, fără unealta internă), `biovitality`, `vertij`, `grafoanaytis` (catalog și
cereri de ofertă); plus `ateliere`, a unui site WooCommerce mutat pe drumul capturat ([MAGAZIN-WC.md](MAGAZIN-WC.md)).
Sunt liste pentru teste, după codul vechi al fiecărui site, nu
contractul clientului (acela e în CRM). Un plugin portat mai târziu nu intră singur
în ele: intră doar scris explicit, cu motivul lui (`instantaneu-rute.php` pică dacă
lista Bioscem se schimbă). Altă licență:

```sh
tools/dev/php.sh tools/dev/licenta.php prezentare            # sau catalog, magazin, asociatie, toate, bioscem, grafoanaytis…
tools/dev/php.sh tools/dev/licenta.php magazin cupoane=pornit magazin=se_opreste
tools/dev/php.sh tools/dev/licenta.php fara                  # fără licență și fără stare aplicată: doar nucleul
tools/dev/php.sh tools/dev/licenta.php arata                 # ce licență e folosită și ce probleme are
tools/dev/php.sh tools/dev/licenta.php activari              # doar pașii de activare ai licenței de acum (baza la zi cu migrările)
tools/dev/php.sh tools/dev/verifica-rute.php                 # fiecare rută cu proprietarul ei
tools/dev/php.sh tools/dev/instantaneu-rute.php              # suprafața fiecărei licențe față de tools/dev/instantanee/
tools/dev/php.sh tools/dev/instantaneu-rute.php --actualizeaza   # după o schimbare voită (fișierele intră în commit)
tools/dev/php.sh tools/dev/test-pluginuri.php                # toate testele (pornește singur serverul)
tools/dev/php.sh tools/dev/test-pluginuri.php --fiecare-plugin   # plus fiecare plugin oprit pe rând, cu restul pornite (~20 min)
tools/dev/php.sh tools/dev/test-pluginuri.php --fara-garda   # fără cererea fiecărei rute (mai repede)
tools/dev/php.sh tools/dev/test-pluginuri.php --capturi=DIR  # capturile meniului adminului, pe pachete, în DIR
tools/dev/php.sh tools/dev/test-campanii.php                 # pluginul campanii (regulile, adminul, site-ul, Chromium 1366/390 px)
tools/dev/php.sh tools/dev/test-statistici.php               # pluginul statistici (sursele, hash-ul, agregarea, punctul de primire, tabloul, Chromium)
tools/dev/php.sh tools/dev/test-cadouri.php                 # pluginul cadouri_checkout (pragul, alegerea, stocul, comanda, plățile, ERP-ul, oprit = ca înainte, Chromium)
tools/dev/compara-cu-baza.sh                                 # „toate” = HTML identic cu codul Bioscem
tools/dev/compara-cu-baza.sh --licenta=bioscem               # la fel, cu licența de dezvoltare a Bioscem (fără unealta internă)
tools/dev/smoke.sh --toate-pachetele                         # testul de fum pe fiecare pachet
tools/dev/smoke.sh --pachet=grafoanaytis                     # pe licența unui site existent
tools/dev/php.sh scripts/diagnostic.php --licenta            # se verifică licența? (ca înaintea unui deploy)
```

**Regula pentru cod nou într-un șablon**: tot ce ține de un plugin se pune între
`<?php if (...): ?>` și `<?php endif; ?>` scrise **la începutul rândului**
(coloana 0). PHP înghite sfârșitul de rând de după `?>`, deci cu pluginul pornit
pagina iese exact ca înainte; un `<?php if` indentat lasă spațiile în HTML, iar
`compara-cu-baza.sh` îl prinde. Blocul trebuie să închidă tot HTML-ul pe care îl
deschide (`verifica-rute.php` pică altfel). Un text care schimbă doar câteva
cuvinte se scrie la mijlocul rândului (`… plătită<?= $cuErp(' și pleacă în ERP', '') ?>.`);
un `?>` la capăt de rând înghite sfârșitul de rând, deci acolo textul echo-at
trebuie să-l conțină (`"…\n"`). O etichetă sau o explicație nouă a unui plugin se
adaugă și la `$semneText` din `test-pluginuri.php`, ca testul să o caute acolo
unde pluginul e oprit. Un plugin nou își trece în catalog și codurile
(„tokenuri”) și paginile din bază („pagini”), ca filtrele să le găsească; dacă
are coduri în editorul de pagini, previzualizarea lor intră în
`AdminController::previzualizariEditorPagini` (calculată doar cu pluginul pe site).
O rută nouă (sau un proprietar schimbat) schimbă instantaneul rutelor: se rulează
`instantaneu-rute.php --actualizeaza`, iar fișierele din `tools/dev/instantanee/` intră în
același commit, ca schimbarea suprafeței fiecărui pachet să se vadă la revizie.
O acțiune a unui plugin trimisă printr-o rută comună (de exemplu `bulk_action` din
comenzi) se declară în `rute_impartite`, ca garda s-o oprească; verificarea se
pune și acolo unde se face lucrul (de exemplu `createFanAwbInternal`). Instantaneul
are câte un rând pentru fiecare valoare din fiecare listă a `rute_impartite`, deci
o valoare mutată la alt plugin se vede în `git diff`.
O adresă la care răspunde un procesator, ERP-ul sau un link dintr-un email trimis se
declară în `rute_mereu_deschise`: așa răspunde oricare ar fi starea pluginului și
nu primește niciodată o redirecționare SEO (vezi [SEO.md](SEO.md)). Se adaugă și în
lista fixă `$mereuDeschiseFixe` din `instantaneu-rute.php`, cu metoda ei: o adresă
mereu deschisă care nu e acolo face instantaneul să pice (și cu `--actualizeaza`),
ca o adresă a coșului sau a plăților să nu poată ajunge deschisă din catalog. Paginile publice
noi ale unui plugin intră în harta site-ului doar dacă `App\Support\Sitemap` le
adaugă, cu verificarea pluginului (`Plugins::vizibil`).

Cheia privată de dezvoltare stă în `storage/logs/dev/licenta-cheie-privata.txt`
(niciodată în git); `tools/dev/comun.sh` dă aplicației cheia publică. În
dezvoltare, garda adaugă antetul `X-Andaxi-Garda` când răspunde ea (doar cu
`CMS_DEV_GARDA_ANTET=1`, pe care îl pune `comun.sh`; pe site-uri nu există).
