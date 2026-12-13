<?php
namespace MARR\Rebuild;
if (!defined('ABSPATH')) { exit; }
require_once MARR_DIR . 'resources/runtime/Operations.php';
/** New lifecycle/hook composition. Stable callbacks reuse vetted domain operations. */
final class Kernel {
    use \MARR\RuntimeOperations {
        run_tick as private domain_run_tick;
        active_run_tick as private domain_active_run_tick;
        sync_cron_schedule as private domain_sync_cron_schedule;
        watch_scheduler_health as private domain_watch_scheduler_health;
        after_public_content_update as private domain_after_public_content_update;
        after_public_terms_update as private domain_after_public_terms_update;
        after_publication_transition as private domain_after_publication_transition;
        after_republish as private domain_after_republish;
        after_rewrite_cleanup as private domain_after_rewrite_cleanup;
        protect_owned_preview_robots as private domain_protect_owned_preview_robots;
        protect_owned_preview_yoast_robots as private domain_protect_owned_preview_yoast_robots;
        owned_preview_canonical as private domain_owned_preview_canonical;
        print_owned_preview_canonical as private domain_print_owned_preview_canonical;
    }
    public function run_tick($source = '', ?array $expected = null) {
        try { return $this->domain_run_tick($source, $expected); }
        catch (\MARR\Rebuild\Database\DatabaseException $e) { return \MARR\Rebuild\Support\DatabaseFailure::asError(); }
    }
    public function active_run_tick($run_id = 0, $state_version = null) {
        try { return $this->domain_active_run_tick($run_id, $state_version); }
        catch (\MARR\Rebuild\Database\DatabaseException $e) { return \MARR\Rebuild\Support\DatabaseFailure::asError(); }
    }
    public function sync_cron_schedule() {
        try { return $this->domain_sync_cron_schedule(); }
        catch (\MARR\Rebuild\Database\DatabaseException $e) { return \MARR\Rebuild\Support\DatabaseFailure::asError(); }
    }
    public function watch_scheduler_health() {
        try { return $this->domain_watch_scheduler_health(); }
        catch (\MARR\Rebuild\Database\DatabaseException $e) { return \MARR\Rebuild\Support\DatabaseFailure::asError(); }
    }
    public function after_public_content_update($post_id, $post_after, $post_before) {
        try { return $this->domain_after_public_content_update($post_id, $post_after, $post_before); }
        catch (\MARR\Rebuild\Database\DatabaseException $e) { return \MARR\Rebuild\Support\DatabaseFailure::asError(); }
    }
    public function after_public_terms_update($object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids) {
        try { return $this->domain_after_public_terms_update($object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids); }
        catch (\MARR\Rebuild\Database\DatabaseException $e) { return \MARR\Rebuild\Support\DatabaseFailure::asError(); }
    }
    public function after_publication_transition($new_status, $old_status, $post) {
        try { return $this->domain_after_publication_transition($new_status, $old_status, $post); }
        catch (\MARR\Rebuild\Database\DatabaseException $e) { return \MARR\Rebuild\Support\DatabaseFailure::asError(); }
    }
    public function after_republish($copy, $original) {
        try { return $this->domain_after_republish($copy, $original); }
        catch (\MARR\Rebuild\Database\DatabaseException $e) { return \MARR\Rebuild\Support\DatabaseFailure::asError(); }
    }
    public function after_rewrite_cleanup($copy_id, $original_id) {
        try { return $this->domain_after_rewrite_cleanup($copy_id, $original_id); }
        catch (\MARR\Rebuild\Database\DatabaseException $e) { return \MARR\Rebuild\Support\DatabaseFailure::asError(); }
    }
    public function protect_owned_preview_robots($robots) {
        try { return $this->domain_protect_owned_preview_robots($robots); }
        catch (\MARR\Rebuild\Database\DatabaseException $e) { return array('noindex'=>true,'nofollow'=>true,'noarchive'=>true); }
    }
    public function protect_owned_preview_yoast_robots($robots) {
        try { return $this->domain_protect_owned_preview_yoast_robots($robots); }
        catch (\MARR\Rebuild\Database\DatabaseException $e) { return array('index'=>'noindex','follow'=>'nofollow','archive'=>'noarchive'); }
    }
    public function owned_preview_canonical($canonical) {
        try { return $this->domain_owned_preview_canonical($canonical); }
        catch (\MARR\Rebuild\Database\DatabaseException $e) { return false; }
    }
    public function print_owned_preview_canonical() {
        try { return $this->domain_print_owned_preview_canonical(); }
        catch (\MARR\Rebuild\Database\DatabaseException $e) { return; }
    }
    private static $instance;
    private $registered = false;
    public static function instance() {
        if (!self::$instance) { self::$instance = new self(); }
        return self::$instance;
    }
    public static function activate() {
        $fresh = false === get_option(\MARR\Settings::OPTION, false);
        try {
            \MARR\DB::activate();
            if (!\MARR\DB::maybe_upgrade()) { \MARR\Rebuild\Support\DatabaseFailure::admin(); return; }
            if ($fresh) { \MARR\Setup::mark_fresh_install(); }
        } catch (\MARR\Rebuild\Database\DatabaseException $e) { \MARR\Rebuild\Support\DatabaseFailure::admin(); }
    }
    public static function deactivate() { wp_clear_scheduled_hook('marr_tick'); }
    public function register() {
        if ($this->registered) { return; }
        $this->registered = true;
        $ready = false;
        try {
            \MARR\Pricing_Catalog::sync();
            if (\MARR\DB::maybe_upgrade()) {
                $state = \MARR\Product_State::maybe_upgrade();
                $ready = !is_wp_error($state) && \MARR\Product_State::ready();
                if (is_wp_error($state)) {
                    update_option('marr_product_state_last_error', array('code'=>$state->get_error_code(),'message'=>$state->get_error_message(),'created_at'=>\MARR\DB::now_mysql()), false);
                } else { delete_option('marr_product_state_last_error'); }
            }
        } catch (\MARR\Rebuild\Database\DatabaseException $e) { $ready = false; }
        $this->registerReadAndSettingsHooks();
        if ($ready) { $this->registerOperationalHooks(); }
        if (is_admin()) { (new \MARR\Admin())->register(); }
        \MARR\CLI::register();
        if ($ready) {
            try { $this->sync_cron_schedule(); }
            catch (\MARR\Rebuild\Database\DatabaseException $e) { /* Readiness remains closed for the failing operation. No retry. */ }
        }
    }
    private function registerReadAndSettingsHooks() {
        \MARR\Abilities_Adapter::register_hooks();
        \MARR\MCP_Bridge::register_hooks();
        \MARR\Google_OAuth::register_hooks();
        add_filter('cron_schedules', array($this,'cron_schedules'));
        add_filter('wp_robots', array($this,'protect_owned_preview_robots'),99);
        add_filter('wpseo_robots_array', array($this,'protect_owned_preview_yoast_robots'),99);
        add_filter('wpseo_canonical', array($this,'owned_preview_canonical'),99);
        add_action('wp_head', array($this,'print_owned_preview_canonical'),99);
    }
    private function registerOperationalHooks() {
        \MARR\Editor_Adapter::register();
        foreach (array('marr_tick'=>array('run_tick',10,1),'marr_active_run_tick'=>array('active_run_tick',10,2),'wp_loaded'=>array('watch_scheduler_health',99,1),'post_updated'=>array('after_public_content_update',20,3),'set_object_terms'=>array('after_public_terms_update',20,6),'transition_post_status'=>array('after_publication_transition',20,3),'duplicate_post_after_republish'=>array('after_republish',10,2),'duplicate_post_after_rewriting'=>array('after_rewrite_cleanup',10,2)) as $hook=>$contract) {
            list($method,$priority,$args)=$contract;
            add_action($hook, array($this,$method), $priority, $args);
        }
    }
}
if (!class_exists('MARR\\Plugin', false)) { class_alias(__NAMESPACE__ . '\\Kernel', 'MARR\\Plugin'); }
