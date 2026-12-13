<?php
namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Product-scoped SDK locale adapter; the pinned SDK vendor tree is untouched. */
final class Freemius_Menu_Localization {
    private static $registered = false;
    private static $rendering_notice = false;
    private static $notice_contract = null;
    private static $notice_templates = null;
    private static $composition_contract = null;
    public static function register() {
        self::sync_product_phrases();
        if ( self::$registered ) { return; }
        self::$registered = true;
        add_filter( 'fs_show_admin_notice_ai-editorial-desk-for-wp', array( __CLASS__, 'render_cached_notice' ), PHP_INT_MAX, 2 );
        add_action( 'admin_init', array( __CLASS__, 'sync_product_phrases' ), PHP_INT_MAX );
        add_action( 'admin_menu', array( __CLASS__, 'relabel_submenu_labels' ), PHP_INT_MAX );
        add_filter( 'gettext', array( __CLASS__, 'filter_sdk_gettext' ), 30, 3 );
        add_filter( 'gettext_with_context', array( __CLASS__, 'filter_sdk_gettext_with_context' ), 30, 4 );
        add_filter( 'gettext', array( __CLASS__, 'filter_sdk_composition_gettext' ), 40, 3 );
        // The SDK assembles these reason sentences with raw module enums before
        // rendering. Its official product hook is the complete-message boundary.
        add_filter( 'fs_uninstall_reasons_ai-editorial-desk-for-wp', array( __CLASS__, 'localize_uninstall_reasons' ), PHP_INT_MAX );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_sdk_adapter' ), PHP_INT_MAX );
        add_filter( 'human_time_diff', array( __CLASS__, 'sdk_human_time_diff' ), PHP_INT_MAX, 4 );
        // The SDK's documented instance template filters establish an output
        // owner before generic dialogs are moved from that page into <body>.
        add_filter( 'fs_templates/account.php_ai-editorial-desk-for-wp', array( __CLASS__, 'mark_owned_account_output' ), 1 );
        add_filter( 'fs_has_paid_plan_account_ai-editorial-desk-for-wp', array( __CLASS__, 'guard_missing_sync_plan_notice' ), PHP_INT_MAX );
        add_action( 'fs_account_page_load_before_departure_ai-editorial-desk-for-wp', array( __CLASS__, 'guard_missing_account_plan' ) );
        foreach ( array( 'connect.php', 'pricing.php', 'checkout.php', 'contact.php', 'add-ons.php' ) as $template ) {
            add_filter( 'fs_templates/' . $template . '_ai-editorial-desk-for-wp', static function ( $html ) use ( $template ) { return self::mark_owned_main_template_output( $html, $template ); }, 1 );
        }
    }

    public static function sync_product_phrases() {
        if ( ! function_exists( 'fs_override_i18n' ) || ! class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' ) ) { return; }
        // The official API assigns this product's source phrases to its domain.
        // Both locales use the shared catalog filter, irrespective of WP locale.
        // Reapply all keys, so an earlier Japanese override cannot survive EN.
        fs_override_i18n( Admin_UI_Localization::sdk_overrides(), 'ai-editorial-desk-for-wp' );
    }

    private static function owned_account_sdk() {
        global $pagenow;
        if ( 'admin.php' !== $pagenow || ! current_user_can( 'manage_options' ) || ! function_exists( 'aedfw_fs' ) || ! class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' ) ) { return null; }
        $page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? wp_unslash( $_GET['page'] ) : '';
        if ( 'marr-rewriter-account' !== $page ) { return null; }
        $fs = aedfw_fs();
        if ( ! is_object( $fs ) || ! method_exists( $fs, 'get_id' ) || ! method_exists( $fs, 'get_slug' ) || ! method_exists( $fs, 'is_admin_page' ) || '37250' !== (string) $fs->get_id() || 'ai-editorial-desk-for-wp' !== $fs->get_slug() || ! $fs->is_admin_page( 'account' ) ) { return null; }
        return $fs;
    }

    /** Keep native sync; this official gate wraps only its plan-dependent notices. */
    public static function guard_missing_sync_plan_notice( $has_paid_plan ) {
        if ( true !== $has_paid_plan || ! function_exists( 'fs_get_action' ) || 'ai-editorial-desk-for-wp_sync_license' !== fs_get_action() ) { return $has_paid_plan; }
        $fs = self::owned_account_sdk();
        if ( null === $fs ) { return $has_paid_plan; }
        $plan = $fs->is_trial() ? $fs->get_trial_plan() : $fs->get_plan();
        return is_object( $plan ) ? $has_paid_plan : false;
    }

    /** Guard before SDK template evaluation; its output filter runs too late. */
    public static function guard_missing_account_plan() {
        global $hook_suffix;
        $fs = self::owned_account_sdk();
        if ( null === $fs || ! is_string( $hook_suffix ) || '' === $hook_suffix ) { return; }
        if ( is_object( $fs->get_plan() ) && ( ! $fs->is_trial() || is_object( $fs->get_trial_plan() ) ) ) { return; }
        $callback = array( $fs, '_account_page_render' );
        $priority = has_action( $hook_suffix, $callback );
        // Keep the SDK load hook, edit handlers and every unrelated callback.
        if ( false === $priority || ! remove_action( $hook_suffix, $callback, $priority ) ) { return; }
        add_action( $hook_suffix, array( __CLASS__, 'render_account_metadata_unavailable' ), $priority );
    }

    public static function render_account_metadata_unavailable() {
        $fs = self::owned_account_sdk();
        if ( null === $fs ) { return; }
        $ja = Admin_UI_Localization::japanese_selected();
        $text = $ja ? array(
            'account' => 'アカウント', 'unavailable' => 'プランの詳細を取得できません。接続状態とPremium利用権の確認結果は以下のとおりです。',
            'connection' => '接続状態', 'connected' => '接続済み', 'disconnected' => '未接続',
            'premium' => 'Premium利用権', 'available' => '確認済み', 'unavailable_access' => '未確認',
            'sync' => 'ライセンスを同期', 'return' => 'Editorial Task Advisorへ戻る',
        ) : array(
            'account' => 'Account', 'unavailable' => 'Plan details are unavailable. Your connection status and Premium entitlement confirmation are shown below.',
            'connection' => 'Connection', 'connected' => 'Connected', 'disconnected' => 'Not connected',
            'premium' => 'Premium entitlement', 'available' => 'Confirmed', 'unavailable_access' => 'Not confirmed',
            'sync' => 'Sync License', 'return' => 'Return to Editorial Task Advisor',
        );
        $html = '<div class="wrap fs-section"><h1>' . esc_html( $text['account'] ) . '</h1><div class="notice notice-warning inline"><p>' . esc_html( $text['unavailable'] ) . '</p></div>';
        $html .= '<dl><dt>' . esc_html( $text['connection'] ) . '</dt><dd>' . esc_html( $text[ $fs->is_registered() ? 'connected' : 'disconnected' ] ) . '</dd>';
        $html .= '<dt>' . esc_html( $text['premium'] ) . '</dt><dd>' . esc_html( $text[ $fs->can_use_premium_code() ? 'available' : 'unavailable_access' ] ) . '</dd></dl><p>';
        if ( method_exists( $fs, '_get_sync_license_url' ) ) {
            $html .= '<a class="button" href="' . esc_url( $fs->_get_sync_license_url() ) . '">' . esc_html( $text['sync'] ) . '</a> ';
        }
        $html .= '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=marr-rewriter' ) ) . '">' . esc_html( $text['return'] ) . '</a></p></div>';
        echo wp_kses( self::mark_owned_main_template_output( $html, 'account.php' ), array(
            'div' => array( 'class' => true, 'data-aedfw-sdk-page' => true, 'lang' => true ),
            'h1'  => array(),
            'p'   => array(),
            'dl'  => array(),
            'dt'  => array(),
            'dd'  => array(),
            'a'   => array( 'class' => true, 'href' => true ),
        ), array( 'https', 'http' ) );
    }

