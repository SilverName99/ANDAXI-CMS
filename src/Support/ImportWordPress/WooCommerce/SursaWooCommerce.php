<?php

declare(strict_types=1);

namespace App\Support\ImportWordPress\WooCommerce;

use App\Support\ImportWordPress\SursaWordPress;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Datele WooCommerce ale unui site WordPress, DOAR CITITE (pista D a mutării unui site WooCommerce; docs/MAGAZIN-WC.md, „D. Datele
 * magazinului”), prin SursaWordPress (tranzacția READ ONLY cu imaginea consecventă a bazei): produsele, conturile clienților,
 * comenzile (din tabelele HPOS `wc_orders*` când WooCommerce le folosește, altfel din postările `shop_order` și meta lor), cupoanele,
 * cardurile salvate și permisiunile de descărcare. Totul se întoarce în aceeași formă, oricare ar fi locul comenzilor, cu datele
 * GMT ale WooCommerce trecute în ora site-ului (Europe/Bucharest, ca restul CMS-ului).
 *
 * Nu scrie nimic și nu construiește obiecte din valorile serializate (SursaWordPress::desface).
 */
final class SursaWooCommerce
{
    /** Cheile meta ale liniilor pe care tabelul liniilor le are deja (nu intră în `order_item_meta`). */
    public const META_LINIE_INTERNE = ['_product_id', '_variation_id', '_qty', '_tax_class', '_line_subtotal', '_line_subtotal_tax', '_line_total',
        '_line_tax', '_line_tax_data', '_reduced_stock', '_restock_refunded_items'];

    private DateTimeZone $zonaSite;

    public function __construct(public readonly SursaWordPress $s)
    {
        $this->zonaSite = new DateTimeZone('Europe/Bucharest');
    }

    /** Site-ul are WooCommerce (tabelele lui sau produse, comenzi, cupoane)? */
    public static function exista(SursaWordPress $s): bool
    {
        return $s->areTabel('woocommerce_order_items') || $s->numar('posts', "post_type IN ('product', 'shop_order', 'shop_coupon')") > 0
            || $s->areTabel('wc_orders');
    }

    /** Comenzile stau în tabelele HPOS (`wc_orders`), nu în postări. */
    public function hpos(): bool
    {
        return $this->s->areTabel('wc_orders') && (string) $this->s->optiune('woocommerce_custom_orders_table_enabled', 'no') === 'yes';
    }

