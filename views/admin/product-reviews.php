<?php
$reviews = is_array($reviews ?? null) ? $reviews : [];
$counts = is_array($counts ?? null) ? $counts : ['pending' => 0, 'approved' => 0, 'all' => 0];
$status = (string) ($status ?? 'pending');
$search = trim((string) ($search ?? ''));
$panel = in_array((string) ($panel ?? 'list'), ['list', 'import'], true) ? (string) $panel : 'list';
$page = max(1, (int) ($page ?? 1));
$perPage = (int) ($perPage ?? 25);
$perPageOptions = is_array($perPageOptions ?? null) ? $perPageOptions : [10, 25, 50, 100, 200, 500];
$totalReviews = max(0, (int) ($totalReviews ?? count($reviews)));
$totalPages = max(1, (int) ($totalPages ?? 1));
// WP-21 (C10, din Biovitality 8ba8ddd): filtrul „Spam”, butoanele lui și marcajul pe rând, doar cu coloanele anti-spamului.
$areSpam = (bool) ($areSpam ?? false);
$spamRecenzii = is_array($spamRecenzii ?? null) ? $spamRecenzii : [];
$buildReviewsUrl = static function (array $params) use ($status, $search, $perPage, $panel): string {
    $query = [
        'status' => $status,
        'per_page' => $perPage,
        'panel' => $panel,
    ];
    if ($search !== '') {
        $query['q'] = $search;
    }
    foreach ($params as $key => $value) {
        if ($value === null || $value === '') {
            unset($query[$key]);
            continue;
        }
        $query[$key] = $value;
    }
    return '/admin/products/reviews?' . http_build_query($query);
};
$paginationStart = max(1, $page - 2);
$paginationEnd = min($totalPages, $page + 2);
?>

<?php
admin_componenta('antet-pagina', [
    'titlu' => 'Recenzii',
    'nivel' => 1,
    'subtitlu' => 'Review-urile noi intră în pending și se aprobă manual înainte de publicare.',
]);
?>
<section class="panel">

    <div class="store-settings-tabs" style="margin-bottom:12px;">
        <a class="btn btn-secondary <?= $panel === 'list' ? 'is-active' : '' ?>" href="<?= htmlspecialchars($buildReviewsUrl(['panel' => 'list', 'page' => 1]), ENT_QUOTES) ?>">Toate recenziile</a>
        <a class="btn btn-secondary <?= $panel === 'import' ? 'is-active' : '' ?>" href="<?= htmlspecialchars($buildReviewsUrl(['panel' => 'import', 'page' => 1]), ENT_QUOTES) ?>">Import recenzii</a>
    </div>

    <?php if ($panel === 'import'): ?>
        <form method="post" action="/admin/products/reviews/import" enctype="multipart/form-data" class="form-grid" style="margin-bottom:12px;">
            <div class="field">
                <label>Import recenzii (CSV/XLSX)</label>
                <input type="file" name="product_reviews_file" accept=".csv,.xlsx" required>
                <small class="muted">Mapare după <code>product_slug</code>. Acceptă delimitator <code>;</code> sau <code>,</code>.</small>
            </div>
            <div style="grid-column:1/-1;display:flex;gap:8px;">
                <button class="btn btn-secondary" type="submit">Importă recenzii</button>
            </div>
        </form>
    <?php endif; ?>

    <?php if ($panel === 'list'): ?>
        <form method="get" action="/admin/products/reviews" class="admin-filters-inline" style="margin-bottom:12px;">
            <input type="hidden" name="panel" value="list">
            <div class="admin-filter-field">
                <span>Filtru status</span>
                <select name="status">
                    <option value="pending" <?= $status === 'pending' ? 'selected' : '' ?>>
                        Pending (<?= (int) ($counts['pending'] ?? 0) ?>)
                    </option>
                    <option value="approved" <?= $status === 'approved' ? 'selected' : '' ?>>
                        Aprobate (<?= (int) ($counts['approved'] ?? 0) ?>)
                    </option>
<?php if ($areSpam): ?><?= \App\Support\Dev::marcaj('bv:recenzii-filtru-spam') ?>
                    <option value="spam" <?= $status === 'spam' ? 'selected' : '' ?>>
                        Spam (<?= (int) ($counts['spam'] ?? 0) ?>)
                    </option>
