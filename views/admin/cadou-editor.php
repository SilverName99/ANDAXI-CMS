<?php
/**
 * Marketing → Cadouri → un cadou (pluginul cadouri_checkout; App\Http\Controllers\CadouriController): numele, descrierea,
 * pragul, perioada, ordinea, poza (încărcată sau aleasă din galerie) și conținutul (produse din magazin, și ascunse sau
 * inactive, sau coduri din ERP cu numele lor), fiecare rând cu varianta lui opțională (mărimea: rândurile fără variantă intră
 * mereu, cele cu aceeași variantă sunt o mărime de ales), cu stocul fiecărui rând și previzualizarea cardului.
 *
 * @var array<string, mixed> $cadou
 * @var list<string> $erori
 * @var bool $disponibil
 * @var array<int, ?bool> $stocuri
 * @var list<string> $variantePeStoc mărimile cu stoc (doar la un cadou salvat, cu mărimi)
 * @var array<string, string> $texte textele blocului de pe site (CadouriCheckout::texte)
 * @var bool $erpStoc
 * @var list<array<string, mixed>> $produse
 * @var list<array{image_url: string, title: string}> $poze
 */
use App\Support\CadouriCheckout;

$c = array_merge(CadouriCheckout::nou(), is_array($cadou ?? null) ? $cadou : []);
$id = (int) ($c['id'] ?? 0);
$erori = is_array($erori ?? null) ? $erori : [];
$stocuri = is_array($stocuri ?? null) ? $stocuri : [];
$produse = is_array($produse ?? null) ? $produse : [];
$poze = is_array($poze ?? null) ? $poze : [];
$continut = array_values((array) ($c['continut'] ?? []));
$imagine = trim((string) ($c['imagine'] ?? ''));
$stare = $id > 0 ? CadouriCheckout::stareAdmin($c) : null;
// Trei rânduri goale în plus, ca formularul să meargă și fără JavaScript.
$randuri = array_merge($continut, array_fill(0, 3, ['tip' => 'produs', 'product_id' => null, 'cod_erp' => '', 'nume' => '', 'cantitate' => 1,
    'varianta' => '']));
$variante = CadouriCheckout::variante($c);
$variantePeStoc = is_array($variantePeStoc ?? null) ? $variantePeStoc : [];

admin_componenta('antet-pagina', [
    'titlu' => $id > 0 ? (string) $c['nume'] : 'Cadou nou',
    'nivel' => 1,
    'subtitlu' => $stare !== null
        ? CadouriCheckout::STARI[$stare] . ' · de la ' . CadouriCheckout::lei((float) $c['prag']) . ' · ' . CadouriCheckout::perioada($c)
        : 'Numele, pragul, poza și ce primește clientul.',
    'actiuni' => '<a class="btn btn-secondary" href="/admin/cadouri">Toate cadourile</a>',
]);
?>
<?php if (!$disponibil): ?>
<?php admin_componenta('mesaj', ['tip' => 'avertisment', 'titlu' => 'Tabelele cadourilor lipsesc',
    'text' => 'Rulează migrările (scripts/migreaza.php --aplica); până atunci cadoul nu se poate salva.']); ?>
