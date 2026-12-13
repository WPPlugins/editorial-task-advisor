<?php
namespace MARR\Rebuild\Integrations;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Manual ZIP-only boundary for this product's Free edition.
 *
 * The SDK fires this product-specific action after its native account/activation
 * handling, before rendering account.php. That template reads auto_install only
 * through fs_request_get_bool(), whose default source is $_REQUEST. Removing
 * this one display flag cannot authorize or repeat activation or installation.
 * GET/POST inputs, action, nonce, credentials and SDK/vendor code stay intact.
 */
final class Org_Manual_Premium {
    private static $sdk = null;
    private static $show_notice = false;

    private static function own_org_free( $sdk ) {
        return $sdk instanceof \Freemius
            && '37250' === (string) $sdk->get_id()
            && 'ai-editorial-desk-for-wp' === $sdk->get_slug()
            && ! $sdk->is_premium();
    }

    public static function register() {
        $sdk = $GLOBALS['aedfw_fs'] ?? null;
        if ( null !== self::$sdk || ! self::own_org_free( $sdk ) ) { return; }
        self::$sdk = $sdk;
        self::disable_owned_auto_install();
        add_action( 'admin_init', array( self::class, 'disable_owned_auto_install' ), PHP_INT_MAX );
        add_filter( 'pre_http_request', array( self::class, 'block_owned_archive' ), PHP_INT_MAX, 3 );
        $sdk->add_action( 'account_page_load_before_departure', array( self::class, 'before_account_render' ), PHP_INT_MAX, 0 );
        $sdk->add_filter( 'plugin_icon', array( self::class, 'local_plugin_icon' ), 10, 1 );
    }

    /** Use the bundled SDK icon without its fallback download or writable copy. */
    public static function local_plugin_icon( $current ) {
        if ( ! self::own_org_free( self::$sdk ) ) { return $current; }
        $path = MARR_DIR . 'vendor/freemius/wordpress-sdk/assets/img/plugin-icon.png';
        return is_readable( $path ) ? $path : $current;
    }

    public static function disable_owned_auto_install() {
        $sdk = self::$sdk;
        if ( ! self::own_org_free( $sdk ) ) { return; }
        $hook = 'wp_ajax_' . $sdk->get_ajax_action( 'install_premium_version' );
        $callback = array( $sdk, '_install_premium_version_ajax_action' );
        while ( false !== ( $priority = has_action( $hook, $callback ) ) ) {
            if ( ! remove_action( $hook, $callback, $priority ) ) { break; }
        }
    }

