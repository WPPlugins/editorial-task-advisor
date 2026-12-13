<?php

/**
 * Plugin Name: Editorial Task Advisor
 * Description: 公開済み記事とサイトの情報を確認し、次に見直す編集作業を提案します。
 * Version:     1.0.13
 * Requires at least: 6.8
 * Requires PHP: 7.4
 * Author:      COMDECIS
 * Text Domain: editorial-task-advisor
 * Domain Path: /languages
 * License:     GPL-3.0-only
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 *
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
// One editor implementation per request; never overwrite another active instance.
if ( defined( 'MARR_FILE' ) ) {
    return;
}
define( 'MARR_VERSION', '1.0.13' );
define( 'MARR_BUILD_CHANNEL', 'free-preview' );
define( 'MARR_PRODUCT_NAME', 'Editorial Task Advisor' );
define( 'MARR_FILE', __FILE__ );
define( 'MARR_DIR', plugin_dir_path( __FILE__ ) );
define( 'MARR_URL', plugin_dir_url( __FILE__ ) );
require_once __DIR__ . '/src/Autoloader.php';
\MARR\Rebuild\Autoloader::register( MARR_DIR );
require_once __DIR__ . '/resources/integrations/ui-language.php';
require_once __DIR__ . '/resources/integrations/freemius-transport.php';
require_once __DIR__ . '/resources/integrations/freemius-org-manual.php';
require_once __DIR__ . '/vendor/autoload.php';
\MARR\Admin_UI_Localization::register();
\MARR\Freemius_Menu_Localization::register();
/* MARR FREEMIUS INTEGRATION BEGIN — exact Developer Dashboard snippet */
if ( !function_exists( 'aedfw_fs' ) ) {
    // Create a helper function for easy SDK access.
    function aedfw_fs() {
        global $aedfw_fs;
        if ( !isset( $aedfw_fs ) ) {
            // Include Freemius SDK.
            // SDK is auto-loaded through Composer
            $aedfw_fs = fs_dynamic_init( array(
                'id'               => '37250',
                'slug'             => 'ai-editorial-desk-for-wp',
                'type'             => 'plugin',
                'public_key'       => 'pk_64edb49c54c6029464c6e0cd39251',
                'is_premium'       => false,
                'premium_suffix'   => 'Pro',
                'has_addons'       => false,
                'has_paid_plans'   => true,
                'is_org_compliant' => true,
                'menu'             => array(
                    'slug'       => 'marr-rewriter',
                    'first-path' => 'admin.php?page=marr-rewriter&marr_view=setup',
                    'support'    => false,
                ),
                'is_live'          => true,
            ) );
        }
        return $aedfw_fs;
    }

    // Init Freemius.
    aedfw_fs();
    // A browser redirect during admin_init can end WP-CLI before its command runs.
    if ( defined( 'WP_CLI' ) && WP_CLI ) {
        aedfw_fs()->add_filter( 'redirect_on_activation', '__return_false' );
    }
    // Signal that SDK was initiated.
    do_action( 'aedfw_fs_loaded' );
}
if ( !defined( 'MARR_FREEMIUS_ACCESSOR' ) ) {
    define( 'MARR_FREEMIUS_ACCESSOR', 'aedfw_fs' );
}
/* MARR FREEMIUS INTEGRATION END */
require_once __DIR__ . '/resources/integrations/freemius-translations.php';
\MARR\Rebuild\Bootstrap::register();
