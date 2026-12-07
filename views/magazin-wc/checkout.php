<?php
/**
 * Pagina de finalizare a comenzii (pista L), în forma checkout-ului CMS-ului: formularul de facturare în stânga, rezumatul (produsele,
 * cuponul, totalurile, plata, acordurile, butonul) în dreapta. Merge și fără JavaScript: formularul și cuponul se trimit la
 * `POST /api/wc/checkout`, care întoarce aici (scriptul wc/v1/checkout.js doar ajută: județul după țară, valorile păstrate la cupon,
 * un singur clic pe buton).
 *
 * @var \PDO $db
 * @var array<string, string> $v valorile câmpurilor
 * @var array<string, string> $erori erorile câmpurilor
 * @var list<array{0: string, 1: string}> $mesaje [felul, textul]
 * @var list<array<string, mixed>> $linii
 * @var array<string, mixed> $t totalurile
 * @var array<string, mixed> $o restul: jeton, logat, contNou, paginaCont, paginaCos, termeni, confidentialitate, newsletter, cupoane
 */
use App\Support\MagazinWc\Pret;
use App\Support\MagazinWc\Tari;

$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$camp = static function (string $nume, string $cheie, string $eticheta, bool $obligatoriu, string $tip = 'text', string $auto = '', bool $lat = false,
    string $extra = '') use ($v, $erori, $e): string {
    $id = $nume;
    $er = $erori[$cheie] ?? null;
    return '<div class="ax-wc__camp' . ($lat ? ' ax-wc__camp--lat' : '') . ($er !== null ? ' ax-wc__camp--eroare' : '') . '" data-camp="' . $e($cheie) . '">'
        . '<label for="' . $id . '">' . $e($eticheta) . ($obligatoriu ? ' <abbr title="obligatoriu">*</abbr>' : ' <span class="ax-wc__optional">(opțional)</span>') . '</label>'
        . '<input type="' . $tip . '" id="' . $id . '" name="' . $nume . '" value="' . $e($v[$cheie] ?? '') . '"' . ($auto !== '' ? ' autocomplete="' . $auto . '"' : '')
        . ($obligatoriu ? ' required' : '') . $extra . '>'
        . ($er !== null ? '<p class="ax-wc__eroare-camp">' . $e($er) . '</p>' : '') . '</div>';
};
$formular = 'ax-wc-checkout';
?>
<div class="ax-wc__container">
    <h1 class="ax-wc__titlu">Finalizare comandă</h1>
<?php if ($mesaje !== []): ?>
    <div class="ax-wc__mesaje" role="alert">
<?php foreach ($mesaje as [$fel, $text]): ?>
        <p class="ax-wc__mesaj ax-wc__mesaj--<?= $e($fel) ?>"><?= $e($text) ?></p>
<?php endforeach; ?>
    </div>
<?php endif; ?>
    <div class="ax-wc__checkout">
        <div class="ax-wc__card">
<?php if (!$o['logat']): ?>
            <p class="ax-wc__intra">Ai deja un cont? <a href="<?= $e($o['paginaCont']) ?>?redirect=checkout">Intră în cont</a> și datele tale se completează singure.</p>
<?php endif; ?>
            <form id="<?= $formular ?>" method="post" action="/api/wc/checkout" novalidate data-ax-checkout>
                <input type="hidden" name="actiune" value="comanda">
                <input type="hidden" name="_jeton" value="<?= $e($o['jeton']) ?>">
                <div class="ax-wc__sectiune">
                    <h2>Date de facturare</h2>
                    <div class="ax-wc__grila">
                        <?= $camp('billing_first_name', 'prenume', 'Prenume', true, 'text', 'given-name') ?>
                        <?= $camp('billing_last_name', 'nume', 'Nume', true, 'text', 'family-name') ?>
                        <?= $camp('billing_company', 'firma', 'Nume companie și CUI', false, 'text', 'organization', true) ?>
                        <div class="ax-wc__camp ax-wc__camp--lat<?= isset($erori['tara']) ? ' ax-wc__camp--eroare' : '' ?>" data-camp="tara">
                            <label for="billing_country">Țară <abbr title="obligatoriu">*</abbr></label>
                            <select id="billing_country" name="billing_country" autocomplete="country" required data-ax-tara>
