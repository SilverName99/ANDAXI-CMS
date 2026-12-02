// Bara de filtre a secțiunii {{products_by_template:…|filtre=da}} în Chromium (tools/dev/test-designuri.php, partea B), la 1280
// și 390 px: „Conține produsul” lasă doar pachetele cu acel produs, „Ordonează” reașază cardurile, „Toate” le aduce înapoi,
// fără derulare laterală și fără erori JavaScript. Variabile: CMS_DEV_URL (pagina), CMS_DEV_PRODUS (id-ul ales),
// CMS_DEV_ASTEPTAT (câte carduri rămân). Scrie pe stdout un JSON cu rezultatele.
'use strict';

const { chromium } = require('playwright');

const url = process.env.CMS_DEV_URL || '';
const produs = process.env.CMS_DEV_PRODUS || '';
const asteptat = Number(process.env.CMS_DEV_ASTEPTAT || 0);
const rezultate = [];
const nota = (eticheta, ok, detalii) => rezultate.push({ eticheta, ok: !!ok, detalii: detalii || '' });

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
    const e = latime + ' px: ';
    const bara = p.locator('[data-tpl-filtre]');
    const vizibile = () => p.$$eval('[data-tpl-filtre] ~ .bv-tpl-products__grid > *', (l) => l.filter((x) => !x.hidden && getComputedStyle(x).display !== 'none').length);
    const total = await p.$$eval('[data-tpl-filtre] ~ .bv-tpl-products__grid > *', (l) => l.length);
    nota(e + 'bara se vede (JavaScript a pornit-o), cu numărul cardurilor', await bara.isVisible()
      && (await p.locator('[data-tpl-numar]').innerText()).trim() === total + ' rezultate', String(total));
    await p.selectOption('[data-tpl-produs]', produs);
    const dupaFiltru = await vizibile();
    nota(e + '„Conține produsul”: rămân doar pachetele cu produsul ales', dupaFiltru === asteptat
      && (await p.locator('[data-tpl-numar]').innerText()).trim() === asteptat + ' din ' + total, String(dupaFiltru));
    await p.selectOption('[data-tpl-produs]', '');
    await p.selectOption('[data-tpl-ordine]', 'pret-asc');
    const preturi = await p.$$eval('[data-tpl-filtre] ~ .bv-tpl-products__grid > *', (l) => l.filter((x) => !x.hidden).map((x) => {
      const pret = x.querySelector('.bv-popular-card__price');
      return pret ? parseFloat((pret.childNodes[0].textContent || '').replace(/[^0-9.]/g, '')) : NaN;
    }));
    const crescator = preturi.every((v, i) => i === 0 || Number.isNaN(v) || Number.isNaN(preturi[i - 1]) || v >= preturi[i - 1]);
    nota(e + '„Toate” le aduce înapoi, „Preț crescător” le așază după preț', await vizibile() === total && crescator, JSON.stringify(preturi.slice(0, 8)));
    await p.selectOption('[data-tpl-ordine]', 'pret-desc');
    const primul = await p.$$eval('[data-tpl-filtre] ~ .bv-tpl-products__grid > *', (l) => l[0].textContent.replace(/\s+/g, ' ').slice(0, 60));
    nota(e + '„Preț descrescător” schimbă ordinea', primul !== '', primul);
    nota(e + 'fără derulare laterală', await p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1));
    nota(e + 'nicio eroare JavaScript', erori.length === 0, erori.join(' | '));
    await c.close();
  }
  await browser.close();
  process.stdout.write(JSON.stringify(rezultate));
})().catch((err) => { process.stdout.write(JSON.stringify([{ eticheta: 'scriptul a căzut', ok: false, detalii: String(err) }])); });
