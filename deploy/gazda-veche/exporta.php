<?php
/**
 * Exportatorul unui site WordPress de pe găzduirea veche (pista M a mutării unui site WooCommerce; docs/MAGAZIN-WC.md, „M. Exportul
 * de pe găzduirea veche”; docs/DEPLOY.md, „Mutarea de pe altă găzduire”). Un singur fișier, rulat de proprietar pe găzduirea veche,
 * cu WordPress încărcat de WP-CLI (singurul drum care merge acolo: `proc_open` e oprit, `wp db query` și `mysql` sunt refuzate):
 *
 *   wp eval-file exporta.php iesire=$HOME/export-wp                     exportul (se reia cu aceeași comandă dacă s-a oprit)
 *   wp eval-file exporta.php iesire=$HOME/export-wp mentenanta=porneste  exportul final: întâi WordPress în mentenanță
 *   wp eval-file exporta.php mentenanta=porneste|opreste                 doar mentenanța (.maintenance)
 *   wp eval-file exporta.php iesire=$HOME/export-mailpoet doar_mailpoet  doar mailpoet-export.json (fără SQL, fără liste)
 *
 * Argumentele sunt poziționale (WP-CLI nu primește alte opțiuni `--…` la eval-file): `iesire=<dosar>` (în afara docroot-ului,
 * de exemplu în $HOME; făcut 0700, fișierele 0600), `mentenanta=porneste|opreste`, `piesa_kb=<n>` (mărimea unei bucăți SQL
 * necomprimate, implicit 32768 = 32 MB), `fara_fisiere` (fără lista fișierelor), `doar_mailpoet` (doar `mailpoet-export.json`:
 * randările pe care le poate face doar un WordPress pornit, pentru adoptarea pe același cont, docs/DEPLOY.md, „Newsletter-ul
 * MailPoet la import”; nicio tabelă, nicio parolă, nicio adresă, niciun `stare.json` sau `manifest.json`; se dă singur, cu
 * `iesire=` un dosar nou sau gol, ori unul cu un `mailpoet-export.json` al unei rulări de dinainte, care se înlocuiește).
 *
 * Ce scrie în dosarul de ieșire (și NUMAI acolo; baza e doar citită, într-o singură imagine consecventă a rulării când serverul o
 * dă: START TRANSACTION … WITH CONSISTENT SNAPSHOT):
 *  - `sql/<tabel>.0000.sql.gz` (SHOW CREATE TABLE) și `sql/<tabel>.<n>.sql.gz` (INSERT-uri, cel mult `piesa_kb` necomprimat pe
 *    bucată, în ordinea cheii primare): DOAR tabelele din lista albă (TABELE, cele pe care le citește importul), valorile ca
 *    numere, NULL sau `X'…'` (hexa: niciun text al site-ului nu ajunge necodat într-o instrucțiune SQL); opțiunile, meta-urile
 *    conturilor și setările MailPoet filtrate pe listele lor albe, cheile secrete scoase și din valorile permise;
 *  - `mailpoet-export.json` (formatul `andaxi-mailpoet-export/1`), cu randatorul MailPoet însuși, când MailPoet e pornit;
 *  - `adrese.json`: adresele publice pentru captură (paginile, articolele, produsele, categoriile, paginile WooCommerce), făcute de
 *    WordPress (`get_permalink`, `get_term_link`), în forma `{"adrese": [{"fel", "cale"}]}` a lui `captureaza-wordpress.php --lista=`;
 *  - `fisiere.tsv` (calea, mărimea, sha256) și `fisiere.lista` (doar căile, pentru `rsync --files-from=`): tot ce e sub rădăcina
 *    WordPress (codul, temele, pluginurile, uploads/ cu woocommerce_uploads/, fișierele de la rădăcină, .htaccess), fără
 *    wp-config.php, .htpasswd, cheile private, copiile de siguranță, jurnalele și arhivele (EXCLUSE);
 *  - `manifest.json`: numerele, sha256-ul fiecărei părți, prefixul tabelelor, WP_HOME, WP_SITEURL, WP_CONTENT_DIR, UPLOADS; nicio
 *    dată personală. Ultimul rând tipărit dă sha256-ul lui: îl dai restaurării (`--sha-manifest=`), ancora lanțului;
 *  - `stare.json`: progresul (o rulare oprită se reia de la ultima bucată terminată).
 *
 * Nu ies niciodată: wp-config.php (sările, parola bazei), opțiunile din afara listei (cheile Stripe, SMTP, Site Kit, tranzitoriile,
 * sesiunile WooCommerce), cheile secrete din setările MailPoet, `session_tokens`, cheia de resetare a parolei, jurnalele, cheile API
 * și webhook-urile (tabelele lor nu sunt în listă), IP-ul din jurnalul descărcărilor (VC-MAG-06). Hash-urile parolelor clienților
 * ies (decizia 4: clienții își păstrează parola), deci dosarul de ieșire e al proprietarului: niciodată în chat sau în git.
 *
 * Scris pentru PHP-ul unei găzduiri obișnuite (7.4 sau mai nou), fără spațiu de nume și fără `declare` (WP-CLI rulează fișierul cu
 * eval, deci nici `__FILE__`, nici `__DIR__` nu sunt ale lui). Codurile de ieșire: 0 gata, 1 NU (nimic stricat; se reia), 2
 * folosire greșită.
 */

if (PHP_SAPI !== 'cli' || !defined('ABSPATH')) {
    echo "exporta.php rulează doar cu WP-CLI: wp eval-file exporta.php iesire=<dosar>\n";
    return;
}

