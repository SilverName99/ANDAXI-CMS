#!/usr/bin/env bash
# Porțile unui pachet de lucru (WP) din planul Etapei 1: rulează, în ordine, verificările
# pe care planul le cere pentru acel WP și se oprește la prima care pică. Nu există CI
# (.github/ lipsește), deci acesta e CI-ul: un WP se termină doar cu porțile lui trecute.
#
#   tools/dev/porti.sh --wp=WP-01                 # toate porțile WP-01
#   tools/dev/porti.sh --wp=WP-01 --porti=G-rute  # doar unele (de exemplu după o reparație)
#   tools/dev/porti.sh --lista                    # tabelul WP → porți și ce face fiecare poartă
#
# Raportul: $CMS_DEV_DIR/porti-<WP>.txt (doar date demo); ieșirea fiecărei comenzi în
# $CMS_DEV_DIR/porti-<WP>-<poartă>.log. Ultimul rând al raportului (rezumatul) intră în
# mesajul ultimului commit al WP-ului. Cod de ieșire 0 doar dacă toate porțile au trecut.
#
# O poartă a cărei unealtă nu există încă (vine într-un WP următor) pică, cu numele
# WP-ului care o aduce: nu se sare niciodată în tăcere.

source "$(dirname "${BASH_SOURCE[0]}")/comun.sh"

WP=""
DOAR=""
LISTA=0
for argument in "$@"; do
    case "$argument" in
        --wp=*) WP="${argument#--wp=}" ;;
        --porti=*) DOAR="${argument#--porti=}" ;;
        --lista) LISTA=1 ;;
        *) die "argument necunoscut: $argument (vezi începutul fișierului)" ;;
    esac
done

MINIM="$(php_min)"
[ -n "$MINIM" ] || die "nu găsesc 'php_min' în config/app.php"

# Porțile (planul, §2.5). Fiecare: descriere | comenzi (separate prin „ ;; ”) | WP-ul care aduce unealta.
declare -A DESCRIERE=() COMENZI=() ADUSA_DE=()
poarta() { DESCRIERE["$1"]="$2"; COMENZI["$1"]="$3"; ADUSA_DE["$1"]="$4"; }
poarta G-rute "fiecare rută are proprietar; instantaneul rutelor pe fiecare licență de test" \
    "tools/dev/php.sh tools/dev/verifica-rute.php --scurt ;; tools/dev/php.sh tools/dev/instantaneu-rute.php" WP-01
poarta G-cmp "HTML identic cu codul Bioscem (ultimul commit revizuit), pe baza în forma Bioscem (cms_dev_bioscem, din WP-14; cu faza emailurilor), licența „toate” și licența Bioscem" \
    "tools/dev/compara-cu-baza.sh ;; tools/dev/compara-cu-baza.sh --licenta=bioscem" WP-01
poarta G-cmp-istoric "la fel, față de f5ae5ea (codul dinaintea pluginurilor; livrarea 1 SEO și fiecare port din Bioscem de după el scoase explicit, pe commit-uri)" \
    "tools/dev/compara-cu-baza.sh --baza=f5ae5ea ;; tools/dev/compara-cu-baza.sh --baza=f5ae5ea --licenta=bioscem" WP-01
poarta G-plug "testele pluginurilor (A–G) și ale temei site-ului (T)" "tools/dev/php.sh tools/dev/test-pluginuri.php" WP-01
poarta G-plug-fiecare "testele pluginurilor plus fiecare plugin oprit pe rând (~20 min)" \
    "tools/dev/php.sh tools/dev/test-pluginuri.php --fiecare-plugin" WP-01
poarta G-smoke "testul de fum pe fiecare pachet și pe licența grafoanaytis (cu test-securitate.php și test-securitate-admin.php, N1–N5)" \
    "tools/dev/smoke.sh --toate-pachetele ;; tools/dev/smoke.sh --pachet=grafoanaytis" WP-01
poarta G-seo "testele SEO pe fiecare pachet" "tools/dev/php.sh tools/dev/test-seo.php" WP-01
poarta G-php "PHP-ul minim ($MINIM): sintaxa codului de pe site-uri, testul de fum și testele pluginurilor cu php$MINIM" \
    "CMS_DEV_PHP=php$MINIM tools/dev/verifica-php.sh ;; CMS_DEV_PHP=php$MINIM tools/dev/smoke.sh --toate-pachetele ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-pluginuri.php" WP-01
poarta G-runner "runner-ul migrărilor pe MariaDB și MySQL 8 (Schema, Amprenta, fiecare cod de ieșire, reluarea), și cu php$MINIM" \
    "tools/dev/php.sh tools/dev/test-migrari.php --runner ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-migrari.php --runner" WP-02
poarta G-baza "migrările de bază față de schema codului: instalarea nouă = asteptat.json = schema codului (install.php + ensure*) minus excluderile; pe baza făcută de cod 0 operații în grupul B; MariaDB și MySQL 8, și cu php$MINIM" \
    "tools/dev/php.sh tools/dev/migrari/genereaza-fixture.php --verifica ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/migrari/genereaza-fixture.php --verifica" WP-03
poarta G-mig "testele migrărilor: runner-ul și migrările adevărate pe schemele celor cinci coduri (T1–T11, cu G-baza în T1), pe MariaDB și MySQL 8, și cu php$MINIM; verificarea fișierelor de migrare și a DDL-ului din cod; de la WP-06 și înghețarea setărilor (testele, cu php$MINIM, și verifica-inghetare.php: completă, fără date private, reproductibilă din clone)" \
    "tools/dev/php.sh tools/dev/test-migrari.php ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-migrari.php ;; tools/dev/php.sh tools/dev/verifica-migrari.php ;; tools/dev/php.sh tools/dev/test-inghetare.php ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-inghetare.php ;; tools/dev/php.sh tools/inghetare/verifica-inghetare.php" WP-04
poarta G-inst "instalarea prin migrări (install.php, seed-ul neutru, adminul), garda și /health, pașii de activare ai pluginurilor, 0 DDL pe cerere; și cu php$MINIM; apoi baza de dezvoltare din nou, prin migrări (pentru porțile de după)" \
    "tools/dev/php.sh tools/dev/test-instalare.php ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-instalare.php ;; tools/dev/instaleaza.sh" WP-05
poarta G-vechi "aceleași teste pe o bază făcută ca înainte de migrări și trecută prin baseline (cms_dev_vechi, portul 8711): comparația cu Bioscem (ambele licențe), pluginurile, SEO, fumul pe fiecare pachet; apoi baza se șterge și baza de dezvoltare se face din nou (instaleaza.sh a scris o parolă de admin nouă, pe care o folosesc porțile de după)" \
    "CMS_DEV_DB=cms_dev_vechi CMS_DEV_PORT=8711 tools/dev/instaleaza.sh --pe-vechi ;; CMS_DEV_DB=cms_dev_vechi CMS_DEV_PORT=8711 tools/dev/compara-cu-baza.sh ;; CMS_DEV_DB=cms_dev_vechi CMS_DEV_PORT=8711 tools/dev/compara-cu-baza.sh --licenta=bioscem ;; CMS_DEV_DB=cms_dev_vechi CMS_DEV_PORT=8711 tools/dev/php.sh tools/dev/test-pluginuri.php ;; CMS_DEV_DB=cms_dev_vechi CMS_DEV_PORT=8711 tools/dev/php.sh tools/dev/test-seo.php ;; CMS_DEV_DB=cms_dev_vechi CMS_DEV_PORT=8711 tools/dev/smoke.sh --toate-pachetele --pe-vechi ;; CMS_DEV_DB=cms_dev_vechi tools/dev/instaleaza.sh --sterge-baza ;; tools/dev/instaleaza.sh" WP-05
poarta G-paths "căile site-ului (App\\Support\\Paths): așezarea de azi și cea din Etapa 2 pe o găzduire simulată (stub-ul, MENTENANTA, sesiunile, jurnalele și pozele fiecărui site, pingul /_andaxi/ping), nicio cale construită în afara Paths; și cu php$MINIM" \
    "tools/dev/php.sh tools/dev/test-paths.php ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-paths.php" WP-07
poarta G-verif "testele site-ului de verificare și ale încărcării copiei (de la WP-09: test-incarcare.php, anonimizarea în drum, --reia, --demo, MariaDB și MySQL 8), și cu php$MINIM (codul lor rulează pe servere)" \
    "tools/dev/php.sh tools/dev/test-verificare.php ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-verificare.php ;; tools/dev/php.sh tools/dev/test-incarcare.php ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-incarcare.php" WP-08a
poarta G-sonde "verificările pe site-urile live (agregate, sonda schemei, din-sonda): doar citire, nimic scris, nicio valoare personală; și cu php$MINIM" \
    "tools/dev/php.sh tools/dev/test-sonde.php ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-sonde.php" WP-10
poarta G-calc "golden master-ul local (compara-calcule.php --local și pe un site de verificare simulat: diferite 0, mutațiile care trebuie să pice, diferențele declarate, refuzurile) și amprenta paginilor (amprenta-site.php pe codul Bioscem și pe codul comun, cu gazda sursă), față de același cod de bază ca G-cmp; din WP-11b și golden master-ul Biovitality (--profil=biovitality, față de codul Biovitality revizuit, pe o bază făcută ca a lui); și cu php$MINIM (rulează pe servere)" \
    "tools/dev/compara-calcule-local.sh ;; CMS_DEV_PHP=php$MINIM tools/dev/compara-calcule-local.sh" WP-11
