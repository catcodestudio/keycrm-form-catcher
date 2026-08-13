<?php
/**
 * Журнал заявок: що пішло в CRM, на пошту і в Telegram.
 *
 * @package KeyCRMFormCatcher
 */

defined('ABSPATH') || exit;

class KFCWP_Log
{
    const DB_VERSION = '1';

    const KEEP_ROWS = 500;

    public static function table()
    {
        global $wpdb;

        return $wpdb->prefix . 'kfcwp_log';
    }

    public static function install()
    {
        global $wpdb;

        $table   = self::table();
        $charset = $wpdb->get_charset_collate();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta(
            "CREATE TABLE {$table} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                created_at DATETIME NOT NULL,
                form_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                lead_type VARCHAR(190) NOT NULL DEFAULT '',
                lead_name VARCHAR(190) NOT NULL DEFAULT '',
                phone VARCHAR(60) NOT NULL DEFAULT '',
                email VARCHAR(190) NOT NULL DEFAULT '',
                product VARCHAR(255) NOT NULL DEFAULT '',
                crm_status VARCHAR(20) NOT NULL DEFAULT '',
                crm_id VARCHAR(40) NOT NULL DEFAULT '',
                crm_error TEXT NULL,
                mail_status VARCHAR(20) NOT NULL DEFAULT '',
                tg_status VARCHAR(20) NOT NULL DEFAULT '',
                payload LONGTEXT NULL,
                PRIMARY KEY (id),
                KEY created_at (created_at)
            ) {$charset};"
        );

        update_option('kfcwp_db_version', self::DB_VERSION, false);
    }

    public static function maybe_install()
    {
        if (get_option('kfcwp_db_version') !== self::DB_VERSION) {
            self::install();
        }
    }

    public static function add(array $row)
    {
        global $wpdb;

        self::maybe_install();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own log table, no core API for it and caching is not applicable
        $wpdb->insert(
            self::table(),
            [
                'created_at'  => current_time('mysql'),
                'form_id'     => (int) ($row['form_id'] ?? 0),
                'lead_type'   => self::cut($row['lead_type'] ?? '', 190),
                'lead_name'   => self::cut($row['lead_name'] ?? '', 190),
                'phone'       => self::cut($row['phone'] ?? '', 60),
                'email'       => self::cut($row['email'] ?? '', 190),
                'product'     => self::cut($row['product'] ?? '', 255),
                'crm_status'  => self::cut($row['crm_status'] ?? '', 20),
                'crm_id'      => self::cut($row['crm_id'] ?? '', 40),
                'crm_error'   => (string) ($row['crm_error'] ?? ''),
                'mail_status' => self::cut($row['mail_status'] ?? '', 20),
                'tg_status'   => self::cut($row['tg_status'] ?? '', 20),
                'payload'     => wp_json_encode($row['payload'] ?? [], JSON_UNESCAPED_UNICODE),
            ]
        );

        self::prune();
    }

    public static function recent($limit = 100)
    {
        global $wpdb;

        self::maybe_install();

        $table = self::table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own log table, no core API for it and caching is not applicable
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT %d', $table, $limit));
    }

    protected static function prune()
    {
        global $wpdb;

        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own log table, no core API for it and caching is not applicable
        $edge  = (int) $wpdb->get_var(
            $wpdb->prepare('SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', $table, self::KEEP_ROWS)
        );

        if ($edge > 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own log table, no core API for it and caching is not applicable
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE id <= %d', $table, $edge));
        }
    }

    protected static function cut($value, $length)
    {
        return function_exists('mb_substr')
            ? mb_substr((string) $value, 0, $length)
            : substr((string) $value, 0, $length);
    }
}
