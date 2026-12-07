#!/usr/bin/env node
/**
 * Pista H (docs/MAGAZIN-WC.md, „H. Plata Stripe”): pagina plății unei comenzi într-un browser adevărat, cu Stripe.js-ul fals
 * (tools/dev/lib/stripe-js-fals.js, servit de server cu APP_ENV=local și CMS_DEV_STRIPE_JS_FALS=1). Chemat de
 * tools/dev/test-magazin-wc.php; nimic nu pleacă spre Stripe (orice cerere spre altă gazdă decât serverul de probă e oprită).
 *
 *   CMS_DEV_URL=http://127.0.0.1:<port> CMS_DEV_PAGINA=/checkout/order-pay/… CMS_DEV_REZULTAT=<fișier.json> node tools/dev/stripe-oc-browser.cjs
 *
 * Cu CMS_DEV_FARA_JS=1, browserul nu rulează JavaScript: apasă butonul formularului de rezervă și scrie în `navigat` adresa spre care
 * a plecat (pagina Stripe; cererea e oprită, ca orice altă gazdă), ori gol dacă nu a plecat nicăieri (de pildă oprită de CSP).
 *
 * Scrie în CMS_DEV_REZULTAT: `montat` (formularul fals montat în [data-ax-wc-stripe-formular]), `secret` (secretul cu care s-a
 * montat), `cheie` (cheia publică dată lui Stripe()), `rezervaAscunsa` (formularul „pe pagina Stripe”), `mesaj` (textul stării),
 * `cereri` (cererile paginii spre /api/wc/stripe/*), `erori` (erorile JavaScript și ale consolei, încălcările CSP), `straine`
 * (cererile spre alte gazde, oprite).
 */
'use strict';

const fs = require('fs');
const { chromium } = require('playwright');

const baza = String(process.env.CMS_DEV_URL || '').replace(/\/+$/, '');
const pagina = String(process.env.CMS_DEV_PAGINA || '/');
const fisier = String(process.env.CMS_DEV_REZULTAT || '');
const faraJs = process.env.CMS_DEV_FARA_JS === '1';

(async () => {
    const rezultat = { montat: false, secret: '', cheie: '', rezervaAscunsa: null, mesaj: '', cereri: [], erori: [], straine: [], navigat: '' };
    const browser = await chromium.launch();
    try {
        const context = await browser.newContext({ javaScriptEnabled: !faraJs });
        const p = await context.newPage();
        const gazda = new URL(baza).host;
        await p.route('**/*', (ruta) => {
            const u = new URL(ruta.request().url());
            if (u.host !== gazda) {
                rezultat.straine.push(u.origin + u.pathname);
                return ruta.abort();
            }
            if (u.pathname.startsWith('/api/wc/stripe/')) {
                rezultat.cereri.push(ruta.request().method() + ' ' + u.pathname);
            }
            return ruta.continue();
        });
        p.on('pageerror', (e) => rezultat.erori.push('pageerror: ' + e.message));
        p.on('console', (m) => {
            if (m.type() === 'error') {
                rezultat.erori.push('console: ' + m.text());
            }
        });
        await p.goto(baza + pagina, { waitUntil: 'load' });
        if (faraJs) {
            const plecare = p.waitForEvent('request', { predicate: (r) => new URL(r.url()).host !== gazda, timeout: 10000 })
                .then((r) => r.url()).catch(() => '');
            await p.click('[data-ax-wc-stripe-pagina] button');
            rezultat.navigat = await plecare;
            rezultat.rezervaAscunsa = false;
            fs.writeFileSync(fisier, JSON.stringify(rezultat));
            return;
        }
        await p.waitForFunction(() => {
            const el = document.querySelector('[data-ax-wc-stripe]');
            if (!el) {
                return true;
            }
            const stare = el.querySelector('[data-ax-wc-stripe-stare]');
            return !!el.querySelector('[data-stripe-fals="formular"]') || (stare && !stare.hidden && stare.className.indexOf('eroare') !== -1);
        }, null, { timeout: 15000 }).catch(() => {});
        Object.assign(rezultat, await p.evaluate(() => {
            const el = document.querySelector('[data-ax-wc-stripe]');
            const f = el ? el.querySelector('[data-stripe-fals="formular"]') : null;
            const loc = el ? el.querySelector('[data-ax-wc-stripe-formular]') : null;
            const rezerva = el ? el.querySelector('[data-ax-wc-stripe-pagina]') : null;
            const stare = el ? el.querySelector('[data-ax-wc-stripe-stare]') : null;
            return {
                montat: !!f && !!loc && loc.contains(f),
                secret: f ? f.getAttribute('data-client-secret') || '' : '',
                cheie: String(window.__stripeFalsCheie || ''),
                rezervaAscunsa: rezerva ? rezerva.hidden : null,
                mesaj: stare && !stare.hidden ? stare.textContent.trim() : ''
            };
        }));
    } catch (e) {
        rezultat.erori.push('script: ' + (e && e.message ? e.message : String(e)));
    } finally {
        await browser.close();
    }
    fs.writeFileSync(fisier, JSON.stringify(rezultat));
})();
