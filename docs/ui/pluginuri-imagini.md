# Pozele de prezentare ale pluginurilor

Pagina „Pluginuri” din admin (`/admin/pluginuri` și detaliul `/admin/pluginuri/{cheie}`) arată, lângă textele fiecărui
plugin, câteva poze cu ce face el. Pozele sunt capturi adevărate ale serverului de dezvoltare, cu **date de probă**. Le
face, din nou oricând, `tools/dev/capturi-pluginuri.cjs`, iar aceeași unealtă le verifică (`--verifica`).

Pe scurt:

| Ce | Unde |
|---|---|
| Pozele | `public/assets/img/pluginuri/<cheie>-<n>.webp`, la adresa `/assets/img/pluginuri/<fișier>` |
| Manifestul (lista pozelor și titlurile lor) | `config/pluginuri-imagini.json` |
| Unealta care le face și le verifică | `tools/dev/capturi-pluginuri.cjs` |
| Datele de probă de care au nevoie | `tools/dev/lib/capturi-pluginuri-date.php` (pornit de unealtă) |

## Numele fișierelor

- `<cheie>` e cheia exactă a pluginului din `config/plugins.php`, cu liniuța de jos: `plata_stripe-1.webp`,
  `livrare_fan-2.webp`.
- `<n>` merge de la 1 la 4, fără goluri: `-1`, `-2`, `-3`. Ținta e 2 poze pe plugin, 3 când a treia arată ceva nou.
  Un plugin poate avea 0 poze doar dacă nimic din el nu se poate fotografia fără internet (și atunci lipsește din
  manifest).
- Doar cele 29 de pluginuri publice, în ordinea din registru: `catalog`, `magazin`, `livrare_fan`, `plata_stripe`,
  `plata_euplatesc`, `plata_bt`, `link_plata`, `erp`, `cupoane`, `fidelitate`, `recenzii`, `precomenzi`, `oferte_bbd`,
  `produse_promo`, `pachete_produse`, `conturi_clienti`, `blog`, `newsletter`, `automatizari`, `chat_live`, `donatii`,
  `membri`, `cereri_oferta`, `fisiere_cloud`, `concurenta`, `manechin`, `acorduri_gdpr`, `campanii`, `statistici`.
  `migrare_wordpress` e intern și nu are niciodată poze.
- În dosar stau doar pozele din manifest: niciun alt fișier.

## Dimensiuni și limite

- WebP adevărat (fișierul începe cu `RIFF…WEBP`), exact **1200 × 750 px**.
- Fără metadate (fără EXIF, XMP sau profil de culoare).
- Calitatea în jur de 80; cel mult **150 KB** o poză și cel mult **8 MB** tot dosarul. Acum: 63 de poze, 1,85 MB.
- Sunt în `public/`, deci ajung pe fiecare site, cu codul.

## Manifestul

`config/pluginuri-imagini.json`, UTF-8, JSON cu indentare de 2 spații, cheile în ordinea registrului:

```json
{
  "format": 1,
  "generat_la": "2026-11-30T12:00:00Z",
  "latime": 1200,
  "inaltime": 750,
  "pluginuri": {
    "catalog": [
      { "fisier": "catalog-1.webp", "titlu": "Lista produselor din admin, cu poze, prețuri și stoc" },
      { "fisier": "catalog-2.webp", "titlu": "O categorie de produse pe site, cu filtre și sortare" }
    ]
  }
}
```

(Unealta scrie fiecare intrare pe mai multe rânduri, ca `JSON.stringify(…, null, 2)`; exemplul e strâns ca să încapă.)

Regulile:

- `generat_la`: ora scrierii, UTC, fără milisecunde.
- Fiecare cheie din `pluginuri` e o cheie publică din registru; un plugin fără poze lipsește.
- Fiecare intrare are exact `fisier` și `titlu`. `fisier` se potrivește cu `^<cheie>-[1-4]\.webp$` și fișierul există.
- `titlu` e text simplu în română, pentru un client fără cunoștințe tehnice, de cel mult 90 de caractere: spune ce se
  vede în poză. E textul alternativ al pozei și legenda ei.
