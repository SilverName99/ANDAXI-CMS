<?php
/**
 * Marketing → Automatizări newsletter → „Statistici” (pluginul automatizari; App\Http\Controllers\AutomatizariController::statistici,
 * App\Support\Automatizari\Statistici; cerută de proprietar pe 3 dec 2026): pentru o singură automatizare, cifrele (intrate, în
 * procesare, ieșite, emailuri trimise, deschise, clicuri, codurile de reducere), emailurile pe pași și oamenii din flux (cine a
 * intrat, unde e acum, câte emailuri a primit, dacă a deschis, dacă a dat clic, codul lui), cu tab-urile filtrelor, căutarea după
 * adresă și 50 pe pagină. Doar citește. Toate textele trec prin adm_e.
 *
 * @var array<string, mixed>|null $automatizare null = nu există (404)
 * @var int $nrPasi
 * @var array<string, mixed> $rezumat
 * @var list<array<string, mixed>> $pePasi
 * @var array<string, int> $numereFiltre
 * @var array{total: int, pagina: int, pagini: int, randuri: list<array<string, mixed>>} $oameni
 * @var string $filtru
 * @var string $q
 */
use App\Support\Automatizari\Catalog;
use App\Support\Automatizari\Flux;
use App\Support\Automatizari\Statistici;

if (!is_array($automatizare ?? null)) {
    admin_componenta('antet-pagina', ['titlu' => 'Automatizarea nu există', 'nivel' => 1,
        'actiuni' => '<a class="btn btn-light" href="/admin/automatizari">← Automatizări</a>']);
    admin_componenta('mesaj', ['tip' => 'avertisment', 'titlu' => 'Automatizarea nu există',
        'text' => 'Poate a fost ștearsă. Întoarce-te la lista automatizărilor.']);
    return;
}

