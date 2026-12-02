// Pluginul sertar_oferte în Chromium (tools/dev/test-sertar-oferte.php, partea F), pe desktop (1366 px) și pe telefon (390 px), cu
// datele demo și produsele și cadourile inventate ale testului: butonul de pe margine deschide sertarul (titlul, rândurile), Esc îl
// închide, fără derulare laterală (pe pagina coșului). În modul „cadouri”, coșul are întâi produsul testului (2 bucăți), ca pragurile să arate
// „Deblocat” și „Mai adaugă”. Capturile (deviceScaleFactor 2): sertar-<mod>-<desktop|telefon>.png.
// Variabile: CMS_DEV_URL, CMS_DEV_MOD (oferte | cadouri), CMS_DEV_PRODUS_COS (id), CMS_DEV_CAPTURI. Scrie pe stdout un JSON.
'use strict';

const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const baza = process.env.CMS_DEV_URL || 'http://127.0.0.1:8701';
const mod = process.env.CMS_DEV_MOD === 'cadouri' ? 'cadouri' : 'oferte';
const produsCos = Number(process.env.CMS_DEV_PRODUS_COS || 0);
const capturi = process.env.CMS_DEV_CAPTURI || '';
const rezultate = [];
const nota = (eticheta, ok, detalii) => rezultate.push({ eticheta, ok: !!ok, detalii: detalii || '' });

