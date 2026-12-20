// Fereastra comenzii din Admin → Comenzi, în Chromium (tools/dev/test-plata-schimbata.php, partea B): pagina listei, randată de
// test în proces și salvată într-un fișier, se deschide fără server (orice altă cerere e oprită); pentru fiecare comandă dată se
// apasă ochiul de pe rând, iar scriptul paginii construiește fereastra (panoul plății Banca Transilvania sau rândul estompat al
// unei încercări rămase în urmă). Variabile: CMS_DEV_PAGINA (calea fișierului HTML), CMS_DEV_COMENZI (id-urile, JSON).
// Scrie pe stdout un JSON: { ferestre: { <id>: <HTML-ul ferestrei> }, erori: [...] }.
'use strict';

const { chromium } = require('playwright');

const fisier = process.env.CMS_DEV_PAGINA || '';
const comenzi = JSON.parse(process.env.CMS_DEV_COMENZI || '[]');

(async () => {
  const browser = await chromium.launch();
  const context = await browser.newContext({ viewport: { width: 1366, height: 900 } });
  const pagina = 'file://' + fisier;
  await context.route('**/*', (ruta) => (ruta.request().url() === pagina ? ruta.continue() : ruta.abort()));
  const tab = await context.newPage();
  const erori = [];
  tab.on('pageerror', (e) => erori.push(String(e)));
  await tab.goto(pagina, { waitUntil: 'load' });
  const ferestre = {};
  for (const id of comenzi) {
    ferestre[id] = await tab.evaluate((idComanda) => {
      const buton = Array.from(document.querySelectorAll('.view-order-btn')).find((b) => {
        try {
          return Number(JSON.parse(b.dataset.order || '{}').id) === idComanda;
        } catch (e) {
          return false;
        }
      });
      if (!buton) {
        return null;
      }
      buton.click();
      const continut = document.getElementById('order-modal-content');
      return continut ? continut.innerHTML : '';
    }, Number(id));
  }
  process.stdout.write(JSON.stringify({ ferestre, erori }));
  await browser.close();
})().catch((e) => {
  process.stdout.write(JSON.stringify({ eroare: String(e && e.stack ? e.stack : e) }));
  process.exit(1);
});
