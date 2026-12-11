<?php
/**
 * Scriptul builderului de emailuri (views/admin/emails/builder.php), pus în pagină ca până acum (inline, după datele din
 * window.EB_DATE). Pânza desenează fiecare bloc cu ACELAȘI HTML ca NewsletterService::renderBlock (varianta de calculator),
 * deci emailul din editor e emailul trimis: blocurile lipite, culorile, marginile, o linie albă din poză. Desktop / Mobil cer
 * emailul de la server (/admin/emails/builder/preview), într-un cadru izolat nou la fiecare clic (sandbox="allow-scripts").
 * Din 11 dec 2026: bara de text are și „Tăiat” (S, Ctrl+Shift+X); blocul „Cod HTML” nu intră în pagina adminului: pe pânză e un
 * cadru cu sandbox fără scripturi (codul curățat cu aceleași liste ca HtmlEmailSigur, redesenat după o pauză în scris); conturul și
 * colțurile (stilContur) și coloanele păstrate pe telefon (un rând de tabel), ca NewsletterService.
 */
?>
<script>
(function() {
'use strict';

const D = window.EB_DATE || {};
const C = Object.assign({principala:'#0f766e', inchisa:'#134e4a', fundal_deschis:'#f0fdfa', text:'#1f2937', text_secundar:'#64748b', linie:'#e2e8f0'}, D.culori || {});

/* ═══════════════════════════════════════════════════════════
   STAREA
═══════════════════════════════════════════════════════════ */
let blocks  = Array.isArray(D.blocuri) ? D.blocuri : [];
let sel     = null;      // null | {i} | {i, ci, cbi} | {subsol:true}
let tab     = 'continut';
let history = [];
let future  = [];
let dirty   = false;
let previewMode = 'edit';
let dragState   = null;
let editare     = null;  // {el, cale} cât se scrie pe pânză

/* ═══════════════════════════════════════════════════════════
   TIPURILE DE BLOC
═══════════════════════════════════════════════════════════ */
const BLOCK_TYPES = {
  logo:           {label:'Logo'},
  menu:           {label:'Meniu'},
  products:       {label:'Produse'},
  coupon:         {label:'Cod reducere'},
  coupon_unic:    {label:'Cod unic'},
  articole:       {label:'Articole blog'},
  numaratoare:    {label:'Countdown'},
  header:         {label:'Titlu'},
  text:           {label:'Text'},
  image:          {label:'Imagine'},
  video:          {label:'Video'},
  button:         {label:'Buton'},
  quote:          {label:'Citat'},
  html:           {label:'Cod HTML'},
  social:         {label:'Social media'},
  divider:        {label:'Separator'},
  spacer:         {label:'Spațiu'},
  columns_2:      {label:'2 coloane'},
  columns_2_6040: {label:'Coloane 60 / 40'},
  columns_2_4060: {label:'Coloane 40 / 60'},
  columns_2_7030: {label:'Coloane 70 / 30'},
  columns_2_3070: {label:'Coloane 30 / 70'},
  columns_3:      {label:'3 coloane'},
};
const eticheta = t => (BLOCK_TYPES[t] || {label: t || 'Bloc'}).label;
// Eticheta unui bloc din email: „Cod unic” e un bloc „coupon” cu `unic` (codul făcut de automatizare pentru fiecare abonat).
const etichetaBloc = b => (b && b.type === 'coupon' && b.unic) ? eticheta('coupon_unic') : eticheta(b && b.type);
const COD_UNIC = (D.codUnic && D.codUnic.cod) || '';
const colWidths = type => {
  if(type==='columns_3')      return [33,34,33];
  if(type==='columns_2_6040') return [60,40];
  if(type==='columns_2_4060') return [40,60];
  if(type==='columns_2_7030') return [70,30];
  if(type==='columns_2_3070') return [30,70];
  return [50,50];
};
const eColoane = t => String(t||'').startsWith('columns_');
// Ce se poate pune într-o coloană (restul nu are sens la o treime de email: meniul, logo-ul, alte coloane). Produsele (din 3 dec
// 2026) stau acolo câte unul pe rând, cât coloana (ProduseEmail::html cu lățimea coloanei).
// „Cod HTML” (11 dec 2026) merge și el într-o coloană.
const IN_COLOANA = ['header','text','image','button','divider','spacer','quote','coupon','coupon_unic','video','products','html'];
/** Ce se poate adăuga într-o coloană pe acest email: „Cod unic” doar cu codul automatizării, „Produse” doar cu catalogul. */
const inColoanaAici = () => IN_COLOANA.filter(x => (x !== 'coupon_unic' || !!D.codUnic) && (x !== 'products' || !!D.cuCatalog));
const SCRIS_PE_PANZA = ['header','text','quote'];

function categoriiImplicite() {
  const cat = (D.categorii || []).slice(0, 4).map(c => ({label:c.name, url:c.url, category_id:c.id}));
  return cat.length ? cat : [{label:'Magazin', url:'/magazin', category_id:0}, {label:'Oferte', url:'/', category_id:0}];
}

/** Data de peste `zile` zile, la 23:59, în forma câmpului datetime-local („2026-12-10T23:59”). */
function dataPeste(zile) {
  const d = new Date(Date.now() + zile * 86400000);
  const z = n => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${z(d.getMonth()+1)}-${z(d.getDate())}T23:59`;
}

function blockDefault(type) {
  const d = {
    logo:      {type:'logo', image_url:'', width:180, align:'center', link_url:'/', background:'#ffffff', text_color:C.principala, font_size:26, padding_top:20, padding_bottom:16},
    menu:      {type:'menu', items:categoriiImplicite(), align:'center', background:C.principala, text_color:'#ffffff', font_size:14, padding_top:8, padding_bottom:8},
    products:  {type:'products', mod:'auto', sursa:'vandute', zile:30, categorie_id:0, numar:3, pe_rand:3, produse:[], title:'Recomandate pentru tine',
                title_color:C.inchisa, background:C.fundal_deschis, card_background:'#ffffff', text_color:C.text, price_color:C.inchisa,
                button_color:C.principala, button_text_color:'#ffffff', button_label:D.etichetaButonProdus || 'Vezi', show_price:1, show_button:1,
                padding_top:18, padding_bottom:12, padding_left:8, padding_right:8},
    coupon:    {type:'coupon', code:(D.cupoane && D.cupoane[0]) || 'COD10', content:'Folosește codul în coș și primești reducerea:', note:'',
                align:'center', background:'#ffffff', text_color:C.text, font_size:24, border_color:C.principala, code_background:C.fundal_deschis,
                code_color:C.inchisa, padding_top:18, padding_bottom:18},
    // Codul unic al abonatului, făcut de pasul „Cod unic de reducere” al automatizării (D.codUnic, doar unde blocul e în paletă).
    coupon_unic: {type:'coupon', unic:1, code:COD_UNIC, content:(D.codUnic && D.codUnic.text) || '', note:(D.codUnic && D.codUnic.nota) || '',
                align:'center', background:'#ffffff', text_color:C.text, font_size:24, border_color:C.principala, code_background:C.fundal_deschis,
                code_color:C.inchisa, padding_top:18, padding_bottom:18},
    // Numărătoarea inversă (NumaratoareEmail: un GIF făcut de site la deschiderea emailului). Într-o automatizare cu cod unic
    // pornește cu expirarea codului fiecărui abonat; altfel cu o dată peste 7 zile, la 23:59.
    numaratoare: {type:'numaratoare', mod: D.numaratoareCod ? 'cod' : 'data', sfarsit: dataPeste(7), content:'Oferta se încheie în:',
                text_final:'Oferta s-a încheiat', eticheta_zile:'zile', eticheta_ore:'ore', eticheta_min:'min', eticheta_sec:'sec',
                marime:'mare', align:'center', background:'#ffffff', box_color:C.inchisa, digit_color:'#ffffff', label_color:C.text,
                text_color:C.inchisa, link_url:'', padding_top:20, padding_bottom:20, padding_left:16, padding_right:16},
    // Ultimele articole ale blogului, alese la trimitere (ArticoleEmail); doar cu pluginul blog.
    articole:  {type:'articole', numar:3, categorie_id:0, pe_rand:3, arata_imagine:1, arata_rezumat:1, arata_data:0, title:'Din blog',
                title_color:C.inchisa, background:C.fundal_deschis, card_background:'#ffffff', text_color:C.inchisa, excerpt_color:C.text,
                button_color:C.principala, button_label:'Citește articolul', padding_top:24, padding_bottom:12, padding_left:20, padding_right:20},
    header:    {type:'header',    content:'Titlul tău',            align:'center', font_size:32, font_size_mobile:24, background:'#2d7d5f', text_color:'#ffffff', padding_top:24, padding_bottom:24, padding_left:20, padding_right:20},
    text:      {type:'text',      content:'Scrie textul tău aici...', align:'left', font_size:16, font_size_mobile:14, background:'#ffffff', text_color:'#333333', padding_top:16, padding_bottom:16, padding_left:28, padding_right:28},
    // `outlook`: poza are și lățimea în pixeli, butonul stă într-un tabel (Outlook pe Windows); din 30 nov 2026.
    image:     {type:'image',     image_url:'',                    alt:'',         align:'center', background:'#ffffff', width:100, link_url:'', outlook:1},
    // Clienții de email nu redau video, deci blocul e o copertă pe care se dă
    // clic plus un buton — nu un player.
    video:     {type:'video',     video_url:'', thumbnail_url:'', title:'', provider:'', label:'▶ Vezi videoclipul',
                align:'center', background:'#ffffff', width:100, border_radius:10,
                button_color:'#2d7d5f', text_color:'#ffffff', button_radius:6, title_color:'#1f2937', padding_top:16, padding_bottom:16},
    button:    {type:'button',    label:'Apasă aici',              url:'',         align:'center', background:'#ffffff', button_color:'#2d7d5f', text_color:'#ffffff', border_radius:6, padding_top:12, padding_bottom:20, outlook:1},
    quote:     {type:'quote',     content:'Scrie citatul tău...',  author:'',      align:'left',   background:'#f0fdf4', text_color:'#166534', border_color:'#2d7d5f', font_size:16, padding_top:14, padding_bottom:14, padding_left:20, padding_right:24},
    // Codul lipit (de obicei un email făcut de un asistent AI); pe pânză într-un cadru izolat, curățat de server la salvare.
    html:      {type:'html',      cod:'', background:'', padding_top:0, padding_bottom:0},
    social:    {type:'social',    links:[{platform:'facebook',url:''},{platform:'instagram',url:''}], align:'center', background:'#ffffff', icon_size:32, padding_top:12, padding_bottom:12},
    divider:   {type:'divider',   background:'#ffffff',            color:'#e5e7eb', width:80, thickness:1, padding_top:8, padding_bottom:8},
    spacer:    {type:'spacer',    height:24,                       background:'#ffffff'},
    columns_2:      {type:'columns_2',      background:'#ffffff', gap:16, columns:[[],[]]},
    columns_2_6040: {type:'columns_2_6040', background:'#ffffff', gap:16, columns:[[],[]]},
    columns_2_4060: {type:'columns_2_4060', background:'#ffffff', gap:16, columns:[[],[]]},
    columns_2_7030: {type:'columns_2_7030', background:'#ffffff', gap:16, columns:[[],[]]},
    columns_2_3070: {type:'columns_2_3070', background:'#ffffff', gap:16, columns:[[],[]]},
    columns_3:      {type:'columns_3',      background:'#ffffff', gap:12, columns:[[],[],[]]},
  };
  return JSON.parse(JSON.stringify(d[type] || {type}));
}

/**
 * Blocul pus INTR-O COLOANA pornește fără fundal propriu, ca să se vadă
 * culoarea coloanei. Cu alb implicit, fiecare casetă acoperea culoarea aleasă
 * și coloana părea că n-are niciun fundal.
 *
 * Titlul (Header) are textul alb, ales pentru fundalul lui verde: fără fundal,
 * pe coloana albă, textul alb nu se vedea deloc (nici pe pânză, nici în emailul
 * trimis). În coloană pornește deci cu textul închis, ca blocul Text.
 * Marginile pornesc de la zero: coloana are deja 10 px de jur împrejur.
 */
function subBlockDefault(type) {
  const d = blockDefault(type);
  if ('background' in d) { d.background = ''; }
  if (d.type === 'header') { d.text_color = '#1f2937'; d.font_size = 24; d.font_size_mobile = 20; }
  // Produsele într-o coloană stau câte unul pe rând (ProduseEmail::html): două, nu trei unul sub altul.
  if (d.type === 'products') { d.numar = 2; d.pe_rand = 1; d.title = ''; }
  ['padding_top','padding_bottom','padding_left','padding_right'].forEach(k => { if (k in d) d[k] = 0; });
  return d;
}

/* ═══════════════════════════════════════════════════════════
   AJUTOARE: aceleași reguli ca NewsletterService (PHP)
═══════════════════════════════════════════════════════════ */
// htmlspecialchars(…, ENT_QUOTES)
const esc  = v => String(v??'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');
const attr = esc;
const num  = (v, d) => { const n = parseInt(v, 10); return Number.isFinite(n) ? n : d; };
const fontSize = (v, implicit) => { let n = num(v, 0); if (n <= 0) n = implicit; return Math.max(10, Math.min(96, n)); };
const hex = (v, implicit) => /^#[0-9a-fA-F]{3,8}$/.test(String(v||'').trim()) ? String(v).trim() : implicit;
const aliniere = (v, implicit) => ['left','center','right'].includes(v) ? v : (implicit || 'center');
/** O adresă de link care nu poate rula cod: fără schemă, sau http(s), mailto, tel (NewsletterService::adresaLinkSigura). */
function linkSigur(adresa) {
  const c = String(adresa||'').replace(/[\x00-\x20\x7f]+/g, '').toLowerCase();
  const m = c.match(/^([a-z][a-z0-9+.\-]*):/);
  return !m || ['http','https','mailto','tel'].includes(m[1]);
}
/** NewsletterService::allowRichTags: din textul scăpat, doar etichetele editorului redevin etichete. */
function allowRichTags(s) {
  s = s.replace(/&lt;(\/?(b|i|u|s|strike|del|strong|em))&gt;/gi, '<$1>');
  s = s.replace(/&lt;a\s+href=&quot;((?:[^&<>]|&amp;)*)&quot;&gt;/gi, (m, h) => '<a href="' + (linkSigur(h.replace(/&amp;/g,'&')) ? h : '#') + '">');
  s = s.replace(/&lt;\/a&gt;/gi, '</a>');
  s = s.replace(/&lt;span style=&quot;color:\s*(#[0-9a-fA-F]{3,8})\s*;?&quot;&gt;/g, '<span style="color:$1">');
  s = s.replace(/&lt;\/span&gt;/gi, '</span>');
  return s;
}
const nl2br = s => s.replace(/\r\n|\n|\r/g, '<br>');
const bogat = v => allowRichTags(nl2br(esc(v)));
function fundal(b, implicit) {
  const c = ('background' in b) ? String(b.background ?? '') : (implicit ?? '#ffffff');
  return c.trim() === '' ? '' : 'background:' + esc(c) + ';';
}
function ebFontStack(key) {
  const m = {arial:"Arial, Helvetica, sans-serif",helvetica:"Helvetica, Arial, sans-serif",verdana:"Verdana, Geneva, sans-serif",tahoma:"Tahoma, Geneva, sans-serif",trebuchet:"'Trebuchet MS', Helvetica, sans-serif",georgia:"Georgia, 'Times New Roman', serif",times:"'Times New Roman', Times, serif",palatino:"'Palatino Linotype', 'Book Antiqua', Palatino, serif",courier:"'Courier New', Courier, monospace",lucida:"'Lucida Sans Unicode', 'Lucida Grande', sans-serif"};
  return m[String(key||'').toLowerCase()] || '';
}
function adresaMedia(u) { return String(u||'').trim(); }
// Pozele de exemplu ale șabloanelor (NewsletterSabloane::POZE_EXEMPLU): pe pânză au eticheta „Imagine de exemplu”.
const POZE_EXEMPLU = '/assets/img/newsletter/exemplu-';
function estePozaExemplu(u) {
  let cale = String(u||'').trim();
  try { cale = new URL(cale, window.location.origin).pathname; } catch (e) { return false; }
  return cale.startsWith(POZE_EXEMPLU) && cale.endsWith('.png');
}
const LUNI = ['ianuarie','februarie','martie','aprilie','mai','iunie','iulie','august','septembrie','octombrie','noiembrie','decembrie'];
function dataRo(d) { const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(d||'')); return m && +m[2] >= 1 && +m[2] <= 12 ? `${+m[3]} ${LUNI[+m[2]-1]} ${m[1]}` : ''; }
const lei = s => s.toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.') + ' lei';

/* ═══════════════════════════════════════════════════════════
   ISTORICUL (Anulează / Refă)
═══════════════════════════════════════════════════════════ */
function snap()        { return JSON.parse(JSON.stringify(blocks)); }
function pushHistory() { history.push(snap()); if(history.length>80)history.shift(); future=[]; }
let _lastHistoryPush = 0;
function pushHistoryRar() { const now = Date.now(); if(now - _lastHistoryPush > 800) { pushHistory(); } _lastHistoryPush = now; }

function selValid() {
  if (!sel || sel.subsol) return;
  if (!blocks[sel.i]) { sel = null; return; }
  if (sel.ci !== undefined) {
    const col = (blocks[sel.i].columns || [])[sel.ci] || [];
    if (!col[sel.cbi]) sel = {i: sel.i};
  }
}
function undo() {
  if(!history.length) return;
  inchideEditarea(false);
  future.push(snap());
  blocks = history.pop();
  selValid();
  render(); sync(); markDirty();
}
function redo() {
  if(!future.length) return;
  inchideEditarea(false);
  history.push(snap());
  blocks = future.pop();
  selValid();
  render(); sync(); markDirty();
}

/* ═══════════════════════════════════════════════════════════
   MIȘCAREA PE PÂNZĂ (FLIP): un bloc mutat alunecă la locul nou și vecinii după el, un bloc nou sau duplicat apare
   (se mărește puțin și se luminează scurt), unul șters se stinge și se strânge. Doar pe pânză, după ce datele și pânza sunt
   deja cele noi: blocurile, istoricul, salvarea și emailul nu știu nimic de ea. Cu „mișcare redusă” în sistem, nimic.
═══════════════════════════════════════════════════════════ */
const EB_MISCARE_MS = 220;
const EB_MISCARE_EASE = 'cubic-bezier(.2,.8,.2,1)';
function faraMiscare() {
  try { return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches); } catch (e) { return true; }
}
/** Elementele de pe pânză, cu blocul (obiectul) fiecăruia: blocurile emailului și blocurile din coloane. */
function elementePanza() {
  const canvas = document.getElementById('eb-canvas');
  const lista = [];
  if (!canvas) return lista;
  canvas.querySelectorAll(':scope > [data-block-index]').forEach(el => {
    const b = blocks[+el.dataset.blockIndex];
    if (b) lista.push({el, b, sub: false});
  });
  canvas.querySelectorAll('[data-sub]').forEach(el => {
    const b = caleBloc(el.dataset.sub);
    if (b) lista.push({el, b, sub: true});
  });
  return lista;
}
/** Înainte de o schimbare: unde e fiecare bloc acum (ca dreptunghi pe ecran). */
function flipInainte() {
  if (faraMiscare() || previewMode !== 'edit' || typeof Element.prototype.animate !== 'function') return null;
  const canvas = document.getElementById('eb-canvas');
  if (!canvas) return null;
  const pozitii = new Map();
  elementePanza().forEach(({el, b}) => pozitii.set(b, {r: el.getBoundingClientRect(), el}));
  return {pozitii, canvas};
}
/**
 * După schimbare și după render(): fiecare bloc care s-a mutat pornește din locul vechi și alunecă la cel nou; `nou`
 * (obiectul blocului adăugat sau duplicat) apare; `sters` (obiectul blocului scos) se stinge din locul lui vechi.
 */
function flipDupa(stare, optiuni) {
  if (!stare) return;
  const {nou, sters} = optiuni || {};
  const {pozitii, canvas} = stare;
  const dupa = elementePanza();
  const parintiMutati = new Set();
  dupa.filter(x => !x.sub).forEach(({el, b}) => {
    const vechi = pozitii.get(b);
    if (!vechi || b === nou) return;
    const r = el.getBoundingClientRect();
    const dx = vechi.r.left - r.left, dy = vechi.r.top - r.top;
    if (Math.abs(dx) < 1 && Math.abs(dy) < 1) return;
    parintiMutati.add(el);
    el.animate([{transform: `translate(${dx}px, ${dy}px)`}, {transform: 'none'}], {duration: EB_MISCARE_MS, easing: EB_MISCARE_EASE});
  });
  dupa.filter(x => x.sub).forEach(({el, b}) => {
    const vechi = pozitii.get(b);
    if (!vechi || b === nou) return;
    if (parintiMutati.has(el.closest('[data-block-index]'))) return; // se mută cu blocul lui
    const r = el.getBoundingClientRect();
    const dx = vechi.r.left - r.left, dy = vechi.r.top - r.top;
    if (Math.abs(dx) < 1 && Math.abs(dy) < 1) return;
    el.animate([{transform: `translate(${dx}px, ${dy}px)`}, {transform: 'none'}], {duration: EB_MISCARE_MS, easing: EB_MISCARE_EASE});
  });
  if (nou) {
    const x = dupa.find(d => d.b === nou);
    if (x) {
      x.el.animate([{opacity: 0, transform: 'scale(.96)'}, {opacity: 1, transform: 'none'}], {duration: EB_MISCARE_MS, easing: EB_MISCARE_EASE});
      // Luminarea scurtă: un strat peste bloc, fără clicuri, scos la final (nu ajunge în blocuri, nici în email).
      const lumina = document.createElement('span');
      lumina.className = 'eb-lumina';
      lumina.setAttribute('aria-hidden', 'true');
      x.el.appendChild(lumina);
      lumina.animate([{opacity: 1}, {opacity: 0}], {duration: 700, easing: 'ease-out'}).finished.catch(() => {}).then(() => lumina.remove());
    }
  }
  if (sters && pozitii.has(sters)) {
    // Blocul șters nu mai e în date: o copie a lui, doar desen, se stinge și se strânge în locul vechi.
    const {r, el} = pozitii.get(sters);
    const c = canvas.getBoundingClientRect();
    const fantoma = el.cloneNode(true);
    fantoma.className = 'eb-fantoma';
    [fantoma, ...fantoma.querySelectorAll('*')].forEach(n => {
      ['data-block-index', 'data-sub', 'data-edit', 'data-unelte', 'data-act', 'id', 'tabindex', 'contenteditable', 'role', 'aria-label', 'aria-current'].forEach(a => n.removeAttribute(a));
    });
    fantoma.setAttribute('aria-hidden', 'true');
    fantoma.inert = true;
    fantoma.style.cssText = `position:absolute;left:${r.left - c.left - canvas.clientLeft}px;top:${r.top - c.top - canvas.clientTop + canvas.scrollTop}px;width:${r.width}px;height:${r.height}px;`
      + 'margin:0;pointer-events:none;z-index:9;overflow:hidden;transform-origin:50% 0;';
    canvas.appendChild(fantoma);
    fantoma.animate([{opacity: 1, transform: 'scaleY(1)'}, {opacity: 0, transform: 'scaleY(.6)'}], {duration: EB_MISCARE_MS, easing: EB_MISCARE_EASE, fill: 'forwards'})
      .finished.catch(() => {}).then(() => fantoma.remove());
  }
}

/* ═══════════════════════════════════════════════════════════
   OPERAȚIILE PE BLOCURI
═══════════════════════════════════════════════════════════ */
function blocAles() {
  if (!sel || sel.subsol || !blocks[sel.i]) return null;
  if (sel.ci !== undefined) return ((blocks[sel.i].columns || [])[sel.ci] || [])[sel.cbi] || null;
  return blocks[sel.i];
}
function addBlock(type, index) {
  const miscare = flipInainte();
  pushHistory();
  const b = blockDefault(type);
  const idx = (index === undefined || index < 0 || index > blocks.length) ? blocks.length : index;
  blocks.splice(idx, 0, b);
  sel = {i: idx};
  tab = 'continut';
  render(); sync(); markDirty();
  flipDupa(miscare, {nou: b});
  focusBloc();
}
function addInColoana(i, ci, type, imagine) {
  const b = blocks[i];
  if (!b || !eColoane(b.type) || !IN_COLOANA.includes(type)) return;
  const miscare = flipInainte();
  pushHistory();
  const cnt = colWidths(b.type).length;
  // Aceleași obiecte în coloane noi (istoricul are deja copia lor): blocurile de lângă rămân aceleași pentru mișcare.
  const cols = (b.columns || []).map(c => Array.isArray(c) ? [...c] : []);
  while (cols.length < cnt) cols.push([]);
  const nou = subBlockDefault(type);
  if (imagine) nou.image_url = imagine;
  cols[ci] = [...(cols[ci] || []), nou];
  b.columns = cols;
  sel = {i, ci, cbi: cols[ci].length - 1};
  tab = 'continut';
  render(); sync(); markDirty();
  flipDupa(miscare, {nou});
}
function removeSel() {
  if (!sel || sel.subsol) return;
  inchideEditarea(false);
  const miscare = flipInainte();
  pushHistory();
  let sters;
  if (sel.ci !== undefined) {
    const col = blocks[sel.i].columns[sel.ci];
    [sters] = col.splice(sel.cbi, 1);
    sel = {i: sel.i};
  } else {
    [sters] = blocks.splice(sel.i, 1);
    sel = blocks.length ? {i: Math.min(sel.i, blocks.length - 1)} : null;
  }
  render(); sync(); markDirty();
  flipDupa(miscare, {sters});
  focusBloc();
}
function duplicateSel() {
  if (!sel || sel.subsol) return;
  inchideEditarea(false);
  const miscare = flipInainte();
  pushHistory();
  let copie;
  if (sel.ci !== undefined) {
    const col = blocks[sel.i].columns[sel.ci];
    copie = JSON.parse(JSON.stringify(col[sel.cbi]));
    col.splice(sel.cbi + 1, 0, copie);
    sel = {i: sel.i, ci: sel.ci, cbi: sel.cbi + 1};
  } else {
    copie = JSON.parse(JSON.stringify(blocks[sel.i]));
    blocks.splice(sel.i + 1, 0, copie);
    sel = {i: sel.i + 1};
  }
  render(); sync(); markDirty();
  flipDupa(miscare, {nou: copie});
  focusBloc();
}
function moveSel(delta) {
  if (!sel || sel.subsol) return;
  inchideEditarea(false);
  const lista = sel.ci !== undefined ? blocks[sel.i].columns[sel.ci] : blocks;
  const de = sel.ci !== undefined ? sel.cbi : sel.i;
  const la = de + delta;
  if (la < 0 || la >= lista.length) return;
  const miscare = flipInainte();
  pushHistory();
  [lista[de], lista[la]] = [lista[la], lista[de]];
  if (sel.ci !== undefined) sel = {i: sel.i, ci: sel.ci, cbi: la}; else sel = {i: la};
  render(); sync(); markDirty();
  flipDupa(miscare);
  focusBloc();
}
function moveBlock(from, to) {
  if (from === to || from + 1 === to) return;
  const miscare = flipInainte();
  pushHistory();
  const [b] = blocks.splice(from, 1);
  const adj = to > from ? to - 1 : to;
  blocks.splice(adj, 0, b);
  sel = {i: adj};
  render(); sync(); markDirty();
  flipDupa(miscare);
}
/** Schimbă blocul ales (sau un bloc dat). `deLaPanou`: panoul nu se redesenează (câmpul păstrează cursorul). */
function updateBlock(props, deLaPanou) {
  const b = blocAles();
  if (!b) return;
  // O schimbare din panou câștigă: scrisul de pe pânză se oprește fără să-și mai scrie textul peste ea.
  if (editare) { editare = null; ascundeBaraText(); }
  pushHistoryRar();
  Object.assign(b, props);
  renderCanvas();
  if (!deLaPanou) renderProps();
  sync(); markDirty();
}

/* ═══════════════════════════════════════════════════════════
   SINCRONIZAREA, „MODIFICAT”, SALVAREA AUTOMATĂ
═══════════════════════════════════════════════════════════ */
function sync() {
  const inp = document.getElementById('eb-blocks-input');
  if(inp) inp.value = JSON.stringify(blocks);
  const undoBtn = document.getElementById('btn-undo');
  const redoBtn = document.getElementById('btn-redo');
  if(undoBtn) undoBtn.disabled = !history.length;
  if(redoBtn) redoBtn.disabled = !future.length;
}
function stareSalvare(stare, text) {
  const el = document.getElementById('eb-stare-salvare');
  if (!el) return;
  el.dataset.stare = stare;
  el.firstElementChild.textContent = text;
  el.title = text;
}
let temporizatorSalvare = null;
function markDirty() {
  dirty = true;
  document.getElementById('eb-dirty-dot')?.classList.add('visible');
  stareSalvare('nesalvat', D.salvareAutomata ? 'Modificări nesalvate (se salvează singur)' : 'Modificări nesalvate');
  if (D.salvareAutomata) {
    clearTimeout(temporizatorSalvare);
    temporizatorSalvare = setTimeout(() => salveazaAjax(true), 4000);
  }
}
function clearDirty() {
  dirty = false;
  document.getElementById('eb-dirty-dot')?.classList.remove('visible');
  const ora = new Date().toLocaleTimeString('ro-RO', {hour:'2-digit', minute:'2-digit'});
  stareSalvare('salvat', 'Salvat la ' + ora);
}
let salvareInCurs = null;
/** Salvarea prin fetch (aceeași rută ca formularul, cu ajax=1): ciorna newsletterului și șabloanele de newsletter. */
async function salveazaAjax(automat) {
  if (!D.poateModifica || (D.tip !== 'campaign' && D.tip !== 'template')) return false;
  if (salvareInCurs) return salvareInCurs;
  if (automat && editare) { clearTimeout(temporizatorSalvare); temporizatorSalvare = setTimeout(() => salveazaAjax(true), 3000); return false; }
  clearTimeout(temporizatorSalvare);
  sync();
  const formular = document.getElementById('eb-form');
  if (!formular) return false;
  const date = new URLSearchParams(new FormData(formular));
  date.set('ajax', '1');
  stareSalvare('salveaza', 'Se salvează…');
  const versiune = JSON.stringify(blocks);
  salvareInCurs = (async () => {
    try {
      const r = await fetch('/admin/emails/builder', {method:'POST', body:date, credentials:'same-origin', headers:{'Accept':'application/json'}});
      const d = await r.json().catch(() => null);
      if (r.ok && d && d.ok) {
        if (D.tip === 'template' && d.id && Number(d.id) !== Number(D.id)) {
          D.id = Number(d.id);
          const idIn = document.getElementById('eb-id-input'); if (idIn) idIn.value = String(d.id);
          try { window.history.replaceState(null, '', '/admin/emails/builder?type=template&id=' + d.id); } catch (e) {}
        }
        if (D.tip === 'template') D.salvareAutomata = D.poateModifica;
        if (JSON.stringify(blocks) === versiune) clearDirty(); else markDirty();
        return true;
      }
      stareSalvare('eroare', (d && d.message) || 'Nu s-a putut salva. Încearcă din nou.');
      // Un refuz cu motiv (de exemplu codul care poate rula, din blocul „Cod HTML”) se vede întreg, nu doar în bara de sus.
      if (d && d.message) arataToast(d.message, false);
    } catch (e) {
      stareSalvare('eroare', 'Nu s-a putut salva (conexiunea). Încearcă din nou.');
    } finally {
      salvareInCurs = null;
    }
    return false;
  })();
  return salvareInCurs;
}

/* ═══════════════════════════════════════════════════════════
   DESENUL BLOCURILOR (același HTML ca NewsletterService::renderBlock)
═══════════════════════════════════════════════════════════ */
function stilCadru(b) {
  const pl = Math.max(0, num(b.padding_left, 0)), pr = Math.max(0, num(b.padding_right, 0));
  const pt = Math.max(0, num(b.padding_top, 0)),  pb = Math.max(0, num(b.padding_bottom, 0));
  return {
    hPad: (pl || pr) ? `padding-left:${pl}px;padding-right:${pr}px;` : '',
    vPad: `padding-top:${pt}px;padding-bottom:${pb}px;`,
    pl, pr,
    font: ebFontStack(b.font_family) ? 'font-family:' + ebFontStack(b.font_family) + ';' : '',
    bgImg: String(b.bg_image||'').trim() !== '' ? `background-image:url('${esc(adresaMedia(b.bg_image))}');background-size:${['cover','contain','auto'].includes(b.bg_size)?b.bg_size:'cover'};background-repeat:no-repeat;background-position:center;` : '',
    contur: stilContur(b),
  };
}
/** Conturul și colțurile rotunjite (NewsletterService::stilContur): gol fără ele; la coloane, pe fiecare coloană. */
function stilContur(b) {
  let st = '';
  const g = Math.min(10, num(b.contur_latime, 0));
  if (g > 0) st += `border:${g}px ${['dashed','dotted'].includes(b.contur_stil) ? b.contur_stil : 'solid'} ${esc(hex(b.contur_culoare, '#d1d5db'))};`;
  const r = Math.min(40, num(b.colturi, 0));
  if (r > 0) st += `border-radius:${r}px;overflow:hidden;`;
  return st;
}
const ed = (cale) => ` data-edit="${cale}"`;

/**
 * Un bloc, ca în email. `cale` = „i” sau „i.ci.cbi” (pentru scrisul pe pânză); `latime` = lățimea cadrului (680 sau a coloanei);
 * `culoareColoana` = culoarea textului coloanei (o moștenește blocul „Cod HTML” din ea).
 */
function blockHtml(b, cale, inColoana, latime, culoareColoana) {
  const s = stilCadru(b);
  const t = String(b.type || 'text');
  switch (t) {
    case 'header': {
      const size = fontSize(b.font_size, 34);
      return `<div class="nl-text-desktop" style="display:block;text-align:${esc(b.align||'center')};${fundal(b,'#1a7a5e')}${s.bgImg}${s.hPad}${s.vPad}${s.contur}${s.font}color:${esc(b.text_color||'#ffffff')};font-size:${size}px;font-weight:700;"${ed(cale)}>${bogat(b.content ?? '')}</div>`;
    }
    case 'text': {
      const size = fontSize(b.font_size, 15);
      return `<div class="nl-text-desktop" style="display:block;text-align:${esc(b.align||'left')};${fundal(b)}${s.bgImg}${s.hPad}${s.vPad}${s.contur}${s.font}color:${esc(b.text_color||'#1f2937')};font-size:${size}px;line-height:1.6;"${ed(cale)}>${bogat(b.content ?? '')}</div>`;
    }
    case 'image': {
      const url = adresaMedia(b.image_url);
      if (!url) return `<div class="eb-bloc-gol">Imagine: trage o poză aici sau alege-o din dreapta</div>`;
      const w = Math.min(100, Math.max(10, num(b.width, 100)));
      const latOutlook = num(b.outlook, 0) ? ` width="${Math.max(1, Math.floor(Math.max(0, (latime || 680) - s.pl - s.pr) * w / 100))}"` : '';
      const exemplu = estePozaExemplu(url) ? `<span class="eb-exemplu" aria-hidden="true">Imagine de exemplu · înlocuiește-o</span>` : '';
      return `<div style="${s.vPad}${s.hPad}text-align:${esc(b.align||'center')};${fundal(b)}${s.bgImg}${s.contur}">${exemplu}<img src="${attr(url)}" alt="${attr(b.alt||'')}"${latOutlook} style="width:${w}%;max-width:100%;height:auto;border-radius:${Math.max(0,num(b.border_radius,0))}px;border:none;display:inline-block;vertical-align:top;"></div>`;
    }
    case 'button': {
      const fs = fontSize(b.font_size, 16);
      const pv = Math.min(40, Math.max(2, num(b.btn_pad_v, 11))), ph = Math.min(80, Math.max(4, num(b.btn_pad_h, 22)));
      if (num(b.outlook, 0)) {
        // Butonul „outlook”: același buton, într-un tabel (ca NewsletterService::renderBlock).
        const cb = esc(hex(b.button_color, '#2d7d5f')), r = Math.max(0, num(b.border_radius ?? b.radius, 6));
        return `<div style="${s.vPad}${s.hPad}${fundal(b)}${s.bgImg}${s.contur}"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td align="${esc(aliniere(b.align))}">`
          + `<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;"><tr><td bgcolor="${cb}" style="background:${cb};border-radius:${r}px;mso-padding-alt:${pv}px ${ph}px;">`
          + `<a href="#" onclick="return false" style="display:inline-block;background:${cb};color:${esc(hex(b.text_color, '#ffffff'))};padding:${pv}px ${ph}px;border-radius:${r}px;text-decoration:none;font-weight:700;font-size:${fs}px;${s.font}">${esc(b.label ?? 'Buton')}</a>`
          + `</td></tr></table></td></tr></table></div>`;
      }
      return `<div style="text-align:${esc(b.align||'center')};${s.vPad}${s.hPad}${fundal(b)}${s.bgImg}${s.contur}"><a href="#" onclick="return false" style="display:inline-block;background:${esc(b.button_color||'#2d7d5f')};color:${esc(b.text_color||'#ffffff')};padding:${pv}px ${ph}px;border-radius:${Math.max(0,num(b.border_radius ?? b.radius,6))}px;text-decoration:none;font-weight:700;font-size:${fs}px;">${esc(b.label ?? 'Buton')}</a></div>`;
    }
    case 'divider':
      return `<div style="${fundal(b)}${s.bgImg}${s.hPad}${s.vPad}${s.contur}"><hr style="border:none;border-top:${Math.max(1,num(b.thickness,1))}px solid ${esc(b.color||b.line_color||'#dbe2ea')};margin:0 auto;width:${Math.min(100,Math.max(10,num(b.width,80)))}%;"></div>`;
    case 'video': {
      const video = String(b.video_url||'').trim(), cop = adresaMedia(b.thumbnail_url);
      if (!video && !cop) return `<div class="eb-bloc-gol">Video: lipește în dreapta un link TikTok, YouTube sau Vimeo</div>`;
      const w = Math.min(100, Math.max(20, num(b.width, 100)));
      const titlu = String(b.title||'').trim();
      let h = '';
      if (cop) h += `<a href="#" onclick="return false" style="text-decoration:none;border:none;"><img src="${attr(cop)}" alt="${attr(titlu || 'Deschide videoclipul')}" style="width:${w}%;max-width:100%;height:auto;border:none;border-radius:${Math.max(0,num(b.border_radius,10))}px;display:inline-block;vertical-align:top;"></a>`;
      if (titlu) h += `<div style="margin-top:10px;${s.font}font-size:15px;font-weight:600;color:${esc(b.title_color||'#1f2937')};">${esc(titlu)}</div>`;
      if (video) h += `<div style="margin-top:${cop||titlu?12:0}px;"><a href="#" onclick="return false" style="display:inline-block;background:${esc(b.button_color||'#2d7d5f')};color:${esc(b.text_color||'#ffffff')};padding:11px 22px;border-radius:${Math.max(0,num(b.button_radius,6))}px;text-decoration:none;font-weight:700;font-size:15px;${s.font}">${esc(String(b.label||'').trim() !== '' ? b.label : '▶ Vezi videoclipul')}</a></div>`;
      return `<div style="text-align:${esc(b.align||'center')};${fundal(b)}${s.bgImg}${s.hPad}${s.vPad}${s.contur}">${h}</div>`;
    }
    case 'quote': {
      const qc = esc(b.text_color||'#166534');
      const autor = String(b.author||'').trim();
      return `<div style="background:${esc(b.background ?? '#f0fdf4')};${s.bgImg}${s.contur}border-left:4px solid ${esc(b.border_color||'#2d7d5f')};${s.vPad}padding-left:${s.pl>0?s.pl:16}px;padding-right:${s.pr}px;${s.font}text-align:${esc(b.align||'left')};"><div style="color:${qc};font-style:italic;font-size:${fontSize(b.font_size,16)}px;line-height:1.6;">&bdquo;<span${ed(cale)}>${bogat(b.content ?? '')}</span>&rdquo;</div>${autor ? `<div style="font-size:12px;color:${qc};opacity:.7;margin-top:5px;">— ${esc(autor)}</div>` : ''}</div>`;
    }
    case 'social': {
      const size = Math.max(20, Math.min(80, num(b.icon_size, 32)));
      const culori = {facebook:'#1877f2',instagram:'#e1306c',twitter:'#000000',linkedin:'#0a66c2',youtube:'#ff0000',tiktok:'#010101',pinterest:'#e60023'};
      const icoane = (b.links||[]).map(l => { const p = culori[String(l.platform||'').toLowerCase()] ? String(l.platform).toLowerCase() : 'facebook';
        return `<a href="#" onclick="return false" style="display:inline-block;width:${size}px;height:${size}px;background:${culori[p]};border-radius:50%;margin:0 4px;text-decoration:none;"><img src="/assets/img/social/${p}.png" alt="${esc(p.charAt(0).toUpperCase()+p.slice(1))}" width="${size}" height="${size}" style="display:block;width:${size}px;height:${size}px;border:0;border-radius:50%;"></a>`; }).join('');
      return `<div style="background:${esc(b.background ?? '#ffffff')};${s.bgImg}${s.hPad}${s.vPad}${s.contur}text-align:${esc(b.align||'center')};">${icoane || '<span class="eb-col-gol" style="display:inline-block">Niciun link social</span>'}</div>`;
    }
    case 'logo': {
      const poza = adresaMedia(String(b.image_url||'').trim() || (D.logo && D.logo.url) || '');
      const w = Math.min(600, Math.max(40, num(b.width, 160)));
      const alt = String(b.alt||'').trim() || (D.logo && D.logo.alt) || '';
      const interior = poza
        ? `<img src="${attr(poza)}" alt="${attr(alt)}" width="${w}" style="width:${w}px;max-width:100%;height:auto;border:none;display:inline-block;vertical-align:top;">`
        : `<span style="display:inline-block;${s.font}color:${esc(hex(b.text_color,'#1f2937'))};font-size:${fontSize(b.font_size,24)}px;font-weight:700;letter-spacing:.06em;line-height:1.2;">${esc((D.logo && D.logo.alt) || '')}</span>`;
      return `<div style="${fundal(b)}${s.bgImg}${s.hPad}${s.vPad}${s.contur}text-align:${esc(aliniere(b.align))};"><a href="#" onclick="return false" style="text-decoration:none;border:none;">${interior}</a></div>`;
    }
    case 'menu': {
      const culoare = esc(hex(b.text_color, '#1f2937'));
      const fs = fontSize(b.font_size, 14);
      const linkuri = (b.items||[]).filter(it => String(it.label||'').trim() !== '').map(it =>
        `<a href="#" onclick="return false" style="display:inline-block;padding:6px 12px;${s.font}color:${culoare};font-size:${fs}px;font-weight:600;line-height:1.4;text-decoration:none;">${esc(String(it.label).trim())}</a>`).join('');
      if (!linkuri) return `<div class="eb-bloc-gol">Meniu: adaugă în dreapta categoriile sau linkurile</div>`;
      return `<div style="${fundal(b)}${s.bgImg}${s.hPad}${s.vPad}${s.contur}text-align:${esc(aliniere(b.align))};">${linkuri}</div>`;
    }
    case 'coupon': {
      const cod = String(b.code||'').trim();
      if (!cod) return `<div class="eb-bloc-gol">Cod reducere: scrie codul în dreapta</div>`;
      const ct = esc(hex(b.text_color, '#1f2937'));
      const text = String(b.content||'').trim(), nota = String(b.note||'').trim();
      return `<div style="${fundal(b)}${s.bgImg}${s.hPad}${s.vPad}${s.contur}${s.font}text-align:${esc(aliniere(b.align))};">`
        + (text ? `<div style="color:${ct};font-size:15px;line-height:1.5;margin-bottom:10px;">${bogat(text)}</div>` : '')
        + `<div style="display:inline-block;border:2px dashed ${esc(hex(b.border_color,'#2d7d5f'))};border-radius:8px;padding:12px 22px;background:${esc(hex(b.code_background,'#f0fdf4'))};color:${esc(hex(b.code_color,'#14532d'))};font-size:${fontSize(b.font_size,24)}px;font-weight:700;letter-spacing:.12em;font-family:'Courier New',Courier,monospace;">${esc(cod)}</div>`
        + (nota ? `<div style="color:${ct};font-size:13px;line-height:1.5;margin-top:10px;">${esc(nota)}</div>` : '')
        + `</div>`;
    }
    case 'products': return produseHtml(b, latime);
    case 'articole': return articoleHtml(b);
    case 'numaratoare': return numaratoareHtml(b, s);
    case 'html': return htmlBlocHtml(b, s, latime, inColoana ? (culoareColoana || '#1f2937') : '');
    case 'spacer':
      return `<div style="height:${Math.max(4, num(b.height,24))}px;${s.hPad}${fundal(b)}${s.bgImg}${s.contur}"></div>`;
    default:
      if (eColoane(t)) return coloaneHtml(b, cale);
      return `<div class="eb-bloc-gol">[${esc(t)}]</div>`;
  }
}

