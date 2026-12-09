# Ce se schimbă pentru site când trece de pe WordPress pe codul comun

Lista se predă proprietarului la adoptare. Implicitul e „identic”: paginile ies din documentele capturate de pe site-ul de azi, iar
părțile care se schimbă după vizitator (coșul, checkout-ul, contul, listele de articole, calendarul) din regiunile dinamice, în
markupul de azi. Fiecare abatere e scrisă aici, cu motivul, în commit-ul pistei care o face (docs/MAGAZIN-WC.md).

## Ce se vede

| ID | Unde | Ce se schimbă | De ce |
|---|---|---|---|
| VC-PLATA-001 | Scripturile Stripe | Se încarcă doar pe checkout și pe paginile metodelor de plată din cont, nu și pe paginile de produs și pe coș. Politica de securitate a paginilor (CSP) permite sursele Stripe doar acolo. | Pe celelalte pagini nu e nevoie de ele (butoanele de plată rapidă sunt oprite și azi). |

## Ce nu se vede (dar se verifică)

| Unde | Ce se schimbă | De ce |
|---|---|---|
| Paginile coșului, ale checkout-ului și ale contului | Nu se țin niciodată în cache (`Cache-Control: no-store, private`); celelalte pagini da, fără nicio dată a vizitatorului în ele. | Datele unui vizitator nu ajung niciodată la altul. |
| Comparația capturilor (doar la verificare, nu în paginile servite) | În afara celor patru valori aleatoare ale oricărui site WordPress (secretul cardului de încorporare, literele ascunse ale unui email, ID-urile taburilor cardului, ora generării sitemap-ului, și în traducerea română a AIOSEO), încă două se compară fără ele: codul aleator al câmpului „Cantitate” de pe paginile de produs (`quantity_…`, nou la fiecare cerere) și codurile containerelor de eroare din formularul de administrare al abonamentului MailPoet (`mailpoet_error_…`). Paginile servite le păstrează pe cele capturate. | Altfel două cereri la rând pe site-ul de azi ar părea diferite; fiecare regulă e ancorată pe construcția ei exactă (valoarea întreagă, cu perechea ei) și testată (G-captura). |

## Datele magazinului: produsele, clienții, comenzile, cupoanele (pista D)

Produsele, conturile clienților (cu aceeași parolă), comenzile, cupoanele și descărcările trec de pe WooCommerce. Abaterile:

| ID | Unde | Ce se schimbă | De ce |
|---|---|---|---|
| VC-MAG-01 | Conturile din administrare | Conturile doar de personal (administrator, editor, manager de magazin…) fără nicio comandă nu devin conturi de client; adminii site-ului nou se fac în panoul lui. Un cont de personal cu comenzi devine client. | Panoul site-ului nou are adminii lui, separați de clienți. |
| VC-MAG-02 | Comenzile | Ciornele checkout-ului (coșuri neterminate) și comenzile din coșul de gunoi nu trec. | Nu sunt comenzi. |
| VC-MAG-03 | Starea comenzilor în administrare | Stările WooCommerce devin stările site-ului nou: „În așteptare” (on-hold) → în așteptare, „În procesare” → în procesare și plătită, „Finalizată” → finalizată și plătită, „Anulată”, „Rambursată”, „Eșuată” la fel; starea WooCommerce rămâne și ea pe comandă. Suma rambursată (și parțial) rămâne pe comandă. | Codul comun are stările lui; nimic nu se pierde. |
| VC-MAG-04 | Notele comenzilor | Notele scrise de WooCommerce însuși (semnate „WooCommerce”) au autorul „sistem”. | Le scrie programul, nu o persoană. |
| VC-MAG-05 | Comenzile cu taxe suplimentare | O taxă suplimentară a unei comenzi (fee) intră în total, fără un rând al ei (importul o semnalează). | Comanda site-ului nou n-are rânduri de taxe. |
| VC-MAG-06 | Jurnalul descărcărilor | Adresa IP a celui care a descărcat nu trece. | Nu e nevoie de ea. |
| VC-MAG-07 | Cine a folosit un cupon | Se ține contul sau amprenta adresei (nu adresa) unui client fără cont. | Ajunge pentru limita pe client, fără adresa în clar. |
| VC-MAG-08 | Numerele comenzilor noi | Comenzile noi continuă după cel mai mare număr de comandă din WooCommerce (de exemplu 7004 după 7003). | O comandă nouă nu poate lua numărul uneia vechi. |
| VC-MAG-09 | Cardurile salvate | Trec doar cardurile salvate la Stripe; cele ale altui procesator de plăți nu (importul le numără). | Site-ul nou plătește doar prin Stripe. |
| VC-MAG-10 | Cupoanele | Un cupon legat doar de produse sau categorii care nu mai există (sau nu trec) intră inactiv. | Altfel s-ar aplica tuturor produselor. |
| VC-MAG-11 | Adresele din altă țară | În câmpul județului apar regiunea și țara (de exemplu „BY, DE”). | Site-ul nou n-are un câmp separat pentru țară. |

## Magazinul: pagina produsului, coșul, coșul plutitor, lista (pista G)

Produsul, adăugarea în coș, coșul cu cupoanele și coșul plutitor arată și se poartă ca azi (aceleași texte, aceleași mesaje
WooCommerce, aceleași legături). Abaterile:

