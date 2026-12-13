<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only editorial data service shared by the admin UI and Abilities API.
 *
 * This class must not perform network requests, start paid work, mutate posts,
 * settings, Runs, budgets, or persist audit events. It only reshapes already
 * stored MARR/WordPress state into bounded, sanitized snapshots.
 */
final class Editorial_Read_Service {
	const VERSION = 'editorial-read-service-v1';

	public static function budget_status() {
		$state = Budget_Status::snapshot();
		return array(
			'month_cost_usd'      => (float) ( $state['month_cost_usd'] ?? 0 ),
			'month_budget_usd'    => (float) ( $state['month_cap_usd'] ?? 0 ),
			'month_remaining_usd' => (float) ( $state['month_remaining_usd'] ?? 0 ),
			'next_run'            => self::next_run_snapshot( (array) ( $state['next_run'] ?? array() ) ),
			'needs_attention'     => empty( $state['ok'] ),
		);
	}

	public static function editorial_status() {
		$decision = Decision::status();
		$brief = Daily_Brief::for_today();
		$review = self::review_queue_state();
		if ( is_wp_error( $review ) ) {
			return $review;
		}
		$review_count = (int) ( $review['count'] ?? 0 );
		return array(
			'daily_action'         => is_array( $brief ) ? self::clean_text( (string) ( $brief['action'] ?? '' ), 64 ) : '',
			'decision_complete'    => ! empty( $decision['complete'] ),
			'recommendation_count' => max( 0, (int) ( $decision['row_count'] ?? $decision['post_count'] ?? 0 ) ),
			'opportunity_count'    => max( 0, (int) ( $decision['opportunity_count'] ?? 0 ) ),
			'review_waiting_count' => max( 0, $review_count ),
			'scheduled_generation' => 'recommendation_only',
			'generation_start'     => 'human_only',
			'publication'          => 'human_only',
			'replacement'          => 'human_only',
		);
	}

	public static function site_editorial_report() {
		return Site_Editorial_Report::snapshot();
	}

	public static function today() {
		$brief = Daily_Brief::for_today();
		if ( ! is_array( $brief ) || empty( $brief ) ) {
			return array(
				'available'                   => false,
				'date_key'                    => Daily_Brief::date_key(),
				'action'                      => '',
				'label'                       => '',
				'summary'                     => '',
				'post_id'                     => 0,
				'post_title'                  => '',
				'query_text'                  => '',
				'score'                       => 0.0,
				'confidence'                  => 0.0,
				'decision_action'             => '',
				'reasons'                     => array(),
				'scope'                       => self::brief_scope( array() ),
				'policy_version'              => Daily_Brief::POLICY_VERSION,
				'created_at'                  => '',
				'human_confirmation_required' => true,
				'paid_generation_started'     => false,
			);
		}

		return array(
			'available'                   => true,
			'date_key'                    => self::clean_text( (string) ( $brief['date_key'] ?? '' ), 10 ),
			'action'                      => self::clean_text( (string) ( $brief['action'] ?? '' ), 64 ),
			'label'                       => self::clean_text( (string) ( $brief['label'] ?? '' ), 200 ),
			'summary'                     => self::clean_text( (string) ( $brief['summary'] ?? '' ), 1000 ),
			'post_id'                     => max( 0, (int) ( $brief['post_id'] ?? 0 ) ),
			'post_title'                  => self::clean_text( (string) ( $brief['post_title'] ?? '' ), 500 ),
			'query_text'                  => self::clean_text( (string) ( $brief['query_text'] ?? '' ), 500 ),
			'score'                       => self::bounded_float( $brief['score'] ?? 0, 0, 100 ),
			'confidence'                  => self::bounded_float( $brief['confidence'] ?? 0, 0, 1 ),
			'decision_action'             => self::clean_text( (string) ( $brief['decision_action'] ?? '' ), 64 ),
			'reasons'                     => self::clean_string_list( (array) ( $brief['reasons'] ?? array() ), 8, 800 ),
			'scope'                       => self::brief_scope( (array) ( $brief['scope'] ?? array() ) ),
			'policy_version'              => self::clean_text( (string) ( $brief['policy_version'] ?? Daily_Brief::POLICY_VERSION ), 100 ),
			'created_at'                  => self::clean_text( (string) ( $brief['created_at'] ?? '' ), 32 ),
			'human_confirmation_required' => true,
			'paid_generation_started'     => false,
		);
	}

