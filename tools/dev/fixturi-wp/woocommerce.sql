-- Fixtura WooCommerce 9.x (tools/dev/fixturi-wp/woocommerce.sql): tabelele WooCommerce cu prefixul wp_, în forma versiunilor 9.x (comenzile
-- în tabelele HPOS, wc_orders*, plus liniile, jetoanele de plată, permisiunile de descărcare și cotele de taxe), cu date INVENTATE: adrese
-- @example.invalid, nume și telefoane inventate, id-uri Stripe de probă. Se încarcă DUPĂ tabelele nucleului WordPress
-- (tools/dev/lib/wordpress-proba.php, prefixul wp_): completează wp_users și wp_comments cu coloanele WordPress de care are nevoie importul
-- și adaugă wp_usermeta, wp_commentmeta. Datele HPOS sunt ora UTC, ca WooCommerce. Parola tuturor conturilor de probă: „parola-proba”.
-- Ce acoperă: importul magazinului (tools/dev/test-import-woocommerce.php, poarta G-wc-import). Scrisă de mână: o schimbare păstrează forma
-- tabelelor WooCommerce 9.x și numerele pe care le cere poarta.

ALTER TABLE wp_users ADD COLUMN user_pass VARCHAR(255) NOT NULL DEFAULT '', ADD COLUMN user_registered DATETIME NOT NULL DEFAULT '2024-01-01 00:00:00';
ALTER TABLE wp_comments ADD COLUMN comment_author TINYTEXT NOT NULL, ADD COLUMN comment_date DATETIME NOT NULL DEFAULT '2024-01-01 00:00:00',
        ADD COLUMN comment_date_gmt DATETIME NOT NULL DEFAULT '2024-01-01 00:00:00';
