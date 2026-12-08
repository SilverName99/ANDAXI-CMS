<?php
/**
 * Participanții unei date a unui eveniment (pluginul `date_evenimente`; DateEvenimenteController::participanti): comanda, numele,
 * emailul, telefonul, starea și locurile; cu „toate”, și comenzile neplătite sau anulate; exportul CSV.
 *
 * @var array<string, mixed> $data
 * @var array<string, mixed> $produs
 * @var list<array<string, mixed>> $randuri
 * @var bool $toate
 * @var int $numar participanții plătiți
 * @var bool $trecuta
 */
use App\Support\DateEvenimente\Date;
use App\Support\MagazinWc\Comenzi;

$baza = '/admin/products/evenimente/' . (int) $data['id'];
admin_componenta('antet-pagina', [
    'titlu' => 'Participanți',
    'nivel' => 1,
    'subtitlu' => (string) $produs['name'] . ' · ' . Date::etichetaRo($data) . ($trecuta ? ' (a trecut)' : ''),
    'actiuni' => '<a class="btn btn-secondary" href="/admin/products/evenimente">Toate evenimentele</a> '
        . '<a class="btn btn-secondary" href="/admin/products/' . (int) $produs['id'] . '/date">Datele produsului</a> '
        . '<a class="btn" href="' . adm_e($baza . '/export' . ($toate ? '?toate=1' : '')) . '" data-evenimente-export>Descarcă CSV</a>',
]);
?>
<?php ob_start(); ?>
    <p style="margin:0 0 12px;"><strong><?= (int) $numar ?></strong> <?= $numar === 1 ? 'participant plătit' : 'participanți plătiți' ?>.
        <?php if ($toate): ?><a href="<?= adm_e($baza) ?>">Doar comenzile plătite</a><?php else: ?><a href="<?= adm_e($baza . '?toate=1') ?>">Arată și comenzile neplătite sau anulate</a><?php endif; ?></p>
    <?php if ($randuri === []): ?>
        <p class="muted" style="margin:0;"><?= $toate ? 'Nicio comandă pentru această dată.' : 'Nicio comandă plătită pentru această dată.' ?></p>
    <?php else: ?>
    <div style="overflow-x:auto;">
    <table class="table" data-evenimente-participanti>
        <thead><tr><th>Comanda</th><th>Numele</th><th>Emailul</th><th>Telefonul</th><th>Starea</th><th>Locuri</th></tr></thead>
        <tbody>
        <?php foreach ($randuri as $r): [$stare] = Comenzi::stare($r); ?>
            <tr<?= $r['platita'] ? '' : ' class="muted"' ?>>
                <td><a href="/admin/orders?search=<?= rawurlencode((string) $r['order_number']) ?>">#<?= adm_e((string) $r['order_number']) ?></a><br><small class="muted"><?= adm_e((string) $r['created_at']) ?></small></td>
                <td><?= adm_e(trim((string) $r['billing_first_name'] . ' ' . (string) $r['billing_last_name'])) ?></td>
                <td><?= adm_e((string) $r['billing_email']) ?></td>
                <td><?= adm_e((string) $r['billing_phone']) ?></td>
                <td><?= adm_e($stare) ?><?= $r['platita'] ? '' : ' <small>(nu se numără)</small>' ?></td>
                <td><?= (int) $r['quantity'] ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
<?php admin_componenta('sectiune-formular', ['id' => 'evenimente-participanti', 'titlu' => 'Comenzile datei', 'continut' => (string) ob_get_clean()]); ?>
