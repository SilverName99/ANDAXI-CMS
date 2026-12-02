<?php
/**
 * Produse → „Sertar oferte” (pluginul sertar_oferte; App\Http\Controllers\SertarOferteController, App\Support\SertarOferte):
 * sertarul de pe marginea site-ului, pornit sau oprit, conținutul, titlul, butonul și numărul maxim de produse.
 *
 * @var array{activ: bool, mod: string, titlu: string, buton: string, max: int} $sertar setările sertarului (SertarOferte::setari)
 * @var bool $cadouriDisponibile
 * @var bool $cuBbd
 * @var int $oferteAcum
 */
use App\Support\SertarOferte;

$sertar = is_array($sertar ?? null) ? $sertar : SertarOferte::setari([]);
$cadouriDisponibile = (bool) ($cadouriDisponibile ?? false);
admin_componenta('antet-pagina', [
    'titlu' => 'Sertar oferte',
    'nivel' => 1,
    'subtitlu' => 'Panoul de pe marginea din stânga a site-ului, care se deschide cu un buton.',
    'ajutor' => [
        '„Oferte”: produsele cu preț redus (prețul vechi tăiat)' . (!empty($cuBbd) ? ' și loturile BBD' : '') . '.',
        '„Cadouri pe praguri”: cadourile active, pe praguri, cu cât mai are clientul de adăugat; doar cu pluginul Cadouri în Checkout.',
        'Un câmp de text lăsat gol folosește textul implicit al conținutului ales.',
        'Paginile campaniilor fără antet și subsol nu arată sertarul.',
    ],
]);
?>
<?php if (!SertarOferte::activ()): ?>
<?php // „Se oprește”: setările de aici nu se mai aplică; pe site e sertarul de până acum (oferte_bbd, cu bifa din Setări magazin). ?>
<?php admin_componenta('mesaj', ['tip' => 'avertisment', 'id' => 'sertar-oferte-se-opreste', 'titlu' => 'Pluginul se oprește',
    'text' => 'Setările de aici nu se mai aplică: pe site e sertarul de până acum (cu „Oferte BBD”), pornit sau oprit din Setări magazin.']); ?>
<?php elseif ($sertar['mod'] === 'cadouri' && !$cadouriDisponibile): ?>
<?php admin_componenta('mesaj', ['tip' => 'avertisment', 'titlu' => 'Sertarul nu apare pe site',
    'text' => 'E ales „Cadouri pe praguri”, dar pluginul Cadouri în Checkout nu e pornit. Alege „Oferte” sau pornește pluginul.']); ?>
<?php endif; ?>
<form method="post" action="/admin/products/sertar-oferte" data-sertar-oferte-formular>
    <?= \App\Support\AdminCsrf::camp() ?>
<?php ob_start(); ?>
    <div class="form-grid" style="grid-template-columns:minmax(0,1fr);">
        <div class="field">
            <label style="display:flex;gap:8px;align-items:flex-start;font-weight:500;"><input type="checkbox" name="activ" value="1"<?= $sertar['activ'] ? ' checked' : '' ?> style="margin-top:3px;">
                <span>Afișează sertarul pe site</span></label>
        </div>
        <fieldset class="field" style="border:0;margin:0;padding:0;">
            <legend style="font-weight:600;margin-bottom:6px;">Conținutul sertarului</legend>
            <label style="display:flex;gap:8px;align-items:flex-start;font-weight:500;margin-bottom:6px;"><input type="radio" name="mod" value="oferte"<?= $sertar['mod'] === 'oferte' ? ' checked' : '' ?> style="margin-top:3px;">
                <span>Oferte <small class="muted">— produsele cu preț redus<?= !empty($cuBbd) ? ' și loturile BBD' : '' ?> (acum: <?= (int) ($oferteAcum ?? 0) ?>)</small></span></label>
            <label style="display:flex;gap:8px;align-items:flex-start;font-weight:500;"><input type="radio" name="mod" value="cadouri"<?= $sertar['mod'] === 'cadouri' ? ' checked' : '' ?><?= $cadouriDisponibile ? '' : ' disabled' ?> style="margin-top:3px;">
                <span>Cadouri pe praguri <small class="muted">— <?= $cadouriDisponibile
                    ? 'cadourile din Marketing → Cadouri, pe praguri, cu cât mai are clientul de adăugat și linkul spre coș'
                    : 'doar cu pluginul Cadouri în Checkout pornit' ?></small></span></label>
        </fieldset>
        <div class="field">
            <label for="sertar-titlu">Titlul din sertar</label>
            <input type="text" id="sertar-titlu" name="titlu" maxlength="<?= SertarOferte::MAX_TITLU ?>" value="<?= adm_e($sertar['titlu']) ?>" placeholder="<?= adm_e(SertarOferte::TITLU_IMPLICIT[$sertar['mod']]) ?>">
            <small class="muted">Gol: „<?= adm_e(SertarOferte::TITLU_IMPLICIT['oferte']) ?>” (Oferte) sau „<?= adm_e(SertarOferte::TITLU_IMPLICIT['cadouri']) ?>” (Cadouri).</small>
        </div>
        <div class="field">
            <label for="sertar-buton">Textul butonului de pe margine</label>
            <input type="text" id="sertar-buton" name="buton" maxlength="<?= SertarOferte::MAX_BUTON ?>" value="<?= adm_e($sertar['buton']) ?>" placeholder="<?= adm_e(SertarOferte::BUTON_IMPLICIT[$sertar['mod']]) ?>">
            <small class="muted">Scurt (cel mult <?= SertarOferte::MAX_BUTON ?> de caractere). Gol: „<?= adm_e(SertarOferte::BUTON_IMPLICIT['oferte']) ?>” sau „<?= adm_e(SertarOferte::BUTON_IMPLICIT['cadouri']) ?>”.</small>
        </div>
        <div class="field">
            <label for="sertar-max">Câte produse (sau cadouri) cel mult</label>
            <input type="number" id="sertar-max" name="max" min="1" max="<?= SertarOferte::MAX_PRODUSE ?>" step="1" value="<?= (int) $sertar['max'] ?>" style="max-width:120px;">
        </div>
    </div>
<?php admin_componenta('sectiune-formular', ['id' => 'sertar-oferte', 'titlu' => 'Sertarul', 'continut' => (string) ob_get_clean()]); ?>
    <div style="display:flex;gap:10px;flex-wrap:wrap;margin:16px 0;">
        <button class="btn" type="submit">Salvează</button>
    </div>
</form>
