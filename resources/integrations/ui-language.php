<?php
/** Reused plugin-scoped language preference compatibility functions and locale filter. */
if (!defined('ABSPATH')) { exit; }
/**
 * Per-user plugin UI language preference. This is intentionally scoped to this
 * plugin's textdomain and does not change the WordPress account/site language.
 */
if ( !function_exists( 'aedfw_admin_ui_language_preference' ) ) {
    function aedfw_admin_ui_language_preference() {
        if ( defined( 'WPINC' ) && !function_exists( 'wp_get_current_user' ) ) {
            return 'auto';
        }
        if ( !function_exists( 'get_current_user_id' ) || !function_exists( 'get_user_meta' ) ) {
            return 'auto';
        }
        $user_id = (int) get_current_user_id();
        if ( $user_id <= 0 ) {
            return 'auto';
        }
        $value = (string) get_user_meta( $user_id, 'aedfw_admin_ui_language', true );
        return ( in_array( $value, array('ja', 'en_US'), true ) ? $value : 'auto' );
    }

}
if ( !function_exists( 'aedfw_effective_admin_ui_locale' ) ) {
    function aedfw_effective_admin_ui_locale() {
        if ( defined( 'WPINC' ) && !function_exists( 'wp_get_current_user' ) ) {
            return ( function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US' );
        }
        $preference = aedfw_admin_ui_language_preference();
        if ( in_array( $preference, array('ja', 'en_US'), true ) ) {
            return $preference;
        }
        return ( function_exists( 'get_user_locale' ) ? (string) get_user_locale() : (( function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US' )) );
    }

}
add_filter(
    'plugin_locale',
    static function ( $locale, $domain ) {
        if ( 'editorial-task-advisor' !== (string) $domain ) {
            return $locale;
        }
        $preference = aedfw_admin_ui_language_preference();
        return ( in_array( $preference, array('ja', 'en_US'), true ) ? $preference : $locale );
    },
    10,
    2
);
