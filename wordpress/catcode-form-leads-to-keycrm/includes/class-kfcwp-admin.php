<?php
/**
 * Сторінка налаштувань і журнал.
 *
 * @package KeyCRMFormCatcher
 */

defined('ABSPATH') || exit;

class KFCWP_Admin
{
    const SLUG = 'catcode-form-leads-to-keycrm';

    const CAP = 'manage_options';

    public function __construct()
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_post_kfcwp_save', [$this, 'handle_save']);
        add_action('admin_post_kfcwp_test', [$this, 'handle_test']);
    }

    public function menu()
    {
        add_options_page(
            __('Form Leads to KeyCRM', 'catcode-form-leads-to-keycrm'),
            __('Form Leads to KeyCRM', 'catcode-form-leads-to-keycrm'),
            self::CAP,
            self::SLUG,
            [$this, 'render']
        );
    }

    public function render()
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You are not allowed to do that', 'catcode-form-leads-to-keycrm'));
        }

        $cfg = kfcwp_settings();
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        echo '<div class="wrap"><h1>' . esc_html__('Form Leads to KeyCRM', 'catcode-form-leads-to-keycrm') . '</h1>';

        if (isset($_GET['kfcwp_msg'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $class = !empty($_GET['kfcwp_err']) ? 'notice-error' : 'notice-success'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>'
                . esc_html(sanitize_text_field(wp_unslash($_GET['kfcwp_msg']))) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                . '</p></div>';
        }

        echo '<h2 class="nav-tab-wrapper">';
        printf(
            '<a href="%s" class="nav-tab %s">%s</a>',
            esc_url(admin_url('options-general.php?page=' . self::SLUG)),
            'log' === $tab ? '' : 'nav-tab-active',
            esc_html__('Settings', 'catcode-form-leads-to-keycrm')
        );
        printf(
            '<a href="%s" class="nav-tab %s">%s</a>',
            esc_url(admin_url('options-general.php?page=' . self::SLUG . '&tab=log')),
            'log' === $tab ? 'nav-tab-active' : '',
            esc_html__('Lead log', 'catcode-form-leads-to-keycrm')
        );
        echo '</h2>';

        if ('log' === $tab) {
            $this->render_log();
        } else {
            $this->render_settings($cfg);
        }

        echo '</div>';
    }

    protected function render_settings(array $cfg)
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="kfcwp_save"/>';
        wp_nonce_field('kfcwp_save');

        echo '<h2>' . esc_html__('KeyCRM', 'catcode-form-leads-to-keycrm') . '</h2>';
        echo '<table class="form-table" role="presentation">';

        $this->text_row('api_key', __('API key', 'catcode-form-leads-to-keycrm'), $cfg['api_key'], 'password', __('KeyCRM → Settings → Open API.', 'catcode-form-leads-to-keycrm'));

        echo '<tr><th scope="row">' . esc_html__('Mode', 'catcode-form-leads-to-keycrm') . '</th><td>';
        echo '<select name="mode">';
        foreach (['order' => __('Order (POST /order)', 'catcode-form-leads-to-keycrm'), 'card' => __('Lead card in a pipeline', 'catcode-form-leads-to-keycrm')] as $value => $label) {
            printf('<option value="%s" %s>%s</option>', esc_attr($value), selected($cfg['mode'], $value, false), esc_html($label));
        }
        echo '</select>';
        echo '<p class="description">' . esc_html__('The "Order" mode works without any extra setup in the CRM.', 'catcode-form-leads-to-keycrm') . '</p>';
        echo '</td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Lead source', 'catcode-form-leads-to-keycrm') . '</th><td>';
        $sources = $this->sources();

        if (!empty($sources)) {
            echo '<select name="source_id">';
            printf('<option value="0" %s>%s</option>', selected((int) $cfg['source_id'], 0, false), esc_html__('— do not send —', 'catcode-form-leads-to-keycrm'));
            foreach ($sources as $id => $name) {
                printf('<option value="%d" %s>%s (id %d)</option>', (int) $id, selected((int) $cfg['source_id'], (int) $id, false), esc_html($name), (int) $id);
            }
            echo '</select>';
        } else {
            printf('<input type="number" name="source_id" value="%d" class="small-text"/>', (int) $cfg['source_id']);
            echo ' <span class="description">' . esc_html__('The source list appears once a valid API key is saved.', 'catcode-form-leads-to-keycrm') . '</span>';
        }
        echo '</td></tr>';

        $this->text_row('pipeline_id', __('Pipeline ID (for the "lead card" mode)', 'catcode-form-leads-to-keycrm'), $cfg['pipeline_id'], 'number');

        echo '</table>';

        echo '<h2>' . esc_html__('Email copy', 'catcode-form-leads-to-keycrm') . '</h2>';
        echo '<table class="form-table" role="presentation">';
        $this->checkbox_row('mail_enabled', __('Send', 'catcode-form-leads-to-keycrm'), __('Send a copy of every lead by email', 'catcode-form-leads-to-keycrm'), $cfg['mail_enabled']);
        $this->text_row('mail_to', __('Recipients', 'catcode-form-leads-to-keycrm'), $cfg['mail_to'], 'text', __('Separate several addresses with commas.', 'catcode-form-leads-to-keycrm'));
        $this->text_row('mail_from', __('From', 'catcode-form-leads-to-keycrm'), $cfg['mail_from'], 'text', __('For example: Shop &lt;no-reply@example.com&gt;. Empty means the WordPress default sender.', 'catcode-form-leads-to-keycrm'));
        echo '</table>';

        echo '<h2>' . esc_html__('Telegram copy', 'catcode-form-leads-to-keycrm') . '</h2>';
        echo '<table class="form-table" role="presentation">';
        $this->checkbox_row('tg_enabled', __('Send', 'catcode-form-leads-to-keycrm'), __('Send lead copies to Telegram from this plugin', 'catcode-form-leads-to-keycrm'), $cfg['tg_enabled']);
        $this->text_row('tg_token', __('Bot token', 'catcode-form-leads-to-keycrm'), $cfg['tg_token'], 'password');
        $this->text_row('tg_chats', __('Chats', 'catcode-form-leads-to-keycrm'), $cfg['tg_chats'], 'text', __('Separate several chats with commas. Forum topic: -1001234567890:42', 'catcode-form-leads-to-keycrm'));

        if (class_exists('CatCode\\TelegramNotify\\Forms')) {
            echo '<tr><th scope="row"></th><td><p class="description">'
                . esc_html__('Telegram Order Notifications is active and already sends form leads with its own template. Leave this switch off to avoid duplicate messages.', 'catcode-form-leads-to-keycrm')
                . '</p></td></tr>';
        }
        echo '</table>';

        echo '<h2>' . esc_html__('Contact Form 7 forms', 'catcode-form-leads-to-keycrm') . '</h2>';
        $this->render_forms_table($cfg);

        submit_button(__('Save settings', 'catcode-form-leads-to-keycrm'));
        echo '</form>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="kfcwp_test"/>';
        wp_nonce_field('kfcwp_test');
        submit_button(__('Test connection to KeyCRM', 'catcode-form-leads-to-keycrm'), 'secondary', 'submit', false);
        echo '</form>';
    }

    protected function render_forms_table(array $cfg)
    {
        $forms = $this->cf7_forms();

        if (empty($forms)) {
            echo '<p>' . esc_html__('No Contact Form 7 forms found.', 'catcode-form-leads-to-keycrm') . '</p>';

            return;
        }

        echo '<table class="widefat striped" style="max-width:900px">';
        echo '<thead><tr>';
        echo '<th>' . esc_html__('Form', 'catcode-form-leads-to-keycrm') . '</th>';
        echo '<th>' . esc_html__('Send to CRM', 'catcode-form-leads-to-keycrm') . '</th>';
        echo '<th>' . esc_html__('Lead type (goes to the CRM, email and Telegram)', 'catcode-form-leads-to-keycrm') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($forms as $id => $title) {
            $conf    = isset($cfg['forms'][$id]) ? $cfg['forms'][$id] : [];
            $enabled = !isset($conf['enabled']) || !empty($conf['enabled']);
            $type    = isset($conf['type']) && '' !== $conf['type'] ? $conf['type'] : $title;

            echo '<tr>';
            echo '<td><strong>' . esc_html($title) . '</strong><br><span class="description">ID ' . (int) $id . '</span></td>';
            echo '<td><input type="checkbox" name="forms[' . (int) $id . '][enabled]" value="1" ' . checked($enabled, true, false) . '/></td>';
            echo '<td><input type="text" class="regular-text" name="forms[' . (int) $id . '][type]" value="' . esc_attr($type) . '"/></td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
    }

    protected function render_log()
    {
        $rows = KFCWP_Log::recent(100);

        if (empty($rows)) {
            echo '<p>' . esc_html__('No leads yet.', 'catcode-form-leads-to-keycrm') . '</p>';

            return;
        }

        echo '<table class="widefat striped"><thead><tr>';
        foreach ([
            __('Date', 'catcode-form-leads-to-keycrm'),
            __('Lead type', 'catcode-form-leads-to-keycrm'),
            __('Customer', 'catcode-form-leads-to-keycrm'),
            __('Product', 'catcode-form-leads-to-keycrm'),
            __('KeyCRM', 'catcode-form-leads-to-keycrm'),
            __('Email', 'catcode-form-leads-to-keycrm'),
            __('Telegram', 'catcode-form-leads-to-keycrm'),
        ] as $th) {
            echo '<th>' . esc_html($th) . '</th>';
        }
        echo '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $client = trim($row->lead_name . ' ' . $row->phone . ' ' . $row->email);
            if ('ok' === $row->crm_status) {
                $crm = '✅ #' . $row->crm_id;
            } elseif ('dup' === $row->crm_status) {
                $crm = '⏭ ' . __('duplicate — not sent to the CRM', 'catcode-form-leads-to-keycrm');
            } else {
                $crm = '❌ ' . $row->crm_error;
            }

            echo '<tr>';
            echo '<td>' . esc_html($row->created_at) . '</td>';
            echo '<td>' . esc_html($row->lead_type) . '</td>';
            echo '<td>' . esc_html($client) . '</td>';
            echo '<td>' . esc_html($row->product) . '</td>';
            echo '<td>' . esc_html($crm) . '</td>';
            echo '<td>' . esc_html($this->status_icon($row->mail_status)) . '</td>';
            echo '<td>' . esc_html($this->status_icon($row->tg_status)) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
        echo '<p class="description">' . sprintf(
            /* translators: %d: number of rows shown */
            esc_html__('Showing the last %d leads. The log keeps up to 500 records.', 'catcode-form-leads-to-keycrm'),
            count($rows)
        ) . '</p>';
    }

    protected function status_icon($status)
    {
        switch ($status) {
            case 'ok':
                return '✅';
            case 'error':
                return '❌';
            default:
                return '—';
        }
    }

    /**
     * @return array<int,string>
     */
    protected function cf7_forms()
    {
        if (!class_exists('WPCF7_ContactForm')) {
            return [];
        }

        $forms = [];

        foreach (WPCF7_ContactForm::find(['posts_per_page' => 100]) as $form) {
            $forms[(int) $form->id()] = (string) $form->title();
        }

        return $forms;
    }

    /**
     * Довідник джерел KeyCRM (кешуємо на годину, щоб не смикати API на кожен показ).
     *
     * @return array<int,string>
     */
    protected function sources()
    {
        $cached = get_transient('kfcwp_sources');

        if (is_array($cached) && !empty($cached)) {
            return $cached;
        }

        if ('' === trim((string) kfcwp_settings('api_key'))) {
            return [];
        }

        $response = wp_remote_get(
            'https://openapi.keycrm.app/v1/order/source?limit=50',
            [
                'timeout' => 20,
                'headers' => [
                    'Authorization' => 'Bearer ' . kfcwp_settings('api_key'),
                    'Accept'        => 'application/json',
                ],
            ]
        );

        if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
            return [];
        }

        $body    = json_decode((string) wp_remote_retrieve_body($response), true);
        $sources = [];

        foreach ((array) ($body['data'] ?? []) as $source) {
            if (isset($source['id'], $source['name'])) {
                $sources[(int) $source['id']] = (string) $source['name'];
            }
        }

        // Порожній список не кешуємо — інакше після виправлення ключа
        // селект годину лишався б порожнім.
        if (!empty($sources)) {
            set_transient('kfcwp_sources', $sources, HOUR_IN_SECONDS);
        }

        return $sources;
    }

    public function handle_save()
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You are not allowed to do that', 'catcode-form-leads-to-keycrm'));
        }
        check_admin_referer('kfcwp_save');

        $current = kfcwp_settings();

        $api_key = isset($_POST['api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['api_key']))) : '';
        if ('' === $api_key) {
            $api_key = (string) $current['api_key']; // Порожнє поле = лишити збережений ключ.
        }

        $tg_token = isset($_POST['tg_token']) ? trim(sanitize_text_field(wp_unslash($_POST['tg_token']))) : '';
        if ('' === $tg_token) {
            $tg_token = (string) $current['tg_token'];
        }

        $forms = [];
        if (isset($_POST['forms']) && is_array($_POST['forms'])) {
            foreach (wp_unslash($_POST['forms']) as $form_id => $conf) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                $forms[(int) $form_id] = [
                    'enabled' => empty($conf['enabled']) ? 0 : 1,
                    'type'    => isset($conf['type']) ? sanitize_text_field($conf['type']) : '',
                ];
            }
        }

        update_option(
            KFCWP_OPTION,
            [
                'api_key'      => $api_key,
                'mode'         => isset($_POST['mode']) && 'card' === $_POST['mode'] ? 'card' : 'order',
                'source_id'    => isset($_POST['source_id']) ? (int) $_POST['source_id'] : 0,
                'source_name'  => $current['source_name'],
                'pipeline_id'  => isset($_POST['pipeline_id']) ? (int) $_POST['pipeline_id'] : 0,
                'mail_enabled' => isset($_POST['mail_enabled']) ? 1 : 0,
                'mail_to'      => isset($_POST['mail_to']) ? sanitize_text_field(wp_unslash($_POST['mail_to'])) : '',
                'mail_from'    => isset($_POST['mail_from']) ? sanitize_text_field(wp_unslash($_POST['mail_from'])) : '',
                'tg_enabled'   => isset($_POST['tg_enabled']) ? 1 : 0,
                'tg_token'     => $tg_token,
                'tg_chats'     => isset($_POST['tg_chats']) ? sanitize_text_field(wp_unslash($_POST['tg_chats'])) : '',
                'forms'        => $forms,
            ],
            false
        );

        delete_transient('kfcwp_sources');

        $this->redirect(__('Settings saved.', 'catcode-form-leads-to-keycrm'), false);
    }

    public function handle_test()
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You are not allowed to do that', 'catcode-form-leads-to-keycrm'));
        }
        check_admin_referer('kfcwp_test');

        $response = wp_remote_get(
            'https://openapi.keycrm.app/v1/order/source?limit=1',
            [
                'timeout' => 20,
                'headers' => [
                    'Authorization' => 'Bearer ' . kfcwp_settings('api_key'),
                    'Accept'        => 'application/json',
                ],
            ]
        );

        if (is_wp_error($response)) {
            $this->redirect($response->get_error_message(), true);
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        if (200 === $code) {
            delete_transient('kfcwp_sources');
            $this->redirect(__('Connection to KeyCRM works.', 'catcode-form-leads-to-keycrm'), false);
        }

        $body    = json_decode((string) wp_remote_retrieve_body($response), true);
        $message = is_array($body) && isset($body['message']) ? $body['message'] : 'HTTP ' . $code;

        $this->redirect(
            sprintf(
                /* translators: %s: error message returned by the KeyCRM API */
                __('KeyCRM returned an error: %s', 'catcode-form-leads-to-keycrm'),
                $message
            ),
            true
        );
    }

    protected function redirect($message, $is_error)
    {
        wp_safe_redirect(
            add_query_arg(
                [
                    'page'      => self::SLUG,
                    'kfcwp_msg' => rawurlencode($message),
                    'kfcwp_err' => $is_error ? 1 : 0,
                ],
                admin_url('options-general.php')
            )
        );
        exit;
    }

    protected function text_row($name, $label, $value, $type = 'text', $description = '')
    {
        $placeholder = 'password' === $type && '' !== $value ? __('saved — leave empty to keep it', 'catcode-form-leads-to-keycrm') : '';

        echo '<tr><th scope="row"><label for="kfcwp-' . esc_attr($name) . '">' . esc_html($label) . '</label></th><td>';
        printf(
            '<input type="%s" id="kfcwp-%s" name="%s" value="%s" class="regular-text" placeholder="%s" autocomplete="off"/>',
            esc_attr($type),
            esc_attr($name),
            esc_attr($name),
            'password' === $type ? '' : esc_attr($value),
            esc_attr($placeholder)
        );
        if ('' !== $description) {
            echo '<p class="description">' . wp_kses($description, ['br' => [], 'code' => []]) . '</p>';
        }
        echo '</td></tr>';
    }

    protected function checkbox_row($name, $label, $text, $checked)
    {
        echo '<tr><th scope="row">' . esc_html($label) . '</th><td>';
        echo '<label><input type="checkbox" name="' . esc_attr($name) . '" value="1" ' . checked(!empty($checked), true, false) . '/> ' . esc_html($text) . '</label>';
        echo '</td></tr>';
    }
}
