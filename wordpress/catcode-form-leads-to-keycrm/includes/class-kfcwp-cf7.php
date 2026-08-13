<?php
/**
 * Contact Form 7 → KeyCRM.
 *
 * Ролі полів визначаються за типами тегів CF7, а не за їхніми назвами — тому
 * працює і з автоназвами (text-32, tel-635, email-278), які CF7 ставить сам.
 *
 * @package KeyCRMFormCatcher
 */

defined('ABSPATH') || exit;

class KFCWP_CF7
{
    /** Поля, які несуть товар, а не дані клієнта. */
    const PRODUCT_NAME_FIELDS = ['product', 'product-name', 'product_name'];

    const PRODUCT_ID_FIELDS = ['product-id', 'product_id'];

    const PRODUCT_SKU_FIELDS = ['product-sku', 'product_sku', 'sku'];

    /** Шаблон поточної форми — з нього беремо людські підписи полів. */
    protected $template = '';

    public function __construct()
    {
        add_action('wpcf7_before_send_mail', [$this, 'on_submit'], 20, 3);
    }

    /**
     * @param WPCF7_ContactForm $contact_form Форма.
     * @param bool              $abort        Чи інший плагін перервав відправку.
     * @param WPCF7_Submission  $submission   Сабмішн.
     */
    public function on_submit($contact_form, $abort, $submission)
    {
        if (!is_object($contact_form) || !is_object($submission)) {
            return;
        }

        // Інший плагін (антиспам, додаткова валідація) вирішив не приймати
        // сабміт — тоді і в CRM він їхати не повинен.
        if ($abort) {
            return;
        }
        if (!method_exists($submission, 'get_posted_data')) {
            return;
        }

        $form_id = method_exists($contact_form, 'id') ? (int) $contact_form->id() : 0;

        if (!kfcwp_form_enabled($form_id)) {
            return;
        }

        $data = $this->collect($contact_form, $submission);

        kfcwp_load_core();

        $result = catcode_kfc_process($data);
        $lead   = $result['lead'];

        // Дозволяємо іншим модулям (напр. Telegram Order Notifications)
        // надіслати свій дубль заявки.
        $tg_lead = [
            'type'        => $lead['type'],
            'name'        => $lead['name'],
            'phone'       => $lead['phone'],
            'email'       => $lead['email'],
            'comment'     => $lead['comment'],
            'product'     => $lead['product'],
            'product_sku' => $lead['product_sku'],
            'page_url'    => $lead['page_url'],
            'form_id'     => $form_id,
            'form_title'  => method_exists($contact_form, 'title') ? (string) $contact_form->title() : '',
            'extra'       => $lead['extra'],
        ];

        if (empty($result['duplicate'])) {
            do_action('catcode_lead_captured', $tg_lead, $result);
        }

        KFCWP_Log::add([
            'form_id'     => $form_id,
            'lead_type'   => $lead['type'],
            'lead_name'   => $lead['name'],
            'phone'       => $lead['phone'],
            'email'       => $lead['email'],
            'product'     => $lead['product'] . ('' !== $lead['product_sku'] ? ' (' . $lead['product_sku'] . ')' : ''),
            'crm_status'  => !empty($result['duplicate']) ? 'dup' : ($result['ok'] ? 'ok' : 'error'),
            'crm_id'      => $result['crm_id'],
            'crm_error'   => $result['ok'] ? '' : ($result['crm']['error'] ?? $result['error']),
            'mail_status' => $this->status($result['mail']),
            'tg_status'   => $this->tg_status($result['telegram']),
            'payload'     => $result['crm']['payload'] ?? [],
        ]);
    }

    /**
     * Сирі поля для ядра form-catcher'а.
     *
     * @return array<string,string>
     */
    protected function collect($contact_form, $submission)
    {
        $posted  = (array) $submission->get_posted_data();
        $form_id = method_exists($contact_form, 'id') ? (int) $contact_form->id() : 0;
        $title   = method_exists($contact_form, 'title') ? (string) $contact_form->title() : '';

        $this->template = method_exists($contact_form, 'prop') ? (string) $contact_form->prop('form') : '';

        $page_url = (string) $submission->get_meta('url');
        $referrer = isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) : '';

