<?php
$shippingTab = trim((string) ($shippingTab ?? 'fan-localities'));
if ($shippingTab === 'store-rules') {
    $shippingTab = 'delivery-settings';
}
if (!in_array($shippingTab, ['fan-localities', 'fan-streets', 'fan-extra-km', 'fanbox', 'fan-api', 'delivery-settings'], true)) {
    $shippingTab = 'fan-localities';
}

/**
 * Județ + localitate se aleg din nomenclatorul FAN importat pe site, ca
 * adresele de ridicare să fie exact cele pe care le acceptă FAN la AWB.
 * Când lista nu e importată încă, se cade pe câmpuri libere.
 */
$fanJudete = array_values(array_filter(array_map('strval', (array) ($fanJudete ?? []))));

$renderCampJudet = static function (string $name, string $value, string $eticheta = 'Județ') use ($fanJudete): void {
    $id = 'fanjud-' . substr(md5($name), 0, 8);
    $nameAttr = htmlspecialchars($name, ENT_QUOTES);
    echo '<label for="' . $id . '">' . htmlspecialchars($eticheta, ENT_QUOTES) . '</label>';
    if ($fanJudete === []) {
        echo '<input type="text" id="' . $id . '" name="' . $nameAttr . '" value="' . htmlspecialchars($value, ENT_QUOTES) . '" data-fan-county>';
        return;
    }
    echo '<select id="' . $id . '" name="' . $nameAttr . '" data-fan-county>';
    echo '<option value="">— alege județul —</option>';
    $gasit = false;
    foreach ($fanJudete as $judet) {
        $selected = $judet === $value;
        $gasit = $gasit || $selected;
        echo '<option value="' . htmlspecialchars($judet, ENT_QUOTES) . '"' . ($selected ? ' selected' : '') . '>'
            . htmlspecialchars($judet, ENT_QUOTES) . '</option>';
    }
    // Valoarea salvată înainte de import rămâne selectabilă, ca să nu se piardă.
    if (!$gasit && trim($value) !== '') {
        echo '<option value="' . htmlspecialchars($value, ENT_QUOTES) . '" selected>'
            . htmlspecialchars($value, ENT_QUOTES) . ' (în afara listei FAN)</option>';
    }
    echo '</select>';
};

/**
 * Blocul „sincronizare din FAN" de pe tab-urile cu liste: buton, starea
 * ultimei rulări și, cât timp o sincronizare e la jumătate, pasul următor
 * trimis automat. Tab-ul de km suplimentari folosește sincronizarea de
 * localități: ambele liste vin din același răspuns FAN.
 */
$fanSyncContinua = trim((string) ($fanSyncContinua ?? ''));
$fanSyncCron = (string) ($fanSyncCron ?? '');
$renderSincronizareFan = static function (string $lista, array $stare, string $tab, string $eticheta) use ($fanSyncContinua, $fanSyncCron, $shippingTab): void {
    $e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES);
    $data = static function ($valoare): string {
        $ts = $valoare ? strtotime((string) $valoare) : false;
        return $ts ? date('d.m.Y H:i', $ts) : '';
    };
    $sursa = static fn (string $s): string => $s === 'cron' ? 'cron' : ($s === 'admin' ? 'din admin' : $s);
    $formId = 'fan-sync-' . $lista . '-' . $tab;
    // Doar pe tab-ul deschis: lista de localități apare pe două tab-uri și
    // două formulare trimise deodată s-ar călca pe picioare.
    $continua = $fanSyncContinua === $lista && !empty($stare['in_curs']) && $tab === $shippingTab;

    echo '<div style="margin:0 0 14px;padding:10px 12px;border:1px solid var(--ax-linie-tare);border-radius:8px;background:var(--ax-suprafata);">';
    echo '<form method="post" action="/admin/settings/shipping/fan-nomenclator/sync" id="' . $e($formId) . '" style="margin:0 0 8px;">';
    echo '<input type="hidden" name="lista" value="' . $e($lista) . '">';
    echo '<input type="hidden" name="tab" value="' . $e($tab) . '">';
    $textButon = !empty($stare['in_curs']) ? 'Continuă sincronizarea din FAN' : $eticheta;
    echo '<button class="btn" type="submit">' . $e($textButon) . '</button>';
    echo '</form>';

    if ($continua) {
        echo '<p style="margin:0 0 6px;padding:8px 10px;border-radius:6px;background:var(--ax-ok-fundal);border:1px solid var(--ax-ok-linie);color:var(--ax-ok);font-size:13px;">'
            . 'Sincronizarea continuă: ' . $e((string) $stare['progres']) . '. Nu închide pagina — se reîncarcă singură până la final.'
            . ' Lista folosită de site se schimbă abia la ultimul pas.</p>';
        // Pasul următor pleacă singur; butonul de mai sus rămâne pentru cine
        // are JavaScript oprit.
        echo '<script>setTimeout(function () { var f = document.getElementById(' . json_encode($formId) . '); if (f) { f.submit(); } }, 400);</script>';
    } elseif (!empty($stare['activ_acum'])) {
        echo '<p style="margin:0 0 6px;color:var(--ax-ok);font-size:13px;">Sincronizare în curs (' . $e((string) $stare['progres']) . '), pornită ' . $e($sursa((string) $stare['sursa'])) . '.</p>';
    } elseif (!empty($stare['in_curs'])) {
        echo '<p style="margin:0 0 6px;color:var(--ax-atentie);font-size:13px;">Sincronizare rămasă la jumătate (' . $e((string) $stare['progres']) . '). '
            . 'Butonul o continuă de unde a rămas; altfel o termină cronul de noapte. Până atunci site-ul folosește lista veche.</p>';
    }

    if (!empty($stare['reusit_la'])) {
        echo '<p style="margin:0 0 4px;color:var(--ax-text-2);font-size:13px;">Ultima sincronizare reușită: <strong>' . $e($data($stare['reusit_la'])) . '</strong> ('
            . $e($sursa((string) $stare['reusit_sursa'])) . ') — ' . $e((string) $stare['reusit_detalii']) . '.</p>';
    } else {
        echo '<p style="margin:0 0 4px;color:var(--ax-text-3);font-size:13px;">Lista nu a fost încă sincronizată din FAN.</p>';
    }
    if (!empty($stare['eroare_dupa_reusita'])) {
        echo '<p style="margin:0 0 4px;padding:8px 10px;border-radius:6px;background:var(--ax-eroare-fundal);border:1px solid var(--ax-eroare-linie);color:var(--ax-eroare);font-size:13px;">'
            . 'Ultima încercare (' . $e($data($stare['eroare_la'])) . ') a eșuat: ' . $e((string) $stare['eroare'])
            . '<br>Lista folosită de site a rămas cea de dinainte.</p>';
    }
    echo '<p style="margin:6px 0 0;color:var(--ax-text-3);font-size:12px;">Automat, în fiecare noapte: în hPanel → Advanced → Cron Jobs,'
        . ' comanda <code>' . $e($fanSyncCron) . '</code> cu programarea <code>15 1 * * *</code>'
        . ' (01:15 ora serverului). Aduce și localitățile, și străzile.</p>';
    echo '</div>';
};

