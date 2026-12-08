<?php
/**
 * Produse → Evenimente (pluginul `date_evenimente`; App\Http\Controllers\DateEvenimenteController::lista): datele care urmează și cele
 * trecute, cu participanții plătiți ai fiecăreia, și setările (etichetele datelor din coș și din comandă, textele listei de pe pagina
 * produsului).
 *
 * @var bool $disponibil
 * @var list<array<string, mixed>> $urmeaza
 * @var list<array<string, mixed>> $trecute
 * @var array{etichete: array<string, string>, texte: array<string, string>} $setariEv
 */
use App\Support\DateEvenimente\Date;

admin_componenta('antet-pagina', [
    'titlu' => 'Evenimente',
    'nivel' => 1,
    'subtitlu' => 'Atelierele și evenimentele pe date: cine vine la fiecare dată și setările datelor.',
    'ajutor' => [
        'Datele unui eveniment le pui la produs: Produse → butonul „Date” al produsului.',
        'Clientul alege data când cumpără; se pot alege doar datele care n-au trecut.',
        'La fiecare dată vezi participanții plătiți și îi poți descărca într-un fișier CSV.',
    ],
]);
$tabel = static function (array $lista, string $gol): void {
    if ($lista === []) {
        echo '<p class="muted" style="margin:0;">' . adm_e($gol) . '</p>';
        return;
    }
    echo '<div style="overflow-x:auto;"><table class="table" data-evenimente-lista><thead><tr><th>Data</th><th>Evenimentul</th><th>Participanți plătiți</th><th></th></tr></thead><tbody>';
    foreach ($lista as $d) {
        echo '<tr data-data="' . (int) $d['id'] . '"><td><strong>' . adm_e(Date::etichetaRo($d)) . '</strong>'
            . ((int) $d['activ'] !== 1 ? ' <span class="adm-stare adm-stare--oprit">ascunsă</span>' : '') . '</td>'
            . '<td><a href="/admin/products/' . (int) $d['product_id'] . '/date">' . adm_e((string) $d['produs_nume']) . '</a>'
            . ((int) $d['produs_activ'] !== 1 ? ' <small class="muted">(produs inactiv)</small>' : '') . '</td>'
            . '<td>' . (int) $d['participanti'] . '</td>'
            . '<td><a class="btn btn-secondary btn-sm" href="/admin/products/evenimente/' . (int) $d['id'] . '">Participanți</a></td></tr>';
    }
    echo '</tbody></table></div>';
};
?>
<?php if (!$disponibil): ?>
<?php admin_componenta('mesaj', ['tip' => 'avertisment', 'titlu' => 'Tabelul datelor lipsește',
    'text' => 'Rulează migrările (scripts/migreaza.php --aplica). Până atunci datele evenimentelor nu se pot pune.']); ?>
<?php else: ?>
<?php ob_start(); $tabel($urmeaza, 'Nicio dată nu urmează. Pune date la un produs: Produse → „Date”.'); ?>
<?php admin_componenta('sectiune-formular', ['id' => 'evenimente-urmeaza', 'titlu' => 'Urmează', 'continut' => (string) ob_get_clean()]); ?>
<?php ob_start(); $tabel($trecute, 'Nicio dată trecută.'); ?>
<?php admin_componenta('sectiune-formular', ['id' => 'evenimente-trecute', 'titlu' => 'Au trecut', 'continut' => (string) ob_get_clean()]); ?>
<?php ob_start(); ?>
    <form method="post" action="/admin/products/evenimente" data-evenimente-setari>
        <?= \App\Support\AdminCsrf::camp() ?>
        <p class="muted" style="margin:0 0 10px;">Etichetele datelor arătate în coș, în comandă și în emailuri, lângă produs.</p>
        <div class="form-grid">
            <div class="field"><label for="ev-et-data">Eticheta zilei</label><input type="text" id="ev-et-data" name="etichete[data]" maxlength="120" value="<?= adm_e($setariEv['etichete']['data']) ?>"></div>
            <div class="field"><label for="ev-et-ora">Eticheta orei</label><input type="text" id="ev-et-ora" name="etichete[ora]" maxlength="120" value="<?= adm_e($setariEv['etichete']['ora']) ?>"></div>
            <div class="field"><label for="ev-et-nota">Eticheta notei</label><input type="text" id="ev-et-nota" name="etichete[nota]" maxlength="120" value="<?= adm_e($setariEv['etichete']['nota']) ?>"></div>
        </div>
        <p class="muted" style="margin:14px 0 10px;">Lista datelor de pe pagina produsului (deasupra butonului de cumpărare).</p>
        <div class="form-grid">
            <div class="field"><label for="ev-lista">Eticheta listei</label><input type="text" id="ev-lista" name="texte[lista_eticheta]" maxlength="120" value="<?= adm_e($setariEv['texte']['lista_eticheta']) ?>"></div>
            <div class="field"><label for="ev-lista-gol">Primul rând al listei</label><input type="text" id="ev-lista-gol" name="texte[lista_gol]" maxlength="120" value="<?= adm_e($setariEv['texte']['lista_gol']) ?>"></div>
        </div>
        <p style="margin:12px 0 0;"><button class="btn" type="submit">Salvează</button></p>
    </form>
<?php admin_componenta('sectiune-formular', ['id' => 'evenimente-setari', 'titlu' => 'Setări', 'continut' => (string) ob_get_clean()]); ?>
<?php endif; ?>
