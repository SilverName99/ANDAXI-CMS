// Conținut → bunny.net în Chromium (tools/dev/test-fisiere-cloud.php, partea I; public/assets/js/admin/fisiere-cloud.js), pe codul comun al
// testului, cu zona bunny.net falsă: fișiere lăsate pe pagină și pe un folder (și un folder întreg, cu subfolder, prin intrările
// webkitGetAsEntry ale tragerii), progresul; `DownloadURL` pus la începutul tragerii unui fișier (adresa cu drag=1, care dă fișierul cu
// sesiunea și 403 fără ea); „Descarcă” pe fiecare fișier; un fișier tras cu mausul pe un folder (mutarea, întrebarea, „Anulează”);
// „Mută în…” cu alegerea folderului (și cu tastatura: focusul în fereastră, Esc); „Descarcă selecția (ZIP)”. Fără nicio cerere spre alt server; nicio eroare în consolă.
// Variabile: CMS_DEV_URL, CMS_DEV_ADMIN_EMAIL, CMS_DEV_PAROLA, CMS_DEV_ZONA (dosarul zonei false, ca să vadă fișierele), CMS_DEV_ZIP (unde
// salvează arhiva primită, pe care testul o deschide apoi cu ZipArchive). Scrie pe stdout un JSON.
'use strict';

const fs = require('fs');
const { chromium } = require('playwright');

const baza = process.env.CMS_DEV_URL || 'http://127.0.0.1:8745';
const zona = process.env.CMS_DEV_ZONA || '';
const zipPrimit = process.env.CMS_DEV_ZIP || '';
const rezultate = [];
const nota = (eticheta, ok, detalii) => rezultate.push({ eticheta, ok: !!ok, detalii: String(detalii || '').slice(0, 1500) });
const exista = (cale) => fs.existsSync(zona + '/' + cale);
const asteapta = async (conditie, ms = 8000) => {
  const pana = Date.now() + ms;
  while (Date.now() < pana) {
    if (conditie()) {
      return true;
    }
    await new Promise((r) => setTimeout(r, 100));
  }
  return conditie();
};

