// Pluginul cadouri_checkout în Chromium (tools/dev/test-cadouri.php, partea F), pe desktop (1366 px) și pe telefon (390 px), cu
// datele demo și cadourile inventate ale testului: coșul cu cuponul în „Sumar comandă”, un cadou deblocat și două blocate (gri, cu
// lacăt, „Mai adaugă X lei”), clicul pe un card care alege cadoul fără reîncărcarea paginii, pe telefon cadourile înaintea
// sumarului, cu ținte mari de atingere, fără derulare laterală; checkout-ul cu alegerea compactă; ca administrator, editorul unui
// cadou și comanda cu cadou din Admin → Comenzi. Capturile la deviceScaleFactor 2.
// Variabile: CMS_DEV_URL, CMS_DEV_PRODUS_COS (id), CMS_DEV_CADOU (id deblocat), CMS_DEV_CADOU_BLOCAT (id), CMS_DEV_CADOU_EDITOR (id),
// CMS_DEV_COMANDA (numărul comenzii cu cadou), CMS_DEV_ADMIN_EMAIL, CMS_DEV_PAROLA, CMS_DEV_CAPTURI. Scrie pe stdout un JSON.
'use strict';

const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const baza = process.env.CMS_DEV_URL || 'http://127.0.0.1:8701';
const produsCos = Number(process.env.CMS_DEV_PRODUS_COS || 0);
const cadou = Number(process.env.CMS_DEV_CADOU || 0);
const cadouBlocat = Number(process.env.CMS_DEV_CADOU_BLOCAT || 0);
const cadouEditor = Number(process.env.CMS_DEV_CADOU_EDITOR || 0);
const comanda = process.env.CMS_DEV_COMANDA || '';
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

// Fereastra de bun venit și bannerul de cookie-uri ale site-ului demo, ca să nu acopere capturile.
async function inchideFerestre(pagina) {
  for (const text of ['Am înțeles', 'Accept toate']) {
    const buton = pagina.getByRole('button', { name: text });
    if (await buton.count()) {
      await buton.first().click().catch(() => {});
    }
  }
  await pagina.waitForTimeout(250);
}

const faraDerulareLaterala = (pagina) => pagina.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

