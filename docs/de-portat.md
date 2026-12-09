# De portat: schimbările din codurile vechi care trebuie să ajungă în ANDAXI-CMS

Din prima zi a Etapei 1, fiecare commit nou pe cele patru ramuri vechi primește aici un rând și ajunge
în codul comun în aceeași săptămână. Lista unui site trebuie să fie goală (doar „portat” sau
„nu se portează”) în ziua în care site-ul trece pe codul comun. Reparațiile din Etapa 0b intră și ele aici.
Funcții noi pe codurile vechi se fac doar cu acordul proprietarului.

Verificarea săptămânală: `tools/dev/php.sh tools/dev/de-portat.php` (listează commit-urile de după
„ultimul commit revizuit” de mai jos; nu face `git fetch`, deci întâi `git -C <clonă> fetch`).

„Ultimul commit revizuit” al Bioscem e și **baza comparației** `tools/dev/compara-cu-baza.sh`:
codul comun trebuie să dea același HTML ca acel commit al Bioscem. Un commit Bioscem portat
mută rândul de mai jos la el, apoi comparația trebuie să iasă cu 0 fără nicio declarație pentru
port (se pot declara doar diferențe `$deBioscem`, cu motivul lor; `$porturiBioscem` nu se aplică
față de Bioscem). Comparația istorică, `--baza=f5ae5ea` (poarta G-cmp-istoric, și la WP-R), primește
în schimb, în același commit cu portul, diferențele lui față de acel commit în `$porturiBioscem`,
pe commit-uri Bioscem, cu pagina (sau paginile) și numărul exact de apariții.

| Site | Repo, ramura | Ultimul commit revizuit | Punctul de plecare (fork) |
|---|---|---|---|
| Bioscem | `Nou-site-bioscem`, `claude/migrate-bioscem-site-bz38y4` | `c47f270` (06.11.2026) | CMS pornește din `11b1040` |
| Biovitality | `Mutare-Site-Biovitality`, `claude/migrate-bioscem-site-bz38y4` | `d95598e` (03.11.2026; live pe biovitality.ro, confirmat 05.11.2026) | Bioscem s-a desprins din BV `f7d15ba` (10.08.2026) |
| vertij | `vertij-tinitus-refacut`, `claude/site-dashboard-updates-3qcr5b` | `9ab7999` (28.10.2026) | import din BV `b792224` în `6d48cd8` (29.06.2026) |
| grafoanaytis | `site-nou-grafoanaytis.ro`, `claude/client-website-rebuild-e5o9z1` | `d3c4b79` (20.10.2026) | import din BV `88b7f4d` în `87aaa90` (26.08.2026) |

**Biovitality, live = `d95598e`** (5 noiembrie 2026): pe server `git -C ~/domains/biovitality.ro/public_html log -1` dă
`d95598e`, iar `genereaza-setari.php --cod-vechi` din codul live dă exact înghețarea din pachet; deci înghețarea e
`--confirmat` și `inchis` ([MIGRARI.md](MIGRARI.md), „Înghețarea setărilor”). Checkout-ul de pe server e pe o ramură locală
numită `claude/backend-migration-plan-tjpbjb` (pe GitHub ramura cu acest nume e la `baa2ac2`, mai veche); contează doar
commit-ul, pe care `adopta.sh --commit-vechi=d95598e` îl verifică. Până la comutare nu se mai urcă nimic pe codul vechi
Biovitality: un commit nou ar trebui revizuit și ar schimba înghețarea (un fișier închis nu se mai generează).

**Bioscem: comutat pe codul comun** (confirmat de proprietar, 9 decembrie 2026). Înainte de comutare, live era `c47f270`
(9 noiembrie 2026): `~/domains/bioscem.ro/public_html` era checkout-ul ramurii de mai sus, adus la `c47f270` cu `git pull` pe
6 noiembrie (spus de proprietar); înghețarea Bioscem e `inchis` din acel commit, pentru adoptare ([DEPLOY.md](DEPLOY.md),
„Comutarea Bioscem”: `adopta.sh --commit-vechi=c47f270` verifică `git log -1`, iar `genereaza-setari.php --cod-vechi` pe
server trebuie să dea exact înghețarea din pachet). Până la comutare nu se mai urca nimic pe codul vechi Bioscem: un commit
nou ar fi trebuit revizuit și ar fi cerut o corectură a înghețării (`setari-inghetate-2.json`).

## Bioscem (de la `11b1040`)

