<?php
/**
 * Marketing → Cadouri (pluginul cadouri_checkout; App\Http\Controllers\CadouriController, App\Support\CadouriCheckout): lista
 * cadourilor, cu starea, pragul, conținutul și stocul fiecăruia (la un cadou cu mărimi, mărimile cu stoc), previzualizarea
 * cardurilor cum le vede clientul în coș și „Texte”: textele blocului de pe site (gol = textul de azi).
 *
 * @var bool $disponibil
 * @var list<array<string, mixed>> $cadouri
 * @var array<int, ?bool> $stocuri
 * @var ?float $valoarePrevizualizare
 * @var ?array<string, mixed> $previzualizare
 * @var array<string, string> $texte
 * @var array<int, list<string>> $variantePeStoc
 */
use App\Support\CadouriCheckout;

$cadouri = is_array($cadouri ?? null) ? $cadouri : [];
$stocuri = is_array($stocuri ?? null) ? $stocuri : [];
$texte = CadouriCheckout::texteDin(is_array($texte ?? null) ? $texte : []);
$variantePeStoc = is_array($variantePeStoc ?? null) ? $variantePeStoc : [];
admin_componenta('antet-pagina', [
    'titlu' => 'Cadouri',
    'nivel' => 1,
    'subtitlu' => 'Cadouri pe care clientul le alege în coș și în checkout, când comanda trece de pragul fiecăruia.',
    'ajutor' => [
        'Pragul se socotește pe produsele din coș cu TVA, după cupon și reduceri, fără transport.',
        'Clientul alege un singur cadou pe comandă și îl poate schimba. Dacă scoate produse și coboară sub prag, cadoul se scoate singur.',
        'Un cadou cu un produs fără stoc nu apare deloc în coș. Codurile din ERP au nevoie de stocul din ERP (Setări → ERP ANDAXI).',
        'Pe comandă și pe factură, fiecare produs al cadoului e o linie la preț 0, cu „(Cadou)” în nume; în ERP iese din stoc la cost.',
    ],
    'actiuni' => $disponibil ? '<a class="btn" href="/admin/cadouri/nou">Cadou nou</a>' : '',
]);
$stareClasa = ['activ' => 'ok', 'programat' => 'programat', 'oprit' => 'oprit', 'incheiat' => 'neutru'];
?>
<?php if (!$disponibil): ?>
<?php admin_componenta('mesaj', ['tip' => 'avertisment', 'titlu' => 'Tabelele cadourilor lipsesc',
    'text' => 'Rulează migrările (scripts/migreaza.php --aplica). Până atunci niciun cadou nu se arată pe site.']); ?>
<?php elseif ($cadouri === []): ?>
<?php admin_componenta('stare-goala', ['titlu' => 'Niciun cadou încă',
    'text' => 'Un cadou e un produs sau un pachet de produse, cu o poză, o descriere și suma de la care se deblochează.',
    'actiune' => '<a class="btn" href="/admin/cadouri/nou">Cadou nou</a>']); ?>
<?php else: ?>
    <div class="panel" style="overflow-x:auto;">
        <table class="table" data-cadouri-lista>
            <thead>
                <tr>
                    <th>Cadoul</th>
                    <th>Prag</th>
                    <th>Ce conține</th>
                    <th>Perioada</th>
                    <th>Stare</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($cadouri as $c): ?>
                <?php
                $stare = CadouriCheckout::stareAdmin($c);
                $faraStoc = false;
                $necunoscut = false;
                $marimi = CadouriCheckout::variante($c);
                foreach ((array) $c['continut'] as $a) {
                    $s = $stocuri[(int) $a['id']] ?? null;
                    if ($s === false) {
                        $faraStoc = true;
                    } elseif ($s === null) {
                        $necunoscut = true;
                    }
                }
                if ($marimi !== []) {
                    // Cu mărimi: cadoul se arată cât are cel puțin o mărime cu stoc.
                    $cuStocMarimi = $variantePeStoc[(int) $c['id']] ?? [];
                    $faraStoc = $cuStocMarimi === [] && !$necunoscut;
                    $necunoscut = $cuStocMarimi === [] && $necunoscut;
                }
                ?>
                <tr data-cadou="<?= (int) $c['id'] ?>">
                    <td>
                        <a href="/admin/cadouri/<?= (int) $c['id'] ?>"><strong><?= adm_e((string) $c['nume']) ?></strong></a>
                        <?php if (trim((string) ($c['descriere'] ?? '')) !== ''): ?><br><small class="muted"><?= adm_e((string) $c['descriere']) ?></small><?php endif; ?>
                    </td>
                    <td style="white-space:nowrap;"><?= adm_e(CadouriCheckout::lei((float) $c['prag'])) ?></td>
                    <td><?= adm_e(CadouriCheckout::rezumatContinut($c) ?: '—') ?>
                        <?php if ($marimi !== []): ?><br><small data-cadou-marimi>Mărimi cu stoc: <?= adm_e(($variantePeStoc[(int) $c['id']] ?? []) !== [] ? implode(', ', $variantePeStoc[(int) $c['id']]) : 'niciuna') ?></small><?php endif; ?>
                        <?php if ($faraStoc): ?><br><span class="adm-stare adm-stare--oprit">fără stoc — nu se afișează</span><?php endif; ?>
                        <?php if ($necunoscut): ?><br><span class="adm-stare adm-stare--programat">stoc necunoscut — nu se afișează</span><?php endif; ?>
                    </td>
                    <td style="white-space:nowrap;"><?= adm_e(CadouriCheckout::perioada($c)) ?></td>
                    <td><span class="adm-stare adm-stare--<?= $stareClasa[$stare] ?>"><?= adm_e(CadouriCheckout::STARI[$stare]) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

