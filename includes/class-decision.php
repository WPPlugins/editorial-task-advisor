<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deterministic, explainable editorial decision layer.
 *
 * Inputs: Search Console, GA4, normalized ASP revenue, local corpus/internal audit.
 * Output: one recommended action per existing post. No AI call is required.
 */
final class Decision {
	const POLICY_VERSION = '2026-10-30-optional-google-v3';
	const SCHEDULER_FRESHNESS_TRANSIENT = 'marr_decision_scheduler_freshness';
	public static function enabled() {
		return (bool) Settings::get( 'decision_engine_enabled', 0 );
	}

	public static function auto_selection_enabled() {
		return self::enabled() && (bool) Settings::get( 'decision_auto_selection_enabled', 0 );
	}

	/** A selected but incomplete Google setup is not an absent optional source. */
	public static function google_sources_configured() {
		return '' !== trim( (string) Settings::get( 'gsc_site_url', '' ) )
			|| '' !== trim( (string) Settings::get( 'ga4_property_id', '' ) );
	}

	public static function status() {
		$value = get_option( 'marr_decision_status', array() );
		return is_array( $value ) ? $value : array();
	}

	public static function invalidate( $reason = '' ) {
		$lock_owner = wp_generate_uuid4();
		$acquired = false;
		try {
			if ( ! self::acquire_lock( $lock_owner ) ) { return false; }
			$acquired = true;
			$current = DB::read_option_fresh( 'marr_decision_status', array() );
			if ( is_array( $current ) && ( self::snapshot_pending( $current ) || ! empty( $current['opportunity_intent_pending'] ) || ! empty( $current['opportunity_state_uncertain'] ) || ! empty( $current['opportunity_do_not_retry'] ) ) ) { return false; }
			$status = array(
				'complete'       => false,
				'in_progress'    => false,
				'date_key'       => '',
				'created_at'     => '',
				'post_count'     => 0,
				'invalidated_at' => DB::now_mysql(),
				'invalidate_reason' => (string) $reason,
			);
			$ok = self::write_snapshot_status( $status, $lock_owner );
			delete_transient( self::SCHEDULER_FRESHNESS_TRANSIENT );
			if ( (string) $reason !== '' ) {
				DB::event( 0, $ok ? 'info' : 'warning', $ok ? 'decision_invalidated' : 'decision_invalidation_failed', (string) $reason );
			}
			return $ok;
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			return false;
		} finally {
			if ( $acquired ) {
				try { self::release_lock( $lock_owner ); }
				catch ( \MARR\Rebuild\Database\DatabaseException $error ) { return false; }
			}
		}
	}