if (!class_exists('AndaxiExportWp', false)) {
    final class AndaxiExportWp
    {
        const FORMAT = 'andaxi-export-wp/1';

        /**
         * Tabelele exportate (fără prefix): exact cele pe care le citesc importatorii (src/Support/ImportWordPress: nucleul, pista D,
         * pista E, pista J). Poarta G-export-wp cere ca fiecare tabel citit acolo să fie aici.
         */
        const TABELE = array(
            'options', 'posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'users', 'usermeta', 'comments', 'commentmeta',
            'aioseo_posts',
            'wc_orders', 'wc_order_addresses', 'wc_order_operational_data', 'wc_orders_meta', 'woocommerce_order_items', 'woocommerce_order_itemmeta',
            'woocommerce_payment_tokens', 'woocommerce_payment_tokenmeta', 'woocommerce_tax_rates', 'woocommerce_downloadable_product_permissions',
            'wc_download_log',
            'mailpoet_subscribers', 'mailpoet_segments', 'mailpoet_subscriber_segment', 'mailpoet_custom_fields', 'mailpoet_subscriber_custom_field',
            'mailpoet_settings', 'mailpoet_newsletters', 'mailpoet_newsletter_segment', 'mailpoet_newsletter_option', 'mailpoet_newsletter_option_fields',
            'mailpoet_newsletter_links', 'mailpoet_sending_queues', 'mailpoet_scheduled_tasks', 'mailpoet_scheduled_task_subscribers',
            'mailpoet_statistics_newsletters', 'mailpoet_statistics_opens', 'mailpoet_statistics_clicks', 'mailpoet_statistics_unsubscribes',
            'mailpoet_automations', 'mailpoet_automation_versions', 'mailpoet_automation_runs', 'mailpoet_automation_run_subjects',
            'mailpoet_automation_run_logs',
            'actionscheduler_actions',
        );

        /** Opțiunile WordPress exportate (`<prefix>options`): cele citite de importatori, plus `theme_mods_<tema activă>`. */
        const OPTIUNI = array(
            'WPLANG', 'active_plugins', 'admin_email', 'aioseo_options', 'aioseo_options_dynamic', 'blogdescription', 'blogname', 'category_base',
            'clarity_project_id', 'et_divi', 'googlesitekit_analytics-4_settings', 'googlesitekit_tagmanager_settings', 'gtm4wp-options', 'home',
            'page_for_posts', 'page_on_front', 'permalink_structure', 'posts_per_page', 'rank-math-options-titles', 'show_on_front', 'site_icon',
            'siteurl', 'stylesheet', 'template', 'wcpc_settings', 'woocommerce_calc_taxes', 'woocommerce_currency',
            'woocommerce_custom_orders_table_enabled', 'woocommerce_downloads_require_login', 'woocommerce_new_order_settings',
            'woocommerce_prices_include_tax', 'woocommerce_weight_unit', 'wp_attachment_pages_enabled', 'wp_page_for_privacy_policy', 'wpseo_titles',
            'woocommerce_cart_page_id', 'woocommerce_cart_redirect_after_add', 'woocommerce_checkout_page_id', 'woocommerce_currency_pos',
            'woocommerce_enable_coupons', 'woocommerce_myaccount_page_id', 'woocommerce_permalinks', 'woocommerce_price_decimal_sep', 'woocommerce_price_num_decimals',
            'woocommerce_price_thousand_sep', 'woocommerce_shop_page_id', 'woocommerce_terms_page_id', 'woocommerce_thumbnail_cropping',
            'woocommerce_thumbnail_cropping_custom_height', 'woocommerce_thumbnail_cropping_custom_width', 'woocommerce_thumbnail_image_width',
        );

        /** Meta-urile conturilor (`<prefix>usermeta`) exportate; `{p}` = prefixul tabelelor. Fără `session_tokens` și restul. */
        const META_CONTURI = array('first_name', 'last_name', '{p}capabilities', '_stripe_customer_id', '{p}_stripe_customer_id');
        const META_ADRESE = array('first_name', 'last_name', 'company', 'phone', 'email', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country');

        /**
         * Setările MailPoet (`<prefix>mailpoet_settings`) exportate, ca drumuri cu puncte: un rând intră doar cu aceste ramuri ale
         * valorii lui (restul, cu cheile serviciului de trimitere și ale SMTP-ului, rămâne pe găzduirea veche).
         */
        const SETARI_MAILPOET = array(
            'deactivate_subscriber_after_inactive_days', 'delete_unconfirmed_subscribers_after_days', 'mailpoet_subscribe_old_woocommerce_customers.enabled',
            'mta.frequency', 'obsolete_link_tokens_accepted_until', 'reEngagement.page', 'reply_to.address', 'sender.address', 'sender.name',
            'signup_confirmation.body', 'signup_confirmation.enabled', 'signup_confirmation.subject', 'signup_confirmation.use_mailpoet_editor',
            'signup_confirmation.transactional_email_id', 'subscribe.on_register.enabled', 'subscriber_email_notification.address',
            'subscriber_email_notification.enabled', 'subscription.pages', 'subscription.unsubscribe_survey', 'tracking.level',
            'woocommerce.optin_on_checkout',
        );

        /** Coloanele care ies goale (NULL, sau șirul gol unde coloana nu primește NULL). */
        const COLOANE_GOLITE = array('users' => array('user_activation_key'), 'wc_download_log' => array('user_ip_address'));

        /** Rândurile exportate ale unor tabele (condiția SQL, fixă): din Action Scheduler doar pașii automatizărilor MailPoet. */
        const RANDURI = array('actionscheduler_actions' => "hook = 'mailpoet/automation/step'");

        /**
         * Cheile scoase din orice valoare permisă (serializată sau JSON, la orice adâncime): licențe, chei API, parole, jetoane. Se
         * compară sfârșitul numelui, fără să ceară un „_” înainte, deci și numele camelCase cu un prefix (`openAiKey`, `googleMapsApiKey`,
         * `stripeSecretKey`, `fbAccessToken`, `smtpPassword`); doar `pass`/`pwd` cer un început de cuvânt (nu `bypass`).
         */
        const CHEI_SECRETE = '/(license_?key|licen[cs]e|api_?key|ai_?key|app_?key|auth_?key|access_?key|private_?key|secret|secret_?key|token|password|passwd|passphrase|credentials?)s?$|(^|_|-)(pass|pwd)$/i';

        /** O valoare serializată de PHP cu structură (tablou, obiect, șir, enum): se desface, altfel nu iese. */
        const SERIALIZAT = '/^(?:a:[0-9]+:\\{|[OC]:[0-9]+:"|s:[0-9]+:"|E:[0-9]+:")/';

        /** Fișierele care nu intră niciodată în listă (rel. la rădăcina WordPress; numele comparate fără majuscule). */
        const EXCLUSE_DOSARE = array('wp-content/ai1wm-backups', 'wp-content/updraft', 'wp-content/backups-dup-lite', 'wp-content/backup-db',
            'wp-content/backups', 'wp-content/wpvivid_backup', 'wp-content/uploads/wc-logs', 'wp-content/uploads/backwpup', 'wp-content/cache',
            'wp-content/upgrade', 'wp-content/uploads/wp-staging', 'wp-content/wflogs');

        /** @var array<string, string> */
        private $o = array();
        /** @var object */
        private $db;
        /** @var string */
        private $iesire = '';
        /** @var string */
        private $prefix = '';
        /** @var array<string, mixed> */
        private $stare = array();
        /** @var int */
        private $piesa = 33554432;
        /** @var bool */
        private $instantaneu = false;

        /** @param list<string> $args */
        public static function ruleaza(array $args, $wpdb): int
        {
            $e = new self();
            $e->db = $wpdb;
            try {
                return $e->principal($args);
            } catch (AndaxiExportWpNu $x) {
                self::scrie('NU    ' . $x->getMessage());
                self::scrie('NU: exportul nu e gata (se reia cu aceeași comandă, după ce rezolvi ce scrie mai sus).');
                return $x->cod;
            }
        }

        private static function scrie(string $rand): void
        {
            echo $rand, "\n";
        }

        /** @param list<string> $args */
        private function principal(array $args): int
        {
            foreach ($args as $a) {
                $a = (string) $a;
                if (preg_match('/^(iesire|mentenanta|piesa_kb)=(.*)$/', $a, $m) === 1) {
                    $this->o[$m[1]] = $m[2];
                } elseif ($a === 'fara_fisiere' || $a === 'doar_mailpoet') {
                    $this->o[$a] = '1';
                } else {
                    throw new AndaxiExportWpNu('argument necunoscut: ' . $a . ' (iesire=<dosar>, mentenanta=porneste|opreste, piesa_kb=<n>, fara_fisiere, doar_mailpoet)', 2);
                }
            }
            if (function_exists('is_multisite') && is_multisite()) {
                throw new AndaxiExportWpNu('un WordPress multisite nu se exportă așa', 2);
            }
            if (isset($this->o['doar_mailpoet'])) {
                return $this->doarMailPoet();
            }
            $mentenanta = isset($this->o['mentenanta']) ? $this->o['mentenanta'] : '';
            if ($mentenanta !== '' && !in_array($mentenanta, array('porneste', 'opreste'), true)) {
                throw new AndaxiExportWpNu('mentenanta=porneste sau mentenanta=opreste', 2);
            }
            if ($mentenanta === 'opreste') {
                if (isset($this->o['iesire'])) {
                    throw new AndaxiExportWpNu('mentenanta=opreste se dă singur (fără iesire=)', 2);
                }
                $this->opresteMentenanta();
                return 0;
            }
            if (!isset($this->o['iesire'])) {
                if ($mentenanta === 'porneste') {
                    $this->pornesteMentenanta();
                    return 0;
                }
                throw new AndaxiExportWpNu('lipsește iesire=<dosar> (de exemplu iesire=$HOME/export-wp, în afara docroot-ului)', 2);
            }
            if (isset($this->o['piesa_kb'])) {
                if (preg_match('/^[1-9][0-9]{0,4}$/', $this->o['piesa_kb']) !== 1 || (int) $this->o['piesa_kb'] > 65536) {
                    throw new AndaxiExportWpNu('piesa_kb=<număr de KB, cel mult 65536> (restaurarea primește bucăți de cel mult 64 MB)', 2);
                }
                $this->piesa = (int) $this->o['piesa_kb'] * 1024;
            }
            $this->prefix = (string) $this->db->prefix;
            if (preg_match('/^[A-Za-z0-9_]{1,40}$/', $this->prefix) !== 1) {
                throw new AndaxiExportWpNu('prefixul tabelelor are alte caractere decât litere, cifre și „_”', 2);
            }
            $this->pregatesteIesirea();
            self::scrie('== Exportul WordPress (' . self::FORMAT . ') în ' . $this->iesire);
            if ($mentenanta === 'porneste') {
                $this->pornesteMentenanta();
            }
            $this->incepeInstantaneul();
            $tabele = $this->tabeleExistente();
            $inceput = $this->amprenteTabele($tabele);
            if (!isset($this->stare['amprente_inceput'])) {
                $this->stare['amprente_inceput'] = $inceput;
                $this->salveazaStarea();
            }
            foreach (array_keys($tabele) as $t) {
                $this->exportaTabel($t);
            }
            $sfarsit = $this->amprenteTabele($tabele);
            $mailpoet = $this->exportaMailPoet();
            $adrese = $this->exportaAdrese();
            $fisiere = isset($this->o['fara_fisiere']) ? array('sarit' => 'fara_fisiere') : $this->listaFisiere();
            $this->db->query('ROLLBACK');
            $manifest = $this->manifest($tabele, $inceput, $sfarsit, $mailpoet, $adrese, $fisiere);
            $text = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            $this->scrieFisier($this->iesire . '/manifest.json', $text);
            $this->stare['gata'] = true;
            $this->salveazaStarea();
            foreach ($manifest['probleme'] as $p) {
                self::scrie('ATENȚIE ' . $p);
            }
            self::scrie('OK    ' . count($manifest['tabele']) . ' tabele, ' . $manifest['numere']['randuri'] . ' rânduri, ' . $manifest['numere']['piese_sql']
                . ' bucăți SQL; ' . (is_array($fisiere) && isset($fisiere['numar']) ? $fisiere['numar'] . ' fișiere (' . round($fisiere['octeti'] / 1048576, 1) . ' MB)' : 'fără lista fișierelor')
                . '; mailpoet-export.json: ' . ($mailpoet['scris'] ? 'da' : 'nu (' . $mailpoet['motiv'] . ')') . '; adrese: ' . $adrese['numar']);
            if (file_exists(ABSPATH . '.maintenance')) {
                self::scrie('INFO  WordPress e în mentenanță (.maintenance); îl scoți cu: wp eval-file exporta.php mentenanta=opreste');
            }
            self::scrie('GATA: exportul e în ' . $this->iesire . '; sha256 manifest.json: ' . hash('sha256', $text));
            return 0;
        }

        // ---- ieșirea ---------------------------------------------------------------------------------------------------

        /** Rădăcinile web posibile: rădăcina WordPress și fiecare dosar de deasupra ei cu nume de docroot. @return list<string> */
        private static function docrooturi(): array
        {
            $rad = realpath(ABSPATH);
            $rez = array();
            if ($rad === false) {
                return $rez;
            }
            $rez[] = rtrim($rad, '/');
            $d = $rad;
            while (($sus = dirname($d)) !== $d) {
                if (preg_match('/^(public_html|www|htdocs|httpdocs|html|wwwroot|web|public|site|domains)$/i', basename($d)) === 1) {
                    $rez[] = rtrim($d, '/');
                }
                $d = $sus;
            }
            if (!empty($_SERVER['DOCUMENT_ROOT']) && ($dr = realpath((string) $_SERVER['DOCUMENT_ROOT'])) !== false) {
                $rez[] = rtrim($dr, '/');
            }
            return array_values(array_unique($rez));
        }

        private function pregatesteIesirea(): void
        {
            $real = $this->dosarIesire();
            if (!is_dir($real)) {
                if (!@mkdir($real, 0700) || !@mkdir($real . '/sql', 0700)) {
                    throw new AndaxiExportWpNu('nu pot face ' . $real, 1);
                }
            } else {
                $continut = array_values(array_diff((array) scandir($real), array('.', '..')));
                if ($continut !== array() && !is_file($real . '/stare.json')) {
                    throw new AndaxiExportWpNu($real . ' nu e gol și nu e un export început (fără stare.json): alege alt dosar', 2);
                }
                if (!is_dir($real . '/sql') && !@mkdir($real . '/sql', 0700)) {
                    throw new AndaxiExportWpNu('nu pot face ' . $real . '/sql', 1);
                }
            }
            @chmod($real, 0700);
            $this->iesire = $real;
            $baza = hash('sha256', (string) $this->db->dbname . '|' . $this->prefix . '|' . rtrim((string) realpath(ABSPATH), '/'));
            if (is_file($real . '/stare.json')) {
                $s = json_decode((string) file_get_contents($real . '/stare.json'), true);
                if (!is_array($s) || ($s['format'] ?? null) !== self::FORMAT || ($s['baza'] ?? null) !== $baza) {
                    throw new AndaxiExportWpNu($real . '/stare.json e al altui export (altă bază, alt prefix sau alt WordPress): alege alt dosar', 2);
                }
                if (!empty($s['gata'])) {
                    throw new AndaxiExportWpNu($real . ' are deja un export terminat; pentru unul nou alege alt dosar (sau șterge-l pe acesta)', 2);
                }
                if ((int) ($s['piesa'] ?? 0) !== $this->piesa) {
                    throw new AndaxiExportWpNu('exportul început a avut piesa_kb=' . ((int) ($s['piesa'] ?? 0) / 1024) . '; reia-l cu aceeași valoare', 2);
                }
                $this->stare = $s;
                $this->stare['reluari'] = (int) ($s['reluari'] ?? 0) + 1;
                self::scrie('INFO  reiau exportul început la ' . ($s['inceput'] ?? '?') . ' (reluarea ' . $this->stare['reluari'] . ')');
            } else {
                $this->stare = array('format' => self::FORMAT, 'baza' => $baza, 'inceput' => gmdate('c'), 'piesa' => $this->piesa, 'reluari' => 0,
                    'tabele' => array(), 'fisiere' => null);
            }
            $this->salveazaStarea();
        }

        /**
         * `doar_mailpoet`: numai `mailpoet-export.json`, în `iesire=` (în afara docroot-ului, 0700, fișierul 0600). Fără tabele, fără
         * lista fișierelor, fără adrese, fără stare și manifest: exportul MailPoet e tot ce-i trebuie importului de la un WordPress de pe
         * același cont (baza o citește direct). Codurile: 0 scris, 1 nescris (MailPoet oprit sau lipsă), 2 folosire greșită.
         */
        private function doarMailPoet(): int
        {
            foreach (array('mentenanta', 'piesa_kb', 'fara_fisiere') as $k) {
                if (isset($this->o[$k])) {
                    throw new AndaxiExportWpNu('doar_mailpoet se dă doar cu iesire= (fără ' . $k . ')', 2);
                }
            }
            if (!isset($this->o['iesire'])) {
                throw new AndaxiExportWpNu('lipsește iesire=<dosar> (de exemplu iesire=$HOME/export-mailpoet, în afara docroot-ului)', 2);
            }
            $this->prefix = (string) $this->db->prefix;
            if (preg_match('/^[A-Za-z0-9_]{1,40}$/', $this->prefix) !== 1) {
                throw new AndaxiExportWpNu('prefixul tabelelor are alte caractere decât litere, cifre și „_”', 2);
            }
            $real = $this->dosarIesire();
            if (is_dir($real)) {
                $continut = array_values(array_diff((array) scandir($real), array('.', '..', 'mailpoet-export.json')));
                if ($continut !== array() || is_link($real . '/mailpoet-export.json')) {
                    throw new AndaxiExportWpNu($real . ' are și alte fișiere decât mailpoet-export.json: alege un dosar nou sau gol', 2);
                }
            } elseif (!@mkdir($real, 0700)) {
                throw new AndaxiExportWpNu('nu pot face ' . $real, 1);
            }
            @chmod($real, 0700);
            $this->iesire = $real;
            self::scrie('== Exportul MailPoet (doar mailpoet-export.json) în ' . $this->iesire);
            $mailpoet = $this->exportaMailPoet();
            if (!$mailpoet['scris']) {
                throw new AndaxiExportWpNu('mailpoet-export.json nu s-a scris: ' . $mailpoet['motiv'], 1);
            }
            $f = $this->iesire . '/mailpoet-export.json';
            self::scrie('OK    mailpoet-export.json: ' . $mailpoet['emailuri'] . ' emailuri randate' . ($mailpoet['lipsa'] > 0 ? ', ' . $mailpoet['lipsa']
                . ' pe care MailPoet nu le-a putut randa' : '') . '; nimic altceva scris');
            self::scrie('GATA: ' . $f . ' (0600); sha256: ' . hash_file('sha256', $f));
            return 0;
        }

        /** Dosarul `iesire=`, cu calea reală a părintelui, verificat: absolut, fără „..”, nu o legătură, în afara docroot-ului. */
        private function dosarIesire(): string
        {
            $d = rtrim((string) $this->o['iesire'], '/');
            if ($d === '' || $d[0] !== '/' || strpos($d, '/../') !== false || substr($d, -3) === '/..' || strpos($d, "\0") !== false) {
                throw new AndaxiExportWpNu('iesire= trebuie să fie o cale absolută, fără „..” (de exemplu iesire=$HOME/export-wp)', 2);
            }
            $parinte = realpath(dirname($d));
            if ($parinte === false || !is_dir($parinte)) {
                throw new AndaxiExportWpNu('dosarul de deasupra lui ' . $d . ' nu există', 2);
            }
            $real = rtrim($parinte, '/') . '/' . basename($d);
            foreach (self::docrooturi() as $r) {
                if ($real === $r || strpos($real . '/', $r . '/') === 0) {
                    throw new AndaxiExportWpNu('iesire=' . $d . ' e sub docroot-ul ' . $r . ': exportul (cu datele clienților) s-ar vedea pe web; alege un dosar în afara lui, de exemplu iesire=$HOME/export-wp', 2);
                }
            }
            umask(077);
            if (is_link($real)) {
                throw new AndaxiExportWpNu($real . ' e o legătură simbolică', 2);
            }
            return $real;
        }

        private function salveazaStarea(): void
        {
            $this->scrieFisier($this->iesire . '/stare.json', json_encode($this->stare, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }

        /** Scrie atomic (fișier temporar + rename), 0600. */
        private function scrieFisier(string $fisier, string $text): void
        {
            $tmp = $fisier . '.tmp';
            if (@file_put_contents($tmp, $text) !== strlen($text)) {
                @unlink($tmp);
                throw new AndaxiExportWpNu('nu pot scrie ' . $fisier . ' (spațiul?)', 1);
            }
            @chmod($tmp, 0600);
            if (!@rename($tmp, $fisier)) {
                throw new AndaxiExportWpNu('nu pot scrie ' . $fisier, 1);
            }
        }

        /** Punctele de oprire ale testelor (PLATFORMA_TEST_OPRESTE_DUPA=<punct>): exact ce lasă un proces omorât. */
        private static function testOpreste(string $punct): void
        {
            if ((string) getenv('PLATFORMA_TEST_OPRESTE_DUPA') === $punct) {
                fwrite(STDERR, 'PLATFORMA_TEST_OPRESTE_DUPA: oprit la „' . $punct . "”\n");
                exit(9);
            }
        }

        // ---- mentenanța --------------------------------------------------------------------------------------------------

        const SEMN_MENTENANTA = '// andaxi-export-wp: mentenanța exportului final';

        /**
         * `.maintenance` cu `$upgrading` în viitor: WordPress arată „Briefly unavailable for scheduled maintenance” (503) cât
         * `time() - $upgrading < 600`, deci 12 ore (o nouă pornire o prelungește). WP-CLI nu e oprit de ea.
         */
        private function pornesteMentenanta(): void
        {
            $f = ABSPATH . '.maintenance';
            if (file_exists($f) && strpos((string) @file_get_contents($f), self::SEMN_MENTENANTA) === false) {
                throw new AndaxiExportWpNu($f . ' există deja și nu e al exportului (o actualizare WordPress în curs?): aștepți să dispară', 1);
            }
            $text = '<?php ' . self::SEMN_MENTENANTA . "\n\$upgrading = " . (time() + 12 * 3600) . ";\n";
            if (@file_put_contents($f, $text) !== strlen($text)) {
                throw new AndaxiExportWpNu('nu pot scrie ' . $f, 1);
            }
            @chmod($f, 0644);
            self::scrie('OK    WordPress în mentenanță (' . $f . ', 12 ore; vizitatorii văd pagina de mentenanță, coșul și comenzile sunt oprite)');
        }

        private function opresteMentenanta(): void
        {
            $f = ABSPATH . '.maintenance';
            if (!file_exists($f)) {
                self::scrie('OK    WordPress nu e în mentenanță (nu există ' . $f . ')');
                return;
            }
            if (strpos((string) @file_get_contents($f), self::SEMN_MENTENANTA) === false) {
                throw new AndaxiExportWpNu($f . ' nu e al exportului (o actualizare WordPress?): nu-l șterg', 1);
            }
            if (!@unlink($f)) {
                throw new AndaxiExportWpNu('nu pot șterge ' . $f, 1);
            }
            self::scrie('OK    mentenanța oprită: WordPress răspunde din nou vizitatorilor');
        }

        // ---- baza ------------------------------------------------------------------------------------------------------

        private function incepeInstantaneul(): void
        {
            $this->db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            foreach (array('START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT', 'START TRANSACTION WITH CONSISTENT SNAPSHOT') as $sql) {
                $this->db->last_error = '';
                if ($this->db->query($sql) !== false && (string) $this->db->last_error === '') {
                    $this->instantaneu = true;
                    break;
                }
            }
            self::scrie($this->instantaneu ? 'OK    o singură imagine consecventă a bazei pentru toată rularea'
                : 'ATENȚIE serverul n-a dat o imagine consecventă: rândurile se citesc pe rând (cu WordPress în mentenanță nu contează)');
        }

        /** @return list<array<int, mixed>> */
        private function randuri(string $sql): array
        {
            $this->db->last_error = '';
            $r = $this->db->get_results($sql, ARRAY_N);
            if ((string) $this->db->last_error !== '') {
                throw new AndaxiExportWpNu('baza a refuzat o citire: ' . $this->db->last_error, 1);
            }
            return is_array($r) ? $r : array();
        }

        /** @return array<string, string> numele de bază => numele întreg, doar cele din TABELE care există */
        private function tabeleExistente(): array
        {
            $existente = array();
            foreach ($this->randuri('SHOW TABLES') as $r) {
                $existente[(string) $r[0]] = true;
            }
            $rez = array();
            foreach (self::TABELE as $t) {
                if (isset($existente[$this->prefix . $t])) {
                    $rez[$t] = $this->prefix . $t;
                }
            }
            if (!isset($rez['options'], $rez['posts'], $rez['postmeta'])) {
                throw new AndaxiExportWpNu('baza n-are tabelele WordPress ' . $this->prefix . 'options, posts, postmeta', 1);
            }
            return $rez;
        }

        private static function nume(string $t): string
        {
            return '`' . str_replace('`', '``', $t) . '`';
        }

        /** @param array<string, string> $tabele @return array<string, array{randuri: int, checksum: string}> */
        private function amprenteTabele(array $tabele): array
        {
            $rez = array();
            foreach ($tabele as $t => $nume) {
                $c = $this->randuri('CHECKSUM TABLE ' . self::nume($nume));
                $n = $this->randuri('SELECT COUNT(*) FROM ' . self::nume($nume));
                $rez[$t] = array('randuri' => (int) $n[0][0], 'checksum' => (string) ($c[0][1] ?? ''));
            }
            return $rez;
        }

        /** @return list<array{nume: string, tip: string, numeric: bool, nul: bool}> */
        private function coloane(string $nume): array
        {
            $rez = array();
            foreach ($this->randuri('SHOW COLUMNS FROM ' . self::nume($nume)) as $r) {
                $tip = strtolower((string) $r[1]);
                $rez[] = array('nume' => (string) $r[0], 'tip' => $tip, 'numeric' => preg_match('/^(tinyint|smallint|mediumint|int|integer|bigint|decimal|numeric|float|double|real)\b/', $tip) === 1,
                    'nul' => strtoupper((string) $r[2]) === 'YES');
            }
            return $rez;
        }

        /** Cheia ordinii: coloanele cheii primare, altfel ale primei chei unice. @return list<string> */
        private function cheie(string $nume): array
        {
            $chei = array();
            foreach ($this->randuri('SHOW KEYS FROM ' . self::nume($nume)) as $r) {
                if ((int) $r[1] === 0) {
                    $chei[(string) $r[2]][(int) $r[3]] = (string) $r[4];
                }
            }
            if (isset($chei['PRIMARY'])) {
                ksort($chei['PRIMARY']);
                return array_values($chei['PRIMARY']);
            }
            foreach ($chei as $k) {
                ksort($k);
                return array_values($k);
            }
            return array();
        }

        /** O valoare în forma exportului: NULL, un număr (coloanele numerice) sau X'…'. */
        private static function valoare($v, bool $numeric): string
        {
            if ($v === null) {
                return 'NULL';
            }
            $v = (string) $v;
            if ($numeric && preg_match('/^-?[0-9]+(\.[0-9]+)?([eE][-+]?[0-9]+)?$/', $v) === 1) {
                return $v;
            }
            return "X'" . strtoupper(bin2hex($v)) . "'";
        }

        private function exportaTabel(string $t): void
        {
            $nume = $this->prefix . $t;
            $st = isset($this->stare['tabele'][$t]) ? $this->stare['tabele'][$t] : null;
            if (is_array($st) && !empty($st['gata'])) {
                return;
            }
            $coloane = $this->coloane($nume);
            $cheie = $this->cheie($nume);
            if (!is_array($st)) {
                $creare = $this->randuri('SHOW CREATE TABLE ' . self::nume($nume));
                $ddl = (string) ($creare[0][1] ?? '');
                if (stripos($ddl, 'CREATE TABLE') !== 0) {
                    throw new AndaxiExportWpNu($nume . ' nu e un tabel obișnuit (SHOW CREATE TABLE)', 1);
                }
                $piesa0 = $this->scriePiesa($t, 0, '-- ' . self::FORMAT . "\n" . $ddl . ";\n");
                $st = array('piese' => array($piesa0), 'ultima' => null, 'randuri' => 0, 'coloane' => array_map(function ($c) {
                    return $c['nume'];
                }, $coloane), 'cheie' => $cheie, 'gata' => false);
                $this->stare['tabele'][$t] = $st;
                $this->salveazaStarea();
            }
            // Bucățile neterminate ale unei rulări oprite (după ultima scrisă în stare) se șterg: se refac de la cheia ei.
            $n = count($st['piese']);
            foreach ((array) glob($this->iesire . '/sql/' . $t . '.*.sql.gz*') as $f) {
                if (preg_match('/\.([0-9]{4})\.sql\.gz(\.tmp)?$/', (string) $f, $m) === 1 && ((int) $m[1] >= $n || isset($m[2]))) {
                    @unlink((string) $f);
                }
            }
            if ($st['coloane'] !== array_map(function ($c) {
                return $c['nume'];
            }, $coloane)) {
                throw new AndaxiExportWpNu('coloanele lui ' . $nume . ' s-au schimbat de la începutul exportului: începi într-un dosar nou', 1);
            }
            $numeric = array();
            $golite = array_key_exists($t, self::COLOANE_GOLITE) ? self::COLOANE_GOLITE[$t] : array();
            foreach ($coloane as $i => $c) {
                $numeric[$i] = $c['numeric'];
            }
            $conditii = array();
            if (array_key_exists($t, self::RANDURI)) {
                $conditii[] = self::RANDURI[$t];
            }
            $filtruOptiuni = $t === 'options' ? $this->optiuniPermise() : null;
            $filtruMeta = $t === 'usermeta' ? $this->metaPermise() : null;
            if ($filtruOptiuni !== null) {
                $conditii[] = 'option_name IN (' . implode(',', array_map(function ($x) {
                    return "X'" . bin2hex($x) . "'";
                }, $filtruOptiuni)) . ')';
            }
            if ($filtruMeta !== null) {
                $conditii[] = 'meta_key IN (' . implode(',', array_map(function ($x) {
                    return "X'" . bin2hex($x) . "'";
                }, $filtruMeta)) . ')';
            }
            $lista = implode(', ', array_map(function ($c) {
                return self::nume($c['nume']);
            }, $coloane));
            $pozCheie = array();
            foreach ($cheie as $k) {
                foreach ($coloane as $i => $c) {
                    if ($c['nume'] === $k) {
                        $pozCheie[] = $i;
                    }
                }
            }
            $ordine = $cheie !== array() ? implode(', ', array_map(function ($k) {
                return self::nume($k);
            }, $cheie)) : '1';
            $pagina = 500;
            $linii = array();
            $octeti = 0;
            $randuriPiesa = 0;
            $hashPiesa = hash_init('sha256');
            $offset = (int) $st['randuri'];
            $nedesfacute = self::$nedesfacute;
            while (true) {
                $unde = $conditii;
                if ($cheie !== array() && $st['ultima'] !== null) {
                    $valori = array();
                    foreach ($st['ultima'] as $i => $v) {
                        $valori[] = self::valoare($v, $numeric[$pozCheie[$i]]);
                    }
                    $unde[] = '(' . $ordine . ') > (' . implode(', ', $valori) . ')';
                }
                $sql = 'SELECT ' . $lista . ' FROM ' . self::nume($nume) . ($unde !== array() ? ' WHERE ' . implode(' AND ', $unde) : '') . ' ORDER BY ' . $ordine
                    . ' LIMIT ' . $pagina . ($cheie === array() ? ' OFFSET ' . $offset : '');
                $rs = $this->randuri($sql);
                if (method_exists($this->db, 'flush')) {
                    $this->db->flush();
                }
                foreach ($rs as $r) {
                    $vals = array();
                    foreach ($coloane as $i => $c) {
                        $v = $r[$i];
                        if (in_array($c['nume'], $golite, true)) {
                            $v = $c['nul'] ? null : '';
                        } elseif ($t === 'mailpoet_settings' && $c['nume'] === 'value') {
                            $v = $this->setareMailPoet((string) $r[array_search('name', $st['coloane'], true)], $v);
                        } elseif (($t === 'options' && $c['nume'] === 'option_value')) {
                            $v = $v === null ? null : self::faraSecrete((string) $v);
                        }
                        $vals[] = self::valoare($v, $numeric[$i]);
                    }
                    if ($t === 'mailpoet_settings' && $vals[array_search('value', $st['coloane'], true)] === 'NULL'
                        && !$this->setareMailPoetPermisa((string) $r[array_search('name', $st['coloane'], true)])) {
                        $st['ultima'] = $this->cheieRand($r, $pozCheie);
                        continue;
                    }
                    $linie = '(' . implode(',', $vals) . ')';
                    hash_update($hashPiesa, $linie . "\n");
                    $linii[] = $linie;
                    $octeti += strlen($linie) + strlen($lista) + 40;
                    $randuriPiesa++;
                    $st['randuri']++;
                    $offset++;
                    $st['ultima'] = $this->cheieRand($r, $pozCheie);
                    if ($octeti >= $this->piesa) {
                        $st['nedesfacute'] = (int) ($st['nedesfacute'] ?? 0) + self::$nedesfacute - $nedesfacute;
                        $nedesfacute = self::$nedesfacute;
                        $st = $this->inchidePiesa($t, $st, $linii, $randuriPiesa, $hashPiesa, $lista);
                        $linii = array();
                        $octeti = 0;
                        $randuriPiesa = 0;
                        $hashPiesa = hash_init('sha256');
                    }
                }
                if (count($rs) < $pagina) {
                    break;
                }
            }
            $st['nedesfacute'] = (int) ($st['nedesfacute'] ?? 0) + self::$nedesfacute - $nedesfacute;
            if ($randuriPiesa > 0) {
                $st = $this->inchidePiesa($t, $st, $linii, $randuriPiesa, $hashPiesa, $lista);
            }
            $st['gata'] = true;
            $this->stare['tabele'][$t] = $st;
            $this->salveazaStarea();
            self::scrie('OK    ' . $nume . ': ' . $st['randuri'] . ' rânduri, ' . (count($st['piese']) - 1) . ' bucăți');
        }

        /** @param array<int, mixed> $r @param list<int> $poz @return list<mixed>|null */
        private function cheieRand(array $r, array $poz)
        {
            if ($poz === array()) {
                return null;
            }
            $rez = array();
            foreach ($poz as $p) {
                $rez[] = $r[$p];
            }
            return $rez;
        }

        /**
         * O bucată: rândurile ei, fiecare ca INSERT separat (`INSERT INTO `t` (coloanele) VALUES (…);`), într-un .sql.gz. Hash-ul
         * conținutului (sha256 peste rândurile `(…)`) îl recalculează restaurarea din oglindă.
         *
         * @param array<string, mixed> $st @param list<string> $linii @return array<string, mixed>
         */
        private function inchidePiesa(string $t, array $st, array $linii, int $randuri, $hash, string $lista): array
        {
            $antet = 'INSERT INTO ' . self::nume($this->prefix . $t) . ' (' . $lista . ') VALUES ';
            $text = '';
            foreach ($linii as $linie) {
                $text .= $antet . $linie . ";\n";
            }
            $nr = count($st['piese']);
            $p = $this->scriePiesa($t, $nr, $text, $randuri, hash_final($hash));
            $st['piese'][] = $p;
            $this->stare['tabele'][$t] = $st;
            $this->salveazaStarea();
            self::testOpreste('piesa:' . $t . ':' . $nr);
            return $st;
        }

        /** @return array{fisier: string, sha256: string, octeti: int, randuri: int, continut: string} */
        private function scriePiesa(string $t, int $nr, string $text, int $randuri = 0, string $continut = ''): array
        {
            $rel = 'sql/' . $t . '.' . sprintf('%04d', $nr) . '.sql.gz';
            $f = $this->iesire . '/' . $rel;
            $gz = gzencode($text, 6);
            if ($gz === false) {
                throw new AndaxiExportWpNu('nu pot comprima ' . $rel, 1);
            }
            if ((string) getenv('PLATFORMA_TEST_OPRESTE_DUPA') === 'jumatate:' . $t . ':' . $nr) {
                file_put_contents($f, substr($gz, 0, (int) (strlen($gz) / 2)));
                fwrite(STDERR, 'PLATFORMA_TEST_OPRESTE_DUPA: oprit în mijlocul bucății ' . $rel . "\n");
                exit(9);
            }
            $this->scrieFisier($f, $gz);
            return array('fisier' => $rel, 'sha256' => hash('sha256', $gz), 'octeti' => strlen($gz), 'randuri' => $randuri, 'continut' => $continut);
        }

        /** @return list<string> */
        private function optiuniPermise(): array
        {
            $rez = self::OPTIUNI;
            $tema = $this->randuri("SELECT option_value FROM " . self::nume($this->prefix . 'options') . " WHERE option_name = 'stylesheet' LIMIT 1");
            if (isset($tema[0][0]) && preg_match('/^[A-Za-z0-9_.-]{1,100}$/', (string) $tema[0][0]) === 1) {
                $rez[] = 'theme_mods_' . (string) $tema[0][0];
            }
            return $rez;
        }

        /** @return list<string> */
        private function metaPermise(): array
        {
            $rez = array();
            foreach (self::META_CONTURI as $k) {
                $rez[] = str_replace('{p}', $this->prefix, $k);
            }
            foreach (array('billing', 'shipping') as $tip) {
                foreach (self::META_ADRESE as $c) {
                    $rez[] = $tip . '_' . $c;
                }
            }
            return $rez;
        }

        /** O valoare desfăcută (serializată de WordPress, fără obiecte), sau null dacă nu e serializată. */
        private static function desface(string $v)
        {
            $t = trim($v);
            if ($t === 'b:0;') {
                return array(false);
            }
            if ($t !== '' && preg_match('/^(a|s|i|d|b|N):/', $t) === 1) {
                $r = @unserialize($t, array('allowed_classes' => false));
                if ($r !== false) {
                    return array($r);
                }
            }
            return null;
        }

        /**
         * Fără cheile secrete, la orice adâncime; un șir din valoare care e el însuși serializat sau JSON se curăță la fel (o valoare
         * serializată de două ori, un JSON pus într-un câmp).
         *
         * @param mixed $v @return mixed
         */
        private static function curataSecrete($v, bool &$schimbat)
        {
            if (is_string($v)) {
                $n = self::faraSecrete($v);
                if ($n !== $v) {
                    $schimbat = true;
                }
                return $n;
            }
            if (!is_array($v)) {
                return $v;
            }
            $rez = array();
            foreach ($v as $k => $x) {
                if (is_string($k) && preg_match(self::CHEI_SECRETE, $k) === 1) {
                    $schimbat = true;
                    continue;
                }
                $rez[$k] = self::curataSecrete($x, $schimbat);
            }
            return $rez;
        }

        /** @param mixed $v */
        private static function areObiecte($v): bool
        {
            if (is_object($v)) {
                return true;
            }
            if (is_array($v)) {
                foreach ($v as $x) {
                    if (self::areObiecte($x)) {
                        return true;
                    }
                }
            }
            return false;
        }

        /** Câte valori permise au ieșit goale fiindcă nu s-au putut desface (spuse în manifest, la probleme). @var int */
        public static $nedesfacute = 0;

        /**
         * O opțiune permisă, fără cheile secrete dinăuntru (serializată sau JSON); octet cu octet aceeași când n-are niciuna. Ce nu se
         * poate desface iese GOL, nu așa cum e (cheile secrete nu se pot căuta în ea): o valoare serializată stricată (lungimi greșite
         * după o înlocuire în bază) sau cu obiecte, un text JSON stricat în care apare o cheie secretă.
         */
        public static function faraSecrete(string $v): string
        {
            $t = trim($v);
            if (preg_match(self::SERIALIZAT, $t) === 1) {
                $r = @unserialize($t, array('allowed_classes' => false));
                if ($r === false || self::areObiecte($r)) {
                    self::$nedesfacute++;
                    return '';
                }
                $schimbat = false;
                $c = self::curataSecrete($r, $schimbat);
                return $schimbat ? serialize($c) : $v;
            }
            if ($t !== '' && ($t[0] === '{' || $t[0] === '[')) {
                $j = json_decode($t, true);
                if (is_array($j)) {
                    $schimbat = false;
                    $c = self::curataSecrete($j, $schimbat);
                    return $schimbat ? (string) json_encode($c, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $v;
                }
                if (preg_match_all('/"((?:[^"\\\\]|\\\\.){1,200})"\\s*:/', $t, $m) > 0) {
                    foreach ($m[1] as $k) {
                        if (preg_match(self::CHEI_SECRETE, $k) === 1) {
                            self::$nedesfacute++;
                            return '';
                        }
                    }
                }
            }
            return $v;
        }

        private function setareMailPoetPermisa(string $nume): bool
        {
            foreach (self::SETARI_MAILPOET as $d) {
                if ($d === $nume || strpos($d, $nume . '.') === 0) {
                    return true;
                }
            }
            return false;
        }

        /**
         * Valoarea unui rând `mailpoet_settings` cu doar ramurile permise (SETARI_MAILPOET), fără cheile secrete; null dacă rândul nu
         * e permis deloc (atunci nu se exportă).
         *
         * @param mixed $v
         * @return string|null
         */
        private function setareMailPoet(string $nume, $v)
        {
            if (!$this->setareMailPoetPermisa($nume) || $v === null) {
                return null;
            }
            if (in_array($nume, self::SETARI_MAILPOET, true)) {
                return self::faraSecrete((string) $v);
            }
            $d = self::desface((string) $v);
            if ($d === null || !is_array($d[0])) {
                return null;
            }
            $pastrat = array();
            foreach (self::SETARI_MAILPOET as $drum) {
                if (strpos($drum, $nume . '.') !== 0) {
                    continue;
                }
                $parti = explode('.', substr($drum, strlen($nume) + 1));
                $sursa = $d[0];
                $ok = true;
                foreach ($parti as $p) {
                    if (!is_array($sursa) || !array_key_exists($p, $sursa)) {
                        $ok = false;
                        break;
                    }
                    $sursa = $sursa[$p];
                }
                if (!$ok) {
                    continue;
                }
                $tinta = &$pastrat;
                foreach ($parti as $p) {
                    if (!isset($tinta[$p]) || !is_array($tinta[$p])) {
                        $tinta[$p] = array();
                    }
                    $tinta = &$tinta[$p];
                }
                $tinta = $sursa;
                unset($tinta);
            }
            $schimbat = false;
            return serialize(self::curataSecrete($pastrat, $schimbat));
        }

        // ---- MailPoet --------------------------------------------------------------------------------------------------

        /**
         * `mailpoet-export.json` (docs/DEPLOY.md, „Newsletter-ul MailPoet la import”): randarea (cu codurile pe loc) a fiecărui email
         * standard și al automatizărilor, cu randatorul MailPoet al acestei instalări, identificatorul de partajare al campaniilor
         * partajabile și emailul de confirmare făcut în editor. Fiecare cheie e opțională: ce MailPoet nu poate randa aici lipsește,
         * iar planul importului spune NU unde îi trebuie.
         *
         * @return array{scris: bool, motiv: string, emailuri: int, lipsa: int}
         */
        private function exportaMailPoet(): array
        {
            $f = $this->iesire . '/mailpoet-export.json';
            if (!isset($this->tabeleExistente()['mailpoet_newsletters'])) {
                return array('scris' => false, 'motiv' => 'fără MailPoet', 'emailuri' => 0, 'lipsa' => 0);
            }
            if (!class_exists('MailPoet\DI\ContainerWrapper')) {
                return array('scris' => false, 'motiv' => 'MailPoet nu e pornit (tabelele există, codul lui nu e încărcat)', 'emailuri' => 0, 'lipsa' => 0);
            }
            $c = \MailPoet\DI\ContainerWrapper::getInstance();
            $repo = $c->get('MailPoet\Newsletter\NewslettersRepository');
            $randator = $c->get('MailPoet\Newsletter\Renderer\Renderer');
            $export = array('format' => 'andaxi-mailpoet-export/1', 'newslettere' => array());
            $lipsa = 0;
            $iduri = $this->randuri('SELECT id FROM ' . self::nume($this->prefix . 'mailpoet_newsletters')
                . " WHERE type IN ('standard', 'automation', 'automation_transactional') ORDER BY id");
            foreach ($iduri as $r) {
                $id = (int) $r[0];
                try {
                    $nl = $repo->findOneById($id);
                    if ($nl === null) {
                        $lipsa++;
                        continue;
                    }
                    $randat = $randator->render($nl);
                    if (!is_array($randat) || !is_string($randat['html'] ?? null)) {
                        $lipsa++;
                        continue;
                    }
                    $x = array('html' => $randat['html'], 'text' => is_string($randat['text'] ?? null) ? $randat['text'] : '');
                    $partajare = $this->partajare($c, $nl);
                    if ($partajare !== null) {
                        $x['partajare'] = $partajare;
                    }
                    $export['newslettere'][(string) $id] = $x;
                } catch (\Throwable $e) {
                    $lipsa++;
                }
            }
            $confirmare = $this->confirmareMailPoet($c);
            if ($confirmare !== null) {
                $export['confirmare'] = $confirmare;
            }
            $text = json_encode($export, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (!is_string($text) || strlen($text) > 64 * 1048576) {
                return array('scris' => false, 'motiv' => 'exportul MailPoet nu se poate scrie (peste 64 MB sau text invalid)', 'emailuri' => 0, 'lipsa' => $lipsa);
            }
            $this->scrieFisier($f, $text . "\n");
            return array('scris' => true, 'motiv' => '', 'emailuri' => count($export['newslettere']), 'lipsa' => $lipsa);
        }

        /** Identificatorul adresei publice a unei campanii partajabile (`<hash>-<slug>`), cum îl face MailPoet; altfel null. */
        private function partajare($c, $nl)
        {
            try {
                if (!class_exists('MailPoet\Newsletter\ShareVisibility') || !class_exists('MailPoet\Newsletter\Url')) {
                    return null;
                }
                $vizibilitate = $c->get('MailPoet\Newsletter\ShareVisibility');
                if (!$vizibilitate->canShare($nl)) {
                    return null;
                }
                $id = $c->get('MailPoet\Newsletter\Url')->getPublicShareIdentifier($nl);
                return is_string($id) && $id !== '' ? $id : null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        /** Emailul de confirmare făcut în editorul MailPoet, randat (subiectul, html, text); null în modul simplu sau fără randator. */
        private function confirmareMailPoet($c)
        {
            try {
                $setari = $c->get('MailPoet\Settings\SettingsController');
                if (!(bool) $setari->get('signup_confirmation.use_mailpoet_editor', false)) {
                    return null;
                }
                $id = (int) $setari->get('signup_confirmation.transactional_email_id', 0);
                $nl = $id > 0 ? $c->get('MailPoet\Newsletter\NewslettersRepository')->findOneById($id) : null;
                if ($nl === null) {
                    return null;
                }
                $r = $c->get('MailPoet\Newsletter\Renderer\Renderer')->render($nl);
                if (!is_array($r) || !is_string($r['html'] ?? null)) {
                    return null;
                }
                $subiect = method_exists($nl, 'getSubject') ? (string) $nl->getSubject() : '';
                return array('subiect' => $subiect, 'html' => $r['html'], 'text' => is_string($r['text'] ?? null) ? $r['text'] : '');
            } catch (\Throwable $e) {
                return null;
            }
        }

        // ---- adresele ----------------------------------------------------------------------------------------------------

        /** @return array{numar: int, motiv: string} */
        private function exportaAdrese(): array
        {
            if (!function_exists('get_permalink') || !function_exists('home_url')) {
                return array('numar' => 0, 'motiv' => 'fără funcțiile WordPress');
            }
            $baza = rtrim((string) home_url('/'), '/');
            $cale = function ($url) use ($baza) {
                if (!is_string($url) || $url === '' || strpos($url, $baza) !== 0) {
                    return null;
                }
                $c = substr($url, strlen($baza));
                return $c === '' ? '/' : ($c[0] === '/' ? $c : null);
            };
            $adrese = array();
            $vazute = array();
            $adauga = function ($fel, $c, array $extra = array()) use (&$adrese, &$vazute) {
                if ($c === null || isset($vazute[$fel . ' ' . $c])) {
                    return;
                }
                $vazute[$fel . ' ' . $c] = true;
                $adrese[] = array('fel' => $fel, 'cale' => $c) + $extra;
            };
            $prima = 0;
            $o = $this->randuri('SELECT option_name, option_value FROM ' . self::nume($this->prefix . 'options') . " WHERE option_name IN ('show_on_front', 'page_on_front')");
            $opt = array();
            foreach ($o as $r) {
                $opt[(string) $r[0]] = (string) $r[1];
            }
            if (($opt['show_on_front'] ?? '') === 'page') {
                $prima = (int) ($opt['page_on_front'] ?? 0);
            }
            $adauga('pagina', '/', $prima > 0 ? array('tip' => 'page', 'wp_id' => $prima) : array('tip' => 'prima'));
            $postari = $this->randuri('SELECT ID, post_type FROM ' . self::nume($this->prefix . 'posts')
                . " WHERE post_status = 'publish' AND post_password = '' AND post_type IN ('page', 'post', 'product', 'project') ORDER BY post_type, ID");
            foreach ($postari as $r) {
                $id = (int) $r[0];
                $tip = (string) $r[1];
                if ($id === $prima) {
                    continue;
                }
                $c = $cale(get_permalink($id));
                $adauga($tip === 'page' ? 'pagina' : 'postare', $c, array('tip' => $tip, 'wp_id' => $id));
                if ($tip === 'page' && $c !== null) {
                    $adauga('embed', rtrim($c, '/') . '/embed/', array('tip' => $tip, 'wp_id' => $id));
                }
            }
            if (function_exists('get_term_link')) {
                $termeni = $this->randuri('SELECT t.term_id, tt.taxonomy FROM ' . self::nume($this->prefix . 'terms') . ' t JOIN '
                    . self::nume($this->prefix . 'term_taxonomy') . " tt ON tt.term_id = t.term_id WHERE tt.count > 0 AND tt.taxonomy IN ('category', 'post_tag', "
                    . "'product_cat', 'product_tag', 'project_category', 'project_tag') ORDER BY tt.taxonomy, t.term_id");
                foreach ($termeni as $r) {
                    $l = get_term_link((int) $r[0], (string) $r[1]);
                    $adauga('arhiva', is_string($l) ? $cale($l) : null, array('tip' => (string) $r[1], 'wp_id' => (int) $r[0]));
                }
            }
            if (function_exists('wc_get_page_id')) {
                foreach (array('shop', 'cart', 'checkout', 'myaccount') as $p) {
                    $id = (int) wc_get_page_id($p);
                    if ($id > 0) {
                        $adauga($p === 'shop' ? 'arhiva' : 'pagina', $cale(get_permalink($id)), array('tip' => 'woocommerce:' . $p, 'wp_id' => $id));
                    }
                }
            }
            $adauga('cautare', '/?s={aleator}');
            $adauga('404', '/{aleator}-inexistent/');
            foreach (array('/robots.txt', '/sitemap.xml', '/sitemap.rss', '/feed/', '/comments/feed/') as $r) {
                $adauga('raspuns', $r);
            }
            $text = json_encode(array('format' => 'andaxi-adrese/1', 'url' => $baza, 'adrese' => $adrese), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            $this->scrieFisier($this->iesire . '/adrese.json', $text);
            return array('numar' => count($adrese), 'motiv' => '');
        }

        // ---- fișierele ---------------------------------------------------------------------------------------------------

        /** De ce nu intră în listă (null = intră). */
        private static function exclus(string $rel, bool $dosar): ?string
        {
            $l = strtolower($rel);
            if ($dosar) {
                foreach (self::EXCLUSE_DOSARE as $d) {
                    if ($l === $d) {
                        return 'dosar de copii de siguranță, jurnale sau cache';
                    }
                }
                if (basename($l) === '.git' || basename($l) === '.svn') {
                    return 'dosar de versiuni (.git)';
                }
                return null;
            }
            $b = basename($l);
            if (preg_match('/^wp-config(?!-sample\.php$).*$/', $b) === 1 || $b === '.maintenance' || $b === '.env' || strpos($b, '.env.') === 0
                || $b === '.htpasswd' || preg_match('/\.(pem|key|p12|pfx)$|^id_(rsa|dsa|ecdsa|ed25519)$/', $b) === 1) {
                return 'configurare cu secrete (wp-config.php, .env, .htpasswd, chei private)';
            }
            if (preg_match('/\.(sql|sql\.gz|sql\.zip|sql\.bz2|log|wpress|bak|old|swp)$|\.log\.[0-9]+$|^error_log$|^debug\.log$/', $b) === 1) {
                return 'copie a bazei, jurnal sau fișier de rezervă';
            }
            if (preg_match('/\.(zip|tar|tgz|gz|bz2|7z|rar)$/', $b) === 1 && strpos($l, 'wp-content/uploads/') !== 0) {
                return 'arhivă în afara uploads/';
            }
            if (strpbrk($rel, "\t\n\r\\") !== false) {
                return 'nume cu caractere de control';
            }
            return null;
        }

        /** @return array{numar: int, octeti: int, excluse: array<string, int>, legaturi: int} */
        private function listaFisiere(): array
        {
            $rad = rtrim((string) realpath(ABSPATH), '/');
            if (defined('WP_CONTENT_DIR')) {
                $cont = realpath(WP_CONTENT_DIR);
                if ($cont !== false && strpos($cont . '/', $rad . '/') !== 0) {
                    throw new AndaxiExportWpNu('WP_CONTENT_DIR (' . WP_CONTENT_DIR . ') e în afara rădăcinii WordPress: exportul fișierelor nu-l acoperă', 1);
                }
            }
            $st = is_array($this->stare['fisiere']) ? $this->stare['fisiere'] : array('ultima' => null, 'numar' => 0, 'octeti' => 0, 'excluse' => array(), 'legaturi' => 0, 'gata' => false);
            if (!empty($st['gata'])) {
                return $st;
            }
            $tsv = $this->iesire . '/fisiere.tsv';
            $lst = $this->iesire . '/fisiere.lista';
            if ($st['ultima'] === null) {
                @unlink($tsv);
                @unlink($lst);
                $st['numar'] = 0;
                $st['octeti'] = 0;
            } else {
                // Rândurile scrise după ultima stare salvată (o rulare oprită) se taie.
                foreach (array('tsv' => $tsv, 'lst' => $lst) as $k => $f) {
                    $lungime = (int) ($st['lungime_' . $k] ?? 0);
                    $h = @fopen($f, 'r+');
                    if ($h !== false) {
                        ftruncate($h, $lungime);
                        fclose($h);
                    }
                }
            }
            $ht = fopen($tsv, 'ab');
            $hl = fopen($lst, 'ab');
            @chmod($tsv, 0600);
            @chmod($lst, 0600);
            $de = 0;
            $parcurge = function ($dosar, $rel) use (&$parcurge, &$st, $ht, $hl, $rad, &$de, $tsv, $lst) {
                $nume = @scandir($dosar);
                if ($nume === false) {
                    $st['excluse']['dosar necitibil'] = ($st['excluse']['dosar necitibil'] ?? 0) + 1;
                    return;
                }
                sort($nume, SORT_STRING);
                foreach ($nume as $n) {
                    if ($n === '.' || $n === '..') {
                        continue;
                    }
                    $r = $rel === '' ? $n : $rel . '/' . $n;
                    $cale = $dosar . '/' . $n;
                    // Ordinea parcurgerii = ordinea căilor comparate pe componente (separatorul „/” mai mic decât orice caracter).
                    if ($st['ultima'] !== null && strpos((string) $st['ultima'], $r . '/') !== 0
                        && strcmp(str_replace('/', "\0", $r), str_replace('/', "\0", (string) $st['ultima'])) <= 0) {
                        continue;
                    }
                    if (is_link($cale)) {
                        $st['legaturi']++;
                        continue;
                    }
                    if (is_dir($cale)) {
                        if (($m = self::exclus($r, true)) !== null) {
                            $st['excluse'][$m] = ($st['excluse'][$m] ?? 0) + 1;
                            continue;
                        }
                        $parcurge($cale, $r);
                        continue;
                    }
                    if (!is_file($cale)) {
                        continue;
                    }
                    if (($m = self::exclus($r, false)) !== null) {
                        $st['excluse'][$m] = ($st['excluse'][$m] ?? 0) + 1;
                        continue;
                    }
                    $sha = @hash_file('sha256', $cale);
                    $marime = @filesize($cale);
                    if ($sha === false || $marime === false) {
                        $st['excluse']['fișier necitibil'] = ($st['excluse']['fișier necitibil'] ?? 0) + 1;
                        continue;
                    }
                    fwrite($ht, $r . "\t" . $marime . "\t" . $sha . "\n");
                    fwrite($hl, $r . "\n");
                    $st['numar']++;
                    $st['octeti'] += (int) $marime;
                    $st['ultima'] = $r;
                    if (++$de % 2000 === 0) {
                        fflush($ht);
                        fflush($hl);
                        clearstatcache();
                        $st['lungime_tsv'] = (int) filesize($tsv);
                        $st['lungime_lst'] = (int) filesize($lst);
                        $this->stare['fisiere'] = $st;
                        $this->salveazaStarea();
                        self::testOpreste('fisiere:' . $st['numar']);
                    }
                }
            };
            $parcurge($rad, '');
            fclose($ht);
            fclose($hl);
            clearstatcache();
            $st['lungime_tsv'] = (int) filesize($tsv);
            $st['lungime_lst'] = (int) filesize($lst);
            $st['gata'] = true;
            $this->stare['fisiere'] = $st;
            $this->salveazaStarea();
            self::scrie('OK    fișierele: ' . $st['numar'] . ' (' . round($st['octeti'] / 1048576, 1) . ' MB) în fisiere.tsv; '
                . array_sum($st['excluse']) . ' lăsate deoparte, ' . $st['legaturi'] . ' legături simbolice sărite');
            return $st;
        }

        // ---- manifestul --------------------------------------------------------------------------------------------------

        /**
         * @param array<string, string> $tabele
         * @return array<string, mixed>
         */
        private function manifest(array $tabele, array $inceput, array $sfarsit, array $mailpoet, array $adrese, array $fisiere): array
        {
            $probleme = array();
            $t = array();
            $randuri = 0;
            $piese = 0;
            $nedesfacute = 0;
            $primul = (array) $this->stare['amprente_inceput'];
            foreach ($tabele as $b => $nume) {
                $st = $this->stare['tabele'][$b];
                $randuri += (int) $st['randuri'];
                $piese += count($st['piese']);
                $nedesfacute += (int) ($st['nedesfacute'] ?? 0);
                $filtrat = $b === 'options' || $b === 'usermeta' || $b === 'mailpoet_settings' || array_key_exists($b, self::RANDURI)
                    || array_key_exists($b, self::COLOANE_GOLITE);
                $schimbat = ($primul[$b]['checksum'] ?? null) !== $sfarsit[$b]['checksum'] || ($primul[$b]['randuri'] ?? null) !== $sfarsit[$b]['randuri'];
                if ($schimbat && !in_array($b, array('options', 'usermeta', 'actionscheduler_actions', 'mailpoet_settings'), true)) {
                    $probleme[] = $nume . ' s-a schimbat în timpul exportului' . ((int) $this->stare['reluari'] > 0 ? ' (exportul a fost reluat)' : '')
                        . ': pentru exportul final, WordPress în mentenanță (mentenanta=porneste)';
                }
                $t[$b] = array('nume' => $nume, 'randuri' => (int) $st['randuri'], 'filtrat' => $filtrat, 'coloane' => $st['coloane'], 'cheie' => $st['cheie'],
                    'checksum_inceput' => (string) ($primul[$b]['checksum'] ?? ''), 'checksum_sfarsit' => $sfarsit[$b]['checksum'],
                    'randuri_tabel_inceput' => (int) ($primul[$b]['randuri'] ?? 0), 'randuri_tabel_sfarsit' => $sfarsit[$b]['randuri'], 'schimbat' => $schimbat,
                    'piese' => $st['piese']);
            }
            $parti = array();
            foreach (array('mailpoet-export.json', 'adrese.json', 'fisiere.tsv', 'fisiere.lista') as $f) {
                if (is_file($this->iesire . '/' . $f)) {
                    $parti[$f] = array('sha256' => hash_file('sha256', $this->iesire . '/' . $f), 'octeti' => (int) filesize($this->iesire . '/' . $f));
                }
            }
            if ($nedesfacute > 0) {
                $probleme[] = $nedesfacute . ' valori ale opțiunilor permise n-au putut fi desfăcute (serializare stricată, obiecte sau JSON stricat): '
                    . 'au ieșit goale, ca să nu iasă cu cheile lor secrete';
            }
            if ($mailpoet['lipsa'] > 0) {
                $probleme[] = 'MailPoet: ' . $mailpoet['lipsa'] . ' emailuri fără randare (planul importului spune unde îi trebuie)';
            }
            $constante = array();
            foreach (array('WP_HOME', 'WP_SITEURL', 'WP_CONTENT_DIR', 'UPLOADS') as $c) {
                $constante[$c] = defined($c) ? (string) constant($c) : null;
            }
            if ($constante['WP_CONTENT_DIR'] !== null && ($r = realpath((string) $constante['WP_CONTENT_DIR'])) !== false) {
                $constante['WP_CONTENT_DIR_REL'] = ltrim(substr($r, strlen(rtrim((string) realpath(ABSPATH), '/'))), '/');
            }
            global $wp_version;
            return array(
                'format' => self::FORMAT,
                'facut' => gmdate('c'),
                'inceput' => $this->stare['inceput'],
                'reluari' => (int) $this->stare['reluari'],
                'prefix' => $this->prefix,
                'constante' => $constante,
                'wordpress' => isset($wp_version) ? (string) $wp_version : '',
                'php' => PHP_VERSION,
                'server_baza' => (string) ($this->randuri('SELECT VERSION()')[0][0] ?? ''),
                'charset' => (string) ($this->db->charset ?? ''),
                'instantaneu' => $this->instantaneu,
                'mentenanta' => file_exists(ABSPATH . '.maintenance'),
                'piesa_octeti' => $this->piesa,
                'numere' => array('tabele' => count($t), 'randuri' => $randuri, 'piese_sql' => $piese),
                'tabele' => $t,
                'parti' => $parti,
                'mailpoet' => $mailpoet,
                'adrese' => $adrese,
                'fisiere' => is_array($fisiere) ? array_intersect_key($fisiere, array_flip(array('numar', 'octeti', 'excluse', 'legaturi', 'sarit'))) : array(),
                'liste' => array('tabele' => self::TABELE, 'optiuni' => self::OPTIUNI, 'setari_mailpoet' => self::SETARI_MAILPOET, 'meta_conturi' => $this->metaPermise(),
                    'coloane_golite' => self::COLOANE_GOLITE, 'randuri' => self::RANDURI),
                'probleme' => $probleme,
            );
        }
    }

    final class AndaxiExportWpNu extends \RuntimeException
    {
        /** @var int */
        public $cod;

        public function __construct(string $mesaj, int $cod)
        {
            parent::__construct($mesaj);
            $this->cod = $cod;
        }
    }
}

$andaxiCod = AndaxiExportWp::ruleaza(isset($args) && is_array($args) ? $args : array(), $GLOBALS['wpdb']);
if ($andaxiCod !== 0) {
    exit($andaxiCod);
}
