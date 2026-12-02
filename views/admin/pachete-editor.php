<?php
/**
 * Editorul unui pachet (Produse → „Pachete produse”; PacheteProduseAdminController::nou și ::editor), independent de șablonul
 * paginii. Un pachet e un produs: formularul pleacă pe rutele produsului (`POST /admin/products`, `POST /admin/products/{id}/update`),
 * cu câmpurile pachetului la vedere și restul câmpurilor produsului ascunse, cu valoarea din bază (altfel salvarea le-ar goli).
 * Comportamentul (conținutul, perioadele prețului redus, pozele, bifa stocului, slug-ul): public/assets/js/admin/pachete.js.
 *
 * @var bool $nou
 * @var array<string, mixed> $produs rândul din `products` (sau valorile unui pachet nou)
 * @var array<string, mixed> $stoc   același rând, cu stocul pus (ERP sau produsele componente)
 * @var array<string, string> $seoPachet
 * @var array<int, string> $campuriSuplimentare
 * @var list<int> $categoriiInPlus
 * @var list<array<string, mixed>> $categorii
 * @var list<array<string, mixed>> $sabloane
 * @var list<array<string, mixed>> $galerie
 * @var list<array<string, mixed>> $candidate
 * @var list<array{id:int, qty:string, desc:string}> $continut
 * @var bool $esteDejaPachet
 * @var string $csrf
 * @var string $numeMagazinSeo
 */
$nou = (bool) ($nou ?? true);
$produs = is_array($produs ?? null) ? $produs : [];
$stoc = is_array($stoc ?? null) ? $stoc : $produs;
$seo = is_array($seoPachet ?? null) ? $seoPachet : [];
$id = (int) ($produs['id'] ?? 0);
$v = static fn (string $cheie): string => (string) ($produs[$cheie] ?? '');
$bifat = static fn (string $cheie): bool => (int) ($produs[$cheie] ?? 0) === 1;
$areMagazin = \App\Support\Plugins::vizibil('magazin');
$areErp = \App\Support\Plugins::vizibil('erp');
$stocDinErp = (int) ($stoc['stock_from_erp'] ?? 0) === 1 && (int) ($stoc['stock_from_components'] ?? 0) !== 1;
$stocDinComponente = $bifat('bundle_stock_from_components');
$cotaTva = (float) ($produs['vat_percent'] ?? 19);
$imagine = trim($v('image_url'));
$galerieProdus = json_decode($v('gallery_images_json') ?: '[]', true);
$galerieProdus = is_array($galerieProdus) ? array_values(array_filter(array_map(static fn ($u): string => trim((string) $u), $galerieProdus))) : [];
$etichete = json_decode($v('tags_json') ?: '[]', true);
$etichete = is_array($etichete) ? implode(', ', array_map('strval', $etichete)) : '';
$cuprins = ['pachet-baza' => 'Informații de bază', 'pachet-continut' => 'Conținutul pachetului', 'pachet-pret' => 'Preț și TVA',
    'pachet-stoc' => 'Stoc și SKU', 'pachet-imagini' => 'Imagini', 'pachet-descriere' => 'Descriere', 'pachet-seo' => 'SEO'];
