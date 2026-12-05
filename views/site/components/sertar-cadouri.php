<?php
/**
 * Sertarul lateral în modul „Cadouri pe praguri” (pluginul sertar_oferte cu cadouri_checkout; App\Support\SertarOferte::praguri):
 * rândurile listei din sertar (în <ul class="bv-bbd-sidebar__list"> din views/layout.php). Pentru fiecare prag, crescător:
 * „Peste 200 lei” și cât mai are clientul de adăugat după coșul lui (sau „Deblocat”), apoi cadourile pragului (poza, numele,
 * descrierea), fiecare cu linkul spre coș, unde se aleg. La final, „Vezi coșul”. Totul scăpat (numele și descrierile sunt din
 * admin).
 *
 * @var list<array{prag: float, lipsa: float, cadouri: list<array<string, mixed>>}> $praguri
 * @var array<string, string> $texte textele sertarului (SertarOferte::texte; gol = cele implicite)
 */
use App\Support\CadouriCheckout;
use App\Support\SertarOferte;

$praguri = is_array($praguri ?? null) ? $praguri : [];
$texte = SertarOferte::texte(is_array($texte ?? null) ? $texte : []);
$e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
                <li hidden><style>
                    .bv-sertar-cadouri__prag{display:flex;flex-direction:column;gap:2px;margin:6px 0 2px;padding:8px 10px;border-radius:10px;background:#fff7ed;color:#7c2d12;font-size:13px;line-height:1.35;}
                    .bv-sertar-cadouri__prag strong{font-size:14px;}
                    .bv-sertar-cadouri__prag.is-deblocat{background:#e7f6ec;color:#1f5f3c;}
                    .bv-sertar-cadouri__cos{margin-top:6px;}
                    .bv-sertar-cadouri__cos a{display:flex;align-items:center;justify-content:center;min-height:44px;padding:10px 14px;border-radius:999px;background:#2b8a57;color:#fff;font-weight:700;text-decoration:none;}
                    .bv-sertar-cadouri__cos a:focus-visible{outline:3px solid #2b8a57;outline-offset:2px;}
                </style></li>
<?php foreach ($praguri as $p): ?>
                <li class="bv-sertar-cadouri__prag<?= (float) $p['lipsa'] <= 0 ? ' is-deblocat' : '' ?>" data-sertar-prag="<?= $e(number_format((float) $p['prag'], 2, '.', '')) ?>">
                    <strong><?= $e((float) $p['prag'] > 0 ? SertarOferte::cuSuma($texte['prag'], SertarOferte::leiScurt((float) $p['prag'])) : $texte['prag_zero']) ?></strong>
                    <span data-sertar-lipsa><?= $e((float) $p['lipsa'] > 0 ? SertarOferte::cuSuma($texte['lipsa'], CadouriCheckout::lei((float) $p['lipsa'])) : $texte['deblocat']) ?></span>
                </li>
<?php foreach ($p['cadouri'] as $c): ?>
<?php
    $nume = (string) $c['nume'];
    $poza = \App\Support\PozeOptimizate::src(CadouriCheckout::pozaCard($c));
    $descriere = trim((string) ($c['descriere'] ?? ''));
?>
                <li>
                    <a class="bv-bbd-sidebar__item" href="/cos#cadouri" data-sertar-cadou="<?= (int) $c['id'] ?>">
                        <img src="<?= $e($poza) ?>" alt="<?= $e($nume) ?>"<?= \App\Support\PozeOptimizate::dimensiuni($poza) ?> loading="lazy">
                        <div>
                            <h4 class="bv-bbd-sidebar__item-name"><?= $e($nume) ?></h4>
                            <p class="bv-bbd-sidebar__item-label"><?= $e($descriere !== '' ? $descriere : $texte['fara_descriere']) ?></p>
                        </div>
                    </a>
                </li>
<?php endforeach; ?>
<?php endforeach; ?>
                <li class="bv-sertar-cadouri__cos"><a href="/cos#cadouri"><?= $e($texte['cos']) ?></a></li>
