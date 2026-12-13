<?php

namespace MARR\Rebuild\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/ActionCatalog.php';
require_once __DIR__ . '/RequestFields.php';
require_once __DIR__ . '/HumanTargets.php';
require_once __DIR__ . '/HumanMCP.php';
require_once __DIR__ . '/RequestValidator.php';
require_once dirname( __DIR__, 2 ) . '/resources/admin/View.php';
require_once dirname( __DIR__, 2 ) . '/resources/admin/Responses.php';
require_once dirname( __DIR__, 2 ) . '/resources/admin/Commands/Connections.php';
require_once dirname( __DIR__, 2 ) . '/resources/admin/Commands/Settings.php';
require_once dirname( __DIR__, 2 ) . '/resources/admin/Commands/Analysis.php';
require_once dirname( __DIR__, 2 ) . '/resources/admin/Commands/Generation.php';
require_once dirname( __DIR__, 2 ) . '/resources/admin/Commands/Published.php';
require_once dirname( __DIR__, 2 ) . '/resources/admin/Commands/ImportsSupport.php';

/**
 * Rebuilt administration adapter. Every public command enters the same boundary.
 * The compatible visual shell and proven domain operations are explicit resources.
 */
final class Controller {
	use \MARR\Admin_View { page as private render_page; }
	use \MARR\Admin_Response_Resources;
	use \MARR\Admin_Connections_Commands;
	use \MARR\Admin_Settings_Commands;
	use \MARR\Admin_Analysis_Commands;
    use \MARR\Admin_Generation_Commands;
	use \MARR\Admin_Published_Commands;
	use \MARR\Admin_ImportsSupport_Commands;

	public const PAGE = 'marr-rewriter';
	private const USER_CONTENT_ALLOWED_HTML = array( 'span' => array( 'data-aedfw-locale-preserve' => true ) );
	private $hook_suffix = '';
	private $registered = false;
	private $validator;

	public function __construct() {
		$this->validator = new RequestValidator();
	}