/**
 * Secțiunea cu coloane, ca în email (coloane „spongioase” de cel mult 600 px împreună). Cu „Păstrează coloanele și pe telefon”
 * (`pastreaza_mobil`), un rând de tabel adevărat; conturul și colțurile stau pe fiecare coloană, cu 5 px în jur (ca serverul).
 */
function coloaneHtml(b, cale) {
  const s = stilCadru(b);
  const widths = colWidths(b.type);
  const cols = b.columns || [];
  const colBg = fundal(b);
  const colText = esc(b.text_color || '#1f2937');
  const contur = s.contur;
  const grosime = Math.max(0, Math.min(10, num(b.contur_latime, 0)));
  const pastreaza = !!b.pastreaza_mobil && String(b.pastreaza_mobil) !== '0';
  const celule = widths.map((w, ci) => {
    const maxW = Math.max(120, Math.round(600 * w / 100));
    const copii = (cols[ci] || []).map((sb, cbi) => {
      const c = cale + '.' + ci + '.' + cbi;
      const esteSel = sel && sel.ci === ci && sel.cbi === cbi && sel.i === +cale;
      return `<div class="eb-sub${esteSel ? ' is-sel' : ''}" data-sub="${c}" tabindex="0" role="listitem" aria-label="${attr(etichetaBloc(sb))} în coloana ${ci+1}">`
        + (esteSel ? uneltele(etichetaBloc(sb), true) : '')
        + blockHtml(sb, c, true, maxW - 20 - (contur ? 10 + 2 * grosime : 0), b.text_color || '#1f2937') + `</div>`;
    }).join('');
    const interior = `<div style="${colBg}color:${colText};padding:10px;line-height:1.55;${contur}">${copii || '<span class="eb-col-gol">Trage aici un bloc</span>'}</div>`;
    if (pastreaza) {
      return `<td class="eb-col-cell" data-col-i="${cale}" data-col-ci="${ci}" width="${w}%" valign="top" style="width:${w}%;vertical-align:top;font-size:14px;text-align:left;${contur ? 'padding:5px;' : ''}">${interior}</td>`;
    }
    return `<div class="nl-col-div eb-col-cell" data-col-i="${cale}" data-col-ci="${ci}" style="display:inline-block;vertical-align:top;width:100%;max-width:${maxW}px;font-size:14px;text-align:left;${contur ? 'box-sizing:border-box;padding:5px;' : ''}">`
      + interior + `</div>`;
  }).join('');
  if (pastreaza) {
    return `<div style="${s.vPad}${s.hPad}background:${esc(b.background ?? b.block_background ?? '#ffffff')};${s.bgImg}">`
      + `<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;table-layout:fixed;"><tr>${celule}</tr></table></div>`;
  }
  return `<div style="${s.vPad}${s.hPad}background:${esc(b.background ?? b.block_background ?? '#ffffff')};${s.bgImg}font-size:0;text-align:center;">${celule}</div>`;
}

/* ── Blocul „Cod HTML” (11 dec 2026): pe pânză NU intră în pagina adminului. Codul e citit cu DOMParser (un document inert: nimic
   nu rulează, nicio poză nu se cere), curățat ca HtmlEmailSigur (aceleași liste) și pus într-un cadru izolat: sandbox fără
   allow-scripts (doar allow-same-origin, ca pagina să-i poată măsura înălțimea), srcdoc, fără clicuri (pointer-events:none, clicul
   alege blocul). Stilurile lipite rămân în cadru (acolo nu ating restul paginii); @media se judecă la lățimea emailului pe calculator
   (680 px), ca în emailul randat de server. În email, serverul pune stilurile pe elemente. ── */