async function context(browser, latime) {
  const c = await browser.newContext({ viewport: { width: latime, height: latime < 500 ? 844 : 900 }, isMobile: latime < 500,
    hasTouch: latime < 500, deviceScaleFactor: 2, userAgent: latime < 500
      ? 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Mobile Safari/537.36'
      : 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36' });
  await c.route('**/*', (ruta) => {
    const adresa = ruta.request().url();
    return adresa.startsWith(baza) || adresa.startsWith('data:') ? ruta.continue() : ruta.abort();
  });
  return c;
}

async function inchideFerestre(pagina) {
  const popup = pagina.locator('#welcome-popup [data-welcome-popup-close]');
  if (await popup.count() && await popup.first().isVisible()) {
    await popup.first().click().catch(() => {});
  }
  // Bannerul de cookie-uri acoperă, pe telefon, butonul sertarului de jos (și e acoperit de el): acordul dat direct, din script.
  await pagina.locator('[data-ax-cc="toate"]').first().evaluate((b) => b.click()).catch(() => {});
  for (const text of ['Am înțeles', 'Accept toate']) {
    const buton = pagina.getByRole('button', { name: text });
    if (await buton.count()) {
      await buton.first().click().catch(() => {});
    }
  }
  await pagina.waitForTimeout(250);
}

async function sertar(browser, latime) {
  const eticheta = 'sertar ' + mod + ' ' + latime;
  const c = await context(browser, latime);
  const pagina = await c.newPage();
  const erori = [];
  pagina.on('pageerror', (e) => erori.push(String(e)));
  // Pagina coșului: are lățimea telefonului (prima pagină a site-ului demo are o poză mai lată decât ecranul, care micșorează
  // pagina pe telefon).
  await pagina.goto(baza + '/', { waitUntil: 'load' });
  if (mod === 'cadouri' && produsCos) {
    await pagina.request.post(baza + '/cos/adauga/' + produsCos, { form: { quantity: '2' } });
  }
  await pagina.goto(baza + '/cos', { waitUntil: 'load' });
  await inchideFerestre(pagina);
  const aside = pagina.locator('[data-bv-bbd-sidebar]');
  const buton = pagina.locator('[data-bv-bbd-sidebar-handle]');
  nota(eticheta + ': butonul sertarului e pe pagină („' + (mod === 'cadouri' ? 'Cadouri' : 'Oferte') + '”)', await buton.count() === 1
    && (await buton.innerText()).trim().toLowerCase() === (mod === 'cadouri' ? 'cadouri' : 'oferte'));
  // Clicul unde se vede butonul: pe telefon sertarul închis e tăiat (clip-path) la mijlocul înălțimii lui, deci mijlocul butonului
  // poate fi sub conținutul paginii; se caută pe verticală un punct în care butonul e cel de deasupra.
  const punct = await buton.evaluate((b) => {
    const r = b.getBoundingClientRect();
    const x = Math.max(1, r.left + r.width / 2);
    for (let y = Math.max(1, r.top); y < Math.min(window.innerHeight - 1, r.bottom); y += 8) {
      const el = document.elementFromPoint(x, y);
      if (el && (el === b || b.contains(el))) { return { x, y }; }
    }
    return null;
  });
  nota(eticheta + ': butonul se vede (un punct al lui e deasupra paginii)', punct !== null);
  if (punct) {
    await pagina.mouse.click(punct.x, punct.y);
  }
  await pagina.waitForSelector('[data-bv-bbd-sidebar].is-open', { timeout: 5000 }).catch(() => null);
  await pagina.waitForTimeout(400);
  const titlu = (await aside.locator('h3').innerText().catch(() => '')).trim();
  nota(eticheta + ': clicul deschide sertarul, cu titlul și rândurile lui', await aside.evaluate((a) => a.classList.contains('is-open'))
    && titlu === (process.env.CMS_DEV_TITLU || (mod === 'cadouri' ? 'Cadouri la comandă' : 'Produse cu preț redus'))
    && await aside.locator('.bv-bbd-sidebar__item').first().isVisible(), titlu);
  if (mod === 'cadouri') {
    const praguri = await aside.locator('.bv-sertar-cadouri__prag').allInnerTexts();
    nota(eticheta + ': pragurile: 50 lei deblocat, 200 lei „Mai adaugă 100,00 lei”, linkul „Vezi coșul”', praguri.length === 2
      && praguri[0].includes(process.env.CMS_DEV_DEBLOCAT || 'Deblocat') && praguri[1].includes(process.env.CMS_DEV_LIPSA || 'Mai adaugă 100,00 lei')
      && await aside.locator('.bv-sertar-cadouri__cos a').isVisible(), JSON.stringify(praguri));
  }
  // Culorile alese (CMS_DEV_CULORI = „fundal buton,text buton,fundal coș,text coș” în rgb(...)): cele calculate de browser.
  if (process.env.CMS_DEV_CULORI) {
    const asteptat = process.env.CMS_DEV_CULORI.split('|');
    const vazut = await aside.evaluate((a) => {
      const h = getComputedStyle(a.querySelector('.bv-bbd-sidebar__handle'));
      const cos = a.querySelector('.bv-sertar-cadouri__cos a');
      const c = cos ? getComputedStyle(cos) : null;
      return [h.backgroundColor, h.color, c ? c.backgroundColor : '', c ? c.color : ''];
    });
    nota(eticheta + ': culorile alese (butonul de pe margine și „Vezi coșul”)', JSON.stringify(vazut) === JSON.stringify(asteptat), JSON.stringify(vazut));
  }
  // Înălțimea aleasă (CMS_DEV_INALTIME_DESKTOP / _TELEFON, % din ecran): sertarul deschis o are, iar lista se derulează.
  const inaltime = Number(latime < 500 ? process.env.CMS_DEV_INALTIME_TELEFON || 0 : process.env.CMS_DEV_INALTIME_DESKTOP || 0);
  if (inaltime > 0) {
    const m = await aside.evaluate((a) => {
      const lista = a.querySelector('.bv-bbd-sidebar__list');
      const inainte = lista.scrollTop;
      lista.scrollTop = 10000;
      return { h: a.getBoundingClientRect().height, ecran: window.innerHeight, derulabila: lista.scrollHeight > lista.clientHeight + 2,
        derulat: lista.scrollTop > inainte, jos: lista.getBoundingClientRect().bottom <= a.getBoundingClientRect().bottom + 1 };
    });
    nota(eticheta + ': înălțimea aleasă (' + inaltime + '% din ecran) și lista se derulează până jos',
      Math.abs(m.h - m.ecran * inaltime / 100) <= 3 && m.derulabila && m.derulat && m.jos, JSON.stringify(m));
    if (latime >= 500) {
      // Rotița mouse-ului peste listă o derulează (pe calculator, înainte, lista nu se derula deloc).
      const lista = aside.locator('.bv-bbd-sidebar__list');
      await lista.evaluate((l) => { l.scrollTop = 0; });
      const box = await lista.boundingBox();
      await pagina.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
      await pagina.mouse.wheel(0, 400);
      await pagina.waitForTimeout(300);
      nota(eticheta + ': rotița mouse-ului derulează lista din sertar', await lista.evaluate((l) => l.scrollTop > 0));
    }
  }
  nota(eticheta + ': fără derulare laterală', await pagina.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1));
  if (capturi) {
    await pagina.screenshot({ path: path.join(capturi, 'sertar-' + mod + '-' + (latime < 500 ? 'telefon' : 'desktop') + '.png'), fullPage: false });
  }
  await pagina.keyboard.press('Escape');
  await pagina.waitForTimeout(300);
  nota(eticheta + ': Esc închide sertarul', !(await aside.evaluate((a) => a.classList.contains('is-open'))));
  nota(eticheta + ': nicio eroare JavaScript', erori.length === 0, erori.join(' | '));
  await c.close();
}

(async () => {
  if (capturi) {
    fs.mkdirSync(capturi, { recursive: true });
  }
  const browser = await chromium.launch();
  try {
    await sertar(browser, 1366);
    await sertar(browser, 390);
  } catch (e) {
    nota('browserul a mers până la capăt (' + mod + ')', false, String(e && e.stack || e));
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(rezultate) + '\n');
})();
