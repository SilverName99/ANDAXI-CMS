// Pozele de exemplu ale șabloanelor de newsletter (public/assets/img/newsletter/exemplu-*.png): desen propriu, făcut aici
// din forme simple (cer, dealuri, soare și semnul „poză” în mijloc), fără fotografii, fără oameni, fără text și fără mărci,
// deci fără nicio licență străină. Le pun șabloanele din „Alege un șablon” (App\Support\NewsletterSabloane) în locul pozelor
// pe care omul le înlocuiește; builderul le arată cu eticheta „Imagine de exemplu”, iar lista de verificare dinaintea
// trimiterii spune „Ai lăsat imagini de exemplu”. Dacă una pleacă totuși, e doar un desen neutru.
//
// PNG, nu SVG: Gmail nu arată pozele SVG. Culori plate, deci fișiere mici; Chromium (Playwright) desenează SVG-ul, apoi
// ImageMagick (dacă există) îl trece pe o paletă de culori.
//
//   node tools/dev/poze-exemplu-newsletter.cjs                 # rescrie pozele în public/assets/img/newsletter/
//   node tools/dev/poze-exemplu-newsletter.cjs --dosar=/tmp/x  # în alt dosar (de exemplu pentru o comparație)
'use strict';

const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const { chromium } = require('playwright');

const argDosar = process.argv.find((a) => a.startsWith('--dosar='));
const dosar = argDosar ? argDosar.slice('--dosar='.length) : path.join(__dirname, '..', '..', 'public', 'assets', 'img', 'newsletter');

// Trei tonuri neutre (merg lângă orice culori de magazin): albastru-gri, nisip, salvie.
const TONURI = {
  cer: { fundal: '#e8eef5', departe: '#d3dde9', aproape: '#bccad9', soare: '#f4dcb8', semn: '#7d8ea5' },
  nisip: { fundal: '#f6f0e7', departe: '#ebe0cf', aproape: '#ddcdb5', soare: '#f1c79c', semn: '#9a8468' },
  salvie: { fundal: '#e9f1ea', departe: '#d3e3d6', aproape: '#bcd2c0', soare: '#f3dcb3', semn: '#6f8f78' },
};

// Semnul „poză” (ramă, soare mic, munte), centrat în (cx, cy), cu latura de bază `m`.
function semn(cx, cy, m, culoare) {
  const s = m / 128;
  return `<g transform="translate(${cx} ${cy}) scale(${s})">`
    + '<rect x="-64" y="-52" width="128" height="104" rx="20" fill="#ffffff" fill-opacity=".74"/>'
    + `<rect x="-38" y="-28" width="76" height="56" rx="9" fill="none" stroke="${culoare}" stroke-width="5"/>`
    + `<circle cx="-14" cy="-8" r="7.5" fill="${culoare}"/>`
    + `<path d="M-34 23 L-9 2 L8 16 L19 7 L34 21" fill="none" stroke="${culoare}" stroke-width="5" stroke-linejoin="round" stroke-linecap="round"/>`
    + '</g>';
}

// Un peisaj plat: fundalul, soarele, doi nori din cercuri, două dealuri și semnul în mijloc.
function peisaj(w, h, ton, varianta) {
  const t = TONURI[ton];
  const v = varianta % 3;
  const soareX = [0.73, 0.24, 0.8][v] * w;
  const soareY = [0.3, 0.27, 0.24][v] * h;
  const soareR = Math.round(Math.min(w, h) * [0.15, 0.12, 0.13][v]);
  const nor = (x, y, r) => `<g fill="#ffffff" fill-opacity=".55"><circle cx="${x}" cy="${y}" r="${r}"/><circle cx="${x + r * 1.1}" cy="${y - r * 0.35}" r="${r * 1.2}"/><circle cx="${x + r * 2.3}" cy="${y}" r="${r * 0.9}"/></g>`;
  const d1 = [`M0 ${h * 0.72} C ${w * 0.15} ${h * 0.55}, ${w * 0.3} ${h * 0.55}, ${w * 0.45} ${h * 0.68} S ${w * 0.72} ${h * 0.83}, ${w} ${h * 0.6} L${w} ${h} L0 ${h} Z`,
    `M0 ${h * 0.62} C ${w * 0.2} ${h * 0.7}, ${w * 0.38} ${h * 0.78}, ${w * 0.58} ${h * 0.64} S ${w * 0.85} ${h * 0.52}, ${w} ${h * 0.66} L${w} ${h} L0 ${h} Z`,
    `M0 ${h * 0.68} C ${w * 0.25} ${h * 0.58}, ${w * 0.42} ${h * 0.6}, ${w * 0.6} ${h * 0.7} S ${w * 0.86} ${h * 0.76}, ${w} ${h * 0.62} L${w} ${h} L0 ${h} Z`][v];
  const d2 = [`M0 ${h * 0.87} C ${w * 0.18} ${h * 0.74}, ${w * 0.36} ${h * 0.75}, ${w * 0.54} ${h * 0.85} S ${w * 0.84} ${h * 0.93}, ${w} ${h * 0.8} L${w} ${h} L0 ${h} Z`,
    `M0 ${h * 0.82} C ${w * 0.16} ${h * 0.9}, ${w * 0.34} ${h * 0.94}, ${w * 0.5} ${h * 0.84} S ${w * 0.8} ${h * 0.72}, ${w} ${h * 0.86} L${w} ${h} L0 ${h} Z`,
    `M0 ${h * 0.9} C ${w * 0.22} ${h * 0.8}, ${w * 0.45} ${h * 0.82}, ${w * 0.62} ${h * 0.9} S ${w * 0.88} ${h * 0.95}, ${w} ${h * 0.84} L${w} ${h} L0 ${h} Z`][v];
  const norR = Math.round(Math.min(w, h) * 0.045);
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${h}" viewBox="0 0 ${w} ${h}">`
    + `<rect width="${w}" height="${h}" fill="${t.fundal}"/>`
    + `<circle cx="${soareX}" cy="${soareY}" r="${soareR}" fill="${t.soare}"/>`
    + nor(w * [0.12, 0.6, 0.1][v], h * [0.22, 0.18, 0.3][v], norR)
    + nor(w * [0.4, 0.78, 0.48][v], h * [0.14, 0.34, 0.16][v], norR * 0.8)
    + `<path d="${d1}" fill="${t.departe}"/>`
    + `<path d="${d2}" fill="${t.aproape}"/>`
    + semn(w / 2, h / 2, Math.round(Math.min(w, h) * 0.26), t.semn)
    + '</svg>';
}

