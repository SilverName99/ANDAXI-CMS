<?php
/**
 * Accesul unei comenzi la fișiere (pluginul `descarcari`; DescarcariController::comanda): fiecare fișier, câte descărcări au rămas,
 * până când, ultima descărcare; „Dă din nou”, „Oprește”, linkul clientului și retrimiterea emailului cu fișierele.
 *
 * @var array<string, mixed> $comanda
 * @var list<array<string, mixed>> $accese
 * @var bool $permite comanda dă acces acum (plătită sau finalizată, neanulată)
 * @var bool $areFisiere produsele comenzii au fișiere
 */
use App\Support\Descarcari\Permisiuni;

$cid = (int) $comanda['id'];
$actiune = '/admin/orders/' . $cid . '/descarcari';
$camp = \App\Support\AdminCsrf::camp();
admin_componenta('antet-pagina', [
    'titlu' => 'Descărcările comenzii ' . (string) $comanda['order_number'],
    'nivel' => 1,
    'subtitlu' => trim((string) $comanda['billing_first_name'] . ' ' . (string) $comanda['billing_last_name']) . ' · ' . (string) $comanda['billing_email'],
    'actiuni' => '<a class="btn btn-secondary" href="/admin/orders">Înapoi la comenzi</a>',
]);
?>
<?php if (!$permite): ?>
<?php admin_componenta('mesaj', ['tip' => 'avertisment', 'titlu' => 'Comanda nu dă acces acum',
    'text' => 'Fișierele se descarcă doar cât comanda e plătită (sau finalizată) și nu e anulată, rambursată ori returnată.']); ?>
<?php endif; ?>
<?php ob_start(); ?>
<?php if ($accese === []): ?>
    <p class="muted" style="margin:0 0 12px;"><?= $areFisiere ? 'Comanda nu are încă acces la fișiere.' : 'Produsele comenzii nu au fișiere de descărcat.' ?></p>
<?php else: ?>
    <div style="overflow-x:auto;">
    <table class="table" data-descarcari-accese>
        <thead><tr><th>Fișierul</th><th>Descărcări</th><th>Rămase</th><th>Până la</th><th>Ultima</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($accese as $a): ?>
            <tr data-acces="<?= (int) $a['id'] ?>">
                <td><strong><?= adm_e((string) ($a['fisier_nume'] ?? 'fișier scos de la produs')) ?></strong><br><small class="muted"><?= adm_e((string) ($a['produs_nume'] ?? '')) ?></small>
                    <?php if ($a['fisier_id'] !== null): ?><br><input type="text" readonly value="<?= adm_e((string) $a['link']) ?>" onclick="this.select()" style="width:100%;max-width:360px;font-size:12px;" aria-label="Linkul clientului"><?php endif; ?></td>
                <td><?= (int) $a['descarcari_facute'] ?></td>
                <td><?= $a['descarcari_ramase'] === null ? 'oricâte' : (int) $a['descarcari_ramase'] ?><?= Permisiuni::epuizat($a) ? '<br><span class="adm-stare adm-stare--oprit">epuizat</span>' : '' ?></td>
                <td style="white-space:nowrap;"><?= $a['acces_pana'] === null ? 'nu expiră' : adm_e(date('d.m.Y', (int) strtotime((string) $a['acces_pana']))) ?><?= Permisiuni::expirat($a) ? '<br><span class="adm-stare adm-stare--oprit">expirat</span>' : '' ?></td>
                <td style="white-space:nowrap;"><?= $a['ultima_descarcare'] === null ? '—' : adm_e(date('d.m.Y H:i', (int) strtotime((string) $a['ultima_descarcare']))) ?></td>
                <td style="white-space:nowrap;">
                    <form method="post" action="<?= adm_e($actiune) ?>" style="display:inline;"><?= $camp ?><input type="hidden" name="actiune" value="reacorda"><input type="hidden" name="acces" value="<?= (int) $a['id'] ?>"><button class="btn btn-secondary btn-sm" type="submit">Dă din nou</button></form>
                    <form method="post" action="<?= adm_e($actiune) ?>" style="display:inline;" onsubmit="return confirm('Oprești accesul clientului la acest fișier?');"><?= $camp ?><input type="hidden" name="actiune" value="opreste"><input type="hidden" name="acces" value="<?= (int) $a['id'] ?>"><button class="btn btn-danger btn-sm" type="submit">Oprește</button></form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php endif; ?>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;">
        <?php if ($permite && $areFisiere): ?>
        <form method="post" action="<?= adm_e($actiune) ?>"><?= $camp ?><input type="hidden" name="actiune" value="acorda"><button class="btn btn-secondary" type="submit">Dă accesul la fișierele lipsă</button></form>
        <?php endif; ?>
        <?php if ($permite && $accese !== []): ?>
        <form method="post" action="<?= adm_e($actiune) ?>"><?= $camp ?><input type="hidden" name="actiune" value="email"><button class="btn" type="submit">Trimite clientului emailul cu fișierele</button></form>
        <?php endif; ?>
    </div>
<?php admin_componenta('sectiune-formular', ['id' => 'descarcari-accese', 'titlu' => 'Fișierele comenzii', 'continut' => (string) ob_get_clean()]); ?>
