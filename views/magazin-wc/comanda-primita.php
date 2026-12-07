<?php
/**
 * Pagina de mulțumire după comandă (pista L; `/checkout/order-received/<n>/?key=…`), în forma paginii de mulțumire a CMS-ului: bifa,
 * mesajul, numărul, data, emailul și totalul, apoi detaliile. Întreagă doar pentru sesiunea care a plasat comanda sau pentru contul
 * ei; altfel (cheia e bună, dar adresa a ajuns în alt browser) doar numărul, data și starea, fără date personale.
 *
 * @var \PDO $db
 * @var array<string, mixed> $comanda
 * @var list<array<string, mixed>> $liniiComanda
 * @var bool $intreaga
 * @var bool $logat
 * @var string $paginaCont
 */
use App\Support\MagazinWc\Comenzi;
use App\Support\MagazinWc\Pret;

$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$platita = (string) ($comanda['payment_status'] ?? '') === 'paid';
[$stare, $clasaStare] = Comenzi::stare($comanda);
if ($platita) {
    $titlu = 'Mulțumim! Comanda ta a fost primită.';
    $mesaj = (float) $comanda['total'] > 0 ? 'Plata a fost confirmată, iar comanda ta intră în pregătire.' : 'Comanda ta e confirmată și intră în pregătire.';
} elseif (Comenzi::dePlata($comanda)) {
    $titlu = 'Comanda ta a fost primită';
    $mesaj = 'Mai e un pas: plata. Comanda se confirmă imediat ce plata e făcută.';
} else {
    $titlu = 'Comanda ta a fost primită';
    $mesaj = 'Starea comenzii: ' . $stare . '.';
}
?>
<div class="ax-wc__container ax-wc__container--ingust">
    <div class="ax-wc__card ax-wc__multumim">
        <div class="ax-wc__bifa-mare" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></div>
        <h1 class="ax-wc__titlu" style="margin-bottom:8px;"><?= $e($titlu) ?></h1>
        <p style="color:var(--ax-muted);"><?= $e($mesaj) ?></p>
        <div class="ax-wc__fapte">
            <div class="ax-wc__fapt"><span>Numărul comenzii</span><strong><?= $e((string) $comanda['order_number']) ?></strong></div>
            <div class="ax-wc__fapt"><span>Data</span><strong><?= $e(Comenzi::data((string) $comanda['created_at'])) ?></strong></div>
<?php if ($intreaga): ?>
            <div class="ax-wc__fapt"><span>Email</span><strong><?= $e((string) $comanda['billing_email']) ?></strong></div>
            <div class="ax-wc__fapt"><span>Total</span><strong><?= Pret::html($db, (float) $comanda['total']) ?></strong></div>
<?php else: ?>
            <div class="ax-wc__fapt"><span>Starea</span><strong><?= $e($stare) ?></strong></div>
<?php endif; ?>
        </div>
<?php if ($intreaga && Comenzi::dePlata($comanda)): ?>
        <p style="margin:18px 0 0;"><a class="ax-wc__buton" href="<?= $e(Comenzi::adresaPlata($db, $comanda)) ?>">Plătește comanda</a></p>
<?php endif; ?>
    </div>
<?php if ($intreaga): ?>
    <div style="margin-top:16px;">
<?php require __DIR__ . '/comanda-detalii.php'; ?>
    </div>
<?php if ($logat): ?>
    <p class="ax-wc__nota"><a href="<?= $e(Comenzi::adresaCont($db, $comanda)) ?>">Vezi comanda în contul tău</a></p>
<?php endif; ?>
<?php else: ?>
    <p class="ax-wc__nota">Detaliile comenzii le vezi în <a href="<?= $e($paginaCont) ?>">contul tău</a>, sau în emailul primit la plasarea comenzii.</p>
<?php endif; ?>
</div>
