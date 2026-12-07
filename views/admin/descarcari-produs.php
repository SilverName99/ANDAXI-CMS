<?php
/**
 * Fișierele de descărcat ale unui produs (pluginul `descarcari`; DescarcariController::produs): lista (redenumește, înlocuiește,
 * scoate), un fișier nou (încărcat sau o adresă https), limita de descărcări și expirarea.
 *
 * @var array<string, mixed> $produs
 * @var list<array<string, mixed>> $fisiere fiecare cu `exista`
 * @var int $accese câte accese au fost date pentru fișierele produsului
 * @var string $limitaServer
 */
use App\Support\Descarcari\Fisiere;

$pid = (int) $produs['id'];
$actiune = '/admin/products/' . $pid . '/fisiere';
admin_componenta('antet-pagina', [
    'titlu' => 'Fișierele produsului',
    'nivel' => 1,
    'subtitlu' => (string) $produs['name'],
    'ajutor' => [
        'Clientul primește fiecare fișier după plată: în email, pe pagina comenzii și în cont.',
        'Fișierele încărcate stau ascunse pe server; nimeni nu le poate deschide fără linkul lui, care se numără.',
        'Înlocuiește un fișier ca să trimiți o versiune nouă: clienții cu acces o primesc pe cea nouă, cu același link.',
    ],
    'actiuni' => '<a class="btn btn-secondary" href="/admin/products">Înapoi la produse</a> <a class="btn btn-secondary" href="/admin/descarcari">Toate descărcările</a>',
]);
?>
<?php ob_start(); ?>
<?php if ($fisiere === []): ?>
    <p class="muted" style="margin:0;">Produsul nu are încă fișiere. Adaugă unul mai jos: produsul devine descărcabil.</p>
<?php else: ?>
    <div style="overflow-x:auto;">
    <table class="table" data-descarcari-fisiere>
        <thead><tr><th>Numele arătat clientului</th><th>Fișierul</th><th>Înlocuiește</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($fisiere as $f): ?>
            <tr data-fisier="<?= (int) $f['id'] ?>">
                <td>
                    <form method="post" action="<?= adm_e($actiune) ?>" style="display:flex;gap:6px;align-items:center;">
                        <?= \App\Support\AdminCsrf::camp() ?>
                        <input type="hidden" name="actiune" value="redenumeste">
                        <input type="hidden" name="fisier" value="<?= (int) $f['id'] ?>">
                        <input type="text" name="nume" value="<?= adm_e((string) $f['nume']) ?>" maxlength="255" style="min-width:180px;" aria-label="Numele fișierului">
                        <button class="btn btn-secondary btn-sm" type="submit">Salvează</button>
                    </form>
                </td>
                <td>
                    <?php if ((string) ($f['fisier'] ?? '') !== ''): ?>
                        <?= adm_e(basename((string) $f['fisier'])) ?><?= $f['marime'] !== null ? ' <small class="muted">(' . adm_e(Fisiere::marime((int) $f['marime'])) . ')</small>' : '' ?>
                    <?php else: ?>
                        <small>adresă: <?= adm_e((string) $f['cale']) ?></small>
                    <?php endif; ?>
                    <?php if (!$f['exista']): ?><br><span class="adm-stare adm-stare--oprit">lipsește: clienții nu-l pot descărca</span><?php endif; ?>
                </td>
                <td>
                    <form method="post" action="<?= adm_e($actiune) ?>" enctype="multipart/form-data" style="display:flex;gap:6px;align-items:center;">
                        <?= \App\Support\AdminCsrf::camp() ?>
                        <input type="hidden" name="actiune" value="inlocuieste">
                        <input type="hidden" name="fisier" value="<?= (int) $f['id'] ?>">
                        <input type="file" name="fisier_nou" required aria-label="Fișierul nou">
                        <button class="btn btn-secondary btn-sm" type="submit">Înlocuiește</button>
                    </form>
                </td>
                <td>
                    <form method="post" action="<?= adm_e($actiune) ?>" onsubmit="return confirm('Scoți fișierul? Clienții care l-au cumpărat nu-l mai pot descărca.');">
                        <?= \App\Support\AdminCsrf::camp() ?>
                        <input type="hidden" name="actiune" value="sterge">
                        <input type="hidden" name="fisier" value="<?= (int) $f['id'] ?>">
                        <button class="btn btn-danger btn-sm" type="submit">Scoate</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <p class="muted" style="margin:10px 0 0;">Acces dat până acum pentru fișierele produsului: <?= (int) $accese ?>.</p>