$renderCampLocalitate = static function (string $name, string $value, string $numeCampJudet, string $eticheta = 'Localitate'): void {
    $id = 'fanloc-' . substr(md5($name), 0, 8);
    $nameAttr = htmlspecialchars($name, ENT_QUOTES);
    $valueAttr = htmlspecialchars($value, ENT_QUOTES);
    echo '<label for="' . $id . '">' . htmlspecialchars($eticheta, ENT_QUOTES) . '</label>';
    echo '<div class="fan-combo" data-fan-combo>';
    // Valoarea trimisă la salvare stă într-un câmp ascuns: câmpul vizibil nu
    // are `name`, ca browserul să nu-l trateze drept adresă și să suprapună
    // propriile sugestii de autofill peste lista noastră.
    echo '<input type="hidden" name="' . $nameAttr . '" value="' . $valueAttr . '" data-fan-combo-value>';
    echo '<input type="text" id="' . $id . '" value="' . $valueAttr . '" class="fan-combo__input"'
        . ' autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false"'
        . ' role="combobox" aria-expanded="false" aria-autocomplete="list"'
        . ' placeholder="scrie sau alege localitatea..." data-fan-combo-input'
        . ' data-county-field="' . htmlspecialchars($numeCampJudet, ENT_QUOTES) . '">';
    echo '<button type="button" class="fan-combo__toggle" tabindex="-1" aria-label="Arată localitățile" data-fan-combo-toggle>▾</button>';
    echo '<div class="fan-combo__list" data-fan-combo-list hidden></div>';
    echo '</div>';
    echo '<small style="color:var(--ax-text-3);">Din localitățile FAN importate. La București alege <strong>Bucuresti</strong>; sectorul se trece la Stradă.</small>';
};
?>

    <style>
        /* Selector de localitate FAN: input + listă proprie, ca sugestiile să
           nu se amestece cu autofill-ul de adrese al browserului. */
        .fan-combo {
            position: relative;
        }
        .fan-combo__input {
            width: 100%;
            padding-right: 32px;
        }
        .fan-combo__toggle {
            position: absolute;
            top: 0;
            right: 0;
            height: 100%;
            width: 30px;
            border: 0;
            background: transparent;
            color: var(--ax-text-3);
            cursor: pointer;
            font-size: 12px;
            line-height: 1;
        }
        .fan-combo__list {
            position: absolute;
            z-index: 40;
            top: calc(100% + 2px);
            left: 0;
            right: 0;
            max-height: 260px;
            overflow-y: auto;
            background: var(--ax-suprafata);
            border: 1px solid var(--ax-linie-tare);
            border-radius: 8px;
            box-shadow: 0 12px 24px rgba(15, 23, 42, 0.12);
        }
        .fan-combo__list[hidden] {
            display: none;
        }
        .fan-combo__option {
            padding: 7px 10px;
            font-size: 14px;
            cursor: pointer;
        }
        .fan-combo__option:hover,
        .fan-combo__option.is-active {
            background: var(--ax-accent-slab);
            color: var(--ax-text);
        }
        .fan-combo__empty {
            padding: 8px 10px;
            font-size: 13px;
            color: var(--ax-text-slab);
        }
    </style>