$id = (int) $automatizare['id'];
$baza = '/admin/automatizari/' . $id . '/statistici';
$procent = static fn (int $parte, int $tot): string => $tot > 0 ? (string) round($parte * 100 / $tot) . '%' : '—';
$numar = static fn (int $n): string => number_format($n, 0, ',', '.');
$data = static function (string $sql): string {
    $t = $sql !== '' ? strtotime($sql) : false;
    return $t !== false ? date('d.m.Y H:i', $t) : '—';
};
$stare = (string) $automatizare['stare'];
$clasaStare = $stare === 'activa' ? 'ok' : ($stare === 'oprita' ? 'oprit' : 'neutru');
$r = $rezumat;
$adresa = static function (array $parametri) use ($baza): string {
    $parametri = array_filter($parametri, static fn ($v): bool => $v !== '' && $v !== 'toti' && $v !== 1);
    return $baza . ($parametri !== [] ? '?' . http_build_query($parametri) : '');
};
?>
<style>
.aut-stat-meta{display:flex;flex-wrap:wrap;align-items:center;gap:8px 14px;margin:-4px 0 14px;font-size:13px;color:var(--ax-text-3,#6b7280);}
.aut-stat-meta strong{color:var(--ax-text,#111827);font-weight:600;}
.aut-stat-nota{margin:8px 0 0;font-size:12.5px;line-height:1.5;color:var(--ax-text-3,#6b7280);}
.aut-stat-mic{display:block;font-size:12px;color:var(--ax-text-3,#6b7280);margin-top:2px;}
.aut-stat-da{color:var(--ax-ok,#166534);font-weight:600;}
.aut-stat-nu{color:var(--ax-text-3,#6b7280);}
.aut-stat-fix,.aut-stat-oameni .adm-stare,.aut-stat-oameni .aut-stat-mic{white-space:nowrap;}
.aut-stat-email{display:inline-block;min-width:120px;}
.aut-stat-pas{min-width:200px;}
.aut-stat-oameni td{vertical-align:top;}
.aut-stat-oameni .aut-stat-motiv{white-space:normal;min-width:150px;max-width:220px;}
.adm-carduri.aut-stat-carduri{grid-template-columns:repeat(3,minmax(0,1fr));}
.adm-carduri.aut-stat-carduri--coduri{grid-template-columns:repeat(4,minmax(0,1fr));}
@media (max-width:900px){.adm-carduri.aut-stat-carduri,.adm-carduri.aut-stat-carduri--coduri{grid-template-columns:repeat(2,minmax(0,1fr));}}
</style>
<?php
admin_componenta('antet-pagina', [
    'titlu' => (string) $automatizare['nume'],
    'nivel' => 1,
    'subtitlu' => 'Statistici: cine a intrat în flux, ce emailuri a primit, cine le-a deschis și cine a apăsat un link.',
    'ajutor' => [
        'Intrate = câți au intrat în flux; În procesare = câți sunt acum pe drum (de exemplu într-o așteptare); Ieșite = câți au terminat sau au ieșit.',
        'Deschise și Clicuri se numără o dată pe email (un om care deschide același email de trei ori contează o dată), din emailurile trimise.',
        '„Deschis” se află dintr-o poză mică din email: cine a refuzat urmărirea, cine nu e abonat (emailurile de serviciu) și programele care nu încarcă pozele nu lasă nicio urmă, deci deschiderile adevărate pot fi mai multe decât arată pagina. Apple Mail, în schimb, încarcă singur pozele, deci un „da” de la o adresă Apple nu e o dovadă că omul a citit. Clicurile sunt mai sigure.',
        'Un cod de reducere e „folosit” când a fost folosit la o comandă plasată (Cupoane → Coduri unice, „Folosite”).',
    ],
    'actiuni' => '<a class="btn btn-light" href="/admin/automatizari">← Automatizări</a> <a class="btn" href="/admin/automatizari/' . $id . '">Editează</a>',
]);
?>
<p class="aut-stat-meta">
    <span class="adm-stare adm-stare--<?= $clasaStare ?>"><?= adm_e(Flux::STARI[$stare] ?? $stare) ?></span>
    <span>Pornește când: <strong><?= adm_e(Catalog::descriereDeclansator((string) $automatizare['declansator'], (array) $automatizare['setari'])) ?></strong></span>
    <span><?= (int) $nrPasi === 1 ? '1 pas' : (int) $nrPasi . ' pași' ?></span>
</p>

<?php $cuCoduri = !empty($r['are_pas_cod']) || (int) ($r['coduri_generate'] ?? 0) > 0; ?>
<div class="adm-carduri aut-stat-carduri<?= $cuCoduri ? ' aut-stat-carduri--coduri' : '' ?>" aria-label="Cifrele automatizării">
    <?php
    admin_componenta('card', ['titlu' => 'Intrate', 'valoare' => $numar((int) $r['intrate']), 'id' => 'aut-stat-intrate']);
    admin_componenta('card', ['titlu' => 'În procesare', 'valoare' => $numar((int) $r['in_procesare']), 'ton' => 'info', 'id' => 'aut-stat-in-procesare']);
    admin_componenta('card', ['titlu' => 'Ieșite', 'valoare' => $numar((int) $r['iesite']), 'id' => 'aut-stat-iesite']);
    admin_componenta('card', ['titlu' => 'Emailuri trimise', 'valoare' => $numar((int) $r['trimise']), 'id' => 'aut-stat-trimise',
        'detaliu' => (int) $r['esuate'] > 0 ? 'eșuate: ' . $numar((int) $r['esuate']) : '', 'ton' => (int) $r['esuate'] > 0 ? 'atentie' : 'neutru']);
    admin_componenta('card', ['titlu' => 'Deschise', 'valoare' => $numar((int) $r['deschise']), 'id' => 'aut-stat-deschise', 'ton' => 'ok',
        'detaliu' => (int) $r['trimise'] > 0 ? $procent((int) $r['deschise'], (int) $r['trimise']) . ' din trimise' : '']);
    admin_componenta('card', ['titlu' => 'Clicuri', 'valoare' => $numar((int) $r['clicuri']), 'id' => 'aut-stat-clicuri', 'ton' => 'ok',
        'detaliu' => (int) $r['trimise'] > 0 ? $procent((int) $r['clicuri'], (int) $r['trimise']) . ' din trimise' : '']);
    if ($cuCoduri) {
        if ($r['coduri_generate'] === null) {
            admin_componenta('card', ['titlu' => 'Coduri de reducere', 'valoare' => '—', 'id' => 'aut-stat-coduri',
                'detaliu' => 'Cupoanele nu se pot citi acum.']);
        } else {
            admin_componenta('card', ['titlu' => 'Coduri generate', 'valoare' => $numar((int) $r['coduri_generate']), 'id' => 'aut-stat-coduri']);
            admin_componenta('card', ['titlu' => 'Coduri folosite', 'valoare' => $numar((int) $r['coduri_folosite']), 'id' => 'aut-stat-coduri-folosite',
                'detaliu' => $procent((int) $r['coduri_folosite'], (int) $r['coduri_generate']) . ' din generate, la o comandă plasată']);
        }
    }
    ?>
</div>

<?php
// ── Emailurile pe pași ──
$randuriPasi = [];
foreach ($pePasi as $p) {
    $randuriPasi[] = ['celule' => [
        '<div class="aut-stat-pas"><strong>' . adm_e((string) $p['nume']) . '</strong>' . ($p['sters'] ? ' <span class="adm-stare adm-stare--neutru">pas șters</span>' : '')
            . ((string) $p['subiect'] !== '' ? '<span class="aut-stat-mic">Subiect: ' . adm_e((string) $p['subiect']) . '</span>' : '') . '</div>',
        '<span class="adm-mono">' . $numar((int) $p['trimise']) . '</span>',
        '<span class="adm-mono">' . $numar((int) $p['esuate']) . '</span>',
        '<span class="adm-mono">' . $numar((int) $p['deschise']) . '</span> <span class="aut-stat-nu">' . adm_e($procent((int) $p['deschise'], (int) $p['trimise'])) . '</span>',
        '<span class="adm-mono">' . $numar((int) $p['clicuri']) . '</span> <span class="aut-stat-nu">' . adm_e($procent((int) $p['clicuri'], (int) $p['trimise'])) . '</span>',
    ]];
}
ob_start();
admin_componenta('tabel', [
    'id' => 'aut-stat-emailuri',
    'legenda' => 'Emailurile fluxului, pe pași',
    'dens' => true,
    'coloane' => ['Email', ['eticheta' => 'Trimise', 'aliniere' => 'dreapta'], ['eticheta' => 'Eșuate', 'aliniere' => 'dreapta'],
        ['eticheta' => 'Deschise', 'aliniere' => 'dreapta'], ['eticheta' => 'Clicuri', 'aliniere' => 'dreapta']],
    'randuri' => $randuriPasi,
    'gol' => '<p class="aut-stat-nota">Fluxul nu are încă niciun pas „Trimite email”.</p>',
]);
admin_componenta('sectiune-formular', ['titlu' => 'Emailurile fluxului', 'id' => 'aut-stat-sectiune-emailuri',
    'descriere' => 'Fiecare pas „Trimite email”, în ordinea din flux. Eșuate = emailuri care nu au plecat (se reîncearcă de cel mult 3 ori).',
    'continut' => (string) ob_get_clean()]);

// ── Oamenii ──
ob_start();
$taburi = [];
foreach (Statistici::FILTRE as $cheie => $eticheta) {
    $taburi[] = ['eticheta' => $eticheta, 'href' => $adresa(['filtru' => $cheie, 'q' => $q]), 'numar' => $numar((int) ($numereFiltre[$cheie] ?? 0)),
        'activ' => $cheie === $filtru];
}
admin_componenta('tab-uri-cu-numar', ['taburi' => $taburi, 'eticheta' => 'Filtrează oamenii din flux', 'id' => 'aut-stat-filtre']);
admin_componenta('bara-filtre', [
    'actiune' => $baza,
    'id' => 'aut-stat-cautare',
    'eticheta' => 'Caută în oamenii din flux',
    'campuri' => [['tip' => 'cautare', 'nume' => 'q', 'eticheta' => 'Caută după adresa de email', 'valoare' => $q, 'placeholder' => 'adresa de email', 'tasta' => '/']],
    'pastreaza' => $filtru !== 'toti' ? ['filtru' => $filtru] : [],
    'reseteaza' => $adresa(['filtru' => $filtru]),
]);
$randuriOameni = [];
foreach ($oameni['randuri'] as $o) {
    if ($o['stare'] === 'in_procesare') {
        $celulaStare = '<span class="adm-stare adm-stare--se-trimite">În procesare</span>'
            . ((string) $o['pas'] !== '' ? '<span class="aut-stat-mic aut-stat-motiv">la pasul: ' . adm_e((string) $o['pas']) . '</span>' : '');
    } elseif ($o['stare'] === 'terminat') {
        $celulaStare = '<span class="adm-stare adm-stare--ok">Terminat</span><span class="aut-stat-mic">' . adm_e($data((string) $o['terminata_la'])) . '</span>';
    } else {
        $celulaStare = '<span class="adm-stare adm-stare--neutru">Ieșit</span><span class="aut-stat-mic aut-stat-motiv">' . adm_e((string) $o['motiv'])
            . ((string) $o['terminata_la'] !== '' ? ', ' . adm_e($data((string) $o['terminata_la'])) : '') . '</span>';
    }
    $daNu = static function (string $cand, bool $urmarit, int $primite) use ($data): string {
        if ($cand !== '') {
            return '<span class="aut-stat-da">da</span><span class="aut-stat-mic">' . adm_e($data($cand)) . '</span>';
        }
        if ($primite === 0) {
            return '<span class="aut-stat-nu">—</span>';
        }
        return $urmarit ? '<span class="aut-stat-nu">nu</span>'
            : '<span class="aut-stat-nu" title="Emailul a plecat fără urmărire (a refuzat-o sau nu e abonat)">nu se știe</span>';
    };
    $celulaCod = '—';
    if ((string) $o['cod'] !== '') {
        $textCod = match ((string) $o['stare_cod']) {
            'folosit' => '<span class="aut-stat-da">folosit</span>' . ((string) $o['cupon_folosit_la'] !== '' ? ' ' . adm_e($data((string) $o['cupon_folosit_la'])) : ''),
            'nefolosit' => 'nefolosit',
            'expirat' => 'expirat, nefolosit',
            'sters' => 'șters din Cupoane',
            default => '',
        };
        $celulaCod = '<span class="adm-mono aut-stat-fix">' . adm_e((string) $o['cod']) . '</span>' . ($textCod !== '' ? '<span class="aut-stat-mic">' . $textCod . '</span>' : '');
    }
    $randuriOameni[] = ['celule' => [
        // Adresa se poate rupe doar înainte de „@” (coloana rămâne îngustă), data intrării pe două rânduri.
        '<span class="aut-stat-email">' . implode('<wbr>@', array_map('adm_e', explode('@', (string) $o['email'], 2))) . '</span>',
        '<span class="aut-stat-fix">' . adm_e(substr($data((string) $o['intrata_la']), 0, 10)) . '</span><span class="aut-stat-mic">'
            . adm_e(substr($data((string) $o['intrata_la']), 11)) . '</span>',
        $celulaStare,
        '<span class="adm-mono">' . (int) $o['primite'] . '</span>',
        $daNu((string) $o['deschis_la'], (bool) $o['urmarit'], (int) $o['primite']),
        $daNu((string) $o['clic_la'], (bool) $o['urmarit'], (int) $o['primite']),
        $celulaCod,
    ]];
}
ob_start();
admin_componenta('stare-goala', [
    'titlu' => $q !== '' || $filtru !== 'toti' ? 'Nimeni nu se potrivește filtrului.' : 'Nimeni n-a intrat încă în această automatizare.',
    'text' => $q !== '' || $filtru !== 'toti' ? 'Alege alt tab sau șterge căutarea.' : 'Când cineva intră în flux, apare aici, cu ce a primit și ce a deschis.',
]);
$gol = (string) ob_get_clean();
admin_componenta('tabel', [
    'id' => 'aut-stat-oameni',
    'legenda' => 'Oamenii din flux, cei mai noi primii',
    'dens' => true,
    'clasa' => 'aut-stat-oameni',
    'coloane' => ['Email', 'Intrat la', 'Stare', ['eticheta' => 'Primite', 'aliniere' => 'dreapta'], 'Deschis', 'Clic', 'Cod reducere'],
    'randuri' => $randuriOameni,
    'gol' => $gol,
]);
?>
<?php if ((int) $oameni['pagini'] > 1): ?>
    <nav class="adm-paginare" aria-label="Paginile listei de oameni">
        <?php if ((int) $oameni['pagina'] > 1): ?><a class="btn btn-light" href="<?= adm_e($adresa(['filtru' => $filtru, 'q' => $q, 'pagina' => (int) $oameni['pagina'] - 1])) ?>">← Înapoi</a><?php endif; ?>
        <span>Pagina <?= (int) $oameni['pagina'] ?> din <?= (int) $oameni['pagini'] ?> (<?= $numar((int) $oameni['total']) ?> oameni)</span>
        <?php if ((int) $oameni['pagina'] < (int) $oameni['pagini']): ?><a class="btn btn-light" href="<?= adm_e($adresa(['filtru' => $filtru, 'q' => $q, 'pagina' => (int) $oameni['pagina'] + 1])) ?>">Înainte →</a><?php endif; ?>
    </nav>
<?php endif; ?>
<p class="aut-stat-nota" id="aut-stat-nota-deschis">„Deschis” nu se poate ști pentru toată lumea: cine a refuzat urmărirea (sau primește un email de
    serviciu fără să fie abonat) nu lasă nicio urmă, deci cifrele sunt un minim; Apple Mail deschide singur pozele, deci acolo un „da” nu e sigur.</p>
<?php
admin_componenta('sectiune-formular', ['titlu' => 'Oamenii din flux', 'id' => 'aut-stat-sectiune-oameni',
    'descriere' => 'Fiecare intrare în flux, cei mai noi primii: unde e acum, câte emailuri a primit, dacă le-a deschis și dacă a apăsat un link.',
    'continut' => (string) ob_get_clean()]);
