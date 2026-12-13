<?php

namespace MARR\Rebuild\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** The complete administration protocol, independent of presentation resources. */
final class ActionCatalog {
	private const REGISTERED = array(
		'usage_feedback', 'save_settings', 'preflight', 'sync_corpus', 'capture_templates',
		'send_support_diagnostics', 'check_support_diagnostics', 'test_notification', 'test_google',
		'import_revenue', 'refresh_decisions', 'internal_links_rollback', 'dry_select', 'tick',
		'discard_stopped_run', 'save_connections', 'save_external_ai', 'save_rules',
		'refresh_editorial_understanding', 'affiliate_rollback', 'refresh_article_health', 'save_ui_language',
	);
	private const COMPATIBILITY_ONLY = array( 'internal_links_observe', 'internal_links_confirm' );

	public static function registered() { return self::REGISTERED; }

	public static function get( $action ) {
		if ( ! is_string( $action ) || ! in_array( $action, array_merge( self::registered(), self::COMPATIBILITY_ONLY ), true ) ) {
			return null;
		}
		return array(
			'action' => 'marr_' . $action,
			'command' => 'command_' . $action,
			'preference_only' => in_array( $action, array( 'save_ui_language', 'usage_feedback' ), true ),
			'additional_capabilities' => array(),
		);
	}
}
