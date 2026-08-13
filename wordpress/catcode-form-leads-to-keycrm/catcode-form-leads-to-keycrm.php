<?php
/**
 * Plugin Name: CatCode Form Leads to KeyCRM for Contact Form 7
 * Plugin URI: https://catcode.com.ua/modules/keycrm-form-catcher/
 * Description: Sends Contact Form 7 submissions to KeyCRM as orders or lead cards, with the product SKU, UTM tags, an email copy, a Telegram copy and a log of every lead.
 * Version: 1.2.0
 * Author: CatCode
 * Author URI: https://catcode.com.ua
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: contact-form-7
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: catcode-form-leads-to-keycrm
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

define('KFCWP_VERSION', '1.2.0');
define('KFCWP_FILE', __FILE__);
define('KFCWP_DIR', plugin_dir_path(__FILE__));
define('KFCWP_OPTION', 'kfcwp_settings');

require_once KFCWP_DIR . 'includes/class-kfcwp-log.php';
require_once KFCWP_DIR . 'includes/class-kfcwp-cf7.php';
require_once KFCWP_DIR . 'includes/class-kfcwp-admin.php';

register_activation_hook(__FILE__, ['KFCWP_Log', 'install']);

/**
 * Налаштування плагіна.
 */
function kfcwp_settings($key = null, $default = '')
{
    static $cache = null;

    if (null === $cache) {
        $cache = wp_parse_args((array) get_option(KFCWP_OPTION, []), [
            'api_key'      => '',
            'mode'         => 'order',
            'source_id'    => 0,
            'source_name'  => 'Website Form',
            'pipeline_id'  => 0,
            'mail_enabled' => 1,
            'mail_to'      => get_option('admin_email'),
            'mail_from'    => '',
            'tg_enabled'   => 1,
            'tg_token'     => '',
            'tg_chats'     => '',
            'forms'        => [],
        ]);
    }

    if (null === $key) {
        return $cache;
    }

    return array_key_exists($key, $cache) && '' !== $cache[$key] ? $cache[$key] : $default;
}

/**
 * Тип заявки для форми: з налаштувань, інакше — назва форми.
 */
function kfcwp_form_type($form_id, $form_title = '')
{
    $forms = (array) kfcwp_settings('forms', []);

    if (!empty($forms[$form_id]['type'])) {
        return (string) $forms[$form_id]['type'];
    }

    return (string) $form_title;
}

/**
 * Чи обробляти цю форму (нові форми обробляються за замовчуванням).
 */
function kfcwp_form_enabled($form_id)
{
    $forms = (array) kfcwp_settings('forms', []);

    if (!isset($forms[$form_id])) {
        return true;
    }

    return !empty($forms[$form_id]['enabled']);
}

/**
 * Підключає ядро form-catcher'а з константами з налаштувань.
 * Ядро — той самий keycrm-core.php, що й у relay для статичних лендінгів.
 */
function kfcwp_load_core()
{
    if (function_exists('catcode_kfc_process')) {
        return;
    }

    $settings = kfcwp_settings();

    define('KEYCRM_API_KEY', (string) $settings['api_key']);
    define('KEYCRM_MODE', 'card' === $settings['mode'] ? 'card' : 'order');
    define('KEYCRM_PIPELINE_ID', (int) $settings['pipeline_id']);
    define('KEYCRM_SOURCE_ID', (int) $settings['source_id']);
    define('KEYCRM_SOURCE_NAME', (string) $settings['source_name']);
    define('KEYCRM_NOTIFY_EMAILS', empty($settings['mail_enabled']) ? '' : (string) $settings['mail_to']);
    define('KEYCRM_MAIL_FROM', (string) $settings['mail_from']);
    define('KEYCRM_MAIL_SUBJECT', sprintf(
        /* translators: %s: site name */
        __('New lead from %s', 'catcode-form-leads-to-keycrm'),
        wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)
    ));
    define('KEYCRM_TG_TOKEN', empty($settings['tg_enabled']) ? '' : (string) $settings['tg_token']);
    define('KEYCRM_TG_CHATS', empty($settings['tg_enabled']) ? '' : (string) $settings['tg_chats']);

    // HTTP, пошта і захист від дубля — через WordPress API, а не curl/mail()/файли.
    $GLOBALS['catcode_kfc_http_callback']   = 'kfcwp_http_post_json';
    $GLOBALS['catcode_kfc_mail_callback']   = 'kfcwp_mail';
    $GLOBALS['catcode_kfc_dedupe_callback']         = 'kfcwp_is_duplicate';
    $GLOBALS['catcode_kfc_dedupe_release_callback'] = 'kfcwp_release_duplicate';

    require_once KFCWP_DIR . 'lib/keycrm-core.php';
}

