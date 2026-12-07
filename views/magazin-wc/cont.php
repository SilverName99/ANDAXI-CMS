<?php
/**
 * Contul clientului logat (pista L), în forma contului CMS-ului (v2): în stânga cardul cu inițialele, numele și adresa, meniul cu
 * iconițe și ieșirea; în dreapta panoul ales: panoul contului (comenzile recente, scurtăturile), comenzile (pe pagini), o comandă,
 * adresa de facturare, detaliile contului (numele, emailul, parola). Adresele sunt cele WooCommerce (`/my-account/orders/`,
 * `/view-order/<n>/`, `/edit-address/`, `/edit-account/`), deci linkurile vechi din emailuri merg.
 *
 * @var \PDO $db
 * @var string $panou panou | comenzi | comanda | descarcari | adresa | detalii
 * @var array<string, mixed> $cont
 * @var list<array{0: string, 1: string}> $mesaje
 * @var array<string, mixed> $o paginaCont, jeton, plus datele panoului (comenzi, pagina, pagini, total, bucati, comanda, liniiComanda, adresa, erori)
 */
use App\Support\MagazinWc\Comenzi;
use App\Support\MagazinWc\Pret;
use App\Support\MagazinWc\Tari;

$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$c = rtrim((string) $o['paginaCont'], '/') . '/';
$nume = trim((string) $cont['first_name'] . ' ' . (string) $cont['last_name']);
$initiale = mb_strtoupper(mb_substr(trim((string) $cont['first_name']), 0, 1) . mb_substr(trim((string) $cont['last_name']), 0, 1));
$iconite = [
    'panou' => '<path d="M3 11.5 12 4l9 7.5"/><path d="M5 10v10h14V10"/>',
    'comenzi' => '<path d="M6 7h12l-1 13H7L6 7Z"/><path d="M9 7a3 3 0 0 1 6 0"/>',
    'adresa' => '<path d="M12 21s-7-6.2-7-11.5a7 7 0 0 1 14 0C19 14.8 12 21 12 21Z"/><circle cx="12" cy="9.5" r="2.5"/>',
    'detalii' => '<circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/>',
    'descarcari' => '<path d="M12 4v11"/><path d="m7 11 5 5 5-5"/><path d="M5 20h14"/>',
];
$meniu = ['panou' => ['Panou', $c], 'comenzi' => ['Comenzi', $c . 'orders/']];
// Pluginul descarcari (pista I): „Descărcări” între comenzi și adresă, ca meniul WooCommerce.
if (\App\Support\Descarcari\Descarcari::disponibil($db)) {
    $meniu['descarcari'] = ['Descărcări', $c . 'downloads/'];
}
$meniu += ['adresa' => ['Adresa de facturare', $c . 'edit-address/'], 'detalii' => ['Detaliile contului', $c . 'edit-account/']];
$activ = $panou === 'comanda' ? 'comenzi' : $panou;
$stareHtml = static function (array $comanda) use ($e): string {
    [$eticheta, $clasa] = Comenzi::stare($comanda);
    return '<span class="ax-wc__stare ax-wc__stare--' . $e($clasa) . '">' . $e($eticheta) . '</span>';
};
$listaComenzi = static function (array $comenzi, array $bucati) use ($db, $e, $stareHtml): string {
    $h = '<div class="ax-wc__comenzi">';
    foreach ($comenzi as $x) {
        $n = (int) ($bucati[(int) $x['id']] ?? 0);
        $h .= '<article class="ax-wc__comanda"><div><h3>Comanda ' . $e((string) $x['order_number']) . '</h3><p>' . $e(Comenzi::data((string) $x['created_at']))
            . ' · ' . $n . ($n === 1 ? ' produs' : ' produse') . ' · ' . Pret::html($db, (float) $x['total']) . '</p></div><div class="ax-wc__comanda-dreapta">'
            . $stareHtml($x)
            . (Comenzi::dePlata($x) ? '<a class="ax-wc__buton ax-wc__buton--mic" href="' . $e(Comenzi::adresaPlata($db, $x)) . '">Plătește</a>' : '')
            . '<a class="ax-wc__buton ax-wc__buton--secundar ax-wc__buton--mic" href="' . $e(Comenzi::adresaCont($db, $x)) . '">Vezi</a></div></article>';
    }
    return $h . '</div>';
};
$erori = (array) ($o['erori'] ?? []);
?>
<div class="ax-wc__container">
    <h1 class="ax-wc__titlu">Contul meu</h1>
<?php if ($mesaje !== []): ?>
    <div class="ax-wc__mesaje" role="alert">
<?php foreach ($mesaje as [$fel, $text]): ?>
        <p class="ax-wc__mesaj ax-wc__mesaj--<?= $e($fel) ?>"><?= $e($text) ?></p>
