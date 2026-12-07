/**
 * Runtime-ul compat, comun/v1: încărcătorul trackerelor unui site adoptat de pe WordPress (VC-TRACKING-001…003; decizia
 * coordonatorului: trackerele live se păstrează, cu aceleași identificatoare, dar pornesc doar după acord, pe categoria lor,
 * fără reîncărcare). Scris de noi; fără niciun script inline și fără cod de furnizor: pornirea fiecărui fel e cea documentată
 * public (coada `dataLayer`, coada `clarity`), apoi un `<script async src>` spre adresa din configurație.
 *
 * Configurația vine doar din ax-date → `ax_urmarire` (pusă de cadrul capturat la randare, din pachet și din fișierul privat al
 * site-ului; importul nu o poate scrie): o listă de `{fel, categorie, id, src, cookie_retragere, parametri?, seturi?}`, fiecare
 * verificată (felul și categoria dintr-o listă închisă, id-ul simplu, `src` https trecut prin `adresaSigura()`). CSP-ul site-ului
 * permite exact gazdele trackerelor active (Urmarire, în pachet), nimic altceva.
 *
 * Nu pornește nimic singur: `axCompat.urmarire.actualizeaza({statistics, marketing, preferences})` îl cheamă consimtamant.js la
 * încărcare (doar după o alegere salvată) și după fiecare alegere. Atunci:
 *  - înaintea primului tracker Google (`gtag`, `gtm`), semnalele de acord Google (Consent Mode v2, ca puntea Site Kit + Complianz de
 *    pe live): `gtag('consent', 'default', {totul „denied”, wait_for_update: 500})`, apoi, la fiecare actualizare,
 *    `gtag('consent', 'update', …)`: statistics → `analytics_storage`; marketing → `ad_storage`, `ad_user_data`, `ad_personalization`;
 *    preferences → `personalization_storage`; funcționale (mereu acceptate) → `functionality_storage`, `security_storage`;
 *  - fiecare tracker al unei categorii acceptate pornește, o singură dată pe pagină (GTM o dată, chiar dacă live îl are de două ori).
 *    Un site poate avea mai multe `gtag` (Google Analytics din două pluginuri, Google Ads), fiecare cu `cheie` lui și categoria lui:
 *    primul pune `gtag('set', 'linker', {domains: [gazda]})`, `gtag('js', data)`, valorile `seturi`, apoi scriptul; fiecare
 *    `gtag('config', id, parametri)` (un singur gtag.js le servește pe toate); `gtm`: `dataLayer.push({'gtm.start', event: 'gtm.js'})`;
 *    `clarity`: coada `clarity`; scriptul, înaintea primului `<script>` al paginii (ca pe live);
 *  - evenimentele magazinului (`add_to_cart`, `purchase`, ca Site Kit: `gtag('event', nume, {currency, value, items, …})`), din
 *    `ax-date` → `ax_urmarire_ev` (pus de server doar pe paginile coșului și ale comenzii, fără cache) sau din
 *    `axCompat.urmarire.eveniment(nume, date)` (coșul plutitor, după o adăugare), pleacă doar după ce un `gtag` a pornit (deci după
 *    acord), o singură dată; fără acord rămân în coadă și nu pleacă niciodată;
 *  - Clarity primește, după fiecare actualizare, `clarity('consentv2', {analytics_Storage, ad_Storage})` (statistics, marketing),
 *    ca puntea Complianz de pe live, și `clarity('consent', false)` când ambele sunt refuzate;
 *  - retragerea unei categorii al cărei tracker a pornit: cookie-urile din `cookie_retragere` (numele exacte și prefixele cu `*`)
 *    se șterg, pe gazdă și pe domeniile ei părinte, apoi pagina se reîncarcă o dată (după reîncărcare nu mai pornește nimic, deci
 *    fără buclă).
 *
 * O a doua includere nu face nimic.
 */
