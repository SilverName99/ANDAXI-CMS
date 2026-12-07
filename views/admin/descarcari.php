<?php
/**
 * Produse → Descărcări (pluginul `descarcari`; App\Http\Controllers\DescarcariController::lista): setarea, produsele cu fișiere de
 * descărcat și ultimele descărcări.
 *
 * @var bool $disponibil
 * @var list<array<string, mixed>> $produse
 * @var list<array<string, mixed>> $ultime
 * @var bool $cereCont
 */
admin_componenta('antet-pagina', [
    'titlu' => 'Descărcări',
    'nivel' => 1,
    'subtitlu' => 'Fișierele pe care clienții le descarcă după plată: ghiduri, cursuri, înregistrări, materiale.',
    'ajutor' => [
        'Pui fișierele la produs: Produse → butonul „Fișiere” al produsului. Orice produs cu un fișier devine descărcabil.',
        'Clientul primește linkurile în emailul de confirmare, pe pagina comenzii și în contul lui, imediat după plată.',
        'Fiecare link e al clientului: nu se poate ghici, iar descărcările se numără. Limita și expirarea le alegi la produs.',
        'La o comandă vezi cine a descărcat ce și poți da accesul din nou: Comenzi → butonul „Descărcări” al comenzii.',
    ],
]);
?>
<?php if (!$disponibil): ?>
<?php admin_componenta('mesaj', ['tip' => 'avertisment', 'titlu' => 'Tabelele descărcărilor lipsesc',
    'text' => 'Rulează migrările (scripts/migreaza.php --aplica). Până atunci nicio descărcare nu merge.']); ?>
<?php else: ?>
<?php ob_start(); ?>
    <form method="post" action="/admin/descarcari" data-descarcari-setari>
        <?= \App\Support\AdminCsrf::camp() ?>
        <label class="checkbox" style="display:flex;gap:8px;align-items:flex-start;">
            <input type="checkbox" name="cere_cont" value="1"<?= $cereCont ? ' checked' : '' ?>>
            <span>Descărcarea cere intrarea în cont, pentru comenzile făcute dintr-un cont.<br><small class="muted">Comenzile fără cont se descarcă
                doar cu linkul din email. Oprit: linkul ajunge, oricine îl are.</small></span>
        </label>
        <p style="margin:12px 0 0;"><button class="btn" type="submit">Salvează</button></p>
    </form>
<?php admin_componenta('sectiune-formular', ['id' => 'descarcari-setari', 'titlu' => 'Setare', 'continut' => (string) ob_get_clean()]); ?>

<?php ob_start(); ?>
<?php if ($produse === []): ?>
    <p class="muted" style="margin:0;">Niciun produs nu are încă fișiere. Deschide un produs din Produse și apasă „Fișiere”.</p>
<?php else: ?>
    <div style="overflow-x:auto;">
    <table class="table" data-descarcari-produse>
        <thead><tr><th>Produsul</th><th>Fișiere</th><th>Descărcări pe bucată</th><th>Expiră după</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($produse as $p): ?>
            <tr>
                <td><strong><?= adm_e((string) $p['name']) ?></strong></td>
                <td><?= (int) $p['fisiere'] ?></td>
                <td><?= $p['descarcari_limita'] === null ? 'oricâte' : (int) $p['descarcari_limita'] ?></td>
                <td><?= $p['descarcari_zile'] === null ? 'nu expiră' : (int) $p['descarcari_zile'] . ' zile' ?></td>
                <td><a class="btn btn-secondary btn-sm" href="/admin/products/<?= (int) $p['id'] ?>/fisiere">Fișiere</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php endif; ?>
<?php admin_componenta('sectiune-formular', ['id' => 'descarcari-produse', 'titlu' => 'Produsele cu fișiere', 'continut' => (string) ob_get_clean()]); ?>

<?php ob_start(); ?>
<?php if ($ultime === []): ?>
    <p class="muted" style="margin:0;">Nicio descărcare încă.</p>
<?php else: ?>
    <div style="overflow-x:auto;">
    <table class="table" data-descarcari-ultime>
        <thead><tr><th>Când</th><th>Comanda</th><th>Fișierul</th><th>Produsul</th></tr></thead>
        <tbody>
        <?php foreach ($ultime as $u): ?>
            <tr>
                <td style="white-space:nowrap;"><?= adm_e(date('d.m.Y H:i', (int) strtotime((string) $u['created_at']))) ?></td>
                <td><?php if ($u['comanda_id'] !== null): ?><a href="/admin/orders/<?= (int) $u['comanda_id'] ?>/descarcari"><?= adm_e((string) $u['order_number']) ?></a><?php else: ?>—<?php endif; ?></td>
                <td><?= adm_e((string) ($u['fisier'] ?? 'fișier scos')) ?></td>
                <td><?= adm_e((string) ($u['produs'] ?? '—')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php endif; ?>
<?php admin_componenta('sectiune-formular', ['id' => 'descarcari-ultime', 'titlu' => 'Ultimele descărcări', 'continut' => (string) ob_get_clean()]); ?>
<?php endif; ?>
