/*
 * Conținut → bunny.net (views/admin/bunny-media.php, pluginul fisiere_cloud; docs/PLUGINURI.md, „Fișiere în cloud”):
 *
 * - fișierele și folderele trase din calculator (doar o tragere care vine din sistem, cu „Files”): urcate câte unul pe cerere,
 *   3 deodată, cu progresul fiecăruia; folderele cu structura lor (webkitGetAsEntry, `subpath`), lăsate pe pagină (folderul
 *   deschis) sau pe un folder; peste 64 MB refuzat înainte de trimitere; peste 500 de fișiere, o întrebare întâi;
 * - un fișier tras din pagină pe desktop: copie (`DownloadURL`, Chrome și Edge; un fișier pe tragere), descărcat de server cu
 *   sesiunea omului (`drag=1`: un refuz e 403, nu pagina de logare); nimic nu se șterge;
 * - mutarea: un fișier sau folder (sau toate cele bifate) tras pe un folder, pe o bucată din calea de sus sau pe „↰ Sus”, ori
 *   „Mută în…” cu alegerea folderului; întâi verificările (`simulare=1`: Galeria, parola), apoi câte o cerere pe element;
 *   „Anulează” 10 minute (ținut în sessionStorage peste reîncărcare; serverul verifică din nou);
 * - „Descarcă selecția (ZIP)”: doar oprește trimiterea fără nimic bifat (arhiva o face serverul).
 *
 * Fără biblioteci; cererile cu `Accept: application/json` și jetonul formularului în `X-CSRF-Token`.
 */
