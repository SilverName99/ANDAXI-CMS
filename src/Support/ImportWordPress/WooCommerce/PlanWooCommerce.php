<?php

declare(strict_types=1);

namespace App\Support\ImportWordPress\WooCommerce;

use App\Support\ImportWordPress\Plan;
use App\Support\WpCompat;
use App\Support\WordPressDumpReader;
use PDO;

/**
 * Planul părții `magazin` a importului WordPress pentru un site cu WooCommerce (pista D a mutării unui site WooCommerce;
 * docs/MAGAZIN-WC.md, „D. Datele magazinului”): ce ajunge în catalog, conturi, comenzi, cupoane și descărcări, citit din baza
 * WordPress doar pentru citire (SursaWooCommerce), fără nicio scriere. Rândurile sunt deja în forma tabelelor CMS-ului; legăturile
 * dintre ele (produsul unei linii, contul unei comenzi, comanda unei permisiuni) rămân pe id-urile WooCommerce și le face scrierea
 * (ScriereWooCommerce), după cheile `wc_id` / `wp_user_id`.
 *
 *  - produsele simple (cu prețul, reducerea — una programată doar în perioada ei, în forma coșului —, stocul, TVA-ul din setările
 *    WooCommerce, greutatea, poza, galeria, categoriile, vizibilitatea, fișierele descărcabile); ciornele și cele private devin inactive;
 *  - conturile clienților (fără conturile doar de personal fără nicio comandă), cu parola WordPress (hash-ul, pe care login-ul îl
 *    știe: WordPressPassword), adresele de facturare și de livrare, clientul Stripe și cardurile salvate;
 *  - comenzile (fără ciorne, coș și gunoi), cu starea WooCommerce trecută în stările CMS-ului, sumele (cu taxa lor), adresele, plata,
 *    liniile (înaintea cuponului, ca ale coșului de aici, cu datele lor), notele și rambursările;
 *  - cupoanele, cu regulile lor și cine le-a folosit (amprenta adresei, niciodată adresa); unul legat doar de produse sau categorii
 *    care nu se importă intră inactiv;
 *  - permisiunile de descărcare și jurnalul lor (fără IP).
 *
 * NU (importul nu poate porni): un site fără wp-compat.json → magazin_wc (adauga()), un produs care nu e simplu (variabil, grupat,
 * extern: vânzarea lor e a altor piste), o stare sau un tip de comandă necunoscute (și abonamentele), o comandă în altă monedă decât a
 * magazinului, o linie de alt tip decât cele știute, un tip de cupon necunoscut, două conturi cu aceeași adresă, două produse
 * publicate cu același slug (o ciornă primește alt slug), două comenzi cu același număr, două cupoane cu același cod (fără majuscule
 * și diacritice, ca baza); un card al altui procesator doar se sare (avertisment); cu baza site-ului (verificaSite()), și un slug de produs, o adresă de cont, un număr de comandă sau un cod de cupon
 * deja folosite pe site de rânduri care nu vin din acest WooCommerce. Ieșirea planului are doar numere și id-uri, niciodată o adresă sau un nume.
 */
final class PlanWooCommerce
{
    /** Starea WooCommerce → starea comenzii CMS și starea plății. */
    public const STARI = [
        'wc-pending' => ['pending_payment', 'unpaid'],
        'wc-processing' => ['processing', 'paid'],
        'wc-on-hold' => ['pending', 'unpaid'],
        'wc-completed' => ['completed', 'paid'],
        'wc-cancelled' => ['cancelled', 'unpaid'],
        'wc-refunded' => ['refunded', 'refunded'],
        'wc-failed' => ['failed', 'failed'],
    ];
    /** Stările care nu sunt comenzi (ciorna checkout-ului, coșul de gunoi, ciorna automată): nu se importă. */
    public const STARI_SARITE = ['wc-checkout-draft', 'trash', 'auto-draft', 'draft'];
    /** Metoda de plată WooCommerce → cea a CMS-ului (altele rămân cu id-ul WooCommerce). */
    public const METODE = ['stripe' => 'stripe', 'stripe_cc' => 'stripe', 'bacs' => 'bank_transfer', 'cod' => 'cod', 'cheque' => 'bank_transfer'];
    /** Tipurile de cupon WooCommerce → tipul CMS (enum fixed / percent); tipul exact rămâne în `wc_tip`. */
    public const TIPURI_CUPON = ['percent' => 'percent', 'fixed_cart' => 'fixed', 'fixed_product' => 'fixed'];
    /** Liniile știute ale unei comenzi; altele (de exemplu ale unui plugin) = NU. */
    public const TIPURI_LINIE = ['line_item', 'shipping', 'fee', 'coupon', 'tax'];
    /** Rolurile doar de personal: un cont care are doar astfel de roluri și nicio comandă nu se importă ca client. */
    public const ROLURI_PERSONAL = ['administrator', 'editor', 'author', 'contributor', 'shop_manager', 'wpseo_manager', 'wpseo_editor', 'translator'];
    /** Procesatorii cardurilor salvate. */
    public const PROCESATORI = ['stripe' => 'stripe', 'stripe_cc' => 'stripe', 'stripe_sepa' => 'stripe'];

    /** @var list<string> */
    public array $probleme = [];
    /** @var list<string> */
    public array $avertismente = [];
    /** @var list<string> */
    public array $info = [];
    /** Afișarea magazinului (formatul prețului, paginile; setarea `magazin_wc`, MagazinWc\Setari). @var array<string, mixed> */
    public array $afisare = [];
    /** @var list<array<string, mixed>> */
    public array $categorii = [];
    /** @var list<array<string, mixed>> */
    public array $produse = [];
    /**
     * Fișierele de descărcat ale produselor; unul din dosarul protejat al WooCommerce (`uploads/woocommerce_uploads/`) are și `sursa`:
     * calea lui pe disc, de unde importul îl copiază în dosarul privat al site-ului nou (pista I).
     *
     * @var list<array<string, mixed>>
     */
    public array $fisiere = [];
    /**
     * Setările site-ului nou scrise doar dacă lipsesc (pista I: descărcarea cere contul, destinatarii emailului „Comandă nouă”), ca o
     * schimbare făcută apoi în panou să rămână la un reimport.
     *
     * @var array<string, string>
     */
    public array $setariNoi = [];
    /**
     * Datele produselor-eveniment (pista K, pluginul `date_evenimente`): câte una pe fiecare zi din `_available_dates`, cu detaliile ei
     * din `_available_date_details` (`wc_produs`, `wc_cheie` = ziua, `data_inceput`, `data_sfarsit`, orele, `toata_ziua`, `nota`,
     * `ordine` = locul ei în listă).
     *
     * @var list<array<string, mixed>>
     */
    public array $date = [];
    /** Textele pluginului calendarului (`wcpc_settings`), în forma setării `date_evenimente` → `texte`; null fără opțiune. @var array<string, string>|null */
    public ?array $texteEvenimente = null;
    /** Cheile știute ale detaliilor unei date (`_available_date_details`). */
    public const CHEI_DATA = ['all_day', 'duration_type', 'end_date', 'start_time', 'end_time', 'note'];
    /** Setările pluginului calendarului → textele setării `date_evenimente`. */
    public const TEXTE_CALENDAR = ['dropdown_label' => 'lista_eticheta', 'dropdown_placeholder' => 'lista_gol', 'popup_add_to_cart_text' => 'buton',
        'popup_choose_product_text' => 'alege_produs', 'popup_choose_hint_text' => 'alege_indiciu', 'popup_date_label_text' => 'eticheta_data',
        'popup_time_label_text' => 'eticheta_ora', 'popup_price_label_text' => 'eticheta_pret'];
    /** @var list<array<string, mixed>> */
    public array $conturi = [];
    /** @var list<array<string, mixed>> */
    public array $carduri = [];
    /** @var list<array<string, mixed>> */
    public array $comenzi = [];
    /** @var list<array<string, mixed>> */
    public array $cupoane = [];
    /** @var list<array<string, mixed>> */
    public array $permisiuni = [];
    /** @var list<array<string, mixed>> */
    public array $jurnal = [];

