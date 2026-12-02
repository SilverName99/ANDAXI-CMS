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
<?php $GLOBALS['bvTplFiltre'] = (int) ($GLOBALS['bvTplFiltre'] ?? 0) + 1; $idFiltre = 'bv-tpl-filtre-' . (int) $GLOBALS['bvTplFiltre']; ?>
    <div class="bv-tpl-products__filtre" data-tpl-filtre hidden>
<?php if ($filtre['produse'] !== []): ?>
        <label for="<?= $idFiltre ?>-produs">Conține produsul</label>
        <select id="<?= $idFiltre ?>-produs" data-tpl-produs>
            <option value="">Toate</option>
<?php foreach ($filtre['produse'] as $optiune): ?>
            <option value="<?= (int) $optiune['id'] ?>"><?= htmlspecialchars((string) $optiune['nume'], ENT_QUOTES) ?> (<?= (int) $optiune['numar'] ?>)</option>
<?php endforeach; ?>
        </select>
<?php endif; ?>
        <label for="<?= $idFiltre ?>-ordine">Ordonează</label>
        <select id="<?= $idFiltre ?>-ordine" data-tpl-ordine>
            <option value="">Recomandate</option>
            <option value="pret-asc">Preț crescător</option>
            <option value="pret-desc">Preț descrescător</option>
            <option value="reducere">Reducere mare</option>
            <option value="noi">Cele mai noi</option>
        </select>
        <span class="bv-tpl-products__numar" data-tpl-numar aria-live="polite"></span>
    </div>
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
.bv-tpl-products__filtre{width:min(1200px,92%);margin:0 auto 18px;display:flex;flex-wrap:wrap;align-items:center;justify-content:center;gap:8px 12px;font:600 14px/1.3 "DM Sans",Arial,sans-serif;color:#334155;}
.bv-tpl-products__filtre[hidden],.bv-tpl-products__grid > [hidden]{display:none !important;}
.bv-tpl-products__filtre select{min-height:42px;max-width:100%;padding:8px 34px 8px 12px;border:1px solid #cbd5e1;border-radius:999px;background:#fff;color:#152238;font:500 14px/1.2 "DM Sans",Arial,sans-serif;}
.bv-tpl-products__filtre select:focus-visible{outline:2px solid #0f7b53;outline-offset:2px;}
.bv-tpl-products__numar{color:#64748b;font-weight:500;}
@media (max-width:560px){.bv-tpl-products__filtre{justify-content:stretch;}.bv-tpl-products__filtre select{flex:1 1 100%;}.bv-tpl-products__filtre label{flex:1 1 100%;}}
</style>
<script>
(function () {
    // Bara secțiunii (filtre=da): „Conține produsul” ascunde cardurile fără acel produs, „Ordonează” le reașază; ordinea
    // de început („Recomandate”) e cea din pagină. Totul pe loc: pagina (și cache-ul ei) rămâne aceeași.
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
        var produs = bara.querySelector('[data-tpl-produs]');
        var ordine = bara.querySelector('[data-tpl-ordine]');
        var numar = bara.querySelector('[data-tpl-numar]');
        var reguli = {
            'pret-asc': function (a, b) { return a.r.pret - b.r.pret || a.i - b.i; },
            'pret-desc': function (a, b) { return b.r.pret - a.r.pret || a.i - b.i; },
            'reducere': function (a, b) { return (b.r.baza - b.r.pret) - (a.r.baza - a.r.pret) || a.i - b.i; },
            'noi': function (a, b) { return b.r.id - a.r.id || a.i - b.i; }
        };
        function aplica() {
            var ales = produs ? parseInt(produs.value || '0', 10) : 0;
            var lista = elemente.slice();
            if (reguli[ordine.value]) { lista.sort(reguli[ordine.value]); }
            var vazute = 0;
            lista.forEach(function (x) {
                var potrivit = !ales || x.r.produse.indexOf(ales) !== -1;
                x.card.hidden = !potrivit;
                if (potrivit) { vazute++; }
                grila.appendChild(x.card);
            });
            numar.textContent = vazute === elemente.length ? vazute + (vazute === 1 ? ' rezultat' : ' rezultate')
                : vazute + ' din ' + elemente.length;
        }
        if (produs) { produs.addEventListener('change', aplica); }
        ordine.addEventListener('change', aplica);
        bara.hidden = false;
        aplica();
    });
})();
</script>
<?php endif; ?>