poarta G-vizual "stilurile calculate ale paginilor publice față de codul Bioscem însuși, pe serverele lui G-cmp, licența „toate” și licența Bioscem (capturile, doar pentru ochi); întâi autotestul instrumentului; apoi valorile noi ale vitezei (WP-40) față de cele vechi, pe codul curent" \
    "tools/dev/capturi-publice.sh --autotest ;; tools/dev/capturi-publice.sh ;; tools/dev/capturi-publice.sh --licenta=bioscem ;; tools/dev/vizual-valori-noi.sh" WP-13
poarta G-pachet "pachetul Bioscem, pachetul Biovitality (cu baza în forma Biovitality) și pachetul neutru" \
    "tools/dev/php.sh tools/dev/test-pachet-site.php bioscem ;; tools/dev/php.sh tools/dev/test-pachet-site.php biovitality ;; tools/dev/php.sh tools/dev/test-pachet-site.php neutru" WP-16
poarta G-lic "preluarea automată a licenței de la CRM (CRM simulat): verificările, scrierea atomică, cronul prin bin/platforma, „Verifică acum”; și cu php$MINIM" \
    "tools/dev/php.sh tools/dev/test-licenta-sincronizare.php ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-licenta-sincronizare.php" WP-27
poarta G-nestrict "al doilea MariaDB, în modul Hostinger (sql_mode fără STRICT_TRANS_TABLES, max_allowed_packet 1G; tools/dev/mariadb-nestrict.sh): comparația cu Bioscem cu baza în forma Bioscem făcută pe el (testele migrărilor pe el sunt în G-mig)" \
    "tools/dev/mariadb-nestrict.sh porneste ;; tools/dev/mariadb-nestrict.sh ruleaza tools/dev/compara-cu-baza.sh ;; tools/dev/mariadb-nestrict.sh opreste" WP-14
poarta G-admin "contractul adminului (formulare, câmpuri, linkuri) față de eticheta dinaintea refacerii" \
    "tools/dev/php.sh tools/dev/contract-admin.php" WP-29
poarta G-tastatura "plimbarea cu tastatura prin admin (focusul vizibil pe fiecare element, „?” și Esc, panoul lateral, filtrele la Înapoi) pe licențele toate, bioscem, grafoanaytis" \
    "tools/dev/php.sh tools/dev/contract-admin.php --plimbare" WP-31
poarta G-deploy "deploy-ul din Etapa 2 (docs/DEPLOY.md) pe o găzduire simulată cu două site-uri, pe al doilea MariaDB (privat, modul Hostinger): release.sh, bin/platforma, adopta.sh (o migrare care pică, un test de fum care pică, reluarea), actualizeaza.sh (întoarcerea singură), revino.sh (codul și baza exact cele de dinainte); și cu php$MINIM" \
    "tools/dev/mariadb-nestrict.sh porneste ;; tools/dev/mariadb-nestrict.sh ruleaza tools/dev/php.sh tools/dev/test-deploy.php ;; CMS_DEV_PHP=php$MINIM tools/dev/mariadb-nestrict.sh ruleaza tools/dev/php.sh tools/dev/test-deploy.php" E2-deploy
poarta G-wp "adoptarea unui site WordPress: importul (corecturile 1.1–1.15, tools/dev/test-import-wordpress.php) și stratul de adrese WordPress (wp-compat.json, slug-urile Unicode; tools/dev/test-wp-compat.php), pe fixture-uri inventate" \
    "tools/dev/php.sh tools/dev/test-import-wordpress.php ;; tools/dev/php.sh tools/dev/test-wp-compat.php" ADOPTA-WP-2
poarta G-html5 "tokenizerul HTML5 al HTML-ului capturat (App\\Support\\Html5: Tokenizer, Token, Atribut, Editare): tokenizarea + recompunerea = octeții de intrare, tokenii WHATWG, editările doar pe intervalul lor, pe un corpus inventat (tools/dev/test-html5.php)" \
    "tools/dev/php.sh tools/dev/test-html5.php" ADOPTA-WP-3
poarta G-html-capturat "politica listei albe a HTML-ului capturat (App\\Support\\HtmlCapturat, HtmlCapturat\\{ContextCapturat, SchemaDivi4, Problema}): niciun script capturat nu rulează, handlerele doar din lista închisă transformate, adresele și documentele purtate de adrese permise doar unde trebuie, documentele nesigure refuzate; încărcături plantate prinse una câte una, un fixture inventat „ca Divi” trece neschimbat (tools/dev/test-html-capturat.php)" \
    "tools/dev/php.sh tools/dev/test-html-capturat.php" ADOPTA-WP-3
poarta G-paritate "harness-ul de paritate (P3; tools/dev/paritate-wp): pe fixture-ul inventat „Pensiunea Probă”, servit de două servere locale (porturile 9770–9799), referința și candidatul luate cu aceeași unealtă dau 0 diferențe pe toate sondele (pixeli, stil, geometrie, cssom, text, linkuri, imagini, head, mutații, rețea, CSP), iar raportul feliei e „trecut”; fiecare diferență plantată e prinsă de sonda ei (un pixel, o clasă, o mutație, o cerere terță înainte de acord, o încălcare CSP, o cerere spre un tracker fără fișier de probă, un subarbore în plus: raportat element cu element, iar elementele de după, puse în pereche după arborii aliniați, fără diferențe false); măștile lucrează; un ID fără dovadă și un raport modificat pică (sha256); rețeaua: felia de exact 1 MiB a unei cereri Range (video) e un corp întreg, nu tăiat; scenariile de interacțiune (pista N): meniul de telefon și fereastra calendarului comparate ca zone, coșul plutitor doar la candidat, diferențele plantate prinse, un clic pe un link al referinței refuzat" \
    "tools/dev/paritate-wp/paritate-wp.sh --autotest" ADOPTA-WP-10
poarta G-captura "captura site-ului WordPress live, fără browser (App\\Support\\ImportWordPress\\Captura, scripts/captureaza-wordpress.php): doar GET, fără cookie-uri, ritmul, bugetul, 429, trackerele refuzate înaintea rețelei, normalizarea declarată (nonce-urile și în textul scripturilor, clasele de sistem, adresele proprii), comparația pe 6 UA × 2, ieșirea în afara repo-ului, manifestul, copierea statică, fonturile, integritatea, .htaccess-urile cu nosniff; lista din inventar a unui site WooCommerce cu MailPoet (produsele, categoriile, cadrele MailPoet; fără ele octet cu octet cea de dinainte), --lista cu --wp, finalizarea comenzii fără coș (302 la coș, așteptat); pe un site Divi inventat servit local (tools/dev/test-captura.php)" \
    "tools/dev/php.sh tools/dev/test-captura.php" ADOPTA-WP-4a
poarta G-compat "runtime-ul compat al paginilor capturate (public/assets/compat/: comun/v1 incarcare, tarziu, clase-ua, consimtamant, urmarire, statistici (scriptul pluginului, din manifest → pluginuri: același corp ca scriptul nucleului, nimic la webdriver, DNT/GPC, fără configurație sau în previzualizare); divi4/v1 structura, fit-vids, dg-lightbox, carusel-dg, galerie-dge, lightbox-mfp, divimenus, video, meniu-mobil, multi-view, toggle, sticky, sus, ancore, aparitii, legaturi; wcpc/v1 calendar, pista K; manifestul sloturilor divi4/v1/sloturi.json) în Chromium, cu Playwright, pe pagini inventate, cu CSP-ul site-ului (fără inline): html.js din head, momentele modulelor, ax-date lipsă/invalid/dublu/suprapus fără excepții și cu un singur rând în consolă, adresaSigura, preload → stylesheet la load-ul foii (și pentru foile venite înaintea scriptului, 404 rămâne preload), foaia late din file la locul ei înainte de DOMContentLoaded, ordinea CSSOM, clasele UA pe tabel și în pagină, momentele OBS-01, structura, fit-vids-style, containerul dg, toggle-urile și acordeonul, multi-view (cu cititorul strict al variantelor; o variantă refuzată rămâne afișată), sticky (antetul, teancul, limita secțiunii, resize-urile), butonul „sus”, ancorele și aterizarea cu #hash (și cu prefers-reduced-motion), filtrele galeriei, meniul flex plutitor DiviMenus, formularele de contact trimise pe loc (validarea Divi, fetch cu X-Ax-Formular, rezerva nativă), aparițiile, spațiul global doar cu axCompat, DOM-ul după scripturi = DOM-ul fără JS plus exact mutațiile așteptate, previzualizarea în sandbox (origine opacă: cookie și Web Storage fără excepții), idempotența, martorii CSP (script inline, speculationrules) (tools/dev/compat.sh)" \
    "tools/dev/compat.sh" ADOPTA-WP-8a
