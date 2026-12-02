<?php
/**
 * Cadourile din coș și din checkout (pluginul cadouri_checkout; App\Support\CadouriCheckout, docs/PLUGINURI.md, „Cadouri în
 * Checkout”). Cardurile deblocate sunt butoane ale unui formular (`POST /cos/cadou`, jetonul sesiunii), deci merg și fără
 * JavaScript; scriptul de jos trimite alegerea fără reîncărcarea paginii (în checkout nu se pierde ce s-a scris în formular).
 * Cardurile blocate sunt gri, cu lacăt și „Mai adaugă X lei”. Totul trece prin htmlspecialchars (numele, descrierea, mărimile
 * și textele blocului sunt scrise în admin).
 *
 *  - **Coșul** (`cos`): titlul, subtitlul și grila cardurilor; un cadou cu mărimi deschide fereastra mărimilor (un <dialog> cu
 *    formularul lui: doar mărimile cu stoc, „Confirmă”).
 *  - **Checkout-ul** (`checkout`), compact: cadoul ales (poza, numele, mărimea) cu „Modifică”, altfel „Alege cadoul” (cu cel
 *    puțin un cadou deblocat), altfel „Mai adaugă X ca să primești un cadou”. „Modifică” / „Alege cadoul” deschid fereastra cu
 *    doi pași: 1. cadoul (cardurile, „Renunț la cadou”), 2. mărimea (doar la un cadou cu mărimi).
 *  - **Previzualizarea** din admin (`previzualizare`): cardurile coșului, într-un <div> (stă în formularul editorului), fără
 *    jeton, fără ferestre și fără script.
 * Fără JavaScript, un cadou cu mărimi trimis fără mărime întoarce cu `?cadou_marimi=<id>` (fereastra lui deschisă), iar
 * „Alege cadoul” / „Modifică” sunt linkuri spre `/checkout?cadouri=alege` (fereastra deschisă).
 *
 * @var array{baza: float, cadouri: list<array<string, mixed>>, ales: int, mesaj: ?string, jeton: string} $stareCadouri
 *      (și, din CadouriCheckout::stare: varianta, texte, deschide, alegeDeschis)
 * @var string $modCadouri 'cos' | 'checkout' | 'previzualizare'
 */
use App\Support\CadouriCheckout;

$stareCadouri = is_array($stareCadouri ?? null) ? $stareCadouri : null;
if ($stareCadouri === null || ($stareCadouri['cadouri'] ?? []) === []) {
    return;
}
$modCadouri = in_array($modCadouri ?? 'cos', ['cos', 'checkout', 'previzualizare'], true) ? (string) $modCadouri : 'cos';
$compact = $modCadouri === 'checkout';
$previzualizare = $modCadouri === 'previzualizare';
$e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$texte = is_array($stareCadouri['texte'] ?? null) ? CadouriCheckout::texteDin($stareCadouri['texte']) : CadouriCheckout::texteDin([]);
$ales = (int) ($stareCadouri['ales'] ?? 0);
$variantaAleasa = (string) ($stareCadouri['varianta'] ?? '');
$deschide = (int) ($stareCadouri['deschide'] ?? 0);
$cadouAles = null;
$oriceDeblocat = false;
foreach ($stareCadouri['cadouri'] as $c) {
    if ((int) $c['id'] === $ales) {
        $cadouAles = $c;
    }
    $oriceDeblocat = $oriceDeblocat || !empty($c['deblocat']);
}
$numeAles = $cadouAles !== null ? CadouriCheckout::numeCuVarianta($cadouAles, $variantaAleasa) : '';
$inapoi = $compact ? '/checkout' : '/cos';
$idAlege = 'cadouri-alege';
// Ferestrele mărimilor: doar pentru cadourile deblocate cu mărimi (cu stoc), pe site.
$cuMarimi = [];
if (!$previzualizare) {
    foreach ($stareCadouri['cadouri'] as $c) {
        if (!empty($c['deblocat']) && CadouriCheckout::variante($c) !== [] && (array) ($c['variante_stoc'] ?? []) !== []) {
            $cuMarimi[(int) $c['id']] = $c;
        }
    }
}
$idMarimi = static fn (int $id): string => 'cadou-marimi-' . $id . '-' . $modCadouri;
$lacat = '<svg class="cadouri__lacat-svg" viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false">'
    . '<path fill="currentColor" d="M12 2a5 5 0 0 0-5 5v3H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2h-1V7a5 5 0 0 0-5-5zm-3 8V7a3 3 0 1 1 6 0v3H9zm3 4a2 2 0 0 1 1 3.73V19h-2v-1.27A2 2 0 0 1 12 14z"/></svg>';