<?php
// WP-35 (IA-08): două tab-uri, „Livrare” (prețurile, regulile, transportul gratuit, adresele de ridicare) și „Curier FAN” (contul
// FAN, expeditorul, nomenclatoarele: localități, străzi, km suplimentari, FANbox). Adresele vechi ale celor șase tab-uri de
// dinainte (?tab=fan-localities …, la care trimit și importurile) deschid tab-ul nou și coboară la partea lor; $shippingTab
// rămâne tab-ul vechi cerut (sincronizarea FAN care continuă singură se uită la el).
[$tabLivrare, $tintaLivrare] = adm_tab_ales(['livrare', 'fan'], [
    'delivery-settings' => ['livrare', ''], 'store-rules' => ['livrare', ''], 'fan-api' => ['fan', 'livrare-cont-fan'],
    'fan-localities' => ['fan', 'livrare-fan-localities'], 'fan-streets' => ['fan', 'livrare-fan-streets'],
    'fan-extra-km' => ['fan', 'livrare-fan-extra-km'], 'fanbox' => ['fan', 'livrare-fanbox'],
]);
admin_componenta('antet-pagina', [
    'titlu' => 'Setări livrare',
    'nivel' => 1,
    'subtitlu' => 'Prețurile și regulile livrării, adresele de ridicare, contul FAN Courier și listele lui (localități, străzi, FANbox).',
    'ajutor' => [
        '„Livrare” are ce se schimbă des: pragurile de transport gratuit, prețul fix, regulile, adresele de ridicare ale depozitelor.',
        '„Curier FAN” are ce se pune o dată: contul FAN, datele expeditorului și listele FAN, care se sincronizează singure noaptea.',
        'Contul FAN se salvează odată cu setările de livrare (un singur formular), oricare din cele două butoane ai apăsa.',
    ],
]);
admin_componenta('tab-uri-cu-numar', [
    'eticheta' => 'Părțile setărilor de livrare',
    'panouri' => true,
    'tinta' => $tintaLivrare,
    'taburi' => [
        ['cheie' => 'livrare', 'eticheta' => 'Livrare', 'href' => '/admin/settings/shipping?tab=livrare', 'activ' => $tabLivrare === 'livrare'],
        ['cheie' => 'fan', 'eticheta' => 'Curier FAN', 'href' => '/admin/settings/shipping?tab=fan', 'activ' => $tabLivrare === 'fan'],
    ],
]);
?>
<div class="adm-setari">
    <div class="adm-tab-panou" data-adm-tab-panou="livrare"<?= $tabLivrare !== 'livrare' ? ' hidden' : '' ?>>
        <section class="adm-sectiune" id="livrare-setari" aria-labelledby="livrare-setari-titlu">
            <header class="adm-sectiune__antet">
                <div>
                    <h2 class="adm-sectiune__titlu" id="livrare-setari-titlu">Prețuri și reguli de livrare</h2>
                    <p class="adm-sectiune__descriere">Transportul gratuit, prețul fix, regulile magazinului și adresele de ridicare ale depozitelor.</p>
                </div>
            </header>
            <div class="adm-sectiune__corp">
    <form method="post" action="/admin/settings/shipping" class="form-grid" id="setari-livrare-form">
        <input type="hidden" name="tab" id="shipping-settings-tab-input" value="<?= htmlspecialchars($shippingTab, ENT_QUOTES) ?>">
        <div style="grid-column:1/-1;">
            <h3 style="margin:0 0 8px;">Reguli interne magazin</h3>
        </div>
        <div class="field">
            <label>Prag gratuit București</label>
            <input type="number" step="0.01" name="shipping_free_bucharest"
                   value="<?= htmlspecialchars((string) $settings['shipping_free_bucharest'], ENT_QUOTES) ?>">
        </div>
        <div class="field">
            <label>Prag gratuit provincie</label>
            <input type="number" step="0.01" name="shipping_free_province"
                   value="<?= htmlspecialchars((string) $settings['shipping_free_province'], ENT_QUOTES) ?>">
        </div>
        <div style="grid-column:1/-1;border-top:1px solid var(--ax-linie);padding-top:12px;margin-top:4px;">
            <h3 style="margin:0 0 4px;">Preț fix de transport</h3>
            <p style="margin:0 0 8px;color:var(--ax-text-3);font-size:13px;">
                Când e activ, prețul de mai jos înlocuiește tariful calculat de curier.
                La localitățile din lista cu km suplimentari se adaugă taxa suplimentară,
                iar la livrarea în FANbox se folosește prețul propriu de FANbox.
                Pragurile de transport gratuit rămân valabile.
            </p>
            <label style="display:flex;align-items:center;gap:8px;">
                <input type="checkbox" name="shipping_fixed_enabled" value="1"
                       <?= ((string) ($settings['shipping_fixed_enabled'] ?? '0')) === '1' ? 'checked' : '' ?>>
                Folosește preț fix de transport
            </label>
        </div>
        <div class="field">
            <label>Minim preț transport (lei)</label>
            <input type="number" step="0.01" min="0" name="shipping_fixed_base"
                   value="<?= htmlspecialchars((string) ($settings['shipping_fixed_base'] ?? '0'), ENT_QUOTES) ?>">
        </div>
        <div class="field">
            <label>Taxă km suplimentari (lei)</label>
            <input type="number" step="0.01" min="0" name="shipping_fixed_extra_km"
                   value="<?= htmlspecialchars((string) ($settings['shipping_fixed_extra_km'] ?? '0'), ENT_QUOTES) ?>">
            <p style="margin:4px 0 0;color:var(--ax-text-3);font-size:12px;">
                Se adaugă la minimul de mai sus, pentru localitățile din lista importată
                (total localități: <strong><?= (int) ($fanExtraKmCount ?? 0) ?></strong>).
            </p>
        </div>
        <div class="field">
            <label>Preț livrare FANbox (lei)</label>
            <input type="number" step="0.01" min="0" name="shipping_fixed_fanbox"
                   value="<?= htmlspecialchars((string) ($settings['shipping_fixed_fanbox'] ?? '0'), ENT_QUOTES) ?>">
            <label style="display:flex;align-items:center;gap:8px;margin-top:6px;">
                <input type="checkbox" name="shipping_fixed_fanbox_enabled" value="1"
                       <?= ((string) ($settings['shipping_fixed_fanbox_enabled'] ?? '0')) === '1' ? 'checked' : '' ?>>
                Oferă livrare la FANbox (clientul alege la finalizarea comenzii)
            </label>
            <p style="margin:4px 0 0;color:var(--ax-text-3);font-size:12px;">
                Cu bifa pusă, în checkout apare opțiunea „Livrare la FANbox" și un
                selector cu punctele din județul clientului. Prețul de mai sus se
                aplică doar comenzilor livrate acolo; restul rămân pe prețul
                normal de transport. Opțiunea apare doar dacă nomenclatorul de
                puncte are date — vezi tab-ul „Puncte FANbox". Bifele din
                „Opțiuni FAN" nu schimbă prețul.
            </p>
            <label style="display:flex;align-items:center;gap:8px;margin-top:6px;">
                <input type="checkbox" name="fanbox_doar_card" value="1"
                       <?= \App\Support\ShippingPricing::fanboxDoarCard($settings) ? 'checked' : '' ?>>
                FANbox doar cu plata online cu cardul
            </label>
            <p style="margin:4px 0 0;color:var(--ax-text-3);font-size:12px;">
                Cu bifa pusă, la livrarea în FANbox clientul nu poate alege
                rambursul sau ordinul de plată, doar plata cu cardul. Fără nicio
                plată cu cardul pornită în Setări plăți, FANbox nu mai apare în checkout.
            </p>
        </div>
        <?php /* Ridicare personală de la sediu (portul 807058e; App\Support\RidicarePersonala). */ ?>
        <div style="grid-column:1/-1;border-top:1px solid var(--ax-linie);padding-top:12px;margin-top:4px;">
            <h3 style="margin:0 0 4px;">Ridicare personală de la sediu</h3>
            <p style="margin:0 0 8px;color:var(--ax-text-3);font-size:13px;">
                Cu bifa pusă și adresa sediului completată, în checkout apare opțiunea „Ridicare personală de la sediu".
                Comanda ridicată de client nu are cost de transport (nici taxă de km
                suplimentari) și nu primește niciodată AWB. Se cer doar datele de
                facturare; FANbox și adresa de livrare separată dispar, iar rambursul
                apare ca „Plată la ridicare (numerar sau card)".<?php if (\App\Support\Plugins::vizibil('erp')): ?> La aprobarea din
                ERP clientul primește singur emailul „Gata de ridicare” cu adresa și
                programul de mai jos (bifa de mai jos); butonul din Comenzi îl retrimite.<?php else: ?> Când comanda e
                pregătită, butonul „Gata de ridicare" din Comenzi îi trimite clientului
                emailul cu adresa și programul de mai jos.<?php endif; ?>
            </p>
            <label style="display:flex;align-items:center;gap:8px;">
                <input type="checkbox" name="shipping_pickup_enabled" value="1"
                       <?= ((string) ($settings['shipping_pickup_enabled'] ?? '0')) === '1' ? 'checked' : '' ?>>
                Oferă ridicare personală de la sediu (clientul alege la finalizarea comenzii)
            </label>
<?php if (\App\Support\Plugins::vizibil('erp')): ?>
            <label style="display:flex;align-items:center;gap:8px;margin-top:6px;">
                <input type="checkbox" name="shipping_pickup_auto_ready" value="1"
                       <?= \App\Support\RidicarePersonala::anuntAutomat($settings) ? 'checked' : '' ?>>
                Trimite automat emailul „Gata de ridicare” când comanda e aprobată în ERP (o singură dată; butonul din Comenzi rămâne pentru retrimitere)
            </label>
