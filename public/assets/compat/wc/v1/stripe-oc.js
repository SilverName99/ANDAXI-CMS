/**
 * Runtime-ul compat, wc/v1: plata cu cardul pe pagina plății comenzii (pista H a mutării unui site WooCommerce; docs/MAGAZIN-WC.md,
 * „H. Plata Stripe”). Scris de noi, fără niciun cod de furnizor. Singurul modul care încarcă Stripe.js, și doar pe pagina cu
 * `[data-ax-wc-stripe]` (sub `/checkout/…`, unde CSP-ul site-ului primește sursele Stripe: CspSite::extensie).
 *
 * Pe `[data-ax-wc-stripe]`:
 *  1. cere sesiunea comenzii (`POST` la `data-adresa`, cu numărul, cheia și nonce-ul paginii): primește `clientSecret` și
 *     Stripe.js-ul potrivit sesiunii (`stripeJs`: cel versionat pentru sesiunile noi, v3 pentru cele vechi);
 *  2. încarcă Stripe.js (o singură dată) și montează formularul încorporat în `[data-ax-wc-stripe-formular]`, cu
 *     `createEmbeddedCheckoutPage` (ori `initEmbeddedCheckout`, numele vechi); Stripe trimite singur la pagina de mulțumire;
 *  3. cât formularul merge, ascunde formularul de rezervă (`[data-ax-wc-stripe-pagina]`: plata pe pagina Stripe), care rămâne
 *     dacă ceva nu merge, cu un mesaj.
 * O comandă deja plătită (răspunsul 409 cu `adresa`) duce la pagina ei de mulțumire. Fără element, nu face nimic. O a doua
 * includere nu face nimic.
 */
(function (w, d) {
    'use strict';

    var ax = w.axCompat;
    if (!ax || !ax.versiune || ax.stripeOc) {
        return;
    }
    var incarcari = {};

    function incarcaScript(src) {
        if (!incarcari[src]) {
            incarcari[src] = new Promise(function (gata, gresit) {
                var s = d.createElement('script');
                s.src = src;
                s.async = true;
                s.onload = function () { gata(); };
                s.onerror = function () { gresit(new Error('Stripe.js nu s-a încărcat')); };
                d.head.appendChild(s);
            });
        }
        return incarcari[src];
    }

    function stare(el, text, eroare) {
        var p = el.querySelector('[data-ax-wc-stripe-stare]');
        if (!p) {
            return;
        }
        p.textContent = text;
        p.hidden = text === '';
        p.className = 'ax-wc__mesaj ' + (eroare ? 'ax-wc__mesaj--eroare' : 'ax-wc__mesaj--info');
    }

    function rezerva(el, vizibila) {
        var f = el.querySelector('[data-ax-wc-stripe-pagina]');
        if (f) {
            f.hidden = !vizibila;
        }
    }

    function cereSesiunea(el) {
        var corp = new URLSearchParams();
        corp.set('comanda', el.getAttribute('data-comanda') || '');
        corp.set('key', el.getAttribute('data-key') || '');
        corp.set('jeton', el.getAttribute('data-jeton') || '');
        return w.fetch(el.getAttribute('data-adresa') || '/api/wc/stripe/sesiune', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
            body: corp.toString()
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (j) {
                if (j && j.platita && j.adresa) {
                    w.location.assign(j.adresa);
                    throw new Error('platita');
                }
                if (!r.ok || !j || !j.success || !j.clientSecret) {
                    throw new Error((j && j.mesaj) || 'Plata nu a putut fi pornită.');
                }
                return j;
            });
        });
    }

    function porneste(el) {
        if (el.getAttribute('data-ax-pornit') === '1') {
            return;
        }
        el.setAttribute('data-ax-pornit', '1');
        var loc = el.querySelector('[data-ax-wc-stripe-formular]');
        var cheie = el.getAttribute('data-cheie') || '';
        if (!loc || cheie === '' || !w.fetch || !w.Promise) {
            return;
        }
        rezerva(el, false);
        stare(el, 'Se încarcă formularul de plată…', false);
        cereSesiunea(el).then(function (j) {
            return incarcaScript(j.stripeJs).then(function () {
                if (typeof w.Stripe !== 'function') {
                    throw new Error('Stripe.js nu s-a încărcat');
                }
                var stripe = w.Stripe(cheie, { locale: 'ro' });
                var cere = function () { return Promise.resolve(j.clientSecret); };
                var creeaza = typeof stripe.createEmbeddedCheckoutPage === 'function' ? stripe.createEmbeddedCheckoutPage
                    : stripe.initEmbeddedCheckout;
                if (typeof creeaza !== 'function') {
                    throw new Error('Stripe.js nu are formularul încorporat');
                }
                return Promise.resolve(creeaza.call(stripe, { fetchClientSecret: cere })).then(function (formular) {
                    formular.mount(loc);
                    stare(el, '', false);
                });
            });
        }).catch(function (e) {
            if (e && e.message === 'platita') {
                return;
            }
            stare(el, (e && e.message && e.message.indexOf('Stripe.js') === -1 ? e.message + ' ' : '')
                + 'Poți plăti și pe pagina Stripe, cu butonul de mai jos.', true);
            rezerva(el, true);
        });
    }

    function pornesteTot() {
        var lista = d.querySelectorAll('[data-ax-wc-stripe]');
        for (var i = 0; i < lista.length; i++) {
            porneste(lista[i]);
        }
    }

    ax.stripeOc = { porneste: pornesteTot };
    ax.modul('stripe-oc', 'dom', pornesteTot);
}(window, document));