CREATE TABLE wp_usermeta (umeta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, meta_key VARCHAR(255) NULL,
        meta_value LONGTEXT NULL, KEY user_id (user_id), KEY meta_key (meta_key(191))) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE wp_commentmeta (meta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, comment_id BIGINT UNSIGNED NOT NULL DEFAULT 0, meta_key VARCHAR(255) NULL,
        meta_value LONGTEXT NULL, KEY comment_id (comment_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE wp_wc_orders (id BIGINT UNSIGNED NOT NULL, status VARCHAR(20) NULL, currency VARCHAR(10) NULL, type VARCHAR(20) NULL, tax_amount DECIMAL(26,8) NULL,
        total_amount DECIMAL(26,8) NULL, customer_id BIGINT UNSIGNED NULL, billing_email VARCHAR(320) NULL, date_created_gmt DATETIME NULL, date_updated_gmt DATETIME NULL,
        parent_order_id BIGINT UNSIGNED NULL, payment_method VARCHAR(100) NULL, payment_method_title TEXT NULL, transaction_id VARCHAR(100) NULL,
        ip_address VARCHAR(100) NULL, user_agent TEXT NULL, customer_note TEXT NULL, PRIMARY KEY (id), KEY status (status), KEY type_status_date (type, status, date_created_gmt))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE wp_wc_order_addresses (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, order_id BIGINT UNSIGNED NOT NULL, address_type VARCHAR(20) NULL,
        first_name TEXT NULL, last_name TEXT NULL, company TEXT NULL, address_1 TEXT NULL, address_2 TEXT NULL, city TEXT NULL, state TEXT NULL, postcode TEXT NULL,
        country TEXT NULL, email VARCHAR(320) NULL, phone VARCHAR(100) NULL, PRIMARY KEY (id), UNIQUE KEY address_type_order_id (address_type, order_id))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE wp_wc_order_operational_data (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, order_id BIGINT UNSIGNED NULL, created_via VARCHAR(100) NULL,
        woocommerce_version VARCHAR(20) NULL, prices_include_tax TINYINT(1) NULL, coupon_usages_are_counted TINYINT(1) NULL, download_permission_granted TINYINT(1) NULL,
        cart_hash VARCHAR(100) NULL, new_order_email_sent TINYINT(1) NULL, order_key VARCHAR(100) NULL, order_stock_reduced TINYINT(1) NULL,
        date_paid_gmt DATETIME NULL, date_completed_gmt DATETIME NULL, shipping_tax_amount DECIMAL(26,8) NULL, shipping_total_amount DECIMAL(26,8) NULL,
        discount_tax_amount DECIMAL(26,8) NULL, discount_total_amount DECIMAL(26,8) NULL, recorded_sales TINYINT(1) NULL, PRIMARY KEY (id),
        UNIQUE KEY order_id (order_id), KEY order_key (order_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE wp_wc_orders_meta (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, order_id BIGINT UNSIGNED NULL, meta_key VARCHAR(255) NULL, meta_value TEXT NULL,
        PRIMARY KEY (id), KEY meta_key_value (meta_key(100), meta_value(82)), KEY order_id_meta_key_meta_value (order_id, meta_key(100), meta_value(82)))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE wp_woocommerce_order_items (order_item_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, order_item_name TEXT NOT NULL, order_item_type VARCHAR(200) NOT NULL DEFAULT '',
        order_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY (order_item_id), KEY order_id (order_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE wp_woocommerce_order_itemmeta (meta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, order_item_id BIGINT UNSIGNED NOT NULL, meta_key VARCHAR(255) DEFAULT NULL,
        meta_value LONGTEXT NULL, PRIMARY KEY (meta_id), KEY order_item_id (order_item_id), KEY meta_key (meta_key(32))) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE wp_woocommerce_payment_tokens (token_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, gateway_id VARCHAR(200) NOT NULL, token TEXT NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, type VARCHAR(200) NOT NULL, is_default TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY (token_id), KEY user_id (user_id))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE wp_woocommerce_payment_tokenmeta (meta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, payment_token_id BIGINT UNSIGNED NOT NULL, meta_key VARCHAR(255) NULL,
        meta_value LONGTEXT NULL, PRIMARY KEY (meta_id), KEY payment_token_id (payment_token_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE wp_woocommerce_downloadable_product_permissions (permission_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, download_id VARCHAR(36) NOT NULL,
        product_id BIGINT UNSIGNED NOT NULL, order_id BIGINT UNSIGNED NOT NULL DEFAULT 0, order_key VARCHAR(200) NOT NULL, user_email VARCHAR(200) NOT NULL,
        user_id BIGINT UNSIGNED DEFAULT NULL, downloads_remaining VARCHAR(9) DEFAULT NULL, access_granted DATETIME NOT NULL, access_expires DATETIME DEFAULT NULL,
        download_count BIGINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (permission_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE wp_wc_download_log (download_log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, timestamp DATETIME NOT NULL, permission_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NULL, user_ip_address VARCHAR(100) NULL DEFAULT '', PRIMARY KEY (download_log_id), KEY permission_id (permission_id))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE wp_woocommerce_tax_rates (tax_rate_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, tax_rate_country VARCHAR(2) NOT NULL DEFAULT '',
        tax_rate_state VARCHAR(200) NOT NULL DEFAULT '', tax_rate VARCHAR(8) NOT NULL DEFAULT '', tax_rate_name VARCHAR(200) NOT NULL DEFAULT '',
        tax_rate_priority BIGINT UNSIGNED NOT NULL, tax_rate_compound INT(1) NOT NULL DEFAULT 0, tax_rate_shipping INT(1) NOT NULL DEFAULT 1,
        tax_rate_order BIGINT UNSIGNED NOT NULL, tax_rate_class VARCHAR(200) NOT NULL DEFAULT '', PRIMARY KEY (tax_rate_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Setările magazinului: comenzile în HPOS, fără taxe calculate (prețurile sunt cele plătite), în lei, greutatea în kg.
INSERT INTO wp_options (option_name, option_value) VALUES ('woocommerce_custom_orders_table_enabled', 'yes'), ('woocommerce_calc_taxes', 'no'),
        ('woocommerce_prices_include_tax', 'no'), ('woocommerce_currency', 'RON'), ('woocommerce_weight_unit', 'kg'), ('woocommerce_version', '9.4.2');
INSERT INTO wp_woocommerce_tax_rates (tax_rate_country, tax_rate, tax_rate_name, tax_rate_priority, tax_rate_order, tax_rate_class) VALUES
        ('RO', '21.0000', 'TVA', 1, 0, ''), ('RO', '11.0000', 'TVA redus', 1, 1, 'reduced-rate');

-- Termenii: tipul produsului, categoriile, vizibilitatea.
INSERT INTO wp_terms (term_id, name, slug) VALUES (9001, 'simple', 'simple'), (9002, 'Ateliere online', 'ateliere-online'), (9003, 'Ateliere cu prezență',
        'ateliere-cu-prezenta'), (9004, 'Uncategorized', 'uncategorized'), (9005, 'exclude-from-catalog', 'exclude-from-catalog'), (9006, 'variable', 'variable');
INSERT INTO wp_term_taxonomy (term_taxonomy_id, term_id, taxonomy, description, parent, count) VALUES (9101, 9001, 'product_type', '', 0, 3),
        (9102, 9002, 'product_cat', '', 0, 1), (9103, 9003, 'product_cat', '', 0, 1), (9104, 9004, 'product_cat', '', 0, 1),
        (9105, 9005, 'product_visibility', '', 0, 1), (9106, 9006, 'product_type', '', 0, 0);

-- Pozele produselor (atașamente).
INSERT INTO wp_posts (ID, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, post_name, to_ping, pinged, post_modified, post_modified_gmt,
        post_content_filtered, post_type, post_mime_type) VALUES
        (5101, '2024-06-01 10:00:00', '2024-06-01 07:00:00', '', 'Atelier online', '', 'inherit', 'atelier-online-poza', '', '', '2024-06-01 10:00:00', '2024-06-01 07:00:00', '',
        'attachment', 'image/jpeg'),
        (5102, '2024-06-01 10:00:00', '2024-06-01 07:00:00', '', 'Sala atelierului', '', 'inherit', 'sala-atelierului', '', '', '2024-06-01 10:00:00', '2024-06-01 07:00:00', '',
        'attachment', 'image/jpeg');
INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (5101, '_wp_attached_file', '2024/06/atelier-online.jpg'), (5102, '_wp_attached_file', '2024/06/sala.jpg');

-- Produsele: un atelier online virtual și descărcabil, cu reducere pe o perioadă; un atelier cu prezență, cu stoc gestionat și galerie;
-- un produs în ciornă, ascuns din catalog și epuizat.
INSERT INTO wp_posts (ID, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, post_name, to_ping, pinged, post_modified, post_modified_gmt,
        post_content_filtered, post_type) VALUES
        (5001, '2024-06-02 10:00:00', '2024-06-02 07:00:00', '<p>Atelierul online de probă, în 7 ședințe.</p>', 'Atelier online de probă', '<p>Online, 7 ședințe.</p>',
        'publish', 'atelier-online-de-proba', '', '', '2024-06-02 10:00:00', '2024-06-02 07:00:00', '', 'product'),
        (5002, '2024-06-03 10:00:00', '2024-06-03 07:00:00', '<p>Două zile cu prezență fizică.</p>', 'Atelier cu prezență &amp; practică', '', 'publish',
        'atelier-cu-prezenta', '', '', '2024-06-03 10:00:00', '2024-06-03 07:00:00', '', 'product'),
        (5003, '2024-06-04 10:00:00', '2024-06-04 07:00:00', '', 'Produs în ciornă', '', 'draft', 'produs-in-ciorna', '', '', '2024-06-04 10:00:00',
        '2024-06-04 07:00:00', '', 'product');
INSERT INTO wp_term_relationships (object_id, term_taxonomy_id) VALUES (5001, 9101), (5002, 9101), (5003, 9101), (5001, 9102), (5002, 9103), (5003, 9104), (5003, 9105);
INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES
        (5001, '_regular_price', '300'), (5001, '_sale_price', '250'), (5001, '_price', '250'), (5001, '_sale_price_dates_from', '1717200000'),
        (5001, '_sale_price_dates_to', '1893456000'), (5001, '_sku', 'AT-ONLINE-1'), (5001, '_manage_stock', 'no'), (5001, '_stock_status', 'instock'),
        (5001, '_virtual', 'yes'), (5001, '_downloadable', 'yes'), (5001, '_thumbnail_id', '5101'),
        (5001, '_downloadable_files', 'a:1:{s:36:"0f1e2d3c-4b5a-4968-8777-a6b5c4d3e2f1";a:3:{s:2:"id";s:36:"0f1e2d3c-4b5a-4968-8777-a6b5c4d3e2f1";s:4:"name";s:17:"Materialul probă";s:4:"file";s:59:"https://ateliere-proba.example.invalid/fisiere/material.pdf";}}'),
        (5002, '_regular_price', '900'), (5002, '_price', '900'), (5002, '_manage_stock', 'yes'), (5002, '_stock', '12'), (5002, '_stock_status', 'instock'),
        (5002, '_weight', '0.25'), (5002, '_product_image_gallery', '5101,5102'), (5002, '_thumbnail_id', '5102'),
        (5003, '_regular_price', '50,5'), (5003, '_price', '50,5'), (5003, '_manage_stock', 'no'), (5003, '_stock_status', 'outofstock');

-- Conturile: un client (phpass), o abonată (bcrypt WordPress 6.8), un administrator fără comenzi (nu devine client), un manager de magazin
-- cu o comandă (devine client).
INSERT INTO wp_users (ID, user_login, user_nicename, user_email, display_name, user_pass, user_registered) VALUES
        (10, 'ana.proba', 'ana-proba', 'ana@example.invalid', 'Ana Probă', '$P$BPr0baSa1wY/2VC6R00vaVv8zB7SNd0', '2024-06-05 08:00:00'),
        (11, 'ion.proba', 'ion-proba', 'Ion@Example.invalid', 'Ion Probă', '$wp$2y$10$BuHexdnzCt4I25yEGjl0WuN.qv5vtcX6uRMP8LdmqOMp.Ra0hQuZ.', '2024-06-06 08:00:00'),
        (12, 'admin.proba', 'admin-proba', 'admin@example.invalid', 'Admin Probă', '$P$BPr0baSa1wY/2VC6R00vaVv8zB7SNd0', '2024-01-01 08:00:00'),
        (13, 'manager.proba', 'manager-proba', 'manager@example.invalid', 'Manager Probă', '$P$BPr0baSa1wY/2VC6R00vaVv8zB7SNd0', '2024-01-02 08:00:00');
INSERT INTO wp_usermeta (user_id, meta_key, meta_value) VALUES
        (10, 'wp_capabilities', 'a:1:{s:8:"customer";b:1;}'), (10, 'first_name', 'Ana'), (10, 'last_name', 'Probă'), (10, 'billing_first_name', 'Ana'),
        (10, 'billing_last_name', 'Probă'), (10, 'billing_phone', '0700000001'), (10, 'billing_address_1', 'Strada Probei 1'), (10, 'billing_city', 'Cluj-Napoca'),
        (10, 'billing_state', 'CJ'), (10, 'billing_postcode', '400001'), (10, 'billing_country', 'RO'), (10, 'shipping_first_name', 'Ana'),
        (10, 'shipping_last_name', 'Probă'), (10, 'shipping_address_1', 'Strada Livrării 2'), (10, 'shipping_city', 'Florești'), (10, 'shipping_state', 'CJ'),
        (10, 'shipping_postcode', '407280'), (10, 'shipping_country', 'RO'), (10, 'wp__stripe_customer_id', 'cus_PROBA0000000001'),
        (11, 'wp_capabilities', 'a:1:{s:10:"subscriber";b:1;}'), (11, 'billing_first_name', 'Ion'), (11, 'billing_last_name', 'Probă'),
        (11, 'billing_address_1', 'Bulevardul Probei 3'), (11, 'billing_city', 'București'), (11, 'billing_state', 'B'), (11, 'billing_country', 'RO'),
        (12, 'wp_capabilities', 'a:1:{s:13:"administrator";b:1;}'), (13, 'wp_capabilities', 'a:1:{s:12:"shop_manager";b:1;}');

-- Cardul salvat al clientei (doar id-ul Stripe de probă, ultimele cifre, expirarea).
INSERT INTO wp_woocommerce_payment_tokens (token_id, gateway_id, token, user_id, type, is_default) VALUES (31, 'stripe', 'pm_PROBA0000000001', 10, 'CC', 1);
INSERT INTO wp_woocommerce_payment_tokenmeta (payment_token_id, meta_key, meta_value) VALUES (31, 'last4', '4242'), (31, 'expiry_month', '12'),
        (31, 'expiry_year', '2030'), (31, 'card_type', 'visa');

-- Comenzile (HPOS): plătită cu Stripe, cu cupon și o rambursare parțială; finalizată, prin transfer, de oaspete, cu transport și data atelierului
-- pe linie; anulată, a managerului; o ciornă a checkout-ului (nu se importă).
INSERT INTO wp_wc_orders (id, status, currency, type, tax_amount, total_amount, customer_id, billing_email, date_created_gmt, date_updated_gmt, parent_order_id,
        payment_method, payment_method_title, transaction_id, customer_note) VALUES
        (7001, 'wc-processing', 'RON', 'shop_order', 0, 225.00000000, 10, 'ana@example.invalid', '2024-07-01 09:00:00', '2024-07-02 09:00:00', 0, 'stripe',
        'Card', 'pi_PROBA0000000001', 'Vă rog factura pe firmă.'),
        (7002, 'wc-completed', 'RON', 'shop_order', 0, 1815.00000000, 0, 'oaspete@example.invalid', '2024-07-03 09:00:00', '2024-07-04 09:00:00', 0, 'bacs',
        'Transfer bancar', '', ''),
        (7003, 'wc-cancelled', 'RON', 'shop_order', 0, 900.00000000, 13, 'manager@example.invalid', '2024-01-15 10:00:00', '2024-01-15 11:00:00', 0, 'cod',
        'Ramburs', '', ''),
        (7004, 'wc-completed', 'RON', 'shop_order_refund', 0, -50.00000000, 0, '', '2024-07-06 09:00:00', '2024-07-06 09:00:00', 7001, '', '', '', ''),
        (7005, 'wc-checkout-draft', 'RON', 'shop_order', 0, 250.00000000, 0, '', '2024-07-07 09:00:00', '2024-07-07 09:00:00', 0, '', '', '', '');
INSERT INTO wp_wc_order_addresses (order_id, address_type, first_name, last_name, company, address_1, address_2, city, state, postcode, country, email, phone) VALUES
        (7001, 'billing', 'Ana', 'Probă', 'Firma Probă SRL', 'Strada Probei 1', '', 'Cluj-Napoca', 'CJ', '400001', 'RO', 'ana@example.invalid', '0700000001'),
        (7002, 'billing', 'Oaspete', 'Probă', '', 'Strada Oaspetelui 4', 'Ap. 5', 'Iași', 'IS', '700001', 'RO', 'oaspete@example.invalid', '0700000002'),
        (7002, 'shipping', 'Oaspete', 'Probă', '', 'Strada Coletului 6', '', 'Iași', 'IS', '700002', 'RO', '', ''),
        (7003, 'billing', 'Manager', 'Probă', '', 'Strada Managerului 7', '', 'Brașov', 'BV', '500001', 'RO', 'manager@example.invalid', '0700000003');
INSERT INTO wp_wc_order_operational_data (order_id, created_via, order_key, date_paid_gmt, date_completed_gmt, shipping_total_amount, discount_total_amount) VALUES
        (7001, 'checkout', 'wc_order_PROBAaaaaaaa1', '2024-07-01 09:05:00', NULL, 0, 25.00000000),
        (7002, 'checkout', 'wc_order_PROBAbbbbbbb2', '2024-07-03 12:00:00', '2024-07-04 09:00:00', 15.00000000, 0),
        (7003, 'checkout', 'wc_order_PROBAccccccc3', NULL, NULL, 0, 0),
        (7004, NULL, 'wc_order_PROBAddddddd4', NULL, NULL, 0, 0),
        (7005, 'store-api', 'wc_order_PROBAeeeeeee5', NULL, NULL, 0, 0);
INSERT INTO wp_wc_orders_meta (order_id, meta_key, meta_value) VALUES (7001, '_stripe_intent_id', 'pi_PROBA0000000001'), (7004, '_refund_reason', 'Ședință anulată');
INSERT INTO wp_woocommerce_order_items (order_item_id, order_item_name, order_item_type, order_id) VALUES
        (8001, 'Atelier online de probă', 'line_item', 7001), (8002, 'reducere10', 'coupon', 7001),
        (8003, 'Atelier cu prezență &amp; practică', 'line_item', 7002), (8004, 'Livrare', 'shipping', 7002),
        (8005, 'Atelier cu prezență &amp; practică', 'line_item', 7003), (8006, 'Atelier online de probă', 'line_item', 7005);
INSERT INTO wp_woocommerce_order_itemmeta (order_item_id, meta_key, meta_value) VALUES
        (8001, '_product_id', '5001'), (8001, '_variation_id', '0'), (8001, '_qty', '1'), (8001, '_line_subtotal', '250'), (8001, '_line_subtotal_tax', '0'),
        (8001, '_line_total', '225'), (8001, '_line_tax', '0'), (8001, '_reduced_stock', '1'),
        (8002, 'discount_amount', '25'), (8002, 'discount_amount_tax', '0'),
        (8003, '_product_id', '5002'), (8003, '_qty', '2'), (8003, '_line_subtotal', '1800'), (8003, '_line_subtotal_tax', '0'), (8003, '_line_total', '1800'),
        (8003, '_line_tax', '0'), (8003, 'Data atelierului', '12 martie 2027'), (8003, 'Participanți', 'a:2:{i:0;s:3:"Ana";i:1;s:3:"Ion";}'),
        (8004, 'method_id', 'flat_rate'), (8004, 'cost', '15'),
        (8005, '_product_id', '5002'), (8005, '_qty', '1'), (8005, '_line_subtotal', '900'), (8005, '_line_total', '900'),
        (8006, '_product_id', '5001'), (8006, '_qty', '1'), (8006, '_line_subtotal', '250'), (8006, '_line_total', '250');

-- Notele comenzilor: una a WooCommerce, una trimisă clientului.
INSERT INTO wp_comments (comment_ID, comment_post_ID, comment_content, comment_approved, comment_type, comment_author, comment_date, comment_date_gmt) VALUES
        (6001, 7001, 'Starea comenzii s-a schimbat din „În așteptare” în „În procesare”.', '1', 'order_note', 'WooCommerce', '2024-07-01 12:05:00', '2024-07-01 09:05:00'),
        (6002, 7002, 'Coletul a plecat.', '1', 'order_note', 'Admin Probă', '2024-07-04 12:00:00', '2024-07-04 09:00:00');
INSERT INTO wp_commentmeta (comment_id, meta_key, meta_value) VALUES (6002, 'is_customer_note', '1');

-- Cupoanele: procentual, folosit o dată de clientă și o dată de un oaspete; fix, doar pentru o adresă, cu dată de expirare și coș minim.
INSERT INTO wp_posts (ID, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, post_name, to_ping, pinged, post_modified, post_modified_gmt,
        post_content_filtered, post_type) VALUES
        (5201, '2024-06-10 10:00:00', '2024-06-10 07:00:00', '', 'reducere10', 'Zece la sută', 'publish', 'reducere10', '', '', '2024-06-10 10:00:00', '2024-06-10 07:00:00', '',
        'shop_coupon'),
        (5202, '2024-06-11 10:00:00', '2024-06-11 07:00:00', '', 'FIX20', '', 'publish', 'fix20', '', '', '2024-06-11 10:00:00', '2024-06-11 07:00:00', '', 'shop_coupon');
INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES
        (5201, 'discount_type', 'percent'), (5201, 'coupon_amount', '10'), (5201, 'usage_limit', '100'), (5201, 'usage_count', '2'), (5201, 'individual_use', 'yes'),
        (5201, 'product_ids', '5001,5002'), (5201, 'product_categories', 'a:1:{i:0;i:9002;}'), (5201, '_used_by', '10'), (5201, '_used_by', 'oaspete@example.invalid'),
        (5202, 'discount_type', 'fixed_cart'), (5202, 'coupon_amount', '20'), (5202, 'date_expires', '1893456000'), (5202, 'minimum_amount', '100'),
        (5202, 'customer_email', 'a:1:{i:0;s:19:"vip@example.invalid";}'), (5202, 'usage_limit_per_user', '1'), (5202, 'free_shipping', 'yes');

-- Permisiunea de descărcare a clientei pentru materialul atelierului online și o descărcare.
INSERT INTO wp_woocommerce_downloadable_product_permissions (permission_id, download_id, product_id, order_id, order_key, user_email, user_id, downloads_remaining,
        access_granted, access_expires, download_count) VALUES
        (41, '0f1e2d3c-4b5a-4968-8777-a6b5c4d3e2f1', 5001, 7001, 'wc_order_PROBAaaaaaaa1', 'ana@example.invalid', 10, '4', '2024-07-01 12:05:00', NULL, 1);
INSERT INTO wp_wc_download_log (download_log_id, timestamp, permission_id, user_id, user_ip_address) VALUES (51, '2024-07-02 10:00:00', 41, 10, '192.0.2.10');