(() => {
    'use strict';

    const date = document.getElementById('bunny-date');
    if (!date) {
        return;
    }
    const CALE = date.dataset.path || '';
    const JETON = date.dataset.csrf || '';
    const MAXIM = Number(date.dataset.max || 0);
    const POATE_URCA = date.dataset.upload === '1';
    const POATE_MUTA = date.dataset.move === '1';
    const RADACINA = date.dataset.root || '/';
    const TIP_INTERN = 'application/x-bunny-elemente';
    const PARALEL = 3;
    const PRAG_INTREBARE = 500;
    const ANULARE_MS = 10 * 60 * 1000;
    const CHEIE_ANULARE = 'bunny-anulare';

    const $ = (id) => document.getElementById(id);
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
    const numeFolder = (cale) => (cale === '' ? RADACINA : cale.split('/').pop());
    const marime = (octeti) => (octeti >= 1048576 ? (octeti / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(octeti / 1024)) + ' KB');

    /** POST cu jetonul; întoarce {status, json}. */
    const trimite = async (url, campuri) => {
        const corp = new URLSearchParams();
        Object.entries(campuri).forEach(([cheie, valoare]) => corp.append(cheie, String(valoare)));
        corp.append('_csrf', JETON);
        try {
            const raspuns = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-CSRF-Token': JETON },
                body: corp,
            });
            let json = {};
            try {
                json = await raspuns.json();
            } catch {
                json = { ok: false, error: 'Serverul a răspuns neașteptat (' + raspuns.status + ').' };
            }
            return { status: raspuns.status, json };
        } catch {
            return { status: 0, json: { ok: false, error: 'Nu am putut contacta serverul. Verifică legătura la internet.' } };
        }
    };

    // ── Panoul de progres ──
    const progres = $('bunny-progres');
    const progresLista = $('bunny-progres-lista');
    const progresTitlu = $('bunny-progres-titlu');
    const randProgres = (text) => {
        progres.hidden = false;
        $('bunny-progres-inchide').hidden = true;
        $('bunny-progres-subsol').hidden = true;
        const rand = el('li', 'bunny-progres-rand');
        const eticheta = el('span', 'bunny-progres-nume', text);
        const bara = el('progress');
        bara.max = 100;
        bara.value = 0;
        const stare = el('span', 'bunny-progres-stare', 'în așteptare');
        rand.append(eticheta, bara, stare);
        progresLista.append(rand);
        return {
            procent: (p) => {
                bara.value = p;
                stare.textContent = p + '%';
            },
            gata: (text) => {
                bara.value = 100;
                rand.classList.add('is-ok');
                stare.textContent = text || 'gata';
            },
            eroare: (text) => {
                rand.classList.add('is-eroare');
                stare.textContent = text;
            },
        };
    };
    const terminaProgres = (titlu, reincarca) => {
        progresTitlu.textContent = titlu;
        $('bunny-progres-inchide').hidden = false;
        $('bunny-progres-subsol').hidden = false;
        if (reincarca) {
            window.setTimeout(() => window.location.reload(), 1200);
        }
    };
    $('bunny-progres-inchide')?.addEventListener('click', () => {
        progres.hidden = true;
        progresLista.textContent = '';
    });
    $('bunny-progres-reincarca')?.addEventListener('click', () => window.location.reload());

    // ── Urcarea: fișierele și folderele trase din calculator ──
    const tragereDinSistem = (e) => {
        const tipuri = Array.from((e.dataTransfer && e.dataTransfer.types) || []);
        return tipuri.includes('Files') && !tipuri.includes(TIP_INTERN);
    };

    /** Toate fișierele dintr-o intrare (fișier sau folder, oricât de adânc), cu calea relativă a folderului lor. */
    const citesteIntrare = async (intrare, subcale, rezultat) => {
        if (intrare.isFile) {
            const fisier = await new Promise((rezolva) => intrare.file(rezolva, () => rezolva(null)));
            if (fisier) {
                rezultat.push({ fisier, subcale });
            }
            return;
        }
        if (!intrare.isDirectory) {
            return;
        }
        const cititor = intrare.createReader();
        const cale = subcale === '' ? intrare.name : subcale + '/' + intrare.name;
        // readEntries dă rezultatele în tranșe (câte 100 în Chrome): se cheamă până întoarce o listă goală.
        for (;;) {
            const tranșa = await new Promise((rezolva) => cititor.readEntries(rezolva, () => rezolva([])));
            if (tranșa.length === 0) {
                break;
            }
            for (const copil of tranșa) {
                await citesteIntrare(copil, cale, rezultat);
            }
        }
    };

    const fisiereDinTragere = async (dataTransfer) => {
        const rezultat = [];
        const intrari = Array.from(dataTransfer.items || [])
            .filter((item) => item.kind === 'file')
            .map((item) => (typeof item.webkitGetAsEntry === 'function' ? item.webkitGetAsEntry() : null));
        if (intrari.length > 0 && intrari.every((intrare) => intrare)) {
            for (const intrare of intrari) {
                await citesteIntrare(intrare, '', rezultat);
            }
            return rezultat;
        }
        // Fără webkitGetAsEntry: doar fișierele de pe primul nivel.
        return Array.from(dataTransfer.files || []).map((fisier) => ({ fisier, subcale: '' }));
    };

    const urcaUnul = (fisier, folder, subcale, rand) => new Promise((rezolva) => {
        const formular = new FormData();
        formular.append('path', folder);
        formular.append('subpath', subcale);
        formular.append('_csrf', JETON);
        formular.append('files[0]', fisier, fisier.name);
        const xhr = new XMLHttpRequest();
        xhr.open('POST', '/admin/bunny/upload');
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-CSRF-Token', JETON);
        xhr.upload.addEventListener('progress', (e) => {
            if (e.lengthComputable) {
                rand.procent(Math.min(99, Math.round((e.loaded / e.total) * 100)));
            }
        });
        xhr.addEventListener('load', () => {
            let json = {};
            try {
                json = JSON.parse(xhr.responseText);
            } catch {
                json = { ok: false, error: 'Serverul a răspuns neașteptat (' + xhr.status + ').' };
            }
            if (xhr.status === 200 && json.ok) {
                const urcat = (json.files || [])[0] || {};
                rand.gata(urcat.renamed ? 'gata, ca „' + urcat.name + '” (numele era luat)' : 'gata');
                rezolva(true);
            } else {
                rand.eroare(json.error || (json.errors || [])[0] || 'eroare ' + xhr.status);
                rezolva(false);
            }
        });
        xhr.addEventListener('error', () => {
            rand.eroare('legătura s-a întrerupt');
            rezolva(false);
        });
        xhr.send(formular);
    });

    const urca = async (lista, folder) => {
        if (lista.length === 0) {
            return;
        }
        if (lista.length > PRAG_INTREBARE && !window.confirm('Ai tras ' + lista.length + ' de fișiere. Le urc pe toate în „'
            + numeFolder(folder) + '”? Durează ceva; nu închide pagina până nu termină.')) {
            return;
        }
        progresLista.textContent = '';
        progresTitlu.textContent = 'Se urcă ' + lista.length + (lista.length === 1 ? ' fișier' : ' fișiere') + ' în „' + numeFolder(folder) + '”…';
        const coada = lista.map(({ fisier, subcale }) => {
            const rand = randProgres((subcale ? subcale + '/' : '') + fisier.name + ' (' + marime(fisier.size) + ')');
            return { fisier, subcale, rand };
        });
        let reusite = 0;
        let esuate = 0;
        const lucrator = async () => {
            while (coada.length > 0) {
                const { fisier, subcale, rand } = coada.shift();
                if (MAXIM > 0 && fisier.size > MAXIM) {
                    rand.eroare('prea mare: limita e ' + Math.round(MAXIM / 1048576) + ' MB pe fișier');
                    esuate++;
                    continue;
                }
                if (await urcaUnul(fisier, folder, subcale, rand)) {
                    reusite++;
                } else {
                    esuate++;
                }
            }
        };
        await Promise.all(Array.from({ length: PARALEL }, lucrator));
        terminaProgres(esuate === 0
            ? 'Gata: ' + reusite + (reusite === 1 ? ' fișier urcat.' : ' fișiere urcate.')
            : reusite + ' urcate, ' + esuate + ' cu eroare (mai sus).', esuate === 0);
    };

    // ── Ținta unei tragere: un folder, o bucată din cale, „↰ Sus” (data-bunny-drop) sau pagina ──
    const zona = $('bunny-drop');
    const zonaText = $('bunny-drop-text');
    let tintaActiva = null;
    let adancime = 0;
    const marcheaza = (tinta) => {
        if (tintaActiva === tinta) {
            return;
        }
        tintaActiva?.classList.remove('bunny-drop-tinta');
        tintaActiva = tinta;
        tintaActiva?.classList.add('bunny-drop-tinta');
    };
    const tintaDin = (e) => (e.target instanceof Element ? e.target.closest('[data-bunny-drop]') : null);
    const ascundeZona = () => {
        adancime = 0;
        if (zona) {
            zona.hidden = true;
        }
        marcheaza(null);
    };

    if (POATE_URCA && zona) {
        document.addEventListener('dragenter', (e) => {
            if (!tragereDinSistem(e)) {
                return;
            }
            adancime++;
            zona.hidden = false;
        });
        document.addEventListener('dragleave', (e) => {
            if (!tragereDinSistem(e)) {
                return;
            }
            adancime = Math.max(0, adancime - 1);
            if (adancime === 0) {
                ascundeZona();
            }
        });
        document.addEventListener('dragover', (e) => {
            if (!tragereDinSistem(e)) {
                return;
            }
            e.preventDefault();
            e.dataTransfer.dropEffect = 'copy';
            const tinta = tintaDin(e);
            marcheaza(tinta);
            if (zonaText) {
                zonaText.textContent = 'Lasă fișierele aici ca să le urci în „' + numeFolder(tinta ? tinta.dataset.bunnyDrop || '' : CALE) + '”';
            }
        });
        document.addEventListener('drop', async (e) => {
            if (!tragereDinSistem(e)) {
                return;
            }
            e.preventDefault();
            const tinta = tintaDin(e);
            const folder = tinta ? tinta.dataset.bunnyDrop || '' : CALE;
            ascundeZona();
            urca(await fisiereDinTragere(e.dataTransfer), folder);
        });
    }

    // ── Tragerea din pagină: copie pe desktop (DownloadURL) și mutarea pe un folder ──
    const bifate = () => Array.from(document.querySelectorAll('.bunny-item-checkbox:checked')).map((cutie) => ({
        path: cutie.value,
        type: cutie.name === 'folders[]' ? 'folder' : 'file',
    }));

    document.querySelectorAll('[data-bunny-item][draggable="true"]').forEach((card) => {
        card.addEventListener('dragstart', (e) => {
            // Un link din card (de exemplu „Deschide”, adresa CDN) se trage ca link, nu ca fișier.
            if (e.target instanceof Element && e.target !== card && e.target.closest('a[href]')) {
                return;
            }
            const element = { path: card.dataset.path || '', type: card.dataset.bunnyItem === 'folder' ? 'folder' : 'file' };
            const cutie = card.querySelector('.bunny-item-checkbox');
            const lista = cutie && cutie.checked ? bifate() : [element];
            e.dataTransfer.effectAllowed = 'copyMove';
            if (POATE_MUTA) {
                e.dataTransfer.setData(TIP_INTERN, JSON.stringify(lista));
            }
            if (element.type === 'file' && card.dataset.download) {
                // Un singur fișier pe tragere (Chrome, Edge): „tipul:numele:adresa absolută”. Lăsat pe desktop, browserul îl
                // descarcă el, cu cookie-ul sesiunii; fișierul rămâne în bunny.net.
                // Numele nu are voie să aibă „:” (despărțitorul): altfel browserul ar lua restul drept adresă și n-ar descărca nimic.
                const adresa = new URL(card.dataset.download, window.location.href).href;
                e.dataTransfer.setData('DownloadURL', 'application/octet-stream:' + (card.dataset.name || 'fisier').replace(/:/g, '_') + ':' + adresa);
            }
            card.classList.add('is-dragging');
        });
        card.addEventListener('dragend', () => {
            card.classList.remove('is-dragging');
            marcheaza(null);
        });
    });

    if (POATE_MUTA) {
        const elementeTrase = (e) => {
            try {
                const lista = JSON.parse(e.dataTransfer.getData(TIP_INTERN) || '[]');
                return Array.isArray(lista) ? lista : [];
            } catch {
                return [];
            }
        };
        document.addEventListener('dragover', (e) => {
            const tipuri = Array.from((e.dataTransfer && e.dataTransfer.types) || []);
            if (!tipuri.includes(TIP_INTERN)) {
                return;
            }
            const tinta = tintaDin(e);
            marcheaza(tinta);
            if (tinta) {
                e.preventDefault();
                e.dataTransfer.dropEffect = 'move';
            }
        });
        document.addEventListener('drop', (e) => {
            const tipuri = Array.from((e.dataTransfer && e.dataTransfer.types) || []);
            if (!tipuri.includes(TIP_INTERN)) {
                return;
            }
            const tinta = tintaDin(e);
            marcheaza(null);
            if (!tinta) {
                return;
            }
            e.preventDefault();
            const destinatie = tinta.dataset.bunnyDrop || '';
            const lista = elementeTrase(e).filter((element) => element.path !== destinatie);
            if (lista.length > 0) {
                muta(lista, destinatie);
            }
        });
    }

    // ── Mutarea: verificările întâi, apoi câte o cerere pe element ──
    const muta = async (lista, destinatie) => {
        const verificari = [];
        for (const element of lista) {
            verificari.push(await trimite('/admin/bunny/move', {
                path: CALE, target: element.path, type: element.type, destination: destinatie, simulare: '1',
            }));
        }
        const refuzate = verificari.filter((v) => !v.json.ok);
        // Doar ce a trecut verificările (cele deja în folderul ales se sar în tăcere).
        const deMutat = lista.filter((_, i) => verificari[i].json.ok === true && verificari[i].json.simulare === true);
        const galerie = verificari.reduce((suma, v) => suma + Number(v.json.gallery || 0), 0);
        const randuri = ['Muți ' + (deMutat.length === 1 ? '„' + deMutat[0].path.split('/').pop() + '”' : deMutat.length + ' elemente')
            + ' în „' + numeFolder(destinatie) + '”?'];
        if (refuzate.length > 0) {
            randuri.push('', 'Nu se pot muta:', ...refuzate.map((v) => '• ' + (v.json.error || 'eroare')));
        }
        if (verificari.some((v) => v.json.renamed)) {
            randuri.push('', 'Un nume e deja luat acolo: primește „-1” (nimic nu se suprascrie).');
        }
        if (galerie > 0) {
            randuri.push('', 'ATENȚIE: ' + galerie + (galerie === 1 ? ' poză din Galerie folosește' : ' poze din Galerie folosesc')
                + ' adresa de acum. După mutare nu se mai văd pe site până nu le pui din nou (iar CDN-ul poate arăta adresa veche încă o vreme).');
        }
        if (verificari.some((v) => v.json.left_protected)) {
            randuri.push('', 'ATENȚIE: ies dintr-un folder cu parolă. În locul nou le vede oricine are acces la fișiere (se scrie în Jurnal activitate).');
        }
        if (verificari.some((v) => v.json.into_protected)) {
            randuri.push('', 'Intră într-un folder cu parolă: de acum le vede doar cine îl deschide.');
        }
        if (deMutat.length === 0) {
            window.alert(randuri.slice(1).join('\n').trim() || 'Nimic de mutat.');
            return;
        }
        if (!window.confirm(randuri.join('\n'))) {
            return;
        }
        $('bunny-move-modal')?.classList.remove('open');
        progresLista.textContent = '';
        progresTitlu.textContent = 'Se mută în „' + numeFolder(destinatie) + '”…';
        const anulari = [];
        let esuate = 0;
        for (const element of deMutat) {
            const rand = randProgres(element.path.split('/').pop() + (element.type === 'folder' ? '/' : ''));
            rand.procent(50);
            const { status, json } = await trimite('/admin/bunny/move', {
                path: CALE, target: element.path, type: element.type, destination: destinatie,
            });
            if (status === 200 && json.ok) {
                rand.gata(json.renamed ? 'mutat, ca „' + json.name + '”' : 'mutat');
                if (json.anulare) {
                    anulari.push(json.anulare);
                }
            } else {
                rand.eroare(json.error || 'eroare ' + status);
                esuate++;
            }
        }
        if (anulari.length > 0) {
            try {
                window.sessionStorage.setItem(CHEIE_ANULARE, JSON.stringify({
                    ids: anulari, la: Date.now(), text: anulari.length + (anulari.length === 1 ? ' element mutat' : ' elemente mutate')
                        + ' în „' + numeFolder(destinatie) + '”.',
                }));
            } catch {
                // Fără sessionStorage: „Anulează” apare doar până la reîncărcare.
            }
            arataAnularea();
        }
        terminaProgres(esuate === 0 ? 'Gata: mutate.' : (deMutat.length - esuate) + ' mutate, ' + esuate + ' cu eroare (mai sus).', esuate === 0);
    };

    // ── „Anulează” (10 minute) ──
    const anulare = $('bunny-anulare');
    const anulareCurenta = () => {
        try {
            const salvat = JSON.parse(window.sessionStorage.getItem(CHEIE_ANULARE) || 'null');
            if (salvat && Array.isArray(salvat.ids) && Date.now() - Number(salvat.la || 0) < ANULARE_MS) {
                return salvat;
            }
            window.sessionStorage.removeItem(CHEIE_ANULARE);
        } catch {
            // ignorat
        }
        return null;
    };
    const arataAnularea = () => {
        const salvat = anulareCurenta();
        if (!anulare || !salvat) {
            if (anulare) {
                anulare.hidden = true;
            }
            return;
        }
        $('bunny-anulare-text').textContent = salvat.text || 'Mutare făcută.';
        anulare.hidden = false;
        window.setTimeout(arataAnularea, Math.max(1000, ANULARE_MS - (Date.now() - Number(salvat.la || 0))));
    };
    $('bunny-anulare-buton')?.addEventListener('click', async () => {
        const salvat = anulareCurenta();
        if (!salvat) {
            arataAnularea();
            return;
        }
        progresLista.textContent = '';
        progresTitlu.textContent = 'Se anulează mutarea…';
        let esuate = 0;
        for (const id of salvat.ids.slice().reverse()) {
            const rand = randProgres('înapoi');
            const { status, json } = await trimite('/admin/bunny/move/undo', { path: CALE, id });
            if (status === 200 && json.ok) {
                rand.gata('adus înapoi' + (json.renamed ? ', ca „' + json.name + '”' : ''));
            } else {
                rand.eroare(json.error || 'eroare ' + status);
                esuate++;
            }
        }
        try {
            window.sessionStorage.removeItem(CHEIE_ANULARE);
        } catch {
            // ignorat
        }
        anulare.hidden = true;
        terminaProgres(esuate === 0 ? 'Mutarea a fost anulată.' : 'Unele elemente n-au putut fi aduse înapoi (mai sus).', esuate === 0);
    });
    $('bunny-anulare-inchide')?.addEventListener('click', () => {
        anulare.hidden = true;
    });
    arataAnularea();

    // ── „Mută în…”: alegerea folderului, răsfoit pe rând (și cu tastatura: focusul intră în fereastră, rămâne în ea cu Tab,
    // Esc o închide și îl pune înapoi pe „Mută în…”) ──
    const butonMuta = $('bunny-move-open');
    const fereastra = $('bunny-move-modal');
    let caleAleasa = CALE;
    let deMutatAles = [];
    let cerereFoldere = 0;
    let deschisaDe = null;
    // Fereastra devine vizibilă abia după primul pas al tranziției ei (app.css, .modal-overlay: 0,2 s): până atunci focus() nu prinde.
    const focuseaza = (nod) => {
        if (!nod) {
            return;
        }
        nod.focus();
        if (document.activeElement !== nod) {
            window.setTimeout(() => fereastra.classList.contains('open') && nod.focus(), 220);
        }
    };
    const inchideFereastra = () => {
        fereastra.classList.remove('open');
        if (deschisaDe && document.contains(deschisaDe)) {
            deschisaDe.focus();
        }
        deschisaDe = null;
    };
    const deschideFolder = async (cale) => {
        // Doar răspunsul ultimului folder ales contează (unul mai vechi, venit după, ar arăta alte subfoldere).
        const cerere = ++cerereFoldere;
        caleAleasa = cale;
        const lista = $('bunny-move-lista');
        const nav = $('bunny-move-cale');
        const avertisment = $('bunny-move-avertisment');
        avertisment.hidden = true;
        nav.textContent = '';
        let pana = '';
        const segmente = [{ name: RADACINA, path: '' }, ...cale.split('/').filter(Boolean).map((segment) => {
            pana = pana === '' ? segment : pana + '/' + segment;
            return { name: segment, path: pana };
        })];
        segmente.forEach((segment, i) => {
            if (i > 0) {
                nav.append(el('span', '', ' / '));
            }
            const buton = el('button', 'bunny-move-segment', segment.name);
            buton.type = 'button';
            buton.addEventListener('click', () => deschideFolder(segment.path));
            nav.append(buton);
        });
        lista.textContent = '';
        lista.append(el('li', 'bunny-muted', 'Se încarcă…'));
        let raspuns;
        try {
            const r = await fetch('/admin/bunny/folders/list?path=' + encodeURIComponent(cale), {
                credentials: 'same-origin', headers: { Accept: 'application/json' },
            });
            raspuns = { status: r.status, json: await r.json() };
        } catch {
            raspuns = { status: 0, json: { ok: false, error: 'Nu am putut citi folderele.' } };
        }
        if (cerere !== cerereFoldere) {
            return;
        }
        lista.textContent = '';
        if (!raspuns.json.ok) {
            avertisment.textContent = raspuns.json.error || 'Nu pot deschide folderul.';
            avertisment.hidden = false;
            focuseaza(nav.lastElementChild);
            return;
        }
        const ales = new Set(deMutatAles.filter((e) => e.type === 'folder').map((e) => e.path));
        const foldere = (raspuns.json.folders || []).filter((f) => !ales.has(f.path));
        if (foldere.length === 0) {
            lista.append(el('li', 'bunny-muted', 'Niciun subfolder aici.'));
        }
        foldere.forEach((folder) => {
            const rand = el('li');
            const buton = el('button', 'bunny-move-folder', (folder.locked ? '🔒 ' : folder.protected ? '🔓 ' : '📁 ') + folder.name);
            buton.type = 'button';
            buton.addEventListener('click', () => deschideFolder(folder.path));
            rand.append(buton);
            lista.append(rand);
        });
        // Butonul apăsat a dispărut odată cu lista: focusul merge pe primul subfolder (sau pe folderul ales, în cale).
        if (fereastra.classList.contains('open')) {
            focuseaza(lista.querySelector('button') || nav.lastElementChild);
        }
    };
    if (butonMuta && fereastra && POATE_MUTA) {
        butonMuta.hidden = false;
        butonMuta.addEventListener('click', () => {
            deMutatAles = bifate();
            if (deMutatAles.length === 0) {
                window.alert('Bifează întâi fișierele sau folderele de mutat.');
                return;
            }
            $('bunny-move-title').textContent = 'Mută ' + (deMutatAles.length === 1
                ? '„' + deMutatAles[0].path.split('/').pop() + '”' : deMutatAles.length + ' elemente') + ' în…';
            deschisaDe = butonMuta;
            fereastra.classList.add('open');
            focuseaza($('bunny-move-aici'));
            deschideFolder(CALE);
        });
        fereastra.querySelectorAll('[data-close]').forEach((buton) => buton.addEventListener('click', () => inchideFereastra()));
        document.addEventListener('keydown', (e) => {
            if (!fereastra.classList.contains('open') || e.defaultPrevented) {
                return;
            }
            if (e.key === 'Escape') {
                e.preventDefault();
                inchideFereastra();
                return;
            }
            if (e.key !== 'Tab') {
                return;
            }
            const focusabile = Array.from(fereastra.querySelectorAll('button:not([disabled])')).filter((b) => b.offsetParent !== null);
            if (focusabile.length === 0) {
                return;
            }
            const primul = focusabile[0];
            const ultimul = focusabile[focusabile.length - 1];
            const inauntru = fereastra.contains(document.activeElement);
            if (e.shiftKey && (!inauntru || document.activeElement === primul)) {
                e.preventDefault();
                ultimul.focus();
            } else if (!e.shiftKey && (!inauntru || document.activeElement === ultimul)) {
                e.preventDefault();
                primul.focus();
            }
        });
        $('bunny-move-aici')?.addEventListener('click', () => {
            const lista = deMutatAles.filter((element) => element.path !== caleAleasa);
            if (lista.length > 0) {
                muta(lista, caleAleasa);
            }
        });
    }

    // ── „Descarcă selecția (ZIP)” fără nimic bifat ──
    $('bunny-zip')?.addEventListener('click', (e) => {
        if (bifate().length === 0) {
            e.preventDefault();
            window.alert('Bifează întâi fișierele sau folderele de pus în arhivă.');
        }
    });
})();
