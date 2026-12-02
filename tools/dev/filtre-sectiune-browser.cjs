// Bara de filtre a secțiunii {{products_by_template:…|filtre=da}} în Chromium (tools/dev/test-designuri.php, partea B), la 1280
// și 390 px: „Filtre” deschide sertarul, „Conține produsul” lasă doar pachetele cu acel produs (și închide sertarul), „Ordonează”
// reașază cardurile, „Toate” le aduce înapoi; pe telefon două pe rând; fără derulare laterală și fără erori JavaScript.
// Variabile: CMS_DEV_URL (pagina), CMS_DEV_PRODUS (id-ul ales), CMS_DEV_ASTEPTAT (câte carduri rămân), CMS_DEV_CAPTURI (opțional).
// Scrie pe stdout un JSON cu rezultatele.
'use strict';

const path = require('path');
const { chromium } = require('playwright');

const url = process.env.CMS_DEV_URL || '';
const produs = process.env.CMS_DEV_PRODUS || '';
const asteptat = Number(process.env.CMS_DEV_ASTEPTAT || 0);
const capturi = process.env.CMS_DEV_CAPTURI || '';
const rezultate = [];
const nota = (eticheta, ok, detalii) => rezultate.push({ eticheta, ok: !!ok, detalii: detalii || '' });
const GRILA = '[data-tpl-filtre] ~ .bv-tpl-products__grid > *';

(async () => {
  const browser = await chromium.launch();
  for (const latime of [1280, 390]) {
    const c = await browser.newContext({ viewport: { width: latime, height: 900 } });
    const origine = new URL(url).origin;
    await c.route('**/*', (r) => (r.request().url().startsWith(origine) ? r.continue() : r.abort()));
    const p = await c.newPage();
    const erori = [];
    p.on('pageerror', (e) => erori.push(String(e)));
    await p.goto(url, { waitUntil: 'load' });
    await p.addStyleTag({ content: '#welcome-popup,#cookie-banner,.ax-cc-tab,[data-bv-bbd-sidebar]{display:none!important}' });
    const e = latime + ' px: ';
    const vizibile = () => p.$$eval(GRILA, (l) => l.filter((x) => !x.hidden && getComputedStyle(x).display !== 'none').length);
    const total = await p.$$eval(GRILA, (l) => l.length);
    const numar = async () => (await p.locator('[data-tpl-numar]').innerText()).trim();
    nota(e + 'bara se vede (JavaScript a pornit-o), cu numărul produselor', await p.locator('[data-tpl-filtre]').isVisible()
      && /^\d+ (de )?produse$/.test(await numar()) && (await numar()).startsWith(total + ' '), await numar());
    await p.click('[data-tpl-filtre-deschide]');
    await p.waitForTimeout(400);
    const sertar = p.locator('[data-tpl-sertar]');
    // Pe calculator filtrele se deschid sub buton, în pagină (nu e fereastră); pe telefon, sertarul modal din stânga.
    const pozitie = await sertar.evaluate((s) => ({ pos: getComputedStyle(s).position, sub: s.getBoundingClientRect().top
      >= document.querySelector('[data-tpl-filtre]').getBoundingClientRect().bottom - 1 }));
    nota(e + (latime < 500 ? '„Filtre” deschide sertarul modal din stânga' : '„Filtre” deschide filtrele sub buton, în pagină')
      + ' („Conține produsul”)', await sertar.isVisible() && (await sertar.textContent()).includes('Conține produsul')
      && (latime < 500 ? pozitie.pos === 'fixed' && (await sertar.getAttribute('aria-modal')) === 'true'
        : pozitie.pos === 'static' && pozitie.sub && (await sertar.getAttribute('aria-modal')) === null), JSON.stringify(pozitie));
    if (capturi) { await p.screenshot({ path: path.join(capturi, 'filtre-sertar-' + latime + '.png') }); }
    await sertar.locator('[data-tpl-produs="' + produs + '"]').click();
    await p.waitForTimeout(400);
    const dupaFiltru = await vizibile();
    nota(e + '„Conține produsul”: rămân doar pachetele cu produsul ales, sertarul se închide, bulina „1” pe „Filtre”', dupaFiltru === asteptat
      && (await numar()) === asteptat + ' din ' + total && !(await sertar.evaluate((s) => s.classList.contains('is-open')))
      && await p.locator('[data-tpl-filtre-nr]').isVisible(), String(dupaFiltru));
    await p.click('[data-tpl-filtre-deschide]');
    await p.waitForTimeout(450);
    await sertar.locator('[data-tpl-produs=""]').click();
    await p.waitForTimeout(300);
    await p.click('[data-tpl-sort-deschide]');
    await p.locator('[data-tpl-ordine="pret-asc"]').click();
    const preturi = await p.$$eval(GRILA, (l) => l.filter((x) => !x.hidden).map((x) => {
      const pret = x.querySelector('.bv-popular-card__price');
      return pret ? parseFloat((pret.childNodes[0].textContent || '').replace(/[^0-9.]/g, '')) : NaN;
    }));
    const crescator = preturi.every((v, i) => i === 0 || Number.isNaN(v) || Number.isNaN(preturi[i - 1]) || v >= preturi[i - 1]);
    nota(e + '„Toate” le aduce înapoi, „Preț crescător” le așază după preț, butonul arată ordonarea aleasă', await vizibile() === total && crescator
      && (await p.locator('[data-tpl-sort-text]').innerText()).trim() === 'Preț crescător', JSON.stringify(preturi.slice(0, 8)));
    if (latime < 500) {
      const coloane = await p.$eval('[data-tpl-filtre] ~ .bv-tpl-products__grid', (g) => getComputedStyle(g).gridTemplateColumns.split(' ').length);
      nota(e + 'două pachete pe rând pe telefon', coloane === 2, String(coloane));
    }
    if (capturi) { await p.screenshot({ path: path.join(capturi, 'filtre-bara-' + latime + '.png') }); }
    nota(e + 'fără derulare laterală', await p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1));
    nota(e + 'nicio eroare JavaScript', erori.length === 0, erori.join(' | '));
    await c.close();
  }
  await browser.close();
  process.stdout.write(JSON.stringify(rezultate));
})().catch((err) => { process.stdout.write(JSON.stringify([{ eticheta: 'scriptul a căzut', ok: false, detalii: String(err) }])); });
