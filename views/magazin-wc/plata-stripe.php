<?php
/**
 * Plata cu cardul pe pagina plății comenzii (pista H; în `comanda-plata.php`, ca `$plata`): formularul Stripe încorporat, montat de
 * `wc/v1/stripe-oc.js` în `[data-ax-wc-stripe-formular]` (sesiunea o cere scriptul, la `POST /api/wc/stripe/sesiune`). Fără
 * JavaScript — ori dacă Stripe.js nu se încarcă — rămâne formularul de dedesubt: plata pe pagina Stripe, cu întoarcerea pe pagina
 * de mulțumire. Scriptul îl ascunde cât formularul încorporat merge.
 *
 * @var array<string, mixed> $comanda
 * @var string $jeton nonce-ul paginii plății (Jeton::wp('plata'))
 * @var string $cheie cheia publică Stripe
 */
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$numar = (string) $comanda['order_number'];
$key = (string) $comanda['wc_order_key'];
?>
<div class="ax-wc-stripe" data-ax-wc-stripe data-adresa="/api/wc/stripe/sesiune" data-cheie="<?= $e($cheie) ?>"
    data-comanda="<?= $e($numar) ?>" data-key="<?= $e($key) ?>" data-jeton="<?= $e($jeton) ?>">
    <div class="ax-wc-stripe__formular" data-ax-wc-stripe-formular></div>
    <p class="ax-wc__mesaj ax-wc__mesaj--info" data-ax-wc-stripe-stare hidden>Se încarcă formularul de plată…</p>
    <form method="post" action="/api/wc/stripe/sesiune" class="ax-wc-stripe__pagina" data-ax-wc-stripe-pagina>
        <input type="hidden" name="mod" value="pagina">
        <input type="hidden" name="comanda" value="<?= $e($numar) ?>">
        <input type="hidden" name="key" value="<?= $e($key) ?>">
        <input type="hidden" name="jeton" value="<?= $e($jeton) ?>">
        <button type="submit" class="ax-wc__buton ax-wc__buton--lat">Plătește cu cardul</button>
        <p class="ax-wc__nota">Te trimitem pe pagina securizată de plată Stripe, apoi înapoi aici.</p>
    </form>
</div>
