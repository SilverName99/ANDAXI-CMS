// Builderul newsletterului în Chromium (tools/dev/test-newsletter.php, partea G), deviceScaleFactor 1, pe un newsletter nou
// făcut ca din admin („Newsletter nou”). Varianta „C – clasic, curățat” (26 nov 2026): previzualizarea Desktop / Mobil în același
// loc ca pânza (680 / 375 px, emailul randat de server, de fiecare dată într-un cadru izolat nou), pânza identică cu emailul
// (blocurile lipite, aceeași înălțime ca emailul randat), eticheta blocului ales și într-o coloană, scrisul pe pânză (bara
// B / I / U / link / culoare) cu textul curățat, încărcarea pozelor prin tragere și lipire, Anulează / Refă, salvarea automată,
// tastatura, 1366 px; „Alege un șablon” (G14–G19: galeria cu miniaturi, grupurile Toate / Magazin / Blog / Simple, previzualizarea,
// întrebarea, Anulează, exact blocurile șabloanelor, 390 px); mișcarea pe pânză (G20, cu și fără „mișcare redusă”); pozele de exemplu
// și blocul „Articole blog” (G21, 30 nov 2026); blocul „Countdown” (G22, 3 dec 2026); „Produse” în coloane, cu „Produsele din ultima
// comandă” (G23, 3 dec 2026); „Tăiat” în bara de text (G7b), un bloc „Cod HTML” cu cod rău care nu rulează în pagina adminului (G8b) și blocurile
// noi (Cod HTML, contur și colțuri, coloanele păstrate pe telefon) cu pânza = emailul (G24, 11 dec 2026). Variabile: CMS_DEV_URL, CMS_DEV_ADMIN_EMAIL, CMS_DEV_PAROLA, CMS_DEV_CAPTURI (dosarul capturilor,
// opțional). Scrie pe stdout un JSON cu rezultatele.
'use strict';

const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const baza = process.env.CMS_DEV_URL || 'http://127.0.0.1:8701';
const capturi = process.env.CMS_DEV_CAPTURI || '';
const rezultate = [];
const nota = (eticheta, ok, detalii) => rezultate.push({ eticheta, ok: !!ok, detalii: detalii || '' });

// Starea previzualizării: cadrul de acum (marcat, ca să se vadă dacă e altul), mărimea lui, textul și înălțimea emailului.
async function stare(pagina) {
  const s = await pagina.evaluate(() => {
    const cadru = document.getElementById('eb-preview-iframe');
    const incarcare = document.getElementById('eb-preview-loading');
    const r = cadru.getBoundingClientRect();
    if (!cadru.dataset.testNr) cadru.dataset.testNr = String((window.__nrCadru = (window.__nrCadru || 0) + 1));
    return {
      nr: cadru.dataset.testNr,
      afisat: getComputedStyle(cadru).display !== 'none' && r.width > 0 && r.height > 0,
      latime: Math.round(r.width),
      inaltime: cadru.style.height,
      incarcare: getComputedStyle(incarcare).display === 'none' ? '' : incarcare.textContent,
    };
  });
  const element = await pagina.$('#eb-preview-iframe');
  const frame = element ? await element.contentFrame() : null;
  s.text = '';
  s.inaltimeEmail = 0;
  s.card = 0;
  s.html = '';
  if (frame) {
    try {
      const d = await frame.evaluate(() => ({ text: document.body ? document.body.innerText : '', h: document.body ? Math.ceil(document.body.getBoundingClientRect().height) : 0,
        card: document.querySelector('.nl-card') ? document.querySelector('.nl-card').getBoundingClientRect().height : 0, html: document.documentElement.outerHTML }));
      s.text = d.text;
      s.inaltimeEmail = d.h;
      s.card = d.card;
      s.html = d.html;
    } catch (e) {
      s.text = '';
    }
  }
  return s;
}

async function clic(pagina, mod, asteapta) {
  await pagina.click('.eb-preview-tabs button[data-preview="' + mod + '"]');
  if (mod === 'edit') return null;
  if (asteapta === false) return null;
  // Emailul în cadru și înălțimea trimisă de el (cadrul nou pornește de la 600px).
  await pagina.waitForFunction(() => {
    const c = document.getElementById('eb-preview-iframe');
    return c && getComputedStyle(c).display !== 'none' && c.style.height !== '600px';
  }, null, { timeout: 15000 });
  await pagina.waitForTimeout(200);
  return stare(pagina);
}

const blocuri = (pagina) => pagina.evaluate(() => window.ebBuilder.blocuri());
const indexTip = async (pagina, tip, ultimul) => {
  const b = (await blocuri(pagina)).map((x) => x.type);
  return ultimul ? b.lastIndexOf(tip) : b.indexOf(tip);
};