async function cos(browser, latime, eticheta) {
  const c = await context(browser, latime);
  const pagina = await c.newPage();
  const erori = [];
  pagina.on('pageerror', (e) => erori.push(String(e)));
  await pagina.goto(baza + '/', { waitUntil: 'load' });
  await pagina.request.post(baza + '/cos/adauga/' + produsCos, { form: { quantity: '2' } });
  await pagina.goto(baza + '/cos', { waitUntil: 'load' });
  await inchideFerestre(pagina);

  const sumar = pagina.locator('.bv-cart-v2__aside');
  nota(eticheta + ': cuponul e în „Sumar comandă”', await sumar.locator('#cupon-sumar input[name="coupon_code"]').isVisible()
    && (await pagina.locator('.bv-cart-v2__main form[action="/cos/cupon"]').count()) === 0);
  const deblocat = pagina.locator('button.cadouri__card[data-cadou="' + cadou + '"]');
  const blocat = pagina.locator('.cadouri__card.is-blocat[data-cadou="' + cadouBlocat + '"]');
  nota(eticheta + ': cardul deblocat e un buton vizibil', await deblocat.isVisible());
  nota(eticheta + ': cardul blocat: lacătul peste el, gri, „Mai adaugă …”', await blocat.locator('.cadouri__lacat').isVisible()
    && (await blocat.innerText()).includes('Mai adaugă')
    && (await blocat.locator('.cadouri__poza img').evaluate((img) => getComputedStyle(img).filter)).includes('grayscale'));
  const cutieCard = await deblocat.boundingBox();
  nota(eticheta + ': ținta de atingere a cardului ≥ 44 px', cutieCard !== null && cutieCard.height >= 44 && cutieCard.width >= 44, JSON.stringify(cutieCard));
  const cutieCadouri = await pagina.locator('#cadouri').boundingBox();
  const cutieSumar = await sumar.boundingBox();
  if (latime < 500) {
    nota(eticheta + ': pe telefon cadourile stau înaintea sumarului', cutieCadouri !== null && cutieSumar !== null && cutieCadouri.y + cutieCadouri.height <= cutieSumar.y + 1,
      JSON.stringify([cutieCadouri, cutieSumar]));
  } else {
    nota(eticheta + ': pe desktop cadourile în stânga, sumarul în dreapta', cutieCadouri !== null && cutieSumar !== null && cutieCadouri.x < cutieSumar.x,
      JSON.stringify([cutieCadouri, cutieSumar]));
  }
  nota(eticheta + ': fără derulare laterală', await faraDerulareLaterala(pagina));
  if (capturi) {
    await pagina.screenshot({ path: path.join(capturi, 'cos-' + (latime < 500 ? 'telefon' : 'desktop') + '.png'), fullPage: true });
  }

  // Clicul alege cadoul fără reîncărcare (aceeași pagină, blocul refăcut).
  const marcaj = await pagina.evaluate(() => { window.__faraReincarcare = 1; return 1; });
  await deblocat.click();
  await pagina.waitForSelector('button.cadouri__card.is-ales[data-cadou="' + cadou + '"]', { timeout: 5000 }).catch(() => null);
  const ales = pagina.locator('button.cadouri__card.is-ales[data-cadou="' + cadou + '"]');
  nota(eticheta + ': clicul alege cadoul („✓ Ales”), fără reîncărcarea paginii', marcaj === 1 && await ales.isVisible()
    && await pagina.evaluate(() => window.__faraReincarcare === 1) && (await ales.innerText()).includes('Ales'));
  nota(eticheta + ': „Renunț la cadou” apare', await pagina.locator('[data-cadouri-renunta]').isVisible());
  if (capturi && latime >= 500) {
    await pagina.locator('#cadouri').screenshot({ path: path.join(capturi, 'cos-cadou-ales.png') });
  }
  // Cardul blocat nu se poate alege (nu e buton).
  nota(eticheta + ': cardul blocat nu e buton', (await pagina.locator('button.cadouri__card[data-cadou="' + cadouBlocat + '"]').count()) === 0);

  await pagina.goto(baza + '/checkout', { waitUntil: 'load' });
  await inchideFerestre(pagina);
  const compact = pagina.locator('.cadouri--checkout');
  nota(eticheta + ': checkout: alegerea compactă în rezumat, cu cadoul ales', await compact.isVisible()
    && await compact.locator('button.cadouri__card.is-ales[data-cadou="' + cadou + '"]').isVisible());
  // Ce scrie clientul în formular rămâne după ce renunță la cadou (alegerea nu reîncarcă pagina).
  const camp = pagina.locator('input[name="billing_first_name"]');
  if (await camp.count()) {
    await camp.fill('Scris înainte');
  }
  await compact.locator('[data-cadouri-renunta]').click();
  await pagina.waitForFunction(() => !document.querySelector('.cadouri--checkout .cadouri__card.is-ales'), null, { timeout: 5000 }).catch(() => null);
  nota(eticheta + ': checkout: renunțarea fără reîncărcare, numele scris în formular rămâne', (await compact.count()) === 0
    ? false : (await pagina.locator('.cadouri--checkout .cadouri__card.is-ales').count()) === 0
      && (!(await camp.count()) || (await camp.inputValue()) === 'Scris înainte'));
  await pagina.locator('.cadouri--checkout button.cadouri__card[data-cadou="' + cadou + '"]').click();
  await pagina.waitForSelector('.cadouri--checkout .cadouri__card.is-ales', { timeout: 5000 }).catch(() => null);
  nota(eticheta + ': checkout fără derulare laterală', await faraDerulareLaterala(pagina));
  if (capturi) {
    const tinta = latime < 500 ? pagina : pagina.locator('.bv-checkout-v3__summary');
    await tinta.screenshot({ path: path.join(capturi, 'checkout-' + (latime < 500 ? 'telefon' : 'desktop') + '.png'), fullPage: latime < 500 });
  }
  nota(eticheta + ': nicio eroare JavaScript', erori.length === 0, erori.join(' | '));
  await c.close();
}