// Aceleași liste ca HtmlEmailSigur::ETICHETE / FARA_CONTINUT / ATRIBUTE (verificat de tools/dev/test-newsletter.php, Q).
const HTML_ETICHETE = ['table','thead','tbody','tfoot','tr','td','th','caption','colgroup','col','div','p','span','h1','h2','h3','h4','h5','h6','ul','ol','li','dl','dt','dd','a','img','br','hr','strong','b','em','i','u','s','strike','del','ins','sup','sub','small','big','mark','center','font','blockquote','pre','code','abbr','cite','q','wbr','address','section','article','header','footer','main','nav','aside','figure','figcaption','style'];
const HTML_FARA = ['script','noscript','template','iframe','frame','frameset','object','embed','applet','param','portal','svg','math','form','input','button','select','option','optgroup','textarea','datalist','output','meta','link','base','title','head','audio','video','source','track','canvas','xml','dialog'];
const HTML_ATRIBUTE = ['style','class','id','align','valign','title','dir','lang','width','height','bgcolor','border','role','cellpadding','cellspacing','colspan','rowspan','nowrap','color','face','size','alt','src','href','target','rel','name','start','type','scope','hspace','vspace','background','aria-label','aria-hidden'];
const HTML_LATIME_EMAIL = 680;
const htmlInaltimi = new Map();   // codul (și lățimea) → înălțimea măsurată: cadrul nou pornește direct cu ea
let temporizatorHtml = null;
const pozaHtmlSigura = v => { const f = String(v||'').replace(/[\x00-\x20\x7f]+/g, ''); return /^(https?:\/\/|\/\/|\/)[^\s"'<>]*$/i.test(f) || /^\{\{[a-z0-9_]+\}\}$/i.test(f); };
function decodeazaCss(v) {
  return String(v).replace(/\\(?:([0-9a-fA-F]{1,6})\s?|([\s\S]))/g, (m, h, c) => {
    if (h) { const n = parseInt(h, 16); return n > 0 && n <= 0x10FFFF && (n < 0xD800 || n > 0xDFFF) ? String.fromCodePoint(n) : ''; }
    return c || '';
  });
}
/** HtmlEmailSigur::echilibrat: ghilimelele închise pe același rând, ( ) și [ ] în perechi, fără „\\” la sfârșit, fără „/*” în afara unui șir. */
function cssEchilibrat(s) {
  s = String(s);
  const deschise = [];
  for (let i = 0; i < s.length; i++) {
    const c = s[i];
    if (c === '\\') { if (++i >= s.length) return false; continue; }
    if (c === '"' || c === "'") {
      for (i++; i < s.length && s[i] !== c; i++) {
        if (s[i] === '\n' || s[i] === '\r' || s[i] === '\f' || (s[i] === '\\' && ++i >= s.length)) return false;
      }
      if (i >= s.length) return false;
      continue;
    }
    if (c === '/' && s[i + 1] === '*') return false;
    if (c === '(' || c === '[') deschise.push(c);
    else if (c === ')' || c === ']') { if (deschise.pop() !== (c === ')' ? '(' : '[')) return false; }
  }
  return deschise.length === 0;
}
/** HtmlEmailSigur::PROPRIETATI_POZITIE / mutaPesteEmail: nimic din blocul lipit nu se mută peste restul emailului (subsolul cu dezabonarea). */
const HTML_POZITIE = ['z-index','transform','translate','rotate','scale','inset','inset-block','inset-inline','inset-block-start','inset-block-end','inset-inline-start','inset-inline-end','top','right','bottom','left'];
function mutaPesteEmail(prop, val) {
  const baza = prop.replace(/^-(?:webkit|moz|ms|o)-/, '');
  const dec = decodeazaCss(String(val)).toLowerCase().replace(/\s+/g, ' ').trim();
  if (baza === 'position') return !['static', 'relative'].includes(dec);
  if (HTML_POZITIE.includes(baza)) return true;
  return baza.startsWith('margin') && /(^|[\s(,])-\s*[\d.]/.test(dec);
}
/** HtmlEmailSigur::declaratieSigura */
function declaratieHtmlSigura(prop, val) {
  if (mutaPesteEmail(prop, val)) return false;
  if (!/^(-?[a-z][a-z0-9-]*|--[A-Za-z0-9_-]+)$/.test(prop) || !String(val).trim()) return false;
  if (['behavior','-moz-binding','-ms-behavior','binding'].includes(prop) || /[<{};]/.test(val) || !cssEchilibrat(val)) return false;
  const dec = decodeazaCss(val).toLowerCase(), compact = dec.replace(/[\x00-\x20\x7f]+/g, '');
  if (['expression(','javascript:','vbscript:','@import','image-set(','-moz-element(','element('].some(r => compact.includes(r))) return false;
  if (compact.includes('url(')) {
    const urls = [...dec.matchAll(/url\(\s*(?:"([^"]*)"|'([^']*)'|([^)"']*))\s*\)/gi)];
    if (urls.length !== compact.split('url(').length - 1) return false;
    if (!urls.every(u => /^(https?:\/\/|\/\/|\/(?!\/))/i.test(String((u[1]||'') + (u[2]||'') + (u[3]||'')).replace(/[\x00-\x20\x7f]+/g, '')))) return false;
  }
  return true;
}
/** Declarațiile unui text de stil: [proprietatea, valoarea, !important]. */
function declaratiiCss(text) {
  const rez = [];
  let bucata = '', sir = '', par = 0;
  const pune = () => {
    const k = bucata.indexOf(':');
    if (k > 0) {
      let prop = bucata.slice(0, k).trim(); if (!prop.startsWith('--')) prop = prop.toLowerCase();
      let val = bucata.slice(k + 1).trim(), imp = false;
      const m = /\s*!\s*important\s*$/i.exec(val);
      if (m) { imp = true; val = val.slice(0, val.length - m[0].length).trim(); }
      if (prop && val) rez.push([prop, val, imp]);
    }
    bucata = '';
  };
  for (let i = 0; i < text.length; i++) {
    const c = text[i];
    if (sir) { bucata += c; if (c === '\\') { bucata += text[++i] || ''; } else if (c === sir) sir = ''; continue; }
    if (c === '"' || c === "'") { sir = c; bucata += c; continue; }
    if (c === '(') par++; else if (c === ')' && par > 0) par--;
    if (c === ';' && par === 0) { pune(); continue; }
    bucata += c;
  }
  pune();
  return rez;
}
const scrieCss = decl => decl.map(([p, v, imp]) => p + ':' + v + (imp ? ' !important' : '')).join(';');
function stilHtmlSigur(text) {
  const toate = declaratiiCss(String(text).replace(/\/\*[\s\S]*?\*\//g, ' '));
  const bune = toate.filter(([p, v]) => declaratieHtmlSigura(p, v));
  return bune.length === toate.length && !/\/\*|</.test(text) ? String(text).trim() : scrieCss(bune);
}
/** Valorile atributelor, ca HtmlEmailSigur::atributBun. */
function atributHtmlBun(nume, v, tag) {
  const t = String(v).trim();
  switch (nume) {
    case 'href': return tag === 'a' && t !== '' && linkSigur(t);
    case 'src': return tag === 'img' && pozaHtmlSigura(t);
    case 'background': return ['table','td','th','tr','body'].includes(tag) && pozaHtmlSigura(t);
    case 'target': return t === '_blank';
    case 'rel': return /^[a-z ]{1,60}$/i.test(t);
    case 'width': case 'height': return /^\d{1,4}(\.\d{1,2})?(%|px)?$/i.test(t);
    case 'border': case 'cellpadding': case 'cellspacing': case 'colspan': case 'rowspan': case 'hspace': case 'vspace': case 'start': return /^\d{1,4}$/.test(t);
    case 'size': return /^[+-]?\d{1,2}$/.test(t);
    case 'bgcolor': case 'color': return /^(#[0-9a-f]{3,8}|[a-z]{3,20})$/i.test(t);
    case 'align': return ['left','center','right','justify','top','middle','bottom'].includes(t.toLowerCase());
    case 'valign': return ['top','middle','bottom','baseline'].includes(t.toLowerCase());
    case 'class': return /^[A-Za-z0-9 _-]{0,300}$/.test(v);
    case 'id': case 'name': return /^[A-Za-z][A-Za-z0-9_.:-]{0,100}$/.test(t);
    case 'role': return /^[a-z]{1,30}$/.test(t);
    case 'aria-hidden': return t === 'true' || t === 'false';
    case 'dir': return ['ltr','rtl','auto'].includes(t.toLowerCase());
    case 'nowrap': return true;
    case 'type': case 'scope': case 'lang': return /^[A-Za-z0-9 _-]{0,40}$/.test(t);
    default: return String(v).length <= 500;
  }
}
function curataAtributeHtml(el, tag) {
  [...el.attributes].forEach(a => {
    const nume = a.name.toLowerCase(), v = a.value;
    const compact = v.replace(/[\x00-\x20\x7f]+/g, '').toLowerCase();
    if (nume.startsWith('on') || !HTML_ATRIBUTE.includes(nume) || compact.includes('javascript:') || compact.includes('vbscript:') || v.includes('<')) { el.removeAttribute(a.name); return; }
    if (nume === 'style') { const c = stilHtmlSigur(v); if (!c) el.removeAttribute(a.name); else if (c !== v) el.setAttribute('style', c); return; }
    if (!atributHtmlBun(nume, v, tag)) el.removeAttribute(a.name);
  });
}
function curataNodHtml(parinte) {
  [...parinte.childNodes].forEach(n => {
    if (n.nodeType === 8 || n.nodeType === 7 || n.nodeType === 4 || n.nodeType === 10) { n.remove(); return; }
    if (n.nodeType !== 1) return;
    const tag = n.localName.toLowerCase();
    if (HTML_FARA.includes(tag) || tag === 'style' || tag.includes(':')) { n.remove(); return; }
    curataNodHtml(n);
    if (!HTML_ETICHETE.includes(tag)) { n.replaceWith(...n.childNodes); return; }
    curataAtributeHtml(n, tag);
    if (tag === 'img' && !n.hasAttribute('src')) n.remove();
  });
}
/** @media pe calculator: se aplică la lățimea emailului (680 px)? Doar condițiile de lățime; orice altă condiție nu. */
function mediaPeCalculator(prelude) {
  return String(prelude).split(',').some(q => {
    q = q.trim().toLowerCase();
    if (!q) return false;
    let nu = false;
    if (q.startsWith('not ')) { nu = true; q = q.slice(4); }
    let ok = true;
    q.split(/\s+and\s+/).forEach(p => {
      const t = p.trim().replace(/^only\s+/, '');
      if (t === 'screen' || t === 'all') return;
      const m = /^\(\s*(min|max)-(?:device-)?width\s*:\s*([\d.]+)\s*(px|em|rem)?\s*\)$/.exec(t);
      if (!m) { ok = false; return; }
      const px = parseFloat(m[2]) * (m[3] === 'em' || m[3] === 'rem' ? 16 : 1);
      if (m[1] === 'min' ? HTML_LATIME_EMAIL < px : HTML_LATIME_EMAIL > px) ok = false;
    });
    return nu ? !ok : ok;
  });
}
/** CSS-ul lipit, pentru cadrul de pe pânză: fără ce e nesigur, fără @import; @media judecat la 680 px. */
function cssHtmlPanza(css) {
  const s = String(css).replace(/\/\*[\s\S]*?\*\//g, ' ').replace(/<!--|-->/g, ' ').replace(/</g, ' ');
  let i = 0;
  const n = s.length;
  const panaLa = capete => {
    const start = i; let par = 0;
    for (; i < n; i++) {
      const c = s[i];
      if (c === '\\') { i++; continue; }
      if (c === '"' || c === "'") { const q = c; for (i++; i < n && s[i] !== q && s[i] !== '\n'; i++) { if (s[i] === '\\') i++; } continue; }
      if (c === '(' || c === '[') par++; else if ((c === ')' || c === ']') && par > 0) par--; else if (par === 0 && capete.includes(c)) break;
    }
    return s.slice(start, Math.min(i, n));
  };
  const bloc = () => {
    const start = i; let ad = 1;
    for (; i < n; i++) {
      const c = s[i];
      if (c === '\\') { i++; continue; }
      if (c === '"' || c === "'") { const q = c; for (i++; i < n && s[i] !== q && s[i] !== '\n'; i++) { if (s[i] === '\\') i++; } continue; }
      if (c === '{') ad++; else if (c === '}' && --ad === 0) { const t = s.slice(start, i); i++; return t; }
    }
    return s.slice(start);
  };
  const reguli = adancime => {
    let out = '';
    while (i < n) {
      while (i < n && /\s/.test(s[i])) i++;
      if (i >= n) break;
      if (s[i] === '}') { i++; if (adancime > 0) return out; continue; }
      const at = /^@(-?[a-zA-Z][a-zA-Z0-9-]*)/.exec(s.slice(i, i + 64));
      if (at) {
        i += at[0].length;
        const nume = at[1].toLowerCase(), prelude = panaLa('{;').trim();
        if (i >= n) break;
        if (s[i] === ';') { i++; continue; }
        i++;
        if ((nume === 'media' || nume === 'supports') && adancime < 4) {
          const interior = reguli(adancime + 1);
          if (!/^[a-zA-Z0-9\s(),:.\-/%]*$/.test(prelude) || !cssEchilibrat(prelude)) continue;
          if (nume === 'media') { if (mediaPeCalculator(prelude)) out += interior; }
          else out += '@supports ' + prelude + '{' + interior + '}';
        } else {
          const corp = bloc();
          if (nume === 'font-face') out += '@font-face{' + scrieCss(declaratiiCss(corp).filter(([p, v]) => declaratieHtmlSigura(p, v))) + '}';
          else if ((nume === 'keyframes' || nume === '-webkit-keyframes') && !/expression\(|javascript:|url\(/i.test(decodeazaCss(corp))) out += '@' + nume + ' ' + prelude + '{' + corp + '}';
        }
        continue;
      }
      const sel = panaLa('{;}');
      if (i >= n) break;
      if (s[i] === '}') continue;
      i++;
      if (s[i - 1] === ';') continue;
      const decl = declaratiiCss(bloc()).filter(([p, v]) => declaratieHtmlSigura(p, v));
      if (decl.length && sel.trim() && cssEchilibrat(sel.trim().replace(/\s+/g, ' '))) out += sel.trim() + '{' + scrieCss(decl) + '}';
    }
    return out;
  };
  return reguli(0);
}
/** Documentul cadrului de pe pânză pentru codul lipit (curățat; null dacă nu rămâne nimic de arătat). */
function documentHtmlPanza(cod, culoareColoana) {
  const doc = new DOMParser().parseFromString(String(cod).slice(0, 300000), 'text/html');
  // Ca serverul: fără stilurile din etichetele care pleacă cu tot conținutul (<noscript>, <svg>, <select>…; <head> rămâne).
  const fara = HTML_FARA.filter(t => t !== 'head').join(',');
  const css = [...doc.querySelectorAll('style')].filter(st => st.namespaceURI === 'http://www.w3.org/1999/xhtml' && !st.parentElement.closest(fara))
    .map(st => st.textContent).join('\n');
  curataNodHtml(doc.body);
  const corp = doc.body;
  [...corp.attributes].forEach(a => { if (!['style','class','id','dir','lang','bgcolor'].includes(a.name.toLowerCase())) corp.removeAttribute(a.name); });
  curataAtributeHtml(corp, 'body');
  if (!corp.children.length && !corp.textContent.trim()) return null;
  // Ce moștenește blocul în email: corpul emailului (Arial, #1f2937, 16 px) sau coloana (14 px, rândul 1,55, culoarea ei).
  const mostenit = 'body{font-family:Arial,sans-serif;color:' + (culoareColoana ? esc(hex(culoareColoana, '#1f2937')) + ';font-size:14px;line-height:1.55' : '#1f2937') + ';}';
  const atribute = [...corp.attributes].map(a => ` ${a.name}="${attr(a.value)}"`).join('');
  return `<!doctype html><html><head><meta charset="utf-8"><style>html,body{margin:0;padding:0;}${mostenit}</style><style>${cssHtmlPanza(css)}</style></head><body${atribute}>${corp.innerHTML}</body></html>`;
}
function htmlBlocHtml(b, s, latime, culoareColoana) {
  const cod = String(b.cod || '');
  if (!cod.trim()) return `<div class="eb-bloc-gol">Cod HTML: lipește în dreapta codul (un email întreg sau o bucată, de exemplu făcut de un asistent AI)</div>`;
  const doc = documentHtmlPanza(cod, culoareColoana);
  if (doc === null) return `<div class="eb-bloc-gol">Cod HTML: din codul lipit nu rămâne nimic de arătat în email (scripturile, formularele și cadrele se scot)</div>`;
  const cheie = (latime || HTML_LATIME_EMAIL) + '|' + (culoareColoana || '') + '|' + cod;
  const h = htmlInaltimi.get(cheie) || 60;
  return `<div style="${fundal(b, '')}${s.bgImg}${s.hPad}${s.vPad}${s.contur}"><iframe class="eb-html-cadru" sandbox="allow-same-origin" srcdoc="${attr(doc)}" data-html-cheie="${attr(cheie)}" title="Blocul Cod HTML (fără scripturi)" tabindex="-1" aria-hidden="true" scrolling="no" style="display:block;width:100%;height:${h}px;border:0;pointer-events:none;background:transparent;"></iframe></div>`;
}
/** Înălțimea cadrului = a documentului din el (măsurată după încărcare, cu poze cu tot, și încă o dată puțin mai târziu). */
function legaCadruHtml(cadru) {
  const cheie = cadru.dataset.htmlCheie;
  const masoara = () => {
    try {
      const d = cadru.contentDocument;
      if (!d || !d.documentElement || !d.body || !cadru.isConnected) return;
      const el = d.documentElement, st = d.defaultView.getComputedStyle(el);
      const h = el.getBoundingClientRect().height + (parseFloat(st.marginTop) || 0) + (parseFloat(st.marginBottom) || 0);
      if (h > 0) {
        if (htmlInaltimi.size > 50) htmlInaltimi.clear(); // cheia ține tot codul: fără curățare, fiecare pauză în scris rămânea în memorie
        htmlInaltimi.set(cheie, h);
        if (Math.abs(h - cadru.getBoundingClientRect().height) > 0.01) cadru.style.height = h + 'px';
      }
    } catch (e) { /* cadrul s-a dus între timp */ }
  };
  cadru.addEventListener('load', () => { masoara(); setTimeout(masoara, 300); setTimeout(masoara, 1200); });
}

/* ── Produsele: cele alese au copia lor; cele automate se cer serverului (aceeași alegere ca la trimitere) ── */
const produseCache = {};
function cheieProduse(b) { return ['auto', b.sursa||'vandute', num(b.zile,30), num(b.categorie_id,0), num(b.numar,3)].join('|'); }
function produseBloc(b) {
  if ((b.mod || 'manual') !== 'auto') return Array.isArray(b.produse) ? b.produse : [];
  const k = cheieProduse(b);
  if (produseCache[k] === undefined) {
    produseCache[k] = null;
    const q = new URLSearchParams({mod:'auto', sursa:b.sursa||'vandute', zile:String(num(b.zile,30)), categorie_id:String(num(b.categorie_id,0)), numar:String(num(b.numar,3))});
    fetch('/admin/emails/builder/produse?' + q.toString(), {credentials:'same-origin', headers:{'Accept':'application/json'}})
      .then(r => r.json()).then(d => { produseCache[k] = (d && Array.isArray(d.items)) ? d.items : []; renderCanvas(); })
      .catch(() => { produseCache[k] = []; renderCanvas(); });
  }
  return produseCache[k];
}
function pozaBuna(u) { u = String(u||'').trim(); return u !== '' && !/\.svgz?(\?|$)/i.test(u); }
/**
 * Cardurile produselor, ca ProduseEmail::html. `latime` = lățimea cadrului: emailul (680) sau o coloană (sub 600: câte unul pe
 * rând, cât coloana; două doar de la 400 px).
 */
function produseHtml(b, latime) {
  // „Produsele din coș” în afara unui email „Coș abandonat” (un bloc salvat cu ea): la trimitere nu are coș, deci nu arată exemplul.
  if ((b.mod||'manual') === 'auto' && b.sursa === 'cos' && !D.produseCos) return `<div class="eb-bloc-gol">„Produsele din coș” merge doar în emailul unei automatizări „Coș abandonat”: aici blocul nu apare${(b.fara_comanda||'ascunde') === 'vandute' ? ' (are cele mai vândute)' : ''}.</div>`;
  const lista = produseBloc(b);
  if (lista === null) return `<div class="eb-bloc-gol">Se aleg produsele…</div>`;
  if (!lista.length) return `<div class="eb-bloc-gol">${(b.mod||'manual') === 'auto' ? 'Nu găsesc acum produse pentru alegerea automată (în email blocul nu apare până nu sunt).' : 'Produse: caută și alege produsele în dreapta'}</div>`;
  const s = stilCadru(b);
  let pe = [1,2,3].includes(num(b.pe_rand,3)) ? num(b.pe_rand,3) : 3;
  let maxW = pe === 1 ? 320 : Math.floor(600 / pe);
  if ((latime || 680) < 600) {
    const lat = Math.max(120, latime - s.pl - s.pr);
    pe = lat >= 400 ? Math.min(pe, 2) : 1;
    maxW = pe === 1 ? Math.min(320, lat) : Math.floor(lat / pe);
  }
  const card = hex(b.card_background,'#ffffff'), ct = hex(b.text_color,'#1f2937'), cp = hex(b.price_color,'#1f2937');
  const cb = hex(b.button_color,'#2d7d5f'), cbt = hex(b.button_text_color,'#ffffff');
  // Eticheta implicită a butonului (ProduseEmail::html) vine de la server, doar cu catalogul pe site.
  const et = String(b.button_label||'').trim() || D.etichetaButonProdus || 'Vezi';
  const cuPret = num(b.show_price,1) === 1 && D.cuMagazin, cuButon = num(b.show_button,1) === 1;
  const celule = lista.map(p => {
    const poza = pozaBuna(p.image_url) ? p.image_url : '';
    let h = '';
    if (poza) h += `<a href="#" onclick="return false" style="text-decoration:none;border:none;"><img src="${attr(poza)}" alt="${attr(p.name)}" width="${maxW-36}" style="display:block;width:100%;max-width:${maxW-36}px;height:auto;border:0;margin:0 auto;border-radius:6px;"></a>`;
    h += `<div style="font-size:14px;font-weight:700;line-height:1.35;color:${ct};margin-top:${poza?8:0}px;">${esc(p.name)}</div>`;
    // Cantitatea din coș (sursa „Produsele din coș”), de la 2 bucăți, ca ProduseEmail::html.
    if (num(p.cantitate,0) > 1) h += `<div style="font-size:13px;line-height:1.35;color:#6b7280;margin-top:2px;">× ${num(p.cantitate,0)}</div>`;
    const pret = Number(p.price||0), vechi = p.old_price == null ? null : Number(p.old_price);
    if (cuPret && pret > 0) h += `<div style="font-size:14px;font-weight:700;color:${cp};margin-top:4px;">${vechi !== null && vechi > pret ? `<s style="color:#9ca3af;font-weight:400;">${esc(lei(vechi))}</s> ` : ''}${esc(lei(pret))}</div>`;
    if (cuButon && p.url) h += `<div style="margin-top:10px;"><a href="#" onclick="return false" style="display:inline-block;background:${cb};color:${cbt};padding:9px 16px;border-radius:6px;text-decoration:none;font-weight:700;font-size:13px;">${esc(et)}</a></div>`;
    return `<div class="nl-prod" style="display:inline-block;vertical-align:top;width:100%;max-width:${maxW}px;font-size:14px;text-align:center;"><div style="padding:8px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:separate;background:${card};border-radius:8px;"><tr><td style="padding:10px;text-align:center;font-family:Arial,Helvetica,sans-serif;">${h}</td></tr></table></div></div>`;
  }).join('');
  const titlu = String(b.title||'').trim();
  // „Produsele din ultima comandă”: pe pânză produsele unei comenzi de exemplu, cu o notă sub titlu (doar pe pânză: nu e în
  // email, unde fiecare client le vede pe ale lui).
  // La fel „Produsele din coș”: pe pânză un coș abandonat de exemplu.
  const nota = (b.mod||'manual') !== 'auto' ? '' : ({ultima_comanda:'Pentru fiecare client: produsele din ultima lui comandă', cos:'Pentru fiecare client: produsele din coșul lui'})[b.sursa] || '';
  return `<div style="${fundal(b)}${s.hPad}${s.vPad}${s.contur}text-align:center;">`
    + (titlu ? `<div style="${s.font}font-size:18px;font-weight:700;line-height:1.3;color:${esc(hex(b.title_color,'#1f2937'))};padding:4px 12px 6px;">${esc(titlu)}</div>` : '')
    + (nota ? `<div class="eb-pe-client"><span>${esc(nota)}</span></div>` : '')
    + `<div style="font-size:0;text-align:center;">${celule}</div></div>`;
}

/* ── Articolele blogului: alese din cele mai noi articole publicate (D.articole), ca ArticoleEmail la trimitere ── */
function articoleBloc(b) {
  const numar = Math.max(1, Math.min(6, num(b.numar, 3))), cat = num(b.categorie_id, 0);
  // Un articol spre care emailul are deja un link nu se repetă (ca la trimitere, ArticoleEmail::sluguriDinText): o adresă
  // /blog/<slug> relativă sau cu gazda site-ului; un link spre blogul altui site nu contează.
  const gazda = g => String(g || '').toLowerCase().replace(/:\d+$/, '').replace(/^www\./, '');
  const gazdaSite = gazda(window.location.host);
  const fara = new Set();
  const json = JSON.stringify(blocks);
  for (const m of json.matchAll(/(?:(?:https?:)?\/\/([^\/\s"'<>\\]+)|(?<![A-Za-z0-9._~%:\/\-]))\/blog\/([^\/?#"'\s<>&)\\]+)/gi)) {
    if (m[1] && gazda(m[1]) !== gazdaSite) continue;
    let slug = m[2];
    try { slug = decodeURIComponent(slug); } catch (e) { /* rămâne cum e */ }
    if (slug && slug !== 'categorie' && slug !== 'eticheta') fara.add(slug);
  }
  // Cu o categorie aleasă: cele mai noi din ea (primite separat, nu doar din cele mai noi 40 ale blogului).
  const sursa = cat ? ((D.articolePeCategorie || {})['c' + cat] || []) : (D.articole || []);
  return sursa.filter(a => !fara.has(a.slug)).slice(0, numar);
}
/**
 * „Countdown” pe pânză: aceeași așezare ca imaginea din email (NumaratoareEmail: patru căsuțe, „:” între ele, etichetele cu
 * litere mari dedesubt), desenată aici cu HTML, cu timpul rămas acum. În email e un GIF care numără.
 */
const NUMARATOARE_LATIMI = {mic:360, mediu:480, mare:600};
/** „2026-12-24T23:59” ca oră a României (ca serverul), oricare ar fi fusul calculatorului: momentul, în milisecunde. */
function oraRomaniei(text) {
  const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/.exec(String(text || ''));
  if (!m) return NaN;
  const utc = Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]);
  try {
    const p = Object.fromEntries(new Intl.DateTimeFormat('en-US', {timeZone:'Europe/Bucharest', hourCycle:'h23', year:'numeric', month:'2-digit',
      day:'2-digit', hour:'2-digit', minute:'2-digit'}).formatToParts(new Date(utc)).map(x => [x.type, x.value]));
    const local = Date.UTC(+p.year, +p.month - 1, +p.day, +p.hour, +p.minute);
    return utc - (local - utc);
  } catch (e) {
    return new Date(text).getTime();
  }
}
function numaratoareHtml(b, s) {
  const lat = NUMARATOARE_LATIMI[b.marime] || 600, k = lat / 600;
  let sfarsit;
  if (b.mod === 'cod') {
    const d = new Date(Date.now() + 14 * 86400000); d.setHours(23, 59, 59, 0); sfarsit = d.getTime();
  } else {
    sfarsit = oraRomaniei(b.sfarsit);
  }
  if (!Number.isFinite(sfarsit)) return `<div class="eb-bloc-gol">Countdown: alege în dreapta data și ora la care se încheie</div>`;
  const r = Math.max(0, Math.floor((sfarsit - Date.now()) / 1000));
  const gata = r === 0;
  const val = [Math.min(999, Math.floor(r / 86400)), Math.floor(r % 86400 / 3600), Math.floor(r % 3600 / 60), r % 60];
  const et = [b.eticheta_zile || 'zile', b.eticheta_ore || 'ore', b.eticheta_min || 'min', b.eticheta_sec || 'sec'];
  const cutie = esc(hex(b.box_color, '#1f2937')), cifre = esc(hex(b.digit_color, '#ffffff')), etc = esc(hex(b.label_color, '#4b5563'));
  const px = v => (v * k).toFixed(1) + 'px';
  const casute = val.map((n, i) => {
    const text = String(n).padStart(2, '0');
    const casuta = `<div style="display:inline-block;vertical-align:top;width:${px(120)};height:${px(82)};border-radius:${px(12)};background:${cutie};color:${cifre};font:500 ${px(text.length > 2 ? 36 : 50)} 'Trebuchet MS',Arial,sans-serif;line-height:${px(82)};text-align:center;letter-spacing:.02em;">${text}</div>`;
    const doua = i < 3 ? `<div style="display:inline-block;vertical-align:top;width:${px(40)};height:${px(82)};color:${cutie};font:700 ${px(34)} Arial,sans-serif;line-height:${px(78)};text-align:center;">:</div>` : '';
    return casuta + doua;
  }).join('');
  const etichete = gata && String(b.text_final||'').trim()
    ? `<div style="font:700 ${px(15)} 'Trebuchet MS',Arial,sans-serif;letter-spacing:.08em;text-transform:uppercase;color:${etc};text-align:center;padding-top:${px(12)};">${esc(String(b.text_final).trim())}</div>`
    : `<div style="white-space:nowrap;padding-top:${px(13)};">${et.map((t, i) => `<div style="display:inline-block;width:${px(120)};margin-right:${px(i < 3 ? 40 : 0)};font:700 ${px(12)} 'Trebuchet MS',Arial,sans-serif;letter-spacing:.12em;text-transform:uppercase;color:${etc};text-align:center;">${esc(t)}</div>`).join('')}</div>`;
  const text = String(b.content||'').trim();
  return `<div style="${fundal(b)}${s.bgImg}${s.hPad}${s.vPad}${s.contur}${s.font}text-align:${esc(aliniere(b.align))};">`
    + (text ? `<div style="color:${esc(hex(b.text_color,'#1f2937'))};font-size:16px;line-height:1.5;font-weight:600;margin-bottom:12px;">${bogat(text)}</div>` : '')
    + `<div class="eb-numaratoare" style="display:inline-block;width:${lat}px;max-width:100%;height:${px(118)};white-space:nowrap;overflow:hidden;text-align:left;" title="${attr('În email: o imagine care numără (GIF)')}">${casute}${etichete}</div>`
    + `</div>`;
}

function articoleHtml(b) {
  const lista = articoleBloc(b);
  if (!lista.length) return `<div class="eb-bloc-gol">${(D.articole || []).length ? 'Niciun articol publicat în categoria aleasă (în email blocul nu apare până nu sunt).' : 'Blogul nu are încă articole publicate (în email blocul nu apare până nu sunt).'}</div>`;
  const s = stilCadru(b);
  const pe = [1,2,3].includes(num(b.pe_rand, 2)) ? num(b.pe_rand, 2) : 2;
  const card = hex(b.card_background,'#ffffff'), ct = hex(b.text_color,'#1f2937'), cx = hex(b.excerpt_color,'#4b5563'), cl = hex(b.button_color,'#2d7d5f');
  const et = String(b.button_label ?? 'Citește articolul').trim();
  const font = 'font-family:Arial,Helvetica,sans-serif;';
  const cuImg = num(b.arata_imagine,1) === 1, cuRez = num(b.arata_rezumat,1) === 1, cuData = num(b.arata_data,0) === 1;
  const parti = (a, mic) => {
    let h = '';
    const d = cuData ? dataRo(a.date) : '';
    if (d) h += `<div style="${font}font-size:12px;line-height:1.4;color:#6b7280;margin:0 0 6px;">${esc(d)}</div>`;
    h += `<div style="${font}font-size:${mic ? 16 : 18}px;font-weight:700;line-height:1.35;margin:0;"><a href="#" onclick="return false" style="color:${ct};text-decoration:none;">${esc(a.title)}</a></div>`;
    if (cuRez && String(a.excerpt||'').trim()) h += `<div style="${font}font-size:14px;line-height:1.55;color:${cx};margin:8px 0 0;">${esc(String(a.excerpt).trim())}</div>`;
    if (et) h += `<div style="${font}font-size:14px;font-weight:700;line-height:1.4;margin:12px 0 0;"><a href="#" onclick="return false" style="color:${cl};text-decoration:none;">${esc(et)} &rarr;</a></div>`;
    return h;
  };
  const poza = (a, lat, raza) => (cuImg && pozaBuna(a.image_url))
    ? `<a href="#" onclick="return false" style="text-decoration:none;border:none;"><img src="${attr(a.image_url)}" alt="${attr(a.title)}" width="${lat}" style="display:block;width:100%;max-width:${lat}px;height:auto;border:0;border-radius:${raza}px;"></a>` : '';
  let celule = '';
  if (pe === 1) {
    celule = lista.map((a, k) => {
      const img = poza(a, 220, 8);
      return `<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;background:${card};border-radius:10px;${k > 0 ? 'margin-top:12px;' : ''}"><tr><td style="padding:12px;font-size:0;text-align:left;">`
        + (img ? `<div class="nl-col-div" style="display:inline-block;vertical-align:top;width:100%;max-width:236px;"><div style="padding:0 16px 8px 0;">${img}</div></div>` : '')
        + `<div class="nl-col-div" style="display:inline-block;vertical-align:top;width:100%;max-width:${img ? 340 : 576}px;"><div style="padding:2px 4px 4px;text-align:left;">${parti(a, false)}</div></div>`
        + `</td></tr></table>`;
    }).join('');
  } else {
    const maxW = Math.floor(600 / pe);
    celule = lista.map(a => {
      const img = poza(a, maxW - 16, 10);
      return `<div class="nl-col-div" style="display:inline-block;vertical-align:top;width:100%;max-width:${maxW}px;text-align:left;"><div style="padding:8px;">`
        + `<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;background:${card};border-radius:10px;">`
        + (img ? `<tr><td style="padding:0;">${img}</td></tr>` : '')
        + `<tr><td style="padding:14px 16px 16px;text-align:left;">${parti(a, pe === 3)}</td></tr></table></div></div>`;
    }).join('');
  }
  const titlu = String(b.title||'').trim();
  return `<div style="${fundal(b)}${s.bgImg}${s.hPad}${s.vPad}${s.contur}text-align:center;">`
    + (titlu ? `<div style="${s.font}font-size:20px;font-weight:700;line-height:1.3;color:${esc(hex(b.title_color,'#1f2937'))};padding:4px 12px 10px;">${esc(titlu)}</div>` : '')
    + `<div style="font-size:0;text-align:center;">${celule}</div></div>`;
}

/** Eticheta (numele blocului) și uneltele blocului ales: peste bloc, fără să-i schimbe înălțimea. */
function uneltele(nume, inColoana) {
  const lista = inColoana ? blocks[sel.i].columns[sel.ci] : blocks;
  const poz = inColoana ? sel.cbi : sel.i;
  const blocat = !D.poateModifica ? ' disabled' : '';
  // Într-o coloană (loc puțin) uneltele stau sub bloc, scurte, ca să nu acopere textul.
  return `<span class="eb-eticheta">${esc(nume)}</span>`
    + `<span class="eb-unelte${inColoana ? ' eb-unelte--sub' : ''}" data-unelte>`
    + (inColoana ? '' : `<button type="button" class="eb-trage" draggable="true" data-act="trage" aria-label="Trage blocul în altă parte" title="Trage">⠿</button>`)
    + `<button type="button" data-act="sus" aria-label="Mută ${attr(nume)} mai sus" title="Mai sus"${poz===0?' disabled':''}${blocat}>↑</button>`
    + `<button type="button" data-act="jos" aria-label="Mută ${attr(nume)} mai jos" title="Mai jos"${poz===lista.length-1?' disabled':''}${blocat}>↓</button>`
    + `<button type="button" data-act="dup" aria-label="Duplică ${attr(nume)}" title="Duplică"${blocat}>${inColoana ? '⧉' : 'Duplică'}</button>`
    + `<button type="button" data-act="sterge" class="eb-sterge" aria-label="Șterge ${attr(nume)}" title="Șterge"${blocat}>${inColoana ? '✕' : 'Șterge'}</button>`
    + `</span>`;
}

/* ═══════════════════════════════════════════════════════════
   PÂNZA
═══════════════════════════════════════════════════════════ */
function render() { renderCanvas(); renderProps(); }

function renderCanvas() {
  const canvas = document.getElementById('eb-canvas');
  if (!canvas) return;
  if (editare && document.body.contains(editare.el)) return; // cât se scrie, pânza nu se redesenează
  editare = null;
  ascundeBaraText();
  if (!blocks.length) {
    canvas.innerHTML = `<div class="eb-empty-state">Emailul e gol. Adaugă un bloc din stânga (clic sau trage-l aici)`
      + (D.sabloane && Object.keys(D.sabloane).length ? ` sau <button type="button" class="eb-buton-lat" onclick="ebShowStarterModal()">alege un șablon</button>` : '') + `.</div><div class="eb-indicator" id="eb-indicator"></div>`;
  } else {
    canvas.innerHTML = blocks.map((b, i) => {
      const esteSel = sel && !sel.subsol && sel.i === i && sel.ci === undefined;
      const ascuns = [b.hide_desktop?'desktop':'', b.hide_tablet?'tabletă':'', b.hide_mobile?'mobil':''].filter(Boolean);
      return `<div class="eb-bloc${esteSel?' is-sel':''}" data-block-index="${i}" tabindex="0" role="listitem" aria-label="Blocul ${i+1}: ${attr(etichetaBloc(b))}${ascuns.length?' (ascuns pe '+ascuns.join(', ')+')':''}"${esteSel?' aria-current="true"':''}>`
        + (esteSel ? uneltele(etichetaBloc(b) + (ascuns.length ? ' · ascuns pe ' + ascuns.join(', ') : ''), false) : '')
        + blockHtml(b, String(i), false) + `</div>`;
    }).join('') + `<div class="eb-indicator" id="eb-indicator"></div>`;
  }
  canvas.querySelectorAll('iframe.eb-html-cadru').forEach(legaCadruHtml);
  // Scrisul pe pânză: textul blocului ales (titlu, text, citat) devine editabil.
  const ales = blocAles();
  if (ales && D.poateModifica && SCRIS_PE_PANZA.includes(ales.type)) {
    const cale = sel.ci !== undefined ? `${sel.i}.${sel.ci}.${sel.cbi}` : String(sel.i);
    const el = canvas.querySelector(`[data-edit="${cale}"]`);
    if (el) {
      el.setAttribute('contenteditable', 'true');
      el.setAttribute('role', 'textbox');
      el.setAttribute('aria-multiline', 'true');
      el.setAttribute('aria-label', 'Textul blocului ' + eticheta(ales.type) + ' (scrie direct aici)');
      el.setAttribute('spellcheck', 'true');
    }
  }
  const subsol = document.getElementById('eb-subsol');
  if (subsol) {
    if (!subsol.dataset.umplut) { subsol.innerHTML = D.subsol || ''; subsol.dataset.umplut = '1'; }
    subsol.classList.toggle('is-sel', !!(sel && sel.subsol));
  }
  const subiect = document.getElementById('eb-subiect-text');
  if (subiect) {
    const v = document.getElementById('eb-subject-input')?.value || '';
    subiect.textContent = v || 'fără subiect (scrie-l în setările emailului)';
    subiect.classList.toggle('eb-subiect-gol', !v);
  }
}

function focusBloc() {
  requestAnimationFrame(() => {
    if (!sel || sel.subsol) return;
    const canvas = document.getElementById('eb-canvas');
    const el = sel.ci !== undefined ? canvas.querySelector(`[data-sub="${sel.i}.${sel.ci}.${sel.cbi}"]`) : canvas.querySelector(`[data-block-index="${sel.i}"]`);
    if (el && document.activeElement !== el && !el.contains(document.activeElement)) el.focus({preventScroll:false});
    el?.scrollIntoView({block:'nearest'});
  });
}

function selecteaza(nou, focus) {
  const vechi = JSON.stringify(sel);
  if (JSON.stringify(nou) === vechi) return false;
  inchideEditarea(false);
  sel = nou;
  if (nou && !nou.subsol) tab = tab || 'continut';
  render();
  if (focus) focusBloc();
  return true;
}

(function legaPanza() {
  const canvas = document.getElementById('eb-canvas');
  const scroll = document.getElementById('eb-canvas-scroll');
  if (!canvas) return;

  // Alegerea unui bloc: clic. Pe un text, cursorul rămâne unde s-a dat clic (scrisul pe pânză).
  canvas.addEventListener('mousedown', e => {
    if (e.target.closest('[data-unelte]')) return;
    if (e.target.closest('[contenteditable="true"]')) return;
    const sub = e.target.closest('[data-sub]');
    const bloc = e.target.closest('[data-block-index]');
    if (!bloc) return;
    let nou;
    if (sub) { const [i, ci, cbi] = sub.dataset.sub.split('.').map(Number); nou = {i, ci, cbi}; }
    else nou = {i: +bloc.dataset.blockIndex};
    const x = e.clientX, y = e.clientY;
    if (selecteaza(nou, false)) {
      const b = blocAles();
      if (b && SCRIS_PE_PANZA.includes(b.type) && D.poateModifica) {
        e.preventDefault();
        requestAnimationFrame(() => puneCursorul(x, y));
      }
    }
  });
  canvas.addEventListener('click', e => {
    const btn = e.target.closest('[data-act]');
    if (!btn || btn.disabled) return;
    e.preventDefault();
    e.stopPropagation();
    ({sus: () => moveSel(-1), jos: () => moveSel(1), dup: duplicateSel, sterge: removeSel})[btn.dataset.act]?.();
  });
  canvas.addEventListener('keydown', e => {
    if (e.target.closest('[contenteditable="true"]')) return;
    const sub = e.target.closest('[data-sub]');
    const bloc = e.target.closest('[data-block-index]');
    if (!bloc || e.target.closest('button')) return;
    if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      const nou = sub ? (([i, ci, cbi]) => ({i, ci, cbi}))(sub.dataset.sub.split('.').map(Number)) : {i: +bloc.dataset.blockIndex};
      selecteaza(nou, true);
      // Enter pe un bloc de text deja ales: se intră în scris.
      if (!e.repeat && JSON.stringify(nou) === JSON.stringify(sel)) {
        const el = document.querySelector('#eb-canvas [contenteditable="true"]');
        if (el && e.key === 'Enter') { el.focus(); }
      }
    }
    if (e.altKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown') && sel) { e.preventDefault(); moveSel(e.key === 'ArrowUp' ? -1 : 1); }
  });

  // Scrisul pe pânză
  canvas.addEventListener('focusin', e => {
    const el = e.target.closest('[contenteditable="true"]');
    if (!el) return;
    editare = {el, cale: el.dataset.edit};
    arataBaraText(el);
  });
  canvas.addEventListener('focusout', e => {
    const el = e.target.closest('[contenteditable="true"]');
    if (!el) return;
    setTimeout(() => {
      const bara = document.getElementById('eb-bara-text');
      if (document.activeElement && (bara.contains(document.activeElement) || el.contains(document.activeElement))) return;
      if (raportBara) return;
      inchideEditarea(true);
    }, 0);
  });
  canvas.addEventListener('input', e => {
    const el = e.target.closest('[contenteditable="true"]');
    if (!el) return;
    scrieDinPanza(el);
  });
  canvas.addEventListener('keydown', e => {
    const el = e.target.closest('[contenteditable="true"]');
    if (!el) return;
    if (e.key === 'Enter') { e.preventDefault(); document.execCommand('insertLineBreak'); }
    if (e.key === 'Escape') { e.preventDefault(); inchideEditarea(true); focusBloc(); }
    // Tăiat: Ctrl+Shift+X (11 dec 2026), ca în Google Docs / Word pe web; în text devine <s>…</s>.
    if ((e.ctrlKey || e.metaKey) && e.shiftKey && e.key.toLowerCase() === 'x') {
      e.preventDefault();
      document.execCommand('styleWithCSS', false, false);
      document.execCommand('strikeThrough');
      scrieDinPanza(el);
      return;
    }
    if ((e.ctrlKey || e.metaKey) && ['b','i','u'].includes(e.key.toLowerCase())) {
      e.preventDefault();
      document.execCommand({b:'bold', i:'italic', u:'underline'}[e.key.toLowerCase()]);
      scrieDinPanza(el);
    }
  });
  // Lipirea pe pânză: doar text (fără etichetele, stilurile și scripturile paginii de unde vine).
  canvas.addEventListener('paste', e => {
    const el = e.target.closest('[contenteditable="true"]');
    if (!el) return;
    e.preventDefault();
    const text = (e.clipboardData || window.clipboardData).getData('text/plain');
    document.execCommand('insertText', false, text);
  });
  canvas.addEventListener('drop', e => { if (e.target.closest('[contenteditable="true"]') && !(e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) && !dragState) e.preventDefault(); }, true);

  // Tragerea: din paletă (bloc nou), un bloc al emailului (mutarea), o poză din calculator (bloc Imagine nou sau poza blocului).
  const indicator = () => document.getElementById('eb-indicator');
  const tintaDrop = e => {
    const cell = e.target.closest('.eb-col-cell');
    if (cell && dragState && dragState.source === 'palette' && IN_COLOANA.includes(dragState.type)) return {cell};
    const cards = [...canvas.querySelectorAll(':scope > .eb-bloc')];
    let idx = cards.length;
    for (let k = 0; k < cards.length; k++) {
      const r = cards[k].getBoundingClientRect();
      if (e.clientY < r.top + r.height / 2) { idx = k; break; }
    }
    const pe = e.target.closest('[data-block-index]');
    return {idx, pe: pe ? +pe.dataset.blockIndex : -1, cards};
  };
  const curata = () => {
    canvas.querySelectorAll('.col-drag-over').forEach(c => c.classList.remove('col-drag-over'));
    const ind = indicator(); if (ind) ind.style.display = 'none';
    canvas.classList.remove('is-drag-fisier');
  };
  const areFisiere = e => e.dataTransfer && [...(e.dataTransfer.types || [])].includes('Files');
  canvas.addEventListener('dragover', e => {
    if (!dragState && !areFisiere(e)) return;
    if (!D.poateModifica) return;
    e.preventDefault();
    curata();
    if (!dragState) { canvas.classList.add('is-drag-fisier'); e.dataTransfer.dropEffect = 'copy'; }
    const t = tintaDrop(e);
    if (t.cell) { t.cell.classList.add('col-drag-over'); e.dataTransfer.dropEffect = 'copy'; return; }
    const ind = indicator();
    if (ind) {
      const er = canvas.getBoundingClientRect();
      const y = t.idx < t.cards.length ? t.cards[t.idx].getBoundingClientRect().top : (t.cards.length ? t.cards[t.cards.length-1].getBoundingClientRect().bottom : er.top + 4);
      ind.style.top = (y - er.top + canvas.scrollTop) + 'px';
      ind.style.display = 'block';
    }
    if (dragState) e.dataTransfer.dropEffect = dragState.source === 'palette' ? 'copy' : 'move';
  });
  canvas.addEventListener('dragleave', e => { if (!canvas.contains(e.relatedTarget)) curata(); });
  canvas.addEventListener('drop', async e => {
    if (!D.poateModifica) return;
    const t = tintaDrop(e);
    const fisiere = e.dataTransfer && e.dataTransfer.files ? [...e.dataTransfer.files].filter(f => /^image\//.test(f.type)) : [];
    curata();
    if (!dragState && fisiere.length) {
      e.preventDefault();
      const pe = t.pe >= 0 ? blocks[t.pe] : null;
      try {
        stareSalvare('salveaza', 'Se încarcă poza…');
        const imagini = await urcaPoze(fisiere.slice(0, 1));
        if (pe && (pe.type === 'image' || pe.type === 'logo')) { sel = {i: t.pe}; updateBlock({image_url: imagini[0].url}); }
        else { const miscare = flipInainte(); pushHistory(); const b = blockDefault('image'); b.image_url = imagini[0].url; blocks.splice(t.idx, 0, b); sel = {i: t.idx}; render(); sync(); markDirty(); flipDupa(miscare, {nou: b}); }
        if (!dirty) clearDirty();
      } catch (err) { stareSalvare('eroare', err.message); }
      return;
    }
    if (!dragState) return;
    e.preventDefault();
    if (t.cell) {
      addInColoana(+t.cell.dataset.colI, +t.cell.dataset.colCi, dragState.type);
    } else if (dragState.source === 'palette') {
      addBlock(dragState.type, t.idx);
    } else if (dragState.source === 'canvas') {
      moveBlock(dragState.index, t.idx);
    }
    dragState = null;
  });
  canvas.addEventListener('dragstart', e => {
    const h = e.target.closest('[data-act="trage"]');
    if (!h || !sel || sel.ci !== undefined) return;
    dragState = {source:'canvas', index: sel.i};
    e.dataTransfer.effectAllowed = 'move';
    try { e.dataTransfer.setData('text/plain', 'bloc'); } catch (err) {}
  });
  canvas.addEventListener('dragend', () => { dragState = null; curata(); });

  // Clic pe fundalul pânzei: nimic ales (panoul arată setările emailului).
  scroll.addEventListener('mousedown', e => {
    if (e.target === scroll || e.target.id === 'eb-canvas-inner') selecteaza(null, false);
  });
  const subsol = document.getElementById('eb-subsol');
  subsol?.addEventListener('click', e => { e.preventDefault(); selecteaza({subsol:true}, false); });
  subsol?.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); selecteaza({subsol:true}, false); } });
  document.getElementById('eb-subiect-bara')?.addEventListener('click', () => {
    selecteaza(null, false);
    document.getElementById('eb-set-subject')?.focus();
  });
})();

/* ── Scrisul pe pânză: DOM → textul blocului (exact formatul de până acum: text cu \n și etichetele editorului) ── */
function culoareHex(v) {
  v = String(v || '').trim();
  if (/^#[0-9a-f]{3,8}$/i.test(v)) return v.toLowerCase();
  const m = v.match(/^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i);
  if (!m) return '';
  return '#' + [m[1], m[2], m[3]].map(x => Math.max(0, Math.min(255, +x)).toString(16).padStart(2, '0')).join('');
}
function serializeaza(radacina) {
  let out = '';
  const walk = (n) => {
    n.childNodes.forEach(c => {
      if (c.nodeType === 3) { out += c.nodeValue.replace(/ /g, ' '); return; }
      if (c.nodeType !== 1) return;
      const tag = c.tagName.toLowerCase();
      if (tag === 'br') { out += '\n'; return; }
      if (tag === 'div' || tag === 'p') { if (out !== '' && !out.endsWith('\n')) out += '\n'; walk(c); return; }
      let deschide = '', inchide = '';
      if (tag === 'b' || tag === 'strong') { deschide = '<b>'; inchide = '</b>'; }
      else if (tag === 'i' || tag === 'em') { deschide = '<i>'; inchide = '</i>'; }
      else if (tag === 'u') { deschide = '<u>'; inchide = '</u>'; }
      else if (tag === 's' || tag === 'strike' || tag === 'del') { deschide = '<s>'; inchide = '</s>'; }
      else if (tag === 'a') {
        const h = c.getAttribute('href') || '';
        if (h && linkSigur(h) && !/["<>]/.test(h)) { deschide = '<a href="' + h + '">'; inchide = '</a>'; }
      } else if (tag === 'span' || tag === 'font') {
        const col = culoareHex(tag === 'font' ? c.getAttribute('color') : c.style.color);
        if (col) { deschide = '<span style="color:' + col + '">'; inchide = '</span>'; }
        if (c.style && (c.style.fontWeight === 'bold' || +c.style.fontWeight >= 600)) { deschide += '<b>'; inchide = '</b>' + inchide; }
        if (c.style && c.style.fontStyle === 'italic') { deschide += '<i>'; inchide = '</i>' + inchide; }
      }
      out += deschide; walk(c); out += inchide;
    });
  };
  walk(radacina);
  return out.replace(/\n$/, '');
}
function caleBloc(cale) {
  const p = String(cale).split('.').map(Number);
  if (p.length === 3) return ((blocks[p[0]]?.columns || [])[p[1]] || [])[p[2]] || null;
  return blocks[p[0]] || null;
}
function scrieDinPanza(el) {
  const b = caleBloc(el.dataset.edit);
  if (!b) return;
  pushHistoryRar();
  b.content = serializeaza(el);
  sync(); markDirty();
  const ta = document.querySelector('#eb-props-body textarea[data-k="content"]');
  if (ta && document.activeElement !== ta) ta.value = b.content;
  arataBaraText(el);
}
function inchideEditarea(redeseneaza) {
  if (!editare) return;
  const el = editare.el;
  if (document.body.contains(el)) scrieDinPanzaFaraIstoric(el);
  editare = null;
  ascundeBaraText();
  if (redeseneaza) renderCanvas();
}
function scrieDinPanzaFaraIstoric(el) {
  const b = caleBloc(el.dataset.edit);
  if (b) { const v = serializeaza(el); if (v !== b.content) { b.content = v; sync(); markDirty(); } }
}
function puneCursorul(x, y) {
  const el = document.querySelector('#eb-canvas [contenteditable="true"]');
  if (!el) return;
  el.focus({preventScroll:true});
  let r = null;
  if (document.caretRangeFromPoint) r = document.caretRangeFromPoint(x, y);
  else if (document.caretPositionFromPoint) { const p = document.caretPositionFromPoint(x, y); if (p) { r = document.createRange(); r.setStart(p.offsetNode, p.offset); } }
  if (r && el.contains(r.startContainer)) { const s = window.getSelection(); s.removeAllRanges(); s.addRange(r); }
}

/* ── Bara mică de text (B / I / U / S / link / culoare) ── */
let raportBara = false;
let selectieSalvata = null;
function arataBaraText(el) {
  const bara = document.getElementById('eb-bara-text');
  const scroll = document.getElementById('eb-canvas-scroll');
  if (!bara || !scroll) return;
  bara.hidden = false;
  const r = el.getBoundingClientRect(), s = scroll.getBoundingClientRect();
  const sus = r.top - s.top + scroll.scrollTop - bara.offsetHeight - 8;
  bara.style.top = Math.max(scroll.scrollTop + 4, sus < scroll.scrollTop ? r.bottom - s.top + scroll.scrollTop + 8 : sus) + 'px';
  bara.style.left = Math.max(8, r.left - s.left + scroll.scrollLeft) + 'px';
}
function ascundeBaraText() { const bara = document.getElementById('eb-bara-text'); if (bara) bara.hidden = true; }
(function legaBaraText() {
  const bara = document.getElementById('eb-bara-text');
  if (!bara) return;
  const salveazaSelectia = () => { const s = window.getSelection(); selectieSalvata = s && s.rangeCount ? s.getRangeAt(0).cloneRange() : null; };
  // Selecția de pe pânză se ține minte mereu (culoarea se alege într-o fereastră a browserului, care ia focusul).
  document.addEventListener('selectionchange', () => {
    if (!editare || raportBara) return;
    const s = window.getSelection();
    if (s && s.rangeCount && editare.el.contains(s.getRangeAt(0).commonAncestorContainer)) selectieSalvata = s.getRangeAt(0).cloneRange();
  });
  const refaSelectia = () => { if (!selectieSalvata) return; const s = window.getSelection(); s.removeAllRanges(); s.addRange(selectieSalvata); };
  bara.addEventListener('mousedown', e => { if (!e.target.closest('label')) e.preventDefault(); else { salveazaSelectia(); raportBara = true; } });
  bara.addEventListener('click', e => {
    const btn = e.target.closest('button[data-cmd]');
    if (!btn || !editare) return;
    const el = editare.el;
    document.execCommand('styleWithCSS', false, false);
    if (btn.dataset.cmd === 'link') {
      salveazaSelectia();
      raportBara = true;
      const adresa = window.prompt('Adresa linkului (https://…, /pagina-din-site sau mailto:…):', 'https://');
      raportBara = false;
      el.focus();
      refaSelectia();
      if (!adresa || adresa === 'https://') return;
      if (!linkSigur(adresa) || /["<>]/.test(adresa)) { alert('Adresa nu e bună: folosește https://…, o cale din site (/…) sau mailto:…'); return; }
      const s = window.getSelection();
      if (s && s.isCollapsed) document.execCommand('insertHTML', false, '<a href="' + esc(adresa) + '">' + esc(adresa) + '</a>');
      else document.execCommand('createLink', false, adresa);
    } else {
      document.execCommand(btn.dataset.cmd);
    }
    scrieDinPanza(el);
  });
  const culoare = document.getElementById('eb-bara-culoare');
  culoare?.addEventListener('input', () => {
    if (!editare) return;
    const el = editare.el;
    el.focus();
    refaSelectia();
    document.execCommand('styleWithCSS', false, false);
    document.execCommand('foreColor', false, culoare.value);
    salveazaSelectia();
    scrieDinPanza(el);
  });
  culoare?.addEventListener('change', () => { raportBara = false; if (editare) editare.el.focus(); });
  culoare?.addEventListener('blur', () => { setTimeout(() => { raportBara = false; }, 0); });
})();

/* ═══════════════════════════════════════════════════════════
   PANOUL DIN DREAPTA (Conținut / Aspect / Afișare)
═══════════════════════════════════════════════════════════ */
const camp = (eticheta, interior, nota) => `<label class="eb-camp"><span>${eticheta}</span>${interior}${nota ? `<small>${nota}</small>` : ''}</label>`;
const grupCamp = (eticheta, interior, nota) => `<div class="eb-camp"><span>${eticheta}</span>${interior}${nota ? `<small>${nota}</small>` : ''}</div>`;
const intrare = (k, v, ph, tip) => `<input type="${tip||'text'}" data-k="${k}" value="${attr(v??'')}" placeholder="${attr(ph||'')}">`;
const numar = (k, v, mn, mx) => `<input type="number" data-k="${k}" value="${num(v,0)}" min="${mn}" max="${mx}">`;
const glisor = (k, v, mn, mx, eticheta) => camp(`${eticheta}: <b data-arata="${k}">${num(v,0)}</b>`, `<input type="range" data-k="${k}" value="${num(v,0)}" min="${mn}" max="${mx}">`);
const bifa = (k, v, eticheta) => `<label class="eb-bifa"><input type="checkbox" data-kc="${k}" ${v ? 'checked' : ''}> ${eticheta}</label>`;
function segment(k, v, optiuni) {
  return `<div class="eb-segment" role="group">${optiuni.map(([val, et]) => `<button type="button" data-seg="${k}" data-val="${attr(val)}" aria-pressed="${String(v) === String(val)}">${et}</button>`).join('')}</div>`;
}
function culori(k, v, implicit) {
  const val = String(v ?? '').trim();
  const sugestii = [...new Set([C.principala, C.inchisa, C.fundal_deschis, '#ffffff', '#f6f8f5', '#111827'].map(x => String(x).toLowerCase()))];
  return `<div class="eb-culori" data-culori="${k}">`
    + sugestii.map(c => `<button type="button" data-culoare="${c}" style="background:${c}" aria-label="Culoarea ${c}" aria-pressed="${val.toLowerCase() === c}"></button>`).join('')
    + `<input type="color" data-k-culoare="${k}" value="${attr(/^#[0-9a-fA-F]{6}$/.test(val) ? val : (implicit || '#ffffff'))}" aria-label="Altă culoare">`
    + `<input type="text" data-k="${k}" value="${attr(val)}" placeholder="${attr(implicit||'')}" aria-label="Codul culorii">`
    + `</div>`;
}
const alinieri = (k, v) => segment(k, v, [['left','Stânga'],['center','Centru'],['right','Dreapta']]);
function margini(b) {
  const v = Math.max(num(b.padding_top,0), num(b.padding_bottom,0));
  const o = Math.max(num(b.padding_left,0), num(b.padding_right,0));
  return grupCamp('Spațiu în jur', `
    <label class="eb-camp"><span>Sus și jos: <b data-arata="_v">${v}</b> px</span><input type="range" data-pad="v" value="${v}" min="0" max="80"></label>
    <label class="eb-camp"><span>Stânga și dreapta: <b data-arata="_o">${o}</b> px</span><input type="range" data-pad="o" value="${o}" min="0" max="80"></label>
    <details><summary class="eb-nota" style="cursor:pointer">Fiecare latură</summary><div class="eb-grila2" style="margin-top:8px">
      ${camp('Sus', numar('padding_top', b.padding_top, 0, 200))}${camp('Jos', numar('padding_bottom', b.padding_bottom, 0, 200))}
      ${camp('Stânga', numar('padding_left', b.padding_left, 0, 200))}${camp('Dreapta', numar('padding_right', b.padding_right, 0, 200))}
    </div></details>`);
}
const EB_FONTS = [['','Implicit (Arial)'],['arial','Arial'],['helvetica','Helvetica'],['verdana','Verdana'],['tahoma','Tahoma'],['trebuchet','Trebuchet MS'],['georgia','Georgia'],['times','Times New Roman'],['palatino','Palatino'],['courier','Courier New'],['lucida','Lucida Sans']];
const fonturi = v => camp('Font', `<select data-k="font_family">${EB_FONTS.map(([k,l]) => `<option value="${k}" ${(v||'')===k?'selected':''}>${l}</option>`).join('')}</select>`);
function zonaPoza(k, url, eticheta) {
  return grupCamp(eticheta || 'Poza', `<div class="eb-drop-poza" data-drop-poza="${k}" tabindex="0" role="button" aria-label="Trage poza aici sau alege din calculator">
      ${url ? `<img src="${attr(url)}" alt="">` : ''}
      <strong>Trage poza aici</strong><br>sau <button type="button" data-alege-fisier>alege din calculator</button> · <button type="button" data-alege-galerie="${k}">din galerie</button>
      <input type="file" accept="image/jpeg,image/png,image/webp,image/gif" hidden>
      <div class="eb-drop-stare" aria-live="polite"></div>
    </div>`, 'JPG, PNG, WebP sau GIF; poza intră și în Galerie. Poți și lipi o poză (Ctrl+V) cât e ales blocul.');
}
function imagineFundal(b) {
  return grupCamp('Imagine de fundal', `<div class="eb-rand">${intrare('bg_image', b.bg_image||'', '/uploads/…')}<button type="button" class="eb-mic" data-alege-galerie="bg_image" aria-label="Alege imaginea de fundal din galerie">…</button></div>
    <select data-k="bg_size" aria-label="Cum se așază imaginea de fundal"><option value="cover" ${(b.bg_size||'cover')==='cover'?'selected':''}>Acoperă tot</option><option value="contain" ${b.bg_size==='contain'?'selected':''}>Încape toată</option><option value="auto" ${b.bg_size==='auto'?'selected':''}>Mărimea ei</option></select>`);
}
function textBogat(k, v) {
  return camp('Textul (îl poți scrie și direct în email)', `<textarea data-k="${k}" rows="4">${esc(v||'')}</textarea>`, 'Rând nou = Enter. Pe email, selectează textul ca să-l faci îngroșat, cursiv, subliniat, tăiat, link sau colorat.');
}
/** „Contur și colțuri” (11 dec 2026): pe caseta blocului; la secțiunile cu coloane, pe fiecare coloană. 0 = fără. */
function grupContur(b, peColoane) {
  const g = Math.max(0, Math.min(10, num(b.contur_latime, 0))), r = Math.max(0, Math.min(40, num(b.colturi, 0)));
  return grupCamp(peColoane ? 'Contur și colțuri (pe fiecare coloană)' : 'Contur și colțuri', `
    ${glisor('contur_latime', g, 0, 10, 'Grosimea conturului (px, 0 = fără)')}
    ${grupCamp('Culoarea conturului', culori('contur_culoare', b.contur_culoare, '#d1d5db'))}
    ${grupCamp('Linia conturului', segment('contur_stil', ['dashed','dotted'].includes(b.contur_stil) ? b.contur_stil : 'solid', [['solid','Continuă'],['dashed','Liniuțe'],['dotted','Puncte']]))}
    ${glisor('colturi', r, 0, 40, 'Colțuri rotunjite (px, 0 = drepte)')}`,
    (peColoane ? 'Se pun pe fiecare coloană (cu fundalul ei), cu puțin spațiu între ele. ' : '') + 'Outlook pe calculator arată colțurile drepte; conturul se vede peste tot.');
}

function campuri(b) {
  const t = b.type;
  const cont = [], asp = [];
  const inCol = sel && sel.ci !== undefined;
  switch (t) {
    case 'header':
    case 'text':
      cont.push(textBogat('content', b.content));
      asp.push(camp('Mărime text pe calculator (px)', numar('font_size', b.font_size || (t==='header'?32:16), 8, 96)));
      asp.push(camp('Mărime text pe telefon (px)', numar('font_size_mobile', b.font_size_mobile || (t==='header'?24:14), 8, 96)));
      asp.push(fonturi(b.font_family));
      asp.push(grupCamp('Aliniere', alinieri('align', b.align || (t==='header'?'center':'left'))));
      asp.push(grupCamp('Culoarea textului', culori('text_color', b.text_color, t==='header'?'#ffffff':'#333333')));
      asp.push(grupCamp('Fundal', culori('background', b.background, '#ffffff'), inCol ? 'Gol = fără fundal (se vede culoarea coloanei).' : 'Culorile site-ului apar primele.'));
      if (inCol) asp.push(bifa('_fara_fundal', String(b.background||'').trim()==='', 'Fără fundal (se vede culoarea coloanei)'));
      if (!inCol) asp.push(imagineFundal(b));
      break;
    case 'image':
      if (estePozaExemplu(b.image_url)) {
        cont.push(`<div class="eb-avert-mic">E o <b>imagine de exemplu</b> din șablon. Pune poza ta: trage-o mai jos, alege-o din galerie sau scrie adresa ei. Dacă rămâne, lista de verificare îți spune înainte de trimitere.</div>`);
        cont.push(`<button type="button" class="eb-buton-lat" data-alege-galerie="image_url">Înlocuiește imaginea</button>`);
      }
      cont.push(zonaPoza('image_url', b.image_url));
      cont.push(camp('Adresa pozei', intrare('image_url', b.image_url, 'https://… sau /uploads/…')));
      cont.push(camp('Text alternativ (pentru cine nu vede poza)', intrare('alt', b.alt, 'ce arată poza')));
      cont.push(camp('Link când se apasă', intrare('link_url', b.link_url, 'https://… sau /pagina'), 'Gol = poza nu e link.'));
      asp.push(glisor('width', b.width || 100, 10, 100, 'Lățime (%)'));
      asp.push(glisor('border_radius', b.border_radius || 0, 0, 80, 'Rotunjire colțuri (px)'));
      asp.push(grupCamp('Aliniere', alinieri('align', b.align || 'center')));
      asp.push(grupCamp('Fundal', culori('background', b.background, '#ffffff')));
      if (inCol) asp.push(bifa('_fara_fundal', String(b.background||'').trim()==='', 'Fără fundal (se vede culoarea coloanei)'));
      break;
    case 'logo':
      cont.push(`<div class="eb-info-mic">${D.logo && D.logo.url ? 'Fără o poză aleasă aici, apare logo-ul site-ului.' : 'Site-ul nu are un logo pentru emailuri, deci apare numele magazinului. Poți alege o poză mai jos.'}</div>`);
      cont.push(zonaPoza('image_url', b.image_url || (D.logo && D.logo.url) || '', 'Alt logo (opțional)'));
      if (b.image_url) cont.push(`<button type="button" class="eb-buton-lat" data-logo-site>Folosește logo-ul site-ului</button>`);
      cont.push(camp('Link când se apasă', intrare('link_url', b.link_url ?? '/', '/'), 'Implicit prima pagină a site-ului.'));
      cont.push(camp('Text alternativ', intrare('alt', b.alt, (D.logo && D.logo.alt) || '')));
      asp.push(glisor('width', b.width || 160, 40, 400, 'Mărime (lățime în px)'));
      asp.push(grupCamp('Aliniere', alinieri('align', b.align || 'center')));
      asp.push(grupCamp('Fundal', culori('background', b.background, '#ffffff'), 'Alb implicit.'));
      asp.push(grupCamp('Culoarea numelui (fără poză)', culori('text_color', b.text_color, C.principala)));
      break;
    case 'menu': {
      const items = Array.isArray(b.items) ? b.items : [];
      cont.push(grupCamp('Linkurile meniului', `<div class="eb-lista">${items.map((it, j) => `<div class="eb-lista-rand">
          <div style="flex:1;display:flex;flex-direction:column;gap:4px;min-width:0">
            <input type="text" data-item="${j}" data-ik="label" value="${attr(it.label)}" aria-label="Textul linkului ${j+1}" maxlength="60">
            <input type="text" data-item="${j}" data-ik="url" value="${attr(it.url)}" aria-label="Adresa linkului ${j+1}" placeholder="/categorie/…">
          </div>
          <button type="button" class="eb-mic" data-item-mut="${j}" data-dir="-1" aria-label="Mută linkul ${j+1} mai sus" ${j===0?'disabled':''}>↑</button>
          <button type="button" class="eb-mic" data-item-mut="${j}" data-dir="1" aria-label="Mută linkul ${j+1} mai jos" ${j===items.length-1?'disabled':''}>↓</button>
          <button type="button" class="eb-mic eb-sterge" data-item-sterge="${j}" aria-label="Scoate linkul ${j+1}">✕</button>
        </div>`).join('') || '<span class="eb-nota">Niciun link încă.</span>'}</div>`));
      if ((D.categorii || []).length) {
        cont.push(grupCamp('Adaugă o categorie din catalog', `<div class="eb-rand"><select data-cat-noua aria-label="Categoria de adăugat">${D.categorii.map(c => `<option value="${c.id}">${esc(c.name)}</option>`).join('')}</select><button type="button" class="eb-buton-lat" data-adauga-cat>Adaugă</button></div>`));
      }
      cont.push(`<button type="button" class="eb-buton-lat" data-adauga-link>+ Link scris de mine</button>`);
      asp.push(grupCamp('Fundal', culori('background', b.background, C.principala)));
      asp.push(grupCamp('Culoarea textului', culori('text_color', b.text_color, '#ffffff')));
      asp.push(camp('Mărime text (px)', numar('font_size', b.font_size || 14, 10, 30)));
      asp.push(grupCamp('Aliniere', alinieri('align', b.align || 'center')));
      asp.push(fonturi(b.font_family));
      break;
    }
    case 'products': {
      const auto = (b.mod || 'manual') === 'auto';
      cont.push(grupCamp('Ce produse', segment('mod', auto ? 'auto' : 'manual', [['manual','Aleg eu'],['auto','Automat']])));
      if (auto) {
        // „Produsele din coș” (3 dec 2026): doar în emailul unei automatizări „Coș abandonat” (D.produseCos). Un bloc salvat cu ea
        // în alt email își vede sursa în listă, cu nota că aici nu apare (la trimitere: ca un coș gol).
        const surse = [['vandute','Cele mai vândute'],['noi','Produse noi'],['categorie','Din categoria…'],['reduse','Reduse acum'],['recomandate','Recomandate fiecărui abonat'],['ultima_comanda','Produsele din ultima comandă']];
        if (D.produseCos) surse.push(['cos','Produsele din coș']);
        else if (b.sursa === 'cos') surse.push(['cos','Produsele din coș (doar la „Coș abandonat”)']);
        const cos = b.sursa === 'cos';
        cont.push(camp('Care produse', `<select data-k="sursa">${surse.map(([v,l]) => `<option value="${v}" ${(b.sursa||'vandute')===v?'selected':''}>${l}</option>`).join('')}</select>`,
          ({vandute:'Cele mai vândute din ultimele zile alese, la trimitere.', noi:'Cele mai noi produse active, la trimitere.', categorie:'Cele mai vândute din categorie, la trimitere.', reduse:'Produsele cu preț redus acum, cea mai mare reducere întâi.', recomandate:'Pentru fiecare abonat, din categoriile ultimei lui comenzi (fără ce a cumpărat). Cine n-a comandat primește cele mai vândute.',
            ultima_comanda:'Pentru fiecare client, produsele din ultima lui comandă (după adresa de email; într-o automatizare pornită de o comandă, produsele acelei comenzi). Doar cele care se mai vând. Aici vezi o comandă de exemplu.',
            cos: D.produseCos ? 'Pentru fiecare client, produsele din coșul lui abandonat, cu cantitatea (de la 2 bucăți). Doar cele care se mai vând. Aici vezi un coș de exemplu.'
              : 'Merge doar în emailurile unei automatizări „Coș abandonat”. Aici blocul nu are un coș: nu apare (sau are cele mai vândute). Alege altă sursă.'})[b.sursa||'vandute']));
        if (b.sursa === 'ultima_comanda' || cos) cont.push(camp(cos ? 'Dacă coșul e gol' : 'Dacă nu are comenzi', `<select data-k="fara_comanda">${[['ascunde','Ascunde blocul'],['vandute','Arată cele mai vândute']].map(([v,l]) => `<option value="${v}" ${(b.fara_comanda||'ascunde')===v?'selected':''}>${l}</option>`).join('')}</select>`,
          cos ? ((b.fara_comanda||'ascunde') === 'vandute' ? 'Dacă din coș nu mai rămâne niciun produs care se vinde, clientul primește cele mai vândute din ultimele 90 de zile.' : 'Dacă din coș nu mai rămâne niciun produs care se vinde, clientul primește emailul fără acest bloc.')
          : (b.fara_comanda||'ascunde') === 'vandute' ? 'Cine n-a comandat (sau ale cărui produse nu se mai vând) primește cele mai vândute din ultimele 90 de zile.' : 'Cine n-a comandat (sau ale cărui produse nu se mai vând) primește emailul fără acest bloc.'));
        if ((b.sursa||'vandute') === 'vandute') cont.push(camp('Din ultimele (zile)', numar('zile', b.zile || 30, 1, 365)));
        if (b.sursa === 'categorie') cont.push(camp('Categoria', `<select data-k="categorie_id"><option value="0">Alege categoria</option>${(D.categorii||[]).map(c => `<option value="${c.id}" ${num(b.categorie_id,0)===c.id?'selected':''}>${esc(c.name)}</option>`).join('')}</select>`));
        cont.push(camp('Câte produse', numar('numar', b.numar || 3, 1, 12)));
        cont.push(`<div class="eb-info-mic">Produsele se aleg când pleacă emailul. În email intră doar produse active, cu poză.</div>`);
      } else {
        const alese = Array.isArray(b.produse) ? b.produse : [];
        cont.push(grupCamp('Produsele alese', `<div class="eb-lista">${alese.map((p, j) => `<div class="eb-lista-rand">
            ${pozaBuna(p.image_url) ? `<img src="${attr(p.image_url)}" alt="">` : '<img alt="">'}
            <span class="eb-lista-text">${esc(p.name)}${D.cuMagazin && Number(p.price) > 0 ? `<small>${esc(lei(Number(p.price)))}</small>` : ''}</span>
            <button type="button" class="eb-mic" data-prod-mut="${j}" data-dir="-1" aria-label="Mută ${attr(p.name)} mai sus" ${j===0?'disabled':''}>↑</button>
            <button type="button" class="eb-mic" data-prod-mut="${j}" data-dir="1" aria-label="Mută ${attr(p.name)} mai jos" ${j===alese.length-1?'disabled':''}>↓</button>
            <button type="button" class="eb-mic eb-sterge" data-prod-sterge="${j}" aria-label="Scoate ${attr(p.name)}">✕</button>
          </div>`).join('') || '<span class="eb-nota">Niciun produs ales încă.</span>'}</div>`));
        cont.push(camp('Caută un produs', `<input type="search" data-cauta-produs placeholder="numele sau codul produsului" autocomplete="off">`, 'Cel mult 12 produse. La trimitere se iau numele, poza și prețul de atunci.'));
        cont.push(`<div class="eb-lista" data-rezultate-produse aria-live="polite"></div>`);
      }
      // Într-o coloană cardurile stau câte unul pe rând (două doar în coloana de 70%): ProduseEmail::html.
      const latCol = sel && sel.ci !== undefined && blocks[sel.i] ? Math.round(600 * colWidths(blocks[sel.i].type)[sel.ci] / 100) - 20 : 0;
      cont.push(grupCamp('Câte pe rând', segment('pe_rand', num(b.pe_rand,3), [[1,'1'],[2,'2'],[3,'3']]),
        latCol ? (latCol >= 400 ? 'Într-o coloană: cel mult două pe rând.' : 'Într-o coloană: câte unul pe rând, cât coloana.') : 'Pe telefon trec unul sub altul.'));
      cont.push(camp('Titlu deasupra (opțional)', intrare('title', b.title, 'ex. Recomandate pentru tine')));
      asp.push(camp('Textul butonului', intrare('button_label', b.button_label, D.etichetaButonProdus || '')));
      asp.push(bifa('show_price', num(b.show_price,1) === 1, 'Arată prețul'));
      asp.push(bifa('show_button', num(b.show_button,1) === 1, 'Arată butonul'));
      asp.push(grupCamp('Fundal', culori('background', b.background, '#ffffff')));
      asp.push(grupCamp('Fundalul cardurilor', culori('card_background', b.card_background, '#ffffff')));
      asp.push(grupCamp('Culoarea butonului', culori('button_color', b.button_color, C.principala)));
      asp.push(grupCamp('Culoarea textului butonului', culori('button_text_color', b.button_text_color, '#ffffff')));
      asp.push(grupCamp('Culoarea numelui', culori('text_color', b.text_color, '#1f2937')));
      asp.push(grupCamp('Culoarea prețului', culori('price_color', b.price_color, '#1f2937')));
      asp.push(grupCamp('Culoarea titlului', culori('title_color', b.title_color, '#1f2937')));
      break;
    }
    case 'articole': {
      cont.push(`<div class="eb-info-mic">Cele mai noi articole publicate pe blog, alese când pleacă emailul. Un articol spre care emailul are deja un link (de exemplu cel de sus) nu se repetă; nici cele doar pentru membri.</div>`);
      cont.push(camp('Câte articole', numar('numar', b.numar || 3, 1, 6)));
      if ((D.categoriiBlog || []).length) {
        cont.push(camp('Din categoria', `<select data-k="categorie_id"><option value="0">Toate categoriile</option>${(D.categoriiBlog||[]).map(c => `<option value="${c.id}" ${num(b.categorie_id,0)===c.id?'selected':''}>${esc(c.name)}</option>`).join('')}</select>`));
      }
      cont.push(grupCamp('Așezare', segment('pe_rand', num(b.pe_rand,2), [[1,'Listă'],[2,'2 pe rând'],[3,'3 pe rând']]), 'Pe telefon trec unul sub altul.'));
      cont.push(camp('Titlu deasupra (opțional)', intrare('title', b.title, 'ex. Din blog')));
      cont.push(camp('Textul linkului', intrare('button_label', b.button_label, 'Citește articolul'), 'Gol = fără link sub rezumat (titlul rămâne link).'));
      cont.push(bifa('arata_imagine', num(b.arata_imagine,1) === 1, 'Arată coperta'));
      cont.push(bifa('arata_rezumat', num(b.arata_rezumat,1) === 1, 'Arată rezumatul'));
      cont.push(bifa('arata_data', num(b.arata_data,0) === 1, 'Arată data'));
      asp.push(grupCamp('Fundal', culori('background', b.background, C.fundal_deschis)));
      asp.push(grupCamp('Fundalul cardurilor', culori('card_background', b.card_background, '#ffffff')));
      asp.push(grupCamp('Culoarea titlurilor', culori('text_color', b.text_color, C.inchisa)));
      asp.push(grupCamp('Culoarea rezumatului', culori('excerpt_color', b.excerpt_color, C.text)));
      asp.push(grupCamp('Culoarea linkului', culori('button_color', b.button_color, C.principala)));
      asp.push(grupCamp('Culoarea titlului de deasupra', culori('title_color', b.title_color, C.inchisa)));
      break;
    }
    case 'coupon':
      if (b.unic) {
        cont.push(`<div class="eb-info-mic">Fiecare abonat primește codul lui, făcut de pasul <b>„Cod unic de reducere”</b> din automatizare (pune pasul înaintea acestui email). Textele de deasupra și de dedesubt arată, implicit, reducerea și data până la care merge codul.</div>`);
      } else
      cont.push(camp('Codul', `<input type="text" data-k="code" value="${attr(b.code)}" list="eb-cupoane" maxlength="60" style="text-transform:uppercase">`
        + `<datalist id="eb-cupoane">${(D.cupoane||[]).map(c => `<option value="${attr(c)}">`).join('')}</datalist>`, (D.cupoane||[]).length ? 'Alege unul dintre cupoanele active sau scrie altul.' : 'Codul unui cupon din Marketing → Cupoane.'));
      cont.push(camp('Text deasupra', `<textarea data-k="content" rows="2">${esc(b.content||'')}</textarea>`));
      cont.push(camp('Text dedesubt (opțional)', intrare('note', b.note, 'ex. Valabil până duminică')));
      asp.push(camp('Mărimea codului (px)', numar('font_size', b.font_size || 24, 12, 48)));
      asp.push(grupCamp('Fundal', culori('background', b.background, '#ffffff')));
      asp.push(grupCamp('Fundalul codului', culori('code_background', b.code_background, '#f0fdf4')));
      asp.push(grupCamp('Culoarea codului', culori('code_color', b.code_color, '#14532d')));
      asp.push(grupCamp('Chenarul', culori('border_color', b.border_color, C.principala)));
      asp.push(grupCamp('Culoarea textului', culori('text_color', b.text_color, '#1f2937')));
      asp.push(grupCamp('Aliniere', alinieri('align', b.align || 'center')));
      break;
    case 'numaratoare': {
      if (D.numaratoareCod) {
        cont.push(grupCamp('Numără până la', segment('mod', b.mod === 'cod' ? 'cod' : 'data', [['data','O dată aleasă'],['cod','Expirarea codului unic']])));
      }
      if (b.mod === 'cod' && D.numaratoareCod) {
        cont.push(`<div class="eb-info-mic">Fiecare abonat vede timpul rămas până expiră <b>codul lui</b>, făcut de pasul <b>„Cod unic de reducere”</b> din automatizare (pune pasul înaintea acestui email). Fără cod, blocul nu apare. Pe pânză și la test: un cod de exemplu, peste 14 zile.</div>`);
      } else {
        cont.push(camp('Se încheie pe (ora României)', `<input type="datetime-local" data-k="sfarsit" value="${attr(b.sfarsit||'')}" step="60">`, 'Data și ora la care ajunge la 00:00:00:00.'));
      }
      cont.push(camp('Text deasupra (opțional)', `<textarea data-k="content" rows="2">${esc(b.content||'')}</textarea>`));
      cont.push(camp('Textul de după sfârșit', intrare('text_final', b.text_final, 'ex. Oferta s-a încheiat'), 'Apare în imagine, sub căsuțele cu 00, după ce timpul s-a terminat. Gol = doar 00:00:00:00.'));
      cont.push(grupCamp('Etichetele', `<div class="eb-grila2">${[['eticheta_zile','zile'],['eticheta_ore','ore'],['eticheta_min','min'],['eticheta_sec','sec']].map(([k, ph]) => `<input type="text" data-k="${k}" value="${attr(b[k]??'')}" placeholder="${ph}" maxlength="12" aria-label="Eticheta: ${ph}">`).join('')}</div>`, 'În imagine se scriu cu litere mari; doar litere (și ă, â, î, ș, ț), cifre și semnele obișnuite.'));
      cont.push(camp('Link când se apasă (opțional)', intrare('link_url', b.link_url, 'https://… sau /pagina'), 'Toată imaginea devine link (clicurile se numără ca la orice link).'));
      cont.push(`<div class="eb-info-mic">În email e o imagine (GIF) făcută de site în clipa în care se deschide emailul: numără un minut, apoi rămâne pe loc (la redeschidere arată din nou timpul de atunci). <b>Outlook pe calculator</b> (Windows) arată doar prima imagine: timpul rămas la deschidere, fără să se miște.</div>`);
      asp.push(grupCamp('Mărime', segment('marime', b.marime || 'mare', [['mic','Mică (360 px)'],['mediu','Medie (480 px)'],['mare','Mare (600 px)']])));
      asp.push(grupCamp('Aliniere', alinieri('align', b.align || 'center')));
      asp.push(grupCamp('Fundal', culori('background', b.background, '#ffffff')));
      asp.push(grupCamp('Căsuțele', culori('box_color', b.box_color, '#1f2937')));
      asp.push(grupCamp('Cifrele', culori('digit_color', b.digit_color, '#ffffff')));
      asp.push(grupCamp('Etichetele și textul de după sfârșit', culori('label_color', b.label_color, '#4b5563')));
      asp.push(grupCamp('Textul de deasupra', culori('text_color', b.text_color, '#1f2937')));
      break;
    }
    case 'video':
      cont.push(camp('Link video', `<div class="eb-rand">${intrare('video_url', b.video_url, 'https://www.tiktok.com/@cont/video/...')}<button type="button" class="eb-mic" onclick="ebVideoLookup()" aria-label="Ia titlul și coperta de la TikTok / YouTube / Vimeo">⤓</button></div>`));
      cont.push(`<small class="eb-nota" id="eb-video-status">TikTok, YouTube, Vimeo sau un fișier .mp4. Apasă ⤓ ca să aduc singur coperta și titlul.</small>`);
      cont.push(zonaPoza('thumbnail_url', b.thumbnail_url, 'Coperta'));
      cont.push(camp('Titlu sub video (opțional)', intrare('title', b.title, 'ex: Cum se folosește produsul')));
      cont.push(camp('Text buton', intrare('label', b.label || '▶ Vezi videoclipul')));
      cont.push(`<div class="eb-info-mic">În email se trimite coperta cu un buton dedesubt, nu un player: Gmail, Outlook și Apple Mail nu redau video în mesaj. Clicul duce la videoclip.</div>`);
      asp.push(glisor('width', b.width || 100, 20, 100, 'Lățime copertă (%)'));
      asp.push(glisor('border_radius', b.border_radius ?? 10, 0, 80, 'Rotunjire copertă (px)'));
      asp.push(grupCamp('Aliniere', alinieri('align', b.align || 'center')));
      asp.push(grupCamp('Culoare buton', culori('button_color', b.button_color, '#2d7d5f')));
      asp.push(grupCamp('Culoare text buton', culori('text_color', b.text_color, '#ffffff')));
      asp.push(camp('Rotunjire buton (px)', numar('button_radius', b.button_radius ?? 6, 0, 50)));
      asp.push(grupCamp('Culoare titlu', culori('title_color', b.title_color, '#1f2937')));
      asp.push(grupCamp('Fundal', culori('background', b.background, '#ffffff')));
      break;
    case 'button':
      cont.push(camp('Textul butonului', intrare('label', b.label ?? 'Apasă aici')));
      cont.push(camp('Link când se apasă', intrare('url', b.url, 'https://… sau /pagina')));
      asp.push(grupCamp('Culoarea butonului', culori('button_color', b.button_color, '#2d7d5f')));
      asp.push(grupCamp('Culoarea textului', culori('text_color', b.text_color, '#ffffff')));
      asp.push(camp('Mărime text (px)', numar('font_size', b.font_size || 16, 10, 40)));
      asp.push(`<div class="eb-grila2">${camp('Înălțime (px)', numar('btn_pad_v', b.btn_pad_v ?? 11, 2, 40))}${camp('Lățime (px)', numar('btn_pad_h', b.btn_pad_h ?? 22, 4, 80))}</div>`);
      asp.push(camp('Rotunjire colțuri (px)', numar('border_radius', b.border_radius ?? 6, 0, 50)));
      asp.push(grupCamp('Aliniere', alinieri('align', b.align || 'center')));
      asp.push(grupCamp('Fundal', culori('background', b.background, '#ffffff')));
      if (inCol) asp.push(bifa('_fara_fundal', String(b.background||'').trim()==='', 'Fără fundal (se vede culoarea coloanei)'));
      if (!inCol) asp.push(imagineFundal(b));
      break;
    case 'quote':
      cont.push(textBogat('content', b.content));
      cont.push(camp('Autor', intrare('author', b.author, 'Opțional...')));
      asp.push(camp('Mărime text (px)', numar('font_size', b.font_size || 16, 10, 40)));
      asp.push(fonturi(b.font_family));
      asp.push(grupCamp('Aliniere', alinieri('align', b.align || 'left')));
      asp.push(grupCamp('Fundal', culori('background', b.background, '#f0fdf4')));
      asp.push(grupCamp('Culoare text', culori('text_color', b.text_color, '#166534')));
      asp.push(grupCamp('Culoare bordură', culori('border_color', b.border_color, '#2d7d5f')));
      break;
    case 'html':
      cont.push(camp('Codul HTML', `<textarea data-cod-html class="eb-cod" rows="16" spellcheck="false" autocomplete="off" autocapitalize="off" wrap="off" placeholder="${attr('Lipește aici codul: un email întreg (<html>…</html>) sau doar o bucată')}">${esc(b.cod || '')}</textarea>`,
        'Lipește codul primit (de exemplu de la un asistent AI). Stilurile din &lt;style&gt; se pun singure pe elemente. În email rămân tabelele, textele, pozele cu adrese https://, linkurile și stilurile; scripturile, formularele, cadrele (iframe) și desenele SVG se scot.'));
      cont.push(`<div class="eb-info-mic">Pe pânză codul se vede într-un cadru separat, fără scripturi; emailul cum pleacă îl vezi la <b>Desktop</b> / <b>Mobil</b>. Lista de verificare îți spune ce s-a scos și ce stiluri nu se pot pune pe elemente (unele programe de email nu le arată).</div>`);
      if (!D.adminGeneral) cont.push(`<div class="eb-avert-mic">Doar Administratorul General poate salva cod cu scripturi, atribute care încep cu „on” (onclick, onload…) sau linkuri javascript:. Scoate-le din codul lipit înainte să salvezi (oricum nu ajung în email).</div>`);
      asp.push(grupCamp('Fundal', culori('background', b.background, '#ffffff'), 'Gol = fără fundal (se vede ce e dedesubt, ca în codul lipit).'));
      break;
    case 'social': {
      const platforme = ['facebook','instagram','twitter','linkedin','youtube','tiktok','pinterest'];
      cont.push(grupCamp('Rețelele', `<div class="eb-lista">${(b.links||[]).map((l, j) => `<div class="eb-lista-rand">
          <select data-social="${j}" data-sk="platform" aria-label="Rețeaua ${j+1}" style="width:110px">${platforme.map(p => `<option value="${p}" ${l.platform===p?'selected':''}>${p.charAt(0).toUpperCase()+p.slice(1)}</option>`).join('')}</select>
          <input type="url" data-social="${j}" data-sk="url" value="${attr(l.url||'')}" placeholder="https://..." aria-label="Adresa rețelei ${j+1}">
          <button type="button" class="eb-mic eb-sterge" data-social-sterge="${j}" aria-label="Scoate rețeaua ${j+1}">✕</button></div>`).join('')}</div>`));
      cont.push(`<button type="button" class="eb-buton-lat" data-social-adauga>+ Adaugă rețea</button>`);
      asp.push(camp('Mărime iconițe (px)', numar('icon_size', b.icon_size || 32, 20, 80)));
      asp.push(grupCamp('Aliniere', alinieri('align', b.align || 'center')));
      asp.push(grupCamp('Fundal', culori('background', b.background, '#ffffff')));
      break;
    }
    case 'divider':
      asp.push(grupCamp('Culoarea liniei', culori('color', b.color || b.line_color, '#e5e7eb')));
      asp.push(glisor('width', b.width || 80, 10, 100, 'Lățime (%)'));
      asp.push(camp('Grosime (px)', numar('thickness', b.thickness || 1, 1, 10)));
      asp.push(grupCamp('Fundal', culori('background', b.background, '#ffffff')));
      if (inCol) asp.push(bifa('_fara_fundal', String(b.background||'').trim()==='', 'Fără fundal (se vede culoarea coloanei)'));
      cont.push(`<p class="eb-nota">O linie între blocuri. Culoarea și grosimea sunt la Aspect.</p>`);
      break;
    case 'spacer':
      cont.push(glisor('height', b.height || 24, 4, 200, 'Înălțime (px)'));
      asp.push(grupCamp('Fundal', culori('background', b.background, '#ffffff')));
      break;
    default:
      if (eColoane(t)) {
        const cols = b.columns || [];
        colWidths(t).forEach((w, ci) => {
          const lista = cols[ci] || [];
          cont.push(grupCamp(`Coloana ${ci+1} (${w}%)`, `<div class="eb-lista">${lista.map((sb, cbi) => `<div class="eb-lista-rand"><span class="eb-lista-text">${esc(etichetaBloc(sb))}</span><button type="button" class="eb-mic" data-alege-sub="${ci}.${cbi}">Schimbă</button></div>`).join('') || '<span class="eb-nota">Goală: trage aici un bloc din stânga.</span>'}</div>
            <div class="eb-rand"><select data-col-tip="${ci}" aria-label="Blocul de adăugat în coloana ${ci+1}">${inColoanaAici().map(x => `<option value="${x}">${esc(eticheta(x))}</option>`).join('')}</select><button type="button" class="eb-buton-lat" data-col-adauga="${ci}">+ Adaugă</button></div>`));
        });
        asp.push(grupCamp('Fundalul secțiunii', culori('background', b.background, '#ffffff')));
        asp.push(imagineFundal(b));
        asp.push(grupCamp('Pe telefon', bifa('pastreaza_mobil', !!b.pastreaza_mobil && String(b.pastreaza_mobil) !== '0', 'Păstrează coloanele și pe telefon'),
          'Nebifat: pe telefon coloanele trec una sub alta. Bifat: rămân una lângă alta (mai înguste), în Gmail, Apple Mail și Outlook.'));
      } else {
        cont.push('<p class="eb-nota">Bloc necunoscut: rămâne cum e.</p>');
      }
  }
  asp.push(grupContur(b, eColoane(t)));
  if (!['spacer'].includes(t)) asp.push(margini(b));
  const afis = [
    bifa('hide_mobile', !!b.hide_mobile, 'Ascunde pe mobil'),
    bifa('hide_tablet', !!b.hide_tablet, 'Ascunde pe tabletă'),
    bifa('hide_desktop', !!b.hide_desktop, 'Ascunde pe desktop'),
    `<p class="eb-nota">Funcționează în majoritatea aplicațiilor de email (Apple Mail, iOS, Outlook). Unele versiuni de Gmail pot ignora ascunderea.</p>`,
  ];
  return {continut: cont, aspect: asp, afisare: afis};
}

function panouSubsol() {
  const f = D.firma || {};
  const lipsa = Array.isArray(f.lipsa) ? f.lipsa : [];
  const rand = (et, v) => `<div class="eb-lista-rand"><span class="eb-lista-text"><small>${esc(et)}</small>${v ? esc(v) : '<span style="color:#b45309">necompletat</span>'}</span></div>`;
  return `<div class="eb-info-mic">Subsolul se pune singur în fiecare newsletter și nu se poate scoate: cine trimite emailul, de ce îl primește omul și linkul personal de dezabonare.</div>`
    + (lipsa.length ? `<div class="eb-avert-mic">Lipsesc: ${esc(lipsa.join(', '))}.</div>` : '')
    + `<div class="eb-lista">${rand('Firma', f.firma)}${rand('Sediul', f.adresa)}${rand('Nr. Reg. Com.', f.regcom)}${rand('CUI', f.cui)}${rand('Politica de confidențialitate', f.confidentialitate)}</div>`
    + (D.poateSetari ? `<a class="eb-buton-lat" style="display:inline-flex;align-items:center;justify-content:center;text-decoration:none" href="/admin/settings/store?tab=general#setari-firma">Schimbă datele firmei</a>` : `<p class="eb-nota">Datele firmei le schimbă administratorul general (Setări site → Datele firmei).</p>`);
}

function renderProps() {
  const corp = document.getElementById('eb-props-body');
  const email = document.getElementById('eb-props-email');
  const titlu = document.getElementById('eb-props-titlu');
  const taburi = document.getElementById('eb-taburi');
  if (!corp) return;
  if (sel && sel.subsol) {
    titlu.textContent = 'Subsol (automat)';
    taburi.hidden = true; email.hidden = true; corp.hidden = false;
    corp.innerHTML = panouSubsol();
    corp.removeAttribute('aria-labelledby');
    return;
  }
  const b = blocAles();
  if (!b) {
    titlu.textContent = 'Emailul';
    taburi.hidden = true; email.hidden = false; corp.hidden = true; corp.innerHTML = '';
    return;
  }
  const inCol = sel.ci !== undefined;
  titlu.innerHTML = esc(etichetaBloc(b)) + (inCol ? ` <small style="font-weight:400;color:#6b7280;font-size:12px">în coloana ${sel.ci+1}</small><button type="button" data-inapoi-sectiune>← Secțiunea</button>` : '');
  taburi.hidden = false; email.hidden = true; corp.hidden = false;
  const f = campuri(b);
  if (!f[tab] || !f[tab].length) tab = f.continut.length ? 'continut' : 'aspect';
  taburi.querySelectorAll('[role="tab"]').forEach(t => {
    const ales = t.dataset.tab === tab;
    t.setAttribute('aria-selected', ales ? 'true' : 'false');
    t.tabIndex = ales ? 0 : -1;
    t.hidden = !f[t.dataset.tab] || !f[t.dataset.tab].length;
  });
  corp.setAttribute('aria-labelledby', 'eb-tab-' + tab);
  corp.innerHTML = (f[tab] || []).join('') + (!D.poateModifica ? '<p class="eb-nota">Newsletterul nu se mai poate modifica.</p>' : '');
  if (!D.poateModifica) corp.querySelectorAll('input,select,textarea,button').forEach(x => { if (!x.matches('[data-inapoi-sectiune]')) x.disabled = true; });
  legaPanou(corp, b);
}

(function legaTaburi() {
  const taburi = document.getElementById('eb-taburi');
  taburi?.addEventListener('click', e => { const t = e.target.closest('[role="tab"]'); if (!t) return; tab = t.dataset.tab; renderProps(); document.getElementById('eb-tab-' + tab)?.focus(); });
  taburi?.addEventListener('keydown', e => {
    if (!['ArrowLeft','ArrowRight','Home','End'].includes(e.key)) return;
    const vizibile = [...taburi.querySelectorAll('[role="tab"]')].filter(t => !t.hidden);
    let k = vizibile.findIndex(t => t.dataset.tab === tab);
    k = e.key === 'Home' ? 0 : e.key === 'End' ? vizibile.length - 1 : (k + (e.key === 'ArrowRight' ? 1 : -1) + vizibile.length) % vizibile.length;
    e.preventDefault(); tab = vizibile[k].dataset.tab; renderProps(); document.getElementById('eb-tab-' + tab)?.focus();
  });
  document.getElementById('eb-props-titlu')?.addEventListener('click', e => { if (e.target.closest('[data-inapoi-sectiune]') && sel) { selecteaza({i: sel.i}, true); } });
})();

let cautareProduse = null;
let textCautareProduse = '';
function legaPanou(corp, b) {
  corp.querySelectorAll('[data-k]').forEach(el => {
    const ev = el.tagName === 'SELECT' || el.type === 'checkbox' ? 'change' : 'input';
    el.addEventListener(ev, () => {
      const k = el.dataset.k;
      let v = el.value;
      if (el.type === 'number' || el.type === 'range' || ['categorie_id'].includes(k)) v = num(v, 0);
      if (k === 'code') v = String(v).toUpperCase();
      const arata = corp.querySelector(`[data-arata="${k}"]`); if (arata) arata.textContent = String(v);
      if (el.type === 'text' && el.closest('[data-culori]')) {
        if (v !== '' && !/^#[0-9a-fA-F]{3,8}$/.test(v)) return;
        const p = el.closest('[data-culori]').querySelector('input[type=color]'); if (p && /^#[0-9a-fA-F]{6}$/.test(v)) p.value = v;
      }
      const reface = ['sursa'].includes(k) || el.tagName === 'SELECT' && k !== 'font_family' && k !== 'bg_size';
      updateBlock({[k]: v}, !reface);
    });
  });
  // Codul blocului „Cod HTML”: fiecare literă intră în bloc (salvarea, istoricul), dar pânza (cadrul) se redesenează abia după o
  // scurtă pauză în scris, nu la fiecare tastă.
  corp.querySelectorAll('[data-cod-html]').forEach(ta => ta.addEventListener('input', () => {
    if (editare) { editare = null; ascundeBaraText(); }
    pushHistoryRar();
    b.cod = ta.value;
    sync(); markDirty();
    clearTimeout(temporizatorHtml);
    temporizatorHtml = setTimeout(() => { temporizatorHtml = null; renderCanvas(); }, 450);
  }));
  corp.querySelectorAll('[data-kc]').forEach(el => el.addEventListener('change', () => {
    if (el.dataset.kc === '_fara_fundal') { updateBlock({background: el.checked ? '' : '#ffffff'}); return; }
    updateBlock({[el.dataset.kc]: el.checked ? 1 : 0}, true);
  }));
  corp.querySelectorAll('[data-seg]').forEach(btn => btn.addEventListener('click', () => {
    const k = btn.dataset.seg;
    let v = btn.dataset.val;
    if (k === 'pe_rand') v = num(v, 3);
    updateBlock({[k]: v});
  }));
  corp.querySelectorAll('[data-culori]').forEach(grup => {
    const k = grup.dataset.culori;
    const text = grup.querySelector('input[type=text]');
    grup.querySelectorAll('[data-culoare]').forEach(btn => btn.addEventListener('click', () => updateBlock({[k]: btn.dataset.culoare})));
    const p = grup.querySelector('input[type=color]');
    p?.addEventListener('input', () => {
      if (text) text.value = p.value;
      if (p._raf) return;
      p._raf = requestAnimationFrame(() => { p._raf = null; updateBlock({[k]: p.value}, true); });
    });
    p?.addEventListener('change', () => updateBlock({[k]: p.value}));
  });
  corp.querySelectorAll('[data-pad]').forEach(el => el.addEventListener('input', () => {
    const v = num(el.value, 0);
    const a = corp.querySelector(`[data-arata="_${el.dataset.pad}"]`); if (a) a.textContent = String(v);
    updateBlock(el.dataset.pad === 'v' ? {padding_top: v, padding_bottom: v} : {padding_left: v, padding_right: v}, true);
  }));
  // Poza: tragerea, alegerea din calculator, galeria.
  corp.querySelectorAll('[data-drop-poza]').forEach(zona => legaZonaPoza(zona, url => updateBlock({[zona.dataset.dropPoza]: url})));
  corp.querySelectorAll('[data-alege-galerie]').forEach(btn => btn.addEventListener('click', e => { e.stopPropagation(); ebOpenImgModal(null, btn.dataset.alegeGalerie); }));
  corp.querySelector('[data-logo-site]')?.addEventListener('click', () => updateBlock({image_url: ''}));
  // Meniul
  corp.querySelectorAll('[data-item]').forEach(el => el.addEventListener('input', () => {
    const items = JSON.parse(JSON.stringify(b.items || []));
    items[+el.dataset.item][el.dataset.ik] = el.value;
    updateBlock({items}, true);
  }));
  corp.querySelectorAll('[data-item-mut]').forEach(btn => btn.addEventListener('click', () => {
    const items = JSON.parse(JSON.stringify(b.items || []));
    const j = +btn.dataset.itemMut, k = j + (+btn.dataset.dir);
    if (k < 0 || k >= items.length) return;
    [items[j], items[k]] = [items[k], items[j]];
    updateBlock({items});
  }));
  corp.querySelectorAll('[data-item-sterge]').forEach(btn => btn.addEventListener('click', () => updateBlock({items: (b.items || []).filter((_, j) => j !== +btn.dataset.itemSterge)})));
  corp.querySelector('[data-adauga-cat]')?.addEventListener('click', () => {
    const id = num(corp.querySelector('[data-cat-noua]').value, 0);
    const c = (D.categorii || []).find(x => x.id === id);
    if (c) updateBlock({items: [...(b.items || []), {label: c.name, url: c.url, category_id: c.id}]});
  });
  corp.querySelector('[data-adauga-link]')?.addEventListener('click', () => updateBlock({items: [...(b.items || []), {label: 'Link nou', url: '/', category_id: 0}]}));
  // Produsele alese
  corp.querySelectorAll('[data-prod-mut]').forEach(btn => btn.addEventListener('click', () => {
    const p = JSON.parse(JSON.stringify(b.produse || []));
    const j = +btn.dataset.prodMut, k = j + (+btn.dataset.dir);
    if (k < 0 || k >= p.length) return;
    [p[j], p[k]] = [p[k], p[j]];
    updateBlock({produse: p});
  }));
  corp.querySelectorAll('[data-prod-sterge]').forEach(btn => btn.addEventListener('click', () => updateBlock({produse: (b.produse || []).filter((_, j) => j !== +btn.dataset.prodSterge)})));
  const cauta = corp.querySelector('[data-cauta-produs]');
  const rezultate = corp.querySelector('[data-rezultate-produse]');
  if (cauta && rezultate) {
    const arata = items => {
      const avute = new Set((b.produse || []).map(p => p.id));
      rezultate.innerHTML = items.length ? items.map(p => `<div class="eb-lista-rand">${pozaBuna(p.image_url) ? `<img src="${attr(p.image_url)}" alt="">` : '<img alt="">'}<span class="eb-lista-text">${esc(p.name)}${D.cuMagazin && Number(p.price) > 0 ? `<small>${esc(lei(Number(p.price)))}</small>` : ''}</span><button type="button" class="eb-mic" data-adauga-prod="${p.id}" ${avute.has(p.id) || (b.produse||[]).length >= 12 ? 'disabled' : ''}>${avute.has(p.id) ? 'Ales' : 'Adaugă'}</button></div>`).join('') : '<span class="eb-nota">Niciun produs găsit.</span>';
      rezultate.querySelectorAll('[data-adauga-prod]').forEach(btn => btn.addEventListener('click', () => {
        const p = items.find(x => x.id === +btn.dataset.adaugaProd);
        if (p) updateBlock({produse: [...(b.produse || []), {id:p.id, name:p.name, image_url:p.image_url, url:p.url, price:p.price, old_price:p.old_price}]});
        setTimeout(() => document.querySelector('#eb-props-body [data-cauta-produs]')?.focus(), 0);
      }));
    };
    const cere = () => {
      const q = cauta.value.trim();
      clearTimeout(cautareProduse);
      cautareProduse = setTimeout(() => {
        fetch('/admin/emails/builder/produse?q=' + encodeURIComponent(q), {credentials:'same-origin', headers:{'Accept':'application/json'}})
          .then(r => r.json()).then(d => arata(d && Array.isArray(d.items) ? d.items : [])).catch(() => { rezultate.innerHTML = '<span class="eb-nota">Nu am putut căuta. Încearcă din nou.</span>'; });
      }, 220);
    };
    cauta.value = textCautareProduse;
    cauta.addEventListener('input', () => { textCautareProduse = cauta.value; cere(); });
    cere();
  }
  // Rețelele sociale
  corp.querySelectorAll('[data-social]').forEach(el => el.addEventListener(el.tagName === 'SELECT' ? 'change' : 'input', () => {
    const links = JSON.parse(JSON.stringify(b.links || []));
    links[+el.dataset.social][el.dataset.sk] = el.value;
    updateBlock({links}, el.tagName !== 'SELECT');
  }));
  corp.querySelectorAll('[data-social-sterge]').forEach(btn => btn.addEventListener('click', () => updateBlock({links: (b.links || []).filter((_, j) => j !== +btn.dataset.socialSterge)})));
  corp.querySelector('[data-social-adauga]')?.addEventListener('click', () => updateBlock({links: [...(b.links || []), {platform:'facebook', url:''}]}));
  // Secțiunile
  corp.querySelectorAll('[data-alege-sub]').forEach(btn => btn.addEventListener('click', () => { const [ci, cbi] = btn.dataset.alegeSub.split('.').map(Number); selecteaza({i: sel.i, ci, cbi}, true); }));
  corp.querySelectorAll('[data-col-adauga]').forEach(btn => btn.addEventListener('click', () => {
    const ci = +btn.dataset.colAdauga;
    addInColoana(sel.i, ci, corp.querySelector(`[data-col-tip="${ci}"]`).value);
  }));
}

/* ═══════════════════════════════════════════════════════════
   POZELE: încărcarea în galerie (aceeași rută și verificare ca Galerie)
═══════════════════════════════════════════════════════════ */
const MARIME_MAXIMA = 15 * 1024 * 1024;
async function urcaPoze(fisiere) {
  const bune = [...fisiere].filter(f => /^image\/(jpeg|png|webp|gif)$/.test(f.type));
  if (!bune.length) throw new Error('Doar poze JPG, PNG, WebP sau GIF.');
  const mare = bune.find(f => f.size > MARIME_MAXIMA);
  if (mare) throw new Error('Poza „' + (mare.name || 'din clipboard') + '” e prea mare (cel mult 15 MB).');
  const fd = new FormData();
  fd.append('raspuns', 'json');
  bune.forEach((f, k) => fd.append('image_files[]', f, f.name || ('poza-' + Date.now() + '-' + k + '.' + (f.type.split('/')[1] || 'png'))));
  const r = await fetch('/admin/gallery/bulk-upload', {method:'POST', body:fd, credentials:'same-origin', headers:{'X-CSRF-Token': D.csrf || '', 'Accept':'application/json'}});
  const d = await r.json().catch(() => null);
  if (!r.ok || !d || !d.ok || !Array.isArray(d.imagini) || !d.imagini.length) throw new Error((d && d.mesaj) || 'Poza nu a putut fi încărcată.');
  const grila = document.getElementById('eb-gallery-grid');
  document.getElementById('eb-gallery-gol')?.remove();
  d.imagini.forEach(im => {
    if (!grila) return;
    const btn = document.createElement('button');
    btn.type = 'button'; btn.className = 'eb-gallery-img'; btn.dataset.url = im.url; btn.title = im.title || ''; btn.dataset.searchMatch = '1';
    const img = document.createElement('img'); img.src = im.url; img.alt = im.title || ''; btn.appendChild(img);
    grila.prepend(btn);
  });
  return d.imagini;
}
/** Zona „Trage poza aici”: tragerea unui fișier, alegerea din calculator, Enter / Space. */
function legaZonaPoza(zona, gata) {
  const input = zona.querySelector('input[type=file]');
  const stare = zona.querySelector('.eb-drop-stare');
  const spune = (t, eroare) => { if (stare) { stare.textContent = t; stare.classList.toggle('is-eroare', !!eroare); } };
  const urca = async fisiere => {
    if (!fisiere || !fisiere.length) return;
    spune('Se încarcă…');
    try { const im = await urcaPoze(fisiere); spune('Gata: poza e în galerie.'); gata(im[0].url, im); }
    catch (e) { spune(e.message, true); }
  };
  zona.addEventListener('click', e => { if (e.target.closest('[data-alege-galerie]')) return; if (e.target.closest('[data-alege-fisier]') || e.target === zona || e.target.tagName === 'STRONG') input?.click(); });
  zona.addEventListener('keydown', e => { if ((e.key === 'Enter' || e.key === ' ') && e.target === zona) { e.preventDefault(); input?.click(); } });
  input?.addEventListener('change', () => { urca(input.files); input.value = ''; });
  zona.addEventListener('dragover', e => { if ([...(e.dataTransfer?.types || [])].includes('Files')) { e.preventDefault(); zona.classList.add('is-peste'); } });
  zona.addEventListener('dragleave', () => zona.classList.remove('is-peste'));
  zona.addEventListener('drop', e => { e.preventDefault(); zona.classList.remove('is-peste'); urca(e.dataTransfer.files); });
  zona._urca = urca;
}
// Lipirea unei poze (Ctrl+V): în fereastra „Alege imagine”, sau pe un bloc Imagine / Logo ales (în afara câmpurilor de scris).
document.addEventListener('paste', e => {
  const fisiere = [...((e.clipboardData && e.clipboardData.files) || [])].filter(f => /^image\//.test(f.type));
  if (!fisiere.length) return;
  const modal = document.getElementById('eb-img-modal');
  if (modal && modal.style.display !== 'none') { e.preventDefault(); document.getElementById('eb-img-drop')?._urca(fisiere); return; }
  const tinta = document.activeElement;
  if (tinta && (tinta.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(tinta.tagName))) return;
  const b = blocAles();
  if (!b || !['image','logo','video'].includes(b.type) || !D.poateModifica) return;
  e.preventDefault();
  const zona = document.querySelector('#eb-props-body [data-drop-poza]');
  if (zona && zona._urca) zona._urca(fisiere);
});

/* ═══════════════════════════════════════════════════════════
   PALETA: clic (după blocul ales) sau tragere; căutarea
═══════════════════════════════════════════════════════════ */
document.querySelectorAll('.eb-block-btn[data-block-type]').forEach(btn => {
  btn.addEventListener('click', () => {
    if (!D.poateModifica) return;
    const t = btn.dataset.blockType;
    // Cu un bloc dintr-o coloană ales, un bloc potrivit intră în aceeași coloană.
    if (sel && sel.ci !== undefined && IN_COLOANA.includes(t)) { addInColoana(sel.i, sel.ci, t); return; }
    addBlock(t, sel && !sel.subsol ? sel.i + 1 : blocks.length);
  });
  btn.addEventListener('dragstart', e => {
    dragState = {source:'palette', type: btn.dataset.blockType};
    e.dataTransfer.effectAllowed = 'copy';
    try { e.dataTransfer.setData('text/plain', btn.dataset.blockType); } catch (err) {}
  });
  btn.addEventListener('dragend', () => { dragState = null; });
});
document.getElementById('eb-cauta-bloc')?.addEventListener('input', e => {
  const q = e.target.value.trim().toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
  document.querySelectorAll('.eb-palette .eb-grup').forEach(g => {
    let vizibile = 0;
    g.querySelectorAll('.eb-block-btn').forEach(b => {
      const text = (b.dataset.cauta || '').normalize('NFD').replace(/[̀-ͯ]/g, '');
      const da = !q || text.includes(q);
      b.hidden = !da; if (da) vizibile++;
    });
    g.hidden = vizibile === 0;
    if (q && g.tagName === 'DETAILS' && vizibile) g.open = true;
  });
});

/* ═══════════════════════════════════════════════════════════
   EDITEZ / DESKTOP / MOBIL
═══════════════════════════════════════════════════════════ */
document.querySelectorAll('.eb-preview-tabs button[data-preview]').forEach(btn => {
  btn.addEventListener('click', () => {
    inchideEditarea(true);
    previewMode = btn.dataset.preview;
    document.querySelectorAll('.eb-preview-tabs button').forEach(b => { b.classList.toggle('active', b === btn); b.setAttribute('aria-pressed', b === btn ? 'true' : 'false'); });
    applyPreviewMode();
  });
});

function applyPreviewMode() {
  const canvasScroll  = document.getElementById('eb-canvas-scroll');
  const previewPane   = document.getElementById('eb-preview-pane');
  if(previewMode === 'edit') {
    if(canvasScroll) canvasScroll.hidden = false;
    if(previewPane)  previewPane.hidden = true;
    ebPreviewCerere++;
  } else {
    if(canvasScroll) canvasScroll.hidden = true;
    if(previewPane)  previewPane.hidden = false;
    // Desktop = 680 px, lățimea emailului (.nl-card): sub 641 px emailul își pune singur mărimile de telefon (media query).
    loadPreview(previewMode === 'mobile' ? 375 : 680);
  }
}

/* Previzualizările sunt izolate (sandbox="allow-scripts", fără allow-same-origin: cadrul are o origine opacă; N1a,
   docs/SECURITATE.md), deci pagina nu le mai poate citi documentul. Înălțimea o trimite cadrul, printr-un mesaj (scriptul
   de mai jos, pus la sfârșitul emailului); pagina primește doar mesajele propriilor cadre.
   Înălțimea e a conținutului (body), nu documentElement.scrollHeight: acela e cel puțin înălțimea cadrului, deci fiecare
   previzualizare adăuga 10 px și cadrul nu se mai micșora. Se trimite la fiecare schimbare de mărime (ResizeObserver): la
   prima așezare (un cadru încărcat înainte să fie așezat trimitea 0), după imagini și la altă lățime. */
const EB_SCRIPT_INALTIME = '<script>(function(){var o=' + JSON.stringify(window.location.origin) + ',u=0;'
  + 'function t(){var b=document.body;if(!b)return;var s=getComputedStyle(b);'
  + 'var h=Math.ceil(Math.max(b.scrollHeight,b.getBoundingClientRect().height)+(parseFloat(s.marginTop)||0)+(parseFloat(s.marginBottom)||0));'
  + 'if(h>0&&h!==u){u=h;parent.postMessage({ax:"eb-inaltime",h:h},o);}}'
  + 'if(window.ResizeObserver&&document.body){new ResizeObserver(t).observe(document.body);}'
  + 'window.addEventListener("load",t);window.addEventListener("resize",t);t();})();<\/script>';
window.addEventListener('message', (e) => {
  if (e.origin !== 'null' || !e.data || e.data.ax !== 'eb-inaltime') return;
  const h = Number(e.data.h);
  // Previzualizarea builderului și pe cea a șablonului ales (pasul 2 din „Alege un șablon”).
  const cadru = ['eb-preview-iframe', 'eb-sab-iframe'].map(id => document.getElementById(id)).find(c => c && e.source === c.contentWindow);
  if (cadru && Number.isFinite(h) && h > 0 && h < 200000) cadru.style.height = h + 'px';
});

/* Fiecare previzualizare primește un cadru NOU, pus în pagină vizibil, și abia apoi emailul (srcdoc). Înainte, același
   cadru izolat era ascuns (display:none) la fiecare clic și reîncărcat cât era ascuns: prima previzualizare de după
   încărcarea paginii mergea, următoarele (Mobil, din nou Desktop) puteau rămâne un chenar alb gol, până la o reîncărcare a
   paginii („Salvează”). Un cadru nou nu păstrează nimic de la previzualizarea de dinainte (nici înălțimea). */
function ebCadruPrevizualizare(vechi, stil) {
  const cadru = document.createElement('iframe');
  cadru.id = vechi.id;
  cadru.title = vechi.title;
  cadru.setAttribute('sandbox', 'allow-scripts');
  cadru.style.cssText = stil;
  vechi.replaceWith(cadru);
  return cadru;
}

/* Răspunsul previzualizării: JSON-ul cu emailul sau un mesaj de spus omului (sesiune expirată, refuz, eroare). */
function ebCerePrevizualizare() {
  return ebPrevizualizareBlocuri(blocks, document.getElementById('eb-subject-input')?.value || '');
}
/* Aceeași cale pentru orice blocuri: emailul de pe ecran și șabloanele din „Alege un șablon” (miniaturile și pasul 2). */
function ebPrevizualizareBlocuri(lista, subject) {
  return fetch('/admin/emails/builder/preview', {
    method:'POST',
    headers:{'Content-Type':'application/x-www-form-urlencoded', 'Accept':'application/json'},
    credentials:'same-origin',
    body: 'blocks_json='+encodeURIComponent(JSON.stringify(lista))+'&subject='+encodeURIComponent(subject),
  })
  .then(r => r.json().catch(() => null).then(d => {
    if (r.ok && d && d.ok && typeof d.html === 'string') return d.html;
    throw new Error((d && (d.message || d.error)) || (r.redirected || r.status === 401 || r.status === 403
      ? 'Sesiunea a expirat sau nu ai acces. Reîncarcă pagina și încearcă din nou.'
      : 'Nu am putut genera previzualizarea. Încearcă din nou.'));
  }));
}

// Doar ultimul clic contează: un răspuns venit după alt clic (Desktop → Mobil repede) sau după „Editez” nu se mai pune.
let ebPreviewCerere = 0;
function loadPreview(width) {
  const nr = ++ebPreviewCerere;
  const loading = document.getElementById('eb-preview-loading');
  const iframe  = document.getElementById('eb-preview-iframe');
  const frame   = document.getElementById('eb-preview-frame');

  if(loading) { loading.textContent = 'Se generează previzualizarea...'; loading.style.display = ''; }
  if(iframe)  iframe.style.display  = 'none';
  if(frame) {
    frame.style.width = (width + 2) + 'px';
    frame.classList.toggle('mobile-preview', width <= 400);
  }

  ebCerePrevizualizare()
  .then(html => {
    if(nr !== ebPreviewCerere || previewMode === 'edit') return;
    const vechi = document.getElementById('eb-preview-iframe');
    if(!vechi) return;
    if(loading) loading.style.display = 'none';
    ebCadruPrevizualizare(vechi, `width:${width}px;height:600px;`).srcdoc = html + EB_SCRIPT_INALTIME;
  })
  .catch(err => {
    if(nr !== ebPreviewCerere || !loading) return;
    loading.textContent = err && err.message ? err.message : 'Eroare la generarea previzualizării.';
    loading.style.display = '';
  });
}

/* ═══════════════════════════════════════════════════════════
   ȘABLOANELE: „Alege un șablon”
   Pasul 1, galeria: fiecare card are miniatura șablonului = emailul randat de server (aceeași cale ca Desktop / Mobil),
   micșorat, într-un cadru izolat fără scripturi (sandbox=""), încărcat doar când cardul ajunge pe ecran; grupurile
   Toate / Magazin / Simple și căutarea. Pasul 2: previzualizarea mare a șablonului ales, Desktop / Mobil ca în builder,
   „← Înapoi la șabloane” și „Folosește acest șablon”. Peste un email cu conținut, întrebarea „Continui?” e în fereastră;
   alegerea intră în istoric (Anulează / Ctrl+Z o scoate). Blocurile puse sunt exact cele de până acum.
═══════════════════════════════════════════════════════════ */
// Șabloanele simple (30 nov 2026, refăcute): culorile lor (verde, nu ale magazinului), poze de exemplu de înlocuit
// (POZE_EXEMPLU), poze cu lățimea în pixeli și butoane în tabel pentru Outlook (`outlook`). „Email comandă” e cel de dinainte.
const EB_STARTERI = {
  blank: [
    {type:'header', content:'Titlul email-ului', align:'center', font_size:30, font_size_mobile:24, background:'#2d7d5f', text_color:'#ffffff', padding_top:32, padding_bottom:32, padding_left:24, padding_right:24},
  ],
  welcome: [
    {type:'image', image_url:'/assets/img/newsletter/exemplu-logo.png', alt:'Logo-ul tău', align:'center', background:'#ffffff', width:30, link_url:'/', outlook:1, padding_top:28, padding_bottom:20},
    {type:'image', image_url:'/assets/img/newsletter/exemplu-banner.png', alt:'Bun venit', align:'center', background:'#ffffff', width:100, link_url:'/', outlook:1},
    {type:'header', content:'Bun venit!', align:'center', font_size:32, font_size_mobile:26, background:'#ffffff', text_color:'#1f3b33', padding_top:32, padding_bottom:4, padding_left:32, padding_right:32},
    {type:'text', content:'Îți mulțumim că te-ai abonat. De acum afli primul despre noutăți, oferte și sfaturi utile.\n\nScrie aici, pe scurt, ce primește un abonat de la tine și cât de des îi scrii.', align:'center', font_size:16, font_size_mobile:16, background:'#ffffff', text_color:'#1f2937', padding_top:8, padding_bottom:20, padding_left:40, padding_right:40},
    {type:'columns_3', background:'#f2f7f5', padding_top:12, padding_bottom:12, padding_left:10, padding_right:10, columns:[
      [{type:'image', image_url:'/assets/img/newsletter/exemplu-mic-1.png', alt:'Noutăți în avans', align:'center', background:'', width:100, link_url:'', border_radius:8, outlook:1},
       {type:'header', content:'Noutăți în avans', align:'left', font_size:17, font_size_mobile:18, background:'', text_color:'#1f3b33', padding_top:12},
       {type:'text', content:'Scrie aici un rând despre ce afli primul.', align:'left', font_size:14, font_size_mobile:15, background:'', text_color:'#1f2937', padding_top:4, padding_bottom:4}],
      [{type:'image', image_url:'/assets/img/newsletter/exemplu-mic-2.png', alt:'Oferte pentru abonați', align:'center', background:'', width:100, link_url:'', border_radius:8, outlook:1},
       {type:'header', content:'Oferte pentru abonați', align:'left', font_size:17, font_size_mobile:18, background:'', text_color:'#1f3b33', padding_top:12},
       {type:'text', content:'Scrie aici un rând despre ofertele tale.', align:'left', font_size:14, font_size_mobile:15, background:'', text_color:'#1f2937', padding_top:4, padding_bottom:4}],
      [{type:'image', image_url:'/assets/img/newsletter/exemplu-mic-3.png', alt:'Sfaturi utile', align:'center', background:'', width:100, link_url:'', border_radius:8, outlook:1},
       {type:'header', content:'Sfaturi utile', align:'left', font_size:17, font_size_mobile:18, background:'', text_color:'#1f3b33', padding_top:12},
       {type:'text', content:'Scrie aici un rând despre sfaturile tale.', align:'left', font_size:14, font_size_mobile:15, background:'', text_color:'#1f2937', padding_top:4, padding_bottom:4}],
    ]},
    {type:'button', label:'Descoperă produsele noastre', url:'/', align:'center', background:'#ffffff', button_color:'#2d7d5f', text_color:'#ffffff', border_radius:8, font_size:16, btn_pad_v:14, btn_pad_h:32, outlook:1, padding_top:28, padding_bottom:12},
    {type:'text', content:'Pe curând,\n<b>echipa noastră</b>', align:'center', font_size:15, font_size_mobile:15, background:'#ffffff', text_color:'#6b7280', padding_top:12, padding_bottom:32, padding_left:40, padding_right:40},
  ],
  promo: [
    {type:'text', content:'<b>OFERTĂ SPECIALĂ</b>', align:'center', font_size:13, font_size_mobile:12, background:'#1f3b33', text_color:'#fcd34d', padding_top:32, padding_bottom:0, padding_left:32, padding_right:32},
    {type:'header', content:'Reduceri de până la 30%', align:'center', font_size:36, font_size_mobile:28, background:'#1f3b33', text_color:'#ffffff', padding_top:6, padding_bottom:6, padding_left:32, padding_right:32},
    {type:'text', content:'Doar câteva zile. Scrie aici perioada ofertei.', align:'center', font_size:17, font_size_mobile:16, background:'#1f3b33', text_color:'#d1fae5', padding_top:0, padding_bottom:32, padding_left:32, padding_right:32},
    {type:'image', image_url:'/assets/img/newsletter/exemplu-banner.png', alt:'Banner promoție', align:'center', background:'#ffffff', width:100, link_url:'/', outlook:1},
    {type:'text', content:'Nu rata această ofertă! Scrie aici, pe scurt, ce intră în promoție și de ce merită.', align:'center', font_size:16, font_size_mobile:16, background:'#ffffff', text_color:'#1f2937', padding_top:28, padding_bottom:12, padding_left:40, padding_right:40},
    {type:'columns_2', background:'#ffffff', padding_top:4, padding_bottom:8, padding_left:30, padding_right:30, columns:[
      [{type:'image', image_url:'/assets/img/newsletter/exemplu-produs.png', alt:'Numele produsului', align:'center', background:'', width:100, link_url:'/', border_radius:10, outlook:1},
       {type:'header', content:'Numele produsului', align:'center', font_size:18, font_size_mobile:18, background:'', text_color:'#1f2937', padding_top:12},
       {type:'text', content:'<s>199,00 lei</s>  <b><span style="color:#dc2626">149,00 lei</span></b>', align:'center', font_size:16, font_size_mobile:16, background:'', text_color:'#6b7280', padding_top:4, padding_bottom:4},
       {type:'button', label:'Vezi oferta', url:'/', align:'center', background:'', button_color:'#1f3b33', text_color:'#ffffff', border_radius:8, font_size:14, btn_pad_v:10, btn_pad_h:20, outlook:1, padding_top:6, padding_bottom:8}],
      [{type:'image', image_url:'/assets/img/newsletter/exemplu-produs-2.png', alt:'Numele produsului', align:'center', background:'', width:100, link_url:'/', border_radius:10, outlook:1},
       {type:'header', content:'Numele produsului', align:'center', font_size:18, font_size_mobile:18, background:'', text_color:'#1f2937', padding_top:12},
       {type:'text', content:'<s>89,00 lei</s>  <b><span style="color:#dc2626">69,00 lei</span></b>', align:'center', font_size:16, font_size_mobile:16, background:'', text_color:'#6b7280', padding_top:4, padding_bottom:4},
       {type:'button', label:'Vezi oferta', url:'/', align:'center', background:'', button_color:'#1f3b33', text_color:'#ffffff', border_radius:8, font_size:14, btn_pad_v:10, btn_pad_h:20, outlook:1, padding_top:6, padding_bottom:8}],
    ]},
    {type:'button', label:'Cumpără acum', url:'/', align:'center', background:'#ffffff', button_color:'#dc2626', text_color:'#ffffff', border_radius:8, font_size:17, btn_pad_v:15, btn_pad_h:36, outlook:1, padding_top:16, padding_bottom:20},
    {type:'text', content:'Oferta e valabilă în limita stocului. Scrie aici condițiile ofertei.', align:'center', font_size:13, font_size_mobile:13, background:'#ffffff', text_color:'#6b7280', padding_top:0, padding_bottom:32, padding_left:40, padding_right:40},
  ],
  newsletter: [
    {type:'image', image_url:'/assets/img/newsletter/exemplu-logo.png', alt:'Logo-ul tău', align:'center', background:'#ffffff', width:26, link_url:'/', outlook:1, padding_top:28, padding_bottom:8},
    {type:'text', content:'<b>EDIȚIA LUNII</b>', align:'center', font_size:13, font_size_mobile:12, background:'#ffffff', text_color:'#2d7d5f', padding_top:16, padding_bottom:0, padding_left:40, padding_right:40},
    {type:'header', content:'Newsletter lunar', align:'center', font_size:32, font_size_mobile:26, background:'#ffffff', text_color:'#1f3b33', padding_top:4, padding_bottom:6, padding_left:32, padding_right:32},
    {type:'text', content:'Salutare!\n\nScrie aici, pe scurt, ce găsește cititorul în ediția de luna aceasta.', align:'center', font_size:16, font_size_mobile:16, background:'#ffffff', text_color:'#1f2937', padding_top:6, padding_bottom:20, padding_left:40, padding_right:40},
    {type:'image', image_url:'/assets/img/newsletter/exemplu-articol.png', alt:'Coperta articolului', align:'center', background:'#ffffff', width:100, link_url:'/', border_radius:12, outlook:1, padding_left:32, padding_right:32},
    {type:'header', content:'Titlul articolului', align:'left', font_size:24, font_size_mobile:21, background:'#ffffff', text_color:'#1f3b33', padding_top:20, padding_bottom:0, padding_left:32, padding_right:32},
    {type:'text', content:'Scrie aici o descriere scurtă a articolului sau a produsului: 2–3 fraze care fac cititorul curios.', align:'left', font_size:16, font_size_mobile:16, background:'#ffffff', text_color:'#1f2937', padding_top:8, padding_bottom:4, padding_left:32, padding_right:32},
    {type:'button', label:'Citește mai mult', url:'/', align:'left', background:'#ffffff', button_color:'#2d7d5f', text_color:'#ffffff', border_radius:8, font_size:15, btn_pad_v:12, btn_pad_h:24, outlook:1, padding_top:12, padding_bottom:28, padding_left:32, padding_right:32},
    {type:'divider', background:'#ffffff', color:'#e5e7eb', width:100, thickness:1, padding_left:32, padding_right:32},
    {type:'columns_2', background:'#ffffff', padding_top:16, padding_bottom:12, padding_left:30, padding_right:30, columns:[
      [{type:'image', image_url:'/assets/img/newsletter/exemplu-mic-2.png', alt:'Coperta articolului', align:'center', background:'', width:100, link_url:'/', border_radius:8, outlook:1},
       {type:'header', content:'Titlul articolului', align:'left', font_size:18, font_size_mobile:19, background:'', text_color:'#1f3b33', padding_top:12},
       {type:'text', content:'Scrie aici o descriere scurtă.', align:'left', font_size:14, font_size_mobile:15, background:'', text_color:'#1f2937', padding_top:4, padding_bottom:2},
       {type:'button', label:'Citește', url:'/', align:'left', background:'', button_color:'#2d7d5f', text_color:'#ffffff', border_radius:8, font_size:14, btn_pad_v:9, btn_pad_h:18, outlook:1, padding_top:8, padding_bottom:6}],
      [{type:'image', image_url:'/assets/img/newsletter/exemplu-mic-3.png', alt:'Coperta articolului', align:'center', background:'', width:100, link_url:'/', border_radius:8, outlook:1},
       {type:'header', content:'Titlul articolului', align:'left', font_size:18, font_size_mobile:19, background:'', text_color:'#1f3b33', padding_top:12},
       {type:'text', content:'Scrie aici o descriere scurtă.', align:'left', font_size:14, font_size_mobile:15, background:'', text_color:'#1f2937', padding_top:4, padding_bottom:2},
       {type:'button', label:'Citește', url:'/', align:'left', background:'', button_color:'#2d7d5f', text_color:'#ffffff', border_radius:8, font_size:14, btn_pad_v:9, btn_pad_h:18, outlook:1, padding_top:8, padding_bottom:6}],
    ]},
    {type:'quote', content:'Un citat scurt sau părerea unui client.', author:'Numele clientului', align:'left', background:'#f2f7f5', text_color:'#1f3b33', border_color:'#2d7d5f', font_size:17, padding_top:18, padding_bottom:18, padding_left:28, padding_right:28},
    {type:'text', content:'Pe curând,\n<b>echipa noastră</b>', align:'center', font_size:15, font_size_mobile:15, background:'#ffffff', text_color:'#6b7280', padding_top:24, padding_bottom:32, padding_left:40, padding_right:40},
  ],
  order: [
    {type:'header', content:'Confirmare comandă', align:'center', font_size:28, font_size_mobile:22, background:'#2d7d5f', text_color:'#ffffff'},
    {type:'spacer', height:16, background:'#ffffff'},
    {type:'text', content:'Dragă {{customer_name}},\n\nComanda ta #{{order_number}} a fost primită cu succes. Mulțumim!', align:'left', font_size:16, font_size_mobile:14, background:'#ffffff', text_color:'#333333'},
    {type:'divider', background:'#ffffff', color:'#e5e7eb', width:100, thickness:1},
    {type:'text', content:'{{order_items_html}}', align:'left', font_size:14, font_size_mobile:13, background:'#f9fafb', text_color:'#374151'},
    {type:'divider', background:'#ffffff', color:'#e5e7eb', width:100, thickness:1},
    {type:'text', content:'Total: {{order_total}}', align:'right', font_size:16, font_size_mobile:15, background:'#ffffff', text_color:'#111827'},
    {type:'spacer', height:12, background:'#ffffff'},
    {type:'button', label:'Vezi comanda', url:'{{order_action_url}}', align:'center', background:'#ffffff', button_color:'#2d7d5f', text_color:'#ffffff', border_radius:6},
    {type:'spacer', height:16, background:'#ffffff'},
  ],
  simple: [
    {type:'image', image_url:'/assets/img/newsletter/exemplu-logo.png', alt:'Logo-ul tău', align:'left', background:'#ffffff', width:26, link_url:'/', outlook:1, padding_top:32, padding_bottom:8, padding_left:40, padding_right:40},
    {type:'header', content:'Titlu email', align:'left', font_size:28, font_size_mobile:24, background:'#ffffff', text_color:'#1f2937', padding_top:20, padding_bottom:4, padding_left:40, padding_right:40},
    {type:'text', content:'Scrie conținutul tău principal aici. Un email simplu, ca o scrisoare: câteva paragrafe scurte și un singur îndemn.', align:'left', font_size:16, font_size_mobile:16, background:'#ffffff', text_color:'#333333', padding_top:12, padding_bottom:8, padding_left:40, padding_right:40},
    {type:'button', label:'Află mai multe', url:'/', align:'left', background:'#ffffff', button_color:'#2d7d5f', text_color:'#ffffff', border_radius:8, font_size:15, btn_pad_v:12, btn_pad_h:24, outlook:1, padding_top:12, padding_bottom:28, padding_left:40, padding_right:40},
    {type:'divider', background:'#ffffff', color:'#e5e7eb', width:100, thickness:1, padding_left:40, padding_right:40},
    {type:'text', content:'Informații suplimentare sau footer text: programul, un telefon, o precizare.', align:'center', font_size:13, font_size_mobile:13, background:'#f9fafb', text_color:'#6b7280', padding_top:20, padding_bottom:20, padding_left:40, padding_right:40},
  ],
};
// Șabloanele magazinului și ale blogului vin de la server (NewsletterSabloane), cu produsele și articolele de acum.
function blocuriSablon(cheie) {
  cheie = String(cheie || '');
  const m = /^(magazin|blog):(.+)$/.exec(cheie);
  const tpl = m ? (D.sabloane || {})[m[2]] : EB_STARTERI[cheie];
  return Array.isArray(tpl) ? tpl : null;
}
/** Pune șablonul în locul conținutului, prin istoric (Anulează îl scoate). Fără întrebare: o pune fereastra. */
function aplicaSablon(cheie) {
  const tpl = blocuriSablon(cheie);
  if (!tpl) return false;
  inchideEditarea(false);
  pushHistory();
  blocks = JSON.parse(JSON.stringify(tpl));
  sel = null;
  render(); sync(); markDirty();
  return true;
}
/** E ceva de pierdut? Nu: un email gol, sau doar textul de exemplu al unui „Newsletter nou” neatins. */
function areContinut() {
  if (!blocks.length) return false;
  const exemplu = blocks.length === 3 && blocks[0].type === 'header' && blocks[0].content === 'Titlul Newsletter-ului'
    && blocks[1].type === 'text' && blocks[1].content === 'Scrie conținutul newsletter-ului aici.'
    && blocks[2].type === 'button' && blocks[2].label === 'Află mai multe';
  return !exemplu;
}

const sabFereastra = document.getElementById('eb-starter-modal');
const sabDialog = sabFereastra ? sabFereastra.querySelector('.eb-sab') : null;
const sabHtml = new Map();        // cheie → Promise<html> (miniatura și previzualizarea folosesc același răspuns)
let sabAles = null;               // cheia din pasul 2
let sabMod = 'desktop';
let sabCerere = 0;
let sabDeschizator = null;        // elementul care avea focusul înainte (primește focusul înapoi)
let sabObservator = null;

function sabNume(cheie) {
  const b = sabFereastra?.querySelector(`.eb-sab-alege[data-sablon="${CSS.escape(cheie)}"]`);
  return {nume: b ? b.querySelector('.eb-sab-nume').textContent : '', desc: b ? b.querySelector('.eb-sab-desc').textContent : ''};
}
function htmlSablon(cheie) {
  if (!sabHtml.has(cheie)) {
    const p = ebPrevizualizareBlocuri(blocuriSablon(cheie) || [], sabNume(cheie).nume)
      .catch(err => { sabHtml.delete(cheie); throw err; });
    sabHtml.set(cheie, p);
  }
  return sabHtml.get(cheie);
}

/* Miniaturile: câte trei cereri odată, doar pentru cardurile ajunse (aproape) pe ecran. */
const sabCoada = [];
let sabInCurs = 0;
function sabUrmatoarea() {
  while (sabInCurs < 3 && sabCoada.length) {
    const mini = sabCoada.shift();
    sabInCurs++;
    htmlSablon(mini.dataset.mini).then(html => {
      const cadru = document.createElement('iframe');
      cadru.setAttribute('sandbox', '');
      cadru.setAttribute('tabindex', '-1');
      cadru.setAttribute('aria-hidden', 'true');
      cadru.setAttribute('scrolling', 'no');
      cadru.title = 'Miniatura șablonului';
      cadru.srcdoc = html;
      mini.replaceChildren(cadru);
      mini.dataset.gata = '1';
    }).catch(() => {
      delete mini.dataset.cerut;
      const st = mini.querySelector('.eb-sab-mini-stare');
      if (st) st.textContent = 'Miniatura nu s-a încărcat';
    }).finally(() => { sabInCurs--; sabUrmatoarea(); });
  }
}
function sabCereMini(mini) {
  if (mini.dataset.cerut) return;
  mini.dataset.cerut = '1';
  sabCoada.push(mini);
  sabUrmatoarea();
}
// Scara miniaturii: lățimea cardului / 680 (emailul se randează la lățimea lui de calculator).
const sabScala = 'ResizeObserver' in window ? new ResizeObserver(intrari => {
  intrari.forEach(i => i.target.style.setProperty('--eb-sab-scala', String(i.contentRect.width / 680)));
}) : null;
function sabPornesteMiniaturile() {
  const minis = [...(sabFereastra?.querySelectorAll('.eb-sab-mini[data-mini]') || [])];
  minis.forEach(m => { if (sabScala) sabScala.observe(m); else m.style.setProperty('--eb-sab-scala', String(m.clientWidth / 680)); });
  if (!('IntersectionObserver' in window)) { minis.forEach(sabCereMini); return; }
  if (!sabObservator) {
    sabObservator = new IntersectionObserver(intrari => intrari.forEach(i => {
      if (i.isIntersecting) { sabCereMini(i.target); sabObservator.unobserve(i.target); }
    }), {root: document.getElementById('eb-sab-lista'), rootMargin: '240px 0px'});
  }
  minis.filter(m => !m.dataset.cerut).forEach(m => sabObservator.observe(m));
}

/* Grupurile și căutarea */
let sabGrup = 'toate';
const faraDiacritice = s => String(s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
function sabFiltreaza() {
  const q = faraDiacritice(document.getElementById('eb-sab-cauta')?.value.trim());
  let vizibile = 0;
  sabFereastra.querySelectorAll('.eb-sab-sectiune').forEach(sec => {
    let inSectiune = 0;
    sec.querySelectorAll('.eb-sab-card').forEach(card => {
      const ok = (sabGrup === 'toate' || card.dataset.grup === sabGrup) && (!q || faraDiacritice(card.dataset.cauta).includes(q));
      card.hidden = !ok;
      if (ok) inSectiune++;
    });
    sec.hidden = inSectiune === 0;
    vizibile += inSectiune;
  });
  document.getElementById('eb-sab-niciunul').hidden = vizibile > 0;
  sabRoving(sabCarduri().includes(document.activeElement) ? document.activeElement : null);
}
const sabCarduri = () => [...sabFereastra.querySelectorAll('.eb-sab-card:not([hidden]) .eb-sab-alege')]
  .filter(b => !b.closest('.eb-sab-sectiune')?.hidden);
// Un singur card în ordinea Tab (tabindex 0); săgețile se mută între carduri.
function sabRoving(activ) {
  const lista = sabCarduri();
  const tinta = lista.includes(activ) ? activ : lista[0];
  sabFereastra.querySelectorAll('.eb-sab-alege').forEach(b => b.setAttribute('tabindex', b === tinta ? '0' : '-1'));
}
function sabSageata(e) {
  const lista = sabCarduri();
  const k = lista.indexOf(document.activeElement);
  if (k < 0) return;
  let tinta = null;
  if (e.key === 'ArrowRight') tinta = lista[k + 1];
  else if (e.key === 'ArrowLeft') tinta = lista[k - 1];
  else if (e.key === 'Home') tinta = lista[0];
  else if (e.key === 'End') tinta = lista[lista.length - 1];
  else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    // Rândul de dedesubt / deasupra (și peste secțiuni): cardul cel mai apropiat pe orizontală.
    const r = lista[k].closest('.eb-sab-card').getBoundingClientRect();
    const jos = e.key === 'ArrowDown';
    const randuri = lista.map(b => ({b, r: b.closest('.eb-sab-card').getBoundingClientRect()}))
      .filter(x => jos ? x.r.top > r.top + 4 : x.r.top < r.top - 4);
    if (randuri.length) {
      const top = jos ? Math.min(...randuri.map(x => x.r.top)) : Math.max(...randuri.map(x => x.r.top));
      const rand = randuri.filter(x => Math.abs(x.r.top - top) < 4);
      rand.sort((a, b) => Math.abs(a.r.left - r.left) - Math.abs(b.r.left - r.left));
      tinta = rand[0].b;
    }
  } else return;
  e.preventDefault();
  if (tinta) { sabRoving(tinta); tinta.focus(); tinta.closest('.eb-sab-card').scrollIntoView({block: 'nearest'}); }
}

/* Pașii */
function sabElementeFocus() {
  return [...sabDialog.querySelectorAll('button, input, [tabindex]')].filter(el =>
    !el.disabled && el.getAttribute('tabindex') !== '-1' && el.getClientRects().length > 0 && !el.closest('[hidden]'));
}
function sabArataGaleria(focusPe) {
  sabCerere++;
  sabAles = null;
  sabDialog.dataset.pas = 'galerie';
  sabDialog.setAttribute('aria-labelledby', 'eb-starter-titlu');
  document.getElementById('eb-sab-previzualizare').hidden = true;
  document.getElementById('eb-sab-galerie').hidden = false;
  sabPornesteMiniaturile();
  const b = focusPe ? sabFereastra.querySelector(`.eb-sab-alege[data-sablon="${CSS.escape(focusPe)}"]`) : null;
  sabRoving(b);
  requestAnimationFrame(() => (b && sabCarduri().includes(b) ? b : sabCarduri()[0] || sabElementeFocus()[0])?.focus());
}
function sabArataPreviz(cheie) {
  if (!blocuriSablon(cheie)) return;
  sabAles = cheie;
  const {nume, desc} = sabNume(cheie);
  document.getElementById('eb-sab-titlu').textContent = nume;
  document.getElementById('eb-sab-descriere').textContent = desc;
  sabDialog.dataset.pas = 'previzualizare';
  sabDialog.setAttribute('aria-labelledby', 'eb-sab-titlu');
  document.getElementById('eb-sab-galerie').hidden = true;
  document.getElementById('eb-sab-previzualizare').hidden = false;
  sabIntrebare(false);
  // Pe un ecran îngust (telefon), direct Mobil: emailul de 680 px nu încape.
  sabSchimbaMod(sabDialog.getBoundingClientRect().width < 760 ? 'mobile' : 'desktop');
  requestAnimationFrame(() => document.getElementById('eb-sab-foloseste')?.focus());
}
function sabSchimbaMod(mod) {
  sabMod = mod;
  sabFereastra.querySelectorAll('[data-sab-mod]').forEach(b => {
    const ales = b.dataset.sabMod === mod;
    b.classList.toggle('active', ales);
    b.setAttribute('aria-pressed', ales ? 'true' : 'false');
  });
  const latime = mod === 'mobile' ? 375 : 680;
  const nr = ++sabCerere;
  const cadruExt = document.getElementById('eb-sab-cadru');
  const incarcare = document.getElementById('eb-sab-incarcare');
  const vechi = document.getElementById('eb-sab-iframe');
  cadruExt.style.width = (latime + 2) + 'px';
  cadruExt.classList.toggle('mobile-preview', latime <= 400);
  incarcare.textContent = 'Se generează previzualizarea…';
  incarcare.style.display = '';
  vechi.style.display = 'none';
  const cheie = sabAles;
  htmlSablon(cheie).then(html => {
    if (nr !== sabCerere || sabAles !== cheie) return;
    incarcare.style.display = 'none';
    // Un cadru nou la fiecare schimbare (ca Desktop / Mobil din builder), cu înălțimea trimisă de email.
    ebCadruPrevizualizare(document.getElementById('eb-sab-iframe'), `width:${latime}px;height:600px;`).srcdoc = html + EB_SCRIPT_INALTIME;
  }).catch(err => {
    if (nr !== sabCerere) return;
    incarcare.textContent = err && err.message ? err.message : 'Nu am putut genera previzualizarea.';
  });
}
function sabIntrebare(arata) {
  document.getElementById('eb-sab-intrebare').hidden = !arata;
  document.getElementById('eb-sab-actiuni').hidden = arata;
  if (arata) requestAnimationFrame(() => document.getElementById('eb-sab-renunta')?.focus());
}
function sabFoloseste(faraIntrebare) {
  const cheie = sabAles;
  if (!cheie) return;
  if (!faraIntrebare && areContinut()) { sabIntrebare(true); return; }
  const {nume} = sabNume(cheie);
  if (!aplicaSablon(cheie)) return;
  ebCloseStarterModal();
  arataToast('Am pus șablonul „' + nume + '”.', true);
}

let toastCeas = null;
function arataToast(text, cuAnuleaza) {
  const t = document.getElementById('eb-toast');
  if (!t) return;
  document.getElementById('eb-toast-text').textContent = text;
  document.getElementById('eb-toast-anuleaza').hidden = !cuAnuleaza;
  t.hidden = false;
  clearTimeout(toastCeas);
  toastCeas = setTimeout(() => { t.hidden = true; }, 8000);
}
document.getElementById('eb-toast-anuleaza')?.addEventListener('click', () => {
  document.getElementById('eb-toast').hidden = true;
  undo();
  focusBloc();
});

window.ebShowStarterModal = function() {
  if (!sabFereastra) return;
  if (sabFereastra.style.display === 'flex') return;
  sabDeschizator = document.activeElement && document.activeElement !== document.body ? document.activeElement : null;
  inchideEditarea(true);
  sabFereastra.style.display = 'flex';
  document.getElementById('eb-toast').hidden = true;
  sabArataGaleria(null);
};
window.ebCloseStarterModal = function() {
  if (!sabFereastra || sabFereastra.style.display === 'none') return;
  sabFereastra.style.display = 'none';
  sabCerere++;
  sabAles = null;
  const inapoi = sabDeschizator && document.body.contains(sabDeschizator) && sabDeschizator.getClientRects().length ? sabDeschizator : null;
  sabDeschizator = null;
  if (inapoi) inapoi.focus(); else focusBloc();
};
/** Pune un șablon direct (fără fereastră și fără întrebare; ca orice schimbare, prin istoric). */
window.ebApplyStarter = function(preset) {
  if (aplicaSablon(preset)) ebCloseStarterModal();
};

if (sabFereastra) {
  let apasatInauntru = false;
  sabFereastra.addEventListener('mousedown', e => { apasatInauntru = e.target !== sabFereastra; });
  sabFereastra.addEventListener('click', e => {
    if (e.target === sabFereastra && !apasatInauntru) { ebCloseStarterModal(); return; }
    if (e.target.closest('[data-sab-inchide]')) { ebCloseStarterModal(); return; }
    const card = e.target.closest('.eb-sab-alege');
    if (card) { sabArataPreviz(card.dataset.sablon); return; }
    const grup = e.target.closest('[data-sab-grup]');
    if (grup) { sabAlegeGrup(grup); return; }
    const mod = e.target.closest('[data-sab-mod]');
    if (mod) { sabSchimbaMod(mod.dataset.sabMod); return; }
    if (e.target.closest('#eb-sab-inapoi')) { sabArataGaleria(sabAles); return; }
    if (e.target.closest('#eb-sab-foloseste')) { sabFoloseste(false); return; }
    if (e.target.closest('#eb-sab-renunta')) { sabIntrebare(false); requestAnimationFrame(() => document.getElementById('eb-sab-foloseste')?.focus()); return; }
    if (e.target.closest('#eb-sab-inlocuieste')) { sabFoloseste(true); }
  });
  sabFereastra.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
      e.preventDefault();
      if (!document.getElementById('eb-sab-intrebare').hidden) { sabIntrebare(false); document.getElementById('eb-sab-foloseste')?.focus(); return; }
      ebCloseStarterModal();
      return;
    }
    if (e.key === 'Tab') {
      // Focusul rămâne în fereastră.
      const el = sabElementeFocus();
      if (!el.length) return;
      const k = el.indexOf(document.activeElement);
      if (e.shiftKey && k <= 0) { e.preventDefault(); el[el.length - 1].focus(); }
      else if (!e.shiftKey && (k === el.length - 1 || k < 0)) { e.preventDefault(); el[0].focus(); }
      return;
    }
    if (e.target.closest('.eb-sab-alege')) { sabSageata(e); return; }
    const tab = e.target.closest('[data-sab-grup]');
    if (tab && (e.key === 'ArrowRight' || e.key === 'ArrowLeft' || e.key === 'Home' || e.key === 'End')) {
      e.preventDefault();
      const taburi = [...sabFereastra.querySelectorAll('[data-sab-grup]')];
      const k = taburi.indexOf(tab);
      const nou = e.key === 'Home' ? taburi[0] : e.key === 'End' ? taburi[taburi.length - 1]
        : taburi[(k + (e.key === 'ArrowRight' ? 1 : -1) + taburi.length) % taburi.length];
      sabAlegeGrup(nou);
      nou.focus();
    }
  });
  document.getElementById('eb-sab-cauta')?.addEventListener('input', sabFiltreaza);
}
function sabAlegeGrup(tab) {
  sabGrup = tab.dataset.sabGrup;
  sabFereastra.querySelectorAll('[data-sab-grup]').forEach(t => {
    const ales = t === tab;
    t.setAttribute('aria-selected', ales ? 'true' : 'false');
    t.setAttribute('tabindex', ales ? '0' : '-1');
  });
  sabFiltreaza();
  sabPornesteMiniaturile();
}

/* ═══════════════════════════════════════════════════════════
   VIDEO
═══════════════════════════════════════════════════════════ */
/**
 * Ia titlul și coperta unui link video de la TikTok / YouTube / Vimeo.
 *
 * Serverul întreabă furnizorul și descarcă imaginea la noi: adresele de
 * copertă ale TikTok expiră și sunt blocate de pe alte site-uri, deci una
 * legată direct ar arăta ruptă în inbox peste câteva zile.
 */
window.ebVideoLookup = async function() {
  const b = blocAles();
  if(!b || b.type !== 'video') return;
  const stare = document.getElementById('eb-video-status');
  const spune = (text, eroare) => {
    if(!stare) return;
    stare.textContent = text;
    stare.style.color = eroare ? '#dc2626' : '#6b7280';
  };
  const url = String(b.video_url||'').trim();
  if(url === '') { spune('Lipește întâi linkul videoclipului.', true); return; }
  spune('Caut videoclipul…', false);
  try {
    const date = new FormData();
    date.append('url', url);
    const raspuns = await fetch('/admin/emails/builder/video-lookup', {method:'POST', body:date, credentials:'same-origin'});
    const d = await raspuns.json();
    if(!d || d.ok !== true) { spune(d?.error || 'Nu am putut lua datele videoclipului.', true); return; }
    pushHistory();
    if(d.thumbnail_url) b.thumbnail_url = d.thumbnail_url;
    b.provider = d.provider || '';
    // Titlul și eticheta se completează doar dacă n-a scris deja omul altceva.
    if(!String(b.title||'').trim() && d.title) b.title = d.title;
    if(!String(b.label||'').trim() || b.label === '▶ Vezi videoclipul') {
      b.label = d.provider_label ? ('▶ Vezi pe ' + d.provider_label) : '▶ Vezi videoclipul';
    }
    render(); sync(); markDirty();
    spune(
      d.thumbnail_url
        ? (d.thumbnail_local ? 'Gata: coperta e salvată la noi.' : 'Gata, dar coperta a rămas la furnizor — pune una din galerie dacă vrei să fie sigură.')
        : 'Link recunoscut, dar fără copertă. Alege una din galerie.',
      false
    );
  } catch (e) {
    spune('Nu am putut contacta serverul. Încearcă din nou.', true);
  }
};

/* ═══════════════════════════════════════════════════════════
   ALEGE IMAGINE (galeria, adresa, încărcarea)
═══════════════════════════════════════════════════════════ */
let imgPickKey = 'image_url';
let imgPickCb = null;
let imgPickFocus = null;
window.ebOpenImgModal = function(_blockIndex, propKey, callback) {
  imgPickKey = propKey || 'image_url';
  imgPickCb = callback || null;
  imgPickFocus = document.activeElement;
  const b = blocAles();
  const inp = document.getElementById('eb-img-url-input');
  if(inp) inp.value = (b && b[imgPickKey]) || '';
  const srch = document.getElementById('eb-gallery-search');
  if(srch) srch.value = '';
  document.getElementById('eb-gallery-grid')?.querySelectorAll('.eb-gallery-img').forEach(el=>{ el.dataset.searchMatch='1'; el.classList.toggle('is-ales', !!inp && el.dataset.url === inp.value); });
  const stare = document.getElementById('eb-img-drop-stare'); if (stare) { stare.textContent = ''; stare.classList.remove('is-eroare'); }
  document.getElementById('eb-img-modal').style.display='flex';
  ebGalleryPage(0);
  setTimeout(() => document.getElementById('eb-img-drop')?.focus(), 0);
};
const GALLERY_PAGE_SIZE = 12;
let galleryPage = 0;
window.ebGalleryPage = function(page) {
  const grid = document.getElementById('eb-gallery-grid');
  if(!grid) return;
  const allImgs = [...grid.querySelectorAll('.eb-gallery-img')];
  const imgs = allImgs.filter(el => el.dataset.searchMatch !== '0');
  const total = imgs.length;
  const pages = Math.ceil(total / GALLERY_PAGE_SIZE) || 1;
  galleryPage = Math.max(0, Math.min(page, pages-1));
  allImgs.forEach(el => el.style.display = 'none');
  imgs.slice(galleryPage*GALLERY_PAGE_SIZE, (galleryPage+1)*GALLERY_PAGE_SIZE).forEach(el => el.style.display = '');
  const pager = document.getElementById('eb-gallery-pager');
  if(pager) {
    if(total === 0) { pager.style.display='flex'; pager.innerHTML='<span style="color:#6b7280;font-size:12px;">Nicio imagine găsită.</span>'; return; }
    if(pages <= 1) { pager.style.display='none'; return; }
    pager.style.display = 'flex';
    pager.innerHTML = `<button type="button" class="eb-mic" onclick="ebGalleryPage(${galleryPage-1})" ${galleryPage===0?'disabled':''}>← Înapoi</button>
      <span style="font-size:12px;color:#6b7280;align-self:center;">Pagina ${galleryPage+1} / ${pages}</span>
      <button type="button" class="eb-mic" onclick="ebGalleryPage(${galleryPage+1})" ${galleryPage===pages-1?'disabled':''}>Înainte →</button>`;
  }
};
window.ebCloseImgModal = function() {
  document.getElementById('eb-img-modal').style.display='none';
  imgPickCb=null;
  if (imgPickFocus && document.body.contains(imgPickFocus)) imgPickFocus.focus();
};
document.getElementById('eb-gallery-search')?.addEventListener('input', () => {
  const q = (document.getElementById('eb-gallery-search').value||'').toLowerCase();
  document.getElementById('eb-gallery-grid')?.querySelectorAll('.eb-gallery-img').forEach(el => {
    const match = !q || (el.title||el.dataset.url||'').toLowerCase().includes(q);
    el.dataset.searchMatch = match ? '1' : '0';
  });
  ebGalleryPage(0);
});
document.getElementById('eb-gallery-grid')?.addEventListener('click', e => {
  const t = e.target.closest('.eb-gallery-img');
  if (!t) return;
  ebPickGalleryImg(t.dataset.url);
});
document.getElementById('eb-gallery-grid')?.addEventListener('dblclick', e => { if (e.target.closest('.eb-gallery-img')) ebConfirmImgUrl(); });
{
  let imgModalMdInside = false;
  const imgOvl = document.getElementById('eb-img-modal');
  imgOvl?.addEventListener('mousedown', e => { imgModalMdInside = e.target !== imgOvl; });
  imgOvl?.addEventListener('click', e => { if(e.target === imgOvl && !imgModalMdInside) ebCloseImgModal(); });
  imgOvl?.addEventListener('keydown', e => { if (e.key === 'Escape') { e.preventDefault(); ebCloseImgModal(); } });
  const zona = document.getElementById('eb-img-drop');
  if (zona) legaZonaPoza(zona, url => { ebPickGalleryImg(url); ebConfirmImgUrl(); });
}
window.ebPickGalleryImg = function(url) {
  const inp = document.getElementById('eb-img-url-input');
  if(inp) inp.value = url;
  document.getElementById('eb-gallery-grid')?.querySelectorAll('.eb-gallery-img').forEach(el => el.classList.toggle('is-ales', el.dataset.url === url));
};
window.ebConfirmImgUrl = function() {
  const url = document.getElementById('eb-img-url-input')?.value?.trim()||'';
  const cb = imgPickCb;
  imgPickCb = null;
  ebCloseImgModal();
  if(cb) { cb(url); }
  else if(blocAles()) updateBlock({[imgPickKey]: url});
};

/* ═══════════════════════════════════════════════════════════
   SETĂRILE EMAILULUI (subiectul, numele, șablonul)
═══════════════════════════════════════════════════════════ */
const setName    = document.getElementById('eb-set-name');
const setSubject = document.getElementById('eb-set-subject');
const setActive  = document.getElementById('eb-set-active');
const setRecip   = document.getElementById('eb-set-recip-mode');
const setAdminR  = document.getElementById('eb-set-admin-recip');

if(setName) setName.addEventListener('input', () => {
  const nameInp = document.getElementById('eb-name-input');
  if(nameInp) nameInp.value = setName.value;
  const titleDisplay = document.getElementById('eb-title-display');
  if(titleDisplay) titleDisplay.textContent = setName.value;
  markDirty();
});
if(setSubject) setSubject.addEventListener('input', () => {
  const subj = document.getElementById('eb-subject-input');
  if(subj) subj.value = setSubject.value;
  renderCanvas();
  markDirty();
});
if(setActive) setActive.addEventListener('change', () => {
  let activeInp = document.getElementById('eb-active-input');
  if(!activeInp) {
    activeInp = document.createElement('input');
    activeInp.type = 'hidden'; activeInp.id = 'eb-active-input'; activeInp.value = '1';
    document.getElementById('eb-form')?.appendChild(activeInp);
  }
  activeInp.value = setActive.checked ? '1' : '0';
  // Serverul citește doar prezența câmpului: debifat, câmpul are alt nume.
  activeInp.name = setActive.checked ? 'builder_is_active' : 'builder_is_active_off';
  markDirty();
});
if(setRecip) setRecip.addEventListener('change', () => {
  const inp = document.getElementById('eb-recip-mode-input');
  if(inp) inp.value = setRecip.value;
  const wrap = document.getElementById('eb-admin-recip-wrap');
  if(wrap) wrap.style.display = ['admin','client_admin'].includes(setRecip.value) ? '' : 'none';
  markDirty();
});
if(setAdminR) setAdminR.addEventListener('input', () => {
  const inp = document.getElementById('eb-recip-admin-input');
  if(inp) inp.value = setAdminR.value;
  markDirty();
});
document.querySelectorAll('.eb-token-btn').forEach(btn => {
  btn.addEventListener('click', () => {
    navigator.clipboard?.writeText(btn.dataset.token).then(() => {
      const orig = btn.textContent;
      btn.textContent = '✓ Copiat!';
      setTimeout(()=>btn.textContent=orig, 1500);
    });
  });
});

/* ═══════════════════════════════════════════════════════════
   SALVAREA
═══════════════════════════════════════════════════════════ */
function salveaza() {
  inchideEditarea(true);
  sync();
  if (D.tip === 'campaign' || D.tip === 'template') { salveazaAjax(false); return; }
  dirty = false; // formularul pleacă: pagina se reîncarcă
  document.getElementById('eb-form')?.submit();
}
document.getElementById('btn-save')?.addEventListener('click', salveaza);
window.addEventListener('beforeunload', e => {
  if(dirty) { e.preventDefault(); e.returnValue=''; }
});

/* ═══════════════════════════════════════════════════════════
   TASTELE
═══════════════════════════════════════════════════════════ */
document.addEventListener('keydown', e => {
  const activ = document.activeElement;
  const inCamp = activ && (activ.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(activ.tagName));
  if ((e.ctrlKey||e.metaKey) && e.key.toLowerCase()==='s') { e.preventDefault(); salveaza(); return; }
  if (inCamp) return;
  if (document.getElementById('eb-img-modal')?.style.display === 'flex' || document.getElementById('eb-starter-modal')?.style.display === 'flex') return;
  if((e.ctrlKey||e.metaKey) && !e.shiftKey && e.key.toLowerCase()==='z') { e.preventDefault(); undo(); }
  if((e.ctrlKey||e.metaKey) && (e.key.toLowerCase()==='y' || (e.shiftKey && e.key.toLowerCase()==='z'))) { e.preventDefault(); redo(); }
  if((e.key==='Delete'||e.key==='Backspace') && sel && !sel.subsol && activ && activ.closest && activ.closest('#eb-canvas') && !activ.closest('button')) {
    e.preventDefault(); removeSel();
  }
  if (e.key === 'Escape' && sel && activ && activ.closest && activ.closest('#eb-canvas')) { selecteaza(null, false); }
});
document.getElementById('btn-undo')?.addEventListener('click', undo);
document.getElementById('btn-redo')?.addEventListener('click', redo);
document.getElementById('eb-back-link')?.addEventListener('click', e => {
  if(dirty && !confirm('Ai modificări nesalvate. Ești sigur că vrei să pleci?')) e.preventDefault();
  else dirty = false;
});

/* ═══════════════════════════════════════════════════════════
   PAȘII NEWSLETTERULUI (Destinatari, Verificare, Trimite)
   Logica e în /assets/js/admin/newsletter-pasi.js; aici doar ce
   ține de starea builderului (blocurile, salvarea, „modificat”).
═══════════════════════════════════════════════════════════ */
window.ebBuilder = {
  // Textul scris pe pânză e deja în blocuri (fiecare literă îl scrie), deci nu trebuie oprit scrisul.
  blocuri: () => JSON.parse(JSON.stringify(blocks)),
  // Blocurile pe care le pune un șablon din „Alege un șablon” (cheia unui card), pentru teste.
  sablon: (cheie) => { const t = blocuriSablon(cheie); return t ? JSON.parse(JSON.stringify(t)) : null; },
  sincronizeaza: () => sync(),
  esteModificat: () => dirty,
  marcheazaSalvat: () => clearDirty(),
  marcheazaModificat: () => markDirty(),
};

/* ═══════════════════════════════════════════════════════════
   PORNIREA
═══════════════════════════════════════════════════════════ */
(function ebFitHeight() {
  const el = document.getElementById('eb-wrap');
  if (!el) return;
  // Nu blocăm derularea paginii (meniul adminului s-ar fi oprit); panourile se derulează singure (overscroll-behavior).
  const fit = () => { el.style.height = (window.innerHeight - (el.getBoundingClientRect().top + window.scrollY)) + 'px'; };
  fit();
  window.addEventListener('resize', fit);
})();
// Pe un ecran sub 1600 px, meniul adminului se strânge (emailul de 640 px și cele două panouri încap la 1366 px), dacă omul
// nu l-a deschis anume (butonul ☰ îl arată la loc și ține minte alegerea).
(function strangeMeniul() {
  try {
    const app = document.getElementById('admin-shell');
    const buton = document.getElementById('sidebar-toggle-btn');
    if (!app || window.innerWidth >= 1600 || window.innerWidth <= 900) return;
    if (window.localStorage.getItem('admin_sidebar_hidden') === '0') return;
    app.classList.add('sidebar-hidden');
    buton?.setAttribute('aria-expanded', 'false');
  } catch (e) { /* fără memorie: meniul rămâne cum e */ }
})();

render();
sync();
stareSalvare('salvat', D.salvareAutomata ? 'Salvat (se salvează singur)' : 'Salvat');
if (D.arataStart) setTimeout(() => ebShowStarterModal(), 300);

})(); // end IIFE
</script>
