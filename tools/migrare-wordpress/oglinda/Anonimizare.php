<?php

declare(strict_types=1);

namespace App\Support\ImportWordPress\Oglinda;

use PDO;

/**
 * Anonimizarea oglinzii (`tools/migrare-wordpress/restaureaza-export-wp.php --anonimizeaza`; decizia 5: repetiția pe copia de verificare): adresele de
 * email, numele, telefoanele, adresele poștale, IP-urile, jetoanele și hash-urile parolelor clienților devin valori inventate, ACEEAȘI
 * valoare veche → aceeași valoare nouă în toate tabelele (o cheie HMAC aleatoare a rulării, nepăstrată), deci legăturile (contul și
 * comenzile lui, abonatul MailPoet și clientul) rămân și importul face același plan, cu altă identitate. Emailurile devin
 * `c<12 hexa>@exemplu.invalid` (după forma lor fără majuscule și spații: două adrese egale pentru import rămân egale).
 *
 * Coloanele sunt numite mai jos, pe tabele; meta-urile (postmeta, wc_orders_meta, usermeta, woocommerce_order_itemmeta) după cheie (și
 * orice altă cheie `_billing_…`/`_shipping_…` a unui plugin de facturare, ca valoare a clientului); cererile de date personale
 * (`user_request`); în orice text rămas (notele comenzilor, erorile cozilor și jurnalele automatizărilor MailPoet, valorile
 * serializate) adresele de email găsite se înlocuiesc la fel, cu serializarea refăcută.
 */
final class Anonimizare
{
    /**
     * tabel => [coloana => felul]. Felurile: email, nume, telefon, adresa, ip, jeton (jeton15: cel de 15 caractere al dezabonării MailPoet),
     * hash, valoare (o valoare a clientului oarecare: câmpurile MailPoet ale abonatului), text (doar emailurile din el), gol.
     */
    public const COLOANE = [
        'users' => ['user_email' => 'email', 'user_login' => 'login', 'user_nicename' => 'login', 'display_name' => 'nume', 'user_pass' => 'hash', 'user_url' => 'gol'],
        'comments' => ['comment_author' => 'nume', 'comment_author_email' => 'email', 'comment_author_IP' => 'ip', 'comment_author_url' => 'gol',
            'comment_agent' => 'gol', 'comment_content' => 'text'],
        'wc_orders' => ['billing_email' => 'email', 'ip_address' => 'ip', 'user_agent' => 'gol', 'transaction_id' => 'jeton', 'customer_note' => 'text'],
        'wc_order_addresses' => ['first_name' => 'nume', 'last_name' => 'nume', 'company' => 'nume', 'address_1' => 'adresa', 'address_2' => 'adresa',
            'city' => 'adresa', 'postcode' => 'cod', 'phone' => 'telefon', 'email' => 'email'],
        'wc_order_operational_data' => ['order_key' => 'cheie_comanda', 'cart_hash' => 'jeton'],
        'woocommerce_payment_tokens' => ['token' => 'jeton'],
        'woocommerce_downloadable_product_permissions' => ['user_email' => 'email', 'order_key' => 'cheie_comanda'],
        'wc_download_log' => ['user_ip_address' => 'ip'],
        'mailpoet_subscribers' => ['email' => 'email', 'first_name' => 'nume', 'last_name' => 'nume', 'subscribed_ip' => 'ip', 'confirmed_ip' => 'ip',
            'link_token' => 'jeton', 'unsubscribe_token' => 'jeton15'],
        'mailpoet_subscriber_custom_field' => ['value' => 'valoare'],
        'mailpoet_scheduled_task_subscribers' => ['error' => 'text'],
        'mailpoet_automation_run_logs' => ['error' => 'text', 'data' => 'text'],
        'mailpoet_statistics_unsubscribes' => ['reason_text' => 'text'],
    ];