| ID | Unde | Ce se schimbă | De ce |
|---|---|---|---|
| VC-MAG-12 | Coșul plutitor de pe paginile site-ului | Numărul de pe buton și conținutul panoului vin de la server imediat după încărcarea paginii (pagina are la început coșul gol, cum s-a capturat). Fără JavaScript, butonul nu arată numărul (formularele și pagina coșului merg). | Paginile produselor și listele stau în cache, ca să fie rapide; coșul unui vizitator nu poate fi în ele. |
| VC-MAG-13 | Coșurile deschise în momentul mutării | Ce avea un vizitator în coș pe WordPress nu trece pe site-ul nou (coșul începe gol). | Coșul WordPress stă în sesiunea WooCommerce, care nu se mută; comenzile, conturile și cupoanele trec. |
| VC-MAG-14 | Rândul unui cupon în totalurile coșului și în panou | „Cupon: <cod>”, reducerea cu „-” și „[Înlătură]”, în forma WooCommerce (pe site nu s-a putut captura un coș cu cupon). | Șablonul WooCommerce; se verifică la comutare cu un cupon de probă. |
| VC-MAG-15 | „Continuă cumpărăturile” din mesajul adăugării | Duce înapoi la pagina de unde s-a adăugat produsul (ca WooCommerce, după pagina de proveniență), ca legătură pe același site. | Fără adresa completă a site-ului în pagină; altă proveniență decât site-ul duce la magazin. |
| VC-MAG-16 | Legăturile „×” și formularul coșului deschise mult după | Codul de siguranță (nonce) ține cât sesiunea vizitatorului, nu 12–24 de ore; o legătură dintr-o altă sesiune (alt browser) nu mai schimbă nimic și arată „Sesiunea ta a expirat”. | Codul e legat de sesiune, nu de ceas. |
| VC-MAG-17 | Erorile coșului plutitor | Mesajul de eroare al unei acțiuni din panou (de exemplu stocul) e textul mesajului WooCommerce, fără legături în el. | Scriptul pune doar text în pagină (politica de securitate). |
| VC-MAG-18 | Pagina coșului vizitată prima dată | Pornește sesiunea vizitatorului (cookie-ul ei) chiar cu coșul gol (WooCommerce: doar după prima adăugare). | Pagina coșului nu stă niciodată în cache; cookie-ul e strict necesar (coșul), fără date în el. |
| VC-MAG-19 | Datele structurate ale produsului (JSON-LD) | Prețul și disponibilitatea din ele rămân cele capturate până la regula lor (nu se poate încă alege scriptul fără clasă al WooCommerce); pagina, formularul și lista arată prețul de acum. | Se rezolvă la importul de pe server, cu regula decisă atunci. |
| VC-MAG-20 | Adăugarea în coș fără JavaScript, refuzată (de exemplu peste stoc) | Duce la pagina coșului, unde se arată eroarea (WooCommerce o arăta pe pagina produsului). Cu JavaScript, eroarea apare în panoul coșului, ca azi. | Pagina produsului stă în cache și nu are mesajele coșului. |

## Finalizarea comenzii, pagina de mulțumire, contul (pista L)

Proprietarul a ales ca aceste pagini să fie noi, în forma paginilor CMS-ului, între antetul și subsolul de azi (care rămân exact ca acum,
ca și stilul și celelalte pagini). Coșul rămâne cel de azi.

| ID | Unde | Ce se schimbă | De ce |
|---|---|---|---|
| VC-L-01 | Finalizarea comenzii (`/checkout/`) | Pagină nouă: formularul de facturare în stânga (aceleași câmpuri ca azi), rezumatul în dreapta (produsele, cuponul, totalul, bifa newsletterului, acordul cu termenii, butonul), în culoarea butoanelor site-ului. Plata cu cardul se face pe pagina următoare (pista H). | Decizia proprietarului (pagini în forma CMS-ului). |
| VC-L-02 | Pagina de mulțumire (`/checkout/order-received/…`) | Pagină nouă: bifa, numărul, data, emailul și totalul, apoi produsele și adresa. În alt browser decât cel care a plasat comanda (fără cont) se văd doar numărul, data și starea. | Decizia proprietarului; datele personale doar pentru cine a plasat comanda. |
| VC-L-03 | Contul (`/my-account/…`) | Pagini noi: intrarea și contul nou pe taburi; în cont, cardul cu numele, meniul (panou, comenzi, adresa de facturare, detaliile contului) și ieșirea. Adresele de azi rămân (inclusiv linkurile vechi din emailuri). Descărcările vin cu pista lor; cardurile salvate nu se mai folosesc (VC-H-03). | Decizia proprietarului. |
| VC-L-04 | Intrarea în cont | Fără reCAPTCHA (Google); în locul lui, limitele de încercări și capcana pentru roboți ale CMS-ului. Parolele de azi merg (se trec pe un format nou la prima intrare). | Fără un script Google pe pagini; aceeași protecție. |
| VC-L-05 | Contul nou | Din cont: cu parolă aleasă pe loc (ca în CMS). Din finalizarea comenzii: bifa „Creează-mi un cont”, cu linkul de setare a parolei pe email (ca azi). | Forma CMS-ului. |
| VC-L-06 | Emailurile contului (linkul de setare a parolei, resetarea parolei) | În forma emailurilor CMS-ului (culorile și logo-ul din setările emailurilor). | Decizia proprietarului. |
| VC-L-07 | Emailul contului | Nu se schimbă din „Detaliile contului” (se cere scriind site-ului). | O adresă nouă ar trebui confirmată întâi. |
| VC-L-08 | Comanda fără nimic de plătit (de pildă un cupon de 100%) | Se confirmă pe loc (în procesare), fără pagina de plată. | Ca WooCommerce. |

## Plata cu cardul (pista H)

Același cont Stripe, aceleași chei. Proprietarul a ales formularul Stripe încorporat în pagina plății comenzii, fără carduri salvate,
rambursarea din fișa comenzii și aceeași adresă a webhook-ului.

