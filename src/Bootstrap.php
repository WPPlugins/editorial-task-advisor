<?php
namespace MARR\Rebuild;
if (!defined('ABSPATH')) { exit; }
final class Bootstrap {
    public static function register() {
        Autoloader::primeInstalledContracts(MARR_DIR);
        \MARR\Commercial::register_sales_hooks();
        register_activation_hook(MARR_FILE, array(Kernel::class,'activate'));
        register_deactivation_hook(MARR_FILE, array(Kernel::class,'deactivate'));
        add_action('plugins_loaded', static function () {
            \MARR\Admin_UI_Localization::register();
            \MARR\Freemius_Menu_Localization::register();
            \MARR\Privacy::register();
            Kernel::instance()->register();
            \MARR\Rebuild\Admin\FreeDrafts::register();
            \MARR\Rebuild\Feedback\UsageFeedback::register();
        }, 30);
    }
}