<?php endforeach; ?>
    </div>
<?php endif; ?>
    <div class="ax-wc__cont">
        <aside class="ax-wc__card ax-wc__lateral">
            <div class="ax-wc__profil">
                <span class="ax-wc__avatar" aria-hidden="true"><?= $e($initiale !== '' ? $initiale : '?') ?></span>
                <div><h3><?= $e($nume !== '' ? $nume : 'Client') ?></h3><p><?= $e((string) $cont['email']) ?></p></div>
            </div>
            <nav aria-label="Meniul contului">
                <ul class="ax-wc__meniu">
<?php foreach ($meniu as $cheie => [$eticheta, $link]): ?>
                    <li><a href="<?= $e($link) ?>"<?= $cheie === $activ ? ' class="ax-wc__activ" aria-current="page"' : '' ?>><span><svg viewBox="0 0 24 24" aria-hidden="true"><?= $iconite[$cheie] ?></svg><?= $e($eticheta) ?></span><span aria-hidden="true">›</span></a></li>
<?php endforeach; ?>
                </ul>
            </nav>
            <form class="ax-wc__iesire" method="post" action="<?= $e($c) ?>">
                <input type="hidden" name="actiune" value="iesire">
                <input type="hidden" name="_jeton" value="<?= $e($o['jeton']) ?>">
                <button type="submit">Ieși din cont</button>
            </form>
        </aside>
        <div class="ax-wc__principal">
<?php if ($panou === 'panou'): ?>
            <div class="ax-wc__card">
                <h2>Bună<?= trim((string) $cont['first_name']) !== '' ? ', ' . $e(trim((string) $cont['first_name'])) : '' ?>!</h2>
                <p style="color:var(--ax-muted);">Aici îți vezi comenzile, îți schimbi adresa de facturare și datele contului.</p>
                <div class="ax-wc__statistici" style="margin-top:14px;">
                    <a class="ax-wc__statistica" href="<?= $e($c) ?>orders/"><span>Comenzi</span><strong><?= (int) $o['total'] ?></strong></a>
                    <a class="ax-wc__statistica" href="<?= $e($c) ?>edit-address/"><span>Adresa de facturare</span><strong><?= $o['adresa'] !== null ? 'Salvată' : 'De completat' ?></strong></a>
                    <a class="ax-wc__statistica" href="<?= $e($c) ?>edit-account/"><span>Parola și datele</span><strong>Schimbă</strong></a>
                </div>
            </div>
            <div class="ax-wc__card">
                <div class="ax-wc__cap"><h2>Comenzile recente</h2><?php if ((int) $o['total'] > 0): ?><a href="<?= $e($c) ?>orders/">Toate comenzile</a><?php endif; ?></div>
<?php if ($o['comenzi'] === []): ?>
                <p class="ax-wc__gol">Nu ai încă nicio comandă.</p>
<?php else: ?>
                <?= $listaComenzi($o['comenzi'], $o['bucati']) ?>
<?php endif; ?>
            </div>
<?php elseif ($panou === 'comenzi'): ?>
            <div class="ax-wc__card">
                <div class="ax-wc__cap"><h2>Comenzile mele</h2></div>
<?php if ($o['comenzi'] === []): ?>
                <p class="ax-wc__gol">Nu ai încă nicio comandă.</p>
<?php else: ?>
                <?= $listaComenzi($o['comenzi'], $o['bucati']) ?>
<?php if ((int) $o['pagini'] > 1): ?>
                <nav class="ax-wc__paginare" aria-label="Paginile comenzilor">
                    <span><?php if ((int) $o['pagina'] > 1): ?><a class="ax-wc__buton ax-wc__buton--secundar ax-wc__buton--mic" href="<?= $e($c) ?>orders/<?= (int) $o['pagina'] - 1 > 1 ? ((int) $o['pagina'] - 1) . '/' : '' ?>">Mai noi</a><?php endif; ?></span>
                    <span><?php if ((int) $o['pagina'] < (int) $o['pagini']): ?><a class="ax-wc__buton ax-wc__buton--secundar ax-wc__buton--mic" href="<?= $e($c) ?>orders/<?= (int) $o['pagina'] + 1 ?>/">Mai vechi</a><?php endif; ?></span>
                </nav>
<?php endif; ?>
<?php endif; ?>
            </div>
<?php elseif ($panou === 'comanda'): ?>
<?php $comanda = $o['comanda']; $liniiComanda = $o['liniiComanda']; ?>
            <div class="ax-wc__card">
                <div class="ax-wc__cap"><h2>Comanda <?= $e((string) $comanda['order_number']) ?></h2><?= $stareHtml($comanda) ?></div>
                <p style="color:var(--ax-muted);margin:0;">Plasată pe <?= $e(Comenzi::data((string) $comanda['created_at'])) ?>.</p>