| ID | Unde | Ce se schimbă | De ce |
|---|---|---|---|
| VC-H-01 | Plata comenzii (`/checkout/order-pay/…`) | Formularul de card e formularul Stripe Checkout încorporat (cardul, 3-D Secure, alegerea monedei după setarea contului Stripe), în pagina nouă a plății, între antetul și subsolul de azi; aspectul lui se alege în contul Stripe (Branding). Fără JavaScript, un buton duce la pagina de plată Stripe. După plată, clientul ajunge pe pagina de mulțumire. | Decizia proprietarului; plata rămâne la Stripe. |
| VC-H-02 | În Stripe | Plățile noi apar ca „Comanda <număr>”, cu numărul comenzii în metadata (`order_number`, `order_id` = id-ul comenzii în CMS, `sursa` = `magazin_wc`, `site` = domeniul site-ului); cele vechi rămân cu metadata WooCommerce și se găsesc după plată. | Forma CMS-ului; comenzile vechi și noi nu se încurcă. |
| VC-H-03 | Cardurile salvate (`/my-account/payment-methods/`, `/my-account/add-payment-method/`) | Nu mai sunt: paginile lor dau 404, iar cardurile importate rămân nefolosite în bază. | Decizia proprietarului. |
| VC-H-04 | Rambursarea | Din panou, din lista comenzilor (butonul ↩️, toată suma sau o parte), și pentru comenzile importate plătite prin Stripe; una făcută din contul Stripe se vede și ea în comandă. | Decizia proprietarului. |
| VC-H-05 | Webhook-ul Stripe | Același endpoint (`/?wc-api=wc_stripe`) și aceeași cheie de semnătură, puse în Setări plăți la mutare; nimic de schimbat în contul Stripe. | Decizia proprietarului: comutare fără pași în Stripe. |

## Descărcările și emailurile comenzilor (pista I)

| ID | Unde | Ce se schimbă | De ce |
|---|---|---|---|
| VC-I-01 | Fișierele produselor (materialele atelierelor) | Se pun din panou, la produs (butonul „Fișiere”): încărcate, înlocuite, scoase, cu limita de descărcări și expirarea. Stau ascunse pe server. Fișierele de azi trec la mutare, cu limitele lor. | Pluginul „Descărcări” al CMS-ului, decizia proprietarului. |
| VC-I-02 | Linkurile de descărcare | Cele din emailurile trimise de WooCommerce merg mai departe; cele noi sunt linkuri semnate ale site-ului (nu se pot ghici). Fiecare descărcare se numără; cererile din ora de după ea (reluarea unei descărcări mari, managerele de descărcări) nu se mai numără. | Aceleași reguli ca azi (limita, expirarea, doar comenzile plătite); WooCommerce număra fiecare cerere care începea de la primul octet. |
| VC-I-03 | Unde găsește clientul fișierele | În emailul de confirmare a comenzii, pe pagina de mulțumire, în comanda din cont și în „Contul meu → Descărcări”. | Ca azi. |
| VC-I-04 | Emailurile comenzilor | Sunt emailurile CMS-ului (în culorile site-ului, textele editabile din panou, Email-uri): confirmarea după plată (cu fișierele), comanda finalizată, anulată, rambursată (la fiecare rambursare, cu suma); anunțul „comandă nouă” merge și la adresele administratorului din WooCommerce. Data aleasă a unui atelier apare lângă produs. | Decizia proprietarului (ca emailurile contului, pista L). |
| VC-I-05 | Comenzile doar cu produse virtuale și descărcabile | Se finalizează singure după plată, ca azi; clientul primește un singur email (confirmarea, cu fișierele). | WooCommerce trimitea doar „comanda finalizată”. |

## Datele atelierelor: calendarul, data aleasă, participanții (pista K)

Calendarul de pe pagina „Calendar” arată aceleași ateliere, în aceeași formă (luna, filtrul categoriilor, fereastra unui atelier),
cu datele de acum din panou. Abaterile:

| ID | Unde | Ce se schimbă | De ce |
|---|---|---|---|
| VC-K-01 | Calendarul (aspectul) | O împrospătare ușoară, aceeași structură: celulele mai curate, cu ora în fața numelui atelierului (cel mult două pe zi, apoi „+N încă”); ziua de azi marcată, zilele trecute estompate; fereastra atelierului e o carte îngrijită (poza, titlul, zilele în română, programul, prețul, nota, butonul); pe telefon, zilele cu ateliere au numărul lor și se deschid într-o listă jos pe ecran; se poate folosi și din tastatură. Culorile: alb, negru, griuri și bleumarin. | Decizia proprietarului; calendarul e scris de noi, fără biblioteca de pe un server străin (CDN). |
| VC-K-02 | Fereastra atelierului din calendar | „Pregram” devine „Program”. | Greșeală de tipar în setările pluginului de azi; importul o îndreaptă și în setări. |
| VC-K-03 | Fereastra atelierului din calendar | Data se scrie în română („marți, 15 decembrie 2026”, „21–22 noiembrie 2026”), ora ca „10:00 – 13:00”. Eticheta și primul rând ale filtrului („Category”, „All categories”) rămân cele de azi. | Datele calendarului se scriu de noi; filtrul e textul paginii capturate. |
| VC-K-04 | Pagina unui atelier | Deasupra butonului „Adaugă în coș”, lista „Selectează data” cu datele care urmează (rândul gol „Alege o dată…”, ambele schimbabile din panou); din calendar, data atelierului e deja aleasă. Fără nicio dată care urmează, lista nu apare și atelierul nu se poate cumpăra (mesajul „Ne pare rău, … nu are acum nicio dată la care să te poți înscrie.”). | Decizia proprietarului; pe site-ul de azi toate datele capturate trecuseră, deci lista de azi n-a putut fi copiată. |
| VC-K-05 | Adăugarea în coș | Fără o dată aleasă, sau cu una care nu mai e disponibilă, adăugarea e refuzată cu mesajul în forma WooCommerce („Te rog alege o dată pentru …”), pe toate drumurile: butonul paginii, linkul din calendar, panoul coșului. O dată ascunsă din panou sau trecută între timp scoate atelierul din coș (cu mesajul lui); la plasarea comenzii se verifică încă o dată. | Fiecare loc vândut are o dată. |
| VC-K-06 | Datele trecute | Apar în calendar (estompate), dar nu se pot cumpăra; data de azi se poate cumpăra toată ziua. | Decizia proprietarului. |
| VC-K-07 | Un atelier cu toate datele ascunse (anulate) | Nu se mai poate cumpăra (mesajul de la VC-K-04); nu devine un produs fără dată. Ca să se vândă fără dată, datele lui se șterg din panou. | Ascunderea unei date nu trebuie să lase atelierul de vânzare fără dată. |
| VC-K-08 | Comanda, emailurile, contul | Data aleasă apare sub atelier, ca azi: „Selected Date”, „Selected Time”, „Date Note” (etichetele se pot schimba din panou, Produse → Evenimente). În emailuri, după numele atelierului; nota, până la 500 de caractere. | Ca WooCommerce; comenzile vechi au aceleași etichete. |
| VC-K-09 | Panoul (nou) | Produse → Evenimente: datele care urmează și cele trecute, cu participanții plătiți ai fiecăreia, lista lor (comanda, numele, emailul, telefonul, starea) și fișierul CSV; la fiecare atelier, butonul 📅 cu datele lui (adăugare, schimbare, ordine, ascundere; ștergere doar fără comenzi). Produsele unei comenzi cu o dată aleasă nu se mai modifică din fișa comenzii (se anulează și se plasează din nou). Numărul de locuri nu e limitat, ca azi. | Decizia proprietarului: participanții fiecărei date, fără WordPress. |
| VC-K-10 | Mutarea | Datele atelierelor și textele calendarului trec din pluginul de azi; o a doua trecere nu dublează nimic, iar o dată ștearsă între timp pe WordPress devine ascunsă (comenzile ei rămân). Participanții comenzilor vechi se găsesc după data scrisă pe comandă. | Comenzile vechi au doar data scrisă, fără legătura cu data din plugin. |

## Cookie-urile și urmărirea vizitatorilor (pista F)

| ID | Unde | Ce se schimbă | De ce |
|---|---|---|---|
| VC-F-01 | Google Analytics, Google Ads, Google Tag Manager | Aceleași coduri ca azi, pornite doar după „Accept” în bannerul de cookie-uri (statistici: Analytics și Tag Manager; marketing: Ads), cu semnalele de acord Google (Consent Mode v2). Azi eticheta Google pornea înainte de orice alegere. | Legea cere acordul înainte; Google primește alegerea vizitatorului. |
| VC-F-02 | Evenimentele magazinului pentru Google („adăugat în coș”, „cumpărare” cu suma) | Se trimit ca azi, și de pe paginile noi de plată și mulțumire, doar după acord. | Decizia proprietarului: reclamele numără vânzările mai departe. |
| VC-F-03 | Sursa comenzilor | Atribuirea WooCommerce (`sbjs_*`) nu mai e; sursa vizitei și a comenzii o notează site-ul (`ax_sursa`, clicul pe reclamă), doar cu acordul pentru statistici. | Același rezultat în panou (Rapoarte → Sursa comenzilor), cu acord. |
| VC-F-04 | reCAPTCHA pe formulare | Nu mai e (nici scriptul Google pe pagini, nici cookie-ul lui); formularele au limitele și capcana CMS-ului. | Ca la intrarea în cont (VC-L-04). |
| VC-F-05 | Pagina „Politica cookie” | Lista cookie-urilor se refă după cele pe care le pune site-ul nou (fără WordPress, WooCommerce, MailPoet, reCAPTCHA; cu sesiunea site-ului și sursa comenzii), după aprobarea ciornei, la mutare. | Lista trebuie să fie exactă. |
| VC-F-06 | Etichetele noi din containerul Google Tag Manager | O etichetă spre un server Google necunoscut încă site-ului e oprită de politica de securitate până o adăugăm (se vede în rapoartele site-ului). | Politica de securitate a site-ului (CSP) permite doar gazdele declarate. |

## Blogul: articolele (pista B)

Articolele trec în blogul site-ului nou și se editează din panou; paginile lor arată ca azi. Abaterile:

| ID | Unde | Ce se schimbă | De ce |
|---|---|---|---|
| VC-BLOG-01 | Articolele nepublicate (ciorne, private, programate) | Nu trec; le scrii din nou în panou dacă îți trebuie. | Nu au o pagină pe site-ul de azi, deci nici un aspect de păstrat. |
| VC-BLOG-02 | Poza principală a unui articol schimbată în panou | Se arată la mărimea fișierului încărcat, fără variantele de mărimi pe care le făcea WordPress (pentru telefoane). Cât poza rămâne cea de azi, se arată exact ca azi. | Variantele le făcea WordPress la încărcare. |
| VC-BLOG-03 | Butoanele categoriilor de deasupra listelor | Vin gata scrise în pagină (nu mai apar o clipă ca „Loading categories...”), aceleași categorii, în aceeași ordine. | Le scria un script din adresele WordPress, care nu mai există. |
| VC-BLOG-04 | Paginile 2, 3… ale unei categorii | Lista e corectă; titlul paginii din bara browserului e cel al primei pagini (fără „Page 2”). La blog (/blog/page/…) titlul rămâne ca azi. | Captura n-are nicio pagină 2 a unei categorii, deci nici forma titlului ei. |
| VC-BLOG-05 | Pagina unui autor (/author/…/) | Duce la blog (/blog/). | Site-ul are un singur autor; pagina lui era chiar lista blogului și n-a fost în captură. |
| VC-BLOG-06 | O categorie fără articole | Butonul ei rămâne; pagina ei arată mesajul temei „Niciun Rezultat”. | Ca pe site-ul de azi (scriptul arăta toate categoriile). |
| VC-BLOG-07 | Textul paginii „Blog” schimbat în panou | Se vede pe prima pagină a blogului; paginile 2, 3… păstrează textul de azi (lista de articole e la zi pe toate). | Paginile următoare se fac din pagina 2 de azi. |
| VC-BLOG-08 | Fluxul RSS (/feed/) | Se face din articolele din panou, în aceeași formă; un articol doar pentru membri nu apare în el. Fluxurile unei categorii, ale unui autor și comentariile unui articol (/…/feed/) nu mai există. | Captura nu le are (nu le folosea nimeni pe site); comentariile nu trec în site-ul nou. |
| VC-BLOG-09 | Căutarea (lupa) | Arată ca azi: aceleași rezultate (pagini, articole, produse), în aceeași ordine, cu paginile 2, 3…; un articol sau un produs nou sau schimbat în panou se găsește după textul lui de acum. Un articol doar pentru membri se găsește doar după titlu și rezumat, pentru cine nu e membru. Pe paginile 2, 3… titlul din bara browserului e cel al primei pagini. | Căutarea se face acum din panou, nu din WordPress. |
| VC-BLOG-10 | Un articol nou, scris în panou | Pagina lui arată ca a celorlalte articole (aceeași machetă), la adresa /<slug>/. Nu are fluxul de comentarii și nici „încorporarea” (oEmbed) pe care le avea WordPress. Titlul din Google: cel scris la SEO, altfel „titlu \| <site>”; descrierea: cea scrisă, altfel rezumatul, altfel începutul textului. | Pagina se face din pagina unui articol de azi, cu datele articolului nou. |
| VC-BLOG-11 | Adresa (slug-ul) schimbată unui articol | Articolul trece la adresa nouă; cea veche trimite automat la ea (301). | Ca la orice pagină a site-ului nou. |
| VC-BLOG-12 | O categorie nouă (sau una fără pagină pe site-ul de azi) | Pagina ei arată ca a celorlalte categorii, cu articolele ei. | Pagina se face din pagina unei categorii de azi, cu datele categoriei noi. |
| VC-BLOG-13 | Harta site-ului pentru Google (sitemap-urile articolelor și categoriilor) | Se actualizează singură cu articolele și categoriile noi sau schimbate (dacă la mutare se reface identic din articolele de azi; altfel rămâne cea de azi). Un articol doar pentru membri sau ascuns de Google (noindex) nu apare în ea. | Se face din panou, în aceeași formă. |

## Newsletter: adresele vechi ale MailPoet, paginile abonamentului, formularele de abonare (pista E)

Linkurile din emailurile trimise de MailPoet merg mai departe (dezabonarea, administrarea, confirmarea, urmărirea, „vezi în
browser”), cu paginile de azi. Abaterile:

| ID | Unde | Ce se schimbă | De ce |
|---|---|---|---|
| VC-MP-01 | Dezabonarea „cu un clic” din emailurile vechi (antetul cu linkul urmărit) | Un POST pe linkul urmărit de dezabonare dezabonează pe loc (cu jetonul bun) și răspunde mereu 200 gol, oricare ar fi jetonul, nu cu o redirecționare (MailPoet: 302; cu un jeton greșit, 403). | RFC 8058 interzice redirecționarea; clienții de email n-o urmează; răspunsul nu spune dacă jetonul e bun. |
| VC-MP-02 | Pagina „Confirmă că vrei să te dezabonezi” | „Da, dezabonează-mă” e un buton cu aspectul legăturii (textul lui e o legătură fără adresă, deci are culoarea legăturilor temei); comentariul HTML de deasupra lipsește. În sondajul de pe pagina de după dezabonare, cu „Altele” pornit în setări, câmpul de text se vede mereu. | Fără script în pagină (CSP, politica HTML-ului capturat); merge și fără JavaScript. |
| VC-MP-03 | Formularul „Administrează-ți abonamentul” | Se trimite la propria adresă (cu un jeton anti-CSRF, într-un câmp ascuns în plus), nu la `/wp-admin/admin-post.php`, și răspunde cu o redirecționare 303. Pagina arată la fel: la mutare, tot restul formularului se verifică octet cu octet față de pagina de azi. | `/wp-admin/` nu mai există. |
| VC-MP-04 | După „Da, dezabonează-mă” | Browserul ajunge (303) la pagina „Acum ești dezabonat.”, în loc s-o primească drept răspuns la POST. | Reîncărcarea nu retrimite. Aceeași pagină. |
| VC-MP-05 | Paginile abonamentului | `og:title`, `twitter:title` și numele din JSON-LD rămân cele ale paginii de administrare; foaia de stil MailPoet e și pe pagina „nu avem o înregistrare despre tine”. | Toate stările stau în același cadru capturat; paginile sunt noindex, iar foaia stilizează doar elementele MailPoet. |
| VC-MP-06 | Administrarea, pentru clienții magazinului și utilizatorii WordPress | „Autentifică-te în contul tău” duce la `/my-account/`, nu la `/wp-login.php`. | Autentificarea WordPress nu mai există. |
| VC-MP-07 | Linkuri vechi cu un „+” transformat în spațiu | Merg (MailPoet arăta „nu avem o înregistrare despre tine”). | Decodare îngăduitoare; nu schimbă niciun link pe care MailPoet îl decodează. |
| VC-MP-08 | Capetele MailPoet ale adminului | Răspund 404, nu 403. | Nu mai există adminul WordPress. |
| VC-MP-09 | Abonații din coșul MailPoet | Linkurile lor arată „nu avem o înregistrare despre tine”; o adresă din coș care se abonează din nou e o adresă nouă, cu emailul de confirmare (MailPoet o scotea din coș, iar una abonată rămânea abonată, fără email). | Cei din coș nu se importă (cei dezabonați sau săriți ajung pe lista „nu trimite”). |
| VC-MP-10 | Paginile și linkurile făcute după o vizită | Poartă jetonul cu care a venit vizitatorul, nu jetonul păstrat de MailPoet; emailurile trimise de site au un jeton al site-ului. | Din jetoanele MailPoet păstrăm doar amprenta (sha256). |
| VC-MP-11 | Jetoane greșite și linkuri necunoscute | Un clic urmărit cu jeton greșit → pagina 404 (MailPoet: 403 gol; un POST pe linkul de dezabonare: 200 gol, VC-MP-01); un link valid cu hash necunoscut → prima pagină (MailPoet: 404); pixelul de deschidere cu jeton greșit → tot imaginea transparentă (MailPoet: 403); pagina „nu avem o înregistrare despre tine” are statusul 404, cu același conținut; în „vezi în browser”, un link fără adresă păstrată duce tot la prima pagină (MailPoet lăsa textul codului, o adresă stricată). | Poarta G-mailpoet-compat; nicio informație din răspunsul unei imagini. |
| VC-MP-12 | Clicul pe un link dintr-un email vechi și confirmarea abonării | Nu pun niciun cookie (MailPoet punea, cu urmărirea prin cookie pornită, `mailpoet_revenue_tracking` la clic și `mailpoet_subscriber`, pe 10 ani, la clic și la confirmare). | Politica de cookie-uri e refăcută fără MailPoet. |
| VC-MP-13 | „Vezi în browser” | Emailul se arată fără bara de partajare a lui MailPoet; pagina are o politică CSP proprie, fără scripturi. Un email cu fonturi Google se vede cu fonturile de rezervă din stilurile lui (pagina nu cere nimic de la Google). | Bara cere un script în pagină; fonturile Google ar trimite adresa IP a cititorului la Google, iar restul site-ului își servește fonturile de pe el. |
| VC-MP-14 | Limita de trimitere (cea importată din MailPoet) | E o „găleată cu jetoane”, nu fereastra glisantă a lui MailPoet; emailurile de confirmare nu așteaptă niciodată. | Un singur buget pentru campanii, automatizări și confirmări. |
| VC-MP-15 | Reabonarea cuiva dezabonat, inactiv sau sărit (din formular sau din bifa din checkout) | Rămâne în starea lui până dă clic pe linkul de confirmare (MailPoet: „neconfirmat” până atunci). Niciuna dintre stări nu primește emailuri. | Codul comun păstrează starea mai strictă până la consimțământ. |
| VC-MP-16 | Un link vechi de confirmare | Nu mai reabonează pe cineva care s-a dezabonat sau a devenit inactiv între timp: arată pagina de confirmare, fără nicio schimbare. O abonare nouă sau pagina de administrare reabonează. | Consimțământul trebuie să fie proaspăt. |
| VC-MP-17 | Un GET pe un link cu `request_method=POST` | Arată pagina de confirmare a dezabonării, nu dezabonează. | Un program care pre-încarcă linkurile nu trebuie să dezaboneze pe nimeni. |
| VC-MP-18 | Sondajul de după dezabonare și oprirea urmăririi, trimise de pe alt site sau cu un nonce expirat | O pagină simplă 403 („Verificarea a eșuat…”), nu pagina de eroare a WordPress. | Formularele au un nonce al site-ului și verificarea originii. |
| VC-MP-19 | „Vezi în browser” pentru emailurile automatizărilor | Închis de pista J: merge ca la campanii, cu emailul în forma trimisă de MailPoet (din exportul MailPoet) și linkurile lui; un email fără această formă păstrată se arată în forma lui nouă, din builder, fără subsol. Linkurile din ele (dezabonare, administrare, clicuri) merg, iar clicurile și deschiderile se numără în statisticile automatizării (VC-J-07). | Arhiva emailurilor automatizărilor vine cu importul lor. |
| VC-MP-20 | Adresele publice de partajare (`/mailpoet-email/<hash>-<slug>/`) | Încă nu sunt servite (pagina 404). | Ruta lor (mereu deschisă) și cheia `?mailpoet_public_email=` sunt de înregistrat de pista A; randarea e a pistei E, după ele. Importul păstrează deja identificatorul fiecărei campanii partajabile (din exportul MailPoet). |
| VC-MP-21 | Formularele de abonare din subsol și de pe paginile de atelier | Aceeași validare și aceleași stări ca pe live; o adresă deja abonată (sau una care a primit deja emailurile de confirmare îngăduite) primește același mesaj de succes ca una nouă; cu pluginul newsletter oprit, formularul arată textul Divi al eșecului. | Pagina nu spune cine e abonat; cu pluginul oprit nu se fac abonări noi. |
| VC-MP-22 | Un abonat inactiv care deschide sau dă clic într-un email vechi | Redevine abonat pe loc (MailPoet: la rularea zilnică a regulii inactivității, după ce vede implicarea); data ultimei abonări rămâne aceeași, ca la MailPoet. Un clic pe un link al abonamentului (dezabonarea, administrarea, oprirea urmăririi) se notează, dar nu-l reactivează. | Regula inactivității nu rulează încă pe site-ul mutat; fără asta, un abonat inactiv n-ar mai reveni niciodată. Cine deschide pagina de dezabonare nu arată că vrea emailuri. |
| VC-MP-23 | Paginile abonamentului (administrarea, dezabonarea, confirmarea, oprirea urmăririi, „nu avem o înregistrare despre tine”) | Nu încarcă trackerele site-ului (Google Analytics, Tag Manager, Clarity), nici după acordul pentru cookie-uri. | Adresa acestor pagini poartă adresa de email a abonatului și jetonul lui, care nu expiră și dezabonează sau deschide administrarea: trackerele le-ar păstra în rapoarte (azi le primesc). Corectură de confidențialitate. |
| VC-MP-24 | Linkul de confirmare a abonării, cerut cu HEAD (scanerele de linkuri ale filtrelor de email) | Nu confirmă nimic: răspunde 200 gol. Un GET (omul care dă clic) confirmă, ca azi. De hotărât de proprietar: dacă linkurile de confirmare trimise de site, care reabonează o adresă dezabonată, inactivă sau sărită, cer și un buton (un POST), ca linkul de confirmare propriu al CMS-ului. | Un scaner care deschide linkul nu dă acordul în locul omului; GET-ul rămâne ca la MailPoet, fiindcă emailurile vechi au doar linkul. |
| VC-MP-25 | Paginile MailPoet (administrarea abonamentului și pagina simplă a abonării) | Sub titlu rămâne doar data; numele autorului și legătura lui spre pagina de autor dispar. | Autorul acestor pagini e contul care a instalat MailPoet, iar numele lui afișat e adesea adresa lui de email; paginile sunt deschise de oricine vine dintr-un email. |
| VC-MP-26 | Emailul „Abonat nou la …” către administrator | Cel mult unul pe zi pentru același abonat și aceeași listă; după 60 de liste anunțate într-o oră, pe tot site-ul, nu mai pleacă niciunul până se eliberează ora; nu pleacă nici când bugetul comun al trimiterilor e gol (MailPoet: la fiecare abonare). | Oricine poate retrimite formularul de abonare cu adresa unui abonat activ: fără limită, ar umple căsuța administratorului și ar consuma bugetul emailurilor comenzilor și confirmărilor. |
| VC-MP-27 | Linkurile unui abonat cu un jeton MailPoet scurt (6 caractere, pe care MailPoet nu l-a lungit niciodată la 32) | După 10 jetoane greșite pentru același abonat în 24 de ore, paginile lui (administrarea, dezabonarea cu confirmare, oprirea urmăririi, confirmarea), clicurile urmărite și „vezi în browser” cu jetonul lui arată 24 de ore „nu avem o înregistrare despre tine” (MailPoet le primea mereu). Dezabonarea „cu un clic” (antetul `List-Unsubscribe` al oricărui email, urmărit sau nu) merge mereu cu jetonul bun. | Un jeton de 6 caractere hexa se ghicește în câteva ore de cereri; limita oprește ghicitul pe drumurile care arată dacă jetonul e bun, iar dezabonarea nu poate fi oprită de nimeni. Planul importului spune câți abonați au un astfel de jeton (zero, dacă MailPoet i-a lungit pe toți). |