$adminScurtaturiPagina = [['Ctrl + S', 'Salvează pachetul'], ['/', 'Caută un produs de pus în pachet']];
$titlu = $nou ? 'Pachet nou' : 'Pachet: ' . $v('name');
$actiuni = '<a class="btn btn-secondary" href="/admin/products/pachete">Înapoi la pachete</a>';
if (!$nou && trim($v('slug')) !== '') {
    $actiuni .= '<a class="btn btn-secondary" href="/produs/' . adm_e(rawurlencode($v('slug'))) . '" target="_blank" rel="noopener">Vezi pe site</a>';
}
$actiuni .= '<button class="btn" type="submit" form="pachet-form" aria-keyshortcuts="Control+S">Salvează pachetul</button>';
admin_componenta('antet-pagina', [
    'titlu' => $titlu,
    'nivel' => 1,
    'id' => 'pachet-antet',
    'subtitlu' => $nou ? 'Alege produsele din pachet, apoi prețul, stocul și pozele lui.'
        : ($esteDejaPachet ? 'Un pachet e un produs: prețul, stocul și SKU-ul sunt ale lui.' : 'Produsul devine pachet când îi pui conținutul.'),
    'actiuni' => $actiuni,
    'ajutor' => [
        'Conținutul: produsele magazinului (și cele ascunse din catalog), fiecare o dată, cel mult ' . \App\Support\PacheteProduse::MAX_ELEMENTE
            . ', cu cantitatea și, opțional, o descriere proprie. Pe pagina pachetului apar automat, dacă șablonul ei nu le așază singur.',
        'La salvare pachetul trece prin aceeași salvare ca orice produs: coșul, cupoanele, punctele, comenzile' . ($areErp ? ' și ERP-ul' : '')
            . ' îl tratează la fel.',
        'Câmpurile produsului care nu sunt aici (marca, etichetele, insignele, produsele similare, câmpurile suplimentare…) rămân cum erau.',
    ],
]);
?>
<form method="post" action="<?= $nou ? '/admin/products' : '/admin/products/' . $id . '/update' ?>" id="pachet-form" class="product-editor-form" data-pachet-editor="1" data-nou="<?= $nou ? '1' : '0' ?>">
    <input type="hidden" name="pachet_editor" value="1">
    <div class="adm-produs" style="padding-left:0;padding-right:0;">
        <nav class="adm-produs__cuprins" aria-label="Părțile pachetului">
            <ul>
                <?php foreach ($cuprins as $ancora => $eticheta): ?>
                    <li><a href="#<?= $ancora ?>"><?= adm_e($eticheta) ?></a></li>
                <?php endforeach; ?>
            </ul>
        </nav>
        <div class="adm-produs__sectiuni">
