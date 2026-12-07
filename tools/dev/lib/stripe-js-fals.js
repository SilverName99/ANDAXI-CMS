/**
 * Stripe.js-ul fals al testelor (pista H; servit doar cu APP_ENV=local la `/_dev/stripe-js-fals.js`, ales de server cu
 * CMS_DEV_STRIPE_JS_FALS=1). Nimic nu pleacă spre Stripe. `Stripe(cheie)` dă un obiect cu `createEmbeddedCheckoutPage` (și
 * `initEmbeddedCheckout`, numele vechi): `fetchClientSecret()` se cheamă, iar `mount(loc)` scrie în loc un formular de probă cu
 * secretul primit (`data-client-secret`), ca testul să vadă că formularul s-a montat cu sesiunea cerută de pagină.
 */
(function (w, d) {
    'use strict';
    function formular(opt) {
        return Promise.resolve(opt.fetchClientSecret()).then(function (secret) {
            return {
                mount: function (loc) {
                    var el = typeof loc === 'string' ? d.querySelector(loc) : loc;
                    var div = d.createElement('div');
                    div.setAttribute('data-stripe-fals', 'formular');
                    div.setAttribute('data-client-secret', String(secret));
                    div.textContent = 'Formular Stripe de probă';
                    el.appendChild(div);
                },
                unmount: function () {},
                destroy: function () {}
            };
        });
    }
    w.Stripe = function (cheie) {
        w.__stripeFalsCheie = cheie;
        return { createEmbeddedCheckoutPage: formular, initEmbeddedCheckout: formular };
    };
}(window, document));
