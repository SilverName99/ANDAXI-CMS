// Poarta G-compat (adoptarea unui site WordPress, pasul 8a; INSTRUCTIUNI-BUILDER-C2 §8): runtime-ul compat din
// public/assets/compat/ în Chromium (Playwright), pe pagini INVENTATE („Pensiunea Probă”: nicio pagină, niciun DOM și niciun CSS
// al unui client). O pornește tools/dev/compat.sh (poarta din tools/dev/porti.sh).
//
// Un server HTTP mic, pe 127.0.0.1 (CMS_DEV_COMPAT_PORT, implicit un port liber), servește fișierele runtime-ului din repo și
// paginile de probă, cu CSP-ul site-ului (C2 §6: script-src 'self' cu 'inline-speculation-rules', fără 'unsafe-inline'/'unsafe-eval',
// worker-src 'none'…) și nosniff pe tot. Sloturile {{ax:runtime:cap}} / {{ax:runtime:final}} se umplu din manifestul
// divi4/v1/sloturi.json, cum o face cadrul capturat (pasul 6, cu ?v=<12 hex din sha256>). Orice cerere spre altă gazdă e oprită în
// browser și pică verificarea. Verifică:
//  - manifestul și fișierele (fiecare cale există, ordinea pieselor, niciun fișier uitat, sintaxa, fără eval/innerHTML/HTML din
//    date, un singur apel de consolă — refuzul lui ax-date);
//  - incarcare: html.js din head înaintea corpului, momentele (imediat, DOM gata, load) în ordinea înregistrării, izolarea unui
//    modul care aruncă, copiile din date(), ax-date lipsă/invalid/dublu/listă/alt element/suprapus de un <style id="ax-date">
//    (înaintea blocului) sau dublat după slotul final: niciun modul, nicio excepție, un singur rând în consolă; cheile de poluare a
//    prototipului scoase; adresaSigura (https sau aceeași origine); accesul fără excepții la cookie-uri și Web Storage;
//  - tarziu: preload → stylesheet la load-ul foii, pe loc, și pentru foile venite înaintea scriptului (Resource Timing) sau încă
//    în drum; 404 rămâne preload; foaia late din `file` la locul ei, o dată, doar cu adrese sigure, înainte de DOMContentLoaded și
//    cel târziu la prima desenare (și fără requestAnimationFrame); ordinea CSSOM; browserul fără preload;
//  - clase-ua: tabelul regulii pe UA-uri (cele observate și implicitele OBS-03), clasele puse în pagină pe 7 profiluri, înainte
//    de DOMContentLoaded, fără reacție la resize; display:block pe <body> după load în Safari;
//  - momentele OBS-01: structura, fit-vids și containerul dg după DOMContentLoaded;
//  - structura (felia 1, D1, OBS-04): et_pb_column_single, et_pb_row_<mărimi> (rândurile interioare din conținut și rândul
//    „specialty” din antet), z-index-ul rândului din antet și al celui din subsol, lista et-last-child din ax-date (și refuzurile
//    ei), cu efectul în stilurile calculate; fit-vids-style cu textul observat, ultimul din head la momentul lui (un <style> pus
//    mai târziu vine după el); containerul .dg-carousel-lightbox la sfârșitul lui body, cu marcajul exact, ascuns, fără cereri;
//  - DOM-ul de după scripturi = DOM-ul fără JS plus exact mutațiile așteptate; nicio încălcare CSP (și doi martori: un script
//    inline e blocat; speculationrules fără 'inline-speculation-rules' e blocat); totul și în previzualizarea din admin (iframe
//    sandbox="allow-scripts", cu adresă și srcdoc, origine opacă);
//  - statistici (pluginul „Statistici site”, scriptul din manifest → pluginuri): pagina văzută cu exact corpul scriptului nucleului,
//    timpul activ la ascunderea filei, nimic la webdriver, cu GPC și setarea DNT, fără configurație sau în previzualizarea izolată;
//  - calendarul evenimentelor (pista K, wcpc/v1/calendar.js), cu ceasul browserului fixat: luna de azi (6 săptămâni de la luni,
//    azi marcat, zilele trecute estompate), cipurile cu ora, „+N” peste două pe zi, navigarea, fereastra (poza, data în română,
//    „Program” în locul lui „Pregram”, prețul, nota, butonul; tastatura și Esc), o zi cu mai multe evenimente, filtrul categoriilor,
//    telefonul (lista zilei), textul ca text (niciun HTML din date, nicio adresă javascript: sau străină), nimic fără markupul lui;
//  - idempotența: fiecare fișier inclus de două ori și fiecare piesă rulată din nou nu schimbă nimic (și un clic pe un toggle cu
//    runtime-ul inclus de două ori = o singură animație);
//  - spațiul global: pe toate paginile cu module, singura proprietate proprie nouă a lui window e `axCompat`.
//
// Raport: $CMS_DEV_DIR/compat-raport.txt. Cod de ieșire 0 doar dacă trec toate verificările.
'use strict';

const crypto = require('crypto');
const fs = require('fs');
const http = require('http');
const path = require('path');
const vm = require('vm');

let chromium;
try {
  ({ chromium } = require('playwright'));
} catch (e) {
  console.error('EROARE: nu găsesc modulul playwright (NODE_PATH): ' + e.message);
  process.exit(2);
}

const RADACINA = path.resolve(__dirname, '..', '..');
const COMPAT = path.join(RADACINA, 'public', 'assets', 'compat');
const FIXTURI = path.join(__dirname, 'compat-fixturi');
const MANIFEST = path.join(COMPAT, 'divi4', 'v1', 'sloturi.json');
const DOSAR_DEV = process.env.CMS_DEV_DIR || path.join(RADACINA, 'storage', 'logs', 'dev');
const RAPORT = path.join(DOSAR_DEV, 'compat-raport.txt');
const PORT = Number(process.env.CMS_DEV_COMPAT_PORT || 0);

// CSP-ul paginilor capturate (C2 §6), fără sursele trackerelor (nu există în fixture) și fără upgrade-insecure-requests
// (serverul de probă e http); frame-ancestors ca la previzualizare. 'inline-speculation-rules': blocul speculationrules rămâne
// în pagini (D3), iar Chromium îi aplică script-src (martorul de mai jos). Gazda previzualizării are politica ei; un cadru srcdoc
// moștenește politica gazdei, deci și ea are nevoie de cuvânt (previzualizarea planificată e cu adresă, C2 §6, cu politica site-ului).
const politica = (script) => ["default-src 'self'", script, "style-src 'self' 'unsafe-inline'", "img-src 'self' data:", "font-src 'self' data:",
  "connect-src 'self'", 'frame-src https://www.google.com', "object-src 'none'", "base-uri 'self'", "form-action 'self'",
  "worker-src 'none'", "frame-ancestors 'self'"].join('; ');
const CSP_SITE = politica("script-src 'self' 'inline-speculation-rules'");
const CSP_FARA_SPECULATII = politica("script-src 'self'");
const CSP_GAZDA = ["default-src 'self'", "script-src 'self' 'inline-speculation-rules'", "style-src 'self' 'unsafe-inline'", "frame-src 'self'",
  "object-src 'none'", "base-uri 'self'"].join('; ');

const UA = {
  chromeWin: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
  chromeMac: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
  iphone: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1',
  android: 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
  firefox: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0',
  safariMac: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15',
  edgeChromium: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0',
  edgeVechi: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/70.0.3538.102 Safari/537.36 Edge/18.19582',
  opera: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 OPR/116.0.0.0',
  operaPresto: 'Opera/9.80 (Windows NT 6.1) Presto/2.12.388 Version/12.18',
  ie11: 'Mozilla/5.0 (Windows NT 10.0; WOW64; Trident/7.0; rv:11.0) like Gecko',
  ie10: 'Mozilla/5.0 (compatible; MSIE 10.0; Windows NT 6.1; Trident/6.0)',
  ipadVechi: 'Mozilla/5.0 (iPad; CPU OS 12_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/12.1.2 Mobile/15E148 Safari/604.1',
  crios: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/131.0.6778.73 Mobile/15E148 Safari/604.1',
  webviewIos: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148',
};

// ---------------------------------------------------------------------------------------------------------------------
// Rezultatele
// ---------------------------------------------------------------------------------------------------------------------
const rezultate = [];
const iesire = [];
function scrie(rand) {
  iesire.push(rand);
  console.log(rand);
}
function verifica(eticheta, ok, detalii) {
  rezultate.push(!!ok);
  let rand = (ok ? '  ok    ' : '  EȘEC  ') + eticheta;
  if (!ok && detalii !== undefined) {
    rand += '\n          ' + (typeof detalii === 'string' ? detalii : JSON.stringify(detalii)).slice(0, 1500);
  }
  scrie(rand);
}
const egal = (a, b) => JSON.stringify(a) === JSON.stringify(b);

// ---------------------------------------------------------------------------------------------------------------------
// Manifestul și paginile de probă (cadrul capturat simulat)
// ---------------------------------------------------------------------------------------------------------------------
let manifest = null;
try {
  manifest = JSON.parse(fs.readFileSync(MANIFEST, 'utf8'));
} catch (e) {
  manifest = { eroare: e.message };
}
// Ca adresele puse de cadru: /assets/compat/<cale>?v=<primele 12 caractere hex ale sha256-ului fișierului>.
const spreAdresa = (cale) => {
  const fisier = fisierSub(COMPAT, cale);
  const v = fisier ? crypto.createHash('sha256').update(fs.readFileSync(fisier)).digest('hex').slice(0, 12) : 'lipsa';
  return '/assets/compat/' + cale + '?v=' + v;
};
const capImplicit = () => (Array.isArray(manifest.cap) ? manifest.cap.map(spreAdresa) : []);
const finalImplicit = () => (Array.isArray(manifest.final) ? manifest.final.map(spreAdresa) : []).concat(['/fixturi/module-proba.js']);
const finalStatistici = () => finalImplicit().concat([spreAdresa((manifest.pluginuri || {}).statistici || 'comun/v1/statistici.js')]);

const DATE_IMPLICITE = { file: ['/fixturi/css/late.css'], et_pb_custom: { page_id: '7', ignore_waypoints: 'no' },
  proba: { lista: [1, 2, 3], text: '<b> & </script>' }, ax_structura: { 'et-last-child': ['#sectiune-speciala > .et_pb_row'] } };

// Ca Divi4::json(): „<”, „>” și „&” scăpate, deci nimic nu poate închide blocul.
const jsonAxDate = (obiect) => JSON.stringify(obiect).replace(/</g, '\\u003C').replace(/>/g, '\\u003E').replace(/&/g, '\\u0026');
const atribut = (s) => s.replace(/&/g, '&amp;').replace(/"/g, '&quot;');
const BODY_SERVER = 'page-template-default page page-id-7 et_pb_pagebuilder_layout et_divi_theme';
const CLOBBER = '<style id="ax-date">.proba-clobber{color:rgb(9, 9, 9)}</style>';
const SPECULATII = '<script type="speculationrules">{"prefetch":[{"source":"document","where":{"and":[{"href_matches":"/*"},'
  + '{"not":{"href_matches":["/wp-*.php","/wp-admin/*"]}}]},"eagerness":"conservative"}]}</script>';
// Regulile foii fit-vids-style (ca pe live, OBS-R-extra), comparate pe reguli (tools/dev/paritate-wp/lib/reguli-css.cjs).
const REGULI_CSS = require('./paritate-wp/lib/reguli-css.cjs');
const FIT_VIDS_REGULI = ['.fluid-width-video-wrapper{padding:0;position:relative;width:100%}',
  ...['embed', 'iframe', 'object'].map((t) => '.fluid-width-video-wrapper ' + t + '{height:100%;left:0;position:absolute;top:0;width:100%}')].sort();
// Structura containerului dg (ca în modul: element cu element), serializată pentru comparație.
const DG_STRUCTURA = ['div', 'dg-carousel-lightbox', [['div', 'lightbox-header', [['button', 'close-btn', '\u2573']]],
  ['div', 'image-wrapper', [['span', null, [['img', null, null, { src: '' }]]]]]]];
const serializeaza = ([tag, clasa, copii, atr]) => '<' + tag + (clasa ? ' class="' + clasa + '"' : '')
  + Object.entries(atr || {}).map(([k, v]) => ' ' + k + '="' + v + '"').join('') + '>'
  + (tag === 'img' ? '' : (typeof copii === 'string' ? copii : (copii || []).map(serializeaza).join('')) + '</' + tag + '>');
const DG_MARCAJ = serializeaza(DG_STRUCTURA);

// Structura inventată „ca Divi”: antetul (un rând cu o coloană 1/4 lângă o coloană „specialty” 3/4, cu un rând interior 3/8 3/8),
// conținutul (o secțiune obișnuită, una „specialty” — rândul principal tot cu et_pb_gutters1, ca în antet — cu rânduri interioare
// de mărimi diferite, una cu un rând obișnuit cu două coloane) și subsolul (rândul cu meniul, un rând interior cu două coloane).
const CORP = '<div id="page-container">\n<div id="et-boc" class="et-boc">\n'
  + '<header class="et-l et-l--header"><div class="et_builder_inner_content et_pb_gutters3">'
  + '<div class="et_pb_section et_pb_section_0_tb_header et_section_specialty"><div class="et_pb_row et_pb_row_1_tb_header et_pb_gutters1">'
  + '<div class="et_pb_column et_pb_column_1_4 et_pb_column_0_tb_header"></div>'
  + '<div class="et_pb_column et_pb_column_3_4 et_pb_column_1_tb_header et_pb_specialty_column">'
  + '<div class="et_pb_row_inner et_pb_row_inner_0_tb_header">'
  + '<div class="et_pb_column et_pb_column_3_8 et_pb_column_inner et_pb_column_inner_0_tb_header"></div>'
  + '<div class="et_pb_column et_pb_column_3_8 et_pb_column_inner et_pb_column_inner_1_tb_header"></div>'
  + '</div></div></div></div></div></header>\n'
  + '<div id="et-main-area"><div class="et-l et-l--post"><div class="et_builder_inner_content et_pb_gutters3">\n'
  + '<div class="et_pb_section et_pb_section_0"><p class="proba-tarziu proba-tarziu-2 proba-ordine proba-amanat proba-dinamic proba-inainte">'
  + 'Camera dublă cu vedere spre livadă – Pensiunea Probă</p></div>\n'
  + '<div id="sectiune-speciala" class="et_pb_section et_pb_section_1 et_section_specialty"><div class="et_pb_row et_pb_gutters1">'
  + '<div class="et_pb_column et_pb_column_1_4 et_pb_column_2"></div>'
  + '<div class="et_pb_column et_pb_column_3_4 et_pb_column_3 et_pb_specialty_column">'
  + '<div class="et_pb_row_inner et_pb_row_inner_1">'
  + '<div class="et_pb_column et_pb_column_1_6 et_pb_column_inner et_pb_column_inner_0"></div>'
  + '<div class="et_pb_column et_pb_column_1_6 et_pb_column_inner et_pb_column_inner_1"></div>'
  + '<div class="et_pb_column et_pb_column_1_6 et_pb_column_inner et_pb_column_inner_2"></div></div>'
  + '<div class="et_pb_row_inner et_pb_row_inner_2">'
  + '<div class="et_pb_column et_pb_column_1_4 et_pb_column_inner et_pb_column_inner_3"></div>'
  + '<div class="et_pb_column et_pb_column_1_4 et_pb_column_inner et_pb_column_inner_4"></div></div>'
  + '<div class="et_pb_row_inner et_pb_row_inner_3"><div class="et_pb_column et_pb_column_4_4 et_pb_column_inner et_pb_column_inner_5"></div></div>'
  + '<div class="et_pb_row_inner et_pb_row_inner_4">'
  + '<div class="et_pb_column et_pb_column_1_2 et_pb_column_inner et_pb_column_inner_6"></div>'
  + '<div class="et_pb_column et_pb_column_inner et_pb_column_inner_7"></div></div>'
  + '</div></div></div>\n'
  + '<div class="et_pb_section et_pb_section_2"><div class="et_pb_row et_pb_row_0">'
  + '<div class="et_pb_column et_pb_column_1_2 et_pb_column_4"></div><div class="et_pb_column et_pb_column_1_2 et_pb_column_5"></div></div></div>\n'
  + '</div></div></div>\n'
  + '<footer class="et-l et-l--footer"><div class="et_builder_inner_content et_pb_gutters3"><div class="et_pb_section et_pb_section_0_tb_footer">'
  + '<div class="et_pb_row et_pb_row_0_tb_footer"><div class="et_pb_column et_pb_column_4_4 et_pb_column_0_tb_footer">Meniul subsolului</div></div>'
  + '<div class="et_pb_row et_pb_row_1_tb_footer"><div class="et_pb_column et_pb_column_4_4 et_pb_column_1_tb_footer">'
  + '<div class="et_pb_row_inner et_pb_row_inner_0_tb_footer">'
  + '<div class="et_pb_column et_pb_column_1_2 et_pb_column_inner et_pb_column_inner_0_tb_footer"></div>'
  + '<div class="et_pb_column et_pb_column_1_2 et_pb_column_inner et_pb_column_inner_1_tb_footer"></div></div></div></div>'
  + '</div></div></footer>\n</div>\n</div>\n';

// Două module meniu „ca Divi” (antetul și subsolul), inventate: lista desktop și containerul telefonului (meniu-mobil.md §1).
const meniuDivi = (n, curenta) => '<div class="et_pb_module et_pb_menu et_pb_menu_' + n + '"><div class="et_pb_menu_inner_container clearfix">'
  + '<div class="et_pb_menu__wrap"><div class="et_pb_menu__menu"><nav class="et-menu-nav"><ul id="menu-principal-' + n + '" class="et-menu nav">'
  + '<li class="menu-item menu-item-home menu-item-' + n + '1" data-ax-slot="meniu"><a href="/pagina/meniu#acasa">Acasă</a></li>\n'
  + '<li id="menu-item-' + n + '2" class="menu-item menu-item-' + n + '2' + (curenta ? ' current-menu-item' : '') + '" data-ax-slot="meniu">'
  + '<a href="/pagina/meniu#camere"' + (curenta ? ' aria-current="page"' : '') + '>Camere</a></li>\n'
  + '<li class="menu-item menu-item-' + n + '3" data-ax-slot="meniu"><a href="/pagina/meniu#contact">Contact</a></li>\n'
  + '</ul></nav></div>\n<div class="et_mobile_nav_menu">\n<div class="mobile_nav closed">\n<span class="mobile_menu_bar"></span>\n</div>\n</div></div>'
  + '</div></div>';
const CORP_MENIU = '<div id="page-container">\n<header class="et-l et-l--header">' + meniuDivi(1, true) + '</header>\n'
  + '<div id="et-main-area"><p class="proba-text">Pensiunea Probă – camere la munte</p>'
  + '<div class="et_mobile_nav_menu"><div class="mobile_nav closed"><span class="mobile_menu_bar"></span></div></div></div>\n'
  + '<footer class="et-l et-l--footer">' + meniuDivi(2, false) + '</footer>\n</div>\n';
// CSS-ul capturat al meniului (ca live, inventat ca valori): lista ascunsă, rândurile de 51 px.
const STIL_MENIU = '.et_mobile_menu{display:none;position:absolute;left:0;width:100%;padding:0;margin:0;list-style:none}'
  + '.mobile_nav{position:relative}.mobile_menu_bar{display:block;height:32px;width:32px}.et_mobile_menu li a{display:block;height:51px;line-height:51px}';

// Consimțământul (consimtamant.md, inventat: textele „Pensiunea Probă”): bannerul cu documentele ca șabloane, tabul și o hartă blocată.
const CONFIG_CMPLZ = { prefix: 'cmplz_', cookie_expiry: '365', current_policy_id: '7', region: 'eu', consenttype: 'optin',
  placeholdertext: 'Apasă ca să accepți cookie-urile {category} – Pensiunea Probă',
  page_links: { eu: { 'cookie-statement': { title: 'Politica cookie ', url: '/pagina/baza' }, 'privacy-statement': { title: 'Confidențialitate', url: '/pagina/meniu' } } } };
const categorieCmplz = (c, titlu) => '<div class="cmplz-category cmplz-' + c + '"><div class="cmplz-category-header"><span class="cmplz-category-title">' + titlu + '</span>'
  + '<span class="cmplz-banner-checkbox"><input type="checkbox" id="cmplz-' + c + '-optin" data-category="cmplz_' + c + '" class="cmplz-consent-checkbox cmplz-' + c + '"></span>'
  + '<button class="cmplz-category-toggle" aria-expanded="false" aria-controls="cmplz-desc-' + c + '-1-optin"></button></div>'
  + '<div class="cmplz-description" id="cmplz-desc-' + c + '-1-optin" hidden>Descrierea ' + titlu + '</div></div>';
const CORP_CMPLZ = '<div id="page-container"><div id="et-main-area"><p class="proba-text">Pensiunea Probă – contact</p>'
  + '<div class="et_pb_code_inner" style="width:640px"><div class="cmplz-placeholder-parent"><iframe data-placeholder-image="/fixturi/harta-proba-1280x920.png" data-category="marketing" '
  + 'data-service="google-maps" class="cmplz-placeholder-element cmplz-iframe cmplz-iframe-styles cmplz-no-video " data-cmplz-target="src" '
  + 'data-src-cmplz="https://www.google.com/maps/embed?pb=proba" src="about:blank" width="640" height="400"></iframe></div></div>'
  + '<div class="et_pb_code_inner proba-ascuns" style="display:none"><div class="cmplz-placeholder-parent"><iframe data-placeholder-image="/fixturi/harta-proba-1280x920.png" '
  + 'data-category="marketing" data-service="google-maps" class="cmplz-placeholder-element cmplz-iframe" data-cmplz-target="src" '
  + 'data-src-cmplz="https://www.google.com/maps/embed?pb=proba" src="about:blank"></iframe></div></div></div></div>\n'
  + '<div id="cmplz-cookiebanner-container"><div id="cmplz-cookiebanner-1-optin" class="cmplz-cookiebanner cmplz-hidden banner-1 cookies optin cmplz-bottom-right" role="dialog">'
  + '<div class="cmplz-header"><div class="cmplz-title">Gestionați consimțământul</div><div class="cmplz-close" tabindex="0" role="button" aria-label="Close dialog">X</div></div>'
  + '<div class="cmplz-categories">' + categorieCmplz('functional', 'Funcțional') + categorieCmplz('statistics', 'Statistici') + categorieCmplz('marketing', 'Marketing') + '</div>'
  + '<div class="cmplz-buttons"><button class="cmplz-btn cmplz-accept">Acceptă</button><button class="cmplz-btn cmplz-deny">Respinge</button>'
  + '<button class="cmplz-btn cmplz-view-preferences">Preferințe</button><button class="cmplz-btn cmplz-save-preferences">Salvează</button>'
  + '<a class="cmplz-btn cmplz-manage-options tcf cookie-statement" href="#" data-relative_url="#cmplz-manage-consent-container">Preferințe</a></div>'
  + '<div class="cmplz-documents cmplz-links"><ul><li><a class="cmplz-link cookie-statement" href="#" data-relative_url="">{title}</a></li>'
  + '<li><a class="cmplz-link privacy-statement" href="#" data-relative_url="">{title}</a></li><li><a class="cmplz-link impressum" href="#" data-relative_url="">{title}</a></li></ul></div>'
  + '</div></div>\n<div id="cmplz-manage-consent" data-nosnippet="true"><button class="cmplz-btn cmplz-hidden cmplz-manage-consent manage-consent-1">Gestionați</button></div>\n';
const STIL_CMPLZ = '#cmplz-manage-consent-container{display:none}.cmplz-hidden{display:none}.cmplz-cookiebanner.cmplz-dismissed{display:none}.cmplz-cookiebanner .cmplz-categories,'
  + '.cmplz-cookiebanner .cmplz-save-preferences{display:none}.cmplz-cookiebanner .cmplz-categories.cmplz-fade-in{display:block}'
  + '#cmplz-manage-consent .cmplz-manage-consent.cmplz-dismissed{display:none}.cmplz-placeholder-parent{height:inherit}';

// Trackerele (urmarire.js, inventate: id-uri de probă; gazdele lor reale, interceptate de test, niciuna nu pleacă în rețea).
const URMARIRE = [
  { fel: 'gtag', categorie: 'statistics', id: 'GT-PROBA123', src: 'https://www.googletagmanager.com/gtag/js?id=GT-PROBA123',
    cookie_retragere: ['_ga', '_ga_*'], parametri: { googlesitekit_post_type: 'page' }, seturi: { 'developer_id.proba': true } },
  { fel: 'gtm', categorie: 'statistics', id: 'GTM-PROBA45', src: 'https://www.googletagmanager.com/gtm.js?id=GTM-PROBA45', cookie_retragere: [] },
  { fel: 'clarity', categorie: 'statistics', id: 'proba6789', src: 'https://www.clarity.ms/tag/proba6789?ref=wordpress', cookie_retragere: ['_clck', '_clsk'] },
  // Pista F: un al doilea gtag (Google Ads), pe marketing, cu cheia lui; același gtag.js.
  { fel: 'gtag', cheie: 'gtag_ads', categorie: 'marketing', id: 'AW-PROBA9', src: 'https://www.googletagmanager.com/gtag/js?id=AW-PROBA9', cookie_retragere: ['_gcl_*'] },
];
// Evenimentele magazinului (pista F): „purchase” pus de server în ax-date, pe pagina comenzii.
const EV_CUMPARARE = { name: 'purchase', params: { transaction_id: '1001', currency: 'RON', value: 150, shipping: 0,
  items: [{ item_id: '77', item_name: 'Atelier de probă', price: 150, quantity: 1, item_category: 'Ateliere' }] } };
const CSP_URMARIRE = politica("script-src 'self' 'inline-speculation-rules' https://www.googletagmanager.com https://www.clarity.ms");
const BANNER_CMPLZ = CORP_CMPLZ.slice(CORP_CMPLZ.indexOf('<div id="cmplz-cookiebanner-container">'), CORP_CMPLZ.indexOf('<div id="cmplz-manage-consent"'));
const CORP_MANAGER = '<div id="page-container"><div id="et-main-area"><h3>Gestionați consimțământul – Pensiunea Probă</h3>'
  + '<div id="cmplz-manage-consent-container-nojavascript">Pagina fără JavaScript.</div>'
  + '<div id="cmplz-manage-consent-container" name="cmplz-manage-consent-container" class="cmplz-manage-consent-container"></div></div></div>\n';

// Caruselele dg (carusel-dg.md; inventate: testimoniale „Oaspete K – Pensiunea Probă”): cu buclă și buline, fără buclă cu
// lightbox, unul ascuns (doar pe telefon, ca pe live).
const propsDg = (o) => JSON.stringify(Object.assign({ desktop: '3', tablet: '3', mobile: '1', speed: '500', arrow: 'on', dots: 'on', autoplay: 'off',
  loop: 'on', item_spacing: '30', item_spacing_tablet: '30', item_spacing_phone: '30', simulatetouch: 'off', allowtouchmove: 'off', keyboard: 'off',
  mousewheel: 'off' }, o));
const caruselDg = (n, cate, props, lightbox) => {
  let slideuri = '';
  for (let k = 0; k < cate; k++) {
    const id = n * 10 + k;
    slideuri += '<div class="et_pb_module dica_divi_carouselitem dica_divi_carouselitem_' + id + '"><div class="et_pb_module_inner"><div class="dica-item" data-hash="dica_divi_carouselitem_' + id + '">'
      + (lightbox ? '<a href="#" class="image" data-lightbox="on" data-lightbox_type="image" data-src="/fixturi/harta-proba-1280x920.png"><img src="/fixturi/harta-proba-1280x920.png" alt="" width="128" height="92"></a>' : '')
      + '<p class="proba-oaspete">Oaspete ' + (k + 1) + ' – Pensiunea Probă</p></div></div></div>';
  }
  return '<div class="et_pb_module dica_divi_carousel dica_divi_carousel_' + n + '"><div class="et_pb_module_inner"><div class="dica-container  desktop_middle-outside tablet_top mobile_top" data-props="'
    + atribut(props) + '"><div class="swiper-container"><div class="swiper-wrapper">' + slideuri + '</div></div><div class="swiper-buttton-container">'
    + '<div class="swiper-button-prev dica-prev-btn-' + n + '" data-icon="#"></div><div class="swiper-button-next dica-next-btn-' + n + '" data-icon="$"></div></div>'
    + (JSON.parse(props).dots === 'on' ? '<div class="swiper-pagination dica-paination-' + n + '"></div>' : '') + '</div></div></div>';
};
const CORP_DG = '<div id="page-container"><div id="et-main-area"><div class="proba-latime">' + caruselDg(0, 5, propsDg({}), false) + '</div>'
  + '<div class="proba-latime">' + caruselDg(1, 6, propsDg({ desktop: '4', tablet: '3', mobile: '2', dots: 'off', loop: 'off' }), true) + '</div>'
  + '<div class="proba-latime proba-ascuns">' + caruselDg(2, 6, propsDg({ desktop: '4', tablet: '2', mobile: '1' }), false) + '</div></div></div>\n';
const STIL_DG = 'body{margin:0}.proba-latime{width:1093px;max-width:100%}.proba-ascuns{display:none}.swiper-container{position:relative;overflow:hidden}'
  + '.swiper-wrapper{position:relative;width:100%;display:flex;transition-property:transform;box-sizing:content-box}.dica_divi_carouselitem{flex-shrink:0}'
  + '.swiper-button-prev,.swiper-button-next{display:inline-block;width:20px;height:20px}.swiper-button-disabled{opacity:.35;pointer-events:none}'
  + '.dg-carousel-lightbox.open{display:block!important;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(51,51,51,.88)}.dg-carousel-lightbox img{max-height:85vh}';

// Galeria (galerie-dge.md, lightbox-mfp.md; inventată: 7 poze de probă cu rapoartele 4:3, 3:4, 2:1) și o imagine Divi cu lightbox.
const POZE_GALERIE = ['4x3', '3x4', '4x3', '2x1', '3x4', '4x3', '2x1'];
const DIM_POZE = { '4x3': [40, 30], '3x4': [30, 40], '2x1': [40, 20] };
// Categoriile ca pe Galerie: slug-urile pe <img> (o imagine poate fi în două), filtrele cu data-category și numele (unul cu diacritice).
const CATEGORII_GALERIE = ['hotelul', 'loc-de-relaxare mese-si-activitati', 'hotelul', 'sala-de-mese', 'hotelul', 'intrarea', 'mese-si-activitati curte-si-gradina'];
const FILTRE_GALERIE = [['', 'Toate'], ['15', 'Hotelul'], ['16', 'Intrarea'], ['19', 'Loc de relaxare'], ['20', 'Mese si activitati'], ['17', 'Sala de mese'],
  ['21', 'Curte și grădină']];
const CORP_GALERIE = '<div id="page-container"><div id="et-main-area"><div class="et_pb_module el_dynamic_masonry_gallery el_dynamic_masonry_gallery_0">'
  + '<div class="el_masonry_gallery_filter_wrapper" data-include_categories="15,16,19,20,17,21"><ul class="el_masonry_gallery_filter_categories">'
  + FILTRE_GALERIE.map(([c, n], i) => '<li' + (i === 0 ? ' class="el_masonry_gallery_active_category"' : '') + ' data-category="' + c + '"' + (i === 0 ? '' : ' class=""') + '>' + n + '</li>').join('')
  + '</ul></div>'
  + '<div class="el_masonry_gallery_wrapper" data-enable_lightbox="on" data-lightbox_effect="none" data-enable_navigation="on" data-isotope_transition_duration="400">'
  + '<div class="el_masonry_gallery_item_gutter"></div>'
  + POZE_GALERIE.map((r, i) => '<div data-mfp-src="/fixturi/galerie-' + r + '.png?n=' + i + '" class="el_masonry_gallery_item el_masonry_gallery_item_page_1">'
    + '<div class="el_masonry_gallery_image_wrapper"><img loading="lazy" decoding="async" width="' + DIM_POZE[r][0] + '" height="' + DIM_POZE[r][1]
    + '" src="/fixturi/galerie-' + r + '.png" class="el_dynamic_masonry_gallery_module__image ' + CATEGORII_GALERIE[i] + '" alt=""></div></div>').join('')
  + '</div></div>'
  + '<p><a href="/fixturi/galerie-4x3.png?divi" class="et_pb_lightbox_image" title=""><img src="/fixturi/galerie-4x3.png" alt="" width="40" height="30"></a>'
  + '<a href="javascript:alert(1)" class="et_pb_lightbox_image proba-rau">rău</a></p></div></div>\n';
const STIL_GALERIE = 'body{margin:0}.el_masonry_gallery_wrapper{width:1000px}.el_masonry_gallery_item{width:calc(25% - 11.25px);margin-bottom:15px}'
  + '.el_masonry_gallery_item_gutter{width:15px}.el_masonry_gallery_item img{width:100%;height:auto;display:block}'
  + '.mfp-bg{position:fixed;top:0;left:0;width:100%;height:100%;background:#0b0b0b;opacity:.8}.mfp-wrap{position:fixed;top:0;left:0;width:100%;height:100%}'
  + '.mfp-container{width:100%;height:100%;text-align:center}.mfp-img{max-width:100%;padding:0}.mfp-s-ready .mfp-preloader{display:none}';

// DiviMenus (popup-divimenus.md, pini-overflow.md; inventate): un pin care iese la dreapta, un pin cu popup simplu și unul cu slideup.
const itemDm = (n, pop, efecte, flex) => '<div class="et_pb_divimenus' + (flex ? '_flex' : '') + '_item et_pb_divimenus' + (flex ? '_flex' : '') + '_item_' + n + '" role="menuitem"><div class="et_pb_module_inner">'
  + '<div class="dd-menu-item-wrapper"><div class="dd-mi dd-menu-item"><a href="#" tabindex="-1"' + (efecte ? ' data-effect-in="slideup" data-effect-out="slidedown" data-effect-ms="500"' : '')
  + ' aria-haspopup="true" data-popup-id="' + pop + '" class="dd-modal dd-disable-page-scroll"><span class="dd-item">' + n + '</span></a></div></div>'
  + '<div class="dd-tooltip dd-title-clickable"><div class="dd-title">Popup ' + n + '</div></div>'
  + '<div id="' + pop + '" class="dd-popup-c et_pb_section et_pb_column_4_4" style="background-color:rgba(0,0,0,0.4);justify-content:center;align-items:center;">'
  + '<div class="dd-menu-item-modal dd-modal-width" style="max-width:100%;max-height:100%;" data-width="100%"><span class="dd-close-icon" tabindex="0" role="button" aria-label="Close Popup">Q</span>'
  + '<div class="et_pb_section proba-card-' + n + '"><p class="proba-card">Pensiunea Probă – popup ' + n + '</p></div></div></div></div></div>';
const modulDm = (n, pop, efecte, flex) => '<div class="et_pb_module et_pb_divimenus' + (flex ? '_flex' : '') + ' et_pb_divimenus' + (flex ? '_flex' : '') + '_' + n + '"><div class="et_pb_module_inner"><nav class="dd-divimenu dd-dm" aria-label="DiviMenu">'
  + (flex ? '' : '<div class="dd-menu-bg"></div>') + '<div class="dd-menu-items" role="menu">' + itemDm(n, pop, efecte, flex) + '</div></nav></div></div>';
// Meniul flex plutitor ca pe Obiective: butonul rotund care deschide o listă de ancore din pagină.
const DM_PLUTITOR = '<div class="et_pb_module et_pb_divimenus_flex et_pb_divimenus_flex_1 proba-flex-plutitor"><div class="et_pb_module_inner"><div class="dd-wrapper">'
  + '<nav class="dd-divimenu dd-flex dd-closed-desktop dd-closed-tablet dd-closed-phone" role="menu" aria-label="DiviMenu"><div class="dd-menu-button" role="menuitem">'
  + '<span class="dd-item dd-menu-button-content dd-icon-content notranslate" aria-label="a Icon Font" role="button" aria-pressed="false" tabindex="0">a</span></div>'
  + [['proba-dm-tinta', 'Cascada'], ['proba-dm-varf', 'Vârful']].map(([id, n], k) => '<div class="et_pb_divimenus_flex_item et_pb_divimenus_flex_item_' + (k + 1) + '" role="menuitem">'
    + '<div class="et_pb_module_inner"><div class="dd-mi-w dd-menu-flex-item-wrapper"><div class="dd-mi dd-menu-flex-item"><a href="#' + id + '" tabindex="-1">'
    + '<div class="dd-item dd-menu-item-content dd-text" tabindex="0"><span class="dd-text-content">' + n + '</span></div></a></div></div></div></div>').join('')
  + '</nav></div></div></div>';
const CORP_DM = '<div id="page-container"><div id="et-main-area"><div class="et-l et-l--post"><div class="et_builder_inner_content">'
  + '<div class="et_pb_section"><div class="et_pb_row"><div class="et_pb_column et_pb_column_4_4 proba-col-pini">' + modulDm(0, 'et_pb_divimenus_item_0_popup', false)
  + '</div><div class="et_pb_column et_pb_column_1_2 proba-col-grila">' + modulDm(0, 'et_pb_divimenus_flex_item_0_popup', true, true) + DM_PLUTITOR
  + '</div><div class="et_pb_column et_pb_column_1_2 proba-col-fara"><p>Fără meniu</p></div></div></div>'
  + '<div id="proba-dm-tinta" class="et_pb_section proba-dm-tinta"><p>Cascada – Pensiunea Probă</p></div><div id="proba-dm-varf" class="et_pb_section proba-dm-tinta"><p>Vârful</p></div>'
  + '</div></div></div></div>\n';
const STIL_DM = 'body{margin:0}.et_pb_divimenus{position:relative;height:60px}.et_pb_divimenus_0{position:absolute;left:1380px;top:0;width:0}'
  + '.dd-menu-bg{width:40px;height:40px}.dd-item{display:inline-block;width:40px}.dd-title{width:148px;height:33.40625px}'
  + '.dd-popup-c{position:fixed!important;display:none;left:0;top:0;width:100%;height:100%;z-index:159899;overflow-y:auto}'
  + '.et_pb_divimenus_flex{position:relative;height:60px}.dd-menu-item-modal{position:relative;width:600px;height:400px;background:#ebe4dd}.dd-popup-active--disable-page-scroll{overflow:hidden!important}'
  + '.et_pb_divimenus_flex.proba-flex-plutitor{position:fixed;left:5px;top:300px;height:auto;z-index:99}.dd-menu-button{width:63px;height:63px}'
  + '.dd-flex .et_pb_divimenus_flex_item{visibility:hidden;opacity:0}.dd-flex.dd-divimenu-open .et_pb_divimenus_flex_item{visibility:visible;opacity:1}'
  + '.proba-dm-tinta{margin-top:2500px;height:400px}#proba-dm-varf{margin-bottom:1200px}';

// Video-ul Divi cu copertă (video.md; inventat): unul cu copertă, unul fără.
const videoDivi = (n, coperta) => '<div class="et_pb_module et_pb_video et_pb_video_' + n + '"><div class="et_pb_video_box"><video controls>'
  + '<source type="video/mp4" src="/fixturi/video-proba-' + n + '.mp4"></video></div>'
  + (coperta ? '<div class="et_pb_video_overlay" style="background-image:url(/fixturi/galerie-4x3.png)"><div class="et_pb_video_overlay_hover">'
    + '<a href="#" class="et_pb_video_play"></a></div></div>' : '') + '</div>';
const CORP_VIDEO = '<div id="page-container"><div id="et-main-area">' + videoDivi(0, true) + videoDivi(1, false) + '</div></div>\n';
const STIL_VIDEO = '.et_pb_video{position:relative;width:400px;height:225px}.et_pb_video_overlay{position:absolute;top:0;left:0;width:100%;height:100%;cursor:pointer}'
  + '.et_pb_video_play{display:block;width:100%;height:100%}';

// Toggle-urile și un acordeon Divi (toggle.md; inventate: facilitățile „Pensiunea Probă”). Conținutul: 20 px sus + 5 rânduri × 30 px.
const RANDURI_TOGGLE = ['Prosoape', 'Papuci de casă', 'Uscător de păr', 'Ceainic', 'Balcon'].map((x) => '<p class="proba-rand">' + x + '</p>').join('');
const toggleDivi = (n, deschis, titlu, item) => '<div class="et_pb_module et_pb_toggle et_pb_toggle_' + n + ' ' + (item || 'et_pb_toggle_item') + ' et_pb_text_align_left '
  + (deschis ? 'et_pb_toggle_open' : 'et_pb_toggle_close') + '"><h2 class="et_pb_toggle_title">' + titlu + '</h2><div class="et_pb_toggle_content clearfix">'
  + RANDURI_TOGGLE + '</div></div>';
const CORP_TOGGLE = '<div id="page-container"><div id="et-main-area">' + toggleDivi(0, false, 'Facilitățile camerei – Pensiunea Probă')
  + toggleDivi(1, false, 'Facilitățile băii – Pensiunea Probă')
  + '<div class="et_pb_module et_pb_accordion et_pb_accordion_0">' + toggleDivi(2, true, 'Mic dejun', 'et_pb_accordion_item et_pb_accordion_item_0')
  + toggleDivi(3, false, 'Cină', 'et_pb_accordion_item et_pb_accordion_item_1') + '</div></div></div>\n';
const STIL_TOGGLE = '*{box-sizing:border-box}body{margin:0}.et_pb_toggle{width:600px}.et_pb_toggle_title{margin:0;height:40px;font-size:16px}'
  + '.et_pb_toggle_content{padding-top:20px}.et_pb_toggle_close .et_pb_toggle_content{display:none}.proba-rand{margin:0;height:30px}';

// Multi-view (multi-view.md; inventat): logo-ul ascuns al meniului, un conținut tabel ↔ liste, o imagine cu hover și variante rele.
const mv = (o) => atribut(JSON.stringify(o));
const MV_TABEL = '<p>\u00a0</p>\n<table class="alignleft" style="width: 100%;" border="1">\n<tbody>\n<tr>\n<td style="width: 50%;">\n<h2><strong>Camera</strong></h2>\n'
  + '</td>\n<td style="width: 50%;">\n<h2>Baia</h2>\n</td>\n</tr>\n<tr>\n<td>\n<ul>\n<li>Pat dublu</li>\n<li>TV</li>\n</ul>\n</td>\n<td>\n<ul>\n'
  + '<li class="proba-li" data-id="31"><span class="">Duș</span></li>\n</ul>\n</td>\n</tr>\n</tbody>\n</table>';
const MV_LISTE = '<h2><strong><span style="color: #000000;">Camera</span></strong></h2>\n<ul>\n<li>Pat dublu</li>\n<li>TV &amp; radio</li>\n</ul>\n'
  + '<h2>Baia</h2>\n<ul>\n<li class="proba-li" data-id="31"><span class="">Duș</span></li>\n</ul>\n<!-- variantă -->\n';
const MV_TELEFON = MV_LISTE.replace('Pat dublu', '1x Pat dublu');
const MV_TABEL_SERIAL = MV_TABEL.replace('\u00a0', '&nbsp;');
const MV_RELE = [
  ['handler', '<p>ok</p><img src="/fixturi/galerie-2x1.png" onerror="alert(1)">'],
  ['tbody', '<table><tr><td>x</td></tr></table>'],
  ['p-inchis', '<p>a<ul><li>b</li></ul></p>'],
  ['script', '<script>alert(1)</script>'],
  ['adresa', '<a href="javascript:alert(1)">x</a>'],
  ['entitate', '<p>&xyzzy;</p>'],
  ['inert', '<p><img src="/fixturi/galerie-3x4.png?inert" alt=""></p><script>alert(1)</script>'],
  ['stil-fix', '<p style="position: fixed; top: 0">Text fixat</p>'],
];
// Un modul cu varianta de tabletă bună și cea de telefon refuzată (la telefon: conținutul original, afișat).
const MV_RAU_TELEFON = '<p>&xyzzy; telefon</p>';
const CORP_MV = '<div id="page-container"><div id="et-main-area">'
  + '<div class="et_pb_module et_pb_menu et_pb_menu_0"><div class="et_pb_menu__logo-wrap"><div class="et_pb_menu__logo"><a href="/pagina/baza">'
  + '<img decoding="async" src="" alt="" class="et_multi_view_hidden_image" data-et-multi-view="' + mv({ schema: { attrs: { desktop: { src: '', alt: '' },
    tablet: { src: '/fixturi/galerie-2x1.png?logo' } } }, slug: 'et_pb_menu', hover_selector: '.et_pb_menu_0 .et_pb_menu__logo img' }) + '"></a></div></div></div>'
  + '<div class="et_pb_module et_pb_toggle et_pb_toggle_5 et_pb_toggle_item et_pb_toggle_open"><h2 class="et_pb_toggle_title">Facilitățile – Pensiunea Probă</h2>'
  + '<div class="et_pb_toggle_content clearfix" data-et-multi-view="' + mv({ schema: { content: { desktop: MV_TABEL, tablet: MV_LISTE } }, slug: 'et_pb_toggle' })
  + '" data-et-multi-view-load-tablet-hidden="true">' + MV_TABEL + '</div></div>'
  + '<div class="et_pb_module et_pb_toggle et_pb_toggle_6 et_pb_toggle_item et_pb_toggle_open"><h2 class="et_pb_toggle_title">Facilitățile – telefon</h2>'
  + '<div class="et_pb_toggle_content clearfix" data-et-multi-view="' + mv({ schema: { content: { desktop: MV_TABEL, tablet: MV_LISTE, phone: MV_TELEFON } }, slug: 'et_pb_toggle' })
  + '" data-et-multi-view-load-tablet-hidden="true" data-et-multi-view-load-phone-hidden="true">' + MV_TABEL + '</div></div>'
  + '<div class="et_pb_module et_pb_toggle et_pb_toggle_7 et_pb_toggle_item et_pb_toggle_open"><h2 class="et_pb_toggle_title">Facilitățile – telefon refuzat</h2>'
  + '<div class="et_pb_toggle_content clearfix" data-et-multi-view="' + mv({ schema: { content: { desktop: MV_TABEL, tablet: MV_LISTE, phone: MV_RAU_TELEFON } }, slug: 'et_pb_toggle' })
  + '" data-et-multi-view-load-tablet-hidden="true" data-et-multi-view-load-phone-hidden="true">' + MV_TABEL + '</div></div>'
  + '<div class="et_pb_module et_pb_image et_pb_image_0"><span class="et_pb_image_wrap"><img decoding="async" width="40" height="30" src="/fixturi/galerie-4x3.png" alt="" '
  + 'class="wp-image-7" data-et-multi-view="' + mv({ schema: { attrs: { desktop: { src: '/fixturi/galerie-4x3.png', alt: '', class: 'wp-image-7' },
    hover: { src: '/fixturi/galerie-3x4.png?hover', srcset: '/fixturi/galerie-3x4.png?hover 30w' } } }, slug: 'et_pb_image' }) + '"></span></div>'
  + '<div class="et_pb_module et_pb_text proba-attrs"><div class="et_pb_text_inner" title="d" data-et-multi-view="' + mv({ schema: { attrs: { desktop: { title: 'd' },
    tablet: { title: 't', src: '/fixturi/galerie-2x1.png?div', class: 'proba-clasa-t' } } }, slug: 'et_pb_text' }) + '">Atribute pe un div</div></div>'
  + MV_RELE.map(([n, v]) => '<div class="et_pb_module et_pb_text proba-rau-' + n + '"><div class="et_pb_text_inner" data-et-multi-view="'
    + mv({ schema: { content: { desktop: '<p>Text desktop</p>', tablet: v } }, slug: 'et_pb_text' })
    + '" data-et-multi-view-load-tablet-hidden="true" data-et-multi-view-load-phone-hidden="true"><p>Text desktop</p></div></div>').join('')
  + '</div></div>\n';
const STIL_MV = 'body{margin:0}@media (min-width:768px) and (max-width:980px){[data-et-multi-view-load-tablet-hidden=true]:not(.et_multi_view_swapped){display:none!important}}'
  + '@media (max-width:767px){[data-et-multi-view-load-phone-hidden=true]:not(.et_multi_view_swapped){display:none!important}}'
  + '.et_multi_view_hidden,.et_multi_view_hidden_image{display:none!important}'
  + '.et_multi_view_image__loading{visibility:hidden}@media (max-width:980px){.et_pb_menu{display:none}}.et_pb_image{width:40px}';

// Sticky, ancorele și butonul „sus” (sticky.md, ancore-aterizare.md, sus.md; inventate): antetul de telefon (doar ≤ 980), un
// teanc de 4 carduri ca pe Acasă (50/100/150/200, offsetSurrounding off/off/on/on, limita: secțiunea), un rând sticky doar pe
// desktop, ancore spre o țintă, una ascunsă, una inexistentă și una dincolo de 4000 px.
const stickyCfg = (id, o) => Object.assign({ id, selector: '.' + id, position: 'top', topOffset: '0px', bottomOffset: '0px', topLimit: 'none',
  bottomLimit: 'none', offsetSurrounding: 'on', transition: 'on', styles: { 'max-width': { desktop: '100%' }, positioning: 'relative' },
  stickyStyles: { position_origin_r: 'top_left' } }, o);
const CONFIG_STICKY = {
  et_pb_row_0_tb_header: stickyCfg('et_pb_row_0_tb_header', { styles: { width: { desktop: '100%' }, 'max-width': { desktop: '2560px' } } }),
  et_pb_row_1: stickyCfg('et_pb_row_1', { topOffset: { desktop: '50px', tablet: '50px', phone: '50px' }, bottomLimit: 'section', offsetSurrounding: 'off' }),
  et_pb_row_2: stickyCfg('et_pb_row_2', { topOffset: { desktop: '100px', tablet: '100px', phone: '100px' }, bottomLimit: 'section', offsetSurrounding: 'off' }),
  et_pb_row_3: stickyCfg('et_pb_row_3', { topOffset: { desktop: '150px', tablet: '150px', phone: '150px' }, bottomLimit: 'section' }),
  et_pb_row_4: stickyCfg('et_pb_row_4', { topOffset: { desktop: '200px', tablet: '200px', phone: '200px' }, bottomLimit: 'section' }),
  et_pb_row_5: stickyCfg('et_pb_row_5', { position: { desktop: 'top', tablet: 'none', phone: 'none' }, bottomLimit: 'section', offsetSurrounding: 'off',
    styles: { width: { desktop: '100%' }, 'max-width': { desktop: '2580px' } } }),
  et_pb_row_8: stickyCfg('et_pb_row_8', { selector: '.proba-alt' }),
  // o clasă care nu e a unui modul Divi (body-ul are „page”): refuzată, nimic clonat
  page: stickyCfg('page', { styles: {} }),
  // o limită de jos care e o cheie a prototipului: nesuportată, nu o „clasă” găsită pe Object.prototype
  et_pb_row_9: stickyCfg('et_pb_row_9', { bottomLimit: 'toString', offsetSurrounding: 'off', styles: {} }),
};
const cardSticky = (n, text) => '<div class="et_pb_row et_pb_row_' + n + ' et_pb_sticky_module et_pb_equal_columns proba-card"><div class="et_pb_column et_pb_column_' + n + '">'
  + '<h3>' + text + ' – Pensiunea Probă</h3></div></div>';
const CORP_DERULARE = '<div id="page-container">\n<header class="et-l et-l--header"><div class="et_builder_inner_content et_pb_gutters3">'
  + '<div class="et_pb_section et_pb_section_0_tb_header"><div class="et_pb_row et_pb_row_0_tb_header et_pb_sticky_module et_pb_row--with-menu">'
  + '<div class="et_pb_column et_pb_column_0_tb_header">Antetul de telefon – Pensiunea Probă</div></div></div></div></header>\n'
  + '<div id="et-main-area"><div class="et-l et-l--post"><div class="et_builder_inner_content et_pb_gutters3">'
  + '<div class="et_pb_section et_pb_section_0 proba-inalt"><p><a class="proba-a" href="#tinta">Camerele</a> <a class="proba-gol" href="#">#</a> '
  + '<a class="proba-ascuns" href="#ascuns">ascuns</a> <a class="proba-lipsa" href="#lipsa">lipsă</a> <a class="proba-cale" href="/pagina/derulare#tinta">cu calea</a> '
  + '<a class="proba-absolut" href="/pagina/derulare?x=1#tinta">absolută</a> <a class="proba-alta" href="/pagina/baza#tinta">altă pagină</a></p>'
  + '<div id="ascuns" style="display:none">Ascuns'
  + '<span class="et-pb-icon et-waypoint et_pb_animation_top proba-apare-ascuns">6 min</span></div>'
  + '<p><span class="et-pb-icon et-waypoint et_pb_animation_top proba-apare-sus">2 km</span> <span class="et_pb_counters et-waypoint proba-apare-contor">7</span></p></div>'
  + '<div class="et_pb_section et_pb_section_1 proba-carduri">' + cardSticky(1, 'Închiriere') + cardSticky(2, 'Evenimente') + cardSticky(3, 'Obiective')
  + cardSticky(4, 'Contact') + '</div>'
  + '<div id="tinta" class="et_pb_section et_pb_section_2 proba-inalt"><div class="et_pb_row et_pb_row_5 et_pb_sticky_module proba-lat">Doar pe desktop</div></div>'
  + '<div class="et_pb_section et_pb_section_3 proba-inalt"><p id="departe">Departe <span class="et-pb-icon et-waypoint et_pb_animation_top proba-apare-jos">45 min</span></p>'
  + '<div class="et_pb_row et_pb_row_9 et_pb_sticky_module proba-noua">Limita necunoscută</div></div>'
  + '</div></div></div>\n</div>\n';
const STIL_DERULARE = '*{box-sizing:border-box}body{margin:0}.et_pb_row_0_tb_header{height:90px;background:#fff}'
  + '@media (min-width:981px){.et_pb_row_0_tb_header{display:none}}.proba-inalt{height:1500px;margin:0}.proba-carduri{padding:50px 0}'
  + '.proba-card{width:80%;max-width:1080px;margin:0 auto 25px;padding:40px;height:360px}.et_pb_row_3{height:300px}.proba-lat{height:400px}'
  + '@media (min-width:768px) and (max-width:980px){.proba-card{padding:30px}}.proba-noua{height:50px}'
  + '.et_pb_sticky_placeholder{opacity:0!important}.et_pb_section_3{padding-top:1400px;height:3000px}.et-waypoint:not(.et_pb_counters){opacity:0}'
  + '.et-waypoint.et-animated{opacity:1}';

// Formularele de contact Divi (formular-divi.md; inventate, cu marcajul capturii): al paginii (N = 0) și cel din subsol (N = 1).
const formularDivi = (n, cale) => '<div id="et_pb_contact_form_' + n + '" class="et_pb_module et_pb_contact_form_' + n + ' et_pb_contact_form_container clearfix" '
  + 'data-form_unique_num="' + n + '"><div class="et-pb-contact-message"></div><div class="et_pb_contact"><form class="et_pb_contact_form clearfix" method="post" action="' + cale + '">'
  + [['nume', 'input', 'Nume'], ['email', 'email', 'Email'], ['mesaj', 'text', 'Mesaj']].map(([id, tip, et], k) => '<p class="et_pb_contact_field et_pb_contact_field_' + k
    + ' et_pb_contact_field_last" data-id="' + id + '" data-type="' + tip + '"><label for="et_pb_contact_' + id + '_' + n + '" class="et_pb_contact_form_label">' + et + '</label>'
    + (tip === 'text' ? '<textarea name="et_pb_contact_' + id + '_' + n + '" id="et_pb_contact_' + id + '_' + n + '" class="et_pb_contact_message input" data-required_mark="required" '
      + 'data-field_type="text" data-original_id="' + id + '" placeholder="' + et + '"></textarea>'
      : '<input type="text" id="et_pb_contact_' + id + '_' + n + '" class="input" value="" name="et_pb_contact_' + id + '_' + n + '" data-required_mark="required" data-field_type="'
      + tip + '" data-original_id="' + id + '" placeholder="' + et + '">') + '</p>').join('')
  + '<input type="hidden" value="et_contact_proccess" name="et_pb_contactform_submit_' + n + '"/><div class="et_contact_bottom_container">'
  + '<button type="submit" name="et_builder_submit_button" class="et_pb_contact_submit et_pb_button">Trimite</button></div>'
  + '<input type="hidden" id="_wpnonce-et-pb-contact-form-submitted-' + n + '" name="_wpnonce-et-pb-contact-form-submitted-' + n + '" value="53df77e5d9" />'
  + '<input type="text" name="ax_capcana" value="" tabindex="-1" autocomplete="off" aria-hidden="true" class="ax-capcana" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden">'
  + '<input type="hidden" name="_wp_http_referer" value="' + cale + '" /></form></div></div>';
// Modulele cu legătură (opțiunea Divi „Module Link URL”, ca subsolul live: module text fără <a>, cu et_clickable; inventate).
const CORP_LEGATURI = '<div id="page-container"><div id="et-main-area"><div class="et-l et-l--post"><div class="et_builder_inner_content">'
  + '<div class="et_pb_module et_pb_text et_pb_text_0 et_clickable proba-l0"><div class="et_pb_text_inner"><p>Contact</p></div></div>'
  + '<div class="et_pb_module et_pb_text et_pb_text_1 et_clickable proba-l1"><div class="et_pb_text_inner"><p><a class="proba-l1-a" href="/pagina/baza?din=a">'
  + 'legătura proprie</a></p><p><input class="proba-l1-i" value="x"></p></div></div>'
  + '<div class="et_pb_module et_pb_text et_pb_text_2 et_clickable proba-l2"><p>Filă nouă</p></div>'
  + '<div class="et_pb_row et_pb_row_3 et_clickable proba-l3"><div class="et_pb_module et_pb_text et_pb_text_4 et_clickable proba-l4"><p>Interior</p></div>'
  + '<p class="proba-l3-p">Exterior</p></div>'
  + '<div class="et_pb_module et_pb_text et_pb_text_5 et_clickable proba-l5"><p>Refuzat</p></div>'
  + '</div></div></div></div>\n';
const STIL_LEGATURI = 'body{margin:0}.et_clickable{cursor:pointer;padding:20px;margin:10px}.proba-l3{padding:30px}';
const LEGATURI = [
  { class: 'et_pb_text_0', url: '/pagina/baza?din=modul', target: '_self' }, { class: 'et_pb_text_1', url: '/pagina/baza?din=modul1', target: '_self' },
  { class: 'et_pb_text_2', url: '/pagina/baza?din=fila', target: '_blank' }, { class: 'et_pb_row_3', url: '/pagina/baza?din=exterior', target: '_self' },
  { class: 'et_pb_text_4', url: '/pagina/baza?din=interior', target: '_self' }, { class: 'et_pb_text_5', url: 'javascript:alert(1)', target: '_self' },
  { class: 'x y', url: '/pagina/baza?din=rau', target: '_self' }, { class: 'et_pb_text_5', url: '/pagina/baza?din=rau', target: '_top' }];

const CORP_FORMULAR = '<div id="page-container"><div id="et-main-area"><div class="proba-pagina">' + formularDivi(0, '/pagina/formular') + '</div>'
  + '<footer class="et-l et-l--footer"><div class="proba-subsol">' + formularDivi(1, '/pagina/formular') + '</div></footer></div></div>\n';
const STIL_FORMULAR = 'body{margin:0}.et_contact_error{border:1px solid #f00!important}.et_pb_contact_form_label{display:none}';
// Formularele de abonare Divi (divi4/v1/abonare.js, pista E): unul în conținut și unul în subsol, ca pe live (lista în câmpul ascuns, pe
// care serverul o ia din documentul capturat, nu din cerere). Clasele de stare și ascunderea rezultatelor sunt cele din CSS-ul Divi.
const modulAbonare = (n, succes) => '<div class="et_pb_module et_pb_signup_' + n + ' et_pb_newsletter et_pb_subscribe clearfix"><div class="et_pb_newsletter_form">'
  + '<form method="post"><div class="et_pb_newsletter_result et_pb_newsletter_error"></div><div class="et_pb_newsletter_result et_pb_newsletter_success"><h2>'
  + succes + '</h2></div><div class="et_pb_newsletter_fields"><p class="et_pb_newsletter_field et_pb_contact_field_last"><label class="et_pb_contact_form_label" '
  + 'for="et_pb_signup_email">Email</label><input id="et_pb_signup_email" class="input" type="text" placeholder="Email" name="et_pb_signup_email"></p>'
  + '<p class="et_pb_newsletter_button_wrap"><a class="et_pb_newsletter_button et_pb_button" href="#"><span class="et_subscribe_loader"></span>'
  + '<span class="et_pb_newsletter_button_text">Abonează-te</span></a></p></div><input type="hidden" value="mailpoet" name="et_pb_signup_provider">'
  + '<input type="hidden" value="' + (n + 3) + '" name="et_pb_signup_list_id"></form></div></div>';
// Calendarul evenimentelor (pista K, wcpc/v1/calendar.js): markupul pluginului din pagina capturată (filtrul și elementul cu
// data-events), cu evenimente INVENTATE în forma JSON-ului randat de server (RandareCalendar), și configurația din ax-date.
const evenimentProba = (o) => {
  const multi = !!o.sfarsit;
  const e = { title: o.titlu, start: multi ? o.zi + 'T' + o.de + ':00' : o.zi, allDay: !multi, url: o.url, extendedProps: { product_id: o.id,
    product_url: o.url, image_url: o.poza || '', date: o.zi, date_label: o.zi, time_label: o.de + ' to ' + o.pana, schedule_label: '', price_label: o.pret,
    all_day: false, is_multi_day: multi, end_date: o.sfarsit || o.zi, start_time: o.de, end_time: o.pana, note: o.nota || '', excerpt: '',
    category_ids: o.categorii, add_to_cart_url: '/calendar/?add-to-cart=' + o.id + '&selected_date=' + o.zi } };
  if (multi) {
    e.end = o.sfarsit + 'T' + o.pana + ':00';
  }
  return e;
};
const EVENIMENTE_PROBA = [
  evenimentProba({ id: 801, titlu: 'Atelier de ceramică &#038; lut &#8211; începători', zi: '2026-11-21', de: '10:00', pana: '13:00', pret: '250\u00a0lei',
    nota: 'Adu un șorț.', url: '/product/atelier-ceramica/?selected_date=2026-11-21', poza: '/fixturi/galerie-4x3.png', categorii: [101] }),
  evenimentProba({ id: 802, titlu: 'Weekend de pictură în ulei', zi: '2026-11-21', sfarsit: '2026-11-22', de: '09:00', pana: '17:00', pret: '700\u00a0lei',
    url: '/product/weekend-pictura/?selected_date=2026-11-21', categorii: [102] }),
  evenimentProba({ id: 803, titlu: 'Seară de improvizație', zi: '2026-11-21', de: '18:00', pana: '20:00', pret: '90\u00a0lei',
    url: '/product/seara-improvizatie/?selected_date=2026-11-21', categorii: [101] }),
  evenimentProba({ id: 804, titlu: 'Curs de caligrafie', zi: '2026-11-07', de: '10:00', pana: '12:00', pret: '150\u00a0lei',
    url: '/product/curs-caligrafie/?selected_date=2026-11-07', categorii: [102] }),
  evenimentProba({ id: 805, titlu: '<img src=x onerror="window.__axXss=1">Rău', zi: '2026-11-26', de: '10:00', pana: '11:00', pret: '1\u00a0leu',
    url: 'javascript:window.__axXss=2', poza: 'https://alt.example/x.png', categorii: [101] }),
  evenimentProba({ id: 806, titlu: 'Atelier de iarnă', zi: '2026-12-12', de: '11:00', pana: '14:00', pret: '200\u00a0lei',
    url: '/product/atelier-iarna/?selected_date=2026-12-12', categorii: [101] }),
];
const CORP_CALENDAR = '<div id="page-container"><div class="et_pb_text_inner"><p></p><div class="wcpc-calendar-wrap">'
  + '<div class="wcpc-calendar-controls"><label for="wcpc-category-filter-1">Category</label><select id="wcpc-category-filter-1" class="wcpc-category-filter">'
  + '<option value="">All categories</option><option value="101">Ateliere de artă</option><option value="102">Pictură</option></select></div>'
  + '<div id="wcpc-calendar-1" class="wc-products-calendar" data-events="' + atribut(JSON.stringify(EVENIMENTE_PROBA)) + '"></div></div><p></p></div></div>';
const CONFIG_CALENDAR = { defaultView: 'dayGridMonth', firstDay: '2', locale: 'ro', showImage: '1', showNote: '1', showExcerpt: '', productButtonText: 'Vezi atelierul',
  touchDayBg: '#dbfffd', ajax: { enabled: true, url: 'https://alt.example/wp-admin/admin-ajax.php', nonce: '0123456789' },
  i18n: { dateLabel: 'Data', timeLabel: 'Pregram', priceLabel: 'Preț', closePopup: 'Close', allDay: 'All day', chooseProduct: 'Ateliere', chooseHint: 'Alege atelierul:' } };
const DATE_CALENDAR = Object.assign({}, DATE_IMPLICITE, { wcpcCalendarConfig: CONFIG_CALENDAR });
const STIL_CALENDAR = 'body{margin:0;font-family:sans-serif}#page-container{max-width:1080px;margin:0 auto;padding:16px}';
const CEAS_CALENDAR = '2026-11-18T10:00:00+02:00';
const CORP_ABONARE = '<div id="page-container"><div class="proba-pagina">' + modulAbonare(0, 'Te-ai înscris la atelier.') + '</div><footer class="proba-subsol">'
  + modulAbonare(1, 'Mulțumim!') + '</footer></div>\n';
const STIL_ABONARE = 'body{margin:0}.et_pb_newsletter_result,.et_subscribe_loader{display:none}.et_pb_signup_error{border:1px solid #f00!important}';
const DATE_ABONARE = Object.assign({}, DATE_IMPLICITE, { et_pb_custom: Object.assign({}, DATE_IMPLICITE.et_pb_custom, { et_frontend_nonce: '0a1b2c3d4e',
  subscription_failed: 'Please, check the fields below to make sure you entered the correct information.' }) });
const TEXTE_FORMULAR = { fill_message: 'Please, fill in the following fields:', contact_error_message: 'Please, fix the following errors:', invalid: 'Invalid email',
  captcha: 'Captcha', wrong_captcha: 'You entered the wrong number in captcha.' };
const formulareTrimise = [];

// Ce așteaptă structura pe acest corp (selectorul elementului → clasele adăugate, în ordine).
const STRUCTURA_ASTEPTATA = {
  '.et_pb_row_1_tb_header': ['et_pb_row_1-4_3-4'],
  '.et_pb_column_0_tb_header': ['et_pb_column_single'],
  '.et_pb_column_1_tb_header': [],
  '.et_pb_row_inner_0_tb_header': [],
  '.et_pb_column_2': ['et_pb_column_single'],
  '.et_pb_column_3': [],
  '.et_pb_row_inner_1': ['et_pb_row_1-6_1-6_1-6'],
  '.et_pb_row_inner_2': ['et_pb_row_1-4_1-4'],
  '.et_pb_row_inner_3': [],
  '.et_pb_row_inner_4': [],
  '#sectiune-speciala > .et_pb_row': ['et-last-child'],
  '.et_pb_row_0': [],
  '.et_pb_row_inner_0_tb_footer': [],
};

function pagina(o) {
  o = Object.assign({ date: DATE_IMPLICITE, cap: capImplicit(), final: finalImplicit(), repere: 'ambele', inainte: false,
    lipsa: false, inline: false, dateDuble: false, dateDiv: false, dateInainteDeCap: false, corpDevreme: false, clobber: null,
    dupaFinal: false, speculatii: true, corp: CORP, stil: '', coada: '' }, o || {});
  const bloc = o.date === null ? '' : '<script type="application/json" id="ax-date">'
    + (typeof o.date === 'string' ? o.date : jsonAxDate(o.date)) + '</script>';
  const sloturi = (lista) => lista.map((a) => '<script src="' + a + '"></script>').join('\n');
  const html = '<!DOCTYPE html>\n<html lang="ro-RO">\n<head>\n<meta charset="UTF-8">\n'
    + '<meta name="viewport" content="width=device-width, initial-scale=1.0">\n'
    + '<script src="/fixturi/observator.js"></script>\n'
    + (o.corpDevreme ? '<p hidden>Pensiunea Probă</p>\n' : '')
    + (o.clobber === 'cap' ? CLOBBER + '\n' : '')
    + (o.inainte ? '<link rel="preload" as="style" id="proba-inainte-css" href="/fixturi/css/inainte.css?ver=1" media="all" data-ax-tarziu>\n' : '')
    + (o.inainteLipsa ? '<link rel="preload" as="style" id="proba-inainte-lipsa-css" href="/fixturi/css/lipsa-inainte.css?ver=1" media="all" data-ax-tarziu>\n' : '')
    + (o.dateInainteDeCap ? bloc + '{{ax:runtime:cap}}\n' : '{{ax:runtime:cap}}' + (o.clobber === 'bloc' ? CLOBBER : '') + bloc + '\n')
    + '<title>Camere – Pensiunea Probă</title>\n'
    + '<link rel="stylesheet" id="proba-global-css" href="/fixturi/css/global.css?ver=1" media="all">\n'
    + '<style id="global-styles-inline-css">.proba-global-2{padding-top:1px}.et_pb_column_single{padding-top:7px}'
    + '.et_pb_row_1-6_1-6_1-6>.et_pb_column{padding-bottom:8px}.dg-carousel-lightbox{display:none}</style>\n'
    + (o.repere === 'ambele' ? '<style id="divi-style-inline-inline-css">.proba-tema{padding-top:2px}</style>\n' : '')
    + (o.repere !== 'niciunul' ? '<style id="divi-dynamic-critical-inline-css">.proba-critic{padding-top:3px}.proba-ordine{color:rgb(3, 3, 3)}</style>\n' : '')
    + '<link rel="preload" as="style" id="divi-dynamic-late-css" href="/fixturi/css/late.css?ver=4.27.4" media="all" data-ax-tarziu>\n'
    + '<link rel="preload" as="style" id="divi-dynamic-css" href="/fixturi/css/dinamic.css?ver=4.27.4" media="all" data-ax-tarziu>\n'
    + '<style id="et-critical-inline-css">.proba-critic-2{padding-top:4px}</style>\n'
    + '<link rel="preload" as="style" id="et-core-unified-deferred-7-cached-inline-styles" href="/fixturi/css/amanat.min.css?ver=1" data-ax-tarziu>\n'
    + (o.lipsa ? '<link rel="preload" as="style" id="proba-lipsa-css" href="/fixturi/css/lipsa.css?ver=1" media="all" data-ax-tarziu>\n' : '')
    + (o.speculatii ? SPECULATII + '\n' : '')
    + (o.stil ? '<style id="proba-pagina-css">' + o.stil + '</style>\n' : '')
    + '</head>\n<body class="' + BODY_SERVER + '">\n' + (o.dateDiv ? '<div id="ax-date"></div>\n' : '') + o.corp
    + (o.dateDuble ? bloc + '\n' : '')
    + (o.inline ? '<script>window.__axProba.inline = 1;</script>\n' : '')
    + '{{ax:runtime:final}}\n<span class="et_pb_scroll_top et-pb-icon"></span>\n'
    + (o.dupaFinal ? '<script type="application/json" id="ax-date">{}</script>\n' : '')
    + o.coada + '</body>\n</html>\n';
  const rez = html.replace('{{ax:runtime:cap}}', sloturi(o.cap) + '\n').replace('{{ax:runtime:final}}', sloturi(o.final));
  if (rez.includes('{{ax:')) {
    throw new Error('un jeton {{ax: a rămas în pagina de probă (cadrul ar da 500)');
  }
  return rez;
}

// Previzualizarea din admin: aceeași pagină în două cadre izolate (cu adresă și srcdoc), fără allow-same-origin.
function gazda(nume, o) {
  return '<!DOCTYPE html>\n<html lang="ro-RO">\n<head>\n<meta charset="UTF-8">\n<title>Previzualizare – Pensiunea Probă</title>\n</head>\n<body>\n'
    + '<iframe name="cu-adresa" title="Previzualizare" sandbox="allow-scripts" src="/pagina/' + nume + '" width="1200" height="700"></iframe>\n'
    + '<iframe name="srcdoc" title="Previzualizare (srcdoc)" sandbox="allow-scripts" srcdoc="' + atribut(pagina(o)) + '" width="1200" height="700"></iframe>\n'
    + '</body>\n</html>\n';
}

// Scenariile paginilor (opțiunile lui pagina()), după nume: /pagina/<nume> și /gazda/<nume>.
const PAGINI = {
  baza: {},
  'inainte-venita': { inainte: true },
  'inainte-in-curs': { inainte: true },
  'inainte-lipsa': { inainteLipsa: true },
  lipsa: { lipsa: true },
  'fara-date': { date: null },
  'json-invalid': { date: '{"file":["/fixturi/css/late.css"],' },
  'date-duble': { dateDuble: true },
  'date-lista': { date: '[{"file":["/fixturi/css/late.css"]}]' },
  'date-div': { date: null, dateDiv: true },
  'date-clobber': { clobber: 'bloc' },
  'date-clobber-cap': { clobber: 'cap' },
  'date-dupa-final': { dupaFinal: true },
  proto: { date: '{"file":["/fixturi/css/late.css"],"proba":{"lista":[1,2,3],"text":"x"},"__proto__":{"poluat":1},'
    + '"rau":{"constructor":{"prototype":{"poluat":2}},"bun":1,"adanc":{"__proto__":{"poluat":3},"ok":true}}}' },
  dublu: { cap: capImplicit().concat(capImplicit(), ['/fixturi/modul-cap.js']), final: finalImplicit().concat(finalImplicit()) },
  'file-multe': { date: { file: ['/fixturi/css/late.css', '/fixturi/css/late-2.css', 'javascript:alert(1)', 7, '/fixturi/css/late.css',
    'http://alt.example/x.css', '//alt.example/x.css', '/\\alt.example/x.css', ' java\tscript:alert(1)'], proba: { lista: [1, 2, 3] } } },
  'file-text': { date: { file: '/fixturi/css/late.css', proba: { lista: [1, 2, 3] } } },
  'doar-critic': { repere: 'critic' },
  'fara-repere': { repere: 'niciunul' },
  'fara-preload': {},
  'fara-cadru': {},
  'structura-rea': { date: { file: ['/fixturi/css/late.css'], ax_structura: { 'et-last-child': ['#sectiune-speciala > .et_pb_row',
    'div[onclick]', 'p:has(b)', '#x, #y', 7, '>>'], 'alta-clasa': ['.et_pb_row_0'], 'et-fara-lista': '#y' } } },
  'structura-fara-lista': { date: { file: ['/fixturi/css/late.css'] } },
  'date-inainte-de-cap': { dateInainteDeCap: true, cap: capImplicit().concat(['/fixturi/modul-cap.js']) },
  'corp-devreme': { corpDevreme: true, cap: capImplicit().concat(['/fixturi/modul-cap.js']) },
  'csp-martor': { inline: true },
  'speculatii-fara-cuvant': { csp: CSP_FARA_SPECULATII },
  sandbox: { inainte: true },
  meniu: { corp: CORP_MENIU, stil: STIL_MENIU },
  consimtamant: { corp: CORP_CMPLZ, stil: STIL_CMPLZ, date: Object.assign({}, DATE_IMPLICITE, { complianz: CONFIG_CMPLZ }) },
  carusel: { corp: CORP_DG, stil: STIL_DG },
  galerie: { corp: CORP_GALERIE, stil: STIL_GALERIE },
  divimenus: { corp: CORP_DM, stil: STIL_DM },
  video: { corp: CORP_VIDEO, stil: STIL_VIDEO },
  toggle: { corp: CORP_TOGGLE, stil: STIL_TOGGLE },
  'toggle-dublu': { corp: CORP_TOGGLE, stil: STIL_TOGGLE, cap: capImplicit().concat(capImplicit()), final: finalImplicit().concat(finalImplicit()) },
  multiview: { corp: CORP_MV, stil: STIL_MV },
  legaturi: { corp: CORP_LEGATURI, stil: STIL_LEGATURI, date: Object.assign({}, DATE_IMPLICITE, { et_link_options_data: LEGATURI }) },
  abonare: { corp: CORP_ABONARE, stil: STIL_ABONARE, date: DATE_ABONARE, final: finalImplicit().concat([spreAdresa('divi4/v1/abonare.js')]) },
  calendar: { corp: CORP_CALENDAR, stil: STIL_CALENDAR, date: DATE_CALENDAR, final: finalImplicit().concat([spreAdresa('wcpc/v1/calendar.js')]) },
  'calendar-dublu': { corp: CORP_CALENDAR, stil: STIL_CALENDAR, date: DATE_CALENDAR,
    final: finalImplicit().concat([spreAdresa('wcpc/v1/calendar.js'), spreAdresa('wcpc/v1/calendar.js')]) },
  'calendar-fara': { stil: STIL_CALENDAR, date: DATE_CALENDAR, final: finalImplicit().concat([spreAdresa('wcpc/v1/calendar.js')]) },
  'abonare-dublu': { corp: CORP_ABONARE, stil: STIL_ABONARE, date: DATE_ABONARE,
    final: finalImplicit().concat([spreAdresa('divi4/v1/abonare.js'), spreAdresa('divi4/v1/abonare.js')]) },
  formular: { corp: CORP_FORMULAR, stil: STIL_FORMULAR, date: Object.assign({}, DATE_IMPLICITE, { et_pb_custom: Object.assign({}, DATE_IMPLICITE.et_pb_custom, TEXTE_FORMULAR) }) },
  derulare: { corp: CORP_DERULARE, stil: STIL_DERULARE, date: Object.assign({}, DATE_IMPLICITE, { et_pb_sticky_elements: CONFIG_STICKY }) },
  urmarire: { corp: CORP_CMPLZ, stil: STIL_CMPLZ, csp: CSP_URMARIRE, date: Object.assign({}, DATE_IMPLICITE, { complianz: CONFIG_CMPLZ, ax_urmarire: URMARIRE }) },
  'urmarire-ev': { corp: CORP_CMPLZ, stil: STIL_CMPLZ, csp: CSP_URMARIRE,
    date: Object.assign({}, DATE_IMPLICITE, { complianz: CONFIG_CMPLZ, ax_urmarire: URMARIRE, ax_urmarire_ev: [EV_CUMPARARE] }) },
  manager: { corp: CORP_MANAGER, stil: STIL_CMPLZ, csp: CSP_URMARIRE, coada: '<template id="ax-cmplz-sablon">' + BANNER_CMPLZ + '</template>\n',
    date: Object.assign({}, DATE_IMPLICITE, { complianz: CONFIG_CMPLZ, ax_urmarire: URMARIRE }) },
  // Pluginul statistici: scriptul lui la sfârșitul slotului final (cum îl pune cadrul cu pluginul pornit), configurația în ax-date.
  statistici: { final: finalStatistici(), date: Object.assign({}, DATE_IMPLICITE, { ax_statistici: { t: 'pagina', n: true, q: 's' } }) },
  'statistici-fara-dnt': { final: finalStatistici(), date: Object.assign({}, DATE_IMPLICITE, { ax_statistici: { t: 'pagina', n: false, q: 'q' } }) },
  'statistici-fara-date': { final: finalStatistici() },
  'statistici-dublu': { final: finalStatistici().concat(finalStatistici()), date: Object.assign({}, DATE_IMPLICITE, { ax_statistici: { t: 'acasa', n: true, q: 's' } }) },
};

// ---------------------------------------------------------------------------------------------------------------------
// Serverul de probă
// ---------------------------------------------------------------------------------------------------------------------
const server = { intarzieri: {} };
const TIPURI = { '.js': 'text/javascript; charset=utf-8', '.css': 'text/css; charset=utf-8', '.json': 'application/json', '.png': 'image/png' };

function trimite(res, cod, tip, corp, csp) {
  const antete = { 'Content-Type': tip, 'X-Content-Type-Options': 'nosniff', 'Cache-Control': 'max-age=600' };
  if (csp) {
    antete['Content-Security-Policy'] = csp;
  }
  res.writeHead(cod, antete);
  res.end(corp);
}

function fisierSub(radacina, rel) {
  const cale = path.resolve(radacina, '.' + path.sep + rel);
  if (!cale.startsWith(radacina + path.sep) || !fs.existsSync(cale) || !fs.statSync(cale).isFile()) {
    return null;
  }
  return cale;
}

function raspunde(u, res) {
  let m = u.pathname.match(/^\/(pagina|gazda)\/([a-z0-9-]+)$/);
  if (m && PAGINI[m[2]]) {
    const html = m[1] === 'pagina' ? pagina(PAGINI[m[2]]) : gazda(m[2], PAGINI[m[2]]);
    return trimite(res, 200, 'text/html; charset=utf-8', html, m[1] === 'pagina' ? (PAGINI[m[2]].csp || CSP_SITE) : CSP_GAZDA);
  }
  m = u.pathname.match(/^\/(assets\/compat|fixturi)\/([A-Za-z0-9/._-]+)$/);
  if (m) {
    const cale = fisierSub(m[1] === 'fixturi' ? FIXTURI : COMPAT, m[2]);
    const tip = TIPURI[path.extname(m[2])];
    if (cale && tip) {
      return trimite(res, 200, tip, fs.readFileSync(cale), CSP_SITE);
    }
  }
  return trimite(res, 404, 'text/plain; charset=utf-8', 'nu există', CSP_SITE);
}

// Serverul formularelor de probă (contractul App\Support\FormularCapturat): cu X-Ax-Formular: 1, JSON după numele trimis; fără
// antet (trimiterea nativă), pagina cu rezultatul. Fiecare POST e notat în formulareTrimise.
function formularProba(req, res) {
  const bucati = [];
  req.on('data', (b) => bucati.push(b));
  req.on('end', () => {
    const corp = Buffer.concat(bucati).toString('utf8');
    const campuri = [];
    const valori = {};
    const rx = /name="([^"]+)"\r\n\r\n([\s\S]*?)\r\n--/g;
    let m;
    while ((m = rx.exec(corp)) !== null) {
      campuri.push(m[1]);
      valori[m[1]] = m[2];
    }
    if (/application\/x-www-form-urlencoded/.test(String(req.headers['content-type'] || ''))) {
      for (const [k, v] of new URLSearchParams(corp)) {
        campuri.push(k);
        valori[k] = v;
      }
    }
    const json = req.headers['x-ax-formular'] === '1';
    const nume = valori.et_pb_contact_nume_0 || valori.et_pb_contact_nume_1 || (/et_pb_contact_nume_[01]=([^&]*)/.exec(corp) || [])[1] || '';
    formulareTrimise.push({ json, nume, campuri, tip: String(req.headers['content-type'] || '').split(';')[0], fetchSite: req.headers['sec-fetch-site'] || null });
    const js = (cod, o) => trimite(res, cod, 'application/json; charset=utf-8', JSON.stringify(o));
    if (!json) {
      return trimite(res, 200, 'text/html; charset=utf-8', '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Rezultat</title></head><body><p id="rezultat-nativ">'
        + 'Pagina cu rezultatul (trimiterea nativă)</p></body></html>', CSP_SITE);
    }
    const r = {
      Eroare: () => js(200, { stare: 'eroare', mesaje: ['Adresă de email nevalidă.'], campuri: ['email'] }),
      Limita: () => js(429, { stare: 'eroare', mesaje: ['Ai trimis prea multe mesaje într-un timp scurt. Încearcă din nou mai târziu.'], campuri: [] }),
      Html: () => trimite(res, 200, 'text/html; charset=utf-8', '<!DOCTYPE html><p>nu e JSON</p>', CSP_SITE),
      Redirect: () => js(200, { stare: 'trimis', mesaje: ['Mulțumim!'], campuri: [], redirect: '/pagina/baza' }),
      RedirectAlt: () => js(200, { stare: 'trimis', mesaje: ['Mulțumim!'], campuri: [], redirect: 'https://alt.example/x' }),
      Injectie: () => js(200, { stare: 'trimis', mesaje: ['<img src=x onerror=alert(1)><b>gros</b>'], campuri: [] }),
      Lent: () => setTimeout(() => js(200, { stare: 'trimis', mesaje: ['Îți mulțumim că ne-ai contactat'], campuri: [] }), 700),
    }[nume];
    return r ? r() : js(200, { stare: 'trimis', mesaje: ['Îți mulțumim că ne-ai contactat'], campuri: [] });
  });
}

// Serverul abonării de probă (contractul App\\Support\\AbonareCapturata, POST /_andaxi/abonare/<n>): răspunsul după adresa trimisă; fiecare
// cerere e notată în abonariTrimise (n, câmpurile, valorile, Sec-Fetch-Site).
const abonariTrimise = [];
function abonareProba(req, res, n) {
  const bucati = [];
  req.on('data', (b) => bucati.push(b));
  req.on('end', () => {
    const corp = Buffer.concat(bucati).toString('utf8');
    const valori = {};
    const rx = /name="([^"]+)"\r\n\r\n([\s\S]*?)\r\n--/g;
    let m;
    while ((m = rx.exec(corp)) !== null) {
      valori[m[1]] = m[2];
    }
    abonariTrimise.push({ n, valori, tip: String(req.headers['content-type'] || '').split(';')[0], fetchSite: req.headers['sec-fetch-site'] || null });
    const js = (cod, o) => trimite(res, cod, 'application/json; charset=utf-8', JSON.stringify(o));
    const email = String(valori.et_pb_signup_email || '');
    if (email.startsWith('eroare@')) {
      return js(200, { error: 'Adresa nu poate fi abonată acum.' });
    }
    if (email.startsWith('fals@')) {
      return js(200, false);
    }
    if (email.startsWith('html@')) {
      return trimite(res, 200, 'text/html; charset=utf-8', '<!DOCTYPE html><p>nu e JSON</p>', CSP_SITE);
    }
    if (email.startsWith('cod500@')) {
      return js(500, { success: true });
    }
    if (email.startsWith('lent@')) {
      return setTimeout(() => js(200, { success: true }), 700);
    }
    return js(200, { success: true });
  });
}

// Punctul de primire al statisticilor (contractul POST /api/statistici): fiecare corp, cu antetele lui, în statisticiPrimite; 204.
const statisticiPrimite = [];
const srv = http.createServer((req, res) => {
  const u = new URL(req.url, 'http://127.0.0.1');
  if (req.method === 'POST' && u.pathname === '/pagina/formular') {
    return formularProba(req, res);
  }
  const abonare = req.method === 'POST' ? u.pathname.match(/^\/_andaxi\/abonare\/(\d{1,3})$/) : null;
  if (abonare) {
    return abonareProba(req, res, Number(abonare[1]));
  }
  if (req.method === 'POST' && u.pathname === '/api/statistici') {
    const bucati = [];
    req.on('data', (b) => bucati.push(b));
    req.on('end', () => {
      statisticiPrimite.push({ corp: Buffer.concat(bucati).toString('utf8'), tip: String(req.headers['content-type'] || ''), origine: req.headers.origin || null,
        cookie: req.headers.cookie || null });
      res.writeHead(204, { 'Cache-Control': 'no-store' });
      res.end();
    });
    return undefined;
  }
  if (req.method !== 'GET') {
    return trimite(res, 405, 'text/plain; charset=utf-8', 'doar GET');
  }
  setTimeout(() => raspunde(u, res), server.intarzieri[u.pathname] || 0);
});

// ---------------------------------------------------------------------------------------------------------------------
// Browserul
// ---------------------------------------------------------------------------------------------------------------------
let BAZA = '';
// Un 404 pe o foaie: cu nosniff (ca pe site), Chromium scrie refuzul tipului MIME în locul rândului despre 404.
const ERORI_ASTEPTATE = /Failed to load resource: the server responded with a status of 404|Refused to apply style from .* because its MIME type/;
// Singurul rând de consolă al runtime-ului: refuzul lui ax-date.
const REFUZ_AX_DATE = /^axCompat: ax-date /;

async function deschide(browser, o) {
  o = o || {};
  server.intarzieri = o.intarzieri || {};
  const context = await browser.newContext({ userAgent: o.ua || UA.chromeWin, viewport: o.viewport || { width: 1440, height: 900 },
    isMobile: !!o.isMobile, hasTouch: !!o.hasTouch, javaScriptEnabled: o.js !== false, deviceScaleFactor: 1, reducedMotion: o.reducedMotion || 'no-preference' });
  const ev = { erori: [], consola: [], refuzuri: [], straine: [], cereri: [] };
  await context.route('**/*', (ruta) => {
    const url = ruta.request().url();
    if (url.startsWith(BAZA + '/')) {
      ev.cereri.push(url.slice(BAZA.length));
      return ruta.continue();
    }
    ev.straine.push(url);
    if (o.straineJs && /^https:\/\//.test(url) && ruta.request().resourceType() === 'script') {
      return ruta.fulfill({ status: 200, contentType: 'text/javascript; charset=utf-8', body: '/* tracker de probă */' });
    }
    return ruta.abort();
  });
  if (o.init) {
    await context.addInitScript(o.init);
  }
  if (o.ceas) {
    await context.clock.setFixedTime(new Date(o.ceas));
  }
  const page = await context.newPage();
  page.on('pageerror', (e) => ev.erori.push(String(e && e.message ? e.message : e)));
  page.on('console', (msg) => {
    if (msg.type() === 'warning' && REFUZ_AX_DATE.test(msg.text())) {
      ev.refuzuri.push(msg.text());
    } else if ((msg.type() === 'error' || msg.type() === 'warning') && !(o.permise && o.permise.test(msg.text()))) {
      ev.consola.push(msg.type() + ': ' + msg.text());
    }
  });
  await page.goto(BAZA + o.cale, { waitUntil: 'load', timeout: 20000 });
  for (const cadru of o.js === false ? [] : o.cadre || [null]) {
    const f = cadru ? page.frame({ name: cadru }) : page.mainFrame();
    if (f) {
      await f.waitForFunction(() => window.__axProba && window.__axProba.load >= 0, null, { timeout: 20000 }).catch(() => {});
      if (o.conditie) {
        await f.waitForFunction(o.conditie, null, { timeout: 20000 }).catch(() => {});
      }
    }
  }
  await page.waitForTimeout(o.asteptare || 250);
  return { context, page, ev };
}

const cadru = (page, nume) => (nume ? page.frame({ name: nume }) : page.mainFrame());

/** Starea paginii, citită în cadrul ei (după scripturi). */
async function stare(f) {
  return f.evaluate((asteptata) => {
    const ax = window.axCompat || null;
    const P = window.__axProba || null;
    const p = document.querySelector('.proba-tarziu');
    const cs = p ? getComputedStyle(p) : null;
    const clase = (el) => (el ? Array.from(el.classList) : null);
    const structura = {};
    Object.keys(asteptata).forEach((sel) => {
      structura[sel] = clase(document.querySelector(sel));
    });
    const subsol = document.querySelector('.et_pb_row_0_tb_footer');
    const antet = document.querySelector('.et_pb_row_1_tb_header');
    const pictura = performance.getEntriesByName('first-contentful-paint')[0];
    const fit = document.querySelectorAll('[id="fit-vids-style"]');
    const dg = document.querySelectorAll('.dg-carousel-lightbox');
    const single = document.querySelector('.et_pb_column_2');
    const interior = document.querySelector('.et_pb_column_inner_0');
    return {
      origine: self.origin,
      htmlClass: document.documentElement.getAttribute('class'),
      bodyClass: document.body.getAttribute('class'),
      bodyStyle: document.body.getAttribute('style'),
      fcp: pictura ? Math.round(pictura.startTime * 10) / 10 : null,
      ax: ax ? { versiune: ax.versiune, dateValide: ax.dateValide(), diagnostic: ax.diagnostic(), tarziu: ax.tarziu ? ax.tarziu.stare() : null,
        clase: ax.claseUa ? ax.claseUa.clase : 'lipsa' } : null,
      P: P ? JSON.parse(JSON.stringify(P)) : null,
      linkuri: Array.prototype.map.call(document.querySelectorAll('link'), (l) => ({ id: l.id, rel: l.getAttribute('rel'), href: l.getAttribute('href'),
        tarziu: l.hasAttribute('data-ax-tarziu'), inainte: l.previousElementSibling ? l.previousElementSibling.id : null,
        dupa: l.nextElementSibling ? l.nextElementSibling.id : null, inHead: l.parentNode === document.head })),
      foi: Array.prototype.map.call(document.styleSheets, (s) => (s.ownerNode && s.ownerNode.id) || '?'),
      hrefFoi: Array.prototype.map.call(document.styleSheets, (s) => (s.href ? s.href.replace(/^[a-z]+:\/\/[^/]+/, '') : null)),
      stil: cs ? { tarziu: cs.marginLeft, tarziu2: cs.paddingRight, dinamic: cs.paddingLeft, amanat: cs.marginRight, inainte: cs.marginBottom,
        ordine: cs.color } : null,
      structura,
      subsolStyle: subsol ? subsol.getAttribute('style') : 'lipsa',
      antetStyle: antet ? antet.getAttribute('style') : 'lipsa',
      stilStructura: { single: single ? getComputedStyle(single).paddingTop : null, interior: interior ? getComputedStyle(interior).paddingBottom : null },
      fitVids: { numar: fit.length, ultimulDinHead: !!document.head.lastElementChild && document.head.lastElementChild.id === 'fit-vids-style',
        nod: fit.length ? fit[0].nodeName : null, text: fit.length ? fit[0].textContent : null },
      dg: { numar: dg.length, ultimulDinCorp: !!document.body.lastElementChild && document.body.lastElementChild.classList.contains('dg-carousel-lightbox'),
        marcaj: dg.length ? dg[0].outerHTML : null, afisare: dg.length ? getComputedStyle(dg[0]).display : null },
      rt: performance.getEntriesByType('resource').map((e) => ({ nume: e.name.replace(/^[a-z]+:\/\/[^/]+/, ''), sfarsit: e.responseEnd })),
    };
  }, STRUCTURA_ASTEPTATA);
}

/** DOM-ul de după scripturi, cu mutațiile așteptate ale pieselor întoarse (ca să-l comparăm cu DOM-ul fără JS). */
async function domIntors(f) {
  return f.evaluate(() => {
    const c = document.documentElement.cloneNode(true);
    const scoateClasa = (el, k) => {
      el.classList.remove(k);
      if (el.getAttribute('class') === '') {
        el.removeAttribute('class');
      }
    };
    scoateClasa(c, 'js');
    c.querySelectorAll('link[data-ax-tarziu]').forEach((l) => l.setAttribute('rel', 'preload'));
    c.querySelectorAll('link[id="et-dynamic-late-css"], style[id="fit-vids-style"], .dg-carousel-lightbox').forEach((n) => n.remove());
    const corp = c.querySelector('body');
    const clase = window.axCompat && window.axCompat.claseUa && window.axCompat.claseUa.clase ? window.axCompat.claseUa.clase : [];
    clase.forEach((k) => corp.classList.remove(k));
    c.querySelectorAll('.et_pb_column_single').forEach((el) => scoateClasa(el, 'et_pb_column_single'));
    c.querySelectorAll('.et-last-child').forEach((el) => scoateClasa(el, 'et-last-child'));
    c.querySelectorAll('.et_pb_row_inner, .et_pb_row').forEach((el) => Array.from(el.classList).filter((k) => /^et_pb_row_[0-9]+-[0-9]+(_[0-9]+-[0-9]+)+$/.test(k))
      .forEach((k) => scoateClasa(el, k)));
    c.querySelectorAll('.et_pb_row_0_tb_footer, .et_pb_row_1_tb_header, body').forEach((el) => {
      el.style.removeProperty('display');
      el.style.removeProperty('z-index');
      if (el.getAttribute('style') === '') {
        el.removeAttribute('style');
      }
    });
    return c.outerHTML;
  });
}

const curate = (ev, s, refuzuri) => ev.erori.length === 0 && ev.consola.length === 0 && ev.straine.length === 0 && s.P && s.P.erori.length === 0
  && s.P.csp.length === 0 && ev.refuzuri.length === (refuzuri || 0);
const detaliiCurate = (ev, s) => ({ erori: ev.erori, consola: ev.consola, refuzuri: ev.refuzuri, straine: ev.straine, eroriPagina: s.P && s.P.erori,
  csp: s.P && s.P.csp });
const link = (s, id) => s.linkuri.find((l) => l.id === id) || null;
const linkuriTarziu = (s) => s.linkuri.filter((l) => l.tarziu);
const late = (s) => s.linkuri.filter((l) => l.id === 'et-dynamic-late-css');
const mutatie = (s, tinta, atr) => s.P.jurnal.filter((j) => j.fel === 'atribut' && j.tinta === tinta && j.atribut === atr);
const ORDINE_BAZA = ['f:loading', 'a:true:true', 'b', 'd', 'e', 'c:complete'];
const FOI_BAZA = ['proba-global-css', 'global-styles-inline-css', 'divi-style-inline-inline-css', 'et-dynamic-late-css',
  'divi-dynamic-critical-inline-css', 'divi-dynamic-late-css', 'divi-dynamic-css', 'et-critical-inline-css',
  'et-core-unified-deferred-7-cached-inline-styles', 'fit-vids-style'];
const DIAG_BAZA = ['modul refuzat: Proba Rea', 'modul refuzat: proba-g', 'modul refuzat: proba-h', 'modulul proba-b: proba: modul care aruncă'];

/** Nicio mutație a modulelor de după slotul cap: nici clasele UA, nici structura, nici fit-vids, nici containerul dg, nici foaia late. */
function faraModule(s, lateMaxim) {
  return s.P.ordine.length === 0 && s.bodyClass === BODY_SERVER && late(s).length <= (lateMaxim || 0) && s.fitVids.numar === 0 && s.dg.numar === 0
    && s.subsolStyle === null && s.antetStyle === null && s.bodyStyle === null && Object.keys(STRUCTURA_ASTEPTATA).every((sel) => s.structura[sel] && !s.structura[sel].some((k) => /^et_pb_column_single$|^et-last-child$|^et_pb_row_[0-9]+-/.test(k)));
}

function primaDiferenta(a, b) {
  let i = 0;
  while (i < a.length && i < b.length && a[i] === b[i]) {
    i++;
  }
  return { la: i, dupaScripturi: a.slice(Math.max(0, i - 80), i + 120), faraJs: b.slice(Math.max(0, i - 80), i + 120) };
}

// ---------------------------------------------------------------------------------------------------------------------
// Verificările
// ---------------------------------------------------------------------------------------------------------------------
function verificaManifestul() {
  scrie('== Manifestul sloturilor (divi4/v1/sloturi.json) și fișierele runtime-ului');
  const pluginuri = manifest.pluginuri && typeof manifest.pluginuri === 'object' ? manifest.pluginuri : {};
  const seturi = manifest.seturi && typeof manifest.seturi === 'object' && !Array.isArray(manifest.seturi) ? manifest.seturi : {};
  const caiSeturi = [].concat(...Object.values(seturi).map((l) => (Array.isArray(l) ? l : [l])));
  const cai = [].concat(manifest.cap || [], manifest.final || [], Object.values(pluginuri), caiSeturi);
  verifica('pluginuri: scriptul pluginului statistici (comun/v1/statistici.js), nu și în sloturi (îl adaugă cadrul doar cu pluginul pornit)',
    egal(pluginuri, { statistici: 'comun/v1/statistici.js' }) && !(manifest.final || []).includes('comun/v1/statistici.js'), manifest.pluginuri);
  verifica('sloturi.json: format 1, runtime divi4@1, cap și final liste nevide de căi', manifest.format === 1 && manifest.runtime === 'divi4@1'
    && Array.isArray(manifest.cap) && Array.isArray(manifest.final) && manifest.cap.length > 0 && cai.every((c) => typeof c === 'string'), manifest);
  // Seturile (pista A a mutării unui site WooCommerce, docs/MAGAZIN-WC.md): grupurile de module în plus, puse de cadru la sfârșitul
  // slotului final doar pe site-urile a căror temă le cere (tema.json → runtime_seturi); niciunul în cap sau în final.
  verifica('seturi: comportament (pista C), magazin_wc (G, H, L), calendar (K), cu modulele lor; niciunul în cap, în final sau la pluginuri',
    egal(Object.keys(seturi), ['comportament', 'magazin_wc', 'calendar'])
    && egal(seturi.comportament, ['comun/v1/comutatoare.js', 'divi4/v1/salvattore.js', 'divi4/v1/video-fundal.js', 'divi4/v1/audio.js', 'divi4/v1/abonare.js'])
    && egal(seturi.magazin_wc, ['wc/v1/cos-plutitor.js', 'wc/v1/cos.js', 'wc/v1/checkout.js', 'wc/v1/selectie.js', 'wc/v1/cont.js', 'wc/v1/stripe-oc.js'])
    && egal(seturi.calendar, ['wcpc/v1/calendar.js'])
    && caiSeturi.every((c) => !(manifest.cap || []).includes(c) && !(manifest.final || []).includes(c) && !Object.values(pluginuri).includes(c)), seturi);
  const rele = cai.filter((c) => !/^(comun|divi4|wc|wcpc)\/v[0-9]+\/[a-z0-9-]+\.js$/.test(c) || !fisierSub(COMPAT, c));
  verifica('fiecare cale e un fișier .js existent din public/assets/compat/<comun|divi4|wc|wcpc>/vN/ (fără „..”)', rele.length === 0, rele);
  verifica('nicio cale de două ori', new Set(cai).size === cai.length, cai);
  verifica('cap începe cu comun/v1/incarcare.js, urmat de comun/v1/tarziu.js; în final: clase-ua, apoi fit-vids, structura, dg-lightbox (ordinea OBS-01)',
    manifest.cap[0] === 'comun/v1/incarcare.js' && manifest.cap[1] === 'comun/v1/tarziu.js'
    && egal(manifest.final.slice(0, 4), ['comun/v1/clase-ua.js', 'divi4/v1/fit-vids.js', 'divi4/v1/structura.js', 'divi4/v1/dg-lightbox.js']), manifest);
  const toate = [];
  for (const dosar of fs.readdirSync(COMPAT)) {
    for (const v of fs.existsSync(path.join(COMPAT, dosar)) ? fs.readdirSync(path.join(COMPAT, dosar)) : []) {
      const d = path.join(COMPAT, dosar, v);
      if (fs.statSync(d).isDirectory()) {
        fs.readdirSync(d).filter((x) => x.endsWith('.js')).forEach((x) => toate.push(dosar + '/' + v + '/' + x));
      }
    }
  }
  const uitate = toate.filter((c) => !cai.includes(c));
  verifica('fiecare .js din public/assets/compat/*/vN/ e în manifest (niciun modul uitat)', uitate.length === 0, uitate);
  const sintaxa = [];
  const interzise = [];
  const consola = {};
  const INTERZIS = new RegExp(['\\beval\\s*\\(', '\\bnew\\s+Function\\b', '\\bFunction\\s*\\(', '\\.innerHTML\\b', '\\.outerHTML\\b',
    'insertAdjacentHTML', 'createContextualFragment', 'DOMParser', 'document\\.write', '\\.srcdoc\\b', 'setAttribute\\(\\s*[\'"]on',
    '\\bimport\\s*\\(', 'document\\.domain', '\\bsetTimeout\\s*\\(\\s*[\'"]', '\\bsetInterval\\s*\\(\\s*[\'"]'].join('|'));
  for (const c of toate) {
    const cod = fs.readFileSync(path.join(COMPAT, c), 'utf8');
    try {
      new vm.Script(cod, { filename: c });
    } catch (e) {
      sintaxa.push(c + ': ' + e.message);
    }
    const faraComentarii = cod.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
    const g = faraComentarii.match(INTERZIS);
    if (g) {
      interzise.push(c + ': ' + g[0]);
    }
    consola[c] = (faraComentarii.match(/\bconsole\s*\.\s*[a-z]+\s*\(/g) || []).length;
  }
  verifica('fiecare fișier al runtime-ului se parsează', sintaxa.length === 0, sintaxa);
  verifica('fără eval/Function, fără HTML construit (innerHTML/outerHTML/insertAdjacentHTML/DOMParser/document.write/srcdoc), fără '
    + 'handlere puse din cod, fără import dinamic, fără timere din text', interzise.length === 0, interzise);
  verifica('consola: un singur apel, în incarcare.js (refuzul lui ax-date); niciunul în celelalte',
    Object.keys(consola).every((c) => consola[c] === (c === 'comun/v1/incarcare.js' ? 1 : 0)), consola);
}

async function verificaBaza(browser) {
  scrie('== incarcare + tarziu + clase-ua + structura + fit-vids + dg-lightbox pe pagina de bază (Chrome desktop, 1440): late.css întârziat 400 ms');
  const { context, page, ev } = await deschide(browser, { cale: '/pagina/baza', intarzieri: { '/fixturi/css/late.css': 400 } });
  const s = await stare(page.mainFrame());
  verifica('fără erori, fără consolă, fără încălcări CSP (blocul speculationrules inclus), nicio cerere spre altă gazdă', curate(ev, s), detaliiCurate(ev, s));
  const iJs = s.P.jurnal.findIndex((j) => j.fel === 'atribut' && j.tinta === 'html' && j.atribut === 'class' && /(^| )js( |$)/.test(j.nou || ''));
  const iBody = s.P.jurnal.findIndex((j) => j.fel === 'nod' && j.tinta === 'body');
  verifica('<html class="js"> pus din head, înaintea parsării lui <body>', s.htmlClass === 'js' && iJs >= 0 && iBody > iJs, { htmlClass: s.htmlClass, iJs, iBody });
  verifica('axCompat: versiunea comun/v1, ax-date valid', s.ax && s.ax.versiune === 'comun/v1' && s.ax.dateValide === true, s.ax);
  verifica('diagnosticul: doar cele trei înregistrări refuzate (nume, moment, funcție) și modulul care aruncă', s.ax && egal(s.ax.diagnostic, DIAG_BAZA), s.ax && s.ax.diagnostic);
  verifica('modulele: imediat la înregistrare, apoi la DOM gata în ordinea înregistrării (clase-ua înaintea modulelor din final, '
    + 'unul înregistrat dintr-altul pornește pe loc, cel care aruncă nu le oprește pe celelalte), apoi la load; dublura ignorată',
  egal(s.P.ordine, ORDINE_BAZA) && s.P.dublu === false && egal(s.P.refuzate, [false, false, false]), { ordine: s.P.ordine, dublu: s.P.dublu, refuzate: s.P.refuzate });
  verifica('date(): o copie (modificarea ei nu ajunge la următoarea), textul scăpat întors exact', s.P.copie && egal(s.P.copie.lista, [1, 2, 3])
    && s.P.copie.text === '<b> & </script>', s.P.copie);
  const lt = linkuriTarziu(s);
  verifica('cele trei link[data-ax-tarziu]: rel=stylesheet, la locul lor, cu atributul păstrat', lt.length === 3 && lt.every((l) => l.rel === 'stylesheet' && l.inHead)
    && egal(lt.map((l) => l.id), ['divi-dynamic-late-css', 'divi-dynamic-css', 'et-core-unified-deferred-7-cached-inline-styles']), lt);
  verifica('foaia întârziată era încă preload la DOMContentLoaded (trecerea așteaptă load-ul foii, ca pe live)',
    Array.isArray(s.P.laDcl) && s.P.laDcl.includes('divi-dynamic-late-css=preload'), s.P.laDcl);
  const incarcari = s.P.linkuri.filter((l) => l.id === 'divi-dynamic-late-css' && l.fel === 'load');
  const trecere = mutatie(s, 'link#divi-dynamic-late-css', 'rel').find((j) => j.nou === 'stylesheet');
  const rtLate = s.rt.find((r) => r.nume === '/fixturi/css/late.css?ver=4.27.4');
  verifica('trecerea pe stylesheet vine la load-ul foii (după sfârșitul cererii ei), nu înainte', incarcari.length >= 1 && incarcari[0].rel === 'preload'
    && trecere && rtLate && trecere.t >= incarcari[0].t && trecere.t + 1 >= rtLate.sfarsit, { incarcari, trecere, rtLate });
  const l = late(s);
  verifica('link#et-dynamic-late-css din `file`: unul, rel=stylesheet, href exact, imediat după divi-style-inline-inline-css și înaintea '
    + 'lui divi-dynamic-critical-inline-css', l.length === 1 && l[0].rel === 'stylesheet' && l[0].href === '/fixturi/css/late.css'
    && l[0].inainte === 'divi-style-inline-inline-css' && l[0].dupa === 'divi-dynamic-critical-inline-css', l);
  const nodLate = s.P.jurnal.find((j) => j.fel === 'nod' && j.tinta === 'link#et-dynamic-late-css');
  verifica('foaia late se inserează înainte de DOMContentLoaded și cel târziu la prima desenare (OBS-01), nu din slotul cap',
    nodLate && s.P.lateLaDcl === true && s.fcp !== null && nodLate.t <= s.fcp && s.P.axLaDcl === true, { nodLate, laDcl: s.P.lateLaDcl, fcp: s.fcp });
  verifica('ordinea CSSOM (cascada): ca în document, cu foaia late de două ori (cu și fără ?ver) și fit-vids-style ultima', egal(s.foi, FOI_BAZA)
    && s.hrefFoi.filter((h) => h && h.startsWith('/fixturi/css/late.css')).length === 2, { foi: s.foi, href: s.hrefFoi });
  verifica('stilurile calculate: foile târzii aplicate, cascada cu late.css după critic', s.stil && s.stil.tarziu === '11px' && s.stil.dinamic === '22px'
    && s.stil.amanat === '33px' && s.stil.ordine === 'rgb(1, 1, 1)', s.stil);
  verifica('foaia fără ?ver cerută o dată, ca pe live (aceeași foaie sub două adrese)', ev.cereri.filter((c) => c === '/fixturi/css/late.css').length === 1
    && ev.cereri.filter((c) => c === '/fixturi/css/late.css?ver=4.27.4').length === 1, ev.cereri);
  verifica('axCompat.tarziu.stare(): 3 aplicate, 0 așteptate, 0 eșuate, foaia inserată', s.ax && s.ax.tarziu && s.ax.tarziu.total === 3 && s.ax.tarziu.aplicate === 3
    && s.ax.tarziu.asteptate === 0 && s.ax.tarziu.esuate === 0 && egal(s.ax.tarziu.inserate, ['/fixturi/css/late.css']) && s.ax.tarziu.preload === true, s.ax && s.ax.tarziu);
  const claseUa = mutatie(s, 'body', 'class');
  verifica('<body>: clasele serverului, apoi `chrome` (UA de Chrome desktop, observat), puse înainte de DOMContentLoaded; fără style pe <body>',
    s.bodyClass === BODY_SERVER + ' chrome' && s.ax && egal(s.ax.clase, ['chrome']) && claseUa.length >= 1 && claseUa.every((j) => j.t < s.P.dcl)
    && s.bodyStyle === null, { body: s.bodyClass, claseUa, dcl: s.P.dcl, style: s.bodyStyle });
  const nodFit = s.P.jurnal.find((j) => j.fel === 'nod' && j.tinta === 'style#fit-vids-style');
  const nodDg = s.P.jurnal.find((j) => j.fel === 'nod' && j.parinte === 'body' && j.tinta === 'div');
  const claseStructura = s.P.jurnal.filter((j) => j.fel === 'atribut' && j.atribut === 'class' && /et_pb_column_single|et_pb_row_[0-9]+-|et-last-child/.test(j.nou || ''));
  const stilStructura = s.P.jurnal.filter((j) => j.fel === 'atribut' && j.atribut === 'style' && /z-index/.test(j.nou || ''));
  verifica('momentele OBS-01: fit-vids, structura (clasele și z-index-urile) și containerul dg într-o sarcină după DOMContentLoaded (nu în '
    + 'handlerele lui), fit-vids primul',
    nodFit && nodDg && claseStructura.length === 6 && stilStructura.length === 2 && [nodFit, nodDg].concat(claseStructura, stilStructura).every((j) => j.t >= s.P.dcl)
    && claseStructura.every((j) => j.t >= nodFit.t) && s.P.moduleLaDcl === false, { dcl: s.P.dcl, laDcl: s.P.moduleLaDcl, nodFit, nodDg, claseStructura, stilStructura });
  // structura (clase-structura.md)
  const struct = Object.keys(STRUCTURA_ASTEPTATA).filter((sel) => {
    const el = s.structura[sel];
    if (!el) {
      return true;
    }
    const adaugate = STRUCTURA_ASTEPTATA[sel];
    const coada = el.slice(el.length - adaugate.length);
    return !egal(coada, adaugate) || el.some((k, i) => i < el.length - adaugate.length && /^et_pb_column_single$|^et-last-child$|^et_pb_row_[0-9]+-/.test(k));
  });
  verifica('structura: et_pb_column_single pe coloanele de lângă o coloană „specialty” (antet și conținut), et_pb_row_<mărimi> pe '
    + 'rândurile interioare din conținut cu ≥ 2 coloane cu mărime (nu în antet, nu în subsol, nu cu o coloană fără mărime) și pe rândul '
    + '„specialty” din antet (et_pb_row_1-4_3-4), dar nu pe cel din conținut (OBS-04, și cu et_pb_gutters1), et-last-child din lista '
    + 'ax_structura; fiecare la sfârșitul atributului class', struct.length === 0, { gresite: struct, structura: s.structura });
  verifica('structura: rândul „specialty” din antet și rândul subsolului cu style="z-index: 3;"; efectul în stilurile calculate (umplutura 7px, 8px)',
    s.subsolStyle === 'z-index: 3;' && s.antetStyle === 'z-index: 3;' && s.stilStructura.single === '7px' && s.stilStructura.interior === '8px',
    { subsol: s.subsolStyle, antet: s.antetStyle, stil: s.stilStructura });
  verifica('fit-vids: un <style id="fit-vids-style">, doar cu id, ultimul din head, cu regulile observate (comparat pe reguli, nu pe text)',
    s.fitVids.numar === 1 && s.fitVids.nod === 'STYLE' && s.fitVids.ultimulDinHead && typeof s.fitVids.text === 'string'
    && JSON.stringify(REGULI_CSS.formaReguli(s.fitVids.text)) === JSON.stringify(FIT_VIDS_REGULI), s.fitVids);
  // Testul formei pe reguli (decizia coordonatorului): aceleași reguli scrise altfel trec, o declarație schimbată pică.
  verifica('comparația pe reguli: spațiile, ordinea, „;” final, #abc/#aabbcc și 0px/0 nu contează; o declarație schimbată, da',
    REGULI_CSS.egalePeReguli('.a{color:#ABC;margin:0px;padding:1px 0;}.b,.c{top:0}', '.c, .b { top: 0px }\n.a { padding: 1px 0px; margin: 0; color: #aabbcc }')
    && !REGULI_CSS.egalePeReguli('.a{color:#abc;margin:0}', '.a{color:#abd;margin:0}') && !REGULI_CSS.egalePeReguli('.a{top:0}', '.a{top:0;left:0}')
    && REGULI_CSS.formaReguli('@media print{.a{top:0}}') === null);
  verifica('dg-lightbox: un singur container, ultimul copil al lui <body>, cu exact marcajul observat, ascuns de CSS', s.dg.numar === 1
    && s.dg.ultimulDinCorp && s.dg.marcaj === DG_MARCAJ && s.dg.afisare === 'none', s.dg);
  verifica('fără cereri în plus: pagina o dată, poza cu src gol a containerului nu cere nimic', ev.cereri.filter((c) => c === '/pagina/baza').length === 1
    && ev.cereri.every((c) => c !== '' && c !== '/'), ev.cereri);
  const util = await page.evaluate(() => {
    const ax = window.axCompat;
    const loc = ax.stocare('local');
    const ses = ax.stocare('sesiune');
    return { scrisCookie: ax.cookie.scrie('axproba=1; path=/'), cookie: ax.cookie.citeste(), disponibila: loc.disponibila,
      scris: loc.scrie('axproba', 'v'), citit: loc.citeste('axproba'), sters: loc.sterge('axproba'), dupa: loc.citeste('axproba'),
      sesiune: ses.disponibila && ses.scrie('k', 1) && ses.citeste('k') === '1' && ses.sterge('k') };
  });
  verifica('cookie și stocare pe o pagină obișnuită: scriu, citesc, șterg', util.scrisCookie === true && /(^|; )axproba=1(;|$)/.test(util.cookie)
    && util.disponibila === true && util.scris === true && util.citit === 'v' && util.sters === true && util.dupa === null && util.sesiune === true, util);
  const adrese = [['https://cdn.example/x.css', true], ['HTTPS://cdn.example/x.css', true], ['/fixturi/css/late.css', true], ['late.css', true],
    ['?v=1', true], ['#sus', true], [BAZA + '/x.css', true], ['http://alt.example/x.css', false], ['//alt.example/x.css', false],
    ['/\\alt.example/x.css', false], ['\\\\alt.example/x.css', false], ['javascript:alert(1)', false], [' javascript:alert(1)', false],
    ['java\tscript:alert(1)', false], ['JAVASCRIPT:alert(1)', false], ['data:text/css,a{}', false], ['blob:' + BAZA + '/x', false],
    ['ftp://alt.example/x', false], ['http://127.0.0.1:1/x.css', false], ['', false], [7, false], [null, false], [{}, false]];
  const rez = await page.evaluate((a) => a.map(([x]) => window.axCompat.adresaSigura(x)), adrese);
  const gresite = adrese.filter(([x, astept], i) => rez[i] !== astept).map(([x]) => x);
  verifica('adresaSigura: https sau aceeași origine (relative, absolute pe aceeași gazdă și port); refuzate javascript:/data:/blob:/ftp:, '
    + '//altă-gazdă, /\\altă-gazdă, http spre altă gazdă sau alt port, ce nu e text', gresite.length === 0, gresite);
  // DOM-ul de după scripturi față de DOM-ul fără JS.
  const intors = await domIntors(page.mainFrame());
  const fara = await deschide(browser, { cale: '/pagina/baza', js: false });
  const domFara = await fara.page.evaluate(() => document.documentElement.outerHTML).catch((e) => 'EROARE: ' + e.message);
  verifica('DOM-ul după scripturi = DOM-ul fără JS + exact mutațiile așteptate (html.js, rel pe preload-uri, foaia late, clasele UA, '
    + 'structura, fit-vids-style, containerul dg)', intors === domFara, primaDiferenta(intors, domFara));
  await fara.context.close();
  const dupa = await page.evaluate(() => {
    const st = document.createElement('style');
    st.id = 'proba-mai-tarziu';
    document.head.appendChild(st);
    window.axCompat.fitVids.aplica();
    return Array.from(document.head.children).slice(-2).map((n) => n.id).concat([document.querySelectorAll('[id="fit-vids-style"]').length]);
  });
  verifica('un <style> pus în head după fit-vids (ca foile consimțământului) vine după el; fit-vids nu se mută și nu se dublează',
    egal(dupa, ['fit-vids-style', 'proba-mai-tarziu', 1]), dupa);
  await context.close();
  return s;
}

async function verificaMomenteleFoilor(browser) {
  scrie('== tarziu: foile dinaintea scriptului, 404, browserul fără preload');
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/inainte-venita', intarzieri: { '/assets/compat/comun/v1/incarcare.js': 500 } });
    const s = await stare(page.mainFrame());
    const inc = s.P.linkuri.find((l) => l.id === 'proba-inainte-css' && l.fel === 'load');
    const tr = mutatie(s, 'link#proba-inainte-css', 'rel').find((j) => j.nou === 'stylesheet');
    verifica('o foaie dinaintea slotului cap, venită înaintea runtime-ului (incarcare.js întârziat 500 ms): trecută pe stylesheet când '
      + 'rulează tarziu (din Resource Timing), înainte de DOM gata', curate(ev, s) && inc && inc.axGata === false && inc.rel === 'preload' && tr
      && tr.t < s.P.dcl && link(s, 'proba-inainte-css').rel === 'stylesheet' && s.foi[0] === 'proba-inainte-css' && s.stil.inainte === '44px',
    { inc, tr, dcl: s.P.dcl, foi: s.foi, ...detaliiCurate(ev, s) });
    await context.close();
  }
  {
    // Preload-urile nu țin pe loc load-ul ferestrei: se așteaptă foaia însăși.
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/inainte-in-curs', intarzieri: { '/fixturi/css/inainte.css': 900 },
      conditie: () => document.getElementById('proba-inainte-css').getAttribute('rel') === 'stylesheet' });
    const s = await stare(page.mainFrame());
    const inc = s.P.linkuri.find((l) => l.id === 'proba-inainte-css' && l.fel === 'load');
    const tr = mutatie(s, 'link#proba-inainte-css', 'rel').find((j) => j.nou === 'stylesheet');
    verifica('o foaie dinaintea slotului cap, încă în drum când rulează tarziu (întârziată 900 ms): trecută la load-ul ei, după DOM gata',
      curate(ev, s) && inc && inc.axGata === true && inc.rel === 'preload' && tr && tr.t >= inc.t && s.P.laDcl.includes('proba-inainte-css=preload')
      && link(s, 'proba-inainte-css').rel === 'stylesheet', { inc, tr, laDcl: s.P.laDcl, ...detaliiCurate(ev, s) });
    await context.close();
  }
  {
    // 404 cu text/plain și nosniff: Resource Timing dă status 0 (ca în previzualizarea cu origine opacă), deci tarziu o trece
    // pe încredere; foaia dă eroare ca stylesheet, iar linkul se întoarce pe preload, cum rămânea pe live.
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/inainte-lipsa', intarzieri: { '/assets/compat/comun/v1/incarcare.js': 400 },
      permise: ERORI_ASTEPTATE, asteptare: 500 });
    const s = await stare(page.mainFrame());
    const l = link(s, 'proba-inainte-lipsa-css');
    const mut = mutatie(s, 'link#proba-inainte-lipsa-css', 'rel').map((j) => j.nou);
    verifica('o foaie dinaintea slotului cap care a dat 404 înaintea runtime-ului (status ascuns): rămâne la final preload, eșuată; celelalte trec',
      curate(ev, s) && l && l.rel === 'preload' && s.ax.tarziu.esuate === 1 && s.ax.tarziu.aplicate === 3 && s.ax.tarziu.asteptate === 0
      && !s.foi.includes('proba-inainte-lipsa-css') && (egal(mut, ['stylesheet', 'preload']) || egal(mut, [])), { l, mut, tarziu: s.ax.tarziu, ...detaliiCurate(ev, s) });
    scrie('        (drumul: ' + (mut.length ? 'trecută după Resource Timing, apoi întoarsă pe preload la eroare' : 'statusul 404 văzut, netrecută') + ')');
    await context.close();
  }
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/lipsa', permise: ERORI_ASTEPTATE, asteptare: 600 });
    const s = await stare(page.mainFrame());
    verifica('o foaie care dă 404 rămâne preload (evenimentul error, ca pe live); celelalte trec; stare(): 1 eșuată',
      curate(ev, s) && link(s, 'proba-lipsa-css').rel === 'preload' && s.P.linkuri.some((l) => l.id === 'proba-lipsa-css' && l.fel === 'error')
      && s.ax.tarziu.esuate === 1 && s.ax.tarziu.aplicate === 3 && s.ax.tarziu.asteptate === 0, { lipsa: link(s, 'proba-lipsa-css'), tarziu: s.ax.tarziu, ...detaliiCurate(ev, s) });
    await context.close();
  }
  {
    const init = "(function(){var s=DOMTokenList.prototype.supports;DOMTokenList.prototype.supports=function(t){return String(t).toLowerCase()==='preload'?false:s.call(this,t);};})();";
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/fara-preload', init, intarzieri: { '/fixturi/css/late.css': 800 } });
    const s = await stare(page.mainFrame());
    const inc = s.P.linkuri.filter((l) => l.id === 'divi-dynamic-late-css' && l.fel === 'load');
    verifica('browserul fără preload (relList.supports dă false): trecerea se face fără să aștepte load-ul (altfel foaia n-ar veni niciodată)',
      curate(ev, s) && s.ax.tarziu.preload === false && s.ax.tarziu.aplicate === 3 && inc.length >= 1 && inc[0].rel === 'stylesheet' && s.stil.tarziu === '11px',
    { inc, tarziu: s.ax.tarziu, ...detaliiCurate(ev, s) });
    await context.close();
  }
}

async function verificaFaraCadru(browser) {
  scrie('== tarziu: foaia late fără requestAnimationFrame (cadru care nu vine: fila în fundal, un mediu fără desenare)');
  const init = 'window.requestAnimationFrame = function () { return 0; };';
  const { context, page, ev } = await deschide(browser, { cale: '/pagina/fara-cadru', init });
  const s = await stare(page.mainFrame());
  const nodLate = s.P.jurnal.find((j) => j.fel === 'nod' && j.tinta === 'link#et-dynamic-late-css');
  verifica('fără niciun cadru: foaia late inserată la readyState „interactive”, tot înainte de DOMContentLoaded, o dată, la locul ei',
    curate(ev, s) && late(s).length === 1 && late(s)[0].inainte === 'divi-style-inline-inline-css' && nodLate && nodLate.t >= s.P.interactiv
    && s.P.lateLaDcl === true && s.stil.tarziu === '11px', { nodLate, interactiv: s.P.interactiv, laDcl: s.P.lateLaDcl, late: late(s), ...detaliiCurate(ev, s) });
  await context.close();
}

async function verificaDateleRele(browser) {
  scrie('== incarcare: ax-date lipsă, invalid, dublu, listă, alt element, suprapus, dublat după final; cheile de poluare a prototipului');
  const cazuri = [
    ['fara-date', 'lipsește'],
    ['json-invalid', 'JSON invalid'],
    ['date-duble', 'apare de 2 ori'],
    ['date-lista', 'nu e un obiect JSON'],
    ['date-div', 'nu e un <script type="application/json">'],
    ['date-clobber', 'apare de 2 ori'],
    ['date-clobber-cap', 'apare de 2 ori'],
  ];
  for (const [nume, motiv] of cazuri) {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/' + nume });
    const s = await stare(page.mainFrame());
    verifica(nume + ': niciun modul (nici clasele UA, nici structura, fit-vids, containerul dg, foaia late, modulele de probă), nimic aruncat, '
      + 'un singur rând în consolă; html.js și preload-urile trecute (din head, ca live-ul fără configurații)', curate(ev, s, 1) && s.ax
      && s.ax.dateValide === false && faraModule(s, nume === 'date-duble' ? 1 : 0) && s.htmlClass === 'js' && s.ax.tarziu.aplicate === 3
      && s.ax.diagnostic.some((d) => d === 'ax-date: ' + motiv + '; niciun modul nu pornește') && ev.refuzuri[0].includes(motiv),
    { ordine: s.P.ordine, body: s.bodyClass, diagnostic: s.ax && s.ax.diagnostic, tarziu: s.ax && s.ax.tarziu, fit: s.fitVids.numar, dg: s.dg.numar,
      ...detaliiCurate(ev, s) });
    if (nume === 'date-duble') {
      // Al doilea bloc e în corp: foaia late (la primul cadru, înaintea parsării lui) poate să fi intrat deja, ca modulele „imediat”.
      scrie('        (foaia late: ' + (late(s).length ? 'inserată înaintea parsării celui de-al doilea bloc' : 'neinserată') + ')');
    }
    await context.close();
  }
  {
    // Un al doilea bloc după slotul final: modulele „imediat” din final (clase-ua, proba-f) porniseră deja (blocul era singur atunci);
    // înaintea modulelor de la DOM gata, numărarea refăcută îl găsește și nu mai pornește nimic.
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/date-dupa-final' });
    const s = await stare(page.mainFrame());
    verifica('date-dupa-final: al doilea element ax-date, după slotul final, oprește modulele de la DOM gata și load (cele „imediat”, cu '
      + 'clasele UA, porniseră), un singur rând în consolă', curate(ev, s, 1) && egal(s.P.ordine, ['f:loading']) && s.bodyClass === BODY_SERVER + ' chrome'
      && s.antetStyle === null && late(s).length <= 1
      && s.fitVids.numar === 0 && s.dg.numar === 0 && s.subsolStyle === null && s.ax.dateValide === false
      && s.ax.diagnostic.includes('ax-date: apare de 2 ori; niciun modul nu pornește'), { ordine: s.P.ordine, diagnostic: s.ax.diagnostic, ...detaliiCurate(ev, s) });
    scrie('        (foaia late: ' + (late(s).length ? 'inserată înaintea parsării celui de-al doilea bloc' : 'neinserată, al doilea bloc era deja parsat') + ')');
    await context.close();
  }
  const { context, page, ev } = await deschide(browser, { cale: '/pagina/proto' });
  const s = await stare(page.mainFrame());
  const r = await page.evaluate(() => {
    const ax = window.axCompat;
    const rau = ax.date('rau');
    return { poluat: ({}).poluat, rau, chei: Object.keys(rau), adanc: Object.keys(rau.adanc), proto: ax.date('__proto__'),
      protoRau: Object.getPrototypeOf(rau) === Object.prototype };
  });
  verifica('__proto__/constructor/prototype scoase la citire (oricât de adânc), prototipul neatins, restul datelor și modulele merg',
    curate(ev, s) && r.poluat === undefined && egal(r.chei, ['bun', 'adanc']) && egal(r.adanc, ['ok']) && r.proto === undefined && r.protoRau
    && s.ax.dateValide === true && egal(s.P.ordine, ORDINE_BAZA), { r, ordine: s.P.ordine, diagnostic: s.ax.diagnostic });
  await context.close();
}

async function verificaAsezarea(browser) {
  scrie('== incarcare: alte așezări ale sloturilor (ax-date înaintea slotului cap; un head închis devreme de parser)');
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/date-inainte-de-cap' });
    const s = await stare(page.mainFrame());
    verifica('ax-date înaintea scripturilor cap: configurația se citește deja din head, un modul „imediat” din head pornește primul, restul ca de obicei',
      curate(ev, s) && s.P.capDateValide === true && egal(s.P.ordine, ['cap'].concat(ORDINE_BAZA)) && s.bodyClass === BODY_SERVER + ' chrome'
      && late(s).length === 1 && egal(s.foi, FOI_BAZA), { ordine: s.P.ordine, cap: s.P.capDateValide, foi: s.foi, ...detaliiCurate(ev, s) });
    await context.close();
  }
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/corp-devreme' });
    const s = await stare(page.mainFrame());
    verifica('un element de corp în head (parserul deschide <body> înaintea slotului cap și a lui ax-date): o citire din slotul cap nu decide '
      + '„lipsă”, ax-date e găsit după aceea, modulele pornesc', curate(ev, s) && s.P.capDateValide === null && s.ax.dateValide === true
      && egal(s.P.ordine, ORDINE_BAZA) && s.bodyClass === BODY_SERVER + ' chrome' && late(s).length === 1
      && s.htmlClass === 'js' && linkuriTarziu(s).every((l) => l.rel === 'stylesheet'), { ordine: s.P.ordine, diagnostic: s.ax && s.ax.diagnostic, ...detaliiCurate(ev, s) });
    await context.close();
  }
}

async function verificaIdempotenta(browser, baza) {
  scrie('== Idempotența: fiecare fișier inclus de două ori, fiecare piesă rulată din nou');
  const { context, page, ev } = await deschide(browser, { cale: '/pagina/dublu' });
  const s = await stare(page.mainFrame());
  verifica('toate fișierele runtime-ului și modulele de probă incluse de două ori: aceeași stare ca o singură dată',
    curate(ev, s) && s.htmlClass === baza.htmlClass && s.bodyClass === baza.bodyClass && egal(s.foi, baza.foi) && egal(s.P.ordine, ORDINE_BAZA)
    && late(s).length === 1 && egal(linkuriTarziu(s).map((l) => l.rel), linkuriTarziu(baza).map((l) => l.rel)) && egal(s.structura, baza.structura)
    && s.subsolStyle === baza.subsolStyle && s.antetStyle === baza.antetStyle && s.fitVids.numar === 1 && s.dg.numar === 1 && s.dg.marcaj === DG_MARCAJ,
  { body: s.bodyClass, foi: s.foi, ordine: s.P.ordine, late: late(s), structura: s.structura, fit: s.fitVids, dg: s.dg, ...detaliiCurate(ev, s) });
  verifica('un modul „imediat” înregistrat din head nu pornește (ax-date nu e încă parsat) și o spune în diagnostic',
    s.P.capInregistrat === true && s.P.capDateValide === null && !s.P.ordine.includes('cap')
    && s.ax.diagnostic.includes('modulul proba-cap: „imediat” înaintea blocului ax-date; nu pornește'), { cap: s.P.capInregistrat, diagnostic: s.ax.diagnostic });
  const r = await page.evaluate(() => {
    const ax = window.axCompat;
    const inainte = document.documentElement.outerHTML;
    const ordine = JSON.stringify(window.__axProba.ordine);
    ax.porneste('imediat');
    ax.porneste('dom');
    ax.porneste('load');
    ax.tarziu.aplica();
    ax.claseUa.aplica();
    ax.structura.aplica();
    ax.fitVids.aplica();
    ax.dgLightbox.aplica();
    ax.meniuMobil.aplica();
    ax.consimtamant.aplica();
    ax.caruselDg.aplica();
    ax.galerieDge.aplica();
    ax.lightboxMfp.aplica();
    ax.divimenus.aplica();
    ax.videoDivi.aplica();
    ax.multiView.aplica();
    ax.toggle.aplica();
    ax.sticky.aplica();
    ax.sus.aplica();
    ax.ancore.aplica();
    ax.aparitii.aplica();
    return { la: inainte === document.documentElement.outerHTML, ordine: ordine === JSON.stringify(window.__axProba.ordine) };
  });
  await page.waitForTimeout(200);
  const dupa = await stare(page.mainFrame());
  verifica('porneste(imediat/dom/load) și aplica() pe fiecare piesă din nou: DOM-ul, CSSOM-ul și ordinea modulelor neschimbate',
    r.la && r.ordine && egal(dupa.foi, s.foi) && dupa.bodyClass === s.bodyClass && egal(dupa.P.ordine, s.P.ordine), { r, foi: dupa.foi });
  await context.close();
}

async function verificaFile(browser) {
  scrie('== tarziu: lista `file` și reperele foii late');
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/file-multe' });
    const s = await stare(page.mainFrame());
    const l = late(s);
    const refuzate = [2, 3, 5, 6, 7, 8].map((i) => 'tarziu: adresă refuzată în „file” (poziția ' + i + ')');
    verifica('mai multe adrese: câte un link, în ordinea listei, după divi-style-inline-inline-css; o adresă repetată o singură dată; refuzate '
      + 'și necerute: javascript: (și ascuns cu spațiu și tab), un număr, http spre altă gazdă, //altă-gazdă, /\\altă-gazdă',
    curate(ev, s) && egal(l.map((x) => x.href), ['/fixturi/css/late.css', '/fixturi/css/late-2.css'])
      && l[0].inainte === 'divi-style-inline-inline-css' && l[1].inainte === 'et-dynamic-late-css' && l[1].dupa === 'divi-dynamic-critical-inline-css'
      && s.stil.tarziu2 === '12px' && refuzate.every((d) => s.ax.diagnostic.includes(d)), { late: l, diagnostic: s.ax.diagnostic, ...detaliiCurate(ev, s) });
    await context.close();
  }
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/file-text' });
    const s = await stare(page.mainFrame());
    verifica('`file` care nu e o listă: nimic inserat, un rând în diagnostic, restul merge', curate(ev, s) && late(s).length === 0
      && s.ax.diagnostic.includes('tarziu: „file” nu e o listă') && s.bodyClass === BODY_SERVER + ' chrome', { diagnostic: s.ax.diagnostic });
    await context.close();
  }
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/doar-critic' });
    const s = await stare(page.mainFrame());
    const l = late(s);
    verifica('fără divi-style-inline-inline-css: foaia late imediat înaintea lui divi-dynamic-critical-inline-css', curate(ev, s) && l.length === 1
      && l[0].dupa === 'divi-dynamic-critical-inline-css' && l[0].inainte === 'global-styles-inline-css', l);
    await context.close();
  }
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/fara-repere' });
    const s = await stare(page.mainFrame());
    verifica('fără niciun reper: nimic inserat (nicio poziție nouă în cascadă), un rând în diagnostic', curate(ev, s) && late(s).length === 0
      && s.ax.diagnostic.includes('tarziu: lipsesc divi-style-inline-inline-css și divi-dynamic-critical-inline-css; foile „file” nu se inserează'), s.ax.diagnostic);
    await context.close();
  }
}

async function verificaStructura(browser) {
  scrie('== structura: lista ax_structura (refuzurile) și pagina fără listă');
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/structura-rea' });
    const s = await stare(page.mainFrame());
    const asteptate = ['structura: selector refuzat pentru et-last-child (poziția 1)', 'structura: selector refuzat pentru et-last-child (poziția 2)',
      'structura: selector refuzat pentru et-last-child (poziția 3)', 'structura: selector refuzat pentru et-last-child (poziția 4)',
      'structura: selector invalid pentru et-last-child (poziția 5)', 'structura: intrare refuzată în „ax_structura” (alta-clasa)',
      'structura: intrare refuzată în „ax_structura” (et-fara-lista)'];
    verifica('selectorii cu atribute, pseudo-clase, virgule, un număr și unul invalid refuzați; o clasă din afara listei închise și o valoare '
      + 'care nu e listă refuzate; selectorul bun aplicat, restul structurii neatins', curate(ev, s) && egal(s.structura['#sectiune-speciala > .et_pb_row'].slice(-1), ['et-last-child'])
      && !s.structura['.et_pb_row_0'].includes('alta-clasa') && asteptate.every((d) => s.ax.diagnostic.includes(d))
      && s.structura['.et_pb_column_2'].includes('et_pb_column_single'), { diagnostic: s.ax.diagnostic, structura: s.structura });
    await context.close();
  }
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/structura-fara-lista' });
    const s = await stare(page.mainFrame());
    verifica('fără ax_structura: nicio clasă din listă, restul structurii (reguli din DOM, z-index) pus ca de obicei', curate(ev, s)
      && !s.structura['#sectiune-speciala > .et_pb_row'].includes('et-last-child') && s.structura['.et_pb_column_2'].includes('et_pb_column_single')
      && s.structura['.et_pb_row_inner_1'].includes('et_pb_row_1-6_1-6_1-6') && s.subsolStyle === 'z-index: 3;' && s.antetStyle === 'z-index: 3;', { structura: s.structura, ...detaliiCurate(ev, s) });
    await context.close();
  }
}

// Regula claselor UA (clase-ua.md §2 ca fapt, plus implicitele OBS-03), pe tabel.
const STANDALONE_FALS = "Object.defineProperty(Navigator.prototype,'standalone',{configurable:true,get:function(){return false;}});";
const TABEL_UA = [
  ['Chrome Windows (observat)', 'chromeWin', 'gol', ['chrome']],
  ['Chrome Mac', 'chromeMac', 'gol', ['chrome']],
  ['Safari iPhone, emulat în Chromium, fără navigator.standalone (observat)', 'iphone', 'gol', ['et_mobile_device', 'et_mobile_device_not_ipad', 'safari', 'iphone']],
  ['Safari iPhone real (navigator.standalone === false)', 'iphone', 'fals', ['et_mobile_device', 'et_mobile_device_not_ipad', 'uiwebview', 'iphone']],
  ['Safari iPhone, aplicație de pe ecranul principal (standalone === true)', 'iphone', 'adevarat', ['et_mobile_device', 'et_mobile_device_not_ipad', 'safari', 'iphone']],
  ['Chrome iOS (CriOS), real', 'crios', 'fals', ['et_mobile_device', 'et_mobile_device_not_ipad', 'uiwebview', 'iphone']],
  ['WebView iOS fără „Safari” în UA', 'webviewIos', 'fals', ['et_mobile_device', 'et_mobile_device_not_ipad', 'uiwebview', 'iphone']],
  ['Chrome Android (implicit OBS-03)', 'android', 'gol', ['et_mobile_device', 'et_mobile_device_not_ipad', 'chrome']],
  ['iPad vechi, real (implicit OBS-03)', 'ipadVechi', 'fals', ['et_mobile_device', 'uiwebview']],
  ['Firefox', 'firefox', 'gol', ['gecko']],
  ['Safari Mac', 'safariMac', 'gol', ['safari']],
  ['iPad cu iPadOS (UA de Safari Mac, navigator.standalone === false; observat pe live la paritatea din 23.11)', 'safariMac', 'fals',
    ['et_mobile_device', 'et_mobile_device_not_ipad', 'uiwebview']],
  ['Edge Chromium („Edg/”)', 'edgeChromium', 'gol', ['chrome']],
  ['Edge vechi („Edge/”)', 'edgeVechi', 'gol', ['edge']],
  ['Opera („OPR/”)', 'opera', 'gol', ['opera']],
  ['Opera Presto', 'operaPresto', 'gol', ['opera']],
  ['IE 11 („Trident”)', 'ie11', 'gol', ['ie']],
  ['IE 10 („MSIE”, „Trident”)', 'ie10', 'gol', ['ie']],
  ['UA necunoscut', null, 'gol', []],
  ['UA gol', '', 'gol', []],
  ['navigator.standalone care aruncă', 'iphone', 'arunca', ['et_mobile_device', 'et_mobile_device_not_ipad', 'safari', 'iphone']],
];

async function verificaMeniulMobil(browser) {
  scrie('== meniu-mobil (felia 2, meniu-mobil.md, OBS-06): listele telefonului, comutarea, animația de 500 ms, tapul dublu');
  const { context, page, ev } = await deschide(browser, { cale: '/pagina/meniu', viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true,
    ua: UA.iphone });
  const f = page.mainFrame();
  const s = await stare(f);
  verifica('fără erori, fără consolă, fără încălcări CSP, nicio cerere spre altă gazdă', curate(ev, s), detaliiCurate(ev, s));
  const liste = await f.evaluate(() => Array.from(document.querySelectorAll('div.mobile_nav')).map((nav) => {
    const ul = nav.querySelector(':scope > ul.et_mobile_menu');
    const modul = nav.closest('.et_pb_menu');
    const desk = modul ? modul.querySelector('nav.et-menu-nav > ul') : null;
    return { ul: !!ul, id: ul ? ul.id : null, ultimul: !!ul && nav.lastElementChild === ul, dupaBara: !!ul && !!ul.previousElementSibling
      && ul.previousElementSibling.classList.contains('mobile_menu_bar'),
      clase: ul ? Array.from(ul.children).map((li) => li.getAttribute('class')) : null,
      claseDesk: desk ? Array.from(desk.children).map((li) => li.getAttribute('class')) : null,
      href: ul ? Array.from(ul.querySelectorAll('a')).map((a) => a.getAttribute('href') + '|' + a.getAttribute('aria-current') + '|' + a.textContent) : null,
      hrefDesk: desk ? Array.from(desk.querySelectorAll('a')).map((a) => a.getAttribute('href') + '|' + a.getAttribute('aria-current') + '|' + a.textContent) : null,
      noduri: ul ? ul.childNodes.length : null, noduriDesk: desk ? desk.childNodes.length : null,
      atributeStraine: ul ? Array.from(ul.querySelectorAll('*')).filter((e) => e.hasAttribute('id') || Array.from(e.attributes).some((a) => a.name.startsWith('data-ax-'))).length : null,
      afisare: ul ? getComputedStyle(ul).display : null, clasaNav: nav.getAttribute('class'), stil: ul ? ul.getAttribute('style') : null };
  }));
  const [a, b, c] = liste;
  verifica('fiecare .mobile_nav al unui modul meniu primește ul#mobile_menuN.et_mobile_menu (N în ordinea documentului), ultimul copil, după bară; '
    + 'cel fără modul meniu, nimic', liste.length === 3 && a.ul && a.id === 'mobile_menu1' && a.ultimul && a.dupaBara && c.ul && c.id === 'mobile_menu2'
    && b.ul === false, liste);
  verifica('copia listei desktop: aceleași li (clasele, cu et_first_mobile_item la sfârșit pe primul), aceleași legături, aria-current și texte, '
    + 'aceleași spații; fără id-uri și fără data-ax-*', [a, c].every((x) => egal(x.clase, x.claseDesk.map((k, i) => (i === 0 ? k + ' et_first_mobile_item' : k)))
    && egal(x.href, x.hrefDesk) && x.noduri === x.noduriDesk && x.atributeStraine === 0) && a.href[1].includes('|page|'), liste);
  verifica('închis la încărcare: .mobile_nav closed, lista ascunsă de CSS, fără style', [a, c].every((x) => x.clasaNav === 'mobile_nav closed'
    && x.afisare === 'none' && x.stil === null), liste);
  const urma = (sel, actiuni) => f.evaluate(async ([sel, actiuni]) => {
    const nav = document.querySelectorAll('div.mobile_nav')[0];
    const ul = nav.querySelector('ul.et_mobile_menu');
    const tinta = sel === 'bara' ? nav.querySelector('.mobile_menu_bar') : document.querySelector(sel);
    const rez = [];
    const t0 = performance.now();
    let gata = false;
    const pas = () => {
      rez.push([Math.round(performance.now() - t0), Math.round(ul.getBoundingClientRect().height * 10) / 10]);
      if (!gata) {
        requestAnimationFrame(pas);
      }
    };
    requestAnimationFrame(pas);
    for (const [dupa, unde] of actiuni) {
      await new Promise((r) => setTimeout(r, dupa));
      (unde === 'bara' ? nav.querySelector('.mobile_menu_bar') : document.querySelector(unde)).dispatchEvent(new MouseEvent('click', { bubbles: true }));
    }
    await new Promise((r) => setTimeout(r, 700));
    gata = true;
    return { urma: rez, clasa: nav.getAttribute('class'), stil: ul.getAttribute('style'), afisare: getComputedStyle(ul).display,
      inaltime: ul.getBoundingClientRect().height, totala: ul.scrollHeight, tinta: !!tinta };
  }, [sel, actiuni]);
  const deschis = await urma('bara', [[0, 'bara']]);
  const la = (u, t) => { const x = u.filter((p) => p[0] <= t); return x.length ? x[x.length - 1][1] : null; };
  const H = 3 * 51;
  verifica('tap pe bară: opened, display:block, înălțimea de la 0 la toată (3 × 51 px) în ~500 ms pe curba swing (≈50% la jumătate), '
    + 'apoi fără height/overflow în style', deschis.clasa === 'mobile_nav opened' && deschis.afisare === 'block' && Math.abs(deschis.inaltime - H) < 1
    && deschis.stil === 'display: block;' && la(deschis.urma, 60) < H * 0.15 && la(deschis.urma, 270) > H * 0.3 && la(deschis.urma, 270) < H * 0.75
    && la(deschis.urma, 450) < H, deschis);
  const afara = await urma('.proba-text', [[0, '.proba-text']]);
  verifica('tap în afara meniului: rămâne deschis', afara.clasa === 'mobile_nav opened' && Math.abs(afara.inaltime - H) < 1, afara);
  const inchis = await urma('bara', [[0, 'bara']]);
  verifica('al doilea tap: closed, înălțimea scade la 0 în ~500 ms, apoi display:none rămâne în style', inchis.clasa === 'mobile_nav closed'
    && inchis.afisare === 'none' && inchis.stil === 'display: none;' && la(inchis.urma, 270) > H * 0.25 && la(inchis.urma, 270) < H * 0.7, inchis);
  const dublu = await urma('bara', [[0, 'bara'], [90, 'bara']]);
  const maxim = Math.max.apply(null, dublu.urma.map((p) => p[1]));
  verifica('tap dublu la 90 ms: se întoarce din punctul atins (sub un sfert), închis la capăt, display:none', dublu.clasa === 'mobile_nav closed'
    && dublu.afisare === 'none' && maxim > 0 && maxim < H * 0.25, { maxim, dublu });
  const legatura = await f.evaluate(async () => {
    const nav = document.querySelectorAll('div.mobile_nav')[0];
    nav.querySelector('.mobile_menu_bar').dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await new Promise((r) => setTimeout(r, 650));
    const a = nav.querySelector('ul.et_mobile_menu a[href$="#contact"]');
    a.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    await new Promise((r) => setTimeout(r, 100));
    return { clasa: nav.getAttribute('class'), hash: location.hash };
  });
  verifica('clic pe o legătură din listă: navighează (aici, la ancoră), lista nu se comută', legatura.clasa === 'mobile_nav opened' && legatura.hash === '#contact', legatura);
  const idem = await f.evaluate(() => {
    const inainte = document.querySelectorAll('ul.et_mobile_menu').length;
    window.axCompat.meniuMobil.aplica();
    return [inainte, document.querySelectorAll('ul.et_mobile_menu').length];
  });
  verifica('aplica() din nou: nicio listă în plus', egal(idem, [2, 2]), idem);
  const fara = await deschide(browser, { cale: '/pagina/baza' });
  const nr = await fara.page.evaluate(() => document.querySelectorAll('ul.et_mobile_menu').length);
  verifica('pagina fără meniuri: nimic adăugat', nr === 0, nr);
  await fara.context.close();
  await context.close();
}

async function verificaConsimtamantul(browser) {
  scrie('== consimtamant (felia 2–3, consimtamant.md, OBS-24): bannerul, cookie-urile, tabul, harta blocată');
  const HARTA = 'https://www.google.com/maps/embed?pb=proba';
  const citeste = (f) => f.evaluate(() => {
    const b = document.querySelector('.cmplz-cookiebanner');
    const tab = document.querySelector('#cmplz-manage-consent .cmplz-manage-consent');
    const p = document.querySelector('.cmplz-placeholder-parent');
    const ifr = p ? p.querySelector('iframe') : null;
    const btn = p ? p.querySelector('button.cmplz-blocked-content-notice') : null;
    const stiluri = Array.from(document.head.querySelectorAll('style[type="text/css"]')).map((s) => s.textContent);
    const atributeStiluri = Array.from(document.head.querySelectorAll('style[type="text/css"]')).map((s) => s.getAttributeNames().join(','));
    const cookie = {};
    document.cookie.split(';').map((x) => x.trim()).filter(Boolean).forEach((x) => { const i = x.indexOf('='); cookie[x.slice(0, i)] = x.slice(i + 1); });
    return { body: Array.from(document.body.classList), dataCmplz: document.body.getAttribute('data-cmplz'),
      primul: document.body.firstElementChild ? document.body.firstElementChild.id : null,
      banner: b ? Array.from(b.classList) : null, afisareBanner: b ? getComputedStyle(b).display : null, tab: tab ? Array.from(tab.classList) : null,
      linkuri: Array.from(document.querySelectorAll('.cmplz-cookiebanner a')).map((a) => [a.getAttribute('class'), a.getAttribute('href'), a.textContent]),
      parinte: p ? p.getAttribute('class') : null, index: p ? p.getAttribute('data-placeholder_class_index') : null, imagine: p ? p.getAttribute('data-placeholder-image') : null,
      latime: p ? p.getBoundingClientRect().width : null, inaltime: p ? p.getBoundingClientRect().height : null,
      iframe: ifr ? [ifr.getAttribute('class'), ifr.getAttribute('src')] : null, buton: btn ? [btn.getAttribute('class'), btn.textContent, btn.getAttribute('aria-label'),
        btn.getAttribute('data-category'), btn.getAttribute('data-service'), btn.previousElementSibling === ifr] : null,
      stiluri, atributeStiluri, cookie, al2: (() => { const q = document.querySelectorAll('.cmplz-placeholder-parent')[1]; return q ? q.getAttribute('class') : null; })(),
      categorii: (() => { const c = document.querySelector('.cmplz-categories'); return c ? [c.getAttribute('class'), getComputedStyle(c).display] : null; })(),
      salveaza: (() => { const c = document.querySelector('.cmplz-save-preferences'); return c ? getComputedStyle(c).display : null; })(),
      vezi: (() => { const c = document.querySelector('.cmplz-buttons .cmplz-view-preferences'); return c ? getComputedStyle(c).display : null; })() };
  });
  const clic = (f, sel) => f.evaluate((sel) => { document.querySelector(sel).dispatchEvent(new MouseEvent('click', { bubbles: true })); }, sel);
  // 1. Prima vedere
  const p1 = await deschide(browser, { cale: '/pagina/consimtamant', conditie: () => { const p = document.querySelector('.cmplz-placeholder-parent'); return !!p
    && Array.from(document.head.querySelectorAll('style[type="text/css"]')).some((s) => /height:/.test(s.textContent)); } });
  const f1 = p1.page.mainFrame();
  const s1 = await stare(f1);
  const a = await citeste(f1);
  verifica('fără erori, fără consolă, fără încălcări CSP, nicio cerere spre altă gazdă (harta nu se cere înainte de acord)', curate(p1.ev, s1), detaliiCurate(p1.ev, s1));
  verifica('prima vedere: <body data-cmplz="1"> cu cmplz-functional, cmplz-eu, cmplz-optin (fără categoriile acceptate); containerul bannerului primul în body; '
    + 'bannerul cmplz-show (fără cmplz-hidden), tabul cmplz-dismissed; niciun cookie', a.dataCmplz === '1' && ['cmplz-functional', 'cmplz-eu', 'cmplz-optin'].every((k) => a.body.includes(k))
    && !a.body.includes('cmplz-marketing') && a.primul === 'cmplz-cookiebanner-container' && a.banner.includes('cmplz-show') && !a.banner.includes('cmplz-hidden')
    && a.afisareBanner !== 'none' && a.tab.includes('cmplz-dismissed') && !a.tab.includes('cmplz-hidden') && Object.keys(a.cookie).length === 0, a);
  verifica('documentele: adresa paginii din page_links (+ data-relative_url) și titlul în locul lui {title}; impressum (fără pagină) cmplz-hidden',
    egal(a.linkuri, [['cmplz-btn cmplz-manage-options tcf cookie-statement', '/pagina/baza#cmplz-manage-consent-container', 'Preferințe'],
      ['cmplz-link cookie-statement', '/pagina/baza', 'Politica cookie '], ['cmplz-link privacy-statement', '/pagina/meniu', 'Confidențialitate'],
      ['cmplz-link impressum cmplz-hidden', '#', '{title}']]), a.linkuri);
  const H = 640 * 920 / 1280;
  verifica('harta blocată: părintele cmplz-placeholder-1 cmplz-blocked-content-container, indexul și imaginea; iframe-ul cmplz-processed, src neschimbat; '
    + 'butonul după iframe, cu textul din placeholdertext; două <style> (fundalul, înălțimea = lățimea × 920/1280)',
    a.parinte === 'cmplz-placeholder-parent cmplz-placeholder-1 cmplz-blocked-content-container' && a.index === '1' && a.imagine === '/fixturi/harta-proba-1280x920.png'
    && a.iframe[0].endsWith('cmplz-processed') && a.iframe[1] === 'about:blank' && a.buton && a.buton[0] === 'cmplz-blocked-content-notice cmplz-accept-category cmplz-accept-marketing'
    && a.buton[1] === 'Apasă ca să accepți cookie-urile marketing – Pensiunea Probă' && a.buton[2] === a.buton[1] && a.buton[3] === 'marketing' && a.buton[4] === 'google-maps' && a.buton[5]
    && a.stiluri.includes('.cmplz-placeholder-1 {background-image: url(/fixturi/harta-proba-1280x920.png) !important;}')
    && a.stiluri.includes('.cmplz-placeholder-1 {height:' + H + 'px;}') && Math.abs(a.inaltime - H) < 1, a);
  verifica('a doua hartă, ascunsă: placeholderul 2 (clasele), dar fără <style> (ca pe live, doar pentru placeholderul afișat); stilurile fără alte atribute decât type',
    a.al2 === 'cmplz-placeholder-parent cmplz-placeholder-2 cmplz-blocked-content-container' && !a.stiluri.some((x) => /cmplz-placeholder-2/.test(x))
    && a.atributeStiluri.every((x) => x === 'type'), { al2: a.al2, stiluri: a.stiluri, atr: a.atributeStiluri });
  // 2. Preferințele și categoria
  await clic(f1, '.cmplz-view-preferences');
  await clic(f1, '.cmplz-category-toggle[aria-controls="cmplz-desc-statistics-1-optin"]');
  const pr = await citeste(f1);
  const cat = await f1.evaluate(() => [document.querySelector('[aria-controls="cmplz-desc-statistics-1-optin"]').getAttribute('aria-expanded'),
    document.getElementById('cmplz-desc-statistics-1-optin').hasAttribute('hidden')]);
  verifica('Vizualizați preferințele: categoriile cmplz-fade-in (afișate), Salvează în locul butonului de preferințe; chevronul: aria-expanded și descrierea',
    pr.categorii[0] === 'cmplz-categories cmplz-fade-in' && pr.categorii[1] === 'block' && pr.salveaza === 'block' && pr.vezi === 'none' && egal(cat, ['true', false]), { pr, cat });
  await f1.evaluate(() => { document.getElementById('cmplz-statistics-optin').checked = true; });
  await clic(f1, '.cmplz-save-preferences');
  const sv = await citeste(f1);
  verifica('Salvați preferințele (statistici bifat): statistics allow, marketing și preferences deny, functional allow, policy_id, banner-status dismissed; '
    + 'bannerul închis, tabul afișat, body cu cmplz-statistics; harta tot blocată', sv.cookie.cmplz_statistics === 'allow' && sv.cookie.cmplz_marketing === 'deny'
    && sv.cookie.cmplz_preferences === 'deny' && sv.cookie.cmplz_functional === 'allow' && sv.cookie.cmplz_policy_id === '7' && sv.cookie['cmplz_banner-status'] === 'dismissed'
    && sv.banner.includes('cmplz-dismissed') && sv.afisareBanner === 'none' && sv.tab.includes('cmplz-show') && sv.body.includes('cmplz-statistics') && !sv.body.includes('cmplz-marketing')
    && sv.iframe[1] === 'about:blank' && p1.ev.straine.length === 0, sv);
  await clic(f1, '#cmplz-manage-consent .cmplz-manage-consent');
  const tb = await citeste(f1);
  verifica('tabul: bannerul se redeschide direct în preferințe (deschise în sesiune), tabul dispare', tb.banner.includes('cmplz-show') && tb.tab.includes('cmplz-dismissed')
    && tb.salveaza === 'block', tb);
  // 3. Butonul hărții
  await clic(f1, '.cmplz-blocked-content-notice');
  await f1.waitForTimeout(200);
  const hm = await citeste(f1);
  verifica('butonul hărții: marketing allow, banner-status dismissed; src ← data-src-cmplz (o cerere spre gazda hărții), iframe cmplz-activated, butonul și stilurile scoase',
    hm.cookie.cmplz_marketing === 'allow' && hm.cookie['cmplz_banner-status'] === 'dismissed' && hm.iframe[1] === HARTA && /cmplz-activated/.test(hm.iframe[0])
    && hm.buton === null && !/cmplz-blocked-content-container/.test(hm.parinte) && !hm.stiluri.some((x) => /cmplz-placeholder-1/.test(x))
    && p1.ev.straine.length >= 1 && p1.ev.straine.every((u) => u.startsWith('https://www.google.com/maps/embed')), { hm, straine: p1.ev.straine });
  // 4. Reîncărcarea, cu alegerea făcută
  await p1.page.reload({ waitUntil: 'load' });
  await p1.page.waitForTimeout(400);
  const rl = await citeste(f1);
  verifica('reîncărcarea după alegere: bannerul cmplz-dismissed, tabul cmplz-show, body cu categoriile acceptate, harta încărcată direct (fără placeholder)',
    rl.banner.includes('cmplz-dismissed') && rl.tab.includes('cmplz-show') && rl.body.includes('cmplz-marketing') && rl.body.includes('cmplz-statistics')
    && rl.iframe[1] === HARTA && rl.buton === null && !/cmplz-blocked-content-container/.test(rl.parinte), rl);
  await p1.context.close();
  // 5. Acceptă, Respinge, X (contexte noi)
  const actiune = async (sel) => {
    const p = await deschide(browser, { cale: '/pagina/consimtamant' });
    await clic(p.page.mainFrame(), sel);
    await p.page.waitForTimeout(150);
    const r = await citeste(p.page.mainFrame());
    const straine = p.ev.straine.slice();
    await p.context.close();
    return { r, straine };
  };
  const ac = await actiune('.cmplz-accept');
  verifica('Acceptă: toate categoriile allow, policy_id, consented_services gol, banner-status dismissed; body cu cmplz-marketing/statistics/preferences; harta încărcată',
    ['marketing', 'statistics', 'preferences', 'functional'].every((c) => ac.r.cookie['cmplz_' + c] === 'allow') && ac.r.cookie.cmplz_consented_services === ''
    && ac.r.cookie.cmplz_policy_id === '7' && ac.r.cookie['cmplz_banner-status'] === 'dismissed' && ['cmplz-marketing', 'cmplz-statistics', 'cmplz-preferences'].every((k) => ac.r.body.includes(k))
    && ac.r.banner.includes('cmplz-dismissed') && ac.r.iframe[1] === HARTA && ac.straine.length >= 1, ac);
  const re = await actiune('.cmplz-deny');
  verifica('Respinge: marketing, statistics, preferences deny, functional allow; harta rămâne blocată, nicio cerere spre altă gazdă',
    ['marketing', 'statistics', 'preferences'].every((c) => re.r.cookie['cmplz_' + c] === 'deny') && re.r.cookie.cmplz_functional === 'allow'
    && re.r.cookie['cmplz_banner-status'] === 'dismissed' && re.r.iframe[1] === 'about:blank' && re.r.buton !== null && re.straine.length === 0 && !re.r.body.includes('cmplz-marketing'), re);
  const x = await actiune('.cmplz-close');
  verifica('X: doar banner-status dismissed; bannerul închis, tabul afișat', egal(Object.keys(x.r.cookie), ['cmplz_banner-status']) && x.r.banner.includes('cmplz-dismissed')
    && x.r.tab.includes('cmplz-show') && x.straine.length === 0, x);
  // 6. Fără configurație: nimic
  const pb = await deschide(browser, { cale: '/pagina/baza' });
  const nb = await pb.page.evaluate(() => document.body.hasAttribute('data-cmplz'));
  verifica('o pagină fără configurația complianz: nimic (fără data-cmplz)', nb === false, nb);
  await pb.context.close();
}

async function verificaCaruselul(browser) {
  scrie('== carusel-dg (felia 2, carusel-dg.md): bucla, bulinele, săgețile, tragerea, fără buclă, ascuns, lightbox-ul');
  const rezumat = (f, n) => f.evaluate((n) => {
    const m = document.querySelector('.dica_divi_carousel_' + n);
    const sc = m.querySelector('.swiper-container');
    const wr = m.querySelector('.swiper-wrapper');
    const pag = m.querySelector('.swiper-pagination');
    const at = (e) => (e ? Array.from(e.attributes).filter((a) => a.name !== 'class' && a.name !== 'data-icon').map((a) => a.name + '=' + a.value).join(' ') : null);
    return { sc: sc.getAttribute('class'), wr: wr.getAttribute('style'), latime: sc.clientWidth,
      slideuri: Array.from(wr.children).map((x) => [x.getAttribute('data-swiper-slide-index'), x.className.replace(/^et_pb_module dica_divi_carouselitem dica_divi_carouselitem_\d+ ?/, '').split(' ').filter(Boolean).sort().join(' ')]),
      stil: Array.from(new Set(Array.from(wr.children).map((x) => x.getAttribute('style')))),
      buline: pag ? [pag.getAttribute('class'), Array.from(pag.children).map((b) => b.className + '|' + b.getAttribute('tabindex') + '|' + b.getAttribute('role') + '|' + b.getAttribute('aria-label'))] : null,
      prev: [m.querySelector('.swiper-button-prev').getAttribute('class'), at(m.querySelector('.swiper-button-prev'))],
      next: [m.querySelector('.swiper-button-next').getAttribute('class'), at(m.querySelector('.swiper-button-next'))],
      notif: (() => { const x = sc.querySelector(':scope > .swiper-notification'); return x ? [at(x), x.textContent] : null; })(),
      activ: (() => { const a = wr.querySelector('.swiper-slide-active'); return a ? a.querySelector('.proba-oaspete').textContent : null; })(),
      vizibile: Array.from(wr.querySelectorAll('.swiper-slide-visible .proba-oaspete')).map((x) => x.textContent) };
  }, n);
  const clic = (f, sel) => f.evaluate((sel) => { document.querySelector(sel).dispatchEvent(new MouseEvent('click', { bubbles: true })); }, sel);
  const p = await deschide(browser, { cale: '/pagina/carusel' });
  const f = p.page.mainFrame();
  await p.page.waitForTimeout(200);
  const s0 = await stare(f);
  const a = await rezumat(f, 0);
  const D = 'swiper-slide-duplicate';
  verifica('fără erori, fără consolă, fără încălcări CSP, nicio cerere spre altă gazdă', curate(p.ev, s0), detaliiCurate(p.ev, s0));
  verifica('bucla, 3 pe ecran (1093 px, spațiu 30): containerul inițializat, banda la -1123 px fără tranziție, 3 duplicate în față și 3 la sfârșit '
    + 'cu data-swiper-slide-index, clasele active/next/prev/visible și perechile duplicate-* ca pe live, lățimea 344.333 px',
    a.sc === 'swiper-container swiper-container-initialized swiper-container-horizontal' && a.wr === 'transition-duration: 0ms; transform: translate3d(-1123px, 0px, 0px);'
    && egal(a.slideuri, [['2', D], ['3', D], ['4', D + ' swiper-slide-prev'], ['0', 'swiper-slide-active swiper-slide-visible'], ['1', 'swiper-slide-next swiper-slide-visible'],
      ['2', 'swiper-slide-visible'], ['3', ''], ['4', 'swiper-slide-duplicate-prev'], ['0', D + ' swiper-slide-duplicate-active'], ['1', D + ' swiper-slide-duplicate-next'], ['2', D]])
    && egal(a.stil, ['width: 344.333px; margin-right: 30px;']), a);
  verifica('săgețile (tabindex=0 role=button aria-label, fără aria-disabled în buclă), 5 buline cu prima activă, swiper-notification gol la sfârșitul containerului',
    a.prev[1] === 'tabindex=0 role=button aria-label=Previous slide' && a.next[1] === 'tabindex=0 role=button aria-label=Next slide'
    && egal(a.buline, ['swiper-pagination dica-paination-0 swiper-pagination-clickable swiper-pagination-bullets', [0, 1, 2, 3, 4].map((i) => 'swiper-pagination-bullet'
      + (i === 0 ? ' swiper-pagination-bullet-active' : '') + '|0|button|Go to slide ' + (i + 1))]) && egal(a.notif, ['aria-live=assertive aria-atomic=true', '']), a);
  await clic(f, '.dica-next-btn-0');
  const t1 = await rezumat(f, 0);
  await p.page.waitForTimeout(650);
  const b = await rezumat(f, 0);
  verifica('„next”: tranziția de 500 ms pe bandă, apoi Oaspete 2 activ (vizibile 2, 3, 4), bulina 2, anunțul „Next slide”',
    /^transition-duration: 500ms; transform: translate3d\(-1497\.33/.test(t1.wr) && b.activ === 'Oaspete 2 – Pensiunea Probă'
    && egal(b.vizibile, [2, 3, 4].map((k) => 'Oaspete ' + k + ' – Pensiunea Probă')) && b.buline[1][1].includes('active') && b.notif[1] === 'Next slide', { t1: t1.wr, b });
  await clic(f, '.dica-next-btn-0');
  await p.page.waitForTimeout(90);
  await clic(f, '.dica-next-btn-0');
  await p.page.waitForTimeout(650);
  const c = await rezumat(f, 0);
  verifica('două clicuri la 90 ms în buclă: un singur pas (al doilea, în timpul tranziției, nu face nimic)', c.activ === 'Oaspete 3 – Pensiunea Probă', c.activ);
  await f.evaluate(() => document.querySelectorAll('.dica-paination-0 .swiper-pagination-bullet')[0].dispatchEvent(new MouseEvent('click', { bubbles: true })));
  await p.page.waitForTimeout(650);
  await clic(f, '.dica-prev-btn-0');
  await p.page.waitForTimeout(650);
  const dd = await rezumat(f, 0);
  verifica('bulina 1, apoi „prev” de la primul: bucla duce la Oaspete 5 (vizibile 5, 1, 2), anunțul „Previous slide”', dd.activ === 'Oaspete 5 – Pensiunea Probă'
    && egal(dd.vizibile, [5, 1, 2].map((k) => 'Oaspete ' + k + ' – Pensiunea Probă')) && dd.notif[1] === 'Previous slide', dd);
  // Tragerea cu mouse-ul: ~60% din lățime, lent (peste 300 ms): două slide-uri
  const cutie = await f.evaluate(() => { const r = document.querySelector('.dica_divi_carousel_0 .swiper-container').getBoundingClientRect(); return [r.x, r.y, r.width, r.height]; });
  const cx = cutie[0] + cutie[2] * 0.8;
  const cy = cutie[1] + cutie[3] / 2;
  await p.page.mouse.move(cx, cy);
  await p.page.mouse.down();
  for (let i = 1; i <= 10; i++) {
    await p.page.mouse.move(cx - 66 * i, cy);
    await p.page.waitForTimeout(40);
  }
  await p.page.mouse.up();
  await p.page.waitForTimeout(650);
  const e = await rezumat(f, 0);
  verifica('tragerea cu mouse-ul (660 px, lent): două slide-uri, de la Oaspete 5 la Oaspete 2', e.activ === 'Oaspete 2 – Pensiunea Probă', e.activ);
  await p.page.mouse.move(cx, cy);
  await p.page.mouse.down();
  await p.page.mouse.move(cx - 10, cy);
  await p.page.mouse.up();
  await p.page.waitForTimeout(300);
  const g = await rezumat(f, 0);
  verifica('o tragere sub prag (10 px): nimic; banda nu trece de capăt (Oaspete 2 activ pe duplicatul de la sfârșit: vizibile 1, 2, 3, fără gol)',
    g.activ === 'Oaspete 2 – Pensiunea Probă' && g.wr === e.wr && egal(g.vizibile, [1, 2, 3].map((k) => 'Oaspete ' + k + ' – Pensiunea Probă')), { e: e.wr, g });
  // Fără buclă, cu lightbox
  const h = await rezumat(f, 1);
  verifica('fără buclă (4 pe ecran): banda doar cu transform 0, fără data-swiper-slide-index și fără duplicate, primele 4 vizibile, '
    + '„prev” dezactivată (swiper-button-disabled, tabindex=-1, aria-disabled=true), „next” aria-disabled=false',
    h.wr === 'transform: translate3d(0px, 0px, 0px);' && egal(h.slideuri, [[null, 'swiper-slide-active swiper-slide-visible'], [null, 'swiper-slide-next swiper-slide-visible'],
      [null, 'swiper-slide-visible'], [null, 'swiper-slide-visible'], [null, ''], [null, '']]) && h.prev[0].includes('swiper-button-disabled')
    && h.prev[1] === 'tabindex=-1 role=button aria-label=Previous slide aria-disabled=true' && h.next[1] === 'tabindex=0 role=button aria-label=Next slide aria-disabled=false'
    && h.buline === null, h);
  await clic(f, '.dica-next-btn-1');
  await p.page.waitForTimeout(600);
  await clic(f, '.dica-next-btn-1');
  await p.page.waitForTimeout(600);
  const k = await rezumat(f, 1);
  verifica('fără buclă, două „next”: capătul (banda la -561.5 px), „next” dezactivată, „prev” activă, anunțul „This is the last slide”',
    /translate3d\(-561\.5px/.test(k.wr) && k.next[0].includes('swiper-button-disabled') && k.next[1].includes('aria-disabled=true') && !k.prev[0].includes('swiper-button-disabled')
    && k.notif[1] === 'This is the last slide', k);
  const lb = () => f.evaluate(() => { const l = document.querySelector('.dg-carousel-lightbox'); return [l.className, l.querySelector('img').getAttribute('src')]; });
  await f.evaluate(() => document.querySelector('.dica_divi_carousel_1 .swiper-slide-active a.image img').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
  const l1 = await lb();
  await f.evaluate(() => document.querySelector('.dg-carousel-lightbox img').dispatchEvent(new MouseEvent('click', { bubbles: true })));
  await p.page.keyboard.press('Escape');
  const l2 = await lb();
  await clic(f, '.dg-carousel-lightbox .close-btn');
  const l3 = await lb();
  await f.evaluate(() => document.querySelector('.dica_divi_carousel_1 .swiper-slide-active a.image').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
  await clic(f, '.dg-carousel-lightbox');
  const l4 = await lb();
  const url = p.page.url();
  verifica('lightbox-ul: clicul pe poză îl deschide (open, src = data-src), clicul pe imagine și Esc nu-l închid, ╳ și fundalul îl închid; fără navigare',
    egal(l1, ['dg-carousel-lightbox open', '/fixturi/harta-proba-1280x920.png']) && l2[0] === 'dg-carousel-lightbox open' && l3[0] === 'dg-carousel-lightbox'
    && l4[0] === 'dg-carousel-lightbox' && url.endsWith('/pagina/carusel'), { l1, l2, l3, l4, url });
  const cutie1 = await f.evaluate(() => { const r = document.querySelector('.dica_divi_carousel_1 .swiper-container').getBoundingClientRect(); return [r.x, r.y, r.width, r.height]; });
  await p.page.mouse.move(cutie1[0] + 300, cutie1[1] + 40);
  await p.page.mouse.down();
  await p.page.mouse.move(cutie1[0] + 360, cutie1[1] + 40, { steps: 5 });
  await p.page.mouse.up();
  const l5 = await lb();
  verifica('clicul de la sfârșitul unei trageri nu deschide lightbox-ul', l5[0] === 'dg-carousel-lightbox', l5);
  // Ascuns, apoi afișat
  const m = await rezumat(f, 2);
  verifica('caruselul ascuns (buclă, 4 pe ecran): banda doar cu transition-duration 0ms, 4 duplicate în față și 4 la sfârșit, '
    + 'doar swiper-slide-duplicate-active pe copia slide-ului 4, fără lățimi, paginarea goală', m.latime === 0 && m.wr === 'transition-duration: 0ms;'
    && egal(m.slideuri, [['2', D], ['3', D], ['4', D + ' swiper-slide-duplicate-active'], ['5', D], ['0', ''], ['1', ''], ['2', ''], ['3', ''], ['4', ''], ['5', ''],
      ['0', D], ['1', D], ['2', D], ['3', D]]) && egal(m.stil, [null]) && m.buline[1].length === 0, m);
  await f.evaluate(() => { document.querySelector('.proba-ascuns').classList.remove('proba-ascuns'); window.dispatchEvent(new Event('resize')); });
  await p.page.waitForTimeout(100);
  const n2 = await rezumat(f, 2);
  verifica('afișat (resize): așezarea completă, Oaspete 1 activ la -1123 px, 6 buline', n2.activ === 'Oaspete 1 – Pensiunea Probă' && /translate3d\(-1123px/.test(n2.wr)
    && n2.buline[1].length === 6 && egal(n2.stil, ['width: 250.75px; margin-right: 30px;']), n2);
  const idem = await f.evaluate(() => { const n = document.querySelectorAll('.dica_divi_carouselitem').length; window.axCompat.caruselDg.aplica(); return n === document.querySelectorAll('.dica_divi_carouselitem').length; });
  verifica('aplica() a doua oară: nimic dublat', idem);
  await p.context.close();
  // Telefon: 1 pe ecran, glisarea cu degetul
  const q = await deschide(browser, { cale: '/pagina/carusel', viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, ua: UA.iphone });
  const fq = q.page.mainFrame();
  await q.page.waitForTimeout(200);
  const r = await rezumat(fq, 0);
  const w0 = r.latime;
  verifica('telefon (390): 1 pe ecran, câte un duplicat în față și la sfârșit, lățimea = containerul', r.slideuri.length === 7 && r.wr === 'transition-duration: 0ms; transform: translate3d(-' + (w0 + 30) + 'px, 0px, 0px);'
    && egal(r.stil, ['width: ' + w0 + 'px; margin-right: 30px;']) && egal(r.vizibile, ['Oaspete 1 – Pensiunea Probă']), r);
  const cdp = await q.context.newCDPSession(q.page);
  const cq = await fq.evaluate(() => { const x = document.querySelector('.dica_divi_carousel_0 .swiper-container').getBoundingClientRect(); return [x.x + x.width * 0.8, x.y + x.height / 2]; });
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: cq[0], y: cq[1] }] });
  for (let i = 1; i <= 5; i++) {
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: cq[0] - 30 * i, y: cq[1] }] });
  }
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  await q.page.waitForTimeout(650);
  const sw = await rezumat(fq, 0);
  verifica('glisarea cu degetul (150 px, repede): slide-ul următor', sw.activ === 'Oaspete 2 – Pensiunea Probă', sw.activ);
  await q.context.close();
}

async function verificaGaleria(browser) {
  scrie('== galerie-dge și lightbox-mfp (felia 2–3): masonry, lightbox-ul galeriei și al imaginii Divi');
  const p = await deschide(browser, { cale: '/pagina/galerie' });
  const f = p.page.mainFrame();
  await p.page.waitForTimeout(300);
  const s0 = await stare(f);
  const g = await f.evaluate(() => {
    const w = document.querySelector('.el_masonry_gallery_wrapper');
    return { w: w.getAttribute('style'), el: Array.from(w.querySelectorAll('.el_masonry_gallery_item')).map((x) => x.getAttribute('style')) };
  });
  const parte = (st) => { const m = /^position: absolute; left: ([0-9.]+)%; top: ([0-9.]+)px;$/.exec(st || ''); return m ? [Number(m[1]), Number(m[2])] : null; };
  const ast = [[0, 0], [25.375, 0], [50.75, 0], [76.125, 0], [76.125, 134.375], [0, 194.0625], [50.75, 194.0625]];
  const ok = g.el.every((st, i) => { const x = parte(st); return x && Math.abs(x[0] - ast[i][0]) < 0.01 && Math.abs(x[1] - ast[i][1]) < 0.01; });
  const h = /^position: relative; height: ([0-9.]+)px;$/.exec(g.w || '');
  verifica('fără erori, fără consolă, fără încălcări CSP, nicio cerere spre altă gazdă', curate(p.ev, s0), detaliiCurate(p.ev, s0));
  verifica('masonry (1000 px, 4 coloane de 238.75 + 15): fiecare element în coloana cea mai scurtă, left în %, top în px; grila position: relative cu înălțimea celei mai înalte coloane',
    ok && h && Math.abs(Number(h[1]) - 467.708) < 0.01, g);
  await f.evaluate(() => document.querySelectorAll('.el_masonry_gallery_item img')[1].dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
  await p.page.waitForTimeout(100);
  const lb = () => f.evaluate(() => {
    const w = document.querySelector('.mfp-wrap');
    const b = document.querySelector('.mfp-bg');
    return { wrap: w ? w.outerHTML : null, bg: b ? [b.className, b.getAttribute('style')] : null, ultimii: Array.from(document.body.children).slice(-2).map((x) => x.className.split(' ')[0]),
      html: document.documentElement.getAttribute('style'), src: w ? w.querySelector('.mfp-img').getAttribute('src') : null, focus: document.activeElement === w };
  });
  const o = await lb();
  const ASTEPTAT = '<div class="mfp-wrap mfp-gallery mfp-auto-cursor mfp-img-mobile el_masonry_gallery_lightbox el_dynamic_masonry_gallery_0_lightbox dipl_mfp_none mfp-ready" tabindex="-1" '
    + 'style="overflow: hidden auto;"><div class="mfp-container mfp-s-ready mfp-image-holder"><div class="mfp-content"><div class="mfp-figure"><div class="mfp-close"></div>'
    + '<img class="mfp-img" alt="" src="/fixturi/galerie-3x4.png?n=1" style="max-height: 900px;"><div class="mfp-bottom-bar"><div class="mfp-title"></div></div></div></div>'
    + '<div class="mfp-preloader">Loading...</div><button title="" type="button" class="mfp-arrow mfp-arrow-left mfp-prevent-close"></button>'
    + '<button title="" type="button" class="mfp-arrow mfp-arrow-right mfp-prevent-close"></button></div><button title="Close (Esc)" type="button" class="mfp-close">×</button></div>';
  verifica('lightbox-ul galeriei: marcajul observat (clasele, figura, preloader-ul, săgețile, × în afara containerului), sursa = data-mfp-src, '
    + 'fundalul și wrap-ul la sfârșitul lui body, html overflow: hidden, focusul pe wrap', o.wrap === ASTEPTAT
    && egal(o.bg, ['mfp-bg mfp-img-mobile el_masonry_gallery_lightbox el_dynamic_masonry_gallery_0_lightbox dipl_mfp_none mfp-ready', null])
    && egal(o.ultimii, ['mfp-bg', 'mfp-wrap']) && o.html === 'overflow: hidden;' && o.focus, o);
  await p.page.keyboard.press('ArrowRight');
  const a1 = (await lb()).src;
  await p.page.keyboard.press('ArrowLeft');
  await p.page.keyboard.press('ArrowLeft');
  const a2 = (await lb()).src;
  await f.evaluate(() => document.querySelector('.mfp-arrow-left').dispatchEvent(new MouseEvent('click', { bubbles: true })));
  const a3 = (await lb()).src;
  await f.evaluate(() => document.querySelector('.mfp-img').dispatchEvent(new MouseEvent('click', { bubbles: true })));
  const a4 = await lb();
  verifica('navigarea: → următoarea, ← ← circular (de la a doua la prima, apoi la ultima), săgeata stângă, clicul pe imagine nu închide',
    a1 === '/fixturi/galerie-4x3.png?n=2' && a2 === '/fixturi/galerie-4x3.png?n=0' && a3 === '/fixturi/galerie-2x1.png?n=6' && a4.wrap !== null, { a1, a2, a3 });
  await f.evaluate(() => document.querySelector('.mfp-container').dispatchEvent(new MouseEvent('click', { bubbles: true })));
  const c1 = await lb();
  verifica('clicul pe fundal închide: fundalul și wrap-ul scoase, html fără overflow', c1.wrap === null && c1.bg === null && (c1.html === '' || c1.html === null), c1);
  await f.evaluate(() => document.querySelectorAll('.el_masonry_gallery_item')[0].dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
  await p.page.keyboard.press('Escape');
  const c2 = await lb();
  await f.evaluate(() => document.querySelectorAll('.el_masonry_gallery_item')[0].dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
  await f.evaluate(() => document.querySelector('button.mfp-close').dispatchEvent(new MouseEvent('click', { bubbles: true })));
  const c3 = await lb();
  verifica('Esc și × închid', c2.wrap === null && c3.wrap === null, { c2, c3 });
  // Imaginea Divi: fade, × în figură, închiderea după 500 ms
  await f.evaluate(() => document.querySelector('a.et_pb_lightbox_image').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
  await p.page.waitForTimeout(100);
  const dv = await f.evaluate(() => { const w = document.querySelector('.mfp-wrap'); return [w.className, document.querySelector('.mfp-bg').className,
    !!w.querySelector('.mfp-figure > button.mfp-close'), !!w.querySelector('.mfp-figure figure > img.mfp-img'), w.querySelectorAll('.mfp-arrow').length,
    w.querySelector('.mfp-img').getAttribute('src'), location.pathname]; });
  await p.page.keyboard.press('Escape');
  const dv1 = await f.evaluate(() => { const w = document.querySelector('.mfp-wrap'); return w ? w.className : null; });
  await p.page.waitForTimeout(650);
  const dv2 = await f.evaluate(() => !!document.querySelector('.mfp-wrap'));
  verifica('imaginea Divi: mfp-close-btn-in mfp-fade, × în figură, fără săgeți, sursa = href, fără navigare; Esc: mfp-removing, apoi scos după 500 ms',
    egal(dv, ['mfp-wrap mfp-close-btn-in mfp-auto-cursor mfp-fade mfp-ready', 'mfp-bg mfp-fade mfp-ready', true, true, 0, '/fixturi/galerie-4x3.png?divi', '/pagina/galerie'])
    && dv1 === 'mfp-wrap mfp-close-btn-in mfp-auto-cursor mfp-fade mfp-ready mfp-removing' && dv2 === false, { dv, dv1, dv2 });
  await f.evaluate(() => document.querySelector('a.proba-rau').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
  const rau = await f.evaluate(() => !!document.querySelector('.mfp-wrap'));
  verifica('o adresă nesigură (javascript:) nu deschide nimic', rau === false);
  await p.context.close();
  // Telefon: fundalul pe tot documentul, derularea rămâne
  const q = await deschide(browser, { cale: '/pagina/galerie', viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, ua: UA.iphone });
  const fq = q.page.mainFrame();
  await q.page.waitForTimeout(300);
  await fq.evaluate(() => document.querySelectorAll('.el_masonry_gallery_item')[0].dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
  await q.page.waitForTimeout(100);
  const m = await fq.evaluate(() => ({ bg: document.querySelector('.mfp-bg').getAttribute('style'), wrap: document.querySelector('.mfp-wrap').getAttribute('style'),
    html: document.documentElement.getAttribute('style'), h: document.documentElement.scrollHeight, img: document.querySelector('.mfp-img').getAttribute('style') }));
  verifica('telefon: fundalul position: absolute pe înălțimea documentului, wrap-ul absolut la derularea de acum, html neatins, max-height 844',
    m.bg === 'height: ' + m.h + 'px; position: absolute;' && m.wrap === 'top: 0px; position: absolute;' && m.html === null && m.img === 'max-height: 844px;', m);
  await q.context.close();
  // Filtrele categoriilor (ca pe Galerie; pe live: admin-ajax dge_get_images = exact imaginile cu slug-ul categoriei, în aceeași ordine)
  {
    const r = await deschide(browser, { cale: '/pagina/galerie' });
    const fr = r.page.mainFrame();
    const sr = await stare(fr);
    const grila = () => fr.evaluate(() => {
      const g = document.querySelector('.el_masonry_gallery_wrapper');
      return { n: Array.from(g.querySelectorAll('.el_masonry_gallery_item')).map((e) => e.getAttribute('data-mfp-src').replace(/.*n=/, '')),
        stiluri: Array.from(g.querySelectorAll('.el_masonry_gallery_item')).map((e) => e.getAttribute('style')), grila: g.getAttribute('style'),
        activ: Array.from(document.querySelectorAll('.el_masonry_gallery_filter_categories li')).filter((l) => l.classList.contains('el_masonry_gallery_active_category')).map((l) => l.textContent) };
    });
    const inceput = await grila();
    const clic = async (nume, ms) => {
      const u = await fr.evaluate(async ([nume, ms]) => {
        const g = document.querySelector('.el_masonry_gallery_wrapper');
        const li = Array.from(document.querySelectorAll('.el_masonry_gallery_filter_categories li')).find((l) => l.textContent === nume);
        const t0 = performance.now();
        const urma = [];
        li.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
        while (performance.now() - t0 < ms) {
          await new Promise((x) => requestAnimationFrame(x));
          const prim = g.querySelector('.el_masonry_gallery_item');
          urma.push([Math.round(performance.now() - t0), parseFloat(g.style.opacity || '1'), g.querySelectorAll('.el_masonry_gallery_item').length, prim ? getComputedStyle(prim).opacity : null]);
        }
        return urma;
      }, [nume, ms]);
      return { urma: u, dupa: await grila() };
    };
    const h = await clic('Hotelul', 1100);
    const laMs = (u, t) => u.filter((x) => x[0] <= t).pop();
    verifica('filtrul „Hotelul”: clasa activă mutată; grila se estompează spre 0,2 în ~400 ms (cu toate elementele încă în ea), apoi rămân doar imaginile '
      + 'cu slug-ul hotelul, în ordinea inițială, re-așezate, care apar din opacity 0; la sfârșit grila are opacity: 1 și elementele doar poziția',
    curate(r.ev, sr) && egal(h.dupa.activ, ['Hotelul']) && egal(h.dupa.n, ['0', '2', '4']) && laMs(h.urma, 200)[1] < 0.9 && laMs(h.urma, 200)[1] > 0.3
      && laMs(h.urma, 200)[2] === 7 && h.urma.some((x) => x[2] === 3 && Number(x[3]) < 0.9) && /opacity: 1;$/.test(h.dupa.grila)
      && h.dupa.stiluri.every((s) => /^position: absolute; left: [0-9.]+%; top: [0-9.]+px;$/.test(s)) && egal(h.dupa.stiluri.slice(0, 3).map((s) => /top: 0px;$/.test(s)), [true, true, true]),
    { urma: h.urma.filter((x, k) => k % 4 === 0), dupa: h.dupa });
    const c = await clic('Curte și grădină', 1000);
    const l = await clic('Loc de relaxare', 1000);
    const a = await clic('Loc de relaxare', 300);
    const toate = await clic('Toate', 1000);
    verifica('filtrele: un nume cu diacritice („Curte și grădină” → curte-si-gradina), o imagine în două categorii (Loc de relaxare / Mese si activitati); '
      + 'clicul pe categoria activă nu schimbă nimic; „Toate” (data-category gol) aduce înapoi toate elementele, în ordinea și la pozițiile de la încărcare',
    egal(c.dupa.n, ['6']) && egal(l.dupa.n, ['1']) && egal(a.dupa, l.dupa) && a.urma.every((x) => x[1] === 1) && egal(toate.dupa.n, inceput.n)
      && egal(toate.dupa.stiluri, inceput.stiluri) && egal(toate.dupa.activ, ['Toate']), { c: c.dupa.n, l: l.dupa.n, a: a.urma.slice(0, 3), toate: toate.dupa, inceput });
    await clic('Hotelul', 1100);
    const lb = await fr.evaluate(async () => {
      document.querySelectorAll('.el_masonry_gallery_item img')[1].dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
      await new Promise((x) => setTimeout(x, 150));
      const s = [document.querySelector('.mfp-img').getAttribute('src')];
      document.querySelector('.mfp-arrow-right').dispatchEvent(new MouseEvent('click', { bubbles: true }));
      await new Promise((x) => setTimeout(x, 150));
      s.push(document.querySelector('.mfp-img').getAttribute('src'));
      document.querySelector('.mfp-arrow-right').dispatchEvent(new MouseEvent('click', { bubbles: true }));
      await new Promise((x) => setTimeout(x, 150));
      s.push(document.querySelector('.mfp-img').getAttribute('src'));
      return s;
    });
    verifica('lightbox-ul după filtru: setul = elementele din grilă (Hotelul: 2 → 4 → 0, circular)', egal(lb, ['/fixturi/galerie-4x3.png?n=2', '/fixturi/galerie-3x4.png?n=4',
      '/fixturi/galerie-4x3.png?n=0']), lb);
    await r.context.close();
  }
  {
    const r = await deschide(browser, { cale: '/pagina/galerie', reducedMotion: 'reduce' });
    const x = await r.page.mainFrame().evaluate(() => {
      document.querySelectorAll('.el_masonry_gallery_filter_categories li')[1].dispatchEvent(new MouseEvent('click', { bubbles: true }));
      const g = document.querySelector('.el_masonry_gallery_wrapper');
      return [g.querySelectorAll('.el_masonry_gallery_item').length, g.style.opacity, getComputedStyle(g.querySelector('.el_masonry_gallery_item')).opacity];
    });
    verifica('filtrul cu prefers-reduced-motion: reduce: schimbarea pe loc, fără estompare', egal(x, [3, '1', '1']), x);
    await r.context.close();
  }
}

async function verificaDivimenus(browser) {
  scrie('== divimenus (felia 2–3): coloanele, mutarea popup-urilor, pinul care iese, deschiderea și închiderea');
  const p = await deschide(browser, { cale: '/pagina/divimenus' });
  const f = p.page.mainFrame();
  await p.page.waitForTimeout(200);
  const s0 = await stare(f);
  const a = await f.evaluate(() => ({ copii: Array.from(document.querySelector('.et-l.et-l--post').children).map((x) => x.id || x.className),
    col: [document.querySelector('.proba-col-pini').className, document.querySelector('.proba-col-grila').className, document.querySelector('.proba-col-fara').className],
    pin: [document.querySelector('.et_pb_divimenus_0').getAttribute('style'), document.querySelector('.et_pb_divimenus_0 nav').getAttribute('style'),
      document.querySelector('.et_pb_divimenus_flex_0').getAttribute('style'), document.querySelector('.et_pb_divimenus_flex_0 nav').getAttribute('style')] }));
  verifica('fără erori, fără consolă, fără încălcări CSP, nicio cerere spre altă gazdă', curate(p.ev, s0), detaliiCurate(p.ev, s0));
  verifica('pornirea: coloanele cu meniuri (pinii și grila) dd-has-divimenu (cealaltă nu), popup-urile (și ale grilei) mutate primele în .et-l--post, în ordine inversă; '
    + 'pinul care iese la dreapta: overflow-x: auto pe modul, margin-bottom = înălțimea etichetei și margin-left = jumătate din lățimea ei pe nav; celălalt neatins',
    egal(a.copii, ['et_pb_divimenus_flex_item_0_popup', 'et_pb_divimenus_item_0_popup', 'et_builder_inner_content']) && a.col[0].endsWith(' dd-has-divimenu')
    && a.col[1].endsWith(' dd-has-divimenu') && !a.col[2].includes('dd-has-divimenu') && egal(a.pin, ['overflow-x: auto;', 'margin-bottom: 33.4062px; margin-left: 74px;', null, null]), a);
  await p.page.setViewportSize({ width: 1700, height: 900 });
  await p.page.waitForTimeout(150);
  const b = await f.evaluate(() => [document.querySelector('.et_pb_divimenus_0').getAttribute('style'), document.querySelector('.et_pb_divimenus_0 nav').getAttribute('style')]);
  verifica('resize: pinul care nu mai iese își pierde stilurile', egal(b, ['', '']) || egal(b, [null, null]), b);
  await p.page.setViewportSize({ width: 1440, height: 900 });
  const st = () => f.evaluate(() => { const x = document.getElementById('et_pb_divimenus_item_0_popup');
    return [x.className, x.getAttribute('style'), document.body.className.split(' ').filter((k) => /^dd-/.test(k)), location.hash]; });
  await f.evaluate(() => document.querySelector('.et_pb_divimenus_item_0 a.dd-modal').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
  const o1 = await st();
  await f.evaluate(() => document.querySelector('.proba-card-0 .proba-card').dispatchEvent(new MouseEvent('click', { bubbles: true })));
  const o2 = await st();
  await f.evaluate(() => document.querySelector('#et_pb_divimenus_item_0_popup .dd-close-icon').dispatchEvent(new MouseEvent('click', { bubbles: true })));
  const o3 = await st();
  verifica('deschiderea: open, display: flex, body dd-popup-active și --disable-page-scroll, fără navigare; clicul în card nu închide; X-ul închide (display: none, clasele scoase)',
    egal(o1, ['dd-popup-c et_pb_section et_pb_column_4_4 open', 'background-color: rgba(0, 0, 0, 0.4); justify-content: center; align-items: center; display: flex;',
      ['dd-popup-active', 'dd-popup-active--disable-page-scroll'], '']) && egal(o2, o1)
    && egal(o3, ['dd-popup-c et_pb_section et_pb_column_4_4', 'background-color: rgba(0, 0, 0, 0.4); justify-content: center; align-items: center; display: none;', [], '']), { o1, o2, o3 });
  await f.evaluate(() => document.querySelector('.et_pb_divimenus_item_0 .dd-title').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
  const e1 = (await st())[0];
  await p.page.keyboard.press('Escape');
  const e2 = (await st())[0];
  await f.evaluate(() => document.querySelector('.et_pb_divimenus_item_0 a.dd-modal').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
  await f.evaluate(() => document.getElementById('et_pb_divimenus_item_0_popup').dispatchEvent(new MouseEvent('click', { bubbles: true })));
  const e3 = (await st())[0];
  verifica('eticheta deschide; Esc închide; clicul pe fundal (în afara cutiei) închide', e1.endsWith(' open') && !e2.endsWith(' open') && !e3.endsWith(' open'), { e1, e2, e3 });
  // slideup / slidedown
  await f.evaluate(() => {
    window.__urma = [];
    const c = document.querySelector('#et_pb_divimenus_flex_item_0_popup .dd-menu-item-modal');
    const t0 = performance.now();
    const pas = () => { window.__urma.push([Math.round(performance.now() - t0), c.style.transform]); if (performance.now() - t0 < 700) requestAnimationFrame(pas); };
    document.querySelector('.et_pb_divimenus_flex_item_0 a.dd-modal').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    requestAnimationFrame(pas);
  });
  await p.page.waitForTimeout(800);
  const urma = await f.evaluate(() => window.__urma);
  const y = urma.map(([t, tr]) => [t, tr === 'none' ? 0 : parseFloat((/translateY\(([-0-9.]+)px\)/.exec(tr) || [0, NaN])[1])]);
  const mijloc = y.filter(([t]) => t >= 200 && t <= 300).map(([, v]) => v);
  verifica('slideup: cutia pornește de la translateY(400px), coboară simetric („swing”, ~jumătate la 250 ms), ajunge la transform: none după ~500 ms',
    y.length > 5 && y[0][1] > 380 && mijloc.length > 0 && mijloc.every((v) => v > 80 && v < 320) && urma[urma.length - 1][1] === 'none', urma);
  await f.evaluate(() => document.querySelector('#et_pb_divimenus_flex_item_0_popup .dd-close-icon').dispatchEvent(new MouseEvent('click', { bubbles: true })));
  await p.page.waitForTimeout(200);
  const sd1 = await f.evaluate(() => getComputedStyle(document.getElementById('et_pb_divimenus_flex_item_0_popup')).display);
  await p.page.waitForTimeout(500);
  const sd2 = await f.evaluate(() => [getComputedStyle(document.getElementById('et_pb_divimenus_flex_item_0_popup')).display, document.body.className.includes('dd-popup-active')]);
  verifica('slidedown: popup-ul rămâne afișat cât coboară cutia, apoi display: none și derularea deblocată', sd1 === 'flex' && egal(sd2, ['none', false]), { sd1, sd2 });
  const idem = await f.evaluate(() => { window.axCompat.divimenus.aplica(); return Array.from(document.querySelector('.et-l.et-l--post').children).map((x) => x.id || x.className); });
  verifica('aplica() a doua oară: nimic mutat din nou', egal(idem, ['et_pb_divimenus_flex_item_0_popup', 'et_pb_divimenus_item_0_popup', 'et_builder_inner_content']), idem);
  // Meniul flex plutitor (ca pe Obiective, observat pe live): butonul comută lista, elementele derulează la ancore
  const fl = () => f.evaluate(() => { const n = document.querySelector('.proba-flex-plutitor nav'); const b = n.querySelector('.dd-menu-button-content');
    return [n.className.includes('dd-divimenu-open'), b.className, b.getAttribute('aria-pressed'), getComputedStyle(n.querySelector('.et_pb_divimenus_flex_item')).visibility]; });
  const z0 = await fl();
  await f.evaluate(() => document.querySelector('.proba-flex-plutitor .dd-menu-button-content').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
  const z1 = await fl();
  const dr = await f.evaluate(async () => {
    window.scrollTo(0, 0);
    const tinta = document.getElementById('proba-dm-varf').getBoundingClientRect().top + scrollY;
    document.querySelector('.proba-flex-plutitor .et_pb_divimenus_flex_item_2 .dd-item').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    await new Promise((x) => setTimeout(x, 400));
    const mij = scrollY;
    await new Promise((x) => setTimeout(x, 550));
    return { tinta, mij, final: scrollY, hash: location.hash };
  });
  const z2 = await fl();
  await f.evaluate(() => { document.querySelector('#proba-dm-tinta').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })); });
  await p.page.keyboard.press('Escape');
  const z3 = await fl();
  await f.evaluate(() => document.querySelector('.proba-flex-plutitor .dd-menu-button').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
  const z4 = await fl();
  verifica('meniul flex plutitor: închis la încărcare (elementele ascunse de CSS); clicul pe buton → nav dd-divimenu-open, aria-pressed true, hover pe buton; '
    + 'un element derulează lin (~800 ms) la ancora lui, fără hash, iar meniul rămâne deschis; clicul în afară și Esc nu-l închid; al doilea clic (și pe '
    + 'cutia butonului) îl închide', egal(z0, [false, 'dd-item dd-menu-button-content dd-icon-content notranslate', 'false', 'hidden'])
    && egal(z1, [true, 'dd-item dd-menu-button-content dd-icon-content notranslate hover', 'true', 'visible']) && dr.hash === '' && Math.abs(dr.final - dr.tinta) <= 1
    && dr.mij > dr.tinta * 0.2 && dr.mij < dr.tinta * 0.8 && z2[0] === true && z3[0] === true && egal(z4, [false, 'dd-item dd-menu-button-content dd-icon-content notranslate hover', 'false', 'hidden']),
  { z0, z1, dr, z2, z3, z4 });
  const k = await f.evaluate(() => {
    const b = document.querySelector('.proba-flex-plutitor .dd-menu-button-content');
    const n = b.closest('nav');
    const r = [];
    b.dispatchEvent(new MouseEvent('mouseout', { bubbles: true, relatedTarget: document.body }));
    r.push(b.classList.contains('hover'));
    b.dispatchEvent(new MouseEvent('mouseover', { bubbles: true, relatedTarget: document.body }));
    r.push(b.classList.contains('hover'));
    b.focus();
    b.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
    r.push(n.classList.contains('dd-divimenu-open'));
    const sp = new KeyboardEvent('keydown', { key: ' ', bubbles: true, cancelable: true });
    b.dispatchEvent(sp);
    r.push(n.classList.contains('dd-divimenu-open'), sp.defaultPrevented);
    return r;
  });
  verifica('meniul flex: hover pus și scos de trecerea mouse-ului; Enter îl deschide, Space îl închide (fără derularea paginii)', egal(k, [false, true, true, false, true]), k);
  await p.context.close();
}

async function verificaVideo(browser) {
  scrie('== video (felia 3): coperta pornește video-ul și se estompează');
  const p = await deschide(browser, { cale: '/pagina/video', permise: ERORI_ASTEPTATE, init: () => {
    window.__play = [];
    HTMLMediaElement.prototype.play = function () { window.__play.push([this.closest('.et_pb_video').className, Math.round(performance.now())]); return Promise.resolve(); };
  } });
  const f = p.page.mainFrame();
  await p.page.waitForTimeout(200);
  await f.evaluate(() => {
    window.__urma = [];
    const c = document.querySelector('.et_pb_video_0 .et_pb_video_overlay');
    const t0 = performance.now();
    window.__t0 = t0;
    const pas = () => { window.__urma.push([Math.round(performance.now() - t0), c.style.opacity, getComputedStyle(c).display]); if (performance.now() - t0 < 700) requestAnimationFrame(pas); };
    document.querySelector('.et_pb_video_0 .et_pb_video_play').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    requestAnimationFrame(pas);
  });
  await p.page.waitForTimeout(800);
  const r = await f.evaluate(() => ({ play: window.__play.map((x) => [x[0], x[1] - Math.round(window.__t0)]), urma: window.__urma, stil: document.querySelector('.et_pb_video_0 .et_pb_video_overlay').getAttribute('style'),
    hash: location.hash, atribute: document.querySelector('.et_pb_video_0 .et_pb_video_overlay').getAttributeNames() }));
  const mij = r.urma.filter(([t]) => t >= 220 && t <= 280).map(([, o]) => Number(o));
  verifica('clicul pe copertă: play() o dată, imediat (sub 50 ms); opacitatea scade simetric („swing”, ~0,5 la 250 ms) și coperta ajunge la display: none; fără navigare, fără atribute noi',
    r.play.length === 1 && r.play[0][0] === 'et_pb_module et_pb_video et_pb_video_0' && r.play[0][1] < 50 && mij.length > 0 && mij.every((o) => o > 0.25 && o < 0.75)
    && r.urma[r.urma.length - 1][2] === 'none' && r.stil === 'background-image:url(/fixturi/galerie-4x3.png); opacity: 0; display: none;'.replace('background-image:url(/fixturi/galerie-4x3.png);', 'background-image: url("/fixturi/galerie-4x3.png");')
    && r.hash === '' && egal(r.atribute, ['class', 'style']), r);
  await f.evaluate(() => document.querySelector('.et_pb_video_1 video').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
  const r2 = await f.evaluate(() => window.__play.length);
  verifica('video-ul fără copertă: nimic de la runtime (controalele native)', r2 === 1, r2);
  await p.context.close();
}

async function verificaUrmarirea(browser) {
  scrie('== urmarire (trackerele după acord, pe categorie; managerul din Cookie Policy)');
  const TRACKERE = ['https://www.googletagmanager.com/gtag/js?id=GT-PROBA123', 'https://www.clarity.ms/tag/proba6789?ref=wordpress',
    'https://www.googletagmanager.com/gtm.js?id=GTM-PROBA45'];
  const tr = (l) => l.filter((u) => !u.startsWith('https://www.google.com/maps/'));
  const coada = (f) => f.evaluate(() => ({
    dl: Array.isArray(window.dataLayer) ? window.dataLayer.map((x) => (Object.prototype.toString.call(x) === '[object Arguments]' ? ['args'].concat(JSON.parse(JSON.stringify(Array.from(x).map((v) => (v instanceof Date ? 'data' : v))))) : x)) : null,
    cl: typeof window.clarity === 'function' ? (window.clarity.q || []).map((a) => JSON.parse(JSON.stringify(Array.from(a)))) : null,
    pornite: window.axCompat.urmarire.pornite().sort(),
    scripturi: Array.from(document.scripts).slice(0, 3).map((x) => x.getAttribute('src')),
  }));
  const clic = (f, sel) => f.evaluate((sel) => { document.querySelector(sel).dispatchEvent(new MouseEvent('click', { bubbles: true })); }, sel);
  // 1. Prima vedere: nimic
  const p = await deschide(browser, { cale: '/pagina/urmarire', straineJs: true });
  const f = p.page.mainFrame();
  await p.page.waitForTimeout(300);
  const s0 = await stare(f);
  const c0 = await coada(f);
  verifica('prima vedere: nicio cerere spre gazdele trackerelor (nici altundeva), fără dataLayer și fără clarity, fără erori/încălcări CSP',
    curate(p.ev, s0) && c0.dl === null && c0.cl === null && c0.pornite.length === 0, { ev: detaliiCurate(p.ev, s0), c0 });
  // 2. Acceptă: toate trei, o dată fiecare, înaintea primului script
  await clic(f, '.cmplz-accept');
  await p.page.waitForTimeout(300);
  const c1 = await coada(f);
  const t1 = tr(p.ev.straine);
  verifica('Acceptă: câte o cerere spre fiecare tracker (gtag, clarity, GTM o dată; al doilea gtag, Ads, fără alt gtag.js), cu id-urile din configurație; '
    + 'scripturile înaintea primului script',
    egal(t1.slice().sort(), TRACKERE.slice().sort()) && egal(c1.pornite, ['clarity', 'gtag', 'gtag_ads', 'gtm'])
    && c1.scripturi.filter((x) => TRACKERE.includes(x)).length === 3, { t1, c1 });
  const ACORD_TOT = { ad_personalization: 'granted', ad_storage: 'granted', ad_user_data: 'granted', analytics_storage: 'granted',
    functionality_storage: 'granted', personalization_storage: 'granted', security_storage: 'granted' };
  const ACORD_IMPLICIT = { ad_personalization: 'denied', ad_storage: 'denied', ad_user_data: 'denied', analytics_storage: 'denied',
    functionality_storage: 'denied', personalization_storage: 'denied', security_storage: 'denied', wait_for_update: 500 };
  verifica('coada gtag: întâi semnalele de acord Google (consent default totul refuzat, apoi update cu ce s-a acceptat, Consent Mode v2), apoi ca pe live: '
    + 'set linker (gazda), js, set din seturi, config cu parametrii; gtm.start; config-ul al doilea gtag (Ads); clarity: consentv2 cu ambele acordate',
    egal(c1.dl.slice(0, 6), [['args', 'consent', 'default', ACORD_IMPLICIT], ['args', 'consent', 'update', ACORD_TOT],
      ['args', 'set', 'linker', { domains: ['127.0.0.1'] }], ['args', 'js', 'data'], ['args', 'set', 'developer_id.proba', true],
      ['args', 'config', 'GT-PROBA123', { googlesitekit_post_type: 'page' }]]) && c1.dl[6].event === 'gtm.js' && typeof c1.dl[6]['gtm.start'] === 'number'
    && egal(c1.dl.slice(7), [['args', 'config', 'AW-PROBA9', {}]])
    && egal(c1.cl, [['consentv2', { analytics_Storage: 'granted', ad_Storage: 'granted' }]]), c1);
  // 3. Reîncărcarea: pornesc la încărcare, o singură dată
  const n1 = p.ev.straine.length;
  await p.page.reload({ waitUntil: 'load' });
  await p.page.waitForTimeout(300);
  const t2 = tr(p.ev.straine.slice(n1));
  verifica('reîncărcarea după acord: trackerele pornesc la încărcare, câte o cerere', egal(t2.slice().sort(), TRACKERE.slice().sort()), t2);
  await p.context.close();
  // 4. Respinge, doar marketing: nimic
  const fara = async (actiune) => {
    const q = await deschide(browser, { cale: '/pagina/urmarire', straineJs: true });
    const g = q.page.mainFrame();
    await actiune(g);
    await q.page.waitForTimeout(300);
    const r = { straine: tr(q.ev.straine), c: await coada(g) };
    await q.context.close();
    return r;
  };
  const re = await fara((g) => clic(g, '.cmplz-deny'));
  verifica('Respinge: nicio cerere spre trackere, nimic pornit', re.straine.length === 0 && re.c.pornite.length === 0 && re.c.dl === null, re);
  const mk = await fara(async (g) => { await clic(g, '.cmplz-view-preferences'); await g.evaluate(() => { document.getElementById('cmplz-marketing-optin').checked = true; }); await clic(g, '.cmplz-save-preferences'); });
  verifica('doar marketing: pornește doar gtag-ul de marketing (Ads), cu gtag.js-ul lui; semnalele de acord cu reclamele acordate și statisticile refuzate',
    egal(mk.straine, ['https://www.googletagmanager.com/gtag/js?id=AW-PROBA9']) && egal(mk.c.pornite, ['gtag_ads'])
    && egal(mk.c.dl, [['args', 'consent', 'default', ACORD_IMPLICIT], ['args', 'consent', 'update', Object.assign({}, ACORD_TOT, { analytics_storage: 'denied',
      personalization_storage: 'denied' })], ['args', 'set', 'linker', { domains: ['127.0.0.1'] }], ['args', 'js', 'data'], ['args', 'config', 'AW-PROBA9', {}]]), mk);
  // Evenimentele magazinului: din ax-date (purchase) și din axCompat.urmarire.eveniment (add_to_cart), doar după acord, o dată.
  const ADAUGARE = { currency: 'RON', value: 75, items: [{ item_id: '78', item_name: 'Curs online', price: 75, quantity: 1 }] };
  const evenimente = (dl) => (dl || []).filter((x) => Array.isArray(x) && x[1] === 'event');
  const qe = await deschide(browser, { cale: '/pagina/urmarire-ev', straineJs: true });
  const ge = qe.page.mainFrame();
  await qe.page.waitForTimeout(300);
  const inainte = await ge.evaluate((a) => [window.axCompat.urmarire.eveniment('add_to_cart', a), window.axCompat.urmarire.eveniment('pixel', a),
    window.axCompat.urmarire.eveniment('add_to_cart', { currency: 'RON', items: [{ item_id: '<x>', item_name: 'x' }] }),
    window.axCompat.urmarire.eveniment('purchase', { currency: 'RON', items: [{ item_id: '1', item_name: 'x' }] })], ADAUGARE);
  const ce0 = await coada(ge);
  await clic(ge, '.cmplz-accept');
  await qe.page.waitForTimeout(300);
  const ce1 = await coada(ge);
  await ge.evaluate((a) => window.axCompat.urmarire.eveniment('add_to_cart', a), ADAUGARE);
  const ce2 = await coada(ge);
  await qe.context.close();
  verifica('evenimentele: înainte de acord nimic în dataLayer (un nume necunoscut, un id cu „<” și un purchase fără transaction_id refuzate); după Acceptă, '
    + 'purchase din ax-date și add_to_cart din coadă, după config-uri, o dată; unul nou după acord pleacă pe loc',
    egal(inainte, [true, false, false, false]) && ce0.dl === null
    && egal(evenimente(ce1.dl), [['args', 'event', 'purchase', EV_CUMPARARE.params], ['args', 'event', 'add_to_cart', ADAUGARE]])
    && ce1.dl.findIndex((x) => Array.isArray(x) && x[1] === 'event') > ce1.dl.findIndex((x) => Array.isArray(x) && x[1] === 'config' && x[2] === 'AW-PROBA9')
    && evenimente(ce2.dl).length === 3, { inainte, ce1, ce2 });
  const re2 = await fara(async (g) => { await g.evaluate(() => { window.__ev = window.axCompat.urmarire.eveniment('add_to_cart',
    { currency: 'RON', value: 1, items: [{ item_id: '1', item_name: 'x', price: 1, quantity: 1 }] }); }); await clic(g, '.cmplz-deny'); });
  verifica('evenimentele cu Respinge: niciunul nu pleacă (nimic în dataLayer, nicio cerere)', re2.c.dl === null && re2.straine.length === 0, re2);
  // 5. Managerul din Cookie Policy
  const m = await deschide(browser, { cale: '/pagina/manager', straineJs: true });
  const fm = m.page.mainFrame();
  await m.page.waitForTimeout(300);
  const sm = await stare(fm);
  const am = await fm.evaluate(() => {
    const c = document.getElementById('cmplz-manage-consent-container');
    return { cat: Array.from(c.querySelectorAll('.cmplz-category')).map((x) => x.className), copii: Array.from(c.children).map((x) => x.className),
      sablon: !!document.getElementById('ax-cmplz-sablon'), nj: document.getElementById('cmplz-manage-consent-container-nojavascript').getAttribute('style'),
      stil: c.getAttribute('style'),
      bifate: Array.from(c.querySelectorAll('input.cmplz-consent-checkbox')).map((x) => x.id + ':' + x.checked), banner: !!document.querySelector('.cmplz-cookiebanner'),
      ids: Array.from(document.querySelectorAll('[id="cmplz-statistics-optin"]')).length };
  });
  verifica('managerul: categoriile bannerului copiate în container (din șablon, apoi șablonul scos), textul fără JS cu display: none, '
    + 'doar funcțional bifat, niciun banner, niciun id dublat, nicio cerere spre trackere', curate(m.ev, sm) && egal(am.copii, ['cmplz-categories'])
    && egal(am.cat, ['cmplz-category cmplz-functional', 'cmplz-category cmplz-statistics', 'cmplz-category cmplz-marketing']) && am.sablon === false
    && am.nj === 'display: none;' && am.stil === 'display: block;' && egal(am.bifate, ['cmplz-functional-optin:true', 'cmplz-statistics-optin:false', 'cmplz-marketing-optin:false'])
    && am.banner === false && am.ids === 1, { am, ev: detaliiCurate(m.ev, sm) });
  await fm.evaluate(() => { const i = document.getElementById('cmplz-statistics-optin'); i.checked = true; i.dispatchEvent(new Event('change', { bubbles: true })); });
  await m.page.waitForTimeout(300);
  const bm = await fm.evaluate(() => ({ cookie: document.cookie.split('; ').sort(), body: document.body.classList.contains('cmplz-statistics') }));
  verifica('bifarea Statistici scrie acordul pe loc (statistics allow, functional allow, policy_id, banner-status dismissed), body cmplz-statistics, trackerele pornesc',
    egal(bm.cookie, ['cmplz_banner-status=dismissed', 'cmplz_functional=allow', 'cmplz_policy_id=7', 'cmplz_statistics=allow']) && bm.body
    && egal(tr(m.ev.straine).slice().sort(), TRACKERE.slice().sort()), { bm, straine: m.ev.straine });
  // Retragerea: cookie-urile trackerelor șterse, o reîncărcare, apoi nimic
  await fm.evaluate(() => { document.cookie = '_ga=GA1.1.proba;path=/'; document.cookie = '_ga_PROBA=GS1.1.proba;path=/'; document.cookie = '_clck=proba;path=/'; document.cookie = 'pastrat=1;path=/'; });
  let incarcari = 0;
  m.page.on('load', () => { incarcari++; });
  const n2 = m.ev.straine.length;
  await fm.evaluate(() => { const i = document.getElementById('cmplz-statistics-optin'); i.checked = false; i.dispatchEvent(new Event('change', { bubbles: true })); });
  await m.page.waitForTimeout(1200);
  const rm = await m.page.mainFrame().evaluate(() => ({ cookie: document.cookie.split('; ').sort(), bifat: document.getElementById('cmplz-statistics-optin').checked }));
  verifica('retragerea Statistici: _ga, _ga_*, _clck șterse (celelalte rămân), statistics deny, o singură reîncărcare, după ea nicio cerere spre trackere',
    egal(rm.cookie, ['cmplz_banner-status=dismissed', 'cmplz_functional=allow', 'cmplz_policy_id=7', 'cmplz_statistics=deny', 'pastrat=1']) && incarcari === 1
    && rm.bifat === false && tr(m.ev.straine.slice(n2)).length === 0, { rm, incarcari, straine: m.ev.straine.slice(n2) });
  await m.context.close();
  // 6. Configurația refuzată: un src pe http sau un fel necunoscut nu pornește nimic
  const pr = await deschide(browser, { cale: '/pagina/urmarire', straineJs: true, init: () => {
    const orig = JSON.parse; let gata = false;
    JSON.parse = function (t) { const v = orig.apply(this, arguments); if (!gata && v && v.ax_urmarire) { gata = true; v.ax_urmarire = [{ fel: 'gtag', categorie: 'statistics', id: 'GT-PROBA123', src: 'http://rau.proba/x.js' }, { fel: 'pixel', categorie: 'statistics', id: 'abcd', src: 'https://www.googletagmanager.com/x' }]; } return v; };
  } });
  await clic(pr.page.mainFrame(), '.cmplz-accept');
  await pr.page.waitForTimeout(300);
  const cr = await coada(pr.page.mainFrame());
  verifica('configurația refuzată (src pe http, fel necunoscut): nicio cerere spre trackere după Acceptă', tr(pr.ev.straine).length === 0 && cr.pornite.length === 0,
    { straine: pr.ev.straine, cr });
  await pr.context.close();
}

// Urma unui clic pe titlul unui toggle: [ms, înălțimea conținutului, starea din clasă, style], la fiecare cadru.
const urmaToggle = (f, n, actiuni, ms) => f.evaluate(async ([n, actiuni, ms]) => {
  const m = document.querySelector('.et_pb_toggle_' + n);
  const c = m.querySelector('.et_pb_toggle_content');
  const rez = [];
  const t0 = performance.now();
  let gata = false;
  const stareClasa = () => (m.classList.contains('et_pb_toggle_open') ? 'open' : '') + (m.classList.contains('et_pb_toggle_close') ? 'close' : '');
  const pas = () => {
    rez.push([Math.round(performance.now() - t0), Math.round(c.getBoundingClientRect().height * 10) / 10, stareClasa(), c.getAttribute('style')]);
    if (!gata) {
      requestAnimationFrame(pas);
    }
  };
  requestAnimationFrame(pas);
  for (const [dupa, unde] of actiuni) {
    await new Promise((r) => setTimeout(r, dupa));
    document.querySelector(unde).dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
  }
  await new Promise((r) => setTimeout(r, ms));
  gata = true;
  return { urma: rez, clasa: m.getAttribute('class'), stil: c.getAttribute('style'), inaltime: c.getBoundingClientRect().height };
}, [n, actiuni, ms]);
const laMomentul = (u, t) => { const x = u.filter((p) => p[0] <= t); return x.length ? x[x.length - 1] : null; };

async function verificaToggle(browser) {
  scrie('== toggle (felia 3, toggle.md): deschiderea și închiderea în 700 ms „swing”, clasele la sfârșit, acordeonul, fără tastatură');
  const { context, page, ev } = await deschide(browser, { cale: '/pagina/toggle' });
  const f = page.mainFrame();
  const s = await stare(f);
  verifica('fără erori, fără consolă, fără încălcări CSP, nicio cerere spre altă gazdă; nimic schimbat la încărcare', curate(ev, s)
    && (await f.evaluate(() => Array.from(document.querySelectorAll('.et_pb_toggle_content')).every((c) => !c.hasAttribute('style')))), detaliiCurate(ev, s));
  const H = 170;
  const d = await urmaToggle(f, 0, [[0, '.et_pb_toggle_0 .et_pb_toggle_title']], 850);
  const mij = laMomentul(d.urma, 350);
  const ultimaInchisa = d.urma.filter((p) => p[2] === 'close').pop();
  verifica('clic pe titlu: conținutul crește de la 0 la toată înălțimea (20 + 5 × 30 px) pe „swing” în 700 ms (≈ jumătate la 350 ms), cu style-ul '
    + 'de pe live (display, overflow, height, padding-top, margin-top, padding-bottom, margin-bottom, în ordinea asta), clasa schimbată abia la sfârșit',
  d.clasa === 'et_pb_module et_pb_toggle et_pb_toggle_0 et_pb_toggle_item et_pb_text_align_left et_pb_toggle_open' && d.stil === 'display: block;'
    && Math.abs(d.inaltime - H) < 0.5 && mij && mij[1] > H * 0.3 && mij[1] < H * 0.7 && laMomentul(d.urma, 60)[1] < H * 0.1
    && ultimaInchisa && ultimaInchisa[0] > 600 && /^display: block; overflow: hidden; height: [0-9.]+px; padding-top: [0-9.e-]+px; margin-top: 0px; padding-bottom: 0px; margin-bottom: 0px;$/.test(mij[3]),
  { clasa: d.clasa, stil: d.stil, mij, ultimaInchisa, urma: d.urma.slice(0, 4) });
  const i = await urmaToggle(f, 0, [[0, '.et_pb_toggle_0 .et_pb_toggle_title']], 850);
  verifica('al doilea clic: închiderea de la înălțimea de acum la 0 în 700 ms, apoi display:none rămâne în style și et_pb_toggle_open → et_pb_toggle_close',
    i.clasa === 'et_pb_module et_pb_toggle et_pb_toggle_0 et_pb_toggle_item et_pb_text_align_left et_pb_toggle_close' && i.stil === 'display: none;'
    && laMomentul(i.urma, 350)[1] > H * 0.3 && laMomentul(i.urma, 350)[1] < H * 0.7 && laMomentul(i.urma, 350)[2] === 'open', { clasa: i.clasa, stil: i.stil, mij: laMomentul(i.urma, 350) });
  const dublu = await urmaToggle(f, 0, [[0, '.et_pb_toggle_0 .et_pb_toggle_title'], [120, '.et_pb_toggle_0 .et_pb_toggle_title']], 850);
  const maxim = Math.max.apply(null, dublu.urma.map((p) => p[1]));
  verifica('clic dublu la 120 ms: animația se întoarce din punctul atins (sub un sfert), închis la capăt, fără clasa open în tot acest timp',
    dublu.clasa.endsWith('et_pb_toggle_close') && dublu.stil === 'display: none;' && maxim > 0 && maxim < H * 0.25 && dublu.urma.every((p) => p[2] === 'close'), { maxim, clasa: dublu.clasa });
  const ambele = await f.evaluate(async () => {
    document.querySelector('.et_pb_toggle_0 .et_pb_toggle_title').dispatchEvent(new MouseEvent('click', { bubbles: true }));
    document.querySelector('.et_pb_toggle_1 .et_pb_toggle_title').dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await new Promise((r) => setTimeout(r, 800));
    document.querySelector('.et_pb_toggle_1 .proba-rand').dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await new Promise((r) => setTimeout(r, 100));
    return [0, 1].map((n) => document.querySelector('.et_pb_toggle_' + n).classList.contains('et_pb_toggle_open'));
  });
  verifica('două toggle-uri sunt independente (ambele deschise); clicul în conținut nu închide nimic', egal(ambele, [true, true]), ambele);
  const ac = await f.evaluate(async () => {
    const st = () => [2, 3].map((n) => document.querySelector('.et_pb_toggle_' + n).classList.contains('et_pb_toggle_open'));
    const r = { start: st() };
    document.querySelector('.et_pb_toggle_2 .et_pb_toggle_title').dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await new Promise((x) => setTimeout(x, 800));
    r.peDeschis = st();
    document.querySelector('.et_pb_toggle_3 .et_pb_toggle_title').dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await new Promise((x) => setTimeout(x, 350));
    r.mijloc = [2, 3].map((n) => Math.round(document.querySelector('.et_pb_toggle_' + n + ' .et_pb_toggle_content').getBoundingClientRect().height));
    await new Promise((x) => setTimeout(x, 500));
    r.dupa = st();
    r.stiluri = [2, 3].map((n) => document.querySelector('.et_pb_toggle_' + n + ' .et_pb_toggle_content').getAttribute('style'));
    return r;
  });
  verifica('acordeonul: clicul pe elementul deschis nu face nimic; deschiderea altuia îl închide pe cel deschis, în aceeași animație',
    egal(ac.start, [true, false]) && egal(ac.peDeschis, [true, false]) && egal(ac.dupa, [false, true]) && ac.mijloc[0] > 30 && ac.mijloc[0] < 140
    && ac.mijloc[1] > 30 && ac.mijloc[1] < 140 && egal(ac.stiluri, ['display: none;', 'display: block;']), ac);
  const tast = await f.evaluate(async () => {
    const t = document.querySelector('.et_pb_toggle_0 .et_pb_toggle_title');
    const inainte = document.querySelector('.et_pb_toggle_0').className;
    t.focus();
    t.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    t.dispatchEvent(new KeyboardEvent('keydown', { key: ' ', bubbles: true }));
    await new Promise((r) => setTimeout(r, 800));
    return { tab: t.tabIndex, atribute: Array.from(t.attributes).map((a) => a.name), activ: document.activeElement === t, schimbat: document.querySelector('.et_pb_toggle_0').className !== inainte };
  });
  verifica('tastatura: titlul rămâne nefocalizabil și fără ARIA (ca pe live), Enter/Space nu comută', tast.tab === -1 && egal(tast.atribute, ['class'])
    && tast.activ === false && tast.schimbat === false, tast);
  const n = await f.evaluate(() => {
    window.axCompat.toggle.aplica();
    document.querySelector('.et_pb_toggle_1 .et_pb_toggle_title').dispatchEvent(new MouseEvent('click', { bubbles: true }));
    return new Promise((r) => setTimeout(() => r(document.querySelector('.et_pb_toggle_1').classList.contains('et_pb_toggle_close')), 800));
  });
  verifica('aplica() din nou nu dublează ascultătorul (un clic = o comutare)', n === true, n);
  await context.close();
  {
    const { context: c2, page: p2, ev: e2 } = await deschide(browser, { cale: '/pagina/toggle-dublu' });
    const f2 = p2.mainFrame();
    const s2 = await stare(f2);
    await f2.evaluate(() => window.axCompat.toggle.aplica());
    const u = await urmaToggle(f2, 0, [[0, '.et_pb_toggle_0 .et_pb_toggle_title']], 850);
    const h = u.urma.map((x) => x[1]);
    const crescator = h.every((x, k) => k === 0 || x >= h[k - 1] - 0.05);
    const pasiDeschisi = u.urma.filter((x) => x[2] === 'open');
    verifica('runtime-ul inclus de două ori și aplica() încă o dată: un clic = o singură animație (înălțimea doar crește, 0 → plin în ~700 ms, '
      + 'clasa schimbată o dată, la sfârșit)', curate(e2, s2) && crescator && Math.abs(u.inaltime - 170) < 0.5 && u.clasa.endsWith('et_pb_toggle_open')
      && u.stil === 'display: block;' && pasiDeschisi.length > 0 && pasiDeschisi[0][0] > 600 && laMomentul(u.urma, 350)[1] > 170 * 0.3 && laMomentul(u.urma, 350)[1] < 170 * 0.7,
    { crescator, inaltime: u.inaltime, clasa: u.clasa, primulDeschis: pasiDeschisi[0], mij: laMomentul(u.urma, 350) });
    await c2.close();
  }
}

// Runtime-ul nu lasă nimic în spațiul global în afara lui `window.axCompat` (fixtura își are `__axProba`), pe toate paginile cu
// module, după interacțiuni (derulare, resize, clic), inclusiv cu fișierele incluse de două ori.
async function verificaStatisticile(browser) {
  scrie('== statistici (pluginul „Statistici site” pe paginile capturate: pagina văzută și timpul activ, ca scriptul nucleului)');
  const omul = () => Object.defineProperty(Navigator.prototype, 'webdriver', { get: () => false });
  const asteapta = async (page, n, ms) => {
    for (let t = 0; t < ms && statisticiPrimite.length < n; t += 50) {
      await page.waitForTimeout(50);
    }
  };
  // 1. Un vizitator: pagina văzută, cu exact câmpurile scriptului nucleului, în aceeași ordine; apoi timpul activ la ascunderea filei.
  statisticiPrimite.length = 0;
  const cale = '/pagina/statistici?utm_source=TikTok&utm_campaign=video-viral&gclid=proba&fbclid=proba&s=camere&alt=1';
  const p = await deschide(browser, { cale, init: omul });
  await asteapta(p.page, 1, 3000);
  const s = await stare(p.page.mainFrame());
  const vazuta = statisticiPrimite.slice();
  const urme = await p.page.evaluate(() => ({ cookie: document.cookie, local: localStorage.length, sesiune: sessionStorage.length }));
  verifica('pagina văzută: un POST /api/statistici, text/plain, de pe aceeași origine, fără cookie, cu {e,p,r,w,u,c,q,t,i} ca scriptul nucleului '
    + '(calea fără parametri, utm-urile date, gclid → g, fbclid → f, ?s= → q:1 pe căutarea WordPress, felul din ax-date, i: 0); nimic scris în browser; '
    + 'fără erori și încălcări CSP (connect-src \'self\')', vazuta.length === 1 && vazuta[0].corp === JSON.stringify({ e: 'v', p: '/pagina/statistici', r: '', w: 1440,
      u: { source: 'TikTok', campaign: 'video-viral' }, c: 'gf', q: 1, t: 'pagina', i: 0 }) && /^text\/plain/.test(vazuta[0].tip) && vazuta[0].origine === BAZA
      && vazuta[0].cookie === null && egal(urme, { cookie: '', local: 0, sesiune: 0 }) && curate(p.ev, s), { vazuta, urme, ev: detaliiCurate(p.ev, s) });
  await p.page.waitForTimeout(1200);
  await p.page.evaluate(() => {
    Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true });
    document.dispatchEvent(new Event('visibilitychange'));
  });
  await asteapta(p.page, 2, 2000);
  const plecare = statisticiPrimite[1] ? JSON.parse(statisticiPrimite[1].corp) : null;
  verifica('fila ascunsă: {e:"l", p, d: secundele active}', statisticiPrimite.length === 2 && plecare && egal(Object.keys(plecare), ['e', 'p', 'd'])
    && plecare.e === 'l' && plecare.p === '/pagina/statistici' && plecare.d >= 1 && plecare.d <= 5, statisticiPrimite);
  await p.context.close();
  // 2. Nimic: un browser automatizat (webdriver), GPC cu setarea DNT, fără configurație, în previzualizarea izolată din admin.
  const nimic = {};
  for (const [nume, o] of [['webdriver', { cale: '/pagina/statistici' }],
    ['gpc', { cale: '/pagina/statistici', init: () => { Object.defineProperty(Navigator.prototype, 'webdriver', { get: () => false }); Object.defineProperty(Navigator.prototype, 'globalPrivacyControl', { get: () => true }); } }],
    ['fara-date', { cale: '/pagina/statistici-fara-date', init: omul }],
    ['previzualizare', { cale: '/gazda/statistici', cadre: ['cu-adresa', 'srcdoc'], init: omul }]]) {
    statisticiPrimite.length = 0;
    const q = await deschide(browser, o);
    await q.page.waitForTimeout(700);
    nimic[nume] = statisticiPrimite.length;
    await q.context.close();
  }
  verifica('nimic trimis: browser automatizat (navigator.webdriver), Global Privacy Control cu setarea DNT, fără ax_statistici, în cadrele izolate '
    + 'ale previzualizării (origine opacă)', egal(nimic, { webdriver: 0, gpc: 0, 'fara-date': 0, previzualizare: 0 }), nimic);
  // 3. GPC fără setarea DNT (n: false): se numără; ?q= cu q: "q"; scriptul inclus de două ori: o singură pagină văzută.
  statisticiPrimite.length = 0;
  const r = await deschide(browser, { cale: '/pagina/statistici-fara-dnt?q=camere', init: () => { Object.defineProperty(Navigator.prototype, 'webdriver', { get: () => false }); Object.defineProperty(Navigator.prototype, 'globalPrivacyControl', { get: () => true }); } });
  await asteapta(r.page, 1, 3000);
  const faraDnt = statisticiPrimite.slice();
  await r.context.close();
  statisticiPrimite.length = 0;
  const dd = await deschide(browser, { cale: '/pagina/statistici-dublu', init: omul });
  await dd.page.waitForTimeout(700);
  const dublu = statisticiPrimite.slice();
  await dd.context.close();
  verifica('GPC fără setarea DNT: pagina văzută (cu ?q= → q:1); scriptul inclus de două ori: o singură pagină văzută',
    faraDnt.length === 1 && JSON.parse(faraDnt[0].corp).q === 1 && dublu.length === 1 && JSON.parse(dublu[0].corp).t === 'acasa', { faraDnt, dublu });
}

async function verificaGlobalele(browser) {
  scrie('== spațiul global: doar window.axCompat');
  const noi = (f) => f.evaluate(() => {
    const ini = new Set(window.__axProba.globaleInitiale);
    // indicii cadrelor (window[0], window[1]: iframe-urile hărții din corpul paginii, parsate după observator) nu sunt globale
    return Object.getOwnPropertyNames(window).filter((k) => !ini.has(k) && !(/^[0-9]+$/.test(k) && Number(k) < window.length));
  });
  const rez = {};
  for (const [nume, o] of [['baza', {}], ['dublu', {}], ['meniu', { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, ua: UA.iphone }],
    ['consimtamant', {}], ['urmarire', {}], ['carusel', {}], ['galerie', {}], ['divimenus', {}], ['video', {}], ['toggle-dublu', {}],
    ['multiview', { viewport: { width: 820, height: 1180 } }], ['statistici', {}], ['derulare', {}], ['derulare', { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, ua: UA.iphone }]]) {
    const { context, page } = await deschide(browser, Object.assign({ cale: '/pagina/' + nume }, o));
    const f = page.mainFrame();
    await f.evaluate(async () => {
      for (const y of [400, 1500, 3000, 0]) {
        window.scrollTo(0, y);
        await new Promise((x) => setTimeout(x, 60));
      }
      const t = document.querySelector('.et_pb_toggle_title, .mobile_menu_bar, .et_pb_scroll_top');
      if (t) {
        t.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
      }
      await new Promise((x) => setTimeout(x, 900));
    });
    await page.setViewportSize({ width: 1100, height: 800 });
    await page.waitForTimeout(120);
    const lista = await noi(f);
    rez[nume + (o.viewport ? '@' + o.viewport.width : '')] = lista;
    await context.close();
  }
  const rele = Object.entries(rez).filter(([, l]) => !egal(l, ['axCompat']));
  verifica('pe ' + Object.keys(rez).length + ' pagini (bază, incluse de două ori, meniu, consimțământ, urmărire fără consimțământ, carusel, galerie, '
    + 'DiviMenus, video, toggle, multi-view, derulare pe desktop și telefon), după derulare, clic și resize: singura proprietate nouă a lui window e axCompat',
  rele.length === 0, rele);
}

async function verificaMultiView(browser) {
  scrie('== multi-view (felia 2, multi-view.md): conținutul și imaginile pe dispozitiv, hover, cititorul strict al variantelor');
  // Cititorul: aceleași noduri ca parserul HTML pe variantele acceptate, refuz pe cele care ar fi construite altfel sau sunt rele.
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/multiview' });
    const bune = [MV_TABEL, MV_LISTE, MV_TELEFON, '<p>a &lt;b&gt; &#259; &#x21B; &nbsp;x</p>', 'text <span>1</span> &amp; 2 < 3', '<ul><li>a<ul><li>b</li></ul></li></ul>',
      '<table><tbody><tr><td><table><tbody><tr><td>x</td></tr></tbody></table></td></tr></tbody></table>', '<p>a<br>b<br/>c</p><hr>',
      '<a href="#sus" target="_blank" rel="noopener">sus</a> <a href="mailto:oaspeti@example.org">scrie</a> <img src="/fixturi/galerie-4x3.png" alt="" width="4">',
      // ieșirea obișnuită din WordPress: entitățile Latin-1 și românești, <a name>, atributele de imagine noi, etichetele de text
      '<p>&Icirc;n camer&abreve; &scedil;i &Scedil;, &tcedil;/&Tcedil;, &acirc;&Acirc;, &icirc;nc&abreve;lzire &ndash; &eacute;t&eacute; &copy; &frac12; &hellip;</p>',
      '<p><a name="sus"></a><del>vechi</del> <ins>nou</ins> <s>x</s> <u>y</u> <small>z</small> H<sub>2</sub>O m<sup>2</sup> <mark>m</mark> '
        + '<abbr title="Wi-Fi">wifi</abbr> <time datetime="2026-11-23">azi</time> <cite>c</cite> <q>q</q> <code>c</code></p>',
      '<figure class="wp-block-image"><img src="/fixturi/galerie-4x3.png" alt="" fetchpriority="high" decoding="async" loading="lazy" tabindex="0">'
        + '<figcaption>Camera</figcaption></figure>',
      '<pre>\nlinia 1\n  linia 2</pre><pre>fără salt</pre>', '<dl><dt>Mic dejun</dt><dd>7–10</dd><dt>Cină</dt><dd>18–21</dd></dl>',
      '<p>AT&T, R&D, &foo bar, 5 &lt; 6</p>', '<ul><li>a<blockquote><li>b</li></blockquote></li></ul>', '<p>a</p\t>',
      '<p style="background-image: url(/fixturi/galerie-4x3.png); font-family: \'Open Sans\', sans-serif; position: relative;">x</p>',
      '<p style="background: url(&quot;data:image/png;base64,iVBORw0KGgo=&quot;) no-repeat">x</p>'];
    const rele = MV_RELE.map((x) => x[1]).concat(['<span/>', '<div id="1x">x</div>', '<p style="background:url(javascript:alert(1))">x</p>', '<h2><h3>x</h3></h2>',
      '<li>a<li>b', '<b><i>x</b></i>', '<p>a</span>', '<a href="//alt.example/x">x</a>', '<form action="/x"></form>', '<iframe src="/x"></iframe>', '<![CDATA[x]]>',
      // paritatea cu parserul: dd/dt, li prin div, <?, NUL, închideri cu spații neobișnuite, <pre> + referință, adâncimea
      '<dl><dt>a<dd>b</dd></dl>', '<dl><dd>a<dt>b</dt></dl>', '<ul><li>a<div><li>b</li></div></li></ul>', '<?php echo 1; ?>', '<p>a\u0000b</p>',
      '<p>a</p\u000b>', '<p>a</p\u00a0>', '<pre>&#10;x</pre>', '<span>'.repeat(70) + 'x', '&copy 2026', '<p>&copyx;</p>',
      // politica: stiluri declarație cu declarație, rel=opener, id/name ax-*, data-ax-*, multi-view imbricat, name pe altceva decât <a>
      '<p style="position: fixed; top: 0">x</p>', '<p style="position:var(--p)">x</p>', '<p style="background: url(https://alt.example/x.png)">x</p>',
      '<p style="background: url(//alt.example/x.png)">x</p>', '<p style="background: image-set(\'/x.png\' 1x)">x</p>', '<p style="color: red /* x */">x</p>',
      '<p style="color: r\\65 d">x</p>', '<p style="width: expression(alert(1))">x</p>', '<p style="background: url(data:text/html,x)">x</p>',
      '<p style="color: red; }">x</p>', '<a href="/x" rel="noreferrer opener">x</a>', '<div id="ax-date">x</div>', '<a name="ax-x">x</a>', '<div id="axCompat">x</div>',
      '<span data-ax-x="1">x</span>', '<div data-et-multi-view="{}">x</div>', '<img name="sus" src="/fixturi/galerie-4x3.png">', '<a href="/x" tabindex="unu">x</a>',
      '<img src="/fixturi/galerie-2x1.png?inert-citit" alt=""><p>a</span>']);
    const r = await page.evaluate(async ([bune, rele]) => {
      const ser = (frag) => { const dv = document.createElement('div'); dv.appendChild(frag); return dv.innerHTML; };
      const parser = (s) => { const t = document.createElement('template'); t.innerHTML = s; return ser(t.content.cloneNode(true)); };
      const citeste = (s) => { try { return ser(window.axCompat.multiView.citesteFragment(s)); } catch (e) { return e.refuzFragment ? 'REFUZ: ' + e.message : 'EROARE: ' + e.message; } };
      const rez = { bune: bune.map((s) => [citeste(s), parser(s)]), rele: rele.map(citeste) };
      await new Promise((x) => setTimeout(x, 300));
      return rez;
    }, [bune, rele]);
    const gresite = r.bune.filter(([a, b]) => a !== b);
    verifica('cititorul strict: ' + bune.length + ' variante (tabelul și listele de tip Divi, referințe de caractere, liste și tabele imbricate, '
      + 'elemente vide, legături sigure; ieșirea obișnuită din WordPress: entitățile Latin-1 și românești, <a name>, del/ins/s/u/small/sub/sup/mark/abbr/'
      + 'time/figure/figcaption/pre, fetchpriority/decoding/loading/tabindex, „&” fără referință, li într-un blockquote, stiluri cu url() local și '
      + 'data:image) dau exact nodurile parserului HTML', gresite.length === 0, gresite);
    const neRefuzate = r.rele.map((x, k) => [rele[k], x]).filter(([, x]) => !/^REFUZ: /.test(x));
    verifica('cititorul strict refuză (fail-closed) ' + rele.length + ' variante: handler on*, tbody implicit, <p> închis implicit, <script>, javascript:, '
      + 'o referință necunoscută, „/>” pe un element nevid, un id invalid, url(javascript:), titlu în titlu, li deschis în li, închideri încrucișate, '
      + 'adresă spre altă gazdă, form, iframe, CDATA; dd/dt deschise unul în altul, li prin div, <?…>, NUL, închideri cu \\v sau NBSP, <pre> + referință, '
      + 'peste 64 de niveluri, referințe fără „;” care ar putea fi vechi; position:fixed (și prin var()), url() spre altă gazdă, image-set, comentarii '
      + 'și escape-uri CSS, expression, data: non-imagine, acolade; rel=opener, id/name ax-*, id axCompat, data-ax-*, multi-view imbricat, name pe <img>, '
      + 'tabindex invalid', neRefuzate.length === 0, neRefuzate);
    verifica('o variantă refuzată după o imagine: nicio cerere pentru imagine (nodurile se construiesc într-un document inert, adoptate abia la sfârșit)',
      !ev.cereri.some((c) => /inert-citit/.test(c)), ev.cereri.filter((c) => /galerie/.test(c)));
    verifica('fără erori, fără consolă, fără încălcări CSP, nicio cerere spre altă gazdă', curate(ev, await stare(page.mainFrame())), ev);
    await context.close();
  }
  const citesteMv = (f) => f.evaluate(() => {
    const logo = document.querySelector('.et_pb_menu__logo img');
    const t5 = document.querySelector('.et_pb_toggle_5 .et_pb_toggle_content');
    const t6 = document.querySelector('.et_pb_toggle_6 .et_pb_toggle_content');
    const t7 = document.querySelector('.et_pb_toggle_7 .et_pb_toggle_content');
    const img = document.querySelector('.et_pb_image_0 img');
    const at = document.querySelector('.proba-attrs .et_pb_text_inner');
    const rele = Array.from(document.querySelectorAll('[class*="proba-rau-"] .et_pb_text_inner')).map((e) => [e.className, e.innerHTML, getComputedStyle(e).display]);
    const P = window.__axProba;
    P.mvNoduri = P.mvNoduri || { logo, t5: t5.firstElementChild, t7: t7.firstElementChild };
    return { logo: [logo.getAttribute('class'), logo.getAttribute('src'), logo.getAttribute('srcset'), logo.getAttribute('sizes'), getComputedStyle(logo).display],
      logoOriginal: logo === P.mvNoduri.logo, t5: [t5.className, t5.innerHTML, getComputedStyle(t5).display], t5Original: t5.firstElementChild === P.mvNoduri.t5,
      t6: [t6.className, t6.innerHTML, getComputedStyle(t6).display], t7: [t7.className, t7.innerHTML, getComputedStyle(t7).display],
      t7Original: t7.firstElementChild === P.mvNoduri.t7, at: [at.className, at.getAttribute('title'), at.getAttribute('src')],
      hoverClase: Array.from(document.querySelectorAll('.et_multi_view__hover_selector')).map((e) => e.className),
      img: [img.getAttribute('class'), img.getAttribute('src')], rele, diag: window.axCompat.diagnostic().filter((x) => /^multi-view/.test(x)),
      noduriImg: window.__axProba.jurnal.filter((j) => j.fel === 'nod' && j.tinta === 'img' && j.t >= window.__axProba.dcl).length };
  });
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/multiview' });
    const s = await stare(page.mainFrame());
    const m = await citesteMv(page.mainFrame());
    const tinte = m.hoverClase.map((c) => c.split(' ').find((k) => /^(et_multi_view_hidden_image|et_pb_toggle_[0-9]|et_pb_image_[0-9]|proba-attrs|proba-rau-.*)$/.test(k)));
    verifica('desktop (1440): doar clasa et_multi_view__hover_selector pe ținte (logo-ul însuși, prin hover_selector; modulul cu clasa slug-ului: '
      + 'toggle, imagine, text); nimic schimbat, nicio cerere pentru logo-ul de tabletă', curate(ev, s) && egal(m.logo, ['et_multi_view_hidden_image et_multi_view__hover_selector', '', null, null, 'none'])
      && m.t5[0] === 'et_pb_toggle_content clearfix' && m.t5[1] === MV_TABEL_SERIAL && m.t6[1] === MV_TABEL_SERIAL && m.t7[1] === MV_TABEL_SERIAL && m.noduriImg === 0
      && egal(tinte, ['et_multi_view_hidden_image', 'et_pb_toggle_5', 'et_pb_toggle_6', 'et_pb_toggle_7', 'et_pb_image_0', 'proba-attrs'].concat(MV_RELE.map((x) => 'proba-rau-' + x[0])))
      && !ev.cereri.some((c) => /\?logo/.test(c)), { tinte, m, cereri: ev.cereri, ...detaliiCurate(ev, s) });
    // hover pe imagine: ascunsă cât se încarcă, apoi __loaded; la ieșire, înapoi
    const h = await page.evaluate(async () => {
      const mod = document.querySelector('.et_pb_image_0');
      const img = mod.querySelector('img');
      const r = {};
      mod.dispatchEvent(new MouseEvent('mouseenter'));
      r.imediat = [img.getAttribute('class'), img.getAttribute('src'), img.getAttribute('srcset'), getComputedStyle(img).visibility];
      await new Promise((x) => setTimeout(x, 400));
      r.incarcat = [img.getAttribute('class'), getComputedStyle(img).visibility];
      mod.dispatchEvent(new MouseEvent('mouseleave'));
      r.iesire = [img.getAttribute('class'), img.getAttribute('src')];
      await new Promise((x) => setTimeout(x, 400));
      r.dupa = img.getAttribute('class');
      return r;
    });
    verifica('hover (desktop): mouseenter pune valoarea hover (src, srcset) cu et_multi_view_image__loading + et_multi_view_swapped (ascunsă), apoi '
      + '__loaded la load; mouseleave întoarce valoarea desktop, la fel', egal(h.imediat, ['wp-image-7 et_multi_view_image__loading et_multi_view_swapped',
      '/fixturi/galerie-3x4.png?hover', '/fixturi/galerie-3x4.png?hover 30w', 'hidden']) && egal(h.incarcat, ['wp-image-7 et_multi_view_swapped et_multi_view_image__loaded', 'visible'])
      && egal(h.iesire, ['wp-image-7 et_multi_view_swapped et_multi_view_image__loading', '/fixturi/galerie-4x3.png']) && h.dupa === 'wp-image-7 et_multi_view_swapped et_multi_view_image__loaded', h);
    const marimi = async (latime, inaltime) => {
      await page.setViewportSize({ width: latime, height: inaltime });
      await page.waitForTimeout(200);
      return citesteMv(page.mainFrame());
    };
    const r1 = await marimi(390, 844);
    const r2 = await marimi(1440, 900);
    verifica('resize 1440 → 390 → 1440: varianta modului nou (telefon: lista de telefon; varianta de telefon refuzată: conținutul original, afișat), '
      + 'apoi înapoi conținutul desktop — nodurile originale — cu et_multi_view_swapped păstrat, ca pe live', r1.t6[1] === MV_TELEFON && r1.t5[1] === MV_LISTE
      && r1.t7[1] === MV_TABEL_SERIAL && r1.t7[0] === 'et_pb_toggle_content clearfix et_multi_view_swapped' && r1.t7[2] === 'block'
      && r2.t5[1] === MV_TABEL_SERIAL && r2.t6[1] === MV_TABEL_SERIAL && r2.t7[1] === MV_TABEL_SERIAL && r2.t5Original && r2.t7Original
      && [r2.t5[0], r2.t6[0], r2.t7[0]].every((c) => c === 'et_pb_toggle_content clearfix et_multi_view_swapped'),
    { r1: [r1.t5[1].slice(0, 60), r1.t6[1].slice(0, 60), r1.t7], r2: [r2.t5, r2.t6[0], r2.t7, r2.t5Original, r2.t7Original] });
    const r3 = await marimi(820, 1180);
    const r4 = await marimi(390, 844);
    const r5 = await marimi(1440, 900);
    const r6 = await marimi(390, 844);
    verifica('resize 1440 → 820 → 390 → 1440 → 390: tableta pune lista, telefonul (variantă refuzată) aduce înapoi nodurile originale cu et_multi_view_swapped; '
      + 'logo-ul: pe tabletă copia cu src-ul de tabletă, înapoi pe desktop nodul original (et_multi_view_hidden_image, src gol, ascuns: nicio cutie '
      + 'goală) cu et_multi_view_swapped și __loading, ca pe live; o copie nouă pe telefon fără __loading',
    r3.t7[1] === MV_LISTE && r4.t7[1] === MV_TABEL_SERIAL && r4.t7Original && r4.t7[0] === 'et_pb_toggle_content clearfix et_multi_view_swapped' && r4.t7[2] === 'block'
      && r5.t7Original && r5.t7[0] === 'et_pb_toggle_content clearfix et_multi_view_swapped' && r3.logo[1] === '/fixturi/galerie-2x1.png?logo' && !r3.logoOriginal
      && r5.logoOriginal && egal(r5.logo, ['et_multi_view_hidden_image et_multi_view__hover_selector et_multi_view_swapped et_multi_view_image__loading', '', null, null, 'none'])
      && egal(r6.logo.slice(0, 2), ['et_multi_view__hover_selector et_multi_view_swapped et_multi_view_image__loaded', '/fixturi/galerie-2x1.png?logo']) && !r6.logoOriginal,
    { r3: [r3.t7[1].slice(0, 40), r3.logo], r4: r4.t7, r5: [r5.t7[0], r5.logo, r5.logoOriginal], r6: r6.logo });
    await context.close();
  }
  for (const [eticheta, o, t5, t6, t7] of [['telefon (390, iPhone)', { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, ua: UA.iphone }, MV_LISTE, MV_TELEFON, MV_TABEL_SERIAL],
    ['tabletă (820, iPad)', { viewport: { width: 820, height: 1180 }, isMobile: true, hasTouch: true, ua: UA.safariMac, init: STANDALONE_FALS }, MV_LISTE, MV_LISTE, MV_LISTE]]) {
    const { context, page, ev } = await deschide(browser, Object.assign({ cale: '/pagina/multiview' }, o));
    const s = await stare(page.mainFrame());
    const m = await citesteMv(page.mainFrame());
    const conditii = { curat: curate(ev, s), t5: m.t5[0] === 'et_pb_toggle_content clearfix et_multi_view_swapped' && m.t5[1] === t5 && m.t5[2] === 'block',
      t6: m.t6[1] === t6 && m.t6[2] === 'block', t7: m.t7[1] === t7 && m.t7[0] === 'et_pb_toggle_content clearfix et_multi_view_swapped' && m.t7[2] === 'block',
      logo: egal(m.logo, ['et_multi_view__hover_selector et_multi_view_swapped et_multi_view_image__loaded', '/fixturi/galerie-2x1.png?logo', '', '', 'inline']),
      inlocuit: m.noduriImg === 1, cerut: ev.cereri.some((c) => /galerie-2x1\.png\?logo/.test(c)) };
    verifica(eticheta + ': conținutul înlocuit cu varianta modului (phone → tablet → desktop) și et_multi_view_swapped, deci afișat; logo-ul ascuns '
      + 'înlocuit în DOM de o copie cu src-ul de tabletă (srcset și sizes goale, ca pe live), fără et_multi_view_hidden_image, cu et_multi_view_swapped '
      + 'et_multi_view_image__loaded (și cerut)',
    Object.values(conditii).every(Boolean), { conditii, m: { logo: m.logo, t5: m.t5[0], t6: m.t6[0], noduriImg: m.noduriImg }, cereri: ev.cereri, ...detaliiCurate(ev, s) });
    const refuzuri = MV_RELE.length + (t7 === MV_TABEL_SERIAL ? 1 : 0);
    verifica(eticheta + ': variantele rele (handler, tbody implicit, <p> închis implicit, <script>, javascript:, referință necunoscută, o imagine '
      + 'înaintea unui <script>, position:fixed) refuzate pe module cu data-et-multi-view-load-*-hidden: elementul rămâne cu textul desktop și '
      + 'primește et_multi_view_swapped, deci rămâne afișat; câte un rând în diagnostic; nicio cerere pentru imaginea variantei refuzate; '
      + 'imaginea fără valoare de mod rămâne neatinsă', m.rele.every(([c, h, afis]) => h === '<p>Text desktop</p>' && c === 'et_pb_text_inner et_multi_view_swapped' && afis === 'block')
      && m.diag.filter((x) => /^multi-view: variantă refuzată/.test(x)).length === refuzuri && egal(m.img, ['wp-image-7', '/fixturi/galerie-4x3.png'])
      && !ev.cereri.some((c) => /\?inert/.test(c)), { rele: m.rele, diag: m.diag, cereri: ev.cereri.filter((c) => /inert/.test(c)) });
    verifica(eticheta + ': attrs pe un element care nu e IMG: doar clasele (proba-clasa-t) și et_multi_view_swapped; title și src neatinse, nicio cerere',
      egal(m.at, ['et_pb_text_inner proba-clasa-t et_multi_view_swapped', 'd', null]) && !ev.cereri.some((c) => /\?div/.test(c)), m.at);
    const idem = await page.evaluate(() => {
      const a = document.body.innerHTML;
      window.axCompat.multiView.aplica();
      return a === document.body.innerHTML;
    });
    verifica(eticheta + ': aplica() din nou nu schimbă nimic', idem === true);
    await context.close();
  }
}

async function verificaAbonarea(browser) {
  scrie('== abonare (pista E, divi4/v1/abonare.js, AbonareCapturata): validarea Divi, trimiterea pe loc, stările de succes și de eroare');
  const stareA = (f, n) => f.evaluate((n) => {
    const m = document.querySelectorAll('.et_pb_newsletter')[n];
    const vizibil = (el) => !!el && getComputedStyle(el).display !== 'none';
    const camp = m.querySelector('input[name="et_pb_signup_email"]');
    const eroare = m.querySelector('.et_pb_newsletter_error');
    return { rosu: camp.classList.contains('et_pb_signup_error'), eroare: vizibil(eroare) ? eroare.textContent : null, eroareHtml: eroare.innerHTML,
      succes: vizibil(m.querySelector('.et_pb_newsletter_success')), campuri: vizibil(m.querySelector('.et_pb_newsletter_fields')),
      incarca: m.querySelector('.et_pb_newsletter_button').classList.contains('et_pb_button_text_loading'), roata: vizibil(m.querySelector('.et_subscribe_loader')) };
  }, n);
  const scrieAdresa = (f, n, v) => f.evaluate(([n, v]) => {
    document.querySelectorAll('.et_pb_newsletter input[name="et_pb_signup_email"]')[n].value = v;
  }, [n, v]);
  const apasa = (f, n) => f.evaluate((n) => document.querySelectorAll('.et_pb_newsletter_button')[n].click(), n);
  const asteapta = (page, cate) => page.waitForFunction((c) => window.__axAbonari === undefined || true, cate, { timeout: 2000 }).then(() => page.waitForTimeout(300));
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/abonare' });
    const f = page.mainFrame();
    const s = await stare(f);
    abonariTrimise.length = 0;
    const r = {};
    r.modul = await f.evaluate(() => !!(window.axCompat && window.axCompat.abonare));
    await scrieAdresa(f, 0, 'nu-e-adresa');
    await apasa(f, 0);
    await page.waitForTimeout(200);
    r.rau = await stareA(f, 0);
    await scrieAdresa(f, 0, ' bun@example.invalid');
    await apasa(f, 0);
    await page.waitForTimeout(200);
    r.spatiu = await stareA(f, 0);
    r.cereriRele = abonariTrimise.length;
    await scrieAdresa(f, 0, 'bun@example.invalid');
    await apasa(f, 0);
    await asteapta(page);
    r.bun = await stareA(f, 0);
    r.subsol = await stareA(f, 1);
    r.cerere = abonariTrimise[0] || null;
    verifica('validarea Divi: o adresă greșită (și una cu un spațiu în față, regula nu retează) → doar chenarul roșu (et_pb_signup_error), niciun mesaj, nicio cerere',
      curate(ev, s) && r.modul && r.rau.rosu && r.rau.eroare === null && r.spatiu.rosu && r.cereriRele === 0, { r, ...detaliiCurate(ev, s) });
    verifica('trimiterea: POST /_andaxi/abonare/0 (primul formular al paginii), cu calea, nonce-ul zilei din et_pb_custom și adresa; succes → câmpurile ascunse, '
      + 'mesajul capturat arătat, chenarul roșu scos; formularul din subsol neatins',
      !!r.cerere && r.cerere.n === 0 && r.cerere.tip === 'multipart/form-data' && r.cerere.valori.cale === '/pagina/abonare' && r.cerere.valori.et_frontend_nonce === '0a1b2c3d4e'
      && r.cerere.valori.et_pb_signup_email === 'bun@example.invalid' && r.cerere.fetchSite === 'same-origin' && r.bun.succes && !r.bun.campuri && !r.bun.rosu
      && !r.bun.incarca && !r.bun.roata && r.subsol.campuri && !r.subsol.succes, r);
    abonariTrimise.length = 0;
    await scrieAdresa(f, 1, 'eroare@example.invalid');
    await apasa(f, 1);
    await asteapta(page);
    r.eroare = await stareA(f, 1);
    await scrieAdresa(f, 1, 'fals@example.invalid');
    await apasa(f, 1);
    await asteapta(page);
    r.fals = await stareA(f, 1);
    await scrieAdresa(f, 1, 'html@example.invalid');
    await apasa(f, 1);
    await asteapta(page);
    r.html = await stareA(f, 1);
    await scrieAdresa(f, 1, 'cod500@example.invalid');
    await apasa(f, 1);
    await asteapta(page);
    r.cod500 = await stareA(f, 1);
    r.nSubsol = abonariTrimise.map((x) => x.n);
    verifica('răspunsurile: {"error"} → textul în blocul de eroare (ca text); false → textul Divi subscription_failed; un răspuns care nu e JSON sau un 500 → '
      + 'nimic schimbat (ca jQuery-ul lui Divi), fără roată; subsolul e formularul 1',
      r.eroare.eroare === 'Adresa nu poate fi abonată acum.' && r.fals.eroare === 'Please, check the fields below to make sure you entered the correct information.'
      && r.html.eroare === null && r.html.campuri && !r.html.incarca && r.cod500.eroare === null && r.cod500.campuri && !r.cod500.roata
      && egal(r.nSubsol, [1, 1, 1, 1]), r);
    abonariTrimise.length = 0;
    await scrieAdresa(f, 1, 'lent@example.invalid');
    await f.focus('.proba-subsol input[name="et_pb_signup_email"]');
    await page.keyboard.press('Enter');
    await page.waitForTimeout(250);
    r.inCurs = await stareA(f, 1);
    await apasa(f, 1);
    await page.waitForTimeout(900);
    r.lent = await stareA(f, 1);
    r.adresa = page.url();
    verifica('Enter în câmp trimite (fără reîncărcarea paginii); cât merge cererea, butonul are et_pb_button_text_loading și roata se vede; un al doilea clic '
      + 'în timpul ei nu mai trimite; apoi succesul', r.inCurs.incarca && r.inCurs.roata && abonariTrimise.length === 1 && r.lent.succes && !r.lent.incarca
      && r.adresa === BAZA + '/pagina/abonare', { r, cereri: abonariTrimise.length });
    await context.close();
  }
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/abonare-dublu' });
    const f = page.mainFrame();
    const s = await stare(f);
    abonariTrimise.length = 0;
    await scrieAdresa(f, 0, 'bun@example.invalid');
    await apasa(f, 0);
    await asteapta(page);
    verifica('o a doua includere a modulului nu face nimic: un clic = o cerere', curate(ev, s) && abonariTrimise.length === 1, { cereri: abonariTrimise.length,
      ...detaliiCurate(ev, s) });
    await context.close();
  }
}

async function verificaFormularul(browser) {
  scrie('== formular (felia 3, formular-divi.md, FormularCapturat): validarea din browser ca pe live, trimiterea pe loc, răspunsurile, rezerva nativă');
  const stareF = (f, n) => f.evaluate((n) => {
    const c = document.getElementById('et_pb_contact_form_' + n);
    const b = c.querySelector('button');
    return { mesaj: c.querySelector('.et-pb-contact-message').innerHTML, clase: Array.from(c.querySelectorAll('.et_pb_contact_field input, .et_pb_contact_field textarea'))
      .map((e) => e.className), formular: !!c.querySelector('form'), contact: !!c.querySelector('.et_pb_contact'), stil: c.getAttribute('style'), buton: b ? b.disabled : null };
  }, n);
  const completeaza = (f, n, v) => f.evaluate(([n, v]) => {
    for (const k of Object.keys(v)) {
      document.querySelector('[name="et_pb_contact_' + k + '_' + n + '"]').value = v[k];
    }
  }, [n, v]);
  const apasa = (f, n) => f.evaluate((n) => document.querySelector('#et_pb_contact_form_' + n + ' button[type=submit]').click(), n);
  const BUN = { nume: 'Ion Popescu', email: 'ion@exemplu.ro', mesaj: 'Aș dori o cameră dublă.' };
  // 1. validarea din browser (textele și forma observate pe live, offline, fără nicio cerere)
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/formular' });
    const f = page.mainFrame();
    const s = await stare(f);
    formulareTrimise.length = 0;
    const r = {};
    await apasa(f, 0);
    r.gol = await stareF(f, 0);
    await completeaza(f, 0, { nume: 'Ion' });
    await apasa(f, 0);
    r.doarNume = await stareF(f, 0);
    await completeaza(f, 0, { email: 'ion@exemplu', mesaj: 'Salut' });
    await apasa(f, 0);
    r.emailRau = await stareF(f, 0);
    await completeaza(f, 0, { nume: '' });
    await apasa(f, 0);
    r.ambele = await stareF(f, 0);
    r.subsol = await stareF(f, 1);
    verifica('validarea din browser, ca pe live: niciun POST; gol → „Please, fill in the following fields:” cu lista etichetelor (și un <ul> gol), '
      + 'câmpurile cu et_contact_error; un câmp completat își pierde clasa; doar emailul greșit (fără TLD) → <ul><li>Invalid email</li></ul>; amândouă → '
      + 'lista, <p class="et_normal_padding">Please, fix the following errors:</p> și lista erorilor; formularul din subsol neatins',
    curate(ev, s) && formulareTrimise.length === 0
      && r.gol.mesaj === '<p>Please, fill in the following fields:</p><ul><li>Nume</li><li>Email</li><li>Mesaj</li></ul><ul></ul>'
      && egal(r.gol.clase, ['input et_contact_error', 'input et_contact_error', 'et_pb_contact_message input et_contact_error'])
      && r.doarNume.mesaj === '<p>Please, fill in the following fields:</p><ul><li>Email</li><li>Mesaj</li></ul><ul></ul>'
      && egal(r.doarNume.clase, ['input', 'input et_contact_error', 'et_pb_contact_message input et_contact_error'])
      && r.emailRau.mesaj === '<ul><li>Invalid email</li></ul>' && egal(r.emailRau.clase, ['input', 'input et_contact_error', 'et_pb_contact_message input'])
      && r.ambele.mesaj === '<p>Please, fill in the following fields:</p><ul><li>Nume</li></ul><p class="et_normal_padding">Please, fix the following errors:</p><ul><li>Invalid email</li></ul>'
      && egal(r.ambele.clase, ['input et_contact_error', 'input et_contact_error', 'et_pb_contact_message input']) && r.subsol.mesaj === '' && r.subsol.clase.every((c) => !/error/.test(c)),
    { r, trimise: formulareTrimise, ...detaliiCurate(ev, s) });
    // 2. trimiterea pe loc, succesul
    await completeaza(f, 0, BUN);
    await f.evaluate(() => window.axCompat.formular.aplica());
    const urma = await f.evaluate(async () => {
      const c = document.getElementById('et_pb_contact_form_0');
      const u = [];
      const t0 = performance.now();
      c.querySelector('button[type=submit]').click();
      u.push([0, c.querySelector('button').disabled]);
      while (performance.now() - t0 < 700) {
        await new Promise((x) => requestAnimationFrame(x));
        u.push([Math.round(performance.now() - t0), parseFloat(getComputedStyle(c).opacity)]);
      }
      return u;
    });
    const dupa = await stareF(f, 0);
    const subsol = await stareF(f, 1);
    const t = formulareTrimise[0] || {};
    verifica('formular valid (și aplica() chemat din nou): exact un POST, prin fetch, cu X-Ax-Formular: 1, multipart cu câmpurile formularului (cu nonce, capcană, '
      + 'referer), butonul dezactivat cât merge; containerul coboară spre 0,2 (~200 ms) și revine la 1; la „trimis” formularul (.et_pb_contact) dispare, '
      + 'mesajul ca <p> în .et-pb-contact-message, containerul cu style="opacity: 1;"; formularul din subsol neatins',
    formulareTrimise.length === 1 && t.json === true && t.tip === 'multipart/form-data' && t.fetchSite === 'same-origin'
      && egal(t.campuri, ['et_pb_contact_nume_0', 'et_pb_contact_email_0', 'et_pb_contact_mesaj_0', 'et_pb_contactform_submit_0', '_wpnonce-et-pb-contact-form-submitted-0',
        'ax_capcana', '_wp_http_referer']) && urma[0][1] === true && urma.some((x) => x[0] > 150 && x[0] < 300 && x[1] < 0.35)
      && dupa.mesaj === '<p>Îți mulțumim că ne-ai contactat</p>' && !dupa.contact && dupa.stil === 'opacity: 1;' && subsol.contact && subsol.mesaj === '',
    { trimise: formulareTrimise, urma: urma.filter((x, k) => k % 3 === 0), dupa, subsol });
    await context.close();
  }
  // 3. erorile serverului, clicul dublu, textul (nu HTML), redirect-urile
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/formular', permise: /status of 429/ });
    const f = page.mainFrame();
    formulareTrimise.length = 0;
    await completeaza(f, 0, Object.assign({}, BUN, { nume: 'Eroare' }));
    await apasa(f, 0);
    await page.waitForTimeout(700);
    const e1 = await stareF(f, 0);
    await completeaza(f, 1, Object.assign({}, BUN, { nume: 'Limita' }));
    await apasa(f, 1);
    await page.waitForTimeout(700);
    const e2 = await stareF(f, 1);
    verifica('răspunsul „eroare” (200 și 429): mesajele ca <p class="et_pb_contact_error_text">, câmpurile din „campuri” cu et_contact_error, formularul '
      + 'rămâne, butonul activ din nou; cele două formulare independente', formulareTrimise.length === 2
      && e1.mesaj === '<p class="et_pb_contact_error_text">Adresă de email nevalidă.</p>' && egal(e1.clase, ['input', 'input et_contact_error', 'et_pb_contact_message input'])
      && e1.contact && e1.buton === false && e2.mesaj === '<p class="et_pb_contact_error_text">Ai trimis prea multe mesaje într-un timp scurt. Încearcă din nou mai târziu.</p>'
      && e2.contact && e2.buton === false, { e1, e2, trimise: formulareTrimise });
    formulareTrimise.length = 0;
    await completeaza(f, 0, Object.assign({}, BUN, { nume: 'Lent' }));
    const dublu = await f.evaluate(async () => {
      const c = document.getElementById('et_pb_contact_form_0');
      const b = c.querySelector('button[type=submit]');
      b.click();
      b.click();
      c.querySelector('form').requestSubmit();
      c.querySelector('[name="et_pb_contact_nume_0"]').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
      await new Promise((x) => setTimeout(x, 1200));
      return { contact: !!c.querySelector('.et_pb_contact'), mesaj: c.querySelector('.et-pb-contact-message').textContent };
    });
    verifica('clicul dublu (și requestSubmit cât trimiterea merge): un singur POST, apoi succesul', formulareTrimise.length === 1 && dublu.contact === false
      && dublu.mesaj === 'Îți mulțumim că ne-ai contactat', { dublu, trimise: formulareTrimise });
    await completeaza(f, 1, Object.assign({}, BUN, { nume: 'Injectie' }));
    await apasa(f, 1);
    await page.waitForTimeout(700);
    const inj = await f.evaluate(() => { const m = document.querySelector('#et_pb_contact_form_1 .et-pb-contact-message'); return [m.innerHTML, m.querySelectorAll('img, b').length]; });
    verifica('mesajele serverului ajung ca text (textContent), niciodată ca HTML', inj[1] === 0 && inj[0] === '<p>&lt;img src=x onerror=alert(1)&gt;&lt;b&gt;gros&lt;/b&gt;</p>'
      && curate(ev, await stare(f)), inj);
    await context.close();
  }
  {
    const { context, page } = await deschide(browser, { cale: '/pagina/formular' });
    const f = page.mainFrame();
    await completeaza(f, 0, Object.assign({}, BUN, { nume: 'RedirectAlt' }));
    await apasa(f, 0);
    await page.waitForTimeout(800);
    const alt = [page.url().replace(BAZA, ''), (await stareF(f, 0)).mesaj];
    await completeaza(f, 1, Object.assign({}, BUN, { nume: 'Redirect' }));
    await Promise.all([page.waitForURL(/\/pagina\/baza$/, { timeout: 5000 }).catch(() => {}), apasa(f, 1)]);
    const redirect = page.url().replace(BAZA, '');
    verifica('redirect: unul spre altă gazdă e ignorat (succesul rămâne pe pagină), unul pe origine e urmat', egal(alt, ['/pagina/formular', '<p>Mulțumim!</p>'])
      && redirect === '/pagina/baza', { alt, redirect });
    await context.close();
  }
  // 4. rezerva: rețeaua picată sau un răspuns care nu e JSON → trimiterea nativă (pagina cu rezultatul de la server)
  const CAMPURI_0 = ['et_pb_contact_nume_0', 'et_pb_contact_email_0', 'et_pb_contact_mesaj_0', 'et_pb_contactform_submit_0', '_wpnonce-et-pb-contact-form-submitted-0',
    'ax_capcana', '_wp_http_referer'];
  for (const nume of ['Retea', 'Html']) {
    const { context, page } = await deschide(browser, { cale: '/pagina/formular' });
    const f = page.mainFrame();
    if (nume === 'Retea') {
      // rețeaua picată doar pentru trimiterea din runtime (cererea cu X-Ax-Formular), nu și pentru cea nativă de după
      await page.route('**/pagina/formular', (r) => (r.request().method() === 'POST' && r.request().headers()['x-ax-formular'] === '1' ? r.abort('failed') : r.continue()));
    }
    formulareTrimise.length = 0;
    await completeaza(f, 0, Object.assign({}, BUN, { nume }));
    await Promise.all([page.waitForSelector('#rezultat-nativ', { timeout: 8000 }).catch(() => {}), apasa(f, 0)]);
    const ok = await page.$('#rezultat-nativ');
    verifica('rezerva (' + (nume === 'Retea' ? 'rețeaua picată' : 'răspuns HTML, nu JSON') + '): după încercarea prin fetch, trimiterea nativă a formularului, '
      + 'fără antet, cu aceleași câmpuri; pagina cu rezultatul', !!ok && formulareTrimise.length === (nume === 'Retea' ? 1 : 2)
      && formulareTrimise[formulareTrimise.length - 1].json === false && egal(formulareTrimise[formulareTrimise.length - 1].campuri, CAMPURI_0)
      && (nume === 'Retea' || formulareTrimise[0].json === true), formulareTrimise);
    await context.close();
  }
  {
    const { context, page } = await deschide(browser, { cale: '/pagina/formular', reducedMotion: 'reduce' });
    const f = page.mainFrame();
    formulareTrimise.length = 0;
    await completeaza(f, 0, BUN);
    const op = await f.evaluate(async () => {
      const c = document.getElementById('et_pb_contact_form_0');
      c.querySelector('button[type=submit]').click();
      const u = [];
      for (let i = 0; i < 10; i++) {
        await new Promise((x) => setTimeout(x, 30));
        u.push(parseFloat(getComputedStyle(c).opacity));
      }
      return u;
    });
    verifica('prefers-reduced-motion: reduce: fără estompare (containerul rămâne la opacitatea 1)', formulareTrimise.length === 1 && op.every((x) => x === 1), op);
    await context.close();
  }
}

// Starea elementelor sticky la un scrollY: vârful vizual, poziția, clasele, style-ul, placeholder-ul de după fiecare.
const stareSticky = (f, y) => f.evaluate(async (y) => {
  window.scrollTo(0, y);
  await new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r)));
  const rez = {};
  document.querySelectorAll('.et_pb_sticky_module:not(.et_pb_sticky_placeholder)').forEach((e) => {
    const id = Array.from(e.classList).find((k) => /^et_pb_row_[0-9]/.test(k));
    const ph = e.nextElementSibling && e.nextElementSibling.classList.contains('et_pb_sticky_placeholder') ? e.nextElementSibling : null;
    rez[id] = { top: Math.round(e.getBoundingClientRect().top * 10) / 10, h: e.getBoundingClientRect().height, pos: getComputedStyle(e).position,
      clase: e.getAttribute('class'), style: e.getAttribute('style'), ph: ph ? { clase: ph.getAttribute('class'), style: ph.getAttribute('style'),
        id: ph.getAttribute('data-sticky-placeholder-id'), copii: ph.childElementCount, opacitate: getComputedStyle(ph).opacity } : null };
  });
  rez.placeholdere = document.querySelectorAll('.et_pb_sticky_placeholder').length;
  rez.has = Array.from(document.querySelectorAll('.has_et_pb_sticky')).map((e) => e.parentNode.className);
  rez.y = Math.round(scrollY);
  return rez;
}, y);
const declaratii = (s) => (s || '').split(';').map((x) => x.trim()).filter(Boolean).sort();

async function verificaSticky(browser) {
  scrie('== sticky (felia 3, sticky.md): antetul de telefon, teancul de carduri, limita secțiunii, <style>-urile de desktop, revenirea');
  for (const [eticheta, o, Hh] of [['desktop (1440)', {}, 0], ['telefon (390)', { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, ua: UA.iphone }, 90]]) {
    const { context, page, ev } = await deschide(browser, Object.assign({ cale: '/pagina/derulare' }, o));
    const f = page.mainFrame();
    const s = await stare(f);
    const latime = o.viewport ? o.viewport.width : 1440;
    const geo = await f.evaluate(() => {
      const r = (sel) => { const b = document.querySelector(sel).getBoundingClientRect(); return [b.top + scrollY, b.height]; };
      return { c: [1, 2, 3, 4].map((n) => r('.et_pb_row_' + n)), sectiune: r('.et_pb_section_1'), stiluri: Array.from(document.querySelectorAll('style.et_pb_sticky_module_style'))
        .map((st) => [Array.from(st.parentNode.classList).find((k) => /^et_pb_row_[0-9]/.test(k)), st.textContent, st.parentNode.lastElementChild === st]),
      diag: window.axCompat.diagnostic().filter((x) => /^sticky/.test(x)), decalaj: window.axCompat.sticky.decalaj() };
    });
    const B = geo.sectiune[0] + geo.sectiune[1];
    const S = [50, 100, 150 + Hh, 200 + Hh + 150 + geo.c[2][1]];
    const inceput = await stareSticky(f, 0);
    const txt = (id, corp) => '\n        .' + id + '.et_pb_sticky_module:not(.et_pb_sticky--editing) {' + corp + '}\n      ';
    const stiluriAsteptate = latime === 1440 ? [['et_pb_row_0_tb_header', txt('et_pb_row_0_tb_header', 'width: 0px; max-width: 2560px;'), true]]
      .concat([1, 2, 3, 4].map((n) => ['et_pb_row_' + n, txt('et_pb_row_' + n, ' max-width: 1440px;'), true]), [['et_pb_row_5', txt('et_pb_row_5', 'width: 1440px; max-width: 2580px;'), true]]) : [];
    verifica(eticheta + ': la încărcare nimic fixat (nici antetul aflat la vârf: N < S strict), niciun placeholder; <style class="et_pb_sticky_module_style"> '
      + (latime === 1440 ? 'cu textul observat ca ultim copil al fiecărui rând (lățimea lui, max-width din configurație, procentul din părinte)' : 'nu se pune pe telefon')
      + '; intrarea cu selectorul altfel refuzată', curate(ev, s) && inceput.placeholdere === 0 && inceput.has.length === 0
      && Object.keys(inceput).filter((k) => /^et_pb_row/.test(k)).every((k) => inceput[k].style === null && !/et_pb_sticky( |$)/.test(inceput[k].clase))
      && egal(geo.stiluri, stiluriAsteptate) && geo.diag.includes('sticky: intrare refuzată în „et_pb_sticky_elements”') && geo.decalaj === Hh,
    { stiluri: geo.stiluri, diag: geo.diag, decalaj: geo.decalaj, inceput, ...detaliiCurate(ev, s) });
    // modelul: fixat când N < S, vârful vizual min(S, B − H); în pași de-a lungul secțiunii
    const gresite = [];
    let fixatUnu = null;
    for (let y = geo.c[0][0] - 400; y < B + 200; y += 97) {
      const st = await stareSticky(f, y);
      [1, 2, 3, 4].forEach((n, k) => {
        const N = geo.c[k][0] - st.y;
        const H = geo.c[k][1];
        const fix = N < S[k];
        const top = fix ? Math.min(S[k], B - st.y - H) : N;
        const e = st['et_pb_row_' + n];
        if ((e.pos === 'fixed') !== fix || Math.abs(e.top - top) > 1) {
          gresite.push({ y: st.y, card: n, fix, top, real: [e.pos, e.top] });
        }
        if (n === 1 && fix && !fixatUnu && B - st.y - H > S[k]) {
          fixatUnu = e;
        }
      });
    }
    verifica(eticheta + ': teancul pe secțiune (pași de 97 px): fiecare card fixat exact când N < S (S = 50, 100, 150 + antet, 200 + antet + 150 + H3), '
      + 'la vârful min(S, B − H), deci lipit de marginea de jos a secțiunii la sfârșit', gresite.length === 0, gresite.slice(0, 6));
    verifica(eticheta + ': cardul fixat: et_pb_sticky et_pb_sticky--top, style-ul observat (position fixed și padding !important, marginile laterale 0 '
      + '!important, z-index 10000, lățimea și stânga din flux, top 50px, bottom auto, margin-top 0px); placeholder-ul imediat după el: o copie întreagă, '
      + 'cu et_pb_sticky_placeholder și data-sticky-placeholder-id, fără style și fără <style>-ul de desktop, invizibilă', !!fixatUnu
      && fixatUnu.clase === 'et_pb_row et_pb_row_1 et_pb_sticky_module et_pb_equal_columns proba-card et_pb_sticky et_pb_sticky--top'
      && egal(declaratii(fixatUnu.style), declaratii('position: fixed !important; padding: 40px !important; margin-right: 0px !important; margin-left: 0px !important; '
        + 'z-index: 10000; width: ' + (latime * 0.8) + 'px; left: ' + (latime * 0.1) + 'px; top: 50px; bottom: auto; margin-top: 0px;'))
      && fixatUnu.ph && fixatUnu.ph.clase === 'et_pb_row et_pb_row_1 et_pb_sticky_module et_pb_equal_columns proba-card et_pb_sticky_placeholder'
      && fixatUnu.ph.style === null && fixatUnu.ph.id === 'et_pb_row_1' && fixatUnu.ph.copii === 1 && fixatUnu.ph.opacitate === '0', fixatUnu);
    const jos = await stareSticky(f, B + 100);
    const limitat = jos.et_pb_row_1;
    verifica(eticheta + ': limita secțiunii: margin-top negativ !important (B − H − S); has_et_pb_sticky pe conținutul fiecărui layout cu un element fixat',
      /margin-top: -[0-9.]+px !important/.test(limitat.style || '') && egal(jos.has, Hh ? ['et-l et-l--header', 'et-l et-l--post'] : ['et-l et-l--post']), { style: limitat.style, has: jos.has });
    const sus = await stareSticky(f, 0);
    verifica(eticheta + ': înapoi la 0: niciun placeholder, clasele scoase, has_et_pb_sticky scos, în style rămâne doar margin-top: 0px (după limită)',
      sus.placeholdere === 0 && sus.has.length === 0 && [1, 2, 3, 4].every((n) => sus['et_pb_row_' + n].style === 'margin-top: 0px;'
        && sus['et_pb_row_' + n].clase === 'et_pb_row et_pb_row_' + n + ' et_pb_sticky_module et_pb_equal_columns proba-card'), sus);
    if (Hh) {
      const a = await stareSticky(f, 5);
      const h = a.et_pb_row_0_tb_header;
      const b = await stareSticky(f, 0);
      verifica(eticheta + ': antetul de telefon fixat de la primul pixel derulat, la top 0, cu z-index 10010 (antetul Theme Builder), placeholder după el; '
        + 'la 0 eliberat, cu style gol; rândul doar-desktop nu se fixează niciodată pe telefon', h.pos === 'fixed' && h.top === 0
        && egal(declaratii(h.style), declaratii('position: fixed !important; padding: 0px !important; z-index: 10010; width: 390px; left: 0px; top: 0px; bottom: auto; margin-top: 0px;'))
        && h.ph && egal(a.has, ['et-l et-l--header']) && b.et_pb_row_0_tb_header.style === '' && b.placeholdere === 0
        && (await stareSticky(f, geo.c[3][0] + 1700)).et_pb_row_5.pos !== 'fixed', { h, b: b.et_pb_row_0_tb_header });
    } else {
      const r5 = await stareSticky(f, geo.c[3][0] + 1700);
      verifica(eticheta + ': rândul cu position doar pe desktop se fixează pe desktop', r5.et_pb_row_5.pos === 'fixed', r5.et_pb_row_5);
    }
    const idem = await f.evaluate(() => {
      const a = document.body.innerHTML;
      window.axCompat.sticky.aplica();
      return a === document.body.innerHTML;
    });
    verifica(eticheta + ': aplica() din nou nu schimbă nimic', idem === true);
    await context.close();
  }
  // Resize-urile (pe live neobservate; recenzia înaintea comutării): regula de lățime refăcută fără ea însăși, padding-ul urmând
  // pragurile cât e fixat, valorile de dinainte din style întoarse la eliberare; id-urile care nu sunt ale unui modul și limitele ciudate.
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/derulare' });
    const f = page.mainFrame();
    const citeste = () => f.evaluate(() => ({
      stiluri: Array.from(document.querySelectorAll('style.et_pb_sticky_module_style')).map((st) => {
        const lat = /(?:^|[{ ])width: ([0-9.]+)px;/.exec(st.textContent);
        const max = /max-width: ([0-9.]+)px;/.exec(st.textContent);
        return [Array.from(st.parentNode.classList).find((k) => /^et_pb_row_[0-9]/.test(k)), lat ? Number(lat[1]) : null, max ? Number(max[1]) : null,
          st.parentNode.classList.contains('et_pb_sticky_placeholder')];
      }),
      latimePagina: document.documentElement.scrollWidth, fereastra: innerWidth,
      r5: [document.querySelector('.et_pb_row_5:not(.et_pb_sticky_placeholder)').getBoundingClientRect().width, getComputedStyle(document.querySelector('.et_pb_row_5:not(.et_pb_sticky_placeholder)')).position],
    }));
    const marime = async (l) => {
      await page.setViewportSize({ width: l, height: 900 });
      await page.waitForTimeout(150);
    };
    await marime(1100);
    const a = await citeste();
    const stil = (x, id) => x.stiluri.find((s) => s[0] === id) || null;
    verifica('resize 1440 → 1100 (desktop): <style>-ul de lățime refăcut la noua lățime (măsurată fără regula lui: 1100, nu 1440), max-width din procent '
      + 'refăcut; pagina fără depășire orizontală', curate(ev, await stare(f)) && egal(stil(a, 'et_pb_row_5'), ['et_pb_row_5', 1100, 2580, false])
      && egal(stil(a, 'et_pb_row_1'), ['et_pb_row_1', null, 1100, false]) && a.latimePagina === 1100 && a.r5[0] === 1100, a);
    const y5 = await f.evaluate(() => document.querySelector('.et_pb_row_5').getBoundingClientRect().top + scrollY + 50);
    await stareSticky(f, y5);
    await marime(1300);
    const b = await citeste();
    await stareSticky(f, 0);
    verifica('resize 1100 → 1300 cu rândul fixat: regula măsurată pe placeholder (1300), rândul fixat la lățimea nouă; fără <style> copiat în placeholder',
      b.r5[1] === 'fixed' && b.r5[0] === 1300 && egal(stil(b, 'et_pb_row_5'), ['et_pb_row_5', 1300, 2580, false]) && b.stiluri.every((s) => !s[3]) && b.latimePagina === 1300, b);
    await marime(1440);
    const geo = await f.evaluate(() => ({ c1: document.querySelector('.et_pb_row_1').getBoundingClientRect().top + scrollY,
      c2: document.querySelector('.et_pb_row_2').getBoundingClientRect().top + scrollY }));
    const pad = (st, id) => /(?:^|; )padding: ([^;]+) !important/.exec((st[id] && st[id].style) || '');
    const p1 = await stareSticky(f, geo.c1 + 200);
    await marime(820);
    const p2 = await stareSticky(f, geo.c1 + 200);
    const stiluriTableta = await f.evaluate(() => document.querySelectorAll('style.et_pb_sticky_module_style').length);
    await marime(1440);
    const p3 = await stareSticky(f, geo.c1 + 200);
    const stiluriDesktop = await citeste();
    verifica('cardul fixat peste praguri: padding-ul !important recitit din placeholder (40px desktop → 30px tabletă → 40px desktop); pe tabletă niciun '
      + '<style> de lățime (nici în placeholdere), înapoi pe desktop pe fiecare rând, nu în placeholdere', p1.et_pb_row_1.pos === 'fixed' && p2.et_pb_row_1.pos === 'fixed'
      && pad(p1, 'et_pb_row_1') && pad(p1, 'et_pb_row_1')[1] === '40px' && pad(p2, 'et_pb_row_1') && pad(p2, 'et_pb_row_1')[1] === '30px'
      && pad(p3, 'et_pb_row_1') && pad(p3, 'et_pb_row_1')[1] === '40px' && stiluriTableta === 0 && stiluriDesktop.stiluri.length === 6
      && stiluriDesktop.stiluri.every((s) => !s[3]), { p1: p1.et_pb_row_1.style, p2: p2.et_pb_row_1.style, p3: p3.et_pb_row_1.style, stiluriTableta, s: stiluriDesktop.stiluri });
    await stareSticky(f, 0);
    await f.evaluate(() => {
      const c = document.querySelector('.et_pb_row_2');
      c.style.setProperty('z-index', '7');
      c.style.setProperty('padding-top', '41px');
    });
    const fix2 = await stareSticky(f, geo.c2 - 50);
    const lib2 = await stareSticky(f, 0);
    verifica('valorile din style de dinainte de fixare (z-index: 7, padding-top: 41px) acoperite cât e fixat, întoarse la eliberare (fără margin-top: '
      + 'eliberarea nu era limitată)', fix2.et_pb_row_2.pos === 'fixed' && /z-index: 10000/.test(fix2.et_pb_row_2.style) && /padding: 41px 40px 40px !important/.test(fix2.et_pb_row_2.style)
      && egal(declaratii(lib2.et_pb_row_2.style), ['padding-top: 41px', 'z-index: 7']), { fix: fix2.et_pb_row_2.style, lib: lib2.et_pb_row_2.style });
    const y9 = await f.evaluate(() => document.querySelector('.et_pb_row_9').getBoundingClientRect().top + scrollY + 30);
    const s9 = await stareSticky(f, y9);
    const corp = await f.evaluate(() => ({ clase: document.body.getAttribute('class'), style: document.body.getAttribute('style'),
      ph: document.querySelectorAll('[data-sticky-placeholder-id="page"], body.et_pb_sticky_placeholder').length,
      diag: window.axCompat.diagnostic().filter((x) => /^sticky/.test(x)) }));
    await stareSticky(f, 0);
    verifica('id-ul „page” (o clasă a body-ului, nu a unui modul et_pb_*) refuzat: body-ul nici clonat, nici fixat; bottomLimit „toString” (cheie a '
      + 'prototipului) nesuportat, cu un rând în diagnostic, fără limită', curate(ev, await stare(f)) && !/et_pb_sticky/.test(corp.clase) && corp.style === null && corp.ph === 0
      && s9.et_pb_row_9.pos === 'fixed' && !/margin-top: -/.test(s9.et_pb_row_9.style) && corp.diag.includes('sticky: bottomLimit „toString” nesuportat')
      && corp.diag.filter((x) => x === 'sticky: intrare refuzată în „et_pb_sticky_elements”').length >= 1, { corp, s9: s9.et_pb_row_9 });
    await context.close();
  }
}

async function verificaLegaturile(browser) {
  scrie('== legăturile modulelor (opțiunea Divi „Module Link URL”, et_link_options_data): subsolul ca pe live');
  // O pagină nouă pentru fiecare clic (clicul o poate părăsi); adresa la care a ajuns fila și filele noi deschise.
  const clic = async (selector, pozitie, pregatire) => {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/legaturi' });
    const f = page.mainFrame();
    const s = await stare(f);
    if (pregatire) {
      await f.evaluate(pregatire);
    }
    const file = [];
    context.on('page', (p) => file.push(p));
    const inainte = page.url();
    await page.click(selector, pozitie ? { position: pozitie } : {});
    await page.waitForTimeout(700);
    const rez = { adresa: page.url().slice(BAZA.length), aramas: page.url() === inainte, file: [], curat: curate(ev, s), detalii: detaliiCurate(ev, s) };
    for (const p of file) {
      await p.waitForLoadState('load').catch(() => {});
      rez.file.push({ adresa: p.url().slice(BAZA.length), opener: await p.evaluate(() => window.opener === null ? 'null' : 'are').catch(() => '?') });
    }
    if (rez.aramas) {
      rez.diag = await f.evaluate(() => window.axCompat.diagnostic().filter((x) => /^legaturi/.test(x)));
      rez.deschideri = await f.evaluate(() => window.__deschideri || null);
    }
    await context.close();
    return rez;
  };
  const a = await clic('.proba-l0 p');
  verifica('un clic pe modulul cu legătură (_self) încarcă adresa lui în aceeași filă', a.curat && a.adresa === '/pagina/baza?din=modul' && a.file.length === 0, a);
  const b = await clic('.proba-l1-a');
  verifica('un clic pe un <a> din modul merge la adresa legăturii, nu la a modulului', b.adresa === '/pagina/baza?din=a', b);
  const c = await clic('.proba-l1-i');
  verifica('un clic într-un câmp de formular din modul nu navighează', c.aramas && c.file.length === 0, c);
  const d = await clic('.proba-l1', { x: 3, y: 3 });
  verifica('un clic pe marginea modulului care are și un <a> duce la adresa modulului', d.adresa === '/pagina/baza?din=modul1', d);
  const e = await clic('.proba-l2 p');
  verifica('_blank: o filă nouă cu adresa modulului, fără acces la pagina de acum (noopener); fila curentă rămâne', e.aramas && e.file.length === 1
    && e.file[0].adresa === '/pagina/baza?din=fila' && e.file[0].opener === 'null', e);
  const g = await clic('.proba-l4 p');
  verifica('un modul cu legătură într-un rând cu legătură: clicul pe modul duce doar la adresa lui', g.adresa === '/pagina/baza?din=interior' && g.file.length === 0, g);
  const h = await clic('.proba-l3-p');
  verifica('clicul pe rând, în afara modulului interior, duce la adresa rândului', h.adresa === '/pagina/baza?din=exterior', h);
  const i = await clic('.proba-l5 p');
  verifica('intrările greșite (javascript:, o clasă cu spațiu, un target necunoscut) sunt refuzate și notate; modulul nu navighează', i.aramas && i.file.length === 0
    && i.diag.length === 3 && i.diag.every((x) => x === 'legaturi: intrare refuzată în „et_link_options_data”'), i);
  const j = await clic('.proba-l2 p', null, () => {
    window.__deschideri = [];
    window.open = (u, t, f) => { window.__deschideri.push([u, t, f]); return null; };
    window.axCompat.legaturi.aplica();
    window.axCompat.legaturi.aplica();
  });
  verifica('axCompat.legaturi.aplica() de două ori în plus: un singur ascultător (o singură deschidere la clic)', j.aramas
    && egal(j.deschideri, [['/pagina/baza?din=fila', '_blank', 'noopener']]), j);
}

async function verificaSusSiAncorele(browser) {
  scrie('== sus, ancore și apariții (felia 2–3, sus.md, ancore-aterizare.md, aparitii.md): butonul „înapoi sus”, derularea lină la ancore, '
    + 'aterizarea cu #hash, et-animated');
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/derulare' });
    const f = page.mainFrame();
    const s = await stare(f);
    const pasi = await f.evaluate(async () => {
      const b = document.querySelector('.et_pb_scroll_top');
      const r = [[b.getAttribute('class'), b.getAttribute('style')]];
      for (const y of [200, 850, 1200, 799, 2500]) {
        window.scrollTo(0, y);
        await new Promise((x) => setTimeout(x, 80));
        r.push([b.getAttribute('class'), b.getAttribute('style')]);
      }
      return r;
    });
    verifica('butonul: la încărcare fără clasă; după derulare et-hidden (≤ 800), et-visible (> 800) cu style="display: inline;" care rămâne', curate(ev, s)
      && egal(pasi, [['et_pb_scroll_top et-pb-icon', null], ['et_pb_scroll_top et-pb-icon et-hidden', null], ['et_pb_scroll_top et-pb-icon et-visible', 'display: inline;'],
        ['et_pb_scroll_top et-pb-icon et-visible', 'display: inline;'], ['et_pb_scroll_top et-pb-icon et-hidden', 'display: inline;'], ['et_pb_scroll_top et-pb-icon et-visible', 'display: inline;']]), pasi);
    const clic = await f.evaluate(async () => {
      const u = [];
      const t0 = performance.now();
      document.querySelector('.et_pb_scroll_top').dispatchEvent(new MouseEvent('click', { bubbles: true }));
      for (const t of [400, 950]) {
        await new Promise((x) => setTimeout(x, t - (performance.now() - t0)));
        u.push(Math.round(scrollY));
      }
      return { u, clasa: document.querySelector('.et_pb_scroll_top').getAttribute('class'), hash: location.hash };
    });
    verifica('clic pe buton: derulare animată până la 0 în ~800 ms („swing”: ≈ jumătate la 400 ms), apoi et-hidden; adresa neschimbată',
      clic.u[0] > 2500 * 0.3 && clic.u[0] < 2500 * 0.7 && clic.u[1] === 0 && clic.clasa === 'et_pb_scroll_top et-pb-icon et-hidden' && clic.hash === '', clic);
    const a = await f.evaluate(async () => {
      window.scrollTo(0, 0);
      const t = document.getElementById('tinta');
      const tinta = t.getBoundingClientRect().top + scrollY;
      const ev1 = new MouseEvent('click', { bubbles: true, cancelable: true });
      const t0 = performance.now();
      document.querySelector('.proba-a').dispatchEvent(ev1);
      await new Promise((x) => setTimeout(x, 400 - (performance.now() - t0)));
      const mij = scrollY;
      await new Promise((x) => setTimeout(x, 500));
      const r = { tinta, mij, final: scrollY, hash: location.hash, prevenit: ev1.defaultPrevented };
      const alte = [];
      for (const sel of ['.proba-gol', '.proba-ascuns', '.proba-lipsa']) {
        const e = new MouseEvent('click', { bubbles: true, cancelable: true });
        document.querySelector(sel).addEventListener('click', (x) => x.preventDefault(), { once: true });
        const y0 = scrollY;
        document.querySelector(sel).dispatchEvent(e);
        await new Promise((x) => setTimeout(x, 120));
        alte.push(scrollY === y0);
      }
      r.alte = alte;
      return r;
    });
    verifica('ancora (desktop): clic pe href="#tinta": derulare animată în ~800 ms până la vârful țintei (decalaj 0), fără hash, implicitul împiedicat; '
      + '„#”, o țintă ascunsă și una inexistentă rămân ale browserului', a.prevenit && a.hash === '' && Math.abs(a.final - a.tinta) <= 1 && a.mij > a.tinta * 0.3
      && a.mij < a.tinta * 0.7 && egal(a.alte, [true, true, true]), a);
    const c = await f.evaluate(async () => {
      document.querySelector('.proba-absolut').setAttribute('href', location.origin + '/pagina/derulare?x=1#tinta');
      const tinta = document.getElementById('tinta').getBoundingClientRect().top + scrollY;
      const r = { tinta };
      for (const sel of ['.proba-cale', '.proba-absolut', '.proba-alta']) {
        window.scrollTo(0, 0);
        await new Promise((x) => setTimeout(x, 50));
        let prevenit = null;
        window.addEventListener('click', (e) => { prevenit = e.defaultPrevented; e.preventDefault(); }, { once: true });
        document.querySelector(sel).dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
        await new Promise((x) => setTimeout(x, 900));
        r[sel] = { prevenit, y: scrollY, hash: location.hash };
      }
      return r;
    });
    verifica('ancora scrisă cu calea paginii (/pagina/derulare#tinta) sau absolută, cu alt query: aceeași derulare, fără hash; spre altă pagină '
      + '(/pagina/baza#tinta): a browserului', c['.proba-cale'].prevenit === true && Math.abs(c['.proba-cale'].y - c.tinta) <= 1 && c['.proba-cale'].hash === ''
      && c['.proba-absolut'].prevenit === true && Math.abs(c['.proba-absolut'].y - c.tinta) <= 1 && c['.proba-alta'].prevenit === false && c['.proba-alta'].y === 0, c);
    const opr = await f.evaluate(async () => {
      const r = {};
      window.scrollTo(0, 2500);
      await new Promise((x) => setTimeout(x, 80));
      document.querySelector('.et_pb_scroll_top').dispatchEvent(new MouseEvent('click', { bubbles: true }));
      await new Promise((x) => setTimeout(x, 250));
      window.dispatchEvent(new WheelEvent('wheel', { deltaY: 10 }));
      r.sus = [scrollY];
      await new Promise((x) => setTimeout(x, 400));
      r.sus.push(scrollY);
      window.scrollTo(0, 0);
      await new Promise((x) => setTimeout(x, 80));
      document.querySelector('.proba-a').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
      await new Promise((x) => setTimeout(x, 250));
      window.dispatchEvent(new Event('touchstart'));
      r.ancora = [scrollY];
      await new Promise((x) => setTimeout(x, 400));
      r.ancora.push(scrollY);
      r.tinta = document.getElementById('tinta').getBoundingClientRect().top + scrollY;
      return r;
    });
    verifica('o rotiță în timpul derulării butonului „sus” și o atingere în timpul celei spre ancoră o opresc pe loc (utilizatorul câștigă)',
      opr.sus[0] > 0 && opr.sus[0] < 2500 && opr.sus[1] === opr.sus[0] && opr.ancora[0] > 0 && opr.ancora[0] < opr.tinta - 5 && opr.ancora[1] === opr.ancora[0], opr);
    await context.close();
  }
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/derulare', reducedMotion: 'reduce' });
    const f = page.mainFrame();
    const r = await f.evaluate(async () => {
      const rez = {};
      window.scrollTo(0, 2500);
      await new Promise((x) => setTimeout(x, 80));
      document.querySelector('.et_pb_scroll_top').dispatchEvent(new MouseEvent('click', { bubbles: true }));
      await new Promise((x) => setTimeout(x, 60));
      rez.sus = scrollY;
      const tinta = document.getElementById('tinta').getBoundingClientRect().top + scrollY;
      document.querySelector('.proba-a').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
      await new Promise((x) => setTimeout(x, 60));
      rez.ancora = [scrollY, tinta, location.hash];
      return rez;
    });
    verifica('prefers-reduced-motion: reduce: butonul „sus” și ancora sar direct (fără animație), tot fără hash', curate(ev, await stare(f)) && r.sus === 0
      && Math.abs(r.ancora[0] - r.ancora[1]) <= 1 && r.ancora[2] === '', r);
    await context.close();
  }
  {
    const { context, page } = await deschide(browser, { cale: '/pagina/derulare#tinta', reducedMotion: 'reduce', asteptare: 50 });
    const r = await page.evaluate(async () => {
      const tinta = Math.round(document.getElementById('tinta').getBoundingClientRect().top + scrollY);
      const la = async (t) => { await new Promise((x) => setTimeout(x, Math.max(0, t - (performance.now() - window.__axProba.load)))); return Math.round(scrollY); };
      return { tinta, devreme: await la(300), tarziu: await la(1200), restaurare: history.scrollRestoration };
    });
    verifica('prefers-reduced-motion: reduce, aterizarea cu #tinta: direct la țintă la load (fără saltul la 0 și fără alunecare), scrollRestoration = manual',
      Math.abs(r.devreme - r.tinta) <= 1 && Math.abs(r.tarziu - r.tinta) <= 1 && r.restaurare === 'manual', r);
    await context.close();
  }
  {
    const { context, page } = await deschide(browser, { cale: '/pagina/derulare#tinta', asteptare: 50 });
    const r = await page.evaluate(async () => {
      const la = async (t) => { await new Promise((x) => setTimeout(x, Math.max(0, t - (performance.now() - window.__axProba.load)))); return Math.round(scrollY); };
      const inainte = await la(300);
      window.dispatchEvent(new WheelEvent('wheel', { deltaY: 10 }));
      return { inainte, dupa: await la(1700) };
    });
    verifica('aterizarea cu #tinta și o rotiță în pauza de 700 ms: alunecarea nu mai pornește (pagina rămâne unde a lăsat-o utilizatorul)', r.inainte === 0 && r.dupa === 0, r);
    await context.close();
  }
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/derulare' });
    const ap = await page.evaluate(async () => {
      const cl = () => ['sus', 'ascuns', 'contor', 'jos'].map((n) => document.querySelector('.proba-apare-' + n).classList.contains('et-animated'));
      const r = { incarcare: cl(), opacitate: getComputedStyle(document.querySelector('.proba-apare-jos')).opacity };
      const jos = document.querySelector('.proba-apare-jos');
      window.scrollTo(0, jos.getBoundingClientRect().top + scrollY - innerHeight - 20);
      await new Promise((x) => setTimeout(x, 80));
      r.inainte = cl();
      window.scrollTo(0, jos.getBoundingClientRect().top + scrollY - innerHeight + 20);
      await new Promise((x) => setTimeout(x, 80));
      r.intrat = cl();
      window.scrollTo(0, 0);
      await new Promise((x) => setTimeout(x, 80));
      r.inapoi = cl();
      return r;
    });
    verifica('apariții: la load, elementul din fereastră și cel ascuns primesc et-animated (cutia ascunsă e la 0, ca pe live), contorul niciodată; '
      + 'cel de jos, ascuns de CSS, abia când vârful lui intră în fereastră; derularea înapoi nu scoate clasa', curate(ev, await stare(page.mainFrame()))
      && egal(ap.incarcare, [true, true, false, false]) && ap.opacitate === '0' && egal(ap.inainte, [true, true, false, false])
      && egal(ap.intrat, [true, true, false, true]) && egal(ap.inapoi, [true, true, false, true]), ap);
    await context.close();
  }
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/derulare', viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, ua: UA.iphone });
    const a = await page.evaluate(async () => {
      const t = document.getElementById('tinta');
      const tinta = t.getBoundingClientRect().top + scrollY;
      document.querySelector('.proba-a').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
      await new Promise((x) => setTimeout(x, 950));
      const r = { tinta, final: scrollY, decalaj: window.axCompat.sticky.decalaj(), vizibil: Math.round(t.getBoundingClientRect().top) };
      window.scrollTo(0, 0);
      await new Promise((x) => setTimeout(x, 80));
      document.querySelector('.proba-cale').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
      await new Promise((x) => setTimeout(x, 950));
      r.cale = [scrollY, Math.round(t.getBoundingClientRect().top), location.hash];
      return r;
    });
    verifica('ancora (telefon): oprită sub antetul de telefon fixat (decalaj = înălțimea lui, 90 px), și cea scrisă cu calea paginii, fără hash',
      curate(ev, await stare(page.mainFrame())) && a.decalaj === 90 && Math.abs(a.final - (a.tinta - 90)) <= 1 && a.vizibil === 90
      && Math.abs(a.cale[0] - (a.tinta - 90)) <= 1 && a.cale[1] === 90 && a.cale[2] === '', a);
    await context.close();
  }
  for (const [hash, asteptare, eticheta] of [['#tinta', 1700, 'o țintă sub 4000 px: 800 ms'], ['#departe', 2600, 'o țintă dincolo de 4000 px: 1600 ms']]) {
    const { context, page } = await deschide(browser, { cale: '/pagina/derulare' + hash, asteptare: 50 });
    const r = await page.evaluate(async (asteptare) => {
      const t0 = performance.now() - (performance.now() - window.__axProba.load);
      const la = async (t) => { await new Promise((x) => setTimeout(x, Math.max(0, t - (performance.now() - t0)))); return Math.round(scrollY); };
      const el = document.getElementById(location.hash.slice(1));
      const tinta = Math.round(el.getBoundingClientRect().top + scrollY);
      return { pauza: await la(600), mijloc: await la(asteptare === 1700 ? 1100 : 1500), final: await la(asteptare), tinta, restaurare: history.scrollRestoration, hash: location.hash };
    }, asteptare);
    verifica('aterizarea cu ' + hash + ' (' + eticheta + '): la load sare la 0 și scrollRestoration = manual; după 700 ms alunecă spre țintă; hash-ul rămâne',
      r.pauza === 0 && r.mijloc > 0 && r.mijloc < r.tinta && Math.abs(r.final - r.tinta) <= 1 && r.restaurare === 'manual' && r.hash === hash, r);
    await context.close();
  }
  for (const hash of ['#ascuns', '#lipsa']) {
    const { context, page } = await deschide(browser, { cale: '/pagina/derulare' + hash, asteptare: 1600 });
    const r = await page.evaluate(() => ({ y: scrollY, restaurare: history.scrollRestoration }));
    verifica('aterizarea cu ' + hash + ' (ascunsă / inexistentă): rămâne la 0, scrollRestoration neatins', r.y === 0 && r.restaurare === 'auto', r);
    await context.close();
  }
}

async function verificaClaseleUa(browser) {
  scrie('== clase-ua: regula pe tabel și clasele puse în pagină');
  {
    const { context, page } = await deschide(browser, { cale: '/pagina/baza' });
    const tabel = TABEL_UA.map(([e, cheie, nav, asteptat]) => [e, cheie === null ? 'ProbaBot/1.0' : (cheie === '' ? '' : UA[cheie]), nav, asteptat]);
    const rez = await page.evaluate((t) => t.map(([, ua, nav]) => {
      let n = {};
      if (nav === 'fals') {
        n = { standalone: false };
      } else if (nav === 'adevarat') {
        n = { standalone: true };
      } else if (nav === 'arunca') {
        n = Object.defineProperty({}, 'standalone', { get() { throw new Error('nu'); } });
      }
      return window.axCompat.claseUa.calculeaza(ua, n);
    }), tabel);
    tabel.forEach(([e, , , asteptat], i) => verifica('regula: ' + e + ' → ' + (asteptat.join(' ') || '(nimic)'), egal(rez[i], asteptat), rez[i]));
    await context.close();
  }
  const pagini = [
    ['Chrome desktop', { ua: UA.chromeWin }, ['chrome']],
    ['iPhone emulat (UA iPhone, isMobile, hasTouch, 390 px; observat)', { ua: UA.iphone, isMobile: true, hasTouch: true, viewport: { width: 390, height: 844 } },
      ['et_mobile_device', 'et_mobile_device_not_ipad', 'safari', 'iphone'], 'display: block;'],
    ['iPhone cu navigator.standalone === false (ca pe dispozitivul real)', { ua: UA.iphone, isMobile: true, hasTouch: true, viewport: { width: 390, height: 844 },
      init: STANDALONE_FALS },
    ['et_mobile_device', 'et_mobile_device_not_ipad', 'uiwebview', 'iphone']],
    ['iPad emulat (UA de Safari Mac, isMobile, hasTouch, standalone === false, 820 px; observat pe live)', { ua: UA.safariMac, isMobile: true, hasTouch: true,
      viewport: { width: 820, height: 1180 }, init: STANDALONE_FALS }, ['et_mobile_device', 'et_mobile_device_not_ipad', 'uiwebview']],
    ['Safari Mac (observat)', { ua: UA.safariMac }, ['safari'], 'display: block;'],
    ['Firefox', { ua: UA.firefox }, ['gecko']],
    ['Chrome Android (implicit OBS-03)', { ua: UA.android, isMobile: true, hasTouch: true, viewport: { width: 412, height: 915 } },
      ['et_mobile_device', 'et_mobile_device_not_ipad', 'chrome']],
  ];
  for (const [eticheta, o, asteptat, stilCorp] of pagini) {
    const { context, page, ev } = await deschide(browser, Object.assign({ cale: '/pagina/baza' }, o));
    const s = await stare(page.mainFrame());
    await page.setViewportSize({ width: o.viewport && o.viewport.width < 800 ? 1024 : 390, height: 800 });
    await page.waitForTimeout(150);
    const dupaResize = await page.evaluate(() => [document.body.getAttribute('class'),
      Array.from(document.querySelectorAll('.et_pb_column_single, .et-last-child, [class*="et_pb_row_1-"]')).length]);
    const claseUa = mutatie(s, 'body', 'class');
    verifica('pagina, ' + eticheta + ': <body class> = clasele serverului + ' + asteptat.join(' ') + ', o dată, înainte de DOMContentLoaded; '
      + (stilCorp ? '<body style="' + stilCorp + '"> după load; ' : 'fără style pe <body>; ') + 'clasele UA și structura neschimbate după resize',
      curate(ev, s) && s.bodyClass === BODY_SERVER + ' ' + asteptat.join(' ') && claseUa.length >= 1 && claseUa.every((j) => j.t < s.P.dcl)
      && s.bodyStyle === (stilCorp || null) && dupaResize[0] === s.bodyClass && dupaResize[1] === 6
      && mutatie(s, 'body', 'style').every((j) => j.t >= s.P.load),
    { body: s.bodyClass, style: s.bodyStyle, claseUa, dcl: s.P.dcl, dupaResize, ...detaliiCurate(ev, s) });
    await context.close();
  }
}

async function verificaSandbox(browser, baza) {
  scrie('== Previzualizarea din admin: iframe sandbox="allow-scripts" fără allow-same-origin (cu adresă și srcdoc)');
  const { context, page, ev } = await deschide(browser, { cale: '/gazda/sandbox', cadre: ['cu-adresa', 'srcdoc'],
    intarzieri: { '/assets/compat/comun/v1/incarcare.js': 400 } });
  for (const nume of ['cu-adresa', 'srcdoc']) {
    const f = cadru(page, nume);
    if (!f) {
      verifica(nume + ': cadrul există', false);
      continue;
    }
    const s = await stare(f);
    const direct = await f.evaluate(() => {
      const r = {};
      try {
        r.cookie = typeof document.cookie;
      } catch (e) {
        r.cookie = e.name;
      }
      try {
        r.local = typeof window.localStorage;
      } catch (e) {
        r.local = e.name;
      }
      return r;
    });
    const util = await f.evaluate(() => {
      const ax = window.axCompat;
      const loc = ax.stocare('local');
      const ses = ax.stocare('sesiune');
      return { citit: ax.cookie.citeste(), scris: ax.cookie.scrie('axproba=1'), loc: [loc.disponibila, loc.scrie('k', 'v'), loc.citeste('k'), loc.sterge('k')],
        ses: [ses.disponibila, ses.scrie('k', 'v'), ses.citeste('k'), ses.sterge('k')], adresa: [ax.adresaSigura('/x.css'), ax.adresaSigura('//alt.example/x.css')] };
    });
    verifica(nume + ': origine opacă (self.origin "null"); accesul direct la cookie și localStorage aruncă SecurityError',
      s.origine === 'null' && direct.cookie === 'SecurityError' && direct.local === 'SecurityError', { origine: s.origine, direct });
    verifica(nume + ': axCompat.cookie și axCompat.stocare nu aruncă („”, false, indisponibilă); adresaSigura merge pe baza documentului',
      util.citit === '' && util.scris === false && egal(util.loc, [false, false, null, false]) && egal(util.ses, [false, false, null, false])
      && egal(util.adresa, [true, false]), util);
    const inainte = link(s, 'proba-inainte-css');
    verifica(nume + ': fără erori și fără încălcări CSP; html.js, preload-urile trecute (și cea venită înaintea runtime-ului), foaia late, '
      + 'clasa chrome, structura, fit-vids, containerul dg, modulele în ordine, CSSOM-ul ca pe pagina obișnuită', s.P && s.P.erori.length === 0
      && s.P.csp.length === 0 && s.htmlClass === 'js' && linkuriTarziu(s).every((l) => l.rel === 'stylesheet') && inainte && inainte.rel === 'stylesheet'
      && late(s).length === 1 && s.bodyClass === BODY_SERVER + ' chrome' && egal(s.P.ordine, ORDINE_BAZA) && egal(s.foi, ['proba-inainte-css'].concat(baza.foi))
      && s.stil.tarziu === '11px' && egal(s.structura, baza.structura) && s.subsolStyle === 'z-index: 3;' && s.antetStyle === 'z-index: 3;' && s.fitVids.numar === 1 && s.dg.marcaj === DG_MARCAJ,
    { P: s.P && { erori: s.P.erori, csp: s.P.csp, ordine: s.P.ordine }, body: s.bodyClass, foi: s.foi, linkuri: linkuriTarziu(s) });
  }
  verifica('pagina gazdă: fără erori, fără consolă, nicio cerere spre altă gazdă', ev.erori.length === 0 && ev.consola.length === 0 && ev.straine.length === 0
    && ev.refuzuri.length === 0, ev);
  await context.close();
}

async function verificaMartorii(browser) {
  scrie('== Martorii CSP: un script inline (în afara runtime-ului) și speculationrules fără \'inline-speculation-rules\' sunt blocate');
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/csp-martor', permise: /Content Security Policy|inline script/ });
    const s = await stare(page.mainFrame());
    verifica('scriptul inline nu rulează, încălcarea script-src e prinsă de observator; runtime-ul merge mai departe', s.P.inline === 0
      && s.P.csp.length === 1 && /^script-src/.test(s.P.csp[0].directiva) && egal(s.P.ordine, ORDINE_BAZA) && ev.erori.length === 0, { csp: s.P.csp, inline: s.P.inline });
    await context.close();
  }
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/speculatii-fara-cuvant', permise: /speculation rules violates/ });
    const s = await stare(page.mainFrame());
    verifica('blocul speculationrules (D3: rămâne ca date) sub script-src \'self\' fără \'inline-speculation-rules\': încălcare CSP pe fiecare '
      + 'pagină, regulile nu se aplică — politica site-ului are nevoie de cuvânt (sau de hash-ul blocului)', s.P.csp.length === 1
      && s.P.csp[0].blocat === 'inline' && egal(s.P.ordine, ORDINE_BAZA) && ev.erori.length === 0, { csp: s.P.csp });
    await context.close();
  }
}

// ---------------------------------------------------------------------------------------------------------------------
async function verificaCalendarul(browser) {
  scrie('== calendar (pista K, wcpc/v1/calendar.js): grila lunii, navigarea, fereastra, telefonul, filtrul, fără CDN, fără erori');
  const citeste = (f) => f.evaluate(() => {
    const cal = document.querySelector('.wc-products-calendar .ax-cal');
    const celula = (k) => document.querySelector('.ax-cal-zi[data-date="' + k + '"]');
    const chipuri = (k) => Array.from((celula(k) || document.createElement('div')).querySelectorAll('.ax-cal-chip')).map((c) => c.textContent);
    const fer = document.querySelector('.ax-cal-fereastra');
    const vizibil = (el) => !!el && getComputedStyle(el).display !== 'none' && !el.hidden;
    const grila = document.querySelector('.ax-cal-grila');
    return {
      modul: !!(window.axCompat && window.axCompat.calendar), calendare: document.querySelectorAll('.ax-cal').length,
      stiluri: document.querySelectorAll('#ax-wcpc-stil').length, titlu: cal ? cal.querySelector('.ax-cal-titlu').textContent : null,
      capete: Array.from(document.querySelectorAll('.ax-cal-cap')).map((c) => c.textContent), zile: document.querySelectorAll('.ax-cal-zi').length,
      prima: (document.querySelector('.ax-cal-zi') || {}).getAttribute ? document.querySelector('.ax-cal-zi').getAttribute('data-date') : null,
      azi: (document.querySelector('.ax-cal-zi[aria-current="date"]') || { getAttribute: () => null }).getAttribute('data-date'),
      trecuta: !!(celula('2026-11-07') && celula('2026-11-07').classList.contains('ax-cal-zi--trecuta')),
      chip21: chipuri('2026-11-21'), chip22: chipuri('2026-11-22'), chip07: chipuri('2026-11-07'),
      maiMult21: celula('2026-11-21') ? (celula('2026-11-21').querySelector('.ax-cal-mai-mult') || {}).textContent || null : null,
      trecutEstompat: !!document.querySelector('.ax-cal-zi[data-date="2026-11-07"] .ax-cal-chip--trecut'),
      inaltimeGrila: grila ? Math.round(grila.getBoundingClientRect().height) : 0, inaltimePagina: document.documentElement.scrollHeight,
      fereastra: vizibil(fer), fTitlu: fer && vizibil(fer) ? (fer.querySelector('.ax-cal-f-titlu') || {}).textContent || null : null,
      fRanduri: fer && vizibil(fer) ? Array.from(fer.querySelectorAll('.ax-cal-f-rand')).map((r) => r.textContent) : [],
      fNota: fer && vizibil(fer) ? (fer.querySelector('.ax-cal-f-nota') || {}).textContent || null : null,
      fButon: fer && vizibil(fer) && fer.querySelector('.ax-cal-f-buton') ? fer.querySelector('.ax-cal-f-buton').getAttribute('href') : null,
      fPoza: fer && vizibil(fer) && fer.querySelector('.ax-cal-poza img') ? fer.querySelector('.ax-cal-poza img').getAttribute('src') : null,
      fAlege: fer && vizibil(fer) ? Array.from(fer.querySelectorAll('.ax-cal-alege-titlu')).map((x) => x.textContent) : [],
      fInapoi: !!(fer && vizibil(fer) && fer.querySelector('.ax-cal-inapoi')), focus: document.activeElement ? document.activeElement.className : '',
      imgInjectat: document.querySelectorAll('.ax-cal img:not(.ax-cal-poza img), .ax-cal-fereastra img[src="x"]').length, xss: window.__axXss || 0,
    };
  });
  const chip = (f, k, n) => f.evaluate(([k, n]) => {
    const c = document.querySelectorAll('.ax-cal-zi[data-date="' + k + '"] .ax-cal-chip')[n];
    const r = c.getBoundingClientRect();
    return { x: r.left + r.width / 2, y: r.top + r.height / 2 };
  }, [k, n]);
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/calendar', ceas: CEAS_CALENDAR });
    const f = page.mainFrame();
    const s = await stare(f);
    const r0 = await citeste(f);
    verifica('grila: o lună (noiembrie 2026, ziua de azi a site-ului), de luni până duminică, mereu 6 săptămâni (42 de zile, de la 26 octombrie); ziua de azi '
      + 'marcată (aria-current), zilele trecute estompate; un singur <style> al modulului; nicio cerere spre altă gazdă (fără CDN), nicio eroare',
      curate(ev, s) && r0.modul && r0.calendare === 1 && r0.stiluri === 1 && r0.titlu === 'noiembrie 2026'
      && egal(r0.capete, ['lun.', 'mar.', 'mie.', 'joi', 'vin.', 'sâm.', 'dum.']) && r0.zile === 42 && r0.prima === '2026-10-26' && r0.azi === '2026-11-18'
      && r0.trecuta, { r0, ...detaliiCurate(ev, s) });
    verifica('etichetele zilei: ora și titlul (referințele de caractere ale titlului decodate, ca text), cel mult două pe zi și „+1 încă”; evenimentul de mai '
      + 'multe zile și a doua zi (fără oră); cel trecut estompat; titlul cu „<img …>” rămâne text (niciun element, nimic rulat)',
      egal(r0.chip21, ['09:00Weekend de pictură în ulei', '10:00Atelier de ceramică & lut – începători']) && r0.maiMult21 === '+1 încă'
      && egal(r0.chip22, ['Weekend de pictură în ulei']) && r0.trecutEstompat && r0.xss === 0 && r0.imgInjectat === 0, r0);
    const p = await chip(f, '2026-11-21', 1);
    await page.mouse.move(p.x, p.y);
    await page.waitForTimeout(250);
    const r1 = await citeste(f);
    verifica('trecerea mouse-ului: fereastra evenimentului, cu poza, titlul, zilele în română, „Program” (nu „Pregram”), prețul, nota și butonul spre pagina '
      + 'produsului (?selected_date=); grila și pagina nu se mișcă',
      r1.fereastra && r1.fTitlu === 'Atelier de ceramică & lut – începători' && egal(r1.fRanduri, ['Data:sâmbătă, 21 noiembrie 2026', 'Program:10:00 – 13:00',
        'Preț:250\u00a0lei']) && r1.fNota === 'Adu un șorț.' && r1.fButon === '/product/atelier-ceramica/?selected_date=2026-11-21'
      && r1.fPoza === '/fixturi/galerie-4x3.png' && r1.inaltimeGrila === r0.inaltimeGrila && r1.inaltimePagina === r0.inaltimePagina, r1);
    await page.mouse.move(5, 5);
    await page.waitForTimeout(400);
    const r2 = await citeste(f);
    await page.mouse.click(p.x, p.y);
    await page.waitForTimeout(150);
    const r3 = await citeste(f);
    await page.keyboard.press('Escape');
    await page.waitForTimeout(100);
    const r4 = await citeste(f);
    verifica('fereastra se închide când mouse-ul pleacă; la clic rămâne, cu focusul pe „×”; Esc o închide și întoarce focusul pe etichetă',
      !r2.fereastra && r3.fereastra && r3.focus === 'ax-cal-inchide' && !r4.fereastra && /ax-cal-chip/.test(r4.focus), { r2: r2.fereastra, r3: r3.focus, r4: r4.focus });
    const pr = await chip(f, '2026-11-26', 0);
    await page.mouse.click(pr.x, pr.y);
    await page.waitForTimeout(150);
    const r5 = await citeste(f);
    verifica('datele rele: o adresă javascript: nu devine buton, o poză de pe altă gazdă nu se încarcă (nicio cerere), titlul cu HTML e text',
      r5.fereastra && r5.fButon === null && r5.fPoza === null && r5.fTitlu === '<img src=x onerror="window.__axXss=1">Rău' && r5.xss === 0 && ev.straine.length === 0, r5);
    await page.mouse.click(5, 5);
    await f.evaluate(() => document.querySelectorAll('.ax-cal-nav .ax-cal-btn')[1].click());
    const r6 = await citeste(f);
    await f.evaluate(() => { const b = document.querySelectorAll('.ax-cal-nav .ax-cal-btn')[0]; b.click(); b.click(); });
    const r7 = await citeste(f);
    verifica('navigarea: „Luna viitoare” → decembrie 2026 (cu evenimentul lui), „Luna trecută” de două ori → octombrie 2026; tot 42 de zile, aceeași înălțime a grilei',
      r6.titlu === 'decembrie 2026' && r6.zile === 42 && r6.inaltimeGrila === r0.inaltimeGrila && r7.titlu === 'octombrie 2026' && r7.zile === 42
      && r7.inaltimeGrila === r0.inaltimeGrila, { r6: [r6.titlu, r6.zile, r6.inaltimeGrila], r7: [r7.titlu, r7.zile, r7.inaltimeGrila], h: r0.inaltimeGrila });
    await f.evaluate(() => document.querySelectorAll('.ax-cal-nav .ax-cal-btn')[1].click());
    await f.selectOption('select.wcpc-category-filter', '102');
    const r8 = await citeste(f);
    await f.selectOption('select.wcpc-category-filter', '');
    const r9 = await citeste(f);
    verifica('filtrul de categorie (id-urile din category_ids): „Pictură” lasă doar evenimentele ei; „toate” le aduce înapoi',
      egal(r8.chip21, ['09:00Weekend de pictură în ulei']) && r8.maiMult21 === null && egal(r8.chip07, ['10:00Curs de caligrafie']) && r9.chip21.length === 2
      && r9.maiMult21 === '+1 încă', { r8: r8.chip21, r9: r9.chip21 });
    await f.focus('.ax-cal-zi[data-date="2026-11-21"] .ax-cal-chip');
    await page.keyboard.press('Enter');
    await page.waitForTimeout(150);
    const r10 = await citeste(f);
    verifica('tastatura: o etichetă primește focusul și Enter deschide fereastra ei', r10.fereastra && r10.fTitlu === 'Weekend de pictură în ulei'
      && egal(r10.fRanduri.slice(0, 2), ['Data:21–22 noiembrie 2026', 'Program:09:00 – 17:00']), r10);
    verifica('nicio eroare și nicio cerere spre altă gazdă după toate acțiunile', curate(ev, await stare(f)), detaliiCurate(ev, await stare(f)));
    await context.close();
  }
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/calendar', ceas: CEAS_CALENDAR, ua: UA.android, viewport: { width: 390, height: 844 },
      isMobile: true, hasTouch: true });
    const f = page.mainFrame();
    const s = await stare(f);
    const fond = (k) => f.evaluate((k) => {
      const b = document.querySelector('.ax-cal-zi[data-date="' + k + '"] .ax-cal-zi-buton');
      return b ? { fond: getComputedStyle(b).backgroundColor, vizibil: getComputedStyle(b).display !== 'none',
        numar: (document.querySelector('.ax-cal-zi[data-date="' + k + '"] .ax-cal-numar') || {}).textContent || null,
        lat: Math.round(b.getBoundingClientRect().width), inalt: Math.round(b.getBoundingClientRect().height) } : null;
    }, k);
    const z21 = await fond('2026-11-21');
    const z19 = await fond('2026-11-19');
    const chipVizibil = await f.evaluate(() => getComputedStyle(document.querySelector('.ax-cal-lista')).display !== 'none');
    verifica('telefon (390 px): zilele cu evenimente colorate, cu numărul lor (21: 3), ca butoane de cel puțin 44 px înălțime; etichetele ascunse; zilele fără '
      + 'evenimente nu sunt butoane', curate(ev, s) && z21 && z21.vizibil && z21.fond !== 'rgba(0, 0, 0, 0)' && z21.numar === '3' && z21.inalt >= 44
      && z19 === null && !chipVizibil, { z21, z19, chipVizibil, ...detaliiCurate(ev, s) });
    await f.tap('.ax-cal-zi[data-date="2026-11-21"] .ax-cal-zi-buton');
    await page.waitForTimeout(150);
    const t1 = await citeste(f);
    await f.tap('.ax-cal-alege-btn >> nth=1');
    await page.waitForTimeout(150);
    const t2 = await citeste(f);
    await f.tap('.ax-cal-inapoi');
    await page.waitForTimeout(150);
    const t3 = await citeste(f);
    const jos = await f.evaluate(() => { const r = document.querySelector('.ax-cal-fereastra').getBoundingClientRect(); return { jos: Math.round(window.innerHeight - r.bottom), st: Math.round(r.left) }; });
    verifica('telefon: atingerea zilei deschide lista ei („Ateliere”, ziua, „Alege atelierul:”, cele trei evenimente), jos pe ecran; un eveniment deschide fereastra '
      + 'lui cu „‹ Înapoi”, care întoarce la listă',
      t1.fereastra && t1.fTitlu === 'Ateliere' && egal(t1.fRanduri, ['Data:sâmbătă, 21 noiembrie 2026', 'Alege atelierul:']) && t1.fAlege.length === 3
      && t2.fereastra && t2.fTitlu === t1.fAlege[1] && t2.fInapoi && t3.fTitlu === 'Ateliere' && jos.jos === 12 && jos.st === 12, { t1, t2: t2.fTitlu, t3: t3.fTitlu, jos });
    verifica('telefon: nicio eroare, nicio cerere spre altă gazdă', curate(ev, await stare(f)), detaliiCurate(ev, await stare(f)));
    await context.close();
  }
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/calendar-dublu', ceas: CEAS_CALENDAR });
    const f = page.mainFrame();
    const s = await stare(f);
    const r = await citeste(f);
    verifica('a doua includere a modulului nu face nimic (un singur calendar, un singur stil)', curate(ev, s) && r.calendare === 1 && r.stiluri === 1, r);
    await context.close();
  }
  {
    const { context, page, ev } = await deschide(browser, { cale: '/pagina/calendar-fara', ceas: CEAS_CALENDAR });
    const f = page.mainFrame();
    const s = await stare(f);
    const r = await citeste(f);
    verifica('fără calendar în pagină, modulul nu face nimic (niciun stil, nicio fereastră)', curate(ev, s) && r.modul && r.calendare === 0 && r.stiluri === 0
      && (await f.evaluate(() => document.querySelectorAll('.ax-cal-fereastra').length)) === 0, r);
    await context.close();
  }
}

async function main() {
  fs.mkdirSync(DOSAR_DEV, { recursive: true });
  scrie('Poarta G-compat — runtime-ul compat (public/assets/compat/) pe pagini inventate, ' + new Date().toISOString());
  verificaManifestul();
  await new Promise((gata, esec) => {
    srv.once('error', esec);
    srv.listen(PORT, '127.0.0.1', gata);
  });
  BAZA = 'http://127.0.0.1:' + srv.address().port;
  scrie('Serverul de probă: ' + BAZA);
  const browser = await chromium.launch();
  try {
    const baza = await verificaBaza(browser);
    await verificaMomenteleFoilor(browser);
    await verificaFaraCadru(browser);
    await verificaDateleRele(browser);
    await verificaAsezarea(browser);
    await verificaIdempotenta(browser, baza);
    await verificaFile(browser);
    await verificaStructura(browser);
    await verificaMeniulMobil(browser);
    await verificaConsimtamantul(browser);
    await verificaUrmarirea(browser);
    await verificaCaruselul(browser);
    await verificaGaleria(browser);
    await verificaDivimenus(browser);
    await verificaVideo(browser);
    await verificaToggle(browser);
    await verificaMultiView(browser);
    await verificaFormularul(browser);
    await verificaAbonarea(browser);
    await verificaCalendarul(browser);
    await verificaLegaturile(browser);
    await verificaSticky(browser);
    await verificaSusSiAncorele(browser);
    await verificaClaseleUa(browser);
    await verificaStatisticile(browser);
    await verificaGlobalele(browser);
    await verificaSandbox(browser, baza);
    await verificaMartorii(browser);
  } finally {
    await browser.close();
    srv.close();
  }
  const trecute = rezultate.filter(Boolean).length;
  const rezumat = trecute === rezultate.length
    ? 'compat: ' + trecute + '/' + rezultate.length + ' verificări trecute (Chromium, pagini inventate, CSP fără inline, sandbox)'
    : 'compat: EȘEC — ' + (rezultate.length - trecute) + ' din ' + rezultate.length + ' verificări au picat';
  scrie('');
  scrie(rezumat);
  fs.writeFileSync(RAPORT, iesire.join('\n') + '\n');
  process.exitCode = trecute === rezultate.length ? 0 : 1;
}

main().catch((e) => {
  console.error('EROARE: ' + (e && e.stack ? e.stack : e));
  try {
    srv.close();
  } catch (x) {
    // serverul poate să nu fi pornit
  }
  process.exitCode = 1;
});