    private static function owned_sdk_context() {
        // Page location is insufficient: plugins.php contains many products,
        // and a foreign product can emit a notice on our Account page. Resolve
        // the owner from the actual pinned phrase/template invocation first.
        foreach ( debug_backtrace( 0, 24 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- bounded ownership inspection, never logged.
            $function = $frame['function'] ?? '';
            if ( in_array( $function, array( '_fs_text_inline', '_fs_text_x_inline' ), true ) ) {
                $position = '_fs_text_x_inline' === $function ? 3 : 2;
                $slug = (string) ( $frame['args'][ $position ] ?? 'freemius' );
                if ( 'freemius' !== $slug && '' !== $slug ) { return 'ai-editorial-desk-for-wp' === $slug; }
            }
            if ( ! in_array( $function, array( 'fs_require_template', 'fs_get_template' ), true ) ) { continue; }
            $vars = $frame['args'][1] ?? null;
            if ( ! is_array( $vars ) ) { continue; }
            if ( isset( $vars['manager_id'] ) ) { return 'ai-editorial-desk-for-wp' === (string) $vars['manager_id']; }
            if ( isset( $vars['id'] ) ) { return '37250' === (string) $vars['id']; }
        }
        // Nested callbacks may emit another SDK product while this notice is
        // being rendered. An explicit nearest owner always wins; only a truly
        // unqualified call may inherit this bounded own-notice render scope.
        if ( self::$rendering_notice ) { return true; }
        // Unknown/shared domain calls retain their WordPress/SDK translation.
        // An owned route alone never grants ownership to another SDK product.
        return false;
    }

    /** The interval is SDK-owned when composed into a bound license message. */
    public static function sdk_human_time_diff( $original, $difference, $from = 0, $to = 0 ) {
        if ( ! self::owned_sdk_context() || ! class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' ) ) { return $original; }
        $difference = abs( (int) $difference );
        $units = array(
            array( 31536000, '年', 'year' ), array( 2592000, 'か月', 'month' ),
            array( 604800, '週間', 'week' ), array( 86400, '日', 'day' ),
            array( 3600, '時間', 'hour' ), array( 60, '分', 'minute' ), array( 1, '秒', 'second' ),
        );
        foreach ( $units as $unit ) {
            if ( $difference < $unit[0] && 1 !== $unit[0] ) { continue; }
            $count = max( 1, (int) round( $difference / $unit[0] ) );
            return Admin_UI_Localization::japanese_selected()
                ? $count . $unit[1]
                : $count . ' ' . $unit[2] . ( 1 === $count ? '' : 's' );
        }
        return $original;
    }

    private static function composition_contract() {
        if ( null !== self::$composition_contract ) { return self::$composition_contract; }
        $path = dirname( __DIR__ ) . '/languages/editorial-task-advisor-sdk-composition.json';
        $data = is_file( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        self::$composition_contract = is_array( $data ) ? $data : array();
        return self::$composition_contract;
    }

    /** A gerund status and an action inside a confirmation are distinct roles. */
    public static function filter_sdk_composition_gettext( $translated, $text, $domain ) {
        if ( ! in_array( (string) $domain, array( 'freemius', 'ai-editorial-desk-for-wp' ), true ) || ! self::owned_sdk_context() || ! class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' ) ) { return $translated; }
        $owned_template = ''; $owned_vars = array();
        foreach ( debug_backtrace( 0, 24 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- bounded ownership only, never logged.
            if ( ! in_array( $frame['function'] ?? '', array( 'fs_require_template', 'fs_get_template' ), true ) ) { continue; }
            $vars = $frame['args'][1] ?? null;
            $owned_template = is_array( $vars ) && '37250' === (string) ( $vars['id'] ?? '' ) ? (string) ( $frame['args'][0] ?? '' ) : '';
            if ( $owned_template ) { $owned_vars = $vars; }
            break;
        }
        if ( ! $owned_template ) { return $translated; }
        $contract = self::composition_contract();
        $roles = in_array( $owned_template, array( 'forms/subscription-cancellation.php', 'account.php' ), true ) ? ( $contract['subscription_confirmation_roles'] ?? array() ) : ( $contract['template_module_presentation'][ $owned_template ] ?? array() );
        // The pinned SDK reuses an uninstall sentence for the plugin's actual
        // deactivation entrance. Replace only that complete presentation role;
        // license deactivation, subscription choices and native actions remain
        // unchanged. No route-based ownership or shared-source rewrite occurs.
        if ( 'forms/subscription-cancellation.php' === $owned_template && isset( $owned_vars['is_license_deactivation'] ) && false === $owned_vars['is_license_deactivation'] ) {
            $roles = array_merge( (array) $roles, (array) ( $contract['plugin_deactivation_subscription_roles'] ?? array() ) );
        }
        foreach ( (array) $roles as $role ) {
            if ( (string) ( $role['source'] ?? '' ) === (string) $text ) { return (string) $role[ Admin_UI_Localization::effective_locale() ]; }
        }
        return $translated;
    }

    /** Complete reason UI by stable SDK reason id; no saved answer is touched. */
    public static function localize_uninstall_reasons( $groups ) {
        if ( ! is_array( $groups ) || ! class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' ) ) { return $groups; }
        $contract = self::composition_contract();
        $locale = Admin_UI_Localization::effective_locale();
        $state = Admin_UI_Localization::state();
        foreach ( $groups as &$reasons ) {
            if ( ! is_array( $reasons ) ) { continue; }
            foreach ( $reasons as &$reason ) {
                if ( ! is_array( $reason ) ) { continue; }
                $id = (string) ( $reason['id'] ?? '' );
                if ( ! isset( $contract['reasons'][ $id ][ $locale ] ) ) { continue; }
                $row = $contract['reasons'][ $id ][ $locale ];
                // Typed module enum is localized in this complete sentence,
                // rather than being substituted as raw "plugin" into Japanese.
                $reason['text'] = '<span data-aedfw-sdk-module="37250" data-aedfw-sdk-ui-locale="' . esc_attr( $locale ) . '" data-aedfw-sdk-ui-epoch="' . esc_attr( $state['localePreferenceEpoch'] ) . '" lang="' . self::sdk_language_tag( $locale ) . '">' . esc_html( $row['text'] ) . '</span>';
                if ( isset( $row['placeholder'] ) && ! empty( $reason['input_type'] ) ) { $reason['input_placeholder'] = esc_attr( $row['placeholder'] ); }
                // id/input_type/internal_message are SDK control data. User
                // response fields are generated later and are never rewritten.
            }
            unset( $reason );
        }
        unset( $reasons );
        return $groups;
    }

    /** Server Display language is also the plugins.php dynamic SDK source. */
    public static function enqueue_sdk_adapter() {
        global $pagenow;
        // This adapter uses the same capability boundary as its read-only
        // locale endpoint. Native plugins-only roles keep their SDK behavior.
        if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) { return; }
        $page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? wp_unslash( $_GET['page'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( ! in_array( $pagenow, array( 'plugins.php', 'update-core.php' ), true ) && 'marr-rewriter' !== $page && 0 !== strpos( $page, 'marr-rewriter-' ) ) { return; }
        if ( ! function_exists( 'wp_enqueue_script' ) || ! function_exists( 'wp_localize_script' ) || ! class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' ) ) { return; }
        $url = defined( 'MARR_URL' ) ? MARR_URL : ( function_exists( 'plugins_url' ) ? plugins_url( '../', __FILE__ ) : '' );
        wp_enqueue_script( 'aedfw-sdk-locale', $url . 'assets/sdk-locale.js', array(), defined( 'MARR_VERSION' ) ? MARR_VERSION : '0.10.55', true );
        $messages = Admin_UI_Localization::javascript_catalog();
        $contract = self::composition_contract();
        $messages['localeChecking'] = (string) ( $contract['messages']['localeChecking'][ Admin_UI_Localization::effective_locale() ] ?? '' );
        $messages['localeFramePending'] = (string) ( $contract['messages']['localeFramePending'][ Admin_UI_Localization::effective_locale() ] ?? '' );
        wp_localize_script( 'aedfw-sdk-locale', 'AEDFWSdkLocale', array_merge( Admin_UI_Localization::state(), array(
            'moduleId' => '37250',
            'snooze' => $contract['snooze'][ Admin_UI_Localization::effective_locale() ] ?? array(),
            'formPresentation' => $contract['body_form_presentation'][ Admin_UI_Localization::effective_locale() ] ?? array(),
            'localeStateUrl' => admin_url( 'admin-ajax.php' ),
            'localeStateAction' => 'marr_locale_state',
            'localeStateNonce' => wp_create_nonce( 'marr_locale_state' ),
            'messages' => array_intersect_key( $messages, array_flip( array( 'localeChangedUnsaved', 'localeReload', 'localeRecheckFailed', 'localeChecking', 'localeFramePending' ) ) ),
        ) ) );
    }

    /** Annotate actual product template output; never infer ownership by route. */
    public static function mark_owned_template_output( $html ) {
        if ( ! is_string( $html ) || ! class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' ) ) { return $html; }
        $state = Admin_UI_Localization::state();
        $attributes = ' data-aedfw-sdk-module="37250" data-aedfw-sdk-ui-locale="' . esc_attr( $state['uiLocale'] ) . '" data-aedfw-sdk-ui-epoch="' . esc_attr( $state['localePreferenceEpoch'] ) . '" lang="' . self::sdk_language_tag( $state['uiLocale'] ) . '"';
        return preg_replace_callback( '~(<script\\b[^>]*>)(.*?)(</script>)~is', static function ( $match ) use ( $attributes ) {
            $script = $match[2];
            $upgrade = self::render_premium_upgrade_metadata( $script );
            if ( $upgrade !== $script ) { return $match[1] . $upgrade . $match[3]; }
            // Subscription confirmation has no AJAX/module variable: its
            // pinned template exposes the numeric instance in the modal class.
            if ( false !== strpos( $script, '<div class="fs-modal fs-modal-subscription-cancellation fs-modal-subscription-cancellation-37250"' ) && false !== strpos( $script, 'function showModal(' ) ) {
                $script = preg_replace( '~(<div class="fs-modal fs-modal-subscription-cancellation fs-modal-subscription-cancellation-37250")(>)~', '$1' . $attributes . ' data-aedfw-sdk-form="subscription_confirmation"$2', $script, 1 );
                return $match[1] . $script . $match[3];
            }
            // Both technical module and exact AJAX action are necessary. These
            // are evidence only: routing/action/nonce values remain untouched.
            if ( ! preg_match( '~(?:module_id\\s*:\\s*|moduleID\\s*=\\s*)[\'"]37250[\'"]~', $script ) ) { return $match[0]; }
            if ( preg_match( '~[\'"]fs_submit_uninstall_reason_37250[\'"]~', $script ) ) {
                $script = self::render_feedback_presentation( $script );
            }
            $forms = array(
                'submit_uninstall_reason' => 'fs-modal-deactivation-feedback',
                'activate_license' => 'fs-modal-license-activation fs-modal-license-activation-ai-editorial-desk-for-wp',
                'change_user' => 'fs-modal-change-user fs-modal-change-user-ai-editorial-desk-for-wp',
                'set_data_debug_mode' => 'fs-modal-developer-license-debug-mode fs-modal-developer-license-debug-mode-ai-editorial-desk-for-wp',
                'update_email_address' => 'fs-modal-email-address-update',
                'resend_license_key' => 'fs-modal-license-key-resend',
                'start_trial' => 'fs-modal-license-key-resend',
            );
            foreach ( $forms as $action => $class ) {
                if ( ! preg_match( '~[\'"]fs_' . preg_quote( $action, '~' ) . '_37250[\'"]~', $script ) ) { continue; }
                $script = preg_replace( '~(<div class="fs-modal ' . preg_quote( $class, '~' ) . '(?: [^"<>]*)?")>~', '$1' . $attributes . ' data-aedfw-sdk-form="' . $action . '">', $script, 1 );
                $script = self::render_body_presentation( $script, $action );
                // These pinned SDK presentation selectors are shared by other
                // products. Narrow only this proven product script's bindings;
                // its AJAX actions, nonces, enums and contract logic are intact.
                if ( 'set_data_debug_mode' === $action ) {
                    $script = str_replace( "\$( '.debug-license-trigger' )", "\$( '[data-aedfw-sdk-account=\"37250\"] [data-aedfw-sdk-launcher=\"debug\"]' )", $script );
                } elseif ( 'change_user' === $action ) {
                    $script = str_replace( "\$( '#fs_change_user' )", "\$( '[data-aedfw-sdk-account=\"37250\"] [data-aedfw-sdk-launcher=\"change-user\"]' )", $script );
                } elseif ( 'update_email_address' === $action ) {
                    $script = str_replace( "'#fs_account_details .button-edit-email-address'", "'[data-aedfw-sdk-account=\"37250\"] [data-aedfw-sdk-launcher=\"edit-email\"]'", $script );
                    $script = str_replace( "\$( '.fs-new-email-address-input' )", "\$modal.find( '.fs-new-email-address-input' )", $script );
                }
                break;
            }
            return $match[1] . $script . $match[3];
        }, $html );
    }

    /** Complete feedback roles also render for native plugins-only users.
     * The enclosing script has proven module/action ownership. Only declared
     * presentation slots change; input values, technical duration codes and
     * native SDK handlers remain unchanged.
     */
    private static function render_feedback_presentation( $script ) {
        $contract = self::composition_contract();
        $locale = Admin_UI_Localization::effective_locale();
        $heading = $contract['feedback_instruction'][ $locale ] ?? '';
        $snooze = $contract['snooze'][ $locale ] ?? array();
        if ( ! is_string( $heading ) || '' === $heading || empty( $snooze['options'] ) ) { return $script; }
        $script = preg_replace_callback( '~(<div class="fs-modal-panel active" data-panel-id="reasons"><h3><strong>).*?(</strong></h3>)~s', static function ( $match ) use ( $heading ) {
            return $match[1] . esc_js( $heading ) . $match[2];
        }, $script, 1 );
        return preg_replace_callback( '~(<label[^<>]*class="feedback-from-snooze-label"[^<>]*><input[^<>]*class="feedback-from-snooze-checkbox"[^<>]*>\s*<span>).*?(</span><span[^<>]*>).*?(<select>)(.*?)(</select></span></label>)~s', static function ( $match ) use ( $snooze ) {
            $options = preg_replace_callback( '~(<option value="(3600|86400|604800|2592000)">).*?(</option>)~s', static function ( $option ) use ( $snooze ) {
                return $option[1] . esc_js( $snooze['options'][ $option[2] ] ) . $option[3];
            }, $match[4] );
            return $match[1] . esc_js( $snooze['during'] ) . $match[2] . esc_js( $snooze['for'] ) . ' ' . $match[3] . $options . $match[5];
        }, $script, 1 );
    }

    /** The SDK upgrade handler is shared require_once and can originate from
     * another product. Bind a complete own presentation to exact own metadata,
     * rather than relabeling another product's generic dialog or selectors.
     */
    private static function render_premium_upgrade_metadata( $script ) {
        if ( false === strpos( $script, '$premiumVersionCheckbox' ) || false !== strpos( $script, 'aedfwOwnedPremiumUpgrade' ) || ! function_exists( 'freemius' ) ) { return $script; }
        $fs = freemius( 37250 );
        if ( ! is_object( $fs ) || ! method_exists( $fs, 'get_plugin_basename' ) || ! $fs->is_premium() || $fs->has_any_active_valid_license() ) { return $script; }
        $basename = (string) $fs->get_plugin_basename();
        if ( '' === $basename || false === strpos( $script, 'input[type="checkbox"][value="' . $basename . '"]' ) ) { return $script; }
        $values = array();
        foreach ( array( 'plugin-name', 'pricing-url', 'new-version' ) as $key ) {
            if ( ! preg_match( '~\$premiumVersionCheckbox\.data\(\s*[\'"]' . preg_quote( $key, '~' ) . '[\'"]\s*,\s*("(?:[^"\\\\]|\\\\.)*")\s*\)~', $script, $value ) ) { return $script; }
            $values[ $key ] = json_decode( $value[1], true );
            if ( ! is_string( $values[ $key ] ) ) { return $script; }
        }
        $rows = self::composition_contract()['premium_upgrade_presentation'][ Admin_UI_Localization::effective_locale() ] ?? array();
        $state = Admin_UI_Localization::state();
        $config = array( 'basename' => $basename, 'values' => $values, 'rows' => $rows, 'locale' => $state['uiLocale'], 'epoch' => $state['localePreferenceEpoch'], 'renew' => is_object( $fs->_get_license() ) );
        $script .= "\n" . '(function($){$(function(){var aedfwOwnedPremiumUpgrade=' . wp_json_encode( $config ) . ';'
            . <<<'JS'
var c=aedfwOwnedPremiumUpgrade,checkboxes=Array.prototype.filter.call(document.querySelectorAll('input[type="checkbox"]'),function(n){return n.value===c.basename;});
if(!checkboxes.length||document.querySelector('[data-aedfw-sdk-form="premium_upgrade"]'))return;
checkboxes.forEach(function(n){n.setAttribute('data-aedfw-sdk-module','37250');n.setAttribute('data-aedfw-sdk-launcher','premium-upgrade');});
var modal=document.createElement('div');modal.className='fs-modal fs-modal-aedfw-premium-upgrade';modal.setAttribute('data-aedfw-sdk-module','37250');modal.setAttribute('data-aedfw-sdk-form','premium_upgrade');modal.setAttribute('data-aedfw-sdk-ui-locale',c.locale);modal.setAttribute('data-aedfw-sdk-ui-epoch',c.epoch);modal.setAttribute('lang',c.locale==='ja'?'ja':'en');modal.setAttribute('role','dialog');modal.setAttribute('aria-modal','true');modal.setAttribute('aria-hidden','true');modal.setAttribute('aria-labelledby','aedfw-premium-upgrade-title');
modal.innerHTML='<div class="fs-modal-dialog"><div class="fs-modal-header"><h4></h4><button type="button" class="fs-close"><i class="dashicons dashicons-no"></i></button></div><div class="fs-modal-body"><div class="fs-modal-panel active"><p></p></div></div><div class="fs-modal-footer"><a class="button button-primary button-renew-license"></a><button type="button" class="button button-secondary button-close"></button></div></div>';
modal.querySelector('h4').id='aedfw-premium-upgrade-title';modal.querySelector('h4').textContent=c.rows.heading;modal.querySelector('.fs-close').setAttribute('aria-label',c.rows.close);modal.querySelector('.button-close').textContent=c.rows.cancel;
var primary=modal.querySelector('.button-renew-license');primary.textContent=c.renew?c.rows.renew:c.rows.buy;primary.setAttribute('href',c.values['pricing-url']);
var name=document.createElement('span'),version=document.createElement('span'),link=document.createElement('a');name.textContent=c.values['plugin-name'];version.textContent=c.values['new-version'];link.textContent=c.renew?c.rows.renewLink:c.rows.buyLink;link.setAttribute('href',c.values['pricing-url']);
var slots=[name,link,version],p=modal.querySelector('p'),cursor=0;c.rows.message.replace(/%([123])\$s/g,function(token,index,offset){p.appendChild(document.createTextNode(c.rows.message.slice(cursor,offset)));p.appendChild(slots[Number(index)-1]);cursor=offset+token.length;return token;});p.appendChild(document.createTextNode(c.rows.message.slice(cursor)));document.body.appendChild(modal);
var returnFocus=null;function close(){modal.classList.remove('active');modal.setAttribute('aria-hidden','true');if(!document.querySelector('.fs-modal.active'))document.body.classList.remove('has-fs-modal');if(returnFocus&&document.contains(returnFocus))returnFocus.focus();}function open(target){returnFocus=target;modal.classList.add('active');modal.setAttribute('aria-hidden','false');document.body.classList.add('has-fs-modal');modal.querySelector('.fs-close').focus();}modal.addEventListener('keydown',function(event){if(!modal.classList.contains('active'))return;if(event.key==='Escape'){event.preventDefault();close();}else if(event.key==='Tab'){var fields=Array.prototype.slice.call(modal.querySelectorAll('button:not([disabled]),a[href]')),first=fields[0],last=fields[fields.length-1];if(event.shiftKey&&document.activeElement===first){event.preventDefault();last.focus();}else if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first.focus();}}});
modal.querySelectorAll('.fs-close,.button-close').forEach(function(n){n.addEventListener('click',close);});
document.addEventListener('click',function(event){var target=event.target,directOwn=checkboxes.indexOf(target)!==-1,own=directOwn;if(!own&&target.matches&&target.matches('[id*="select-all"]')){var table=target.closest('table'),expired=table&&Array.prototype.filter.call(table.querySelectorAll('tbody input[type="checkbox"].license-expired'),function(n){return !n.disabled;});own=!!(expired&&expired.length===1&&checkboxes.indexOf(expired[0])!==-1);}
if(!own||!target.checked)return;if(modal.hasAttribute('data-aedfw-sdk-render-blocked'))return;
var top=document.querySelector('#bulk-action-selector-top'),bottom=document.querySelector('#bulk-action-selector-bottom');if((top||bottom)&&(!top||top.value!=='update-selected')&&(!bottom||bottom.value!=='update-selected'))return;
if(!directOwn){var controlChecked=target.checked,toggle=event.shiftKey||$(target).data('wp-toggle'),modules=$(target).closest('table').children('tbody').filter(':visible').children().children('.check-column').find(':checkbox');modules.filter(':not(.license-expired)').prop('checked',function(){if($(this).is(':hidden,:disabled'))return false;if(toggle)return !this.checked;return !!controlChecked;});}
event.preventDefault();event.stopImmediatePropagation();open(target);
},true);
});})(jQuery);
JS;
        return $script;
    }

    /** Render complete declared body roles before SDK JavaScript appends them.
     * This shared server boundary also covers supported plugins-only roles;
     * it never depends on the manage_options-only locale endpoint.
     */
    private static function render_body_presentation( $script, $action ) {
        $contract = self::composition_contract();
        $locale = Admin_UI_Localization::effective_locale();
        $rows = $contract['body_form_presentation'][ $locale ] ?? array();
        $license_rows = $contract['license_form_presentation'][ $locale ] ?? array();
        // A native close/reopen must preserve exact unsent own fields. Initial
        // inputs are already empty; transport fields and SDK submit logic stay
        // unchanged. This is scoped to the proven action script, never vendor.
        if ( 'activate_license' === $action ) {
            if ( false === strpos( $script, 'aedfwReopening' ) ) {
            $script = str_replace( 'function showModal( evt ) {', 'function showModal( evt ) { var aedfwReopening = !!$modal.data("aedfw-own-opened"); $modal.data("aedfw-own-opened",true);', $script );
            foreach ( array( "$" . "licenseTypes.attr( 'checked', false );", "$" . "licensesDropdown.find( 'option:first' ).attr( 'selected', true ).trigger( 'change' );", "$" . "licenseTypes.filter( '[value=\"available\"]' ).click();" ) as $initial_selection ) {
                $script = str_replace( $initial_selection, 'if (!aedfwReopening) {' . $initial_selection . '}', $script );
            }
            }
            $script = str_replace( array( "$" . "otherLicenseKey.val( '' );", "$" . "licenseKeyInput.val( '' );" ), '/* AEDFW own unsent input retained on reopen. */', $script );
        } elseif ( 'resend_license_key' === $action ) {
            $script = str_replace( "$" . "emailInput.val('');", '/* AEDFW own unsent email retained on reopen. */', $script );
        }
        if ( 'resend_license_key' === $action ) {
            // Pinned modal header is a literal HTML presentation slot.
            $script = preg_replace_callback( '~(<a href="#!" class="fs-close" tabindex="3" title=")[^"]*(">)~', static function ( $match ) use ( $rows ) {
                return $match[1] . esc_js( $rows['dismiss'] ) . $match[2];
            }, $script, 1 );
        }
        if ( ! in_array( $action, array( 'activate_license', 'resend_license_key' ), true ) ) { return $script; }
        $variable = 'activate_license' === $action ? 'modalContentHtml' : 'contentHtml';
        return preg_replace_callback( '~(\b' . $variable . '\s*=\s*)("(?:[^"\\\\]|\\\\.)*")~s', static function ( $match ) use ( $action, $license_rows ) {
            $body = json_decode( $match[2], true );
            if ( ! is_string( $body ) ) { return $match[0]; }
            if ( 'resend_license_key' === $action ) {
                $body = preg_replace_callback( '~(<label><input\b[^>]*name="email-address"[^>]*value="([^"]+)"[^>]*>)\s*([^<]*)(</label>)~', static function ( $email ) {
                    $value = html_entity_decode( $email[2], ENT_QUOTES, 'UTF-8' );
                    if ( 'other' === $value || trim( html_entity_decode( $email[3], ENT_QUOTES, 'UTF-8' ) ) !== $value ) { return $email[0]; }
                    return $email[1] . ' <span data-aedfw-sdk-user-value="account-email">' . esc_html( $value ) . '</span>' . $email[4];
                }, $body );
            } else {
                $body = preg_replace_callback( '~(<label for="other_license_key_ai-editorial-desk-for-wp">)[^<]*(</label>)~', static function ( $label ) use ( $license_rows ) { return $label[1] . esc_html( $license_rows['other'] ) . ' ' . $label[2]; }, $body );
                $body = preg_replace_callback( '~(<input\b[^>]*id="other_license_key_ai-editorial-desk-for-wp"[^>]*placeholder=")[^"]*(")~', static function ( $input ) use ( $license_rows ) { return $input[1] . esc_attr( $license_rows['licenseKey'] ) . $input[2]; }, $body );
                // SDK getter reads its cached license collection. Plan lookup
                // explicitly forbids sync. Only already masked display data
                // is accessed; no secret key or provider operation is added.
                $fs = function_exists( 'freemius' ) ? freemius( 37250 ) : null;
                if ( is_object( $fs ) && method_exists( $fs, 'get_available_premium_licenses' ) ) {
                    foreach ( $fs->get_available_premium_licenses() as $license ) {
                        if ( $license->left() <= 0 ) { continue; }
                        $plan = $fs->_get_plan_by_id( $license->plan_id, false );
                        $plan_title = is_object( $plan ) ? (string) $plan->title : '';
                        $quota = 1 == $license->quota ? 'Single' : ( $license->is_unlimited() ? 'Unlimited' : (string) $license->quota );
                        $masked = html_entity_decode( $license->get_html_escaped_masked_secret_key(), ENT_QUOTES, 'UTF-8' );
                        $source = sprintf( '%s-Site %s License - %s', $quota, $plan_title, $masked );
                        $target_quota = 'Single' === $quota ? $license_rows['single'] : ( 'Unlimited' === $quota ? $license_rows['unlimited'] : $quota );
                        $target = sprintf( $license_rows['label'], $target_quota, $plan_title, $masked );
                        $receipt = ' data-aedfw-sdk-license-display="available" data-aedfw-sdk-license-quota="' . esc_attr( $target_quota ) . '" data-aedfw-sdk-license-plan="' . esc_attr( $plan_title ) . '" data-aedfw-sdk-license-masked="' . esc_attr( $masked ) . '"';
                        $id = preg_quote( (string) $license->id, '~' );
                        $body = preg_replace_callback( '~(<option\b[^>]*data-id=[\'"]' . $id . '[\'"][^>]*)(>)(.*?)(</option>)~s', static function ( $option ) use ( $source, $target, $receipt ) {
                            if ( html_entity_decode( $option[3], ENT_QUOTES, 'UTF-8' ) !== $source || false !== strpos( $option[1], 'data-aedfw-sdk-license-display=' ) ) { return $option[0]; }
                            return $option[1] . $receipt . $option[2] . esc_html( $target ) . $option[4];
                        }, $body );
                        $body = preg_replace_callback( '~<input\b[^>]*class="fs-available-license-key"[^>]*data-id="' . $id . '"[^>]*>~s', static function ( $input ) use ( $source, $target, $receipt ) {
                            if ( false !== strpos( $input[0], 'data-aedfw-sdk-license-display=' ) || ! preg_match( '~\bvalue="([^"]*)"~', $input[0], $value ) || html_entity_decode( $value[1], ENT_QUOTES, 'UTF-8' ) !== $source ) { return $input[0]; }
                            $html = preg_replace_callback( '~(\bvalue=")[^"]*(")~', static function ( $value ) use ( $target ) { return $value[1] . esc_attr( $target ) . $value[2]; }, $input[0], 1 );
                            return self::append_owned_attributes( $html, $receipt );
                        }, $body );
                    }
                }
            }
            return $match[1] . wp_json_encode( $body );
        }, $script, 1 );
    }

    /** HTML language follows the normalized independent product locale. */
    private static function sdk_language_tag( $locale ) {
        return 'ja' === $locale ? 'ja' : 'en';
    }

    /** Append presentation receipts before either valid void-tag ending. */
    private static function append_owned_attributes( $tag, $attributes ) {
        return preg_replace_callback( '~(\s*/?)>$~', static function ( $ending ) use ( $attributes ) {
            return $attributes . $ending[1] . '>';
        }, $tag, 1 );
    }

    /** Official instance page filters own these pinned outer UI containers.
     * Language applies only to the parent document; provider frames stay opaque.
     */
    public static function mark_owned_main_template_output( $html, $template ) {
        $html = self::mark_owned_template_output( $html );
        if ( ! is_string( $html ) ) { return $html; }
        $roots = array(
            'account.php' => 'class="wrap fs-section"',
            'connect.php' => 'id="fs_connect"',
            'contact.php' => 'id="fs_contact"',
            'pricing.php' => 'id="fs_pricing"',
            'add-ons.php' => 'id="fs_addons"',
            'checkout.php' => '(?:id="fs_checkout"|class="fs-checkout-process-redirect")',
        );
        if ( ! isset( $roots[ $template ] ) ) { return $html; }
        $language = self::sdk_language_tag( Admin_UI_Localization::effective_locale() );
        $html = preg_replace_callback( '~<div\b[^>]*\b' . $roots[ $template ] . '[^>]*>~', static function ( $root ) use ( $language ) {
            if ( false !== strpos( $root[0], 'data-aedfw-sdk-page=' ) ) { return $root[0]; }
            $tag = preg_replace( '~\s+lang=(["\']).*?\1~', '', $root[0] );
            return self::append_owned_attributes( $tag, ' data-aedfw-sdk-page="37250" lang="' . $language . '"' );
        }, $html, 1 );
        // The Contact document belongs to the provider. Describe that boundary
        // in the owned parent; never inspect or relabel its frame or consent.
        if ( 'contact.php' === $template && false === strpos( $html, 'data-aedfw-sdk-external-boundary=' ) ) {
            $text = self::composition_contract()['external_contact_boundary'][ Admin_UI_Localization::effective_locale() ] ?? '';
            if ( is_string( $text ) && '' !== $text ) {
                $html = preg_replace_callback( '~<div\b[^>]*\bid="fs_contact"[^>]*\bdata-aedfw-sdk-page="37250"[^>]*>~', static function ( $root ) use ( $text ) {
                    return $root[0] . '<p class="description" data-aedfw-sdk-external-boundary="contact">' . esc_html( $text ) . '</p>';
                }, $html, 1 );
            }
        }
        return $html;
    }

    /** Account launchers have shared SDK classes; mark their actual own output. */
    public static function mark_owned_account_output( $html ) {
        $html = self::mark_owned_main_template_output( $html, 'account.php' );
        if ( ! is_string( $html ) ) { return $html; }
        $language = self::sdk_language_tag( Admin_UI_Localization::effective_locale() );
        $html = preg_replace( '~(<div\\b[^>]*\\bid="fs_account")(>)~', '$1 data-aedfw-sdk-account="37250" lang="' . $language . '"$2', $html, 1 );
        $html = preg_replace( '~(<a\\b[^>]*\\bclass="debug-license-trigger")(>)~', '$1 data-aedfw-sdk-launcher="debug"$2', $html, 1 );
        // A bundle's table title is composed with ucfirst(raw module type).
        // Normalize this one complete owned role; plan/user/provider data in
        // the adjacent value cell and the SDK's technical enum are untouched.
        $contract = self::composition_contract();
        $title = $contract['body_form_presentation'][ Admin_UI_Localization::effective_locale() ]['bundlePlanTitle'] ?? '';
        $html = preg_replace_callback( '~(<tr\\b[^>]*class="fs-field-plan(?: [^\"]*)?"[^>]*>\\s*<td>\\s*<nobr>)(Plugin (?:Plan|プラン):)(</nobr>)~', static function ( $match ) use ( $title ) {
            return $match[1] . esc_html( $title ) . ':' . $match[3];
        }, $html );
        return preg_replace_callback( '~<input\\b[^>]*(?:\\bid="fs_change_user"|\\bclass="[^\"]*\\bbutton-edit-email-address\\b[^\"]*")[^>]*>~', static function ( $match ) {
            if ( false !== strpos( $match[0], 'data-aedfw-sdk-launcher=' ) ) { return $match[0]; }
            $kind = false !== strpos( $match[0], 'id="fs_change_user"' ) ? 'change-user' : 'edit-email';
            return self::append_owned_attributes( $match[0], ' data-aedfw-sdk-launcher="' . $kind . '"' );
        }, $html );
    }

    public static function filter_sdk_gettext( $translated, $text, $domain ) {
        if ( 'freemius' !== (string) $domain || ! self::owned_sdk_context() || ! class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' ) ) { return $translated; }
        if ( Admin_UI_Localization::english_selected() ) { return (string) $text; }
        return Admin_UI_Localization::translate_known( $text );
    }

    public static function filter_sdk_gettext_with_context( $translated, $text, $context, $domain ) {
        if ( 'freemius' !== (string) $domain || ! self::owned_sdk_context() || ! class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' ) ) { return $translated; }
        if ( Admin_UI_Localization::english_selected() ) { return (string) $text; }
        $map = Admin_UI_Localization::sdk_context_catalog();
        $key = (string) $context . "\x04" . (string) $text;
        return isset( $map[ $key ] ) ? (string) $map[ $key ] : self::filter_sdk_gettext( $translated, $text, $domain );
    }


    private static function notice_contract() {
        if ( null !== self::$notice_contract ) { return self::$notice_contract; }
        $path = dirname( __DIR__ ) . '/languages/sdk-cached-notices.json';
        $data = is_file( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        self::$notice_contract = is_array( $data ) ? $data : array();
        return self::$notice_contract;
    }

    /** Compile explicit SDK message variants; captured values remain data. */
    private static function notice_templates() {
        if ( null !== self::$notice_templates ) { return self::$notice_templates; }
        self::$notice_templates = array();
        $contract = self::notice_contract();
        foreach ( (array) ( $contract['templates'] ?? array() ) as $row ) {
            foreach ( array_unique( array( $row['source'], $row['ja'], $row['en_US'] ) ) as $variant ) {
                $cursor = 0; $regex = ''; $positions = array(); $next = 0;
                preg_match_all( '/%(?:(\d+)\$)?s/', $variant, $tokens, PREG_OFFSET_CAPTURE );
                foreach ( $tokens[0] as $i => $token ) {
                    $regex .= preg_quote( substr( $variant, $cursor, $token[1] - $cursor ), '~' ) . '(.*?)';
                    $positions[] = '' !== $tokens[1][ $i ][0] ? (int) $tokens[1][ $i ][0] - 1 : $next++;
                    $cursor = $token[1] + strlen( $token[0] );
                }
                $regex .= preg_quote( substr( $variant, $cursor ), '~' );
                self::$notice_templates[] = array( 'regex' => '~^' . $regex . '$~us', 'positions' => $positions, 'row' => $row );
            }
        }
        return self::$notice_templates;
    }

    /**
     * Cached notices may predate the Display language. Only a declared complete
     * message/template establishes ownership; fragment translation of an old
     * flattened sentence could translate a customer's name or saved title.
     */
    private static function cached_message_html( $html, $role = 'message' ) {
        $plain = html_entity_decode( (string) $html, ENT_QUOTES, 'UTF-8' );
        if ( false !== strpos( $plain, '<' ) || false !== strpos( $plain, '>' ) ) { return null; }
        $contract = self::notice_contract(); $locale = Admin_UI_Localization::effective_locale();
        $key = 'title' === $role ? 'titles' : 'exact_messages';
        foreach ( (array) ( $contract[ $key ] ?? array() ) as $row ) {
            if ( in_array( $plain, array( $row['source'], $row['ja'], $row['en_US'] ), true ) ) { return esc_html( $row[ $locale ] ); }
        }
        if ( 'title' === $role ) { return null; }
        foreach ( self::notice_templates() as $template ) {
            if ( ! preg_match( $template['regex'], $plain, $captures ) ) { continue; }
            array_shift( $captures ); $values = array(); $consistent = true;
            foreach ( $captures as $i => $capture ) {
                $position = $template['positions'][ $i ];
                if ( isset( $values[ $position ] ) && $values[ $position ] !== $capture ) { $consistent = false; break; }
                $values[ $position ] = $capture;
            }
            if ( ! $consistent ) { continue; }
            // Translate stable literals first, then insert only typed data.
            $target = $template['row'][ $locale ]; $next = 0;
            return preg_replace_callback( '/%(?:(\d+)\$)?s/', static function ( $token ) use ( $values, &$next ) {
                $position = isset( $token[1] ) && '' !== $token[1] ? (int) $token[1] - 1 : $next++;
                return '<span data-aedfw-locale-preserve="user-content">' . esc_html( $values[ $position ] ?? '' ) . '</span>';
            }, $target );
        }
        return null;
    }

    private static function action_label( $original ) {
        $plain = trim( html_entity_decode( wp_strip_all_tags( (string) $original ), ENT_QUOTES, 'UTF-8' ) );
        $contract = self::notice_contract(); $locale = Admin_UI_Localization::effective_locale();
        foreach ( (array) ( $contract['actions'] ?? array() ) as $row ) {
            if ( in_array( $plain, array_merge( array( $row['source'], $row['ja'], $row['en_US'] ), (array) ( $row['aliases'] ?? array() ) ), true ) ) { return (string) $row[ $locale ]; }
        }
        return null;
    }

    private static function fallback_notice_html( $original ) {
        $contract = self::notice_contract(); $locale = Admin_UI_Localization::effective_locale();
        $fallback = $contract['fallback'];
        $html = esc_html( $fallback['message'][ $locale ] ) . ' <a href="' . esc_attr( admin_url( 'admin.php?page=marr-rewriter-account' ) ) . '">' . esc_html( $fallback['account'][ $locale ] ) . '</a>';
        $safe = fs_html_get_sanitized_html( (string) $original );
        if ( preg_match_all( '~<(a|button)\b((?:[^"\'<>]|"[^"]*"|\'[^\']*\')*)>(.*?)</\1>~isu', $safe, $actions, PREG_SET_ORDER ) ) {
            foreach ( $actions as $action ) {
                $label = self::action_label( $action[3] );
                if ( null !== $label ) {
                    // Known SDK actions retain their meaning and original
                    // sanitized href/class/data/id/target/rel permissions.
                    $attributes = preg_replace_callback( '/\b(?:title|aria-label)=("|\')(.*?)\1/isu', static function ( $m ) use ( $label ) {
                        $name = 0 === strpos( strtolower( $m[0] ), 'title' ) ? 'title' : 'aria-label';
                        return $name . '=' . $m[1] . esc_attr( $label ) . $m[1];
                    }, $action[2] );
                    $html .= ' <' . $action[1] . $attributes . '>' . esc_html( $label ) . '</' . $action[1] . '>';
                    continue;
                }
                // A generic enabled action could disguise cancellation or
                // deactivation. Unknown old actions defer to current Account
                // controls; their original attributes are inert metadata.
                $metadata = ' data-aedfw-source-tag="' . esc_attr( $action[1] ) . '"';
                if ( preg_match_all( '/\b([a-zA-Z][a-zA-Z0-9_-]*)=("|\')(.*?)\2/s', $action[2], $attrs, PREG_SET_ORDER ) ) {
                    $machine_attributes = array( 'href', 'id', 'name', 'class', 'type', 'target', 'rel', 'data-action', 'data-plugin', 'data-slug', 'data-module-id', 'data-nonce', 'data-license-id' );
                    foreach ( $attrs as $attr ) {
                        $name = strtolower( $attr[1] );
                        if ( ! in_array( $name, $machine_attributes, true ) ) { continue; }
                        $metadata .= ' data-aedfw-source-' . $name . '="' . esc_attr( html_entity_decode( $attr[3], ENT_QUOTES, 'UTF-8' ) ) . '"';
                    }
                }
                $html .= ' <span class="aedfw-sdk-deferred-action"' . $metadata . '>' . esc_html( $fallback['action'][ $locale ] ) . '</span>';
            }
        }
        return $html;
    }

    /** Add keyboard/accessible ownership to the product's pinned SDK markup. */
    private static function notice_accessibility_html( $html ) {
        // The actual product-only notice template owns this exact manager root.
        $language = self::sdk_language_tag( Admin_UI_Localization::effective_locale() );
        $html = preg_replace_callback( '~<div\b[^>]*\bdata-manager-id=([\"\'])ai-editorial-desk-for-wp\1[^>]*>~', static function ( $root ) use ( $language ) {
            $tag = preg_replace( '~\s+lang=([\"\']).*?\1~', '', $root[0] );
            return self::append_owned_attributes( $tag, ' lang="' . $language . '"' );
        }, $html, 1 );
        $dismiss = self::filter_sdk_gettext_with_context( 'Dismiss', 'Dismiss', 'as close a window', 'freemius' );
        // Native buttons provide Enter/Space activation without inline code.
        // Freemius listens for clicks on the class, not the element name.
        $html = preg_replace_callback( '~<div class="fs-close">(.*?)</div>~s', static function ( $close ) use ( $dismiss ) {
            return '<button type="button" class="fs-close button-link" aria-label="' . esc_attr( $dismiss ) . '">' . $close[1] . '</button>';
        }, $html, 1 );
        return preg_replace_callback( '~<(a|button)\b((?:[^"\'<>]|"[^"]*"|\'[^\']*\')*)>(.*?)</\1>~isu', static function ( $m ) {
            $attributes = preg_replace( '/\saria-label=("|\')(.*?)\1/isu', '', $m[2] );
            $label = trim( html_entity_decode( wp_strip_all_tags( $m[3] ), ENT_QUOTES, 'UTF-8' ) );
            return '<' . $m[1] . $attributes . ' aria-label="' . esc_attr( $label ) . '">' . $m[3] . '</' . $m[1] . '>';
        }, $html );
    }

    /** Final output contract for this product's pinned SDK notice only. */
    private static function notice_allowed_html() {
        $class = array( 'class' => true );
        $action = array_merge( $class, array_fill_keys( array(
            'id', 'title', 'aria-label', 'data-action', 'data-plugin', 'data-slug',
            'data-module-id', 'data-nonce', 'data-license-id',
        ), true ) );
        $deferred = array_fill_keys( array(
            'data-aedfw-source-tag', 'data-aedfw-source-href', 'data-aedfw-source-id',
            'data-aedfw-source-name', 'data-aedfw-source-class', 'data-aedfw-source-type',
            'data-aedfw-source-target', 'data-aedfw-source-rel', 'data-aedfw-source-data-action',
            'data-aedfw-source-data-plugin', 'data-aedfw-source-data-slug',
            'data-aedfw-source-data-module-id', 'data-aedfw-source-data-nonce',
            'data-aedfw-source-data-license-id',
        ), true );
        $allowed = array_fill_keys( array( 'b', 'br', 'em', 'hr', 'li', 'nobr', 'ol', 'p', 'small', 'strong', 'sub', 'sup', 'u', 'ul' ), $class );
        $allowed['a'] = array_merge( $action, array( 'href' => true, 'target' => true, 'rel' => true ) );
        $allowed['button'] = array_merge( $action, array( 'type' => true ) );
        $allowed['div'] = array_merge( $class, array( 'lang' => true, 'data-id' => true, 'data-manager-id' => true, 'data-slug' => true, 'data-type' => true ) );
        $allowed['i'] = array_merge( $class, array( 'title' => true ) );
        $allowed['label'] = $class;
        $allowed['span'] = array_merge( $class, $deferred, array( 'data-aedfw-locale-preserve' => true ) );
        return $allowed;
    }

    /** Official product-only SDK visibility hook, with the real SDK template. */
    public static function render_cached_notice( $show, $notice ) {
        if ( true !== $show || ! is_array( $notice ) || 'ai-editorial-desk-for-wp' !== (string) ( $notice['manager_id'] ?? '' ) || ! function_exists( 'fs_require_template' ) || ! class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' ) ) { return $show; }
        $copy = $notice; $contract = self::notice_contract(); $locale = Admin_UI_Localization::effective_locale();
        $message = self::cached_message_html( $notice['message'] ?? '' );
        $copy['message'] = null === $message ? self::fallback_notice_html( $notice['message'] ?? '' ) : $message;
        $title = self::cached_message_html( $notice['title'] ?? '', 'title' );
        $copy['title'] = '' === (string) ( $notice['title'] ?? '' ) ? '' : ( null === $title ? esc_html( $contract['fallback']['title'][ $locale ] ) : $title );
        // The template asks for Dismiss without a product slug. This narrowly
        // scoped render flag localizes that phrase even on plugins.php, while
        // native WordPress and other products keep their own translation path.
        $previous_notice_context = self::$rendering_notice;
        self::$rendering_notice = true;
        $buffer_level = ob_get_level();
        ob_start();
        try {
            fs_require_template( 'admin-notice.php', $copy );
            $html = ob_get_clean();
            echo wp_kses( self::notice_accessibility_html( $html ), self::notice_allowed_html(), array( 'https', 'http', 'mailto' ) );
        } catch ( \Throwable $error ) {
            while ( ob_get_level() > $buffer_level ) { ob_end_clean(); }
            throw $error;
        } finally { self::$rendering_notice = $previous_notice_context; }
        // Returning false skips the original manager's render branch, so retain
        // its exact public sticky-dismiss footer callback as well as attributes.
        if ( ! empty( $notice['sticky'] ) && class_exists( 'FS_Admin_Notice_Manager' ) ) { add_action( 'admin_footer', array( 'FS_Admin_Notice_Manager', '_add_sticky_dismiss_javascript' ) ); }
        return false;
    }

    private static function menu_label( $source ) {
        if ( class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' ) ) { return Admin_UI_Localization::translate_known( $source ); }
        $locale = function_exists( 'aedfw_effective_admin_ui_locale' ) ? (string) aedfw_effective_admin_ui_locale() : 'en_US';
        $japanese = array( 'Account' => 'アカウント', 'Contact Us' => 'お問い合わせ', 'Upgrade' => 'アップグレード' );
        return 0 === strpos( strtolower( $locale ), 'ja' ) && isset( $japanese[ $source ] ) ? $japanese[ $source ] : $source;
    }

    public static function relabel_submenu_labels() {
        self::sync_product_phrases();
        global $submenu;
        if ( empty( $submenu['marr-rewriter'] ) || ! is_array( $submenu['marr-rewriter'] ) ) { return; }
        $labels = array(
            'marr-rewriter-account' => self::menu_label( 'Account' ),
            'marr-rewriter-contact' => self::menu_label( 'Contact Us' ),
            'marr-rewriter-pricing' => self::menu_label( 'Upgrade' ) . '&nbsp;&nbsp;&#x27a4;',
        );
        foreach ( $submenu['marr-rewriter'] as &$item ) {
            if ( ! is_array( $item ) || ! isset( $item[0], $item[2] ) || ! isset( $labels[ (string) $item[2] ] ) ) { continue; }
            $label = $labels[ (string) $item[2] ]; $title = (string) $item[0];
            if ( false !== strpos( $title, '<span' ) ) {
                $replaced = preg_replace_callback( '/>([^<>]*)<\/span>\s*$/u', static function () use ( $label ) { return '>' . $label . '</span>'; }, $title, 1 );
                if ( is_string( $replaced ) && $replaced !== $title ) { $item[0] = $replaced; continue; }
            }
            $item[0] = $label;
        }
        unset( $item );
    }
}