	/** Final markup boundary: preserve admin forms, exclude executable HTML. */
	private function allowed_admin_html() {
		$allowed = wp_kses_allowed_html( 'post' );
		$global = array_fill_keys( array( 'id', 'class', 'style', 'title', 'lang', 'dir', 'role', 'tabindex', 'hidden', 'translate', 'data-*', 'aria-label', 'aria-labelledby', 'aria-describedby', 'aria-controls', 'aria-expanded', 'aria-hidden', 'aria-pressed', 'aria-selected', 'aria-current', 'aria-live', 'aria-atomic', 'aria-disabled', 'aria-required', 'aria-invalid', 'aria-busy', 'aria-owns', 'aria-haspopup', 'aria-roledescription', 'aria-keyshortcuts', 'aria-valuemin', 'aria-valuemax', 'aria-valuenow' ), true );
		$form_tags = array(
			'form' => array( 'action', 'method', 'enctype', 'autocomplete', 'name', 'target', 'novalidate', 'accept-charset' ),
			'input' => array( 'type', 'name', 'value', 'checked', 'disabled', 'readonly', 'required', 'multiple', 'accept', 'autocomplete', 'autofocus', 'inputmode', 'min', 'max', 'step', 'minlength', 'maxlength', 'size', 'pattern', 'placeholder', 'list', 'form' ),
			'textarea' => array( 'name', 'rows', 'cols', 'disabled', 'readonly', 'required', 'minlength', 'maxlength', 'placeholder', 'wrap', 'form' ),
			'select' => array( 'name', 'disabled', 'required', 'multiple', 'size', 'autocomplete', 'form' ),
			'option' => array( 'value', 'label', 'selected', 'disabled' ),
			'optgroup' => array( 'label', 'disabled' ),
			'button' => array( 'type', 'name', 'value', 'disabled', 'form' ),
			'label' => array( 'for' ), 'fieldset' => array( 'name', 'disabled', 'form' ),
			'legend' => array(), 'output' => array( 'name', 'for', 'form' ),
			'details' => array( 'open', 'name' ), 'summary' => array(),
			'section' => array(), 'article' => array(), 'header' => array(), 'nav' => array(),
		);
		foreach ( $form_tags as $tag => $attributes ) {
			$allowed[ $tag ] = array_merge( $allowed[ $tag ] ?? array(), array_fill_keys( $attributes, true ) );
		}
		foreach ( $allowed as $tag => $attributes ) {
			$allowed[ $tag ] = array_merge( $attributes, $global );
			foreach ( array_keys( $allowed[ $tag ] ) as $attribute ) {
				if ( 0 === stripos( $attribute, 'on' ) || 'srcdoc' === $attribute ) { unset( $allowed[ $tag ][ $attribute ] ); }
			}
		}
		foreach ( array( 'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'link', 'meta', 'base', 'svg', 'math' ) as $tag ) { unset( $allowed[ $tag ] ); }
		return $allowed;
	}

	public function register() {
		if ( $this->registered ) { return; }
		$this->registered = true;
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( '\MARR\Setup', 'maybe_redirect' ), 40 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_action( 'wp_ajax_marr_prepare_mcp_credentials', array( $this, 'handle_prepare_mcp_credentials_ajax' ) );
		add_action( 'wp_ajax_marr_locale_state', array( $this, 'handle_locale_state_ajax' ) );
		add_action( 'wp_ajax_marr_article_presentation_preview', array( $this, 'handle_article_presentation_preview_ajax' ) );
		add_action( 'wp_dashboard_setup', array( $this, 'register_dashboard_widget' ) );
		add_filter( 'screen_settings', array( $this, 'screen_settings' ), 10, 2 );
		add_filter( 'screen_options_show_submit', array( $this, 'screen_options_submit' ), 10, 2 );
		add_filter( 'set_screen_option_marr_admin_display_page', array( $this, 'save_screen_display_option' ), 10, 3 );
		foreach ( ActionCatalog::registered() as $action ) {
			add_action( 'admin_post_marr_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	public function page() {
		try {
			$this->validator->authorize_view();
			$this->render_page();
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\MARR\Rebuild\Support\DatabaseFailure::admin();
		}
	}

	private function dispatch( $action ) {
		$route = ActionCatalog::get( $action );
		if ( null === $route ) {
			wp_die( esc_html__( 'この操作の権限境界を確認できません。', 'editorial-task-advisor' ), '', array( 'response' => 404 ) );
			return;
		}
		try {
			$result = $this->validator->authorize( $route );
			if ( is_wp_error( $result ) ) {
				$_POST['marr_return_view'] = 'dashboard';
				$this->result_redirect( $result, '' );
				return;
			}
			\MARR\Rebuild\Feedback\UsageFeedback::record_action( $route['action'] );
			$command = $route['command'];
			$this->$command();
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\MARR\Rebuild\Support\DatabaseFailure::admin();
		}
	}

	public function handle_locale_state_ajax() {
		$state = array();
		try {
			$this->validator->authorize_ajax( 'marr_locale_state', false );
			if ( function_exists( 'nocache_headers' ) ) { nocache_headers(); }
			$state = \MARR\Admin_UI_Localization::state();
			wp_send_json_success( $state );
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\MARR\Rebuild\Support\DatabaseFailure::ajax( $state );
		}
	}

	/** Authenticated display-only preview. No setting, approval, job or provider write. */
	public function handle_article_presentation_preview_ajax() {
		try {
			$this->validator->authorize_ajax( 'marr_article_presentation_preview', true );
			$mode = $_POST['mode'] ?? 'preview';
			if ( ! is_string( $mode ) || ! in_array( $mode, array( 'preview', 'default' ), true ) ) { wp_send_json_error( array( 'message'=>'プレビューの操作を選び直してください。' ), 400 ); return; }
			$presentation = $_POST['article_presentation'] ?? null;
			$rules = 'default' === $mode ? \MARR\Article_Presentation::defaults() : \MARR\Content_Rules::presentation_preview_input( is_array( $presentation ) ? wp_unslash( $presentation ) : null );
			if ( is_wp_error( $rules ) ) { wp_send_json_error( array( 'message'=>$rules->get_error_message() ), 400 ); return; }
			$result = \MARR\Article_Presentation::preview_blocks( $rules );
			if ( is_wp_error( $result ) ) { wp_send_json_error( array( 'message'=>$result->get_error_message() ), 400 ); return; }
			if ( function_exists( 'nocache_headers' ) ) { nocache_headers(); }
			wp_send_json_success( $result );
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) { \MARR\Rebuild\Support\DatabaseFailure::ajax(); }
	}

	public function handle_prepare_mcp_credentials_ajax() {
		$state = array();
		try {
			$state = \MARR\Admin_UI_Localization::state();
			$this->validator->authorize_ajax( 'marr_prepare_mcp_credentials', true, $state );
			$this->command_prepare_mcp_credentials_ajax();
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\MARR\Rebuild\Support\DatabaseFailure::ajax( $state );
		}
	}

	// Named compatibility entrypoints remain callable by WordPress and integrations.
	public function handle_usage_feedback() { $this->dispatch( 'usage_feedback' ); }
	private function command_usage_feedback() {
		$operation = isset( $_POST['feedback_op'] ) ? (string) wp_unslash( $_POST['feedback_op'] ) : '';
		$revision = isset( $_POST['feedback_revision'] ) ? (string) wp_unslash( $_POST['feedback_revision'] ) : '';
		$confirm = isset( $_POST['feedback_confirm'] ) && '1' === (string) $_POST['feedback_confirm'];
		$result = \MARR\Rebuild\Feedback\UsageFeedback::act( $operation, $revision, $confirm );
		$_POST['marr_return_view'] = 'advanced'; $_POST['marr_return_anchor'] = 'marr-usage-feedback';
		$this->result_redirect( $result, '改善用集計の設定を保存しました。共有と削除の確認状況は製品改善の欄に表示します。' );
	}
	public function handle_save_settings() { $this->dispatch( 'save_settings' ); }
	public function handle_preflight() { $this->dispatch( 'preflight' ); }
	public function handle_sync_corpus() { $this->dispatch( 'sync_corpus' ); }
	public function handle_capture_templates() { $this->dispatch( 'capture_templates' ); }
	public function handle_test_api() { $this->dispatch( 'test_api' ); }
	public function handle_send_support_diagnostics() { $this->dispatch( 'send_support_diagnostics' ); }
	public function handle_check_support_diagnostics() { $this->dispatch( 'check_support_diagnostics' ); }
	public function handle_test_notification() { $this->dispatch( 'test_notification' ); }
	public function handle_test_google() { $this->dispatch( 'test_google' ); }
	public function handle_import_revenue() { $this->dispatch( 'import_revenue' ); }
	public function handle_refresh_decisions() { $this->dispatch( 'refresh_decisions' ); }
	public function handle_internal_links_rollback() { $this->dispatch( 'internal_links_rollback' ); }
	public function handle_dry_select() { $this->dispatch( 'dry_select' ); }
	public function handle_queue_run() { $this->dispatch( 'queue_run' ); }
	public function handle_tick() { $this->dispatch( 'tick' ); }
	public function handle_resume() { $this->dispatch( 'resume' ); }
	public function handle_restart_text() { $this->dispatch( 'restart_text' ); }
	public function handle_add_draft_cover() { $this->dispatch( 'add_draft_cover' ); }
	public function handle_arm_draft_cover() { $this->dispatch( 'arm_draft_cover' ); }
	public function handle_attach_draft_cover() { $this->dispatch( 'attach_draft_cover' ); }
	public function handle_retry_cover() { $this->dispatch( 'retry_cover' ); }
	public function handle_restart_cover() { $this->dispatch( 'restart_cover' ); }
	public function handle_adopt() { $this->dispatch( 'adopt' ); }
	public function handle_create_role() { $this->dispatch( 'create_role' ); }
	public function handle_queue_new_article() { $this->dispatch( 'queue_new_article' ); }
	public function handle_approve_new_article() { $this->dispatch( 'approve_new_article' ); }
	public function handle_read_automatic_research_diagnostic() { $this->dispatch( 'read_automatic_research_diagnostic' ); }
	public function handle_decline_new_article() { $this->dispatch( 'decline_new_article' ); }
	public function handle_reevaluate_new_article() { $this->dispatch( 'reevaluate_new_article' ); }
	public function handle_discard_stopped_run() { $this->dispatch( 'discard_stopped_run' ); }
	public function handle_register_cover_font() { $this->dispatch( 'register_cover_font' ); }
	public function handle_migrate_cover_font() { $this->dispatch( 'migrate_cover_font' ); }
	public function handle_replace_work_copy() { $this->dispatch( 'replace_work_copy' ); }
	public function handle_revise_draft() { $this->dispatch( 'revise_draft' ); }
	public function handle_discard_draft() { $this->dispatch( 'discard_draft' ); }
	public function handle_prepare_workspace() { $this->dispatch( 'prepare_workspace' ); }
	public function handle_save_connections() { $this->dispatch( 'save_connections' ); }
	public function handle_save_external_ai() { $this->dispatch( 'save_external_ai' ); }
	public function handle_save_rules() { $this->dispatch( 'save_rules' ); }
	public function handle_refresh_editorial_understanding() { $this->dispatch( 'refresh_editorial_understanding' ); }
	public function handle_affiliate_preview() { $this->dispatch( 'affiliate_preview' ); }
	public function handle_affiliate_approve() { $this->dispatch( 'affiliate_approve' ); }
	public function handle_affiliate_rollback() { $this->dispatch( 'affiliate_rollback' ); }
	public function handle_refresh_article_health() { $this->dispatch( 'refresh_article_health' ); }
	public function handle_save_ui_language() { $this->dispatch( 'save_ui_language' ); }
	public function handle_internal_links_observe() { $this->dispatch( 'internal_links_observe' ); }
	public function handle_internal_links_confirm() { $this->dispatch( 'internal_links_confirm' ); }
	public function handle_internal_links_apply() { $this->dispatch( 'internal_links_apply' ); }
}

// Legacy references retain their public class/constant contract, not a legacy runtime.
if ( ! class_exists( '\MARR\Admin', false ) ) {
	class_alias( Controller::class, 'MARR\\Admin' );
}