    /** Meta-urile anonimizate (postmeta și wc_orders_meta: comenzile; usermeta: conturile). */
    public const META = [
        '_billing_email' => 'email', '_billing_first_name' => 'nume', '_billing_last_name' => 'nume', '_billing_company' => 'nume', '_billing_phone' => 'telefon',
        '_billing_address_1' => 'adresa', '_billing_address_2' => 'adresa', '_billing_city' => 'adresa', '_billing_postcode' => 'cod',
        '_shipping_first_name' => 'nume', '_shipping_last_name' => 'nume', '_shipping_company' => 'nume', '_shipping_phone' => 'telefon',
        '_shipping_address_1' => 'adresa', '_shipping_address_2' => 'adresa', '_shipping_city' => 'adresa', '_shipping_postcode' => 'cod',
        '_billing_address_index' => 'gol', '_shipping_address_index' => 'gol', '_customer_ip_address' => 'ip', '_customer_user_agent' => 'gol',
        '_order_key' => 'cheie_comanda', '_transaction_id' => 'jeton', '_stripe_customer_id' => 'stripe_client', '_stripe_source_id' => 'jeton',
        '_stripe_intent_id' => 'jeton', '_stripe_charge_captured' => null,
        'first_name' => 'nume', 'last_name' => 'nume', 'nickname' => 'nume',
        'billing_first_name' => 'nume', 'billing_last_name' => 'nume', 'billing_company' => 'nume', 'billing_phone' => 'telefon', 'billing_email' => 'email',
        'billing_address_1' => 'adresa', 'billing_address_2' => 'adresa', 'billing_city' => 'adresa', 'billing_postcode' => 'cod',
        'shipping_first_name' => 'nume', 'shipping_last_name' => 'nume', 'shipping_company' => 'nume', 'shipping_phone' => 'telefon',
        'shipping_address_1' => 'adresa', 'shipping_address_2' => 'adresa', 'shipping_city' => 'adresa', 'shipping_postcode' => 'cod',
    ];

    /**
     * Celelalte meta-uri de facturare și livrare (`_billing_cnp`, `billing_cui`, `_shipping_nume_firma`…, ale pluginurilor de facturare):
     * valori ale clientului, afară de sufixele acestea (țara, județul, metoda, sumele).
     */
    private const META_ADRESE_NEPERSONALE = '/_(country|state|method|method_title|total|tax|amount|cost|same_as_billing|is_company)$/';

    /** Comenzile în postări (fără HPOS): parola postării e cheia comenzii, extrasul e nota clientului. */
    private const TIPURI_COMANDA = ['shop_order', 'shop_order_refund', 'shop_order_placehold'];

    private string $cheie;

    /** @var array<string, int> */
    public array $numar = [];

    public function __construct(private readonly PDO $pdo, private readonly string $prefix, ?string $cheie = null)
    {
        $this->cheie = $cheie ?? random_bytes(32);
    }

    private function h(string $fel, string $v): string
    {
        return hash_hmac('sha256', $fel . "\0" . $v, $this->cheie);
    }

