<?php

declare(strict_types=1);

/**
 * Rularea exportatorului (deploy/gazda-veche/exporta.php) în teste, ca `wp eval-file`, fără WordPress: un `$wpdb` mic peste PDO
 * (doar ce folosește exportatorul: get_results cu ARRAY_N, query, flush, prefix, dbname, last_error, charset), funcțiile WordPress
 * ale adreselor pe WordPress-ul de probă (home_url, get_permalink, get_term_link, wc_get_page_id) și, cu EXPORTA_PROBA_MAILPOET=1, un
 * MailPoet de probă cu forma API-ului folosit (ContainerWrapper, NewslettersRepository, Renderer, SettingsController). Fișierul se
 * rulează ca la WP-CLI: citit și dat lui eval într-o funcție, cu argumentele în `$args`.
 *
 *   php tools/dev/lib/exporta-proba.php <dosarul WordPress> <baza> <prefix> [argumentele exportatorului…]
 *
 * Folosit de tools/dev/test-export-wp.php (poarta G-export-wp). Conexiunea: CMS_DEV_SOCK, CMS_DEV_DB_USER, CMS_DEV_DB_PAROLA.
 */

if (PHP_SAPI !== 'cli' || count($argv) < 4) {
    fwrite(STDERR, "folosire: php tools/dev/lib/exporta-proba.php <dosar WordPress> <baza> <prefix> [argumente…]\n");
    exit(2);
}

define('ABSPATH', rtrim($argv[1], '/') . '/');
const ARRAY_N = 'ARRAY_N';
const ARRAY_A = 'ARRAY_A';
const EXPORTA_PROBA_URL = 'https://pensiune-proba.test';
$GLOBALS['wp_version'] = '6.8.1';

final class wpdb
{
    public string $prefix;
    public string $dbname;
    public string $last_error = '';
    public string $charset = 'utf8mb4';
    private PDO $pdo;

    public function __construct(string $baza, string $prefix)
    {
        $this->pdo = new PDO('mysql:unix_socket=' . (getenv('CMS_DEV_SOCK') ?: ini_get('pdo_mysql.default_socket')) . ';dbname=' . $baza . ';charset=utf8mb4',
            (string) (getenv('CMS_DEV_DB_USER') ?: 'root'), (string) (getenv('CMS_DEV_DB_PAROLA') ?: ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT, PDO::ATTR_STRINGIFY_FETCHES => true, PDO::ATTR_EMULATE_PREPARES => true]);
        $this->prefix = $prefix;
        $this->dbname = $baza;
    }

    /** Ca wpdb::get_results: lista rândurilor, sau null cu last_error la o eroare. */
    public function get_results(string $sql, string $fel = 'OBJECT'): ?array
    {
        $st = $this->pdo->query($sql);
        if ($st === false) {
            $this->last_error = (string) ($this->pdo->errorInfo()[2] ?? 'eroare');
            return null;
        }
        $this->last_error = '';
        return $st->columnCount() > 0 ? $st->fetchAll($fel === ARRAY_A ? PDO::FETCH_ASSOC : PDO::FETCH_NUM) : [];
    }

    /** Ca wpdb::query: numărul de rânduri, sau false. */
    public function query(string $sql): int|bool
    {
        $r = $this->pdo->exec($sql);
        if ($r === false) {
            $this->last_error = (string) ($this->pdo->errorInfo()[2] ?? 'eroare');
            return false;
        }
        $this->last_error = '';
        return $r;
    }

    public function flush(): void
    {
    }
}

function home_url(string $cale = ''): string
{
    return EXPORTA_PROBA_URL . $cale;
}

function exporta_proba_db(): PDO
{
    static $pdo = null;
    return $pdo ??= new PDO('mysql:unix_socket=' . (getenv('CMS_DEV_SOCK') ?: ini_get('pdo_mysql.default_socket')) . ';dbname=' . $GLOBALS['wpdb']->dbname
        . ';charset=utf8mb4', (string) (getenv('CMS_DEV_DB_USER') ?: 'root'), (string) (getenv('CMS_DEV_DB_PAROLA') ?: ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

/** Adresa unei postări pe WordPress-ul de probă (structura /%postname%/, produsele sub /product/). */
function get_permalink(int $id): string|false
{
    $q = exporta_proba_db()->prepare('SELECT post_name, post_type, post_parent FROM `' . $GLOBALS['wpdb']->prefix . 'posts` WHERE ID = ?');
    $q->execute([$id]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if ($r === false) {
        return false;
    }
    $baza = ['product' => '/product/', 'project' => '/project/'][$r['post_type']] ?? '/';
    $parinte = (int) $r['post_parent'] > 0 && $r['post_type'] === 'page' ? rtrim((string) parse_url((string) get_permalink((int) $r['post_parent']), PHP_URL_PATH), '/') : '';
    return EXPORTA_PROBA_URL . ($parinte !== '' ? $parinte . '/' : $baza) . $r['post_name'] . '/';
}

function get_term_link(int $id, string $taxonomie): string
{
    $q = exporta_proba_db()->prepare('SELECT slug FROM `' . $GLOBALS['wpdb']->prefix . 'terms` WHERE term_id = ?');
    $q->execute([$id]);
    $baza = ['category' => '/category/', 'post_tag' => '/tag/', 'product_cat' => '/product-category/', 'product_tag' => '/product-tag/'][$taxonomie] ?? '/' . $taxonomie . '/';
    return EXPORTA_PROBA_URL . $baza . (string) $q->fetchColumn() . '/';
}

function wc_get_page_id(string $pagina): int
{
    $q = exporta_proba_db()->prepare('SELECT option_value FROM `' . $GLOBALS['wpdb']->prefix . 'options` WHERE option_name = ?');
    $q->execute(['woocommerce_' . $pagina . '_page_id']);
    return (int) $q->fetchColumn() ?: -1;
}

function is_multisite(): bool
{
    return false;
}

if (getenv('EXPORTA_PROBA_MAILPOET') === '1') {
    require __DIR__ . '/exporta-proba-mailpoet.php';
}

$GLOBALS['wpdb'] = new wpdb($argv[2], $argv[3]);

/** Ca EvalFile_Command::execute_eval: conținutul fișierului dat lui eval, cu argumentele poziționale în $args. */
(static function (string $fisier, array $args): void {
    eval('?>' . (string) file_get_contents($fisier));
})(dirname(__DIR__, 3) . '/deploy/gazda-veche/exporta.php', array_slice($argv, 4));