<?= \App\Support\Dev::marcaj('bv:recenzii-filtru-spam', true) ?><?php endif; ?>
                    <option value="all" <?= $status === 'all' ? 'selected' : '' ?>>
                        Toate (<?= (int) ($counts['all'] ?? 0) ?>)
                    </option>
                </select>
            </div>
            <div class="admin-filter-field admin-filter-field--search">
                <span>Căutare</span>
                <input type="text" name="q" value="<?= htmlspecialchars($search, ENT_QUOTES) ?>" placeholder="produs, nume, email, text review">
            </div>
            <div class="admin-filter-field">
                <span>Pe pagină</span>
                <select name="per_page">
                    <?php foreach ($perPageOptions as $opt): ?>
                        <?php $optValue = (int) $opt; ?>
                        <option value="<?= $optValue ?>" <?= $perPage === $optValue ? 'selected' : '' ?>><?= $optValue ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="admin-filter-actions">
                <button class="btn" type="submit">Aplică filtre</button>
                <a class="btn btn-secondary" href="/admin/products/reviews?status=pending&panel=list&per_page=<?= $perPage ?>">Reset</a>
            </div>
        </form>

        <p style="margin:0 0 10px;color:var(--ax-text-3);">
            Afișare <?= count($reviews) ?> din <?= $totalReviews ?> recenzii.
        </p>
<?php if ($areSpam): ?><?= \App\Support\Dev::marcaj('bv:recenzii-spam-actiuni') ?>
        <div style="display:flex;flex-wrap:wrap;gap:8px;margin:0 0 10px;">
            <form method="post" action="/admin/products/reviews"
                  onsubmit="return confirm('Trec prin recenziile neaprobate și le mut în Spam pe cele care arată a atac automat. Continui?');">
                <input type="hidden" name="action" value="scan_spam">
                <input type="hidden" name="status" value="<?= htmlspecialchars($status, ENT_QUOTES) ?>">
                <input type="hidden" name="per_page" value="<?= $perPage ?>">
                <input type="hidden" name="panel" value="<?= htmlspecialchars($panel, ENT_QUOTES) ?>">
                <button class="btn btn-secondary" type="submit" title="Detectează spamul din recenziile deja primite">Detectează spamul</button>
            </form>
            <?php if ((int) ($counts['spam'] ?? 0) > 0): ?>
                <form method="post" action="/admin/products/reviews"
                      onsubmit="return confirm('Ștergi definitiv toate cele <?= (int) ($counts['spam'] ?? 0) ?> recenzii marcate ca spam?');">
                    <input type="hidden" name="action" value="delete_spam_all">
                    <input type="hidden" name="status" value="spam">
                    <input type="hidden" name="per_page" value="<?= $perPage ?>">
                    <input type="hidden" name="panel" value="<?= htmlspecialchars($panel, ENT_QUOTES) ?>">
                    <button class="btn btn-danger" type="submit">Golește spamul (<?= (int) ($counts['spam'] ?? 0) ?>)</button>
                </form>
            <?php endif; ?>
        </div>
<?= \App\Support\Dev::marcaj('bv:recenzii-spam-actiuni', true) ?><?php endif; ?>

        <table class="table">
            <thead>
            <tr>
                <th style="width:90px;">ID</th>
                <th style="width:220px;">Produs</th>
                <th style="width:140px;">Sursă</th>
                <th style="width:200px;">Client</th>
                <th style="width:90px;">Rating</th>
                <th>Review</th>
                <th style="width:170px;">Data</th>
                <th style="width:220px;">Acțiuni</th>
            </tr>
            </thead>
            <tbody>
            <?php if ($reviews === []): ?>
                <tr><td colspan="8">Nu există review-uri pentru filtrul selectat.</td></tr>
            <?php else: ?>
                <?php foreach ($reviews as $review): ?>
                    <?php
                    $id = (int) ($review['id'] ?? 0);
                    $isApproved = (int) ($review['is_approved'] ?? 0) === 1;
                    $sourceRaw = trim((string) ($review['source'] ?? ''));
                    if ($sourceRaw === 'qr_form') {
                        $sourceLabel = 'Formular QR';
                    } elseif ($sourceRaw === 'import') {
                        $sourceLabel = 'Import';
                    } elseif ($sourceRaw === 'product_page' || $sourceRaw === '') {
                        $sourceLabel = 'Pagina produs';
                    } else {
                        $sourceLabel = ucfirst(str_replace('_', ' ', $sourceRaw));
                    }
                    ?>
                    <tr>
                        <td>#<?= $id ?></td>
                        <td>
                            <strong><?= htmlspecialchars((string) ($review['product_name'] ?? 'Produs'), ENT_QUOTES) ?></strong><br>
                            <small>/produs/<?= htmlspecialchars((string) ($review['product_slug'] ?? ''), ENT_QUOTES) ?></small>