    /** Adaugă planul WooCommerce la planul importului (problemele, avertismentele și informațiile lui; datele în `$plan->magazin`). */
    public static function adauga(Plan $plan, SursaWooCommerce $w, array $fara, string $dosarUploads = '', string $siteUrl = ''): void
    {
        if (in_array('magazin', $fara, true)) {
            $plan->avertismente[] = 'NU se importă (ai ales --fara-magazin): produsele, conturile, comenzile și cupoanele WooCommerce';
            $plan->magazin = null;
            return;
        }
        // Datele magazinului (coloanele `wc_*`, regulile cupoanelor, cheile comenzilor) le folosesc doar pistele magazinului
        // WooCommerce (G, H, I, L), pornite de wp-compat.json → magazin_wc: fără el coșul de aici ar vinde produsele importate fără
        // regulile WooCommerce ale cupoanelor. Ca la MailPoet (pista E): fără el, adoptarea doar cu --fara-magazin.
        if (!WpCompat::magazinWc()) {
            $plan->probleme[] = 'magazin (WooCommerce): importul magazinului cere wp-compat.json → magazin_wc (pistele magazinului WooCommerce, '
                . 'docs/MAGAZIN-WC.md); fără el, adoptarea doar cu --fara-magazin';
            $plan->magazin = null;
            return;
        }
        $p = self::fa($w);
        $p->planificaFisierePrivate($dosarUploads, $siteUrl);
        foreach ($p->probleme as $t) {
            $plan->probleme[] = 'magazin (WooCommerce): ' . $t;
        }
        foreach ($p->avertismente as $t) {
            $plan->avertismente[] = 'magazin (WooCommerce): ' . $t;
        }
        foreach ($p->info as $t) {
            $plan->info[] = 'magazin (WooCommerce): ' . $t;
        }
        $plan->magazin = $p;
    }

    public static function fa(SursaWooCommerce $w): self
    {
        $p = new self();
        $optiuniWc = $w->setari();
        if (strtoupper($optiuniWc['moneda']) !== 'RON') {
            $p->probleme[] = 'moneda magazinului e ' . $optiuniWc['moneda'] . ': codul comun vinde doar în lei';
        }
        $p->afisare = \App\Support\MagazinWc\Setari::curata($w->afisare());
        // Pista I: descărcarea cere contul; emailul „Comandă nouă” merge și la adresele administratorului din WooCommerce.
        $de = $w->setariDescarcariEmail();
        $p->setariNoi[\App\Support\Descarcari\Descarcari::SETARE_CERE_CONT] = $de['cere_cont'] ? '1' : '0';
        $adrese = \App\Support\OrderMailer::parseRecipientEmails($de['destinatari_comanda_noua']);
        if ($adrese !== []) {
            $p->setariNoi['email_template_new_order_recipient_mode'] = 'client_admin';
            $p->setariNoi['email_template_new_order_admin_recipients'] = implode(', ', $adrese);
        }
        // Rutele magazinului (pista A) sunt fixe: coșul, checkout-ul și contul la adresele implicite ale unui WooCommerce românesc.
        foreach (['pagina_cos' => ['/cos/', 'coșului'], 'pagina_checkout' => ['/checkout/', 'checkout-ului'], 'pagina_cont' => ['/my-account/', 'contului']]
            as $k => [$asteptat, $nume]) {
            if ($p->afisare[$k] !== $asteptat) {
                $p->probleme[] = 'pagina ' . $nume . ' WooCommerce e la ' . $p->afisare[$k] . ', iar rutele magazinului o așteaptă la ' . $asteptat
                    . ' (docs/MAGAZIN-WC.md, „G. Magazinul, partea 1”)';
            }
        }
        $p->planificaProduse($w, $optiuniWc);
        $p->planificaTexteCalendar($w->setariCalendar());
        if ($p->date !== []) {
            $p->info[] = 'date de evenimente ' . count($p->date) . ' (produse ' . count(array_unique(array_column($p->date, 'wc_produs'))) . ')';
        }
        $p->planificaConturi($w);
        $p->planificaComenzi($w, strtoupper($optiuniWc['moneda']));
        $p->planificaCupoane($w);
        $p->planificaDescarcari($w);
        $p->info[] = sprintf('produse %d (categorii %d, fișiere %d); conturi %d (carduri salvate %d); comenzi %d (linii %d, note %d); cupoane %d; '
            . 'permisiuni de descărcare %d (descărcări %d); comenzile din %s',
            count($p->produse), count($p->categorii), count($p->fisiere), count($p->conturi), count($p->carduri), count($p->comenzi),
            array_sum(array_map(static fn (array $c): int => count($c['linii']), $p->comenzi)),
            array_sum(array_map(static fn (array $c): int => count($c['note']), $p->comenzi)), count($p->cupoane), count($p->permisiuni), count($p->jurnal),
            $w->hpos() ? 'tabelele HPOS (wc_orders)' : 'postări (shop_order)');
        return $p;
    }

