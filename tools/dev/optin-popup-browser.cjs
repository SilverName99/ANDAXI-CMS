// Popup-ul de abonare (public/assets/{css,js}/optin-popup.*) în Chromium (tools/dev/test-newsletter.php, partea P, 4 dec 2026),
// pe prima pagină, cu un antet de test care are popup-ul (ca antetul Biovitality) și formularul opt-in al testului. După
// „Mă abonez” reușit popup-ul rămâne deschis cu mesajul serverului (chenarul verde), formularul și „Nu acum” pleacă, apare
// „Închide” (cu focusul); nicio închidere automată (încă deschis după 5 s); se închide din „Închide”, „×”, Esc sau clic pe fundal
// și rămâne amânat 365 de zile. Înainte de abonare: o eroare lasă formularul (fără „Închide”), fundalul și Esc nu închid.
// Variabile: CMS_DEV_URL, CMS_DEV_COOKIE / CMS_DEV_COOKIE_VAL (acordul de cookie-uri, ca bannerul să nu acopere), CMS_DEV_CAPTURI
// (dosarul capturilor, opțional). Scrie pe stdout un JSON cu rezultatele.
'use strict';

const path = require('path');
const { chromium } = require('playwright');

const baza = process.env.CMS_DEV_URL || 'http://127.0.0.1:8701';
const capturi = process.env.CMS_DEV_CAPTURI || '';
const rezultate = [];
const nota = (eticheta, ok, detalii) => rezultate.push({ eticheta, ok: !!ok, detalii: detalii || '' });
const ZI = 86400000;

async function context(browser, latime) {
  const ctx = await browser.newContext({ viewport: { width: latime, height: latime < 500 ? 844 : 900 }, deviceScaleFactor: 1 });
  if (process.env.CMS_DEV_COOKIE) {
    await ctx.addCookies([{ name: process.env.CMS_DEV_COOKIE, value: process.env.CMS_DEV_COOKIE_VAL || '', url: baza }]);
  }
  const pagina = await ctx.newPage();
  const erori = [];
  pagina.on('pageerror', (e) => erori.push(String(e)));
  await pagina.goto(baza + '/', { waitUntil: 'load' });
  // Popup-ul apare singur după 5 s.
  await pagina.waitForSelector('#bv-optin:not([hidden])', { timeout: 12000 });
  await pagina.waitForTimeout(400);
  return { ctx, pagina, erori };
}

async function stare(pagina) {
  return pagina.evaluate(() => {
    const p = document.getElementById('bv-optin');
    const form = document.getElementById('bv-optin-form');
    const msg = document.getElementById('bv-optin-msg');
    const gata = p.querySelector('.bv-optin__done');
    const later = p.querySelector('.bv-optin__later');
    // Ce se vede cu adevărat (nu doar atributul hidden, pe care un `display` din CSS îl poate acoperi).
    const vizibil = (el) => !!el && el.getClientRects().length > 0 && el.getBoundingClientRect().height > 0;
    const st = msg ? getComputedStyle(msg) : null;
    return {
      deschis: vizibil(p),
      corpBlocat: document.body.classList.contains('bv-optin-open'),
      form: vizibil(form),
      later: vizibil(later),
      gata: vizibil(gata),
      gataText: gata ? gata.textContent.trim() : '',
      focusGata: !!gata && document.activeElement === gata,
      descris: gata ? gata.getAttribute('aria-describedby') : '',
      msgVizibil: vizibil(msg),
      msgClasa: msg ? msg.className : '',
      msgText: msg ? msg.textContent.trim() : '',
      msgLive: msg ? msg.getAttribute('aria-live') : '',
      msgFundal: st ? st.backgroundColor : '',
      buton: (form.querySelector('.bv-optin__submit') || {}).textContent || '',
      butonOprit: !!(form.querySelector('.bv-optin__submit') || {}).disabled,
      amanat: (() => { try { return parseInt(localStorage.getItem('bv_optin_pana_la') || '0', 10); } catch (e) { return -1; } })(),
      acum: Date.now(),
    };
  });
}

const zileAmanare = (s) => Math.round((s.amanat - s.acum) / ZI);

async function aboneaza(pagina, email) {
  await pagina.fill('#bv-optin-email', email);
  await pagina.click('.bv-optin__submit');
  await pagina.waitForSelector('#bv-optin-msg.is-ok, #bv-optin-msg.is-err', { timeout: 15000 });
  await pagina.waitForTimeout(150);
}

async function captura(pagina, nume) {
  if (!capturi) return;
  await pagina.screenshot({ path: path.join(capturi, nume) });
}

