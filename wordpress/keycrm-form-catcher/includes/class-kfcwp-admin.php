<?php
/**
 * Сторінка налаштувань і журнал.
 *
 * @package KeyCRMFormCatcher
 */

defined('ABSPATH') || exit;

class KFCWP_Admin
{
    const SLUG = 'keycrm-form-catcher';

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
            __('KeyCRM Form Catcher', 'keycrm-form-catcher'),
            __('KeyCRM Form Catcher', 'keycrm-form-catcher'),
            self::CAP,
            self::SLUG,
            [$this, 'render']
        );
    }

    public function render()
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('Немає прав', 'keycrm-form-catcher'));
        }

        $cfg = kfcwp_settings();
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        echo '<div class="wrap"><h1>' . esc_html__('KeyCRM Form Catcher', 'keycrm-form-catcher') . '</h1>';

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
            esc_html__('Налаштування', 'keycrm-form-catcher')
        );
        printf(
            '<a href="%s" class="nav-tab %s">%s</a>',
            esc_url(admin_url('options-general.php?page=' . self::SLUG . '&tab=log')),
            'log' === $tab ? 'nav-tab-active' : '',
            esc_html__('Журнал заявок', 'keycrm-form-catcher')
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

        echo '<h2>' . esc_html__('KeyCRM', 'keycrm-form-catcher') . '</h2>';
        echo '<table class="form-table" role="presentation">';

        $this->text_row('api_key', __('API-ключ', 'keycrm-form-catcher'), $cfg['api_key'], 'password', __('KeyCRM → Налаштування → Відкритий API.', 'keycrm-form-catcher'));

        echo '<tr><th scope="row">' . esc_html__('Режим', 'keycrm-form-catcher') . '</th><td>';
        echo '<select name="mode">';
        foreach (['order' => __('Замовлення (POST /order)', 'keycrm-form-catcher'), 'card' => __('Картка ліда у воронці', 'keycrm-form-catcher')] as $value => $label) {
            printf('<option value="%s" %s>%s</option>', esc_attr($value), selected($cfg['mode'], $value, false), esc_html($label));
        }
        echo '</select>';
        echo '<p class="description">' . esc_html__('Режим «Замовлення» працює без додаткових налаштувань у CRM.', 'keycrm-form-catcher') . '</p>';
        echo '</td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Джерело заявок', 'keycrm-form-catcher') . '</th><td>';
        $sources = $this->sources();

        if (!empty($sources)) {
            echo '<select name="source_id">';
            printf('<option value="0" %s>%s</option>', selected((int) $cfg['source_id'], 0, false), esc_html__('— не передавати —', 'keycrm-form-catcher'));
            foreach ($sources as $id => $name) {
                printf('<option value="%d" %s>%s (id %d)</option>', (int) $id, selected((int) $cfg['source_id'], (int) $id, false), esc_html($name), (int) $id);
            }
            echo '</select>';
        } else {
            printf('<input type="number" name="source_id" value="%d" class="small-text"/>', (int) $cfg['source_id']);
            echo ' <span class="description">' . esc_html__('Список джерел підтягнеться після збереження правильного API-ключа.', 'keycrm-form-catcher') . '</span>';
        }
        echo '</td></tr>';

        $this->text_row('pipeline_id', __('ID воронки (для режиму «картка»)', 'keycrm-form-catcher'), $cfg['pipeline_id'], 'number');

        echo '</table>';

        echo '<h2>' . esc_html__('Дубль на email', 'keycrm-form-catcher') . '</h2>';
        echo '<table class="form-table" role="presentation">';
        $this->checkbox_row('mail_enabled', __('Надсилати', 'keycrm-form-catcher'), __('Дублювати кожну заявку на email', 'keycrm-form-catcher'), $cfg['mail_enabled']);
        $this->text_row('mail_to', __('Отримувачі', 'keycrm-form-catcher'), $cfg['mail_to'], 'text', __('Кілька адрес — через кому.', 'keycrm-form-catcher'));
        $this->text_row('mail_from', __('Відправник', 'keycrm-form-catcher'), $cfg['mail_from'], 'text', __('Наприклад: Магазин &lt;no-reply@example.com&gt;. Порожньо — відправник WordPress за замовчуванням.', 'keycrm-form-catcher'));
        echo '</table>';

        echo '<h2>' . esc_html__('Дубль у Telegram', 'keycrm-form-catcher') . '</h2>';
        echo '<table class="form-table" role="presentation">';
        $this->checkbox_row('tg_enabled', __('Надсилати', 'keycrm-form-catcher'), __('Дублювати заявки в Telegram цим плагіном', 'keycrm-form-catcher'), $cfg['tg_enabled']);
        $this->text_row('tg_token', __('Токен бота', 'keycrm-form-catcher'), $cfg['tg_token'], 'password');
        $this->text_row('tg_chats', __('Чати', 'keycrm-form-catcher'), $cfg['tg_chats'], 'text', __('Кілька — через кому. Тема форум-групи: -1001234567890:42', 'keycrm-form-catcher'));

        if (class_exists('CatCode\\TelegramNotify\\Forms')) {
            echo '<tr><th scope="row"></th><td><p class="description">'
                . esc_html__('Встановлено Telegram Order Notifications — він уже надсилає заявки з форм зі своїм шаблоном. Щоб не було двох повідомлень, лишіть цей перемикач вимкненим.', 'keycrm-form-catcher')
                . '</p></td></tr>';
        }
        echo '</table>';

        echo '<h2>' . esc_html__('Форми Contact Form 7', 'keycrm-form-catcher') . '</h2>';
        $this->render_forms_table($cfg);

        submit_button(__('Зберегти налаштування', 'keycrm-form-catcher'));
        echo '</form>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="kfcwp_test"/>';
        wp_nonce_field('kfcwp_test');
        submit_button(__('Перевірити з’єднання з KeyCRM', 'keycrm-form-catcher'), 'secondary', 'submit', false);
        echo '</form>';
    }

    protected function render_forms_table(array $cfg)
    {
        $forms = $this->cf7_forms();

        if (empty($forms)) {
            echo '<p>' . esc_html__('Не знайдено жодної форми Contact Form 7.', 'keycrm-form-catcher') . '</p>';

            return;
        }

        echo '<table class="widefat striped" style="max-width:900px">';
        echo '<thead><tr>';
        echo '<th>' . esc_html__('Форма', 'keycrm-form-catcher') . '</th>';
        echo '<th>' . esc_html__('Відправляти в CRM', 'keycrm-form-catcher') . '</th>';
        echo '<th>' . esc_html__('Тип заявки (їде в CRM, лист і Telegram)', 'keycrm-form-catcher') . '</th>';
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
            echo '<p>' . esc_html__('Заявок ще не було.', 'keycrm-form-catcher') . '</p>';

            return;
        }

        echo '<table class="widefat striped"><thead><tr>';
        foreach ([
            __('Дата', 'keycrm-form-catcher'),
            __('Тип заявки', 'keycrm-form-catcher'),
            __('Клієнт', 'keycrm-form-catcher'),
            __('Товар', 'keycrm-form-catcher'),
            __('KeyCRM', 'keycrm-form-catcher'),
            __('Email', 'keycrm-form-catcher'),
            __('Telegram', 'keycrm-form-catcher'),
        ] as $th) {
            echo '<th>' . esc_html($th) . '</th>';
        }
        echo '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $client = trim($row->lead_name . ' ' . $row->phone . ' ' . $row->email);
            if ('ok' === $row->crm_status) {
                $crm = '✅ #' . $row->crm_id;
            } elseif ('dup' === $row->crm_status) {
                $crm = '⏭ ' . __('дубль — у CRM не відправлено', 'keycrm-form-catcher');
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
            /* translators: %d — кількість рядків */
            esc_html__('Показано останні %d заявок. Журнал зберігає до 500 записів.', 'keycrm-form-catcher'),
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
            wp_die(esc_html__('Немає прав', 'keycrm-form-catcher'));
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

        $this->redirect(__('Налаштування збережено.', 'keycrm-form-catcher'), false);
    }

    public function handle_test()
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('Немає прав', 'keycrm-form-catcher'));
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
            $this->redirect(__('З’єднання з KeyCRM працює.', 'keycrm-form-catcher'), false);
        }

        $body    = json_decode((string) wp_remote_retrieve_body($response), true);
        $message = is_array($body) && isset($body['message']) ? $body['message'] : 'HTTP ' . $code;

        $this->redirect(sprintf(__('KeyCRM відповів помилкою: %s', 'keycrm-form-catcher'), $message), true);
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
        $placeholder = 'password' === $type && '' !== $value ? __('збережено — лишіть порожнім, щоб не змінювати', 'keycrm-form-catcher') : '';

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
