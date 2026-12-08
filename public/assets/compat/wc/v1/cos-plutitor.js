/**
 * Runtime-ul compat, wc/v1: coșul plutitor și adăugarea în coș de pe pagina produsului (pista G a mutării unui site WooCommerce;
 * docs/MAGAZIN-WC.md, „G. Magazinul, partea 1”). Scris clean-room, din comportamentul observat pe site-ul live (panoul `fcwc-*` al
 * pluginului de coș plutitor și răspunsurile lui capturate), fără niciun cod de furnizor. Serverul: MagazinWcController
 * (`GET /api/wc/cos-plutitor`, `GET /api/wc/jeton`, `POST /api/wc/cos/<acțiune>`).
 *
 * Paginile capturate au panoul gol (pot sta în cache); la încărcare, scriptul cere coșul și pune numărul și conținutul panoului,
 * construit element cu element din datele serverului (`panou`: rândurile, cupoanele, totalurile, adresele, textele; nimic din text
 * nu devine HTML), în markupul pluginului capturat. Pe pagina cu `.fcwc-floating-cart`:
 *  - butonul `.fcwc-toggle` deschide și închide panoul (clasa `fcwc-open`, `hidden` și `aria-*` ale panoului și ale fundalului,
 *    închiderea întârziată cu durata animației din configurație); `.fcwc-close-panel`, fundalul `.fcwc-overlay` și Esc îl închid;
 *  - `.fcwc-remove-item` scoate rândul (răspunsul are rândul scos: mesajul „Ai eliminat din cos "…", revii?” cu butonul
 *    `.fcwc-undo-link`, 9 secunde), `.fcwc-qty-btn` și `.fcwc-qty-input` schimbă cantitatea (0 = scos);
 *  - trimiterea unui `form.cart` (în afara celor grupate și externe; cu data aleasă a unui produs-eveniment, `wcpc_selected_date`,
 *    pista K) adaugă prin cerere, fără reîncărcare, și deschide panoul (cu
 *    `openOnAdd` din configurație); numărul crește cu animația lui (`fcwc-count-bump`, `fcwc-attention`); evenimentul „add_to_cart”
 *    din răspuns (`ax_eveniment`, pista F) merge la încărcătorul trackerelor (`axCompat.urmarire.eveniment`), care îl trimite doar
 *    după acord;
 *  - o eroare a serverului apare 3,5 secunde în `.fcwc-error-message`, sub antetul panoului.
 * Configurația vine din `fcwcData` (ax-date; doar textele, `openOnAdd`, `panelDuration`); adresa și nonce-ul pluginului nu se folosesc.
 * Cererile care schimbă coșul poartă jetonul sesiunii (`X-WC-Jeton`, luat o dată și luat din nou după un refuz). Numele, prețurile
 * și mesajele intră doar ca text, adresele doar locale (`/…`). Fără panou, scriptul nu face nimic (formularul
 * produsului merge atunci la server, fără JavaScript). Tot aici, ca scriptul inline al WooCommerce: clasa `woocommerce-no-js` a
 * corpului devine `woocommerce-js`. O a doua includere nu face nimic.
 */
