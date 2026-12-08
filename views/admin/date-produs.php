<?php
/**
 * Datele unui produs-eveniment (pluginul `date_evenimente`; DateEvenimenteController::produs): lista (schimbă ziua, orele și nota,
 * ordinea, ascunde / arată, șterge o dată fără comenzi) și o dată nouă.
 *
 * @var array<string, mixed> $produs
 * @var list<array<string, mixed>> $date fiecare cu `trecuta`, `folosiri`, `participanti`
 */
use App\Support\DateEvenimente\Date;

$pid = (int) $produs['id'];
$actiune = '/admin/products/' . $pid . '/date';
admin_componenta('antet-pagina', [
    'titlu' => 'Datele evenimentului',
    'nivel' => 1,
    'subtitlu' => (string) $produs['name'],
    'ajutor' => [
        'Fiecare dată e o zi (sau mai multe zile la rând) la care are loc evenimentul, cu orele și o notă pentru client.',
        'Un produs cu date se cumpără doar cu o dată aleasă; se pot alege doar datele care n-au trecut. Fără nicio dată, produsul se vinde ca oricare altul.',
        'O dată ascunsă nu se mai vede în calendar și nu se mai poate alege; comenzile ei rămân. Cu toate datele ascunse sau trecute, produsul nu se mai poate cumpăra. Se șterge doar o dată fără comenzi.',
    ],
    'actiuni' => '<a class="btn btn-secondary" href="/admin/products">Înapoi la produse</a> <a class="btn btn-secondary" href="/admin/products/evenimente">Toate evenimentele</a>',
]);
$campuri = static function (string $prefix, ?array $d): string {
    $v = static fn (string $k): string => adm_e((string) ($d[$k] ?? ''));
    $ora = static fn (?string $t): string => adm_e(Date::ora($t));
    return '<div class="form-grid">'
        . '<div class="field"><label for="' . $prefix . '-zi">Ziua</label><input type="date" id="' . $prefix . '-zi" name="zi" required value="' . $v('data_inceput') . '"></div>'
        . '<div class="field"><label for="' . $prefix . '-sf">Până în ziua (opțional, mai multe zile)</label><input type="date" id="' . $prefix . '-sf" name="zi_sfarsit" value="' . $v('data_sfarsit') . '"></div>'
        . '<div class="field"><label for="' . $prefix . '-oi">De la ora</label><input type="time" id="' . $prefix . '-oi" name="ora_inceput" value="' . $ora($d['ora_inceput'] ?? null) . '"></div>'
        . '<div class="field"><label for="' . $prefix . '-os">Până la ora</label><input type="time" id="' . $prefix . '-os" name="ora_sfarsit" value="' . $ora($d['ora_sfarsit'] ?? null) . '"></div>'
        . '</div>'
        . '<label class="checkbox"><input type="checkbox" name="toata_ziua" value="1"' . ((int) ($d['toata_ziua'] ?? 0) === 1 ? ' checked' : '') . '> Toată ziua (fără ore)</label>'
        . '<div class="field" style="margin-top:10px;"><label for="' . $prefix . '-nota">Nota pentru client (opțional: locul, ce aduce)</label>'
        . '<textarea id="' . $prefix . '-nota" name="nota" rows="2" maxlength="' . Date::MAX_NOTA . '">' . $v('nota') . '</textarea></div>';
};
$buton = static function (string $act, int $id, string $text, string $clasa = 'btn btn-secondary btn-sm', string $confirma = '', string $nume = '') use ($actiune): string {
    return '<form method="post" action="' . adm_e($actiune) . '" style="display:inline;"' . ($confirma !== '' ? ' onsubmit="return confirm(\'' . adm_e($confirma) . '\');"' : '') . '>'
        . \App\Support\AdminCsrf::camp() . '<input type="hidden" name="actiune" value="' . adm_e($act) . '"><input type="hidden" name="data" value="' . $id . '">'
        . '<button class="' . adm_e($clasa) . '" type="submit"' . ($nume !== '' ? ' aria-label="' . adm_e($nume) . '" title="' . adm_e($nume) . '"' : '') . '>' . adm_e($text) . '</button></form>';
};
?>
<?php ob_start(); ?>
<?php if ($date === []): ?>
    <p class="muted" style="margin:0;">Produsul nu are încă date. Adaugă una mai jos: produsul devine un eveniment, cumpărat pe date.</p>
<?php else: ?>
    <div style="overflow-x:auto;">
    <table class="table" data-date-produs>
        <thead><tr><th>Data</th><th>Participanți plătiți</th><th>Ordinea</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($date as $i => $d): $id = (int) $d['id']; ?>
            <tr data-data="<?= $id ?>">
                <td>
                    <strong><?= adm_e(Date::etichetaRo($d)) ?></strong>
                    <?php if ($d['trecuta']): ?> <span class="adm-stare">a trecut</span><?php endif; ?>
                    <?php if ((int) $d['activ'] !== 1): ?> <span class="adm-stare adm-stare--oprit">ascunsă</span><?php endif; ?>
                    <?php if ((string) ($d['nota'] ?? '') !== ''): ?><br><small class="muted"><?= adm_e(mb_strimwidth((string) $d['nota'], 0, 140, '…')) ?></small><?php endif; ?>
                    <details style="margin-top:6px;">
                        <summary>Schimbă</summary>
                        <form method="post" action="<?= adm_e($actiune) ?>" style="margin-top:8px;">
                            <?= \App\Support\AdminCsrf::camp() ?>
                            <input type="hidden" name="actiune" value="salveaza">
                            <input type="hidden" name="data" value="<?= $id ?>">
                            <?= $campuri('d' . $id, $d) ?>
                            <p style="margin:10px 0 0;"><button class="btn btn-sm" type="submit">Salvează</button></p>
                        </form>
                    </details>
                </td>
                <td><a href="/admin/products/evenimente/<?= $id ?>"><?= (int) $d['participanti'] ?></a></td>
                <td style="white-space:nowrap;">
                    <?= $i > 0 ? $buton('sus', $id, '↑', 'btn btn-secondary btn-sm', '', 'Mută mai sus') : '' ?>
                    <?= $i < count($date) - 1 ? $buton('jos', $id, '↓', 'btn btn-secondary btn-sm', '', 'Mută mai jos') : '' ?>
                </td>
                <td style="white-space:nowrap;">
                    <?= (int) $d['activ'] === 1 ? $buton('ascunde', $id, 'Ascunde') : $buton('arata', $id, 'Arată') ?>
                    <?php if ((int) $d['folosiri'] === 0): ?>
                        <?= $buton('sterge', $id, 'Șterge', 'btn btn-danger btn-sm', 'Ștergi data?') ?>
                    <?php else: ?>
                        <small class="muted" title="Data are comenzi: se poate doar ascunde.">are comenzi</small>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php endif; ?>
<?php admin_componenta('sectiune-formular', ['id' => 'date-lista', 'titlu' => 'Datele', 'continut' => (string) ob_get_clean()]); ?>

<?php ob_start(); ?>
    <form method="post" action="<?= adm_e($actiune) ?>" data-date-adauga>
        <?= \App\Support\AdminCsrf::camp() ?>
        <input type="hidden" name="actiune" value="adauga">
        <?= $campuri('nou', null) ?>
        <p style="margin:12px 0 0;"><button class="btn" type="submit">Adaugă data</button></p>
    </form>
<?php admin_componenta('sectiune-formular', ['id' => 'date-noua', 'titlu' => 'Adaugă o dată', 'continut' => (string) ob_get_clean()]); ?>
