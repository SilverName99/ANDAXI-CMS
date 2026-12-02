<?php
/**
 * Produse → „Cutii de promoție” (CutiiPromoAdminController): cutiile grilei magazinului în designul `mixt`
 * ({{shop_catalog|design=mixt}}). Toate într-un singur formular: fiecare cutie pe un rând, plus un rând gol pentru una nouă.
 *
 * @var list<array<string, mixed>> $cutii
 * @var string $culoareTema
 * @var string $csrf
 */
$cutii = is_array($cutii ?? null) ? $cutii : [];
$culoareTema = (string) ($culoareTema ?? '#2f8d5b');
$randuri = $cutii;
if (count($randuri) < \App\Support\DesignuriProduse::CUTII_MAXIM) {
    $randuri[] = ['text' => '', 'subtext' => '', 'link' => '', 'culoare' => '', 'imagine' => '', 'pozitie' => count($cutii) === 0 ? 4 : 8,
        'latime' => 1, 'activa' => true, 'noua' => true];
}

admin_componenta('antet-pagina', [
    'titlu' => 'Cutii de promoție',
    'nivel' => 1,
    'id' => 'cutii-promo-antet',
    'subtitlu' => count($cutii) === 0 ? 'Nicio cutie încă: grila magazinului arată doar produse.'
        : (count($cutii) === 1 ? 'O cutie' : count($cutii) . ' cutii') . ' printre produsele magazinului, în designul „Grilă cu reclame”.',
    'ajutor' => [
        'Cutiile apar doar când pagina magazinului folosește codul {{shop_catalog|design=mixt}} (Conținut → Pagini → Magazin).',
        'Poziția spune după al câtelea produs apare cutia (0 = înaintea primului). O cutie cu poziția mai mare decât numărul produselor din listă nu apare.',
        'Fără culoare aleasă, cutia are culoarea site-ului. Cu o poză, textul stă peste ea, pe o umbră.',
    ],
]);
?>
<form method="post" action="/admin/products/cutii-promo" class="cutii-promo" id="cutii-promo-form">
    <input type="hidden" name="<?= adm_e(\App\Support\AdminCsrf::CAMP) ?>" value="<?= adm_e((string) ($csrf ?? '')) ?>">
<?php foreach ($randuri as $i => $c): $noua = !empty($c['noua']); $id = 'cutie-' . $i; ?>
    <fieldset class="adm-sectiune cutii-promo__rand" style="padding:14px 16px;margin:0 0 12px;">
        <legend style="font-weight:700;padding:0 6px;"><?= $noua ? 'Cutie nouă' : 'Cutia ' . ($i + 1) ?></legend>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px 14px;">
            <div class="field">
                <label for="<?= $id ?>-text">Text<?= $noua ? ' (gol = nu se adaugă)' : '' ?></label>
                <input id="<?= $id ?>-text" type="text" name="cutii[<?= $i ?>][text]" maxlength="80" value="<?= adm_e((string) $c['text']) ?>" placeholder="Ex: Pachete de iarnă">
            </div>
            <div class="field">
                <label for="<?= $id ?>-subtext">Subtext</label>
                <input id="<?= $id ?>-subtext" type="text" name="cutii[<?= $i ?>][subtext]" maxlength="160" value="<?= adm_e((string) $c['subtext']) ?>" placeholder="Ex: până la -25%">
            </div>
            <div class="field">
                <label for="<?= $id ?>-link">Link (opțional)</label>
                <input id="<?= $id ?>-link" type="text" name="cutii[<?= $i ?>][link]" value="<?= adm_e((string) $c['link']) ?>" placeholder="/categorie/pachete sau https://…">
            </div>
            <div class="field">
                <label for="<?= $id ?>-imagine">Poză (opțional)</label>
                <input id="<?= $id ?>-imagine" type="text" name="cutii[<?= $i ?>][imagine]" value="<?= adm_e((string) $c['imagine']) ?>" placeholder="/uploads/gallery/promo.jpg">
            </div>
            <div class="field">
                <label for="<?= $id ?>-culoare">Culoare</label>
                <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                    <input id="<?= $id ?>-culoare" type="color" name="cutii[<?= $i ?>][culoare]" value="<?= adm_e((string) ($c['culoare'] !== '' ? (strlen((string) $c['culoare']) === 4 ? '#' . str_repeat($c['culoare'][1], 2) . str_repeat($c['culoare'][2], 2) . str_repeat($c['culoare'][3], 2) : $c['culoare']) : $culoareTema)) ?>" style="width:56px;height:38px;padding:2px;">
                    <label style="display:flex;gap:6px;align-items:center;font-weight:400;">
                        <input type="checkbox" name="cutii[<?= $i ?>][culoare_tema]" value="1"<?= (string) $c['culoare'] === '' ? ' checked' : '' ?>> culoarea site-ului
                    </label>
                </div>
            </div>
            <div class="field">
                <label for="<?= $id ?>-pozitie">După al câtelea produs</label>
                <input id="<?= $id ?>-pozitie" type="number" min="0" max="500" name="cutii[<?= $i ?>][pozitie]" value="<?= (int) $c['pozitie'] ?>">
            </div>
            <div class="field">
                <label for="<?= $id ?>-latime">Lățime</label>
                <select id="<?= $id ?>-latime" name="cutii[<?= $i ?>][latime]">
                    <option value="1"<?= (int) $c['latime'] !== 2 ? ' selected' : '' ?>>O coloană (cât un produs)</option>
                    <option value="2"<?= (int) $c['latime'] === 2 ? ' selected' : '' ?>>Două coloane</option>
                </select>
            </div>
            <div class="field" style="display:flex;gap:16px;align-items:flex-end;flex-wrap:wrap;">
                <label style="display:flex;gap:6px;align-items:center;"><input type="checkbox" name="cutii[<?= $i ?>][activa]" value="1"<?= !empty($c['activa']) ? ' checked' : '' ?>> Afișată</label>
<?php if (!$noua): ?>
                <label style="display:flex;gap:6px;align-items:center;color:var(--ax-eroare, #b91c1c);"><input type="checkbox" name="cutii[<?= $i ?>][sterge]" value="1"> Șterge</label>
<?php endif; ?>
            </div>
        </div>
    </fieldset>
<?php endforeach; ?>
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
        <button class="btn" type="submit">Salvează cutiile</button>
        <span style="color:var(--ax-text-3);">Cel mult <?= \App\Support\DesignuriProduse::CUTII_MAXIM ?> cutii; după salvare apare un rând gol pentru încă una.</span>
    </div>
</form>