| Commit | Data | Subiect | Stare |
|---|---|---|---|
| `de5c2b0` | 19.10 | AWB: numărul de colete poate fi ales în ERP la aprobare | portat (`4915478`) |
| `80bb4a4` `678b3ac` `12a999d` `665f1da` `0df9b00` `bdec166` `6d29b37` | 19.10 | SEO livrarea 1 (robots, sitemap, adresa unică, redirecționări, date structurate, viteză, remedieri) | portat (`c2b9331`) |
| `f5eafa3` | 19.10 | Unire ramura de pe server cu remedierile SEO | portat (unire, fără cod nou) |
| `b632294` | 19.10 | Oferte BBD: cheia ofertei rămâne la salvarea produsului (Etapa 0b, C1, decizia OD-14) | portat (`62349a2`) |
| `89dcc4e` | 19.10 | Blog: editorul nu mai pierde categoriile postării; duplicarea le copiază (Etapa 0b, X1, decizia OD-14) | portat (`1df3771`) |
| `b3781a4` | 19.10 | Blog: categoria principală rămâne aceeași la re-salvare | portat (`dbd218c`) |
| `9f59e79` | 19.10 | Redirecționări: deciziile proprietarului („da la toate”), 14 reguli 301 | portat (`site-uri/bioscem/redirecturi.json`, în commit-ul care mută aici „ultimul commit revizuit”) |
| — | — | Contul arată doar comenzile legate de cont, nu și pe cele fără cont cu același email | nu se face pe Bioscem (decizia OD-47, 19.10): doar în codul comun, regula nucleului din WP-25; la trecere intră în `site-uri/bioscem/ce-se-schimba.md` |
| `6c8c789` `919357a` | 20.10 | SEO livrarea 2, A3: categoriile pe `/categorie/{slug}` (linkurile din pagini, antet, meniu și subsol; 301 de la `/magazin?category=` într-un singur salt, și pe www, cu „/” final sau majuscule; sortarea și filtrul pe pagina categoriei) | portat (`43bdccc`; `LinkuriCategorii` nou, al pluginului catalog: rescrierea antetului, meniului și subsolului doar cu catalogul pe site) |
| `93d803f` `0250480` | 20.10 | SEO livrarea 2, A6: o singură regulă pentru titluri și descrieri, câmpuri SEO pe categorii și mărci, numele magazinului din titluri | portat (`43bdccc`; `SeoMeta` nou: numele implicit, sufixul vechi „BIOSCEM” și cuvântul „harrison” mutate din constante în `site-uri/bioscem/seo.json`; câmpurile SEO ale categoriilor și mărcilor ale pluginului catalog, numele magazinului al nucleului; fără magazin, descrierile listelor nu spun prețuri) |
| `a14e803` | 20.10 | SEO livrarea 2, A8: logo-ul din antet ca WebP mic, cu PNG-ul ca rezervă | portat (`43bdccc`; `LogoAntet` citește PNG-ul, mărimea și variantele din `seo.json` → `logo_antet`; cele două WebP în `site-uri/bioscem/public/`, copiate peste `public/` la adoptare) |
| `dfcf6bd` `1e46f9f` | 20.10 | SEO livrarea 2, A5: livrarea și returul în datele structurate ale produselor și ale firmei; doar tariful livrării la adresă | portat (`43bdccc`; `PoliticaLivrare` ia serviciul, termenul și returul din `seo.json` → `livrare_retur`; pluginul magazin; un site fără ele nu declară nimic) |
| `7455b77` `6a42030` | 20.10 | SEO livrarea 2, A7: poza de distribuire 1200×630, numele site-ului și limba pentru Facebook și WhatsApp; textul alternativ al logo-ului | portat (`43bdccc`; `ImagineDistribuire`, nucleu; logo-ul implicit din `seo.json` → `distribuire.logo`) |
| `d277727` `1e46f9f` | 20.10 | SEO livrarea 2, A13: fluxul Google Merchant Center, `/feed/google-merchant.xml`; fără `identifier_exists=no`, fără precomenzi | portat (`43bdccc`; `FluxGoogleMerchant`, pluginul magazin: ruta, `Allow` în robots.txt; prefixul id-urilor din `seo.json` → `flux_merchant`; cât magazinul se oprește, canalul fără produse, imediat) |
| `8c074f1` | 20.10 | `/retur-garantie` duce la termeni și condiții (decizia proprietarului din 20 oct) | portat (`site-uri/bioscem/redirecturi.json`: 128 de reguli exacte, 118 × 301) |
| `7c561fa` | 20.10 | Textele Google pentru prima pagină, 3 categorii și 20 de produse, cu scriptul de aplicare | portat (`43bdccc`; `scripts/seo-texte.php` generic, citește `seo-texte.json` din dosarul site-ului; textele Bioscem în `site-uri/bioscem/seo-texte.json`, fără cifrele din Search Console, decizia OD-49) |
| `df21b30` | 20.10 | Pagini de text: un cuvânt îngroșat rămâne în rând (`docs/templates/pagina-text.css`) | nu se portează (`docs/templates/` nu e în CMS, decizia OD-34: tema e în baza site-ului); la fel părțile din `docs/templates/` ale lui `6c8c789` (antet, meniu, prima pagină cu linkurile `/categorie/…`) |
| `0582ce9` `333ba9e` `b874cf0` `5f2e483` `fa76c4f` `233cc7d` `865630f` `4254ca4` | 20.10 | Avertismentul pe produs (ex. „ATENȚIE – PRODUS REFRIGERAT”): cele trei câmpuri din Admin → Produse, fereastra la adăugarea în coș, caseta și bifa obligatorie la finalizarea comenzii (verificată și pe server), confirmarea pe comandă și în Admin → Comenzi, blocul din emailul de confirmare (`{{avertismente_produse}}`), oprirea `AVERTISMENT_PRODUSE=0` | portat (`43bdccc`; pluginul magazin; tabelele `product_warnings` și `order_product_warnings` le face migrarea adoptivă `magazin/0032` în locul lui `AvertismentProduse::ensureSchema`) |
| `0f5f568` | 20.10 | Avertismentul pe produs: scriptul pentru cele trei produse refrigerate | portat (`43bdccc`; `scripts/avertisment-produse.php` generic, textele și produsele Bioscem în `site-uri/bioscem/avertismente-produse.json`) |
| `ce40df1` | 20.10 | Avertismentul pe produs: README și `.env.example` | portat (`43bdccc`: `.env.example`; README-ul Bioscem nu e în CMS, documentația în `docs/PLUGINURI.md` și `docs/DEZVOLTARE.md`) |
| — | 29.10 | SEO livrarea 3 (restul redirecționărilor, noindex pe etichetele mici) | de portat (WP-R, A12) când apare |
| `5359ec6` | 21.10 | SEO livrarea 4, A5: termenul de livrare pentru Google (0–1 zile pregătire + 1–2 transport, zile lucrătoare luni–vineri) din patru setări, în datele structurate și în flux | portat (WP-R din 28.10, în commit-ul care mută aici „ultimul commit revizuit”; termenul implicit în `site-uri/bioscem/seo.json` → `livrare_retur.termen_livrare` = `[0, 1, 1, 2]`, setările `seo_livrare_*` din nucleu peste el; un site fără termen în pachet îl declară doar din setări complete) |
| `196fa46` | 21.10 | SEO livrarea 4, decizia D: transport gratuit de la prag și la produsele cu reducere, ca în checkout | portat (aceeași regulă ca `CheckoutCalculator::transportGratuit`, nucleu; apare doar pe un site cu `livrare_retur`) |
| `ef22b23` `682843c` `dd41c59` `a64afb6` | 21.10 | SEO livrarea 4, A10: noindex,follow pe căutarea internă și pe /blog gol, fără canonical pe 404 (nu pe căile de plată, coș, cont), pagina 404 a magazinului pe /blog/x și /categorie/x (nu pe căile excluse scrise cu „//”) | portat (`SeoIndexare`, nucleu; oprirea `SEO_NOINDEX=0`) |
| `9fe175d` `4f8b8ec` `dd41c59` | 21.10 | SEO livrarea 4, A11: titlul paginii ca H1 când textul n-are; pe /blog „Blog & Resurse” e H1-ul | portat (`SeoIndexare`, `views/site/custom-page.php`, `views/site/components/blog-posts.php`; oprirea `SEO_H1=0`) |
| `e2c97dc` `070e1af` | 21.10 | SEO livrarea 4, A8: width/height pe pozele din șabloane; cele 10 poze mari din fișiere WebP noi; mărimile pozelor vechi luate de pe disc, nu prin CDN | portat (`PozeOptimizate`, nucleu: lista din `config/poze-optimizate.php` e în pachet, `site-uri/bioscem/poze-optimizate.json` cu `"marimi_de_pe": "disc"`, fișierele în `site-uri/bioscem/public/assets/img/optimizate/`, copiate peste `public/` la adoptare; lecția `070e1af` în `tools/dev/verifica-pachet.php` (fără `"disc"` pachetul e refuzat) și în `scripts/diagnostic.php --pachet` (mărimea fiecărei poze vechi de pe disc față de pachet); oprirea `SEO_POZE=0`) |
| `2d43171` | 21.10 | SEO livrarea 4, A14: „Produse similare” din aceeași categorie, cu cardurile în HTML | portat (`ProduseSimilare`, nucleu; cardurile respectă pluginurile ca JavaScript-ul caruselului: stelele doar cu recenziile, prețul doar cu magazinul, butonul doar cât magazinul primește comenzi; oprirea `SEO_PRODUSE_SIMILARE=0`) |
| `bb11ae0` | 21.10 | SEO livrarea 4: HEAD pe o adresă cu litere mari primește același răspuns ca GET | portat (`SeoRedirects`) |
| `c3ad6ab` `b51067a` | 21.10 | SEO livrarea 4, D5 și A9: scriptul de conținut (căștile AIRCALL – alb / – negru cu adresele cu litere mici, 30 de linkuri din texte), fără frazele A9-12 și A9-13; ținta regulii `/produs/casti-antiradiatii-aircall-sp21` cu litere mici | portat (`scripts/seo-continut.php` generic, lista Bioscem în `site-uri/bioscem/seo-continut.json`, cu numele magazinului și numărătoarea mutate din script; regula în `site-uri/bioscem/redirecturi.json`). Pe Bioscem e deja aplicat (21.10): rulat din nou spune „Nimic de schimbat” |
| `36376f3` `34a1a2c` | 21.10 | SEO livrarea 4: README și `.env.example` | portat (`.env.example`; README-ul Bioscem nu e în CMS, documentația în `docs/SEO.md`, `docs/PACHETE.md`) |
| `e2e2d77` | 30.10 | Newsletter: fără trimiteri duble (lacăt, „pending” înainte de trimitere), dezabonații rămân dezabonați, cel mult 3 încercări, „Oprit” după 5 respingeri, List-Unsubscribe, linkuri și statistici corecte; `NewsletterVerificare`, `NewsletterSabloane` | portat (WP-R din 30.10, în commit-ul care mută aici „ultimul commit revizuit”; coloanele noi le face migrarea adoptivă `newsletter/0040`, nu `ensureSchema`; ruta `POST /newsletter/unsubscribe/{token}` mereu deschisă) |
| `42984c1` | 30.10 | Newsletter: pașii Conținut → Destinatari → Verificare → Trimite / Programează, șabloanele cu înfățișarea magazinului, componentele de admin (`views/admin/componente/`, `admin-componente.css`) | portat (logo-ul și culorile șabloanelor din `site-uri/bioscem/tema/tema.json` → `newsletter`, cheia nouă a temei; fără catalog, șabloanele n-au carduri de produs, fără magazin, prețuri; componentele, cu legătura lor cu WP-31, în `docs/ui/README.md`) |
| `4ecdf92` | 30.10 | Newsletter: ghidul „Cum trimit un newsletter” (`docs/ghid-newsletter*`) și nota pentru Faza D (`docs/newsletter-faza-d.md`) | ghidul nu se portează (documentația clientului Bioscem, cu pozele lui); nota: conținutul ei e în `docs/ui/README.md` (componentele) și în `docs/PLUGINURI.md` (newsletterul), pentru WP-29/WP-31 |
| `9aae46a` | 30.10 | Newsletter: reparațiile după recenzie (stările de pornire, cheia de semnare aleatoare, SSRF în lista de verificare, confirmările pierdute „neconfirmat”) | portat (cheia: `Settings::secretGenerat`, între `Settings::CHEI_ASCUNSE`; cheia de dinainte = cea din WP-17, `NEWSLETTER_CHEIE_SEMNARE` / sarea din pachet) |
| `fd07fc3` | 30.10 | Newsletter: cheia veche de semnare doar cu limite (clicuri și dezabonări), pragul `newsletter_cheie_limita` | portat (pragul îl scrie și migrarea `newsletter/0040`, dacă lipsește, la trecere; un site nou are 0 și 0) |
| `7123076` | 30.10 | Newsletter: dubla confirmare, dezabonarea doar cu buton, lista „nu trimite” | portat (rutele `GET/POST /newsletter/confirmare/{token}` ale pluginului; adresa IP a limitelor din `IpClient::adresa()`; pagina publică cu culorile din tema pachetului) |
| `f56a3b5` | 30.10 | Newsletter: limitele formularului rezervate sub lacăt, linkurile vechi de dezabonare doar prin email | portat |
| `739f58c` | 30.10 | Newsletter: plafonul global doar pentru abonări, IPv6 pe /64, IP-ul văzut de site în lista de verificare | portat (IP-ul arătat e `IpClient::adresa()`, cel al limitelor) |
| `3fa8ad2` | 03.11 | FAN: serviciul care primește un singur colet — AWB-ul se reîncearcă cu 1 colet, nu mai rămâne neemis | portat (`e7e95f1`) |
| `c1f458b` | 03.11 | BT iPay: la plățile de test se vede și `mdOrder` (și cel al părții cu puncte STAR), cerut de bancă la finalul testelor | portat (WP-R din 8.11, în commit-ul care mută aici „ultimul commit revizuit”; `views/admin/settings-payments.php`, tab-ul Banca Transilvania, pluginul `plata_bt`) |
| `72d7a83` | 03.11 | BT iPay: la plata de test refuzată se vede codul brut al băncii (`actionCode`, descrierea, statusul), în mesaj și în lista plăților de test | portat (WP-R din 8.11, în commit-ul care mută aici „ultimul commit revizuit”; `BtIpayPayments::rezumatTx` → `cod_banca`, `descriere_banca`) |
| `807058e` | 04.11 | Ridicare personală de la sediu: transport 0, fără AWB pe niciun drum, FANbox și adresa de livrare ascunse, „Plată la ridicare (numerar sau card)”, butonul „Gata de ridicare” cu emailul lui, destinația schimbabilă din comandă, ERP `ridicarePersonala` / `ridicareAdresa` cu `transport` 0 | portat (`ad97eb3`; pluginul `livrare_fan`: `App\Support\RidicarePersonala`, setările `shipping_pickup_*` implicit oprite, adresa implicită goală în locul celei Bioscem — fără ea opțiunea nu apare —, șablonul `pickup_ready` și ruta `POST /admin/orders/{id}/gata-de-ridicare` doar cu livrarea pe site; coloanele `orders.pickup_*` le face migrarea `livrare_fan/0052` în locul ALTER-urilor din `ensureOrderShippingSchema`; județul și localitatea „livrării” trimise în ERP și BT sunt ale expeditorului FAN, nu București scris în cod; cu opțiunea oprită checkout-ul și restul paginilor ies octet cu octet ca înainte; dovada: `tools/dev/test-pluginuri.php`, D; în admin doar cele trei câmpuri din Setări livrare și șablonul „Comandă gata de ridicare”, declarate în `$contractAdminPorturi` → `port-ridicare`; regulile copiei de verificare v16 (`orders.pickup_*` copiate)) | |
| `fe122fd` | 04.11 | Ridicare personală: reparațiile din verificare (pragul de transport gratuit cu reducerea comercială la schimbarea destinației, „Gata de ridicare” contează doar ajuns la client, bifa rămasă nu mai schimbă prețul FANbox cu opțiunea oprită) | portat (`ad97eb3`, cu `807058e`) |
| `5afe196` | 04.11 | BT iPay: plata de test trimite în `orderBundle` datele complete ale clientului (nume, email, telefon, oraș, adresă) dintr-un formular; suma se alege, 1–99 lei (testele cu puncte STAR) | portat (WP-R din 8.11, în commit-ul care mută aici „ultimul commit revizuit”; textul plății de test trimis băncii devine „Plata de test <magazin>”, fără „1 leu”, ca la Bioscem, prin `BtIpayPayments::descriere`; datele formularului rămân în sesiune, ca la Bioscem) |
| `81766bc` | 04.11 | Ridicare personală: emailul „Gata de ridicare” pleacă singur la aprobarea din ERP (o singură dată; bifa din Setări livrare, pornită implicit); butonul rămâne pentru retrimitere | portat (WP-R din 8.11, în commit-ul care mută aici „ultimul commit revizuit”; setarea `shipping_pickup_auto_ready`, implicit 1 ca la Bioscem; bifa și textul ei doar cu pluginul `erp` vizibil, iar fără el salvarea Setărilor livrare n-o atinge; emailul doar cu pluginul `livrare_fan` vizibil; fără coloanele lui `livrare_fan/0052` nu există comenzi cu ridicare, deci nimic) |
| `1ca7148` | 05.11 | Pagina produsului: bulina cu reducerea (procent sau lei), ca pe cardul din listă, și pe paginile cu template | portat (WP-R din 8.11, în commit-ul care mută aici „ultimul commit revizuit”; doar cu setarea nouă `produs_bulina_reducere`, implicit 0, deci Biovitality — live, înghețarea închisă — și un site nou nu se schimbă; Bioscem înghețat 1, vertij și grafoanaytis în `fara_inghetare`; fără ea și scriptul bulinei lipsește, pagina e octet cu octet cea de dinainte; doar cu pluginul magazin, ca prețul; regula `.pdp-discount-bubble` în `app.css`, ca la Bioscem) |
| `6476108` | 05.11 | Produse (admin): butonul „Ia stocul acum din ERP” la câmpul Stoc (golește memoria de stoc și cache-ul paginilor, întreabă ERP-ul pe loc) | portat (WP-R din 8.11, în commit-ul care mută aici „ultimul commit revizuit”; ruta `POST /admin/products/{id}/stoc-erp` a pluginului `erp`, cu jetonul formularului; `ErpStock::flush` golește și eșecul și codurile necunoscute ținute minte 60 s, WP-12 C3; butonul apare doar lângă un stoc venit din ERP) |
| `48aefa3` | 05.11 | Email-uri: Enter în blocul Header face rând nou (în editor, în previzualizare și în emailul trimis), ca la blocul Text | portat (WP-R din 8.11, în commit-ul care mută aici „ultimul commit revizuit”; `NewsletterService`, `views/admin/emails.php`) |
| `c1db9cc` | 05.11 | Editor email: și pe pânza editorului blocul Header păstrează rândurile noi | portat (WP-R din 8.11, în commit-ul care mută aici „ultimul commit revizuit”; `views/admin/emails/builder.php`) |
| `c47f270` | 06.11 | BT iPay: adresa din `orderBundle` (`postAddress`, livrare și facturare) tăiată la ultimul cuvânt întreg din 50 de caractere: producția refuză mai lung (cod 8), sandbox-ul nu verifică; codul 8 la înregistrare nu mai e afișat ca eroare de rambursare | portat (WP-R din 8.11, în commit-ul care mută aici „ultimul commit revizuit”; `BtIpayGateway::taieLaCuvant`, același cod) |

`b632294` și `b3781a4` merg mai departe decât Biovitality: cheile de ofertă care s-ar ciocni (o ofertă
nouă care ar primi cheia păstrată a alteia, o cheie dublată) primesc altă variantă, o cheie care nu e
text nu strică salvarea, iar categoria principală a unei postări existente rămâne aceeași cât timp e
bifată. BV nu le are (`c64fc2d`, `3ea6a31`); le primește odată cu codul comun, la adoptare (rândurile
din secțiunea Biovitality). Dovada: `tools/dev/compara-cu-baza.sh` (salvările din admin, față de
Bioscem `9f59e79`).

Livrarea 2 SEO și avertismentul pe produs (`6c8c789` … `4254ca4`, WP-R din 20 octombrie) sunt doar pe Bioscem:
Biovitality, vertij și grafoanaytis le primesc abia odată cu codul comun, la adoptare (cu datele lor în pachet:
`seo.json` → `livrare_retur`, `logo_antet`, `flux_merchant`, `titluri`; fără ele nu declară livrare, retur sau
logo WebP). Dovada pentru Bioscem: `tools/dev/compara-cu-baza.sh` față de Bioscem `4254ca4`, fără nicio
intrare în `$porturiBioscem`: paginile (categoriile vechi, fluxul, poza de distribuire, avertismentele coșului)
și 11 cazuri de salvare (antetul cu logo-ul și linkurile vechi, câmpurile SEO ale categoriilor și mărcilor,
numele magazinului, livrarea cu prețuri fixe, avertismentul salvat, golit și neatins, fereastra din coș,
comanda refuzată fără bifă și comanda cu bifă, cu emailul și Admin → Comenzi); față de Bioscem `9f59e79` pică
fiecare dintre ele.

Livrarea 4 SEO (`5359ec6` … `070e1af`, WP-R din 28 octombrie) la fel, doar pe Bioscem. Dovada: comparația față de
Bioscem `070e1af`, fără nicio intrare în `$porturiBioscem`, cu licența `toate` și `bioscem`: paginile (inclusiv 404 fără
canonical, „Produse similare”, H1-ul paginilor fără) și cazurile noi de salvare: livrarea cu prețuri fixe (regula D și
termenul implicit), termenul din setări (cu valori greșite), căutarea cu noindex și paginile 404 noi (căile excluse cu „//”,
linkul de plată greșit, HEAD cu majuscule), /blog fără articole (noindex, „Blog & Resurse” ca H1), pozele refăcute (cu
pozele vechi de test puse de `compara-cu-baza.sh` la exact mărimea din pachet, una schimbată: rămâne PNG-ul) și produsele
similare alese în admin; față de Bioscem `4254ca4` pică 55 de pagini și cazuri. Istoricul (`--baza=f5ae5ea`) are
diferențele livrării 4 în `$porturiBioscem`, pe commit-uri (secțiunea „Produse similare” cu produsele verificate
independent de cod).

Newsletterul (`e2e2d77` … `739f58c`, WP-R din 30 octombrie) la fel, doar pe Bioscem: Biovitality, vertij și grafoanaytis îl
primesc odată cu codul comun, la adoptare (rândul din lista „Ce se vede” a fiecăruia; înfățișarea șabloanelor din pachetul lor,
`tema.json` → `newsletter`, altfel neutră). Dovada: comparația față de Bioscem `739f58c`, cu licența `toate` și `bioscem`:
paginile newsletterului (lista, abonații, builderul unui template) și șapte cazuri de salvare: dubla confirmare (formularul,
GET și POST pe link, linkul expirat, ⟲ refuzat la „neconfirmat”), dezabonarea cu buton și „cu un clic”, linkul vechi (pagina
fără token, POST-ul direct 403, emailul cu linkul nou, unul pe zi), lista „nu trimite” (ștergerea, adăugarea refuzată, nota
limitei globale, statisticile), „Trimite acum” (fiecare o dată, statisticile pe oameni, a doua apăsare), oprirea, programarea
și anularea ei, builderul pe pași (salvarea din pași, lista de verificare, 409 pe un newsletter trimis); față de Bioscem
`070e1af` pică 10 pagini și cazuri. Ce nu se vede în pagini (lacătul, încercările, limitele, curățenia, pluginul oprit) îl
verifică `tools/dev/test-newsletter.php` (în testul de fum). Istoricul (`--baza=f5ae5ea`) are diferențele celor trei pagini
în `tools/dev/lib/declaratii-newsletter-istoric.php`, pe commit-uri.

Rularea din 8 noiembrie (`3fa8ad2` … `c47f270`, înaintea adoptării Bioscem): BT iPay, ridicarea personală, bulina, stocul din ERP
și blocul Header. Dovada: comparația față de Bioscem `c47f270`, cu licența `toate` și `bioscem`, 0 diferențe, cu două cazuri noi
de salvare (bulina în lei și în procente, cu și fără șablonul produsului; checkout-ul cu ridicarea pornită, adresa sediului din
înghețare). Ca paginile să iasă ca la Bioscem, un site cu adresa sediului scrisă are în checkout stilurile și scriptul ridicării și
cu bifa oprită (`RidicarePersonala::configurata`); Biovitality (fără adresă) și orice site fără ea au paginile de dinainte, iar
bulina e doar cu `produs_bulina_reducere` (Bioscem înghețat 1). Istoricul (`--baza=f5ae5ea`) are diferențele lor în
`tools/dev/lib/declaratii-ridicare-bulina-istoric.php`. Ce nu se vede în pagini (anunțul la aprobarea din ERP, ruta stocului)
îl verifică `tools/dev/test-pluginuri.php` (D); calculele, `compara-calcule-local.sh` față de `c47f270` (lucrătorul dă al
șaptelea argument al `adminRecalcShipping` doar unui cod care îl are pentru transportul gratuit al produsului).

## Biovitality (de la `f7d15ba`)

**Deja în CMS** (le are Bioscem, deci și CMS-ul): `bbfc9bc` integrarea ERP; `adeea74` capcana anti-bot;
`81bda7a` Lot A; `2622237`, `f76eda8`, `1d48301`, `83b14e1`, `3021542`, `ff0cb6d` Lot B (pentru `3021542`
varianta Stripe a linkului de plată portată în WP-20, X5: `PaymentLink::PROCESATOR_STRIPE`, după BT și EuPlătesc;
dovada pe datele BV: WP-11b); `5d071e2`, `18d44ab` Lot C; `9f5b196`, `98f81b6`
(portate din Bioscem); `1b0d61f` tab „Sertar Oferte”; `fca58bd`, `c32bc8d` chat live (Bioscem l-a primit din BV);
`0fadb19` data nașterii pe liste; `f78ecb7` coloana „Cui a fost dat” (echivalentul Bioscem
`promoProductRecipientsApi`; fereastra pe două zone de la 🎁, cu istoricul comenzilor clientului, scăpată atunci, portată pe
10 noiembrie 2026: `orderClientPromo` dă și `history`); `4acb250` linia de produs dublată (Bioscem `11b1040`); `88b7f4d` unire.

| Commit | Data | Subiect | Stare |
|---|---|---|---|
| `9cca65b` | 19.08 | Promoționale: fereastra „Cui a fost dat” derulează | portat (WP-21, C13: stilul în marcajul `bv:promo-export`, totalul lipit sus declarat în `$porturiBiovitality`) |
| `2ebc0cb` | 19.08 | Produse promoționale: export Excel | portat (WP-21, C13: `App\Support\XlsxWriter` în nucleu, fără rezerva în `public/uploads`; `GET /admin/promo-products/export`) |
| `657c0cf` | 19.08 | Promoționale: momentul acordării și operatorul | portat (WP-21, C13: `produse_promo/0031`; `given_by` = emailul adminului) |
| `6cc6fc5` | 20.08 | Eliberarea lacătului de sesiune pe cererile de fundal | portat (WP-12, 21 octombrie): C4 `elibereazaSesiunea()` în heartbeat (formularul din sesiune citit înainte), sumarul coșului, cele mai vândute și catalog; C3 `ErpClient::fromDbRapid`, cu 3 secunde (planul SEO §8.12, B6) în locul celor 4 din BV. Dovada: `tools/dev/test-reparatii.php` (E, F) |
| `9f076f8` | 20.08 | FANbox: „Ramburs” devine „Plata la FANbox” | nu se portează (CMS păstrează Bioscem `705371a`, C16) |
| `95f904f` | 20.08 | Newsletter: diagnostic destinatari, filtre și paginare | portat (WP-21, C11a, C11b: filtrele și paginarea pe server; scriptul ca `tools/newsletter/diagnostic-campanie.php`, fără `--emailuri`) |
| `8ba8ddd` | 20.08 | Recenzii: filtru anti-spam și secțiunea Spam | portat (WP-21, C10: `App\Support\ReviewGuard`, `recenzii/0030`; limita pe adresă cu `IpClient::adresa()`/`conditieLimita()` din WP-12b, nu cu `CF-Connecting-IP`/`X-Forwarded-For` ca în `ReviewGuard::ip` din BV; fără DDL la cerere) |
| `649c837` | 20.08 | Analiza competiției (+ mici schimbări în emails) | portat (6 nov, pluginul `concurenta`: `ConcurentaController`, migrarea adoptivă `concurenta/0060`, jetonul CSRF pe fiecare POST, „Doar în magazin” citit din bază; dovada: `tools/dev/test-concurenta.php`); partea de newsletter în WP-21 (C11) |
| `f4dd2c0` | 20.08 | Statistici newsletter fără reîncărcarea paginii | portat (WP-21, C11a) |
| `4f65fd9` | 20.08 | Galeria din selectoare nu se mai descarcă la fiecare pagină | portat (WP-12, C7: `loading="lazy" decoding="async"` pe cele 6 poze ale selectoarelor; declarat în `$porturiBiovitality`) |
| `0c682b3` | 21.08 | Recenzii: detectorul prinde injecțiile boolean | portat (WP-21, C10) |
| `855dab2` | 21.08 | Popup newsletter: CSS și JS în fișiere | portat (WP-21, C11e: `public/assets/{css,js}/optin-popup.*`, la fel; antetul BV le cere, G-vizual cu popup-ul deschis la adoptarea BV) |
| `c64fc2d` | 21.08 | Ofertele nu mai reînvie; salvarea nu mai așteaptă ERP-ul | C1 portat prin Bioscem `b632294` (`62349a2`; varianta Bioscem tratează în plus cheile care se ciocnesc, BV o primește la adoptare); C2, C3, C6 portate (WP-12, 21 octombrie; C3 ține minte în plus, 60 de secunde, codurile pe care ERP-ul nu le cunoaște, G-m3; C2 dovedit de cazul de salvare „reparație” din `compara-cu-baza.php`, C6 declarat în `$porturiBiovitality`); C5 nu se portează (înlocuit de migrări, WP-05) |
| `d19a8ca` | 25.08 | Panoul de căutare peste benzile de anunț | nu se portează (anulat de `6583720` în aceeași zi; BV = CMS) |
| `6583720` | 25.08 | Revine la straturile de dinainte în layout | nu se portează (anulează `d19a8ca`) |
| `f5486ee` `6ee0f79` `e5c2b11` `375c36b` `9945580` `282f24f` `74fd7e4` `e2de3cb` `b43ade2` `771bfa2` `5ef9fe7` `5f1abee` `168e78d` `a59d950` `9c1286b` `370f97d` `274bddd` `f9b4d78` | 26–31.08 | bunny.net, fișiere de lucru, rolul „Cloud user”, parole pe foldere, aplicația Windows | portat (6 nov, pluginul `fisiere_cloud`: `BunnyStorage`, `FileLocks`, `FileVersions`, `FolderPasswords`, `AppTokens` copiate fără `ensureSchema`, `DesktopApiController` neschimbat, `FisiereCloudController`, migrarea adoptivă `fisiere_cloud/0059`, rolul `Auth::ROLE_CLOUD`; în plus jetonul CSRF pe fiecare POST din admin; dovada: `tools/dev/test-fisiere-cloud.php`, aceleași răspunsuri ale API-ului ca codul Biovitality); aplicația C# rămâne în repo-ul Biovitality, neschimbată (P2) |
| `7ee1a86` `729d6fa` `ea927aa` | 31.08–04.09 | Analiza competiției: campanii, filtre, golire, „doar în magazin” | portat (6 nov, pluginul `concurenta`, cu `649c837`) |
| `153b633` | 31.08 | Partenerii într-o bandă care se derulează | pachetul BV (temă, Etapa 4, P5) |
| `c078bd5` | 31.08 | Blog: imagini redimensionabile, H5/H6, lățimea copertei, ciornă | partea publică portată (WP-22: `blog_posts.featured_image_width` din `blog/0033`, coperta îngustată în orice șablon, `{{blog_image_width}}`, stilurile H4–H6 și ale pozelor în șablonul implicit doar cu `blog_avansat`); editorul (pozele redimensionabile, H5/H6, glisorul copertei) și „Salvează ca draft” portate (WP-23: `views/admin/blog-post-editor.php`, câmpurile noi scrise separat, ca pe o bază fără `blog/0033` postarea să se salveze ca înainte) |
| `14d19dc` | 03.09 | Blog: import din WordPress, referințe, etichete | schema și `BlogReferences`, `Slug` portate (WP-22: `blog/0033`, `App\Support\Slug::make/unique` lângă `simplu()`/`categorie()`); importul portat (WP-23: unealta internă `migrare_wordpress`, `tools/migrare-wordpress/import-wordpress-posts.php` cu `WordPressExport` și `WordPressContent` lângă el, fără DDL — cere migrarea `blog/0033` —, pozele în `uploads/blog` prin `Paths`, `--post-type` implicit `post` (BV: `project`), exportul șters după o rulare reușită, `--pastreaza-sursa`) |
| `9c549c7` | 03.09 | Blog: cuprins, bibliografie, articole similare, etichete | randarea portată (WP-22: `BlogToc`, `BlogReferences`, `BlogRelatedPosts`, tokenurile noi, stilurile în `public/assets/css/blog-avansat.css` încărcat doar pe un articol care le folosește, nu în `app.css`; cuprinsul, șablonul implicit nou și secțiunea „Articole interesante” umplută de pe server doar cu `blog_avansat`, Bioscem înghețat 0; bibliografia și etichetele mereu); editorul (referințe, etichete, dialogul de link, textul alternativ) portat (WP-23) |
| `263b520` | 03.09 | Blog: căutare și filtrare pe categorii și etichete | portat (WP-22: `BlogSearch`, căutarea și chips-urile doar cu `blog_avansat`; `/blog/categorie/{slug}`, `/blog/eticheta/{slug}` mereu, cu 404 pentru una necunoscută sau o categorie inactivă, unde BV dă o listă goală cu 200; noindex pe căutare și canonical-ul filtrelor rămân la WP-39, BV-B5) |
| `49c4f5b` | 03.09 | Blog: previzualizare desktop/telefon, card Google | portat (WP-23: `POST /admin/blog/posts/preview`, cu fonturile și CSS-ul temei din pachet în loc de cele scrise fix; cardul Google în editor, cu gazda și numele site-ului, nu „biovitality.ro”; componenta comună a cardului rămâne la WP-37) |
| `84e29a9` | 03.09 | Parteneri care curg, bulină la recenzii, bloc video în newslettere | bulina portată (WP-21, C10: `insigna` în catalogul meniului, fără spam, setarea `recenzii_insigna_meniu`, Bioscem înghețat 0), blocul video portat (WP-21, C11d: `VideoEmbed::copertaSiTitlu` în clasa venită din vertij, coperta doar din https și doar imagine, cel mult 5 MB); partenerii pachetul BV (P5) |
| `f5295b5` | 03.09 | Căutare mai rapidă în blog + documentație | portat (WP-22: `Slug::transliterariUnuLaUnu`, `BlogSearch`, `BlogRelatedPosts`; documentația în `docs/PLUGINURI.md`, `blog`) |
| `3ea6a31` | 03.09 | Editorul reține categoriile, etichetele și referințele | X1 (categoriile) portat prin Bioscem `89dcc4e` (`1df3771`), plus regula categoriei principale din Bioscem `b3781a4` (`dbd218c`), pe care BV nu o are și o primește la adoptare; etichetele și referințele portate (WP-23: `loadBlogPostById`, `syncBlogPostTags`, duplicarea) |
| `e2c33d3` | 03.09 | Paginarea postărilor nu mai sare în capul listei | portat (WP-23: `views/admin/blog-posts.php`; declarat în `compara-cu-baza.php` prin marcaje) |
| `6ea2cb1` | 03.09 | Banda cu parteneri pe desktop + derulare lină din cuprins | `blog-anchors.js` și `.bv-anchor-flash` portate (WP-22: doar pe un articol care are cuprins, citări, bibliografie, etichete sau articole similare, nu pe fiecare pagină); partenerii pachetul BV |
| `b9fcaf8` | 03.09 | Coloanele: culoarea coloanei nu mai e acoperită | portat (WP-21, C11c; `transparent`/`none` scrise rămân ca înainte, doar fundalul gol nu mai scrie nimic) |
| `90afd46` | 08.09 | Template-uri de produs: pachete cu produse din magazin | câmpurile portate (WP-19, C14d: `template_only` cu migrarea `catalog/0027`, tipul „Imagine” cu selectorul galeriei, filtrul câmpurilor după șablon în editor, câmpul „html” ca markup după `catalog_camp_html_brut`, Bioscem înghețat `0`); pachetele portate (5 nov, pluginul `pachete_produse`, `App\Support\PacheteProduse`: conținutul pachetului în editorul produsului, caseta arătată doar când șablonul ales folosește un slot, salvată într-o instrucțiune separată doar când formularul a trimis câmpul; sloturile `{{bundle_item_N_name\|desc\|qty\|url\|image_url\|image}}` și `{{bundle_items_count}}` în șablonul produsului, goale fără plugin; codurile în lista editorului de șabloane, ca la BV) |
| `83067d3` | 08.09 | Instalarea creează coloanele pentru pachete | portat (5 nov: migrarea adoptivă `pachete_produse/0055` pentru `products.bundle_items_json`; `template_only` era deja în `catalog/0027`) |
| `2b8a618` | 09.09 | Checkout, transport gratuit, produse inactive, ordine manuală | produsele inactive și ordinea manuală portate (WP-19: C8 cu `catalog_ascunde_inactive`, Bioscem înghețat `0`, linkul de ciornă cu cheia din `catalog/0026`; C14b `App\Support\ProductOrder` + sortarea „Ordinea din catalog” a GR); transportul gratuit portat (WP-20, C14a); textul Stripe din checkout nu se portează (C15) |
| `1d4bee2` | 09.09 | Cod de pagină pentru produsele unui template | portat (WP-19, C14e: `{{products_by_template:…}}`, cardul în `product-card.php` cu markup-ul catalogului de azi, octet cu octet) |
| `b9e3ddc` | 09.09 | Bifa care scoate un produs din lista magazinului | portat (WP-19, C14c: `hidden_in_catalog` din `catalog/0026`) |
| `57447e0` | 09.09 | Editorul spune ce câmpuri a ascuns și de ce | portat (WP-19, C14d) |
| `afc6fd7` `7391226` | 09.09 | Coșul arată pachetele care conțin produsul | portat (5 nov, pluginul `pachete_produse`: `bundle_hints` pe liniile lui `CheckoutCalculator::buildSummary`, cu regulile `ProductBundles`; caseta din pagina coșului și din coșul flotant, cu stilurile BV într-o foaie a pluginului, `public/assets/css/pachete-produse.css`, încărcată doar când un produs din coș are pachete; „Schimbă în pachet”: `POST /cos/schimba-pachet` și `POST /api/cart/swap-bundle`, ale pluginului, `PacheteProduseController`, cu verificările BV. Dovada pe datele inventate: `tools/dev/test-calcule-bv.php`, C1–C5, față de BV `d95598e`; pe copia BV, `compara-calcule.php --profil=biovitality` compară acum coșurile cu pachete) |
| `a14df64` | 09.09 | Transport gratuit din produs, respectat peste tot | portat (WP-20, C14a: `products.free_shipping` din `magazin/0028`, coșul, cota FAN, cele trei recalculări din admin cu transportul pus de mână înainte, datele Google; dovada pe datele BV: WP-11b) |
| `222ed71` | 12.10 | Cupoane unice: produsele se schimbă în masă | portat (WP-21, C12; produsele cupoanelor din pagină în datele marcajului, nu în atribute pe rând) |
| `aed0cee` | 15.10 | Codul de cupon acceptat cu spații | portat (WP-20, C9; dovada pe datele BV: WP-11b) |
| `cc231e4` | 19.10 | AWB: numărul de colete ales în ERP la aprobare | portat (`4915478`, din Bioscem `de5c2b0`); la trecerea BV înghețare `fan_kg_max_colet=0` |
| — | — | Contul arată doar comenzile legate de cont | nu se face pe BV (decizia OD-47, 19.10): doar în codul comun, regula nucleului din WP-25; la trecere intră în „ce se schimbă” al BV |

**Ramuri BV neunite în ramura de lucru** (de verificat cu raportul „live vs repo” din Etapa 0; implicit nu se portează):
`claude/migrate-two-sites-backend-gl3heg` → `a5cceb7` (setarea sertarului de oferte; echivalentul a intrat prin
`1b0d61f`), `d9ae088` și `de200b3` (`wk-compat.css/js` pentru clasele `wk-*` din conținutul importat din WordPress;
dacă BV live le are, devin CSS de temă BV în Etapa 4), `5ef9706` + anularea `308b369`;
`claude/bunny-admin-access-zone-8eqier` → `63dc58b` (același conținut ca `f5486ee`).

| `779e0d8` | 21.10 | Aplicația de desktop: executabilul construit se păstrează 14 zile | nu se portează (doar `.github/workflows/`, construirea aplicației Windows a BV; CMS-ul n-are `.github/`) |
| `0e54737` | 30.10 | Conturi: adresa de email se confirmă înainte de puncte și comenzi (contul nou cu `email_confirmed_at` NULL și linkul pe email, GET = butonul, POST = confirmarea; login-ul refuzat până la confirmare, cu „Retrimite emailul”; punctele și comenzile fără cont doar pentru o adresă confirmată; Google confirmă, iar pe un cont cu parolă neconfirmat golește parola; resetarea parolei confirmă și închide celelalte sesiuni, `users.session_version`; setarea „Confirmare email la înregistrare”, `customer_email_confirmation_enabled`, implicit pornită) | portat: regula era deja în nucleu, mai strictă (WP-25, VT-C9 și revizuirea G-M4: `ConfirmareEmail`, `CustomerAuth`, `conturi_clienti/0036` și `0038`; BV înghețat `customer_email_confirmation_required` = 1 din 30 oct); în plus acum, în pluginul `conturi_clienti`: migrarea adoptivă `conturi_clienti/0053` pentru schema pe care o face codul BV (implicitul `CURRENT_TIMESTAMP` al lui `users.email_confirmed_at` devine NULL, altfel orice cont nou ar fi confirmat; `customer_email_confirmations.email`/`expires_at` primesc valori implicite; `email_hash` din `email`, ca linkurile trimise de BV să meargă), linkul vechi `GET /contul-meu/confirmare/{token}` → 302 spre `/cont/confirmare/{token}`, bifa „Confirmare email la înregistrare” în Admin → Conturi clienți (pe `customer_email_confirmation_required`), iar pasul `site/biovitality/0001_confirmare_email` duce pe codul comun valoarea `customer_email_confirmation_enabled` = 0 scrisă pe site (înghețarea: cheia BV în `fara_inghetare`); diferențele în `site-uri/biovitality/ce-se-schimba.md`. Bioscem n-are funcția (`739f58c`): neschimbat, bifa nouă e oprită |
| `1b12286` | 02.11 | Comenzi: comanda anulată se poate deschide cu „Detalii” | deja în CMS (Bioscem `739f58c` are „Detalii” și „Restaurează” pe comanda anulată, deci și codul comun; lista refăcută în faza D le păstrează): nimic de portat; „Restaurează” e în plus pentru BV (rând în `ce-se-schimba.md`) |
| `d95598e` | 03.11 | FAN: serviciul care primește un singur colet — AWB-ul se reîncearcă cu 1 colet | portat (`e7e95f1`, din Bioscem `3fa8ad2`, același cod) |

Biovitality nu are livrarea 2 SEO, avertismentul pe produs și livrarea 4 SEO ale Bioscem (`6c8c789` … `070e1af`,
20–21.10): le primește odată cu codul comun, la adoptare (Etapa 4; lista din `site-uri/biovitality/ce-se-schimba.md` le
trece atunci: noindex pe căutare și pe /blog gol, 404 fără canonical și pagina 404 a magazinului pe /blog/x și
/categorie/x, H1-ul din titlu pe paginile fără, „Produse similare” din aceeași categorie, HEAD cu majuscule; termenul de
livrare și pozele WebP doar cu datele lor în pachet).

## vertij (de la `6d48cd8`)

**Deja în CMS** (oglinda unor commit-uri BV de dinaintea desprinderii Bioscem): `123f873` (= BV `2ff4dd1`),
`e044174` (= `64d245c`), `132a9c1` (= `619da25`), `2d8d407` (= `7773149`). `66a9af2` e o unire.

| Commit | Data | Subiect | Stare |
|---|---|---|---|
| `7c1ae16` | 29.06 | Cache: browserul revalidează mereu | portat (WP-15, VT-C2: setarea `page_cache_browser_policy`, implicit `revalidate`; Bioscem, Biovitality și grafoanaytis înghețate `max_age`, decizia OD-18) |
| `5a50703` | 29.06 | Formularul de contact spre emailul site-ului | nu se portează (Bioscem `cad75e0`, `contact_form_recipients`; înghețare VT) |
| `7519384` | 29.06 | Slidere pe mobil + sigla SVTH | verificat în WP-24 (N11): CSS-ul sliderului e deja în CMS (`scroll-snap-stop:always`, fără `touch-action:pan-x`, prin BV `7773149`/`c2959f3`); sigla = conținut VT |
| `b0aa083` `e577b94` `01e2773` `76dd45e` | 12.07 | Slider `{{category_posts}}`: carduri de eveniment și navigare | portat (WP-24, VT-C4: cardul de eveniment doar pentru postările cu dată, cu `PozeOptimizate::dimensiuni`; `position:relative` doar pe media cardului de eveniment; navigarea card cu card și pentru Bioscem, declarată) |
| `32db865` `b032fae` `1f28376` `8412906` | 22.07 | Donații Stripe: fundație, popup, mod „Exemplu” | portat (9.11.2026, pluginul `donatii`: `DonationService`, `DonatiiController`, fereastra din `layout.final_body`, `/api/donations/intent`, migrarea adoptivă `donatii/0062`; dovada `tools/dev/test-donatii-membri.php` față de vertij `9ab7999`) |
| `1fbd151` `6d50d39` `fd766f6` | 22.07 | Cache de pagini: integritate la scriere, citire, 304 | portat (WP-15, VT-C1; cheia cache-ului și TTL-ul de 60 s cu stocul din ERP ale codului comun păstrate) |
| `4ac772b` | 22.07 | Logger fatal + nu memora pagini incomplete | portat (WP-15, VT-C1, VT-C3: `storage/logs/fatal.log` prin `Paths::stocareSite`, calea fără query string) |
| `265db83` `67319f7` `ff3c46e` `c1abee4` | 07.08 | Tokenurile `category_event_rows`, `category_grid_paged` | portat (WP-24, VT-C4: tokenurile în `blog.tokenuri`, ajutorul și chenarul din editorul de pagini; colțurile forțate din `c1abee4` doar în grila paginată, `.vter .vtcg__card`) |
| `5e1d8bd` `6c4d97c` | 07.08 | Paginile de cont și resetare în culorile brandului | portat (9.11.2026: tema pachetului vertij, `site-uri/vertij/tema/tema.json` → `/tema/css/cont.css`, aceleași reguli pe aceleași clase; foaia temei, nu un `<style>` în vedere) |
| `833baa9` | 07.08 | Tokenul `{{auth_form}}` | portat (WP-25, VT-C5: capcana codului comun, culoarea temei, câmpurile pluginului prin `inregistrare.formular`) |
| `d3439a5` `66b080d` `da85d3d` `ffa3d9c` | 30.08–05.10 | Conturi profesionale, categorii de membri, cereri noi | portat (9.11.2026, pluginul `membri`: `ProfessionAccounts`, `MembriController`, profesiile și câmpurile lor, verificarea, activarea plătită, cererile noi, migrarea adoptivă `membri/0063`; dovada `test-donatii-membri.php`) |
| `93cac7a` | 06.09 | Pagina de cont refăcută, butonul de cont din antet | registrul tab-urilor portat (WP-25, VT-X3: `cont.taburi`, `cont.antet`); layout-ul refăcut nu (OD-20, recomandarea); `header_account_label` WP-16 (VT-C6) |
| `50ef812` | 06.09 | Confirmarea emailului, emailuri de cont cu brand | confirmarea portată ca opțiune a nucleului (WP-25, VT-C9, OD-19: `users.email_confirmed_at`, `customer_email_confirmations`, `/cont/confirmare/{token}`); WP-17 (VT-C7); restul portat în `membri` (9.11.2026: linkul cu parolă al contului profesional, `confirmare.link_plugin` / `confirmare.foloseste_plugin`, logarea blocată până la confirmare, `logare.blocata`) |
| `af8ab87` `46ba1d3` | 06.09 | Poza de profil pe avatar, lățimea paginii de cont | portat (9.11.2026: poza în `membri`, punctul `cont.profil`, `/contul-meu/poza`, pozele în `public/uploads/gallery/profile`; lățimea paginii: WP-25, VT-X3) |
| `7a70d26` `3d37fb7` | 06.09 | Emailul în afara adresei paginii; înregistrare reluată | portat (WP-25: linkul doar ca token, nu ca adresă de email în pagină; reluarea înregistrării e punctul `inregistrare.cont_existent` al pluginului `membri`) |
| `3441d4a` `1ad53e1` | 06.09–05.10 | Fără numele clientului anterior în site și admin | portat (WP-16, VT-C6: identitatea din setări și din pachet, clichetul numelor de client; titlul „Cotizația mea” al activării în `membri`, 9.11.2026) |
| `26c74f9` | 06.09 | Bugetul de retrimitere separat | portat (WP-25, VT-C8: 5 la 15 minute, rândurile „resend”, cu regula IPv6 /64 a codului comun) |
| `e707086` | 06.09 | Trimitere SMTP reală | nu se portează (CMS are varianta aliniată DMARC, `OrderMailer.php:716-729`); diagnosticul în WP-26 |
| `a7177e8` `b52208e` | 06.09–05.10 | Sigla și culorile linkurilor în emailuri | portat (WP-17, VT-C7: plăcuța albă a siglei și culorile pe `<span>` în `BrandedEmail`); `scrollbar-gutter` din pagina de cont a `a7177e8` ține de layout-ul refăcut al contului, nu se portează (OD-20) |
| `7c2a1a2` | 05.10 | Pregătire pentru domeniul oficial (sesiune, link coș) | nu se portează (Bioscem `af56687`, VT-C12/C14) |
| `dc52498` `b3967d3` `24bca44` `5359797` `ca1120c` | 05.10 | Donații lunare, chitanțe, versiunea API Stripe | portat (9.11.2026, `donatii`: donațiile lunare prin abonament, `invoice.paid`/`invoice.payment_succeeded`, oprirea din cont, chitanțele Stripe; VT-D1…D4); `StripeGateway` portat (WP-15, VT-C10: plus `Stripe-Version` din `stripe_api_version`, `Idempotency-Key`, `listWebhookEndpoints`); dispecerul portat (WP-25, VT-X1: `StripeEvenimente`, `stripe_events`, „Verifică webhook-ul”) |
| `ad1d792` | 20.10 | Secțiunile pentru medici și pacienți: zece categorii de blog și zece pagini (scriptul `seed-content-sections.php`), blocurile HTML din `docs/pagini/` | nu se portează (conținutul VT, deja în baza lui; ca `docs/templates` la Bioscem, decizia OD-34); repararea panoului „Evenimente pentru pacienți” e tot conținut (HTML-ul paginii) |
| `0fc2b2c` | 20.10 | Câmpul de video al postării: linkuri YouTube și Vimeo (`VideoEmbed`), un singur loc pentru postare și evenimentul următor; șablonul „Articol cu imagini și video” | portat (`78e1d36`: `VideoEmbed`, `SiteController`, `NextEvent`, `BlogTemplateFields`, editorul postării; pluginul blog). Șablonul îl face scriptul de conținut VT (nu se portează). Pentru Bioscem: rând în `site-uri/bioscem/ce-se-schimba.md`, textul editorului declarat în `$porturiVertij`, iar un fișier .mp4 rămâne `<video>` exact ca azi (caz „regresie” în `compara-cu-baza.php`). Diferență față de vertij (revizuirea portului, 20.10): playerul YouTube/Vimeo se încarcă singur doar cu acordul pentru cookie-uri, altfel la apăsarea casetei „Pornește videoclipul”; Vimeo cu `dnt=1` (rând în `site-uri/vertij/ce-se-schimba.md`; ambele ramuri declarate în `$porturiVertij`, cazul „blog: un link YouTube/Vimeo”). Biovitality are altă clasă cu același nume (`App\Support\VideoEmbed`, coperta videoului în newslettere, `84e29a9`): WP-21 (C11d) le pune împreună în aceasta |
| `7d7d8cc` | 26.10 | Plata activării în listele de cereri și utilizatori; `&nbsp;` din rezumatele cardurilor (`PlainText`) | portat (9.11.2026: ultima plată a activării în listele de cereri și în lista utilizatorilor, punctul `admin.utilizatori.coloane`; `App\Support\PlainText` în `CategoryPosts`, textul și rezumatul articolului, importul, emailurile adminului. Pentru Bioscem: rând în `site-uri/bioscem/ce-se-schimba.md`, `{{blog_content}}` declarat în `$porturiVertij`) |
| `b0a81e1` | 26.10 | Derularea tabelelor late doar pe cele două liste (`.admin-table-scroll`) | portat (9.11.2026: `.admin-table-scroll` pe lista cererilor și pe lista utilizatorilor, doar cu coloanele pluginului `membri`). Cele două capturi din dosarul `undefined/` nu se portează |
| `9ab7999` | 28.10 | Șablonul postării de eveniment (`docs/sabloane/eveniment.*`) | nu se portează (conținutul VT, ca `ad1d792`, decizia OD-34) |

vertij nu are livrarea 2 SEO, avertismentul pe produs și livrarea 4 SEO ale Bioscem (`6c8c789` … `070e1af`, 20–21.10): le
primește odată cu codul comun, la adoptare (Etapa 4; `site-uri/vertij/ce-se-schimba.md` le trece atunci, după pluginurile VT).

## grafoanaytis (de la `87aaa90`)

grafoanaytis nu are livrarea 2 SEO, avertismentul pe produs și livrarea 4 SEO ale Bioscem (`6c8c789` … `070e1af`,
20–21.10): le primește odată cu codul comun, la adoptare (Etapa 4; pe un site fără pluginul magazin, avertismentul și fluxul Merchant nu apar).

| Commit | Data | Subiect | Stare |
|---|---|---|---|
| `509354b` | — | Temelia vizuală: brand și Bootstrap 5 | cheia `bootstrap` portată (WP-13, 22 octombrie: `tema.json` → `bootstrap`, Bootstrap 5.3.8 în nucleu, `public/assets/vendor/bootstrap/`, aceiași octeți ca la GR; docs/PACHETE.md); restul în tema GR, `tokens.css` (GR-19) (17 noiembrie 2026: `site-uri/grafoanaytis/tema/`) |
| `21bbb02` | — | Paginile site-ului, front-end desprins de tema veche | `incarca_app_css` portat (WP-13, 22 octombrie: fără `app.css` pe paginile publice, adminul îl păstrează); conținutul pachetul GR (GR-20) |
| `9d7d0fa` | — | Instalarea nouă fără resturi | nu se portează (valorile implicite → înghețarea GR, GR-22) |
| `74e4b25` | — | Pagini pe tot ecranul, încărcare multiplă în galerie | încărcarea multiplă portată (WP-15, GR-05: plus mesajul cererii peste `post_max_size` și un rând în jurnalul adminilor); `main: lat` și mesajele în containerul lor (`flash: bootstrap`) portate (WP-13, 22 octombrie) |
| `50f5d28` | — | Pagina Produse în meniu | pachetul GR (GR-20); implicitul → GR-22 |
| `2c11526` | — | Formularul GDPR adaptat | de portat (WP-18, GR-03) |
| `86ca09b` | — | Fontul Rubik, meniu cu majuscule | Rubik portat (WP-13, 22 octombrie, GR-07: `public/assets/vendor/fonturi/rubik/`, aceleași greutăți și fișierul variabil al lui GR, o singură copie pe subset; `tema.json` → `fonturi`, `fonturi_google: false`); restul pachetul GR |
| `94a44db` | — | Banda de clienți, imaginile clientului | pachetul GR; `optimizeaza-imagini` portat în WP-40 (B5: `scripts/optimizeaza-imagini.php`, variantele 160–1200 px ale nucleului); `mapeaza-imagini` nu se portează |
| `873383e` | — | Imaginile lipsă arată a machetă (`imagini.js`) | portat în tema GR (`js_final`, GR-19) (17 noiembrie 2026: `site-uri/grafoanaytis/tema/`) |
| `9e21659` | — | Banner de proiect, pagina Companie, `install`/`seed` | codurile de ieșire portate în WP-05 (GR-02: `install.php` și `seed.php` ies cu 1, mesajul pe stderr); restul pachetul GR |
| `2ec6c26` `6b41718` `69b1852` | — | Inventarul golurilor, documentul pentru client, marcajele „[DE COMPLETAT]” | nu se portează (unelte GR, GR-21) |
| `b568a9c` | — | Catalog și cereri de ofertă în locul coșului | portat (WP-26, GR-15): pluginul `cereri_oferta` (`App\Support\CereriOferta`, `CereriOfertaController`, `{{product_quote_button}}`, `sertar-oferta.js`, lista din admin), textele ca setări (înghețate pe GR), migrarea `cereri_oferta/0037` în locul tabelului făcut din cerere, limita de 5 la 10 minute, CSRF în admin, numele în `confirm()` ca șir JSON; `ModPrezentare` nu se portează (GR-14a, garda o face deja) |
| `8f51fe4` | — | Serviciu → produsele lui → produsul | portat (WP-19: componenta `produse-categorie.php` cu textele neutre, GR-16; `{{produse_serviciu}}`, GR-17, calculat doar pe paginile care îl au, fără numărătoarea G2 din WP-10: inert unde nu e folosit) |
| `84c9f6b` | — | Josul paginii de produs: imagine mare, banda de similare | `{{product_produse_similare}}` portat (WP-19, GR-16: titlul și subtitlul în `catalog_similare_titlu`/`_subtitlu`, subtitlul GR înghețat; „Cere ofertă” doar cu `cereri_oferta` portat și pe site, WP-26); CSS-ul pachetul GR |
| `5f27a59` | — | Catalogul la `/produse` | portat (WP-19, GR-09: `catalog_pagina`, GR înghețat `produse`; /magazin 301 acolo; catalogul doar pe pagina din setare, nu pe orice pagină cu token — verificarea BS-V1 din WP-10 n-a rulat); CSS-ul pachetul GR |
| `810229c` | — | Săgeata din catalog buton real, poza principală în carusel | caruselul deja în CMS (GR-11); `ModPrezentare` nu; butonul verificat în WP-19: codul GR de la `d3c4b79` nu mai are rândul „Cere ofertă” pe card (punctul 13 al reviziei), doar CSS-ul lui, care e al pachetului GR; nimic de portat |
| `b480109` `8662320` | — | Brandul albastru, semnul de focalizare | portat în tema GR (`tokens.css`, GR-19) (17 noiembrie 2026: `site-uri/grafoanaytis/tema/`) |
| `d253903` | — | Pagina de servicii legată de sertarul de ofertă | portat (WP-26: lista din admin arată slug-ul unei cereri de pe o pagină de serviciu, „serviciu”); conținutul pachetul GR |
| `19a8784` | — | Pagina Produse fără sortare și fără butoane | `catalog_sortare_vizibila` portat (WP-19, GR-16; GR înghețat `0`); cardul fără rândul de jos gol fără magazin (WP-19, GR-16); restul pachetul GR |
| `f2f1596` | — | Sigla nouă, subsolul, filtre pe patru coloane | pachetul GR (GR-19, GR-20) |
| `b4159bd` | — | Pagini legale, buton „înapoi sus”, Companie | `buton_sus` portat (WP-13, 22 octombrie: ținta, ancora și scriptul ei din layoutul GR; înfățișarea `.sus` vine cu CSS-ul temei GR, GR-19, portat (17 noiembrie 2026: `site-uri/grafoanaytis/tema/`)); conținutul pachetul GR |
| `1ff9f88` | — | Catalogul în ordinea cerută de client | portat (WP-19, GR-08: o singură coloană `sort_position` cu BV C14b, sortarea `catalog`, `catalog_sortare_implicita` înghețat `catalog`; pasul `site/grafoanaytis/0001_ordine_catalog` mută `sort_order` ca rang dens, aplicat la adoptarea GR în Etapa 4) |
| `e927172` `49d8b9b` `9e1b62d` `e34fd31` | — | Animații, cifre, banda de sigle, antet care se strânge | portat în tema GR (`miscare.js`, `tokens.css`, GR-19) (17 noiembrie 2026: `site-uri/grafoanaytis/tema/`); antetul e conținut (Design site) |
| `d1bffca` | — | Toate mesajele spre cutia tipografiei | înghețarea GR (GR-22); `scripts/verifica-email.php` generic portat (WP-26, GR-21: fără adrese în cod, `--repara` cu valorile din parametri) |
| `fe0c041` | — | Reply-To = cine scrie; verificarea SMTP | Reply-To portat (WP-15, GR-01: SMTP, mail() și SendGrid; adresa doar dacă e validă); verificarea SMTP portată (WP-26, GR-21: `scripts/verifica-email.php`, domeniul contului SMTP față de expeditor, destinatarii ascunși; `diagnostic.php --email` doar cu numere, VT-O1) |
| `d3c4b79` | 18.09 | Banda de recrutare, PDF-uri în galerie, CSS-ul antetului | PDF-urile portate (WP-15, GR-04: doar din galerie, conținutul verificat — `%PDF-` și `getimagesize()`; stilul fișei în pagina galeriei); `{{an}}` portat (WP-15, GR-06: în footer și în antet, cu ajutorul din Design site); CSS antet deja în CMS (GR-12); conținutul pachetul GR (GR-13, GR-20) |
| `91a332c` `7bbc69e` `fbd2a08` `c2a96bc` `8f4a520` `f1c0161` `496402a` `257a831` `2ac291b` `34be948` `0eb923d` `c55fed0` `b1d9474` `bda8c32` `2305ad7` `8212267` `349bddb` `ae088a9` `79a8df0` `ae9ddc7` `1980696` `ef56a3e` `ba0b3ed` | — | Conținut, imagini și texte ale clientului | pachetul GR (GR-19, GR-20); regula din `496402a` (toate rândurile paginii de start) intră în importator |
| `6ea348f` `d2b7f4d` `466ab8c` `ed45094` `a145317` `d0b0114` `a19bae8` | — | Încărcări de fișiere brute („asset-uri noi”) | nu se portează (rămân în afara oricărui repo) |