/**
 * @return array{0:int, 1:string, 2:string} [httpCode, body, error]
 */
function kfcwp_http_post_json($url, array $payload, array $headers)
{
    $parsed = [];

    foreach ($headers as $header) {
        $pair = explode(':', $header, 2);
        if (count($pair) === 2) {
            $parsed[trim($pair[0])] = trim($pair[1]);
        }
    }

    $response = wp_remote_post($url, [
        'timeout' => 20,
        'headers' => $parsed,
        'body'    => wp_json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);

    if (is_wp_error($response)) {
        return [0, '', $response->get_error_message()];
    }

    return [
        (int) wp_remote_retrieve_response_code($response),
        (string) wp_remote_retrieve_body($response),
        '',
    ];
}

/**
 * Атомарний захист від подвійного сабміту.
 *
 * `add_option()` тут не годиться — він робить SELECT, потім INSERT, тож два
 * паралельні запити проходять обидва. `INSERT IGNORE` по унікальному
 * `option_name` віддає 0 рядків тому, хто прийшов другим.
 *
 * @param string $hash   відбиток заявки
 * @param int    $window вікно в секундах
 * @return bool true = це дубль
 */
function kfcwp_is_duplicate($hash, $window)
{
    global $wpdb;

    $now  = time();
    $name = 'kfcwp_lock_' . $hash;

    // Прибираємо протухлі локи, щоб wp_options не ріс.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock in wp_options, atomic INSERT IGNORE cannot go through the options API
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d",
            $wpdb->esc_like('kfcwp_lock_') . '%',
            $now - max(3600, (int) $window)
        )
    );

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock in wp_options, atomic INSERT IGNORE cannot go through the options API
    $inserted = $wpdb->query(
        $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name,
            (string) $now
        )
    );

    if ($inserted) {
        return false;
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock in wp_options, atomic INSERT IGNORE cannot go through the options API
    $stamp = (int) $wpdb->get_var(
        $wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name)
    );

    // Лок є, але вже старший за вікно — це нова заявка. Мітку перебиває рівно
    // один запит: умова на старе значення робить UPDATE взаємовиключним.
    if ($stamp > 0 && ($now - $stamp) >= (int) $window) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock in wp_options, atomic INSERT IGNORE cannot go through the options API
        $won = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                (string) $now,
                $name,
                (string) $stamp
            )
        );

        return !$won;
    }

    return true;
}

/**
 * Знімає лок дубля: заявка не пройшла, повтор має бути дозволений.
 *
 * @param string $hash відбиток заявки
 */
function kfcwp_release_duplicate($hash)
{
    global $wpdb;

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock in wp_options, atomic INSERT IGNORE cannot go through the options API
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s",
            'kfcwp_lock_' . $hash
        )
    );
}

function kfcwp_mail($recipients, $subject, $body, array $headers)
{
    $wpHeaders = ['Content-Type: text/plain; charset=UTF-8'];

    foreach ($headers as $header) {
        if (0 === stripos($header, 'From:') || 0 === stripos($header, 'Reply-To:')) {
            $wpHeaders[] = $header;
        }
    }

    $sent = wp_mail($recipients, $subject, $body, $wpHeaders);

    return [
        'sent'  => (bool) $sent,
        'error' => $sent ? '' : __('wp_mail() returned false', 'catcode-form-leads-to-keycrm'),
    ];
}

new KFCWP_CF7();

if (is_admin()) {
    new KFCWP_Admin();
}