(function (w, d) {
    'use strict';

    var ax = w.axCompat;
    if (!ax || !ax.versiune || ax.urmarire) {
        return;
    }

    var FELURI = ['gtag', 'gtm', 'clarity'];
    var CATEGORII = ['statistics', 'marketing', 'preferences'];
    var EVENIMENTE = ['add_to_cart', 'purchase'];
    var lista = null;
    var pornite = {};
    var ultim = null;
    var consimtamantPus = false;
    var coadaEv = [];
    var evCitite = false;

    function obiect(v) {
        return !!v && typeof v === 'object' && Object.prototype.toString.call(v) === '[object Object]';
    }

    function simplu(o, re) {
        var rez = {};
        if (!obiect(o)) {
            return rez;
        }
        for (var k in o) {
            if (Object.prototype.hasOwnProperty.call(o, k) && re.test(k)
                && (typeof o[k] === 'boolean' || (typeof o[k] === 'string' && /^[A-Za-z0-9 _.:-]{0,100}$/.test(o[k])))) {
                rez[k] = o[k];
            }
        }
        return rez;
    }

    function citeste() {
        if (lista !== null) {
            return lista;
        }
        lista = [];
        var brut = ax.date('ax_urmarire');
        if (!Array.isArray(brut)) {
            return lista;
        }
        var vazute = {};
        for (var i = 0; i < brut.length && i < 10; i++) {
            var t = brut[i];
            var cheie = obiect(t) && t.cheie !== undefined ? t.cheie : (obiect(t) ? t.fel : null);
            if (!obiect(t) || FELURI.indexOf(t.fel) < 0 || CATEGORII.indexOf(t.categorie) < 0
                || typeof cheie !== 'string' || !/^[a-z][a-z0-9_]{0,29}$/.test(cheie) || vazute[cheie] || (t.fel !== 'gtag' && vazute['fel:' + t.fel])
                || typeof t.id !== 'string' || !/^[A-Za-z0-9_-]{4,40}$/.test(t.id)
                || typeof t.src !== 'string' || !/^https:\/\/[a-z0-9.-]+\/[A-Za-z0-9._~\/%?=&-]{0,300}$/.test(t.src) || !ax.adresaSigura(t.src)) {
                ax.noteaza('urmarire: un tracker refuzat');
                continue;
            }
            var cookie = [];
            if (Array.isArray(t.cookie_retragere)) {
                for (var j = 0; j < t.cookie_retragere.length && j < 30; j++) {
                    if (typeof t.cookie_retragere[j] === 'string' && /^[A-Za-z0-9_]{1,40}\*?$/.test(t.cookie_retragere[j])) {
                        cookie.push(t.cookie_retragere[j]);
                    }
                }
            }
            vazute[cheie] = true;
            vazute['fel:' + t.fel] = true;
            lista.push({ cheie: cheie, fel: t.fel, categorie: t.categorie, id: t.id, src: t.src, cookie: cookie,
                parametri: simplu(t.parametri, /^[a-z][a-z0-9_]{0,39}$/), seturi: simplu(t.seturi, /^[A-Za-z][A-Za-z0-9_.]{0,59}$/) });
        }
        return lista;
    }

    function coadaGtag() {
        w.dataLayer = w.dataLayer || [];
        if (typeof w.gtag !== 'function') {
            w.gtag = function () {
                w.dataLayer.push(arguments);
            };
        }
        return w.gtag;
    }

    function coadaClarity() {
        if (typeof w.clarity !== 'function') {
            w.clarity = function () {
                (w.clarity.q = w.clarity.q || []).push(arguments);
            };
        }
        return w.clarity;
    }

    function script(src) {
        var s = d.createElement('script');
        s.async = true;
        s.src = src;
        var primul = d.getElementsByTagName('script')[0];
        if (primul && primul.parentNode) {
            primul.parentNode.insertBefore(s, primul);
        } else {
            (d.head || d.documentElement).appendChild(s);
        }
    }

    function gtagPornit() {
        for (var k in pornite) {
            if (Object.prototype.hasOwnProperty.call(pornite, k) && pornite[k].fel === 'gtag') {
                return true;
            }
        }
        return false;
    }

    function porneste(t) {
        var primulGtag = t.fel === 'gtag' && !gtagPornit();
        if (t.fel === 'gtag') {
            var g = coadaGtag();
            if (primulGtag) {
                g('set', 'linker', { domains: [w.location.hostname] });
                g('js', new Date());
            }
            for (var k in t.seturi) {
                if (Object.prototype.hasOwnProperty.call(t.seturi, k)) {
                    g('set', k, t.seturi[k]);
                }
            }
            g('config', t.id, t.parametri);
        } else if (t.fel === 'gtm') {
            w.dataLayer = w.dataLayer || [];
            w.dataLayer.push({ 'gtm.start': new Date().getTime(), event: 'gtm.js' });
        } else if (t.fel === 'clarity') {
            coadaClarity();
        }
        if (t.fel !== 'gtag' || primulGtag) {
            script(t.src);
        }
        pornite[t.cheie] = t;
    }

    function stareGoogle(b) {
        return b ? 'granted' : 'denied';
    }

    /** Semnalele de acord Google (Consent Mode v2): „default” o dată, înaintea primului tracker Google, apoi „update”. */
    function consimtamantGoogle(c) {
        var g = coadaGtag();
        if (!consimtamantPus) {
            consimtamantPus = true;
            g('consent', 'default', { ad_personalization: 'denied', ad_storage: 'denied', ad_user_data: 'denied', analytics_storage: 'denied',
                functionality_storage: 'denied', personalization_storage: 'denied', security_storage: 'denied', wait_for_update: 500 });
        }
        g('consent', 'update', { ad_personalization: stareGoogle(c.marketing), ad_storage: stareGoogle(c.marketing), ad_user_data: stareGoogle(c.marketing),
            analytics_storage: stareGoogle(c.statistics), functionality_storage: 'granted', personalization_storage: stareGoogle(c.preferences),
            security_storage: 'granted' });
    }

    function numar(v) {
        return typeof v === 'number' && isFinite(v) && v >= 0 && v < 1e9 ? Math.round(v * 100) / 100 : null;
    }

    function text(v, max) {
        return typeof v === 'string' && v.length <= max && !/[\u0000-\u001f\u007f<>]/.test(v) ? v : null;
    }

    /** Un eveniment al magazinului, verificat: doar cheile știute, cu valori simple; altfel null. */
    function curataEv(nume, p) {
        if (EVENIMENTE.indexOf(nume) < 0 || !obiect(p) || !Array.isArray(p.items) || p.items.length === 0) {
            return null;
        }
        // În ordinea parametrilor GA4: transaction_id, currency, value, tax, shipping, items.
        var rez = {};
        if (nume === 'purchase') {
            if (typeof p.transaction_id !== 'string' || !/^[A-Za-z0-9_-]{1,40}$/.test(p.transaction_id)) {
                return null;
            }
            rez.transaction_id = p.transaction_id;
        }
        if (typeof p.currency === 'string' && /^[A-Z]{3}$/.test(p.currency)) {
            rez.currency = p.currency;
        }
        var chei = ['value', 'tax', 'shipping'];
        for (var i = 0; i < chei.length; i++) {
            if (numar(p[chei[i]]) !== null) {
                rez[chei[i]] = numar(p[chei[i]]);
            }
        }
        rez.items = [];
        for (var j = 0; j < p.items.length && j < 50; j++) {
            var it = p.items[j];
            if (!obiect(it) || text(it.item_id, 40) === null || text(it.item_name, 200) === null) {
                return null;
            }
            var x = { item_id: it.item_id, item_name: it.item_name };
            if (numar(it.price) !== null) {
                x.price = numar(it.price);
            }
            x.quantity = typeof it.quantity === 'number' && it.quantity >= 1 && it.quantity <= 10000 ? Math.floor(it.quantity) : 1;
            if (text(it.item_category, 100) !== null && it.item_category !== '') {
                x.item_category = it.item_category;
            }
            rez.items.push(x);
        }
        return rez;
    }

    function citesteEv() {
        if (evCitite) {
            return;
        }
        evCitite = true;
        var brut = ax.date('ax_urmarire_ev');
        if (!Array.isArray(brut)) {
            return;
        }
        for (var i = 0; i < brut.length && i < 10; i++) {
            if (obiect(brut[i])) {
                eveniment(brut[i].name, brut[i].params);
            }
        }
    }

    function trimiteEv() {
        if (!gtagPornit() || typeof w.gtag !== 'function') {
            return;
        }
        while (coadaEv.length) {
            var e = coadaEv.shift();
            w.gtag('event', e[0], e[1]);
        }
    }

    /** Un eveniment al magazinului: pleacă acum dacă un `gtag` a pornit, altfel așteaptă acordul în coadă. */
    function eveniment(nume, p) {
        var x = curataEv(nume, p);
        if (x === null) {
            ax.noteaza('urmarire: un eveniment refuzat');
            return false;
        }
        coadaEv.push([nume, x]);
        if (coadaEv.length > 20) {
            coadaEv.shift();
        }
        trimiteEv();
        return true;
    }

    function domenii() {
        var parti = String(w.location.hostname || '').split('.');
        var rez = [null];
        for (var i = 0; i + 2 <= parti.length; i++) {
            var dom = parti.slice(i).join('.');
            rez.push(dom);
            rez.push('.' + dom);
        }
        return rez;
    }

    function stergeCookie(tipare) {
        if (!tipare.length) {
            return;
        }
        var nume = [];
        var parti = ax.cookie.citeste().split(';');
        for (var i = 0; i < parti.length; i++) {
            var n = parti[i].split('=')[0].replace(/^\s+|\s+$/g, '');
            for (var j = 0; j < tipare.length; j++) {
                var p = tipare[j];
                if (/^[A-Za-z0-9_-]{1,80}$/.test(n) && (p.charAt(p.length - 1) === '*' ? n.indexOf(p.slice(0, -1)) === 0 : n === p)) {
                    nume.push(n);
                    break;
                }
            }
        }
        var dom = domenii();
        for (var a = 0; a < nume.length; a++) {
            for (var b = 0; b < dom.length; b++) {
                ax.cookie.scrie(nume[a] + '=;expires=Thu, 01 Jan 1970 00:00:00 GMT;path=/' + (dom[b] ? ';domain=' + dom[b] : ''));
            }
        }
    }

    function actualizeaza(cat) {
        var c = {};
        for (var i = 0; i < CATEGORII.length; i++) {
            c[CATEGORII[i]] = !!(cat && cat[CATEGORII[i]] === true);
        }
        var l = citeste();
        var retrase = [];
        var google = false;
        for (var g = 0; g < l.length; g++) {
            if ((l[g].fel === 'gtag' || l[g].fel === 'gtm') && (c[l[g].categorie] || pornite[l[g].cheie])) {
                google = true;
            }
        }
        if (google) {
            consimtamantGoogle(c);
        }
        for (var j = 0; j < l.length; j++) {
            if (c[l[j].categorie] && !pornite[l[j].cheie]) {
                porneste(l[j]);
            } else if (!c[l[j].categorie] && pornite[l[j].cheie]) {
                retrase.push(l[j]);
            }
        }
        // Clarity e unul singur pe site (vezi `vazute['fel:' + …]`), dar cheia lui poate fi alta decât `clarity`: căutat după fel.
        var clarityPornit = false;
        for (var kc in pornite) {
            if (Object.prototype.hasOwnProperty.call(pornite, kc) && pornite[kc].fel === 'clarity') {
                clarityPornit = true;
            }
        }
        if (clarityPornit) {
            var stareCl = function (b) {
                return b ? 'granted' : 'denied';
            };
            w.clarity('consentv2', { analytics_Storage: stareCl(c.statistics), ad_Storage: stareCl(c.marketing) });
            if (!c.statistics && !c.marketing) {
                w.clarity('consent', false);
            }
        }
        ultim = c;
        citesteEv();
        trimiteEv();
        if (retrase.length) {
            var tipare = [];
            for (var k = 0; k < retrase.length; k++) {
                tipare = tipare.concat(retrase[k].cookie);
            }
            stergeCookie(tipare);
            w.location.reload();
        }
    }

    ax.urmarire = {
        actualizeaza: actualizeaza,
        eveniment: function (nume, p) {
            citesteEv();
            return eveniment(nume, p);
        },
        pornite: function () {
            var rez = [];
            for (var f in pornite) {
                if (Object.prototype.hasOwnProperty.call(pornite, f)) {
                    rez.push(f);
                }
            }
            return rez;
        },
        ultima: function () {
            return ultim;
        }
    };
}(window, document));
