// „FANbox doar cu plata online cu cardul” în Chromium (tools/dev/test-fanbox-card.php, partea F), pe desktop (1366 px) și pe telefon
// (390 px), cu datele demo, EuPlătesc și OP pornite și ridicarea de la sediu oferită. Setarea pornită (CMS_DEV_MOD=pornit): nota din
// eticheta FANbox; rambursul și ordinul de plată libere până la bifa FANbox; bifat FANbox, amândouă gri, cu „Nu se poate cu livrarea la
// FANbox”, rambursul ales trece pe card („Către plată”), iar un clic pe ele nu le mai alege; debifat, libere din nou; ridicarea de la
// sediu debifează FANbox și le eliberează („Plată la ridicare”). Setarea oprită (CMS_DEV_MOD=oprit): bifa FANbox nu blochează nimic,
// ca înainte. Captura metodelor de plată la deviceScaleFactor 2.
// Variabile: CMS_DEV_URL, CMS_DEV_PRODUS_COS (id), CMS_DEV_MOD (pornit|oprit), CMS_DEV_CAPTURI. Scrie pe stdout un JSON.
'use strict';

const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const baza = process.env.CMS_DEV_URL || 'http://127.0.0.1:8701';
const produsCos = Number(process.env.CMS_DEV_PRODUS_COS || 0);
const mod = process.env.CMS_DEV_MOD === 'oprit' ? 'oprit' : 'pornit';
const capturi = process.env.CMS_DEV_CAPTURI || '';
const rezultate = [];
const nota = (eticheta, ok, detalii) => rezultate.push({ eticheta, ok: !!ok, detalii: detalii || '' });

async function blocheazaExterne(context) {
  await context.route('**/*', (ruta) => {
    const adresa = ruta.request().url();
    return adresa.startsWith(baza) || adresa.startsWith('data:') ? ruta.continue() : ruta.abort();
  });
}

