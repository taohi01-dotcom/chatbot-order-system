<?php
/**
 * Plugin Name: AI Chatbot Order System
 * Description: Ermöglicht Bestellungen über den AI Engine Chatbot mit Bestätigungslink-System
 * Version: 1.0.0
 * Author: Entregamos Bebidas
 * Text Domain: chatbot-order-system
 * Requires Plugins: woocommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

class Chatbot_Order_System {

    const ORDER_META_KEY = '_chatbot_order';
    const CONFIRMATION_TOKEN_META = '_chatbot_confirmation_token';
    const CONFIRMATION_EXPIRY_META = '_chatbot_confirmation_expiry';
    const REMINDER_SENT_META = '_chatbot_reminder_sent';

    private static $instance = null;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Nur laden wenn WooCommerce und AI Engine aktiv sind
        add_action('plugins_loaded', [$this, 'init']);
    }

    public function init() {
        if (!class_exists('WooCommerce') || !class_exists('Meow_MWAI_Core')) {
            return;
        }

        // AI Engine Functions registrieren
        add_filter('mwai_functions_list', [$this, 'register_functions']);
        add_filter('mwai_ai_feedback', [$this, 'handle_function_calls'], 10, 2);

        // Bestätigungslink Handler
        add_action('init', [$this, 'handle_confirmation_link']);

        // Cron Jobs für Erinnerungen und Auto-Stornierung
        add_action('wp', [$this, 'schedule_cron_events']);
        add_action('chatbot_order_check_reminders', [$this, 'send_reminders']);
        add_action('chatbot_order_check_cancellations', [$this, 'auto_cancel_expired']);

        // Admin-Spalte für Chatbot-Bestellungen
        add_filter('manage_woocommerce_page_wc-orders_columns', [$this, 'add_order_column']);
        add_action('manage_woocommerce_page_wc-orders_custom_column', [$this, 'render_order_column'], 10, 2);
    }

    /**
     * Registriere AI Engine Funktionen
     */
    public function register_functions($functions) {
        // Funktion: Produkte suchen
        $functions[] = Meow_MWAI_Query_Function::fromJson([
            'id' => 'search_products',
            'type' => 'manual',
            'name' => 'searchProducts',
            'desc' => 'Sucht Produkte im Shop nach Name oder Kategorie. Gibt Produktdetails zurück.',
            'args' => [
                [
                    'name' => 'search_term',
                    'type' => 'string',
                    'required' => true,
                    'desc' => 'Suchbegriff für Produktname, SKU oder Kategorie'
                ],
                [
                    'name' => 'limit',
                    'type' => 'integer',
                    'required' => false,
                    'desc' => 'Maximale Anzahl Ergebnisse (Standard: 10)'
                ]
            ]
        ]);

        // Funktion: Bestellung erstellen
        $functions[] = Meow_MWAI_Query_Function::fromJson([
            'id' => 'create_chatbot_order',
            'type' => 'manual',
            'name' => 'createOrder',
            'desc' => 'Erstellt eine neue WooCommerce-Bestellung. Der Kunde erhält einen Bestätigungslink per E-Mail.',
            'args' => [
                [
                    'name' => 'customer_email',
                    'type' => 'string',
                    'required' => true,
                    'desc' => 'E-Mail-Adresse des Kunden'
                ],
                [
                    'name' => 'customer_name',
                    'type' => 'string',
                    'required' => true,
                    'desc' => 'Vollständiger Name des Kunden'
                ],
                [
                    'name' => 'customer_phone',
                    'type' => 'string',
                    'required' => false,
                    'desc' => 'Telefonnummer des Kunden'
                ],
                [
                    'name' => 'delivery_address',
                    'type' => 'string',
                    'required' => true,
                    'desc' => 'Vollständige Lieferadresse'
                ],
                [
                    'name' => 'delivery_city',
                    'type' => 'string',
                    'required' => true,
                    'desc' => 'Stadt für die Lieferung'
                ],
                [
                    'name' => 'delivery_postcode',
                    'type' => 'string',
                    'required' => true,
                    'desc' => 'Postleitzahl'
                ],
                [
                    'name' => 'products',
                    'type' => 'array',
                    'required' => true,
                    'desc' => 'Array von Produkten mit product_id und quantity'
                ],
                [
                    'name' => 'delivery_date',
                    'type' => 'string',
                    'required' => false,
                    'desc' => 'Gewünschtes Lieferdatum (Format: YYYY-MM-DD)'
                ],
                [
                    'name' => 'delivery_time',
                    'type' => 'string',
                    'required' => false,
                    'desc' => 'Gewünschte Lieferzeit (z.B. "10:00-12:00")'
                ],
                [
                    'name' => 'order_notes',
                    'type' => 'string',
                    'required' => false,
                    'desc' => 'Zusätzliche Bestellnotizen'
                ]
            ]
        ]);

        // Funktion: Bestellstatus prüfen
        $functions[] = Meow_MWAI_Query_Function::fromJson([
            'id' => 'check_order_status',
            'type' => 'manual',
            'name' => 'checkOrderStatus',
            'desc' => 'Prüft den Status einer bestehenden Bestellung.',
            'args' => [
                [
                    'name' => 'order_id',
                    'type' => 'integer',
                    'required' => false,
                    'desc' => 'Bestellnummer'
                ],
                [
                    'name' => 'customer_email',
                    'type' => 'string',
                    'required' => false,
                    'desc' => 'E-Mail des Kunden zum Suchen der letzten Bestellung'
                ]
            ]
        ]);

        // Funktion: Lieferzeiten abrufen
        $functions[] = Meow_MWAI_Query_Function::fromJson([
            'id' => 'get_delivery_slots',
            'type' => 'manual',
            'name' => 'getDeliverySlots',
            'desc' => 'Ruft verfügbare Lieferzeiten für ein bestimmtes Datum ab.',
            'args' => [
                [
                    'name' => 'date',
                    'type' => 'string',
                    'required' => true,
                    'desc' => 'Datum für Lieferzeitabfrage (Format: YYYY-MM-DD)'
                ],
                [
                    'name' => 'postcode',
                    'type' => 'string',
                    'required' => false,
                    'desc' => 'Postleitzahl für gebietsspezifische Lieferzeiten'
                ]
            ]
        ]);

        return $functions;
    }

    /**
     * Handle Function Calls
     */
    public function handle_function_calls($value, $needFeedback) {
        if (!isset($needFeedback['function'])) {
            return $value;
        }

        $function = $needFeedback['function'];
        $args = $needFeedback['args'] ?? [];

        switch ($function->id) {
            case 'search_products':
                return $this->search_products($args);

            case 'create_chatbot_order':
                return $this->create_order($args);

            case 'check_order_status':
                return $this->check_order_status($args);

            case 'get_delivery_slots':
                return $this->get_delivery_slots($args);
        }

        return $value;
    }

    /**
     * Produkte suchen
     */
    private function search_products($args) {
        $search_term = sanitize_text_field($args['search_term'] ?? '');
        $limit = intval($args['limit'] ?? 10);

        if (empty($search_term)) {
            return json_encode(['error' => 'Suchbegriff erforderlich']);
        }

        $query_args = [
            'post_type' => 'product',
            'post_status' => 'publish',
            's' => $search_term,
            'posts_per_page' => $limit,
        ];

        $products = new WP_Query($query_args);
        $results = [];

        if ($products->have_posts()) {
            while ($products->have_posts()) {
                $products->the_post();
                $product = wc_get_product(get_the_ID());

                if (!$product || !$product->is_in_stock()) {
                    continue;
                }

                $results[] = [
                    'id' => $product->get_id(),
                    'name' => $product->get_name(),
                    'price' => wc_price($product->get_price()),
                    'price_raw' => $product->get_price(),
                    'sku' => $product->get_sku(),
                    'stock_status' => $product->get_stock_status(),
                    'description' => wp_trim_words($product->get_short_description(), 20),
                    'categories' => wp_get_post_terms($product->get_id(), 'product_cat', ['fields' => 'names']),
                ];
            }
            wp_reset_postdata();
        }

        if (empty($results)) {
            return json_encode([
                'message' => 'Keine Produkte gefunden für: ' . $search_term,
                'suggestion' => 'Versuchen Sie einen anderen Suchbegriff oder fragen Sie nach verfügbaren Kategorien.'
            ]);
        }

        return json_encode([
            'found' => count($results),
            'products' => $results
        ]);
    }

    /**
     * Bestellung erstellen
     */
    private function create_order($args) {
        // Validierung
        $required = ['customer_email', 'customer_name', 'delivery_address', 'delivery_city', 'delivery_postcode', 'products'];
        foreach ($required as $field) {
            if (empty($args[$field])) {
                return json_encode(['error' => "Feld '$field' ist erforderlich."]);
            }
        }

        $email = sanitize_email($args['customer_email']);
        if (!is_email($email)) {
            return json_encode(['error' => 'Ungültige E-Mail-Adresse.']);
        }

        $products = $args['products'];
        if (!is_array($products) || empty($products)) {
            return json_encode(['error' => 'Mindestens ein Produkt erforderlich.']);
        }

        try {
            // Bestellung erstellen
            $order = wc_create_order();

            // Kundenadresse setzen
            $address = [
                'first_name' => sanitize_text_field(explode(' ', $args['customer_name'])[0]),
                'last_name' => sanitize_text_field(implode(' ', array_slice(explode(' ', $args['customer_name']), 1))),
                'email' => $email,
                'phone' => sanitize_text_field($args['customer_phone'] ?? ''),
                'address_1' => sanitize_text_field($args['delivery_address']),
                'city' => sanitize_text_field($args['delivery_city']),
                'postcode' => sanitize_text_field($args['delivery_postcode']),
                'country' => 'ES',
            ];

            $order->set_address($address, 'billing');
            $order->set_address($address, 'shipping');

            // Produkte hinzufügen
            $total = 0;
            $product_list = [];

            foreach ($products as $item) {
                $product_id = intval($item['product_id'] ?? $item['id'] ?? 0);
                $quantity = intval($item['quantity'] ?? $item['qty'] ?? 1);

                if ($product_id <= 0) {
                    continue;
                }

                $product = wc_get_product($product_id);
                if (!$product) {
                    continue;
                }

                $order->add_product($product, $quantity);
                $total += $product->get_price() * $quantity;
                $product_list[] = $product->get_name() . ' x ' . $quantity;
            }

            if (empty($product_list)) {
                $order->delete(true);
                return json_encode(['error' => 'Keine gültigen Produkte in der Bestellung.']);
            }

            // Lieferdatum als Meta speichern
            if (!empty($args['delivery_date'])) {
                $order->update_meta_data('_delivery_date', sanitize_text_field($args['delivery_date']));
            }
            if (!empty($args['delivery_time'])) {
                $order->update_meta_data('_delivery_time', sanitize_text_field($args['delivery_time']));
            }

            // Bestellnotizen
            if (!empty($args['order_notes'])) {
                $order->add_order_note(
                    'Kundennotiz (via Chatbot): ' . sanitize_textarea_field($args['order_notes']),
                    true
                );
            }

            // Bestätigungstoken generieren
            $token = wp_generate_password(32, false);
            $expiry = time() + (48 * 60 * 60); // 48 Stunden

            $order->update_meta_data(self::ORDER_META_KEY, true);
            $order->update_meta_data(self::CONFIRMATION_TOKEN_META, $token);
            $order->update_meta_data(self::CONFIRMATION_EXPIRY_META, $expiry);

            // Status auf "Wartet auf Bestätigung" setzen
            $order->set_status('pending', 'Bestellung via Chatbot erstellt. Wartet auf Bestätigung.');
            $order->set_payment_method('cod'); // Cash on Delivery als Standard
            $order->set_payment_method_title('Barzahlung bei Lieferung');

            $order->calculate_totals();
            $order->save();

            // Bestätigungsmail senden
            $this->send_confirmation_email($order, $token);

            return json_encode([
                'success' => true,
                'order_id' => $order->get_id(),
                'order_number' => $order->get_order_number(),
                'total' => wc_price($order->get_total()),
                'products' => $product_list,
                'message' => sprintf(
                    'Bestellung #%s wurde erstellt! Eine Bestätigungs-E-Mail wurde an %s gesendet. Bitte bestätigen Sie die Bestellung innerhalb von 48 Stunden über den Link in der E-Mail.',
                    $order->get_order_number(),
                    $email
                ),
                'confirmation_required' => true,
                'expiry_hours' => 48
            ]);

        } catch (Exception $e) {
            return json_encode(['error' => 'Fehler beim Erstellen der Bestellung: ' . $e->getMessage()]);
        }
    }

    /**
     * Bestellstatus prüfen
     */
    private function check_order_status($args) {
        $order_id = intval($args['order_id'] ?? 0);
        $email = sanitize_email($args['customer_email'] ?? '');

        $order = null;

        if ($order_id > 0) {
            $order = wc_get_order($order_id);
        } elseif (!empty($email)) {
            // Letzte Bestellung des Kunden finden
            $orders = wc_get_orders([
                'billing_email' => $email,
                'limit' => 1,
                'orderby' => 'date',
                'order' => 'DESC',
            ]);
            $order = !empty($orders) ? $orders[0] : null;
        }

        if (!$order) {
            return json_encode(['error' => 'Bestellung nicht gefunden.']);
        }

        $is_chatbot_order = $order->get_meta(self::ORDER_META_KEY);
        $status_labels = wc_get_order_statuses();

        $result = [
            'order_id' => $order->get_id(),
            'order_number' => $order->get_order_number(),
            'status' => $status_labels['wc-' . $order->get_status()] ?? $order->get_status(),
            'total' => wc_price($order->get_total()),
            'date' => $order->get_date_created()->format('d.m.Y H:i'),
            'items' => [],
        ];

        foreach ($order->get_items() as $item) {
            $result['items'][] = $item->get_name() . ' x ' . $item->get_quantity();
        }

        if ($is_chatbot_order && $order->get_status() === 'pending') {
            $expiry = $order->get_meta(self::CONFIRMATION_EXPIRY_META);
            if ($expiry && $expiry > time()) {
                $hours_left = round(($expiry - time()) / 3600, 1);
                $result['confirmation_pending'] = true;
                $result['hours_until_expiry'] = $hours_left;
                $result['message'] = sprintf(
                    'Diese Bestellung wartet noch auf Ihre Bestätigung. Sie haben noch %s Stunden Zeit, den Bestätigungslink in der E-Mail anzuklicken.',
                    $hours_left
                );
            }
        }

        return json_encode($result);
    }

    /**
     * Lieferzeiten abrufen
     */
    private function get_delivery_slots($args) {
        $date = sanitize_text_field($args['date'] ?? '');

        if (empty($date)) {
            return json_encode(['error' => 'Datum erforderlich.']);
        }

        // Datum validieren
        $timestamp = strtotime($date);
        if (!$timestamp || $timestamp < strtotime('today')) {
            return json_encode(['error' => 'Ungültiges Datum. Bitte ein zukünftiges Datum angeben.']);
        }

        $day_of_week = date('N', $timestamp);

        // Standard-Lieferzeiten (anpassbar)
        $default_slots = [
            '09:00-11:00',
            '11:00-13:00',
            '13:00-15:00',
            '15:00-17:00',
            '17:00-19:00',
        ];

        // Wochenend-Check
        if ($day_of_week >= 6) {
            return json_encode([
                'date' => date('d.m.Y', $timestamp),
                'day' => date('l', $timestamp),
                'slots' => [],
                'message' => 'Am Wochenende liefern wir nicht. Bitte wählen Sie einen Wochentag.'
            ]);
        }

        return json_encode([
            'date' => date('d.m.Y', $timestamp),
            'day' => date('l', $timestamp),
            'slots' => $default_slots,
            'message' => 'Verfügbare Lieferzeiten für ' . date('d.m.Y', $timestamp)
        ]);
    }

    /**
     * Bestätigungsmail senden
     */
    private function send_confirmation_email($order, $token) {
        $confirmation_url = add_query_arg([
            'confirm_chatbot_order' => $order->get_id(),
            'token' => $token
        ], home_url());

        $to = $order->get_billing_email();
        $subject = sprintf('Bitte bestätigen Sie Ihre Bestellung #%s', $order->get_order_number());

        $items_list = '';
        foreach ($order->get_items() as $item) {
            $items_list .= sprintf("- %s x %d\n", $item->get_name(), $item->get_quantity());
        }

        $message = sprintf(
            "Hallo %s,\n\n" .
            "Sie haben soeben eine Bestellung über unseren Chatbot aufgegeben.\n\n" .
            "Bestellnummer: #%s\n" .
            "Bestellwert: %s\n\n" .
            "Bestellte Produkte:\n%s\n" .
            "WICHTIG: Bitte bestätigen Sie Ihre Bestellung innerhalb von 48 Stunden:\n\n" .
            "%s\n\n" .
            "Ohne Bestätigung wird die Bestellung automatisch storniert.\n\n" .
            "Nach 24 Stunden erhalten Sie eine Erinnerungs-E-Mail, falls Sie noch nicht bestätigt haben.\n\n" .
            "Mit freundlichen Grüßen,\n" .
            "Ihr %s Team",
            $order->get_billing_first_name(),
            $order->get_order_number(),
            wc_price($order->get_total()),
            $items_list,
            $confirmation_url,
            get_bloginfo('name')
        );

        $headers = ['Content-Type: text/plain; charset=UTF-8'];

        wp_mail($to, $subject, $message, $headers);
    }

    /**
     * Bestätigungslink verarbeiten
     */
    public function handle_confirmation_link() {
        if (!isset($_GET['confirm_chatbot_order']) || !isset($_GET['token'])) {
            return;
        }

        $order_id = intval($_GET['confirm_chatbot_order']);
        $token = sanitize_text_field($_GET['token']);

        $order = wc_get_order($order_id);

        if (!$order) {
            wp_die('Bestellung nicht gefunden.', 'Fehler', ['response' => 404]);
        }

        $stored_token = $order->get_meta(self::CONFIRMATION_TOKEN_META);
        $expiry = $order->get_meta(self::CONFIRMATION_EXPIRY_META);

        if ($stored_token !== $token) {
            wp_die('Ungültiger Bestätigungslink.', 'Fehler', ['response' => 403]);
        }

        if ($expiry && time() > $expiry) {
            wp_die('Der Bestätigungslink ist abgelaufen. Die Bestellung wurde möglicherweise bereits storniert.', 'Abgelaufen', ['response' => 410]);
        }

        if ($order->get_status() !== 'pending') {
            wp_redirect($order->get_checkout_order_received_url());
            exit;
        }

        // Bestellung bestätigen
        $order->set_status('processing', 'Bestellung vom Kunden via Bestätigungslink bestätigt.');
        $order->delete_meta_data(self::CONFIRMATION_TOKEN_META);
        $order->delete_meta_data(self::CONFIRMATION_EXPIRY_META);
        $order->save();

        // Standard WooCommerce Bestellbestätigungs-E-Mail senden
        WC()->mailer()->get_emails()['WC_Email_New_Order']->trigger($order_id);
        WC()->mailer()->get_emails()['WC_Email_Customer_Processing_Order']->trigger($order_id);

        // Weiterleitung zur Dankeseite
        wp_redirect($order->get_checkout_order_received_url());
        exit;
    }

    /**
     * Cron Events planen
     */
    public function schedule_cron_events() {
        if (!wp_next_scheduled('chatbot_order_check_reminders')) {
            wp_schedule_event(time(), 'hourly', 'chatbot_order_check_reminders');
        }
        if (!wp_next_scheduled('chatbot_order_check_cancellations')) {
            wp_schedule_event(time(), 'hourly', 'chatbot_order_check_cancellations');
        }
    }

    /**
     * Erinnerungen nach 24h senden
     */
    public function send_reminders() {
        $orders = wc_get_orders([
            'status' => 'pending',
            'meta_key' => self::ORDER_META_KEY,
            'meta_value' => true,
            'limit' => -1,
        ]);

        foreach ($orders as $order) {
            $expiry = $order->get_meta(self::CONFIRMATION_EXPIRY_META);
            $reminder_sent = $order->get_meta(self::REMINDER_SENT_META);

            if ($reminder_sent || !$expiry) {
                continue;
            }

            // Nach 24h Erinnerung senden (wenn noch 24h übrig)
            $hours_left = ($expiry - time()) / 3600;

            if ($hours_left <= 24 && $hours_left > 0) {
                $this->send_reminder_email($order);
                $order->update_meta_data(self::REMINDER_SENT_META, true);
                $order->save();
            }
        }
    }

    /**
     * Erinnerungs-E-Mail senden
     */
    private function send_reminder_email($order) {
        $token = $order->get_meta(self::CONFIRMATION_TOKEN_META);
        $expiry = $order->get_meta(self::CONFIRMATION_EXPIRY_META);

        $confirmation_url = add_query_arg([
            'confirm_chatbot_order' => $order->get_id(),
            'token' => $token
        ], home_url());

        $hours_left = round(($expiry - time()) / 3600, 1);

        $to = $order->get_billing_email();
        $subject = sprintf('ERINNERUNG: Bestellung #%s wartet auf Bestätigung', $order->get_order_number());

        $message = sprintf(
            "Hallo %s,\n\n" .
            "Dies ist eine freundliche Erinnerung: Ihre Bestellung #%s wartet noch auf Bestätigung.\n\n" .
            "Sie haben noch ca. %s Stunden Zeit, um die Bestellung zu bestätigen.\n\n" .
            "Bestätigen Sie jetzt:\n%s\n\n" .
            "Falls Sie die Bestellung nicht mehr wünschen, brauchen Sie nichts zu tun - " .
            "sie wird automatisch storniert.\n\n" .
            "Mit freundlichen Grüßen,\n" .
            "Ihr %s Team",
            $order->get_billing_first_name(),
            $order->get_order_number(),
            $hours_left,
            $confirmation_url,
            get_bloginfo('name')
        );

        $headers = ['Content-Type: text/plain; charset=UTF-8'];

        wp_mail($to, $subject, $message, $headers);

        $order->add_order_note('24h-Erinnerungs-E-Mail gesendet.');
    }

    /**
     * Abgelaufene Bestellungen stornieren
     */
    public function auto_cancel_expired() {
        $orders = wc_get_orders([
            'status' => 'pending',
            'meta_key' => self::ORDER_META_KEY,
            'meta_value' => true,
            'limit' => -1,
        ]);

        foreach ($orders as $order) {
            $expiry = $order->get_meta(self::CONFIRMATION_EXPIRY_META);

            if (!$expiry || time() < $expiry) {
                continue;
            }

            // Bestellung stornieren
            $order->set_status('cancelled', 'Automatisch storniert: Bestätigungslink nicht innerhalb von 48 Stunden verwendet.');
            $order->save();

            // Stornierungsmail senden
            $this->send_cancellation_email($order);
        }
    }

    /**
     * Stornierungsmail senden
     */
    private function send_cancellation_email($order) {
        $to = $order->get_billing_email();
        $subject = sprintf('Bestellung #%s wurde storniert', $order->get_order_number());

        $message = sprintf(
            "Hallo %s,\n\n" .
            "Ihre Bestellung #%s wurde automatisch storniert, da sie nicht innerhalb " .
            "von 48 Stunden bestätigt wurde.\n\n" .
            "Falls Sie weiterhin bestellen möchten, besuchen Sie bitte unseren Shop " .
            "oder sprechen Sie erneut mit unserem Chatbot.\n\n" .
            "Mit freundlichen Grüßen,\n" .
            "Ihr %s Team",
            $order->get_billing_first_name(),
            $order->get_order_number(),
            get_bloginfo('name')
        );

        $headers = ['Content-Type: text/plain; charset=UTF-8'];

        wp_mail($to, $subject, $message, $headers);
    }

    /**
     * Admin-Spalte hinzufügen
     */
    public function add_order_column($columns) {
        $new_columns = [];
        foreach ($columns as $key => $value) {
            $new_columns[$key] = $value;
            if ($key === 'order_status') {
                $new_columns['chatbot_order'] = 'Chatbot';
            }
        }
        return $new_columns;
    }

    /**
     * Admin-Spalte rendern
     */
    public function render_order_column($column, $order) {
        if ($column === 'chatbot_order') {
            if (is_numeric($order)) {
                $order = wc_get_order($order);
            }
            if ($order && $order->get_meta(self::ORDER_META_KEY)) {
                echo '<span class="dashicons dashicons-format-chat" title="Chatbot-Bestellung" style="color: #0073aa;"></span>';
            }
        }
    }
}

// Plugin initialisieren
Chatbot_Order_System::get_instance();

// Deaktivierungs-Hook für Cron-Jobs
register_deactivation_hook(__FILE__, function() {
    wp_clear_scheduled_hook('chatbot_order_check_reminders');
    wp_clear_scheduled_hook('chatbot_order_check_cancellations');
});
