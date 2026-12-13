<?php
namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-admin-ui-format.php';

/**
 * One presentation locale for plugin-owned PHP, HTML and JavaScript UI.
 * WordPress/site language and saved editorial content are separate boundaries.
 * Catalogs are explicit directional data; no reverse-English guessing occurs.
 */
final class Admin_UI_Localization {
    private static $registered = false;
    private static $catalogs = array();
    private static $files = array();

    public static function register() {
        if ( self::$registered ) { return; }
        self::$registered = true;
        add_filter( 'gettext', array( __CLASS__, 'filter_gettext' ), 20, 3 );
        add_filter( 'gettext_with_context', array( __CLASS__, 'filter_gettext_with_context' ), 20, 4 );
        add_filter( 'ngettext', array( __CLASS__, 'filter_ngettext' ), 20, 5 );
        add_filter( 'ngettext_with_context', array( __CLASS__, 'filter_ngettext_with_context' ), 20, 6 );
    }

    public static function effective_locale() {
        // Active plugins load before WordPress pluggable user functions. SDK
        // initialization may request a phrase at that point; defer user meta
        // until it is available and resolve the preference afresh afterward.
        if ( defined( 'WPINC' ) && ! function_exists( 'wp_get_current_user' ) ) {
            return self::normalize_locale( function_exists( 'get_locale' ) ? get_locale() : 'en_US' );
        }
        $locale = function_exists( 'aedfw_effective_admin_ui_locale' )
            ? (string) aedfw_effective_admin_ui_locale()
            : ( function_exists( 'get_user_locale' ) ? (string) get_user_locale() : 'en_US' );
        // Do not cache preference/user meta: a language change takes effect in
        // this request and all later renders, including dynamic responses.
        return self::normalize_locale( $locale );
    }

