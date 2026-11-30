// Pozele de prezentare ale pluginurilor (pagina Admin → Pluginuri; docs/ui/pluginuri-imagini.md): capturi adevărate din
// serverul de dezvoltare, cu date de probă, făcute WebP de 1200 × 750 px în public/assets/img/pluginuri/<cheie>-<n>.webp,
// plus manifestul config/pluginuri-imagini.json (titlul fiecărei poze: textul alternativ și legenda de pe pagină).
//
//   node tools/dev/capturi-pluginuri.cjs                     # toate pluginurile: datele de probă, capturile, WebP-urile, manifestul
//   node tools/dev/capturi-pluginuri.cjs --doar=catalog,blog # doar acestea (restul manifestului rămâne cum era)
//   node tools/dev/capturi-pluginuri.cjs --verifica          # fără browser: manifestul față de fișiere, numele, 1200 × 750,
//                                                            # WebP adevărat fără metadate, limitele; codul 1 la orice problemă
//   node tools/dev/capturi-pluginuri.cjs --fara-date         # fără pasul datelor de probă (tools/dev/lib/capturi-pluginuri-date.php)
//
// Înainte: baza de dezvoltare cu datele demo și licența „toate” (tools/dev/instaleaza.sh) și serverul pornit cu adresa zonei
// bunny.net false (pozele pluginului fisiere_cloud):
//   CMS_DEV_BUNNY_URL=http://127.0.0.1:$((CMS_DEV_PORT + 62)) tools/dev/server.sh
// Unealta pornește singură zona falsă (tools/dev/lib/bunny-fals.php) pe CMS_DEV_PORT + 62 și o oprește la final.
//
// Variabile: CMS_DEV_PORT (8701), CMS_DEV_URL (http://127.0.0.1:$CMS_DEV_PORT), CMS_DEV_DIR (storage/logs/dev; PNG-urile de lucru
// stau în $CMS_DEV_DIR/capturi-pluginuri/ și se șterg după conversie), CMS_DEV_ADMIN_EMAIL, CMS_DEV_PAROLA (implicit din
// $CMS_DEV_DIR/admin-parola.txt), CMS_DEV_PHP (php), NODE_PATH și PLAYWRIGHT_BROWSERS_PATH (Playwright).
//
// Regula datelor: DOAR date de probă. Firma e „Firma Demo”, persoanele sunt inventate („Ana Popescu”), adresele sunt @exemplu.ro,
// produsele sunt cele demo. Niciun nume, logo, domeniu, preț sau om al unui client real; nicio cheie sau parolă pe ecran (câmpurile
// de plată și ERP sunt goale sau se văd că sunt de probă). Fiecare poză se privește înainte de commit: repo-ul e public.
// Browserul e al unui client din România (limba ro-RO, ora României): câmpurile de dată arată „zz.ll.aaaa”, nu formatul american.
// Orice cerere a paginii spre alt server decât cel local e oprită (fonturi, CDN-uri, tawk.to, bunny.net, Stripe…). Adresele
// mașinii de dezvoltare (http://127.0.0.1:<port>, calea repo-ului) apar în poze ca adrese de exemplu (magazin.exemplu.ro).
// Conversia PNG → WebP o face PHP GD (imagewebp), fără metadate. tools/ nu ajunge pe site-uri (export-ignore).

'use strict';

const fs = require('fs');
const path = require('path');
const { spawn, spawnSync } = require('child_process');

const RADACINA = path.resolve(__dirname, '../..');
const DOSAR_POZE = path.join(RADACINA, 'public/assets/img/pluginuri');
const MANIFEST = path.join(RADACINA, 'config/pluginuri-imagini.json');
const LATIME = 1200;
const INALTIME = 750;
const MAX_POZA = 150 * 1024;
const MAX_TOTAL = 8 * 1024 * 1024;
const MAX_TITLU = 90;

// Pluginurile publice (vândute), în ordinea registrului (config/plugins.php). migrare_wordpress e intern: nu are poze.
const CHEI = ['catalog', 'magazin', 'livrare_fan', 'plata_stripe', 'plata_euplatesc', 'plata_bt', 'link_plata', 'erp', 'cupoane',
  'fidelitate', 'recenzii', 'precomenzi', 'oferte_bbd', 'produse_promo', 'pachete_produse', 'conturi_clienti', 'blog', 'newsletter',
  'automatizari', 'chat_live', 'donatii', 'membri', 'cereri_oferta', 'fisiere_cloud', 'concurenta', 'manechin', 'acorduri_gdpr',
  'campanii', 'statistici'];

// ── Verificarea (fără browser) ───────────────────────────────────────────────────────────────────────────────────────────

// Dimensiunile și bucățile unui fișier WebP (RIFF): null dacă nu e WebP.
function citesteWebp(buf) {
  if (buf.length < 30 || buf.toString('ascii', 0, 4) !== 'RIFF' || buf.toString('ascii', 8, 12) !== 'WEBP') {
    return null;
  }
  const rez = { marimeRiff: buf.readUInt32LE(4), bucati: [], latime: 0, inaltime: 0, metadate: false };
  let poz = 12;
  while (poz + 8 <= buf.length) {
    const tip = buf.toString('ascii', poz, poz + 4);
    const lung = buf.readUInt32LE(poz + 4);
    const date = poz + 8;
    rez.bucati.push(tip);
    if (tip === 'VP8 ' && date + 10 <= buf.length) {
      rez.latime = buf.readUInt16LE(date + 6) & 0x3fff;
      rez.inaltime = buf.readUInt16LE(date + 8) & 0x3fff;
    } else if (tip === 'VP8L' && date + 5 <= buf.length) {
      const b = buf.readUInt32LE(date + 1);
      rez.latime = (b & 0x3fff) + 1;
      rez.inaltime = ((b >> 14) & 0x3fff) + 1;
    } else if (tip === 'VP8X' && date + 10 <= buf.length) {
      rez.metadate = rez.metadate || (buf[date] & 0x2c) !== 0;
      rez.latime = (buf.readUIntLE(date + 4, 3)) + 1;
      rez.inaltime = (buf.readUIntLE(date + 7, 3)) + 1;
    }
    if (tip === 'EXIF' || tip === 'XMP ' || tip === 'ICCP') {
      rez.metadate = true;
    }
    poz = date + lung + (lung % 2);
  }
  rez.cap = poz === buf.length && rez.marimeRiff + 8 === buf.length;
  return rez;
}