(async () => {
  const browser = await chromium.launch();
  try {
    const context = await browser.newContext({ viewport: { width: 1920, height: 1080 }, deviceScaleFactor: 1 });
    await context.route('**/*', (ruta) => {
      const adresa = ruta.request().url();
      return adresa.startsWith(baza) || adresa.startsWith('data:') ? ruta.continue() : ruta.abort();
    });
    const pagina = await context.newPage();
    const erori = [];
    pagina.on('pageerror', (e) => erori.push(String(e)));
    let raspunsPrompt = null;
    // „Continui?” (un șablon peste conținut, plecarea cu modificări): da; linkul din bara de text: adresa testului.
    pagina.on('dialog', (d) => (d.type() === 'prompt' ? (raspunsPrompt !== null ? d.accept(raspunsPrompt) : d.dismiss())
      : (d.type() === 'confirm' || d.type() === 'beforeunload' ? d.accept() : d.dismiss())).catch(() => {}));

    await pagina.goto(baza + '/admin/login', { waitUntil: 'load' });
    await pagina.fill('input[name="email"]', process.env.CMS_DEV_ADMIN_EMAIL || 'admin@exemplu.ro');
    await pagina.fill('input[name="password"]', process.env.CMS_DEV_PAROLA || '');
    await Promise.all([pagina.waitForNavigation({ waitUntil: 'load' }), pagina.press('input[name="password"]', 'Enter')]);

    // Un newsletter nou, ca din butonul „Newsletter nou” (header, text și buton), fără șablon ales.
    await pagina.goto(baza + '/admin/emails/newsletters?tab=campaigns', { waitUntil: 'load' });
    await pagina.evaluate(() => {
      const f = document.querySelector('#campaign-create-modal form');
      f.campaign_name.value = 'Test builder (browser)';
      f.campaign_subject.value = 'Previzualizarea builderului';
    });
    await Promise.all([pagina.waitForNavigation({ waitUntil: 'load' }), pagina.evaluate(() => document.querySelector('#campaign-create-modal form').requestSubmit())]);
    await pagina.waitForSelector('#eb-starter-modal', { state: 'visible', timeout: 5000 }).catch(() => {});
    await pagina.evaluate(() => window.ebCloseStarterModal && window.ebCloseStarterModal());
    const adresaBuilder = pagina.url();
    const idCampanie = Number(new URL(adresaBuilder).searchParams.get('id'));

    // G1–G2: Desktop → Mobil → Editez → Desktop → Mobil → Desktop, înainte de orice salvare.
    const pasi = [];
    for (const mod of ['desktop', 'mobile', 'edit', 'desktop', 'mobile', 'desktop']) {
      const s = await clic(pagina, mod);
      if (s) pasi.push(Object.assign({ mod }, s));
    }
    const vede = pasi.every((s) => s.afisat && s.incarcare === '' && s.text.includes('Titlul Newsletter-ului') && s.text.includes('Află mai multe'));
    const latimi = pasi.every((s) => s.latime === (s.mod === 'mobile' ? 375 : 680));
    const noi = new Set(pasi.map((s) => s.nr)).size === pasi.length;
    const locPanza = await pagina.evaluate(() => ({ panza: document.getElementById('eb-canvas-scroll').hidden, pane: document.getElementById('eb-preview-pane').hidden }));
    nota('G1 Desktop → Mobil → Editez → Desktop → Mobil → Desktop pe un newsletter nesalvat: de fiecare dată emailul (titlul, butonul) '
      + 'într-un cadru izolat nou, vizibil, de 680 / 375 px (în locul pânzei), fără „Se generează…”', vede && latimi && noi && locPanza.panza && !locPanza.pane,
      JSON.stringify(pasi.map((s) => ({ mod: s.mod, nr: s.nr, afisat: s.afisat, latime: s.latime, incarcare: s.incarcare, text: s.text.slice(0, 40) }))));
    const desktop = pasi.filter((s) => s.mod === 'desktop').map((s) => s.inaltime);
    const mobil = pasi.filter((s) => s.mod === 'mobile').map((s) => s.inaltime);
    nota('G2 înălțimea cadrului e a emailului (body), aceeași la fiecare Desktop și la fiecare Mobil', new Set(desktop).size === 1 && new Set(mobil).size === 1
      && pasi.every((s) => s.inaltime === s.inaltimeEmail + 'px') && (await pagina.$eval('#eb-preview-iframe', (c) => c.getAttribute('sandbox'))) === 'allow-scripts',
      JSON.stringify(pasi.map((s) => [s.mod, s.inaltime, s.inaltimeEmail])));

    // G3: răspunsurile întârziate. Primul răspuns (Desktop) vine după al doilea (Mobil): rămâne Mobil.
    let intarziat = true;
    await pagina.route('**/admin/emails/builder/preview', async (ruta) => {
      if (intarziat) {
        intarziat = false;
        await new Promise((r) => setTimeout(r, 1500));
      }
      await ruta.continue();
    });
    await clic(pagina, 'edit');
    await clic(pagina, 'desktop', false);
    await pagina.waitForTimeout(100);
    await clic(pagina, 'mobile', false);
    await pagina.waitForTimeout(2500);
    const dupaIntarziere = await stare(pagina);
    nota('G3 Desktop și imediat Mobil, cu răspunsul pentru Desktop venit ultimul: rămâne previzualizarea Mobil (375 px), nu cea de Desktop',
      dupaIntarziere.latime === 375 && dupaIntarziere.text.includes('Titlul Newsletter-ului'), JSON.stringify(Object.assign({}, dupaIntarziere, { html: '' })));
    await pagina.unroute('**/admin/emails/builder/preview');

    // G4: o eroare (sesiunea expirată: serverul trimite la /admin/login) se spune omului.
    await pagina.route('**/admin/emails/builder/preview', (ruta) => ruta.fulfill({ status: 200, contentType: 'text/html', body: '<!doctype html><title>Login</title>' }));
    await clic(pagina, 'edit');
    await clic(pagina, 'desktop', false);
    await pagina.waitForTimeout(800);
    const eroare = await stare(pagina);
    nota('G4 un răspuns care nu e previzualizarea (sesiune expirată): mesajul de eroare, nu „Se generează previzualizarea…” fără sfârșit',
      eroare.incarcare !== '' && !eroare.incarcare.startsWith('Se generează') && !eroare.afisat, JSON.stringify(Object.assign({}, eroare, { html: '' })));
    await pagina.unroute('**/admin/emails/builder/preview');
    await clic(pagina, 'edit');

    // G5: Titlu (Header) tras în coloana din stânga a unei secțiuni 2 coloane: se vede, iar blocul ales are eticheta „Titlu” vizibilă.
    await pagina.locator('.eb-block-btn[data-block-type="columns_2"]').dragTo(pagina.locator('#eb-canvas'), { targetPosition: { x: 300, y: 5 } });
    await pagina.waitForTimeout(200);
    const iCol = await indexTip(pagina, 'columns_2');
    await pagina.locator('.eb-block-btn[data-block-type="header"]').dragTo(pagina.locator('.eb-col-cell[data-col-ci="0"]').first());
    await pagina.waitForTimeout(300);
    const panza = await pagina.evaluate((i) => {
      const sub = document.querySelector('.eb-sub.is-sel');
      const titlu = sub && sub.querySelector('[data-edit]');
      const et = sub && sub.querySelector('.eb-eticheta');
      const bloc = window.ebBuilder.blocuri()[i];
      let fundal = 'rgba(0, 0, 0, 0)';
      for (let el = titlu; el && fundal === 'rgba(0, 0, 0, 0)'; el = el.parentElement) fundal = getComputedStyle(el).backgroundColor;
      const r = et ? et.getBoundingClientRect() : null;
      // Eticheta nu primește clicuri (pointer-events: none); pentru întrebarea „ce e deasupra în acel punct” le primește o clipă.
      if (et) et.style.pointerEvents = 'auto';
      const sus = r ? document.elementFromPoint(r.left + 3, r.top + 3) : null;
      if (et) et.style.pointerEvents = '';
      return { text: titlu ? titlu.innerText : '', culoare: titlu ? getComputedStyle(titlu).color : '', fundal, sub: bloc && bloc.columns && bloc.columns[0] && bloc.columns[0][0],
        eticheta: et ? et.textContent : '', etichetaVizibila: !!(r && r.width > 10 && r.height > 8 && sus && et.contains(sus)), panou: document.getElementById('eb-props-titlu').textContent };
    }, iCol);
    if (capturi) await pagina.locator('.eb-sub.is-sel').first().screenshot({ path: path.join(capturi, 'builder-coloana-titlu.png') }).catch(() => {});
    const s5 = await clic(pagina, 'desktop');
    const element5 = await pagina.$('#eb-preview-iframe');
    const frame5 = element5 ? await element5.contentFrame() : null;
    const email5 = frame5 ? await frame5.evaluate(() => {
      const el = Array.from(document.querySelectorAll('.nl-col-div .nl-text-desktop')).find((x) => x.textContent.includes('Titlul tău'));
      if (!el) return null;
      let fundal = 'rgba(0, 0, 0, 0)';
      for (let p = el; p && fundal === 'rgba(0, 0, 0, 0)'; p = p.parentElement) fundal = getComputedStyle(p).backgroundColor;
      return { culoare: getComputedStyle(el).color, fundal };
    }) : null;
    nota('G5 Titlu tras în coloana din stânga a unei secțiuni 2 coloane: textul se vede pe pânză și în email (text închis pe coloana albă), iar '
      + 'blocul ales din coloană are eticheta „Titlu” vizibilă (deasupra lui, nu ascunsă) și panoul lui', panza.text.includes('Titlul tău')
      && panza.culoare !== panza.fundal && panza.culoare !== 'rgb(255, 255, 255)' && panza.sub && panza.sub.type === 'header' && panza.sub.text_color === '#1f2937'
      && panza.eticheta === 'Titlu' && panza.etichetaVizibila && panza.panou.startsWith('Titlu') && s5 && email5 && email5.culoare !== email5.fundal,
      JSON.stringify({ panza, email5 }));
    await clic(pagina, 'edit');

    // G6: pânza e emailul: blocurile lipite (fără nicio bandă gri între ele) și aceeași înălțime ca emailul randat de server la 680 px.
    // Fără produse (se aleg la trimitere): un logo, un meniu, titlul, o poză cu o linie albă de 1 px sus (încărcată în galerie, ca un om),
    // textul, butonul, codul; puse ca un șablon ales (ebApplyStarter), deci prin istoric, ca orice schimbare.
    const pozaLinie = await pagina.evaluate(async (csrf) => {
      const c = document.createElement('canvas');
      c.width = 600; c.height = 120;
      const x = c.getContext('2d');
      x.fillStyle = '#ffffff'; x.fillRect(0, 0, 600, 1);
      x.fillStyle = '#2f6b4f'; x.fillRect(0, 1, 600, 119);
      const blob = await new Promise((r) => c.toBlob(r, 'image/png'));
      const fd = new FormData();
      fd.append('raspuns', 'json');
      fd.append('image_files[]', new File([blob], 'banner-linie-alba.png', { type: 'image/png' }));
      const r = await fetch('/admin/gallery/bulk-upload', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } });
      const d = await r.json();
      return d && d.imagini && d.imagini[0] ? d.imagini[0].url : '';
    }, await pagina.evaluate(() => window.EB_DATE.csrf));
    await pagina.evaluate((poza) => {
      window.EB_DATE.sabloane.__test = [
        { type: 'logo', background: '#ffffff', width: 160, padding_top: 20, padding_bottom: 16, text_color: '#0f766e', font_size: 26 },
        { type: 'menu', background: '#2f6b4f', text_color: '#ffffff', items: [{ label: 'Ceaiuri', url: '/categorie/ceaiuri' }, { label: 'Miere', url: '/categorie/miere' }], padding_top: 8, padding_bottom: 8 },
        { type: 'header', content: 'Toamna vine cu ceaiuri noi', align: 'center', font_size: 30, font_size_mobile: 22, background: '#cfe0c3', text_color: '#1f3d2e', padding_top: 28, padding_bottom: 28 },
        { type: 'image', image_url: poza, alt: 'banner', width: 100, background: '#2f6b4f' },
        { type: 'text', content: 'Am pregătit <b>trei</b> produse pentru serile mai reci.\nPână duminică ai transport gratuit.', align: 'center', font_size: 15, background: '#ffffff', text_color: '#374151', padding_top: 20, padding_bottom: 20, padding_left: 32, padding_right: 32 },
        { type: 'button', label: 'Vezi oferta', url: '/magazin', background: '#ffffff', button_color: '#2f6b4f', padding_bottom: 20 },
        { type: 'coupon', code: 'TOAMNA20', content: 'Folosește codul:', background: '#f6f8f5', padding_top: 16, padding_bottom: 16 },
      ];
      window.ebApplyStarter('magazin:__test');
    }, pozaLinie);
    await pagina.waitForTimeout(600);
    const lipit = await pagina.evaluate(() => {
      const cards = Array.from(document.querySelectorAll('#eb-canvas > .eb-bloc'));
      const goluri = [];
      for (let k = 1; k < cards.length; k++) goluri.push(Math.round((cards[k].getBoundingClientRect().top - cards[k - 1].getBoundingClientRect().bottom) * 100) / 100);
      const email = document.getElementById('eb-canvas');
      const re = email.getBoundingClientRect();
      // Linia albă de sus a pozei: pixelul de sub marginea de sus a blocului Imagine e alb (nu gri, nu acoperit).
      const img = cards[3].querySelector('img');
      return { goluri, inaltime: re.height, n: cards.length, primSus: Math.round(cards[0].getBoundingClientRect().top - re.top), ultimJos: Math.round(re.bottom - cards[cards.length - 1].getBoundingClientRect().bottom),
        imgSus: img ? Math.round(img.getBoundingClientRect().top - cards[3].getBoundingClientRect().top) : -1, imgLat: img ? Math.round(img.getBoundingClientRect().width) : 0 };
    });
    if (capturi) await pagina.locator('#eb-canvas').screenshot({ path: path.join(capturi, 'builder-panza.png') }).catch(() => {});
    const s6 = await clic(pagina, 'desktop');
    nota('G6 pânza arată emailul: blocurile lipite (0 px între oricare două, 0 px sus și jos), poza cu linia ei albă de 1 px lipită de blocul de '
      + 'deasupra, pe toată lățimea, iar înălțimea emailului de pe pânză = înălțimea emailului randat de server la 680 px (±1 px)',
      /^\/uploads\/gallery\//.test(pozaLinie) && lipit.n === 7 && lipit.goluri.every((g) => g === 0) && lipit.primSus === 1 && lipit.ultimJos === 1 && lipit.imgSus === 0 && lipit.imgLat === 678
      && s6 && Math.abs((lipit.inaltime) - s6.card) <= 1, JSON.stringify({ lipit, card: s6 && s6.card }));
    await clic(pagina, 'edit');

    // G7: scrisul pe pânză. Clic pe text, scris, Îngroșat, Enter, link (din bara), culoare; lipirea aduce doar text; serverul curăță.
    const iText = await indexTip(pagina, 'text');
    await pagina.click(`#eb-canvas [data-block-index="${iText}"] [data-edit]`);
    await pagina.waitForTimeout(150);
    const bara = await pagina.evaluate(() => !document.getElementById('eb-bara-text').hidden);
    await pagina.keyboard.press('Control+A');
    await pagina.keyboard.type('Bună ziua');
    await pagina.keyboard.press('Shift+Home');
    await pagina.click('#eb-bara-text [data-cmd="bold"]');
    await pagina.keyboard.press('End');
    await pagina.click('#eb-bara-text [data-cmd="bold"]');
    await pagina.keyboard.press('Enter');
    await pagina.keyboard.type('vezi oferta');
    for (let k = 0; k < 'oferta'.length; k++) await pagina.keyboard.press('Shift+ArrowLeft');
    raspunsPrompt = 'https://exemplu.ro/oferta?a=1&b=2';
    await pagina.click('#eb-bara-text [data-cmd="link"]');
    raspunsPrompt = null;
    await pagina.keyboard.press('End');
    await pagina.keyboard.type(' azi');
    for (let k = 0; k < 'azi'.length; k++) await pagina.keyboard.press('Shift+ArrowLeft');
    await pagina.waitForTimeout(100);
    await pagina.$eval('#eb-bara-culoare', (el) => { el.value = '#cc0000'; el.dispatchEvent(new Event('input', { bubbles: true })); el.dispatchEvent(new Event('change', { bubbles: true })); });
    await pagina.keyboard.press('End');
    // Lipirea: HTML cu un script și o poză cu onerror ajunge ca text simplu.
    await pagina.evaluate(() => {
      const el = document.querySelector('#eb-canvas [contenteditable="true"]');
      const dt = new DataTransfer();
      dt.setData('text/html', '<img src=x onerror="window.__xss=1"><b onmouseover="window.__xss=2">lipit</b>');
      dt.setData('text/plain', ' <img src=x onerror=alert(1)>');
      el.dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true }));
    });
    await pagina.waitForTimeout(200);
    const scris = (await blocuri(pagina))[iText].content;
    const asteptat = '<b>Bună ziua</b>\nvezi <a href="https://exemplu.ro/oferta?a=1&b=2">oferta</a> <span style="color:#cc0000">azi <img src=x onerror=alert(1)></span>';
    if (capturi) await pagina.screenshot({ path: path.join(capturi, 'builder-scris.png') });
    await pagina.keyboard.press('Escape');
    const s7 = await clic(pagina, 'desktop');
    const xss = await pagina.evaluate(() => window.__xss || 0);
    nota('G7 scrisul pe pânză: bara B / I / U / link / culoare apare, textul ajunge în bloc în formatul de până acum (îngroșat, rând nou, link cu &, '
      + 'culoarea ca <span style="color:#…">); lipirea aduce doar text; emailul randat de server are etichetele, fără <img> și fără on…, nimic rulat',
      bara && scris === asteptat && xss === 0 && s7 && s7.html.includes('<b>Bună ziua</b><br>vezi <a href="https://exemplu.ro/oferta?a=1&amp;b=2">oferta</a> <span style="color:#cc0000">azi &lt;img src=x onerror=alert(1)&gt;</span>')
      && !/<img[^>]*onerror/i.test(s7.html), JSON.stringify({ bara, scris, xss, html: s7 && (s7.html.match(/<b>Bună[^\n]{0,300}/) || [''])[0] }));
    await clic(pagina, 'edit');
    // G7b (11 dec 2026): „Tăiat” din bară (S) și cu Ctrl+Shift+X: în text <s>…</s>, iar emailul randat de server îl are tăiat.
    await pagina.click(`#eb-canvas [data-block-index="${iText}"]`, { position: { x: 5, y: 5 } });
    await pagina.fill('#eb-props-body textarea[data-k="content"]', 'Preț vechi nou x');
    await pagina.waitForTimeout(150);
    const alegeText = (cuvant, ultimul) => pagina.evaluate(({ i, cuvant, ultimul }) => {
      const el = document.querySelector(`#eb-canvas [data-block-index="${i}"] [data-edit]`);
      el.focus();
      const noduri = [];
      const w = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
      while (w.nextNode()) noduri.push(w.currentNode);
      const n = ultimul ? noduri[noduri.length - 1] : noduri.find((x) => x.nodeValue.includes(cuvant));
      const k = ultimul ? n.nodeValue.lastIndexOf(cuvant) : n.nodeValue.indexOf(cuvant);
      window.getSelection().setBaseAndExtent(n, k, n, k + cuvant.length);
    }, { i: iText, cuvant, ultimul });
    await pagina.click(`#eb-canvas [data-block-index="${iText}"] [data-edit]`);
    await pagina.waitForTimeout(150);
    await alegeText('vechi', false);
    await pagina.waitForTimeout(80);
    const butonS = await pagina.evaluate(() => { const b = document.querySelector('#eb-bara-text [data-cmd="strikeThrough"]');
      return b ? { titlu: b.title, eticheta: b.getAttribute('aria-label'), taiat: getComputedStyle(b.querySelector('s') || b).textDecorationLine,
        vizibil: !document.getElementById('eb-bara-text').hidden } : null; });
    await pagina.click('#eb-bara-text [data-cmd="strikeThrough"]');
    await pagina.waitForTimeout(80);
    await alegeText('x', true);
    await pagina.keyboard.press('Control+Shift+X');
    await pagina.waitForTimeout(150);
    const scrisS = (await blocuri(pagina))[iText].content;
    await pagina.keyboard.press('Escape');
    const s7b = await clic(pagina, 'desktop');
    nota('G7b „Tăiat” în bara de text: butonul S („Tăiat (Ctrl+Shift+X)”, cu litera tăiată) taie cuvântul ales, Ctrl+Shift+X la fel; în bloc <s>…</s> '
      + '(formatul de până acum), iar emailul randat de server are <s>', butonS && butonS.titlu === 'Tăiat (Ctrl+Shift+X)' && butonS.eticheta === 'Tăiat (Ctrl+Shift+X)'
      && butonS.taiat.includes('line-through') && butonS.vizibil && scrisS === 'Preț <s>vechi</s> nou <s>x</s>'
      && s7b && s7b.html.includes('Preț <s>vechi</s> nou <s>x</s>'), JSON.stringify({ butonS, scrisS, html: s7b && (s7b.html.match(/Preț[^\n]{0,80}/) || [''])[0] }));
    await clic(pagina, 'edit');
    // Panoul (câmpul „Textul”) și pânza arată același text; un text pus în panou cu cod nu rulează pe pânză.
    await pagina.click(`#eb-canvas [data-block-index="${iText}"]`, { position: { x: 5, y: 5 } });
    await pagina.fill('#eb-props-body textarea[data-k="content"]', 'X <b onmouseover="window.__xss=3">y</b> <img src=x onerror="window.__xss=4"> <a href="javascript:window.__xss=5">z</a>');
    await pagina.waitForTimeout(200);
    const panzaRau = await pagina.evaluate((i) => {
      const el = document.querySelector(`#eb-canvas [data-block-index="${i}"] [data-edit]`);
      el.querySelectorAll('b,a').forEach((x) => { x.dispatchEvent(new MouseEvent('mouseover', { bubbles: true })); x.click && x.click(); });
      return { img: el.querySelectorAll('img').length, on: Array.from(el.querySelectorAll('*')).some((x) => Array.from(x.attributes).some((a) => /^on/i.test(a.name))),
        href: Array.from(el.querySelectorAll('a')).map((a) => a.getAttribute('href')), xss: window.__xss || 0 };
    }, iText);
    nota('G8 un text cu cod scris în panou nu rulează pe pânză: fără <img>, fără atribute on…, linkul javascript: devine „#”',
      panzaRau.img === 0 && !panzaRau.on && panzaRau.href.every((h) => h === '#') && panzaRau.xss === 0, JSON.stringify(panzaRau));
    // G8b (11 dec 2026): codul lipit într-un bloc „Cod HTML” (scris și lipit în panou) nu rulează în pagina adminului: pe pânză e un cadru cu
    // sandbox fără allow-scripts, codul din el e curățat (fără script, fără on…), nimic din el nu ajunge în DOM-ul adminului.
    await pagina.click('.eb-block-btn[data-block-type="html"]');
    await pagina.waitForTimeout(150);
    const iHtml = await indexTip(pagina, 'html');
    const codRau = '<!DOCTYPE html><html><head><script>window.__xss=10</script><style>p{color:#b91c1c}</style></head><body onload="window.__xss=11">'
      + '<p>Cod lipit</p><img src=x onerror="window.__xss=12"><svg onload="window.__xss=13"></svg><iframe srcdoc="<script>parent.__xss=14</script>"></iframe>'
      + '<a href="javascript:window.__xss=15">j</a><form><button formaction="javascript:window.__xss=16">b</button></form></body></html>';
    await pagina.fill('#eb-props-body textarea[data-cod-html]', codRau.slice(0, 40));
    await pagina.evaluate((cod) => {
      const ta = document.querySelector('#eb-props-body textarea[data-cod-html]');
      ta.focus();
      const dt = new DataTransfer();
      dt.setData('text/plain', cod);
      // Lipirea în câmp: textul ajunge în textarea ca text (comportamentul browserului), apoi evenimentul input.
      ta.value = cod;
      ta.dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: false }));
      ta.dispatchEvent(new Event('input', { bubbles: true }));
    }, codRau);
    await pagina.waitForFunction((i) => { const f = document.querySelector(`#eb-canvas [data-block-index="${i}"] iframe.eb-html-cadru`);
      return f && f.contentDocument && f.contentDocument.body && f.contentDocument.body.textContent.includes('Cod lipit'); }, iHtml, { timeout: 8000 }).catch(() => {});
    await pagina.waitForTimeout(600);
    const htmlRau = await pagina.evaluate((i) => {
      const bloc = document.querySelector(`#eb-canvas [data-block-index="${i}"]`);
      const f = bloc && bloc.querySelector('iframe.eb-html-cadru');
      const d = f && f.contentDocument;
      return { cadre: bloc ? bloc.querySelectorAll('iframe').length : 0, sandbox: f ? f.getAttribute('sandbox') : null, xss: window.__xss || 0,
        imgAdmin: document.querySelectorAll('#eb-canvas img[onerror], #eb-canvas svg, #eb-canvas script').length,
        script: d ? d.querySelectorAll('script, iframe, svg, form, button').length : -1,
        on: d ? Array.from(d.querySelectorAll('*')).some((x) => Array.from(x.attributes).some((a) => /^on|^srcdoc$|^formaction$/i.test(a.name))) : true,
        href: d ? Array.from(d.querySelectorAll('a')).map((a) => a.getAttribute('href')) : [], culoare: d && d.querySelector('p') ? getComputedStyle(d.querySelector('p')).color : '',
        inaltime: f ? parseFloat(f.style.height) : 0, clicuri: f ? getComputedStyle(f).pointerEvents : '', cod: window.ebBuilder.blocuri()[i].cod.length };
    }, iHtml);
    const previzHtml = await pagina.evaluate((b) => fetch('/admin/emails/builder/preview', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
      body: 'blocks_json=' + encodeURIComponent(JSON.stringify(b)) + '&subject=x' }).then((r) => r.json()), await blocuri(pagina));
    // Doar blocul „Cod HTML” din email (textul de mai sus are, scris ca text, un „onerror” din G8).
    const blocEmail = ((/<div class="nl-html-[0-9a-f]{10}"[\s\S]*?<\/div><\/td><\/tr><\/table>/.exec((previzHtml && previzHtml.html) || '')) || [''])[0];
    nota('G8b un cod cu <script>, onload / onerror, svg, iframe srcdoc, javascript: și formaction lipit într-un bloc „Cod HTML” nu rulează în pagina adminului: '
      + 'pe pânză un cadru cu sandbox="allow-same-origin" (fără allow-scripts, fără clicuri), cu codul curățat (stilul lipit rămâne în cadru), nimic în DOM-ul '
      + 'adminului; nici în emailul randat de server', htmlRau.cadre === 1 && htmlRau.sandbox === 'allow-same-origin' && htmlRau.xss === 0 && htmlRau.imgAdmin === 0
      && htmlRau.script === 0 && !htmlRau.on && htmlRau.href.every((h) => h === null) && htmlRau.culoare === 'rgb(185, 28, 28)' && htmlRau.inaltime > 10
      && htmlRau.clicuri === 'none' && htmlRau.cod === codRau.length && previzHtml && previzHtml.ok && blocEmail.includes('Cod lipit')
      && !/<script|onerror|onload|javascript:|srcdoc|formaction|<svg|<iframe|<form|<button/i.test(blocEmail) && !/<script/i.test(previzHtml.html),
      JSON.stringify({ htmlRau, blocEmail: blocEmail.slice(0, 400) }));
    // Blocul de probă pleacă (restul testelor numără blocurile).
    await pagina.click(`#eb-canvas [data-block-index="${iHtml}"]`, { position: { x: 4, y: 4 } });
    await pagina.click('#eb-canvas .eb-bloc.is-sel [data-act="sterge"]');
    await pagina.waitForTimeout(300);

    // G9: pozele prin tragere (în panoul blocului Imagine și în „Alege imagine”) și prin lipire: intră în galerie, ajung în bloc.
    const pozaFisier = async (unde, cum) => pagina.evaluate(async ({ unde, cum }) => {
      const c = document.createElement('canvas');
      c.width = 30; c.height = 20;
      const x = c.getContext('2d'); x.fillStyle = cum === 'lipire' ? '#c2410c' : '#1d4ed8'; x.fillRect(0, 0, 30, 20);
      const blob = await new Promise((r) => c.toBlob(r, 'image/png'));
      const dt = new DataTransfer();
      dt.items.add(new File([blob], 'poza-' + cum + '.png', { type: 'image/png' }));
      if (cum === 'lipire') {
        document.dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true }));
      } else {
        const el = document.querySelector(unde);
        el.dispatchEvent(new DragEvent('dragover', { dataTransfer: dt, bubbles: true, cancelable: true }));
        el.dispatchEvent(new DragEvent('drop', { dataTransfer: dt, bubbles: true, cancelable: true }));
      }
    }, { unde, cum });
    const iImg = await indexTip(pagina, 'image');
    await pagina.click(`#eb-canvas [data-block-index="${iImg}"]`);
    await pagina.waitForSelector('#eb-props-body [data-drop-poza="image_url"]');
    await pozaFisier('#eb-props-body [data-drop-poza="image_url"]', 'tragere');
    await pagina.waitForFunction((i) => /poza-tragere/.test(window.ebBuilder.blocuri()[i].image_url || ''), iImg, { timeout: 10000 }).catch(() => {});
    const dupaTragere = (await blocuri(pagina))[iImg].image_url;
    await pagina.click('#eb-props-body [data-alege-galerie="image_url"]');
    await pagina.waitForSelector('#eb-img-modal', { state: 'visible' });
    await pozaFisier('#eb-img-drop', 'fereastra');
    await pagina.waitForFunction((i) => /poza-fereastra/.test(window.ebBuilder.blocuri()[i].image_url || ''), iImg, { timeout: 10000 }).catch(() => {});
    const dupaFereastra = (await blocuri(pagina))[iImg].image_url;
    const fereastraInchisa = await pagina.$eval('#eb-img-modal', (m) => m.style.display === 'none');
    await pagina.click('#eb-subiect-bara');
    await pagina.click(`#eb-canvas [data-block-index="${iImg}"]`);
    await pagina.locator(`#eb-canvas [data-block-index="${iImg}"]`).focus();
    await pozaFisier(null, 'lipire');
    await pagina.waitForFunction((i) => /poza-lipire/.test(window.ebBuilder.blocuri()[i].image_url || ''), iImg, { timeout: 10000 }).catch(() => {});
    const dupaLipire = (await blocuri(pagina))[iImg].image_url;
    const inGalerie = await pagina.$$eval('#eb-gallery-grid .eb-gallery-img', (x) => x.map((b) => b.dataset.url));
    nota('G9 pozele: trasă în „Trage poza aici” (panoul blocului), trasă în fereastra „Alege imagine”, lipită cu Ctrl+V pe blocul ales; fiecare '
      + 'se încarcă în galerie (aceeași rută și verificare ca Galerie) și ajunge în bloc', /^\/uploads\/gallery\/poza-tragere/.test(dupaTragere)
      && /^\/uploads\/gallery\/poza-fereastra/.test(dupaFereastra) && fereastraInchisa && /^\/uploads\/gallery\/poza-lipire/.test(dupaLipire)
      && [dupaTragere, dupaFereastra, dupaLipire].every((u) => inGalerie.includes(u)), JSON.stringify({ dupaTragere, dupaFereastra, dupaLipire }));

    // G10: Anulează / Refă (butoanele și Ctrl+Z / Ctrl+Y).
    const inainte = (await blocuri(pagina)).length;
    await pagina.click('.eb-block-btn[data-block-type="spacer"]');
    const dupaAdaugare = (await blocuri(pagina)).length;
    await pagina.click('#btn-undo');
    const dupaUndo = (await blocuri(pagina)).length;
    await pagina.click('#btn-redo');
    const dupaRedo = (await blocuri(pagina)).length;
    await pagina.click('#eb-subiect-bara');
    await pagina.locator('#btn-undo').focus();
    await pagina.keyboard.press('Escape');
    await pagina.evaluate(() => document.activeElement && document.activeElement.blur());
    await pagina.keyboard.press('Control+z');
    const dupaCtrlZ = (await blocuri(pagina)).length;
    nota('G10 Anulează / Refă: un bloc adăugat dispare cu Anulează, revine cu Refă, dispare cu Ctrl+Z', dupaAdaugare === inainte + 1 && dupaUndo === inainte
      && dupaRedo === inainte + 1 && dupaCtrlZ === inainte, JSON.stringify([inainte, dupaAdaugare, dupaUndo, dupaRedo, dupaCtrlZ]));

    // G11: tastatura: un bloc din paletă se adaugă cu Enter, un bloc al emailului se alege cu Enter, tab-urile panoului merg cu săgețile.
    await pagina.focus('.eb-block-btn[data-block-type="divider"]');
    await pagina.keyboard.press('Enter');
    await pagina.waitForTimeout(150);
    const cuDivider = (await blocuri(pagina)).some((b) => b.type === 'divider');
    const focusDupa = await pagina.evaluate(() => document.activeElement && document.activeElement.classList.contains('eb-bloc') && document.activeElement.classList.contains('is-sel'));
    const iLogo = await indexTip(pagina, 'logo');
    await pagina.focus(`#eb-canvas [data-block-index="${iLogo}"]`);
    await pagina.keyboard.press('Enter');
    await pagina.waitForTimeout(150);
    const titluPanou = await pagina.textContent('#eb-props-titlu');
    await pagina.focus('#eb-tab-continut');
    await pagina.keyboard.press('ArrowRight');
    await pagina.waitForTimeout(100);
    const tabAles = await pagina.evaluate(() => ({ activ: document.activeElement.id, selectat: document.getElementById('eb-tab-aspect').getAttribute('aria-selected') }));
    const etichete = await pagina.evaluate(() => Array.from(document.querySelectorAll('.eb-wrap button')).filter((b) => b.offsetParent !== null)
      .filter((b) => !(b.textContent.trim() || b.getAttribute('aria-label') || b.title)).length);
    nota('G11 tastatura: Enter pe un bloc din paletă îl adaugă și mută focusul pe el; Enter pe un bloc al emailului îl alege (panoul lui); '
      + 'săgeata mută tab-ul panoului (Conținut → Aspect); fiecare buton vizibil are un nume', cuDivider && focusDupa && titluPanou.startsWith('Logo')
      && tabAles.activ === 'eb-tab-aspect' && tabAles.selectat === 'true' && etichete === 0, JSON.stringify({ cuDivider, focusDupa, titluPanou, tabAles, etichete }));

    // G12: salvarea automată a ciornei: indicatorul trece prin „nesalvat”, apoi „Salvat la …”, iar baza are blocurile de pe ecran.
    await pagina.click('.eb-block-btn[data-block-type="spacer"]');
    const nesalvat = await pagina.$eval('#eb-stare-salvare', (e) => e.dataset.stare);
    await pagina.waitForFunction(() => document.getElementById('eb-stare-salvare').dataset.stare === 'salvat', null, { timeout: 12000 }).catch(() => {});
    const salvat = await pagina.$eval('#eb-stare-salvare', (e) => ({ stare: e.dataset.stare, text: e.textContent }));
    const peEcran = (await blocuri(pagina)).length;
    const dinBaza = await pagina.evaluate(async (id) => {
      const r = await fetch('/admin/emails/builder?type=campaign&id=' + id, { credentials: 'same-origin' });
      const t = await r.text();
      const m = t.match(/window\.EB_DATE = (\{.*\});/);
      return m ? JSON.parse(m[1]).blocuri.length : -1;
    }, idCampanie);
    nota('G12 salvarea automată a ciornei: după o schimbare „nesalvat”, apoi singur „Salvat la …”; ce e în bază e ce e pe ecran',
      nesalvat === 'nesalvat' && salvat.stare === 'salvat' && /Salvat la/.test(salvat.text) && dinBaza === peEcran, JSON.stringify({ nesalvat, salvat, peEcran, dinBaza }));

    // G13: la 1366 px: paleta 260, panoul 340, emailul de 680 px încape fără derulare în lateral (meniul adminului se strânge singur).
    await pagina.setViewportSize({ width: 1366, height: 800 });
    await pagina.reload({ waitUntil: 'load' });
    await pagina.waitForTimeout(400);
    const ingust = await pagina.evaluate(() => {
      const scroll = document.getElementById('eb-canvas-scroll');
      const email = document.getElementById('eb-canvas').getBoundingClientRect();
      const s = scroll.getBoundingClientRect();
      return { paleta: Math.round(document.querySelector('.eb-palette').getBoundingClientRect().width), panou: Math.round(document.querySelector('.eb-props').getBoundingClientRect().width),
        email: Math.round(email.width), inScroll: email.left >= s.left && email.right <= s.right, derulare: scroll.scrollWidth - scroll.clientWidth,
        pagina: document.documentElement.scrollWidth - document.documentElement.clientWidth, meniu: document.getElementById('admin-shell').classList.contains('sidebar-hidden') };
    });
    await clic(pagina, 'desktop');
    const ingustDesktop = await pagina.evaluate(() => {
      const panou = document.getElementById('eb-preview-pane');
      return { derulare: panou.scrollWidth - panou.clientWidth, latime: Math.round(document.getElementById('eb-preview-frame').getBoundingClientRect().width) };
    });
    nota('G13 la 1366 px: paleta 260 px, panoul 340 px, emailul (680 px) întreg pe pânză și în Desktop, fără derulare în lateral (pânza și '
      + 'pagina); meniul adminului strâns', ingust.paleta === 260 && ingust.panou === 340 && ingust.email === 680 && ingust.inScroll && ingust.derulare === 0
      && ingust.pagina === 0 && ingust.meniu && ingustDesktop.derulare === 0 && ingustDesktop.latime === 682, JSON.stringify({ ingust, ingustDesktop }));

    // G14–G19: „Alege un șablon” (26 nov 2026): galeria cu miniaturi adevărate, previzualizarea, alegerea, întrebarea, Anulează.
    // Blocurile șabloanelor simple trebuie să fie exact cele din EB_STARTERI (builder-script.php, refăcute pe 30 nov 2026): citite din
    // fișier, nu copiate aici. (Până pe 30 nov erau comparate cu cele de la 163cba7, din git; proprietarul a cerut șabloane noi.)
    let starteri = null;
    try {
      const sursa = fs.readFileSync(path.join(__dirname, '..', '..', 'views', 'admin', 'emails', 'builder-script.php'), 'utf8');
      const a = sursa.indexOf('const EB_STARTERI = {');
      const b = sursa.indexOf('\n};', a);
      starteri = (0, eval)('(' + sursa.slice(a + 'const EB_STARTERI = '.length, b + 2) + ')');
    } catch (e) {
      starteri = null;
    }
    const dinServer = (cheie) => /^(magazin|blog):/.test(cheie);
    const cheieServer = (cheie) => cheie.replace(/^(magazin|blog):/, '');
    const sabDeschis = () => pagina.evaluate(() => document.getElementById('eb-starter-modal').style.display === 'flex');
    const deschideSabloane = async () => {
      await pagina.click('.eb-sablon-btn');
      await pagina.waitForSelector('#eb-sab-galerie:not([hidden])', { timeout: 5000 });
    };
    // Fiecare card ajunge pe ecran (miniaturile se încarcă doar atunci), apoi așteptăm toate miniaturile.
    await deschideSabloane();
    const cheiSabloane = await pagina.$$eval('.eb-sab-alege', (x) => x.map((b) => b.dataset.sablon));
    for (const cheie of cheiSabloane) {
      await pagina.$eval(`.eb-sab-alege[data-sablon="${cheie}"]`, (b) => b.closest('.eb-sab-card').scrollIntoView({ block: 'center' }));
      await pagina.waitForTimeout(60);
    }
    await pagina.waitForFunction(() => [...document.querySelectorAll('.eb-sab-mini[data-mini]')].every((m) => m.dataset.gata === '1'), null, { timeout: 20000 }).catch(() => {});
    const galerie = await pagina.evaluate(() => {
      const sab = window.EB_DATE.sabloane || {};
      const carduri = [...document.querySelectorAll('.eb-sab-card')].map((card) => {
        const b = card.querySelector('.eb-sab-alege');
        const mini = card.querySelector('.eb-sab-mini');
        const cadru = mini.querySelector('iframe');
        const rm = mini.getBoundingClientRect();
        const rc = cadru ? cadru.getBoundingClientRect() : null;
        return { cheie: b.dataset.sablon, nume: b.querySelector('.eb-sab-nume').textContent, desc: b.querySelector('.eb-sab-desc').textContent, buton: b.tagName,
          gol: !!mini.querySelector('svg.eb-sab-gol'), sandbox: cadru ? cadru.getAttribute('sandbox') : null, tab: cadru ? cadru.getAttribute('tabindex') : null,
          clicuri: cadru ? getComputedStyle(cadru).pointerEvents : '', email: cadru ? /class="nl-card"/.test(cadru.srcdoc) : false, srcdoc: cadru ? cadru.srcdoc : '',
          scalat: rc ? Math.abs(rc.width - rm.width) <= 2 : false };
      });
      const dialog = document.querySelector('#eb-starter-modal .eb-sab').getBoundingClientRect();
      const lista = document.getElementById('eb-sab-lista');
      const textFereastra = document.querySelector('#eb-starter-modal .eb-sab').innerText;
      return { carduri, sab: Object.keys(sab), dialog: { w: Math.round(dialog.width), h: Math.round(dialog.height), sus: dialog.top, jos: dialog.bottom }, vh: innerHeight, vw: innerWidth,
        derulareLaterala: lista.scrollWidth - lista.clientWidth, emoji: /\p{Extended_Pictographic}/u.test(textFereastra),
        coloane: getComputedStyle(document.querySelector('.eb-sab-grila')).gridTemplateColumns.split(' ').length,
        taburi: [...document.querySelectorAll('[data-sab-grup]')].map((t) => t.textContent.replace(/\s+/g, ' ').trim()) };
    });
    // Textul de început al fiecărui șablon trebuie să fie în miniatura lui (emailul randat de server, nu o mostră).
    const primulText = (lista) => { const h = (lista || []).find((x) => x.type === 'header'); return h ? h.content.replace(/ [^\s]*$/, '') : ''; };
    const asteptatSab = await pagina.evaluate(() => window.EB_DATE.sabloane);
    const faraMini = galerie.carduri.filter((c) => c.cheie !== 'blank' && !(c.email && c.sandbox === '' && c.tab === '-1' && c.clicuri === 'none' && c.scalat
      && c.srcdoc.includes(primulText(dinServer(c.cheie) ? asteptatSab[cheieServer(c.cheie)] : (starteri || {})[c.cheie]))));
    const blank = galerie.carduri.find((c) => c.cheie === 'blank');
    nota('G14 „Alege un șablon”, pasul 1: o fereastră mare cu toate șabloanele (cele 4 ale magazinului, cele 3 ale blogului și cele 6 simple), fiecare cu '
      + 'miniatura lui adevărată (emailul randat de server, micșorat, într-un cadru izolat fără scripturi, fără clicuri, scos din Tab), numele și o descriere; '
      + '„Blank” cu conturul unui email gol; grupurile Toate / Magazin / Blog / Simple; fără emoji; la 1366 px încape în ecran, ≥ 4 coloane, fără derulare în lateral',
      galerie.carduri.length === 13 && galerie.sab.every((k) => galerie.carduri.some((c) => cheieServer(c.cheie) === k && dinServer(c.cheie)))
      && galerie.carduri.filter((c) => c.cheie.startsWith('blog:')).length === 3
      && ['blank', 'welcome', 'promo', 'newsletter', 'order', 'simple'].every((k) => galerie.carduri.some((c) => c.cheie === k))
      && faraMini.length === 0 && blank && blank.gol && galerie.carduri.every((c) => c.buton === 'BUTTON' && c.nume && c.desc)
      && JSON.stringify(galerie.taburi) === JSON.stringify(['Toate 13', 'Magazin 4', 'Blog 3', 'Simple 6']) && !galerie.emoji
      && galerie.dialog.sus >= 0 && galerie.dialog.jos <= galerie.vh && galerie.coloane >= 4 && galerie.derulareLaterala === 0,
      JSON.stringify({ faraMini: faraMini.map((c) => ({ cheie: c.cheie, email: c.email, sandbox: c.sandbox, tab: c.tab, clicuri: c.clicuri, scalat: c.scalat })),
        dialog: galerie.dialog, coloane: galerie.coloane, taburi: galerie.taburi, emoji: galerie.emoji, derulare: galerie.derulareLaterala, n: galerie.carduri.length }));

    // G15: tastatura în galerie: săgețile între carduri (și pe rânduri), grupurile cu săgețile, căutarea, focusul ținut în fereastră, Esc.
    const activ = () => pagina.evaluate(() => { const a = document.activeElement; return a ? (a.dataset.sablon || a.dataset.sabGrup || a.id || a.className) : ''; });
    await pagina.$eval('.eb-sab-alege[data-sablon="magazin:noutati"]', (b) => b.focus());
    await pagina.keyboard.press('ArrowRight');
    const dreapta = await activ();
    await pagina.keyboard.press('ArrowDown');
    const jos = await activ();
    await pagina.keyboard.press('ArrowUp');
    const sus = await activ();
    await pagina.keyboard.press('End');
    const capat = await activ();
    const inTab = await pagina.$$eval('.eb-sab-alege', (x) => x.filter((b) => b.getAttribute('tabindex') === '0').length);
    await pagina.focus('[data-sab-grup="toate"]');
    await pagina.keyboard.press('ArrowRight');
    const magazin = await pagina.$$eval('.eb-sab-card', (x) => x.filter((c) => !c.hidden && !c.closest('[hidden]')).map((c) => c.querySelector('.eb-sab-alege').dataset.sablon));
    await pagina.keyboard.press('ArrowRight');
    const blog = await pagina.$$eval('.eb-sab-card', (x) => x.filter((c) => !c.hidden && !c.closest('[hidden]')).map((c) => c.querySelector('.eb-sab-alege').dataset.sablon));
    await pagina.keyboard.press('ArrowRight');
    const simple = await pagina.$$eval('.eb-sab-card', (x) => x.filter((c) => !c.hidden && !c.closest('[hidden]')).map((c) => c.querySelector('.eb-sab-alege').dataset.sablon));
    await pagina.keyboard.press('Home');
    await pagina.fill('#eb-sab-cauta', 'email comanda');
    const cautat = await pagina.$$eval('.eb-sab-card', (x) => x.filter((c) => !c.hidden && !c.closest('[hidden]')).map((c) => c.querySelector('.eb-sab-alege').dataset.sablon));
    await pagina.fill('#eb-sab-cauta', '');
    let iesit = 0;
    for (let k = 0; k < 14; k++) {
      await pagina.keyboard.press(k % 5 === 4 ? 'Shift+Tab' : 'Tab');
      if (!(await pagina.evaluate(() => !!document.activeElement.closest('#eb-starter-modal .eb-sab')))) iesit++;
    }
    await pagina.keyboard.press('Escape');
    const dupaEsc = { deschis: await sabDeschis(), focus: await pagina.evaluate(() => document.activeElement.classList.contains('eb-sablon-btn')) };
    nota('G15 tastatura în galerie: → și ↓ / ↑ trec la cardul următor și pe rândul de dedesubt, End la ultimul, un singur card în Tab; săgețile schimbă '
      + 'grupul (Magazin: 4, Blog: 3, Simple: 6); căutarea fără diacritice („email comanda”); Tab și Shift+Tab rămân în fereastră; Esc o închide și focusul revine pe buton',
      dreapta === 'magazin:oferta' && jos !== dreapta && jos.indexOf('magazin:') !== 0 && sus.indexOf('magazin:') === 0 && capat === 'simple' && inTab === 1
      && magazin.length === 4 && magazin.every((k) => k.startsWith('magazin:')) && blog.length === 3 && blog.every((k) => k.startsWith('blog:'))
      && simple.length === 6 && simple.every((k) => !dinServer(k))
      && JSON.stringify(cautat) === '["order"]' && iesit === 0 && !dupaEsc.deschis && dupaEsc.focus,
      JSON.stringify({ dreapta, jos, sus, capat, inTab, magazin, blog, simple, cautat, iesit, dupaEsc }));

    // G16: pasul 2, previzualizarea mare: aceeași cale ca Desktop / Mobil (cadru izolat nou la fiecare schimbare, 680 / 375 px), înapoi la galerie.
    const sabStare = async () => {
      await pagina.waitForFunction(() => { const c = document.getElementById('eb-sab-iframe'); return c && c.style.display !== 'none' && c.style.height !== '600px'; }, null, { timeout: 15000 }).catch(() => {});
      await pagina.waitForTimeout(150);
      const s = await pagina.evaluate(() => {
        const c = document.getElementById('eb-sab-iframe');
        if (!c.dataset.testNr) c.dataset.testNr = String((window.__nrSab = (window.__nrSab || 0) + 1));
        return { nr: c.dataset.testNr, latime: Math.round(c.getBoundingClientRect().width), sandbox: c.getAttribute('sandbox'), inaltime: c.style.height,
          titlu: document.getElementById('eb-sab-titlu').textContent, apasat: [...document.querySelectorAll('[data-sab-mod]')].filter((b) => b.getAttribute('aria-pressed') === 'true').map((b) => b.dataset.sabMod),
          eticheta: document.querySelector('#eb-starter-modal .eb-sab').getAttribute('aria-labelledby'), focus: document.activeElement.id };
      });
      const el = await pagina.$('#eb-sab-iframe');
      const fr = el ? await el.contentFrame() : null;
      s.text = fr ? await fr.evaluate(() => document.body.innerText).catch(() => '') : '';
      s.h = fr ? await fr.evaluate(() => Math.ceil(document.body.getBoundingClientRect().height)).catch(() => 0) : 0;
      return s;
    };
    await deschideSabloane();
    await pagina.click('.eb-sab-alege[data-sablon="magazin:oferta"]');
    const pDesktop = await sabStare();
    await pagina.click('[data-sab-mod="mobile"]');
    const pMobil = await sabStare();
    await pagina.click('[data-sab-mod="desktop"]');
    const pDesktop2 = await sabStare();
    if (capturi) await pagina.screenshot({ path: path.join(capturi, 'sabloane-previzualizare.png') }).catch(() => {});
    await pagina.click('#eb-sab-inapoi');
    await pagina.waitForTimeout(150);
    const inapoi = await pagina.evaluate(() => ({ galerie: !document.getElementById('eb-sab-galerie').hidden, previz: !document.getElementById('eb-sab-previzualizare').hidden,
      focus: document.activeElement.dataset.sablon || '' }));
    nota('G16 pasul 2: clic pe un card arată șablonul mare, randat de server (codul TOAMNA20 al șablonului „Ofertă”), într-un cadru izolat (allow-scripts), '
      + 'de 680 px; Mobil îl arată la 375 px, Desktop din nou la 680, de fiecare dată într-un cadru nou, cu înălțimea emailului; fereastra poartă numele '
      + 'șablonului; „← Înapoi la șabloane” revine la galerie, cu focusul pe cardul lui',
      [pDesktop, pMobil, pDesktop2].every((s) => s.sandbox === 'allow-scripts' && s.text.includes('TOAMNA20') && s.titlu === 'Ofertă / reducere' && s.inaltime === s.h + 'px'
        && s.eticheta === 'eb-sab-titlu') && pDesktop.latime === 680 && pMobil.latime === 375 && pDesktop2.latime === 680
      && JSON.stringify([pDesktop.apasat, pMobil.apasat, pDesktop2.apasat]) === '[["desktop"],["mobile"],["desktop"]]'
      && new Set([pDesktop.nr, pMobil.nr, pDesktop2.nr]).size === 3 && pDesktop.focus === 'eb-sab-foloseste'
      && inapoi.galerie && !inapoi.previz && inapoi.focus === 'magazin:oferta',
      JSON.stringify({ pDesktop: Object.assign({}, pDesktop, { text: pDesktop.text.slice(0, 60) }), pMobil: Object.assign({}, pMobil, { text: '' }), pDesktop2: Object.assign({}, pDesktop2, { text: '' }), inapoi }));
    await pagina.keyboard.press('Escape');

    // G17: peste un email cu conținut, întrebarea din fereastră; Renunță nu schimbă nimic; Da pune exact blocurile de dinainte; Anulează le scoate.
    const alege = async (cheie, raspuns) => {
      await deschideSabloane();
      await pagina.click(`.eb-sab-alege[data-sablon="${cheie}"]`);
      await pagina.waitForSelector('#eb-sab-previzualizare:not([hidden])');
      await pagina.click('#eb-sab-foloseste');
      await pagina.waitForTimeout(80);
      const intrebare = await pagina.evaluate(() => { const q = document.getElementById('eb-sab-intrebare'); return q.hidden ? '' : q.querySelector('strong').textContent; });
      if (intrebare && raspuns) await pagina.click(raspuns === 'da' ? '#eb-sab-inlocuieste' : '#eb-sab-renunta');
      await pagina.waitForTimeout(80);
      return intrebare;
    };
    const continutInainte = JSON.stringify(await blocuri(pagina));
    const intrebare1 = await alege('welcome', 'nu');
    const dupaRenunta = { blocuri: JSON.stringify(await blocuri(pagina)) === continutInainte, deschis: await sabDeschis(),
      focus: await pagina.evaluate(() => document.activeElement.id) };
    await pagina.click('#eb-sab-foloseste');
    await pagina.click('#eb-sab-inlocuieste');
    await pagina.waitForTimeout(100);
    const pus = JSON.stringify(await blocuri(pagina));
    const toast = await pagina.evaluate(() => ({ vizibil: !document.getElementById('eb-toast').hidden, text: document.getElementById('eb-toast-text').textContent }));
    const deschisDupa = await sabDeschis();
    await pagina.click('#btn-undo');
    const sabDupaUndo = JSON.stringify(await blocuri(pagina));
    await pagina.click('#btn-redo');
    const sabDupaRedo = JSON.stringify(await blocuri(pagina));
    await pagina.click('#eb-toast-anuleaza').catch(() => {});
    const dupaToast = JSON.stringify(await blocuri(pagina));
    nota('G17 un șablon peste un email cu conținut: întrebarea „Șablonul înlocuiește conținutul de acum. Continui?” în fereastră; Renunță lasă emailul neatins '
      + '(fereastra rămâne, focusul pe „Folosește”); „Da, înlocuiește” pune exact blocurile șablonului (EB_STARTERI), închide fereastra și spune „Am pus șablonul…” cu Anulează; '
      + 'Anulează (bara de sus) pune conținutul înapoi, Refă din nou șablonul, „Anulează” din mesaj iar conținutul',
      starteri && intrebare1 === 'Șablonul înlocuiește conținutul de acum. Continui?' && dupaRenunta.blocuri && dupaRenunta.deschis && dupaRenunta.focus === 'eb-sab-foloseste'
      && pus === JSON.stringify(starteri.welcome) && !deschisDupa && toast.vizibil && toast.text === 'Am pus șablonul „Bun venit”.'
      && sabDupaUndo === continutInainte && sabDupaRedo === pus && dupaToast === continutInainte,
      JSON.stringify({ starteri: !!starteri, intrebare1, dupaRenunta, pusBun: starteri && pus === JSON.stringify(starteri.welcome), toast, deschisDupa,
        undo: sabDupaUndo === continutInainte, redo: sabDupaRedo === pus, dinMesaj: dupaToast === continutInainte }));

    // G18: fiecare șablon, ales din fereastră, pune exact blocurile lui (simplele: EB_STARTERI din builder-script.php; ale magazinului și ale blogului: cele de la server).
    const diferite = [];
    for (const cheie of cheiSabloane) {
      await alege(cheie, 'da');
      const b = JSON.stringify(await blocuri(pagina));
      const asteptat = dinServer(cheie) ? asteptatSab[cheieServer(cheie)] : (starteri || {})[cheie];
      if (!asteptat || b !== JSON.stringify(asteptat)) diferite.push(cheie);
    }
    // Emailul unui „Newsletter nou” neatins (doar textul de exemplu) nu are ce pierde: fără întrebare.
    await pagina.evaluate(() => {
      window.EB_DATE.sabloane.__exemplu = [{ type: 'header', content: 'Titlul Newsletter-ului' }, { type: 'text', content: 'Scrie conținutul newsletter-ului aici.' },
        { type: 'button', label: 'Află mai multe', url: '#' }];
      window.ebApplyStarter('magazin:__exemplu');
    });
    const intrebareExemplu = await alege('simple', 'da');
    const dupaExemplu = JSON.stringify(await blocuri(pagina)) === JSON.stringify(starteri && starteri.simple);
    nota('G18 fiecare dintre cele 13 șabloane, ales din fereastră, pune exact blocurile lui (simplele: EB_STARTERI din builder-script.php; ale magazinului '
      + 'și ale blogului: NewsletterSabloane); peste textul de exemplu al unui „Newsletter nou” neatins nu se mai întreabă', diferite.length === 0 && cheiSabloane.length === 13
      && intrebareExemplu === '' && dupaExemplu, JSON.stringify({ diferite, intrebareExemplu, dupaExemplu }));

    // G19: pe un ecran îngust (390 px): fereastra e tot ecranul, două coloane, fără derulare în lateral; previzualizarea pornește pe Mobil și încape.
    await pagina.setViewportSize({ width: 390, height: 844 });
    await pagina.waitForTimeout(200);
    await pagina.evaluate(() => window.ebShowStarterModal());
    await pagina.waitForTimeout(200);
    const ingustGal = await pagina.evaluate(() => {
      const d = document.querySelector('#eb-starter-modal .eb-sab').getBoundingClientRect();
      const l = document.getElementById('eb-sab-lista');
      return { w: Math.round(d.width), h: Math.round(d.height), derulare: l.scrollWidth - l.clientWidth,
        coloane: getComputedStyle(document.querySelector('.eb-sab-grila')).gridTemplateColumns.split(' ').length };
    });
    await pagina.click('.eb-sab-alege[data-sablon="welcome"]');
    const ingustPrev = await sabStare();
    const incape = await pagina.evaluate(() => {
      const c = document.getElementById('eb-sab-iframe').getBoundingClientRect();
      const f = document.getElementById('eb-sab-foloseste').getBoundingClientRect();
      return { dreapta: Math.round(c.right), folosesteVizibil: f.bottom <= innerHeight && f.right <= innerWidth };
    });
    nota('G19 la 390 px: fereastra ocupă tot ecranul, galeria pe două coloane fără derulare în lateral; previzualizarea pornește pe Mobil și încape, '
      + '„Folosește acest șablon” se vede', ingustGal.w === 390 && ingustGal.h === 844 && ingustGal.derulare === 0 && ingustGal.coloane === 2
      && JSON.stringify(ingustPrev.apasat) === '["mobile"]' && ingustPrev.text.includes('Bun venit') && incape.dreapta <= 390 && incape.folosesteVizibil,
      JSON.stringify({ ingustGal, apasat: ingustPrev.apasat, latime: ingustPrev.latime, incape }));
    await pagina.keyboard.press('Escape');
    await pagina.setViewportSize({ width: 1366, height: 800 });

    // G20: mișcarea pe pânză (FLIP). Aceleași acțiuni — ↓, Duplică, Șterge, ↑, un bloc din paletă (clic), ⠿ tras în capul emailului,
    // un Titlu tras într-o coloană, Anulează de două ori — o dată cu mișcarea pornită și o dată cu „mișcare redusă”: aceeași ordine a
    // blocurilor după fiecare pas, pânza în aceeași ordine ca datele, animații doar pe pânză și doar cu mișcarea pornită, nimic rămas
    // după ele (nici în blocuri, nici în formular).
    const scenariuMiscare = async () => {
      await pagina.evaluate(() => {
        window.EB_DATE.sabloane.__flip = ['A', 'B', 'C', 'D', 'E'].map((t) => ({ type: 'text', content: 'Bloc ' + t, background: '#ffffff', padding_top: 18, padding_bottom: 18 }))
          .concat([{ type: 'columns_2', columns: [[], []], background: '#ffffff' }]);
        window.ebApplyStarter('magazin:__flip');
      });
      await pagina.waitForTimeout(150);
      const semn = () => pagina.evaluate(() => {
        const b = window.ebBuilder.blocuri();
        const date = b.map((x) => x.type === 'text' ? x.content.replace('Bloc ', '') : x.type === 'columns_2' ? 'K[' + (x.columns || []).map((c) => c.map((s) => s.type).join('+')).join('|') + ']' : x.type);
        const canvas = document.getElementById('eb-canvas');
        const panza = [...canvas.querySelectorAll(':scope > .eb-bloc')].map((el, k) => (+el.dataset.blockIndex === k ? '' : '!') + (b[+el.dataset.blockIndex] ? '' : '?'));
        const pePanza = panza.every((x) => x === '') && panza.length === b.length;
        const anim = document.getAnimations().filter((a) => a.effect && a.effect.target && canvas.contains(a.effect.target)).length;
        return { ordine: date.join(' '), pePanza, anim };
      });
      const alege = async (i) => { await pagina.click(`#eb-canvas > [data-block-index="${i}"]`, { position: { x: 4, y: 4 } }); await pagina.waitForTimeout(30); };
      const act = (a) => pagina.click(`#eb-canvas .eb-bloc.is-sel [data-act="${a}"]`);
      const pasi = [];
      const pas = async (nume, fa) => { await fa(); const s = await semn(); pasi.push(Object.assign({ nume }, s)); await pagina.waitForTimeout(320); };
      await alege(0);
      await pas('jos', () => act('jos'));
      await pas('duplica', () => act('dup'));
      await pas('sterge', () => act('sterge'));
      await alege(2);
      await pas('sus', () => act('sus'));
      await pas('paleta', () => pagina.click('.eb-block-btn[data-block-type="divider"]'));
      await pas('trage', () => pagina.locator('#eb-canvas .eb-bloc.is-sel [data-act="trage"]').dragTo(pagina.locator('#eb-canvas'), { targetPosition: { x: 300, y: 3 } }));
      await pas('coloana', () => pagina.locator('.eb-block-btn[data-block-type="header"]').dragTo(pagina.locator('.eb-col-cell[data-col-ci="0"]').first()));
      await pas('anuleaza1', () => pagina.click('#btn-undo'));
      await pas('anuleaza2', () => pagina.click('#btn-undo'));
      await pagina.waitForTimeout(500);
      const rest = await pagina.evaluate(() => ({ ramase: document.querySelectorAll('#eb-canvas .eb-fantoma, #eb-canvas .eb-lumina').length,
        formular: document.getElementById('eb-blocks-input').value === JSON.stringify(window.ebBuilder.blocuri()),
        curat: !/eb-(lumina|fantoma)/.test(document.getElementById('eb-blocks-input').value) }));
      return { pasi, rest, final: JSON.stringify(await blocuri(pagina)) };
    };
    await clic(pagina, 'edit');
    const cuMiscare = await scenariuMiscare();
    await pagina.emulateMedia({ reducedMotion: 'reduce' });
    const faraMiscare = await scenariuMiscare();
    await pagina.emulateMedia({ reducedMotion: null });
    const ordineAsteptata = ['B A C D E K[|]', 'B A A C D E K[|]', 'B A C D E K[|]', 'B C A D E K[|]', 'B C divider A D E K[|]', 'divider B C A D E K[|]',
      'divider B C A D E K[header|]', 'divider B C A D E K[|]', 'B C divider A D E K[|]'];
    const ordini = (r) => r.pasi.map((p) => p.ordine);
    nota('G20 mișcarea pe pânză: ↓, Duplică, Șterge, ↑, un bloc din paletă, ⠿ tras, un Titlu tras într-o coloană și Anulează dau aceeași ordine a '
      + 'blocurilor cu mișcarea pornită și cu „mișcare redusă”, pânza în ordinea datelor după fiecare pas; animațiile (doar pe pânză) rulează numai cu '
      + 'mișcarea pornită (nu la Anulează); după ele nu rămâne nimic pe pânză, iar formularul și blocurile sunt aceleași în ambele feluri',
      JSON.stringify(ordini(cuMiscare)) === JSON.stringify(ordineAsteptata) && JSON.stringify(ordini(faraMiscare)) === JSON.stringify(ordineAsteptata)
      && cuMiscare.pasi.every((p) => p.pePanza) && faraMiscare.pasi.every((p) => p.pePanza)
      && cuMiscare.pasi.filter((p) => !p.nume.startsWith('anuleaza')).every((p) => p.anim > 0) && cuMiscare.pasi.filter((p) => p.nume.startsWith('anuleaza')).every((p) => p.anim === 0)
      && faraMiscare.pasi.every((p) => p.anim === 0) && cuMiscare.rest.ramase === 0 && faraMiscare.rest.ramase === 0 && cuMiscare.rest.formular && faraMiscare.rest.formular
      && cuMiscare.rest.curat && cuMiscare.final === faraMiscare.final,
      JSON.stringify({ cu: cuMiscare.pasi, fara: faraMiscare.pasi.map((p) => [p.ordine, p.anim]), restCu: cuMiscare.rest, restFara: faraMiscare.rest, aceleasi: cuMiscare.final === faraMiscare.final }));

    // G21 (30 nov 2026): pozele de exemplu ale șabloanelor au pe pânză eticheta „Imagine de exemplu”; panoul pozei are „Înlocuiește
    // imaginea” (fereastra „Alege imagine”), iar poza aleasă o înlocuiește (eticheta dispare); poza „outlook” are pe pânză aceeași lățime
    // în pixeli ca în email. Blocul „Articole blog” din paletă arată pe pânză aceleași articole, în aceeași ordine, ca emailul randat
    // de server, și nu repetă un articol spre care emailul are deja un link.
    await clic(pagina, 'edit');
    await pagina.evaluate(() => window.ebApplyStarter('welcome'));
    await pagina.waitForTimeout(150);
    const insigneInainte = await pagina.$$eval('#eb-canvas .eb-exemplu', (x) => x.length);
    await pagina.click('#eb-canvas > [data-block-index="1"]', { position: { x: 6, y: 6 } });
    await pagina.waitForTimeout(100);
    const panouExemplu = await pagina.evaluate(() => ({ text: document.getElementById('eb-props-body').innerText,
      buton: !!document.querySelector('#eb-props-body [data-alege-galerie="image_url"].eb-buton-lat') }));
    await pagina.click('#eb-props-body .eb-buton-lat[data-alege-galerie="image_url"]');
    await pagina.waitForTimeout(150);
    const fereastraImg = await pagina.evaluate(() => getComputedStyle(document.getElementById('eb-img-modal')).display !== 'none');
    await pagina.fill('#eb-img-url-input', '/uploads/demo/ceai-de-menta.png');
    await pagina.evaluate(() => window.ebConfirmImgUrl());
    await pagina.waitForTimeout(150);
    const dupaInlocuire = await pagina.evaluate(() => ({ url: window.ebBuilder.blocuri()[1].image_url, insigne: document.querySelectorAll('#eb-canvas .eb-exemplu').length,
      panou: document.getElementById('eb-props-body').innerText.includes('imagine de exemplu'),
      latime: document.querySelector('#eb-canvas > [data-block-index="0"] img').getAttribute('width') }));
    const emailWelcome = await pagina.evaluate((b) => fetch('/admin/emails/builder/preview', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
      body: 'blocks_json=' + encodeURIComponent(JSON.stringify(b)) + '&subject=x' }).then((r) => r.json()), await blocuri(pagina));
    const latimeEmail = (/alt="Logo-ul tău" width="(\d+)"/.exec(emailWelcome.html || '') || [])[1] || '';
    nota('G21a pozele de exemplu: eticheta „Imagine de exemplu” pe pânză (5 în „Bun venit”, și în coloane), panoul cu avertismentul și butonul „Înlocuiește '
      + 'imaginea”, care deschide „Alege imagine”; poza aleasă intră în bloc și eticheta ei dispare; lățimea în pixeli a pozei „outlook” e aceeași pe pânză '
      + 'și în emailul randat de server', insigneInainte === 5 && panouExemplu.buton && panouExemplu.text.includes('imagine de exemplu') && fereastraImg
      && dupaInlocuire.url === '/uploads/demo/ceai-de-menta.png' && dupaInlocuire.insigne === 4 && !dupaInlocuire.panou
      && latimeEmail !== '' && dupaInlocuire.latime === latimeEmail,
      JSON.stringify({ insigneInainte, panouExemplu: panouExemplu.buton, fereastraImg, dupaInlocuire, latimeEmail }));
    await pagina.evaluate(() => window.ebApplyStarter('blank'));
    await pagina.click('#eb-canvas > [data-block-index="0"]', { position: { x: 6, y: 6 } });
    await pagina.click('.eb-block-btn[data-block-type="articole"]');
    await pagina.waitForTimeout(150);
    const titluriPanza = await pagina.$$eval('#eb-canvas [data-block-index="1"] a', (x) => x.map((a) => a.textContent).filter((t) => t && !t.includes('→')));
    const cereEmail = async () => pagina.evaluate((b) => fetch('/admin/emails/builder/preview', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
      body: 'blocks_json=' + encodeURIComponent(JSON.stringify(b)) + '&subject=x' }).then((r) => r.json()), await blocuri(pagina));
    const titluriDin = (html) => [...String(html || '').matchAll(/text-decoration:none;">([^<]+)<\/a><\/div>/g)].map((m) => m[1])
      .filter((t) => !t.includes('&rarr;')).map((t) => t.replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&amp;/g, '&'));
    const emailArticole = await cereEmail();
    // Un buton spre primul articol, deasupra blocului: pe pânză și în email vine următorul.
    const primulSlug = await pagina.evaluate(() => (window.EB_DATE.articole || [])[0]?.slug || '');
    await pagina.evaluate((slug) => {
      window.EB_DATE.sabloane.__cuLink = [{ type: 'button', label: 'Citește', url: '/blog/' + slug, outlook: 1 }].concat(window.ebBuilder.blocuri().slice(1));
      window.ebApplyStarter('magazin:__cuLink');
    }, primulSlug);
    await pagina.waitForTimeout(150);
    const titluriPanza2 = await pagina.$$eval('#eb-canvas [data-block-index="1"] a', (x) => x.map((a) => a.textContent).filter((t) => t && !t.includes('→')));
    const emailArticole2 = await cereEmail();
    nota('G21b blocul „Articole blog” din paletă: pe pânză cele mai noi 3 articole, aceleași și în aceeași ordine ca în emailul randat de server; cu un link '
      + 'spre primul articol deasupra, amândouă îl sar și arată următorul', titluriPanza.length === 3
      && JSON.stringify(titluriPanza) === JSON.stringify(titluriDin(emailArticole.html)) && primulSlug !== ''
      && titluriPanza2.length === 3 && titluriPanza2[0] === titluriPanza[1] && JSON.stringify(titluriPanza2) === JSON.stringify(titluriDin(emailArticole2.html)),
      JSON.stringify({ titluriPanza, email: titluriDin(emailArticole.html), titluriPanza2, email2: titluriDin(emailArticole2.html) }));

    // G22 (3 dec 2026): blocul „Countdown” din paletă: pe pânză cele patru căsuțe, panoul cu data (fără modul codului într-un
    // newsletter), mărimea; în emailul randat de server imaginea semnată, care vine de la site ca GIF.
    await pagina.evaluate(() => window.ebApplyStarter('blank'));
    await pagina.click('#eb-canvas > [data-block-index="0"]', { position: { x: 6, y: 6 } });
    await pagina.click('.eb-block-btn[data-block-type="numaratoare"]');
    await pagina.waitForTimeout(150);
    const idxN = await indexTip(pagina, 'numaratoare');
    const panzaN = await pagina.$eval('#eb-canvas [data-block-index="' + idxN + '"]', (el) => ({ text: el.innerText.replace(/\s+/g, ' '),
      latime: Math.round((el.querySelector('.eb-numaratoare') || el).getBoundingClientRect().width) }));
    const panouN = await pagina.evaluate(() => ({ data: !!document.querySelector('#eb-props-body input[type=datetime-local][data-k="sfarsit"]'),
      mod: !!document.querySelector('#eb-props-body [data-seg="mod"]'), text: document.getElementById('eb-props-body').innerText }));
    if (capturi) await pagina.screenshot({ path: path.join(capturi, 'countdown-builder.png') }).catch(() => {});
    await pagina.click('#eb-tab-aspect');
    await pagina.click('#eb-props-body [data-seg="marime"][data-val="mic"]');
    await pagina.waitForTimeout(100);
    const latimeMicN = await pagina.$eval('#eb-canvas [data-block-index="' + idxN + '"] .eb-numaratoare', (el) => Math.round(el.getBoundingClientRect().width)).catch(() => 0);
    const emailN = await pagina.evaluate((b) => fetch('/admin/emails/builder/preview', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
      body: 'blocks_json=' + encodeURIComponent(JSON.stringify(b)) + '&subject=x' }).then((r) => r.json()), await blocuri(pagina));
    const srcN = ((/<img src="([^"]+\/newsletter\/numaratoare\/[^"]+\.gif)" width="360"/.exec(emailN.html || '') || [])[1] || '').replace(/&amp;/g, '&');
    const imgN = srcN ? await pagina.evaluate((u) => fetch(u).then(async (r) => ({ cod: r.status, tip: r.headers.get('content-type'),
      octeti: (await r.arrayBuffer()).byteLength })), srcN) : null;
    nota('G22 blocul „Countdown” din paletă: pe pânză cele patru căsuțe cu etichetele (600 px; „Mică” 360 px), panoul cu data și ora (fără modul '
      + 'codului unic într-un newsletter) și nota despre Outlook; în emailul randat de server imaginea semnată de 360 px, pe care site-ul o dă ca GIF',
      idxN >= 0 && /ZILE/i.test(panzaN.text) && /SEC/i.test(panzaN.text) && panzaN.latime === 600 && latimeMicN === 360 && panouN.data && !panouN.mod
      && panouN.text.includes('Outlook') && srcN !== '' && imgN && imgN.cod === 200 && imgN.tip === 'image/gif' && imgN.octeti > 1000,
      JSON.stringify({ idxN, panzaN, latimeMicN, panouN: { data: panouN.data, mod: panouN.mod }, srcN: srcN.slice(0, 80), imgN }));
    if (capturi) {
      await clic(pagina, 'desktop');
      await pagina.waitForTimeout(600);
      await pagina.screenshot({ path: path.join(capturi, 'countdown-email-desktop.png') }).catch(() => {});
      await clic(pagina, 'edit');
    }

    // G23 (3 dec 2026): blocul „Produse” într-o secțiune cu 2 coloane: tras din paletă în coloana din stânga și pus din „+ Adaugă” al
    // secțiunii în cea din dreapta; acolo „Produsele din ultima comandă” (eticheta „Pentru fiecare client…” pe pânză, „Dacă nu are
    // comenzi”); pe pânză și în emailul randat de server câte un card pe rând, cât coloana (poza de 244 px, scrisă și în etichetă).
    await pagina.evaluate(() => window.ebApplyStarter('blank'));
    await pagina.click('#eb-canvas > [data-block-index="0"]', { position: { x: 6, y: 6 } });
    await pagina.click('.eb-block-btn[data-block-type="header"]');
    await pagina.waitForTimeout(150);
    await pagina.locator('.eb-block-btn[data-block-type="columns_2"]').dragTo(pagina.locator('#eb-canvas'), { targetPosition: { x: 300, y: 5 } });
    await pagina.waitForTimeout(200);
    const iColP = await indexTip(pagina, 'columns_2');
    await pagina.locator('.eb-block-btn[data-block-type="products"]').dragTo(pagina.locator('#eb-canvas [data-block-index="' + iColP + '"] .eb-col-cell[data-col-ci="0"]'));
    await pagina.waitForTimeout(300);
    const dupaTragereP = (await blocuri(pagina))[iColP];
    await pagina.fill('#eb-props-body input[data-k="title"]', 'Cele mai vândute');
    await pagina.click('#eb-props-titlu [data-inapoi-sectiune]');
    await pagina.waitForTimeout(150);
    const optiuniCol = await pagina.$$eval('#eb-props-body select[data-col-tip="1"] option', (o) => o.map((x) => x.value));
    await pagina.selectOption('#eb-props-body select[data-col-tip="1"]', 'products');
    await pagina.click('#eb-props-body [data-col-adauga="1"]');
    await pagina.waitForTimeout(200);
    // „Produsele din coș” e doar în emailurile automatizărilor „Coș abandonat”: într-o campanie nu se oferă.
    const surseP = await pagina.$$eval('#eb-props-body select[data-k="sursa"] option', (o) => o.map((x) => x.value));
    await pagina.selectOption('#eb-props-body select[data-k="sursa"]', 'ultima_comanda');
    await pagina.waitForTimeout(200);
    await pagina.fill('#eb-props-body input[data-k="title"]', 'Din ultima ta comandă');
    const panouP = await pagina.evaluate(() => ({ fara: Array.from(document.querySelectorAll('#eb-props-body select[data-k="fara_comanda"] option')).map((o) => o.value),
      text: document.getElementById('eb-props-body').innerText }));
    await pagina.waitForFunction((i) => document.querySelectorAll('#eb-canvas [data-block-index="' + i + '"] .eb-col-cell .nl-prod').length >= 2, iColP, { timeout: 8000 }).catch(() => {});
    await pagina.waitForTimeout(200);
    const panzaP = await pagina.evaluate((i) => {
      const sectiune = document.querySelector('#eb-canvas [data-block-index="' + i + '"]');
      return [0, 1].map((ci) => {
        const cell = sectiune.querySelector('.eb-col-cell[data-col-ci="' + ci + '"]');
        const carduri = Array.from(cell.querySelectorAll('.nl-prod')).map((c) => c.getBoundingClientRect());
        return { celula: Math.round(cell.getBoundingClientRect().width), n: carduri.length, latimi: carduri.map((r) => Math.round(r.width)),
          stanga: [...new Set(carduri.map((r) => Math.round(r.left)))].length, eticheta: cell.querySelector('.eb-pe-client') ? cell.querySelector('.eb-pe-client').textContent : '',
          poze: Array.from(cell.querySelectorAll('.nl-prod img')).map((im) => im.getAttribute('width')) };
      });
    }, iColP);
    const blocP = (await blocuri(pagina))[iColP];
    if (capturi) {
      await pagina.$eval('#eb-canvas [data-block-index="' + iColP + '"]', (el) => el.scrollIntoView({ block: 'start' })).catch(() => {});
      await pagina.waitForTimeout(150);
      await pagina.screenshot({ path: path.join(capturi, 'produse-coloane-builder.png') }).catch(() => {});
    }
    const sD = await clic(pagina, 'desktop');
    const pozeEmail = sD ? [...sD.html.matchAll(/<div class="nl-col-div"[\s\S]*?(?=<div class="nl-col-div"|<\/body>)/g)]
      .map((m) => [...m[0].matchAll(/<img src="[^"]+" alt="[^"]*" width="(\d+)"/g)].map((x) => x[1])) : [];
    if (capturi) await pagina.screenshot({ path: path.join(capturi, 'produse-coloane-email-680.png') }).catch(() => {});
    const sM = await clic(pagina, 'mobile');
    if (capturi) await pagina.screenshot({ path: path.join(capturi, 'produse-coloane-email-375.png') }).catch(() => {});
    await clic(pagina, 'edit');
    nota('G23 „Produse” într-o secțiune cu 2 coloane: tras din paletă în coloana din stânga și pus din „+ Adaugă” în cea din dreapta (2 produse, '
      + 'câte unul pe rând); în dreapta „Produsele din ultima comandă”, cu nota „Pentru fiecare client…” pe pânză și „Dacă nu are comenzi” '
      + '(ascunde / cele mai vândute); pe pânză și în emailul de 680 px cardurile cât coloana (poza de 244 px, și în etichetă); emailul și pe 375 px; '
      + 'fără „Produsele din coș” (doar la „Coș abandonat”)',
      dupaTragereP && dupaTragereP.columns[0][0] && dupaTragereP.columns[0][0].type === 'products' && optiuniCol.includes('products')
      && surseP.includes('ultima_comanda') && !surseP.includes('cos')
      && blocP.columns[1][0] && blocP.columns[1][0].type === 'products' && blocP.columns[1][0].sursa === 'ultima_comanda'
      && JSON.stringify(panouP.fara) === '["ascunde","vandute"]' && panouP.text.includes('Dacă nu are comenzi')
      && panzaP.every((c) => c.n === 2 && c.stanga === 1 && c.latimi.every((w) => w >= 260 && w <= c.celula) && c.poze.every((w) => w === '244'))
      && panzaP[0].eticheta === '' && panzaP[1].eticheta === 'Pentru fiecare client: produsele din ultima lui comandă'
      && sD && sD.text.includes('Din ultima ta comandă') && !sD.text.includes('Pentru fiecare client') && pozeEmail.length === 2
      && pozeEmail.every((p) => p.length === 2 && p.every((w) => w === '244')) && sM && sM.latime === 375 && sM.text.includes('Din ultima ta comandă'),
      JSON.stringify({ iColP, dupaTragereP: dupaTragereP && dupaTragereP.columns, optiuniCol, surseP, panouP: panouP.fara, panzaP, pozeEmail, sD: !!sD, sM: sM && sM.latime }));

    // G24 (11 dec 2026): pânza = emailul randat de server și cu blocurile noi: un „Cod HTML” (document întreg cu stiluri, @media, body), unul într-o
    // coloană, un bloc cu contur și colțuri, o secțiune cu contur pe fiecare coloană și una păstrată pe telefon; aceeași înălțime la 680 px (±1 px);
    // pe 375 px secțiunea păstrată rămâne pe un rând, cealaltă trece una sub alta.
    await clic(pagina, 'edit');
    await pagina.evaluate(() => {
      window.EB_DATE.sabloane.__noi = [
        { type: 'header', content: 'Contur și colțuri', align: 'center', font_size: 26, background: '#cfe0c3', text_color: '#1f3d2e', padding_top: 18, padding_bottom: 18,
          contur_latime: 3, contur_culoare: '#1f3d2e', contur_stil: 'dashed', colturi: 14 },
        { type: 'html', cod: '<!DOCTYPE html><html><head><style>body{margin:0;padding:18px;background:#fef3c7} h2{font-family:Georgia,serif;color:#b45309;margin:0 0 8px;font-size:24px}'
          + ' p{margin:0 0 10px;line-height:1.5} .btn{display:inline-block;padding:10px 18px;background:#b45309;color:#fff;text-decoration:none;border-radius:6px}'
          + ' @media (max-width:600px){h2{font-size:30px}} a:hover{opacity:.8}</style></head><body><h2>Oferta săptămânii</h2><p>Text din <b>codul lipit</b>, destul de lung cât '
          + 'să treacă pe al doilea rând în email și pe pânză.</p><p><a class="btn" href="https://exemplu.ro/oferta">Vezi oferta</a></p></body></html>', colturi: 12, padding_left: 20, padding_right: 20 },
        { type: 'columns_2', background: '#ffffff', padding_top: 10, padding_bottom: 10, contur_latime: 1, contur_culoare: '#cbd5e1', colturi: 10, columns: [
          [{ type: 'text', content: 'Coloana din stânga, cu un text pe două rânduri.', background: '' }],
          [{ type: 'html', cod: '<style>p{color:#1d4ed8;margin:6px 0}@media (max-width:400px){p{font-size:30px}}</style><p>Cod în coloană</p><p>al doilea rând</p>', background: '' }]] },
        { type: 'columns_3', background: '#f1f5f9', pastreaza_mobil: 1, columns: [[{ type: 'text', content: 'Unu', background: '' }], [{ type: 'text', content: 'Doi', background: '' }],
          [{ type: 'text', content: 'Trei', background: '' }]] },
        { type: 'text', content: 'Final', background: '#ffffff', padding_top: 10, padding_bottom: 10 },
      ];
      window.ebApplyStarter('magazin:__noi');
    });
    await pagina.waitForFunction(() => { const c = Array.from(document.querySelectorAll('#eb-canvas iframe.eb-html-cadru'));
      return c.length === 2 && c.every((f) => f.contentDocument && f.contentDocument.readyState === 'complete' && parseFloat(f.style.height) > 30); }, null, { timeout: 10000 }).catch(() => {});
    await pagina.waitForTimeout(1500);
    const panzaNoi = await pagina.evaluate(() => ({ h: document.getElementById('eb-canvas').getBoundingClientRect().height,
      blocuri: Array.from(document.querySelectorAll('#eb-canvas > .eb-bloc')).map((b) => Math.round(b.getBoundingClientRect().height * 10) / 10),
      cadre: Array.from(document.querySelectorAll('#eb-canvas iframe.eb-html-cadru')).map((f) => f.style.height) }));
    if (capturi) await pagina.locator('#eb-canvas').screenshot({ path: path.join(capturi, 'blocuri-noi-panza.png') }).catch(() => {});
    const sNoi = await clic(pagina, 'desktop');
    if (capturi) await pagina.screenshot({ path: path.join(capturi, 'blocuri-noi-email-680.png') }).catch(() => {});
    const sNoiMobil = await clic(pagina, 'mobile');
    const elMobil = await pagina.$('#eb-preview-iframe');
    const frameMobil = elMobil ? await elMobil.contentFrame() : null;
    const mobilNoi = frameMobil ? await frameMobil.evaluate(() => ({
      pastrate: Array.from(document.querySelectorAll('td[width="33%"], td[width="34%"]')).map((td) => Math.round(td.getBoundingClientRect().top)),
      fluide: Array.from(document.querySelectorAll('.nl-col-div')).map((d) => Math.round(d.getBoundingClientRect().top)),
      h2: (() => { const h = document.querySelector('[class^="nl-html-"] h2'); return h ? getComputedStyle(h).fontSize : ''; })(),
      stiluri: document.querySelectorAll('head style').length })) : null;
    if (capturi) await pagina.screenshot({ path: path.join(capturi, 'blocuri-noi-email-375.png') }).catch(() => {});
    await clic(pagina, 'edit');
    nota('G24 blocurile noi pe pânză = emailul randat de server: un „Cod HTML” (document întreg cu stiluri, @media, body) și unul într-o coloană, un bloc cu '
      + 'contur și colțuri, o secțiune cu contur pe fiecare coloană, una păstrată pe telefon: aceeași înălțime la 680 px (±1 px); pe 375 px secțiunea păstrată '
      + 'rămâne pe un rând, cealaltă trece una sub alta, iar @media din codul lipit se aplică (doar blocului); emailul are al doilea <style>',
      sNoi && Math.abs(panzaNoi.h - sNoi.card) <= 1 && panzaNoi.blocuri.length === 5 && mobilNoi && mobilNoi.pastrate.length === 3 && new Set(mobilNoi.pastrate).size === 1
      && mobilNoi.fluide.length === 2 && mobilNoi.fluide[1] > mobilNoi.fluide[0] && mobilNoi.h2 === '30px' && mobilNoi.stiluri === 2 && sNoiMobil && sNoiMobil.latime === 375,
      JSON.stringify({ panzaNoi, card: sNoi && sNoi.card, mobilNoi }));

    nota('nicio eroare JavaScript în pagina adminului', erori.length === 0, erori.join(' | '));
  } catch (e) {
    nota('Chromium: ' + String(e && e.message ? e.message : e), false);
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(rezultate) + '\n');
})();