<?php foreach (Tari::lista() as $cod => $nume): ?>
                                <option value="<?= $e($cod) ?>"<?= $cod === $v['tara'] ? ' selected' : '' ?>><?= $e($nume) ?></option>
<?php endforeach; ?>
                            </select>
<?php if (isset($erori['tara'])): ?>
                            <p class="ax-wc__eroare-camp"><?= $e($erori['tara']) ?></p>
<?php endif; ?>
                        </div>
                        <?= $camp('billing_address_1', 'strada', 'Stradă și număr', true, 'text', 'address-line1', true) ?>
                        <?= $camp('billing_address_2', 'apartament', 'Bloc, scară, apartament', false, 'text', 'address-line2', true) ?>
                        <?= $camp('billing_city', 'localitate', 'Localitate', true, 'text', 'address-level2') ?>
                        <div class="ax-wc__camp<?= isset($erori['judet']) ? ' ax-wc__camp--eroare' : '' ?>" data-camp="judet">
                            <label for="billing_state">Județ <abbr title="obligatoriu" data-ax-judet-obligatoriu>*</abbr></label>
                            <select id="billing_state" name="billing_state" autocomplete="address-level1" data-ax-judet-lista<?= $v['tara'] !== 'RO' ? ' disabled hidden' : '' ?>>
                                <option value="">Alege județul</option>
<?php foreach (Tari::judete() as $cod => $nume): ?>
                                <option value="<?= $e($cod) ?>"<?= $v['tara'] === 'RO' && $cod === $v['judet'] ? ' selected' : '' ?>><?= $e($nume) ?></option>
<?php endforeach; ?>
                            </select>
                            <input type="text" name="billing_state" value="<?= $e($v['tara'] !== 'RO' ? $v['judet'] : '') ?>" autocomplete="address-level1" aria-label="Regiune"
                                data-ax-judet-text<?= $v['tara'] === 'RO' ? ' disabled hidden' : '' ?>>
<?php if (isset($erori['judet'])): ?>
                            <p class="ax-wc__eroare-camp"><?= $e($erori['judet']) ?></p>
<?php endif; ?>
                        </div>
                        <?= $camp('billing_postcode', 'cod_postal', 'Cod poștal', true, 'text', 'postal-code') ?>
                        <?= $camp('billing_phone', 'telefon', 'Telefon', true, 'tel', 'tel') ?>
                        <?= $camp('billing_email', 'email', 'Adresă de email', true, 'email', 'email') ?>
                    </div>
                </div>
<?php if (!$o['logat']): ?>
                <div class="ax-wc__sectiune">
                    <label class="ax-wc__bifa">
                        <input type="checkbox" name="createaccount" value="1"<?= $o['contNou'] ? ' checked' : '' ?>>
                        <span>Creează-mi un cont, ca să-mi văd comenzile (primești pe email un link ca să-ți alegi parola)</span>
                    </label>
                </div>
<?php endif; ?>
                <div class="ax-wc__sectiune">
                    <div class="ax-wc__camp ax-wc__camp--lat">
                        <label for="order_comments">Note despre comandă <span class="ax-wc__optional">(opțional)</span></label>
                        <textarea id="order_comments" name="order_comments" rows="3" placeholder="Ceva ce trebuie să știm despre comanda ta"><?= $e($v['note']) ?></textarea>
                    </div>
                </div>
            </form>
        </div>
        <aside class="ax-wc__card ax-wc__rezumat">
            <h2>Comanda ta</h2>
            <ul class="ax-wc__produse">
<?php foreach ($linii as $l): ?>
                <li class="ax-wc__produs">
                    <div>
                        <p class="ax-wc__produs-nume"><?= $e((string) $l['produs']['name']) ?><?= (int) $l['cant'] > 1 ? ' &times; ' . (int) $l['cant'] : '' ?></p>
<?php foreach ($l['date'] as [$eticheta, $valoare]): ?>
                        <p class="ax-wc__produs-date"><?= $e($eticheta) ?>: <?= $e($valoare) ?></p>
<?php endforeach; ?>
                    </div>
                    <span class="ax-wc__produs-pret"><?= Pret::html($db, (float) $l['subtotal']) ?></span>
                </li>
