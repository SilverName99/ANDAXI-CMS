/**
 * Runtime-ul compat, wcpc/v1: calendarul evenimentelor (pista K a mutării unui site WooCommerce; docs/MAGAZIN-WC.md, „K. Datele
 * evenimentelor”). Scris clean-room, fără niciun cod de furnizor și fără nicio bibliotecă din afară (pluginul de pe site-ul vechi
 * încărca FullCalendar de pe un CDN): luna se desenează aici, element cu element.
 *
 * Datele: `data-events` al lui `.wc-products-calendar` (JSON-ul randat de server, regiunea `wcpc:evenimente`, în forma pluginului
 * WooCommerce: titlul, ziua, orele, eticheta prețului, nota, poza, adresa produsului cu `?selected_date=`, categoriile) și
 * `wcpcCalendarConfig` din ax-date (textele ferestrei, butonul, poza și nota arătate). Textele intră doar ca text (`textContent`;
 * referințele de caractere din titluri, `&#038;`, `&#8211;`, se decodează aici, ca text), adresele doar trecute prin
 * `axCompat.adresaSigura` și doar pe originea paginii (pagina produsului, miniatura): nicio cerere spre altă gazdă.
 *
 * Ce face (aceeași structură ca pe site-ul vechi, cu un aspect mai curat; site-uri/ateliere/ce-se-schimba.md, VC-K):
 *  - filtrul de categorie (`select.wcpc-category-filter` din pagină, regiunea `wcpc:categorii`), titlul lunii, luna dinainte și de
 *    după, grila lunii de luni până duminică, mereu de 6 săptămâni (nicio săritură a paginii de la o lună la alta);
 *  - pe calculator: în fiecare zi, evenimentele ca etichete cu ora; la trecerea mouse-ului și la clic, fereastra evenimentului
 *    (poza, titlul, zilele în română, programul, prețul, nota, butonul spre produs); ziua de azi marcată, zilele și evenimentele
 *    trecute estompate;
 *  - pe telefon (până la 767 px): zilele cu evenimente colorate, cu numărul lor; atingerea zilei deschide lista ei („Alege …”), de unde
 *    se deschide fereastra evenimentului (cu „Înapoi”);
 *  - tastatura: totul e buton; Esc închide fereastra și întoarce focusul unde era; fereastra se închide și la clic în afară, la
 *    derulare (pe calculator) și la schimbarea mărimii;
 *  - stilul (un singur `<style>` al modulului, cu clasele `ax-cal-*`, plus lista datelor de pe pagina produsului,
 *    `.wcpc-product-date-field`): alb, gri, un albastru-închis pentru butoane.
 * Fără `.wc-products-calendar` și fără lista datelor, nu face nimic. O a doua includere nu face nimic.
 */
