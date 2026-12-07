/**
 * Runtime-ul compat, wc/v1: paginile noi ale finalizării comenzii și ale adresei din cont (pista L a mutării unui site WooCommerce;
 * docs/MAGAZIN-WC.md, „L. Checkout-ul și contul”). Scris de noi, fără niciun cod de furnizor.
 *
 * Formularele merg la server și fără JavaScript (`POST /api/wc/checkout`, `POST /my-account/edit-address/billing/`); scriptul doar
 * ajută, pe formularele marcate `data-ax-checkout`:
 *  - județul după țară: lista județelor pentru România, câmpul de text pentru altă țară (cel ascuns e și oprit, deci nu se trimite);
 *  - la cupon (aplicat sau scos), valorile scrise în formular se păstrează peste reîncărcarea paginii (sessionStorage, doar în tabul
 *    acesta, șterse la citire);
 *  - acordul cu termenii nebifat: formularul nu pleacă, iar bifa se arată în roșu;
 *  - un singur clic pe „Plasează comanda” (butonul se oprește la trimitere).
 * Fără formular, nu face nimic. O a doua includere nu face nimic.
 */
(function (w, d) {
    'use strict';

    var ax = w.axCompat;
    if (!ax || !ax.versiune || ax.checkoutWc) {
        return;
    }
    var CHEIE = 'ax-wc-checkout';

    function judet(f) {
        var tara = f.querySelector('[data-ax-tara]');
        var lista = f.querySelector('[data-ax-judet-lista]');
        var text = f.querySelector('[data-ax-judet-text]');
        if (!tara || !lista || !text) {
            return;
        }
        var ro = tara.value === 'RO';
        lista.disabled = !ro;
        lista.hidden = !ro;
        text.disabled = ro;
        text.hidden = ro;
        var stea = f.querySelector('[data-ax-judet-obligatoriu]');
        if (stea) {
            stea.hidden = !ro;
        }
    }

    function campuri(f) {
        var r = [];
        var toate = f.elements;
        for (var i = 0; i < toate.length; i++) {
            var c = toate[i];
            if (c.name && c.name !== '_jeton' && c.name !== 'actiune' && c.type !== 'hidden' && c.type !== 'submit' && c.type !== 'password') {
                r.push(c);
            }
        }
        return r;
    }

    function pastreaza(f) {
        var date = {};
        campuri(f).forEach(function (c) {
            date[c.name + (c.disabled ? '|oprit' : '')] = c.type === 'checkbox' ? (c.checked ? '1' : '') : c.value;
        });
        try {
            w.sessionStorage.setItem(CHEIE, JSON.stringify(date));
        } catch (e) {
            // Fără sessionStorage (navigare privată strictă): valorile se pierd la cupon, ca fără JavaScript.
        }
    }

    function reface(f) {
        var text;
        try {
            text = w.sessionStorage.getItem(CHEIE);
            w.sessionStorage.removeItem(CHEIE);
        } catch (e) {
            return;
        }
        if (!text) {
            return;
        }
        var date;
        try {
            date = JSON.parse(text);
        } catch (e2) {
            return;
        }
        campuri(f).forEach(function (c) {
            var k = c.name + (c.disabled ? '|oprit' : '');
            if (!Object.prototype.hasOwnProperty.call(date, k) || c.name === 'billing_state') {
                return;
            }
            if (c.type === 'checkbox') {
                c.checked = date[k] === '1';
            } else {
                c.value = date[k];
            }
        });
        judet(f);
        // Județul după ce țara e pusă (câmpul potrivit e acum pornit).
        campuri(f).forEach(function (c) {
            if (c.name === 'billing_state' && !c.disabled && Object.prototype.hasOwnProperty.call(date, 'billing_state')) {
                c.value = date.billing_state;
            }
        });
    }

    function porneste() {
        var formulare = d.querySelectorAll('form[data-ax-checkout]');
        if (!formulare.length) {
            return;
        }
        Array.prototype.forEach.call(formulare, function (f) {
            judet(f);
            reface(f);
            var tara = f.querySelector('[data-ax-tara]');
            if (tara) {
                tara.addEventListener('change', function () {
                    judet(f);
                });
            }
            f.addEventListener('submit', function (e) {
                var termeni = d.querySelector('input[name="terms"][form="' + f.id + '"]');
                if (termeni && !termeni.checked) {
                    e.preventDefault();
                    var eticheta = termeni.closest('label');
                    if (eticheta) {
                        eticheta.classList.add('ax-wc__bifa--eroare');
                    }
                    termeni.focus();
                    return;
                }
                var buton = d.querySelector('[data-ax-plaseaza][form="' + f.id + '"]');
                if (buton) {
                    w.setTimeout(function () {
                        buton.disabled = true;
                        buton.textContent = 'Se plasează comanda…';
                    }, 0);
                }
            });
            if (f.id) {
                var termeni = d.querySelector('input[name="terms"][form="' + f.id + '"]');
                if (termeni) {
                    termeni.addEventListener('change', function () {
                        var eticheta = termeni.closest('label');
                        if (eticheta && termeni.checked) {
                            eticheta.classList.remove('ax-wc__bifa--eroare');
                        }
                    });
                }
            }
            // Cuponul (aplicat sau scos) reîncarcă pagina: valorile scrise rămân.
            Array.prototype.forEach.call(d.querySelectorAll('.ax-wc__rezumat form'), function (fc) {
                fc.addEventListener('submit', function () {
                    pastreaza(f);
                });
            });
        });
    }

    ax.checkoutWc = { porneste: porneste };
    ax.modul('checkout-wc', 'dom', porneste);
}(window, document));