function verifica() {
  const probleme = [];
  const rezumat = [];
  let manifest = null;
  let text = '';
  try {
    text = fs.readFileSync(MANIFEST, 'utf8');
    manifest = JSON.parse(text);
  } catch (e) {
    probleme.push('manifestul ' + path.relative(RADACINA, MANIFEST) + ' lipsește sau nu e JSON: ' + e.message);
  }
  const listate = new Set();
  let total = 0;
  if (manifest !== null) {
    if (text !== JSON.stringify(manifest, null, 2) + '\n') {
      probleme.push('manifestul nu e scris ca JSON cu 2 spații și un rând nou la final (ca la generare)');
    }
    if (manifest.format !== 1) probleme.push('„format” trebuie să fie 1');
    if (!/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/.test(String(manifest.generat_la || ''))) {
      probleme.push('„generat_la” trebuie să fie o dată ISO în UTC, fără milisecunde (ex. 2026-11-30T12:00:00Z)');
    }
    if (manifest.latime !== LATIME || manifest.inaltime !== INALTIME) probleme.push('„latime”/„inaltime” trebuie să fie ' + LATIME + '/' + INALTIME);
    const pluginuri = manifest.pluginuri;
    if (pluginuri === null || typeof pluginuri !== 'object' || Array.isArray(pluginuri)) {
      probleme.push('„pluginuri” trebuie să fie un obiect');
    } else {
      const chei = Object.keys(pluginuri);
      const ordine = chei.filter((k) => CHEI.includes(k));
      if (ordine.join(',') !== CHEI.filter((k) => chei.includes(k)).join(',')) {
        probleme.push('cheile din „pluginuri” nu sunt în ordinea registrului');
      }
      for (const cheie of chei) {
        if (!CHEI.includes(cheie)) {
          probleme.push('„' + cheie + '” nu e unul dintre cele ' + CHEI.length + ' pluginuri publice');
          continue;
        }
        const poze = pluginuri[cheie];
        if (!Array.isArray(poze) || poze.length === 0 || poze.length > 4) {
          probleme.push(cheie + ': lista pozelor trebuie să aibă 1–4 intrări (un plugin fără poze lipsește din manifest)');
          continue;
        }
        poze.forEach((p, i) => {
          const asteptat = cheie + '-' + (i + 1) + '.webp';
          if (p === null || typeof p !== 'object' || Object.keys(p).sort().join(',') !== 'fisier,titlu') {
            probleme.push(cheie + ' #' + (i + 1) + ': o intrare are exact „fisier” și „titlu”');
            return;
          }
          if (p.fisier !== asteptat || !new RegExp('^' + cheie + '-[1-4]\\.webp$').test(p.fisier)) {
            probleme.push(cheie + ' #' + (i + 1) + ': fișierul trebuie să fie ' + asteptat + ' (numerotate de la 1, fără goluri), nu ' + p.fisier);
          }
          const titlu = typeof p.titlu === 'string' ? p.titlu : '';
          if (titlu.trim() === '' || titlu !== titlu.trim() || [...titlu].length > MAX_TITLU || /[<>\n\r\t]/.test(titlu)) {
            probleme.push(cheie + ' #' + (i + 1) + ': titlul trebuie să fie text simplu, 1–' + MAX_TITLU + ' caractere: „' + titlu + '”');
          }
          if (/\br[e]ge\b/i.test(titlu)) {
            probleme.push(cheie + ' #' + (i + 1) + ': titlul conține un cuvânt interzis (vezi docs/ui/pluginuri-imagini.md)');
          }
          listate.add(String(p.fisier));
          const fisier = path.join(DOSAR_POZE, String(p.fisier));
          if (!fs.existsSync(fisier)) {
            probleme.push(cheie + ': ' + p.fisier + ' e în manifest, dar fișierul lipsește');
            return;
          }
          const buf = fs.readFileSync(fisier);
          total += buf.length;
          const w = citesteWebp(buf);
          if (w === null) {
            probleme.push(p.fisier + ': nu e un WebP adevărat (RIFF…WEBP)');
            return;
          }
          if (!w.cap) probleme.push(p.fisier + ': fișier WebP stricat (mărimea RIFF nu se potrivește)');
          if (w.latime !== LATIME || w.inaltime !== INALTIME) probleme.push(p.fisier + ': ' + w.latime + ' × ' + w.inaltime + ' px în loc de ' + LATIME + ' × ' + INALTIME);
          if (w.metadate) probleme.push(p.fisier + ': are metadate (EXIF/XMP/ICC): ' + w.bucati.join(','));
          if (buf.length > MAX_POZA) probleme.push(p.fisier + ': ' + Math.round(buf.length / 1024) + ' KB, peste ' + MAX_POZA / 1024 + ' KB');
        });
        rezumat.push(cheie + ' ' + poze.length);
      }
    }
  }
  const dinDosar = fs.existsSync(DOSAR_POZE) ? fs.readdirSync(DOSAR_POZE) : [];
  for (const f of dinDosar) {
    if (!listate.has(f)) probleme.push(path.relative(RADACINA, path.join(DOSAR_POZE, f)) + ': fișier care nu e în manifest');
  }
  if (total > MAX_TOTAL) probleme.push('pozele au împreună ' + (total / 1048576).toFixed(2) + ' MB, peste ' + MAX_TOTAL / 1048576 + ' MB');
  const faraPoze = CHEI.filter((k) => !(manifest && manifest.pluginuri && Array.isArray(manifest.pluginuri[k])));
  return { probleme, rezumat, total, numar: listate.size, faraPoze };
}

function afiseazaVerificarea(v) {
  console.log('Poze: ' + v.numar + ', ' + (v.total / 1048576).toFixed(2) + ' MB (' + v.rezumat.join(', ') + ')');
  if (v.faraPoze.length > 0) console.log('Fără poze: ' + v.faraPoze.join(', '));
  for (const p of v.probleme) console.log('PROBLEMĂ  ' + p);
  console.log(v.probleme.length === 0 ? 'OK: manifestul și pozele respectă regulile.' : v.probleme.length + ' probleme.');
}

// ── Capturile ────────────────────────────────────────────────────────────────────────────────────────────────────────────

const port = Number(process.env.CMS_DEV_PORT || 8701);
const baza = (process.env.CMS_DEV_URL || 'http://127.0.0.1:' + port).replace(/\/$/, '');
const dosarDev = process.env.CMS_DEV_DIR || path.join(RADACINA, 'storage/logs/dev');
const dosarLucru = path.join(dosarDev, 'capturi-pluginuri');
const comandaPhp = process.env.CMS_DEV_PHP || 'php';
const emailAdmin = process.env.CMS_DEV_ADMIN_EMAIL || 'admin@exemplu.ro';
const emailClient = 'daria.model@exemplu.ro';
const portBunny = port + 62;
const UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
// Browserul unui client din România: câmpurile de dată arată „zz.ll.aaaa”, nu „mm/dd/yyyy”, iar orele din pagină sunt ale României.
// `locale` schimbă doar navigator.language; textul câmpurilor de dată vine din limba programului (--lang și LANG), iar
// „zz.ll.aaaa” (nu „dd.mm.yyyy”) îl are doar Chromium-ul întreg al Playwright (channel „chromium”), cu traducerile lui.
const BROWSER_RO = { deviceScaleFactor: 1, locale: 'ro-RO', timezoneId: 'Europe/Bucharest' };
const LANSARE_RO = { args: ['--lang=ro'], env: { ...process.env, LANG: 'ro_RO.UTF-8', LANGUAGE: 'ro' } };

