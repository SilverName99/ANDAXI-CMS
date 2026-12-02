<?php
/**
 * Cadourile din coș și din checkout (pluginul cadouri_checkout; App\Support\CadouriCheckout, docs/PLUGINURI.md, „Cadouri în
 * Checkout”). Cardurile deblocate sunt butoane ale unui formular (`POST /cos/cadou`, jetonul sesiunii), deci merg și fără
 * JavaScript; scriptul de jos trimite alegerea fără reîncărcarea paginii (în checkout nu se pierde ce s-a scris în formular).
 * Cardurile blocate sunt gri, cu lacăt și „Mai adaugă X lei”. Totul trece prin htmlspecialchars (numele și descrierea sunt
 * scrise în admin).
 *
 * @var array{baza: float, cadouri: list<array<string, mixed>>, ales: int, mesaj: ?string, jeton: string} $stareCadouri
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
$ales = (int) ($stareCadouri['ales'] ?? 0);
$numeAles = '';
foreach ($stareCadouri['cadouri'] as $c) {
    if ((int) $c['id'] === $ales) {
        $numeAles = (string) $c['nume'];
    }
}
$lacat = '<svg class="cadouri__lacat-svg" viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false">'
    . '<path fill="currentColor" d="M12 2a5 5 0 0 0-5 5v3H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2h-1V7a5 5 0 0 0-5-5zm-3 8V7a3 3 0 1 1 6 0v3H9zm3 4a2 2 0 0 1 1 3.73V19h-2v-1.27A2 2 0 0 1 12 14z"/></svg>';
$cutie = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path fill="currentColor" d="M20 7h-2.18A3 3 0 0 0 12 3.76 3 3 0 0 0 6.18 7H4a2 2 0 0 0-2 2v2a1 1 0 0 0 1 1h1v7a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-7h1a1 1 0 0 0 1-1V9a2 2 0 0 0-2-2zm-5-2a1 1 0 1 1 0 2h-2V6a1 1 0 0 1 1-1zm-6 0a1 1 0 0 1 1 1v1H8a1 1 0 1 1 0-2zM4 9h7v2H4zm2 4h5v6H6zm12 6h-5v-6h5zm2-8h-7V9h7z"/></svg>';
?>
<section class="cadouri cadouri--<?= $e($modCadouri) ?>" id="cadouri" data-cadouri data-cadouri-mod="<?= $e($modCadouri) ?>" aria-labelledby="cadouri-titlu-<?= $e($modCadouri) ?>">
    <style>
        .cadouri{--cadou-accent:var(--cart-primary,#2b8a57);--cadou-text:var(--cart-text,#26372e);--cadou-muted:var(--cart-muted,#6f8477);--cadou-border:var(--cart-border,#e5e8e1);margin-top:16px;padding-top:16px;border-top:1px solid #edf1eb;color:var(--cadou-text);font-family:inherit;}
        .cadouri *{box-sizing:border-box;}
        .cadouri__cap{display:flex;align-items:flex-start;gap:10px;margin:0 0 12px;}
        .cadouri__cap-icon{flex:0 0 36px;width:36px;height:36px;border-radius:999px;display:inline-flex;align-items:center;justify-content:center;background:#eef7f1;color:var(--cadou-accent);}
        .cadouri__titlu{margin:0;font-size:18px;line-height:1.25;font-weight:700;}
        .cadouri__sub{margin:2px 0 0;font-size:13px;line-height:1.4;color:var(--cadou-muted);}
        .cadouri__nota{margin:0 0 12px;padding:10px 12px;border-radius:10px;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;font-size:13px;line-height:1.4;}
        .cadouri__grila{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:12px;margin:0;padding:0;}
        .cadouri__card{position:relative;display:flex;flex-direction:column;align-items:stretch;gap:0;width:100%;min-height:72px;margin:0;padding:0;text-align:left;font:inherit;color:inherit;background:#fff;border:2px solid var(--cadou-border);border-radius:14px;overflow:hidden;cursor:pointer;transition:border-color .15s,box-shadow .15s;}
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
        .cadouri--checkout{margin:0 0 12px;padding:10px;border:1px solid #e2ece6;border-radius:12px;background:#f9fcfa;}
        .cadouri--checkout .cadouri__titlu{font-size:15px;}
        .cadouri--checkout .cadouri__cap{margin-bottom:8px;}
        .cadouri--checkout .cadouri__cap-icon{width:30px;height:30px;flex-basis:30px;}
        .cadouri--checkout .cadouri__grila{grid-template-columns:1fr;gap:8px;}
        .cadouri--checkout .cadouri__card{flex-direction:row;align-items:center;min-height:60px;border-width:1px;border-radius:10px;}
        .cadouri--checkout .cadouri__poza{flex:0 0 56px;width:56px;height:56px;aspect-ratio:auto;margin:6px 0 6px 6px;border-radius:8px;}
        .cadouri--checkout .cadouri__corp{padding:8px 10px;gap:2px;}
        .cadouri--checkout .cadouri__desc{display:none;}
        .cadouri--checkout .cadouri__lacat,.cadouri--checkout .cadouri__bifa{position:static;margin-right:10px;flex:0 0 auto;}
        .cadouri--checkout .cadouri__lacat{width:30px;height:30px;}
        .cadouri--checkout .cadouri__stare{padding-top:2px;}
        .cadouri--checkout .cadouri__renunta{margin-top:8px;}
        @media (max-width:600px){
            .cadouri__grila{grid-template-columns:1fr;}
            .cadouri--cos .cadouri__card{flex-direction:row;align-items:center;min-height:84px;}
            .cadouri--cos .cadouri__poza{flex:0 0 76px;width:76px;height:76px;aspect-ratio:auto;margin:8px 0 8px 8px;border-radius:10px;}
            .cadouri--cos .cadouri__lacat,.cadouri--cos .cadouri__bifa{top:8px;right:8px;}
            .cadouri--cos .cadouri__corp{padding-right:56px;}
            .cadouri__renunta{width:100%;}
        }
    </style>
    <div class="cadouri__cap">
        <span class="cadouri__cap-icon"><?= $cutie ?></span>
        <div>
            <h3 class="cadouri__titlu" id="cadouri-titlu-<?= $e($modCadouri) ?>"><?= $compact ? 'Cadoul tău' : 'Alege un cadou' ?></h3>
            <p class="cadouri__sub">Un singur cadou pe comandă. Se deblochează după valoarea produselor din coș (cu reducerile, fără transport).</p>
        </div>
    </div>
<?php if (trim((string) ($stareCadouri['mesaj'] ?? '')) !== ''): ?>
    <p class="cadouri__nota" role="status" data-cadouri-nota><?= $e((string) $stareCadouri['mesaj']) ?></p>
<?php endif; ?>
<?php // În previzualizarea din admin blocul stă în formularul editorului: un <form> în <form> e ignorat de browser, dar
      // </form>-ul lui închide formularul editorului și „Salvează cadoul” rămâne afară (nu mai trimite nimic). Acolo e un <div>. ?>
    <<?= $previzualizare ? 'div' : 'form method="post" action="/cos/cadou"' ?> data-cadouri-form>
<?php if (!$previzualizare): ?>
        <input type="hidden" name="jeton" value="<?= $e((string) $stareCadouri['jeton']) ?>">
        <input type="hidden" name="redirect_to" value="<?= $compact ? '/checkout' : '/cos' ?>">
<?php endif; ?>
        <div class="cadouri__grila" role="list">
<?php foreach ($stareCadouri['cadouri'] as $c): ?>
<?php
    $id = (int) $c['id'];
    $esteAles = $id === $ales;
    $deblocat = !empty($c['deblocat']);
    $nume = (string) $c['nume'];
    $descriere = trim((string) ($c['descriere'] ?? ''));
    $continut = CadouriCheckout::rezumatContinut($c);
    $poza = CadouriCheckout::pozaCard($c);
?>
            <div role="listitem">
<?php
    // Interiorul cardului, același pentru cardul deblocat (buton) și cel blocat (fără acțiune).
    ob_start();
?>
                    <span class="cadouri__poza"><img src="<?= $e($poza) ?>" alt="" loading="lazy" decoding="async" onerror="this.onerror=null;this.src='/assets/img/product-placeholder.svg';"></span>
                    <span class="cadouri__corp">
                        <span class="cadouri__nume"><?= $e($nume) ?></span>
<?php if ($descriere !== ''): ?>
                        <span class="cadouri__desc"><?= $e($descriere) ?></span>
<?php endif; ?>
<?php if ($continut !== '' && $compact): ?>
                        <span class="cadouri__prag"><?= $e($continut) ?></span>
<?php endif; ?>
<?php if ($deblocat): ?>
                        <span class="cadouri__stare"><?= $esteAles ? 'Cadoul tău' : 'Alege cadoul' ?></span>
<?php else: ?>
                        <span class="cadouri__prag">Pentru comenzi de la <?= $e(CadouriCheckout::lei((float) $c['prag'])) ?></span>
                        <span class="cadouri__stare" data-cadou-lipsa>Mai adaugă <?= $e(CadouriCheckout::lei((float) $c['lipsa'])) ?></span>
<?php endif; ?>
                    </span>
<?php $interior = (string) ob_get_clean(); ?>
<?php if ($deblocat): ?>
                <button type="<?= $previzualizare ? 'button' : 'submit' ?>" name="cadou" value="<?= $esteAles ? 0 : $id ?>" class="cadouri__card<?= $esteAles ? ' is-ales' : '' ?>" aria-pressed="<?= $esteAles ? 'true' : 'false' ?>" data-cadou="<?= $id ?>" title="<?= $e($esteAles ? 'Apasă din nou ca să renunți la cadou' : 'Alege acest cadou') ?>">
<?= $interior ?>
<?php if ($esteAles): ?>
                    <span class="cadouri__bifa">✓ Ales</span>
<?php endif; ?>
                </button>
<?php else: ?>
                <div class="cadouri__card is-blocat" aria-disabled="true" data-cadou="<?= $id ?>" data-cadou-blocat>
<?= $interior ?>
                    <span class="cadouri__lacat" title="Blocat"><?= $lacat ?><span style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);">Blocat</span></span>
                </div>
<?php endif; ?>
            </div>
<?php endforeach; ?>
        </div>
<?php if ($ales > 0 && $numeAles !== ''): ?>
        <p class="cadouri__ales-text" data-cadouri-ales>Ai ales: <strong><?= $e($numeAles) ?></strong>. Primești cadoul în colet, la preț 0.</p>
        <button type="<?= $previzualizare ? 'button' : 'submit' ?>" name="cadou" value="0" class="cadouri__renunta" data-cadouri-renunta>Renunț la cadou</button>
<?php endif; ?>
    </<?= $previzualizare ? 'div' : 'form' ?>>
<?php if (!$previzualizare): ?>
    <script>
    (() => {
        if (window.__cadouriPornite) { return; }
        window.__cadouriPornite = true;
        // Alegerea fără reîncărcarea paginii: același formular, cu răspuns JSON (blocul refăcut pe server). Orice eșec al
        // cererii trimite formularul obișnuit, deci alegerea merge și fără acest script.
        document.addEventListener('submit', (ev) => {
            const form = ev.target;
            if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-cadouri-form')) { return; }
            const buton = ev.submitter;
            if (!(buton instanceof HTMLButtonElement) || typeof window.fetch !== 'function') { return; }
            ev.preventDefault();
            const date = new FormData(form);
            date.set('cadou', buton.value);
            form.querySelectorAll('button').forEach((b) => { b.disabled = true; });
            fetch(form.action, { method: 'POST', body: date, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then((r) => r.json())
                .then((raspuns) => {
                    const sectiune = form.closest('[data-cadouri]');
                    if (raspuns && typeof raspuns.html === 'string' && sectiune) {
                        const loc = document.createElement('div');
                        loc.innerHTML = raspuns.html;
                        const nou = loc.querySelector('[data-cadouri]');
                        if (nou) { sectiune.replaceWith(nou); return; }
                    }
                    window.location.reload();
                })
                .catch(() => {
                    const ascuns = document.createElement('input');
                    ascuns.type = 'hidden';
                    ascuns.name = 'cadou';
                    ascuns.value = buton.value;
                    form.appendChild(ascuns);
                    form.submit();
                });
        });
    })();
    </script>
<?php endif; ?>
</section>
