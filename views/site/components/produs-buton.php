<?php
/**
 * Butonul de cumpărare al unui produs în designurile listelor (produse-design.php, shop-catalog-design.php), cu exact
 * regulile cardului din catalog (product-card.php): fără magazin pornit nimic; epuizat (în afara precomenzii) „Stoc
 * epuizat”; precomanda și produsul cu oferte BBD duc la pagina lui (acolo se alege); altfel formularul de azi spre
 * /cos/adauga/{id}.
 *
 * Așteaptă: $product, $poateCumpara; opțional $etichetaButon („Adaugă în coș”), $clasaButon.
 */
$etichetaButon = (string) ($etichetaButon ?? 'Adaugă în coș');
$clasaButon = (string) ($clasaButon ?? 'pd-btn');
if (!($poateCumpara ?? false)) {
    return;
}
$slugButon = trim((string) ($product['slug'] ?? ''));
$ePrecomandaButon = \App\Support\Precomanda::estePrecomanda($product);
$epuizatButon = (int) ($product['out_of_stock'] ?? 0) === 1 && !$ePrecomandaButon;
?>
<?php if ($epuizatButon): ?>
<span class="pd-epuizat">Stoc epuizat</span>
<?php elseif ($ePrecomandaButon): ?>
<a class="<?= htmlspecialchars($clasaButon, ENT_QUOTES) ?>" href="/produs/<?= rawurlencode($slugButon) ?>" title="Se livrează după ce marfa ajunge la noi">Precomandă</a>
<?php elseif (\App\Support\BbdOferte::cereAlegere($product)): ?>
<a class="<?= htmlspecialchars($clasaButon, ENT_QUOTES) ?>" href="/produs/<?= rawurlencode($slugButon) ?>">Alege oferta</a>
<?php else: ?>
<form method="post" action="/cos/adauga/<?= (int) ($product['id'] ?? 0) ?>" class="pd-form">
    <button type="submit" class="<?= htmlspecialchars($clasaButon, ENT_QUOTES) ?>"><?= htmlspecialchars($etichetaButon, ENT_QUOTES) ?></button>
</form>
<?php endif; ?>
