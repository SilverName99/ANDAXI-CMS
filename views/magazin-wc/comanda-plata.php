<?php
/**
 * Plata unei comenzi (pista L; `/checkout/order-pay/<n>/?pay_for_order=true&key=…`): rezumatul comenzii și locul plății. Plata cu
 * cardul (Stripe) o pune aici pista H (`$plata`, HTML-ul ei); până atunci, un mesaj. O comandă deja plătită sau care nu mai
 * așteaptă plata duce la comanda primită (controllerul).
 *
 * @var \PDO $db
 * @var array<string, mixed> $comanda
 * @var list<array<string, mixed>> $liniiComanda
 * @var bool $intreaga detaliile comenzii (doar pentru sesiunea care a plasat-o sau pentru contul ei)
 * @var string $plata HTML-ul plății (pista H), sau gol
 * @var list<array{0: string, 1: string}> $mesaje
 */
use App\Support\MagazinWc\Pret;

$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<div class="ax-wc__container ax-wc__container--ingust">
    <h1 class="ax-wc__titlu">Plata comenzii <?= $e((string) $comanda['order_number']) ?></h1>
<?php if ($mesaje !== []): ?>
    <div class="ax-wc__mesaje" role="alert">
<?php foreach ($mesaje as [$fel, $text]): ?>
        <p class="ax-wc__mesaj ax-wc__mesaj--<?= $e($fel) ?>"><?= $e($text) ?></p>
<?php endforeach; ?>
    </div>
<?php endif; ?>
    <div class="ax-wc__card">
        <div class="ax-wc__rand ax-wc__rand--total" style="border-top:0;padding-top:0;margin:0 0 14px;"><span>De plată</span><strong><?= Pret::html($db, (float) $comanda['total']) ?></strong></div>
<?php if ($plata !== ''): ?>
        <?= $plata ?>
<?php else: ?>
        <p class="ax-wc__mesaj ax-wc__mesaj--info">Plata online nu este disponibilă momentan. Comanda ta e păstrată: revino pe această pagină mai târziu sau scrie-ne.</p>
<?php endif; ?>
    </div>
<?php if ($intreaga): ?>
    <div style="margin-top:16px;">
<?php require __DIR__ . '/comanda-detalii.php'; ?>
    </div>
<?php endif; ?>
</div>
