<?php
namespace MARR;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Sanitized support snapshot. Never includes API keys, OAuth tokens, article
 * content, email addresses, credentials, or raw WordPress options.
 */
final class Diagnostics {
	const VERSION = 'diagnostics-v2';

	public static function snapshot() {
		$editor = class_exists( __NAMESPACE__ . '\\Editor_Adapter' ) ? Editor_Adapter::status() : array();
		$budget = class_exists( __NAMESPACE__ . '\\Budget_Status' ) ? Budget_Status::snapshot() : array();
		$ai = class_exists( __NAMESPACE__ . '\\Service_Connection' ) ? Service_Connection::ai() : array();
		$google = class_exists( __NAMESPACE__ . '\\Service_Connection' ) ? Service_Connection::google() : array();
		$wp_ai = class_exists( __NAMESPACE__ . '\\WP_AI_Client_Adapter' ) ? WP_AI_Client_Adapter::status() : array();
		$lang = class_exists( __NAMESPACE__ . '\\Language_Context' ) ? Language_Context::snapshot() : array();
		$mcp = class_exists( __NAMESPACE__ . '\\MCP_Bridge' ) ? MCP_Bridge::status() : array();
		$font = class_exists( __NAMESPACE__ . '\\Cover_Font' ) ? Cover_Font::status() : array();
		$last_error = get_option( 'marr_product_state_last_error', array() );
		$last_error = is_array( $last_error ) ? $last_error : array();
		$entitlement = class_exists( __NAMESPACE__ . '\\Commercial' ) ? Commercial::entitlement_state() : array();
		$run_attention = class_exists( __NAMESPACE__ . '\\DB' ) ? DB::run_attention_state() : array();

		return array(
			'diagnostics_version' => self::VERSION,
			'plugin_version' => defined( 'MARR_VERSION' ) ? (string) MARR_VERSION : '',
			'wordpress_version' => function_exists( 'wp_get_wp_version' ) ? (string) wp_get_wp_version() : ( isset( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : '' ),
			'php_version' => PHP_VERSION,
			'db_schema' => class_exists( __NAMESPACE__ . '\\DB' ) ? (string) DB::VERSION : '',
			'product_state_generation' => class_exists( __NAMESPACE__ . '\\Product_State' ) ? (int) Product_State::VERSION : 0,
			'commercial' => array(
				'build_channel' => class_exists( __NAMESPACE__ . '\\Commercial' ) ? (string) Commercial::build_channel() : '',
				'entitlement_code' => sanitize_key( (string) ( $entitlement['code'] ?? '' ) ),
				'premium_code_present' => class_exists( __NAMESPACE__ . '\\Commercial' ) ? (bool) Commercial::premium_code_present() : false,
				'paid_generation_allowed' => ! empty( $entitlement['can_generate'] ),
			),
			'run_attention' => array(
				'read_ok' => ! empty( $run_attention['read_ok'] ),
				'needs_attention' => ! empty( $run_attention['needs_attention'] ),
				'blocked_count' => isset( $run_attention['blocked_count'] ) ? (int) $run_attention['blocked_count'] : null,
				'run_ids' => array_values( array_map( 'intval', (array) ( $run_attention['run_ids'] ?? array() ) ) ),
			),
			'ai_provider' => array(
				'id' => class_exists( __NAMESPACE__ . '\\AI_Provider' ) ? (string) AI_Provider::id() : '',
				'version' => class_exists( __NAMESPACE__ . '\\AI_Provider' ) ? (string) AI_Provider::CONTRACT_VERSION : '',
				'state' => (string) ( $ai['state'] ?? '' ),
			),
			'google' => array(
				'state' => (string) ( $google['state'] ?? '' ),
				'method' => (string) ( $google['method'] ?? '' ),
				'oauth_configured' => class_exists( __NAMESPACE__ . '\\Google_OAuth' ) ? (bool) Google_OAuth::configured() : false,
				'oauth_connected' => class_exists( __NAMESPACE__ . '\\Google_OAuth' ) ? (bool) Google_OAuth::connected() : false,
			),
			'editor' => array(
				'version' => class_exists( __NAMESPACE__ . '\\Editor_Adapter' ) ? (string) Editor_Adapter::CONTRACT_VERSION : '',
				'provider' => (string) ( $editor['provider'] ?? '' ),
				'ok' => ! empty( $editor['ok'] ),
			),
			'budget' => array(
				'version' => class_exists( __NAMESPACE__ . '\\Budget_Status' ) ? (string) Budget_Status::CONTRACT_VERSION : '',
				'policy' => class_exists( __NAMESPACE__ . '\\Budget_Policy' ) ? (string) Budget_Policy::VERSION : '',
				'read_ok' => ! empty( $budget['read_ok'] ),
				'needs_attention' => empty( $budget['ok'] ),
				'cumulative_stop_enabled' => ! empty( $budget['cumulative_active'] ),
			),
			'error_guidance' => class_exists( __NAMESPACE__ . '\\Error_Catalog' ) ? (string) Error_Catalog::CONTRACT_VERSION : '',
			'explainability' => class_exists( __NAMESPACE__ . '\\Explainability' ) ? (string) Explainability::CONTRACT_VERSION : '',
			'pricing_catalog' => array(
				'version' => class_exists( __NAMESPACE__ . '\\Pricing_Catalog' ) ? (string) Pricing_Catalog::VERSION : '',
				'verified_at_utc' => class_exists( __NAMESPACE__ . '\\Pricing_Catalog' ) ? gmdate( 'Y-m-d H:i:s', (int) Pricing_Catalog::VERIFIED_AT ) : '',
			),
			'cover_font' => array(
				'ok' => ! empty( $font['ok'] ),
				'fingerprint' => ! empty( $font['sha256'] ) ? substr( (string) $font['sha256'], 0, 12 ) : '',
			),
			'wordpress_ai_client' => array(
				'adapter' => class_exists( __NAMESPACE__ . '\\WP_AI_Client_Adapter' ) ? (string) WP_AI_Client_Adapter::VERSION : '',
				'available' => ! empty( $wp_ai['available'] ),
				'active_for_paid_generation' => ! empty( $wp_ai['active'] ),
			),
			'abilities' => array(
				'adapter' => class_exists( __NAMESPACE__ . '\\Abilities_Adapter' ) ? (string) Abilities_Adapter::VERSION : '',
				'core_available' => function_exists( 'wp_register_ability' ),
				'public_write_abilities' => 0,
			),
			'mcp' => array(
				'bridge' => (string) ( $mcp['version'] ?? '' ),
				'enabled' => ! empty( $mcp['enabled'] ),
				'default_off' => true,
				'dependency_present' => ! empty( $mcp['dependency_present'] ),
				'dependency_version' => sanitize_text_field( (string) ( $mcp['dependency_version'] ?? '' ) ),
				'dependency_compatible' => ! empty( $mcp['dependency_compatible'] ),
				'allowlist_count' => max( 0, (int) ( $mcp['allowlist_count'] ?? 0 ) ),
				'reader_role_ready' => ! empty( $mcp['reader_role_ready'] ),
			),
			'language' => array(
				'context_version' => class_exists( __NAMESPACE__ . '\\Language_Context' ) ? (string) Language_Context::VERSION : '',
				'ui_locale' => (string) ( $lang['ui_locale'] ?? '' ),
				'content_language' => (string) ( $lang['content_language'] ?? '' ),
				'output_locale' => (string) ( $lang['output_locale'] ?? '' ),
			),
			'last_product_state_error_code' => sanitize_key( (string) ( $last_error['code'] ?? '' ) ),
			'safety_boundaries' => array(
				'scheduled_generation' => 'recommendation_only',
				'generation_start' => 'human_only',
				'publication' => 'human_only',
				'replacement' => 'human_only',
			),
		);
	}

	public static function text() {
		$data = self::snapshot();
		$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return is_string( $json ) ? $json : '{}';
	}
}
