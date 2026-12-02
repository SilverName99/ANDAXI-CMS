<?php
/**
 * O secțiune de produse într-un design (decembrie 2026; App\Support\DesignuriProduse; docs/PLUGINURI.md, „Designurile
 * listelor de produse”): {{produse:…|design=…}} și {{products_by_template:…|design=…}}. Fără design secțiunea e grila de
 * azi (products-by-template.php), nu trece pe aici.
 *
 *  - carusel: un rând care se derulează (cu degetul, cu săgețile și cu tastele ← →), cardurile catalogului;
 *  - evidentiat: primul produs mare (poza, descrierea, prețul, coșul) și următoarele patru mici lângă el;
 *  - carduri-late: câte două pe rând, poza în stânga, descrierea și „Vezi produsul” în dreapta;
 *  - oferta: reducerea mare pe poză, prețul vechi tăiat, „Mai sunt X bucăți” doar cu stocul cunoscut (ERP sau socotit
 *    din pachet) și sub prag, numărătoarea până la `pana=` (se ascunde când trece);
 *  - comparatie: produsele pe coloane (poza, prețul, economia, câte produse are pachetul), coloana `recomandat=` evidențiată;
 *  - pachet: pachetele cu produsele lor („+” între ele) și economia; un produs care nu e pachet are cardul obișnuit.
 *
 * Culoarea: a temei site-ului (tema.json → culoare_principala); fonturile: ale paginii. Prețul, coșul, ofertele BBD,
 * precomanda și stocul: regulile cardului din catalog (produs-buton.php, product-card.php); fără magazin, fără prețuri și coș.
 *
 * Așteaptă: $products, $descriereImplicita, $optiuni (DesignuriProduse::optiuniSectiune), $pachete, $culoare.
 */
use App\Support\DesignuriProduse;

$products = is_array($products ?? null) ? array_values($products) : [];
$optiuni = is_array($optiuni ?? null) ? $optiuni : [];
$pachete = is_array($pachete ?? null) ? $pachete : [];
$design = DesignuriProduse::design((string) ($optiuni['design'] ?? ''), DesignuriProduse::DESIGNURI_SECTIUNE);
if ($products === [] || $design === '') {
    return;
}
$descriereImplicita = (string) ($descriereImplicita ?? '');
$culoare = DesignuriProduse::culoareSigura((string) ($culoare ?? ''), \App\Support\Tema::CULOARE_IMPLICITA);
$arePreturi = \App\Support\Plugins::vizibil('magazin');
$poateCumpara = \App\Support\Plugins::permiteInceput('magazin');
$areRecenzii = \App\Support\Plugins::vizibil('recenzii');
$titlu = trim((string) ($optiuni['titlu'] ?? ''));
$subtitlu = trim((string) ($optiuni['subtitlu'] ?? ''));
$link = DesignuriProduse::linkSigur((string) ($optiuni['link'] ?? ''));
$textLink = trim((string) ($optiuni['text'] ?? ''));
$esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);