<?php endif; ?>
        </div>
        <div class="field">
            <label>Adresa sediului pentru ridicare</label>
            <input type="text" name="shipping_pickup_address" maxlength="255"
                   value="<?= htmlspecialchars(\App\Support\RidicarePersonala::adresa($settings), ENT_QUOTES) ?>">
            <p style="margin:4px 0 0;color:var(--ax-text-3);font-size:12px;">
                Apare în checkout, în confirmarea comenzii și în emailul „Gata de ridicare".
                Obligatorie: fără ea, opțiunea nu apare în checkout.
            </p>
        </div>
        <div class="field">
            <label>Program de ridicare</label>
            <textarea name="shipping_pickup_program" rows="3" maxlength="1000"
                      placeholder="ex. Luni–Vineri 09:00–17:00"><?= htmlspecialchars(\App\Support\RidicarePersonala::program($settings), ENT_QUOTES) ?></textarea>
            <p style="margin:4px 0 0;color:var(--ax-text-3);font-size:12px;">
                Text liber, apare la fel ca adresa. Gol = nu se afișează niciun program.
            </p>
        </div>
        <div class="field">
            <label>Tip serviciu FAN</label>
            <?php
            $fanServiceType = trim((string) ($settings['fan_service_type'] ?? 'Standard'));
            $fanServiceOptions = [
                'Standard',
                'Cont Colector',
                'RedCode',
                'Red code-Cont Colector',
                'Express Loco 1H',
                'Express Loco 1H-Cont Colector',
                'Express Loco 2H',
                'Express Loco 2H-Cont Colector',
                'Express Loco 4H',
                'Express Loco 4H-Cont Colector',
                'Express Loco 6H',
                'Express Loco 6H-Cont Colector',
                'CollectPoint',
                'CollectPoint Cont Colector',
                'FANbox',
                'FANbox Cont Colector',
                'Produse Albe',
                'Produse Albe-Cont Colector',
                'Transport Marfa',
                'Transport Marfa-Cont Colector',
                'Transport Marfa Produse Albe',
                'Transport Marfa Produse Albe-Cont Colector',
            ];
            if ($fanServiceType !== '' && !in_array($fanServiceType, $fanServiceOptions, true)) {
                array_unshift($fanServiceOptions, $fanServiceType);
            }
            ?>
            <select name="fan_service_type">
                <?php foreach ($fanServiceOptions as $service): ?>
                    <option value="<?= htmlspecialchars($service, ENT_QUOTES) ?>" <?= $service === $fanServiceType ? 'selected' : '' ?>>
                        <?= htmlspecialchars($service, ENT_QUOTES) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <small style="display:block;margin-top:4px;color:var(--ax-text-3);">Pentru livrările la adresă, plătite în avans (card, transfer).</small>
        </div>
        <div class="field">
            <label>Tip serviciu FAN pentru colete cu ramburs</label>
            <?php $fanServiceRamburs = trim((string) ($settings['fan_service_type_ramburs'] ?? 'Cont Colector')); ?>
            <select name="fan_service_type_ramburs">
                <option value="">— la fel ca serviciul de mai sus —</option>
                <?php foreach ($fanServiceOptions as $service): ?>
                    <option value="<?= htmlspecialchars($service, ENT_QUOTES) ?>" <?= $service === $fanServiceRamburs ? 'selected' : '' ?>>
                        <?= htmlspecialchars($service, ENT_QUOTES) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <small style="display:block;margin-top:4px;color:var(--ax-text-3);">
                Doar pe serviciile de „Cont Colector” FAN virează rambursul încasat în contul
                completat mai jos. Pe serviciul obișnuit AWB-ul se emite fără eroare, dar banii
                rămân fără drum spre bancă.
            </small>
        </div>
        <div class="field">
            <label>Tip serviciu FAN pentru FANbox</label>
            <?php $fanServiceFanbox = trim((string) ($settings['fan_service_type_fanbox'] ?? 'FANbox')); ?>
            <select name="fan_service_type_fanbox">
                <?php foreach ($fanServiceOptions as $service): ?>
                    <option value="<?= htmlspecialchars($service, ENT_QUOTES) ?>" <?= $service === $fanServiceFanbox ? 'selected' : '' ?>>
                        <?= htmlspecialchars($service, ENT_QUOTES) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <small style="display:block;margin-top:4px;color:var(--ax-text-3);">
                FAN nu acceptă livrarea în locker pe orice serviciu. Se folosește doar
                pentru comenzile trimise la FANbox; restul rămân pe serviciul de mai sus.
            </small>
        </div>
        <div class="field">
            <label>Tip serviciu FAN pentru FANbox cu ramburs</label>
            <?php $fanServiceFanboxRamburs = trim((string) ($settings['fan_service_type_fanbox_ramburs'] ?? 'FANbox Cont Colector')); ?>
            <select name="fan_service_type_fanbox_ramburs">
                <option value="">— la fel ca serviciul de FANbox —</option>
                <?php foreach ($fanServiceOptions as $service): ?>
                    <option value="<?= htmlspecialchars($service, ENT_QUOTES) ?>" <?= $service === $fanServiceFanboxRamburs ? 'selected' : '' ?>>
                        <?= htmlspecialchars($service, ENT_QUOTES) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <small style="display:block;margin-top:4px;color:var(--ax-text-3);">Coletul ridicat din locker și plătit la ridicare.</small>
        </div>
        <div class="field">
            <label>Plata transport (cotație FAN)</label>
            <?php $fanShippingPayer = trim((string) ($settings['fan_shipping_payer'] ?? 'recipient')); ?>
            <select name="fan_shipping_payer">
                <option value="recipient" <?= $fanShippingPayer === 'recipient' ? 'selected' : '' ?>>Destinatar</option>
                <option value="sender" <?= $fanShippingPayer === 'sender' ? 'selected' : '' ?>>Expeditor</option>
            </select>
        </div>
        <div class="field">
            <label>Plată ramburs</label>
            <?php $fanCodPayer = trim((string) ($settings['fan_cod_payer'] ?? 'sender')); ?>
            <select name="fan_cod_payer">
                <option value="sender" <?= $fanCodPayer === 'sender' ? 'selected' : '' ?>>Expeditor</option>
                <option value="recipient" <?= $fanCodPayer === 'recipient' ? 'selected' : '' ?>>Destinatar</option>
            </select>
        </div>
        <div class="field">
            <label>Bancă ramburs</label>
            <input type="text" name="fan_cod_bank" maxlength="120"
                   value="<?= htmlspecialchars((string) ($settings['fan_cod_bank'] ?? ''), ENT_QUOTES) ?>"
                   placeholder="ex. Banca Transilvania">
        </div>
        <div class="field">
            <label>IBAN ramburs</label>
            <input type="text" name="fan_cod_iban" maxlength="34"
                   value="<?= htmlspecialchars((string) ($settings['fan_cod_iban'] ?? ''), ENT_QUOTES) ?>"
                   placeholder="RO00BTRL...">
            <small>Contul în care FAN virează rambursul încasat. Lăsat gol, FAN
            decide singur cum întoarce banii — îi poate aduce și cash, prin curier.</small>
        </div>
        <div class="field">
            <label>Tip expediere pentru cotație</label>
            <?php $fanShipmentType = trim((string) ($settings['fan_shipment_type'] ?? 'parcel')); ?>
            <select name="fan_shipment_type">
                <option value="parcel" <?= $fanShipmentType === 'parcel' ? 'selected' : '' ?>>Colet</option>
                <option value="envelope" <?= $fanShipmentType === 'envelope' ? 'selected' : '' ?>>Plic</option>
            </select>
        </div>
        <div class="field">
            <label>Număr colete</label>
            <input type="number" step="1" min="0" max="999" name="fan_parcel_count"
                   value="<?= htmlspecialchars((string) ($settings['fan_parcel_count'] ?? '1'), ENT_QUOTES) ?>">
        </div>
        <div class="field">
            <label>Kg maxim pe colet</label>
            <input type="number" step="0.1" min="0" max="999" name="fan_kg_max_colet"
                   value="<?= htmlspecialchars((string) ($settings['fan_kg_max_colet'] ?? '13'), ENT_QUOTES) ?>">
            <small>Peste greutatea asta, comanda pleacă în mai multe colete.
            FAN taxează suplimentar coletele declarate sub greutatea reală.
            0 = fără împărțire automată.<?= \App\Support\Plugins::vizibil('erp') ? " Numărul calculat se poate schimba pe\n            fiecare comandă din ERP, înainte de aprobare." : '' ?></small>
        </div>
        <div class="field">
            <label>Număr plicuri</label>
            <input type="number" step="1" min="0" max="999" name="fan_envelope_count"
                   value="<?= htmlspecialchars((string) ($settings['fan_envelope_count'] ?? '0'), ENT_QUOTES) ?>">
        </div>
        <div class="field" style="grid-column:1/-1;">
            <label>Opțiuni FAN (selectare multiplă)</label>
            <?php
            $fanOptionCodesRaw = trim((string) ($settings['fan_option_codes'] ?? ''));
            $fanOptionCodesSelected = array_values(array_filter(array_map('trim', explode(',', mb_strtoupper($fanOptionCodesRaw)))));
            $fanOptionChoices = [
                'A' => 'A - Deschidere la livrare',
                'B' => 'B - oPOD',
                'C' => 'C - Depunere sediu FAN',
                'D' => 'D - Livrare sediu FAN',
                'E' => 'E - DropOff PayPoint',
                'F' => 'F - Livrare magazin PayPoint',
                'M' => 'M - SMS Business',
                'O' => 'O - Pick-up Prealert',
                'P' => 'P - Prealert',
                'S' => 'S - Livrare sâmbătă',
                'V' => 'V - PickUp FANbox',
                'W' => 'W - DropOff FANbox',
                'X' => 'X - ePOD',
                'Y' => 'Y - mPOS',
            ];
            ?>
            <select name="fan_option_codes[]" multiple size="8">
                <?php foreach ($fanOptionChoices as $code => $label): ?>
                    <option value="<?= htmlspecialchars($code, ENT_QUOTES) ?>" <?= in_array($code, $fanOptionCodesSelected, true) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($label, ENT_QUOTES) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <small style="color:var(--ax-text-3);">Ține apăsat Ctrl/Cmd pentru selecție multiplă.</small>
        </div>
        <div class="field">
            <label>Valoare declarată (impactează costul de asigurare)</label>
            <?php $fanDeclaredValueMode = trim((string) ($settings['fan_declared_value_mode'] ?? 'order_total')); ?>
            <select name="fan_declared_value_mode">
                <option value="order_total" <?= $fanDeclaredValueMode === 'order_total' ? 'selected' : '' ?>>Total comandă</option>
                <option value="zero" <?= $fanDeclaredValueMode === 'zero' ? 'selected' : '' ?>>0 (fără asigurare suplimentară)</option>
                <option value="none" <?= $fanDeclaredValueMode === 'none' ? 'selected' : '' ?>>Nu trimite câmpul</option>
            </select>
        </div>
        <div class="field">
            <label>Greutate fallback (kg)</label>
            <input type="number" step="0.01" min="0.1" name="fan_default_weight_kg"
                   value="<?= htmlspecialchars((string) $settings['fan_default_weight_kg'], ENT_QUOTES) ?>">
        </div>
        <div class="field">
            <label>Lungime colet (cm)</label>
            <input type="number" step="0.1" min="1" name="fan_parcel_length_cm"
                   value="<?= htmlspecialchars((string) $settings['fan_parcel_length_cm'], ENT_QUOTES) ?>">
        </div>
        <div class="field">
            <label>Lățime colet (cm)</label>
            <input type="number" step="0.1" min="1" name="fan_parcel_width_cm"
                   value="<?= htmlspecialchars((string) $settings['fan_parcel_width_cm'], ENT_QUOTES) ?>">
        </div>
        <div class="field">
            <label>Înălțime colet (cm)</label>
            <input type="number" step="0.1" min="1" name="fan_parcel_height_cm"
                   value="<?= htmlspecialchars((string) $settings['fan_parcel_height_cm'], ENT_QUOTES) ?>">
        </div>
        <div class="field" style="grid-column:1/-1;">
            <label>Punct de ridicare FAN (opțional)</label>
            <input type="text" name="fan_pickup_point"
                   value="<?= htmlspecialchars((string) $settings['fan_pickup_point'], ENT_QUOTES) ?>"
                   placeholder="Doar dacă folosești ridicare din punct fix">
        </div>

        <div class="field">
            <label style="display:flex;align-items:center;gap:8px;">
                <input type="checkbox" name="shipping_include_coupons" value="1"
                    <?= ((string) $settings['shipping_include_coupons']) === '1' ? 'checked' : '' ?>>
                Include cupoanele în pragul de transport gratuit
            </label>
        </div>
        <div class="field">
            <label style="display:flex;align-items:center;gap:8px;">
                <input type="checkbox" name="fan_live_tariff_enabled" value="1"
                    <?= ((string) ($settings['fan_live_tariff_enabled'] ?? '0')) === '1' ? 'checked' : '' ?>>
                Folosește tarif FAN live la plasarea comenzii
            </label>
        </div>
        <div class="field">
            <label style="display:flex;align-items:center;gap:8px;">
                <input type="checkbox" name="fan_awb_auto" value="1"
                    <?= ((string) $settings['fan_awb_auto']) === '1' ? 'checked' : '' ?>>
                Generare AWB automată (în lucru, acum folosește buton manual din Comenzi)
            </label>
        </div>
        <div class="field" style="grid-column:1/-1;">
            <label style="display:flex;align-items:center;gap:8px;">
                <input type="checkbox" name="fan_awb_single" value="1"
                    <?= ((string) ($settings['fan_awb_single'] ?? '1')) === '1' ? 'checked' : '' ?>>
                Un singur AWB pe comandă, chiar dacă marfa vine din mai multe depozite
            </label>
            <small style="color:var(--ax-text-3);">
                Bifat, comanda pleacă într-un singur colet, cu un singur cod de urmărire — marfa se adună
                înainte de expediere, iar clientul primește o singură livrare. Debifat, se emite câte un AWB
                per depozit, iar rambursul întreg merge pe primul colet.
            </small>
        </div>

        <?php
        // Depozitele (gestiunile) legate de site în ERP: câte o adresă de
        // ridicare pentru fiecare. Secțiunea apare doar când ERP-ul răspunde
        // și are gestiuni legate.
        $erpDepozite = is_array($erpDepozite ?? null) ? $erpDepozite : [];
        $fanDepozite = json_decode((string) ($settings['fan_depozite_json'] ?? ''), true);
        $fanDepozite = is_array($fanDepozite) ? $fanDepozite : [];
        ?>
        <?php if ($erpDepozite !== []): ?>
            <article class="panel" style="grid-column:1/-1;margin:12px 0 0;">
                <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                    <div>
                        <h3 style="margin:0;">Adrese de ridicare per depozit</h3>
                        <p style="margin:6px 0 0;color:var(--ax-text-3);">
                            Depozitele legate de site în ERP<?= ($erpGestiuniPeJudete ?? false) ? ', cu alocare pe județe' : '' ?>.
                            Comenzile din județele unui depozit pleacă de la adresa lui;
                            depozitele fără adresă completă folosesc expeditorul global de mai sus.
                        </p>
                    </div>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;">
                        <a class="btn btn-secondary" href="/admin/settings/shipping/judete/export"
                           title="Descarcă județele FAN pentru importul din ERP (Liste de referință → Județe)">
                            ⭳ Export Județe
                        </a>
                        <a class="btn btn-secondary" href="/admin/settings/shipping/localitati/export"
                           title="Descarcă localitățile FAN pentru importul din ERP (Liste de referință → Localități)">
                            ⭳ Export Localități
                        </a>
                    </div>
                </div>
            </article>
            <?php foreach ($erpDepozite as $depozit): ?>
                <?php
                $depozitId = (string) ($depozit['id'] ?? '');
                $depozitAdresa = is_array($fanDepozite[$depozitId] ?? null) ? $fanDepozite[$depozitId] : [];
                $depozitJudete = array_map('strval', (array) ($depozit['judete'] ?? []));
                $fieldName = static fn (string $key): string => 'fan_depozit[' . htmlspecialchars($depozitId, ENT_QUOTES) . '][' . $key . ']';
                $fieldValue = static fn (string $key): string => htmlspecialchars((string) ($depozitAdresa[$key] ?? ''), ENT_QUOTES);
                ?>
                <div style="grid-column:1/-1;margin-top:6px;">
                    <h3 style="margin:0 0 2px;"><?= htmlspecialchars((string) ($depozit['name'] ?? ''), ENT_QUOTES) ?></h3>
                    <small style="color:var(--ax-text-3);">
                        <?= $depozitJudete !== [] ? ('Județe: ' . htmlspecialchars(implode(', ', $depozitJudete), ENT_QUOTES)) : 'Fără județe alocate în ERP.' ?>
                    </small>
                </div>
                <div class="field" data-fan-address>
                    <?php $renderCampJudet('fan_depozit[' . $depozitId . '][county]', (string) ($depozitAdresa['county'] ?? '')); ?>
                </div>
                <div class="field" data-fan-address>
                    <?php $renderCampLocalitate('fan_depozit[' . $depozitId . '][locality]', (string) ($depozitAdresa['locality'] ?? ''), 'fan_depozit[' . $depozitId . '][county]'); ?>
                </div>
                <div class="field">
                    <label>Stradă (cu număr)</label>
                    <input type="text" name="<?= $fieldName('street') ?>" value="<?= $fieldValue('street') ?>">
                </div>
                <div class="field">
                    <label>Cod poștal</label>
                    <input type="text" name="<?= $fieldName('zip_code') ?>" value="<?= $fieldValue('zip_code') ?>">
                </div>
                <div class="field">
                    <label>Contact (opțional, altfel expeditorul global)</label>
                    <input type="text" name="<?= $fieldName('name') ?>" value="<?= $fieldValue('name') ?>" placeholder="Nume">
                </div>
                <div class="field">
                    <label>Telefon (opțional)</label>
                    <input type="text" name="<?= $fieldName('phone') ?>" value="<?= $fieldValue('phone') ?>">
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <div style="grid-column:1/-1;">
            <button class="btn" type="submit">Salvează setările de livrare</button>
        </div>
    </form>
            </div>
        </section>
    </div>
    <div class="adm-tab-panou" data-adm-tab-panou="fan"<?= $tabLivrare !== 'fan' ? ' hidden' : '' ?>>
        <section class="adm-sectiune" id="livrare-cont-fan" aria-labelledby="livrare-cont-fan-titlu">
            <header class="adm-sectiune__antet">
                <div>
                    <h2 class="adm-sectiune__titlu" id="livrare-cont-fan-titlu">Contul FAN Courier și expeditorul</h2>
                    <p class="adm-sectiune__descriere">Credențialele FAN API și datele expeditorului pentru AWB. Se salvează împreună cu setările de livrare.</p>
                </div>
            </header>
            <div class="adm-sectiune__corp">
                <div class="form-grid">
                    <div style="grid-column:1/-1;">
                        <h3 style="margin:0 0 8px;">Autentificare FAN API</h3>
                    </div>
        <?php ob_start(); ?>
        <div class="field">
            <label>Client ID FAN *</label>
            <input type="number" step="1" min="1" name="fan_client_id"
                   value="<?= htmlspecialchars((string) ($settings['fan_client_id'] ?? ''), ENT_QUOTES) ?>">
        </div>
        <div class="field">
            <label>Username FAN API *</label>
            <input type="text" name="fan_api_username"
                   value="<?= htmlspecialchars((string) ($settings['fan_api_username'] ?? ''), ENT_QUOTES) ?>">
        </div>
        <div class="field">
            <label>Parolă FAN API *</label>
            <input type="password" name="fan_api_password"
                   value="<?= htmlspecialchars((string) ($settings['fan_api_password'] ?? ''), ENT_QUOTES) ?>">
        </div>

        <div style="grid-column:1/-1;margin-top:6px;">
            <h3 style="margin:0 0 8px;">Date expeditor (opțional, recomandat pentru AWB)</h3>
        </div>
        <div class="field">
            <label>Nume expeditor</label>
            <input type="text" name="fan_sender_name"
                   value="<?= htmlspecialchars((string) ($settings['fan_sender_name'] ?? ''), ENT_QUOTES) ?>">
        </div>
        <div class="field">
            <label>Telefon expeditor</label>
            <input type="text" name="fan_sender_phone"
                   value="<?= htmlspecialchars((string) ($settings['fan_sender_phone'] ?? ''), ENT_QUOTES) ?>">
        </div>
        <div class="field">
            <label>Email expeditor</label>
            <input type="email" name="fan_sender_email"
                   value="<?= htmlspecialchars((string) ($settings['fan_sender_email'] ?? ''), ENT_QUOTES) ?>">
        </div>
        <div class="field" data-fan-address>
            <?php $renderCampJudet('fan_sender_county', (string) ($settings['fan_sender_county'] ?? ''), 'Județ expeditor'); ?>
        </div>
        <div class="field" data-fan-address>
            <?php $renderCampLocalitate('fan_sender_locality', (string) ($settings['fan_sender_locality'] ?? ''), 'fan_sender_county', 'Localitate expeditor'); ?>
        </div>
        <div class="field">
            <label>Stradă expeditor</label>
            <input type="text" name="fan_sender_street"
                   value="<?= htmlspecialchars((string) ($settings['fan_sender_street'] ?? ''), ENT_QUOTES) ?>">
        </div>
        <div class="field">
            <label>Nr expeditor</label>
            <input type="text" name="fan_sender_street_no"
                   value="<?= htmlspecialchars((string) ($settings['fan_sender_street_no'] ?? ''), ENT_QUOTES) ?>">
        </div>
        <div class="field">
            <label>Cod poștal expeditor</label>
            <input type="text" name="fan_sender_zip_code"
                   value="<?= htmlspecialchars((string) ($settings['fan_sender_zip_code'] ?? ''), ENT_QUOTES) ?>">
        </div>
        <?php
        // Fiecare control al bucății e al formularului de livrare (form=), ca cererea să rămână aceeași.
        echo preg_replace('/<(input|select|textarea|button)\b(?![^>]*\bform=)/', '<$1 form="setari-livrare-form"', (string) ob_get_clean());
        ?>
                    <div style="grid-column:1/-1;">
                        <button class="btn" type="submit" form="setari-livrare-form">Salvează contul FAN și setările de livrare</button>
                    </div>
                </div>
            </div>
        </section>
        <section class="adm-sectiune" id="livrare-fan-localities" aria-labelledby="livrare-fan-localities-titlu">
            <header class="adm-sectiune__antet">
                <div>
                    <h2 class="adm-sectiune__titlu" id="livrare-fan-localities-titlu">Localități FAN</h2>
                    <p class="adm-sectiune__descriere">
            Nomenclatorul de localități folosit în checkout (dropdown cu căutare). Se ia direct de la FAN,
            o dată cu lista de localități cu km suplimentari.
                    </p>
                </div>
            </header>
            <div class="adm-sectiune__corp">
        <?php $stareLocalitati = is_array($fanSyncLocalitati ?? null) ? $fanSyncLocalitati : []; ?>
        <?php $renderSincronizareFan('localitati', $stareLocalitati, 'fan-localities', 'Sincronizează localitățile din FAN'); ?>
        <p style="margin:8px 0 6px;color:var(--ax-text-3);font-size:13px;">
            Rezervă: import din fișierul descărcat din selfAWB, cu coloanele <strong>Localitate</strong> și <strong>Judet</strong>.
            Se adaugă la lista existentă; următoarea sincronizare din FAN o înlocuiește.
        </p>
        <form method="post" action="/admin/settings/shipping/localities/import" enctype="multipart/form-data" style="display:grid;gap:8px;max-width:520px;">
            <input type="file" name="fan_localities_file" accept=".csv,.xlsx" required>
            <button class="btn btn-secondary" type="submit">Importă localități FAN din fișier</button>
        </form>
        <p style="margin:8px 0 0;color:var(--ax-text-3);font-size:13px;">
            Total localități: <strong><?= (int) ($fanLocalitiesCount ?? 0) ?></strong>
        </p>
            </div>
        </section>
        <section class="adm-sectiune" id="livrare-fan-streets" aria-labelledby="livrare-fan-streets-titlu">
            <header class="adm-sectiune__antet">
                <div>
                    <h2 class="adm-sectiune__titlu" id="livrare-fan-streets-titlu">Lista străzi</h2>
                    <p class="adm-sectiune__descriere">
            Străzile din nomenclatorul FAN, folosite pentru validări suplimentare. Lista are peste o sută de
            pagini la FAN: din buton se aduce pe bucăți (pagina se reîncarcă singură până la final), iar
            cronul de noapte o aduce toată.
                    </p>
                </div>
            </header>
            <div class="adm-sectiune__corp">
        <?php $stareStrazi = is_array($fanSyncStrazi ?? null) ? $fanSyncStrazi : []; ?>
        <?php $renderSincronizareFan('strazi', $stareStrazi, 'fan-streets', 'Sincronizează străzile din FAN'); ?>
        <p style="margin:8px 0 6px;color:var(--ax-text-3);font-size:13px;">
            Rezervă: import din fișierul de străzi FAN (ex: tab-ul „Streets Bucuresti”).
            Se adaugă la lista existentă; următoarea sincronizare din FAN o înlocuiește.
        </p>
        <form method="post" action="/admin/settings/shipping/streets/import" enctype="multipart/form-data" style="display:grid;gap:8px;max-width:520px;">
            <input type="file" name="fan_streets_file" accept=".csv,.xlsx" required>
            <button class="btn btn-secondary" type="submit">Importă lista străzi din fișier</button>
        </form>
        <p style="margin:8px 0 0;color:var(--ax-text-3);font-size:13px;">
            Total străzi: <strong><?= (int) ($fanStreetsCount ?? 0) ?></strong>
        </p>
            </div>
        </section>
        <section class="adm-sectiune" id="livrare-fan-extra-km" aria-labelledby="livrare-fan-extra-km-titlu">
            <header class="adm-sectiune__antet">
                <div>
                    <h2 class="adm-sectiune__titlu" id="livrare-fan-extra-km-titlu">Localități cu km suplimentari</h2>
                    <p class="adm-sectiune__descriere">
            Comenzile către aceste localități primesc taxa de km suplimentari (Setări de livrare → prețuri fixe).
            Lista se reface la fiecare sincronizare a localităților: intră doar localitățile pe care FAN le are
            cu km suplimentari (<code>exteriorKm</code> &gt; 0).
                    </p>
                </div>
            </header>
            <div class="adm-sectiune__corp">
        <?php $totalKm = (int) ($fanExtraKmCount ?? 0); ?>
        <?php
            // Din FAN, peste jumătate din localități (satele) au km
            // suplimentari, deci un număr mare nu e în sine o greșeală. Greșeala
            // e lista care are aproape toate localitățile din nomenclator.
            $totalLocalitati = (int) ($fanLocalitiesCount ?? 0);
            $pareListaCompleta = $totalKm > \App\Support\FanNomenclator::PRAG_LISTA_COMPLETA
                && ($totalLocalitati === 0 || $totalKm >= $totalLocalitati * 0.95);
        ?>
        <?php if ($pareListaCompleta): ?>
            <p style="margin:0 0 12px;padding:10px 12px;border-radius:8px;background:var(--ax-eroare-fundal);border:1px solid var(--ax-eroare-linie);color:var(--ax-eroare);font-size:13px;">
                Lista are <strong><?= $totalKm ?></strong> de localități — pare lista completă FAN, nu doar cele cu
                km suplimentari, așa că aproape orice comandă primește taxa. Apasă „Sincronizează din FAN” de mai jos.
            </p>
        <?php endif; ?>
        <?php $renderSincronizareFan('localitati', $stareLocalitati, 'fan-extra-km', 'Sincronizează din FAN (localități + km suplimentari)'); ?>
        <p style="margin:8px 0 6px;color:var(--ax-text-3);font-size:13px;">
            Rezervă: import din fișier. Fișierul <strong>înlocuiește</strong> lista. Dacă are o coloană de km
            (ex. „exteriorKm”, „Km exteriori”), intră doar localitățile cu km &gt; 0; fără ea intră toate rândurile,
            deci fișierul trebuie să conțină doar localitățile cu taxă. Următoarea sincronizare din FAN înlocuiește importul.
        </p>
        <form method="post" action="/admin/settings/shipping/extra-km/import" enctype="multipart/form-data" style="display:grid;gap:8px;max-width:520px;">
            <input type="file" name="fan_localities_km_file" accept=".csv,.xlsx" required>
            <button class="btn btn-secondary" type="submit">Importă localități cu km suplimentari din fișier</button>
        </form>
        <p style="margin:8px 0 0;color:var(--ax-text-3);font-size:13px;">
            Total localități cu km suplimentari: <strong><?= $totalKm ?></strong>
        </p>
            </div>
        </section>
        <section class="adm-sectiune" id="livrare-fanbox" aria-labelledby="livrare-fanbox-titlu">
            <header class="adm-sectiune__antet">
                <div>
                    <h2 class="adm-sectiune__titlu" id="livrare-fanbox-titlu">Puncte FANbox</h2>
                    <p class="adm-sectiune__descriere">
            Lista lockerelor la care poate alege clientul livrarea. Ia-o direct de la FAN:
            doar acolo vine și <strong>id-ul punctului</strong>, iar fără el AWB-ul pentru un colet
            la locker este respins de FAN cu „fanBoxIsInvalid".
                    </p>
                </div>
            </header>
            <div class="adm-sectiune__corp">
        <?php $cuIdFan = (int) ($fanLockersCuIdFan ?? 0); $totalLockere = (int) ($fanLockersCount ?? 0); ?>
        <form method="post" action="/admin/settings/shipping/fanbox/sync" style="margin:0 0 14px;">
            <button class="btn" type="submit">Sincronizează punctele FANbox din FAN</button>
        </form>
        <?php if ($totalLockere > 0 && $cuIdFan === 0): ?>
            <p style="margin:0 0 12px;padding:10px 12px;border-radius:8px;background:var(--ax-eroare-fundal);border:1px solid var(--ax-eroare-linie);color:var(--ax-eroare);font-size:13px;">
                Niciun punct din nomenclator nu are id-ul de la FAN. Comenzile cu livrare la FANbox
                <strong>nu pot primi AWB</strong> până nu apeși butonul de sincronizare de mai sus.
            </p>
        <?php endif; ?>
        <p style="margin:0 0 10px;color:var(--ax-text-3);font-size:13px;">
            Importul din fișierul primit de la FAN rămâne disponibil, dar fișierul lor nu conține
            id-urile punctelor: e bun doar pentru completat adrese, nu ține locul sincronizării.
            Are nevoie de un rând de antet cu cel puțin <strong>judet</strong> și
            <strong>localitate</strong>; opțional <strong>cod</strong>, <strong>denumire</strong>,
            <strong>adresa</strong>.
        </p>
        <form method="post" action="/admin/settings/shipping/fanbox/import" enctype="multipart/form-data" style="display:grid;gap:8px;max-width:520px;">
            <input type="file" name="fan_lockers_file" accept=".csv,.xlsx" required>
            <button class="btn btn-secondary" type="submit">Importă puncte FANbox din fișier</button>
        </form>
        <p style="margin:8px 0 0;color:var(--ax-text-3);font-size:13px;">
            Puncte active în nomenclator: <strong><?= $totalLockere ?></strong>,
            din care cu id de la FAN (pot primi AWB): <strong><?= $cuIdFan ?></strong>,
            cu coordonate (pentru hartă): <strong><?= (int) ($fanLockersCuCoordonate ?? 0) ?></strong>
        </p>
        <?php $judeteLockere = is_array($fanLockersJudete ?? null) ? $fanLockersJudete : []; ?>
        <?php if ($judeteLockere !== []): ?>
            <details style="margin:8px 0 0;">
                <summary style="cursor:pointer;color:var(--ax-text-3);font-size:13px;">
                    Județe în nomenclator (<?= count($judeteLockere) ?>)
                </summary>
                <p style="margin:6px 0 0;color:var(--ax-text-3);font-size:12px;line-height:1.7;">
                    <?php foreach ($judeteLockere as $judet => $cate): ?>
                        <span style="display:inline-block;margin-right:10px;"><?= htmlspecialchars((string) $judet, ENT_QUOTES) ?> (<?= (int) $cate ?>)</span>
                    <?php endforeach; ?>
                </p>
            </details>
        <?php endif; ?>
        <p style="margin:6px 0 0;color:var(--ax-text-3);font-size:13px;">
            Punctele care nu mai apar într-un import ulterior se dezactivează, nu se șterg —
            comenzile vechi trebuie să rămână explicabile.
        </p>
            </div>
        </section>
    </div>