(function (w, d) {
    'use strict';

    var ax = w.axCompat;
    if (!ax || !ax.versiune || ax.cosPlutitor) {
        return;
    }

    var API = '/api/wc/';
    var jeton = null;
    var stare = { ultim: 0 };
    var cronometre = {};

    function config() {
        var c = ax.date('fcwcData');
        return c && typeof c === 'object' ? c : {};
    }

    function text(cheie, implicit) {
        var c = config();
        var i = c.i18n && typeof c.i18n === 'object' ? c.i18n : {};
        return typeof i[cheie] === 'string' && i[cheie] !== '' ? i[cheie] : implicit;
    }

    function intreg(v, implicit) {
        var n = parseInt(v, 10);
        return isNaN(n) ? implicit : n;
    }

    function cerereJeton() {
        return w.fetch(API + 'jeton', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (!j || !j.success || !j.data || typeof j.data.jeton !== 'string') {
                    throw new Error(text('requestError', 'Unable to update the cart right now. Please retry.'));
                }
                jeton = j.data.jeton;
                return jeton;
            });
    }

    function trimite(actiune, date, dinNou) {
        var pas = jeton ? Promise.resolve(jeton) : cerereJeton();
        return pas.then(function (j) {
            var f = new w.FormData();
            Object.keys(date).forEach(function (k) {
                f.append(k, String(date[k]));
            });
            return w.fetch(API + 'cos/' + actiune, {
                method: 'POST', credentials: 'same-origin', body: f, headers: { 'X-WC-Jeton': j, 'Accept': 'application/json' }
            });
        }).then(function (r) {
            if (r.status === 403 && !dinNou) {
                jeton = null;
                return trimite(actiune, date, true);
            }
            if (!r.ok && r.status !== 403) {
                throw new Error(text('requestError', 'Unable to update the cart right now. Please retry.'));
            }
            return r.json();
        });
    }

    function cerePlutitor() {
        return w.fetch(API + 'cos-plutitor', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.ok ? r.json() : null; });
    }

    function umfla(cos) {
        var noduri = cos.querySelectorAll('.fcwc-button-count');
        for (var i = 0; i < noduri.length; i++) {
            noduri[i].classList.remove('fcwc-count-bump');
            void noduri[i].offsetWidth;
            noduri[i].classList.add('fcwc-count-bump');
        }
    }

    function atentie(cos) {
        w.clearTimeout(cronometre.atentie);
        cos.classList.remove('fcwc-attention');
        void cos.offsetWidth;
        cos.classList.add('fcwc-attention');
        cronometre.atentie = w.setTimeout(function () {
            cos.classList.remove('fcwc-attention');
        }, 460);
    }

    function seIncarca(cos, da) {
        var c = cos.querySelector('.fcwc-panel-content');
        if (c) {
            c.classList.toggle('fcwc-loading', da);
        }
    }

    function el(tag, clasa, copii) {
        var e = d.createElement(tag);
        if (clasa) {
            e.className = clasa;
        }
        (copii || []).forEach(function (c) {
            if (c !== null && c !== undefined) {
                e.appendChild(typeof c === 'string' ? d.createTextNode(c) : c);
            }
        });
        return e;
    }

    function local(adresa) {
        var a = typeof adresa === 'string' ? adresa : '';
        return /^\/(?!\/)/.test(a) && !/[\s\\]/.test(a) ? a : '#';
    }

    function sir(v) {
        return typeof v === 'string' ? v : '';
    }

    // Un preț ca wc_price în răspunsul pluginului: <span class="woocommerce-Price-amount amount">999 <span class="…Symbol">lei</span></span>.
    function pret(p) {
        p = p && typeof p === 'object' ? p : {};
        var simbol = el('span', 'woocommerce-Price-currencySymbol', [sir(p.simbol)]);
        simbol.setAttribute('dir', 'auto');
        return el('span', 'woocommerce-Price-amount amount', [sir(p.inainte) || null, simbol, sir(p.dupa) || null]);
    }

    function legatura(adresa, clasa, copii) {
        var a = el('a', clasa, copii);
        a.setAttribute('href', local(adresa));
        return a;
    }

    function randPanou(r, t) {
        var cheie = /^[a-f0-9]{32}$/.test(sir(r.cheie)) ? r.cheie : '';
        var media = el('div', 'fcwc-cart-item-media');
        if (r.imagine && typeof r.imagine === 'object') {
            var img = el('img', 'attachment-woocommerce_thumbnail size-woocommerce_thumbnail');
            img.setAttribute('width', String(intreg(r.imagine.latime, 0)));
            img.setAttribute('height', String(intreg(r.imagine.inaltime, 0)));
            img.setAttribute('src', local(r.imagine.src));
            img.setAttribute('alt', sir(r.nume));
            img.setAttribute('loading', 'lazy');
            media.appendChild(legatura(r.adresa, '', [img]));
        }
        var eticheta = el('label', 'screen-reader-text', [sir(t.cantitate)]);
        eticheta.setAttribute('for', 'fcwc-qty-' + cheie);
        var sterge = el('button', 'fcwc-remove-item', [sir(t.elimina)]);
        sterge.type = 'button';
        sterge.setAttribute('data-cart-item-key', cheie);
        sterge.setAttribute('aria-label', sir(t.elimina_eticheta));
        var control = el('div', 'fcwc-cart-item-controls', [eticheta, el('div', 'fcwc-qty-box fcwc-qty-box-input-only'), sterge]);
        control.setAttribute('data-cart-item-key', cheie);
        var principal = el('div', 'fcwc-cart-item-main', [el('p', 'fcwc-cart-item-title', [legatura(r.adresa, '', [sir(r.nume)])]),
            el('p', 'fcwc-cart-item-price', [pret(r.pret)]), control]);
        var li = el('li', 'fcwc-cart-item', [media, principal, el('div', 'fcwc-cart-item-subtotal', [pret(r.subtotal)])]);
        li.setAttribute('data-cart-item-key', cheie);
        return li;
    }

    function rezumat(clasa, eticheta, valoare) {
        return el('div', 'fcwc-summary-row' + (clasa ? ' ' + clasa : ''), [el('span', '', [eticheta]), valoare]);
    }

    // Conținutul panoului (`.fcwc-panel-content`), ca răspunsul `get_cart_floating` al pluginului capturat.
    function panou(p) {
        var f = d.createDocumentFragment();
        p = p && typeof p === 'object' ? p : {};
        var t = p.texte && typeof p.texte === 'object' ? p.texte : {};
        var randuri = Array.isArray(p.randuri) ? p.randuri : [];
        if (!randuri.length) {
            f.appendChild(el('div', 'fcwc-empty-state', [el('p', '', [sir(t.gol)])]));
            return f;
        }
        f.appendChild(el('ul', 'fcwc-cart-items', randuri.map(function (r) { return randPanou(r && typeof r === 'object' ? r : {}, t); })));
        var rows = [rezumat('', sir(t.subtotal), el('span', 'fcwc-subtotal-amount', [pret(p.subtotal)]))];
        (Array.isArray(p.cupoane) ? p.cupoane : []).forEach(function (c) {
            rows.push(rezumat('', sir(t.cupon) + ' ' + sir(c && c.cod), el('span', '', ['-', pret(c && c.suma)])));
        });
        rows.push(rezumat('fcwc-summary-row-total', sir(t.total), el('span', '', [pret(p.total)])));
        f.appendChild(el('div', 'fcwc-summary', rows));
        f.appendChild(el('div', 'fcwc-panel-actions', [legatura(p.cos, 'fcwc-button fcwc-button-secondary', [sir(t.cos)]),
            legatura(p.checkout, 'fcwc-button fcwc-button-primary', [sir(t.checkout)])]));
        return f;
    }

    function aplicaDate(cos, date) {
        if (!date || typeof date !== 'object') {
            return;
        }
        var n = intreg(date.count, 0);
        var noduri = cos.querySelectorAll('.fcwc-button-count');
        for (var i = 0; i < noduri.length; i++) {
            noduri[i].textContent = String(n);
        }
        if (stare.ultim !== n) {
            umfla(cos);
            if (n > stare.ultim) {
                atentie(cos);
            }
        }
        stare.ultim = n;
        if (date.panou && typeof date.panou === 'object') {
            var c = cos.querySelector('.fcwc-panel-content');
            if (c) {
                while (c.firstChild) {
                    c.removeChild(c.firstChild);
                }
                c.appendChild(panou(date.panou));
            }
        }
    }

    function deschide(cos, da) {
        var panou = cos.querySelector('.fcwc-panel');
        var fundal = cos.querySelector('.fcwc-overlay');
        var buton = cos.querySelector('.fcwc-toggle');
        if (!panou || !fundal || !buton) {
            return;
        }
        w.clearTimeout(cronometre.inchidere);
        if (da) {
            panou.hidden = false;
            fundal.hidden = false;
            panou.setAttribute('aria-hidden', 'false');
            buton.setAttribute('aria-expanded', 'true');
            w.requestAnimationFrame(function () {
                cos.classList.add('fcwc-open');
            });
            return;
        }
        cos.classList.remove('fcwc-open');
        panou.setAttribute('aria-hidden', 'true');
        buton.setAttribute('aria-expanded', 'false');
        cronometre.inchidere = w.setTimeout(function () {
            if (!cos.classList.contains('fcwc-open')) {
                panou.hidden = true;
                fundal.hidden = true;
            }
        }, intreg(config().panelDuration, 280));
    }

    function mesaj(cos, clasa, continut, durata) {
        var p = cos.querySelector('.' + clasa);
        if (!p) {
            p = d.createElement('p');
            p.className = clasa;
            var antet = cos.querySelector('.fcwc-panel-header');
            if (antet) {
                antet.insertAdjacentElement('afterend', p);
            } else {
                cos.insertAdjacentElement('afterbegin', p);
            }
        }
        p.textContent = '';
        continut(p);
        p.hidden = false;
        w.clearTimeout(cronometre[clasa]);
        cronometre[clasa] = w.setTimeout(function () {
            p.hidden = true;
        }, durata);
    }

    function eroare(cos, text0) {
        mesaj(cos, 'fcwc-error-message', function (p) {
            p.textContent = text0 || text('requestError', 'Unable to update the cart right now. Please retry.');
        }, 3500);
    }

    function ascundeAnulare(cos) {
        var p = cos.querySelector('.fcwc-undo-message');
        if (p) {
            w.clearTimeout(cronometre['fcwc-undo-message']);
            p.hidden = true;
            p.textContent = '';
        }
    }

    function anulare(cos, scos) {
        var cheie = scos && scos.cart_item_key ? String(scos.cart_item_key) : '';
        var nume = scos && scos.product_name ? String(scos.product_name).trim() : '';
        if (!cheie || !nume) {
            return;
        }
        mesaj(cos, 'fcwc-undo-message', function (p) {
            p.appendChild(d.createTextNode(text('undoRemovePrefix', 'Ai eliminat din cos') + ' "' + nume + '", '));
            var b = d.createElement('button');
            b.type = 'button';
            b.className = 'fcwc-undo-link';
            b.setAttribute('data-cart-item-key', cheie);
            b.textContent = text('undoRemoveAction', 'revii?');
            p.appendChild(b);
        }, 9000);
    }

    function actiune(cos, nume, date, dupa) {
        seIncarca(cos, true);
        return trimite(nume, date).then(function (r) {
            if (!r || !r.success) {
                throw new Error(r && r.data && r.data.message ? r.data.message : text('requestError', 'Unable to update the cart right now. Please retry.'));
            }
            aplicaDate(cos, r.data);
            if (dupa) {
                dupa(r.data);
            }
        }).catch(function (e) {
            eroare(cos, e && e.message);
            if (nume === 'cantitate') {
                improspateaza(cos);
            }
        }).then(function () {
            seIncarca(cos, false);
        });
    }

    function improspateaza(cos) {
        cerePlutitor().then(function (r) {
            if (r && r.success) {
                aplicaDate(cos, r.data);
            }
        }).catch(function () {
            // O împrospătare care nu merge nu întrerupe pagina.
        });
    }

    function cheiaRandului(nod, cos) {
        var rand = nod.closest('.fcwc-cart-item') || nod.closest('[data-cart-item-key]');
        var control = nod.closest('.fcwc-cart-item-controls') || rand || cos;
        var camp = control ? control.querySelector('.fcwc-qty-input') : null;
        if (!camp && rand) {
            camp = rand.querySelector('.fcwc-qty-input');
        }
        var cheie = nod.getAttribute('data-cart-item-key') || (camp ? camp.getAttribute('data-cart-item-key') : '') || (rand ? rand.getAttribute('data-cart-item-key') : '');
        return { cheie: /^[a-f0-9]{32}$/.test(cheie || '') ? cheie : '', camp: camp };
    }

    function formular(f) {
        var buton = f.querySelector('input[name="add-to-cart"], button[name="add-to-cart"]');
        var id = buton && buton.value ? intreg(buton.value, 0) : 0;
        if (!id) {
            var campId = f.querySelector('input[name="product_id"]');
            id = campId ? intreg(campId.value, 0) : 0;
        }
        if (!id) {
            return null;
        }
        var cant = f.querySelector('input[name="quantity"]');
        var r = { product_id: id, quantity: cant ? Math.max(1, intreg(cant.value, 1)) : 1 };
        // Pista K: data aleasă a unui produs-eveniment (lista „wcpc_selected_date” a formularului); serverul o verifică.
        var data = f.querySelector('select[name="wcpc_selected_date"]');
        if (data) {
            r.wcpc_selected_date = String(data.value || '');
        }
        return r;
    }

    function porneste() {
        var cos = d.querySelector('.fcwc-floating-cart');
        if (!cos) {
            return;
        }
        var numar = cos.querySelector('.fcwc-button-count');
        stare.ultim = numar ? intreg(numar.textContent, 0) : 0;

        d.addEventListener('click', function (e) {
            var t = e.target && e.target.closest ? e.target : null;
            if (!t) {
                return;
            }
            if (t.closest('.fcwc-toggle')) {
                deschide(cos, !cos.classList.contains('fcwc-open'));
                return;
            }
            if (t.closest('.fcwc-close-panel') || t.closest('.fcwc-overlay')) {
                deschide(cos, false);
                return;
            }
            var anula = t.closest('.fcwc-undo-link');
            if (anula) {
                e.preventDefault();
                var k = anula.getAttribute('data-cart-item-key');
                if (k && /^[a-f0-9]{32}$/.test(k)) {
                    actiune(cos, 'restaureaza', { cart_item_key: k }, function () { ascundeAnulare(cos); });
                }
                return;
            }
            var bc = t.closest('.fcwc-qty-btn');
            if (bc) {
                e.preventDefault();
                var x = cheiaRandului(bc, cos);
                if (!x.camp || !x.cheie) {
                    eroare(cos, '');
                    return;
                }
                var urmator = Math.max(0, intreg(x.camp.value, 0) + (bc.classList.contains('fcwc-qty-increase') ? 1 : -1));
                x.camp.value = String(urmator);
                actiune(cos, 'cantitate', { cart_item_key: x.cheie, quantity: urmator }, function (r) {
                    if (r && r.removed_item) {
                        anulare(cos, r.removed_item);
                    } else {
                        ascundeAnulare(cos);
                    }
                });
                return;
            }
            var sterge = t.closest('.fcwc-remove-item');
            if (sterge) {
                e.preventDefault();
                var cheie = sterge.getAttribute('data-cart-item-key');
                if (cheie && /^[a-f0-9]{32}$/.test(cheie)) {
                    actiune(cos, 'sterge', { cart_item_key: cheie }, function (r) {
                        if (r && r.removed_item) {
                            anulare(cos, r.removed_item);
                        } else {
                            ascundeAnulare(cos);
                        }
                    });
                }
            }
        });

        d.addEventListener('change', function (e) {
            var camp = e.target && e.target.closest ? e.target.closest('.fcwc-qty-input') : null;
            if (!camp) {
                return;
            }
            var cheie = camp.getAttribute('data-cart-item-key');
            if (!cheie || !/^[a-f0-9]{32}$/.test(cheie)) {
                return;
            }
            w.clearTimeout(cronometre['cant-' + cheie]);
            cronometre['cant-' + cheie] = w.setTimeout(function () {
                actiune(cos, 'cantitate', { cart_item_key: cheie, quantity: Math.max(0, intreg(camp.value, 1)) }, function (r) {
                    if (r && r.removed_item) {
                        anulare(cos, r.removed_item);
                    } else {
                        ascundeAnulare(cos);
                    }
                });
            }, 300);
        });

        d.addEventListener('submit', function (e) {
            var f = e.target && e.target.closest ? e.target.closest('form.cart') : null;
            if (!f || f.classList.contains('grouped_form') || f.classList.contains('cart-external')) {
                return;
            }
            var date = formular(f);
            if (!date) {
                return;
            }
            e.preventDefault();
            actiune(cos, 'adauga', date, function (r) {
                // Pista F: „add_to_cart” pentru Google (încărcătorul trackerelor îl trimite doar după acordul pentru cookie-uri).
                if (r && r.ax_eveniment && ax.urmarire && typeof ax.urmarire.eveniment === 'function') {
                    ax.urmarire.eveniment(r.ax_eveniment.name, r.ax_eveniment.params);
                }
                ascundeAnulare(cos);
                if (String(config().openOnAdd) === '1' || config().openOnAdd === true) {
                    deschide(cos, true);
                }
            });
        });

        d.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && cos.classList.contains('fcwc-open')) {
                deschide(cos, false);
            }
        });

        improspateaza(cos);
    }

    function clasaJs() {
        var b = d.body;
        if (b && /\bwoocommerce-no-js\b/.test(b.className)) {
            b.className = b.className.replace(/\bwoocommerce-no-js\b/, 'woocommerce-js');
        }
    }

    ax.cosPlutitor = { porneste: porneste, panou: panou };
    ax.modul('woocommerce-js', 'imediat', clasaJs);
    ax.modul('cos-plutitor', 'dom', porneste);
}(window, document));