// Datele afișate ale unui produs, din rândul catalogului.
$date = static function (array $p) use ($descriereImplicita): array {
    $slug = trim((string) ($p['slug'] ?? ''));
    $imagine = trim((string) ($p['image_url'] ?? ''));
    $imagine = \App\Support\PozeOptimizate::src($imagine !== '' ? $imagine : '/assets/img/product-placeholder.svg');
    $desc = trim((string) ($p['short_description'] ?? ''));
    [$procent, $valoare] = DesignuriProduse::reducere($p);
    return [
        'id' => (int) ($p['id'] ?? 0),
        'nume' => trim((string) ($p['name'] ?? 'Produs')),
        'url' => '/produs/' . rawurlencode($slug),
        'imagine' => $imagine,
        'desc' => $desc !== '' ? $desc : $descriereImplicita,
        'categorie' => trim((string) ($p['category'] ?? '')),
        'pret' => (float) ($p['price'] ?? 0),
        'baza' => (float) ($p['base_price'] ?? ($p['price'] ?? 0)),
        'redus' => (bool) ($p['has_sale_price'] ?? false) && (float) ($p['base_price'] ?? 0) > (float) ($p['price'] ?? 0),
        'procent' => $procent,
        'valoare' => $valoare,
        'mod' => (string) ($p['discount_badge_mode'] ?? 'percent') === 'value' ? 'value' : 'percent',
    ];
};
// Poza cu bulina reducerii și insigna campaniei (ca pe card).
$poza = static function (array $p, array $d, string $clasa, bool $bulinaMare = false) use ($esc, $arePreturi): string {
    $html = '<a class="' . $clasa . '" href="' . $esc($d['url']) . '">'
        . '<img src="' . $esc($d['imagine']) . '" alt="' . $esc($d['nume']) . '"' . \App\Support\ImageDimensions::atribute($d['imagine'])
        . \App\Support\VarianteImagini::atribute($d['imagine']) . ' loading="lazy" decoding="async"'
        . ' onerror="this.onerror=null;this.src=\'/assets/img/product-placeholder.svg\';">';
    if ($arePreturi && $d['procent'] > 0) {
        $text = $d['mod'] === 'value' ? '-' . rtrim(rtrim(number_format($d['valoare'], 2, '.', ''), '0'), '.') . ' lei' : '-' . $d['procent'] . '%';
        $html .= '<span class="pd-bula' . ($bulinaMare ? ' pd-bula--mare' : '') . '">' . $esc($text) . '</span>';
    }
    if (\App\Support\BbdOferte::cereAlegere($p)) {
        $html .= '<span class="pd-bula pd-bula--oferta">OFERTE PREȚ</span>';
    }
    $insigna = \App\Support\Campanii::insignaCard($p);
    return $html . $insigna . '</a>';
};
$pretHtml = static function (array $d, ?float $vechi = null) use ($esc, $arePreturi): string {
    if (!$arePreturi) {
        return '';
    }
    $vechi ??= $d['redus'] ? $d['baza'] : null;
    return '<p class="pd-pret">' . $esc(DesignuriProduse::pret($d['pret']))
        . ($vechi !== null && $vechi > $d['pret'] ? ' <s class="pd-vechi">' . $esc(DesignuriProduse::pret($vechi)) . '</s>' : '') . '</p>';
};
// Butonul de cumpărare (regulile cardului), ca text.
$buton = static function (array $product, string $eticheta = 'Adaugă în coș', string $clasaButon = 'pd-btn') use ($poateCumpara): string {
    $etichetaButon = $eticheta;
    ob_start();
    include __DIR__ . '/produs-buton.php';
    return (string) ob_get_clean();
};
$idSectiune = DesignuriProduse::idUnic('pd-' . substr(md5($design . '|' . implode(',', array_map(static fn (array $p): int => (int) ($p['id'] ?? 0), $products))
    . '|' . $titlu), 0, 8));
