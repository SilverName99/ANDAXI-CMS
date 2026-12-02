// Pluginul cadouri_checkout în Chromium (tools/dev/test-cadouri.php, partea F), pe desktop (1366 px) și pe telefon (390 px), cu
// datele demo și cadourile inventate ale testului: coșul cu cuponul în „Sumar comandă”, un cadou deblocat și două blocate (gri, cu
// lacăt, „Mai adaugă X lei”), clicul pe un card care alege cadoul fără reîncărcarea paginii, pe telefon cadourile înaintea
// sumarului, cu ținte mari de atingere, fără derulare laterală; cadoul cu mărimi (fereastra mărimilor: modală, Esc, „Confirmă”);
// checkout-ul compact (cadoul ales cu „Modifică”, fereastra în doi pași: cadoul, apoi mărimea; „Renunț la cadou”, „Alege cadoul”,
// clicul pe fundal; ce s-a scris în formular rămâne); ca administrator, editorul unui cadou (și salvarea lui) și comanda cu cadou din
// Admin → Comenzi. Capturile la deviceScaleFactor 2.
// Variabile: CMS_DEV_URL, CMS_DEV_PRODUS_COS (id), CMS_DEV_CADOU (id deblocat), CMS_DEV_CADOU_BLOCAT (id), CMS_DEV_CADOU_EDITOR (id),
// CMS_DEV_CADOU_MARIMI (id-ul unui cadou deblocat cu mărimile 23-26 și 27-30; opțional),
// CMS_DEV_COMANDA (numărul comenzii cu cadou), CMS_DEV_ADMIN_EMAIL, CMS_DEV_PAROLA, CMS_DEV_CAPTURI. Scrie pe stdout un JSON.
'use strict';

