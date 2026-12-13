<?php
namespace MARR\Rebuild\Settings;
if (!defined('ABSPATH')) { exit; }
/** An unchanged update may return false; compare the uncached durable row instead. */
final class VerifiedOptionStore {
    public static function write(array $value) {
        global $wpdb;
        update_option(\MARR\Settings::OPTION, $value, false);
        $wpdb->last_error = '';
        $stored = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, \MARR\Settings::OPTION));
        if ($wpdb->last_error !== '' || !is_string($stored)) { return false; }
        $expected = maybe_serialize($value);
        if (!hash_equals(hash('sha256', $expected), hash('sha256', $stored))) { return false; }
        // Refresh the WordPress cache only after the durable value is confirmed.
        wp_cache_delete(\MARR\Settings::OPTION, 'options');
        wp_cache_delete('alloptions', 'options');
        return true;
    }
}