</div>

<script>
(() => {
    // WP-35 (IA-08): contul FAN și expeditorul stau în tab-ul „Curier FAN”, dar fac parte din același formular ca setările de
    // livrare (atributul form=, aceeași cerere ca înainte). După salvare, pagina se întoarce la tab-ul din care s-a salvat.
    const form = document.getElementById('setari-livrare-form');
    const tab = document.getElementById('shipping-settings-tab-input');
    if (!(form instanceof HTMLFormElement) || !(tab instanceof HTMLInputElement)) {
        return;
    }
    form.addEventListener('submit', (event) => {
        const buton = event.submitter;
        tab.value = buton instanceof HTMLElement && buton.closest('[data-adm-tab-panou="fan"]') ? 'fan-api' : 'delivery-settings';
    });
})();

/**
 * Sugestii de localități FAN pentru câmpurile de adresă (expeditor global și
 * depozite). Lista vine din nomenclatorul importat pe site, filtrată după
 * județul ales alături, ca adresa salvată să fie exact una acceptată de FAN.
 */
(() => {
    const combos = Array.from(document.querySelectorAll('[data-fan-combo]'));
    if (combos.length === 0) {
        return;
    }

    const cache = new Map();

    const suggest = async (county, query) => {
        const key = county + '||' + query;
        if (cache.has(key)) {
            return cache.get(key);
        }
        const url = '/admin/settings/shipping/localities/search?county='
            + encodeURIComponent(county) + '&q=' + encodeURIComponent(query);
        try {
            const response = await fetch(url, { credentials: 'same-origin' });
            if (!response.ok) {
                return [];
            }
            const data = await response.json();
            const items = Array.isArray(data.items) ? data.items : [];
            cache.set(key, items);
            return items;
        } catch (error) {
            return [];
        }
    };

    combos.forEach((combo) => {
        const input = combo.querySelector('[data-fan-combo-input]');
        const hidden = combo.querySelector('[data-fan-combo-value]');
        const list = combo.querySelector('[data-fan-combo-list]');
        const toggle = combo.querySelector('[data-fan-combo-toggle]');
        if (!input || !hidden || !list) {
            return;
        }

        const countyName = String(input.getAttribute('data-county-field') || '').trim();
        const countyField = countyName !== ''
            ? document.querySelector('[name="' + countyName + '"]')
            : null;

        let optiuni = [];
        let activ = -1;
        let timer = null;

        const county = () => (countyField ? String(countyField.value || '').trim() : '');

        const inchide = () => {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            activ = -1;
        };

        const marcheaza = () => {
            Array.from(list.children).forEach((el, i) => {
                el.classList.toggle('is-active', i === activ);
            });
            if (activ >= 0 && list.children[activ]) {
                list.children[activ].scrollIntoView({ block: 'nearest' });
            }
        };

        const alege = (valoare) => {
            input.value = valoare;
            hidden.value = valoare;
            inchide();
        };

        const deseneaza = () => {
            list.innerHTML = '';
            if (county() === '') {
                const gol = document.createElement('div');
                gol.className = 'fan-combo__empty';
                gol.textContent = 'Alege întâi județul.';
                list.appendChild(gol);
            } else if (optiuni.length === 0) {
                const gol = document.createElement('div');
                gol.className = 'fan-combo__empty';
                gol.textContent = 'Nicio localitate FAN care să se potrivească.';
                list.appendChild(gol);
            } else {
                optiuni.forEach((item) => {
                    const el = document.createElement('div');
                    el.className = 'fan-combo__option';
                    el.setAttribute('role', 'option');
                    el.textContent = item;
                    // mousedown, nu click: blur-ul input-ului ar închide lista întâi.
                    el.addEventListener('mousedown', (event) => {
                        event.preventDefault();
                        alege(item);
                    });
                    list.appendChild(el);
                });
            }
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            activ = -1;
        };

        const incarca = async () => {
            if (county() === '') {
                optiuni = [];
                deseneaza();
                return;
            }
            optiuni = await suggest(county(), String(input.value || '').trim());
            deseneaza();
        };

        const incarcaMaiTarziu = () => {
            if (timer !== null) {
                window.clearTimeout(timer);
            }
            timer = window.setTimeout(incarca, 180);
        };

        input.addEventListener('input', () => {
            // Textul scris rămâne valoarea salvată chiar dacă nu alege din listă;
            // la salvare, serverul îl potrivește cu nomenclatorul FAN.
            hidden.value = input.value;
            incarcaMaiTarziu();
        });
        input.addEventListener('focus', incarca);
        input.addEventListener('blur', () => {
            window.setTimeout(inchide, 120);
        });

        input.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (list.hidden) {
                    void incarca();
                    return;
                }
                const total = optiuni.length;
                if (total === 0) {
                    return;
                }
                activ = event.key === 'ArrowDown'
                    ? (activ + 1) % total
                    : (activ <= 0 ? total - 1 : activ - 1);
                marcheaza();
                return;
            }
            if (event.key === 'Enter' && !list.hidden && activ >= 0 && optiuni[activ]) {
                event.preventDefault();
                alege(optiuni[activ]);
                return;
            }
            if (event.key === 'Escape') {
                inchide();
            }
        });

        if (toggle) {
            toggle.addEventListener('mousedown', (event) => {
                event.preventDefault();
                if (list.hidden) {
                    input.focus();
                    void incarca();
                } else {
                    inchide();
                }
            });
        }

        if (countyField) {
            countyField.addEventListener('change', () => {
                // Alt județ, alte localități: ce era scris nu mai e valabil.
                input.value = '';
                hidden.value = '';
                optiuni = [];
                inchide();
            });
        }
    });

    document.addEventListener('click', (event) => {
        combos.forEach((combo) => {
            if (!combo.contains(event.target)) {
                const list = combo.querySelector('[data-fan-combo-list]');
                if (list) {
                    list.hidden = true;
                }
            }
        });
    });
})();
</script>
