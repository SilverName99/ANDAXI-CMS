/**
 * Runtime-ul compat, wc/v1: pagina coșului (pista G a mutării unui site WooCommerce; docs/MAGAZIN-WC.md, „G. Magazinul, partea 1”).
 * Scris clean-room, din comportamentul observat al coșului WooCommerce, fără niciun cod de furnizor.
 *
 * Formularul coșului (`form.woocommerce-cart-form`, regiunea `wc:cos_produse`) merge la server fără JavaScript (`POST /cos`: „Aplică
 * cuponul”, „Actualizează coșul”; legăturile „×” și „Anulezi?”: `GET /cos/?remove_item=…`, `?undo_item=…`); scriptul face doar ce
 * face și coșul WooCommerce înainte de o schimbare: butonul „Actualizează coșul” e oprit (`disabled`, `aria-disabled`) până când o
 * cantitate se schimbă. Fără formular, nu face nimic. O a doua includere nu face nimic.
 */
(function (w, d) {
    'use strict';

    var ax = w.axCompat;
    if (!ax || !ax.versiune || ax.cosPagina) {
        return;
    }

    function buton(f) {
        return f.querySelector('button[name="update_cart"], input[name="update_cart"]');
    }

    function porneste() {
        var formulare = d.querySelectorAll('form.woocommerce-cart-form');
        if (!formulare.length) {
            return;
        }
        for (var i = 0; i < formulare.length; i++) {
            var b = buton(formulare[i]);
            if (b) {
                b.disabled = true;
                b.setAttribute('aria-disabled', 'true');
            }
        }
        d.addEventListener('input', function (e) {
            var t = e.target;
            if (!t || !t.closest || !t.classList.contains('qty')) {
                return;
            }
            var f = t.closest('form.woocommerce-cart-form');
            var b2 = f ? buton(f) : null;
            if (b2) {
                b2.disabled = false;
                b2.setAttribute('aria-disabled', 'false');
            }
        });
    }

    ax.cosPagina = { porneste: porneste };
    ax.modul('cos-pagina', 'dom', porneste);
}(window, document));