poarta G-capturat "cadrul paginilor capturate (App\\Support\\CadruCapturat, App\\Support\\CspSite, tema.json → cadru, runtime, csp): pe un server cu o captură inventată, paginile = T cu scripturile runtime-ului la sloturi (foile amânate data-ax-tarziu trimise ca <link rel=stylesheet>), 404-ul și cardul embed capturate, variantele de antet, nicio scurgere a layout-ului nucleului, 500 pe un jeton necunoscut, aceeași politică CSP la fiecare cerere și pe orice gazdă, trackerele declarate (Urmarire: doar cele cu id lărgesc CSP-ul și ajung în ax-date), șablonul managerului Cookie Policy, nosniff, embed fără frame-ancestors, Report-Only, stilurile comune ale subsolului Theme Builder (StiluriComune: regulile vechi din foaia et-cache a unei pagini înlocuite cu ale paginii-sursă, restul foii octet cu octet; același subsol într-un <style> scris altfel e egal, unul diferit doar în <style> e ATENȚIE, nu NU; stilurile după model: o secțiune refăcută după alta, în aceleași reguli; P1 la import fără trackere și fără șablonul managerului, mesajul diferenței); pluginul statistici pornit (scriptul runtime-ului doar la răspunsul web, aceleași amprente P1, același corp ca scriptul nucleului, căutarea WordPress notată); editorul unei pagini capturate (previzualizarea = pagina de pe site cu ciorna, în cadrul izolat, randată de server; politica HTML-ului la salvare, refuzul cu motivul; antetul și subsolul capturate în „Antet, subsol și meniu”; un POST spre o rută a CMS-ului fără politica site-ului); fără cadru, ca înainte (tools/dev/test-capturat.php)" \
    "tools/dev/php.sh tools/dev/test-capturat.php" ADOPTA-WP-6
poarta G-formulare "serverul formularelor de contact și căutarea site-ului capturat (App\\Support\\FormularCapturat, CautareCapturata; nonce-ul legat de formular cu APP_KEY): pe o captură inventată servită local, o trimitere fără JavaScript și cu fetch (JSON), mesajul scris în contact_form_messages înaintea emailului (prins), refuzurile (nonce, capcana, originea, mărimea, antetele, bugetul vizitatorului), emailul care nu pleacă (starea netrimis), căutarea /?s= în cadrul site-ului, noindex, escapată (tools/dev/test-formulare-wp.php)" \
    "tools/dev/php.sh tools/dev/test-formulare-wp.php" ADOPTA-WP-9b
poarta G-deploy-wp "repetiția adoptării WordPress cap-coadă pe o găzduire simulată (deploy/adopta-wp.sh --baza-noua, planul cu exportul MailPoet din site/privat dat importului, --aplica până la deschidere, fișierele statice cu subsolul Theme Builder unificat după Acasă și stilurile după model, trackerele în privat, reimportul cu legătura pachetului din subsol pe baza deja importată, un formular, căutarea, adresele vechi, 410, apoi revino.sh: WordPress octet cu octet; apoi adoptarea din export, --din-export, pe a doua găzduire simulată: exportul final cu mentenanța, restaurarea în oglindă, pasul 11 cu raportul făcut de raport.cjs, verificarea la adresa de verificare, nicio cerere spre găzduirea veche, revino.sh doar cu pașii DNS) (tools/dev/test-deploy-wp.php)" \
    "tools/dev/php.sh tools/dev/test-deploy-wp.php" ADOPTA-WP-9b
poarta G-regiuni "regiunile dinamice ale documentelor capturate și fundația mutării unui site WooCommerce (pista A, docs/MAGAZIN-WC.md și docs/DEPLOY.md, „Regiunile dinamice”): regulile din import-wordpress.json (gramatica închisă a selectorilor, lista închisă a randatorilor: un id necunoscut și orice altă formă de selector refuzate), tăierea în {{ax:regiune:<id>:<n>}} prin Html5\\Editare, octeții capturați în regiuni_capturate, dovada pe octeți (un octet schimbat = NU cu primul octet diferit, nimic scris), randarea pe server (dus-întors = T octet cu octet; un {{ax: din datele cererii rămâne text), cache-ul pagina|sesiune (o regiune „sesiune” = no-store, private și nimic în cache-ul de pagini), {{ax:clase_body}} și {{ax:titlu}}; doar cu wp-compat.json → magazin_wc: rutele noi și cheile de pe / (CompatWp\\Interogari), fiecare 404 cât pista ei nu e construită, sursele Stripe în CSP doar pe checkout și pe metodele de plată; rutele magazinului și ale conturilor CMS-ului închise cu magazin_wc (D5); fără magazin_wc ca înainte, cu proprietarii adreselor rutelor condiționate neschimbați pe patru licențe (INERT-1); adresele din care parse_url nu scoate o cale (N6) și sesiunea lângă randatorii „pagina” (SEC-A3); înregistrările pistelor (pluginurile, licența „ateliere”, sloturile, schema, evenimentele Stripe, DupaPlata, stripe-aspect.json), pe o captură inventată și randatori de probă (tools/dev/test-regiuni.php)" \
    "tools/dev/php.sh tools/dev/test-regiuni.php" MAGAZIN-WC-A
poarta G-pluginuri "pagina „Pluginuri” din admin (catalogul de vânzare, prețurile și abonamentul de la CRM, cererea unui plugin; CRM simulat, licențele toate/fara/bioscem, rolurile, căutarea, pozele dacă au venit); și cu php$MINIM" \
    "tools/dev/php.sh tools/dev/test-pluginuri-pagina.php ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-pluginuri-pagina.php" PLG
poarta G-automatizari "automatizările newsletterului (pluginul automatizari): fiecare declanșator din calea lui, pașii, o singură dată pe subiect, reintrarea, dezabonații săriți, bugetul comun cu campaniile, căderea și reluarea fără retrimitere, pluginul oprit, adminul și editorul în Chromium; pista J (partea W): „Abonat nou” pe listele MailPoet printr-o singură cale, „Cont nou” din checkout și din contul WooCommerce, emailul după cumpărare cu un produs virtual și descărcabil, acordul la fiecare email, nivelul de urmărire de bază, ritmul trimiterilor; și cu php$MINIM" \
    "tools/dev/php.sh tools/dev/test-automatizari.php ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-automatizari.php --fara-browser" AUT
poarta G-limita-smtp "limita zilnică a SMTP-ului (App\\Support\\LimitaSmtp): numărarea atomică, ziua României, emailurile în masă oprite și reluate a doua zi (campanii, cronul de două ori, automatizări, coșul abandonat), cele obișnuite trimise peste limită, adminul, SMTP fals; și cu php$MINIM" \
    "tools/dev/php.sh tools/dev/test-limita-smtp.php ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-limita-smtp.php" SMTP
poarta G-cadouri "cadourile din coș și din checkout (pluginul cadouri_checkout): pragul cu cupon și puncte, un singur cadou, scoaterea sub prag și la stoc epuizat, perioada, stocul din ERP (și necunoscut), refuzurile (blocat, oprit, două cadouri, jetonul), liniile la 0 cu totalurile și plata neschimbate (ramburs, OP, EuPlătesc, Stripe, BT), emailul, contul, Admin → Comenzi, payload-ul ERP, cadoul lângă pachetele cu stoc din produsele componente (stocul, pragul, payload-ul), mărimile dintr-un cadou (stocul pe mărime, comanda, ERP-ul), checkout-ul compact și textele editabile, pluginul oprit = octet cu octet ca înainte, adminul, Chromium 1366/390 px; și cu php$MINIM" \
    "tools/dev/php.sh tools/dev/test-cadouri.php ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-cadouri.php --fara-browser" CAD
poarta G-sertar "sertarul lateral „Oferte” (pluginul sertar_oferte): setările, sertarul de până acum (oferte_bbd) neschimbat și octet cu octet la fel cu pluginul pornit și setările implicite, Produse → „Sertar oferte” (jetonul, textele scăpate, maximul, oprit), „Oferte” fără BBD, „Cadouri pe praguri” după coșul vizitatorului, pluginul oprit și „se oprește”, Chromium 1366/390 px; și cu php$MINIM; apoi campaniile (pagina fără antet și subsol ascunde sertarul)" \
    "tools/dev/php.sh tools/dev/test-sertar-oferte.php ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-sertar-oferte.php --fara-browser ;; tools/dev/php.sh tools/dev/test-campanii.php" SRT
poarta G-designuri "designurile listelor de produse ({{produse:…}}, {{shop_catalog|design=…}}): sursele, parametrii (lista albă, escaparea), fiecare design pe o pagină cu produse, oferta (stocul cunoscut, termenul), comparația, pachetele, catalogul cu aceleași filtre, sortări și adrese (un design necunoscut = pagina de azi), cutiile de promoție, lista codurilor din editoare, Chromium 1280/390 px; și cu php$MINIM" \
    "tools/dev/php.sh tools/dev/test-designuri.php ;; CMS_DEV_PHP=php$MINIM tools/dev/php.sh tools/dev/test-designuri.php --fara-browser" DES
poarta G-mp-import "importul MailPoet al unui site WordPress (pista E, ImportWordPress\\MailPoet; docs/PLUGINURI.md, „Newsletter”): pe fixtura inventată tools/dev/fixturi-wp/mailpoet.sql, planul, aplicarea de două ori cu aceleași rânduri, stările, amprenta jetoanelor, lista „nu trimite”, listele cu starea pe listă, arhiva campaniilor, cozile, linkurile, setările, curățarea neconfirmaților și NU-urile, regulile cadrului R din pachetul ateliere; automatizările MailPoet (pista J): planul, emailurile în builder, fluxurile active, rulările în curs și istoricul, a doua aplicare, conflictele și --suprascrie, NU-urile numite; nicio adresă și niciun jeton în ieșire" \
    "tools/dev/php.sh tools/dev/test-import-mailpoet.php" MAGAZIN-WC-E