async function context(browser, latime) {
  const c = await browser.newContext({ viewport: { width: latime, height: latime < 500 ? 844 : 900 }, isMobile: latime < 500,
    hasTouch: latime < 500, deviceScaleFactor: 2, userAgent: latime < 500
      ? 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Mobile Safari/537.36'
      : 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36' });
  await blocheazaExterne(c);
  return c;
}

// Fereastra de bun venit și bannerul de cookie-uri ale site-ului demo, ca să nu acopere clicurile.
async function inchideFerestre(pagina) {
  for (const text of ['Am înțeles', 'Accept toate']) {
    const buton = pagina.getByRole('button', { name: text });
    if (await buton.count()) {
      await buton.first().click().catch(() => {});
    }
  }
  await pagina.waitForTimeout(250);
}

async function checkout(browser, latime, nume) {
  const c = await context(browser, latime);
  const pagina = await c.newPage();
  const erori = [];
  pagina.on('pageerror', (e) => erori.push(String(e)));
  await pagina.goto(baza + '/', { waitUntil: 'load' });
  await pagina.request.post(baza + '/cos/adauga/' + produsCos, { form: { quantity: '1' } });
  await pagina.goto(baza + '/checkout', { waitUntil: 'load' });
  await inchideFerestre(pagina);

  const fanbox = pagina.locator('[data-fanbox-toggle]');
  const ridicare = pagina.locator('[data-ridicare-toggle]');
  const radio = (metoda) => pagina.locator('input[name="payment_method"][value="' + metoda + '"]');
  const eticheta = (metoda) => pagina.locator('label.bv-checkout-v3__method', { has: radio(metoda) });
  const motiv = (metoda) => eticheta(metoda).locator('[data-fanbox-motiv]');
  const aleasa = () => pagina.evaluate(() => {
    const ales = document.querySelector('input[name="payment_method"]:checked');
    return ales ? ales.value : '';
  });
  const stare = async () => ({
    fanbox: await fanbox.isChecked(), ramburs: await radio('cod').isDisabled(), op: await radio('bank_transfer').isDisabled(),
    aleasa: await aleasa(), buton: (await pagina.locator('[data-checkout-submit]').innerText()).trim(),
    rambursSub: (await pagina.locator('[data-ramburs-sub]').innerText()).trim(),
  });
  // Elementul la un sfert din înălțimea ferestrei, nu la mijloc: acolo, pe marginea din stânga, stă mânerul sertarului „Oferte BBD”
  // al site-ului demo (620 px înălțime și 54 px lățime la 1366 px), care ar prinde clicul.
  const laVedere = (locator) => locator.evaluate((el) => window.scrollBy(0, el.getBoundingClientRect().top - window.innerHeight * 0.25));
  // O bifă (FANbox, ridicarea) se pune cu un clic pe textul etichetei, ca un client: căsuța stă, la 1366 px, sub mâner.
  const bifeaza = async (caseta, pusa) => {
    if ((await caseta.isChecked()) === pusa) {
      return;
    }
    const text = pagina.locator('label.bv-checkout-v3__checkbox', { has: caseta }).locator(':scope > span');
    await laVedere(text);
    await text.click();
    if ((await caseta.isChecked()) !== pusa) {
      throw new Error('bifa nu s-a schimbat la clicul pe eticheta ei');
    }
  };
  // Un clic pe eticheta unei metode (radio-ul e ascuns sub ea); `force` și pe cele blocate, ca un client care apasă pe ele.
  const alege = async (metoda) => {
    await laVedere(eticheta(metoda));
    await eticheta(metoda).click({ force: true, timeout: 5000 });
  };

  if (mod === 'pornit') {
    nota(nume + ': eticheta FANbox are nota „(doar cu plata online cu cardul)”',
      (await pagina.locator('[data-fanbox-doar-card]').innerText()).trim() === '(doar cu plata online cu cardul)'
      && await pagina.locator('[data-fanbox-doar-card]').isVisible());
    await alege('cod');
    let s = await stare();
    nota(nume + ': FANbox nebifat: rambursul și OP-ul libere, rambursul se poate alege, motivul ascuns', !s.fanbox && !s.ramburs && !s.op
      && s.aleasa === 'cod' && !(await motiv('cod').isVisible()) && !(await motiv('bank_transfer').isVisible()), JSON.stringify(s));
    await bifeaza(fanbox, true);
    s = await stare();
    nota(nume + ': FANbox bifat: rambursul și OP-ul blocate, plata trecută pe card („Către plată”), „Plata la ridicarea din FANbox”',
      s.fanbox && s.ramburs && s.op && s.aleasa === 'euplatesc' && s.buton === 'Către plată' && s.rambursSub === 'Plata la ridicarea din FANbox',
      JSON.stringify(s));
    const motivRamburs = await motiv('cod').isVisible() ? (await motiv('cod').innerText()).trim() : '';
    const motivOp = await motiv('bank_transfer').isVisible() ? (await motiv('bank_transfer').innerText()).trim() : '';
    nota(nume + ': motivul vizibil sub amândouă: „Nu se poate cu livrarea la FANbox”',
      motivRamburs === 'Nu se poate cu livrarea la FANbox' && motivOp === 'Nu se poate cu livrarea la FANbox', motivRamburs + ' | ' + motivOp);
    await pagina.waitForTimeout(400); // tranziția fundalului (0,18 s)
    const aspect = await eticheta('cod').locator('.bv-checkout-v3__method-label').evaluate((el) => {
      const st = getComputedStyle(el);
      return { cursor: st.cursor, fundal: st.backgroundColor, titlu: getComputedStyle(el.querySelector('strong')).color };
    });
    nota(nume + ': rambursul arată blocat (gri, cursorul „not-allowed”)', aspect.cursor === 'not-allowed'
      && aspect.fundal === 'rgb(243, 245, 244)' && aspect.titlu === 'rgb(154, 168, 160)', JSON.stringify(aspect));
    await alege('cod');
    await alege('bank_transfer');
    s = await stare();
    nota(nume + ': un clic pe ramburs sau OP nu le alege', s.aleasa === 'euplatesc', JSON.stringify(s));
    if (capturi) {
      const dispozitiv = latime < 500 ? 'telefon' : 'desktop';
      await pagina.locator('[data-fanbox-block]').screenshot({ path: path.join(capturi, 'fanbox-' + dispozitiv + '.png') });
      await pagina.locator('.bv-checkout-v3__payment').screenshot({ path: path.join(capturi, 'plata-blocata-' + dispozitiv + '.png') });
    }
    await bifeaza(fanbox, false);
    s = await stare();
    nota(nume + ': FANbox debifat: rambursul și OP-ul libere din nou, motivul ascuns, „Plata la livrare”', !s.fanbox && !s.ramburs && !s.op
      && !(await motiv('cod').isVisible()) && !(await motiv('bank_transfer').isVisible()) && s.rambursSub === 'Plata la livrare', JSON.stringify(s));
    await alege('cod');
    s = await stare();
    nota(nume + ': după debifare, rambursul se poate alege din nou („Plasează comanda”)', s.aleasa === 'cod' && s.buton === 'Plasează comanda',
      JSON.stringify(s));
    if (await ridicare.count()) {
      await bifeaza(fanbox, true);
      await bifeaza(ridicare, true);
      s = await stare();
      const titlu = (await pagina.locator('[data-ramburs-titlu]').innerText()).trim();
      nota(nume + ': ridicarea de la sediu debifează FANbox și eliberează rambursul și OP-ul („Plată la ridicare”)', !s.fanbox && !s.ramburs && !s.op
        && titlu === 'Plată la ridicare' && !(await motiv('cod').isVisible()), JSON.stringify(s) + ' ' + titlu);
      await bifeaza(ridicare, false);
      await bifeaza(fanbox, true);
      s = await stare();
      nota(nume + ': înapoi pe FANbox (fără ridicare): din nou blocate, „Ramburs”', s.fanbox && s.ramburs && s.op
        && (await pagina.locator('[data-ramburs-titlu]').innerText()).trim() === 'Ramburs', JSON.stringify(s));
    } else {
      nota(nume + ': ridicarea de la sediu e în checkout (pentru interacțiunea cu FANbox)', false, 'lipsește [data-ridicare-toggle]');
    }
  } else {
    nota(nume + ': nimic din setare în pagină (nota, motivul, marcajul plăților)', (await pagina.locator('[data-fanbox-doar-card]').count()) === 0
      && (await pagina.locator('[data-fanbox-motiv]').count()) === 0 && (await pagina.locator('[data-fanbox-fara-card]').count()) === 0);
    await alege('cod');
    await bifeaza(fanbox, true);
    const s = await stare();
    nota(nume + ': FANbox bifat nu blochează nimic: rambursul rămâne ales, OP-ul liber, „Plata la ridicarea din FANbox”', s.fanbox && !s.ramburs && !s.op
      && s.aleasa === 'cod' && s.rambursSub === 'Plata la ridicarea din FANbox', JSON.stringify(s));
    await alege('bank_transfer');
    nota(nume + ': cu FANbox bifat, OP-ul se poate alege', (await aleasa()) === 'bank_transfer');
  }
  nota(nume + ': fără derulare laterală', await pagina.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1));
  nota(nume + ': nicio eroare JavaScript', erori.length === 0, erori.join(' | '));
  await c.close();
}

(async () => {
  if (capturi) {
    fs.mkdirSync(capturi, { recursive: true });
  }
  const browser = await chromium.launch();
  try {
    await checkout(browser, 1366, 'checkout 1366');
    await checkout(browser, 390, 'checkout 390');
  } catch (e) {
    nota('browserul a mers până la capăt', false, String(e && e.stack || e));
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(rezultate) + '\n');
})();