- Fiecare fișier din dosar apare în manifest.

## Cum se fac din nou

Unealta nu are nevoie de nimic din afara calculatorului. Înainte, mediul de dezvoltare din
[DEZVOLTARE.md](../DEZVOLTARE.md) („Mediul de dezvoltare local”): o bază MariaDB a ta, `tools/dev/instaleaza.sh` (datele
demo și licența „toate”) și serverul pornit cu adresa zonei bunny.net false, pe portul serverului + 62:

```sh
CMS_DEV_BUNNY_URL=http://127.0.0.1:$((CMS_DEV_PORT + 62)) tools/dev/server.sh
node tools/dev/capturi-pluginuri.cjs                      # toate: datele de probă, capturile, WebP-urile, manifestul
node tools/dev/capturi-pluginuri.cjs --doar=blog,cupoane  # doar acestea; restul manifestului rămâne cum era
node tools/dev/capturi-pluginuri.cjs --fara-date          # fără pasul datelor de probă (deja scrise)
node tools/dev/capturi-pluginuri.cjs --verifica           # doar verificarea, fără browser
```

Variabilele (`CMS_DEV_PORT`, `CMS_DEV_URL`, `CMS_DEV_DIR`, `CMS_DEV_ADMIN_EMAIL`, `CMS_DEV_PAROLA`, `CMS_DEV_PHP`,
`NODE_PATH`, `PLAYWRIGHT_BROWSERS_PATH`) sunt descrise în antetul uneltei.

Ce face, în ordine:

1. **Datele de probă** (`tools/dev/lib/capturi-pluginuri-date.php`), peste datele demo: campania pe site, vizitele
   pentru statistici, automatizările, donațiile, membrii, analiza concurenței, punctele manechinului, acordurile GDPR
   semnate, un pachet de produse, fișierele din cloud (într-o zonă bunny.net falsă, locală), stările ERP ale comenzilor
   și setările acestor pluginuri. Se poate rula de mai multe ori (își șterge întâi rândurile ei). Rulează doar pe o bază
   al cărei nume începe cu `cms_` și doar cu `APP_URL` pe 127.0.0.1. Schimbă setările bazei de dezvoltare și nu le pune
   la loc: după poze, `tools/dev/instaleaza.sh` o aduce înapoi la datele demo. Apoi cronul newsletterului, o dată.
2. **Zona bunny.net falsă** (`tools/dev/lib/bunny-fals.php`) pe portul serverului + 62, oprită la final.
3. **Capturile**, în Chromium, cu orice cerere spre alt server oprită (fonturi, CDN-uri, tawk.to, bunny.net, Stripe; la
   final se afișează ce a fost oprit). Browserul e în română (`ro-RO`, ora României), ca al unui client: câmpurile de
   dată arată „zz.ll.aaaa”, nu „mm/dd/yyyy”. Pentru asta unealta pornește Chromium-ul întreg al Playwright (cu
   traducerile lui, `--lang=ro`); dacă lipsește, folosește varianta mică și câmpurile arată „dd.mm.yyyy” (se afișează un
   avertisment). Clientul de probă trebuie să se poată loga, iar o comandă care lipsește din
   bază (BT, ERP, link de plată, mostră) face poza ei să pice, nu să arate altă comandă:
   - adminul ca administrator general, la 1440 × 900: doar zona de conținut (`main#continut`, fără meniul lateral și
     fără bara de sus), de la începutul ei sau de la un element ales;
   - site-ul ca vizitator sau ca clientul de probă logat, la 1280 × 800: fereastra, cu bannerul de cookie-uri și
     fereastra de bun venit închise, cu elementele plutitoare ale altor pluginuri ascunse (panoul „Oferte”, „Susține”,
     bannerul campaniei) și cu o margine de 32 px când conținutul lipește de marginea ferestrei (site-ul de dezvoltare
     n-are temă);
   - adresele mașinii de dezvoltare (`http://127.0.0.1:<port>`, calea repo-ului) apar ca adrese de exemplu
     (`https://magazin.exemplu.ro`, `/var/www/magazin`).
