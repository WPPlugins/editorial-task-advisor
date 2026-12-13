<?php
namespace MARR;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Registers bounded, administrator-only, read-only MARR abilities.
 *
 * The adapter is intentionally non-public. It does not expose REST or MCP
 * channels, start paid generation, or write an execution audit row. Persistent
 * transport audit belongs to the optional MCP layer so these abilities remain
 * semantically read-only.
 */
final class Abilities_Adapter {
	const VERSION = 'abilities-adapter-v2';
	const CONTRACT_VERSION = 'marr-abilities-v2';
	const CATEGORY = 'marr-editorial';

	public static function register_hooks() {
		if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'wp_register_ability_category' ) ) { return; }
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
	}

	public static function register_category() {
		wp_register_ability_category( self::CATEGORY, array(
			'label' => __( 'Editorial Task Advisor', 'editorial-task-advisor' ),
			'description' => __( 'Read-only editorial status provided by the Editorial Task Advisor.', 'editorial-task-advisor' ),
		) );
	}

	public static function register_abilities() {
		foreach ( self::definitions() as $name => $definition ) {
			self::register_readonly( $name, $definition );
		}
	}

	public static function definitions() {
		return array(
			'marr/get-budget-status' => array(
				'version' => '1.1.0',
				'label' => __( 'Get AI budget status', 'editorial-task-advisor' ),
				'description' => __( 'Returns current monthly AI budget status without changing the site.', 'editorial-task-advisor' ),
				'callback' => array( __NAMESPACE__ . '\Editorial_Read_Service', 'budget_status' ),
				'input' => false,
				'output_schema' => self::budget_schema(),
			),
			'marr/get-site-editorial-status' => array(
				'version' => '1.1.0',
				'label' => __( 'Get editorial status', 'editorial-task-advisor' ),
				'description' => __( 'Returns current editorial recommendation and review counts without changing the site.', 'editorial-task-advisor' ),
				'callback' => array( __NAMESPACE__ . '\Editorial_Read_Service', 'editorial_status' ),
				'input' => false,
				'output_schema' => self::editorial_status_schema(),
			),
			'marr/get-today' => array(
				'version' => '1.0.0',
				'label' => __( 'Get today editorial task', 'editorial-task-advisor' ),
				'description' => __( 'Returns today’s saved editorial recommendation and its human-control state without starting any work.', 'editorial-task-advisor' ),
				'callback' => array( __NAMESPACE__ . '\Editorial_Read_Service', 'today' ),
				'input' => false,
				'output_schema' => self::today_schema(),
			),
			'marr/get-review-queue' => array(
				'version' => '1.0.0',
				'label' => __( 'Get review queue', 'editorial-task-advisor' ),
				'description' => __( 'Returns bounded review-waiting work that requires a human editorial decision.', 'editorial-task-advisor' ),
				'callback' => array( __NAMESPACE__ . '\Editorial_Read_Service', 'review_queue' ),
				'input' => true,
				'input_schema' => self::limit_input_schema( 50, 25 ),
				'output_schema' => self::review_queue_schema(),
			),
			'marr/list-rewrite-candidates' => array(
				'version' => '1.0.0',
				'label' => __( 'List rewrite candidates', 'editorial-task-advisor' ),
				'description' => __( 'Returns saved rewrite candidates from the latest editorial decision snapshot without creating a Run.', 'editorial-task-advisor' ),
				'callback' => array( __NAMESPACE__ . '\Editorial_Read_Service', 'rewrite_candidates' ),
				'input' => true,
				'input_schema' => self::rewrite_candidates_input_schema(),
				'output_schema' => self::rewrite_candidates_schema(),
			),
			'marr/get-post-evidence' => array(
				'version' => '1.0.0',
				'label' => __( 'Get post evidence', 'editorial-task-advisor' ),
				'description' => __( 'Returns the saved evidence behind the current editorial decision for one post.', 'editorial-task-advisor' ),
				'callback' => array( __NAMESPACE__ . '\Editorial_Read_Service', 'post_evidence' ),
				'input' => true,
				'input_schema' => self::post_id_input_schema(),
				'output_schema' => self::post_evidence_schema(),
			),
			'marr/get-google-signals' => array(
				'version' => '1.0.0',
				'label' => __( 'Get Google signals', 'editorial-task-advisor' ),
				'description' => __( 'Returns saved Search Console and Analytics signals for one post; it does not contact Google.', 'editorial-task-advisor' ),
				'callback' => array( __NAMESPACE__ . '\Editorial_Read_Service', 'google_signals' ),
				'input' => true,
				'input_schema' => self::post_id_input_schema(),
				'output_schema' => self::google_signals_schema(),
			),
			'marr/get-recent-activity' => array(
				'version' => '1.0.0',
				'label' => __( 'Get recent editorial activity', 'editorial-task-advisor' ),
				'description' => __( 'Returns bounded recent Run state without exposing prompts, credentials, article bodies, or raw logs.', 'editorial-task-advisor' ),
				'callback' => array( __NAMESPACE__ . '\Editorial_Read_Service', 'recent_activity' ),
				'input' => true,
				'input_schema' => self::limit_input_schema( 50, 20 ),
				'output_schema' => self::recent_activity_schema(),
			),
			'marr/get-site-health' => array(
				'version' => '1.0.0',
				'label' => __( 'Get Editorial Task Advisor health', 'editorial-task-advisor' ),
				'description' => __( 'Returns a sanitized local health snapshot without secrets, content bodies, or network requests.', 'editorial-task-advisor' ),
				'callback' => array( __NAMESPACE__ . '\Editorial_Read_Service', 'site_health' ),
				'input' => false,
				'output_schema' => self::site_health_schema(),
			),
			'marr/explain-recommendation' => array(
				'version' => '1.0.0',
				'label' => __( 'Explain editorial recommendation', 'editorial-task-advisor' ),
				'description' => __( 'Returns the saved explanation for one recommendation instead of asking an external AI to invent a reason.', 'editorial-task-advisor' ),
				'callback' => array( __NAMESPACE__ . '\Editorial_Read_Service', 'explain_recommendation' ),
				'input' => true,
				'input_schema' => self::post_id_input_schema(),
				'output_schema' => self::explain_recommendation_schema(),
			),
		);
	}

	private static function register_readonly( $name, array $definition ) {
		$meta = array(
			'show_in_rest' => false,
			'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
		);
		if ( function_exists( 'wp_get_wp_version' ) && version_compare( wp_get_wp_version(), '7.1', '>=' ) ) { $meta['public'] = false; }

		$args = array(
			'label' => (string) $definition['label'],
			'description' => (string) $definition['description'],
			'category' => self::CATEGORY,
			'execute_callback' => static function ( $input = array() ) use ( $name, $definition ) {
				return self::execute_readonly( $name, $definition, $input );
			},
			'permission_callback' => static function ( $input = array() ) use ( $name ) {
				return self::permission_readonly( $input, $name, 'mcp' );
			},
			'output_schema' => (array) $definition['output_schema'],
			'meta' => $meta,
		);
		if ( ! empty( $definition['input'] ) && ! empty( $definition['input_schema'] ) ) {
			$args['input_schema'] = (array) $definition['input_schema'];
		}
		wp_register_ability( $name, $args );
	}

	public static function permission_readonly( $input = array(), $ability_name = '', $surface = 'mcp' ) {
		unset( $input );
		if ( ! current_user_can( 'manage_options' ) && ! ( class_exists( __NAMESPACE__ . '\\MCP_Bridge' ) && current_user_can( MCP_Bridge::READ_CAPABILITY ) ) ) {
			return new \WP_Error( 'marr_ability_permission_denied', __( 'You do not have permission to read Editorial Task Advisor status.', 'editorial-task-advisor' ) );
		}
		$capability = Capability_Registry::ability_capability( $ability_name );
		$entitlement = Entitlement_Resolver::gate( $capability, $surface );
		if ( is_wp_error( $entitlement ) ) { return $entitlement; }
		if ( 'mcp' === $surface ) {
			if ( ! class_exists( __NAMESPACE__ . '\\MCP_Bridge' ) ) { return self::safe_error( 'marr_ability_origin_policy_unavailable', $ability_name ); }
			// These product abilities are HTTP-only; an upstream STDIO bridge can
			// otherwise call them even when the server declares HttpTransport only.
			$http_context = function_exists( 'wp_is_serving_rest_request' )
				? wp_is_serving_rest_request()
				: ( defined( 'REST_REQUEST' ) && true === REST_REQUEST );
			if ( ! MCP_Bridge::enabled() || true !== $http_context ) {
				return new \WP_Error( 'marr_ability_http_context_required', __( 'Editorial Task Advisor MCP abilities require an HTTP REST request.', 'editorial-task-advisor' ) );
			}
			$origin = MCP_Bridge::origin_permission();
			if ( is_wp_error( $origin ) ) { return $origin; }
		}
		return $entitlement;
	}

	private static function execute_readonly( $name, array $definition, $input ) {
		$permission = self::permission_readonly( $input, $name, 'mcp' );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		$callback = $definition['callback'];
		if ( ! is_callable( $callback ) ) {
			return self::safe_error( 'marr_ability_callback_unavailable', $name );
		}
		try {
			$result = ! empty( $definition['input'] )
				? call_user_func( $callback, is_array( $input ) ? $input : array() )
				: call_user_func( $callback );
		} catch ( \Throwable $e ) {
			unset( $e );
			return self::safe_error( 'marr_ability_execution_failed', $name );
		}
		if ( is_wp_error( $result ) ) {
			return self::normalize_source_error( $result, $name );
		}
		if ( ! is_array( $result ) ) {
			return self::safe_error( 'marr_ability_output_invalid', $name );
		}
		$result = self::sanitize_output( $result );
		$result['ability_version'] = (string) ( $definition['version'] ?? '1.0.0' );
		$result['contract_version'] = self::CONTRACT_VERSION;
		$result['generated_at'] = function_exists( 'current_time' ) ? (string) current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );
		$result['read_only'] = true;
		return $result;
	}

	private static function normalize_source_error( $error, $name ) {
		$source_code = sanitize_key( (string) $error->get_error_code() );
		return new \WP_Error(
			'marr_ability_source_unavailable',
			__( 'The requested Editorial Task Advisor data could not be read safely.', 'editorial-task-advisor' ),
			array(
				'ability' => sanitize_text_field( (string) $name ),
				'source_code' => $source_code,
				'read_only' => true,
			)
		);
	}

	private static function safe_error( $code, $name ) {
		return new \WP_Error(
			sanitize_key( (string) $code ),
			__( 'The requested Editorial Task Advisor data could not be read safely.', 'editorial-task-advisor' ),
			array( 'ability' => sanitize_text_field( (string) $name ), 'read_only' => true )
		);
	}

	private static function sanitize_output( $value, $depth = 0 ) {
		if ( $depth > 10 ) { return null; }
		if ( is_array( $value ) ) {
			$out = array();
			$count = 0;
			foreach ( $value as $key => $item ) {
				if ( $count >= 250 ) { break; }
				$safe_key = is_int( $key ) ? $key : preg_replace( '/[^A-Za-z0-9_.:-]/', '', (string) $key );
				$out[ $safe_key ] = self::sanitize_output( $item, $depth + 1 );
				++$count;
			}
			return $out;
		}
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) { return $value; }
		if ( is_scalar( $value ) ) {
			$text = wp_check_invalid_utf8( (string) $value, true );
			$text = wp_strip_all_tags( $text );
			$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text );
			$text = is_string( $text ) ? trim( $text ) : '';
			if ( function_exists( 'mb_substr' ) ) { return mb_substr( $text, 0, 4000, 'UTF-8' ); }
			return substr( $text, 0, 4000 );
		}
		return null;
	}

	private static function meta_properties() {
		return array(
			'ability_version' => self::string_schema(),
			'contract_version' => self::string_schema(),
			'generated_at' => self::string_schema(),
			'read_only' => self::bool_schema(),
		);
	}

	private static function with_meta( array $properties, array $required ) {
		$properties = array_merge( $properties, self::meta_properties() );
		$required = array_values( array_unique( array_merge( $required, array( 'ability_version', 'contract_version', 'generated_at', 'read_only' ) ) ) );
		return self::object_schema( $properties, $required );
	}

	private static function string_schema() { return array( 'type' => 'string' ); }
	private static function bool_schema() { return array( 'type' => 'boolean' ); }
	private static function int_schema( $min = 0, $max = null ) {
		$schema = array( 'type' => 'integer', 'minimum' => (int) $min );
		if ( null !== $max ) { $schema['maximum'] = (int) $max; }
		return $schema;
	}
	private static function number_schema( $min = 0, $max = null ) {
		$schema = array( 'type' => 'number', 'minimum' => (float) $min );
		if ( null !== $max ) { $schema['maximum'] = (float) $max; }
		return $schema;
	}
	private static function nullable_number_schema( $min = 0, $max = null ) {
		$schema = self::number_schema( $min, $max );
		$schema['type'] = array( 'number', 'null' );
		return $schema;
	}
	private static function string_list_schema() { return array( 'type' => 'array', 'items' => self::string_schema() ); }
	private static function object_schema( array $properties, array $required = array() ) {
		$schema = array( 'type' => 'object', 'properties' => $properties, 'additionalProperties' => false );
		if ( ! empty( $required ) ) { $schema['required'] = array_values( $required ); }
		return $schema;
	}
	private static function array_schema( array $item_schema ) { return array( 'type' => 'array', 'items' => $item_schema ); }

	private static function limit_input_schema( $maximum, $default ) {
		return self::object_schema(
			array( 'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => (int) $maximum, 'default' => (int) $default ) )
		);
	}

	private static function post_id_input_schema() {
		return self::object_schema( array( 'post_id' => array( 'type' => 'integer', 'minimum' => 1 ) ), array( 'post_id' ) );
	}

	private static function rewrite_candidates_input_schema() {
		return self::object_schema(
			array(
				'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10 ),
				'minimum_priority' => array( 'type' => 'number', 'minimum' => 0, 'maximum' => 100, 'default' => 0 ),
				'reason_type' => array( 'type' => 'string', 'enum' => array( '', 'search', 'ux', 'revenue', 'internal' ), 'default' => '' ),
			)
		);
	}

	private static function next_run_schema() {
		return self::object_schema(
			array(
				'known' => self::bool_schema(), 'can_start' => self::bool_schema(),
				'reserve_usd' => self::number_schema(), 'shortfall_usd' => self::number_schema(),
			),
			array( 'known', 'can_start', 'reserve_usd', 'shortfall_usd' )
		);
	}

	private static function budget_schema() {
		return self::with_meta(
			array(
				'month_cost_usd' => self::number_schema(), 'month_budget_usd' => self::number_schema(),
				'month_remaining_usd' => self::number_schema(), 'next_run' => self::next_run_schema(),
				'needs_attention' => self::bool_schema(),
			),
			array( 'month_cost_usd', 'month_budget_usd', 'month_remaining_usd', 'next_run', 'needs_attention' )
		);
	}

	private static function editorial_status_schema() {
		return self::with_meta(
			array(
				'daily_action' => self::string_schema(), 'decision_complete' => self::bool_schema(),
				'recommendation_count' => self::int_schema(), 'opportunity_count' => self::int_schema(),
				'review_waiting_count' => self::int_schema(), 'scheduled_generation' => self::string_schema(),
				'generation_start' => self::string_schema(), 'publication' => self::string_schema(), 'replacement' => self::string_schema(),
			),
			array( 'daily_action', 'decision_complete', 'recommendation_count', 'opportunity_count', 'review_waiting_count', 'scheduled_generation', 'generation_start', 'publication', 'replacement' )
		);
	}

	private static function brief_scope_schema() {
		return self::object_schema(
			array(
				'gsc_configured' => self::bool_schema(), 'ga4_configured' => self::bool_schema(),
				'post_count' => self::int_schema(), 'opportunity_count' => self::int_schema(), 'analysis_created_at' => self::string_schema(),
			),
			array( 'gsc_configured', 'ga4_configured', 'post_count', 'opportunity_count', 'analysis_created_at' )
		);
	}

	private static function today_schema() {
		return self::with_meta(
			array(
				'available' => self::bool_schema(), 'date_key' => self::string_schema(), 'action' => self::string_schema(),
				'label' => self::string_schema(), 'summary' => self::string_schema(), 'post_id' => self::int_schema(),
				'post_title' => self::string_schema(), 'query_text' => self::string_schema(), 'score' => self::number_schema( 0, 100 ),
				'confidence' => self::number_schema( 0, 1 ), 'decision_action' => self::string_schema(), 'reasons' => self::string_list_schema(),
				'scope' => self::brief_scope_schema(), 'policy_version' => self::string_schema(), 'created_at' => self::string_schema(),
				'human_confirmation_required' => self::bool_schema(), 'paid_generation_started' => self::bool_schema(),
			),
			array( 'available', 'date_key', 'action', 'label', 'summary', 'post_id', 'post_title', 'query_text', 'score', 'confidence', 'decision_action', 'reasons', 'scope', 'policy_version', 'created_at', 'human_confirmation_required', 'paid_generation_started' )
		);
	}

	private static function review_item_schema() {
		return self::object_schema(
			array(
				'type' => self::string_schema(), 'run_id' => self::int_schema(), 'draft_post_id' => self::int_schema(),
				'source_post_id' => self::int_schema(), 'title' => self::string_schema(), 'status' => self::string_schema(),
				'stage' => self::string_schema(), 'recommendation' => self::string_schema(), 'created_at' => self::string_schema(),
				'next_action' => self::string_schema(),
			),
			array( 'type', 'run_id', 'draft_post_id', 'source_post_id', 'title', 'status', 'stage', 'recommendation', 'created_at', 'next_action' )
		);
	}

	private static function review_queue_schema() {
		return self::with_meta(
			array(
				'count' => self::int_schema(), 'returned_count' => self::int_schema(), 'technical_problem_count' => self::int_schema(),
				'items' => self::array_schema( self::review_item_schema() ),
			),
			array( 'count', 'returned_count', 'technical_problem_count', 'items' )
		);
	}

	private static function rewrite_candidate_schema() {
		return self::object_schema(
			array(
				'post_id' => self::int_schema( 1 ), 'title' => self::string_schema(), 'action' => self::string_schema(),
				'action_label' => self::string_schema(), 'priority_score' => self::number_schema( 0, 100 ),
				'confidence' => self::number_schema( 0, 1 ), 'reason_type' => self::string_schema(),
				'reasons' => self::string_list_schema(), 'date_key' => self::string_schema(),
			),
			array( 'post_id', 'title', 'action', 'action_label', 'priority_score', 'confidence', 'reason_type', 'reasons', 'date_key' )
		);
	}

	private static function rewrite_candidates_schema() {
		return self::with_meta(
			array(
				'count' => self::int_schema(), 'minimum_priority' => self::number_schema( 0, 100 ),
				'reason_type' => self::string_schema(), 'items' => self::array_schema( self::rewrite_candidate_schema() ),
			),
			array( 'count', 'minimum_priority', 'reason_type', 'items' )
		);
	}

	private static function gsc_period_schema() {
		return self::object_schema(
			array( 'impressions' => self::nullable_number_schema(), 'clicks' => self::nullable_number_schema(), 'ctr' => self::nullable_number_schema( 0, 1 ), 'position' => self::nullable_number_schema() ),
			array( 'impressions', 'clicks', 'ctr', 'position' )
		);
	}
	private static function gsc_schema() {
		return self::object_schema(
			array( 'available' => self::bool_schema(), 'current' => self::gsc_period_schema(), 'previous' => self::gsc_period_schema() ),
			array( 'available', 'current', 'previous' )
		);
	}
	private static function ga4_period_schema() {
		return self::object_schema(
			array(
				'sessions' => self::nullable_number_schema(), 'engagement_rate' => self::nullable_number_schema( 0, 1 ),
				'average_session_duration' => self::nullable_number_schema(), 'scroll_rate' => self::nullable_number_schema( 0, 1 ),
			),
			array( 'sessions', 'engagement_rate', 'average_session_duration', 'scroll_rate' )
		);
	}
	private static function ga4_schema() {
		return self::object_schema(
			array( 'available' => self::bool_schema(), 'current' => self::ga4_period_schema(), 'previous' => self::ga4_period_schema() ),
			array( 'available', 'current', 'previous' )
		);
	}

	private static function post_evidence_schema() {
		$scores = self::object_schema(
			array( 'search' => self::number_schema( 0, 100 ), 'ux' => self::number_schema( 0, 100 ), 'revenue' => self::number_schema( 0, 100 ), 'internal' => self::number_schema( 0, 100 ) ),
			array( 'search', 'ux', 'revenue', 'internal' )
		);
		$internal = self::object_schema(
			array(
				'available' => self::bool_schema(), 'score' => self::number_schema( 0, 100 ), 'age_days' => self::int_schema(),
				'inbound_sources' => self::int_schema(), 'outbound_links' => self::int_schema(), 'findings' => self::string_list_schema(),
			),
			array( 'available', 'score', 'age_days', 'inbound_sources', 'outbound_links', 'findings' )
		);
		$quality = self::object_schema(
			array(
				'gsc_query_daily_complete' => self::bool_schema(), 'gsc_query_daily_completed_days' => self::int_schema(),
				'gsc_query_daily_expected_days' => self::int_schema(), 'gsc_query_daily_saturated_days' => self::int_schema(),
				'ga4_subject_to_thresholding' => self::bool_schema(), 'ga4_sampled' => self::bool_schema(),
				'ga4_data_loss_from_other_row' => self::bool_schema(), 'ga4_rows_truncated' => self::bool_schema(), 'ga4_schema_restricted' => self::bool_schema(),
			)
		);
		return self::with_meta(
			array(
				'post_id' => self::int_schema( 1 ), 'title' => self::string_schema(), 'action' => self::string_schema(), 'action_label' => self::string_schema(),
				'priority_score' => self::number_schema( 0, 100 ), 'confidence' => self::number_schema( 0, 1 ), 'scores' => $scores,
				'reasons' => self::string_list_schema(), 'gsc' => self::gsc_schema(), 'ga4' => self::ga4_schema(), 'internal' => $internal,
				'quality' => $quality, 'date_key' => self::string_schema(), 'created_at' => self::string_schema(),
			),
			array( 'post_id', 'title', 'action', 'action_label', 'priority_score', 'confidence', 'scores', 'reasons', 'gsc', 'ga4', 'internal', 'quality', 'date_key', 'created_at' )
		);
	}

	private static function google_signals_schema() {
		return self::with_meta(
			array(
				'post_id' => self::int_schema( 1 ), 'title' => self::string_schema(), 'connection_state' => self::string_schema(),
				'connection_method' => self::string_schema(), 'analysis_fresh' => self::bool_schema(), 'analysis_created_at' => self::string_schema(),
				'gsc' => self::gsc_schema(), 'ga4' => self::ga4_schema(),
			),
			array( 'post_id', 'title', 'connection_state', 'connection_method', 'analysis_fresh', 'analysis_created_at', 'gsc', 'ga4' )
		);
	}

	private static function recent_activity_item_schema() {
		return self::object_schema(
			array(
				'run_id' => self::int_schema(), 'execution_type' => self::string_schema(), 'source_post_id' => self::int_schema(),
				'title' => self::string_schema(), 'status' => self::string_schema(), 'stage' => self::string_schema(),
				'paid_work_recorded' => self::bool_schema(), 'created_at' => self::string_schema(), 'updated_at' => self::string_schema(), 'completed_at' => self::string_schema(),
			),
			array( 'run_id', 'execution_type', 'source_post_id', 'title', 'status', 'stage', 'paid_work_recorded', 'created_at', 'updated_at', 'completed_at' )
		);
	}
	private static function recent_activity_schema() {
		return self::with_meta(
			array( 'count' => self::int_schema(), 'items' => self::array_schema( self::recent_activity_item_schema() ) ),
			array( 'count', 'items' )
		);
	}

	private static function safety_boundaries_schema() {
		return self::object_schema(
			array( 'scheduled_generation' => self::string_schema(), 'generation_start' => self::string_schema(), 'publication' => self::string_schema(), 'replacement' => self::string_schema() ),
			array( 'scheduled_generation', 'generation_start', 'publication', 'replacement' )
		);
	}
	private static function site_health_schema() {
		return self::with_meta(
			array(
				'plugin_version' => self::string_schema(), 'db_ready' => self::bool_schema(), 'db_schema' => self::string_schema(),
				'product_state_generation' => self::int_schema(), 'scheduler_state' => self::string_schema(),
				'scheduler_last_started_at' => self::string_schema(), 'scheduler_last_completed_at' => self::string_schema(),
				'scheduler_last_success_at' => self::string_schema(), 'scheduler_last_failure_at' => self::string_schema(),
				'scheduler_last_failure_code' => self::string_schema(), 'scheduler_last_failure_reason' => self::string_schema(),
				'scheduler_next_scheduled_at' => self::string_schema(), 'scheduler_job_running' => self::bool_schema(),
				'scheduler_stale_recovery_count' => self::int_schema(),
				'ai_state' => self::string_schema(), 'google_state' => self::string_schema(), 'google_method' => self::string_schema(),
				'budget_needs_attention' => self::bool_schema(), 'review_waiting_count' => self::int_schema(),
				'technical_problem_count' => self::int_schema(), 'last_error_code' => self::string_schema(),
				'safety_boundaries' => self::safety_boundaries_schema(),
			),
			array(
				'plugin_version', 'db_ready', 'db_schema', 'product_state_generation', 'scheduler_state',
				'scheduler_last_started_at', 'scheduler_last_completed_at', 'scheduler_last_success_at',
				'scheduler_last_failure_at', 'scheduler_last_failure_code', 'scheduler_last_failure_reason',
				'scheduler_next_scheduled_at', 'scheduler_job_running', 'scheduler_stale_recovery_count',
				'ai_state', 'google_state', 'google_method', 'budget_needs_attention', 'review_waiting_count',
				'technical_problem_count', 'last_error_code', 'safety_boundaries'
			)
		);
	}

	private static function explanation_source_schema() {
		return self::object_schema(
			array( 'label' => self::string_schema(), 'score' => self::number_schema( 0, 100 ), 'score_label' => self::string_schema(), 'current' => self::string_schema(), 'previous' => self::string_schema() ),
			array( 'label', 'score', 'score_label', 'current', 'previous' )
		);
	}
	private static function explain_recommendation_schema() {
		return self::with_meta(
			array(
				'post_id' => self::int_schema( 1 ), 'title' => self::string_schema(), 'action' => self::string_schema(),
				'action_title' => self::string_schema(), 'action_detail' => self::string_schema(), 'change_effect' => self::string_schema(),
				'confidence_label' => self::string_schema(), 'reasons' => self::string_list_schema(),
				'sources' => self::array_schema( self::explanation_source_schema() ), 'quality_notes' => self::string_list_schema(),
			),
			array( 'post_id', 'title', 'action', 'action_title', 'action_detail', 'change_effect', 'confidence_label', 'reasons', 'sources', 'quality_notes' )
		);
	}
}
