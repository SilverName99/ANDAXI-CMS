// Partea H a testului tools/dev/test-automatizari.php: editorul vizual al automatizărilor în Chromium (Playwright).
//   node tools/dev/automatizari-browser.cjs <baza> <parola-admin> <id-automatizare> <dosar-capturi> [<id-ciorna-membri>]
//     [<id-ciorna-abonati-noi>] [<id-ciorna-cod-unic>] [<id-ciorna-fara-cod>]
// Ultima linie de ieșire e un JSON {verificari: [[eticheta, ok, detalii], …]}.
'use strict';
const path = require('path');
const fs = require('fs');
let chromium;
try {
  ({ chromium } = require('playwright'));
} catch (e) {
  ({ chromium } = require(path.join(process.env.NODE_PATH || '/opt/node22/lib/node_modules', 'playwright')));
}

(async () => {
  const [baza, parola, id, dosar, idMembri, idNoi, idCod, idFaraCod] = process.argv.slice(2);
  fs.mkdirSync(dosar, { recursive: true });
  const verificari = [];
  const verifica = (eticheta, ok, detalii = '') => verificari.push([eticheta, !!ok, String(detalii || '')]);
  const browser = await chromium.launch();
  const logare = async (ctx) => {
    const p = await ctx.newPage();
    await p.goto(baza + '/admin/login');
    await p.fill('input[name=email]', 'admin@exemplu.ro');
    await p.fill('input[name=password]', parola);
    await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);
    return p;
  };
  try {
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1 });
    const p = await logare(ctx);
    const erori = [];
    p.on('pageerror', (e) => erori.push(String(e)));
    p.on('console', (m) => { if (m.type() === 'error') erori.push(m.text()); });
    await p.goto(baza + '/admin/automatizari/' + id);
    await p.waitForSelector('.af-card[data-cheie="__decl"]');
    const nrInainte = await p.locator('.af-card').count();
    verifica('editorul se deschide: declanșatorul și pașii pe pânză, panoul declanșatorului', nrInainte >= 3
      && (await p.locator('#af-panou-tip').textContent()) === 'Declanșator', nrInainte);
    await p.locator('.af-plus').first().click();
    const vizibil = await p.locator('#af-alege').isVisible();
    await p.fill('#af-alege-cauta', 'asteapta');
    const butoane = await p.locator('#af-alege-grupuri button').allTextContents();
    verifica('„+” deschide fereastra pașilor; căutarea fără diacritice găsește „Așteaptă”', vizibil && butoane.length === 1 && butoane[0].includes('Așteaptă'),
      JSON.stringify(butoane));
    await p.keyboard.press('Escape');
    verifica('Esc închide fereastra și focusul revine pe „+”', !(await p.locator('#af-alege').isVisible())
      && (await p.evaluate(() => document.activeElement && document.activeElement.classList.contains('af-plus'))));
    await p.locator('.af-plus').first().click();
    await p.fill('#af-alege-cauta', '');
    await p.locator('#af-alege-grupuri button[data-tip="asteapta"]').click();
    await p.waitForTimeout(300);
    const nrDupa = await p.locator('.af-card').count();
    const titluPanou = await p.locator('#af-panou-titlu').textContent();
    verifica('pasul adăugat apare pe pânză, ales, cu panoul lui', nrDupa === nrInainte + 1 && titluPanou === 'Așteaptă'
      && (await p.locator('.af-card[aria-pressed="true"]').count()) === 1, nrDupa + ' ' + titluPanou);
    await p.locator('#af-panou-corp input[type=number]').first().fill('4');
    await p.waitForTimeout(100);
    const textCard = await p.locator('.af-card[aria-pressed="true"] .af-titlu').textContent();
    verifica('setarea din panou schimbă cardul pe loc („4 zile”)', textCard === '4 zile', textCard);
    verifica('starea salvării: „Nesalvat”', (await p.locator('#af-salvare').getAttribute('data-stare')) === 'nesalvat');
    await p.click('#af-salveaza');
    await p.waitForFunction(() => document.getElementById('af-salvare').dataset.stare !== 'salveaza');
    verifica('„Salvează”: salvat pe server', (await p.locator('#af-salvare').getAttribute('data-stare')) === 'salvat',
      await p.locator('#af-salvare').textContent());
    await p.screenshot({ path: path.join(dosar, 'editor-1440.png') });
    await p.locator('.af-card[data-cheie="__decl"]').click();
    await p.locator('#af-panou-corp select').first().selectOption('cos_abandonat');
    await p.waitForTimeout(100);
    verifica('declanșatorul „Coș abandonat”: nota regulii fără emailuri duble în panou', (await p.locator('.af-caseta--atentie').count()) === 1);
    const latimePagina = await p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
    verifica('editorul la 1440 px: fără derulare laterală a paginii', latimePagina);
    verifica('editorul: nicio eroare JavaScript', erori.length === 0, erori.join(' | '));
    p.on('dialog', (d) => d.accept());
    await ctx.close();

    // Declanșatorii membrilor: „Cotizația expiră curând” din grupul „Membri”, zilele din panou, salvarea, fără erori JS.
    if (idMembri) {
      const ctxM = await browser.newContext({ viewport: { width: 1440, height: 900 } });
      const pm = await logare(ctxM);
      const eroriM = [];
      pm.on('pageerror', (e) => eroriM.push(String(e)));
      pm.on('console', (m) => { if (m.type() === 'error') eroriM.push(m.text()); });
      await pm.goto(baza + '/admin/automatizari/' + idMembri);
      await pm.waitForSelector('.af-card[data-cheie="__decl"]');
      await pm.locator('.af-card[data-cheie="__decl"]').click();
      const alegere = pm.locator('#af-panou-corp select').first();
      const inGrup = await alegere.locator('optgroup[label="Membri"] option[value="cotizatie_expira"]').count();
      await alegere.selectOption('cotizatie_expira');
      await pm.waitForTimeout(100);
      await pm.locator('#af-panou-corp input[type=number]').first().fill('21');
      await pm.waitForTimeout(100);
      const titluDecl = await pm.locator('.af-card[data-cheie="__decl"]').textContent();
      const fermaReintrare = (await pm.locator('#af-panou-corp').textContent()).includes('Fiecare cotizație sau donație pornește fluxul din nou');
      await pm.click('#af-salveaza');
      await pm.waitForFunction(() => document.getElementById('af-salvare').dataset.stare !== 'salveaza');
      verifica('„Cotizația expiră curând” din grupul „Membri”: zilele în panou și pe card, reintrarea forțată, salvat', inGrup === 1 && fermaReintrare
        && /cu 21 zile înainte/.test(titluDecl) && (await pm.locator('#af-salvare').getAttribute('data-stare')) === 'salvat', titluDecl);
      verifica('declanșatorul membrilor: nicio eroare JavaScript', eroriM.length === 0, eroriM.join(' | '));
      pm.on('dialog', (d) => d.accept());
      await ctxM.close();
    }

    // „Abonat nou (confirmat)”: bifa „Doar adresele abonate prima dată” în panou, pe card („· doar abonați noi”), salvată.
    if (idNoi) {
      const ctxN = await browser.newContext({ viewport: { width: 1440, height: 900 } });
      const pn = await logare(ctxN);
      const eroriN = [];
      pn.on('pageerror', (e) => eroriN.push(String(e)));
      pn.on('console', (m) => { if (m.type() === 'error') eroriN.push(m.text()); });
      await pn.goto(baza + '/admin/automatizari/' + idNoi);
      await pn.waitForSelector('.af-card[data-cheie="__decl"]');
      await pn.locator('.af-card[data-cheie="__decl"]').click();
      const bifaNoi = pn.locator('#af-panou-corp label.af-bifa', { hasText: 'Doar adresele abonate prima dată (n-au mai fost niciodată abonate)' }).locator('input');
      const debifata = (await bifaNoi.count()) === 1 && !(await bifaNoi.isChecked());
      const cardInainte = await pn.locator('.af-card[data-cheie="__decl"]').textContent();
      await bifaNoi.check();
      await pn.waitForTimeout(100);
      const cardDupa = await pn.locator('.af-card[data-cheie="__decl"]').textContent();
      const ajutor = (await pn.locator('#af-panou-corp').textContent()).includes('cine s-a mai abonat vreodată nu intră');
      await pn.screenshot({ path: path.join(dosar, 'declansator-abonati-noi.png') });
      await pn.click('#af-salveaza');
      await pn.waitForFunction(() => document.getElementById('af-salvare').dataset.stare !== 'salveaza');
      verifica('„Abonat nou (confirmat)”: bifa „Doar adresele abonate prima dată” (oprită la început), explicația, cardul „în orice listă · doar abonați noi”, salvat',
        debifata && ajutor && !/doar abonați noi/.test(cardInainte) && /în orice listă · doar abonați noi/.test(cardDupa)
        && (await pn.locator('#af-salvare').getAttribute('data-stare')) === 'salvat', cardInainte + ' → ' + cardDupa);
      verifica('bifa abonaților noi: nicio eroare JavaScript', eroriN.length === 0, eroriN.join(' | '));
      pn.on('dialog', (d) => d.accept());
      await ctxN.close();
    }

    // „Cod unic de reducere” (2 dec 2026): numele în fereastra „+”, pe card și în panou; „?” de lângă titlu se deschide la
    // trecerea mouse-ului, la clic (rămâne fixat), la atingere și din tastatură (Enter, Spațiu; Esc îl închide).
    if (idCod) {
      const ctxC = await browser.newContext({ viewport: { width: 1440, height: 900 }, hasTouch: true });
      const pc = await logare(ctxC);
      const eroriC = [];
      pc.on('pageerror', (e) => eroriC.push(String(e)));
      pc.on('console', (m) => { if (m.type() === 'error') eroriC.push(m.text()); });
      await pc.goto(baza + '/admin/automatizari/' + idCod);
      await pc.waitForSelector('.af-card[data-cheie="p1"]');
      await pc.locator('.af-plus').first().click();
      await pc.fill('#af-alege-cauta', 'cod unic');
      const butoaneCod = await pc.locator('#af-alege-grupuri button').allTextContents();
      await pc.keyboard.press('Escape');
      verifica('fereastra „+”: pasul se numește „Cod unic de reducere” (găsit după „cod unic”)', butoaneCod.length === 1
        && butoaneCod[0].trim() === 'Cod unic de reducere' && (await pc.locator('#af-alege-grupuri button[data-tip="cod_reducere"]').count()) === 1,
        JSON.stringify(butoaneCod));
      const buton = pc.locator('#af-panou-ajutor-buton');
      const ajutor = pc.locator('#af-panou-ajutor');
      const deschis = async () => (await buton.getAttribute('aria-expanded')) === 'true' && (await ajutor.isVisible());
      const inchis = async () => (await buton.getAttribute('aria-expanded')) === 'false' && !(await ajutor.isVisible());
      const laDeclansator = !(await buton.isVisible());
      await pc.locator('.af-card[data-cheie="p1"]').click();
      const eticheta = await pc.locator('.af-card[data-cheie="p1"] .af-tip').evaluate((el) => el.innerText);
      const titluCod = await pc.locator('#af-panou-titlu').textContent();
      verifica('cardul „COD UNIC DE REDUCERE” și panoul „Cod unic de reducere”, cu „?” lângă titlu (nu și la declanșator)',
        eticheta === 'COD UNIC DE REDUCERE' && titluCod === 'Cod unic de reducere' && laDeclansator && (await buton.isVisible()) && (await inchis()),
        eticheta + ' / ' + titluCod);
      verifica('„?”: buton cu aria-label, aria-expanded, aria-controls, în ordinea Tab',
        (await buton.getAttribute('aria-label')) === 'Ce face pasul „Cod unic de reducere”?' && (await buton.getAttribute('aria-controls')) === 'af-panou-ajutor'
        && (await buton.evaluate((el) => el.tagName === 'BUTTON' && el.tabIndex === 0)));
      await buton.hover();
      const laHover = await deschis();
      await pc.mouse.move(400, 500);
      const dupaHover = await inchis();
      verifica('„?” la trecerea mouse-ului: se deschide, iar ieșirea din antetul panoului îl închide', laHover && dupaHover);
      await buton.click();
      await pc.mouse.move(400, 500);
      const fixat = await deschis();
      await pc.screenshot({ path: path.join(dosar, 'cod-unic-ajutor.png') });
      await pc.locator('.af-panou').screenshot({ path: path.join(dosar, 'cod-unic-ajutor-panou.png') });
      const text = (await ajutor.innerText()).replace(/\s+/g, ' ');
      await buton.click();
      const inchisLaClic = await inchis();
      verifica('„?” la clic: se deschide și rămâne deschis după ce mouse-ul pleacă; al doilea clic îl închide', fixat && inchisLaClic);
      verifica('explicația: un cod pe om, folosibil o dată; Cupoane → Coduri unice; 14 zile; emailul de după, cu cele trei coduri; bifa abonaților noi',
        ['primește un cod de reducere doar al lui, făcut automat, bun o singură dată', 'Cupoane → Coduri unice', 'valabil 14 zile',
          '„Trimite email” pus după acesta', '{{cod_reducere}}', '{{cod_reducere_valoare}}', '{{cod_reducere_expira}}',
          '„Doar adresele abonate prima dată”', 'nimeni nu primește două coduri'].every((t) => text.includes(t)), text);
      await buton.focus();
      await pc.keyboard.press('Enter');
      const laEnter = await deschis();
      await pc.keyboard.press('Escape');
      const laEsc = (await inchis()) && (await pc.evaluate(() => document.activeElement && document.activeElement.id === 'af-panou-ajutor-buton'));
      await pc.keyboard.press(' ');
      const laSpatiu = await deschis();
      await pc.keyboard.press(' ');
      verifica('„?” din tastatură: Enter îl deschide, Esc îl închide (focusul rămâne pe „?”), Spațiu îl deschide și îl închide',
        laEnter && laEsc && laSpatiu && (await inchis()));
      await buton.tap();
      const laAtingere = await deschis();
      await buton.tap();
      verifica('„?” la atingere (ecran tactil): se deschide și se închide', laAtingere && (await inchis()));
      await buton.click();
      await pc.locator('.af-card[data-cheie="p2"]').click();
      const altPas = !(await buton.isVisible()) && !(await ajutor.isVisible()) && (await buton.getAttribute('aria-expanded')) === 'false';
      await pc.locator('.af-card[data-cheie="p1"]').click();
      verifica('la alt pas „?” și explicația dispar; înapoi la cod, „?” e închis', altPas && (await buton.isVisible()) && (await inchis()));
      // „A folosit codul de reducere” (3 dec 2026) după pasul codului: cardul, nota, fără avertisment.
      await pc.locator('.af-card[data-cheie="p3"]').click();
      const titluDaca = await pc.locator('.af-card[data-cheie="p3"] .af-titlu').textContent();
      const corpDaca = await pc.locator('#af-panou-corp').innerText();
      verifica('„Dacă: A folosit codul de reducere?” după „Cod unic de reducere”: nota cu așteptarea, fără avertisment',
        titluDaca === 'A folosit codul de reducere?' && corpDaca.includes('a plasat o comandă cu codul primit mai sus')
        && (await pc.locator('#af-panou-corp .af-caseta--atentie').count()) === 0, titluDaca + ' / ' + corpDaca);
      verifica('„Cod unic de reducere”: nicio eroare JavaScript', eroriC.length === 0, eroriC.join(' | '));
      pc.on('dialog', (d) => d.accept());
      await ctxC.close();
    }

    // „A folosit codul de reducere” fără pasul codului înainte: avertismentul; cu un declanșator de serviciu nu se mai oferă.
    if (idFaraCod) {
      const ctxF = await browser.newContext({ viewport: { width: 1440, height: 900 } });
      const pf = await logare(ctxF);
      const eroriF = [];
      pf.on('pageerror', (e) => eroriF.push(String(e)));
      pf.on('console', (m) => { if (m.type() === 'error') eroriF.push(m.text()); });
      await pf.goto(baza + '/admin/automatizari/' + idFaraCod);
      await pf.waitForSelector('.af-card[data-cheie="p1"]');
      await pf.locator('.af-card[data-cheie="p1"]').click();
      const avertisment = await pf.locator('#af-panou-corp .af-caseta--atentie').allInnerTexts();
      const optiuniMarketing = await pf.locator('#af-panou-corp select').first().locator('option').evaluateAll((o) => o.map((x) => x.value));
      verifica('„A folosit codul” fără „Cod unic de reducere” deasupra: avertismentul că fluxul nu poate porni; condiția e în listă (marketing)',
        avertisment.some((t) => t.includes('Nu e niciun pas „Cod unic de reducere” deasupra')) && optiuniMarketing.includes('a_folosit_codul'),
        JSON.stringify([avertisment, optiuniMarketing]));
      await pf.locator('#af-panou-corp select').first().selectOption('a_deschis');
      await pf.locator('.af-card[data-cheie="__decl"]').click();
      await pf.locator('#af-panou-corp select').first().selectOption('cotizatie_platita');
      await pf.locator('.af-card[data-cheie="p1"]').click();
      const optiuniServiciu = await pf.locator('#af-panou-corp select').first().locator('option').evaluateAll((o) => o.map((x) => x.value));
      verifica('cu un declanșator de serviciu („Cotizație plătită”) condiția „A folosit codul de reducere” nu se mai oferă',
        !optiuniServiciu.includes('a_folosit_codul') && optiuniServiciu.includes('a_deschis'), JSON.stringify(optiuniServiciu));
      verifica('„A folosit codul”: nicio eroare JavaScript', eroriF.length === 0, eroriF.join(' | '));
      pf.on('dialog', (d) => d.accept());
      await ctxF.close();
    }

    // Mișcarea redusă: nicio animație la adăugare.
    const ctxRedus = await browser.newContext({ viewport: { width: 1440, height: 900 }, reducedMotion: 'reduce' });
    const pr = await logare(ctxRedus);
    await pr.goto(baza + '/admin/automatizari/' + id);
    await pr.waitForSelector('.af-plus');
    await pr.locator('.af-plus').first().click();
    await pr.locator('#af-alege-grupuri button[data-tip="eticheta_adauga"]').click();
    const animatii = await pr.evaluate(() => document.getAnimations().length);
    verifica('cu „mișcare redusă”: pasul nou apare fără nicio animație', animatii === 0, animatii);
    pr.on('dialog', (d) => d.accept());
    await ctxRedus.close();

    // Lista, pe calculator și pe telefon.
    for (const [latime, inaltime] of [[1366, 900], [390, 844]]) {
      const c = await browser.newContext({ viewport: { width: latime, height: inaltime } });
      const pl = await logare(c);
      const eroriL = [];
      pl.on('pageerror', (e) => eroriL.push(String(e)));
      await pl.goto(baza + '/admin/automatizari');
      const fara = await pl.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
      verifica('lista la ' + latime + ' px: fără derulare laterală, fără erori JS', fara && eroriL.length === 0, eroriL.join(' | '));
      await pl.screenshot({ path: path.join(dosar, 'lista-' + latime + '.png'), fullPage: true });
      await c.close();
    }
  } catch (e) {
    verifica('scriptul din browser a mers până la capăt', false, String(e && e.stack || e));
  } finally {
    await browser.close();
  }
  console.log(JSON.stringify({ verificari }));
})();