	public static function freshness() {
		global $wpdb;
		$status  = self::snapshot_admission_status();
		$gsc_cache = GSC_Detail::cache_readiness();
		$gsc_cache_input_ready = self::gsc_cache_input_ready( $gsc_cache );
		$created = isset( $status['created_at'] ) ? strtotime( (string) $status['created_at'] . ' UTC' ) : 0;
		$max_age = max( 1, (int) Settings::get( 'decision_max_age_days', 8 ) ) * DAY_IN_SECONDS;
		$base_fresh = $gsc_cache_input_ready && ! self::snapshot_pending( $status ) && empty( $status['in_progress'] ) && ! empty( $status['complete'] ) && $created > 0 && ( time() - $created ) <= $max_age;
		$row_count_ok = false;
		$input_fingerprint_ok = false;
		if ( $base_fresh && ! empty( $status['date_key'] ) ) {
			$actual_count = $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE date_key = %s', DB::table( 'decisions' ), (string) $status['date_key'] )
			);
			$row_count_ok = null !== $actual_count && (int) $actual_count === (int) ( $status['post_count'] ?? 0 );
			$stored_fingerprint = isset( $status['input_fingerprint'] ) ? (string) $status['input_fingerprint'] : '';
			$current_fingerprint = self::internal_input_fingerprint();
			$input_fingerprint_ok = $stored_fingerprint !== '' && $current_fingerprint !== '' && hash_equals( $stored_fingerprint, $current_fingerprint );
		}
		$fresh = $base_fresh && $row_count_ok && $input_fingerprint_ok;
		return array(
			'fresh'      => $fresh,
			'created_at' => isset( $status['created_at'] ) ? (string) $status['created_at'] : '',
			'post_count' => isset( $status['post_count'] ) ? (int) $status['post_count'] : 0,
			'date_key'   => isset( $status['date_key'] ) ? (string) $status['date_key'] : '',
			'complete'   => ! empty( $status['complete'] ),
			'in_progress'=> ! empty( $status['in_progress'] ),
			'row_count_ok' => $row_count_ok,
			'input_fingerprint_ok' => $input_fingerprint_ok,
			'gsc_cache_read_ok' => ! empty( $gsc_cache['read_ok'] ),
			'gsc_cache_input_ready' => $gsc_cache_input_ready,
			'gsc_cache_pending' => ! empty( $gsc_cache['pending'] ),
		);
	}


	/**
	 * Cron-only freshness gate. Paid/manual execution paths continue to call
	 * freshness() directly. The expensive live-source fingerprint is cached for
	 * at most one hour while the stored decision snapshot identity is unchanged.
	 */
	public static function scheduler_freshness() {
		$status = self::snapshot_admission_status();
		$gsc_cache = GSC_Detail::cache_readiness();
		if ( self::snapshot_pending( $status ) || ! self::gsc_cache_input_ready( $gsc_cache ) ) { return self::freshness(); }
		$identity = array(
			'date_key' => (string) ( $status['date_key'] ?? '' ),
			'created_at' => (string) ( $status['created_at'] ?? '' ),
			'input_fingerprint' => (string) ( $status['input_fingerprint'] ?? '' ),
			'post_count' => (int) ( $status['post_count'] ?? 0 ),
			'complete' => ! empty( $status['complete'] ),
			'max_age_days' => max( 1, (int) Settings::get( 'decision_max_age_days', 8 ) ),
			'gsc_ready_fingerprint' => (string) $gsc_cache['fingerprint'],
		);
		$encoded = wp_json_encode( $identity, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$identity_hash = is_string( $encoded ) && $encoded !== '' ? hash( 'sha256', $encoded ) : '';
		$cached = get_transient( self::SCHEDULER_FRESHNESS_TRANSIENT );
		$today_site = wp_date( 'Y-m-d', null, Settings::site_timezone() );
		if ( $identity_hash !== '' && is_array( $cached ) && ! empty( $cached['identity_hash'] ) && hash_equals( (string) $cached['identity_hash'], $identity_hash ) && isset( $cached['result'] ) && is_array( $cached['result'] ) ) {
			$result = $cached['result'];
			if ( (string) ( $result['date_key'] ?? '' ) === $today_site ) {
				$result['scheduler_cached'] = true;
				return $result;
			}
			delete_transient( self::SCHEDULER_FRESHNESS_TRANSIENT );
		}
		$result = self::freshness();
		// Product operation should never require the site owner to press a refresh
		// button. For scheduled editorial decisions, refresh Search Console / GA4
		// at least once per site-local day even if the longer-lived analytical snapshot is
		// still acceptable for manual inspection. Multiple same-day tasks reuse the
		// verified daily snapshot instead of hammering Google APIs.
		if ( (string) ( $result['date_key'] ?? '' ) !== $today_site ) {
			$result['fresh'] = false;
			$result['scheduler_daily_refresh_required'] = true;
		} else {
			$result['scheduler_daily_refresh_required'] = false;
		}
		if ( ! empty( $result['fresh'] ) && $identity_hash !== '' ) {
			set_transient(
				self::SCHEDULER_FRESHNESS_TRANSIENT,
				array( 'identity_hash' => $identity_hash, 'result' => $result, 'cached_at' => DB::now_mysql() ),
				HOUR_IN_SECONDS
			);
		}
		$result['scheduler_cached'] = false;
		return $result;
	}

	private static function gsc_cache_input_ready( array $state ) {
		return ! empty( $state['read_ok'] ) && empty( $state['pending'] )
			&& ( '' === trim( (string) Settings::get( 'gsc_site_url', '' ) ) || ! empty( $state['format_current'] ) );
	}

	private static function internal_input_fingerprint() {
		global $wpdb;
		if ( ! DB::version_ready() ) {
			return '';
		}
		$gsc_cache = GSC_Detail::cache_readiness();
		if ( ! self::gsc_cache_input_ready( $gsc_cache ) ) { return ''; }
		$corpus_rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT post_id, post_type, status, canonical_url, slug, title, modified_at, content_hash, categories_json, outbound_links_json FROM %i WHERE status = 'publish' ORDER BY post_id ASC", DB::table( 'corpus' ) ),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error || ! is_array( $corpus_rows ) ) {
			return '';
		}
		$revenue_state = $wpdb->get_row(
			$wpdb->prepare( "SELECT COUNT(*) AS import_count, COALESCE(MAX(id), 0) AS max_id, COALESCE(MAX(imported_at), '') AS last_imported_at FROM %i", DB::table( 'revenue_imports' ) ),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error || ! is_array( $revenue_state ) ) {
			return '';
		}
		$settings_keys = array(
			'gsc_site_url', 'ga4_property_id', 'decision_lookback_days', 'decision_data_lag_days',
			'opportunity_min_impressions', 'opportunity_query_cap',
		);
		$settings_state = array();
		foreach ( $settings_keys as $key ) {
			$settings_state[ $key ] = Settings::get( $key, '' );
		}
		$live_source_signature = Corpus::source_signature();
		if ( '' === $live_source_signature ) {
			return '';
		}
		$payload = array(
			'policy_version' => self::POLICY_VERSION,
			'corpus' => $corpus_rows,
			'live_source_signature' => $live_source_signature,
			'gsc_ready_fingerprint' => (string) $gsc_cache['fingerprint'],
			'revenue_imports' => array(
				'import_count' => (int) ( $revenue_state['import_count'] ?? 0 ),
				'max_id' => (int) ( $revenue_state['max_id'] ?? 0 ),
				'last_imported_at' => (string) ( $revenue_state['last_imported_at'] ?? '' ),
			),
			'settings' => $settings_state,
		);
		$encoded = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return is_string( $encoded ) && $encoded !== '' ? hash( 'sha256', $encoded ) : '';
	}

	public static function latest( $post_id ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE post_id = %d ORDER BY id DESC LIMIT 1', DB::table( 'decisions' ), (int) $post_id ),
			ARRAY_A
		);
	}

	public static function latest_checked( $post_id ) {
		global $wpdb;
		$row = self::latest( (int) $post_id );
		if ( ! empty( $wpdb->last_error ) ) {
			return new \WP_Error( 'marr_decision_row_unreadable', '統合意思決定を読み取れないため、判断なしと推測して自動処理へ進みません。' );
		}
		if ( ! is_array( $row ) ) {
			return $row;
		}
		foreach ( array( 'quality_json', 'metrics_json', 'audit_json', 'reasons_json' ) as $json_key ) {
			$decoded = json_decode( (string) ( $row[ $json_key ] ?? '' ), true );
			if ( ! is_array( $decoded ) ) {
				return new \WP_Error( 'marr_decision_row_corrupt', '統合意思決定の根拠JSONが破損しているため、自動選定・有料生成・自動内部リンクへ進みません。' );
			}
		}
		return $row;
	}

	public static function recent( $limit = 30 ) {
		$limit = max( 1, min( 300, (int) $limit ) );
		return array_slice( self::all_current(), 0, $limit );
	}

	/**
	 * All decisions from the latest complete site-wide snapshot.
	 * Daily editorial selection uses the entire published-site decision set;
	 * UI lists may still request a small recent() slice for readability.
	 */
	public static function all_current( $checked = false ) {
		global $wpdb;
		$status = self::status();
		$date_key = ! empty( $status['date_key'] ) ? (string) $status['date_key'] : '';
		if ( '' === $date_key ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE date_key = %s ORDER BY priority_score DESC, post_id ASC', DB::table( 'decisions' ), $date_key ),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return $checked ? new \WP_Error( 'marr_decision_snapshot_unreadable', '改善おすすめの保存済みデータを読み取れないため、対応不要とは判断しません。' ) : array();
		}
		return array_values(
			array_filter(
				$rows,
				static function ( $row ) {
					$post_id = (int) ( $row['post_id'] ?? 0 );
					return $post_id > 0 && ! self::post_has_open_rewrite_work( $post_id );
				}
			)
		);
	}

	/**
	 * Recommendation/UI availability is a live-state concern, not a property of
	 * the saved analytical snapshot. An article with an unresolved rewrite Run
	 * or a review/work copy must not be offered as a new rewrite candidate.
	 */
	public static function post_has_open_rewrite_work( $post_id ) {
		$post_id = max( 0, (int) $post_id );
		if ( $post_id < 1 ) {
			return false;
		}
		return DB::source_has_open_rewrite_run( $post_id ) || Yoast::source_has_active_copy( $post_id );
	}

	public static function refresh() {
		global $wpdb;
		if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) {
			return \MARR\Rebuild\Database\RunSession::execute( static function () { return self::refresh(); } );
		}
		// Reuse an idle owned tick session, but never implicitly commit its work.
		if ( ! self::owned_snapshot_session_idle() ) {
			return new \WP_Error( 'marr_decision_transaction_context', '意思決定の更新に使う専用DB接続の待機状態を確認できないため、更新を開始しません。' );
		}
		$current = DB::read_option_fresh( 'marr_decision_status', array() );
		if ( is_array( $current ) && self::snapshot_pending( $current ) ) { return self::snapshot_uncertain(); }

		$guard = DB::operational_guard();
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$lock_owner = wp_generate_uuid4();
		if ( ! self::acquire_lock( $lock_owner ) ) {
			return new \WP_Error( 'marr_decision_locked', '別の意思決定データ更新が進行中です。' );
		}
		try {
			$current = DB::read_option_fresh( 'marr_decision_status', array() );
			if ( is_array( $current ) && self::snapshot_pending( $current ) ) {
				return self::snapshot_uncertain();
			}
			if ( is_array( $current ) && ( ! empty( $current['opportunity_intent_pending'] ) || ! empty( $current['opportunity_state_uncertain'] ) || ! empty( $current['opportunity_do_not_retry'] ) ) ) {
				$opportunity_admission_failure = new \WP_Error(
					! empty( $current['opportunity_error_code'] ) ? (string) $current['opportunity_error_code'] : 'marr_opportunity_save_uncertain',
					! empty( $current['opportunity_warning'] ) ? (string) $current['opportunity_warning'] : '検索需要候補の保存結果を確認できません。同じ更新を繰り返さず、現在の候補と技術情報を確認してください。',
					array( 'state_uncertain' => ! empty( $current['opportunity_state_uncertain'] ), 'do_not_retry' => ! empty( $current['opportunity_do_not_retry'] ), 'opportunity_intent_pending' => ! empty( $current['opportunity_intent_pending'] ) )
				);
				return $opportunity_admission_failure;
			}
			$freshness = Corpus::freshness();
			if ( empty( $freshness['fresh'] ) ) {
				$sync = Corpus::sync();
				if ( empty( $sync['complete'] ) ) {
					return new \WP_Error( 'marr_decision_corpus_incomplete', 'サイト全体の記事情報を最後まで更新できないため、サイト改善のおすすめを更新しません。' );
				}
			}

			$input_fingerprint = self::internal_input_fingerprint();
			if ( $input_fingerprint === '' ) {
				return new \WP_Error( 'marr_decision_input_fingerprint_failed', '意思決定の内部入力状態を固定できないため、外部データ取得を開始しません。' );
			}

			$site_url    = trim( (string) Settings::get( 'gsc_site_url', '' ) );
			$property_id = preg_replace( '/\D+/', '', (string) Settings::get( 'ga4_property_id', '' ) );
			$local_only = ! self::google_sources_configured();
			$gsc_ranges = GSC_Detail::date_ranges();
			$ga4_ranges = self::ga4_date_ranges();
			$external_revenue_ranges = Revenue_Import::date_ranges();
			$range_context = array( 'gsc' => $gsc_ranges, 'ga4' => $ga4_ranges, 'external_revenue' => $external_revenue_ranges );
			if ( $local_only ) {
				// Absence is not a fetched zero report. Store availability explicitly;
				// unavailable metric values remain null in the saved evidence.
				$gsc_current = $gsc_previous = array( '_marr_quality' => array( 'not_connected' => true ) );
				$query_rows = $query_rows_previous = array( 'rows' => array(), 'truncated' => false, 'warning' => '', 'source' => 'not-connected' );
				$gsc_detail = array( 'complete' => false, 'completed_days' => 0, 'expected_days' => 0 );
				$ga_current = $ga_previous = array( 'pages' => array(), 'revenue_supported' => false, 'quality' => array( 'not_connected' => true ) );
				$affiliate_current = $affiliate_previous = array( 'pages' => array(), 'supported' => false, 'site_total_clicks' => 0, 'quality' => array( 'not_connected' => true ) );
			} else {
				if ( $site_url === '' || $property_id === '' ) {
					return new \WP_Error( 'marr_decision_google_settings_missing', 'Search ConsoleプロパティとGA4プロパティIDを設定してください。' );
				}
				if ( ! Settings::gsc_property_matches_site( $site_url ) ) {
					return new \WP_Error( 'marr_gsc_scope_mismatch', 'Search Consoleプロパティがこのサイト全体を対象にしていないため、意思決定を更新しません。' );
				}
				$credential = Google::credential_status();
				if ( is_wp_error( $credential ) ) {
					return $credential;
				}

				$ga4_scope = self::verify_ga4_site_scope( $property_id, array( 'start' => $ga4_ranges['previous']['start'], 'end' => $ga4_ranges['current']['end'] ) );
				if ( is_wp_error( $ga4_scope ) ) {
					return $ga4_scope;
				}
				$gsc_current = self::fetch_gsc_pages( $site_url, $gsc_ranges['current'] );
				if ( is_wp_error( $gsc_current ) ) {
					return $gsc_current;
				}
				$gsc_previous = self::fetch_gsc_pages( $site_url, $gsc_ranges['previous'] );
				if ( is_wp_error( $gsc_previous ) ) {
					return $gsc_previous;
				}
				$gsc_detail = GSC_Detail::coverage( $gsc_ranges );
				if ( ! empty( $gsc_detail['complete'] ) ) {
					$current_detail_rows = GSC_Detail::rows_for_range( $gsc_ranges['current'] );
					$previous_detail_rows = GSC_Detail::rows_for_range( $gsc_ranges['previous'] );
					if ( ! is_wp_error( $current_detail_rows ) && ! is_wp_error( $previous_detail_rows ) ) {
						$query_rows = array(
							'rows' => $current_detail_rows,
							'truncated' => ! empty( $gsc_detail['current']['saturated_days'] ),
							'warning' => ! empty( $gsc_detail['current']['warning_days'] ) ? 'GSC日次詳細キャッシュに品質警告があります。' : '',
							'source' => 'daily-cache',
						);
						$query_rows_previous = array(
							'rows' => $previous_detail_rows,
							'truncated' => ! empty( $gsc_detail['previous']['saturated_days'] ),
							'warning' => ! empty( $gsc_detail['previous']['warning_days'] ) ? 'GSC前期間の日次詳細キャッシュに品質警告があります。' : '',
							'source' => 'daily-cache',
						);
					} else {
						$query_rows = is_wp_error( $current_detail_rows ) ? array( 'rows' => array(), 'truncated' => false, 'warning' => $current_detail_rows->get_error_message(), 'source' => 'daily-cache-error' ) : array( 'rows' => $current_detail_rows, 'truncated' => false, 'warning' => '', 'source' => 'daily-cache' );
						$query_rows_previous = is_wp_error( $previous_detail_rows ) ? array( 'rows' => array(), 'truncated' => false, 'warning' => $previous_detail_rows->get_error_message(), 'source' => 'daily-cache-error' ) : array( 'rows' => $previous_detail_rows, 'truncated' => false, 'warning' => '', 'source' => 'daily-cache' );
					}
				} else {
					$query_rows = self::fetch_gsc_queries( $site_url, $gsc_ranges['current'] );
					if ( is_wp_error( $query_rows ) ) {
						$query_rows = array( 'rows' => array(), 'truncated' => false, 'warning' => $query_rows->get_error_message(), 'source' => 'range-fallback' );
					} else {
						$query_rows['source'] = 'range-fallback';
					}
					$query_rows_previous = self::fetch_gsc_queries( $site_url, $gsc_ranges['previous'] );
					if ( is_wp_error( $query_rows_previous ) ) {
						$query_rows_previous = array( 'rows' => array(), 'truncated' => false, 'warning' => $query_rows_previous->get_error_message(), 'source' => 'range-fallback' );
					} else {
						$query_rows_previous['source'] = 'range-fallback';
					}
				}

				$ga_current = self::fetch_ga4( $property_id, $ga4_ranges['current'] );
				if ( is_wp_error( $ga_current ) ) {
					return $ga_current;
				}
				$ga_previous = self::fetch_ga4( $property_id, $ga4_ranges['previous'] );
				if ( is_wp_error( $ga_previous ) ) {
					return $ga_previous;
				}
				$affiliate_current = self::fetch_ga4_affiliate_clicks( $property_id, $ga4_ranges['current'] );
				if ( is_wp_error( $affiliate_current ) ) {
					$affiliate_current = array( 'pages' => array(), 'supported' => false, 'site_total_clicks' => 0, 'warning' => $affiliate_current->get_error_message() );
				}
				$affiliate_previous = self::fetch_ga4_affiliate_clicks( $property_id, $ga4_ranges['previous'] );
				if ( is_wp_error( $affiliate_previous ) ) {
					$affiliate_previous = array( 'pages' => array(), 'supported' => false, 'site_total_clicks' => 0, 'warning' => $affiliate_previous->get_error_message() );
				}
			}
			$quality = self::quality_summary( $gsc_current, $gsc_previous, $query_rows, $query_rows_previous, $ga_current, $ga_previous, $affiliate_current, $affiliate_previous );
			$quality['gsc_query_daily_complete'] = ! empty( $gsc_detail['complete'] );
			$quality['gsc_query_daily_completed_days'] = (int) ( $gsc_detail['completed_days'] ?? 0 );
			$quality['gsc_query_daily_expected_days'] = (int) ( $gsc_detail['expected_days'] ?? 0 );
			$quality['gsc_query_daily_saturated_days'] = (int) ( $gsc_detail['saturated_days'] ?? 0 );
			$quality['gsc_query_daily_warning_days'] = (int) ( $gsc_detail['warning_days'] ?? 0 );
			$quality['gsc_query_source'] = (string) ( $query_rows['source'] ?? 'range-fallback' );
			$external_revenue = Revenue_Import::snapshot( $external_revenue_ranges );
			if ( is_wp_error( $external_revenue ) ) { return $external_revenue; }

			$records = Corpus::active_records( 'post' );
			if ( '' !== (string) $wpdb->last_error || ! is_array( $records ) ) { return new \WP_Error( 'marr_decision_corpus_rows_unreadable', 'サイト改善のおすすめに使う公開記事情報を読み取れません。' ); }
			if ( empty( $records ) ) { return new \WP_Error( 'marr_no_corpus', '公開中の記事情報がありません。先に「サイト全体の記事情報を更新」を実行してください。' ); }
			$audits  = Internal_Audit::all();
			if ( is_wp_error( $audits ) ) { return $audits; }
			$query_signals = self::query_signals( isset( $query_rows['rows'] ) ? $query_rows['rows'] : array() );
			$prepared = array();
			foreach ( $records as $record ) {
				$post_id = (int) $record['post_id'];
				$key     = self::url_key( $record['canonical_url'] );
				$audit   = isset( $audits[ $post_id ] ) ? $audits[ $post_id ] : array( 'score' => 0, 'findings' => array(), 'affiliate_outbound' => 0 );
				$external = isset( $external_revenue['posts'][ $post_id ] ) ? $external_revenue['posts'][ $post_id ] : array(
					'current' => array( 'confirmed_amount' => 0.0, 'pending_amount' => 0.0, 'confirmed_rows' => 0, 'pending_rows' => 0, 'conversions' => 0 ),
					'previous' => array( 'confirmed_amount' => 0.0, 'pending_amount' => 0.0, 'confirmed_rows' => 0, 'pending_rows' => 0, 'conversions' => 0 ),
					'sources' => array(),
				);
				$metrics = array(
					'gsc' => array(
						'available' => ! $local_only,
						'current'  => $local_only ? array_fill_keys( array_keys( self::empty_gsc() ), null ) : ( isset( $gsc_current[ $key ] ) ? $gsc_current[ $key ] : self::empty_gsc() ),
						'previous' => $local_only ? array_fill_keys( array_keys( self::empty_gsc() ), null ) : ( isset( $gsc_previous[ $key ] ) ? $gsc_previous[ $key ] : self::empty_gsc() ),
						'queries'  => isset( $query_signals[ $key ] ) ? $query_signals[ $key ] : array( 'shared_query_count' => 0, 'top_queries' => array() ),
					),
					'ga4' => array(
						'available' => ! $local_only,
						'current'  => $local_only ? array_fill_keys( array_keys( self::empty_ga4() ), null ) : ( isset( $ga_current['pages'][ $key ] ) ? $ga_current['pages'][ $key ] : self::empty_ga4() ),
						'previous' => $local_only ? array_fill_keys( array_keys( self::empty_ga4() ), null ) : ( isset( $ga_previous['pages'][ $key ] ) ? $ga_previous['pages'][ $key ] : self::empty_ga4() ),
					),
					'revenue' => array(),
					'quality' => $quality,
				);
				$ga_now = $metrics['ga4']['current'];
				$affiliate_clicks = isset( $affiliate_current['pages'][ $key ] ) ? (float) $affiliate_current['pages'][ $key ] : 0.0;
				$affiliate_prev_clicks = isset( $affiliate_previous['pages'][ $key ] ) ? (float) $affiliate_previous['pages'][ $key ] : 0.0;
				$affiliate_current_tracking_observed = (float) ( $affiliate_current['site_total_clicks'] ?? 0 ) > 0;
				$affiliate_previous_tracking_observed = (float) ( $affiliate_previous['site_total_clicks'] ?? 0 ) > 0;
				$affiliate_tracking_observed = $affiliate_current_tracking_observed || $affiliate_previous_tracking_observed;
				$metrics['revenue'] = array(
					'observed' => ! empty( $ga_current['revenue_supported'] ) && (float) ( $ga_now['total_revenue'] ?? 0 ) > 0,
					'amount'   => (float) ( $ga_now['total_revenue'] ?? 0 ),
					'session_key_event_rate' => (float) ( $ga_now['session_key_event_rate'] ?? 0 ),
					'monetization_intent' => (int) ( $audit['affiliate_outbound'] ?? 0 ) > 0,
					'affiliate_outbound'  => (int) ( $audit['affiliate_outbound'] ?? 0 ),
					'affiliate_clicks' => $affiliate_clicks,
					'affiliate_prev_clicks' => $affiliate_prev_clicks,
					'affiliate_click_rate' => (float) ( $ga_now['sessions'] ?? 0 ) > 0 ? $affiliate_clicks / (float) $ga_now['sessions'] : 0.0,
					'affiliate_tracking_supported' => ! empty( $affiliate_current['supported'] ) && ! empty( $affiliate_previous['supported'] ),
					'affiliate_tracking_observed' => $affiliate_tracking_observed,
					'affiliate_current_tracking_observed' => $affiliate_current_tracking_observed,
					'affiliate_previous_tracking_observed' => $affiliate_previous_tracking_observed,
					'external_confirmed_amount' => (float) ( $external['current']['confirmed_amount'] ?? 0 ),
					'external_previous_confirmed_amount' => (float) ( $external['previous']['confirmed_amount'] ?? 0 ),
					'external_pending_amount' => (float) ( $external['current']['pending_amount'] ?? 0 ),
					'external_confirmed_conversions' => (int) ( $external['current']['conversions'] ?? 0 ),
					'external_sources' => isset( $external['sources'] ) && is_array( $external['sources'] ) ? $external['sources'] : array(),
					'external_currency' => Revenue_Import::CURRENCY,
					'external_history_observed' => (float) ( $external['current']['confirmed_amount'] ?? 0 ) > 0 || (float) ( $external['previous']['confirmed_amount'] ?? 0 ) > 0,
				);
				$metrics['revenue'] = apply_filters( 'marr_revenue_metrics', $metrics['revenue'], $post_id, $record, $metrics, $range_context );
				$prepared[ $post_id ] = array(
					'record'  => $record,
					'metrics' => $metrics,
					'audit'   => $audit,
				);
			}

			$baselines = self::baselines( $prepared );

			$date_key   = wp_date( 'Y-m-d', null, Settings::site_timezone() );
			$started_at = DB::now_mysql();
			$expected   = count( $prepared );
			// From this point onward the decisions table may change. Mark the
			// snapshot incomplete first so a PHP crash can never inherit a prior
			// successful freshness flag while only part of today's rows changed.
			$start_status = array(
				'complete'            => false,
				'in_progress'         => true,
				'date_key'            => $date_key,
				'created_at'          => '',
				'started_at'          => $started_at,
				'post_count'          => 0,
				'expected_post_count' => $expected,
			);
			if ( ! self::write_snapshot_status( $start_status, $lock_owner ) ) {
				return new \WP_Error( 'marr_decision_status_marker_failed', '意思決定の更新開始状態を保存できないため、判断テーブルへ触る前に停止します。' );
			}

			$rows_to_save = array();
			$quality_json = wp_json_encode( $quality, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( ! is_string( $quality_json ) ) {
				return new \WP_Error( 'marr_decision_json_encode', '意思決定の品質スナップショットを安全にJSON化できないため、判断テーブルを更新しません。' );
			}
			foreach ( $prepared as $post_id => $item ) {
				$decision = self::evaluate( $item['record'], $item['metrics'], $item['audit'], $baselines );
				$metrics_json = wp_json_encode( $item['metrics'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				$audit_json = wp_json_encode( $item['audit'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				$reasons_json = wp_json_encode( $decision['reasons'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				if ( ! is_string( $metrics_json ) || ! is_string( $audit_json ) || ! is_string( $reasons_json ) ) {
					return new \WP_Error( 'marr_decision_json_encode', '意思決定の根拠を安全にJSON化できないため、不完全な判断スナップショットを保存しません。' );
				}
				$rows_to_save[] = array(
					'data' => array(
						'date_key'       => $date_key,
						'post_id'        => (int) $post_id,
						'action'         => $decision['action'],
						'priority_score' => $decision['priority_score'],
						'search_score'   => $decision['search_score'],
						'ux_score'       => $decision['ux_score'],
						'revenue_score'  => $decision['revenue_score'],
						'internal_score' => $decision['internal_score'],
						'confidence'     => $decision['confidence'],
						'quality_json'   => $quality_json,
						'metrics_json'   => $metrics_json,
						'audit_json'     => $audit_json,
						'reasons_json'   => $reasons_json,
						'created_at'     => DB::now_mysql(),
					),
					'formats' => array( '%s', '%d', '%s', '%f', '%f', '%f', '%f', '%f', '%f', '%s', '%s', '%s', '%s', '%s' ),
				);
			}
			$snapshot_intent = self::snapshot_uncertain();
			$saved_result = self::persist_snapshot_rows( $date_key, $rows_to_save, $lock_owner );
			if ( is_wp_error( $saved_result ) ) {
				$saved_data = $saved_result->get_error_data();
				if ( is_array( $saved_data ) && ( ! empty( $saved_data['state_uncertain'] ) || ! empty( $saved_data['do_not_retry'] ) ) ) { return $saved_result; }
				$failure_status = array(
					'complete'            => false,
					'in_progress'         => false,
					'date_key'            => $date_key,
					'created_at'          => '',
					'started_at'          => $started_at,
					'post_count'          => 0,
					'expected_post_count' => $expected,
					'error'               => $saved_result->get_error_message(),
				);
				if ( ! self::write_snapshot_status( $failure_status, $lock_owner ) ) { return $snapshot_intent; }
				DB::event( 0, 'warning', 'decision_snapshot_save_failed', $saved_result->get_error_message(), $failure_status );
				return $saved_result;
			}
			$saved = (int) $saved_result;

			// A verified intent survives a lost result or final-status acknowledgement.
			// It is a prepared hold, not evidence that replacement was attempted.
			$opportunity_intent = new \WP_Error( 'marr_opportunity_save_uncertain', '検索需要候補の保存結果を確認できません。同じ更新を繰り返さず、現在の候補と技術情報を確認してください。', array( 'state_uncertain' => false, 'do_not_retry' => true, 'opportunity_intent_pending' => true ) );
			$intent_status = $start_status;
			$intent_status['post_count'] = $saved;
			$intent_status['opportunity_complete'] = false;
			$intent_status['opportunity_error_code'] = $opportunity_intent->get_error_code();
			$intent_status['opportunity_warning'] = $opportunity_intent->get_error_message();
			$intent_status['opportunity_intent_pending'] = true;
			$intent_status['opportunity_state_uncertain'] = false;
			$intent_status['opportunity_do_not_retry'] = true;
			if ( ! self::write_snapshot_status( $intent_status, $lock_owner ) ) { return $opportunity_intent; }

			$opportunity_status = Opportunity::refresh(
				isset( $query_rows['rows'] ) && is_array( $query_rows['rows'] ) ? $query_rows['rows'] : array(),
				isset( $query_rows_previous['rows'] ) && is_array( $query_rows_previous['rows'] ) ? $query_rows_previous['rows'] : array(),
				$quality,
				$date_key
			);
			if ( $local_only && ! is_wp_error( $opportunity_status ) ) {
				// Atomic replacement above removes stale same-day candidates, but no
				// search-demand assessment was performed without a connected source.
				$opportunity_status['complete'] = false;
			}
			$opportunity_warning = is_wp_error( $opportunity_status ) ? $opportunity_status->get_error_message() : '';
			$opportunity_failure = null;
			$opportunity_failure_state = array();
			if ( is_wp_error( $opportunity_status ) ) {
				$data = $opportunity_status->get_error_data();
				if ( is_array( $data ) && ( ! empty( $data['state_uncertain'] ) || ! empty( $data['do_not_retry'] ) ) ) {
					$opportunity_failure = $opportunity_status;
					$opportunity_failure_state = array(
						'opportunity_complete' => false,
						'opportunity_error_code' => $opportunity_status->get_error_code(),
						'opportunity_intent_pending' => false,
						'opportunity_state_uncertain' => ! empty( $data['state_uncertain'] ),
						'opportunity_do_not_retry' => ! empty( $data['do_not_retry'] ),
					);
				}
				DB::event( 0, 'warning', 'opportunity_refresh_failed', $opportunity_warning );
				$opportunity_status = array( 'complete' => false, 'query_count' => 0, 'saved_count' => 0, 'candidate_count' => 0, 'new_article_count' => 0, 'action_counts' => array() );
			}

			$final_input_fingerprint = self::internal_input_fingerprint();
			if ( $final_input_fingerprint === '' || ! hash_equals( $input_fingerprint, $final_input_fingerprint ) ) {
				$failure_status = array(
					'complete' => false,
					'in_progress' => false,
					'date_key' => $date_key,
					'created_at' => '',
					'started_at' => $started_at,
					'post_count' => 0,
					'expected_post_count' => $expected,
					'error' => 'internal_inputs_changed',
				);
				$failure_status += $opportunity_failure_state;
				if ( ! self::write_snapshot_status( $failure_status, $lock_owner ) ) {
					return null !== $opportunity_failure ? $opportunity_failure : $opportunity_intent;
				}
				return null !== $opportunity_failure ? $opportunity_failure : new \WP_Error( 'marr_decision_inputs_changed_during_refresh', 'サイト改善のおすすめを計算している途中で、サイトの記事情報・Google検索データ・収益入力・判断設定のいずれかが変わりました。古い結果は記事の自動選択に使わず、最新データでもう一度計算してください。' );
			}

			$status = array(
				'complete'              => $saved === $expected,
				'in_progress'           => false,
				'date_key'              => $date_key,
				'created_at'            => DB::now_mysql(),
				'started_at'            => $started_at,
				'post_count'            => $saved,
				'expected_post_count'   => $expected,
				'input_fingerprint'     => $final_input_fingerprint,
				'ranges'                => $range_context,
				'gsc_query_rows'        => count( isset( $query_rows['rows'] ) ? $query_rows['rows'] : array() ),
				'gsc_query_previous_rows' => count( isset( $query_rows_previous['rows'] ) ? $query_rows_previous['rows'] : array() ),
				'gsc_query_truncated'   => ! empty( $query_rows['truncated'] ),
				'gsc_query_warning'     => isset( $query_rows['warning'] ) ? (string) $query_rows['warning'] : '',
				'gsc_query_previous_truncated' => ! empty( $query_rows_previous['truncated'] ),
				'gsc_query_previous_warning' => isset( $query_rows_previous['warning'] ) ? (string) $query_rows_previous['warning'] : '',
				'gsc_query_source'      => (string) ( $query_rows['source'] ?? 'range-fallback' ),
				'gsc_detail_complete'   => ! empty( $gsc_detail['complete'] ),
				'gsc_detail_completed_days' => (int) ( $gsc_detail['completed_days'] ?? 0 ),
				'gsc_detail_expected_days' => (int) ( $gsc_detail['expected_days'] ?? 0 ),
				'gsc_detail_saturated_days' => (int) ( $gsc_detail['saturated_days'] ?? 0 ),
				'opportunity_complete'  => ! empty( $opportunity_status['complete'] ),
				'opportunity_analyzed_count' => (int) ( $opportunity_status['saved_count'] ?? 0 ),
				'opportunity_count'     => (int) ( $opportunity_status['candidate_count'] ?? 0 ),
				'new_article_candidate_count' => (int) ( $opportunity_status['new_article_count'] ?? 0 ),
				'opportunity_action_counts' => isset( $opportunity_status['action_counts'] ) && is_array( $opportunity_status['action_counts'] ) ? $opportunity_status['action_counts'] : array(),
				'opportunity_warning'   => $opportunity_warning,
				'analysis_mode' => $local_only ? 'local' : 'google',
				'opportunity_source_state' => $local_only ? 'not_connected' : 'connected',
				'ga4_revenue_supported' => ! empty( $ga_current['revenue_supported'] ),
				'ga4_affiliate_clicks_supported' => ! empty( $affiliate_current['supported'] ) && ! empty( $affiliate_previous['supported'] ),
				'ga4_affiliate_clicks_observed' => (float) ( $affiliate_current['site_total_clicks'] ?? 0 ) > 0 || (float) ( $affiliate_previous['site_total_clicks'] ?? 0 ) > 0,
				'external_revenue_available' => ! empty( $external_revenue['available'] ),
				'external_revenue_last_imported_at' => (string) ( $external_revenue['last_imported_at'] ?? '' ),
				'external_revenue_posts_in_window' => count( isset( $external_revenue['posts'] ) && is_array( $external_revenue['posts'] ) ? $external_revenue['posts'] : array() ),
				'quality'               => $quality,
			);
			$status += $opportunity_failure_state;
			if ( ! self::write_snapshot_status( $status, $lock_owner ) ) {
				$failure = null !== $opportunity_failure ? $opportunity_failure : $opportunity_intent;
				DB::event( 0, 'warning', 'decision_status_finalize_failed', $failure->get_error_message(), $status );
				return $failure;
			}
			// Keep the completed main snapshot, but never report an uncertain
			// opportunity replacement as success or discard its no-retry contract.
			if ( null !== $opportunity_failure ) { return $opportunity_failure; }
			DB::event( 0, $status['complete'] ? 'info' : 'warning', 'decision_refresh', sprintf( '意思決定データ更新: %d/%d件', $saved, $expected ), $status );
			return $status;
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			if ( isset( $opportunity_intent ) ) {
				return isset( $opportunity_failure ) ? $opportunity_failure : $opportunity_intent;
			}
			if ( isset( $snapshot_intent ) ) { return $snapshot_intent; }
			throw $error;
		} finally {
			try { self::release_lock( $lock_owner ); }
			catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
				if ( isset( $opportunity_intent ) ) {
					return isset( $opportunity_failure ) ? $opportunity_failure : $opportunity_intent;
				}
				if ( isset( $opportunity_admission_failure ) ) { return $opportunity_admission_failure; }
				if ( isset( $snapshot_intent ) ) { return $snapshot_intent; }
				throw $error;
			}
		}
	}


	/**
	 * Replace one day's integrated decisions as a single database snapshot.
	 * Kept separate so rollback behavior can be regression-tested without APIs.
	 */
	private static function persist_snapshot_rows( $date_key, array $rows, $lock_owner = '' ) {
		global $wpdb;
		if ( ! self::owned_snapshot_session_idle() ) {
			return new \WP_Error( 'marr_decision_transaction_context', '意思決定スナップショットの専用DB接続の待機状態を確認できないため、保存を開始しません。' );
		}
		$engine_status = DB::transaction_engine_status( array( 'decisions' ) );
		if ( empty( $engine_status['ok'] ) ) {
			return new \WP_Error( 'marr_decision_transaction_engine', '意思決定テーブルがInnoDBではないため、安全な一括更新を開始しません。' );
		}
		// Keep this existing status option as a durable no-replay journal. A lost
		// START/COMMIT/ROLLBACK acknowledgement must not become a fresh replacement.
		$intent = DB::read_option_fresh( 'marr_decision_status', array() );
		if ( ! is_array( $intent ) || self::snapshot_pending( $intent ) ) { return self::snapshot_uncertain(); }
		$intent['complete'] = false;
		$intent['in_progress'] = true;
		$intent['decision_snapshot_intent_pending'] = (string) $lock_owner;
		if ( ! self::write_snapshot_status( $intent, $lock_owner ) ) { return self::snapshot_uncertain(); }
		$db = new \MARR\Rebuild\Database\Connection( $wpdb );
		$transaction_started = false;
		$uncertain = false;
		try {
			$uncertain = true;
			if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() || false === $db->query( 'START TRANSACTION' ) ) {
				throw new \RuntimeException( '意思決定スナップショットのトランザクションを開始できません。' );
			}
			$transaction_started = true;
			if ( false === $db->query( 'SAVEPOINT marr_decision_tx' ) ) { throw new \RuntimeException( '意思決定スナップショットのトランザクション状態を固定できません。' ); }
			$uncertain = false;
			$deleted = $db->query( $db->prepare( 'DELETE FROM %i WHERE date_key = %s', DB::table( 'decisions' ), (string) $date_key ) );
			if ( false === $deleted ) {
				throw new \RuntimeException( '当日分の古い意思決定スナップショットを置換できません。' );
			}
			foreach ( $rows as $row ) {
				$data    = isset( $row['data'] ) && is_array( $row['data'] ) ? $row['data'] : array();
				$formats = isset( $row['formats'] ) && is_array( $row['formats'] ) ? $row['formats'] : array();
				if ( empty( $data ) || false === $db->insert( DB::table( 'decisions' ), $data, $formats ) ) {
					throw new \RuntimeException( '意思決定行を保存できません。' );
				}
			}
			if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() || false === $db->query( 'RELEASE SAVEPOINT marr_decision_tx' ) ) { $uncertain = true; throw new \RuntimeException( '意思決定スナップショットのトランザクション状態を確認できません。' ); }
			$uncertain = true;
			if ( false === $db->query( 'COMMIT' ) ) {
				throw new \RuntimeException( '意思決定スナップショットを確定できません。' );
			}
			$transaction_started = false;
			$stored = $db->get_results( $db->prepare( 'SELECT * FROM %i WHERE date_key = %s ORDER BY post_id ASC', DB::table( 'decisions' ), (string) $date_key ), ARRAY_A );
			$expected = array_column( $rows, 'data' );
			usort( $expected, static function ( $left, $right ) { return (int) $left['post_id'] <=> (int) $right['post_id']; } );
			if ( count( $stored ) !== count( $expected ) ) { throw new \RuntimeException( '意思決定スナップショットの保存件数を確認できません。' ); }
			foreach ( $expected as $index => $data ) {
				foreach ( $data as $key => $value ) {
					$actual = $stored[ $index ][ $key ] ?? null;
					$scale = 'confidence' === $key ? 3 : ( in_array( $key, array( 'priority_score', 'search_score', 'ux_score', 'revenue_score', 'internal_score' ), true ) ? 2 : null );
					if ( null !== $scale ) {
						if ( ! is_numeric( $actual ) || number_format( (float) $value, $scale, '.', '' ) !== number_format( (float) $actual, $scale, '.', '' ) ) { throw new \RuntimeException( '意思決定スナップショットの保存内容を確認できません。' ); }
					} elseif ( null === $actual || (string) $value !== (string) $actual ) { throw new \RuntimeException( '意思決定スナップショットの保存内容を確認できません。' ); }
				}
			}
			return count( $rows );
		} catch ( \Throwable $e ) {
			if ( $transaction_started && ! $uncertain ) {
				try {
					if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() || false === $db->query( 'ROLLBACK TO SAVEPOINT marr_decision_tx' ) || false === $db->query( 'ROLLBACK' ) ) { $uncertain = true; }
				} catch ( \Throwable $rollback_error ) { $uncertain = true; }
			}
			if ( $uncertain ) { return self::snapshot_uncertain(); }
			return new \WP_Error( 'marr_decision_save_failed', $e->getMessage() );
		}
	}

	private static function owned_snapshot_session_idle() {
		global $wpdb;
		if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) { return false; }
		$db = new \MARR\Rebuild\Database\Connection( $wpdb );
		$idle = $db->get_row( 'SELECT @@SESSION.autocommit AS autocommit', ARRAY_A );
		return is_array( $idle ) && '1' === (string) ( $idle['autocommit'] ?? '' ) && false !== $db->query( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' );
	}

	private static function snapshot_pending( array $status ) {
		return ! empty( $status['decision_snapshot_intent_pending'] );
	}

	private static function snapshot_admission_status() {
		try { $status = DB::read_option_fresh( 'marr_decision_status', array() ); }
		catch ( \MARR\Rebuild\Database\DatabaseException $error ) { $status = null; }
		return is_array( $status ) ? $status : array( 'complete' => false, 'in_progress' => true, 'decision_snapshot_intent_pending' => true, 'read_error' => true );
	}

	private static function snapshot_uncertain() {
		return new \WP_Error( 'marr_decision_save_uncertain', '意思決定スナップショットの保存結果を確認できません。同じ更新を繰り返さず、現在の状態を技術情報で確認してください。', array( 'state_uncertain' => true, 'do_not_retry' => true, 'decision_snapshot_intent_pending' => true ) );
	}

	/** Atomic transition of this existing journal, fenced by the existing lease. */
	private static function write_snapshot_status( array $value, $owner ) {
		global $wpdb;
		$lease = DB::named_lock_token( 'marr_decision_lock', $owner );
		if ( ! is_array( $lease ) || (int) ( $lease['expires_at'] ?? 0 ) < time() ) { return false; }
		$db = new \MARR\Rebuild\Database\Connection( $wpdb );
		$before = $db->get_row( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, 'marr_decision_status' ), ARRAY_A );
		$current = is_array( $before ) ? maybe_unserialize( $before['option_value'] ) : array();
		if ( ! is_array( $current ) || ( self::snapshot_pending( $current ) && (string) $current['decision_snapshot_intent_pending'] !== (string) $owner ) ) { return false; }
		$after_raw = maybe_serialize( $value );
		$lease_raw = maybe_serialize( $lease );
		if ( null === $before ) {
			$changed = $db->query( $db->prepare(
				'INSERT IGNORE INTO %i (option_name,option_value,autoload) SELECT %s,%s,%s FROM %i AS lease WHERE lease.option_name=%s AND BINARY lease.option_value=BINARY %s AND UNIX_TIMESTAMP()<=%d',
				$wpdb->options, 'marr_decision_status', $after_raw, 'off', $wpdb->options, 'marr_decision_lock', $lease_raw, (int) $lease['expires_at']
			) );
		} else {
			$changed = $db->query( $db->prepare(
				'UPDATE %i AS state INNER JOIN %i AS lease ON lease.option_name=%s SET state.option_value=%s,state.autoload=%s WHERE state.option_name=%s AND BINARY state.option_value=BINARY %s AND BINARY lease.option_value=BINARY %s AND UNIX_TIMESTAMP()<=%d',
				$wpdb->options, $wpdb->options, 'marr_decision_lock', $after_raw, 'off', 'marr_decision_status', (string) $before['option_value'], $lease_raw, (int) $lease['expires_at']
			) );
		}
		wp_cache_delete( 'marr_decision_status', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( 1 !== $changed && ! ( 0 === $changed && is_array( $before ) && (string) $before['option_value'] === $after_raw ) ) { return false; }
		$stored = $db->get_row( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, 'marr_decision_status' ), ARRAY_A );
		return is_array( $stored ) && hash_equals( hash( 'sha256', $after_raw ), hash( 'sha256', (string) $stored['option_value'] ) );
	}

	public static function evaluate( array $record, array $metrics, array $audit, array $baselines ) {
		$reasons = array();
		$gsc = isset( $metrics['gsc'] ) && is_array( $metrics['gsc'] ) ? $metrics['gsc'] : array();
		$ga4 = isset( $metrics['ga4'] ) && is_array( $metrics['ga4'] ) ? $metrics['ga4'] : array();
		$quality = isset( $metrics['quality'] ) && is_array( $metrics['quality'] ) ? $metrics['quality'] : array();

		$impressions      = (float) ( $gsc['current']['impressions'] ?? 0 );
		$clicks           = (float) ( $gsc['current']['clicks'] ?? 0 );
		$ctr              = (float) ( $gsc['current']['ctr'] ?? 0 );
		$position         = (float) ( $gsc['current']['position'] ?? 0 );
		$prev_clicks      = (float) ( $gsc['previous']['clicks'] ?? 0 );
		$prev_impressions = (float) ( $gsc['previous']['impressions'] ?? 0 );
		$prev_ctr         = (float) ( $gsc['previous']['ctr'] ?? 0 );
		$prev_position    = (float) ( $gsc['previous']['position'] ?? 0 );
		$shared_queries   = (int) ( $gsc['queries']['shared_query_count'] ?? 0 );

		$search_score = 0.0;
		$search_problem_score = 0.0;
		$search_opportunity_bonus = 0.0;
		if ( $impressions >= 50 && $position >= 4 && $position <= 20 ) {
			// Being close to page-one/top positions is an opportunity, not by
			// itself evidence that a healthy article should be fully rewritten.
			$search_opportunity_bonus = min( 45, 15 + log( max( 1, $impressions ), 10 ) * 10 );
		}
		if ( $prev_clicks >= 10
			&& $prev_impressions > 0
			&& $impressions >= $prev_impressions * 0.75
			&& $clicks < $prev_clicks * 0.75 ) {
			$search_problem_score += 25;
			$reasons[] = '表示機会は大きく減っていない一方、前期間よりGSCクリックが25%以上減少しています。';
		}
		if ( $prev_impressions >= 50
			&& $impressions >= $prev_impressions * 0.75
			&& $impressions <= $prev_impressions * 1.5
			&& $prev_clicks >= 5
			&& $clicks < $prev_clicks * 0.9
			&& $prev_ctr > 0
			&& $ctr < $prev_ctr * 0.75 ) {
			$search_problem_score += 20;
			$reasons[] = '表示規模が概ね同程度の範囲でクリック減を伴い、CTRが前期間より大きく低下しています。';
		}
		if ( $prev_position > 0
			&& $position > 0
			&& $prev_impressions >= 50
			&& $impressions >= $prev_impressions * 0.75
			&& $impressions <= $prev_impressions * 1.5
			&& $prev_clicks >= 5
			&& $clicks < $prev_clicks * 0.9
			&& $position - $prev_position >= 2 ) {
			$search_problem_score += 15;
			$reasons[] = '表示機会が概ね同程度の範囲で、クリック減を伴ってGSC平均掲載順位が前期間より2位以上悪化しています。';
		}
		if ( $search_problem_score > 0 && $search_opportunity_bonus > 0 ) {
			$search_score += $search_opportunity_bonus;
			$reasons[] = 'GSCで十分な表示機会があり、平均掲載順位が4〜20位のため、悪化シグナルを改善できれば回復余地があります。';
		}
		$search_score += $search_problem_score;
		if ( $shared_queries >= 2 ) {
			$search_score += min( 15, $shared_queries * 3 );
			$reasons[] = '複数の検索クエリで他記事との競合シグナルがあります。';
		}
		$search_score = min( 100, $search_score );

		$sessions        = (float) ( $ga4['current']['sessions'] ?? 0 );
		$engagement      = (float) ( $ga4['current']['engagement_rate'] ?? 0 );
		$duration        = (float) ( $ga4['current']['average_session_duration'] ?? 0 );
		$scroll_rate     = (float) ( $ga4['current']['scroll_rate'] ?? 0 );
		$median_engage   = (float) ( $baselines['engagement_rate'] ?? 0 );
		$median_duration = (float) ( $baselines['average_session_duration'] ?? 0 );
		$ux_score = 0.0;
		if ( $sessions >= 10 && $median_engage > 0 && $engagement < $median_engage * 0.75 ) {
			$ux_score += 30;
			$reasons[] = 'GA4エンゲージメント率がサイト中央値を大きく下回っています。';
		}
		if ( $sessions >= 10 && $median_duration > 0 && $duration < $median_duration * 0.65 ) {
			$ux_score += 20;
			$reasons[] = 'GA4平均セッション時間がサイト中央値を大きく下回っています。';
		}
		if ( $sessions >= 20 && $scroll_rate > 0 && $scroll_rate < 0.12 ) {
			$ux_score += 15;
			$reasons[] = '90%スクロール到達ユーザー率が低く、本文途中で離脱している可能性があります。';
		}
		$ux_score = min( 100, $ux_score );

		$revenue          = (float) ( $metrics['revenue']['amount'] ?? 0 );
		$revenue_observed = ! empty( $metrics['revenue']['observed'] );
		$monetization_intent = ! empty( $metrics['revenue']['monetization_intent'] ) || $revenue_observed;
		$key_event_rate   = (float) ( $metrics['revenue']['session_key_event_rate'] ?? 0 );
		$median_sessions  = (float) ( $baselines['sessions'] ?? 0 );
		$median_rps       = (float) ( $baselines['revenue_per_session'] ?? 0 );
		$median_key_rate  = (float) ( $baselines['session_key_event_rate'] ?? 0 );
		$affiliate_click_rate = (float) ( $metrics['revenue']['affiliate_click_rate'] ?? 0 );
		$median_affiliate_click_rate = (float) ( $baselines['affiliate_click_rate'] ?? 0 );
		$affiliate_tracking_observed = ! empty( $metrics['revenue']['affiliate_tracking_observed'] );
		$affiliate_current_tracking_observed = array_key_exists( 'affiliate_current_tracking_observed', $metrics['revenue'] ) ? ! empty( $metrics['revenue']['affiliate_current_tracking_observed'] ) : $affiliate_tracking_observed;
		$affiliate_previous_tracking_observed = array_key_exists( 'affiliate_previous_tracking_observed', $metrics['revenue'] ) ? ! empty( $metrics['revenue']['affiliate_previous_tracking_observed'] ) : $affiliate_tracking_observed;
		$external_confirmed = (float) ( $metrics['revenue']['external_confirmed_amount'] ?? 0 );
		$external_previous_confirmed = (float) ( $metrics['revenue']['external_previous_confirmed_amount'] ?? 0 );
		$external_history_observed = ! empty( $metrics['revenue']['external_history_observed'] ) || $external_confirmed > 0 || $external_previous_confirmed > 0;
		$previous_sessions = (float) ( $ga4['previous']['sessions'] ?? 0 );
		$previous_affiliate_clicks = (float) ( $metrics['revenue']['affiliate_prev_clicks'] ?? 0 );
		$previous_affiliate_click_rate = $previous_sessions > 0 ? $previous_affiliate_clicks / $previous_sessions : 0.0;
		$rps              = $sessions > 0 ? $revenue / $sessions : 0;
		$revenue_score    = 0.0;
		if ( $monetization_intent && $revenue_observed && $sessions >= max( 10, $median_sessions ) && $median_rps > 0 && $rps < $median_rps * 0.5 ) {
			$revenue_score += 45;
			$reasons[] = '十分な流入がある一方、1セッション当たり収益がサイト中央値の半分未満です。';
		}
		if ( $monetization_intent && $sessions >= max( 10, $median_sessions ) && $median_key_rate > 0 && $key_event_rate < $median_key_rate * 0.5 ) {
			$revenue_score += 35;
			$reasons[] = '十分な流入がある一方、GA4のセッションキーイベント率がサイト中央値の半分未満です。';
		}
		if ( $monetization_intent && $affiliate_current_tracking_observed && $sessions >= max( 10, $median_sessions ) && $median_affiliate_click_rate > 0 && $affiliate_click_rate < $median_affiliate_click_rate * 0.5 ) {
			$revenue_score += 45;
			$reasons[] = '十分な流入がある一方、アフィリエイト外部リンクの送客率がサイト中央値の半分未満です。';
		}
		if ( $monetization_intent && $affiliate_current_tracking_observed && $affiliate_previous_tracking_observed && $sessions >= 10 && $previous_sessions >= 10 && $previous_affiliate_click_rate > 0 && $affiliate_click_rate < $previous_affiliate_click_rate * 0.5 ) {
			$revenue_score += 45;
			$reasons[] = 'アフィリエイト外部リンクの送客率が前期間の半分未満へ低下しています。';
		}
		$revenue_score = min( 100, $revenue_score );

		// `improve_internal_links` must represent a link-graph problem, not a generic
		// on-page audit problem. Thin content, missing metadata, heading issues and
		// freshness remain in audit_json/reasons but no longer inflate this action.
		$inbound_sources = array_key_exists( 'internal_inbound_sources', $audit ) ? (int) $audit['internal_inbound_sources'] : (int) ( $audit['internal_inbound'] ?? 0 );
		$internal_score = 0.0;
		if ( 0 === $inbound_sources ) {
			$internal_score = 60.0;
			$reasons[] = 'サイト内のリンク状況を見ると、他の公開記事・固定ページからこのページへリンクしているものが0件です。';
		} elseif ( 1 === $inbound_sources ) {
			$internal_score = 35.0;
			$reasons[] = 'サイト内のリンク状況を見ると、他の公開記事・固定ページからこのページへリンクしているものが1件だけです。';
		}
		foreach ( isset( $audit['findings'] ) && is_array( $audit['findings'] ) ? $audit['findings'] : array() as $finding ) {
			$reasons[] = (string) $finding;
		}

		$action      = 'hold';
		$top_overlap = isset( $audit['top_overlap'] ) && is_array( $audit['top_overlap'] ) ? $audit['top_overlap'] : array();
		$stale_risk  = ! empty( $audit['risk_hits'] ) && (int) ( $audit['age_days'] ?? 0 ) >= 180;
		if ( ! empty( $top_overlap['score'] ) && (float) $top_overlap['score'] >= 0.30 && $shared_queries >= 2 ) {
			$action = 'consolidate';
		} elseif ( $stale_risk ) {
			// High-stakes freshness issues require human review; never auto-rewrite them.
			$action = 'review_freshness';
			$reasons[] = '法律・健康・料金など時間依存性の高い情報が古いため、全文リライトを始める前に人間による情報鮮度確認を優先します。';
		} else {
			$candidates = array();
			if ( $search_score >= 35 ) {
				$candidates['rewrite'] = $search_score;
			}
			if ( $ux_score >= 45 && $sessions >= 10 ) {
				$candidates['improve_ux'] = $ux_score;
			}
			if ( $revenue_score >= 45 ) {
				$candidates['improve_revenue'] = $revenue_score;
			}
			if ( $internal_score >= 30 ) {
				$candidates['improve_internal_links'] = $internal_score;
			}
			if ( ! empty( $candidates ) ) {
				arsort( $candidates, SORT_NUMERIC );
				$action = (string) array_key_first( $candidates );
			}
		}

		$high_value = $external_history_observed;
		if ( $monetization_intent && $sessions >= 10 ) {
			$high_value = $high_value
				|| ( $revenue_observed && $median_rps > 0 && $rps >= $median_rps * 1.5 )
				|| ( $median_key_rate > 0 && $key_event_rate >= $median_key_rate * 1.5 )
				|| ( $affiliate_current_tracking_observed && $median_affiliate_click_rate > 0 && $affiliate_click_rate >= $median_affiliate_click_rate * 1.5 );
		}
		if ( $action === 'rewrite' && $high_value ) {
			$action = 'review_high_value';
			if ( $external_history_observed ) {
				$reasons[] = sprintf( 'ASP正規化CSVで確定報酬履歴（現在¥%s / 前期間¥%s）を確認したため、全文リライトを始める前に人間確認へ回します。', number_format( $external_confirmed, 0 ), number_format( $external_previous_confirmed, 0 ) );
			} else {
				$reasons[] = '収益またはキーイベント効率が高いため、全文リライトを始める前に人間確認を優先します。';
			}
		}

		$confidence_data = self::confidence_from_quality( $quality, $impressions, $prev_impressions, $sessions, (float) ( $ga4['previous']['sessions'] ?? 0 ), $audit, $metrics['revenue'] ?? array() );
		$reasons = array_merge( $reasons, $confidence_data['reasons'] );

		$priority = min( 100, round( max( $search_score, $ux_score, $revenue_score, $internal_score ) * 0.65 + ( $search_score + $ux_score + $revenue_score + $internal_score ) / 4 * 0.35, 2 ) );
		$priority_floors = array(
			'consolidate'            => 55,
			'rewrite'                => 50,
			'review_high_value'      => 50,
			'review_freshness'       => 55,
			'improve_ux'             => 50,
			'improve_revenue'        => 50,
			'improve_internal_links' => 40,
		);
		if ( $action === 'hold' ) {
			$priority = min( 39, $priority );
		} elseif ( isset( $priority_floors[ $action ] ) ) {
			$priority = max( $priority_floors[ $action ], $priority );
		}
		if ( empty( $reasons ) ) {
			$reasons[] = '現時点では大きな改善シグナルを確認できません。';
		}

		return array(
			'action'         => $action,
			'priority_score' => $priority,
			'search_score'   => round( $search_score, 2 ),
			'ux_score'       => round( $ux_score, 2 ),
			'revenue_score'  => round( $revenue_score, 2 ),
			'internal_score' => round( $internal_score, 2 ),
			'confidence'     => round( $confidence_data['confidence'], 3 ),
			'reasons'        => array_values( array_unique( $reasons ) ),
		);
	}

	public static function action_label( $action ) {
		$labels = array(
			'rewrite'                => '全面リライト',
			'review_high_value'      => '高価値記事・人間確認',
			'review_freshness'       => '最新情報を確認',
			'consolidate'            => '記事統合を検討',
			'improve_ux'             => 'UX改善',
			'improve_revenue'        => '収益導線改善',
			'improve_internal_links' => '内部リンク改善',
			'hold'                   => '保留',
		);
		return isset( $labels[ $action ] ) ? $labels[ $action ] : (string) $action;
	}

	/**
	 * Search Console dates are calendar dates in Pacific Time by API contract.
	 */
	/**
	 * GA4 accepts relative dates and resolves them in the property's reporting
	 * timezone. This avoids silently assuming that the GA4 property matches the
	 * WordPress or server timezone.
	 */
	private static function ga4_date_ranges() {
		$days = max( 7, min( 90, (int) Settings::get( 'decision_lookback_days', 28 ) ) );
		$lag  = max( 2, min( 7, (int) Settings::get( 'decision_data_lag_days', 3 ) ) );
		$current_start = $lag + $days - 1;
		$previous_end = $lag + $days;
		$previous_start = $lag + ( 2 * $days ) - 1;
		return array(
			'timezone' => 'GA4 property reporting timezone',
			'current'  => array( 'start' => $current_start . 'daysAgo', 'end' => $lag . 'daysAgo' ),
			'previous' => array( 'start' => $previous_start . 'daysAgo', 'end' => $previous_end . 'daysAgo' ),
		);
	}

	private static function fetch_gsc_pages( $site_url, array $range ) {
		$data = Google::gsc_query(
			$site_url,
			array(
				'startDate'       => $range['start'],
				'endDate'         => $range['end'],
				'dimensions'      => array( 'page' ),
				'dimensionFilterGroups' => Settings::gsc_page_filter_groups(),
				'type'            => 'web',
				'aggregationType' => 'auto',
				'rowLimit'        => 25000,
				'dataState'       => 'final',
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$raw_rows = isset( $data['rows'] ) && is_array( $data['rows'] ) ? $data['rows'] : array();
		$out = array();
		foreach ( $raw_rows as $row ) {
			$url = isset( $row['keys'][0] ) ? (string) $row['keys'][0] : '';
			if ( $url === '' ) {
				continue;
			}
			$out[ self::url_key( $url ) ] = array(
				'clicks'      => (float) ( $row['clicks'] ?? 0 ),
				'impressions' => (float) ( $row['impressions'] ?? 0 ),
				'ctr'         => (float) ( $row['ctr'] ?? 0 ),
				'position'    => (float) ( $row['position'] ?? 0 ),
			);
		}
		$out['_marr_quality'] = array(
			'top_rows_only' => true,
			'row_count' => count( $raw_rows ),
			'row_limit_saturated' => count( $raw_rows ) >= 25000,
			'finalized_requested' => true,
		);
		return $out;
	}

	private static function fetch_gsc_queries( $site_url, array $range ) {
		$rows       = array();
		$start_row  = 0;
		$page_size  = 25000;
		$hard_limit = 100000;
		do {
			$data = Google::gsc_query(
				$site_url,
				array(
					'startDate'  => $range['start'],
					'endDate'    => $range['end'],
					'dimensions' => array( 'query', 'page' ),
					'dimensionFilterGroups' => Settings::gsc_page_filter_groups(),
					'type'       => 'web',
					'rowLimit'   => $page_size,
					'startRow'   => $start_row,
					'dataState'  => 'final',
				)
			);
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$batch = isset( $data['rows'] ) && is_array( $data['rows'] ) ? $data['rows'] : array();
			foreach ( $batch as $row ) {
				$query_value = isset( $row['keys'][0] ) ? (string) $row['keys'][0] : '';
				$page_value  = isset( $row['keys'][1] ) ? (string) $row['keys'][1] : '';
				if ( '' === trim( $query_value ) || '' === trim( $page_value ) ) {
					continue;
				}
				$rows[] = array(
					'query'       => $query_value,
					'page_key'    => self::url_key( $page_value ),
					'clicks'      => (float) ( $row['clicks'] ?? 0 ),
					'impressions' => (float) ( $row['impressions'] ?? 0 ),
					'position'    => (float) ( $row['position'] ?? 0 ),
				);
			}
			$start_row += count( $batch );
		} while ( count( $batch ) === $page_size && $start_row < $hard_limit );

		return array(
			'rows'      => $rows,
			'truncated' => count( $batch ) === $page_size && $start_row >= $hard_limit,
		);
	}

	private static function fetch_ga4_affiliate_clicks( $property_id, array $range ) {
		$filter = array(
			'andGroup' => array(
				'expressions' => array(
					array( 'filter' => array( 'fieldName' => 'eventName', 'stringFilter' => array( 'matchType' => 'EXACT', 'value' => 'click', 'caseSensitive' => false ) ) ),
					array( 'filter' => array( 'fieldName' => 'outbound', 'stringFilter' => array( 'matchType' => 'EXACT', 'value' => 'true', 'caseSensitive' => false ) ) ),
					self::ga4_host_filter(),
				),
			),
		);
		$data = self::ga4_run_report_all(
			$property_id,
			array(
				'dateRanges' => array( array( 'startDate' => $range['start'], 'endDate' => $range['end'] ) ),
				'dimensions' => array( array( 'name' => 'pagePath' ), array( 'name' => 'linkDomain' ) ),
				'metrics' => array( array( 'name' => 'eventCount' ) ),
				'dimensionFilter' => $filter,
				'keepEmptyRows' => false,
			)
		);
		if ( is_wp_error( $data ) ) { return $data; }
		$allowed = Internal_Audit::affiliate_hosts();
		$pages = array();
		$total = 0.0;
		foreach ( isset( $data['rows'] ) && is_array( $data['rows'] ) ? $data['rows'] : array() as $row ) {
			$path = isset( $row['dimensionValues'][0]['value'] ) ? (string) $row['dimensionValues'][0]['value'] : '';
			$domain = isset( $row['dimensionValues'][1]['value'] ) ? strtolower( trim( (string) $row['dimensionValues'][1]['value'] ) ) : '';
			$domain = preg_replace( '/^www\\./', '', $domain );
			if ( ! in_array( $domain, $allowed, true ) ) { continue; }
			$key = self::path_key( $path );
			if ( $key === '' ) { continue; }
			$count = isset( $row['metricValues'][0]['value'] ) && is_numeric( $row['metricValues'][0]['value'] ) ? max( 0.0, (float) $row['metricValues'][0]['value'] ) : 0.0;
			$pages[ $key ] = isset( $pages[ $key ] ) ? $pages[ $key ] + $count : $count;
			$total += $count;
		}
		return array( 'pages' => $pages, 'supported' => true, 'site_total_clicks' => $total, 'warning' => '', 'quality' => self::ga4_quality( $data ) );
	}

	private static function fetch_ga4( $property_id, array $range ) {
		$metrics = array( 'sessions', 'activeUsers', 'engagementRate', 'averageSessionDuration', 'keyEvents', 'sessionKeyEventRate', 'totalRevenue', 'screenPageViews', 'scrolledUsers' );
		$data = self::ga4_request( $property_id, $range, $metrics );
		$revenue_supported = true;
		if ( is_wp_error( $data ) && self::ga4_metric_fallback_allowed( $data ) ) {
			$metrics = array( 'sessions', 'activeUsers', 'engagementRate', 'averageSessionDuration', 'keyEvents', 'sessionKeyEventRate', 'screenPageViews', 'scrolledUsers' );
			$data = self::ga4_request( $property_id, $range, $metrics );
			$revenue_supported = false;
		}
		if ( is_wp_error( $data ) && self::ga4_metric_fallback_allowed( $data ) ) {
			$metrics = array( 'sessions', 'activeUsers', 'engagementRate', 'averageSessionDuration', 'keyEvents', 'sessionKeyEventRate' );
			$data = self::ga4_request( $property_id, $range, $metrics );
			$revenue_supported = false;
		}
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$headers = array();
		foreach ( isset( $data['metricHeaders'] ) && is_array( $data['metricHeaders'] ) ? $data['metricHeaders'] : array() as $index => $header ) {
			if ( isset( $header['name'] ) ) {
				$headers[ (string) $header['name'] ] = (int) $index;
			}
		}
		$pages = array();
		$site_total_revenue = 0.0;
		foreach ( isset( $data['rows'] ) && is_array( $data['rows'] ) ? $data['rows'] : array() as $row ) {
			$path = isset( $row['dimensionValues'][0]['value'] ) ? (string) $row['dimensionValues'][0]['value'] : '';
			$key  = self::path_key( $path );
			if ( $key === '' ) {
				continue;
			}
			$values = isset( $row['metricValues'] ) && is_array( $row['metricValues'] ) ? $row['metricValues'] : array();
			$get = static function ( $name ) use ( $headers, $values ) {
				if ( ! isset( $headers[ $name ], $values[ $headers[ $name ] ]['value'] ) ) {
					return 0.0;
				}
				return is_numeric( $values[ $headers[ $name ] ]['value'] ) ? (float) $values[ $headers[ $name ] ]['value'] : 0.0;
			};
			$views    = $get( 'screenPageViews' );
			$sessions = $get( 'sessions' );
			$active_users = $get( 'activeUsers' );
			$scrolled = $get( 'scrolledUsers' );
			$revenue  = $get( 'totalRevenue' );
			$site_total_revenue += $revenue;
			$pages[ $key ] = array(
				'sessions'                 => $sessions,
				'active_users'             => $active_users,
				'engagement_rate'          => $get( 'engagementRate' ),
				'average_session_duration' => $get( 'averageSessionDuration' ),
				'key_events'               => $get( 'keyEvents' ),
				'session_key_event_rate'   => $get( 'sessionKeyEventRate' ),
				'total_revenue'            => $revenue,
				'views'                    => $views,
				'scrolled_users'           => $scrolled,
				'scroll_rate'              => $active_users > 0 ? min( 1, $scrolled / $active_users ) : 0,
			);
		}
		return array( 'pages' => $pages, 'revenue_supported' => $revenue_supported && isset( $headers['totalRevenue'] ), 'site_total_revenue' => $site_total_revenue, 'quality' => self::ga4_quality( $data ) );
	}

	/**
	 * Metric-set fallback is only useful for a malformed/unsupported report
	 * request. Authentication, permission, quota, transport, server and local
	 * consistency failures must propagate immediately instead of being retried
	 * as if a metric were unsupported.
	 */
	private static function ga4_metric_fallback_allowed( $error ) {
		return is_wp_error( $error ) && 'marr_google_http_400' === (string) $error->get_error_code();
	}

	private static function ga4_host_filter() {
		return array(
			'filter' => array(
				'fieldName'    => 'hostName',
				'inListFilter' => array(
					'values'        => Settings::ga4_allowed_hosts(),
					'caseSensitive' => false,
				),
			),
		);
	}

	private static function verify_ga4_site_scope( $property_id, array $range ) {
		$allowed_hosts = Settings::ga4_allowed_hosts();
		if ( empty( $allowed_hosts ) ) {
			return new \WP_Error( 'marr_ga4_site_host_missing', '当サイトのホスト名を確定できないため、GA4プロパティを確認しません。' );
		}
		$data = Google::ga4_run_report(
			$property_id,
			array(
				'dateRanges' => array( array( 'startDate' => $range['start'], 'endDate' => $range['end'] ) ),
				'dimensions' => array( array( 'name' => 'hostName' ) ),
				'metrics'    => array( array( 'name' => 'sessions' ) ),
				'dimensionFilter' => self::ga4_host_filter(),
				'limit'      => '1000',
				'keepEmptyRows' => false,
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$rows = isset( $data['rows'] ) && is_array( $data['rows'] ) ? $data['rows'] : array();
		$observed = 0;
		foreach ( $rows as $row ) {
			$host = isset( $row['dimensionValues'][0]['value'] ) ? (string) $row['dimensionValues'][0]['value'] : '';
			if ( $host === '' || $host === '(not set)' ) {
				continue;
			}
			if ( ! Settings::host_matches_site( $host, true ) ) {
				return new \WP_Error( 'marr_ga4_host_filter_violation', 'GA4の当サイトホスト限定レポートに許可外ホストが混入したため、意思決定を更新しません。' );
			}
			++$observed;
		}
		if ( $observed > 0 ) {
			return array( 'verified' => true, 'observed_hosts' => $observed );
		}
		return new \WP_Error( 'marr_ga4_host_unverified', 'GA4プロパティで当サイトのホストを確認できません。GA4プロパティIDと計測対象ホストを確認してください。' );
	}

	private static function ga4_quality( array $data ) {
		$metadata = isset( $data['metadata'] ) && is_array( $data['metadata'] ) ? $data['metadata'] : array();
		$rows_count = isset( $data['rows'] ) && is_array( $data['rows'] ) ? count( $data['rows'] ) : 0;
		$row_count = isset( $data['rowCount'] ) ? (int) $data['rowCount'] : $rows_count;
		$restrictions = isset( $metadata['schemaRestrictionResponse']['activeMetricRestrictions'] ) && is_array( $metadata['schemaRestrictionResponse']['activeMetricRestrictions'] ) ? $metadata['schemaRestrictionResponse']['activeMetricRestrictions'] : array();
		$sampling = isset( $metadata['samplingMetadatas'] ) && is_array( $metadata['samplingMetadatas'] ) ? $metadata['samplingMetadatas'] : array();
		$min_sample_ratio = 1.0;
		foreach ( $sampling as $sample ) {
			$read = isset( $sample['samplesReadCount'] ) && is_numeric( $sample['samplesReadCount'] ) ? (float) $sample['samplesReadCount'] : 0.0;
			$space = isset( $sample['samplingSpaceSize'] ) && is_numeric( $sample['samplingSpaceSize'] ) ? (float) $sample['samplingSpaceSize'] : 0.0;
			if ( $space > 0 ) { $min_sample_ratio = min( $min_sample_ratio, max( 0.0, min( 1.0, $read / $space ) ) ); }
		}
		return array(
			'subject_to_thresholding' => ! empty( $metadata['subjectToThresholding'] ),
			'sampled' => ! empty( $sampling ),
			'min_sample_ratio' => empty( $sampling ) ? 1.0 : round( $min_sample_ratio, 6 ),
			'data_loss_from_other_row' => ! empty( $metadata['dataLossFromOtherRow'] ),
			'rows_truncated' => $row_count > $rows_count,
			'schema_restricted' => ! empty( $restrictions ),
			'empty_reason' => isset( $metadata['emptyReason'] ) ? sanitize_text_field( (string) $metadata['emptyReason'] ) : '',
			'currency' => isset( $metadata['currencyCode'] ) ? sanitize_text_field( (string) $metadata['currencyCode'] ) : '',
			'timezone' => isset( $metadata['timeZone'] ) ? sanitize_text_field( (string) $metadata['timeZone'] ) : '',
			'row_count' => $row_count,
			'returned_rows' => $rows_count,
		);
	}

	/**
	 * Read a complete GA4 report without silently scoring a partial 250k-row page.
	 *
	 * Google Analytics Data API caps a single runReport response at 250,000 rows.
	 * Use a deterministic dimension order and offset pagination.  If the report
	 * changes between pages, or exceeds the local safety ceiling, fail closed
	 * rather than combining an inconsistent snapshot.
	 *
	 * @param string $property_id GA4 property ID.
	 * @param array  $body        runReport request body without pagination.
	 * @param int    $hard_limit  Maximum rows to hold in memory for one report.
	 * @return array|\WP_Error
	 */
	private static function ga4_run_report_all( $property_id, array $body, $hard_limit = 1000000 ) {
		$page_size = 250000;
		$hard_limit = max( $page_size, min( 1000000, (int) $hard_limit ) );

		if ( empty( $body['orderBys'] ) && ! empty( $body['dimensions'] ) && is_array( $body['dimensions'] ) ) {
			$order_bys = array();
			foreach ( $body['dimensions'] as $dimension ) {
				$name = isset( $dimension['name'] ) ? trim( (string) $dimension['name'] ) : '';
				if ( $name !== '' ) {
					$order_bys[] = array(
						'dimension' => array(
							'dimensionName' => $name,
							'orderType'     => 'ALPHANUMERIC',
						),
						'desc' => false,
					);
				}
			}
			if ( ! empty( $order_bys ) ) {
				$body['orderBys'] = $order_bys;
			}
		}

		$all_rows = array();
		$first = null;
		$expected_row_count = null;
		$expected_dimensions = null;
		$expected_metrics = null;
		$expected_metadata = null;
		$offset = 0;

		do {
			$request = $body;
			$request['limit'] = (string) $page_size;
			$request['offset'] = (string) $offset;
			$data = Google::ga4_run_report( $property_id, $request );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			if ( ! is_array( $data ) ) {
				return new \WP_Error( 'marr_ga4_pagination_invalid_response', 'GA4レポートの応答形式を確認できないため、意思決定を更新しません。' );
			}

			$batch = isset( $data['rows'] ) && is_array( $data['rows'] ) ? $data['rows'] : array();
			$row_count = isset( $data['rowCount'] ) && is_numeric( $data['rowCount'] ) ? max( 0, (int) $data['rowCount'] ) : count( $batch );
			$dimensions = isset( $data['dimensionHeaders'] ) && is_array( $data['dimensionHeaders'] ) ? $data['dimensionHeaders'] : array();
			$metrics = isset( $data['metricHeaders'] ) && is_array( $data['metricHeaders'] ) ? $data['metricHeaders'] : array();
			$metadata = isset( $data['metadata'] ) && is_array( $data['metadata'] ) ? $data['metadata'] : array();

			if ( null === $first ) {
				$first = $data;
				$expected_row_count = $row_count;
				$expected_dimensions = $dimensions;
				$expected_metrics = $metrics;
				$expected_metadata = $metadata;
				if ( $expected_row_count > $hard_limit ) {
					return new \WP_Error( 'marr_ga4_report_too_large', 'GA4レポートが安全上限の100万行を超えるため、部分データでは意思決定を更新しません。' );
				}
			} elseif ( $row_count !== $expected_row_count || $dimensions !== $expected_dimensions || $metrics !== $expected_metrics || $metadata !== $expected_metadata ) {
				return new \WP_Error( 'marr_ga4_pagination_snapshot_changed', 'GA4レポートがページ取得中に変化したため、混在したスナップショットでは意思決定を更新しません。' );
			}

			if ( count( $all_rows ) + count( $batch ) > $expected_row_count ) {
				return new \WP_Error( 'marr_ga4_pagination_row_overflow', 'GA4レポートの行数整合性を確認できないため、意思決定を更新しません。' );
			}
			foreach ( $batch as $row ) {
				$all_rows[] = $row;
			}
			$offset = count( $all_rows );

			if ( $offset < $expected_row_count && count( $batch ) === 0 ) {
				return new \WP_Error( 'marr_ga4_pagination_empty_page', 'GA4レポートが途中で空ページを返したため、部分データでは意思決定を更新しません。' );
			}
			if ( $offset < $expected_row_count && count( $batch ) < $page_size ) {
				return new \WP_Error( 'marr_ga4_pagination_short_page', 'GA4レポートがrowCount到達前に短いページを返したため、部分データでは意思決定を更新しません。' );
			}
		} while ( $offset < $expected_row_count );

		$first['rows'] = $all_rows;
		$first['rowCount'] = (int) $expected_row_count;
		return $first;
	}

	private static function ga4_request( $property_id, array $range, array $metric_names ) {
		$metrics = array();
		foreach ( $metric_names as $metric ) {
			$metrics[] = array( 'name' => $metric );
		}
		return self::ga4_run_report_all(
			$property_id,
			array(
				'dateRanges' => array( array( 'startDate' => $range['start'], 'endDate' => $range['end'] ) ),
				'dimensions' => array( array( 'name' => 'landingPage' ) ),
				'metrics'    => $metrics,
				'dimensionFilter' => self::ga4_host_filter(),
				'keepEmptyRows' => false,
			)
		);
	}

	private static function query_signals( array $rows ) {
		$queries = array();
		foreach ( $rows as $row ) {
			if ( (float) $row['impressions'] < 5 ) {
				continue;
			}
			$query = (string) $row['query'];
			if ( ! isset( $queries[ $query ] ) ) {
				$queries[ $query ] = array();
			}
			$queries[ $query ][] = $row;
		}
		$out = array();
		foreach ( $queries as $query => $items ) {
			$pages = array_values( array_unique( array_column( $items, 'page_key' ) ) );
			$shared = count( $pages ) >= 2;
			foreach ( $items as $item ) {
				$key = $item['page_key'];
				if ( ! isset( $out[ $key ] ) ) {
					$out[ $key ] = array( 'shared_query_count' => 0, 'top_queries' => array() );
				}
				if ( $shared ) {
					++$out[ $key ]['shared_query_count'];
				}
				$out[ $key ]['top_queries'][] = array( 'query' => $query, 'impressions' => $item['impressions'], 'clicks' => $item['clicks'], 'position' => $item['position'], 'shared' => $shared );
			}
		}
		foreach ( $out as &$item ) {
			usort( $item['top_queries'], static function ( $a, $b ) { return $a['impressions'] < $b['impressions'] ? 1 : -1; } );
			$item['top_queries'] = array_slice( $item['top_queries'], 0, 10 );
		}
		unset( $item );
		return $out;
	}

	private static function quality_summary( array $gsc_current, array $gsc_previous, array $query_rows, array $query_rows_previous, array $ga_current, array $ga_previous, array $affiliate_current, array $affiliate_previous ) {
		$g_now = isset( $gsc_current['_marr_quality'] ) && is_array( $gsc_current['_marr_quality'] ) ? $gsc_current['_marr_quality'] : array();
		$g_prev = isset( $gsc_previous['_marr_quality'] ) && is_array( $gsc_previous['_marr_quality'] ) ? $gsc_previous['_marr_quality'] : array();
		$ga_now = isset( $ga_current['quality'] ) && is_array( $ga_current['quality'] ) ? $ga_current['quality'] : array();
		$ga_prev = isset( $ga_previous['quality'] ) && is_array( $ga_previous['quality'] ) ? $ga_previous['quality'] : array();
		$aff_now = isset( $affiliate_current['quality'] ) && is_array( $affiliate_current['quality'] ) ? $affiliate_current['quality'] : array();
		$aff_prev = isset( $affiliate_previous['quality'] ) && is_array( $affiliate_previous['quality'] ) ? $affiliate_previous['quality'] : array();
		$affiliate_quality_issue = false;
		foreach ( array( 'subject_to_thresholding', 'sampled', 'data_loss_from_other_row', 'rows_truncated', 'schema_restricted' ) as $flag ) {
			$affiliate_quality_issue = $affiliate_quality_issue || ! empty( $aff_now[ $flag ] ) || ! empty( $aff_prev[ $flag ] );
		}
		return array(
			'gsc_available' => empty( $g_now['not_connected'] ) && empty( $g_prev['not_connected'] ),
			'ga4_available' => empty( $ga_now['not_connected'] ) && empty( $ga_prev['not_connected'] ),
			'gsc_top_rows_only' => empty( $g_now['not_connected'] ),
			'gsc_page_row_limit_saturated' => ! empty( $g_now['row_limit_saturated'] ) || ! empty( $g_prev['row_limit_saturated'] ),
			'gsc_query_truncated' => ! empty( $query_rows['truncated'] ),
			'gsc_query_previous_truncated' => ! empty( $query_rows_previous['truncated'] ),
			'gsc_query_warning' => isset( $query_rows['warning'] ) ? sanitize_text_field( (string) $query_rows['warning'] ) : '',
			'gsc_query_previous_warning' => isset( $query_rows_previous['warning'] ) ? sanitize_text_field( (string) $query_rows_previous['warning'] ) : '',
			'ga4_subject_to_thresholding' => ! empty( $ga_now['subject_to_thresholding'] ) || ! empty( $ga_prev['subject_to_thresholding'] ),
			'ga4_sampled' => ! empty( $ga_now['sampled'] ) || ! empty( $ga_prev['sampled'] ),
			'ga4_data_loss_from_other_row' => ! empty( $ga_now['data_loss_from_other_row'] ) || ! empty( $ga_prev['data_loss_from_other_row'] ),
			'ga4_rows_truncated' => ! empty( $ga_now['rows_truncated'] ) || ! empty( $ga_prev['rows_truncated'] ),
			'ga4_schema_restricted' => ! empty( $ga_now['schema_restricted'] ) || ! empty( $ga_prev['schema_restricted'] ),
			'ga4_empty_reason' => trim( implode( ' / ', array_filter( array( $ga_now['empty_reason'] ?? '', $ga_prev['empty_reason'] ?? '' ) ) ) ),
			'ga4_affiliate_warning' => trim( implode( ' / ', array_filter( array( $affiliate_current['warning'] ?? '', $affiliate_previous['warning'] ?? '' ) ) ) ),
			'ga4_affiliate_quality_issue' => $affiliate_quality_issue,
			'ga4_affiliate_quality_current' => $aff_now,
			'ga4_affiliate_quality_previous' => $aff_prev,
			'ga4_currency' => (string) ( $ga_now['currency'] ?? '' ),
			'ga4_timezone' => (string) ( $ga_now['timezone'] ?? '' ),
		);
	}

	private static function confidence_from_quality( array $quality, $impressions, $prev_impressions, $sessions, $prev_sessions, array $audit, array $revenue ) {
		$confidence = 0.35;
		if ( (float) $impressions > 0 || (float) $prev_impressions > 0 ) { $confidence += 0.20; }
		if ( (float) $sessions > 0 || (float) $prev_sessions > 0 ) { $confidence += 0.20; }
		if ( isset( $audit['score'] ) ) { $confidence += 0.15; }
		if ( ! empty( $revenue['observed'] ) || ! empty( $revenue['monetization_intent'] ) || ! empty( $revenue['external_history_observed'] ) ) { $confidence += 0.05; }
		$issues = 0;
		$penalty = 0.0;
		$reasons = array();
		$checks = array(
			'gsc_page_row_limit_saturated' => array( 0.12, 'Search Consoleの記事別取得行が上限に達したため、判断の信頼度を下げています。' ),
			'gsc_query_truncated' => array( 0.10, 'Search Consoleのクエリ×ページ取得が安全上限に達したため、競合判定の信頼度を下げています。' ),
			'ga4_subject_to_thresholding' => array( 0.12, 'GA4レポートがしきい値処理の対象のため、判断の信頼度を下げています。' ),
			'ga4_sampled' => array( 0.10, 'GA4レポートにサンプリングがあるため、判断の信頼度を下げています。' ),
			'ga4_data_loss_from_other_row' => array( 0.10, 'GA4で(other)行への集約によるデータ損失が示されたため、判断の信頼度を下げています。' ),
			'ga4_rows_truncated' => array( 0.08, 'GA4の返却行がrowCountに届いていないため、判断の信頼度を下げています。' ),
			'ga4_schema_restricted' => array( 0.12, 'GA4の指標アクセス制限が検出されたため、判断の信頼度を下げています。' ),
		);
		foreach ( $checks as $key => $spec ) {
			if ( ! empty( $quality[ $key ] ) ) { ++$issues; $penalty += $spec[0]; $reasons[] = $spec[1]; }
		}
		if ( ! empty( $quality['gsc_query_warning'] ) ) { ++$issues; $penalty += 0.10; $reasons[] = 'Search Consoleクエリ取得に警告があるため、判断の信頼度を下げています。'; }
		if ( ! empty( $quality['ga4_empty_reason'] ) ) { ++$issues; $penalty += 0.08; $reasons[] = 'GA4が空レポート理由を返したため、判断の信頼度を下げています。'; }
		if ( ! empty( $quality['ga4_affiliate_warning'] ) ) { $penalty += 0.05; $reasons[] = 'GA4のアフィリエイト外部リンク送客シグナルを取得できなかったため、収益判断を弱めています。'; }
		if ( ! empty( $revenue['monetization_intent'] ) && ! empty( $quality['ga4_affiliate_quality_issue'] ) ) { ++$issues; $penalty += 0.08; $reasons[] = 'GA4のアフィリエイト送客レポートに品質警告があるため、収益判断の信頼度を下げています。'; }
		$monetized_without_observed_signal = ! empty( $revenue['monetization_intent'] )
			&& empty( $revenue['observed'] )
			&& empty( $revenue['external_history_observed'] )
			&& empty( $revenue['affiliate_tracking_observed'] )
			&& (float) ( $revenue['session_key_event_rate'] ?? 0 ) <= 0;
		if ( $monetized_without_observed_signal ) {
			$confidence = min( $confidence, 0.54 );
			$reasons[] = 'アフィリエイト導線がある記事ですが実績ベースの収益・送客シグナルを確認できないため、まず人間確認を優先します。';
		}
		$confidence = max( 0.0, min( 1.0, $confidence - min( 0.35, $penalty ) ) );
		if ( ( array_key_exists( 'gsc_available', $quality ) && ! $quality['gsc_available'] ) || ( array_key_exists( 'ga4_available', $quality ) && ! $quality['ga4_available'] ) ) {
			$confidence = min( $confidence, 0.54 );
			$reasons[] = 'Google検索・アクセスは未接続のため、公開記事とサイト内の情報で判断しています。';
		}
		if ( $issues >= 2 ) { $confidence = min( $confidence, 0.54 ); }
		elseif ( $issues === 1 ) { $confidence = min( $confidence, 0.74 ); }
		return array( 'confidence' => $confidence, 'reasons' => $reasons );
	}

	private static function baselines( array $prepared ) {
		$values = array( 'sessions' => array(), 'engagement_rate' => array(), 'average_session_duration' => array(), 'revenue_per_session' => array(), 'session_key_event_rate' => array(), 'affiliate_click_rate' => array() );
		foreach ( $prepared as $item ) {
			$ga = $item['metrics']['ga4']['current'];
			$sessions = (float) ( $ga['sessions'] ?? 0 );
			if ( $sessions > 0 ) {
				$values['sessions'][] = $sessions;
			}
			if ( $sessions >= 5 && (float) ( $ga['engagement_rate'] ?? 0 ) > 0 ) {
				$values['engagement_rate'][] = (float) $ga['engagement_rate'];
			}
			if ( $sessions >= 5 && (float) ( $ga['average_session_duration'] ?? 0 ) > 0 ) {
				$values['average_session_duration'][] = (float) $ga['average_session_duration'];
			}
			$monetization_intent = ! empty( $item['metrics']['revenue']['monetization_intent'] ) || ! empty( $item['metrics']['revenue']['observed'] );
			if ( $monetization_intent && $sessions >= 5 && (float) ( $ga['session_key_event_rate'] ?? 0 ) > 0 ) {
				$values['session_key_event_rate'][] = (float) $ga['session_key_event_rate'];
			}
			if ( $monetization_intent && $sessions >= 5 && ! empty( $item['metrics']['revenue']['affiliate_tracking_observed'] ) && (float) ( $item['metrics']['revenue']['affiliate_click_rate'] ?? 0 ) > 0 ) {
				$values['affiliate_click_rate'][] = (float) $item['metrics']['revenue']['affiliate_click_rate'];
			}
			$revenue = (float) ( $item['metrics']['revenue']['amount'] ?? 0 );
			if ( $sessions > 0 && $revenue > 0 ) {
				$values['revenue_per_session'][] = $revenue / $sessions;
			}
		}
		$out = array();
		foreach ( $values as $key => $list ) {
			$out[ $key ] = self::median( $list );
		}
		return $out;
	}

	private static function empty_gsc() {
		return array( 'clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'position' => 0 );
	}

	private static function empty_ga4() {
		return array( 'sessions' => 0, 'active_users' => 0, 'engagement_rate' => 0, 'average_session_duration' => 0, 'key_events' => 0, 'session_key_event_rate' => 0, 'total_revenue' => 0, 'views' => 0, 'scrolled_users' => 0, 'scroll_rate' => 0 );
	}

	private static function url_key( $url ) {
		$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		return self::path_key( $path );
	}

	private static function path_key( $path ) {
		$path = preg_replace( '/[?#].*$/', '', trim( (string) $path ) );
		if ( $path === '' || $path === '(not set)' ) {
			return '';
		}
		if ( $path[0] !== '/' ) {
			$path = '/' . $path;
		}
		return strtolower( untrailingslashit( $path ) ?: '/' );
	}

	private static function median( array $values ) {
		$values = array_values( array_filter( array_map( 'floatval', $values ), static function ( $v ) { return is_finite( $v ); } ) );
		if ( empty( $values ) ) {
			return 0.0;
		}
		sort( $values, SORT_NUMERIC );
		$count = count( $values );
		$mid   = (int) floor( $count / 2 );
		return $count % 2 ? (float) $values[ $mid ] : ( (float) $values[ $mid - 1 ] + (float) $values[ $mid ] ) / 2;
	}

	private static function acquire_lock( $owner, $ttl = null ) {
		$ttl = null === $ttl ? 20 * MINUTE_IN_SECONDS : max( 1, (int) $ttl );
		return DB::acquire_named_lock( 'marr_decision_lock', $owner, $ttl );
	}

	private static function release_lock( $owner ) {
		DB::release_named_lock( 'marr_decision_lock', $owner );
	}
}