    /** @param array{taxe: bool, preturi_cu_tva: bool, moneda: string, greutate: string, cote: array<string, float>} $optiuniWc */
    private function planificaProduse(SursaWooCommerce $w, array $optiuniWc): void
    {
        if (($n = $w->variante()) > 0) {
            $this->probleme[] = $n . ' variante de produs: produsele variabile se vând doar după pista lor (selecția variantei)';
        }
        $categorii = [];
        $sluguri = [];
        // Produsele publicate întâi: o ciornă cu slug-ul unui produs publicat (WordPress îl lasă) primește alt slug, nu el.
        $produse = $w->produse();
        usort($produse, static fn (array $a, array $b): int => [$a['stare'] !== 'publish', $a['wc_id']] <=> [$b['stare'] !== 'publish', $b['wc_id']]);
        foreach ($produse as $pr) {
            $m = $pr['meta'];
            if ($pr['tip'] !== 'simple') {
                $this->probleme[] = 'produsul ' . $pr['wc_id'] . ' e de tipul „' . $pr['tip'] . '”: se importă doar produsele simple';
                continue;
            }
            $slug = mb_substr($pr['slug'] !== '' ? $pr['slug'] : 'produs-' . $pr['wc_id'], 0, 190);
            if (isset($sluguri[self::cheieText($slug)])) {
                if ($pr['stare'] === 'publish') {
                    $this->probleme[] = 'produsele ' . $sluguri[self::cheieText($slug)] . ' și ' . $pr['wc_id'] . ' au același slug';
                    continue;
                }
                $slug = mb_substr($slug, 0, 170) . '-' . $pr['wc_id'];
                $this->avertismente[] = 'produsul nepublicat ' . $pr['wc_id'] . ' avea slug-ul altui produs: primește slug-ul cu id-ul lui la coadă';
            }
            $sluguri[self::cheieText($slug)] = $pr['wc_id'];
            $pret = self::suma($m['_regular_price'] ?? '') ?? self::suma($m['_price'] ?? '') ?? 0.0;
            $redus = self::suma($m['_sale_price'] ?? '');
            $perioade = null;
            $de = $w->dinUnix($m['_sale_price_dates_from'] ?? '');
            $pana = $w->dinUnix($m['_sale_price_dates_to'] ?? '');
            if ($redus !== null && ($de !== null || $pana !== null)) {
                // O reducere programată: doar în perioada ei, în forma pe care o citește coșul (CheckoutCalculator: start_date, end_date,
                // sale_price; amândouă capetele cerute), fără prețul redus permanent. Un capăt lipsă = de oricând / pentru totdeauna.
                $perioade = [['start_date' => $de ?? '2000-01-01 00:00:00', 'end_date' => $pana ?? '2099-12-31 23:59:59', 'sale_price' => $redus]];
                $redus = null;
            }
            // TVA-ul: fără taxe în WooCommerce, prețul e cel plătit (cota 0, prețul „cu TVA”); cu taxe, cota clasei produsului, iar o
            // clasă fără cotă pentru România (de exemplu „Zero rate”) e 0%, ca în WooCommerce.
            $cota = 0.0;
            if ($optiuniWc['taxe'] && (string) ($m['_tax_status'] ?? 'taxable') !== 'none') {
                $cota = $optiuniWc['cote'][(string) ($m['_tax_class'] ?? '')] ?? 0.0;
            }
            $greutate = self::suma($m['_weight'] ?? '');
            $gestionat = (string) ($m['_manage_stock'] ?? 'no') === 'yes';
            $categoriiProdus = [];
            foreach ($pr['categorii'] as $c) {
                if ($c['slug'] === 'uncategorized' && count($pr['categorii']) > 1) {
                    continue;
                }
                $categorii[$c['id']] = ['wc_id' => $c['id'], 'nume' => mb_substr($c['nume'], 0, 120), 'slug' => mb_substr($c['slug'], 0, 140)];
                $categoriiProdus[] = $c['id'];
            }
            $this->produse[] = [
                'wc_id' => $pr['wc_id'],
                'name' => mb_substr($pr['nume'], 0, 190),
                'slug' => $slug,
                'description' => $pr['descriere'],
                'short_description' => $pr['descriere_scurta'],
                'price' => $pret,
                'sale_price' => $redus,
                'sale_price_periods_json' => $perioade !== null ? json_encode($perioade) : null,
                'sku' => trim((string) ($m['_sku'] ?? '')) !== '' ? mb_substr(trim((string) $m['_sku']), 0, 80) : null,
                'stock' => $gestionat ? (int) ($m['_stock'] ?? 0) : 0,
                'out_of_stock' => (string) ($m['_stock_status'] ?? 'instock') === 'outofstock' ? 1 : 0,
                'vat_percent' => $cota,
                'vat_included' => (!$optiuniWc['taxe'] || $optiuniWc['preturi_cu_tva']) ? 1 : 0,
                'weight_grams' => $greutate !== null ? (int) round($greutate * match ($optiuniWc['greutate']) { 'g' => 1, 'lbs' => 453.592, 'oz' => 28.3495, default => 1000 }) : null,
                'image_url' => $pr['poza'],
                'gallery_images_json' => $pr['galerie'] !== [] ? json_encode($pr['galerie'], JSON_UNESCAPED_SLASHES) : null,
                'is_active' => in_array($pr['stare'], ['publish'], true) ? 1 : 0,
                'hidden_in_catalog' => in_array('exclude-from-catalog', $pr['vizibilitate'], true) ? 1 : 0,
                'created_at' => $pr['creat_la'],
                'sort_position' => $pr['ordine'],
                'wc_tip' => $pr['tip'],
                'wc_virtual' => (string) ($m['_virtual'] ?? 'no') === 'yes' ? 1 : 0,
                'wc_descarcabil' => (string) ($m['_downloadable'] ?? 'no') === 'yes' ? 1 : 0,
                // Limita și expirarea descărcărilor (pista I): -1 sau gol = oricât / nu expiră (NULL), ca WooCommerce; 0 zile = nu expiră.
                'descarcari_limita' => self::intreg($m['_download_limit'] ?? null, false),
                'descarcari_zile' => self::intreg($m['_download_expiry'] ?? null, true),
                'categorii' => $categoriiProdus,
            ];
            $this->planificaDate($pr['wc_id'], $m);
            $ordine = 0;
            foreach ((array) ($m['_downloadable_files'] ?? []) as $cheie => $f) {
                if (!is_array($f) || trim((string) ($f['file'] ?? '')) === '') {
                    continue;
                }
                $this->fisiere[] = ['wc_produs' => $pr['wc_id'], 'wc_download_id' => mb_substr((string) ($f['id'] ?? $cheie), 0, 64),
                    'nume' => mb_substr(trim((string) ($f['name'] ?? '')) !== '' ? (string) $f['name'] : basename((string) $f['file']), 0, 255),
                    'cale' => mb_substr((string) $f['file'], 0, 1000), 'ordine' => $ordine++, 'created_at' => $pr['creat_la']];
            }
        }
        $nume = [];
        foreach ($categorii as $c) {
            if (isset($nume[self::cheieText($c['nume'])])) {
                $this->probleme[] = 'categoriile de produs ' . $nume[self::cheieText($c['nume'])] . ' și ' . $c['wc_id'] . ' au același nume (pe site numele categoriei e unic)';
            }
            $nume[self::cheieText($c['nume'])] = $c['wc_id'];
        }
        $this->categorii = array_values($categorii);
    }