<?php if (Comenzi::dePlata($comanda)): ?>
                <p style="margin:14px 0 0;"><a class="ax-wc__buton" href="<?= $e(Comenzi::adresaPlata($db, $comanda)) ?>">Plătește comanda</a></p>
<?php endif; ?>
            </div>
<?php require __DIR__ . '/comanda-detalii.php'; ?>
            <p><a href="<?= $e($c) ?>orders/">&larr; Înapoi la comenzi</a></p>
<?php elseif ($panou === 'descarcari'): ?>
<?php if ($o['descarcari'] === []): ?>
            <div class="ax-wc__card">
                <h2>Descărcări</h2>
                <p style="margin:0;">Nu ai încă fișiere de descărcat.</p>
            </div>
<?php else: ?>
<?php $fisiereDescarcari = $o['descarcari']; $cuComanda = true; require __DIR__ . '/descarcari.php'; ?>
<?php endif; ?>
<?php elseif ($panou === 'adresa'): ?>
<?php $v = $o['valori']; ?>
            <div class="ax-wc__card">
                <h2>Adresa de facturare</h2>
                <p style="color:var(--ax-muted);">O folosim ca să-ți completăm singuri formularul la următoarea comandă.</p>
                <form method="post" action="<?= $e($c) ?>edit-address/billing/" data-ax-checkout>
                    <input type="hidden" name="actiune" value="adresa">
                    <input type="hidden" name="_jeton" value="<?= $e($o['jeton']) ?>">
                    <div class="ax-wc__grila">
<?php foreach ([['billing_first_name', 'prenume', 'Prenume', 'given-name', false], ['billing_last_name', 'nume', 'Nume', 'family-name', false],
    ['billing_address_1', 'strada', 'Stradă și număr', 'address-line1', true], ['billing_address_2', 'apartament', 'Bloc, scară, apartament (opțional)', 'address-line2', true],
    ['billing_city', 'localitate', 'Localitate', 'address-level2', false]] as [$n, $k, $et, $auto, $lat]): ?>
                        <div class="ax-wc__camp<?= $lat ? ' ax-wc__camp--lat' : '' ?><?= isset($erori[$k]) ? ' ax-wc__camp--eroare' : '' ?>"><label for="<?= $n ?>"><?= $e($et) ?></label>
                            <input type="text" id="<?= $n ?>" name="<?= $n ?>" value="<?= $e((string) ($v[$k] ?? '')) ?>" autocomplete="<?= $auto ?>">
<?php if (isset($erori[$k])): ?><p class="ax-wc__eroare-camp"><?= $e($erori[$k]) ?></p><?php endif; ?></div>
<?php endforeach; ?>
                        <div class="ax-wc__camp<?= isset($erori['judet']) ? ' ax-wc__camp--eroare' : '' ?>"><label for="billing_state">Județ</label>
                            <select id="billing_state" name="billing_state" data-ax-judet-lista<?= ($v['tara'] ?? 'RO') !== 'RO' ? ' disabled hidden' : '' ?>>
                                <option value="">Alege județul</option>
<?php foreach (Tari::judete() as $cod => $numeJudet): ?>
                                <option value="<?= $e($cod) ?>"<?= ($v['tara'] ?? 'RO') === 'RO' && $cod === ($v['judet'] ?? '') ? ' selected' : '' ?>><?= $e($numeJudet) ?></option>
<?php endforeach; ?>
                            </select>
                            <input type="text" name="billing_state" value="<?= $e(($v['tara'] ?? 'RO') !== 'RO' ? (string) ($v['judet'] ?? '') : '') ?>" aria-label="Regiune" data-ax-judet-text<?= ($v['tara'] ?? 'RO') === 'RO' ? ' disabled hidden' : '' ?>>
<?php if (isset($erori['judet'])): ?><p class="ax-wc__eroare-camp"><?= $e($erori['judet']) ?></p><?php endif; ?></div>
                        <div class="ax-wc__camp"><label for="billing_country">Țară</label>
                            <select id="billing_country" name="billing_country" data-ax-tara>
<?php foreach (Tari::lista() as $cod => $numeTara): ?>
                                <option value="<?= $e($cod) ?>"<?= $cod === ($v['tara'] ?? 'RO') ? ' selected' : '' ?>><?= $e($numeTara) ?></option>
<?php endforeach; ?>
                            </select></div>
                        <div class="ax-wc__camp<?= isset($erori['cod_postal']) ? ' ax-wc__camp--eroare' : '' ?>"><label for="billing_postcode">Cod poștal</label>
                            <input type="text" id="billing_postcode" name="billing_postcode" value="<?= $e((string) ($v['cod_postal'] ?? '')) ?>" autocomplete="postal-code">