<?php ob_start(); ?>
    <form method="get" action="/admin/cadouri" style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;margin:0 0 14px;">
        <div class="field" style="margin:0;">
            <label for="cadouri-valoare">Valoarea produselor din coș (lei)</label>
            <input type="text" inputmode="decimal" id="cadouri-valoare" name="valoare" value="<?= $valoarePrevizualizare !== null ? adm_e(number_format((float) $valoarePrevizualizare, 2, '.', '')) : '' ?>" placeholder="ex: 150" style="max-width:160px;">
        </div>
        <button class="btn btn-secondary" type="submit">Arată</button>
    </form>
<?php if ($previzualizare === null): ?>
    <p class="muted" style="margin:0;">Niciun cadou activ acum, cu stoc. Pe site nu apare nimic: coșul arată ca înainte, cu cuponul la locul lui.</p>
<?php else: ?>
    <p class="muted" style="margin:0 0 10px;">Așa văd clienții cadourile la un coș de <?= adm_e(CadouriCheckout::lei((float) $previzualizare['baza'])) ?> (doar cele active acum, cu stoc).</p>
    <div style="max-width:760px;padding:16px;border:1px dashed #cbd5e1;border-radius:12px;background:#fff;" data-cadouri-previzualizare>
<?= \App\Support\View::fragment('site/components/cadouri', ['stareCadouri' => $previzualizare, 'modCadouri' => 'previzualizare']) ?>
    </div>
<?php endif; ?>
<?php admin_componenta('sectiune-formular', ['id' => 'cadouri-previzualizare', 'titlu' => 'Cum arată în coș', 'continut' => (string) ob_get_clean()]); ?>
<?php endif; ?>
<?php if ($disponibil): ?>
<?php ob_start(); ?>
    <p class="muted" style="margin:0 0 12px;">Textele blocului de cadouri din coș și din checkout. Un câmp lăsat gol (sau cu textul de azi) arată
        textul de azi. <code>{cadou}</code> = numele cadoului ales (cu mărimea), <code>{suma}</code> = cât mai are clientul de adăugat.</p>
    <form method="post" action="/admin/cadouri/texte" class="cadouri-texte" data-cadouri-texte>
        <?= \App\Support\AdminCsrf::camp() ?>
        <div class="form-grid" style="grid-template-columns:minmax(0,1fr);">
<?php
$campuriTexte = [
    'cadouri_text_titlu' => ['Titlul (coșul și fereastra din checkout)', ''],
    'cadouri_text_subtitlu' => ['Subtitlul', ''],
    'cadouri_text_ales' => ['Mesajul după alegere', 'Cu {cadou} pentru numele cadoului ales.'],
    'cadouri_text_alege' => ['Butonul „Alege cadoul” (checkout și cardurile deblocate)', ''],
    'cadouri_text_modifica' => ['Butonul „Modifică” (checkout, cu un cadou ales)', ''],
    'cadouri_text_mai_adauga' => ['Rândul din checkout fără niciun cadou deblocat', 'Cu {suma} pentru cât mai lipsește până la cel mai apropiat prag.'],
];
?>
<?php foreach ($campuriTexte as $cheie => [$eticheta, $ajutor]): ?>
            <div class="field">
                <label for="<?= adm_e($cheie) ?>"><?= adm_e($eticheta) ?></label>
<?php if (CadouriCheckout::TEXTE[$cheie][1] > 120): ?>
                <textarea id="<?= adm_e($cheie) ?>" name="<?= adm_e($cheie) ?>" rows="2" maxlength="<?= CadouriCheckout::TEXTE[$cheie][1] ?>" placeholder="<?= adm_e(CadouriCheckout::TEXTE[$cheie][0]) ?>"><?= adm_e($texte[$cheie]) ?></textarea>
<?php else: ?>
                <input type="text" id="<?= adm_e($cheie) ?>" name="<?= adm_e($cheie) ?>" maxlength="<?= CadouriCheckout::TEXTE[$cheie][1] ?>" value="<?= adm_e($texte[$cheie]) ?>" placeholder="<?= adm_e(CadouriCheckout::TEXTE[$cheie][0]) ?>">
<?php endif; ?>
<?php if ($ajutor !== ''): ?>
                <small class="muted"><?= adm_e($ajutor) ?></small>
<?php endif; ?>
            </div>
<?php endforeach; ?>
        </div>
        <button class="btn" type="submit" style="margin-top:12px;">Salvează textele</button>
    </form>
<?php admin_componenta('sectiune-formular', ['id' => 'cadouri-texte', 'titlu' => 'Texte', 'continut' => (string) ob_get_clean()]); ?>
<?php endif; ?>
