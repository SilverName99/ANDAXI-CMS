<?php

declare(strict_types=1);

/**
 * $contractAdminPorturi: diferențele declarate ale contractului adminului față de eticheta `admin-inainte-b`
 * (tools/dev/contract-admin.php, poarta G-admin). Un sub-tablou pe WP (planul, §4.3), fiecare declarație cu motivul ei:
 *
 *   'cheie-unica' => ['ce' => 'adaugat'|'scos', 'rand' => '<regex pe rândul contractului>',
 *                     'cale' => '<regex pe adresa paginii>' (lipsă = orice pagină), 'licenta' => … , 'rol' => … ,
 *                     'motiv' => 'de ce (în română)']
 *
 * Rândurile contractului sunt descrise în tools/dev/lib/contract-admin.php. Regulile:
 *  - o declarație acoperă un singur fel de rând, scris cât mai exact (fără „.*” care ar ascunde altceva);
 *  - fiecare declarație trebuie să acopere ceva măcar o dată în rulare (altfel poarta pică: n-ar dovedi nimic);
 *  - un formular nou poate posta doar spre o adresă care există deja în contractul etichetei (WP-33: bara acțiunilor în
 *    masă), deci un rând „form …” adăugat se declară doar cu adresa lui exactă.
 *
 * @return array<string, array<string, array<string, mixed>>>
 */
