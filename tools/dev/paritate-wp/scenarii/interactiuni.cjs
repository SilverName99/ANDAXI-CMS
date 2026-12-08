// Scenariile de interacțiune ale comparației vizuale (pista N, N2; docs/MAGAZIN-WC.md, „N. Comparația site vechi – site nou”):
// după încărcarea și măsurarea capturii, câțiva pași (clic, așteptare, tastă), apoi zona deschisă măsurată ca un pas al baleiajului
// (lib/zona.cjs: cutiile, stilurile, pixelii decupajului), comparată de compara.cjs cu aceleași sonde (geometrie, stil, pixeli).
// Modulul exportă și baleiajul, deci o configurație îl dă singur în `captura.scenarii`.
//
//   - `meniu-mobil`: meniul de telefon deschis (butonul hamburger), pe referință și pe candidat;
//   - `calendar`: fereastra calendarului de evenimente (o zi cu eveniment), pe referință și pe candidat;
//   - `cos-plutitor`: coșul plutitor cu un produs adăugat, DOAR pe candidat (decizia 9 a proprietarului: pe site-ul vechi nu se
//     pune nimic în coș). Pe referință scenariul nu face nimic („doar candidat”); pe candidat rulează într-un context al lui, fără
//     rețeaua harness-ului (care nu trimite cookie-uri și ține răspunsurile în cache: coșul are nevoie de sesiunea site-ului nou),
//     doar pe o oglindă locală (127.0.0.1, localhost) și doar spre originea ei, orice altă cerere abortată. Rezultatul lui se judecă
//     singur, după `verificari` (zona deschisă, elementele cerute, textele), nu față de referință.
//
// Configurația, în `captura.interactiuni` din paritate.json (exemplu: site-uri/ateliere/paritate.exemplu.json):
//   "interactiuni": { "<nume>": { "pasi": [{ "clic": "<selector>" } | { "hover": "<selector>" } | { "asteapta": "<selector>" } | { "tasta": "Escape" }
//                                           | { "pauza_ms": 300 }],
//                                 "zona": "<selectorul zonei deschise>", "masti": ["<selector>", …], "inaltime_decupaj": 900,
//                                 "verificari": [{ "selector": "<s>", "minim": 1, "text": "<un text în el>" }], "doar_candidat": false } }
// Pe referință un pas `clic` nu atinge un link, un buton de trimitere sau un câmp de formular (nimic nu pleacă spre site-ul vechi
// decât GET-urile pe care le face deja pagina), iar o navigare pornită din pagină e abortată: un scenariu care ar schimba ceva pe
// site-ul vechi se oprește cu eroare.

'use strict';

const { baleiaj } = require('./baleiaj.cjs');
const Z = require('../lib/zona.cjs');
const P = require('../lib/profiluri.cjs');

const LOCAL = /^https?:\/\/(127\.0\.0\.1|localhost|\[::1\])(:\d+)?$/;

async function pasi(page, lista, peReferinta) {
    for (const p of lista || []) {
        if (p.clic) {
            const el = page.locator(p.clic).first();
            await el.waitFor({ state: 'visible', timeout: 10000 });
            if (peReferinta) {
                const periculos = await el.evaluate((e) => !!e.closest('a[href], form, button[type="submit"], input, select, textarea, [formaction]'));
                if (periculos) { throw new Error('pe referință nu dau clic pe un link, un formular sau un câmp (' + p.clic + ')'); }
            }
            await el.click({ timeout: 10000 });
        } else if (p.hover) {
            // trecerea mouse-ului (fereastra calendarului pe desktop): nimic trimis, deci voie și pe un link al referinței
            const el = page.locator(p.hover).first();
            await el.waitFor({ state: 'visible', timeout: 10000 });
            await el.hover({ timeout: 10000 });
        } else if (p.asteapta) {
            await page.locator(p.asteapta).first().waitFor({ state: 'visible', timeout: 10000 });
        } else if (p.tasta) {
            await page.keyboard.press(p.tasta);
        } else if (p.pauza_ms) {
            await page.waitForTimeout(Number(p.pauza_ms));
        } else {
            throw new Error('pas necunoscut: ' + JSON.stringify(p));
        }
        await page.waitForTimeout(Number(p.dupa_ms || 150));
    }
}