async function admin(browser, latime, eticheta) {
  const c = await context(browser, latime);
  const pagina = await c.newPage();
  const erori = [];
  pagina.on('pageerror', (e) => erori.push(String(e)));
  await pagina.goto(baza + '/admin/login', { waitUntil: 'load' });
  await pagina.fill('input[name="email"]', process.env.CMS_DEV_ADMIN_EMAIL || 'admin@exemplu.ro');
  await pagina.fill('input[name="password"]', process.env.CMS_DEV_PAROLA || '');
  await Promise.all([pagina.waitForNavigation({ waitUntil: 'load' }), pagina.locator('button[type="submit"]').first().click()]);

  await pagina.goto(baza + '/admin/cadouri/' + cadouEditor, { waitUntil: 'load' });
  nota(eticheta + ': editorul cadoului: numele, pragul, conținutul, previzualizarea', await pagina.locator('#cadou-nume').isVisible()
    && await pagina.locator('#cadou-prag').isVisible() && (await pagina.locator('[data-cadou-rand]:visible').count()) >= 2
    && await pagina.locator('[data-cadou-previzualizare] .cadouri__card').first().isVisible());
  // Regresia din 2 dec: previzualizarea (blocul cadourilor) stă în formularul editorului; un <form> al ei închidea formularul
  // editorului și „Salvează cadoul” rămânea afară, deci nu trimitea nimic. Butonul e al formularului, iar salvarea merge.
  // (getAttribute: `form.id` e câmpul ascuns „id” al formularului, nu atributul.)
  const salveaza = pagina.locator('#cadou-formular button[type="submit"]', { hasText: 'Salvează cadoul' });
  nota(eticheta + ': „Salvează cadoul” e în formularul editorului, cu previzualizarea deasupra lui',
    (await salveaza.count()) === 1 && (await salveaza.evaluate((b) => b.form && b.form.getAttribute('id'))) === 'cadou-formular'
    && (await pagina.locator('#cadou-formular [data-cadou-previzualizare] form').count()) === 0,
    JSON.stringify([await salveaza.count(), await salveaza.first().evaluate((b) => b.form && b.form.getAttribute('id')).catch(String),
      await pagina.locator('#cadou-formular [data-cadou-previzualizare] form').count()]));
  await pagina.locator('#cadou-descriere').fill('Salvat din browser ' + latime);
  await Promise.all([pagina.waitForNavigation({ waitUntil: 'load' }), salveaza.click()]);
  nota(eticheta + ': salvarea unui cadou existent din browser: „Cadoul a fost salvat.” și descrierea nouă',
    new URL(pagina.url()).pathname === '/admin/cadouri/' + cadouEditor
    && (await pagina.locator('#ax-mesaj-succes').innerText().catch(() => '')).includes('Cadoul a fost salvat.')
    && (await pagina.locator('#cadou-descriere').inputValue()) === 'Salvat din browser ' + latime, pagina.url());
  // „Adaugă un rând” arată un rând nou; felul „Cod ERP” arată câmpurile lui.
  const inainte = await pagina.locator('[data-cadou-rand]:visible').count();
  await pagina.locator('[data-cadou-adauga]').click();
  const rand = pagina.locator('[data-cadou-rand]:visible').nth(inainte);
  await rand.locator('[data-cadou-tip]').selectOption('erp');
  nota(eticheta + ': „Adaugă un rând” și felul „Cod ERP” (câmpurile codului vizibile)', (await pagina.locator('[data-cadou-rand]:visible').count()) === inainte + 1
    && await rand.locator('input[name="continut_cod[]"]').isVisible());
  nota(eticheta + ': editorul fără derulare laterală', await faraDerulareLaterala(pagina));
  if (capturi) {
    // Pe desktop, doar formularul: o captură a întregii pagini repetă meniul lateral fix pe toată înălțimea.
    if (latime < 500) {
      await pagina.screenshot({ path: path.join(capturi, 'admin-editor-telefon.png'), fullPage: true });
    } else {
      // Fereastra cât formularul: fără derulare, bara de sus (lipicioasă) nu se suprapune peste el.
      const inaltime = await pagina.evaluate(() => Math.ceil(document.documentElement.scrollHeight));
      await pagina.setViewportSize({ width: latime, height: Math.min(6000, inaltime) });
      await pagina.locator('#cadou-formular').screenshot({ path: path.join(capturi, 'admin-editor-desktop.png') });
      await pagina.setViewportSize({ width: latime, height: 900 });
    }
  }
  await pagina.goto(baza + '/admin/cadouri', { waitUntil: 'load' });
  nota(eticheta + ': lista cu previzualizarea cardurilor', await pagina.locator('[data-cadouri-previzualizare] .cadouri__card').first().isVisible());
  if (capturi && latime >= 500) {
    await pagina.screenshot({ path: path.join(capturi, 'admin-lista.png'), fullPage: true });
  }

  if (comanda) {
    await pagina.goto(baza + '/admin/orders', { waitUntil: 'load' });
    await pagina.locator('button.view-order-btn[aria-label="Detalii comanda ' + comanda + '"]:visible').first().click({ timeout: 10000 });
    await pagina.waitForSelector('[data-cadou-comanda]', { timeout: 8000 }).catch(() => null);
    const caseta = pagina.locator('[data-cadou-comanda]').first();
    nota(eticheta + ': Admin → Comenzi: caseta cadoului și linia „(Cadou)” în fereastra comenzii', await caseta.isVisible()
      && (await pagina.locator('text=(Cadou)').count()) > 0);
    if (capturi && latime >= 500) {
      await pagina.screenshot({ path: path.join(capturi, 'admin-comanda.png'), fullPage: false });
    }
  }
  nota(eticheta + ': nicio eroare JavaScript în admin', erori.length === 0, erori.join(' | '));
  await c.close();
}

(async () => {
  if (capturi) {
    fs.mkdirSync(capturi, { recursive: true });
  }
  const browser = await chromium.launch();
  try {
    await cos(browser, 1366, 'coș 1366');
    await cos(browser, 390, 'coș 390');
    await admin(browser, 1366, 'admin 1366');
    await admin(browser, 390, 'admin 390');
  } catch (e) {
    nota('browserul a mers până la capăt', false, String(e && e.stack || e));
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(rezultate) + '\n');
})();