return [
    // WP-29: contractul de bază. Pe codul neatins, 0 diferențe: nimic declarat.
    'WP-29' => [],

    // WP-30: cadrul nou (meniul în cele opt grupuri, antetul, culoarea adminului). Paginile nu se schimbă.
    'WP-30' => [
        'sari-la-continut' => ['ce' => 'adaugat', 'rand' => '^link #continut$',
            'motiv' => 'linkul „Sari la conținut” al cadrului (primul element la Tab, pentru cine lucrează cu tastatura)'],
        'grupuri-vechi' => ['ce' => 'scos', 'rand' => '^data data-toggle-group = (utilizatori|magazin|configurare|blog|emailuri|newslettere)$',
            'motiv' => 'grupurile meniului de dinainte (Utilizatori, Magazin, Configurare, Blog, Setări email, Email-uri) își țineau cheia '
                . 'în data-toggle-group; meniul nou (docs/ARHITECTURA-ADMIN.md) leagă butonul grupului de lista lui prin aria-controls'],
        'meniu-newslettere' => ['ce' => 'adaugat', 'rand' => '^link /admin/emails/newsletters\\?tab=campaigns$', 'licenta' => ['toate', 'bioscem'],
            'rol' => ['adm', 'emailuri'],
            'motiv' => 'intrarea nouă „Newslettere” din Marketing (pagina campaniilor, la care se ajungea doar din tab-urile emailurilor)'],
        'accent-formular' => ['ce' => 'adaugat', 'rand' => '^form POST /admin/settings/store$', 'cale' => '^/admin/settings/store$', 'rol' => 'adm',
            'motiv' => 'formularul „Culoarea adminului” din Setări magazin / Setări site (aceeași adresă ca restul paginii)'],
        'accent-actiune' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/settings/store input:hidden action = save_admin_accent$',
            'cale' => '^/admin/settings/store$', 'rol' => 'adm', 'motiv' => 'acțiunea formularului „Culoarea adminului”'],
        'accent-culoare' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/settings/store input:color admin_culoare_accent$',
            'cale' => '^/admin/settings/store$', 'rol' => 'adm', 'motiv' => 'culoarea aleasă (setarea admin_culoare_accent)'],
        'accent-reseteaza' => ['ce' => 'adaugat', 'rand' => '^buton POST /admin/settings/store reseteaza = 1$',
            'cale' => '^/admin/settings/store$', 'rol' => 'adm', 'motiv' => 'butonul „Resetează” (accentul neutru)'],
    ],

    // WP-32: Acasă („B — Compact”: cifrele zilei, graficul, comenzile recente, „De făcut”, stocul, rândul de sănătate) și
    // „Abonamentul tău” (o intrare nouă în Setări). Celulele noi sunt ale tabelului „Comenzi recente” de pe Acasă.
    'WP-32' => [
        'meniu-abonament' => ['ce' => 'adaugat', 'rand' => '^link /admin/abonament$', 'rol' => 'adm',
            'motiv' => 'intrarea „Abonamentul tău” din Setări (doar administratorul general) și butonul de pe Acasă'],
        'acasa-stoc' => ['ce' => 'adaugat', 'rand' => '^link #acasa-stoc$', 'cale' => '^/admin$', 'rol' => 'adm',
            'motiv' => 'cardul „Stoc scăzut” și rândul lui din „De făcut” duc la lista stocului de pe aceeași pagină'],
        'acasa-comenzi' => ['ce' => 'adaugat', 'rand' => '^link /admin/orders$', 'cale' => '^/admin$', 'rol' => 'adm',
            'motiv' => 'butonul „Toate comenzile” din antet și numărul comenzilor din rândul „pe scurt”'],
        'acasa-comenzi-filtre' => ['ce' => 'adaugat', 'cale' => '^/admin$', 'rol' => 'adm',
            'rand' => '^link /admin/orders\?(status=pending|status=processing&livrare=fara_awb|payment_method=bank_transfer&payment_status=unpaid'
                . '|precomanda=asteptare|rest_incasat=1|erp=esuate)$',
            'motiv' => 'cardul „Comenzi de procesat”, butonul „Procesează comenzile noi” și rândurile din „De făcut”: lista comenzilor, filtrată'],
        'acasa-comanda' => ['ce' => 'adaugat', 'rand' => '^link /admin/orders\?q=\d+$', 'cale' => '^/admin$', 'rol' => 'adm',
            'motiv' => 'numărul fiecărei comenzi recente duce la lista comenzilor căutată după el'],
        'acasa-produse' => ['ce' => 'adaugat', 'rand' => '^link /admin/products$', 'cale' => '^/admin$', 'rol' => 'adm',
            'motiv' => 'numărul produselor din rândul „pe scurt” și „Toate produsele” de lângă stocul scăzut'],
        'acasa-recenzii' => ['ce' => 'adaugat', 'rand' => '^link /admin/products/reviews$', 'cale' => '^/admin$', 'rol' => 'adm',
            'motiv' => 'rândul „recenzii noi de aprobat” din „De făcut” (doar cu recenziile)'],
        'acasa-sanatate' => ['ce' => 'adaugat', 'rand' => '^link /admin/settings/(erp|shipping)$', 'cale' => '^/admin$', 'rol' => 'adm',
            'motiv' => 'rândul de sănătate: legătura cu ERP-ul (doar cu ERP) și contul FAN Courier (doar cu livrarea FAN)'],
        'acasa-celula-numar' => ['ce' => 'adaugat', 'rand' => '^celula \d+$', 'cale' => '^/admin$', 'rol' => 'adm',
            'motiv' => 'coloana „Comanda” a comenzilor recente (numărul comenzii)'],
        'acasa-celula-ora' => ['ce' => 'adaugat', 'rand' => '^celula ((azi|ieri)|\d\d\.\d\d), \d\d:\d\d$', 'cale' => '^/admin$', 'rol' => 'adm',
            'motiv' => 'coloana „Ora” a comenzilor recente'],
        'acasa-celula-total' => ['ce' => 'adaugat', 'rand' => '^celula \d{1,3}(\.\d{3})*,\d\d lei$', 'cale' => '^/admin$', 'rol' => 'adm',
            'motiv' => 'coloana „Total” a comenzilor recente'],
        'acasa-celula-plata' => ['ce' => 'adaugat', 'rand' => '^celula (Ramburs|Card|Card BT|Ordin de plată)$', 'cale' => '^/admin$', 'rol' => 'adm',
            'motiv' => 'coloana „Plată” a comenzilor recente'],
        'acasa-celula-stare' => ['ce' => 'adaugat', 'cale' => '^/admin$', 'rol' => 'adm',
            'rand' => '^celula (În așteptare|Plată în așteptare|În procesare|Finalizată|Anulată|Rambursată|Returnată|Eșuată|Trimisă|În așteptare|Netrimisă'
                . '|Anulare în curs|Retur în curs)$',
            'motiv' => 'coloanele „Status” și „ERP” (doar cu ERP) ale comenzilor recente'],
        'acasa-celula-client' => ['ce' => 'adaugat', 'rand' => "^celula (\\p{Lu}[\\p{L}'. -]*( \\d+)?|[\\w.+-]+@[\\w.-]+)( Client agresiv)?$", 'cale' => '^/admin$',
            'rol' => 'adm', 'motiv' => 'coloana „Client” a comenzilor recente (numele sau, fără nume, adresa de email)'],
    ],

    // WP-33: lista comenzilor pe componente: tab-urile de status, bara de filtre (în adresă, cu livrarea și ERP-ul), sortarea
    // din antetul tabelului, bara acțiunilor în masă (aceeași adresă, POST /admin/orders/bulk, aceleași câmpuri; acțiunea e
    // acum butonul apăsat, nu o listă), bifele rândurilor legate de formularul barei și panoul comenzii (sertarul).
    'WP-33' => [
        'masa-bife' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/orders/bulk input:checkbox order_ids\[\] = \d+$', 'cale' => '^/admin/orders(\?|$)',
            'motiv' => 'bifa fiecărui rând trimite id-ul comenzii direct în formularul barei (order_ids[], atributul form=); înainte un script '
                . 'copia bifele în câmpuri ascunse cu același nume, la trimitere'],
        'masa-actiune-lista' => ['ce' => 'scos', 'rand' => '^(camp POST /admin/orders/bulk select bulk_action|optiuni POST /admin/orders/bulk bulk_action: \|delete\|status\|awb\|shipping\|erp_retry)$',
            'cale' => '^/admin/orders(\?|$)', 'motiv' => 'lista „Acțiune în masă” + „Aplică pe selecție” devine câte un buton pe acțiune (rândul următor)'],
        'masa-butoane' => ['ce' => 'adaugat', 'rand' => '^buton POST /admin/orders/bulk bulk_action = (awb|status|erp_retry|shipping|delete) -> POST /admin/orders/bulk$',
            'cale' => '^/admin/orders(\?|$)', 'motiv' => 'butoanele barei acțiunilor în masă: aceleași valori ale lui bulk_action, aceeași adresă; '
                . '„Confirmă” și „Schimbă statusul” trimit amândouă bulk_action=status (Confirmă cu statusul „În procesare”)'],
        'masa-date' => ['ce' => 'adaugat', 'cale' => '^/admin/orders(\?|$)',
            'rand' => '^data (data-tasta-comenzi = [acp]|data-bulk-status = processing|data-adm-masa-tabel = comenzi-tabel|data-adm-confirmare = .+'
                . '|data-implicit-transport = )$',
            'motiv' => 'bara acțiunilor în masă: scurtăturile A/C/P, statusul pus de „Confirmă”, tabelul ei, întrebările dinaintea trimiterii '
                . '(aceleași texte ca vechile confirmări); butonul implicit ascuns al formularului („Corectează transportul”, primul, ca Enter '
                . 'în câmpul transportului să nu trimită altă acțiune)'],
        'filtre-camp-cautare' => ['ce' => 'adaugat', 'rand' => '^camp GET /admin/orders input:search q$', 'cale' => '^/admin/orders(\?|$)',
            'motiv' => 'căutarea din bara de filtre e un câmp de căutare (același nume q)'],
        'filtre-camp-text' => ['ce' => 'scos', 'rand' => '^camp GET /admin/orders input:text q$', 'cale' => '^/admin/orders(\?|$)',
            'motiv' => 'același câmp q, acum de tip search'],
        'filtre-status-sort' => ['ce' => 'scos', 'cale' => '^/admin/orders(\?|$)',
            'rand' => '^(camp GET /admin/orders select (status|sort)|optiuni GET /admin/orders status: \|pending\|pending_payment\|processing\|completed\|cancelled\|refunded\|failed\|returned'
                . '|optiuni GET /admin/orders sort: date\|status\|total)$',
            'motiv' => 'statusul se alege din tab-uri, sortarea din antetul coloanelor (aceiași parametri status, sort, dir în adresă)'],
        'filtre-noi' => ['ce' => 'adaugat', 'cale' => '^/admin/orders(\?|$)',
            'rand' => '^(camp GET /admin/orders select (livrare|erp)|optiuni GET /admin/orders livrare: \|fara_awb\|cu_awb\|fanbox|optiuni GET /admin/orders erp: \|trimise\|asteptare\|esuate)$',
            'motiv' => 'filtrele noi ale machetei: livrarea (doar cu livrarea FAN) și ERP-ul (doar cu ERP); citite de lista și de export'],
        'filtre-date' => ['ce' => 'adaugat', 'rand' => '^data (data-adm-tasta = /|data-adm-filtre-automat = )$', 'cale' => '^/admin/orders(\?|$)',
            'motiv' => 'bara de filtre: „/” mută focusul în căutare, listele se aplică imediat'],
        'tab-uri-stare' => ['ce' => 'adaugat', 'rand' => '^link /admin/orders\?(search=\d+(&status=[a-z_]+)?|status=[a-z_]+)$', 'cale' => '^/admin/orders(\?|$)',
            'motiv' => 'tab-urile de status (Toate, Noi, În procesare…), cu restul filtrelor păstrate'],
        'sortare-antet' => ['ce' => 'adaugat', 'rand' => '^link \?(search=\d+&)?sort=(date|total|status)&dir=(asc|desc)$', 'cale' => '^/admin/orders(\?|$)',
            'motiv' => 'sortarea din antetul coloanelor Data, Sumă, Status (componenta tabel)'],
        'sortare-veche' => ['ce' => 'scos', 'rand' => '^link /admin/orders\?(search=\d+&)?dir=(asc|desc)$', 'cale' => '^/admin/orders(\?|$)',
            'motiv' => 'butonul ↕️ al direcției sortării, înlocuit de antetul coloanelor'],
        'resetare' => ['ce' => 'scos', 'rand' => '^link /admin/orders$', 'cale' => '^/admin/orders\?search=',
            'motiv' => '„Reset” apare doar cu un filtru ales (componenta bara-filtre); pe lista căutată, tab-ul „Toate” păstrează căutarea'],
        'panou-comanda' => ['ce' => 'adaugat', 'rand' => '^data data-adm-panou = comanda-panou$', 'cale' => '^/admin/orders(\?|$)',
            'motiv' => 'ochiul fiecărui rând deschide comanda în panoul din dreapta (sertarul), cu același conținut ca vechea fereastră'],
    ],

    // WP-34: editorul produsului pe secțiuni. Doar așezarea: niciun nume, tip, valoare ascunsă sau opțiune nu se schimbă.
    'WP-34' => [
        'cuprins-linkuri' => ['ce' => 'adaugat', 'rand' => '^link #produs-(baza|pret|stoc|imagini|descriere|campuri|bbd|precomanda|afisare|avertisment|seo)$',
            'cale' => '^/admin/products$', 'motiv' => 'cuprinsul editorului (stânga): câte un link spre fiecare secțiune; Oferte BBD, Precomandă și '
                . 'Avertismentul doar cu pluginul lor'],
        'cuprins-date' => ['ce' => 'adaugat', 'rand' => '^data data-produs-sectiune = produs-(baza|pret|stoc|imagini|descriere|campuri|bbd|precomanda|afisare|avertisment|seo)$',
            'cale' => '^/admin/products$', 'motiv' => 'legătura dintre linkul cuprinsului și secțiunea lui (produs.js: derularea și secțiunea vizibilă)'],
        'cautare-tasta' => ['ce' => 'adaugat', 'rand' => '^data data-adm-tasta = /$', 'cale' => '^/admin/products$',
            'motiv' => '„/” mută focusul în căutarea listei de produse (filtre.js)'],
    ],

    // WP-35: restul paginilor pe componente și propunerile aprobate IA-01 … IA-10 (docs/ARHITECTURA-ADMIN.md). O pagină mutată
    // (unită cu alta sau devenită tab-ul alteia) are rândul „mutat” (contract_mutata: nimic din ce trimitea nu lipsește la noua
    // adresă). Tab-urile paginilor de setări sunt linkuri cu ?tab= (adresa ține tab-ul), iar părțile lor sunt deja în pagină
    // (taburi.js le arată pe rând), deci formularele rămân aceleași.
    'WP-35' => [
        // Meniul (IA-02, IA-05, IA-06, IA-10: doar etichetele, care nu intră în contract).
        'meniu-oferte-bbd' => ['ce' => 'adaugat', 'rand' => '^link /admin/products/oferte-bbd$',
            'motiv' => 'IA-05: intrarea nouă „Oferte BBD” din Produse (doar cu pluginul oferte_bbd și doar pentru cine are voie la produse)'],
        'meniu-sabloane-produse' => ['ce' => 'scos', 'rand' => '^link /admin/products/templates$',
            'motiv' => 'IA-02: „Câmpuri suplimentare” și „Template-uri produse” sunt o intrare, „Câmpuri și șabloane”; șabloanele sunt tab-ul ei'],
        'meniu-coduri-unice' => ['ce' => 'scos', 'rand' => '^link /admin/coupons/unique$',
            'motiv' => 'IA-06: „Cupoane unice” e tab-ul „Coduri unice” al paginii Cupoane, fără intrare proprie în meniu'],
        // Cupoane (IA-06) și Câmpuri și șabloane (IA-02): tab-urile paginii unite.
        'cupoane-tab' => ['ce' => 'adaugat', 'rand' => '^link /admin/coupons$', 'cale' => '^/admin/coupons',
            'motiv' => 'IA-06: tab-ul „Cupoane” al paginii unite (pe pagina codurilor unice și pe pagina cupoanelor)'],
        'campuri-tab' => ['ce' => 'adaugat', 'rand' => '^link /admin/products/fields$', 'cale' => '^/admin/products/fields$',
            'motiv' => 'IA-02: tab-ul „Câmpuri suplimentare” al paginii „Câmpuri și șabloane” (pe pagina șabloanelor ține locul vechiului buton „← Câmpuri suplimentare”)'],
        // Emailurile (IA-01): fiecare bucată își vede doar tab-urile ei.
        'emailuri-taburi-scoase' => ['ce' => 'scos', 'cale' => '^/admin/emails/newsletters\?tab=',
            'rand' => '^link /admin/emails/newsletters\?tab=(templates|campaigns|ecommerce|subscribers|optin|contact_forms|stats|history)$',
            'motiv' => 'IA-01: bara cu opt tab-uri amestecate se împarte: Newsletter (4 tab-uri), Emailuri de comandă (3), Mesaje de contact, Emailuri trimise și Statistici'],
        'emailuri-comanda-taburi' => ['ce' => 'adaugat', 'cale' => '^/admin/emails/(sender|test|newsletters\?tab=ecommerce)$',
            'rand' => '^link /admin/emails/(sender|test|newsletters\?tab=ecommerce)$',
            'motiv' => 'IA-01: tab-urile „Emailuri de comandă” (cu magazinul), „Setări trimitere”, „Trimite email test”, pe paginile lor'],
        // Clienți (IA-10, IA-07): lista și importul ca tab-uri (aceleași adrese ?panel=), punctele clientului în fișa lui.
        'clienti-taburi' => ['ce' => 'adaugat', 'rand' => '^link /admin/users\?panel=(list|import)$', 'cale' => '^/admin/users(\?|/\d+$|$)', 'rol' => 'adm',
            'motiv' => 'tab-urile „Toți clienții” și „Import clienți” sunt linkuri (?panel=, ca adresa la care ducea scriptul vechi)'],
        'clienti-taburi-vechi' => ['ce' => 'scos', 'cale' => '^/admin/users(\?|/\d+$|$)', 'rol' => 'adm',
            'rand' => '^data (data-admin-simple-tabs = |data-admin-simple-(tab|panel) = (list|import)|data-default-tab = (list|import))$',
            'motiv' => 'butoanele vechi ale celor două tab-uri și scriptul lor (care încărca aceeași adresă cu ?panel=)'],
        'fisa-puncte-celule' => ['ce' => 'adaugat', 'cale' => '^/admin/users/\d+$', 'rol' => 'adm',
            'rand' => '^celula ([+-]?\d+|-|\d{4}-\d\d-\d\d \d\d:\d\d:\d\d|[a-z_]+|Puncte pentru comanda \d+|Bonus demo acordat din admin)$',
            'motiv' => 'IA-07: istoricul punctelor clientului (data, tipul, punctele, soldul, comanda, adminul, detaliile), în fișa lui'],
        'fisa-puncte-ajustare' => ['ce' => 'adaugat', 'rand' => '^link /admin/users/points\?tab=clienti$', 'cale' => '^/admin/users(/\d+|/points)$', 'rol' => 'adm',
            'motiv' => 'IA-07: „Ajustează punctele” din fișa clientului și tab-ul „Puncte clienți” al paginii Fidelitate'],
        'fidelitate-taburi' => ['ce' => 'adaugat', 'cale' => '^/admin/users/points$', 'rol' => 'adm',
            'rand' => '^(link /admin/users/points\?tab=(program|promo|istoric|import)|data data-adm-tab(-panou)? = (program|promo|clienti|istoric|import)|data data-adm-taburi-panouri = )$',
            'motiv' => 'IA-07: tab-urile paginii Fidelitate (Program, Reguli promo, Puncte clienți, Toate tranzacțiile, Import), părți ale paginii'],
        'fidelitate-taburi-vechi' => ['ce' => 'scos', 'cale' => '^/admin/users/points$', 'rol' => 'adm',
            'rand' => '^data (data-loyalty-(tab|panel) = (settings|adjust|promo|history|claimed|unclaimed|import)|data-loyalty-tabs = |data-default-tab = settings)$',
            'motiv' => 'IA-07: cele șapte butoane vechi; adresele lor (?panel=claimed …) deschid tab-ul nou'],
        'fidelitate-istoric-client' => ['ce' => 'adaugat', 'rand' => '^(link /admin/users/\d+#client-puncte|celula Istoricul clientului)$', 'cale' => '^/admin/users/points$', 'rol' => 'adm',
            'motiv' => 'IA-07: butonul fiecărui client cu puncte duce la istoricul lui din fișa clientului (în locul ferestrei „Detalii”)'],
        'fidelitate-fereastra-veche' => ['ce' => 'scos', 'cale' => '^/admin/users/points$', 'rol' => 'adm',
            'rand' => "^(data data-loyalty-history-btn = |data data-user-id = \d+|data data-user-name = .+|celula (Detalii|Selectează un cont pentru a vedea istoricul\.))$",
            'motiv' => 'IA-07: fereastra „Detalii” cu istoricul unui client (încărcat din /admin/users/points/history, adresă care rămâne) iese de pe pagină'],
        // Restul paginilor: doar antetul, secțiunile și culorile; un singur link nou.
        'produs-nou-inapoi' => ['ce' => 'adaugat', 'rand' => '^link /admin/products$', 'cale' => '^/admin/products/new$',
            'motiv' => 'butonul „Înapoi la produse” din antetul paginii „Produs nou” (ca la celelalte pagini din butoane)'],
        // Setări magazin / site (IA-03) și Google (IA-04).
        'google-mutat' => ['ce' => 'adaugat', 'rand' => '^mutat 302 -> /admin/settings/store\?tab=google$', 'cale' => '^/admin/settings/google$', 'rol' => 'adm',
            'motiv' => 'IA-04: pagina Google e partea „Google” a tab-ului „SEO și Google” din Setări magazin / Setări site; adresa veche duce acolo'],
        'google-meniu' => ['ce' => 'scos', 'rand' => '^link /admin/settings/google$', 'rol' => 'adm',
            'motiv' => 'IA-04: intrarea „Google” din Setări iese din meniu (pagina e un tab al Setărilor magazin / site)'],
        'google-in-setari' => ['ce' => 'adaugat', 'cale' => '^/admin/settings/store$', 'rol' => 'adm',
            'rand' => '^(form POST /admin/settings/google|camp POST /admin/settings/google (input:checkbox google_(ads|analytics|tag_manager)_enabled = '
                . '|input:hidden code_fields_b64 = 1|input:text google_(ads_conversion_id|ads_conversion_label|analytics_id|site_verification|tag_manager_id)'
                . '|textarea google_(analytics_code|tag_manager_body_code|tag_manager_head_code)))$',
            'motiv' => 'IA-04: formularul paginii Google (aceeași adresă, aceleași câmpuri), în tab-ul „SEO și Google”'],
        'setari-taburi' => ['ce' => 'adaugat', 'cale' => '^/admin/settings/store$', 'rol' => 'adm',
            'rand' => '^(link /admin/settings/store\?tab=(general|magazin|seo|cookies|viteza|chat)|data data-adm-tab(-panou)? = (general|magazin|seo|cookies|viteza|chat)'
                . '|data data-adm-taburi-panouri = )$',
            'motiv' => 'IA-03: cele șase tab-uri (General, Magazin, SEO și Google, Cookie și popup, Viteză, Chat live), fiecare cu partea lui din pagină'],
        'setari-taburi-vechi' => ['ce' => 'scos', 'cale' => '^/admin/settings/store$', 'rol' => 'adm',
            'rand' => '^data (data-store-settings-(tab|panel) = (pages|sitemap|branding|seo|clarity|chat|maintenance|numerotare|tva|quantity|widgets|caching|popup|cookies)'
                . '|data-store-settings-tabs = |data-default-tab = pages)$',
            'motiv' => 'IA-03: cele 14 butoane de dinainte și părțile lor; adresele lor (?tab=tva …) deschid tab-ul nou la partea lor'],
        // Setări livrare (IA-08).
        'livrare-taburi' => ['ce' => 'adaugat', 'cale' => '^/admin/settings/shipping$', 'rol' => 'adm',
            'rand' => '^(link /admin/settings/shipping\?tab=(livrare|fan)|data data-adm-tab(-panou)? = (livrare|fan)|data data-adm-taburi-panouri = )$',
            'motiv' => 'IA-08: tab-urile „Livrare” și „Curier FAN”; contul FAN rămâne în formularul livrării (atributul form=)'],
        'livrare-taburi-vechi' => ['ce' => 'scos', 'cale' => '^/admin/settings/shipping$', 'rol' => 'adm',
            'rand' => '^data (data-shipping-settings-(tab|panel) = (fan-localities|fan-streets|fan-extra-km|fanbox|fan-api|delivery-settings)'
                . '|data-shipping-settings-tabs = |data-default-tab = fan-localities|data-shipping-go-tab = delivery-settings)$',
            'motiv' => 'IA-08: cele șase tab-uri de dinainte; adresele lor (?tab=fanbox …) deschid „Curier FAN” la partea lor'],
        // Setări plăți (IA-09).
        'plati-taburi' => ['ce' => 'adaugat', 'cale' => '^/admin/settings/payments', 'rol' => 'adm',
            'rand' => '^(link /admin/settings/payments\?tab=(op|euplatesc|stripe)|data data-adm-tab(-panou)? = (op|euplatesc|stripe)|data data-adm-taburi-panouri = )$',
            'motiv' => 'IA-09: câte un tab pe fiecare fel de plată (Ordin de plată, Card – EuPlătesc, Card – Stripe), părți ale aceluiași formular; BT rămâne ?tab=bt'],
        'plati-tab-vechi' => ['ce' => 'scos', 'rand' => '^link /admin/settings/payments$', 'cale' => '^/admin/settings/payments', 'rol' => 'adm',
            'motiv' => 'IA-09: tab-ul unic „EuPlătesc, Stripe, ordin de plată” devine cele trei tab-uri de mai sus'],
    ],

    // WP-36: căutarea în tot adminul (Ctrl+K) și navigarea „G, apoi litera”. Doar cadrul (views/admin/layout.php), deci pe
    // fiecare pagină a unui admin logat; paginile nu se schimbă. Căutarea doar citește (GET), iar literele doar deschid pagini.
    'WP-36' => [
        'cautare-link' => ['ce' => 'adaugat', 'rand' => '^link /admin/cauta$',
            'motiv' => 'căutarea din antet devine un link spre pagina rezultatelor (până acum un text „vine în curând”); cu JavaScript '
                . 'deschide fereastra căutării'],
        'cautare-link-js' => ['ce' => 'adaugat', 'rand' => '^data data-ax-cautare =\s*$',
            'motiv' => 'atributul după care cautare.js găsește căutarea din antet (clicul deschide fereastra)'],
        'cautare-formular' => ['ce' => 'adaugat', 'rand' => '^form GET /admin/cauta$',
            'motiv' => 'formularul ferestrei căutării: GET spre pagina rezultatelor (Enter fără rezultat ales, „Vezi toate rezultatele”)'],
        'cautare-camp' => ['ce' => 'adaugat', 'rand' => '^camp GET /admin/cauta input:search q$',
            'motiv' => 'câmpul ferestrei căutării'],
        'salt-litera' => ['ce' => 'adaugat', 'rand' => '^data data-ax-salt = [acplmtrs]$',
            'motiv' => 'litera fiecărui grup din meniu în lista de la „?” („G C” = Comenzi), doar grupurile pe care le vede adminul (licența, rolul)'],
        'salt-adresa' => ['ce' => 'adaugat', 'rand' => '^data data-ax-salt-adresa = /admin(/[a-z-]+){0,3}(\?tab=[a-z_]+)?$',
            'motiv' => 'prima pagină a grupului, pe care o deschide „G <literă>” (prima intrare din meniu la care are voie adminul)'],
    ],

    // WP-37 (SEO partea B, B1): panoul SEO comun (views/admin/componente/panou-seo.php) în editorul produsului, al paginii, al
    // articolului, la categoriile de produse și de blog, la mărci, și secțiunile noi „Lista tuturor produselor”, „Etichete”
    // (Categorii produse) și „Etichete blog” (Categorii blog). Câmpurile de până acum rămân (aceleași nume); se adaugă robots,
    // og:type și textul de deasupra listelor. Formularele noi postează la adrese care existau (brand-seo, cu „seo_tip”), în afară
    // de eticheta blogului (o adresă nouă a pluginului blog).
    'WP-37' => [
        'seo-panou' => ['ce' => 'adaugat', 'rand' => '^data data-adm-seo = (\{"tip":"[a-z_]+".*|#[0-9a-f]{16} \(\d+ octeți\))$',
            'cale' => '^/admin/(products|categories|pages/(new|\d+/edit)|blog/posts/editor\?.*|blog/categories)$',
            'motiv' => 'configurarea panoului SEO (tipul paginii, adresa ei, unde se cer verificările), citită de public/assets/js/admin/seo.js'],
        'seo-robots-og' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/(products|pages/save|blog/posts|categories/brand-seo) select seo_(robots|og_type)$',
            'motiv' => 'robots („În Google”) și tipul la distribuire (og:type) ale paginii, în panoul SEO (seo_pages.robots, og_type)'],
        'seo-robots-categorii' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/(blog/)?categories/\d+/update select seo_robots$',
            'motiv' => 'robots al categoriei de produse sau de blog, în panoul SEO al rândului ei'],
        'seo-optiuni' => ['ce' => 'adaugat',
            'rand' => '^optiuni POST /admin/(products|pages/save|blog/posts|categories/brand-seo|(blog/)?categories/\d+/update|blog/categories/eticheta-seo) '
                . 'seo_(robots: \|noindex,follow\|noindex,nofollow|og_type: \|website\|article\|product)$',
            'motiv' => 'valorile robots (gol = în Google, ca până acum) și og:type (gol = website) — App\Support\Seo::ROBOTS, OG_TIPURI'],
        'seo-intro-categorie' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/categories/\d+/update textarea intro_html$', 'cale' => '^/admin/categories$',
            'motiv' => 'textul de deasupra listei categoriei (product_categories.intro_html, migrarea catalog/0042)'],
        'seo-intro' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/(categories/brand-seo|blog/categories/(\d+/update|eticheta-seo)) textarea seo_intro_html$',
            'motiv' => 'textul de deasupra listei mărcii, etichetei, listei de produse, categoriei și etichetei de blog (seo_pages.intro_html)'],
        'seo-blog-categorii' => ['ce' => 'adaugat',
            'rand' => '^camp POST /admin/blog/categories/(\d+/update|eticheta-seo) (input:text seo_title|textarea seo_description|select seo_robots)$',
            'cale' => '^/admin/blog/categories$', 'motiv' => 'SEO-ul categoriilor și etichetelor de blog (seo_pages, „blog_category”, „blog_tag”)'],
        'seo-formulare' => ['ce' => 'adaugat', 'rand' => '^form POST /admin/(categories/brand-seo|blog/categories/eticheta-seo)$',
            'cale' => '^/admin/(blog/)?categories$',
            'motiv' => 'un formular pe fiecare etichetă și pe lista produselor (la adresa SEO-ului mărcilor) și pe fiecare etichetă de blog (adresă nouă)'],
        'seo-liste-campuri' => ['ce' => 'adaugat', 'cale' => '^/admin/categories$',
            'rand' => '^camp POST /admin/categories/brand-seo (input:hidden seo_tip = (tag|listing_default)|input:hidden tag_slug = [a-z0-9-]+|input:text seo_title'
                . '|textarea seo_description)$',
            'motiv' => 'ce salvează formularul mărcilor pentru o etichetă (seo_tip=tag, tag_slug) și pentru lista produselor (seo_tip=listing_default)'],
        'seo-eticheta-blog-id' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/blog/categories/eticheta-seo input:hidden tag_id = \d+$',
            'cale' => '^/admin/blog/categories$', 'motiv' => 'eticheta de blog a cărei SEO se salvează'],
        'seo-etichete-linkuri' => ['ce' => 'adaugat', 'rand' => '^link /(blog/)?eticheta/[a-z0-9-]+$', 'cale' => '^/admin/(blog/)?categories$',
            'motiv' => 'pagina publică a fiecărei etichete, în tabelul etichetelor'],
        'seo-etichete-celule' => ['ce' => 'adaugat', 'cale' => '^/admin/(blog/)?categories$',
            'rand' => '^celula (/(blog/)?eticheta/[a-z0-9-]+|\d+|demo|precomanda|reducere|Ceaiuri demo|Sfaturi demo)$',
            'motiv' => 'tabelul etichetelor: numele (datele demo), pagina, numărul produselor sau articolelor'],
        'seo-celule-panou' => ['ce' => 'adaugat', 'rand' => '^celula #[0-9a-f]{16} \(\d+ octeți\)$', 'cale' => '^/admin/(blog/)?categories$',
            'motiv' => 'celula cu numele categoriei, mărcii sau etichetei conține acum și panoul SEO pliat (previzualizarea, etichetele câmpurilor)'],
        'seo-celule-vechi' => ['ce' => 'scos', 'rand' => '^celula (SEO Google Titlu Google Descriere Google|Titlu Google Descriere Google Salvează)$',
            'cale' => '^/admin/categories$', 'motiv' => 'aceleași celule, cu textele panoului SEO (rândul de mai sus)'],
        'seo-date-vechi' => ['ce' => 'scos', 'rand' => '^data data-seo-((count|google) =\s*|limit = (60|155))$', 'cale' => '^/admin/categories$',
            'motiv' => 'numărătoarea veche de lângă câmpurile SEO ale categoriilor și mărcilor, înlocuită de panoul SEO (seo.js)'],
    ],

    // WP-38 (SEO partea B, B2): intrarea nouă „Redirecționări și 404” din Setări (doar administratorul general). Paginile ei
    // (lista, jurnalul 404) sunt noi, deci nu sunt în contractul etichetei: le plimbă G-tastatura, iar ce trimit le verifică
    // tools/dev/test-seo.php E2. Ștergerile (produs, categorie, pagină, articol) postează exact ca înainte; propunerea de după
    // ele apare doar în pagina următoare și postează la adresa nouă a managerului.
    'WP-38' => [
        'meniu-redirectionari' => ['ce' => 'adaugat', 'rand' => '^link /admin/seo/redirectionari$', 'rol' => 'adm',
            'motiv' => 'intrarea „Redirecționări și 404” din Setări (harta adreselor vechi și jurnalul 404)'],
        // Revizuirea WP-37/38: formularele SEO ale mărcii, etichetei, listei produselor și etichetei blogului cer jetonul formularului.
        'seo-formulare-csrf' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/(categories/brand-seo|blog/categories/eticheta-seo) input:hidden _csrf = <TOKEN>$',
            'motiv' => 'jetonul formularului (_csrf) pe formularele SEO ale mărcii, etichetei, listei produselor și etichetei blogului (revizuirea WP-37/38)'],
    ],
    // WP-39 (SEO partea B, B3/B4): codul EAN al produsului (catalog/0048) în editorul produsului; „Livrare și retur în Google” în
    // Setări magazin → SEO Google (un formular nou, cu jetonul lui, la aceeași adresă, acțiunea save_livrare_retur_google). Doar
    // cu pluginul magazinului (secțiunea) și al catalogului (editorul). tools/dev/test-seo.php E3.
    'WP-39' => [
        'produs-ean' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/products input:text ean$',
            'motiv' => 'câmpul „Cod EAN (GTIN)” al produsului (gtin13 în datele structurate, g:gtin în fluxul Merchant)'],
        'livrare-retur-campuri' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/settings/store (input:hidden action = save_livrare_retur_google'
            . '|input:hidden _csrf = <TOKEN>|select seo_(livrare_retur|retur_taxe)|input:text seo_(retur_pagina|livrare_serviciu)'
            . '|input:number seo_(retur_zile|livrare_(pregatire|transport)_(min|max)))$', 'cale' => '^/admin/settings/store',
            'motiv' => 'câmpurile livrării și returului pentru Google (peste cele din pachetul site-ului; goale = ca în pachet)'],
        'livrare-retur-optiuni' => ['ce' => 'adaugat', 'rand' => '^optiuni POST /admin/settings/store seo_(livrare_retur: \|1\|0|retur_taxe: \|client\|gratuit)$',
            'cale' => '^/admin/settings/store', 'motiv' => 'opțiunile celor două liste (implicit „ca în pachet”)'],
    ],
    // WP-40 (SEO partea B, B8/B9): raportul „Sursa comenzilor” din Rapoarte (pagină nouă, doar cu pluginul magazinului; o plimbă
    // G-tastatura, iar datele lui le verifică tools/dev/test-seo.php E4) și comutatorul fluxului Google Merchant din Setări
    // magazin → SEO Google (un formular nou, cu jetonul lui, la aceeași adresă, acțiunea save_flux_merchant).
    'WP-40' => [
        'meniu-sursa-comenzilor' => ['ce' => 'adaugat', 'rand' => '^link /admin/orders/sursa-comenzilor$',
            'motiv' => 'intrarea „Sursa comenzilor” din Rapoarte (de unde au venit comenzile: Google, reclame, email, alt site, direct)'],
        'flux-merchant-campuri' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/settings/store (input:hidden action = save_flux_merchant'
            . '|input:hidden _csrf = <TOKEN>|input:checkbox merchant_feed = 1)$', 'cale' => '^/admin/settings/store',
            'motiv' => 'comutatorul fluxului Google Merchant (setarea merchant_feed; oprit, /feed/google-merchant.xml răspunde 404)'],
        'flux-merchant-link' => ['ce' => 'adaugat', 'rand' => '^link /feed/google-merchant\\.xml$', 'cale' => '^/admin/settings/store',
            'motiv' => 'adresa fluxului, de dat în Google Merchant Center'],
    ],
    // Portul Bioscem 807058e, fe122fd (4 nov): ridicarea personală de la sediu, a pluginului livrare_fan (docs/PLUGINURI.md).
    // Oprită implicit: în admin apar doar cele trei câmpuri noi din Setări livrare și șablonul de email „Comandă gata de
    // ridicare” (în lista emailurilor de comandă și printre șabloanele trimise de test). Butonul „Gata de ridicare”, eticheta
    // „fără AWB” și a treia destinație din fereastra comenzii apar doar pe o comandă cu ridicare sau cu opțiunea pornită,
    // deci pe datele demo nu (le verifică tools/dev/test-pluginuri.php, D).
    'port-ridicare' => [
        'ridicare-setari' => ['ce' => 'adaugat', 'cale' => '^/admin/settings/shipping$',
            'rand' => '^camp POST /admin/settings/shipping (input:checkbox shipping_pickup_enabled = 1|input:text shipping_pickup_address'
                . '|textarea shipping_pickup_program)$',
            'motiv' => 'Setări livrare → „Ridicare personală de la sediu”: bifa (implicit oprită), adresa sediului (fără ea opțiunea nu apare) '
                . 'și programul (shipping_pickup_enabled, shipping_pickup_address, shipping_pickup_program)'],
        'ridicare-sablon' => ['ce' => 'adaugat', 'rand' => '^link /admin/emails/builder\\?type=ecommerce&ref=pickup_ready$',
            'cale' => '^/admin/emails/newsletters\\?tab=ecommerce$',
            'motiv' => 'șablonul „Comandă gata de ridicare” (pickup_ready) în lista emailurilor de comandă, cu linkul spre builder (doar cu livrarea FAN)'],
        'ridicare-test-nou' => ['ce' => 'adaugat', 'cale' => '^/admin/emails/test$',
            'rand' => '^optiuni POST /admin/emails/test template_type: \\|new_order\\|new_order_op\\|processing\\|shipped\\|delivered\\|cancelled'
                . '\\|pickup_ready\\|account_created\\|abandoned_cart$',
            'motiv' => 'Email-uri → Test: șablonul „Comandă gata de ridicare” se poate trimite de test (doar cu livrarea FAN)'],
        'ridicare-test-vechi' => ['ce' => 'scos', 'cale' => '^/admin/emails/test$',
            'rand' => '^optiuni POST /admin/emails/test template_type: \\|new_order\\|new_order_op\\|processing\\|shipped\\|delivered\\|cancelled'
                . '\\|account_created\\|abandoned_cart$',
            'motiv' => 'aceeași listă de șabloane, de dinainte, fără pickup_ready (rândul de mai sus)'],
    ],
    // WP-R din 8 nov 2026 (Bioscem 739f58c..c47f270): formularul plății de test BT (datele clientului și suma, 5afe196), bifa
    // „Gata de ridicare” singur la aprobarea din ERP (81766bc; doar cu erp), butonul „Ia stocul acum din ERP” din editorul
    // produsului (6476108; jetonul lui, ca atribut) și rezumatul plăților BT din datele fiecărei comenzi (72d7a83: codul brut al
    // băncii, „cod_banca” și „descriere_banca”, chei noi în JSON-ul din data-order, deci altă amprentă pe fiecare comandă).
    'port-wpr-8nov' => [
        'bt-test-formular' => ['ce' => 'adaugat', 'cale' => '^/admin/settings/payments\?tab=bt$',
            'rand' => '^camp POST /admin/settings/payments/bt/test-payment input:(text|email) test_(nume|email|telefon|oras|adresa|suma)$',
            'motiv' => 'Setări plăți → Banca Transilvania → „Plată de test”: datele clientului plătitor (trimise în orderBundle) și suma, 1–99 lei '
                . '(Bioscem 5afe196)'],
        'ridicare-anunt-automat' => ['ce' => 'adaugat', 'cale' => '^/admin/settings/shipping$',
            'rand' => '^camp POST /admin/settings/shipping input:checkbox shipping_pickup_auto_ready = 1$',
            'motiv' => 'Setări livrare → „Trimite automat emailul «Gata de ridicare» când comanda e aprobată în ERP” (shipping_pickup_auto_ready, '
                . 'Bioscem 81766bc; doar cu pluginul erp)'],
        'stoc-erp-buton' => ['ce' => 'adaugat', 'cale' => '^/admin/products$', 'rand' => '^data data-csrf = <TOKEN>$',
            'motiv' => 'editorul produsului: butonul „↻ Ia stocul acum din ERP” cu jetonul formularului (Bioscem 6476108; vizibil doar lângă un stoc '
                . 'venit din ERP)'],
        'comanda-rezumat-bt-nou' => ['ce' => 'adaugat', 'cale' => '^/admin/orders(\?|$)', 'rand' => '^data data-order = #[0-9a-f]{16} \(\d+ octeți\)$',
            'motiv' => 'datele comenzii (data-order) au în rezumatul plăților BT și codul brut al băncii (cod_banca, descriere_banca; Bioscem 72d7a83): '
                . 'altă amprentă a JSON-ului pe fiecare comandă'],
        'comanda-rezumat-bt-vechi' => ['ce' => 'scos', 'cale' => '^/admin/orders(\?|$)', 'rand' => '^data data-order = #[0-9a-f]{16} \(\d+ octeți\)$',
            'motiv' => 'amprenta de dinainte a aceluiași JSON (rândul de mai sus)'],
    ],
    // Portul Biovitality 0e54737 (5 nov): bifa „Cere confirmarea adresei de email” în Conturi clienți, a pluginului
    // conturi_clienti, pe setarea customer_email_confirmation_required (WP-25; nebifată implicit, Biovitality înghețat 1).
    'port-confirmare-email' => [
        'confirmare-email-setare' => ['ce' => 'adaugat', 'cale' => '^/admin/users/settings$',
            'rand' => '^(form POST /admin/users/settings|camp POST /admin/users/settings (input:hidden action = save_email_confirmation'
                . '|input:checkbox email_confirmation_required = 1))$',
            'motiv' => 'Conturi clienți → „Confirmare email la înregistrare”: formularul cu bifa „Cere confirmarea adresei de email” '
                . '(customer_email_confirmation_required), ca în Utilizatori → Setări al Biovitality'],
    ],
    // Pluginul pachete_produse. Din 2 dec 2026 conținutul unui pachet se editează doar în Produse → „Pachete produse” (pagini noi,
    // fără contract la etichetă: le plimbă G-tastatura, iar ce trimit le verifică tools/dev/test-pachete-admin.php), deci editorul
    // produsului nu mai trimite `bundle_items_json` (câmpul ascuns din 5 nov, „pachet-continut”, a plecat: nu mai e de declarat).
    // Doar cu pluginul pe site (licența „toate” aici; Biovitality); cu licența Bioscem nimic din toate acestea.
    'pachete_produse' => [
        'meniu-pachete' => ['ce' => 'adaugat', 'rand' => '^link /admin/products/pachete$', 'licenta' => 'toate', 'rol' => ['adm', 'magazin'],
            'motiv' => 'intrarea nouă „Pachete produse” din Produse (lista pachetelor; doar cu pluginul pachete_produse, pentru cine are '
                . 'voie la produse) și, în editorul produsului, linkul „Transformă în pachet” (adresa lui completă o pune scriptul)'],
    ],
    // Pluginul campanii (5 nov 2026, pentru Biovitality): intrarea nouă „Campanii pe site” din Marketing, doar cu pluginul pornit
    // (licența „toate”; nu e în nicio licență de dezvoltare a unui site) și doar pentru administratorul general. Paginile lui sunt
    // noi, deci nu sunt în contractul etichetei: le plimbă G-tastatura, iar ce trimit le verifică tools/dev/test-campanii.php (B).
    'campanii' => [
        'meniu-campanii' => ['ce' => 'adaugat', 'rand' => '^link /admin/campanii$', 'licenta' => 'toate', 'rol' => 'adm',
            'motiv' => 'intrarea „Campanii pe site” din Marketing (pagina campaniei la intrare, insigna produselor, bannerul de sus)'],
    ],
    // Pluginul cadouri_checkout (2 dec 2026): intrarea nouă „Cadouri” din Marketing, doar cu pluginul pornit (licența „toate”; nu e
    // în nicio licență de dezvoltare a unui site) și doar pentru administratorul general. Paginile lui sunt noi, deci nu sunt în
    // contractul etichetei: le plimbă G-tastatura, iar ce trimit le verifică tools/dev/test-cadouri.php.
    'cadouri_checkout' => [
        'meniu-cadouri' => ['ce' => 'adaugat', 'rand' => '^link /admin/cadouri$', 'licenta' => 'toate', 'rol' => 'adm',
            'motiv' => 'intrarea „Cadouri” din Marketing (cadourile alese de client în coș și în checkout)'],
    ],
    // Pluginul sertar_oferte (2 dec 2026, gratuit): intrarea nouă „Sertar oferte” din Produse (pagina lui e nouă, fără contract la
    // etichetă: o plimbă G-tastatura, iar ce trimite verifică tools/dev/test-sertar-oferte.php), doar cu pluginul pornit (licența
    // „toate”; nu e în nicio licență de dezvoltare a unui site), pentru cine are voie la produse. Cu el pornit, setările lui câștigă:
    // în Setări magazin, caseta „Sertar lateral „Oferte”” pierde formularul cu bifa veche (store_bbd_sidebar_enabled, ignorată) și
    // arată o notă cu linkul spre pagina pluginului.
    'sertar_oferte' => [
        'meniu-sertar' => ['ce' => 'adaugat', 'rand' => '^link /admin/products/sertar-oferte$', 'licenta' => 'toate', 'rol' => ['adm', 'magazin'],
            'motiv' => 'intrarea „Sertar oferte” din Produse (setările sertarului lateral; în Setări magazin, linkul din nota casetei)'],
        'setari-nota' => ['ce' => 'adaugat', 'cale' => '^/admin/settings/store$', 'rand' => '^data data-sertar-oferte-nota = $', 'licenta' => 'toate',
            'rol' => 'adm', 'motiv' => 'nota din caseta „Sertar lateral „Oferte”” (sertarul se setează din Produse → Sertar oferte)'],
        'setari-bifa-veche' => ['ce' => 'scos', 'cale' => '^/admin/settings/store$', 'licenta' => 'toate', 'rol' => 'adm',
            'rand' => '^(form POST /admin/settings/store|camp POST /admin/settings/store (input:checkbox store_bbd_sidebar_enabled = 1'
                . '|input:hidden action = save_bbd_sidebar))$',
            'motiv' => 'formularul cu bifa „Afișează sertarul „Oferte” pe site”: cu pluginul sertar_oferte pornit, bifa nu mai contează'],
    ],
    // Pluginul automatizari (26 nov 2026): intrarea nouă „Automatizări newsletter” din Marketing, doar cu pluginul pornit (licența
    // „toate”; nu e în nicio licență de dezvoltare a unui site), pentru administratorul general și „Administrator emailuri”
    // (Auth::canAccessPath). Paginile lui sunt noi: ce trimit le verifică tools/dev/test-automatizari.php (G).
    'automatizari' => [
        'meniu-automatizari' => ['ce' => 'adaugat', 'rand' => '^link /admin/automatizari$', 'licenta' => 'toate', 'rol' => ['adm', 'emailuri'],
            'motiv' => 'intrarea „Automatizări newsletter” din Marketing (fluxurile automate: lista, editorul, șabloanele)'],
    ],
    // Pluginul fisiere_cloud (din Biovitality): intrările bunny.net din Conținut (fișierele, pentru rolurile care au dreptul, ca în codul
    // Biovitality) și din Setări (doar administratorul general), butonul „Fișiere bunny.net” din Galerie și rolul „Cloud user” din
    // Administratori. Doar cu pluginul pe site (licența „toate” aici; Biovitality); cu licențele Bioscem și grafoanaytis lipsesc. Paginile
    // lui sunt noi, deci nu sunt în contractul etichetei: le plimbă G-tastatura, iar ce trimit le verifică tools/dev/test-fisiere-cloud.php.
    'fisiere_cloud' => [
        'meniu-bunny' => ['ce' => 'adaugat', 'rand' => '^link /admin/bunny$', 'licenta' => 'toate', 'rol' => ['adm', 'magazin', 'blog', 'emailuri'],
            'motiv' => 'intrarea „bunny.net” din Conținut (și butonul „Fișiere bunny.net” din Galerie): fișierele zonei bunny.net'],
        'meniu-setari-bunny' => ['ce' => 'adaugat', 'rand' => '^link /admin/settings/bunny$', 'licenta' => 'toate', 'rol' => 'adm',
            'motiv' => 'intrarea „bunny.net” din Setări: legătura cu zona de storage'],
        'rol-cloud' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/settings/admins input:checkbox roles\[\] = utilizator_cloud$',
            'cale' => '^/admin/settings/admins$', 'licenta' => 'toate', 'rol' => 'adm',
            'motiv' => 'rolul „Cloud user” (doar fișierele din bunny.net), oferit la adăugarea și la editarea fiecărui administrator'],
        'rol-cloud-celula-veche' => ['ce' => 'scos', 'rand' => '^celula Administrator General Administrator magazin Administrator Blog Administrator email-uri '
            . 'Salvează roluri$', 'cale' => '^/admin/settings/admins$', 'licenta' => 'toate', 'rol' => 'adm',
            'motiv' => 'celula rolurilor unui administrator are în plus „Cloud user” (rândul de mai jos)'],
        'rol-cloud-celula' => ['ce' => 'adaugat', 'rand' => '^celula Administrator General Administrator magazin Administrator Blog Administrator email-uri '
            . 'Cloud user Salvează roluri$', 'cale' => '^/admin/settings/admins$', 'licenta' => 'toate', 'rol' => 'adm',
            'motiv' => 'celula rolurilor unui administrator, cu „Cloud user”'],
    ],
    // Pluginul concurenta (din Biovitality): intrarea „Analiza competiție” din Produse, pentru administratorul general și „Administrator
    // magazin” (ca în codul Biovitality). Doar cu pluginul pe site (licența „toate” aici; Biovitality). Pagina lui e nouă: ce trimite o
    // verifică tools/dev/test-concurenta.php.
    'concurenta' => [
        'meniu-concurenta' => ['ce' => 'adaugat', 'rand' => '^link /admin/competition$', 'licenta' => 'toate', 'rol' => ['adm', 'magazin'],
            'motiv' => 'intrarea „Analiza competiție” din Produse (prețurile concurenților, produs cu produs)'],
    ],
    // Pluginul statistici (8 nov 2026, pentru Biovitality): intrarea „Statistici” din Rapoarte, pentru administratorul general,
    // „Administrator magazin” și „Administrator emailuri” (Auth::canAccessPath). Doar cu pluginul pe site (licența „toate”; nu e în
    // nicio licență de dezvoltare a unui site). Paginile lui sunt noi: ce trimit le verifică tools/dev/test-statistici.php (C).
    'statistici' => [
        'meniu-statistici' => ['ce' => 'adaugat', 'rand' => '^link /admin/statistici$', 'licenta' => 'toate', 'rol' => ['adm', 'magazin', 'emailuri'],
            'motiv' => 'intrarea „Statistici” din Rapoarte (vizite, surse, pagini, produse, căutări, comenzi și venituri pe sursă)'],
    ],
    // Pluginurile donatii și membri (9 nov 2026, din vertij-tinitus.ro 0fc2b2c..9ab7999): intrările lor din meniu (Donații și
    // Setări donații; Profesii, Cereri de verificare, Setări conturi), pentru administratorul general, doar cu pluginurile pe site
    // (licența „toate”; nu sunt în licențele de dezvoltare Bioscem și grafoanaytis). Paginile lor sunt noi: ce trimit le verifică
    // tools/dev/test-donatii-membri.php, față de codul vertij, răspuns cu răspuns.
    'donatii' => [
        'meniu-donatii' => ['ce' => 'adaugat', 'rand' => '^link /admin/donations$', 'licenta' => 'toate', 'rol' => 'adm',
            'motiv' => 'intrarea „Donații” (lista donațiilor unice și lunare, ca în vertij)'],
        'meniu-setari-donatii' => ['ce' => 'adaugat', 'rand' => '^link /admin/settings/donations$', 'licenta' => 'toate', 'rol' => 'adm',
            'motiv' => 'intrarea „Setări donații” (fereastra fundației, sumele, modul Exemplu)'],
    ],
    'membri' => [
        'meniu-profesii' => ['ce' => 'adaugat', 'rand' => '^link /admin/accounts/professions$', 'licenta' => 'toate', 'rol' => 'adm',
            'motiv' => 'intrarea „Profesii” (profesiile conturilor profesionale și câmpurile lor)'],
        'meniu-cereri' => ['ce' => 'adaugat', 'rand' => '^link /admin/accounts/verifications$', 'licenta' => 'toate', 'rol' => 'adm',
            'motiv' => 'intrarea „Cereri de verificare” (cererile conturilor profesionale, cu ultima plată a activării)'],
        'meniu-setari-conturi' => ['ce' => 'adaugat', 'rand' => '^link /admin/accounts/settings$', 'licenta' => 'toate', 'rol' => 'adm',
            'motiv' => 'intrarea „Setări conturi” (categoriile membrilor, prețul și durata activării, textele notei)'],
        'utilizatori-coloane' => ['ce' => 'adaugat', 'rand' => '^celula —$', 'cale' => '^/admin/users(\\?panel=import|/1)?$', 'licenta' => 'toate',
            'rol' => 'adm', 'motiv' => 'coloanele pluginului în lista utilizatorilor (agățarea admin.utilizatori.coloane: profesia, starea '
                . 'contului, activ până la, codul de membru, ultima plată a activării; „—” la un client fără cont profesional)'],
        'editor-pagina-bifa' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/pages/save input:(hidden requires_active_account_present = 1'
            . '|checkbox requires_active_account = 1)$', 'licenta' => 'toate', 'rol' => 'adm',
            'motiv' => 'bifa „Doar pentru conturi active” din editorul paginii (agățarea editor.pagina.campuri, ca în vertij)'],
        'editor-articol-bifa' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/blog/posts input:(hidden requires_active_account_present = 1'
            . '|checkbox requires_active_account = )$', 'licenta' => 'toate', 'rol' => ['adm', 'blog', 'emailuri'],
            'motiv' => 'bifa „Doar pentru conturi active” din editorul articolului (agățarea editor.articol.campuri; fără value, ca în vertij)'],
    ],
    // Bannerul de cookie-uri pe categorii (26 nov 2026; docs/PLUGINURI.md, „Bannerul de cookie-uri”): în Setări → Cookie și popup,
    // culoarea celor două butoane mari (cu bifa „culoarea principală a site-ului”) și formularul „Generează pagina Politica de
    // cookie-uri” (aceeași adresă ca restul paginii). Ce trimit le verifică tools/dev/test-banner-cookie.php (B15, B16, B19).
    'cookie-banner-v2' => [
        'culoare-butoane' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/settings/store input:color cookie_banner_culoare$',
            'cale' => '^/admin/settings/store$', 'rol' => 'adm', 'motiv' => 'culoarea butoanelor „Accept toate” și „Refuz” (cookie_banner_culoare)'],
        'culoare-tema' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/settings/store input:checkbox cookie_banner_culoare_tema = 1$',
            'cale' => '^/admin/settings/store$', 'rol' => 'adm', 'motiv' => 'bifa „Culoarea principală a site-ului” (golește cookie_banner_culoare)'],
        'politica-generare' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/settings/store input:hidden action = genereaza_politica_cookie$',
            'cale' => '^/admin/settings/store$', 'rol' => 'adm', 'motiv' => 'acțiunea butonului „Generează pagina Politica de cookie-uri”'],
    ],
    // Builderul newsletterului, varianta „C – clasic, curățat” (26 nov 2026; docs/PLUGINURI.md, „Newsletter”): pagina e refăcută,
    // dar trimite aceeași cerere ca înainte (formularul #eb-form, aceleași câmpuri, aceeași adresă; salvarea automată e același POST
    // cu ajax=1). Se schimbă atributele data-* (și cele din șabloanele JavaScript ale pânzei și ale panoului, pe care contractul le
    // citește din script) și linkurile desenate cu href="#" pe pânză. Plus caseta „Datele firmei” din Setări site → General
    // (subsolul newsletterelor). Ce trimit le verifică tools/dev/test-newsletter.php (H, G).
    'builder-c' => [
        'builder-c-date-noi' => ['ce' => 'adaugat', 'cale' => '^/admin/emails/builder', 'rol' => ['adm', 'emailuri'],
            'rand' => '^data (data\\-act \\= dup|data\\-act \\= jos|data\\-act \\= sterge|data\\-act \\= sus|data\\-act \\= trage|data\\-adauga\\-cat \\=|data\\-adauga\\-link \\=|data\\-adau'
            . 'ga\\-prod \\= \\$\\{p\\.id\\}|data\\-alege\\-fisier \\=|data\\-alege\\-galerie \\= \\$\\{k\\}|data\\-alege\\-galerie \\= bg_image|data\\-alege\\-sub \\= \\$\\{ci\\}\\.\\$\\{cbi\\'
            . '}|data\\-arata \\= \\$\\{k\\}|data\\-arata \\= _o|data\\-arata \\= _v|data\\-block\\-type \\= coupon|data\\-block\\-type \\= logo|data\\-block\\-type \\= menu|data\\-blo'
            . 'ck\\-type \\= products|data\\-cat\\-noua \\=|data\\-cauta \\= 2 coloane sectiune 50|data\\-cauta \\= 3 coloane sectiune 33|data\\-cauta \\= buton link apasa|data'
            . '\\-cauta \\= citat parere client|data\\-cauta \\= cod reducere cupon voucher discount|data\\-cauta \\= coloane 30 \\/ 70 sectiune|data\\-cauta \\= coloane 40 \\'
            . '/ 60 sectiune|data\\-cauta \\= coloane 60 \\/ 40 sectiune|data\\-cauta \\= coloane 70 \\/ 30 sectiune|data\\-cauta \\= imagine poza foto banner|data\\-cauta \\='
            . ' logo sigla antet|data\\-cauta \\= meniu categorii linkuri navigare|data\\-cauta \\= produse produs recomandate vandute noi reduse ultima comanda client|data\\-cauta \\= separato'
            . 'r linie|data\\-cauta \\= social media facebook instagram retele|data\\-cauta \\= spațiu gol distanta|data\\-cauta \\= text paragraf scris|data\\-cauta \\= ti'
            . 'tlu header antet titlul|data\\-cauta \\= video tiktok youtube vimeo|data\\-cauta\\-produs \\=|data\\-cmd \\= bold|data\\-cmd \\= italic|data\\-cmd \\= link|data\\'
            . '-cmd \\= removeFormat|data\\-cmd \\= underline|data\\-col\\-adauga \\= \\$\\{ci\\}|data\\-col\\-i \\= \\$\\{cale\\}|data\\-col\\-tip \\= \\$\\{ci\\}|data\\-culoare \\= \\$\\{c'
            . '\\}|data\\-culori \\= \\$\\{k\\}|data\\-dir \\= \\-1|data\\-dir \\= 1|data\\-drop\\-poza \\= \\$\\{k\\}|data\\-grup \\= asezare|data\\-grup \\= continut|data\\-grup \\= maga'
            . 'zin|data\\-grup \\= mai\\-mult|data\\-ik \\= label|data\\-ik \\= url|data\\-inapoi\\-sectiune \\=|data\\-item \\= \\$\\{j\\}|data\\-item\\-mut \\= \\$\\{j\\}|data\\-item\\-s'
            . 'terge \\= \\$\\{j\\}|data\\-k \\= \\$\\{k\\}|data\\-k \\= bg_size|data\\-k \\= categorie_id|data\\-k \\= code|data\\-k \\= content|data\\-k \\= font_family|data\\-k \\= su'
            . 'rsa|data\\-k\\-culoare \\= \\$\\{k\\}|data\\-kc \\= \\$\\{k\\}|data\\-logo\\-site \\=|data\\-pad \\= o|data\\-pad \\= v|data\\-prod\\-mut \\= \\$\\{j\\}|data\\-prod\\-sterge \\='
            . ' \\$\\{j\\}|data\\-rezultate\\-produse \\=|data\\-seg \\= \\$\\{k\\}|data\\-sk \\= platform|data\\-sk \\= url|data\\-social \\= \\$\\{j\\}|data\\-social\\-adauga \\=|data\\-s'
            . 'ocial\\-sterge \\= \\$\\{j\\}|data\\-stare \\= salvat|data\\-sub \\= \\$\\{c\\}|data\\-tab \\= afisare|data\\-tab \\= aspect|data\\-tab \\= continut|data\\-unelte \\=|dat'
            . 'a\\-val \\= \\$\\{attr\\(val\\)\\}) ?$',
            'motiv' => 'atributele data-* ale builderului „C – clasic, curățat” (paleta, pânza, panoul Conținut / Aspect / Afișare, bara de text, încărcarea pozelor; multe în șabloanele JavaScript ale panoului)'],
        'builder-c-date-scoase' => ['ce' => 'scos', 'cale' => '^/admin/emails/builder', 'rol' => ['adm', 'emailuri'],
            'rand' => '^data (data\\-action \\= down|data\\-action \\= dup|data\\-action \\= remove|data\\-action \\= up|data\\-align\\-key \\= \\$\\{key\\}|data\\-block\\-i \\= \\$\\{blockIdx'
            . '\\}|data\\-cbi \\= \\$\\{cbi\\}|data\\-checkkey \\= hide_desktop|data\\-checkkey \\= hide_mobile|data\\-checkkey \\= hide_tablet|data\\-col \\= \\$\\{ci\\}|data\\-col\\-'
            . 'add \\= \\$\\{ci\\}|data\\-col\\-add\\-type \\= \\$\\{ci\\}|data\\-col\\-move \\= \\$\\{ci\\}\\-\\$\\{cbi\\}\\-down|data\\-col\\-move \\= \\$\\{ci\\}\\-\\$\\{cbi\\}\\-up|data\\-col\\-re'
            . 'move \\= \\$\\{ci\\}\\-\\$\\{cbi\\}|data\\-color\\-target \\= \\$\\{key\\}|data\\-drop\\-index \\= \\$\\{i\\+1\\}|data\\-drop\\-index \\= 0|data\\-index \\= \\$\\{i\\}|data\\-key \\'
            . '= \\$\\{key\\}|data\\-key \\= bg_size|data\\-key \\= border_radius|data\\-key \\= btn_pad_h|data\\-key \\= btn_pad_v|data\\-key \\= font_family|data\\-key \\= height'
            . '|data\\-key \\= padding_bottom|data\\-key \\= padding_left|data\\-key \\= padding_right|data\\-key \\= padding_top|data\\-key \\= width|data\\-link\\-index \\= \\$\\'
            . '{j\\}|data\\-rich\\-tag \\= b|data\\-rich\\-tag \\= i|data\\-rich\\-tag \\= s|data\\-rich\\-tag \\= u|data\\-social\\-add \\= \\$\\{blockIndex\\}|data\\-social\\-key \\= pl'
            . 'atform|data\\-social\\-key \\= url|data\\-social\\-remove \\= \\$\\{j\\}|data\\-subalign \\= \\$\\{cheie\\}|data\\-subbgcolor \\=|data\\-subbgnone \\=|data\\-subcheckkey'
            . ' \\= hide_desktop|data\\-subcheckkey \\= hide_mobile|data\\-subcheckkey \\= hide_tablet|data\\-subimg\\-pick \\=|data\\-subkey \\= \\$\\{k\\}|data\\-subkey \\= btn_p'
            . 'ad_h|data\\-subkey \\= btn_pad_v|data\\-subkey \\= content|data\\-subkey \\= font_family|data\\-subkey \\= padding_bottom|data\\-subkey \\= padding_left|data\\-s'
            . 'ubkey \\= padding_right|data\\-subkey \\= padding_top|data\\-subkey \\= width|data\\-subrich\\-link \\=|data\\-subrich\\-tag \\= b|data\\-subrich\\-tag \\= i|data\\-'
            . 'subrich\\-tag \\= s|data\\-subrich\\-tag \\= u|data\\-subwidth\\-label \\=|data\\-val \\= center|data\\-val \\= left|data\\-val \\= right) ?$',
            'motiv' => 'atributele data-* ale builderului de dinainte (zonele de lăsare dintre blocuri, panoul vechi, câmpurile coloanelor)'],
        'builder-c-linkuri' => ['ce' => 'adaugat', 'cale' => '^/admin/emails/builder', 'rol' => ['adm', 'emailuri'],
            'rand' => '^link (\\#|\' \\+ esc\\(adresa\\) \\+ \'|\' \\+ h \\+ \') ?$',
            'motiv' => 'linkurile din șabloanele JavaScript ale pânzei (butoanele, meniul, produsele se desenează cu href="#", ca să nu ducă nicăieri din editor)'],
        'builder-c-link-firma' => ['ce' => 'adaugat', 'cale' => '^/admin/emails/builder', 'rol' => ['adm', 'emailuri'],
            'rand' => '^link (\\/admin\\/settings\\/store\\?tab\\=general\\#setari\\-firma) ?$',
            'motiv' => 'avertismentul „Subsolul automat … nu are încă” și panoul subsolului duc la Setări site → Datele firmei'],
        'builder-c-link-scos' => ['ce' => 'scos', 'cale' => '^/admin/emails/builder', 'rol' => ['adm', 'emailuri'],
            'rand' => '^link (\\$\\{url\\}) ?$',
            'motiv' => 'linkul din șablonul JavaScript al builderului de dinainte'],
        'builder-c-celula' => ['ce' => 'adaugat', 'cale' => '^/admin/emails/builder', 'rol' => ['adm', 'emailuri'],
            'rand' => '^celula (\\$\\{h\\}) ?$',
            'motiv' => 'celula tabelului unui card de produs, în șablonul JavaScript al pânzei (ca ProduseEmail::html)'],
        'date-firma' => ['ce' => 'adaugat', 'cale' => '^/admin/settings/store$', 'rol' => 'adm',
            'rand' => '^camp (POST \\/admin\\/settings\\/store input\\:hidden action \\= save_date_firma|POST \\/admin\\/settings\\/store input\\:text account_gdpr_url|POST \\/admin\\/'
            . 'settings\\/store input\\:text gdpr_operator_cui|POST \\/admin\\/settings\\/store input\\:text gdpr_operator_nume|POST \\/admin\\/settings\\/store input\\:text g'
            . 'dpr_operator_regcom|POST \\/admin\\/settings\\/store input\\:text gdpr_operator_sediu) ?$',
            'motiv' => 'caseta „Datele firmei” din Setări site → General (subsolul newsletterelor; aceleași chei ca operatorul GDPR)'],
    ],
    // „Alege un șablon” refăcut (26 nov 2026; docs/PLUGINURI.md, „Newsletter”): galeria cu miniaturile șabloanelor (emailul randat de
    // server, micșorat), grupurile Toate / Magazin / Simple, căutarea și pasul 2 cu previzualizarea Desktop / Mobil. Pagina trimite
    // aceleași cereri (miniaturile și previzualizarea: POST /admin/emails/builder/preview, ca Desktop / Mobil din builder); se adaugă doar
    // atributele data-* ale ferestrei (șabloanele și textele lor de căutare). Ce pun șabloanele verifică test-newsletter.php (G14–G19).
    'builder-sabloane' => [
        'sabloane-date-noi' => ['ce' => 'adaugat', 'cale' => '^/admin/emails/builder', 'rol' => ['adm', 'emailuri'],
            'rand' => '^data (data\\-cauta \\= blank pornești de la zero, doar cu un titlu\\.|data\\-cauta \\= email comandă confirmarea comenzii,'
            . ' cu produsele și totalul\\.|data\\-grup \\= simple|data\\-mini \\= magazin\\:anunt|data\\-mini \\= magazin\\:noutati|data\\-mini'
            . ' \\= magazin\\:oferta|data\\-mini \\= magazin\\:sfat|data\\-mini \\= newsletter|data\\-mini \\= order|data\\-mini \\= promo|data\\'
            . '-mini \\= simple|data\\-mini \\= welcome|data\\-pas \\= galerie|data\\-sab\\-grup \\= magazin|data\\-sab\\-grup \\= simple|data\\-'
            . 'sab\\-grup \\= toate|data\\-sab\\-inchide \\=|data\\-sab\\-mod \\= desktop|data\\-sab\\-mod \\= mobile|data\\-sablon \\= blank|data'
            . '\\-sablon \\= magazin\\:anunt|data\\-sablon \\= magazin\\:noutati|data\\-sablon \\= magazin\\:oferta|data\\-sablon \\= magazin\\:s'
            . 'fat|data\\-sablon \\= newsletter|data\\-sablon \\= order|data\\-sablon \\= promo|data\\-sablon \\= simple|data\\-sablon \\= welc'
            . 'ome|data\\-sectiune \\= magazin|data\\-sectiune \\= simple) ?$',
            'motiv' => 'atributele data-* ale ferestrei „Alege un șablon” (cardurile cu miniaturi, grupurile, previzualizarea Desktop / Mobil)'],
    ],
    // Șabloanele refăcute și cele de blog (30 nov 2026; docs/PLUGINURI.md, „Newsletter”): descrierile noi ale șabloanelor (textul
    // de căutare al cardurilor), grupul „Blog” al ferestrei „Alege un șablon” (doar cu pluginul Blog pornit), blocul „Articole blog” din
    // paletă, butonul „Înlocuiește imaginea” din panoul unei poze și celulele șabloanelor JavaScript ale pânzei (cardurile articolelor,
    // butonul în tabel pentru Outlook). Pagina trimite aceleași cereri; ce pun șabloanele verifică test-newsletter.php (S, G14–G21).
    'newsletter-sabloane-blog' => [
        'sabloane-blog-date' => ['ce' => 'adaugat', 'cale' => '^/admin/emails/builder', 'rol' => ['adm', 'emailuri'],
            'rand' => '^data (data\\-alege\\-galerie \\= image_url|data\\-block\\-type \\= articole|data\\-cauta \\= anunț scurt logo, o poză, titlul'
            . ', două rânduri și un buton\\. pentru vești rapide\\.|data\\-cauta \\= articol nou pe blog coperta, titlul, rezumatul și bu'
            . 'tonul spre articol; dedesubt încă două articole, alese la trimitere\\.|data\\-cauta \\= articol recomandat \\+ alte lectur'
            . 'i un articol mare, ales de tine, și alte trei sub el, alese singure la trimitere\\.|data\\-cauta \\= articole blog blog p'
            . 'ostari ultimele automat|data\\-cauta \\= articolele lunii ultimele 4 articole de pe blog, alese singure la trimitere, cu'
            . ' poză, dată, titlu și rezumat\\.|data\\-cauta \\= bun venit locul logo\\-ului, o poză, mesajul de bun venit, trei motive p'
            . 'e coloane și un buton\\.|data\\-cauta \\= newsletter titlul ediției, un articol cu poză mare, alte două pe coloane și un '
            . 'citat\\.|data\\-cauta \\= noutăți și produse logo, o poză mare, mesajul lunii, 4 produse pe carduri și buton spre magazin'
            . '\\.|data\\-cauta \\= ofertă \\/ reducere reducerea mare pe culoarea magazinului, o poză, codul de cupon, produsele în ofer'
            . 'tă\\.|data\\-cauta \\= promoție oferta pe o bandă închisă, o poză mare, două produse cu preț și un buton\\.|data\\-cauta \\='
            . ' sfat \\/ articol o poză, un sfat util, un citat, link spre blog și două produse recomandate\\.|data\\-cauta \\= simplu lo'
            . 'cul logo\\-ului, titlu, text, un buton, un separator și o notă la final\\.|data\\-grup \\= blog|data\\-mini \\= blog\\:artico'
            . 'l_nou|data\\-mini \\= blog\\:articol_recomandat|data\\-mini \\= blog\\:articolele_lunii|data\\-sab\\-grup \\= blog|data\\-sablon'
            . ' \\= blog\\:articol_nou|data\\-sablon \\= blog\\:articol_recomandat|data\\-sablon \\= blog\\:articolele_lunii|data\\-sectiune \\'
            . '= blog) ?$',
            'motiv' => 'descrierile noi ale șabloanelor, grupul „Blog”, blocul „Articole blog” și butonul „Înlocuiește imaginea” al pozei'],
        'sabloane-blog-celule' => ['ce' => 'adaugat', 'cale' => '^/admin/emails/builder', 'rol' => ['adm', 'emailuri'],
            'rand' => '^celula (\\$\\{img\\}|\\$\\{parti\\(a, pe \\=\\=\\= 3\\)\\}|` \\+ \\(img \\? `\\$\\{img\\}` \\: \'\'\\) \\+ `\\$\\{parti\\(a, false\\)\\}` \\+ `|`'
            . ' \\+ `\\$\\{esc\\(b\\.label \\?\\? \'Buton\'\\)\\}` \\+ `|` \\+ `` \\+ `\\$\\{esc\\(b\\.label \\?\\? \'Buton\'\\)\\}` \\+ `) ?$',
            'motiv' => 'celulele din șabloanele JavaScript ale pânzei: cardurile blocului „Articole blog” (ca ArticoleEmail::html) și butonul în tabel pentru Outlook'],
    ],
    // Blocul „Countdown” al builderului (3 dec 2026; docs/PLUGINURI.md, „Newsletter”): butonul din paletă (grupul Conținut, nu în
    // emailurile comenzilor) și câmpul datei din panoul lui (scriptul paginii). Pagina trimite aceleași cereri; ce pune blocul
    // verifică test-newsletter.php (N, G22) și test-automatizari.php.
    'newsletter-countdown' => [
        'countdown-paleta' => ['ce' => 'adaugat', 'cale' => '^/admin/emails/builder', 'rol' => ['adm', 'emailuri'],
            'rand' => '^data (data\\-block\\-type \\= numaratoare|data\\-cauta \\= countdown numaratoare inversa timp ramas oferta cronometru ceas'
            . '|data\\-k \\= sfarsit) ?$',
            'motiv' => 'blocul „Countdown” din paletă (căutarea lui) și câmpul „Se încheie pe” din panoul blocului'],
    ],
    // Blocul „Produse” cu „Produsele din ultima comandă” (3 dec 2026; docs/PLUGINURI.md, „Newsletter”): câmpul „Dacă nu are
    // comenzi” din panoul blocului (scriptul paginii); căutarea din paletă are și „ultima comanda client” (în builder-c, mai sus).
    // Pagina trimite aceleași cereri; ce pune blocul verifică test-newsletter.php (H6c–H6g, G23) și test-automatizari.php.
    'newsletter-ultima-comanda' => [
        'ultima-comanda-panou' => ['ce' => 'adaugat', 'cale' => '^/admin/emails/builder', 'rol' => ['adm', 'emailuri'],
            'rand' => '^data data\\-k \\= fara_comanda ?$',
            'motiv' => 'câmpul „Dacă nu are comenzi” (ascunde blocul / cele mai vândute) al sursei „Produsele din ultima comandă”'],
    ],
    // Builderul din 11 dec 2026 (docs/PLUGINURI.md, „Newsletter”): blocul „Cod HTML” din paletă (și căutarea lui), câmpul codului și
    // cadrul lui de pe pânză, butonul „Tăiat” (S) din bara de text, celula unei coloane păstrate pe telefon (un rând de tabel) din
    // șablonul JavaScript al pânzei. Pagina trimite aceleași cereri; ce pun verifică test-newsletter.php (Q, G7b, G8b, G24).
    'newsletter-cod-html' => [
        'cod-html-paleta' => ['ce' => 'adaugat', 'cale' => '^/admin/emails/builder', 'rol' => ['adm', 'emailuri'],
            'rand' => '^(data (data\\-block\\-type \\= html|data\\-cauta \\= cod html html cod sursa lipit email ai asistent|data\\-cod\\-html \\= '
            . '|data\\-html\\-cheie \\= \\$\\{attr\\(cheie\\)\\}|data\\-cmd \\= strikeThrough|data\\-col\\-ci \\= \\$\\{ci\\})|celula \\$\\{interior\\}) ?$',
            'motiv' => 'blocul „Cod HTML” (paleta, câmpul codului, cadrul de pe pânză), butonul „Tăiat” și celula `<td>` a coloanelor păstrate pe telefon'],
    ],
    // Pagina „Pluginuri” (30 nov 2026; docs/PLUGINURI.md, „Pagina Pluginuri”): un link nou în bara de jos a meniului, deasupra lui
    // „Vezi site-ul”, doar pentru administratorul general (pe celelalte roluri nu apare). Pagina însăși e nouă (nu există la
    // etichetă, deci nu e în contract): o parcurge plimbarea cu tastatura, iar ce trimite verifică tools/dev/test-pluginuri-pagina.php.
    // Linkul apare doar cu comutatorul paginii pornit în CRM (`pagina_pluginuri`); contract-admin.php îl pornește în dosarul
    // licenței comparației, deci contractul verifică starea cu pagina (cea fără pagină e adminul de la etichetă).
    'pagina-pluginuri' => [
        'meniu-pluginuri' => ['ce' => 'adaugat', 'rand' => '^link /admin/pluginuri$', 'rol' => 'adm',
            'motiv' => 'linkul „Pluginuri” din bara de jos a meniului (toate pluginurile de vânzare, cu prețul și starea lor; doar administratorul general)'],
    ],
    // Designurile listelor de produse (decembrie 2026; docs/PLUGINURI.md, „Designurile listelor de produse”). Intrarea „Cutii de promoție”
    // din Produse (pagina însăși e nouă, deci nu e în contract; ce trimite verifică tools/dev/test-designuri.php, D) și lista codurilor
    // din cele patru editoare de cod: componenta coduri-disponibile (grupurile, căutarea, „Copiază”, „Inserează”, constructorul) în locul
    // listelor de dinainte (tab-urile șablonului de produs, butoanele „Inserează în HTML” ale antetului). Aceleași coduri, nicio cerere
    // nouă: doar atributele data-* ale componentei se schimbă.
    'designuri-produse' => [
        'meniu-cutii-promo' => ['ce' => 'adaugat', 'rand' => '^link /admin/products/cutii-promo$',
            'motiv' => 'intrarea „Cutii de promoție” din Produse (cutiile grilei magazinului în designul „mixt”) și linkul din constructorul codurilor'],
        'coduri-componenta' => ['ce' => 'adaugat', 'cale' => '^/admin/(pages/(new|\\d+/edit)|products/templates/\\d+/builder|blog/templates/\\d+/builder|design)',
            'rand' => '^data data-(adm-cod-rand|adm-coduri|adm-coduri-cauta|adm-coduri-gol|adm-coduri-grup|adm-coduri-mesaj|adm-copiaza|adm-insereaza) = $',
            'motiv' => 'lista codurilor ca o singură componentă: rândurile codurilor, grupurile, căutarea, „Copiază” și „Inserează”'],
        'coduri-tinta' => ['ce' => 'adaugat', 'cale' => '^/admin/(pages/(new|\\d+/edit)|products/templates/\\d+/builder|blog/templates/\\d+/builder|design)',
            'rand' => '^data data-tinta = (html-code|design-html)$', 'motiv' => 'editorul HTML în care „Inserează” scrie codul, la cursor'],
        'coduri-constructor' => ['ce' => 'adaugat', 'cale' => '^/admin/pages/(new|\\d+/edit)$',
            'rand' => '^data data-(adm-constructor|adm-constructor-cod|adm-constructor-panou = (produse|magazin)|adm-constructor-tab = (produse|magazin)|'
                . 'c = (sursa|categorie|sablon|alese|design|limit|ordine|titlu|subtitlu|link|text|prag_stoc|pana|recomandat|intrebare|categorii)|'
                . 'c-pentru = (categorie|sablon|alese)|c-design = (oferta|comparatie|banner-categorie|ghid|mixt))( = )?$',
            'motiv' => 'constructorul codurilor {{produse:…}} și {{shop_catalog|design=…}} din editorul paginilor (câmpurile lui nu se trimit: nu au nume)'],
        'coduri-taburi-vechi' => ['ce' => 'scos', 'cale' => '^/admin/products/templates/\\d+/builder$',
            'rand' => '^data data-token-(panel|tab) = (general|all|extra|reviews|icons)$',
            'motiv' => 'tab-urile listei de dinainte a șablonului de produs (Coduri generale, Toate, Câmpuri, Recenzii, Iconițe), acum grupuri cu căutare'],
    ],
    // Bifa „Arată autorul la articole” (4 dec 2026; docs/PLUGINURI.md, „Blog”, App\Support\BlogAutori): secțiunea „Afișare pe site” din
    // Blog → Autori, un formular nou spre aceeași adresă ca restul paginii (action=afisare, cu jetonul formularului).
    'blog-autor-afisare' => [
        'formular' => ['ce' => 'adaugat', 'rand' => '^form POST /admin/blog/authors$', 'cale' => '^/admin/blog/authors$',
            'motiv' => 'formularul „Afișare pe site” (bifa „Arată autorul la articole”), lângă cele de salvare și ștergere a autorilor'],
        'actiune' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/blog/authors input:hidden action = afisare$', 'cale' => '^/admin/blog/authors$',
            'motiv' => 'acțiunea formularului (salvarea bifei, nu a unui autor)'],
        'jeton' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/blog/authors input:hidden _csrf = <TOKEN>$', 'cale' => '^/admin/blog/authors$',
            'motiv' => 'jetonul formularului (AdminCsrf), cerut la salvarea bifei'],
        'bifa' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/blog/authors input:checkbox blog_arata_autor = 1$', 'cale' => '^/admin/blog/authors$',
            'motiv' => 'bifa „Arată autorul la articole” (setarea blog_arata_autor; bifată = ca până acum)'],
    ],
    // Adresa firmei pentru Google (9 dec 2026; docs/SEO.md §5, JsonLd::SETARI_ADRESA): în Setări magazin / Setări site → „SEO și Google”,
    // pe orice site, un formular nou spre aceeași adresă ca restul paginii (acțiunea save_adresa_google, cu jetonul formularului):
    // cele cinci câmpuri ale adresei, tipul firmei, rândul cu ce primește Google acum și nota propunerii din adresa expeditorului
    // FAN (datele demo au expeditorul, deci nota apare). Ce trimite verifică tools/dev/test-seo.php E3.
    'adresa-google' => [
        'actiune' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/settings/store input:hidden action = save_adresa_google$',
            'cale' => '^/admin/settings/store$', 'rol' => 'adm', 'motiv' => 'acțiunea formularului „Adresa firmei pentru Google”'],
        'campuri' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/settings/store (input:text seo_adresa_(strada|localitate|judet|cod_postal|tara)'
            . '|select seo_organizatie_tip)$', 'cale' => '^/admin/settings/store$', 'rol' => 'adm',
            'motiv' => 'strada, localitatea, județul, codul poștal, țara (PostalAddress în datele structurate ale firmei) și tipul firmei'],
        'tipuri' => ['ce' => 'adaugat', 'rand' => '^optiuni POST /admin/settings/store seo_organizatie_tip: \|Organization\|NGO\|Corporation\|OnlineStore'
            . '\|LocalBusiness\|MedicalOrganization\|EducationalOrganization$', 'cale' => '^/admin/settings/store$', 'rol' => 'adm',
            'motiv' => 'tipurile firmei (JsonLd::TIPURI_ORGANIZATIE; prima, goală, = ca în pachetul site-ului)'],
        'stare' => ['ce' => 'adaugat', 'rand' => '^data data-adresa-google-(stare|propusa) = ?$', 'cale' => '^/admin/settings/store$', 'rol' => 'adm',
            'motiv' => 'rândul „Google primește acum …” și nota adresei propuse din Setări livrare (expeditorul FAN)'],
    ],
    // FANbox doar cu plata online cu cardul (15 dec 2026, cerută de Bioscem; docs/PLUGINURI.md, „Livrare FAN Courier”,
    // ShippingPricing::fanboxDoarCard): în Setări livrare, sub „Oferă livrare la FANbox”, o bifă nouă, oprită implicit, în același
    // formular. Ce face în checkout și la plasarea comenzii verifică tools/dev/test-fanbox-card.php.
    'fanbox-doar-card' => [
        'bifa' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/settings/shipping input:checkbox fanbox_doar_card = 1$',
            'cale' => '^/admin/settings/shipping$',
            'motiv' => 'bifa „FANbox doar cu plata online cu cardul” (setarea fanbox_doar_card; oprită = checkout-ul de până acum)'],
    ],
    // Câmpul de cupon pe site (decembrie 2026, cerut de un magazin fără cupoane active; docs/PLUGINURI.md, „Cupoane”, App\Support\Cupoane):
    // pe pagina Cupoane (și la editarea unui cupon), secțiunea „Câmpul de cupon pe site”, un formular nou spre aceeași adresă ca
    // formularul cuponului (action=camp_cupon, cu jetonul formularului) cu bifa „Arată câmpul de cupon pe site”, pusă implicit. Ce face
    // pe site verifică tools/dev/test-cupon-camp.php.
    'cupon-camp' => [
        'formular' => ['ce' => 'adaugat', 'rand' => '^form POST /admin/coupons$', 'cale' => '^/admin/coupons(\\?coupon=\\d+)?$',
            'motiv' => 'formularul „Câmpul de cupon pe site” (bifa „Arată câmpul de cupon pe site”), lângă cel al cuponului'],
        'actiune' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/coupons input:hidden action = camp_cupon$', 'cale' => '^/admin/coupons(\\?coupon=\\d+)?$',
            'motiv' => 'acțiunea formularului (salvarea bifei, nu a unui cupon)'],
        'jeton' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/coupons input:hidden _csrf = <TOKEN>$', 'cale' => '^/admin/coupons(\\?coupon=\\d+)?$',
            'motiv' => 'jetonul formularului (AdminCsrf), cerut la salvarea bifei'],
        'bifa' => ['ce' => 'adaugat', 'rand' => '^camp POST /admin/coupons input:checkbox cupon_camp_vizibil = 1$', 'cale' => '^/admin/coupons(\\?coupon=\\d+)?$',
            'motiv' => 'bifa „Arată câmpul de cupon pe site” (setarea cupon_camp_vizibil; pusă = câmpul de cupon ca până acum)'],
    ],
    // Plata cu cardul refuzată, comanda trecută pe altă metodă (decembrie 2026; docs/PLUGINURI.md, „Plata cu cardul refuzată, comanda
    // trecută pe altă metodă”): în scriptul ferestrei comenzii, rândul estompat al unei încercări BT fără bani, în locul panoului
    // „Plată Banca Transilvania”. Ce arată verifică tools/dev/test-plata-schimbata.php.
    'plata-schimbata' => [
        'rand-istoric' => ['ce' => 'adaugat', 'rand' => '^data data-bt-istoric = $', 'cale' => '^/admin/orders(\\?|$)',
            'motiv' => 'rândul „Încercare de plată cu cardul (Banca Transilvania) … — comanda e acum ramburs.” din fereastra comenzii (marcajul lui)'],
    ],
];