const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const baza = process.env.CMS_DEV_URL || 'http://127.0.0.1:8701';
const produsCos = Number(process.env.CMS_DEV_PRODUS_COS || 0);
const cadou = Number(process.env.CMS_DEV_CADOU || 0);
const cadouBlocat = Number(process.env.CMS_DEV_CADOU_BLOCAT || 0);
const cadouMarimi = Number(process.env.CMS_DEV_CADOU_MARIMI || 0);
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
  const dispozitiv = latime < 500 ? 'telefon' : 'desktop';

  // Cadoul cu mărimi: cardul deschide fereastra mărimilor (modală, focusul în ea, Esc o închide), apoi mărimea + „Confirmă”.
  if (cadouMarimi) {
    const cardM = pagina.locator('button.cadouri__card[data-cadou="' + cadouMarimi + '"]');
    const fereastra = pagina.locator('#cadou-marimi-' + cadouMarimi + '-cos');
    nota(eticheta + ': cardul cu mărimi arată doar numele (nicio mărime pe card)', await cardM.isVisible()
      && !(await cardM.innerText()).includes('23-26'));
    await cardM.click();
    await fereastra.waitFor({ state: 'visible', timeout: 5000 }).catch(() => null);
    const stare = await fereastra.evaluate((d) => ({ deschis: d.open, modal: d.matches(':modal'), focus: d.contains(document.activeElement),
      marimi: Array.from(d.querySelectorAll('input[name="varianta"]')).map((i) => i.value),
      tinte: Array.from(d.querySelectorAll('.cadouri__marime span')).map((x) => Math.round(x.getBoundingClientRect().height)) })).catch((e) => ({ eroare: String(e) }));
    nota(eticheta + ': fereastra mărimilor: deschisă, modală, cu focusul în ea, doar mărimile cu stoc, ținte de cel puțin 44 px',
      stare.deschis && stare.modal && stare.focus && JSON.stringify(stare.marimi) === '["23-26","27-30"]' && stare.tinte.every((h) => h >= 44),
      JSON.stringify(stare));
    nota(eticheta + ': fereastra mărimilor fără derulare laterală', await faraDerulareLaterala(pagina));
    if (capturi) {
      await pagina.screenshot({ path: path.join(capturi, 'cos-marimi-' + dispozitiv + '.png'), fullPage: false });
    }
    await pagina.keyboard.press('Escape');
    nota(eticheta + ': Esc închide fereastra mărimilor', !(await fereastra.evaluate((d) => d.open)));
    await cardM.click();
    await fereastra.locator('label.cadouri__marime', { hasText: '27-30' }).click();
    await fereastra.locator('[data-cadouri-confirma]').click();
    await pagina.waitForSelector('button.cadouri__card.is-ales[data-cadou="' + cadouMarimi + '"]', { timeout: 5000 }).catch(() => null);
    const alesM = pagina.locator('button.cadouri__card.is-ales[data-cadou="' + cadouMarimi + '"]');
    nota(eticheta + ': mărimea aleasă din fereastră: cadoul ales („mărimea 27-30”), fereastra închisă, fără reîncărcare',
      await alesM.isVisible() && (await alesM.innerText()).includes('mărimea 27-30') && await pagina.evaluate(() => window.__faraReincarcare === 1)
      && (await pagina.locator('dialog[open]').count()) === 0
      && (await pagina.locator('[data-cadouri-ales]').innerText()).includes('mărimea 27-30'));
    // „×” rămâne doar „×” (scriptul numărului din coș nu-i adaugă „(N)”), iar „Renunță” scoate cadoul, fără să ceară mărimea;
    // apoi aceeași mărime aleasă din nou, ca restul testului să aibă cadoul.
    await pagina.locator('button.cadouri__card[data-cadou="' + cadouMarimi + '"]').click();
    await fereastra.waitFor({ state: 'visible', timeout: 5000 }).catch(() => null);
    const texteButoane = await fereastra.evaluate((d) => [d.querySelector('.cadouri__inchide').textContent.trim(),
      d.querySelector('[data-cadouri-renunta-marime]').textContent.trim()]).catch((e) => [String(e)]);
    nota(eticheta + ': în fereastra mărimilor „×” și „Renunță”, fără numărul din coș', JSON.stringify(texteButoane) === '["×","Renunță"]',
      JSON.stringify(texteButoane));
    await fereastra.locator('[data-cadouri-renunta-marime]').click();
    await pagina.waitForFunction((id) => !document.querySelector('button.cadouri__card.is-ales[data-cadou="' + id + '"]'), cadouMarimi,
      { timeout: 5000 }).catch(() => null);
    nota(eticheta + ': „Renunță” din fereastra mărimilor scoate cadoul ales, fără reîncărcare',
      (await pagina.locator('button.cadouri__card.is-ales').count()) === 0 && (await pagina.locator('dialog[open]').count()) === 0
      && await pagina.evaluate(() => window.__faraReincarcare === 1));
    await pagina.locator('button.cadouri__card[data-cadou="' + cadouMarimi + '"]').click();
    await fereastra.locator('label.cadouri__marime', { hasText: '27-30' }).click();
    await fereastra.locator('[data-cadouri-confirma]').click();
    await pagina.waitForSelector('button.cadouri__card.is-ales[data-cadou="' + cadouMarimi + '"]', { timeout: 5000 }).catch(() => null);
  }

  // Checkout-ul compact: cadoul ales cu „Modifică”; fereastra în doi pași (cadoul, apoi mărimea); ce s-a scris în formular rămâne.
  await pagina.goto(baza + '/checkout', { waitUntil: 'load' });
  await inchideFerestre(pagina);
  const compact = pagina.locator('.cadouri--checkout');
  const alegeFereastra = pagina.locator('#cadouri-alege');
  const deschisa = () => alegeFereastra.evaluate((d) => d.open && d.matches(':modal')).catch(() => false);
  const idAles = cadouMarimi || cadou;
  nota(eticheta + ': checkout: blocul compact, cu cadoul ales (numele, mărimea) și „Modifică”; cardurile doar în fereastră (închisă)',
    await compact.isVisible() && await compact.locator('[data-cadouri-ales-card="' + idAles + '"]').isVisible()
    && (!cadouMarimi || (await compact.locator('[data-cadouri-ales-marime]').innerText()).includes('27-30'))
    && await compact.locator('[data-cadouri-deschide]').isVisible() && !(await deschisa())
    && !(await compact.locator('.cadouri__grila').isVisible()));
  const camp = pagina.locator('input[name="billing_first_name"]');
  if (await camp.count()) {
    await camp.fill('Scris înainte');
  }
  const scrisRamas = async () => !(await camp.count()) || (await camp.inputValue()) === 'Scris înainte';
  if (capturi) {
    const tinta = latime < 500 ? compact : pagina.locator('.bv-checkout-v3__summary');
    await tinta.screenshot({ path: path.join(capturi, 'checkout-' + dispozitiv + '.png') });
  }
  await compact.locator('[data-cadouri-deschide]').click();
  await pagina.waitForFunction(() => document.querySelector('#cadouri-alege')?.open, null, { timeout: 5000 }).catch(() => null);
  nota(eticheta + ': „Modifică” deschide fereastra (modală), pasul 1: cardurile, cel blocat cu lacăt', await deschisa()
    && await alegeFereastra.locator('[data-cadouri-pas="cadou"]').isVisible()
    && await alegeFereastra.locator('button.cadouri__card[data-cadou="' + cadou + '"]').isVisible()
    && await alegeFereastra.locator('.cadouri__card.is-blocat[data-cadou="' + cadouBlocat + '"] .cadouri__lacat').isVisible());
  if (cadouMarimi) {
    await alegeFereastra.locator('button.cadouri__card[data-cadou="' + cadouMarimi + '"]').click();
    const pas2 = pagina.locator('#cadou-marimi-' + cadouMarimi + '-checkout');
    await pas2.waitFor({ state: 'visible', timeout: 5000 }).catch(() => null);
    nota(eticheta + ': pasul 2: mărimile cadoului, pasul 1 ascuns, focusul pe mărime', await pas2.isVisible()
      && !(await alegeFereastra.locator('[data-cadouri-pas="cadou"]').isVisible())
      && await pagina.evaluate(() => document.activeElement instanceof HTMLInputElement && document.activeElement.name === 'varianta'),
      JSON.stringify([await pas2.isVisible(), await alegeFereastra.locator('[data-cadouri-pas="cadou"]').isVisible(),
        await pagina.evaluate(() => (document.activeElement ? document.activeElement.outerHTML.slice(0, 160) : ''))]));
    nota(eticheta + ': fereastra din checkout fără derulare laterală', await faraDerulareLaterala(pagina));
    if (capturi) {
      await pagina.screenshot({ path: path.join(capturi, 'checkout-pas2-' + dispozitiv + '.png'), fullPage: false });
    }
    await pas2.locator('[data-cadouri-inapoi]').click();
    nota(eticheta + ': „Înapoi” întoarce la pasul 1', await alegeFereastra.locator('[data-cadouri-pas="cadou"]').isVisible() && !(await pas2.isVisible()));
    await alegeFereastra.locator('button.cadouri__card[data-cadou="' + cadouMarimi + '"]').click();
    await pas2.locator('label.cadouri__marime', { hasText: '23-26' }).click();
    await pas2.locator('[data-cadouri-confirma]').click();
    await pagina.waitForFunction(() => (document.querySelector('[data-cadouri-ales-marime]')?.textContent || '').includes('23-26'), null, { timeout: 5000 }).catch(() => null);
    nota(eticheta + ': checkout: mărimea schimbată (23-26), fereastra închisă, numele scris în formular rămâne', !(await deschisa())
      && (await compact.locator('[data-cadouri-ales-marime]').innerText()).includes('23-26') && await scrisRamas());
    await compact.locator('[data-cadouri-deschide]').click();
  }
  // „Renunț la cadou” din fereastră, apoi „Alege cadoul” și un cadou fără mărimi (alegerea directă).
  await alegeFereastra.locator('[data-cadouri-renunta]').click();
  await pagina.waitForFunction(() => !document.querySelector('[data-cadouri-ales-card]'), null, { timeout: 5000 }).catch(() => null);
  const alegeButon = compact.locator('[data-cadouri-deschide]');
  nota(eticheta + ': checkout: „Renunț la cadou” fără reîncărcare: „Alege cadoul”, numele scris rămâne', !(await deschisa())
    && (await compact.locator('[data-cadouri-ales-card]').count()) === 0 && (await alegeButon.innerText()).includes('Alege cadoul') && await scrisRamas());
  await alegeButon.click();
  await pagina.waitForFunction(() => document.querySelector('#cadouri-alege')?.open, null, { timeout: 5000 }).catch(() => null);
  // Un clic pe fundal închide fereastra; se deschide din nou.
  await pagina.mouse.click(4, 4);
  nota(eticheta + ': un clic pe fundal închide fereastra', !(await deschisa()));
  await alegeButon.click();
  await alegeFereastra.locator('button.cadouri__card[data-cadou="' + cadou + '"]').click();
  await pagina.waitForSelector('[data-cadouri-ales-card="' + cadou + '"]', { timeout: 5000 }).catch(() => null);
  nota(eticheta + ': checkout: un cadou fără mărimi se alege dintr-un clic (fereastra închisă), numele scris rămâne',
    await compact.locator('[data-cadouri-ales-card="' + cadou + '"]').isVisible() && !(await deschisa())
    && (await compact.locator('[data-cadouri-ales-marime]').count()) === 0 && await scrisRamas());
  nota(eticheta + ': checkout fără derulare laterală', await faraDerulareLaterala(pagina));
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
  nota(eticheta + ': editorul: coloana „Variantă (mărime)” pe fiecare rând', await pagina.locator('[data-cadou-rand]:visible input[name="continut_varianta[]"]').first().isVisible());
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
