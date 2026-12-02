<?php
/**
 * Lista codurilor unui editor de cod (decembrie 2026; docs/PLUGINURI.md, „Designurile listelor de produse”): editorul paginilor,
 * al șabloanelor de produs și de blog și antetul din Design site. Codurile pe grupuri (Produse, Coș și comandă, Cont client,
 * Blog, Evenimente, Antet și subsol, Altele: ce are fiecare editor), căutarea deasupra, la fiecare cod o propoziție și un
 * exemplu, „Copiază” (clipboard, cu selectarea textului când browserul nu dă voie) și „Inserează” în editorul HTML, la cursor
 * (CodeMirror, sau textarea fără el). Cu `constructor`, și constructorul codurilor {{produse:…}} și {{shop_catalog|design=…}}:
 * se aleg sursa, designul, limita și restul, iar codul se scrie pe loc.
 *
 * Ce coduri apar hotărăște pagina care cheamă componenta (codurile pluginurilor care nu sunt pe site nu i se dau, ca înainte).
 *
 * @var string $id           id-ul componentei (unic pe pagină)
 * @var string $titlu
 * @var string $descriere    opțional
 * @var list<array{nume: string, coduri: list<array{cod: string, descriere: string, exemplu?: string, id?: string}>}> $grupuri
 * @var string $tinta        id-ul textarea-ului HTML în care se inserează
 * @var bool   $deschis      opțional: deschisă la început (altfel strânsă, ca lista de dinainte)
 * @var array{produse?: bool, magazin?: bool, sabloane?: array<string, string>, categorii?: array<string, string>} $constructor opțional
 */
$id = preg_replace('/[^a-z0-9-]/', '', strtolower((string) ($id ?? 'coduri'))) ?: 'coduri';
$grupuri = array_values(array_filter(is_array($grupuri ?? null) ? $grupuri : [], static fn ($g): bool
    => is_array($g) && is_array($g['coduri'] ?? null) && $g['coduri'] !== []));
$constructor = is_array($constructor ?? null) ? $constructor : [];
$cuProduse = !empty($constructor['produse']);
$cuMagazin = !empty($constructor['magazin']);
$total = array_sum(array_map(static fn (array $g): int => count($g['coduri']), $grupuri));
$sabloane = is_array($constructor['sabloane'] ?? null) ? $constructor['sabloane'] : [];
$categorii = is_array($constructor['categorii'] ?? null) ? $constructor['categorii'] : [];
$designuriSectiune = [
    '' => 'Grila de azi (4 pe rând)', 'carusel' => 'Carusel', 'evidentiat' => 'Produs evidențiat', 'carduri-late' => 'Carduri late',
    'oferta' => 'Ofertă cu termen', 'comparatie' => 'Tabel de comparație', 'pachet' => 'Pachet cu componente',
];
$designuriMagazin = [
    '' => 'Catalogul de azi', 'coloana' => 'Filtre în coloană', 'pastile' => 'Filtre pe pastile', 'vitrina' => 'Vitrină mare',
    'banner-categorie' => 'Banner de categorie', 'ghid' => 'Ghid după nevoie', 'mixt' => 'Grilă cu cutii de promoție',
];
?>
<details class="adm-coduri" id="<?= adm_e($id) ?>" data-adm-coduri data-tinta="<?= adm_e((string) ($tinta ?? '')) ?>"<?= !empty($deschis) ? ' open' : '' ?>>
    <summary class="adm-coduri__cap">
        <span class="adm-coduri__titlu"><?= adm_e((string) ($titlu ?? 'Coduri disponibile')) ?></span>
        <span class="adm-coduri__numar"><?= $total === 1 ? '1 cod' : $total . ' coduri' ?> · clic pentru arată/ascunde</span>
    </summary>
    <div class="adm-coduri__corp">
<?php if (trim((string) ($descriere ?? '')) !== ''): ?>
        <p class="adm-coduri__descriere"><?= adm_e((string) $descriere) ?></p>
