<?php
/**
 * Видалення плагіна: зносимо налаштування, журнал і локи від дублів.
 *
 * @package KeyCRMFormCatcher
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

delete_option('kfcwp_settings');
delete_option('kfcwp_db_version');
delete_transient('kfcwp_sources');

$kfcwp_table = $wpdb->prefix . 'kfcwp_log';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing the plugin own log table on uninstall
$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $kfcwp_table));

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- removing the plugin duplicate locks on uninstall
$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
        $wpdb->esc_like('kfcwp_lock_') . '%'
    )
);
