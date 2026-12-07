<?php
/**
 * Fișierele de descărcat (pluginul `descarcari`, pista I): cardul „Descărcări” din pagina unei comenzi (comanda primită, comanda din
 * cont: `comanda-detalii.php`) și panoul „Descărcări” al contului (`/my-account/downloads/`), ca tabelul WooCommerce
 * (`order-downloads.php`): produsul, fișierul cu butonul lui, câte descărcări au rămas și până când.
 *
 * @var \PDO $db
 * @var list<array{nume: string, produs: string, link: string, ramase: ?int, expira: ?string, comanda?: string}> $fisiereDescarcari
 * @var bool $cuComanda coloana comenzii (în cont)
 */
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$cuComanda = !empty($cuComanda);
?>
<div class="ax-wc__card" data-wc-descarcari>
    <h2>Descărcări</h2>
    <table class="ax-wc__tabel">
        <thead><tr><th>Produs</th><?= $cuComanda ? '<th>Comanda</th>' : '' ?><th>Descărcări rămase</th><th>Expiră</th><th>Fișier</th></tr></thead>
        <tbody>
<?php foreach ($fisiereDescarcari as $f): ?>
            <tr>
                <td><?= $e($f['produs'] !== '' ? $f['produs'] : $f['nume']) ?></td>
<?php if ($cuComanda): ?>
                <td><?= $e((string) ($f['comanda'] ?? '')) ?></td>
<?php endif; ?>
                <td><?= $f['ramase'] === null ? 'Nelimitat' : (int) $f['ramase'] ?></td>
                <td><?= $f['expira'] === null ? 'Niciodată' : $e(date('d.m.Y', (int) strtotime($f['expira']))) ?></td>
                <td><a class="ax-wc__buton ax-wc__buton--mic" href="<?= $e($f['link']) ?>" rel="nofollow"><?= $e($f['nume']) ?></a></td>
            </tr>
<?php endforeach; ?>
        </tbody>
    </table>
</div>