<?php if (\App\Support\RecenziiPachete::ascuns((int) ($review['product_id'] ?? 0))): ?>
                                <br><small class="muted" data-recenzie-pachet-ascunsa title="Bifa „Recenziile se pot da și la pachete” e scoasă (Produse → Pachete produse)">Pachet: nu se vede pe site</small>
<?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($sourceLabel, ENT_QUOTES) ?></td>
                        <td>
                            <strong><?= htmlspecialchars((string) ($review['user_name'] ?? 'Client'), ENT_QUOTES) ?></strong><br>
                            <small><?= htmlspecialchars((string) ($review['user_email'] ?? ''), ENT_QUOTES) ?></small>
                        </td>
                        <td><?= str_repeat('★', max(1, min(5, (int) ($review['rating'] ?? 5)))) ?></td>
                        <td><?= nl2br(htmlspecialchars((string) ($review['review_text'] ?? ''), ENT_QUOTES)) ?></td>
                        <td><?= htmlspecialchars((string) ($review['created_at'] ?? ''), ENT_QUOTES) ?></td>
                        <td>
                            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                                <?php if (!$isApproved): ?>
                                    <form method="post" action="/admin/products/reviews">
                                        <input type="hidden" name="id" value="<?= $id ?>">
                                        <input type="hidden" name="action" value="approve">
                                        <input type="hidden" name="status" value="<?= htmlspecialchars($status, ENT_QUOTES) ?>">
                                        <input type="hidden" name="q" value="<?= htmlspecialchars($search, ENT_QUOTES) ?>">
                                        <input type="hidden" name="page" value="<?= $page ?>">
                                        <input type="hidden" name="per_page" value="<?= $perPage ?>">
                                        <input type="hidden" name="panel" value="<?= htmlspecialchars($panel, ENT_QUOTES) ?>">
                                        <button class="btn btn-secondary" type="submit">Aprobă</button>
                                    </form>
                                <?php else: ?>
                                    <form method="post" action="/admin/products/reviews">
                                        <input type="hidden" name="id" value="<?= $id ?>">
                                        <input type="hidden" name="action" value="pending">
                                        <input type="hidden" name="status" value="<?= htmlspecialchars($status, ENT_QUOTES) ?>">
                                        <input type="hidden" name="q" value="<?= htmlspecialchars($search, ENT_QUOTES) ?>">
                                        <input type="hidden" name="page" value="<?= $page ?>">
                                        <input type="hidden" name="per_page" value="<?= $perPage ?>">
                                        <input type="hidden" name="panel" value="<?= htmlspecialchars($panel, ENT_QUOTES) ?>">
                                        <button class="btn btn-secondary" type="submit">Retrage</button>
                                    </form>
                                <?php endif; ?>
                                <form method="post" action="/admin/products/reviews" onsubmit="return confirm('Ștergi review-ul?');">
                                    <input type="hidden" name="id" value="<?= $id ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="status" value="<?= htmlspecialchars($status, ENT_QUOTES) ?>">
                                    <input type="hidden" name="q" value="<?= htmlspecialchars($search, ENT_QUOTES) ?>">
                                    <input type="hidden" name="page" value="<?= $page ?>">
                                    <input type="hidden" name="per_page" value="<?= $perPage ?>">
                                    <input type="hidden" name="panel" value="<?= htmlspecialchars($panel, ENT_QUOTES) ?>">
                                    <button class="icon-btn danger" type="submit" title="Șterge">🗑</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
<?php if ($areSpam && $reviews !== []): ?><?= \App\Support\Dev::marcaj('bv:recenzii-spam-randuri') ?>
<?php
/*
 * Pe fiecare rând: insigna „SPAM — motivul”, adresa de la care a venit recenzia și butonul „Spam” / „Nu e spam”, puse de
 * un script din datele de mai jos (id => spam, motiv, adresă), cu aceleași câmpuri ascunse ca formularele rândului.
 */