<?php ob_start(); ?>
            <div class="product-editor-grid">
                <div class="field">
                    <label for="p_name">Nume pachet *</label>
                    <input type="text" name="name" id="p_name" value="<?= adm_e($v('name')) ?>" required maxlength="255">
                </div>
                <div class="field">
                    <label for="p_slug">Slug (adresa) *</label>
                    <input type="text" name="slug" id="p_slug" value="<?= adm_e($v('slug')) ?>" required data-slug-automat="<?= $nou ? '1' : '0' ?>">
                    <small class="muted">Pagina pachetului: /produs/&lt;slug&gt;.</small>
                </div>
                <div class="field">
                    <label for="p_category_id">Categorie</label>
                    <select name="category_id" id="p_category_id">
                        <option value="">Fără categorie</option>
                        <?php foreach (($categorii ?? []) as $categorie): ?>
                            <option value="<?= (int) $categorie['id'] ?>"<?= (int) ($produs['category_id'] ?? 0) === (int) $categorie['id'] ? ' selected' : '' ?>><?= adm_e((string) $categorie['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="p_product_template_id">Șablonul paginii</label>
                    <select name="product_template_id" id="p_product_template_id">
                        <option value="">Template implicit</option>
                        <?php foreach (($sabloane ?? []) as $sablon): ?>
                            <?php $cuSloturi = \App\Support\PacheteProduse::sablonCuSloturi($sablon); ?>
                            <option value="<?= (int) $sablon['id'] ?>"<?= (int) ($produs['product_template_id'] ?? 0) === (int) $sablon['id'] ? ' selected' : '' ?>>
                                <?= adm_e((string) $sablon['name'] . ' (' . (string) $sablon['slug'] . ')' . ($cuSloturi ? ' · pentru pachete' : '')
                                    . ((int) ($sablon['is_active'] ?? 1) !== 1 ? ' · inactiv' : '')) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <small class="muted">Un șablon „pentru pachete” așază singur produsele pachetului; cu oricare altul, pagina arată „Ce conține pachetul”.</small>
                </div>
                <div class="field full">
                    <label>Stare</label>
                    <div class="product-status-flags">
                        <label><input type="checkbox" name="is_active" id="p_is_active"<?= $bifat('is_active') ? ' checked' : '' ?>> Activ (se vede pe site și se poate cumpăra)</label>
                        <input type="hidden" name="catalog_campuri_trimise" value="1">
                        <label><input type="checkbox" name="hidden_in_catalog" id="p_hidden_in_catalog" value="1"<?= $bifat('hidden_in_catalog') ? ' checked' : '' ?>> Ascuns din lista magazinului (are pagina lui și se poate cumpăra)</label>
                    </div>
                </div>
            </div>
<?php admin_componenta('sectiune-formular', ['id' => 'pachet-baza', 'titlu' => 'Informații de bază', 'descriere' => 'Numele, adresa, categoria, șablonul paginii și starea.', 'continut' => (string) ob_get_clean()]); ?>
<?php ob_start(); ?>
            <input type="hidden" name="bundle_items_json" id="p_bundle_items_json" value="<?= adm_e((string) json_encode($continut ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">
            <div class="pachet-cauta">
                <label class="adm-ascuns" for="pachet-cauta">Caută un produs de pus în pachet</label>
                <input type="search" id="pachet-cauta" placeholder="Caută un produs după nume sau SKU (și cele ascunse din catalog)…" autocomplete="off" data-adm-tasta="/" aria-keyshortcuts="/" aria-controls="pachet-rezultate">
                <ul class="pachet-rezultate" id="pachet-rezultate" role="listbox" aria-label="Produse găsite" hidden></ul>
            </div>
            <ol class="pachet-lista" id="pachet-lista" aria-label="Produsele din pachet"></ol>
            <p class="muted" id="pachet-gol" style="margin:8px 0 0;">Niciun produs în pachet încă. Caută-l mai sus și alege-l.</p>
            <p class="muted" id="pachet-maxim" style="margin:8px 0 0;" hidden>Pachetul are deja <?= \App\Support\PacheteProduse::MAX_ELEMENTE ?> produse, cât încap.</p>
<?php admin_componenta('sectiune-formular', ['id' => 'pachet-continut', 'titlu' => 'Conținutul pachetului', 'descriere' => 'Produsele din pachet, în ordinea de pe pagina lui: cantitatea și, opțional, o descriere proprie (gol = descrierea scurtă a produsului).', 'continut' => (string) ob_get_clean()]); ?>
<?php ob_start(); ?>
            <div class="product-editor-grid">
                <div class="field">
                    <label for="p_price">Preț (RON) *</label>
                    <input type="number" step="0.01" min="0" name="price" id="p_price" value="<?= adm_e($v('price')) ?>" required>
                </div>
                <div class="field">
                    <label for="p_sale_price">Preț redus (RON)</label>
                    <input type="number" step="0.01" min="0" name="sale_price" id="p_sale_price" value="<?= adm_e($v('sale_price')) ?>">
                </div>
                <div class="field">
                    <label for="p_vat_percent">TVA (%)</label>
                    <input type="number" min="0" max="100" step="0.01" name="vat_percent" id="p_vat_percent" value="<?= adm_e(number_format($cotaTva, 2, '.', '')) ?>">
                </div>
                <div class="field">
                    <label for="p_vat_included">TVA în preț</label>
                    <select name="vat_included" id="p_vat_included">
                        <option value="1"<?= (int) ($produs['vat_included'] ?? 1) !== 0 ? ' selected' : '' ?>>Da (inclus în preț)</option>
                        <option value="0"<?= (int) ($produs['vat_included'] ?? 1) === 0 ? ' selected' : '' ?>>Nu (se adaugă peste preț)</option>
                    </select>
                </div>
                <div class="field full">
                    <label>Perioadele prețului redus</label>
                    <input type="hidden" name="sale_price_periods_json" id="p_sale_price_periods_json" value="<?= adm_e($v('sale_price_periods_json') ?: '[]') ?>">
                    <div id="pachet-perioade" class="pachet-perioade"></div>
                    <button class="btn btn-secondary" type="button" id="pachet-perioada-adauga" style="margin-top:8px;">+ Adaugă perioadă</button>
                    <small class="muted">În fiecare perioadă pachetul are prețul ei (de exemplu 12.06–20.06, apoi 05.09–22.10). În afara lor: prețul redus de mai sus, dacă e scris.</small>
                </div>
            </div>
<?php admin_componenta('sectiune-formular', ['id' => 'pachet-pret', 'titlu' => 'Preț și TVA', 'descriere' => 'Prețul pachetului, prețul redus și perioadele lui, cota de TVA.', 'continut' => (string) ob_get_clean()]); ?>
<?php ob_start(); ?>
            <div class="product-editor-grid">
                <div class="field">
                    <label for="p_sku">SKU</label>
                    <input type="text" name="sku" id="p_sku" value="<?= adm_e($v('sku')) ?>" maxlength="190">
                    <small class="muted"><?= $areErp ? 'Codul pachetului în ERP, ca la orice produs: după el se leagă stocul și factura.' : 'Codul pachetului.' ?></small>
                </div>
                <div class="field">
                    <label for="p_stock">Stoc</label>
                    <input type="number" name="stock" id="p_stock" value="<?= adm_e((string) (int) ($stocDinErp ? ($stoc['stock'] ?? 0) : ($produs['stock'] ?? 0))) ?>"<?= $stocDinErp ? ' readonly title="Stoc din ERP — se modifică în ERP, nu aici."' : '' ?> data-stoc-propriu="<?= (int) ($produs['stock'] ?? 0) ?>">
                    <?php if ($stocDinErp): ?>
                        <small class="muted" style="color:#0f766e;">Stocul vine din ERP (după SKU) și nu se editează aici.</small>
                    <?php endif; ?>
                    <small class="muted" id="pachet-stoc-componente" <?= $stocDinComponente ? '' : 'hidden' ?>>
                        Acum: <strong><?= (int) ($stocDinComponente && !$nou ? ($stoc['stock'] ?? 0) : 0) ?></strong> pachete din stocul produselor lor (se socotește la salvare).
                    </small>
                </div>
                <div class="field">
                    <label for="p_weight_grams">Greutate (g)</label>
                    <input type="number" min="0" name="weight_grams" id="p_weight_grams" value="<?= adm_e($v('weight_grams')) ?>">
                </div>
                <div class="field full">
                    <label>Disponibilitate</label>
                    <div class="product-status-flags">
                        <input type="hidden" name="bundle_stock_trimis" value="1">
                        <label><input type="checkbox" name="bundle_stock_from_components" id="p_bundle_stock_from_components" value="1"<?= $stocDinComponente ? ' checked' : '' ?>> Stoc din produsele componente</label>
                        <label><input type="checkbox" name="out_of_stock" id="p_out_of_stock" value="1"<?= $bifat('out_of_stock') ? ' checked' : '' ?>> Fără stoc</label>
                    </div>
                    <p class="field-hint" style="margin-top:6px;">
                        Fără bifă, stocul e al pachetului<?= $areErp ? ' (sau cel din ERP, după SKU-ul lui)' : '' ?>, ca la orice produs.
                        Cu bifa, pachetul are cât se poate face din stocul fiecărui produs din el<?= $areErp ? ' (cel din ERP, dacă produsul e legat prin SKU, altfel cel de pe site)' : '' ?>
                        și e disponibil doar dacă fiecare produs are destul; la comandă<?= $areErp ? ', în ERP,' : '' ?> ies din stoc produsele lui, nu pachetul.
                    </p>
                </div>
            </div>
<?php admin_componenta('sectiune-formular', ['id' => 'pachet-stoc', 'titlu' => 'Stoc și SKU', 'descriere' => 'Codul pachetului, stocul, greutatea pentru curier.', 'continut' => (string) ob_get_clean()]); ?>
<?php ob_start(); ?>
            <div class="product-editor-grid product-editor-grid--single">
                <div class="field full">
                    <label>Imaginea pachetului</label>
                    <input type="hidden" name="image_url" id="p_image_url" value="<?= adm_e($imagine) ?>">
                    <div class="product-image-picker-inline">
                        <img id="p_image_preview" src="<?= adm_e($imagine !== '' ? $imagine : '/assets/img/product-placeholder.svg') ?>" alt="Imaginea pachetului" onerror="this.onerror=null;this.src='/assets/img/product-placeholder.svg';">
                        <div>
                            <button class="btn btn-secondary" type="button" data-pachet-poza="principala">Selectează imagine</button>
                            <p id="p_image_label" class="muted" style="margin:8px 0 0;font-size:12px;"><?= adm_e($imagine !== '' ? $imagine : 'Nicio imagine aleasă.') ?></p>
                        </div>
                    </div>
                </div>
                <div class="field full">
                    <label>Imagini secundare (carusel)</label>
                    <input type="hidden" name="gallery_images_json" id="p_gallery_images_json" value="<?= adm_e((string) json_encode($galerieProdus, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">
                    <button class="btn btn-secondary" type="button" data-pachet-poza="galerie">+ Adaugă imagine secundară</button>
                    <div id="pachet-galerie" class="product-gallery-selected"></div>
                </div>
            </div>
<?php admin_componenta('sectiune-formular', ['id' => 'pachet-imagini', 'titlu' => 'Imagini', 'descriere' => 'Imaginea principală și galeria pachetului.', 'continut' => (string) ob_get_clean()]); ?>
<?php ob_start(); ?>
            <div class="product-editor-grid">
                <div class="field full">
                    <label for="p_short_description">Descriere scurtă</label>
                    <textarea name="short_description" id="p_short_description" rows="3"><?= adm_e($v('short_description')) ?></textarea>
                </div>
                <div class="field full">
                    <label for="p_description">Descriere</label>
                    <textarea name="description" id="p_description" rows="6"><?= adm_e($v('description')) ?></textarea>
                </div>
            </div>
<?php admin_componenta('sectiune-formular', ['id' => 'pachet-descriere', 'titlu' => 'Descriere', 'descriere' => 'Textele de pe pagina pachetului.', 'continut' => (string) ob_get_clean()]); ?>
<?php ob_start(); ?>
            <div class="product-editor-grid product-editor-grid--single">
                <div class="field full">
<?php
admin_componenta('panou-seo', [
    'tip' => 'product', 'ref' => $nou ? '' : (string) $id, 'id' => 'pachet-seo-panou',
    'campuri' => ['titlu', 'descriere'],
    'valori' => $seo,
    'iduri' => ['titlu' => 'p_seo_title', 'descriere' => 'p_seo_description'],
    'prefix_adresa' => '/produs/', 'sursa_slug' => '#p_slug', 'sursa_titlu' => '#p_name', 'sursa_descriere' => '#p_short_description',
    'nume_magazin' => (string) ($numeMagazinSeo ?? ''),
    'nota' => 'Gol = numele și descrierea scurtă a pachetului.',
]);
?>
                </div>
            </div>
<?php admin_componenta('sectiune-formular', ['id' => 'pachet-seo', 'titlu' => 'SEO', 'descriere' => 'Cum apare pachetul în Google.', 'continut' => (string) ob_get_clean()]); ?>
        </div>
    </div>
<?php
// Câmpurile produsului pe care editorul pachetelor nu le arată, cu valoarea din bază: salvarea produsului le scrie mereu, deci
// fără ele s-ar goli. Cele pe care salvarea le scrie doar când vin în formular (EAN, poziția în liste, transportul gratuit,
// avertismentul la coș) lipsesc și rămân neatinse.
$ascunse = [
    'brand' => $v('brand'),
    'tags' => $etichete,
    'product_highlights' => $v('product_highlights'),
    'discount_badge_mode' => $v('discount_badge_mode') === 'value' ? 'value' : 'percent',
    'similar_products_json' => $v('similar_products_json') !== '' ? $v('similar_products_json') : '[]',
    'bbd_entries_json' => $v('bbd_entries_json') !== '' ? $v('bbd_entries_json') : '[]',
    'seo_canonical_url' => (string) ($seo['canonical_url'] ?? ''),
    'seo_image_url' => (string) ($seo['image_url'] ?? ''),
];
if ($areMagazin) {
    $ascunse['post_cart_note_text'] = $v('post_cart_note_text');
}
if (\App\Support\Plugins::vizibil('precomenzi')) {
    $ascunse['preorder_max_per_order'] = $v('preorder_max_per_order');
    $ascunse['preorder_max_total'] = $v('preorder_max_total');
}
$bife = ['badge_popular', 'badge_best_seller', 'badge_seasonal', 'bbd_enabled'];
if ($areMagazin) {
    $bife[] = 'post_cart_note_enabled';
}
if (\App\Support\Plugins::vizibil('precomenzi')) {
    $bife[] = 'preorder_enabled';
}
?>
    <div hidden data-pachet-campuri-pastrate="1">
<?php foreach ($ascunse as $nume => $valoare): ?>
        <input type="hidden" name="<?= adm_e($nume) ?>" value="<?= adm_e($valoare) ?>">
<?php endforeach; ?>
<?php foreach ($bife as $nume): ?>
<?php if ($bifat($nume)): ?>
        <input type="hidden" name="<?= adm_e($nume) ?>" value="1">
<?php endif; ?>
<?php endforeach; ?>
<?php foreach (($categoriiInPlus ?? []) as $idCategorie): ?>
        <input type="hidden" name="extra_category_ids[]" value="<?= (int) $idCategorie ?>">
<?php endforeach; ?>
<?php foreach (($campuriSuplimentare ?? []) as $idCamp => $valoareCamp): ?>
        <input type="hidden" name="extra_fields[<?= (int) $idCamp ?>]" value="<?= adm_e($valoareCamp) ?>">
<?php endforeach; ?>
    </div>
</form>

<div class="modal-overlay" id="pachet-poze" role="dialog" aria-modal="true" aria-labelledby="pachet-poze-titlu">
    <div class="modal-card" style="max-width:900px;">
        <div class="modal-head">
            <h3 id="pachet-poze-titlu">Selectează imagine din Galerie</h3>
            <button type="button" class="icon-btn" data-pachet-poze-inchide aria-label="Închide">✕</button>
        </div>
        <div class="field" style="margin-bottom:10px;">
            <label class="adm-ascuns" for="pachet-poze-cauta">Caută imagine</label>
            <input type="search" id="pachet-poze-cauta" placeholder="Caută imagine după titlu…">
        </div>
        <div class="field" style="margin-bottom:10px;">
            <label for="pachet-poze-incarca">Încarcă imagine nouă</label>
            <input type="file" id="pachet-poze-incarca" accept=".jpg,.jpeg,.png,.webp,.gif">
            <small class="muted" id="pachet-poze-mesaj" aria-live="polite"></small>
        </div>
        <div class="product-picker-grid" id="pachet-poze-grila">
            <?php foreach (($galerie ?? []) as $poza): ?>
                <button type="button" class="product-picker-item" data-image-url="<?= adm_e((string) $poza['image_url']) ?>" data-search="<?= adm_e(mb_strtolower((string) ($poza['title'] ?? '') . ' ' . (string) $poza['image_url'])) ?>">
                    <img loading="lazy" decoding="async" src="<?= adm_e((string) $poza['image_url']) ?>" alt="" onerror="this.onerror=null;this.src='/assets/img/product-placeholder.svg';">
                    <strong><?= adm_e((string) (($poza['title'] ?? '') !== '' ? $poza['title'] : 'Imagine fără titlu')) ?></strong>
                </button>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<script type="application/json" id="pachet-editor-date"><?= json_encode([
    'id' => $id,
    'maxim' => \App\Support\PacheteProduse::MAX_ELEMENTE,
    'candidate' => array_values($candidate ?? []),
    'csrf' => (string) ($csrf ?? ''),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<style>
.pachet-cauta { position: relative; max-width: 640px; }
.pachet-cauta input { width: 100%; padding: 9px 12px; border: 1px solid var(--ax-linie-tare); border-radius: var(--ax-raza); background: var(--ax-suprafata); }
.pachet-rezultate { position: absolute; z-index: 20; left: 0; right: 0; top: calc(100% + 4px); max-height: 320px; overflow-y: auto; margin: 0; padding: 4px;
    list-style: none; border: 1px solid var(--ax-linie-tare); border-radius: var(--ax-raza); background: var(--ax-suprafata); box-shadow: 0 8px 24px rgba(15, 23, 42, .12); }
.pachet-rezultate li { display: flex; align-items: center; gap: 10px; padding: 6px 8px; border-radius: 6px; cursor: pointer; }
.pachet-rezultate li[aria-selected="true"], .pachet-rezultate li:hover { background: var(--ax-suprafata-2); }
.pachet-rezultate li[aria-disabled="true"] { opacity: .5; cursor: default; }
.pachet-rezultate img, .pachet-rand__poza { width: 36px; height: 36px; object-fit: cover; border-radius: 6px; background: var(--ax-suprafata-2); flex-shrink: 0; }
.pachet-lista { display: flex; flex-direction: column; gap: 8px; margin: 12px 0 0; padding: 0; list-style: none; }
.pachet-rand { display: grid; grid-template-columns: 24px 36px minmax(0, 1.4fr) 120px minmax(0, 1.6fr) auto; gap: 8px; align-items: center; padding: 8px;
    border: 1px solid var(--ax-linie); border-radius: var(--ax-raza); background: var(--ax-suprafata); }
.pachet-rand__nr { display: flex; align-items: center; justify-content: center; width: 24px; height: 24px; border-radius: 50%; background: var(--ax-suprafata-2);
    color: var(--ax-text-2); font-size: 12px; font-weight: 600; }
.pachet-rand__nume { min-width: 0; overflow-wrap: anywhere; }
.pachet-rand input { width: 100%; min-width: 0; padding: 7px 10px; border: 1px solid var(--ax-linie-tare); border-radius: var(--ax-raza); background: var(--ax-suprafata); }
.pachet-rand__actiuni { display: flex; gap: 4px; }
.pachet-rand__actiuni .icon-btn[disabled] { opacity: .35; cursor: default; }
.pachet-perioade { display: grid; gap: 8px; }
.pachet-perioada { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)) auto; gap: 8px; align-items: end; }
.pachet-perioada input { width: 100%; }
@media (max-width: 900px) {
    .pachet-rand { grid-template-columns: 24px 36px minmax(0, 1fr); }
    .pachet-rand > input, .pachet-rand__actiuni { grid-column: 2 / -1; }
    .pachet-rand__actiuni { justify-content: flex-end; }
    .pachet-perioada { grid-template-columns: 1fr 1fr; }
}
</style>
<script src="/assets/js/admin/pachete.js?v=<?= (int) (@filemtime(\App\Support\Paths::public('assets/js/admin/pachete.js')) ?: 1) ?>" defer></script>
