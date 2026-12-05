<?php
/**
 * Produsele care folosesc un anumit șablon de produs (WP-19: C14e, din Biovitality 1d4bee2), puse în pagină prin
 * {{products_by_template:slug-sablon|limit=…|link=…|text=…|titlu=…|subtitlu=…}}. Cardurile sunt exact cele din catalog
 * (product-card.php, cu stilurile din product-card-styles.php), ca secțiunea să nu arate ca un corp străin. Sub ele
 * poate veni un banner către pagina unde stau toate.
 *
 * Așteaptă: $products, $descriereImplicita, $sectionTitle, $sectionSubtitle, $bannerUrl, $bannerText; opțional $filtre
 * (`filtre=da`, SiteController::dateFiltreSectiune): bara cu „Conține produsul” și ordonarea, aplicate în pagină (fără ea,
 * secțiunea e octet cu octet cea de până acum).
 */
$products = is_array($products ?? null) ? $products : [];
$descriereImplicita = (string) ($descriereImplicita ?? '');
$sectionTitle = trim((string) ($sectionTitle ?? ''));
$sectionSubtitle = trim((string) ($sectionSubtitle ?? ''));
$bannerUrl = trim((string) ($bannerUrl ?? ''));
$bannerText = trim((string) ($bannerText ?? ''));
$filtre = is_array($filtre ?? null) ? $filtre : null;
// Pluginurile, ca în catalog: fără magazin cardurile n-au preț și coș; stelele doar cu recenziile.
$arePreturi = \App\Support\Plugins::vizibil('magazin');
$poateCumpara = \App\Support\Plugins::permiteInceput('magazin');
$areRecenzii = \App\Support\Plugins::vizibil('recenzii');
if ($products === []) {
    return;
}
?>
<style>
<?php include __DIR__ . '/product-card-styles.php'; ?>
.bv-tpl-products{background:#fff;padding:26px 0 10px;}
.bv-tpl-products__head{width:min(1200px,92%);margin:0 auto 16px;text-align:center;}
.bv-tpl-products__title{margin:0;color:#152238;font:700 30px/1.15 Georgia,"Times New Roman",serif;}
.bv-tpl-products__subtitle{margin:8px 0 0;color:#566479;font:400 15px/1.5 "DM Sans",Arial,sans-serif;}
.bv-tpl-products__grid{width:min(1200px,92%);margin:0 auto;display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;}
.bv-tpl-products__banner{
    width:min(1200px,92%);margin:18px auto 0;padding:16px 22px;
    display:flex;align-items:center;justify-content:center;gap:10px;
    border-radius:16px;background:linear-gradient(135deg,#eef7f0,#e3f0e8);
    color:#0f7b53;text-decoration:none;
    font:700 15px/1.2 "DM Sans",Arial,sans-serif;
    transition:background .2s ease,transform .2s ease;
}
.bv-tpl-products__banner:hover{background:linear-gradient(135deg,#e3f0e8,#d6e9dd);transform:translateY(-1px);}
.bv-tpl-products__banner svg{width:18px;height:18px;display:block;}
.bv-tpl-products .bv-popular__grid > .bv-popular-card{border-radius:22px !important;overflow:hidden !important;clip-path:inset(0 round 22px);}
.bv-tpl-products .bv-popular__grid > .bv-popular-card .bv-popular-card__media-wrap{border-radius:22px 22px 0 0 !important;overflow:hidden !important;}
.bv-tpl-products .bv-popular__grid > .bv-popular-card .bv-popular-card__media{border-radius:14px !important;overflow:hidden !important;}
@media (max-width:1000px){
    .bv-tpl-products__grid{grid-template-columns:repeat(2,minmax(0,1fr));}
    .bv-tpl-products__title{font-size:26px;}
}
@media (max-width:560px){
    .bv-tpl-products__grid{grid-template-columns:1fr;}
}
</style>
<section class="bv-tpl-products">
<?php if ($sectionTitle !== '' || $sectionSubtitle !== ''): ?>
    <div class="bv-tpl-products__head">
<?php if ($sectionTitle !== ''): ?>
        <h2 class="bv-tpl-products__title"><?= htmlspecialchars($sectionTitle, ENT_QUOTES) ?></h2>
<?php endif; ?>
<?php if ($sectionSubtitle !== ''): ?>
        <p class="bv-tpl-products__subtitle"><?= htmlspecialchars($sectionSubtitle, ENT_QUOTES) ?></p>
<?php endif; ?>
    </div>
<?php endif; ?>
<?php if ($filtre !== null): ?>
<?php
$GLOBALS['bvTplFiltre'] = (int) ($GLOBALS['bvTplFiltre'] ?? 0) + 1;
$idFiltre = 'bv-tpl-filtre-' . (int) $GLOBALS['bvTplFiltre'];
$accentFiltre = \App\Support\DesignuriProduse::culoareSigura(\App\Support\Tema::culoarePrincipala(), \App\Support\Tema::CULOARE_IMPLICITA);
$ordonari = ['' => 'Recomandate', 'pret-asc' => 'Preț crescător', 'pret-desc' => 'Preț descrescător', 'reducere' => 'Reducere mare', 'noi' => 'Cele mai noi'];
?>
    <div class="bv-tpl-bara" data-tpl-filtre hidden style="--tpl-accent:<?= htmlspecialchars($accentFiltre, ENT_QUOTES) ?>">
<?php if ($filtre['produse'] !== []): ?>
        <button type="button" class="bv-tpl-btn-filtre" data-tpl-filtre-deschide aria-expanded="false" aria-controls="<?= $idFiltre ?>-sertar">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" aria-hidden="true"><path d="M3 5h18"/><path d="M7 12h10"/><path d="M10 19h4"/></svg>
            Filtre<span class="bv-tpl-btn-filtre__nr" data-tpl-filtre-nr hidden>1</span>
        </button>
<?php endif; ?>
        <p class="bv-tpl-numar" data-tpl-numar aria-live="polite"></p>
        <div class="bv-tpl-sort">
            <button type="button" class="bv-tpl-sort__btn" data-tpl-sort-deschide aria-haspopup="true" aria-expanded="false"><span data-tpl-sort-text>Recomandate</span>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 10l6 6 6-6"/></svg></button>
            <div class="bv-tpl-sort__meniu" data-tpl-sort-meniu>
<?php foreach ($ordonari as $cheie => $eticheta): ?>
                <button type="button" class="bv-tpl-sort__opt<?= $cheie === '' ? ' is-activ' : '' ?>" data-tpl-ordine="<?= $cheie ?>"><?= htmlspecialchars($eticheta, ENT_QUOTES) ?></button>
<?php endforeach; ?>
            </div>
        </div>
    </div>
<?php if ($filtre['produse'] !== []): ?>
    <div class="bv-tpl-umbra" data-tpl-umbra></div>
    <aside class="bv-tpl-sertar" id="<?= $idFiltre ?>-sertar" data-tpl-sertar aria-label="Filtre" style="--tpl-accent:<?= htmlspecialchars($accentFiltre, ENT_QUOTES) ?>">
        <div class="bv-tpl-sertar__cap"><strong>FILTRE</strong><button type="button" class="bv-tpl-sertar__inchide" data-tpl-filtre-inchide aria-label="Închide filtrele"><span aria-hidden="true">×</span></button></div>
        <h2>Conține produsul</h2>
        <ul>
            <li><button type="button" class="is-activ" data-tpl-produs="">Toate</button></li>
<?php foreach ($filtre['produse'] as $optiune): ?>
            <li><button type="button" data-tpl-produs="<?= (int) $optiune['id'] ?>"><?= htmlspecialchars((string) $optiune['nume'], ENT_QUOTES) ?> <span>(<?= (int) $optiune['numar'] ?>)</span></button></li>
<?php endforeach; ?>
        </ul>
    </aside>
<?php endif; ?>
    <script type="application/json" data-tpl-filtre-date><?= json_encode(['randuri' => $filtre['randuri']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<?php endif; ?>
    <div class="bv-popular__grid bv-tpl-products__grid">
      <?php foreach ($products as $product): ?>
<?php include __DIR__ . '/product-card.php'; ?>
      <?php endforeach; ?>
    </div>
<?php if ($bannerUrl !== ''): ?>
    <a class="bv-tpl-products__banner" href="<?= htmlspecialchars($bannerUrl, ENT_QUOTES) ?>">
        <span><?= htmlspecialchars($bannerText !== '' ? $bannerText : 'Vezi toate', ENT_QUOTES) ?></span>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path d="M5 12h14M13 6l6 6-6 6" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
    </a>
<?php endif; ?>
</section>
<?php if ($filtre !== null): ?>
<style>
.bv-tpl-bara{--tpl-linie:#dfe6e2;--tpl-soft:#f3f6f4;width:min(1200px,92%);margin:0 auto 14px;display:flex;align-items:center;gap:12px;flex-wrap:wrap;font-family:"DM Sans",Arial,sans-serif;color:#1f2a25;}
.bv-tpl-sertar{--tpl-linie:#dfe6e2;--tpl-soft:#f3f6f4;}
@supports (color:color-mix(in srgb,red 50%,#fff)){.bv-tpl-bara,.bv-tpl-sertar{--tpl-soft:color-mix(in srgb,var(--tpl-accent) 8%,#fff);--tpl-linie:color-mix(in srgb,var(--tpl-accent) 18%,#e5e7eb);}}
.bv-tpl-bara[hidden],.bv-tpl-products__grid > [hidden],.bv-tpl-btn-filtre__nr[hidden]{display:none !important;}
.bv-tpl-btn-filtre{display:inline-flex;align-items:center;gap:8px;border:1.5px solid var(--tpl-linie);background:#fff;border-radius:999px;padding:8px 14px;font:700 14px/1.1 "DM Sans",Arial,sans-serif;color:#1f2a25;cursor:pointer;}
.bv-tpl-btn-filtre svg{width:18px;height:18px;color:var(--tpl-accent);}
.bv-tpl-btn-filtre__nr{display:inline-grid;place-items:center;min-width:20px;height:20px;border-radius:999px;background:var(--tpl-accent);color:#fff;font-size:12px;}
.bv-tpl-numar{margin:0;font-weight:700;font-size:14px;}
.bv-tpl-sort{position:relative;margin-left:auto;}
.bv-tpl-sort__btn{border:1.5px solid var(--tpl-linie);background:#fff;padding:8px 14px;border-radius:999px;font:700 14px/1.1 "DM Sans",Arial,sans-serif;color:var(--tpl-accent);cursor:pointer;display:inline-flex;align-items:center;gap:8px;}
.bv-tpl-sort__btn svg{width:15px;height:15px;transition:transform .2s ease;}
.bv-tpl-sort__btn.is-open svg{transform:rotate(180deg);}
.bv-tpl-sort__meniu{position:absolute;right:0;top:calc(100% + 8px);min-width:210px;background:#fff;border:1px solid var(--tpl-linie);border-radius:14px;box-shadow:0 14px 30px rgba(15,23,42,.14);padding:6px;display:none;z-index:30;}
.bv-tpl-sort__meniu.is-open{display:block;}
.bv-tpl-sort__opt{display:block;width:100%;text-align:left;border:0;background:none;padding:9px 12px;border-radius:10px;font:500 14px/1.25 "DM Sans",Arial,sans-serif;color:#1f2a25;cursor:pointer;}
.bv-tpl-sort__opt:hover{background:var(--tpl-soft);}
.bv-tpl-sort__opt.is-activ{background:var(--tpl-soft);color:var(--tpl-accent);font-weight:700;}
.bv-tpl-umbra{position:fixed;inset:0;background:rgba(15,23,42,.38);z-index:1350;opacity:0;visibility:hidden;transition:opacity .25s ease,visibility .25s ease;}
.bv-tpl-umbra.is-open{opacity:1;visibility:visible;}
.bv-tpl-sertar{position:fixed;left:0;top:0;bottom:0;width:min(88vw,360px);z-index:1360;background:#fff;padding:18px 16px 22px;overflow-y:auto;border-radius:0 18px 18px 0;transform:translateX(-106%);transition:transform .28s cubic-bezier(.2,.8,.2,1);visibility:hidden;font-family:"DM Sans",Arial,sans-serif;color:#1f2a25;}
.bv-tpl-sertar.is-open{transform:translateX(0);visibility:visible;}
.bv-tpl-sertar__cap{display:flex;align-items:center;justify-content:space-between;padding-bottom:12px;margin-bottom:14px;border-bottom:1px solid #e5e7eb;}
.bv-tpl-sertar__cap strong{font-size:18px;letter-spacing:.04em;}
.bv-tpl-sertar__inchide{border:0;background:none;font:400 30px/1 Arial,sans-serif;cursor:pointer;padding:2px 6px;color:inherit;}
.bv-tpl-sertar h2{margin:0 0 10px;font-size:13px;letter-spacing:.06em;text-transform:uppercase;}
.bv-tpl-sertar ul{list-style:none;margin:0;padding:0;display:grid;gap:2px;}
.bv-tpl-sertar li button{display:flex;justify-content:space-between;gap:8px;width:100%;text-align:left;border:0;background:none;padding:8px 10px;border-radius:10px;font:400 14px/1.3 "DM Sans",Arial,sans-serif;color:inherit;cursor:pointer;}
.bv-tpl-sertar li button span{color:#5f6b66;}
.bv-tpl-sertar li button:hover{background:var(--tpl-soft);}
.bv-tpl-sertar li button.is-activ{background:var(--tpl-soft);color:var(--tpl-accent);font-weight:700;}
/* Pe calculator filtrele se deschid sub buton, în pagină (ca în magazin); pe telefon, sertarul din stânga. */
@media (min-width:681px){
    .bv-tpl-sertar{position:static;width:min(1200px,92%);margin:0 auto;z-index:auto;transform:none;border:1px solid transparent;border-radius:14px;padding:0 18px;max-height:0;overflow:hidden;visibility:hidden;transition:max-height .34s cubic-bezier(.25,.8,.25,1),padding .34s cubic-bezier(.25,.8,.25,1),margin .34s cubic-bezier(.25,.8,.25,1),border-color .2s ease,visibility 0s linear .34s;}
    .bv-tpl-sertar.is-open{max-height:720px;overflow-y:auto;padding:16px 18px;margin:0 auto 18px;border-color:var(--tpl-linie);visibility:visible;transition-delay:0s;}
    .bv-tpl-sertar__cap{display:none;}
    .bv-tpl-sertar ul{grid-template-columns:repeat(4,minmax(0,1fr));gap:2px 16px;}
    .bv-tpl-umbra{display:none;}
}
@media (min-width:681px) and (max-width:1100px){.bv-tpl-sertar ul{grid-template-columns:repeat(2,minmax(0,1fr));}}
.bv-tpl-btn-filtre:focus-visible,.bv-tpl-sort__btn:focus-visible,.bv-tpl-sort__opt:focus-visible,.bv-tpl-sertar button:focus-visible{outline:3px solid var(--tpl-accent);outline-offset:2px;}
/* Cu bara (filtre=da), grila e ca în magazin: două pe rând și pe telefon. */
@media (max-width:560px){
    .bv-tpl-products [data-tpl-filtre] ~ .bv-tpl-products__grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;}
    .bv-tpl-numar{order:3;flex:1 1 100%;}
}
</style>
<script>
(function () {
    // Bara secțiunii (filtre=da), ca în magazin: „Filtre” deschide sertarul din stânga cu „Conține produsul” (un clic lasă doar
    // pachetele cu acel produs și închide sertarul), „Ordonează” reașază cardurile. Ordinea de început („Recomandate”) e cea din
    // pagină. Totul pe loc: pagina (și cache-ul ei) rămâne aceeași.
    var numarText = function (n) { return n === 1 ? '1 produs' : n + (n % 100 >= 20 || n === 0 ? ' de produse' : ' produse'); };
    document.querySelectorAll('[data-tpl-filtre]:not([data-tpl-gata])').forEach(function (bara) {
        bara.setAttribute('data-tpl-gata', '1');
        var sectiune = bara.closest('.bv-tpl-products');
        var grila = sectiune ? sectiune.querySelector('.bv-tpl-products__grid') : null;
        var sursa = sectiune ? sectiune.querySelector('[data-tpl-filtre-date]') : null;
        if (!grila || !sursa) { return; }
        var date;
        try { date = JSON.parse(sursa.textContent || '{}'); } catch (e) { return; }
        var carduri = Array.prototype.slice.call(grila.children);
        if (!date.randuri || carduri.length !== date.randuri.length) { return; }
        var elemente = carduri.map(function (card, i) { return { card: card, i: i, r: date.randuri[i] }; });
        var sertar = sectiune.querySelector('[data-tpl-sertar]');
        var umbra = sectiune.querySelector('[data-tpl-umbra]');
        var deschide = bara.querySelector('[data-tpl-filtre-deschide]');
        var inchide = sertar ? sertar.querySelector('[data-tpl-filtre-inchide]') : null;
        var nr = bara.querySelector('[data-tpl-filtre-nr]');
        var sortBtn = bara.querySelector('[data-tpl-sort-deschide]');
        var sortMeniu = bara.querySelector('[data-tpl-sort-meniu]');
        var sortText = bara.querySelector('[data-tpl-sort-text]');
        var numar = bara.querySelector('[data-tpl-numar]');
        var stare = { produs: 0, ordine: '' };
        var reguli = {
            'pret-asc': function (a, b) { return a.r.pret - b.r.pret || a.i - b.i; },
            'pret-desc': function (a, b) { return b.r.pret - a.r.pret || a.i - b.i; },
            'reducere': function (a, b) { return (b.r.baza - b.r.pret) - (a.r.baza - a.r.pret) || a.i - b.i; },
            'noi': function (a, b) { return b.r.id - a.r.id || a.i - b.i; }
        };
        function aplica() {
            var lista = elemente.slice();
            if (reguli[stare.ordine]) { lista.sort(reguli[stare.ordine]); }
            var vazute = 0;
            lista.forEach(function (x) {
                var potrivit = !stare.produs || x.r.produse.indexOf(stare.produs) !== -1;
                x.card.hidden = !potrivit;
                if (potrivit) { vazute++; }
                grila.appendChild(x.card);
            });
            numar.textContent = stare.produs ? vazute + ' din ' + elemente.length : numarText(vazute);
            if (nr) { nr.hidden = !stare.produs; }
        }
        // Pe telefon sertarul e o fereastră peste pagină (dialog modal); pe calculator filtrele se deschid sub buton, în pagină.
        function caSertar() { return !!sertar && getComputedStyle(sertar).position === 'fixed'; }
        function sertarDeschis(da) {
            if (!sertar) { return; }
            sertar.classList.toggle('is-open', da);
            if (umbra) { umbra.classList.toggle('is-open', da); }
            if (deschide) { deschide.setAttribute('aria-expanded', da ? 'true' : 'false'); }
            if (da && !caSertar()) { return; }
            if (da) { sertar.setAttribute('role', 'dialog'); sertar.setAttribute('aria-modal', 'true'); if (inchide) { inchide.focus(); } }
            else { sertar.removeAttribute('role'); sertar.removeAttribute('aria-modal'); if (deschide && sertar.contains(document.activeElement)) { deschide.focus(); } }
        }
        function meniuDeschis(da) {
            sortMeniu.classList.toggle('is-open', da);
            sortBtn.classList.toggle('is-open', da);
            sortBtn.setAttribute('aria-expanded', da ? 'true' : 'false');
        }
        if (deschide) { deschide.addEventListener('click', function () { sertarDeschis(caSertar() ? true : !sertar.classList.contains('is-open')); }); }
        if (inchide) { inchide.addEventListener('click', function () { sertarDeschis(false); }); }
        if (umbra) { umbra.addEventListener('click', function () { sertarDeschis(false); }); }
        if (sertar) {
            sertar.querySelectorAll('[data-tpl-produs]').forEach(function (b) {
                b.addEventListener('click', function () {
                    stare.produs = parseInt(b.getAttribute('data-tpl-produs') || '0', 10) || 0;
                    sertar.querySelectorAll('[data-tpl-produs]').forEach(function (x) { x.classList.toggle('is-activ', x === b); });
                    aplica();
                    sertarDeschis(false);
                });
            });
        }
        sortBtn.addEventListener('click', function (e) { e.preventDefault(); meniuDeschis(!sortMeniu.classList.contains('is-open')); });
        sortMeniu.querySelectorAll('[data-tpl-ordine]').forEach(function (b) {
            b.addEventListener('click', function () {
                stare.ordine = b.getAttribute('data-tpl-ordine') || '';
                sortMeniu.querySelectorAll('[data-tpl-ordine]').forEach(function (x) { x.classList.toggle('is-activ', x === b); });
                sortText.textContent = b.textContent;
                meniuDeschis(false);
                aplica();
            });
        });
        document.addEventListener('click', function (e) { if (e.target instanceof Node && !bara.contains(e.target)) { meniuDeschis(false); } });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { meniuDeschis(false); if (sertar && sertar.classList.contains('is-open')) { sertarDeschis(false); } }
        });
        bara.hidden = false;
        aplica();
    });
})();
</script>
<?php endif; ?>