    /** Valoarea inventată a unei valori vechi, după fel (aceeași pentru aceeași valoare). */
    public function valoare(string $fel, ?string $v): ?string
    {
        if ($v === null || ($v === '' && $fel !== 'hash')) {
            return $v;
        }
        switch ($fel) {
            case 'email':
                return 'c' . substr($this->h('email', mb_strtolower(trim($v), 'UTF-8')), 0, 12) . '@exemplu.invalid';
            case 'login':
                return 'client-' . substr($this->h('login', mb_strtolower($v, 'UTF-8')), 0, 10);
            case 'nume':
                return 'Nume ' . strtoupper(substr($this->h('nume', $v), 0, 6));
            case 'telefon':
                return '07' . str_pad((string) (hexdec(substr($this->h('telefon', $v), 0, 7)) % 100000000), 8, '0', STR_PAD_LEFT);
            case 'adresa':
                return 'Strada Inventată ' . (hexdec(substr($this->h('adresa', $v), 0, 4)) % 200 + 1);
            case 'cod':
                return (string) (100000 + hexdec(substr($this->h('cod', $v), 0, 5)) % 800000);
            case 'ip':
                $x = $this->h('ip', $v);
                return '10.' . hexdec(substr($x, 0, 2)) . '.' . hexdec(substr($x, 2, 2)) . '.' . hexdec(substr($x, 4, 2));
            case 'jeton':
                return 'anon_' . substr($this->h('jeton', $v), 0, 24);
            case 'jeton15':
                return substr($this->h('jeton15', $v), 0, 15);
            case 'valoare':
                if (in_array(strtolower(trim($v)), ['0', '1', 'yes', 'no', 'da', 'nu', 'on', 'off'], true)) {
                    return $v;
                }
                return preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}/', $v) === 1 ? '2000-01-01' : 'Valoare ' . strtoupper(substr($this->h('valoare', $v), 0, 6));
            case 'stripe_client':
                return 'cus_anon' . substr($this->h('stripe', $v), 0, 14);
            case 'cheie_comanda':
                return 'wc_order_' . substr($this->h('cheie', $v), 0, 13);
            case 'hash':
                // Un hash bcrypt al unei parole aleatoare, neștiute: contul există, dar nimeni nu intră cu parola veche.
                return '$wp' . password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT);
            case 'gol':
                return '';
            case 'text':
                return $this->emailuriDin($v);
        }
        return $v;
    }

    /** Adresele de email dintr-un text (și din valorile serializate sau JSON), înlocuite; serializarea refăcută. */
    public function emailuriDin(string $v): string
    {
        $re = '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/';
        if (preg_match($re, $v) !== 1) {
            return $v;
        }
        $t = trim($v);
        if ($t !== '' && preg_match('/^(a|s):/', $t) === 1) {
            $d = @unserialize($t, ['allowed_classes' => false]);
            if ($d !== false || $t === 'b:0;') {
                return serialize($this->peArbore($d, $re));
            }
        }
        return (string) preg_replace_callback($re, fn (array $m): string => (string) $this->valoare('email', $m[0]), $v);
    }

    private function peArbore(mixed $d, string $re): mixed
    {
        if (is_array($d)) {
            $r = [];
            foreach ($d as $k => $x) {
                $r[$k] = $this->peArbore($x, $re);
            }
            return $r;
        }
        return is_string($d) ? (string) preg_replace_callback($re, fn (array $m): string => (string) $this->valoare('email', $m[0]), $d) : $d;
    }

    private function areTabel(string $t): bool
    {
        $q = $this->pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $q->execute([$this->prefix . $t]);
        return (int) $q->fetchColumn() > 0;
    }

    /** @return list<string> */
    private function coloane(string $t): array
    {
        $q = $this->pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $q->execute([$this->prefix . $t]);
        return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Cheia primară a unui tabel (prima coloană). */
    private function cheiePrimara(string $t): ?string
    {
        $q = $this->pdo->prepare("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? "
            . "AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY ORDINAL_POSITION");
        $q->execute([$this->prefix . $t]);
        $c = $q->fetchAll(PDO::FETCH_COLUMN);
        return count($c) === 1 ? (string) $c[0] : null;
    }

    /** Toate tabelele oglinzii. @return array<string, int> câte valori s-au schimbat, pe tabel */
    public function ruleaza(): array
    {
        $this->pdo->exec("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
        foreach (self::COLOANE as $t => $coloane) {
            if ($this->areTabel($t)) {
                $existente = $this->coloane($t);
                $this->tabel($t, array_intersect_key($coloane, array_flip($existente)));
            }
        }
        // woocommerce_order_itemmeta: datele puse pe produsul comandat (participantul unui atelier, de exemplu): emailurile din ele.
        foreach (['postmeta' => 'meta_id', 'wc_orders_meta' => 'id', 'usermeta' => 'umeta_id', 'woocommerce_order_itemmeta' => 'meta_id'] as $t => $id) {
            if ($this->areTabel($t)) {
                $this->meta($t, $id);
            }
        }
        if ($this->areTabel('posts')) {
            $this->comenziInPostari();
            $this->cereriDate();
        }
        foreach (['options' => ['option_id', 'option_value'], 'mailpoet_settings' => ['id', 'value']] as $t => [$id, $col]) {
            if ($this->areTabel($t)) {
                $this->texte($t, $id, $col);
            }
        }
        return $this->numar;
    }

    /** @param array<string, string> $coloane */
    private function tabel(string $t, array $coloane): void
    {
        $pk = $this->cheiePrimara($t);
        if ($pk === null || $coloane === []) {
            return;
        }
        $q = static fn (string $n): string => '`' . str_replace('`', '``', $n) . '`';
        $nume = $q($this->prefix . $t);
        $sel = $this->pdo->query('SELECT ' . $q($pk) . ', ' . implode(', ', array_map($q, array_keys($coloane))) . ' FROM ' . $nume)->fetchAll(PDO::FETCH_NUM);
        $upd = $this->pdo->prepare('UPDATE ' . $nume . ' SET ' . implode(', ', array_map(static fn (string $c): string => $q($c) . ' = ?', array_keys($coloane)))
            . ' WHERE ' . $q($pk) . ' = ?');
        $this->pdo->beginTransaction();
        foreach ($sel as $r) {
            $nou = [];
            $schimbat = false;
            foreach (array_values($coloane) as $i => $fel) {
                $v = $r[$i + 1];
                $n = $this->valoare($fel, $v === null ? null : (string) $v);
                $schimbat = $schimbat || $n !== $v;
                $nou[] = $n;
            }
            if ($schimbat) {
                $upd->execute(array_merge($nou, [$r[0]]));
                $this->numar[$t] = ($this->numar[$t] ?? 0) + 1;
            }
        }
        $this->pdo->commit();
    }

    private function meta(string $t, string $id): void
    {
        $nume = '`' . $this->prefix . $t . '`';
        $sel = $this->pdo->query('SELECT `' . $id . '`, meta_key, meta_value FROM ' . $nume)->fetchAll(PDO::FETCH_NUM);
        $upd = $this->pdo->prepare('UPDATE ' . $nume . ' SET meta_value = ? WHERE `' . $id . '` = ?');
        $this->pdo->beginTransaction();
        foreach ($sel as [$i, $k, $v]) {
            if ($v === null) {
                continue;
            }
            $k = (string) $k;
            $k = $t === 'usermeta' && str_starts_with($k, $this->prefix . '_stripe') ? substr($k, strlen($this->prefix)) : $k;
            $fel = array_key_exists($k, self::META) ? self::META[$k]
                : (preg_match('/^_?(billing|shipping)_/', $k) === 1 && preg_match(self::META_ADRESE_NEPERSONALE, $k) !== 1 ? 'valoare' : 'text');
            if ($fel === null) {
                continue;
            }
            $n = $this->valoare($fel, (string) $v);
            if ($n !== $v) {
                $upd->execute([$n, $i]);
                $this->numar[$t] = ($this->numar[$t] ?? 0) + 1;
            }
        }
        $this->pdo->commit();
    }

    private function comenziInPostari(): void
    {
        $nume = '`' . $this->prefix . 'posts`';
        $in = implode(',', array_map(fn (string $x): string => (string) $this->pdo->quote($x), self::TIPURI_COMANDA));
        $sel = $this->pdo->query('SELECT ID, post_password, post_excerpt FROM ' . $nume . ' WHERE post_type IN (' . $in . ')')->fetchAll(PDO::FETCH_NUM);
        $upd = $this->pdo->prepare('UPDATE ' . $nume . ' SET post_password = ?, post_excerpt = ? WHERE ID = ?');
        $this->pdo->beginTransaction();
        foreach ($sel as [$id, $parola, $extras]) {
            $p = $this->valoare('cheie_comanda', (string) $parola);
            $e = $this->valoare('text', (string) $extras);
            if ($p !== $parola || $e !== $extras) {
                $upd->execute([$p, $e, $id]);
                $this->numar['posts'] = ($this->numar['posts'] ?? 0) + 1;
            }
        }
        $this->pdo->commit();
    }

    /**
     * Cererile de export sau ștergere a datelor (`user_request`, Unelte → Exportă/Șterge datele personale): titlul e adresa de
     * email a clientului, conținutul datele cererii, parola cheia confirmării.
     */
    private function cereriDate(): void
    {
        $nume = '`' . $this->prefix . 'posts`';
        $sel = $this->pdo->query('SELECT ID, post_title, post_content, post_password FROM ' . $nume . " WHERE post_type = 'user_request'")->fetchAll(PDO::FETCH_NUM);
        $upd = $this->pdo->prepare('UPDATE ' . $nume . ' SET post_title = ?, post_content = ?, post_password = ? WHERE ID = ?');
        $this->pdo->beginTransaction();
        foreach ($sel as [$id, $titlu, $continut, $parola]) {
            $t = $this->emailuriDin((string) $titlu);
            $c = $this->emailuriDin((string) $continut);
            if ($t !== $titlu || $c !== $continut || (string) $parola !== '') {
                $upd->execute([$t, $c, '', $id]);
                $this->numar['posts'] = ($this->numar['posts'] ?? 0) + 1;
            }
        }
        $this->pdo->commit();
    }

    private function texte(string $t, string $id, string $col): void
    {
        $nume = '`' . $this->prefix . $t . '`';
        $sel = $this->pdo->query('SELECT `' . $id . '`, `' . $col . '` FROM ' . $nume)->fetchAll(PDO::FETCH_NUM);
        $upd = $this->pdo->prepare('UPDATE ' . $nume . ' SET `' . $col . '` = ? WHERE `' . $id . '` = ?');
        $this->pdo->beginTransaction();
        foreach ($sel as [$i, $v]) {
            if ($v === null) {
                continue;
            }
            $n = $this->emailuriDin((string) $v);
            if ($n !== $v) {
                $upd->execute([$n, $i]);
                $this->numar[$t] = ($this->numar[$t] ?? 0) + 1;
            }
        }
        $this->pdo->commit();
    }
}
