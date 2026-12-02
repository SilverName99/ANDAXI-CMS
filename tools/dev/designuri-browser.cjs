// Designurile listelor de produse în Chromium (tools/dev/test-designuri.php, partea E), la 1280 px și la 390 px: pagina de probă
// cu fiecare design de secțiune ({{produse:…}}), fiecare design al magazinului ({{shop_catalog|design=…}}, cerut pe rând prin
// fișierul de comandă: testul PHP schimbă pagina magazinului și răspunde „gata:<design>”) și lista codurilor din editorul
// paginilor. Verifică: fără derulare laterală, butoanele și tastele caruselului, numărătoarea ofertei, sertarul filtrelor
// (coloana pe telefon, vitrina), căutarea ghidului, căutarea în lista codurilor, constructorul și „Inserează” în CodeMirror.
// Capturile (deviceScaleFactor 1, ca să rămână mici) în CMS_DEV_CAPTURI. Scrie pe stdout un JSON cu rezultatele.
// Variabile: CMS_DEV_URL, CMS_DEV_ADMIN_EMAIL, CMS_DEV_PAROLA, CMS_DEV_CAPTURI, CMS_DEV_PAGINA_ADMIN, CMS_DEV_DESIGNURI, CMS_DEV_COMANDA.
'use strict';

const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const baza = process.env.CMS_DEV_URL || 'http://127.0.0.1:8701';
const capturi = process.env.CMS_DEV_CAPTURI || '';
const paginaAdmin = process.env.CMS_DEV_PAGINA_ADMIN || '';
const designuri = (process.env.CMS_DEV_DESIGNURI || '').split(',').filter(Boolean);
const comanda = process.env.CMS_DEV_COMANDA || '';
const rezultate = [];
const nota = (eticheta, ok, detalii) => rezultate.push({ eticheta, ok: !!ok, detalii: detalii || '' });
const ascunde = '#welcome-popup,#cookie-banner,.ax-cc-tab,[data-bv-bbd-sidebar],[class^="fc-"],[class*=" fc-"]{display:none!important}';