4. **Conversia** cu PHP GD (`imagewebp`, fără metadate): micșorată la 1200 px lățime, așezată sus, completată până la
   750 px cu culoarea de fundal a paginii sau tăiată jos; calitatea 80, coborâtă doar cât trebuie ca să încapă în
   150 KB. PNG-urile de lucru (în `$CMS_DEV_DIR/capturi-pluginuri/png/`) se șterg.
5. **Manifestul** scris din nou (doar pluginurile rulate se schimbă) și **verificarea** de mai jos. Codul de ieșire e 1
   dacă o captură a eșuat sau verificarea a găsit o problemă.

Ce se fotografiază stă în lista `POZE` din unealtă: pentru fiecare plugin, adresa, cine o deschide, de unde începe poza,
pașii dinainte (un coș cu produse, o comandă deschisă, un tab) și titlul. O poză nouă sau schimbată: o intrare în
`POZE`, `--doar=<cheie>`, apoi **te uiți la poză** și rulezi `--verifica`. Pozele nu se editează de mână: la următoarea
rulare se fac din nou.

### Verificarea (`--verifica`)

Fără browser și fără server. Verifică: manifestul (textul exact, `format`, `generat_la`, `latime`, `inaltime`, cheile
publice și ordinea lor, câmpurile, numele `<cheie>-<n>` consecutive, titlurile), fiecare fișier (există, e WebP
adevărat de 1200 × 750, fără metadate, cel mult 150 KB), fișierele din dosar care nu sunt în manifest și totalul de 8 MB.
Afișează și pluginurile fără poze. Codul de ieșire e 1 la orice problemă.

## Regula datelor de probă

Repo-ul e public, deci pozele intră în el ca orice cod:

- **Doar date de probă.** Firma e „Firma Demo”, persoanele sunt inventate („Ana Popescu”, „Daria Model”), adresele de
  email sunt `@exemplu.ro`, telefoanele `0700 000 …`, produsele sunt cele demo, codurile au „DEMO”.
- **Niciun client adevărat**: niciun nume, logo, domeniu, preț, contract sau om al unui client, nici în poze, nici în
  titluri.
- **Nicio cheie sau parolă pe ecran.** Câmpurile de plată și ERP sunt goale („cheie salvată”) sau au valori care se văd
  că sunt de probă (`pk_test_demo`, `DEMO-MERCHANT`, `https://erp.exemplu.ro`).
- Fiecare poză se privește înainte de commit. `tools/dev/php.sh tools/dev/verifica-rute.php --scurt` (verificarea 11,
  lista neagră) acoperă și `config/`, deci și titlurile din manifest.

## Cum le folosește pagina din admin

- Pagina (făcută pe ramura ei, după contractul de mai sus) citește manifestul și arată pozele unui plugin de la
  `/assets/img/pluginuri/<fisier>`, cu `titlu` ca text alternativ și legendă.
- **Fără poze, pagina merge la fel**: fără manifest nu are poze; o intrare greșită (cheie care nu e publică, nume care
  nu se potrivește, fișier lipsă, titlu prea lung) e sărită, iar pluginul se arată doar cu textele lui.
- După unirea cu ramura paginii, poarta ei (G-pluginuri din `porti.sh`) verifică și ea manifestul și pozele.

## Ce nu se poate arăta

- **Plata cu cardul prin Banca Transilvania** apare în checkout doar în modul live; serverul de dezvoltare e în modul de
  test, deci pozele `plata_bt` sunt din admin (setările și plata unei comenzi, cu eticheta „MOD TEST” a modului de test).
- **Chatul tawk.to** se încarcă de pe alt server (oprit în capturi): pozele `chat_live` arată setările lui și alegerea
  din fereastra de cookie-uri care îl pornește.
- **bunny.net** e un serviciu din afară: pozele `fisiere_cloud` folosesc zona falsă, locală, cu fișiere inventate.
- **Donațiile** sunt pornite în modul de exemplu, fără o cheie Stripe adevărată: fereastra donației are eticheta
  „MOD EXEMPLU”.
- **Formularul de abonare la newsletter** nu e pus pe nicio pagină a site-ului demo: poza arată formularele din admin.