<?php endif; ?>
<?php admin_componenta('sectiune-formular', ['id' => 'fisiere-lista', 'titlu' => 'Fișierele', 'continut' => (string) ob_get_clean()]); ?>

<?php ob_start(); ?>
    <form method="post" action="<?= adm_e($actiune) ?>" enctype="multipart/form-data" data-descarcari-incarca>
        <?= \App\Support\AdminCsrf::camp() ?>
        <input type="hidden" name="actiune" value="incarca">
        <div class="form-grid">
            <div class="field"><label for="f-nou">Fișierul (cel mult <?= adm_e($limitaServer) ?>)</label><input type="file" id="f-nou" name="fisier_nou" required></div>
            <div class="field"><label for="f-nume">Numele arătat clientului (opțional)</label><input type="text" id="f-nume" name="nume" maxlength="255" placeholder="de pildă: Materialele workshopului"></div>
        </div>
        <label class="checkbox"><input type="checkbox" name="pentru_cumparatori" value="1" checked> Îl primesc și clienții care au cumpărat deja produsul</label>
        <p style="margin:12px 0 0;"><button class="btn" type="submit">Încarcă</button></p>
    </form>
    <details style="margin-top:16px;">
        <summary>Sau un fișier găzduit altundeva (o adresă https)</summary>
        <form method="post" action="<?= adm_e($actiune) ?>" style="margin-top:10px;">
            <?= \App\Support\AdminCsrf::camp() ?>
            <input type="hidden" name="actiune" value="adresa">
            <div class="form-grid">
                <div class="field"><label for="f-adresa">Adresa fișierului</label><input type="url" id="f-adresa" name="adresa" required placeholder="https://"></div>
                <div class="field"><label for="f-nume2">Numele arătat clientului</label><input type="text" id="f-nume2" name="nume" maxlength="255"></div>
            </div>
            <label class="checkbox"><input type="checkbox" name="pentru_cumparatori" value="1" checked> Îl primesc și clienții care au cumpărat deja produsul</label>
            <p class="muted" style="margin:8px 0 0;">Descărcarea trimite clientul la această adresă (se numără, dar oricine are adresa o poate deschide).</p>
            <p style="margin:12px 0 0;"><button class="btn btn-secondary" type="submit">Adaugă adresa</button></p>
        </form>
    </details>
<?php admin_componenta('sectiune-formular', ['id' => 'fisiere-nou', 'titlu' => 'Adaugă un fișier', 'continut' => (string) ob_get_clean()]); ?>

<?php ob_start(); ?>
    <form method="post" action="<?= adm_e($actiune) ?>" data-descarcari-limite>
        <?= \App\Support\AdminCsrf::camp() ?>
        <input type="hidden" name="actiune" value="limite">
        <div class="form-grid">
            <div class="field"><label for="f-limita">De câte ori se poate descărca fiecare fișier</label>
                <input type="text" inputmode="numeric" id="f-limita" name="limita" value="<?= $produs['descarcari_limita'] === null ? '' : (int) $produs['descarcari_limita'] ?>" placeholder="gol = oricât">
                <small class="muted">Pe bucată cumpărată (2 bucăți = de două ori mai multe).</small></div>
            <div class="field"><label for="f-zile">Linkul expiră după (zile)</label>
                <input type="text" inputmode="numeric" id="f-zile" name="zile" value="<?= $produs['descarcari_zile'] === null ? '' : (int) $produs['descarcari_zile'] ?>" placeholder="gol = nu expiră">
                <small class="muted">De la plată.</small></div>
        </div>
        <p class="muted" style="margin:8px 0 0;">Se aplică comenzilor de acum înainte. Pentru o comandă deja plătită: Comenzi → „Descărcări” → „Dă din nou”.</p>
        <p style="margin:12px 0 0;"><button class="btn" type="submit">Salvează</button></p>
    </form>
<?php admin_componenta('sectiune-formular', ['id' => 'fisiere-limite', 'titlu' => 'Limita și expirarea', 'continut' => (string) ob_get_clean()]); ?>
