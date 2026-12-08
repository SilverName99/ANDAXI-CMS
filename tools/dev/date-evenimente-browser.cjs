/**
 * Partea din browser a porții G-evenimente (tools/dev/test-date-evenimente.php; pista K, docs/MAGAZIN-WC.md, „K. Datele
 * evenimentelor”), pe serverul de probă al testului (o captură INVENTATĂ, „Atelierele Probă”), în Chromium, cu Playwright:
 *
 *  - pagina produsului: lista „Selectează data” e obligatorie (fără dată, browserul nu trimite nimic); cu o dată, `wc/v1/cos-plutitor.js`
 *    trimite formularul prin API cu `wcpc_selected_date`, iar numărul coșului crește; o dată care nu mai e bună (o opțiune adăugată
 *    în pagină) e refuzată de server, cu mesajul arătat în panoul coșului;
 *  - pagina calendarului: `wcpc/v1/calendar.js` desenează luna din `data-events` randat de server (regiunea `wcpc:evenimente`);
 *  - nicio eroare JavaScript, nicio cerere spre altă gazdă;
 *  - cu CMS_DEV_CAPTURI, capturile pentru proprietar (deviceScaleFactor 2): luna pe calculator, fereastra unui eveniment, luna pe
 *    telefon, lista unei zile pe telefon, lista datelor de pe pagina produsului.
 *
 *   CMS_DEV_URL=http://127.0.0.1:<port> CMS_DEV_PRODUS=/product/<slug>/ CMS_DEV_CALENDAR=/calendar/ CMS_DEV_ZI=<Y-m-d>
 *   CMS_DEV_REZULTAT=<fișier.json> [CMS_DEV_CAPTURI=<dosar>] node tools/dev/date-evenimente-browser.cjs
 *
 * Rezultatul (JSON) îl citește testul PHP; codul de ieșire e 0 dacă scriptul a mers până la capăt.
 */
'use strict';

const fs = require('fs');
const { chromium } = require('playwright');

const URL = process.env.CMS_DEV_URL || '';
const PRODUS = process.env.CMS_DEV_PRODUS || '';
const CALENDAR = process.env.CMS_DEV_CALENDAR || '/calendar/';
const ZI = process.env.CMS_DEV_ZI || '';
const REZULTAT = process.env.CMS_DEV_REZULTAT || '';
const CAPTURI = process.env.CMS_DEV_CAPTURI || '';

async function deschide(browser, cale, o) {
  const context = await browser.newContext(Object.assign({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: CAPTURI ? 2 : 1 }, o || {}));
  const ev = { erori: [], straine: [], cereri: [] };
  await context.route('**/*', (r) => {
    const u = r.request().url();
    if (u.startsWith(URL + '/')) {
      ev.cereri.push({ metoda: r.request().method(), cale: u.slice(URL.length), corp: r.request().postData() || '' });
      return r.continue();
    }
    ev.straine.push(u);
    return r.abort();
  });
  const page = await context.newPage();
  page.on('pageerror', (e) => ev.erori.push('pageerror: ' + String(e && e.message ? e.message : e)));
  page.on('console', (m) => {
    if (m.type() === 'error') {
      ev.erori.push('console: ' + m.text());
    }
  });
  await page.goto(URL + cale, { waitUntil: 'load', timeout: 30000 });
  await page.waitForTimeout(300);
  return { context, page, ev };
}

// Foile de stil și fișierele capturii de probă nu există pe serverul testului (404): nu sunt ale calendarului.
const eroriReale = (ev) => ev.erori.filter((e) => !e.startsWith('console: Refused to apply style from') && !e.startsWith('console: Failed to load resource'));