(async () => {
  const browser = await chromium.launch();
  try {
    const context = await browser.newContext({ viewport: { width: 1366, height: 900 }, acceptDownloads: true });
    await context.route('**/*', (ruta) => (ruta.request().url().startsWith(baza) || ruta.request().url().startsWith('data:')
      ? ruta.continue() : ruta.abort()));
    const pagina = await context.newPage();
    const erori = [];
    pagina.on('pageerror', (e) => erori.push(String(e)));
    pagina.on('console', (m) => {
      if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) {
        erori.push(m.text());
      }
    });
    const dialoguri = [];
    pagina.on('dialog', (d) => {
      dialoguri.push(d.message());
      d.accept().catch(() => {});
    });

    await pagina.goto(baza + '/admin/login');
    await pagina.fill('input[name="email"]', process.env.CMS_DEV_ADMIN_EMAIL || 'admin@exemplu.ro');
    await pagina.fill('input[name="password"]', process.env.CMS_DEV_PAROLA || '');
    await Promise.all([pagina.waitForNavigation(), pagina.click('button[type="submit"]')]);
    await pagina.goto(baza + '/admin/bunny?path=browser');
    nota('I pagina /admin/bunny?path=browser, cu scriptul fisiere-cloud.js', await pagina.locator('script[src*="fisiere-cloud.js"]').count() === 1
      && await pagina.locator('[data-bunny-item="file"]').count() > 0);

    // 1. Fișiere lăsate pe pagină (o tragere „din sistem”: DataTransfer cu File-uri; fără intrări, scriptul ia dataTransfer.files).
    await pagina.evaluate(() => {
      const dt = new DataTransfer();
      dt.items.add(new File(['continut tras 1\n'], 'tras unu.txt', { type: 'text/plain' }));
      dt.items.add(new File(['continut tras 2\n'], 'tras-doi.txt', { type: 'text/plain' }));
      const tinta = document.querySelector('.bunny-files-grid') || document.body;
      for (const tip of ['dragenter', 'dragover']) {
        tinta.dispatchEvent(new DragEvent(tip, { bubbles: true, cancelable: true, dataTransfer: dt }));
      }
      window.__zonaVazuta = !document.getElementById('bunny-drop').hidden;
      tinta.dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: dt }));
    });
    const urcate = await asteapta(() => exista('browser/tras-unu.txt') && exista('browser/tras-doi.txt'));
    const progres = await pagina.locator('#bunny-progres-lista li.is-ok').count();
    nota('I fișiere trase din calculator pe pagină: zona „Lasă fișierele aici”, urcate în folderul deschis (numele curățat), progresul fiecăruia',
      urcate && await pagina.evaluate(() => window.__zonaVazuta) && progres === 2, 'urcate=' + urcate + ' progres=' + progres);
    await pagina.waitForLoadState('load');
    await pagina.waitForTimeout(1500);
    await pagina.goto(baza + '/admin/bunny?path=browser');

    // 2. Un folder întreg lăsat pe un folder: intrările webkitGetAsEntry (un folder cu un fișier și un subfolder cu un fișier).
    await pagina.evaluate(() => {
      const fisier = (nume, text) => ({ isFile: true, isDirectory: false, name: nume,
        file: (ok) => ok(new File([text], nume, { type: 'text/plain' })) });
      const folder = (nume, copii) => ({ isFile: false, isDirectory: true, name: nume, createReader: () => {
        let dat = false;
        return { readEntries: (ok) => { ok(dat ? [] : copii); dat = true; } };
      } });
      const radacina = folder('Proiect Nou', [fisier('plan.txt', 'plan\n'), folder('Anexe', [fisier('anexa 1.txt', 'anexa\n')])]);
      const dt = new DataTransfer();
      dt.items.add(new File(['x'], 'Proiect Nou'));
      const original = DataTransferItem.prototype.webkitGetAsEntry;
      DataTransferItem.prototype.webkitGetAsEntry = function () { return radacina; };
      const tinta = document.querySelector('[data-bunny-item="folder"][data-path="browser/destinatie"]');
      for (const tip of ['dragenter', 'dragover', 'drop']) {
        tinta.dispatchEvent(new DragEvent(tip, { bubbles: true, cancelable: true, dataTransfer: dt }));
      }
      setTimeout(() => { DataTransferItem.prototype.webkitGetAsEntry = original; }, 50);
    });
    const folderUrcat = await asteapta(() => exista('browser/destinatie/Proiect-Nou/plan.txt') && exista('browser/destinatie/Proiect-Nou/Anexe/anexa-1.txt'));
    nota('I un folder tras pe un folder: urcat cu structura lui (Proiect-Nou/plan.txt, Proiect-Nou/Anexe/anexa-1.txt), în folderul țintă', folderUrcat);
    await pagina.waitForTimeout(1500);
    await pagina.goto(baza + '/admin/bunny?path=browser');

    // 3. DownloadURL la începutul tragerii unui fișier, iar adresa dă fișierul cu sesiunea și 403 fără ea.
    const downloadUrl = await pagina.evaluate(() => {
      const card = document.querySelector('[data-bunny-item="file"][data-path="browser/doc.txt"]');
      const dt = new DataTransfer();
      card.dispatchEvent(new DragEvent('dragstart', { bubbles: true, cancelable: true, dataTransfer: dt }));
      const rezultat = { downloadUrl: dt.getData('DownloadURL'), intern: dt.getData('application/x-bunny-elemente') };
      card.dispatchEvent(new DragEvent('dragend', { bubbles: true, dataTransfer: dt }));
      return rezultat;
    });
    const asteptat = 'application/octet-stream:doc.txt:' + baza + '/admin/bunny/download?path=browser%2Fdoc.txt&drag=1';
    nota('I tragerea unui fișier pune DownloadURL „tip:nume:adresa absolută cu drag=1” (copia pe desktop în Chrome/Edge) și lista internă',
      downloadUrl.downloadUrl === asteptat && downloadUrl.intern.includes('browser/doc.txt'), JSON.stringify(downloadUrl));
    const cuSesiune = await pagina.request.get(asteptat.split(':doc.txt:')[1]);
    const faraSesiune = await (await browser.newContext()).request.get(asteptat.split(':doc.txt:')[1], { maxRedirects: 0 });
    nota('I adresa din DownloadURL: cu cookie-ul sesiunii 200 și fișierul (attachment), fără el 403 (nu pagina de logare)',
      cuSesiune.status() === 200 && (await cuSesiune.text()) === 'doc\n' && /attachment/.test(cuSesiune.headers()['content-disposition'] || '')
      && faraSesiune.status() === 403, cuSesiune.status() + ' ' + faraSesiune.status());

    // 4. „Descarcă” pe un fișier care nu e preluat.
    const [descarcare] = await Promise.all([
      pagina.waitForEvent('download'),
      pagina.locator('[data-bunny-item="file"][data-path="browser/doc.txt"] a', { hasText: 'Descarcă' }).click(),
    ]);
    const caleDescarcata = await descarcare.path();
    nota('I „Descarcă” pe un fișier nepreluat: descărcarea, numele și conținutul', descarcare.suggestedFilename() === 'doc.txt'
      && fs.readFileSync(caleDescarcata, 'utf8') === 'doc\n', descarcare.suggestedFilename());

    // 5. Un fișier tras cu mausul pe un folder: întrebarea, mutarea, „Anulează”.
    dialoguri.length = 0;
    await pagina.locator('[data-bunny-item="file"][data-path="browser/de-mutat.txt"]').dragTo(
      pagina.locator('[data-bunny-item="folder"][data-path="browser/destinatie"] .bunny-folder-open'));
    const mutat = await asteapta(() => exista('browser/destinatie/de-mutat.txt') && !exista('browser/de-mutat.txt'));
    nota('I un fișier tras pe un folder: întrebarea („Muți … în „destinatie”?”), apoi mutat', mutat && dialoguri.some((d) => d.includes('Muți')
      && d.includes('destinatie')), JSON.stringify(dialoguri));
    await pagina.waitForTimeout(1600);
    await pagina.waitForLoadState('load');
    const anulareVizibila = await pagina.locator('#bunny-anulare').isVisible();
    if (anulareVizibila) {
      await pagina.click('#bunny-anulare-buton');
    }
    const inapoi = await asteapta(() => exista('browser/de-mutat.txt') && !exista('browser/destinatie/de-mutat.txt'));
    nota('I „Anulează” rămâne după reîncărcare și aduce fișierul înapoi', anulareVizibila && inapoi);
    await pagina.waitForTimeout(1600);
    await pagina.goto(baza + '/admin/bunny?path=browser');

    // 6. „Mută în…”: bifa, fereastra, alegerea folderului, „Mută aici”.
    dialoguri.length = 0;
    await pagina.check('[data-bunny-item="file"][data-path="browser/al-doilea.txt"] .bunny-item-checkbox');
    await pagina.click('#bunny-move-open');
    await pagina.locator('#bunny-move-lista button', { hasText: 'destinatie' }).waitFor();
    // Fereastra devine vizibilă după primul pas al tranziției ei (0,2 s): focusul intră atunci.
    const focusInauntru = await pagina.waitForFunction(() => !!document.activeElement && !!document.activeElement.closest('#bunny-move-modal'),
      null, { timeout: 2000 }).then(() => true, () => false);
    await pagina.keyboard.press('Escape');
    const inchisaCuEsc = !(await pagina.locator('#bunny-move-modal').evaluate((n) => n.classList.contains('open')))
      && await pagina.evaluate(() => !!document.activeElement && document.activeElement.id === 'bunny-move-open');
    nota('I „Mută în…” cu tastatura: fereastra e un dialog (role, aria-modal), focusul intră în ea, Esc o închide și îl pune înapoi pe buton',
      focusInauntru && inchisaCuEsc && await pagina.locator('#bunny-move-modal [role="dialog"][aria-modal="true"]').count() === 1,
      JSON.stringify({ focusInauntru, inchisaCuEsc }));
    await pagina.click('#bunny-move-open');
    await pagina.locator('#bunny-move-lista button', { hasText: 'destinatie' }).click();
    await pagina.locator('#bunny-move-cale button', { hasText: 'destinatie' }).waitFor();
    await pagina.click('#bunny-move-aici');
    const mutatAles = await asteapta(() => exista('browser/destinatie/al-doilea.txt') && !exista('browser/al-doilea.txt'));
    nota('I „Mută în…”: fereastra cu folderele (răsfoite pe rând), „Mută aici”, întrebarea, mutarea', mutatAles && dialoguri.length === 1,
      JSON.stringify(dialoguri));
    await pagina.waitForTimeout(1600);
    await pagina.goto(baza + '/admin/bunny?path=browser');

    // 7. „Descarcă selecția (ZIP)”: un fișier și un folder.
    await pagina.check('[data-bunny-item="file"][data-path="browser/doc.txt"] .bunny-item-checkbox');
    await pagina.check('[data-bunny-item="folder"][data-path="browser/destinatie"] .bunny-item-checkbox');
    const [arhiva] = await Promise.all([pagina.waitForEvent('download'), pagina.click('#bunny-zip')]);
    const octeti = fs.readFileSync(await arhiva.path());
    if (zipPrimit) {
      fs.writeFileSync(zipPrimit, octeti);
    }
    nota('I „Descarcă selecția (ZIP)”: un fișier .zip (PK…, cu directorul central la final)', /\.zip$/.test(arhiva.suggestedFilename())
      && octeti.readUInt32LE(0) === 0x04034b50 && octeti.readUInt32LE(octeti.length - 22) === 0x06054b50, arhiva.suggestedFilename());

    nota('I nicio eroare JavaScript în consolă', erori.length === 0, erori.join(' | '));
    await context.close();
  } catch (e) {
    nota('Chromium a rulat până la capăt', false, String(e && e.stack || e));
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(rezultate) + '\n');
})();
