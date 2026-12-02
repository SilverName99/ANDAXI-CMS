<?php
/**
 * Catalogul magazinului într-un design (decembrie 2026; {{shop_catalog|design=…}}; App\Support\DesignuriProduse;
 * docs/PLUGINURI.md, „Designurile listelor de produse”). Fără `design=` catalogul e cel de azi (shop-catalog.php), neatins.
 *
 *  - coloana: filtrele mereu la vedere într-o coloană în stânga, produsele câte 3; pe telefon filtrele sub butonul „Filtre”;
 *  - pastile: categoriile ca pastile pe un rând (un clic filtrează), produsele câte 4 pe toată lățimea, sortarea în dreapta;
 *  - vitrina: poze mari, 2–3 pe rând, fără chenare, numele și prețul centrate; filtrele sub un buton;
 *  - banner-categorie: bannerul categoriei (numele, descrierea și poza din SEO-ul ei sau poza produsului recomandat, butonul
 *    spre el; fără categorie, `titlu=` și `subtitlu=`), apoi pastilele și grila;
 *  - ghid: căutarea mare și „Cu ce te putem ajuta?” cu plăcile nevoilor (categoriile), apoi grila; căutarea filtrează pe loc
 *    produsele din pagină;
 *  - mixt: grila obișnuită cu cutiile de promoție (Produse → Cutii de promoție) puse între produse; filtrele sub butonul
 *    „Filtre” (sertarul din stânga), ca la vitrina.
 *
 * Aceleași date ca shop-catalog.php: produsele (cardul catalogului, product-card.php, cu regulile lui de preț, coș, BBD, stoc și
 * pluginuri), categoriile cu adresele lor (/categorie/{slug}), sortarea (?sort=…, cu categoria pe /magazin) și pagina curentă.
 * Culoarea: a temei (tema.json → culoare_principala); fonturile: ale paginii; clasa `shop-catalog-v2` păstrează hainele pe care
 * tema unui site le dă cardurilor catalogului.
 */
use App\Support\DesignuriProduse;

