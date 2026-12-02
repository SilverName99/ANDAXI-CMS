/*
 * Editorul unui pachet (Produse → „Pachete produse”; views/admin/pachete-editor.php, pluginul pachete_produse).
 *
 * - conținutul: produsele magazinului (și cele ascunse din catalog sau inactive), căutate după nume sau SKU, fiecare o dată,
 *   cel mult `maxim`, cu cantitatea, descrierea proprie, ordinea ↑ ↓ și ✕; lista pleacă în `bundle_items_json`
 *   ([{id, qty, desc}], aceeași formă ca înainte, curățată la salvare de PacheteProduse::normalizeaza);
 * - perioadele prețului redus (`sale_price_periods_json`, [{start_date, end_date, sale_price}]);
 * - imaginea principală și galeria, din Galerie sau încărcate pe loc (POST /admin/products/image-upload, ca editorul produsului);
 * - slug-ul din nume la un pachet nou, bifa „Stoc din produsele componente”, Ctrl+S și întrebarea la plecarea cu modificări.
 */
(() => {
    'use strict';

    const formular = document.getElementById('pachet-form');
    if (!(formular instanceof HTMLFormElement)) {
        return;
    }
    let date = { id: 0, maxim: 12, candidate: [], csrf: '' };
    try {
        date = Object.assign(date, JSON.parse(document.getElementById('pachet-editor-date')?.textContent || '{}'));
    } catch {
        // Fără date: editorul arată ce e în pagină.
    }
    const MAXIM = Number(date.maxim || 12);
    const candidate = Array.isArray(date.candidate) ? date.candidate : [];
    const dupaId = new Map(candidate.map((p) => [Number(p.id), p]));
    const faraDiacritice = (text) => String(text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
    const el = (tag, clasa, text) => {
        const nod = document.createElement(tag);
        if (clasa) {
            nod.className = clasa;
        }
        if (text !== undefined) {
            nod.textContent = text;
        }
        return nod;
    };
    const imagineSau = (url) => (String(url || '').trim() !== '' ? String(url) : '/assets/img/product-placeholder.svg');
    const pozaCuRezerva = (img) => {
        img.addEventListener('error', () => {
            img.src = '/assets/img/product-placeholder.svg';
        }, { once: true });
    };

    // ── Conținutul pachetului ──
    const intrare = document.getElementById('p_bundle_items_json');
    const lista = document.getElementById('pachet-lista');
    const gol = document.getElementById('pachet-gol');
    const plin = document.getElementById('pachet-maxim');
    const cauta = document.getElementById('pachet-cauta');
    const rezultate = document.getElementById('pachet-rezultate');
    let elemente = [];
    try {
        const brut = JSON.parse(intrare instanceof HTMLInputElement ? intrare.value || '[]' : '[]');
        elemente = (Array.isArray(brut) ? brut : []).filter((e) => e && Number(e.id) > 0).slice(0, MAXIM)
            .map((e) => ({ id: Number(e.id), qty: String(e.qty || ''), desc: String(e.desc || '') }));
    } catch {
        elemente = [];
    }
    const sincronizeaza = () => {
        if (intrare instanceof HTMLInputElement) {
            intrare.value = JSON.stringify(elemente);
        }
    };
    const deseneaza = (focus) => {
        if (!(lista instanceof HTMLElement)) {
            return;
        }
        lista.innerHTML = '';
        elemente.forEach((element, index) => {
            const produs = dupaId.get(element.id);
            const rand = el('li', 'pachet-rand');
            rand.dataset.pachetRand = String(element.id);
            rand.appendChild(el('span', 'pachet-rand__nr', String(index + 1)));
            const poza = el('img', 'pachet-rand__poza');
            poza.alt = '';
            poza.loading = 'lazy';
            pozaCuRezerva(poza);
            poza.src = imagineSau(produs?.imagine);
            rand.appendChild(poza);
            const nume = el('span', 'pachet-rand__nume');
            nume.appendChild(el('strong', '', produs ? produs.nume : 'Produs #' + element.id + ' (șters)'));
            const detalii = [];
            if (produs?.sku) {
                detalii.push('SKU ' + produs.sku);
            }
            if (produs && !produs.activ) {
                detalii.push('inactiv');
            }
            if (produs?.ascuns) {
                detalii.push('ascuns din catalog');
            }
            if (detalii.length > 0) {
                nume.appendChild(el('br'));
                nume.appendChild(el('small', 'adm-text-slab', detalii.join(' · ')));
            }
            rand.appendChild(nume);
            const cantitate = el('input');
            cantitate.type = 'text';
            cantitate.maxLength = 24;
            cantitate.placeholder = 'Cantitate (ex: 2)';
            cantitate.value = element.qty;
            cantitate.dataset.pachetCantitate = String(index);
            cantitate.setAttribute('aria-label', 'Cantitatea: ' + (produs ? produs.nume : 'produsul ' + (index + 1)));
            rand.appendChild(cantitate);
            const descriere = el('input');
            descriere.type = 'text';
            descriere.maxLength = 400;
            descriere.placeholder = 'Descriere proprie (gol = descrierea scurtă a produsului)';
            descriere.value = element.desc;
            descriere.dataset.pachetDescriere = String(index);
            descriere.setAttribute('aria-label', 'Descrierea proprie: ' + (produs ? produs.nume : 'produsul ' + (index + 1)));
            rand.appendChild(descriere);
            const actiuni = el('span', 'pachet-rand__actiuni');
            [['↑', 'pachetSus', index === 0, 'Mută mai sus'], ['↓', 'pachetJos', index === elemente.length - 1, 'Mută mai jos'],
                ['✕', 'pachetScoate', false, 'Scoate din pachet']].forEach(([semn, cheie, dezactivat, titlu]) => {
                const buton = el('button', 'icon-btn' + (cheie === 'pachetScoate' ? ' danger' : ''), semn);
                buton.type = 'button';
                buton.title = titlu;
                buton.setAttribute('aria-label', titlu + ': ' + (produs ? produs.nume : 'produsul ' + (index + 1)));
                buton.dataset[cheie] = String(index);
                buton.disabled = Boolean(dezactivat);
                actiuni.appendChild(buton);
            });
            rand.appendChild(actiuni);
            lista.appendChild(rand);
        });
        if (gol) {
            gol.hidden = elemente.length > 0;
        }
        if (plin) {
            plin.hidden = elemente.length < MAXIM;
        }
        if (cauta instanceof HTMLInputElement) {
            cauta.disabled = elemente.length >= MAXIM;
        }
        sincronizeaza();
        if (focus) {
            lista.querySelector(focus)?.focus();
        }
    };
    let gasite = [];
    let ales = -1;
    const inchideRezultate = () => {
        if (rezultate) {
            rezultate.hidden = true;
            rezultate.innerHTML = '';
        }
        gasite = [];
        ales = -1;
        cauta?.removeAttribute('aria-activedescendant');
    };
    const marcheazaAles = () => {
        if (!rezultate) {
            return;
        }
        Array.from(rezultate.children).forEach((li, i) => li.setAttribute('aria-selected', i === ales ? 'true' : 'false'));
        if (ales >= 0 && rezultate.children[ales]) {
            cauta?.setAttribute('aria-activedescendant', rezultate.children[ales].id);
            rezultate.children[ales].scrollIntoView({ block: 'nearest' });
        }
    };
    const adauga = (id) => {
        if (elemente.length >= MAXIM || elemente.some((e) => e.id === id)) {
            return;
        }
        elemente.push({ id, qty: '1', desc: '' });
        inchideRezultate();
        if (cauta instanceof HTMLInputElement) {
            cauta.value = '';
        }
        deseneaza('[data-pachet-cantitate="' + (elemente.length - 1) + '"]');
    };
    const cautaAcum = () => {
        if (!(cauta instanceof HTMLInputElement) || !rezultate) {
            return;
        }
        const cuvinte = faraDiacritice(cauta.value).split(/\s+/).filter(Boolean);
        if (cuvinte.length === 0) {
            inchideRezultate();
            return;
        }
        gasite = candidate.filter((p) => {
            const text = faraDiacritice(p.nume + ' ' + (p.sku || ''));
            return cuvinte.every((c) => text.includes(c));
        }).slice(0, 30);
        rezultate.innerHTML = '';
        if (gasite.length === 0) {
            const nimic = el('li', '', 'Niciun produs nu se potrivește.');
            nimic.setAttribute('aria-disabled', 'true');
            rezultate.appendChild(nimic);
        }
        gasite.forEach((p, i) => {
            const li = el('li');
            li.id = 'pachet-gasit-' + p.id;
            li.setAttribute('role', 'option');
            const deja = elemente.some((e) => e.id === Number(p.id));
            if (deja) {
                li.setAttribute('aria-disabled', 'true');
            }
            const poza = el('img');
            poza.alt = '';
            poza.loading = 'lazy';
            pozaCuRezerva(poza);
            poza.src = imagineSau(p.imagine);
            li.appendChild(poza);
            const text = el('span');
            text.appendChild(el('strong', '', p.nume));
            const note = [p.sku ? 'SKU ' + p.sku : '', !p.activ ? 'inactiv' : '', p.ascuns ? 'ascuns din catalog' : '', deja ? 'deja în pachet' : '']
                .filter(Boolean).join(' · ');
            if (note !== '') {
                text.appendChild(el('br'));
                text.appendChild(el('small', 'adm-text-slab', note));
            }
            li.appendChild(text);
            li.addEventListener('mousedown', (ev) => {
                ev.preventDefault();
                if (!deja) {
                    adauga(Number(p.id));
                }
            });
            li.dataset.index = String(i);
            rezultate.appendChild(li);
        });
        rezultate.hidden = false;
        ales = gasite.findIndex((p) => !elemente.some((e) => e.id === Number(p.id)));
        marcheazaAles();
    };
    cauta?.addEventListener('input', cautaAcum);
    cauta?.addEventListener('blur', () => window.setTimeout(inchideRezultate, 120));
    cauta?.addEventListener('keydown', (ev) => {
        if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
            if (gasite.length === 0) {
                return;
            }
            ev.preventDefault();
            ales = (ales + (ev.key === 'ArrowDown' ? 1 : -1) + gasite.length) % gasite.length;
            marcheazaAles();
        } else if (ev.key === 'Enter') {
            ev.preventDefault();
            const p = gasite[ales];
            if (p && !elemente.some((e) => e.id === Number(p.id))) {
                adauga(Number(p.id));
            }
        } else if (ev.key === 'Escape' && rezultate && !rezultate.hidden) {
            ev.stopPropagation();
            inchideRezultate();
        }
    });
    lista?.addEventListener('input', (ev) => {
        const tinta = ev.target;
        if (!(tinta instanceof HTMLInputElement)) {
            return;
        }
        const iCant = tinta.dataset.pachetCantitate;
        const iDesc = tinta.dataset.pachetDescriere;
        if (iCant !== undefined && elemente[Number(iCant)]) {
            elemente[Number(iCant)].qty = tinta.value;
        } else if (iDesc !== undefined && elemente[Number(iDesc)]) {
            elemente[Number(iDesc)].desc = tinta.value;
        }
        sincronizeaza();
    });
    lista?.addEventListener('click', (ev) => {
        const tinta = ev.target instanceof Element ? ev.target.closest('button') : null;
        if (!(tinta instanceof HTMLButtonElement)) {
            return;
        }
        const { pachetSus, pachetJos, pachetScoate } = tinta.dataset;
        let focus = '';
        if (pachetScoate !== undefined) {
            elemente.splice(Number(pachetScoate), 1);
            focus = elemente.length > 0 ? '[data-pachet-scoate="' + Math.min(Number(pachetScoate), elemente.length - 1) + '"]' : '';
            if (elemente.length === 0) {
                window.setTimeout(() => cauta?.focus(), 0);
            }
        } else if (pachetSus !== undefined) {
            const i = Number(pachetSus);
            if (i > 0) {
                [elemente[i - 1], elemente[i]] = [elemente[i], elemente[i - 1]];
                focus = '[data-pachet-sus="' + Math.max(i - 1, 1) + '"]';
                if (i - 1 === 0) {
                    focus = '[data-pachet-jos="0"]';
                }
            }
        } else if (pachetJos !== undefined) {
            const i = Number(pachetJos);
            if (i < elemente.length - 1) {
                [elemente[i], elemente[i + 1]] = [elemente[i + 1], elemente[i]];
                focus = i + 1 === elemente.length - 1 ? '[data-pachet-sus="' + (i + 1) + '"]' : '[data-pachet-jos="' + (i + 1) + '"]';
            }
        } else {
            return;
        }
        deseneaza(focus);
    });
    deseneaza('');

    // ── Perioadele prețului redus ──
    const perioadeIntrare = document.getElementById('p_sale_price_periods_json');
    const perioadeLista = document.getElementById('pachet-perioade');
    let perioade = [];
    try {
        const brut = JSON.parse(perioadeIntrare instanceof HTMLInputElement ? perioadeIntrare.value || '[]' : '[]');
        perioade = (Array.isArray(brut) ? brut : []).map((p) => ({
            start_date: String(p.start_date || p.start || '').slice(0, 10),
            end_date: String(p.end_date || p.end || '').slice(0, 10),
            sale_price: p.sale_price ?? p.price ?? '',
        }));
    } catch {
        perioade = [];
    }
    const scriePerioade = () => {
        if (perioadeIntrare instanceof HTMLInputElement) {
            perioadeIntrare.value = JSON.stringify(perioade.filter((p) => p.start_date && p.end_date && String(p.sale_price) !== ''));
        }
    };
    const desenarePerioade = () => {
        if (!(perioadeLista instanceof HTMLElement)) {
            return;
        }
        perioadeLista.innerHTML = '';
        perioade.forEach((p, i) => {
            const rand = el('div', 'pachet-perioada');
            [['start_date', 'date', 'De la'], ['end_date', 'date', 'Până la'], ['sale_price', 'number', 'Preț (RON)']].forEach(([cheie, tip, eticheta]) => {
                const camp = el('label', 'field');
                camp.appendChild(el('span', 'adm-text-slab', eticheta));
                const input = el('input');
                input.type = tip;
                if (tip === 'number') {
                    input.step = '0.01';
                    input.min = '0';
                }
                input.value = String(p[cheie] ?? '');
                input.addEventListener('input', () => {
                    perioade[i][cheie] = input.value;
                    scriePerioade();
                });
                camp.appendChild(input);
                rand.appendChild(camp);
            });
            const scoate = el('button', 'icon-btn danger', '✕');
            scoate.type = 'button';
            scoate.title = 'Scoate perioada';
            scoate.setAttribute('aria-label', 'Scoate perioada ' + (i + 1));
            scoate.addEventListener('click', () => {
                perioade.splice(i, 1);
                desenarePerioade();
                scriePerioade();
                formular.dispatchEvent(new Event('input'));
            });
            rand.appendChild(scoate);
            perioadeLista.appendChild(rand);
        });
    };
    document.getElementById('pachet-perioada-adauga')?.addEventListener('click', () => {
        perioade.push({ start_date: '', end_date: '', sale_price: '' });
        desenarePerioade();
        perioadeLista?.querySelector('.pachet-perioada:last-child input')?.focus();
    });
    desenarePerioade();

    // ── Imaginile ──
    const imagineIntrare = document.getElementById('p_image_url');
    const imaginePrevizualizare = document.getElementById('p_image_preview');
    const imagineEticheta = document.getElementById('p_image_label');
    const galerieIntrare = document.getElementById('p_gallery_images_json');
    const galerieLista = document.getElementById('pachet-galerie');
    let galerie = [];
    try {
        const brut = JSON.parse(galerieIntrare instanceof HTMLInputElement ? galerieIntrare.value || '[]' : '[]');
        galerie = (Array.isArray(brut) ? brut : []).map((u) => String(u || '').trim()).filter(Boolean);
    } catch {
        galerie = [];
    }
    const desenareGalerie = () => {
        if (galerieIntrare instanceof HTMLInputElement) {
            galerieIntrare.value = JSON.stringify(galerie);
        }
        if (!(galerieLista instanceof HTMLElement)) {
            return;
        }
        galerieLista.innerHTML = '';
        galerie.forEach((url, i) => {
            const element = el('div', 'product-gallery-selected-item');
            const poza = el('img');
            poza.alt = '';
            pozaCuRezerva(poza);
            poza.src = url;
            element.appendChild(poza);
            const scoate = el('button', '', 'Scoate');
            scoate.type = 'button';
            scoate.setAttribute('aria-label', 'Scoate imaginea secundară ' + (i + 1));
            scoate.addEventListener('click', () => {
                galerie.splice(i, 1);
                desenareGalerie();
                formular.dispatchEvent(new Event('input'));
            });
            element.appendChild(scoate);
            galerieLista.appendChild(element);
        });
    };
    desenareGalerie();
    const fereastra = document.getElementById('pachet-poze');
    const grila = document.getElementById('pachet-poze-grila');
    let tinta = 'principala';
    let inapoi = null;
    const alegePoza = (url) => {
        if (tinta === 'galerie') {
            if (!galerie.includes(url)) {
                galerie.push(url);
            }
            desenareGalerie();
        } else {
            if (imagineIntrare instanceof HTMLInputElement) {
                imagineIntrare.value = url;
            }
            if (imaginePrevizualizare instanceof HTMLImageElement) {
                imaginePrevizualizare.src = imagineSau(url);
            }
            if (imagineEticheta) {
                imagineEticheta.textContent = url;
            }
        }
        formular.dispatchEvent(new Event('input'));
        inchideFereastra();
    };
    const deschideFereastra = (cum, buton) => {
        tinta = cum;
        inapoi = buton;
        fereastra?.classList.add('open');
        document.getElementById('pachet-poze-cauta')?.focus();
    };
    const inchideFereastra = () => {
        fereastra?.classList.remove('open');
        if (inapoi instanceof HTMLElement) {
            inapoi.focus();
        }
    };
    document.querySelectorAll('[data-pachet-poza]').forEach((buton) => {
        buton.addEventListener('click', () => deschideFereastra(buton.getAttribute('data-pachet-poza') || 'principala', buton));
    });
    fereastra?.querySelector('[data-pachet-poze-inchide]')?.addEventListener('click', inchideFereastra);
    fereastra?.addEventListener('click', (ev) => {
        if (ev.target === fereastra) {
            inchideFereastra();
        }
    });
    fereastra?.addEventListener('keydown', (ev) => {
        if (ev.key === 'Escape') {
            ev.stopPropagation();
            inchideFereastra();
        }
    });
    grila?.addEventListener('click', (ev) => {
        const buton = ev.target instanceof Element ? ev.target.closest('[data-image-url]') : null;
        if (buton) {
            alegePoza(buton.getAttribute('data-image-url') || '');
        }
    });
    document.getElementById('pachet-poze-cauta')?.addEventListener('input', (ev) => {
        const text = faraDiacritice(ev.target instanceof HTMLInputElement ? ev.target.value : '');
        grila?.querySelectorAll('[data-image-url]').forEach((buton) => {
            buton.hidden = text !== '' && !faraDiacritice(buton.getAttribute('data-search') || '').includes(text);
        });
    });
    document.getElementById('pachet-poze-incarca')?.addEventListener('change', (ev) => {
        const camp = ev.target;
        const mesaj = document.getElementById('pachet-poze-mesaj');
        if (!(camp instanceof HTMLInputElement) || !camp.files || camp.files.length === 0) {
            return;
        }
        const trimis = new FormData();
        trimis.append('image_file', camp.files[0]);
        trimis.append('_csrf', String(date.csrf || ''));
        if (mesaj) {
            mesaj.textContent = 'Se încarcă…';
        }
        fetch('/admin/products/image-upload', {
            method: 'POST', body: trimis, credentials: 'same-origin', headers: { Accept: 'application/json' },
        }).then((r) => r.json()).then((rez) => {
            if (rez && rez.ok && rez.url) {
                if (mesaj) {
                    mesaj.textContent = 'Imaginea a fost încărcată.';
                }
                alegePoza(String(rez.url));
            } else if (mesaj) {
                mesaj.textContent = (rez && rez.message) || 'Încărcarea nu a mers.';
            }
        }).catch(() => {
            if (mesaj) {
                mesaj.textContent = 'Încărcarea nu a mers. Încearcă din nou.';
            }
        }).finally(() => {
            camp.value = '';
        });
    });

    // ── Slug-ul unui pachet nou, din nume (până îl schimbă omul) ──
    const nume = document.getElementById('p_name');
    const slug = document.getElementById('p_slug');
    let slugAtins = !(slug instanceof HTMLInputElement) || slug.dataset.slugAutomat !== '1' || slug.value !== '';
    slug?.addEventListener('input', () => {
        slugAtins = true;
    });
    nume?.addEventListener('input', () => {
        if (slugAtins || !(slug instanceof HTMLInputElement) || !(nume instanceof HTMLInputElement)) {
            return;
        }
        slug.value = faraDiacritice(nume.value).replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 180);
    });

    // ── Bifa „Stoc din produsele componente” ──
    const bifaStoc = document.getElementById('p_bundle_stock_from_components');
    const notaStoc = document.getElementById('pachet-stoc-componente');
    bifaStoc?.addEventListener('change', () => {
        if (notaStoc) {
            notaStoc.hidden = !(bifaStoc instanceof HTMLInputElement && bifaStoc.checked);
        }
    });

    // ── Salvarea: Ctrl+S și întrebarea la plecarea cu modificări nesalvate ──
    let modificat = false;
    formular.addEventListener('input', () => {
        modificat = true;
    });
    formular.addEventListener('change', () => {
        modificat = true;
    });
    lista?.addEventListener('click', () => {
        modificat = true;
    });
    formular.addEventListener('submit', (ev) => {
        sincronizeaza();
        scriePerioade();
        if (elemente.some((e) => !dupaId.has(e.id))) {
            // Un produs șters între timp: rămâne în pachet doar dacă omul vrea (de obicei se scoate).
            if (!window.confirm('Pachetul conține un produs șters. Salvezi așa?')) {
                ev.preventDefault();
                return;
            }
        }
        modificat = false;
    });
    window.addEventListener('beforeunload', (ev) => {
        if (modificat) {
            ev.preventDefault();
            ev.returnValue = '';
        }
    });
    document.addEventListener('keydown', (ev) => {
        if ((ev.ctrlKey || ev.metaKey) && !ev.altKey && String(ev.key).toLowerCase() === 's') {
            ev.preventDefault();
            formular.requestSubmit();
        }
    });
})();