<?php endif; ?>
<?php if ($erori !== []): ?>
<?php admin_componenta('mesaj', ['tip' => 'eroare', 'titlu' => 'Cadoul nu a fost salvat', 'text' => implode(' ', $erori)]); ?>
<?php endif; ?>
<style>
.cadou-editor .form-grid{grid-template-columns:repeat(2,minmax(0,1fr));}
.cadou-editor .cadou-lat{grid-column:1/-1;}
.cadou-editor .cadou-bifa{display:flex;gap:8px;align-items:flex-start;font-weight:500;}
.cadou-editor .cadou-bifa input{margin-top:3px;}
.cadou-editor .cadou-poze{display:grid;grid-template-columns:repeat(auto-fill,minmax(92px,1fr));gap:8px;max-height:300px;overflow:auto;padding:8px;border:1px solid #d1d5db;border-radius:8px;background:#fff;}
.cadou-editor .cadou-poze label{display:flex;flex-direction:column;gap:4px;padding:4px;border:2px solid transparent;border-radius:8px;cursor:pointer;font-size:11px;font-weight:400;line-height:1.2;word-break:break-word;}
.cadou-editor .cadou-poze label:has(input:checked){border-color:#2563eb;background:#eff6ff;}
.cadou-editor .cadou-poze img{width:100%;aspect-ratio:1/1;object-fit:cover;border-radius:6px;background:#f1f5f9;}
.cadou-editor .cadou-poze input{position:absolute;opacity:0;pointer-events:none;}
.cadou-editor .cadou-poza-acum{display:flex;gap:12px;align-items:center;}
.cadou-editor .cadou-poza-acum img{width:96px;height:72px;object-fit:cover;border-radius:8px;border:1px solid #e5e7eb;background:#f8fafc;}
.cadou-editor .cadou-continut{width:100%;border-collapse:collapse;}
.cadou-editor .cadou-continut th,.cadou-editor .cadou-continut td{padding:8px 6px;border-bottom:1px solid #eef2f7;text-align:left;vertical-align:middle;}
.cadou-editor .cadou-continut select,.cadou-editor .cadou-continut input{width:100%;min-width:0;}
.cadou-editor .cadou-continut input[type=number]{max-width:80px;}
.cadou-editor .cadou-stoc{display:inline-block;margin-top:4px;font-size:12px;}
.cadou-editor .cadou-continut tr[hidden]{display:none;}
@media (max-width: 760px){
    .cadou-editor .form-grid{grid-template-columns:minmax(0,1fr);}
    .cadou-editor .cadou-continut thead{display:none;}
    .cadou-editor .cadou-continut tr{display:grid;grid-template-columns:1fr 1fr;gap:6px;padding:8px 0;border-bottom:1px solid #e5e7eb;}
    .cadou-editor .cadou-continut td{border:0;padding:0;}
}
</style>
<form method="post" action="/admin/cadouri/salveaza" class="cadou-editor" id="cadou-formular" enctype="multipart/form-data">
    <?= \App\Support\AdminCsrf::camp() ?>
    <input type="hidden" name="id" value="<?= $id ?>">

<?php ob_start(); ?>
    <div class="form-grid">
        <div class="field">
            <label for="cadou-nume">Numele cadoului</label>
            <input type="text" id="cadou-nume" name="nume" maxlength="<?= CadouriCheckout::MAX_NUME ?>" required value="<?= adm_e((string) $c['nume']) ?>" placeholder="ex: Set mostre demo">
        </div>
        <div class="field">
            <label for="cadou-prag">Se deblochează de la (lei)</label>
            <input type="text" inputmode="decimal" id="cadou-prag" name="prag" required value="<?= adm_e(number_format((float) $c['prag'], 2, '.', '')) ?>" placeholder="ex: 150">
            <small class="muted">Valoarea produselor din coș, cu TVA, după cupon și reduceri, fără transport.</small>
        </div>
        <div class="field cadou-lat">
            <label for="cadou-descriere">Descriere scurtă</label>
            <textarea id="cadou-descriere" name="descriere" rows="2" maxlength="<?= CadouriCheckout::MAX_DESCRIERE ?>" placeholder="ex: Trei mostre din cele mai noi ceaiuri"><?= adm_e((string) $c['descriere']) ?></textarea>
        </div>
        <div class="field">
            <label for="cadou-de">Valabil de la (opțional)</label>
            <input type="datetime-local" id="cadou-de" name="valabil_de" value="<?= adm_e(CadouriCheckout::pentruCamp($c['valabil_de'])) ?>">
        </div>
        <div class="field">
            <label for="cadou-pana">Valabil până la (opțional)</label>
            <input type="datetime-local" id="cadou-pana" name="valabil_pana" value="<?= adm_e(CadouriCheckout::pentruCamp($c['valabil_pana'])) ?>">
        </div>
        <div class="field">
            <label for="cadou-ordine">Ordinea în listă</label>
            <input type="number" id="cadou-ordine" name="ordine" step="1" value="<?= (int) $c['ordine'] ?>">
            <small class="muted">Mai mic = mai în față.</small>
        </div>
        <div class="field">
            <label class="cadou-bifa"><input type="checkbox" name="activ" value="1"<?= (int) $c['activ'] === 1 ? ' checked' : '' ?>>
                <span>Activ: clienții îl văd în coș (în perioada aleasă, dacă e una).</span></label>
            <small class="muted">Ora României. Fără perioadă, cadoul e valabil oricând cât e activ.</small>
        </div>
    </div>
<?php admin_componenta('sectiune-formular', ['id' => 'cadou-date', 'titlu' => 'Cadoul', 'continut' => (string) ob_get_clean()]); ?>

<?php ob_start(); ?>
    <div class="cadou-poza-acum">
        <img src="<?= adm_e($imagine !== '' ? $imagine : '/assets/img/product-placeholder.svg') ?>" alt="" data-cadou-poza-acum>
        <div>
            <label for="cadou-fisier">Încarcă o poză</label>
            <input type="file" id="cadou-fisier" name="imagine_fisier" accept=".jpg,.jpeg,.png,.webp,.gif">
            <small class="muted" style="display:block;">Intră și în galerie. Fără poză, cardul ia poza primului produs.</small>
        </div>
    </div>
    <div class="field" style="margin-top:12px;">
        <span>Sau alege din galerie</span>
        <div class="cadou-poze" data-cadou-poze>
            <label><input type="radio" name="imagine" value=""<?= $imagine === '' ? ' checked' : '' ?>><img src="/assets/img/product-placeholder.svg" alt="">Fără poză</label>
            <?php $gasita = $imagine === ''; ?>
            <?php foreach ($poze as $p): ?>
                <?php $gasita = $gasita || $p['image_url'] === $imagine; ?>
                <label><input type="radio" name="imagine" value="<?= adm_e($p['image_url']) ?>"<?= $p['image_url'] === $imagine ? ' checked' : '' ?>><img src="<?= adm_e($p['image_url']) ?>" alt="" loading="lazy"><?= adm_e($p['title'] !== '' ? $p['title'] : basename($p['image_url'])) ?></label>
            <?php endforeach; ?>
            <?php if (!$gasita): ?>
                <label><input type="radio" name="imagine" value="<?= adm_e($imagine) ?>" checked><img src="<?= adm_e($imagine) ?>" alt="">Poza de acum</label>
            <?php endif; ?>
        </div>
    </div>
<?php admin_componenta('sectiune-formular', ['id' => 'cadou-poza', 'titlu' => 'Poza', 'continut' => (string) ob_get_clean()]); ?>

<?php ob_start(); ?>
    <p class="muted" style="margin:0 0 10px;">Produse din magazin (și cele ascunse sau inactive: nu au nevoie de pagină pe site) sau coduri din ERP, scrise de mână,
        cu numele de pe comandă. Fiecare intră pe comandă ca o linie la preț 0, cu „(Cadou)” în nume.
        <?= $erpStoc ? 'Stocul se citește din ERP.' : 'Stocul din ERP nu e pornit: un cod din ERP are stoc necunoscut, deci cadoul lui nu se afișează.' ?></p>
    <p class="muted" style="margin:0 0 10px;"><strong>Mărimi:</strong> un rând fără variantă intră mereu în cadou. Rândurile cu aceeași variantă
        (de exemplu „23-26”) sunt o mărime: clientul alege una și primește toate rândurile ei. Se oferă doar mărimile cu stoc;
        fără nicio mărime cu stoc, cadoul nu se afișează.</p>
<?php if ($id > 0 && $variante !== []): ?>
    <p style="margin:0 0 10px;" data-cadou-marimi-stoc>Mărimi pe site acum:
        <?= $variantePeStoc !== [] ? '<strong>' . adm_e(implode(', ', $variantePeStoc)) . '</strong>' : '<span class="adm-stare adm-stare--oprit">niciuna cu stoc — cadoul nu se afișează</span>' ?>
        <?php $faraStocMarimi = array_values(array_diff($variante, $variantePeStoc)); ?>
        <?php if ($variantePeStoc !== [] && $faraStocMarimi !== []): ?>
            · fără stoc: <?= adm_e(implode(', ', $faraStocMarimi)) ?>
        <?php endif; ?>
    </p>
<?php endif; ?>
    <table class="cadou-continut" data-cadou-continut>
        <thead><tr><th style="width:120px;">Fel</th><th>Produsul din magazin</th><th>Cod ERP</th><th>Nume (pentru codul ERP)</th><th style="width:120px;">Variantă (mărime)</th><th style="width:90px;">Cantitate</th></tr></thead>
        <tbody>
        <?php foreach ($randuri as $i => $a): ?>
            <?php
            $tip = (string) ($a['tip'] ?? 'produs') === 'erp' ? 'erp' : 'produs';
            $idRand = (int) ($a['id'] ?? 0);
            $stoc = $idRand > 0 && array_key_exists($idRand, $stocuri) ? $stocuri[$idRand] : 'fara';
            ?>
            <tr data-cadou-rand>
                <td>
                    <select name="continut_tip[]" aria-label="Felul rândului <?= $i + 1 ?>" data-cadou-tip>
                        <option value="produs"<?= $tip === 'produs' ? ' selected' : '' ?>>Din magazin</option>
                        <option value="erp"<?= $tip === 'erp' ? ' selected' : '' ?>>Cod ERP</option>
                    </select>
                </td>
                <td data-cadou-camp="produs">
                    <select name="continut_produs[]" aria-label="Produsul rândului <?= $i + 1 ?>">
                        <option value="">— alege —</option>
                        <?php foreach ($produse as $p): ?>
                            <?php
                            $semne = [];
                            if ((int) $p['is_active'] !== 1) {
                                $semne[] = 'inactiv';
                            }
                            if ((int) $p['out_of_stock'] === 1) {
                                $semne[] = 'epuizat';
                            }
                            ?>
                            <option value="<?= (int) $p['id'] ?>"<?= $tip === 'produs' && (int) ($a['product_id'] ?? 0) === (int) $p['id'] ? ' selected' : '' ?>><?= adm_e((string) $p['name'] . (trim((string) $p['sku']) !== '' ? ' · ' . $p['sku'] : '') . ($semne !== [] ? ' (' . implode(', ', $semne) . ')' : '')) ?></option>
                        <?php endforeach; ?>
                    </select>
                </td>
                <td data-cadou-camp="erp"><input type="text" name="continut_cod[]" maxlength="64" value="<?= adm_e($tip === 'erp' ? (string) ($a['cod_erp'] ?? '') : '') ?>" placeholder="ex: DEMO-SET-01" aria-label="Codul ERP al rândului <?= $i + 1 ?>" spellcheck="false"></td>
                <td data-cadou-camp="erp"><input type="text" name="continut_nume[]" maxlength="180" value="<?= adm_e($tip === 'erp' ? (string) ($a['nume_scris'] ?? $a['nume'] ?? '') : '') ?>" placeholder="ex: Set mostre demo" aria-label="Numele rândului <?= $i + 1 ?>"></td>
                <td><input type="text" name="continut_varianta[]" maxlength="<?= CadouriCheckout::MAX_VARIANTA ?>" value="<?= adm_e((string) ($a['varianta'] ?? '')) ?>" placeholder="ex: 23-26" aria-label="Varianta (mărimea) rândului <?= $i + 1 ?>" spellcheck="false"></td>
                <td>
                    <input type="number" name="continut_cantitate[]" min="1" max="99" step="1" value="<?= max(1, (int) ($a['cantitate'] ?? 1)) ?>" aria-label="Cantitatea rândului <?= $i + 1 ?>">
                    <?php if ($stoc === true): ?>
                        <span class="cadou-stoc adm-stare adm-stare--ok" data-cadou-stoc="da">în stoc</span>
                    <?php elseif ($stoc === false): ?>
                        <span class="cadou-stoc adm-stare adm-stare--oprit" data-cadou-stoc="nu">fără stoc — nu se afișează</span>
                    <?php elseif ($stoc === null): ?>
                        <span class="cadou-stoc adm-stare adm-stare--programat" data-cadou-stoc="necunoscut">stoc necunoscut — nu se afișează</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <button type="button" class="btn btn-secondary" style="margin-top:10px;" data-cadou-adauga hidden>Adaugă un rând</button>
    <small class="muted" style="display:block;margin-top:6px;">Cel mult <?= CadouriCheckout::MAX_CONTINUT ?> produse. Un rând lăsat gol nu se salvează.</small>
<?php admin_componenta('sectiune-formular', ['id' => 'cadou-continut', 'titlu' => 'Ce conține', 'continut' => (string) ob_get_clean()]); ?>

<?php if ($id > 0 && $continut !== []): ?>
<?php ob_start(); ?>
<?php $pragPrevizualizare = round(max(0.0, (float) $c['prag']), 2); ?>
    <p class="muted" style="margin:0 0 10px;">Cardul în coș: deblocat<?= $pragPrevizualizare > 0 ? ' și blocat, cum îl vede un client cu coșul gol' : '' ?>. Salvează ca să vezi schimbările.</p>
    <div style="max-width:420px;" data-cadou-previzualizare>
<?php
    $carduri = [array_merge($c, ['deblocat' => true, 'lipsa' => 0.0])];
    if ($pragPrevizualizare > 0) {
        $carduri[] = array_merge($c, ['id' => -1, 'deblocat' => false, 'lipsa' => $pragPrevizualizare]);
    }
    echo \App\Support\View::fragment('site/components/cadouri', ['stareCadouri' => ['baza' => 0.0, 'cadouri' => $carduri, 'ales' => 0,
        'mesaj' => null, 'jeton' => '', 'texte' => is_array($texte ?? null) ? $texte : []], 'modCadouri' => 'previzualizare']);
?>
    </div>
<?php admin_componenta('sectiune-formular', ['id' => 'cadou-card', 'titlu' => 'Previzualizare', 'continut' => (string) ob_get_clean()]); ?>
<?php endif; ?>

    <div style="display:flex;gap:10px;flex-wrap:wrap;margin:16px 0;">
        <button class="btn" type="submit">Salvează cadoul</button>
        <a class="btn btn-light" href="/admin/cadouri">Renunță</a>
    </div>
</form>
<?php if ($id > 0): ?>
<form method="post" action="/admin/cadouri/<?= $id ?>/sterge" onsubmit="return confirm(<?= adm_e((string) json_encode('Ștergi cadoul „' . (string) $c['nume'] . '”? Comenzile plasate cu el își păstrează liniile.', JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE)) ?>);">
    <?= \App\Support\AdminCsrf::camp() ?>
    <button class="btn btn-secondary" type="submit">Șterge cadoul</button>
</form>
<?php endif; ?>
<script>
(function () {
    var form = document.getElementById('cadou-formular');
    if (!form) { return; }
    var tabel = form.querySelector('[data-cadou-continut] tbody');
    // Fiecare rând arată doar câmpurile felului ales (produs din magazin sau cod ERP).
    function arata(rand) {
        var tip = rand.querySelector('[data-cadou-tip]').value;
        rand.querySelectorAll('[data-cadou-camp]').forEach(function (td) {
            var activ = td.getAttribute('data-cadou-camp') === tip;
            td.style.visibility = activ ? '' : 'hidden';
        });
    }
    tabel.querySelectorAll('[data-cadou-rand]').forEach(arata);
    tabel.addEventListener('change', function (e) {
        if (e.target && e.target.matches('[data-cadou-tip]')) { arata(e.target.closest('[data-cadou-rand]')); }
    });
    // Rândurile goale de la coadă: unul vizibil, restul la „Adaugă un rând”.
    var randuri = Array.prototype.slice.call(tabel.querySelectorAll('[data-cadou-rand]'));
    var gol = function (r) {
        return !r.querySelector('select[name="continut_produs[]"]').value && !r.querySelector('input[name="continut_cod[]"]').value.trim()
            && !r.querySelector('input[name="continut_nume[]"]').value.trim() && !r.querySelector('input[name="continut_varianta[]"]').value.trim();
    };
    var goale = randuri.filter(gol);
    var adauga = form.querySelector('[data-cadou-adauga]');
    goale.slice(goale.length === randuri.length ? 1 : 0).forEach(function (r) { r.hidden = true; });
    adauga.hidden = false;
    adauga.addEventListener('click', function () {
        var ascuns = randuri.filter(function (r) { return r.hidden; })[0];
        if (ascuns) { ascuns.hidden = false; return; }
        var copie = randuri[randuri.length - 1].cloneNode(true);
        copie.querySelectorAll('input[type=text]').forEach(function (i) { i.value = ''; });
        copie.querySelectorAll('select').forEach(function (s) { s.selectedIndex = 0; });
        copie.querySelector('input[type=number]').value = '1';
        copie.querySelectorAll('.cadou-stoc').forEach(function (s) { s.remove(); });
        tabel.appendChild(copie);
        randuri.push(copie);
        arata(copie);
    });
    // Poza aleasă din galerie se vede sus.
    var acum = form.querySelector('[data-cadou-poza-acum]');
    form.querySelectorAll('[data-cadou-poze] input[type=radio]').forEach(function (r) {
        r.addEventListener('change', function () { acum.src = r.value || '/assets/img/product-placeholder.svg'; });
    });
})();
</script>
