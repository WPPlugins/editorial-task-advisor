<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Incremental Search Console query x page detail cache.
 *
 * Google recommends querying one day at a time and paging through results when
 * trying to retain as much Search Analytics detail as possible. This class
 * keeps that potentially expensive work outside the article-writing path:
 * only a small number of missing days are fetched per scheduler tick.
 */
final class GSC_Detail {
	const MAX_ROWS_PER_DAY = 50000;
	const PAGE_SIZE = 25000;
	const READY_FINGERPRINT_OPTION = 'marr_gsc_detail_ready_fingerprint';
	const CACHE_FORMAT_OPTION = 'marr_gsc_detail_cache_format';
	const CACHE_FORMAT_VERSION = '5';
	const SCHEDULER_COMPLETE_TRANSIENT = 'marr_gsc_detail_scheduler_complete';

	public static function date_ranges() {
		$days = max( 7, min( 90, (int) Settings::get( 'decision_lookback_days', 28 ) ) );
		$lag  = max( 2, min( 7, (int) Settings::get( 'decision_data_lag_days', 3 ) ) );
		$end  = new \DateTimeImmutable( 'now', new \DateTimeZone( 'America/Los_Angeles' ) );
		$end  = $end->modify( '-' . $lag . ' days' );
		$start = $end->modify( '-' . ( $days - 1 ) . ' days' );
		$prev_end = $start->modify( '-1 day' );
		$prev_start = $prev_end->modify( '-' . ( $days - 1 ) . ' days' );
		return array(
			'timezone' => 'America/Los_Angeles',
			'current'  => array( 'start' => $start->format( 'Y-m-d' ), 'end' => $end->format( 'Y-m-d' ) ),
			'previous' => array( 'start' => $prev_start->format( 'Y-m-d' ), 'end' => $prev_end->format( 'Y-m-d' ) ),
		);
	}