$design = DesignuriProduse::design((string) ($design ?? ''), DesignuriProduse::DESIGNURI_MAGAZIN);
$optiuni = is_array($optiuni ?? null) ? $optiuni : [];
$products = is_array($products ?? null) ? array_values($products) : [];
$categories = is_array($categories ?? null) ? $categories : [];
$categoryUrls = is_array($categoryUrls ?? null) ? $categoryUrls : [];
$activeCategory = trim((string) ($activeCategory ?? ''));
$sortKey = trim((string) ($sort ?? 'alpha_asc'));
$sortOptions = is_array($sortOptions ?? null) ? $sortOptions : [];
$urlCatalog = (string) ($urlCatalog ?? '/magazin');
$baseUrl = trim((string) ($baseUrl ?? $urlCatalog));
$baseUrl = $baseUrl !== '' ? $baseUrl : $urlCatalog;
$sortCategorySuffix = ($activeCategory !== '' && $baseUrl === $urlCatalog) ? '&categorie=' . rawurlencode($activeCategory) : '';
$descriereImplicita = (string) ($descriereImplicita ?? '');
$arePreturi = \App\Support\Plugins::vizibil('magazin');
$poateCumpara = \App\Support\Plugins::permiteInceput('magazin');
$areRecenzii = \App\Support\Plugins::vizibil('recenzii');
if (!$arePreturi) {
    unset($sortOptions['price_asc'], $sortOptions['price_desc']);
}
$sortareVizibila = (bool) ($sortareVizibila ?? true) && $sortOptions !== [];
$culoare = DesignuriProduse::culoareSigura((string) ($culoare ?? ''), \App\Support\Tema::CULOARE_IMPLICITA);
$banner = is_array($banner ?? null) ? $banner : null;
$placi = is_array($placi ?? null) ? $placi : [];
$cutii = is_array($cutii ?? null) ? $cutii : [];
$esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
$numar = count($products);
$textNumar = $numar === 1 ? '1 produs' : $numar . ($numar % 100 >= 20 || $numar === 0 ? ' de produse' : ' produse');
// Filtrele: „Toate” și fiecare categorie, cu adresa ei (aceleași ca radio-urile catalogului de azi).
$filtre = [['eticheta' => 'Toate', 'url' => $urlCatalog, 'activ' => $activeCategory === '', 'numar' => 0]];
foreach ($categories as $category) {
    $value = trim((string) ($category['value'] ?? ''));
    if ($value === '') {
        continue;
    }
    $filtre[] = [
        'eticheta' => trim((string) ($category['label'] ?? $value)),
        'url' => (string) ($categoryUrls[$value] ?? ($urlCatalog . '?categorie=' . rawurlencode($value))),
        'activ' => $activeCategory === $value,
        'numar' => max(0, (int) ($category['count'] ?? 0)),
    ];
}
$cuSertar = in_array($design, ['coloana', 'vitrina', 'mixt'], true);
$cuPastile = in_array($design, ['pastile', 'banner-categorie'], true);
$idSectiune = 'scd-' . $design;
$sortare = static function () use ($sortareVizibila, $sortOptions, $sortKey, $baseUrl, $sortCategorySuffix, $esc): string {
    if (!$sortareVizibila) {
        return '';
    }
    $html = '<div class="shop-catalog-v2__sort-wrap scd-sort"><button type="button" class="shop-catalog-v2__sort-btn" data-shop-sort-toggle aria-haspopup="true" aria-expanded="false">'
        . $esc((string) ($sortOptions[$sortKey] ?? reset($sortOptions)))
        . '<span class="shop-catalog-v2__sort-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 10l6 6 6-6"></path></svg></span></button>'
        . '<div class="shop-catalog-v2__sort-menu" data-shop-sort-menu>';
    foreach ($sortOptions as $cheie => $eticheta) {
        $html .= '<a class="shop-catalog-v2__sort-option' . ((string) $cheie === $sortKey ? ' is-active' : '') . '" href="' . $esc($baseUrl)
            . '?sort=' . rawurlencode((string) $cheie) . $sortCategorySuffix . '">' . $esc((string) $eticheta) . '</a>';
    }
    return $html . '</div></div>';
};
$listaFiltre = static function (string $clasa) use ($filtre, $esc): string {
    $html = '<ul class="' . $clasa . '">';
    foreach ($filtre as $f) {
        $html .= '<li><a href="' . $esc($f['url']) . '"' . ($f['activ'] ? ' class="is-activ" aria-current="page"' : '') . '>' . $esc($f['eticheta'])
            . ($f['numar'] > 0 ? ' <span>(' . (int) $f['numar'] . ')</span>' : '') . '</a></li>';
    }
    return $html . '</ul>';
};
// O cutie de promoție a grilei `mixt`: un link (cu linkul ei) sau o cutie simplă; culoarea ei sau a temei, poza dedesubt.
$cutieHtml = static function (array $cutie) use ($esc): string {
    $tag = $cutie['link'] !== '' ? 'a' : 'div';
    return '<' . $tag . ' class="scd-promo scd-promo--' . (int) $cutie['latime'] . ($cutie['imagine'] !== '' ? ' scd-promo--poza' : '') . '"'
        . ($cutie['link'] !== '' ? ' href="' . $esc($cutie['link']) . '"' : '')
        . ($cutie['culoare'] !== '' ? ' style="--scd-promo:' . $esc($cutie['culoare']) . '"' : '') . ' data-scd-promo>'
        . ($cutie['imagine'] !== '' ? '<img class="scd-promo__poza" src="' . $esc(\App\Support\PozeOptimizate::src($cutie['imagine'])) . '" alt="" loading="lazy" decoding="async">' : '')
        . '<strong>' . $esc($cutie['text']) . '</strong>'
        . ($cutie['subtext'] !== '' ? '<span>' . $esc($cutie['subtext']) . '</span>' : '')
        . '</' . $tag . '>';
};
$butonFiltre = '<button type="button" class="scd-btn-filtre" data-scd-filtre-deschide aria-expanded="false" aria-controls="' . $idSectiune . '-filtre">'
    . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" aria-hidden="true"><path d="M3 5h18"/><path d="M7 12h10"/><path d="M10 19h4"/></svg>Filtre'
    . ($activeCategory !== '' ? ' <span class="scd-btn-filtre__nr">1</span>' : '') . '</button>';