    /** A direct Core/SDK request for this installation's Pro ZIP also fails closed in Free. */
    public static function block_owned_archive( $pre, $args, $url ) {
        $sdk = self::$sdk;
        if ( ! self::own_org_free( $sdk ) || ! is_string( $url ) ) { return $pre; }
        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) ) { return $pre; }
        $host = strtolower( rtrim( $parts['host'] ?? '', '.' ) );
        $path = $parts['path'] ?? '';
        $site = $sdk->get_site();
        $id = is_object( $site ) ? (string) ( $site->id ?? '' ) : '';
        $owned_api_archive = in_array( $host, array( 'api.freemius.com', 'sandbox-api.freemius.com' ), true )
            && $id !== '' && preg_match( '~^/v1/installs/' . preg_quote( $id, '~' ) . '/updates/[0-9]+\.zip$~D', $path )
            && preg_match( '/(?:^|&)is_premium=true(?:&|$)/D', $parts['query'] ?? '' );
        $regional_storage = 's3-us-west-2.amazonaws.com' === $host;
        $owned_storage_archive = ( $regional_storage || 'freemius.s3-us-west-2.amazonaws.com' === $host )
            && preg_match( '~(?:^|/)plugins/37250/[^/]+/[^/]+\.zip$~D', $path );
        // Only a literal other bucket on the shared regional host may pass through.
        if ( $owned_storage_archive && $regional_storage && self::clearly_other_bucket( $path ) ) {
            return $pre;
        }
        if ( ! $owned_api_archive && ! $owned_storage_archive ) { return $pre; }
        return new \WP_Error( 'aed_manual_pro_download_required', __( 'Download the Pro ZIP from your Freemius account, then upload it in WordPress.', 'editorial-task-advisor' ) );
    }

    private static function clearly_other_bucket( $path ) {
        $parts = explode( '/', $path, 3 );
        if ( count( $parts ) !== 3 || '' !== $parts[0] ) {
            return false;
        }
        list( , $bucket, $key ) = $parts;
        if ( 'freemius' === $bucket || ! preg_match( '~^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$~D', $bucket )
            || preg_match( '~\.\.|\.-|-\.|^(?:[0-9]+\.){3}[0-9]+$|^(?:xn--|sthree-|amzn-s3-demo-)|(?:-s3alias|--ol-s3|\.mrap|--x-s3|--table-s3)$~D', $bucket ) ) {
            return false;
        }
        // Require the product suffix within the key, not in place of the bucket.
        if ( ! preg_match( '~(?:^|/)plugins/37250/[^/]+/[^/]+\.zip$~D', $key ) ) { return false; }
        foreach ( explode( '/', $key ) as $raw ) {
            if ( ! preg_match( "#^(?:[A-Za-z0-9._~!$&'()*+,;=:@-]|%[0-9A-Fa-f]{2})+$#D", $raw ) ) { return false; }
            $segment = rawurldecode( $raw );
            // Escaped spaces, punctuation and UTF-8 may form a name, never a new path boundary.
            if ( '.' === $segment || '..' === $segment || false !== strpbrk( $segment, "/\\?#" )
                || preg_match( '/%[0-9a-f]{2}/i', $segment ) || 1 !== preg_match( '/^[^\p{C}]+$/uD', $segment ) ) {
                return false;
            }
        }
        return true;
    }

    public static function before_account_render() {
        $sdk = self::$sdk;
        if ( ! is_admin() || $sdk !== ( $GLOBALS['aedfw_fs'] ?? null ) || ! self::own_org_free( $sdk )
            || ! $sdk->is_registered() || ! $sdk->can_use_premium_code() || ! $sdk->has_release_on_freemius()
            || ( ! $sdk->is_paying() && ! $sdk->is_trial() ) ) { return; }
        // Validate the SDK's raw helper result before any cast: its sanitized
        // helper may turn floats into matching strings or preserve arrays.
        $target = \fs_request_get_raw( 'plugin_id', $sdk->get_id() );
        if ( ( ! is_string( $target ) && ! is_int( $target ) ) || '37250' !== (string) $target
            || true !== \fs_request_get_bool( 'auto_install' ) ) { return; }
        // Display-only return flag; the owned server install callback is disabled separately.
        // Do not change $_GET, $_POST, any nonce/action, or checkout payloads.
        unset( $_REQUEST['auto_install'] );
        if ( ! self::$show_notice ) {
            self::$show_notice = true;
            add_action( 'admin_notices', array( self::class, 'notice' ) );
        }
    }

    public static function notice() {
        if ( ! self::$show_notice || ! is_admin() || self::$sdk !== ( $GLOBALS['aedfw_fs'] ?? null )
            || ! self::own_org_free( self::$sdk ) ) { return; }
        $locale = class_exists( '\MARR\Admin_UI_Localization' )
            ? \MARR\Admin_UI_Localization::effective_locale()
            : ( function_exists( 'get_user_locale' ) ? get_user_locale() : 'en_US' );
        echo '<div class="notice notice-info"><p>';
        if ( 0 === strpos( (string) $locale, 'ja' ) ) {
            echo esc_html__( 'このアカウント画面からProのZIPをダウンロードし、Free版を停止してから、WordPressへアップロード・有効化してください。', 'editorial-task-advisor' );
        } else {
            echo esc_html__( 'Download the Pro ZIP from this account page. Deactivate Free, then upload and activate Pro in WordPress.', 'editorial-task-advisor' );
        }
        echo '</p></div>';
    }
}

add_action( 'aedfw_fs_loaded', array( Org_Manual_Premium::class, 'register' ), 10, 0 );
