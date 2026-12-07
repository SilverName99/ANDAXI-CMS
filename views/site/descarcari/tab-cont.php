<?php
/**
 * Tab-ul „Descărcări” din contul clientului (pluginul `descarcari`; agățarea `cont.taburi`, Permisiuni::tabCont): fișierele pe care
 * clientul le poate descărca acum, din toate comenzile lui, cu butonul fiecăruia, comanda, câte descărcări au rămas și până când.
 *
 * @var list<array{nume: string, produs: string, link: string, ramase: ?int, expira: ?string, comanda: string, comanda_id: int}> $fisiere
 */
$fisiere = is_array($fisiere ?? null) ? $fisiere : [];
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<style>
.acc-desc{background:#fff;border:1px solid #e5e7eb;border-radius:18px;padding:24px 24px 18px;}
.acc-desc h2{margin:0 0 6px;font-size:22px;color:#1f2937;}
.acc-desc p.acc-desc__intro{margin:0 0 16px;color:#6b7280;font-size:14px;}
.acc-desc__rand{display:flex;justify-content:space-between;align-items:center;gap:14px;padding:12px 0;border-top:1px solid #f1f5f9;}
.acc-desc__nume{font-weight:600;color:#1f2937;}
.acc-desc__detalii{font-size:13px;color:#6b7280;margin-top:2px;}
.acc-desc__buton{display:inline-block;padding:9px 16px;border-radius:10px;background:#1f2937;color:#fff;text-decoration:none;font-weight:600;font-size:14px;white-space:nowrap;}
</style>
<section class="acc-desc" data-cont-descarcari>
    <h2>Descărcări</h2>
    <p class="acc-desc__intro">Fișierele produselor cumpărate. Fiecare link e al tău; nu-l da mai departe.</p>
    <?php foreach ($fisiere as $f): ?>
        <?php
        $detalii = ['comanda ' . $f['comanda']];
        if ($f['produs'] !== '' && $f['produs'] !== $f['nume']) {
            array_unshift($detalii, $f['produs']);
        }
        if ($f['ramase'] !== null) {
            $detalii[] = $f['ramase'] === 1 ? 'o descărcare rămasă' : $f['ramase'] . ' descărcări rămase';
        }
        if ($f['expira'] !== null) {
            $detalii[] = 'până la ' . date('d.m.Y', (int) strtotime($f['expira']));
        }
        ?>
        <div class="acc-desc__rand">
            <div>
                <div class="acc-desc__nume"><?= $e($f['nume']) ?></div>
                <div class="acc-desc__detalii"><?= $e(implode(' · ', $detalii)) ?></div>
            </div>
            <a class="acc-desc__buton" href="<?= $e($f['link']) ?>" rel="nofollow">Descarcă</a>
        </div>
    <?php endforeach; ?>
</section>
