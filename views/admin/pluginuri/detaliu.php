<?php
require_once __DIR__ . '/../componente/_incarca.php';
// Detaliile unui plugin (PluginuriController::detaliu): aceeași vedere pentru pagina întreagă (/admin/pluginuri/{cheie}) și
// pentru corpul sertarului de pe /admin/pluginuri (layout-ul admin/fragment). Doar pe pagina întreagă: linkul înapoi (mesajele
// după o cerere le pune cadrul). Textele de la CRM (adresa) trec prin adm_e; adresa de email e validată de AbonamentCrm.
use App\Support\AbonamentCrm;
use App\Support\AdminCsrf;
use App\Support\AppUrl;
use App\Support\PaginaPluginuri;

$plugin = (array) ($plugin ?? []);
$necesare = is_array($necesare ?? null) ? $necesare : [];
$imagini = is_array($imagini ?? null) ? $imagini : [];
$crm = is_array($crm ?? null) ? $crm : null;
$crmConfigurat = !empty($crmConfigurat);
$email = (string) ($email ?? PaginaPluginuri::EMAIL_ANDAXI);
$complet = !empty($complet);
$cheie = (string) $plugin['cheie'];
$nume = (string) $plugin['nume'];
$pret = $plugin['pret'];
$preturi = is_array($crm['date']['preturi'] ?? null) ? $crm['date']['preturi'] : null;
$reduceri = is_array($preturi['reduceri'] ?? null) ? $preturi['reduceri'] : null;
$abonament = is_array($crm['date']['abonament'] ?? null) ? $crm['date']['abonament'] : null;
$idForm = 'plugin-cerere-' . $cheie;
$gazda = (string) (parse_url(AppUrl::base(), PHP_URL_HOST) ?: '');
// Subiectul emailului după ce cere clientul: un plugin nou sau păstrarea unuia care se oprește.
$subiect = ($plugin['stare'] === 'se_opreste' ? 'Vreau să păstrez pluginul ' : 'Vreau pluginul ') . $nume . ' pe ' . $gazda;
$mailto = 'mailto:' . str_replace('%40', '@', rawurlencode($email)) . '?subject=' . rawurlencode($subiect);
$pastile = [
    'activ' => ['adm-stare--trimis', 'Activ'],
    'se_opreste' => ['adm-stare--programat', 'Se oprește'],
    'disponibil' => ['', 'Disponibil'],
    'cerut' => ['adm-stare--se-trimite', 'Cerut'],
];
[$clasaPastila, $textPastila] = $pastile[$plugin['stare']] ?? $pastile['disponibil'];
$dataOprire = $plugin['din'] !== null ? PaginaPluginuri::data((int) $plugin['din']) : null;
// `din` e ziua din care pluginul e în „se oprește” (Plugins::seOpresteDin), nu o zi viitoare: „Se oprește din <data>”, ca în
// Abonamentul tău.
if ($plugin['stare'] === 'se_opreste' && $dataOprire !== null) {
    $textPastila = 'Se oprește din ' . $dataOprire;
}
$pretLunar = static fn (?int $p): string => $p === null ? '' : PaginaPluginuri::bani($p * 100) . '/lună';
// „Are nevoie și de”: numele (cu prețul, dacă îl știm); o listă „cel puțin unul dintre” ca „una dintre: A, B sau C”.
$listaNume = static function (array $nume): string {
    if (count($nume) <= 1) {
        return implode('', $nume);
    }
    $ultimul = array_pop($nume);
    return implode(', ', $nume) . ' sau ' . $ultimul;
};
$bucatiNecesare = [];
$sumaNecesare = 0;
$toatePreturile = $pret !== null;
foreach ($necesare as $necesar) {
    $toatePreturile = $toatePreturile && $necesar['pret'] !== null;
    $sumaNecesare += (int) ($necesar['pret'] ?? 0);
    if ($necesar['tip'] === 'una_dintre') {
        $bucatiNecesare[] = 'una dintre: ' . $listaNume(array_column($necesar['variante'], 'nume'))
            . ($necesar['pret'] !== null ? ' (de la ' . $pretLunar($necesar['pret']) . ')' : '');
    } else {
        $bucatiNecesare[] = $necesar['nume'] . ($necesar['pret'] !== null ? ' (' . $pretLunar($necesar['pret']) . ')' : '');
    }
}
// „Cât costă”: perioadele cu reducere (regula R), după abonamentul ales; fără abonament, amândouă.
$perioade = [];
if ($pret !== null && $pret > 0 && $reduceri !== null) {
    $alese = $abonament === null ? ['sase_luni', 'anual'] : array_intersect([$abonament['perioada']], ['sase_luni', 'anual']);
    foreach ($alese as $perioada) {
        if (($reduceri[$perioada] ?? null) === null) {
            continue;
        }
        $suma = PaginaPluginuri::sumaPerioada($pret, PaginaPluginuri::LUNI[$perioada], $reduceri[$perioada]);
        $perioade[] = $perioada === 'sase_luni'
            ? 'Cu plata la 6 luni: ' . PaginaPluginuri::bani($suma['total']) . ' la 6 luni (' . PaginaPluginuri::bani($suma['lunar']) . '/lună).'
            : 'Cu plata anuală: ' . PaginaPluginuri::bani($suma['total']) . ' pe an (' . PaginaPluginuri::bani($suma['lunar']) . '/lună).';
    }
}
$poateCere = in_array($plugin['stare'], ['disponibil', 'se_opreste'], true);
$tip = $plugin['stare'] === 'se_opreste' ? 'pastrare' : 'activare';
?>
<div class="adm-plugin-detaliu<?= $complet ? ' adm-plugin-detaliu--pagina' : '' ?>" data-plugin-detaliu="<?= adm_e($cheie) ?>">
    <?php if ($complet): ?>
        <p class="adm-plugin-detaliu__inapoi"><a href="/admin/pluginuri">← Toate pluginurile</a></p>
    <?php endif; ?>
    <header class="adm-plugin-detaliu__antet">
        <h2 class="adm-plugin-detaliu__nume"><?= adm_e($nume) ?></h2>
        <p class="adm-plugin-detaliu__categorie"><?= adm_e($plugin['categorie_nume']) ?></p>
        <span class="adm-stare<?= $clasaPastila !== '' ? ' ' . $clasaPastila : '' ?>"><?= adm_e($textPastila) ?></span>
    </header>

    <?php if ($imagini !== []): ?>
        <div class="adm-plugin-galerie">
            <?php foreach ($imagini as $imagine): ?>
                <figure>
                    <a href="<?= adm_e($imagine['url']) ?>" target="_blank" rel="noopener"><img src="<?= adm_e($imagine['url']) ?>" loading="lazy" width="1200" height="750" alt="<?= adm_e($imagine['titlu']) ?>"></a>
                    <figcaption><?= adm_e($imagine['titlu']) ?></figcaption>
                </figure>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <section class="adm-plugin-detaliu__parte">
        <h3>Pe scurt</h3>
        <p><?= adm_e($plugin['scurt']) ?></p>
    </section>
    <section class="adm-plugin-detaliu__parte">
        <h3>Ce poți face</h3>
        <ul>
            <?php foreach ($plugin['ce_poti_face'] as $rand): ?>
                <li><?= adm_e($rand) ?></li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php if ($bucatiNecesare !== []): ?>
        <section class="adm-plugin-detaliu__parte">
            <h3>Are nevoie și de</h3>
            <p><?= adm_e(implode(', ', $bucatiNecesare)) ?></p>
        </section>
    <?php endif; ?>
    <section class="adm-plugin-detaliu__parte">
        <h3>Cât costă</h3>
        <?php if ($pret === null): ?>
            <p>Prețul îl afli de la noi.</p>
        <?php elseif ($pret === 0): ?>
            <p>Inclus în abonament, fără cost în plus.</p>
        <?php else: ?>
            <p><?= adm_e($pretLunar($pret)) ?> la plata lunară.</p>
            <?php foreach ($perioade as $linie): ?>
                <p><?= adm_e($linie) ?></p>
            <?php endforeach; ?>
        <?php endif; ?>
        <?php if ($necesare !== [] && $toatePreturile): ?>
            <p><strong>În total: +<?= adm_e(PaginaPluginuri::bani(((int) $pret + $sumaNecesare) * 100)) ?>/lună.</strong></p>
        <?php endif; ?>
        <?php if ($preturi !== null): ?>
            <p class="adm-plugin-detaliu__nota">Prețuri în euro, fără TVA.</p>
        <?php endif; ?>
    </section>

    <section class="adm-plugin-detaliu__actiune" aria-label="Ce poți face mai departe">
        <?php if ($plugin['stare'] === 'activ'): ?>
            <p>Pluginul e activ pe site-ul tău.</p>
        <?php elseif ($plugin['stare'] === 'cerut'): ?>
            <p>Ai cerut acest plugin pe <?= adm_e(PaginaPluginuri::data((int) ($plugin['cerut_la'] ?? time()))) ?>. Te contactăm în curând.</p>
        <?php else: ?>
            <?php if ($plugin['stare'] === 'se_opreste'): ?>
                <p>Pluginul se oprește<?= $dataOprire !== null ? ' din ' . adm_e($dataOprire) : '' ?>: merge încă, dar nu mai pornește nimic nou. Dacă vrei să-l păstrezi, spune-ne.</p>
            <?php endif; ?>
            <?php if ($poateCere && $crmConfigurat): ?>
                <form method="post" action="/admin/pluginuri/cere" class="adm-plugin-cerere">
                    <?= AdminCsrf::camp() ?>
                    <input type="hidden" name="plugin" value="<?= adm_e($cheie) ?>">
                    <input type="hidden" name="tip" value="<?= adm_e($tip) ?>">
                    <label for="<?= adm_e($idForm) ?>">Mesaj pentru noi (opțional)</label>
                    <textarea id="<?= adm_e($idForm) ?>" name="mesaj" maxlength="<?= AbonamentCrm::MESAJ_MAXIM ?>" rows="3" placeholder="De exemplu: de când l-ai vrea pornit"></textarea>
                    <button type="submit" class="btn btn-primary"><?= $tip === 'pastrare' ? 'Vreau să-l păstrez' : 'Vreau acest plugin' ?></button>
                    <p class="adm-plugin-detaliu__nota">Te contactăm pentru detalii. Nu pornim nimic și nu plătești nimic fără acordul tău.</p>
                    <p class="adm-plugin-detaliu__nota">Dacă cererea nu pleacă, scrie-ne la <a href="<?= adm_e($mailto) ?>"><?= adm_e($email) ?></a>.</p>
                </form>
            <?php elseif ($poateCere): ?>
                <p><?= $tip === 'pastrare' ? 'Ca să-l păstrezi' : 'Ca să ceri acest plugin' ?>, scrie-ne la <a href="<?= adm_e('mailto:' . str_replace('%40', '@', rawurlencode($email))) ?>"><?= adm_e($email) ?></a>.</p>
                <p><a class="btn btn-primary" href="<?= adm_e($mailto) ?>">Scrie-ne un email</a></p>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>
