<?php
/**
 * Produse → „Pachete produse” (pluginul pachete_produse; PacheteProduseAdminController::lista): toate pachetele (produsele cu
 * conținut), cu poza, numele, prețul (și cel redus de azi), stocul (al lui, din ERP sau din produsele componente), câte produse
 * conține, starea și SKU-ul; căutarea, „Pachet nou”, editarea și ștergerea (aceeași ca a unui produs: în „Coș produse”).
 *
 * @var list<array<string, mixed>> $pachete
 * @var int $total
 * @var string $cautare
 * @var bool $areErp
 * @var array{are_sens: bool, permise: bool, aprobate: int} $recenzii bifa „Recenziile se pot da și la pachete” (RecenziiPachete)
 */
$pachete = is_array($pachete ?? null) ? $pachete : [];
$total = (int) ($total ?? count($pachete));
$cautare = (string) ($cautare ?? '');
$bani = static fn (float $suma): string => number_format($suma, 2, ',', '.') . ' lei';

admin_componenta('antet-pagina', [
    'titlu' => 'Pachete produse',
    'nivel' => 1,
    'id' => 'pachete-antet',
    'subtitlu' => $total === 1 ? 'Un pachet: mai multe produse vândute împreună, cu prețul lui.'
        : $total . ' pachete: mai multe produse vândute împreună, fiecare cu prețul lui.',
    'actiuni' => '<a class="btn" href="/admin/products/pachete/nou">+ Pachet nou</a>',
    'ajutor' => [
        'Un pachet e un produs cu prețul, TVA-ul, stocul și SKU-ul lui, care știe din ce produse e făcut. Coșul, cupoanele, punctele, '
            . 'comenzile' . (!empty($areErp) ? ' și ERP-ul' : '') . ' îl tratează ca pe orice produs.',
        'Pachetele apar doar aici, nu și în lista Produse. Un produs devine pachet când îi pui conținutul (din „Pachet nou” sau din '
            . '„Transformă în pachet”, în editorul produsului).',
        'Stocul e al pachetului' . (!empty($areErp) ? ' (sau cel din ERP, după SKU)' : '') . ', ori, cu bifa „Stoc din produsele '
            . 'componente”, câte pachete se pot face din stocul produselor lui.',
        'Ștergerea mută pachetul în „Coș produse”, ca la orice produs; de acolo se poate restaura.',
    ],
]);
admin_componenta('bara-filtre', [
    'actiune' => '/admin/products/pachete',
    'reseteaza' => '/admin/products/pachete',
    'automat' => true,
    'campuri' => [['tip' => 'cautare', 'nume' => 'q', 'eticheta' => 'Caută pachetul după nume sau SKU', 'valoare' => $cautare,
        'placeholder' => 'Caută după nume sau SKU…', 'tasta' => '/']],
]);
$randuri = [];
foreach ($pachete as $p) {
    $imagine = (string) ($p['image_url'] !== '' ? $p['image_url'] : '/assets/img/product-placeholder.svg');
    $stari = [$p['is_active'] ? '<span class="adm-stare adm-stare--ok">Activ</span>' : '<span class="adm-stare adm-stare--neutru">Inactiv</span>'];
    if ($p['ascuns']) {
        $stari[] = '<span class="adm-stare adm-stare--neutru" title="Nu apare în lista magazinului; are pagina lui și se poate cumpăra">Ascuns din catalog</span>';
    }
    if ($p['out_of_stock']) {
        $stari[] = '<span class="adm-stare adm-stare--eroare">Fără stoc</span>';
    }
    $stoc = '<span class="adm-mono">' . (int) $p['stock'] . '</span>';
    if ($p['din_componente']) {
        $stoc .= '<br><span class="adm-text-slab" title="Câte pachete se pot face din stocul produselor lui">din componente</span>';
    } elseif ($p['din_erp']) {
        $stoc .= '<br><span class="adm-text-slab" title="Cantitate disponibilă în gestiunea din ERP (stoc minus rezervări)">din ERP</span>';
    }
    $randuri[] = ['atribute' => 'data-pachet-id="' . (int) $p['id'] . '"', 'celule' => [
        '<img src="' . adm_e($imagine) . '" alt="" width="44" height="44" loading="lazy" style="width:44px;height:44px;object-fit:cover;border-radius:8px;background:var(--ax-suprafata-2);" onerror="this.onerror=null;this.src=\'/assets/img/product-placeholder.svg\';">',
        '<a href="/admin/products/pachete/' . (int) $p['id'] . '"><strong>' . adm_e($p['name']) . '</strong></a>'
            . ($p['slug'] !== '' ? '<br><a class="adm-text-slab" href="/produs/' . adm_e(rawurlencode($p['slug'])) . '" target="_blank" rel="noopener">/produs/' . adm_e($p['slug']) . '</a>' : ''),
        $p['pret_redus'] !== null
            ? '<span class="adm-mono"><strong>' . adm_e($bani((float) $p['pret_redus'])) . '</strong></span><br><span class="adm-text-slab adm-mono"><s>' . adm_e($bani((float) $p['price'])) . '</s></span>'
            : '<span class="adm-mono">' . adm_e($bani((float) $p['price'])) . '</span>',
        $stoc,
        '<span class="adm-mono">' . (int) $p['produse'] . '</span>',
        implode(' ', $stari),
        $p['sku'] !== '' ? '<span class="adm-mono">' . adm_e($p['sku']) . '</span>' : '<span class="adm-text-slab">—</span>',
        '<span style="display:inline-flex;gap:6px;align-items:center;">'
            . '<a class="btn btn-secondary" href="/admin/products/pachete/' . (int) $p['id'] . '">Editează</a>'
            . '<form method="post" action="/admin/products/' . (int) $p['id'] . '/delete" style="margin:0;" onsubmit="return confirm(\'Ștergi pachetul? Se mută în „Coș produse”, de unde se poate restaura.\');">'
            . '<input type="hidden" name="pachet_editor" value="1">'
            . '<button type="submit" class="icon-btn danger" title="Șterge pachetul" aria-label="Șterge pachetul ' . adm_e($p['name']) . '">🗑</button></form>'
            . '</span>',
    ]];
}
admin_componenta('tabel', [
    'id' => 'pachete-produse',
    'legenda' => 'Pachetele de produse',
    'antet_fix' => true,
    'coloane' => ['Imagine', 'Pachet', ['eticheta' => 'Preț', 'aliniere' => 'dreapta'], ['eticheta' => 'Stoc', 'aliniere' => 'dreapta'],
        ['eticheta' => 'Produse', 'aliniere' => 'dreapta'], 'Stare', 'SKU', ''],
    'randuri' => $randuri,
    'gol' => (static function () use ($cautare): string {
        ob_start();
        admin_componenta('stare-goala', [
            'titlu' => $cautare !== '' ? 'Niciun pachet nu se potrivește cu ce ai căutat.' : 'Nu ai încă niciun pachet.',
            'text' => 'Un pachet e un produs făcut din mai multe produse ale magazinului, vândut cu prețul lui.',
            'actiune' => '<a class="btn" href="/admin/products/pachete/nou">+ Pachet nou</a>',
        ]);
        return (string) ob_get_clean();
    })(),
]);