async function context(browser, latime) {
  const c = await browser.newContext({ viewport: { width: latime, height: latime < 500 ? 844 : 900 }, isMobile: latime < 500, hasTouch: latime < 500,
    userAgent: latime < 500 ? 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Mobile Safari/537.36'
      : 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36' });
  await c.route('**/*', (r) => (r.request().url().startsWith(baza) || r.request().url().startsWith('data:') ? r.continue() : r.abort()));
  return c;
}

const faraDerulareLaterala = (p) => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

async function pregateste(p) {
  await p.evaluate(() => document.querySelectorAll('img[loading=lazy]').forEach((i) => { i.loading = 'eager'; }));
  await p.addStyleTag({ content: ascunde });
  await p.waitForTimeout(400);
}

async function captura(p, selector, nume, maxInaltime) {
  if (!capturi) return;
  const el = await p.$(selector);
  if (!el) return;
  await el.scrollIntoViewIfNeeded();
  await p.waitForTimeout(150);
  const bb = await el.boundingBox();
  const sy = await p.evaluate(() => window.scrollY);
  await p.screenshot({ path: path.join(capturi, nume + '.png'), fullPage: true,
    clip: { x: bb.x, y: bb.y + sy, width: bb.width, height: Math.min(maxInaltime || 100000, bb.height) } });
}

async function cereMagazin(design) {
  fs.writeFileSync(comanda, 'magazin:' + design);
  for (let i = 0; i < 200; i++) {
    await new Promise((r) => setTimeout(r, 100));
    if (fs.existsSync(comanda) && fs.readFileSync(comanda, 'utf8').trim() === 'gata:' + design) return true;
  }
  return false;
}

async function sectiuni(browser, latime, eticheta) {
  const c = await context(browser, latime);
  const p = await c.newPage();
  const erori = [];
  p.on('pageerror', (e) => erori.push(String(e)));
  await p.goto(baza + '/proba-designuri', { waitUntil: 'load' });
  nota(eticheta + ': pagina secțiunilor fără derulare laterală', await faraDerulareLaterala(p));
  await pregateste(p);
  // Caruselul: „înainte” derulează, „înapoi” devine activ, tasta → derulează mai departe.
  const pista = p.locator('[data-pd-carusel]').first();
  await pista.scrollIntoViewIfNeeded();
  const s0 = await pista.evaluate((el) => el.scrollLeft);
  const oprit = (sel) => p.locator(sel).first().evaluate((el) => el.getAttribute('aria-disabled') === 'true');
  const inapoiInainte = await oprit('[data-pd-inapoi]');
  await p.locator('[data-pd-inainte]').first().click();
  await p.waitForTimeout(700);
  const s1 = await pista.evaluate((el) => el.scrollLeft);
  const inapoiDupa = await oprit('[data-pd-inapoi]');
  await pista.focus();
  await p.keyboard.press('ArrowRight');
  await p.waitForTimeout(700);
  const s2 = await pista.evaluate((el) => el.scrollLeft);
  nota(eticheta + ': caruselul — „înapoi” oprit la început, „înainte” derulează, „înapoi” pornit, tasta → mai departe',
    inapoiInainte && s1 > s0 && !inapoiDupa && s2 > s1, JSON.stringify({ s0, s1, s2, inapoiInainte, inapoiDupa }));
  await p.keyboard.press('ArrowLeft');
  await p.waitForTimeout(700);
  nota(eticheta + ': caruselul — tasta ← înapoi', (await pista.evaluate((el) => el.scrollLeft)) < s2);
  // Din tastatură: Enter pe „Produsele următoare” până la capăt; butonul rămâne focalizat (aria-disabled, nu disabled).
  if (await p.locator('[data-pd-inainte]').first().isVisible()) {
    await p.locator('[data-pd-inainte]').first().focus();
    for (let i = 0; i < 12; i++) {
      await p.keyboard.press('Enter');
      await p.waitForTimeout(450);
    }
    const focus = await p.evaluate(() => document.activeElement && document.activeElement.hasAttribute('data-pd-inainte'));
    const capat = await oprit('[data-pd-inainte]');
    nota(eticheta + ': caruselul din tastatură — la capăt „înainte” e oprit (aria-disabled) și focusul rămâne pe el', focus && capat,
      JSON.stringify({ focus, capat }));
  }
  await pista.evaluate((el) => { el.style.scrollBehavior = 'auto'; el.scrollLeft = 0; });
  await p.waitForTimeout(300);
  // Numărătoarea ofertei merge (secundele se schimbă).
  const t1 = await p.locator('[data-pd-pana-text]').first().textContent().catch(() => '');
  await p.waitForTimeout(1300);
  const t2 = await p.locator('[data-pd-pana-text]').first().textContent().catch(() => '');
  nota(eticheta + ': numărătoarea ofertei se schimbă', t1 !== '' && t1 !== t2 && /\d+ s$/.test(t2), JSON.stringify([t1, t2]));
  // Comparația: pe telefon tabelul se derulează în cutia lui, nu pagina.
  const comp = await p.locator('.pd-comp').first().evaluate((el) => ({ lat: el.scrollWidth, vazut: el.clientWidth }));
  nota(eticheta + ': comparația încape (pe telefon se derulează doar tabelul)', latime > 500 ? comp.lat <= comp.vazut + 1 : comp.lat > comp.vazut, JSON.stringify(comp));
  const sufix = latime > 500 ? 'desktop' : 'telefon';
  for (const d of ['carusel', 'evidentiat', 'carduri-late', 'oferta', 'comparatie', 'pachet']) {
    await captura(p, 'section.pd--' + d, 'B-' + d + '-' + sufix, latime > 500 ? 1400 : 2200);
  }
  nota(eticheta + ': fără erori JavaScript pe pagina secțiunilor', erori.length === 0, erori.join(' | '));
  await c.close();
}

async function magazin(browser, latime, eticheta, design) {
  const c = await context(browser, latime);
  const p = await c.newPage();
  const erori = [];
  p.on('pageerror', (e) => erori.push(String(e)));
  const cale = design === 'banner-categorie' ? '/categorie/ceaiuri' : '/magazin';
  await p.goto(baza + cale, { waitUntil: 'load' });
  nota(eticheta + ' ' + design + ': fără derulare laterală', await faraDerulareLaterala(p));
  await pregateste(p);
  const sufix = latime > 500 ? 'desktop' : 'telefon';
  if ((design === 'coloana' && latime < 500) || design === 'vitrina') {
    const buton = p.locator('[data-scd-filtre-deschide]');
    const vizibilInainte = await p.locator('[data-scd-filtre]').evaluate((el) => el.getBoundingClientRect().right > 0 && getComputedStyle(el).visibility !== 'hidden');
    await buton.click();
    await p.waitForTimeout(450);
    const deschis = await p.locator('[data-scd-filtre]').evaluate((el) => el.getBoundingClientRect().left >= -1 && getComputedStyle(el).visibility !== 'hidden');
    if (capturi) await p.screenshot({ path: path.join(capturi, 'A-' + design + '-' + sufix + '-filtre.png') });
    // Tastatura: sertarul deschis e un dialog modal, iar Tab și Shift+Tab rămân în el.
    const dialog = await p.locator('[data-scd-filtre]').evaluate((el) => el.getAttribute('role') === 'dialog' && el.getAttribute('aria-modal') === 'true');
    const cate = await p.locator('[data-scd-filtre] a[href], [data-scd-filtre] button').count();
    let iesit = false;
    for (let i = 0; i < cate + 2; i++) {
      await p.keyboard.press('Tab');
      if (!(await p.evaluate(() => !!document.activeElement.closest('[data-scd-filtre]')))) iesit = true;
    }
    for (let i = 0; i < 3; i++) {
      await p.keyboard.press('Shift+Tab');
      if (!(await p.evaluate(() => !!document.activeElement.closest('[data-scd-filtre]')))) iesit = true;
    }
    nota(eticheta + ' ' + design + ': sertarul deschis e dialog modal și Tab nu iese din el', dialog && !iesit, JSON.stringify({ dialog, iesit, cate }));
    await p.keyboard.press('Escape');
    await p.waitForTimeout(450);
    const inchis = await p.locator('[data-scd-filtre]').evaluate((el) => el.getBoundingClientRect().right <= 0 || getComputedStyle(el).visibility === 'hidden');
    const faraDialog = await p.locator('[data-scd-filtre]').evaluate((el) => !el.hasAttribute('role') && !el.hasAttribute('aria-modal'));
    const focusPeButon = await p.evaluate(() => !!document.activeElement && document.activeElement.hasAttribute('data-scd-filtre-deschide'));
    nota(eticheta + ' ' + design + ': sertarul „Filtre” se deschide și Esc îl închide (fără rolul de dialog, focusul înapoi pe „Filtre”)',
      !vizibilInainte && deschis && inchis && faraDialog && focusPeButon, JSON.stringify({ vizibilInainte, deschis, inchis, faraDialog, focusPeButon }));
  }
  if (design === 'coloana' && latime > 500) {
    nota(eticheta + ' coloana: filtrele la vedere în stânga', await p.locator('[data-scd-filtre]').isVisible());
  }
  if (design === 'ghid') {
    const total = await p.locator('[data-scd-grila] > *').count();
    await p.fill('[data-scd-cauta] input', 'ceai');
    await p.waitForTimeout(200);
    const vazute = await p.locator('[data-scd-grila] > *:not([hidden])').count();
    await p.fill('[data-scd-cauta] input', 'zzzzzz');
    await p.waitForTimeout(200);
    const gol = await p.locator('[data-scd-fara-rezultat]').isVisible();
    await p.fill('[data-scd-cauta] input', '');
    nota(eticheta + ' ghid: căutarea filtrează produsele din pagină (și mesajul fără rezultat)', vazute > 0 && vazute < total && gol, JSON.stringify({ total, vazute, gol }));
  }
  const sort = p.locator('[data-shop-sort-toggle]');
  if (await sort.count()) {
    await sort.click();
    nota(eticheta + ' ' + design + ': meniul sortării se deschide', await p.locator('[data-shop-sort-menu]').isVisible());
    await sort.click();
  }
  await captura(p, 'section.scd', 'A-' + design + '-' + sufix, latime > 500 ? 1250 : 1700);
  nota(eticheta + ' ' + design + ': fără erori JavaScript', erori.length === 0, erori.join(' | '));
  await c.close();
}

async function admin(browser, latime, eticheta) {
  const c = await context(browser, latime);
  const p = await c.newPage();
  const erori = [];
  p.on('pageerror', (e) => erori.push(String(e)));
  await p.goto(baza + '/admin/login');
  await p.fill('input[name=email]', process.env.CMS_DEV_ADMIN_EMAIL || 'admin@exemplu.ro');
  await p.fill('input[name=password]', process.env.CMS_DEV_PAROLA || '');
  await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);
  await p.goto(baza + '/admin/pages/' + paginaAdmin + '/edit', { waitUntil: 'load' });
  await p.click('#coduri-pagina summary');
  await p.waitForTimeout(200);
  const sufix = latime > 500 ? 'desktop' : 'telefon';
  await captura(p, '#coduri-pagina', 'C-coduri-' + sufix, latime > 500 ? 1500 : 2400);
  const toate = await p.locator('#coduri-pagina [data-adm-cod-rand]').count();
  await p.fill('#coduri-pagina [data-adm-coduri-cauta]', 'eveniment');
  await p.waitForTimeout(150);
  const vazute = await p.locator('#coduri-pagina [data-adm-cod-rand]:not([hidden])').count();
  const mesaj = await p.locator('#coduri-pagina [data-adm-coduri-mesaj]').textContent();
  await captura(p, '#coduri-pagina', 'C-coduri-cautare-' + sufix, 900);
  await p.fill('#coduri-pagina [data-adm-coduri-cauta]', '');
  nota(eticheta + ': căutarea în lista codurilor', vazute > 0 && vazute < toate && /găsit/.test(mesaj || ''), JSON.stringify({ toate, vazute, mesaj }));
  const panou = '[data-adm-constructor-panou=produse] ';
  await p.selectOption(panou + '[data-c=sursa]', 'categorie');
  await p.selectOption(panou + '[data-c=categorie]', 'ceaiuri');
  await p.selectOption(panou + '[data-c=design]', 'oferta');
  await p.fill(panou + '[data-c=limit]', '4');
  await p.fill(panou + '[data-c=titlu]', 'Oferte | de {iarnă}');
  await p.fill(panou + '[data-c=pana]', '2026-12-31T23:00');
  const cod = (await p.locator('[data-adm-constructor-cod]').textContent()) || '';
  nota(eticheta + ': constructorul scrie codul pe loc (fără „|” și acolade din texte)',
    cod === '{{produse:categorie=ceaiuri|design=oferta|limit=4|titlu=Oferte de iarnă|pana=2026-12-31 23:00}}', cod);
  await captura(p, '[data-adm-constructor]', 'C-constructor-' + sufix);
  await p.click('[data-adm-constructor] [data-adm-insereaza]');
  await p.waitForTimeout(200);
  const valoare = await p.evaluate(() => { const el = Array.from(document.querySelectorAll('.CodeMirror')).find((x) => x.CodeMirror); return el ? el.CodeMirror.getValue() : ''; });
  nota(eticheta + ': „Inserează” scrie codul în editorul HTML (CodeMirror)', valoare.includes(cod), valoare.slice(0, 200));
  await p.click('[data-adm-constructor-tab=magazin]');
  await p.selectOption('[data-adm-constructor-panou=magazin] [data-c=design]', 'ghid');
  await p.fill('[data-adm-constructor-panou=magazin] [data-c=categorii]', 'ceaiuri:Somn liniștit,miere');
  const codMagazin = (await p.locator('[data-adm-constructor-cod]').textContent()) || '';
  nota(eticheta + ': constructorul paginii magazinului', codMagazin === '{{shop_catalog|design=ghid|categorii=ceaiuri:Somn liniștit,miere}}', codMagazin);
  await captura(p, '[data-adm-constructor]', 'C-constructor-magazin-' + sufix);
  const butonCopiaza = p.locator('#coduri-pagina [data-adm-cod-rand] [data-adm-copiaza]').first();
  await butonCopiaza.click();
  await p.waitForTimeout(150);
  nota(eticheta + ': „Copiază” răspunde (copiat sau selectat)', /Copiat|Selectat/.test((await butonCopiaza.textContent()) || ''));
  nota(eticheta + ': adminul fără derulare laterală', await faraDerulareLaterala(p));
  nota(eticheta + ': adminul fără erori JavaScript', erori.length === 0, erori.join(' | '));
  if (latime > 500) {
    await p.goto(baza + '/admin/products/cutii-promo', { waitUntil: 'load' });
    if (capturi) await p.screenshot({ path: path.join(capturi, 'C-cutii-promo-desktop.png'), fullPage: true });
  }
  await c.close();
}

(async () => {
  const browser = await chromium.launch();
  try {
    if (capturi) fs.mkdirSync(capturi, { recursive: true });
    await sectiuni(browser, 1280, '1280 px');
    await sectiuni(browser, 390, '390 px');
    for (const d of designuri) {
      if (!(await cereMagazin(d))) {
        nota('magazinul cu designul ' + d + ' pregătit', false, 'testul PHP n-a răspuns');
        continue;
      }
      await magazin(browser, 1280, '1280 px', d);
      await magazin(browser, 390, '390 px', d);
    }
    await admin(browser, 1280, '1280 px');
    await admin(browser, 390, '390 px');
  } catch (e) {
    nota('Chromium: fără excepții', false, String(e && e.stack ? e.stack : e));
  } finally {
    await browser.close();
  }
  console.log(JSON.stringify(rezultate));
})();