<?php if (isset($erori['cod_postal'])): ?><p class="ax-wc__eroare-camp"><?= $e($erori['cod_postal']) ?></p><?php endif; ?></div>
                        <div class="ax-wc__camp<?= isset($erori['telefon']) ? ' ax-wc__camp--eroare' : '' ?>"><label for="billing_phone">Telefon</label>
                            <input type="tel" id="billing_phone" name="billing_phone" value="<?= $e((string) ($v['telefon'] ?? '')) ?>" autocomplete="tel">
<?php if (isset($erori['telefon'])): ?><p class="ax-wc__eroare-camp"><?= $e($erori['telefon']) ?></p><?php endif; ?></div>
                    </div>
                    <button class="ax-wc__buton" type="submit" style="margin-top:18px;">Salvează adresa</button>
                </form>
            </div>
<?php elseif ($panou === 'detalii'): ?>
            <div class="ax-wc__card">
                <h2>Detaliile contului</h2>
                <form method="post" action="<?= $e($c) ?>edit-account/">
                    <input type="hidden" name="actiune" value="detalii">
                    <input type="hidden" name="_jeton" value="<?= $e($o['jeton']) ?>">
                    <div class="ax-wc__grila">
                        <div class="ax-wc__camp<?= isset($erori['prenume']) ? ' ax-wc__camp--eroare' : '' ?>"><label for="account_first_name">Prenume</label>
                            <input type="text" id="account_first_name" name="account_first_name" value="<?= $e((string) $cont['first_name']) ?>" autocomplete="given-name" required>
<?php if (isset($erori['prenume'])): ?><p class="ax-wc__eroare-camp"><?= $e($erori['prenume']) ?></p><?php endif; ?></div>
                        <div class="ax-wc__camp<?= isset($erori['nume']) ? ' ax-wc__camp--eroare' : '' ?>"><label for="account_last_name">Nume</label>
                            <input type="text" id="account_last_name" name="account_last_name" value="<?= $e((string) $cont['last_name']) ?>" autocomplete="family-name" required>
<?php if (isset($erori['nume'])): ?><p class="ax-wc__eroare-camp"><?= $e($erori['nume']) ?></p><?php endif; ?></div>
                        <div class="ax-wc__camp ax-wc__camp--lat"><label for="account_email">Adresă de email</label>
                            <input type="email" id="account_email" value="<?= $e((string) $cont['email']) ?>" disabled>
                            <p class="ax-wc__nota" style="text-align:left;margin:2px 0 0;">Adresa de email nu se poate schimba de aici. Scrie-ne dacă vrei s-o schimbi.</p></div>
                        <div class="ax-wc__camp ax-wc__camp--lat"><label for="account_phone">Telefon <span class="ax-wc__optional">(opțional)</span></label>
                            <input type="tel" id="account_phone" name="account_phone" value="<?= $e((string) ($cont['phone'] ?? '')) ?>" autocomplete="tel"></div>
                    </div>
                    <h3 style="margin-top:22px;">Schimbă parola</h3>
                    <p class="ax-wc__nota" style="text-align:left;margin:0 0 10px;">Lasă câmpurile goale ca să păstrezi parola de acum.</p>
                    <div class="ax-wc__grila">
                        <div class="ax-wc__camp ax-wc__camp--lat<?= isset($erori['parola_actuala']) ? ' ax-wc__camp--eroare' : '' ?>"><label for="password_current">Parola de acum</label>
                            <input type="password" id="password_current" name="password_current" autocomplete="current-password">
<?php if (isset($erori['parola_actuala'])): ?><p class="ax-wc__eroare-camp"><?= $e($erori['parola_actuala']) ?></p><?php endif; ?></div>
                        <div class="ax-wc__camp<?= isset($erori['parola']) ? ' ax-wc__camp--eroare' : '' ?>"><label for="password_1">Parola nouă</label>
                            <input type="password" id="password_1" name="password_1" minlength="8" autocomplete="new-password">
<?php if (isset($erori['parola'])): ?><p class="ax-wc__eroare-camp"><?= $e($erori['parola']) ?></p><?php endif; ?></div>
                        <div class="ax-wc__camp"><label for="password_2">Repetă parola nouă</label>
                            <input type="password" id="password_2" name="password_2" minlength="8" autocomplete="new-password"></div>
                    </div>
                    <button class="ax-wc__buton" type="submit" style="margin-top:18px;">Salvează</button>
                </form>
            </div>
<?php endif; ?>
        </div>
    </div>
</div>