	/**
	 * Raw review state shared with the admin screen. No network or mutations.
	 */
	public static function review_queue_state() {
		if ( ! DB::version_ready() ) {
			return new \WP_Error( 'marr_ability_db_not_ready', 'AI編集部の保存データを安全に読み取れる状態ではありません。' );
		}
		global $wpdb;
		$draft_runs = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM %i WHERE draft_post_id > 0 AND status IN ('completed','ready_for_human_publish','paused','failed') ORDER BY id DESC LIMIT 60", DB::table( 'runs' ) ),
			ARRAY_A
		);
		if ( ! is_array( $draft_runs ) || ! empty( $wpdb->last_error ) ) {
			return new \WP_Error( 'marr_ability_review_queue_unreadable', 'レビュー待ちの保存状態を読み取れません。' );
		}

		$ready = array();
		$technical_attention = array();
		foreach ( $draft_runs as $run ) {
			$draft_id = (int) ( $run['draft_post_id'] ?? 0 );
			$draft = $draft_id > 0 ? get_post( $draft_id ) : null;
			if ( ! $draft || 'draft' !== (string) $draft->post_status ) {
				continue;
			}
			if ( in_array( (string) ( $run['status'] ?? '' ), array( 'completed', 'ready_for_human_publish' ), true ) ) {
				$ready[] = $run;
			} else {
				$technical_attention[] = $run;
			}
		}

