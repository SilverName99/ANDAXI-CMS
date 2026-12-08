// Măsurarea unei zone a paginii, la fereastra de acum (scenariile de interacțiune, scenarii/interactiuni.cjs; pista N, N2): pentru
// elementele vizibile ale zonei (selectorul din configurație) cutiile, câteva proprietăți calculate și captura zonei (decupată),
// în aceeași formă ca un pas al baleiajului antetului (scenarii/baleiaj.cjs), ca compara.cjs să le compare cu aceeași sondă
// (geometrie, stil și pixeli, pas cu pas). Elementele din măști (closest) poartă m:1 și nu se compară; dreptunghiurile lor mascază
// pixelii decupajului.

'use strict';

const PROPRIETATI = ['display', 'position', 'top', 'left', 'width', 'height', 'margin-left', 'margin-right', 'padding-left', 'padding-right',
    'font-size', 'line-height', 'color', 'background-color', 'opacity', 'visibility', 'z-index', 'flex-direction', 'flex-wrap', 'justify-content', 'transform'];

/** Un pas: { w, h, sw, el, decupaj, masti, ecran } sau { w, h, lipsa: true } dacă zona nu e în pagină. */
async function masoara(page, depozit, sel, masti, inaltimeDecupaj) {
    const v = page.viewportSize() || { width: 0, height: 0 };
    await page.evaluate(() => new Promise((g) => requestAnimationFrame(() => requestAnimationFrame(g))));
    const d = await page.evaluate(({ sel, prop, masti }) => {
        const rad = document.querySelector(sel);
        if (!rad || rad.getClientRects().length === 0) { return null; }
        const cheie = (el) => {
            const parti = [];
            for (let e = el; e && e !== rad.parentElement; e = e.parentElement) {
                let i = 1;
                for (let f = e.previousElementSibling; f; f = f.previousElementSibling) { if (f.tagName === e.tagName) { i++; } }
                parti.unshift(e.tagName.toLowerCase() + ':' + i);
            }
            return parti.join('>');
        };
        const rot = (x) => String(x).replace(/(-?\d*\.?\d+)px/g, (_, n) => Math.round(parseFloat(n)) + 'px');
        const r0 = rad.getBoundingClientRect();
        const sm = masti.length ? masti.join(', ') : null;
        const el = [rad, ...rad.querySelectorAll('*')].filter((e) => e.getClientRects().length > 0).map((e) => {
            const r = e.getBoundingClientRect();
            const cs = getComputedStyle(e);
            const x = { k: cheie(e), g: [Math.round((r.x + scrollX) * 10) / 10, Math.round((r.y + scrollY) * 10) / 10, Math.round(r.width * 10) / 10, Math.round(r.height * 10) / 10], v: prop.map((p) => rot(cs.getPropertyValue(p))) };
            if (sm) { try { if (e.closest(sm)) { x.m = 1; } } catch (err) { /* selector greșit: nemascat */ } }
            return x;
        });
        const zone = [];
        if (sm) { try { for (const e of rad.querySelectorAll(sm)) { for (const r of e.getClientRects()) { zone.push([r.x + scrollX, r.y + scrollY, r.width, r.height]); } } } catch (err) { /* idem */ } }
        return { el, zone, cutie: [r0.x + scrollX, r0.y + scrollY, r0.width, r0.height], sw: document.documentElement.scrollWidth };
    }, { sel, prop: PROPRIETATI, masti: masti || [] });
    if (!d) { return { w: v.width, h: v.height, lipsa: true }; }
    const sus = Math.max(0, d.cutie[1]);
    const stanga = Math.max(0, Math.floor(d.cutie[0]));
    const clip = { x: stanga, y: sus, width: Math.max(1, Math.min(Math.ceil(d.cutie[2]), v.width - stanga)), height: Math.max(1, Math.min(Math.ceil(d.cutie[3]), inaltimeDecupaj || 900)) };
    const png = await page.screenshot({ clip, animations: 'disabled', caret: 'hide', fullPage: true });
    return { w: v.width, h: v.height, sw: d.sw, el: d.el, decupaj: [clip.x, clip.y, clip.width, clip.height], masti: d.zone.map((z) => [z[0] - clip.x, z[1] - clip.y, z[2], z[3]]), ecran: depozit.puneOcteti(png, '.png') };
}

module.exports = { PROPRIETATI, masoara };
