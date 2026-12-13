<?php
namespace MARR;
if (!defined('ABSPATH')) { exit; }
require_once MARR_DIR . 'resources/settings/DerivedValues.php';
require_once MARR_DIR . 'resources/settings/ValidationRules.php';
/** Stable data/API facade over rebuilt schema, validation and durable persistence. */
final class Settings {
    use SettingsDerivedValues;
    use SettingsValidationRules;
    const OPTION = 'marr_settings';
    const PROMPT_POLICY_VERSION = '2026-08-17.1';
    public static function defaults() { return \MARR\Rebuild\Settings\Schema::defaults(); }
    public static function all() {
        $saved = get_option(self::OPTION, array());
        $value = array_merge(self::defaults(), is_array($saved) ? $saved : array());
        $value['prompt_policy_version'] = self::PROMPT_POLICY_VERSION;
        $value['use_wp_cron_fallback'] = 1;
        foreach (array('internal_links_observation_enabled','internal_links_auto_apply_enabled','internal_links_url_inspection_enabled') as $key) { $value[$key] = 0; }
        if (class_exists(__NAMESPACE__ . '\\Budget_Policy')) { $value['per_run_budget_usd'] = number_format(Budget_Policy::managed_per_run_cap_usd($value), 6, '.', ''); }
        $value['decision_engine_enabled'] = $value['decision_auto_selection_enabled'] = self::managed_decision_state($value);
        return $value;
    }
    public static function get($key, $fallback = null) { $all = self::all(); return array_key_exists($key, $all) ? $all[$key] : $fallback; }
    public static function save(array $raw) { return self::save_input($raw, array_keys($raw)); }
    public static function save_partial(array $raw) { return self::save_input(array_merge(self::all(), $raw), array_keys($raw)); }
    private static function save_input(array $raw, array $provided) {
        $valid = \MARR\Rebuild\Settings\Schema::validate($raw, $provided);
        if (is_wp_error($valid)) { return $valid; }
        $normalized = self::normalize_input($raw, $provided);
        if (is_wp_error($normalized)) { return $normalized; }
        list($current, $clean, $gsc_changed, $decision_changed) = $normalized;
        $owner = '';
        if ($gsc_changed && class_exists(__NAMESPACE__ . '\\GSC_Detail')) {
            $owner = wp_generate_uuid4();
            if (!DB::acquire_named_lock('marr_gsc_detail_lock', $owner, 300)) { return new \WP_Error('marr_settings_gsc_locked', 'GSC日次詳細同期が進行中のため、Search Consoleプロパティは変更しません。同期完了後にもう一度保存してください。'); }
        }
        try {
            if ($gsc_changed && class_exists(__NAMESPACE__ . '\\GSC_Detail')) {
                $reset = GSC_Detail::reset_cache();
                if (is_wp_error($reset)) { return $reset; }
            }
            if ($decision_changed && !Decision::invalidate('意思決定入力設定が変更されたため、統合意思決定を再計算します。')) { return new \WP_Error('marr_settings_invalidation_failed', '統合意思決定の安全状態を保存できないため、設定変更を保存しません。'); }
            if (!self::write_settings_verified($clean)) { return new \WP_Error('marr_settings_save_failed', '設定をデータベースへ確実に保存できませんでした。変更は有効化しません。'); }
            $cron = Plugin::instance()->sync_cron_schedule();
            if (is_wp_error($cron) || false === $cron) {
                // The durable save is complete. A later Owner may already have
                // changed it, so schedule failure must never restore an old snapshot.
                return new \WP_Error('marr_settings_cron_failed', '設定は保存されましたが、自動チェックの予定を同期できませんでした。最新の設定を再読み込みし、自動チェックの予定を確認してください。', array('settings_saved' => true, 'schedule_synced' => false));
            }
            if (!DB::delete_state_option_verified('marr_auto_defer')) { DB::event(0, 'warning', 'settings_auto_defer_clear_failed', '設定は保存されましたが、自動チェックの延期状態を削除して読み戻し確認できませんでした。'); }
            return $clean;
        } finally {
            if ($owner !== '' && !DB::release_named_lock('marr_gsc_detail_lock', $owner)) { DB::event(0, 'warning', 'settings_gsc_lock_release_failed', 'GSCプロパティ変更ロックを解放できませんでした。TTL失効まで同期を停止します。'); }
        }
    }
    private static function write_settings_verified(array $settings) { return \MARR\Rebuild\Settings\VerifiedOptionStore::write($settings); }
    public static function set_worker_user_verified($user_id) { $s = self::all(); $s['worker_user_id'] = max(0, (int)$user_id); return self::write_settings_verified($s); }
    public static function set_enabled_verified($enabled) {
        if ($enabled && !DB::delete_state_option_verified('marr_auto_defer')) { return false; }
        $s = self::all(); $s['enabled'] = $enabled ? 1 : 0; return self::write_settings_verified($s);
    }
    public static function set_editorial_understanding_confirmation_verified($signature, $confirmed_at) {
        $signature = strtolower(trim((string)$signature)); $confirmed_at = trim((string)$confirmed_at);
        if (!preg_match('/^[a-f0-9]{64}$/', $signature) || $confirmed_at === '') { return false; }
        $s = self::all(); $s['editorial_understanding_confirmed_signature'] = $signature; $s['editorial_understanding_confirmed_at'] = $confirmed_at; return self::write_settings_verified($s);
    }
}