		$decisions = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM %i WHERE execution_type = 'new_article' AND status = 'paused' AND stage = 'AWAITING_NEW_ARTICLE_DECISION' AND completed_at IS NULL ORDER BY id DESC LIMIT 20", DB::table( 'runs' ) ),
			ARRAY_A
		);
		if ( ! is_array( $decisions ) || ! empty( $wpdb->last_error ) ) {
			return new \WP_Error( 'marr_ability_review_decisions_unreadable', '編集評価待ちの保存状態を読み取れません。' );
		}

		return array(
			'ready'               => $ready,
			'decisions'           => $decisions,
			'technical_attention' => $technical_attention,
			'count'               => count( $ready ) + count( $decisions ),
			'problem_count'       => count( $technical_attention ),
		);
	}

	public static function review_queue( array $input = array() ) {
		$limit = max( 1, min( 50, (int) ( $input['limit'] ?? 25 ) ) );
		$state = self::review_queue_state();
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		$items = array();
		foreach ( (array) $state['decisions'] as $run ) {
			if ( count( $items ) >= $limit ) {
				break;
			}
			$result = json_decode( (string) ( $run['result_json'] ?? '' ), true );
			$items[] = array(
				'type'           => 'editorial_decision',
				'run_id'         => max( 0, (int) ( $run['id'] ?? 0 ) ),
				'draft_post_id'  => 0,
				'source_post_id' => 0,
				'title'          => self::clean_text( (string) ( $run['input_title'] ?? '新規記事候補' ), 500 ),
				'status'         => self::clean_text( (string) ( $run['status'] ?? '' ), 64 ),
				'stage'          => self::clean_text( (string) ( $run['stage'] ?? '' ), 80 ),
				'recommendation' => is_array( $result ) ? self::clean_text( (string) ( $result['editorial_recommendation'] ?? '' ), 64 ) : '',
				'created_at'     => self::clean_text( (string) ( $run['created_at'] ?? '' ), 32 ),
				'next_action'    => 'review_editorial_evaluation',
			);
		}
		foreach ( (array) $state['ready'] as $run ) {
			if ( count( $items ) >= $limit ) {
				break;
			}
			$is_new = 'new_article' === (string) ( $run['execution_type'] ?? '' );
			$source_id = max( 0, (int) ( $run['source_post_id'] ?? 0 ) );
			$title = $is_new ? (string) ( $run['input_title'] ?? '' ) : ( $source_id > 0 ? (string) get_the_title( $source_id ) : '' );
			$items[] = array(
				'type'           => $is_new ? 'new_article_draft' : 'rewrite_draft',
				'run_id'         => max( 0, (int) ( $run['id'] ?? 0 ) ),
				'draft_post_id'  => max( 0, (int) ( $run['draft_post_id'] ?? 0 ) ),
				'source_post_id' => $source_id,
				'title'          => self::clean_text( $title, 500 ),
				'status'         => self::clean_text( (string) ( $run['status'] ?? '' ), 64 ),
				'stage'          => self::clean_text( (string) ( $run['stage'] ?? '' ), 80 ),
				'recommendation' => '',
				'created_at'     => self::clean_text( (string) ( $run['created_at'] ?? '' ), 32 ),
				'next_action'    => 'review_completed_draft',
			);
		}
		return array(
			'count'                   => max( 0, (int) ( $state['count'] ?? 0 ) ),
			'returned_count'          => count( $items ),
			'technical_problem_count' => max( 0, (int) ( $state['problem_count'] ?? 0 ) ),
			'items'                   => $items,
		);
	}

	public static function rewrite_candidates( array $input = array() ) {
		$limit = max( 1, min( 50, (int) ( $input['limit'] ?? 10 ) ) );
		$minimum_priority = self::bounded_float( $input['minimum_priority'] ?? 0, 0, 100 );
		$reason_filter = sanitize_key( (string) ( $input['reason_type'] ?? '' ) );
		$allowed_reason_filters = array( '', 'search', 'ux', 'revenue', 'internal' );
		if ( ! in_array( $reason_filter, $allowed_reason_filters, true ) ) {
			return new \WP_Error( 'marr_ability_reason_type_invalid', 'reason_typeが対応している値ではありません。' );
		}

		$rows = Decision::recent( 200 );
		global $wpdb;
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			return new \WP_Error( 'marr_ability_rewrite_candidates_unreadable', 'リライト候補の保存データを読み取れません。' );
		}
		$items = array();
		foreach ( $rows as $row ) {
			if ( 'rewrite' !== (string) ( $row['action'] ?? '' ) ) {
				continue;
			}
			$priority = self::bounded_float( $row['priority_score'] ?? 0, 0, 100 );
			if ( $priority < $minimum_priority ) {
				continue;
			}
			$reason_type = self::dominant_reason_type( $row );
			if ( '' !== $reason_filter && $reason_filter !== $reason_type ) {
				continue;
			}
			$post_id = max( 0, (int) ( $row['post_id'] ?? 0 ) );
			$reasons = json_decode( (string) ( $row['reasons_json'] ?? '' ), true );
			$items[] = array(
				'post_id'        => $post_id,
				'title'          => self::clean_text( $post_id > 0 ? (string) get_the_title( $post_id ) : '', 500 ),
				'action'         => 'rewrite',
				'action_label'   => self::clean_text( Decision::action_label( 'rewrite' ), 120 ),
				'priority_score' => $priority,
				'confidence'     => self::bounded_float( $row['confidence'] ?? 0, 0, 1 ),
				'reason_type'    => $reason_type,
				'reasons'        => is_array( $reasons ) ? self::clean_string_list( $reasons, 8, 800 ) : array(),
				'date_key'       => self::clean_text( (string) ( $row['date_key'] ?? '' ), 10 ),
			);
			if ( count( $items ) >= $limit ) {
				break;
			}
		}
		return array(
			'count'            => count( $items ),
			'minimum_priority' => $minimum_priority,
			'reason_type'      => $reason_filter,
			'items'            => $items,
		);
	}

	public static function post_evidence( array $input ) {
		$post_id = max( 0, (int) ( $input['post_id'] ?? 0 ) );
		if ( $post_id <= 0 ) {
			return new \WP_Error( 'marr_ability_post_id_required', 'post_idを指定してください。' );
		}
		$row = Decision::latest_checked( $post_id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( ! is_array( $row ) ) {
			return new \WP_Error( 'marr_ability_evidence_not_found', '指定記事の保存済み判断根拠がありません。' );
		}

		$metrics = self::decode_array( $row['metrics_json'] ?? '' );
		$audit = self::decode_array( $row['audit_json'] ?? '' );
		$quality = self::decode_array( $row['quality_json'] ?? '' );
		$reasons = self::decode_array( $row['reasons_json'] ?? '' );
		$gsc = isset( $metrics['gsc'] ) && is_array( $metrics['gsc'] ) ? $metrics['gsc'] : array();
		$ga4 = isset( $metrics['ga4'] ) && is_array( $metrics['ga4'] ) ? $metrics['ga4'] : array();

		return array(
			'post_id'        => $post_id,
			'title'          => self::clean_text( (string) get_the_title( $post_id ), 500 ),
			'action'         => self::clean_text( (string) ( $row['action'] ?? '' ), 64 ),
			'action_label'   => self::clean_text( Decision::action_label( (string) ( $row['action'] ?? '' ) ), 160 ),
			'priority_score' => self::bounded_float( $row['priority_score'] ?? 0, 0, 100 ),
			'confidence'     => self::bounded_float( $row['confidence'] ?? 0, 0, 1 ),
			'scores'         => array(
				'search'   => self::bounded_float( $row['search_score'] ?? 0, 0, 100 ),
				'ux'       => self::bounded_float( $row['ux_score'] ?? 0, 0, 100 ),
				'revenue'  => self::bounded_float( $row['revenue_score'] ?? 0, 0, 100 ),
				'internal' => self::bounded_float( $row['internal_score'] ?? 0, 0, 100 ),
			),
			'reasons'        => self::clean_string_list( $reasons, 8, 800 ),
			'gsc'            => self::gsc_snapshot( $gsc ),
			'ga4'            => self::ga4_snapshot( $ga4 ),
			'internal'       => array(
				'available'        => ! empty( $audit ),
				'score'            => self::bounded_float( $audit['score'] ?? 0, 0, 100 ),
				'age_days'         => max( 0, (int) ( $audit['age_days'] ?? 0 ) ),
				'inbound_sources'  => max( 0, (int) ( $audit['internal_inbound_sources'] ?? $audit['internal_inbound'] ?? 0 ) ),
				'outbound_links'   => max( 0, (int) ( $audit['internal_outbound'] ?? 0 ) ),
				'findings'         => self::clean_string_list( (array) ( $audit['findings'] ?? array() ), 8, 500 ),
			),
			'quality'         => self::quality_snapshot( $quality ),
			'date_key'        => self::clean_text( (string) ( $row['date_key'] ?? '' ), 10 ),
			'created_at'      => self::clean_text( (string) ( $row['created_at'] ?? '' ), 32 ),
		);
	}

	public static function google_signals( array $input ) {
		$evidence = self::post_evidence( $input );
		if ( is_wp_error( $evidence ) ) {
			return $evidence;
		}
		$google = Service_Connection::google();
		$fresh = Decision::freshness();
		return array(
			'post_id'          => (int) $evidence['post_id'],
			'title'            => (string) $evidence['title'],
			'connection_state' => self::clean_text( (string) ( $google['state'] ?? '' ), 64 ),
			'connection_method'=> self::clean_text( (string) ( $google['method'] ?? '' ), 64 ),
			'analysis_fresh'   => ! empty( $fresh['fresh'] ),
			'analysis_created_at' => self::clean_text( (string) ( $fresh['created_at'] ?? '' ), 32 ),
			'gsc'              => (array) $evidence['gsc'],
			'ga4'              => (array) $evidence['ga4'],
		);
	}

	public static function recent_activity( array $input = array() ) {
		if ( ! DB::version_ready() ) {
			return new \WP_Error( 'marr_ability_db_not_ready', 'AI編集部の保存データを安全に読み取れる状態ではありません。' );
		}
		$limit = max( 1, min( 50, (int) ( $input['limit'] ?? 20 ) ) );
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, execution_type, source_post_id, input_title, status, stage, estimated_cost_usd, created_at, updated_at, completed_at FROM %i ORDER BY id DESC LIMIT %d',
				DB::table( 'runs' ),
				$limit
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			return new \WP_Error( 'marr_ability_recent_activity_unreadable', '最近のAI編集部処理を読み取れません。' );
		}
		$items = array();
		foreach ( $rows as $row ) {
			$source_id = max( 0, (int) ( $row['source_post_id'] ?? 0 ) );
			$title = (string) ( $row['input_title'] ?? '' );
			if ( '' === $title && $source_id > 0 ) {
				$title = (string) get_the_title( $source_id );
			}
			$items[] = array(
				'run_id'            => max( 0, (int) ( $row['id'] ?? 0 ) ),
				'execution_type'    => self::clean_text( (string) ( $row['execution_type'] ?? '' ), 64 ),
				'source_post_id'    => $source_id,
				'title'             => self::clean_text( $title, 500 ),
				'status'            => self::clean_text( (string) ( $row['status'] ?? '' ), 64 ),
				'stage'             => self::clean_text( (string) ( $row['stage'] ?? '' ), 100 ),
				'paid_work_recorded'=> (float) ( $row['estimated_cost_usd'] ?? 0 ) > 0,
				'created_at'        => self::clean_text( (string) ( $row['created_at'] ?? '' ), 32 ),
				'updated_at'        => self::clean_text( (string) ( $row['updated_at'] ?? '' ), 32 ),
				'completed_at'      => self::clean_text( (string) ( $row['completed_at'] ?? '' ), 32 ),
			);
		}
		return array( 'count' => count( $items ), 'items' => $items );
	}

	public static function site_health() {
		$budget = Budget_Status::snapshot();
		$google = Service_Connection::google();
		$ai = Service_Connection::ai();
		$review = self::review_queue_state();
		$scheduler = DB::scheduler_health();
		$last_error = get_option( 'marr_product_state_last_error', array() );
		$last_error = is_array( $last_error ) ? $last_error : array();
		return array(
			'plugin_version'          => defined( 'MARR_VERSION' ) ? self::clean_text( (string) MARR_VERSION, 32 ) : '',
			'db_ready'                => DB::version_ready(),
			'db_schema'               => (string) DB::VERSION,
			'product_state_generation'=> class_exists( __NAMESPACE__ . '\Product_State' ) ? (int) Product_State::VERSION : 0,
			'scheduler_state'         => self::clean_text( (string) ( $scheduler['state'] ?? 'unknown' ), 32 ),
			'scheduler_last_started_at' => self::clean_text( (string) ( $scheduler['last_started_at'] ?? '' ), 32 ),
			'scheduler_last_completed_at' => self::clean_text( (string) ( $scheduler['last_completed_at'] ?? '' ), 32 ),
			'scheduler_last_success_at' => self::clean_text( (string) ( $scheduler['last_success_at'] ?? '' ), 32 ),
			'scheduler_last_failure_at' => self::clean_text( (string) ( $scheduler['last_failure_at'] ?? '' ), 32 ),
			'scheduler_last_failure_code' => sanitize_key( (string) ( $scheduler['last_failure_code'] ?? '' ) ),
			'scheduler_last_failure_reason' => self::clean_text( (string) ( $scheduler['last_failure_reason'] ?? '' ), 1000 ),
			'scheduler_next_scheduled_at' => self::clean_text( (string) ( $scheduler['next_scheduled_at'] ?? '' ), 32 ),
			'scheduler_job_running'   => ! empty( $scheduler['job_running'] ),
			'scheduler_stale_recovery_count' => max( 0, (int) ( $scheduler['stale_recovery_count'] ?? 0 ) ),
			'ai_state'                => self::clean_text( (string) ( $ai['state'] ?? '' ), 64 ),
			'google_state'            => self::clean_text( (string) ( $google['state'] ?? '' ), 64 ),
			'google_method'           => self::clean_text( (string) ( $google['method'] ?? '' ), 64 ),
			'budget_needs_attention'  => empty( $budget['ok'] ),
			'review_waiting_count'    => is_wp_error( $review ) ? 0 : max( 0, (int) ( $review['count'] ?? 0 ) ),
			'technical_problem_count' => is_wp_error( $review ) ? 0 : max( 0, (int) ( $review['problem_count'] ?? 0 ) ),
			'last_error_code'         => sanitize_key( (string) ( $last_error['code'] ?? '' ) ),
			'safety_boundaries'       => array(
				'scheduled_generation' => 'recommendation_only',
				'generation_start'     => 'human_only',
				'publication'          => 'human_only',
				'replacement'          => 'human_only',
			),
		);
	}

	public static function explain_recommendation( array $input ) {
		$post_id = max( 0, (int) ( $input['post_id'] ?? 0 ) );
		if ( $post_id <= 0 ) {
			return new \WP_Error( 'marr_ability_post_id_required', 'post_idを指定してください。' );
		}
		$row = Decision::latest_checked( $post_id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( ! is_array( $row ) ) {
			return new \WP_Error( 'marr_ability_recommendation_not_found', '指定記事の保存済みおすすめがありません。' );
		}
		$explanation = Explainability::decision_explanation( $row );
		$sources = array();
		foreach ( array_slice( (array) ( $explanation['sources'] ?? array() ), 0, 5 ) as $source ) {
			$sources[] = array(
				'label'       => self::clean_text( (string) ( $source['label'] ?? '' ), 240 ),
				'score'       => self::bounded_float( $source['score'] ?? 0, 0, 100 ),
				'score_label' => self::clean_text( (string) ( $source['score_label'] ?? '' ), 120 ),
				'current'     => self::clean_text( (string) ( $source['current'] ?? '' ), 800 ),
				'previous'    => self::clean_text( (string) ( $source['previous'] ?? '' ), 800 ),
			);
		}
		return array(
			'post_id'          => $post_id,
			'title'            => self::clean_text( (string) get_the_title( $post_id ), 500 ),
			'action'           => self::clean_text( (string) ( $row['action'] ?? '' ), 64 ),
			'action_title'     => self::clean_text( (string) ( $explanation['action_title'] ?? '' ), 240 ),
			'action_detail'    => self::clean_text( (string) ( $explanation['action_detail'] ?? '' ), 1200 ),
			'change_effect'    => self::clean_text( (string) ( $explanation['change_effect'] ?? '' ), 1200 ),
			'confidence_label' => self::clean_text( (string) ( $explanation['confidence_label'] ?? '' ), 120 ),
			'reasons'          => self::clean_string_list( (array) ( $explanation['reasons'] ?? array() ), 8, 800 ),
			'sources'          => $sources,
			'quality_notes'    => self::clean_string_list( (array) ( $explanation['quality_notes'] ?? array() ), 12, 800 ),
		);
	}

	private static function brief_scope( array $scope ) {
		return array(
			'gsc_configured'     => ! empty( $scope['gsc_configured'] ),
			'ga4_configured'     => ! empty( $scope['ga4_configured'] ),
			'post_count'         => max( 0, (int) ( $scope['post_count'] ?? 0 ) ),
			'opportunity_count'  => max( 0, (int) ( $scope['opportunity_count'] ?? 0 ) ),
			'analysis_created_at'=> self::clean_text( (string) ( $scope['analysis_created_at'] ?? '' ), 32 ),
		);
	}

	private static function next_run_snapshot( array $next ) {
		return array(
			'known'         => ! empty( $next['known'] ),
			'can_start'     => ! empty( $next['can_start'] ),
			'reserve_usd'   => max( 0.0, (float) ( $next['reserve_usd'] ?? 0 ) ),
			'shortfall_usd' => max( 0.0, (float) ( $next['shortfall_usd'] ?? 0 ) ),
		);
	}

	private static function gsc_snapshot( array $gsc ) {
		$current = self::gsc_period( isset( $gsc['current'] ) && is_array( $gsc['current'] ) ? $gsc['current'] : array() );
		$previous = self::gsc_period( isset( $gsc['previous'] ) && is_array( $gsc['previous'] ) ? $gsc['previous'] : array() );
		// A saved explicit absence takes precedence over period-shaped placeholders.
		$source_allowed = ! array_key_exists( 'available', $gsc ) || true === $gsc['available'];
		if ( ! $source_allowed ) { $current = self::gsc_period( array() ); $previous = self::gsc_period( array() ); }
		return array(
			'available' => $source_allowed && ( self::google_period_has_values( $current ) || self::google_period_has_values( $previous ) ),
			'current' => $current,
			'previous' => $previous,
		);
	}

	private static function gsc_period( array $row ) {
		return array(
			'impressions' => self::google_signal_number( $row, 'impressions' ),
			'clicks' => self::google_signal_number( $row, 'clicks' ),
			'ctr' => self::google_signal_number( $row, 'ctr', 1.0 ),
			'position' => self::google_signal_number( $row, 'position' ),
		);
	}

	private static function ga4_snapshot( array $ga4 ) {
		$current = self::ga4_period( isset( $ga4['current'] ) && is_array( $ga4['current'] ) ? $ga4['current'] : array() );
		$previous = self::ga4_period( isset( $ga4['previous'] ) && is_array( $ga4['previous'] ) ? $ga4['previous'] : array() );
		$source_allowed = ! array_key_exists( 'available', $ga4 ) || true === $ga4['available'];
		if ( ! $source_allowed ) { $current = self::ga4_period( array() ); $previous = self::ga4_period( array() ); }
		return array(
			'available' => $source_allowed && ( self::google_period_has_values( $current ) || self::google_period_has_values( $previous ) ),
			'current' => $current,
			'previous' => $previous,
		);
	}

	private static function ga4_period( array $row ) {
		return array(
			'sessions' => self::google_signal_number( $row, 'sessions' ),
			'engagement_rate' => self::google_signal_number( $row, 'engagement_rate', 1.0 ),
			'average_session_duration' => self::google_signal_number( $row, 'average_session_duration' ),
			'scroll_rate' => self::google_signal_number( $row, 'scroll_rate', 1.0 ),
		);
	}

	/** Missing or invalid evidence stays unknown; a measured zero stays zero. */
	private static function google_signal_number( array $row, $key, $maximum = null ) {
		if ( ! array_key_exists( $key, $row ) || is_bool( $row[ $key ] ) || ! is_numeric( $row[ $key ] ) ) { return null; }
		$value = (float) $row[ $key ];
		if ( ! is_finite( $value ) || $value < 0.0 || ( null !== $maximum && $value > $maximum ) ) { return null; }
		return $value;
	}

	private static function google_period_has_values( array $period ) {
		foreach ( $period as $value ) { if ( null !== $value ) { return true; } }
		return false;
	}

	private static function quality_snapshot( array $quality ) {
		$keys = array(
			'gsc_query_daily_complete',
			'gsc_query_daily_completed_days',
			'gsc_query_daily_expected_days',
			'gsc_query_daily_saturated_days',
			'ga4_subject_to_thresholding',
			'ga4_sampled',
			'ga4_data_loss_from_other_row',
			'ga4_rows_truncated',
			'ga4_schema_restricted',
		);
		$out = array();
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $quality ) ) {
				$out[ $key ] = is_bool( $quality[ $key ] ) ? (bool) $quality[ $key ] : max( 0, (int) $quality[ $key ] );
			}
		}
		return $out;
	}

	private static function dominant_reason_type( array $row ) {
		$scores = array(
			'search'   => (float) ( $row['search_score'] ?? 0 ),
			'ux'       => (float) ( $row['ux_score'] ?? 0 ),
			'revenue'  => (float) ( $row['revenue_score'] ?? 0 ),
			'internal' => (float) ( $row['internal_score'] ?? 0 ),
		);
		arsort( $scores, SORT_NUMERIC );
		return (string) key( $scores );
	}

	private static function decode_array( $json ) {
		$decoded = json_decode( (string) $json, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	private static function clean_string_list( array $values, $limit, $max_length ) {
		$out = array();
		foreach ( $values as $value ) {
			if ( is_scalar( $value ) ) {
				$text = self::clean_text( (string) $value, $max_length );
				if ( '' !== $text ) {
					$out[] = $text;
				}
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function clean_text( $text, $max_length ) {
		$text = wp_check_invalid_utf8( (string) $text, true );
		$text = wp_strip_all_tags( $text );
		$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text );
		$text = is_string( $text ) ? trim( $text ) : '';
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, max( 1, (int) $max_length ), 'UTF-8' );
		}
		return substr( $text, 0, max( 1, (int) $max_length ) );
	}

	private static function bounded_float( $value, $min, $max ) {
		$value = (float) $value;
		return max( (float) $min, min( (float) $max, $value ) );
	}
}
