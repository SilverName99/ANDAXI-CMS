<?php
/**
 * Produse → „Sertar oferte” (pluginul sertar_oferte; App\Http\Controllers\SertarOferteController, App\Support\SertarOferte):
 * sertarul de pe marginea site-ului, pornit sau oprit, conținutul, titlul, butonul și numărul maxim de produse.
 *
 * @var array{activ: bool, mod: string, titlu: string, buton: string, max: int, inaltime_desktop: int, inaltime_telefon: int,
 *     texte: array<string, string>, culori: array<string, string>} $sertar setările sertarului (SertarOferte::setari)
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
        <div class="field">
            <label>Înălțimea sertarului deschis (% din înălțimea ecranului)</label>
            <div style="display:flex;gap:16px;flex-wrap:wrap;align-items:flex-end;">
                <label style="display:flex;flex-direction:column;gap:4px;font-weight:500;">Pe calculator
                    <input type="number" name="inaltime_desktop" min="<?= SertarOferte::INALTIME_MIN ?>" max="<?= SertarOferte::INALTIME_MAX ?>" step="1" value="<?= $sertar['inaltime_desktop'] > 0 ? (int) $sertar['inaltime_desktop'] : '' ?>" placeholder="automat" style="width:130px;"></label>
                <label style="display:flex;flex-direction:column;gap:4px;font-weight:500;">Pe telefon
                    <input type="number" name="inaltime_telefon" min="<?= SertarOferte::INALTIME_MIN ?>" max="<?= SertarOferte::INALTIME_MAX ?>" step="1" value="<?= $sertar['inaltime_telefon'] > 0 ? (int) $sertar['inaltime_telefon'] : '' ?>" placeholder="automat" style="width:130px;"></label>
            </div>
            <small class="muted">Între <?= SertarOferte::INALTIME_MIN ?> și <?= SertarOferte::INALTIME_MAX ?>. Gol: ca acum (cel mult 74% pe calculator, 68% pe telefon). Lista din sertar se derulează.</small>
        </div>
        <div class="field" style="grid-column:1/-1;">
            <label>Culorile sertarului</label>
            <div style="display:flex;gap:16px;flex-wrap:wrap;">
<?php foreach (SertarOferte::CULORI as $cheie => [$eticheta, $implicit]): ?>
<?php $culoareScrisa = (string) ($sertar['culori'][$cheie] ?? ''); ?>
                <div style="display:flex;flex-direction:column;gap:4px;min-width:200px;">
                    <label for="sertar-culoare-<?= adm_e($cheie) ?>" style="font-weight:500;"><?= adm_e($eticheta) ?></label>
                    <div style="display:flex;gap:6px;align-items:center;">
                        <input type="color" aria-label="<?= adm_e($eticheta) ?> (alege)" data-sertar-culoare="sertar-culoare-<?= adm_e($cheie) ?>" data-implicit="<?= adm_e($implicit) ?>" value="<?= adm_e($culoareScrisa !== '' ? $culoareScrisa : $implicit) ?>" style="width:48px;height:38px;padding:2px;">
                        <input type="text" id="sertar-culoare-<?= adm_e($cheie) ?>" name="culoare_<?= adm_e($cheie) ?>" maxlength="7" value="<?= adm_e($culoareScrisa) ?>" placeholder="<?= adm_e($implicit) ?>" style="max-width:110px;font-family:ui-monospace,monospace;">
                    </div>
                </div>
<?php endforeach; ?>
            </div>
            <small class="muted">Alege din pătrățel sau scrie codul (de exemplu #e11d48). Gol: culoarea de acum.</small>
        </div>
    </div>
<?php admin_componenta('sectiune-formular', ['id' => 'sertar-oferte', 'titlu' => 'Sertarul', 'continut' => (string) ob_get_clean()]); ?>
<?php ob_start(); ?>
    <p class="muted" style="margin:0 0 10px;">Textele din sertar când arată cadourile pe praguri. <code>{suma}</code> se înlocuiește cu suma (de exemplu „250 lei”). Un câmp gol folosește textul implicit.</p>
    <div class="form-grid" style="grid-template-columns:repeat(auto-fit,minmax(260px,1fr));">
<?php foreach (SertarOferte::TEXTE_CADOURI as $cheie => [$eticheta, $implicit]): ?>
        <div class="field">
            <label for="sertar-text-<?= adm_e($cheie) ?>"><?= adm_e($eticheta) ?></label>
            <input type="text" id="sertar-text-<?= adm_e($cheie) ?>" name="text_<?= adm_e($cheie) ?>" maxlength="<?= SertarOferte::MAX_TEXT ?>" value="<?= adm_e((string) ($sertar['texte'][$cheie] ?? '')) ?>" placeholder="<?= adm_e($implicit) ?>">
        </div>
<?php endforeach; ?>
    </div>
<?php admin_componenta('sectiune-formular', ['id' => 'sertar-oferte-texte', 'titlu' => 'Textele cadourilor pe praguri', 'continut' => (string) ob_get_clean()]); ?>
    <div style="display:flex;gap:10px;flex-wrap:wrap;margin:16px 0;">
        <button class="btn" type="submit">Salvează</button>
    </div>
</form>
<script>
(function () {
    // Pătrățelul de culoare și codul scris: oricare se schimbă, celălalt îl urmează; codul gol = culoarea implicită.
    document.querySelectorAll('[data-sertar-culoare]').forEach(function (alegator) {
        var text = document.getElementById(alegator.getAttribute('data-sertar-culoare'));
        if (!text) { return; }
        alegator.addEventListener('input', function () { text.value = alegator.value; });
        text.addEventListener('input', function () {
            var v = String(text.value || '').trim().toLowerCase();
            var m = /^#([0-9a-f])([0-9a-f])([0-9a-f])$/.exec(v);
            if (m) { v = '#' + m[1] + m[1] + m[2] + m[2] + m[3] + m[3]; }
            if (/^#[0-9a-f]{6}$/.test(v)) { alegator.value = v; }
            else if (v === '') { alegator.value = alegator.getAttribute('data-implicit'); }
        });
    });
})();
</script>