// PNG → WebP de 1200 × 750: lățimea adusă la 1200 px, sus aliniat, tăiat jos sau completat cu culoarea fundalului paginii.
// Calitate 80; dacă iese peste 150 KB, mai jos, până încape.
const CONVERSIE = `
[, $in, $out, $fundal] = $argv;
$src = imagecreatefrompng($in);
if ($src === false) { fwrite(STDERR, "PNG ilizibil\\n"); exit(1); }
$w = imagesx($src); $h = imagesy($src);
$nh = (int) round($h * ${LATIME} / $w);
$dst = imagecreatetruecolor(${LATIME}, ${INALTIME});
[$r, $g, $b] = sscanf($fundal, '%02x%02x%02x');
imagefill($dst, 0, 0, imagecolorallocate($dst, (int) $r, (int) $g, (int) $b));
imagecopyresampled($dst, $src, 0, 0, 0, 0, ${LATIME}, $nh, $w, $h);
foreach ([80, 76, 72, 66, 60, 52, 45] as $q) {
    imagewebp($dst, $out, $q);
    clearstatcache();
    if (filesize($out) <= ${MAX_POZA}) { break; }
}
echo filesize($out), ' ', $q;
`;

function convertesteWebp(png, webp, fundal) {
  const r = spawnSync(comandaPhp, ['-d', 'memory_limit=512M', '-r', CONVERSIE, '--', png, webp, fundal], { encoding: 'utf8' });
  if (r.status !== 0) {
    throw new Error('conversia WebP: ' + (r.stderr || r.stdout || r.status));
  }
  const [octeti, calitate] = String(r.stdout).trim().split(' ').map(Number);
  return { octeti, calitate };
}

// Culoarea de fundal a paginii, ca „rrggbb” (completarea de jos a unei pagini scurte).
async function culoareFundal(page) {
  const rgb = await page.evaluate(() => {
    for (const el of [document.querySelector('main#continut'), document.body, document.documentElement]) {
      if (!el) continue;
      const c = getComputedStyle(el).backgroundColor;
      if (c && !/rgba\(0, 0, 0, 0\)|transparent/.test(c)) return c;
    }
    return 'rgb(255, 255, 255)';
  });
  const m = rgb.match(/(\d+),\s*(\d+),\s*(\d+)/);
  return m ? [m[1], m[2], m[3]].map((x) => Number(x).toString(16).padStart(2, '0')).join('') : 'ffffff';
}

async function asteaptaLinistea(page, ms = 350) {
  await page.waitForLoadState('load').catch(() => {});
  await page.evaluate(() => (document.fonts ? document.fonts.ready : null)).catch(() => {});
  await page.waitForTimeout(ms);
}

// Fereastra de bun venit a site-ului demo și bannerul de cookie-uri (refuzate: nimic din afară nu pornește).
async function curataSite(page) {
  for (let i = 0; i < 2; i++) {
    const popup = page.locator('#welcome-popup [data-welcome-popup-close]').first();
    if (await popup.isVisible().catch(() => false)) await popup.click().catch(() => {});
    const refuz = page.locator('#cookie-banner [data-ax-cc="refuz"]').first();
    if (await refuz.isVisible().catch(() => false)) await refuz.click().catch(() => {});
    await page.waitForTimeout(150);
  }
}

// Adresele mașinii de dezvoltare apar în câteva pagini (adresele date băncii, comanda cron a ERP-ului, IP-ul ultimei folosiri a unei
// chei). În poze devin adrese de exemplu, ca restul datelor: site-ul https://magazin.exemplu.ro, calea /var/www/magazin, IP-ul
// 192.0.2.10 (rezervat pentru documentație).
async function adreseDeExemplu(page) {
  await page.evaluate((inlocuiri) => {
    const schimba = (t) => inlocuiri.reduce((s, [vechi, nou]) => s.split(vechi).join(nou), t);
    const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    for (let n = w.nextNode(); n; n = w.nextNode()) {
      const t = schimba(n.nodeValue);
      if (t !== n.nodeValue) n.nodeValue = t;
    }
    document.querySelectorAll('input, textarea').forEach((el) => {
      const t = schimba(el.value || '');
      if (t !== (el.value || '')) el.value = t;
    });
  }, [[baza, 'https://magazin.exemplu.ro'], [RADACINA, '/var/www/magazin'], ['127.0.0.1', '192.0.2.10']]);
}

// O captură din admin: doar zona de conținut (main#continut, fără meniul lateral și fără bara de sus), de la începutul ei sau de
// la elementul `de_la`, cât încape în 1200 × 750 după micșorare.
async function capturaAdmin(page, shot, fisierPng) {
  await adreseDeExemplu(page);
  await page.addStyleTag({ content: '.ax-antet{display:none!important}' + (shot.css || '') });
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.waitForTimeout(150);
  const zona = await page.evaluate(([deLa, spatiu]) => {
    const main = document.querySelector('main#continut');
    const r = main.getBoundingClientRect();
    let sus = r.top + window.scrollY;
    if (deLa) {
      const el = document.querySelector(deLa);
      if (!el) return { lipsa: deLa };
      sus = Math.max(sus, el.getBoundingClientRect().top + window.scrollY - spatiu);
    }
    const jos = Math.max(document.documentElement.scrollHeight, document.body.scrollHeight);
    return { x: r.left + window.scrollX, y: sus, latime: r.width, jos };
  }, [shot.de_la || null, shot.spatiu === undefined ? 14 : shot.spatiu]);
  if (zona.lipsa) throw new Error('nu găsesc ' + zona.lipsa);
  const inaltime = Math.round(INALTIME * zona.latime / LATIME);
  const clip = { x: Math.round(zona.x), y: Math.round(zona.y), width: Math.round(zona.latime), height: Math.min(inaltime, Math.floor(zona.jos - zona.y)) };
  await page.screenshot({ path: fisierPng, clip, fullPage: true });
}