?>
<?php if (DesignuriProduse::primaData('shop-catalog-design-stiluri')): ?>
<style>
<?php include __DIR__ . '/product-card-styles.php'; ?>
.scd{--scd-soft:#f3f6f4;--scd-linie:#dfe6e2;--scd-text:#1f2a25;--scd-mut:#5f6b66;background:#fff;padding:20px 0 34px;color:var(--scd-text);font-family:inherit;}
@supports (color:color-mix(in srgb,red 50%,#fff)){.scd{--scd-soft:color-mix(in srgb,var(--scd-accent) 8%,#fff);--scd-linie:color-mix(in srgb,var(--scd-accent) 18%,#e5e7eb);}}
.scd *,.scd *::before,.scd *::after{box-sizing:border-box;}
.scd__in{width:min(1200px,92%);margin:0 auto;}
.scd [hidden]{display:none !important;}
.scd .pd-ascuns{position:absolute !important;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0;}
.scd a{color:inherit;}
.scd-bara{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:0 0 14px;flex-wrap:wrap;}
.scd-numar{margin:0;font-weight:700;font-size:14px;}
.scd-bara__dreapta{display:flex;align-items:center;gap:10px;margin-left:auto;}
.scd .shop-catalog-v2__sort-wrap{position:relative;}
.scd .shop-catalog-v2__sort-btn{border:1.5px solid var(--scd-linie);background:#fff;padding:8px 14px;border-radius:999px;font:inherit;font-weight:700;font-size:14px;line-height:1.1;color:var(--scd-accent);cursor:pointer;display:inline-flex;align-items:center;gap:8px;}
.scd .shop-catalog-v2__sort-chevron{display:inline-flex;width:16px;height:16px;transition:transform .2s ease;}
.scd .shop-catalog-v2__sort-chevron svg{width:15px;height:15px;display:block;}
.scd .shop-catalog-v2__sort-btn.is-open .shop-catalog-v2__sort-chevron{transform:rotate(180deg);}
.scd .shop-catalog-v2__sort-menu{position:absolute;right:0;top:calc(100% + 8px);min-width:210px;background:#fff;border:1px solid var(--scd-linie);border-radius:14px;box-shadow:0 14px 30px rgba(15,23,42,.14);padding:6px;display:none;z-index:30;}
.scd .shop-catalog-v2__sort-menu.is-open{display:block;}
.scd .shop-catalog-v2__sort-option{display:block;padding:9px 12px;border-radius:10px;text-decoration:none;font-size:14px;}
.scd .shop-catalog-v2__sort-option:hover{background:var(--scd-soft);}
.scd .shop-catalog-v2__sort-option.is-active{background:var(--scd-soft);color:var(--scd-accent);font-weight:700;}
.scd-btn-filtre{display:inline-flex;align-items:center;gap:8px;border:1.5px solid var(--scd-linie);background:#fff;border-radius:999px;padding:8px 14px;font:inherit;font-weight:700;font-size:14px;color:var(--scd-text);cursor:pointer;}
.scd-btn-filtre svg{width:18px;height:18px;color:var(--scd-accent);}
.scd-btn-filtre__nr{display:inline-grid;place-items:center;min-width:20px;height:20px;border-radius:999px;background:var(--scd-accent);color:#fff;font-size:12px;}
.scd .shop-catalog-v2__sort-btn:focus-visible,.scd-btn-filtre:focus-visible,.scd-pastile a:focus-visible,.scd-filtre a:focus-visible,.scd-placa:focus-visible,.scd-cauta input:focus-visible,.scd-filtre__inchide:focus-visible{outline:3px solid color-mix(in srgb,var(--scd-accent) 45%,transparent);outline-offset:2px;}
/* pastile */
.scd-pastile{display:flex;gap:8px;list-style:none;margin:0;padding:2px;overflow-x:auto;scrollbar-width:thin;min-width:0;flex:1 1 100%;}
.scd-pastile li{flex:0 0 auto;}
.scd-pastile a{display:inline-flex;align-items:center;gap:4px;padding:8px 14px;border-radius:999px;border:1.5px solid var(--scd-linie);background:#fff;text-decoration:none;font-size:14px;font-weight:600;white-space:nowrap;}
.scd-pastile a span{color:var(--scd-mut);font-weight:500;}
.scd-pastile a:hover{border-color:var(--scd-accent);}
.scd-pastile a.is-activ{background:var(--scd-accent);border-color:var(--scd-accent);color:#fff;}
.scd-pastile a.is-activ span{color:inherit;opacity:.85;}
/* grila */
.scd-grila{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;}
.scd--coloana .scd-grila{grid-template-columns:repeat(3,minmax(0,1fr));}
.scd .bv-popular__grid > .bv-popular-card{border-radius:22px !important;overflow:hidden !important;clip-path:inset(0 round 22px);}
.scd .bv-popular__grid > .bv-popular-card .bv-popular-card__media-wrap{border-radius:22px 22px 0 0 !important;overflow:hidden !important;}
.scd .bv-popular__grid > .bv-popular-card .bv-popular-card__media{border-radius:14px !important;overflow:hidden !important;}
.scd-gol{border:1px dashed var(--scd-linie);border-radius:12px;padding:14px;color:var(--scd-mut);font-weight:600;font-size:14px;}
/* coloana */
.scd-corp--coloana{display:grid;grid-template-columns:240px minmax(0,1fr);gap:24px;align-items:start;}
/* filtrele: coloana pe calculator, sertarul pe telefon (și mereu la vitrină) */
.scd-filtre__cap{display:none;}
.scd-filtre h2{margin:0 0 10px;font-size:13px;letter-spacing:.06em;text-transform:uppercase;}
.scd-filtre ul{list-style:none;margin:0;padding:0;display:grid;gap:2px;}
.scd-filtre li a{display:flex;justify-content:space-between;gap:8px;padding:8px 10px;border-radius:10px;text-decoration:none;font-size:14px;}
.scd-filtre li a span{color:var(--scd-mut);}
.scd-filtre li a:hover{background:var(--scd-soft);}
.scd-filtre li a.is-activ{background:var(--scd-soft);color:var(--scd-accent);font-weight:700;}
.scd--coloana .scd-filtre{position:sticky;top:16px;border:1px solid var(--scd-linie);border-radius:16px;padding:14px;background:#fff;}
.scd--coloana .scd-btn-filtre{display:none;}
.scd-umbra{position:fixed;inset:0;background:rgba(15,23,42,.38);z-index:1350;opacity:0;visibility:hidden;transition:opacity .25s ease,visibility .25s ease;}
.scd-umbra.is-open{opacity:1;visibility:visible;}
.scd--vitrina .scd-filtre,.scd--mixt .scd-filtre{position:fixed;left:0;top:0;bottom:0;width:min(88vw,360px);z-index:1360;background:#fff;padding:18px 16px 22px;overflow-y:auto;border-radius:0 18px 18px 0;transform:translateX(-106%);transition:transform .28s cubic-bezier(.2,.8,.2,1);visibility:hidden;}
.scd-filtre.is-open{transform:translateX(0);visibility:visible;}
.scd--vitrina .scd-filtre .scd-filtre__cap,.scd--mixt .scd-filtre .scd-filtre__cap{display:flex;}
@media (min-width:681px){
  .scd--mixt .scd-filtre{position:static;width:auto;z-index:auto;transform:none;border:1px solid transparent;border-radius:14px;padding:0 18px;margin:0;max-height:0;overflow:hidden;visibility:hidden;transition:max-height .34s cubic-bezier(.25,.8,.25,1),padding .34s cubic-bezier(.25,.8,.25,1),margin .34s cubic-bezier(.25,.8,.25,1),border-color .2s ease,visibility 0s linear .34s;}
  .scd--mixt .scd-filtre.is-open{max-height:720px;overflow-y:auto;padding:16px 18px;margin:0 0 18px;border-color:var(--scd-linie);visibility:visible;transition-delay:0s;}
  .scd--mixt .scd-filtre .scd-filtre__cap{display:none;}
  .scd--mixt .scd-filtre ul{grid-template-columns:repeat(4,minmax(0,1fr));gap:2px 16px;}
  .scd--mixt .scd-umbra{display:none;}
}
@media (min-width:681px) and (max-width:1100px){.scd--mixt .scd-filtre ul{grid-template-columns:repeat(2,minmax(0,1fr));}}
.scd-filtre__cap{align-items:center;justify-content:space-between;padding-bottom:12px;margin-bottom:14px;border-bottom:1px solid #e5e7eb;}
.scd-filtre__cap strong{font-size:18px;letter-spacing:.04em;}
.scd-filtre__inchide{border:0;background:none;font:400 30px/1 Arial,sans-serif;cursor:pointer;padding:2px 6px;color:inherit;}
/* vitrina */
.scd-vitrina{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:28px 20px;}
.scd-vit{text-align:center;}
.scd-vit__poza{position:relative;display:block;aspect-ratio:4/5;border-radius:6px;overflow:hidden;background:var(--scd-soft);margin:0 0 12px;}
.scd-vit__poza img{width:100%;height:100%;object-fit:cover;display:block;transition:transform .5s ease;}
.scd-vit__poza:hover img{transform:scale(1.035);}
.scd-vit__bula{position:absolute;top:12px;left:12px;padding:5px 10px;border-radius:999px;background:#e31c23;color:#fff;font-weight:800;font-size:13px;}
.scd-vit__nume{margin:0 0 4px;font-size:18px;font-weight:500;letter-spacing:.01em;}
.scd-vit__nume a{text-decoration:none;}
.scd-vit__pret{margin:0 0 10px;font-weight:700;font-size:16px;}
.scd-vit__pret s{margin-left:6px;font-weight:500;color:#9aa3ad;font-size:13px;}
.scd-vit .pd-btn{background:transparent;color:var(--scd-text) !important;border:1px solid var(--scd-linie);border-radius:999px;padding:7px 16px;font:inherit;font-size:13px;font-weight:600;cursor:pointer;text-decoration:none;display:inline-flex;}
.scd-vit .pd-btn:hover{border-color:var(--scd-accent);color:var(--scd-accent) !important;}
.scd-vit .pd-form{margin:0;}
.scd .pd-epuizat{display:inline-flex;align-items:center;min-height:32px;padding:0 12px;border-radius:999px;border:1px solid #fecaca;background:#fff5f5;color:#b91c1c;font-weight:700;font-size:12px;}
/* banner */
.scd-banner{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(0,1fr);align-items:center;gap:24px;border-radius:22px;background:var(--scd-soft);padding:clamp(20px,4vw,44px);margin:0 0 18px;overflow:hidden;}
.scd-banner__eticheta{margin:0 0 6px;color:var(--scd-mut);font-size:13px;letter-spacing:.04em;}
.scd-banner__titlu{margin:0 0 10px;font-size:clamp(26px,3.4vw,42px);line-height:1.1;}
.scd-banner__text{margin:0 0 18px;color:var(--scd-mut);font-size:16px;line-height:1.5;max-width:52ch;}
.scd-banner__cta{display:inline-flex;align-items:center;gap:8px;padding:11px 20px;border-radius:999px;background:var(--scd-accent);color:#fff !important;text-decoration:none;font-weight:700;font-size:15px;}
.scd-banner__poza{position:relative;display:block;aspect-ratio:1/1;max-height:340px;margin-left:auto;width:min(100%,340px);border-radius:18px;overflow:hidden;background:#fff;}
.scd-banner__poza img{width:100%;height:100%;object-fit:cover;display:block;}
/* ghid */
.scd-ghid{text-align:center;margin:6px 0 18px;}
.scd-ghid__titlu{margin:0 0 14px;font-size:clamp(24px,3vw,34px);}
.scd-cauta{position:relative;width:min(640px,100%);margin:0 auto 18px;}
.scd-cauta svg{position:absolute;left:18px;top:50%;width:20px;height:20px;transform:translateY(-50%);color:var(--scd-mut);pointer-events:none;}
.scd-cauta input{width:100%;padding:15px 18px 15px 50px;border-radius:999px;border:2px solid var(--scd-accent);font:inherit;font-size:16px;background:#fff;color:inherit;}
.scd-placi{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;text-align:left;}
.scd-placa{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:16px 18px;border-radius:14px;background:var(--scd-soft);text-decoration:none;font-weight:700;font-size:15px;border:1.5px solid transparent;}
.scd-placa:hover{border-color:var(--scd-accent);}
.scd-placa.is-activ{border-color:var(--scd-accent);background:#fff;color:var(--scd-accent);}
.scd-placa svg{width:16px;height:16px;flex:0 0 auto;}
/* mixt */
.scd-promo{position:relative;display:flex;flex-direction:column;justify-content:flex-end;gap:4px;min-height:260px;padding:22px;border-radius:22px;overflow:hidden;color:#fff !important;text-decoration:none;background:var(--scd-promo,var(--scd-accent));}
.scd-promo--2{grid-column:span 2;}
.scd-promo__poza{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;}
.scd-promo--poza::after{content:"";position:absolute;inset:0;background:linear-gradient(180deg,rgba(0,0,0,0) 35%,rgba(0,0,0,.6));}
.scd-promo strong,.scd-promo span{position:relative;z-index:1;}
.scd-promo strong{font-size:clamp(18px,2vw,24px);line-height:1.15;}
.scd-promo span{font-size:14px;opacity:.92;}
a.scd-promo:hover{filter:brightness(1.05);}
@media (max-width:1100px){
  .scd-grila,.scd--coloana .scd-grila{grid-template-columns:repeat(2,minmax(0,1fr));}
}
@media (max-width:900px){
  .scd-vitrina{grid-template-columns:repeat(2,minmax(0,1fr));gap:20px 14px;}
  .scd-banner{grid-template-columns:1fr;}
  .scd-banner__poza{margin:0;width:100%;max-height:none;aspect-ratio:16/10;}
}
@media (max-width:860px){
  .scd-corp--coloana{grid-template-columns:minmax(0,1fr);}
  .scd--coloana .scd-btn-filtre{display:inline-flex;}
  .scd--coloana .scd-filtre{position:fixed;left:0;top:0;bottom:0;width:min(88vw,360px);z-index:1360;background:#fff;padding:18px 16px 22px;overflow-y:auto;border:0;border-radius:0 18px 18px 0;transform:translateX(-106%);transition:transform .28s cubic-bezier(.2,.8,.2,1);visibility:hidden;}
  .scd--coloana .scd-filtre.is-open{transform:translateX(0);visibility:visible;}
  .scd--coloana .scd-filtre .scd-filtre__cap{display:flex;}
  .scd--coloana .scd-filtre > h2{display:none;}
}
@media (max-width:680px){
  .scd-grila,.scd--coloana .scd-grila{gap:12px;}
  .scd-bara{gap:10px;}
  .scd-promo{min-height:200px;padding:16px;}
  .scd .bv-popular-card__bubble{min-width:44px;height:44px;padding:0 6px;font-size:16px;}
  .scd .bv-popular-card__bubble--offer{padding:6px 8px;height:auto;font-size:9px;}
  .scd .bv-popular-card__bottom{flex-wrap:nowrap;align-items:center;gap:8px;}
  .scd .bv-popular-card__bottom > .bv-popular-card__price{min-width:0;flex:1 1 auto;}
  .scd .bv-popular-card__stock-out{width:34px;height:34px;min-height:34px;flex:0 0 34px;position:relative;margin-left:0;padding:0;border-radius:999px;white-space:normal;line-height:1;text-align:center;font-size:0;display:grid;place-items:center;}
  .scd .bv-popular-card__stock-out::before{content:"Stoc\A epuizat";position:absolute;inset:0;display:flex;align-items:center;justify-content:center;text-align:center;white-space:pre;font:700 7px/1.05 "DM Sans",Arial,sans-serif;color:#b91c1c;}
  .scd .bv-popular-card__price{font-size:17px !important;line-height:1.1;}
  .scd .bv-popular-card__old{font-size:10px !important;margin-left:4px;}
  .scd .bv-popular-card__cart-btn{width:34px;height:34px;}
  .scd .bv-popular-card__cart-btn svg{width:14px;height:14px;}
  .scd .bv-popular-card__name{font-size:22px;}
  .scd-vit__nume{font-size:15px;}
  .scd-placi{grid-template-columns:repeat(2,minmax(0,1fr));}
}
</style>
<?php endif; ?>
<section class="shop-catalog-v2 scd scd--<?= $esc($design) ?>" id="<?= $esc($idSectiune) ?>" data-shop-catalog-token="1" data-scd style="--scd-accent:<?= $esc($culoare) ?>">
  <div class="scd__in">
<?php if ($design === 'banner-categorie' && is_array($banner)): ?>
<?php
$recomandat = is_array($banner['produs'] ?? null) ? $banner['produs'] : null;
$imagineBanner = trim((string) ($banner['imagine'] ?? ''));
$imagineBanner = DesignuriProduse::linkSigur($imagineBanner) !== '' ? $imagineBanner : '';
if ($imagineBanner === '' && $recomandat !== null) {
    $imagineBanner = trim((string) ($recomandat['image_url'] ?? ''));
}
$imagineBanner = $imagineBanner !== '' ? \App\Support\PozeOptimizate::src($imagineBanner) : '';
$urlRecomandat = $recomandat !== null ? '/produs/' . rawurlencode(trim((string) ($recomandat['slug'] ?? ''))) : '';
[$procentBanner] = $recomandat !== null ? DesignuriProduse::reducere($recomandat) : [0];
?>
    <div class="scd-banner">
      <div>
        <p class="scd-banner__eticheta"><?= $esc((string) $banner['eticheta']) ?></p>
        <h2 class="scd-banner__titlu"><?= $esc((string) $banner['titlu']) ?></h2>
<?php if (trim((string) $banner['descriere']) !== ''): ?>
        <p class="scd-banner__text"><?= $esc((string) $banner['descriere']) ?></p>
<?php endif; ?>
<?php if ($urlRecomandat !== ''): ?>
        <a class="scd-banner__cta" href="<?= $esc($urlRecomandat) ?>">Vezi recomandarea<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6" stroke-linecap="round" stroke-linejoin="round"/></svg></a>
<?php endif; ?>
      </div>
<?php if ($imagineBanner !== ''): ?>
      <a class="scd-banner__poza" href="<?= $esc($urlRecomandat !== '' ? $urlRecomandat : '#' . $idSectiune) ?>"<?= $urlRecomandat === '' ? ' tabindex="-1" aria-hidden="true"' : '' ?>>
        <img src="<?= $esc($imagineBanner) ?>" alt="<?= $esc($recomandat !== null ? (string) ($recomandat['name'] ?? '') : (string) $banner['titlu']) ?>"<?= \App\Support\ImageDimensions::atribute($imagineBanner) ?> decoding="async" onerror="this.onerror=null;this.src='/assets/img/product-placeholder.svg';">
<?php if ($arePreturi && $procentBanner > 0): ?>
        <span class="scd-vit__bula">-<?= (int) $procentBanner ?>%</span>
<?php endif; ?>
      </a>
<?php endif; ?>
    </div>
<?php endif; ?>
<?php if ($design === 'ghid'): ?>
    <div class="scd-ghid">
      <h2 class="scd-ghid__titlu"><?= $esc(trim((string) ($optiuni['intrebare'] ?? '')) !== '' ? (string) $optiuni['intrebare'] : 'Cu ce te putem ajuta?') ?></h2>
      <form class="scd-cauta" role="search" action="<?= $esc($baseUrl) ?>" method="get" data-scd-cauta>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
        <label class="pd-ascuns" for="<?= $esc($idSectiune) ?>-q">Caută un produs sau o problemă</label>
        <input type="search" id="<?= $esc($idSectiune) ?>-q" name="q" placeholder="Caută un produs sau o problemă…" autocomplete="off">
      </form>
<?php if ($placi !== []): ?>
      <nav class="scd-placi" aria-label="Alege după nevoie">
<?php foreach ($placi as $placa): ?>
        <a class="scd-placa<?= !empty($placa['activa']) ? ' is-activ' : '' ?>" href="<?= $esc((string) $placa['url']) ?>"<?= !empty($placa['activa']) ? ' aria-current="page"' : '' ?>><?= $esc((string) $placa['eticheta']) ?><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg></a>
<?php endforeach; ?>
      </nav>
<?php endif; ?>
    </div>
<?php endif; ?>
    <div class="scd-bara">
<?php if ($cuPastile): ?>
      <nav aria-label="Categorii" style="display:contents;"><?= $listaFiltre('scd-pastile') ?></nav>
<?php endif; ?>
<?php if ($cuSertar): ?>
      <?= $butonFiltre ?>
<?php endif; ?>
      <p class="scd-numar" data-scd-numar><?= $esc($textNumar) ?></p>
      <div class="scd-bara__dreapta"><?= $sortare() ?></div>
    </div>
    <div class="scd-corp<?= $design === 'coloana' ? ' scd-corp--coloana' : '' ?>">
<?php if ($cuSertar): ?>
      <div class="scd-umbra" data-scd-umbra></div>
      <aside class="scd-filtre" id="<?= $esc($idSectiune) ?>-filtre" data-scd-filtre aria-label="Filtre">
        <div class="scd-filtre__cap"><strong>FILTRE</strong><button type="button" class="scd-filtre__inchide" data-scd-filtre-inchide aria-label="Închide filtrele">×</button></div>
        <h2>Categorii</h2>
        <?= $listaFiltre('scd-filtre__lista') ?>
      </aside>
<?php endif; ?>
      <div class="scd-lista">
<?php if ($products === []): ?>
        <div class="scd-gol">Nu există produse pentru filtrele selectate.</div>
<?php elseif ($design === 'vitrina'): ?>
        <div class="scd-vitrina">
<?php foreach ($products as $product): ?>
<?php
$numeV = trim((string) ($product['name'] ?? 'Produs'));
$urlV = '/produs/' . rawurlencode(trim((string) ($product['slug'] ?? '')));
$imgV = trim((string) ($product['image_url'] ?? ''));
$imgV = \App\Support\PozeOptimizate::src($imgV !== '' ? $imgV : '/assets/img/product-placeholder.svg');
[$procentV] = DesignuriProduse::reducere($product);
$pretV = (float) ($product['price'] ?? 0);
$bazaV = (float) ($product['base_price'] ?? $pretV);
?>
          <article class="scd-vit" data-product-category="<?= $esc((string) ($product['category'] ?? '')) ?>">
            <a class="scd-vit__poza" href="<?= $esc($urlV) ?>">
              <img src="<?= $esc($imgV) ?>" alt="<?= $esc($numeV) ?>"<?= \App\Support\ImageDimensions::atribute($imgV) ?><?= \App\Support\VarianteImagini::atribute($imgV) ?> loading="lazy" decoding="async" onerror="this.onerror=null;this.src='/assets/img/product-placeholder.svg';">
<?php if ($arePreturi && $procentV > 0): ?>
              <span class="scd-vit__bula">-<?= (int) $procentV ?>%</span>
<?php endif; ?>
              <?= \App\Support\Campanii::insignaCard($product) ?>
            </a>
            <h3 class="scd-vit__nume"><a href="<?= $esc($urlV) ?>"><?= $esc($numeV) ?></a></h3>
<?php if ($arePreturi): ?>
            <p class="scd-vit__pret"><?= $esc(DesignuriProduse::pret($pretV)) ?><?php if ((bool) ($product['has_sale_price'] ?? false) && $bazaV > $pretV): ?><s><?= $esc(DesignuriProduse::pret($bazaV)) ?></s><?php endif; ?></p>
<?php endif; ?>
<?php $etichetaButon = 'Adaugă în coș'; $clasaButon = 'pd-btn'; include __DIR__ . '/produs-buton.php'; ?>
          </article>
<?php endforeach; ?>
        </div>
<?php else: ?>
        <div class="bv-popular__grid scd-grila" data-scd-grila>
<?php if ($design === 'mixt'): ?>
<?php foreach (DesignuriProduse::grilaMixta($products, $cutii) as $element): ?>
<?php if ($element['tip'] === 'produs'): ?>
<?php $product = $element['date']; include __DIR__ . '/product-card.php'; ?>
<?php else: ?>
          <?= $cutieHtml($element['date']) ?>

<?php endif; ?>
<?php endforeach; ?>
<?php else: ?>
<?php foreach ($products as $product): ?>
<?php include __DIR__ . '/product-card.php'; ?>
<?php endforeach; ?>
<?php endif; ?>
        </div>
<?php endif; ?>
<?php if ($design === 'ghid'): ?>
        <div class="scd-gol" data-scd-fara-rezultat hidden>Nu am găsit produse pentru căutarea ta. Încearcă alt cuvânt sau alege o nevoie de mai sus.</div>
<?php endif; ?>
      </div>
    </div>
  </div>
</section>
<script>
(() => {
  const root = document.getElementById(<?= json_encode($idSectiune) ?>);
  if (!root) return;
  const sortToggle = root.querySelector('[data-shop-sort-toggle]');
  const sortMenu = root.querySelector('[data-shop-sort-menu]');
  const filtre = root.querySelector('[data-scd-filtre]');
  const umbra = root.querySelector('[data-scd-umbra]');
  const deschide = root.querySelector('[data-scd-filtre-deschide]');
  const inchide = root.querySelector('[data-scd-filtre-inchide]');
  const inchideSortarea = () => {
    sortMenu?.classList.remove('is-open');
    sortToggle?.classList.remove('is-open');
    sortToggle?.setAttribute('aria-expanded', 'false');
  };
  sortToggle?.addEventListener('click', (e) => {
    e.preventDefault();
    const deschis = !sortMenu?.classList.contains('is-open');
    sortMenu?.classList.toggle('is-open', deschis);
    sortToggle.classList.toggle('is-open', deschis);
    sortToggle.setAttribute('aria-expanded', deschis ? 'true' : 'false');
  });
  // Sertarul deschis (telefon, vitrina) e o fereastră peste pagină: dialog modal, iar Tab rămâne în el până se închide. La mixt pe
  // calculator filtrele se deschid sub buton, în pagină (ca în catalogul de azi): nu e fereastră, iar butonul le și închide.
  const caSertar = () => !!filtre && getComputedStyle(filtre).position === 'fixed';
  const filtreDeschise = (da) => {
    if (!filtre) return;
    filtre.classList.toggle('is-open', da);
    umbra?.classList.toggle('is-open', da);
    deschide?.setAttribute('aria-expanded', da ? 'true' : 'false');
    if (da && !caSertar()) return;
    if (da) {
      filtre.setAttribute('role', 'dialog');
      filtre.setAttribute('aria-modal', 'true');
      inchide?.focus();
    } else {
      filtre.removeAttribute('role');
      filtre.removeAttribute('aria-modal');
      if (deschide && filtre.contains(document.activeElement)) deschide.focus();
    }
  };
  const tineFocusul = (e) => {
    if (e.key !== 'Tab' || !filtre?.classList.contains('is-open') || !caSertar()) return;
    const elemente = Array.from(filtre.querySelectorAll('a[href], button:not([disabled])')).filter((el) => el.getClientRects().length > 0);
    if (!elemente.length) return;
    const primul = elemente[0];
    const ultimul = elemente[elemente.length - 1];
    const inauntru = filtre.contains(document.activeElement);
    if (e.shiftKey && (!inauntru || document.activeElement === primul)) {
      e.preventDefault();
      ultimul.focus();
    } else if (!e.shiftKey && (!inauntru || document.activeElement === ultimul)) {
      e.preventDefault();
      primul.focus();
    }
  };
  deschide?.addEventListener('click', () => filtreDeschise(!(caSertar() ? false : filtre?.classList.contains('is-open'))));
  inchide?.addEventListener('click', () => filtreDeschise(false));
  umbra?.addEventListener('click', () => filtreDeschise(false));
  document.addEventListener('click', (e) => {
    if (e.target instanceof Node && !root.contains(e.target)) inchideSortarea();
  });
  document.addEventListener('keydown', (e) => {
    tineFocusul(e);
    if (e.key === 'Escape') {
      inchideSortarea();
      if (filtre?.classList.contains('is-open')) filtreDeschise(false);
    }
  });
  // Ghidul: căutarea filtrează pe loc produsele din pagină (numele, descrierea, categoria), fără diacritice.
  const cauta = root.querySelector('[data-scd-cauta]');
  if (cauta) {
    const camp = cauta.querySelector('input');
    const grila = root.querySelector('[data-scd-grila]');
    const numar = root.querySelector('[data-scd-numar]');
    const faraRezultat = root.querySelector('[data-scd-fara-rezultat]');
    const textInitial = numar ? numar.textContent : '';
    const norm = (s) => String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    const carduri = grila ? Array.from(grila.children) : [];
    const index = carduri.map((card) => norm(card.textContent + ' ' + (card.getAttribute('data-product-category') || '')));
    const filtreaza = () => {
      const cuvinte = norm(camp.value).split(/\s+/).filter(Boolean);
      let vazute = 0;
      carduri.forEach((card, i) => {
        const potrivit = cuvinte.every((c) => index[i].includes(c));
        card.hidden = !potrivit;
        if (potrivit) vazute++;
      });
      if (faraRezultat) faraRezultat.hidden = vazute > 0;
      if (numar) numar.textContent = cuvinte.length ? (vazute === 1 ? '1 produs găsit' : vazute + (vazute % 100 >= 20 ? ' de' : '') + ' produse găsite') : textInitial;
    };
    camp.addEventListener('input', filtreaza);
    cauta.addEventListener('submit', (e) => { e.preventDefault(); filtreaza(); });
  }
})();
</script>