$cutie = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path fill="currentColor" d="M20 7h-2.18A3 3 0 0 0 12 3.76 3 3 0 0 0 6.18 7H4a2 2 0 0 0-2 2v2a1 1 0 0 0 1 1h1v7a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-7h1a1 1 0 0 0 1-1V9a2 2 0 0 0-2-2zm-5-2a1 1 0 1 1 0 2h-2V6a1 1 0 0 1 1-1zm-6 0a1 1 0 0 1 1 1v1H8a1 1 0 1 1 0-2zM4 9h7v2H4zm2 4h5v6H6zm12 6h-5v-6h5zm2-8h-7V9h7z"/></svg>';
$campuriFormular = static fn (): string => $previzualizare ? '' : '        <input type="hidden" name="jeton" value="' . $e((string) $stareCadouri['jeton']) . '">' . "\n"
    . '        <input type="hidden" name="redirect_to" value="' . $inapoi . '">' . "\n";

// Un card: deblocat = buton al formularului (alege; ales fără mărimi = renunță; cu mărimi = deschide mărimile), blocat = gri.
$card = static function (array $c) use ($e, $ales, $variantaAleasa, $texte, $previzualizare, $lacat, $cuMarimi, $idMarimi): string {
    $id = (int) $c['id'];
    $esteAles = $id === $ales;
    $deblocat = !empty($c['deblocat']);
    $descriere = trim((string) ($c['descriere'] ?? ''));
    $poza = CadouriCheckout::pozaCard($c);
    $marimi = isset($cuMarimi[$id]);
    $interior = '                    <span class="cadouri__poza"><img src="' . $e($poza) . '" alt="" loading="lazy" decoding="async" onerror="this.onerror=null;this.src=\'/assets/img/product-placeholder.svg\';"></span>' . "\n"
        . '                    <span class="cadouri__corp">' . "\n"
        . '                        <span class="cadouri__nume">' . $e((string) $c['nume']) . '</span>' . "\n";
    if ($descriere !== '') {
        $interior .= '                        <span class="cadouri__desc">' . $e($descriere) . '</span>' . "\n";
    }
    if ($deblocat) {
        $stare = $esteAles ? 'Cadoul tău' . ($variantaAleasa !== '' ? ' · mărimea ' . $variantaAleasa : '') : $texte['cadouri_text_alege'];
        $interior .= '                        <span class="cadouri__stare">' . $e($stare) . '</span>' . "\n";
    } else {
        $interior .= '                        <span class="cadouri__prag">Pentru comenzi de la ' . $e(CadouriCheckout::lei((float) $c['prag'])) . '</span>' . "\n"
            . '                        <span class="cadouri__stare" data-cadou-lipsa>Mai adaugă ' . $e(CadouriCheckout::lei((float) $c['lipsa'])) . '</span>' . "\n";
    }
    $interior .= '                    </span>' . "\n";
    if (!$deblocat) {
        return '                <div class="cadouri__card is-blocat" aria-disabled="true" data-cadou="' . $id . '" data-cadou-blocat>' . "\n" . $interior
            . '                    <span class="cadouri__lacat" title="Blocat">' . $lacat . '<span class="cadouri__ascuns">Blocat</span></span>' . "\n"
            . '                </div>' . "\n";
    }
    $valoare = $marimi ? $id : ($esteAles ? 0 : $id);
    $titlu = $marimi ? 'Alege mărimea' : ($esteAles ? 'Apasă din nou ca să renunți la cadou' : 'Alege acest cadou');
    return '                <button type="' . ($previzualizare ? 'button' : 'submit') . '" name="cadou" value="' . $valoare . '" class="cadouri__card'
        . ($esteAles ? ' is-ales' : '') . '" aria-pressed="' . ($esteAles ? 'true' : 'false') . '" data-cadou="' . $id . '"'
        . ($marimi ? ' data-cadou-marimi="' . $e($idMarimi($id)) . '" aria-haspopup="dialog"' : '') . ' title="' . $e($titlu) . '">' . "\n"
        . $interior . ($esteAles ? '                    <span class="cadouri__bifa">✓ Ales</span>' . "\n" : '') . '                </button>' . "\n";
};
$grila = static function () use ($stareCadouri, $card): string {
    $html = '        <div class="cadouri__grila" role="list">' . "\n";
    foreach ($stareCadouri['cadouri'] as $c) {
        $html .= '            <div role="listitem">' . "\n" . $card($c) . '            </div>' . "\n";
    }
    return $html . '        </div>' . "\n";
};
// Formularul mărimilor unui cadou (în fereastra lui, în coș; pasul 2 al ferestrei, în checkout).
$formularMarimi = static function (array $c) use ($e, $ales, $variantaAleasa, $inapoi, $compact, $campuriFormular, $idMarimi, $idAlege): string {
    $id = (int) $c['id'];
    $variante = (array) $c['variante_stoc'];
    $alesaAici = $id === $ales && in_array($variantaAleasa, $variante, true) ? $variantaAleasa : (count($variante) === 1 ? (string) $variante[0] : '');
    $titluId = $idMarimi($id) . '-titlu';
    $html = '        <form method="post" action="/cos/cadou" class="cadouri__marime-form" data-cadouri-form>' . "\n" . $campuriFormular()
        . '        <input type="hidden" name="cadou" value="' . $id . '">' . "\n"
        . '        <div class="cadouri__dialog-cap">' . "\n"
        . '            <span class="cadouri__dialog-poza"><img src="' . $e(CadouriCheckout::pozaCard($c)) . '" alt="" loading="lazy" decoding="async"></span>' . "\n"
        . '            <div class="cadouri__dialog-titluri"><h4 class="cadouri__dialog-titlu" id="' . $e($titluId) . '">Alege mărimea</h4>'
        . '<p class="cadouri__sub">' . $e((string) $c['nume']) . '</p></div>' . "\n"
        . '            <a class="cadouri__inchide" href="' . $inapoi . '#cadouri" data-cadouri-inchide aria-label="Închide"><span aria-hidden="true">×</span></a>' . "\n"
        . '        </div>' . "\n"
        . '        <fieldset class="cadouri__marimi"><legend class="cadouri__ascuns">Mărimea pentru ' . $e((string) $c['nume']) . '</legend>' . "\n";
    foreach ($variante as $v) {
        $html .= '            <label class="cadouri__marime"><input type="radio" name="varianta" value="' . $e((string) $v) . '" required'
            . ((string) $v === $alesaAici ? ' checked' : '') . '><span>' . $e((string) $v) . '</span></label>' . "\n";
    }
    $html .= '        </fieldset>' . "\n" . '        <div class="cadouri__dialog-actiuni">' . "\n";
    $html .= $compact
        ? '            <a class="cadouri__buton cadouri__buton--secundar" href="/checkout?cadouri=alege#cadouri" data-cadouri-inapoi="' . $e($idAlege) . '">Înapoi</a>' . "\n"
        : '            <button type="submit" name="cadou" value="0" formnovalidate class="cadouri__buton cadouri__buton--secundar" data-cadouri-renunta-marime>Renunță</button>' . "\n";
    return $html . '            <button type="submit" class="cadouri__buton" data-cadouri-confirma>Confirmă</button>' . "\n"
        . '        </div>' . "\n" . '        </form>' . "\n";
};
?>
<section class="cadouri cadouri--<?= $e($modCadouri) ?>" id="cadouri" data-cadouri data-cadouri-mod="<?= $e($modCadouri) ?>" aria-labelledby="cadouri-titlu-<?= $e($modCadouri) ?>">
    <style>
        .cadouri{--cadou-accent:var(--cart-primary,#2b8a57);--cadou-text:var(--cart-text,#26372e);--cadou-muted:var(--cart-muted,#6f8477);--cadou-border:var(--cart-border,#e5e8e1);margin-top:16px;padding-top:16px;border-top:1px solid #edf1eb;color:var(--cadou-text);font-family:inherit;}
        .cadouri *{box-sizing:border-box;}
        .cadouri__ascuns{position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0;}
        .cadouri__cap{display:flex;align-items:flex-start;gap:10px;margin:0 0 12px;}
        .cadouri__cap-icon{flex:0 0 36px;width:36px;height:36px;border-radius:999px;display:inline-flex;align-items:center;justify-content:center;background:#eef7f1;color:var(--cadou-accent);}
        .cadouri__titlu{margin:0;font-size:18px;line-height:1.25;font-weight:700;}
        .cadouri__sub{margin:2px 0 0;font-size:13px;line-height:1.4;color:var(--cadou-muted);}
        .cadouri__nota{margin:0 0 12px;padding:10px 12px;border-radius:10px;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;font-size:13px;line-height:1.4;}
        .cadouri__grila{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:12px;margin:0;padding:0;}
        .cadouri__card{position:relative;display:flex;flex-direction:column;align-items:stretch;gap:0;width:100%;height:100%;min-height:72px;margin:0;padding:0;text-align:left;font:inherit;color:inherit;background:#fff;border:2px solid var(--cadou-border);border-radius:14px;overflow:hidden;cursor:pointer;transition:border-color .15s,box-shadow .15s;}
        button.cadouri__card:hover{border-color:var(--cadou-accent);box-shadow:0 4px 14px rgba(20,60,40,.08);}
        button.cadouri__card:focus-visible{outline:3px solid var(--cadou-accent);outline-offset:2px;}
        .cadouri__card.is-ales{border-color:var(--cadou-accent);box-shadow:0 0 0 3px rgba(43,138,87,.18);}
        .cadouri__poza{display:block;aspect-ratio:4/3;background:#f6f8f5;overflow:hidden;}
        .cadouri__poza img{display:block;width:100%;height:100%;object-fit:cover;}
        .cadouri__corp{display:flex;flex-direction:column;gap:4px;padding:10px 12px 12px;flex:1 1 auto;}
        .cadouri__nume{font-size:15px;line-height:1.25;font-weight:700;}
        .cadouri__desc{font-size:12.5px;line-height:1.35;color:var(--cadou-muted);}
        .cadouri__prag{font-size:12px;line-height:1.3;color:var(--cadou-muted);}
        .cadouri__stare{margin-top:auto;padding-top:6px;font-size:13px;font-weight:700;color:var(--cadou-accent);}
        .cadouri__card.is-blocat{cursor:not-allowed;background:#f4f5f4;border-style:dashed;}
        .cadouri__card.is-blocat .cadouri__poza img{filter:grayscale(1);opacity:.45;}
        .cadouri__card.is-blocat .cadouri__nume,.cadouri__card.is-blocat .cadouri__desc{color:#8a948e;}
        .cadouri__card.is-blocat .cadouri__stare{color:#5b655f;}
        .cadouri__lacat{position:absolute;top:10px;right:10px;width:38px;height:38px;border-radius:999px;display:flex;align-items:center;justify-content:center;background:rgba(30,41,35,.78);color:#fff;}
        .cadouri__bifa{position:absolute;top:10px;right:10px;padding:4px 10px;border-radius:999px;background:var(--cadou-accent);color:#fff;font-size:12px;font-weight:700;}
        .cadouri__renunta{margin-top:12px;min-height:44px;padding:10px 16px;border:1px solid #d7e3d8;border-radius:999px;background:#f0f5f1;color:#2f5f44;font:inherit;font-size:13px;font-weight:700;cursor:pointer;}
        .cadouri__ales-text{margin:12px 0 0;font-size:13px;color:var(--cadou-muted);}
        .cadouri__buton{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:44px;padding:10px 18px;border:1px solid var(--cadou-accent);border-radius:999px;background:var(--cadou-accent);color:#fff;font:inherit;font-size:14px;font-weight:700;line-height:1.2;text-decoration:none;cursor:pointer;}
        .cadouri__buton:hover{filter:brightness(.95);}
        .cadouri__buton:focus-visible,.cadouri__inchide:focus-visible,.cadouri__renunta:focus-visible{outline:3px solid var(--cadou-accent);outline-offset:2px;}
        .cadouri__buton--secundar{background:#f0f5f1;border-color:#d7e3d8;color:#2f5f44;}
        .cadouri--checkout{margin:0 0 12px;padding:10px;border:1px solid #e2ece6;border-radius:12px;background:#f9fcfa;}
        .cadouri--checkout .cadouri__titlu{font-size:15px;}
        .cadouri--checkout .cadouri__cap{margin-bottom:8px;align-items:center;}
        .cadouri--checkout .cadouri__cap-icon{width:30px;height:30px;flex-basis:30px;}
        .cadouri__ales{display:flex;align-items:center;gap:10px;padding:8px;border:1px solid var(--cadou-border);border-radius:12px;background:#fff;}
        .cadouri__ales-poza{flex:0 0 56px;width:56px;height:56px;border-radius:8px;overflow:hidden;background:#f6f8f5;}
        .cadouri__ales-poza img{display:block;width:100%;height:100%;object-fit:cover;}
        .cadouri__ales-corp{display:flex;flex-direction:column;gap:2px;flex:1 1 auto;min-width:0;}
        .cadouri__ales-marime{font-size:13px;color:var(--cadou-muted);}
        .cadouri__ales .cadouri__buton{flex:0 0 auto;}
        .cadouri--checkout .cadouri__ales-text{margin-top:8px;}
        .cadouri__mai-adauga{margin:0;font-size:14px;line-height:1.45;color:var(--cadou-text);}
        .cadouri__mai-adauga strong{color:var(--cadou-accent);}
        .cadouri__dialog{width:min(560px,calc(100vw - 24px));max-width:none;max-height:calc(100vh - 48px);margin:0;padding:0;border:0;border-radius:16px;background:#fff;color:var(--cadou-text);box-shadow:0 24px 60px rgba(16,40,28,.28);overflow:auto;overscroll-behavior:contain;}
        .cadouri__dialog[open]{position:fixed;top:50%;left:50%;right:auto;bottom:auto;transform:translate(-50%,-50%);z-index:2147483000;}
        .cadouri__dialog::backdrop{background:rgba(16,28,22,.55);}
        .cadouri__dialog .cadouri__pas,.cadouri__dialog > form{padding:16px;}
        .cadouri__pas[hidden]{display:none;}
        .cadouri__dialog-cap{display:flex;align-items:flex-start;gap:12px;margin:0 0 14px;}
        .cadouri__dialog-titluri{flex:1 1 auto;min-width:0;}
        .cadouri__dialog-titlu{margin:0;font-size:18px;line-height:1.25;font-weight:700;}
        .cadouri__dialog-poza{flex:0 0 52px;width:52px;height:52px;border-radius:10px;overflow:hidden;background:#f6f8f5;}
        .cadouri__dialog-poza img{display:block;width:100%;height:100%;object-fit:cover;}
        .cadouri__inchide{flex:0 0 44px;width:44px;height:44px;border-radius:999px;display:inline-flex;align-items:center;justify-content:center;background:#f0f5f1;color:#2f5f44;font-size:24px;line-height:1;text-decoration:none;}
        .cadouri__marimi{display:flex;flex-wrap:wrap;gap:10px;margin:0 0 16px;padding:0;border:0;min-width:0;}
        .cadouri__marime{position:relative;display:inline-flex;}
        .cadouri__marime input{position:absolute;inset:0;width:100%;height:100%;margin:0;opacity:0;cursor:pointer;}
        .cadouri__marime span{display:inline-flex;align-items:center;justify-content:center;min-width:76px;min-height:48px;padding:10px 16px;border:2px solid var(--cadou-border);border-radius:12px;background:#fff;font-size:15px;font-weight:700;}
        .cadouri__marime input:checked + span{border-color:var(--cadou-accent);background:#eef7f1;box-shadow:0 0 0 3px rgba(43,138,87,.18);}
        .cadouri__marime input:focus-visible + span{outline:3px solid var(--cadou-accent);outline-offset:2px;}
        .cadouri__dialog-actiuni{display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap;}
        .cadouri__dialog .cadouri__renunta{width:auto;}
        @media (max-width:600px){
            .cadouri__grila{grid-template-columns:1fr;}
            .cadouri--cos .cadouri__card,.cadouri__dialog .cadouri__card{flex-direction:row;align-items:center;min-height:84px;}
            .cadouri--cos .cadouri__poza,.cadouri__dialog .cadouri__poza{flex:0 0 76px;width:76px;height:76px;aspect-ratio:auto;margin:8px 0 8px 8px;border-radius:10px;}
            .cadouri--cos .cadouri__lacat,.cadouri--cos .cadouri__bifa,.cadouri__dialog .cadouri__lacat,.cadouri__dialog .cadouri__bifa{top:8px;right:8px;}
            .cadouri--cos .cadouri__corp,.cadouri__dialog .cadouri__corp{padding-right:56px;}
            .cadouri__renunta{width:100%;}
            .cadouri__dialog{width:100%;max-height:88vh;border-radius:16px 16px 0 0;}
            .cadouri__dialog[open]{top:auto;bottom:0;left:0;transform:none;}
            .cadouri__dialog-actiuni .cadouri__buton{flex:1 1 0;}
            .cadouri__ales{flex-wrap:wrap;}
            .cadouri__ales .cadouri__buton{flex:1 1 100%;}
        }
    </style>
<?php if ($compact): ?>
    <div class="cadouri__cap">
        <span class="cadouri__cap-icon"><?= $cutie ?></span>
        <div>
            <h3 class="cadouri__titlu" id="cadouri-titlu-checkout" tabindex="-1">Cadoul tău</h3>
        </div>
    </div>
<?php else: ?>
    <div class="cadouri__cap">
        <span class="cadouri__cap-icon"><?= $cutie ?></span>
        <div>
            <h3 class="cadouri__titlu" id="cadouri-titlu-<?= $e($modCadouri) ?>" tabindex="-1"><?= $e($texte['cadouri_text_titlu']) ?></h3>
            <p class="cadouri__sub"><?= $e($texte['cadouri_text_subtitlu']) ?></p>
        </div>
    </div>
<?php endif; ?>
<?php if (trim((string) ($stareCadouri['mesaj'] ?? '')) !== ''): ?>
    <p class="cadouri__nota" role="status" data-cadouri-nota><?= $e((string) $stareCadouri['mesaj']) ?></p>
<?php endif; ?>
<?php if ($compact): ?>
<?php // Checkout: doar starea, compactă; cardurile stau în fereastră. ?>
<?php if ($cadouAles !== null): ?>
    <div class="cadouri__ales" data-cadouri-ales-card="<?= $ales ?>">
        <span class="cadouri__ales-poza"><img src="<?= $e(CadouriCheckout::pozaCard($cadouAles)) ?>" alt="" loading="lazy" decoding="async" onerror="this.onerror=null;this.src='/assets/img/product-placeholder.svg';"></span>
        <span class="cadouri__ales-corp">
            <span class="cadouri__nume"><?= $e((string) $cadouAles['nume']) ?></span>
<?php if ($variantaAleasa !== ''): ?>
            <span class="cadouri__ales-marime" data-cadouri-ales-marime>Mărimea <?= $e($variantaAleasa) ?></span>
<?php endif; ?>
        </span>
        <a class="cadouri__buton cadouri__buton--secundar" href="/checkout?cadouri=alege#cadouri" data-cadouri-deschide="<?= $idAlege ?>" aria-haspopup="dialog"><?= $e($texte['cadouri_text_modifica']) ?></a>
    </div>
    <p class="cadouri__ales-text" data-cadouri-ales><?= CadouriCheckout::textHtml($texte['cadouri_text_ales'], ['cadou' => $numeAles]) ?></p>
<?php elseif ($oriceDeblocat): ?>
    <a class="cadouri__buton" href="/checkout?cadouri=alege#cadouri" data-cadouri-deschide="<?= $idAlege ?>" aria-haspopup="dialog"><?= $e($texte['cadouri_text_alege']) ?></a>
<?php else: ?>
    <p class="cadouri__mai-adauga" data-cadouri-mai-adauga><?= CadouriCheckout::textHtml($texte['cadouri_text_mai_adauga'],
        ['suma' => CadouriCheckout::lei(CadouriCheckout::lipsaMinima($stareCadouri['cadouri']))]) ?></p>
<?php endif; ?>
<?php if ($cadouAles !== null || $oriceDeblocat): ?>
<?php $deschisMarimi = isset($cuMarimi[$deschide]); ?>
    <dialog class="cadouri__dialog" id="<?= $idAlege ?>" aria-labelledby="<?= $idAlege ?>-titlu" data-cadouri-dialog<?= !empty($stareCadouri['alegeDeschis']) || $deschisMarimi ? ' open' : '' ?>>
        <div class="cadouri__pas" data-cadouri-pas="cadou"<?= $deschisMarimi ? ' hidden' : '' ?>>
        <div class="cadouri__dialog-cap">
            <div class="cadouri__dialog-titluri"><h4 class="cadouri__dialog-titlu" id="<?= $idAlege ?>-titlu"><?= $e($texte['cadouri_text_titlu']) ?></h4>
                <p class="cadouri__sub"><?= $e($texte['cadouri_text_subtitlu']) ?></p></div>
            <a class="cadouri__inchide" href="/checkout#cadouri" data-cadouri-inchide aria-label="Închide"><span aria-hidden="true">×</span></a>
        </div>
        <form method="post" action="/cos/cadou" data-cadouri-form>
<?= $campuriFormular() ?>
<?= $grila() ?>
<?php if ($cadouAles !== null): ?>
        <button type="submit" name="cadou" value="0" class="cadouri__renunta" data-cadouri-renunta>Renunț la cadou</button>
<?php endif; ?>
        </form>
        </div>
<?php foreach ($cuMarimi as $idCadou => $c): ?>
        <div class="cadouri__pas" id="<?= $e($idMarimi($idCadou)) ?>" data-cadouri-pas="marime"<?= $deschide === $idCadou ? '' : ' hidden' ?>>
<?= $formularMarimi($c) ?>
        </div>
<?php endforeach; ?>
    </dialog>
<?php endif; ?>
<?php else: ?>
<?php // În previzualizarea din admin blocul stă în formularul editorului: un <form> în <form> e ignorat de browser, dar
      // </form>-ul lui închide formularul editorului și „Salvează cadoul” rămâne afară (nu mai trimite nimic). Acolo e un <div>. ?>
    <<?= $previzualizare ? 'div' : 'form method="post" action="/cos/cadou"' ?> data-cadouri-form>
<?= $campuriFormular() ?>
<?= $grila() ?>
<?php if ($ales > 0 && $numeAles !== ''): ?>
        <p class="cadouri__ales-text" data-cadouri-ales><?= CadouriCheckout::textHtml($texte['cadouri_text_ales'], ['cadou' => $numeAles]) ?></p>
        <button type="<?= $previzualizare ? 'button' : 'submit' ?>" name="cadou" value="0" class="cadouri__renunta" data-cadouri-renunta>Renunț la cadou</button>
<?php endif; ?>
    </<?= $previzualizare ? 'div' : 'form' ?>>
<?php foreach ($cuMarimi as $idCadou => $c): ?>
    <dialog class="cadouri__dialog" id="<?= $e($idMarimi($idCadou)) ?>" aria-labelledby="<?= $e($idMarimi($idCadou)) ?>-titlu" data-cadouri-dialog<?= $deschide === $idCadou ? ' open' : '' ?>>
<?= $formularMarimi($c) ?>
    </dialog>
<?php endforeach; ?>
<?php endif; ?>
<?php if (!$previzualizare): ?>
    <script>
    (() => {
        if (window.__cadouriPornite) { return; }
        window.__cadouriPornite = true;
        // Ferestrele (<dialog>): mărimile unui cadou și, în checkout, alegerea în doi pași (cadoul, apoi mărimea). showModal ține
        // focusul în fereastră și o închide la Esc; un clic pe fundal o închide și el.
        const pasi = (dialog) => Array.prototype.slice.call(dialog.querySelectorAll('[data-cadouri-pas]'));
        const arataPas = (dialog, pas) => {
            const toti = pasi(dialog);
            if (!toti.length) { return; }
            const tinta = pas || toti[0];
            toti.forEach((p) => { p.hidden = p !== tinta; });
            const titlu = tinta.querySelector('h4[id]');
            if (titlu) { dialog.setAttribute('aria-labelledby', titlu.id); }
        };
        const deschide = (dialog, pas) => {
            if (!(dialog instanceof HTMLElement) || dialog.tagName !== 'DIALOG') { return; }
            arataPas(dialog, pas);
            let modal = false;
            try { modal = dialog.matches(':modal'); } catch (_e) { modal = false; }
            if (!dialog.open || !modal) {
                if (dialog.open) { dialog.close(); }
                if (typeof dialog.showModal === 'function') { dialog.showModal(); } else { dialog.setAttribute('open', ''); }
            }
            const vizibil = pas || pasi(dialog)[0] || dialog;
            // Focusul: mărimea aleasă (sau prima), altfel cadoul ales (sau primul card), altfel „Închide” (în această ordine).
            const focus = ['input[type="radio"]:checked', 'input[type="radio"]', 'button.cadouri__card.is-ales', 'button.cadouri__card', '.cadouri__inchide']
                .map((sel) => vizibil.querySelector(sel)).filter(Boolean)[0];
            if (focus) { focus.focus(); }
        };
        const inchide = (dialog) => {
            if (dialog && dialog.open) { dialog.close(); }
        };
        document.addEventListener('click', (ev) => {
            const tinta = ev.target instanceof Element ? ev.target : null;
            if (!tinta) { return; }
            const el = tinta.closest('[data-cadouri-deschide], [data-cadouri-inchide], [data-cadouri-inapoi]');
            if (el && el.closest('[data-cadouri]')) {
                ev.preventDefault();
                if (el.hasAttribute('data-cadouri-deschide')) {
                    deschide(document.getElementById(el.getAttribute('data-cadouri-deschide') || ''), null);
                } else if (el.hasAttribute('data-cadouri-inapoi')) {
                    const dialog = el.closest('dialog');
                    if (dialog) { deschide(dialog, null); }
                } else {
                    inchide(el.closest('dialog'));
                }
                return;
            }
            // Clicul pe fundal (în afara cutiei ferestrei) o închide.
            if (tinta.tagName === 'DIALOG' && tinta.hasAttribute('data-cadouri-dialog')) {
                const r = tinta.getBoundingClientRect();
                if (ev.clientX < r.left || ev.clientX > r.right || ev.clientY < r.top || ev.clientY > r.bottom) { tinta.close(); }
            }
        });
        // Alegerea fără reîncărcarea paginii: același formular, cu răspuns JSON (blocul refăcut pe server). Orice eșec al
        // cererii trimite formularul obișnuit, deci alegerea merge și fără acest script.
        document.addEventListener('submit', (ev) => {
            const form = ev.target;
            if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-cadouri-form')) { return; }
            const buton = ev.submitter;
            // Un cadou cu mărimi: întâi mărimea (fereastra lui, sau pasul 2 al ferestrei din checkout).
            if (buton instanceof HTMLButtonElement && buton.hasAttribute('data-cadou-marimi')) {
                const tinta = document.getElementById(buton.getAttribute('data-cadou-marimi') || '');
                if (tinta) {
                    ev.preventDefault();
                    if (tinta.tagName === 'DIALOG') { deschide(tinta, null); } else if (tinta.closest('dialog')) { deschide(tinta.closest('dialog'), tinta); }
                    return;
                }
            }
            if (typeof window.fetch !== 'function') { return; }
            ev.preventDefault();
            const date = new FormData(form);
            if (buton instanceof HTMLButtonElement && buton.name) { date.set(buton.name, buton.value); }
            form.querySelectorAll('button').forEach((b) => { b.disabled = true; });
            fetch(form.action, { method: 'POST', body: date, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then((r) => r.json())
                .then((raspuns) => {
                    const sectiune = form.closest('[data-cadouri]');
                    if (raspuns && typeof raspuns.html === 'string' && sectiune) {
                        const loc = document.createElement('div');
                        loc.innerHTML = raspuns.html;
                        const nou = loc.querySelector('[data-cadouri]');
                        if (nou) {
                            const dialog = form.closest('dialog');
                            if (dialog && dialog.open) { dialog.close(); }
                            sectiune.replaceWith(nou);
                            const focus = nou.querySelector('[data-cadouri-nota]') ? nou.querySelector('.cadouri__titlu')
                                : nou.querySelector('button.cadouri__card.is-ales, [data-cadouri-deschide], .cadouri__titlu');
                            if (focus) { focus.focus(); }
                            return;
                        }
                    }
                    window.location.reload();
                })
                .catch(() => {
                    if (buton instanceof HTMLButtonElement && buton.name) {
                        const ascuns = document.createElement('input');
                        ascuns.type = 'hidden';
                        ascuns.name = buton.name;
                        ascuns.value = buton.value;
                        form.appendChild(ascuns);
                    }
                    form.submit();
                });
        });
        // Fereastra deschisă de server (formularul fără JavaScript, ?cadou_marimi= / ?cadouri=alege): ca fereastră modală.
        document.querySelectorAll('dialog[data-cadouri-dialog][open]').forEach((dialog) => {
            deschide(dialog, dialog.querySelector('[data-cadouri-pas]:not([hidden])'));
        });
    })();
    </script>
<?php endif; ?>
</section>