(async () => {
  const rez = { produs: {}, calendar: {}, capturi: [], erori: [], straine: [] };
  const browser = await chromium.launch();
  try {
    // ── Pagina produsului ──
    {
      const { context, page, ev } = await deschide(browser, PRODUS);
      const p = rez.produs;
      p.lista = await page.evaluate(() => {
        const s = document.querySelector('select[name="wcpc_selected_date"]');
        return s ? { obligatorie: s.required, optiuni: Array.from(s.options).map((o) => o.value), stil: !!document.getElementById('ax-wcpc-stil') } : null;
      });
      const adaugari = () => ev.cereri.filter((c) => c.metoda === 'POST' && c.cale === '/api/wc/cos/adauga');
      await page.click('form.cart button[name="add-to-cart"]');
      await page.waitForTimeout(700);
      p.faraDataCereri = adaugari().length;
      p.faraDataValid = await page.evaluate(() => document.querySelector('select[name="wcpc_selected_date"]').validity.valid);
      const valoare = p.lista && p.lista.optiuni.length > 1 ? p.lista.optiuni[1] : '';
      await page.selectOption('select[name="wcpc_selected_date"]', valoare);
      const raspuns = page.waitForResponse((r) => r.url().endsWith('/api/wc/cos/adauga'), { timeout: 15000 });
      await page.click('form.cart button[name="add-to-cart"]');
      p.raspuns = await (await raspuns).json();
      await page.waitForTimeout(400);
      p.trimis = adaugari().map((c) => c.corp);
      p.valoare = valoare;
      p.numar = await page.evaluate(() => (document.querySelector('.fcwc-button-count') || {}).textContent || null);
      // O dată care nu mai e bună (pusă în pagină): serverul refuză, mesajul apare în panou.
      await page.evaluate(() => {
        const s = document.querySelector('select[name="wcpc_selected_date"]');
        const o = document.createElement('option');
        o.value = '999999';
        o.textContent = 'o dată care nu există';
        s.appendChild(o);
        s.value = '999999';
      });
      const raspuns2 = page.waitForResponse((r) => r.url().endsWith('/api/wc/cos/adauga'), { timeout: 15000 });
      await page.click('form.cart button[name="add-to-cart"]');
      p.raspunsRau = await (await raspuns2).json();
      await page.waitForTimeout(300);
      p.mesajRau = await page.evaluate(() => (document.querySelector('.fcwc-error-message') || {}).textContent || null);
      p.numarDupaRau = await page.evaluate(() => (document.querySelector('.fcwc-button-count') || {}).textContent || null);
      rez.erori.push(...eroriReale(ev));
      rez.straine.push(...ev.straine);
      if (CAPTURI) {
        await page.goto(URL + PRODUS + (ZI ? '?selected_date=' + ZI : ''), { waitUntil: 'load' });
        await page.waitForTimeout(300);
        const f = await page.$('form.cart');
        if (f) {
          await f.scrollIntoViewIfNeeded();
        }
        await page.screenshot({ path: CAPTURI + '/5-produs-lista-datelor.png' });
        rez.capturi.push('5-produs-lista-datelor.png');
      }
      await context.close();
    }
    // ── Calendarul ──
    {
      const { context, page, ev } = await deschide(browser, CALENDAR);
      const c = rez.calendar;
      c.stare = await page.evaluate(() => ({
        calendare: document.querySelectorAll('.ax-cal').length,
        zile: document.querySelectorAll('.ax-cal-zi').length,
        chipuri: document.querySelectorAll('.ax-cal-chip').length,
        titlu: (document.querySelector('.ax-cal-titlu') || {}).textContent || null,
        cuEvenimente: Array.from(document.querySelectorAll('.ax-cal-zi--are')).map((z) => z.getAttribute('data-date')),
      }));
      if (CAPTURI) {
        const wrap = await page.$('.wcpc-calendar-wrap');
        if (wrap) {
          await wrap.scrollIntoViewIfNeeded();
        }
        await page.screenshot({ path: CAPTURI + '/1-calculator-luna.png', fullPage: true });
        rez.capturi.push('1-calculator-luna.png');
        const chip = page.locator('.ax-cal-zi:not(.ax-cal-zi--trecuta) .ax-cal-chip').first();
        if (await chip.count()) {
          await chip.scrollIntoViewIfNeeded();
          await chip.hover();
          await page.waitForTimeout(300);
          await page.screenshot({ path: CAPTURI + '/2-calculator-fereastra.png' });
          rez.capturi.push('2-calculator-fereastra.png');
        }
      }
      rez.erori.push(...eroriReale(ev));
      rez.straine.push(...ev.straine);
      await context.close();
    }
    if (CAPTURI) {
      const { context, page, ev } = await deschide(browser, CALENDAR, { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
      const wrap = await page.$('.wcpc-calendar-wrap');
      if (wrap) {
        await wrap.scrollIntoViewIfNeeded();
      }
      await page.screenshot({ path: CAPTURI + '/3-telefon-luna.png', fullPage: true });
      rez.capturi.push('3-telefon-luna.png');
      const zi = page.locator('.ax-cal-zi--are:not(.ax-cal-zi--trecuta) .ax-cal-zi-buton').first();
      if (await zi.count()) {
        await zi.scrollIntoViewIfNeeded();
        await zi.tap();
        await page.waitForTimeout(300);
        await page.screenshot({ path: CAPTURI + '/4-telefon-lista-zilei.png' });
        rez.capturi.push('4-telefon-lista-zilei.png');
      }
      rez.erori.push(...eroriReale(ev));
      rez.straine.push(...ev.straine);
      await context.close();
    }
  } catch (e) {
    rez.erori.push('script: ' + (e && e.stack ? e.stack : String(e)));
  } finally {
    await browser.close();
  }
  if (REZULTAT) {
    fs.writeFileSync(REZULTAT, JSON.stringify(rez));
  } else {
    console.log(JSON.stringify(rez, null, 1));
  }
})();