<?php endif; ?>
        <div class="adm-coduri__unelte">
            <label class="adm-coduri__cauta">
                <span class="adm-ascuns">Caută un cod</span>
                <input type="search" placeholder="Caută: produse, coș, blog, eveniment…" autocomplete="off" data-adm-coduri-cauta>
            </label>
            <span class="adm-coduri__mesaj" data-adm-coduri-mesaj role="status" aria-live="polite"></span>
        </div>
<?php if ($cuProduse || $cuMagazin): ?>
        <section class="adm-coduri__constructor" data-adm-constructor aria-labelledby="<?= adm_e($id) ?>-constructor">
            <h4 class="adm-coduri__grup-titlu" id="<?= adm_e($id) ?>-constructor">Constructor de coduri</h4>
            <div class="adm-coduri__taburi" role="tablist">
<?php if ($cuProduse): ?>
                <button type="button" role="tab" class="adm-coduri__tab is-activ" aria-selected="true" data-adm-constructor-tab="produse">Secțiune de produse</button>
<?php endif; ?>
<?php if ($cuMagazin): ?>
                <button type="button" role="tab" class="adm-coduri__tab<?= $cuProduse ? '' : ' is-activ' ?>" aria-selected="<?= $cuProduse ? 'false' : 'true' ?>" data-adm-constructor-tab="magazin">Pagina magazinului</button>
<?php endif; ?>
            </div>
<?php if ($cuProduse): ?>
            <div class="adm-coduri__forma" data-adm-constructor-panou="produse">
                <label>Sursa<select data-c="sursa">
                    <option value="noi">Cele mai noi</option>
                    <option value="populare">Cele mai vândute</option>
                    <option value="reduse">Cu preț redus</option>
                    <option value="categorie">Dintr-o categorie</option>
                    <option value="sablon">Cu un șablon de produs</option>
                    <option value="alese">Alese de mine (id-uri)</option>
                </select></label>
                <label data-c-pentru="categorie">Categoria<select data-c="categorie">
<?php foreach ($categorii as $slug => $nume): ?>
                    <option value="<?= adm_e((string) $slug) ?>"><?= adm_e((string) $nume) ?></option>
<?php endforeach; ?>
                </select></label>
                <label data-c-pentru="sablon">Șablonul<select data-c="sablon">
<?php foreach ($sabloane as $slug => $nume): ?>
                    <option value="<?= adm_e((string) $slug) ?>"><?= adm_e((string) $nume) ?></option>
<?php endforeach; ?>
                </select></label>
                <label data-c-pentru="alese">Id-urile produselor<input type="text" data-c="alese" placeholder="12,18,25" inputmode="numeric"></label>
                <label>Design<select data-c="design">
<?php foreach ($designuriSectiune as $cheie => $nume): ?>
                    <option value="<?= adm_e($cheie) ?>"><?= adm_e($nume) ?></option>
<?php endforeach; ?>
                </select></label>
                <label>Câte produse<input type="number" min="1" max="48" data-c="limit" placeholder="8"></label>
                <label>Ordinea<select data-c="ordine">
                    <option value="">A sursei</option>
                    <option value="pret-crescator">Preț crescător</option>
                    <option value="pret-descrescator">Preț descrescător</option>
                    <option value="noi">Cele mai noi</option>
                    <option value="nume">Nume</option>
                </select></label>
                <label>Titlu<input type="text" data-c="titlu" placeholder="Recomandate pentru tine"></label>
                <label>Subtitlu<input type="text" data-c="subtitlu"></label>
                <label>Link „Vezi toate”<input type="text" data-c="link" placeholder="/magazin"></label>
                <label>Textul linkului<input type="text" data-c="text" placeholder="Vezi toate"></label>
                <label data-c-design="oferta">Arată „Mai sunt X” sub<input type="number" min="1" max="1000" data-c="prag_stoc" placeholder="15"></label>
                <label data-c-design="oferta">Oferta se termină la<input type="datetime-local" data-c="pana"></label>
                <label data-c-design="comparatie">Coloana recomandată (id)<input type="text" data-c="recomandat" inputmode="numeric" placeholder="18"></label>
            </div>