## Automatizările newsletterului (pista J)

Automatizările MailPoet (bun venit pe o listă, cont nou, emailurile după cumpărarea unui produs) trec în „Marketing → Automatizări
newsletter” al site-ului nou, cu rulările și istoricul lor. Abaterile:

| ID | Unde | Ce se schimbă | De ce |
|---|---|---|---|
| VC-J-01 | Fluxurile | Aceleași declanșatoare, aceleași așteptări și aceleași emailuri, pornite ca azi; se editează în editorul site-ului (Marketing → Automatizări newsletter), nu în MailPoet. Un flux pe care MailPoet îl oprea pornește oprit. | Decizia proprietarului (active dacă trec verificarea). |
| VC-J-02 | Emailurile automatizărilor | Se trimit din builderul site-ului: același conținut (texte, titluri, poze, butoane, linii, coloane, rețele), cu subsolul site-ului și linkul lui de dezabonare în locul antetului și subsolului MailPoet; aspectul poate diferi puțin (fonturile, spațierea). | Decizia proprietarului: emailurile se editează în panou, iar dezabonarea e mereu în subsol. |
| VC-J-03 | Emailurile după cumpărare (cele „tranzacționale” din MailPoet) | Le primește orice cumpărător al produsului, abonat sau nu, după finalizarea comenzii (și după finalizarea pe loc a celor doar cu produse descărcabile), cu un subsol de serviciu („Primești acest email pentru că ai cumpărat de pe …”) și linkul „Nu mai trimite”, care oprește doar aceste emailuri pentru adresa lui. Pentru cine nu e abonat, deschiderile și clicurile nu se urmăresc. | Nu sunt emailuri de newsletter, deci nu au dezabonarea newsletterului; cine nu e abonat n-a acceptat urmărirea. |
| VC-J-04 | Emailul de marketing de după cel de cumpărare, în același flux | Pleacă doar abonaților activi; un cumpărător neabonat iese din flux după emailul de cumpărare. | Emailurile de marketing cer acordul. |
| VC-J-05 | Un abonat care se dezabonează sau părăsește lista care l-a pornit în flux | Iese din flux înaintea următorului email, cu motivul în statisticile automatizării. | Acordul se verifică la fiecare email. |
| VC-J-06 | Limita de trimitere | Emailurile automatizărilor iau din aceeași limită ca campaniile (VC-MP-14); când e atinsă, emailul pleacă la o trecere următoare a cronului (câteva minute mai târziu), de la același pas. Expeditorul e cel din setările de trimitere ale site-ului. | Un singur buget al trimiterilor; decizia proprietarului (expeditorul site-ului). |
| VC-J-07 | Istoricul și statisticile | Rulările, emailurile trimise, deschiderile și clicurile din MailPoet se văd în statisticile fiecărei automatizări; un flux „o singură dată pe abonat” nu mai trimite cuiva care l-a primit deja; o rulare în curs (de pildă într-o așteptare) continuă de la pasul ei. Clicurile și deschiderile din emailurile vechi se adună tot acolo. | Decizia proprietarului (istoricul întreg). |
| VC-J-08 | „Cont nou” | Pornește la contul nou din finalizarea comenzii („Creează-mi un cont”) și din „Contul meu”. | Ca azi (înregistrarea unui utilizator WordPress), pe paginile noi ale contului (VC-L-05). |
| VC-J-09 | Ce nu trece | Coșul abandonat MailPoet, filtrele pașilor, ramurile „dacă / altfel”, blocurile de cupon și emailurile de tipuri vechi (bun venit, automate, notificări de articole): dacă există, importul se oprește și le numește (pe site-ul de azi nu era niciunul la citirea din 8 decembrie 2026). La fel, înainte de mutare: un flux „cumpără un produs” fără produse ales, o setare a unui pas pe care importul n-o știe, o rulare în curs la un pas scos din flux, un link sau un buton dintr-un email care nu duce la o adresă obișnuită (http, https, email, telefon, o pagină a site-ului). | Decizia proprietarului; nu se pierde nimic pe tăcute. |