poarta G-mailpoet-compat "adresele vechi ale MailPoet și formularele de abonare Divi (pista E, MailPoetCompat, AbonareCapturata): jetoanele, paginile, dovada regiunii mailpoet:pagina, bugetul, listele automate, bifa din checkout; pe un server cu wp-compat → mailpoet, cu pluginul newsletter pornit și oprit: routerul și antetele lui, dezabonarea și un-clic, administrarea, confirmarea, sondajul, clicul, deschiderea, „vezi în browser”, limita, abonarea; cozile emailurilor de automatizare (pista J): clicurile și deschiderile în statisticile automatizării, „vezi în browser”, dezabonarea" \
    "tools/dev/php.sh tools/dev/test-mailpoet-compat.php" MAGAZIN-WC-E
poarta G-wc-import "importul magazinului unui site WooCommerce (pista D, ImportWordPress\\WooCommerce; docs/MAGAZIN-WC.md, „D. Datele magazinului”): pe fixtura inventată tools/dev/fixturi-wp/woocommerce.sql, planul din tabelele HPOS și din postări (același), produsele cu reducerile, stocul, TVA-ul și fișierele, conturile cu parolele WordPress (phpass și bcrypt 6.8) care se verifică la login, cardurile salvate, comenzile cu stările, plata, liniile, notele și rambursările, cupoanele cu regulile și folosirile, descărcările; a doua aplicare fără dubluri (prețul nou ajunge, parola și adresele schimbate pe site rămân), NU-urile și coliziunile cu site-ul, finalizarea comenzii capturată cu 302 la coș (cu magazin_wc nu se importă, o face pista L), scriptul cap-coadă; nicio adresă, niciun nume, jeton sau hash în ieșire, baza WordPress neatinsă" \
    "tools/dev/php.sh tools/dev/test-import-woocommerce.php" MAGAZIN-WC-D
poarta G-wc-cos "magazinul în forma WooCommerce, partea 1 (pista G, MagazinWc; docs/MAGAZIN-WC.md, „G. Magazinul, partea 1”): pe date inventate, setările magazin_wc, prețul ca wc_price, coșul cu regulile și mesajele WooCommerce (stocul, cantitatea, eliminarea și „Anulezi?”), cupoanele (tipurile, limitele, „doar singur”), notificările, nonce-urile și jetonul, randatorii coșului, ai produsului și ai listei cu dovada lor, miniaturile, coșul plutitor; pe un server cu magazin_wc și o captură de probă importată: adăugarea fără JavaScript, coșul, cuponul, cantitățile, nonce-ul greșit, ?add-to-cart=, API-ul scripturilor (X-WC-Jeton, originea), sortarea listei, cererile de pe altă origine; pista L: finalizarea comenzii, comanda primită, plata unei comenzi și contul (pagini noi în cadrul paginii capturate a contului): erorile, jetonul, cuponul, plasarea cu cont nou, comanda gratuită cu stocul scăzut o dată, intrarea cu parola WordPress, contul nou, parola uitată, adresa, detaliile, ieșirea; pista H, cu un Stripe fals: pagina plății cu formularul încorporat și CSP-ul lui, sesiunea (forma nouă embedded_page, cea veche la refuz, refolosită, gărzile), formularul montat în browser cu Stripe.js-ul fals și rezerva lui cu Stripe căzut, pagina Stripe fără JavaScript, întoarcerea plătită o dată, webhook-ul semnat și la /?wc-api=wc_stripe (plata, suma greșită, un PaymentIntent vechi al WooCommerce, rambursările și disputa unei comenzi importate), rambursarea din panou (parțială, repetată cu aceeași cheie, restul), cardurile salvate nefolosite" \
    "tools/dev/php.sh tools/dev/test-magazin-wc.php" MAGAZIN-WC-G
poarta G-blog "blogul unui site WordPress mutat pe cadrul capturat (pista B, BlogCapturat; docs/MAGAZIN-WC.md, „B. Blogul”): pe WordPress-ul de probă cu articole inventate și captura lor, planul (articolele publicate, categoriile, eticheta, poza, SEO-ul AIOSEO, conținutul din regiunea articol:continut, NU-urile), scrierea în blog_posts cu documentele articol:<id> și dovada regiunilor, reimportul fără dubluri și conflictul unui articol editat în panou; pe un server, pagina articolului cu titlul, conținutul, poza și SEO-ul din panou, 404 pentru un articol nepublicat sau în coș; listele (B2): pagina blogului, paginile ei următoare (documentul paginii 2 cu numărul pe jeton) și arhivele categoriilor în markup-ul modulului Divi, setările listelor deduse din captură, autorii, 301/404 ca WordPress, rutele blogului CMS-ului închise cu magazin_wc; fluxul RSS (B3) din articole, în forma celui capturat, dovedit la import; căutarea (B4) în șablonul ei capturat: paginile, articolele și produsele, paginarea, 301/404, fără rezultate, termenul scăpat; articolele scrise în panou (B5) în șablonul articolelor, slug-urile schimbate (301), arhiva unui autor nou, categoriile noi în șablonul categoriilor, sitemap-urile articolelor și categoriilor din panou" \
    "tools/dev/php.sh tools/dev/test-blog-capturat.php" MAGAZIN-WC-B
poarta G-evenimente "pluginul „Date pentru evenimente” (pista K, DateEvenimente; docs/MAGAZIN-WC.md, „K. Datele evenimentelor”): pe date inventate, setarea, modelul datelor, randatorii calendarului (data-events în forma pluginului, filtrul) și dovada lor pe o captură scrisă independent (un octet schimbat = NU, azi = ziua capturii), alegerea datei pe toate drumurile adăugării (formularul, ?add-to-cart=&selected_date=, API-ul, cos-plutitor.js în browser), coșul verificat din nou, comanda cu datele arătate și cheile ascunse (și sub lacătul plasării), comanda primită, emailul, contul, panoul (datele produsului, evenimentele, participanții plătiți, CSV-ul, comenzile cu produsele blocate, setările), pluginul oprit, importul WooCommerce (fixtura cu meta inventate: datele, textele, categoriile, NU-urile, reimportul fără dubluri); cu CMS_DEV_CAPTURI_EVENIMENTE, capturile calendarului nou" \
    "tools/dev/php.sh tools/dev/test-date-evenimente.php" MAGAZIN-WC-K
poarta G-export-wp "exportul unui site WordPress de pe găzduirea veche și oglinda lui (pista M; docs/MAGAZIN-WC.md, „M. Exportul de pe găzduirea veche”): exportatorul deploy/gazda-veche/exporta.php rulat ca wp eval-file peste un \$wpdb de probă, pe fixturile inventate WordPress, WooCommerce și MailPoet cu secrete plantate: refuzul ieșirii sub docroot, drepturile 0600/0700, PHP-ul găzduirii (fără PHP 8), doar_mailpoet (numai mailpoet-export.json), reluarea după o oprire (și în mijlocul unei bucăți) = exportul neoprit, secretele absente (opțiunile din afara listei, cheile din valorile permise, setările de trimitere MailPoet, session_tokens, cheile API, webhook-urile, sesiunile, IP-ul descărcărilor, wp-config.php, jurnalele, copiile de siguranță), lista albă = ce citesc importatorii (static și dinamic, pe planul întreg); restaurarea (tools/migrare-wordpress/restaureaza-export-wp.php): lanțul sha256, cititorul strict (încărcături plantate refuzate), CHECKSUM TABLE la fel dus-întors, conținutul rând cu rând, wp-config.php sintetic, planul importului și al newsletter-ului din oglindă = din WordPress, --anonimizeaza (nicio valoare personală rămasă, aceleași legături și numere), mentenanța, adrese.json (primit și de paritate-http.php, N1), wp-config.php-ul oglinzii citit ca la N3 (tools/dev/test-export-wp.php)" \
    "tools/dev/php.sh tools/dev/test-export-wp.php" MAGAZIN-WC-M
poarta G-comparatie "comparația site vechi – site nou a mutării unui site WooCommerce (pista N; docs/MAGAZIN-WC.md, „N. Comparația site vechi – site nou”): pe un site inventat servit local ca site vechi și ca site nou, regula adreselor (tools/verificare/lib/adrese-sigure.php: nicio adăugare în coș, router MailPoet, descărcare, administrare, logare, wc-ajax, wc-api, wp-json sau sub-pagină a contului și a finalizării cerută, de nicio unealtă, nici de amprenta-site.php), paritate-http.php (N1) pe o captură verificată și pe adrese.json-ul unui export: golurile capturii cerute de pe site-ul vechi cel mult o dată pe secundă (jurnalul serverului) și în buget, doar GET, fără cookie, „LA FEL”, fiecare diferență plantată numită și cele declarate deoparte, poarta copiei, după comutare; dovezile P2-http primite de raport.cjs și pasul 11 al adoptării (deploy/lib/paritate.php: sha256-ul ca raport.cjs, verdictul, felia, commit-ul, configurația); compara-date-wp.php (N3) pe fixtura WooCommerce importată: „LA FEL”, apoi comenzile, prețul, stocul, zilele, o ciornă activată, prețul afișat și calendarul numite, ambele baze neatinse; fum-magazin.php (N4): paza oprește pe WordPress-ul vechi după ping, coșul, finalizarea și comanda pe site-ul nou, o cheie Stripe live oprește (tools/dev/test-comparatie.php)" \
    "tools/dev/php.sh tools/dev/test-comparatie.php" MAGAZIN-WC-N