	public static function reset_cache() {
		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
			require_once MARR_DIR . 'src/Database/SqliteGscCacheReset.php';
			return \MARR\Rebuild\Database\SqliteGscCacheReset::run();
		}
		if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) {
			return \MARR\Rebuild\Database\RunSession::execute( static function () { return self::reset_cache(); } );
		}
		if ( ! self::owned_cache_session_idle() ) { return self::transaction_context_error(); }
		try {
			if ( self::pending_cache_format( self::read_state_option( self::CACHE_FORMAT_OPTION ) ) ) { return self::cache_uncertain(); }
		} catch ( \Throwable $failure ) { return self::cache_uncertain(); }
		$guard = DB::operational_guard();
		if ( is_wp_error( $guard ) ) { return $guard; }
		return self::cache_transaction(
			'reset',
			static function () {
				global $wpdb;
				foreach ( array( 'gsc_query_daily', 'gsc_query_days' ) as $name ) {
					if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', DB::table( $name ) ) ) || '' !== $wpdb->last_error ) {
						throw new \RuntimeException( 'GSC日次詳細キャッシュを初期化できません。' );
					}
				}
				return true;
			},
			static function () {
				global $wpdb;
				foreach ( array( 'gsc_query_daily', 'gsc_query_days' ) as $name ) {
					$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', DB::table( $name ) ) );
					if ( '' !== $wpdb->last_error || null === $count || '0' !== (string) $count ) { return false; }
				}
				return true;
			},
			'marr_gsc_detail_reset_failed'
		);
	}

	public static function sync_missing( $site_url, $max_days = null, $allow_scheduler_cache = false ) {
		if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) {
			return \MARR\Rebuild\Database\RunSession::execute( static function () use ( $site_url, $max_days, $allow_scheduler_cache ) { return self::sync_missing( $site_url, $max_days, $allow_scheduler_cache ); } );
		}
		if ( ! self::owned_cache_session_idle() ) { return self::transaction_context_error(); }
		try {
			if ( self::pending_cache_format( self::read_state_option( self::CACHE_FORMAT_OPTION ) ) ) { return self::cache_uncertain(); }
		} catch ( \Throwable $failure ) { return self::cache_uncertain(); }
		$guard = DB::operational_guard();
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		if ( ! Settings::gsc_property_matches_site( $site_url ) ) {
			return new \WP_Error( 'marr_gsc_scope_mismatch', 'Search Consoleプロパティがこのサイト全体を対象にしていません。現在のWordPressサイトのドメインプロパティ、またはHTTPSルートのURLプレフィックスを使用してください。' );
		}
		$scheduler_cache_key = '';
		if ( $allow_scheduler_cache ) {
			$ranges = self::date_ranges();
			$resolved_max_days = null === $max_days ? (int) Settings::get( 'gsc_detail_days_per_tick', 4 ) : (int) $max_days;
			$cache_payload = array(
				'cache_format' => self::CACHE_FORMAT_VERSION,
				'site_url' => trim( (string) $site_url ),
				'previous_start' => (string) ( $ranges['previous']['start'] ?? '' ),
				'current_end' => (string) ( $ranges['current']['end'] ?? '' ),
				'max_days' => max( 1, min( 14, $resolved_max_days ) ),
			);
			$encoded = wp_json_encode( $cache_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$scheduler_cache_key = is_string( $encoded ) && $encoded !== '' ? hash( 'sha256', $encoded ) : '';
			$cached = get_transient( self::SCHEDULER_COMPLETE_TRANSIENT );
			try {
				$cache_format = self::read_state_option( self::CACHE_FORMAT_OPTION )['value'];
				$ready_fingerprint = self::read_state_option( self::READY_FINGERPRINT_OPTION )['value'];
			} catch ( \Throwable $failure ) { return self::cache_uncertain(); }
			// A transient is only an optimization over a still-current readiness
			// marker. Reset/migration must invalidate it even if cache deletion fails.
			if ( $scheduler_cache_key !== '' && is_array( $cached ) && ! empty( $cached['cache_key'] ) && hash_equals( (string) $cached['cache_key'], $scheduler_cache_key ) && ! empty( $cached['status'] ) && is_array( $cached['status'] ) && ! empty( $cached['status']['complete'] ) && is_string( $cache_format ) && hash_equals( self::CACHE_FORMAT_VERSION, $cache_format ) && is_string( $ready_fingerprint ) && $ready_fingerprint !== '' && hash_equals( self::ready_fingerprint( $ranges, $cached['status'] ), $ready_fingerprint ) ) {
				$status = $cached['status'];
				$status['fetched_this_run'] = 0;
				$status['attempted_this_run'] = 0;
				$status['errors_this_run'] = array();
				$status['became_complete'] = false;
				$status['scheduler_cached'] = true;
				return $status;
			}
		}
		$owner = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'marr-gsc-', true );
		if ( ! self::acquire_sync_lock( $owner, 30 * MINUTE_IN_SECONDS ) ) {
			return new \WP_Error( 'marr_gsc_detail_locked', '別のGSC日次詳細同期が進行中です。完了後に再試行してください。' );
		}
		try {
			$result = self::sync_missing_unlocked( $site_url, $max_days );
			if ( $allow_scheduler_cache && $scheduler_cache_key !== '' && is_array( $result ) && ! empty( $result['complete'] ) && ! empty( $result['ready_marker_persisted'] ) ) {
				$cache_status = $result;
				$cache_status['scheduler_cached'] = false;
				set_transient( self::SCHEDULER_COMPLETE_TRANSIENT, array( 'cache_key' => $scheduler_cache_key, 'status' => $cache_status, 'cached_at' => DB::now_mysql() ), HOUR_IN_SECONDS );
			}
			return $result;
		} finally {
			self::release_sync_lock( $owner );
		}
	}

	private static function sync_missing_unlocked( $site_url, $max_days = null ) {
		$site_url = trim( (string) $site_url );
		if ( $site_url === '' ) {
			return new \WP_Error( 'marr_gsc_detail_site_missing', 'GSC日次詳細キャッシュにはSearch Consoleプロパティが必要です。' );
		}
		if ( null === $max_days ) {
			$max_days = (int) Settings::get( 'gsc_detail_days_per_tick', 4 );
		}
		$max_days = max( 1, min( 14, (int) $max_days ) );
		$format = self::ensure_cache_format();
		if ( is_wp_error( $format ) ) {
			return $format;
		}
		$ranges = self::date_ranges();
		$cleanup = self::cleanup_outside( $ranges['previous']['start'], $ranges['current']['end'] );
		if ( is_wp_error( $cleanup ) ) {
			return $cleanup;
		}

		$required = self::prioritized_dates( $ranges );
		$complete = self::complete_day_map( $ranges['previous']['start'], $ranges['current']['end'] );
		if ( is_wp_error( $complete ) ) {
			return $complete;
		}
		$fetched  = 0;
		$attempted = 0;
		$errors   = array();
		foreach ( $required as $date_key ) {
			if ( ! empty( $complete[ $date_key ] ) ) {
				continue;
			}
			++$attempted;
			$result = self::fetch_and_store_day( $site_url, $date_key );
			if ( is_wp_error( $result ) ) {
				$errors[] = $date_key . ': ' . $result->get_error_message();
				// Authentication/transport failures usually affect every date. Stop this
				// batch after the first failure instead of multiplying identical API calls.
				break;
			}
			++$fetched;
			$complete[ $date_key ] = true;
			if ( $attempted >= $max_days ) {
				break;
			}
		}

		$status = self::coverage( $ranges );
		$status['fetched_this_run'] = $fetched;
		$status['attempted_this_run'] = $attempted;
		$status['errors_this_run']  = $errors;
		$fingerprint = self::ready_fingerprint( $ranges, $status );
		try { $previous_fingerprint = (string) self::read_state_option( self::READY_FINGERPRINT_OPTION )['value']; } catch ( \Throwable $failure ) { return self::cache_uncertain(); }
		$would_become_complete = ! empty( $status['complete'] ) && $fingerprint !== '' && ! hash_equals( $previous_fingerprint, $fingerprint );
		$status['ready_marker_persisted'] = false;
		$status['became_complete'] = false;
		if ( ! empty( $status['complete'] ) && $fingerprint !== '' ) {
			$status['ready_marker_persisted'] = self::persist_ready_fingerprint( $fingerprint, $ranges );
			$status['became_complete'] = $would_become_complete && $status['ready_marker_persisted'];
			if ( ! $status['ready_marker_persisted'] ) {
				$status['complete'] = false;
				$status['read_ok'] = false;
				$status['state_uncertain'] = true;
				$status['do_not_retry'] = true;
				$status['errors_this_run'][] = 'GSC日次詳細キャッシュの保存結果を確認できません。同じ同期・初期化を繰り返さず、現在の状態を技術情報で確認してください。';
			}
		}
		return $status;
	}

	private static function persist_ready_fingerprint( $fingerprint, array $ranges ) {
		$fingerprint = trim( (string) $fingerprint );
		if ( $fingerprint === '' || ! self::owned_cache_session_idle() ) { return false; }
		try {
			$intent = self::begin_cache_intent( 'ready' );
			// A reset may finish between coverage() and this publication intent.
			// Re-read the day map while the same fenced intent excludes mutations.
			$current = self::coverage_result( $ranges, self::coverage_rows( $ranges ), true );
			if ( ! hash_equals( $fingerprint, self::ready_fingerprint( $ranges, $current ) ) ) {
				if ( ! DB::delete_state_option_verified( self::READY_FINGERPRINT_OPTION ) ) { return false; }
				self::finish_cache_intent( $intent );
				return false;
			}
			update_option( self::READY_FINGERPRINT_OPTION, $fingerprint, false );
			self::invalidate_state_option( self::READY_FINGERPRINT_OPTION );
			$stored = self::read_state_option( self::READY_FINGERPRINT_OPTION )['value'];
			if ( ! hash_equals( $fingerprint, $stored ) ) { return false; }
			return self::finish_cache_intent( $intent );
		} catch ( \Throwable $failure ) { return false; }
	}

	/** Current uncached availability, also used by decision freshness consumers. */
	public static function cache_readiness() {
		$unavailable = array( 'read_ok' => false, 'pending' => false, 'format_current' => false, 'fingerprint' => '' );
		if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) {
			$result = \MARR\Rebuild\Database\RunSession::execute( static function () { return self::cache_readiness(); } );
			return is_array( $result ) ? $result : $unavailable;
		}
		if ( ! self::owned_cache_session_idle() ) { return $unavailable; }
		try {
			$format = self::read_state_option( self::CACHE_FORMAT_OPTION );
			$pending = self::pending_cache_format( $format );
			if ( $pending ) { return array( 'read_ok' => true, 'pending' => true, 'format_current' => false, 'fingerprint' => '' ); }
			$current = hash_equals( self::CACHE_FORMAT_VERSION, $format['value'] );
			$fingerprint = self::read_state_option( self::READY_FINGERPRINT_OPTION )['value'];
			return array( 'read_ok' => true, 'pending' => false, 'format_current' => $current, 'fingerprint' => $current ? $fingerprint : '' );
		} catch ( \Throwable $failure ) { return $unavailable; }
	}

	public static function coverage( ?array $ranges = null ) {
		$ranges = null === $ranges ? self::date_ranges() : $ranges;
		if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) {
			$result = \MARR\Rebuild\Database\RunSession::execute( static function () use ( $ranges ) { return self::coverage( $ranges ); } );
			return is_array( $result ) ? $result : self::coverage_result( $ranges, array(), false );
		}
		$readiness = self::cache_readiness();
		if ( empty( $readiness['read_ok'] ) || ! empty( $readiness['pending'] ) || empty( $readiness['format_current'] ) ) { return self::coverage_result( $ranges, array(), false ); }
		try { return self::coverage_result( $ranges, self::coverage_rows( $ranges ), true ); }
		catch ( \Throwable $failure ) { return self::coverage_result( $ranges, array(), false ); }
	}

	private static function coverage_rows( array $ranges ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT date_key, complete, saturated, row_count, warning, fetched_at FROM %i WHERE date_key BETWEEN %s AND %s', DB::table( 'gsc_query_days' ), (string) $ranges['previous']['start'], (string) $ranges['current']['end'] ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) { throw new \RuntimeException( 'GSC cache coverage unreadable.' ); }
		return $rows;
	}

	private static function coverage_result( array $ranges, array $rows, $available ) {
		$map = array();
		foreach ( $available ? $rows : array() as $row ) { $map[ (string) $row['date_key'] ] = $row; }
		$current = self::range_coverage( $ranges['current'], $map );
		$previous = self::range_coverage( $ranges['previous'], $map );
		return array(
			'complete' => $available && ! empty( $current['complete'] ) && ! empty( $previous['complete'] ),
			'read_ok' => $available,
			'current' => $current,
			'previous' => $previous,
			'completed_days' => (int) $current['completed_days'] + (int) $previous['completed_days'],
			'expected_days' => (int) $current['expected_days'] + (int) $previous['expected_days'],
			'saturated_days' => (int) $current['saturated_days'] + (int) $previous['saturated_days'],
			'warning_days' => (int) $current['warning_days'] + (int) $previous['warning_days'],
			'ranges' => $ranges,
		);
	}

	public static function rows_for_range( array $range ) {
		global $wpdb;
		if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) {
			return \MARR\Rebuild\Database\RunSession::execute( static function () use ( $range ) { return self::rows_for_range( $range ); } );
		}
		if ( ! self::owned_cache_session_idle() ) { return self::transaction_context_error(); }
		$coverage = self::coverage( array(
			'timezone' => 'America/Los_Angeles',
			'current' => $range,
			'previous' => $range,
		) );
		// coverage() above counts the same range twice by design; check one side only.
		if ( empty( $coverage['current']['complete'] ) ) {
			return new \WP_Error( 'marr_gsc_detail_incomplete', 'GSC日次詳細キャッシュが対象期間をまだ満たしていません。' );
		}
		$db_rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT query_hash, page_hash, MAX(query_text) AS query_text, MAX(page_url) AS page_url, MAX(page_key) AS page_key, SUM(clicks) AS clicks, SUM(impressions) AS impressions, CASE WHEN SUM(impressions) > 0 THEN SUM(position * impressions) / SUM(impressions) ELSE 0 END AS position FROM %i WHERE date_key BETWEEN %s AND %s GROUP BY query_hash, page_hash', DB::table( 'gsc_query_daily' ),
			(string) $range['start'],
			(string) $range['end']
			), ARRAY_A
		);
		// Core ARRAY_A may return [] on SQL failure as well as a clean empty read.
		if ( '' !== (string) $wpdb->last_error || ! is_array( $db_rows ) ) {
			return new \WP_Error( 'marr_gsc_detail_read_failed', 'GSC日次詳細キャッシュを集計できません。' );
		}
		$out = array();
		foreach ( $db_rows as $row ) {
			$query_text = isset( $row['query_text'] ) ? (string) $row['query_text'] : '';
			$page_key   = isset( $row['page_key'] ) ? (string) $row['page_key'] : '';
			if ( '' === trim( $query_text ) || '' === trim( $page_key ) ) {
				continue;
			}
			$out[] = array(
				'query' => $query_text,
				'page_url' => isset( $row['page_url'] ) ? (string) $row['page_url'] : '',
				'page_key' => $page_key,
				'clicks' => (float) $row['clicks'],
				'impressions' => (float) $row['impressions'],
				'position' => (float) $row['position'],
			);
		}
		return $out;
	}

	private static function acquire_sync_lock( $owner, $ttl ) {
		return DB::acquire_named_lock( 'marr_gsc_detail_lock', $owner, max( 60, (int) $ttl ) );
	}

	private static function release_sync_lock( $owner ) {
		DB::release_named_lock( 'marr_gsc_detail_lock', $owner );
	}

	private static function fetch_and_store_day( $site_url, $date_key ) {
		$rows = array();
		$start_row = 0;
		$saturated = false;
		while ( $start_row < self::MAX_ROWS_PER_DAY ) {
			$data = Google::gsc_query(
				$site_url,
				array(
					'startDate' => $date_key,
					'endDate' => $date_key,
					'dimensions' => array( 'query', 'page' ),
					'dimensionFilterGroups' => Settings::gsc_page_filter_groups(),
					'type' => 'web',
					'rowLimit' => self::PAGE_SIZE,
					'startRow' => $start_row,
					'dataState' => 'final',
				)
			);
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$batch = isset( $data['rows'] ) && is_array( $data['rows'] ) ? $data['rows'] : array();
			foreach ( $batch as $row ) {
				$query_text = isset( $row['keys'][0] ) ? (string) $row['keys'][0] : '';
				$page_url   = isset( $row['keys'][1] ) ? esc_url_raw( (string) $row['keys'][1], array( 'https' ) ) : '';
				$page_key   = self::url_key( $page_url );
				if ( '' === trim( $query_text ) || '' === trim( $page_url ) || '' === $page_key ) {
					continue;
				}
				$rows[] = array(
					'query_text' => $query_text,
					'page_url' => $page_url,
					'page_key' => $page_key,
					'clicks' => max( 0.0, (float) ( $row['clicks'] ?? 0 ) ),
					'impressions' => max( 0.0, (float) ( $row['impressions'] ?? 0 ) ),
					'position' => max( 0.0, (float) ( $row['position'] ?? 0 ) ),
				);
			}
			$count = count( $batch );
			$start_row += $count;
			if ( $count < self::PAGE_SIZE ) {
				break;
			}
			if ( $start_row >= self::MAX_ROWS_PER_DAY ) {
				$saturated = true;
				break;
			}
		}
		$warning = $saturated ? 'Search Consoleの日次クエリ×ページ取得が50,000行上限に達しました。' : '';
		return self::store_day( $date_key, $rows, $saturated, $warning );
	}

	private static function store_day( $date_key, array $rows, $saturated, $warning ) {
		$result = self::cache_transaction(
			'store-day',
			static function () use ( $date_key, $rows, $saturated, $warning ) {
				global $wpdb;
				if ( false === $wpdb->delete( DB::table( 'gsc_query_daily' ), array( 'date_key' => $date_key ), array( '%s' ) ) || '' !== $wpdb->last_error ) {
					throw new \RuntimeException( 'GSC日次詳細の旧行を置換できません。' );
				}
				foreach ( array_chunk( $rows, 250 ) as $chunk ) {
					if ( ! self::bulk_insert_rows( $date_key, $chunk ) || '' !== $wpdb->last_error ) { throw new \RuntimeException( 'GSC日次詳細行を保存できません。' ); }
				}
				$stored_count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE date_key = %s', DB::table( 'gsc_query_daily' ), $date_key ) );
				if ( '' !== $wpdb->last_error || null === $stored_count || ! preg_match( '/\A[0-9]+\z/D', (string) $stored_count ) ) { throw new \RuntimeException( 'GSC日次詳細の保存行数を確認できません。' ); }
				$stored_count = (int) $stored_count;
				$ok = $wpdb->replace( DB::table( 'gsc_query_days' ), array( 'date_key' => $date_key, 'complete' => 1, 'saturated' => $saturated ? 1 : 0, 'row_count' => $stored_count, 'warning' => (string) $warning, 'fetched_at' => DB::now_mysql() ), array( '%s', '%d', '%d', '%d', '%s', '%s' ) );
				if ( false === $ok || '' !== $wpdb->last_error ) { throw new \RuntimeException( 'GSC日次詳細の取得状態を保存できません。' ); }
				return $stored_count;
			},
			static function ( $stored_count ) use ( $date_key, $saturated ) {
				global $wpdb;
				$day_state = $wpdb->get_row( $wpdb->prepare( 'SELECT complete, saturated, row_count FROM %i WHERE date_key = %s', DB::table( 'gsc_query_days' ), $date_key ), ARRAY_A );
				if ( '' !== $wpdb->last_error || ! is_array( $day_state ) || 1 !== (int) ( $day_state['complete'] ?? 0 ) || (int) ( $day_state['saturated'] ?? 0 ) !== ( $saturated ? 1 : 0 ) || (int) ( $day_state['row_count'] ?? -1 ) !== $stored_count ) { return false; }
				$verified_count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE date_key = %s', DB::table( 'gsc_query_daily' ), $date_key ) );
				return '' === $wpdb->last_error && null !== $verified_count && (string) $verified_count === (string) $stored_count;
			},
			'marr_gsc_detail_save_failed'
		);
		return is_wp_error( $result ) ? $result : array( 'date_key' => $date_key, 'row_count' => $result, 'saturated' => (bool) $saturated );
	}

	private static function bulk_insert_rows( $date_key, array $rows ) {
		global $wpdb;
		if ( empty( $rows ) ) {
			return true;
		}
		$args = array( DB::table( 'gsc_query_daily' ) );
		foreach ( $rows as $row ) {
			$raw_query = self::truncate_text( (string) $row['query_text'], 512 );
			$query = self::truncate_text( sanitize_text_field( $raw_query ), 512 );
			$page_url = esc_url_raw( (string) ( $row['page_url'] ?? '' ), array( 'https' ) );
			$page_key = (string) ( $row['page_key'] ?? '' );
			if ( '' === $raw_query || '' === $query || '' === $page_url || '' === $page_key || (float) $row['impressions'] <= 0 ) {
				return false;
			}
			$args[] = $date_key;
			$args[] = hash( 'sha256', $raw_query );
			$args[] = hash( 'sha256', $page_url );
			$args[] = $query;
			$args[] = $page_url;
			$args[] = $page_key;
			$args[] = (float) $row['clicks'];
			$args[] = (float) $row['impressions'];
			$args[] = (float) $row['position'];
			$args[] = DB::now_mysql();
		}
		return false !== $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (date_key,query_hash,page_hash,query_text,page_url,page_key,clicks,impressions,position,fetched_at) VALUES ' . implode( ',', array_fill( 0, count( $rows ), '(%s,%s,%s,%s,%s,%s,%f,%f,%f,%s)' ) ) . ' ON DUPLICATE KEY UPDATE query_text=VALUES(query_text),page_url=VALUES(page_url),page_key=VALUES(page_key),clicks=VALUES(clicks),impressions=VALUES(impressions),position=VALUES(position),fetched_at=VALUES(fetched_at)',
				$args
			)
		);
	}

	private static function range_coverage( array $range, array $map ) {
		$dates = self::date_list( (string) $range['start'], (string) $range['end'] );
		$completed = 0;
		$saturated = 0;
		$warnings = 0;
		$rows = 0;
		$last_fetched = '';
		foreach ( $dates as $date_key ) {
			$row = isset( $map[ $date_key ] ) ? $map[ $date_key ] : array();
			if ( ! empty( $row['complete'] ) ) {
				++$completed;
			}
			if ( ! empty( $row['saturated'] ) ) {
				++$saturated;
			}
			if ( ! empty( $row['warning'] ) ) {
				++$warnings;
			}
			$rows += (int) ( $row['row_count'] ?? 0 );
			if ( ! empty( $row['fetched_at'] ) && ( $last_fetched === '' || strcmp( (string) $row['fetched_at'], $last_fetched ) > 0 ) ) {
				$last_fetched = (string) $row['fetched_at'];
			}
		}
		return array(
			'complete' => $completed === count( $dates ),
			'completed_days' => $completed,
			'expected_days' => count( $dates ),
			'saturated_days' => $saturated,
			'warning_days' => $warnings,
			'row_count' => $rows,
			'last_fetched_at' => $last_fetched,
			'start' => (string) $range['start'],
			'end' => (string) $range['end'],
		);
	}

	private static function complete_day_map( $start, $end ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT date_key, complete FROM %i WHERE date_key BETWEEN %s AND %s', DB::table( 'gsc_query_days' ), $start, $end ),
			ARRAY_A
		);
		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
			return new \WP_Error( 'marr_gsc_detail_read_failed', 'GSC日次詳細キャッシュを集計できません。' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['date_key'] ] = ! empty( $row['complete'] );
		}
		return $out;
	}

	private static function prioritized_dates( array $ranges ) {
		$current  = array_reverse( self::date_list( $ranges['current']['start'], $ranges['current']['end'] ) );
		$previous = array_reverse( self::date_list( $ranges['previous']['start'], $ranges['previous']['end'] ) );
		$out = array();
		$max = max( count( $current ), count( $previous ) );
		for ( $i = 0; $i < $max; ++$i ) {
			if ( isset( $current[ $i ] ) ) { $out[] = $current[ $i ]; }
			if ( isset( $previous[ $i ] ) ) { $out[] = $previous[ $i ]; }
		}
		return $out;
	}

	private static function date_list( $start, $end ) {
		$out = array();
		$tz = new \DateTimeZone( 'America/Los_Angeles' );
		$cursor = new \DateTimeImmutable( (string) $start, $tz );
		$last = new \DateTimeImmutable( (string) $end, $tz );
		while ( $cursor <= $last ) {
			$out[] = $cursor->format( 'Y-m-d' );
			$cursor = $cursor->modify( '+1 day' );
		}
		return $out;
	}

	private static function ensure_cache_format() {
		try {
			$format = self::read_state_option( self::CACHE_FORMAT_OPTION );
			if ( self::pending_cache_format( $format ) ) { return self::cache_uncertain(); }
			if ( hash_equals( self::CACHE_FORMAT_VERSION, $format['value'] ) ) { return true; }
		} catch ( \Throwable $failure ) { return self::cache_uncertain(); }
		$reset = self::reset_cache();
		if ( is_wp_error( $reset ) ) { return $reset; }
		try {
			$intent = self::begin_cache_intent( 'format' );
			if ( ! self::finish_cache_intent( $intent, self::CACHE_FORMAT_VERSION ) ) { return self::cache_uncertain(); }
		} catch ( \Throwable $failure ) { return self::cache_uncertain(); }
		return true;
	}

	private static function cleanup_outside( $min_date, $max_date ) {
		return self::cache_transaction(
			'cleanup',
			static function () use ( $min_date, $max_date ) {
				global $wpdb;
				foreach ( array( 'gsc_query_daily', 'gsc_query_days' ) as $name ) {
					if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE date_key < %s OR date_key > %s', DB::table( $name ), $min_date, $max_date ) ) || '' !== $wpdb->last_error ) { throw new \RuntimeException( 'GSC期間外データを削除できません。' ); }
				}
				return true;
			},
			static function () use ( $min_date, $max_date ) {
				global $wpdb;
				foreach ( array( 'gsc_query_daily', 'gsc_query_days' ) as $name ) {
					$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE date_key < %s OR date_key > %s', DB::table( $name ), $min_date, $max_date ) );
					if ( '' !== $wpdb->last_error || null === $count || '0' !== (string) $count ) { return false; }
				}
				return true;
			},
			'marr_gsc_detail_cleanup_failed'
		);
	}

	private static function owned_cache_session_idle() {
		global $wpdb;
		if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) { return false; }
		$idle = $wpdb->get_row( 'SELECT @@SESSION.autocommit AS autocommit', ARRAY_A );
		return '' === $wpdb->last_error && is_array( $idle ) && '1' === (string) ( $idle['autocommit'] ?? '' ) && false !== $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' ) && '' === $wpdb->last_error;
	}

	private static function transaction_context_error() {
		return new \WP_Error( 'marr_gsc_detail_transaction_context', 'GSC日次詳細キャッシュの更新に使う専用DB接続の待機状態を確認できないため、更新を開始しません。' );
	}

	private static function cache_uncertain( $pending = null, $business_verified = false ) {
		return new \WP_Error( 'marr_gsc_detail_save_uncertain', 'GSC日次詳細キャッシュの保存結果を確認できません。同じ同期・初期化を繰り返さず、現在の状態を技術情報で確認してください。', array( 'state_uncertain' => true, 'do_not_retry' => true, 'gsc_cache_intent_pending' => $pending, 'business_result_verified' => $business_verified ) );
	}

	/** Read existing scalar state directly; cached complete/version values are not authority. */
	private static function read_state_option( $name ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $name ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ( null !== $row && ( ! is_array( $row ) || ! array_key_exists( 'option_value', $row ) ) ) ) { throw new \RuntimeException( 'GSC cache state unreadable.' ); }
		if ( null === $row ) { return array( 'exists' => false, 'raw' => '', 'value' => '' ); }
		$value = maybe_unserialize( $row['option_value'] );
		if ( ! is_string( $value ) ) { throw new \RuntimeException( 'GSC cache state invalid.' ); }
		return array( 'exists' => true, 'raw' => (string) $row['option_value'], 'value' => $value );
	}

	private static function pending_cache_format( array $format ) {
		return 0 === strpos( $format['value'], 'marr-gsc-pending:' );
	}

	private static function invalidate_state_option( $name ) {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/** Fenced intent in the existing format option; no new key, schema or retry queue. */
	private static function begin_cache_intent( $operation ) {
		global $wpdb;
		$prior = self::read_state_option( self::CACHE_FORMAT_OPTION );
		if ( self::pending_cache_format( $prior ) ) { throw new \RuntimeException( 'GSC cache intent unresolved.' ); }
		$pending = 'marr-gsc-pending:' . wp_generate_uuid4() . ':' . $operation;
		try {
			if ( $prior['exists'] ) {
				$changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s', $wpdb->options, $pending, self::CACHE_FORMAT_OPTION, $prior['raw'] ) );
			} else {
				$changed = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, self::CACHE_FORMAT_OPTION, $pending, 'off' ) );
			}
			$write_ok = 1 === $changed && '' === $wpdb->last_error;
		} finally { self::invalidate_state_option( self::CACHE_FORMAT_OPTION ); }
		$stored = self::read_state_option( self::CACHE_FORMAT_OPTION );
		if ( ! $write_ok || ! $stored['exists'] || ! hash_equals( $pending, $stored['raw'] ) ) { throw new \RuntimeException( 'GSC cache intent unverified.' ); }
		return array( 'prior' => $prior, 'pending' => $pending );
	}

	private static function finish_cache_intent( array $intent, $final_format = null ) {
		global $wpdb;
		if ( ! self::owned_cache_session_idle() ) { return false; }
		if ( null !== $final_format ) { $intent['prior'] = array( 'exists' => true, 'raw' => (string) $final_format, 'value' => (string) $final_format ); }
		try {
			if ( $intent['prior']['exists'] ) {
				$changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s', $wpdb->options, $intent['prior']['raw'], self::CACHE_FORMAT_OPTION, $intent['pending'] ) );
			} else {
				$changed = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND BINARY option_value = BINARY %s', $wpdb->options, self::CACHE_FORMAT_OPTION, $intent['pending'] ) );
			}
			$write_ok = 1 === $changed && '' === $wpdb->last_error;
		} finally { self::invalidate_state_option( self::CACHE_FORMAT_OPTION ); }
		$stored = self::read_state_option( self::CACHE_FORMAT_OPTION );
		return $write_ok && $stored['exists'] === $intent['prior']['exists'] && hash_equals( $intent['prior']['raw'], $stored['raw'] );
	}

	/** Existing three cache mutations share the same owned, checked SQL boundary. */
	private static function cache_transaction( $operation, callable $write, callable $verify, $failure_code ) {
		global $wpdb;
		if ( ! self::owned_cache_session_idle() ) { return self::transaction_context_error(); }
		$engine_status = DB::transaction_engine_status( array( 'gsc_query_daily', 'gsc_query_days' ) );
		if ( empty( $engine_status['ok'] ) ) { return new \WP_Error( 'marr_gsc_detail_transaction_engine', 'GSC日次詳細テーブルがInnoDBではないため、安全な置換を開始しません。' ); }
		try { $intent = self::begin_cache_intent( $operation ); } catch ( \Throwable $failure ) { return self::cache_uncertain(); }
		$started = false;
		$uncertain = false;
		$business_verified = false;
		try {
			if ( ! DB::delete_state_option_verified( self::READY_FINGERPRINT_OPTION ) ) { throw new \RuntimeException( 'GSC日次詳細キャッシュの準備完了マーカーを解除できないため、更新を開始しません。' ); }
			delete_transient( self::SCHEDULER_COMPLETE_TRANSIENT );
			$uncertain = true;
			if ( ! self::owned_cache_session_idle() || false === $wpdb->query( 'START TRANSACTION' ) || '' !== $wpdb->last_error ) { throw new \RuntimeException( 'GSC日次詳細キャッシュのトランザクションを開始できません。' ); }
			$started = true;
			if ( false === $wpdb->query( 'SAVEPOINT marr_gsc_cache_tx' ) || '' !== $wpdb->last_error ) { throw new \RuntimeException( 'GSC日次詳細キャッシュのトランザクション状態を固定できません。' ); }
			$uncertain = false;
			$result = $write();
			$uncertain = true;
			if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() || false === $wpdb->query( 'RELEASE SAVEPOINT marr_gsc_cache_tx' ) || '' !== $wpdb->last_error ) { throw new \RuntimeException( 'GSC日次詳細キャッシュのトランザクション状態を確認できません。' ); }
			if ( false === $wpdb->query( 'COMMIT' ) || '' !== $wpdb->last_error ) { throw new \RuntimeException( 'GSC日次詳細キャッシュのトランザクションを確定できません。' ); }
			$started = false;
			if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() || ! $verify( $result ) ) { throw new \RuntimeException( 'GSC日次詳細キャッシュの確定後読戻しを確認できません。' ); }
			$business_verified = true;
			// Finalization is attempted once. A failed readback must not replay its CAS.
			if ( ! self::finish_cache_intent( $intent ) ) { return self::cache_uncertain( null, true ); }
			return $result;
		} catch ( \Throwable $failure ) {
			if ( $started && ! $uncertain ) {
				try {
					if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() || false === $wpdb->query( 'ROLLBACK TO SAVEPOINT marr_gsc_cache_tx' ) || '' !== $wpdb->last_error || false === $wpdb->query( 'ROLLBACK' ) || '' !== $wpdb->last_error ) { $uncertain = true; }
				} catch ( \Throwable $rollback_failure ) { $uncertain = true; }
			}
			if ( $uncertain ) { return self::cache_uncertain( $business_verified ? null : true, $business_verified ); }
			try { if ( ! self::finish_cache_intent( $intent ) ) { return self::cache_uncertain(); } } catch ( \Throwable $finish_failure ) { return self::cache_uncertain(); }
			return new \WP_Error( $failure_code, $failure->getMessage() );
		}
	}

	private static function ready_fingerprint( array $ranges, array $status ) {
		if ( empty( $status['complete'] ) ) {
			return '';
		}
		return hash( 'sha256', wp_json_encode( array(
			'cache_format' => self::CACHE_FORMAT_VERSION,
			'current' => $ranges['current'],
			'previous' => $ranges['previous'],
			'saturated_days' => (int) ( $status['saturated_days'] ?? 0 ),
			'warning_days' => (int) ( $status['warning_days'] ?? 0 ),
		) ) );
	}

	private static function truncate_text( $value, $length ) {
		$value = (string) $value;
		$length = max( 1, (int) $length );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length, 'UTF-8' ) : substr( $value, 0, $length );
	}

	private static function normalize_query( $query ) {
		$value = trim( (string) $query );
		if ( class_exists( '\\Normalizer' ) ) {
			$normalized = \Normalizer::normalize( $value, \Normalizer::FORM_KC );
			if ( is_string( $normalized ) ) {
				$value = $normalized;
			}
		}
		$value = function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
		$value = preg_replace( '/[\p{Z}\p{P}\p{S}\s]+/u', '', $value );
		return is_string( $value ) ? $value : '';
	}

	private static function url_key( $url ) {
		$url = trim( (string) $url );
		if ( $url === '' ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		$path = '/' . ltrim( $path, '/' );
		$path = rtrim( $path, '/' );
		return strtolower( $path === '' ? '/' : $path );
	}
}