<?php endif; ?>
<?php if ($cuMagazin): ?>
            <div class="adm-coduri__forma" data-adm-constructor-panou="magazin"<?= $cuProduse ? ' hidden' : '' ?>>
                <label>Design<select data-c="design">
<?php foreach ($designuriMagazin as $cheie => $nume): ?>
                    <option value="<?= adm_e($cheie) ?>"><?= adm_e($nume) ?></option>
<?php endforeach; ?>
                </select></label>
                <label data-c-design="banner-categorie">Titlul bannerului (fără categorie)<input type="text" data-c="titlu" placeholder="Toate produsele"></label>
                <label data-c-design="banner-categorie">Textul bannerului (fără categorie)<input type="text" data-c="subtitlu"></label>
                <label data-c-design="ghid">Întrebarea<input type="text" data-c="intrebare" placeholder="Cu ce te putem ajuta?"></label>
                <label data-c-design="ghid">Plăcile (slug:Eticheta, …)<input type="text" data-c="categorii" placeholder="ceaiuri:Somn liniștit,miere"></label>
                <p class="adm-coduri__nota" data-c-design="mixt">Cutiile se scriu în <a href="/admin/products/cutii-promo">Produse → Cutii de promoție</a>.</p>
            </div>
<?php endif; ?>
            <div class="adm-coduri__rezultat">
                <code data-adm-constructor-cod></code>
                <button type="button" class="btn btn-secondary" data-adm-copiaza>Copiază</button>
                <button type="button" class="btn btn-secondary" data-adm-insereaza>Inserează</button>
            </div>
        </section>
<?php endif; ?>
<?php foreach ($grupuri as $g => $grup): ?>
        <section class="adm-coduri__grup" data-adm-coduri-grup aria-labelledby="<?= adm_e($id . '-g' . $g) ?>">
            <h4 class="adm-coduri__grup-titlu" id="<?= adm_e($id . '-g' . $g) ?>"><?= adm_e((string) ($grup['nume'] ?? '')) ?></h4>
            <ul class="adm-coduri__lista">
<?php foreach ($grup['coduri'] as $c): ?>
                <li class="adm-coduri__cod" data-adm-cod-rand<?= isset($c['id']) ? ' id="' . adm_e((string) $c['id']) . '"' : '' ?>>
                    <div class="adm-coduri__text">
                        <code class="adm-coduri__sir"><?= adm_e((string) $c['cod']) ?></code>
                        <span class="adm-coduri__ce"><?= adm_e((string) ($c['descriere'] ?? '')) ?></span>
<?php if (trim((string) ($c['exemplu'] ?? '')) !== ''): ?>
                        <span class="adm-coduri__exemplu">Exemplu: <code><?= adm_e((string) $c['exemplu']) ?></code></span>
<?php endif; ?>
                    </div>
                    <div class="adm-coduri__butoane">
                        <button type="button" class="btn btn-secondary" data-adm-copiaza aria-label="Copiază <?= adm_e((string) $c['cod']) ?>">Copiază</button>
                        <button type="button" class="btn btn-secondary" data-adm-insereaza aria-label="Inserează <?= adm_e((string) $c['cod']) ?> în editor">Inserează</button>
                    </div>
                </li>
<?php endforeach; ?>
            </ul>
        </section>
<?php endforeach; ?>
        <p class="adm-coduri__gol" data-adm-coduri-gol hidden>Niciun cod nu se potrivește căutării.</p>
    </div>