        $data = [
            'type'     => kfcwp_form_type($form_id, $title),
            'page_url' => $page_url,
            // Referrer тієї ж сторінки — шум у коментарі менеджера.
            'referrer' => $referrer === $page_url ? '' : $referrer,
        ];

        $product_id   = 0;
        $product_name = '';
        $product_sku  = '';
        $name_taken   = false;

        foreach ((array) $contact_form->scan_form_tags() as $tag) {
            $field = (string) $tag->name;

            if ('' === $field || !isset($posted[$field])) {
                continue;
            }

            $value = is_array($posted[$field])
                ? implode(', ', array_filter((array) $posted[$field], 'is_scalar'))
                : (string) $posted[$field];
            $value = trim(sanitize_textarea_field($value));

            if ('' === $value) {
                continue;
            }

            if (in_array($field, self::PRODUCT_NAME_FIELDS, true)) {
                $product_name = $value;
                continue;
            }
            if (in_array($field, self::PRODUCT_ID_FIELDS, true)) {
                $product_id = (int) $value;
                continue;
            }
            if (in_array($field, self::PRODUCT_SKU_FIELDS, true)) {
                $product_sku = $value;
                continue;
            }

            switch ((string) $tag->basetype) {
                case 'email':
                    $data['email'] = $value;
                    break;

                case 'tel':
                    $data['phone'] = $value;
                    break;

                case 'textarea':
                    $data['comment'] = isset($data['comment']) ? $data['comment'] . "\n" . $value : $value;
                    break;

                case 'text':
                    // Ім'я — поле, яке себе так називає; якщо таких нема, перше
                    // текстове (CF7 часто дає автоназви text-32, і це саме воно).
                    if (!$name_taken && $this->looks_like_name($tag, $field)) {
                        $data['name'] = $value;
                        $name_taken   = true;
                        break;
                    }
                    if (!isset($data['name']) && !$this->has_name_field($contact_form)) {
                        $data['name'] = $value;
                        break;
                    }
                    $data[$this->label($tag, $field)] = $value;
                    break;

                case 'acceptance':
                case 'checkbox':
                case 'submit':
                    break;

                default:
                    $data[$this->label($tag, $field)] = $value;
            }
        }