# WP → porți, din „Acceptance” și „Bioscem identity” ale fiecărui WP (planul, §5). „Toate porțile”
# = cele care există la acel WP. WP-14 mută G-cmp pe --site=bioscem (se schimbă aici, atunci).
# G-runner (testele noi ale WP-02, „New tests”) e și la WP-03; de la WP-04 îl cuprinde G-mig
# (același fișier, toate secțiunile, și cu PHP-ul minim). G-baza e acceptanța WP-03
# (genereaza-fixture.php --verifica); de la WP-04 o rulează T1 din G-mig (cu ambele PHP-uri), deci
# nu mai apare separat. WP-10 vine imediat după WP-02 (planul, §3), înaintea lui WP-04, deci are
# G-runner, nu G-mig (verifica-migrari.php nu exista încă); fixture-urile din sondă le folosește T2-live
# din WP-04, care are și G-sonde. G-sonde e la fiecare WP care atinge uneltele de pe servere
# (tools/verificare, tools/sonda) sau fixture-urile făcute din sondă. G-inst (WP-05) e la WP-urile care
# ating instalarea, runner-ul sau calea cererii (WP-06, WP-07, WP-41) și reface la final baza de dezvoltare
# prin migrări, deci G-cmp, G-plug și G-seo de după ea rulează pe o bază migrată; G-vechi (WP-05) le rulează
# încă o dată pe o bază veche trecută prin baseline (Bioscem neschimbat pe ambele, planul §5 WP-05). Fiecare
# instaleaza.sh scrie o parolă de admin nouă în $CMS_DEV_DIR/admin-parola.txt, deci G-vechi reface la final și baza
# de dezvoltare: altfel adminul ei ar rămâne cu parola veche și o poartă de după care se loghează (G-verif, G-cmp,
# G-admin; la WP-41 G-verif vine după G-vechi) ar pica (găsit la WP-R din 21 oct, rulând toate porțile).
# De la WP-06, G-mig cuprinde și înghețarea setărilor (test-inghetare.php, verifica-inghetare.php):
# fiecare WP cu G-mig verifică deci că înghețările sunt complete față de codul lui (amprenta nucleului);
# un WP care schimbă DEFAULTS sau o valoare de rezervă le regenerează (genereaza-setari.php --toate).
# G-paths (WP-07, „New tests” și acceptanța: test-paths.php) e la WP-07 și la WP-41; căutarea căilor construite
# în afara Paths (test-paths.php --doar-cai) rulează oricum în testul de fum, deci la fiecare WP cu G-smoke. WP-07
# atinge și poarta site-ului de verificare (pingul fără parolă) și uneltele lui, deci rulează și G-verif și G-sonde.
# G-paths e și la WP-08 (gărzile copiei de verificare stau în căile Paths: dosarul storage/verificare, /uploads/ lipsă
# → 302 din public/index.php, pe care așezarea din Etapa 2 îl servește altfel) și la WP-28 (bin/platforma --site=
# definește PLATFORMA_SITE_DIR, exact ce simulează test-paths.php: linia de comandă din Etapa 2, jurnalul și erorile
# ei); hotărât la WP-R din 21 oct (Restanțe). G-cmp-istoric e și la WP-R: fiecare port din Bioscem își declară
# diferențele față de f5ae5ea în $porturiBioscem, pe commit-uri (compara-cu-baza.php), în același commit cu portul.
# De la WP-09, G-verif rulează și testele încărcării copiei (test-incarcare.php: încărcarea anonimizată pe o găzduire
# simulată, cu baza „live” făcută ca a unui Bioscem neadoptat, pe MariaDB și MySQL 8), cu ambele PHP-uri: încărcarea
# folosește configureaza.php, stare.php, licenta.php și sterge.php, deci orice WP cu G-verif le verifică împreună.
# WP-11 (G2, G3): G-calc e acceptanța (tools/dev/compara-calcule-local.sh: golden master-ul local și amprenta paginilor, cu
# ambele PHP-uri); normalizarea paginilor s-a mutat din compara-cu-baza.php în tools/dev/lib/normalizeaza-html.php, deci
# G-cmp și G-cmp-istoric (aceeași normalizare, în ambele moduri) arată că nicio pagină nu s-a schimbat; uneltele noi stau în
# tools/verificare/ și folosesc lib/live.php, lib/cont.php și lib/intrare.php ale celorlalte, deci G-verif și G-sonde (regula
# de mai sus pentru uneltele de pe servere).
# WP-12b (G-M5, N15, G-m2): pe lângă acceptanța din plan (G-cmp, G-plug, G-smoke cu tools/dev/test-securitate.php, G-calc),
# G-verif (IpClient e și al porții copiei de verificare, cu testele lui în test-verificare.php) și G-sonde (numărătoarea
# parolelor adminilor din tools/verificare/seturi/comun.php folosește acum regula logării, App\Support\ParolaAdmin; regula de
# mai sus pentru uneltele de pe servere).
# WP-13 (GR-18, DB-01, GR-07): pe lângă porțile din plan (G-cmp, G-vizual pe pachetul implicit, testul temei în G-plug),
# G-seo (DateSite::json citește acum căi din pachet, ca tema/tema.json; regulile SEO vin tot prin el) și G-cmp-istoric
# (views/layout.php și vederile de rezervă s-au schimbat: și față de f5ae5ea trebuie să rămână aceleași pagini).
# WP-16 (predarea WP-13): a treia linie din /health, „pachet: <amprenta manifestului>” sau „pachet: lipsa” (de-bioscem §5.2,
# App\Support\PachetSite::amprenta), schimbă corpurile exacte ale lui /health pe care le verifică tools/dev/test-instalare.php
# (G-inst) și tools/dev/test-verificare.php (G-verif, poarta copiei lasă /health să treacă), deci WP-16 rulează și G-inst și G-verif.
# G-pachet (tools/dev/test-pachet-site.php) e adus de WP-16, nu de WP-14: ordinea proprietarului din 28 oct pune WP-16…WP-18
# înaintea lui WP-14, iar porțile lor îl cer (valorile pachetului Bioscem față de codul Bioscem; nimic din lista neagră cu
# pachetul demo). WP-14 îl mută pe baza cms_dev_bioscem și îi adaugă faza emailurilor.
# WP-14: G-cmp rulează implicit pe baza cms_dev_bioscem (compara-cu-baza.sh --site=bioscem, făcută de instaleaza.sh --site=bioscem
# când lipsește sau e veche), cu faza emailurilor (fiecare server își scrie emailurile în dosarul lui); G-nestrict (nouă) repetă
# comparația pe al doilea MariaDB, cel în modul Hostinger (non-strict), cu dosarul de lucru $CMS_DEV_DIR/nestrict (parola
# adminului și cheile licenței lui, deci baza cms_dev a serverului comun rămâne neatinsă); test-migrari.php (G-mig) rulează
# pe el ca al treilea server. G-cmp-istoric fiindcă compara-cu-baza.php s-a schimbat (aceeași normalizare, în ambele moduri),
# G-sonde fiindcă tools/sonda/pachet-site.php e nou și tools/verificare/lib/agregate.php s-a schimbat.
# Pachetul Biovitality (BV-pachet; ordinea proprietarului din 28 oct, pasul 3, și B5: Biovitality e primul site pe codul comun)
# n-are un WP al lui în plan: e perechea lui WP-14 pentru Biovitality. G-pachet îi verifică valorile față de codul Biovitality și
# baza în forma Biovitality (instaleaza.sh --site=biovitality); G-cmp și G-verif fiindcă date-demo.php (și în copia
# demonstrativă de verificare) și instaleaza.sh s-au schimbat; G-smoke verifică pachetul (verifica-pachet.php) și înghețarea.
# WP-11b (golden master-ul Biovitality): pe lângă porțile din plan, G-verif (regulile Biovitality ale încărcării, testate în
# test-incarcare.php).
# Faza D (WP-29 … WP-36): G-admin (contractul adminului) la fiecare WP; din WP-31 și G-tastatura (plimbarea cu tastatura,
# planul: „Every Phase D WP passes … the keyboard walk of WP-31”), pe toate paginile contractului și pe /admin/componente.
# WP-36 încheie faza D, deci are porțile acceptanței ei (planul, „Phase D acceptance”): G-vizual (paginile publice neschimbate),
# G-plug-fiecare (fiecare plugin oprit pe rând), G-smoke pe fiecare pachet (cu test-admin-faza-d.php, partea E: căutarea pe
# licențe și roluri) și, ca la WP-35, G-cmp-istoric și G-pachet (ce-se-schimba.md și manifestele celor patru pachete).
# Faza E (WP-37, WP-38) adaugă pagini și panouri de admin: și G-admin, G-tastatura și G-vizual (paginile publice ale Bioscem
# neschimbate, în afara diferențelor SEO declarate); WP-38 schimbă harta adreselor vechi (SeoRedirects) și jurnalul 404 din
# public/index.php, deci și G-cmp-istoric, G-smoke (fiecare pachet) și G-pachet. Decizia A1: test-migrari și test-incarcare
# se rulează de mână cu --doar-mariadb (fără MySQL 8).
declare -A PORTI=(
    [WP-01]="G-rute G-cmp G-cmp-istoric G-plug G-smoke G-php"
    [WP-02]="G-rute G-runner G-cmp G-smoke G-php"
    [WP-03]="G-rute G-runner G-baza G-cmp G-smoke G-php"
    [WP-04]="G-rute G-mig G-sonde G-cmp G-smoke G-php"
    [WP-05]="G-rute G-mig G-inst G-cmp G-plug G-smoke G-seo G-vechi G-php"
    [WP-06]="G-rute G-mig G-inst G-cmp G-plug G-smoke G-php"
    [WP-07]="G-rute G-paths G-mig G-inst G-cmp G-plug G-smoke G-seo G-verif G-sonde G-php"
    [WP-08a]="G-rute G-verif G-cmp G-php"
    [WP-08]="G-rute G-paths G-verif G-sonde G-cmp G-smoke G-php"
    [WP-09]="G-rute G-verif G-sonde G-cmp G-php"
    [WP-10]="G-rute G-sonde G-verif G-runner G-cmp G-php"
    [WP-11]="G-rute G-calc G-cmp G-cmp-istoric G-verif G-sonde G-php"
    [WP-11b]="G-rute G-calc G-verif G-sonde G-cmp G-php"
    [BV-pachet]="G-rute G-pachet G-smoke G-cmp G-verif G-php"
    [WP-12]="G-rute G-mig G-cmp G-plug G-smoke G-php"
    [WP-12b]="G-rute G-mig G-cmp G-plug G-smoke G-calc G-verif G-sonde G-php"
    [WP-13]="G-rute G-mig G-cmp G-cmp-istoric G-vizual G-plug G-smoke G-seo G-php"
    [WP-14]="G-rute G-mig G-nestrict G-cmp G-cmp-istoric G-pachet G-plug G-smoke G-sonde G-php"
    [WP-15]="G-rute G-mig G-cmp G-plug G-smoke G-verif G-php"
    [WP-16]="G-rute G-mig G-inst G-cmp G-pachet G-vizual G-plug G-smoke G-verif G-php"
    [WP-17]="G-rute G-mig G-cmp G-pachet G-plug G-smoke G-php"
    [WP-18]="G-rute G-mig G-cmp G-pachet G-plug G-smoke G-php"
    [WP-19]="G-rute G-mig G-cmp G-plug-fiecare G-seo G-smoke G-php"
    [WP-20]="G-rute G-mig G-cmp G-calc G-plug G-smoke G-seo G-php"
    [WP-21]="G-rute G-mig G-cmp G-vizual G-plug G-smoke G-php"
    [WP-22]="G-rute G-mig G-cmp G-vizual G-plug G-smoke G-php"
    [WP-23]="G-rute G-mig G-cmp G-plug G-smoke G-php"
    [WP-24]="G-rute G-mig G-cmp G-plug-fiecare G-smoke G-php"
    [WP-25]="G-rute G-mig G-cmp G-plug G-smoke G-calc G-php"
    [WP-26]="G-rute G-mig G-cmp G-plug G-smoke G-seo G-php"
    [WP-27]="G-rute G-lic G-plug G-cmp G-php"
    [WP-28]="G-rute G-paths G-mig G-cmp G-plug G-smoke G-php"
    [WP-29]="G-rute G-admin G-cmp G-php"
    [WP-30]="G-rute G-admin G-vizual G-cmp G-plug G-smoke G-php"
    [WP-31]="G-rute G-admin G-tastatura G-cmp G-plug G-php"
    [WP-32]="G-rute G-admin G-tastatura G-cmp G-plug G-smoke G-php"
    [WP-33]="G-rute G-admin G-tastatura G-cmp G-plug G-smoke G-php"
    [WP-34]="G-rute G-admin G-tastatura G-cmp G-plug G-smoke G-php"
    [WP-35]="G-rute G-admin G-tastatura G-vizual G-cmp G-plug G-smoke G-php"
    [WP-36]="G-rute G-admin G-tastatura G-vizual G-cmp G-cmp-istoric G-plug-fiecare G-smoke G-pachet G-php"
    [WP-37]="G-rute G-mig G-cmp G-seo G-plug G-admin G-tastatura G-vizual G-php"
    [WP-38]="G-rute G-mig G-cmp G-cmp-istoric G-seo G-plug G-admin G-tastatura G-vizual G-smoke G-pachet G-php"
    [WP-39]="G-rute G-mig G-cmp G-cmp-istoric G-plug-fiecare G-seo G-admin G-tastatura G-pachet G-php"
    [WP-40]="G-rute G-mig G-calc G-smoke G-vizual G-cmp G-cmp-istoric G-seo G-plug G-admin G-tastatura G-pachet G-paths G-verif G-php"
    [WP-41]="G-rute G-paths G-mig G-inst G-cmp G-plug G-smoke G-seo G-vechi G-calc G-vizual G-pachet G-verif G-sonde G-admin G-php"
    [WP-R]="G-rute G-cmp G-cmp-istoric G-plug G-php"
    # Etapa 2, deploy-ul (docs/DEPLOY.md): stub-ul (G-paths, cu jetonul din MENTENANTA), uneltele (G-deploy), sintaxa (G-php).
    [E2-deploy]="G-rute G-paths G-deploy G-php"
    # Adoptarea WordPress, pasul 2 (docs/SEO.md §1b): stratul de adrese atinge calea cererii (SeoRedirects, SiteController,
    # adminul), deci G-cmp, G-plug, G-smoke și G-seo arată că fără wp-compat.json totul e ca înainte; G-wp, regulile lui.
    [ADOPTA-WP-2]="G-rute G-cmp G-plug G-smoke G-seo G-wp G-php"
    # Adoptarea WordPress, pasul 3: tokenizerul (G-html5) și politica listei albe a HTML-ului capturat (G-html-capturat);
    # clase noi, fără nicio cale a cererii atinsă, deci plus doar G-rute și G-php.
    [ADOPTA-WP-3]="G-rute G-html5 G-html-capturat G-php"
    # Adoptarea WordPress, pasul 4a: captura (G-captura, clase și o unealtă noi) și șabloanele .htaccess ale arborilor copiați
    # (nosniff; testul lor e în G-wp, 1.12); nicio cale a cererii atinsă.
    [ADOPTA-WP-4a]="G-rute G-captura G-wp G-php"
    # Adoptarea WordPress, pasul 5a: dialectul divi4 legat în importator (Plan, Importator, regulile pachetului): G-wp, plus
    # porțile care arată că fără drumul capturat totul e ca înainte (G-cmp, G-plug, G-smoke, G-seo) și politica, tokenizerul,
    # captura pe care se sprijină.
    [ADOPTA-WP-5a]="G-rute G-cmp G-plug G-smoke G-seo G-wp G-html5 G-html-capturat G-captura G-php"
    # Adoptarea WordPress, pasul 8a (pista R): piesele de bază ale runtime-ului compat (incarcare, tarziu, clase-ua) și manifestul
    # sloturilor: fișiere statice noi în public/assets/compat/, niciun PHP și nicio cale a cererii atinsă, deci G-compat (Chromium, pe
    # pagini inventate), plus G-rute (verificarea 11 citește și public/) și G-php.
    [ADOPTA-WP-8a]="G-rute G-compat G-php"
    # Adoptarea WordPress, pasul 6: cadrul capturat și CSP-ul site-ului (public/index.php, SiteController, Tema): porțile care
    # arată că fără `cadru` totul e ca înainte (G-cmp, G-plug, G-smoke, G-seo, G-rute), cadrul (G-capturat), importul și
    # politica pe care se sprijină (G-wp, G-html5, G-html-capturat, G-captura) și runtime-ul ale cărui sloturi le pune (G-compat).
    [ADOPTA-WP-6]="G-rute G-cmp G-plug G-smoke G-seo G-wp G-html5 G-html-capturat G-captura G-capturat G-compat G-php"
    # Adoptarea WordPress, pasul 10 (pista H): harness-ul de paritate (G-paritate), unelte Node noi în tools/dev/paritate-wp/,
    # fără PHP și fără nicio cale a cererii atinsă; referința live și rapoartele reale rămân în afara repo-ului.
    [ADOPTA-WP-10]="G-rute G-paritate"
    # Adoptarea WordPress, pasul 9b (serverul): formularele de contact, căutarea, APP_KEY, fișierele statice și harta WordPress la
    # adoptare (public/index.php, CadruCapturat, deploy/lib/adopta-wp.php, importul): porțile cadrului și ale importului (G-capturat,
    # G-wp), cele noi (G-formulare, G-deploy-wp) și cele care arată că fără cadru totul e ca înainte (G-cmp, G-smoke, G-rute).
    [ADOPTA-WP-9b]="G-rute G-cmp G-smoke G-wp G-capturat G-formulare G-deploy-wp G-php"
    # Mutarea unui site WooCommerce, pista A (fundația, docs/MAGAZIN-WC.md): regiunile dinamice (CadruCapturat, importul capturat,
    # migrarea nucleu/0072), rutele condiționate (Router), dispecerul cheilor de pe / și CSP-ul pe rută (public/index.php, CspSite),
    # înregistrările pistelor (config/plugins.php, sloturi.json, SchemaDivi4): G-regiuni (nouă), porțile cadrului și ale importului
    # pe care se sprijină (G-capturat, G-wp, G-html5, G-html-capturat, G-deploy-wp), runtime-ul ale cărui seturi le declară
    # (G-compat), testele pluginurilor (rutele noi și proprietarii lor) și cele care arată că fără magazin_wc totul e ca înainte
    # (G-cmp, G-smoke, G-seo, G-rute). Unde rulează (IG-06, docs/MAGAZIN-WC.md, „Porțile”): G-rute cere lista neagră a pachetului
    # ateliere (CMS_DEV_LISTA_NEAGRA, 11b pică fără ea); G-smoke și G-php rulează test-securitate.php, a cărui jumătate MySQL 8
    # pornește MySQL 8, deci într-un mediu fără MySQL 8 cer CMS_DEV_DOAR_MARIADB=1; test-admin-faza-d.php (din G-smoke) cere
    # arborele Bioscem scos de compara-cu-baza.sh, deci G-cmp înaintea lui (ordinea de aici); G-cmp cere valorile private ale
    # înghețării Bioscem (tools/inghetare/genereaza-setari.php --site=bioscem). Testul de fum al pachetului ateliere însuși
    # (SITE_DATE_DOSAR=site-uri/ateliere) nu e o poartă: eșecurile lui așteptate sunt în docs/MAGAZIN-WC.md.
    [MAGAZIN-WC-A]="G-rute G-regiuni G-capturat G-compat G-wp G-html5 G-html-capturat G-deploy-wp G-plug G-cmp G-smoke G-seo G-php"
    # Automatizările newsletterului (26 nov 2026, pluginul automatizari): migrările noi (G-mig), rutele și garda (G-rute, G-plug),
    # Bioscem neschimbat (G-cmp: pluginul nu e în licența lui), adminul (G-admin), copia de verificare (G-verif: regulile 27),
    # poarta lui (G-automatizari) și testul de fum, unde rulează și ea.
    [AUT]="G-rute G-mig G-cmp G-plug G-admin G-verif G-automatizari G-smoke G-php"
    # Limita zilnică a SMTP-ului (30 nov 2026): migrările nucleu/0083 și magazin/0084 (G-mig), rutele neschimbate (G-rute), Bioscem neschimbat
    # (G-cmp: emailurile capturate trec prin mail(), unde limita nu se aplică), copia de verificare (G-verif: regulile 28),
    # newsletterul și automatizările (G-automatizari), poarta ei și testul de fum, unde rulează și ea.
    [SMTP]="G-rute G-mig G-cmp G-plug G-verif G-automatizari G-limita-smtp G-smoke G-php"
    # Pagina „Pluginuri” (30 nov 2026): rutele noi și catalogul (G-rute), Bioscem neschimbat (G-cmp), pluginurile și căutarea pe
    # licențe (G-plug), adminul și tastatura (G-admin, G-tastatura: linkul din bara de jos, pagina nouă), preluarea licenței (G-lic:
    # aceeași cerere, prin CrmClient), poarta ei (G-pluginuri) și testul de fum.
    [PLG]="G-rute G-cmp G-plug G-admin G-tastatura G-lic G-pluginuri G-smoke G-php"
    # Cadourile din coș (2 dec 2026, pluginul cadouri_checkout): migrarea cadouri_checkout/0087 (G-mig), rutele și catalogul (G-rute),
    # Bioscem neschimbat (G-cmp: pluginul e în „toate”, fără cadouri nimic nu se schimbă), pluginurile (G-plug), adminul și tastatura
    # (G-admin, G-tastatura: intrarea „Cadouri” și paginile noi), pachetele (G-pachet), poarta lui (G-cadouri) și testul de fum.
    [CAD]="G-rute G-mig G-cmp G-plug G-admin G-tastatura G-pachet G-cadouri G-smoke G-php"
    # Sertarul lateral „Oferte” ca plugin (2 dec 2026, sertar_oferte, gratuit): rutele și catalogul (G-rute), Bioscem neschimbat (G-cmp:
    # pluginul e în „toate”, cu setările implicite sertarul e cel de până acum), pluginurile (G-plug: sertarul fără oferte_bbd),
    # adminul și tastatura (G-admin, G-tastatura: intrarea „Sertar oferte”, nota din Setări magazin), poarta lui (G-sertar), cadourile
    # (G-cadouri) și testul de fum.
    [SRT]="G-rute G-cmp G-plug G-admin G-tastatura G-sertar G-cadouri G-smoke G-php"
    # Designurile listelor de produse (dec 2026, pluginul catalog): rutele noi (Cutii de promoție) și catalogul (G-rute), pluginurile și
    # tokenul nou „produse” (G-plug), adminul și tastatura (G-admin, G-tastatura: lista codurilor din cele patru editoare, intrarea
    # „Cutii de promoție”), pachetele (G-pachet), golden master-ul (G-calc: paginile fără codurile noi neschimbate), poarta lor
    # (G-designuri) și sintaxa (G-php). G-cmp nu: editoarele de cod din admin au acum lista nouă a codurilor (diferență voită față de
    # Bioscem, nedeclarată încă în compara-cu-baza.php).
    [DES]="G-rute G-plug G-admin G-tastatura G-pachet G-calc G-designuri G-php"
    # Pista E (newsletter-ul MailPoet): importul și adresele vechi (G-mp-import, G-mailpoet-compat, noi), abonarea Divi în runtime-ul
    # compat (G-compat), regiunea mailpoet:pagina (G-regiuni), importul WordPress în care intră (G-wp) și cele care arată că pe orice alt
    # site totul e ca înainte (G-cmp, G-plug, G-smoke, G-seo, G-rute, G-formulare, G-capturat, G-html-capturat).
    [MAGAZIN-WC-E]="G-rute G-mp-import G-mailpoet-compat G-regiuni G-compat G-capturat G-formulare G-html-capturat G-wp G-plug G-cmp G-smoke G-seo"
    # Pista D (datele magazinului WooCommerce): importul (G-wc-import, nouă), importul WordPress în care intră și cel MailPoet lângă el
    # (G-wp, G-mp-import), migrările 0073, 0074, 0075, 0076 și 0080 (G-mig, G-baza prin G-mig) cu regulile copiei de verificare
    # (G-verif), regiunile și rutele magazinului (G-regiuni, G-rute) și cele care arată că pe orice alt site totul e ca înainte
    # (G-cmp, G-plug, G-smoke, G-seo, G-php).
    [MAGAZIN-WC-D]="G-rute G-wc-import G-mp-import G-wp G-mig G-verif G-regiuni G-plug G-cmp G-smoke G-seo G-php"
    # Pista G (magazinul, partea 1: produsul, coșul, coșul plutitor, lista): coșul și randatorii lui (G-wc-cos, nouă), regiunile și
    # rutele magazinului (G-regiuni, G-rute), setările scrise de import (G-wc-import), runtime-ul compat cu scripturile coșului (G-compat,
    # G-capturat), importul WordPress (G-wp), copia de verificare (G-verif) și cele care arată că pe orice alt site totul e ca înainte
    # (G-cmp, G-plug, G-smoke, G-seo, G-php).
    [MAGAZIN-WC-G]="G-rute G-wc-cos G-wc-import G-regiuni G-compat G-capturat G-wp G-verif G-plug G-cmp G-smoke G-seo G-php"
    # Pista B, partea 1 (blogul: importul articolelor și paginile lor din panou): blogul (G-blog, nouă), regiunile (G-regiuni), tăierea și
    # importul capturat (G-capturat, G-wp) și cele care arată că pe orice alt site totul e ca înainte (G-cmp, G-plug, G-smoke, G-seo, G-php).
    [MAGAZIN-WC-B]="G-rute G-blog G-regiuni G-capturat G-wp G-plug G-cmp G-smoke G-seo G-php"
    # Pista L (magazinul, partea 2: finalizarea comenzii, comanda primită, plata unei comenzi, contul): G-wc-cos (partea 3), regiunile
    # și rutele (G-regiuni, G-rute), setările scrise de import (G-wc-import), runtime-ul compat (G-compat, G-capturat), importul (G-wp)
    # și cele care arată că pe orice alt site totul e ca înainte (G-cmp, G-plug, G-smoke, G-seo, G-php).
    [MAGAZIN-WC-L]="G-rute G-wc-cos G-wc-import G-regiuni G-compat G-capturat G-wp G-plug G-cmp G-smoke G-seo G-php"
    # Pista H (plata Stripe: formularul încorporat, sesiunea, întoarcerea, webhook-ul și la adresa veche, rambursarea): G-wc-cos (partea
    # 4, cu un Stripe fals și pasul din browser), regiunile, rutele și CSP-ul (G-regiuni, G-rute), runtime-ul compat cu stripe-oc.js
    # (G-compat, G-capturat), importul (G-wp, G-wc-import) și cele care arată că pe orice alt site totul e ca înainte, cu webhook-ul
    # Stripe al lor (G-cmp, G-plug, G-smoke, G-seo, G-php).
    [MAGAZIN-WC-H]="G-rute G-wc-cos G-wc-import G-regiuni G-compat G-capturat G-wp G-plug G-cmp G-smoke G-seo G-php"
    # Pista K (datele evenimentelor: calendarul, data aleasă la cumpărare, panoul, importul): G-evenimente (nouă), coșul și comanda
    # magazinului (G-wc-cos), importul (G-wc-import, G-wp), regiunile și rutele (G-regiuni, G-rute), calendar.js (G-compat,
    # G-capturat), migrarea 0079 și copia de verificare (G-mig, G-verif) și cele care arată că pe orice alt site totul e ca înainte
    # (G-cmp, G-plug, G-smoke, G-seo, G-php).
    [MAGAZIN-WC-K]="G-rute G-evenimente G-wc-cos G-wc-import G-regiuni G-compat G-capturat G-wp G-mig G-verif G-plug G-cmp G-smoke G-seo G-php"
    # Pista J (automatizările cu declanșatorii WooCommerce și importul automatizărilor MailPoet): migrarea automatizari/0091 și copia
    # de verificare (G-mig, G-verif, ca AUT și SMTP), motorul cu declanșatorii, acordul și ritmul (G-automatizari, partea W; G-limita-smtp,
    # bugetul comun), importul (G-mp-import, partea J; G-wp: Importator și scriptul importului, cu conflictele automatizărilor), adresele
    # vechi ale cozilor automatizărilor (G-mailpoet-compat), checkout-ul și contul cu evenimentul „cont nou” (G-wc-cos), rutele și
    # pluginurile (G-rute, G-plug) și cele care arată că pe orice alt site totul e ca înainte (G-cmp, G-smoke, G-seo, G-php).
    [MAGAZIN-WC-J]="G-rute G-mig G-verif G-automatizari G-limita-smtp G-mp-import G-wp G-mailpoet-compat G-wc-cos G-plug G-cmp G-smoke G-seo G-php"
    # Pista M (exportul de pe găzduirea veche, oglinda, comenzile venite după mutare): exportatorul și restaurarea (G-export-wp), importul
    # neschimbat din oglindă (G-wp, G-wc-import, G-mp-import), captura cu lista adreselor (G-captura), adoptarea WordPress (G-deploy-wp, și din export),
    # rutele (G-rute) și PHP-ul minim (G-php; exportatorul stă în deploy/, verificat de verifica-php.sh).
    [MAGAZIN-WC-M]="G-rute G-export-wp G-wp G-wc-import G-mp-import G-captura G-deploy-wp G-php"
    # Pista N (comparația site vechi – site nou: N1 paritate-http.php, regula adreselor și amprenta-site.php sigură pe un WordPress live, N2
    # scenariile harness-ului și --paritate-ok= la adoptare, N3 datele, N4 coșul pe site-ul nou): poarta ei (G-comparatie, nouă), amprenta
    # paginilor care folosește acum regula adreselor (G-calc: test-amprenta-site.php), harness-ul de paritate cu scenariile noi (G-paritate),
    # adoptarea cu pasul 11 (G-deploy-wp), uneltele de pe servere din tools/verificare (G-verif, G-sonde), rutele și sintaxa (G-rute, G-php).
    [MAGAZIN-WC-N]="G-rute G-comparatie G-calc G-paritate G-deploy-wp G-verif G-sonde G-php"
)
ORDINE_WP="WP-01 WP-02 WP-03 WP-04 WP-05 WP-06 WP-07 WP-08a WP-08 WP-09 WP-10 WP-11 WP-11b BV-pachet WP-12 WP-12b WP-13 WP-14
WP-15 WP-16 WP-17 WP-18 WP-19 WP-20 WP-21 WP-22 WP-23 WP-24 WP-25 WP-26 WP-27 WP-28 WP-29 WP-30 WP-31 WP-32 WP-33
WP-34 WP-35 WP-36 WP-37 WP-38 WP-39 WP-40 WP-41 WP-R E2-deploy ADOPTA-WP-2 ADOPTA-WP-3 ADOPTA-WP-4a ADOPTA-WP-5a ADOPTA-WP-8a ADOPTA-WP-6 ADOPTA-WP-10 ADOPTA-WP-9b MAGAZIN-WC-A AUT SMTP PLG CAD SRT DES MAGAZIN-WC-E MAGAZIN-WC-D MAGAZIN-WC-G MAGAZIN-WC-B MAGAZIN-WC-L MAGAZIN-WC-H MAGAZIN-WC-K MAGAZIN-WC-J MAGAZIN-WC-M MAGAZIN-WC-N"