    /** O dată GMT a WooCommerce („Y-m-d H:i:s”, „0000-…” sau gol = nimic) în ora site-ului. */
    public function dinGmt(mixed $gmt): ?string
    {
        $v = trim((string) $gmt);
        if ($v === '' || str_starts_with($v, '0000-00-00')) {
            return null;
        }
        try {
            return (new DateTimeImmutable($v, new DateTimeZone('UTC')))->setTimezone($this->zonaSite)->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /** Un moment Unix (WooCommerce: `date_expires`, `_date_paid`) în ora site-ului. */
    public function dinUnix(mixed $ts): ?string
    {
        $v = trim((string) $ts);
        if ($v === '' || preg_match('/^\d{1,12}$/', $v) !== 1 || (int) $v === 0) {
            return null;
        }
        return (new DateTimeImmutable('@' . $v))->setTimezone($this->zonaSite)->format('Y-m-d H:i:s');
    }

    /**
     * Setările magazinului de care depind sumele: taxele, prețurile cu TVA, moneda, unitatea greutății, cota standard și cotele
     * claselor de taxe (pentru țara magazinului).
     *
     * @return array{taxe: bool, preturi_cu_tva: bool, moneda: string, greutate: string, cote: array<string, float>}
     */
    public function setari(): array
    {
        $cote = [];
        if ($this->s->areTabel('woocommerce_tax_rates')) {
            foreach ($this->s->randuri('SELECT tax_rate_country, tax_rate, tax_rate_class FROM ' . $this->s->t('woocommerce_tax_rates')
                . " WHERE tax_rate_country IN ('RO', '') ORDER BY tax_rate_country DESC, tax_rate_priority, tax_rate_order, tax_rate_id") as $r) {
                $clasa = (string) $r['tax_rate_class'];
                $cote[$clasa] ??= (float) $r['tax_rate'];
            }
        }
        return [
            'taxe' => (string) $this->s->optiune('woocommerce_calc_taxes', 'no') === 'yes',
            'preturi_cu_tva' => (string) $this->s->optiune('woocommerce_prices_include_tax', 'no') === 'yes',
            'moneda' => (string) $this->s->optiune('woocommerce_currency', 'RON'),
            'greutate' => (string) $this->s->optiune('woocommerce_weight_unit', 'kg'),
            'cote' => $cote,
        ];
    }

    /**
     * Descărcările și emailurile (pista I): descărcarea cere logarea (`woocommerce_downloads_require_login`) și destinatarii emailului
     * „Comandă nouă” al administratorului (`woocommerce_new_order_settings` → `recipient`, doar cu emailul pornit), separați prin virgulă.
     *
     * @return array{cere_cont: bool, destinatari_comanda_noua: string}
     */
    public function setariDescarcariEmail(): array
    {
        $comandaNoua = $this->s->optiune('woocommerce_new_order_settings', []);
        $comandaNoua = is_array($comandaNoua) ? $comandaNoua : [];
        $pornit = (string) ($comandaNoua['enabled'] ?? 'yes') !== 'no';
        $destinatari = $pornit ? trim((string) ($comandaNoua['recipient'] ?? '')) : '';
        if ($pornit && $destinatari === '') {
            $destinatari = trim((string) $this->s->optiune('admin_email', '')); // implicitul WooCommerce: adresa administratorului
        }
        return [
            'cere_cont' => (string) $this->s->optiune('woocommerce_downloads_require_login', 'no') === 'yes',
            'destinatari_comanda_noua' => $destinatari,
        ];
    }

    /**
     * Afișarea magazinului (pista G, setarea `magazin_wc` a site-ului nou, MagazinWc\Setari): formatul prețului, miniaturile,
     * adresele paginilor magazinului, coșului, checkout-ului și contului, redirecționarea după adăugare, cupoanele.
     *
     * @return array<string, mixed>
     */
    public function afisare(): array
    {
        $o = fn (string $n, mixed $i): mixed => $this->s->optiune($n, $i);
        return [
            'zecimale' => (int) $o('woocommerce_price_num_decimals', 2),
            'sep_zecimale' => (string) $o('woocommerce_price_decimal_sep', '.'),
            'sep_mii' => (string) $o('woocommerce_price_thousand_sep', ','),
            'pozitie' => (string) $o('woocommerce_currency_pos', 'left'),
            'simbol' => 'lei',
            'miniatura_latime' => (int) $o('woocommerce_thumbnail_image_width', 300),
            'miniatura_decupare' => (string) $o('woocommerce_thumbnail_cropping', '1:1'),
            'miniatura_raport' => [(int) $o('woocommerce_thumbnail_cropping_custom_width', 4), (int) $o('woocommerce_thumbnail_cropping_custom_height', 3)],
            'pagina_magazin' => $this->caleaPaginii((int) $o('woocommerce_shop_page_id', 0)) ?? '/',
            'pagina_cos' => $this->caleaPaginii((int) $o('woocommerce_cart_page_id', 0)) ?? '/cos/',
            'pagina_checkout' => $this->caleaPaginii((int) $o('woocommerce_checkout_page_id', 0)) ?? '/checkout/',
            'pagina_cont' => $this->caleaPaginii((int) $o('woocommerce_myaccount_page_id', 0)) ?? '/my-account/',
            // Linkurile din finalizarea comenzii (pista L): termenii (WooCommerce) și politica de confidențialitate (WordPress).
            'pagina_termeni' => $this->caleaPaginii((int) $o('woocommerce_terms_page_id', 0)) ?? '',
            'pagina_confidentialitate' => $this->caleaPaginii((int) $o('wp_page_for_privacy_policy', 0)) ?? '',
            'redirect_dupa_adaugare' => (string) $o('woocommerce_cart_redirect_after_add', 'no') === 'yes',
            'cupoane' => (string) $o('woocommerce_enable_coupons', 'yes') === 'yes',
        ];
    }

    /**
     * Setările pluginului calendarului de evenimente (pista K; opțiunea `wcpc_settings`, serializată), sau null fără ele: textele listei
     * de pe pagina produsului și ale ferestrei calendarului.
     *
     * @return array<string, mixed>|null
     */
    public function setariCalendar(): ?array
    {
        $v = $this->s->optiune('wcpc_settings', null);
        return is_array($v) ? $v : null;
    }

    /** Adresa unei pagini WordPress (`/parinte/copil/`; prima pagină: `/`), sau null pentru o pagină care nu există. */
    private function caleaPaginii(int $id): ?string
    {
        if ($id <= 0) {
            return null;
        }
        if ((string) $this->s->optiune('show_on_front', 'posts') === 'page' && (int) $this->s->optiune('page_on_front', 0) === $id) {
            return '/';
        }
        $parti = [];
        for ($i = 0; $i < 10 && $id > 0; $i++) {
            $r = $this->s->randuri('SELECT post_name, post_parent FROM ' . $this->s->t('posts') . " WHERE ID = ? AND post_type = 'page'", [$id]);
            if ($r === []) {
                return null;
            }
            array_unshift($parti, rawurlencode(rawurldecode((string) $r[0]['post_name'])));
            $id = (int) $r[0]['post_parent'];
        }
        return '/' . implode('/', $parti) . '/';
    }

    /**
     * Produsele (fără coș și ciorne automate), cu meta lor, tipul, categoriile, vizibilitatea, poza, galeria și fișierele.
     *
     * @return list<array<string, mixed>>
     */
    public function produse(): array
    {
        $posturi = $this->s->postari(['product'], ['publish', 'private', 'draft', 'pending', 'future']);
        $iduri = array_map(static fn (array $p): int => (int) $p['ID'], $posturi);
        $meta = $this->s->meta($iduri, ['_regular_price', '_sale_price', '_price', '_sale_price_dates_from', '_sale_price_dates_to', '_sku', '_stock', '_manage_stock',
            '_stock_status', '_virtual', '_downloadable', '_downloadable_files', '_download_limit', '_download_expiry', '_thumbnail_id', '_product_image_gallery',
            '_tax_status', '_tax_class', '_weight',
            // Pista K: datele unui produs-eveniment ale pluginului calendarului (zilele de început și detaliile fiecăreia).
            '_available_dates', '_available_date_details']);
        $tipuri = $this->termeniPePostari('product_type', $iduri);
        $categorii = $this->termeniPePostari('product_cat', $iduri);
        $vizibilitate = $this->termeniPePostari('product_visibility', $iduri);
        $poze = [];
        foreach ($meta as $m) {
            foreach (array_merge([(string) ($m['_thumbnail_id'] ?? '')], explode(',', (string) ($m['_product_image_gallery'] ?? ''))) as $id) {
                if (preg_match('/^\d+$/', trim($id)) === 1) {
                    $poze[] = (int) trim($id);
                }
            }
        }
        $fisierePoze = $this->fisiereAtasamente($poze);
        $rez = [];
        foreach ($posturi as $p) {
            $id = (int) $p['ID'];
            $m = $meta[$id] ?? [];
            $galerie = [];
            foreach (explode(',', (string) ($m['_product_image_gallery'] ?? '')) as $g) {
                if (isset($fisierePoze[(int) trim($g)])) {
                    $galerie[] = $fisierePoze[(int) trim($g)];
                }
            }
            $rez[] = [
                'wc_id' => $id,
                'nume' => html_entity_decode((string) $p['post_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'slug' => rawurldecode((string) $p['post_name']),
                'stare' => (string) $p['post_status'],
                'descriere' => (string) $p['post_content'],
                'descriere_scurta' => (string) $p['post_excerpt'],
                'creat_la' => (string) $p['post_date'],
                'ordine' => (int) ($p['menu_order'] ?? 0),
                'tip' => array_column($tipuri[$id] ?? [], 'slug')[0] ?? 'simple',
                'categorii' => $categorii[$id] ?? [],
                'vizibilitate' => array_column($vizibilitate[$id] ?? [], 'slug'),
                'meta' => $m,
                'poza' => $fisierePoze[(int) ($m['_thumbnail_id'] ?? 0)] ?? null,
                'galerie' => $galerie,
            ];
        }
        return $rez;
    }

    /** Numărul variantelor de produs (un produs variabil cere pista lui). */
    public function variante(): int
    {
        return $this->s->numar('posts', "post_type = 'product_variation' AND post_status <> 'trash'");
    }

    /**
     * Conturile WordPress, cu rolurile, meta-urile de client (numele, facturarea, livrarea) și id-ul clientului Stripe.
     *
     * @return list<array<string, mixed>>
     */
    public function conturi(): array
    {
        if (!$this->s->areTabel('users') || !$this->s->areTabel('usermeta')) {
            return [];
        }
        $p = $this->s->prefix;
        $chei = ['first_name', 'last_name', $p . 'capabilities', '_stripe_customer_id', $p . '_stripe_customer_id'];
        foreach (['billing', 'shipping'] as $tip) {
            foreach (['first_name', 'last_name', 'company', 'phone', 'email', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country'] as $c) {
                $chei[] = $tip . '_' . $c;
            }
        }
        $meta = [];
        $in = implode(',', array_fill(0, count($chei), '?'));
        foreach ($this->s->randuri('SELECT user_id, meta_key, meta_value FROM ' . $this->s->t('usermeta') . ' WHERE meta_key IN (' . $in . ') ORDER BY umeta_id', $chei) as $r) {
            $meta[(int) $r['user_id']][(string) $r['meta_key']] ??= SursaWordPress::desface((string) $r['meta_value']);
        }
        $rez = [];
        foreach ($this->s->randuri('SELECT ID, user_login, user_pass, user_email, user_registered, display_name FROM ' . $this->s->t('users') . ' ORDER BY ID') as $u) {
            $id = (int) $u['ID'];
            $m = $meta[$id] ?? [];
            $roluri = $m[$p . 'capabilities'] ?? [];
            $rez[] = [
                'wp_id' => $id,
                'login' => (string) $u['user_login'],
                'parola' => (string) $u['user_pass'],
                'email' => trim((string) $u['user_email']),
                'creat_la' => $this->dinGmt($u['user_registered']),
                'nume_afisat' => (string) $u['display_name'],
                'roluri' => is_array($roluri) ? array_keys(array_filter($roluri)) : [],
                'meta' => $m,
                'stripe_client' => (string) ($m[$p . '_stripe_customer_id'] ?? $m['_stripe_customer_id'] ?? ''),
            ];
        }
        return $rez;
    }

    /**
     * Cardurile salvate (jetoanele de plată WooCommerce), cu meta lor (ultimele cifre, expirarea, marca).
     *
     * @return list<array<string, mixed>>
     */
    public function jetoanePlata(): array
    {
        if (!$this->s->areTabel('woocommerce_payment_tokens')) {
            return [];
        }
        $meta = [];
        if ($this->s->areTabel('woocommerce_payment_tokenmeta')) {
            foreach ($this->s->randuri('SELECT payment_token_id, meta_key, meta_value FROM ' . $this->s->t('woocommerce_payment_tokenmeta')) as $r) {
                $meta[(int) $r['payment_token_id']][(string) $r['meta_key']] = (string) $r['meta_value'];
            }
        }
        $rez = [];
        foreach ($this->s->randuri('SELECT token_id, gateway_id, token, user_id, type, is_default FROM ' . $this->s->t('woocommerce_payment_tokens') . ' ORDER BY token_id') as $r) {
            $rez[] = ['wc_id' => (int) $r['token_id'], 'procesator' => (string) $r['gateway_id'], 'token' => (string) $r['token'], 'wp_user_id' => (int) $r['user_id'],
                'tip' => (string) $r['type'], 'implicita' => (int) $r['is_default'] === 1, 'meta' => $meta[(int) $r['token_id']] ?? []];
        }
        return $rez;
    }

    /**
     * Comenzile și rambursările lor, în aceeași formă din HPOS sau din postări: id, tip, părinte, stare, sume, client, adrese,
     * plată, date, cheia comenzii, nota clientului, meta (cheile întâlnite), liniile (cu meta) și notele.
     *
     * @return list<array<string, mixed>>
     */
    public function comenzi(): array
    {
        $comenzi = $this->hpos() ? $this->comenziHpos() : $this->comenziPostari();
        $iduri = array_column($comenzi, 'wc_id');
        $linii = $this->linii($iduri);
        $note = $this->note($iduri);
        foreach ($comenzi as &$c) {
            $c['linii'] = $linii[$c['wc_id']] ?? [];
            $c['note'] = $note[$c['wc_id']] ?? [];
        }
        unset($c);
        return $comenzi;
    }

    /** @return list<array<string, mixed>> */
    private function comenziHpos(): array
    {
        $s = $this->s;
        $operational = [];
        if ($s->areTabel('wc_order_operational_data')) {
            foreach ($s->randuri('SELECT order_id, order_key, date_paid_gmt, date_completed_gmt, shipping_total_amount, shipping_tax_amount, discount_total_amount, '
                . 'discount_tax_amount, created_via FROM '
                . $s->t('wc_order_operational_data')) as $r) {
                $operational[(int) $r['order_id']] = $r;
            }
        }
        $adrese = [];
        if ($s->areTabel('wc_order_addresses')) {
            foreach ($s->randuri('SELECT order_id, address_type, first_name, last_name, company, address_1, address_2, city, state, postcode, country, email, phone FROM '
                . $s->t('wc_order_addresses')) as $r) {
                $adrese[(int) $r['order_id']][(string) $r['address_type']] = $r;
            }
        }
        $meta = [];
        if ($s->areTabel('wc_orders_meta')) {
            foreach ($s->randuri('SELECT order_id, meta_key, meta_value FROM ' . $s->t('wc_orders_meta') . ' ORDER BY id') as $r) {
                $meta[(int) $r['order_id']][(string) $r['meta_key']] ??= SursaWordPress::desface((string) $r['meta_value']);
            }
        }
        $rez = [];
        foreach ($s->randuri('SELECT id, status, currency, type, total_amount, customer_id, billing_email, date_created_gmt, date_updated_gmt, parent_order_id, '
            . 'payment_method, payment_method_title, transaction_id, customer_note FROM ' . $s->t('wc_orders') . ' ORDER BY id') as $r) {
            $id = (int) $r['id'];
            $o = $operational[$id] ?? [];
            $rez[] = [
                'wc_id' => $id,
                'tip' => (string) $r['type'],
                'parinte' => (int) $r['parent_order_id'],
                'stare' => (string) $r['status'],
                'moneda' => (string) $r['currency'],
                'total' => (float) $r['total_amount'],
                // Transportul și reducerea cu taxa lor: liniile (subtotalul) sunt și ele cu taxă, ca suma să dea totalul.
                'transport' => (float) ($o['shipping_total_amount'] ?? 0) + (float) ($o['shipping_tax_amount'] ?? 0),
                'reducere' => (float) ($o['discount_total_amount'] ?? 0) + (float) ($o['discount_tax_amount'] ?? 0),
                'wp_client' => (int) $r['customer_id'],
                'email' => trim((string) $r['billing_email']),
                'creat_la' => $this->dinGmt($r['date_created_gmt']),
                'modificat_la' => $this->dinGmt($r['date_updated_gmt']),
                'platit_la' => $this->dinGmt($o['date_paid_gmt'] ?? null),
                'finalizat_la' => $this->dinGmt($o['date_completed_gmt'] ?? null),
                'metoda' => (string) $r['payment_method'],
                'tranzactie' => (string) $r['transaction_id'],
                'cheie' => (string) ($o['order_key'] ?? ''),
                'nota_client' => (string) $r['customer_note'],
                'facturare' => self::adresa($adrese[$id]['billing'] ?? []),
                'livrare' => self::adresa($adrese[$id]['shipping'] ?? []),
                'meta' => $meta[$id] ?? [],
            ];
        }
        return $rez;
    }

    /** @return list<array<string, mixed>> */
    private function comenziPostari(): array
    {
        // Abonamentele (WooCommerce Subscriptions) se citesc și ele, ca planul să le refuze ca sub HPOS (tipul lor).
        $posturi = $this->s->postari(['shop_order', 'shop_order_refund', 'shop_subscription']);
        $iduri = array_map(static fn (array $p): int => (int) $p['ID'], $posturi);
        $meta = $this->s->meta($iduri);
        $rez = [];
        foreach ($posturi as $p) {
            $id = (int) $p['ID'];
            $m = $meta[$id] ?? [];
            $adresa = static function (string $tip) use ($m): array {
                $a = [];
                foreach (['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone'] as $c) {
                    $a[$c] = (string) ($m['_' . $tip . '_' . $c] ?? '');
                }
                return $a;
            };
            $platit = $m['_date_paid'] ?? null;
            $rez[] = [
                'wc_id' => $id,
                'tip' => (string) $p['post_type'],
                'parinte' => (int) $p['post_parent'],
                'stare' => (string) $p['post_status'],
                'moneda' => (string) ($m['_order_currency'] ?? ''),
                'total' => (float) ($m['_order_total'] ?? $m['_refund_amount'] ?? 0),
                'transport' => (float) ($m['_order_shipping'] ?? 0) + (float) ($m['_order_shipping_tax'] ?? 0),
                'reducere' => (float) ($m['_cart_discount'] ?? 0) + (float) ($m['_cart_discount_tax'] ?? 0),
                'wp_client' => (int) ($m['_customer_user'] ?? 0),
                'email' => trim((string) ($m['_billing_email'] ?? '')),
                'creat_la' => $this->dinGmt($p['post_date_gmt']) ?? (string) $p['post_date'],
                'modificat_la' => $this->dinGmt($p['post_modified_gmt']),
                'platit_la' => $platit !== null ? $this->dinUnix($platit) : (isset($m['_paid_date']) ? (string) $m['_paid_date'] : null),
                'finalizat_la' => isset($m['_date_completed']) ? $this->dinUnix($m['_date_completed']) : null,
                'metoda' => (string) ($m['_payment_method'] ?? ''),
                'tranzactie' => (string) ($m['_transaction_id'] ?? ''),
                'cheie' => (string) ($m['_order_key'] ?? ''),
                'nota_client' => (string) $p['post_excerpt'],
                'facturare' => self::adresa($adresa('billing')),
                'livrare' => self::adresa($adresa('shipping')),
                'meta' => $m,
            ];
        }
        return $rez;
    }

    /** O dată a bazei WordPress („Y-m-d H:i:s”) sau null pentru gol și „0000-00-00…” (MySQL 8 strict le refuză). */
    private static function dataSauNimic(mixed $v): ?string
    {
        $t = trim((string) $v);
        return $t === '' || str_starts_with($t, '0000-00-00') ? null : $t;
    }

    /** @param array<string, mixed> $a @return array<string, string> */
    private static function adresa(array $a): array
    {
        $rez = [];
        foreach (['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone'] as $c) {
            $rez[$c] = trim((string) ($a[$c] ?? ''));
        }
        return $rez;
    }

    /**
     * Liniile comenzilor (produse, transport, taxe suplimentare, cupoane, taxe), cu meta lor.
     *
     * @param list<int> $comenzi
     * @return array<int, list<array<string, mixed>>>
     */
    private function linii(array $comenzi): array
    {
        if ($comenzi === [] || !$this->s->areTabel('woocommerce_order_items')) {
            return [];
        }
        $linii = [];
        $iduriLinii = [];
        foreach (array_chunk($comenzi, 500) as $bucata) {
            foreach ($this->s->randuri('SELECT order_item_id, order_item_name, order_item_type, order_id FROM ' . $this->s->t('woocommerce_order_items')
                . ' WHERE order_id IN (' . implode(',', array_map('intval', $bucata)) . ') ORDER BY order_item_id') as $r) {
                $linii[(int) $r['order_id']][] = ['wc_id' => (int) $r['order_item_id'], 'nume' => html_entity_decode((string) $r['order_item_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'tip' => (string) $r['order_item_type'], 'meta' => []];
                $iduriLinii[] = (int) $r['order_item_id'];
            }
        }
        $meta = [];
        if ($this->s->areTabel('woocommerce_order_itemmeta')) {
            foreach (array_chunk($iduriLinii, 500) as $bucata) {
                if ($bucata === []) {
                    continue;
                }
                foreach ($this->s->randuri('SELECT order_item_id, meta_key, meta_value FROM ' . $this->s->t('woocommerce_order_itemmeta')
                    . ' WHERE order_item_id IN (' . implode(',', $bucata) . ') ORDER BY meta_id') as $r) {
                    $meta[(int) $r['order_item_id']][(string) $r['meta_key']] ??= (string) $r['meta_value'];
                }
            }
        }
        foreach ($linii as &$lista) {
            foreach ($lista as &$l) {
                $l['meta'] = $meta[$l['wc_id']] ?? [];
            }
            unset($l);
        }
        unset($lista);
        return $linii;
    }

    /**
     * Notele comenzilor (comentariile `order_note`), cu „pentru client” din meta lor.
     *
     * @param list<int> $comenzi
     * @return array<int, list<array<string, mixed>>>
     */
    private function note(array $comenzi): array
    {
        if ($comenzi === [] || !$this->s->areTabel('comments')) {
            return [];
        }
        $pentruClient = [];
        if ($this->s->areTabel('commentmeta')) {
            foreach ($this->s->randuri("SELECT comment_id FROM " . $this->s->t('commentmeta') . " WHERE meta_key = 'is_customer_note' AND meta_value = '1'") as $r) {
                $pentruClient[(int) $r['comment_id']] = true;
            }
        }
        $rez = [];
        foreach (array_chunk($comenzi, 500) as $bucata) {
            foreach ($this->s->randuri("SELECT comment_ID, comment_post_ID, comment_author, comment_date_gmt, comment_content FROM " . $this->s->t('comments')
                . " WHERE comment_type = 'order_note' AND comment_post_ID IN (" . implode(',', array_map('intval', $bucata)) . ') ORDER BY comment_ID') as $r) {
                $rez[(int) $r['comment_post_ID']][] = ['wc_id' => (int) $r['comment_ID'], 'autor' => (string) $r['comment_author'],
                    'creat_la' => $this->dinGmt($r['comment_date_gmt']), 'text' => (string) $r['comment_content'],
                    'pentru_client' => isset($pentruClient[(int) $r['comment_ID']])];
            }
        }
        return $rez;
    }

    /**
     * Cupoanele, cu meta lor și cine le-a folosit (`_used_by`: id-uri de cont sau adrese de email).
     *
     * @return list<array<string, mixed>>
     */
    public function cupoane(): array
    {
        $posturi = $this->s->postari(['shop_coupon'], ['publish', 'private', 'draft', 'pending', 'future']);
        $iduri = array_map(static fn (array $p): int => (int) $p['ID'], $posturi);
        $meta = $this->s->meta($iduri);
        $folosiri = $this->s->metaMultipla($iduri, '_used_by');
        $rez = [];
        foreach ($posturi as $p) {
            $id = (int) $p['ID'];
            $rez[] = ['wc_id' => $id, 'cod' => html_entity_decode((string) $p['post_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'descriere' => (string) $p['post_excerpt'],
                'stare' => (string) $p['post_status'], 'creat_la' => (string) $p['post_date'], 'meta' => $meta[$id] ?? [], 'folosit_de' => $folosiri[$id] ?? []];
        }
        return $rez;
    }

    /**
     * Permisiunile de descărcare și jurnalul descărcărilor (fără adresa IP).
     *
     * @return array{permisiuni: list<array<string, mixed>>, jurnal: list<array<string, mixed>>}
     */
    public function descarcari(): array
    {
        $permisiuni = [];
        if ($this->s->areTabel('woocommerce_downloadable_product_permissions')) {
            foreach ($this->s->randuri('SELECT permission_id, download_id, product_id, order_id, user_email, user_id, downloads_remaining, access_granted, '
                . 'access_expires, download_count FROM ' . $this->s->t('woocommerce_downloadable_product_permissions') . ' ORDER BY permission_id') as $r) {
                $permisiuni[] = ['wc_id' => (int) $r['permission_id'], 'fisier' => (string) $r['download_id'], 'wc_produs' => (int) $r['product_id'],
                    'wc_comanda' => (int) $r['order_id'], 'email' => trim((string) $r['user_email']), 'wp_user_id' => (int) $r['user_id'],
                    'ramase' => trim((string) $r['downloads_remaining']) === '' ? null : (int) $r['downloads_remaining'],
                    'de_la' => self::dataSauNimic($r['access_granted']), 'pana' => self::dataSauNimic($r['access_expires']),
                    'facute' => (int) $r['download_count']];
            }
        }
        $jurnal = [];
        if ($this->s->areTabel('wc_download_log')) {
            foreach ($this->s->randuri('SELECT download_log_id, timestamp, permission_id, user_id FROM ' . $this->s->t('wc_download_log') . ' ORDER BY download_log_id') as $r) {
                $jurnal[] = ['wc_id' => (int) $r['download_log_id'], 'la' => $this->dinGmt($r['timestamp']), 'wc_permisiune' => (int) $r['permission_id'],
                    'wp_user_id' => (int) $r['user_id']];
            }
        }
        return ['permisiuni' => $permisiuni, 'jurnal' => $jurnal];
    }

    /**
     * Termenii unei taxonomii pe postările date: [post_id => list<[id, nume, slug]>], în ordinea termenilor.
     *
     * @param list<int> $iduri
     * @return array<int, list<array{id: int, nume: string, slug: string}>>
     */
    private function termeniPePostari(string $taxonomie, array $iduri): array
    {
        $s = $this->s;
        if ($iduri === [] || !$s->areTabel('term_relationships') || !$s->areTabel('term_taxonomy') || !$s->areTabel('terms')) {
            return [];
        }
        $rez = [];
        foreach (array_chunk($iduri, 500) as $bucata) {
            foreach ($s->randuri('SELECT tr.object_id, t.term_id, t.name, t.slug FROM ' . $s->t('term_relationships') . ' tr JOIN ' . $s->t('term_taxonomy')
                . ' tt ON tt.term_taxonomy_id = tr.term_taxonomy_id JOIN ' . $s->t('terms') . ' t ON t.term_id = tt.term_id WHERE tt.taxonomy = ? AND tr.object_id IN ('
                . implode(',', array_map('intval', $bucata)) . ') ORDER BY tr.object_id, tr.term_order, t.term_id', [$taxonomie]) as $r) {
                $rez[(int) $r['object_id']][] = ['id' => (int) $r['term_id'], 'nume' => html_entity_decode((string) $r['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'slug' => rawurldecode((string) $r['slug'])];
            }
        }
        return $rez;
    }

    /**
     * Adresa publică a fișierului fiecărui atașament dat (`/wp-content/uploads/<_wp_attached_file>`), cum o servește și site-ul nou
     * (drumul capturat păstrează arborele uploads).
     *
     * @param list<int> $iduri
     * @return array<int, string>
     */
    private function fisiereAtasamente(array $iduri): array
    {
        $rez = [];
        foreach ($this->s->meta($iduri, ['_wp_attached_file']) as $id => $m) {
            $f = ltrim(str_replace('\\', '/', (string) ($m['_wp_attached_file'] ?? '')), '/');
            if ($f !== '' && !str_contains($f, '..') && preg_match('#^[^:?\#]+$#', $f) === 1) {
                $rez[$id] = '/wp-content/uploads/' . $f;
            }
        }
        return $rez;
    }
}
