<?php
namespace MARR\Rebuild\Support;
if (!defined('ABSPATH')) { exit; }
final class DatabaseFailure {
    public static function message() {
        $locale = function_exists('aedfw_effective_admin_ui_locale') ? aedfw_effective_admin_ui_locale() : 'en_US';
        return strpos($locale, 'ja') === 0
            ? 'データベース処理を完了できませんでした。保存状態を確認し、時間を置いて再度お試しください。続く場合は「技術情報」の診断を確認してください。'
            : 'The database operation could not be completed. Check the saved state and try again shortly. If the problem continues, review Diagnostics in Technical Information.';
    }
    public static function asError() { return new \WP_Error('marr_database_unavailable', self::message()); }
    public static function admin() { wp_die(esc_html(self::message()), '', array('response' => 503, 'back_link' => true)); }
    public static function ajax(array $state = array()) { wp_send_json_error(array_merge($state, array('message' => self::message())), 503); }
}