// Produsul: un fundal deschis, o umbră moale și semnul „poză” pe un soclu (fără vreun produs anume).
function produs(w, ton) {
  const t = TONURI[ton];
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${w}" viewBox="0 0 ${w} ${w}">`
    + `<rect width="${w}" height="${w}" fill="${t.fundal}"/>`
    + `<circle cx="${w / 2}" cy="${w * 0.46}" r="${w * 0.3}" fill="${t.departe}"/>`
    + `<ellipse cx="${w / 2}" cy="${w * 0.8}" rx="${w * 0.27}" ry="${w * 0.045}" fill="${t.aproape}"/>`
    + semn(w / 2, w * 0.46, Math.round(w * 0.34), t.semn)
    + '</svg>';
}

// Locul logo-ului: o ramă punctată cu un semn generic (cerc și două linii), pe alb.
function logo(w, h) {
  const t = TONURI.cer;
  const r = h * 0.22;
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${h}" viewBox="0 0 ${w} ${h}">`
    + `<rect width="${w}" height="${h}" fill="#ffffff"/>`
    + `<rect x="3" y="3" width="${w - 6}" height="${h - 6}" rx="${h * 0.2}" fill="${t.fundal}" stroke="${t.aproape}" stroke-width="3" stroke-dasharray="10 8"/>`
    + `<circle cx="${w * 0.3}" cy="${h / 2}" r="${r}" fill="${t.semn}"/>`
    + `<circle cx="${w * 0.3}" cy="${h / 2}" r="${r * 0.45}" fill="${t.fundal}"/>`
    + `<rect x="${w * 0.3 + r * 1.6}" y="${h / 2 - h * 0.13}" width="${w * 0.36}" height="${h * 0.1}" rx="${h * 0.05}" fill="${t.semn}"/>`
    + `<rect x="${w * 0.3 + r * 1.6}" y="${h / 2 + h * 0.05}" width="${w * 0.24}" height="${h * 0.08}" rx="${h * 0.04}" fill="${t.aproape}"/>`
    + '</svg>';
}

const POZE = [
  ['exemplu-banner.png', peisaj(1200, 600, 'cer', 0)],
  ['exemplu-articol.png', peisaj(1200, 675, 'nisip', 1)],
  ['exemplu-mic-1.png', peisaj(600, 400, 'cer', 2)],
  ['exemplu-mic-2.png', peisaj(600, 400, 'nisip', 0)],
  ['exemplu-mic-3.png', peisaj(600, 400, 'salvie', 1)],
  ['exemplu-produs.png', produs(800, 'cer')],
  ['exemplu-produs-2.png', produs(800, 'salvie')],
  ['exemplu-logo.png', logo(360, 120)],
];

(async () => {
  fs.mkdirSync(dosar, { recursive: true });
  const browser = await chromium.launch();
  try {
    const pagina = await browser.newPage({ deviceScaleFactor: 1 });
    for (const [nume, svg] of POZE) {
      const [, w, h] = svg.match(/width="(\d+)" height="(\d+)"/).map(Number);
      await pagina.setViewportSize({ width: w, height: h });
      await pagina.setContent(`<!doctype html><html><body style="margin:0">${svg}</body></html>`);
      const fisier = path.join(dosar, nume);
      await pagina.screenshot({ path: fisier, clip: { x: 0, y: 0, width: w, height: h } });
      process.stdout.write(nume + ' ' + w + '×' + h + '\n');
    }
  } finally {
    await browser.close();
  }
  // Paleta de culori, fără amestec de puncte (fișiere de două-trei ori mai mici; formele sunt plate, deci nu se vede nicio
  // diferență): cu ImageMagick, dacă există, fără data în fișier (o rulare nouă dă aceiași octeți); altfel rămân cum le-a scris
  // Chromium (tot mici).
  for (const [nume] of POZE) {
    const fisier = path.join(dosar, nume);
    try {
      execFileSync('convert', [fisier, '-strip', '-define', 'png:exclude-chunk=all', '+dither', '-colors', '96', 'PNG8:' + fisier], { stdio: 'ignore' });
    } catch (e) {
      // fără ImageMagick
    }
    process.stdout.write(nume + ' ' + fs.statSync(fisier).size + ' octeți\n');
  }
})().catch((e) => {
  console.error(e);
  process.exit(1);
});
