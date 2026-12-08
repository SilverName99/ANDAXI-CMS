<?php

declare(strict_types=1);

/**
 * Semnele unui plugin în textul vizibil (ce vede omul pe ecran, după JavaScript): etichete și explicații ale pluginului,
 * nu date. Datele vechi rămân (de exemplu „Reducere cupon (COD)” pe o comandă veche, ca totalul să se lege).
 *
 * Le folosesc tools/dev/test-pluginuri.php (partea C: niciun semn al unui plugin oprit pe paginile site-ului și ale
 * adminului) și, din WP-36, tools/dev/test-admin-faza-d.php (partea E: rezultatele căutării în tot adminul și lista
 * scurtăturilor de la „?”). Un text nou al unui plugin se adaugă aici.
 *
 * @return array<string, list<string>> pluginul => expresii regulate
 */
return [
    // WP-19: câmpurile catalogului din editorul produsului, sortarea „Ordinea din catalog”, bara de ciornă, banda simplă.
    'catalog' => ['/Categorii produse/u', '/Vezi toate produsele/u', '/Câmpuri suplimentare/u', '/Ascuns din lista magazinului/u',
        '/Poziție în liste/u', '/Link de ciornă/u', '/Ordinea din catalog/u', '/Pagina se vede doar prin acest link/u', '/Produse asemănătoare/u'],
    // Avertismentul pe produs (Bioscem 333ba9e, fa76c4f): cardul din editorul produsului și codul din emailuri.
    'magazin' => ['/Sursa comenzilor/u', '/Fluxul pentru Google Merchant/u', '/Livrare și retur în Google/u', '/Adaugă în coș/u', '/Finalizează comanda/u', '/Comenzi recente/u', '/Numerotare comenzi/u', '/Coș flotant/u',
        '/Avertisment la coș/u', '/Avertismentele confirmate/u', '/Comandă online pe/u',
        // WP-32: cifrele zilei și rândurile magazinului din „De făcut” pe Acasă.
        '/Vânzări azi/u', '/Coșuri abandonate/u', '/Stoc scăzut/u', '/de verificat în bancă/u', '/no(i|uă) de confirmat/u',
        // WP-35 (IA-01, IA-10): emailurile comenzii, în Setări.
        '/Emailuri de comandă/u'],
    'livrare_fan' => ['/FAN Courier/u', '/FANbox/u', '/\bAWB\b/u', '/Setări livrare/u'],
    // Procesatorii: textele lor, nu datele comenzilor vechi („euplatesc” ca metodă,
    // „ID tranzacție EuPlătesc”, „Card BT” rămân pe comenzile plătite așa).
    'plata_stripe' => ['/prin Stripe/u', '/Stripe \\(rezervă\\)/u', '/Stripe Publishable/u', '/Card bancar — Stripe/u'],
    'plata_euplatesc' => ['/prin EuPlătesc/u', '/pe EuPlătesc/u', '/procesatorului EuPlătesc/u', '/Card bancar — EuPlătesc/u',
        '/comerciant EuPlătesc/u'],
    'plata_bt' => ['/Banca Transilvania/u', '/\bBT iPay\b/u', '/\bSTAR\b/u'],
    'link_plata' => ['/Trimite link de plată/u', '/diferență de încasat/u'],
    'erp' => ['/\bERP\b/u'],
    'cupoane' => ['/Cod cupon/u', '/Cupon folosit/u', '/Coduri unice/u'],
    'fidelitate' => ['/\bFidelitate\b/u', '/Puncte fidelit/u', '/Puncte fidelizare/u', '/Punctele mele/u', '/Reducere puncte/u', '/puncte la această comandă/u'],
    // WP-32: rândul lor din „De făcut” pe Acasă.
    'recenzii' => ['/Lasă o recenzie/u', '/\bRecenzii\b/u', '/recenzi[ei] no(i|uă) de aprobat/u'],
    'precomenzi' => ['/Precomand[ăa]/u', '/Precomenzi/u'],
    // Caseta din Setări magazin: bifa ei (titlul casetei, „Sertar lateral „Oferte””, e și numele pluginului sertar_oferte).
    'oferte_bbd' => ['/\bBBD\b/u', '/Sertar Oferte/u', '/Afișează sertarul „Oferte” pe site/u'],
    // Sertarul lateral ca plugin (2 dec 2026): pagina lui din Produse și nota din Setări magazin.
    'sertar_oferte' => ['/Sertar oferte/u', '/Conținutul sertarului/u'],
    'produse_promo' => ['/[Pp]romoțional/u'],
    // Pachetele de produse (din Biovitality 90afd46, 7391226): conținutul pachetului în editorul produsului, caseta din coș.
    'pachete_produse' => ['/Conținutul pachetului/u', '/Adaugă produs în pachet/u', '/Face parte din(tr-un pachet| \d+ pachete)/u',
        '/Schimbă în pachet/u'],
    'conturi_clienti' => ['/Contul meu/u', '/Creează cont/u', '/Conturi clienți/u'],
    // WP-22, WP-23: căutarea din listă și articolele similare ale blogului avansat; editorul postării.
    'blog' => ['/\bBlog\b/u', '/Articole recente/u', '/Pornește videoclipul/u', '/Caută în articole/u', '/Articole similare/u',
        '/Salvează ca draft/u', '/Referințe \(bibliografie\)/u'],
    'newsletter' => ['/[Nn]ewsletter/u', '/[Aa]bonaț/u', '/opt-in/u'],
    'chat_live' => ['/tawk/iu', '/Chat live/u'],
    'manechin' => ['/[Mm]anechin/u'],
    'acorduri_gdpr' => ['/Acorduri GDPR/iu'],
    'migrare_wordpress' => ['/backup WordPress/u', '/UpdraftPlus/u'],
    // WP-24 (VT-X2): nota „acces restricționat” a nucleului apare doar cu pluginul membri (fără el, 404).
    'membri' => ['/Conținut pentru membri/u', '/Doar cont activ/u'],
    // WP-26 (GR-15): lista din admin, butonul (textul implicit și cel înghețat al grafoanaytis) și linkul cardurilor simple.
    'cereri_oferta' => ['/Cereri de ofertă/u', '/ofertă de preț/u', '/Cere ofertă/u'],
    // Campaniile (5 nov 2026): intrarea din Marketing și butonul paginii campaniei.
    'campanii' => ['/Campanii pe site/u', '/Înapoi în site-ul principal/u'],
    // Cadourile din coș (2 dec 2026): blocul din coș și din checkout, intrarea „Cadouri” din Marketing nu (e și un cuvânt obișnuit).
    'cadouri_checkout' => ['/Alege un cadou/u', '/Cadoul tău/u', '/Un singur cadou pe comandă/u'],
    // Pluginul automatizari (26 nov 2026): intrarea din meniu și nota coșului abandonat preluat.
    'automatizari' => ['/Automatizări newsletter/u', '/automatizarea preia abonații/u'],
    // Statisticile (8 nov 2026): textele paginilor lui (eticheta „Statistici” din meniu e și a tab-ului newsletterului).
    'statistici' => ['/Impactul unei campanii/u', '/Acum pe site/u'],
    // Fișierele din cloud (din Biovitality): intrările bunny.net din Conținut și Setări, butonul din Galerie, aplicația de desktop,
    // rolul „Cloud user” din Administratori.
    'fisiere_cloud' => ['/bunny\.net/u', '/Fișiere bunny/u', '/Aplicația de desktop/u', '/Cloud user/u'],
    // Analiza prețurilor concurenței (din Biovitality): intrarea din Produse.
    'concurenta' => ['/Analiza competiție/u'],
    // Datele evenimentelor (pista K, decembrie 2026): butonul „Datele evenimentului” din Produse și lista datelor de pe pagina produsului.
    'date_evenimente' => ['/Datele evenimentului/u', '/wcpc_selected_date/u'],
];