// O captură din site: fereastra de 1280 × 800 (devine exact 1200 × 750), de la începutul paginii sau cu elementul `de_la` sus.
// Elementele altor pluginuri care plutesc peste pagină (panoul „Oferte”, sertarul „Susține”, bannerul și insignele campaniei)
// se ascund, afară de pozele pluginului lor (cu_oferte, cu_donatii, cu_campanie).
async function capturaSite(page, shot, fisierPng) {
  await adreseDeExemplu(page);
  let ascunse = shot.cu_oferte ? '' : '.bv-bbd-sidebar{display:none!important}';
  if (!shot.cu_donatii) ascunse += '.dw-tab{display:none!important}';
  if (!shot.cu_campanie) ascunse += '[data-campanie-banner],.campanie-banner,.campanie-insigna,.campanie-insigna-produs{display:none!important}';
  // Site-ul de dezvoltare n-are temă: conținutul paginii lipește de marginea ferestrei. Pentru poze, o margine ca pe un site cu temă.
  const lipit = await page.evaluate(() => {
    const m = document.querySelector('main.site-container');
    return m !== null && parseFloat(getComputedStyle(m).paddingLeft) === 0 && m.getBoundingClientRect().left === 0;
  });
  if (lipit) ascunse += 'main.site-container{padding-left:32px!important;padding-right:32px!important}';
  await page.addStyleTag({ content: ascunse + (shot.css || '') });
  await page.evaluate(([deLa, spatiu]) => {
    const el = deLa ? document.querySelector(deLa) : null;
    window.scrollTo(0, el ? Math.max(0, el.getBoundingClientRect().top + window.scrollY - spatiu) : 0);
  }, [shot.de_la || null, shot.spatiu === undefined ? 24 : shot.spatiu]);
  if (shot.de_la && !(await page.locator(shot.de_la).count())) throw new Error('nu găsesc ' + shot.de_la);
  await page.waitForTimeout(400);
  await page.screenshot({ path: fisierPng });
}

