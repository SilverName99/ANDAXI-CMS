<?php
require_once __DIR__ . '/componente/_incarca.php';
// Pagina „Pluginuri” (PluginuriController::lista; docs/PLUGINURI.md, „Pagina Pluginuri”): toate pluginurile de vânzare, pe
// categorii, cu starea și prețul lor, și abonamentul site-ului. Singura pagină unde clientul vede și pluginurile pe care nu
// le are (excepția hotărâtă de proprietar); niciodată uneltele interne. Textele de la CRM (denumirea abonamentului, adresa)
// trec toate prin adm_e.
use App\Support\PaginaPluginuri;

$categorii = is_array($categorii ?? null) ? $categorii : [];
$crm = is_array($crm ?? null) ? $crm : null;
$email = (string) ($email ?? PaginaPluginuri::EMAIL_ANDAXI);
$date = $crm['date'] ?? null;
$preturi = is_array($date['preturi'] ?? null) ? $date['preturi'] : null;
$abonament = is_array($date['abonament'] ?? null) ? $date['abonament'] : null;
$reduceri = is_array($preturi['reduceri'] ?? null) ? $preturi['reduceri'] : null;
$mailto = 'mailto:' . str_replace('%40', '@', rawurlencode($email));
$total = 0;
$active = 0;
foreach ($categorii as $categorie) {
    $total += count($categorie['pluginuri']);
    $active += (int) $categorie['active'];
}
$etichetaPerioada = ['lunar' => 'pe lună', 'sase_luni' => 'la 6 luni', 'anual' => 'pe an'];
$etichetaReducere = ['sase_luni' => 'pentru plata la 6 luni', 'anual' => 'pentru plata anuală'];
$pastile = [
    'activ' => ['adm-stare--trimis', 'Activ'],
    'se_opreste' => ['adm-stare--programat', 'Se oprește'],
    'disponibil' => ['', 'Disponibil'],
    'cerut' => ['adm-stare--se-trimite', 'Cerut'],
];

admin_componenta('antet-pagina', [
    'titlu' => 'Pluginuri',
    'nivel' => 1,
    'id' => 'pluginuri-antet',
    'subtitlu' => 'Tot ce poate face site-ul tău. Pluginurile active sunt incluse în abonament; pe celelalte le poți cere oricând.',
]);
?>
<section class="adm-pluginuri-abonament" id="pluginuri-abonament" aria-labelledby="pluginuri-abonament-titlu">
    <h2 class="adm-pluginuri-abonament__titlu" id="pluginuri-abonament-titlu">Abonamentul tău</h2>
    <?php if ($abonament !== null): ?>
        <ul class="adm-pluginuri-abonament__date">
            <li>Abonament: <strong><?= adm_e($abonament['denumire']) ?></strong>
                <?php if ($abonament['stare'] === 'suspendat'): ?>
                    <span class="adm-stare adm-stare--programat">Suspendat</span>
                <?php elseif ($abonament['stare'] === 'anulat'): ?>
                    <span class="adm-stare adm-stare--oprit">Încheiat</span>
                <?php endif; ?>
            </li>
            <li>Plătești: <strong><?= adm_e(PaginaPluginuri::euro($abonament['valoare']) . ' ' . ($etichetaPerioada[$abonament['perioada']] ?? '')) ?></strong> (fără TVA)</li>
            <?php if ((int) $abonament['luni'] > 1): ?>
                <li>Pe lună: <strong><?= adm_e(PaginaPluginuri::euro($abonament['echivalent_lunar'])) ?></strong></li>
                <?php if ($reduceri !== null && ($reduceri[$abonament['perioada']] ?? null) !== null): ?>
                    <li>Reducere: <?= adm_e(PaginaPluginuri::procent($reduceri[$abonament['perioada']]) . ' ' . ($etichetaReducere[$abonament['perioada']] ?? '')) ?></li>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (($abonament['urmatoarea_plata'] ?? null) !== null && ($zi = \App\Support\AbonamentCrm::dataZi((string) $abonament['urmatoarea_plata'])) !== null): ?>
                <li>Următoarea plată: <strong><?= adm_e(PaginaPluginuri::data($zi)) ?></strong></li>
            <?php endif; ?>
        </ul>
    <?php else: ?>
        <p class="adm-pluginuri-abonament__text">Detaliile abonamentului nu sunt încă aici. Pentru întrebări, scrie-ne la <a href="<?= adm_e($mailto) ?>"><?= adm_e($email) ?></a>.</p>
    <?php endif; ?>
    <?php if (is_int($preturi['baza_lunar'] ?? null)): ?>
        <p class="adm-pluginuri-abonament__text">Abonamentul acoperă găzduirea și mentenanța site-ului: <?= adm_e(PaginaPluginuri::bani($preturi['baza_lunar'] * 100)) ?> pe lună pentru site, plus prețul fiecărui plugin activ.<?php if ($reduceri !== null && ($reduceri['sase_luni'] ?? null) !== null && ($reduceri['anual'] ?? null) !== null): ?> Plătind la 6 luni ai <?= adm_e(PaginaPluginuri::procent($reduceri['sase_luni'])) ?> reducere, iar plătind anual ai <?= adm_e(PaginaPluginuri::procent($reduceri['anual'])) ?> reducere.<?php endif; ?></p>
    <?php else: ?>
        <p class="adm-pluginuri-abonament__text">Abonamentul acoperă găzduirea și mentenanța site-ului. Fiecare plugin activ adaugă prețul lui pe lună.</p>
    <?php endif; ?>
    <p class="adm-pluginuri-abonament__subsol">
        Ai <?= adm_e(PaginaPluginuri::numar($active, 'plugin activ', 'pluginuri active')) ?> din <?= (int) $total ?>.
        <?php if ($crm !== null && ($preluat = strtotime((string) $crm['preluat_la'])) !== false): ?>
            Date de la ANDAXI, actualizate pe <?= adm_e(PaginaPluginuri::dataOra($preluat)) ?>.
        <?php endif; ?>
    </p>
    <?php if ($preturi !== null): ?>
        <p class="adm-pluginuri-abonament__nota">Prețuri în euro pe lună, fără TVA.</p>
    <?php endif; ?>