(function (w, d) {
    'use strict';

    var ax = w.axCompat;
    if (!ax || !ax.versiune || ax.calendar) {
        return;
    }

    var LUNI = ['ianuarie', 'februarie', 'martie', 'aprilie', 'mai', 'iunie', 'iulie', 'august', 'septembrie', 'octombrie', 'noiembrie',
        'decembrie'];
    var ZILE_SCURTE = ['lun.', 'mar.', 'mie.', 'joi', 'vin.', 'sâm.', 'dum.'];
    var ZILE = ['duminică', 'luni', 'marți', 'miercuri', 'joi', 'vineri', 'sâmbătă'];
    var MAX_PE_ZI = 2;
    var TELEFON = '(max-width: 767px)';
    // Textele implicite (engleza pluginului vechi, unde site-ul nu le schimbase) devin românești.
    var ENGLEZA = { 'View product': 'Vezi evenimentul', 'Close': 'Închide', 'Not specified': 'Fără oră', 'All day': 'Toată ziua',
        'Choose a product': 'Evenimente', 'Select one product for this day.': 'Alege evenimentul:', 'Date': 'Data', 'Time': 'Program',
        'Price': 'Preț', 'Pregram': 'Program' };
    var ENTITATI = { amp: '&', quot: '"', apos: '\'', lt: '<', gt: '>', nbsp: ' ', ndash: '–', mdash: '—', hellip: '…',
        rsquo: '’', lsquo: '‘', ldquo: '“', rdquo: '”', bdquo: '„', laquo: '«', raquo: '»' };

    var STIL = [
        '.wc-products-calendar{--ax-cal-text:#111827;--ax-cal-slab:#6b7280;--ax-cal-linie:#e5e7eb;--ax-cal-fond:#fff;--ax-cal-gri:#f6f7f9;',
        '--ax-cal-navy:#1f2a44;--ax-cal-nuanta:#eef1f6;color:var(--ax-cal-text);font-size:15px;line-height:1.4;}',
        '.ax-cal{width:100%;}',
        '.ax-cal-antet{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:0 0 14px;}',
        '.ax-cal-titlu{margin:0;padding:0;font-size:1.45em;font-weight:600;line-height:1.2;color:var(--ax-cal-text);}',
        '.ax-cal-titlu::first-letter{text-transform:uppercase;}',
        '.ax-cal-nav{display:flex;gap:6px;}',
        '.ax-cal-btn{display:inline-flex;align-items:center;justify-content:center;min-width:44px;min-height:44px;padding:0 12px;margin:0;',
        'border:1px solid var(--ax-cal-navy);border-radius:10px;background:var(--ax-cal-navy);color:#fff;font:inherit;font-size:1em;',
        'line-height:1;cursor:pointer;transition:background-color .15s ease,box-shadow .15s ease;}',
        '.ax-cal-btn:hover{background:#2d3b5c;}',
        '.ax-cal-btn--usor{background:#fff;color:var(--ax-cal-navy);border-color:var(--ax-cal-linie);}',
        '.ax-cal-btn--usor:hover{background:var(--ax-cal-gri);}',
        '.ax-cal-btn svg{width:18px;height:18px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round;}',
        '.ax-cal button:focus-visible,.ax-cal-fereastra button:focus-visible,.ax-cal-fereastra a:focus-visible{outline:3px solid #93a4c8;',
        'outline-offset:2px;}',
        '.ax-cal-grila{border:1px solid var(--ax-cal-linie);border-radius:14px;overflow:hidden;background:var(--ax-cal-fond);}',
        '.ax-cal-rand{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));}',
        '.ax-cal-rand+.ax-cal-rand{border-top:1px solid var(--ax-cal-linie);}',
        '.ax-cal-cap{padding:10px 4px;text-align:center;font-size:.8em;font-weight:600;letter-spacing:.02em;color:var(--ax-cal-slab);',
        'background:var(--ax-cal-gri);text-transform:uppercase;}',
        '.ax-cal-zi{position:relative;height:120px;padding:6px 6px 8px;box-sizing:border-box;min-width:0;overflow:hidden;}',
        '.ax-cal-zi+.ax-cal-zi{border-left:1px solid var(--ax-cal-linie);}',
        '.ax-cal-nr{display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:50%;',
        'font-size:.9em;font-weight:500;color:var(--ax-cal-text);}',
        '.ax-cal-zi--alta .ax-cal-nr{color:#c0c4cc;}',
        '.ax-cal-zi--trecuta .ax-cal-nr{color:#9ca3af;}',
        '.ax-cal-zi--azi .ax-cal-nr{background:var(--ax-cal-navy);color:#fff;font-weight:700;}',
        '.ax-cal-lista{list-style:none;margin:4px 0 0;padding:0;display:flex;flex-direction:column;gap:4px;}',
        '.ax-cal-lista li{margin:0;padding:0;}',
        '.ax-cal-chip{display:flex;align-items:center;gap:6px;width:100%;min-height:28px;margin:0;padding:3px 8px;border:0;',
        'border-left:3px solid var(--ax-cal-navy);border-radius:6px;background:var(--ax-cal-nuanta);color:var(--ax-cal-text);font:inherit;',
        'font-size:.8em;line-height:1.25;text-align:left;cursor:pointer;box-sizing:border-box;transition:background-color .15s ease;}',
        '.ax-cal-chip:hover{background:#e1e7f0;}',
        '.ax-cal-chip-ora{flex:0 0 auto;font-weight:700;font-variant-numeric:tabular-nums;}',
        '.ax-cal-chip-titlu{flex:1 1 auto;min-width:0;overflow:hidden;white-space:nowrap;text-overflow:ellipsis;}',
        '.ax-cal-chip--continua{border-left-color:#9aa6bf;}',
        '.ax-cal-chip--trecut{opacity:.55;}',
        '.ax-cal-mai-mult{margin:2px 0 0;padding:2px 6px;border:0;background:none;color:var(--ax-cal-navy);font:inherit;font-size:.78em;',
        'font-weight:600;cursor:pointer;text-decoration:underline;}',
        '.ax-cal-zi-buton,.ax-cal-numar{display:none;}',
        '.wcpc-calendar-wrap .wcpc-calendar-controls{gap:10px;margin:0 0 16px;}',
        '.wcpc-calendar-wrap .wcpc-calendar-controls label{font-weight:600;color:#111827;}',
        '.wcpc-calendar-wrap .wcpc-category-filter{min-height:44px;padding:.45em 2em .45em .75em;border:1px solid #d1d5db;border-radius:10px;',
        'background-color:#fff;color:#111827;font:inherit;}',
        '.wcpc-calendar-wrap .wcpc-category-filter:focus{border-color:#1f2a44;box-shadow:0 0 0 3px rgba(31,42,68,.18);outline:none;}',
        '.ax-cal-gol{margin:12px 0 0;color:var(--ax-cal-slab);font-size:.9em;}',
        '.ax-cal-fereastra{position:absolute;z-index:99990;width:320px;max-width:calc(100vw - 24px);box-sizing:border-box;',
        'background:#fff;color:#111827;border:1px solid #e5e7eb;border-radius:16px;box-shadow:0 18px 48px rgba(17,24,39,.18);',
        'font-size:15px;line-height:1.45;text-align:left;}',
        '.ax-cal-fereastra[hidden]{display:none;}',
        '.ax-cal-fereastra-interior{max-height:min(78vh,640px);overflow:auto;padding:16px;}',
        '.ax-cal-inchide{position:absolute;top:10px;right:10px;z-index:1;display:inline-flex;align-items:center;justify-content:center;',
        'width:40px;height:40px;margin:0;padding:0;border:1px solid #e5e7eb;border-radius:50%;background:rgba(255,255,255,.95);',
        'color:#111827;font:inherit;font-size:20px;line-height:1;cursor:pointer;}',
        '.ax-cal-inchide:hover{background:#f6f7f9;}',
        '.ax-cal-poza{display:block;width:100%;aspect-ratio:16/10;margin:0 0 12px;border-radius:10px;background:#f3f4f6;overflow:hidden;}',
        '.ax-cal-poza img{display:block;width:100%;height:100%;object-fit:cover;}',
        '.ax-cal-f-titlu{margin:0 44px 8px 0;padding:0;font-size:1.1em;font-weight:700;line-height:1.3;color:#111827;}',
        '.ax-cal-insigna{display:inline-block;margin:0 0 8px;padding:2px 8px;border-radius:999px;background:#f3f4f6;color:#4b5563;',
        'font-size:.78em;font-weight:600;}',
        '.ax-cal-f-rand{display:flex;gap:6px;margin:0 0 4px;font-size:.92em;}',
        '.ax-cal-f-rand strong{font-weight:600;color:#374151;}',
        '.ax-cal-f-nota{margin:10px 0 0;padding:10px 12px;border-radius:10px;background:#f6f7f9;color:#374151;font-size:.88em;}',
        '.ax-cal-f-actiuni{margin:14px 0 0;}',
        '.ax-cal-f-buton{display:flex;align-items:center;justify-content:center;min-height:44px;padding:0 16px;border-radius:10px;',
        'background:#1f2a44;color:#fff !important;font-weight:600;text-decoration:none !important;box-sizing:border-box;}',
        '.ax-cal-f-buton:hover{background:#2d3b5c;}',
        '.ax-cal-inapoi{margin:0 0 10px;padding:6px 10px 6px 4px;border:0;background:none;color:#1f2a44;font:inherit;font-weight:600;',
        'cursor:pointer;min-height:40px;}',
        '.ax-cal-alege{list-style:none;margin:10px 0 0;padding:0;display:flex;flex-direction:column;gap:8px;}',
        '.ax-cal-alege li{margin:0;padding:0;}',
        '.ax-cal-alege-btn{display:block;width:100%;min-height:52px;margin:0;padding:10px 12px;border:1px solid #e5e7eb;',
        'border-left:3px solid #1f2a44;border-radius:10px;background:#fff;color:#111827;font:inherit;text-align:left;cursor:pointer;}',
        '.ax-cal-alege-btn:hover{background:#f6f7f9;}',
        '.ax-cal-alege-titlu{display:block;font-weight:600;}',
        '.ax-cal-alege-ora{display:block;margin-top:2px;color:#6b7280;font-size:.88em;}',
        '@media ' + TELEFON + '{',
        '.wc-products-calendar{font-size:14px;}',
        '.ax-cal-titlu{font-size:1.25em;}',
        '.ax-cal-cap{padding:8px 0;font-size:.72em;letter-spacing:0;}',
        '.ax-cal-zi{height:64px;padding:0;}',
        '.ax-cal-lista,.ax-cal-mai-mult{display:none;}',
        '.ax-cal-nr{position:absolute;top:4px;left:50%;margin-left:-14px;pointer-events:none;}',
        '.ax-cal-zi--are .ax-cal-zi-buton{display:block;position:absolute;inset:0;width:100%;height:100%;margin:0;padding:0;border:0;',
        'background:var(--ax-cal-nuanta);cursor:pointer;}',
        '.ax-cal-zi--are.ax-cal-zi--trecuta .ax-cal-zi-buton{background:#f3f4f6;}',
        '.ax-cal-zi--are .ax-cal-numar{display:block;position:absolute;left:50%;bottom:6px;transform:translateX(-50%);min-width:20px;height:20px;padding:0 6px;',
        'border-radius:999px;background:var(--ax-cal-navy);color:#fff;font-size:.78em;font-weight:700;line-height:20px;text-align:center;',
        'box-sizing:border-box;pointer-events:none;}',
        '.ax-cal-zi--trecuta .ax-cal-numar{background:#9ca3af;}',
        '.ax-cal-fereastra{position:fixed;left:12px !important;right:12px;top:auto !important;bottom:12px;width:auto;max-width:none;}',
        '}',
        '.wcpc-product-date-field{margin:0 0 1em;}',
        '.wcpc-product-date-field label{display:block;margin:0 0 .4em;font-weight:600;}',
        '.wcpc-product-date-field select{width:100%;max-width:28em;min-height:44px;padding:.55em 2.2em .55em .8em;border:1px solid #d1d5db;',
        'border-radius:10px;background-color:#fff;color:#111827;font:inherit;line-height:1.3;box-sizing:border-box;}',
        '.wcpc-product-date-field select:focus{border-color:#1f2a44;box-shadow:0 0 0 3px rgba(31,42,68,.18);outline:none;}'
    ].join('');

    // ── Ajutoare ───────────────────────────────────────────────────────────────────────────────────────────────────

    function el(tag, clasa, text) {
        var e = d.createElement(tag);
        if (clasa) {
            e.className = clasa;
        }
        if (text !== undefined && text !== null) {
            e.textContent = String(text);
        }
        return e;
    }

    /** Textul unui titlu cu referințe de caractere (`&#038;`, `&#8211;`, `&amp;`), ca text: nimic nu devine HTML. */
    function decodeaza(t) {
        return String(t === undefined || t === null ? '' : t).replace(/&(#x[0-9a-fA-F]{1,6}|#[0-9]{1,7}|[a-zA-Z]{2,8});/g, function (tot, x) {
            var cod = null;
            if (x.charAt(0) === '#') {
                cod = x.charAt(1) === 'x' || x.charAt(1) === 'X' ? parseInt(x.slice(2), 16) : parseInt(x.slice(1), 10);
                if (!cod || cod > 0x10ffff || (cod >= 0xd800 && cod <= 0xdfff)) {
                    return tot;
                }
                return String.fromCodePoint ? String.fromCodePoint(cod) : String.fromCharCode(cod);
            }
            return Object.prototype.hasOwnProperty.call(ENTITATI, x) ? ENTITATI[x] : tot;
        });
    }

    function sir(v) {
        return typeof v === 'string' ? v : '';
    }

    function text(c, cheie, implicit) {
        var i = c && c.i18n && typeof c.i18n === 'object' ? c.i18n : {};
        var v = typeof i[cheie] === 'string' ? i[cheie].trim() : '';
        if (v === '') {
            return implicit;
        }
        return Object.prototype.hasOwnProperty.call(ENGLEZA, v) ? ENGLEZA[v] : v;
    }

    function config() {
        var c = ax.date('wcpcCalendarConfig');
        c = c && typeof c === 'object' ? c : {};
        var buton = sir(c.productButtonText).trim();
        return {
            arataPoza: !(c.showImage === false || c.showImage === '' || c.showImage === '0' || c.showImage === 0),
            arataNota: !(c.showNote === false || c.showNote === '' || c.showNote === '0' || c.showNote === 0),
            buton: buton !== '' ? (ENGLEZA[buton] || buton) : 'Vezi evenimentul',
            data: text(c, 'dateLabel', 'Data'),
            ora: text(c, 'timeLabel', 'Program'),
            pret: text(c, 'priceLabel', 'Preț'),
            inchide: text(c, 'closePopup', 'Închide'),
            toataZiua: text(c, 'allDay', 'Toată ziua'),
            alege: text(c, 'chooseProduct', 'Evenimente'),
            indiciu: text(c, 'chooseHint', 'Alege evenimentul:')
        };
    }

    function zi2(n) {
        return (n < 10 ? '0' : '') + n;
    }

    function cheieZi(dt) {
        return dt.getFullYear() + '-' + zi2(dt.getMonth() + 1) + '-' + zi2(dt.getDate());
    }

    function dinCheie(k) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(sir(k));
        return m ? new Date(+m[1], +m[2] - 1, +m[3], 12) : null;
    }

    /** Ziua de azi a site-ului (Europe/Bucharest), „Y-m-d”; altfel ziua browserului. */
    function azi() {
        try {
            var p = new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Bucharest', year: 'numeric', month: '2-digit', day: '2-digit' })
                .formatToParts(new Date());
            var v = {};
            p.forEach(function (x) { v[x.type] = x.value; });
            if (/^\d{4}$/.test(v.year) && /^\d{2}$/.test(v.month) && /^\d{2}$/.test(v.day)) {
                return v.year + '-' + v.month + '-' + v.day;
            }
        } catch (e) {
            // fără Intl: ziua browserului
        }
        return cheieZi(new Date());
    }

    function ziRo(k, cuZiua) {
        var dt = dinCheie(k);
        if (!dt) {
            return '';
        }
        var t = dt.getDate() + ' ' + LUNI[dt.getMonth()] + ' ' + dt.getFullYear();
        return cuZiua ? ZILE[dt.getDay()] + ', ' + t : t;
    }

    /** Zilele unui eveniment, în română: „sâmbătă, 12 decembrie 2026”, „12–13 decembrie 2026”, „30 decembrie 2026 – 2 ianuarie 2027”. */
    function zileRo(ev) {
        if (ev.sfarsit === ev.zi) {
            return ziRo(ev.zi, true);
        }
        if (ev.zi.slice(0, 7) === ev.sfarsit.slice(0, 7)) {
            return parseInt(ev.zi.slice(8, 10), 10) + '–' + ziRo(ev.sfarsit, false);
        }
        return ziRo(ev.zi, false) + ' – ' + ziRo(ev.sfarsit, false);
    }

    function oreRo(ev, c) {
        if (ev.toataZiua || ev.oraInceput === '') {
            return c.toataZiua;
        }
        return ev.oraInceput + (ev.oraSfarsit !== '' ? ' – ' + ev.oraSfarsit : '');
    }

    /** O adresă din date: trecută prin axCompat.adresaSigura și pe originea paginii (pagina produsului, miniatura de pe site). */
    function adresaLocala(u) {
        if (typeof u !== 'string' || u === '' || !ax.adresaSigura(u)) {
            return false;
        }
        try {
            var a = d.createElement('a');
            a.href = u;
            a.href = a.href;
            return a.protocol === w.location.protocol && a.host === w.location.host;
        } catch (e) {
            return false;
        }
    }

    function oraBuna(o) {
        return /^([01]\d|2[0-3]):[0-5]\d$/.test(sir(o)) ? o : '';
    }

    /** Evenimentele din `data-events`, în forma modulului (doar câmpurile folosite, verificate). */
    function citesteEvenimente(nod) {
        var brut = nod.getAttribute('data-events');
        var lista = [];
        try {
            lista = JSON.parse(brut || '[]');
        } catch (e) {
            lista = [];
        }
        if (!Array.isArray(lista)) {
            return [];
        }
        var rez = [];
        lista.forEach(function (x, i) {
            if (!x || typeof x !== 'object') {
                return;
            }
            var p = x.extendedProps && typeof x.extendedProps === 'object' ? x.extendedProps : {};
            var zi = /^\d{4}-\d{2}-\d{2}/.test(sir(p.date)) ? sir(p.date).slice(0, 10) : sir(x.start).slice(0, 10);
            if (!dinCheie(zi)) {
                return;
            }
            var sf = p.is_multi_day === true && /^\d{4}-\d{2}-\d{2}$/.test(sir(p.end_date)) && sir(p.end_date) > zi ? sir(p.end_date) : zi;
            var url = sir(p.product_url) || sir(x.url);
            var poza = sir(p.image_url);
            rez.push({
                i: i,
                titlu: decodeaza(x.title).trim(),
                zi: zi,
                sfarsit: sf,
                toataZiua: p.all_day === true,
                oraInceput: oraBuna(p.start_time),
                oraSfarsit: oraBuna(p.end_time),
                pret: decodeaza(p.price_label).trim(),
                nota: sir(p.note).trim(),
                url: adresaLocala(url) ? url : '',
                poza: adresaLocala(poza) ? poza : '',
                categorii: Array.isArray(p.category_ids) ? p.category_ids.map(function (c) { return String(c); }) : []
            });
        });
        rez.sort(function (a, b) {
            return a.zi < b.zi ? -1 : a.zi > b.zi ? 1 : (a.oraInceput < b.oraInceput ? -1 : a.oraInceput > b.oraInceput ? 1 : a.i - b.i);
        });
        return rez;
    }

    function stil() {
        if (d.getElementById('ax-wcpc-stil')) {
            return;
        }
        var s = el('style');
        s.id = 'ax-wcpc-stil';
        s.textContent = STIL;
        (d.head || d.documentElement).appendChild(s);
    }

    function telefon() {
        return !!(w.matchMedia && w.matchMedia(TELEFON).matches);
    }

    function svgSageata(stanga) {
        var ns = 'http://www.w3.org/2000/svg';
        var s = d.createElementNS(ns, 'svg');
        s.setAttribute('viewBox', '0 0 24 24');
        s.setAttribute('aria-hidden', 'true');
        s.setAttribute('focusable', 'false');
        var p = d.createElementNS(ns, 'path');
        p.setAttribute('d', stanga ? 'M15 5l-7 7 7 7' : 'M9 5l7 7-7 7');
        s.appendChild(p);
        return s;
    }

    // ── Fereastra (a tuturor calendarelor paginii) ─────────────────────────────────────────────────────────────────

    var fereastra = null;

    function faFereastra(c) {
        if (fereastra) {
            return fereastra;
        }
        var root = el('div', 'ax-cal-fereastra');
        root.setAttribute('role', 'dialog');
        root.setAttribute('aria-modal', 'false');
        root.hidden = true;
        var inchide = el('button', 'ax-cal-inchide', '×');
        inchide.type = 'button';
        inchide.setAttribute('aria-label', c.inchide);
        var interior = el('div', 'ax-cal-fereastra-interior');
        root.appendChild(inchide);
        root.appendChild(interior);
        d.body.appendChild(root);
        fereastra = { root: root, interior: interior, inchide: inchide, inapoiLa: null, cronometru: null, fixata: false, sursa: null };
        inchide.addEventListener('click', function () {
            ascunde(true);
        });
        root.addEventListener('mouseenter', function () {
            anuleazaAscunderea();
        });
        root.addEventListener('mouseleave', function () {
            if (!fereastra.fixata) {
                ascundeCurand();
            }
        });
        d.addEventListener('keydown', function (e) {
            if ((e.key === 'Escape' || e.key === 'Esc') && !root.hidden) {
                ascunde(true);
            }
        });
        d.addEventListener('click', function (e) {
            if (root.hidden || root.contains(e.target) || (fereastra.sursa && fereastra.sursa.contains(e.target))) {
                return;
            }
            ascunde(false);
        });
        // Doar o lățime nouă închide fereastra (pe telefon, bara adresei care se ascunde la derulare schimbă doar înălțimea).
        var latime = w.innerWidth;
        w.addEventListener('resize', function () {
            if (w.innerWidth !== latime) {
                latime = w.innerWidth;
                if (!root.hidden) {
                    ascunde(false);
                }
            }
        });
        w.addEventListener('scroll', function () {
            if (!root.hidden && !telefon() && !fereastra.fixata) {
                ascunde(false);
            }
        }, { passive: true });
        return fereastra;
    }

    function goleste(nod) {
        while (nod.firstChild) {
            nod.removeChild(nod.firstChild);
        }
    }

    function anuleazaAscunderea() {
        if (fereastra && fereastra.cronometru) {
            w.clearTimeout(fereastra.cronometru);
            fereastra.cronometru = null;
        }
    }

    function ascundeCurand() {
        anuleazaAscunderea();
        fereastra.cronometru = w.setTimeout(function () {
            ascunde(false);
        }, 160);
    }

    function ascunde(cuFocus) {
        if (!fereastra || fereastra.root.hidden) {
            return;
        }
        anuleazaAscunderea();
        fereastra.root.hidden = true;
        fereastra.fixata = false;
        goleste(fereastra.interior);
        var inapoi = fereastra.inapoiLa;
        fereastra.inapoiLa = null;
        fereastra.sursa = null;
        if (cuFocus && inapoi && d.contains(inapoi) && typeof inapoi.focus === 'function') {
            inapoi.focus();
        }
    }

    /** Pune fereastra lângă element (pe calculator); pe telefon e jos, fixă (din stil). */
    function aseaza(tinta) {
        var r = fereastra.root;
        if (telefon()) {
            r.style.left = '';
            r.style.top = '';
            return;
        }
        var b = tinta.getBoundingClientRect();
        var sx = w.pageXOffset || d.documentElement.scrollLeft || 0;
        var sy = w.pageYOffset || d.documentElement.scrollTop || 0;
        var lat = r.offsetWidth || 320;
        var inalt = r.offsetHeight || 300;
        var vw = d.documentElement.clientWidth || w.innerWidth;
        var vh = w.innerHeight || d.documentElement.clientHeight;
        var x = b.right + 10;
        if (x + lat > vw - 12) {
            x = b.left - lat - 10;
        }
        if (x < 12) {
            x = Math.max(12, Math.min(vw - lat - 12, b.left));
        }
        var y = b.top;
        if (y + inalt > vh - 12) {
            y = Math.max(12, vh - inalt - 12);
        }
        r.style.left = Math.round(x + sx) + 'px';
        r.style.top = Math.round(y + sy) + 'px';
    }

    function arata(tinta, fixata, construieste) {
        var f = fereastra;
        anuleazaAscunderea();
        goleste(f.interior);
        construieste(f.interior);
        f.root.hidden = false;
        f.fixata = fixata;
        f.sursa = tinta;
        if (fixata && !f.inapoiLa) {
            f.inapoiLa = tinta;
        }
        aseaza(tinta);
        if (fixata) {
            f.inchide.focus({ preventScroll: true });
        }
    }

    function rand(eticheta, valoare) {
        var p = el('p', 'ax-cal-f-rand');
        p.appendChild(el('strong', '', eticheta + ':'));
        p.appendChild(el('span', '', valoare));
        return p;
    }

    function cardEveniment(ev, c, ziAzi, inapoi) {
        return function (nod) {
            if (inapoi) {
                var bi = el('button', 'ax-cal-inapoi', '‹ ' + inapoi.text);
                bi.type = 'button';
                bi.addEventListener('click', function (e) {
                    e.stopPropagation();
                    inapoi.fa();
                });
                nod.appendChild(bi);
            }
            if (c.arataPoza && ev.poza) {
                var cadru = el('span', 'ax-cal-poza');
                var img = el('img');
                img.src = ev.poza;
                img.alt = '';
                img.loading = 'lazy';
                img.decoding = 'async';
                cadru.appendChild(img);
                nod.appendChild(cadru);
            }
            var t = el('h3', 'ax-cal-f-titlu', ev.titlu);
            t.id = 'ax-cal-f-titlu';
            fereastra.root.setAttribute('aria-labelledby', 'ax-cal-f-titlu');
            nod.appendChild(t);
            if (ev.sfarsit < ziAzi) {
                nod.appendChild(el('span', 'ax-cal-insigna', 'A avut loc'));
            }
            nod.appendChild(rand(c.data, zileRo(ev)));
            nod.appendChild(rand(c.ora, oreRo(ev, c)));
            if (ev.pret !== '') {
                nod.appendChild(rand(c.pret, ev.pret));
            }
            if (c.arataNota && ev.nota !== '') {
                nod.appendChild(el('p', 'ax-cal-f-nota', ev.nota));
            }
            if (ev.url) {
                var act = el('p', 'ax-cal-f-actiuni');
                var a = el('a', 'ax-cal-f-buton', c.buton);
                a.href = ev.url;
                act.appendChild(a);
                nod.appendChild(act);
            }
        };
    }

    function listaZilei(evenimente, ziua, c, ziAzi, laAlegere) {
        return function (nod) {
            var t = el('h3', 'ax-cal-f-titlu', c.alege);
            t.id = 'ax-cal-f-titlu';
            fereastra.root.setAttribute('aria-labelledby', 'ax-cal-f-titlu');
            nod.appendChild(t);
            nod.appendChild(rand(c.data, ziRo(ziua, true)));
            nod.appendChild(el('p', 'ax-cal-f-rand', c.indiciu));
            var ul = el('ul', 'ax-cal-alege');
            evenimente.forEach(function (ev) {
                var li = el('li');
                var b = el('button', 'ax-cal-alege-btn');
                b.type = 'button';
                b.appendChild(el('span', 'ax-cal-alege-titlu', ev.titlu));
                b.appendChild(el('span', 'ax-cal-alege-ora', (ev.sfarsit !== ev.zi ? zileRo(ev) + ', ' : '') + oreRo(ev, c)));
                b.addEventListener('click', function (e) {
                    e.stopPropagation();
                    laAlegere(ev);
                });
                li.appendChild(b);
                ul.appendChild(li);
            });
            nod.appendChild(ul);
        };
    }

    // ── Un calendar ────────────────────────────────────────────────────────────────────────────────────────────────

    function porneste(nod, c, nr) {
        if (nod.getAttribute('data-ax-cal') === '1') {
            return;
        }
        nod.setAttribute('data-ax-cal', '1');
        var toate = citesteEvenimente(nod);
        var vizibile = toate;
        var ziAzi = azi();
        var luna = dinCheie(ziAzi);
        luna = new Date(luna.getFullYear(), luna.getMonth(), 1, 12);
        var wrap = nod.closest ? nod.closest('.wcpc-calendar-wrap') : null;
        var filtru = wrap ? wrap.querySelector('select.wcpc-category-filter') : null;

        var cal = el('div', 'ax-cal');
        var antet = el('div', 'ax-cal-antet');
        var titlu = el('h2', 'ax-cal-titlu');
        titlu.id = 'ax-cal-titlu-' + nr;
        titlu.setAttribute('aria-live', 'polite');
        var nav = el('div', 'ax-cal-nav');
        var inainte = el('button', 'ax-cal-btn');
        inainte.type = 'button';
        inainte.setAttribute('aria-label', 'Luna trecută');
        inainte.appendChild(svgSageata(true));
        var dupa = el('button', 'ax-cal-btn');
        dupa.type = 'button';
        dupa.setAttribute('aria-label', 'Luna viitoare');
        dupa.appendChild(svgSageata(false));
        nav.appendChild(inainte);
        nav.appendChild(dupa);
        antet.appendChild(titlu);
        antet.appendChild(nav);
        var grila = el('div', 'ax-cal-grila');
        grila.setAttribute('role', 'table');
        grila.setAttribute('aria-labelledby', titlu.id);
        var gol = el('p', 'ax-cal-gol');
        gol.setAttribute('aria-live', 'polite');
        cal.appendChild(antet);
        cal.appendChild(grila);
        cal.appendChild(gol);
        nod.appendChild(cal);

        function peZi(k) {
            return vizibile.filter(function (ev) {
                return ev.zi <= k && ev.sfarsit >= k;
            });
        }

        function deschideEveniment(ev, tinta, fixata, inapoi) {
            arata(tinta, fixata, cardEveniment(ev, c, ziAzi, inapoi));
        }

        function deschideZiua(k, tinta) {
            var lista = peZi(k);
            if (lista.length === 0) {
                return;
            }
            var laAlegere = function (ev) {
                deschideEveniment(ev, tinta, true, { text: 'Înapoi', fa: function () { deschideZiua(k, tinta); } });
            };
            arata(tinta, true, listaZilei(lista, k, c, ziAzi, laAlegere));
        }

        function chip(ev, k) {
            var li = el('li');
            var b = el('button', 'ax-cal-chip' + (k !== ev.zi ? ' ax-cal-chip--continua' : '') + (ev.sfarsit < ziAzi ? ' ax-cal-chip--trecut' : ''));
            b.type = 'button';
            var ora = k === ev.zi && !ev.toataZiua ? ev.oraInceput : '';
            if (ora !== '') {
                b.appendChild(el('span', 'ax-cal-chip-ora', ora));
            }
            b.appendChild(el('span', 'ax-cal-chip-titlu', ev.titlu));
            b.setAttribute('aria-label', ev.titlu + ', ' + zileRo(ev) + ', ' + oreRo(ev, c));
            b.setAttribute('aria-haspopup', 'dialog');
            b.addEventListener('click', function (e) {
                e.preventDefault();
                deschideEveniment(ev, b, true, null);
            });
            b.addEventListener('mouseenter', function () {
                if (w.matchMedia && w.matchMedia('(hover: hover)').matches && !(fereastra.fixata && !fereastra.root.hidden)) {
                    deschideEveniment(ev, b, false, null);
                }
            });
            b.addEventListener('mouseleave', function () {
                if (!fereastra.fixata) {
                    ascundeCurand();
                }
            });
            li.appendChild(b);
            return li;
        }

        function deseneaza() {
            titlu.textContent = LUNI[luna.getMonth()] + ' ' + luna.getFullYear();
            goleste(grila);
            var cap = el('div', 'ax-cal-rand');
            cap.setAttribute('role', 'row');
            ZILE_SCURTE.forEach(function (z) {
                var h = el('div', 'ax-cal-cap', z);
                h.setAttribute('role', 'columnheader');
                cap.appendChild(h);
            });
            grila.appendChild(cap);
            // Prima zi a grilei: lunea dinaintea (sau din) prima zi a lunii; mereu 6 săptămâni.
            var start = new Date(luna.getFullYear(), luna.getMonth(), 1, 12);
            start.setDate(start.getDate() - ((start.getDay() + 6) % 7));
            var inLuna = 0;
            for (var s = 0; s < 6; s++) {
                var r = el('div', 'ax-cal-rand');
                r.setAttribute('role', 'row');
                for (var z = 0; z < 7; z++) {
                    var dt = new Date(start.getFullYear(), start.getMonth(), start.getDate() + s * 7 + z, 12);
                    var k = cheieZi(dt);
                    var ev = peZi(k);
                    var celula = el('div', 'ax-cal-zi' + (dt.getMonth() !== luna.getMonth() ? ' ax-cal-zi--alta' : '') + (k === ziAzi ? ' ax-cal-zi--azi' : '')
                        + (k < ziAzi ? ' ax-cal-zi--trecuta' : '') + (ev.length ? ' ax-cal-zi--are' : ''));
                    celula.setAttribute('role', 'cell');
                    celula.setAttribute('data-date', k);
                    if (k === ziAzi) {
                        celula.setAttribute('aria-current', 'date');
                    }
                    if (ev.length) {
                        var bz = el('button', 'ax-cal-zi-buton');
                        bz.type = 'button';
                        bz.setAttribute('aria-label', ziRo(k, true) + ': ' + ev.length + (ev.length === 1 ? ' eveniment' : ' evenimente'));
                        bz.setAttribute('aria-haspopup', 'dialog');
                        (function (cheie, buton) {
                            buton.addEventListener('click', function (e) {
                                e.preventDefault();
                                deschideZiua(cheie, buton);
                            });
                        }(k, bz));
                        celula.appendChild(bz);
                    }
                    var nr = el('span', 'ax-cal-nr', dt.getDate());
                    nr.setAttribute('aria-hidden', 'true');
                    celula.appendChild(nr);
                    if (ev.length) {
                        if (dt.getMonth() === luna.getMonth()) {
                            inLuna++;
                        }
                        var ul = el('ul', 'ax-cal-lista');
                        ev.slice(0, MAX_PE_ZI).forEach(function (x) {
                            ul.appendChild(chip(x, k));
                        });
                        celula.appendChild(ul);
                        if (ev.length > MAX_PE_ZI) {
                            var mai = el('button', 'ax-cal-mai-mult', '+' + (ev.length - MAX_PE_ZI) + ' încă');
                            mai.type = 'button';
                            (function (cheie, buton) {
                                buton.addEventListener('click', function (e) {
                                    e.preventDefault();
                                    deschideZiua(cheie, buton);
                                });
                            }(k, mai));
                            celula.appendChild(mai);
                        }
                        var numar = el('span', 'ax-cal-numar', ev.length);
                        numar.setAttribute('aria-hidden', 'true');
                        celula.appendChild(numar);
                    }
                    r.appendChild(celula);
                }
                grila.appendChild(r);
            }
            gol.textContent = inLuna === 0 ? 'Niciun eveniment în ' + LUNI[luna.getMonth()] + '.' : '';
        }

        inainte.addEventListener('click', function () {
            ascunde(false);
            luna = new Date(luna.getFullYear(), luna.getMonth() - 1, 1, 12);
            deseneaza();
        });
        dupa.addEventListener('click', function () {
            ascunde(false);
            luna = new Date(luna.getFullYear(), luna.getMonth() + 1, 1, 12);
            deseneaza();
        });
        if (filtru) {
            filtru.addEventListener('change', function () {
                var v = String(filtru.value || '');
                vizibile = v === '' ? toate : toate.filter(function (ev) {
                    return ev.categorii.indexOf(v) !== -1;
                });
                ascunde(false);
                deseneaza();
            });
        }
        deseneaza();
    }

    function pornesteTot() {
        var noduri = d.querySelectorAll('.wc-products-calendar');
        var lista = d.querySelector('.wcpc-product-date-field');
        if (!noduri.length && !lista) {
            return;
        }
        stil();
        if (!noduri.length) {
            return;
        }
        var c = config();
        faFereastra(c);
        for (var i = 0; i < noduri.length; i++) {
            porneste(noduri[i], c, i + 1);
        }
    }

    ax.calendar = { porneste: pornesteTot, decodeaza: decodeaza };
    ax.modul('calendar', 'dom', pornesteTot);
}(window, document));