if [ "$LISTA" = 1 ]; then
    echo "Porțile:"
    for p in G-rute G-cmp G-cmp-istoric G-plug G-plug-fiecare G-smoke G-seo G-php G-runner G-baza G-mig G-nestrict G-inst G-vechi G-paths G-verif G-sonde G-calc G-vizual G-pachet G-lic G-admin G-tastatura G-deploy G-wp G-html5 G-html-capturat G-captura G-compat G-capturat G-formulare G-deploy-wp G-paritate G-regiuni G-automatizari G-limita-smtp G-pluginuri G-cadouri G-sertar G-designuri G-mp-import G-mailpoet-compat G-wc-import G-wc-cos G-blog G-evenimente G-export-wp G-comparatie; do
        printf '  %-15s %s (din %s)\n' "$p" "${DESCRIERE[$p]}" "${ADUSA_DE[$p]}"
    done
    echo
    echo "WP → porți:"
    for w in $ORDINE_WP; do
        printf '  %-7s %s\n' "$w" "${PORTI[$w]}"
    done
    exit 0
fi

[ -n "$WP" ] || die "lipsește --wp=<id> (de exemplu --wp=WP-01; --lista arată tabelul)"
[ -n "${PORTI[$WP]+x}" ] || die "WP necunoscut: $WP (--lista arată tabelul)"
verifica_mediul