        // Приховані поля повз теги CF7 (наприклад <input type="hidden" name="product-id">).
        foreach (self::PRODUCT_ID_FIELDS as $field) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Contact Form 7 has already verified and processed this submission.
            if (0 === $product_id && !empty($_POST[$field])) {
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Contact Form 7 has already verified and processed this submission.
                $product_id = (int) sanitize_text_field(wp_unslash($_POST[$field]));
            }
        }
        foreach (self::PRODUCT_SKU_FIELDS as $field) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Contact Form 7 has already verified and processed this submission.
            if ('' === $product_sku && !empty($_POST[$field])) {
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Contact Form 7 has already verified and processed this submission.
                $product_sku = sanitize_text_field(wp_unslash($_POST[$field]));
            }
        }

        $product = $this->resolve_product($product_id, $product_name, $product_sku, $data['page_url']);

        if ('' !== $product['name']) {
            $data['product']       = $product['name'];
            $data['product_sku']   = $product['sku'];
            $data['product_price'] = $product['price'];
        }

        // UTM-мітки зі сторінки, з якої прийшла заявка.
        foreach ($this->utm_from_url($data['page_url']) as $key => $value) {
            $data[$key] = $value;
        }

        return $data;
    }

    /**
     * Товар: спершу з полів форми, інакше — зі сторінки, на якій відкрито форму.
     *
     * @return array{name:string, sku:string, price:float}
     */
    protected function resolve_product($product_id, $product_name, $product_sku, $page_url)
    {
        $result = ['name' => $product_name, 'sku' => $product_sku, 'price' => 0.0];

        if (!function_exists('wc_get_product')) {
            return $result;
        }

        if ($product_id <= 0 && '' !== $page_url) {
            $maybe_id = url_to_postid($page_url);

            if ($maybe_id > 0 && 'product' === get_post_type($maybe_id)) {
                $product_id = $maybe_id;
            }
        }

        if ($product_id <= 0 && '' !== $product_sku && function_exists('wc_get_product_id_by_sku')) {
            $product_id = (int) wc_get_product_id_by_sku($product_sku);
        }

        if ($product_id <= 0) {
            return $result;
        }

        $product = wc_get_product($product_id);

        if (!$product) {
            return $result;
        }

        // Дані з каталогу пріоритетніші, але якщо в товарі не заповнено артикул —
        // лишаємо той, що прийшов з форми, а не затираємо його порожнім.
        $wc_sku = (string) $product->get_sku();

        return [
            'name'  => $product->get_name(),
            'sku'   => '' !== $wc_sku ? $wc_sku : $product_sku,
            'price' => (float) $product->get_price(),
        ];
    }

    /**
     * @return array<string,string>
     */
    protected function utm_from_url($url)
    {
        $query = wp_parse_url((string) $url, PHP_URL_QUERY);

        if (!$query) {
            return [];
        }

        $params = [];
        wp_parse_str($query, $params);

        $utm = [];

        foreach ((array) $params as $key => $value) {
            if (0 === strpos((string) $key, 'utm_') && is_string($value) && '' !== trim($value)) {
                $utm[sanitize_key($key)] = sanitize_text_field($value);
            }
        }

        return $utm;
    }

    /**
     * Чи це поле «ім'я» — за назвою тега або за його плейсхолдером.
     */
    protected function looks_like_name($tag, $field)
    {
        $haystack = mb_strtolower($field . ' ' . $this->template_label($field) . ' ' . $this->tag_placeholder($tag));

        foreach (['name', 'ім', 'имя', 'ім’я', 'fio', 'пиб', 'піб'] as $needle) {
            if (false !== mb_strpos($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    protected function tag_placeholder($tag)
    {
        $values = isset($tag->values) ? (array) $tag->values : [];

        return isset($values[0]) ? trim((string) $values[0]) : '';
    }

    /**
     * Чи є у формі текстове поле, яке явно називається іменем.
     */
    protected function has_name_field($contact_form)
    {
        static $cache = [];

        $form_id = method_exists($contact_form, 'id') ? (int) $contact_form->id() : 0;

        if (isset($cache[$form_id])) {
            return $cache[$form_id];
        }

        $found = false;

        foreach ((array) $contact_form->scan_form_tags() as $tag) {
            if ('text' === (string) $tag->basetype && $this->looks_like_name($tag, (string) $tag->name)) {
                $found = true;
                break;
            }
        }

        $cache[$form_id] = $found;

        return $found;
    }

    /**
     * Людський підпис поля: те, що написано біля нього у формі, інакше
     * плейсхолдер тега, інакше технічна назва (your-city).
     */
    protected function label($tag, $field)
    {
        $label = $this->template_label($field);

        if ('' !== $label) {
            return $label;
        }

        $values = isset($tag->values) ? (array) $tag->values : [];
        $label  = isset($values[0]) ? trim((string) $values[0]) : '';

        return '' !== $label ? $label : $field;
    }

    /**
     * Підпис поля з шаблону форми: текст, що стоїть перед тегом у тому ж рядку.
     */
    protected function template_label($field)
    {
        if ('' === $this->template) {
            return '';
        }

        $pattern = '/([^\r\n]*)\[[a-z]+\*?\s+' . preg_quote($field, '/') . '[\s\]]/u';

        if (!preg_match($pattern, $this->template, $m)) {
            return '';
        }

        $label = trim(wp_strip_all_tags($m[1]));

        return trim($label, " \t:*");
    }

    protected function status(array $result)
    {
        if (!empty($result['skipped'])) {
            return 'off';
        }

        return !empty($result['sent']) ? 'ok' : 'error';
    }

    protected function tg_status(array $result)
    {
        // Telegram у WP за замовчуванням віддано плагіну Telegram Order
        // Notifications — тут «off» означає «шле інший модуль».
        return $this->status($result);
    }
}
