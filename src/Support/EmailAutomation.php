<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;

final class EmailAutomation
{
    /** Semnele rândului ofertei campaniei din tabelul produselor (OrderMailer îl păstrează o dată pe email). */
    public const SEMN_OFERTA = '<!--ax-oferta-campaniei-->';
    public const SEMN_OFERTA_SFARSIT = '<!--/ax-oferta-campaniei-->';
    /**
     * De câte ori, cel mult, se încearcă emailul clasic al unui coș abandonat (ca trimiterile campaniilor și ale
     * automatizărilor, NewsletterService::MAX_INCERCARI): după a treia încercare eșuată coșul nu se mai ia, deci nu mai
     * consumă un loc din limita zilnică a SMTP-ului la fiecare rulare (`cart_abandonments.abandoned_email_attempts`,
     * migrarea magazin/0084).
     */
    public const INCERCARI_COS_ABANDONAT = 3;

    public static function ensureSchema(PDO $db): void
    {
        if (\App\Support\Migrari\Garda::stare($db) === 'la_zi') { return; } // R1: schema o fac migrările (docs/MIGRARI.md)
        OrderMailer::ensureEmailSendHistorySchema($db);

        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS email_logs (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    order_id INT UNSIGNED DEFAULT NULL,
                    email_type VARCHAR(80) NOT NULL,
                    recipient VARCHAR(190) NOT NULL,
                    subject VARCHAR(255) NOT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT \'sent\',
                    error_message TEXT DEFAULT NULL,
                    sent_at DATETIME DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_order_email_type (order_id, email_type)
                )'
            );
        } catch (Throwable) {
        }

        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS cart_abandonments (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    session_id VARCHAR(190) NOT NULL UNIQUE,
                    email VARCHAR(190) DEFAULT NULL,
                    customer_name VARCHAR(190) DEFAULT NULL,
                    cart_snapshot LONGTEXT DEFAULT NULL,
                    last_seen_at DATETIME NOT NULL,
                    converted_at DATETIME DEFAULT NULL,
                    abandoned_email_sent_at DATETIME DEFAULT NULL,
                    abandoned_email_error TEXT DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )'
            );
        } catch (Throwable) {
        }
    }

    /**
     * Emailul de bun venit la crearea contului. Best-effort: dacă trimiterea
     * eșuează, contul rămâne creat — clientul nu are voie să vadă o eroare.
     */
    public static function sendAccountWelcome(
        PDO $db,
        array $settings,
        string $email,
        string $customerName = ''
    ): void {
        $email = trim($email);
        // Emailul de bun venit e al pluginului „Conturi clienți” (fără el, contul
        // creat la comandă nu se poate folosi pe site: nu-l anunțăm).
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !Plugins::vizibil('conturi_clienti')) {
            return;
        }
        // Adresele interne generate când formularul nu cere email nu primesc nimic.
        if (str_ends_with(strtolower($email), '@local.invalid')) {
            return;
        }
        if (!OrderMailer::isTemplateActive('account_created', $settings)) {
            return;
        }

        $recipients = OrderMailer::resolveTemplateRecipients('account_created', $settings, $email);
        if ($recipients === []) {
            return;
        }

        // Fără nume real, utilizatorul e adresa de email — o afișăm întreagă.
        $parti = preg_split('/\s+/', trim($customerName), 2) ?: [];
        $customerName = CustomerDisplay::nume(
            (string) ($parti[0] ?? ''),
            (string) ($parti[1] ?? ''),
            $email
        );
        $storeName = Brand::numeExpeditor($settings);

        $context = [
            'customer_name' => $customerName,
            'customer_email' => $email,
            'store_name' => $storeName,
            'year' => date('Y'),
            'order_action_url' => '/contul-meu',
        ];

        foreach ($recipients as $recipient) {
            $contextWithRecipient = $context;
            $contextWithRecipient['to'] = $recipient;
            try {
                OrderMailer::sendTemplate('account_created', $contextWithRecipient, $settings, $db, [
                    'source' => 'account_automation',
                    'meta' => [
                        'automation_template' => 'account_created',
                        'recipient_mode' => OrderMailer::templateRecipientMode('account_created', $settings),
                    ],
                ]);
            } catch (Throwable) {
                // Emailul de bun venit nu blochează niciodată înregistrarea.
            }
        }
    }

    /**
     * @param bool $fortat trimite și dacă emailul acestei comenzi a mai plecat (retrimiterea din panou, fiecare rambursare)
     * @param array<string, mixed> $extra date în plus pentru șablon (de pildă `refund_amount`, `refund_total`)
     */
    public static function sendOrderTemplateById(PDO $db, array $settings, int $orderId, string $templateType, bool $fortat = false, array $extra = []): void
    {
        if ($orderId <= 0) {
            return;
        }

        self::ensureSchema($db);
        // Garantează coloana fan_awb_list (comenzile care pleacă în mai multe colete).
        ErpSync::ensureSchema($db);
        $stmt = $db->prepare(
            'SELECT id, order_number, status, payment_status, payment_method, billing_first_name, billing_last_name, billing_email,
                    fan_awb, fan_awb_list, fan_tracking_url, created_at, total,
                    subtotal, shipping_cost, discount_total, loyalty_points_discount, manual_discount
             FROM orders
             WHERE id = :id AND deleted_at IS NULL
             LIMIT 1'
        );
        $stmt->execute(['id' => $orderId]);
        $order = $stmt->fetch() ?: null;
        if (!is_array($order)) {
            return;
        }
        // Ridicarea de la sediu (livrare_fan/0052): citită separat, ca o bază încă fără migrare să trimită emailurile ca înainte.
        $campuriRidicare = RidicarePersonala::campuriComanda($db, $orderId);
        if (RidicarePersonala::esteComanda($campuriRidicare)) {
            $order += $campuriRidicare;
        }
        // Oferta campaniei (campanii/0058), citită separat, ca o bază încă fără migrare să trimită emailurile ca înainte.
        $order += self::ofertaComenzii($db, $orderId);

        self::sendOrderTemplate($db, $settings, $order, $templateType, $fortat, $extra);
    }

    /**
     * A plecat deja (cu succes) unul dintre aceste emailuri ale comenzii?
     *
     * @param list<string> $tipuri
     */
    public static function trimisDeja(PDO $db, int $orderId, array $tipuri): bool
    {
        foreach ($tipuri as $tip) {
            if (self::isOrderTemplateAlreadySent($db, $orderId, $tip)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $extra */
    public static function sendOrderTemplate(PDO $db, array $settings, array $order, string $templateType, bool $fortat = false, array $extra = []): void
    {
        $orderId = (int) ($order['id'] ?? 0);
        // Emailurile comenzilor sunt ale pluginului „Magazin online”: cât se
        // oprește pleacă mai departe (comenzile în curs se termină); oprit, nu.
        if ($orderId <= 0 || !Plugins::vizibil('magazin')) {
            return;
        }

        // La o comandă cu ordin de plată, confirmarea obişnuită e înlocuită de
        // şablonul cu datele bancare — nu se trimit amândouă. Dacă şablonul de
        // OP e oprit, rămâne confirmarea obişnuită, ca înainte.
        if (
            $templateType === 'new_order'
            && strtolower((string) ($order['payment_method'] ?? '')) === 'bank_transfer'
            && OrderMailer::isTemplateActive('new_order_op', $settings)
        ) {
            $templateType = 'new_order_op';
        }

        // Comanda ridicată de la sediu nu se expediază (portul 807058e): „Comandă expediată”, cu link de urmărire,
        // n-ar spune nimic adevărat. Clientul primește în schimb „Comandă gata de ridicare”, din butonul din Comenzi.
        $ridicare = RidicarePersonala::esteComanda($order);
        if ($ridicare && $templateType === 'shipped') {
            return;
        }

        if (!OrderMailer::isTemplateActive($templateType, $settings)) {
            return;
        }

        if (!$fortat && self::isOrderTemplateAlreadySent($db, $orderId, $templateType)) {
            return;
        }

        // Pluginul descarcari: fișierele pe care clientul le poate descărca acum, în confirmare și în emailurile de după (caseta
        // {{descarcari}}, așezată singură de OrderMailer). „Fișierele comenzii” fără niciun fișier de descărcat nu pleacă.
        $blocDescarcari = '';
        if (in_array($templateType, ['new_order', 'processing', 'shipped', 'delivered', 'downloads'], true)
            && \App\Support\Descarcari\Descarcari::disponibil($db)) {
            try {
                $blocDescarcari = \App\Support\Descarcari\Permisiuni::htmlEmail(\App\Support\Descarcari\Permisiuni::pentruClient($db, $order));
            } catch (\Throwable $e) {
                error_log('ANDAXI-CMS: descărcări: caseta emailului comenzii ' . $orderId . ' a eșuat (' . $e->getMessage() . ')');
            }
        }
        if ($templateType === 'downloads' && $blocDescarcari === '') {
            return;
        }

        $customerEmail = trim((string) ($order['billing_email'] ?? ''));
        $recipients = OrderMailer::resolveTemplateRecipients($templateType, $settings, $customerEmail);
        if ($recipients === []) {
            return;
        }

        $customerName = trim((string) ($order['billing_first_name'] ?? '') . ' ' . (string) ($order['billing_last_name'] ?? ''));
        if ($customerName === '') {
            $customerName = 'Client';
        }

        // Comenzile din mai multe depozite au mai multe AWB-uri (fan_awb_list);
        // emailul de tracking primește câte un link pentru fiecare colet.
        $trackingLinks = [];
        $listaAwb = json_decode((string) ($order['fan_awb_list'] ?? ''), true);
        if (is_array($listaAwb)) {
            foreach ($listaAwb as $intrare) {
                if (!is_array($intrare)) {
                    continue;
                }
                $awbColet = trim((string) ($intrare['awb'] ?? ''));
                if ($awbColet === '') {
                    continue;
                }
                $urlColet = trim((string) ($intrare['tracking_url'] ?? ''));
                $trackingLinks[] = [
                    'awb' => $awbColet,
                    'url' => $urlColet !== '' ? $urlColet : FanCourierGateway::trackingUrl($awbColet),
                    'gestiune' => trim((string) ($intrare['gestiune'] ?? '')),
                ];
            }
        }

        $awb = trim((string) ($order['fan_awb'] ?? ''));
        $trackingUrl = trim((string) ($order['fan_tracking_url'] ?? ''));
        if ($trackingLinks !== []) {
            $awb = implode(', ', array_column($trackingLinks, 'awb'));
            $trackingUrl = (string) $trackingLinks[0]['url'];
        } elseif ($awb !== '') {
            $trackingUrl = FanCourierGateway::trackingUrl($awb);
        }
        if ($trackingUrl === '') {
            $trackingUrl = '/contul-meu?section=orders';
        }

        $storeName = Brand::numeExpeditor($settings);
        $orderItems = self::loadOrderItems($db, $orderId);
        $orderSummaryText = self::orderItemsSummaryText($orderItems);
        $orderSummaryRows = self::orderItemsSummaryRowsHtml($orderItems, $order);

        $context = [
            'customer_name' => $customerName,
            'order_number' => (string) ($order['order_number'] ?? ''),
            'awb' => $awb,
            'courier_name' => $awb !== '' ? 'FAN Courier' : 'Curier rapid',
            'tracking_url' => $trackingUrl,
            'tracking_links' => $trackingLinks,
            'cart_summary' => '',
            'order_status' => self::orderStatusLabel((string) ($order['status'] ?? '')),
            'estimated_delivery' => self::estimatedDeliveryWindowLabel((string) ($order['created_at'] ?? '')),
            'customer_email' => $customerEmail,
            'store_name' => $storeName,
            'year' => date('Y'),
            'order_date' => self::orderDateLabel((string) ($order['created_at'] ?? '')),
            'order_total' => self::formatLei((float) ($order['total'] ?? 0)),
            'order_summary' => $orderSummaryText,
            'order_items_html' => $orderSummaryRows,
            'order_summary_rows' => $orderSummaryRows,
            'order_totals_html' => self::orderTotalsRowsHtml($order, $orderItems),
            // Clientul primește linkuri publice; nimeni nu e trimis în /admin.
            // Fără pluginul „Conturi clienți”, contul nu există: butonul duce la prima pagină.
            'order_action_url' => $templateType === 'cancelled'
                ? '/contact'
                : (Plugins::vizibil('conturi_clienti') ? '/contul-meu?section=orders' : '/'),
        ];
        if ($blocDescarcari !== '') {
            $context['descarcari_html'] = $blocDescarcari;
        }
        foreach (['refund_amount', 'refund_total', 'order_action_url'] as $cheieExtra) {
            if (isset($extra[$cheieExtra]) && is_string($extra[$cheieExtra])) {
                $context[$cheieExtra] = $extra[$cheieExtra];
            }
        }

        // Datele bancare stau într-un singur loc — Setări plăți — de unde le ia
        // și pagina de checkout.
        $instructiuni = trim((string) ($settings['bank_transfer_instructiuni'] ?? ''));

        if ($templateType === 'new_order_op') {
            // Șablonul de OP își pune singur titlul, suma și referința, deci
            // primește datele curate.
            $context['payment_details'] = $instructiuni;
        } elseif (
            $templateType === 'new_order'
            && strtolower((string) ($order['payment_method'] ?? '')) === 'bank_transfer'
            && $instructiuni !== ''
        ) {
            // Cazul în care șablonul de OP e oprit: confirmarea obișnuită duce
            // mai departe datele de plată, ca până acum.
            $context['payment_instructions'] =
                "Plata prin ordin de plată — comanda se procesează după încasare.\n"
                . 'Referință plată: ' . (string) ($order['order_number'] ?? '') . "\n"
                . $instructiuni;
        }

        // Ridicare personală de la sediu: confirmarea spune unde și când vine clientul după comandă (caseta se așază
        // singură, vezi OrderMailer::sendTemplate). Fără ridicare, nimic în plus.
        if ($ridicare) {
            $context = array_merge($context, self::contextRidicare($order, $settings));
            if (in_array($templateType, ['new_order', 'new_order_op'], true)) {
                $context['ridicare_personala_html'] = RidicarePersonala::htmlCaseta(
                    $context['pickup_address'],
                    $context['pickup_program'],
                    RidicarePersonala::ETICHETA,
                    RidicarePersonala::TEXT_CONFIRMARE
                );
            }
        }

        // Produsele cu avertisment (ex. refrigerate): confirmarea comenzii
        // repetă ce a confirmat clientul la plasare. Fără ele, nimic în plus.
        if (in_array($templateType, ['new_order', 'new_order_op'], true)) {
            $blocAvertismente = AvertismentProduse::htmlEmail(
                AvertismentProduse::confirmariComenzi($db, [$orderId])[$orderId] ?? []
            );
            if ($blocAvertismente !== '') {
                $context['avertismente_produse_html'] = $blocAvertismente;
            }
        }

        $sentCount = 0;
        $sentSubject = '';
        $sentRecipient = '';
        $lastErrorMessage = '';
        $recipientMode = OrderMailer::templateRecipientMode($templateType, $settings);

        foreach ($recipients as $recipient) {
            $contextWithRecipient = $context;
            $contextWithRecipient['to'] = $recipient;
            if (trim((string) $contextWithRecipient['customer_email']) === '') {
                $contextWithRecipient['customer_email'] = $recipient;
            }
            // Linkurile de descărcare sunt ale clientului (fiecare clic scade din descărcările lui): copia adminului nu le are, ca la
            // WooCommerce. „Fișierele comenzii” pleacă doar la client.
            if (strcasecmp(trim($recipient), $customerEmail) !== 0) {
                if ($templateType === 'downloads') {
                    continue;
                }
                unset($contextWithRecipient['descarcari_html']);
            }
            try {
                $mail = OrderMailer::sendTemplate($templateType, $contextWithRecipient, $settings, $db, [
                    'order_id' => $orderId,
                    'source' => 'order_automation',
                    'meta' => [
                        'automation_template' => $templateType,
                        'recipient_mode' => $recipientMode,
                    ],
                ]);
                if ($sentRecipient === '') {
                    $sentRecipient = $recipient;
                }
                if ($sentSubject === '') {
                    $sentSubject = trim((string) ($mail['subject'] ?? ''));
                }
                $sentCount++;
            } catch (RuntimeException $exception) {
                $lastErrorMessage = $exception->getMessage();
            }
        }

        if ($sentCount > 0) {
            self::writeOrderEmailLog(
                $db,
                $orderId,
                $templateType,
                $sentRecipient !== '' ? $sentRecipient : implode(', ', $recipients),
                $sentSubject,
                'sent',
                null
            );
            return;
        }

        self::writeOrderEmailLog(
            $db,
            $orderId,
            $templateType,
            implode(', ', $recipients),
            '',
            'error',
            $lastErrorMessage !== '' ? $lastErrorMessage : 'Nu am putut trimite emailul.'
        );
    }

    /** Adresa și programul ridicării, pentru variabilele șablonului. */
    private static function contextRidicare(array $order, array $settings): array
    {
        return [
            'pickup_address' => RidicarePersonala::adresaComenzii($order, $settings),
            'pickup_program' => RidicarePersonala::program($settings),
        ];
    }

    /**
     * „Comanda e gata de ridicare” (portul 807058e, fe122fd): emailul trimis de butonul din Comenzi.
     *
     * Spre deosebire de restul emailurilor de comandă, se poate retrimite (cu confirmare în pagină): clientul a pierdut
     * mesajul, s-a schimbat programul. Momentul trimiterii rămâne pe comandă (`pickup_ready_notified_at`) și contează doar
     * dacă emailul a ajuns la adresa clientului (o copie doar către magazin nu-l anunță pe client). Adresa e cea de pe
     * comandă, programul cel de acum din Setări livrare.
     *
     * @return array{ok: bool, message: string}
     */
    public static function sendPickupReady(PDO $db, array $settings, int $orderId): array
    {
        if ($orderId <= 0) {
            return ['ok' => false, 'message' => 'Comanda nu a fost găsită.'];
        }
        self::ensureSchema($db);

        $stmt = $db->prepare(
            'SELECT id, order_number, status, payment_method, billing_first_name, billing_last_name, billing_email,
                    created_at, total, subtotal, shipping_cost, discount_total, loyalty_points_discount, manual_discount,
                    pickup_in_person, pickup_address
             FROM orders
             WHERE id = :id AND deleted_at IS NULL
             LIMIT 1'
        );
        $stmt->execute(['id' => $orderId]);
        $order = $stmt->fetch() ?: null;
        if (!is_array($order)) {
            return ['ok' => false, 'message' => 'Comanda nu a fost găsită.'];
        }
        if (!RidicarePersonala::esteComanda($order)) {
            return ['ok' => false, 'message' => 'Comanda nu e cu ridicare personală de la sediu.'];
        }

        $tip = RidicarePersonala::EMAIL_GATA;
        if (!OrderMailer::isTemplateActive($tip, $settings)) {
            return ['ok' => false, 'message' => 'Șablonul „Comandă gata de ridicare” e oprit din Emailuri → Emailuri de comandă.'];
        }
        $customerEmail = trim((string) ($order['billing_email'] ?? ''));
        $recipients = OrderMailer::resolveTemplateRecipients($tip, $settings, $customerEmail);
        if ($recipients === []) {
            return ['ok' => false, 'message' => 'Comanda nu are o adresă de email validă la care să trimit anunțul.'];
        }

        $customerName = trim((string) ($order['billing_first_name'] ?? '') . ' ' . (string) ($order['billing_last_name'] ?? ''));
        $items = self::loadOrderItems($db, $orderId);
        $order += self::ofertaComenzii($db, $orderId);
        $ridicare = self::contextRidicare($order, $settings);
        $context = array_merge([
            'customer_name' => $customerName !== '' ? $customerName : 'Client',
            'order_number' => (string) ($order['order_number'] ?? ''),
            'customer_email' => $customerEmail,
            'store_name' => Brand::numeExpeditor($settings),
            'year' => date('Y'),
            'order_date' => self::orderDateLabel((string) ($order['created_at'] ?? '')),
            'order_total' => self::formatLei((float) ($order['total'] ?? 0)),
            'order_status' => self::orderStatusLabel((string) ($order['status'] ?? '')),
            'order_summary' => self::orderItemsSummaryText($items),
            'order_items_html' => self::orderItemsSummaryRowsHtml($items, $order),
            'order_summary_rows' => self::orderItemsSummaryRowsHtml($items, $order),
            'order_totals_html' => self::orderTotalsRowsHtml($order, $items),
            'order_action_url' => Plugins::vizibil('conturi_clienti') ? '/contul-meu?section=orders' : '/',
            'cart_summary' => '',
        ], $ridicare);
        $context['ridicare_personala_html'] = RidicarePersonala::htmlCaseta(
            $ridicare['pickup_address'],
            $ridicare['pickup_program'],
            'Unde și când o ridici'
        );

        $trimise = 0;
        $laClient = false;
        $subiect = '';
        $eroare = '';
        foreach ($recipients as $recipient) {
            $cuDestinatar = $context;
            $cuDestinatar['to'] = $recipient;
            if (trim((string) $cuDestinatar['customer_email']) === '') {
                $cuDestinatar['customer_email'] = $recipient;
            }
            try {
                $mail = OrderMailer::sendTemplate($tip, $cuDestinatar, $settings, $db, [
                    'order_id' => $orderId,
                    'source' => 'order_pickup_ready',
                    'meta' => [
                        'automation_template' => $tip,
                        'recipient_mode' => OrderMailer::templateRecipientMode($tip, $settings),
                    ],
                ]);
                $subiect = $subiect !== '' ? $subiect : trim((string) ($mail['subject'] ?? ''));
                $trimise++;
                if ($customerEmail !== '' && strcasecmp(trim($recipient), $customerEmail) === 0) {
                    $laClient = true;
                }
            } catch (RuntimeException $exception) {
                $eroare = $exception->getMessage();
            }
        }

        // Doar emailul ajuns la client contează ca anunț: copia către magazin singură nu-l face pe client să știe.
        if ($trimise > 0 && !$laClient) {
            self::writeOrderEmailLog($db, $orderId, $tip, implode(', ', $recipients), $subiect, 'sent', null);
            return ['ok' => false, 'message' => 'Emailul nu a ajuns la client'
                . ($eroare !== '' ? ': ' . $eroare : ' (șablonul trimite doar către magazin sau adresa clientului lipsește).')
                . ' Anunță clientul altfel.'];
        }

        if ($trimise === 0) {
            self::writeOrderEmailLog($db, $orderId, $tip, implode(', ', $recipients), '', 'error', $eroare !== '' ? $eroare : 'Nu am putut trimite emailul.');
            return ['ok' => false, 'message' => 'Emailul nu a plecat: ' . ($eroare !== '' ? $eroare : 'eroare necunoscută.')];
        }

        self::writeOrderEmailLog($db, $orderId, $tip, implode(', ', $recipients), $subiect, 'sent', null);
        $db->prepare('UPDATE orders SET pickup_ready_notified_at = NOW() WHERE id = :id')->execute(['id' => $orderId]);

        return ['ok' => true, 'message' => 'Clientul a primit emailul „Comanda e gata de ridicare” (' . implode(', ', $recipients) . ').'];
    }

    private static function orderStatusLabel(string $status): string
    {
        $status = trim(strtolower($status));
        return match ($status) {
            'pending' => 'În așteptare',
            'pending_payment' => 'Așteaptă plata',
            'processing' => 'În procesare',
            'completed' => 'Finalizată',
            'cancelled' => 'Anulată',
            'refunded' => 'Rambursată',
            'returned' => 'Returnată',
            'failed' => 'Eșuată',
            default => 'În procesare',
        };
    }

    private static function estimatedDeliveryWindowLabel(string $createdAt): string
    {
        $timestamp = strtotime($createdAt);
        if ($timestamp === false) {
            return '2-3 zile lucratoare';
        }

        $start = strtotime('+2 days', $timestamp);
        $end = strtotime('+3 days', $timestamp);
        if ($start === false || $end === false) {
            return '2-3 zile lucratoare';
        }

        $months = [
            1 => 'Ianuarie',
            2 => 'Februarie',
            3 => 'Martie',
            4 => 'Aprilie',
            5 => 'Mai',
            6 => 'Iunie',
            7 => 'Iulie',
            8 => 'August',
            9 => 'Septembrie',
            10 => 'Octombrie',
            11 => 'Noiembrie',
            12 => 'Decembrie',
        ];
        $startDay = (int) date('j', $start);
        $endDay = (int) date('j', $end);
        $monthIndex = (int) date('n', $end);
        $year = date('Y', $end);
        $month = $months[$monthIndex] ?? date('F', $end);

        return $startDay . '-' . $endDay . ' ' . $month . ' ' . $year;
    }

    private static function orderDateLabel(string $createdAt): string
    {
        $timestamp = strtotime($createdAt);
        if ($timestamp === false) {
            return date('j F Y');
        }

        $months = [
            1 => 'Ianuarie',
            2 => 'Februarie',
            3 => 'Martie',
            4 => 'Aprilie',
            5 => 'Mai',
            6 => 'Iunie',
            7 => 'Iulie',
            8 => 'August',
            9 => 'Septembrie',
            10 => 'Octombrie',
            11 => 'Noiembrie',
            12 => 'Decembrie',
        ];
        $day = (int) date('j', $timestamp);
        $monthIndex = (int) date('n', $timestamp);
        $year = date('Y', $timestamp);
        $month = $months[$monthIndex] ?? date('F', $timestamp);

        return $day . ' ' . $month . ' ' . $year;
    }

    private static function loadOrderItems(PDO $db, int $orderId): array
    {
        if ($orderId <= 0) {
            return [];
        }

        // Cota de TVA stă pe produs, nu pe linia de comandă; o aducem ca să
        // putem arăta în email cât TVA e inclus în total.
        $stmt = $db->prepare(
            'SELECT oi.product_name, oi.quantity, oi.unit_price, oi.line_total,
                    p.vat_percent, p.vat_included
             FROM order_items oi
             LEFT JOIN products p ON p.id = oi.product_id
             WHERE oi.order_id = :order_id
             ORDER BY oi.id ASC'
        );
        $stmt->execute(['order_id' => $orderId]);
        $rows = $stmt->fetchAll();
        $rows = is_array($rows) ? $rows : [];

        // Pluginul campanii: reducerea ofertei pe linie (campanii/0058), citită separat (o bază fără migrare: nimic) și pusă
        // doar pe liniile reduse, ca emailul unei comenzi fără ofertă să rămână exact cel de dinainte.
        try {
            $oferta = $db->prepare('SELECT campanie_reducere, campanie_pret_initial FROM order_items WHERE order_id = :order_id ORDER BY id ASC');
            $oferta->execute(['order_id' => $orderId]);
            foreach ($oferta->fetchAll(PDO::FETCH_ASSOC) ?: [] as $i => $randOferta) {
                if (isset($rows[$i]) && (float) ($randOferta['campanie_reducere'] ?? 0) > 0) {
                    $rows[$i]['campanie_reducere'] = (float) $randOferta['campanie_reducere'];
                    $rows[$i]['campanie_pret_initial'] = (float) ($randOferta['campanie_pret_initial'] ?? 0);
                }
            }
        } catch (Throwable) {
        }
        // Pluginul cadouri_checkout: liniile cadoului (cadouri_checkout/0087; preț 0, „(Cadou)” în nume) poartă `cadou`, ca
        // TVA-ul din tabelul totalurilor să nu le socotească (o linie fără valoare, poate fără produs pe site). Fără cadou, nimic.
        try {
            $cadou = $db->prepare('SELECT cadou_id FROM order_items WHERE order_id = :order_id ORDER BY id ASC');
            $cadou->execute(['order_id' => $orderId]);
            foreach ($cadou->fetchAll(PDO::FETCH_ASSOC) ?: [] as $i => $randCadou) {
                if (isset($rows[$i]) && (int) ($randCadou['cadou_id'] ?? 0) > 0) {
                    $rows[$i]['cadou'] = true;
                }
            }
        } catch (Throwable) {
        }
        // Magazinul WooCommerce mutat (pista I): datele unei linii (`order_item_meta`, de pildă data aleasă a unui atelier) stau după
        // numele produsului, ca în emailurile WooCommerce; cheile interne (cu „_”) nu. Fără date, numele rămâne același. O valoare
        // de până la 500 de caractere (nota unei date a evenimentului, pista K; ca pagina comenzii), una mai lungă se sare.
        try {
            $meta = $db->prepare('SELECT i.id, m.cheie, m.valoare FROM order_items i JOIN order_item_meta m ON m.order_item_id = i.id
                WHERE i.order_id = :order_id ORDER BY i.id ASC, m.id ASC');
            $meta->execute(['order_id' => $orderId]);
            $date = [];
            foreach ($meta->fetchAll(PDO::FETCH_ASSOC) ?: [] as $m) {
                $cheie = (string) $m['cheie'];
                if ($cheie !== '' && $cheie[0] !== '_' && mb_strlen((string) $m['valoare']) <= 500) {
                    $date[(int) $m['id']][] = $cheie . ': ' . (string) $m['valoare'];
                }
            }
            if ($date !== []) {
                $iduri = $db->prepare('SELECT id FROM order_items WHERE order_id = :order_id ORDER BY id ASC');
                $iduri->execute(['order_id' => $orderId]);
                foreach ($iduri->fetchAll(PDO::FETCH_COLUMN) ?: [] as $i => $idLinie) {
                    if (isset($rows[$i], $date[(int) $idLinie])) {
                        $rows[$i]['product_name'] = (string) $rows[$i]['product_name'] . ' (' . implode('; ', $date[(int) $idLinie]) . ')';
                    }
                }
            }
        } catch (Throwable) {
        }

        return $rows;
    }

    /**
     * Oferta campaniei a comenzii (`campanie_oferta`, `campanie_reducere`; campanii/0058), sau [] (fără ofertă, bază fără
     * migrare): se adaugă la rândul comenzii doar când există.
     *
     * @return array<string, mixed>
     */
    private static function ofertaComenzii(PDO $db, int $orderId): array
    {
        try {
            $stmt = $db->prepare('SELECT campanie_oferta, campanie_reducere FROM orders WHERE id = :id AND campanie_reducere > 0 LIMIT 1');
            $stmt->execute(['id' => $orderId]);
            $rand = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($rand) ? $rand : [];
        } catch (Throwable) {
            return [];
        }
    }

    private static function orderItemsSummaryText(array $items): string
    {
        if ($items === []) {
            return 'Nu există produse în această comandă.';
        }

        $lines = [];
        foreach ($items as $item) {
            $name = trim((string) ($item['product_name'] ?? 'Produs'));
            if ($name === '') {
                $name = 'Produs';
            }
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $lineTotal = self::formatLei((float) ($item['line_total'] ?? 0));
            $lines[] = $name . ' x' . $qty . ' - ' . $lineTotal
                . (!empty($item['campanie_reducere']) ? ' (ofertă: −' . self::formatLei((float) $item['campanie_reducere']) . ')' : '');
        }

        return implode("\n", $lines);
    }

    private static function orderItemsSummaryRowsHtml(array $items, array $order = []): string
    {
        if ($items === []) {
            return '<p style="margin:0;color:#64748b;font-size:14px;line-height:1.5;">Nu există produse în această comandă.</p>';
        }

        // Aşezarea pe tabel, nu pe flexbox: Gmail păstrează `display:flex` dar
        // aruncă `justify-content` şi `gap`, iar denumirea ajungea lipită de
        // preţ. Tabelele sunt singurul lucru care se aşază la fel peste tot.
        $rows = '';
        foreach ($items as $item) {
            $name = trim((string) ($item['product_name'] ?? 'Produs'));
            if ($name === '') {
                $name = 'Produs';
            }
            $safeName = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $unitPrice = (float) ($item['unit_price'] ?? 0);
            $lineTotal = htmlspecialchars(self::formatLei((float) ($item['line_total'] ?? 0)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            $subtitlu = $unitPrice > 0
                ? $qty . ' × ' . htmlspecialchars(self::formatLei($unitPrice), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                : 'Cantitate: ' . $qty;
            // Oferta campaniei pe linie: prețul de dinainte al bucății și reducerea (totalul liniei e deja redus).
            if (!empty($item['campanie_reducere'])) {
                $subtitlu = $qty . ' × ' . htmlspecialchars(self::formatLei((float) ($item['campanie_pret_initial'] ?? 0)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                    . ' · ofertă: −' . htmlspecialchars(self::formatLei((float) $item['campanie_reducere']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }

            $rows .= '<tr>'
                . '<td style="padding:12px 0;border-bottom:1px solid #e5e7eb;color:#0f2532;'
                . 'font-size:16px;line-height:1.4;text-align:left;vertical-align:top;">'
                . '<span style="font-weight:700;">' . $safeName . '</span><br>'
                . '<span style="color:#5f7680;font-size:13px;">' . $subtitlu . '</span>'
                . '</td>'
                . '<td style="padding:12px 0 12px 14px;border-bottom:1px solid #e5e7eb;color:#0f2532;'
                . 'font-size:16px;font-weight:700;text-align:right;vertical-align:top;white-space:nowrap;">'
                . $lineTotal
                . '</td>'
                . '</tr>';
        }

        // Pluginul campanii: oferta campaniei a comenzii, sub produse (deja inclusă în prețurile lor), oricare ar fi șablonul
        // emailului; fără ofertă, tabelul e cel de dinainte.
        if ((float) ($order['campanie_reducere'] ?? 0) > 0) {
            $rows .= self::SEMN_OFERTA . '<tr>'
                . '<td style="padding:12px 0;border-bottom:1px solid #e5e7eb;color:#b45309;font-size:14px;line-height:1.4;text-align:left;">'
                . htmlspecialchars(trim((string) ($order['campanie_oferta'] ?? 'Oferta campaniei')), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . ' <span style="color:#5f7680;">(inclusă în prețuri)</span></td>'
                . '<td style="padding:12px 0 12px 14px;border-bottom:1px solid #e5e7eb;color:#b45309;font-size:14px;font-weight:700;'
                . 'text-align:right;white-space:nowrap;">−' . htmlspecialchars(self::formatLei((float) $order['campanie_reducere']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</td></tr>' . self::SEMN_OFERTA_SFARSIT;
        }
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"'
            . ' style="border-collapse:collapse;width:100%;">' . $rows . '</table>';
    }

    /**
     * Totalurile comenzii: produse, transport, reduceri, TVA inclus.
     *
     * TVA-ul îl arătăm doar când toate liniile au aceeaşi cotă şi preţurile o
     * includ — atunci cifra e exactă. Dacă în comandă se amestecă cote diferite,
     * scriem doar că preţurile includ TVA: mai bine fără cifră decât cu una
     * greşită într-un email care ajunge la client.
     */
    private static function orderTotalsRowsHtml(array $order, array $items): string
    {
        $total = (float) ($order['total'] ?? 0);
        if ($total <= 0 && $items === []) {
            return '';
        }

        $subtotal = (float) ($order['subtotal'] ?? 0);
        if ($subtotal <= 0) {
            $subtotal = array_sum(array_map(static fn ($i) => (float) ($i['line_total'] ?? 0), $items));
        }
        $transport = (float) ($order['shipping_cost'] ?? 0);
        $reducere = (float) ($order['discount_total'] ?? 0);
        $puncte = (float) ($order['loyalty_points_discount'] ?? 0);
        // Reducerea comercială pusă din Admin → Comenzi (după plasare) e scăzută din total; fără rândul ei, tabelul nu se mai
        // aduna la total (Produse − reduceri + transport ≠ Total) în emailurile trimise după ea (expedierea, livrarea).
        $comerciala = (float) ($order['manual_discount'] ?? 0);

        $rand = static function (string $eticheta, string $valoare, bool $tare = false, bool $liniePeste = false): string {
            $bord = $liniePeste ? 'border-top:1px solid #e5e7eb;' : '';
            $marime = $tare ? '19px' : '15px';
            $greutate = $tare ? '700' : '400';
            return '<tr>'
                . '<td style="padding:9px 0;' . $bord . 'color:#5f7680;font-size:' . $marime
                . ';line-height:1.4;text-align:left;">' . htmlspecialchars($eticheta, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</td>'
                . '<td style="padding:9px 0 9px 14px;' . $bord . 'color:#0f2532;font-size:' . $marime
                . ';font-weight:' . $greutate . ';line-height:1.4;text-align:right;white-space:nowrap;">'
                . htmlspecialchars($valoare, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</td>'
                . '</tr>';
        };

        $randuri = $rand('Produse', self::formatLei($subtotal));
        if ($reducere > 0) {
            $randuri .= $rand('Reducere', '−' . self::formatLei($reducere));
        }
        if ($puncte > 0) {
            $randuri .= $rand('Puncte de fidelitate', '−' . self::formatLei($puncte));
        }
        if ($comerciala > 0) {
            $randuri .= $rand('Reducere comercială', '−' . self::formatLei($comerciala));
        }
        $randuri .= $rand(
            'Transport',
            RidicarePersonala::esteComanda($order)
                ? 'Ridicare de la sediu'
                : ($transport > 0 ? self::formatLei($transport) : 'Gratuit')
        );
        $randuri .= $rand('Total', self::formatLei($total), true, true);

        $cota = self::cotaTvaUnica($items);
        if ($cota !== null && $cota > 0) {
            $tva = $total - ($total / (1 + ($cota / 100)));
            $randuri .= $rand(
                'din care TVA (' . rtrim(rtrim(number_format($cota, 2, ',', '.'), '0'), ',') . '%)',
                self::formatLei(round($tva, 2)),
            );
        } elseif ($items !== []) {
            $randuri .= '<tr><td colspan="2" style="padding:6px 0 0;color:#5f7680;font-size:13px;'
                . 'line-height:1.4;text-align:right;">Prețurile includ TVA.</td></tr>';
        }

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"'
            . ' style="border-collapse:collapse;width:100%;margin:6px 0 0;">' . $randuri . '</table>';
    }

    /**
     * Comanda de probă pentru emailurile de test din administrare.
     *
     * Trece prin aceiaşi randori ca o comandă adevărată, ca emailul de test să
     * arate exact ca cel primit de client. Înainte, ecranul de test avea propria
     * copie a aşezării, scrisă de mână, şi rămânea în urmă la fiecare schimbare.
     */
    public static function exempluComanda(): array
    {
        $items = [
            [
                'product_name' => 'Ulei Esențial de Lavandă',
                'quantity' => 2,
                'unit_price' => 89.00,
                'line_total' => 178.00,
                'vat_percent' => 21.0,
                'vat_included' => 1,
            ],
            [
                'product_name' => 'Cremă Hidratantă cu Aloe',
                'quantity' => 1,
                'unit_price' => 125.00,
                'line_total' => 125.00,
                'vat_percent' => 21.0,
                'vat_included' => 1,
            ],
        ];
        $order = [
            'subtotal' => 303.00,
            'shipping_cost' => 19.00,
            'discount_total' => 0.0,
            'loyalty_points_discount' => 0.0,
            'total' => 322.00,
        ];

        return [
            'order_summary' => self::orderItemsSummaryText($items),
            'order_items_html' => self::orderItemsSummaryRowsHtml($items),
            'order_totals_html' => self::orderTotalsRowsHtml($order, $items),
            'order_total' => self::formatLei((float) $order['total']),
            'cart_summary' => self::orderItemsSummaryText($items),
            'cart_items_html' => self::orderItemsSummaryRowsHtml($items),
            'cart_total' => self::formatLei((float) $order['subtotal']),
            // Rambursarea (pista I): exemplul șablonului „Comandă rambursată”.
            'refund_amount' => self::formatLei(50.0),
            'refund_total' => self::formatLei(50.0),
        ];
    }

    /** Caseta fișierelor din exemplul șablonului „Fișierele comenzii” (doar pentru el: celelalte exemple rămân cum erau). */
    public static function exempluDescarcari(): string
    {
        return \App\Support\Descarcari\Permisiuni::htmlEmail([['nume' => 'Ghidul de probă.pdf', 'produs' => 'Produs de probă',
            'link' => \App\Support\AppUrl::absolut('/'), 'ramase' => 3, 'expira' => date('Y-m-d H:i:s', time() + 30 * 86400)]]);
    }

    /** Cota comună a liniilor, sau null dacă se amestecă ori nu e inclusă în preţ. */
    private static function cotaTvaUnica(array $items): ?float
    {
        $cota = null;
        foreach ($items as $item) {
            if (!empty($item['cadou'])) {
                continue;
            }
            if (((int) ($item['vat_included'] ?? 1)) !== 1) {
                return null;
            }
            $a = round((float) ($item['vat_percent'] ?? 0), 2);
            if ($a <= 0) {
                return null;
            }
            if ($cota === null) {
                $cota = $a;
                continue;
            }
            if (abs($cota - $a) > 0.001) {
                return null;
            }
        }

        return $cota;
    }

    private static function formatLei(float $amount): string
    {
        return number_format($amount, 2, ',', '.') . ' lei';
    }

    public static function touchCartAbandonment(PDO $db, string $sessionId, array $payload): void
    {
        $sessionId = trim($sessionId);
        if ($sessionId === '') {
            return;
        }

        self::ensureSchema($db);
        $email = trim((string) ($payload['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $email = '';
        }

        $name = trim((string) ($payload['customer_name'] ?? ''));
        $snapshot = trim((string) ($payload['cart_snapshot'] ?? ''));
        $now = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');

        $stmt = $db->prepare(
            'INSERT INTO cart_abandonments (session_id, email, customer_name, cart_snapshot, last_seen_at)
             VALUES (:session_id, :email, :customer_name, :cart_snapshot, :last_seen_at)
             ON DUPLICATE KEY UPDATE
                email = CASE WHEN VALUES(email) <> "" THEN VALUES(email) ELSE email END,
                customer_name = CASE WHEN VALUES(customer_name) <> "" THEN VALUES(customer_name) ELSE customer_name END,
                cart_snapshot = VALUES(cart_snapshot),
                last_seen_at = VALUES(last_seen_at)'
        );
        $stmt->execute([
            'session_id' => $sessionId,
            'email' => $email,
            'customer_name' => $name,
            'cart_snapshot' => $snapshot,
            'last_seen_at' => $now,
        ]);
    }

    public static function markCartConverted(PDO $db, string $sessionId): void
    {
        $sessionId = trim($sessionId);
        if ($sessionId === '') {
            return;
        }

        self::ensureSchema($db);
        $stmt = $db->prepare(
            'UPDATE cart_abandonments
             SET converted_at = NOW()
             WHERE session_id = :session_id AND converted_at IS NULL'
        );
        $stmt->execute(['session_id' => $sessionId]);
    }

    public static function sendDueAbandonedCartEmails(PDO $db, array $settings, int $limit = 100): array
    {
        self::ensureSchema($db);

        if (!OrderMailer::isTemplateActive('abandoned_cart', $settings)) {
            return ['sent' => 0, 'failed' => 0, 'total' => 0];
        }

        // O singură rulare odată (lacăt GET_LOCK pe bază, ca la campanii): două rulări suprapuse ale cronului (una lentă, cu
        // serverul de email care răspunde greu, și următoarea) citeau aceleași coșuri, deci emailul pleca de două ori (și lua
        // două locuri din limita zilnică a SMTP-ului), iar un coș care eșuează trecea de INCERCARI_COS_ABANDONAT încercări.
        // A doua rulare iese fără să atingă nimic (`ocupat`); coșurile ei pleacă la rularea următoare.
        if (!self::iaLacatCos($db)) {
            return ['sent' => 0, 'failed' => 0, 'total' => 0, 'limita_zilnica' => false, 'ocupat' => true];
        }
        try {
            return self::trimiteCosuriScadente($db, $settings, $limit);
        } finally {
            self::elibereazaLacatCos($db);
        }
    }

    /** Numele lacătului cronului de coș abandonat, pe baza de date (mai multe site-uri pot împărți serverul MySQL). */
    private const LACAT_COS = "CONCAT('cos_abandonat:', MD5(DATABASE()))";

    private static function iaLacatCos(PDO $db): bool
    {
        try {
            return (int) $db->query('SELECT GET_LOCK(' . self::LACAT_COS . ', 0)')->fetchColumn() === 1;
        } catch (Throwable) {
            // Fără GET_LOCK pe server: ca înainte, fără lacăt.
            return true;
        }
    }

    private static function elibereazaLacatCos(PDO $db): void
    {
        try {
            $db->query('SELECT RELEASE_LOCK(' . self::LACAT_COS . ')');
        } catch (Throwable) {
        }
    }

    /** Trimiterea propriu-zisă, sub lacătul lui sendDueAbandonedCartEmails. */
    private static function trimiteCosuriScadente(PDO $db, array $settings, int $limit): array
    {
        $minutes = (int) ($settings['email_abandoned_after_minutes'] ?? 60);
        if ($minutes <= 0) {
            $minutes = 60;
        }

        $limit = max(1, min(1000, $limit));
        $thresholdAt = (new DateTimeImmutable('now'))->modify("-{$minutes} minutes")->format('Y-m-d H:i:s');

        // Plasă de siguranță peste marcajul de conversie: dacă pe adresa asta
        // există o comandă plasată după ce a început coșul, clientul a cumpărat
        // — indiferent dacă s-a mai întors pe site după plată sau dacă marcajul
        // s-a pierdut. Fără verificarea asta, cine plătea cu cardul și închidea
        // pagina primea „ați uitat produse în coș".
        //
        // Verificarea „comandă după începerea coșului" nu era însă de ajuns:
        // clientul care comandă, plătește și se mai întoarce pe site pornește un
        // coș NOU, ulterior comenzii. Pentru acel coș nu există nicio comandă mai
        // nouă, așa că emailul pleca — exact la oamenii care tocmai cumpăraseră,
        // iar ei sunau să întrebe ce n-a mers. De aceea fereastra se lărgește la
        // ultimele zile: o adresă care a comandat de curând nu primește
        // „ați uitat produse în coș", oricând ar fi început coșul.
        // Fără emailuri duble (pluginul automatizari, 26 nov 2026): cu o automatizare „Coș abandonat” activă, coșurile
        // abonaților activi sunt ale ei, iar aici rămân doar ceilalți. Fără ea, interogarea e cea de dinainte.
        $faraAbonati = Automatizari\Declansatoare::preiaCosurileAbonatilor($db)
            ? ' AND NOT EXISTS (SELECT 1 FROM newsletter_subscribers ns WHERE ns.email = ca.email AND ns.status = "active")'
            : '';
        // Un email care eșuează (adresa refuzată de server) se reîncearcă la rulările următoare, de cel mult
        // INCERCARI_COS_ABANDONAT ori în total; apoi coșul rămâne cu eroarea lui și nu se mai ia (altfel ar consuma un loc din
        // limita zilnică a SMTP-ului la fiecare rulare). Fără coloană (migrarea magazin/0084 nerulată): ca înainte.
        $cuIncercari = self::areIncercariCos($db);
        $stmt = $db->prepare(
            'SELECT ca.id, ca.session_id, ca.email, ca.customer_name, ca.cart_snapshot
             FROM cart_abandonments ca
             WHERE ca.converted_at IS NULL' . $faraAbonati . '
               AND ca.abandoned_email_sent_at IS NULL' . ($cuIncercari ? '
               AND ca.abandoned_email_attempts < ' . self::INCERCARI_COS_ABANDONAT : '') . '
               AND ca.email IS NOT NULL
               AND ca.email <> ""
               AND ca.last_seen_at <= :threshold_at
               AND NOT EXISTS (
                   SELECT 1 FROM orders o
                   WHERE o.billing_email = ca.email
                     AND o.deleted_at IS NULL
                     AND o.status NOT IN ("cancelled", "failed", "refunded")
                     AND o.created_at >= LEAST(ca.created_at, NOW() - INTERVAL 7 DAY)
               )
             ORDER BY ca.last_seen_at ASC
             LIMIT :limit'
        );
        $stmt->bindValue(':threshold_at', $thresholdAt);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $sent = 0;
        $failed = 0;
        $limitaZilnica = false;
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $to = trim((string) ($row['email'] ?? ''));
            if ($id <= 0 || $to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            $recipients = OrderMailer::resolveTemplateRecipients('abandoned_cart', $settings, $to);
            if ($recipients === []) {
                continue;
            }
            // Limita zilnică a SMTP-ului (App\Support\LimitaSmtp): un email în masă, deci locurile tuturor destinatarilor se
            // rezervă înainte. Fără ele, coșul acesta și cele de după rămân neatinse și pleacă a doua zi (nimic marcat).
            if (LimitaSmtp::rezerva($db, $settings, count($recipients)) === false) {
                $limitaZilnica = true;
                break;
            }

            $sentAtLeastOne = false;
            $lastSubject = '';
            $lastError = null;
            foreach ($recipients as $recipient) {
                try {
                    $mail = OrderMailer::sendTemplate('abandoned_cart', [
                        'to' => $recipient,
                        'customer_name' => trim((string) ($row['customer_name'] ?? '')) ?: 'Client',
                        'customer_email' => $to,
                        'order_number' => '',
                        'awb' => '',
                        'tracking_url' => '',
                        'cart_summary' => trim((string) ($row['cart_snapshot'] ?? '')),
                        'order_action_url' => '/cos',
                        'cart_action_url' => '/cos',
                    ], $settings, $db, [
                        'source' => 'abandoned_cart_automation',
                        'meta' => [
                            'cart_abandonment_id' => $id,
                            'session_id' => (string) ($row['session_id'] ?? ''),
                            'recipient_mode' => OrderMailer::templateRecipientMode('abandoned_cart', $settings),
                        ],
                        LimitaSmtp::REZERVAT => true,
                    ]);
                    $lastSubject = (string) ($mail['subject'] ?? '');
                    $sentAtLeastOne = true;
                } catch (RuntimeException $exception) {
                    $lastError = $exception;
                }
            }

            if ($sentAtLeastOne) {
                $ok = $db->prepare(
                    'UPDATE cart_abandonments
                     SET abandoned_email_sent_at = NOW(),
                         abandoned_email_error = NULL
                     WHERE id = :id'
                );
                $ok->execute(['id' => $id]);

                $log = $db->prepare(
                    'INSERT INTO email_logs (order_id, email_type, recipient, subject, status, error_message, sent_at)
                     VALUES (NULL, :email_type, :recipient, :subject, :status, NULL, NOW())'
                );
                $log->execute([
                    'email_type' => 'abandoned_cart',
                    'recipient' => implode(', ', $recipients),
                    'subject' => $lastSubject,
                    'status' => 'sent',
                ]);
                $sent++;
                continue;
            }

            $errorMessage = $lastError instanceof RuntimeException ? $lastError->getMessage() : 'Nu am putut trimite emailul.';
            try {
                $fail = $db->prepare(
                    'UPDATE cart_abandonments
                     SET abandoned_email_error = :error' . ($cuIncercari ? ',
                         abandoned_email_attempts = abandoned_email_attempts + 1' : '') . '
                     WHERE id = :id'
                );
                $fail->execute([
                    'error' => substr($errorMessage, 0, 1000),
                    'id' => $id,
                ]);
            } catch (Throwable) {
            }
            $failed++;
        }

        return ['sent' => $sent, 'failed' => $failed, 'total' => count($rows), 'limita_zilnica' => $limitaZilnica];
    }

    /** Coloana încercărilor emailului de coș abandonat (migrarea magazin/0084) există pe bază? */
    private static function areIncercariCos(PDO $db): bool
    {
        try {
            $stmt = $db->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cart_abandonments' AND COLUMN_NAME = 'abandoned_email_attempts'"
            );
            return $stmt !== false && (int) $stmt->fetchColumn() === 1;
        } catch (Throwable) {
            return false;
        }
    }

    private static function isOrderTemplateAlreadySent(PDO $db, int $orderId, string $templateType): bool
    {
        $stmt = $db->prepare(
            'SELECT status
             FROM email_logs
             WHERE order_id = :order_id AND email_type = :email_type
             LIMIT 1'
        );
        $stmt->execute([
            'order_id' => $orderId,
            'email_type' => $templateType,
        ]);
        $status = $stmt->fetchColumn();
        return $status !== false && (string) $status === 'sent';
    }

    private static function writeOrderEmailLog(
        PDO $db,
        int $orderId,
        string $templateType,
        string $recipient,
        string $subject,
        string $status,
        ?string $error
    ): void {
        $stmt = $db->prepare(
            'INSERT INTO email_logs (order_id, email_type, recipient, subject, status, error_message, sent_at)
             VALUES (:order_id, :email_type, :recipient, :subject, :status, :error_message, :sent_at)
             ON DUPLICATE KEY UPDATE
                recipient = VALUES(recipient),
                subject = VALUES(subject),
                status = VALUES(status),
                error_message = VALUES(error_message),
                sent_at = VALUES(sent_at)'
        );

        $stmt->execute([
            'order_id' => $orderId,
            'email_type' => $templateType,
            'recipient' => substr($recipient, 0, 190),
            'subject' => substr($subject, 0, 255),
            'status' => $status === 'sent' ? 'sent' : 'error',
            'error_message' => $error !== null ? substr($error, 0, 1000) : null,
            'sent_at' => $status === 'sent' ? (new DateTimeImmutable('now'))->format('Y-m-d H:i:s') : null,
        ]);
    }
}