alese="${PORTI[$WP]}"
if [ -n "$DOAR" ]; then
    alese=""
    for p in ${DOAR//,/ }; do
        [ -n "${COMENZI[$p]+x}" ] || die "poartă necunoscută: $p"
        alese+="$p "
    done
fi

# Porțile care citesc clonele codurilor vechi, la „ultimul commit revizuit” din docs/de-portat.md: comparația cu
# Bioscem (și în testele pluginurilor, E, și în stilurile calculate, G-vizual) doar clona Bioscem; testul de fum (înghețarea
# setărilor celor patru site-uri, și în G-php și G-vechi), testele migrărilor (fixture-urile, T10), testul pachetelor (Bioscem și
# Biovitality, G-pachet), golden master-ul (Bioscem și, din WP-11b, Biovitality, G-calc) și, din revizuirea WP-11b, testele
# încărcării (lista albă a setărilor, citită din codul Bioscem și Biovitality, G-verif) toate patru. O
# clonă fără commit-ul ei oprește totul de la început, cu numele clonei, în loc de un eșec adânc într-o poartă.
clone_cerute=""
for p in $alese; do
    case "$p" in
        G-smoke|G-php|G-mig|G-vechi|G-pachet|G-calc|G-verif) clone_cerute="toate" ;;
        G-cmp|G-plug|G-plug-fiecare|G-vizual) [ -n "$clone_cerute" ] || clone_cerute="bioscem" ;;
    esac