// Coșul: golit, apoi produsele date (după slug), prin aceleași cereri ca butonul „Adaugă în coș”.
async function puneInCos(page, sluguri, cantitati = {}) {
  await page.goto(baza + '/cos', { waitUntil: 'load', referer: baza + '/' });
  await curataSite(page);
  const rez = await page.evaluate(async ([lista, cant]) => {
    await fetch('/cos/cupon/sterge', { method: 'POST', credentials: 'same-origin' });
    await fetch('/cos/puncte/sterge', { method: 'POST', credentials: 'same-origin' });
    const html = await fetch('/cos', { credentials: 'same-origin' }).then((r) => r.text());
    for (const m of html.matchAll(/\/cos\/sterge\/([^"'?#\s]+)/g)) {
      await fetch('/cos/sterge/' + m[1], { method: 'POST', credentials: 'same-origin' });
    }
    const puse = [];
    for (const slug of lista) {
      const pagina = await fetch('/produs/' + slug, { credentials: 'same-origin' }).then((r) => r.text());
      const m = pagina.match(/\/cos\/adauga\/(\d+)/) || pagina.match(/data-product-id="(\d+)"/);
      if (!m) continue;
      const r = await fetch('/cos/adauga/' + m[1], { method: 'POST', body: new URLSearchParams({ quantity: String(cant[slug] || 1) }), credentials: 'same-origin' });
      puse.push(slug + ':' + r.status);
    }
    return puse;
  }, [sluguri, cantitati]);
  if (rez.length !== sluguri.length) throw new Error('n-am putut pune în coș: ' + sluguri.join(', ') + ' (pus: ' + rez.join(', ') + ')');
}

// Un clic pe primul element vizibil cu textul dat (taburile adminului, butoanele site-ului).
// Clicul se dă din pagină (element.click()): merge și pe butoanele radio ascunse sub o etichetă stilizată.
const clicText = (text, selector = 'a, button, [role="tab"], label, summary') => async (page) => {
  const tinta = page.locator(selector, { hasText: text }).filter({ visible: true }).first();
  if (!(await tinta.count())) throw new Error('nu găsesc „' + text + '”');
  await tinta.evaluate((el) => el.click());
  await page.waitForLoadState('load').catch(() => {});
  await page.waitForTimeout(600);
};
const clic = (selector) => async (page) => {
  const tinta = page.locator(selector).first();
  if (!(await tinta.count())) throw new Error('nu găsesc ' + selector);
  await tinta.evaluate((el) => el.click());
  await page.waitForLoadState('load').catch(() => {});
  await page.waitForTimeout(600);
};
// Checkout-ul cu adresa clientului completată (inventată), ca transportul să se calculeze; apoi, opțional, FANbox-ul ales.
const completeazaAdresa = (cuFanbox = false) => async (page) => {
  await page.evaluate(() => {
    const pune = (nume, valoare) => {
      const el = document.querySelector('[name="' + nume + '"]');
      if (!el) return;
      el.value = valoare;
      el.dispatchEvent(new Event('input', { bubbles: true }));
      el.dispatchEvent(new Event('change', { bubbles: true }));
    };
    pune('billing_street', 'Strada Exemplului');
    pune('billing_street_no', '10');
    pune('billing_county', 'Bucuresti');
    pune('billing_city', 'Bucuresti');
    pune('billing_postcode', '010101');
  });
  await page.waitForTimeout(700);
  // Lista de sugestii a localității (deschisă de scris): se alege prima, ca un client.
  await page.evaluate(() => {
    const prima = document.querySelector('[data-fan-locality-list] > *');
    if (prima) prima.click();
    if (document.activeElement) document.activeElement.blur();
  });
  await page.waitForTimeout(700);
  if (cuFanbox) {
    await clic('[data-fanbox-toggle]')(page);
    await page.evaluate(() => {
      const sel = document.querySelector('.bv-checkout-v3__fanbox-pick select');
      if (sel && sel.options.length > 1) {
        sel.selectedIndex = 1;
        sel.dispatchEvent(new Event('change', { bubbles: true }));
      }
    });
    await page.waitForTimeout(700);
  }
};
// Pașii unei poze, unul după altul.
const pasi = (...lista) => async (page) => {
  for (const pas of lista) await pas(page);
};
// În fereastra laterală a unei comenzi: derulează până la secțiunea cu unul dintre textele date.
const laSectiune = (...texte) => async (page) => {
  const gasit = await page.evaluate((cautate) => {
    const sertar = document.querySelector('.adm-panou--sertar');
    if (!sertar) return false;
    const toate = [...sertar.querySelectorAll('h2, h3, h4, strong, b, summary, legend, div, p')];
    // Cel mai mic element care conține textul (titlul secțiunii, nu cutia mare din jurul lui).
    const el = toate.filter((e) => cautate.some((t) => (e.textContent || '').includes(t)))
      .sort((a, b) => (a.textContent || '').length - (b.textContent || '').length)[0];
    if (!el) return false;
    let s = el.parentElement;
    while (s && s !== document.body) {
      const st = getComputedStyle(s);
      if (/(auto|scroll)/.test(st.overflowY) && s.scrollHeight > s.clientHeight) break;
      s = s.parentElement;
    }
    if (!s || s === document.body) return false;
    s.scrollTop += el.getBoundingClientRect().top - s.getBoundingClientRect().top - 70;
    return true;
  }, texte);
  if (!gasit) throw new Error('nu găsesc în comandă: ' + texte.join(' / '));
  await page.waitForTimeout(300);
};
// Fereastra unei comenzi din lista adminului (după numărul ei, căutat în listă). Fără număr (comanda lipsește din bază) poza
// pică: altfel s-ar deschide prima comandă din listă, una oarecare, sub un titlu care nu i se potrivește.
const deschideComanda = (cautare) => async (page) => {
  const q = String((typeof cautare === 'function' ? cautare() : cautare) || '');
  if (q === '') throw new Error('comanda de deschis lipsește din baza de dezvoltare (vezi citesteIduri)');
  await page.goto(baza + '/admin/orders?q=' + encodeURIComponent(q), { waitUntil: 'load' });
  await clic('.view-order-btn')(page);
  await page.waitForTimeout(700);
};

// ── Ce se fotografiază, pe plugin ────────────────────────────────────────────────────────────────────────────────────────
// titlu: textul din manifest (textul alternativ și legenda; simplu, cel mult 90 de caractere).
// tip: „admin” (administratorul general, 1440 × 900), „site” (un vizitator, 1280 × 800), „client” (clientul de probă logat)
// sau „nou” (un vizitator care intră prima dată, cu bannerul de cookie-uri deschis).
// cale: adresa (sau o funcție care o dă); pregateste(page): pași înainte de a deschide adresa; dupa(page): pași după.
// de_la: selectorul elementului care ajunge sus în poză, cu `spatiu` px deasupra; css: stiluri în plus doar pentru poză;
// ecran: fereastra așa cum e (pentru sertarul unei comenzi); cu_oferte / cu_donatii / cu_campanie: lasă vizibile elementele
// plutitoare ale acelui plugin.

const IDURI = {};

const POZE = {
  catalog: [
    { titlu: 'Lista produselor din admin, cu poze, prețuri și stoc', tip: 'admin', cale: '/admin/products' },
    { titlu: 'O categorie de produse pe site, cu filtre și sortare', tip: 'site', cale: '/categorie/miere' },
  ],
  magazin: [
    { titlu: 'Coșul de cumpărături, cu produsele alese de client', tip: 'site', cale: '/cos',
      pregateste: (p) => puneInCos(p, ['miere-de-manuka-mgo-400', 'vitamina-c-500-mg', 'polen-crud'], { 'vitamina-c-500-mg': 2 }) },
    { titlu: 'Comenzile primite, cu plata și livrarea fiecăreia', tip: 'admin', cale: '/admin/orders' },
    { titlu: 'Finalizarea comenzii: datele clientului, livrarea și plata', tip: 'client', cale: '/checkout',
      pregateste: (p) => puneInCos(p, ['miere-de-manuka-mgo-400', 'polen-crud']), dupa: completeazaAdresa() },
  ],
  livrare_fan: [
    { titlu: 'La comandă, clientul alege livrarea la adresă sau la un FANbox', tip: 'client', cale: '/checkout',
      pregateste: (p) => puneInCos(p, ['miere-de-manuka-mgo-400']), dupa: completeazaAdresa(true), de_la: '[data-fanbox-block]', spatiu: 330 },
    { titlu: 'Setările livrării: transport gratuit, prețuri și FANbox', tip: 'admin', cale: '/admin/settings/shipping' },
  ],
  plata_stripe: [
    { titlu: 'La comandă, clientul poate plăti cu cardul prin Stripe', tip: 'client', cale: '/checkout',
      pregateste: (p) => puneInCos(p, ['miere-de-manuka-mgo-400']), dupa: pasi(completeazaAdresa(), clic('input[name="payment_method"][value*="stripe"]')),
      de_la: '.bv-checkout-v3__payment', spatiu: 330 },
    { titlu: 'Setările plății cu cardul prin Stripe', tip: 'admin', cale: '/admin/settings/payments?tab=stripe' },
  ],
  plata_euplatesc: [
    { titlu: 'La comandă, clientul plătește cu cardul prin EuPlătesc', tip: 'client', cale: '/checkout',
      pregateste: (p) => puneInCos(p, ['miere-de-manuka-mgo-400']), dupa: pasi(completeazaAdresa(), clic('input[name="payment_method"][value*="euplatesc"]')),
      de_la: '.bv-checkout-v3__payment', spatiu: 330 },
    { titlu: 'Setările plății cu cardul prin EuPlătesc', tip: 'admin', cale: '/admin/settings/payments?tab=euplatesc' },
  ],
  plata_bt: [
    { titlu: 'Plata prin BT: încasarea la aprobarea comenzii sau singură, după 4 zile', tip: 'admin', cale: '/admin/settings/payments?tab=bt',
      de_la: '#bt-setari' },
    { titlu: 'O comandă plătită prin BT: suma e blocată pe card până o aprobi', tip: 'admin', cale: '/admin/orders',
      dupa: pasi(deschideComanda(() => IDURI.comandaBt), laSectiune('Plată Banca Transilvania')), ecran: true },
  ],
  link_plata: [
    { titlu: 'Pagina pe care clientul plătește cu cardul diferența', tip: 'site', cale: () => '/plata/' + IDURI.tokenLink },
    { titlu: 'Linkul de plată, trimis clientului din comanda lui', tip: 'admin', cale: '/admin/orders',
      dupa: pasi(deschideComanda(() => IDURI.comandaLink), laSectiune('Linkuri de plată')), ecran: true },
  ],
  erp: [
    { titlu: 'Legătura cu ERP-ul: comenzile trimise, în așteptare și eșuate', tip: 'admin', cale: '/admin/settings/erp' },
    { titlu: 'O comandă trimisă în ERP, cu factura făcută acolo', tip: 'admin', cale: '/admin/orders',
      dupa: pasi(deschideComanda(() => IDURI.comandaErp), laSectiune('Comanda e procesată')), ecran: true },
  ],
  cupoane: [
    { titlu: 'Codurile de reducere, cu valoarea și perioada lor', tip: 'admin', cale: '/admin/coupons' },
    { titlu: 'Coșul cu un cod de reducere aplicat', tip: 'site', cale: '/cos',
      pregateste: async (p) => {
        await puneInCos(p, ['miere-de-manuka-mgo-400', 'vitamina-c-500-mg']);
        await p.evaluate(async () => {
          await fetch('/cos/cupon', { method: 'POST', body: new URLSearchParams({ coupon_code: 'DEMO10' }), credentials: 'same-origin' });
        });
      } },
  ],
  fidelitate: [
    { titlu: 'Punctele de fidelitate ale fiecărui client', tip: 'admin', cale: '/admin/users/points', dupa: clicText('Puncte clienți') },
    { titlu: 'În coș, clientul își folosește punctele ca reducere', tip: 'client', cale: '/cos',
      pregateste: (p) => puneInCos(p, ['miere-de-manuka-mgo-400', 'polen-crud']) },
  ],
  recenzii: [
    { titlu: 'Stelele și părerile clienților, pe pagina produsului', tip: 'site', cale: '/produs/miere-de-manuka-mgo-400', de_la: '#product-reviews' },
    { titlu: 'Recenziile noi, de aprobat sau de respins, în admin', tip: 'admin', cale: '/admin/products/reviews' },
  ],
  precomenzi: [
    { titlu: 'Un produs fără stoc, pe care clientul îl poate precomanda', tip: 'site', cale: '/produs/zinc-15-mg' },
    { titlu: 'Precomenzile care așteaptă sosirea mărfii', tip: 'admin', cale: '/admin/orders', dupa: clicText('Precomenzi') },
  ],
  oferte_bbd: [
    { titlu: 'Clientul alege lotul cu termen apropiat, la preț redus', tip: 'site', cale: '/produs/magneziu-bisglicinat', cu_oferte: true },
    { titlu: 'Panoul „Oferte” de pe site, cu loturile la preț redus', tip: 'site', cale: '/magazin', cu_oferte: true, dupa: clic('.bv-bbd-sidebar__handle') },
    { titlu: 'Loturile cu termen apropiat, cu prețul și stocul lor', tip: 'admin', cale: '/admin/products/oferte-bbd' },
  ],
  produse_promo: [
    { titlu: 'Mostrele și cadourile pe care le pui în colete', tip: 'admin', cale: '/admin/promo-products' },
    { titlu: 'O comandă cu o mostră adăugată din admin', tip: 'admin', cale: '/admin/orders',
      dupa: pasi(deschideComanda(() => IDURI.comandaPromo), laSectiune('Produse promoționale')), ecran: true },
  ],
  pachete_produse: [
    { titlu: 'Pagina pachetului, cu produsele pe care le conține', tip: 'site', cale: '/produs/set-cadou-ceaiuri', de_la: '.pachet-demo', spatiu: 300 },
    { titlu: 'În coș, clientul vede pachetul și trece la el dintr-un clic', tip: 'site', cale: '/cos',
      pregateste: (p) => puneInCos(p, ['ceai-de-menta', 'miere-de-tei']) },
  ],
  conturi_clienti: [
    { titlu: 'Contul clientului: comenzile lui, adresele și punctele', tip: 'client', cale: '/contul-meu', dupa: clicText('Comenzile mele') },
    { titlu: 'Lista clienților din admin, cu comenzile și punctele lor', tip: 'admin', cale: '/admin/users' },
  ],
  blog: [
    { titlu: 'Lista articolelor de pe site, cu căutare și categorii', tip: 'site', cale: '/blog' },
    { titlu: 'Un articol de blog, așa cum îl citesc vizitatorii', tip: 'site', cale: '/blog/cum-alegi-un-ceai-pentru-seara',
      de_la: '.blog-article-default__content', spatiu: 260 },
    { titlu: 'Articolele din admin, publicate și în lucru', tip: 'admin', cale: '/admin/blog/posts' },
  ],
  newsletter: [
    { titlu: 'Campaniile de email trimise și cele în lucru', tip: 'admin', cale: '/admin/emails/newsletters?tab=campaigns' },
    { titlu: 'Câți abonați au deschis și au apăsat în fiecare email', tip: 'admin', cale: '/admin/emails/newsletters?tab=stats' },
    { titlu: 'Formularele de abonare la newsletter, în admin', tip: 'admin', cale: '/admin/emails/newsletters?tab=optin' },
  ],
  automatizari: [
    { titlu: 'Automatizările: bun venit, coș abandonat, mulțumire după comandă', tip: 'admin', cale: '/admin/automatizari' },
    { titlu: 'Pașii unei automatizări: email, pauză și „Dacă / altfel”', tip: 'admin', cale: () => '/admin/automatizari/' + IDURI.automatizareCos },
  ],
  chat_live: [
    { titlu: 'Setările chatului live de pe site', tip: 'admin', cale: '/admin/settings/store?tab=chat' },
    { titlu: 'Chatul pornește doar după ce vizitatorul acceptă cookie-urile', tip: 'nou', cale: '/', dupa: clic('#cookie-banner [data-ax-cc="setari"]') },
  ],
  donatii: [
    { titlu: 'Fereastra de donație de pe site, o dată sau lunar', tip: 'site', cale: '/', cu_donatii: true, dupa: clic('.dw-tab') },
    { titlu: 'Donațiile primite, în admin', tip: 'admin', cale: '/admin/donations' },
  ],
  membri: [
    { titlu: 'Cererile de membru, de aprobat în admin', tip: 'admin', cale: '/admin/accounts/verifications', dupa: clicText('Toate') },
    { titlu: 'Contul unui membru: tipul de membru, cotizația și codul lui', tip: 'client', cale: '/contul-meu' },
  ],
  cereri_oferta: [
    { titlu: 'Butonul „Cere ofertă” pe pagina produsului', tip: 'site', cale: '/produs/curcuma-pudra', dupa: clic('.sertar-oferta__declansator') },
    { titlu: 'Cererile de ofertă primite, în admin', tip: 'admin', cale: '/admin/cereri-oferta' },
  ],
  fisiere_cloud: [
    { titlu: 'Fișierele firmei în cloud, pe foldere, gata de preluat pentru editare', tip: 'admin', cale: '/admin/bunny', dupa: clicText('documente') },
    { titlu: 'Aplicația pentru Windows și calculatoarele conectate', tip: 'admin', cale: '/admin/bunny/app' },
  ],
  concurenta: [
    { titlu: 'Prețurile concurenților lângă ale tale, produs cu produs', tip: 'admin', cale: '/admin/competition',
      de_la: 'div:has(> #cmp-pick-partners), div:has(> .cmp-count)' },
    { titlu: 'Concurenții urmăriți, cu campaniile lor de reduceri', tip: 'admin', cale: '/admin/competition' },
  ],
  manechin: [
    { titlu: 'Manechinul de pe site: clientul alege zona și vede produsele', tip: 'site', cale: '/recomandari-pe-zone' },
    { titlu: 'Zonele manechinului și produsele alese pentru fiecare', tip: 'admin', cale: '/admin/settings/mannequin' },
  ],
  acorduri_gdpr: [
    { titlu: 'Formularul de acord, completat și semnat online', tip: 'site', cale: '/acorduri-gdpr' },
    { titlu: 'Acordurile semnate, cu datele și semnătura fiecăruia', tip: 'admin', cale: '/admin/users/gdpr-agreements', de_la: '.adm-pagina' },
  ],
  campanii: [
    { titlu: 'Campaniile programate, cu datele de început și de sfârșit', tip: 'admin', cale: '/admin/campanii' },
    { titlu: 'Bannerul de sus și insignele campaniei, pe produse', tip: 'site', cale: '/categorie/ceaiuri', cu_campanie: true },
    { titlu: 'Pagina campaniei, arătată o dată pe vizită', tip: 'site', cale: '/campanie/saptamana-ceaiurilor-demo', cu_campanie: true },
  ],
  statistici: [
    { titlu: 'Vizitatorii, paginile și comenzile, fără cookie-uri', tip: 'admin', cale: '/admin/statistici' },
    { titlu: 'De unde vin vizitatorii și ce vânzări aduce fiecare sursă', tip: 'admin', cale: '/admin/statistici', dupa: clicText('Surse') },
  ],
};

function argumente() {
  const a = { doar: null, verifica: false, faraDate: false };
  for (const arg of process.argv.slice(2)) {
    if (arg === '--verifica') a.verifica = true;
    else if (arg === '--fara-date') a.faraDate = true;
    else if (arg.startsWith('--doar=')) a.doar = arg.slice(7).split(',').map((s) => s.trim()).filter(Boolean);
    else {
      console.error('Argument necunoscut: ' + arg + ' (vezi începutul fișierului)');
      process.exit(2);
    }
  }
  if (a.doar) {
    const necunoscute = a.doar.filter((k) => !CHEI.includes(k));
    if (necunoscute.length > 0) {
      console.error('Pluginuri necunoscute (sau interne): ' + necunoscute.join(', '));
      process.exit(2);
    }
  }
  return a;
}

function citesteManifest() {
  try {
    const m = JSON.parse(fs.readFileSync(MANIFEST, 'utf8'));
    return m && typeof m.pluginuri === 'object' && m.pluginuri !== null ? m.pluginuri : {};
  } catch (e) {
    return {};
  }
}

function scrieManifest(pluginuri) {
  const ordonate = {};
  for (const cheie of CHEI) {
    if (Array.isArray(pluginuri[cheie]) && pluginuri[cheie].length > 0) ordonate[cheie] = pluginuri[cheie];
  }
  const manifest = { format: 1, generat_la: new Date().toISOString().replace(/\.\d{3}Z$/, 'Z'), latime: LATIME, inaltime: INALTIME, pluginuri: ordonate };
  fs.writeFileSync(MANIFEST, JSON.stringify(manifest, null, 2) + '\n');
}

async function intraAdmin(page, parola) {
  await page.goto(baza + '/admin/login');
  await page.fill('input[name="email"]', emailAdmin);
  await page.fill('input[name="password"]', parola);
  await Promise.all([page.waitForURL(baza + '/admin'), page.click('form[action="/admin/login"] button, form[action="/admin/login"] [type="submit"]')]);
}

async function intraClient(page, parola) {
  await page.goto(baza + '/login', { waitUntil: 'load' });
  await curataSite(page);
  const logat = await page.evaluate(async ([e, p]) => {
    const date = new FormData();
    date.append('email', e);
    date.append('password', p);
    await fetch('/login', { method: 'POST', body: date, credentials: 'same-origin' });
    // Contul meu arată adresa clientului doar dacă e logat (altfel, formularul de intrare).
    const cont = await fetch('/contul-meu', { credentials: 'same-origin' }).then((r) => r.text());
    return cont.includes(e);
  }, [emailClient, parola]);
  // Altfel pozele „client” s-ar face în tăcere ca vizitator (un coș și un checkout fără date, contul fără comenzi).
  if (!logat) throw new Error('clientul de probă ' + emailClient + ' nu s-a putut loga (parola din CMS_DEV_PAROLA?)');
}

// Id-urile de care au nevoie unele adrese (linkul de plată, automatizarea „Coș abandonat”), citite din bază prin PHP.
function citesteIduri() {
  const r = spawnSync(path.join(RADACINA, 'tools/dev/php.sh'), ['-r', `
    require 'bootstrap.php';
    $c = require 'config/app.php';
    $db = App\\Support\\Database::connection($c['db']);
    echo json_encode([
      'tokenLink' => (string) $db->query("SELECT token FROM order_payment_links WHERE status = 'pending' ORDER BY id LIMIT 1")->fetchColumn(),
      'automatizareCos' => (int) $db->query("SELECT id FROM automatizari WHERE sablon = 'cos_abandonat' ORDER BY id DESC LIMIT 1")->fetchColumn(),
      'comandaLink' => (string) $db->query("SELECT o.order_number FROM order_payment_links l JOIN orders o ON o.id = l.order_id WHERE l.status = 'pending' ORDER BY l.id LIMIT 1")->fetchColumn(),
      'comandaBt' => (string) $db->query("SELECT o.order_number FROM orders o WHERE o.deleted_at IS NULL AND o.payment_method = 'btipay' AND o.status = 'processing' AND EXISTS (SELECT 1 FROM bt_ipay_transactions t WHERE t.order_id = o.id) ORDER BY o.id DESC LIMIT 1")->fetchColumn(),
      'comandaErp' => (string) $db->query("SELECT order_number FROM orders WHERE deleted_at IS NULL AND erp_status = 'sent' AND status = 'completed' AND erp_factura_numar IS NOT NULL ORDER BY id DESC LIMIT 1")->fetchColumn(),
      'comandaPromo' => (string) $db->query("SELECT o.order_number FROM order_promo_items i JOIN orders o ON o.id = i.order_id WHERE o.deleted_at IS NULL ORDER BY o.id DESC LIMIT 1")->fetchColumn(),
    ]);`], { cwd: RADACINA, encoding: 'utf8' });
  try {
    return JSON.parse(String(r.stdout).trim().split('\n').pop());
  } catch (e) {
    throw new Error('nu pot citi id-urile din bază: ' + (r.stderr || r.stdout));
  }
}

async function main() {
  const arg = argumente();
  if (arg.verifica) {
    const v = verifica();
    afiseazaVerificarea(v);
    process.exit(v.probleme.length === 0 ? 0 : 1);
  }

  const parola = process.env.CMS_DEV_PAROLA || (fs.existsSync(path.join(dosarDev, 'admin-parola.txt'))
    ? fs.readFileSync(path.join(dosarDev, 'admin-parola.txt'), 'utf8').trim() : '');
  if (!parola) throw new Error('Lipsește parola adminului de test (CMS_DEV_PAROLA sau $CMS_DEV_DIR/admin-parola.txt).');
  const sanatate = await fetch(baza + '/health').catch(() => null);
  if (!sanatate || sanatate.status !== 200) throw new Error('Serverul de dezvoltare nu răspunde la ' + baza + '/health (tools/dev/server.sh).');

  if (!arg.faraDate) {
    console.log('== Datele de probă (tools/dev/lib/capturi-pluginuri-date.php)');
    const r = spawnSync(path.join(RADACINA, 'tools/dev/php.sh'), ['tools/dev/lib/capturi-pluginuri-date.php'], { cwd: RADACINA, stdio: 'inherit' });
    if (r.status !== 0) throw new Error('datele de probă nu s-au scris (codul ' + r.status + '; vezi $CMS_DEV_DIR/php-erori.log)');
    // Cronul newsletterului, o dată, ca pe un site (emailurile rămân în $CMS_DEV_DIR/mail): adminul automatizărilor nu mai
    // arată atunci avertismentul „Cronul newsletterului nu a rulat în ultima oră”.
    const cron = spawnSync(path.join(RADACINA, 'tools/dev/php.sh'), ['scripts/newsletter-campaigns.php'], { cwd: RADACINA, encoding: 'utf8' });
    if (cron.status !== 0) console.log('ATENȚIE: cronul newsletterului a ieșit cu codul ' + cron.status);
  }
  Object.assign(IDURI, citesteIduri());

  // Zona bunny.net falsă (fisiere_cloud), pe CMS_DEV_PORT + 62, cu fișierele scrise de pasul datelor.
  const bunny = spawn(comandaPhp, ['-S', '127.0.0.1:' + portBunny, path.join(RADACINA, 'tools/dev/lib/bunny-fals.php')], {
    env: { PATH: process.env.PATH || '', BUNNY_FALS_DOSAR: path.join(dosarLucru, 'bunny/zona'), BUNNY_FALS_CHEIE: 'cheie-zona-demo', BUNNY_FALS_ZONA: 'firma-demo' },
    stdio: 'ignore',
  });
  const opresteBunny = () => { if (bunny.exitCode === null) bunny.kill('SIGTERM'); };
  process.on('exit', opresteBunny);

  const { chromium } = require('playwright');
  let browser;
  try {
    browser = await chromium.launch({ ...LANSARE_RO, channel: 'chromium' });
  } catch (e) {
    console.log('ATENȚIE: Chromium-ul întreg lipsește (npx playwright install chromium); câmpurile de dată vor arăta „dd.mm.yyyy”.');
    browser = await chromium.launch(LANSARE_RO);
  }
  const gazda = new URL(baza).host;
  const blocate = new Set();
  const blocheaza = (context) => context.route('**/*', (ruta) => {
    const url = new URL(ruta.request().url());
    if (url.protocol === 'data:' || url.protocol === 'blob:' || url.host === gazda) return ruta.continue();
    blocate.add(url.host);
    return ruta.abort();
  });
  const contexte = {};
  const pagini = {};
  const deschide = async (tip) => {
    if (pagini[tip]) return pagini[tip];
    const ctx = await browser.newContext(tip === 'admin'
      ? { ...BROWSER_RO, viewport: { width: 1440, height: 900 } }
      : { ...BROWSER_RO, viewport: { width: 1280, height: 800 }, userAgent: UA });
    await blocheaza(ctx);
    const page = await ctx.newPage();
    page.setDefaultTimeout(10000);
    page.on('pageerror', (e) => console.log('EROARE JS ' + tip + ': ' + String(e.message || e).split('\n')[0]));
    if (tip === 'admin') await intraAdmin(page, parola);
    if (tip === 'client') await intraClient(page, parola);
    contexte[tip] = ctx;
    pagini[tip] = page;
    return page;
  };

  fs.mkdirSync(path.join(dosarLucru, 'png'), { recursive: true });
  fs.mkdirSync(DOSAR_POZE, { recursive: true });
  const manifest = citesteManifest();
  const deFacut = arg.doar || CHEI;
  const esecuri = [];
  for (const cheie of deFacut) {
    for (const f of fs.readdirSync(DOSAR_POZE)) {
      if (new RegExp('^' + cheie + '-\\d+\\.webp$').test(f)) fs.unlinkSync(path.join(DOSAR_POZE, f));
    }
    const facute = [];
    for (const shot of (POZE[cheie] || []).slice(0, 4)) {
      const n = facute.length + 1;
      const png = path.join(dosarLucru, 'png', cheie + '-' + n + '.png');
      const webp = path.join(DOSAR_POZE, cheie + '-' + n + '.webp');
      let contextNou = null;
      let cale = '';
      try {
        let page;
        if (shot.tip === 'nou') {
          // Un vizitator care intră prima dată: bannerul de cookie-uri e încă deschis.
          contextNou = await browser.newContext({ ...BROWSER_RO, viewport: { width: 1280, height: 800 }, userAgent: UA });
          await blocheaza(contextNou);
          page = await contextNou.newPage();
          page.setDefaultTimeout(10000);
        } else {
          page = await deschide(shot.tip);
        }
        if (shot.pregateste) await shot.pregateste(page);
        cale = typeof shot.cale === 'function' ? shot.cale() : shot.cale;
        // Din site (Referer al site-ului), ca un vizitator care navighează: pagina campaniei nu se mai arată la fiecare pas.
        const raspuns = await page.goto(baza + cale, { waitUntil: 'load', referer: shot.tip === 'admin' ? undefined : baza + '/' });
        if (!raspuns || raspuns.status() >= 400) throw new Error('răspunsul ' + (raspuns ? raspuns.status() : 'lipsă') + ' la ' + cale);
        if (shot.tip === 'nou') {
          const popup = page.locator('#welcome-popup [data-welcome-popup-close]').first();
          if (await popup.isVisible().catch(() => false)) await popup.click();
        } else if (shot.tip !== 'admin') {
          await curataSite(page);
        }
        if (shot.dupa) await shot.dupa(page);
        await asteaptaLinistea(page);
        if (shot.ecran) { await adreseDeExemplu(page); await page.screenshot({ path: png }); }
        else if (shot.tip === 'admin') await capturaAdmin(page, shot, png);
        else await capturaSite(page, shot, png);
        const { octeti, calitate } = convertesteWebp(png, webp, await culoareFundal(page));
        if (contextNou) await contextNou.close();
        fs.unlinkSync(png);
        facute.push({ fisier: cheie + '-' + n + '.webp', titlu: shot.titlu });
        console.log('OK    ' + cheie + '-' + n + '.webp  ' + Math.round(octeti / 1024) + ' KB (calitate ' + calitate + ')  ' + cale);
      } catch (e) {
        if (contextNou) await contextNou.close().catch(() => {});
        esecuri.push(cheie + ': ' + shot.titlu + ' — ' + String(e.message || e).split('\n')[0]);
        console.log('EȘEC  ' + cheie + ': ' + String(e.message || e).split('\n')[0]);
        if (fs.existsSync(png)) fs.unlinkSync(png);
      }
    }
    if (facute.length > 0) manifest[cheie] = facute;
    else delete manifest[cheie];
  }
  await browser.close();
  opresteBunny();
  scrieManifest(manifest);
  try { fs.rmSync(path.join(dosarLucru, 'png'), { recursive: true, force: true }); } catch (e) { /* nimic */ }

  console.log('');
  if (blocate.size > 0) console.log('Cereri oprite spre alte servere: ' + [...blocate].sort().join(', '));
  for (const e of esecuri) console.log('EȘEC  ' + e);
  const v = verifica();
  afiseazaVerificarea(v);
  process.exit(v.probleme.length === 0 && esecuri.length === 0 ? 0 : 1);
}

main().catch((e) => {
  console.error('EROARE: ' + (e && e.stack ? e.stack : e));
  process.exit(1);
});