<?php endforeach; ?>
            </ul>
<?php if ($o['cupoane']): ?>
            <div class="ax-wc__cupon">
                <form method="post" action="/api/wc/checkout" data-ax-cupon>
                    <input type="hidden" name="actiune" value="cupon">
                    <input type="hidden" name="_jeton" value="<?= $e($o['jeton']) ?>">
                    <input type="text" name="coupon_code" placeholder="Cod cupon" aria-label="Cod cupon" autocomplete="off">
                    <button class="ax-wc__buton ax-wc__buton--secundar ax-wc__buton--mic" type="submit">Aplică</button>
                </form>
            </div>
<?php endif; ?>
            <div class="ax-wc__totaluri">
                <div class="ax-wc__rand"><span>Subtotal</span><strong><?= Pret::html($db, (float) $t['subtotal']) ?></strong></div>
<?php foreach ($t['cupoane'] as $a): ?>
                <div class="ax-wc__rand ax-wc__rand--reducere">
                    <span>Cupon <?= $e(mb_strtoupper((string) $a['cod'])) ?>
                        <form method="post" action="/api/wc/checkout" style="display:inline;margin:0;">
                            <input type="hidden" name="actiune" value="cupon-sterge">
                            <input type="hidden" name="_jeton" value="<?= $e($o['jeton']) ?>">
                            <input type="hidden" name="coupon_code" value="<?= $e((string) $a['cod']) ?>">
                            <button type="submit" style="border:0;background:none;padding:0;color:var(--ax-muted);font:inherit;font-size:12.5px;text-decoration:underline;cursor:pointer;">șterge</button>
                        </form>
                    </span>
                    <strong>&minus;<?= Pret::html($db, (float) $a['suma']) ?></strong>
                </div>
<?php endforeach; ?>
                <div class="ax-wc__rand ax-wc__rand--total"><span>Total</span><strong><?= Pret::html($db, (float) $t['total']) ?></strong></div>
            </div>
            <div class="ax-wc__plata">
<?php if ((float) $t['total'] > 0): ?>
                <strong>Plata cu cardul</strong>
                <span>După ce plasezi comanda, plătești online, în siguranță, pe pagina următoare.</span>
<?php else: ?>
                <strong>Nu ai nimic de plătit</strong>
                <span>Comanda ta e gratuită: o confirmăm imediat după plasare.</span>
<?php endif; ?>
            </div>
            <div class="ax-wc__acord">
<?php if ($o['newsletter'] !== null): ?>
                <label class="ax-wc__bifa">
                    <input type="checkbox" name="mailpoet_woocommerce_checkout_optin" value="1" form="<?= $formular ?>"<?= $o['newsletterBifat'] ? ' checked' : '' ?>>
                    <span><?= $e($o['newsletter']) ?></span>
                </label>
<?php endif; ?>
                <label class="ax-wc__bifa<?= isset($erori['termeni']) ? ' ax-wc__bifa--eroare' : '' ?>" data-camp="termeni">
                    <input type="checkbox" name="terms" value="1" form="<?= $formular ?>" required>
                    <span>Am citit și sunt de acord cu <?= $o['termeni'] !== ''
                        ? '<a href="' . $e($o['termeni']) . '" target="_blank" rel="noopener">termenii și condițiile</a>' : 'termenii și condițiile' ?> site-ului <abbr title="obligatoriu" style="color:var(--ax-rosu);text-decoration:none;border:0;">*</abbr></span>
                </label>
            </div>
            <button type="submit" class="ax-wc__buton ax-wc__buton--lat" form="<?= $formular ?>" data-ax-plaseaza><?= (float) $t['total'] > 0 ? 'Plasează comanda și plătește' : 'Plasează comanda' ?></button>
<?php if ($o['confidentialitate'] !== ''): ?>
            <p class="ax-wc__nota">Datele tale sunt folosite pentru comanda ta, după <a href="<?= $e($o['confidentialitate']) ?>" target="_blank" rel="noopener">politica de confidențialitate</a>.</p>
<?php endif; ?>
            <p class="ax-wc__nota"><a href="<?= $e($o['paginaCos']) ?>">Înapoi la coș</a></p>
        </aside>
    </div>
</div>