## Mutarea datelor (pe același cont de găzduire)

- Site-ul stă pe același cont de găzduire cu platforma, deci se adoptă pe drumul obișnuit (`deploy/adopta-wp.sh`): datele se citesc
  direct din baza WordPress, doar citită (produsele, clienții cu parola lor, comenzile, cupoanele, abonații, automatizările), iar
  fișierele se copiază de pe disc; clienții intră pe site-ul nou cu aceeași parolă. Nu e nevoie de un export al bazei, nici de o
  schimbare DNS. WordPress rămâne întreg lângă site-ul nou (`public_html.vechi/`): revenirea îl pune la loc. Cheile de plată, SMTP-ul,
  sesiunile, jurnalele și copiile de siguranță nu se mută: plățile, emailurile și urmărirea se configurează din nou pe site-ul nou.
- Emailurile MailPoet randate (campaniile trimise al căror HTML nu mai e în coadă, emailul de confirmare făcut în editor) le poate face
  doar WordPress-ul pornit: când planul importului le cere, proprietarul rulează o dată exportatorul în modul `doar_mailpoet`, care
  scrie numai fișierul randărilor (nicio parolă, nicio adresă de abonat). Fără el, emailurile trimise ale automatizărilor fără randare se
  văd în „vezi în browser” în forma din builder, iar campaniile nu păstrează adresa publică de partajare.
- Pagina „Finalizare comandă” de azi nu se mută: captura (un vizitator fără coș) primește doar trimiterea WooCommerce la coș, iar pe
  site-ul nou pagina e cea nouă (VC-L-01), la aceeași adresă; cu coșul gol duce tot la coș, ca azi.
- Comenzile plasate pe site-ul nou nu se mai trimit înapoi în WooCommerce. În primele 48 de ore, lista comenzilor din admin arată
  „Comenzi venite după mutare”, cu lista și CSV-ul lor: dacă site-ul se întoarce pe WordPress (revenirea), ele se reintroduc de mână.
- Exportul de pe altă găzduire (pista M: exportul întreg, oglinda, schimbarea DNS) nu se folosește pentru acest site.

## Verificarea mutării: comparația site vechi – site nou (pista N)

Pe site nu se schimbă nimic: pista N doar dovedește că site-ul nou e ca cel vechi (docs/MAGAZIN-WC.md, „N. Comparația site vechi – site
nou”). Ce trebuie știut:

| Unde | Ce se întâmplă | De ce |
|---|---|---|
| Site-ul vechi, înainte de comutare | Comparația HTTP (N1) cere de pe el doar paginile care lipsesc din captură (produsele, categoriile, paginile magazinului), cel mult una pe secundă, ca un vizitator: fără coș, fără formulare, fără logare, fără trackere; administrarea, contul, finalizarea comenzii, descărcările și MailPoet nu se cer niciodată. | Site-ul vechi rămâne neatins (decizia 9). |
| Comparația coșului și a comenzii (N4) | Se face doar pe site-ul nou (copia de verificare sau o oglindă locală), cu Stripe în modul de test; o comandă de probă poartă nota „Comandă de probă (fum-magazin.php)”. | Pe site-ul live nu se plasează nicio comandă de probă. |
| Diferențele găsite de comparație | Fiecare diferență a site-ului nou față de cel vechi (codul unei adrese, titlul, descrierea, canonical, cookie-urile, cache-ul…) e fie reparată, fie trecută în acest fișier, cu motivul, înainte de comutare; adoptarea cere raportul de paritate „trecut” (pasul 11). | Implicitul rămâne „identic”. |