</details>
<?php if (\App\Support\DesignuriProduse::primaData('adm-coduri-script')): ?>
<script>
(() => {
    const norm = (s) => String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    // Copierea: clipboard-ul browserului; fără el (pagină fără HTTPS, refuz), un textarea ascuns și „copy”; altfel textul
    // rămâne selectat, ca omul să apese Ctrl+C.
    const copiaza = async (text, buton, nod) => {
        let ok = false;
        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(text);
                ok = true;
            }
        } catch (e) { ok = false; }
        if (!ok) {
            const t = document.createElement('textarea');
            t.value = text;
            t.setAttribute('readonly', '');
            t.style.position = 'fixed';
            t.style.opacity = '0';
            document.body.appendChild(t);
            t.select();
            try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
            t.remove();
        }
        if (!ok && nod) {
            const sel = window.getSelection();
            const r = document.createRange();
            r.selectNodeContents(nod);
            sel.removeAllRanges();
            sel.addRange(r);
        }
        const vechi = buton.textContent;
        buton.textContent = ok ? 'Copiat!' : 'Selectat: Ctrl+C';
        setTimeout(() => { buton.textContent = vechi; }, 1600);
    };
    // Inserarea la cursor în editorul HTML: CodeMirror (instanța stă pe elementul lui), altfel textarea-ul.
    const insereaza = (tinta, text, buton) => {
        const zona = document.getElementById(tinta);
        if (!zona) return;
        const tab = document.querySelector('.code-type-tab[data-code-type="html"]');
        if (tab && !tab.classList.contains('active')) tab.click();
        const cmEl = Array.from(document.querySelectorAll('.CodeMirror')).find((el) => el.CodeMirror && el.CodeMirror.getTextArea && el.CodeMirror.getTextArea() === zona);
        if (cmEl) {
            const cm = cmEl.CodeMirror;
            cm.replaceSelection(text);
            cm.focus();
        } else {
            const start = zona.selectionStart ?? zona.value.length;
            const end = zona.selectionEnd ?? start;
            zona.setRangeText(text, start, end, 'end');
            zona.dispatchEvent(new Event('input', { bubbles: true }));
            zona.focus();
        }
        const vechi = buton.textContent;
        buton.textContent = 'Inserat';
        setTimeout(() => { buton.textContent = vechi; }, 1600);
    };
    // Constructorul: valorile curățate de „|”, „{” și „}”, care ar rupe codul.
    const curat = (v) => String(v || '').replace(/[|{}]/g, ' ').replace(/\s+/g, ' ').trim();
    const codProduse = (panou) => {
        const v = (k) => { const el = panou.querySelector('[data-c="' + k + '"]'); return el ? curat(el.value) : ''; };
        const sursa = v('sursa');
        let cod = 'produse:' + sursa;
        if (sursa === 'categorie' || sursa === 'sablon') cod += '=' + v(sursa);
        if (sursa === 'alese') cod += '=' + v('alese').replace(/[^0-9,]/g, '');
        const design = v('design');
        const parti = [];
        if (design) parti.push('design=' + design);
        ['limit', 'ordine', 'titlu', 'subtitlu', 'link', 'text'].forEach((k) => { if (v(k)) parti.push(k + '=' + v(k)); });
        if (design === 'oferta') {
            if (v('prag_stoc')) parti.push('prag_stoc=' + v('prag_stoc'));
            if (v('pana')) parti.push('pana=' + v('pana').replace('T', ' '));
        }
        if (design === 'comparatie' && v('recomandat')) parti.push('recomandat=' + v('recomandat').replace(/\D/g, ''));
        return '{{' + cod + (parti.length ? '|' + parti.join('|') : '') + '}}';
    };
    const codMagazin = (panou) => {
        const v = (k) => { const el = panou.querySelector('[data-c="' + k + '"]'); return el ? curat(el.value) : ''; };
        const design = v('design');
        if (!design) return '{{shop_catalog}}';
        const parti = ['design=' + design];
        if (design === 'banner-categorie') ['titlu', 'subtitlu'].forEach((k) => { if (v(k)) parti.push(k + '=' + v(k)); });
        if (design === 'ghid') ['intrebare', 'categorii'].forEach((k) => { if (v(k)) parti.push(k + '=' + v(k)); });
        return '{{shop_catalog|' + parti.join('|') + '}}';
    };
    document.querySelectorAll('[data-adm-coduri]').forEach((root) => {
        const tinta = root.getAttribute('data-tinta') || '';
        const cauta = root.querySelector('[data-adm-coduri-cauta]');
        const randuri = Array.from(root.querySelectorAll('[data-adm-cod-rand]'));
        const grupuri = Array.from(root.querySelectorAll('[data-adm-coduri-grup]'));
        const gol = root.querySelector('[data-adm-coduri-gol]');
        const mesaj = root.querySelector('[data-adm-coduri-mesaj]');
        const index = randuri.map((r) => norm(r.textContent + ' ' + (r.closest('[data-adm-coduri-grup]')?.querySelector('h4')?.textContent || '')));
        cauta?.addEventListener('input', () => {
            const cuvinte = norm(cauta.value).split(/\s+/).filter(Boolean);
            let vazute = 0;
            randuri.forEach((r, i) => {
                const da = cuvinte.every((c) => index[i].includes(c));
                r.hidden = !da;
                if (da) vazute++;
            });
            grupuri.forEach((g) => { g.hidden = !g.querySelector('[data-adm-cod-rand]:not([hidden])'); });
            if (gol) gol.hidden = vazute > 0;
            if (mesaj) mesaj.textContent = cuvinte.length ? (vazute === 1 ? '1 cod găsit' : vazute + ' coduri găsite') : '';
        });
        root.addEventListener('click', (e) => {
            const buton = e.target instanceof Element ? e.target.closest('[data-adm-copiaza],[data-adm-insereaza]') : null;
            if (!buton || !root.contains(buton)) return;
            const rand = buton.closest('[data-adm-cod-rand]');
            const nod = rand ? rand.querySelector('.adm-coduri__sir') : root.querySelector('[data-adm-constructor-cod]');
            const text = nod ? nod.textContent : '';
            if (!text) return;
            if (buton.hasAttribute('data-adm-copiaza')) copiaza(text, buton, nod);
            else insereaza(tinta, text, buton);
        });
        const constructor = root.querySelector('[data-adm-constructor]');
        if (!constructor) return;
        const iesire = constructor.querySelector('[data-adm-constructor-cod]');
        const taburi = Array.from(constructor.querySelectorAll('[data-adm-constructor-tab]'));
        const panouri = Array.from(constructor.querySelectorAll('[data-adm-constructor-panou]'));
        const activ = () => panouri.find((p) => !p.hidden) || panouri[0];
        const scrie = () => {
            const panou = activ();
            if (!panou) return;
            const tip = panou.getAttribute('data-adm-constructor-panou');
            const sursa = panou.querySelector('[data-c="sursa"]')?.value || '';
            const design = panou.querySelector('[data-c="design"]')?.value || '';
            panou.querySelectorAll('[data-c-pentru]').forEach((el) => { el.hidden = el.getAttribute('data-c-pentru') !== sursa; });
            panou.querySelectorAll('[data-c-design]').forEach((el) => { el.hidden = el.getAttribute('data-c-design') !== design; });
            iesire.textContent = tip === 'magazin' ? codMagazin(panou) : codProduse(panou);
        };
        taburi.forEach((t) => t.addEventListener('click', () => {
            taburi.forEach((x) => { x.classList.toggle('is-activ', x === t); x.setAttribute('aria-selected', x === t ? 'true' : 'false'); });
            panouri.forEach((p) => { p.hidden = p.getAttribute('data-adm-constructor-panou') !== t.getAttribute('data-adm-constructor-tab'); });
            scrie();
        }));
        constructor.addEventListener('input', scrie);
        constructor.addEventListener('change', scrie);
        scrie();
    });
})();
</script>
<?php endif; ?>