(async () => {
  const browser = await chromium.launch();
  try {
    // P1–P4 (1280 px): eroarea, apoi abonarea; mesajul rămâne > 5 s; „Închide”.
    {
      const { ctx, pagina, erori } = await context(browser, 1280);
      // O adresă respinsă de server (câmpul trecut pe text, ca browserul să n-o oprească el).
      await pagina.evaluate(() => { document.getElementById('bv-optin-email').type = 'text'; });
      await aboneaza(pagina, 'nu-e-adresa');
      const err = await stare(pagina);
      nota('P1 eroarea serverului: mesajul roșu, formularul rămâne, butonul „Mă abonez” din nou activ, fără „Închide”; popup-ul deschis',
        err.deschis && err.form && err.msgClasa.includes('is-err') && err.msgText.includes('invalid') && !err.gata && err.later
          && err.buton.trim() === 'Mă abonez' && !err.butonOprit && err.msgLive === 'polite', JSON.stringify(err));
      await pagina.evaluate(() => { document.getElementById('bv-optin-email').type = 'email'; });
      await aboneaza(pagina, 'popup-test1@exemplu.ro');
      const ok = await stare(pagina);
      await captura(pagina, 'popup-abonat-1280.png');
      nota('P2 după „Mă abonez”: mesajul serverului (dubla confirmare) în chenarul verde, aria-live, formularul și „Nu acum” ascunse, '
        + '„Închide” vizibil, cu focusul și descris de mesaj; amânat 365 de zile',
        ok.deschis && ok.corpBlocat && !ok.form && !ok.later && ok.gata && ok.gataText === 'Închide' && ok.focusGata
          && ok.descris === 'bv-optin-msg' && ok.msgVizibil && ok.msgClasa.includes('is-ok') && ok.msgText.startsWith('Aproape gata!')
          && ok.msgLive === 'polite' && ok.msgFundal !== 'rgba(0, 0, 0, 0)' && zileAmanare(ok) === 365, JSON.stringify(ok));
      await pagina.waitForTimeout(5500);
      const dupa = await stare(pagina);
      nota('P3 nicio închidere automată: după 5,5 s popup-ul e tot deschis, cu mesajul și „Închide”',
        dupa.deschis && dupa.msgVizibil && dupa.gata && dupa.msgText === ok.msgText, JSON.stringify(dupa));
      await pagina.click('.bv-optin__done');
      await pagina.waitForTimeout(150);
      const inchis = await stare(pagina);
      nota('P4 „Închide” închide popup-ul (și deblochează pagina), amânarea rămâne de 365 de zile (nu o zi)',
        !inchis.deschis && !inchis.corpBlocat && zileAmanare(inchis) === 365, JSON.stringify(inchis));
      await pagina.reload({ waitUntil: 'load' });
      await pagina.waitForTimeout(6500);
      const reincarcat = await stare(pagina);
      nota('P5 pagina reîncărcată: popup-ul nu mai apare (amânat după abonare)', !reincarcat.deschis, JSON.stringify(reincarcat));
      nota('P6 nicio eroare JavaScript (1280 px)', erori.length === 0, erori.join(' | '));
      await ctx.close();
    }
    // P7–P8 (390 px): înainte de abonare fundalul și Esc nu închid; după, Esc închide.
    {
      const { ctx, pagina, erori } = await context(browser, 390);
      await pagina.mouse.click(10, 10);
      await pagina.keyboard.press('Escape');
      await pagina.waitForTimeout(400);
      const inainte = await stare(pagina);
      nota('P7 înainte de abonare (390 px): clicul pe fundal și Esc nu închid popup-ul (ca până acum)',
        inainte.deschis && inainte.form, JSON.stringify(inainte));
      await aboneaza(pagina, 'popup-test2@exemplu.ro');
      const ok = await stare(pagina);
      const incape = await pagina.evaluate(() => {
        const d = document.querySelector('.bv-optin__dialog').getBoundingClientRect();
        const b = document.querySelector('.bv-optin__done').getBoundingClientRect();
        return d.left >= 0 && d.right <= window.innerWidth && b.top >= 0 && b.bottom <= window.innerHeight;
      });
      await captura(pagina, 'popup-abonat-390.png');
      await pagina.waitForTimeout(5200);
      const tot = await stare(pagina);
      await pagina.keyboard.press('Escape');
      await pagina.waitForTimeout(150);
      const inchis = await stare(pagina);
      nota('P8 după abonare (390 px): mesajul și „Închide” încap în ecran, tot deschis după 5 s; Esc închide, amânat 365 de zile',
        ok.deschis && ok.gata && ok.focusGata && tot.deschis && tot.gata && !inchis.deschis && zileAmanare(inchis) === 365
          && erori.length === 0 && incape,
        JSON.stringify({ incape, erori, inchis: { deschis: inchis.deschis, zile: zileAmanare(inchis) }, tot: { deschis: tot.deschis, gata: tot.gata },
          ok: { deschis: ok.deschis, gata: ok.gata, focus: ok.focusGata } }));
      await ctx.close();
    }
    // P9 (1280 px): după abonare clicul pe fundal închide; P10: „×” închide.
    for (const [eticheta, actiune, email] of [
      ['P9 după abonare, clicul pe fundal închide popup-ul (amânat 365 de zile)', async (p) => p.mouse.click(10, 10), 'popup-test3@exemplu.ro'],
      ['P10 după abonare, „×” închide popup-ul (amânat 365 de zile, nu o zi)', async (p) => p.click('.bv-optin__x'), 'popup-test4@exemplu.ro'],
    ]) {
      const { ctx, pagina, erori } = await context(browser, 1280);
      await aboneaza(pagina, email);
      const ok = await stare(pagina);
      await actiune(pagina);
      await pagina.waitForTimeout(150);
      const inchis = await stare(pagina);
      nota(eticheta, ok.deschis && ok.gata && !inchis.deschis && !inchis.corpBlocat && zileAmanare(inchis) === 365 && erori.length === 0,
        JSON.stringify({ ok, inchis, erori }));
      await ctx.close();
    }
  } catch (e) {
    nota('Chromium: popup-ul de abonare', false, String(e && e.stack || e));
  } finally {
    await browser.close();
  }
  console.log(JSON.stringify(rezultate));
})();