done
case "$clone_cerute" in
    toate) verifica_clonele ;;
    bioscem) verifica_clonele bioscem ;;
esac

RAPORT="$CMS_DEV_DIR/porti-$WP.txt"
COMMIT="$(git -C "$RADACINA" rev-parse --short HEAD 2>/dev/null || echo '?')"
MODIFICAT=""
[ -n "$(git -C "$RADACINA" status --porcelain 2>/dev/null)" ] && MODIFICAT=" (+ modificări necomise)"
{
    echo "Porțile $WP — $(date '+%Y-%m-%d %H:%M:%S'), commit $COMMIT$MODIFICAT, PHP $("$CMS_DEV_PHP" -r 'echo PHP_VERSION;'), php_min $MINIM"
    echo "Porți: $alese"
    echo
} > "$RAPORT"

trecute=()
start_total=$SECONDS
for p in $alese; do
    adusa="${ADUSA_DE[$p]}"
    jurnal="$CMS_DEV_DIR/porti-$WP-$p.log"
    : > "$jurnal"
    echo "== $p: ${DESCRIERE[$p]}" | tee -a "$RAPORT"
    start=$SECONDS
    cod=0
    IFS=$'\n' read -r -d '' -a comenzi < <(echo "${COMENZI[$p]}" | sed 's/ ;; /\n/g'; printf '\0')
    for comanda in "${comenzi[@]}"; do
        [ -n "$comanda" ] || continue
        unealta="$(echo "$comanda" | sed -E 's/^([A-Z_]+=[^ ]+ )*//' | awk '{ print ($1 ~ /php\.sh$/) ? $2 : $1 }')"
        if [ ! -e "$RADACINA/$unealta" ]; then
            echo "  EȘEC  $unealta nu există încă (vine în $adusa)" | tee -a "$RAPORT"
            cod=1
            break
        fi
        echo "  ...   $comanda" | tee -a "$RAPORT"
        if (cd "$RADACINA" && eval "$comanda") >> "$jurnal" 2>&1; then
            echo "  OK    $(grep -v '^\s*$' "$jurnal" | tail -1 | cut -c1-200 || true)" | tee -a "$RAPORT"
        else
            cod=$?
            echo "  EȘEC  cod $cod: $comanda (ultimele rânduri mai jos; tot în $jurnal)" | tee -a "$RAPORT"
            { grep -E 'EȘEC|DIFERĂ|EROARE|PORT |SEO ' "$jurnal" || true; } | head -20 | sed 's/^/        /' | tee -a "$RAPORT"
            tail -5 "$jurnal" | sed 's/^/        /' | tee -a "$RAPORT"
            break
        fi
    done
    durata=$((SECONDS - start))
    if [ "$cod" != 0 ]; then
        rezumat="porti $WP: EȘEC la $p după ${#trecute[@]} porți trecute (${trecute[*]:-niciuna}), commit $COMMIT$MODIFICAT"
        { echo; echo "$rezumat"; } | tee -a "$RAPORT"
        exit 1
    fi
    trecute+=("$p")
    echo "  ($p: ${durata}s)" | tee -a "$RAPORT"
done

total=$((SECONDS - start_total))
rezumat="porti $WP: ${#trecute[@]}/${#trecute[@]} porți trecute (${trecute[*]}), commit $COMMIT$MODIFICAT, PHP $("$CMS_DEV_PHP" -r 'echo PHP_VERSION;') + php$MINIM, $((total / 60)) min"
{ echo; echo "$rezumat"; } | tee -a "$RAPORT"
