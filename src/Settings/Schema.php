<?php
namespace MARR\Rebuild\Settings;
if (!defined('ABSPATH')) { exit; }
final class Schema {
    public static function defaults() {
        $factory = require MARR_DIR . 'resources/settings/defaults.php';
        return $factory();
    }
    /** Reject malformed supplied scalar fields before coercion or any write. */
    public static function validate(array $input, array $provided) {
        $known = self::defaults();
        foreach (array('paid_generation_enabled','monthly_budget_primary','trial_budget_primary') as $virtual) { $known[$virtual] = ''; }
        foreach ($provided as $key) {
            if ('article_presentation' === $key) {
                if (null !== ($input[$key] ?? null) && !is_array($input[$key])) { return new \WP_Error('marr_presentation_input', '記事の書き方の入力形式を確認できません。以前の設定は保持しています。'); }
                continue;
            }
            // Preserve the established dedicated Google/email error codes from the normalization rules.
            if (in_array($key, array('gsc_site_url','ga4_property_id','notification_email'), true)) { continue; }
            if (array_key_exists($key, $known) && isset($input[$key]) && !is_scalar($input[$key])) {
                return new \WP_Error('marr_settings_input_invalid', \MARR\Admin_UI_Format::text('入力の形式を確認できません。画面を再読み込みし、内容を確認してもう一度操作してください。この操作による変更は行っていません。'));
            }
        }
        return true;
    }
}