</section>

<nav class="adm-pluginuri-salturi" aria-label="Categoriile pluginurilor">
    <ul>
        <?php foreach ($categorii as $categorie): ?>
            <li><a href="#categorie-<?= adm_e($categorie['cheie']) ?>"><?= adm_e($categorie['nume']) ?></a></li>
        <?php endforeach; ?>
    </ul>
</nav>

<?php foreach ($categorii as $categorie): ?>
    <section class="adm-pluginuri-categorie" id="categorie-<?= adm_e($categorie['cheie']) ?>" aria-labelledby="categorie-<?= adm_e($categorie['cheie']) ?>-titlu">
        <header class="adm-pluginuri-categorie__antet">
            <h2 class="adm-pluginuri-categorie__titlu" id="categorie-<?= adm_e($categorie['cheie']) ?>-titlu"><?= adm_e($categorie['nume']) ?></h2>
            <p class="adm-pluginuri-categorie__numar"><?= (int) $categorie['active'] ?> <?= (int) $categorie['active'] === 1 ? 'activ' : 'active' ?> din <?= count($categorie['pluginuri']) ?></p>
        </header>
        <div class="adm-pluginuri-grila">
            <?php foreach ($categorie['pluginuri'] as $plugin): ?>
                <?php
                [$clasaPastila, $textPastila] = $pastile[$plugin['stare']] ?? $pastile['disponibil'];
                if ($plugin['stare'] === 'se_opreste' && $plugin['din'] !== null) {
                    // `din` e ziua din care pluginul e în „se oprește” (Plugins::seOpresteDin), deci „din”, ca în Abonamentul tău.
                    $textPastila = 'Se oprește din ' . PaginaPluginuri::data((int) $plugin['din']);
                }
                $adresa = '/admin/pluginuri/' . $plugin['cheie'];
                ?>
                <article class="adm-plugin" data-plugin="<?= adm_e($plugin['cheie']) ?>" data-stare="<?= adm_e($plugin['stare']) ?>"<?= $plugin['pret'] !== null ? ' data-pret="' . (int) $plugin['pret'] . '"' : '' ?>>
                    <h3 class="adm-plugin__nume"><?= adm_e($plugin['nume']) ?></h3>
                    <p class="adm-plugin__scurt"><?= adm_e($plugin['scurt']) ?></p>
                    <div class="adm-plugin__jos">
                        <span class="adm-plugin__pret"><?= adm_e($plugin['pret'] === null ? 'Preț la cerere' : ($plugin['pret'] === 0 ? 'Inclus' : PaginaPluginuri::bani($plugin['pret'] * 100) . '/lună')) ?></span>
                        <span class="adm-stare<?= $clasaPastila !== '' ? ' ' . $clasaPastila : '' ?>"><?= adm_e($textPastila) ?></span>
                    </div>
                    <a class="adm-plugin__detalii" href="<?= adm_e($adresa) ?>" data-adm-panou="plugin-detaliu" data-adm-panou-sursa="<?= adm_e($adresa) ?>">Vezi detalii<span class="adm-ascuns">: <?= adm_e($plugin['nume']) ?></span></a>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
<?php endforeach; ?>

<?php admin_componenta('panou-lateral', ['mod' => 'sertar', 'id' => 'plugin-detaliu', 'titlu' => 'Despre plugin', 'continut' => '']); ?>
<script src="/assets/js/admin/pluginuri.js?v=<?= (int) (@filemtime(\App\Support\Paths::public('assets/js/admin/pluginuri.js')) ?: 1) ?>" defer></script>