async function verifica(page, lista) {
    const rez = [];
    for (const v of lista || []) {
        const r = await page.evaluate(({ selector, text }) => {
            const el = [...document.querySelectorAll(selector)].filter((e) => e.getClientRects().length > 0);
            return { n: el.length, text: text ? el.some((e) => (e.textContent || '').replace(/\s+/g, ' ').includes(text)) : true };
        }, { selector: v.selector, text: v.text || '' }).catch((e) => ({ n: 0, text: false, eroare: String(e.message || e).slice(0, 200) }));
        const ok = r.n >= (v.minim === undefined ? 1 : Number(v.minim)) && r.text;
        rez.push({ selector: v.selector, minim: v.minim === undefined ? 1 : v.minim, text: v.text || null, gasite: r.n, ok, ...(r.eroare ? { eroare: r.eroare } : {}) });
    }
    return rez;
}

function interactiune(nume) {
    return async function (page, u) {
        const cfg = (u.c.interactiuni || {})[nume];
        if (!cfg || !cfg.zona) { throw new Error('interacțiunea „' + nume + '” lipsește din configurație (captura.interactiuni.' + nume + '.zona)'); }
        const peReferinta = u.c.rol === 'referinta';
        const baza = { tip: 'zona', interactiune: nume, selector: cfg.zona, proprietati: Z.PROPRIETATI };
        if (cfg.doar_candidat) {
            if (peReferinta) { return { ...baza, doar_candidat: true, sarit: 'referința (site-ul vechi): nimic pus în coș' }; }
            const origine = new URL(u.c.site).origin;
            if (!LOCAL.test(origine)) { return { ...baza, doar_candidat: true, eroare: 'doar pe o oglindă locală a site-ului nou (127.0.0.1 sau localhost), nu pe ' + origine }; }
            // Browserul harness-ului are un proxy mort (nimic nu pleacă singur); contextul acesta ocolește proxy-ul doar spre oglinda locală.
            const ctx = await u.browser.newContext({ ...P.optiuniContext(u.profil, u.fereastra, u.c.optiuni_context),
                proxy: { server: 'http://127.0.0.1:9', bypass: '127.0.0.1,localhost,[::1]' } });
            await ctx.route('**/*', (r) => {
                let o = '';
                try { o = new URL(r.request().url()).origin; } catch (e) { /* adresă de date */ }
                return o === origine || /^(data|blob):/.test(r.request().url()) ? r.continue() : r.abort('blockedbyclient');
            });
            try {
                const p2 = await ctx.newPage();
                await p2.goto(new URL(u.item.cale, u.c.site).href, { waitUntil: 'load', timeout: 60000 });
                await pasi(p2, cfg.pasi, false);
                const pas = await Z.masoara(p2, u.depozit, cfg.zona, cfg.masti || [], cfg.inaltime_decupaj);
                return { ...baza, doar_candidat: true, pasi: [pas], verificari: await verifica(p2, cfg.verificari) };
            } finally {
                await ctx.close().catch(() => {});
            }
        }
        // Pe referință: nicio navigare pornită de scenariu (un clic greșit nu duce nicăieri pe site-ul vechi).
        const paza = (r) => (peReferinta && r.request().isNavigationRequest() && r.request().frame() === page.mainFrame() ? r.abort('blockedbyclient') : r.fallback());
        await page.route('**/*', paza);
        try {
            await pasi(page, cfg.pasi, peReferinta);
            const pas = await Z.masoara(page, u.depozit, cfg.zona, cfg.masti || [], cfg.inaltime_decupaj);
            return { ...baza, pasi: [pas], verificari: await verifica(page, cfg.verificari) };
        } finally {
            await page.unroute('**/*', paza).catch(() => {});
        }
    };
}

module.exports = { baleiaj, 'meniu-mobil': interactiune('meniu-mobil'), calendar: interactiune('calendar'), 'cos-plutitor': interactiune('cos-plutitor'), interactiune };
