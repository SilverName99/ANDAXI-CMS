<?php
/**
 * Detaliile unei comenzi (pista L): produsele cu datele lor, totalurile, plata și adresa de facturare. Folosit de comanda primită, de
 * plata comenzii și de comanda din cont. Deasupra, fișierele de descărcat ale comenzii plătite (pista I, `descarcari.php`).
 *
 * @var \PDO $db
 * @var array<string, mixed> $comanda
 * @var list<array{nume: string, cant: int, total: float, date: list<array{0: string, 1: string}>, produs: ?int}> $liniiComanda
 */
use App\Support\MagazinWc\Comenzi;
use App\Support\MagazinWc\Pret;

$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$reducere = (float) ($comanda['discount_total'] ?? 0);
$rambursat = (float) ($comanda['wc_rambursat'] ?? 0);
// Pluginul descarcari (pista I): fișierele comenzii plătite, deasupra detaliilor, ca WooCommerce.
$fisiereDescarcari = [];
if (\App\Support\Descarcari\Descarcari::disponibil($db)) {
    try {
        $fisiereDescarcari = \App\Support\Descarcari\Permisiuni::pentruClient($db, $comanda);
    } catch (\Throwable) {
        $fisiereDescarcari = [];
    }
}
if ($fisiereDescarcari !== []) {
    $cuComanda = false;
    require __DIR__ . '/descarcari.php';
}
?>
<div class="ax-wc__card">
    <h2>Detaliile comenzii</h2>
    <table class="ax-wc__tabel">
        <thead><tr><th>Produs</th><th>Total</th></tr></thead>
        <tbody>
<?php foreach ($liniiComanda as $l): ?>
            <tr>
                <td><?= $e($l['nume']) ?><?= $l['cant'] > 1 ? ' &times; ' . $l['cant'] : '' ?>
<?php foreach ($l['date'] as [$eticheta, $valoare]): ?>
                    <br><span class="ax-wc__produs-date"><?= $e($eticheta) ?>: <?= $e($valoare) ?></span>
<?php endforeach; ?>
                </td>
                <td><?= Pret::html($db, (float) $l['total']) ?></td>
            </tr>
<?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr><th>Subtotal</th><td><?= Pret::html($db, (float) $comanda['subtotal']) ?></td></tr>
<?php if ($reducere > 0): ?>
            <tr><th>Reducere<?= (string) ($comanda['coupon_code'] ?? '') !== '' ? ' (' . $e(mb_strtoupper((string) $comanda['coupon_code'])) . ')' : '' ?></th><td>&minus;<?= Pret::html($db, $reducere) ?></td></tr>
<?php endif; ?>
<?php if ((float) ($comanda['shipping_cost'] ?? 0) > 0): ?>
            <tr><th>Livrare</th><td><?= Pret::html($db, (float) $comanda['shipping_cost']) ?></td></tr>
<?php endif; ?>
            <tr><th>Metoda de plată</th><td><?= $e(Comenzi::metoda($comanda)) ?></td></tr>
<?php if ($rambursat > 0): ?>
            <tr><th>Rambursat</th><td>&minus;<?= Pret::html($db, $rambursat) ?></td></tr>
<?php endif; ?>
            <tr><th>Total</th><td><?= Pret::html($db, (float) $comanda['total']) ?></td></tr>
        </tfoot>
    </table>
<?php if ((string) ($comanda['notes'] ?? '') !== ''): ?>
    <p style="margin:14px 0 0;"><strong>Notă:</strong> <?= nl2br($e((string) $comanda['notes'])) ?></p>
<?php endif; ?>
</div>
<div class="ax-wc__card">
    <h2>Adresa de facturare</h2>
    <address class="ax-wc__adresa">
<?php foreach (Comenzi::adresa($comanda) as $r): ?>
        <?= $e($r) ?><br>
<?php endforeach; ?>
<?php if ((string) ($comanda['billing_phone'] ?? '') !== ''): ?>
        <?= $e((string) $comanda['billing_phone']) ?><br>
<?php endif; ?>
        <?= $e((string) ($comanda['billing_email'] ?? '')) ?>
    </address>
</div>