    /** Opaque site/user scope: the cross-tab channel contains no credentials. */
    public static function scope( $key = 'locale' ) {
        $site = function_exists( 'home_url' ) ? (string) home_url( '/' ) : ( defined( 'ABSPATH' ) ? (string) ABSPATH : '' );
        $blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
        $user = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        return 'aedfw:' . preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $key ) ) . ':' . hash( 'sha256', $site . "\0" . $blog . "\0" . $user );
    }

    /** Every accepted save rotates this revision, including Japanese→English→Japanese. */
    public static function preference_epoch( $locale = null ) {
        $user = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $epoch = $user > 0 && function_exists( 'get_user_meta' ) ? (string) get_user_meta( $user, 'aedfw_admin_ui_language_epoch', true ) : '';
        if ( preg_match( '/^[a-f0-9-]{32,64}$/', $epoch ) ) { return $epoch; }
        $preference = $user > 0 && function_exists( 'get_user_meta' ) ? (string) get_user_meta( $user, 'aedfw_admin_ui_language', true ) : 'auto';
        $locale = null === $locale ? self::effective_locale() : self::normalize_locale( $locale );
        // Initial installations have no revision record. This basis is stable
        // until a real preference save; simply opening a page never writes meta.
        return 'initial-' . hash( 'sha256', self::scope() . "\0" . $preference . "\0" . $locale );
    }

    public static function rotate_preference_epoch() {
        $user = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        if ( $user <= 0 || ! function_exists( 'update_user_meta' ) ) { return false; }
        $epoch = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : bin2hex( random_bytes( 32 ) );
        return false !== update_user_meta( $user, 'aedfw_admin_ui_language_epoch', $epoch );
    }

    public static function state() {
        $locale = self::effective_locale();
        return array( 'uiLocale' => $locale, 'localePreferenceEpoch' => self::preference_epoch( $locale ), 'localeStateKey' => self::scope() );
    }

    public static function normalize_locale( $locale ) {
        return 0 === strpos( strtolower( (string) $locale ), 'ja' ) ? 'ja' : 'en_US';
    }

    public static function english_selected() { return 'en_US' === self::effective_locale(); }
    public static function japanese_selected() { return 'ja' === self::effective_locale(); }

    private static function read_catalog( $file ) {
        if ( isset( self::$files[ $file ] ) ) { return self::$files[ $file ]; }
        $path = dirname( __DIR__ ) . '/languages/' . $file;
        if ( ! is_file( $path ) ) { return array(); }
        $data = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        if ( ! is_array( $data ) ) { return array(); }
        $rows = isset( $data['locale_data']['editorial-task-advisor'] ) && is_array( $data['locale_data']['editorial-task-advisor'] )
            ? $data['locale_data']['editorial-task-advisor'] : $data;
        $map = array();
        foreach ( $rows as $source => $translated ) {
            if ( is_array( $translated ) ) { $translated = isset( $translated[0] ) ? $translated[0] : ''; }
            if ( '' === (string) $source || ! is_string( $translated ) || '' === $translated ) { continue; }
            $map[ (string) $source ] = $translated;
        }
        self::$files[ $file ] = $map;
        return $map;
    }

    public static function catalog( $locale = null ) {
        $locale = null === $locale ? self::effective_locale() : self::normalize_locale( $locale );
        if ( isset( self::$catalogs[ $locale ] ) ) { return self::$catalogs[ $locale ]; }
        // Exact gettext and legacy labels load first; structured whole messages
        // win any collision. Dynamic substitution happens after this contract.
        $map = self::read_catalog( 'editorial-task-advisor-' . $locale . '.json' );
        $map = array_replace( $map, self::read_catalog( 'editorial-task-advisor-sdk-' . $locale . '.json' ) );
        $map = array_replace( $map, self::read_catalog( 'editorial-task-advisor-admin-legacy-' . $locale . '.json' ) );
        $map = array_replace( $map, self::read_catalog( 'editorial-task-advisor-admin-structured-' . $locale . '.json' ) );
        $map = array_replace( $map, self::read_catalog( 'editorial-task-advisor-free-writing-' . $locale . '.json' ) );
        self::$catalogs[ $locale ] = $map;
        return $map;
    }

    public static function sdk_catalog( $locale = null ) {
        $locale = null === $locale ? self::effective_locale() : self::normalize_locale( $locale );
        return self::read_catalog( 'editorial-task-advisor-sdk-' . $locale . '.json' );
    }

    public static function sdk_overrides() { return self::read_catalog( 'editorial-task-advisor-sdk-overrides.json' ); }
    public static function sdk_context_catalog() { return self::read_catalog( 'editorial-task-advisor-sdk-context-ja.json' ); }

    public static function fragment_catalog( $locale = null ) {
        $locale = null === $locale ? self::effective_locale() : self::normalize_locale( $locale );
        return 'ja' === $locale ? self::read_catalog( 'editorial-task-advisor-admin-terms-ja.json' ) : self::catalog( $locale );
    }

    public static function english_map() { return self::catalog( 'en_US' ); }

    public static function structured_catalog( $locale = null ) {
        $locale = null === $locale ? self::effective_locale() : self::normalize_locale( $locale );
        return self::read_catalog( 'editorial-task-advisor-admin-structured-' . $locale . '.json' );
    }

    public static function translate_known( $text ) {
        $text = (string) $text;
        if ( '' === $text ) { return $text; }
        $map = self::catalog();
        return isset( $map[ $text ] ) ? (string) $map[ $text ] : $text;
    }

    /** Persist a known message independent of the request's display locale. */
    public static function canonical_source( $text ) {
        $text = (string) $text;
        $map = self::catalog( 'ja' );
        // Only explicit aliases are canonicalized. Unknown values, including
        // user content, are never inferred from their language or spelling.
        return isset( $map[ $text ] ) ? (string) $map[ $text ] : $text;
    }

    public static function javascript_catalog() {
        $sources = array(
            'copySuccess' => 'コピーしました。',
            'copyFailure' => 'コピーできませんでした。欄を選択して手動でコピーしてください。',
            'screenshotRemove' => 'この画像を削除',
            'screenshotCount' => '%d枚',
            'screenshotCountOne' => '%d枚の画像',
            'screenshotCountMany' => '%d枚の画像（複数）',
            'screenshotInvalidType' => '追加できない画像があります。PNG・JPEG・WebPを選んでください。',
            'screenshotEmpty' => '空の画像は添付できません。別の画像を選んでください。',
            'screenshotTooLarge' => '追加できない画像があります。1枚2MB以下の画像を選んでください。',
            'screenshotLimit' => '添付できる画像は3枚までです。追加する前に不要な画像を削除してください。',
            'screenshotDuplicate' => '同じ画像はすでに追加されています。',
            'screenshotAddUnavailable' => 'このブラウザーでは画像を追加できません。ファイル選択から選び直してください。',
            'approximateUsd' => '約 $%s',
            'approximateJpy' => '約 ¥%s',
            'searchEmpty' => '該当する機能・設定が見つかりませんでした。',
            'mcpPreparing' => '読み取り専用MCPの接続情報を準備しています…',
            'mcpFailure' => '接続情報を準備できませんでした。',
            'localeChangedUnsaved' => '表示言語が別画面で変更されました。入力内容を保持しました。保存または確認してから再読み込みしてください。',
            'localeReload' => '再読み込み',
            'localeSwitchUnsaved' => '未保存の入力があります。表示言語を変更する前に、入力した画面で保存してください。入力内容は保持されています。',
            'localeRecheckFailed' => '表示言語を確認できません。入力内容を保持しました。接続を確認してから再読み込みしてください。',
            'localeFramePending' => '表示言語が変更されました。このページには埋め込み画面があり、入力状態を確認できないため自動では再読み込みしません。入力内容を確認してから再読み込みしてください。',
            'mcpOn' => 'ON（読み取り専用）',
            'mcpButton' => 'MCP接続情報を準備・再発行',
            'mcpReady' => '接続情報を準備しました。',
            'credentialsLabel' => '接続情報',
            'credentialsCopied' => '%sをコピーしました',
        );
        $out = array();
        foreach ( $sources as $key => $source ) { $out[ $key ] = self::translate_known( $source ); }
        return $out;
    }

    public static function filter_gettext( $translated, $text, $domain ) {
        if ( 'editorial-task-advisor' !== (string) $domain ) { return $translated; }
        // Explicit plugin language wins; Auto can use a WordPress language pack.
        if ( function_exists( 'aedfw_admin_ui_language_preference' ) &&
             'auto' === aedfw_admin_ui_language_preference() && $translated !== $text ) { return $translated; }
        return self::translate_known( $text );
    }

    public static function filter_gettext_with_context( $translated, $text, $context, $domain ) {
        return self::filter_gettext( $translated, $text, $domain );
    }

    public static function filter_ngettext( $translated, $single, $plural, $number, $domain ) {
        if ( 'editorial-task-advisor' !== (string) $domain ) { return $translated; }
        if ( function_exists( 'aedfw_admin_ui_language_preference' ) &&
             'auto' === aedfw_admin_ui_language_preference() &&
             $translated !== $single && $translated !== $plural ) { return $translated; }
        return self::translate_known( self::japanese_selected() || 1.0 === (float) $number ? $single : $plural );
    }

    public static function filter_ngettext_with_context( $translated, $single, $plural, $number, $context, $domain ) {
        return self::filter_ngettext( $translated, $single, $plural, $number, $domain );
    }
}