// Numărătoarea ofertei: doar cu un termen încă în viitor (altfel nici rândul ei, nici capul gol al secțiunii). Textul de aici e
// doar cel de dinainte de script: scriptul socotește din momentul fix data-pd-pana, deci și o pagină ținută în cache arată corect.
$ramasOferta = $design === 'oferta' && is_int($optiuni['pana'] ?? null) ? DesignuriProduse::timpRamas($optiuni['pana']) : '';
?>
<?php if (DesignuriProduse::primaData('produse-design-stiluri')): ?>
<style>
<?php include __DIR__ . '/product-card-styles.php'; ?>
.pd{--pd-soft:#f3f6f4;--pd-linie:#e3e8ee;--pd-text:#1f2a25;--pd-mut:#5f6b66;--pd-rosu:#e31c23;padding:26px 0 10px;color:var(--pd-text);font-family:inherit;}
@supports (color:color-mix(in srgb,red 50%,#fff)){.pd{--pd-soft:color-mix(in srgb,var(--pd-accent) 8%,#fff);--pd-linie:color-mix(in srgb,var(--pd-accent) 18%,#e5e7eb);}}
.pd-ascuns{position:absolute !important;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0;}
.pd *,.pd *::before,.pd *::after{box-sizing:border-box;}
.pd__in{width:min(1200px,92%);margin:0 auto;}
.pd-cap{text-align:center;margin:0 0 16px;}
.pd-cap--rand{display:flex;align-items:flex-end;justify-content:space-between;gap:12px;text-align:left;}
.pd-titlu{margin:0;font-size:clamp(22px,2.6vw,30px);line-height:1.15;color:inherit;}
.pd-subtitlu{margin:8px 0 0;color:var(--pd-mut);font-size:15px;line-height:1.5;}
.pd a{color:inherit;}
.pd-poza{position:relative;display:block;aspect-ratio:1/1;border-radius:14px;overflow:hidden;background:var(--pd-soft);}
.pd-poza img{width:100%;height:100%;object-fit:cover;display:block;transition:transform .35s ease;}
.pd-poza:hover img{transform:scale(1.04);}
.pd-bula{position:absolute;top:8px;left:8px;z-index:2;padding:5px 9px;border-radius:999px;background:var(--pd-rosu);color:#fff;font-weight:800;font-size:13px;line-height:1;white-space:nowrap;}
.pd-bula--mare{top:10px;left:10px;padding:9px 13px;font-size:20px;box-shadow:0 8px 16px rgba(227,28,35,.28);}
.pd-bula--oferta{left:auto;right:8px;background:var(--pd-accent);font-size:10px;letter-spacing:.04em;}
.pd-cat{margin:0 0 4px;color:var(--pd-mut);font-size:12px;line-height:1.3;letter-spacing:.04em;text-transform:uppercase;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.pd-nume{margin:0 0 6px;font-size:17px;line-height:1.25;font-weight:700;}
.pd-nume a{text-decoration:none;}
.pd-nume a:hover{text-decoration:underline;}
.pd-desc{margin:0 0 10px;color:var(--pd-mut);font-size:14px;line-height:1.45;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden;}
.pd-pret{margin:0 0 10px;font-weight:800;font-size:18px;color:var(--pd-accent);}
.pd-vechi{margin-left:6px;font-weight:500;font-size:13px;color:#9aa3ad;}
.pd-form{margin:0;}
.pd-btn{display:inline-flex;align-items:center;justify-content:center;min-height:40px;padding:9px 18px;border:0;border-radius:999px;background:var(--pd-accent);color:#fff !important;font:inherit;font-weight:700;font-size:14px;line-height:1.1;text-decoration:none;cursor:pointer;}
.pd-btn:hover{filter:brightness(.93);}
.pd-btn:focus-visible,.pd-carusel__btn:focus-visible,.pd-carusel:focus-visible,.pd-comp:focus-visible{outline:3px solid color-mix(in srgb,var(--pd-accent) 45%,transparent);outline-offset:2px;}
.pd-btn--contur{background:transparent;color:var(--pd-accent) !important;border:1.5px solid var(--pd-accent);}
.pd-epuizat{display:inline-flex;align-items:center;min-height:36px;padding:0 12px;border-radius:999px;border:1px solid #fecaca;background:#fff5f5;color:#b91c1c;font-weight:700;font-size:12px;white-space:nowrap;}
.pd-banner{margin:18px auto 0;padding:16px 22px;display:flex;align-items:center;justify-content:center;gap:10px;border-radius:16px;background:var(--pd-soft);color:var(--pd-accent) !important;text-decoration:none;font-weight:700;font-size:15px;}
.pd-banner:hover{filter:brightness(.97);}
.pd-banner svg{width:18px;height:18px;display:block;}
/* carusel */
.pd-carusel__nav{display:flex;gap:8px;flex:0 0 auto;}
.pd-carusel__btn{width:40px;height:40px;border-radius:999px;border:1.5px solid var(--pd-linie);background:#fff;color:var(--pd-text);display:grid;place-items:center;cursor:pointer;}
.pd-carusel__btn:hover:not([aria-disabled="true"]){border-color:var(--pd-accent);color:var(--pd-accent);}
.pd-carusel__btn[aria-disabled="true"]{opacity:.35;cursor:default;}
.pd-carusel__btn svg{width:18px;height:18px;}
.pd-carusel{display:flex;gap:16px;overflow-x:auto;scroll-snap-type:x mandatory;scroll-behavior:smooth;overscroll-behavior-x:contain;padding:2px 2px 10px;scrollbar-width:thin;}
.pd-carusel__item{flex:0 0 calc((100% - 48px) / 4);scroll-snap-align:start;min-width:0;}
.pd-carusel__item > .bv-popular-card{height:100%;}
/* evidentiat */
.pd-evid{display:grid;grid-template-columns:minmax(0,1.1fr) minmax(0,1fr);gap:16px;}
.pd-evid__mare{display:flex;flex-direction:column;border-radius:20px;background:var(--pd-soft);padding:16px;}
.pd-evid__mare .pd-poza{background:#fff;aspect-ratio:4/3;}
.pd-evid__mare .pd-corp{padding:14px 4px 2px;}
.pd-evid__mare .pd-nume{font-size:clamp(20px,2.2vw,28px);}
.pd-evid__mare .pd-desc{-webkit-line-clamp:4;font-size:15px;}
.pd-rand{display:flex;align-items:center;gap:12px;flex-wrap:wrap;}
.pd-rand .pd-pret{margin:0;}
.pd-evid__mici{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;align-content:start;}
.pd-mic{border:1px solid var(--pd-linie);border-radius:16px;padding:10px;background:#fff;}
.pd-mic .pd-corp{padding:8px 2px 0;}
.pd-mic .pd-nume{font-size:15px;}
.pd-mic .pd-pret{margin:0;font-size:16px;}
/* carduri late */
.pd-late{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;}
.pd-lat{display:grid;grid-template-columns:minmax(0,40%) minmax(0,1fr);gap:16px;align-items:center;border:1px solid var(--pd-linie);border-radius:18px;padding:12px;background:#fff;}
.pd-lat .pd-nume{font-size:18px;}
/* oferta */
.pd-oferta__timp{margin:8px 0 0;color:var(--pd-rosu);font-weight:700;font-size:15px;}
.pd-oferte{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;}
.pd-of{display:flex;flex-direction:column;border:1.5px solid rgba(227,28,35,.22);border-radius:18px;padding:10px;background:#fff;}
.pd-of .pd-corp{padding:10px 2px 0;display:flex;flex-direction:column;flex:1;}
.pd-of .pd-nume{font-size:16px;}
.pd-stoc{margin:0 0 10px;}
.pd-stoc__bara{height:6px;border-radius:999px;background:#fde2e2;overflow:hidden;}
.pd-stoc__bara span{display:block;height:100%;border-radius:999px;background:var(--pd-rosu);}
.pd-stoc__text{margin:5px 0 0;color:var(--pd-rosu);font-size:12px;font-weight:700;}
.pd-of .pd-form,.pd-of .pd-btn,.pd-of .pd-epuizat{margin-top:auto;align-self:flex-start;}
/* Tema publică pune colțuri drepte pe orice article din pagină (app.css, .site-shell article); cardurile designurilor rămân rotunjite, ca ale catalogului. */
.pd .pd-evid__mare,.pd .pd-mic,.pd .pd-lat,.pd .pd-of,.pd .pd-pachet{border-radius:18px !important;}
/* comparatie */
.pd-comp{overflow-x:auto;border:1px solid var(--pd-linie);border-radius:18px;background:#fff;}
.pd-comp table{width:100%;border-collapse:collapse;min-width:calc(150px + var(--pd-coloane) * 170px);}
.pd-comp th,.pd-comp td{padding:12px 14px;border-bottom:1px solid var(--pd-linie);text-align:center;vertical-align:middle;font-size:14px;}
.pd-comp tr:last-child th,.pd-comp tr:last-child td{border-bottom:0;}
.pd-comp tbody th{text-align:left;font-weight:600;color:var(--pd-mut);width:150px;}
.pd-comp tbody th,.pd-comp thead td{position:sticky;left:0;z-index:1;background:#fff;}
.pd-comp thead th{font-size:15px;}
.pd-comp thead th a{text-decoration:none;}
.pd-comp .is-rec{background:var(--pd-soft);}
.pd-comp__eticheta{display:inline-block;margin:0 0 6px;padding:3px 10px;border-radius:999px;background:var(--pd-accent);color:#fff;font-size:11px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;}
.pd-comp .pd-poza{width:min(120px,100%);margin:0 auto;}
.pd-comp .pd-pret{margin:0;}
.pd-comp__eco{color:var(--pd-accent);font-weight:700;}
/* pachet */
.pd-pachete{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;align-items:start;}
.pd-pachet{grid-column:span 2;border:1px solid var(--pd-linie);border-radius:20px;padding:14px;background:#fff;}
.pd-pachet__comp{display:flex;align-items:center;gap:6px;margin:0 0 12px;}
.pd-pachet__comp .pd-poza{flex:1 1 0;min-width:0;border-radius:12px;}
.pd-pachet__plus{flex:0 0 auto;color:var(--pd-mut);font-weight:700;font-size:18px;}
.pd-pachet__inca{flex:0 0 auto;padding:6px 9px;border-radius:999px;background:var(--pd-soft);font-size:12px;font-weight:700;}
.pd-pachet__lista{margin:0 0 8px;color:var(--pd-mut);font-size:13px;line-height:1.45;}
.pd-pachet__eco{display:inline-block;margin:0 0 10px;padding:4px 10px;border-radius:999px;background:var(--pd-soft);color:var(--pd-accent);font-weight:700;font-size:13px;}
@media (max-width:1000px){
  .pd-carusel__item{flex-basis:calc((100% - 16px) / 2.3);}
  .pd-oferte,.pd-pachete{grid-template-columns:repeat(2,minmax(0,1fr));}
}
@media (max-width:860px){
  .pd-evid{grid-template-columns:1fr;}
  .pd-late{grid-template-columns:1fr;}
}
@media (max-width:560px){
  .pd-carusel__item{flex-basis:78%;}
  .pd-pachete{grid-template-columns:1fr;}
  .pd-pachet{grid-column:auto;}
  .pd-cap--rand{align-items:center;}
  .pd-lat{gap:12px;grid-template-columns:minmax(0,38%) minmax(0,1fr);}
  .pd-lat .pd-desc{-webkit-line-clamp:2;}
  .pd-oferte{gap:10px;}
  .pd-of{padding:8px;}
  .pd-of .pd-nume{font-size:14px;}
  .pd-pret{font-size:16px;}
  .pd-bula--mare{font-size:16px;padding:7px 10px;}
  .pd-btn{padding:8px 12px;font-size:13px;}
  .pd-comp table{min-width:calc(104px + var(--pd-coloane) * 150px);}
  .pd-comp th,.pd-comp td{padding:10px 8px;font-size:13px;}
  .pd-comp tbody th{width:104px;}
}
</style>
<?php endif; ?>
<section class="pd pd--<?= $esc($design) ?>" id="<?= $esc($idSectiune) ?>" style="--pd-accent:<?= $esc($culoare) ?>">
  <div class="pd__in">
<?php if ($design === 'carusel'): ?>
    <div class="pd-cap pd-cap--rand">
      <div>
<?php if ($titlu !== ''): ?>
        <h2 class="pd-titlu"><?= $esc($titlu) ?></h2>
<?php endif; ?>
<?php if ($subtitlu !== ''): ?>
        <p class="pd-subtitlu"><?= $esc($subtitlu) ?></p>
<?php endif; ?>
      </div>
      <div class="pd-carusel__nav">
        <button type="button" class="pd-carusel__btn" data-pd-inapoi aria-controls="<?= $esc($idSectiune) ?>-pista" aria-label="Produsele de dinainte"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg></button>
        <button type="button" class="pd-carusel__btn" data-pd-inainte aria-controls="<?= $esc($idSectiune) ?>-pista" aria-label="Produsele următoare"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg></button>
      </div>
    </div>
    <div class="pd-carusel" id="<?= $esc($idSectiune) ?>-pista" data-pd-carusel tabindex="0" role="region" aria-roledescription="carusel" aria-label="<?= $esc($titlu !== '' ? $titlu : 'Produse') ?>">
<?php foreach ($products as $product): ?>
      <div class="pd-carusel__item">
<?php include __DIR__ . '/product-card.php'; ?>
      </div>
<?php endforeach; ?>
    </div>
<?php else: ?>
<?php if ($titlu !== '' || $subtitlu !== '' || $ramasOferta !== ''): ?>
    <div class="pd-cap">
<?php if ($titlu !== ''): ?>
      <h2 class="pd-titlu"><?= $esc($titlu) ?></h2>
<?php endif; ?>
<?php if ($subtitlu !== ''): ?>
      <p class="pd-subtitlu"><?= $esc($subtitlu) ?></p>
<?php endif; ?>
<?php if ($ramasOferta !== ''): ?>
      <p class="pd-oferta__timp" data-pd-pana="<?= (int) $optiuni['pana'] * 1000 ?>">Se termină în <span data-pd-pana-text><?= $esc($ramasOferta) ?></span></p>
<?php endif; ?>
    </div>
<?php endif; ?>
<?php if ($design === 'evidentiat'): ?>
<?php $mare = $products[0]; $dm = $date($mare); ?>
    <div class="pd-evid">
      <article class="pd-evid__mare">
        <?= $poza($mare, $dm, 'pd-poza', true) ?>
        <div class="pd-corp">
<?php if ($dm['categorie'] !== ''): ?>
          <p class="pd-cat"><?= $esc($dm['categorie']) ?></p>
<?php endif; ?>
          <h3 class="pd-nume"><a href="<?= $esc($dm['url']) ?>"><?= $esc($dm['nume']) ?></a></h3>
<?php if ($dm['desc'] !== ''): ?>
          <p class="pd-desc"><?= $esc($dm['desc']) ?></p>
<?php endif; ?>
          <div class="pd-rand"><?= $pretHtml($dm) ?><?= $buton($mare) ?></div>
        </div>
      </article>
<?php if (count($products) > 1): ?>
      <div class="pd-evid__mici">
<?php foreach (array_slice($products, 1, 4) as $mic): $d = $date($mic); ?>
        <article class="pd-mic">
          <?= $poza($mic, $d, 'pd-poza') ?>
          <div class="pd-corp">
<?php if ($d['categorie'] !== ''): ?>
            <p class="pd-cat"><?= $esc($d['categorie']) ?></p>
<?php endif; ?>
            <h3 class="pd-nume"><a href="<?= $esc($d['url']) ?>"><?= $esc($d['nume']) ?></a></h3>
            <?= $pretHtml($d) ?>
          </div>
        </article>
<?php endforeach; ?>
      </div>
<?php endif; ?>
    </div>
<?php elseif ($design === 'carduri-late'): ?>
    <div class="pd-late">
<?php foreach ($products as $p): $d = $date($p); ?>
      <article class="pd-lat">
        <?= $poza($p, $d, 'pd-poza') ?>
        <div class="pd-corp">
          <h3 class="pd-nume"><a href="<?= $esc($d['url']) ?>"><?= $esc($d['nume']) ?></a></h3>
<?php if ($d['desc'] !== ''): ?>
          <p class="pd-desc"><?= $esc($d['desc']) ?></p>
<?php endif; ?>
          <?= $pretHtml($d) ?>
<?php if ($poateCumpara && (int) ($p['out_of_stock'] ?? 0) === 1 && !\App\Support\Precomanda::estePrecomanda($p)): ?>
          <p style="margin:0 0 10px;"><span class="pd-epuizat">Stoc epuizat</span></p>
<?php endif; ?>
          <a class="pd-btn" href="<?= $esc($d['url']) ?>">Vezi produsul</a>
        </div>
      </article>
<?php endforeach; ?>
    </div>
<?php elseif ($design === 'oferta'): ?>
    <div class="pd-oferte">
<?php foreach ($products as $p): $d = $date($p); $ramase = $arePreturi ? DesignuriProduse::aratStocRamas($p, (int) ($optiuni['prag_stoc'] ?? DesignuriProduse::PRAG_STOC_IMPLICIT)) : null; ?>
      <article class="pd-of">
        <?= $poza($p, $d, 'pd-poza', true) ?>
        <div class="pd-corp">
          <h3 class="pd-nume"><a href="<?= $esc($d['url']) ?>"><?= $esc($d['nume']) ?></a></h3>
          <?= $pretHtml($d) ?>
<?php if ($ramase !== null): ?>
          <div class="pd-stoc">
            <div class="pd-stoc__bara" aria-hidden="true"><span style="width:<?= max(4, min(100, (int) round($ramase / max(1, (int) $optiuni['prag_stoc']) * 100))) ?>%"></span></div>
            <p class="pd-stoc__text"><?= $ramase === 1 ? 'Mai este o bucată' : 'Mai sunt ' . $ramase . ' bucăți' ?></p>
          </div>
<?php endif; ?>
          <?= $buton($p) ?>
        </div>
      </article>
<?php endforeach; ?>
    </div>
<?php elseif ($design === 'comparatie'): ?>
<?php
$cuPachete = array_filter($products, static fn (array $p): bool => isset($pachete[(int) ($p['id'] ?? 0)])) !== [];
$recomandat = (int) ($optiuni['recomandat'] ?? 0);
$col = static fn (array $p): string => (int) ($p['id'] ?? 0) === $recomandat && $recomandat > 0 ? ' class="is-rec"' : '';
$dateToate = array_map($date, $products);
?>
    <div class="pd-comp" role="region" tabindex="0" aria-label="<?= $esc($titlu !== '' ? $titlu : 'Comparația produselor') ?>" style="--pd-coloane:<?= count($products) ?>">
      <table>
        <thead>
          <tr>
            <td></td>
<?php foreach ($products as $i => $p): ?>
            <th scope="col"<?= $col($p) ?>><?php if ((int) ($p['id'] ?? 0) === $recomandat && $recomandat > 0): ?><span class="pd-comp__eticheta">Recomandat</span><br><?php endif; ?><a href="<?= $esc($dateToate[$i]['url']) ?>"><?= $esc($dateToate[$i]['nume']) ?></a></th>
<?php endforeach; ?>
          </tr>
        </thead>
        <tbody>
          <tr>
            <th scope="row"><span class="pd-ascuns">Poza</span></th>
<?php foreach ($products as $i => $p): ?>
            <td<?= $col($p) ?>><?= $poza($p, $dateToate[$i], 'pd-poza') ?></td>
<?php endforeach; ?>
          </tr>
<?php if ($cuPachete): ?>
          <tr>
            <th scope="row">Produse în pachet</th>
<?php foreach ($products as $p): ?>
            <td<?= $col($p) ?>><?= isset($pachete[(int) ($p['id'] ?? 0)]) ? (int) $pachete[(int) $p['id']]['numar'] : '—' ?></td>
<?php endforeach; ?>
          </tr>
<?php endif; ?>
<?php if ($arePreturi): ?>
          <tr>
            <th scope="row">Preț</th>
<?php foreach ($products as $i => $p): ?>
            <td<?= $col($p) ?>><p class="pd-pret"><?= $esc(DesignuriProduse::pret($dateToate[$i]['pret'])) ?></p></td>
<?php endforeach; ?>
          </tr>
          <tr>
            <th scope="row">Preț vechi</th>
<?php foreach ($products as $i => $p): $d = $dateToate[$i]; $vechi = $d['redus'] ? $d['baza'] : ($pachete[$d['id']]['suma'] ?? null); ?>
            <td<?= $col($p) ?>><?= $vechi !== null ? '<s class="pd-vechi">' . $esc(DesignuriProduse::pret((float) $vechi)) . '</s>' : '—' ?></td>
<?php endforeach; ?>
          </tr>
          <tr>
            <th scope="row">Economisești</th>
<?php foreach ($products as $i => $p): $d = $dateToate[$i]; $vechi = $d['redus'] ? $d['baza'] : ($pachete[$d['id']]['suma'] ?? null); ?>
            <td<?= $col($p) ?>><?php if ($vechi !== null && (float) $vechi > $d['pret']): ?><span class="pd-comp__eco"><?= $esc(DesignuriProduse::pret((float) $vechi - $d['pret'])) ?> (<?= (int) round(((float) $vechi - $d['pret']) / (float) $vechi * 100) ?>%)</span><?php else: ?>—<?php endif; ?></td>
<?php endforeach; ?>
          </tr>
<?php endif; ?>
<?php if ($poateCumpara): ?>
          <tr>
            <th scope="row"><span class="pd-ascuns">Cumpără</span></th>
<?php foreach ($products as $p): ?>
            <td<?= $col($p) ?>><?= $buton($p, 'Alege', (int) ($p['id'] ?? 0) === $recomandat && $recomandat > 0 ? 'pd-btn' : 'pd-btn pd-btn--contur') ?></td>
<?php endforeach; ?>
          </tr>
<?php endif; ?>
        </tbody>
      </table>
    </div>
<?php elseif ($design === 'pachet'): ?>
    <div class="pd-pachete">
<?php foreach ($products as $product): $d = $date($product); $pachet = $pachete[$d['id']] ?? null; ?>
<?php if (is_array($pachet) && ($pachet['componente'] ?? []) !== []): ?>
<?php $componente = $pachet['componente']; $vizibile = array_slice($componente, 0, 4); ?>
      <article class="pd-pachet">
        <div class="pd-pachet__comp">
<?php foreach ($vizibile as $j => $c): $img = \App\Support\PozeOptimizate::src(trim((string) ($c['image_url'] ?? '')) !== '' ? (string) $c['image_url'] : '/assets/img/product-placeholder.svg'); ?>
<?php if ($j > 0): ?>
          <span class="pd-pachet__plus" aria-hidden="true">+</span>
<?php endif; ?>
          <a class="pd-poza" href="<?= $esc((string) ($c['url'] ?? '') !== '' ? (string) $c['url'] : $d['url']) ?>" title="<?= $esc((string) ($c['name'] ?? '')) ?>"><img src="<?= $esc($img) ?>" alt="<?= $esc((string) ($c['name'] ?? '')) ?>" loading="lazy" decoding="async" onerror="this.onerror=null;this.src='/assets/img/product-placeholder.svg';"></a>
<?php endforeach; ?>
<?php if (count($componente) > 4): ?>
          <span class="pd-pachet__inca">+<?= count($componente) - 4 ?></span>
<?php endif; ?>
        </div>
        <h3 class="pd-nume"><a href="<?= $esc($d['url']) ?>"><?= $esc($d['nume']) ?></a></h3>
        <p class="pd-pachet__lista"><?= (int) $pachet['numar'] ?> produse: <?= $esc(implode(', ', array_map(static fn (array $c): string => trim((string) ($c['qty'] ?? '')) !== '' ? trim((string) $c['qty']) . ' × ' . (string) ($c['name'] ?? '') : (string) ($c['name'] ?? ''), $componente))) ?></p>
        <?= $pretHtml($d, $d['redus'] ? $d['baza'] : ($pachet['suma'] ?? null)) ?>
<?php $economie = $d['redus'] ? $d['baza'] - $d['pret'] : ($pachet['economie'] ?? null); ?>
<?php if ($arePreturi && $economie !== null && $economie > 0): ?>
        <p><span class="pd-pachet__eco">Economisești <?= $esc(DesignuriProduse::pret((float) $economie)) ?></span></p>
<?php endif; ?>
        <?= $buton($product, 'Adaugă pachetul') ?>
      </article>
<?php else: ?>
      <div class="pd-pachet-normal">
<?php include __DIR__ . '/product-card.php'; ?>
      </div>
<?php endif; ?>
<?php endforeach; ?>
    </div>
<?php endif; ?>
<?php endif; ?>
<?php if ($link !== ''): ?>
    <a class="pd-banner" href="<?= $esc($link) ?>">
      <span><?= $esc($textLink !== '' ? $textLink : 'Vezi toate') ?></span>
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6" stroke-linecap="round" stroke-linejoin="round"/></svg>
    </a>
<?php endif; ?>
  </div>
</section>
<?php if (DesignuriProduse::primaData('produse-design-script')): ?>
<script>
(() => {
  const porneste = () => {
    document.querySelectorAll('[data-pd-carusel]:not([data-pd-gata])').forEach((pista) => {
      pista.setAttribute('data-pd-gata', '1');
      const sectiune = pista.closest('.pd');
      const inapoi = sectiune ? sectiune.querySelector('[data-pd-inapoi]') : null;
      const inainte = sectiune ? sectiune.querySelector('[data-pd-inainte]') : null;
      const pas = () => {
        const element = pista.querySelector('.pd-carusel__item');
        const gol = parseFloat(getComputedStyle(pista).columnGap) || 16;
        return element ? element.getBoundingClientRect().width + gol : pista.clientWidth * 0.8;
      };
      const misca = (directie) => pista.scrollBy({ left: directie * pas(), behavior: 'smooth' });
      // La capăt butonul e „aria-disabled”, nu „disabled”: un buton dezactivat pierde focusul, iar cine apasă Enter pe
      // „Produsele următoare” ar ajunge, la ultimul produs, la începutul paginii.
      const oprit = (buton) => buton?.getAttribute('aria-disabled') === 'true';
      const stare = () => {
        const max = pista.scrollWidth - pista.clientWidth;
        inapoi?.setAttribute('aria-disabled', pista.scrollLeft <= 2 ? 'true' : 'false');
        inainte?.setAttribute('aria-disabled', pista.scrollLeft >= max - 2 ? 'true' : 'false');
        const nav = inapoi ? inapoi.parentElement : null;
        if (nav) nav.hidden = max <= 2;
      };
      inapoi?.addEventListener('click', () => { if (!oprit(inapoi)) misca(-1); });
      inainte?.addEventListener('click', () => { if (!oprit(inainte)) misca(1); });
      pista.addEventListener('keydown', (e) => {
        if (e.target !== pista) return;
        if (e.key === 'ArrowLeft') { e.preventDefault(); misca(-1); }
        if (e.key === 'ArrowRight') { e.preventDefault(); misca(1); }
      });
      pista.addEventListener('scroll', stare, { passive: true });
      window.addEventListener('resize', stare);
      stare();
    });
    document.querySelectorAll('[data-pd-pana]:not([data-pd-gata])').forEach((el) => {
      el.setAttribute('data-pd-gata', '1');
      const final = Number(el.getAttribute('data-pd-pana')) || 0;
      const text = el.querySelector('[data-pd-pana-text]');
      const doi = (n) => String(n).padStart(2, '0');
      const bate = () => {
        const rest = Math.floor((final - Date.now()) / 1000);
        if (rest <= 0) { el.hidden = true; return false; }
        const zile = Math.floor(rest / 86400);
        const ore = Math.floor((rest % 86400) / 3600);
        const min = Math.floor((rest % 3600) / 60);
        const sec = rest % 60;
        if (text) text.textContent = (zile > 0 ? zile + (zile === 1 ? ' zi ' : ' zile ') : '') + ((zile > 0 || ore > 0) ? ore + ' h ' : '') + doi(min) + ' min ' + doi(sec) + ' s';
        return true;
      };
      if (bate()) {
        const ceas = setInterval(() => { if (!bate()) clearInterval(ceas); }, 1000);
      }
    });
  };
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', porneste);
  } else {
    porneste();
  }
})();
</script>
<?php endif; ?>