$dateSpam = ['recenzii' => (object) $spamRecenzii, 'status' => $status, 'q' => $search, 'page' => $page, 'per_page' => $perPage, 'panel' => $panel];
?>
<script type="application/json" id="recenzii-spam-date"><?= json_encode($dateSpam, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
(() => {
    let date = {};
    try {
        date = JSON.parse(document.getElementById('recenzii-spam-date')?.textContent || '{}') || {};
    } catch {
        return;
    }
    const recenzii = date.recenzii || {};
    document.querySelectorAll('table.table tbody tr').forEach((rand) => {
        const celule = rand.querySelectorAll('td');
        const id = (celule[0]?.textContent || '').replace('#', '').trim();
        const info = recenzii[id];
        if (!info || celule.length < 8) {
            return;
        }
        const client = celule[3];
        if (Number(info.spam) === 1) {
            const insigna = document.createElement('span');
            insigna.style.cssText = 'display:inline-block;margin-top:4px;background:#fee2e2;color:#b91c1c;border-radius:999px;padding:2px 8px;font-size:12px;font-weight:700;';
            insigna.textContent = 'SPAM' + (info.motiv ? ' — ' + info.motiv : '');
            client.appendChild(document.createElement('br'));
            client.appendChild(insigna);
        }
        if (info.ip) {
            const adresa = document.createElement('small');
            adresa.style.color = '#94a3b8';
            adresa.textContent = 'IP ' + info.ip;
            client.appendChild(document.createElement('br'));
            client.appendChild(adresa);
        }
        const actiuni = celule[7].querySelector('div');
        const stergere = actiuni ? actiuni.querySelector('form:last-child') : null;
        if (!actiuni) {
            return;
        }
        const formular = document.createElement('form');
        formular.method = 'post';
        formular.action = '/admin/products/reviews';
        const campuri = { id: id, action: Number(info.spam) === 1 ? 'not_spam' : 'spam', status: date.status || 'pending', q: date.q || '',
            page: String(date.page || 1), per_page: String(date.per_page || 25), panel: date.panel || 'list' };
        Object.entries(campuri).forEach(([nume, valoare]) => {
            const camp = document.createElement('input');
            camp.type = 'hidden';
            camp.name = nume;
            camp.value = valoare;
            formular.appendChild(camp);
        });
        const buton = document.createElement('button');
        buton.className = 'btn btn-secondary';
        buton.type = 'submit';
        buton.textContent = Number(info.spam) === 1 ? 'Nu e spam' : 'Spam';
        formular.appendChild(buton);
        actiuni.insertBefore(formular, stergere);
    });
})();
</script>
<?= \App\Support\Dev::marcaj('bv:recenzii-spam-randuri', true) ?><?php endif; ?>

        <?php if ($totalPages > 1): ?>
            <nav class="product-reviews-pagination" aria-label="Paginare recenzii admin">
                <a class="product-reviews-pagination__btn" href="<?= htmlspecialchars($buildReviewsUrl(['page' => 1]), ENT_QUOTES) ?>" <?= $page <= 1 ? 'style="pointer-events:none;opacity:.5;"' : '' ?>>« Prima</a>
                <a class="product-reviews-pagination__btn" href="<?= htmlspecialchars($buildReviewsUrl(['page' => max(1, $page - 1)]), ENT_QUOTES) ?>" <?= $page <= 1 ? 'style="pointer-events:none;opacity:.5;"' : '' ?>>‹</a>
                <?php for ($p = $paginationStart; $p <= $paginationEnd; $p++): ?>
                    <a class="product-reviews-pagination__btn <?= $p === $page ? 'is-active' : '' ?>" href="<?= htmlspecialchars($buildReviewsUrl(['page' => $p]), ENT_QUOTES) ?>"><?= $p ?></a>
                <?php endfor; ?>
                <a class="product-reviews-pagination__btn" href="<?= htmlspecialchars($buildReviewsUrl(['page' => min($totalPages, $page + 1)]), ENT_QUOTES) ?>" <?= $page >= $totalPages ? 'style="pointer-events:none;opacity:.5;"' : '' ?>>›</a>
                <a class="product-reviews-pagination__btn" href="<?= htmlspecialchars($buildReviewsUrl(['page' => $totalPages]), ENT_QUOTES) ?>" <?= $page >= $totalPages ? 'style="pointer-events:none;opacity:.5;"' : '' ?>>Ultima »</a>
                <span class="product-reviews-pagination__label">Pagina <?= $page ?> / <?= $totalPages ?></span>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
