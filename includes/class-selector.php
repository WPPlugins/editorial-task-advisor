<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Selector {
	const PENDING_READ_ERROR_CODE = 'marr_db_pending_unreadable';
	const PENDING_READ_ERROR_MESSAGE = 'レビュー待ちの件数をデータベースから読み取れません。上限に達したかどうかは不明です。この画面を再読み込みし、解消しない場合は「技術情報」で保存状態を確認してください。';
	const PENDING_READ_LABEL = 'レビュー待ちの状態';
	public static function select() {
		$guard = DB::operational_guard();
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		global $wpdb;
		$records = Corpus::active_records( 'post' );
		if ( empty( $records ) ) {
			return new \WP_Error( 'marr_no_corpus', '公開中の記事情報がありません。先に「サイト全体の記事情報を更新」を実行してください。' );
		}

		$pending_guard = self::pending_limit_guard();
		if ( is_wp_error( $pending_guard ) ) {
			return $pending_guard;
		}

		$decision_freshness = array();
		if ( Decision::auto_selection_enabled() ) {
			$decision_freshness = Decision::freshness();
			if ( empty( $decision_freshness['fresh'] ) ) {
				$refresh = Decision::refresh();
				if ( is_wp_error( $refresh ) ) {
					return $refresh;
				}
				$decision_freshness = Decision::freshness();
			}
		}

		$cycle = self::current_cycle( $records );
		if ( is_wp_error( $cycle ) ) {
			return $cycle;
		}
		$candidates  = array();
		$decision_candidates = array();
		$cycle_fallback_candidates = array();
		$earliest    = null;
		$earliest_ts = null;

		foreach ( $records as $record ) {
			$post_id = (int) $record['post_id'];
			$cycle_ledger = self::ledger_for_cycle( $post_id, $cycle );
			if ( is_wp_error( $cycle_ledger ) ) {
				return $cycle_ledger;
			}
			if ( $cycle_ledger ) {
				continue;
			}
			if ( Decision::post_has_open_rewrite_work( $post_id ) ) {
				continue;
			}

			$eligibility = self::eligibility( $record, $cycle );
			if ( is_wp_error( $eligibility ) ) {
				return $eligibility;
			}
			if ( ! $eligibility['eligible'] ) {
				if ( ! empty( $eligibility['next_at'] ) && ( null === $earliest_ts || (int) $eligibility['next_at'] < $earliest_ts ) ) {
					$earliest    = $eligibility['next'];
					$earliest_ts = (int) $eligibility['next_at'];
				}
				continue;
			}

			$record['_cycle'] = $cycle;
			if ( Decision::auto_selection_enabled() ) {
				$decision = Decision::latest_checked( $post_id );
				if ( is_wp_error( $decision ) ) {
					return $decision;
				}
				$current_decision = $decision
					&& ( empty( $decision_freshness['date_key'] ) || (string) $decision['date_key'] === (string) $decision_freshness['date_key'] );
				if ( $current_decision ) {
					$record['_decision_action'] = (string) $decision['action'];
					$record['_decision_reasons'] = json_decode( (string) $decision['reasons_json'], true );
				}

				// Integrated decisions rank the first tranche of each cycle, but they
				// must never make the remaining published corpus disappear forever.
				// Once all high-confidence rewrite recommendations in this cycle are
				// completed, fall back to every other eligible, uncompleted article.
				if ( $current_decision
					&& 'rewrite' === (string) $decision['action']
					&& (float) ( $decision['confidence'] ?? 0 ) >= 0.55 ) {
					$record['_score'] = (float) $decision['priority_score'];
					$record['_selection_mode'] = 'integrated_rewrite_priority';
					$decision_candidates[] = $record;
					continue;
				}

				$record['_score'] = self::cycle_guarantee_score( $record, $current_decision ? $decision : array() );
				$record['_selection_mode'] = 'cycle_guarantee_fallback';
				$cycle_fallback_candidates[] = $record;
				continue;
			}

			$record['_score'] = self::score( $record );
			$record['_selection_mode'] = 'normal_rotation';
			$candidates[] = $record;
		}

		if ( Decision::auto_selection_enabled() ) {
			$candidates = ! empty( $decision_candidates ) ? $decision_candidates : $cycle_fallback_candidates;
		}

		if ( empty( $candidates ) ) {
			$message = $earliest ? '現在対象にできる記事はありません。次の候補日は ' . $earliest . ' です。' : '現在対象にできる記事はありません。現在の巡回で未処理の公開記事が残っていないか、既存の書き換えコピーが確認待ちになっていないか確認してください。';
			return new \WP_Error( 'marr_no_eligible_post', $message, array( 'next_eligibility' => $earliest, 'next_eligibility_utc' => $earliest_ts ) );
		}

		usort(
			$candidates,
			static function ( $a, $b ) {
				if ( $a['_score'] === $b['_score'] ) {
					return strcmp( (string) $a['modified_at'], (string) $b['modified_at'] );
				}
				return $a['_score'] < $b['_score'] ? 1 : -1;
			}
		);

		return $candidates[0];
	}

	public static function manual( $post_id ) {
		$guard = DB::operational_guard();
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$pending_guard = self::pending_limit_guard();
		if ( is_wp_error( $pending_guard ) ) {
			return $pending_guard;
		}
		$record = Corpus::record( $post_id );
		if ( ! $record || $record['status'] !== 'publish' || $record['post_type'] !== 'post' ) {
			return new \WP_Error( 'marr_invalid_source', '指定した公開記事が、現在保存されているサイトの記事情報にありません。先に「サイト全体の記事情報を更新」を実行してください。' );
		}

		$records = Corpus::active_records( 'post' );
		if ( ! is_array( $records ) || empty( $records ) ) {
			return new \WP_Error( 'marr_corpus_unreadable', '公開中の記事情報を読み取れないため、どの記事を次に見るか推測せず停止します。' );
		}
		$cycle = self::current_cycle( $records );
		if ( is_wp_error( $cycle ) ) {
			return $cycle;
		}
		$cycle_ledger = self::ledger_for_cycle( (int) $post_id, $cycle );
		if ( is_wp_error( $cycle_ledger ) ) {
			return $cycle_ledger;
		}
		if ( $cycle_ledger ) {
			return new \WP_Error( 'marr_cycle_already_completed', 'この記事は現在の巡回ですでに完成済みです。次の巡回まで再登録しません。' );
		}
		$eligibility = self::eligibility( $record, $cycle );
		if ( is_wp_error( $eligibility ) ) {
			return $eligibility;
		}
		if ( ! $eligibility['eligible'] ) {
			return new \WP_Error( 'marr_not_eligible', 'この記事は現在のローテーションでは対象外です。' );
		}

		if ( DB::source_has_open_rewrite_run( (int) $post_id ) ) {
			return new \WP_Error( 'marr_rewrite_already_running', 'この記事は現在リライト処理中、再試行待ち、または停止中です。先に現在の処理を完了・解決してください。' );
		}
		$existing_copy = Yoast::active_copy_id( (int) $post_id );
		if ( $existing_copy > 0 ) {
			return new \WP_Error( 'marr_copy_already_exists', 'この記事には確認待ちまたは作業中のリライト原稿があります。先に既存の作業コピーを確認・差し替え・破棄してください。' );
		}

		$record['_cycle'] = $cycle;
		$record['_score'] = self::score( $record );
		return $record;
	}

	public static function current_cycle( array $records ) {
		global $wpdb;
		$completed = $wpdb->get_results(
			$wpdb->prepare( 'SELECT source_post_id, MAX(cycle) AS last_cycle FROM %i WHERE completed_at IS NOT NULL GROUP BY source_post_id', DB::table( 'ledger' ) ),
			OBJECT_K
		);
		if ( ! is_array( $completed ) || ! empty( $wpdb->last_error ) ) {
			return new \WP_Error( 'marr_cycle_ledger_unreadable', '完成台帳を読み取れないため現在の巡回番号を推測せず停止します。' );
		}
		$minimum = null;
		foreach ( $records as $record ) {
			$id   = (int) $record['post_id'];
			$last = isset( $completed[ $id ] ) ? (int) $completed[ $id ]->last_cycle : 0;
			$minimum = null === $minimum ? $last : min( $minimum, $last );
		}
		return max( 1, (int) $minimum + 1 );
	}

	public static function pending_count() {
		$status = self::pending_status();
		return (int) $status['active'];
	}

	/** Preserve the public count API while keeping uncertain state out of work selection. */
	private static function pending_limit_guard() {
		$status = self::pending_status();
		if ( ! empty( $status['unreadable'] ) ) {
			return new \WP_Error( self::PENDING_READ_ERROR_CODE, self::PENDING_READ_ERROR_MESSAGE );
		}
		if ( (int) $status['active'] >= (int) Settings::get( 'pending_cap', 7 ) ) {
			return new \WP_Error( 'marr_pending_cap', '確認待ちの作業コピーが上限に達しています。先に確認・再公開してください。' );
		}
		return true;
	}

	public static function pending_status() {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT source_post_id, pending_draft_id FROM %i WHERE pending_draft_id > 0', DB::table( 'ledger' ) ),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			$cap = max( 1, (int) Settings::get( 'pending_cap', 7 ) );
			return array( 'active' => $cap, 'stale' => 0, 'total' => $cap, 'unreadable' => true );
		}
		$active = 0;
		$stale  = 0;
		// A later Core/ownership query must not erase an earlier read failure.
		$failed = false;
		$wpdb->last_error = '';
		$observe = static function ( $sql ) use ( $wpdb, &$failed ) {
			if ( '' !== $wpdb->last_error ) { $failed = true; }
			return $sql;
		};
		add_filter( 'query', $observe, PHP_INT_MIN );
		try {
			foreach ( $rows as $row ) {
				$source_id = isset( $row['source_post_id'] ) ? (int) $row['source_post_id'] : 0;
				$draft_id  = isset( $row['pending_draft_id'] ) ? (int) $row['pending_draft_id'] : 0;
				$source    = $source_id > 0 ? get_post( $source_id ) : null;
				$draft     = $draft_id > 0 ? get_post( $draft_id ) : null;
				$is_active = $source
					&& $source->post_status === 'publish'
					&& $draft
					&& $draft->post_status === 'draft'
					&& Yoast::is_owned_copy( $draft_id, $source_id );
				if ( $is_active ) {
					++$active;
				} else {
					++$stale;
				}
			}
			$failed = $failed || '' !== $wpdb->last_error;
		} finally {
			remove_filter( 'query', $observe, PHP_INT_MIN );
		}
		if ( $failed ) {
			$cap = max( 1, (int) Settings::get( 'pending_cap', 7 ) );
			return array( 'active' => $cap, 'stale' => 0, 'total' => $cap, 'unreadable' => true );
		}

		return array(
			'active' => $active,
			'stale'  => $stale,
			'total'  => $active + $stale,
		);
	}

	public static function completed_today( $date_key ) {
		global $wpdb;
		try {
			$start_site = new \DateTimeImmutable( (string) $date_key . ' 00:00:00', Settings::site_timezone() );
		} catch ( \Exception $exception ) {
			return true;
		}
		$start_utc = $start_site->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$end_utc   = $start_site->modify( '+1 day' )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE (status = 'completed' OR (stage = 'complete' AND completed_at IS NOT NULL)) AND (date_key = %s OR (completed_at >= %s AND completed_at < %s))",
				DB::table( 'runs' ),
				(string) $date_key,
				$start_utc,
				$end_utc
			)
		);
		// Failure to prove that today's slot is unused must never open a second slot.
		return null === $count ? true : ( (int) $count > 0 );
	}

	private static function ledger_for_cycle( $post_id, $cycle ) {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE source_post_id = %d AND cycle = %d', DB::table( 'ledger' ), (int) $post_id, (int) $cycle ),
			ARRAY_A
		);
		if ( ! empty( $wpdb->last_error ) ) {
			return new \WP_Error( 'marr_cycle_ledger_unreadable', '現在巡回の完成台帳を読み取れないため、未処理と推測せず停止します。' );
		}
		return $row;
	}

	private static function eligibility( array $record, $cycle ) {
		if ( (int) $cycle <= 1 ) {
			return array( 'eligible' => true, 'next' => null, 'next_at' => null );
		}

		global $wpdb;
		$latest = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT completed_at, republished_at FROM %i WHERE source_post_id = %d AND completed_at IS NOT NULL ORDER BY cycle DESC LIMIT 1',
				DB::table( 'ledger' ), (int) $record['post_id']
			),
			ARRAY_A
		);
		if ( ! empty( $wpdb->last_error ) ) {
			return new \WP_Error( 'marr_eligibility_ledger_unreadable', '前巡の完成日時を読み取れないため、再リライト可能時期を推測せず停止します。' );
		}
		if ( ! $latest ) {
			return array( 'eligible' => false, 'next' => null, 'next_at' => null );
		}

		$base = $latest['completed_at'];
		if ( ! empty( $latest['republished_at'] ) && $latest['republished_at'] > $base ) {
			$base = $latest['republished_at'];
		}
		try {
			$base_date = new \DateTimeImmutable( $base, new \DateTimeZone( 'UTC' ) );
			$next      = $base_date->modify( '+' . (int) Settings::get( 'minimum_months', 5 ) . ' months' );
			$now       = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
			return array( 'eligible' => $now >= $next, 'next' => $next->format( 'Y-m-d' ), 'next_at' => $next->getTimestamp() );
		} catch ( \Exception $exception ) {
			return array( 'eligible' => false, 'next' => null, 'next_at' => null );
		}
	}

	/**
	 * Second-tranche score used only after all high-confidence integrated rewrite
	 * recommendations for the current cycle are exhausted. Zero GSC visibility is
	 * deliberately a priority signal here: absence of search data must not be
	 * mistaken for article health or used as a permanent exclusion rule.
	 */
	private static function cycle_guarantee_score( array $record, array $decision = array() ) {
		$score = self::score( $record );
		if ( ! empty( $decision ) ) {
			$metrics = json_decode( (string) ( $decision['metrics_json'] ?? '' ), true );
			$gsc = isset( $metrics['gsc'] ) && is_array( $metrics['gsc'] ) ? $metrics['gsc'] : array();
			$current = isset( $gsc['current'] ) && is_array( $gsc['current'] ) ? $gsc['current'] : array();
			$previous = isset( $gsc['previous'] ) && is_array( $gsc['previous'] ) ? $gsc['previous'] : array();
			$visible = (float) ( $current['impressions'] ?? 0 ) + (float) ( $previous['impressions'] ?? 0 );
			if ( $visible <= 0 ) {
				$score += 80;
			}

			// Preserve the decision engine as a secondary ordering signal without
			// allowing a non-rewrite action to exclude the post from the cycle.
			$score += min( 40, max( 0, (float) ( $decision['priority_score'] ?? 0 ) ) * 0.4 );
		}
		return (float) apply_filters( 'marr_cycle_guarantee_score', $score, (int) $record['post_id'], $record, $decision );
	}

	private static function score( array $record ) {
		$text  = $record['title'] . ' ' . $record['plain_text'];
		$score = 0;
		$risk_flags = class_exists( Site_Profile::class ) ? Site_Profile::risk_flags( $text ) : array();
		$score += min( 60, count( $risk_flags ) * 20 );
		$modified = strtotime( (string) $record['modified_at'] . ' UTC' );
		if ( $modified ) {
			$score += min( 100, (int) floor( ( time() - $modified ) / DAY_IN_SECONDS / 30 ) );
		}

		return (float) apply_filters( 'marr_candidate_score', $score, (int) $record['post_id'], $record );
	}
}