    /**
     * Datele unui produs-eveniment (pista K): `_available_dates` (lista zilelor de început, „Y-m-d”, fără dubluri) și
     * `_available_date_details` (pe fiecare zi: `all_day` „0”/„1”, `duration_type` „single”/„multi”, `end_date`, `start_time`,
     * `end_time` „HH:MM” sau goale, `note`). Doar forma știută a pluginului calendarului, verificată la import pe calendarul
     * capturat (dovada regiunii `wcpc:evenimente`); orice altă formă (o valoare neserializată, o cheie necunoscută, o zi fără
     * detalii, mai multe zile cu sfârșitul înaintea începutului) e NU, ca o dată să nu intre altfel decât o arăta site-ul. Detaliile unei zile
     * care nu e în listă se sar (pluginul nu le arată), cu un avertisment.
     *
     * @param array<string, mixed> $m meta produsului
     */
    private function planificaDate(int $wcId, array $m): void
    {
        if (!array_key_exists('_available_dates', $m) && !array_key_exists('_available_date_details', $m)) {
            return;
        }
        $nu = function (string $ce) use ($wcId): void {
            $this->probleme[] = 'produsul ' . $wcId . ': datele evenimentului au o formă necunoscută (' . $ce . '); pluginul date_evenimente '
                . 'importă doar forma pluginului calendarului (docs/MAGAZIN-WC.md, „K. Datele evenimentelor”)';
        };
        $zile = $m['_available_dates'] ?? [];
        $detalii = $m['_available_date_details'] ?? [];
        if ($zile === '' || $zile === null) {
            $zile = [];
        }
        if ($detalii === '' || $detalii === null) {
            $detalii = [];
        }
        if (!is_array($zile) || !array_is_list($zile) || !is_array($detalii)) {
            $nu('_available_dates trebuie să fie o listă serializată, _available_date_details un tablou serializat');
            return;
        }
        $ziBuna = static fn (mixed $z): bool => is_string($z) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $z, $x) === 1 && checkdate((int) $x[2], (int) $x[3], (int) $x[1]);
        $oraBuna = static fn (mixed $o): bool => is_string($o) && ($o === '' || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $o) === 1);
        if (count($zile) > \App\Support\DateEvenimente\Date::MAX_PE_PRODUS) {
            $nu('peste ' . \App\Support\DateEvenimente\Date::MAX_PE_PRODUS . ' de zile');
            return;
        }
        $vazute = [];
        $plan = [];
        foreach ($zile as $i => $zi) {
            if (!$ziBuna($zi)) {
                $nu('ziua ' . ($i + 1) . ' din _available_dates nu e „Y-m-d”');
                return;
            }
            if (isset($vazute[$zi])) {
                $nu('ziua ' . $zi . ' apare de două ori');
                return;
            }
            $vazute[$zi] = true;
            $d = $detalii[$zi] ?? null;
            if (!is_array($d)) {
                $nu('ziua ' . $zi . ' n-are detalii în _available_date_details');
                return;
            }
            if (array_diff(array_keys($d), self::CHEI_DATA) !== [] || array_filter($d, static fn (mixed $v): bool => !is_string($v)) !== []) {
                $nu('detaliile zilei ' . $zi . ' au alte chei sau valori decât ' . implode(', ', self::CHEI_DATA));
                return;
            }
            $toataZiua = (string) ($d['all_day'] ?? '0');
            $tip = (string) ($d['duration_type'] ?? 'single');
            $sf = (string) ($d['end_date'] ?? '');
            $oi = (string) ($d['start_time'] ?? '');
            $os = (string) ($d['end_time'] ?? '');
            if (!in_array($toataZiua, ['0', '1'], true) || !in_array($tip, ['single', 'multi'], true) || !$oraBuna($oi) || !$oraBuna($os)
                || ($tip === 'multi' && !$ziBuna($sf)) || ($oi === '' && $os !== '')) {
                $nu('detaliile zilei ' . $zi . ': all_day, duration_type, orele sau ziua de sfârșit');
                return;
            }
            // O zi („single”): ziua de sfârșit nu contează (pluginul arată ziua de început); mai multe zile: sfârșitul după început.
            if ($tip === 'multi' && $sf <= $zi) {
                $nu('ziua ' . $zi . ' are mai multe zile, dar ziua de sfârșit nu e după ea');
                return;
            }
            $nota = trim(str_replace("\r\n", "\n", (string) ($d['note'] ?? '')));
            if (mb_strlen($nota) > \App\Support\DateEvenimente\Date::MAX_NOTA) {
                $nu('nota zilei ' . $zi . ' are peste ' . \App\Support\DateEvenimente\Date::MAX_NOTA . ' de caractere');
                return;
            }
            $toata = $toataZiua === '1';
            $plan[] = ['wc_produs' => $wcId, 'wc_cheie' => $zi, 'data_inceput' => $zi, 'data_sfarsit' => $tip === 'multi' ? $sf : null,
                'ora_inceput' => !$toata && $oi !== '' ? $oi . ':00' : null, 'ora_sfarsit' => !$toata && $os !== '' ? $os . ':00' : null,
                'toata_ziua' => $toata ? 1 : 0, 'nota' => $nota !== '' ? $nota : null, 'ordine' => $i];
        }
        $inPlus = array_diff(array_map('strval', array_keys($detalii)), array_keys($vazute));
        if ($inPlus !== []) {
            $this->avertismente[] = 'produsul ' . $wcId . ': ' . count($inPlus) . ' detalii ale unor zile care nu sunt în _available_dates (pluginul nu le arată): nu se importă';
        }
        array_push($this->date, ...$plan);
    }

    /**
     * Textele pluginului calendarului (`wcpc_settings`) în forma setării `date_evenimente` → `texte`. „Pregram” (greșeala de
     * tipar a site-ului) devine „Program”, ca în calendarul nou.
     *
     * @param array<string, mixed>|null $s
     */
    private function planificaTexteCalendar(?array $s): void
    {
        if ($s === null) {
            return;
        }
        $texte = [];
        foreach (self::TEXTE_CALENDAR as $wp => $cheie) {
            if (is_string($s[$wp] ?? null) && trim($s[$wp]) !== '') {
                $texte[$cheie] = trim($s[$wp]) === 'Pregram' ? 'Program' : trim($s[$wp]);
            }
        }
        $this->texteEvenimente = $texte;
    }

    private function planificaConturi(SursaWooCommerce $w): void
    {
        $cuComenzi = [];
        foreach ($w->s->areTabel('wc_orders') && $w->hpos()
            ? $w->s->randuri('SELECT DISTINCT customer_id FROM ' . $w->s->t('wc_orders') . ' WHERE customer_id > 0')
            : $w->s->randuri('SELECT DISTINCT meta_value AS customer_id FROM ' . $w->s->t('postmeta') . " WHERE meta_key = '_customer_user' AND meta_value > 0") as $r) {
            $cuComenzi[(int) $r['customer_id']] = true;
        }
        $adrese = [];
        $personal = 0;
        $hashuriVechi = 0;
        foreach ($w->conturi() as $c) {
            if (!filter_var($c['email'], FILTER_VALIDATE_EMAIL)) {
                $this->avertismente[] = 'contul WordPress ' . $c['wp_id'] . ' n-are o adresă de email validă: nu se importă';
                continue;
            }
            // Fără nicio comandă, un cont se importă doar cu un rol de client (customer, subscriber sau altul care nu e doar de personal):
            // conturile doar de personal și cele fără niciun rol pe site rămân deoparte.
            $doarPersonal = array_diff($c['roluri'], self::ROLURI_PERSONAL) === [];
            if ($doarPersonal && !isset($cuComenzi[$c['wp_id']])) {
                $personal++;
                continue;
            }
            $cheie = mb_strtolower($c['email']);
            if (isset($adrese[$cheie])) {
                $this->probleme[] = 'conturile WordPress ' . $adrese[$cheie] . ' și ' . $c['wp_id'] . ' au aceeași adresă de email (fără majuscule)';
                continue;
            }
            $adrese[$cheie] = $c['wp_id'];
            $m = $c['meta'];
            $prenume = trim((string) ($m['first_name'] ?? '')) !== '' ? (string) $m['first_name'] : (string) ($m['billing_first_name'] ?? '');
            $nume = trim((string) ($m['last_name'] ?? '')) !== '' ? (string) $m['last_name'] : (string) ($m['billing_last_name'] ?? '');
            $adreseCont = [];
            foreach (['billing' => 'Facturare', 'shipping' => 'Livrare'] as $tip => $eticheta) {
                $a = [];
                foreach (['first_name', 'last_name', 'company', 'phone', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country'] as $k) {
                    $a[$k] = trim((string) ($m[$tip . '_' . $k] ?? ''));
                }
                if ($a['address_1'] === '' || $a['city'] === '') {
                    continue;
                }
                $rand = self::adresaCont($a, $eticheta, trim($prenume . ' ' . $nume));
                if ($adreseCont !== [] && array_diff_key($adreseCont[0], ['label' => 1, 'is_default' => 1]) == array_diff_key($rand, ['label' => 1, 'is_default' => 1])) {
                    continue; // livrarea = facturarea
                }
                $rand['is_default'] = $adreseCont === [] ? 1 : 0;
                $adreseCont[] = $rand;
            }
            $parola = trim($c['parola']);
            if ($parola !== '' && preg_match('/^(\$P\$|\$H\$|\$wp\$|\$2[aby]\$|\$argon2)/', $parola) !== 1) {
                $hashuriVechi++;
            }
            $this->conturi[] = [
                'wp_user_id' => $c['wp_id'],
                'wp_login' => mb_substr($c['login'], 0, 60),
                'email' => mb_substr($c['email'], 0, 190),
                'first_name' => mb_substr(trim($prenume) !== '' ? trim($prenume) : 'Client', 0, 100),
                'last_name' => mb_substr(trim($nume), 0, 100),
                'phone' => trim((string) ($m['billing_phone'] ?? '')) !== '' ? mb_substr(trim((string) $m['billing_phone']), 0, 30) : null,
                // Hash-ul WordPress (phpass `$P$`, bcrypt `$wp$2y$`): login-ul îl verifică (WordPressPassword) și îl trece pe bcrypt la prima logare.
                'password_hash' => $parola !== '' ? $parola : null,
                'created_at' => $c['creat_la'],
                'stripe_customer_id' => $c['stripe_client'] !== '' ? mb_substr($c['stripe_client'], 0, 255) : null,
                'adrese' => $adreseCont,
            ];
        }
        if ($personal > 0) {
            $this->info[] = 'conturi doar de personal (administrator, editor…) sau fără rol, fără nicio comandă, care nu devin clienți: ' . $personal;
        }
        if ($hashuriVechi > 0) {
            $this->avertismente[] = 'conturi cu parola într-o formă pe care login-ul n-o știe (un WordPress foarte vechi), care își vor reseta parola: ' . $hashuriVechi;
        }
        foreach ($w->jetoanePlata() as $j) {
            $procesator = self::PROCESATORI[$j['procesator']] ?? null;
            if ($procesator === null) {
                // Un card salvat la alt procesator nu se poate folosi pe site-ul nou: rămâne deoparte, importul merge mai departe.
                $this->avertismente[] = 'cardul salvat ' . $j['wc_id'] . ' e al procesatorului „' . $j['procesator'] . '”, pe care codul comun nu-l are: nu se importă';
                continue;
            }
            $m = $j['meta'];
            $this->carduri[] = ['wc_token_id' => $j['wc_id'], 'wp_user_id' => $j['wp_user_id'], 'procesator' => $procesator, 'token' => mb_substr($j['token'], 0, 255),
                'tip' => strtolower($j['tip']) === 'cc' ? 'card' : mb_substr(strtolower($j['tip']), 0, 20),
                'marca' => isset($m['card_type']) ? mb_substr($m['card_type'], 0, 30) : null,
                'ultimele4' => isset($m['last4']) && preg_match('/^\d{4}$/', $m['last4']) === 1 ? $m['last4'] : null,
                'expira_luna' => isset($m['expiry_month']) && ctype_digit($m['expiry_month']) ? (int) $m['expiry_month'] : null,
                'expira_an' => isset($m['expiry_year']) && ctype_digit($m['expiry_year']) ? (int) $m['expiry_year'] : null,
                'implicita' => $j['implicita'] ? 1 : 0];
        }
    }

    /** @param array<string, string> $a */
    private static function adresaCont(array $a, string $eticheta, string $numeCont): array
    {
        $judet = self::judet($a['state'], $a['country']);
        $numeIntreg = trim($a['first_name'] . ' ' . $a['last_name']);
        $numeIntreg = $numeIntreg !== '' ? $numeIntreg : ($numeCont !== '' ? $numeCont : ($a['company'] !== '' ? $a['company'] : 'Client'));
        return ['label' => mb_substr($eticheta, 0, 100), 'full_name' => mb_substr($numeIntreg, 0, 190), 'phone' => $a['phone'] !== '' ? mb_substr($a['phone'], 0, 30) : null,
            'address_line1' => mb_substr($a['address_1'], 0, 255), 'address_line2' => $a['address_2'] !== '' ? mb_substr($a['address_2'], 0, 255) : null,
            'city' => mb_substr($a['city'], 0, 120), 'county' => mb_substr($judet, 0, 120), 'postcode' => $a['postcode'] !== '' ? mb_substr($a['postcode'], 0, 20) : null];
    }

    /**
     * Județul unei adrese WooCommerce: în România (sau fără țară) numele județului după codul lui (CJ → Cluj); în altă țară, codul
     * regiunii și al țării („BY, DE”): codul comun n-are coloana țării, iar un cod străin nu e un județ („B” nu e București în altă țară).
     */
    private static function judet(string $stat, string $tara): string
    {
        $tara = strtoupper(trim($tara));
        if ($tara === '' || $tara === 'RO') {
            return WordPressDumpReader::JUDETE[strtoupper($stat)] ?? $stat;
        }
        return trim($stat) !== '' ? trim($stat) . ', ' . $tara : $tara;
    }

    /** Cheia unui text pentru comparația bazei (utf8mb4_unicode_ci): fără majuscule și fără diacritice („Ateliere” = „ateliere” = „Ăteliere”). */
    private static function cheieText(string $t): string
    {
        $d = class_exists(\Normalizer::class) ? (string) \Normalizer::normalize($t, \Normalizer::FORM_D) : $t;
        return mb_strtolower(trim((string) preg_replace('/\p{Mn}+/u', '', $d)));
    }

    private function planificaComenzi(SursaWooCommerce $w, string $moneda): void
    {
        $toate = $w->comenzi();
        $rambursari = [];
        foreach ($toate as $c) {
            if ($c['tip'] === 'shop_order_refund' && $c['parinte'] > 0) {
                $rambursari[$c['parinte']][] = $c;
            }
        }
        $sarite = 0;
        $numere = [];
        foreach ($toate as $c) {
            if ($c['tip'] !== 'shop_order') {
                if (!in_array($c['tip'], ['shop_order_refund', 'shop_order_placehold'], true)) {
                    $this->probleme[] = 'comanda ' . $c['wc_id'] . ' are tipul „' . $c['tip'] . '”, pe care importul nu-l știe';
                }
                continue;
            }
            if (in_array($c['stare'], self::STARI_SARITE, true)) {
                $sarite++;
                continue;
            }
            $stare = self::STARI[$c['stare']] ?? null;
            if ($stare === null) {
                $this->probleme[] = 'comanda ' . $c['wc_id'] . ' are starea „' . $c['stare'] . '”, pe care codul comun n-o are';
                continue;
            }
            if ($c['moneda'] !== '' && strtoupper($c['moneda']) !== $moneda) {
                $this->probleme[] = 'comanda ' . $c['wc_id'] . ' e în ' . $c['moneda'] . ', nu în moneda magazinului';
                continue;
            }
            $linii = [];
            $subtotal = 0.0;
            $cupon = null;
            $transport = '';
            $taxeSuplimentare = 0.0;
            foreach ($c['linii'] as $l) {
                if (!in_array($l['tip'], self::TIPURI_LINIE, true)) {
                    $this->probleme[] = 'comanda ' . $c['wc_id'] . ' are o linie de tipul „' . $l['tip'] . '”, pe care importul nu-l știe';
                    continue 2;
                }
                $m = $l['meta'];
                if ($l['tip'] === 'coupon') {
                    $cupon ??= mb_substr($l['nume'], 0, 100);
                    continue;
                }
                if ($l['tip'] === 'shipping') {
                    $transport = $transport !== '' ? $transport : (string) ($m['method_id'] ?? $l['nume']);
                    continue;
                }
                if ($l['tip'] === 'fee') {
                    $taxeSuplimentare += (float) ($m['_line_total'] ?? 0) + (float) ($m['_line_tax'] ?? 0);
                    continue;
                }
                if ($l['tip'] === 'tax') {
                    continue;
                }
                $cant = max(1, (int) ($m['_qty'] ?? 1));
                // Linia înaintea cuponului (ca liniile coșului de aici: subtotalul = suma liniilor, reducerea separat, în discount_total).
                $inainte = (float) ($m['_line_subtotal'] ?? 0) + (float) ($m['_line_subtotal_tax'] ?? 0);
                $subtotal += $inainte;
                $date = [];
                foreach ($m as $k => $v) {
                    if (!in_array($k, SursaWooCommerce::META_LINIE_INTERNE, true) && !str_starts_with((string) $k, '_')) {
                        $desfacut = \App\Support\ImportWordPress\SursaWordPress::desface((string) $v);
                        $date[] = ['cheie' => mb_substr((string) $k, 0, 255), 'valoare' => is_scalar($desfacut) ? (string) $desfacut : json_encode($desfacut, JSON_UNESCAPED_UNICODE)];
                    }
                }
                $linii[] = ['wc_item_id' => $l['wc_id'], 'wc_produs' => (int) ($m['_product_id'] ?? 0), 'product_name' => mb_substr($l['nume'], 0, 190),
                    'quantity' => $cant, 'unit_price' => round($inainte / $cant, 2), 'line_total' => round($inainte, 2), 'meta' => $date];
            }
            if ($taxeSuplimentare != 0.0) {
                $this->avertismente[] = 'comanda ' . $c['wc_id'] . ' are taxe suplimentare (' . number_format($taxeSuplimentare, 2, '.', '') . ' lei): intră în total, fără o linie a lor';
            }
            $rambursat = 0.0;
            $note = [];
            foreach ($c['note'] as $n) {
                $note[] = ['wc_comment_id' => $n['wc_id'], 'nota' => $n['text'], 'pentru_client' => $n['pentru_client'] ? 1 : 0,
                    'autor' => mb_substr($n['autor'] === 'WooCommerce' ? 'sistem' : $n['autor'], 0, 190), 'created_at' => $n['creat_la'] ?? $c['creat_la']];
            }
            foreach ($rambursari[$c['wc_id']] ?? [] as $r) {
                $rambursat += abs($r['total']);
            }
            $f = $c['facturare'];
            $l2 = $c['livrare'];
            // Livrarea la altă adresă: WooCommerce copiază facturarea în livrare când clientul nu alege alta, deci doar o adresă de
            // livrare diferită (fără telefon și email, pe care livrarea nu le are mereu) contează.
            $campuriAdresa = array_flip(['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country']);
            $areLivrare = ($l2['address_1'] !== '' || $l2['city'] !== '') && array_intersect_key($l2, $campuriAdresa) != array_intersect_key($f, $campuriAdresa);
            $metoda = self::METODE[$c['metoda']] ?? mb_substr($c['metoda'] !== '' ? $c['metoda'] : 'necunoscuta', 0, 50);
            $intentie = (string) ($c['meta']['_stripe_intent_id'] ?? '');
            if ($intentie === '' && str_starts_with($c['tranzactie'], 'pi_')) {
                $intentie = $c['tranzactie'];
            }
            $esteaPlatita = in_array($stare[1], ['paid', 'refunded'], true);
            $platit = $esteaPlatita ? ($c['platit_la'] ?? $c['finalizat_la'] ?? null) : null;
            $numar = mb_substr((string) ($c['meta']['_order_number'] ?? $c['wc_id']), 0, 50);
            if (isset($numere[self::cheieText($numar)])) {
                $this->probleme[] = 'comenzile ' . $numere[self::cheieText($numar)] . ' și ' . $c['wc_id'] . ' au același număr';
                continue;
            }
            $numere[self::cheieText($numar)] = $c['wc_id'];
            $this->comenzi[] = [
                'wc_id' => $c['wc_id'],
                'order_number' => $numar,
                'wp_client' => $c['wp_client'],
                'status' => $stare[0],
                'payment_status' => $stare[1],
                'payment_method' => $metoda,
                'paid_at' => $platit,
                'paid_amount' => $esteaPlatita ? round($c['total'], 2) : null,
                'shipping_method' => mb_substr($transport !== '' ? $transport : 'fara', 0, 50),
                'shipping_cost' => round($c['transport'], 2),
                'discount_total' => round($c['reducere'], 2),
                'subtotal' => round($subtotal, 2),
                'total' => round($c['total'], 2),
                'coupon_code' => $cupon,
                'notes' => $c['nota_client'] !== '' ? $c['nota_client'] : null,
                'billing_first_name' => mb_substr($f['first_name'], 0, 100),
                'billing_last_name' => mb_substr($f['last_name'], 0, 100),
                'billing_email' => mb_substr($c['email'] !== '' ? $c['email'] : $f['email'], 0, 190),
                'billing_phone' => mb_substr($f['phone'], 0, 30),
                'billing_address_line1' => mb_substr($f['address_1'], 0, 255),
                'billing_address_line2' => $f['address_2'] !== '' ? mb_substr($f['address_2'], 0, 255) : null,
                'billing_city' => mb_substr($f['city'], 0, 120),
                'billing_county' => mb_substr(self::judet($f['state'], $f['country']), 0, 120),
                'billing_postcode' => mb_substr($f['postcode'], 0, 20),
                'billing_is_company' => $f['company'] !== '' ? 1 : 0,
                'billing_company_name' => $f['company'] !== '' ? mb_substr($f['company'], 0, 255) : null,
                'shipping_same_as_billing' => $areLivrare ? 0 : 1,
                'shipping_first_name' => mb_substr($areLivrare ? $l2['first_name'] : $f['first_name'], 0, 100),
                'shipping_last_name' => mb_substr($areLivrare ? $l2['last_name'] : $f['last_name'], 0, 100),
                'shipping_phone' => mb_substr($areLivrare && $l2['phone'] !== '' ? $l2['phone'] : $f['phone'], 0, 30),
                'shipping_address_line1' => mb_substr($areLivrare ? $l2['address_1'] : $f['address_1'], 0, 255),
                'shipping_address_line2' => ($areLivrare ? $l2['address_2'] : $f['address_2']) !== '' ? mb_substr($areLivrare ? $l2['address_2'] : $f['address_2'], 0, 255) : null,
                'shipping_city' => mb_substr($areLivrare ? $l2['city'] : $f['city'], 0, 120),
                'shipping_county' => mb_substr($areLivrare ? self::judet($l2['state'], $l2['country']) : self::judet($f['state'], $f['country']), 0, 120),
                'shipping_postcode' => ($p = $areLivrare ? $l2['postcode'] : $f['postcode']) !== '' ? mb_substr($p, 0, 20) : null,
                'stripe_payment_intent_id' => $intentie !== '' ? mb_substr($intentie, 0, 255) : null,
                'created_at' => $c['creat_la'],
                'updated_at' => $c['modificat_la'] ?? $c['creat_la'],
                'wc_order_key' => $c['cheie'] !== '' ? mb_substr($c['cheie'], 0, 64) : null,
                'wc_status' => mb_substr($c['stare'], 0, 30),
                'wc_rambursat' => round($rambursat, 2),
                'linii' => $linii,
                'note' => $note,
            ];
        }
        if ($sarite > 0) {
            $this->info[] = 'comenzi în ciornă sau la gunoi, nu se importă: ' . $sarite;
        }
    }

    private function planificaCupoane(SursaWooCommerce $w): void
    {
        $coduri = [];
        $produseImportate = array_map(static fn (array $x): int => (int) $x['wc_id'], $this->produse);
        $categoriiImportate = array_map(static fn (array $x): int => (int) $x['wc_id'], $this->categorii);
        foreach ($w->cupoane() as $c) {
            $m = $c['meta'];
            $tipWc = (string) ($m['discount_type'] ?? 'fixed_cart');
            $tip = self::TIPURI_CUPON[$tipWc] ?? null;
            if ($tip === null) {
                $this->probleme[] = 'cuponul ' . $c['wc_id'] . ' are tipul „' . $tipWc . '”, pe care codul comun nu-l are';
                continue;
            }
            $cod = mb_substr(trim($c['cod']), 0, 100);
            if ($cod === '') {
                $this->avertismente[] = 'cuponul ' . $c['wc_id'] . ' n-are cod: nu se importă';
                continue;
            }
            if (isset($coduri[self::cheieText($cod)])) {
                $this->probleme[] = 'cupoanele ' . $coduri[self::cheieText($cod)] . ' și ' . $c['wc_id'] . ' au același cod';
                continue;
            }
            $coduri[self::cheieText($cod)] = $c['wc_id'];
            $lista = static function (mixed $v): array {
                $v = is_array($v) ? $v : explode(',', (string) $v);
                return array_values(array_filter(array_map('intval', $v), static fn (int $x): bool => $x > 0));
            };
            $emailuri = array_values(array_filter(array_map(static fn ($e): string => mb_strtolower(trim((string) $e)), (array) ($m['customer_email'] ?? [])),
                static fn (string $e): bool => $e !== ''));
            $folosiri = [];
            foreach ($c['folosit_de'] as $u) {
                $u = trim($u);
                if (preg_match('/^\d+$/', $u) === 1) {
                    $folosiri[] = ['wp_user_id' => (int) $u, 'email_hash' => null];
                } elseif ($u !== '') {
                    $folosiri[] = ['wp_user_id' => 0, 'email_hash' => hash('sha256', mb_strtolower($u))];
                }
            }
            $limita = (int) ($m['usage_limit'] ?? 0);
            // Un cupon legat de produse sau categorii din care niciunul nu se importă (șterse, variabile, fără produse) s-ar aplica pe
            // site-ul nou întregului catalog: intră inactiv (în WooCommerce nu se aplica nimic).
            $activ = $c['stare'] === 'publish' ? 1 : 0;
            $produseCupon = $lista($m['product_ids'] ?? '');
            $categoriiCupon = $lista($m['product_categories'] ?? []);
            if (($produseCupon !== [] || $categoriiCupon !== []) && array_intersect($produseCupon, $produseImportate) === []
                && array_intersect($categoriiCupon, $categoriiImportate) === []) {
                if ($activ === 1) {
                    $this->avertismente[] = 'cuponul ' . $c['wc_id'] . ' e legat doar de produse sau categorii care nu se importă: intră inactiv';
                }
                $activ = 0;
            }
            $this->cupoane[] = [
                'wc_id' => $c['wc_id'],
                'code' => $cod,
                'name' => mb_substr($cod, 0, 190),
                'type' => $tip,
                'value' => (float) ($m['coupon_amount'] ?? 0),
                'is_active' => $activ,
                // `date_expires` (timp unix) din WooCommerce 3.0; un cupon nesalvat de atunci are încă `expiry_date` („Y-m-d”, ora site-ului
                // 00:00), pe care WooCommerce îl citește în locul lui.
                'ends_at' => $w->dinUnix($m['date_expires'] ?? '') ?? (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string) ($m['expiry_date'] ?? ''))) === 1
                    ? trim((string) $m['expiry_date']) . ' 00:00:00' : null),
                'max_uses_total' => $limita > 0 ? $limita : null,
                'wc_produse' => $produseCupon,
                'wc_categorii' => $categoriiCupon,
                'wc_exclude_produse' => $lista($m['exclude_product_ids'] ?? ''),
                'wc_exclude_categorii' => $lista($m['exclude_product_categories'] ?? []),
                'created_at' => $c['creat_la'],
                'wc_tip' => $tipWc,
                'wc_descriere' => $c['descriere'] !== '' ? $c['descriere'] : null,
                'wc_minim' => self::suma($m['minimum_amount'] ?? ''),
                'wc_maxim' => self::suma($m['maximum_amount'] ?? ''),
                'wc_individual' => (string) ($m['individual_use'] ?? 'no') === 'yes' ? 1 : 0,
                'wc_exclude_reduse' => (string) ($m['exclude_sale_items'] ?? 'no') === 'yes' ? 1 : 0,
                'wc_emailuri_json' => $emailuri !== [] ? json_encode($emailuri) : null,
                'wc_limita_per_client' => (int) ($m['usage_limit_per_user'] ?? 0) > 0 ? (int) $m['usage_limit_per_user'] : null,
                'wc_limita_articole' => (int) ($m['limit_usage_to_x_items'] ?? 0) > 0 ? (int) $m['limit_usage_to_x_items'] : null,
                'wc_utilizari' => max(0, (int) ($m['usage_count'] ?? 0)),
                'wc_transport_gratuit' => (string) ($m['free_shipping'] ?? 'no') === 'yes' ? 1 : 0,
                'folosiri' => $folosiri,
            ];
        }
    }

    private function planificaDescarcari(SursaWooCommerce $w): void
    {
        $d = $w->descarcari();
        foreach ($d['permisiuni'] as $p) {
            if (!filter_var($p['email'], FILTER_VALIDATE_EMAIL)) {
                $this->avertismente[] = 'permisiunea de descărcare ' . $p['wc_id'] . ' n-are o adresă de email validă: nu se importă';
                continue;
            }
            $this->permisiuni[] = ['wc_permission_id' => $p['wc_id'], 'wc_produs' => $p['wc_produs'], 'wc_download_id' => mb_substr($p['fisier'], 0, 64),
                'wc_comanda' => $p['wc_comanda'], 'wp_user_id' => $p['wp_user_id'], 'email' => mb_substr($p['email'], 0, 190), 'descarcari_ramase' => $p['ramase'],
                'acces_de_la' => $p['de_la'], 'acces_pana' => $p['pana'], 'descarcari_facute' => max(0, $p['facute'])];
        }
        foreach ($d['jurnal'] as $j) {
            $this->jurnal[] = ['wc_log_id' => $j['wc_id'], 'wc_permisiune' => $j['wc_permisiune'], 'wp_user_id' => $j['wp_user_id'], 'created_at' => $j['la']];
        }
    }

    /** O sumă WooCommerce („12.5”, „12,5”) sau null pentru gol. */
    private static function suma(mixed $v): ?float
    {
        $t = str_replace(',', '.', trim((string) $v));
        return $t !== '' && is_numeric($t) ? round((float) $t, 2) : null;
    }

    /**
     * Ce s-ar ciocni pe site-ul nou: un slug de produs, o adresă de cont, un cod de cupon deja folosite de rânduri care nu vin din
     * acest WooCommerce (fără `wc_id` / `wp_user_id`, sau cu altul), la fel un număr de comandă. NU în plan, cu id-urile rândurilor.
     */
    public static function verificaSite(Plan $plan, PDO $db): void
    {
        $p = $plan->magazin;
        if (!$p instanceof self) {
            return;
        }
        $verifica = static function (string $sql, array $valori, string $cheieWc, callable $mesaj) use ($db, $plan): void {
            foreach (array_chunk($valori, 200, true) as $bucata) {
                if ($bucata === []) {
                    continue;
                }
                $q = $db->prepare(sprintf($sql, implode(',', array_fill(0, count($bucata), '?'))));
                $q->execute(array_values(array_map(static fn (array $v): string => $v[0], $bucata)));
                $pe = [];
                foreach ($bucata as $v) {
                    $pe[mb_strtolower($v[0])] = $v[1];
                }
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $asteptat = $pe[mb_strtolower((string) $r['k'])] ?? null;
                    if ($r[$cheieWc] === null || (int) $r[$cheieWc] !== $asteptat) {
                        $plan->probleme[] = 'magazin (WooCommerce): ' . $mesaj((int) $r['id'], $asteptat);
                    }
                }
            }
        };
        $verifica('SELECT id, slug AS k, wc_id FROM products WHERE slug IN (%s)', array_map(static fn (array $x): array => [$x['slug'], $x['wc_id']], $p->produse), 'wc_id',
            static fn (int $id, ?int $wc): string => 'produsul ' . $id . ' al site-ului are deja slug-ul produsului WooCommerce ' . $wc);
        $verifica('SELECT id, email AS k, wp_user_id FROM users WHERE email IN (%s)', array_map(static fn (array $x): array => [$x['email'], $x['wp_user_id']], $p->conturi), 'wp_user_id',
            static fn (int $id, ?int $wp): string => 'contul ' . $id . ' al site-ului are deja adresa contului WordPress ' . $wp);
        $verifica('SELECT id, order_number AS k, wc_id FROM orders WHERE order_number IN (%s)', array_map(static fn (array $x): array => [$x['order_number'], $x['wc_id']],
            $p->comenzi), 'wc_id', static fn (int $id, ?int $wc): string => 'comanda ' . $id . ' a site-ului are deja numărul comenzii WooCommerce ' . $wc);
        $verifica('SELECT id, code AS k, wc_id FROM coupons WHERE code IN (%s)', array_map(static fn (array $x): array => [$x['code'], $x['wc_id']], $p->cupoane), 'wc_id',
            static fn (int $id, ?int $wc): string => 'cuponul ' . $id . ' al site-ului are deja codul cuponului WooCommerce ' . $wc);
    }

    /** Raportul planului: doar numere. @return array<string, int> */
    /** Un număr întreg din meta WooCommerce; -1, gol sau nenumeric = NULL (oricât / nu expiră); cu `$zeroNul`, și 0. */
    private static function intreg(mixed $v, bool $zeroNul): ?int
    {
        $t = trim((string) $v);
        if (preg_match('/^\d{1,9}$/D', $t) !== 1) {
            return null;
        }
        $n = (int) $t;
        return $zeroNul && $n === 0 ? null : $n;
    }

    /**
     * Fișierele din dosarul protejat al WooCommerce (pista I): adresa sau calea lui (`https://<site>/wp-content/uploads/woocommerce_uploads/…`,
     * `/wp-content/uploads/woocommerce_uploads/…`, calea absolută de pe server) devine `sursa`, fișierul de copiat în dosarul privat.
     * Doar fișiere obișnuite din `woocommerce_uploads/` (fără legături simbolice pe drum, fără ieșiri prin `realpath`), cu o extensie
     * primită de pluginul `descarcari`; altfel un avertisment (fișierul rămâne o adresă, care pe site-ul nou nu răspunde).
     */
    public function planificaFisierePrivate(string $dosarUploads, string $siteUrl): void
    {
        $dosarUploads = rtrim($dosarUploads, '/');
        $privat = $dosarUploads !== '' ? realpath($dosarUploads . '/woocommerce_uploads') : false;
        $gazda = strtolower((string) parse_url($siteUrl, PHP_URL_HOST));
        foreach ($this->fisiere as $i => $f) {
            $cale = trim((string) $f['cale']);
            $rel = null;
            if (preg_match('#^(?:https?://([^/]+))?/wp-content/uploads/woocommerce_uploads/(.+)$#iD', $cale, $m) === 1) {
                $alSite = ($m[1] ?? '') === '' || ($gazda !== '' && preg_replace('/^www\./', '', strtolower($m[1])) === preg_replace('/^www\./', '', $gazda));
                $rel = $alSite ? rawurldecode((string) preg_replace('/[?#].*$/', '', $m[2])) : null;
            } elseif ($dosarUploads !== '' && str_starts_with($cale, $dosarUploads . '/woocommerce_uploads/')) {
                $rel = substr($cale, strlen($dosarUploads . '/woocommerce_uploads/'));
            }
            if ($rel === null) {
                continue;
            }
            $motiv = null;
            $sursa = $privat !== false ? $privat . '/' . $rel : '';
            if ($privat === false) {
                $motiv = 'dosarul uploads/woocommerce_uploads lipsește';
            } elseif (str_contains($rel, '..') || str_contains($rel, "\0")) {
                $motiv = 'calea iese din dosar';
            } elseif (!is_file($sursa)) {
                $motiv = 'fișierul lipsește';
            } elseif (is_link($sursa) || realpath($sursa) === false || !str_starts_with((string) realpath($sursa), $privat . '/')) {
                $motiv = 'e o legătură simbolică sau iese din dosar';
            } elseif (!isset(\App\Support\Descarcari\Descarcari::TIPURI[\App\Support\Descarcari\Descarcari::extensie(basename($rel))])) {
                $motiv = 'tipul fișierului nu e primit de pluginul Descărcări (' . \App\Support\Descarcari\Descarcari::extensie(basename($rel)) . ')';
            }
            if ($motiv !== null) {
                $this->avertismente[] = 'fișierul de descărcat „' . $f['nume'] . '” (produsul ' . $f['wc_produs'] . ') nu se copiază: ' . $motiv
                    . '; clienții nu-l vor putea descărca până nu-l încarci din nou la produs';
                continue;
            }
            $this->fisiere[$i]['sursa'] = (string) realpath($sursa);
        }
        $n = count(array_filter($this->fisiere, static fn (array $f): bool => isset($f['sursa'])));
        if ($n > 0) {
            $this->info[] = 'fișiere de descărcat din dosarul protejat al WooCommerce, copiate în dosarul privat al site-ului: ' . $n;
        }
    }

    public function raport(): array
    {
        return ['produse' => count($this->produse), 'categorii' => count($this->categorii), 'fisiere' => count($this->fisiere), 'conturi' => count($this->conturi),
            'carduri' => count($this->carduri), 'comenzi' => count($this->comenzi), 'cupoane' => count($this->cupoane), 'permisiuni' => count($this->permisiuni),
            'descarcari' => count($this->jurnal)];
    }
}