// Bifa „Recenziile se pot da și la pachete” (3 dec 2026; App\Support\RecenziiPachete): bifată = ca până acum. Fără pluginul
// recenzii pe site, doar o notă (bifa n-ar avea ce face).
$recenzii = is_array($recenzii ?? null) ? $recenzii : ['are_sens' => false, 'permise' => true, 'aprobate' => 0];
ob_start();
if (!empty($recenzii['are_sens'])): ?>
<form method="post" action="/admin/products/pachete/recenzii" id="pachete-recenzii-form">
    <?= \App\Support\AdminCsrf::camp() ?>
    <label style="display:flex;gap:8px;align-items:flex-start;font-weight:500;"><input type="checkbox" name="<?= adm_e(\App\Support\RecenziiPachete::CHEIE) ?>" value="1"<?= !empty($recenzii['permise']) ? ' checked' : '' ?> style="margin-top:3px;">
        <span>Recenziile se pot da și la pachete</span></label>
    <p class="muted" style="margin:6px 0 0 26px;">Debifat: pachetele nu apar în formularul de recenzii, pagina lor n-are recenzii și stele, iar cardurile lor (magazin, categorii, liste) n-au stele. Recenziile date deja<?= (int) ($recenzii['aprobate'] ?? 0) > 0 ? ' (acum ' . (int) $recenzii['aprobate'] . ' aprobate)' : '' ?> rămân în Produse → Recenzii și se văd din nou dacă bifezi la loc.</p>
    <div style="margin:12px 0 0;"><button class="btn" type="submit">Salvează</button></div>
</form>
<?php else: ?>
<p class="muted" style="margin:0;" data-pachete-recenzii-nota>Recenziile nu sunt pe site (pluginul Recenzii produse), deci nici pachetele n-au recenzii.</p>
<?php endif;
admin_componenta('sectiune-formular', ['id' => 'pachete-recenzii', 'titlu' => 'Recenzii la pachete', 'continut' => (string) ob_get_clean()]);
